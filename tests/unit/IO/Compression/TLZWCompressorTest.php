<?php

use Prado\Exceptions\TIOException;
use Prado\IO\Compression\TLZWCompressor;
use Prado\IO\Compression\TLZWDecoder;

class TLZWCompressorTest extends PHPUnit\Framework\TestCase
{
	private function roundTrip(string $data): void
	{
		$encoded = TLZWCompressor::compress($data);
		self::assertSame($data, TLZWCompressor::decompress($encoded), 'round-trip for ' . strlen($data) . ' bytes');
	}

	public function testEmpty()
	{
		$this->roundTrip('');
	}

	public function testSingleByte()
	{
		$this->roundTrip('A');
	}

	public function testShortText()
	{
		$this->roundTrip('TOBEORNOTTOBEORTOBEORNOT');
	}

	public function testRepetitive()
	{
		$this->roundTrip(str_repeat('AB', 1000));
	}

	public function testCrossesNineToTenBits()
	{
		// enough distinct sequences to grow past 9 bits
		$this->roundTrip(str_repeat('abcdefghijklmnopqrstuvwxyz0123456789', 50));
	}

	public function testCrossesAllWidthsAndClears()
	{
		// 64 KB of pseudo-random + structured data forces 9->10->11->12 growth and clears
		$data = '';
		for ($i = 0; $i < 8192; $i++) {
			$data .= pack('N', $i * 2654435761 & 0xFFFFFFFF);
		}
		$this->roundTrip($data);
	}

	public function testRandomBytes()
	{
		$this->roundTrip(PseudoRandomBytes::bytes(20000, 'lzw-1'));
	}

	public function testAllByteValues()
	{
		$data = '';
		for ($i = 0; $i < 256; $i++) {
			$data .= chr($i);
		}
		$this->roundTrip(str_repeat($data, 40));
	}

	public function testCompressesRepetitiveData()
	{
		$data = str_repeat('PRADO', 2000);
		self::assertLessThan(strlen($data), strlen(TLZWCompressor::compress($data)));
	}

	public function testInvalidCodeAfterAFirstSymbolThrows()
	{
		// 9-bit codes MSB-first: Clear (256), 'A' (65), then 300 - beyond the dictionary (next is 258).
		$bits = str_pad(decbin(256), 9, '0', STR_PAD_LEFT)
			. str_pad(decbin(65), 9, '0', STR_PAD_LEFT)
			. str_pad(decbin(300), 9, '0', STR_PAD_LEFT);
		$bytes = '';
		foreach (str_split(str_pad($bits, (int) ceil(strlen($bits) / 8) * 8, '0'), 8) as $octet) {
			$bytes .= chr(bindec($octet));
		}
		$this->expectException(TIOException::class);
		TLZWCompressor::decompress($bytes);
	}

	public function testInvalidFirstCodeThrows()
	{
		// Clear (256) then 258 as the very first data code; no dictionary entry can exist yet.
		$bits = str_pad(decbin(256), 9, '0', STR_PAD_LEFT) . str_pad(decbin(258), 9, '0', STR_PAD_LEFT);
		$bytes = '';
		foreach (str_split(str_pad($bits, 24, '0'), 8) as $octet) {
			$bytes .= chr(bindec($octet));
		}
		$this->expectException(TIOException::class);
		TLZWCompressor::decompress($bytes);
	}

	/**
	 * Packs codes the way a TIFF stores them: most significant bit first, the width
	 * growing a code early.
	 * @param int[] $codes The codes; a clear code resets the width as a decoder does.
	 * @return string The LZW bytes.
	 */
	private function packed(array $codes): string
	{
		$out = '';
		$buffer = 0;
		$bits = 0;
		$width = 9;
		$next = 258;
		$first = true;
		foreach ($codes as $code) {
			$buffer = ($buffer << $width) | $code;
			$bits += $width;
			while ($bits >= 8) {
				$bits -= 8;
				$out .= chr(($buffer >> $bits) & 0xFF);
			}
			$buffer &= (1 << $bits) - 1;
			if ($code === 256) {
				[$width, $next, $first] = [9, 258, true];
			} elseif ($code !== 257 && !$first) {
				$next = min(4096, $next + 1);
				$width += $next + 1 === (1 << $width) && $width < 12 ? 1 : 0;
			} else {
				$first = false;
			}
		}
		return $bits > 0 ? $out . chr(($buffer << (8 - $bits)) & 0xFF) : $out;
	}

	public function testDecompressRefusesWhatDecodesPastItsMaximum()
	{
		// The compressor contract: a positive maximum bounds the result and more throws;
		// zero or less is no limit.  A length a format states is decompressUpTo()'s, which cuts.
		$text = str_repeat('TOBEORNOT', 50);
		$data = TLZWCompressor::compress($text);
		self::assertSame($text, TLZWCompressor::decompress($data));
		self::assertSame($text, TLZWCompressor::decompress($data, -1));
		self::assertSame($text, TLZWCompressor::decompress($data, strlen($text)));
		self::assertSame('TOBEO', TLZWCompressor::decompressUpTo($data, 5));
		self::assertSame('', TLZWCompressor::decompressUpTo($data, -1));
		$this->expectException(TIOException::class);
		$this->expectExceptionMessage('LZW data decodes to more than the 449 bytes it may.');
		TLZWCompressor::decompress($data, strlen($text) - 1);
	}

