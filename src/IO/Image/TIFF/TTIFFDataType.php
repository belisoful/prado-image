<?php

/**
 * TTIFFDataType class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/pradosoft/prado
 * @license https://github.com/pradosoft/prado/blob/master/LICENSE
 */

namespace Prado\IO\Image\TIFF;

use Prado\Exceptions\TInvalidDataValueException;
use Prado\TEnumerable;

/**
 * TTIFFDataType class.
 *
 * Enumerates the twelve TIFF 6.0 field data types — including the Float (11) and
 * Double (12) types — plus the EXIF 3.0 {@see Utf8} string type (129), and packs or
 * unpacks each of them in either byte order.  A value set is an array: integers for
 * the integer types, floats for Float/Double, and two-element
 * `[numerator, denominator]` arrays for the rational types; the Ascii, Undefined, and
 * Utf8 types carry a byte string instead.
 *
 * {@see getSize()} answers the per-element byte size, {@see pack()} encodes a value set,
 * and {@see unpack()} decodes one.  Signed types are converted through two's complement,
 * so the full negative range round-trips in both byte orders.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 */
class TTIFFDataType extends TEnumerable
{
	public const UByte = 1;
	public const Ascii = 2;
	public const UShort = 3;
	public const ULong = 4;
	public const URational = 5;
	public const SByte = 6;
	public const Undefined = 7;
	public const SShort = 8;
	public const SLong = 9;
	public const SRational = 10;
	public const Float = 11;
	public const Double = 12;

	/**
	 * The offset of a directory (TIFF Technical Note 1): a LONG by another name, which
	 * some writers give the SubIFDs field.
	 */
	public const Ifd = 13;

	/** The EXIF 3.0 UTF-8 string type (a NUL-terminated byte string, like Ascii). */
	public const Utf8 = 129;

	/** @var array<int, int> The per-element byte size of each data type. */
	public const Sizes = [
		self::UByte => 1,
		self::Ascii => 1,
		self::UShort => 2,
		self::ULong => 4,
		self::Ifd => 4,
		self::URational => 8,
		self::SByte => 1,
		self::Undefined => 1,
		self::SShort => 2,
		self::SLong => 4,
		self::SRational => 8,
		self::Float => 4,
		self::Double => 8,
		self::Utf8 => 1,
	];

	/**
	 * @var array<int, array{0: int, 1: int}> The least and the greatest number each type of
	 *   whole numbers holds: for a rational, each of its two numbers.
	 */
	public const Ranges = [
		self::UByte => [0, 0xFF],
		self::SByte => [-0x80, 0x7F],
		self::UShort => [0, 0xFFFF],
		self::SShort => [-0x8000, 0x7FFF],
		self::ULong => [0, 0xFFFFFFFF],
		self::Ifd => [0, 0xFFFFFFFF],
		self::SLong => [-0x80000000, 0x7FFFFFFF],
		self::URational => [0, 0xFFFFFFFF],
		self::SRational => [-0x80000000, 0x7FFFFFFF],
	];

	/**
	 * @var int The memory one unpacked number takes: an array slot, measured at 21 bytes a
	 *   value and counted as the 32 an array costs just after it has grown.
	 */
	public const UnpackedValueSize = 32;

	/**
	 * @var int The memory one unpacked rational takes — an array of two numbers inside
	 *   the array of values — measured at 216 bytes for the pair and 16 to 32 for its place
	 *   in the list, which is as much as it is ever held in: 232 to 266 bytes, on PHP 8.2
	 *   and 8.6.  Counted at 256, a file of rationals at its part allowance was read,
	 *   scrubbed and written back in 94 percent of the memory budget, where every other
	 *   kind of part leaves an eighth of it; counted at 320 it is 80 percent.
	 */
	public const UnpackedRationalSize = 320;

	/**
	 * @var int The most values of a byte type ({@see UByte}, {@see SByte}) that are held as
	 *   an array of numbers.  A field of more is held as its bytes, the way the string
	 *   types are: a number in an array takes sixteen times what a byte does and more,
	 *   whoever copies the array takes that again, and a field of bytes is as long as its
	 *   file lets it be -- an XMP packet, a color profile, megabytes of either.
	 */
	public const MaxUnpackedBytes = 1024;

	/**
	 * Returns the per-element byte size of a data type.
	 * @param int $type The data type.
	 * @throws TInvalidDataValueException When the type is not a TIFF data type.
	 * @return int The element size in bytes.
	 */
	public static function getSize(int $type): int
	{
		if (!isset(self::Sizes[$type])) {
			throw new TInvalidDataValueException('tiff_datatype_invalid', $type);
		}
		return self::Sizes[$type];
	}

	/**
	 * Returns what one value of a data type takes in memory once {@see unpack() unpacked}:
	 * nothing more than its bytes for a field {@see isHeldAsBytes() held as bytes}, which
	 * stays a string, and a slot of an array — or a whole array, for a rational — for the
	 * others.
	 * @param int $type The data type.
	 * @param int $count The number of values the field has. Default 1.
	 * @return int The bytes one unpacked value takes beyond the bytes it was read from.
	 */
	public static function getUnpackedSize(int $type, int $count = 1): int
	{
		if (self::isHeldAsBytes($type, $count)) {
			return 0;
		}
		return $type === self::URational || $type === self::SRational ? self::UnpackedRationalSize : self::UnpackedValueSize;
	}

