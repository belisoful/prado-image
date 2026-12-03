<?php

/**
 * TStreamIOTrait trait file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/pradosoft/prado
 * @license https://github.com/pradosoft/prado/blob/master/LICENSE
 */

namespace Prado\IO\Image;

use Prado\Exceptions\TInvalidDataTypeException;
use Prado\Exceptions\TIOException;
use Prado\IO\TResourceType;
use Prado\IO\TStream;
use Psr\Http\Message\StreamInterface;

/**
 * TStreamIOTrait trait.
 *
 * Gives a composable metadata or container class PSR-7 stream and PHP resource IO:
 * {@see writeTo()} composes the object (via its `toBinary()`) into any writable
 * {@see StreamInterface} or stream resource, and {@see sourceBytes()} drains any
 * string, {@see StreamInterface}, or stream resource into bytes for the class's
 * parsing factories.  {@see readFile()} and {@see fileBytes()} read a whole file within
 * the {@see TImageFile::getMaxFileSize() file ceiling}, and {@see writeFile()} is what a
 * class's `save()` writes through, so a file is replaced whole or left alone.
 *
 * Every framework stream flows through both sides: a {@see TStream}, a windowed
 * {@see \Prado\IO\Stream\TLimitStream}, or a typed {@see \Prado\IO\Stream\TBinaryStream}
 * (which is itself a PSR-7 stream decorator) — and a raw PHP resource (a
 * {@see \Prado\IO\TResource} handle) is wrapped without taking ownership, so
 * `TStream::asResource()` round-trips too.
 *
 * ```php
 * $jpeg = TJPEG::fromStream($binaryStream);          // TBinaryStream in
 * $jpeg->writeTo(fopen('php://temp', 'w+b'));        // resource out
 * $exif->writeTo(TStream::fromFile('exif.bin', 'wb'));
 * ```
 *
 * @author Brad Anderson <belisoful@icloud.com>
 */
trait TStreamIOTrait
{
	/**
	 * Composes the object and writes the bytes to a stream or stream resource,
	 * honoring partial writes.
	 * @param mixed $target A writable {@see StreamInterface} or PHP stream resource.
	 * @throws TInvalidDataTypeException When the target is neither.
	 * @throws TIOException When the target stops accepting bytes.
	 * @return int The number of bytes written.
	 */
	public function writeTo(mixed $target): int
	{
		return static::guardStream(function () use ($target): int {
			if (static::isStreamResource($target)) {
				$target = TStream::fromResource($target, false);
			}
			if (!$target instanceof StreamInterface) {
				throw new TInvalidDataTypeException('streamio_target_invalid', get_debug_type($target));
			}
			return static::writeBytes($target, (string) $this->toBinary());
		});
	}

	/**
	 * Tells whether a value is a PHP stream resource.  A resource of another kind -- a
	 * stream context, a handle that was closed -- is not one the stream layer takes, and
	 * is refused as any other value that is no byte source or target is.
	 * @param mixed $value The value.
	 * @return bool Whether it is an open stream resource.
	 */
	protected static function isStreamResource(mixed $value): bool
	{
		return is_resource($value) && get_resource_type($value) === TResourceType::Stream;
	}

	/**
	 * Writes a whole string to a stream, honoring partial writes.
	 * @param StreamInterface $target The stream.
	 * @param string $bytes The bytes to write.
	 * @throws TIOException When the target stops accepting bytes.
	 * @return int The number of bytes written.
	 */
	protected static function writeBytes(StreamInterface $target, string $bytes): int
	{
		$length = strlen($bytes);
		$total = 0;
		while ($total < $length) {
			// Only what a call may take is cut from the rest.  Cut whole on every pass, the
			// rest was copied once for each write a slow target accepted in part: the
			// square of their count.
			// Silenced: a target that has stopped taking bytes says so with a notice as
			// well as with what the write answers, which is what is acted on here.
			$written = @$target->write($total === 0 ? $bytes : substr($bytes, $total, 0x10000));
			if ($written < 1) {
				throw new TIOException('streamio_write_failed', $total, $length);
			}
			$total += $written;
		}
		return $total;
	}

