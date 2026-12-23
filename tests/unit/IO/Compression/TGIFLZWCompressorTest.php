<?php

use Prado\Exceptions\TIOException;
use Prado\IO\Compression\ICompressor;
use Prado\IO\Compression\TGIFLZWCompressor;

class TGIFLZWCompressorTest extends PHPUnit\Framework\TestCase
{
	public function testIsACompressor()
	{
		self::assertContains(ICompressor::class, class_implements(TGIFLZWCompressor::class));
	}

	public function testCanonicalOnePixelVector()
	{
		// The classic 1x1 GIF image block at minimum code size 2: Clear (4), pixel 0, EOI (5)
		// packed least-significant-bit first over 3-bit codes is exactly 44 01.
		self::assertSame("\x44\x01", TGIFLZWCompressor::compress("\x00", 2));
		self::assertSame("\x00", TGIFLZWCompressor::decompress("\x44\x01", 0, 2));
	}

	public function testEmptyRoundTrips()
	{
		self::assertSame('', TGIFLZWCompressor::decompress(TGIFLZWCompressor::compress('', 2), 0, 2));
		self::assertSame('', TGIFLZWCompressor::decompress(TGIFLZWCompressor::compress('', 8), 0, 8));
	}

	public function testEmptyDataEndingOnAByteBoundaryPadsNothing()
	{
		// Empty data is Clear then EOI and nothing else, so the output is only as long as
		// those two codes: at minimum code size 3 they are two four-bit codes (8 then 9,
		// least-significant-bit first) filling exactly one byte, with no partial byte to
		// flush behind them.
		self::assertSame("\x98", TGIFLZWCompressor::compress('', 3));
		self::assertSame('', TGIFLZWCompressor::decompress("\x98", 0, 3));

		// The same at minimum code size 7, where the two codes are whole bytes each.
		self::assertSame("\x80\x81", TGIFLZWCompressor::compress('', 7));
		self::assertSame('', TGIFLZWCompressor::decompress("\x80\x81", 0, 7));

		// A code size whose two codes do not fill whole bytes still flushes the remainder:
		// at 2, Clear (4) and EOI (5) are six bits and the output is a padded byte longer.
		self::assertSame("\x2C", TGIFLZWCompressor::compress('', 2));
	}

	public function testRoundTripsAcrossWidthsAndClearsPerMinCodeSize()
	{
		foreach ([2, 3, 4, 8] as $mcs) {
			$symbols = 1 << $mcs;
			$data = '';
			for ($i = 0; $i < 60000; $i++) {
				$data .= chr(($i * 31 + ($i >> 3)) % $symbols);   // varied enough to fill and clear the dictionary
			}
			$encoded = TGIFLZWCompressor::compress($data, $mcs);
			self::assertSame($data, TGIFLZWCompressor::decompress($encoded, 0, $mcs), "mcs={$mcs}");
			self::assertLessThan(strlen($data), strlen($encoded), "mcs={$mcs} compresses");
		}
	}

	public function testDecompressRefusesWhatDecodesPastItsMaximum()
	{
		// The compressor contract: a positive maximum bounds the result and more throws;
		// zero or less is no limit.  A frame's pixel count is decompressUpTo()'s, which cuts.
		$pixels = str_repeat("\x00\x01\x02\x03", 100);
		$data = TGIFLZWCompressor::compress($pixels, 2);
		self::assertSame($pixels, TGIFLZWCompressor::decompress($data, 0, 2));
		self::assertSame($pixels, TGIFLZWCompressor::decompress($data, -1, 2));
		self::assertSame($pixels, TGIFLZWCompressor::decompress($data, 400, 2));
		self::assertSame("\x00\x01\x02", TGIFLZWCompressor::decompressUpTo($data, 3, 2));
		self::assertSame('', TGIFLZWCompressor::decompressUpTo($data, -1, 2));
		$this->expectException(TIOException::class);
		$this->expectExceptionMessage('GIF LZW data decodes to more than the 399 bytes it may.');
		TGIFLZWCompressor::decompress($data, 399, 2);
	}

	public function testMissingEndOfInformationDecodesTolerantly()
	{
		$data = str_repeat("\x01\x02\x03\x00", 50);
		$encoded = TGIFLZWCompressor::compress($data, 2);
		// Some encoders rely on the sub-block framing alone; padding after the last full code
		// must not corrupt the decode when EOI is absent.
		$truncated = substr($encoded, 0, -1);
		$decoded = TGIFLZWCompressor::decompress($truncated, 0, 2);
		self::assertSame(substr($data, 0, strlen($decoded)), $decoded, 'A stream cut before EOI decodes its complete codes.');
		self::assertGreaterThan(0, strlen($decoded));
	}

