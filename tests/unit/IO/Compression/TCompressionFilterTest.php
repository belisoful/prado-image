<?php

use Prado\Exceptions\TInvalidDataValueException;
use Prado\Exceptions\TIOException;
use Prado\IO\Compression\THorizontalPredictorFilter;
use Belisoful\Image\Compression\LZWCompressor;
use Prado\IO\Compression\TLZWFilter;
use Belisoful\Image\Compression\PackBitsCompressor;
use Prado\IO\Compression\TPackBitsFilter;
use Belisoful\Image\PNGImage;
use Prado\IO\TStream;

class TCompressionFilterTest extends PHPUnit\Framework\TestCase
{
	protected function setUp(): void
	{
		TPackBitsFilter::registerOnce();
		TLZWFilter::registerOnce();
	}

	public function testBothNamesRegistered()
	{
		self::assertTrue(TPackBitsFilter::isRegistered(TPackBitsFilter::EncodeName));
		self::assertTrue(TPackBitsFilter::isRegistered(TPackBitsFilter::DecodeName));
		self::assertTrue(TLZWFilter::isRegistered(TLZWFilter::EncodeName));
		self::assertTrue(TLZWFilter::isRegistered(TLZWFilter::DecodeName));
	}

	public function testRegisterOnceRegistersASingleNamedDirection()
	{
		TPackBitsFilter::registerOnce(TPackBitsFilter::DecodeName);
		TLZWFilter::registerOnce(TLZWFilter::EncodeName);
		self::assertTrue(TPackBitsFilter::isRegistered(TPackBitsFilter::DecodeName));
		self::assertTrue(TLZWFilter::isRegistered(TLZWFilter::EncodeName));

		// The individually registered names filter in their own direction.
		self::assertSame('ABC', $this->runFilter(TPackBitsFilter::DecodeName, chr(2) . 'ABC', 64));
		self::assertSame(LZWCompressor::compress('ABC'), $this->runFilter(TLZWFilter::EncodeName, 'ABC', 64));
	}

	public function testPackBitsEncodeFilterMatchesCodec()
	{
		$raw = 'AAAAABCDEEEEEE' . str_repeat('Z', 50);
		$s = TStream::fromString($raw);
		$s->appendFilter(TPackBitsFilter::EncodeName, STREAM_FILTER_READ);
		self::assertSame(PackBitsCompressor::compress($raw), $s->getContents());
		$s->close();
	}

	public function testPackBitsDecodeFilterMatchesCodec()
	{
		$raw = 'AAAAABCDEEEEEE' . str_repeat('Z', 50);
		$encoded = PackBitsCompressor::compress($raw);
		$s = TStream::fromString($encoded);
		$s->appendFilter(TPackBitsFilter::DecodeName, STREAM_FILTER_READ);
		self::assertSame($raw, $s->getContents());
		$s->close();
	}

	public function testLZWEncodeThenDecodeFilterRoundTrip()
	{
		$raw = str_repeat('the quick brown fox ', 200) . PseudoRandomBytes::bytes(2000, 'filter-1');

		$enc = TStream::fromString($raw);
		$enc->appendFilter(TLZWFilter::EncodeName, STREAM_FILTER_READ);
		$encoded = $enc->getContents();
		$enc->close();

		self::assertSame(LZWCompressor::compress($raw), $encoded);

		$dec = TStream::fromString($encoded);
		$dec->appendFilter(TLZWFilter::DecodeName, STREAM_FILTER_READ);
		self::assertSame($raw, $dec->getContents());
		$dec->close();
	}

	/**
	 * Runs $data through a read-filter $chunk bytes at a time, forcing the filter to be
	 * invoked over many small buckets so the incremental (unbuffered) state is exercised.
	 * @param string $name
	 * @param string $data
	 * @param int $chunk
	 */
	public function testADecodeFilterStopsAtTheLengthItIsGiven()
	{
		// A kilobyte of compressed zeros stands for a megabyte: read to its end with no
		// ceiling, all of it is what the stream holds.
		$raw = str_repeat("\0", 600000);
		foreach ([TLZWFilter::DecodeName => LZWCompressor::compress($raw), TPackBitsFilter::DecodeName => PackBitsCompressor::compress($raw)] as $name => $encoded) {
			self::assertLessThan(12000, strlen($encoded), $name);
			foreach ([null, [], ['maxLength' => null]] as $none) {
				$whole = TStream::fromString($encoded);
				$whole->appendFilter($name, STREAM_FILTER_READ, $none);
				self::assertSame(600000, strlen($whole->getContents()), $name);
				$whole->close();
			}
			foreach ([0, 1, 4096, 599999, 600000, 700000] as $limit) {
				$bounded = TStream::fromString($encoded);
				$bounded->appendFilter($name, STREAM_FILTER_READ, ['maxLength' => $limit]);
				self::assertSame(str_repeat("\0", min($limit, 600000)), $bounded->getContents(), "$name to $limit");
				$bounded->close();
			}
		}
	}