	/**
	 * Indicates whether a field's values are held as a string of its bytes and not as an
	 * array: those of the string types always, and those of the byte types when there are
	 * more than {@see MaxUnpackedBytes}.
	 * @param int $type The data type.
	 * @param int $count The number of values the field has.
	 * @return bool Whether the value set is a string.
	 */
	public static function isHeldAsBytes(int $type, int $count): bool
	{
		return $type === self::Ascii || $type === self::Undefined || $type === self::Utf8
			|| (($type === self::UByte || $type === self::SByte) && $count > self::MaxUnpackedBytes);
	}

	/**
	 * Gives a value set the form it is held in: the string a long field of bytes is
	 * {@see isHeldAsBytes() held as} where it was given as numbers, and the numbers of a
	 * short one where it was given as a string, and the empty string of a string type given
	 * no values.  Any other is returned as it was given.
	 * @param int $type The data type.
	 * @param array|string $values The value set.
	 * @return array|string The value set as it is held.
	 */
	public static function normalize(int $type, array|string $values): array|string
	{
		if ($values === [] && ($type === self::Ascii || $type === self::Undefined || $type === self::Utf8)) {
			return '';
		}
		if ($type !== self::UByte && $type !== self::SByte) {
			return $values;
		}
		$held = self::isHeldAsBytes($type, self::countOf($type, $values));
		if ($held === is_string($values)) {
			return $values;
		}
		return $held ? self::pack($type, $values, false) : self::unpack($type, $values, false);
	}

	/**
	 * Throws unless a value set is one a field of a data type can hold and be written from:
	 * the bytes of the field for any type, or a list of its values -- whole numbers for the
	 * types that hold them, pairs of whole numbers for a rational, numbers for a
	 * floating-point type, and none for a string type, which is given its bytes.  A field
	 * checks this before it takes a value set, since one of another form was written as
	 * something else -- a list where text belongs was the word "Array" -- with a warning
	 * for each value.
	 * @param int $type The data type.
	 * @param array|string $values The value set.
	 * @throws TInvalidDataValueException When the type is not a TIFF data type, or the values are
	 *   not of a form it holds.
	 */
	public static function assertValues(int $type, array|string $values): void
	{
		$size = static::getSize($type);
		if (is_string($values) && strlen($values) % $size !== 0) {
			// The bytes of a field of numbers are a whole number of them, or its count
			// would say fewer than the bytes written.
			throw new TInvalidDataValueException('tiff_values_uneven', $type, strlen($values), $size);
		}
		if (is_string($values) || $values === []) {
			return;
		}
		$fits = match ($type) {
			self::Ascii, self::Undefined, self::Utf8 => false,
			self::URational, self::SRational => self::allMatch($values, static fn ($v): bool => is_array($v) && count($v) === 2 && is_int($v[0] ?? null) && is_int($v[1] ?? null)),
			self::Float, self::Double => self::allMatch($values, static fn ($v): bool => is_int($v) || is_float($v)),
			default => self::allMatch($values, static fn ($v): bool => is_int($v)),
		};
		if (!$fits) {
			throw new TInvalidDataValueException('tiff_values_invalid', $type, match ($type) {
				self::Ascii, self::Undefined, self::Utf8 => 'a string of bytes',
				self::URational, self::SRational => 'a list of pairs of whole numbers, or their bytes',
				self::Float, self::Double => 'a list of numbers, or their bytes',
				default => 'a list of whole numbers, or their bytes',
			});
		}
		// A number past what the type holds was held as given and cut to another number
		// when the field was written: 65544 as a SHORT was 8 in the file.
		if (isset(self::Ranges[$type])) {
			[$low, $high] = self::Ranges[$type];
			$numbers = $type === self::URational || $type === self::SRational ? array_merge(array_column($values, 0), array_column($values, 1)) : $values;
			if (min($numbers) < $low || max($numbers) > $high) {
				throw new TInvalidDataValueException('tiff_values_out_of_range', $type, $low, $high);
			}
		}
	}

