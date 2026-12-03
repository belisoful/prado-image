<?php

/**
 * TEXIF class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/pradosoft/prado
 * @license https://github.com/pradosoft/prado/blob/master/LICENSE
 */

namespace Prado\IO\Image\Meta;

use Prado\Exceptions\TInvalidDataValueException;
use Prado\Exceptions\TIOException;
use Prado\IO\Image\IConformable;
use Prado\IO\Image\TConformanceCategory;
use Prado\IO\Image\TImageFile;
use Prado\IO\Image\IPrivacyScrubbable;
use Prado\IO\Image\TPhotoshopIRB;
use Prado\IO\Image\TPrivacyCategory;
use Prado\IO\Image\TIFF\TTIFFDataType;
use Prado\IO\Image\TIFF\TTIFFDocument;
use Prado\IO\Image\TIFF\TTIFFIfd;
use Prado\IO\Image\TIFF\TTIFFTag;
use Prado\IO\Stream\TFreeSpaceStream;
use Prado\IO\Stream\TReservedSpaceMode;
use Prado\IO\Stream\TReservedSpaceStream;
use Prado\IO\TStream;
use Prado\TComponent;

/**
 * TEXIF class.
 *
 * EXIF metadata: the {@see TTIFFDocument} TIFF structure behind a JPEG APP1 `Exif`
 * segment, a TIFF file, or a Kodak APP3 `Meta` segment, with the EXIF vocabulary on
 * top.  The named IFD accessors reach the standard directories — {@see getIfd0()},
 * {@see getExifIfd()}, {@see getGpsIfd()}, {@see getInteropIfd()}, and the
 * {@see getThumbnailIfd() IFD1} — creating them (and their pointer tags) on demand for
 * the writable ones.
 *
 * Tags are reachable by name across all groups: {@see getValueByName()} answers the
 * raw value and {@see getTextByName()} the human-readable interpretation through
 * {@see TEXIFTags}; {@see setValueByName()} writes a tag, inferring its group and
 * placing it in the right IFD.  The embedded metadata blocks are bridged to their own
 * classes: the {@see getIPTC() IPTC} record set (tag 33723), the raw
 * {@see getXmpText() XMP packet} (tag 700), the {@see getIrbData() Photoshop IRB}
 * (tag 34377), the {@see getPimData() PrintIM block} (tag 50341), and the
 * {@see getMakernoteData() makernote} (tag 37500), whose value area is pinned at its
 * original offset on rewrite so internal absolute pointers survive — the classic
 * makernote-corruption hazard of EXIF rewriters.
 *
 * The {@see getThumbnail() IFD1 JPEG thumbnail} is captured on parse and re-linked on
 * {@see toBinary()}, which recomposes the whole structure (signature included for the
 * segment forms).
 *
 * ```php
 * $exif = TEXIF::fromSegment($app1Payload);
 * $exif->getValueByName('Model');                     // 'PowerShot S45'
 * $exif->getTextByName('ExposureTime');               // '1/125 sec'
 * $exif->setValueByName('Artist', 'A. Photographer');
 * $app1 = $exif->toBinary();                          // rewrite, makernote intact
 * ```
 *
 * @author Brad Anderson <belisoful@icloud.com>
 */
class TEXIF extends TComponent implements IPrivacyScrubbable, IConformable
{
	use \Prado\IO\Image\TStreamIOTrait;

	/**
	 * @var class-string<TTIFFIfd> The class created for TIFF directories.
	 *   A subclass names its own here to have that created instead.
	 */
	public const IfdClass = TTIFFIfd::class;

	/**
	 * @var class-string<TIPTC> The class created for IPTC record sets.
	 *   A subclass names its own here to have that created instead.
	 */
	public const IptcClass = TIPTC::class;

	/**
	 * @var class-string<TPhotoshopIRB> The class created for Photoshop resource blocks.
	 *   A subclass names its own here to have that created instead.
	 */
	public const IrbClass = TPhotoshopIRB::class;

	/**
	 * @var class-string<Makernote\TMakernote> The class created for maker notes.
	 *   A subclass names its own here to have that created instead.
	 */
	public const MakernoteClass = Makernote\TMakernote::class;

	/**
	 * @var class-string<TPIM> The class created for PrintIM blocks.
	 *   A subclass names its own here to have that created instead.
	 */
	public const PrintImClass = TPIM::class;

	/**
	 * @var class-string<TTIFFDocument> The class created for TIFF documents.
	 *   A subclass names its own here to have that created instead.
	 */
	public const TiffDocumentClass = TTIFFDocument::class;

	/**
	 * @var class-string<TXMP> The class created for XMP packets.
	 *   A subclass names its own here to have that created instead.
	 */
	public const XmpClass = TXMP::class;

	/** The JPEG APP1 EXIF signature. */
	public const ExifSignature = "Exif\x00\x00";

	/** The Kodak JPEG APP3 Meta signature. */
	public const MetaSignature = "Meta\x00\x00";

	/** The IFD0 IPTC-NAA tag. */
	public const IptcTag = 33723;

	/** The IFD0 XMP packet tag. */
	public const XmpTag = 700;

	/** The IFD0 Photoshop IRB tag. */
	public const IrbTag = 34377;

	/** The IFD0 PrintIM tag. */
	public const PimTag = 50341;

	/** The EXIF-IFD makernote tag. */
	public const MakerNoteTag = 37500;

	/** The time of day the position was fixed, in the GPS directory (GPSTimeStamp). */
	public const GpsTimeStampTag = 7;

	/** The date the position was fixed, in the GPS directory (GPSDateStamp). */
	public const GpsDateStampTag = 29;

	/** The IFD1 thumbnail offset (JPEGInterchangeFormat) tag. */
	public const ThumbnailOffsetTag = 513;

	/** The IFD1 thumbnail length (JPEGInterchangeFormatLength) tag. */
	public const ThumbnailLengthTag = 514;

	/** The NewSubfileType tag: bit 0 marks a reduced-resolution version of another image. */
	public const NewSubfileTypeTag = 254;

	/** The older SubfileType tag: 2 marks a reduced-resolution image. */
	public const SubfileTypeTag = 255;

	/** @var TTIFFDocument The TIFF structure. */
	private TTIFFDocument $_tiff;

	/** @var string The segment signature ({@see ExifSignature} or {@see MetaSignature}), or '' for a TIFF file. */
	private string $_signature = self::ExifSignature;

	/** @var ?string The IFD1 JPEG thumbnail bytes. */
	private ?string $_thumbnail = null;

	/** @var ?bool Whether a holder said this is the directory of a TIFF file; null to tell by the first directory. */
	private ?bool $_isTiffFile = null;

	/** @var int How many carriers this one lies inside: 0 for one a container holds. */
	private int $_nestingDepth = 0;

	/** @var ?string The original TIFF bytes the EXIF was parsed from, for makernote decoding. */
	private ?string $_rawTiff = null;

	/**
	 * Constructs an EXIF over a TIFF structure (an empty one by default).
	 * @param ?TTIFFDocument $tiff The TIFF structure, or null to start empty.
	 */
	final public function __construct(?TTIFFDocument $tiff = null)
	{
		$this->_tiff = $tiff ?? new (static::TiffDocumentClass)();
		parent::__construct();
	}

	/**
	 * Indicates whether a segment payload carries EXIF (or Kodak Meta) data.
	 * @param string $payload The APP1/APP3 payload.
	 * @return bool Whether the payload starts with an EXIF or Meta signature.
	 */
	public static function isExifSegment(string $payload): bool
	{
		return str_starts_with($payload, self::ExifSignature) || str_starts_with($payload, self::MetaSignature);
	}

	/**
	 * Parses a JPEG APP1 `Exif` (or APP3 `Meta`) segment payload.
	 * @param string $payload The segment payload, signature included.
	 * @return false|static The parsed EXIF, or false when the signature is absent.
	 */
	public static function fromSegment(string $payload): false|static
	{
		foreach ([self::ExifSignature, self::MetaSignature] as $signature) {
			if (str_starts_with($payload, $signature)) {
				$exif = static::fromTiffString(substr($payload, strlen($signature)));
				$exif->_signature = $signature;
				return $exif;
			}
		}
		return false;
	}

	/**
	 * Parses a TIFF structure (a TIFF file's bytes, or an EXIF block without signature).
	 * @param string $bytes The TIFF bytes.
	 * @throws TIOException When the bytes are not a TIFF structure.
	 * @return static The parsed EXIF.
	 */
	public static function fromTiffString(string $bytes): static
	{
		$exif = new static(static::TiffDocumentClass::fromString($bytes, static::subIfdTags()));
		$exif->_signature = '';
		$exif->_rawTiff = $bytes;
		$exif->captureThumbnail($bytes);
		$exif->pinMakernote();
		return $exif;
	}

	/**
	 * Parses EXIF from a TIFF file.
	 * @param string $path The TIFF file path.
	 * @throws TIOException When the file cannot be read or is not a TIFF.
	 * @return static The parsed EXIF.
	 */
	public static function fromTiffFile(string $path): static
	{
		return static::fromTiffString(static::readFile($path));
	}

	/**
	 * Parses EXIF from a PSR-7 stream or stream resource, reading from the current
	 * position to the end and auto-detecting the form: a segment payload when an
	 * `Exif`/`Meta` signature leads, a bare TIFF structure otherwise.
	 * @param mixed $stream The {@see \Psr\Http\Message\StreamInterface} or PHP stream resource.
	 * @throws TIOException When the bytes are neither form, or the stream fails.
	 * @return static The parsed EXIF.
	 */
	public static function fromStream(mixed $stream): static
	{
		$bytes = static::guardStream(static fn (): string => static::sourceBytes($stream));
		if (static::isExifSegment($bytes)) {
			$exif = static::fromSegment($bytes);
			if ($exif !== false) {
				return $exif;
			}
		}
		return static::fromTiffString($bytes);
	}

