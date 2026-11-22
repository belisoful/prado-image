<?php

/**
 * TPackBitsDecoder class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/pradosoft/prado
 * @license https://github.com/pradosoft/prado/blob/master/LICENSE
 */

namespace Prado\IO\Compression;

/**
 * TPackBitsDecoder class.
 *
 * The incremental decoder half of the PackBits run-length codec (see
 * {@see TPackBitsCompressor} for the format).  It is an {@see IStreamCodec}: feed encoded
 * bytes with {@see add()}, which decodes every whole packet and carries any partial tail.
 * A truncated final packet held at {@see finish()} recovers what it can — a partial literal
 * packet's bytes are unambiguously literal, so they are emitted; a partial repeat packet
 * has no run byte to expand, so it yields nothing.  RLE carries no end marker, so this
 * tolerance matches the format and {@see TPackBitsCompressor::decompress()}, losing no
 * recoverable byte of a truncated stream.  The whole-string {@see TPackBitsCompressor} and
 * the streaming {@see TPackBitsFilter} both drive it.
 *
 * A decoder made with a length decodes no further than that many bytes, so a run of
 * repeat packets cannot be made to produce more than the caller's format said it holds.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 */
class TPackBitsDecoder implements IStreamCodec
{
	/** @var string The buffered partial packet awaiting more input. */
	private string $_pending = '';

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
	 * Decodes whole packets from the carry buffer, retaining any partial tail.
	 * @param string $data The encoded chunk.
	 * @return string The decoded bytes from complete packets.
	 */
	public function add(string $data): string
	{
		$limit = $this->_maxLength === null ? PHP_INT_MAX : $this->_maxLength - $this->_decoded;
		if ($limit < 1) {
			return '';   // everything asked for has been decoded; the rest is not looked at
		}
		$this->_pending .= $data;
		$out = '';
		$i = 0;
		$len = strlen($this->_pending);
		while ($i < $len && strlen($out) < $limit) {
			$n = ord($this->_pending[$i]);
			if ($n === 128) {
				$i++;
				continue;
			}
			if ($n < 128) {
				$count = $n + 1;
				if ($i + 1 + $count > $len) {
					break; // incomplete literal; carry it
				}
				$out .= substr($this->_pending, $i + 1, $count);
				$i += 1 + $count;
			} else {
				if ($i + 2 > $len) {
					break; // need the run byte; carry it
				}
				$out .= str_repeat($this->_pending[$i + 1], 257 - $n);
				$i += 2;
			}
		}
		$this->_pending = substr($this->_pending, $i);
		if (strlen($out) >= $limit) {
			$out = substr($out, 0, $limit);
			$this->_pending = '';
		}
		$this->_decoded += strlen($out);
		return $out;
	}

	/**
	 * Recovers a partial packet still buffered at close: a truncated literal packet's data
	 * bytes are literal and are emitted; a truncated repeat packet has no run byte to
	 * expand and yields nothing.
	 * @return string The recovered literal bytes, or ''.
	 */
	public function finish(): string
	{
		if ($this->_pending === '') {
			return '';
		}
		$n = ord($this->_pending[0]);
		$literal = $n < 128 ? substr($this->_pending, 1) : '';   // a partial repeat (>=129) has no run byte to expand
		$this->_pending = '';
		if ($this->_maxLength !== null) {
			$literal = substr($literal, 0, $this->_maxLength - $this->_decoded);
		}
		$this->_decoded += strlen($literal);
		return $literal;
	}
}
