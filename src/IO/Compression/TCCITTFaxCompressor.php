<?php

/**
 * TCCITTFaxCompressor class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/pradosoft/prado
 * @license https://github.com/pradosoft/prado/blob/master/LICENSE
 */

namespace Prado\IO\Compression;

use Prado\Exceptions\TIOException;
use Prado\Exceptions\TInvalidDataValueException;
use Prado\IO\TStream;
use Prado\IO\Util\TBitWriter;

/**
 * TCCITTFaxCompressor class.
 *
 * The CCITT bilevel fax codings of TIFF's black-and-white images: Modified Huffman
 * (TIFF Compression 2, one-dimensional with byte-aligned rows), Group 3 (T.4, TIFF
 * Compression 3, one-dimensional rows separated by EOL codes), Group 3 two-dimensional
 * (the T.4 extension, whose EOL carries a 1D/2D tag bit), and Group 4 (T.6 MMR, TIFF
 * Compression 4, the two-dimensional coding of every fax-style TIFF).
 *
 * The uncompressed form is packed rows: one bit per pixel most-significant-bit first,
 * a set bit meaning **black**, each row padded to a whole byte.  {@see compress()}
 * encodes rows in any of the four codings; {@see decompress()} decodes all four.  The row width comes from the constructor; the row count
 * from the data (or the `$rows` limit on decode).
 *
 * ```php
 * $codec = new TCCITTFaxCompressor(1728, TCCITTFaxCompressor::Group4);
 * $encoded = $codec->compress($packedRows);
 * $rows = $codec->decompress($encoded);
 * ```
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @phpstan-consistent-constructor
 */
class TCCITTFaxCompressor implements ICompressor
{
	/** Modified Huffman: 1D runs, rows byte-aligned, no EOL (TIFF Compression 2). */
	public const ModifiedHuffman = 1;

	/** Group 3 (T.4): 1D runs with an EOL before every row (TIFF Compression 3). */
	public const Group3 = 2;

	/** Group 3 two-dimensional (T.4 2D): each row's EOL carries a 1D/2D tag bit. */
	public const Group3TwoD = 3;

	/** Group 4 (T.6 MMR): fully two-dimensional, EOFB terminated (TIFF Compression 4). */
	public const Group4 = 4;

	/**
	 * @var int The bytes of memory one list of a row's changes of colour takes for each
	 *   column of the row.  A row is decoded into that list and may change at every pixel:
	 *   measured there at 15.4 to 31.6 bytes a column in every coding, the most where the
	 *   list has just grown (and half as much again for the moment it is moved to grow).  The first row of the data is decoded with one list held and
	 *   every later row with two, its own and that of the row above (measured at 30.8 to
	 *   63.7), whatever the number of rows.  A caller that takes the row width from a file
	 *   counts this before it decodes.
	 */
	public const ChangeListBytesPerColumn = 32;

	/**
	 * @var int The widest row the codec is made for: the widest picture a TIFF states, in
	 *   the four bytes of its width.  Past it the bytes of a row are no number to count in.
	 */
	public const MaxColumns = 0xFFFFFFFF;

	/** The zero bits an end-of-line code begins with, ahead of its one. */
	protected const EolZeros = 11;

	/** The most fill bits ahead of an end-of-line code that end it on a whole byte. */
	protected const MaxFillBits = 7;

	/** The end-of-line codes a return to control is made of, which ends Group 3 data. */
	protected const ReturnToControlCodes = 6;

	/** The end-of-line codes an end of facsimile block is made of, which ends Group 4 data. */
	protected const EndOfBlockCodes = 2;

	/** @var array<int, array{0: int, 1: int}> The white run codes: run => [bit length, code]. */
	protected const WhiteCodes = [
		0 => [8, 0x35], 1 => [6, 0x07], 2 => [4, 0x07], 3 => [4, 0x08], 4 => [4, 0x0B],
		5 => [4, 0x0C], 6 => [4, 0x0E], 7 => [4, 0x0F], 8 => [5, 0x13], 9 => [5, 0x14],
		10 => [5, 0x07], 11 => [5, 0x08], 12 => [6, 0x08], 13 => [6, 0x03], 14 => [6, 0x34],
		15 => [6, 0x35], 16 => [6, 0x2A], 17 => [6, 0x2B], 18 => [7, 0x27], 19 => [7, 0x0C],
		20 => [7, 0x08], 21 => [7, 0x17], 22 => [7, 0x03], 23 => [7, 0x04], 24 => [7, 0x28],
		25 => [7, 0x2B], 26 => [7, 0x13], 27 => [7, 0x24], 28 => [7, 0x18], 29 => [8, 0x02],
		30 => [8, 0x03], 31 => [8, 0x1A], 32 => [8, 0x1B], 33 => [8, 0x12], 34 => [8, 0x13],
		35 => [8, 0x14], 36 => [8, 0x15], 37 => [8, 0x16], 38 => [8, 0x17], 39 => [8, 0x28],
		40 => [8, 0x29], 41 => [8, 0x2A], 42 => [8, 0x2B], 43 => [8, 0x2C], 44 => [8, 0x2D],
		45 => [8, 0x04], 46 => [8, 0x05], 47 => [8, 0x0A], 48 => [8, 0x0B], 49 => [8, 0x52],
		50 => [8, 0x53], 51 => [8, 0x54], 52 => [8, 0x55], 53 => [8, 0x24], 54 => [8, 0x25],
		55 => [8, 0x58], 56 => [8, 0x59], 57 => [8, 0x5A], 58 => [8, 0x5B], 59 => [8, 0x4A],
		60 => [8, 0x4B], 61 => [8, 0x32], 62 => [8, 0x33], 63 => [8, 0x34],
		64 => [5, 0x1B], 128 => [5, 0x12], 192 => [6, 0x17], 256 => [7, 0x37],
		320 => [8, 0x36], 384 => [8, 0x37], 448 => [8, 0x64], 512 => [8, 0x65],
		576 => [8, 0x68], 640 => [8, 0x67], 704 => [9, 0xCC], 768 => [9, 0xCD],
		832 => [9, 0xD2], 896 => [9, 0xD3], 960 => [9, 0xD4], 1024 => [9, 0xD5],
		1088 => [9, 0xD6], 1152 => [9, 0xD7], 1216 => [9, 0xD8], 1280 => [9, 0xD9],
		1344 => [9, 0xDA], 1408 => [9, 0xDB], 1472 => [9, 0x98], 1536 => [9, 0x99],
		1600 => [9, 0x9A], 1664 => [6, 0x18], 1728 => [9, 0x9B],
	];