	/**
	 * Lazily scans the EXIF metadata of a seekable stream holding a TIFF file (taken
	 * to start at the stream's current position): every IFD, tag, and the IFD1
	 * thumbnail are read by seeking through a {@see \Prado\IO\Stream\TBinaryStream},
	 * and the pixel strip/tile data is never touched — the metadata of an arbitrarily
	 * large file loads without materializing it.
	 *
	 * A scanned EXIF has no raw TIFF bytes, so a makernote whose format addresses the
	 * surrounding file absolutely (e.g. Canon) decodes only its inline values; the
	 * self-contained makernote forms decode fully.
	 *
	 * Pass {@see $deferStrips} true to capture the strip/tile data as deferred ranges into the
	 * still-open source, for {@see streamTo()} to copy straight through.
	 * @param mixed $stream The seekable {@see \Psr\Http\Message\StreamInterface} or PHP stream resource.
	 * @param bool $deferStrips Whether to capture strip/tile data as deferred ranges (for streaming). Default false.
	 * @throws TIOException When the stream is not seekable or not a TIFF, or its
	 *   thumbnail is longer than may be {@see TImageFile::assertHeldSize() read whole}.
	 * @return static The scanned EXIF.
	 */
	public static function scanStream(mixed $stream, bool $deferStrips = false): static
	{
		return static::guardStream(static function () use ($stream, $deferStrips): static {
			if (static::isStreamResource($stream)) {
				$stream = \Prado\IO\TStream::fromResource($stream, false);
			}
			$base = $stream instanceof \Psr\Http\Message\StreamInterface ? $stream->tell() : 0;
			$exif = new static(static::TiffDocumentClass::scanStream($stream, static::subIfdTags(), deferStrips: $deferStrips));
			$exif->_signature = '';
			$exif->pinMakernote();

			// The IFD1 JPEG thumbnail is picked up with one more seek, where it lies inside the
			// stream as the in-memory parse requires.  It is read whole and written back by
			// this class, so its length is asked of the ceiling first: the second directory
			// of a long file can state any length, and that many bytes would be allocated.
			$ifd1 = $exif->_tiff->getIfd(1);
			$offset = $ifd1?->getTagValue(self::ThumbnailOffsetTag);
			$length = $ifd1?->getTagValue(self::ThumbnailLengthTag);
			$binary = new \Prado\IO\Stream\TBinaryStream($stream);
			$binary->seek(0, SEEK_END);
			if (is_int($offset) && is_int($length) && $offset >= 0 && $length > 0 && $offset + $length <= $binary->tell() - $base) {
				TImageFile::assertHeldSize($length);
				try {
					$binary->seek($base + $offset);
					$exif->_thumbnail = $binary->readBytes($length);
				} catch (TIOException | \RuntimeException $e) {
					// A dangling thumbnail pointer is tolerated, like the in-memory parse.
				}
			}
			return $exif;
		});
	}

	/**
	 * Lazily scans the EXIF metadata of a TIFF file (see {@see scanStream()}).
	 * @param string $path The TIFF file path.
	 * @throws TIOException When the file cannot be opened or is not a TIFF.
	 * @return static The scanned EXIF.
	 */
	public static function scanFile(string $path): static
	{
		if (!static::isFilePath($path) || @is_dir($path)) {
			throw new TIOException('imagefile_unreadable', $path);
		}
		try {
			$stream = TStream::fromFile($path, 'rb');
		} catch (TIOException $e) {
			// In this library's words, as every other reader of a file says it.
			throw new TIOException('imagefile_unreadable', $path);
		}
		return static::scanStream($stream);
	}

	/**
	 * Returns the tag ids parsed as sub-IFD pointers: every SubIFD-typed tag the
	 * {@see TEXIFTags} knowledge base defines (EXIF, GPS, Interoperability, Kodak).
	 * @return int[] The sub-IFD pointer tag ids.
	 */
	protected static function subIfdTags(): array
	{
		$ids = [];
		foreach (TEXIFTags::Definitions as $tags) {
			foreach ($tags as $id => $def) {
				if ($def['type'] === 'SubIFD') {
					$ids[$id] = $id;
				}
			}
		}
		return array_values($ids);
	}

	/**
	 * Captures the IFD1 JPEG thumbnail from the original bytes.
	 * @param string $bytes The TIFF bytes.
	 */
	protected function captureThumbnail(string $bytes): void
	{
		$ifd1 = $this->_tiff->getIfd(1);
		if ($ifd1 === null) {
			return;
		}
		$offset = $ifd1->getTagValue(self::ThumbnailOffsetTag);
		$length = $ifd1->getTagValue(self::ThumbnailLengthTag);
		if (is_int($offset) && is_int($length) && $offset >= 0 && $length > 0 && $offset + $length <= strlen($bytes)) {
			$this->_thumbnail = substr($bytes, $offset, $length);
		}
	}

	/**
	 * Pins the makernote value area at its original offset for the rewrite safeguard.
	 */
	protected function pinMakernote(): void
	{
		$note = $this->getExifIfd()?->getTag(self::MakerNoteTag);
		if ($note !== null && $note->getOffset() !== null) {
			$note->setPreserveOffset(true);
		}
	}

	/**
	 * Returns the underlying TIFF structure.
	 * @return TTIFFDocument The TIFF document.
	 */
	public function getTiff(): TTIFFDocument
	{
		return $this->_tiff;
	}

	/**
	 * Indicates whether this is a Kodak APP3 `Meta` block rather than EXIF.
	 * @return bool Whether the Meta signature applies.
	 */
	public function getIsMeta(): bool
	{
		return $this->_signature === self::MetaSignature;
	}

	/**
	 * Sets whether the block composes as a Kodak APP3 `Meta` segment rather than EXIF.
	 * @param bool $value Whether to use the Meta signature.
	 */
	public function setIsMeta(bool $value): void
	{
		$this->_signature = $value ? self::MetaSignature : self::ExifSignature;
	}

	/**
	 * Returns the segment signature composed before the TIFF bytes.
	 * @return string {@see ExifSignature}, {@see MetaSignature}, or '' for a bare TIFF.
	 */
	public function getSignature(): string
	{
		return $this->_signature;
	}

	/**
	 * Sets the segment signature composed before the TIFF bytes.
	 * @param string $value {@see ExifSignature}, {@see MetaSignature}, or '' for a bare
	 *   TIFF (the TIFF-file form).
	 * @throws TInvalidDataValueException When the signature is none of those.
	 */
	public function setSignature(string $value): void
	{
		if ($value !== '' && $value !== self::ExifSignature && $value !== self::MetaSignature) {
			throw new TInvalidDataValueException('exif_signature_invalid', bin2hex($value));
		}
		$this->_signature = $value;
	}

	/**
	 * Returns the reserved private spaces within {@see toBinary()}: the maker note (tag
	 * 37500) and any other {@see TTIFFTag::setPreserveOffset() pinned} value area, as
	 * `[offset, length]` pairs indexing the bytes {@see toBinary()} returns — the ranges
	 * are shifted past the segment signature so they line up with the composed output.
	 * These feed the framework's private-space stream decorators, letting a consumer edit
	 * an EXIF block while the maker notes are protected exactly as the writer protects them.
	 * @return array<int, array{0: int, 1: int}> The reserved [offset, length] pairs.
	 */
	public function getReservedSpaces(): array
	{
		$shift = strlen($this->_signature);
		return array_map(
			static fn (array $space): array => [$space[0] + $shift, $space[1]],
			$this->_tiff->getReservedSpaces(),
		);
	}

	/**
	 * Returns the composed EXIF as a {@see TReservedSpaceStream}: the whole block stays
	 * addressable at its own offsets (so internal pointers remain valid), while the
	 * reserved private spaces are protected according to $mode -- from a read as from a
	 * write, which is the framework's doing.  No mode reads the block back whole: Clip
	 * stops before the first maker note, Fail throws there, and Skip returns the block
	 * without it, so `(string) $stream` or a copy of the stream is not the edited block.
	 * That is `$stream->getStream()`, the stream underneath.  The stream is over a copy of
	 * the composed bytes: nothing written to it reaches this object.
	 * @param string $mode A {@see TReservedSpaceMode} constant. Default Clip.
	 * @throws TIOException When the stream does not take every byte.
	 * @return TReservedSpaceStream The reserved-space view of the composed bytes.
	 */
	public function toReservedSpaceStream(string $mode = TReservedSpaceMode::Clip): TReservedSpaceStream
	{
		$bytes = $this->toBinary();
		return new TReservedSpaceStream(static::streamOf($bytes), $this->getReservedSpaces(), $mode);
	}

	/**
	 * Returns the composed EXIF as a {@see TFreeSpaceStream}: only the non-reserved bytes
	 * appear as one contiguous stream, so a consumer reads and edits around the maker
	 * notes without ever seeing them.
	 * @throws TIOException When the stream does not take every byte.
	 * @return TFreeSpaceStream The free-space view of the composed bytes.
	 */
	public function toFreeSpaceStream(): TFreeSpaceStream
	{
		$bytes = $this->toBinary();
		return new TFreeSpaceStream(static::streamOf($bytes), $this->getReservedSpaces());
	}

	/**
	 * Returns IFD0, creating it when absent.
	 * @return TTIFFIfd The first IFD.
	 */
	public function getIfd0(): TTIFFIfd
	{
		if ($this->_tiff->getIfd(0) === null) {
			$this->_tiff->addIfd(new (static::IfdClass)());
		}
		return $this->_tiff->getIfd(0);
	}

	/**
	 * Returns a sub-IFD reached by a pointer tag of IFD0 (or another parent).
	 * @param TTIFFIfd $parent The parent IFD.
	 * @param int $pointerTag The pointer tag id.
	 * @param bool $create Whether to create the sub-IFD (and pointer) when absent.
	 * @return ?TTIFFIfd The sub-IFD, or null.
	 */
	protected function subIfd(TTIFFIfd $parent, int $pointerTag, bool $create): ?TTIFFIfd
	{
		$tag = $parent->getTag($pointerTag);
		if ($tag === null) {
			if (!$create) {
				return null;
			}
			$tag = $parent->setTagValues($pointerTag, TTIFFDataType::ULong, [0]);
		}
		if ($tag->getSubIfd() === null) {
			if (!$create) {
				return null;
			}
			$tag->setSubIfd(new (static::IfdClass)());
		}
		return $tag->getSubIfd();
	}