	public function testSymbolBeyondTheCodeSpaceThrows()
	{
		$this->expectException(TIOException::class);
		TGIFLZWCompressor::compress("\x04", 2);   // 4 does not fit 2-bit symbols (0..3)
	}

	public function testSymbolBeyondTheCodeSpaceAfterTheFirstThrows()
	{
		// The check applies to every symbol, not just the first: 4 does not fit 2-bit symbols.
		try {
			TGIFLZWCompressor::compress("\x00\x04", 2);
			self::fail('A symbol beyond the code space is rejected.');
		} catch (TIOException $e) {
			self::assertSame('giflzwcompressor_symbol_invalid', $e->getErrorCode());
		}
	}

	public function testMinCodeSizeOutOfRangeThrows()
	{
		$this->expectException(TIOException::class);
		TGIFLZWCompressor::compress('', 1);
	}

	public function testCorruptCodeThrows()
	{
		// Clear (4) then 7 at width 3: 7 is beyond the dictionary (next is 6) and not the KwKwK code.
		// LSB-first: bits 001|111 -> byte 0b00111100 = 0x3C.
		$this->expectException(TIOException::class);
		TGIFLZWCompressor::decompress("\x3C", 0, 2);
	}

	public function testCorruptCodeAfterAFirstSymbolThrows()
	{
		// Clear (4), pixel 0, then 7 at width 3: with a previous code in hand, 7 is still
		// beyond the dictionary (next is 6) and is not the encoder's just-added entry.
		// LSB-first: 4, 0, 7 over 3-bit codes pack to C4 01.
		try {
			TGIFLZWCompressor::decompress("\xC4\x01", 0, 2);
			self::fail('A code beyond the dictionary is rejected.');
		} catch (TIOException $e) {
			self::assertSame('lzwcompressor_code_invalid', $e->getErrorCode());
		}
	}

	public function testDecodesGdProducedImageData()
	{
		if (!extension_loaded('gd')) {
			self::markTestSkipped('The gd extension is not available.');
		}
		$im = imagecreate(63, 47);
		for ($i = 0; $i < 7; $i++) {
			imagecolorallocate($im, $i * 30, 255 - $i * 25, $i * 11);
		}
		for ($y = 0; $y < 47; $y++) {
			for ($x = 0; $x < 63; $x++) {
				imagesetpixel($im, $x, $y, ($x * 7 + $y * 3) % 7);
			}
		}
		ob_start();
		imagegif($im);
		[$w, $h, $mcs, $lzw] = $this->parseGif((string) ob_get_clean());

		$want = '';
		for ($y = 0; $y < $h; $y++) {
			for ($x = 0; $x < $w; $x++) {
				$want .= chr(imagecolorat($im, $x, $y));
			}
		}
		self::assertSame($want, TGIFLZWCompressor::decompress($lzw, 0, $mcs), 'The codec decodes a real GD-encoded image.');
	}

	public function testGdDecodesOurEncoding()
	{
		if (!extension_loaded('gd')) {
			self::markTestSkipped('The gd extension is not available.');
		}
		$w = 40;
		$h = 30;
		$indexes = '';
		for ($y = 0; $y < $h; $y++) {
			for ($x = 0; $x < $w; $x++) {
				$indexes .= chr(($x + $y) % 4);
			}
		}
		$gif = 'GIF89a' . pack('v', $w) . pack('v', $h) . chr(0x80 | 0x01) . chr(0) . chr(0)
			. "\x00\x00\x00\xFF\x00\x00\x00\xFF\x00\xFF\xFF\x00"                          // a 4-color table
			. "\x2C" . pack('v', 0) . pack('v', 0) . pack('v', $w) . pack('v', $h) . chr(0)
			. chr(2);
		foreach (str_split(TGIFLZWCompressor::compress($indexes, 2), 255) as $block) {
			$gif .= chr(strlen($block)) . $block;
		}
		$gif .= "\x00\x3B";

		$im = imagecreatefromstring($gif);
		self::assertNotFalse($im, 'GD accepts the composed GIF.');
		for ($y = 0; $y < $h; $y++) {
			for ($x = 0; $x < $w; $x++) {
				self::assertSame(($x + $y) % 4, imagecolorat($im, $x, $y), "pixel {$x},{$y}");
			}
		}
	}

