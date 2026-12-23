<?php

/**
 * TLZWDecoder class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/pradosoft/prado
 * @license https://github.com/pradosoft/prado/blob/master/LICENSE
 */

namespace Prado\IO\Compression;

use Prado\Exceptions\TIOException;

/**
 * TLZWDecoder class.
 *
 * The incremental decoder half of the variable-width LZW codec (see {@see TLZWCompressor}
 * for the wire format).  It is an {@see IStreamCodec}: {@see add()} reads variable-width
 * codes as enough bits accumulate and stops at end-of-information; bytes arriving after it
 * are ignored, so trailing padding split across chunks is tolerated.  {@see finish()}
 * carries nothing.  The only state held is the dictionary (bounded at the 4096-code
 * ceiling) and a sub-byte bit accumulator.  The whole-string {@see TLZWCompressor} and
 * the streaming {@see TLZWFilter} both drive it.
 *
 * A decoder made with a length decodes no further than that many bytes: the caller of a
 * format that states how long its data is passes that, so data that decodes to more than
 * it said it would is cut off there instead of being held.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 */
class TLZWDecoder implements IStreamCodec
{
	/** @var int The pending bits, most-significant first. */
	private int $_bitBuffer = 0;

	/** @var int The count of valid bits in the bit buffer. */
	private int $_bitCount = 0;

	/** @var int The current code width in bits. */
	private int $_codeSize = TLZWCompressor::MinCodeSize;

	/** @var int The next dictionary code to assign. */
	private int $_next = TLZWCompressor::FirstCode;

	/** @var bool Whether the dictionary has been seeded. */
	private bool $_started = false;

	/**
	 * @var array<int, string> The dictionary (code to string).  Only the codes under the next
	 *   one to assign are its entries: a clear code takes the next one back to the first
	 *   dynamic code and leaves what lies past it to be written over.
	 */
	private array $_dict = [];

	/** @var ?int The previous code. */
	private ?int $_prev = null;

	/** @var bool Whether end-of-information has been read. */
	private bool $_finished = false;

	/** @var ?int The most bytes to decode, or null for no limit. */
	private ?int $_maxLength;

	/** @var int The bytes decoded so far. */
	private int $_decoded = 0;

	/**
	 * Makes a decoder.
	 * @param ?int $maxLength The most bytes to decode, after which the data counts as
	 *   ended; null for no limit. Default null.
	 */
	public function __construct(?int $maxLength = null)
	{
		$this->_maxLength = $maxLength;
	}

	/**
	 * Decodes a chunk, reading variable-width codes as enough bits accumulate.
	 * @param string $data The encoded chunk.
	 * @throws TIOException When the data contains a code beyond the dictionary (corrupt input).
	 * @return string The decoded bytes produced from this chunk.
	 */
	public function add(string $data): string
	{
		if (!$this->_started) {
			$this->resetDictionary();
			$this->_started = true;
		}
		if ($this->_finished) {
			return '';
		}
		// Pull state into locals and inline the bit unpacking and code expansion (the per-code
		// method call and property access dominate this hot loop).
		$out = '';
		$buf = $this->_bitBuffer;
		$cnt = $this->_bitCount;
		$codeSize = $this->_codeSize;
		$next = $this->_next;
		$prev = $this->_prev;
		$dict = $this->_dict;
		$finished = false;
		$limit = $this->_maxLength === null ? PHP_INT_MAX : $this->_maxLength - $this->_decoded;
		$full = 1 << TLZWCompressor::MaxCodeSize;
		$len = strlen($data);
		for ($i = 0; $i < $len && $limit > 0; $i++) {
			$buf = ($buf << 8) | ord($data[$i]);
			$cnt += 8;
			while ($cnt >= $codeSize) {
				$cnt -= $codeSize;
				$code = ($buf >> $cnt) & ((1 << $codeSize) - 1);
				$buf &= (1 << $cnt) - 1;
				if ($code === TLZWCompressor::EndOfInformation) {
					$finished = true;
					break 2;
				}
				if ($code === TLZWCompressor::ClearCode) {
					// The 256 roots stay: built again for every clear code, a megabyte of
					// them was three seconds of work.
					$next = TLZWCompressor::FirstCode;
					$codeSize = TLZWCompressor::MinCodeSize;
					$prev = null;
					continue;
				}
				if ($prev === null) {
					if ($code >= $next) {
						throw new TIOException('lzwcompressor_code_invalid', $code, $next);
					}
					$prev = $code;
					$out .= $dict[$code];
					if (strlen($out) >= $limit) {
						break 2;
					}
					continue;
				}
				if ($code < $next) {
					$entry = $dict[$code];
				} elseif ($code === $next) {
					// The one legal not-yet-defined code (the encoder's just-added entry).
					$entry = $dict[$prev] . $dict[$prev][0];
				} else {
					throw new TIOException('lzwcompressor_code_invalid', $code, $next);
				}
				if ($next < $full) {   // a full dictionary takes no more until it is cleared
					$dict[$next++] = $dict[$prev] . $entry[0];
				}
				$prev = $code;
				if ($next + 1 === (1 << $codeSize) && $codeSize < TLZWCompressor::MaxCodeSize) {
					$codeSize++;
				}
				$out .= $entry;
				if (strlen($out) >= $limit) {
					break 2;
				}
			}
		}
		if (strlen($out) >= $limit) {
			$out = substr($out, 0, $limit);
			$finished = true;
		}
		$this->_decoded += strlen($out);
		$this->_bitBuffer = $buf;
		$this->_bitCount = $cnt;
		$this->_codeSize = $codeSize;
		$this->_next = $next;
		$this->_prev = $prev;
		$this->_dict = $dict;
		if ($finished) {
			$this->_finished = true;
		}
		return $out;
	}

	/**
	 * The decoder carries no trailing state.
	 * @return string Always ''.
	 */
	public function finish(): string
	{
		return '';
	}

	/**
	 * Seeds the dictionary, next code, and code width to their initial state, once for the
	 * data and not for each clear code.
	 */
	protected function resetDictionary(): void
	{
		$this->_dict = [];
		for ($c = 0; $c < 256; $c++) {
			$this->_dict[$c] = chr($c);
		}
		$this->_next = TLZWCompressor::FirstCode;
		$this->_codeSize = TLZWCompressor::MinCodeSize;
	}
}