	/**
	 * Returns the EXIF sub-IFD.
	 * @param bool $create Whether to create it when absent. Default false.
	 * @return ?TTIFFIfd The EXIF IFD, or null.
	 */
	public function getExifIfd(bool $create = false): ?TTIFFIfd
	{
		return $this->subIfd($this->getIfd0(), TTIFFDocument::ExifIfdTag, $create);
	}

	/**
	 * Returns the GPS sub-IFD.
	 * @param bool $create Whether to create it when absent. Default false.
	 * @return ?TTIFFIfd The GPS IFD, or null.
	 */
	public function getGpsIfd(bool $create = false): ?TTIFFIfd
	{
		return $this->subIfd($this->getIfd0(), TTIFFDocument::GpsIfdTag, $create);
	}

	/**
	 * Returns the Interoperability sub-IFD (inside the EXIF IFD).
	 * @param bool $create Whether to create it when absent. Default false.
	 * @return ?TTIFFIfd The Interoperability IFD, or null.
	 */
	public function getInteropIfd(bool $create = false): ?TTIFFIfd
	{
		$exif = $this->getExifIfd($create);
		return $exif === null ? null : $this->subIfd($exif, TTIFFDocument::InteropIfdTag, $create);
	}

	/**
	 * Returns the thumbnail IFD (IFD1).
	 * @param bool $create Whether to create it when absent. Default false.
	 * @return ?TTIFFIfd IFD1, or null.
	 */
	public function getThumbnailIfd(bool $create = false): ?TTIFFIfd
	{
		if ($this->_tiff->getIfd(1) === null && $create) {
			$this->getIfd0();
			$this->_tiff->addIfd(new (static::IfdClass)());
		}
		return $this->_tiff->getIfd(1);
	}

	/**
	 * Resolves a tag name to its live tag, searching IFD0/EXIF/GPS/Interoperability.
	 * @param string $name The tag name (e.g. 'Model', 'FNumber', 'GPSLatitude').
	 * @return ?TTIFFTag The tag, or null when absent or unknown.
	 */
	public function getTagByName(string $name): ?TTIFFTag
	{
		$found = TEXIFTags::findByName($name);
		if ($found === null) {
			return null;
		}
		[$group, $id] = $found;
		return $this->groupIfd($group)?->getTag($id);
	}

	/**
	 * Returns the raw value of a tag by name.
	 * @param string $name The tag name.
	 * @return mixed The value ({@see TTIFFTag::getValue()}), or null when absent.
	 */
	public function getValueByName(string $name): mixed
	{
		return $this->getTagByName($name)?->getValue();
	}

	/**
	 * Returns the human-readable text of a tag by name.
	 * @param string $name The tag name.
	 * @return ?string The interpreted text, or null when absent.
	 */
	public function getTextByName(string $name): ?string
	{
		$found = TEXIFTags::findByName($name);
		if ($found === null) {
			return null;
		}
		[$group, $id] = $found;
		$tag = $this->groupIfd($group)?->getTag($id);
		return $tag === null ? null : TEXIFTags::textValue($tag, $group, $this->_tiff->getIsBigEndian());
	}

	/**
	 * Returns the copyright holder's machine-learning intentions (Exif 3.1 tag 37511):
	 * a map of {@see TEXIFTags::LearningUsages usage} to
	 * {@see TEXIFTags::LearningIntentions indication of intention}.
	 * @return array<int, int> The usage to intention map (empty when absent).
	 */
	public function getLearningIntentions(): array
	{
		$data = $this->getExifIfd()?->getTag(37511);
		if ($data === null) {
			return [];
		}
		return TEXIFTags::decodeLearningOptOut($this->tagBytes($data), $this->_tiff->getIsBigEndian());
	}

	/**
	 * Sets (or removes, when empty) the machine-learning intentions.  The
	 * specification requires the `All / Individual usage is not specified` set (usage 0)
	 * to be present and listed first, and forbids repeating a usage; both are enforced
	 * here.
	 * @param array<int, int> $sets The usage to intention map.
	 * @throws TInvalidDataValueException When the usage 0 set is missing.
	 */
	public function setLearningIntentions(array $sets): void
	{
		if ($sets === []) {
			$this->getExifIfd()?->removeTag(37511);
			return;
		}
		if (!isset($sets[0])) {
			throw new TInvalidDataValueException('exif_learning_default_required');
		}
		$this->getExifIfd(true)->setTagValues(
			37511,
			TTIFFDataType::Undefined,
			TEXIFTags::encodeLearningOptOut($sets, $this->_tiff->getIsBigEndian()),
		);
	}

	/**
	 * Sets a tag by name, inferring its group, IFD, and data type.  A pure-ASCII string
	 * becomes an Ascii tag; a string with multibyte text becomes the EXIF 3.0 UTF-8
	 * type; both get a NUL terminator.  An integer becomes a Long; a float becomes a
	 * Rational.
	 * @param string $name The tag name.
	 * @param null|array|float|int|string $value The value; null removes the tag.
	 * @return bool Whether the name resolved and the tag was written or removed.
	 */
	public function setValueByName(string $name, null|int|float|string|array $value): bool
	{
		$found = TEXIFTags::findByName($name);
		if ($found === null) {
			return false;
		}
		[$group, $id] = $found;
		$ifd = $this->groupIfd($group, true);
		if ($ifd === null) {
			return false;
		}
		if ($value === null) {
			$ifd->removeTag($id);
			return true;
		}
		if (is_string($value)) {
			$type = preg_match('/[\x80-\xFF]/', $value) ? TTIFFDataType::Utf8 : TTIFFDataType::Ascii;
			$ifd->setTagValues($id, $type, rtrim($value, "\0") . "\0");
		} elseif (is_int($value)) {
			$ifd->setTagValues($id, TTIFFDataType::ULong, [$value]);
		} elseif (is_float($value)) {
			$den = 1000000;
			$ifd->setTagValues($id, TTIFFDataType::URational, [[(int) round($value * $den), $den]]);
		} else {
			$type = is_array($value[0] ?? null) ? TTIFFDataType::URational : TTIFFDataType::ULong;
			$ifd->setTagValues($id, $type, $value);
		}
		return true;
	}

	/**
	 * Returns the live IFD a tag group lives in.
	 * @param string $group The {@see TEXIFTags} group.
	 * @param bool $create Whether to create the IFD when absent.
	 * @return ?TTIFFIfd The IFD, or null.
	 */
	protected function groupIfd(string $group, bool $create = false): ?TTIFFIfd
	{
		return match ($group) {
			TEXIFTags::TIFF, TEXIFTags::Meta => $this->getIfd0(),
			TEXIFTags::EXIF => $this->getExifIfd($create),
			TEXIFTags::GPS => $this->getGpsIfd($create),
			TEXIFTags::Interoperability => $this->getInteropIfd($create),
			default => null,
		};
	}

	/**
	 * Returns the raw bytes of a tag value, repacking numeric sets in document order.
	 * @param TTIFFTag $tag The tag.
	 * @return string The value bytes.
	 */
	protected function tagBytes(TTIFFTag $tag): string
	{
		return TTIFFDataType::pack($tag->getType(), $tag->getValues(), $this->_tiff->getIsBigEndian());
	}

	/**
	 * Returns the embedded IPTC record set (IFD0 tag 33723).
	 * @return ?TIPTC The IPTC, or null when absent or unparsable.
	 */
	public function getIPTC(): ?TIPTC
	{
		$tag = $this->getIfd0()->getTag(self::IptcTag);
		if ($tag === null) {
			return null;
		}
		$bytes = $this->tagBytes($tag);
		$iptc = static::IptcClass::parse($bytes);
		return $iptc === false ? null : $iptc;
	}

	/**
	 * Sets (or removes, when null) the embedded IPTC record set.  A tag already holding
	 * those very bytes is left as it is, in the type it was read with.  Otherwise the tag is
	 * written as LONG, the type Photoshop gave it and the one other software expects: the
	 * datasets are a stream of bytes all the same, so they are padded with zeros to a whole
	 * number of four and stored in their own order whatever the byte order of the file.
	 * @param ?TIPTC $iptc The IPTC, or null to remove the tag.
	 */
	public function setIPTC(?TIPTC $iptc): void
	{
		$ifd0 = $this->getIfd0();
		if ($iptc === null) {
			$ifd0->removeTag(self::IptcTag);
			return;
		}
		$bytes = $iptc->toBinary(null, false);
		$tag = $ifd0->getTag(self::IptcTag);
		if ($tag !== null && $this->tagBytes($tag) === $bytes) {
			return;
		}
		$this->writeIptcBytes($bytes);
	}

	/**
	 * Writes IPTC datasets into tag 33723 as LONG.
	 * @param string $bytes The datasets.
	 */
	private function writeIptcBytes(string $bytes): void
	{
		$bytes .= str_repeat("\0", -strlen($bytes) & 3);
		$longs = unpack($this->_tiff->getIsBigEndian() ? 'N*' : 'V*', $bytes);
		$this->getIfd0()->setTagValues(self::IptcTag, TTIFFDataType::ULong, array_values((array) $longs));
	}

	//
	// ─── Conformance ─────────────────────────────────────────────────────────
	//

