<?php

/**
 * TTIFFTag class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/pradosoft/prado
 * @license https://github.com/pradosoft/prado/blob/master/LICENSE
 */

namespace Prado\IO\Image\TIFF;

use Prado\IO\Image\TImageFile;
use Prado\TComponent;

/**
 * TTIFFTag class.
 *
 * One IFD field: the numeric {@see getId() id}, the {@see getType() TIFF data type},
 * and the {@see getValues() value set} ({@see TTIFFDataType}'s representation — an
 * array, or a byte string for Ascii/Undefined).  {@see getValue()} unwraps a
 * single-element set to its scalar, and {@see getRational()} answers a rational
 * element as a float.
 *
 * A tag whose value is itself an IFD (the EXIF, GPS, and Interoperability sub-IFD
 * pointers) carries the parsed child as {@see getSubIfd()}; the pointer value is then
 * recomputed on compose.  A tag read from a file remembers its original value-area
 * {@see getOffset() offset}; setting {@see setPreserveOffset()} asks the writer to
 * keep the value at that exact offset (the makernote safeguard — internal makernote
 * pointers stay valid across a rewrite).
 *
 * @author Brad Anderson <belisoful@icloud.com>
 */
class TTIFFTag extends TComponent
{
	/** @var int The tag id. */
	private int $_id;

	/** @var int The {@see TTIFFDataType} of the value set. */
	private int $_type;

	/** @var array|string The value set (a byte string for Ascii/Undefined and for a long field of bytes). */
	private array|string $_values;

	/** @var TTIFFIfd[] The parsed child IFDs of a sub-IFD pointer tag: one, or as many as a SubIFDs field points at. */
	private array $_subIfds = [];

	/** @var ?int The value-area offset the tag was read from, when out-of-line. */
	private ?int $_offset = null;

	/** @var bool Whether the writer must keep the value at its original offset. */
	private bool $_preserveOffset = false;

	/** @var null|array<int, \Prado\IO\Image\TSourceRange|string> The captured data blocks of an offsets tag (strips/tiles), or null. */
	private ?array $_externalData = null;

	/**
	 * Constructs a tag.
	 * @param int $id The tag id.
	 * @param int $type The {@see TTIFFDataType}.
	 * @param array|string $values The value set.
	 */
	public function __construct(int $id, int $type, array|string $values = [])
	{
		TTIFFDataType::assertValues($type, $values);
		$this->_id = $id;
		$this->_type = $type;
		$this->_values = TTIFFDataType::normalize($type, $values);
		parent::__construct();
	}

	/**
	 * Returns the tag id.
	 * @return int The tag id.
	 */
	public function getId(): int
	{
		return $this->_id;
	}

	/**
	 * Returns the TIFF data type.
	 * @return int A {@see TTIFFDataType} constant.
	 */
	public function getType(): int
	{
		return $this->_type;
	}

	/**
	 * Sets the TIFF data type.
	 * @param int $value A {@see TTIFFDataType} constant.
	 */
	public function setType(int $value): void
	{
		TTIFFDataType::assertValues($value, $this->_values);
		$this->_type = $value;
		$this->_values = TTIFFDataType::normalize($value, $this->_values);
	}

	/**
	 * Returns the value set.  A field of the BYTE or SBYTE type with more values than
	 * {@see TTIFFDataType::MaxUnpackedBytes} is held as its bytes, like one of a string
	 * type; {@see getIntegers()} and {@see getBytes()} answer the same for either form.
	 * @return array|string The values (a byte string for Ascii/Undefined, and for a long
	 *   field of bytes).
	 */
	public function getValues(): array|string
	{
		return $this->_values;
	}

	/**
	 * Sets the value set.  A field of bytes is held in the form its length calls for
	 * ({@see TTIFFDataType::normalize()}), whichever it is given in.
	 * @param array|string $values The values (a byte string for Ascii/Undefined, and for a
	 *   long field of bytes).
	 */
	public function setValues(array|string $values): void
	{
		TTIFFDataType::assertValues($this->_type, $values);
		$this->_values = TTIFFDataType::normalize($this->_type, $values);
	}

	/**
	 * Returns the values as whole numbers, whatever the field was stored as: the values
	 * of an integer type, the bytes of a string type, and nothing for a type whose values
	 * are not whole numbers.  A file may store any tag in any type, so a reader that
	 * shifts, masks or looks up what it is given asks for them this way: a rational or a
	 * float where it expected a number is then an empty list, not an error.  So is a field
	 * held as bytes that is too long to be numbers: each takes the memory of sixteen bytes
	 * and more, which is counted against the {@see TImageFile::getMaxParts() part ceiling}
	 * as it is for the fields that are held as numbers.
	 * @return int[] The values.
	 */
	public function getIntegers(): array
	{
		if (is_string($this->_values)) {
			if (!TImageFile::allowsPartCount(intdiv(strlen($this->_values) * TTIFFDataType::UnpackedValueSize, TImageFile::BudgetBytesPerPart))) {
				return [];
			}
			// A run at a time, into the one list: all of them at once come back under keys
			// of their own, which was the numbers held three times over while they were read.
			$integers = [];
			for ($at = 0, $length = strlen($this->_values); $at < $length; $at += 4096) {
				array_push($integers, ...unpack('C*', substr($this->_values, $at, 4096)));
			}
			return $this->_type === TTIFFDataType::SByte
				? array_map(static fn (int $value): int => $value > 0x7F ? $value - 0x100 : $value, $integers)
				: $integers;
		}
		return TTIFFDataType::isInteger($this->_type) ? array_values($this->_values) : [];
	}

