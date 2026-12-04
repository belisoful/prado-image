<?php

/**
 * TTIFFDocument class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/pradosoft/prado
 * @license https://github.com/pradosoft/prado/blob/master/LICENSE
 */

namespace Prado\IO\Image\TIFF;

use Prado\Exceptions\TInvalidDataTypeException;
use Prado\Exceptions\TIOException;
use Prado\IO\Image\TImageFile;
use Prado\IO\Image\TSourceRange;
use Prado\IO\Stream\TBinaryStream;
use Prado\IO\TByteOrder;
use Prado\IO\TStream;
use Prado\TComponent;
use Psr\Http\Message\StreamInterface;

/**
 * TTIFFDocument class.
 *
 * A TIFF structure: the byte-order header, the main IFD chain (IFD0, IFD1, ...), and
 * every sub-IFD reached through the EXIF, GPS, and Interoperability pointer tags.  It
 * is the machinery beneath EXIF metadata — an EXIF APP1 payload is this structure after
 * the `Exif\x00\x00` signature, and a TIFF file is this structure with pixel data.
 *
 * {@see fromString()} parses either byte order tolerantly: a field with an out-of-range
 * offset or an unknown data type is skipped and noted in {@see getWarnings()} rather
 * than failing the parse.  {@see toBinary()} lays the structure back out with all
 * offsets recomputed — except fields flagged {@see TTIFFTag::setPreserveOffset()},
 * whose value areas are pinned at their original positions so data with internal
 * absolute pointers (a makernote) survives the rewrite intact.
 *
 * ```php
 * $tiff = TTIFFDocument::fromString($app1ExifPayload);
 * $make = $tiff->getIfd(0)?->getTagValue(271);            // 'Canon'
 * $exif = $tiff->getIfd(0)?->getTag(TTIFFDocument::ExifIfdTag)?->getSubIfd();
 * $bytes = $tiff->toBinary();                             // recomposed TIFF
 * ```
 *
 * @author Brad Anderson <belisoful@icloud.com>
 */
class TTIFFDocument extends TComponent
{
	use \Prado\IO\Image\TStreamIOTrait;

	/**
	 * @var class-string<TTIFFIfd> The class created for TIFF directories.
	 *   A subclass names its own here to have that created instead.
	 */
	public const IfdClass = TTIFFIfd::class;

	/**
	 * @var class-string<TTIFFTag> The class created for TIFF fields.
	 *   A subclass names its own here to have that created instead.
	 */
	public const TagClass = TTIFFTag::class;

	/** The TIFF magic number following the byte-order mark. */
	public const Magic = 42;

	/** The EXIF sub-IFD pointer tag (0x8769). */
	public const ExifIfdTag = 34665;

	/** The GPS sub-IFD pointer tag (0x8825). */
	public const GpsIfdTag = 34853;

	/** The Interoperability sub-IFD pointer tag (0xA005). */
	public const InteropIfdTag = 40965;

	/**
	 * @var int The SubIFDs field: the offsets of directories that belong to the one
	 *   holding it, each a picture of its own with strips or tiles of its own.  It is read
	 *   as directories whatever fields the caller names as pointers, since a file written
	 *   without them has lost those pictures.
	 */
	public const SubIfdsTag = 330;

	/**
	 * @var array<int, int> The offsets tag => byte-counts tag pairs whose referenced
	 *   data (strips, tiles, free blocks) is captured on parse and relocated on compose.
	 */
	public const OffsetPairs = [
		273 => 279,   // StripOffsets => StripByteCounts
		288 => 289,   // FreeOffsets => FreeByteCounts
		324 => 325,   // TileOffsets => TileByteCounts
		513 => 514,   // JPEGInterchangeFormat => JPEGInterchangeFormatLength: a JPEG preview
	];

	/**
	 * @var int The offsets tag of the pair that is not captured in the second directory
	 *   of the chain: there it is the thumbnail of an Exif block, which the class that
	 *   reads the block keeps and writes back itself.
	 */
	public const ThumbnailOffsetsTag = 513;

	/**
	 * @var int The deepest a directory under a directory under a directory is read.  The
	 *   chain itself is as long as the file makes it -- a scanned document has a page for
	 *   every sheet -- and is bounded as every directory is, by the
	 *   {@see TImageFile::getMaxParts() part ceiling}.
	 */
	protected const MaxIfds = 64;

	/**
	 * @var int How many times over the fields and blocks of a document may claim the
	 *   length of its data ({@see claimBytes()}).
	 */
	protected const MaxClaimShare = 2;

	/** @var int The most zeros {@see streamTo()} writes at once to fill a gap between blocks. */
	protected const GapPiece = 1048576;

	/** @var bool Whether the document is big-endian (MM) rather than little-endian (II). */
	private bool $_bigEndian = true;

	/** @var TTIFFIfd[] The main IFD chain (IFD0, IFD1, ...). */
	private array $_ifds = [];

	/** @var string[] The parse anomalies encountered. */
	private array $_warnings = [];

	/** @var int[] The tag ids parsed recursively as sub-IFD pointers. */
	private array $_subIfdTags = [self::ExifIfdTag, self::GpsIfdTag, self::InteropIfdTag];

	/** @var bool Whether the document came from a metadata-only {@see scanStream()}. */
	private bool $_scanned = false;

	/** @var int The stream position of the TIFF start, for deferred strip ranges. */
	private int $_scanBase = 0;

	/** @var array<int, true> The offsets of the IFDs the parse has read, chain and sub-IFDs alike. */
	private array $_readIfds = [];

	/** @var int The directory entries the parse has read, for the part ceiling. */
	private int $_entryCount = 0;

	/** @var int The length of the data being parsed, for the part ceiling; zero when scanning a stream. */
	private int $_entryBytes = 0;

	/** @var int The length of the data the parse in progress reads from. */
	private int $_dataBytes = 0;

	/** @var int The bytes the out-of-line values and blocks of the parse in progress have taken from the data. */
	private int $_claimedBytes = 0;

	/** @var int The bytes of values a scan has read whole, which its entries are paid for beside. */
	private int $_heldBytes = 0;

	/** @var int The memory the unpacked values of the parse in progress take. */
	private int $_valueBytes = 0;

	/** @var ?array<int, int> Where each run of bytes a parse in progress has accounted for begins and ends; null when none is. */
	private ?array $_owned = null;

	/** @var array<int, array{0: int, 1: int}> The runs of the parsed data that nothing accounted for and that hold something. */
	private array $_unowned = [];

	/** @var bool Whether {@see dropUnowned()} was asked to let such runs go. */
	private bool $_dropsUnowned = false;

	/**
	 * @var array<int, array{0: TTIFFIfd, 1: TTIFFTag, 2: string}> The offsets fields whose
	 *   blocks the read could not tell apart: the directory, the field, and why.
	 */
	private array $_unplaced = [];

	/**
	 * @var array<int, array{0: int, 1: int}> For the layout in progress, the fields whose
	 *   values share a run of bytes ({@see findSharedValues()}), by object id: the run, and
	 *   where in it the value begins.
	 */
	private array $_shared = [];

	/** @var array<int, array{0: string, 1: ?int}> For the layout in progress, the bytes of each shared run and where it was placed. */
	private array $_runs = [];

	/** @var int For the layout in progress, the bytes its out-of-line values and blocks will claim when it is read. */
	private int $_claims = 0;

	/**
	 * Constructs an empty big-endian document.
	 */
	final public function __construct()
	{
		parent::__construct();
	}

	/**
	 * Parses a TIFF structure from bytes.
	 * @param string $bytes The TIFF bytes (from the byte-order mark on).
	 * @param ?int[] $subIfdTags The tag ids to parse as sub-IFD pointers; null for the
	 *   EXIF/GPS/Interoperability defaults.
	 * @throws TIOException When the bytes are not a TIFF structure.
	 * @return static The parsed document.
	 */
	public static function fromString(string $bytes, ?array $subIfdTags = null): static
	{
		$tiff = new static();
		if ($subIfdTags !== null) {
			$tiff->_subIfdTags = $subIfdTags;
		}
		$tiff->parse($bytes);
		return $tiff;
	}