	/**
	 * Lists the fields the Exif specification requires of this metadata, which depends on
	 * what it describes.  The Exif block of a compressed image -- a JPEG's APP1 segment --
	 * must state how its chroma is sited and, where it has the directories, its version,
	 * component order, colour space, pixel dimensions and GPS version.  A TIFF file's own
	 * directory must state its resolution and, where it has them, the version, Flashpix
	 * version, colour space and GPS version.  An Exif block carried by any other container
	 * (PNG, WebP, HEIF, JPEG XL) has no field the specification requires of it.
	 * @return array<string, array{0: TTIFFIfd, 1: int, 2: int, 3: null|array|string}> For each
	 *   required field, by `directory:name`: the directory it belongs in, its tag id, its
	 *   type, and the value the specification gives it -- null where only the image knows.
	 */
	protected function requiredFields(): array
	{
		$ifd0 = $this->getIfd0();
		$exif = $this->getExifIfd();
		$gps = $this->getGpsIfd();
		$utf8 = false;
		foreach ([$ifd0, $exif, $gps] as $ifd) {
			foreach ($ifd?->getTags() ?? [] as $tag) {
				$utf8 = $utf8 || $tag->getType() === TTIFFDataType::Utf8;
			}
		}
		// A field of the UTF-8 type came with Exif 3.0; anything else is as old as 2.32.
		$version = ['ExifIFD:ExifVersion', 0x9000, TTIFFDataType::Undefined, $utf8 ? '0300' : '0232'];
		$colour = ['ExifIFD:ColorSpace', 0xA001, TTIFFDataType::UShort, [0xFFFF]];   // uncalibrated: nothing says otherwise
		$fields = [];
		if ($this->_signature === self::ExifSignature) {
			$fields[] = [$ifd0, 'IFD0:YCbCrPositioning', 0x0213, TTIFFDataType::UShort, [1]];
			$inExif = [
				$version,
				['ExifIFD:ComponentsConfiguration', 0x9101, TTIFFDataType::Undefined, "\x01\x02\x03\x00"],
				$colour,
				['ExifIFD:PixelXDimension', 0xA002, TTIFFDataType::ULong, null],
				['ExifIFD:PixelYDimension', 0xA003, TTIFFDataType::ULong, null],
			];
		} elseif ($this->describesTiffFile()) {
			$fields[] = [$ifd0, 'IFD0:XResolution', 282, TTIFFDataType::URational, [[72, 1]]];
			$fields[] = [$ifd0, 'IFD0:YResolution', 283, TTIFFDataType::URational, [[72, 1]]];
			$inExif = [$version, ['ExifIFD:FlashpixVersion', 0xA000, TTIFFDataType::Undefined, '0100'], $colour];
		} else {
			return [];
		}
		foreach ($exif === null ? [] : $inExif as $field) {
			$fields[] = [$exif, ...$field];
		}
		if ($gps !== null) {
			$fields[] = [$gps, 'GPS:GPSVersionID', 0x0000, TTIFFDataType::UByte, [2, 3, 0, 0]];
		}
		$required = [];
		foreach ($fields as [$ifd, $label, $id, $type, $value]) {
			$required[$label] = [$ifd, $id, $type, $value];
		}
		return $required;
	}

	/**
	 * Reports where the metadata departs from the TIFF and Exif specifications, changing
	 * nothing: the IPTC tag stored in a type other than LONG, and the
	 * {@see requiredFields() required fields} that are missing.
	 * @param int $types The {@see TConformanceCategory} flags to report. Default {@see TConformanceCategory::All}.
	 * @return array<string, string> What is wrong, by `directory:name`.
	 */
	public function validate(int $types = TConformanceCategory::All): array
	{
		$problems = [];
		$iptc = $this->getIfd0()->getTag(self::IptcTag);
		if (($types & TConformanceCategory::Type) && $iptc !== null && $iptc->getType() !== TTIFFDataType::ULong) {
			$problems['IFD0:IPTC-NAA'] = 'expected type LONG';
		}
		if ($types & TConformanceCategory::Required) {
			foreach ($this->requiredFields() as $label => [$ifd, $id]) {
				if ($ifd->getTag($id) === null) {
					$problems[$label] = 'required and missing';
				}
			}
		}
		return $problems;
	}

	/**
	 * Corrects what {@see validate()} reports: rewrites the IPTC tag as LONG, its datasets
	 * unchanged, and adds each missing required field with the value the specification
	 * gives it.  The pixel dimensions are the image's to state, so they are added by the
	 * container that holds both ({@see \Prado\IO\Image\TImageFile::conform()}).
	 * @param int $types The {@see TConformanceCategory} flags to correct. Default {@see TConformanceCategory::Safe}.
	 * @return int The number of fields rewritten or added.
	 */
	public function conform(int $types = TConformanceCategory::Safe): int
	{
		$corrected = 0;
		$iptc = $this->getIfd0()->getTag(self::IptcTag);
		if (($types & TConformanceCategory::Type) && $iptc !== null && $iptc->getType() !== TTIFFDataType::ULong) {
			$this->writeIptcBytes($this->tagBytes($iptc));
			$corrected++;
		}
		if ($types & TConformanceCategory::Required) {
			foreach ($this->requiredFields() as [$ifd, $id, $type, $value]) {
				if ($ifd->getTag($id) === null && $value !== null) {
					$ifd->setTagValues($id, $type, $value);
					$corrected++;
				}
			}
		}
		return $corrected;
	}

	/**
	 * Returns the embedded XMP packet text (IFD0 tag 700).
	 * @return ?string The XMP XML, or null when absent.
	 */
	public function getXmpText(): ?string
	{
		$tag = $this->getIfd0()->getTag(self::XmpTag);
		return $tag === null ? null : rtrim($this->tagBytes($tag), "\0");
	}

	/**
	 * Sets (or removes, when null) the embedded XMP packet text.
	 * @param ?string $xmp The XMP XML, or null to remove the tag.
	 */
	public function setXmpText(?string $xmp): void
	{
		if ($xmp === null) {
			$this->getIfd0()->removeTag(self::XmpTag);
		} else {
			$this->getIfd0()->setTagValues(self::XmpTag, TTIFFDataType::UByte, $xmp);
		}
	}

	/**
	 * Returns the embedded XMP packet parsed as a {@see TXMP} DOM.
	 * @return ?TXMP The XMP, or null when absent or unparsable.
	 */
	public function getXMP(): ?TXMP
	{
		$text = $this->getXmpText();
		if ($text === null) {
			return null;
		}
		$xmp = static::XmpClass::parse($text);
		return $xmp === false ? null : $xmp;
	}

	/**
	 * Sets (or removes, when null) the embedded XMP packet.
	 * @param ?TXMP $xmp The XMP, or null to remove the tag.
	 */
	public function setXMP(?TXMP $xmp): void
	{
		$this->setXmpText($xmp?->toPacketText());
	}

	/**
	 * Returns the embedded Photoshop IRB bytes (IFD0 tag 34377).
	 * @return ?string The IRB bytes, or null when absent.
	 */
	public function getIrbData(): ?string
	{
		$tag = $this->getIfd0()->getTag(self::IrbTag);
		return $tag === null ? null : $this->tagBytes($tag);
	}

	/**
	 * Sets (or removes, when null) the embedded Photoshop IRB bytes.
	 * @param ?string $irb The IRB bytes, or null to remove the tag.
	 */
	public function setIrbData(?string $irb): void
	{
		if ($irb === null) {
			$this->getIfd0()->removeTag(self::IrbTag);
		} else {
			$this->getIfd0()->setTagValues(self::IrbTag, TTIFFDataType::Undefined, $irb);
		}
	}

	/**
	 * Returns the embedded Photoshop image resources parsed as a {@see TPhotoshopIRB}.
	 * @return ?TPhotoshopIRB The IRB, or null when absent or unparsable.
	 */
	public function getIRB(): ?TPhotoshopIRB
	{
		$data = $this->getIrbData();
		if ($data === null) {
			return null;
		}
		$irb = static::IrbClass::parse($data);
		if ($irb === false) {
			return null;
		}
		$irb->setNestingDepth($this->_nestingDepth + 1);
		return $irb;
	}

	/**
	 * Sets (or removes, when null) the embedded Photoshop image resources.
	 * @param ?TPhotoshopIRB $irb The IRB, or null to remove the tag.
	 */
	public function setIRB(?TPhotoshopIRB $irb): void
	{
		$this->setIrbData($irb?->toBinary());
	}

	/**
	 * Returns the embedded PrintIM block bytes (IFD0 tag 50341).
	 * @return ?string The PIM bytes, or null when absent.
	 */
	public function getPimData(): ?string
	{
		$tag = $this->getIfd0()->getTag(self::PimTag);
		return $tag === null ? null : $this->tagBytes($tag);
	}

	/**
	 * Returns the embedded PrintIM block parsed as a {@see TPIM}.
	 * @return ?TPIM The PIM, or null when absent or unparsable.
	 */
	public function getPIM(): ?TPIM
	{
		$data = $this->getPimData();
		if ($data === null) {
			return null;
		}
		$pim = static::PrintImClass::parse($data, $this->_tiff->getIsBigEndian());
		return $pim === false ? null : $pim;
	}

	/**
	 * Sets (or removes, when null) the embedded PrintIM block.
	 * @param ?TPIM $pim The PIM, or null to remove the tag.
	 */
	public function setPIM(?TPIM $pim): void
	{
		if ($pim === null) {
			$this->getIfd0()->removeTag(self::PimTag);
		} else {
			$this->getIfd0()->setTagValues(self::PimTag, TTIFFDataType::Undefined, $pim->toBinary());
		}
	}

	/**
	 * Returns the raw makernote bytes (EXIF IFD tag 37500).
	 * @return ?string The makernote bytes, or null when absent.
	 */
	public function getMakernoteData(): ?string
	{
		$tag = $this->getExifIfd()?->getTag(self::MakerNoteTag);
		return $tag === null ? null : $this->tagBytes($tag);
	}

	/**
	 * Returns the original TIFF bytes the EXIF was parsed from.
	 * @return ?string The parsed-from bytes, or null for a synthesized EXIF.
	 */
	public function getRawTiff(): ?string
	{
		return $this->_rawTiff;
	}

	/**
	 * Decodes the camera makernote through the maker registry.
	 * @return ?Makernote\TMakernote The decoded makernote, or null when absent or unrecognized.
	 */
	public function getMakernote(): ?Makernote\TMakernote
	{
		return static::MakernoteClass::fromExif($this);
	}

	/**
	 * Returns the camera make (IFD0 tag 271).
	 * @return ?string The make, or null when absent.
	 */
	public function getMake(): ?string
	{
		$value = $this->getIfd0()->getTagValue(271);
		return is_string($value) ? trim($value) : null;
	}

	/**
	 * Returns the camera model (IFD0 tag 272).
	 * @return ?string The model, or null when absent.
	 */
	public function getModel(): ?string
	{
		$value = $this->getIfd0()->getTagValue(272);
		return is_string($value) ? trim($value) : null;
	}

	/**
	 * Returns the GPS latitude as signed decimal degrees (southern latitudes negative).
	 * @return ?float The latitude, or null when absent.
	 */
	public function getLatitude(): ?float
	{
		return $this->gpsCoordinate(2, 1, 'S');
	}

