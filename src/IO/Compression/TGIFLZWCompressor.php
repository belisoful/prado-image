<?php

/**
 * TGIFLZWCompressor class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/pradosoft/prado
 * @license https://github.com/pradosoft/prado/blob/master/LICENSE
 */

namespace Prado\IO\Compression;

use Prado\Exceptions\TInvalidDataTypeException;
use Prado\Exceptions\TIOException;

/**
 * TGIFLZWCompressor class.
 *
 * Implements the GIF variant of variable-width LZW (GIF89a Appendix F): codes are packed
 * least-significant-bit first, and the code space is sized by a per-image minimum code
 * size N (2..8, the bits per pixel).  Root codes are `0..2^N-1`, the clear code is `2^N`,
 * end-of-information is `2^N+1`, and code widths run from N+1 to 12 bits.  The input and
 * output of the codec are the raw pixel-index bytes and the raw LZW bytes; the GIF file
 * framing (the 255-byte sub-blocks around the data) is the container's concern.
 *
 * Every input byte must fit the code space (be below `2^N`), since a GIF symbol is a
 * palette index.  The decoder tolerates a "deferred clear" encoder: when the dictionary
 * fills it stops adding entries and keeps decoding until a clear code arrives.
 * {@see TLZWCompressor} is the most-significant-bit-first counterpart.
 *
 * Data written with a minimum code size of 1 is read as well.  The format does not allow
 * it and some encoders of two-color images wrote it all the same, and there decoders do
 * not agree: the first free code already fills the two-bit width, and GD and ImageMagick
 * read a code wider once the first entry is added (after the second code of the data),
 * where giflib and Apple's ImageIO do after the first code (measured: the same data is
 * two different pictures).  {@see decompress()} reads it as GD and ImageMagick do, being
 * the graphics libraries this one works with; {@see measure()} can be asked for either.
 *
 * {@see measure()} finds where the picture's codes end without decoding a pixel, which
 * is how a container tells what lies in a frame's data after its picture.
 *
 * ```php
 * $lzw = TGIFLZWCompressor::compress($pixelIndexes, 8);
 * $pixels = TGIFLZWCompressor::decompress($lzw, 0, 8);
 * ```
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @see https://www.w3.org/Graphics/GIF/spec-gif89a.txt
 */
class TGIFLZWCompressor implements ICompressor
{
	/** @var int The smallest GIF minimum code size; GIF uses 2 even for 1-bit images. */
	public const MinMinCodeSize = 2;

	/** @var int The smallest minimum code size that is decoded: files in use state 1, which the format does not allow. */
	public const MinReadCodeSize = 1;

	/** @var int The largest GIF minimum code size (8-bit palette indexes). */
	public const MaxMinCodeSize = 8;

	/** @var int The maximum code width in bits. */
	public const MaxCodeSize = 12;

	/**
	 * Compresses pixel-index bytes with GIF LZW.
	 * @param string $data The pixel-index bytes, each below `2^$minCodeSize`.
	 * @param int $minCodeSize The GIF minimum code size (2..8). Default 8.
	 * @throws TIOException When the minimum code size is out of range or a byte does not fit it.
	 * @return string The LZW-encoded bytes.
	 */
	public static function compress(string $data, int $minCodeSize = self::MaxMinCodeSize): string
	{
		self::assertMinCodeSize($minCodeSize);
		$clear = 1 << $minCodeSize;
		$eoi = $clear + 1;
		$width = $minCodeSize + 1;

		$buf = 0;
		$cnt = 0;
		$out = '';
		$emit = function (int $code) use (&$buf, &$cnt, &$out, &$width): void {
			$buf |= $code << $cnt;   // least-significant-bit first
			$cnt += $width;
			while ($cnt >= 8) {
				$out .= chr($buf & 0xFF);
				$buf >>= 8;
				$cnt -= 8;
			}
		};

		$emit($clear);
		$len = strlen($data);
		if ($len === 0) {
			$emit($eoi);
			return $out . ($cnt > 0 ? chr($buf & 0xFF) : '');
		}

		$dict = [];
		$next = $clear + 2;
		$first = $data[0];
		if (ord($first) >= $clear) {
			throw new TIOException('giflzwcompressor_symbol_invalid', ord($first), $minCodeSize);
		}
		$w = $first;
		for ($i = 1; $i < $len; $i++) {
			$c = $data[$i];
			if (ord($c) >= $clear) {
				throw new TIOException('giflzwcompressor_symbol_invalid', ord($c), $minCodeSize);
			}
			$candidate = $w . $c;
			if (isset($dict[$candidate])) {
				$w = $candidate;
				continue;
			}
			$emit(strlen($w) === 1 ? ord($w) : $dict[$w]);
			$dict[$candidate] = $next++;
			$w = $c;
			if ($next - 1 === (1 << $width) && $width < self::MaxCodeSize) {
				$width++;      // the just-added entry needs the wider code
			} elseif ($next === (1 << self::MaxCodeSize)) {
				$emit($clear); // the dictionary is full; reset
				$dict = [];
				$next = $clear + 2;
				$width = $minCodeSize + 1;
			}
		}
		$emit(strlen($w) === 1 ? ord($w) : $dict[$w]);
		if ($next === (1 << $width)) {
			// A decoder gains an entry from the last code as from any other, and reads the
			// end code a bit wider when that entry fills the width.
			$width++;
		}
		$emit($eoi);
		return $out . ($cnt > 0 ? chr($buf & 0xFF) : '');
	}