	/** @var array<int, array{0: int, 1: int}> The black run codes: run => [bit length, code]. */
	protected const BlackCodes = [
		0 => [10, 0x37], 1 => [3, 0x02], 2 => [2, 0x03], 3 => [2, 0x02], 4 => [3, 0x03],
		5 => [4, 0x03], 6 => [4, 0x02], 7 => [5, 0x03], 8 => [6, 0x05], 9 => [6, 0x04],
		10 => [7, 0x04], 11 => [7, 0x05], 12 => [7, 0x07], 13 => [8, 0x04], 14 => [8, 0x07],
		15 => [9, 0x18], 16 => [10, 0x17], 17 => [10, 0x18], 18 => [10, 0x08], 19 => [11, 0x67],
		20 => [11, 0x68], 21 => [11, 0x6C], 22 => [11, 0x37], 23 => [11, 0x28], 24 => [11, 0x17],
		25 => [11, 0x18], 26 => [12, 0xCA], 27 => [12, 0xCB], 28 => [12, 0xCC], 29 => [12, 0xCD],
		30 => [12, 0x68], 31 => [12, 0x69], 32 => [12, 0x6A], 33 => [12, 0x6B], 34 => [12, 0xD2],
		35 => [12, 0xD3], 36 => [12, 0xD4], 37 => [12, 0xD5], 38 => [12, 0xD6], 39 => [12, 0xD7],
		40 => [12, 0x6C], 41 => [12, 0x6D], 42 => [12, 0xDA], 43 => [12, 0xDB], 44 => [12, 0x54],
		45 => [12, 0x55], 46 => [12, 0x56], 47 => [12, 0x57], 48 => [12, 0x64], 49 => [12, 0x65],
		50 => [12, 0x52], 51 => [12, 0x53], 52 => [12, 0x24], 53 => [12, 0x37], 54 => [12, 0x38],
		55 => [12, 0x27], 56 => [12, 0x28], 57 => [12, 0x58], 58 => [12, 0x59], 59 => [12, 0x2B],
		60 => [12, 0x2C], 61 => [12, 0x5A], 62 => [12, 0x66], 63 => [12, 0x67],
		64 => [10, 0x0F], 128 => [12, 0xC8], 192 => [12, 0xC9], 256 => [12, 0x5B],
		320 => [12, 0x33], 384 => [12, 0x34], 448 => [12, 0x35], 512 => [13, 0x6C],
		576 => [13, 0x6D], 640 => [13, 0x4A], 704 => [13, 0x4B], 768 => [13, 0x4C],
		832 => [13, 0x4D], 896 => [13, 0x72], 960 => [13, 0x73], 1024 => [13, 0x74],
		1088 => [13, 0x75], 1152 => [13, 0x76], 1216 => [13, 0x77], 1280 => [13, 0x52],
		1344 => [13, 0x53], 1408 => [13, 0x54], 1472 => [13, 0x55], 1536 => [13, 0x5A],
		1600 => [13, 0x5B], 1664 => [13, 0x64], 1728 => [13, 0x65],
	];

	/** @var array<int, array{0: int, 1: int}> The extended make-up codes shared by both colors. */
	protected const ExtendedCodes = [
		1792 => [11, 0x08], 1856 => [11, 0x0C], 1920 => [11, 0x0D], 1984 => [12, 0x12],
		2048 => [12, 0x13], 2112 => [12, 0x14], 2176 => [12, 0x15], 2240 => [12, 0x16],
		2304 => [12, 0x17], 2368 => [12, 0x1C], 2432 => [12, 0x1D], 2496 => [12, 0x1E],
		2560 => [12, 0x1F],
	];

	/** The bits a run code is looked up by: the length of the longest of them. */
	protected const RunPeekBits = 13;

	/** The bits a mode code is looked up by: the length of the longest but the end-of-line code. */
	protected const ModePeekBits = 7;

	/**
	 * The bits after which bits that begin no run code are given up: all zero, they are
	 * the fill a block ends in, and anything else is no fax data.
	 */
	protected const RunGiveUpBits = 15;

	/** The bits of an end-of-line code, the longest a two-dimensional row is read for. */
	protected const EolBits = 12;

	/** The vertical mode, as an entry of the mode table holds it. */
	protected const ModeVertical = 0x10;

	/** The horizontal mode, as an entry of the mode table holds it. */
	protected const ModeHorizontal = 0x20;

	/** The pass mode, as an entry of the mode table holds it. */
	protected const ModePass = 0x30;

	/**
	 * @var array<int, array{0: int, 1: int, 2: int, 3: int}> The mode codes of the
	 *   two-dimensional codings: [bit length, code, mode, vertical offset].
	 */
	protected const ModeCodes = [
		[1, 0x1, self::ModeVertical, 0], [3, 0x1, self::ModeHorizontal, 0],
		[3, 0x3, self::ModeVertical, 1], [3, 0x2, self::ModeVertical, -1],
		[4, 0x1, self::ModePass, 0],
		[6, 0x3, self::ModeVertical, 2], [6, 0x2, self::ModeVertical, -2],
		[7, 0x3, self::ModeVertical, 3], [7, 0x2, self::ModeVertical, -3],
	];

