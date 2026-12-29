<?php

use Prado\Exceptions\TInvalidDataValueException;
use Prado\Exceptions\TIOException;
use Prado\IO\Compression\TCCITTFaxCompressor;

class TCCITTFaxCompressorTest extends PHPUnit\Framework\TestCase
{
	/**
	 * Packs rows of '0'/'1' strings (1 = black) into MSB-first row bytes.
	 * @param array $rows
	 */
	private function packBits(array $rows): string
	{
		$out = '';
		foreach ($rows as $row) {
			$bytes = str_repeat("\0", intdiv(strlen($row) + 7, 8));
			foreach (str_split($row) as $x => $bit) {
				if ($bit === '1') {
					$bytes[$x >> 3] = chr(ord($bytes[$x >> 3]) | (0x80 >> ($x & 7)));
				}
			}
			$out .= $bytes;
		}
		return $out;
	}

	private function sampleRows(int $columns, int $rows): array
	{
		$out = [];
		for ($y = 0; $y < $rows; $y++) {
			$row = '';
			for ($x = 0; $x < $columns; $x++) {
				// Text-like content: black bars, diagonals, and speckles.
				$row .= ($x > 3 && $x < 12) || (($x + $y) % 17 === 0) || ($y === 2 && $x % 2 === 0) ? '1' : '0';
			}
			$out[] = $row;
		}
		return $out;
	}

	public function testRoundTripAllEncodeModes()
	{
		foreach ([TCCITTFaxCompressor::ModifiedHuffman, TCCITTFaxCompressor::Group3, TCCITTFaxCompressor::Group4] as $mode) {
			foreach ([[64, 8], [61, 5], [200, 12]] as [$columns, $rows]) {
				$codec = new TCCITTFaxCompressor($columns, $mode);
				$data = $this->packBits($this->sampleRows($columns, $rows));
				$decoded = $codec->decode($codec->encode($data));
				self::assertSame(bin2hex($data), bin2hex($decoded), "mode $mode {$columns}x{$rows}");
			}
		}
	}

	public function testAllWhiteAndAllBlackRows()
	{
		foreach ([TCCITTFaxCompressor::ModifiedHuffman, TCCITTFaxCompressor::Group3, TCCITTFaxCompressor::Group4] as $mode) {
			$codec = new TCCITTFaxCompressor(80, $mode);
			$data = $this->packBits([str_repeat('0', 80), str_repeat('1', 80), str_repeat('0', 80)]);
			self::assertSame(bin2hex($data), bin2hex($codec->decode($codec->encode($data))), "mode $mode");
		}
	}

	public function testLongRunsUseMakeupChains()
	{
		// Wider than 2560: forces chained make-up codes.
		$columns = 3000;
		$codec = new TCCITTFaxCompressor($columns, TCCITTFaxCompressor::ModifiedHuffman);
		$rows = [str_repeat('0', $columns), str_repeat('1', $columns)];
		$data = $this->packBits($rows);
		self::assertSame(bin2hex($data), bin2hex($codec->decode($codec->encode($data))));
	}

	public function testGroup4CompressionIsCompact()
	{
		// Repeating rows compress extremely well vertically in G4.
		$columns = 1728;
		$row = str_repeat('0', 100) . str_repeat('1', 200) . str_repeat('0', $columns - 300);
		$codec = new TCCITTFaxCompressor($columns, TCCITTFaxCompressor::Group4);
		$data = $this->packBits(array_fill(0, 64, $row));
		$encoded = $codec->encode($data);
		self::assertLessThan(strlen($data) / 50, strlen($encoded));
		self::assertSame(bin2hex($data), bin2hex($codec->decode($encoded)));
	}

	public function testKnownCodewords()
	{
		// Spec vectors (ITU-T T.4): one row of 64 columns, 63 white then 1 black.
		// White 63 = 00110100 (8 bits); black 1 = 010 (3 bits); MH pads the row to a byte.
		$codec = new TCCITTFaxCompressor(64, TCCITTFaxCompressor::ModifiedHuffman);
		$encoded = $codec->encode($this->packBits([str_repeat('0', 63) . '1']));
		self::assertSame("\x34\x40", $encoded);

		// An all-white 1728 row is the single 9-bit make-up 010011011 plus white 0 (00110101).
		$codec = new TCCITTFaxCompressor(1728, TCCITTFaxCompressor::ModifiedHuffman);
		$encoded = $codec->encode($this->packBits([str_repeat('0', 1728)]));
		self::assertSame("\x4D\x9A\x80", $encoded);
	}