	/**
	 * Indicates whether every value of a list passes a test.
	 * @param array $values The values.
	 * @param callable $test The test of one value.
	 * @return bool Whether none fails it.
	 */
	private static function allMatch(array $values, callable $test): bool
	{
		foreach ($values as $value) {
			if (!$test($value)) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Indicates whether a data type holds whole numbers: the byte, short and long types,
	 * signed or not.
	 * @param int $type The data type.
	 * @return bool Whether the type's values are integers.
	 */
	public static function isInteger(int $type): bool
	{
		return in_array($type, [self::UByte, self::SByte, self::UShort, self::SShort, self::ULong, self::SLong, self::Ifd], true);
	}

	/**
	 * Indicates whether a value is a TIFF data type.
	 * @param int $type The candidate type.
	 * @return bool Whether the type is a TIFF data type.
	 */
	public static function isValid(int $type): bool
	{
		return isset(self::Sizes[$type]);
	}

	/**
	 * Returns the element count of a value set: of one held as a string, how many values
	 * of the type its bytes are, and otherwise the number of array elements.
	 * @param int $type The data type.
	 * @param array|string $values The value set.
	 * @return int The element count.
	 */
	public static function countOf(int $type, array|string $values): int
	{
		if ($type === self::Ascii || $type === self::Undefined || $type === self::Utf8) {
			return strlen((string) $values);
		}
		if (is_string($values)) {
			// Counted as values, not as bytes: a field of LONG given its bytes was written
			// stating four times the values it held.
			return intdiv(strlen($values), self::Sizes[$type] ?? 1);
		}
		return count($values);
	}

	/**
	 * Packs a value set into TIFF field bytes.
	 * @param int $type The data type.
	 * @param array|string $values The value set (a byte string for Ascii/Undefined, and
	 *   for a field {@see isHeldAsBytes() held as bytes}).
	 * @param bool $bigEndian Whether to pack big-endian (MM) rather than little-endian (II).
	 * @throws TInvalidDataValueException When the type is not a TIFF data type.
	 * @return string The packed bytes.
	 */
	public static function pack(int $type, array|string $values, bool $bigEndian): string
	{
		static::getSize($type);
		if (is_string($values) || $type === self::Ascii || $type === self::Undefined || $type === self::Utf8) {
			return (string) $values;
		}
		$data = '';
		foreach ($values as $value) {
			$data .= match ($type) {
				self::UByte => chr($value & 0xFF),
				self::SByte => chr($value < 0 ? $value + 0x100 : $value),
				self::UShort => \pack($bigEndian ? 'n' : 'v', $value & 0xFFFF),
				self::SShort => \pack($bigEndian ? 'n' : 'v', ($value < 0 ? $value + 0x10000 : $value) & 0xFFFF),
				self::ULong, self::Ifd => \pack($bigEndian ? 'N' : 'V', $value & 0xFFFFFFFF),
				self::SLong => \pack($bigEndian ? 'N' : 'V', ($value < 0 ? $value + 0x100000000 : $value) & 0xFFFFFFFF),
				self::URational => \pack($bigEndian ? 'N2' : 'V2', $value[0] & 0xFFFFFFFF, $value[1] & 0xFFFFFFFF),
				self::SRational => \pack(
					$bigEndian ? 'N2' : 'V2',
					($value[0] < 0 ? $value[0] + 0x100000000 : $value[0]) & 0xFFFFFFFF,
					($value[1] < 0 ? $value[1] + 0x100000000 : $value[1]) & 0xFFFFFFFF,
				),
				self::Float => \pack($bigEndian ? 'G' : 'g', $value),
				self::Double => \pack($bigEndian ? 'E' : 'e', $value),
			};
		}
		return $data;
	}

	/**
	 * Unpacks TIFF field bytes into a value set.
	 * @param int $type The data type.
	 * @param string $data The packed bytes.
	 * @param bool $bigEndian Whether the bytes are big-endian (MM) rather than little-endian (II).
	 * @throws TInvalidDataValueException When the type is not a TIFF data type.
	 * @return array|string The value set (a byte string for Ascii/Undefined, and for a
	 *   field {@see isHeldAsBytes() held as bytes}).
	 */
	public static function unpack(int $type, string $data, bool $bigEndian): array|string
	{
		$size = static::getSize($type);
		if (self::isHeldAsBytes($type, strlen($data))) {
			return $data;
		}
		$values = [];
		for ($i = 0, $len = strlen($data) - $size + 1; $i < $len; $i += $size) {
			$chunk = substr($data, $i, $size);
			$values[] = match ($type) {
				self::UByte => ord($chunk),
				self::SByte => ($v = ord($chunk)) > 0x7F ? $v - 0x100 : $v,
				self::UShort => \unpack($bigEndian ? 'n' : 'v', $chunk)[1],
				self::SShort => ($v = \unpack($bigEndian ? 'n' : 'v', $chunk)[1]) > 0x7FFF ? $v - 0x10000 : $v,
				self::ULong, self::Ifd => \unpack($bigEndian ? 'N' : 'V', $chunk)[1],
				self::SLong => ($v = \unpack($bigEndian ? 'N' : 'V', $chunk)[1]) > 0x7FFFFFFF ? $v - 0x100000000 : $v,
				self::URational => array_values(\unpack($bigEndian ? 'N2' : 'V2', $chunk)),
				self::SRational => array_map(
					fn ($v) => $v > 0x7FFFFFFF ? $v - 0x100000000 : $v,
					array_values(\unpack($bigEndian ? 'N2' : 'V2', $chunk)),
				),
				self::Float => \unpack($bigEndian ? 'G' : 'g', $chunk)[1],
				self::Double => \unpack($bigEndian ? 'E' : 'e', $chunk)[1],
			};
		}
		return $values;
	}
}