	/**
	 * @var ?array{0: array<int, int>, 1: array<int, int>, 2: array<int, int>} The lazily
	 *   built decode tables: the white runs, the black runs and the modes.
	 */
	private static ?array $_decodeTables = null;

	/** @var int The row width in pixels. */
	private int $_columns;

	/** @var int The coding mode (a class constant). */
	private int $_mode;

	/**
	 * Constructs the codec.
	 * @param int $columns The row width in pixels. Default 1728.
	 * @param int $mode The coding mode. Default {@see Group4}.
	 * @throws TInvalidDataValueException When the mode is unknown or the width invalid.
	 */
	public function __construct(int $columns = 1728, int $mode = self::Group4)
	{
		if ($columns < 1 || $columns > self::MaxColumns) {
			throw new TInvalidDataValueException('ccittfax_columns_invalid', $columns, self::MaxColumns);
		}
		if ($mode < self::ModifiedHuffman || $mode > self::Group4) {
			throw new TInvalidDataValueException('ccittfax_mode_invalid', $mode);
		}
		$this->_columns = $columns;
		$this->_mode = $mode;
	}

	/**
	 * Returns the row width in pixels.
	 * @return int The columns.
	 */
	public function getColumns(): int
	{
		return $this->_columns;
	}

	/**
	 * Returns the coding mode.
	 * @return int A class constant.
	 */
	public function getMode(): int
	{
		return $this->_mode;
	}

	/**
	 * Returns the packed bytes per row.
	 * @return int The row stride.
	 */
	public function getRowBytes(): int
	{
		return intdiv($this->_columns + 7, 8);
	}

	/**
	 * Encodes packed bilevel rows with the given geometry ({@see ICompressor} form).
	 * @param string $data The packed rows (MSB-first, set bit = black, byte-padded rows).
	 * @param int $columns The row width in pixels. Default 1728.
	 * @param int $mode The coding mode. Default {@see Group4}.
	 * @throws TIOException When the data is not whole rows.
	 * @return string The encoded bytes.
	 */
	public static function compress(string $data, int $columns = 1728, int $mode = self::Group4): string
	{
		return (new static($columns, $mode))->encode($data);
	}

	/**
	 * Decodes encoded rows with the given geometry ({@see ICompressor} form).  A positive
	 * $maxLength bounds the result, as the contract has it: the rows are decoded only as
	 * far as the first that passes it, and data that decodes to more is refused.
	 * @param string $data The encoded bytes.
	 * @param int $maxLength The largest decoded length in bytes, or 0 or less for no limit.
	 *   Default 0.
	 * @param int $columns The row width in pixels. Default 1728.
	 * @param int $mode The coding mode. Default {@see Group4}.
	 * @param ?int $rows The row limit, or null for all rows.
	 * @throws TInvalidDataValueException When the row width or the mode is not one the codec
	 *   takes.
	 * @throws TIOException When a code word is invalid, or the rows decode to more than
	 *   $maxLength.
	 * @return string The packed rows (MSB-first, set bit = black, byte-padded rows).
	 */
	public static function decompress(string $data, int $maxLength = 0, int $columns = 1728, int $mode = self::Group4, ?int $rows = null): string
	{
		$codec = new static($columns, $mode);
		if ($maxLength > 0) {
			$room = intdiv(min($maxLength, PHP_INT_MAX - 1), $codec->getRowBytes()) + 1;   // the rows that pass the bound by a byte or more
			$rows = $rows === null ? $room : min($rows, $room);
		}
		$decoded = $codec->decode($data, $rows);
		if ($maxLength > 0 && strlen($decoded) > $maxLength) {
			throw new TIOException('compressor_output_too_long', 'CCITT fax', $maxLength);
		}
		return $decoded;
	}

	/**
	 * Encodes packed bilevel rows.
	 * @param string $data The packed rows (MSB-first, set bit = black, byte-padded rows).
	 * @throws TIOException When the data is not whole rows.
	 * @return string The encoded bytes.
	 */
	public function encode(string $data): string
	{
		$rowBytes = $this->getRowBytes();
		if ($rowBytes === 0 || strlen($data) % $rowBytes !== 0) {
			throw new TIOException('ccittfax_data_invalid', strlen($data), $rowBytes);
		}
		$rows = intdiv(strlen($data), $rowBytes);
		// A stream in memory, not the framework's temporary one: that is a file past two
		// megabytes, and in a full directory it takes part of what it is given.
		$writer = new TBitWriter($out = TStream::fromMemory());
		$reference = [];   // imaginary all-white reference line
		for ($row = 0; $row < $rows; $row++) {
			$changes = $this->rowChanges($data, $row * $rowBytes);
			switch ($this->_mode) {
				case self::ModifiedHuffman:
					$this->encodeRow1D($writer, $changes);
					$writer->align();
					break;
				case self::Group3:
					$this->writeEol($writer);
					$this->encodeRow1D($writer, $changes);
					break;
				case self::Group3TwoD:
					// T.4 two-dimensional: the EOL carries a tag bit — 1 for a
					// one-dimensional row, 0 for a row coded against its predecessor.
					$this->writeEol($writer);
					$writer->writeBits($row === 0 ? 1 : 0, 1);
					if ($row === 0) {
						$this->encodeRow1D($writer, $changes);
					} else {
						$this->encodeRow2D($writer, $changes, $reference);
					}
					$reference = $changes;
					break;
				case self::Group4:
					$this->encodeRow2D($writer, $changes, $reference);
					$reference = $changes;
					break;
			}
		}
		if ($this->_mode === self::Group3 || $this->_mode === self::Group3TwoD) {
			$this->writeEol($writer);
		} elseif ($this->_mode === self::Group4) {
			$this->writeEol($writer);   // EOFB = two EOLs
			$this->writeEol($writer);
		}
		$writer->align();
		$writer->flush();
		$out->rewind();
		return $out->getContents();
	}

