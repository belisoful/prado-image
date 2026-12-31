<?php

/**
 * TCodecErrorTrait trait file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-image
 * @license https://github.com/belisoful/prado-image/blob/master/LICENSE
 */

namespace Prado\IO\Compression;

use Prado\Exceptions\TInvalidDataValueException;
use Prado\Exceptions\TIOException;

/**
 * TCodecErrorTrait trait.
 *
 * Answers what php-image's codecs refuse with the framework's exception, which is what a
 * reader of a PRADO stream catches.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 */
trait TCodecErrorTrait
{
	/** @var bool Whether the filter has refused its data, after which it has no end to write. */
	private bool $_isRefused = false;

	/**
	 * Calls a codec.
	 * @template T
	 * @param \Closure(): T $call The call.
	 * @throws TIOException When the codec refuses its data or its geometry, with the codec's
	 *   own exception as the previous one.
	 * @return T What the call answers.
	 */
	private function askCodec(\Closure $call): mixed
	{
		try {
			return $call();
		} catch (\RuntimeException $e) {
			$this->_isRefused = true;
			throw new TIOException('compressionfilter_codec_refused', $this->filtername, $e->getMessage(), $e);
		}
	}

	/**
	 * Passes the data on, and ends quietly after a refusal.  PHP calls a filter once more when
	 * its stream is let go, wherever that is, and one whose refusal the caller had caught
	 * threw a second time there.  Data written after a refusal is refused as well; none comes
	 * with the closing call, since PHP reads no further from a stream whose filter failed.
	 * @param mixed $in The input bucket brigade.
	 * @param mixed $out The output bucket brigade.
	 * @param int &$consumed The running count of consumed bytes.
	 * @param bool $closing Whether the stream is closing.
	 * @return int PSFS_PASS_ON.
	 */
	public function filter($in, $out, &$consumed, bool $closing): int
	{
		return $closing && $this->_isRefused ? PSFS_PASS_ON : parent::filter($in, $out, $consumed, $closing);
	}

	/**
	 * Refuses parameters the filter does not know: one passed over is a ceiling or a
	 * geometry the caller believes in.
	 * @param string ...$names The names of the parameters it takes.
	 * @throws TInvalidDataValueException When there is another.
	 */
	private function assertParameters(string ...$names): void
	{
		if (is_array($this->params) && array_diff(array_keys($this->params), $names) !== []) {
			throw new TInvalidDataValueException('compressionfilter_parameters_invalid', $this->filtername, get_debug_type($this->params));
		}
	}
}
