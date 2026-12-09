<?php

use Prado\Exceptions\TInvalidDataValueException;
use Prado\Exceptions\TIOException;
use Prado\IO\Compression\THorizontalPredictor;
use Prado\IO\Compression\THorizontalPredictorFilter;
use Prado\IO\Compression\TLZWCompressor;
use Prado\IO\Filter\TStreamFilter;

class THorizontalPredictorTest extends PHPUnit\Framework\TestCase
{
	protected function setUp(): void
	{
		THorizontalPredictorFilter::registerOnce();
	}

	public function testKnownSingleSampleVector()
	{
		// 'ABCD' differences to A, B-A, C-B, D-C.
		self::assertSame("\x41\x01\x01\x01", THorizontalPredictor::encode('ABCD', 4));
		self::assertSame('ABCD', THorizontalPredictor::decode("\x41\x01\x01\x01", 4));
	}

	public function testThreeSampleChannelsDifferencePerChannel()
	{
		// Two RGB pixels: (10,20,30) then (13,19,30) -> second pixel differences per channel.
		$raw = chr(10) . chr(20) . chr(30) . chr(13) . chr(19) . chr(30);
		$expected = chr(10) . chr(20) . chr(30) . chr(3) . chr(255) . chr(0);
		self::assertSame($expected, THorizontalPredictor::encode($raw, 2, 3));
		self::assertSame($raw, THorizontalPredictor::decode($expected, 2, 3));
	}

	public function testEachRowRestartsThePrediction()
	{
		// Two rows of two bytes: the third byte is a row start, so it stays verbatim.
		$raw = chr(100) . chr(101) . chr(200) . chr(201);
		$encoded = THorizontalPredictor::encode($raw, 2, 1);
		self::assertSame(chr(100) . chr(1) . chr(200) . chr(1), $encoded);
		self::assertSame($raw, THorizontalPredictor::decode($encoded, 2, 1));
	}

	public function testWrapAroundStaysModulo256()
	{
		$raw = chr(5) . chr(250);   // 250 - 5 = 245; 5 - 250 wraps
		$encoded = THorizontalPredictor::encode($raw . chr(5), 3, 1);
		self::assertSame(chr(5) . chr(245) . chr(11), $encoded);
		self::assertSame($raw . chr(5), THorizontalPredictor::decode($encoded, 3, 1));
	}

	public function testPartialTrailingRowTransforms()
	{
		$raw = 'ABCDEF' . 'GH';   // a 6-byte row then a 2-byte partial row
		$encoded = THorizontalPredictor::encode($raw, 6, 1);
		self::assertSame($raw, THorizontalPredictor::decode($encoded, 6, 1));
		self::assertSame('G', $encoded[6], 'The partial row restarts verbatim.');
	}

	public function testRandomRoundTrips()
	{
		foreach ([[64, 1], [64, 3], [17, 4]] as [$columns, $samples]) {
			$raw = PseudoRandomBytes::bytes($columns * $samples * 20 + 5, 'predictor-1');   // 20 rows and a partial
			$encoded = THorizontalPredictor::encode($raw, $columns, $samples);
			self::assertSame($raw, THorizontalPredictor::decode($encoded, $columns, $samples), "columns={$columns} samples={$samples}");
		}
	}

	public function testGeometryValidation()
	{
		$this->expectException(TIOException::class);
		THorizontalPredictor::encode('data', 0);
	}

	public function testPredictionImprovesLzwCompression()
	{
		// A smooth gradient with a per-row shift: raw rows never repeat, while the differenced
		// bytes collapse to near-constant runs, so the predictor must win under LZW.
		$image = '';
		for ($y = 0; $y < 32; $y++) {
			for ($x = 0; $x < 256; $x++) {
				$image .= chr(($x + $y * 3) & 0xFF);
			}
		}
		$rawPacked = TLZWCompressor::compress($image);
		$predictedPacked = TLZWCompressor::compress(THorizontalPredictor::encode($image, 256));
		self::assertLessThan(strlen($rawPacked), strlen($predictedPacked), 'Differencing shrinks the LZW output on a gradient.');
	}

	// ---- The streaming filter ---------------------------------------------------