	/**
	 * Decodes encoded rows back to packed bilevel rows.
	 * @param string $data The encoded bytes.
	 * @param ?int $rows The row limit, or null for all rows.
	 * @throws TIOException When a code word is invalid.
	 * @return string The packed rows (MSB-first, set bit = black, byte-padded rows).
	 */
	public function decode(string $data, ?int $rows = null): string
	{
		return $this->decodeRows($data, $rows ?? PHP_INT_MAX, true)[1];
	}

	/**
	 * Measures how much of encoded data its rows are coded in, with the given geometry:
	 * the data is decoded as {@see decompress()} decodes it, row by row and with nothing
	 * kept of a row but what the next is coded against, to where the last row ends.  The
	 * codes that end the data are the picture's as well: the end-of-line code after the
	 * last row of Group 3 data, or the six of a return to control, and the two of the end
	 * of a Group 4 block, with the fill bits that end one on a whole byte.  What follows
	 * that in the data is no part of what a decoder of those rows reads.
	 *
	 * Neither is what stands ahead of the end-of-line code a row of Group 3 data begins
	 * with: a decoder looks for the code and passes over whatever comes before it, where
	 * a writer puts zeros to fill a byte or to give a slow machine time.  Bits there that
	 * are not zeros are counted as the data is measured, and {@see blank()} takes them out.
	 * @param string $data The encoded bytes.
	 * @param int $columns The row width in pixels.
	 * @param int $mode The coding mode.
	 * @param int $rows The rows the data is to decode to.
	 * @param ?array{0: int, 1: int} &$gaps Set to how many rows such bits stand ahead of,
	 *   and the bytes they lie in; none where the data is not measured.
	 * @param-out array{0: int, 1: int} $gaps
	 * @return ?int The bytes of the data the rows and their end are coded in, or null
	 *   where the data does not decode to that many rows.
	 */
	public static function measure(string $data, int $columns, int $mode, int $rows, ?array &$gaps = null): ?int
	{
		$found = [0, 0];
		$end = (new static($columns, $mode))->findEnd($data, $rows, static function (int $from, int $to) use ($data, &$found): void {
			$bytes = self::strayBytes($data, $from, $to);
			$found[0] += $bytes > 0 ? 1 : 0;
			$found[1] += $bytes;
		});
		$gaps = $end === null ? [0, 0] : $found;
		return $end;
	}

	/**
	 * Makes zeros of what stands ahead of the end-of-line codes the rows of Group 3 data
	 * begin with ({@see measure()}), which leaves fill bits there.  The data keeps its
	 * length and decodes to the same rows; the other codings have no such place.
	 * @param string $data The encoded bytes, which decode to that many rows.
	 * @param int $columns The row width in pixels.
	 * @param int $mode The coding mode.
	 * @param int $rows The rows the data decodes to.
	 * @return string The data without it.
	 */
	public static function blank(string $data, int $columns, int $mode, int $rows): string
	{
		$blanked = $data;
		(new static($columns, $mode))->findEnd($data, $rows, static function (int $from, int $to) use ($data, &$blanked): void {
			if (self::strayBytes($data, $from, $to) === 0) {
				return;
			}
			// Its last byte holds zeros of the code and nothing else ({@see strayBytes()}).
			$first = $from >> 3;
			$blanked[$first] = chr(ord($blanked[$first]) & ~(0xFF >> ($from & 7)));
			for ($byte = $first + 1, $last = ($to - 1) >> 3; $byte < $last; $byte++) {
				$blanked[$byte] = "\0";
			}
		});
		return $blanked;
	}

	/**
	 * Counts the bytes that hold something in a run of bits passed over to the one that
	 * ends an end-of-line code.  The run ends with the eleven zeros of that code or more,
	 * so it lies in two bytes at the least, and in the last of them it is all zeros.
	 * @param string $data The bytes.
	 * @param int $from The first bit of the run.
	 * @param int $to The bit after its last, more than eleven bits on.
	 * @return int The bytes.
	 */
	private static function strayBytes(string $data, int $from, int $to): int
	{
		$first = $from >> 3;
		$between = (($to - 1) >> 3) - $first - 1;
		$stray = (ord($data[$first]) & (0xFF >> ($from & 7))) !== 0 ? 1 : 0;
		return $stray + $between - substr_count($data, "\0", $first + 1, $between);
	}

	/**
	 * Finds where the rows of encoded data end ({@see measure()}).
	 * @param string $data The encoded bytes.
	 * @param int $rows The rows the data is to decode to.
	 * @param \Closure(int, int): void $gap Told of what lies between the rows
	 *   ({@see decodeRows()}).
	 * @return ?int The bytes the rows and their end are coded in, or null where the data
	 *   holds a code that is none or does not decode to that many rows.
	 */
	protected function findEnd(string $data, int $rows, \Closure $gap): ?int
	{
		try {
			[$decoded, , $bit] = $this->decodeRows($data, $rows, false, $gap);
		} catch (TIOException) {
			return null;
		}
		return $decoded < $rows ? null : intdiv($this->skipEndCodes($data, $bit) + 7, 8);
	}

