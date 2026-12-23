<?php

/**
 * TSourceReader class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/pradosoft/prado
 * @license https://github.com/pradosoft/prado/blob/master/LICENSE
 */

namespace Prado\IO\Image;

use Prado\Exceptions\TIOException;
use Prado\IO\Stream\TBinaryStream;
use Prado\IO\Stream\TCachingStream;
use Prado\IO\Stream\TStreamDecorator;
use Psr\Http\Message\StreamInterface;

/**
 * TSourceReader class.
 *
 * Reads the source of a file.  It is the framework's {@see TBinaryStream}, but for what it
 * makes of a read that gives nothing: that class takes it for the end of the stream, and so
 * does everything that copies from one, while a pipe, a socket or a stream of another make
 * may only have no bytes yet.  Here such a read is made again ({@see readSome()}), so that
 * nothing given is the end and nothing else, and what reads by that is right to.
 *
 * It also answers which file a stream is on ({@see filesOf()}), which is how a file that is
 * read lazily is not written over itself.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 */
class TSourceReader extends TBinaryStream
{
	/**
	 * @var ?\WeakMap<StreamInterface, string> The file each stream a lazy read was made from
	 *   was on when it was measured ({@see noteSource()}).
	 */
	private static ?\WeakMap $_sources = null;

	/**
	 * Reads up to a number of bytes, and gives none only at the end of the stream
	 * ({@see readSome()}).
	 * @param int $length The most bytes to read.
	 * @throws TIOException When the stream goes on giving nothing without ending, or its
	 *   time ran out.
	 * @return string The bytes read.
	 */
	public function read(int $length): string
	{
		return $length < 1 ? '' : self::readSome($this->getStream(), $length);
	}

	/**
	 * Reads up to a number of bytes from a stream, and gives none only at its end.  A read
	 * that gives nothing from a stream that says it has not ended -- a pipe or a socket
	 * with no bytes yet, a stream of another make -- is made again, up to
	 * {@see TImageFile::MaxEmptyReads} times running.  One that says its time ran out is
	 * not: a read of a socket with a timeout set waits for the whole of it, and sixteen of
	 * those did.
	 * @param StreamInterface $source The stream.
	 * @param int $length The most bytes to read; at least one.
	 * @throws TIOException When the stream goes on giving nothing without ending, or its
	 *   time ran out.
	 * @return string The bytes read: '' at the end of the stream and nowhere else.
	 */
	public static function readSome(StreamInterface $source, int $length): string
	{
		for ($empty = 0; $empty < TImageFile::MaxEmptyReads; $empty++) {
			$piece = $source->read($length);
			if ($piece !== '' || $source->eof()) {
				return $piece;
			}
			if ($source->getMetadata('timed_out') === true) {
				throw new TIOException('streamio_source_timed_out');
			}
		}
		throw new TIOException('streamio_source_stalled', TImageFile::MaxEmptyReads);
	}

	/**
	 * Notes which file a stream is on, for {@see filesOf()} to know it by later: a stream
	 * of another make than the framework's names its file by the path it was opened by, and
	 * a relative one leads nowhere, or to another file, once the process has changed its
	 * directory.  What the framework's decorators wrap is what is noted.
	 * @param StreamInterface $source The stream a lazy read is made from.
	 */
	public static function noteSource(StreamInterface $source): void
	{
		while ($source instanceof TStreamDecorator) {
			$source = $source instanceof TCachingStream ? $source->getRemote() : $source->getStream();   // not the copy one keeps
		}
		if (($file = self::fileOf($source)) !== null) {
			self::$_sources ??= new \WeakMap();
			self::$_sources[$source] = $file;
		}
	}

	/**
	 * Names the files a stream is on: the one it is on now and, for a stream a lazy read
	 * was made from, the one it was on when it was {@see noteSource() noted}.
	 * @param resource|StreamInterface $stream The stream.
	 * @return string[] The names; two streams that share one are on one file.
	 */
	public static function filesOf(mixed $stream): array
	{
		$noted = $stream instanceof StreamInterface ? self::$_sources[$stream] ?? null : null;
		return array_filter([self::fileOf($stream), $noted], is_string(...));
	}

	/**
	 * Names the file a stream is on, by its device and its number there.
	 * @param resource|StreamInterface $stream The stream.
	 * @return ?string The name, or null for a stream on no file, or on one that states no
	 *   number.
	 */
	private static function fileOf(mixed $stream): ?string
	{
		// Silenced: a file that is gone, and a wrapper that does not answer for one, say so
		// with a warning as well as with false.
		if ($stream instanceof StreamInterface) {
			$stat = self::statOf($stream);
		} else {
			$stat = @fstat($stream);
		}
		// Streams in memory are all number 0.
		return $stat !== false && $stat['ino'] !== 0 ? 'file ' . $stat['dev'] . ':' . $stat['ino'] : null;
	}

	/**
	 * Asks for the file the address a PSR-7 stream gives leads to: a path, read by the
	 * system as it is now; one of the process's own descriptors (`php://fd/3`), of which PHP
	 * makes a copy to ask, and closes it; or, through `php://filter` and the
	 * decompressors, the address one of those was opened over.
	 * @param StreamInterface $stream The stream.
	 * @return array|false What `stat()` answers, or false for an address of any other kind.
	 */
	private static function statOf(StreamInterface $stream): array|false
	{
		$uri = $stream->getMetadata('uri');
		$isPath = $stream->getMetadata('wrapper_type') === 'plainfile';
		while (!$isPath && is_string($uri) && preg_match('~^(?:php://filter/(?:.*?/)?resource=|compress\.(?:zlib|bzip2)://)(.*)$~is', $uri, $match) === 1) {
			$uri = $match[1];
			$isPath = !str_contains($uri, '://') || stripos($uri, 'file://') === 0;
		}
		if ($isPath) {
			return is_string($uri) ? @stat($uri) : false;
		}
		// The standard streams are descriptors too, and PHP makes no copy of one it is first asked for.
		$uri = str_ireplace(['php://stdin', 'php://stdout', 'php://stderr'], ['php://fd/0', 'php://fd/1', 'php://fd/2'], is_string($uri) ? $uri : '');
		$copy = preg_match('~^php://fd/\d+$~i', $uri) === 1 ? @fopen($uri, 'r') : false;
		return $copy === false ? false : @fstat($copy);
	}
}