	//
	// ─── A minimum code size of 1 ────────────────────────────────────────────
	//

	/**
	 * Packs codes least-significant-bit first, each at the width given with it.
	 * @param array<int, array{0: int, 1: int}> $codes Each code and its width in bits.
	 */
	private function pack(array $codes): string
	{
		$bits = 0;
		$count = 0;
		$out = '';
		foreach ($codes as [$code, $width]) {
			$bits |= $code << $count;
			for ($count += $width; $count >= 8; $count -= 8) {
				$out .= chr($bits & 0xFF);
				$bits >>= 8;
			}
		}
		return $count > 0 ? $out . chr($bits & 0xFF) : $out;
	}

	/**
	 * Encodes two-color pixels at a minimum code size of 1 with no code but the pixels'
	 * own, widening where a decoder of one of the two readings does.
	 * @param string $pixels The pixel indexes, each 0 or 1.
	 * @param bool $widensAtFirst Whether the width grows after the first code (giflib,
	 *   ImageIO) or once the first entry is added (GD, ImageMagick).
	 */
	private function sizeOneData(string $pixels, bool $widensAtFirst): string
	{
		$codes = [[2, 2]];   // the clear code
		$width = 2;
		$next = 4;
		foreach (str_split($pixels) as $count => $pixel) {
			$codes[] = [ord($pixel), $width];
			if ($count >= 1) {
				$next++;
			}
			if (($count >= 1 || $widensAtFirst) && $next >= (1 << $width)) {
				$width++;
			}
		}
		$codes[] = [3, $width];   // the end code
		return $this->pack($codes);
	}

	public function testAMinimumCodeSizeOfOneIsDecodedAsGdReadsIt()
	{
		// Clear (2), 0, 1, then 1, 0 and the end code a bit wider: the first free code is
		// 4, which the two-bit width cannot hold, and GD reads wider once it is assigned.
		$data = $this->pack([[2, 2], [0, 2], [1, 2], [1, 3], [0, 3], [3, 3]]);
		self::assertSame("\x00\x01\x01\x00", TGIFLZWCompressor::decompress($data, 0, 1));
		self::assertSame($data, $this->sizeOneData("\x00\x01\x01\x00", false));

		// Long enough for the width to grow again, and again.
		$pixels = '';
		for ($i = 0; $i < 300; $i++) {
			$pixels .= chr((($i * 5) >> 1) & 1);
		}
		self::assertSame($pixels, TGIFLZWCompressor::decompress($this->sizeOneData($pixels, false), 0, 1));

		// It is read, and never written: the format has no code size under 2.
		self::assertSame(1, TGIFLZWCompressor::MinReadCodeSize);
		try {
			TGIFLZWCompressor::decompress("\x00", 0, 0);
			self::fail('a minimum code size of 0 was read');
		} catch (TIOException $e) {
			self::assertSame("GIF LZW minimum code size '0' must be between 1 and 8.", $e->getMessage());
		}
		try {
			TGIFLZWCompressor::compress('', 1);
			self::fail('a minimum code size of 1 was written');
		} catch (TIOException $e) {
			self::assertSame("GIF LZW minimum code size '1' must be between 2 and 8.", $e->getMessage());
		}
	}

	//
	// ─── The end code is read at the width a decoder has by then ────────────
	//

	public function testTheEndCodeIsWrittenAtTheWidthADecoderReadsItAt()
	{
		// Three pixels at code size 2: clear, 0, 1, 2 fill the three-bit codes -- the
		// decoder has gained entries 6 and 7 -- so the end code is read four bits wide.
		// Written three bits wide, as it was, a decoder took the bit after it into the
		// code, and what followed the data decided what it read.
		$encoded = TGIFLZWCompressor::compress("\x00\x01\x02", 2);
		self::assertSame($this->pack([[4, 3], [0, 3], [1, 3], [2, 3], [5, 4]]), $encoded);

		// Whatever follows the data, it ends where its end code does.
		foreach ([2, 3, 5, 8] as $size) {
			for ($n = 1; $n <= 40; $n++) {
				$pixels = '';
				for ($i = 0; $i < $n; $i++) {
					$pixels .= chr(($i * 3 + ($i >> 2)) % (1 << $size));
				}
				$encoded = TGIFLZWCompressor::compress($pixels, $size);
				self::assertSame(
					[strlen($encoded), '', strlen($encoded) + 1, $n],
					self::measured($encoded . "\xFF", $size),
					"size={$size} n={$n}"
				);
				self::assertSame($pixels, TGIFLZWCompressor::decompress($encoded . "\xFF", 0, $size), "size={$size} n={$n}");
			}
		}
	}