	/**
	 * Steps over the codes that end the data, from the bit after its last row: each
	 * eleven zero bits and a one, alone or after the few fill bits that end it on a whole
	 * byte.  Group 3 data has as many as six, each followed in the two-dimensional coding
	 * by the bit that says how the next row is coded; Group 4 data has two; Modified
	 * Huffman data has none.  Bits that are no such code are left where they are: a run of
	 * zeros longer than a code with its fill is padding, and what follows it is not the
	 * picture's.
	 * @param string $data The encoded bytes.
	 * @param int $bit The bit the last row ended before.
	 * @return int The bit the last of the ending codes ended before.
	 */
	protected function skipEndCodes(string $data, int $bit): int
	{
		$total = strlen($data) * 8;
		$most = match ($this->_mode) {
			self::ModifiedHuffman => 0,
			self::Group4 => self::EndOfBlockCodes,
			default => self::ReturnToControlCodes,
		};
		$tagged = $this->_mode === self::Group3TwoD;
		$bitAt = static fn (int $index): int => $index < $total ? (ord($data[$index >> 3]) >> (7 - ($index & 7))) & 1 : -1;
		$rowsEnd = $bit;
		for ($codes = 0; $codes < $most; $codes++) {
			$at = $bit;
			if ($tagged && $bit > $rowsEnd && $bitAt($at) === 1) {
				$at++;   // the tag of the code before, which is there only where another code follows
			}
			$zeros = 0;
			while ($zeros <= self::EolZeros + self::MaxFillBits && $bitAt($at) === 0) {
				$at++;
				$zeros++;
			}
			$filled = $zeros > self::EolZeros;
			if ($bitAt($at) !== 1 || $zeros < self::EolZeros || $zeros > self::EolZeros + self::MaxFillBits || ($filled && ($at + 1) % 8 !== 0)) {
				break;
			}
			$bit = $at + 1;
		}
		if ($tagged && $codes === $most && $bitAt($bit) === 1) {
			$bit++;   // the tag of the last code of a return to control
		}
		return $bit;
	}

	/**
	 * Decodes rows, to pack them or only to pass over them.  The data is read where it
	 * lies, by the place of a bit in it, and a code is found by the bits ahead of that
	 * place in one step ({@see decodeTables()}): read a bit at a time through a reader,
	 * a page of text took half a second to pass over and a page of half-tone eighteen.
	 * @param string $data The encoded bytes.
	 * @param int $maxRows The most rows to decode.
	 * @param bool $pack Whether the rows are packed and answered.
	 * @param ?\Closure(int, int): void $gap Told of each run of bits a row of Group 3 data
	 *   was looked for in and that is longer than its end-of-line code: the first of them
	 *   and the bit of the one that ends the code.  Null to tell nobody. Default null.
	 * @return array{0: int, 1: string, 2: int} The rows decoded, those rows packed where
	 *   that was asked for, and the bit the last row that was decoded ended before.
	 */
	protected function decodeRows(string $data, int $maxRows, bool $pack, ?\Closure $gap = null): array
	{
		$tables = self::decodeTables();
		$total = strlen($data) << 3;
		$mode = $this->_mode;
		$out = '';
		$reference = [];
		$rows = 0;
		$bit = 0;
		$twoDRow = $mode === self::Group4;
		while ($rows < $maxRows) {
			if ($mode === self::Group3 || $mode === self::Group3TwoD) {
				$from = $bit;
				if (!$this->skipToEol($data, $bit)) {
					break;
				}
				if ($gap !== null && $bit - 1 - $from > self::EolZeros) {
					$gap($from, $bit - 1);
				}
				if ($mode === self::Group3TwoD) {
					if ($bit >= $total) {
						break;
					}
					// tag bit: 1 = 1D row, 0 = 2D row
					$twoDRow = ((ord($data[$bit >> 3]) >> (7 - ($bit & 7))) & 1) === 0;
					$bit++;
				}
			}
			$changes = $twoDRow ? $this->decodeRow2D($data, $bit, $reference, $tables) : $this->decodeRow1D($data, $bit, $tables);
			if ($changes === null) {
				break;
			}
			if ($pack) {
				$out .= $this->packRow($changes);
			}
			$reference = $changes;
			$rows++;
			if ($mode === self::ModifiedHuffman) {
				$bit = ($bit + 7) & ~7;
			}
		}
		return [$rows, $out, $bit];
	}

	/**
	 * Returns the changing-element positions of a packed row (a transition list; the
	 * row starts white).  Bytes that are all of the color the row is in hold no change
	 * and are passed over together; the others are gone through a pixel at a time.
	 * @param string $data The packed rows.
	 * @param int $offset The row's byte offset.
	 * @return int[] The change positions, ascending.
	 */
	protected function rowChanges(string $data, int $offset): array
	{
		$columns = $this->_columns;
		$rowBytes = $this->getRowBytes();
		$changes = [];
		$color = 0;   // white
		for ($byte = 0; $byte < $rowBytes; $byte++) {
			$byte += strspn($data, $color === 0 ? "\0" : "\xFF", $offset + $byte, $rowBytes - $byte);
			if ($byte >= $rowBytes) {
				break;
			}
			$value = ord($data[$offset + $byte]);
			for ($x = $byte << 3, $end = min($x + 8, $columns); $x < $end; $x++) {
				$bit = ($value >> (7 - ($x & 7))) & 1;
				if ($bit !== $color) {
					$changes[] = $x;
					$color = $bit;
				}
			}
		}
		return $changes;
	}

	/**
	 * Packs a change list back to row bytes.  The list is read and never added to: the row
	 * edge that ends the last run is supplied here, because appending it to the list copied
	 * the whole of it, a number for every change of the row.  A black run, which every
	 * second change begins, sets the part it has of its first byte and of its last and
	 * the bytes between them whole.
	 * @param int[] $changes The change positions.
	 * @return string The packed row.
	 */
	protected function packRow(array $changes): string
	{
		$columns = $this->_columns;
		$row = str_repeat("\0", $this->getRowBytes());
		for ($index = 0, $count = count($changes); $index < $count; $index += 2) {
			$from = $changes[$index];
			$to = $index + 1 < $count ? min($changes[$index + 1], $columns) : $columns;
			if ($from >= $to) {
				continue;   // a run of no length, or one that begins at the row edge
			}
			$first = $from >> 3;
			$last = ($to - 1) >> 3;
			$head = 0xFF >> ($from & 7);
			$tail = (0xFF00 >> ((($to - 1) & 7) + 1)) & 0xFF;
			if ($first === $last) {
				$row[$first] = chr(ord($row[$first]) | ($head & $tail));
				continue;
			}
			$row[$first] = chr(ord($row[$first]) | $head);
			for ($byte = $first + 1; $byte < $last; $byte++) {
				$row[$byte] = "\xFF";
			}
			$row[$last] = chr(ord($row[$last]) | $tail);
		}
		return $row;
	}