	/**
	 * Decompresses GIF LZW bytes produced by {@see compress()} or read from a GIF image.
	 * The data ending without end-of-information decodes to the codes present, since some
	 * encoders rely on the block framing alone.  Under the {@see ICompressor} contract, a
	 * positive $maxLength bounds the result, and data that decodes to more is refused: the
	 * decoding stops one byte past the bound, so it is never held.
	 * @param string $data The LZW-encoded bytes.
	 * @param int $maxLength The largest decoded length in bytes, or 0 or less for no limit.
	 *   Default 0.
	 * @param int $minCodeSize The GIF minimum code size (2..8, and the 1 some files state). Default 8.
	 * @throws TIOException When the minimum code size is out of range, the data contains a
	 *   code beyond the dictionary (corrupt input), or it decodes to more than $maxLength.
	 * @return string The decoded pixel-index bytes.
	 */
	public static function decompress(string $data, int $maxLength = 0, int $minCodeSize = self::MaxMinCodeSize): string
	{
		$decoded = self::decompressUpTo($data, $maxLength > 0 ? min($maxLength, PHP_INT_MAX - 1) + 1 : PHP_INT_MAX, $minCodeSize);
		if ($maxLength > 0 && strlen($decoded) > $maxLength) {
			throw new TIOException('compressor_output_too_long', 'GIF LZW', $maxLength);
		}
		return $decoded;
	}

	/**
	 * Decompresses GIF LZW bytes to at most a length -- a frame's width times its height --
	 * so data that would decode to more is cut off there instead of held, and what lies
	 * past it is no part of the picture.
	 * @param string $data The LZW-encoded bytes.
	 * @param int $length The most bytes to decode; none for a length under one.
	 * @param int $minCodeSize The GIF minimum code size (2..8, and the 1 some files state). Default 8.
	 * @throws TIOException When the minimum code size is out of range or the data contains
	 *   a code beyond the dictionary (corrupt input) before that length.
	 * @return string The decoded pixel-index bytes, no more than $length.
	 */
	public static function decompressUpTo(string $data, int $length, int $minCodeSize = self::MaxMinCodeSize): string
	{
		$limit = max(0, $length);
		self::assertMinCodeSize($minCodeSize, self::MinReadCodeSize);
		$clear = 1 << $minCodeSize;
		$eoi = $clear + 1;
		$width = $minCodeSize + 1;
		$dict = self::baseDictionary($clear);
		$next = $clear + 2;
		$prev = null;
		$out = '';
		$buf = 0;
		$cnt = 0;
		$len = strlen($data);

		for ($i = 0; $i < $len; $i++) {
			$buf |= ord($data[$i]) << $cnt;   // least-significant-bit first
			$cnt += 8;
			while ($cnt >= $width) {
				if (strlen($out) >= $limit) {
					return substr($out, 0, $limit);
				}
				$code = $buf & ((1 << $width) - 1);
				$buf >>= $width;
				$cnt -= $width;
				if ($code === $eoi) {
					return $out;
				}
				if ($code === $clear) {
					$dict = self::baseDictionary($clear);
					$next = $clear + 2;
					$width = $minCodeSize + 1;
					$prev = null;
					continue;
				}
				if ($prev === null) {
					if (!isset($dict[$code])) {
						throw new TIOException('lzwcompressor_code_invalid', $code, $next);
					}
					$out .= $dict[$code];
					$prev = $code;
					continue;
				}
				if (isset($dict[$code])) {
					$entry = $dict[$code];
				} elseif ($code === $next && $next < (1 << self::MaxCodeSize)) {
					// The one legal not-yet-defined code (the encoder's just-added entry).
					$entry = $dict[$prev] . $dict[$prev][0];
				} else {
					throw new TIOException('lzwcompressor_code_invalid', $code, $next);
				}
				$out .= $entry;
				if ($next < (1 << self::MaxCodeSize)) {   // a full dictionary defers to the next clear
					$dict[$next++] = $dict[$prev] . $entry[0];
					// The decoder's dictionary lags the encoder's by one entry, so it widens one
					// entry earlier than the encoder's own bump to read the next code correctly.
					// At a minimum code size of 1 the first entry is already past the width.
					if ($next >= (1 << $width) && $width < self::MaxCodeSize) {
						$width++;
					}
				}
				$prev = $code;
			}
		}
		return substr($out, 0, $limit);
	}