	public function testMeasureFindsWhereTheDecodingOfALengthStops()
	{
		// What a strip holds after the codes its rows are decoded from is read by no
		// decoder: measured, it can be told from the picture and taken away.
		$text = 'TOBEORNOTTOBEORTOBEORNOT' . str_repeat('A', 9);   // repeats, and a code for the entry being made
		$data = TLZWCompressor::compress($text);
		$length = strlen($text);
		self::assertSame(strlen($data), TLZWCompressor::measure($data, $length), 'through the code that ends it');
		self::assertSame(strlen($data), TLZWCompressor::measure($data . 'SECRET-after', $length));
		self::assertSame(strlen($data), TLZWCompressor::measure($data, $length + 100), 'data that ends itself early is all used');

		// Asked for less, the codes that follow are no part of it; and the bytes that are
		// decode to what was asked for.
		$used = TLZWCompressor::measure($data, 5);
		self::assertLessThan(strlen($data), $used);
		self::assertSame('TOBEO', TLZWCompressor::decompressUpTo(substr($data, 0, $used), 5));
		self::assertSame(0, TLZWCompressor::measure($data, 0), 'nothing asked for uses nothing');

		// With no code to end it, the data is used to the code that completes the length.
		$open = $this->packed([256, 65, 66, 67]);
		self::assertSame('ABC', TLZWCompressor::decompress($open));
		self::assertSame(strlen($open), TLZWCompressor::measure($open, 3));
		self::assertSame(strlen($open), TLZWCompressor::measure($open, 9), 'and to its end where it runs out first');
		self::assertSame(strlen($open), TLZWCompressor::measure($open . "\0\0", 3), 'a code past the length is no part of it');
		// A clear code before the end is the encoder's own, and is gone past.
		$cleared = $this->packed([256, 65, 66, 256, 257]);
		self::assertSame(strlen($cleared), TLZWCompressor::measure($cleared . 'SECRET', 2));

		// A code beyond the dictionary has no reading, first or later.
		self::assertNull(TLZWCompressor::measure($this->packed([256, 300]), 10));
		self::assertNull(TLZWCompressor::measure($this->packed([256, 65, 300]), 10));
	}

	public function testMeasureFollowsAFullDictionaryThroughEveryWidth()
	{
		// Every code after the first names the entry about to be made, each a byte longer
		// than the last, until the dictionary is full; then its last entry, again and again.
		$codes = [256, 0, ...range(258, 4095), 4095, 4095, 4095, 257];
		$data = $this->packed($codes);
		$length = strlen(TLZWCompressor::decompress($data));
		self::assertGreaterThan(7000000, $length);
		self::assertSame(strlen($data), TLZWCompressor::measure($data . 'SECRET', $length));
		self::assertSame(strlen($data), TLZWCompressor::measure($data . 'SECRET', PHP_INT_MAX), 'nothing is decoded to measure it');
	}

	public function testTheEndCodeIsWrittenAtTheWidthADecoderReadsItAt()
	{
		// A decoder gains an entry from the last code as from any other: where that is the
		// entry the codes widen at, the end code is a bit wider.  Written narrower, it was
		// read as another code, or as none, and the data decoded to more than went in or
		// was refused.  Text of no repeats is a code a byte, so every width is crossed.
		mt_srand(20261222);
		$text = '';
		for ($i = 0; $i < 5000; $i++) {
			$text .= chr(mt_rand(0, 255));
		}
		$wrong = [];
		foreach ([0, 1, 2, ...range(250, 258), ...range(760, 775), ...range(1780, 1800), ...range(3830, 3850), ...range(4180, 4200)] as $length) {
			$data = TLZWCompressor::compress(substr($text, 0, $length));
			if (TLZWCompressor::decompress($data) !== substr($text, 0, $length) || ($length > 0 && TLZWCompressor::measure($data, $length) !== strlen($data))) {
				$wrong[] = $length;
			}
		}
		self::assertSame([], $wrong);

		// What was written before with the narrower end code is read by the length its
		// format states, as strips are: 254 codes, and the end in nine bits for ten.
		$codes = [256, ...range(0, 253)];
		$bits = implode('', array_map(static fn (int $code): string => sprintf('%09b', $code), [...$codes, 257]));
		$old = implode('', array_map(static fn (string $byte): string => chr(bindec(str_pad($byte, 8, '0'))), str_split($bits, 8)));
		$picture = implode('', array_map(chr(...), range(0, 253)));
		self::assertSame($picture, TLZWCompressor::decompressUpTo($old, 254));
		self::assertNotSame($old, TLZWCompressor::compress($picture));
	}

	public function testAClearCodeEmptiesTheDictionaryAndDoesNotBuildAnother()
	{
		// Clear, A, B, 258 (AB), clear, A, then 258 (the entry being made) or 259 (one of
		// the dictionary before the clear).
		self::assertSame('ABABAAA', TLZWCompressor::decompress($this->packed([256, 65, 66, 258, 256, 65, 258])));
		$refused = [];
		foreach ([[256, 65, 66, 258, 256, 65, 259], [256, 65, 66, 258, 256, 258]] as $stale) {
			try {
				TLZWCompressor::decompress($this->packed($stale));
			} catch (TIOException $e) {
				$refused[] = $e->getMessage();
			}
		}
		self::assertSame([
			"LZW data contains code '259' but the dictionary extends only to code '258'.",
			"LZW data contains code '258' but the dictionary extends only to code '258'.",
		], $refused);

		// The roots are made once for the data: made again for each clear code, a megabyte
		// of clear codes was three seconds of work for a strip of eight rows.
		$counting = new class () extends TLZWDecoder {
			public int $built = 0;

			protected function resetDictionary(): void
			{
				$this->built++;
				parent::resetDictionary();
			}
		};
		self::assertSame('A', $counting->add($this->packed([...array_fill(0, 200, 256), 65])) . $counting->add($this->packed([])));
		self::assertSame(1, $counting->built);
	}
}
