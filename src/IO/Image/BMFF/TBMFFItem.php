<?php

/**
 * TBMFFItem class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/pradosoft/prado
 * @license https://github.com/pradosoft/prado/blob/master/LICENSE
 */

namespace Prado\IO\Image\BMFF;

use Prado\TComponent;

/**
 * TBMFFItem class.
 *
 * One item of an ISO base media file's `meta` box — the unit HEIF and AVIF store a picture,
 * an Exif block, or an XMP packet in.  An item is described in two places at once, and this
 * class is the join of them: `iinf`/`infe` gives it an {@see getId() id}, a
 * {@see getType() type} (`Exif`, `mime`, `hvc1`, …), a {@see getName() name} and, for a
 * `mime` item, a {@see getContentType() content type}; `iloc` says *where the bytes are*,
 * which is nowhere near the description.
 *
 * The location is what makes items awkward.  With `construction_method` 0 the extent offset
 * is an **absolute file offset**, usually into `mdat`; with 1 it is an offset within the
 * `idat` box.  This class records the extent as read, and — the part that matters for
 * writing — the byte positions of the offset and length fields inside `iloc`, so those two
 * numbers can be patched in place without `iloc` changing size and without anything in the
 * file moving.
 *
 * Only single-extent items are modelled: a split item reads its first extent and reports
 * {@see getIsWritable()} false, because rewriting one would mean re-laying-out the rest.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 */
class TBMFFItem extends TComponent
{
	/** The item type of an Exif block: a four-byte TIFF-header offset, then the TIFF. */
	public const ExifType = 'Exif';

	/** The item type of a MIME-typed item, whose content type says what it holds. */
	public const MimeType = 'mime';

	/**
	 * The item type of an item whose entry states none: an entry of version 0 or 1, which
	 * describes its item by a content type alone.
	 */
	public const UntypedType = '';

	/** The item type of an item typed by a URI. */
	public const UriType = 'uri ';

	/** The content type a `mime` item carrying an XMP packet declares. */
	public const XmpContentType = 'application/rdf+xml';

	/** The extent offset is an absolute file offset. */
	public const FileConstruction = 0;

	/** The extent offset is relative to the start of the `idat` box's payload. */
	public const IdatConstruction = 1;

	/**
	 * The largest base offset, extent offset or length an item may state and still be
	 * located: 2^60, an exbibyte.  `iloc` can spell these in eight bytes, so a file can state
	 * values whose sum is no longer an integer; nothing past this is a place in any file.
	 */
	public const MaxAddress = 0x1000000000000000;

	/** @var int The item id. */
	private int $_id;

	/** @var string The four-character item type. */
	private string $_type;

	/** @var string The item name. */
	private string $_name = '';

	/** @var string The declared content type of a `mime` item. */
	private string $_contentType = '';

	/** @var string The declared content encoding of a `mime` item: how its bytes are compressed. */
	private string $_contentEncoding = '';

	/** @var int How the extent offset is to be read; see {@see FileConstruction}. */
	private int $_constructionMethod = self::FileConstruction;

	/**
	 * @var int The item's base offset, which every extent offset is measured from.  Real
	 * writers differ: libheif puts the whole address here and leaves the extent offset zero,
	 * while others leave the base zero — so a rewrite must work relative to it either way.
	 */
	private int $_baseOffset = 0;

	/** @var int The resolved extent offset: the base offset plus the stored extent offset. */
	private int $_offset = 0;

	/** @var int The extent length. */
	private int $_length = 0;

	/** @var int The byte position of the base offset field within the `iloc` payload. */
	private int $_baseField = -1;

	/** @var int The width in bytes of the base offset field; zero when the table has none. */
	private int $_baseWidth = 0;

	/** @var int The byte position of the extent offset field within the `iloc` payload. */
	private int $_offsetField = -1;

	/** @var int The width in bytes of the extent offset field. */
	private int $_offsetWidth = 0;

	/** @var int The byte position of the extent length field within the `iloc` payload. */
	private int $_lengthField = -1;

	/** @var int The width in bytes of the extent length field. */
	private int $_lengthWidth = 0;

	/** @var bool Whether the item has exactly one extent, so it can be rewritten in place. */
	private bool $_isSingleExtent = false;

	/**
	 * @var array<int, array{0: int, 1: int, 2: int, 3: int}> The extents after the first,
	 *   for an item stored in more than one: each its resolved offset, its length, and the
	 *   byte positions of its offset and its length fields within the `iloc` payload.
	 */
	private array $_furtherExtents = [];