	//
	// ─── Where the picture ends in its data ──────────────────────────────────
	//

	/**
	 * Measures data, and answers where the picture ends in it without the indexes it uses.
	 * @param mixed ...$arguments What {@see TGIFLZWCompressor::measure()} is given.
	 * @return array<int, int|string> The first four things it answers.
	 */
	private static function measured(mixed ...$arguments): array
	{
		return array_slice(TGIFLZWCompressor::measure(...$arguments), 0, 4);
	}

	public function testMeasureFindsTheEndCodeInDataHeldInPieces()
	{
		$pixels = '';
		for ($i = 0; $i < 5000; $i++) {
			$pixels .= chr(($i * 31 + ($i >> 3)) & 0xFF);
		}
		$encoded = TGIFLZWCompressor::compress($pixels, 8);
		$length = strlen($encoded);

		// Data that ends itself, and nothing after it.
		self::assertSame([$length, '', $length, 5000], self::measured($encoded));
		self::assertSame([$length, '', $length, 5000], self::measured($encoded, 8, 5000));

		// The same with bytes after the end code, whole or in pieces of any length: the
		// pieces after the end are counted and not read.
		$tail = 'SECRET after the end code';
		foreach ([1, 2, 7, 255] as $piece) {
			self::assertSame(
				[$length, '', $length + strlen($tail), 5000],
				self::measured(str_split($encoded . $tail, $piece), 8, 5000),
				"pieces of {$piece}"
			);
		}

		// Data that runs out with no end code holds nothing after its picture.
		$short = substr($encoded, 0, 100);
		[$keep, $end, $total] = self::measured($short);
		self::assertSame([100, '', 100], [$keep, $end, $total]);
		self::assertSame([0, '', 0, 0], self::measured(''));
		self::assertSame([0, '', 0, 0], self::measured([]));
	}

	public function testMeasureCutsDataThatGoesOnPastItsPixels()
	{
		$pixels = '';
		for ($i = 0; $i < 3000; $i++) {
			$pixels .= chr(($i * 7 + ($i >> 4)) & 0x0F);
		}
		$encoded = TGIFLZWCompressor::compress($pixels, 4);

		// A frame of fewer pixels than the data decodes to: a decoder stops at its last
		// pixel, and the data is cut at the code after it and given an end code there.
		self::assertLessThan(strlen($encoded) - 100, self::measured($encoded, 4, 500)[0]);
		foreach ([1, 2, 17, 500, 2999] as $limit) {
			foreach ([1, 3, 4096] as $piece) {
				[$keep, $end, $total, $decoded] = self::measured(str_split($encoded, $piece), 4, $limit);
				$cut = substr($encoded, 0, $keep) . $end;
				self::assertSame(strlen($encoded), $total);
				self::assertGreaterThanOrEqual($limit, $decoded);
				self::assertLessThanOrEqual(strlen($encoded), strlen($cut), "limit={$limit}");
				self::assertSame(substr($pixels, 0, $limit), TGIFLZWCompressor::decompressUpTo($cut, $limit, 4), "limit={$limit}");
				self::assertSame(substr($pixels, 0, $decoded), TGIFLZWCompressor::decompress($cut, 0, 4), "limit={$limit}");
				// Cut once, it ends itself: there is nothing to cut a second time.
				self::assertSame([strlen($cut), '', strlen($cut), $decoded], self::measured($cut, 4, $limit));
			}
		}

		// A frame of no pixels has no code of its own: the clear code and the end code
		// are all that is its data's.
		self::assertSame([1, '', 2, 0], self::measured("\x2C\xFF", 2, 0));   // clear, end
		self::assertSame([0, "\x05", 2, 0], self::measured("\x04\xFF", 2, 0));   // pixel 0 at once
	}