	/**
	 * Makes a rewound stream that holds the given bytes, for the accessors that hand a
	 * caller a stream of composed output.  Past two megabytes the framework's temporary
	 * stream is a file in the temporary directory, and a full one takes part of the
	 * bytes: the stream is held to every one of them, and one that ends early is refused
	 * rather than handed back.
	 * @param string $bytes The contents.
	 * @throws TIOException When the stream does not take every byte.
	 * @return StreamInterface The stream, positioned at its start.
	 */
	protected static function streamOf(string $bytes): StreamInterface
	{
		$stream = static::openTemporaryStream();
		if ($bytes !== '') {
			static::guardStream(static function () use ($stream, $bytes): void {
				static::writeBytes($stream, $bytes);
				$stream->rewind();
			});
		}
		return $stream;
	}

	/**
	 * Opens the empty stream {@see streamOf()} fills.  It is its own method so that a
	 * subclass can hand back another, and a test one that fills up.
	 * @return StreamInterface An empty stream, open for reading and writing.
	 */
	protected static function openTemporaryStream(): StreamInterface
	{
		return TStream::fromTemp();
	}

	/**
	 * Writes bytes to a file so that it holds the old content or the new and never part of
	 * one: they go to a temporary file beside the target, which is then renamed over it.
	 * The replacement keeps the target's permission bits and its group, and a symbolic link
	 * is followed to the file it names rather than replaced.
	 *
	 * Whatever stops that leaves the original as it was and throws: a write that fails
	 * part-way (a full disk), a directory that will not take the temporary file (read-only),
	 * a rename that is refused (a file mounted on its own).  The bytes are never written
	 * over the file in place instead, because a write in place that fails has already
	 * destroyed what it was replacing; a caller who wants one all the same hands
	 * {@see writeTo()} a handle it opened itself.
	 *
	 * Only where there is no file to replace are the bytes written directly: a path that
	 * begins with the scheme of a stream wrapper PHP has registered, other than `file://`,
	 * and a target that is not a regular file -- a device, a pipe.  A `://` anywhere else
	 * in a path is part of a file's name, and so is a scheme PHP does not know.
	 *
	 * What this does not do: the new file is not flushed to the disk before the rename, so
	 * a power failure just after can still lose it; and since it is a new file, the owner,
	 * any access-control list and any hard links of the old one do not carry over -- only
	 * the group and the permission bits, and of those not the set-user-id, set-group-id and
	 * sticky bits.  Where the process may not give the new file the old one's group, the
	 * group it does get is allowed no more than everyone is, so the file can come back
	 * narrower and never wider.  A file that does not allow writing is not replaced, though
	 * a rename would do it.  A link is followed wherever it leads, so a caller writing into
	 * a directory other people can write to checks for one itself.  The messages of the
	 * exceptions name the path as it was given.
	 * @param string $path The destination file path.
	 * @param string $bytes The bytes to write.
	 * @throws TIOException When the file cannot be written, or cannot be replaced.
	 * @return int The number of bytes written.
	 */
	protected function writeFile(string $path, string $bytes): int
	{
		return $this->replaceFile($path, fn ($handle): false|int => $this->writeHandle($handle, $bytes), strlen($bytes));
	}

