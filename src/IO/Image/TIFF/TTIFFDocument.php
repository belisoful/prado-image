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
use Prado\Exceptions\TInvalidOperationException;
use Prado\Exceptions\TIOException;
use Prado\IO\Image\TImageFile;
use Prado\IO\Image\TSourceRange;
use Prado\IO\Image\TSourceReader;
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
	 * @var array<int, int> The offsets tags of the older JPEG's tables (JPEGQTables,
	 *   JPEGDCTables, JPEGACTables), which name a table each and state no lengths: the
	 *   length of a quantization table is 64 bytes, and of a Huffman table 16 and the sum
	 *   of those sixteen counts.  The tables are captured and relocated as strips are; left
	 *   naming the places they had, every write of the file broke its picture.
	 */
	public const TableOffsets = [
		519 => 64,   // JPEGQTables
		520 => 16,   // JPEGDCTables, then the symbols the counts say
		521 => 16,   // JPEGACTables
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

	/**
	 * @var int The most bytes a document is laid out to: as many as the four bytes of an
	 *   offset address, the last of them at 0xFFFFFFFF.  A subclass names a smaller one
	 *   here to refuse a write sooner.
	 */
	protected const MaxAddressable = 0x100000000;

	/** @var int The most zeros {@see streamTo()} writes at once to fill a gap between blocks. */
	protected const GapPiece = 1048576;

	/**
	 * How many strips or tiles that are held are counted as one part.  A block is a string
	 * in a list, with a place in the lists it is read, measured and written through, and
	 * no directory entry: measured at 60 to 230 bytes beside its own, read, scrubbed and
	 * written back, where a part is paid for at {@see TImageFile::BudgetBytesPerPart}.
	 */
	public const BlocksPerPart = 6;

	/**
	 * How many strips or tiles a lazy read leaves in the source are counted as one part.
	 * Each is the range of the source it lies in, an object where a held block is a
	 * string, and here a framework component: measured at up to 660 bytes, read,
	 * scrubbed and written back, and at 90 to 380 in the sibling library, where the range
	 * is a plain object.  The most is a block that a scrub then cuts short, which is a
	 * range made twice.
	 */
	public const DeferredBlocksPerPart = 2;

	/**
	 * How many records of what a change in progress has changed are counted as one part
	 * ({@see keepChange()}): a part of a field or a directory as it was before the change,
	 * four entries of a list that grows by doubling, measured at 70 to 88 bytes a record
	 * beside the {@see TImageFile::BudgetBytesPerPart} of a part.
	 */
	public const KeptRecordsPerPart = 24;

	/** @var bool Whether the document is big-endian (MM) rather than little-endian (II). */
	private bool $_bigEndian = true;

	/** @var bool Whether the byte order is that of the values the document holds: it was read. */
	private bool $_byteOrderFixed = false;

	/** @var TTIFFIfd[] The main IFD chain (IFD0, IFD1, ...). */
	private array $_ifds = [];

	/** @var string[] The parse anomalies encountered. */
	private array $_warnings = [];

	/** @var int[] The tag ids parsed recursively as sub-IFD pointers. */
	private array $_subIfdTags = [self::ExifIfdTag, self::GpsIfdTag, self::InteropIfdTag];

	/** @var bool Whether the document came from a metadata-only {@see scanStream()}. */
	private bool $_scanned = false;

	/**
	 * @var bool Whether the document is a TIFF file, whose second directory is its second
	 *   page: the JPEG stream that one names is carried as the blocks of any page are, and
	 *   not left to the reader of an Exif block as its thumbnail ({@see ThumbnailOffsetsTag}).
	 */
	private bool $_isFile = false;

	/** @var mixed The stream a scan left strip and tile data in, which {@see streamTo()} does not write to; null where it left none. */
	private mixed $_source = null;

	/**
	 * @var bool Whether a read of the source that fails inside its confirmed length is
	 *   refused rather than taken for the end of the data: so for a scan that keeps the
	 *   strips in the source, which is a file to be written again.
	 */
	private bool $_strictReads = false;

	/** @var int The stream position of the TIFF start, for deferred strip ranges. */
	private int $_scanBase = 0;

	/**
	 * @var array<int, true|TTIFFIfd> The IFDs the parse has read, chain and sub-IFDs alike,
	 *   under the key of their offset ({@see ifdKey()}): the directory, or true while it is
	 *   being read and for one that could not be.
	 */
	private array $_readIfds = [];

	/**
	 * @var array<int, int> Where the next-IFD pointer of each directory read under a field
	 *   leads, under the key of the directory's offset, for a chain that comes to it as
	 *   one of its pages ({@see readChainIfd()}); none for a pointer of zero.
	 */
	private array $_readNexts = [];

	/** @var array<int, true> The keys of the directories being read ({@see ifdKey()}): a field that names one waits for it. */
	private array $_reading = [];

	/**
	 * @var array<int, array{0: TTIFFTag, 1: array<int, array{0: int, 1: int}>}> The fields
	 *   that name a directory not read when they were ({@see readSubIfds()}): each with,
	 *   for each such directory, how many of the others it names come before it, and the
	 *   key of its offset.
	 */
	private array $_waiting = [];

	/** @var int[] The numbers the rounds of the keys of {@see $_readIfds} are made with ({@see ifdKey()}), chosen for the process. */
	private static array $_keyRounds = [];

	/** @var int The directory entries the parse has read, for the part ceiling. */
	private int $_entryCount = 0;

	/** @var int The strips and tiles the read holds, for the part ceiling. */
	private int $_blockCount = 0;

	/** @var int The strips and tiles the read has left in the source, for the part ceiling. */
	private int $_deferredCount = 0;

	/** @var int The records a change in progress keeps of the fields and directories, for the part ceiling ({@see keepChange()}). */
	private int $_keptRecords = 0;

	/** @var int The length of the data being parsed, for the part ceiling; zero when scanning a stream. */
	private int $_entryBytes = 0;

	/** @var int The length of the data the parse in progress reads from. */
	private int $_dataBytes = 0;

	/** @var int The bytes the out-of-line values and blocks of the parse in progress have taken from the data. */
	private int $_claimedBytes = 0;

	/**
	 * @var int The bytes the read holds that its parts are paid for beside: the values a
	 *   scan has read whole, and for a read {@see countWith() counted with} another what
	 *   that one was paid for by and the values and blocks this one has copied since.
	 */
	private int $_heldBytes = 0;

	/** @var int The memory the unpacked values of the parse in progress take. */
	private int $_valueBytes = 0;

	/**
	 * @var int The part of those bytes that the values of the fields are: what the scan
	 *   read whole, and what each field has held since ({@see holdValue()}).
	 */
	private int $_heldValues = 0;

	/** @var array<int, TTIFFTag> The fields whose values a scanned document counts as held, by object id ({@see holdDirectory()}). */
	private array $_heldTags = [];

	/** @var array<int, TTIFFIfd> The directories whose fields a scanned document counts, by object id. */
	private array $_heldIfds = [];

	/**
	 * @var bool Whether a directory may have left the document with its fields still
	 *   counted: a pointer removed, a page taken out ({@see settleHeld()}).
	 */
	private bool $_heldStale = false;

	/**
	 * @var ?list<mixed> What puts back what the changes in progress have changed, four
	 *   entries a record: what puts it back, the object, the part of it, and what that
	 *   part was ({@see keepChange()}); null when no change is in progress.
	 */
	private static ?array $_log = null;

	/**
	 * @var array<int|string, int|true> The objects the innermost change in progress has
	 *   kept whole, by object id, each with where its record lies in the log
	 *   ({@see keeps()}), and the parts of directories it has kept, by object id and part
	 *   ({@see keepsPart()}).
	 */
	private static array $_kept = [];

	/** @var int The number of the innermost change in progress, or none ({@see getChange()}). */
	private static int $_change = 0;

	/** @var int How many changes have begun, by which each is numbered. */
	private static int $_changes = 0;

	/**
	 * @var array<int, int> The documents, blocks and directories made while a change was
	 *   in progress, by object id, each with the number of the change that made it
	 *   ({@see noteMade()}): that change does not keep them, and a change inside it does.
	 */
	private static array $_made = [];

	/** @var int The number of the outermost change in progress, or none ({@see getFirstChange()}). */
	private static int $_first = 0;

	/**
	 * @var array<int, array{0: TTIFFDocument, 1: int}> The documents that count what the changes
	 *   in progress keep, by object id, each with the bytes of the values it counts
	 *   ({@see holdKept()}); the records it counts as parts ({@see countRecord()}).
	 */
	private static array $_keepers = [];

	/** @var array<string, ?\Closure> What puts back a place in each list of what the document holds ({@see register()}). */
	private static array $_putBack = ['_heldTags' => null, '_heldIfds' => null];

	/**
	 * @var bool Whether the parts are paid for beside the bytes held and not beside the
	 *   length of the data: those of a scan, and of a read {@see countWith() counted with} another.
	 */
	private bool $_countsHeld = false;

	/** @var bool Whether the counts of a read go on from those {@see countWith()} took. */
	private bool $_countsOn = false;

	/** @var ?array<int, int> Where each run of bytes a parse in progress has accounted for begins and ends; null when none is. */
	private ?array $_owned = null;

	/**
	 * @var array<int, array{0: int, 1: int}> The runs of entries the parse read and did
	 *   not take, and of the values they named: where each begins, and its length.
	 */
	private array $_dropped = [];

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

	/** @var array<int, array{0: string|TSourceRange, 1: ?int}> For the layout in progress, the bytes of each shared run and where it was placed. */
	private array $_runs = [];

	/** @var array<int, int> Where the layout in progress places each directory's table, by the directory. */
	private array $_tables = [];

	/** @var array<int, int> For the layout in progress, where the next-IFD pointer of each page of the chain leads, by the page. */
	private array $_nexts = [];

	/** @var int For the layout in progress, the bytes its out-of-line values and blocks will claim when it is read. */
	private int $_claims = 0;

	/**
	 * Constructs an empty big-endian document.
	 */
	final public function __construct()
	{
		self::noteMade($this);
		parent::__construct();
	}

	/**
	 * Makes a copy of a document a document of its own: its directories and their fields are
	 * copied, each once however many fields name it or directories hold it, and named and
	 * held in the copy as they were.  What is left in the source stays there, and the copy
	 * reads from it as this one does.  A copy of a scanned document counts what its own
	 * fields hold, and nothing of what a change in progress keeps of the one it was copied
	 * from ({@see keepChanges()}); the copy itself such a change does not keep
	 * ({@see noteMade()}).
	 */
	public function __clone()
	{
		parent::__clone();
		self::noteMade($this);
		$kept = $this->_ifds === [] ? 0 : $this->countKeptBeside();
		$ifds = $fields = $uses = [];
		foreach ($this->getAllIfds() as $ifd) {
			$ifds[spl_object_id($ifd)] = [$ifd, clone $ifd];
		}
		foreach ($ifds as [$ifd, $copy]) {
			$copied = $copy->getTags();
			foreach ($ifd->getTags() as $tagId => $tag) {
				$id = spl_object_id($tag);
				$uses[$id] = ($uses[$id] ?? 0) + 1;
				if (isset($fields[$id])) {
					$copy->setTag($fields[$id]);   // a field another of the directories holds as well
					continue;
				}
				$fields[$id] = $copied[$tagId];
				$named = [];
				foreach ($tag->getNamedIfds() as $child) {
					$named[] = $ifds[spl_object_id($child)][1];
				}
				$fields[$id]->setNamedIfds($named, $tag->getLinkedPlaces());
			}
		}
		foreach ($this->_ifds as $index => $ifd) {
			$this->_ifds[$index] = $ifds[spl_object_id($ifd)][1];
		}
		$unplaced = [];
		foreach ($this->_unplaced as [$ifd, $tag, $why]) {
			if (isset($ifds[spl_object_id($ifd)], $fields[spl_object_id($tag)])) {   // and none that has left the document
				$unplaced[] = [$ifds[spl_object_id($ifd)][1], $fields[spl_object_id($tag)], $why];
			}
		}
		$this->_unplaced = $unplaced;
		// What a read or a layout in progress works with is of the document it is made for.
		$this->_readIfds = $this->_readNexts = $this->_reading = $this->_waiting = [];
		$this->_shared = $this->_runs = $this->_tables = $this->_nexts = [];
		$this->_heldTags = $this->_heldIfds = [];
		if (!$this->_scanned) {
			return;
		}
		$held = 0;
		foreach ($ifds as [, $copy]) {
			$copy->setHeldBy($this, true);
			$this->_heldIfds[spl_object_id($copy)] = $copy;
		}
		foreach ($fields as $id => $tag) {
			$tag->setUsesIn($this, $uses[$id]);
			$this->_heldTags[spl_object_id($tag)] = $tag;
			$held += $tag->getHeld();
		}
		$this->_heldBytes += $held - $this->_heldValues - $kept;
		$this->_heldValues = $held;
		$this->_heldStale = false;
		$this->_keptRecords = 0;
	}

	/**
	 * Returns the bytes a change in progress keeps that the document this one was copied from
	 * counts beside what it holds ({@see holdKept()}).  That document is known by the
	 * directories the two still share.
	 * @return int The bytes: none where no change is in progress.
	 */
	private function countKeptBeside(): int
	{
		foreach ($this->_ifds[0]->getHolders() as $holder) {
			if ($holder->_ifds === $this->_ifds) {
				return self::$_keepers[spl_object_id($holder)][1] ?? 0;
			}
		}
		return 0;
	}

	/**
	 * Parses a TIFF structure from bytes.
	 * @param string $bytes The TIFF bytes (from the byte-order mark on).
	 * @param ?int[] $subIfdTags The tag ids to parse as sub-IFD pointers; null for the
	 *   EXIF/GPS/Interoperability defaults.
	 * @param ?self $counted A document read from the same file, which the bytes are part
	 *   of, to have this one {@see countWith() counted with}; null for a read of its own.
	 * @param bool $isFile Whether the bytes are a TIFF file, whose second directory is
	 *   its second page and not the thumbnail of an Exif block. Default false.
	 * @throws TIOException When the bytes are not a TIFF structure.
	 * @return static The parsed document.
	 */
	public static function fromString(string $bytes, ?array $subIfdTags = null, ?self $counted = null, bool $isFile = false): static
	{
		$tiff = new static();
		$tiff->_isFile = $isFile;
		if ($subIfdTags !== null) {
			$tiff->_subIfdTags = $subIfdTags;
		}
		if ($counted !== null) {
			$tiff->countWith($counted);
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
	 * @throws TIOException When the bytes are not a TIFF structure, or the stream fails or
	 *   holds more than the {@see \Prado\IO\Image\TImageFile::getMaxFileSize() file ceiling}.
	 * @return static The parsed document.
	 */
	public static function fromStream(mixed $stream, ?array $subIfdTags = null): static
	{
		return static::fromString(static::boundedBytes($stream), $subIfdTags);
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
	 * @param bool $isFile Whether the stream holds a TIFF file ({@see fromString()}). Default false.
	 * @throws TInvalidDataTypeException When the source is not a stream.
	 * @throws TIOException When the stream is not seekable or not a TIFF structure, or
	 *   fails where the scan has no reading to give up for it.
	 * @return static The scanned document.
	 */
	public static function scanStream(mixed $stream, ?array $subIfdTags = null, ?int $maxTagBytes = null, bool $deferStrips = false, bool $isFile = false): static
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
		return static::guardStream(static function () use ($stream, $subIfdTags, $maxTagBytes, $deferStrips, $isFile): static {
			$tiff = new static();
			$tiff->_isFile = $isFile;
			if ($subIfdTags !== null) {
				$tiff->_subIfdTags = $subIfdTags;
			}
			$tiff->_scanned = true;
			$tiff->_scanBase = $stream->tell();
			$tiff->_strictReads = $deferStrips;
			$tiff->_source = $deferStrips ? $stream : null;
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
		$this->_source = $stream;
		$second = $this->_isFile ? null : ($this->_ifds[1] ?? null);
		foreach ($this->getAllIfds() as $ifd) {
			$this->findUnreadAddresses($ifd);
			foreach (self::OffsetPairs as $offsetsId => $countsId) {
				if ($ifd === $second && $offsetsId === self::ThumbnailOffsetsTag) {
					continue;
				}
				$placed = $this->pairBlocks($ifd, $offsetsId, $countsId, $this->_dataBytes, true);
				if ($placed === null) {
					continue;
				}
				[$starts, $sizes] = $placed;
				$blocks = [];
				foreach ($starts as $index => $blockOffset) {
					$size = $sizes[$index];
					$this->claimBytes($size);   // written out in full, however many name the same bytes
					$blocks[] = $size === 0 ? '' : new TSourceRange($stream, $this->_scanBase + $blockOffset, $size);
				}
				$ifd->getTag($offsetsId)->setExternalData($blocks);
			}
			$this->captureTables($ifd, $this->_dataBytes, fn (int $at, int $length): TSourceRange => new TSourceRange($stream, $this->_scanBase + $at, $length), false);
		}
	}

	/**
	 * Notes the fields of a directory that say where something lies -- the offsets of
	 * strips, tiles and tables, their byte counts, the pointers at directories -- that a
	 * lazy read left in the source and that are longer than may be read whole
	 * ({@see TTIFFTag::canBeRead()}).  What they name is not found, and a write would leave
	 * them naming places in a file laid out afresh, where those bytes no longer are: they
	 * are remembered with the fields whose blocks cannot be told apart
	 * ({@see getUnplacedBlocks()}), which a write refuses.
	 * @param TTIFFIfd $ifd The directory.
	 */
	protected function findUnreadAddresses(TTIFFIfd $ifd): void
	{
		foreach ($ifd->getTags() as $id => $tag) {
			$counts = array_search($id, self::OffsetPairs, true);
			$addresses = isset(self::OffsetPairs[$id]) || isset(self::TableOffsets[$id]) || $counts !== false
				|| $id === self::SubIfdsTag || in_array($id, $this->_subIfdTags, true);
			if ($addresses && !$tag->canBeRead()) {
				$why = sprintf('tag %d is %d bytes left in the source, more than may be read whole', $id, $tag->getCount() * TTIFFDataType::getSize($tag->getType()));
				$this->addWarning($why);
				// Byte counts are the offsets field's: it is the one a caller gives the blocks.
				$this->_unplaced[] = [$ifd, $counts !== false ? ($ifd->getTag($counts) ?? $tag) : $tag, $why];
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
	 *
	 * Every block that is paired is counted against the
	 * {@see TImageFile::getMaxParts() part ceiling} ({@see countBlocks()}) before anything
	 * is made of it, whatever type the two fields are stored in: a field of bytes is held
	 * as a string and has cost nothing until here, where each of its bytes names a block.
	 * The places are two lists of numbers and no record for each block, which a file of
	 * two bytes a strip would have several hundred bytes of.
	 * @param TTIFFIfd $ifd The directory.
	 * @param int $offsetsId The offsets tag.
	 * @param int $countsId The byte-counts tag.
	 * @param int $length The length of the data the offsets are measured in.
	 * @param bool $deferred Whether the blocks are left in the source, each as a range of
	 *   it, and not held. Default false.
	 * @throws TIOException When the document holds more blocks, entries and
	 *   values than its ceiling and length allow.
	 * @return ?array{0: int[], 1: int[]} Where each block begins, and how long each is, in
	 *   the order of the field; or null when the directory has no such field or its blocks
	 *   are not captured.
	 */
	protected function pairBlocks(TTIFFIfd $ifd, int $offsetsId, int $countsId, int $length, bool $deferred = false): ?array
	{
		$offsetsTag = $ifd->getTag($offsetsId);
		if ($offsetsTag === null) {
			return null;
		}
		if (!$offsetsTag->canBeRead() || !($ifd->getTag($countsId)?->canBeRead() ?? true)) {
			return null;   // what neither says is noted where it is found ({@see findUnreadAddresses()})
		}
		// Counted before the numbers are asked for: a field held as bytes is unpacked to be read.
		$this->countBlocks(max($offsetsTag->getCount(), $ifd->getTag($countsId)?->getCount() ?? 0), $deferred);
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
		$short = 0;
		foreach ($offsets as $i => $blockOffset) {
			$size = $counts[$i];
			if ($blockOffset < 0 || $size < 0 || $blockOffset > $length) {
				$offsets[$i] = 0;
				$counts[$i] = 0;
				$short++;
			} elseif ($blockOffset + $size > $length) {
				$counts[$i] = $length - $blockOffset;
				$short++;
			}
		}
		if ($short > 0) {
			$this->addWarning("tag $offsetsId has $short of its blocks cut short: each runs past the data, or has a negative offset or byte count");
		}
		return [$offsets, $counts];
	}

	/**
	 * Lists the offsets fields whose blocks the read could not tell apart and that are
	 * still as they were read: offsets with no byte counts, or with a different number of
	 * them, and a field that says where something lies that a lazy read left in its
	 * source and is too long to read whole ({@see findUnreadAddresses()}).  The bytes
	 * they point at are not held, so {@see toBinary()} and {@see streamTo()} refuse to
	 * write the document while it has one: every other field moves, and these would be
	 * left pointing at where their blocks used to be.  A caller that would write the
	 * document without those blocks removes the fields ({@see removeUnplacedBlocks()}), or
	 * gives each its blocks ({@see TTIFFTag::setExternalData()}).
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
		$listed = [];
		foreach ($this->_unplaced as [$ifd, $tag, $why]) {
			if (isset($held[spl_object_id($ifd)]) && !isset($listed[spl_object_id($tag)]) && $ifd->getTag($tag->getId()) === $tag && $tag->getExternalData() === null) {
				$unplaced[] = [$ifd, $tag->getId(), $why];
				$listed[spl_object_id($tag)] = true;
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
			if (isset(self::OffsetPairs[$offsetsId])) {
				$ifd->removeTag(self::OffsetPairs[$offsetsId]);
			}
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
		$binary = new TSourceReader($stream);
		try {
			$order = $binary->readBytes(2);
		} catch (TIOException $e) {
			throw new TIOException('tiff_invalid', 'shorter than the 8-byte header');
		}
		if ($order === 'MM') {
			$this->_bigEndian = true;
		} elseif ($order === 'II') {
			$this->_bigEndian = false;
		} else {
			throw new TIOException('tiff_invalid', 'missing MM/II byte-order mark');
		}
		$this->_byteOrderFixed = true;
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
		$this->_readNexts = [];
		$this->_waiting = [];
		$length = TImageFile::sourceEnd($binary) - $base;
		// The length earns a scan the parts it earns a file read whole, and no more than
		// the longest such file would: a scan holds the structure of a file of any length.
		$this->startCounts(min($length, TImageFile::getMaxFileSize() ?? $length), $length, true);
		$pages = [];
		while ($offset > 0) {
			$this->countEntries(1);   // a directory is a part, whatever it holds
			if (!$this->claimIfd($offset)) {
				$offset = $this->readChainIfd($offset, $pages);
				continue;
			}
			$at = $offset;
			$this->_reading[$this->ifdKey($at)] = true;
			[$ifd, $offset] = $this->scanIfd($binary, $base, $offset, 0, $maxTagBytes);
			unset($this->_reading[$this->ifdKey($at)]);
			if ($ifd === null) {
				break;
			}
			$this->_readIfds[$this->ifdKey($at)] = $ifd;
			$this->_ifds[] = $ifd;
			$pages[spl_object_id($ifd)] = true;
		}
		$this->nameWaiting();
	}

	/**
	 * Takes the directory a chain's next-IFD pointer leads to, where it was read before.
	 * One read under a field of an earlier page -- a SubIFDs field, the Exif pointer -- is
	 * a page as well: it is the page, held where it was read and written once, and the
	 * chain goes on from where its own next-IFD pointer leads.  Read, it stopped the
	 * chain, and the pages after it were lost.  A page come to again is a loop, and ends
	 * the chain.
	 * @param int $offset Where the pointer leads.
	 * @param array<int, true> &$pages The pages so far, by object id.
	 * @return int Where the chain goes on: zero, where it ends.
	 */
	protected function readChainIfd(int $offset, array &$pages): int
	{
		$key = $this->ifdKey($offset);
		$ifd = $this->_readIfds[$key];
		if (!$ifd instanceof TTIFFIfd || isset($pages[spl_object_id($ifd)])) {
			$this->addWarning("IFD chain loops back to offset $offset");
			return 0;
		}
		$this->_ifds[] = $ifd;
		$pages[spl_object_id($ifd)] = true;
		return $this->_readNexts[$key] ?? 0;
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
		if ($offset < 0 || $offset + 2 > $len) {   // below zero: a pointer stored in a signed type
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
				// A pointer is read where it can be, held or not: left in the source, the
				// directories it names were not read, and it was written naming their places
				// in a file laid out afresh.
				$pointer = $this->_strictReads && $ceiling !== null && $byteSize <= $ceiling
					&& ($tagId === self::SubIfdsTag || in_array($tagId, $this->_subIfdTags, true));
				if ($ceiling !== null && $this->_heldBytes + $byteSize > $ceiling && !$pointer) {
					if ($this->_strictReads) {
						// Left out of a file to be written, the field was written without it.
						// It is left in the source as a strip is, written from there and read
						// whole only when it is asked for.
						$this->claimBytes($byteSize);
						$this->countBlocks(1, true);
						$tag = new (static::TagClass)($tagId, $type);
						$tag->setDeferredValue(new TSourceRange($this->_source, $this->_scanBase + $valueOffset, $byteSize), $this->getIsBigEndian());
						$tag->setOffset($valueOffset);
						$ifd->setTag($tag);
						continue;
					}
					$this->addWarning("tag $tagId value of $byteSize bytes is more than the scan may still hold");
					continue;
				}
				$this->claimBytes($byteSize);
				$this->_heldBytes += $byteSize;   // read whole, where a strip is left in the source
				$this->_heldValues += $byteSize;
				$this->countValues($type, $valueCount);
				$data = $this->scanBytes($binary, $base + $valueOffset, $byteSize);
				if ($data === null) {
					$this->addWarning("tag $tagId value at $valueOffset runs past the data");
					continue;
				}
			}
			$tag = new (static::TagClass)($tagId, $type, TTIFFDataType::unpack($type, $data, $this->getIsBigEndian()));
			$tag->setOffset($valueOffset);
			$this->readSubIfds($tag, $depth, fn (int $subOffset): array => $this->scanIfd($binary, $base, $subOffset, $depth + 1, $maxTagBytes));
			$ifd->setTag($tag);
		}
		$this->holdDirectory($ifd);
		return [$ifd, $next];
	}

	/**
	 * Reads a run of the stream a scan has found to lie inside it.  A scan for metadata
	 * alone takes a stream that does not give the run for one that ends there.  A scan
	 * that keeps the strips in the source does not: the document is a file to be written
	 * again, and one read short of a directory was written as a file of no fields over
	 * the photograph it was read from.
	 * @param TBinaryStream $binary The reader.
	 * @param int $position Where in the stream the run begins.
	 * @param int $length Its length.
	 * @throws TIOException When the stream fails or ends inside its confirmed length,
	 *   in a scan that keeps the strips in the source.
	 * @return ?string The bytes, or null when the stream does not give them after all: one
	 *   that is shorter than it said, or that fails.
	 */
	protected function scanBytes(TBinaryStream $binary, int $position, int $length): ?string
	{
		try {
			$binary->seek($position);
			return $binary->readBytes($length);
		} catch (TIOException | \RuntimeException $e) {
			if ($this->_strictReads) {
				throw $e;
			}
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
	 * Sets the byte order the document composes in.  A document read from bytes holds
	 * values whose order is those bytes' -- text in UTF-16, a maker note, a field of
	 * bytes that packs numbers -- and is refused another: composed in it, they were
	 * written as they were and read as other values, and a field that holds an IPTC
	 * record set read as none ({@see getIsByteOrderFixed()}).
	 * @param bool $value Whether to compose MM (big-endian) rather than II.
	 * @throws TInvalidOperationException When the document's order is fixed and the value is the
	 *   other order; nothing changes.
	 */
	public function setIsBigEndian(bool $value): void
	{
		if ($value !== $this->_bigEndian && $this->_byteOrderFixed) {
			throw new TInvalidOperationException('tiff_byte_order_fixed', $this->getByteOrder());
		}
		$this->_bigEndian = $value;
	}

	/**
	 * Tells whether the byte order of the document is that of the values it holds, and
	 * is no longer the caller's to change ({@see setIsBigEndian()}): so for a document
	 * read from bytes, and not for one made from nothing.
	 * @return bool Whether it is.
	 */
	public function getIsByteOrderFixed(): bool
	{
		return $this->_byteOrderFixed;
	}

	/**
	 * Sets whether the byte order of the document is that of the values it holds.  A
	 * caller that knows the values it holds are none whose bytes depend on it -- a TIFF
	 * file the library wrote from a picture, with no metadata yet -- frees it.
	 * @param bool $value Whether it is.
	 */
	public function setIsByteOrderFixed(bool $value): void
	{
		$this->_byteOrderFixed = $value;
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
	 * Appends an IFD to the main chain.  A scanned document counts what its fields hold,
	 * and those of the directories they name, as held ({@see holdValue()}).
	 * @param TTIFFIfd $ifd The IFD.
	 * @throws TIOException When a scanned document would hold more than may
	 *   be read whole, before anything changes.
	 */
	public function addIfd(TTIFFIfd $ifd): void
	{
		if ($this->_scanned) {
			[, , $bytes] = $this->reach([$ifd], []);
			if ($bytes > 0) {
				$this->assertHolds($bytes);
			}
			$this->adopt(...$this->reach([$ifd], []));
		}
		$this->keepState();
		$this->_ifds[] = $ifd;
	}

	/**
	 * Removes an IFD from the main chain.
	 * @param int $index The chain index.
	 * @return ?TTIFFIfd The removed IFD, or null when no IFD has that index -- one below
	 *   zero among them, which names no page and removes none.
	 */
	public function removeIfd(int $index): ?TTIFFIfd
	{
		$ifd = $this->_ifds[$index] ?? null;
		if ($ifd !== null) {
			// Spliced only where the index names a page: a negative one counts from the end.
			$this->keepState();
			array_splice($this->_ifds, $index, 1);
			// The page, and what only it led to, are let go by the next count: counted
			// again for each page, the pages of a file removed one at a time were the
			// square of their number.
			$this->_heldStale = $this->_heldStale || $this->_scanned;
		}
		return $ifd;
	}

	/**
	 * Removes IFDs from the main chain, all in one pass: a chain of thousands of pages
	 * taken apart one {@see removeIfd()} at a time moves every page after each.
	 * @param int[] $indexes The chain indexes, in any order; one that names no IFD is passed over.
	 * @return int How many IFDs were removed.
	 */
	public function removeIfds(array $indexes): int
	{
		$gone = array_fill_keys($indexes, true);
		$kept = [];
		foreach ($this->_ifds as $index => $ifd) {
			if (!isset($gone[$index])) {
				$kept[] = $ifd;
			}
		}
		$removed = count($this->_ifds) - count($kept);
		$this->keepState();
		$this->_ifds = $kept;
		$this->_heldStale = $this->_heldStale || ($this->_scanned && $removed > 0);   // the pages, and what only they led to
		return $removed;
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
		$this->_byteOrderFixed = true;
		if ($this->readUShort($bytes, 2) !== self::Magic) {
			throw new TIOException('tiff_invalid', 'missing magic number 42');
		}
		$offset = $this->readULong($bytes, 4);
		$this->_readIfds = [];
		$this->_readNexts = [];
		$this->_waiting = [];
		$this->startCounts(strlen($bytes), strlen($bytes));
		$this->_owned = [0 => 8];   // the header
		$this->_dropped = [];
		$pages = [];
		while ($offset > 0) {
			$this->countEntries(1);   // a directory is a part, whatever it holds
			if (!$this->claimIfd($offset)) {
				$offset = $this->readChainIfd($offset, $pages);
				continue;
			}
			$at = $offset;
			$this->_reading[$this->ifdKey($at)] = true;
			[$ifd, $offset] = $this->readIfd($bytes, $offset, 0);
			unset($this->_reading[$this->ifdKey($at)]);
			if ($ifd === null) {
				break;
			}
			$this->captureExternalData($ifd, $bytes, !$this->_isFile && count($this->_ifds) === 1);
			$this->_readIfds[$this->ifdKey($at)] = $ifd;
			$this->_ifds[] = $ifd;
			$pages[spl_object_id($ifd)] = true;
		}
		$this->nameWaiting();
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
		// Taken from the record and not copied out of it: it has a run for every strip.
		$owned = (array) $this->_owned;
		$this->_owned = null;
		$owned[strlen($bytes)] ??= strlen($bytes);
		ksort($owned);
		$found = [];
		$position = 0;
		foreach ($owned as $offset => $end) {
			if ($offset > $position && strspn($bytes, "\0", $position, $offset - $position) < $offset - $position) {
				$found[] = [$position, $offset - $position];
			}
			$position = max($position, $end);
		}
		// The entries the parse did not take, which their directory does not own, and the
		// values they named: a field of a type there is no such thing as, and the first of
		// two fields of one number, which the second replaced, with the value it named --
		// but for what anything the parse took lies in as well.
		if ($this->_dropped !== []) {
			$held = [];
			foreach ($owned as $offset => $end) {
				$held[] = [$offset, $end];
			}
			$held = self::joinRuns($held);
			$runs = [];
			foreach ($this->_dropped as [$offset, $length]) {
				array_push($runs, ...self::outside($offset, $offset + $length, $held));
			}
			$this->_dropped = [];
			foreach ($found as [$offset, $length]) {
				$runs[] = [$offset, $offset + $length];
			}
			$found = [];
			foreach (self::joinRuns($runs) as [$offset, $end]) {
				if (strspn($bytes, "\0", $offset, $end - $offset) < $end - $offset) {
					$found[] = [$offset, $end - $offset];
				}
			}
		}
		return $found;
	}

	/**
	 * Returns the parts of a run that lie outside every owned one.  The owned runs are
	 * searched for the first that reaches past the run's start, and gone through from
	 * there only as far as the run reaches.
	 * @param int $start Where the run begins.
	 * @param int $end Where it ends.
	 * @param array<int, array{0: int, 1: int}> $owned The owned runs, apart and in order,
	 *   each where it begins and ends.
	 * @return array<int, array{0: int, 1: int}> The parts, each where it begins and ends.
	 */
	protected static function outside(int $start, int $end, array $owned): array
	{
		$low = 0;
		$high = count($owned);
		while ($low < $high) {
			$middle = ($low + $high) >> 1;
			if ($owned[$middle][1] <= $start) {
				$low = $middle + 1;
			} else {
				$high = $middle;
			}
		}
		$parts = [];
		for ($i = $low; $i < count($owned) && $owned[$i][0] < $end; $i++) {
			if ($owned[$i][0] > $start) {
				$parts[] = [$start, $owned[$i][0]];
			}
			$start = $owned[$i][1];
		}
		if ($start < $end) {
			$parts[] = [$start, $end];
		}
		return $parts;
	}

	/**
	 * Joins runs that overlap or meet into one.
	 * @param array<int, array{0: int, 1: int}> $runs The runs, each where it begins and ends.
	 * @return array<int, array{0: int, 1: int}> The joined runs, in order.
	 */
	protected static function joinRuns(array $runs): array
	{
		usort($runs, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
		$joined = [];
		foreach ($runs as [$start, $end]) {
			$last = count($joined) - 1;
			if ($last >= 0 && $start <= $joined[$last][1]) {
				$joined[$last][1] = max($joined[$last][1], $end);
			} else {
				$joined[] = [$start, $end];
			}
		}
		return $joined;
	}

	/**
	 * Notes a run of the data that the parse in progress read and did not take: an entry
	 * it passed over, or the value of one.  It is no field's where nothing the parse took
	 * lies in it as well: another field may name the same value, and a directory read out
	 * of another field's value lies in bytes that are that field's.  Nothing is noted
	 * outside a parse that notes what it owns ({@see own()}).
	 * @param int $offset Where the run begins.
	 * @param int $length Its length.
	 */
	protected function drop(int $offset, int $length): void
	{
		if ($this->_owned !== null && $offset >= 0 && $length > 0) {
			$this->_dropped[] = [$offset, $length];
		}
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
	 *
	 * An offset of zero names no directory: read, it was the header taken for one, and
	 * written as a directory the file never had.  A directory read before -- two pages
	 * that name one Exif directory, a SubIFDs field that names one picture many times --
	 * is named by the field in its place among the others ({@see TTIFFTag::getNamedIfds()}):
	 * held where it was first read, written once, there, and given to every field that
	 * names it at its new place, so that nothing is copied for a name, and none is written
	 * naming a place the file no longer has it at.  A field that comes to name no
	 * directory at all -- one past the data, one that could not be read, one past the
	 * depth that is read and read as nothing else -- holds zeros in place of the places
	 * it named, since a fresh layout writes nothing there.  A directory still being read
	 * -- a page a picture under it names -- and one past that depth are named once the
	 * read is done, where they were read ({@see nameWaiting()}).
	 * @param TTIFFTag $tag The field.
	 * @param int $depth The sub-IFD recursion depth of the directory holding it.
	 * @param \Closure $read Reads the directory at an offset: the directory, or null, and
	 *   where its next-IFD pointer leads.
	 * @throws TIOException When the document holds more directories and
	 *   entries than its ceiling and length allow.
	 */
	protected function readSubIfds(TTIFFTag $tag, int $depth, \Closure $read): void
	{
		$id = $tag->getId();
		$every = $id === self::SubIfdsTag;
		if ((!$every && !in_array($id, $this->_subIfdTags, true)) || $depth > static::MaxIfds) {
			return;   // past the depth a maker note's directory is read at: it follows no pointer
		}
		$deep = $depth === static::MaxIfds;
		$offsets = $tag->getIntegers();
		$named = [];
		$linked = [];
		$waiting = [];
		foreach ($every ? $offsets : [$offsets[0] ?? 0] as $subOffset) {
			if ($subOffset === 0) {
				continue;   // no directory
			}
			// Each directory a field points at is a part, whatever it holds: an empty
			// one costs an object and its place in the lists, and an offset that was
			// read before costs a line among the warnings.  Five bytes of file bought
			// either, uncounted.
			$this->countEntries(1);
			$key = $this->ifdKey($subOffset);
			$before = $this->_readIfds[$key] ?? null;
			if ($before instanceof TTIFFIfd) {
				$linked[] = count($named);
				$named[] = $before;
			} elseif ($deep || isset($this->_reading[$key])) {
				// One being read -- a page a picture under it names -- is named once it
				// is, as it is where the loop closes after it; and one past the depth
				// that is read is named where it is read as something else, a page.
				$waiting[] = [count($named), $key];
			} elseif (!$this->claimIfd($subOffset)) {
				// One that could not be read.
				$this->addWarning("tag $id points at the IFD at offset $subOffset, which was already read");
			} else {
				$this->_reading[$key] = true;
				[$child, $next] = $read($subOffset);
				unset($this->_reading[$key]);
				if ($child !== null) {
					$this->_readIfds[$key] = $child;
					if ($next > 0) {
						$this->_readNexts[$key] = $next;
					}
					$named[] = $child;
				}
			}
		}
		$tag->setNamedIfds($named, $linked);
		if ($waiting !== []) {
			$this->_waiting[] = [$tag, $waiting];
		} elseif ($named === [] && array_filter($offsets) !== []) {
			static::zeroPointers($tag);
		}
	}

	/**
	 * Gives the fields that named a directory not read when they were read the directory,
	 * where it has been read since, in the place among the others it had: the order a
	 * field names its directories in is the file's, owned and linked alike, and not the
	 * order they were read in.  Read, a page was named by a picture under it only where
	 * the loop closed after it, and a pointer past the depth that is read was written as
	 * it was read, naming a place the file no longer has it at.  A field left naming none
	 * holds zeros ({@see readSubIfds()}).
	 */
	protected function nameWaiting(): void
	{
		foreach ($this->_waiting as [$tag, $waiting]) {
			$placed = [];
			foreach ($waiting as [$place, $key]) {
				$ifd = $this->_readIfds[$key] ?? null;
				if ($ifd instanceof TTIFFIfd) {
					$placed[] = [$place, $ifd];   // and one past the depth, read as nothing else, names nothing
				}
			}
			[$named, $linked] = static::placeWaiting($tag->getNamedIfds(), $tag->getLinkedPlaces(), $placed);
			$tag->setNamedIfds($named, $linked);
			if ($named === []) {
				static::zeroPointers($tag);
			}
		}
		$this->_waiting = [];
	}

	/**
	 * Puts the directories a field waited for among those it names, in one pass over
	 * the list.  Each was inserted on its own, moving every directory after it and every
	 * place of a linked one: a field of 28,000 offsets that each named the page it was in
	 * took nine seconds to read, where it now takes as long as one that names a picture
	 * read before it.
	 * @param TTIFFIfd[] $named The directories the field names, in the order of its offsets.
	 * @param int[] $linked The places in that list of those another field holds, in order.
	 * @param array<int, array{0: int, 1: TTIFFIfd}> $placed The directories it waited for,
	 *   each with how many of the others come before it, in the order of its offsets.
	 * @return array{0: TTIFFIfd[], 1: int[]} The directories, and the places of the linked
	 *   ones, which those it waited for are, in order.
	 */
	protected static function placeWaiting(array $named, array $linked, array $placed): array
	{
		$linked = array_fill_keys($linked, true);
		$merged = [];
		$places = [];
		$next = 0;
		foreach ([...$placed, [count($named), null]] as [$place, $ifd]) {
			for (; $next < $place; $next++) {
				if (isset($linked[$next])) {
					$places[] = count($merged);
				}
				$merged[] = $named[$next];
			}
			if ($ifd !== null) {
				$places[] = count($merged);
				$merged[] = $ifd;
			}
		}
		return [$merged, $places];
	}

	/**
	 * Writes zeros over the places a pointer field names, in the form it holds them: it
	 * names no directory the document holds, and a fresh layout writes nothing there.
	 * @param TTIFFTag $tag The field.
	 */
	protected static function zeroPointers(TTIFFTag $tag): void
	{
		$values = $tag->getValues();
		$tag->setValues(is_string($values) ? str_repeat("\0", strlen($values)) : array_fill(0, count($values), 0));
	}

	/**
	 * Lists every directory of the document once: those of the chain, each followed by
	 * the directories its fields point at, and theirs.  The walk says which field holds a
	 * directory that several name ({@see TTIFFTag::getNamedIfds()}): the first that comes
	 * to it, which for a document that was read is the field it was read under.  So a
	 * directory whose field has gone is held by the next that names it, and is gone only
	 * when none does; and a page a field of an earlier page names is held there.  One
	 * field may lie in two directories, or in the one it names, and is come to in each: it
	 * holds a directory from the first time, and coming to it again takes nothing from it.
	 * @return TTIFFIfd[] The directories.
	 */
	public function getAllIfds(): array
	{
		$all = [];
		$seen = [];
		$linked = [];
		$holding = [];   // the places of the fields that hold a directory
		$fields = [];
		$pending = [];
		foreach (array_reverse($this->_ifds) as $ifd) {
			$pending[] = [$ifd, null, 0];
		}
		while ($pending !== []) {
			[$ifd, $tag, $place] = array_pop($pending);
			if (isset($seen[spl_object_id($ifd)])) {
				if ($tag !== null && !isset($holding[spl_object_id($tag)][$place])) {
					$linked[spl_object_id($tag)][$place] = $place;
				}
				continue;
			}
			$seen[spl_object_id($ifd)] = true;
			if ($tag !== null) {
				$holding[spl_object_id($tag)][$place] = true;
			}
			$all[] = $ifd;
			$edges = [];
			foreach ($ifd->getTags() as $field) {
				foreach ($field->getNamedIfds() as $at => $child) {
					$edges[] = [$child, $field, $at];
				}
				if ($field->getNamesIfds()) {
					$fields[spl_object_id($field)] = $field;
				}
			}
			array_push($pending, ...array_reverse($edges));
		}
		foreach ($fields as $id => $field) {
			$places = $linked[$id] ?? [];
			sort($places);
			if ($places !== $field->getLinkedPlaces()) {
				$field->setNamedIfds($field->getNamedIfds(), $places);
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
			$placed = $this->pairBlocks($ifd, $offsetsId, $countsId, $len);
			if ($placed === null) {
				continue;
			}
			[$starts, $sizes] = $placed;
			// Each block is a copy of its bytes, claimed and paid for before it is made: one
			// the bytes of another hold too is a copy all the same, and is held and written
			// as one ({@see paidBytes()}).
			$total = array_sum($sizes);
			$this->claimBytes($total);
			$this->_heldBytes += $total;
			$this->assertCounts();
			$blocks = [];
			foreach ($starts as $index => $blockOffset) {
				$size = $sizes[$index];
				$this->own($blockOffset, $size);
				$blocks[] = substr($bytes, $blockOffset, $size);
			}
			$ifd->getTag($offsetsId)->setExternalData($blocks);
		}
		$this->captureTables($ifd, $len, static fn (int $at, int $length): string => substr($bytes, $at, $length), true);
	}

	/**
	 * Captures the tables of the older JPEG a directory names ({@see TableOffsets}), each
	 * as long as its kind of table is.  A field one of whose tables does not lie in the
	 * data is left as it was read, and so is one whose tables would claim more than the
	 * data may give ({@see claimBytes()}), with a warning: what one field holds is not a
	 * reason to refuse the file.  A place named more than once -- one table for every
	 * component is usual -- is measured, read and paid for once, and claimed for each time
	 * it is named, since the write gives each its own.  The claim is counted as the places
	 * are gone through and the field given up the moment it passes what may be claimed, so
	 * no more places are gone through than the data pays for, and nothing is kept for one
	 * but the length of each different place: a field naming one table 600,000 times held
	 * a record for every name before the claim was looked at.
	 * @param TTIFFIfd $ifd The directory.
	 * @param int $length The length of the data.
	 * @param \Closure $read Gives the bytes of a run of the data, or what stands for them:
	 *   the run itself where the data is held, a window over the source where it is not.
	 * @param bool $held Whether the runs are held, and so paid for and owned.
	 */
	protected function captureTables(TTIFFIfd $ifd, int $length, \Closure $read, bool $held): void
	{
		foreach (self::TableOffsets as $id => $least) {
			$tag = $ifd->getTag($id);
			$offsets = $tag?->getIntegers() ?? [];
			if ($offsets === [] || $tag->getExternalData() !== null) {
				continue;
			}
			$room = static::MaxClaimShare * $this->_dataBytes - $this->_claimedBytes;
			$claim = 0;
			$sizes = [];   // the length of the table at each different place
			foreach ($offsets as $at) {
				if (!isset($sizes[$at])) {
					if ($at < 0 || $at + $least > $length) {
						continue 2;
					}
					$size = $least;
					if ($id !== 519) {
						$counts = $read($at, 16);
						$size += array_sum(unpack('C16', is_string($counts) ? $counts : $counts->read()));
					}
					if ($at + $size > $length) {
						continue 2;
					}
					$sizes[$at] = $size;
				}
				$claim += $sizes[$at];   // each is written where it is named
				if ($claim > $room) {
					$this->addWarning("tag $id tables claim more bytes than the data holds");
					continue 2;
				}
			}
			$this->countBlocks(count($offsets), !$held);
			$this->claimBytes($claim);
			$tables = [];
			foreach ($sizes as $at => $size) {
				if ($held) {
					$this->_heldBytes += $size;
					$this->own($at, $size);
				}
				$tables[$at] = $read($at, $size);
			}
			$blocks = [];
			foreach ($offsets as $at) {
				$blocks[] = $tables[$at];
			}
			$tag->setExternalData($blocks);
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
		$key = $this->ifdKey($offset);
		if (isset($this->_readIfds[$key])) {
			return false;
		}
		$this->_readIfds[$key] = true;
		return true;
	}

	/**
	 * Returns the key an IFD offset is recorded under.  An array of integers puts a key in
	 * the slot its low bits name, so offsets the file chose to differ only in their high
	 * bits -- the places of thousands of SubIFDs -- all fell in one slot, and each was
	 * compared with all before it.  An offset of 32 bits is put through four rounds of a
	 * Feistel network keyed by numbers chosen for the process: the file cannot know which
	 * offsets share a slot, and no two offsets share a key, since each round can be undone
	 * whatever its function is.  A multiplier alone left one process in twenty with
	 * offsets of a pattern in a few dozen slots.  A number that is no offset of 32 bits --
	 * one read from a signed field -- is its own key, which no offset's is.
	 * @param int $offset The offset.
	 * @return int The key.
	 */
	protected function ifdKey(int $offset): int
	{
		if ($offset < 0 || $offset > 0xFFFFFFFF) {
			return $offset;
		}
		if (self::$_keyRounds === []) {
			for ($round = 0; $round < 4; $round++) {
				self::$_keyRounds[] = random_int(0, 0xFFFF);
			}
		}
		$left = $offset >> 16;
		$right = $offset & 0xFFFF;
		foreach (self::$_keyRounds as $round) {
			[$left, $right] = [$right, $left ^ ((($right ^ $round) * 0x5BD1E995) >> 13 & 0xFFFF)];
		}
		return ($left << 16) | $right;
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
	 * Counts the strips or tiles of a field against the
	 * {@see TImageFile::getMaxParts() part ceiling}: {@see BlocksPerPart} of them to the
	 * part where they are held, and {@see DeferredBlocksPerPart} where a lazy read leaves
	 * them in the source.  A block has no entry of its own -- a field of a hundred thousand of them is
	 * one entry -- and costs what a record costs all the same: a string or a range for
	 * each in the list the field holds, and a place in every list it is measured and
	 * written through.  Counted as the numbers of its two fields alone, or as nothing
	 * where those were stored as bytes, a file of two bytes a strip ended the process on
	 * a plain read.
	 * @param int $count The blocks the field names.
	 * @param bool $deferred Whether they are left in the source. Default false.
	 * @throws TIOException When the document holds more than its ceiling and length allow.
	 */
	protected function countBlocks(int $count, bool $deferred = false): void
	{
		if ($deferred) {
			$this->_deferredCount += $count;
		} else {
			$this->_blockCount += $count;
		}
		$this->assertCounts();
	}

	/**
	 * Holds the entries, the blocks and the unpacked values together to the
	 * {@see TImageFile::getPartAllowance() part allowance} of what is held: all of the data
	 * for a read of the whole, and for a scan the values it has read, the strips and tiles
	 * it leaves in the source being claimed and not held.  They are counted
	 * as one, since a document may spend its allowance on any of them and the memory is the same.
	 * @throws TIOException When the document holds more than is allowed.
	 */
	private function assertCounts(): void
	{
		$values = intdiv($this->_valueBytes, TImageFile::BudgetBytesPerPart);
		TImageFile::assertPartCount($values);   // no length: see countValues()
		$blocks = intdiv($this->_blockCount, static::BlocksPerPart) + intdiv($this->_deferredCount, static::DeferredBlocksPerPart);
		$parts = $this->_entryCount + $blocks + $values + intdiv($this->_keptRecords, static::KeptRecordsPerPart);
		TImageFile::assertPartCount($parts, $this->paidBytes(), $this->_entryBytes);
	}

	/**
	 * Returns the bytes the parts of the read are paid for beside: those it holds, for a
	 * scan and for a read {@see countWith() counted with} another, and for a read of the
	 * whole the length of the data -- or what it has copied out of the data, where that is
	 * more.  The values and blocks of an ordinary file lie apart, and their copies are no
	 * longer than the data they came from.  Those that name the same bytes are each a copy,
	 * which the {@see claimBytes() claim} lets come to twice the data: held, and each
	 * written out again, pages naming one strip cost twice what the length of the file was
	 * paid for, and a file within every ceiling ran a process allowed 16 MB out of memory.
	 * @return int The bytes.
	 */
	private function paidBytes(): int
	{
		return $this->_countsHeld ? $this->_heldBytes : max($this->_dataBytes, $this->_heldBytes);
	}

	/**
	 * Refuses bytes the document would come to hold that the
	 * {@see TImageFile::getMaxFileSize() file ceiling} has no room for beside what it holds:
	 * values a lazy read left in the source, once they change, and fields given to its
	 * directories ({@see holdValue()}).  Where a directory may have left the document
	 * with its fields counted ({@see settleHeld()}), what is held is counted again before
	 * the bytes are refused.
	 * @param int $bytes The bytes.
	 * @throws TIOException When they are more than may be read whole.
	 */
	public function assertHolds(int $bytes): void
	{
		if ($this->_heldStale && !static::TagClass::fitsReadWhole($this->paidBytes() + $bytes)) {
			$this->recountHeld();
		}
		TImageFile::assertHeldSize($this->paidBytes() + $bytes);
	}

	/**
	 * Counts bytes of a field's value that the document comes to hold or lets go, beside
	 * what the read holds, and refuses those it comes to hold before they are held where
	 * they pass the {@see TImageFile::getMaxFileSize() file ceiling}.  A scrub that cleaned
	 * every page's packet held all of them, and a value left in the source because the
	 * read could not hold it was held anyway; and a value made shorter, or a field
	 * removed, was counted as held for as long as the document lasted.  What the value
	 * held before, kept for a change in progress to put back, is counted as well until
	 * the change is made where it is to be ({@see countsKept()}, {@see holdKept()}).
	 * @param int $bytes The bytes the value comes to hold beyond what was counted of it;
	 *   below zero, those it no longer holds.
	 * @param int $kept The bytes of what it held that are kept. Default none.
	 * @throws TIOException When they are more than may be read whole.
	 */
	public function holdValue(int $bytes, int $kept = 0): void
	{
		if ($bytes + $kept > 0) {
			$this->assertHolds($bytes + $kept);
		}
		$this->addHeld($bytes);
		$this->holdKept($kept);
	}

	/**
	 * Refuses a field the document has no room to hold, before it is given to one of its
	 * directories ({@see exchangeTag()}): a directory that is in several documents is
	 * given the field only where every one of them has room for it.
	 * @param ?TTIFFTag $old The field it replaces, or null.
	 * @param TTIFFTag $tag The field.
	 * @throws TIOException When the document would hold more than may be read
	 *   whole.
	 */
	public function assertExchange(?TTIFFTag $old, TTIFFTag $tag): void
	{
		[, , $bytes, $freed] = $this->planExchange($old, $tag);
		if ($bytes > $freed) {
			$this->assertHolds($bytes - $freed);
		}
	}

	/**
	 * Finds what a field given to one of the document's directories has it hold
	 * ({@see reach()}), and what the field it replaces lets go, which a change in
	 * progress keeps to put back.
	 * @param ?TTIFFTag $old The field it replaces, or null.
	 * @param TTIFFTag $tag The field.
	 * @return array{0: array<int, array{0: TTIFFTag, 1: int}>, 1: TTIFFIfd[], 2: int, 3: int}
	 *   The fields, the directories, the bytes they hold, and the bytes let go.
	 */
	private function planExchange(?TTIFFTag $old, TTIFFTag $tag): array
	{
		$held = $tag->getUsesIn($this) > 0;
		[$uses, $ifds, $bytes] = $this->reach($held ? [] : $tag->getNamedIfds(), $held ? [] : [spl_object_id($tag) => [$tag, 1]]);
		return [$uses, $ifds, $bytes, $old === null || $this->countsKept($old, self::keptOf($old)) > 0 ? 0 : $this->frees($old)];
	}

	/**
	 * Counts a field's value as held by a scanned document: the field is given to one of
	 * its directories, in place of another or of none ({@see TTIFFIfd::setTag()}).  It
	 * comes with the directories it names that the document does not hold, and theirs,
	 * and their fields; the field it replaces is let go.  All of it is refused before
	 * anything changes where it is more than may be read whole.  A field that replaced a
	 * cleaned packet was counted only as far as that packet was, and one that was new to
	 * its directory not at all.  A field that another document holds as well is counted
	 * by both, each counting what it holds: taken by another and let go there, it was
	 * counted by neither while it was still in this one.
	 * @param ?TTIFFTag $old The field it replaces, or null.
	 * @param TTIFFTag $tag The field.
	 * @throws TIOException When the document would hold more than may be read
	 *   whole, before anything changes.
	 */
	public function exchangeTag(?TTIFFTag $old, TTIFFTag $tag): void
	{
		$this->assertExchange($old, $tag);
		// Planned again where the check counted what is held afresh.
		[$uses, $ifds, $bytes] = $this->planExchange($old, $tag);
		if ($old !== null) {
			$this->releaseTag($old);
		}
		if ($tag->getUsesIn($this) > 0) {
			$tag->setUsesIn($this, $tag->getUsesIn($this) + 1);
			return;
		}
		$this->adopt($uses, $ifds, $bytes);
	}

	/**
	 * Refuses the directories a held field comes to name where the document has no room
	 * for them, before the field names them ({@see renameTag()}).
	 * @param TTIFFIfd[] $ifds The directories it is to name.
	 * @throws TIOException When the document would hold more than may be read
	 *   whole.
	 */
	public function assertRename(array $ifds): void
	{
		[, , $bytes] = $this->reach($ifds, []);
		if ($bytes > 0) {
			$this->assertHolds($bytes);
		}
	}

	/**
	 * Counts the directories a held field comes to name, which the document does not
	 * hold, and their fields, before the field names them ({@see TTIFFTag::setNamedIfds()}).
	 * A directory it no longer names may have left the document ({@see settleHeld()}).
	 * @param TTIFFTag $tag The field, which the document holds.
	 * @param TTIFFIfd[] $ifds The directories it is to name.
	 * @throws TIOException When the document would hold more than may be read
	 *   whole, before anything changes.
	 */
	public function renameTag(TTIFFTag $tag, array $ifds): void
	{
		$this->assertRename($ifds);
		[$uses, $adopted, $bytes] = $this->reach($ifds, []);
		$this->adopt($uses, $adopted, $bytes);
		$kept = [];
		foreach ($ifds as $ifd) {
			$kept[spl_object_id($ifd)] = true;
		}
		foreach ($tag->getNamedIfds() as $ifd) {
			if (!isset($kept[spl_object_id($ifd)])) {
				$this->keepState();
				$this->_heldStale = true;
			}
		}
	}

	/**
	 * Lets go of what a field held by a scanned document holds, as it leaves one of its
	 * directories ({@see TTIFFIfd::removeTag()}): where it leaves the last of them.  The
	 * directories it names may have left with it ({@see settleHeld()}).  A change in
	 * progress keeps the field to put back, and what it holds is counted until the change
	 * is made.
	 * @param TTIFFTag $tag The field.
	 */
	public function releaseTag(TTIFFTag $tag): void
	{
		$uses = $tag->getUsesIn($this);
		if ($uses !== 1) {
			// Held in another of its directories, it stays; held in none, there is nothing to let go.
			$tag->setUsesIn($this, $uses - 1);
			return;
		}
		$this->holdValue(-$tag->getHeld(), $this->countsKept($tag, self::keptOf($tag)));
		$this->register('_heldTags', spl_object_id($tag), null);
		$tag->setUsesIn($this, 0);
		if ($tag->getNamedIfds() !== []) {
			$this->_heldStale = true;
		}
	}

	/**
	 * Returns what the document would hold were the given fields to leave it: what it
	 * counts as held, counted again where a directory may have left it, less what each
	 * of them holds that no other of its directories does.
	 * @param TTIFFTag[] $tags The fields.
	 * @return int The bytes.
	 */
	public function getHeldWithout(array $tags): int
	{
		$this->settleHeld();
		$held = $this->paidBytes();
		foreach ($tags as $tag) {
			$held -= $this->frees($tag);
		}
		return $held;
	}

	/**
	 * Returns what the document lets go of where a field leaves the directory it is in:
	 * what it holds, where that is its last place in this document.
	 * @param TTIFFTag $tag The field.
	 * @return int The bytes.
	 */
	private function frees(TTIFFTag $tag): int
	{
		return $tag->getUsesIn($this) === 1 ? $tag->getHeld() : 0;
	}

	/**
	 * Counts again what the fields of the document hold, where a directory may have left
	 * it with its fields still counted: a pointer removed, a page taken out.  Telling
	 * which directories left takes a walk of the document, which is made once for an
	 * operation -- a scrub, a merge -- and not for each field it removes.  Until then what
	 * the document counts is more than it holds, never less.
	 */
	public function settleHeld(): void
	{
		if ($this->_heldStale) {
			$this->recountHeld();
		}
	}

	/**
	 * Makes what the document counts as held what its fields hold: every field of every
	 * directory it reaches, once however many directories hold it, and none of the
	 * fields that are no longer among them.
	 */
	protected function recountHeld(): void
	{
		$tags = [];
		$uses = [];
		$ifds = [];
		foreach ($this->getAllIfds() as $ifd) {
			$ifds[spl_object_id($ifd)] = $ifd;
			foreach ($ifd->getTags() as $tag) {
				$id = spl_object_id($tag);
				$tags[$id] = $tag;
				$uses[$id] = ($uses[$id] ?? 0) + 1;
			}
		}
		$this->keepState();
		// What left is no longer the document's: given back, it is counted again.
		foreach (array_diff_key($this->_heldIfds, $ifds) as $id => $ifd) {
			$ifd->setHeldBy($this, false);
			$this->register('_heldIfds', $id, null);
		}
		foreach ($ifds as $id => $ifd) {
			$ifd->setHeldBy($this, true);   // each a change to none that are held already
			$this->register('_heldIfds', $id, $ifd);
		}
		$gone = 0;
		foreach (array_diff_key($this->_heldTags, $tags) as $id => $tag) {
			$gone += $this->countsKept($tag, self::keptOf($tag));
			$tag->setUsesIn($this, 0);
			$this->register('_heldTags', $id, null);
		}
		$held = 0;
		foreach ($tags as $id => $tag) {
			$tag->setUsesIn($this, $uses[$id]);   // one a directory that left held as well
			$held += $tag->getHeld();
			$this->register('_heldTags', $id, $tag);
		}
		// What left is kept by a change in progress, and counted until it is made.
		$this->addHeld($held - $this->_heldValues);
		$this->holdKept($gone);
		$this->_heldStale = false;
	}

	/**
	 * Puts a field or a directory in the list of those the document holds, or takes it
	 * out, keeping the place as it was for a change in progress to put back
	 * ({@see keepChanges()}): the lists are not kept whole with the rest of the document
	 * ({@see keepState()}), since a copy of each was a list of every field of a file.  A
	 * field or a directory the change made, taken out, is not kept: putting the change
	 * back takes it out anyway, and kept, every field a change made and replaced was held
	 * until the change ended -- a field of 1 MB given to a page 150 times was a fatal
	 * error at 128 MB.  One a change around this one made is kept, and what it holds
	 * counted ({@see countsKept()}).
	 * @param string $list The list: '_heldTags' or '_heldIfds'.
	 * @param int $id The object id.
	 * @param ?object $value The field or directory, or null to take it out.
	 */
	private function register(string $list, int $id, ?object $value): void
	{
		$old = $this->$list[$id] ?? null;
		if ($old === $value) {
			return;
		}
		if (self::$_log !== null && ($value !== null || !($old instanceof TTIFFTag ? $old->getIsNew() : self::isMade($id)))) {
			self::keepChange(self::$_putBack[$list] ??= static function (self $document, int $id, ?object $value) use ($list): void {
				if ($value === null) {
					unset($document->$list[$id]);
				} else {
					$document->$list[$id] = $value;
				}
			}, $this, $id, $old, [$this]);
		}
		if ($value === null) {
			unset($this->$list[$id]);
		} else {
			$this->$list[$id] = $value;
		}
	}

	/**
	 * Finds what giving the document directories would have it hold: each of them it
	 * does not hold, the directories their fields name that it does not hold, and so on,
	 * each once, and the fields of all of them with how many of them hold each.
	 * @param TTIFFIfd[] $ifds The directories.
	 * @param array<int, array{0: TTIFFTag, 1: int}> $uses Fields already come with them, by
	 *   object id: each with how many directories hold it.
	 * @return array{0: array<int, array{0: TTIFFTag, 1: int}>, 1: TTIFFIfd[], 2: int} The
	 *   fields, the directories, and the bytes of the fields the document does not hold.
	 */
	private function reach(array $ifds, array $uses): array
	{
		$adopted = [];
		$pending = $ifds;
		while (($ifd = array_pop($pending)) !== null) {
			if ($ifd->isHeldBy($this) || isset($adopted[spl_object_id($ifd)])) {
				continue;
			}
			$adopted[spl_object_id($ifd)] = $ifd;
			foreach ($ifd->getTags() as $tag) {
				$id = spl_object_id($tag);
				if (!isset($uses[$id]) && $tag->getUsesIn($this) === 0) {
					array_push($pending, ...$tag->getNamedIfds());
				}
				$uses[$id] = [$tag, ($uses[$id][1] ?? 0) + 1];
			}
		}
		$bytes = 0;
		foreach ($uses as [$tag]) {
			$bytes += $tag->getUsesIn($this) > 0 ? 0 : $tag->getHeldBytes();
		}
		return [$uses, $adopted, $bytes];
	}

	/**
	 * Has the document hold directories and fields ({@see reach()}), counting the bytes
	 * the fields hold that it did not.
	 * @param array<int, array{0: TTIFFTag, 1: int}> $uses The fields, with how many of the
	 *   directories hold each.
	 * @param TTIFFIfd[] $ifds The directories.
	 * @param int $bytes The bytes of the fields it does not hold.
	 */
	private function adopt(array $uses, array $ifds, int $bytes): void
	{
		$this->keepState();
		foreach ($ifds as $id => $ifd) {
			$ifd->setHeldBy($this, true);
			$this->register('_heldIfds', $id, $ifd);
		}
		foreach ($uses as $id => [$tag, $count]) {
			$tag->setUsesIn($this, $tag->getUsesIn($this) + $count);
			$this->register('_heldTags', $id, $tag);
		}
		$this->addHeld($bytes);
	}

	/**
	 * Has a directory a scan made hold its fields for the document, whose values the scan
	 * counted as it read them.
	 * @param TTIFFIfd $ifd The directory.
	 */
	protected function holdDirectory(TTIFFIfd $ifd): void
	{
		$ifd->setHeldBy($this, true);
		$this->_heldIfds[spl_object_id($ifd)] = $ifd;
		foreach ($ifd->getTags() as $tag) {
			$tag->setUsesIn($this, 1);
			$this->_heldTags[spl_object_id($tag)] = $tag;
		}
	}

	/**
	 * Adds to the bytes the document holds, and to the part of them its values are.
	 * @param int $bytes The bytes; below zero, those let go.
	 */
	private function addHeld(int $bytes): void
	{
		$this->keepState();
		$this->_heldBytes += $bytes;
		$this->_heldValues += $bytes;
	}

	/**
	 * Counts bytes a change in progress keeps to put back, beside what the document holds,
	 * until the change is made: what a field held before it was given another value or
	 * let go.
	 * @param int $bytes The bytes.
	 */
	private function holdKept(int $bytes): void
	{
		if ($bytes > 0 && self::$_log !== null) {
			$this->keepState();
			$this->_heldBytes += $bytes;
			$id = spl_object_id($this);
			self::$_keepers[$id] = [$this, (self::$_keepers[$id][1] ?? 0) + $bytes];
		}
	}

	/**
	 * Counts a record a change in progress keeps of one of the document's fields or
	 * directories as part of a part, until the change is made, and refuses the record --
	 * and with it the change, which has not been made -- where the document has no room
	 * for another part ({@see TImageFile::getPartAllowance()}).  Uncounted, a scrub that cut
	 * every field of a file of two thousand pages kept a copy of each, and a process
	 * allowed 128 MB ran out of memory.
	 * @throws TIOException When the document would hold more parts than are
	 *   allowed.
	 */
	private function countRecord(): void
	{
		$this->keepState();
		if (++$this->_keptRecords % static::KeptRecordsPerPart === 0) {
			$this->assertCounts();
		}
		$id = spl_object_id($this);
		self::$_keepers[$id] ??= [$this, 0];
	}

	/**
	 * Makes a change that is undone, wholly, where it throws: every part of a field or a
	 * directory it changes, and every document and container that keeps itself
	 * ({@see keeps()}), is put back as it was before the change began, last changed
	 * first, and the exception is thrown on.  A change begun inside another is undone on
	 * its own, and with it where the other is; what a change made it does not keep
	 * ({@see noteMade()}), since putting it back drops it.  A scrub refused part of the way
	 * through left the pages it had come to cleaned and the rest as they were -- written,
	 * a file of three authors out of four -- and one refused for a value it could not hold
	 * had removed the thumbnails first.
	 *
	 * What is kept is held until the change is made.  A field keeps only the parts a
	 * change sets, each as it was; a value a lazy read left in the source is kept as that
	 * place, and one held is kept as it is held: put back, each is where it was.  A value
	 * a document held when the outermost change began is kept once, at the first change
	 * to it, and is not counted again: the document counted it as it was read, and the
	 * file ceiling's ratio pays for a copy of the file held while it is written, so what
	 * is kept of those values never costs more memory than the document held when the
	 * change began.  Kept, a value is shared with the field as it was held, or a list of
	 * numbers is packed ({@see TTIFFTag::keptValue()}): that may be more bytes than the
	 * field's own -- a list of BYTE packed at two bytes a number, a list with a negative
	 * number at eight -- but is less memory than the list it stands for.  Counted twice,
	 * a file of 14 MB whose Photoshop field a scrub rewrote was refused at an unchanged
	 * peak.  Any other value kept is counted beside what the
	 * document holds until the change is made ({@see countsKept()}, {@see holdKept()}):
	 * one the change gave a field and then replaced, and one of a field the document came
	 * to hold during the change.  Each record of a
	 * part kept is counted as part of a part ({@see countRecord()}), and a change with
	 * no room for its records is refused, and put back.  A lazily read document is
	 * refused part of the way through for what it holds, and the values it holds are
	 * counted; a document read whole is not, and its change is kept only inside
	 * another's: a HEIF whose Exif block held a Photoshop field of 15 MB, scrubbed, held
	 * both and ran out of memory.
	 * @param \Closure $change The change.
	 * @param bool $keep Whether to keep what it changes, where no change around it does.
	 *   Default true.
	 * @throws \Throwable What the change throws, once it is undone.
	 * @return mixed What the change returns.
	 */
	public static function keepChanges(\Closure $change, bool $keep = true): mixed
	{
		if (!$keep) {
			return $change();
		}
		$outer = self::$_log === null;
		$mark = $outer ? 0 : count(self::$_log);
		$kept = self::$_kept;
		$keepers = self::$_keepers;
		$outerChange = self::$_change;
		self::$_log ??= [];
		self::$_kept = [];
		self::$_change = ++self::$_changes;
		if ($outer) {
			self::$_first = self::$_change;
		}
		try {
			$result = $change();
			if (!$outer) {
				$kept = self::carryKept($kept, $mark);
			}
			return $result;
		} catch (\Throwable $e) {
			for ($at = count(self::$_log) - 4; $at >= $mark; $at -= 4) {
				(self::$_log[$at])(self::$_log[$at + 1], self::$_log[$at + 2], self::$_log[$at + 3]);
			}
			static::cutLog($mark);
			self::$_keepers = $keepers;   // as the documents that counted them are put back
			throw $e;
		} finally {
			self::$_kept = $kept;
			self::$_change = $outerChange;
			if ($outer) {
				self::$_log = null;
				self::$_made = [];
				self::$_first = 0;
				$counted = self::$_keepers;
				self::$_keepers = [];
				foreach ($counted as [$document, $held]) {
					$document->_heldBytes -= $held;
					$document->_keptRecords = 0;
				}
			}
		}
	}

	/**
	 * Hands the change around one that is made what that one kept whole: an object the
	 * change around had kept already is put back by that change's own record, which is
	 * applied after this one's, so this one's is let go; any other is now kept for the
	 * change around, where its record lies.  Kept for each, an object every change inside
	 * a change keeps was kept once for each of them -- a file scrubbed 7,000 times in one
	 * change kept its document, its Exif block and itself 35,000 times, none of it
	 * counted, and was a fatal error at 128 MB.
	 * @param array<int|string, int|true> $outer What the change around has kept.
	 * @param int $mark Where in the log this change's records begin.
	 * @return array<int|string, int|true> What the change around has kept, with this
	 *   change's objects.
	 */
	private static function carryKept(array $outer, int $mark): array
	{
		$drop = [];
		$carry = [];
		foreach (self::$_kept as $key => $at) {
			if (is_int($at)) {
				if (isset($outer[$key])) {
					$drop[$at] = true;
				} else {
					$carry[$at] = $key;
				}
			}
		}
		$to = $mark;
		for ($at = $mark, $end = count(self::$_log); $at < $end; $at += 4) {
			if (isset($drop[$at])) {
				continue;
			}
			if ($to !== $at) {
				for ($slot = 0; $slot < 4; $slot++) {
					self::$_log[$to + $slot] = self::$_log[$at + $slot];
				}
			}
			if (isset($carry[$at])) {
				$outer[$carry[$at]] = $to;
			}
			$to += 4;
		}
		if ($to !== $end) {
			static::cutLog($to);
		}
		return $outer;
	}

	/**
	 * Takes the records past a length off the end of the log ({@see keepChanges()}), one
	 * at a time, so that what it costs is what it takes off: spliced, the log was made
	 * again whole, the records of every change around this one with it, and held twice
	 * while it was -- 20,000 changes inside one took 2.7 seconds against 0.14, and a
	 * caller's change around scrubs of ten files was a fatal error at 128 MB.
	 * @param int $length The length to leave, at most the log's own.
	 * @return int How many entries were taken off.
	 */
	protected static function cutLog(int $length): int
	{
		$count = count(self::$_log);
		for ($left = $count; $left > $length; $left--) {
			array_pop(self::$_log);
		}
		return $count - $left;
	}

	/**
	 * Indicates whether a change is in progress that keeps what it changes
	 * ({@see keepChanges()}).
	 * @return bool Whether one is.
	 */
	public static function getIsKeeping(): bool
	{
		return self::$_log !== null;
	}

	/**
	 * Returns the number of the innermost change in progress ({@see keepChanges()}), which
	 * no other change has: a part kept once for it is not kept again, its first state
	 * being what it puts back, and a field made since it began is not kept at all.
	 * @return int The number, or none where no change is in progress.
	 */
	public static function getChange(): int
	{
		return self::$_change;
	}

	/**
	 * Notes a document, a block or a directory made while a change is in progress
	 * ({@see keepChanges()}): the change that made it does not keep it whole or in part,
	 * since putting that change back drops it.  A change inside that one keeps it as it
	 * keeps anything else, since the change around it may go on once it is put back.
	 * Kept, a block a scrub read out of a Photoshop field and cleaned was held, with its
	 * 14 MB packet, until the scrub ended.
	 * @param object $object The object.
	 */
	public static function noteMade(object $object): void
	{
		if (self::$_log !== null) {
			self::$_made[spl_object_id($object)] = self::$_change;
		}
	}

	/**
	 * Indicates whether the change in progress made an object ({@see noteMade()}).
	 * @param int $id The object id.
	 * @return bool Whether it did.
	 */
	private static function isMade(int $id): bool
	{
		return (self::$_made[$id] ?? 0) === self::$_change;
	}

	/**
	 * Returns the number of the outermost change in progress ({@see keepChanges()}): what a
	 * field kept for it or a change inside it is known by ({@see TTIFFTag::getIsChanged()}).
	 * @return int The number, or none where no change is in progress.
	 */
	public static function getFirstChange(): int
	{
		return self::$_first;
	}

	/**
	 * Returns the bytes of a field's value that a change in progress keeps which the
	 * document counts beside what it holds ({@see holdKept()}): none of a value the
	 * document held when the outermost change began, which it counted as it read it, and
	 * which is kept once ({@see keepChanges()}); all of any other: of a field whose value
	 * or whose documents the change has changed already -- a value it gave the field and
	 * then replaced, a field a document came to hold during it, and so every field of a
	 * document the change made -- and of a field the change made.  A field whose
	 * documents changed is counted by each that holds it, which is more than it keeps
	 * where it was the document's from the start.
	 * @param TTIFFTag $tag The field, as it is before the change to it.
	 * @param int $kept The bytes of its value that are kept.
	 * @return int The bytes counted.
	 */
	public function countsKept(TTIFFTag $tag, int $kept): int
	{
		return $kept > 0 && $tag->getIsChanged() ? $kept : 0;
	}

	/**
	 * Returns the bytes of what a field holds that a change in progress keeps to put
	 * back, where the field is let go or given another value: none where no change is in
	 * progress or the field was made since it began.
	 * @param TTIFFTag $tag The field.
	 * @return int The bytes.
	 */
	private static function keptOf(TTIFFTag $tag): int
	{
		return self::$_log === null || $tag->getIsNew() ? 0 : $tag->getHeld();
	}

	/**
	 * Keeps a part of a field or a directory as it is, for the change in progress to put
	 * back ({@see keepChanges()}), and counts the record as part of a part by each
	 * document whose it is ({@see countRecord()}), which may refuse it before the part
	 * changes.
	 * @param \Closure $putBack What puts the part back, given the object, the part and
	 *   what it was.
	 * @param object $object The field or directory.
	 * @param int|string $part The part.
	 * @param mixed $value What it is.
	 * @param TTIFFDocument[] $holders The documents whose it is.
	 * @throws TIOException When one of them would hold more parts than are
	 *   allowed.
	 */
	public static function keepChange(\Closure $putBack, object $object, int|string $part, mixed $value, array $holders): void
	{
		if (self::$_log !== null) {
			foreach ($holders as $holder) {
				$holder->countRecord();
			}
			array_push(self::$_log, $putBack, $object, $part, $value);
		}
	}

	/**
	 * Tells an object about to change whether a change in progress ({@see keepChanges()})
	 * has yet to keep it whole, and counts it kept: it then hands {@see kept()} what puts
	 * it back.  Each object is kept once, as it was when the change came to it first.  A
	 * document and a container keep themselves this way, each once for a change; their
	 * directories and fields keep only the parts that change ({@see keepChange()}).  An
	 * object told to keep itself does so next, so that its record is the next in the
	 * log: once the change is made, what the change around it has kept already is let go
	 * by where it lies ({@see carryKept()}).
	 * @param object $object The object.
	 * @return bool Whether it is to keep itself.
	 */
	public static function keeps(object $object): bool
	{
		$id = spl_object_id($object);
		if (self::$_log === null || isset(self::$_kept[$id]) || self::isMade($id)) {
			return false;
		}
		self::$_kept[$id] = count(self::$_log);
		return true;
	}

	/**
	 * Tells a directory about to change a part whether the change in progress
	 * ({@see keepChanges()}) has yet to keep that part, and counts it kept, as
	 * {@see keeps()} does for a whole object: once for a change, as it was when the change
	 * came to it first.  Held here, for the change alone, and not by each directory, which
	 * was a list for each of them as long as the file had pages.
	 * @param object $object The directory.
	 * @param int|string $part The part.
	 * @return bool Whether it is to keep the part.
	 */
	public static function keepsPart(object $object, int|string $part): bool
	{
		$key = spl_object_id($object) . ' ' . $part;
		if (self::$_log === null || isset(self::$_kept[$key]) || self::isMade(spl_object_id($object))) {
			return false;
		}
		self::$_kept[$key] = true;
		return true;
	}

	/**
	 * Keeps what puts an object back as it was, for a change in progress to undo
	 * ({@see keepChanges()}): only once {@see keeps()} has said to, since with no change
	 * in progress it would begin a list that nothing ends.
	 * @param \Closure $restore What puts it back.
	 */
	public static function kept(\Closure $restore): void
	{
		array_push(self::$_log, $restore, null, null, null);
	}

	/**
	 * Keeps the document as it is for the change in progress to put back
	 * ({@see keepChanges()}): its pages, its counts, what it has dropped.  Its
	 * directories and fields keep themselves.
	 */
	public function keepState(): void
	{
		if (static::keeps($this)) {
			$state = get_object_vars($this);
			unset($state['_heldTags'], $state['_heldIfds']);   // kept a place at a time ({@see register()})
			static::kept(function () use ($state): void {
				foreach ($state as $name => $value) {
					$this->$name = $value;
				}
			});
		}
	}

	/**
	 * Starts the counts of a read: the entries, the blocks, the bytes claimed and the
	 * memory of the unpacked values.  A document that is {@see countWith() counted with}
	 * another keeps what it has of that one's, and starts only the bytes this read may
	 * claim of the data it is given.
	 * @param int $entryBytes The length that adds to the part ceiling: that of the data, or
	 *   for a scan of a longer file the longest a file read whole may be.
	 * @param int $dataBytes The length of the data being read.
	 * @param bool $held Whether the parts are paid for beside the bytes the read holds, as
	 *   those of a scan are, and not beside the length of the data. Default false.
	 */
	protected function startCounts(int $entryBytes, int $dataBytes, bool $held = false): void
	{
		$this->_dataBytes = $dataBytes;
		$this->_claimedBytes = 0;
		if ($this->_countsOn) {
			return;
		}
		$this->_entryCount = 0;
		$this->_blockCount = 0;
		$this->_deferredCount = 0;
		$this->_entryBytes = $entryBytes;
		$this->_heldBytes = 0;
		$this->_heldValues = 0;
		$this->_heldTags = [];
		$this->_heldIfds = [];
		$this->_valueBytes = 0;
		$this->_countsHeld = $held;
	}

	/**
	 * Has every read this document makes counted with what another has read, the two
	 * being of one file: a maker note's directories with the block they lie in.  Its
	 * entries, blocks and unpacked values are added to that one's and held to the one
	 * {@see TImageFile::getPartAllowance() allowance}, and the values it copies out of the
	 * data are paid for beside the bytes that one was paid for by, as the values a scan
	 * holds are.  A read of its own would begin another allowance as though nothing had
	 * been read before it -- and a note of several directories, each read by a document
	 * of its own, held the allowance several times over.
	 *
	 * The counts are taken as they stand and nothing is given back: what this document
	 * goes on to read is not counted against the other.  What a read may
	 * {@see claimBytes() claim} of its data is still its own.
	 * @param self $document The document read before this one, from the same file.
	 */
	public function countWith(self $document): void
	{
		$this->_entryCount = $document->_entryCount;
		$this->_blockCount = $document->_blockCount;
		$this->_deferredCount = $document->_deferredCount;
		$this->_entryBytes = $document->_entryBytes;
		$this->_heldBytes = $document->paidBytes();
		$this->_valueBytes = $document->_valueBytes;
		$this->_countsHeld = true;
		$this->_countsOn = true;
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
		$ifd = new (static::IfdClass)();
		$taken = [];
		$skipped = [];
		for ($i = 0; $i < $count; $i++) {
			$entry = $offset + 2 + $i * 12;
			$tagId = $this->readUShort($bytes, $entry);
			$type = $this->readUShort($bytes, $entry + 2);
			$valueCount = $this->readULong($bytes, $entry + 4);
			if (!TTIFFDataType::isValid($type)) {
				$this->addWarning("tag $tagId has unknown data type $type");
				$skipped[] = $entry;
				continue;
			}
			$byteSize = TTIFFDataType::getSize($type) * $valueCount;
			if ($byteSize <= 4) {
				$data = substr($bytes, $entry + 8, max(0, $byteSize));
				$valueOffset = null;
			} else {
				$valueOffset = $valueBase + $this->readULong($bytes, $entry + 8);
				if ($valueOffset < 0 || $valueOffset + $byteSize > $len) {   // before the bytes: a note's value outside the note
					$this->addWarning("tag $tagId value at $valueOffset runs past the data");
					$skipped[] = $entry;
					continue;
				}
				$this->claimBytes($byteSize);
				$this->_heldBytes += $byteSize;   // a copy, which a read counted with another is paid for beside
				$this->countValues($type, $valueCount);
				$data = substr($bytes, $valueOffset, $byteSize);
			}
			$tag = new (static::TagClass)($tagId, $type, TTIFFDataType::unpack($type, $data, $this->_bigEndian));
			$tag->setOffset($valueOffset);
			$this->readSubIfds($tag, $depth, function (int $subOffset) use ($bytes, $depth): array {
				$read = $this->readIfd($bytes, $subOffset, $depth + 1);
				if ($read[0] !== null) {
					$this->captureExternalData($read[0], $bytes);   // a picture under this one has strips of its own
				}
				return $read;
			});
			if (isset($taken[$tagId])) {
				// The field replaces the one before it of its number: that one is no field's.
				[$before, $at, $size] = $taken[$tagId];
				$skipped[] = $before;
				if ($at !== null) {
					$this->drop($at, $size);
				}
			}
			$taken[$tagId] = [$entry, $valueOffset, $byteSize];
			$ifd->setTag($tag);
		}
		// The directory owns its count, its pointer to the next and the entries it took,
		// and the values of the fields it holds: those of the fields that were replaced not.
		sort($skipped);
		$start = $offset;
		foreach ($skipped as $entry) {
			$this->own($start, $entry - $start);
			$this->drop($entry, 12);
			$start = $entry + 12;
		}
		$this->own($start, $offset + min(2 + $count * 12 + ($readNext ? 4 : 0), $len - $offset) - $start);
		foreach ($taken as [, $at, $size]) {
			if ($at !== null) {
				$this->own($at, $size);
			}
		}
		$next = $readNext && $offset + 2 + $count * 12 + 4 <= $len ? $this->readULong($bytes, $offset + 2 + $count * 12) : 0;
		return [$ifd, $next];
	}

	/**
	 * Reads one IFD table anywhere in a byte block, without following sub-IFD pointers —
	 * the building block for the non-standard IFDs makernotes carry.  What it reads is
	 * metadata inside metadata, so a directory over a ceiling is not a file to refuse: it
	 * reads as absent, with a warning that says which ceiling.
	 *
	 * The read is one of its own, over bytes of its own, unless the document was told
	 * what was read before it ({@see countWith()}): then its entries and values go on
	 * from those, as the directories of one maker note do.
	 * @param string $bytes The bytes containing the IFD.
	 * @param int $offset The IFD table offset.
	 * @param int $valueBase The base added to out-of-line value offsets. Default 0.
	 * @param bool $readNext Whether a next-IFD pointer follows the entries. Default true.
	 * @return array The [?TTIFFIfd, int nextOffset] pair: no directory where the bytes
	 *   hold none, or one with more entries, values or bytes claimed than may be held.
	 */
	public function readIfdAt(string $bytes, int $offset, int $valueBase = 0, bool $readNext = true): array
	{
		$this->startCounts(strlen($bytes), strlen($bytes));
		try {
			return $this->readIfd($bytes, $offset, static::MaxIfds + 1, $valueBase, $readNext);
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
		$parts = [];
		$position = 0;
		foreach ($this->orderWrites(...$this->layoutWrites()) as $offset => $block) {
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
	 * them zero-filled, so no whole-file buffer is built.  The target is not the source the
	 * blocks are copied from ({@see \Prado\IO\Image\TStreamIOTrait::assertNotSource()}).
	 * @param mixed $target A writable {@see StreamInterface} or PHP stream resource.
	 * @throws TInvalidDataTypeException When the target is neither.
	 * @throws \Prado\Exceptions\TInvalidDataValueException When the target is the source of a scan.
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
		static::assertNotSource($target, $this->_source);
		$writes = $this->orderWrites(...$this->layoutWrites());
		return static::guardStream(static function () use ($writes, $target): int {
			$written = 0;
			$position = 0;
			foreach ($writes as $offset => $block) {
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
		$position = 0;
		foreach ($this->orderWrites(...$this->layoutWrites()) as $offset => $block) {
			$position = max($position, $offset) + $this->blockLength($block);
		}
		return $position;
	}

	/**
	 * Gives the writes of a layout in the order of their offsets: the tables and values
	 * sorted, and the strips and tiles, which were placed in that order, taken from the
	 * lists their fields hold as each one's turn comes.  A record made for every block to
	 * sort it among the rest was several hundred bytes a block, held while the file was
	 * written.
	 * @param array<int, array{0: int, 1: string}> $writes The tables, the values and the
	 *   runs of a {@see layoutWrites() layout}, in any order.
	 * @param array<int, array{0: int[], 1: array<int, string|TSourceRange>}> $blocks For
	 *   each offsets field, where each of its blocks was placed and the blocks, each in
	 *   ascending order and after the field before.
	 * @return \Generator<int, string|TSourceRange> What is written, by its offset: one
	 *   offset may be given twice, where a write is of no bytes.
	 */
	protected function orderWrites(array $writes, array $blocks): \Generator
	{
		usort($writes, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
		$next = 0;
		$count = count($writes);
		foreach ($blocks as [$offsets, $held]) {
			foreach ($offsets as $index => $offset) {
				for (; $next < $count && $writes[$next][0] <= $offset; $next++) {
					yield $writes[$next][0] => $writes[$next][1];
				}
				yield $offset => $held[$index];
			}
		}
		for (; $next < $count; $next++) {
			yield $writes[$next][0] => $writes[$next][1];
		}
	}

	/**
	 * Returns how many bytes of the document a lazy read left in its source: the strips,
	 * tiles and tables held as {@see TSourceRange} windows, and the values too long to hold
	 * beside the rest ({@see TTIFFTag::getDeferredValue()}), which {@see toBinary()} reads
	 * whole and {@see streamTo()} copies through.
	 * @return int The bytes left in the source: none for a document read whole or built.
	 */
	public function getDeferredLength(): int
	{
		$length = 0;
		foreach ($this->getAllIfds() as $ifd) {
			foreach ($ifd->getTags() as $id => $tag) {
				$length += $tag->getDeferredValue()?->getLength() ?? 0;
				foreach (isset(self::OffsetPairs[$id]) || isset(self::TableOffsets[$id]) ? $tag->getExternalData() ?? [] : [] as $block) {
					$length += is_string($block) ? 0 : $block->getLength();
				}
			}
		}
		return $length;
	}

	/**
	 * Lays the document out and returns what is to be written: the `[offset, bytes]`
	 * writes of its tables, values and runs, and for each offsets field the places of its
	 * strips or tiles beside the list of them, each block a byte string or a deferred
	 * {@see TSourceRange}.  {@see toBinary()} and {@see streamTo()} both render from this,
	 * through {@see orderWrites()}, so their bytes match.
	 * @throws TIOException When a field names blocks the read could not tell
	 *   apart, before anything of the document is changed.  A directory never holds more
	 *   fields than its count can state: {@see TTIFFIfd::setTag()} refuses the one past them.
	 * @return array{0: array<int, array{0: int, 1: string}>, 1: array<int, array{0: int[], 1: array<int, string|TSourceRange>}>}
	 */
	protected function layoutWrites(): array
	{
		// Every field moves in a fresh layout.  One whose blocks are not held would be
		// left naming the place they were, in a file that no longer has them there.
		foreach ($this->getUnplacedBlocks() as [, , $why]) {
			throw new TIOException('tiff_invalid', "$why, so the blocks it names cannot be told apart and a write would lose them");
		}

		// Every directory once, each held by the first field that comes to it.
		$all = $this->getAllIfds();

		// Normalize the offset-pair tags: byte counts from the captured blocks, and
		// ULong placeholder offsets (patched after allocation).
		foreach ($all as $ifd) {
			$this->normalizeExternalData($ifd);
		}

		// Pin pass: reserve the value areas that must stay at their original offsets.
		$pins = [];
		foreach ($all as $ifd) {
			$this->collectPins($ifd, $pins);
		}
		usort($pins, fn ($a, $b) => $a[0] <=> $b[0]);

		// Layout pass: place IFD tables and out-of-line values around the pins.
		[$this->_shared, $this->_runs] = $this->findSharedValues($all);
		$this->_claims = 0;
		$cursor = 8;
		$plan = [];
		foreach ($this->_ifds as $ifd) {
			// A page a field of an earlier page holds is laid out there.
			if (!isset($this->_tables[spl_object_id($ifd)])) {
				$plan[] = $this->layoutIfd($ifd, $cursor, $pins);
			}
		}
		foreach ($this->_ifds as $index => $ifd) {
			if (isset($this->_ifds[$index + 1])) {
				$this->_nexts[spl_object_id($ifd)] = $this->_tables[spl_object_id($this->_ifds[$index + 1])];
			}
		}

		// Block pass: place the external data blocks and patch the offsets tags.
		$blockWrites = [];
		foreach ($all as $ifd) {
			foreach ([...array_keys(self::OffsetPairs), ...array_keys(self::TableOffsets)] as $offsetsId) {
				$tag = $ifd->getTag($offsetsId);
				$blocks = $tag?->getExternalData();
				if ($blocks === null) {
					continue;
				}
				$offsets = [];
				foreach ($blocks as $block) {
					$offsets[] = $this->allocate($cursor, $this->blockLength($block), $pins);
					$this->_claims += $this->blockLength($block);
				}
				$this->assertAddressable($cursor);
				$tag->setValues($offsets);
				$blockWrites[] = [$offsets, array_values($blocks)];   // the lists themselves: nothing is made for a block
			}
		}

		$total = $cursor;
		foreach ($pins as [$start, $size]) {
			$total = max($total, $start + $size);
		}
		$this->assertAddressable($total);

		$writes = [[0, $this->getByteOrder() . $this->packUShort(self::Magic) . $this->packULong($this->_ifds !== [] ? $plan[0]['table'] : 0)]];
		foreach ($plan as $layout) {
			$this->collectIfdWrites($writes, $layout);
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
		}
		$this->_shared = [];
		$this->_runs = [];
		$this->_tables = [];
		$this->_nexts = [];
		return [$writes, $blockWrites];
	}

	/**
	 * Refuses a layout that reaches past what the four bytes of an offset address: a
	 * document longer than 4 GiB has fields that would name places past it, and packed
	 * they were those places less 4 GiB -- the strip of a second page written past the
	 * end of the first was named as lying near the start of the file.
	 * @param int $length How far the layout reaches so far.
	 * @throws TIOException When that is past the 4 GiB a classic TIFF addresses, before
	 *   anything is written.
	 */
	protected function assertAddressable(int $length): void
	{
		if ($length > static::MaxAddressable) {
			throw new TIOException('tiff_too_long', static::MaxAddressable, $length);
		}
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
	 *
	 * Values a lazy read left in the source ({@see TTIFFTag::getDeferredValue()}) that were
	 * read from the same place, at the same length, are written once as well, from the
	 * source: each a copy, pages that name one long value wrote it once for each.  Where
	 * one read from that place was held, and still holds those bytes, they are written
	 * with it.
	 * @param TTIFFIfd[] $all Every directory of the document.
	 * @return array{0: array<int, array{0: int, 1: int}>, 1: array<int, array{0: string|TSourceRange, 1: ?int}>}
	 *   The fields that share, by object id, each with its run and its place in it; and the
	 *   bytes of each run, with no place yet.
	 */
	protected function findSharedValues(array $all): array
	{
		$values = [];
		$deferred = [];
		foreach ($all as $ifd) {
			foreach ($ifd->getTags() as $tag) {
				$size = TTIFFDataType::getSize($tag->getType()) * $tag->getCount();
				if ($size > 4 && $tag->getOffset() !== null && !$tag->getNamesIfds() && $tag->getExternalData() === null && !$this->isPinned($tag)) {
					if ($tag->getDeferredValue() === null) {
						$values[] = [$tag->getOffset(), $size, $tag];
					} else {
						$deferred[$tag->getOffset() . ':' . $size][] = $tag;
					}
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
		$held = [];
		foreach ($values as [$offset, $size, $tag]) {
			$held[$offset . ':' . $size] ??= $tag;
		}
		foreach ($deferred as $key => $tags) {
			$range = $tags[0]->getDeferredValue();
			$first = $held[$key] ?? null;
			if ($first !== null && $tags[0]->canBeRead()) {
				// The bytes are read to be compared, and let go.
				$bytes = TTIFFDataType::pack($first->getType(), $first->getValues(), $this->_bigEndian);
				if ($bytes === $range->read()) {
					if (!isset($shared[spl_object_id($first)])) {
						$shared[spl_object_id($first)] = [count($runs), 0];
						$runs[] = [$bytes, null];
					}
					foreach ($tags as $tag) {
						$shared[spl_object_id($tag)] = $shared[spl_object_id($first)];
					}
					continue;
				}
			}
			if (count($tags) > 1) {
				foreach ($tags as $tag) {
					$shared[spl_object_id($tag)] = [count($runs), 0];
				}
				$runs[] = [$range, null];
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
			$wide = $countsTag->getType() !== TTIFFDataType::UShort || ($lengths !== [] && max($lengths) > 0xFFFF);
			// Emptied before it is retyped: what it held as read -- a byte count below zero,
			// text -- is no value of the type it is given, and is replaced all the same.
			$countsTag->setValues([]);
			$countsTag->setType($wide ? TTIFFDataType::ULong : TTIFFDataType::UShort);
			$countsTag->setValues($lengths);
			$tag->setValues([]);
			$tag->setType(TTIFFDataType::ULong);
			$tag->setValues(array_fill(0, count($blocks), 0));
		}
		foreach (array_keys(self::TableOffsets) as $id) {
			$tag = $ifd->getTag($id);
			$tables = $tag?->getExternalData();
			if ($tables !== null) {
				$tag->setValues([]);
				$tag->setType(TTIFFDataType::ULong);
				$tag->setValues(array_fill(0, count($tables), 0));
			}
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
		foreach ($this->getAllIfds() as $ifd) {
			$this->collectPins($ifd, $pins);
		}
		$spaces = array_map(static fn (array $pin): array => [$pin[0], $pin[1]], $pins);
		usort($spaces, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
		return $spaces;
	}

	/**
	 * Collects the pinned value areas of a directory: each directory of the document is
	 * gone through once ({@see getAllIfds()}), however many fields name it.
	 * @param TTIFFIfd $ifd The directory.
	 * @param array &$pins The [offset, size, TTIFFTag] pin list being built.
	 */
	protected function collectPins(TTIFFIfd $ifd, array &$pins): void
	{
		foreach ($ifd->getTags() as $tag) {
			if ($this->isPinned($tag)) {
				$pins[] = [$tag->getOffset(), TTIFFDataType::getSize($tag->getType()) * $tag->getCount(), $tag];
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
		$this->_tables[spl_object_id($ifd)] = $layout['table'];
		foreach ($ifd->getTags() as $id => $tag) {
			$size = TTIFFDataType::getSize($tag->getType()) * $tag->getCount();
			$children = count($tag->getNamedIfds());
			if ($children > 0) {
				$size = 4 * $children;   // an offset for each directory the field points at
			} elseif ($this->isPinned($tag)) {
				$layout['values'][$id] = $tag->getOffset();
				continue;
			}
			$share = $this->_shared[spl_object_id($tag)] ?? null;
			if ($share !== null) {
				// One of several fields over one run of bytes: placed with the first of them.
				$this->_runs[$share[0]][1] ??= $this->allocate($cursor, $this->blockLength($this->_runs[$share[0]][0]), $pins);
				$layout['values'][$id] = $this->_runs[$share[0]][1] + $share[1];
				$layout['shared'][$id] = true;
			} elseif ($size > 4) {
				$layout['values'][$id] = $this->allocate($cursor, $size, $pins);
			}
		}
		foreach ($ifd->getTags() as $id => $tag) {
			if ($tag->getNamesIfds()) {
				$layout['subs'][$id] = [];
			}
			foreach ($tag->getSubIfds() as $child) {
				// A field that lies in two directories holds what it names in the first.
				if (!isset($this->_tables[spl_object_id($child)])) {
					$layout['subs'][$id][] = $this->layoutIfd($child, $cursor, $pins);
				}
			}
		}
		return $layout;
	}

	/**
	 * Appends an IFD's table and out-of-line value writes (and those of the directories
	 * its fields hold) to the write list as `[offset, bytes]` pairs.  A page of the chain
	 * points at the next wherever it is laid out, under a field of an earlier page too.
	 * @param array<int, array{0: int, 1: string|TSourceRange}> &$writes The write list being built.
	 * @param array $layout The {@see layoutIfd()} plan.
	 */
	protected function collectIfdWrites(array &$writes, array $layout): void
	{
		$ifd = $layout['ifd'];
		$table = $this->packUShort(count($ifd->getTags()));
		foreach ($ifd->getTags() as $id => $tag) {
			if (isset($layout['subs'][$id])) {
				$type = $tag->getType() === TTIFFDataType::Ifd ? TTIFFDataType::Ifd : TTIFFDataType::ULong;
				// Every directory it names, held by it or by another, in the order it names
				// them, each at the place the layout gave it.
				$data = '';
				foreach ($tag->getNamedIfds() as $named) {
					$data .= $this->packULong($this->_tables[spl_object_id($named)]);
				}
				$count = intdiv(strlen($data), 4);
			} else {
				$type = $tag->getType();
				// A value a lazy read left in the source is copied from there.
				$deferred = $tag->getDeferredValue();
				$data = $deferred instanceof TSourceRange ? $deferred : TTIFFDataType::pack($type, $tag->getValues(), $this->_bigEndian);
				$count = $tag->getCount();
			}
			$table .= $this->packUShort($id) . $this->packUShort($type) . $this->packULong($count);
			if (isset($layout['values'][$id])) {
				$table .= $this->packULong($layout['values'][$id]);
				$this->_claims += $this->blockLength($data);
				if (!isset($layout['shared'][$id])) {
					$writes[] = [(int) $layout['values'][$id], $data];   // a shared value is written with its run
				}
			} else {
				$table .= str_pad(substr($data, 0, 4), 4, "\0");
			}
		}
		$table .= $this->packULong($this->_nexts[spl_object_id($ifd)] ?? 0);
		$writes[] = [(int) $layout['table'], $table];
		foreach ($layout['subs'] as $subs) {
			foreach ($subs as $sub) {
				$this->collectIfdWrites($writes, $sub);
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
