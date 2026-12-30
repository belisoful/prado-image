<?php

/**
 * TCodecErrorTrait trait file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-image
 * @license https://github.com/belisoful/prado-image/blob/master/LICENSE
 */

namespace Prado\IO\Compression;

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
			throw new TIOException('compressionfilter_codec_refused', $this->filtername, $e->getMessage(), $e);
		}
	}
}