	/**
	 * Parses a TIFF structure from a PSR-7 stream or stream resource, reading from the
	 * current position to the end (so a windowed {@see \Prado\IO\Stream\TLimitStream}
	 * or {@see \Prado\IO\Stream\TBinaryStream} scopes what is parsed).
	 * @param mixed $stream The {@see \Psr\Http\Message\StreamInterface} or PHP stream resource.
	 * @param ?int[] $subIfdTags The tag ids to parse as sub-IFD pointers; null for the defaults.
	 * @throws TIOException When the bytes are not a TIFF structure, or the stream fails.
	 * @return static The parsed document.
	 */
	public static function fromStream(mixed $stream, ?array $subIfdTags = null): static
	{
		return static::fromString(static::guardStream(static fn (): string => static::sourceBytes($stream)), $subIfdTags);
	}

	/**
	 * Lazily scans the metadata of a seekable stream through a {@see TBinaryStream}:
	 * the header, every IFD table, tag values, and sub-IFDs are read by seeking, and
	 * the strip/tile pixel data is **never touched** — so the metadata of an
	 * arbitrarily large TIFF file loads without materializing the file.  The TIFF is
	 * taken to start at the stream's current position.
	 *
	 * A scanned document is for metadata reading: by default the strip/tile offset tags keep
	 * their values but carry no captured data ({@see getIsScanned()}), so composing one
	 * produces a metadata-only TIFF.  Pass {@see $deferStrips} true to capture the strip/tile
	 * data as deferred {@see TSourceRange} windows into the still-open source instead — for
	 * {@see streamTo()}, which copies them straight through — in which case the source must
	 * stay open and seekable until compose.
	 *
	 * A scan reads what {@see fromString()} reads, and refuses what it refuses.  It differs
	 * only in a file longer than may be {@see TImageFile::getMaxFileSize() read whole},
	 * which the other reader does not open at all: there a value is left out, with a
	 * warning, once the values held have come to that ceiling.
	 * @param mixed $stream The seekable {@see StreamInterface} or PHP stream resource.
	 * @param ?int[] $subIfdTags The tag ids to parse as sub-IFD pointers; null for the defaults.
	 * @param ?int $maxTagBytes A cap of the caller's own on the size of one value: a
	 *   larger value area is skipped with a warning.  Default null, for none.
	 * @param bool $deferStrips Whether to capture strip/tile data as deferred ranges (for streaming). Default false.
	 * @throws TInvalidDataTypeException When the source is not a stream.
	 * @throws TIOException When the stream is not seekable or not a TIFF structure, or
	 *   fails where the scan has no reading to give up for it.
	 * @return static The scanned document.
	 */
	public static function scanStream(mixed $stream, ?array $subIfdTags = null, ?int $maxTagBytes = null, bool $deferStrips = false): static
	{
		if (static::isStreamResource($stream)) {
			$stream = TStream::fromResource($stream, false);
		}
		if (!$stream instanceof StreamInterface) {
			throw new TInvalidDataTypeException('streamio_source_invalid', get_debug_type($stream));
		}
		if (!$stream->isSeekable()) {
			throw new TIOException('tiff_stream_unseekable');
		}
		return static::guardStream(static function () use ($stream, $subIfdTags, $maxTagBytes, $deferStrips): static {
			$tiff = new static();
			if ($subIfdTags !== null) {
				$tiff->_subIfdTags = $subIfdTags;
			}
			$tiff->_scanned = true;
			$tiff->_scanBase = $stream->tell();
			$tiff->scan($stream, $maxTagBytes);
			if ($deferStrips) {
				$tiff->captureDeferredExternalData($stream);
			}
			return $tiff;
		});
	}

	/**
	 * Captures a scanned document's strip/tile data as deferred {@see TSourceRange} windows
	 * into the still-open source rather than loading it, so composing streams the pixels
	 * through instead of materializing them.  The source must stay open until compose.
	 * @param StreamInterface $stream The still-open, seekable source.
	 */
	protected function captureDeferredExternalData(StreamInterface $stream): void
	{
		$second = $this->_ifds[1] ?? null;
		foreach ($this->getAllIfds() as $ifd) {
			foreach (self::OffsetPairs as $offsetsId => $countsId) {
				if ($ifd === $second && $offsetsId === self::ThumbnailOffsetsTag) {
					continue;
				}
				$spans = $this->pairBlocks($ifd, $offsetsId, $countsId, $this->_dataBytes);
				if ($spans === null) {
					continue;
				}
				$blocks = [];
				foreach ($spans as [$blockOffset, $size]) {
					$this->claimBytes($size);   // written out in full, however many name the same bytes
					$blocks[] = $size === 0 ? '' : new TSourceRange($stream, $this->_scanBase + $blockOffset, $size);
				}
				$ifd->getTag($offsetsId)->setExternalData($blocks);
			}
		}
	}

	/**
	 * Pairs the offsets of a field with their byte counts and says where in the data each
	 * block lies, for the eager reader and the lazy one alike.
	 *
	 * A block is what the data holds of it: one that runs past the end is cut where the
	 * data ends, and one whose offset or byte count is below zero, or whose offset lies
	 * past the end, is no bytes at all.  Either is noted once for the field, and the field
	 * is captured, so that a write carries every byte of the picture there is and states
	 * the lengths that are true of it.
	 *
	 * Offsets that do not have a byte count each cannot be told apart: nothing says where
	 * one block ends.  Such a field is not captured.  It is noted, and remembered
	 * ({@see getUnplacedBlocks()}), because a write that laid the document out afresh
	 * would leave it pointing at where its blocks no longer are.
	 * @param TTIFFIfd $ifd The directory.
	 * @param int $offsetsId The offsets tag.
	 * @param int $countsId The byte-counts tag.
	 * @param int $length The length of the data the offsets are measured in.
	 * @return ?array<int, array{0: int, 1: int}> Where each block begins and how long it is,
	 *   or null when the directory has no such field or its blocks are not captured.
	 */
	protected function pairBlocks(TTIFFIfd $ifd, int $offsetsId, int $countsId, int $length): ?array
	{
		$offsetsTag = $ifd->getTag($offsetsId);
		if ($offsetsTag === null) {
			return null;
		}
		$offsets = $offsetsTag->getIntegers();
		$counts = $ifd->getTag($countsId)?->getIntegers();
		if ($counts === null && $offsets === []) {
			return null;
		}
		if ($counts === null || count($offsets) !== count($counts)) {
			$why = $counts === null
				? "tag $offsetsId has " . count($offsets) . " offsets and no byte counts (tag $countsId)"
				: "tag $offsetsId has " . count($offsets) . ' offsets but ' . count($counts) . ' byte counts';
			$this->addWarning($why);
			if ($offsets !== []) {
				$this->_unplaced[] = [$ifd, $offsetsTag, $why];   // offsets of no numbers name no blocks
			}
			return null;
		}
		$spans = [];
		$short = 0;
		foreach ($offsets as $i => $blockOffset) {
			$size = $counts[$i];
			if ($blockOffset < 0 || $size < 0 || $blockOffset > $length) {
				$spans[] = [0, 0];
				$short++;
				continue;
			}
			if ($blockOffset + $size > $length) {
				$size = $length - $blockOffset;
				$short++;
			}
			$spans[] = [$blockOffset, $size];
		}
		if ($short > 0) {
			$this->addWarning("tag $offsetsId has $short of its blocks cut short: each runs past the data, or has a negative offset or byte count");
		}
		return $spans;
	}

	/**
	 * Lists the offsets fields whose blocks the read could not tell apart and that are
	 * still as they were read: offsets with no byte counts, or with a different number of
	 * them.  The bytes they point at are not held, so {@see toBinary()} and
	 * {@see streamTo()} refuse to write the document while it has one: every other field
	 * moves, and these would be left pointing at where their blocks used to be.  A caller
	 * that would write the document without those blocks removes the fields
	 * ({@see removeUnplacedBlocks()}), or gives each its blocks
	 * ({@see TTIFFTag::setExternalData()}).
	 * @return array<int, array{0: TTIFFIfd, 1: int, 2: string}> For each: the directory
	 *   holding the field, its tag id, and what is wrong with it.  None for a document
	 *   that was built, or {@see scanStream() scanned} without its strips.
	 */
	public function getUnplacedBlocks(): array
	{
		if ($this->_unplaced === []) {
			return [];
		}
		$held = [];
		foreach ($this->getAllIfds() as $ifd) {
			$held[spl_object_id($ifd)] = true;
		}
		$unplaced = [];
		foreach ($this->_unplaced as [$ifd, $tag, $why]) {
			if (isset($held[spl_object_id($ifd)]) && $ifd->getTag($tag->getId()) === $tag && $tag->getExternalData() === null) {
				$unplaced[] = [$ifd, $tag->getId(), $why];
			}
		}
		return $unplaced;
	}