	public function testGroup3StreamHasEols()
	{
		$codec = new TCCITTFaxCompressor(64, TCCITTFaxCompressor::Group3);
		$encoded = $codec->encode($this->packBits([str_repeat('0', 64)]));
		// Leads with the 12-bit EOL 000000000001.
		self::assertSame(0x00, ord($encoded[0]));
		self::assertSame(0x10, ord($encoded[1]) & 0xF0);
	}

	public function testRowLimitAndInvalidInput()
	{
		$codec = new TCCITTFaxCompressor(64, TCCITTFaxCompressor::Group4);
		$data = $this->packBits($this->sampleRows(64, 6));
		$encoded = $codec->encode($data);
		self::assertSame(substr($data, 0, 8 * 2), $codec->decode($encoded, 2));

		self::expectException(TInvalidDataValueException::class);
		new TCCITTFaxCompressor(0);
	}

	public function testDecompressRefusesWhatDecodesPastItsMaximum()
	{
		// The compressor contract: a positive maximum bounds the result and more throws;
		// zero or less is no limit.  Six rows of eight bytes decode to forty-eight.
		$data = $this->packBits($this->sampleRows(64, 6));
		$encoded = TCCITTFaxCompressor::compress($data, 64);
		self::assertSame($data, TCCITTFaxCompressor::decompress($encoded, 0, 64));
		self::assertSame($data, TCCITTFaxCompressor::decompress($encoded, -1, 64));
		self::assertSame($data, TCCITTFaxCompressor::decompress($encoded, 48, 64));
		self::assertSame(substr($data, 0, 16), TCCITTFaxCompressor::decompress($encoded, 16, 64, TCCITTFaxCompressor::Group4, 2), 'a row limit inside the maximum');
		$this->expectException(TIOException::class);
		$this->expectExceptionMessage('more than the 47 bytes');
		TCCITTFaxCompressor::decompress($encoded, 47, 64);
	}

	public function testGroup3TwoDRoundTripAndTagBits()
	{
		$codec = new TCCITTFaxCompressor(64, TCCITTFaxCompressor::Group3TwoD);
		$data = $this->packBits($this->sampleRows(64, 10));
		$encoded = $codec->encode($data);
		self::assertSame(bin2hex($data), bin2hex($codec->decode($encoded)));

		// Bits 0-11 are the EOL and bit 12 is the tag bit, set for the first row's
		// one-dimensional coding.
		self::assertSame(0x00, ord($encoded[0]));
		self::assertSame(0x01, ord($encoded[1]) >> 4);      // the EOL's trailing 1
		self::assertSame(0x08, ord($encoded[1]) & 0x08);    // the 1D tag bit

		// Coding rows against their predecessor beats the one-dimensional Group 3 on a
		// repeating image (both still pay an EOL per row). Speckled content like
		// sampleRows() expands under any fax mode, so the gain is measured here.
		$repeating = $this->packBits(array_fill(0, 32, str_repeat('0', 20) . str_repeat('1', 24) . str_repeat('0', 20)));
		$twoD = strlen($codec->encode($repeating));
		$oneD = strlen((new TCCITTFaxCompressor(64, TCCITTFaxCompressor::Group3))->encode($repeating));
		self::assertLessThan($oneD, $twoD);
		self::assertLessThan(strlen($repeating) / 2, $twoD);
	}

	public function testUnknownModeIsRejected()
	{
		try {
			new TCCITTFaxCompressor(64, TCCITTFaxCompressor::Group4 + 1);
			self::fail('A coding mode outside the four codings is rejected.');
		} catch (TInvalidDataValueException $e) {
			self::assertSame('ccittfax_mode_invalid', $e->getErrorCode());
		}
	}

