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
use Prado\IO\Image\ICC\TICCProfile;
use Prado\IO\Image\TImageFile;
use Prado\IO\Image\IPrivacyScrubbable;
use Prado\IO\Image\TPhotoshopIRB;
use Prado\IO\Image\TPrivacyCategory;
use Prado\IO\Image\TSourceRange;
use Prado\IO\Image\TIFF\TTIFFDataType;
use Prado\IO\Image\TIFF\TTIFFDocument;
use Prado\IO\Image\TIFF\TTIFFIfd;
use Prado\IO\Image\TIFF\TTIFFRaster;
use Prado\IO\Image\TIFF\TTIFFTag;
use Prado\IO\Image\TSourceReader;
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
	 * @var class-string<TImageFile> The class whose rules a preview this carrier keeps is
	 *   judged by ({@see TImageFile::findPreviewMetadata()}), and so its JPEG and color-profile
	 *   classes.  A subclass names its own here to have that used instead.
	 */
	public const ImageClass = TImageFile::class;

	/**
	 * @var class-string<TICCProfile> The class color profiles are read with.
	 *   A subclass names its own here to have that used instead.
	 */
	public const IccClass = TICCProfile::class;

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

	/** @var int The denominator of the seconds of a GPS coordinate written: ten-thousandths of a second. */
	public const GpsSecondDivisor = 10000;

	/**
	 * @var array<string, int> How a packet that is not UTF-8 begins, and the bytes of one
	 *   code unit of it: the byte order marks of UTF-32 and UTF-16, and the `<` a packet
	 *   opens with in each.  The four-byte openings come first, since UTF-32 in the
	 *   low-byte-first order begins as UTF-16 does.
	 */
	protected const PacketUnits = [
		"\x00\x00\xFE\xFF" => 4,
		"\xFF\xFE\x00\x00" => 4,
		"\x00\x00\x00<" => 4,
		"<\x00\x00\x00" => 4,
		"\xFE\xFF" => 2,
		"\xFF\xFE" => 2,
		"\x00<" => 2,
		"<\x00" => 2,
	];

	/** The IFD0 Photoshop IRB tag. */
	public const IrbTag = 34377;

	/** The IFD0 PrintIM tag. */
	public const PimTag = 50341;

	/** The ICC color profile tag (InterColorProfile). */
	public const IccTag = 34675;

	/**
	 * @var int[] The fields that hold an ICC color profile: InterColorProfile, and DNG's
	 *   AsShotICCProfile and CurrentICCProfile.
	 */
	public const ProfileTags = [self::IccTag, 50831, 50833];

	/**
	 * @var int The most different color profiles held as fields of an Exif block that a
	 *   scrub reads and cleans by category ({@see getProfileFields()}), as many as a
	 *   container reads further copies of a carrier ({@see TImageFile::MaxFurtherCopies});
	 *   the fields that hold others are unread carriers.  A TIFF file's container reads
	 *   those of its directories by its own ceiling.
	 */
	public const MaxFurtherCopies = TImageFile::MaxFurtherCopies;

	/** The highest and the deepest altitude, in metres, the altitude field has room for: it counts thousandths in 32 bits. */
	public const MaxAltitude = 4294967.295;

	/** The most a Rational counted in millionths has room for, which is how {@see setValueByName()} writes a float. */
	public const MaxMillionths = 4294.967295;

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

	/** @var bool Whether a scrub clears the identifying fields of the header of the color profiles the block holds. */
	private bool $_clearProfileHeader = false;

	/** @var ?string The original TIFF bytes the EXIF was parsed from, for makernote decoding. */
	private ?string $_rawTiff = null;

	/**
	 * Constructs an EXIF over a TIFF structure (an empty one by default).  One made while
	 * a change is in progress is not kept by it ({@see TTIFFDocument::noteMade()}).
	 * @param ?TTIFFDocument $tiff The TIFF structure, or null to start empty.
	 */
	final public function __construct(?TTIFFDocument $tiff = null)
	{
		$this->_tiff = $tiff ?? new (static::TiffDocumentClass)();
		$this->_tiff::noteMade($this);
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
	 * The second directory of an Exif block is its thumbnail, and the JPEG stream it names
	 * is held as that ({@see getThumbnail()}); the second directory of a TIFF file is its
	 * second page, and the stream is that page's -- its picture, or a preview of it --
	 * carried with the page as the strips of any page are.  Read as a thumbnail, it was
	 * kept by a scrub that removed the field that named it, and left for the next.
	 * @param string $bytes The TIFF bytes.
	 * @param bool $isTiffFile Whether the bytes are a TIFF file. Default false.
	 * @throws TIOException When the bytes are not a TIFF structure.
	 * @return static The parsed EXIF.
	 */
	public static function fromTiffString(string $bytes, bool $isTiffFile = false): static
	{
		$exif = new static(static::TiffDocumentClass::fromString($bytes, static::subIfdTags(), null, $isTiffFile));
		$exif->_signature = '';
		$exif->_rawTiff = $bytes;
		if ($isTiffFile) {
			$exif->setIsTiffFile(true);
		} else {
			$exif->captureThumbnail($bytes);
		}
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
	 * @throws TIOException When the bytes are neither form, or the stream fails or holds
	 *   more than the {@see \Prado\IO\Image\TImageFile::getMaxFileSize() file ceiling}.
	 * @return static The parsed EXIF.
	 */
	public static function fromStream(mixed $stream): static
	{
		$bytes = static::boundedBytes($stream);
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
	 * surrounding file absolutely (e.g. Canon) decodes the values that lie inside the
	 * note, read from its own bytes; the self-contained makernote forms decode fully.
	 *
	 * Pass {@see $deferStrips} true to capture the strip/tile data as deferred ranges into the
	 * still-open source, for {@see streamTo()} to copy straight through.
	 * @param mixed $stream The seekable {@see \Psr\Http\Message\StreamInterface} or PHP stream resource.
	 * @param bool $deferStrips Whether to capture strip/tile data as deferred ranges (for streaming). Default false.
	 * @param bool $isTiffFile Whether the JPEG stream the second directory names is the
	 *   second page's, carried with it as its strips are, rather than a thumbnail
	 *   ({@see fromTiffString()}). Default false.
	 * @throws TIOException When the stream is not seekable or not a TIFF, or its
	 *   thumbnail is longer than may be {@see TImageFile::assertHeldSize() read whole}.
	 * @return static The scanned EXIF.
	 */
	public static function scanStream(mixed $stream, bool $deferStrips = false, bool $isTiffFile = false): static
	{
		return static::guardStream(static function () use ($stream, $deferStrips, $isTiffFile): static {
			if (static::isStreamResource($stream)) {
				$stream = \Prado\IO\TStream::fromResource($stream, false);
			}
			$base = $stream instanceof \Psr\Http\Message\StreamInterface ? $stream->tell() : 0;
			$exif = new static(static::TiffDocumentClass::scanStream($stream, static::subIfdTags(), deferStrips: $deferStrips, isFile: $isTiffFile));
			$exif->_signature = '';
			$exif->pinMakernote();
			if ($isTiffFile) {
				$exif->setIsTiffFile(true);
				return $exif;
			}

			// The IFD1 JPEG thumbnail is picked up with one more seek, where it lies inside the
			// stream as the in-memory parse requires.  It is read whole and written back by
			// this class, so its length is asked of the ceiling first: the second directory
			// of a long file can state any length, and that many bytes would be allocated.
			$ifd1 = $exif->_tiff->getIfd(1);
			$offset = $ifd1?->getTagValue(self::ThumbnailOffsetTag);
			$length = $ifd1?->getTagValue(self::ThumbnailLengthTag);
			$binary = new TSourceReader($stream);
			if (is_int($offset) && is_int($length) && $offset >= 0 && $length > 0 && $offset + $length <= TImageFile::sourceEnd($binary) - $base) {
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
	 * Lazily scans the EXIF metadata of a TIFF file (see {@see scanStream()}).  The path
	 * names a file of this machine, as {@see fromFile()}'s does.
	 * @param string $path The TIFF file path.
	 * @throws TIOException When the file cannot be opened, the path names a stream wrapper,
	 *   or it is not a TIFF.
	 * @return static The scanned EXIF.
	 */
	public static function scanFile(string $path): static
	{
		$handle = static::openFile($path);
		try {
			return static::scanStream($handle);
		} finally {
			fclose($handle);
		}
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
	 * Pins the makernote value area at its original offset for the rewrite safeguard: the
	 * note of every Exif directory, wherever it lies.  In a TIFF file each page may have
	 * one, and only the first page's was pinned: the note of the second moved, and its
	 * camera's pointers into it named other bytes.
	 */
	protected function pinMakernote(): void
	{
		foreach ($this->_tiff->getAllIfds() as $directory) {
			foreach ($directory->getTag(TTIFFDocument::ExifIfdTag)?->getNamedIfds() ?? [] as $exifIfd) {
				$note = $exifIfd->getTag(self::MakerNoteTag);
				if ($note !== null && $note->getOffset() !== null) {
					$note->setPreserveOffset(true);
				}
			}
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
	 * Sets a tag by name, inferring its group, IFD, and data type.  A field is written in
	 * a type its tag takes ({@see FieldForms}), the type the specification gives it where
	 * that leaves a choice ({@see DefinedTypes}), and the type the field already has where
	 * that holds the value: text as ASCII, or as the UTF-8 of Exif 3.0 where it is not
	 * ASCII, with a NUL terminator; a character-coded field (UserComment, the GPS
	 * processing method and area) through {@see TEXIFTags::encodeCodedString()}, in the
	 * byte order of the block; text given to a Windows field (XPTitle, XPComment, XPAuthor,
	 * XPKeywords, XPSubject) as the UTF-16LE bytes Windows stores
	 * ({@see TEXIFTags::encodeUtf16String()}); the least and the greatest sample values
	 * (SMinSampleValue, SMaxSampleValue) in the type of the samples the directory
	 * describes, as TIFF 6.0 defines them; bytes of no stated type as bytes; a whole number as a Short
	 * where it fits and a Long where it does not; a float or a number given to a field of
	 * rationals as a Rational, signed where the value or the field is.  A field this class
	 * has no form for takes text as text and numbers by their range.  A value its field
	 * cannot hold -- text for a number, a number for text, a count or a layout the field
	 * does not have -- is refused before anything changes: written anyway, the field was
	 * one a scrub then removed as of unknown purpose.
	 * @param string $name The tag name.
	 * @param null|array|float|int|string $value The value; null removes the tag.
	 * @throws TInvalidDataValueException When a float is not a number, or is more
	 *   millionths than a Rational has room for, or the field cannot hold the value.
	 * @throws TIOException When the text of a character-coded or a Windows field needs
	 *   a conversion and ext-iconv is not loaded.
	 * @return bool Whether the name resolved and the tag was written or removed.
	 */
	public function setValueByName(string $name, null|int|float|string|array $value): bool
	{
		$found = TEXIFTags::findByName($name);
		if ($found === null) {
			return false;
		}
		if (is_float($value)) {
			static::assertWithin(sprintf('The Exif field \'%s\'', $name), $value, static::MaxMillionths);
		}
		[$group, $id] = $found;
		$space = match ($group) {
			TEXIFTags::TIFF, TEXIFTags::EXIF, TEXIFTags::Meta => self::MainSpace,
			TEXIFTags::GPS, TEXIFTags::Interoperability => $group,
			default => null,
		};
		if ($space === null) {
			return false;
		}
		if ($value === null) {
			$this->groupIfd($group)?->removeTag($id);
			return true;
		}
		$kind = TEXIFTags::definition($group, $id)['type'] ?? null;
		[$type, $values] = $this->storedForm($name, $space, $id, $value, $kind, $this->groupIfd($group));
		$this->groupIfd($group, true)->setTagValues($id, $type, $values);
		return true;
	}

	/**
	 * Works out the type and the values a field set by name is stored in
	 * ({@see setValueByName()}).  Each type the value can be stored in is a candidate, and
	 * of those its field's form takes, the first that holds the value at a count and in a
	 * layout the field takes is written: the type the field has, then the one the
	 * specification gives it, then the others in the order they are listed.  A float type
	 * is written only where the field has it or is defined in it, since it does not hold
	 * every number a rational does.  The least and the greatest sample values are written
	 * in the type of the samples alone ({@see samplesType()}): TIFF 6.0 gives them no other.
	 * A rule of the form is asked of the field in a directory of its own, given the samples
	 * per pixel of the field's directory, the one field a rule of a field that can be set
	 * by name looks at.
	 * @param string $name The tag name, for the message of a refusal.
	 * @param string $space The run of tag ids the field's directory holds.
	 * @param int $id The tag id.
	 * @param array|float|int|string $value The value.
	 * @param ?string $kind The type of the field's definition ({@see TEXIFTags::Definitions}),
	 *   which says whether text is a character-coded string or a Windows field; null for
	 *   a field with no definition.
	 * @param ?TTIFFIfd $directory The directory the field is in, or null where there is none yet.
	 * @throws TInvalidDataValueException When the field cannot hold the value.
	 * @throws TIOException When the text needs a conversion and ext-iconv is not loaded.
	 * @return array{0: int, 1: array|string} The type and the values.
	 */
	protected function storedForm(string $name, string $space, int $id, int|float|string|array $value, ?string $kind, ?TTIFFIfd $directory): array
	{
		$form = static::fieldForm($space, $id);
		$candidates = static::storedCandidates($name, $value, $kind, $this->_tiff->getIsBigEndian());
		// A field there is no form for takes text as text and numbers as what they are,
		// and a Windows field takes its bytes.
		$whole = array_intersect_key($candidates, self::WholeTypes) !== [];
		$forms = $form[0] ?? ($kind === 'Utf16String' ? self::FormBytes : (is_string($value) ? ($kind === 'CodedString' ? self::FormOpaque : self::FormText) : ($whole ? self::FormInteger : self::FormReal)));
		if (is_string($value) && ($forms & self::FormOpaque) === 0) {
			// Bytes typed as numbers are a field of bytes only where bytes of no type are
			// too: a field of numbers that takes a Byte is not given the bytes of text.
			unset($candidates[TTIFFDataType::UByte]);
		}
		if ($space === self::MainSpace && in_array($id, self::SampleValueTags, true)) {
			$order = [$this->samplesType($directory ?? new (static::IfdClass)())];
		} else {
			$preferred = array_filter([$directory?->getTag($id)?->getType(), self::DefinedTypes[$space][$id] ?? null], static fn (?int $type): bool => $type !== null);
			$order = array_unique([...$preferred, ...array_keys(array_diff_key($candidates, self::FloatTypes))]);
		}
		foreach ($order as $type) {
			if (!isset($candidates[$type]) || (self::TypeForms[$type] & $forms) === 0) {
				continue;
			}
			$values = $candidates[$type];
			$count = TTIFFDataType::countOf($type, $values);
			if ($form === null || ($count >= $form[1] && $count <= $form[2] && ($form[3] === null || $this->keepsRule($form[3], $probe = $this->probeDirectory($directory), $probe->setTagValues($id, $type, $values))))) {
				return [$type, $values];
			}
		}
		throw new TInvalidDataValueException('exif_field_value_invalid', $name, get_debug_type($value));
	}

	/**
	 * Tells the type the samples of a directory's picture are numbers of, which TIFF 6.0
	 * gives the least and the greatest of them (SMinSampleValue, SMaxSampleValue): by
	 * their format (SampleFormat: unsigned, signed or floating point) and their depth
	 * (BitsPerSample), each the first value and its default where the field does not say.
	 * @param TTIFFIfd $directory The directory.
	 * @return int The {@see TTIFFDataType}: a byte, a short or a long, signed or not, a
	 *   float or a double.
	 */
	protected function samplesType(TTIFFIfd $directory): int
	{
		$bits = static::wholeNumber($directory, 258, 1);
		return match (static::wholeNumber($directory, 339, 1)) {
			3 => $bits > 32 ? TTIFFDataType::Double : TTIFFDataType::Float,
			2 => $bits > 16 ? TTIFFDataType::SLong : ($bits > 8 ? TTIFFDataType::SShort : TTIFFDataType::SByte),
			default => $bits > 16 ? TTIFFDataType::ULong : ($bits > 8 ? TTIFFDataType::UShort : TTIFFDataType::UByte),
		};
	}

	/**
	 * Makes the directory a field set by name is checked in against a rule of its form
	 * ({@see keepsRule()}): one of its own, given the samples per pixel of the directory
	 * the field will be in, which is the one field such a rule looks at.
	 * @param ?TTIFFIfd $directory The directory the field will be in, or null where there is none yet.
	 * @return TTIFFIfd The directory to check in.
	 */
	protected function probeDirectory(?TTIFFIfd $directory): TTIFFIfd
	{
		$probe = new (static::IfdClass)();
		$samples = $directory?->getTag(277);
		if ($samples !== null) {
			$probe->setTag($samples);
		}
		return $probe;
	}

	/**
	 * Lists the types a value given by name can be stored in, with the values in each, in
	 * the order they are preferred: a field that takes more than one of them is written
	 * in the first, unless its definition or its present type says otherwise.
	 * @param string $name The tag name, for the message of a refusal.
	 * @param array|float|int|string $value The value.
	 * @param ?string $kind The type of the field's definition: text given to a
	 *   `CodedString` is a character-coded string, and to a `Utf16String` the bytes of a
	 *   Windows field.
	 * @param bool $bigEndian The byte order of the block.
	 * @throws TInvalidDataValueException When a float is not a number, or is more
	 *   millionths than a Rational has room for, or text cannot be encoded as its field
	 *   stores it.
	 * @throws TIOException When the text needs a conversion and ext-iconv is not loaded.
	 * @return array<int, array|string> The values, by type.
	 */
	protected static function storedCandidates(string $name, int|float|string|array $value, ?string $kind, bool $bigEndian): array
	{
		if (is_string($value)) {
			if ($kind === 'CodedString') {
				return [TTIFFDataType::Undefined => TEXIFTags::encodeCodedString($value, null, $bigEndian)];
			}
			if ($kind === 'Utf16String') {
				$bytes = TEXIFTags::encodeUtf16String($value);
				return [TTIFFDataType::UByte => $bytes, TTIFFDataType::Undefined => $bytes];
			}
			$text = [];
			if (!preg_match('/[\x80-\xFF]/', $value)) {
				$text[TTIFFDataType::Ascii] = rtrim($value, "\0") . "\0";
			} elseif (preg_match('//u', $value)) {
				$text[TTIFFDataType::Utf8] = rtrim($value, "\0") . "\0";
			}
			return [TTIFFDataType::Undefined => $value] + $text + [TTIFFDataType::UByte => $value];
		}
		$items = is_array($value) ? array_values($value) : [$value];
		$integers = $items !== [] && array_filter($items, 'is_int') === $items;
		$candidates = [];
		if ($integers && min($items) >= 0 && max($items) <= 0xFF) {
			$candidates[TTIFFDataType::Undefined] = pack('C*', ...$items);
		}
		// A number given to a field of rationals is a rational: of a field that takes
		// either, the numbers of the specification are its rationals.
		$rationals = [];
		foreach ($items as $item) {
			if (is_float($item)) {
				static::assertWithin(sprintf('The Exif field \'%s\'', $name), $item, static::MaxMillionths);
				$rationals[] = [(int) round($item * 1000000), 1000000];
			} elseif (is_int($item)) {
				$rationals[] = [$item, 1];
			} elseif (is_array($item) && count($item) === 2 && is_int($item[0] ?? null) && is_int($item[1] ?? null)) {
				$rationals[] = [$item[0], $item[1]];
			} else {
				$rationals = null;
				break;
			}
		}
		if ($rationals !== null && $rationals !== []) {
			$numbers = array_merge(...$rationals);
			$ranges = [TTIFFDataType::URational => [0, 0xFFFFFFFF], TTIFFDataType::SRational => [-0x80000000, 0x7FFFFFFF]];
			foreach ($ranges as $type => [$low, $high]) {
				if (min($numbers) >= $low && max($numbers) <= $high) {
					$candidates[$type] = $rationals;
				}
			}
		}
		// Numbers, not pairs, are what a field of floats holds; one is written only where
		// the field has that type already ({@see storedForm()}).
		if ($items !== [] && array_filter($items, static fn (mixed $item): bool => is_int($item) || is_float($item)) === $items) {
			$reals = array_map('floatval', $items);
			$candidates[TTIFFDataType::Float] = $reals;
			$candidates[TTIFFDataType::Double] = $reals;
		}
		if ($integers) {
			$ranges = [
				TTIFFDataType::UShort => [0, 0xFFFF], TTIFFDataType::ULong => [0, 0xFFFFFFFF],
				TTIFFDataType::SShort => [-0x8000, 0x7FFF], TTIFFDataType::SLong => [-0x80000000, 0x7FFFFFFF],
				TTIFFDataType::UByte => [0, 0xFF], TTIFFDataType::SByte => [-0x80, 0x7F],
			];
			foreach ($ranges as $type => [$low, $high]) {
				if (min($items) >= $low && max($items) <= $high) {
					$candidates[$type] = $items;
				}
			}
		}
		return $candidates;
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
	 * Returns the raw bytes of a tag value, repacking numeric sets in document order.  A
	 * value a lazy read left in its source that is longer than may be read whole gives
	 * none, and the carrier it is reads as absent.
	 * @param TTIFFTag $tag The tag.
	 * @return string The value bytes.
	 */
	protected function tagBytes(TTIFFTag $tag): string
	{
		return $tag->canBeRead() ? TTIFFDataType::pack($tag->getType(), $tag->getValues(), $this->_tiff->getIsBigEndian()) : '';
	}

	/**
	 * Returns the embedded IPTC record set (IFD0 tag 33723).
	 * @return ?TIPTC The IPTC, or null when absent or unparsable.
	 */
	public function getIPTC(): ?TIPTC
	{
		$tag = $this->getIfd0()->getTag(self::IptcTag);
		if ($tag === null || !$tag->canBeRead()) {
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
	 * Writes IPTC datasets into tag 33723 as LONG.  The field is given the bytes and holds
	 * them as they are, to be written as they are whatever the byte order of the file:
	 * unpacked into numbers, a set of nine megabytes was a list of two million of them,
	 * and its copy, and no edit of the file ended in less than a fatal memory error.
	 * @param string $bytes The datasets.
	 */
	private function writeIptcBytes(string $bytes): void
	{
		$this->getIfd0()->setTagValues(self::IptcTag, TTIFFDataType::ULong, $bytes . str_repeat("\0", -strlen($bytes) & 3));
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
		if (($types & TConformanceCategory::Type) && $iptc !== null && $iptc->getType() !== TTIFFDataType::ULong && $iptc->canBeRead()) {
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
		if (($types & TConformanceCategory::Type) && $iptc !== null && $iptc->getType() !== TTIFFDataType::ULong && $iptc->canBeRead()) {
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
		return $tag === null || !$tag->canBeRead() ? null : static::trimPacket($this->tagBytes($tag));
	}

	/**
	 * Takes the padding off the end of a packet as its field holds it: the zero bytes a
	 * writer of fixed-length fields leaves after the text.  They are taken off a whole
	 * code unit at a time.  A packet in UTF-16 or UTF-32 that stores the low byte of a
	 * unit first ends its last character in zero bytes; with those cut off as padding
	 * the text was no longer whole units, and the packet read as absent.
	 * @param string $bytes The bytes of the field.
	 * @return string The packet, ending with its last code unit that is not zero.
	 */
	protected static function trimPacket(string $bytes): string
	{
		$width = 1;
		foreach (self::PacketUnits as $opening => $units) {
			if (str_starts_with($bytes, (string) $opening)) {
				$width = $units;
				break;
			}
		}
		$length = strlen(rtrim($bytes, "\0"));
		return substr($bytes, 0, $length + ($width - $length % $width) % $width);
	}

	/**
	 * Sets (or removes, when null) the embedded XMP packet text, in the type the field has
	 * ({@see carrierType()}).
	 * @param ?string $xmp The XMP XML, or null to remove the tag.
	 */
	public function setXmpText(?string $xmp): void
	{
		if ($xmp === null) {
			$this->getIfd0()->removeTag(self::XmpTag);
		} else {
			$this->getIfd0()->setTagValues(self::XmpTag, $this->carrierType(self::XmpTag), $xmp);
		}
	}

	/**
	 * Returns the type a carrier of bytes is written in: the type its field has where that
	 * is Byte or Undefined, and Byte, which TIFF and Exif define the XMP and Photoshop
	 * fields as, for a new field or one stored as anything else.  Written as Undefined, a
	 * Photoshop block that was Byte was reported by a validator after every edit.
	 * @param int $id The tag id of the field in the first directory.
	 * @return int The {@see TTIFFDataType}.
	 */
	protected function carrierType(int $id): int
	{
		$type = $this->getIfd0()->getTag($id)?->getType();
		return $type === TTIFFDataType::Undefined ? $type : TTIFFDataType::UByte;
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
		return $tag === null || !$tag->canBeRead() ? null : $this->tagBytes($tag);
	}

	/**
	 * Sets (or removes, when null) the embedded Photoshop IRB bytes, in the type the field
	 * has ({@see carrierType()}).
	 * @param ?string $irb The IRB bytes, or null to remove the tag.
	 */
	public function setIrbData(?string $irb): void
	{
		if ($irb === null) {
			$this->getIfd0()->removeTag(self::IrbTag);
		} else {
			$this->getIfd0()->setTagValues(self::IrbTag, $this->carrierType(self::IrbTag), $irb);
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
		$irb->setClearProfileHeader($this->_clearProfileHeader);
		return $irb;
	}

	/**
	 * Sets (or removes, when null) the embedded Photoshop image resources.  A block that
	 * holds nothing removes the tag as well: written, a field of no bytes reads as a
	 * block that did not parse, and the next scrub had that to remove.
	 * @param ?TPhotoshopIRB $irb The IRB, or null to remove the tag.
	 */
	public function setIRB(?TPhotoshopIRB $irb): void
	{
		$bytes = $irb?->toBinary();
		$this->setIrbData($bytes === '' ? null : $bytes);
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
	 * @throws TInvalidDataValueException When the latitude is not a number in that range.
	 */
	public function setLatitude(?float $degrees): void
	{
		static::assertWithin('GPS latitude', $degrees, 90.0);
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
	 * @throws TInvalidDataValueException When the longitude is not a number in that range.
	 */
	public function setLongitude(?float $degrees): void
	{
		static::assertWithin('GPS longitude', $degrees, 180.0);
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
	 * @throws TInvalidDataValueException When the altitude is not a number, or is more
	 *   thousandths of a metre than the field has room for.
	 */
	public function setAltitude(?float $metres): void
	{
		static::assertWithin('GPS altitude', $metres, static::MaxAltitude);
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
	 * Refuses a measure that is no number, or one outside what its field can say.  It is
	 * asked before anything is changed: converted to the whole numbers a field holds, a
	 * value that is not a number or is past every whole number is a warning of PHP's own
	 * from PHP 8.5 on, and before that was written as zero.
	 * @param string $name What the measure is, for the message.
	 * @param ?float $value The measure, or null for none.
	 * @param float $bound The most it may be, either side of zero.
	 * @throws TInvalidDataValueException When it is not a number from -$bound to $bound.
	 */
	protected static function assertWithin(string $name, ?float $value, float $bound): void
	{
		if ($value !== null && !(abs($value) <= $bound)) {
			throw new TInvalidDataValueException('exif_number_out_of_range', $name, (string) $bound, var_export($value, true));
		}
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
		// Rounded to the smallest unit written first, and only then divided: the minutes
		// and seconds taken from what floor() left of the degrees came to 59.99999 seconds,
		// which rounded to 60 -- 10.1 was written as 10 degrees, 5 minutes, 60 seconds.
		$units = (int) round(abs($degrees) * 3600 * self::GpsSecondDivisor);
		$perMinute = 60 * self::GpsSecondDivisor;
		$gps->setTagValues($refTag, TTIFFDataType::Ascii, ($degrees < 0 ? $negativeRef : $positiveRef) . "\0");
		$gps->setTagValues($valueTag, TTIFFDataType::URational, [
			[intdiv($units, 60 * $perMinute), 1],
			[intdiv($units, $perMinute) % 60, 1],
			[$units % $perMinute, self::GpsSecondDivisor],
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
	 * Returns the IFD1 JPEG thumbnail bytes.  In a TIFF file read as one
	 * ({@see fromTiffString()}) the JPEG stream the second directory names is that page's
	 * and is carried with it, as its strips are: it is read from there, where one was set
	 * no other way.
	 * @throws TIOException When the stream was left in the source by a lazy
	 *   read and is longer than may be {@see TImageFile::assertHeldSize() read whole}.
	 * @return ?string The thumbnail JPEG, or null when absent.
	 */
	public function getThumbnail(): ?string
	{
		if ($this->_thumbnail === null) {
			$block = $this->_tiff->getIfd(1)?->getTag(self::ThumbnailOffsetTag)?->getExternalData()[0] ?? null;
			if ($block instanceof TSourceRange) {
				TImageFile::assertHeldSize($block->getLength());
				return $block->read();
			}
			return $block;
		}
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
			50934,   // DNG AsShotProfileName: a name someone gave a profile, as free as any title
			50936,   // DNG ProfileName
			51081,   // CinemaDNG ReelName
		],
		TPrivacyCategory::CameraModel => [
			271,     // Make
			272,     // Model
			33405,   // Model2
			34852,   // SpectralSensitivity: text that describes the sensor of one camera
			34856,   // OECF: what was measured of that sensor, under names of the writer's choosing
			41484,   // SpatialFrequencyResponse: likewise
			41995,   // DeviceSettingDescription: the settings of one model of camera, as text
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
			41998,   // DevelopmentTypeDescription: how the picture was developed, as text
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
	 * @var int[] The fields that name the strips and tiles of a picture and their lengths
	 *   (StripOffsets, StripByteCounts, TileOffsets, TileByteCounts): kept in a TIFF file,
	 *   and in an Exif block only in the directory of its thumbnail ({@see classifyFields()}).
	 */
	protected const BlockTags = [273, 279, 324, 325];

	/**
	 * @var int[] The fields that describe the picture and stay through a scrub, beside the
	 *   ones {@see TEXIFTags} defines: the fields of TIFF 6.0 and its supplements that say
	 *   how the raster is stored and read, those of TIFF/EP, and those of DNG that a raw
	 *   converter develops the picture from.  With the fields of {@see PrivacyTags} they
	 *   are every field this class knows: any other is of unknown purpose, reported as
	 *   such and removed when that is asked for.  FreeOffsets and FreeByteCounts are not
	 *   among them ({@see UnvouchedTags}).
	 */
	protected const PictureTags = [
		// TIFF 6.0: the raster, its layout and its color
		254, 255, 263, 264, 265, 266, 280, 281, 286, 287, 290, 291, 292, 293, 297,
		317, 320, 321, 322, 323, 324, 325, 330, 332, 333, 334, 336, 338, 342,
		346, 347, 512, 515, 517, 518, 519, 520, 521, 559,
		34675,   // the ICC profile
		32995, 32996, 32997, 32998,   // Matteing, DataType, ImageDepth, TileDepth
		33421, 33422, 37398, 37399,   // TIFF/EP: CFARepeatPatternDim, CFAPattern, TIFF/EPStandardID, SensingMethod
		// DNG: the version, the mosaic, the levels, the crop, the color and the profiles
		50706, 50707, 50710, 50711, 50712, 50713, 50714, 50715, 50716, 50717, 50718, 50719,
		50720, 50721, 50722, 50723, 50724, 50725, 50726, 50727, 50728, 50729, 50730, 50731,
		50732, 50733, 50734, 50737, 50738, 50739, 50741, 50778, 50779, 50780, 50829, 50830,
		50831, 50832, 50833, 50834, 50879, 50935, 50937, 50938,
		50939, 50940, 50941, 50964, 50965, 50969, 50970, 50972, 50973, 50974, 50975, 50981,
		50982, 51008, 51009, 51022, 51041, 51044, 51058, 51089, 51090, 51091, 51107, 51108,
		51109, 51110, 51111, 51112, 51125,
	];

	/**
	 * @var int[] The fields this class has a name for and can say nothing more of: the
	 *   exposure times of a composite's source images, bytes whose layout nothing here can
	 *   check, the two calibration signatures of DNG, text of the writer's choosing that
	 *   a converter only ever compares one with the other ({@see CalibrationTags}), and
	 *   FreeOffsets and FreeByteCounts, which name bytes the file does not use.  They are
	 *   of unknown purpose like a field with no definition, reported as such and removed
	 *   when that is asked for -- the free bytes with them.
	 */
	protected const UnvouchedTags = [288, 289, 42082, 50931, 50932];

	/** The CameraCalibrationSignature field of DNG. */
	protected const CameraSignatureTag = 50931;

	/** The ProfileCalibrationSignature field of DNG. */
	protected const ProfileSignatureTag = 50932;

	/**
	 * @var int[] The CameraCalibration1 and CameraCalibration2 fields of DNG.  A converter
	 *   applies them only where the two signatures ({@see CameraSignatureTag},
	 *   {@see ProfileSignatureTag}) are the same text, a missing one being the empty text.
	 *   Where they differ the calibrations are tables the picture does not use, and are of
	 *   unknown purpose with the signatures: removed with them, the picture is developed as
	 *   it was, where the signatures removed alone would bring the calibrations into use.
	 */
	protected const CalibrationTags = [50723, 50724];

	/** A whole number of two or four bytes, signed or not: SHORT, LONG, SSHORT, SLONG, IFD. */
	protected const FormInteger = 1;

	/** A rational, signed or not, or a floating-point number. */
	protected const FormReal = 2;

	/** A number of one byte, signed or not. */
	protected const FormByte = 4;

	/** Bytes of no stated type (UNDEFINED). */
	protected const FormOpaque = 8;

	/** Text: ASCII, or the UTF-8 of Exif 3.0. */
	protected const FormText = 16;

	/** A number of more than a byte, whichever way it is stored. */
	protected const FormNumber = self::FormInteger | self::FormReal;

	/** Bytes, typed as numbers or not typed at all: writers use both for the same field. */
	protected const FormBytes = self::FormByte | self::FormOpaque;

	/** @var array<int, int> The form each TIFF data type is. */
	protected const TypeForms = [
		TTIFFDataType::UByte => self::FormByte,
		TTIFFDataType::SByte => self::FormByte,
		TTIFFDataType::Ascii => self::FormText,
		TTIFFDataType::Utf8 => self::FormText,
		TTIFFDataType::UShort => self::FormInteger,
		TTIFFDataType::SShort => self::FormInteger,
		TTIFFDataType::ULong => self::FormInteger,
		TTIFFDataType::SLong => self::FormInteger,
		TTIFFDataType::Ifd => self::FormInteger,
		TTIFFDataType::URational => self::FormReal,
		TTIFFDataType::SRational => self::FormReal,
		TTIFFDataType::Float => self::FormReal,
		TTIFFDataType::Double => self::FormReal,
		TTIFFDataType::Undefined => self::FormOpaque,
	];

	/**
	 * @var array<string, array<int, array<int, int|int[]|string>>> The
	 *   form each field a scrub keeps is kept in, by the run of tag ids its directory
	 *   holds: the forms it may be stored in, the fewest and the most values it may have,
	 *   the tag ids that is true of, and for some the name of a further rule
	 *   ({@see keepsRule()}).  A field is kept for what it says of the picture, and so is
	 *   held to saying it: stored in another type or at another length it is whatever was
	 *   put under its number, and of unknown purpose.
	 *
	 *   The types are those of TIFF 6.0, Exif 3.1 and DNG 1.7, taken as widely as writers
	 *   take them -- a short where a long is defined and the reverse, a signed number for
	 *   an unsigned one, a rational for a float -- and no wider: a number is never text.
	 *   What a number says is not judged once its type and count are right.  Every field
	 *   that is kept has its form here; one that has none is of unknown purpose.
	 */
	protected const FieldForms = [
		self::MainSpace => [
			// One whole number: a dimension, a count, one of an enumeration.
			[self::FormInteger, 1, 1, [
				254, 255, 256, 257, 259, 262, 263, 264, 265, 266, 274, 277, 278, 284, 290, 292, 293,
				296, 317, 322, 323, 332, 334, 346, 512, 513, 514, 515, 531, 32995, 32997, 32998, 37399,
				34850, 34864, 34865, 34866, 34867, 34868, 34869, 37383, 37384, 37385, 40961, 40962,
				40963, 41488, 41495, 41985, 41986, 41987, 41989, 41990, 41991, 41992, 41993, 41994,
				41996, 41997, 41999, 42000, 42001, 42002, 42080,
				50711, 50733, 50741, 50778, 50779, 50879, 50941, 50970, 50975, 51107, 51108, 51110,
				TTIFFDocument::ExifIfdTag, 50030, 50031,   // pointers, where one is set by its number
			]],
			// A few whole numbers: a pair, a triple, an area.
			[self::FormInteger, 2, 2, [297, 321, 530, 33421, 41492, 42081, 50713, 50974, 51089, 51090]],
			[self::FormInteger, 3, 3, [50937, 50981]],
			[self::FormInteger, 2, 4, [37396]],
			[self::FormInteger, 4, 4, [50829]],
			[self::FormInteger, 6, 6, [342]],
			// Whole numbers, as many as the picture has samples, strips, tiles or table entries.
			[self::FormInteger, 1, PHP_INT_MAX, [
				258, 273, 279, 280, 281, 291, 301, 324, 325, 338, 339, 517, 518, 519, 520,
				521, 559, 32996, 34855, 50712, 50717, 50830, TTIFFDocument::SubIfdsTag,
			]],
			// One number: a resolution, an exposure, a level.
			[self::FormNumber, 1, 1, [
				282, 283, 286, 287, 33434, 33437, 37122, 37377, 37378, 37379, 37380, 37381, 37382,
				37386, 37888, 37889, 37890, 37891, 37892, 37893, 41483, 41486, 41487, 41493, 41988,
				42240, 50730, 50731, 50732, 50734, 50737, 50738, 50739, 50780, 50935, 51044, 51109,
				51112,
			]],
			// A few numbers.
			[self::FormNumber, 2, 2, [318, 50718, 50719, 50720, 50729, 51091]],
			[self::FormNumber, 1, 2, [51058]],
			[self::FormNumber, 3, 3, [529]],
			[self::FormNumber, 4, 4, [51125]],
			[self::FormNumber, 6, 6, [319, 532]],
			// Numbers, as many as the picture has color planes or its tables have entries.
			[self::FormNumber, 1, PHP_INT_MAX, [
				50714, 50715, 50716, 50721, 50722, 50723, 50724, 50725, 50726, 50727, 50728, 50832,
				50834, 50938, 50939, 50940, 50964, 50965, 50982, 51041,
			]],
			// The least and the greatest of each sample, in the type of the samples, and the
			// range of the dots: no more of them than the picture has samples.
			[self::FormNumber | self::FormByte, 1, PHP_INT_MAX, [340, 341], 'samples'],
			[self::FormInteger | self::FormByte, 2, PHP_INT_MAX, [336], 'samples'],
			// Bytes of a stated length: versions and digests.
			[self::FormBytes, 4, 4, [37398, 50706, 50707]],
			[self::FormBytes, 16, 16, [50969, 50972, 50973, 51111]],
			[self::FormBytes | self::FormText, 4, 4, [36864, 40960], 'digits'],
			[self::FormBytes | self::FormInteger, 1, 4, [41728, 41729]],
			// Bytes that each name a color.
			[self::FormBytes, 4, 4, [37121], 'colors'],
			[self::FormBytes, 1, PHP_INT_MAX, [33422, 50710], 'colors'],
			[self::FormBytes, 4, PHP_INT_MAX, [41730], 'pattern'],
			// Bytes with a layout of their own.
			[self::FormBytes, 6, PHP_INT_MAX, [37511], 'intentions'],
			[self::FormBytes, 4, PHP_INT_MAX, [51008, 51009, 51022], 'opcodes'],
			[self::FormBytes, 1, PHP_INT_MAX, [self::PimTag], 'printim'],
			[self::FormBytes, 132, PHP_INT_MAX, self::ProfileTags, 'profile'],
			// What is the picture's only where the picture is of the kind that uses it.
			[self::FormInteger, 1, PHP_INT_MAX, [320], 'palette'],
			[self::FormText, 1, PHP_INT_MAX, [333], 'inks'],
			[self::FormBytes, 4, PHP_INT_MAX, [347], 'tables'],
			// The carriers, which are read and held to their own definitions by what reads them.
			[self::FormNumber | self::FormBytes | self::FormText, 0, PHP_INT_MAX, self::CarrierTags],
			// Kodak's fields of a film and its processing, whose types no public document
			// states: numbers, and a few of them.
			[self::FormNumber, 1, 16, [
				50000, 50001, 50002, 50009, 50010, 50011, 50013, 50014, 50015, 50016, 50017, 50018,
				50019, 50022, 50023, 50028, 50029, 50042, 50284, 50286,
			]],
		],
		// The fields of the GPS directory go with it under Location, and the two times under
		// Timestamp; kept, its text is the position's own and its numbers are held like any.
		TEXIFTags::GPS => [
			[self::FormBytes, 4, 4, [0]],
			[self::FormText, 1, 4, [1, 3, 9, 10, 12, 14, 16, 19, 21, 23, 25]],
			[self::FormNumber, 1, 3, [2, 4, 20, 22]],
			[self::FormByte | self::FormInteger, 1, 1, [5, 30]],
			[self::FormNumber, 1, 1, [6, 11, 13, 15, 17, 24, 26, 31]],
			[self::FormText, 1, PHP_INT_MAX, [8, 18]],
			[self::FormBytes | self::FormText, 1, PHP_INT_MAX, [27, 28]],
		],
		TEXIFTags::Interoperability => [
			[self::FormText, 1, 4, [1]],
			[self::FormBytes | self::FormText, 4, 4, [2], 'digits'],
			[self::FormText, 1, PHP_INT_MAX, [4096]],
			[self::FormInteger, 1, 1, [4097, 4098]],
		],
	];

	/**
	 * @var array<string, array<int, int>> The type the specification gives a field that
	 *   can be {@see setValueByName() set by name}, by the run of tag ids its directory
	 *   holds, where the form it is kept in ({@see FieldForms}) takes more than the one:
	 *   the whole numbers defined as Long alone, the rationals defined as signed, and the
	 *   bytes defined as Byte rather than Undefined.  A field not named here is written in
	 *   the first type of its form that holds the value: a Short, an unsigned Rational,
	 *   Undefined bytes.
	 */
	protected const DefinedTypes = [
		self::MainSpace => [
			// TIFF 6.0: the offset and the length of a JPEG stream; Exif: the sensitivities.
			513 => TTIFFDataType::ULong, 514 => TTIFFDataType::ULong,
			34865 => TTIFFDataType::ULong, 34866 => TTIFFDataType::ULong, 34867 => TTIFFDataType::ULong,
			34868 => TTIFFDataType::ULong, 34869 => TTIFFDataType::ULong,
			// Exif: the APEX values that may be below zero, the exposure bias, and the
			// readings of the surroundings that may be.
			37377 => TTIFFDataType::SRational, 37379 => TTIFFDataType::SRational, 37380 => TTIFFDataType::SRational,
			37888 => TTIFFDataType::SRational, 37891 => TTIFFDataType::SRational, 37893 => TTIFFDataType::SRational,
			// The XMP packet and the Photoshop resource block.
			self::XmpTag => TTIFFDataType::UByte, self::IrbTag => TTIFFDataType::UByte,
			// The text of the Windows fields, which Windows stores as bytes.
			40091 => TTIFFDataType::UByte, 40092 => TTIFFDataType::UByte, 40093 => TTIFFDataType::UByte,
			40094 => TTIFFDataType::UByte, 40095 => TTIFFDataType::UByte,
		],
		// The version of the GPS directory and whether an altitude is below the sea.
		TEXIFTags::GPS => [0 => TTIFFDataType::UByte, 5 => TTIFFDataType::UByte],
	];

	/** @var array<int, true> The types of whole numbers a field may be written in, as keys. */
	protected const WholeTypes = [TTIFFDataType::UShort => true, TTIFFDataType::ULong => true, TTIFFDataType::SShort => true, TTIFFDataType::SLong => true];

	/** @var array<int, true> The floating-point types, as keys. */
	protected const FloatTypes = [TTIFFDataType::Float => true, TTIFFDataType::Double => true];

	/** @var int[] The SMinSampleValue and SMaxSampleValue fields, whose type is the type of the samples. */
	protected const SampleValueTags = [340, 341];

	/**
	 * @var int[] The opcodes DNG defines for its three lists (WarpRectilinear to
	 *   WarpRectilinear2): an opcode of any other number is one no converter runs.
	 */
	protected const KnownOpcodes = [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14];

	/** The Compression field. */
	protected const CompressionTag = 259;

	/** The old way of storing a JPEG stream in a TIFF file (Compression 6), which names its stream by {@see ThumbnailOffsetTag}. */
	protected const CompressionOldJpeg = 6;

	/** @var int[] The ways of storing a picture as JPEG streams that read their tables from the JPEGTables field: JPEG, and the lossy JPEG of DNG. */
	protected const JpegCompressions = [7, 34892];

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

	/** @var ?array<string, array<int, array{0: int, 1: int, 2: int, 3: ?string}>> {@see FieldForms} by run and tag id; built when first asked. */
	private static ?array $_fieldForms = null;

	/**
	 * Reports what the carriers held as fields of the first directory hold unread: an XMP
	 * packet, an IPTC record set and a Photoshop resource block.  In a TIFF file those
	 * fields are the file's carriers and the container answers for each.  In an Exif
	 * block inside another format this class reads them: one that reads reports what it
	 * holds unread itself, under the name of its field, and one that does not read is
	 * reported whole.  So it is with the color profiles held as fields of an Exif block,
	 * in any directory: past the {@see MaxFurtherCopies} different ones that are read
	 * and cleaned by category, a field that holds one is an unread carrier.
	 * @param int $types The {@see TPrivacyCategory::Unread} kinds to report. Default all three.
	 * @return array<string, string> What is unread, by name.
	 */
	public function getUnreadData(int $types = TPrivacyCategory::Unread): array
	{
		$unread = [];
		$kinds = [
			'unknown' => [TPrivacyCategory::UnknownBlock, 'fields of unknown purpose', 'not a field this library knows'],
			'misheld' => [TPrivacyCategory::UnknownBlock, 'fields holding other than they are defined to', 'kept for the picture by their number, and stored in a type, at a length or in a layout that number does not have'],
			'carrier' => [TPrivacyCategory::UnreadCarrier, 'carrier fields not read', 'an XMP packet, an IPTC record set or a Photoshop resource block in a directory it is not read from'],
			'profile' => [TPrivacyCategory::UnreadCarrier, 'ICC profile fields past those read', sprintf('color profiles past the %d different ones that are read and cleaned by category', static::MaxFurtherCopies)],
		];
		// A field that points at directories takes them with it when it goes, so what they
		// hold is not counted beside it, unless a field that stays names them as well: a
		// scrub does not count it either.  A field is counted once, whatever roles its
		// directory is named in.
		$found = [];
		$reported = [];
		foreach ($this->classifyFields() as [$directory, $tag, $category, $misheld]) {
			$kind = match ($category) {
				TPrivacyCategory::UnknownBlock => $misheld ? 'misheld' : 'unknown',
				TPrivacyCategory::UnreadCarrier => in_array($tag->getId(), static::ProfileTags, true) ? 'profile' : 'carrier',
				default => null,
			};
			if ($kind !== null) {
				$reported[spl_object_id($tag)] ??= [$directory, $tag, $kind];
			}
		}
		$reached = $this->reachedDirectories($reported);
		foreach ($reported as [$directory, $tag, $kind]) {
			if (isset($reached[spl_object_id($directory)])) {
				$found[$kind][0] = ($found[$kind][0] ?? 0) + 1;
				$found[$kind][1] = ($found[$kind][1] ?? 0) + TTIFFDataType::getSize($tag->getType()) * $tag->getCount();
			}
		}
		foreach ($kinds as $kind => [$category, $name, $what]) {
			if (($types & $category) && isset($found[$kind])) {
				[$count, $bytes] = $found[$kind];
				$unread[$name] = sprintf('%d field%s, %d bytes: %s', $count, $count === 1 ? '' : 's', $bytes, $what);
			}
		}
		$unread += static::ImageClass::reportPreviewMetadata($this->findPreviewMetadata($types), 'thumbnail', 'the thumbnail');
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
	 * Tells whether a scrub clears the fields of the header of the color profiles the
	 * block holds that say when, on what and with what each was made
	 * ({@see TICCProfile::PrivacyHeaderFields}).
	 * @return bool Whether it does; false unless {@see setClearProfileHeader()} said so.
	 */
	public function getClearProfileHeader(): bool
	{
		return $this->_clearProfileHeader;
	}

	/**
	 * Says whether a scrub clears the fields of the header of the color profiles the
	 * block holds that say when, on what and with what each was made, each by its
	 * category, as a container's scrub does where it is asked to
	 * ({@see TImageFile::setClearProfileHeader()}), which hands its setting to the block
	 * before the block is scrubbed.  The Photoshop resource block read from a field of
	 * this one is given the same setting.
	 * @param bool $value Whether to clear them.
	 */
	public function setClearProfileHeader(bool $value): void
	{
		$this->_clearProfileHeader = $value;
	}

	/**
	 * Reports the fields of the header of the color profiles the block holds that a scrub
	 * with {@see setClearProfileHeader()} clears ({@see TICCProfile::getPrivateHeaderFields()}),
	 * whatever that setting is: those of the copy in a Photoshop resource block the block
	 * holds as a field.  It changes nothing.
	 * @param int $types The {@see TPrivacyCategory} flags to report. Default {@see TPrivacyCategory::All}.
	 * @return array<string, array<string, string>> By the place of each profile that holds
	 *   any, the name of the field that holds a carrier before the places inside it, what
	 *   each field of the header says, by its name.
	 */
	public function getProfileHeaderFields(int $types = TPrivacyCategory::All): array
	{
		$found = [];
		foreach ($this->findNestedCarriers() as $name => [, $carrier]) {
			if ($carrier instanceof TPhotoshopIRB) {
				foreach ($carrier->getProfileHeaderFields($types) as $place => $inner) {
					$found["$name: $place"] = $inner;
				}
			}
		}
		return $this->describesTiffFile() ? $found : $found + $this->getProfileFieldHeaders($types, static::MaxFurtherCopies);
	}

	/**
	 * Reports the fields of the header of the color profiles the block holds as fields
	 * ({@see getProfileFields()}) that a scrub with {@see setClearProfileHeader()} clears,
	 * each different profile once, no more than the caller says.  The scrub of an Exif
	 * block reads {@see MaxFurtherCopies} of them; a TIFF file's are its container's to
	 * report, with its own ceiling.  It changes nothing.
	 * @param int $types The {@see TPrivacyCategory} flags to report.
	 * @param int $limit The most different profiles to read.
	 * @return array<string, array<string, string>> By `ICC profile N (field T)`, the Nth
	 *   different profile and the field it was first found in, what each field of its
	 *   header says, by its name.
	 */
	public function getProfileFieldHeaders(int $types, int $limit): array
	{
		$found = [];
		$seen = [];
		foreach ($this->getProfileFields($limit) as [, $tag, $bytes, $read]) {
			$key = sha1($bytes, true);
			if (!$read || isset($seen[$key])) {
				continue;
			}
			$seen[$key] = true;
			$fields = static::IccClass::parse($bytes)?->getPrivateHeaderFields($types) ?? [];
			if ($fields !== []) {
				$found[sprintf('ICC profile %d (field %d)', count($seen), $tag->getId())] = $fields;
			}
		}
		return $found;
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
	 *
	 * A scrub of a lazily read block that is refused part of the way through -- a value
	 * it cleans that the document has no room to hold ({@see TTIFFDocument::holdValue()}), a
	 * carrier it cannot write back -- leaves the block as it was
	 * ({@see TTIFFDocument::keepChanges()}); so does one of a block read whole inside the
	 * scrub of a lazily read file.
	 * @param int $types The {@see TPrivacyCategory} flags to remove. Default {@see TPrivacyCategory::All}.
	 * @throws TIOException When the document has no room to hold what the
	 *   scrub cleans, once the block is as it was.
	 * @return int The number of tags and directories removed.
	 */
	public function clearPrivateData(int $types = TPrivacyCategory::All): int
	{
		return $this->_tiff::keepChanges(function () use ($types): int {
			$this->keepState();
			$removed = $this->clearFields($types);
			$this->_tiff->settleHeld();
			return $removed;
		}, $this->_tiff->getIsScanned());
	}

	/**
	 * Copies the TIFF structure with the block ({@see TTIFFDocument::__clone()}), so that a
	 * change to either leaves the other as it was.  A copy made while a change is in progress
	 * is not kept by it, as a new block is not ({@see TTIFFDocument::noteMade()}).
	 */
	public function __clone()
	{
		parent::__clone();
		$this->_tiff = clone $this->_tiff;
		$this->_tiff::noteMade($this);
	}

	/**
	 * Keeps the block as it is for a change in progress to put back
	 * ({@see TTIFFDocument::keepChanges()}), and its document with it.
	 */
	public function keepState(): void
	{
		if ($this->_tiff::keeps($this)) {
			$state = get_object_vars($this);
			$this->_tiff::kept(function () use ($state): void {
				foreach ($state as $name => $value) {
					$this->$name = $value;
				}
			});
		}
		$this->_tiff->keepState();
	}

	/**
	 * Removes identifying information from the block ({@see clearPrivateData()}), which
	 * undoes it where it throws.
	 * @param int $types The {@see TPrivacyCategory} flags to remove.
	 * @return int The number of tags and directories removed.
	 */
	protected function clearFields(int $types): int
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
			$removed += $this->removeThumbnails();
			$removed += $this->removeReducedSubIfds();
		}
		// A thumbnail that stays keeps its picture, without what it holds of its own; one
		// that went is not counted again, and one that cannot be made again within the
		// memory budget goes whole.
		$preview = $this->findPreviewMetadata($types);
		if (isset($preview[TImageFile::PreviewNotCut])) {
			$removed += $this->removeThumbnails();
		} elseif ($preview !== []) {
			$this->_thumbnail = static::ImageClass::cleanPreviewMetadata((string) $this->_thumbnail, $preview, $types, $removed);
		}

		// Every directory is gone through, the ones after the first as well: the other
		// pages of a TIFF file, the pictures under a page, and a thumbnail that was not
		// asked to go each hold fields of their own.  A field that is removed takes the
		// directories it points at with it, and what they hold is not counted again --
		// unless a field that stays names them too, and then they stay, and are cleaned.
		// A field of a directory named in several roles goes where any of them takes it.
		$lost = [];
		$corrected = [];
		$pointers = [];
		$fields = $this->classifyFields();
		foreach ($fields as [$directory, $tag, $category, , $keep, $space]) {
			$id = spl_object_id($tag);
			if ($space === self::MainSpace) {
				$pointers[$id] = true;   // a field of the main run, where a pointer has its role
			}
			if (($category & $types) === 0 || isset($lost[$id])) {
				continue;
			}
			if ($keep !== null) {
				$corrected[$id] ??= [$directory, $tag, $keep, $space];
				continue;
			}
			$lost[$id] = [$directory, $tag];
			unset($corrected[$id]);
		}
		$reached = $this->reachedDirectories($lost);
		$emptied = [];
		// What stays is corrected.  Values a lazy read left in the source are held once
		// they are: refused together before any is, where the file ceiling has no room.
		$corrected = array_filter($corrected, static fn (array $field): bool => isset($reached[spl_object_id($field[0])]));
		$holding = array_sum(array_map(static fn (array $field): int => $field[2][2] ?? 0, $corrected));
		if ($holding > 0) {
			$this->_tiff->assertHolds($holding);
		}
		foreach ($corrected as [$directory, $tag, $keep, $space]) {
			// What its definition takes is the picture's: only what is past it goes.
			[$type, $values] = $keep[1] === null ? $this->keptValues($space, $directory, $tag) : $keep;
			$tag->setValues([]);
			$tag->setType($type);
			$tag->setValues($values);
			$removed++;
		}
		foreach ($lost as [$directory, $tag]) {
			if (isset($reached[spl_object_id($directory)])) {
				$directory->removeTag($tag->getId());
				$emptied[spl_object_id($directory)] = true;
				$removed++;
			}
		}
		// A directory a pointer that goes names, which stays because a field that stays
		// names it too, loses what it holds in the role of the pointer: the fields that
		// role defines -- unless a pointer that stays names it in that role as well.  A
		// position that was the Interoperability directory as well was kept whole by a
		// scrub of the places.
		$roles = [];
		foreach ($fields as [$directory, $tag]) {
			$role = isset($pointers[spl_object_id($tag)]) ? (self::PointerSpaces[$tag->getId()] ?? '') : '';
			if ($role !== '' && !isset($lost[spl_object_id($tag)]) && isset($reached[spl_object_id($directory)])) {
				foreach ($tag->getNamedIfds() as $child) {
					$roles[spl_object_id($child)][$role] = true;
				}
			}
		}
		foreach ($lost as $gone => [, $tag]) {
			$role = isset($pointers[$gone]) ? (self::PointerSpaces[$tag->getId()] ?? '') : '';
			foreach (isset(TEXIFTags::Definitions[$role]) ? $tag->getNamedIfds() : [] as $child) {
				$stays = isset($reached[spl_object_id($child)]) && !isset($roles[spl_object_id($child)][$role]);
				foreach ($stays ? $child->getTags() : [] as $id => $field) {
					if (isset(TEXIFTags::Definitions[$role][$id])) {
						$child->removeTag($id);
						$emptied[spl_object_id($child)] = true;
						$removed++;
					}
				}
			}
		}
		// The color profiles the block holds as fields lose their text by category, as any
		// other profile does; a TIFF file's container cleans those of its directories.
		if (!$this->describesTiffFile()) {
			$removed += $this->cleanProfileFields($types, static::MaxFurtherCopies, $emptied);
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
			$children = $tag->getNamedIfds();
			$kept = array_filter($children, static fn (TTIFFIfd $child): bool => $child->getTags() !== [] || !isset($emptied[spl_object_id($child)]));
			if ($children !== [] && $kept === []) {
				$directory->removeTag($tag->getId());
				$emptied[spl_object_id($directory)] = true;
			}
		}

		return $removed;
	}

	/**
	 * Lists the directories a walk from the pages reaches without going through the
	 * given fields: those that stay once the fields go.  A directory that only they name
	 * goes with them, and one that a field that stays names as well stays.
	 * @param array<int, mixed> $without The fields, by object id.
	 * @return array<int, true> The directories reached, by object id.
	 */
	protected function reachedDirectories(array $without): array
	{
		$reached = [];
		$pending = $this->_tiff->getIfds();
		while ($pending !== []) {
			$directory = array_pop($pending);
			if (isset($reached[spl_object_id($directory)])) {
				continue;
			}
			$reached[spl_object_id($directory)] = true;
			foreach ($directory->getTags() as $tag) {
				if (!isset($without[spl_object_id($tag)])) {
					array_push($pending, ...$tag->getNamedIfds());
				}
			}
		}
		return $reached;
	}

	/**
	 * Says what every field of the block is to a scrub: the fields of each directory of
	 * the chain and of the directories under it, a directory always after the field that
	 * points at it.  A directory named in more than one role -- one that is the GPS
	 * directory and the Interoperability directory both -- is judged in each, and its
	 * fields listed once for each; one named by many fields in one role, once.  A field that describes the picture is kept only as what its
	 * definition makes it ({@see keptCategory()}).
	 *
	 * One of those held at more values than its definition takes, in a type it does take,
	 * is cut to the values it takes and not removed ({@see keptValues()}): they are what a
	 * reader of the picture reads, and what the other fields are judged by
	 * ({@see wholeNumber()}).  A Compression field of two values was removed whole, and
	 * a JPEG-coded TIFF lost how its strips are coded -- and the next scrub, finding the
	 * picture no longer JPEG, removed its tables as well.  So are whole numbers stored in
	 * bytes, which are written as SHORT, and JPEG tables beside segments that are no
	 * tables, which are cut out of them: other readers take either, and the picture is
	 * decoded by both.
	 * @return array<int, array{0: TTIFFIfd, 1: TTIFFTag, 2: int, 3: bool, 4: ?array{0: int, 1: null|array|string, 2?: int}, 5: string}> For each
	 *   field: the directory holding it, the field, and what it is -- 0 for one that
	 *   describes the picture and is kept, the {@see TPrivacyCategory} flag that removes it,
	 *   {@see TPrivacyCategory::UnknownBlock} for one of no known purpose, or
	 *   {@see TPrivacyCategory::UnreadCarrier} for a {@see CarrierTags carrier} in a
	 *   directory it is not read from -- whether it is of unknown purpose only for the
	 *   form it is held in, its number being one that is kept, for such a field the
	 *   type and the values it keeps where it is corrected rather than removed -- for a
	 *   value a lazy read left in the source, the type, no values and the length they
	 *   come to, the values being read again when they are kept -- and the role the
	 *   directory is judged in: the run of tag ids it holds there.
	 */
	protected function classifyFields(): array
	{
		$fields = [];
		$pending = [];
		// The carriers of the first directory are read by this class or by the container
		// of a TIFF file, which reads those of its other pages as well, wherever a page is
		// held.
		$pages = $this->describesTiffFile();
		$first = $this->_tiff->getIfd(0);
		$carriers = [];
		foreach (array_reverse($this->_tiff->getIfds(), true) as $index => $ifd) {
			$pending[] = [$ifd, self::MainSpace];
			if ($index === 0 || $pages) {
				$carriers[spl_object_id($ifd)] = true;
			}
		}
		$judged = [];
		$roles = [];
		$undefined = [];
		// The color profiles of an Exif block past those that are read are unread
		// carriers; those of a TIFF file are its container's to read and report.
		$past = [];
		foreach ($pages ? [] : $this->getProfileFields(static::MaxFurtherCopies) as [, $tag, , $read]) {
			if (!$read) {
				$past[spl_object_id($tag)] = true;
			}
		}
		while ($pending !== []) {
			[$directory, $space] = array_pop($pending);
			if (isset($judged[spl_object_id($directory) . ":$space"])) {
				continue;
			}
			$judged[spl_object_id($directory) . ":$space"] = true;
			$roles[spl_object_id($directory)] = ($roles[spl_object_id($directory)] ?? 0) + 1;
			$read = isset($carriers[spl_object_id($directory)]);
			// Calibrations the two signatures withhold from the picture are no part of it.
			$unused = $space === self::MainSpace
				&& static::signatureOf($directory, self::CameraSignatureTag) !== static::signatureOf($directory, self::ProfileSignatureTag);
			foreach ($directory->getTags() as $id => $tag) {
				$category = static::fieldCategory($space, $id);
				$undefined[] = $category === TPrivacyCategory::UnknownBlock;
				$kept = $category === 0;
				$misheld = false;
				$keep = null;
				if ($kept && ((!$read && in_array($id, static::CarrierTags, true)) || isset($past[spl_object_id($tag)]))) {
					$category = TPrivacyCategory::UnreadCarrier;
				} elseif ($kept && $unused && in_array($id, static::CalibrationTags, true)) {
					$category = TPrivacyCategory::UnknownBlock;
				} elseif ($kept && !$pages && $space === self::MainSpace && in_array($id, static::BlockTags, true) && $directory !== $this->_tiff->getIfd(1)) {
					// Strips and tiles are a picture in a TIFF file, and in an Exif block only in
					// its second directory, the thumbnail stored uncompressed: anywhere else in a
					// block they name bytes of it that no reader of the picture reads.
					$category = TPrivacyCategory::UnknownBlock;
				} elseif ($kept && !($pages && $directory === $first && $id === self::IccTag)) {
					// The color profile of a TIFF file is the file's: its container reads it,
					// reports on it and cleans it, whatever the field holds.
					$category = $this->keptCategory($space, $directory, $tag, $pages);
					$misheld = $category === TPrivacyCategory::UnknownBlock;
					$keep = $misheld ? $this->keptValues($space, $directory, $tag) : null;
					if ($keep !== null && $tag->getDeferredValue() !== null) {
						// A value a lazy read left in the source is read again when it is
						// corrected: kept here, every such value was held at once.
						$keep = [$keep[0], null, TTIFFDataType::countOf($keep[0], $keep[1]) * TTIFFDataType::getSize($keep[0])];
					}
				}
				$fields[] = [$directory, $tag, $category, $misheld, $keep, $space];
				foreach ($tag->getNamedIfds() as $child) {
					$pending[] = [$child, $space === self::MainSpace ? (self::PointerSpaces[$id] ?? '') : ''];
				}
			}
		}
		// A directory named in several roles holds what each role defines: a field is of
		// no known purpose there only where no role defines it.  Judged in each, the Exif
		// fields of a directory that is the GPS directory as well were unknown to the one,
		// and the positions unknown to the other.
		if (max([0, ...$roles]) > 1) {
			$defined = [];
			foreach ($fields as $at => [, $tag]) {
				if (!$undefined[$at]) {
					$defined[spl_object_id($tag)] = true;
				}
			}
			foreach ($fields as $at => [, $tag]) {
				if ($undefined[$at] && isset($defined[spl_object_id($tag)])) {
					unset($fields[$at]);
				}
			}
		}
		return array_values($fields);
	}

	/**
	 * Returns the text of one of the two calibration signatures of a directory.
	 * @param TTIFFIfd $directory The directory.
	 * @param int $id {@see CameraSignatureTag} or {@see ProfileSignatureTag}.
	 * @return string The text; empty for a directory with no such field, as DNG reads it.
	 */
	protected static function signatureOf(TTIFFIfd $directory, int $id): string
	{
		return rtrim((string) $directory->getTag($id)?->getBytes(), "\0");
	}

	/**
	 * Says what a field that describes the picture is to a scrub, once it is looked at as
	 * well as named.  It is kept where it is what its definition makes it: stored in a
	 * type and at a length its tag takes ({@see FieldForms}), and laid out as that tag is.
	 * In any other form it is whatever was put under its number, and of unknown purpose:
	 * text under the width of the picture said nothing of the picture, and stayed through
	 * every scrub unreported.
	 *
	 * The offset and length of a JPEG stream (513, 514) are the picture only in a TIFF
	 * file that stores its picture that way.  Anywhere else they name a preview, in an
	 * Exif block the thumbnail whichever directory they stand in, and go with the
	 * thumbnails, their stream with them.
	 * @param string $space The run of tag ids the directory holds.
	 * @param TTIFFIfd $directory The directory.
	 * @param TTIFFTag $tag The field, one {@see fieldCategory()} says is kept.
	 * @param bool $pages Whether this is the directory of a TIFF file.
	 * @return int 0 for a field that is kept, else the {@see TPrivacyCategory} flag.
	 */
	protected function keptCategory(string $space, TTIFFIfd $directory, TTIFFTag $tag, bool $pages): int
	{
		$id = $tag->getId();
		if ($space === self::MainSpace && ($id === self::ThumbnailOffsetTag || $id === self::ThumbnailLengthTag)
			&& !($pages && static::wholeNumber($directory, self::CompressionTag, 1) === self::CompressionOldJpeg)) {
			return TPrivacyCategory::Thumbnail;
		}
		if ($tag->getNamesIfds()) {
			return 0;   // a pointer is the directories it leads to, whose fields are judged each
		}
		if ($space === self::MainSpace && isset(self::PointerSpaces[$id])) {
			// One that leads to no directory -- one of zero, one past the data, one at a
			// directory that does not read -- says nothing of the picture, and written back
			// it names a place in a file that holds something else there.
			return TPrivacyCategory::UnknownBlock;
		}
		$form = static::fieldForm($space, $id);
		$count = $tag->getCount();
		if ($form !== null && $count === 0 && $form[0] === self::TypeForms[$tag->getType()] && $this->saysHowBlocksAreRead($space, $directory, $id)) {
			return 0;   // what a scrub leaves of one that names no number, which holds nothing
		}
		if ($form === null || (($form[0] & (self::TypeForms[$tag->getType()] ?? 0)) === 0) || $count < $form[1] || $count > $form[2]) {
			return TPrivacyCategory::UnknownBlock;
		}
		return $form[3] === null || $this->keepsRule($form[3], $directory, $tag) ? 0 : TPrivacyCategory::UnknownBlock;
	}

	/**
	 * Tells whether a field is one the strips or tiles of its directory are read by
	 * ({@see TTIFFRaster::MeasuringTags}), in a TIFF file and beside such data.  Absent, it
	 * stands for its default; so one that is there and names no number is not removed but
	 * emptied ({@see keptValues()}).  Removed, a BitsPerSample of no use to anyone became
	 * one bit a sample, by which the next scrub cut the strip to an eighth.
	 * @param string $space The run of tag ids the directory holds.
	 * @param TTIFFIfd $directory The directory.
	 * @param int $id The tag id.
	 * @return bool Whether it is.
	 */
	protected function saysHowBlocksAreRead(string $space, TTIFFIfd $directory, int $id): bool
	{
		return $space === self::MainSpace && in_array($id, TTIFFRaster::MeasuringTags, true) && $this->holdsImageData($directory);
	}

	/**
	 * Tells whether a directory of a TIFF file holds strips or tiles.
	 * @param TTIFFIfd $directory The directory.
	 * @return bool Whether it does; never in an Exif block, whose fields describe the
	 *   picture of the file it lies in.
	 */
	protected function holdsImageData(TTIFFIfd $directory): bool
	{
		return $this->describesTiffFile()
			&& (($directory->getTag(273)?->getExternalData() ?? []) !== [] || ($directory->getTag(324)?->getExternalData() ?? []) !== []);
	}

	/**
	 * Returns the form a field that is kept is kept in.
	 * @param string $space The run of tag ids its directory holds.
	 * @param int $id The tag id.
	 * @return ?array{0: int, 1: int, 2: int, 3: ?string} The forms it may be stored in, the
	 *   fewest and the most values it may have and the name of a further rule, or null for
	 *   a field {@see FieldForms} does not name.
	 */
	protected static function fieldForm(string $space, int $id): ?array
	{
		if (self::$_fieldForms === null) {
			$forms = [];
			foreach (self::FieldForms as $run => $groups) {
				foreach ($groups as $group) {
					foreach ($group[3] as $each) {
						$forms[$run][$each] = [$group[0], $group[1], $group[2], $group[4] ?? null];
					}
				}
			}
			self::$_fieldForms = $forms;
		}
		return self::$_fieldForms[$space][$id] ?? null;
	}

	/**
	 * Returns what a field kept for the picture keeps where it is held in a form its
	 * definition does not take, and the picture is still decoded by it: the type and the
	 * values it is written with, the rest being of no known purpose and what a scrub
	 * removes of it.  Four forms are corrected rather than removed:
	 *
	 * - Whole numbers stored in bytes, where the definition takes whole numbers and not
	 *   bytes: the same numbers as SHORT (SSHORT for signed bytes).  Other readers take a
	 *   BitsPerSample stored so; removed, the picture was read as one bit a sample.
	 * - More values than the definition takes, of numbers or bytes in a type it takes and
	 *   with no layout of its own: as many as it takes.
	 * - JPEG tables of a JPEG-coded picture that hold more than tables: the tables alone
	 *   ({@see jpegTables()}).  Removed for an Adobe segment or a zero byte beside them,
	 *   no strip of the picture decoded.
	 * - A field the image data beside it is read by, in a type it does not take
	 *   ({@see saysHowBlocksAreRead()}): the numbers it names as SHORT, or no value where
	 *   it names none.  The field stays to say that its default is not meant.
	 * @param string $space The run of tag ids the directory holds.
	 * @param TTIFFIfd $directory The directory holding the field.
	 * @param TTIFFTag $tag The field, held in a form its definition does not take.
	 * @return ?array{0: int, 1: array|string} The type and the values kept; null for a
	 *   field that is removed whole.
	 */
	protected function keptValues(string $space, TTIFFIfd $directory, TTIFFTag $tag): ?array
	{
		$form = array_replace([0, 0, 0, null], (array) static::fieldForm($space, $tag->getId()));
		if ($this->saysHowBlocksAreRead($space, $directory, $tag->getId()) && ($form[0] & (self::TypeForms[$tag->getType()] ?? 0)) === 0) {
			$numbers = $tag->namesNumbers() ? array_slice($tag->getIntegers(), 0, $form[2]) : [];
			return [$tag->getType() === TTIFFDataType::SByte ? TTIFFDataType::SShort : TTIFFDataType::UShort, $numbers];
		}
		if (($space === self::MainSpace && isset(self::PointerSpaces[$tag->getId()])) || !$tag->canBeRead()) {
			// A pointer that leads to no directory keeps nothing, and neither does a value
			// a lazy read left in its source that is too long to read: what it keeps is
			// not known.  One that can be read is read, as a held one is.
			return null;
		}
		// A field with no form takes no type, and keeps nothing.
		$type = $tag->getType();
		$values = $tag->getValues();
		if (static::isWholeInBytes($form[0], $tag)) {
			$type = $type === TTIFFDataType::SByte ? TTIFFDataType::SShort : TTIFFDataType::UShort;
		}
		$held = self::TypeForms[$type] ?? 0;
		if (($form[0] & $held) === 0 || $held === self::FormText) {
			return null;
		}
		if ($form[3] === 'tables') {
			$tables = static::jpegTables($tag->getBytes(), $this->holdsImageData($directory));
			return $tables !== null && in_array(static::wholeNumber($directory, self::CompressionTag, 1), static::JpegCompressions, true)
				? [$type, $tables]
				: null;
		}
		$count = $tag->getCount();
		if ($form[3] !== null || $count < $form[1] || ($count <= $form[2] && $type === $tag->getType())) {
			return null;
		}
		return [$type, is_string($values) ? substr($values, 0, $form[2] * TTIFFDataType::getSize($type)) : array_slice($values, 0, $form[2])];
	}

	/**
	 * Tells whether a field holds whole numbers stored in bytes where its definition takes
	 * whole numbers and not bytes: a field a scrub writes as SHORT, and that is read as
	 * those numbers meanwhile.  One too long to be held as numbers
	 * ({@see TTIFFDataType::isHeldAsBytes()}) is not, and is of unknown purpose.
	 * @param int $forms The forms the definition takes.
	 * @param TTIFFTag $tag The field.
	 * @return bool Whether it is.
	 */
	protected static function isWholeInBytes(int $forms, TTIFFTag $tag): bool
	{
		return ($forms & (self::FormInteger | self::FormByte)) === self::FormInteger
			&& (self::TypeForms[$tag->getType()] ?? 0) === self::FormByte
			&& is_array($tag->getValues());
	}

	/**
	 * Gives the JPEG tables a field holds, and nothing else: the start of an image, the
	 * quantization and Huffman tables, the conditioning of an arithmetic coder and the
	 * restart interval, Adobe's segment and a bare JFIF header, which a decoder may take
	 * the colors of the picture from as it does in a strip ({@see isPictureSegment()}), and
	 * the end of an image.  Each segment is as long as its definition makes it, by the rules
	 * a JPEG file is held to ({@see TJPEG::pictureLength()}); a table segment that holds
	 * nothing like a table is left out, and so is a restart interval of one byte.  Every
	 * table is kept, used or not: what uses it is in the strips.  A segment that ends inside
	 * a table is kept whole where there is image data it may be read for, and is reported
	 * with that data ({@see TTIFFRaster::hasTablesCutShort()}); anywhere else it is left out.
	 * Any other segment but the frame and the scan that end the tables, the fill before a
	 * marker and whatever follows the tables are no part of them.  Given what it gives, it
	 * gives the same: a field that holds tables alone is kept as it is.
	 * @param string $bytes The bytes of the field.
	 * @param bool $read Whether there is image data that may be decoded with them.
	 * @return ?string The tables, or null for bytes that do not begin a JPEG stream.
	 */
	protected static function jpegTables(string $bytes, bool $read): ?string
	{
		if (!str_starts_with($bytes, "\xFF\xD8")) {
			return null;
		}
		$tables = "\xFF\xD8";
		foreach (static::ImageClass::JpegClass::tableSegments($bytes) as [$marker, $payload]) {
			$kept = match (true) {
				in_array($marker, [0xDB, 0xC4, 0xCC], true) => static::ImageClass::JpegClass::pictureLength($marker, $payload) ?? ($read ? strlen($payload) : 0),
				$marker === 0xDD, $marker === 0xEE && static::isPictureSegment($marker, $payload) => static::ImageClass::JpegClass::pictureLength($marker, $payload) ?? 0,
				static::isPictureSegment($marker, $payload) => strlen($payload),
				default => 0,
			};
			if ($kept > 0) {
				$tables .= "\xFF" . chr($marker) . pack('n', $kept + 2) . substr($payload, 0, $kept);
			}
		}
		return $tables . "\xFF\xD9";
	}

	/**
	 * Tells whether a segment among JPEG tables is one a decoder may read for the picture:
	 * Adobe's APP14, which says how the colors of the scan are stored, and a JFIF header
	 * that holds nothing past its densities.  The segments of a strip are held to the same.
	 * @param int $marker The marker byte.
	 * @param string $payload The segment's payload.
	 * @return bool Whether the segment is the picture's.
	 */
	protected static function isPictureSegment(int $marker, string $payload): bool
	{
		return match ($marker) {
			0xEE => strlen($payload) >= 12 && str_starts_with($payload, 'Adobe'),
			0xE0 => strlen($payload) === 14 && str_starts_with($payload, "JFIF\0") && substr($payload, 12, 2) === "\0\0",
			default => false,
		};
	}

	/**
	 * Returns the first whole number a field of the first run of a directory holds, as a
	 * scrub leaves it: held in a type its definition does not take, a field is removed,
	 * and is no number here either.  The rules that look at one field to judge another
	 * read it so, and a field judged by one that a scrub removes is judged the same before
	 * the scrub as after it: a scrub that is made again finds nothing more to remove.
	 * @param TTIFFIfd $directory The directory.
	 * @param int $id The tag id, one {@see FieldForms} names.
	 * @param int $default What to answer for a directory with no such field, or one that
	 *   holds no whole number.
	 * @return int The number.
	 */
	protected static function wholeNumber(TTIFFIfd $directory, int $id, int $default): int
	{
		$tag = $directory->getTag($id);
		$forms = static::fieldForm(self::MainSpace, $id)[0] ?? 0;
		if ($tag === null || (((self::TypeForms[$tag->getType()] ?? 0) & $forms) === 0 && !static::isWholeInBytes($forms, $tag))) {
			return $default;
		}
		return $tag->getIntegers()[0] ?? $default;
	}

	/**
	 * Tells whether a field of the right type and length is laid out as its tag is, for
	 * the tags whose bytes have a layout of their own or belong to one kind of picture.
	 * @param string $rule The rule {@see FieldForms} names for the field: `samples` (no
	 *   more values than the picture has samples, or twice that for the range of its dots),
	 *   `digits` (a version: four digits), `colors` (each byte one of the seven colors of a
	 *   mosaic), `pattern` (the mosaic of Exif: two counts and that many colors),
	 *   `intentions` ({@see getLearningIntentions()}: a count and that many pairs),
	 *   `opcodes` (a DNG opcode list: a count and that many {@see KnownOpcodes known}
	 *   opcodes, to the last byte), `printim` (a PrintIM block that holds nothing beside its
	 *   entries), `profile` (a color profile with no tag of unknown purpose), `palette` (a
	 *   color map, in a picture that is palette-colored and of the length its depth gives),
	 *   `inks` (the names of the inks of a separated picture that is not CMYK, one for each
	 *   ink), or `tables` (the tables of a picture stored as JPEG streams, and nothing else).
	 * @param TTIFFIfd $directory The directory holding the field.
	 * @param TTIFFTag $tag The field.
	 * @return bool Whether the field is what its tag defines.
	 */
	protected function keepsRule(string $rule, TTIFFIfd $directory, TTIFFTag $tag): bool
	{
		// The two rules that count values look at no bytes, and theirs are not bytes to pack.
		$counts = $rule === 'samples' || $rule === 'palette';
		if (!$counts && !$tag->canBeRead()) {
			// A value a lazy read left in its source that is too long to read whole is
			// judged by its type and length alone, and never removed for what it holds,
			// which is not known; a color profile is a carrier, which its container reports
			// as one not read.  One that can be read is read, judged as a held one is, and
			// let go.
			return true;
		}
		$bytes = $counts ? '' : $tag->getBytes();
		$length = strlen($bytes);
		$size = 0;
		switch ($rule) {
			case 'samples':
				return $tag->getCount() <= max(1, static::wholeNumber($directory, 277, 1)) * ($tag->getId() === 336 ? 2 : 1);
			case 'digits':
				return strspn($bytes, '0123456789') === $length;
			case 'colors':
				return strspn($bytes, "\0\1\2\3\4\5\6") === $length;
			case 'pattern':
				// Two counts, in either byte order: cameras write both whatever the block's is.
				foreach (['n2', 'v2'] as $order) {
					[$across, $down] = array_values(unpack($order, $bytes));
					if (4 + $across * $down === $length) {
						return strspn($bytes, "\0\1\2\3\4\5\6", 4) === $length - 4;
					}
				}
				return false;
			case 'intentions':
				$sets = unpack($this->_tiff->getIsBigEndian() ? 'n' : 'v', $bytes)[1];
				return $sets > 0 && $length === 2 + 4 * $sets;
			case 'opcodes':
				$at = 4;
				for ($left = unpack('N', $bytes)[1]; $left > 0 && $at + 16 <= $length; $left--) {
					$opcode = unpack('Nid/Nversion/Nflags/Nsize', $bytes, $at);
					if (!in_array($opcode['id'], static::KnownOpcodes, true)) {
						return false;
					}
					$at += 16 + $opcode['size'];
				}
				return $left === 0 && $at === $length;
			case 'printim':
				$pim = static::PrintImClass::parse($bytes, $this->_tiff->getIsBigEndian());
				return $pim !== false && $pim->getLooseLength() === 0;
			case 'profile':
				$profile = static::IccClass::parse($bytes);
				return $profile !== null && $profile->getUnknownTags() === [] && $profile->getLooseLength() + $profile->getReservedLength() === 0;
			case 'palette':
				$bits = static::wholeNumber($directory, 258, 1);
				return (static::wholeNumber($directory, 262, -1) === 3 || static::wholeNumber($directory, 346, 0) === 1)
					&& $bits >= 1 && $bits <= 16 && $tag->getCount() === 3 << $bits;
			case 'inks':
				return static::wholeNumber($directory, 262, -1) === 5 && static::wholeNumber($directory, 332, 1) === 2
					&& str_ends_with($bytes, "\0") && substr_count($bytes, "\0") === static::wholeNumber($directory, 334, 4);
			default:   // 'tables': tables and nothing else, between the two markers
				return in_array(static::wholeNumber($directory, self::CompressionTag, 1), static::JpegCompressions, true)
					&& static::jpegTables($bytes, $this->holdsImageData($directory)) === $bytes;
		}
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
	 *   known purpose, there being no table to know them by.  A field of the GPS or the
	 *   Interoperability directory that its table does not define goes with the category
	 *   of {@see PrivacyTags} its number has, as it would from any other directory.
	 * @param int $id The tag id.
	 * @return int 0 for a field that is kept where it has the form of its definition
	 *   ({@see keptCategory()}), else the {@see TPrivacyCategory} flag.
	 */
	protected static function fieldCategory(string $space, int $id): int
	{
		if ($space === TEXIFTags::GPS && ($id === self::GpsTimeStampTag || $id === self::GpsDateStampTag)) {
			// When the position was fixed: the directory goes whole with the position, and
			// these two go from it with the other times where only those are asked for.
			return TPrivacyCategory::Timestamp;
		}
		if ($space !== self::MainSpace) {
			// A field the directory's own table does not define is still what its number
			// is in the main run where that is a category to remove: an author or a place
			// put under another directory was kept by a scrub of its own category.
			if (isset(TEXIFTags::Definitions[$space][$id])) {
				return 0;
			}
			return ($space === TEXIFTags::GPS || $space === TEXIFTags::Interoperability ? static::privacyCategory($id) : null)
				?? TPrivacyCategory::UnknownBlock;
		}
		if (self::$_fieldCategories === null) {
			$categories = array_fill_keys(self::UnvouchedTags, TPrivacyCategory::UnknownBlock);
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
	 * Returns the category of {@see PrivacyTags} a tag id of the main run is listed under.
	 * @param int $id The tag id.
	 * @return ?int The {@see TPrivacyCategory} flag, or null for an id not listed.
	 */
	protected static function privacyCategory(int $id): ?int
	{
		foreach (self::PrivacyTags as $flag => $ids) {
			if (in_array($id, $ids, true)) {
				return $flag;
			}
		}
		return null;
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
	 * @return array<int, array{0: string, 1: \Closure, 2: \Closure, 3: ?int}> For each
	 *   field: `XMP`, `IPTC` or `Photoshop`, a function that returns its bytes, a function
	 *   that writes new bytes to the field in the type it had or, given null or none,
	 *   removes it, and, for a field a lazy read left in its source that is longer than may
	 *   be read whole -- whose bytes are none -- its length.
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
				fn (): string => $id === self::XmpTag ? static::trimPacket($this->tagBytes($tag)) : $this->tagBytes($tag),
				function (?string $bytes) use ($page, $id, $tag): void {
					if ($bytes === null || $bytes === '') {
						$page->removeTag($id);
						return;
					}
					$size = TTIFFDataType::getSize($tag->getType());
					$bytes .= str_repeat("\0", ($size - strlen($bytes) % $size) % $size);
					$page->setTagValues($id, $tag->getType(), TTIFFDataType::unpack($tag->getType(), $bytes, $this->_tiff->getIsBigEndian()));
				},
				$tag->canBeRead() ? null : $tag->getCount() * TTIFFDataType::getSize($tag->getType()),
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
	 * Goes through the fields of the block that hold an ICC color profile
	 * ({@see ProfileTags}), in every directory whose fields are of the main run: those of
	 * the chain, and the directories under them that their SubIFDs and Exif pointers lead
	 * to, at any depth.  The profile of a TIFF file, its first directory's
	 * InterColorProfile, is its container's to read and is not among them.  Each holds
	 * text a scrub takes out by category, as any other profile does; the profiles are
	 * read the same bytes once however many fields hold them, and no more different ones
	 * than the caller says.
	 * @param int $limit The most different profiles to read. Default all of them.
	 * @return \Generator<int, array{0: TTIFFIfd, 1: TTIFFTag, 2: string, 3: bool}> For each
	 *   field, in the order of the directories: its directory, the field, its bytes, and
	 *   whether its profile is among those read.
	 */
	public function getProfileFields(int $limit = PHP_INT_MAX): \Generator
	{
		$read = [];
		$first = $this->describesTiffFile() ? $this->_tiff->getIfd(0) : null;
		$pending = array_reverse($this->_tiff->getIfds());
		$seen = [];
		while ($pending !== []) {
			$directory = array_pop($pending);
			if (isset($seen[spl_object_id($directory)])) {
				continue;   // a directory several fields name, or a page one names
			}
			$seen[spl_object_id($directory)] = true;
			$children = [];
			foreach ($directory->getTags() as $id => $tag) {
				if (in_array($id, static::ProfileTags, true) && !($directory === $first && $id === self::IccTag)) {
					// One too long to be read whole is among those not read.
					$bytes = $tag->canBeRead() ? $tag->getBytes() : '';
					$key = sha1($bytes, true);
					if ($bytes !== '' && !isset($read[$key]) && count($read) < $limit) {
						$read[$key] = true;
					}
					yield [$directory, $tag, $bytes, isset($read[$key])];
				}
				foreach ((self::PointerSpaces[$id] ?? '') === self::MainSpace ? $tag->getNamedIfds() : [] as $child) {
					$children[] = $child;
				}
			}
			array_push($pending, ...array_reverse($children));
		}
	}

	/**
	 * Removes from each color profile the block holds as a field that is read
	 * ({@see getProfileFields()}) the tags a scrub of the given categories takes out of a
	 * profile, and the fields of its header where {@see setClearProfileHeader()} says so
	 * ({@see TICCProfile::removePrivateData()}): each profile is read once, and
	 * written back to every field that holds it, in the type the field had.  One left with
	 * no tag describes no color, and goes with its field.
	 * @param int $types The {@see TPrivacyCategory} flags to remove.
	 * @param int $limit The most different profiles to read. Default all of them.
	 * @return int The number of tags and header fields removed, from each field.
	 */
	public function clearProfileFields(int $types, int $limit = PHP_INT_MAX): int
	{
		$emptied = [];
		return $this->cleanProfileFields($types, $limit, $emptied);
	}

	/**
	 * Cleans the color profiles the block holds as fields ({@see clearProfileFields()}).
	 * @param int $types The {@see TPrivacyCategory} flags to remove.
	 * @param int $limit The most different profiles to read.
	 * @param array<int, bool> &$emptied The directories a field was removed from, by
	 *   object id, added to.
	 * @return int The number of tags removed.
	 */
	protected function cleanProfileFields(int $types, int $limit, array &$emptied): int
	{
		$removed = 0;
		$cleaned = [];
		foreach ($this->getProfileFields($limit) as [$directory, $tag, $bytes, $read]) {
			if (!$read) {
				continue;
			}
			// One parse for the bytes, which the fields of many directories may share.
			$key = sha1($bytes, true);
			if (!isset($cleaned[$key])) {
				$profile = static::IccClass::parse($bytes);
				$count = (int) $profile?->removePrivateData($types, $this->_clearProfileHeader);
				$cleaned[$key] = [$count, $count === 0 || $profile->getTagSignatures() === [] ? null : $profile->toBinary()];
			}
			[$count, $written] = $cleaned[$key];
			if ($count > 0) {
				$this->writeProfileField($directory, $tag, $written);
				$removed += $count;
				if ($written === null) {
					$emptied[spl_object_id($directory)] = true;
				}
			}
		}
		return $removed;
	}

	/**
	 * Writes a color profile back to the field it was read from, in the type the field had.
	 * @param TTIFFIfd $directory The directory holding the field.
	 * @param TTIFFTag $tag The field.
	 * @param ?string $bytes The profile, as cleaned; null for one left with no tag, which
	 *   describes no color, and the field goes.
	 */
	protected function writeProfileField(TTIFFIfd $directory, TTIFFTag $tag, ?string $bytes): void
	{
		if ($bytes === null) {
			$directory->removeTag($tag->getId());
			return;
		}
		$size = TTIFFDataType::getSize($tag->getType());
		$bytes .= str_repeat("\0", ($size - strlen($bytes) % $size) % $size);
		$directory->setTagValues($tag->getId(), $tag->getType(), TTIFFDataType::unpack($tag->getType(), $bytes, $this->_tiff->getIsBigEndian()));
	}

	/**
	 * Removes the thumbnails: the directories after the first that hold one, whole, and
	 * the picture of the first.  A thumbnail set and not yet given its directory is one
	 * too.
	 * @return int One where any went, otherwise none.
	 */
	protected function removeThumbnails(): int
	{
		$pending = $this->_tiff->getIfd(1) === null && $this->_thumbnail !== null;
		$thumbnails = [];
		for ($index = count($this->_tiff->getIfds()) - 1; $index > 0; $index--) {
			if ($this->isThumbnailIfd($index)) {
				$thumbnails[] = $index;
			}
		}
		// The whole directories, not just the pointer pairs, and all of them at once: the
		// chain taken apart one at a time was laid out again for each.
		$gone = $this->_tiff->removeIfds($thumbnails);
		if (in_array(1, $thumbnails, true) || $pending) {
			$this->_thumbnail = null;
		}
		return $gone > 0 || $pending ? 1 : 0;
	}

	/**
	 * Finds the segments of the thumbnail that hold metadata of its own
	 * ({@see TImageFile::findPreviewMetadata()}): the thumbnail of an Exif block is a JPEG
	 * like any other.  In a TIFF file the stream the second directory names is the
	 * picture of a page, whose segments are its image data's.
	 * @param int $types The {@see PrivacyCategory} flags asked for.
	 * @return array<int, array{0: int, 1: int}> What was found, by the category, or the
	 *   thumbnail under {@see TImageFile::PreviewNotCut}; none where there is no thumbnail.
	 */
	protected function findPreviewMetadata(int $types): array
	{
		return $this->_thumbnail === null || $this->describesTiffFile() ? [] : static::ImageClass::findPreviewMetadata($this->_thumbnail, $types);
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
	 * Returns this metadata as a file of another format holds it: a block inside that file.
	 * That is this object, but for the directory of a TIFF file ({@see describesTiffFile()}),
	 * of which a copy is made and this one left as it is.  The copy is a block and says so,
	 * so that a scrub reaches the XMP, IPTC and Photoshop fields it holds, which in a TIFF
	 * file are the file's to read.
	 *
	 * What goes with it is every field of the first directory that is not about how the
	 * TIFF stores its picture, with the directories they name; the carriers and the color
	 * profile, as fields a block may hold; and the thumbnail: the second directory, where
	 * it marks itself a reduced-resolution image and is one a block can hold
	 * ({@see keepThumbnail()}).  What stays behind is the picture: the fields of
	 * {@see TTIFF::ImageTags}, with the strips, tiles and sub-images they name; every
	 * other directory, being a page of its own; and the bytes no field owns.
	 *
	 * A thumbnail that was {@see setThumbnail() set} goes whatever the second directory is.
	 * So does the JPEG stream of a second page where this was read as an Exif block and only
	 * its strips tell that it describes a TIFF file, as {@see fromTiffString()} and
	 * {@see scanStream()} read one unless they are told: in a block the second directory is
	 * the thumbnail, marked or not, and its stream was read as that.
	 * @return static This block, or the copy.
	 */
	public function toBlock(): static
	{
		if (!$this->describesTiffFile()) {
			return $this;
		}
		$block = clone $this;
		$block->setIsTiffFile(false);
		$kept = $block->keepThumbnail() ? 2 : 1;
		$block->_tiff->removeIfds(range($kept, max($kept, count($block->_tiff->getIfds()))));   // a thumbnail set in it is given a directory by the write
		$ifd0 = $block->getIfd0();
		foreach (array_diff(static::ImageClass::TiffClass::ImageTags, self::CarrierTags, self::ProfileTags) as $id) {
			$ifd0->removeTag($id);
		}
		$block->_tiff->settleHeld();
		$block->_tiff->dropUnowned();
		return $block;
	}

	/**
	 * Makes the second directory of a copy of a TIFF file's metadata the thumbnail of the
	 * block the copy becomes, where it marks itself a reduced-resolution image and is in
	 * one of the two forms Exif gives a thumbnail: a JPEG stream it names by offset and
	 * length, or uncompressed strips, of no more bytes than a JPEG segment holds.  The
	 * stream is then held as {@see getThumbnail()} of a block holds it, and the fields that
	 * store the page any other way go, with its sub-images and its carriers, which a block
	 * reads in its first directory alone.
	 * @return bool Whether it is one.
	 */
	private function keepThumbnail(): bool
	{
		$ifd1 = $this->_tiff->getIfd(1);
		if ($ifd1 === null || !static::isReduced($ifd1)) {
			return false;
		}
		$most = static::ImageClass::JpegClass::MaxSegmentPayload;
		$stream = $this->_thumbnail ?? $ifd1->getTag(self::ThumbnailOffsetTag)?->getExternalData()[0] ?? null;
		$gone = [TTIFFDocument::SubIfdsTag, ...self::CarrierTags];
		if ($stream !== null) {
			if (self::blockLength($stream) > $most) {
				return false;
			}
			$this->_thumbnail = is_string($stream) ? $stream : $stream->read();
			array_push($gone, self::ThumbnailOffsetTag, self::ThumbnailLengthTag, ...self::BlockTags, ...array_keys(TTIFFDocument::TableOffsets));
		} else {
			$strips = $ifd1->getTag(self::BlockTags[0])?->getExternalData() ?? [];
			if ($strips === [] || ($ifd1->getTagValue(self::CompressionTag) ?? 1) !== 1 || array_sum(array_map(self::blockLength(...), $strips)) > $most) {
				return false;
			}
		}
		foreach ($gone as $id) {
			$ifd1->removeTag($id);
		}
		return true;
	}

	/**
	 * Returns the length of a block of data a field names, held or left in its source.
	 * @param string|TSourceRange $block The block.
	 * @return int The bytes.
	 */
	private static function blockLength(TSourceRange|string $block): int
	{
		return is_string($block) ? strlen($block) : $block->getLength();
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
		return static::isReduced($this->_tiff->getIfd($index));
	}

	/**
	 * Tells whether a directory holds a reduced-resolution version of another image, by
	 * NewSubfileType or the older SubfileType.
	 * @param TTIFFIfd $ifd The directory.
	 * @return bool Whether it says so.
	 */
	protected static function isReduced(TTIFFIfd $ifd): bool
	{
		$kind = $ifd->getTagValue(self::NewSubfileTypeTag);
		return (is_int($kind) && ($kind & 1) === 1) || $ifd->getTagValue(self::SubfileTypeTag) === 2;
	}

	/**
	 * Removes the pictures under a picture ({@see TTIFFDocument::SubIfdsTag SubIFDs}) that
	 * say they are a reduced-resolution version of another image: thumbnails, as a page
	 * of the chain that says so is, which stayed through a scrub of the thumbnails because
	 * they are not in the chain.  A SubIFDs field left naming none goes.
	 * @return int How many fields lost a directory.
	 */
	protected function removeReducedSubIfds(): int
	{
		$removed = 0;
		foreach ($this->_tiff->getAllIfds() as $ifd) {
			$tag = $ifd->getTag(TTIFFDocument::SubIfdsTag);
			$children = $tag?->getNamedIfds() ?? [];
			$kept = array_values(array_filter($children, static fn (TTIFFIfd $child): bool => !static::isReduced($child)));
			if (count($kept) === count($children)) {
				continue;
			}
			$removed++;
			if ($kept === []) {
				$ifd->removeTag(TTIFFDocument::SubIfdsTag);
			} else {
				$tag->setSubIfds($kept);
			}
		}
		return $removed;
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