	/**
	 * Removes the offsets fields whose blocks the read could not tell apart
	 * ({@see getUnplacedBlocks()}), each with its byte counts, so that the document can be
	 * written without them.  That is the caller's choice to make and never made for it
	 * here: in a TIFF file such a field names the strips of a picture, which another
	 * reader may still find by guessing at their lengths.
	 * @return int How many offsets fields were removed.
	 */
	public function removeUnplacedBlocks(): int
	{
		$unplaced = $this->getUnplacedBlocks();
		foreach ($unplaced as [$ifd, $offsetsId]) {
			$ifd->removeTag($offsetsId);
			$ifd->removeTag(self::OffsetPairs[$offsetsId]);
		}
		$this->_unplaced = [];
		return count($unplaced);
	}

	/**
	 * Indicates whether the document came from a metadata-only {@see scanStream()}
	 * (no strip/tile data captured).
	 * @return bool Whether the document was lazily scanned.
	 */
	public function getIsScanned(): bool
	{
		return $this->_scanned;
	}

	/**
	 * Scans the header and IFD chain by seeking.
	 * @param StreamInterface $stream The seekable stream, positioned at the TIFF start.
	 * @param ?int $maxTagBytes The caller's cap on the size of one value, or null for none.
	 * @throws TIOException When the stream is not a TIFF structure.
	 */
	protected function scan(StreamInterface $stream, ?int $maxTagBytes): void
	{
		$base = $stream->tell();
		$binary = new TBinaryStream($stream);
		try {
			$order = $binary->readBytes(2);
		} catch (TIOException $e) {
			throw new TIOException('tiff_invalid', 'shorter than the 8-byte header');
		}
		if ($order === 'MM') {
			$this->setIsBigEndian(true);
		} elseif ($order === 'II') {
			$this->setIsBigEndian(false);
		} else {
			throw new TIOException('tiff_invalid', 'missing MM/II byte-order mark');
		}
		$binary->setByteOrder($this->getIsBigEndian() ? TByteOrder::BigEndian : TByteOrder::LittleEndian);
		try {
			if ($binary->readUInt16() !== self::Magic) {
				throw new TIOException('tiff_invalid', 'missing magic number 42');
			}
			$offset = $binary->readUInt32();
		} catch (TIOException $e) {
			throw new TIOException('tiff_invalid', 'shorter than the 8-byte header');
		}
		$this->_readIfds = [];
		$length = TImageFile::sourceEnd($binary) - $base;
		// The length earns a scan the parts it earns a file read whole, and no more than
		// the longest such file would: a scan holds the structure of a file of any length.
		$this->startCounts(min($length, TImageFile::getMaxFileSize() ?? $length), $length);
		while ($offset > 0) {
			$this->countEntries(1);   // a directory is a part, whatever it holds
			if (!$this->claimIfd($offset)) {
				$this->addWarning("IFD chain loops back to offset $offset");
				break;
			}
			[$ifd, $offset] = $this->scanIfd($binary, $base, $offset, 0, $maxTagBytes);
			if ($ifd === null) {
				break;
			}
			$this->_ifds[] = $ifd;
		}
	}

	/**
	 * Scans one IFD (and its sub-IFDs) by seeking: the entry table is pulled in one
	 * read, and each out-of-line value area in one seek-and-read.  It reads what
	 * {@see readIfd()} reads of the same bytes, warning for warning: a directory that
	 * declares more entries than the data holds is read as far as the data goes, and a
	 * value is claimed only once it is known to lie inside the data.
	 * @param TBinaryStream $binary The typed reader over the seekable stream.
	 * @param int $base The stream position of the TIFF start.
	 * @param int $offset The IFD table offset within the TIFF.
	 * @param int $depth The sub-IFD recursion depth.
	 * @param ?int $maxTagBytes The caller's cap on the size of one value, or null for none.
	 * @return array The [?TTIFFIfd, int nextOffset] pair.
	 */
	protected function scanIfd(TBinaryStream $binary, int $base, int $offset, int $depth, ?int $maxTagBytes): array
	{
		$len = $this->_dataBytes;
		if ($offset + 2 > $len) {   // never below zero: an offset here is four bytes of the file, unsigned
			$this->addWarning("IFD offset $offset is outside the data");
			return [null, 0];
		}
		$count = $this->scanBytes($binary, $base + $offset, 2);
		if ($count === null) {
			$this->addWarning("IFD offset $offset is outside the data");
			return [null, 0];
		}
		$count = $this->readUShort($count, 0);
		$hasNext = $offset + 2 + $count * 12 + 4 <= $len;
		if (!$hasNext) {
			$this->addWarning("IFD at $offset declares $count entries beyond the data");
			$count = max(0, intdiv($len - $offset - 2, 12));
			$hasNext = $offset + 2 + $count * 12 + 4 <= $len;
		}
		$this->countEntries($count);
		$table = $this->scanBytes($binary, $base + $offset + 2, $count * 12 + ($hasNext ? 4 : 0));
		if ($table === null) {
			$this->addWarning("IFD offset $offset is outside the data");
			return [null, 0];
		}
		$next = $hasNext ? $this->readULong($table, $count * 12) : 0;
		$ifd = new (static::IfdClass)();
		// A file longer than may be read whole is one the other reader refuses: its
		// values are held as far as that ceiling and the rest left where they are.
		$ceiling = TImageFile::getMaxFileSize();
		$ceiling = $ceiling !== null && $len > $ceiling ? $ceiling : null;
		for ($i = 0; $i < $count; $i++) {
			$entry = $i * 12;
			$tagId = $this->readUShort($table, $entry);
			$type = $this->readUShort($table, $entry + 2);
			$valueCount = $this->readULong($table, $entry + 4);
			if (!TTIFFDataType::isValid($type)) {
				$this->addWarning("tag $tagId has unknown data type $type");
				continue;
			}
			$byteSize = TTIFFDataType::getSize($type) * $valueCount;
			if ($byteSize <= 4) {
				$data = substr($table, $entry + 8, max(0, $byteSize));
				$valueOffset = null;
			} else {
				$valueOffset = $this->readULong($table, $entry + 8);
				if ($valueOffset + $byteSize > $len) {
					$this->addWarning("tag $tagId value at $valueOffset runs past the data");
					continue;
				}
				if ($maxTagBytes !== null && $byteSize > $maxTagBytes) {
					$this->addWarning("tag $tagId value of $byteSize bytes exceeds the $maxTagBytes-byte scan cap");
					continue;
				}
				// A scan holds the values and leaves the picture where it is, so the values
				// are what counts against the file ceiling: fields may be many, each under
				// its own cap, and all name the same bytes.
				if ($ceiling !== null && $this->_claimedBytes + $byteSize > $ceiling) {
					$this->addWarning("tag $tagId value of $byteSize bytes is more than the scan may still hold");
					continue;
				}
				$this->claimBytes($byteSize);
				$this->_heldBytes += $byteSize;   // read whole, where a strip is left in the source
				$this->countValues($type, $valueCount);
				$data = $this->scanBytes($binary, $base + $valueOffset, $byteSize);
				if ($data === null) {
					$this->addWarning("tag $tagId value at $valueOffset runs past the data");
					continue;
				}
			}
			$tag = new (static::TagClass)($tagId, $type, TTIFFDataType::unpack($type, $data, $this->getIsBigEndian()));
			$tag->setOffset($valueOffset);
			$this->readSubIfds($tag, $depth, fn (int $subOffset): ?TTIFFIfd => $this->scanIfd($binary, $base, $subOffset, $depth + 1, $maxTagBytes)[0]);
			$ifd->setTag($tag);
		}
		return [$ifd, $next];
	}