	public function testEncodingPartialRowsIsRejected()
	{
		// 64 columns are eight bytes per row, so twelve bytes are a row and a half.
		$codec = new TCCITTFaxCompressor(64, TCCITTFaxCompressor::Group4);
		try {
			$codec->encode(str_repeat("\0", 12));
			self::fail('Data that is not whole rows is rejected.');
		} catch (TIOException $e) {
			self::assertSame('ccittfax_data_invalid', $e->getErrorCode());
		}
	}

	public function testGroup3WithoutAnEolDecodesToNothing()
	{
		// All-ones bits never accumulate the eleven zeros an EOL needs, so the scan runs the
		// data out and the decode ends with no rows rather than inventing one.
		$codec = new TCCITTFaxCompressor(64, TCCITTFaxCompressor::Group3);
		self::assertSame('', $codec->decode("\xFF\xFF"));
	}

	public function testGroup3TwoDEndingOnAnEolDecodesToNothing()
	{
		// Fifteen zeros and a one end on an EOL with no tag bit behind it: the row is absent.
		$codec = new TCCITTFaxCompressor(64, TCCITTFaxCompressor::Group3TwoD);
		self::assertSame('', $codec->decode("\x00\x01"));
	}

	public function testVerticalModesTwoAndThreeCodeTheirDeltas()
	{
		// Each row's black edge steps two then three pixels right of the row above — exactly
		// the deltas coded by VR2 (000011) and VR3 (0000011).
		$codec = new TCCITTFaxCompressor(64, TCCITTFaxCompressor::Group4);
		$data = $this->packBits([
			str_repeat('0', 10) . str_repeat('1', 54),
			str_repeat('0', 12) . str_repeat('1', 52),
			str_repeat('0', 15) . str_repeat('1', 49),
		]);
		$encoded = $codec->encode($data);

		// Row 1 is horizontal (001) + white 10 (00111) + black 54 (000000111000); rows 2 and 3
		// are VR2 + V0 and VR3 + V0; the EOFB is two EOLs.
		self::assertSame('270380e0e0020020', bin2hex($encoded));
		self::assertSame(bin2hex($data), bin2hex($codec->decode($encoded)));
	}

	public function testTrailingZeroFillEndsAOneDimensionalDecode()
	{
		// Fifteen or more zero bits are a fill region, not a code word: the rows before the
		// fill still decode and no exception is raised.
		$codec = new TCCITTFaxCompressor(64, TCCITTFaxCompressor::ModifiedHuffman);
		$data = $this->packBits([
			str_repeat('0', 30) . str_repeat('1', 34),
			str_repeat('1', 20) . str_repeat('0', 44),
		]);
		$encoded = $codec->encode($data);
		self::assertSame(bin2hex($data), bin2hex($codec->decode($encoded . "\x00\x00\x00")));
	}

	public function testUnmatchedRunCodeThrows()
	{
		// Thirteen zeros then two ones are fifteen bits matching no white run code, and the
		// non-zero code word rules out a fill region.
		$codec = new TCCITTFaxCompressor(64, TCCITTFaxCompressor::ModifiedHuffman);
		try {
			$codec->decode("\x00\x06");
			self::fail('An unmatched run code word is rejected.');
		} catch (TIOException $e) {
			self::assertSame('ccittfax_code_invalid', $e->getErrorCode());
		}
	}

	public function testTruncatedHorizontalRunEndsTheDecode()
	{
		// A horizontal mode code (001) with no complete run behind it: the truncated row is
		// dropped rather than decoded from missing bits.
		$codec = new TCCITTFaxCompressor(64, TCCITTFaxCompressor::Group4);
		self::assertSame('', $codec->decode("\x20"));
	}

	public function testTruncatedOneDimensionalRowKeepsItsDecodedRuns()
	{
		// The white run 30 (00000011) is a whole code word, and the data ends inside the black
		// run behind it: the row keeps the run it did decode and the rest of the row is the
		// colour that run left, rather than the whole row being dropped.
		$codec = new TCCITTFaxCompressor(64, TCCITTFaxCompressor::ModifiedHuffman);
		$expected = $this->packBits([str_repeat('0', 30) . str_repeat('1', 34)]);
		self::assertSame(bin2hex($expected), bin2hex($codec->decode("\x03")));
	}

