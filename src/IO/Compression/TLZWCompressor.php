<?php

/**
 * TLZWCompressor class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/pradosoft/prado
 * @license https://github.com/pradosoft/prado/blob/master/LICENSE
 */

namespace Prado\IO\Compression;

use Prado\Exceptions\TIOException;

/**
 * TLZWCompressor class.
 *
 * Implements variable-width LZW compression of the kind used by GIF and TIFF.  Codes
 * start at 9 bits and grow to a 12-bit ceiling; code 256 is the clear code (resets the
 * dictionary) and code 257 is end-of-information.  The stream begins with a clear code
 * and ends with end-of-information.  Codes are packed most-significant-bit first.
 *
 * The algorithm lives in the incremental {@see TLZWEncoder}/{@see TLZWDecoder} engines;
 * {@see encoder()}/{@see decoder()} return a fresh context (like PHP's {@see deflate_init()}/
 * {@see inflate_init()}), the whole-string {@see compress()}/{@see decompress()} drive one
 * to completion, and the streaming {@see TLZWFilter} drives the same engine bucket by
 * bucket, so all three share one implementation.  Neither image wire format is decoded
 * as-is: a GIF bitstream packs codes least-significant-bit first, and standard TIFF LZW
 * widens each code size one code early (the TIFF 6 "EarlyChange" off-by-one); each needs
 * its own variant path.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @see United States patent #4,558,302 (1983) by Unisys Corporation (expired 2003-2004).
 */
class TLZWCompressor implements ICompressor
{
	/** @var int The initial code width in bits. */
	public const MinCodeSize = 9;

	/** @var int The maximum code width in bits. */
	public const MaxCodeSize = 12;

	/** @var int The clear code, which resets the dictionary. */
	public const ClearCode = 256;

	/** @var int The end-of-information code. */
	public const EndOfInformation = 257;

	/** @var int The first dynamic dictionary code. */
	public const FirstCode = 258;

	/**
	 * Returns a fresh incremental encoder context (like {@see deflate_init()}).
	 * @return TLZWEncoder The encoder engine.
	 */
	public static function encoder(): TLZWEncoder
	{
		return new TLZWEncoder();
	}

	/**
	 * Returns a fresh incremental decoder context (like {@see inflate_init()}).
	 * @param ?int $maxLength The most bytes to decode; null for no limit. Default null.
	 * @return TLZWDecoder The decoder engine.
	 */
	public static function decoder(?int $maxLength = null): TLZWDecoder
	{
		return new TLZWDecoder($maxLength);
	}

	/**
	 * Compresses a byte string with variable-width LZW.
	 * @param string $data The raw bytes.
	 * @return string The LZW-encoded bytes.
	 */
	public static function compress(string $data): string
	{
		$encoder = new TLZWEncoder();
		return $encoder->add($data) . $encoder->finish();
	}

	/**
	 * Decompresses an LZW byte string produced by {@see compress()}, under the
	 * {@see ICompressor} contract: a positive $maxLength bounds the result, and data that
	 * decodes to more is refused -- the decoding stops one byte past the bound, so it is
	 * never held.
	 * @param string $data The LZW-encoded bytes.
	 * @param int $maxLength The largest decoded length in bytes, or 0 or less for no limit.
	 *   Default 0.
	 * @throws \Prado\Exceptions\TIOException When the data contains a code beyond the
	 *   dictionary (corrupt input), or decodes to more than $maxLength.
	 * @return string The decoded bytes.
	 */
	public static function decompress(string $data, int $maxLength = 0): string
	{
		$decoded = self::decompressUpTo($data, $maxLength > 0 ? min($maxLength, PHP_INT_MAX - 1) + 1 : PHP_INT_MAX);
		if ($maxLength > 0 && strlen($decoded) > $maxLength) {
			throw new TIOException('compressor_output_too_long', 'LZW', $maxLength);
		}
		return $decoded;
	}

	/**
	 * Decompresses an LZW byte string to at most a length, for a caller whose format
	 * states how long the data is -- a TIFF strip of so many rows: decoding stops there,
	 * so data that would decode to more is cut off instead of held, and what lies past it
	 * is no part of the picture.
	 * @param string $data The LZW-encoded bytes.
	 * @param int $length The most bytes to decode; none for a length under one.
	 * @throws \Prado\Exceptions\TIOException When the data contains a code beyond the
	 *   dictionary (corrupt input) before that length.
	 * @return string The decoded bytes, no more than $length.
	 */
	public static function decompressUpTo(string $data, int $length): string
	{
		$decoder = new TLZWDecoder(max(0, $length));
		return $decoder->add($data) . $decoder->finish();
	}

	/**
	 * Measures how much of LZW data the decoding of a length uses: the bytes up to the
	 * one that holds the last bit of the code completing that length, and of the
	 * end-of-information code where one follows it.  What lies past them is not read by
	 * {@see decompressUpTo()} given that length, and is no part of what the data decodes to.
	 *
	 * Nothing is decoded: the codes are followed by the lengths of what they stand for,
	 * so data that would decode to any size costs the reading of its own bytes.
	 * @param string $data The LZW-encoded bytes.
	 * @param int $length The bytes the data is to decode to.
	 * @return ?int The number of leading bytes that are used, or null when the data holds
	 *   a code beyond the dictionary and so has no reading.
	 */
	public static function measure(string $data, int $length): ?int
	{
		$lengths = array_fill(0, self::FirstCode, 1);
		$next = self::FirstCode;
		$codeSize = self::MinCodeSize;
		$full = 1 << self::MaxCodeSize;
		$prev = null;
		$buffer = 0;
		$bits = 0;
		$decoded = 0;
		$used = 0;
		for ($i = 0, $size = strlen($data); $i < $size; $i++) {
			$buffer = ($buffer << 8) | ord($data[$i]);
			$bits += 8;
			while ($bits >= $codeSize) {
				$bits -= $codeSize;
				$code = ($buffer >> $bits) & ((1 << $codeSize) - 1);
				$buffer &= (1 << $bits) - 1;
				if ($code === self::EndOfInformation) {
					return $i + 1;
				}
				if ($code === self::ClearCode) {
					$next = self::FirstCode;
					$codeSize = self::MinCodeSize;
					$prev = null;
					continue;
				}
				if ($decoded >= $length) {
					return $used;   // a code for more than the length: where the decoding stopped
				}
				if ($prev === null) {
					if ($code >= self::FirstCode) {
						return null;
					}
					$decoded++;
				} elseif ($code > $next) {
					return null;
				} else {
					$decoded += $code < $next ? $lengths[$code] : $lengths[$prev] + 1;
					if ($next < $full) {   // a full dictionary takes no more until it is cleared
						$lengths[$next++] = $lengths[$prev] + 1;
					}
					if ($next + 1 === (1 << $codeSize)) {
						$codeSize = min(self::MaxCodeSize, $codeSize + 1);   // a code early, and no wider than the widest
					}
				}
				$prev = $code;
				$used = $i + 1;
			}
		}
		return $decoded >= $length ? $used : $size;
	}
}
