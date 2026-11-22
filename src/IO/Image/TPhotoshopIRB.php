<?php

/**
 * TPhotoshopIRB class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/pradosoft/prado
 * @license https://github.com/pradosoft/prado/blob/master/LICENSE
 */

namespace Prado\IO\Image;

use Prado\IO\Image\Meta\TIPTC;
use Prado\Prado;
use Prado\TComponent;

/**
 * TPhotoshopIRB class.
 *
 * The Photoshop image-resource block set: every 8BIM resource of a JPEG APP13
 * `Photoshop 3.0` segment (or the EXIF/TIFF tag 34377), parsed to
 * {@see TPhotoshopResource} objects and rewritten byte-faithfully.  {@see parse()}
 * tolerates Photoshop's own spec deviations by resynchronizing on the `8BIM`
 * signature; {@see toBinary()} re-packs the set, and {@see toSegments()} splits it
 * into the 32000-byte APP13 payload chunks Photoshop writes.
 *
 * The embedded metadata is bridged: {@see getIPTC()}/{@see setIPTC()} read and write
 * the IPTC-NAA record (0x0404), {@see getThumbnail()} answers the Photoshop 4/5
 * thumbnail's JPEG bytes (0x0409/0x040C), and {@see getICCProfile()} the raw ICC
 * profile resource (0x040F); the per-resource decoders live on
 * {@see TPhotoshopResource}.
 *
 * ```php
 * $irb = TPhotoshopIRB::parse($app13Payload);
 * $irb->getIPTC()['Keywords'];
 * $irb->getResource(TPhotoshopResource::JpegQuality)?->decodeJpegQuality();
 * $segments = $irb->toSegments();                 // APP13 payloads, chunked
 * ```
 *
 * @author Brad Anderson <belisoful@icloud.com>
 */
class TPhotoshopIRB extends TComponent implements \IteratorAggregate, \Countable, IPrivacyScrubbable, IConformable
{
	use TStreamIOTrait;

	/**
	 * @var class-string<TIPTC> The class created for IPTC record sets.
	 *   A subclass names its own here to have that created instead.
	 */
	public const IptcClass = TIPTC::class;

	/**
	 * @var class-string<TPhotoshopResource> The class created for Photoshop resources.
	 *   A subclass names its own here to have that created instead.
	 */
	public const ResourceClass = TPhotoshopResource::class;

	/** The APP13 segment signature. */
	public const Signature = "Photoshop 3.0\x00";

	/** The 8BIM resource signature. */
	public const ResourceSignature = '8BIM';

	/** The maximum resource bytes per APP13 segment chunk. */
	public const ChunkSize = 32000;

	/**
	 * @var int[] The resources that hold a copy of another carrier: the Exif block in two
	 *   parts (0x0422, 0x0423) and the XMP packet (0x0424).
	 */
	public const CarrierCopyResources = [0x0422, 0x0423, 0x0424];

	/** @var TPhotoshopResource[] The resources, in file order. */
	private array $_resources = [];

	/**
	 * Indicates whether a payload is a Photoshop APP13 block or bare 8BIM data.
	 * @param string $data The candidate payload.
	 * @return bool Whether 8BIM resources can be parsed from it.
	 */
	public static function isIRB(string $data): bool
	{
		return str_starts_with($data, self::Signature) || str_starts_with($data, self::ResourceSignature);
	}

	/**
	 * Joins the payloads of the segments a resource block was spread over into the block
	 * itself.  Each segment repeats the signature, and it is taken off the front of each:
	 * removed wherever it occurs instead, a caption that happens to contain those bytes
	 * loses them.
	 * @param string[] $segments The segment payloads, in file order.
	 * @return string The resource block, without a signature.
	 */
	public static function joinSegments(array $segments): string
	{
		$data = '';
		foreach ($segments as $segment) {
			$data .= str_starts_with($segment, self::Signature) ? substr($segment, strlen(self::Signature)) : $segment;
		}
		return $data;
	}