	public function testADecodeFilterWithNoLengthStopsAtTheInflationCeiling()
	{
		// PHP hands a read filter what its source gives a read at a time, and what that
		// decodes to is held whole, as one bucket, before the caller reads a byte of it:
		// 5 KB of LZW decoded to 28 MB however little was read at a time.  Attached with
		// no length, a decode gives no more than the inflation ceiling, and refuses the
		// data that goes on past it.
		$raw = str_repeat("\0", 600000);
		PNGImage::setMaxInflatedSize(100000);
		try {
			foreach ([TLZWFilter::DecodeName => LZWCompressor::compress($raw), TPackBitsFilter::DecodeName => PackBitsCompressor::compress($raw)] as $name => $encoded) {
				$stream = TStream::fromString($encoded);
				$stream->appendFilter($name, STREAM_FILTER_READ);
				$read = 0;
				try {
					while (!$stream->eof()) {
						$read += strlen($stream->read(8192));
					}
					self::fail("$name decoded past the ceiling");
				} catch (TIOException $e) {
					self::assertSame('compressionfilter_output_too_long', $e->getErrorCode(), $name);
					self::assertStringContainsString('100000 bytes of the inflation ceiling', $e->getMessage());
				}
				self::assertLessThanOrEqual(100000, $read, $name);
				$stream->close();

				// Within it, the data is decoded whole; and a length the caller gives is
				// the caller's, whatever the ceiling.
				$whole = TStream::fromString($encoded);
				$whole->appendFilter($name, STREAM_FILTER_READ, ['maxLength' => 600000]);
				self::assertSame(600000, strlen($whole->getContents()), $name);
				$whole->close();
			}
			PNGImage::setMaxInflatedSize(600000);
			$within = TStream::fromString(LZWCompressor::compress($raw));
			$within->appendFilter(TLZWFilter::DecodeName, STREAM_FILTER_READ);
			self::assertSame(600000, strlen($within->getContents()));
			$within->close();
		} finally {
			PNGImage::setMaxInflatedSize(null);
		}
	}

	public function testAFilterThatRefusedItsDataSaysSoOnce()
	{
		// PHP asks a filter for its end when the stream is let go, wherever that is: the
		// refusal the caller had caught was thrown again there, outside of any catch.
		THorizontalPredictorFilter::registerOnce();
		$raw = str_repeat("\0", 600000);
		$data = [
			TLZWFilter::DecodeName => [LZWCompressor::compress($raw), 'corrupt' => "\x80\x3F\xFF\xFF\xFF"],
			TPackBitsFilter::DecodeName => [PackBitsCompressor::compress($raw)],
		];
		PNGImage::setMaxInflatedSize(100000);
		try {
			foreach ($data as $name => $inputs) {
				foreach ($inputs as $kind => $bytes) {
					foreach ([STREAM_FILTER_WRITE, STREAM_FILTER_READ] as $mode) {
						$handle = fopen('php://memory', 'w+b');
						if ($mode === STREAM_FILTER_READ) {
							fwrite($handle, $bytes);
							rewind($handle);
						}
						stream_filter_append($handle, $name, $mode);
						$thrown = [];
						foreach (['first', 'again'] as $time) {
							try {
								$mode === STREAM_FILTER_READ ? stream_get_contents($handle) : fwrite($handle, $bytes);
							} catch (TIOException $e) {
								$thrown[] = $time;
							}
						}
						fclose($handle);
						self::assertSame('first', $thrown[0] ?? null, "$name, $kind, mode $mode");
						self::assertTrue($mode === STREAM_FILTER_READ || $thrown === ['first', 'again'], "$name, $kind: data written after a refusal is refused");
					}
				}
			}
		} finally {
			PNGImage::setMaxInflatedSize(null);
		}
	}

