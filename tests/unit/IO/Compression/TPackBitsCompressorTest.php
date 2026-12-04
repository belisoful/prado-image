<?php

use Prado\IO\Compression\TPackBitsCompressor;

class TPackBitsCompressorTest extends PHPUnit\Framework\TestCase
{
	public function testEmpty()
	{
		self::assertSame('', TPackBitsCompressor::compress(''));
		self::assertSame('', TPackBitsCompressor::decompress(''));
	}

	public function testKnownRepeat()
	{
		// 3x 'A' -> header (257-3)=254 then 'A'
		self::assertSame(chr(254) . 'A', TPackBitsCompressor::compress('AAA'));
		self::assertSame('AAA', TPackBitsCompressor::decompress(chr(254) . 'A'));
	}

	public function testKnownLiteral()
	{
		self::assertSame(chr(2) . 'ABC', TPackBitsCompressor::compress('ABC'));
		self::assertSame('ABC', TPackBitsCompressor::decompress(chr(2) . 'ABC'));
	}

	public function testNoOpHeaderSkipped()
	{
		self::assertSame('', TPackBitsCompressor::decompress(chr(128)));
	}

	public function testRoundTripMixed()
	{
		$data = 'AAAAABCDEEEEEEFG' . str_repeat('Z', 300) . PseudoRandomBytes::bytes(500, 'packbits-1');
		self::assertSame($data, TPackBitsCompressor::decompress(TPackBitsCompressor::compress($data)));
	}

	public function testRoundTripAllBytes()
	{
		$data = '';
		for ($i = 0; $i < 256; $i++) {
			$data .= str_repeat(chr($i), $i % 5 + 1);
		}
		self::assertSame($data, TPackBitsCompressor::decompress(TPackBitsCompressor::compress($data)));
	}

	public function testRunLongerThanMaxSplits()
	{
		$data = str_repeat('Q', 300);   // > 128, must split into multiple repeat packets
		self::assertSame($data, TPackBitsCompressor::decompress(TPackBitsCompressor::compress($data)));
	}

	public function testMeasureFindsWhereTheDecodingOfALengthStops()
	{
		// PackBits has no code to end it: the data a strip is decoded from ends with the
		// packet that completes its rows, and what follows is read by no decoder.
		$text = 'abc' . str_repeat('Z', 40) . 'defg';
		$data = TPackBitsCompressor::compress($text);
		$length = strlen($text);
		self::assertSame(strlen($data), TPackBitsCompressor::measure($data, $length));
		self::assertSame(strlen($data), TPackBitsCompressor::measure($data . 'SECRET-after', $length));
		self::assertSame(strlen($data), TPackBitsCompressor::measure($data, $length + 100), 'data that runs out is all used');
		$used = TPackBitsCompressor::measure($data, 5);
		self::assertLessThan(strlen($data), $used);
		self::assertSame('abcZZ', TPackBitsCompressor::decompress(substr($data, 0, $used), 5));
		self::assertSame(0, TPackBitsCompressor::measure($data, 0));
		// The header that stands for nothing is gone past, and a packet cut short is used
		// as far as it goes.
		self::assertSame(4, TPackBitsCompressor::measure("\x80\x80\x00a" . 'SECRET', 1));
		self::assertSame(3, TPackBitsCompressor::measure("\x05ab", 6));
		self::assertSame(1, TPackBitsCompressor::measure("\xFE", 3));
	}
}