	/**
	 * @param int $id The item id.
	 * @param string $type The four-character item type.
	 */
	public function __construct(int $id, string $type)
	{
		$this->_id = $id;
		$this->_type = $type;
		parent::__construct();
	}

	/**
	 * Returns the item id, the number `iloc` and `ipma` refer to it by.
	 * @return int The item id.
	 */
	public function getId(): int
	{
		return $this->_id;
	}

	/**
	 * Returns the four-character item type.
	 * @return string The item type (e.g. `Exif`, `mime`, `hvc1`).
	 */
	public function getType(): string
	{
		return $this->_type;
	}

	/**
	 * Returns the item name from its `infe` entry.
	 * @return string The name, empty when unnamed.
	 */
	public function getName(): string
	{
		return $this->_name;
	}

	/**
	 * Sets the item name.
	 * @param string $value The name.
	 */
	public function setName(string $value): void
	{
		$this->_name = $value;
	}

	/**
	 * Returns the content type a `mime` item declares, which is how an XMP item is told
	 * apart from any other MIME payload.
	 * @return string The content type, empty for an item that is not a `mime` item.
	 */
	public function getContentType(): string
	{
		return $this->_contentType;
	}

	/**
	 * Sets the declared content type of a `mime` item.
	 * @param string $value The content type.
	 */
	public function setContentType(string $value): void
	{
		$this->_contentType = $value;
	}

	/**
	 * Returns the content encoding a `mime` item declares: empty for bytes that are stored
	 * as they are, else the name of what they were compressed with (`deflate`).
	 * @return string The content encoding, empty for an item that declares none.
	 */
	public function getContentEncoding(): string
	{
		return $this->_contentEncoding;
	}

	/**
	 * Sets the declared content encoding of a `mime` item.
	 * @param string $value The content encoding.
	 */
	public function setContentEncoding(string $value): void
	{
		$this->_contentEncoding = $value;
	}

	/**
	 * Indicates whether the item declares the RDF/XML content type, which is how an XMP
	 * packet is told from any other MIME payload: a `mime` item, or one whose entry is of
	 * the older versions that state a content type and no item type.
	 * @return bool Whether the item is typed as an XMP packet, encoded or not.
	 */
	public function getIsXmpTyped(): bool
	{
		return in_array($this->_type, [self::MimeType, self::UntypedType], true) && $this->_contentType === self::XmpContentType;
	}

	/**
	 * Indicates whether this is the XMP item: one {@see getIsXmpTyped() typed as a packet}
	 * whose bytes are stored as they are.  A packet that declares a content encoding is
	 * compressed, and is not read.
	 * @return bool Whether the item carries XMP that can be read.
	 */
	public function getIsXmp(): bool
	{
		return $this->getIsXmpTyped() && $this->_contentEncoding === '';
	}

	/**
	 * Returns how the extent offset is to be read.
	 * @return int The construction method; see {@see FileConstruction}.
	 */
	public function getConstructionMethod(): int
	{
		return $this->_constructionMethod;
	}

	/**
	 * Returns the item's base offset, which the stored extent offset is measured from.
	 * @return int The base offset.
	 */
	public function getBaseOffset(): int
	{
		return $this->_baseOffset;
	}

	/**
	 * Returns the resolved extent offset, which is an absolute file offset under
	 * {@see FileConstruction} and an offset into `idat` under {@see IdatConstruction}.
	 * @return int The extent offset.
	 */
	public function getOffset(): int
	{
		return $this->_offset;
	}

	/**
	 * Returns the extent length in bytes: of the first extent, for an item stored in more
	 * than one ({@see getExtents()}).
	 * @return int The extent length.
	 */
	public function getLength(): int
	{
		return $this->_length;
	}

	/**
	 * Returns how many bytes the item's extents hold together.  The lengths are numbers in
	 * the file, each up to {@see MaxAddress}, and a few of them together are more than an
	 * integer holds: the sum stops at the largest integer.
	 * @return int The length in bytes; that of its one extent for most items.
	 */
	public function getDataLength(): int
	{
		$total = 0;
		foreach ($this->getExtents() as [, $length]) {
			$total = $length > PHP_INT_MAX - $total ? PHP_INT_MAX : $total + $length;
		}
		return $total;
	}

	/**
	 * Returns where each extent of the item lies, in the order the item's bytes are read
	 * from them.
	 * @return array<int, array{0: int, 1: int}> For each extent: its resolved offset and
	 *   its length; none for an item with no recorded location.
	 */
	public function getExtents(): array
	{
		if ($this->_offsetField < 0) {
			return [];
		}
		return [[$this->_offset, $this->_length], ...array_map(static fn (array $extent): array => [$extent[0], $extent[1]], $this->_furtherExtents)];
	}

