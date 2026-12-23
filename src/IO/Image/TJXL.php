<?php

/**
 * TJXL class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/pradosoft/prado
 * @license https://github.com/pradosoft/prado/blob/master/LICENSE
 */

namespace Prado\IO\Image;

use Prado\Exceptions\TInvalidDataTypeException;
use Prado\Exceptions\TInvalidDataValueException;
use Prado\Exceptions\TIOException;
use Prado\IO\Image\BMFF\TBMFFBox;
use Prado\IO\Image\Meta\TEXIF;
use Prado\IO\Image\Meta\TIPTC;
use Prado\IO\Image\Meta\JUMBF\TJUMBFBox;
use Prado\IO\Image\Meta\TXMP;
use Prado\IO\TStream;
use Prado\Prado;
use Psr\Http\Message\StreamInterface;

/**
 * TJXL class.
 *
 * Reads and writes the metadata of a JPEG XL image (ISO/IEC 18181-2), which comes in two
 * shapes: a **bare codestream** beginning `FF 0A`, which has no box structure and so no
 * metadata at all, and a **container**, a flat sequence of ISO base media boxes beginning
 * with the 12-byte `JXL ` signature box.  The boxes are read through {@see TBMFFBox}; JXL
 * declares no container boxes, so the base grammar is exactly right and the pixels are
 * never decoded.
 *
 * The carriers are:
 * - **`Exif`** — a four-byte big-endian offset to the TIFF header, then the TIFF block.
 *   The offset is almost always zero; it is honoured on read and written as zero.
 * - **`xml `** — the XMP packet.
 * - **`jumb`** — JUMBF boxes, the same {@see TJUMBFBox} a JPEG carries in APP11.
 *
 * A JXL ICC profile lives **inside the codestream**, not in a box, and JXL defines no IPTC
 * carrier, so {@see setICCProfile()} and {@see setIPTC()} throw rather than accept data
 * they would drop.
 *
 * **Setting metadata on a bare codestream promotes it to a container** rather than failing:
 * the codestream is carried verbatim into a `jxlc` box behind a signature and `ftyp`, which
 * loses nothing.  New boxes are placed before the codestream, where a decoder meets them
 * first.
 *
 * A **`brob`** box is a Brotli-compressed box whose first four bytes name the type it
 * stands for.  It is opened where the `brotli` extension is loaded, and is then the box it
 * stands for: an `Exif`, `xml ` or `jumb` box in that form is read like one that is not
 * compressed.  PHP bundles no Brotli, so without the extension such a carrier reads as
 * absent, and {@see getHasBrotliCarrier()} says when that is the case, rather than leaving
 * a caller to assume the file is empty.  Nothing is ever written compressed: writing a
 * carrier **replaces** the `brob` that stood for it with the plain box, so a file never
 * ends up holding two copies that disagree.
 *
 * A compressed box is opened within the {@see TPNG::getMaxInflatedSize() inflation
 * ceiling}, the one number for whatever a file has compressed, and one that would open to
 * more reads as absent.  The extension has no way to be told a ceiling, so the stream is
 * first measured a byte at a time ({@see inflateBrotli()}), which is slow (about four
 * megabytes of compressed data a second) and safe: one byte releases at most one
 * meta-block, {@see BrotliBurst} bytes, and a stream is not opened at all where the
 * {@see TImageFile::getMemoryBudget() memory budget} could not hold that.
 * The ceiling is one for the file and not one for each box: what a box was measured to
 * is taken from what the boxes after it may be, whether it opened or not, and no more
 * than {@see MaxOpenedBoxes} of them are measured, so that the time a file takes is
 * bounded by its length and not by what its boxes claim to hold.  A box past either is
 * not opened ({@see BrotliOverBudget}).  A scrub writes a box it has cleaned as the plain
 * box, and one there is no room to write so is left as it was ({@see BrotliNoRoom}).
 * {@see getCanOpenBrotli()} tells whether compressed boxes are opened here, and
 * {@see getUnreadData()} says of each one that was not why it was not.
 *
 * A compressed box is the box it stands for and nothing more: what it holds after the
 * end of its stream is no part of that box, is reported as of unknown purpose, and is
 * cut off when that is asked, the stream staying as it is.
 *
 * A file longer than the {@see TImageFile::getMaxFileSize() file ceiling} is opened with
 * {@see fromStreamLazy()}, which leaves the codestream in its source -- the `jxlc` box,
 * every `jxlp` part, a bare codestream whole -- and holds every other box; it reads as a
 * file read whole does, and {@see streamTo()} and {@see save()} write it without holding it.
 *
 * The pixel dimensions come from the codestream's bit-packed `SizeHeader`, read by
 * {@see TJXLSizeHeader}; {@see getCodestream()} assembles it from `jxlc`, or from the `jxlp`
 * parts in index order, or from the bare file itself.  A codestream box that states more
 * than the file holds -- a download that was cut off -- is read as the box it is, with
 * what there is of it, and stays the last box of the file.
 *
 * To a scrub a box is held to the form the format gives it ({@see classifyUnreadBoxes()}):
 * a box the file has once and that is found again, a level that is not its one byte, a
 * codestream box the picture is not read from, an index of frames, a compressed box that
 * stands for one the format never compresses, a first `Exif` box that does not read, what
 * an `Exif` box holds ahead of its block, and bytes after the last box
 * ({@see getTrailingLength()}) are each reported and removed when that is asked.  Which
 * compressed boxes open is found once for all of them ({@see judgeBoxes()}), and once for
 * a whole scrub, and no more second copies of a carrier are read than a scrub cleans.
 *
 * What a scrub does not reach is inside the codestream: a codestream is coded data that
 * says nowhere how long it is, and where it ends is found only by decoding it, so bytes
 * after its end -- in its box, in its last part, or appended to a bare codestream, which
 * has no box to end it -- are neither found nor removed.  A box of a gain map
 * ({@see GainMapBox}) is kept with the picture and is named by {@see getUnreadData()} for
 * as long as it is there, since nothing here reads what it holds
 * ({@see setRemoveGainMap()}).
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @see https://www.iso.org/standard/85253.html ISO/IEC 18181-2 (JPEG XL file format)
 */
class TJXL extends TImageFile
{
	/**
	 * @var class-string<TBMFFBox> The class created for boxes.
	 *   A subclass names its own here to have that created instead.
	 */
	public const BoxClass = TBMFFBox::class;

	/**
	 * @var class-string<TJUMBFBox> The class created for JUMBF boxes.
	 *   A subclass names its own here to have that created instead.
	 */
	public const JumbfBoxClass = TJUMBFBox::class;

	/**
	 * @var class-string<TJXLSizeHeader> The class created for JPEG XL size headers.
	 *   A subclass names its own here to have that created instead.
	 */
	public const SizeHeaderClass = TJXLSizeHeader::class;

	/** The bare codestream signature. */
	public const CodestreamSignature = "\xFF\x0A";

	/** The type of the box a container file starts with. */
	public const SignatureBoxType = 'JXL ';

	/** The payload of the signature box. */
	public const SignatureBoxContent = "\x0D\x0A\x87\x0A";

	/** The whole 12-byte signature box a container file starts with. */
	public const Signature = "\x00\x00\x00\x0C" . self::SignatureBoxType . self::SignatureBoxContent;

	/** The file-type box. */
	public const FileTypeBox = 'ftyp';

	/** The JPEG XL brand, the major brand of a container file. */
	public const Brand = 'jxl ';

	/** The level box, declaring the codestream level. */
	public const LevelBox = 'jxll';

	/** The box holding the whole codestream. */
	public const CodestreamBox = 'jxlc';

	/** The box holding one part of a split codestream, behind a four-byte index. */
	public const PartialCodestreamBox = 'jxlp';

	/** The bytes of index a `jxlp` box carries before its share of the codestream. */
	public const PartialCodestreamIndexLength = 4;

	/** The bit a `jxlp` index sets to mark the last part of the codestream. */
	public const PartialCodestreamLastFlag = 0x80000000;

	/** The box indexing the keyframes of an animation. */
	public const FrameIndexBox = 'jxli';

	/**
	 * The box holding what is needed to reconstruct an original JPEG bit-for-bit.  It
	 * describes the JPEG's Exif and XMP segments by their lengths and takes what they hold
	 * from the `Exif` and `xml ` boxes, so a box written in place of one it describes keeps
	 * the length that box had ({@see fitReconstructedBox()}).
	 */
	public const JpegReconstructionBox = 'jbrd';

	/**
	 * The box holding a gain map, by which a picture is shown on a display of another
	 * range (ISO 21496-1): its numbers, the colour encoding or the compressed colour
	 * profile it is applied in, and the map, a codestream of its own.
	 */
	public const GainMapBox = 'jhgm';

	/** @var string What {@see getUnreadData()} calls a gain map, which is not read. */
	public const GainMap = 'gain map not read';

	/** The EXIF box: a four-byte offset to the TIFF header, then the TIFF block. */
	public const ExifBox = 'Exif';

	/** The XMP box. */
	public const XmlBox = 'xml ';

	/** The Brotli-compressed box, whose first four bytes name the type it stands for. */
	public const BrotliBox = 'brob';

	/**
	 * @var array{0: callable-string, 1: callable-string, 2: callable-string} The functions
	 *   of the `brotli` extension a compressed box is opened with: the one that begins a
	 *   stream read in pieces, the one that reads a piece of it, and the one that reads a
	 *   stream whole.  A subclass names its own to have those called instead.
	 */
	public const BrotliFunctions = ['brotli_uncompress_init', 'brotli_uncompress_add', 'brotli_uncompress'];

	/**
	 * The most one byte of a Brotli stream can release: a meta-block, which states its
	 * length in at most 24 bits and can be written so that none of its bytes costs a bit.
	 * Measured on a stream of 256 MiB of zeros (421 bytes): a byte at a time, no step gave
	 * more than half of this, and the step held 16.5 MiB at its peak when it gave all of it.
	 */
	public const BrotliBurst = 0x1000000;

	/** Why no compressed box is opened: PHP bundles no Brotli, and the extension is not loaded. */
	public const BrotliNoExtension = 'the brotli extension is not loaded';

	/** Why no compressed box is opened: the memory budget is under two of {@see BrotliBurst}. */
	public const BrotliNoBudget = 'the memory budget is under 32 MiB, which one step of reading Brotli can need';

	/** Why a compressed box was not opened: it holds more than the inflation ceiling allows. */
	public const BrotliOverCeiling = 'more than a compressed box may open to';

	/** Why a compressed box was not opened: its bytes are not a Brotli stream, or not all of one. */
	public const BrotliNotAStream = 'not a whole Brotli stream';

	/**
	 * Why a compressed box was not opened: the compressed boxes before it were measured to
	 * all that the boxes of one file may be, or were as many as one file has measured
	 * ({@see MaxOpenedBoxes}).
	 */
	public const BrotliOverBudget = 'past what the compressed boxes of one file are measured to';

	/**
	 * @var int The most compressed boxes of one file that are measured and opened.  A file
	 *   has one or two; a scrub reads the first of each carrier and
	 *   {@see TImageFile::MaxFurtherCopies} copies beside them, and the rest of this is for
	 *   JUMBF boxes and padding.  Every box that is measured costs the making of a decoder
	 *   whatever it holds -- measured, some ten microseconds, which twenty-five thousand
	 *   boxes of thirteen bytes made a third of a second for every question asked of the
	 *   file -- so the boxes after this many are not opened ({@see BrotliOverBudget}).  A
	 *   subclass names a higher number here to have more opened.
	 */
	public const MaxOpenedBoxes = 64;

