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
use Prado\IO\Image\ICC\TICCProfile;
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
	 * @var class-string<TImageFile> The class whose rules a preview this carrier keeps is
	 *   judged by ({@see TImageFile::findPreviewMetadata()}), and so its JPEG and color-profile
	 *   classes.  A subclass names its own here to have that used instead.
	 */
	public const ImageClass = TImageFile::class;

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
	 * @var class-string<TICCProfile> The class created for the copy of the color profile.
	 *   A subclass names its own here to have that created instead.
	 */
	public const IccClass = TICCProfile::class;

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

	/** @var bool Whether a scrub clears the identifying fields of the header of the copy of the color profile. */
	private bool $_clearProfileHeader = false;

	/**
	 * @var string The bytes a block that was read held before its first resource, where
	 *   they are not zeros.  The reader finds each resource by its signature and steps
	 *   over whatever lies between: those bytes are no resource's, and are held so that a
	 *   block is written with what it was read with until a scrub is asked to drop them.
	 */
	private string $_lead = '';

	/** @var ?\WeakMap<TPhotoshopResource, string> The like bytes that followed each resource, up to the next or to the end. */
	private ?\WeakMap $_gaps = null;

	/**
	 * Copies the resources with the block, and what lay after each, so that a change to
	 * either block leaves the other as it was.
	 */
	public function __clone()
	{
		parent::__clone();
		$gaps = $this->_gaps;
		$this->_gaps = null;
		foreach ($this->_resources as $index => $resource) {
			$this->_resources[$index] = clone $resource;
			if (isset($gaps[$resource])) {
				$this->_gaps ??= new \WeakMap();
				$this->_gaps[$this->_resources[$index]] = $gaps[$resource];
			}
		}
	}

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
		$from = 0;
		$previous = null;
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
			$irb->noteLooseBytes($previous, substr($data, $from, $pos - $from));
			$irb->_resources[] = $previous = new (static::ResourceClass)($id, $payload, $name);
			$next = $from = min($len, max($sizeAt + 4 + $size, $pos + 4));
			// Resynchronize: Photoshop sometimes mispads, so trust the next signature.  It is
			// looked for from the end of the data and not past the pad byte an odd length
			// should have, since a block written without one begins right there.
			$pos = strpos($data, self::ResourceSignature, $next);
		}
		if ($previous === null) {
			return false;
		}
		$irb->noteLooseBytes($previous, substr($data, $from));
		return $irb;
	}

	/**
	 * Holds the bytes the reader stepped over on its way to a resource, or after the
	 * last, unless they are the pad byte of an odd length or zeros.
	 * @param ?TPhotoshopResource $after The resource they followed, or null for those
	 *   before the first.
	 * @param string $bytes The bytes.
	 */
	private function noteLooseBytes(?TPhotoshopResource $after, string $bytes): void
	{
		if ($after !== null && (strlen($after->getData()) & 1) && ($bytes[0] ?? '') === "\0") {
			$bytes = substr($bytes, 1);
		}
		if (trim($bytes, "\0") === '') {
			return;
		}
		if ($after === null) {
			$this->_lead = $bytes;
			return;
		}
		$this->_gaps ??= new \WeakMap();
		$this->_gaps[$after] = $bytes;
	}

	/**
	 * Returns how many bytes the block holds that are no resource's: what lay before the
	 * first resource of the block that was read, between two, or after the last.  They
	 * are written back where they lay, whatever is done to the resources beside them,
	 * until a scrub of {@see TPrivacyCategory::UnknownBlock} drops them.
	 * @return int The number of bytes.
	 */
	public function getLooseLength(): int
	{
		$length = strlen($this->_lead);
		foreach ($this->_resources as $resource) {
			$length += strlen($this->_gaps[$resource] ?? '');
		}
		return $length;
	}

	/**
	 * Parses 8BIM resources from a PSR-7 stream or stream resource, reading from the
	 * current position to the end.
	 * @param mixed $stream The {@see \Psr\Http\Message\StreamInterface} or PHP stream resource.
	 * @throws TIOException When the stream holds more than the
	 *   {@see \Prado\IO\Image\TImageFile::getMaxFileSize() file ceiling}.
	 * @return false|static The parsed set, or false when no resource was found.
	 */
	public static function fromStream(mixed $stream): false|static
	{
		return static::parse(static::boundedBytes($stream));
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
				if (isset($this->_gaps[$existing])) {
					$this->_gaps[$resource] = $this->_gaps[$existing];
				}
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
		$this->removeResourcesAt(array_filter($this->_resources, fn ($r) => $r->getId() === $id));
		return count($this->_resources) !== $before;
	}

	/**
	 * Removes resources by their place in the block.  The bytes that followed one and
	 * were no resource's ({@see getLooseLength()}) stay where they lay: after the
	 * resource now before them, or ahead of the first.
	 * @param array<int, mixed> $indexes The places, as the keys of an array.
	 */
	private function removeResourcesAt(array $indexes): void
	{
		// The bytes are gathered in lists and joined once: added to the bytes of the
		// resource before them one removal at a time, they were copied for every one.
		$kept = [];
		$moved = [];
		foreach ($this->_resources as $index => $resource) {
			if (!isset($indexes[$index])) {
				$kept[] = $resource;
				continue;
			}
			$gap = $this->_gaps[$resource] ?? '';
			if ($gap !== '') {
				$moved[count($kept) - 1][] = $gap;
			}
		}
		foreach ($moved as $at => $gaps) {
			$this->appendGaps($kept[$at] ?? null, $gaps);
		}
		$this->_resources = $kept;
	}

	/**
	 * Adds bytes no resource owns after those that follow a resource, or after those
	 * ahead of the first: called once for each resource that takes any, however many
	 * removed resources they followed.
	 * @param ?TPhotoshopResource $resource The resource they now follow, or null for none.
	 * @param array<int, string> $gaps The bytes, in the order they lay.
	 */
	protected function appendGaps(?TPhotoshopResource $resource, array $gaps): void
	{
		if ($resource === null) {
			$this->_lead .= implode('', $gaps);
		} else {
			$this->_gaps[$resource] = ($this->_gaps[$resource] ?? '') . implode('', $gaps);
		}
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
		$exif->setClearProfileHeader($this->_clearProfileHeader);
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
		$exif = $exif->toBlock();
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
	 * Tells whether a scrub clears the fields of the header of the copy of the color
	 * profile that say when, on what and with what it was made
	 * ({@see TICCProfile::PrivacyHeaderFields}), and of the profiles in the copy of the
	 * Exif block.
	 * @return bool Whether it does; false unless {@see setClearProfileHeader()} said so.
	 */
	public function getClearProfileHeader(): bool
	{
		return $this->_clearProfileHeader;
	}

	/**
	 * Says whether a scrub clears the fields of the header of the copy of the color
	 * profile that say when, on what and with what it was made, each by its category, as
	 * a container's scrub does where it is asked to ({@see TImageFile::setClearProfileHeader()}),
	 * which hands its setting to the block before the block is scrubbed.  The copy of the
	 * Exif block read from here is given the same setting.
	 * @param bool $value Whether to clear them.
	 */
	public function setClearProfileHeader(bool $value): void
	{
		$this->_clearProfileHeader = $value;
	}

	/**
	 * Reports the fields of the header of the copy of the color profile, and of the
	 * profiles in the copy of the Exif block, that a scrub with
	 * {@see setClearProfileHeader()} clears ({@see TICCProfile::getPrivateHeaderFields()}),
	 * whatever that setting is.  It changes nothing.
	 * @param int $types The {@see TPrivacyCategory} flags to report. Default {@see TPrivacyCategory::All}.
	 * @return array<string, array<string, string>> By the place of each profile that holds
	 *   any -- `copy of ICC profile`, and the name of a copy of a carrier before the
	 *   places inside it -- what each field says, by its name.
	 */
	public function getProfileHeaderFields(int $types = TPrivacyCategory::All): array
	{
		$found = [];
		$profile = $this->getICCProfile();
		$fields = $profile === null ? [] : (static::IccClass::parse($profile)?->getPrivateHeaderFields($types) ?? []);
		if ($fields !== []) {
			$found['copy of ICC profile'] = $fields;
		}
		foreach ($this->findNestedCarriers() as $name => [$carrier]) {
			if ($carrier instanceof TEXIF) {
				foreach ($carrier->getProfileHeaderFields($types) as $place => $inner) {
					$found["$name: $place"] = $inner;
				}
			}
		}
		return $found;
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
	 * @var array<int, array{0: int, 1: int, 2: int}> The resources that stay through a
	 *   scrub, each with the length it is defined to have: the shortest, the longest and
	 *   the step between the lengths there are.  They say how the picture is to be shown
	 *   and printed, in numbers -- resolution, halftones and transfer functions, the
	 *   quality it was compressed at, guides, the angle and altitude of its lighting, its
	 *   color profile, and what its indexed colors and extra channels are.  The guides
	 *   and the profile state their own length and are held to that
	 *   ({@see isHeldToDefinition()}), as the saved paths (2000 to 2997) kept with them
	 *   are to their records.  A resource of a length it cannot have holds something
	 *   else under its number.  The carriers a block holds (0x0404,
	 *   {@see CarrierCopyResources}) are read and cleaned; a resource in none of these and
	 *   not in {@see PrivacyResources} is of no purpose this class knows -- among them the
	 *   three whose form is their writer's own (0x03FA, 0x03FD, 0x0413), which nothing
	 *   could be held to.
	 */
	protected const KeptResources = [
		TPhotoshopResource::ResolutionInfo => [16, 16, 1],
		0x03F3 => [8, 9, 1],   // the print flags: a byte each
		TPhotoshopResource::GrayscaleHalftone => [18, 18, 18],
		TPhotoshopResource::ColorHalftone => [72, 72, 18],
		0x03F6 => [18, 72, 18],   // duotone halftones: eighteen bytes an ink
		TPhotoshopResource::GrayscaleTransferFunction => [28, 28, 28],
		TPhotoshopResource::ColorTransferFunction => [112, 112, 28],
		0x03F9 => [28, 112, 28],   // duotone transfer functions
		0x03FB => [2, 2, 1],
		0x03FE => [3, 3, 1],
		0x0400 => [2, 2, 1],
		0x0402 => [2, 16000, 2],   // two bytes a layer, of the 8,000 a document can have
		TPhotoshopResource::JpegQuality => [6, 7, 1],
		TPhotoshopResource::GridAndGuides => [16, 0x7FFFFFFF, 5],   // sixteen bytes and five a guide
		TPhotoshopResource::GlobalAngle => [4, 4, 1],
		TPhotoshopResource::ICCProfile => [132, 0x7FFFFFFF, 1],
		TPhotoshopResource::ICCUntagged => [1, 1, 1],
		0x0412 => [1, 1, 1],
		0x0416 => [2, 2, 1],
		0x0417 => [2, 2, 1],
		TPhotoshopResource::GlobalAltitude => [4, 4, 1],
		0x041D => [4, 224, 4],   // four bytes a channel, of the 56 a document can have
		0x0426 => [14, 14, 1],
		0x0428 => [12, 12, 1],
		0x2710 => [10, 10, 1],
	];

	/**
	 * @var array<int, array<array{0: int, 1: int, 2: int, 3: int, 4: int}>> The fields of a
	 *   kept resource that take one of a few numbers: where the field lies, how many
	 *   bytes wide it is, the least and the greatest number it takes, and how many such
	 *   fields follow one another.  Where a resource is made of records (the third number
	 *   of its entry in {@see KeptResources} is their length) the place is within each.
	 *   Two bytes are read as a signed number.  The ranges are no narrower than what
	 *   writers are known to store, and narrow enough that no two bytes of text fit one:
	 *   a unit, a flag or a version that reads as letters is not a unit, a flag or a
	 *   version.
	 */
	protected const KeptFields = [
		// The units the resolution is stated in, and those the size is shown in.
		TPhotoshopResource::ResolutionInfo => [[4, 2, 0, 7, 2], [12, 2, 0, 7, 2]],
		0x03F3 => [[0, 1, 0, 1, 8]],
		// The unit of the screen frequency, and the two flags an ink's screen ends with.
		TPhotoshopResource::GrayscaleHalftone => [[4, 2, 0, 2, 1], [16, 1, 0, 1, 2]],
		TPhotoshopResource::ColorHalftone => [[4, 2, 0, 2, 1], [16, 1, 0, 1, 2]],
		0x03F6 => [[4, 2, 0, 2, 1], [16, 1, 0, 1, 2]],
		// Thirteen points of a curve, each a thousandth or -1 for none, and a flag.
		TPhotoshopResource::GrayscaleTransferFunction => [[0, 2, -1, 1000, 13], [26, 2, 0, 1, 1]],
		TPhotoshopResource::ColorTransferFunction => [[0, 2, -1, 1000, 13], [26, 2, 0, 1, 1]],
		0x03F9 => [[0, 2, -1, 1000, 13], [26, 2, 0, 1, 1]],
		0x03FE => [[2, 1, 0, 1, 1]],
		0x0402 => [[0, 2, 0, 8000, 1]],
		TPhotoshopResource::JpegQuality => [[0, 2, -8, 16, 1], [2, 2, 0, 0x0101, 1], [4, 2, 0, 8, 1]],
		TPhotoshopResource::GridAndGuides => [[0, 4, 0, 1, 1]],
		TPhotoshopResource::ICCUntagged => [[0, 1, 0, 1, 1]],
		0x0412 => [[0, 1, 0, 1, 1]],
		0x0426 => [[0, 2, 0, 2, 1]],
		0x0428 => [[0, 4, 0, 2, 1]],
		0x2710 => [[0, 2, 0, 1, 1]],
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
			|| isset(self::KeptResources[$id])
			|| in_array($id, array_merge(...array_values(self::PrivacyResources)), true);
	}

	/**
	 * Tells whether a resource that is kept is of the form it is kept for: the length its
	 * definition gives it ({@see KeptResources}), each field that takes one of a few
	 * numbers holding one of them ({@see KeptFields}), for the guides the number of them
	 * the resource itself states, for a color profile the length and the signature a
	 * profile has, and for a saved path whole records of twenty-six bytes, each of a kind
	 * there is.  Kept by its number alone, a resource held whatever was put under it.
	 * What a resolution, an angle or a point of a path says is a number whatever its
	 * bytes are, and is not judged.
	 * @param TPhotoshopResource $resource A resource {@see isKnownResource()} knows as
	 *   kept or as a saved path.
	 * @return bool Whether it holds what it is defined to.
	 */
	protected static function isHeldToDefinition(TPhotoshopResource $resource): bool
	{
		$id = $resource->getId();
		$data = $resource->getData();
		$length = strlen($data);
		if (!isset(self::KeptResources[$id])) {
			for ($offset = 0; $offset + 26 <= $length; $offset += 26) {
				if (unpack('n', $data, $offset)[1] > 8) {
					return false;
				}
			}
			return $length % 26 === 0;
		}
		[$shortest, $longest, $step] = self::KeptResources[$id];
		if ($length < $shortest || $length > $longest || ($length - $shortest) % $step !== 0) {
			return false;
		}
		$record = $step > 1 && $id !== TPhotoshopResource::GridAndGuides ? $step : $length;
		foreach (self::KeptFields[$id] ?? [] as [$at, $width, $least, $greatest, $times]) {
			for ($offset = $at; $offset < $length; $offset += $record) {
				for ($field = 0; $field < $times; $field++) {
					$value = (int) hexdec(bin2hex(substr($data, $offset + $field * $width, $width)));
					if ($width === 2 && $value > 0x7FFF) {
						$value -= 0x10000;
					}
					if ($value < $least || $value > $greatest) {
						return false;
					}
				}
			}
		}
		return match ($id) {
			TPhotoshopResource::GridAndGuides => $length === 16 + 5 * unpack('N', $data, 12)[1],
			TPhotoshopResource::ICCProfile => substr($data, 36, 4) === 'acsp' && unpack('N', $data)[1] === $length,
			default => true,
		};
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
		$unread += static::ImageClass::reportPreviewMetadata(static::ImageClass::addPreviewFindings($this->findPreviewMetadata($types)), 'previews', 'the thumbnail');
		$loose = $this->getLooseLength();
		if (($types & TPrivacyCategory::UnknownBlock) && $loose > 0) {
			$unread['bytes no resource owns'] = sprintf('%d bytes: before the first resource, between two, or after the last', $loose);
		}
		foreach ($this->findNestedCarriers() as $name => [$carrier]) {
			foreach ($carrier?->getUnreadData($types) ?? [] as $inner => $what) {
				$unread["$name: $inner"] = $what;
			}
		}
		$profile = ($types & TPrivacyCategory::UnknownBlock) ? $this->readProfileCopy() : null;
		$what = $profile?->describeUnknownData();
		if ($what !== null) {
			$unread['copy of ICC profile: ICC profile data of unknown purpose'] = $what;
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
	 * only the first is ever read; a resource that is neither kept nor removed by a
	 * category ({@see isKnownResource()}), whether or not this library has a name for it;
	 * and one that is kept and is not of the form it is kept for ({@see isHeldToDefinition()}).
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
			'resources holding more than they are defined to' => [TPrivacyCategory::UnknownBlock, 'kept for the picture, and not of the length or the form the resource has', []],
		];
		$read = [];
		foreach ($this->findNestedCarriers() as $name => [$carrier]) {
			$read[$name === 'copy of Exif' ? TPhotoshopResource::ExifData : TPhotoshopResource::XmpPacket] = $carrier !== null;
		}
		// A resource that repeats an id is judged as a resource as well: one of no known
		// purpose or not of its form is that, as the first of its id is, so that the
		// scrub that removes the first removes it too, and it is not the first of its
		// id for the next scrub to remove.
		$seen = [];
		foreach ($this->_resources as $index => $resource) {
			$id = $resource->getId();
			$repeat = isset($seen[$id]);
			$seen[$id] = true;
			if (in_array($id, self::CarrierCopyResources, true) || $id === TPhotoshopResource::IptcNaa) {
				if ($repeat) {
					$kinds['resources that repeat an id'][2][] = $index;
				} elseif ($id === TPhotoshopResource::IptcNaa ? $this->getHasUnreadIptc() : !($read[$id] ?? false)) {
					$kinds[$id === TPhotoshopResource::IptcNaa ? 'IPTC resource not read' : 'copies of Exif and XMP'][2][] = $index;
				}
			} elseif (!self::isKnownResource($id)) {
				$kinds['resources with no known purpose'][2][] = $index;
			} elseif ((isset(self::KeptResources[$id]) || ($id >= 2000 && $id <= 2997)) && !self::isHeldToDefinition($resource)) {
				$kinds['resources holding more than they are defined to'][2][] = $index;
			} elseif ($repeat) {
				$kinds['resources that repeat an id'][2][] = $index;
			}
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
	 * resolution, guide, and colour resources are left; the copy of the color profile
	 * loses the tags a scrub takes out of the file's own ({@see TICCProfile::PrivacyTags}),
	 * and the fields of its header where the block is asked to ({@see setClearProfileHeader()}).  Under
	 * {@see TPrivacyCategory::UnknownBlock} the bytes that are no resource's are dropped
	 * as well ({@see getLooseLength()}), counted as one.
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
		$this->removeResourcesAt($unread);
		if (($types & TPrivacyCategory::UnknownBlock) && $this->getLooseLength() > 0) {
			$this->_lead = '';
			$this->_gaps = null;
			$removed++;
		}
		foreach ($this->findNestedCarriers() as [$carrier, $set]) {
			$count = $carrier === null ? 0 : $carrier->clearPrivateData($types);
			if ($count > 0) {
				$set($carrier);
				$removed += $count;
			}
		}
		// The copy of the color profile, held to what a profile is and whose text beside
		// its description and copyright goes by category, as the file's own is.  One that
		// is not of the length it states went whole above where a scrub of unknown blocks
		// was asked for, which is the only one that holds it to what a profile is.
		$profile = $this->getICCProfile();
		$parsed = $profile === null ? null : static::IccClass::parse($profile);
		$count = ($types & TPrivacyCategory::UnknownBlock) && $parsed?->removeUnknownData() > 0 ? 1 : 0;
		$count += (int) $parsed?->removePrivateData($types, $this->_clearProfileHeader);
		if ($count > 0) {
			if ($parsed->getTagSignatures() === []) {
				$this->removeResource(TPhotoshopResource::ICCProfile);   // it describes no color
			} else {
				$this->getResource(TPhotoshopResource::ICCProfile)->setData($parsed->toBinary());
			}
			$removed += $count;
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
		$whole = [];
		foreach ($this->findPreviewMetadata($types) as $index => $found) {
			// A thumbnail that stays keeps its picture, without them, and its header states
			// its new length; one that went with its category is not counted again.  One
			// that cannot be made again within the memory budget goes whole.
			if (isset($found[TImageFile::PreviewNotCut])) {
				$whole[$index] = true;
				continue;
			}
			// Made again where it lies, after its header, which is not copied apart from it.
			$data = static::ImageClass::cleanPreviewMetadata($this->_resources[$index]->getData(), $found, $types, $removed, self::ThumbnailHeaderLength);
			$length = pack('N', strlen($data) - self::ThumbnailHeaderLength);
			for ($byte = 0; $byte < 4; $byte++) {
				$data[20 + $byte] = $length[$byte];
			}
			$this->_resources[$index]->setData($data);
		}
		if ($whole !== []) {
			$this->removeResourcesAt($whole);
			$removed++;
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
	 * Reads the copy of the color profile as a profile, where the resource is held to its
	 * definition ({@see isHeldToDefinition()}): one of a length its header does not state
	 * is reported whole, as a resource holding more than it is defined to.
	 * @return ?TICCProfile The profile, or null where there is none to read.
	 */
	protected function readProfileCopy(): ?TICCProfile
	{
		$resource = $this->getResource(TPhotoshopResource::ICCProfile);
		return $resource === null || !self::isHeldToDefinition($resource) ? null : static::IccClass::parse($resource->getData());
	}

	/** The largest id a resource can have: a block states it in two bytes. */
	public const MaxResourceId = 0xFFFF;

	/**
	 * @var int The length of the header of a thumbnail resource: its format, its width
	 *   and height, the bytes of a row, its length unpacked and packed, the bits of a
	 *   pixel and the planes, before the JPEG.
	 */
	protected const ThumbnailHeaderLength = 28;

	/**
	 * Finds the segments of each thumbnail in JPEG that hold metadata of its own
	 * ({@see TImageFile::findPreviewMetadata()}).
	 * @param int $types The {@see PrivacyCategory} flags asked for.
	 * @return array<int, array<int, array{0: int, 1: int}>> What was
	 *   found, by the index of the resource, in the thumbnails that hold any.
	 */
	protected function findPreviewMetadata(int $types): array
	{
		$found = [];
		foreach ($this->_resources as $index => $resource) {
			if ($resource->getId() === TPhotoshopResource::Thumbnail5 || $resource->getId() === TPhotoshopResource::Thumbnail4) {
				$segments = static::ImageClass::findPreviewMetadata($resource->getData(), $types, self::ThumbnailHeaderLength);
				if ($segments !== []) {
					$found[$index] = $segments;
				}
			}
		}
		return $found;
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
	 * Packs the resources back to 8BIM bytes (without the APP13 signature), with the
	 * {@see getLooseLength() bytes that are no resource's} where the block that was read
	 * had them.
	 * @return string The 8BIM resource bytes.
	 */
	public function toBinary(): string
	{
		$out = $this->_lead;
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
			$out .= $this->_gaps[$resource] ?? '';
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