	public function testTruncatedTwoDimensionalRowKeepsItsDecodedChanges()
	{
		// VL1 (010) places the row's single change one pixel left of the reference edge, then
		// the data runs out mid-row: the change already read is kept as the row.
		$codec = new TCCITTFaxCompressor(64, TCCITTFaxCompressor::Group4);
		$expected = $this->packBits([str_repeat('0', 63) . '1']);
		self::assertSame(bin2hex($expected), bin2hex($codec->decode("\x40")));
	}

	public function testTwoDimensionalRowEndingOnAnEolKeepsItsChanges()
	{
		// VL1 (010), an EOL (000000000001), then a second VL1: the EOL ends the first row at
		// the change it had read instead of discarding it, and decoding carries on into the
		// next row, which codes its own change against the first row as its reference.
		$codec = new TCCITTFaxCompressor(64, TCCITTFaxCompressor::Group4);
		$expected = $this->packBits([
			str_repeat('0', 63) . '1',
			str_repeat('0', 62) . '11',
		]);
		self::assertSame(bin2hex($expected), bin2hex($codec->decode("\x40\x02\x80")));
	}

	public function testTruncatedHorizontalRunKeepsEarlierChanges()
	{
		// VL1 (010) then a horizontal code (001) whose two runs are missing: the row keeps the
		// change the vertical mode had already placed.
		$codec = new TCCITTFaxCompressor(64, TCCITTFaxCompressor::Group4);
		$expected = $this->packBits([str_repeat('0', 63) . '1']);
		self::assertSame(bin2hex($expected), bin2hex($codec->decode("\x44")));
	}

	public function testUnknownTwoDimensionalModeCodeThrows()
	{
		// Twelve zero bits are neither a mode code nor the EOL (000000000001).
		$codec = new TCCITTFaxCompressor(64, TCCITTFaxCompressor::Group4);
		try {
			$codec->decode("\x00\x00");
			self::fail('An unmatched two-dimensional mode code is rejected.');
		} catch (TIOException $e) {
			self::assertSame('ccittfax_code_invalid', $e->getErrorCode());
		}
	}

	public function testARowThatChangesAtEveryPixelCostsWhatTheConstantSays()
	{
		// A row is decoded into the list of its changes of colour, and a row of alternate
		// pixels has one for every column.  A caller that takes the width from a file
		// counts ChangeListBytesPerColumn for each list before it decodes: one list for
		// the first row and two from then on.  Packing a row once copied its list as well,
		// which this holds it to not doing.  The rows are as short as shows it: a branch
		// coverage run pays for every turn of a loop.  A list that has no room to grow where
		// it lies is moved, and the 1,024 changes it held are held twice for that moment.
		$columns = 1200;
		$row = str_repeat("\x55", intdiv($columns, 8));
		foreach ([[TCCITTFaxCompressor::ModifiedHuffman, 1], [TCCITTFaxCompressor::Group4, 2]] as [$mode, $rows]) {
			$codec = new TCCITTFaxCompressor($columns, $mode);
			$data = str_repeat($row, $rows);
			$encoded = $codec->encode($data);
			$codec->decode($codec->encode(str_repeat("\0", strlen($row))), 1);   // what the first use of the codec loads
			$held = memory_get_usage();
			memory_reset_peak_usage();
			$decoded = $codec->decode($encoded, $rows);
			$peak = memory_get_peak_usage() - $held;
			self::assertSame(bin2hex($data), bin2hex($decoded), "mode $mode");
			self::assertLessThan($rows * $columns * TCCITTFaxCompressor::ChangeListBytesPerColumn + 16 * 1024 + strlen($data) + 2048, $peak, "mode $mode, $rows rows");
		}
	}