	/**
	 * Emits a run length in one color, chaining make-up codes for long runs.
	 * @param TBitWriter $writer The bit sink.
	 * @param int $run The run length.
	 * @param bool $white Whether the run is white.
	 */
	protected function writeRun(TBitWriter $writer, int $run, bool $white): void
	{
		$table = $white ? self::WhiteCodes : self::BlackCodes;
		while ($run >= 64) {
			$makeup = min(2560, $run & ~63);
			for (; $makeup >= 64; $makeup -= 64) {
				if (isset(self::ExtendedCodes[$makeup]) || isset($table[$makeup])) {
					break;
				}
			}
			if ($run - $makeup < 0 || $makeup < 64) {
				break;
			}
			[$bits, $code] = self::ExtendedCodes[$makeup] ?? $table[$makeup];
			$writer->writeBits($code, $bits);
			$run -= $makeup;
		}
		[$bits, $code] = $table[$run];
		$writer->writeBits($code, $bits);
	}

	/**
	 * Encodes one row as alternating one-dimensional runs.
	 * @param TBitWriter $writer The bit sink.
	 * @param int[] $changes The row's change positions.
	 */
	protected function encodeRow1D(TBitWriter $writer, array $changes): void
	{
		$changes[] = $this->_columns;
		$position = 0;
		$white = true;
		foreach ($changes as $change) {
			$this->writeRun($writer, $change - $position, $white);
			$position = $change;
			$white = !$white;
			if ($position >= $this->_columns) {
				break;
			}
		}
	}

	/**
	 * Encodes one row two-dimensionally against its reference row (T.6).
	 * @param TBitWriter $writer The bit sink.
	 * @param int[] $changes The coding row's change positions.
	 * @param int[] $reference The reference row's change positions.
	 */
	protected function encodeRow2D(TBitWriter $writer, array $changes, array $reference): void
	{
		$a0 = -1;
		$white = true;
		$index = 0;
		$from = 0;
		while (true) {
			$a1 = $changes[$index] ?? $this->_columns;
			[$b1, $b2] = $this->findB($reference, $a0, $white, $from);
			if ($b2 < $a1) {
				$writer->writeBits(0x1, 4);   // pass: 0001
				$a0 = $b2;
				continue;
			}
			$delta = $a1 - $b1;
			if ($delta >= -3 && $delta <= 3) {
				[$bits, $code] = match ($delta) {
					0 => [1, 0x1],       // V0: 1
					1 => [3, 0x3],       // VR1: 011
					2 => [6, 0x3],       // VR2: 000011
					3 => [7, 0x3],       // VR3: 0000011
					-1 => [3, 0x2],      // VL1: 010
					-2 => [6, 0x2],      // VL2: 000010
					-3 => [7, 0x2],      // VL3: 0000010
				};
				$writer->writeBits($code, $bits);
				$a0 = $a1;
				$white = !$white;
				$index++;
			} else {
				$a2 = $changes[$index + 1] ?? $this->_columns;
				$writer->writeBits(0x1, 3);   // horizontal: 001
				$start = $a0 < 0 ? 0 : $a0;
				$this->writeRun($writer, $a1 - $start, $white);
				$this->writeRun($writer, $a2 - $a1, !$white);
				$a0 = $a2;
				$index += 2;
			}
			if ($a0 >= $this->_columns) {
				break;
			}
		}
	}

	/**
	 * Finds the reference changing elements b1 and b2 for a coding position.  The coding
	 * position only moves right along a row, so the search goes on from where the last one
	 * for that row ended: begun at the start of the reference row for every code, a row
	 * of sixteen thousand changes was gone through sixteen thousand times.
	 * @param int[] $reference The reference row's change positions, ascending.
	 * @param int $a0 The coding position (-1 at row start).
	 * @param bool $white Whether the coding color is white.
	 * @param int &$from Where in the reference row to look from: 0 at row start, and left
	 *   at the first change right of the coding position.
	 * @return array{0: int, 1: int} The [b1, b2] positions (the row width when absent).
	 */
	protected function findB(array $reference, int $a0, bool $white, int &$from = 0): array
	{
		$count = count($reference);
		while ($from < $count && $reference[$from] <= $a0) {
			$from++;
		}
		// b1: first reference change right of a0 starting a run of the opposite color
		// of the coding color — an even-index change starts black, odd starts white.
		$i = $from + ((($from & 1) === ($white ? 0 : 1)) ? 0 : 1);
		return $i < $count ? [$reference[$i], $reference[$i + 1] ?? $this->_columns] : [$this->_columns, $this->_columns];
	}