	public function testMeasureKeepsClearCodesBeforeAnEndCodeAndCutsThemBeforeAnythingElse()
	{
		// Clear, pixel 0, clear, clear, end: an encoder may clear before it ends.
		$data = $this->pack([[4, 3], [0, 3], [4, 3], [4, 3], [5, 3]]);
		self::assertSame([2, '', 3, 1], self::measured($data . "\xAA", 2, 1));

		// Clear, pixel 0, clear, clear, pixel 1: the picture ended before the first of the
		// clear codes that follow its last pixel, whatever comes after them.
		$data = $this->pack([[4, 3], [0, 3], [4, 3], [4, 3], [1, 3], [5, 3]]);
		[$keep, $end, $total, $decoded] = self::measured($data, 2, 1);
		self::assertSame([0, 3, 1], [$keep, $total, $decoded]);
		self::assertSame($this->pack([[4, 3], [0, 3], [5, 3]]), substr($data, 0, $keep) . $end);
	}

	public function testMeasureCutsDataAtACodeNoDictionaryHolds()
	{
		// A code the dictionary has not reached before the picture is whole is no end of it:
		// GD reads on and shows what follows, so the data is the picture's up to its last
		// pixel.  Clear, 0, 0, then 6, the entry just added (two pixels), then 9, which is
		// none and to GD the string before and a pixel more: three.
		$data = $this->pack([[4, 3], [0, 3], [0, 3], [6, 3], [9, 4], [1, 4], [0, 4], [5, 4]]);
		self::assertSame([strlen($data), '', strlen($data), 9, [0, 1], true], TGIFLZWCompressor::measure($data, 2));
		self::assertSame([strlen($data), '', strlen($data), 9], self::measured(str_split($data, 1), 2, 100));
		[$keep, $end, , $decoded, $used, $lost] = TGIFLZWCompressor::measure($data . 'SECRET', 2, 8);
		self::assertSame([8, [0, 1], true], [$decoded, $used, $lost]);
		self::assertSame($this->pack([[4, 3], [0, 3], [0, 3], [6, 3], [9, 4], [1, 4], [5, 4]]), substr($data, 0, $keep) . $end);

		// Of a frame of four pixels the picture is whole before that code, and ends there:
		// what comes before it is kept to the bit, and ended.
		[$keep, $end, $total, $decoded] = self::measured($data, 2, 4);
		self::assertSame([strlen($data), 4], [$total, $decoded]);
		self::assertFalse(TGIFLZWCompressor::measure($data, 2, 4)[5], 'no pixel comes from that code');
		$cut = substr($data, 0, $keep) . $end;
		self::assertSame($this->pack([[4, 3], [0, 3], [0, 3], [6, 3], [5, 4]]), $cut);
		self::assertSame("\x00\x00\x00\x00", TGIFLZWCompressor::decompress($cut, 0, 2));

		// The cut may fall in a piece before the one the code was found in.
		foreach ([1, 2] as $piece) {
			self::assertSame([$keep, $end, $total, $decoded], self::measured(str_split($data, $piece), 2, 4));
		}

		// A cut on a byte boundary takes nothing of the byte after it: two four-bit codes,
		// clear (8) and pixel 0, then 15.
		self::assertSame([1, "\x09", 2, 1], self::measured("\x08\x0F", 3, 1));
	}