	/**
	 * Why a scrub left a compressed box as it was: written as the plain box it is once it
	 * is cleaned, it would leave a file there is no room to read again
	 * ({@see undoWithoutRoom()}).  It opens and is read as before; the report names it
	 * among the compressed boxes that were not opened, since it still holds what the scrub
	 * was to remove.
	 */
	public const BrotliNoRoom = 'no room to write what it opens to once it is cleaned';

	/** The name a scrub's report gives what compressed boxes hold after the end of their streams. */
	public const StreamTails = 'bytes after the end of a compressed stream';

	/** @var string What {@see getUnreadData()} calls an ICC profile the codestream carries. */
	public const CodestreamProfile = 'ICC profile in the codestream';

	/** The JUMBF box. */
	public const JumbfBox = 'jumb';

	/** The boxes that carry the codestream; new metadata is placed before the first of them. */
	public const CodestreamBoxes = [self::CodestreamBox, self::PartialCodestreamBox];

	/** @var string[] The boxes read as carriers, the first of each. */
	public const ReadOnceBoxes = [self::ExifBox, self::XmlBox];

	/**
	 * @var string[] The boxes this class knows besides those: the signature and file
	 *   type, the level, the codestream, the gain map, JUMBF, and free space.  The frame index is not
	 *   one of them: it holds numbers nothing here can check against the frames, a decoder
	 *   shows the picture without it, and so it is a box of unknown purpose to a scrub.
	 */
	public const KnownBoxes = [
		self::SignatureBoxType, self::FileTypeBox, self::LevelBox, self::CodestreamBox, self::PartialCodestreamBox,
		self::GainMapBox, self::JumbfBox, 'free', 'skip',
	];

	/**
	 * @var string[] The boxes a file has once: one of them found after one that is in the
	 *   form the format gives it is of unknown purpose.
	 */
	public const OnceBoxes = [self::SignatureBoxType, self::FileTypeBox, self::LevelBox, self::GainMapBox];

	/**
	 * @var string[] The boxes the format never compresses.  A `brob` box that stands for
	 *   one of them is no such box, whatever it opens to, and is of unknown purpose.
	 */
	public const PlainBoxes = [
		self::SignatureBoxType, self::FileTypeBox, self::LevelBox, self::CodestreamBox, self::PartialCodestreamBox,
		self::FrameIndexBox, self::BrotliBox,
	];

	/** @var array<int, TBMFFBox> The boxes of a container file, in file order. */
	private array $_boxes = [];

	/** @var string Trailing bytes that are not a whole box, kept for a faithful rewrite. */
	private string $_remainder = '';

	/** @var bool Whether the file is a bare codestream rather than a container. */
	private bool $_isBareCodestream = false;

	/** @var string The bare codestream bytes, while the file is one. */
	private string $_codestream = '';

	/** @var ?TSourceRange A bare codestream that a lazy read left in its source; null for one that is held, and for a container. */
	private ?TSourceRange $_bare = null;

	/** @var bool Whether a scrub removes the gain map ({@see setRemoveGainMap()}). */
	private bool $_removeGainMap = false;

	/**
	 * @var int How many bytes of the file were held as it was read: what a lazy read holds
	 *   of its source, or all of a file read whole.
	 */
	private int $_held = 0;

	/** @var int How much more than that the boxes hold since a scrub wrote out a compressed one. */
	private int $_grown = 0;

	/**
	 * @var array<int, array{refused: array<int, TBMFFBox>, prefixed: array<int, TBMFFBox>, hasWritten: bool}|true>
	 *   The files a report of or a scrub is under way ({@see holdInPass()}), by object id:
	 *   kept here and not in the file, a clone made in the course of one is not in it.  Of a
	 *   scrub, the compressed boxes there was no room to write ({@see undoWithoutRoom()}),
	 *   the boxes that held bytes before the Exif block, and whether a compressed box was
	 *   written out.
	 */
	private static array $_passes = [];

	/**
	 * @var ?array{0: array<int, array{0: TBMFFBox, 1: string}>, 1: array{0: int|string, 1: ?int, 2: ?int}, 2: array<int, array{0: bool, 1: ?string, 2: int, 3: int}>, 3: int|string, 4: int}
	 *   What was found of the compressed boxes, by the object id of each: the box with the
	 *   bytes it was judged from; the ceiling they were judged within or why none is
	 *   opened, the {@see TImageFile::getMaxFileSize() file ceiling} and the memory budget;
	 *   whether each opens, why not, how long its stream is and what it opens to; then what
	 *   was left of the ceiling, and how many were measured.  Found again when a box, its
	 *   bytes or a ceiling is no longer what it was.
	 */
	private ?array $_judged = null;

	/**
	 * @var ?array{0: TBMFFBox, 1: string} The one compressed box whose payload is held
	 *   opened, and that payload.  One at a time: a file of twenty, each a few bytes that
	 *   open to the ceiling, was otherwise twenty times the ceiling held.
	 */
	private ?array $_openedLast = null;

	/**
	 * Copies the boxes with the file.  What was found of the compressed ones is known by the
	 * boxes it was found of, and is found again of the copies.
	 */
	public function __clone()
	{
		parent::__clone();
		$this->_boxes = array_map(static fn (TBMFFBox $box): TBMFFBox => clone $box, $this->_boxes);
		$this->_judged = $this->_openedLast = null;
	}

	/**
	 * Returns the format name.
	 * @return string The format name.
	 */
	public function getFormat(): string
	{
		return 'JXL';
	}

	/**
	 * Indicates whether the bytes are a JPEG XL image, in either shape.
	 * @param string $data The candidate bytes.
	 * @return bool Whether the data is a JXL.
	 */
	public static function isJXL(string $data): bool
	{
		return str_starts_with($data, self::CodestreamSignature) || str_starts_with($data, self::Signature);
	}

	/**
	 * Indicates whether the file is a bare codestream, which carries no metadata until a
	 * setter promotes it to a container.
	 * @return bool Whether the file is a bare codestream.
	 */
	public function getIsBareCodestream(): bool
	{
		return $this->_isBareCodestream;
	}

	/**
	 * Returns the boxes of a container file in order, empty while it is a bare codestream.
	 * @return array<int, TBMFFBox> The boxes.
	 */
	public function getBoxes(): array
	{
		return $this->_boxes;
	}

	/**
	 * Replaces the boxes wholesale, which also makes the file a container.  Only the last
	 * of them may run to the end of the file ({@see TBMFFBox::boundSequence()}).  The first
	 * is the signature box, as it is of every container: written without it, the boxes
	 * were no JPEG XL file to this class or to any reader.  A bare codestream the file was
	 * is let go, since its picture is the one among the boxes, and the size is read again
	 * from that, or is unknown where there is none.  Bytes after the last box stay
	 * ({@see getTrailingData()}).
	 * @param array<int, TBMFFBox> $value The boxes in file order.
	 * @throws TInvalidDataTypeException When a value after the first is not a {@see TBMFFBox}.
	 * @throws TInvalidDataValueException When the first is not the signature box.
	 * @throws TIOException When a box follows one that is cut short, or the codestream
	 *   among them was left in a source that can no longer be read.
	 */
	public function setBoxes(array $value): void
	{
		// Checked before anything is changed: a list that is refused leaves the file as it was.
		$first = reset($value);
		if (!$first instanceof TBMFFBox || $first->toBinary() !== self::Signature) {
			throw new TInvalidDataValueException('jxl_boxes_need_signature');
		}
		$before = [$this->_boxes, $this->_isBareCodestream, $this->_codestream, $this->_bare];
		$this->_boxes = static::BoxClass::boundSequence($value);
		$this->_isBareCodestream = false;
		$this->_codestream = '';
		$this->_bare = null;
		try {
			$this->readDimensions();
		} catch (TIOException $e) {
			[$this->_boxes, $this->_isBareCodestream, $this->_codestream, $this->_bare] = $before;
			throw $e;
		}
		$this->countHeldAgain();
	}

	/**
	 * Returns the first box of a type.
	 * @param string $type The four-character box type.
	 * @return ?TBMFFBox The box, or null when absent.
	 */
	public function getBox(string $type): ?TBMFFBox
	{
		foreach ($this->_boxes as $box) {
			if ($box->getType() === $type) {
				return $box;
			}
		}
		return null;
	}

	/**
	 * Returns the codestream: the whole file while it is bare, the `jxlc` box's payload, or
	 * the `jxlp` parts joined in index order with each part's four-byte index removed.
	 * @throws TIOException When the file was opened lazily and its codestream is longer
	 *   than the {@see getMaxFileSize() file ceiling} lets be read whole, or its source
	 *   can no longer be read.
	 * @return ?string The codestream, or null when the file carries none.
	 */
	public function getCodestream(): ?string
	{
		if ($this->_isBareCodestream) {
			return $this->composeBare();
		}
		$boxes = $this->findCodestreamBoxes();
		// Asked of all of it before any is read: each part may fit where the whole does not.
		TImageFile::assertHeldSize(array_sum(array_map(static fn (TBMFFBox $box): int => $box->getDeferredLength(), $boxes)));
		$parts = [];
		foreach ($boxes as $box) {
			$parts[] = $box->getType() === self::CodestreamBox ? $box->getPayload() : $box->readPayload(self::PartialCodestreamIndexLength, $box->getPayloadLength());
		}
		return $parts === [] ? null : implode('', $parts);
	}

	/**
	 * Returns the bytes a codestream begins with, read from wherever it lies: of one left
	 * in its source by a lazy read, those bytes and no others.
	 * @param int $length How many bytes are wanted.
	 * @return ?string The bytes, fewer where the codestream is shorter; null when the file carries none.
	 */
	protected function readCodestreamHead(int $length): ?string
	{
		if ($this->_isBareCodestream) {
			return $this->_bare === null ? substr($this->_codestream, 0, $length) : $this->_bare->slice(0, $length)->read();
		}
		$head = null;
		foreach ($this->findCodestreamBoxes() as $box) {
			$head .= $box->readPayload($box->getType() === self::CodestreamBox ? 0 : self::PartialCodestreamIndexLength, $length - strlen((string) $head));
			if (strlen($head) >= $length) {
				break;
			}
		}
		return $head;
	}

	/**
	 * Returns a bare codestream whole, reading one a lazy read left in its source.
	 * @throws TIOException When it was left in its source and is longer than may be read
	 *   whole, or the source can no longer be read.
	 * @return string The codestream.
	 */
	private function composeBare(): string
	{
		if ($this->_bare === null) {
			return $this->_codestream;
		}
		TImageFile::assertHeldSize($this->_bare->getLength());
		return $this->_bare->read();
	}

	/**
	 * Lists the boxes the codestream is read from, in its order: the first `jxlc` box
	 * alone, or else the `jxlp` parts by their index, the first of an index where one is
	 * stated twice, and none after the part that says it is the last.  A codestream box
	 * that is none of these is no part of the picture as it is read here -- a decoder
	 * refuses a file that holds one, or stops before it -- and is of unknown purpose to a
	 * scrub.  The parts are sorted as a list: held in an array by their indexes, which the
	 * file chooses, they could be made to share one place of its table.
	 * @return array<int, TBMFFBox> The boxes.
	 */
	protected function findCodestreamBoxes(): array
	{
		$whole = $this->getBox(self::CodestreamBox);
		if ($whole !== null) {
			return [$whole];
		}
		$parts = [];
		foreach ($this->_boxes as $place => $box) {
			if ($box->getType() === self::PartialCodestreamBox && $box->getPayloadLength() >= self::PartialCodestreamIndexLength) {
				$index = (int) unpack('N', $box->readPayload(0, self::PartialCodestreamIndexLength))[1];
				$parts[] = [$index & ~self::PartialCodestreamLastFlag, $place, ($index & self::PartialCodestreamLastFlag) !== 0];
			}
		}
		sort($parts);
		$boxes = [];
		$last = null;
		foreach ($parts as [$index, $place, $isLast]) {
			if ($index === $last) {
				continue;
			}
			$last = $index;
			$boxes[] = $this->_boxes[$place];
			if ($isLast) {
				break;
			}
		}
		return $boxes;
	}