	/**
	 * Sets (or removes, when null) the GPS latitude from signed decimal degrees.
	 * @param ?float $degrees The latitude (-90..90), or null to remove it.
	 */
	public function setLatitude(?float $degrees): void
	{
		$this->setGpsCoordinate(2, 1, $degrees, 'N', 'S');
	}

	/**
	 * Returns the GPS longitude as signed decimal degrees (western longitudes negative).
	 * @return ?float The longitude, or null when absent.
	 */
	public function getLongitude(): ?float
	{
		return $this->gpsCoordinate(4, 3, 'W');
	}

	/**
	 * Sets (or removes, when null) the GPS longitude from signed decimal degrees.
	 * @param ?float $degrees The longitude (-180..180), or null to remove it.
	 */
	public function setLongitude(?float $degrees): void
	{
		$this->setGpsCoordinate(4, 3, $degrees, 'E', 'W');
	}

	/**
	 * Returns the GPS altitude in metres (below sea level negative).
	 * @return ?float The altitude, or null when absent.
	 */
	public function getAltitude(): ?float
	{
		$gps = $this->getGpsIfd();
		$altitude = $gps?->getTag(6)?->getRational();
		if ($altitude === null) {
			return null;
		}
		$below = ($gps->getTagValue(5) ?? 0) === 1;
		return $below ? -$altitude : $altitude;
	}

	/**
	 * Sets (or removes, when null) the GPS altitude in metres.
	 * @param ?float $metres The altitude (negative for below sea level), or null to remove it.
	 */
	public function setAltitude(?float $metres): void
	{
		if ($metres === null) {
			$this->getGpsIfd()?->removeTag(5);
			$this->getGpsIfd()?->removeTag(6);
			return;
		}
		$gps = $this->gpsIfdForWrite();
		$gps->setTagValues(5, TTIFFDataType::UByte, [$metres < 0 ? 1 : 0]);
		$gps->setTagValues(6, TTIFFDataType::URational, [[(int) round(abs($metres) * 1000), 1000]]);
	}

	/**
	 * Returns the GPS date and time as a UTC instant (tags 29 GPSDateStamp and 7
	 * GPSTimeStamp together).
	 * @return ?\DateTimeImmutable The UTC timestamp, or null when either tag is absent.
	 */
	public function getGpsTimestamp(): ?\DateTimeImmutable
	{
		$gps = $this->getGpsIfd();
		$date = $gps?->getTagValue(29);
		$time = $gps?->getTag(7);
		if (!is_string($date) || $time === null || $time->getCount() < 3) {
			return null;
		}
		$parsed = \DateTimeImmutable::createFromFormat(
			'Y:m:d H:i:s',
			// The date ends at its first NUL, as any C string does: bytes after it are padding,
			// and createFromFormat() throws a \ValueError on a string that holds one.
			sprintf('%s %02d:%02d:%02d', trim(explode("\0", $date, 2)[0]), (int) $time->getRational(0), (int) $time->getRational(1), (int) $time->getRational(2)),
			new \DateTimeZone('UTC'),
		);
		return $parsed === false ? null : $parsed;
	}

	/**
	 * Sets (or removes, when null) the GPS date and time, converted to UTC.
	 * @param ?\DateTimeInterface $timestamp The instant, or null to remove both tags.
	 */
	public function setGpsTimestamp(?\DateTimeInterface $timestamp): void
	{
		if ($timestamp === null) {
			$this->getGpsIfd()?->removeTag(7);
			$this->getGpsIfd()?->removeTag(29);
			return;
		}
		$utc = \DateTimeImmutable::createFromInterface($timestamp)->setTimezone(new \DateTimeZone('UTC'));
		$gps = $this->gpsIfdForWrite();
		$gps->setTagValues(7, TTIFFDataType::URational, [
			[(int) $utc->format('G'), 1],
			[(int) $utc->format('i'), 1],
			[(int) $utc->format('s'), 1],
		]);
		$gps->setTagValues(29, TTIFFDataType::Ascii, $utc->format('Y:m:d') . "\0");
	}

	/**
	 * Reads a degrees/minutes/seconds GPS coordinate as signed decimal degrees.
	 * @param int $valueTag The coordinate tag (2 latitude, 4 longitude).
	 * @param int $refTag The reference tag (1 or 3).
	 * @param string $negativeRef The reference letter meaning negative ('S' or 'W').
	 * @return ?float The signed decimal degrees, or null when absent.
	 */
	protected function gpsCoordinate(int $valueTag, int $refTag, string $negativeRef): ?float
	{
		$gps = $this->getGpsIfd();
		$tag = $gps?->getTag($valueTag);
		if ($tag === null || $tag->getCount() < 1) {
			return null;
		}
		$degrees = ($tag->getRational(0) ?? 0.0)
			+ ($tag->getCount() > 1 ? ($tag->getRational(1) ?? 0.0) / 60 : 0)
			+ ($tag->getCount() > 2 ? ($tag->getRational(2) ?? 0.0) / 3600 : 0);
		$ref = $gps->getTagValue($refTag);   // a letter; anything else names no hemisphere
		return is_string($ref) && strcasecmp(trim($ref), $negativeRef) === 0 ? -$degrees : $degrees;
	}

	/**
	 * Writes a signed decimal-degree coordinate as the reference letter and the
	 * degrees/minutes/seconds rationals (seconds kept to 1/10000).
	 * @param int $valueTag The coordinate tag (2 latitude, 4 longitude).
	 * @param int $refTag The reference tag (1 or 3).
	 * @param ?float $degrees The signed decimal degrees, or null to remove the pair.
	 * @param string $positiveRef The reference letter for positive values ('N' or 'E').
	 * @param string $negativeRef The reference letter for negative values ('S' or 'W').
	 */
	protected function setGpsCoordinate(int $valueTag, int $refTag, ?float $degrees, string $positiveRef, string $negativeRef): void
	{
		if ($degrees === null) {
			$this->getGpsIfd()?->removeTag($valueTag);
			$this->getGpsIfd()?->removeTag($refTag);
			return;
		}
		$gps = $this->gpsIfdForWrite();
		$absolute = abs($degrees);
		$wholeDegrees = (int) floor($absolute);
		$minutesFloat = ($absolute - $wholeDegrees) * 60;
		$wholeMinutes = (int) floor($minutesFloat);
		$seconds = ($minutesFloat - $wholeMinutes) * 60;
		$gps->setTagValues($refTag, TTIFFDataType::Ascii, ($degrees < 0 ? $negativeRef : $positiveRef) . "\0");
		$gps->setTagValues($valueTag, TTIFFDataType::URational, [
			[$wholeDegrees, 1],
			[$wholeMinutes, 1],
			[(int) round($seconds * 10000), 10000],
		]);
	}

	/**
	 * Returns the GPS IFD for writing, creating it and seeding the mandatory
	 * GPSVersionID (2.3.0.0) when absent.
	 * @return TTIFFIfd The GPS IFD.
	 */
	protected function gpsIfdForWrite(): TTIFFIfd
	{
		$gps = $this->getGpsIfd(true);
		if (!$gps->hasTag(0)) {
			$gps->setTagValues(0, TTIFFDataType::UByte, [2, 3, 0, 0]);
		}
		return $gps;
	}

	/**
	 * Returns the IFD1 JPEG thumbnail bytes.
	 * @return ?string The thumbnail JPEG, or null when absent.
	 */
	public function getThumbnail(): ?string
	{
		return $this->_thumbnail;
	}

	/**
	 * Sets (or removes, when null) the IFD1 JPEG thumbnail.
	 * @param ?string $jpegBytes The thumbnail JPEG bytes, or null to remove it.
	 */
	public function setThumbnail(?string $jpegBytes): void
	{
		$this->_thumbnail = $jpegBytes;
		if ($jpegBytes === null && ($ifd1 = $this->_tiff->getIfd(1)) !== null) {
			$ifd1->removeTag(self::ThumbnailOffsetTag);
			$ifd1->removeTag(self::ThumbnailLengthTag);
		}
	}

	//
	// ─── Privacy ─────────────────────────────────────────────────────────────
	//