	/**
	 * Reads a run of the stream a scan has found to lie inside it.
	 * @param TBinaryStream $binary The reader.
	 * @param int $position Where in the stream the run begins.
	 * @param int $length Its length.
	 * @return ?string The bytes, or null when the stream does not give them after all: one
	 *   that is shorter than it said, or that fails.
	 */
	protected function scanBytes(TBinaryStream $binary, int $position, int $length): ?string
	{
		try {
			$binary->seek($position);
			return $binary->readBytes($length);
		} catch (TIOException | \RuntimeException $e) {
			return null;
		}
	}

	/**
	 * Indicates whether the document is big-endian.
	 * @return bool Whether the byte order is MM (big-endian).
	 */
	public function getIsBigEndian(): bool
	{
		return $this->_bigEndian;
	}

	/**
	 * Sets the byte order the document composes in.
	 * @param bool $value Whether to compose MM (big-endian) rather than II.
	 */
	public function setIsBigEndian(bool $value): void
	{
		$this->_bigEndian = $value;
	}

	/**
	 * Returns the byte-order mark.
	 * @return string 'MM' or 'II'.
	 */
	public function getByteOrder(): string
	{
		return $this->_bigEndian ? 'MM' : 'II';
	}

	/**
	 * Returns an IFD of the main chain.
	 * @param int $index The chain index (0 = IFD0). Default 0.
	 * @return ?TTIFFIfd The IFD, or null when absent.
	 */
	public function getIfd(int $index = 0): ?TTIFFIfd
	{
		return $this->_ifds[$index] ?? null;
	}

	/**
	 * Returns the main IFD chain.
	 * @return TTIFFIfd[] The IFDs in chain order.
	 */
	public function getIfds(): array
	{
		return $this->_ifds;
	}

	/**
	 * Appends an IFD to the main chain.
	 * @param TTIFFIfd $ifd The IFD.
	 */
	public function addIfd(TTIFFIfd $ifd): void
	{
		$this->_ifds[] = $ifd;
	}

	/**
	 * Removes an IFD from the main chain.
	 * @param int $index The chain index.
	 * @return ?TTIFFIfd The removed IFD, or null when absent.
	 */
	public function removeIfd(int $index): ?TTIFFIfd
	{
		$ifd = $this->_ifds[$index] ?? null;
		array_splice($this->_ifds, $index, 1);
		return $ifd;
	}

	/**
	 * Returns the anomalies noted while parsing.
	 * @return string[] The warnings.
	 */
	public function getWarnings(): array
	{
		return $this->_warnings;
	}

	/**
	 * Notes a parse anomaly.
	 * @param string $message The warning.
	 */
	protected function addWarning(string $message): void
	{
		$this->_warnings[] = $message;
	}

	/**
	 * Parses the TIFF header and IFD chain.
	 * @param string $bytes The TIFF bytes.
	 * @throws TIOException When the bytes are not a TIFF structure.
	 */
	protected function parse(string $bytes): void
	{
		if (strlen($bytes) < 8) {
			throw new TIOException('tiff_invalid', 'shorter than the 8-byte header');
		}
		$order = substr($bytes, 0, 2);
		if ($order === 'MM') {
			$this->_bigEndian = true;
		} elseif ($order === 'II') {
			$this->_bigEndian = false;
		} else {
			throw new TIOException('tiff_invalid', 'missing MM/II byte-order mark');
		}
		if ($this->readUShort($bytes, 2) !== self::Magic) {
			throw new TIOException('tiff_invalid', 'missing magic number 42');
		}
		$offset = $this->readULong($bytes, 4);
		$this->_readIfds = [];
		$this->startCounts(strlen($bytes), strlen($bytes));
		$this->_owned = [0 => 8];   // the header
		while ($offset > 0) {
			$this->countEntries(1);   // a directory is a part, whatever it holds
			if (!$this->claimIfd($offset)) {
				$this->addWarning("IFD chain loops back to offset $offset");
				break;
			}
			[$ifd, $offset] = $this->readIfd($bytes, $offset, 0);
			if ($ifd === null) {
				break;
			}
			$this->captureExternalData($ifd, $bytes, count($this->_ifds) === 1);
			$this->_ifds[] = $ifd;
		}
		$this->_unowned = $this->findUnowned($bytes);
	}

	/**
	 * Notes a run of the data as accounted for by the parse in progress: a directory, a
	 * value stored outside its entry, a strip or a tile.  Nothing is noted outside a
	 * {@see parse()} -- a maker note's directory is read from bytes of its own.
	 * @param int $offset Where the run begins.
	 * @param int $length Its length.
	 */
	protected function own(int $offset, int $length): void
	{
		if ($this->_owned !== null && $offset >= 0 && $length > 0) {
			$this->_owned[$offset] = max($this->_owned[$offset] ?? 0, $offset + $length);
		}
	}

	/**
	 * Finds the runs of the data that the parse accounted for in no way and that hold
	 * something: what lies between the directories, the values and the blocks, and after
	 * the last of them.  A run of zeros is padding and is not one.
	 * @param string $bytes The TIFF bytes.
	 * @return array<int, array{0: int, 1: int}> Where each run begins, and its length.
	 */
	protected function findUnowned(string $bytes): array
	{
		$owned = (array) $this->_owned + [strlen($bytes) => strlen($bytes)];
		$this->_owned = null;
		ksort($owned);
		$found = [];
		$position = 0;
		foreach ($owned as $offset => $end) {
			if ($offset > $position && strspn($bytes, "\0", $position, $offset - $position) < $offset - $position) {
				$found[] = [$position, $offset - $position];
			}
			$position = max($position, $end);
		}
		return $found;
	}

	/**
	 * Returns the runs of the data this document was parsed from that no directory, value
	 * or block of it accounts for and that hold something: what a vendor's own pointer
	 * leads to, what an editor left behind when it removed a field by unlinking it, or
	 * anything put there.  A document is laid out afresh when it is written
	 * ({@see toBinary()}), and these are not carried: nothing says what they are, so
	 * nothing could keep a pointer at them true.
	 * @return array<int, array{0: int, 1: int}> Where each run begins, and its length; none
	 *   for a document that was built, {@see scanStream() scanned}, or told to
	 *   {@see dropUnowned() let them go}.
	 */
	public function getUnownedRanges(): array
	{
		return $this->_unowned;
	}

	/**
	 * Lets go of the runs no field owns ({@see getUnownedRanges()}), and has the document
	 * say so ({@see getDropsUnowned()}) to whatever would otherwise write it as the bytes
	 * it was read from.
	 * @return int How many runs there were.
	 */
	public function dropUnowned(): int
	{
		$count = count($this->_unowned);
		if ($count > 0) {
			$this->_unowned = [];
			$this->_dropsUnowned = true;
		}
		return $count;
	}

	/**
	 * Tells whether runs no field owns were let go ({@see dropUnowned()}): a document that
	 * says so is not to be written as the bytes it was read from, which hold them still.
	 * @return bool Whether there were such runs and they were dropped.
	 */
	public function getDropsUnowned(): bool
	{
		return $this->_dropsUnowned;
	}

	/**
	 * Reads the directories a field points at, where it is a pointer: the one a field
	 * the caller named points at, and every one the {@see SubIfdsTag SubIFDs} field does.
	 * A directory is read once ({@see claimIfd()}), and one that cannot be read is left
	 * out.  Each offset followed is counted against the
	 * {@see TImageFile::getMaxParts() part ceiling}, read or not.
	 * @param TTIFFTag $tag The field.
	 * @param int $depth The sub-IFD recursion depth of the directory holding it.
	 * @param \Closure $read Reads the directory at an offset, or gives null.
	 * @throws TIOException When the document holds more directories and
	 *   entries than its ceiling and length allow.
	 */
	protected function readSubIfds(TTIFFTag $tag, int $depth, \Closure $read): void
	{
		$id = $tag->getId();
		$every = $id === self::SubIfdsTag;
		if ((!$every && !in_array($id, $this->_subIfdTags, true)) || $depth >= static::MaxIfds) {
			return;
		}
		$offsets = $tag->getIntegers();
		$children = [];
		foreach ($every ? $offsets : [$offsets[0] ?? 0] as $subOffset) {
			// Each directory a field points at is a part, whatever it holds: an empty
			// one costs an object and its place in the lists, and an offset that was
			// read before costs a line among the warnings.  Five bytes of file bought
			// either, uncounted.
			$this->countEntries(1);
			if (!$this->claimIfd($subOffset)) {
				$this->addWarning("tag $id points at the IFD at offset $subOffset, which was already read");
				continue;
			}
			$child = $read($subOffset);
			if ($child !== null) {
				$children[] = $child;
			}
		}
		$tag->setSubIfds($children);
	}