	public function testAStreamIsItsOwnBytesAfterAFilterIsRefused()
	{
		// A filter that refuses its parameters throws from create(): the framework holds
		// the refusal, tells PHP not to attach the filter, and rethrows it from the attach.
		// Attached from onCreate() as it was, the filter that threw was on the stream,
		// never set up, and no handle was given to remove it with: read through an engine
		// that was never made, the stream ended in an Error at the next read, or at the
		// flush of a write, outside any catch of the caller's.
		THorizontalPredictorFilter::registerOnce();
		$refused = [
			[TLZWFilter::DecodeName, ['maxLength' => -1], TInvalidDataValueException::class],
			[TPackBitsFilter::DecodeName, ['maxLength' => -1], TInvalidDataValueException::class],
			[THorizontalPredictorFilter::DecodeName, ['columns' => 0], TIOException::class],
		];
		foreach ($refused as [$name, $params, $class]) {
			foreach ([STREAM_FILTER_READ, STREAM_FILTER_WRITE] as $mode) {
				$stream = TStream::fromString('the bytes');
				try {
					$stream->appendFilter($name, $mode, $params);
					self::fail("$name was attached");
				} catch (TInvalidDataValueException | TIOException $e) {
					self::assertInstanceOf($class, $e, $name);
				}
				self::assertSame('the bytes', $stream->getContents(), "$name, mode $mode: read after the refusal");
				self::assertSame(5, $stream->write(' more'), "$name, mode $mode: written after the refusal");
				$stream->rewind();
				self::assertSame('the bytes more', $stream->getContents(), "$name, mode $mode");
				$stream->close();
			}
		}
	}

	public function testAFilterRefusesParametersItCannotUse()
	{
		set_error_handler(static function (int $level, string $message): bool {
			throw new \ErrorException($message, 0, $level);
		});
		try {
			$refused = [
				[TLZWFilter::DecodeName, 4096],
				[TLZWFilter::DecodeName, 'a length'],
				[TLZWFilter::DecodeName, ['maxLength' => -1]],
				[TLZWFilter::DecodeName, ['maxLength' => '4096']],
				[TLZWFilter::DecodeName, ['maxLength' => 1.5]],
				[TPackBitsFilter::DecodeName, 4096],
				[TPackBitsFilter::DecodeName, ['maxLength' => -1]],
				[TPackBitsFilter::DecodeName, ['maxLength' => [4096]]],
				// One it does not know is a ceiling misspelt.
				[TLZWFilter::DecodeName, ['maxlength' => 4096]],
				[TPackBitsFilter::DecodeName, ['maxLength' => 4096, 'length' => 1]],
				[TPackBitsFilter::EncodeName, [4096]],
				// Nothing is bounded in what is compressed: a ceiling there would be believed in.
				[TLZWFilter::EncodeName, ['maxLength' => 4096]],
				[TPackBitsFilter::EncodeName, ['maxLength' => 4096]],
			];
			foreach ($refused as $index => [$name, $params]) {
				$stream = TStream::fromString('abc');
				try {
					$stream->appendFilter($name, STREAM_FILTER_READ, $params);
					self::fail("case $index was attached");
				} catch (TInvalidDataValueException $e) {
					// The library's own exception, where a filter that answers false is
					// PHP's warning and so an application's handler's exception.
					self::assertSame('compressionfilter_parameters_invalid', $e->getErrorCode(), "case $index");
					self::assertStringContainsString($name, $e->getMessage());
				}
				$stream->close();
			}
			// An encoder attached with an empty array has been given no ceiling.
			$stream = TStream::fromString('ABC');
			$stream->appendFilter(TPackBitsFilter::EncodeName, STREAM_FILTER_READ, []);
			self::assertSame(PackBitsCompressor::compress('ABC'), $stream->getContents());
			$stream->close();
		} finally {
			restore_error_handler();
		}
	}

	private function runFilter(string $name, string $data, int $chunk): string
	{
		$h = fopen('php://temp', 'r+b');
		fwrite($h, $data);
		rewind($h);
		stream_filter_append($h, $name, STREAM_FILTER_READ);
		$out = '';
		while (!feof($h)) {
			$piece = fread($h, $chunk);
			if ($piece === false) {
				break;
			}
			$out .= $piece;
		}
		fclose($h);
		return $out;
	}