	/**
	 * Returns the codestream's size header, which is where a JPEG XL states its dimensions.
	 * @return ?TJXLSizeHeader The size header, or null when there is no readable codestream.
	 */
	public function getSizeHeader(): ?TJXLSizeHeader
	{
		// The signature, and the bytes after it that the header and the image metadata are read from.
		$codestream = $this->readCodestreamHead(strlen(self::CodestreamSignature) + static::SizeHeaderClass::MetadataLength);
		return $codestream === null ? null : static::SizeHeaderClass::fromCodestream($codestream);
	}

	/**
	 * Reports what the file holds that the library does not read
	 * ({@see TImageFile::getUnreadData()}), and the ICC profile the codestream carries, where
	 * its header says it carries one: the profile is coded with the picture, and a scrub
	 * keeps it, whatever it is asked -- removed, the colours of the picture would change,
	 * and only encoding it again takes the profile out.  It is named here for as long as it
	 * is there, so that a scrub of every category does not seem to have left nothing.  So is
	 * a gain map ({@see GainMap}), which is part of how the picture is shown and is kept
	 * unless {@see setRemoveGainMap()} says otherwise.
	 * @param int $types The {@see TPrivacyCategory::Unread} kinds to report. Default all three.
	 * @return array<string, string> What is unread, by name, with what it is.
	 */
	public function getUnreadData(int $types = TPrivacyCategory::Unread): array
	{
		$unread = parent::getUnreadData($types);
		if ($types & TPrivacyCategory::UnreadCarrier && $this->getSizeHeader()?->getHoldsProfile() === true) {
			$unread[self::CodestreamProfile] = '1 profile: coded with the picture, and kept: it cannot be taken out without encoding the picture again';
		}
		$map = $types & TPrivacyCategory::UnreadCarrier && !$this->_removeGainMap ? $this->findGainMap() : null;
		if ($map !== null) {
			$unread[self::GainMap] = self::describeUnread(1, 'box', $map[0]->getPayloadLength(), 'kept with the picture, and not read: ' . $map[1]);
		}
		return $unread;
	}

	/**
	 * Tells whether a scrub removes the gain map.
	 * @return bool Whether it does; false unless {@see setRemoveGainMap()} asked for it.
	 */
	public function getRemoveGainMap(): bool
	{
		return $this->_removeGainMap;
	}

	/**
	 * Says whether a scrub removes the gain map ({@see GainMapBox}).  It does not unless
	 * this is asked for: the map is how the picture is shown on a display of another
	 * range, and a scrubbed file is to stay the picture it was.  Nothing here reads what
	 * the box holds, and its colour profile or its codestream may say more than the
	 * picture does, so {@see getUnreadData()} names it whatever is asked and
	 * {@see getGainMapLength()} says how long it is.  Asked for, it is an unread carrier
	 * like any other, which a scrub of {@see TPrivacyCategory::UnreadCarrier} removes.
	 * @param bool $value Whether a scrub removes it.
	 */
	public function setRemoveGainMap(bool $value): void
	{
		$this->_removeGainMap = $value;
	}

	/**
	 * Returns how long the box of the gain map is, which a scrub leaves unless
	 * {@see setRemoveGainMap()} says otherwise.
	 * @return int The bytes the box holds, those of a compressed box as they are
	 *   compressed; zero where the file has no gain map.
	 */
	public function getGainMapLength(): int
	{
		return ($this->findGainMap()[0] ?? null)?->getPayloadLength() ?? 0;
	}

	/**
	 * Finds the gain map of the file: the first box in the form of one.
	 * @return ?array{0: TBMFFBox, 1: string} The box, and what it holds in words
	 *   ({@see describeGainMap()}); null where the file has none.
	 */
	private function findGainMap(): ?array
	{
		$judged = $this->judgeBoxes();
		foreach ($this->_boxes as $box) {
			$holds = $this->describeGainMap($box, $judged);
			if ($holds !== null) {
				return [$box, $holds];
			}
		}
		return null;
	}

	/**
	 * Tells whether a box is a gain map in the form the format gives one, and what it
	 * holds: a version of zero, the numbers of the map behind their length in two bytes, a
	 * colour encoding behind its length in one, a compressed colour profile behind its
	 * length in four, and after them a codestream that states the size of its picture.  A
	 * box of that type holding anything else is of unknown purpose.  How many bytes the
	 * numbers are is not checked, and what they are is not read.
	 * @param TBMFFBox $box A box of the file.
	 * @param array<int, array{0: bool, 1: ?string, 2: int, 3: int}> $judged What {@see judgeBoxes()} found.
	 * @return ?string What the map holds, in words, and that its bytes are counted as
	 *   compressed where they are; null for a box that is no gain map, or was not opened.
	 */
	protected function describeGainMap(TBMFFBox $box, array $judged): ?string
	{
		$payload = $this->standsFor($box) === self::GainMapBox ? $this->openBox($box, $judged)[1] : null;
		if ($payload === null || !str_starts_with($payload, "\0")) {
			return null;
		}
		$at = 1;
		$holds = [];
		foreach (['its numbers' => ['n', 2], 'its colour encoding' => ['C', 1], 'its colour profile' => ['N', 4]] as $part => [$form, $size]) {
			$stated = substr($payload, $at, $size);
			if (strlen($stated) < $size) {
				return null;
			}
			$length = (int) unpack($form, $stated)[1];
			$at += $size + $length;
			if ($length > 0) {
				$holds[] = $part;
			}
		}
		$head = substr($payload, $at, strlen(self::CodestreamSignature) + static::SizeHeaderClass::MetadataLength);
		if (static::SizeHeaderClass::fromCodestream($head) === null) {
			return null;
		}
		return ($holds === [] ? '' : implode(', ', $holds) . ' and ') . 'its own codestream'
			. ($box->getType() === self::BrotliBox ? ' (in a compressed box, counted as compressed)' : '');
	}

