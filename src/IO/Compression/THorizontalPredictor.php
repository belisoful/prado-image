<?php

/**
 * THorizontalPredictor class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/pradosoft/prado
 * @license https://github.com/pradosoft/prado/blob/master/LICENSE
 */

namespace Prado\IO\Compression;

use Prado\Exceptions\TIOException;

/**
 * THorizontalPredictor class.
 *
 * Implements TIFF horizontal differencing (Predictor 2) for 8-bit samples: within each
 * row, every sample is replaced by its difference from the same channel of the previous
 * pixel, modulo 256.  Image rows differ little pixel to pixel, so the differenced bytes
 * cluster near zero and compress far better under LZW or Deflate; the predictor is a
 * companion transform, applied before compression and reversed after decompression.
 *
 * A row is `columns * samples` bytes: `columns` pixels of `samples` interleaved channels
 * (1 for grayscale, 3 for RGB).  Each row restarts the prediction, and a trailing partial
 * row transforms by the same rule.  {@see encode()} differences, {@see decode()}
 * accumulates.  The incremental form is {@see encoder()}/{@see decoder()} (the
 * {@see THorizontalPredictorEncoder}/{@see THorizontalPredictorDecoder} engines), which
 * the streaming {@see THorizontalPredictorFilter} drives.
 *
 * ```php
 * $packed = TLZWCompressor::compress(THorizontalPredictor::encode($rgb, $width, 3));
 * $rgb = THorizontalPredictor::decode(TLZWCompressor::decompress($packed), $width, 3);
 * ```
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @see https://download.osgeo.org/libtiff/doc/TIFF6.pdf TIFF 6.0, Section 14
 */
class THorizontalPredictor
{
	/**
	 * Returns a fresh incremental encoder context (like {@see deflate_init()}), buffering
	 * whole rows of the given geometry.
	 * @param int $columns The pixels per row.
	 * @param int $samples The interleaved channels per pixel. Default 1.
	 * @throws TIOException When columns or samples is not positive, or a row of them is longer than a length can be.
	 * @return THorizontalPredictorEncoder The encoder engine.
	 */
	public static function encoder(int $columns, int $samples = 1): THorizontalPredictorEncoder
	{
		return new THorizontalPredictorEncoder($columns, $samples);
	}

	/**
	 * Returns a fresh incremental decoder context (like {@see inflate_init()}), buffering
	 * whole rows of the given geometry.
	 * @param int $columns The pixels per row.
	 * @param int $samples The interleaved channels per pixel. Default 1.
	 * @throws TIOException When columns or samples is not positive, or a row of them is longer than a length can be.
	 * @return THorizontalPredictorDecoder The decoder engine.
	 */
	public static function decoder(int $columns, int $samples = 1): THorizontalPredictorDecoder
	{
		return new THorizontalPredictorDecoder($columns, $samples);
	}

	/**
	 * Applies horizontal differencing to rows of 8-bit samples.
	 * @param string $data The raw sample bytes, in row-major order.
	 * @param int $columns The pixels per row.
	 * @param int $samples The interleaved channels per pixel. Default 1.
	 * @throws TIOException When columns or samples is not positive, or a row of them is longer than a length can be.
	 * @return string The differenced bytes.
	 */
	public static function encode(string $data, int $columns, int $samples = 1): string
	{
		self::assertGeometry($columns, $samples);
		$rowBytes = $columns * $samples;
		$len = strlen($data);
		$out = '';
		for ($row = 0; $row < $len; $row += $rowBytes) {
			$end = min($row + $rowBytes, $len);
			$out .= substr($data, $row, min($samples, $end - $row));   // the first pixel is verbatim
			for ($i = $row + $samples; $i < $end; $i++) {
				$out .= chr((ord($data[$i]) - ord($data[$i - $samples])) & 0xFF);
			}
		}
		return $out;
	}

	/**
	 * Reverses horizontal differencing, accumulating each sample onto the previous pixel's
	 * channel.
	 * @param string $data The differenced bytes, in row-major order.
	 * @param int $columns The pixels per row.
	 * @param int $samples The interleaved channels per pixel. Default 1.
	 * @throws TIOException When columns or samples is not positive, or a row of them is longer than a length can be.
	 * @return string The raw sample bytes.
	 */
	public static function decode(string $data, int $columns, int $samples = 1): string
	{
		self::assertGeometry($columns, $samples);
		$rowBytes = $columns * $samples;
		$len = strlen($data);
		$out = $data;
		for ($row = 0; $row < $len; $row += $rowBytes) {
			$end = min($row + $rowBytes, $len);
			for ($i = $row + $samples; $i < $end; $i++) {
				$out[$i] = chr((ord($out[$i]) + ord($out[$i - $samples])) & 0xFF);
			}
		}
		return $out;
	}

	/**
	 * Validates the row geometry.
	 * @param int $columns The pixels per row.
	 * @param int $samples The channels per pixel.
	 * @throws TIOException When either is not positive, or a row of them is longer than a length can be.
	 */
	private static function assertGeometry(int $columns, int $samples): void
	{
		// A row is that many bytes: more of them than a length can state is no geometry.
		if ($columns < 1 || $samples < 1 || $columns > intdiv(PHP_INT_MAX, $samples)) {
			throw new TIOException('horizontalpredictor_geometry_invalid', $columns, $samples);
		}
	}
}