	/**
	 * Builds the decode tables once per process.  A table is indexed by the bits ahead in
	 * the data, as many as the longest code it holds, and every index a code begins gives
	 * that code: its meaning above the low four bits, its length in them, and zero where
	 * no code begins the bits.  That is one answer for any bits because no code word
	 * begins another, which is what lets a decoder read them without a mark between.
	 * @return array{0: array<int, int>, 1: array<int, int>, 2: array<int, int>} The white
	 *   runs and the black runs (run length << 4 | bit length, by {@see RunPeekBits} bits)
	 *   and the modes (vertical offset + 3 << 6 | mode | bit length, by {@see ModePeekBits}).
	 */
	protected static function decodeTables(): array
	{
		if (self::$_decodeTables === null) {
			$tables = [];
			foreach ([self::WhiteCodes, self::BlackCodes] as $codes) {
				$table = array_fill(0, 1 << self::RunPeekBits, 0);
				foreach ($codes + self::ExtendedCodes as $run => [$bits, $code]) {
					$spare = self::RunPeekBits - $bits;
					$first = $code << $spare;
					for ($index = $first + (1 << $spare) - 1; $index >= $first; $index--) {
						$table[$index] = ($run << 4) | $bits;
					}
				}
				$tables[] = $table;
			}
			$table = array_fill(0, 1 << self::ModePeekBits, 0);
			foreach (self::ModeCodes as [$bits, $code, $mode, $offset]) {
				$spare = self::ModePeekBits - $bits;
				$first = $code << $spare;
				for ($index = $first + (1 << $spare) - 1; $index >= $first; $index--) {
					$table[$index] = (($offset + 3) << 6) | $mode | $bits;
				}
			}
			$tables[] = $table;
			self::$_decodeTables = $tables;
		}
		return self::$_decodeTables;
	}

	/**
	 * Ends the reading of codes at bits that begin none.  They are the end of the data
	 * where fewer are left than the longest thing that can be read there, and the one
	 * thing that may stand there where they are that: the zero fill a block of runs ends
	 * in, or the end-of-line code a two-dimensional row can be read up to.  Anything else
	 * is no fax data.
	 * @param string $data The encoded bytes.
	 * @param int $bit The bit the reading stopped at.
	 * @param int $bits The bits that are read there.
	 * @param int $accepted The value they may have.
	 * @throws TIOException When the bits match no code word.
	 * @return int The bit the reading goes on from: the end of the data, or the bit after
	 *   what was read.
	 */
	protected function endOfCodes(string $data, int $bit, int $bits, int $accepted): int
	{
		$total = strlen($data) << 3;
		if ($total - $bit < $bits) {
			return $total;
		}
		[, $word] = unpack('N', "\0" . substr($data, $bit >> 3, 3) . "\0\0");
		$code = ($word >> (24 - $bits - ($bit & 7))) & ((1 << $bits) - 1);
		if ($code !== $accepted) {
			throw new TIOException('ccittfax_code_invalid', $bits, sprintf('0x%X', $code));
		}
		return $bit + $bits;
	}

	/**
	 * Decodes one one-dimensional row: runs of white and black in turn, each a chain of
	 * make-up codes and the terminating code that ends it, read from a few bytes held
	 * ahead of the place in the data.
	 * @param string $data The encoded bytes.
	 * @param int $bit The bit the row is read from, left after what was read of it.
	 * @param array<int, array<int, int>> $tables The decode tables ({@see decodeTables()}).
	 * @throws TIOException When the bits match no code word.
	 * @return ?int[] The row's change positions, or null at end of data.
	 */
	protected function decodeRow1D(string $data, int &$bit, array $tables): ?array
	{
		$columns = $this->_columns;
		$total = strlen($data) << 3;
		$changes = [];
		$count = 0;
		$position = 0;
		$color = 0;   // white
		// The bits ahead: $held of them in the low end of $buffer, the next byte at $at.
		// $over is how many of the bits held lie past the end of the data.
		$at = $bit >> 3;
		$buffer = 0;
		$held = 0;
		if (($bit & 7) !== 0) {
			$buffer = ord($data[$at++]);
			$held = 8 - ($bit & 7);
		}
		$over = ($at << 3) - $total;
		while ($position < $columns) {
			$table = $tables[$color];
			$run = 0;
			do {
				if ($held < self::RunPeekBits) {
					$buffer = (($buffer & 0xFFF) << 16) | (ord($data[$at] ?? "\0") << 8) | ord($data[$at + 1] ?? "\0");
					$at += 2;
					$held += 16;
					$over = ($at << 3) - $total;
				}
				$entry = $table[($buffer >> ($held - self::RunPeekBits)) & 0x1FFF];
				$held -= $entry & 15;
				if ($entry === 0 || $held < $over) {
					// No run: the end of the data, the zero fill a block ends in, or damage.
					$bit = $this->endOfCodes($data, ($at << 3) - $held - ($entry & 15), self::RunGiveUpBits, 0);
					return $changes === [] ? null : $changes;
				}
				$run += $entry >> 4;
			} while ($entry >= 64 << 4);   // a make-up code, which another code follows
			if ($count > $columns) {
				$bit = ($at << 3) - $held;
				return $changes;   // runs of no length went on past any row
			}
			$position += $run;
			if ($position >= $columns) {
				break;   // the row edge is an implied boundary, not a recorded change
			}
			$changes[] = $position;
			$count++;
			$color ^= 1;
		}
		$bit = ($at << 3) - $held;
		return $changes;
	}