	/**
	 * Parses an APP13 payload (or bare 8BIM data), resynchronizing on the 8BIM
	 * signature to tolerate the padding deviations Photoshop itself writes.
	 * @param string $data The payload; multiple concatenated APP13 payloads are handled.
	 * @return false|static The parsed set, or false when no resource was found or the
	 *   data holds more resources than the {@see TImageFile::getMaxParts() part ceiling} allows.
	 */
	public static function parse(string $data): false|static
	{
		// Only the signature the block opens with is not part of it: the same bytes further
		// in are somebody's text.  A block spread over several segments has the signature
		// of each taken off before they are joined ({@see joinSegments()}).
		if (str_starts_with($data, self::Signature)) {
			$data = substr($data, strlen(self::Signature));
		}
		$irb = Prado::createComponent(static::class);
		$len = strlen($data);
		$pos = strpos($data, self::ResourceSignature);
		while ($pos !== false && $pos + 10 <= $len) {
			$id = unpack('n', substr($data, $pos + 4, 2))[1];
			$nameLength = ord($data[$pos + 6]);
			$name = substr($data, $pos + 7, $nameLength);
			$namePadded = 1 + $nameLength + (($nameLength + 1) & 1);   // padded to even
			$sizeAt = $pos + 6 + $namePadded;
			if ($sizeAt + 4 > $len) {
				break;
			}
			$size = unpack('N', substr($data, $sizeAt, 4))[1];
			$payload = substr($data, $sizeAt + 4, $size);
			if (!TImageFile::allowsPartCount(count($irb->_resources) + 1, $len)) {
				return false;   // a block of nothing but empty resources: absent, like any other that does not parse
			}
			$irb->_resources[] = new (static::ResourceClass)($id, $payload, $name);
			$next = min($len, max($sizeAt + 4 + $size + ($size & 1), $pos + 4));
			// Resynchronize: Photoshop sometimes mispads, so trust the next signature.
			$pos = strpos($data, self::ResourceSignature, $next);
		}
		return $irb->_resources === [] ? false : $irb;
	}

	/**
	 * Parses 8BIM resources from a PSR-7 stream or stream resource, reading from the
	 * current position to the end.
	 * @param mixed $stream The {@see \Psr\Http\Message\StreamInterface} or PHP stream resource.
	 * @return false|static The parsed set, or false when no resource was found.
	 */
	public static function fromStream(mixed $stream): false|static
	{
		return static::parse(static::sourceBytes($stream));
	}

	/**
	 * Returns the resources in file order.
	 * @return TPhotoshopResource[] The resources.
	 */
	public function getResources(): array
	{
		return $this->_resources;
	}

	/**
	 * Returns the first resource with an id.
	 * @param int $id The resource id.
	 * @return ?TPhotoshopResource The resource, or null when absent.
	 */
	public function getResource(int $id): ?TPhotoshopResource
	{
		foreach ($this->_resources as $resource) {
			if ($resource->getId() === $id) {
				return $resource;
			}
		}
		return null;
	}

	/**
	 * Stores a resource: replaces the first with the same id, or appends.
	 * @param TPhotoshopResource $resource The resource.
	 */
	public function setResource(TPhotoshopResource $resource): void
	{
		foreach ($this->_resources as $i => $existing) {
			if ($existing->getId() === $resource->getId()) {
				$this->_resources[$i] = $resource;
				return;
			}
		}
		$this->_resources[] = $resource;
	}

	/**
	 * Removes every resource with an id.
	 * @param int $id The resource id.
	 * @return bool Whether a resource was removed.
	 */
	public function removeResource(int $id): bool
	{
		$before = count($this->_resources);
		$this->_resources = array_values(array_filter($this->_resources, fn ($r) => $r->getId() !== $id));
		return count($this->_resources) !== $before;
	}

	/**
	 * Returns the number of resources.
	 * @return int The resource count.
	 */
	public function count(): int
	{
		return count($this->_resources);
	}

	/**
	 * Iterates the resources in file order.
	 * @return \Iterator The resource iterator.
	 */
	public function getIterator(): \Iterator
	{
		return new \ArrayIterator($this->_resources);
	}

	/**
	 * Returns the embedded IPTC record set (resource 0x0404).
	 * @return ?TIPTC The IPTC, or null when absent or unparsable.
	 */
	public function getIPTC(): ?TIPTC
	{
		$resource = $this->getResource(TPhotoshopResource::IptcNaa);
		if ($resource === null) {
			return null;
		}
		$data = $resource->getData();
		$iptc = static::IptcClass::parse($data);
		return $iptc === false ? null : $iptc;
	}