	/**
	 * Records the extents of an item stored in more than one, after the first, which
	 * {@see setLocation()} records: an item is read from all of them in turn, and written
	 * back to all of them.
	 * @param array<int, array{0: int, 1: int, 2: int, 3: int}> $extents For each extent
	 *   after the first: its resolved offset (the base plus the stored offset), its length,
	 *   and the byte positions of its offset and its length fields within the `iloc`
	 *   payload.
	 */
	public function setFurtherExtents(array $extents): void
	{
		$this->_furtherExtents = array_values($extents);
	}

	/**
	 * Records where the item's bytes are and where `iloc` says so, so the two numbers can
	 * later be patched in place.
	 * @param int $constructionMethod How the offset is to be read.
	 * @param int $baseOffset The item's base offset, which the extent offset is measured from.
	 * @param int $baseField The byte position of the base offset field within the `iloc` payload.
	 * @param int $baseWidth The width in bytes of the base offset field; zero when there is none.
	 * @param int $offset The resolved extent offset (the base plus the stored offset).
	 * @param int $length The extent length.
	 * @param int $offsetField The byte position of the offset field within the `iloc` payload.
	 * @param int $offsetWidth The width in bytes of the offset field.
	 * @param int $lengthField The byte position of the length field within the `iloc` payload.
	 * @param int $lengthWidth The width in bytes of the length field.
	 * @param bool $isSingleExtent Whether the item has exactly one extent.
	 */
	public function setLocation(
		int $constructionMethod,
		int $baseOffset,
		int $baseField,
		int $baseWidth,
		int $offset,
		int $length,
		int $offsetField,
		int $offsetWidth,
		int $lengthField,
		int $lengthWidth,
		bool $isSingleExtent,
	): void {
		$this->_constructionMethod = $constructionMethod;
		$this->_baseOffset = $baseOffset;
		$this->_baseField = $baseField;
		$this->_baseWidth = $baseWidth;
		$this->_offset = $offset;
		$this->_length = $length;
		$this->_offsetField = $offsetField;
		$this->_offsetWidth = $offsetWidth;
		$this->_lengthField = $lengthField;
		$this->_lengthWidth = $lengthWidth;
		$this->_isSingleExtent = $isSingleExtent;
	}

	/**
	 * Sets how many bytes the item's one extent holds where its table does not say, stating
	 * a length of none: what it lies in goes on from there ({@see TBMFF}).
	 * @param int $value The length.
	 */
	public function setLength(int $value): void
	{
		$this->_length = $value;
	}

	/**
	 * Indicates whether a base offset, an extent offset and a length name a place a file
	 * could hold: none negative — which is how an eight-byte field with its top bit set
	 * reads — and none past {@see MaxAddress}, so that adding them, or moving the result,
	 * stays within an integer.
	 * @param int $base The base offset.
	 * @param int $offset The extent offset, measured from the base.
	 * @param int $length The extent length.
	 * @return bool Whether the three can be recorded as a location.
	 */
	public static function isLocatable(int $base, int $offset, int $length): bool
	{
		return min($base, $offset, $length) >= 0 && max($base, $offset, $length) <= self::MaxAddress;
	}

	/**
	 * Returns the byte position of the extent offset field within the `iloc` payload, which
	 * tells this item's extent from every other in the table.
	 * @return int The position, or -1 when the item has no recorded location.
	 */
	public function getOffsetField(): int
	{
		return $this->_offsetField;
	}

	/**
	 * Indicates whether the item's bytes can be replaced by patching `iloc` in place: it
	 * must have its extents recorded -- one, or each of several -- located by absolute file
	 * offsets, in fields wide enough to be worth writing into.
	 * @param bool $isMoved Whether the item is to be stored in the file from then on
	 *   ({@see moveIntoFile()}), wherever it is stored now.
	 * @return bool Whether the item is writable in place.
	 */
	public function getIsWritable(bool $isMoved = false): bool
	{
		return $this->hasExtents()
			&& ($isMoved || $this->_constructionMethod === self::FileConstruction)
			&& $this->_offsetField >= 0
			&& $this->_offsetWidth > 0
			&& $this->_lengthWidth > 0;
	}

	/**
	 * Indicates whether every extent of the item is recorded: it has one, or the ones after
	 * the first were recorded beside it ({@see setFurtherExtents()}).
	 * @return bool Whether they are.
	 */
	private function hasExtents(): bool
	{
		return $this->_isSingleExtent || $this->_furtherExtents !== [];
	}

