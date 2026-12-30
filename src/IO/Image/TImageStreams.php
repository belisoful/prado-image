<?php

/**
 * TImageStreams class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-image
 * @license https://github.com/belisoful/prado-image/blob/master/LICENSE
 */

namespace Prado\IO\Image;

use Belisoful\Image\Meta\EXIF;
use Belisoful\Image\TIFFImage;
use Prado\Exceptions\TIOException;
use Prado\IO\Stream\TFreeSpaceStream;
use Prado\IO\Stream\TReservedSpaceMode;
use Prado\IO\Stream\TReservedSpaceStream;
use Prado\IO\TStream;
use Psr\Http\Message\StreamInterface;

/**
 * TImageStreams class.
 *
 * Hands the bytes php-image composes to PRADO's stream decorators, so that an Exif block
 * or a TIFF file can be edited in place around its private spaces: the maker notes, which
 * hold offsets of their own and are written where they were read.  The stream is over a
 * copy, and nothing written to it reaches the object.
 *
 * In {@see TReservedSpaceMode::Clip}, the default, a read at a private space gives nothing
 * while the stream is not at its end, so a loop on `eof()` never ends there.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 */
class TImageStreams
{
	/**
	 * Returns a stream over the composed bytes that keeps the private spaces from reads
	 * and writes.
	 * @param EXIF|TIFFImage $image The Exif block or the TIFF file.
	 * @param string $mode What meeting a private space does, a {@see TReservedSpaceMode}.
	 *   Default {@see TReservedSpaceMode::Clip}.
	 * @throws TIOException When the temporary stream does not take every byte.
	 * @return TReservedSpaceStream The stream.
	 */
	public static function toReservedSpaceStream(EXIF|TIFFImage $image, string $mode = TReservedSpaceMode::Clip): TReservedSpaceStream
	{
		$bytes = $image->toBinary();   // composed first, since that is what places the spaces
		return new TReservedSpaceStream(static::streamOf($bytes), $image->getReservedSpaces(), $mode);
	}

	/**
	 * Returns a stream of the composed bytes without the private spaces.
	 * @param EXIF|TIFFImage $image The Exif block or the TIFF file.
	 * @throws TIOException When the temporary stream does not take every byte.
	 * @return TFreeSpaceStream The stream.
	 */
	public static function toFreeSpaceStream(EXIF|TIFFImage $image): TFreeSpaceStream
	{
		$bytes = $image->toBinary();
		return new TFreeSpaceStream(static::streamOf($bytes), $image->getReservedSpaces());
	}

	/**
	 * Makes a rewound stream that holds the given bytes.  Past two megabytes PRADO's
	 * temporary stream is a file, and a full directory takes part of the bytes: a stream
	 * that ends early is refused rather than handed back.
	 * @param string $bytes The contents.
	 * @throws TIOException When the stream does not take every byte.
	 * @return StreamInterface The stream, at its start.
	 */
	protected static function streamOf(string $bytes): StreamInterface
	{
		$stream = static::openTemporaryStream();
		for ($at = 0, $length = strlen($bytes); $at < $length; $at += $written) {
			$written = $stream->write($at === 0 ? $bytes : substr($bytes, $at));
			if ($written < 1) {
				throw new TIOException('imagestreams_write_incomplete', $at, $length);
			}
		}
		$stream->rewind();
		return $stream;
	}

	/**
	 * Opens the empty stream {@see streamOf()} fills, which a subclass can replace.
	 * @return StreamInterface An empty stream, open for reading and writing.
	 */
	protected static function openTemporaryStream(): StreamInterface
	{
		return TStream::fromTemp();
	}
}
