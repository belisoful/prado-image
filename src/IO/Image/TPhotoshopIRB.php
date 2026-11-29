<?php

/**
 * TPhotoshopIRB class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/pradosoft/prado
 * @license https://github.com/pradosoft/prado/blob/master/LICENSE
 */

namespace Prado\IO\Image;

use Prado\Exceptions\TIOException;
use Prado\IO\Image\Meta\TEXIF;
use Prado\IO\Image\Meta\TIPTC;
use Prado\IO\Image\Meta\TXMP;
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
	 * @var class-string<TEXIF> The class created for the copy of the Exif block.
	 *   A subclass names its own here to have that created instead.
	 */
	public const ExifClass = TEXIF::class;

	/**
	 * @var class-string<TXMP> The class created for the copy of the XMP packet.
	 *   A subclass names its own here to have that created instead.
	 */
	public const XmpClass = TXMP::class;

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
	public const CarrierCopyResources = [TPhotoshopResource::ExifData, TPhotoshopResource::ExifData3, TPhotoshopResource::XmpPacket];

	/** @var TPhotoshopResource[] The resources, in file order. */
	private array $_resources = [];

	/** @var int How many carriers this one lies inside: 0 for one a container holds. */
	private int $_nestingDepth = 0;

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
			$next = min($len, max($sizeAt + 4 + $size, $pos + 4));
			// Resynchronize: Photoshop sometimes mispads, so trust the next signature.  It is
			// looked for from the end of the data and not past the pad byte an odd length
			// should have, since a block written without one begins right there.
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
	 * Indicates whether the block holds an IPTC resource (0x0404) that does not read as a
	 * record set: {@see getIPTC()} answers null for it as for a block with none, and this
	 * tells the two apart.  A container writing its own record set into the block leaves
	 * such a resource where it is, since removing what did not read is how a rewrite that
	 * changed nothing came to drop it; it is reported as an unread carrier.
	 * @return bool Whether an IPTC resource is there and was not read.
	 */
	public function getHasUnreadIptc(): bool
	{
		$data = (string) $this->getResource(TPhotoshopResource::IptcNaa)?->getData();
		return $data !== '' && static::IptcClass::parse($data) === false;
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
	 * Returns the copy of the Exif block Photoshop keeps (resource 0x0422).
	 * @return ?TEXIF The Exif, or null when absent or not a TIFF structure.
	 */
	public function getEXIF(): ?TEXIF
	{
		$resource = $this->getResource(TPhotoshopResource::ExifData);
		if ($resource === null) {
			return null;
		}
		try {
			$exif = static::ExifClass::fromTiffString($resource->getData());
		} catch (TIOException $e) {
			return null;
		}
		$exif->setIsTiffFile(false);
		$exif->setNestingDepth($this->_nestingDepth + 1);
		return $exif;
	}

	/**
	 * Sets (or removes, when null) the copy of the Exif block, stored as its TIFF
	 * structure without a segment signature.
	 * @param ?TEXIF $exif The Exif, or null to remove the resource.
	 */
	public function setEXIF(?TEXIF $exif): void
	{
		if ($exif === null) {
			$this->removeResource(TPhotoshopResource::ExifData);
			return;
		}
		$signature = $exif->getSignature();
		$exif->setSignature('');
		$data = $exif->toBinary();
		$exif->setSignature($signature);
		$this->setResource(new (static::ResourceClass)(TPhotoshopResource::ExifData, $data, (string) $this->getResource(TPhotoshopResource::ExifData)?->getName()));
	}

	/**
	 * Returns the copy of the XMP packet Photoshop keeps (resource 0x0424).
	 * @return ?TXMP The XMP, or null when absent or unparsable.
	 */
	public function getXMP(): ?TXMP
	{
		$resource = $this->getResource(TPhotoshopResource::XmpPacket);
		if ($resource === null) {
			return null;
		}
		$xmp = static::XmpClass::parse($resource->getData());
		return $xmp === false ? null : $xmp;
	}

	/**
	 * Sets (or removes, when null) the copy of the XMP packet.
	 * @param ?TXMP $xmp The XMP, or null to remove the resource.
	 */
	public function setXMP(?TXMP $xmp): void
	{
		if ($xmp === null) {
			$this->removeResource(TPhotoshopResource::XmpPacket);
			return;
		}
		$this->setResource(new (static::ResourceClass)(TPhotoshopResource::XmpPacket, $xmp->toPacketText(), (string) $this->getResource(TPhotoshopResource::XmpPacket)?->getName()));
	}

	/**
	 * Returns how many carriers this one lies inside.
	 * @return int The depth: 0 for a block a container holds, 1 for one held as a field
	 *   of an Exif block, and so on.
	 */
	public function getNestingDepth(): int
	{
		return $this->_nestingDepth;
	}

	/**
	 * States how many carriers this one lies inside, for a holder that knows: the Exif
	 * block that reads its Photoshop field says so.
	 * @param int $value The depth, 0 or more.
	 */
	public function setNestingDepth(int $value): void
	{
		$this->_nestingDepth = max(0, $value);
	}

	/**
	 * Reads the copies of other carriers the block holds.  An Exif block can hold a
	 * Photoshop resource block that holds another Exif block, without end, so the copy
	 * of the Exif block is read only down to {@see TImageFile::MaxCarrierDepth}; an XMP
	 * packet holds no carriers and is read at any depth.
	 * @return array<string, array{0: null|TEXIF|TXMP, 1: \Closure}> By the name of each copy
	 *   the block has: the carrier read from it (null where it does not read as one, or
	 *   lies too deep), and a function that writes a carrier back.
	 */
	protected function findNestedCarriers(): array
	{
		$found = [];
		if ($this->getResource(TPhotoshopResource::ExifData) !== null) {
			$tooDeep = $this->_nestingDepth >= TImageFile::MaxCarrierDepth;
			$found['copy of Exif'] = [$tooDeep ? null : $this->getEXIF(), $this->setEXIF(...)];
		}
		if ($this->getResource(TPhotoshopResource::XmpPacket) !== null) {
			$found['copy of XMP'] = [$this->getXMP(), $this->setXMP(...)];
		}
		return $found;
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
			0x03EE,   // the names of the alpha channels
			0x0415,   // the same, in Unicode
			TPhotoshopResource::Slices,   // each slice with its name, a URL, a message and alternative text
			0x0BB7,   // the name of the clipping path
		],
		TPrivacyCategory::SerialNumber => [
			TPhotoshopResource::DocumentIds,   // the seed of the identifiers the document gives its layers
		],
		TPrivacyCategory::Software => [
			TPhotoshopResource::VersionInfo,
			0x03E9,   // the print record of the Macintosh print manager: a printer and its settings
		],
		TPrivacyCategory::Thumbnail => [
			TPhotoshopResource::Thumbnail4,
			TPhotoshopResource::Thumbnail5,
		],
	];

	/**
	 * @var int[] The resources that stay through a scrub: how the picture is to be shown
	 *   and printed, in numbers -- resolution, halftones and transfer functions, the
	 *   quality it was compressed at, guides, the angle and altitude of its lighting, its
	 *   color profile, and what its indexed colors and extra channels are.  The saved
	 *   paths (2000 to 2997) are kept with them.  The carriers a block holds (0x0404,
	 *   {@see CarrierCopyResources}) are read and cleaned; a resource in none of these and
	 *   not in {@see PrivacyResources} is of no purpose this class knows.
	 */
	protected const KeptResources = [
		TPhotoshopResource::ResolutionInfo, 0x03F3, TPhotoshopResource::GrayscaleHalftone, TPhotoshopResource::ColorHalftone,
		0x03F6, TPhotoshopResource::GrayscaleTransferFunction, TPhotoshopResource::ColorTransferFunction, 0x03F9, 0x03FA,
		0x03FB, 0x03FD, 0x03FE, 0x0400, 0x0402, TPhotoshopResource::JpegQuality, TPhotoshopResource::GridAndGuides,
		TPhotoshopResource::GlobalAngle, TPhotoshopResource::ICCProfile, TPhotoshopResource::ICCUntagged, 0x0412, 0x0413,
		0x0416, 0x0417, TPhotoshopResource::GlobalAltitude, 0x041D, 0x0426, 0x0428, 0x2710,
	];

	/**
	 * Tells whether a resource is one this class can say what it is for: one a category
	 * removes, one that is kept, a carrier, or a saved path.
	 * @param int $id The resource id.
	 * @return bool Whether the resource is known.
	 */
	protected static function isKnownResource(int $id): bool
	{
		return ($id >= 2000 && $id <= 2997)
			|| $id === TPhotoshopResource::IptcNaa
			|| in_array($id, self::CarrierCopyResources, true)
			|| in_array($id, self::KeptResources, true)
			|| in_array($id, array_merge(...array_values(self::PrivacyResources)), true);
	}

	/**
	 * Reports the resources a scrub does not look inside ({@see findUnreadResources()}),
	 * and what the carriers the block holds report of their own: the copies of the Exif
	 * block and the XMP packet, each under its name, and the IPTC record set.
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
		foreach ($this->findNestedCarriers() as $name => [$carrier]) {
			foreach ($carrier?->getUnreadData($types) ?? [] as $inner => $what) {
				$unread["$name: $inner"] = $what;
			}
		}
		foreach ($this->getIPTC()?->getUnreadData($types) ?? [] as $name => $what) {
			$unread["IPTC $name"] = $what;
		}
		return $unread;
	}

	/**
	 * Finds the resources this class does not read: a copy of the Exif block or the XMP
	 * packet that does not read as one or lies too deep, and the second Exif resource,
	 * which has no form to read; a resource that repeats the id of an earlier one, where
	 * only the first is ever read; and a resource that is neither kept nor removed by a
	 * category ({@see isKnownResource()}), whether or not this library has a name for it.
	 * @return array<string, array{0: int, 1: string, 2: int[]}> By name: the
	 *   {@see TPrivacyCategory::Unread} flag, what it is and how much, and the places of
	 *   the resources in the list.
	 */
	protected function findUnreadResources(): array
	{
		$kinds = [
			'copies of Exif and XMP' => [TPrivacyCategory::UnreadCarrier, 'a carrier held a second time, which does not read as one', []],
			'IPTC resource not read' => [TPrivacyCategory::UnreadCarrier, 'does not read as a record set', []],
			'resources that repeat an id' => [TPrivacyCategory::UnreadCarrier, 'only the first of an id is read', []],
			'resources with no known purpose' => [TPrivacyCategory::UnknownBlock, 'not a resource this library knows the purpose of', []],
		];
		$read = [];
		foreach ($this->findNestedCarriers() as $name => [$carrier]) {
			$read[$name === 'copy of Exif' ? TPhotoshopResource::ExifData : TPhotoshopResource::XmpPacket] = $carrier !== null;
		}
		$seen = [];
		foreach ($this->_resources as $index => $resource) {
			$id = $resource->getId();
			if (isset($seen[$id])) {
				$kinds['resources that repeat an id'][2][] = $index;
			} elseif (in_array($id, self::CarrierCopyResources, true)) {
				if (!($read[$id] ?? false)) {
					$kinds['copies of Exif and XMP'][2][] = $index;
				}
			} elseif ($id === TPhotoshopResource::IptcNaa) {
				if ($this->getHasUnreadIptc()) {
					$kinds['IPTC resource not read'][2][] = $index;
				}
			} elseif (!self::isKnownResource($id)) {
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
	 * scrubs the embedded IPTC record set and the copies of the Exif block and the XMP
	 * packet with the same flags, so each is redacted rather than dropped.  Layout,
	 * resolution, guide, and colour resources are left.
	 * @param int $types The {@see TPrivacyCategory} flags to remove. Default {@see TPrivacyCategory::All}.
	 * @return int The number of resources removed, with what was removed from the carriers they hold.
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
		foreach ($this->findNestedCarriers() as [$carrier, $set]) {
			$count = $carrier === null ? 0 : $carrier->clearPrivateData($types);
			if ($count > 0) {
				$set($carrier);
				$removed += $count;
			}
		}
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
		// A resource has a name of its own, which is text: empty as a rule, and whatever
		// its writer liked otherwise.
		foreach ($types & TPrivacyCategory::Description ? $this->_resources : [] as $resource) {
			if ($resource->getName() !== '') {
				$resource->setName('');
				$removed++;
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