	/**
	 * Decodes one two-dimensional row against its reference (T.6 / T.4 2D).  The mode
	 * codes and the two runs of a horizontal mode are read from a few bytes held ahead of
	 * the place in the data.  The reference changes b1 and b2 are looked for only by the modes that use them, from
	 * where the last search of the row ended ({@see findB()} is the same search).
	 * @param string $data The encoded bytes.
	 * @param int $bit The bit the row is read from, left after what was read of it.
	 * @param int[] $reference The reference row's change positions.
	 * @param array<int, array<int, int>> $tables The decode tables ({@see decodeTables()}).
	 * @throws TIOException When the bits match no code word.
	 * @return ?int[] The row's change positions, or null at end of data / EOFB.
	 */
	protected function decodeRow2D(string $data, int &$bit, array $reference, array $tables): ?array
	{
		$modes = $tables[2];
		$columns = $this->_columns;
		$total = strlen($data) << 3;
		$referenceCount = count($reference);
		$from = 0;
		$changes = [];
		$count = 0;
		$a0 = -1;
		$color = 0;   // white
		// The bits ahead: $held of them in the low end of $buffer, the next byte at $at.
		// $over is how many of the bits held lie past the end of the data.
		$at = $bit >> 3;
		$buffer = 0;
		$held = 0;
		if (($bit & 7) !== 0) {
			$buffer = ord($data[$at++]);
			$held = 8 - ($bit & 7);
		}
		$over = ($at << 3) - $total;
		while ($a0 < $columns) {
			if ($held < self::ModePeekBits) {
				$buffer = (($buffer & 0x3F) << 16) | (ord($data[$at] ?? "\0") << 8) | ord($data[$at + 1] ?? "\0");
				$at += 2;
				$held += 16;
				$over = ($at << 3) - $total;
			}
			$mode = $modes[($buffer >> ($held - self::ModePeekBits)) & 0x7F];
			$held -= $mode & 15;
			if ($mode === 0 || $held < $over) {
				// No mode: the end of the data, the end-of-line code that ends a block, or damage.
				$bit = $this->endOfCodes($data, ($at << 3) - $held - ($mode & 15), self::EolBits, 1);
				return $changes === [] ? null : $changes;
			}
			// A row has no more changes than it has columns: codes that add one without
			// moving along the row are damage, and went on for as long as the data did.
			if ($count > $columns) {
				$bit = ($at << 3) - $held;
				return $changes;
			}
			if (($mode & 0x30) === self::ModeHorizontal) {
				// Two runs, of the coding color and then of the other.  The second is
				// read though the first was none: what it holds can still be no code.
				$a1 = $a0 < 0 ? 0 : $a0;
				$a2 = 0;
				$ended = false;
				for ($second = 0; $second < 2; $second++) {
					$table = $tables[$color ^ $second];
					$run = 0;
					do {
						if ($held < self::RunPeekBits) {
							$buffer = (($buffer & 0xFFF) << 16) | (ord($data[$at] ?? "\0") << 8) | ord($data[$at + 1] ?? "\0");
							$at += 2;
							$held += 16;
							$over = ($at << 3) - $total;
						}
						$entry = $table[($buffer >> ($held - self::RunPeekBits)) & 0x1FFF];
						$held -= $entry & 15;
						if ($entry === 0 || $held < $over) {
							$bit = $this->endOfCodes($data, ($at << 3) - $held - ($entry & 15), self::RunGiveUpBits, 0);
							$at = $bit >> 3;
							$held = 0;
							if (($bit & 7) !== 0) {
								$buffer = ord($data[$at++]);
								$held = 8 - ($bit & 7);
							}
							$over = ($at << 3) - $total;
							$ended = true;
							continue 2;
						}
						$run += $entry >> 4;
					} while ($entry >= 64 << 4);   // a make-up code, which another code follows
					if ($second === 0) {
						$a1 += $run;
					} else {
						$a2 = $a1 + $run;
					}
				}
				if ($ended) {
					$bit = ($at << 3) - $held;
					return $changes === [] ? null : $changes;
				}
				$changes[] = $a1 < $columns ? $a1 : $columns;
				$changes[] = $a2 < $columns ? $a2 : $columns;
				$count += 2;
				$a0 = $a2;
				continue;
			}
			// b1: the first reference change right of a0 that starts a run of the color
			// the coding row is not in -- an even-index change starts black, odd white.
			while ($from < $referenceCount && $reference[$from] <= $a0) {
				$from++;
			}
			$b1 = $from + (($from ^ $color) & 1);
			if (($mode & 0x30) === self::ModePass) {
				$a0 = $b1 + 1 < $referenceCount ? $reference[$b1 + 1] : $columns;
				continue;
			}
			$a1 = ($b1 < $referenceCount ? $reference[$b1] : $columns) + ($mode >> 6) - 3;
			if ($a1 <= $a0) {
				$bit = ($at << 3) - $held;
				return $changes === [] ? null : $changes;   // a change left of the last one: no row is coded so
			}
			$changes[] = $a1 < $columns ? $a1 : $columns;
			$count++;
			$a0 = $a1;
			$color ^= 1;
		}
		$bit = ($at << 3) - $held;
		while ($changes !== [] && end($changes) >= $columns) {
			array_pop($changes);
		}
		return $changes;
	}

	/**
	 * Emits an EOL code (eleven zero bits and a one).
	 * @param TBitWriter $writer The bit sink.
	 */
	protected function writeEol(TBitWriter $writer): void
	{
		$writer->writeBits(0x1, 12);
	}

	/**
	 * Scans forward to just past the next EOL code, tolerating fill bits: to the bit
	 * after the first one that eleven zeros or more stand before.  The zeros are passed a
	 * byte at a time where bytes of them lie.
	 * @param string $data The encoded bytes.
	 * @param int $bit The bit the scan begins at, left after the code; at the end of the
	 *   data where there is none.
	 * @return bool Whether an EOL was found before the data ended.
	 */
	protected function skipToEol(string $data, int &$bit): bool
	{
		$length = strlen($data);
		$zerosFrom = $bit;
		do {
			$at = $bit >> 3;
			$rest = $at < $length ? ord($data[$at]) & (0xFF >> ($bit & 7)) : 0;
			if ($rest === 0) {
				$at = min($at + 1, $length);
				$at += strspn($data, "\0", $at);
				if ($at >= $length) {
					$bit = $length << 3;
					return false;
				}
				$rest = ord($data[$at]);
			}
			// The first one of the byte, and the zeros that stand before it.
			$one = ($at << 3) + 8 - strlen(decbin($rest));
			$zeros = $one - $zerosFrom;
			$bit = $zerosFrom = $one + 1;
		} while ($zeros < self::EolZeros);
		return true;
	}

}