	public function testMeasureReadsOnPastACodeNoDictionaryHoldsAsGdDoes()
	{
		// Codes of a minimum code size of 2 (4 clears and 5 ends, entries begin at 6), how many
		// of them GD draws the picture from, and the pixels they come to.  Each was
		// checked against the pixels GD draws.
		$cases = [
			'alone after a clear code it is one pixel' => [[4, 7, 0, 1, 1, 1], 4, 3, 3],
			'after a string it is that and a pixel more' => [[4, 0, 1, 6, 11, 1, 1], 5, 7, 7],
			'an entry on a place with nothing is two pixels and its own' => [[4, 0, 0, 0, 12, 0, 9, 1, 1], 7, 9, 9],
			'and on a place that has gained an entry what that is' => [[4, 0, 0, 0, 10, 8, 1, 9, 1, 1], 8, 12, 12],
			'through every entry between' => [[4, 0, 0, 0, 12, 0, 9, 8, 1, 11, 1, 1], 10, 17, 17],
			'an entry on itself is where GD gives up' => [[4, 7, 7, 7, 7, 1, 1, 1], 5, 7, 99],
			'a clear code brings it back to what all read' => [[4, 7, 0, 4, 1, 1, 6, 1, 1], 7, 6, 6],
			'an end code ends it' => [[4, 7, 0, 5], 3, 2, 99],
			'the next to be made is one too with nothing before it' => [[4, 6, 0, 1, 1], 4, 3, 3],
			'an entry used again is as long as it was' => [[4, 7, 6, 6, 1, 1, 1], 6, 9, 9],
			'what follows a clear code rests on nothing before it' => [[4, 6, 4, 0, 1, 6, 1, 1], 7, 6, 6],
		];
		$expected = [];
		$measured = [];
		foreach ($cases as $what => [$codes, $kept, $decoded, $pixels]) {
			$data = $this->stream($codes) . 'SECRET';
			[$keep, $end, $total, $out, , $lost] = TGIFLZWCompressor::measure($data, 2, $pixels);
			$expected[$what] = [bin2hex($this->stream([...array_slice($codes, 0, $kept), 5])), $decoded, strlen($data), true];
			$measured[$what] = [bin2hex(substr($data, 0, (int) $keep) . $end), $out, $total, $lost];
		}
		self::assertSame($expected, $measured);

		// Data that runs out with its last pixel is the picture's to its end, like any other.
		$data = $this->stream([4, 7, 0, 1]);   // and four bits of zeros, a pixel more
		self::assertSame([2, '', 2, 4, [0, 1], true], TGIFLZWCompressor::measure($data, 2, 4));

		// GD draws a pixel for the second of two clear codes, and the entry on it is two more.
		$codes = [[4, 3], [7, 3], [4, 3], [4, 3], [0, 3], [6, 3]];
		$data = $this->pack([...$codes, [1, 4], [1, 4], [1, 4]]);
		[$keep, $end, , $decoded] = TGIFLZWCompressor::measure($data, 2, 6);
		self::assertSame([$this->pack([...$codes, [5, 4]]), 6], [substr($data, 0, $keep) . $end, $decoded]);
		// Past the last pixel it is a clear code like any other, which only the end follows.
		$data = $this->pack([[4, 3], [7, 3], [4, 3], [4, 3], [5, 3]]);
		self::assertSame([strlen($data), '', strlen($data) + 6, 1, [], true], TGIFLZWCompressor::measure($data . 'SECRET', 2, 1));
	}

	public function testMeasureDoesNotSayWhereDataThatStandsForNothingEndsWhereGdCannotBeFollowed()
	{
		// The data runs out before the pixels do.
		$data = $this->stream([4, 7, 0, 1, 1]);
		self::assertSame([null, '', strlen($data), 4, [0, 1], true], TGIFLZWCompressor::measure($data, 2, 5));
		// Two clear codes in a row come before the code: GD reads another code than this one.
		$data = $this->pack([[4, 3], [0, 3], [4, 3], [4, 3], [7, 3], [0, 3], [0, 3]]) . 'KEEP';
		self::assertSame([null, '', strlen($data), 1, [0], true], TGIFLZWCompressor::measure($data, 2, 3));
		// Such a code follows every clear code there is, which no damage does.
		$data = str_repeat($this->pack(array_merge(...array_fill(0, 4, [[4, 3], [7, 3]]))), 400);
		self::assertSame([null, strlen($data), true], [($end = TGIFLZWCompressor::measure($data, 2, 1000))[0], $end[2], $end[5]]);
	}

	public function testMeasureReadsOnPastAsManyClearCodesWithSuchACodeAsTheDataIsLongEnoughFor()
	{
		// Sixteen in data of any length and one more for every sixteen bytes of it; a second
		// such code before the next clear code is not one more.  The clear codes, each with
		// the codes after it, and how many of them there are.
		$cases = [
			'sixteen' => [[4, 7, 7], 16, true],
			'seventeen in under sixteen bytes' => [[4, 7], 17, false],
			'one for every sixteen bytes' => [[4, 7, ...array_fill(0, 34, 0)], 30, true],
			'one for every seven' => [[4, 7, ...array_fill(0, 12, 0)], 40, false],
		];
		$expected = [];
		$measured = [];
		foreach ($cases as $what => [$codes, $times, $followed]) {
			$data = $this->stream(array_merge(...array_fill(0, $times, $codes)));
			$pixels = TGIFLZWCompressor::measure($this->stream([...$codes, 5]), 2)[3] * $times;
			$whole = TGIFLZWCompressor::measure($data, 2, $pixels);
			$expected[$what] = [$followed, true];
			// The bytes are counted through the pieces the data is held in.
			$measured[$what] = [$whole[0] !== null, $whole === TGIFLZWCompressor::measure(str_split($data, 40), 2, $pixels)];
		}
		self::assertSame($expected, $measured);
	}