	public function testPackBitsStreamingMatchesCodecAcrossChunkSizes()
	{
		$inputs = [
			'',
			'A',
			'AABCC',
			str_repeat('Q', 300),
			'AAAAABCDEEEEEE' . str_repeat('Z', 200) . PseudoRandomBytes::bytes(500, 'filter-2'),
		];
		foreach ($inputs as $raw) {
			$expected = PackBitsCompressor::compress($raw);
			foreach ([1, 3, 7, 128] as $chunk) {
				$encoded = $this->runFilter(TPackBitsFilter::EncodeName, $raw, $chunk);
				self::assertSame($expected, $encoded, "PackBits encode chunk={$chunk}");
				$decoded = $this->runFilter(TPackBitsFilter::DecodeName, $encoded, $chunk);
				self::assertSame($raw, $decoded, "PackBits decode chunk={$chunk}");
			}
		}
	}

	public function testLZWStreamingMatchesCodecAcrossChunkSizes()
	{
		$inputs = [
			'',
			'A',
			'TOBEORNOTTOBEORTOBEORNOT',
			str_repeat('abcdefghij', 500),   // crosses 9->10->11->12 bit widths
			PseudoRandomBytes::bytes(8000, 'filter-3'),
		];
		foreach ($inputs as $raw) {
			$expected = LZWCompressor::compress($raw);
			foreach ([1, 5, 13, 64] as $chunk) {
				$encoded = $this->runFilter(TLZWFilter::EncodeName, $raw, $chunk);
				self::assertSame($expected, $encoded, 'LZW encode chunk=' . $chunk . ' len=' . strlen($raw));
				$decoded = $this->runFilter(TLZWFilter::DecodeName, $encoded, $chunk);
				self::assertSame($raw, $decoded, 'LZW decode chunk=' . $chunk . ' len=' . strlen($raw));
			}
		}
	}

	public function testLZWFilterMatchesCodecAcrossDictionaryClears()
	{
		// 32 KB of spread values forces 9->10->11->12 growth AND the 4096-code clear/reset in
		// both directions; the filter must stay byte-identical to the codec through the reset.
		$raw = '';
		for ($i = 0; $i < 8192; $i++) {
			$raw .= pack('N', $i * 2654435761 & 0xFFFFFFFF);
		}
		$expected = LZWCompressor::compress($raw);
		$encoded = $this->runFilter(TLZWFilter::EncodeName, $raw, 4096);
		self::assertSame($expected, $encoded, 'The filter tracks the codec through dictionary clears.');
		self::assertSame($raw, $this->runFilter(TLZWFilter::DecodeName, $encoded, 4096));
	}

	public function testLZWDecodeFilterRejectsCorruptData()
	{
		// Clear (256), 'A' (65), then the out-of-range code 300, packed 9 bits MSB-first.
		$bits = str_pad(decbin(256), 9, '0', STR_PAD_LEFT)
			. str_pad(decbin(65), 9, '0', STR_PAD_LEFT)
			. str_pad(decbin(300), 9, '0', STR_PAD_LEFT);
		$bytes = '';
		foreach (str_split(str_pad($bits, 32, '0'), 8) as $octet) {
			$bytes .= chr(bindec($octet));
		}
		$this->expectException(\Prado\Exceptions\TIOException::class);   // the corrupt code surfaces, not silent garbage
		$this->runFilter(TLZWFilter::DecodeName, $bytes, 64);
	}

	public function testLZWWriteModeFilterFlushesOnClose()
	{
		$raw = str_repeat('write mode ', 300);
		$path = tempnam(sys_get_temp_dir(), 'pradolzw');
		$h = fopen($path, 'wb');
		stream_filter_append($h, TLZWFilter::EncodeName, STREAM_FILTER_WRITE);
		foreach (str_split($raw, 100) as $chunk) {
			fwrite($h, $chunk);
		}
		fclose($h);   // the closing flush emits the final code, end-of-information, and padding

		$encoded = (string) file_get_contents($path);
		@unlink($path);
		self::assertSame(LZWCompressor::compress($raw), $encoded, 'Write mode flushes the tail on close.');
	}

