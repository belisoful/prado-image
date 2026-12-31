<?php

use Prado\Exceptions\TInvalidDataValueException;
use Prado\Exceptions\TIOException;
use Belisoful\Image\Compression\HorizontalPredictor;
use Prado\IO\Compression\THorizontalPredictorFilter;
use Prado\IO\Filter\TStreamFilter;

class THorizontalPredictorFilterTest extends PHPUnit\Framework\TestCase
{
	protected function setUp(): void
	{
		THorizontalPredictorFilter::registerOnce();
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
		$expected = HorizontalPredictor::encode($raw, $columns, $samples);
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
		$expected = HorizontalPredictor::encode($raw, 64, 1);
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
			$unusable = [null, [], 64, 'columns', ['samples' => 3], ['columns' => '64'], ['columns' => 64.0], ['columns' => 64, 'samples' => '3'], ['columns' => 64, 'sample' => 3]];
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
						self::assertSame('compressionfilter_codec_refused', $e->getErrorCode(), "geometry $index");
					}
					fclose($h);
				}
			}
		} finally {
			restore_error_handler();
		}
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
		$encoded = HorizontalPredictor::encode($raw, 16, 3);
		self::assertSame($raw, $this->runFilter(THorizontalPredictorFilter::DecodeName, $encoded, 64, ['columns' => 16, 'samples' => 3]), 'The individually registered name filters.');
	}

	public function testFilterCarriesInputShorterThanARowToTheClose()
	{
		// Less than one row arrives, so no chunk completes a row and everything transforms in
		// the closing flush; the result still matches the codec's partial-row handling.
		$raw = PseudoRandomBytes::bytes(10, 'predictor-5');
		$expected = HorizontalPredictor::encode($raw, 100, 1);
		self::assertSame($expected, $this->runFilter(THorizontalPredictorFilter::EncodeName, $raw, 8192, ['columns' => 100]));
		self::assertSame($raw, $this->runFilter(THorizontalPredictorFilter::DecodeName, $expected, 8192, ['columns' => 100]));
	}
}
