<?php

/**
 * TSourceRange class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/pradosoft/prado
 * @license https://github.com/pradosoft/prado/blob/master/LICENSE
 */

namespace Prado\IO\Image;

use Prado\Exceptions\TInvalidDataTypeException;
use Prado\Exceptions\TIOException;
use Prado\IO\TStream;
use Prado\IO\Util\TStreamHelper;
use Prado\TComponent;
use Psr\Http\Message\StreamInterface;

/**
 * TSourceRange class.
 *
 * A deferred byte payload: a `[offset, length]` window into a still-open, seekable source
 * stream, standing in for a large region — a TIFF strip, a PNG `IDAT`, a JPEG entropy scan
 * — that a streaming reader parsed past without loading.  {@see writeTo()} copies the
 * window straight to a target in bounded memory (via {@see TStreamHelper::copyRange()}), so
 * a container can rewrite its metadata and pass a payload far larger than memory through
 * from source to target untouched.  {@see read()} materializes it, for the whole-string path.
 *
 * A range may carry **patches** ({@see withPatches()}): runs of bytes written in place of
 * the source's own, which is how a part of a payload that was never read is blanked without
 * reading the rest of it.  Every way of taking the bytes gives the patched ones.
 *
 * Both ways of taking the bytes are exact: the source is sought to the offset, whatever
 * that is, and a source that ends before the range does is a {@see TIOException} and never
 * a shorter answer.
 *
 * The source stream must stay open and seekable for the life of the range.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 */
class TSourceRange extends TComponent
{
	/** @var StreamInterface The seekable source stream. */
	private StreamInterface $_source;

	/** @var int The absolute byte offset of the payload in the source. */
	private int $_offset;

	/** @var int The payload length in bytes. */
	private int $_length;

	/**
	 * @var array<int, array{0: int, 1: int|string, 2: int}> The runs written in place of the
	 *   source's bytes, in the order they lie and none over another: where each starts in
	 *   this range, the bytes it is, or how many zeros, and where the run it is what is
	 *   kept of began ({@see clip()}).
	 */
	private array $_patches = [];

	/**
	 * @param StreamInterface $source The seekable source stream.
	 * @param int $offset The absolute byte offset of the payload in the source.
	 * @param int $length The payload length in bytes.
	 */
	public function __construct(StreamInterface $source, int $offset, int $length)
	{
		$this->_source = $source;
		$this->_offset = $offset;
		$this->_length = $length;
	}

	/**
	 * Returns the payload length in bytes.
	 * @return int The length.
	 */
	public function getLength(): int
	{
		return $this->_length;
	}

	/**
	 * Returns a range over the leading bytes of this one, from the same source and offset —
	 * how a container drops the tail of a deferred payload without reading it in.
	 * @param int $length The new length, at most {@see getLength()}.
	 * @return self The shortened range.
	 */
	public function withLength(int $length): self
	{
		return $this->slice(0, $length);
	}

	/**
	 * Returns this range with runs of it replaced: each is written in place of the bytes the
	 * source holds there, and the length of the range does not change.
	 * @param array<int, array{0: int, 1: int|string}> $patches For each run, where it starts
	 *   in this range and the bytes to write there, or a number of zeros to write.  A run is
	 *   cut where the range ends, and where two overlap the earlier one is written whole.
	 * @return self The patched range.
	 */
	public function withPatches(array $patches): self
	{
		$range = new self($this->_source, $this->_offset, $this->_length);
		$range->_patches = $this->clip(array_merge($this->_patches, $patches), 0, $this->_length);
		return $range;
	}

	/**
	 * Cuts runs to a window of this range, puts them in order, and takes off each what a
	 * run before it already covers, so that none lies over another: the earlier is
	 * written whole, as {@see withPatches()} says.  A run is earlier by where it began
	 * when it was given, cut to the window, and of two that began at one place, by the
	 * order they were given in; what is kept of a run remembers where the run began, so
	 * that a run given later is put among the earlier ones as it would have been put among
	 * them whole.
	 * @param array<int, array{0: int, 1: int|string, 2?: int}> $patches The runs, as
	 *   {@see withPatches()} takes them, or as kept: with where the run began.
	 * @param int $from The first byte of the window, counted from the start of this range.
	 * @param int $length The length of the window.
	 * @return array<int, array{0: int, 1: int|string, 2: int}> The runs that lie in the
	 *   window, counted from its start, each with where its run began, counted the same way.
	 */
	private function clip(array $patches, int $from, int $length): array
	{
		$cut = [];
		foreach ($patches as $patch) {
			[$at, $bytes] = $patch;
			$start = max($at, $from);
			$end = min($at + (is_int($bytes) ? $bytes : strlen($bytes)), $from + $length);
			if ($end > $start) {
				$cut[] = [$start, $end, $at, $bytes, max($patch[2] ?? $at, $from)];
			}
		}
		usort($cut, static fn (array $one, array $other): int => $one[4] <=> $other[4]);
		$clipped = [];
		$covered = $from;
		foreach ($cut as [$start, $end, $at, $bytes, $began]) {
			$start = max($start, $covered);
			if ($end > $start) {
				$clipped[] = [$start - $from, is_int($bytes) ? $end - $start : substr($bytes, $start - $at, $end - $start), $began - $from];
				$covered = $end;
			}
		}
		return $clipped;
	}