	/**
	 * Returns the values as bytes, one to a value: a string type's own bytes, and the low
	 * byte of each value of an integer type, which is how a tag of bytes stored as BYTE
	 * reads.  A type whose values are not whole numbers gives no bytes.
	 * @return string The bytes.
	 */
	public function getBytes(): string
	{
		if (is_string($this->_values)) {
			return $this->_values;
		}
		// A run at a time: all of them at once are as many arguments, and a character
		// for each in an array of its own was the values held three times over.
		$integers = $this->getIntegers();
		$bytes = '';
		for ($at = 0, $count = count($integers); $at < $count; $at += 4096) {
			$bytes .= pack('C*', ...array_slice($integers, $at, 4096));
		}
		return $bytes;
	}

	/**
	 * Returns the element count of the value set.
	 * @return int The element count.
	 */
	public function getCount(): int
	{
		return TTIFFDataType::countOf($this->_type, $this->_values);
	}

	/**
	 * Returns the single value of a one-element set, the trimmed string of an Ascii
	 * tag, or the whole value set.
	 * @return mixed The convenient scalar form, or the full set.
	 */
	public function getValue(): mixed
	{
		if ($this->_type === TTIFFDataType::Ascii || $this->_type === TTIFFDataType::Utf8) {
			return rtrim((string) $this->_values, "\0");
		}
		if (is_array($this->_values) && count($this->_values) === 1) {
			return $this->_values[0];
		}
		return $this->_values;
	}

	/**
	 * Returns a rational element as a float.
	 * @param int $index The element index. Default 0.
	 * @return ?float The quotient, or null when not rational or dividing by zero.
	 */
	public function getRational(int $index = 0): ?float
	{
		if (($this->_type !== TTIFFDataType::URational && $this->_type !== TTIFFDataType::SRational)
			|| !isset($this->_values[$index]) || !$this->_values[$index][1]) {
			return null;
		}
		return $this->_values[$index][0] / $this->_values[$index][1];
	}

	/**
	 * Returns the parsed child IFD of a sub-IFD pointer tag: the first, where the tag
	 * points at several.
	 * @return ?TTIFFIfd The child IFD, or null.
	 */
	public function getSubIfd(): ?TTIFFIfd
	{
		return $this->_subIfds[0] ?? null;
	}

	/**
	 * Sets (or clears, when null) the parsed child IFD.
	 * @param ?TTIFFIfd $value The child IFD, or null.
	 */
	public function setSubIfd(?TTIFFIfd $value): void
	{
		$this->_subIfds = $value === null ? [] : [$value];
	}

	/**
	 * Returns every child IFD the tag points at.  The Exif, GPS and Interoperability
	 * pointers have one; the SubIFDs field has one for each offset it holds, which is
	 * where a file keeps the full picture under a preview, or the levels of a pyramid.
	 * @return TTIFFIfd[] The child IFDs, in the order of the offsets.
	 */
	public function getSubIfds(): array
	{
		return $this->_subIfds;
	}

	/**
	 * Sets the child IFDs the tag points at.  The offsets are worked out when the file is
	 * written, one for each.
	 * @param TTIFFIfd[] $value The child IFDs; none makes the tag a plain value again.
	 */
	public function setSubIfds(array $value): void
	{
		$this->_subIfds = array_values($value);
	}

	/**
	 * Returns the value-area offset the tag was read from.
	 * @return ?int The original offset, or null when inline or synthesized.
	 */
	public function getOffset(): ?int
	{
		return $this->_offset;
	}

	/**
	 * Sets the value-area offset the tag was read from.
	 * @param ?int $value The original offset, or null.
	 */
	public function setOffset(?int $value): void
	{
		$this->_offset = $value;
	}

	/**
	 * Indicates whether the writer must keep the value at its original offset.
	 * @return bool Whether the offset is preserved on compose.
	 */
	public function getPreserveOffset(): bool
	{
		return $this->_preserveOffset;
	}

	/**
	 * Sets whether the writer must keep the value at its original offset, so data with
	 * internal absolute pointers (a makernote) stays valid across a rewrite.
	 * @param bool $value Whether to preserve the offset.
	 */
	public function setPreserveOffset(bool $value): void
	{
		$this->_preserveOffset = $value;
	}

	/**
	 * Returns the captured external data blocks of an offsets tag: the strip or tile
	 * bytes each value element points at.  The writer re-emits the blocks and rewrites
	 * the offsets (and the paired byte-counts tag) accordingly.
	 * @return null|array<int, \Prado\IO\Image\TSourceRange|string> The data blocks, or null when the tag carries none.
	 */
	public function getExternalData(): ?array
	{
		return $this->_externalData;
	}

	/**
	 * Sets (or clears, when null) the external data blocks of an offsets tag.
	 * @param null|array<int, \Prado\IO\Image\TSourceRange|string> $blocks The data blocks, one per value element, or null.
	 */
	public function setExternalData(?array $blocks): void
	{
		$this->_externalData = $blocks;
	}
}
