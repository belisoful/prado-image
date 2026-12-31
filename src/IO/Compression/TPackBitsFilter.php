<?php

/**
 * TPackBitsFilter class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/pradosoft/prado
 * @license https://github.com/pradosoft/prado/blob/master/LICENSE
 */

namespace Prado\IO\Compression;

use Belisoful\Image\Compression\PackBitsCompressor;
use Belisoful\Image\Compression\StreamCodec;
use Belisoful\Image\PNGImage;
use Prado\Exceptions\TInvalidDataValueException;
use Prado\Exceptions\TIOException;
use Prado\IO\Filter\TStreamCodecFilter;

/**
 * TPackBitsFilter class.
 *
 * Streams PackBits run-length coding as a PHP stream filter, producing the same bytes
 * as {@see PackBitsCompressor} without buffering the whole stream.  It registers under
 * two names so the direction is chosen at attach time: {@see EncodeName} compresses and
 * {@see DecodeName} decompresses.  {@see registerOnce()} registers both.
 *
 * The filter holds no algorithm of its own: it drives the same incremental
 * {@see \Belisoful\Image\Compression\PackBitsEncoder}/{@see \Belisoful\Image\Compression\PackBitsDecoder} engine that {@see PackBitsCompressor}
 * uses, feeding each bucket to {@see \Belisoful\Image\Compression\StreamCodec::add()} and
 * flushing with {@see \Belisoful\Image\Compression\StreamCodec::finish()} on close, so the two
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
 * set.  Attached without one, it decodes no more than the
 * {@see PNGImage::getMaxInflatedSize() inflation ceiling} the memory budget gives, and data
 * that goes on past that is refused with a {@see TIOException} rather than cut short:
 * PHP hands a read filter what its source gives a read at a time, and what a few
 * kilobytes of it decode to is held whole, as one bucket, before the caller reads a byte
 * of it -- 5 KB decoded to 28 MB, past a memory limit of 32 MB, however little the caller
 * read at a time.  Bounded so, no bucket holds more than the ceiling.  Parameters the
 * filter cannot use are refused when it is attached, with an exception, and the stream
 * is then read and written as if the filter had never been.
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
	use TCodecErrorTrait;

	/** @var string The filter name that compresses. */
	public const EncodeName = 'prado.packbits.encode';

	/** @var string The filter name that decompresses. */
	public const DecodeName = 'prado.packbits.decode';

	/**
	 * @var string The class whose {@see PNGImage::getMaxInflatedSize() inflation ceiling}
	 *   bounds a decode attached without a `maxLength`.
	 */
	public const PngClass = PNGImage::class;

	/**
	 * @var StreamCodec The engine for this instance's direction (set from the filter name).
	 *   A filter that refuses its parameters is not attached, and has none.
	 */
	private StreamCodec $_codec;

	/** @var ?int The most bytes a decode attached without a `maxLength` gives, or null. */
	private ?int $_ceiling = null;

	/** @var int The bytes the decode has given so far. */
	private int $_decoded = 0;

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
	 * decoder the length the attach-time parameters state, or else the inflation ceiling
	 * and one byte more, which is how it is known that the data goes on past it.  A
	 * refusal thrown from here is held by the framework and rethrown by the attach, and
	 * the filter is not attached.
	 * @throws TInvalidDataValueException When the parameters are not ones the filter takes.
	 * @return bool Always true.
	 */
	protected function create(): bool
	{
		$limit = $this->readLimit();
		if ($this->filtername === static::DecodeName) {
			if ($limit === null) {
				$this->_ceiling = static::PngClass::getMaxInflatedSize();
				$limit = min($this->_ceiling, PHP_INT_MAX - 1) + 1;
			}
			$this->_codec = PackBitsCompressor::decoder($limit);
			return true;
		}
		if ($limit !== null) {
			// There is nothing to bound in what is compressed, and a parameter taken and
			// not used is a ceiling the caller believes in.
			throw new TInvalidDataValueException('compressionfilter_parameters_invalid', $this->filtername, get_debug_type($this->params));
		}
		$this->_codec = PackBitsCompressor::encoder();
		return true;
	}

	/**
	 * Reads the most bytes to decode from the attach-time parameters.  Thrown from here,
	 * a refusal is an exception of the library's; answered with false, PHP reports it
	 * with a warning of its own.
	 * @throws TInvalidDataValueException When the parameters are neither absent nor an
	 *   array of nothing but a `maxLength`, a whole number of zero or more.
	 * @return ?int The ceiling, or null when none was given.
	 */
	private function readLimit(): ?int
	{
		$params = $this->params;
		if ($params === null || $params === '') {
			return null;   // attached with no parameters
		}
		$this->assertParameters('maxLength');
		$limit = is_array($params) ? ($params['maxLength'] ?? null) : false;
		if ($limit !== null && (!is_int($limit) || $limit < 0)) {
			throw new TInvalidDataValueException('compressionfilter_parameters_invalid', $this->filtername, get_debug_type($params));
		}
		return $limit;
	}

	/**
	 * Feeds a chunk to the engine.
	 * @param string $data The input chunk.
	 * @throws TIOException When a decode attached without a `maxLength` passes the
	 *   inflation ceiling.
	 * @return string The transformed bytes produced from this chunk.
	 */
	protected function process(string $data): string
	{
		return $this->bounded($this->askCodec(fn (): string => $this->_codec->add($data)));
	}

	/**
	 * Flushes the engine's trailing state when the stream closes.
	 * @throws TIOException When a decode attached without a `maxLength` passes the
	 *   inflation ceiling.
	 * @return string The final bytes.
	 */
	protected function finish(): string
	{
		return $this->bounded($this->askCodec(fn (): string => $this->_codec->finish()));
	}

	/**
	 * Counts what the decode has given against the inflation ceiling it was attached
	 * under, if any.
	 * @param string $bytes What the engine gave.
	 * @throws TIOException When the decode has given more than the ceiling.
	 * @return string The bytes.
	 */
	private function bounded(string $bytes): string
	{
		if ($this->_ceiling !== null && ($this->_decoded += strlen($bytes)) > $this->_ceiling) {
			$this->_isRefused = true;
			throw new TIOException('compressionfilter_output_too_long', $this->filtername, $this->_ceiling);
		}
		return $bytes;
	}
}