	/**
	 * Packs the codes of data of a minimum code size of 2, each at the width it is read at.
	 * @param array<int, int> $codes The codes; 4 clears the dictionary and 5 ends the data.
	 * @return string The data.
	 */
	private function stream(array $codes): string
	{
		$packed = [];
		$next = 5;   // the code before no string adds no entry
		$width = 3;
		foreach ($codes as $code) {
			$packed[] = [$code, $width];
			$next = $code === 4 ? 5 : $next + 1;
			$width = $code === 4 ? 3 : $width + (int) ($next >= 1 << $width);
		}
		return $this->pack($packed);
	}


	public function testAStringIsMeasuredAsThePiecesOfItAre()
	{
		// Data held as one string is gone through some kilobytes at a time, and the answer
		// is that of the same data in sub-blocks, wherever the picture ends in it.
		mt_srand(20261222);
		$pixels = '';
		for ($i = 0; $i < 9000; $i++) {
			$pixels .= chr(mt_rand(0, 255));
		}
		$data = TGIFLZWCompressor::compress($pixels, 8) . 'after the end';
		self::assertGreaterThan(8192, strlen($data));
		$wrong = [];
		foreach ([null, 9000, 8999, 3640, 3, 0] as $limit) {
			if (TGIFLZWCompressor::measure($data, 8, $limit) !== TGIFLZWCompressor::measure(str_split($data, 255), 8, $limit)) {
				$wrong[] = $limit;
			}
		}
		self::assertSame([], $wrong);
	}

	public function testAClearCodeEmptiesTheDictionaryAndDoesNotBuildAnother()
	{
		// Clear, 0, 1, 6 (0 1), clear, 0, then 7 or 6: an entry of the dictionary before the
		// clear is none of the one after it, and the next to be made is.
		$codes = [[4, 3], [0, 3], [1, 3], [6, 3], [4, 4], [0, 3]];
		self::assertSame("\x00\x01\x00\x01\x00\x00\x00", TGIFLZWCompressor::decompress($this->pack([...$codes, [6, 3], [5, 3]]), 0, 2));
		$refused = [];
		foreach ([[...$codes, [7, 3]], [...array_slice($codes, 0, 5), [6, 3]]] as $stale) {
			try {
				TGIFLZWCompressor::decompress($this->pack($stale), 0, 2);
			} catch (TIOException $e) {
				$refused[] = $e->getMessage();
			}
		}
		self::assertSame([
			"LZW data contains code '7' but the dictionary extends only to code '6'.",
			"LZW data contains code '6' but the dictionary extends only to code '6'.",
		], $refused);

		// The roots are made once for the data: made again for each clear code, a megabyte
		// of clear codes was three seconds of work for a picture of one pixel.
		$counting = new class () extends TGIFLZWCompressor {
			public static int $built = 0;

			protected static function baseDictionary(int $clear): array
			{
				self::$built++;
				return parent::baseDictionary($clear);
			}
		};
		self::assertSame("\x00", $counting::decompressUpTo($this->pack([...array_fill(0, 200, [4, 3]), [0, 3], [5, 3]]), 1, 2));
		self::assertSame(1, $counting::$built);
	}

	public function testMeasureWalksAFullDictionaryAndEveryWidth()
	{
		// Noise fills the dictionary long before the encoder clears it, so the walk goes
		// through every width, a full dictionary and the clear codes that empty it.
		mt_srand(20261201);
		$pixels = '';
		for ($i = 0; $i < 40000; $i++) {
			$pixels .= chr(mt_rand(0, 255));
		}
		$encoded = TGIFLZWCompressor::compress($pixels, 8);
		self::assertSame([strlen($encoded), '', strlen($encoded) + 3, 40000], self::measured($encoded . 'end', 8, 40000));

		// A decoder that meets no clear code goes on with the dictionary it has: codes of
		// one pixel each, five thousand of them, fill it and are read to the last.
		$codes = [[256, 9]];
		$width = 9;
		for ($i = 0; $i < 5000; $i++) {
			$codes[] = [$i & 0xFF, $width];
			if ($i >= 1 && 258 + $i === (1 << $width) && $width < 12) {
				$width++;
			}
		}
		$codes[] = [257, 12];
		$data = $this->pack($codes);
		self::assertSame([strlen($data), '', strlen($data) + 1, 5000], self::measured($data . '!', 8));
		self::assertSame(5000, strlen(TGIFLZWCompressor::decompress($data, 0, 8)));
	}