	public function testEncodedRowsAreMeasuredToTheEndOfTheCodesThatEndThem()
	{
		// What the encoder writes is the rows and the codes that end them, and nothing
		// more: it is measured whole, with or without anything after it, and data that
		// does not hold the rows asked for is not measured at all.
		$rows = $this->packBits($this->sampleRows(24, 5));
		$expected = [];
		$measured = [];
		foreach ([TCCITTFaxCompressor::ModifiedHuffman, TCCITTFaxCompressor::Group3, TCCITTFaxCompressor::Group3TwoD, TCCITTFaxCompressor::Group4] as $mode) {
			$coded = TCCITTFaxCompressor::compress($rows, 24, $mode);
			$expected[$mode] = [strlen($coded), strlen($coded), strlen($coded), null];
			$measured[$mode] = [
				TCCITTFaxCompressor::measure($coded, 24, $mode, 5),
				TCCITTFaxCompressor::measure($coded . "\0\0\0SECRET", 24, $mode, 5),
				TCCITTFaxCompressor::measure($coded . "\xFF", 24, $mode, 5),
				TCCITTFaxCompressor::measure($coded, 24, $mode, 6),
			];
		}
		self::assertSame($expected, $measured);
		self::assertNull(TCCITTFaxCompressor::measure("\0\0\0\0", 24, TCCITTFaxCompressor::Group4, 1), 'a code that is none');
	}