	/**
	 * Sets (or removes, when null) the embedded IPTC record set.  A resource already
	 * holding those very bytes is left as it is, name and all.
	 * @param ?TIPTC $iptc The IPTC, or null to remove the resource.
	 */
	public function setIPTC(?TIPTC $iptc): void
	{
		if ($iptc === null) {
			$this->removeResource(TPhotoshopResource::IptcNaa);
		} elseif ($this->getResource(TPhotoshopResource::IptcNaa)?->getData() !== ($data = $iptc->toBinary(null, false))) {
			$this->setResource(new (static::ResourceClass)(TPhotoshopResource::IptcNaa, $data));
		}
	}

	/**
	 * Reports where the IPTC record set the block holds departs from IIM.  The resources
	 * themselves have no form to depart from: each is its id, its name and its bytes.
	 * @param int $types The {@see TConformanceCategory} flags to report. Default {@see TConformanceCategory::All}.
	 * @return array<string, string> What is wrong, by IPTC tag id.
	 */
	public function validate(int $types = TConformanceCategory::All): array
	{
		return $this->getIPTC()?->validate($types) ?? [];
	}

	/**
	 * Corrects what {@see validate()} reports in the IPTC record set the block holds.
	 * @param int $types The {@see TConformanceCategory} flags to correct. Default {@see TConformanceCategory::Safe}.
	 * @return int The number of corrections made.
	 */
	public function conform(int $types = TConformanceCategory::Safe): int
	{
		$iptc = $this->getIPTC();
		$corrected = $iptc === null ? 0 : $iptc->conform($types);
		if ($corrected > 0) {
			$this->setIPTC($iptc);
		}
		return $corrected;
	}

	//
	// ─── Privacy ─────────────────────────────────────────────────────────────
	//

	/**
	 * @var array<int, array<int, int>> The image resources each {@see TPrivacyCategory}
	 *   flag removes.  The embedded IPTC record set (0x0404) is not listed: it is scrubbed
	 *   through {@see \Prado\IO\Image\Meta\TIPTC::clearPrivateData()} so its picture-describing
	 *   datasets survive.
	 */
	protected const PrivacyResources = [
		TPrivacyCategory::Author => [
			TPhotoshopResource::CopyrightFlag,
			TPhotoshopResource::Url,
			TPhotoshopResource::WorkflowUrl,
			TPhotoshopResource::UrlList,
		],
		TPrivacyCategory::Description => [
			TPhotoshopResource::CaptionString,
			TPhotoshopResource::Watermark,
		],
		TPrivacyCategory::Software => [
			TPhotoshopResource::VersionInfo,
		],
		TPrivacyCategory::Thumbnail => [
			TPhotoshopResource::Thumbnail4,
			TPhotoshopResource::Thumbnail5,
		],
	];

	/**
	 * Reports the resources a scrub does not look inside ({@see findUnreadResources()}),
	 * and what the embedded IPTC record set reports of its own.
	 * @param int $types The {@see TPrivacyCategory::Unread} kinds to report. Default all three.
	 * @return array<string, string> What is unread, by name.
	 */
	public function getUnreadData(int $types = TPrivacyCategory::Unread): array
	{
		$unread = [];
		foreach ($this->findUnreadResources() as $name => [$category, $what]) {
			if ($types & $category) {
				$unread[$name] = $what;
			}
		}
		foreach ($this->getIPTC()?->getUnreadData($types) ?? [] as $name => $what) {
			$unread["IPTC $name"] = $what;
		}
		return $unread;
	}

