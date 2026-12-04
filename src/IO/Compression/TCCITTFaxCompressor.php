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
use Prado\IO\Util\TBitReader;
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
	 *   list has just grown.  The first row of the data is decoded with one list held and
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

	/** @var ?array<int, array<string, int>> The lazily built decode maps ("len:code" => run) per color. */
	private static ?array $_decodeMaps = null;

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
	 * Decodes encoded rows with the given geometry ({@see ICompressor} form).
	 * @param string $data The encoded bytes.
	 * @param int $columns The row width in pixels. Default 1728.
	 * @param int $mode The coding mode. Default {@see Group4}.
	 * @param ?int $rows The row limit, or null for all rows.
	 * @throws TIOException When a code word is invalid.
	 * @return string The packed rows (MSB-first, set bit = black, byte-padded rows).
	 */
	public static function decompress(string $data, int $columns = 1728, int $mode = self::Group4, ?int $rows = null): string
	{
		return (new static($columns, $mode))->decode($data, $rows);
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
		return $this->decodeRows($this->readerOf($data), $rows ?? PHP_INT_MAX, true)[1];
	}

	/**
	 * Measures how much of encoded data its rows are coded in, with the given geometry:
	 * the data is decoded as {@see decompress()} decodes it, row by row and with nothing
	 * kept of a row but what the next is coded against, to where the last row ends.  The
	 * codes that end the data are the picture's as well: the end-of-line code after the
	 * last row of Group 3 data, or the six of a return to control, and the two of the end
	 * of a Group 4 block, with the fill bits that end one on a whole byte.  What follows
	 * that in the data is no part of what a decoder of those rows reads.
	 * @param string $data The encoded bytes.
	 * @param int $columns The row width in pixels.
	 * @param int $mode The coding mode.
	 * @param int $rows The rows the data is to decode to.
	 * @return ?int The bytes of the data the rows and their end are coded in, or null
	 *   where the data does not decode to that many rows.
	 */
	public static function measure(string $data, int $columns, int $mode, int $rows): ?int
	{
		return (new static($columns, $mode))->findEnd($data, $rows);
	}

	/**
	 * Finds where the rows of encoded data end ({@see measure()}).
	 * @param string $data The encoded bytes.
	 * @param int $rows The rows the data is to decode to.
	 * @return ?int The bytes the rows and their end are coded in, or null where the data
	 *   holds a code that is none or does not decode to that many rows.
	 */
	protected function findEnd(string $data, int $rows): ?int
	{
		$reader = $this->readerOf($data);
		try {
			$decoded = $this->decodeRows($reader, $rows, false)[0];
		} catch (TIOException) {
			return null;
		}
		return $decoded < $rows ? null : intdiv($this->skipEndCodes($data, $reader->getCurrentBitIndex()) + 7, 8);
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
	 * Opens a bit reader over encoded data.  The data is held in memory for the reason
	 * {@see encode()} gives: the reader is to see every byte.
	 * @param string $data The encoded bytes.
	 * @return TBitReader The reader, at the first bit.
	 */
	protected function readerOf(string $data): TBitReader
	{
		$source = TStream::fromMemory();
		$source->write($data);
		$source->rewind();
		return new TBitReader($source);
	}

	/**
	 * Decodes rows, to pack them or only to pass over them.
	 * @param TBitReader $reader The bit source, left after the last row that was decoded.
	 * @param int $maxRows The most rows to decode.
	 * @param bool $pack Whether the rows are packed and answered.
	 * @return array{0: int, 1: string} The rows decoded, and those rows packed where that
	 *   was asked for.
	 */
	protected function decodeRows(TBitReader $reader, int $maxRows, bool $pack): array
	{
		$out = '';
		$reference = [];
		$rows = 0;
		$twoDRow = false;
		while ($rows < $maxRows) {
			if ($this->_mode === self::Group3 || $this->_mode === self::Group3TwoD) {
				if (!$this->skipToEol($reader)) {
					break;
				}
				if ($this->_mode === self::Group3TwoD) {
					$tag = $reader->readBits(1);
					if ($tag === false) {
						break;
					}
					$twoDRow = $tag === 0;   // tag bit: 1 = 1D row, 0 = 2D row
				}
			}
			$changes = $this->_mode === self::Group4 || ($this->_mode === self::Group3TwoD && $twoDRow)
				? $this->decodeRow2D($reader, $reference)
				: $this->decodeRow1D($reader);
			if ($changes === null) {
				break;
			}
			if ($pack) {
				$out .= $this->packRow($changes);
			}
			$reference = $changes;
			$rows++;
			if ($this->_mode === self::ModifiedHuffman) {
				$reader->align();
			}
		}
		return [$rows, $out];
	}

	/**
	 * Returns the changing-element positions of a packed row (a transition list; the
	 * row starts white).
	 * @param string $data The packed rows.
	 * @param int $offset The row's byte offset.
	 * @return int[] The change positions, ascending.
	 */
	protected function rowChanges(string $data, int $offset): array
	{
		$changes = [];
		$color = 0;   // white
		for ($x = 0; $x < $this->_columns; $x++) {
			$bit = (ord($data[$offset + ($x >> 3)]) >> (7 - ($x & 7))) & 1;
			if ($bit !== $color) {
				$changes[] = $x;
				$color = $bit;
			}
		}
		return $changes;
	}

	/**
	 * Packs a change list back to row bytes.  The list is read and never added to: the row
	 * edge that ends the last run is supplied here, because appending it to the list copied
	 * the whole of it, a number for every change of the row.
	 * @param int[] $changes The change positions.
	 * @return string The packed row.
	 */
	protected function packRow(array $changes): string
	{
		$row = str_repeat("\0", $this->getRowBytes());
		$black = false;
		$position = 0;
		foreach ($changes as $change) {
			if ($black) {
				$this->fillRun($row, $position, $change);
			}
			$position = $change;
			$black = !$black;
		}
		if ($black) {
			$this->fillRun($row, $position, $this->_columns);
		}
		return $row;
	}

	/**
	 * Sets the bits of one black run in a packed row.
	 * @param string $row The packed row, by reference.
	 * @param int $from The first pixel of the run.
	 * @param int $to The pixel after its last; the run is cut at the row edge.
	 */
	protected function fillRun(string &$row, int $from, int $to): void
	{
		for ($x = $from; $x < $to && $x < $this->_columns; $x++) {
			$row[$x >> 3] = chr(ord($row[$x >> 3]) | (0x80 >> ($x & 7)));
		}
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
	 * Builds the run decode maps once per process.
	 * @return array<int, array<string, int>> The white/black "len:code" => run maps.
	 */
	protected static function decodeMaps(): array
	{
		if (self::$_decodeMaps === null) {
			$maps = [[], []];
			foreach ([0 => self::WhiteCodes, 1 => self::BlackCodes] as $color => $table) {
				foreach ($table as $run => [$bits, $code]) {
					$maps[$color]["$bits:$code"] = $run;
				}
				foreach (self::ExtendedCodes as $run => [$bits, $code]) {
					$maps[$color]["$bits:$code"] = $run;
				}
			}
			self::$_decodeMaps = $maps;
		}
		return self::$_decodeMaps;
	}

	/**
	 * Decodes one full run (make-up chain plus terminating code) of a color.
	 * @param TBitReader $reader The bit source.
	 * @param bool $white Whether the run color is white.
	 * @throws TIOException When the bits match no code word.
	 * @return ?int The run length, or null at end of data.
	 */
	protected function readRun(TBitReader $reader, bool $white): ?int
	{
		$maps = self::decodeMaps();
		$map = $maps[$white ? 0 : 1];
		$total = 0;
		while (true) {
			$bits = 0;
			$code = 0;
			while (true) {
				$bit = $reader->readBits(1);
				if ($bit === false) {
					return null;
				}
				$code = ($code << 1) | $bit;
				$bits++;
				if (isset($map["$bits:$code"])) {
					break;
				}
				if ($bits > 14) {
					if ($code === 0) {
						return null;   // a zero-fill / padding region, not a code word
					}
					throw new TIOException('ccittfax_code_invalid', $bits, sprintf('0x%X', $code));
				}
			}
			$run = $map["$bits:$code"];
			$total += $run;
			if ($run < 64) {
				return $total;
			}
		}
	}

	/**
	 * Decodes one one-dimensional row.
	 * @param TBitReader $reader The bit source.
	 * @return ?int[] The row's change positions, or null at end of data.
	 */
	protected function decodeRow1D(TBitReader $reader): ?array
	{
		$changes = [];
		$position = 0;
		$white = true;
		$decoded = false;
		while ($position < $this->_columns) {
			$run = $this->readRun($reader, $white);
			if ($run === null || count($changes) > $this->_columns) {
				return $decoded ? $changes : null;   // the data ended, or runs of no length went on past any row
			}
			$decoded = true;
			$position += $run;
			if ($position >= $this->_columns) {
				break;   // the row edge is an implied boundary, not a recorded change
			}
			$changes[] = $position;
			$white = !$white;
		}
		return $changes;
	}

	/**
	 * Decodes one two-dimensional row against its reference (T.6 / T.4 2D).
	 * @param TBitReader $reader The bit source.
	 * @param int[] $reference The reference row's change positions.
	 * @throws TIOException When the bits match no mode code.
	 * @return ?int[] The row's change positions, or null at end of data / EOFB.
	 */
	protected function decodeRow2D(TBitReader $reader, array $reference): ?array
	{
		$changes = [];
		$a0 = -1;
		$white = true;
		$from = 0;
		while ($a0 < $this->_columns) {
			[$b1, $b2] = $this->findB($reference, $a0, $white, $from);
			$mode = $this->readModeCode($reader);
			// A row has no more changes than it has columns: codes that add one without
			// moving along the row are damage, and went on for as long as the data did.
			if ($mode === null || count($changes) > $this->_columns) {
				return $changes === [] ? null : $changes;
			}
			switch ($mode[0]) {
				case 'EOL':
					return $changes === [] ? null : $changes;
				case 'P':
					$a0 = $b2;
					break;
				case 'H':
					$start = $a0 < 0 ? 0 : $a0;
					$run1 = $this->readRun($reader, $white);
					$run2 = $this->readRun($reader, !$white);
					if ($run1 === null || $run2 === null) {
						return $changes === [] ? null : $changes;
					}
					$a1 = $start + $run1;
					$a2 = $a1 + $run2;
					$changes[] = min($a1, $this->_columns);
					$changes[] = min($a2, $this->_columns);
					$a0 = $a2;
					break;
				case 'V':
					$a1 = $b1 + $mode[1];
					if ($a1 <= $a0) {
						return $changes === [] ? null : $changes;   // a change left of the last one: no row is coded so
					}
					$changes[] = min($a1, $this->_columns);
					$a0 = $a1;
					$white = !$white;
					break;
			}
		}
		while ($changes !== [] && end($changes) >= $this->_columns) {
			array_pop($changes);
		}
		return $changes;
	}

	/**
	 * Reads one 2D mode code (vertical, pass, horizontal, or EOL).
	 * @param TBitReader $reader The bit source.
	 * @throws TIOException When the bits match no mode code.
	 * @return ?array The ['V', delta] | ['P'] | ['H'] | ['EOL'] tuple, or null at end of data.
	 */
	protected function readModeCode(TBitReader $reader): ?array
	{
		$code = 0;
		for ($bits = 1; $bits <= 12; $bits++) {
			$bit = $reader->readBits(1);
			if ($bit === false) {
				return null;
			}
			$code = ($code << 1) | $bit;
			switch (true) {
				case $bits === 1 && $code === 0x1:
					return ['V', 0];
				case $bits === 3 && $code === 0x1:
					return ['H'];
				case $bits === 3 && $code === 0x3:
					return ['V', 1];
				case $bits === 3 && $code === 0x2:
					return ['V', -1];
				case $bits === 4 && $code === 0x1:
					return ['P'];
				case $bits === 6 && $code === 0x3:
					return ['V', 2];
				case $bits === 6 && $code === 0x2:
					return ['V', -2];
				case $bits === 7 && $code === 0x3:
					return ['V', 3];
				case $bits === 7 && $code === 0x2:
					return ['V', -3];
				case $bits === 12 && $code === 0x1:
					return ['EOL'];
			}
		}
		throw new TIOException('ccittfax_code_invalid', 12, sprintf('0x%X', $code));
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
	 * Scans forward to just past the next EOL code, tolerating fill bits.
	 * @param TBitReader $reader The bit source.
	 * @return bool Whether an EOL was found before the data ended.
	 */
	protected function skipToEol(TBitReader $reader): bool
	{
		$zeros = 0;
		while (true) {
			$bit = $reader->readBits(1);
			if ($bit === false) {
				return false;
			}
			if ($bit === 0) {
				$zeros++;
			} elseif ($zeros >= 11) {
				return true;
			} else {
				$zeros = 0;
			}
		}
	}

}