	public function testMeasureNamesTheIndexesThePictureIsDrawnIn()
	{
		// Every index a code decodes to is the first of a code decoded at or before it, so
		// the first indexes of the codes are the colors of the picture: the same set the
		// pixels decode to, runs (a code its encoder had just added) and a full dictionary
		// among them, and only the pixels the frame has.
		$wrong = [];
		foreach ([2 => 300, 4 => 3000, 8 => 9000] as $size => $count) {
			$pixels = '';
			for ($i = 0; $i < $count; $i++) {
				$pixels .= chr(intdiv($i, 7) % 3 === 0 ? 1 : (($i * $i + 3 * $i) % ((1 << $size) - 1)) & ~1);
			}
			$encoded = TGIFLZWCompressor::compress($pixels, $size);
			foreach ([$count, intdiv($count, 3), 1] as $limit) {
				$expected = array_keys(count_chars(substr($pixels, 0, $limit), 1));
				if (TGIFLZWCompressor::measure(str_split($encoded, 255), $size, $limit)[4] !== $expected) {
					$wrong[] = "size $size, $limit pixels";
				}
			}
		}
		self::assertSame([], $wrong);
		self::assertSame([], TGIFLZWCompressor::measure(TGIFLZWCompressor::compress('', 2), 2)[4]);
		self::assertSame([3], TGIFLZWCompressor::measure(TGIFLZWCompressor::compress(str_repeat("\x03", 40), 2), 2)[4]);
	}

	public function testMeasureReadsAMinimumCodeSizeOfOneEitherWay()
	{
		$pixels = '';
		for ($i = 0; $i < 200; $i++) {
			$pixels .= chr((($i * 5) >> 1) & 1);
		}
		$gd = $this->sizeOneData($pixels, false);
		$giflib = $this->sizeOneData($pixels, true);
		self::assertNotSame($gd, $giflib);

		// Each is read to its end code by the reading it was written for,
		self::assertSame([strlen($gd), '', strlen($gd) + 4, 200], self::measured($gd . 'tail', 1, 200));
		self::assertSame([strlen($giflib), '', strlen($giflib) + 4, 200], self::measured($giflib . 'tail', 1, 200, true));
		// and by the other is another picture, which does not come to that end.
		self::assertNotSame([strlen($giflib), ''], array_slice(self::measured($giflib . 'tail', 1, 200), 0, 2));
		self::assertNotSame([strlen($gd), ''], array_slice(self::measured($gd . 'tail', 1, 200, true), 0, 2));

		// At every other code size the two readings are one.
		$encoded = TGIFLZWCompressor::compress($pixels, 2);
		self::assertSame(TGIFLZWCompressor::measure($encoded, 2), TGIFLZWCompressor::measure($encoded, 2, null, true));

		self::expectException(TIOException::class);
		TGIFLZWCompressor::measure('', 9);
	}

	/**
	 * Extracts the first image block from a GIF: width, height, LZW minimum code size, and
	 * the de-blocked LZW bytes.
	 * @param string $gif The GIF file bytes.
	 * @return array{0: int, 1: int, 2: int, 3: string} Width, height, min code size, LZW data.
	 */
	private function parseGif(string $gif): array
	{
		$p = 6;
		$w = unpack('v', $gif, $p)[1];
		$h = unpack('v', $gif, $p + 2)[1];
		$flags = ord($gif[$p + 4]);
		$p += 7;
		if ($flags & 0x80) {
			$p += 3 * (2 << ($flags & 0x07));
		}
		while (true) {
			$b = ord($gif[$p]);
			if ($b === 0x21) {                       // an extension block: label + sub-blocks
				$p += 2;
				while (($n = ord($gif[$p])) !== 0) {
					$p += 1 + $n;
				}
				$p++;
				continue;
			}
			if ($b === 0x2C) {                       // the image descriptor
				$iflags = ord($gif[$p + 9]);
				$p += 10;
				if ($iflags & 0x80) {
					$p += 3 * (2 << ($iflags & 0x07));
				}
				$mcs = ord($gif[$p++]);
				$lzw = '';
				while (($n = ord($gif[$p])) !== 0) {
					$lzw .= substr($gif, $p + 1, $n);
					$p += 1 + $n;
				}
				return [$w, $h, $mcs, $lzw];
			}
			self::fail('No image block found in the GIF.');
		}
	}
}