	/**
	 * Indicates whether a Brotli-compressed `brob` box stands for a type.  A caller that
	 * gets null from {@see getXMP()} or {@see getEXIF()} can tell "absent" from "present
	 * and not opened" with this: the `brotli` extension is not loaded, or the box holds
	 * more than the {@see TPNG::getMaxInflatedSize() inflation ceiling} allows, or it
	 * is not a Brotli stream.  Setting a carrier replaces every box of its kind, one that was
	 * not opened among them and with nothing said, so a caller that sets a new packet where
	 * {@see getXMP()} answers null asks this first.
	 * @param string $type The four-character type the `brob` stands for (e.g. {@see XmlBox}).
	 * @return bool Whether a `brob` box stands for that type.
	 */
	public function getHasBrotliCarrier(string $type): bool
	{
		foreach ($this->_boxes as $box) {
			if ($box->getType() === self::BrotliBox && substr($box->getPayload(), 0, 4) === $type) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Tells whether the functions that open a compressed box can be called.
	 * @return bool Whether the `brotli` extension is loaded.
	 */
	protected function hasBrotli(): bool
	{
		return function_exists(static::BrotliFunctions[0]);
	}

	/**
	 * Tells whether a Brotli-compressed box can be opened here at all: whether the `brotli`
	 * extension is loaded and the {@see TImageFile::getMemoryBudget() memory budget} could
	 * hold what one step of reading a stream can release.  Where it cannot, every `brob` box
	 * reads as absent and {@see getUnreadData()} says which of the two is why; where it
	 * can, a box may still not open, for holding more than the
	 * {@see TPNG::getMaxInflatedSize() inflation ceiling} or for not being a Brotli
	 * stream, and the report says that of it.
	 * @return bool Whether compressed boxes are opened.
	 */
	public function getCanOpenBrotli(): bool
	{
		return $this->getBrotliRefusal() === null;
	}

	/**
	 * Says why no compressed box is opened here, if none is.
	 * @return ?string {@see BrotliNoExtension} or {@see BrotliNoBudget}, or null where
	 *   compressed boxes are opened.
	 */
	protected function getBrotliRefusal(): ?string
	{
		if (!$this->hasBrotli()) {
			return self::BrotliNoExtension;
		}
		$budget = static::getMemoryBudget();
		return $budget !== null && $budget < 2 * self::BrotliBurst ? self::BrotliNoBudget : null;
	}

	/**
	 * Reads a Brotli stream, to no more than a ceiling.  The extension reads a stream to
	 * whatever length it has, and a few hundred bytes can state gigabytes, so the stream is
	 * measured first, a byte at a time with nothing kept, and read whole only once that
	 * shows what it holds.  A stream longer than the ceiling is not measured: it would hold
	 * more than its own length, and the measuring is slow.
	 *
	 * The bytes may go on after the stream has ended, and the extension reads such bytes
	 * as the stream alone, so where it ends is found as well ({@see readBrotli()}).
	 * @param string $data The Brotli stream, and whatever follows it.
	 * @param int $ceiling The most it may hold, in bytes.
	 * @return array{0: ?string, 1: ?string, 2: int, 3: int} What the stream holds, and
	 *   null; or null, and why it was not read: {@see BrotliOverCeiling} or
	 *   {@see BrotliNotAStream}.  Then how many bytes the measuring released, read or not,
	 *   and how many of the bytes given are the stream.
	 */
	protected function inflateBrotli(string $data, int $ceiling): array
	{
		if (strlen($data) > $ceiling) {
			return [null, self::BrotliOverCeiling, 0, 0];
		}
		[$begin, $add] = static::BrotliFunctions;
		$stream = $begin();
		if ($stream === false) {
			return [null, self::BrotliNotAStream, 0, 0];
		}
		$length = 0;
		$last = 0;
		for ($i = 0, $count = strlen($data); $i < $count; $i++) {
			$piece = @$add($stream, $data[$i]);
			if ($piece === false) {
				return [null, self::BrotliNotAStream, $length, 0];
			}
			if ($piece !== '') {
				$last = $i + 1;   // a stream that has ended gives nothing more
				if (($length += strlen($piece)) > $ceiling) {
					return [null, self::BrotliOverCeiling, $length, 0];
				}
			}
		}
		[$plain, $end] = $this->readBrotli($data, $last);
		return $plain === null ? [null, self::BrotliNotAStream, $length, 0] : [$plain, null, $length, $end];
	}

	/**
	 * Reads a stream that has been measured, and finds where it ends.  The extension reads
	 * bytes that hold a whole stream and more as that stream, and refuses bytes that end
	 * before it does: so the stream is the shortest run of the bytes that reads at all, and
	 * no shorter than what had been given when the last of what it holds was released.
	 * It is looked for by halving, and only where there is something to find: a stream may
	 * close with two bits that give nothing, so one byte more that holds no more than
	 * those is the stream's, or says as little as they do.  A stream as an encoder writes
	 * it is therefore read once, with nothing asked that could be refused.
	 * @param string $data The bytes the stream opens.
	 * @param int $from How many of them had been given when the last of what the stream
	 *   holds was released.
	 * @return array{0: ?string, 1: int} What the stream holds and how many of the bytes it
	 *   is; null and zero for bytes that hold no whole stream.
	 */
	protected function readBrotli(string $data, int $from): array
	{
		$whole = static::BrotliFunctions[2];
		$count = strlen($data);
		$plain = @$whole($data);
		if ($plain === false) {
			return [null, 0];
		}
		if ($from === $count || ($from + 1 === $count && ord($data[$from]) < 4)) {
			return [$plain, $count];
		}
		$low = $from;
		$high = $count;
		while ($low < $high) {
			$middle = ($low + $high) >> 1;
			if (@$whole(substr($data, 0, $middle)) === false) {
				$low = $middle + 1;
			} else {
				$high = $middle;
			}
		}
		return [$plain, $low];
	}

	/**
	 * Finds which of the file's compressed boxes open, all of them at once and in the
	 * order of the file, within one ceiling for all of them together: what one box was
	 * measured to is taken from what the next may be, so that a file of many, each a few
	 * bytes that open to the ceiling, is not read to that many times the ceiling.  A box
	 * that was measured and not opened has spent what it was measured to all the same --
	 * a file of three thousand boxes, each measured to the ceiling and refused, took half
	 * a minute to be told so -- and no more than {@see MaxOpenedBoxes} are measured at
	 * all.  What is found is kept until a box, its bytes or a ceiling changes.
	 *
	 * Where it is a scrub that changes them ({@see holdInPass()}), what was found of a box
	 * is kept whatever becomes of the others, then and after, and what a box that has gone
	 * was measured to stays spent: judged again for each copy a scrub had written, the
	 * boxes of a file of 14 MB took it over half a minute, and what opened could change
	 * from one step of the scrub to the next, and to the next scrub.  A box that was cut to
	 * its stream is the box it was.
	 * @return array<int, array{0: bool, 1: ?string, 2: int, 3: int}> For each compressed box,
	 *   by its object id: whether it opens; why not, one of the `Brotli*` reasons, or
	 *   {@see BrotliNoRoom} of one that opens and that a scrub had no room to write; how many
	 *   bytes of it, after the type it stands for, are its stream; and how many it opens to.
	 */
	protected function judgeBoxes(): array
	{
		$ceiling = $this->getBrotliRefusal() ?? static::PngClass::getMaxInflatedSize();
		$within = [$ceiling, static::getMaxFileSize(), TImageFile::getMemoryBudget()];
		$compressed = [];
		foreach ($this->_boxes as $box) {
			if ($box->getType() === self::BrotliBox) {
				$compressed[spl_object_id($box)] = [$box, $box->getPayload()];
			}
		}
		$isKept = $this->_judged !== null && $this->_judged[1] === $within;
		if ($isKept && $this->_judged[0] === $compressed) {
			return $this->_judged[2];
		}
		[$known, , $before, $left, $measured] = $isKept && isset(self::$_passes[spl_object_id($this)]) ? $this->_judged : [[], $within, [], $ceiling, 0];
		if ($known === []) {
			$this->_openedLast = null;
		}
		$found = [];
		foreach ($compressed as $id => [$box, $payload]) {
			// The box that was judged is held with what was found of it, so its id is no other's.
			$was = $known[$id][1] ?? null;
			if ($was !== null && ($was === $payload || ($before[$id][0] && substr($was, 0, 4 + $before[$id][2]) === $payload))) {
				$found[$id] = $before[$id];
				continue;
			}
			if (is_string($left)) {
				$read = [null, $left, 0, 0];
			} elseif (strlen($payload) <= 4) {
				$read = [null, self::BrotliNotAStream, 0, 0];   // a type, or less, and no stream at all
			} elseif ($left <= 0 || $measured >= static::MaxOpenedBoxes) {
				$read = [null, self::BrotliOverBudget, 0, 0];
			} else {
				$measured++;
				$read = $this->inflateBrotli(substr($payload, 4), $left);
				$left -= $read[2];
			}
			if ($read[0] !== null) {
				$this->_openedLast = [$box, $read[0]];
			}
			$found[$id] = [$read[0] !== null, $read[1], $read[3], strlen((string) $read[0])];
		}
		$this->_judged = [$compressed, $within, $found, $left, $measured];
		return $found;
	}

	/**
	 * Runs a scrub or a report, through which what was found of the compressed boxes is
	 * kept ({@see judgeBoxes()}): as the file stands when it begins, and with it for as long
	 * as the file stays as it was left.
	 * @param \Closure $work The scrub or the report.
	 * @return mixed What it answers.
	 */
	protected function holdInPass(\Closure $work): mixed
	{
		$id = spl_object_id($this);
		if (isset(self::$_passes[$id])) {
			return parent::holdInPass($work);
		}
		$this->judgeBoxes();
		self::$_passes[$id] = true;
		try {
			return parent::holdInPass($work);
		} finally {
			$this->judgeBoxes();
			unset(self::$_passes[$id]);
		}
	}

	/**
	 * Removes identifying information from the whole file by category
	 * ({@see TImageFile::clearPrivateData()}), in one pass.  Which compressed boxes open is
	 * found before it and does not change in the course of it, nor afterwards while the file
	 * is left as it is, so the same scrub called again removes nothing.
	 *
	 * A compressed box that does not open stays as it was, and so does one there is no room
	 * to write once it is cleaned ({@see undoWithoutRoom()}), which is not counted as
	 * cleaned; {@see getUnreadData()} reports both among the compressed boxes that were not
	 * opened, with why.  A scrub of fewer categories leaves such boxes, whatever they hold,
	 * so an answer of zero does not say that nothing is left: the report does.  One of
	 * {@see TPrivacyCategory::UnreadCarrier}, as the default is, removes them whole.
	 * @param int $types The {@see TPrivacyCategory} flags to remove. Default everything.
	 * @return int The number of fields, properties, and blocks removed.
	 */
	public function clearPrivateData(int $types = TPrivacyCategory::All): int
	{
		return $this->holdInPass(function () use ($types): int {
			$scrub = &self::$_passes[spl_object_id($this)];
			$scrub = ['refused' => [], 'prefixed' => [], 'hasWritten' => false];
			$judged = $this->judgeBoxes();
			foreach ($this->_boxes as $box) {
				// One an earlier scrub had no room for is cleaned where there is room by now.
				if (($judged[spl_object_id($box)][1] ?? null) === self::BrotliNoRoom) {
					$scrub['refused'][spl_object_id($box)] = $box;
				}
			}
			try {
				return parent::clearPrivateData($types) + $this->settleRefused($types);
			} finally {
				$this->countHeldAgain($scrub['hasWritten']);
			}
		});
	}

	/**
	 * Tries again the compressed boxes there was no room to write, once the rest of the file
	 * is as the scrub leaves it: what it has removed since, and the copies that went with
	 * the first of their kind, may have made the room.  Once is enough: a box makes room by
	 * being written only where the file is shorter for it, and that one was never refused.
	 * Those still left are not counted as cleaned, and are removed whole where unread
	 * carriers are asked for, and named by the report otherwise.
	 * @param int $types The {@see TPrivacyCategory} flags the scrub removes.
	 * @return int What is to be added to the number the scrub removed.
	 */
	private function settleRefused(int $types): int
	{
		$scrub = &self::$_passes[spl_object_id($this)];
		$counted = [];
		foreach ($scrub['refused'] as $id => $box) {
			$counted[$id] = $this->writeRefused($box, $types);
		}
		$left = array_filter($scrub['refused'], fn (TBMFFBox $box): bool => in_array($box, $this->_boxes, true));
		$uncounted = array_sum(array_intersect_key($counted, $left));
		if ($scrub['prefixed'] !== [] && array_diff_key($scrub['prefixed'], $left) === []) {
			$uncounted++;   // counted once for all of them, and none was written
		}
		if ($left === []) {
			return -$uncounted;
		}
		if ($types & TPrivacyCategory::UnreadCarrier) {
			$this->removeBoxes($left);
			return 1 - $uncounted;
		}
		$this->judgeBoxes();
		foreach ($left as $id => $box) {
			$this->_judged[2][$id][1] = self::BrotliNoRoom;
		}
		return -$uncounted;
	}

	/**
	 * Cleans and writes a compressed box there was no room for, as the scrub does.
	 * @param TBMFFBox $box The box.
	 * @param int $types The {@see TPrivacyCategory} flags the scrub removes.
	 * @return int How much the scrub counted for it.
	 */
	private function writeRefused(TBMFFBox $box, int $types): int
	{
		$count = 0;
		foreach ($this->findCopies() as [$kind, $read, $write, $held, $isFirst]) {
			$carrier = match (true) {
				$held !== $box => null,
				!$isFirst => $this->readFurtherCarrier($kind, $read()),
				$kind === 'XMP' => $this->getXMP(),
				default => $this->getEXIF(),
			};
			if ($carrier === null) {
				continue;
			}
			$this->handProfileHeader($carrier);
			$count = $carrier->clearPrivateData($types);
			if ($count === 0) {
				$this->clearExifPrefixes($types & TPrivacyCategory::UnknownBlock ? $this->findExifPrefixes() : []);
			} elseif (!$isFirst) {
				$write($carrier instanceof TXMP ? $carrier->toPacketText(false) : $carrier->toBinary());
			} elseif ($carrier instanceof TXMP) {
				$this->setXMP($carrier);
			} else {
				$this->setEXIF($carrier);
			}
		}
		return $count;
	}

	/**
	 * Puts the boxes back as they were where a scrub has just written out a compressed box
	 * and there is no room for it.  Cleaned, a box is written plain, which can be sixty
	 * thousand times the box, and longer than what it opened to: a packet of `>` is written
	 * as one of `&gt;`.  So it is asked here, of the boxes as they are to be written, and
	 * nothing is reckoned ahead: what is held of them is to fit where the file does, with
	 * room to read each carrier again ({@see hasRoom()}).  A box that is written no longer
	 * than it was compressed is always written.
	 * @param ?TBMFFBox $box The box that was written over.
	 * @param TBMFFBox $with The box in its place.
	 * @param array<int, TBMFFBox> $before The boxes as they were.
	 */
	private function undoWithoutRoom(?TBMFFBox $box, TBMFFBox $with, array $before): void
	{
		$id = spl_object_id($this);
		if (!is_array(self::$_passes[$id] ?? null) || $box?->getType() !== self::BrotliBox) {
			return;
		}
		self::$_passes[$id]['hasWritten'] = true;
		if ($with->getPayloadLength() > $box->getPayloadLength() && !$this->hasRoom($before, self::$_passes[$id]['refused'])) {
			$this->_boxes = $before;
			self::$_passes[$id]['refused'][spl_object_id($box)] = $box;
		}
	}

	/**
	 * Tells whether the boxes, with a compressed one just written out, fit where the file does --
	 * under the {@see TImageFile::getMaxFileSize() file ceiling}, and in the
	 * {@see TImageFile::getMemoryBudget() memory budget} whatever that ceiling was set to --
	 * and leave the room to read each carrier again.  A block, and a packet after the first,
	 * is read only where there is room for it ({@see allowsOpeningBox()}); one there was
	 * none for before this one was written asks for none, and nor does one that is still to
	 * be written.
	 * @param array<int, TBMFFBox> $before The boxes as they were.
	 * @param array<int, TBMFFBox> $refused The compressed boxes still to be written, by object id.
	 * @return bool Whether there is room.
	 */
	private function hasRoom(array $before, array $refused): bool
	{
		$judged = $this->_judged[2] ?? [];
		$was = max($this->getHeldSize(), $this->measureHeld($before));
		$longest = 0;
		$hasPacket = false;
		foreach ($this->_boxes as $box) {
			if (!in_array($box->getType(), [self::BrotliBox, ...self::ReadOnceBoxes], true)) {
				continue;
			}
			[$type, $opens, , , $length] = $this->judgeBox($box, $judged);
			if (!$opens || !in_array($type, self::ReadOnceBoxes, true)) {
				continue;
			}
			$isRead = !isset($refused[spl_object_id($box)]) && TImageFile::allowsCost($length * TImageFile::BudgetBytesPerFileByte, $was);
			if ($isRead && ($type === self::ExifBox || $hasPacket)) {
				$longest = max($longest, $length);
			}
			$hasPacket = $hasPacket || $type === self::XmlBox;
		}
		$held = $this->measureHeld($this->_boxes);
		$ceiling = static::getMaxFileSize();
		// Where the caller set the ceiling the bytes held cost nothing: what was added does.
		$grown = max(0, $held - $this->_held);
		return ($ceiling === null || $held <= $ceiling)
			&& TImageFile::allowsCost(($grown + $longest) * TImageFile::BudgetBytesPerFileByte, $held - $grown);
	}

	/**
	 * Counts what is held again, from the boxes there are, where a scrub has written out a
	 * compressed box, then or before.  Counted from them and not added up from what was
	 * written, it goes down as well, with a copy a write drops or boxes that are put back,
	 * and never under what was read: a carrier there was no room to read in a scrub would
	 * be read, and cleaned, by the next.
	 * @param bool $hasWritten Whether a scrub has just written one out.
	 */
	private function countHeldAgain(bool $hasWritten = false): void
	{
		if ($hasWritten || $this->_grown !== 0) {
			$this->_grown = max(0, $this->measureHeld($this->_boxes) - $this->_held);
		}
	}

	/**
	 * Adds up the bytes boxes are written as, but for what a lazy read left in its source.
	 * @param array<int, TBMFFBox> $boxes The boxes of the file.
	 * @return int The bytes held.
	 */
	private function measureHeld(array $boxes): int
	{
		$held = strlen($this->_remainder);
		foreach ($boxes as $box) {
			$held += ($box->getUsesLargeSize() ? 16 : 8) + ($box->getIsDeferred() ? 0 : $box->getPayloadLength());
		}
		return $held;
	}

	/**
	 * Tells what a box is and whether it can be read, without reading it: a box that is
	 * not compressed can, and a `brob` box when {@see judgeBoxes()} found that it opens.
	 * @param TBMFFBox $box A box of the file.
	 * @param ?array<int, array{0: bool, 1: ?string, 2: int, 3: int}> $judged What
	 *   {@see judgeBoxes()} found, from a caller that asks of many boxes: found again for
	 *   each, a file of ten thousand small compressed boxes was gone through ten thousand
	 *   times.
	 * @return array{0: string, 1: bool, 2: ?string, 3: int, 4: int} The type the box is or
	 *   stands for, whether it can be read, why not, one of the `Brotli*` reasons, for a
	 *   compressed box that opens how many bytes of it are its stream, and how many bytes
	 *   the box holds, opened.
	 */
	protected function judgeBox(TBMFFBox $box, ?array $judged = null): array
	{
		if ($box->getType() !== self::BrotliBox) {
			return [$box->getType(), true, null, 0, $box->getPayloadLength()];
		}
		return [$this->standsFor($box), ...($judged ?? $this->judgeBoxes())[spl_object_id($box)]];
	}

	/**
	 * Reads a box as the box it is or stands for: a `brob` box is opened, its first four
	 * bytes naming the type and the rest the compressed payload.  One opened payload is
	 * held at a time, so a box asked for after another is read again: as the stream it was
	 * measured to be, with no second measuring.
	 * @param TBMFFBox $box A box of the file.
	 * @param ?array<int, array{0: bool, 1: ?string, 2: int, 3: int}> $judged What
	 *   {@see judgeBoxes()} found, from a caller that asks of many boxes.
	 * @return array{0: string, 1: ?string, 2: ?string} The type; the payload, null for a
	 *   compressed box that was not opened; and why it was not, one of the `Brotli*`
	 *   reasons, null for a box that was read.
	 */
	protected function openBox(TBMFFBox $box, ?array $judged = null): array
	{
		if ($box->getType() !== self::BrotliBox) {
			return [$box->getType(), $box->getPayload(), null];
		}
		[$type, $opens, $refused, $end] = $this->judgeBox($box, $judged);
		if (!$opens) {
			return [$type, null, $refused];
		}
		if ($this->_openedLast === null || $this->_openedLast[0] !== $box) {
			$this->_openedLast = [$box, (string) @(static::BrotliFunctions[2])(substr($box->getPayload(), 4, $end))];
		}
		return [$type, $this->_openedLast[1], null];
	}

	/**
	 * Returns the first box of a type that can be read, compressed or not.
	 * @param string $type The four-character box type.
	 * @return ?TBMFFBox The box, or null when no box of the type can be read.
	 */
	protected function findMetaBox(string $type): ?TBMFFBox
	{
		$judged = $this->judgeBoxes();
		foreach ($this->_boxes as $box) {
			if ($this->standsFor($box) === $type && $this->judgeBox($box, $judged)[1]) {
				return $box;
			}
		}
		return null;
	}

	/**
	 * Returns the payload of the first box of a type that can be read, compressed or not.
	 * Only a box of that type is opened.
	 * @param string $type The four-character box type.
	 * @return ?string The payload, or null when no box of the type can be read.
	 */
	protected function getMetaBox(string $type): ?string
	{
		$box = $this->findMetaBox($type);
		return $box === null ? null : $this->openBox($box)[1];
	}

	//
	// ─── The metadata carriers ───────────────────────────────────────────────
	//

	/**
	 * Returns the XMP packet text of the `xml ` box, compressed or not.
	 * @return ?string The packet text, or null when absent, or compressed and not opened.
	 */
	public function getXmpText(): ?string
	{
		return $this->getMetaBox(self::XmlBox);
	}

	/**
	 * Sets (or removes, when null) the XMP packet text of the `xml ` box.
	 * @param ?string $xmp The packet text, or null to drop the box.
	 */
	public function setXmpText(?string $xmp): void
	{
		$this->setMetaBox(self::XmlBox, $xmp);
	}

	/**
	 * Returns the EXIF metadata of the `Exif` box, compressed or not, stepping over the
	 * four-byte offset that precedes the TIFF header, and over the signature of a JPEG
	 * segment, which some writers put there.
	 * @return ?TEXIF The EXIF, or null when absent or unparsable.
	 */
	public function getEXIF(): ?TEXIF
	{
		$payload = $this->getMetaBox(self::ExifBox);
		if ($payload === null || strlen($payload) < 4 || !$this->allowsOpeningBox(strlen($payload))) {
			return null;
		}
		$tiff = substr($payload, 4 + (int) unpack('N', substr($payload, 0, 4))[1]);
		unset($payload);
		if ($tiff === '') {
			return null;
		}
		try {
			$exif = static::ExifClass::fromSegment($tiff) ?: static::ExifClass::fromTiffString($tiff);
		} catch (TIOException $e) {
			return null;
		}
		$exif->setSignature('');
		$exif->setIsTiffFile(false);   // a block inside the file, whatever its first directory holds
		return $exif;
	}

	/**
	 * Tells whether the {@see TImageFile::getMemoryBudget() memory budget} has room to open a
	 * metadata box, clean it and write it back, beside the bytes the file holds
	 * ({@see TImageFile::allowsCost()}).  The block is parsed and written as new bytes in a
	 * box of its own, while the old is held: an Exif block of 15 MB in a file of its
	 * length, read with the packet it holds inside a Photoshop block inside it, ran out of
	 * memory.  It is paid for as the file's own bytes are, at
	 * {@see TImageFile::BudgetBytesPerFileByte} a byte; one that does not fit reads as
	 * absent, and is reported as an unread carrier, which a scrub of those removes whole.
	 * @param int $length The length of what the box holds.
	 * @return bool Whether there is room.
	 */
	protected function allowsOpeningBox(int $length): bool
	{
		return TImageFile::allowsCost($length * TImageFile::BudgetBytesPerFileByte, $this->getHeldSize());
	}

	/**
	 * Sets (or removes, when null) the EXIF metadata, writing the bare TIFF block behind a
	 * zero offset — the form every writer uses.
	 * @param ?TEXIF $exif The EXIF, or null to drop the box.
	 */
	public function setEXIF(?TEXIF $exif): void
	{
		$exif = $exif?->toBlock();
		if ($exif !== null) {
			$exif->setSignature('');   // the box holds no segment signature
		}
		$this->setMetaBox(self::ExifBox, $exif === null ? null : pack('N', 0) . $exif->toBinary());
	}

	/**
	 * Returns the JUMBF boxes the file carries, each parsed from a `jumb` box, compressed
	 * or not.  The boxes a `jumb` box is made of are parts of the file, and one that holds
	 * more of them than the file has room left for is not among these
	 * ({@see findReadJumbf()}): it is an unread carrier, which {@see getUnreadData()} names.
	 * @return array<int, TJUMBFBox> The JUMBF boxes.
	 */
	public function getJumbfBoxes(): array
	{
		$boxes = [];
		$judged = $this->judgeBoxes();
		$read = $this->findReadJumbf($judged);
		$held = $this->getHeldSize();
		$deferred = $this->getDeferredSize();
		$count = count($this->_boxes);
		foreach ($this->_boxes as $box) {
			if (!isset($read[spl_object_id($box)])) {
				continue;
			}
			$plain = $box->getType() === self::JumbfBox ? $box : new (static::BoxClass)(self::JumbfBox, (string) $this->openBox($box, $judged)[1]);
			// A `jumb` box always re-reads as one JUMBF superbox, so this adds exactly one.
			[$made] = static::JumbfBoxClass::parseSequence($plain->toBinary(), 0, $count, $held, $deferred > 0 ? $held + $deferred : null);
			foreach ($made as $jumbf) {
				$boxes[] = $jumbf;
			}
		}
		return $boxes;
	}

	/**
	 * Finds the `jumb` boxes that are read as JUMBF boxes: each that opens, compressed or
	 * not, for as long as the file has room for the boxes it is made of.  Those are parts
	 * of the file at every depth, and are counted with its own boxes against the one
	 * {@see TImageFile::getPartAllowance() part allowance} of the bytes held, before any is
	 * made ({@see TBMFFBox::countSequence()}).  Read each with a count of its own, the
	 * `jumb` boxes of a file of half a megabyte were seventy thousand boxes, and a scrub
	 * of everything ran out of memory counting them.
	 * @param array<int, array{0: bool, 1: ?string, 2: int, 3: int}> $judged What {@see judgeBoxes()} found.
	 * @return array<int, true> The `jumb` boxes that are read, each by its object id.
	 */
	protected function findReadJumbf(array $judged): array
	{
		$read = [];
		$held = $this->getHeldSize();
		$deferred = $this->getDeferredSize();
		$count = count($this->_boxes);
		foreach ($this->_boxes as $box) {
			$payload = $this->standsFor($box) === self::JumbfBox ? $this->openBox($box, $judged)[1] : null;
			if ($payload === null) {
				continue;
			}
			// The superbox it is read as, and the boxes inside that one.
			$made = 1 + static::JumbfBoxClass::countSequence($payload, 1);
			if (self::allowsPartCount($count + $made, $held, $deferred > 0 ? $held + $deferred : null)) {
				$count += $made;
				$read[spl_object_id($box)] = true;
			}
		}
		return $read;
	}

	/**
	 * Replaces the JUMBF boxes, writing one `jumb` box each.  An empty array drops them,
	 * the compressed ones too, and leaves a file that has none as it is.
	 * @param array<int, TJUMBFBox> $boxes The JUMBF boxes.
	 * @throws TInvalidDataTypeException When a value is not a {@see TJUMBFBox}.
	 */
	public function setJumbfBoxes(array $boxes): void
	{
		// Checked before anything is changed: a list that is refused leaves the file as it was.
		$fresh = $this->toJumbBoxes($boxes);
		$kept = array_values(array_filter($this->_boxes, fn ($b) => $this->standsFor($b) !== self::JumbfBox));
		if ($fresh === [] && count($kept) === count($this->_boxes)) {
			return;   // nothing to put in and nothing to take out: a bare codestream stays one
		}
		if ($this->_isBareCodestream) {
			$this->toContainer();
			$kept = $this->_boxes;
		}
		array_splice($kept, $this->metaInsertIndex($kept), 0, $fresh);
		$this->_boxes = static::BoxClass::boundSequence($kept);
	}

	/**
	 * Makes the `jumb` boxes a list of JUMBF boxes is written as, refusing a list that
	 * holds anything else: one that was taken stopped the write with an Error.
	 * @param array<mixed> $boxes What was given as a list of JUMBF boxes.
	 * @throws TInvalidDataTypeException When a value is not a {@see TJUMBFBox}.
	 * @return array<int, TBMFFBox> The boxes of the file.
	 */
	private function toJumbBoxes(array $boxes): array
	{
		$fresh = [];
		foreach ($boxes as $jumbf) {
			if (!$jumbf instanceof TJUMBFBox) {
				throw new TInvalidDataTypeException('jpeg_jumbf_invalid', get_debug_type($jumbf));
			}
			array_push($fresh, ...static::BoxClass::parseBoxes($jumbf->toBinary()));
		}
		return $fresh;
	}

	/**
	 * Returns no IPTC: JPEG XL has no carrier for IIM records.
	 * @return ?TIPTC Always null.
	 */
	public function getIPTC(): ?TIPTC
	{
		return null;
	}

	/**
	 * Refuses an IPTC record set: ISO/IEC 18181-2 defines the `Exif`, `xml `, and `jumb`
	 * boxes and no IIM one.  Rather than accept data it would drop on {@see save()}, this
	 * throws — put the equivalent properties in {@see setXMP() XMP}, which JXL does carry.
	 * @param ?TIPTC $iptc The IPTC record set; only null is accepted.
	 * @throws TIOException When an IPTC record set is given.
	 */
	public function setIPTC(?TIPTC $iptc): void
	{
		if ($iptc !== null) {
			throw new TIOException('jxl_iptc_unsupported');
		}
	}

	/**
	 * Returns no ICC profile: a JXL profile is encoded in the codestream, which this class
	 * does not decode.  Whether the codestream carries one is read from its header
	 * ({@see TJXLSizeHeader::getHoldsProfile()}), and {@see getUnreadData()} reports one
	 * that it does as a carrier that was not read: a scrub keeps it, whatever it is asked,
	 * since it cannot be taken out without encoding the picture again.
	 * @return ?string Always null.
	 */
	public function getICCProfile(): ?string
	{
		return null;
	}

	/**
	 * Refuses an ICC profile: JPEG XL carries the profile inside the codestream, so storing
	 * one would mean re-encoding the pixels.  Rather than accept a profile it would drop on
	 * {@see save()}, this throws.
	 * @param ?string $profile The profile bytes; only null is accepted.
	 * @throws TIOException When a profile is given.
	 */
	public function setICCProfile(?string $profile): void
	{
		if ($profile !== null) {
			throw new TIOException('jxl_icc_unsupported');
		}
	}

	//
	// ─── Reading and writing ─────────────────────────────────────────────────
	//

	/**
	 * Lazily reads a JPEG XL file from a seekable stream: every box is read but the
	 * codestream (`jxlc`, and each `jxlp` part), whose bytes stay where they lie in the
	 * still-open source, and a bare codestream is left there whole, its first bytes read for
	 * the dimensions.  So a picture far longer than memory opens for its metadata.
	 * Everything else is held, and counts against the {@see getMaxFileSize() file ceiling}.
	 *
	 * The file reads as one that was read whole does, and metadata set on a bare codestream
	 * makes a container of it with the codestream still in its source.  Pair it with
	 * {@see streamTo()} or {@see save()}; the source must stay open and seekable until then.
	 * @param mixed $stream The seekable {@see StreamInterface} or PHP stream resource.
	 * @throws TInvalidDataTypeException When the source is neither a stream nor a stream resource.
	 * @throws TIOException When the stream is not seekable or ends before a box it holds
	 *   does, the bytes are neither a codestream nor a container, the boxes that are held
	 *   are together longer than the file ceiling, or the file holds more parts than its
	 *   ceiling and length allow.
	 * @return static The lazily parsed file.
	 */
	public static function fromStreamLazy(mixed $stream): static
	{
		if (static::isStreamResource($stream)) {
			$stream = TStream::fromResource($stream, false);
		}
		if (!$stream instanceof StreamInterface) {
			throw new TInvalidDataTypeException('streamio_source_invalid', get_debug_type($stream));
		}
		return static::guardStream(static function () use ($stream): static {
			if (!$stream->isSeekable()) {
				throw new TIOException('imagefile_stream_not_seekable', 'a JPEG XL file');
			}
			$binary = new TSourceReader($stream);
			$length = TImageFile::sourceEnd($binary);
			$binary->seek(0);
			$head = $binary->readBytes(min(strlen(self::Signature), $length));
			$file = Prado::createComponent(static::class);
			if (str_starts_with($head, self::CodestreamSignature)) {
				$file->_isBareCodestream = true;
				$file->_bare = new TSourceRange($stream, 0, $length);
				$file->_held = 0;
			} elseif ($head !== self::Signature) {
				throw new TIOException('jxl_invalid', 'missing the codestream or container signature');
			} else {
				[$file->_boxes, $file->_remainder, , $file->_held] = static::BoxClass::parseSource($stream, $binary, $length, self::CodestreamBoxes);
				foreach ($file->_boxes as $box) {
					if ($box->getType() === self::PartialCodestreamBox && $box->getIsDeferred()) {
						// The index a part opens with is held, so the parts are put in order
						// without the source being read for each.
						$box->patchPayload([[0, $box->readPayload(0, self::PartialCodestreamIndexLength)]]);
					}
				}
			}
			$file->readDimensions();
			$file->setSource($stream);
			return $file;
		});
	}

	/**
	 * Tells how many bytes of the file are held: all of one that was read whole, and of one
	 * opened lazily everything but the codestream left in its source.  After a scrub that
	 * wrote out a compressed box it is what the boxes then hold: not counted, that was up to
	 * sixty thousand times what was paid for.
	 * @return int The bytes held.
	 */
	protected function getHeldSize(): int
	{
		return $this->_held + $this->_grown;
	}

	/**
	 * Tells how many bytes of the file a lazy read left in its source.
	 * @return int The bytes of the codestream that were not read.
	 */
	protected function getDeferredSize(): int
	{
		return (int) $this->_bare?->getLength() + array_sum(array_map(static fn (TBMFFBox $box): int => $box->getDeferredLength(), $this->_boxes));
	}

	/**
	 * Writes the JXL to a target.  A codestream that {@see fromStreamLazy()} left in its
	 * source is copied from there in bounded memory, so a file opened that way is rewritten
	 * around a change to its metadata without being held.
	 * @param mixed $target A writable {@see StreamInterface} or PHP stream resource.
	 * @throws TInvalidDataTypeException When the target is neither.
	 * @throws TIOException When the target stops accepting bytes, or what a lazy read
	 *   left in its source can no longer be read from it.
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
		static::assertNotSource($target, $this->getSource());
		return static::guardStream(function () use ($target): int {
			$pieces = [$this->_bare ?? $this->_codestream];
			foreach ($this->_isBareCodestream ? [] : $this->_boxes as $box) {
				array_push($pieces, ...$box->toPieces());
			}
			$pieces[] = $this->_remainder;
			$written = 0;
			foreach ($pieces as $piece) {
				$written += is_string($piece) ? static::writeBytes($target, $piece) : $piece->writeTo($target);
			}
			return $written;
		});
	}

	/**
	 * Rebuilds the file: the codestream itself while it is bare, otherwise every box in
	 * order and any trailing bytes that were not a whole box.
	 * @return string The composed JXL bytes.
	 */
	protected function compose(): string
	{
		if ($this->_isBareCodestream) {
			return $this->composeBare();
		}
		$parts = [];
		foreach ($this->_boxes as $box) {
			array_push($parts, ...$box->toParts());
		}
		$parts[] = $this->_remainder;
		return implode('', $parts);
	}

	/**
	 * Parses the file as a bare codestream or as a box container.
	 * @throws TIOException When the bytes are neither.
	 */
	protected function parse(): void
	{
		$bytes = $this->getBytesDirect();
		// The boxes, or the codestream, hold what they were read from, and the file is not
		// held twice: kept beside them, it was one more copy of every byte through every
		// edit and write.
		$this->_held = strlen($bytes);
		$this->setBytesDirect('');
		if (str_starts_with($bytes, self::CodestreamSignature)) {
			$this->_isBareCodestream = true;
			$this->_codestream = $bytes;
			$this->readDimensions();
			return;
		}
		if (!str_starts_with($bytes, self::Signature)) {
			throw new TIOException('jxl_invalid', 'missing the codestream or container signature');
		}
		[$this->_boxes, $this->_remainder] = static::BoxClass::parseSequence($bytes);
		// A codestream box that states more than the file holds -- a download that was cut
		// off -- is read as the box it is with what there is of it: left among the bytes
		// that are no box, the picture was trailing data to a scrub.
		$cut = in_array(substr($this->_remainder, 4, 4), self::CodestreamBoxes, true) ? static::BoxClass::parseCutShort($this->_remainder) : null;
		if ($cut !== null) {
			$this->_boxes[] = $cut;
			$this->_remainder = '';
		}
		$this->readDimensions();
	}

	/**
	 * Returns the bytes of the file.  The bytes a file read whole was read from are not
	 * kept beside its boxes, which hold them ({@see parse()}), so for such a file these
	 * are the file as it would be written now ({@see toBinary()}), with any change made
	 * since it was read: the same bytes until then.  A file read lazily is not held, and
	 * its media data is not read for this: nothing is returned for it, as before.
	 * @return string The bytes; an empty string for a file read lazily.
	 */
	public function getBytes(): string
	{
		return $this->getSource() !== null ? parent::getBytes() : $this->toBinary();
	}

	/**
	 * Promotes a bare codestream to a container, carrying the codestream verbatim into a
	 * `jxlc` box behind the signature and file-type boxes so nothing is lost.  A file that
	 * is already a container is left alone.
	 */
	protected function toContainer(): void
	{
		if (!$this->_isBareCodestream) {
			return;
		}
		$this->_boxes = [
			new (static::BoxClass)(self::SignatureBoxType, self::SignatureBoxContent),
			new (static::BoxClass)(self::FileTypeBox, self::Brand . pack('N', 0) . self::Brand),
			// A codestream a lazy read left in its source stays there, as the payload of its box.
			$this->_bare === null ? new (static::BoxClass)(self::CodestreamBox, $this->_codestream) : static::BoxClass::deferred(self::CodestreamBox, $this->_bare),
		];
		$this->_isBareCodestream = false;
		$this->_codestream = '';
		$this->_bare = null;
	}

	/**
	 * Returns the index a new metadata box belongs at: before the first codestream box, so
	 * a decoder meets the metadata first, or at the end when there is no codestream yet.
	 * @param array<int, TBMFFBox> $boxes The boxes to place within.
	 * @return int The insertion index.
	 */
	private function metaInsertIndex(array $boxes): int
	{
		foreach ($boxes as $i => $box) {
			if (in_array($box->getType(), self::CodestreamBoxes, true)) {
				return $i;
			}
		}
		return count($boxes);
	}

	/**
	 * Returns the type a box is, or the type a `brob` box stands for, opened or not.
	 * @param TBMFFBox $box The box.
	 * @return string The four-character type.
	 */
	protected function standsFor(TBMFFBox $box): string
	{
		return $box->getType() === self::BrotliBox ? substr($box->getPayload(), 0, 4) : $box->getType();
	}

	/**
	 * Stores (or drops, when null) a metadata box of a type: the first box of that type,
	 * or the first `brob` box standing for it, is replaced where it is by the plain box, and
	 * a new one is placed before the codestream.  Every other box of the type goes,
	 * compressed or not, so the file cannot hold two copies that disagree.  Dropping a box
	 * the file does not have changes nothing, and a bare codestream stays one.
	 *
	 * In a file made from a JPEG, an `Exif` or `xml ` box that replaces the one box of its
	 * type keeps the length that box opened to, padded -- zeros after an Exif block,
	 * spaces after a packet -- so that the JPEG is still reconstructed, with the new block
	 * in the place of the old.  Where it cannot -- the new box is longer, the old one was
	 * not opened, there were two of them, or the box is dropped -- the reconstruction box
	 * is removed with it: it would no longer reconstruct the JPEG, and the picture is shown
	 * from the codestream as before ({@see getHasJpegReconstruction()}).
	 * @param string $type The four-character box type.
	 * @param ?string $payload The payload, or null to drop the box.
	 */
	protected function setMetaBox(string $type, ?string $payload): void
	{
		$old = array_values(array_filter($this->_boxes, fn (TBMFFBox $box): bool => $this->standsFor($box) === $type));
		if ($payload === null && $old === []) {
			return;
		}
		$this->toContainer();
		$before = $this->_boxes;
		$isScrub = is_array(self::$_passes[spl_object_id($this)] ?? null);
		$read = $isScrub && $payload !== null ? $this->findMetaBox($type) : null;
		$payload = $payload === null || $old === [] ? $payload : $this->fitReconstructedBox($type, $old, $payload);
		$with = new (static::BoxClass)($type, (string) $payload);
		$boxes = [];
		$replaced = false;
		foreach ($this->_boxes as $box) {
			if ($this->standsFor($box) !== $type) {
				$boxes[] = $box;
				continue;
			}
			if ($payload !== null && !$replaced) {
				$boxes[] = $with;
				$replaced = true;
			}
		}
		if ($payload !== null && !$replaced) {
			array_splice($boxes, $this->metaInsertIndex($boxes), 0, [$with]);
		}
		$this->_boxes = static::BoxClass::boundSequence($boxes);
		if ($payload === null) {
			$this->dropReconstruction($type);
		} else {
			$this->undoWithoutRoom($read, $with, $before);
		}
		if (!$isScrub) {
			$this->countHeldAgain();
		}
	}

	/**
	 * Indicates whether the file holds the box a JPEG is reconstructed from bit for bit:
	 * a file made from a JPEG, which a decoder can give back as that JPEG.  Writing a
	 * metadata box that is longer than the one it replaces, or dropping one, removes it
	 * ({@see setMetaBox()}).
	 * @return bool Whether it does, compressed or not.
	 */
	public function getHasJpegReconstruction(): bool
	{
		foreach ($this->_boxes as $box) {
			if ($this->standsFor($box) === self::JpegReconstructionBox) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Fits a box written in place of another to the JPEG reconstruction box, which reads
	 * an `Exif` or `xml ` box as the segment of the JPEG of the length it was made with:
	 * new bytes no longer than the box they replace opened to are padded to that length,
	 * zeros after an Exif block and spaces after a packet, which the segment holds as
	 * readers of either ignore them.  Where they cannot be, the reconstruction box is
	 * removed.
	 * @param string $type The type the box is.
	 * @param array<int, TBMFFBox> $old The boxes of that type, or standing for it, that it replaces.
	 * @param string $payload What the new box holds.
	 * @return string What it is written holding.
	 */
	protected function fitReconstructedBox(string $type, array $old, string $payload): string
	{
		if (!$this->getHasJpegReconstruction() || !in_array($type, self::ReadOnceBoxes, true)) {
			return $payload;
		}
		$was = count($old) === 1 ? $this->openBox($old[0])[1] : null;
		if ($was === null || strlen($payload) > strlen($was)) {
			$this->dropReconstruction($type);
			return $payload;
		}
		return str_pad($payload, strlen($was), $type === self::ExifBox ? "\0" : ' ');
	}

	/**
	 * Removes the JPEG reconstruction box, compressed or not, once a metadata box it
	 * describes has changed in a way it cannot follow.
	 * @param string $type The type of the box that changed: an `Exif` or `xml ` box is
	 *   one it describes, and any other leaves it.
	 */
	private function dropReconstruction(string $type): void
	{
		if (in_array($type, self::ReadOnceBoxes, true)) {
			$this->_boxes = array_values(array_filter($this->_boxes, fn (TBMFFBox $box): bool => $this->standsFor($box) !== self::JpegReconstructionBox));
		}
	}

	/**
	 * Reads the pixel dimensions from the codestream's size header, leaving them unknown when
	 * there is no codestream to read them from.
	 */
	protected function readDimensions(): void
	{
		$header = $this->getSizeHeader();
		$this->setWidthDirect($header?->getWidth());
		$this->setHeightDirect($header?->getHeight());
	}

	/**
	 * Finds what the container holds that this class does not read: boxes
	 * ({@see classifyUnreadBoxes()}), what a compressed box holds after its stream
	 * ({@see findStreamTails()}), what an Exif box holds before its block
	 * ({@see findExifPrefixes()}), and bytes after the last box.
	 *
	 * Each function removes the boxes that were found when it was made, and no others: one
	 * that looked again for boxes of its kind found, once another had run, that the file
	 * no longer held the first copy a second one was a second copy of, and left it.
	 * @return array<string, array{0: int, 1: string, 2: \Closure}> By name: the flag, what
	 *   it is and how much (for compressed boxes that were not opened, each reason one of
	 *   them was not), and a function that removes it.
	 */
	protected function findUnreadData(): array
	{
		$kinds = [];
		foreach ($this->classifyUnreadBoxes() as $index => [$name, $category, $what]) {
			$kinds[$name] ??= [$category, [], 0, []];
			$kinds[$name][1][$what] = true;
			$kinds[$name][2] += $this->_boxes[$index]->getPayloadLength();
			$kinds[$name][3][spl_object_id($this->_boxes[$index])] = $this->_boxes[$index];
		}
		$found = [];
		foreach ($kinds as $name => [$category, $what, $bytes, $boxes]) {
			$found[$name] = [$category, self::describeUnread(count($boxes), 'box', $bytes, implode('; ', array_keys($what))), fn () => $this->removeBoxes($boxes)];
		}
		$tails = $this->findStreamTails();
		if ($tails !== []) {
			$found[self::StreamTails] = [
				TPrivacyCategory::UnknownBlock,
				self::describeUnread(count($tails), 'run', array_sum(array_map(static fn (array $tail): int => strlen($tail[0]->getPayload()) - $tail[1], $tails)), 'what a compressed box holds that is no part of the box it opens to'),
				static function () use ($tails): void {
					foreach ($tails as [$box, $length]) {
						$box->setPayload(substr($box->getPayload(), 0, $length));
					}
				},
			];
		}
		$prefixes = $this->findExifPrefixes();
		if ($prefixes !== []) {
			$found['bytes before the Exif block'] = [
				TPrivacyCategory::UnknownBlock,
				self::describeUnread(count($prefixes), 'run', array_sum(array_column($prefixes, 1)), 'what the Exif box holds between its offset and the block'),
				fn () => $this->clearExifPrefixes($prefixes),
			];
		}
		if ($this->getTrailingLength() > 0) {
			$found['data after the last box'] = [
				TPrivacyCategory::TrailingData,
				sprintf('%d bytes that are no box', $this->getTrailingLength()),
				fn () => $this->removeTrailingData(),
			];
		}
		return $found;
	}

	/**
	 * Takes boxes out of the file: these boxes, whatever the file holds beside them by
	 * the time it is asked.  An `Exif` or `xml ` box goes with the JPEG reconstruction box,
	 * which can no longer reconstruct the JPEG without it.
	 * @param array<int, TBMFFBox> $boxes The boxes to remove, each by its object id.
	 */
	private function removeBoxes(array $boxes): void
	{
		$this->_boxes = array_values(array_filter($this->_boxes, static fn (TBMFFBox $box): bool => !isset($boxes[spl_object_id($box)])));
		foreach ($boxes as $box) {
			// The JPEG the picture was made from had a segment for it, which is gone.
			$this->dropReconstruction($this->standsFor($box));
		}
	}

	/**
	 * Finds an XMP packet that does not read as one, as every container does, and removes
	 * the box it was read from and no other: {@see setXmpText()} given nothing takes every
	 * `xml ` box, and a second one that does read is cleaned by category and kept.
	 * @return array<string, array{0: int, 1: string, 2: \Closure}> The packet, in the form
	 *   {@see findUnreadData()} gives; empty when there is none or it reads.
	 */
	protected function findUnreadPacket(): array
	{
		$found = parent::findUnreadPacket();
		$box = $this->findMetaBox(self::XmlBox);
		foreach (array_keys($found) as $name) {
			$found[$name][2] = fn () => $this->removeBoxes([spl_object_id($box) => $box]);
		}
		return $found;
	}

	/**
	 * Finds the compressed boxes that hold more than their stream.  A Brotli stream says
	 * where it ends, and the extension reads no further, so what a `brob` box holds after
	 * that is read by nothing and is no part of the box it stands for.  Zeros say nothing
	 * and are left.  The bytes are cut off the box where it lies, the stream staying as it
	 * is: written plain instead, a box of padding a few bytes long became megabytes.
	 * @return array<int, array{0: TBMFFBox, 1: int}> Each such box that opens, and how much
	 *   of its payload is the type it stands for and its stream.
	 */
	protected function findStreamTails(): array
	{
		$tails = [];
		$judged = $this->judgeBoxes();
		foreach ($this->_boxes as $box) {
			[$opens, , $end] = $judged[spl_object_id($box)] ?? [false, null, 0];
			if ($opens && trim(substr($box->getPayload(), 4 + $end), "\0") !== '') {
				$tails[] = [$box, 4 + $end];
			}
		}
		return $tails;
	}

	/**
	 * Returns how many bytes the file holds after its last box that are no box, where
	 * they hold anything.
	 * @return int The length in bytes; none when there are no such bytes or they are zeros.
	 */
	public function getTrailingLength(): int
	{
		return trim($this->_remainder, "\0") === '' ? 0 : strlen($this->_remainder);
	}

	/**
	 * Returns what the file holds after its last box that is no box: bytes appended to
	 * it, or the beginning of a box that was cut off.
	 * @return string The bytes, empty when the file ends with its last box.
	 */
	public function getTrailingData(): string
	{
		return $this->_remainder;
	}

	/**
	 * Removes the bytes after the last box that {@see getTrailingLength()} counts.
	 * @return bool Whether there were any to remove.
	 */
	public function removeTrailingData(): bool
	{
		if ($this->getTrailingLength() === 0) {
			return false;
		}
		$this->_remainder = '';
		return true;
	}

	/**
	 * Finds what the Exif boxes that are read, the first and the copies a scrub cleans,
	 * hold between the four-byte offset each opens with and the block the offset leads
	 * to.  The format allows any offset, and nothing defines what lies before the block;
	 * the signature of a JPEG segment, which some writers put there, says nothing and is
	 * no finding, nor are zeros.  A box that does not read as a block at all is an unread
	 * carrier, which goes whole: looked at in the first box alone, the bytes in the second
	 * were reported by nothing, and were found by the next scrub once the first had gone.
	 * @return array<int, array{0: TBMFFBox, 1: int}> Each such box, and how many bytes lie
	 *   before its block.
	 */
	protected function findExifPrefixes(): array
	{
		$judged = $this->judgeBoxes();
		$first = null;
		$held = [];
		foreach ($this->_boxes as $index => $box) {
			$payload = $this->standsFor($box) === self::ExifBox ? $this->openBox($box, $judged)[1] : null;
			if ($payload === null) {
				continue;
			}
			$first ??= $index;
			$prefix = substr($payload, 4, (int) unpack('N', str_pad(substr($payload, 0, 4), 4, "\0"))[1]);
			if (trim($prefix, "\0") !== '' && $prefix !== static::ExifClass::ExifSignature) {
				$held[$index] = [$box, strlen($prefix)];
			}
		}
		if ($held === []) {
			return [];
		}
		$read = $this->findReadCopies();
		if ($this->getEXIF() !== null) {
			$read[$first] = true;
		}
		return array_values(array_intersect_key($held, $read));
	}

	/**
	 * Zeroes what {@see findExifPrefixes()} finds: each box is written, plain, with the
	 * same offset and zeros before the block, in the place it had.
	 * @param array<int, array{0: TBMFFBox, 1: int}> $prefixes The boxes, and how many bytes
	 *   lie before the block of each.
	 */
	private function clearExifPrefixes(array $prefixes): void
	{
		$id = spl_object_id($this);
		foreach ($prefixes as [$box, $length]) {
			self::$_passes[$id]['prefixed'][spl_object_id($box)] = $box;
			$payload = (string) $this->openBox($box)[1];
			$before = $this->_boxes;
			$with = new (static::BoxClass)(self::ExifBox, substr($payload, 0, 4) . str_repeat("\0", $length) . substr($payload, 4 + $length));
			$this->replaceBox($box, $with);
			$this->undoWithoutRoom($box, $with, $before);
		}
	}

	/**
	 * Puts a box in the place of another.
	 * @param TBMFFBox $box The box the file holds.
	 * @param TBMFFBox $with The box to hold in its place.
	 */
	private function replaceBox(TBMFFBox $box, TBMFFBox $with): void
	{
		$this->_boxes = array_map(static fn (TBMFFBox $held): TBMFFBox => $held === $box ? $with : $held, $this->_boxes);
	}

	/**
	 * Lists the copies of the Exif block and the XMP packet after the first of each that
	 * can be read ({@see findCopies()}).
	 * @return array<int, array{0: string, 1: \Closure|string, 2: \Closure}> The copies by the place
	 *   of each, as {@see TImageFile::findFurtherCopies()} gives them.
	 */
	protected function findFurtherCopies(): array
	{
		$further = [];
		foreach ($this->findCopies() as $index => [$kind, $read, $write, , $isFirst]) {
			if (!$isFirst) {
				$further[$index] = [$kind, $read, $write];
			}
		}
		return $further;
	}

	/**
	 * Lists the Exif and XMP boxes that can be read, the first of each and the copies after
	 * it.  A compressed one is given as what it opens to, and is written back as the plain
	 * box in its place, of the length it had where the file was made from a JPEG
	 * ({@see fitReconstructedBox()}).  No more copies are listed than a scrub reads
	 * ({@see TImageFile::MaxFurtherCopies}): every one after those is an unread carrier,
	 * found as that without a row here ({@see classifyUnreadBoxes()}).
	 * @return array<int, array{0: string, 1: \Closure, 2: \Closure, 3: TBMFFBox, 4: bool}> By
	 *   the place of each: `Exif` or `XMP`, a function that reads its bytes, one that takes
	 *   the bytes to put in its place, the box, and whether it is the first of its kind.
	 */
	private function findCopies(): array
	{
		$copies = [];
		$seen = [];
		$judged = $this->judgeBoxes();
		foreach ($this->_boxes as $index => $box) {
			[$type, $opens] = $this->judgeBox($box, $judged);
			if (!$opens || !in_array($type, self::ReadOnceBoxes, true)) {
				continue;
			}
			$isFirst = !isset($seen[$type]);
			if (!$isFirst && count($copies) - count($seen) >= static::MaxFurtherCopies) {
				continue;
			}
			$seen[$type] = true;
			$read = function () use ($box, $type): string {
				// One the budget has no room to clean is not read, and is an unread carrier.
				$payload = (string) $this->openBox($box)[1];
				$payload = $this->allowsOpeningBox(strlen($payload)) ? $payload : '';
				// An Exif box opens with the four-byte offset of its TIFF header.
				$skip = $type === self::ExifBox ? 4 + (int) (unpack('N', str_pad(substr($payload, 0, 4), 4, "\0"))[1]) : 0;
				return substr($payload, $skip);
			};
			$copies[$index] = [$type === self::ExifBox ? 'Exif' : 'XMP', $read, fn (string $bytes) => $this->writeCopy($box, $type, $bytes), $box, $isFirst];
		}
		return $copies;
	}

	/**
	 * Writes a further copy of a carrier in the place of the box it was read from, plain:
	 * an Exif block behind an offset of zero and without the signature of a segment, the
	 * form {@see setEXIF()} writes.
	 * @param TBMFFBox $box The box the copy was read from.
	 * @param string $type {@see ExifBox} or {@see XmlBox}.
	 * @param string $bytes The block or the packet.
	 */
	private function writeCopy(TBMFFBox $box, string $type, string $bytes): void
	{
		if ($type === self::ExifBox) {
			$signature = static::ExifClass::ExifSignature;
			$bytes = pack('N', 0) . (str_starts_with($bytes, $signature) ? substr($bytes, strlen($signature)) : $bytes);
		}
		$before = $this->_boxes;
		$with = new (static::BoxClass)($type, $this->fitReconstructedBox($type, [$box], $bytes));
		$this->replaceBox($box, $with);
		$this->undoWithoutRoom($box, $with, $before);
	}

	/**
	 * Says which boxes a scrub should know of.  A Brotli-compressed box that was not
	 * opened is a carrier this library did not read, named apart and with why it was not,
	 * and so is one a scrub had no room to write ({@see BrotliNoRoom}).
	 * The JPEG reconstruction box holds the segments of the JPEG the picture was made
	 * from, its Exif, IPTC and comments among them, and is an unread carrier; so is an
	 * `Exif` or `xml ` box after the first that is not read and cleaned by category, a
	 * first `Exif` box that does not read as a block, and a `jumb` box of more boxes than
	 * the file has room for ({@see findReadJumbf()}).  A compressed box that was opened
	 * is the box it stands for, padding that holds data included -- unless it stands for
	 * a box the format never compresses ({@see PlainBoxes}).  That, a box the file has
	 * once and that is found again ({@see OnceBoxes}), a level box that is not the one
	 * byte it is, a gain map that is not in the form of one ({@see describeGainMap()}), a
	 * codestream box the codestream is not read from
	 * ({@see findCodestreamBoxes()}), and a box of any type this class does not know are
	 * blocks of unknown purpose.  Such a block is not the box it is named as, and does not
	 * make the box after it a second one: a level box that was none took the level of the
	 * picture with it.  Where a scrub is to remove the gain map ({@see setRemoveGainMap()})
	 * each box in the form of one is a gain map, however many there are.
	 * @return array<int, array{0: string, 1: int, 2: string}> By the box's place in the
	 *   file: the name of its kind, the {@see TPrivacyCategory::Unread} flag, and what it is.
	 */
	protected function classifyUnreadBoxes(): array
	{
		$unread = [];
		$seen = [];
		// The second copies that are read are cleaned by category, and are not unread.
		$further = $this->findReadCopies();
		$judged = $this->judgeBoxes();
		$isExifRead = $this->getEXIF() !== null;
		// By object id: looked for in a list, each part of a codestream split into ten
		// thousand was compared with every other.
		$codestream = array_fill_keys(array_map('spl_object_id', $this->findCodestreamBoxes()), true);
		$unknown = ['boxes of unknown purpose', TPrivacyCategory::UnknownBlock, 'not a box this library knows, or not one in the form the format gives it'];
		$carrier = ['metadata boxes not read', TPrivacyCategory::UnreadCarrier, 'a second copy, a block that does not read, or the segments of the JPEG the picture came from'];
		$jumbf = $this->findReadJumbf($judged);
		// A scrub tries again a box there was no room to write, and settles it at its end.
		$isScrubbed = is_array(self::$_passes[spl_object_id($this)] ?? null);
		foreach ($this->_boxes as $index => $box) {
			[$type, $opens, $refused] = $this->judgeBox($box, $judged);
			$isRepeat = isset($seen[$type]);
			$isCarrier = in_array($type, self::ReadOnceBoxes, true);
			$map = $type === self::GainMapBox ? $this->describeGainMap($box, $judged) : null;
			$kind = match (true) {
				!$opens, $refused !== null && !$isScrubbed => ['compressed boxes not opened', TPrivacyCategory::UnreadCarrier, (string) $refused],
				$box->getType() === self::BrotliBox && in_array($type, self::PlainBoxes, true) => $unknown,
				$type === self::JpegReconstructionBox,
				$isCarrier && $isRepeat && !isset($further[$index]),
				$type === self::ExifBox && !$isRepeat && !$isExifRead => $carrier,
				$type === self::JumbfBox && !isset($jumbf[spl_object_id($box)]) => [$carrier[0], $carrier[1], 'a JUMBF box of more boxes than the part ceiling leaves the file room for'],
				in_array($type, ['free', 'skip'], true) => trim((string) $this->openBox($box, $judged)[1], "\0") === ''
					? null
					: ['padding that holds data', TPrivacyCategory::UnknownBlock, 'bytes left where free space is declared'],
				$map !== null && $this->_removeGainMap => [self::GainMap, TPrivacyCategory::UnreadCarrier, $map],
				$isRepeat && in_array($type, self::OnceBoxes, true),
				$type === self::LevelBox && strlen($box->getPayload()) !== 1,
				$type === self::GainMapBox && $map === null,
				in_array($type, self::CodestreamBoxes, true) && !isset($codestream[spl_object_id($box)]),
				!$isCarrier && !in_array($type, self::KnownBoxes, true) => $unknown,
				default => null,
			};
			if ($kind !== null) {
				$unread[$index] = $kind;
			}
			if ($opens && $kind !== $unknown) {
				$seen[$type] = true;
			}
		}
		return $unread;
	}
}