	/**
	 * Runs $data through a read-filter $chunk bytes at a time with the given params.
	 * @param string $name
	 * @param string $data
	 * @param int $chunk
	 * @param array $params
	 */
	private function runFilter(string $name, string $data, int $chunk, array $params): string
	{
		$h = fopen('php://temp', 'r+b');
		fwrite($h, $data);
		rewind($h);
		stream_filter_append($h, $name, STREAM_FILTER_READ, $params);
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

	public function testFilterMatchesCodecAcrossChunkSizes()
	{
		$columns = 31;
		$samples = 3;
		$raw = PseudoRandomBytes::bytes($columns * $samples * 15 + 7, 'predictor-2');   // 15 rows and a partial tail
		$expected = THorizontalPredictor::encode($raw, $columns, $samples);
		foreach ([1, 7, 64, 8192] as $chunk) {
			$encoded = $this->runFilter(THorizontalPredictorFilter::EncodeName, $raw, $chunk, ['columns' => $columns, 'samples' => $samples]);
			self::assertSame($expected, $encoded, "encode chunk={$chunk}");
			$decoded = $this->runFilter(THorizontalPredictorFilter::DecodeName, $encoded, $chunk, ['columns' => $columns, 'samples' => $samples]);
			self::assertSame($raw, $decoded, "decode chunk={$chunk}");
		}
	}

	public function testFilterSamplesDefaultsToOne()
	{
		$raw = PseudoRandomBytes::bytes(64 * 10, 'predictor-3');
		$expected = THorizontalPredictor::encode($raw, 64, 1);
		self::assertSame($expected, $this->runFilter(THorizontalPredictorFilter::EncodeName, $raw, 128, ['columns' => 64]));
	}

	public function testFilterRejectsAGeometryItCannotUse()
	{
		set_error_handler(static function (int $level, string $message): bool {
			throw new \ErrorException($message, 0, $level);
		});
		try {
			// The geometry arrives as an array of named whole numbers.  Attached through the
			// framework, a refusal is an exception of the library's, and the filter is not
			// attached; a filter that answers false alone is PHP's warning, and so whatever
			// an application's handler makes of one.
			$unusable = [null, [], 64, 'columns', ['samples' => 3], ['columns' => '64'], ['columns' => 64.0], ['columns' => 64, 'samples' => '3']];
			foreach ($unusable as $index => $params) {
				$h = fopen('php://temp', 'r+b');
				try {
					TStreamFilter::attach($h, THorizontalPredictorFilter::EncodeName, STREAM_FILTER_READ, $params);
					self::fail("case $index was attached");
				} catch (TInvalidDataValueException $e) {
					self::assertSame('compressionfilter_parameters_invalid', $e->getErrorCode(), "case $index");
				}
				fclose($h);
			}
			// Whole numbers that are no geometry are the engine's to refuse, as it does
			// when it is made directly.
			foreach ([['columns' => 0], ['columns' => -4], ['columns' => 64, 'samples' => 0], ['columns' => 1 << 62, 'samples' => 4]] as $index => $params) {
				foreach ([THorizontalPredictorFilter::EncodeName, THorizontalPredictorFilter::DecodeName] as $name) {
					$h = fopen('php://temp', 'r+b');
					try {
						TStreamFilter::attach($h, $name, STREAM_FILTER_READ, $params);
						self::fail("geometry $index was attached");
					} catch (TIOException $e) {
						self::assertSame('horizontalpredictor_geometry_invalid', $e->getErrorCode(), "geometry $index");
					}
					fclose($h);
				}
			}
		} finally {
			restore_error_handler();
		}
	}

	public function testARowLongerThanALengthCanBeIsNoGeometry()
	{
		// Columns and samples that are each a number and together are none: the row was
		// measured as a float, and the engine failed on it with an error of PHP's.
		$calls = [
			static fn () => THorizontalPredictor::encode('abcdefgh', 1 << 62, 4),
			static fn () => THorizontalPredictor::decode('abcdefgh', PHP_INT_MAX, 2),
			static fn () => THorizontalPredictor::encoder(1 << 62, 4),
			static fn () => THorizontalPredictor::decoder(PHP_INT_MAX, 2),
		];
		foreach ($calls as $index => $call) {
			try {
				$call();
				self::fail("call $index took the geometry");
			} catch (TIOException $e) {
				self::assertStringContainsString('no longer than a length can be', $e->getMessage(), "call $index");
			}
		}
		// The longest row there can be is still one.
		self::assertSame('abcdefgh', THorizontalPredictor::decode(THorizontalPredictor::encode('abcdefgh', intdiv(PHP_INT_MAX, 4), 4), intdiv(PHP_INT_MAX, 4), 4));
		$engine = THorizontalPredictor::decoder(intdiv(PHP_INT_MAX, 4), 4);
		self::assertSame('abcdefgh', $engine->add(THorizontalPredictor::encode('abcdefgh', intdiv(PHP_INT_MAX, 4), 4)) . $engine->finish());
	}

	public function testBothNamesRegistered()
	{
		self::assertTrue(THorizontalPredictorFilter::isRegistered(THorizontalPredictorFilter::EncodeName));
		self::assertTrue(THorizontalPredictorFilter::isRegistered(THorizontalPredictorFilter::DecodeName));
	}

	public function testRegisterOnceRegistersASingleNamedDirection()
	{
		THorizontalPredictorFilter::registerOnce(THorizontalPredictorFilter::DecodeName);
		self::assertTrue(THorizontalPredictorFilter::isRegistered(THorizontalPredictorFilter::DecodeName));

		$raw = PseudoRandomBytes::bytes(16 * 3 * 4, 'predictor-4');
		$encoded = THorizontalPredictor::encode($raw, 16, 3);
		self::assertSame($raw, $this->runFilter(THorizontalPredictorFilter::DecodeName, $encoded, 64, ['columns' => 16, 'samples' => 3]), 'The individually registered name filters.');
	}

	public function testFilterCarriesInputShorterThanARowToTheClose()
	{
		// Less than one row arrives, so no chunk completes a row and everything transforms in
		// the closing flush; the result still matches the codec's partial-row handling.
		$raw = PseudoRandomBytes::bytes(10, 'predictor-5');
		$expected = THorizontalPredictor::encode($raw, 100, 1);
		self::assertSame($expected, $this->runFilter(THorizontalPredictorFilter::EncodeName, $raw, 8192, ['columns' => 100]));
		self::assertSame($raw, $this->runFilter(THorizontalPredictorFilter::DecodeName, $expected, 8192, ['columns' => 100]));
	}
}