	public function testTheCodesThatEndFaxDataAreThePicturesAndWhatFollowsThemIsNot()
	{
		$asBits = static fn (string $data): string => implode('', array_map(static fn (string $byte): string => str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT), str_split($data)));
		$whole = static fn (string $bits): int => intdiv(strlen($bits) + 7, 8);
		$eol = '000000000001';
		$rows = $this->packBits($this->sampleRows(24, 5));
		// The rows of Group 3 data as the encoder writes them, without the code it ends them with.
		$coded = $asBits(TCCITTFaxCompressor::compress($rows, 24, TCCITTFaxCompressor::Group3));
		$coded = substr($coded, 0, strrpos($coded, '1') - 11);
		$fill = str_repeat('0', (8 - (strlen($coded) + 12) % 8) % 8);
		$oneD = [
			'a return to control is six codes' => [$coded . str_repeat($eol, 6), $whole($coded . str_repeat($eol, 6))],
			'and no more than six' => [$coded . str_repeat($eol, 7), $whole($coded . str_repeat($eol, 6))],
			'fill bits end a code on a whole byte' => [$coded . $fill . $eol . '0000' . $eol . '11111111', $whole($coded . $fill . $eol) + 2],
			'fill bits that end it anywhere else are none' => [$coded . $fill . $eol . '00000' . $eol, $whole($coded . $fill . $eol)],
			'fewer zeros than a code has' => [$coded . '00011111', $whole($coded)],
			'the data ends in its rows' => [$coded, $whole($coded)],
		];
		// The same in the two-dimensional coding, where a bit follows each code but the last.
		$tagged = $asBits(TCCITTFaxCompressor::compress($rows, 24, TCCITTFaxCompressor::Group3TwoD));
		$tagged = substr($tagged, 0, strrpos($tagged, '1') + 1);
		$twoD = [
			'each code of a return to control has its bit' => [$tagged . str_repeat('1' . $eol, 5) . '1', $whole($tagged . str_repeat('1' . $eol, 5) . '1')],
			'the bit of the last is taken with it' => [$tagged . str_repeat('1' . $eol, 5) . '10000000', $whole($tagged . str_repeat('1' . $eol, 5) . '1')],
			'and is not there to be taken' => [$tagged . str_repeat('1' . $eol, 5), $whole($tagged . str_repeat('1' . $eol, 5))],
		];
		$expected = [];
		$measured = [];
		foreach ([TCCITTFaxCompressor::Group3 => $oneD, TCCITTFaxCompressor::Group3TwoD => $twoD] as $mode => $cases) {
			foreach ($cases as $name => [$bits, $bytes]) {
				$expected[$name] = [$bytes, $bytes];
				$data = $this->packBits([$bits]);
				$measured[$name] = [TCCITTFaxCompressor::measure($data, 24, $mode, 5), TCCITTFaxCompressor::measure($data . "\0\0\0SECRET", 24, $mode, 5)];
			}
		}
		self::assertSame($expected, $measured);
	}

	public function testNoCodeWordBeginsAnother()
	{
		// A code is found by the bits ahead in the data in one step, which is one answer
		// for any bits only because no code word of a table begins another of it: the
		// runs of a color with the make-up codes both colors share, and the modes with
		// the end-of-line code.
		$constant = static fn (string $name): array => (new ReflectionClassConstant(TCCITTFaxCompressor::class, $name))->getValue();
		$words = static fn (array $codes): array => array_map(static fn (array $code): string => str_pad(decbin($code[1]), $code[0], '0', STR_PAD_LEFT), array_values($codes));
		$tables = [
			'white' => $words($constant('WhiteCodes') + $constant('ExtendedCodes')),
			'black' => $words($constant('BlackCodes') + $constant('ExtendedCodes')),
			'modes' => [...$words($constant('ModeCodes')), '000000000001'],
		];
		$begun = [];
		foreach ($tables as $name => $table) {
			sort($table, SORT_STRING);   // a word that begins another is sorted straight before one it begins
			foreach ($table as $index => $word) {
				if (isset($table[$index + 1]) && str_starts_with($table[$index + 1], $word)) {
					$begun[] = "$name: $word begins {$table[$index + 1]}";
				}
			}
		}
		self::assertSame([], $begun);
		self::assertSame([104, 104, 10], array_values(array_map('count', $tables)));
		// And none is longer than the bits it is looked up by.
		self::assertSame([13, 7], [max(array_map('strlen', [...$tables['white'], ...$tables['black']])), max(array_map('strlen', $words($constant('ModeCodes'))))]);
	}

	public function testAPassModeUnderARunThatReachesTheRowEdgeEndsTheRow()
	{
		// The pass mode moves along the row to the end of the run above.  Where that run
		// reaches the edge the row is done, white from where it stood: no encoder here
		// writes that, since the vertical mode says it in a bit, and a decoder reads it.
		// Row one is white to the fifth pixel and black from there (VL3, V0); row two is
		// the pass alone; then the two codes that end the block.
		$bits = '0000010' . '1' . '0001' . '000000000001' . '000000000001';
		$data = implode('', array_map(static fn (string $byte): string => chr(bindec(str_pad($byte, 8, '0'))), str_split($bits, 8)));
		self::assertSame('0700', bin2hex(TCCITTFaxCompressor::decompress($data, 0, 8, TCCITTFaxCompressor::Group4)));
		self::assertSame(strlen($data), TCCITTFaxCompressor::measure($data, 8, TCCITTFaxCompressor::Group4, 2));
	}

	public function testTheSecondRunOfAHorizontalModeIsReadThoughTheFirstIsNone()
	{
		// A horizontal mode is two runs.  Where the first is the zero fill a block ends
		// in, the second is still read from the bit after it, wherever in a byte that
		// is: a run there ends the row with nothing decoded, and bits that are no code
		// are damage, as they are anywhere.
		$bytes = static fn (string $bits): string => implode('', array_map(static fn (string $byte): string => chr(bindec(str_pad($byte, 8, '0'))), str_split($bits, 8)));
		$fill = '001' . str_repeat('0', 15);   // the mode, and fifteen zeros where a white run belongs
		self::assertSame('', TCCITTFaxCompressor::decompress($bytes($fill . '11'), 0, 8, TCCITTFaxCompressor::Group4), 'a black run of two after the fill');
		// A row before it is kept: black from the fifth pixel, as in the test above.
		self::assertSame('07', bin2hex(TCCITTFaxCompressor::decompress($bytes('00000101' . $fill . '11'), 0, 8, TCCITTFaxCompressor::Group4)));
		$this->expectException(TIOException::class);
		$this->expectExceptionMessage('invalid 15-bit code word 0x8');
		TCCITTFaxCompressor::decompress($bytes($fill . '000000000001000'), 0, 8, TCCITTFaxCompressor::Group4);
	}

	public function testARowIsPackedWhereverItsLastRunEnds()
	{
		// The last run of a row ends at the row edge, which no change in the list says:
		// white to the edge leaves the bits clear and black to the edge sets them.
		foreach ([TCCITTFaxCompressor::ModifiedHuffman, TCCITTFaxCompressor::Group4] as $mode) {
			$codec = new TCCITTFaxCompressor(12, $mode);
			foreach (['000000000000', '111111111111', '000011110000', '000000001111', '111100001111', '101010101011'] as $bits) {
				$data = $this->packBits([$bits]);
				self::assertSame(bin2hex($data), bin2hex($codec->decode($codec->encode($data))), "mode $mode row $bits");
			}
		}
	}
}