	/**
	 * Lists every directory of the document: those of the chain, each followed by the
	 * directories its fields point at, and theirs.
	 * @return TTIFFIfd[] The directories.
	 */
	public function getAllIfds(): array
	{
		$all = [];
		$pending = array_reverse($this->_ifds);
		while ($pending !== []) {
			$ifd = array_pop($pending);
			$all[] = $ifd;
			foreach (array_reverse($ifd->getTags()) as $tag) {
				foreach (array_reverse($tag->getSubIfds()) as $child) {
					$pending[] = $child;
				}
			}
		}
		return $all;
	}

	/**
	 * Captures the strip/tile/free data an IFD's offset-pair tags reference, so the
	 * blocks travel with the structure and are re-emitted (offsets rewritten) on compose.
	 * {@see pairBlocks()} says which bytes each block is, and which fields cannot be
	 * captured at all.
	 * @param TTIFFIfd $ifd The IFD: one of the chain, or one a field of another points at.
	 * @param string $bytes The TIFF bytes.
	 * @param bool $second Whether the IFD is the second of the chain, whose
	 *   {@see ThumbnailOffsetsTag thumbnail} is not captured here. Default false.
	 */
	protected function captureExternalData(TTIFFIfd $ifd, string $bytes, bool $second = false): void
	{
		$len = strlen($bytes);
		foreach (self::OffsetPairs as $offsetsId => $countsId) {
			if ($second && $offsetsId === self::ThumbnailOffsetsTag) {
				// The thumbnail of an Exif block is the block's to read, and its bytes are
				// spoken for where they are all there to be read.
				$at = (int) current($ifd->getTag($offsetsId)?->getIntegers() ?? []);
				$size = (int) current($ifd->getTag($countsId)?->getIntegers() ?? []);
				$this->own($at, $at + $size <= $len ? $size : 0);
				continue;
			}
			$spans = $this->pairBlocks($ifd, $offsetsId, $countsId, $len);
			if ($spans === null) {
				continue;
			}
			$blocks = [];
			foreach ($spans as [$blockOffset, $size]) {
				$this->claimBytes($size);
				$this->own($blockOffset, $size);
				$blocks[] = substr($bytes, $blockOffset, $size);
			}
			$ifd->getTag($offsetsId)->setExternalData($blocks);
		}
	}

	/**
	 * Claims an IFD offset for the parse in progress.  An IFD is read once however many
	 * pointers lead to it — the chain's next-IFD pointers and every sub-IFD tag share the
	 * one record — because each pointer costs twelve bytes while the IFD it names is read in
	 * full: two pointers back at their own IFD double the work at every level, and a chain
	 * of distinct IFDs that each point twice at the next does the same with no loop in it.
	 * @param int $offset The IFD table offset.
	 * @return bool Whether the offset is new; false when that IFD was already read.
	 */
	protected function claimIfd(int $offset): bool
	{
		if (isset($this->_readIfds[$offset])) {
			return false;
		}
		$this->_readIfds[$offset] = true;
		return true;
	}

	/**
	 * Counts an IFD's entries against the {@see TImageFile::getMaxParts() part ceiling}.
	 * Reading each IFD once still leaves overlapping ones: IFDs twelve bytes apart share
	 * their entries, so a file can declare thousands of them over the same bytes.
	 * @param int $count The entries the IFD holds.
	 * @throws TIOException When the document holds more entries than its ceiling and length allow.
	 */
	protected function countEntries(int $count): void
	{
		$this->_entryCount += $count;
		$this->assertCounts();
	}

	/**
	 * Holds the entries and the unpacked values together to the
	 * {@see TImageFile::getPartAllowance() part allowance} of what is held: all of the data
	 * for a read of the whole, and for a scan the values it has read, the strips and tiles
	 * it leaves in the source being claimed and not held.  They are counted
	 * as one, since a document may spend its allowance on either and the memory is the same.
	 * @throws TIOException When the document holds more than is allowed.
	 */
	private function assertCounts(): void
	{
		$values = intdiv($this->_valueBytes, TImageFile::BudgetBytesPerPart);
		TImageFile::assertPartCount($values);   // no length: see countValues()
		TImageFile::assertPartCount($this->_entryCount + $values, $this->_scanned ? $this->_heldBytes : $this->_dataBytes, $this->_entryBytes);
	}

	/**
	 * Starts the counts of a read: the entries, the bytes claimed and the memory of the
	 * unpacked values.
	 * @param int $entryBytes The length that adds to the part ceiling: that of the data, or
	 *   for a scan of a longer file the longest a file read whole may be.
	 * @param int $dataBytes The length of the data being read.
	 */
	protected function startCounts(int $entryBytes, int $dataBytes): void
	{
		$this->_entryCount = 0;
		$this->_entryBytes = $entryBytes;
		$this->_dataBytes = $dataBytes;
		$this->_claimedBytes = 0;
		$this->_heldBytes = 0;
		$this->_valueBytes = 0;
	}

	/**
	 * Claims the bytes of an out-of-line value or of a strip or tile for the read in
	 * progress.  A field costs twelve bytes while the value it points at may be most of
	 * the data, and nothing stops every field pointing at the same bytes: each would be
	 * copied, and a few thousand fields hold the data a few thousand times.  Together they
	 * may claim {@see MaxClaimShare twice} the length of the data — once for the bytes,
	 * and once more because real writers do point two fields at one value.  A caller
	 * refuses a length below zero before it claims: a byte count a file stores as a signed
	 * number would otherwise lower the tally, and read as a length from the end.
	 * @param int $bytes The length claimed, never negative.
	 * @throws TIOException When the fields and blocks claim more than that.
	 */
	protected function claimBytes(int $bytes): void
	{
		$this->_claimedBytes += $bytes;
		if ($this->_claimedBytes > static::MaxClaimShare * $this->_dataBytes) {
			throw new TIOException('tiff_invalid', 'its fields claim more bytes than the data holds');
		}
	}

	/**
	 * Counts the values a field unpacks into an array.  A number takes far more memory
	 * unpacked than in the file ({@see TTIFFDataType::getUnpackedSize()}): one part's worth
	 * for every {@see TImageFile::BudgetBytesPerPart} bytes, held to the
	 * {@see TImageFile::getMaxParts() part ceiling} itself.  The ceiling's allowance for the
	 * length of a file is not theirs: it is there so that a long file of ordinary records
	 * is not refused for being long, and an unpacked number costs what it costs whatever
	 * the length of the file it came from -- allowed that, every 256 bytes of a block
	 * bought 2,048 bytes of arrays.
	 * @param int $type The data type.
	 * @param int $count The number of values.
	 * @throws TIOException When the values take more than the ceiling allows.
	 */
	protected function countValues(int $type, int $count): void
	{
		$this->_valueBytes += $count * TTIFFDataType::getUnpackedSize($type, $count);
		$this->assertCounts();
	}