	/**
	 * Finds where GIF LZW data stops being the picture's, without decoding a pixel: only
	 * the length and the first index of each dictionary entry are kept, so the walk costs
	 * the data once and holds eight thousand numbers.  The picture's codes end with the end-of-information
	 * code; at a code no dictionary holds, where every decoder stops; or once they have
	 * decoded every pixel the frame has, after which a decoder reads no more.  What follows
	 * in the data is read by none of them.
	 *
	 * Data that ends itself is cut after the byte its end-of-information code ends in.
	 * Data that goes on past its pixels, or into a code that is none, has no such code
	 * where the picture ends: it is cut at the bit the last code of the picture ends on,
	 * and the bytes to put there -- the rest of that byte, and the end-of-information code
	 * at the width a decoder is reading by then -- are given with the length.
	 *
	 * The palette indexes the picture uses are found on the way.  An entry is the entry
	 * before it with the first index of the code after it, so every index a code decodes
	 * to is the first index of a code decoded at or before it: the indexes the picture
	 * uses are the first indexes of its codes, which the walk keeps for each entry.
	 * @param iterable<string>|string $data The LZW-encoded bytes, whole or as the run of
	 *   pieces they are held in (a frame's data sub-blocks), which are never joined.
	 * @param int $minCodeSize The GIF minimum code size (2..8, and the 1 some files state). Default 8.
	 * @param ?int $maxLength The bytes the data is to decode to -- a frame's width times
	 *   its height -- or null where only the codes say. Default null.
	 * @param bool $widensAtFirst Whether the codes are read as giflib and ImageIO read
	 *   them: wider after the first code of the data where the first free code fills the
	 *   width, which it only does at a minimum code size of 1.  Default false, the reading
	 *   of GD, ImageMagick and {@see decompress()}.
	 * @throws TIOException When the minimum code size is out of range.
	 * @throws TInvalidDataTypeException When a piece of the data is not a string.
	 * @return array{0: int, 1: string, 2: int, 3: int, 4: array<int, int>} How many
	 *   leading bytes of the data are the picture's, the bytes that end the data when
	 *   written after them ('' where it ends itself there, or simply runs out), the length
	 *   of all the data, how many bytes the codes before that end decode to, and the
	 *   palette indexes those bytes are, in ascending order.
	 */
	public static function measure(iterable|string $data, int $minCodeSize = self::MaxMinCodeSize, ?int $maxLength = null, bool $widensAtFirst = false): array
	{
		self::assertMinCodeSize($minCodeSize, self::MinReadCodeSize);
		$limit = $maxLength ?? PHP_INT_MAX;
		$clear = 1 << $minCodeSize;
		$eoi = $clear + 1;
		$width = $minCodeSize + 1;
		$next = $clear + 2;
		$lengths = [];     // the length of each entry the dictionary has gained since the last clear
		$heads = [];       // the first index of each of those entries
		$prev = 0;         // the length of the entry decoded last; none since the last clear
		$prevHead = 0;     // the first index of the entry decoded last
		$used = [];        // the indexes the codes so far decode to
		$out = 0;          // the pixels decoded
		$buf = 0;
		$cnt = 0;
		$base = 0;         // where the piece in hand begins in the data
		$tail = '';        // the last bytes of the pieces before it
		$cut = null;       // where the picture's codes ended with no end code, and what ends them
		$keep = null;
		$past = $limit <= 0;   // whether every pixel is decoded, and only an end code may follow

		foreach (is_string($data) ? [$data] : $data as $piece) {
			if (!is_string($piece)) {
				throw new TInvalidDataTypeException('giflzwcompressor_piece_invalid', get_debug_type($piece));
			}
			$n = strlen($piece);
			for ($i = 0; $keep === null && $i < $n; $i++) {
				$buf |= ord($piece[$i]) << $cnt;   // least-significant-bit first
				$cnt += 8;
				while ($cnt >= $width) {
					$at = ($base + $i + 1) * 8 - $cnt;   // the bit this code begins on
					$code = $buf & ((1 << $width) - 1);
					$buf >>= $width;
					$cnt -= $width;
					if ($code === $eoi) {
						$keep = [$base + $i + 1, ''];
						break;
					}
					if ($code === $clear) {
						if ($past) {
							$cut ??= self::endAt($at, $width, $eoi, $piece, $base, $tail);
						}
						$next = $clear + 2;
						$width = $minCodeSize + 1;
						$prev = 0;
						continue;
					}
					if ($past || $code > $next || ($code === $next && $prev === 0)) {
						// More than the pixels, or no code at all: the picture ended before it.
						$keep = $cut ?? self::endAt($at, $width, $eoi, $piece, $base, $tail);
						break;
					}
					// The one code not yet defined is the encoder's just-added entry, which begins
					// as the entry before it does.
					if ($code < $clear) {
						$length = 1;
						$head = $code;
					} elseif ($code < $next) {
						$length = $lengths[$code];
						$head = $heads[$code];
					} else {
						$length = $prev + 1;
						$head = $prevHead;
					}
					$out += $length;
					$used[$head] = true;
					if ($prev > 0 && $next < (1 << self::MaxCodeSize)) {   // a full dictionary defers to the next clear
						$lengths[$next] = $prev + 1;
						$heads[$next++] = $prevHead;
					}
					if (($prev > 0 || $widensAtFirst) && $next >= (1 << $width) && $width < self::MaxCodeSize) {
						$width++;
					}
					$prev = $length;
					$prevHead = $head;
					$past = $out >= $limit;
				}
			}
			$base += $n;
			$tail = substr($tail . $piece, -2);
		}
		ksort($used);
		return [...($keep ?? [$base, '']), $base, $out, array_keys($used)];
	}

