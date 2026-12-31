<?php

/**
 * THorizontalPredictorFilter class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/pradosoft/prado
 * @license https://github.com/pradosoft/prado/blob/master/LICENSE
 */

namespace Prado\IO\Compression;

use Belisoful\Image\Compression\HorizontalPredictor;
use Belisoful\Image\Compression\StreamCodec;
use Prado\Exceptions\TInvalidDataValueException;
use Prado\Exceptions\TIOException;
use Prado\IO\Filter\TStreamCodecFilter;

/**
 * THorizontalPredictorFilter class.
 *
 * Streams TIFF horizontal differencing (Predictor 2) as a PHP stream filter, producing
 * the same bytes as {@see HorizontalPredictor} without buffering the whole stream.  It
 * registers under two names so the direction is chosen at attach time: {@see EncodeName}
 * differences and {@see DecodeName} accumulates.  {@see registerOnce()} registers both.
 *
 * The row geometry is passed as the attach-time parameter array: `columns` (pixels per
 * row, required) and `samples` (channels per pixel, default 1), each a whole number.  A
 * geometry the filter cannot use is refused when it is attached, with an exception, and
 * the stream is then read and written as if the filter had never been.  The filter holds
 * no algorithm of its own: it drives the same incremental
 * {@see \Belisoful\Image\Compression\HorizontalPredictorEncoder}/{@see \Belisoful\Image\Compression\HorizontalPredictorDecoder} engine that
 * {@see HorizontalPredictor} uses, so it carries at most one partial row between chunks
 * and transforms a trailing partial row at close, exactly as the whole-string form does.
 *
 * ```php
 * THorizontalPredictorFilter::registerOnce();
 * $s = TStream::fromFile('strip.raw', 'rb');
 * $s->appendFilter(THorizontalPredictorFilter::EncodeName, STREAM_FILTER_READ,
 *     ['columns' => 640, 'samples' => 3]);
 * $differenced = $s->getContents();
 * ```
 *
 * @author Brad Anderson <belisoful@icloud.com>
 */
class THorizontalPredictorFilter extends TStreamCodecFilter
{
	use TCodecErrorTrait;

	/** @var string The filter name that differences. */
	public const EncodeName = 'prado.tiffpredictor.encode';

	/** @var string The filter name that accumulates (undoes the differencing). */
	public const DecodeName = 'prado.tiffpredictor.decode';

	/**
	 * @var StreamCodec The engine for this instance's direction and geometry.  A filter
	 *   that refuses its parameters is not attached, and has none.
	 */
	private StreamCodec $_codec;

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
	 * Picks the engine from the filter name and the row geometry from the attach-time
	 * parameters when PHP creates the filter.  A geometry that cannot be used is thrown
	 * from here, held by the framework and rethrown by the attach, and the filter is not
	 * attached: answered with false alone, PHP reports it with a warning of its own.
	 * @throws TInvalidDataValueException When the parameters are not an array with a
	 *   whole-number `columns` and, if it has one, a whole-number `samples`, or hold more.
	 * @throws TIOException When the columns or the samples are not positive, or a row of
	 *   them is longer than a length can be.
	 * @return bool Always true.
	 */
	protected function create(): bool
	{
		$this->assertParameters('columns', 'samples');
		$params = $this->params;
		$columns = is_array($params) ? ($params['columns'] ?? null) : null;
		$samples = is_array($params) ? ($params['samples'] ?? 1) : null;
		if (!is_int($columns) || !is_int($samples)) {
			throw new TInvalidDataValueException('compressionfilter_parameters_invalid', $this->filtername, get_debug_type($params));
		}
		$this->_codec = $this->askCodec(fn (): StreamCodec => ($this->filtername === static::DecodeName)
			? HorizontalPredictor::decoder($columns, $samples)
			: HorizontalPredictor::encoder($columns, $samples));
		return true;
	}

	/**
	 * Feeds a chunk to the engine.
	 * @param string $data The input chunk.
	 * @return string The transformed bytes produced from this chunk.
	 */
	protected function process(string $data): string
	{
		return $this->askCodec(fn (): string => $this->_codec->add($data));
	}

	/**
	 * Flushes the engine's trailing partial row when the stream closes.
	 * @return string The final bytes.
	 */
	protected function finish(): string
	{
		return $this->askCodec(fn (): string => $this->_codec->finish());
	}
}