	/**
	 * Replaces a file with what a function writes, as {@see writeFile()} describes: to a
	 * temporary file beside the target that is renamed over it, or directly where there is
	 * no file to replace.  This is how a container too long to hold is saved -- the function
	 * streams it -- with the same promise that the file holds the old content or the new.
	 * @param string $path The destination file path.
	 * @param \Closure $write Writes the content to the open handle it is given and answers
	 *   the number of bytes written, or false; it may throw.
	 * @param ?int $length The number of bytes the function must write, or null where it
	 *   answers for that itself by throwing when it wrote too few.
	 * @throws TIOException When the file cannot be written, or cannot be replaced.
	 * @return int The number of bytes written.
	 */
	protected function replaceFile(string $path, \Closure $write, ?int $length = null): int
	{
		if (!static::isFilePath($path)) {
			throw new TIOException('imagefile_unwritable', $path);
		}
		$name = $path;
		if (stripos($name, 'file://') === 0) {
			$name = substr($name, 7);   // a file by its long name is replaced like any other
			if (stripos($name, 'localhost/') === 0) {
				$name = substr($name, 9);   // and so is one whose long name says which host: this one
			}
			if (!str_starts_with($name, '/')) {
				// What follows the scheme is a host, and PHP opens no file on another one.
				// Taken for a path, it named a file under the working directory.
				throw new TIOException('imagefile_other_host', $path);
			}
		}
		$target = self::isWrapperPath($name) ? null : self::replaceableFile($name);
		if ($target !== null && is_file($target) && !is_writable($target)) {
			// Renaming a new file over it asks leave of the directory alone, and so would
			// replace a file that says it is not to be written to.
			throw new TIOException('imagefile_read_only', $path);
		}
		// Named for nothing but chance, so a target whose own name is as long as a name may
		// be still has room for one beside it.
		$temp = $target === null ? null : dirname($target) . DIRECTORY_SEPARATOR . '.' . bin2hex(random_bytes(8)) . '.tmp';
		$handle = $temp === null ? @fopen($name, 'wb') : @fopen($temp, 'xb');
		if ($handle === false) {
			throw new TIOException($temp === null ? 'imagefile_unwritable' : 'imagefile_no_temporary_file', $path);
		}
		// The permission bits go on before the bytes do.  Made with the process's defaults
		// and corrected afterwards, the new content of a private file stood readable to
		// others for as long as the write took.
		$old = $temp === null ? false : @stat($target);
		if ($old !== false) {
			$mode = $old['mode'] & 0o777;
			if (!$this->changeGroup($temp, $old['gid'])) {
				// The group the new file was made with is not the one those bits were
				// given to: it gets what everyone has and no more.
				$mode = ($mode & ~0o070) | ($mode & ($mode << 3) & 0o070);
			}
			@chmod($temp, $mode);
		}
		$written = false;
		try {
			$written = $write($handle);
		} finally {
			fclose($handle);
			if ($temp !== null && ($written === false || ($length !== null && $written !== $length))) {
				@unlink($temp);   // also when the write threw: nothing is left beside the file
			}
		}
		if ($written === false || ($length !== null && $written !== $length)) {
			throw new TIOException('imagefile_unwritable', $path);
		}
		if ($temp !== null && !@rename($temp, $target)) {
			@unlink($temp);
			throw new TIOException('imagefile_rename_refused', $path);
		}
		return $written;
	}

	/**
	 * Tells whether a path is one a stream wrapper opens and not a file's: it begins with
	 * a scheme, and PHP has a wrapper registered under it.  A path that merely holds `://`
	 * -- a directory named `x:` -- is a file's, and PHP opens it as one.
	 * @param string $path The path.
	 * @return bool Whether a wrapper opens it.
	 */
	private static function isWrapperPath(string $path): bool
	{
		return preg_match('/^([a-z][a-z0-9+.\-]*):\/\//i', $path, $match) === 1
			&& in_array(strtolower($match[1]), stream_get_wrappers(), true);
	}

	/**
	 * Gives a file a group.  A seam: a test overrides it to stand in for a process that is
	 * not a member of the group, which no test can arrange for real.
	 * @param string $file The file.
	 * @param int $group The group's id.
	 * @return bool Whether the file has that group now.
	 */
	protected function changeGroup(string $file, int $group): bool
	{
		return @chgrp($file, $group);
	}

	/**
	 * Resolves the file a path's bytes are to replace.
	 * @param string $path The destination file path.
	 * @return ?string The file to write beside and rename over -- a link followed to the
	 *   file it names, whether or not that file exists yet, and a path that names nothing
	 *   yet as it stands -- or null when the path is not a regular file to replace: a
	 *   device, a pipe, a directory, links that lead only to one another.
	 */
	private static function replaceableFile(string $path): ?string
	{
		// PHP remembers where a link led for two minutes, and a link another process has
		// pointed elsewhere since would have the file it used to name replaced.
		clearstatcache(true, $path);
		$target = realpath($path);
		if ($target !== false) {
			return is_file($target) ? $target : null;
		}
		// It names nothing yet: itself, or, through links to nothing, the file they name.
		for ($hops = 0; $hops < 16 && is_link($path); $hops++) {   // as many as a system follows, about
			$next = (string) readlink($path);
			$path = str_starts_with($next, DIRECTORY_SEPARATOR) ? $next : dirname($path) . DIRECTORY_SEPARATOR . $next;
		}
		return is_link($path) ? null : $path;
	}