	/**
	 * Finds the resources this class does not read: the copies of the Exif block and the
	 * XMP packet that Photoshop keeps here, which their own classes are not asked to
	 * clean; a resource that repeats the id of an earlier one, where only the first is
	 * ever read; and a resource with an id this library has no name for.
	 * @return array<string, array{0: int, 1: string, 2: int[]}> By name: the
	 *   {@see TPrivacyCategory::Unread} flag, what it is and how much, and the places of
	 *   the resources in the list.
	 */
	protected function findUnreadResources(): array
	{
		$kinds = [
			'copies of Exif and XMP' => [TPrivacyCategory::UnreadCarrier, 'a carrier held a second time, which is not cleaned by category', []],
			'resources that repeat an id' => [TPrivacyCategory::UnreadCarrier, 'only the first of an id is read', []],
			'resources with no known purpose' => [TPrivacyCategory::UnknownBlock, 'an id this library has no name for', []],
		];
		$seen = [];
		foreach ($this->_resources as $index => $resource) {
			$id = $resource->getId();
			if (isset($seen[$id])) {
				$kinds['resources that repeat an id'][2][] = $index;
			} elseif (in_array($id, self::CarrierCopyResources, true)) {
				$kinds['copies of Exif and XMP'][2][] = $index;
			} elseif (TPhotoshopResourceNames::nameOf($id) === null) {
				$kinds['resources with no known purpose'][2][] = $index;
			}
			$seen[$id] = true;
		}
		$found = [];
		foreach ($kinds as $name => [$category, $what, $indexes]) {
			if ($indexes !== []) {
				$bytes = array_sum(array_map(fn (int $index): int => strlen($this->_resources[$index]->getData()), $indexes));
				$found[$name] = [$category, sprintf('%d of them, %d bytes: %s', count($indexes), $bytes, $what), $indexes];
			}
		}
		return $found;
	}

	/**
	 * Removes identifying information from the resource block by category: the caption,
	 * copyright and URL resources, the version info, and the embedded thumbnails — and
	 * scrubs the embedded IPTC record set with the same flags, so it is redacted rather
	 * than dropped.  Layout, resolution, guide, and colour resources are left.
	 * @param int $types The {@see TPrivacyCategory} flags to remove. Default {@see TPrivacyCategory::All}.
	 * @return int The number of resources and IPTC datasets removed.
	 */
	public function clearPrivateData(int $types = TPrivacyCategory::All): int
	{
		$removed = 0;
		$unread = [];
		foreach ($this->findUnreadResources() as [$category, , $indexes]) {
			if ($types & $category) {
				$unread += array_flip($indexes);
				$removed++;
			}
		}
		$this->_resources = array_values(array_diff_key($this->_resources, $unread));
		foreach (self::PrivacyResources as $flag => $ids) {
			if (($types & $flag) === 0) {
				continue;
			}
			foreach ($ids as $id) {
				if ($this->removeResource($id)) {
					$removed++;
				}
			}
		}
		$iptc = $this->getIPTC();
		if ($iptc !== null) {
			$count = $iptc->clearPrivateData($types);
			if ($count > 0) {
				$this->setIPTC($iptc);
				$removed += $count;
			}
		}
		return $removed;
	}

	/**
	 * Returns the Photoshop thumbnail's JPEG bytes (resource 0x040C, falling back to
	 * the Photoshop 4.0 form 0x0409).
	 * @return ?string The thumbnail JPEG, or null when absent.
	 */
	public function getThumbnail(): ?string
	{
		$resource = $this->getResource(TPhotoshopResource::Thumbnail5)
			?? $this->getResource(TPhotoshopResource::Thumbnail4);
		$decoded = $resource?->decodeThumbnail();
		return $decoded === null || $decoded['jpeg'] === '' ? null : $decoded['jpeg'];
	}

	/**
	 * Returns the embedded ICC profile bytes (resource 0x040F).
	 * @return ?string The ICC profile, or null when absent.
	 */
	public function getICCProfile(): ?string
	{
		return $this->getResource(TPhotoshopResource::ICCProfile)?->getData();
	}

	/**
	 * Packs the resources back to 8BIM bytes (without the APP13 signature).
	 * @return string The 8BIM resource bytes.
	 */
	public function toBinary(): string
	{
		$out = '';
		foreach ($this->_resources as $resource) {
			$name = $resource->getName();
			$pascal = chr(strlen($name)) . $name;
			if (strlen($pascal) & 1) {
				$pascal .= "\0";
			}
			$data = $resource->getData();
			$out .= self::ResourceSignature . pack('n', $resource->getId()) . $pascal . pack('N', strlen($data)) . $data;
			if (strlen($data) & 1) {
				$out .= "\0";
			}
		}
		return $out;
	}

	/**
	 * Packs the resources into APP13 segment payloads, signature included, chunked at
	 * {@see ChunkSize} bytes the way Photoshop writes large blocks.
	 * @return string[] The APP13 payloads, in order.
	 */
	public function toSegments(): array
	{
		$binary = $this->toBinary();
		if ($binary === '') {
			return [];
		}
		return array_map(fn ($chunk) => self::Signature . $chunk, str_split($binary, self::ChunkSize));
	}
}