	/**
	 * @var array<int, int[]> The fields each {@see TPrivacyCategory} flag removes, by tag
	 *   id.  A field is removed from whichever directory holds it: the directories of the
	 *   chain, the ones under them, and the Exif directory of each -- a list bound to the
	 *   directory a field belongs in is one a file gets round by putting it in another.
	 *   The pointers that take a whole directory with them (GPS, Interoperability) and
	 *   the maker note are fields like the rest; a thumbnail is a directory, which
	 *   {@see clearPrivateData()} removes by its place.
	 */
	protected const PrivacyTags = [
		TPrivacyCategory::Author => [
			315,     // Artist
			33432,   // Copyright
			40093,   // XPAuthor
			42032,   // CameraOwnerName
			42039,   // Photographer (Exif 3.0)
			42040,   // ImageEditor (Exif 3.0)
			50003,   // Kodak Meta: CaptureDeviceCameraOwnerEK
			50942,   // DNG ProfileCopyright
		],
		TPrivacyCategory::Description => [
			269,     // DocumentName
			270,     // ImageDescription
			285,     // PageName
			32781,   // ImageID: the path of the image this one stands in for
			40091,   // XPTitle
			40092,   // XPComment
			40094,   // XPKeywords
			40095,   // XPSubject
			37510,   // UserComment
			40964,   // RelatedSoundFile: a file name
			42038,   // Title (Exif 3.0)
			50005,   // Kodak Meta: SceneContentGroupCaptionUserSelectGroupTitle
			50200,   // Kodak Meta: ImageContainerSourceImageDirectory
			50201,   // Kodak Meta: ImageContainerSourceImageFileName
			50202,   // Kodak Meta: ImageContainerSourceImageVolumeName
			50827,   // DNG OriginalRawFileName
			51081,   // CinemaDNG ReelName
		],
		TPrivacyCategory::CameraModel => [
			271,     // Make
			272,     // Model
			33405,   // Model2
			42034,   // LensSpecification
			42035,   // LensMake
			42036,   // LensModel
			50012,   // Kodak Meta: CaptureDeviceScannerModelAndVersion
			50708,   // DNG UniqueCameraModel
			50709,   // DNG LocalizedCameraModel
			50736,   // DNG LensInfo
		],
		TPrivacyCategory::SerialNumber => [
			42016,   // ImageUniqueID
			42033,   // BodySerialNumber
			42037,   // LensSerialNumber
			50004,   // Kodak Meta: CaptureDeviceSerialNumberCamera
			50006,   // Kodak Meta: OutputOrderInformationDealerIDNumber
			50007,   // Kodak Meta: CaptureDeviceFID
			50008,   // Kodak Meta: OutputOrderInformationEnvelopeNumber
			50020,   // Kodak Meta: DigitalProcessRollGuidElements
			50021,   // Kodak Meta: ImageContainerMetadataNumber
			50735,   // DNG CameraSerialNumber
			50781,   // DNG RawDataUniqueID
			51105,   // CinemaDNG CameraLabel
		],
		TPrivacyCategory::Timestamp => [
			306,     // DateTime
			36867,   // DateTimeOriginal
			36868,   // DateTimeDigitized
			36880,   // OffsetTime
			36881,   // OffsetTimeOriginal
			36882,   // OffsetTimeDigitized
			37520,   // SubSecTime
			37521,   // SubSecTimeOriginal
			37522,   // SubSecTimeDigitized
			50971,   // DNG PreviewDateTime
			51043,   // CinemaDNG TimeCodes
		],
		TPrivacyCategory::Software => [
			11,      // ProcessingSoftware
			305,     // Software
			316,     // HostComputer
			337,     // TargetPrinter
			42041,   // CameraFirmware
			42042,   // RAWDevelopingSoftware
			42043,   // ImageEditingSoftware
			42044,   // MetadataEditingSoftware
			50966,   // DNG PreviewApplicationName
			50967,   // DNG PreviewApplicationVersion
			50968,   // DNG PreviewSettingsName
		],
		TPrivacyCategory::Location => [
			TTIFFDocument::GpsIfdTag,   // the pointer takes the whole GPS directory with it
			33550,   // GeoTIFF ModelPixelScale
			33922,   // GeoTIFF ModelTiepoint: where on the earth the picture lies
			34264,   // GeoTIFF ModelTransformation
			34735,   // GeoTIFF GeoKeyDirectory
			34736,   // GeoTIFF GeoDoubleParams
			34737,   // GeoTIFF GeoAsciiParams
		],
		TPrivacyCategory::MakerNote => [
			self::MakerNoteTag,
			50740,   // DNGPrivateData: the maker note, kept by a converter
		],
		TPrivacyCategory::Thumbnail => [
			37724,   // ImageSourceData: Photoshop's layers, the picture as it was before it was flattened
		],
		TPrivacyCategory::Interoperability => [
			TTIFFDocument::InteropIfdTag,
		],
	];

	/**
	 * @var int[] The fields that describe the picture and stay through a scrub, beside the
	 *   ones {@see TEXIFTags} defines: the fields of TIFF 6.0 and its supplements that say
	 *   how the raster is stored and read, those of TIFF/EP, and those of DNG that a raw
	 *   converter develops the picture from.  With the fields of {@see PrivacyTags} they
	 *   are every field this class knows: any other is of unknown purpose, reported as
	 *   such and removed when that is asked for.
	 */
	protected const PictureTags = [
		// TIFF 6.0: the raster, its layout and its color
		254, 255, 263, 264, 265, 266, 280, 281, 286, 287, 288, 289, 290, 291, 292, 293, 297,
		317, 320, 321, 322, 323, 324, 325, 330, 332, 333, 334, 336, 338, 339, 340, 341, 342,
		346, 347, 512, 515, 517, 518, 519, 520, 521, 559,
		34675,   // the ICC profile
		32995, 32996, 32997, 32998,   // Matteing, DataType, ImageDepth, TileDepth
		33421, 33422, 37398, 37399,   // TIFF/EP: CFARepeatPatternDim, CFAPattern, TIFF/EPStandardID, SensingMethod
		// DNG: the version, the mosaic, the levels, the crop, the color and the profiles
		50706, 50707, 50710, 50711, 50712, 50713, 50714, 50715, 50716, 50717, 50718, 50719,
		50720, 50721, 50722, 50723, 50724, 50725, 50726, 50727, 50728, 50729, 50730, 50731,
		50732, 50733, 50734, 50737, 50738, 50739, 50741, 50778, 50779, 50780, 50829, 50830,
		50831, 50832, 50833, 50834, 50879, 50931, 50932, 50934, 50935, 50936, 50937, 50938,
		50939, 50940, 50941, 50964, 50965, 50969, 50970, 50972, 50973, 50974, 50975, 50981,
		50982, 51008, 51009, 51022, 51041, 51044, 51058, 51089, 51090, 51091, 51107, 51108,
		51109, 51110, 51111, 51112, 51125,
	];

	/** @var string The fields of the chain's directories, the ones under them and their Exif directories: one run of tag ids. */
	protected const MainSpace = 'main';

	/**
	 * @var array<int, string> The directory a pointer of the {@see MainSpace main} fields
	 *   leads to, where its fields are the same run of ids or a known run of their own.
	 *   A directory behind any other pointer holds a run of ids this class has no table
	 *   for -- the two Kodak pointers lead to such -- and each of its fields is of unknown
	 *   purpose, whatever its id would be elsewhere.
	 */
	protected const PointerSpaces = [
		TTIFFDocument::ExifIfdTag => self::MainSpace,
		TTIFFDocument::SubIfdsTag => self::MainSpace,
		TTIFFDocument::GpsIfdTag => TEXIFTags::GPS,
		TTIFFDocument::InteropIfdTag => TEXIFTags::Interoperability,
	];

	/**
	 * @var int[] The fields that hold a carrier of their own: an XMP packet, an IPTC record
	 *   set and a Photoshop resource block.  Each is read, and cleaned by category, where
	 *   the block or its container reads it: in the first directory, and in the pages of a
	 *   TIFF file after its first.  In any other directory nothing reads it, and it is an
	 *   unread carrier.
	 */
	protected const CarrierTags = [self::XmpTag, self::IptcTag, self::IrbTag];

	/** @var ?array<int, int> What each known field of the main run is to a scrub, by tag id; built when first asked. */
	private static ?array $_fieldCategories = null;

	/**
	 * Reports what the carriers held as fields of the first directory hold unread: an XMP
	 * packet, an IPTC record set and a Photoshop resource block.  In a TIFF file those
	 * fields are the file's carriers and the container answers for each.  In an Exif
	 * block inside another format this class reads them: one that reads reports what it
	 * holds unread itself, under the name of its field, and one that does not read is
	 * reported whole.
	 * @param int $types The {@see TPrivacyCategory::Unread} kinds to report. Default all three.
	 * @return array<string, string> What is unread, by name.
	 */
	public function getUnreadData(int $types = TPrivacyCategory::Unread): array
	{
		$unread = [];
		$kinds = [
			TPrivacyCategory::UnknownBlock => ['fields of unknown purpose', 'not a field this library knows'],
			TPrivacyCategory::UnreadCarrier => ['carrier fields not read', 'an XMP packet, an IPTC record set or a Photoshop resource block in a directory it is not read from'],
		];
		// A field that points at directories takes them with it when it goes, so what they
		// hold is not counted beside it: a scrub does not count it either.
		$found = [];
		$under = [];
		foreach ($this->classifyFields() as [$directory, $tag, $category]) {
			$below = isset($under[spl_object_id($directory)]);
			if (isset($kinds[$category]) && !$below) {
				$found[$category][0] = ($found[$category][0] ?? 0) + 1;
				$found[$category][1] = ($found[$category][1] ?? 0) + TTIFFDataType::getSize($tag->getType()) * $tag->getCount();
			}
			foreach ($below || isset($kinds[$category]) ? $tag->getSubIfds() : [] as $child) {
				$under[spl_object_id($child)] = true;
			}
		}
		foreach ($kinds as $category => [$name, $what]) {
			if (($types & $category) && isset($found[$category])) {
				[$count, $bytes] = $found[$category];
				$unread[$name] = sprintf('%d field%s, %d bytes: %s', $count, $count === 1 ? '' : 's', $bytes, $what);
			}
		}
		$runs = $this->_tiff->getUnownedRanges();
		if (($types & TPrivacyCategory::UnknownBlock) && $runs !== []) {
			$unread['bytes no field owns'] = sprintf('%d run%s, %d bytes: what no directory, value or block accounts for, and a write that lays the fields out afresh does not carry', count($runs), count($runs) === 1 ? '' : 's', array_sum(array_column($runs, 1)));
		}
		foreach ($this->findNestedCarriers() as $name => [$tag, $carrier]) {
			if ($carrier === null) {
				if ($types & TPrivacyCategory::UnreadCarrier) {
					$unread[$name] = sprintf('%d bytes held as a field of the Exif block, which do not read as one or lie too deep to be read', strlen($this->tagBytes($tag)));
				}
				continue;
			}
			foreach ($carrier->getUnreadData($types) as $inner => $what) {
				$unread["$name: $inner"] = $what;
			}
		}
		return $unread;
	}

	/**
	 * Finds the carriers held as fields of an Exif block and reads each.  A Photoshop
	 * resource block can hold an Exif block that holds another, without end, so one is
	 * read only down to {@see TImageFile::MaxCarrierDepth}; an XMP packet and an IPTC
	 * record set hold no carriers and are read at any depth.
	 * @return array<string, array{0: TTIFFTag, 1: null|TIPTC|TPhotoshopIRB|TXMP, 2: \Closure}> By
	 *   the name of what each field holds: the field, the carrier read from it (null where
	 *   it does not read as one, or lies too deep), and a function that writes a carrier
	 *   back to the field or, given null, removes the field.  None for the directory of a
	 *   TIFF file.
	 */
	protected function findNestedCarriers(): array
	{
		if ($this->describesTiffFile()) {
			return [];
		}
		$fields = [
			'field holding an XMP packet' => [self::XmpTag, $this->getXMP(...), $this->setXMP(...)],
			'field holding an IPTC record set' => [self::IptcTag, $this->getIPTC(...), $this->setIPTC(...)],
			'field holding a Photoshop resource block' => [self::IrbTag, $this->getIRB(...), $this->setIRB(...)],
		];
		$found = [];
		foreach ($fields as $name => [$id, $get, $set]) {
			$tag = $this->_tiff->getIfd(0)?->getTag($id);
			if ($tag !== null) {
				$tooDeep = $id === self::IrbTag && $this->_nestingDepth >= TImageFile::MaxCarrierDepth;
				$found[$name] = [$tag, $tooDeep ? null : $get(), $set];
			}
		}
		return $found;
	}