	/**
	 * Indicates whether an offset and a length still fit the fields `iloc` stored them in.
	 * Rewriting must not widen a field, because that would resize `iloc` and move the file.
	 * @param int $offset The new extent offset.
	 * @param int $length The new extent length.
	 * @return bool Whether both fit.
	 */
	public function fits(int $offset, int $length): bool
	{
		return $offset >= $this->_baseOffset
			&& $this->fitsField($offset - $this->_baseOffset, $this->_offsetWidth)
			&& $this->fitsField($length, $this->_lengthWidth);
	}

	/**
	 * Indicates whether offsets and lengths for each of the item's extents fit the fields
	 * `iloc` stored them in ({@see fits()}).
	 * @param array<int, array{0: int, 1: int}> $extents For each extent, in order: the new
	 *   absolute offset and the new length.
	 * @return bool Whether all fit, and there is one for each extent.
	 */
	public function fitsExtents(array $extents): bool
	{
		if (count($extents) !== count($this->getExtents())) {
			return false;
		}
		foreach ($extents as [$offset, $length]) {
			if (!$this->fits($offset, $length)) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Rewrites the offset and the length of each of the item's extents inside an `iloc`
	 * payload, changing its bytes where they lie and leaving every other byte -- and so
	 * the payload's length -- untouched.
	 * @param string &$iloc The `iloc` payload, patched in place.
	 * @param array<int, array{0: int, 1: int}> $extents For each extent, in order: the new
	 *   absolute offset and the new length ({@see fitsExtents()}).
	 */
	public function writeExtentsInto(string &$iloc, array $extents): void
	{
		$fields = [];
		foreach (array_keys($this->getExtents()) as $e) {
			[$offset, $length] = $extents[$e];
			[$offsetField, $lengthField] = $e === 0 ? [$this->_offsetField, $this->_lengthField] : array_slice($this->_furtherExtents[$e - 1], 2);
			$fields[] = [$this->packField($offset - $this->_baseOffset, $this->_offsetWidth), $offsetField];
			$fields[] = [$this->packField($length, $this->_lengthWidth), $lengthField];
			if ($e === 0) {
				[$this->_offset, $this->_length] = [$offset, $length];
			} else {
				[$this->_furtherExtents[$e - 1][0], $this->_furtherExtents[$e - 1][1]] = [$offset, $length];
			}
		}
		foreach ($fields as [$packed, $field]) {
			for ($i = 0; $i < strlen($packed); $i++) {
				$iloc[$field + $i] = $packed[$i];
			}
		}
	}

	/**
	 * Reads the number of the data reference an item stored by its place in the file has:
	 * the two bytes ahead of its base offset, which say by which entry of the data
	 * references the file it lies in is found.
	 * @param string $iloc The `iloc` payload.
	 * @return int The number; 0 for this file, and for an item that is stored another way or
	 *   has no location.
	 */
	public function readDataReference(string $iloc): int
	{
		$at = $this->_baseField - 2;
		$isPlaced = $this->_constructionMethod === self::FileConstruction && $at > 0;
		return $isPlaced ? (int) unpack('n', str_pad(substr($iloc, $at, 2), 2, "\0"))[1] : 0;
	}

	/**
	 * Writes that an item stored in the item data box is stored in the file, changing the
	 * byte that says so where it lies: the low four bits of the two bytes ahead of the
	 * data reference index and the base offset, which only a table that can say either
	 * holds.  Where in the file it is stored is for {@see writeExtentsInto()} to write.
	 * @param string &$iloc The `iloc` payload, patched in place.
	 */
	public function moveIntoFile(string &$iloc): void
	{
		$at = $this->_baseField - 3;
		$iloc[$at] = chr(ord($iloc[$at]) & 0xF0);
		$this->_constructionMethod = self::FileConstruction;
	}

	/**
	 * Rewrites the item's extent offset and length inside an `iloc` payload, leaving every
	 * other byte — and so the payload's length — untouched.
	 * The value written is measured from the item's base offset, so a file whose writer put
	 * the address in the base and left the extent zero is rewritten correctly.
	 * @param string $iloc The `iloc` payload.
	 * @param int $offset The new absolute extent offset.
	 * @param int $length The new extent length.
	 * @return string The patched payload, the same length as the one given.
	 */
	public function writeLocation(string $iloc, int $offset, int $length): string
	{
		$this->writeLocationInto($iloc, $offset, $length);
		return $iloc;
	}

	/**
	 * Does what {@see writeLocation()} does to a payload that is the caller's own, changing
	 * its bytes where they lie.  Many items are then repointed at the cost of their own
	 * fields, where a copy of the table for each costs the square of their number.  An item
	 * stored in more than one extent is then stored in the first, and the others are
	 * written as holding nothing, which is how {@see TBMFF} empties an item.
	 * @param string &$iloc The `iloc` payload, patched in place.
	 * @param int $offset The new absolute extent offset.
	 * @param int $length The new extent length.
	 */
	public function writeLocationInto(string &$iloc, int $offset, int $length): void
	{
		// An item stored in more than one extent is then stored in the first: the others
		// keep their offsets and are written as holding nothing.
		$this->writeExtentsInto($iloc, [[$offset, $length], ...array_map(static fn (array $extent): array => [$extent[0], 0], $this->_furtherExtents)]);
	}

	/**
	 * Indicates whether the item's bytes can be moved by a delta: the field that carries the
	 * address has to be able to hold the result.
	 * @param int $delta The number of bytes the data moves by.
	 * @return bool Whether the move can be recorded.
	 */
	public function canShift(int $delta): bool
	{
		if (!$this->getIsWritable()) {
			return false;
		}
		[$current, $width] = $this->addressField();
		foreach ($this->_baseWidth > 0 ? [] : $this->_furtherExtents as [$offset]) {
			// With no base offset, each extent carries its own address.
			$current = max($current, $offset - $this->_baseOffset);
		}
		return $this->fitsField($current + $delta, $width);
	}

	/**
	 * Moves the item's recorded location by a delta, adding it to whichever field carries the
	 * address.  Writers differ over that — libheif puts the whole address in the base offset
	 * and leaves the extent zero — so the base is adjusted when the table has one and the
	 * offset of each extent only when it does not.
	 * @param string $iloc The `iloc` payload.
	 * @param int $delta The number of bytes the data moves by.
	 * @return string The patched payload, the same length as the one given.
	 */
	public function shift(string $iloc, int $delta): string
	{
		$this->shiftInto($iloc, $delta);
		return $iloc;
	}

	/**
	 * Does what {@see shift()} does to a payload that is the caller's own, changing its
	 * bytes where they lie: many items are then moved at the cost of their own fields,
	 * where a copy of the table for each costs the square of their number.
	 * @param string &$iloc The `iloc` payload, patched in place.
	 * @param int $delta The number of bytes the data moves by.
	 */
	public function shiftInto(string &$iloc, int $delta): void
	{
		[$current, $width] = $this->addressField();
		$position = $this->_baseWidth > 0 ? $this->_baseField : $this->_offsetField;
		$packed = $this->packField($current + $delta, $width);
		for ($i = 0; $i < $width; $i++) {
			$iloc[$position + $i] = $packed[$i];
		}
		foreach ($this->_furtherExtents as $e => [$offset, , $offsetField]) {
			if ($this->_baseWidth === 0) {
				$packed = $this->packField($offset - $this->_baseOffset + $delta, $width);
				for ($i = 0; $i < $width; $i++) {
					$iloc[$offsetField + $i] = $packed[$i];
				}
			}
			$this->_furtherExtents[$e][0] += $delta;
		}
		if ($this->_baseWidth > 0) {
			$this->_baseOffset += $delta;
		}
		$this->_offset += $delta;
	}

	/**
	 * Returns the stored value and width of the field that carries the item's address.
	 * @return array{0: int, 1: int} The value and its field width.
	 */
	private function addressField(): array
	{
		return $this->_baseWidth > 0
			? [$this->_baseOffset, $this->_baseWidth]
			: [$this->_offset - $this->_baseOffset, $this->_offsetWidth];
	}

	/**
	 * Indicates whether a value fits a big-endian field of a width.
	 * @param int $value The value.
	 * @param int $width The field width in bytes.
	 * @return bool Whether it fits.
	 */
	private function fitsField(int $value, int $width): bool
	{
		return $value >= 0 && ($width >= 8 || $value < (1 << ($width * 8)));
	}

	/**
	 * Packs a value big-endian into a field of a width.
	 * @param int $value The value.
	 * @param int $width The field width in bytes.
	 * @return string The packed bytes.
	 */
	private function packField(int $value, int $width): string
	{
		$bytes = '';
		for ($i = $width - 1; $i >= 0; $i--) {
			$bytes .= chr(($value >> ($i * 8)) & 0xFF);
		}
		return $bytes;
	}
}
