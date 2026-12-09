<?php

/**
 * TPackBitsCompressor class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/pradosoft/prado
 * @license https://github.com/pradosoft/prado/blob/master/LICENSE
 */

namespace Prado\IO\Compression;

use Prado\Exceptions\TIOException;

/**
 * TPackBitsCompressor class.
 *
 * Implements the PackBits run-length codec used by Apple MacPaint and TIFF.  The
 * stream is a sequence of packets, each a one-byte header followed by data:
 *
 * | Header n   | Meaning                                              |
 * |------------|------------------------------------------------------|
 * | 0..127     | The next n+1 bytes are literal.                      |
 * | 129..255   | The next single byte repeats 257-n times (2..128).   |
 * | 128        | No-op (skipped).                                     |
 *
 * The algorithm lives in the incremental {@see TPackBitsEncoder}/{@see TPackBitsDecoder}
 * engines; {@see encoder()}/{@see decoder()} return a fresh context (like PHP's
 * {@see deflate_init()}/{@see inflate_init()}), the whole-string {@see compress()}/
 * {@see decompress()} drive one to completion, and the streaming {@see TPackBitsFilter}
 * drives the same engine bucket by bucket, so all three share one implementation.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 */
class TPackBitsCompressor implements ICompressor
{
	/** @var int The maximum literal or repeat run length in one packet. */
	public const MaxRun = 128;

	/**
	 * Returns a fresh incremental encoder context (like {@see deflate_init()}).
	 * @return TPackBitsEncoder The encoder engine.
	 */
	public static function encoder(): TPackBitsEncoder
	{
		return new TPackBitsEncoder();
	}

	/**
	 * Returns a fresh incremental decoder context (like {@see inflate_init()}).
	 * @param ?int $maxLength The most bytes to decode; null for no limit. Default null.
	 * @return TPackBitsDecoder The decoder engine.
	 */
	public static function decoder(?int $maxLength = null): TPackBitsDecoder
	{
		return new TPackBitsDecoder($maxLength);
	}

	/**
	 * Compresses a byte string with PackBits run-length encoding.
	 * @param string $data The raw bytes.
	 * @return string The PackBits-encoded bytes.
	 */
	public static function compress(string $data): string
	{
		$encoder = new TPackBitsEncoder();
		return $encoder->add($data) . $encoder->finish();
	}

	/**
	 * Decompresses a PackBits byte string.  A truncated final literal packet still yields
	 * the literal bytes it carries; a truncated repeat packet (no run byte) yields nothing.
	 * RLE carries no end marker, so this tolerance matches the format.  Under the
	 * {@see ICompressor} contract, a positive $maxLength bounds the result, and data that
	 * decodes to more is refused: the decoding stops one byte past the bound, so it is
	 * never held.
	 * @param string $data The PackBits-encoded bytes.
	 * @param int $maxLength The largest decoded length in bytes, or 0 or less for no limit.
	 *   Default 0.
	 * @throws TIOException When the data decodes to more than $maxLength.
	 * @return string The decoded bytes.
	 */
	public static function decompress(string $data, int $maxLength = 0): string
	{
		$decoded = self::decompressUpTo($data, $maxLength > 0 ? min($maxLength, PHP_INT_MAX - 1) + 1 : PHP_INT_MAX);
		if ($maxLength > 0 && strlen($decoded) > $maxLength) {
			throw new TIOException('compressor_output_too_long', 'PackBits', $maxLength);
		}
		return $decoded;
	}

	/**
	 * Decompresses a PackBits byte string to at most a length, for a caller whose format
	 * states how long the data is -- a TIFF strip of so many rows: decoding stops there,
	 * so data that would decode to more is cut off instead of held.
	 * @param string $data The PackBits-encoded bytes.
	 * @param int $length The most bytes to decode; none for a length under one.
	 * @return string The decoded bytes, no more than $length.
	 */
	public static function decompressUpTo(string $data, int $length): string
	{
		$decoder = new TPackBitsDecoder(max(0, $length));
		return $decoder->add($data) . $decoder->finish();
	}

	/**
	 * Measures how much of PackBits data the decoding of a length uses: the packets up to
	 * the one that completes it, and of a literal packet that completes it the bytes it
	 * is to give.  What lies past them is not read by {@see decompressUpTo()} given that
	 * length, and is no part of what the data decodes to: a literal packet carries up to
	 * 128 bytes, and the one that ends a strip could carry 127 past its rows.
	 * @param string $data The PackBits-encoded bytes.
	 * @param int $length The bytes the data is to decode to.
	 * @return int The number of leading bytes that are used: all of them where the data
	 *   ends before the length does.
	 */
	public static function measure(string $data, int $length): int
	{
		$at = 0;
		$size = strlen($data);
		for ($decoded = 0; $at < $size && $decoded < $length;) {
			$header = ord($data[$at]);
			if ($header === 128) {
				$at++;   // the header that stands for nothing
			} elseif ($header < 128) {
				$take = min($header + 1, $length - $decoded);
				$decoded += $take;
				$at += $take + 1;
			} else {
				$decoded += 257 - $header;
				$at += 2;
			}
		}
		return min($at, $size);   // a last packet cut short is used as far as it goes
	}

	/**
	 * Cuts PackBits data to a length {@see measure()} gave, so that it still reads as
	 * packets: a literal packet the cut falls in is stated to hold the bytes it keeps.
	 * Cut and left stating its old count, it was a packet short of its bytes, which a
	 * decoder may read as data that ends early and give up before them.
	 * @param string $data The PackBits-encoded bytes.
	 * @param int $length The bytes to keep.
	 * @return string The data cut.
	 */
	public static function cut(string $data, int $length): string
	{
		$data = substr($data, 0, max(0, $length));
		$size = strlen($data);
		for ($at = 0; $at < $size;) {
			$header = ord($data[$at]);
			$step = match (true) {
				$header === 128 => 1,
				$header < 128 => $header + 2,
				default => 2,
			};
			if ($header < 128 && $at + $step > $size && $at + 1 < $size) {
				$data[$at] = chr($size - $at - 2);
			}
			$at += $step;
		}
		return $data;
	}
}