	/**
	 * Reads one IFD (and, on the main chain, its sub-IFDs).
	 * @param string $bytes The TIFF bytes.
	 * @param int $offset The IFD table offset.
	 * @param int $depth The sub-IFD recursion depth.
	 * @param int $valueBase The base added to out-of-line value offsets (makernotes
	 *   with makernote-relative addressing pass the note's offset). Default 0.
	 * @param bool $readNext Whether a next-IFD pointer follows the entries. Default true.
	 * @return array The [?TTIFFIfd, int nextOffset] pair.
	 */
	protected function readIfd(string $bytes, int $offset, int $depth, int $valueBase = 0, bool $readNext = true): array
	{
		$len = strlen($bytes);
		if ($offset < 0 || $offset + 2 > $len) {
			$this->addWarning("IFD offset $offset is outside the data");
			return [null, 0];
		}
		$count = $this->readUShort($bytes, $offset);
		if ($offset + 2 + $count * 12 + ($readNext ? 4 : 0) > $len) {
			$this->addWarning("IFD at $offset declares $count entries beyond the data");
			$count = max(0, intdiv($len - $offset - 2, 12));
		}
		$this->countEntries($count);
		$this->own($offset, min(2 + $count * 12 + ($readNext ? 4 : 0), $len - $offset));
		$ifd = new (static::IfdClass)();
		for ($i = 0; $i < $count; $i++) {
			$entry = $offset + 2 + $i * 12;
			$tagId = $this->readUShort($bytes, $entry);
			$type = $this->readUShort($bytes, $entry + 2);
			$valueCount = $this->readULong($bytes, $entry + 4);
			if (!TTIFFDataType::isValid($type)) {
				$this->addWarning("tag $tagId has unknown data type $type");
				continue;
			}
			$byteSize = TTIFFDataType::getSize($type) * $valueCount;
			if ($byteSize <= 4) {
				$data = substr($bytes, $entry + 8, max(0, $byteSize));
				$valueOffset = null;
			} else {
				$valueOffset = $valueBase + $this->readULong($bytes, $entry + 8);
				if ($valueOffset + $byteSize > $len) {
					$this->addWarning("tag $tagId value at $valueOffset runs past the data");
					continue;
				}
				$this->claimBytes($byteSize);
				$this->countValues($type, $valueCount);
				$this->own($valueOffset, $byteSize);
				$data = substr($bytes, $valueOffset, $byteSize);
			}
			$tag = new (static::TagClass)($tagId, $type, TTIFFDataType::unpack($type, $data, $this->_bigEndian));
			$tag->setOffset($valueOffset);
			$this->readSubIfds($tag, $depth, function (int $subOffset) use ($bytes, $depth): ?TTIFFIfd {
				$subIfd = $this->readIfd($bytes, $subOffset, $depth + 1)[0];
				if ($subIfd !== null) {
					$this->captureExternalData($subIfd, $bytes);   // a picture under this one has strips of its own
				}
				return $subIfd;
			});
			$ifd->setTag($tag);
		}
		$next = $readNext && $offset + 2 + $count * 12 + 4 <= $len ? $this->readULong($bytes, $offset + 2 + $count * 12) : 0;
		return [$ifd, $next];
	}

	/**
	 * Reads one IFD table anywhere in a byte block, without following sub-IFD pointers —
	 * the building block for the non-standard IFDs makernotes carry.  What it reads is
	 * metadata inside metadata, so a directory over a ceiling is not a file to refuse: it
	 * reads as absent, with a warning that says which ceiling.
	 * @param string $bytes The bytes containing the IFD.
	 * @param int $offset The IFD table offset.
	 * @param int $valueBase The base added to out-of-line value offsets. Default 0.
	 * @param bool $readNext Whether a next-IFD pointer follows the entries. Default true.
	 * @return array The [?TTIFFIfd, int nextOffset] pair: no directory where the bytes
	 *   hold none, or one with more entries, values or bytes claimed than may be held.
	 */
	public function readIfdAt(string $bytes, int $offset, int $valueBase = 0, bool $readNext = true): array
	{
		$this->startCounts(strlen($bytes), strlen($bytes));   // a read of its own, over bytes of its own
		try {
			return $this->readIfd($bytes, $offset, static::MaxIfds, $valueBase, $readNext);
		} catch (TIOException $e) {
			$this->addWarning("IFD at $offset was not read: " . $e->getMessage());
			return [null, 0];
		}
	}

