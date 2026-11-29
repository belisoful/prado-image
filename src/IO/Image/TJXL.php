<?php

/**
 * TJXL class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/pradosoft/prado
 * @license https://github.com/pradosoft/prado/blob/master/LICENSE
 */

namespace Prado\IO\Image;

use Prado\Exceptions\TIOException;
use Prado\IO\Image\BMFF\TBMFFBox;
use Prado\IO\Image\Meta\TEXIF;
use Prado\IO\Image\Meta\TIPTC;
use Prado\IO\Image\Meta\TXMP;
use Prado\IO\Image\Meta\JUMBF\TJUMBFBox;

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
 * {@see getCanOpenBrotli()} tells whether compressed boxes are opened here, and
 * {@see getUnreadData()} says of each one that was not why it was not.
 *
 * The pixel dimensions come from the codestream's bit-packed `SizeHeader`, read by
 * {@see TJXLSizeHeader}; {@see getCodestream()} assembles it from `jxlc`, or from the `jxlp`
 * parts in index order, or from the bare file itself.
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

	/** The box holding what is needed to reconstruct an original JPEG bit-for-bit. */
	public const JpegReconstructionBox = 'jbrd';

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

	/** The JUMBF box. */
	public const JumbfBox = 'jumb';

	/** The boxes that carry the codestream; new metadata is placed before the first of them. */
	public const CodestreamBoxes = [self::CodestreamBox, self::PartialCodestreamBox];

	/** @var string[] The boxes read as carriers, the first of each. */
	public const ReadOnceBoxes = [self::ExifBox, self::XmlBox];

	/**
	 * @var string[] The boxes this class knows besides those: the signature and file
	 *   type, the level, the codestream and its index, JUMBF, and free space.
	 */
	public const KnownBoxes = [
		self::SignatureBoxType, self::FileTypeBox, self::LevelBox, self::CodestreamBox, self::PartialCodestreamBox,
		self::FrameIndexBox, self::JumbfBox, 'free', 'skip',
	];

	/** @var array<int, TBMFFBox> The boxes of a container file, in file order. */
	private array $_boxes = [];

	/** @var string Trailing bytes that are not a whole box, kept for a faithful rewrite. */
	private string $_remainder = '';

	/** @var bool Whether the file is a bare codestream rather than a container. */
	private bool $_isBareCodestream = false;

	/** @var string The bare codestream bytes, while the file is one. */
	private string $_codestream = '';

	/**
	 * @var ?array{0: array<int, array{0: TBMFFBox, 1: string}>, 1: int|string, 2: array<int, array{0: bool, 1: ?string}>}
	 *   What was found of the compressed boxes: each with the bytes it was judged from, the
	 *   ceiling they were judged within or why none is opened, and of each box, by its
	 *   object id, whether it opens and why not.  Found again when a box, its bytes or the
	 *   ceiling is no longer what it was.
	 */
	private ?array $_judged = null;

	/**
	 * @var ?array{0: TBMFFBox, 1: string} The one compressed box whose payload is held
	 *   opened, and that payload.  One at a time: a file of twenty, each a few bytes that
	 *   open to the ceiling, was otherwise twenty times the ceiling held.
	 */
	private ?array $_openedLast = null;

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
	 * Replaces the boxes wholesale, which also makes the file a container.
	 * @param array<int, TBMFFBox> $value The boxes in file order.
	 */
	public function setBoxes(array $value): void
	{
		$this->_boxes = array_values($value);
		$this->_isBareCodestream = false;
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
	 * @return ?string The codestream, or null when the file carries none.
	 */
	public function getCodestream(): ?string
	{
		if ($this->_isBareCodestream) {
			return $this->_codestream;
		}
		$whole = $this->getBox(self::CodestreamBox);
		if ($whole !== null) {
			return $whole->getPayload();
		}
		$parts = [];
		foreach ($this->_boxes as $box) {
			if ($box->getType() !== self::PartialCodestreamBox || strlen($box->getPayload()) < self::PartialCodestreamIndexLength) {
				continue;
			}
			$index = (int) unpack('N', substr($box->getPayload(), 0, self::PartialCodestreamIndexLength))[1];
			$parts[$index & ~self::PartialCodestreamLastFlag] = substr($box->getPayload(), self::PartialCodestreamIndexLength);
		}
		if ($parts === []) {
			return null;
		}
		ksort($parts);
		return implode('', $parts);
	}

	/**
	 * Returns the codestream's size header, which is where a JPEG XL states its dimensions.
	 * @return ?TJXLSizeHeader The size header, or null when there is no readable codestream.
	 */
	public function getSizeHeader(): ?TJXLSizeHeader
	{
		$codestream = $this->getCodestream();
		return $codestream === null ? null : static::SizeHeaderClass::fromCodestream($codestream);
	}

	/**
	 * Indicates whether a Brotli-compressed `brob` box stands for a type.  A caller that
	 * gets null from {@see getXMP()} or {@see getEXIF()} can tell "absent" from "present
	 * and not opened" with this: the `brotli` extension is not loaded, or the box holds
	 * more than the {@see TPNG::getMaxInflatedSize() inflation ceiling} allows, or it
	 * is not a Brotli stream.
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
	 * @param string $data The Brotli stream.
	 * @param int $ceiling The most it may hold, in bytes.
	 * @return array{0: ?string, 1: ?string} What the stream holds, and null; or null, and
	 *   why it was not read: {@see BrotliOverCeiling} or {@see BrotliNotAStream}.
	 */
	protected function inflateBrotli(string $data, int $ceiling): array
	{
		if (strlen($data) > $ceiling) {
			return [null, self::BrotliOverCeiling];
		}
		[$begin, $add, $whole] = static::BrotliFunctions;
		$stream = $begin();
		if ($stream === false) {
			return [null, self::BrotliNotAStream];
		}
		$length = 0;
		for ($i = 0, $count = strlen($data); $i < $count; $i++) {
			$piece = @$add($stream, $data[$i]);
			if ($piece === false) {
				return [null, self::BrotliNotAStream];
			}
			if (($length += strlen($piece)) > $ceiling) {
				return [null, self::BrotliOverCeiling];
			}
		}
		$plain = @$whole($data);
		return $plain === false ? [null, self::BrotliNotAStream] : [$plain, null];
	}

	/**
	 * Finds which of the file's compressed boxes open, all of them at once and in the
	 * order of the file, within one ceiling for all of them together: what one box opens
	 * to is taken from what the next may, so that a file of many, each a few bytes that
	 * open to the ceiling, is not read to that many times the ceiling.  What is found is
	 * kept until a box, its bytes or the ceiling changes.
	 * @return array<int, array{0: bool, 1: ?string}> For each compressed box, by its object
	 *   id: whether it opens, and why not, one of the `Brotli*` reasons.
	 */
	protected function judgeBoxes(): array
	{
		$within = $this->getBrotliRefusal() ?? static::PngClass::getMaxInflatedSize();
		$compressed = [];
		foreach ($this->_boxes as $box) {
			if ($box->getType() === self::BrotliBox) {
				$compressed[] = [$box, $box->getPayload()];
			}
		}
		if ($this->_judged !== null && $this->_judged[0] === $compressed && $this->_judged[1] === $within) {
			return $this->_judged[2];
		}
		$found = [];
		$left = $within;
		$this->_openedLast = null;
		foreach ($compressed as [$box, $payload]) {
			if (is_string($left)) {
				$read = [null, $left];
			} elseif (strlen($payload) < 4) {
				$read = [null, self::BrotliNotAStream];
			} else {
				$read = $this->inflateBrotli(substr($payload, 4), $left);
			}
			if ($read[0] !== null) {
				$left -= strlen($read[0]);
				$this->_openedLast = [$box, $read[0]];
			}
			$found[spl_object_id($box)] = [$read[0] !== null, $read[1]];
		}
		$this->_judged = [$compressed, $within, $found];
		return $found;
	}

	/**
	 * Tells what a box is and whether it can be read, without reading it: a box that is
	 * not compressed can, and a `brob` box when {@see judgeBoxes()} found that it opens.
	 * @param TBMFFBox $box A box of the file.
	 * @return array{0: string, 1: bool, 2: ?string} The type the box is or stands for,
	 *   whether it can be read, and why not, one of the `Brotli*` reasons.
	 */
	protected function judgeBox(TBMFFBox $box): array
	{
		if ($box->getType() !== self::BrotliBox) {
			return [$box->getType(), true, null];
		}
		return [$this->standsFor($box), ...$this->judgeBoxes()[spl_object_id($box)]];
	}

	/**
	 * Reads a box as the box it is or stands for: a `brob` box is opened, its first four
	 * bytes naming the type and the rest the compressed payload.  One opened payload is
	 * held at a time, so a box asked for after another is read again.
	 * @param TBMFFBox $box A box of the file.
	 * @return array{0: string, 1: ?string, 2: ?string} The type; the payload, null for a
	 *   compressed box that was not opened; and why it was not, one of the `Brotli*`
	 *   reasons, null for a box that was read.
	 */
	protected function openBox(TBMFFBox $box): array
	{
		if ($box->getType() !== self::BrotliBox) {
			return [$box->getType(), $box->getPayload(), null];
		}
		[$type, $opens, $refused] = $this->judgeBox($box);
		if (!$opens) {
			return [$type, null, $refused];
		}
		if ($this->_openedLast === null || $this->_openedLast[0] !== $box) {
			$this->_openedLast = [$box, (string) $this->inflateBrotli(substr($box->getPayload(), 4), (int) $this->_judged[1])[0]];
		}
		return [$type, $this->_openedLast[1], null];
	}

	/**
	 * Returns the payload of the first box of a type that can be read, compressed or not.
	 * Only a box of that type is opened.
	 * @param string $type The four-character box type.
	 * @return ?string The payload, or null when no box of the type can be read.
	 */
	protected function getMetaBox(string $type): ?string
	{
		foreach ($this->_boxes as $box) {
			if ($this->standsFor($box) !== $type) {
				continue;
			}
			$payload = $this->openBox($box)[1];
			if ($payload !== null) {
				return $payload;
			}
		}
		return null;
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
	 * Returns the parsed XMP packet.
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
	 * Sets (or removes, when null) the XMP packet.
	 * @param ?TXMP $xmp The XMP, or null to drop the box.
	 */
	public function setXMP(?TXMP $xmp): void
	{
		$this->setXmpText($xmp?->toPacketText());
	}

	/**
	 * Returns the EXIF metadata of the `Exif` box, compressed or not, stepping over the
	 * four-byte offset that precedes the TIFF header.
	 * @return ?TEXIF The EXIF, or null when absent or unparsable.
	 */
	public function getEXIF(): ?TEXIF
	{
		$payload = $this->getMetaBox(self::ExifBox);
		if ($payload === null || strlen($payload) < 4) {
			return null;
		}
		$tiff = substr($payload, 4 + (int) unpack('N', substr($payload, 0, 4))[1]);
		if ($tiff === '') {
			return null;
		}
		try {
			$exif = static::ExifClass::fromTiffString($tiff);
		} catch (TIOException $e) {
			return null;
		}
		$exif->setSignature('');
		$exif->setIsTiffFile(false);   // a block inside the file, whatever its first directory holds
		return $exif;
	}

	/**
	 * Sets (or removes, when null) the EXIF metadata, writing the bare TIFF block behind a
	 * zero offset — the form every writer uses.
	 * @param ?TEXIF $exif The EXIF, or null to drop the box.
	 */
	public function setEXIF(?TEXIF $exif): void
	{
		if ($exif !== null) {
			$exif->setSignature('');   // the box holds no segment signature
		}
		$this->setMetaBox(self::ExifBox, $exif === null ? null : pack('N', 0) . $exif->toBinary());
	}

	/**
	 * Returns the JUMBF boxes the file carries, each parsed from a `jumb` box, compressed
	 * or not.
	 * @return array<int, TJUMBFBox> The JUMBF boxes.
	 */
	public function getJumbfBoxes(): array
	{
		$boxes = [];
		foreach ($this->_boxes as $box) {
			$type = $this->standsFor($box);
			$payload = $type === self::JumbfBox ? $this->openBox($box)[1] : null;
			if ($payload === null) {
				continue;
			}
			$plain = $box->getType() === $type ? $box : new (static::BoxClass)($type, $payload);
			// A `jumb` box always re-reads as one JUMBF superbox, so this adds exactly one.
			foreach (static::JumbfBoxClass::parseBoxes($plain->toBinary()) as $jumbf) {
				$boxes[] = $jumbf;
			}
		}
		return $boxes;
	}

	/**
	 * Replaces the JUMBF boxes, writing one `jumb` box each.  An empty array drops them,
	 * the compressed ones too.
	 * @param array<int, TJUMBFBox> $boxes The JUMBF boxes.
	 */
	public function setJumbfBoxes(array $boxes): void
	{
		$this->toContainer();
		$kept = array_values(array_filter($this->_boxes, fn ($b) => $this->standsFor($b) !== self::JumbfBox));
		$at = $this->metaInsertIndex($kept);
		$fresh = [];
		foreach ($boxes as $jumbf) {
			foreach (static::BoxClass::parseBoxes($jumbf->toBinary()) as $parsed) {
				$fresh[] = $parsed;
			}
		}
		array_splice($kept, $at, 0, $fresh);
		$this->_boxes = $kept;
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
	 * does not decode.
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
	 * Writes the JXL to a target.
	 * @param mixed $target A writable {@see \Psr\Http\Message\StreamInterface} or PHP stream resource.
	 * @return int The number of bytes written.
	 */
	public function streamTo(mixed $target): int
	{
		return static::guardStream(function () use ($target): int {
			return $this->writeTo($target);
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
			return $this->_codestream;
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
		$this->readDimensions();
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
			new (static::BoxClass)(self::CodestreamBox, $this->_codestream),
		];
		$this->_isBareCodestream = false;
		$this->_codestream = '';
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
	 * compressed or not, so the file cannot hold two copies that disagree.
	 * @param string $type The four-character box type.
	 * @param ?string $payload The payload, or null to drop the box.
	 */
	protected function setMetaBox(string $type, ?string $payload): void
	{
		$this->toContainer();
		$boxes = [];
		$replaced = false;
		foreach ($this->_boxes as $box) {
			if ($this->standsFor($box) !== $type) {
				$boxes[] = $box;
				continue;
			}
			if ($payload !== null && !$replaced) {
				$boxes[] = new (static::BoxClass)($type, $payload);
				$replaced = true;
			}
		}
		if ($payload !== null && !$replaced) {
			array_splice($boxes, $this->metaInsertIndex($boxes), 0, [new (static::BoxClass)($type, $payload)]);
		}
		$this->_boxes = $boxes;
	}

	/**
	 * Reads the pixel dimensions from the codestream's size header, leaving them unknown when
	 * there is no codestream to read them from.
	 */
	protected function readDimensions(): void
	{
		$header = $this->getSizeHeader();
		if ($header !== null) {
			$this->setWidthDirect($header->getWidth());
			$this->setHeightDirect($header->getHeight());
		}
	}

	/**
	 * Finds what the container holds that this class does not read
	 * ({@see classifyUnreadBoxes()}).
	 * @return array<string, array{0: int, 1: string, 2: \Closure}> By name: the flag, what
	 *   it is and how much (for compressed boxes that were not opened, each reason one of
	 *   them was not), and a function that removes it.
	 */
	protected function findUnreadData(): array
	{
		$kinds = [];
		foreach ($this->classifyUnreadBoxes() as $index => [$name, $category, $what]) {
			$kinds[$name] ??= [$category, [], 0, 0];
			$kinds[$name][1][$what] = true;
			$kinds[$name][2]++;
			$kinds[$name][3] += strlen($this->_boxes[$index]->getPayload());
		}
		$found = [];
		foreach ($kinds as $name => [$category, $what, $count, $bytes]) {
			$found[$name] = [$category, self::describeUnread($count, 'box', $bytes, implode('; ', array_keys($what))), function () use ($name): void {
				$unread = array_filter($this->classifyUnreadBoxes(), static fn (array $kind): bool => $kind[0] === $name);
				$this->_boxes = array_values(array_diff_key($this->_boxes, $unread));
			}];
		}
		return $found;
	}

	/**
	 * Lists the copies of the Exif block and the XMP packet after the first of each that
	 * can be read.  A compressed one is given as what it opens to, and is written back as
	 * the plain box in its place.
	 * @return array<int, array{0: string, 1: \Closure|string, 2: \Closure}> The copies by the place
	 *   of each, as {@see TImageFile::findFurtherCopies()} gives them.
	 */
	protected function findFurtherCopies(): array
	{
		$copies = [];
		$seen = [];
		foreach ($this->_boxes as $index => $box) {
			[$type, $opens] = $this->judgeBox($box);
			if (!$opens || !in_array($type, self::ReadOnceBoxes, true)) {
				continue;
			}
			if (isset($seen[$type])) {
				$read = function () use ($box, $type): string {
					$payload = (string) $this->openBox($box)[1];
					// An Exif box opens with the four-byte offset of its TIFF header.
					$skip = $type === self::ExifBox ? 4 + (int) (unpack('N', str_pad(substr($payload, 0, 4), 4, "\0"))[1]) : 0;
					return substr($payload, $skip);
				};
				$copies[$index] = [$type === self::ExifBox ? 'Exif' : 'XMP', $read, function (string $bytes) use ($box, $type): void {
					$plain = new (static::BoxClass)($type, ($type === self::ExifBox ? pack('N', 0) : '') . $bytes);
					$this->_boxes = array_map(static fn (TBMFFBox $held): TBMFFBox => $held === $box ? $plain : $held, $this->_boxes);
				}];
			}
			$seen[$type] = true;
		}
		return $copies;
	}

	/**
	 * Says which boxes a scrub should know of.  A Brotli-compressed box that was not
	 * opened is a carrier this library did not read, named apart and with why it was not;
	 * and the JPEG reconstruction box holds the segments of the JPEG the picture was made
	 * from, its Exif, IPTC and comments among them: both are unread carriers, as is an
	 * `Exif` or `xml ` box after the first that does not read.  A compressed box that was opened is the box it stands for.  A box of
	 * any other type this class does not know is a block of unknown purpose.
	 * @return array<int, array{0: string, 1: int, 2: string}> By the box's place in the
	 *   file: the name of its kind, the {@see TPrivacyCategory::Unread} flag, and what it is.
	 */
	protected function classifyUnreadBoxes(): array
	{
		$unread = [];
		$seen = [];
		// The second copies that are read are cleaned by category, and are not unread.
		$further = $this->findReadCopies();
		foreach ($this->_boxes as $index => $box) {
			[$type, $opens, $refused] = $this->judgeBox($box);
			if (!$opens) {
				$unread[$index] = ['compressed boxes not opened', TPrivacyCategory::UnreadCarrier, (string) $refused];
			} elseif ($type === self::JpegReconstructionBox || (isset($seen[$type]) && !isset($further[$index]))) {
				$unread[$index] = ['metadata boxes not read', TPrivacyCategory::UnreadCarrier, 'a second copy, or the segments of the JPEG the picture came from'];
			} elseif (in_array($box->getType(), ['free', 'skip'], true) && trim($box->getPayload(), "\0") !== '') {
				$unread[$index] = ['padding that holds data', TPrivacyCategory::UnknownBlock, 'bytes left where free space is declared'];
			} elseif (!in_array($type, self::ReadOnceBoxes, true) && !in_array($type, self::KnownBoxes, true)) {
				$unread[$index] = ['boxes of unknown purpose', TPrivacyCategory::UnknownBlock, 'not a box this library knows'];
			}
			if ($opens && in_array($type, self::ReadOnceBoxes, true)) {
				$seen[$type] = true;
			}
		}
		return $unread;
	}
}