	/**
	 * Writes bytes to an open file.  A seam: a test overrides it to stand in for a disk
	 * that fills part-way through a write, which no test can arrange for real.
	 * @param resource $handle The open file.
	 * @param string $bytes The bytes to write.
	 * @return false|int The number of bytes written, or false on failure.
	 */
	protected function writeHandle($handle, string $bytes): false|int
	{
		// A disk that fills says so with a notice as well as with the count it returns.
		return @fwrite($handle, $bytes);
	}

	/**
	 * Drains a byte source: a string is returned as-is, a {@see StreamInterface} is
	 * read from its current position to the end, and a PHP stream resource is wrapped
	 * (without taking ownership) and read the same way.
	 * @param mixed $source The string, stream, or stream resource.
	 * @param ?int $limit The most bytes to read from a stream, or null to read to its end.
	 *   A caller that must not hold more than a ceiling asks for one byte over it, and
	 *   getting that many is how it knows the source is longer.
	 * @throws TInvalidDataTypeException When the source is none of those.
	 * @return string The bytes.
	 */
	protected static function sourceBytes(mixed $source, ?int $limit = null): string
	{
		if (is_string($source)) {
			return $source;
		}
		if (static::isStreamResource($source)) {
			$source = TStream::fromResource($source, false);
		}
		if (!$source instanceof StreamInterface) {
			throw new TInvalidDataTypeException('streamio_source_invalid', get_debug_type($source));
		}
		if ($limit === null) {
			return $source->getContents();
		}
		// Gathered a piece at a time: asked for a length, PHP's own whole-stream read
		// allocates all of it before it reads any, however short the stream is.
		$data = '';
		while (strlen($data) < $limit) {
			$piece = $source->read(min($limit - strlen($data), 0x100000));
			if ($piece === '') {
				break;   // the end, or a stream that yields nothing: it is not waited on
			}
			$data .= $piece;
		}
		return $data;
	}

	/**
	 * Drains a byte source that is a whole file, within the
	 * {@see TImageFile::getMaxFileSize() file ceiling}: reading stops one byte past the
	 * ceiling, so a source longer than memory is refused instead of exhausting it.
	 * @param mixed $source The string, stream, or stream resource.
	 * @throws TInvalidDataTypeException When the source is none of those.
	 * @throws TIOException When the source is longer than the ceiling.
	 * @return string The bytes.
	 */
	protected static function fileBytes(mixed $source): string
	{
		$ceiling = TImageFile::getMaxFileSize();
		$bytes = static::sourceBytes($source, $ceiling === null ? null : min($ceiling, PHP_INT_MAX - 1) + 1);
		TImageFile::assertFileSize(strlen($bytes));
		return $bytes;
	}

	/**
	 * Tells whether a path can name a file at all: it is not empty, and holds no NUL.
	 * PHP answers either with an error of another kind than a file that cannot be opened,
	 * so both are turned away before they are tried.
	 * @param string $path The path.
	 * @return bool Whether the path can be opened.
	 */
	protected static function isFilePath(string $path): bool
	{
		return $path !== '' && !str_contains($path, "\0");
	}

	/**
	 * Runs a reading or a writing of a stream, and gives what the framework's stream layer
	 * throws for a stream that ends before it should, or cannot be read or written, as
	 * the exception this library answers a file with.
	 * @param \Closure $work The reading or the writing.
	 * @throws TIOException When the stream fails under it.
	 * @return mixed What the work returns.
	 */
	protected static function guardStream(\Closure $work): mixed
	{
		try {
			return $work();
		} catch (\RuntimeException | \InvalidArgumentException $e) {
			// With what was thrown kept, so that a caller can tell a source that ended
			// from a network that failed.
			throw new TIOException('imagefile_stream_failed', $e->getMessage(), $e);
		}
	}

	/**
	 * Reads a file whole, within the {@see TImageFile::getMaxFileSize() file ceiling}.
	 * @param string $path The file path.
	 * @throws TIOException When the file cannot be read, or is longer than the ceiling.
	 * @return string The bytes.
	 */
	protected static function readFile(string $path): string
	{
		// Asked of a scheme PHP does not know, even whether it is a directory is a warning.
		$handle = static::isFilePath($path) && !@is_dir($path) ? @fopen($path, 'rb') : false;
		if ($handle === false) {
			throw new TIOException('imagefile_unreadable', $path);
		}
		try {
			return static::fileBytes($handle);
		} finally {
			fclose($handle);
		}
	}
}