	/**
	 * Returns how many carriers this one lies inside.
	 * @return int The depth: 0 for an Exif block a container holds, 1 for one held by a
	 *   Photoshop resource block, and so on.
	 */
	public function getNestingDepth(): int
	{
		return $this->_nestingDepth;
	}

	/**
	 * States how many carriers this one lies inside, for a holder that knows: the
	 * Photoshop resource block that reads its copy of the Exif block says so.
	 * @param int $value The depth, 0 or more.
	 */
	public function setNestingDepth(int $value): void
	{
		$this->_nestingDepth = max(0, $value);
	}

	/**
	 * Removes identifying information from the EXIF block, by category, so a photo can
	 * leave a user's control without disclosing where, when, by whom, or with what it was
	 * taken.  The default clears **everything**; pass a combination of
	 * {@see TPrivacyCategory} flags to keep some categories.
	 *
	 * ```php
	 * $exif->clearPrivateData();                                       // the safe default
	 * $exif->clearPrivateData(TPrivacyCategory::Location | TPrivacyCategory::Identity);
	 * $exif->clearPrivateData(TPrivacyCategory::All & ~TPrivacyCategory::CameraModel);
	 * ```
	 *
	 * Removal is structural where a whole directory is identifying — the GPS IFD, the
	 * maker note, the IFD1 thumbnail, the Interoperability IFD — and tag-by-tag otherwise,
	 * so the block stays a well-formed EXIF and the fields that describe the picture
	 * rather than a person (exposure, colour, dimensions) are untouched.  A tag that is
	 * absent is simply skipped; the method never fails.  Every directory of the chain is
	 * gone through, not the first alone: the pages of a TIFF file after its first each
	 * state an author, a camera and a place of their own, as a thumbnail that stays can.
	 *
	 * An Exif block inside another format can hold an XMP packet, an IPTC record set and
	 * a Photoshop resource block as fields of its own; each is cleaned with the same flags
	 * and written back, and one that does not read is removed whole under
	 * {@see TPrivacyCategory::UnreadCarrier}.  A container's other carriers — its XMP, IPTC,
	 * Photoshop IRB, and a JPEG's comment — can hold the same facts and are the caller's
	 * to clear.
	 * @param int $types The {@see TPrivacyCategory} flags to remove. Default {@see TPrivacyCategory::All}.
	 * @return int The number of tags and directories removed.
	 */
	public function clearPrivateData(int $types = TPrivacyCategory::All): int
	{
		$removed = 0;
		foreach ($this->findNestedCarriers() as [$tag, $carrier, $set]) {
			if ($carrier === null) {
				if ($types & TPrivacyCategory::UnreadCarrier) {
					$this->getIfd0()->removeTag($tag->getId());
					$removed++;
				}
				continue;
			}
			$count = $carrier->clearPrivateData($types);
			if ($count > 0) {
				// A record set or a resource block left holding nothing is no field at all.
				$set($carrier instanceof \Countable && count($carrier) === 0 ? null : $carrier);
				$removed += $count;
			}
		}

		$this->getIfd0();   // a block with no directory yet has its first
		if ($types & TPrivacyCategory::Thumbnail) {
			// A thumbnail set and not yet given its directory is one too.
			$pending = $this->_tiff->getIfd(1) === null && $this->_thumbnail !== null;
			$gone = 0;
			$firstGone = false;
			for ($index = count($this->_tiff->getIfds()) - 1; $index > 0; $index--) {
				if ($this->isThumbnailIfd($index)) {
					$this->_tiff->removeIfd($index);   // the whole directory, not just the pointer pair
					$gone++;
					$firstGone = $firstGone || $index === 1;
				}
			}
			if ($firstGone || $pending) {
				$this->_thumbnail = null;
			}
			if ($gone > 0 || $pending) {
				$removed++;
			}
		}

		// Every directory is gone through, the ones after the first as well: the other
		// pages of a TIFF file, the pictures under a page, and a thumbnail that was not
		// asked to go each hold fields of their own.  A field that is removed takes the
		// directories it points at with it, and what they hold is not counted again.
		$gone = [];
		$emptied = [];
		foreach ($this->classifyFields() as [$directory, $tag, $category]) {
			$lost = isset($gone[spl_object_id($directory)]) || ($category & $types) !== 0;
			if ($lost) {
				foreach ($tag->getSubIfds() as $child) {
					$gone[spl_object_id($child)] = true;
				}
			}
			if ($lost && !isset($gone[spl_object_id($directory)])) {
				$directory->removeTag($tag->getId());
				$emptied[spl_object_id($directory)] = true;
				$removed++;
			}
		}
		if ($types & TPrivacyCategory::UnknownBlock) {
			// What no field owns goes by not being written: the block is laid out afresh.
			$removed += $this->_tiff->dropUnowned();
		}
		// A directory this left with no field is not kept for the sake of the field that
		// points at it: a pointer at an empty directory is what some readers refuse the
		// file for.  Deepest first, so a directory left holding only such a pointer goes
		// too; one the file already had empty is the file's, and stays.
		foreach ($emptied === [] ? [] : array_reverse($this->classifyFields()) as [$directory, $tag]) {
			$children = $tag->getSubIfds();
			$kept = array_filter($children, static fn (TTIFFIfd $child): bool => $child->getTags() !== [] || !isset($emptied[spl_object_id($child)]));
			if ($children !== [] && $kept === []) {
				$directory->removeTag($tag->getId());
				$emptied[spl_object_id($directory)] = true;
			}
		}

		return $removed;
	}

	/**
	 * Says what every field of the block is to a scrub: the fields of each directory of
	 * the chain and of the directories under it, a directory always after the field that
	 * points at it.
	 * @return array<int, array{0: TTIFFIfd, 1: TTIFFTag, 2: int}> For each field: the
	 *   directory holding it, the field, and what it is -- 0 for one that describes the
	 *   picture and is kept, the {@see TPrivacyCategory} flag that removes it,
	 *   {@see TPrivacyCategory::UnknownBlock} for one of no known purpose, or
	 *   {@see TPrivacyCategory::UnreadCarrier} for a {@see CarrierTags carrier} in a
	 *   directory it is not read from.
	 */
	protected function classifyFields(): array
	{
		$fields = [];
		$pending = [];
		// The carriers of the first directory are read by this class or by the container
		// of a TIFF file, which reads those of its other pages as well.
		$pages = $this->describesTiffFile();
		foreach (array_reverse($this->_tiff->getIfds(), true) as $index => $ifd) {
			$pending[] = [$ifd, self::MainSpace, $index === 0 || $pages];
		}
		while ($pending !== []) {
			[$directory, $space, $read] = array_pop($pending);
			foreach ($directory->getTags() as $id => $tag) {
				$category = static::fieldCategory($space, $id);
				if ($category === 0 && !$read && in_array($id, static::CarrierTags, true)) {
					$category = TPrivacyCategory::UnreadCarrier;
				} elseif ($category === 0 && is_string($tag->getValues()) && $tag->getCount() > 4 && static::isEnumeration($space, $id)) {
					// One of a few numbered values is what the field is for: text in its
					// place is not that field, whatever its id says.
					$category = TPrivacyCategory::UnknownBlock;
				}
				$fields[] = [$directory, $tag, $category];
				foreach ($tag->getSubIfds() as $child) {
					$pending[] = [$child, $space === self::MainSpace ? (self::PointerSpaces[$id] ?? '') : '', false];
				}
			}
		}
		return $fields;
	}

	/**
	 * Tells whether a field is defined as one of an enumeration of values.
	 * @param string $space The run of tag ids its directory holds.
	 * @param int $id The tag id.
	 * @return bool Whether {@see TEXIFTags} defines the field as a lookup.
	 */
	protected static function isEnumeration(string $space, int $id): bool
	{
		foreach ($space === self::MainSpace ? [TEXIFTags::TIFF, TEXIFTags::EXIF, TEXIFTags::Meta] : [$space] as $group) {
			if (isset(TEXIFTags::Definitions[$group][$id])) {
				return TEXIFTags::Definitions[$group][$id]['type'] === 'Lookup';
			}
		}
		return false;
	}

	/**
	 * Says what a field is to a scrub, by the run of tag ids its directory holds and its
	 * id.  Every field is one of three things: one that describes the picture, which is
	 * kept; one that identifies someone or something, which its category removes; or one
	 * of no purpose this class knows, which is reported and removed when that is asked
	 * for.  A list of what to remove alone leaves whatever it does not name in the file,
	 * and says nothing of it.
	 * @param string $space {@see MainSpace}, {@see TEXIFTags::GPS} or
	 *   {@see TEXIFTags::Interoperability}; the fields of any other directory are of no
	 *   known purpose, there being no table to know them by.
	 * @param int $id The tag id.
	 * @return int 0 for a field that is kept, else the {@see TPrivacyCategory} flag.
	 */
	protected static function fieldCategory(string $space, int $id): int
	{
		if ($space === TEXIFTags::GPS && ($id === self::GpsTimeStampTag || $id === self::GpsDateStampTag)) {
			// When the position was fixed: the directory goes whole with the position, and
			// these two go from it with the other times where only those are asked for.
			return TPrivacyCategory::Timestamp;
		}
		if ($space !== self::MainSpace) {
			return isset(TEXIFTags::Definitions[$space][$id]) ? 0 : TPrivacyCategory::UnknownBlock;
		}
		if (self::$_fieldCategories === null) {
			$categories = [];
			foreach (self::PrivacyTags as $flag => $ids) {
				$categories += array_fill_keys($ids, $flag);
			}
			foreach ([TEXIFTags::TIFF, TEXIFTags::EXIF, TEXIFTags::Meta] as $group) {
				$categories += array_fill_keys(array_keys(TEXIFTags::Definitions[$group]), 0);
			}
			self::$_fieldCategories = $categories + array_fill_keys(self::PictureTags, 0);
		}
		return self::$_fieldCategories[$id] ?? TPrivacyCategory::UnknownBlock;
	}