	/**
	 * Words the end of data that is cut where a code begins: the bits of that byte the
	 * codes before it used, and the end-of-information code after them.
	 * @param int $at The bit the cut is made on, counted from the start of the data.
	 * @param int $width The width a decoder reads the next code at.
	 * @param int $eoi The end-of-information code.
	 * @param string $piece The piece of the data in hand.
	 * @param int $base Where that piece begins in the data.
	 * @param string $tail The last bytes of the pieces before it.
	 * @return array{0: int, 1: string} The whole bytes before the cut, and the bytes that end the data after them.
	 */
	private static function endAt(int $at, int $width, int $eoi, string $piece, int $base, string $tail): array
	{
		$keep = $at >> 3;
		$used = $at & 7;
		$byte = $used === 0 ? 0 : ord($keep >= $base ? $piece[$keep - $base] : $tail[strlen($tail) - ($base - $keep)]);
		$bits = ($byte & ((1 << $used) - 1)) | ($eoi << $used);
		$end = '';
		for ($left = $used + $width; $left > 0; $left -= 8) {
			$end .= chr($bits & 0xFF);
			$bits >>= 8;
		}
		return [$keep, $end];
	}

	/**
	 * Validates a GIF minimum code size.
	 * @param int $minCodeSize The minimum code size to check.
	 * @param int $least The smallest allowed: 2 to write, and 1 to read.
	 * @throws TIOException When it is outside that range.
	 */
	private static function assertMinCodeSize(int $minCodeSize, int $least = self::MinMinCodeSize): void
	{
		if ($minCodeSize < $least || $minCodeSize > self::MaxMinCodeSize) {
			throw new TIOException('giflzwcompressor_mincodesize_invalid', $minCodeSize, $least);
		}
	}

	/**
	 * Builds the initial root dictionary for the code space.
	 * @param int $clear The clear code (`2^minCodeSize`), bounding the root symbols.
	 * @return array<int, string> The code-to-string dictionary.
	 */
	private static function baseDictionary(int $clear): array
	{
		$dict = [];
		for ($c = 0; $c < $clear; $c++) {
			$dict[$c] = chr($c);
		}
		return $dict;
	}
}