	public function testPackBitsTruncatedStreamsDecodeTolerantly()
	{
		// A literal header wanting 6 bytes with only 2 present is an incomplete packet: the two
		// bytes are unambiguously literal, so the whole-string codec recovers them exactly as
		// the streaming filter does, because both now drive the one engine.
		self::assertSame('AB', PackBitsCompressor::decompress(chr(5) . 'AB'));
		// A repeat header with no run byte has nothing to expand, so it decodes to nothing.
		self::assertSame('', PackBitsCompressor::decompress(chr(254)));
		// The filter recovers the complete literal and drops the trailing truncated repeat,
		// matching the codec.
		self::assertSame('AB', $this->runFilter(TPackBitsFilter::DecodeName, chr(1) . 'AB' . chr(254), 64));
	}

	public function testPackBitsRunStraddlingLiteralBoundaryMatchesCodec()
	{
		// 127 distinct bytes fill a literal to 128 with the first byte of a pair; the 128-byte
		// flush must not split the pair, so it still coalesces into a run (regression).
		$raw = '';
		for ($i = 0; $i < 127; $i++) {
			$raw .= chr($i);
		}
		$raw .= chr(200) . chr(200);
		$expected = PackBitsCompressor::compress($raw);
		foreach ([1, 64, 128, 8192] as $chunk) {
			$encoded = $this->runFilter(TPackBitsFilter::EncodeName, $raw, $chunk);
			self::assertSame($expected, $encoded, "PackBits encode chunk={$chunk}");
			self::assertSame($raw, $this->runFilter(TPackBitsFilter::DecodeName, $encoded, $chunk), "PackBits decode chunk={$chunk}");
		}
	}

	public function testPackBitsDecodeFilterSkipsNoOpPackets()
	{
		// 128 is the PackBits no-op header: it carries nothing and the packets around it decode.
		self::assertSame('ABC', $this->runFilter(TPackBitsFilter::DecodeName, chr(128) . chr(2) . 'ABC' . chr(128), 64));
	}

	public function testPackBitsDecodeFilterRecoversATruncatedLiteral()
	{
		// A literal header wanting six bytes with only two present is an incomplete packet: the
		// two bytes are unambiguously literal, so the filter recovers them at close after the
		// packet before it decodes — matching the whole-string codec byte for byte.
		self::assertSame('XYZAB', $this->runFilter(TPackBitsFilter::DecodeName, chr(2) . 'XYZ' . chr(5) . 'AB', 64));
	}

	public function testLZWDecodeFilterIgnoresBytesAfterEndOfInformation()
	{
		// The trailing padding is long enough to arrive in a later bucket, after the bucket
		// carrying end-of-information has already finished the decode.
		$raw = 'hello lzw';
		$trailing = LZWCompressor::compress($raw) . str_repeat("\x00", 20000);
		self::assertSame($raw, $this->runFilter(TLZWFilter::DecodeName, $trailing, 8192));
	}

	public function testLZWDecodeFilterRejectsAnUndefinedFirstCode()
	{
		// Clear (256) then 258 as the very first data code: no dictionary entry can exist yet.
		$bits = str_pad(decbin(256), 9, '0', STR_PAD_LEFT) . str_pad(decbin(258), 9, '0', STR_PAD_LEFT);
		$bytes = '';
		foreach (str_split(str_pad($bits, 24, '0'), 8) as $octet) {
			$bytes .= chr(bindec($octet));
		}
		try {
			$this->runFilter(TLZWFilter::DecodeName, $bytes, 64);
			self::fail('A first code beyond the dictionary is rejected.');
		} catch (\Prado\Exceptions\TIOException $e) {
			self::assertSame('compressionfilter_codec_refused', $e->getErrorCode());
		}
	}

	public function testLZWEncodeFilterPadsNothingOnAByteBoundary()
	{
		// Six distinct bytes emit six codes; with the leading clear and the closing
		// end-of-information that is eight 9-bit codes, exactly nine whole bytes, so the
		// closing flush has no partial byte to pad.
		$encoded = $this->runFilter(TLZWFilter::EncodeName, 'ABCDEF', 64);
		self::assertSame(9, strlen($encoded));
		self::assertSame(LZWCompressor::compress('ABCDEF'), $encoded);
		self::assertSame('ABCDEF', $this->runFilter(TLZWFilter::DecodeName, $encoded, 64));
	}

	public function testTheFilterThatCompressesIsTheDefault(): void
	{
		foreach ([TLZWFilter::class, TPackBitsFilter::class, THorizontalPredictorFilter::class] as $filter) {
			self::assertSame($filter::EncodeName, $filter::getFilterName());
		}
	}
}
