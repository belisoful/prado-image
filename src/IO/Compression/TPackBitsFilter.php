<?php

/**
 * TPackBitsFilter class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/pradosoft/prado
 * @license https://github.com/pradosoft/prado/blob/master/LICENSE
 */

namespace Prado\IO\Compression;

use Prado\Exceptions\TInvalidDataValueException;
use Prado\IO\Filter\TStreamCodecFilter;

/**
 * TPackBitsFilter class.
 *
 * Streams PackBits run-length coding as a PHP stream filter, producing the same bytes
 * as {@see TPackBitsCompressor} without buffering the whole stream.  It registers under
 * two names so the direction is chosen at attach time: {@see EncodeName} compresses and
 * {@see DecodeName} decompresses.  {@see registerOnce()} registers both.
 *
 * The filter holds no algorithm of its own: it drives the same incremental
 * {@see TPackBitsEncoder}/{@see TPackBitsDecoder} engine that {@see TPackBitsCompressor}
 * uses, feeding each bucket to {@see \Prado\IO\Compression\IStreamCodec::add()} and
 * flushing with {@see \Prado\IO\Compression\IStreamCodec::finish()} on close, so the two
 * forms can never drift.
 *
 * ```php
 * TPackBitsFilter::registerOnce();
 * $s = TStream::fromString($raw);
 * $s->appendFilter(TPackBitsFilter::EncodeName, STREAM_FILTER_READ);
 * $encoded = $s->getContents();
 * ```
 *
 * The decoding direction takes one attach-time parameter, `maxLength`: the most bytes it
 * decodes, after which the data counts as ended.  A few bytes of compressed data can
 * stand for megabytes, and a caller that reads a stream to its end has no other limit to
 * set.  Parameters the filter cannot use are refused when it is attached, with an
 * exception, and the stream is then read and written as if the filter had never been.
 *
 * ```php
 * $s->appendFilter(TPackBitsFilter::DecodeName, STREAM_FILTER_READ, ['maxLength' => $rowBytes * $rows]);
 * ```
 *
 * Attach in read mode: the encoder's final packet is emitted when the input ends, which
 * a read reaches at end-of-stream.  In write mode the closing flush happens when the
 * stream is closed, so read the result from a reopened target.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 */
class TPackBitsFilter extends TStreamCodecFilter
{
	/** @var string The filter name that compresses. */
	public const EncodeName = 'prado.packbits.encode';

	/** @var string The filter name that decompresses. */
	public const DecodeName = 'prado.packbits.decode';

	/**
	 * @var ?IStreamCodec The engine for this instance's direction (set from the filter name).  Null in a filter that
	 *   refused its parameters: PHP attaches a filter whose {@see onCreate()} throws, and
	 *   hands back no handle to remove it with.
	 */
	private ?IStreamCodec $_codec = null;

	/**
	 * Returns the default (encode) filter name.
	 * @return string The encode filter name.
	 */
	public static function getFilterName(): string
	{
		return static::EncodeName;
	}

	/**
	 * Registers both the encode and decode filter names, each only once.
	 * @param ?string $name A specific name to register; null registers both.
	 */
	public static function registerOnce(?string $name = null): void
	{
		if ($name !== null) {
			parent::registerOnce($name);
			return;
		}
		parent::registerOnce(static::EncodeName);
		parent::registerOnce(static::DecodeName);
	}

	/**
	 * Picks the engine from the filter name when PHP creates the filter, and gives the
	 * decoder the ceiling the attach-time parameters state.
	 * @throws TInvalidDataValueException When the parameters are not ones the filter takes.
	 * @return bool Always true.
	 */
	public function onCreate(): bool
	{
		$limit = $this->readLimit();
		if ($this->filtername === static::DecodeName) {
			$this->_codec = TPackBitsCompressor::decoder($limit);
			return true;
		}
		if ($limit !== null) {
			// There is nothing to bound in what is compressed, and a parameter taken and
			// not used is a ceiling the caller believes in.
			throw new TInvalidDataValueException('compressionfilter_parameters_invalid', $this->filtername, get_debug_type($this->params));
		}
		$this->_codec = TPackBitsCompressor::encoder();
		return true;
	}

	/**
	 * Reads the most bytes to decode from the attach-time parameters.  Thrown from here,
	 * a refusal is an exception of the library's; answered with false, PHP reports it
	 * with a warning of its own.
	 * @throws TInvalidDataValueException When the parameters are neither absent nor an
	 *   array whose `maxLength`, if it has one, is a whole number of zero or more.
	 * @return ?int The ceiling, or null when none was given.
	 */
	private function readLimit(): ?int
	{
		$params = $this->params;
		if ($params === null || $params === '') {
			return null;   // attached with no parameters
		}
		$limit = is_array($params) ? ($params['maxLength'] ?? null) : false;
		if ($limit !== null && (!is_int($limit) || $limit < 0)) {
			throw new TInvalidDataValueException('compressionfilter_parameters_invalid', $this->filtername, get_debug_type($params));
		}
		return $limit;
	}

	/**
	 * Feeds a chunk to the engine.
	 * @param string $data The input chunk.
	 * @return string The transformed bytes produced from this chunk.
	 */
	protected function process(string $data): string
	{
		// A filter that refused its parameters is still on the stream, and passes the
		// bytes on as they are: the caller was told it is not there.
		return $this->_codec === null ? $data : $this->_codec->add($data);
	}

	/**
	 * Flushes the engine's trailing state when the stream closes.
	 * @return string The final bytes.
	 */
	protected function finish(): string
	{
		return $this->_codec === null ? '' : $this->_codec->finish();
	}
}