	/**
	 * Returns a range over part of this one, from the same source: the payload of a chunk
	 * without its header, or one record of many.  It never reaches past this range.  The
	 * runs written over it are found by halving, since they lie in order and none over
	 * another: gone through whole for each slice, the runs of an item stored in ten
	 * thousand extents were gone through ten thousand times when it was read.
	 * @param int $from The first byte, counted from the start of this range.
	 * @param int $length The length wanted.
	 * @return self The range, shorter than asked where this one ends first.
	 */
	public function slice(int $from, int $length): self
	{
		$from = max(0, min($from, $this->_length));
		$range = new self($this->_source, $this->_offset + $from, max(0, min($length, $this->_length - $from)));
		// The first run that ends after the slice begins.
		$low = 0;
		$high = count($this->_patches);
		while ($low < $high) {
			$middle = ($low + $high) >> 1;
			[$at, $bytes] = $this->_patches[$middle];
			if ($at + (is_int($bytes) ? $bytes : strlen($bytes)) <= $from) {
				$low = $middle + 1;
			} else {
				$high = $middle;
			}
		}
		$within = [];
		for ($end = $from + $range->_length; $low < count($this->_patches) && $this->_patches[$low][0] < $end; $low++) {
			$within[] = $this->_patches[$low];
		}
		$range->_patches = $this->clip($within, $from, $range->_length);
		return $range;
	}

	/**
	 * Copies the payload from the source to a target in bounded memory.
	 * @param mixed $target A writable {@see StreamInterface} or PHP stream resource.
	 * @throws TInvalidDataTypeException When the target is neither.
	 * @throws TIOException When the source ends before the range does, or either stream fails.
	 * @return int The number of bytes written (equal to {@see getLength()}).
	 */
	public function writeTo(mixed $target): int
	{
		if (is_resource($target) && get_resource_type($target) === 'stream') {
			$target = TStream::fromResource($target, false);
		}
		if (!$target instanceof StreamInterface) {
			throw new TInvalidDataTypeException('streamio_target_invalid', get_debug_type($target));
		}
		try {
			// The copies are silenced as the writes are: the framework's stream reports a
			// target that stopped taking bytes with a notice and with what it throws.
			$written = 0;
			$at = 0;
			// The runs lie in order and none over another ({@see clip()}).
			foreach ($this->_patches as [$from, $bytes]) {
				if ($from > $at) {
					$written += @TStreamHelper::copyRange($this->_source, $this->_offset + $at, $from - $at, $target);
				}
				if (is_int($bytes)) {
					for ($left = $bytes; $left > 0; $left -= $piece) {
						$written += self::writeAll($target, str_repeat("\0", $piece = min($left, 1048576)));
					}
				} else {
					$written += self::writeAll($target, $bytes);
				}
				$at = $from + (is_int($bytes) ? $bytes : strlen($bytes));
			}
			return $written + @TStreamHelper::copyRange($this->_source, $this->_offset + $at, $this->_length - $at, $target);
		} catch (\RuntimeException $e) {
			// What the framework's streams throw for a source that ends early or a stream
			// that fails is the exception this library answers a file with.
			throw new TIOException('imagefile_stream_failed', $e->getMessage(), $e);
		}
	}

	/**
	 * Writes a whole string to a stream, honoring partial writes.
	 * @param StreamInterface $target The stream.
	 * @param string $bytes The bytes.
	 * @throws TIOException When the target stops accepting bytes.
	 * @return int The number of bytes written.
	 */
	private static function writeAll(StreamInterface $target, string $bytes): int
	{
		$length = strlen($bytes);
		$total = 0;
		while ($total < $length) {
			$written = @$target->write($total === 0 ? $bytes : substr($bytes, $total, TImageFile::WriteSize));   // silenced as TStreamIOTrait::writeBytes() is
			if ($written < 1) {
				throw new TIOException('streamio_write_failed', $total, $length);
			}
			$total += $written;
		}
		return $total;
	}

	/**
	 * Materializes the payload into a string.  This defeats the streaming, so it is for the
	 * whole-string path (a caller that asked a streamed container for its bytes).
	 * @throws TIOException When the source ends before the range does, or cannot be read.
	 * @return string The payload bytes.
	 */
	public function read(): string
	{
		$buffer = TStream::fromString('');
		$this->writeTo($buffer);
		$buffer->seek(0);
		$bytes = $buffer->getContents();
		$buffer->close();
		return $bytes;
	}
}