	/**
	 * Composes the document back to TIFF bytes, recomputing every offset while pinning
	 * fields flagged {@see TTIFFTag::getPreserveOffset()} at their original positions.
	 * @throws TIOException When a field names blocks the read could not tell
	 *   apart ({@see getUnplacedBlocks()}), which a write would lose.
	 * @return string The TIFF bytes.
	 */
	public function toBinary(): string
	{
		// The blocks in the order of their offsets, with zeros between, joined once -- the
		// bytes {@see streamTo()} writes.  Placing each into a buffer of the whole length
		// copied that buffer for every block.
		[$writes] = $this->layoutWrites();
		usort($writes, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
		$parts = [];
		$position = 0;
		foreach ($writes as [$offset, $block]) {
			$bytes = is_string($block) ? $block : $block->read();
			$parts[] = str_repeat("\0", max(0, $offset - $position));   // zero-fill the gap
			$parts[] = $bytes;
			$position = max($position, $offset) + strlen($bytes);
		}
		return implode('', $parts);
	}

	/**
	 * Composes the document and writes it to a target, copying each strip/tile block that is
	 * a deferred {@see TSourceRange} straight from the source in bounded memory rather than
	 * materializing it, so a scanned TIFF far larger than memory is rewritten around a
	 * metadata edit.  The writes are emitted in ascending offset order with the gaps between
	 * them zero-filled, so no whole-file buffer is built.
	 * @param mixed $target A writable {@see StreamInterface} or PHP stream resource.
	 * @throws TInvalidDataTypeException When the target is neither.
	 * @throws TIOException When the target stops accepting bytes, or a source or the
	 *   target fails.
	 * @throws TIOException When a field names blocks the read could not tell
	 *   apart ({@see getUnplacedBlocks()}), which a write would lose; nothing is written.
	 * @return int The number of bytes written.
	 */
	public function streamTo(mixed $target): int
	{
		if (static::isStreamResource($target)) {
			$target = TStream::fromResource($target, false);
		}
		if (!$target instanceof StreamInterface) {
			throw new TInvalidDataTypeException('streamio_target_invalid', get_debug_type($target));
		}
		[$writes] = $this->layoutWrites();
		usort($writes, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
		return static::guardStream(static function () use ($writes, $target): int {
			$written = 0;
			$position = 0;
			foreach ($writes as [$offset, $block]) {
				// Zero-fill the gap, a piece at a time: before a value pinned far into a long
				// file it is as long as the strip that did not fit ahead of it.
				for ($gap = $offset - $position; $gap > 0; $gap -= $piece) {
					$written += static::writeBytes($target, str_repeat("\0", $piece = min($gap, static::GapPiece)));
				}
				$position = max($position, $offset);
				if (is_string($block)) {
					$written += static::writeBytes($target, $block);
					$position += strlen($block);
				} else {
					$written += $block->writeTo($target);
					$position += $block->getLength();
				}
			}
			return $written;
		});
	}

	/**
	 * Returns the length of the bytes {@see toBinary()} and {@see streamTo()} write, without
	 * writing them: nothing a lazy read left in its source is read for it.
	 * @throws TIOException When a field names blocks the read could not tell
	 *   apart ({@see getUnplacedBlocks()}).
	 * @return int The length in bytes.
	 */
	public function getComposedLength(): int
	{
		[$writes] = $this->layoutWrites();
		usort($writes, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
		$position = 0;
		foreach ($writes as [$offset, $block]) {
			$position = max($position, $offset) + $this->blockLength($block);
		}
		return $position;
	}

	/**
	 * Returns how many bytes of the document a lazy read left in its source: the strips
	 * and tiles held as {@see TSourceRange} windows, which {@see toBinary()} reads whole and
	 * {@see streamTo()} copies through.
	 * @return int The bytes left in the source: none for a document read whole or built.
	 */
	public function getDeferredLength(): int
	{
		$length = 0;
		foreach ($this->getAllIfds() as $ifd) {
			foreach (array_keys(self::OffsetPairs) as $offsetsId) {
				foreach ($ifd->getTag($offsetsId)?->getExternalData() ?? [] as $block) {
					$length += is_string($block) ? 0 : $block->getLength();
				}
			}
		}
		return $length;
	}

	/**
	 * Lays the document out and returns the ordered `[offset, block]` writes and the total
	 * size, where each block is either a byte string or a deferred {@see TSourceRange}.  Both
	 * {@see toBinary()} and {@see streamTo()} render from this, so their bytes match.
	 * @throws TIOException When a field names blocks the read could not tell
	 *   apart, before anything of the document is changed.
	 * @return array{0: array<int, array{0: int, 1: string|TSourceRange}>, 1: int}
	 */
	protected function layoutWrites(): array
	{
		// Every field moves in a fresh layout.  One whose blocks are not held would be
		// left naming the place they were, in a file that no longer has them there.
		foreach ($this->getUnplacedBlocks() as [, , $why]) {
			throw new TIOException('tiff_invalid', "$why, so the blocks it names cannot be told apart and a write would lose them");
		}

		// Normalize the offset-pair tags: byte counts from the captured blocks, and
		// ULong placeholder offsets (patched after allocation).
		$all = $this->getAllIfds();
		foreach ($all as $ifd) {
			$this->normalizeExternalData($ifd);
		}

		// Pin pass: reserve the value areas that must stay at their original offsets.
		$pins = [];
		foreach ($this->_ifds as $ifd) {
			$this->collectPins($ifd, $pins);
		}
		usort($pins, fn ($a, $b) => $a[0] <=> $b[0]);

		// Layout pass: place IFD tables and out-of-line values around the pins.
		[$this->_shared, $this->_runs] = $this->findSharedValues($all);
		$this->_claims = 0;
		$cursor = 8;
		$plan = [];
		foreach ($this->_ifds as $index => $ifd) {
			$plan[$index] = $this->layoutIfd($ifd, $cursor, $pins);
		}

		// Block pass: place the external data blocks and patch the offsets tags.
		$blockWrites = [];
		foreach ($all as $ifd) {
			foreach (array_keys(self::OffsetPairs) as $offsetsId) {
				$tag = $ifd->getTag($offsetsId);
				$blocks = $tag?->getExternalData();
				if ($blocks === null) {
					continue;
				}
				$offsets = [];
				foreach ($blocks as $block) {
					$blockOffset = $this->allocate($cursor, $this->blockLength($block), $pins);
					$offsets[] = $blockOffset;
					$blockWrites[] = [$blockOffset, $block];
					$this->_claims += $this->blockLength($block);
				}
				$tag->setValues($offsets);
			}
		}

		$total = $cursor;
		foreach ($pins as [$start, $size]) {
			$total = max($total, $start + $size);
		}

		$writes = [[0, $this->getByteOrder() . $this->packUShort(self::Magic) . $this->packULong($this->_ifds !== [] ? $plan[0]['table'] : 0)]];
		foreach ($plan as $index => $layout) {
			$next = $plan[$index + 1]['table'] ?? 0;
			$this->collectIfdWrites($writes, $layout, $next);
		}
		foreach ($blockWrites as $write) {
			$writes[] = $write;
		}
		foreach ($this->_runs as [$bytes, $at]) {
			$writes[] = [$at, $bytes];   // once, for every field that reads its value from it
		}
		// Values that share their bytes are each claimed in full when the document is read
		// again ({@see claimBytes()}), so one written with them is no shorter than the
		// reader allows for what it claims: zeros make up the difference.  It is never
		// longer for that than the document those values were read from, which held to the
		// same rule, and a document that shares nothing claims less than it is long.
		$least = intdiv($this->_claims + static::MaxClaimShare - 1, static::MaxClaimShare);
		if ($least > $total) {
			$writes[] = [$least - 1, "\0"];
			$total = $least;
		}
		$this->_shared = [];
		$this->_runs = [];
		return [$writes, $total];
	}

	/**
	 * Finds the out-of-line values that were read from the same bytes of the data and
	 * still hold them: one value area named by several fields, or areas that lie over one
	 * another.  A compact writer stores equal values once, and a document of such fields
	 * written with a copy for each grows by every copy -- an Exif block of fifty kilobytes
	 * came to ninety, which no JPEG segment holds, and the file could not be written after
	 * any change to it.  Each run of values that overlapped as they were read is written
	 * once, and every field that read its value from it reads it from there again.
	 *
	 * The fields are told by where they were read ({@see TTIFFTag::getOffset()}) and held to
	 * what they hold now: a value changed since no longer agrees with the bytes it lay
	 * over, and is given a place of its own.  Nothing is packed to find that out but the
	 * values whose places overlap, which a document read from an ordinary file has none of.
	 * @param TTIFFIfd[] $all Every directory of the document.
	 * @return array{0: array<int, array{0: int, 1: int}>, 1: array<int, array{0: string, 1: ?int}>}
	 *   The fields that share, by object id, each with its run and its place in it; and the
	 *   bytes of each run, with no place yet.
	 */
	protected function findSharedValues(array $all): array
	{
		$values = [];
		foreach ($all as $ifd) {
			foreach ($ifd->getTags() as $tag) {
				$size = TTIFFDataType::getSize($tag->getType()) * $tag->getCount();
				if ($size > 4 && $tag->getOffset() !== null && $tag->getSubIfds() === [] && $tag->getExternalData() === null && !$this->isPinned($tag)) {
					$values[] = [$tag->getOffset(), $size, $tag];
				}
			}
		}
		usort($values, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
		// The values in the order they were read in, gathered into the runs they overlapped in.
		$groups = [];
		$end = -1;
		foreach ($values as $value) {
			if ($value[0] >= $end) {
				$groups[] = [];
			}
			$groups[count($groups) - 1][] = $value;
			$end = max($end, $value[0] + $value[1]);
		}
		$shared = [];
		$runs = [];
		foreach ($groups as $group) {
			if (count($group) < 2) {
				continue;
			}
			$start = $group[0][0];
			$bytes = '';
			$members = [];
			foreach ($group as [$offset, $size, $tag]) {
				$at = $offset - $start;
				$data = TTIFFDataType::pack($tag->getType(), $tag->getValues(), $this->_bigEndian);
				$over = min(strlen($bytes) - $at, $size);
				if ($over < 0 || ($over > 0 && substr_compare($bytes, $data, $at, $over) !== 0)) {
					continue;   // changed since it was read, or left past the run by one that was
				}
				$bytes .= substr($data, $over);
				$members[spl_object_id($tag)] = [count($runs), $at];
			}
			if (count($members) > 1) {
				$shared += $members;
				$runs[] = [$bytes, null];
			}
		}
		return [$shared, $runs];
	}

	/**
	 * Returns a block's byte length, whether it is loaded bytes or a deferred range.
	 * @param string|TSourceRange $block The external-data block.
	 * @return int The length in bytes.
	 */
	protected function blockLength(string|TSourceRange $block): int
	{
		return is_string($block) ? strlen($block) : $block->getLength();
	}

	/**
	 * Rewrites an IFD's offset-pair tags from their captured blocks: the byte-counts
	 * tag gets the block lengths (widened to ULong when a length outgrows UShort) and
	 * the offsets tag becomes ULong placeholders sized to the block count.
	 * @param TTIFFIfd $ifd The chain IFD.
	 */
	protected function normalizeExternalData(TTIFFIfd $ifd): void
	{
		foreach (self::OffsetPairs as $offsetsId => $countsId) {
			$tag = $ifd->getTag($offsetsId);
			$blocks = $tag?->getExternalData();
			if ($blocks === null) {
				continue;
			}
			$lengths = array_map(fn ($block): int => $this->blockLength($block), $blocks);
			$countsTag = $ifd->getTag($countsId) ?? $ifd->setTagValues($countsId, TTIFFDataType::ULong, []);
			if ($countsTag->getType() !== TTIFFDataType::UShort && $countsTag->getType() !== TTIFFDataType::ULong) {
				$countsTag->setType(TTIFFDataType::ULong);
			} elseif ($countsTag->getType() === TTIFFDataType::UShort && $lengths !== [] && max($lengths) > 0xFFFF) {
				$countsTag->setType(TTIFFDataType::ULong);
			}
			$countsTag->setValues($lengths);
			$tag->setType(TTIFFDataType::ULong);
			$tag->setValues(array_fill(0, count($blocks), 0));
		}
	}

	/**
	 * Returns the reserved private spaces of the composed TIFF: the value areas that
	 * {@see TTIFFTag::setPreserveOffset()} pins at their original offsets — a camera's
	 * maker notes and any private IFD — as sorted, non-overlapping `[offset, length]`
	 * pairs.  These are exactly the ranges the layout pass places every other field
	 * around, so a {@see \Prado\IO\Stream\TReservedSpaceStream} built with them protects
	 * the same bytes the writer does.
	 * @return array<int, array{0: int, 1: int}> The reserved [offset, length] pairs.
	 */
	public function getReservedSpaces(): array
	{
		$pins = [];
		foreach ($this->_ifds as $ifd) {
			$this->collectPins($ifd, $pins);
		}
		$spaces = array_map(static fn (array $pin): array => [$pin[0], $pin[1]], $pins);
		usort($spaces, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
		return $spaces;
	}

	/**
	 * Collects the pinned value areas of an IFD tree.
	 * @param TTIFFIfd $ifd The IFD.
	 * @param array &$pins The [offset, size, TTIFFTag] pin list being built.
	 */
	protected function collectPins(TTIFFIfd $ifd, array &$pins): void
	{
		foreach ($ifd->getTags() as $tag) {
			if ($this->isPinned($tag)) {
				$pins[] = [$tag->getOffset(), TTIFFDataType::getSize($tag->getType()) * $tag->getCount(), $tag];
			}
			foreach ($tag->getSubIfds() as $child) {
				$this->collectPins($child, $pins);
			}
		}
	}

	/**
	 * Indicates whether a tag's value area is pinned: it must stay at its original offset
	 * on rewrite because internal absolute pointers reference it (a maker note or private
	 * IFD).  Only an out-of-line value — larger than the four-byte inline slot — parsed
	 * with a real offset qualifies; a built value has no offset to preserve.
	 *
	 * This is the single predicate shared by {@see collectPins()} (which reserves the
	 * ranges), {@see layoutIfd()} (which places every other field around them), and so
	 * {@see getReservedSpaces()}, so the reserved-space list can never drift from what the
	 * writer actually pins.
	 * @param TTIFFTag $tag The tag.
	 * @return bool Whether the value area is pinned at its original offset.
	 */
	protected function isPinned(TTIFFTag $tag): bool
	{
		return $tag->getPreserveOffset()
			&& $tag->getOffset() !== null
			&& $tag->getOffset() >= 8
			&& TTIFFDataType::getSize($tag->getType()) * $tag->getCount() > 4;
	}

	/**
	 * Allocates space at the cursor, skipping pinned ranges and keeping word alignment.
	 * @param int &$cursor The allocation cursor.
	 * @param int $size The bytes needed.
	 * @param array<array{int, int}> $pins The pinned [offset, length] ranges.
	 * @return int The allocated offset.
	 */
	protected function allocate(int &$cursor, int $size, array $pins): int
	{
		$cursor += $cursor & 1;
		$moved = true;
		while ($moved) {
			$moved = false;
			foreach ($pins as [$start, $pinSize]) {
				if ($cursor < $start + $pinSize && $start < $cursor + $size) {
					$cursor = $start + $pinSize + (($start + $pinSize) & 1);
					$moved = true;
				}
			}
		}
		$offset = $cursor;
		$cursor += $size;
		return $offset;
	}

	/**
	 * Assigns offsets to an IFD's table, out-of-line values, and sub-IFDs.
	 * @param TTIFFIfd $ifd The IFD.
	 * @param int &$cursor The allocation cursor.
	 * @param array $pins The pinned ranges.
	 * @return array The layout: table offset, per-tag value offsets, sub-IFD layouts.
	 */
	protected function layoutIfd(TTIFFIfd $ifd, int &$cursor, array $pins): array
	{
		$layout = ['ifd' => $ifd, 'table' => 0, 'values' => [], 'shared' => [], 'subs' => []];
		$layout['table'] = $this->allocate($cursor, 2 + count($ifd->getTags()) * 12 + 4, $pins);
		foreach ($ifd->getTags() as $id => $tag) {
			$size = TTIFFDataType::getSize($tag->getType()) * $tag->getCount();
			$children = count($tag->getSubIfds());
			if ($children > 0) {
				$size = 4 * $children;   // an offset for each directory the field points at
			} elseif ($this->isPinned($tag)) {
				$layout['values'][$id] = $tag->getOffset();
				continue;
			}
			$share = $this->_shared[spl_object_id($tag)] ?? null;
			if ($share !== null) {
				// One of several fields over one run of bytes: placed with the first of them.
				$this->_runs[$share[0]][1] ??= $this->allocate($cursor, strlen($this->_runs[$share[0]][0]), $pins);
				$layout['values'][$id] = $this->_runs[$share[0]][1] + $share[1];
				$layout['shared'][$id] = true;
			} elseif ($size > 4) {
				$layout['values'][$id] = $this->allocate($cursor, $size, $pins);
			}
		}
		foreach ($ifd->getTags() as $id => $tag) {
			foreach ($tag->getSubIfds() as $child) {
				$layout['subs'][$id][] = $this->layoutIfd($child, $cursor, $pins);
			}
		}
		return $layout;
	}

	/**
	 * Appends an IFD's table and out-of-line value writes (and its sub-IFDs') to the write
	 * list as `[offset, bytes]` pairs.
	 * @param array<int, array{0: int, 1: string|TSourceRange}> &$writes The write list being built.
	 * @param array $layout The {@see layoutIfd()} plan.
	 * @param int $nextOffset The next-IFD pointer value.
	 */
	protected function collectIfdWrites(array &$writes, array $layout, int $nextOffset): void
	{
		$ifd = $layout['ifd'];
		$table = $this->packUShort(count($ifd->getTags()));
		foreach ($ifd->getTags() as $id => $tag) {
			if (isset($layout['subs'][$id])) {
				$type = $tag->getType() === TTIFFDataType::Ifd ? TTIFFDataType::Ifd : TTIFFDataType::ULong;
				$data = implode('', array_map(fn (array $sub): string => $this->packULong($sub['table']), $layout['subs'][$id]));
				$count = count($layout['subs'][$id]);
			} else {
				$type = $tag->getType();
				$data = TTIFFDataType::pack($type, $tag->getValues(), $this->_bigEndian);
				$count = $tag->getCount();
			}
			$table .= $this->packUShort($id) . $this->packUShort($type) . $this->packULong($count);
			if (isset($layout['values'][$id])) {
				$table .= $this->packULong($layout['values'][$id]);
				$this->_claims += strlen($data);
				if (!isset($layout['shared'][$id])) {
					$writes[] = [(int) $layout['values'][$id], $data];   // a shared value is written with its run
				}
			} else {
				$table .= str_pad(substr($data, 0, 4), 4, "\0");
			}
		}
		$table .= $this->packULong($nextOffset);
		$writes[] = [(int) $layout['table'], $table];
		foreach ($layout['subs'] as $subs) {
			foreach ($subs as $sub) {
				$this->collectIfdWrites($writes, $sub, 0);
			}
		}
	}

	/**
	 * Reads an unsigned 16-bit integer in the document byte order.
	 * @param string $bytes The data.
	 * @param int $offset The read position.
	 * @return int The value.
	 */
	public function readUShort(string $bytes, int $offset): int
	{
		return unpack($this->_bigEndian ? 'n' : 'v', substr($bytes, $offset, 2))[1];
	}

	/**
	 * Reads an unsigned 32-bit integer in the document byte order.
	 * @param string $bytes The data.
	 * @param int $offset The read position.
	 * @return int The value.
	 */
	public function readULong(string $bytes, int $offset): int
	{
		return unpack($this->_bigEndian ? 'N' : 'V', substr($bytes, $offset, 4))[1];
	}

	/**
	 * Packs an unsigned 16-bit integer in the document byte order.
	 * @param int $value The value.
	 * @return string The two bytes.
	 */
	public function packUShort(int $value): string
	{
		return pack($this->_bigEndian ? 'n' : 'v', $value);
	}

	/**
	 * Packs an unsigned 32-bit integer in the document byte order.
	 * @param int $value The value.
	 * @return string The four bytes.
	 */
	public function packULong(int $value): string
	{
		return pack($this->_bigEndian ? 'N' : 'V', $value);
	}
}