	/**
	 * Goes through the carriers held as fields of the directories after the first: an XMP
	 * packet, an IPTC record set and a Photoshop resource block, a page at a time and in
	 * that order within a page.  Nothing is read or copied to list them.
	 * @return \Generator<int, array{0: TTIFFIfd, 1: TTIFFTag, 2: string}> For each field: the
	 *   page holding it, the field, and `XMP`, `IPTC` or `Photoshop`.
	 */
	protected function pageCarrierFields(): \Generator
	{
		foreach ($this->_tiff->getIfds() as $index => $page) {
			foreach ($index === 0 ? [] : [self::XmpTag => 'XMP', self::IptcTag => 'IPTC', self::IrbTag => 'Photoshop'] as $id => $kind) {
				$tag = $page->getTag($id);
				if ($tag !== null) {
					yield [$page, $tag, $kind];
				}
			}
		}
	}

	/**
	 * Lists the carriers held as fields of the directories after the first: an XMP
	 * packet, an IPTC record set and a Photoshop resource block.  In a TIFF file those
	 * directories are its other pages, each with metadata of its own, which the accessors
	 * of this class do not reach: they read the first directory.  A file has as many
	 * pages as it has, so the list is as long as the caller says and no longer, and the
	 * bytes of a field are had by asking: listed with its bytes, every field was held
	 * twice for as long as the list was.
	 * @param int $limit The most fields to list. Default all of them.
	 * @return array<int, array{0: string, 1: \Closure, 2: \Closure}> For each field: `XMP`,
	 *   `IPTC` or `Photoshop`, a function that returns its bytes, and a function that
	 *   writes new bytes to the field in the type it had or, given null or none, removes it.
	 */
	public function getPageCarriers(int $limit = PHP_INT_MAX): array
	{
		$carriers = [];
		foreach ($this->pageCarrierFields() as [$page, $tag, $kind]) {
			if (count($carriers) >= $limit) {
				break;
			}
			$id = $tag->getId();
			$carriers[] = [
				$kind,
				fn (): string => $id === self::XmpTag ? rtrim($this->tagBytes($tag), "\0") : $this->tagBytes($tag),
				function (?string $bytes) use ($page, $id, $tag): void {
					if ($bytes === null || $bytes === '') {
						$page->removeTag($id);
						return;
					}
					$size = TTIFFDataType::getSize($tag->getType());
					$bytes .= str_repeat("\0", ($size - strlen($bytes) % $size) % $size);
					$page->setTagValues($id, $tag->getType(), TTIFFDataType::unpack($tag->getType(), $bytes, $this->_tiff->getIsBigEndian()));
				},
			];
		}
		return $carriers;
	}

	/**
	 * Counts the {@see getPageCarriers() carrier fields of the pages after the first} that
	 * lie past the first of them, without listing or reading any.
	 * @param int $skip How many of the first to leave out. Default none.
	 * @return array{0: int, 1: int} How many fields there are past those, and their bytes together.
	 */
	public function countPageCarriers(int $skip = 0): array
	{
		$count = 0;
		$bytes = 0;
		foreach ($this->pageCarrierFields() as $place => [, $tag]) {
			if ($place >= $skip) {
				$count++;
				$bytes += TTIFFDataType::getSize($tag->getType()) * $tag->getCount();
			}
		}
		return [$count, $bytes];
	}

	/**
	 * Removes the {@see getPageCarriers() carrier fields of the pages after the first} that
	 * lie past the first of them: the ones a holder that reads only so many has not read.
	 * @param int $skip How many of the first to leave. Default none.
	 * @return int How many fields were removed.
	 */
	public function removePageCarriers(int $skip = 0): int
	{
		$removed = 0;
		// A field is asked for by its id as its turn comes, so removing the one in hand
		// disturbs nothing that is still to come, and no list of them is made.
		foreach ($this->pageCarrierFields() as $place => [$page, $tag]) {
			if ($place >= $skip) {
				$page->removeTag($tag->getId());
				$removed++;
			}
		}
		return $removed;
	}

	/**
	 * Indicates whether this is the directory of a TIFF file rather than an Exif block
	 * inside another format: what its holder {@see setIsTiffFile() said}, and otherwise
	 * whether it is a bare TIFF whose first directory holds a picture's strips or tiles.
	 * @return bool Whether this describes a TIFF file.
	 */
	protected function describesTiffFile(): bool
	{
		$ifd0 = $this->getIfd0();
		return $this->_isTiffFile ?? ($this->_signature === '' && ($ifd0->hasTag(273) || $ifd0->hasTag(324)));
	}

	/**
	 * States whether this is the directory of a TIFF file, for a holder that knows.  A
	 * TIFF container says so of its own, since a file with its picture in a later
	 * directory has no strips in its first to tell by.
	 * @param ?bool $value Whether it is, or null to tell by the first directory again.
	 */
	public function setIsTiffFile(?bool $value): void
	{
		$this->_isTiffFile = $value;
	}

	/**
	 * Indicates whether a directory after the first is a thumbnail.  In an Exif block the
	 * second directory is the thumbnail and that is all it can be, and any after it go
	 * with it: left behind, the next would be the second of the block as it is read again,
	 * and a second scrub would remove what the first had kept.  In a TIFF file the
	 * directories after the first are its other pages, and one is a thumbnail only when
	 * it says so itself: a reduced-resolution version of another image, by NewSubfileType
	 * or the older SubfileType.
	 * @param int $index The directory's place in the chain, 1 or more.
	 * @return bool Whether the directory holds a thumbnail.
	 */
	protected function isThumbnailIfd(int $index): bool
	{
		if (!$this->describesTiffFile()) {
			return true;   // the second is the thumbnail, and a third is nothing the block defines
		}
		$ifd = $this->_tiff->getIfd($index);
		$kind = $ifd->getTagValue(self::NewSubfileTypeTag);
		return (is_int($kind) && ($kind & 1) === 1) || $ifd->getTagValue(self::SubfileTypeTag) === 2;
	}

	/**
	 * Writes the EXIF to a target.  A bare TIFF document (no APP1 signature) streams
	 * through the TIFF document's own {@see TTIFFDocument::streamTo()}, so a scanned TIFF's
	 * deferred strips are copied straight through, the re-linked IFD1 thumbnail after it; a
	 * segment form (which must lead with its signature) is metadata-sized and composes in
	 * full first.
	 * @param mixed $target A writable {@see \Psr\Http\Message\StreamInterface} or PHP stream resource.
	 * @throws \Prado\Exceptions\TInvalidDataTypeException When the target is neither.
	 * @throws TIOException When the target stops accepting bytes.
	 * @throws TIOException When this is the directory of a TIFF file and a
	 *   field of it names strips or tiles the read could not tell apart
	 *   ({@see TTIFFDocument::getUnplacedBlocks()}); nothing is written.
	 * @return int The number of bytes written.
	 */
	public function streamTo(mixed $target): int
	{
		return static::guardStream(function () use ($target): int {
			if ($this->_signature !== '') {
				return $this->writeTo($target);
			}
			if (static::isStreamResource($target)) {
				$target = TStream::fromResource($target, false);
			}
			$this->leaveOutUnplaced();
			$pad = $this->linkThumbnail();
			$written = $this->_tiff->streamTo($target);   // refuses a target that is no stream
			if ($this->_thumbnail !== null) {
				$written += static::writeBytes($target, str_repeat("\0", $pad) . $this->_thumbnail);
			}
			return $written;
		});
	}

	/**
	 * Composes the EXIF back to bytes: the signature (for a segment form), the TIFF
	 * structure with recomputed offsets, and the re-linked IFD1 thumbnail.
	 * @throws TIOException When this is the directory of a TIFF file and a
	 *   field of it names strips or tiles the read could not tell apart
	 *   ({@see TTIFFDocument::getUnplacedBlocks()}), which a write would lose.
	 * @return string The EXIF bytes.
	 */
	public function toBinary(): string
	{
		$this->leaveOutUnplaced();
		$pad = $this->linkThumbnail();
		$bytes = $this->_tiff->toBinary();
		if ($this->_thumbnail !== null) {
			$bytes .= str_repeat("\0", $pad) . $this->_thumbnail;
		}
		return $this->_signature . $bytes;
	}

	/**
	 * Leaves out of an Exif block the fields that name strips or tiles the read could not
	 * tell apart ({@see TTIFFDocument::getUnplacedBlocks()}).  Their bytes were never the
	 * block's to carry -- they are among the {@see TTIFFDocument::getUnownedRanges() bytes no
	 * field owns}, and reported as such -- so the field alone would be written, naming a
	 * place in the new layout where something else lies.  A block that was only read
	 * composes the same way read again, and its holder writes it as it was read.  In a
	 * TIFF file such a field is the picture's, and the write is refused instead.
	 */
	protected function leaveOutUnplaced(): void
	{
		if (!$this->describesTiffFile()) {
			$this->_tiff->removeUnplacedBlocks();
		}
	}

	/**
	 * Gives the thumbnail its directory and points the directory at where the thumbnail is
	 * written: after the structure, on an even offset.  The length of the structure is
	 * asked for, not composed: laid out once to be measured and once to be written, a
	 * block was held twice, and a lazily read file was read whole to be measured.
	 * @return int The padding between the structure and the thumbnail, 0 or 1 byte; 0
	 *   where there is no thumbnail.
	 */
	protected function linkThumbnail(): int
	{
		if ($this->_thumbnail === null) {
			return 0;
		}
		$ifd1 = $this->getThumbnailIfd(true);
		$ifd1->setTagValues(self::ThumbnailLengthTag, TTIFFDataType::ULong, [strlen($this->_thumbnail)]);
		$offset = $ifd1->setTagValues(self::ThumbnailOffsetTag, TTIFFDataType::ULong, [0]);
		$length = $this->_tiff->getComposedLength();
		$offset->setValues([$length + ($length & 1)]);
		return $length & 1;
	}

	/**
	 * Composes the EXIF as a JPEG segment payload, EXIF signature included.
	 * @return string The APP1 (or APP3 Meta) payload.
	 */
	public function toSegment(): string
	{
		if ($this->_signature === '') {
			return self::ExifSignature . $this->toBinary();
		}
		return $this->toBinary();
	}
}
