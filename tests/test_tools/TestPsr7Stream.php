<?php

/**
 * TestPsr7Stream class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/php-image
 * @license https://github.com/belisoful/php-image/blob/master/LICENSE
 */

use Psr\Http\Message\StreamInterface;

/**
 * A minimal, string-backed PSR-7 stream for the tests.
 *
 * The library consumes {@see StreamInterface} but no longer implements one, so its tests
 * hand it a stream of foreign make.  This double stands in for any third-party PSR-7
 * implementation a caller might use, and {@see TestNonSeekableStream},
 * {@see TestBoundedSeekStream}, {@see TestWindowStream}, {@see TestMisstatedStream} and
 * {@see TestInnerWindowStream} narrow it to the awkward cases the lazy readers must survive.
 */
class TestPsr7Stream implements StreamInterface
{
	/** @var string The backing bytes. */
	protected string $_data;

	/** @var int The read/write position. */
	protected int $_pos = 0;

	public function __construct(string $data = '')
	{
		$this->_data = $data;
	}

	public function __toString(): string
	{
		$this->_pos = 0;
		return $this->getContents();
	}

	public function close(): void
	{
	}

	public function detach()
	{
		return null;
	}

	public function getSize(): ?int
	{
		return strlen($this->_data);
	}

	public function tell(): int
	{
		return $this->_pos;
	}

	public function eof(): bool
	{
		return $this->_pos >= strlen($this->_data);
	}

	public function isSeekable(): bool
	{
		return true;
	}

	public function seek(int $offset, int $whence = SEEK_SET): void
	{
		$target = match ($whence) {
			SEEK_CUR => $this->_pos + $offset,
			SEEK_END => strlen($this->_data) + $offset,
			default => $offset,
		};
		if ($target < 0) {
			throw new \RuntimeException('Cannot seek before the start of the stream');
		}
		$this->_pos = $target;
	}

	public function rewind(): void
	{
		$this->seek(0);
	}

	public function isWritable(): bool
	{
		return true;
	}

	public function write(string $string): int
	{
		$this->_data = substr_replace($this->_data, $string, $this->_pos, strlen($string));
		$this->_pos += strlen($string);
		return strlen($string);
	}

	public function isReadable(): bool
	{
		return true;
	}

	public function read(int $length): string
	{
		if ($length < 1 || $this->eof()) {
			return '';
		}
		$chunk = substr($this->_data, $this->_pos, $length);
		$this->_pos += strlen($chunk);
		return $chunk;
	}

	public function getContents(): string
	{
		$rest = substr($this->_data, $this->_pos);
		$this->_pos = strlen($this->_data);
		return $rest;
	}

	public function getMetadata(?string $key = null): mixed
	{
		$meta = ['seekable' => $this->isSeekable(), 'mode' => 'r+b'];
		return $key === null ? $meta : ($meta[$key] ?? null);
	}
}

/**
 * A PSR-7 stream that reports itself unseekable and refuses every seek.
 */
class TestNonSeekableStream extends TestPsr7Stream
{
	public function isSeekable(): bool
	{
		return false;
	}

	public function seek(int $offset, int $whence = SEEK_SET): void
	{
		throw new \RuntimeException('Cannot seek a non-seekable stream');
	}

	public function rewind(): void
	{
		throw new \RuntimeException('Cannot seek a non-seekable stream');
	}
}

/**
 * A seekable PSR-7 stream that refuses an absolute seek past its end, reporting the
 * failure the PSR-7 way — a \RuntimeException raised by the stream itself.
 */
class TestBoundedSeekStream extends TestPsr7Stream
{
	/** @var int The number of seeks refused so far. */
	public int $refusals = 0;

	public function seek(int $offset, int $whence = SEEK_SET): void
	{
		if ($whence === SEEK_SET && $offset > strlen($this->_data)) {
			$this->refusals++;
			throw new \RuntimeException("Cannot seek to $offset, past the end of the stream");
		}
		parent::seek($offset, $whence);
	}
}

/**
 * A window over part of a longer stream, as a caller hands a reader one block of a file: it
 * seeks from its start and from where it stands, and refuses a seek from its end, which
 * PSR-7 lets any stream do.  It states its size unless told not to.
 */
class TestWindowStream extends TestPsr7Stream
{
	/**
	 * @param string $data The bytes of the window.
	 * @param bool $sized Whether the window states its size. Default true.
	 */
	public function __construct(string $data = '', private bool $sized = true)
	{
		parent::__construct($data);
	}

	public function getSize(): ?int
	{
		return $this->sized ? parent::getSize() : null;
	}

	public function seek(int $offset, int $whence = SEEK_SET): void
	{
		if ($whence === SEEK_END) {
			throw new \RuntimeException('This window does not seek from its end');
		}
		parent::seek($offset, $whence);
	}
}

/**
 * A stream that may not say truly where it ends: its stated size can be more or less than
 * the bytes it holds, or none, and can change from one asking to the next; it refuses a
 * seek from its end, or allows it and then says it stands somewhere else.  It counts the
 * reads made of it.
 */
class TestMisstatedStream extends TestPsr7Stream
{
	/** @var int The reads asked of the stream. */
	public int $reads = 0;

	/**
	 * @param string $data The bytes.
	 * @param array<int, ?int> $sizeErrors How far from the truth each answer of getSize() is,
	 *   one asking after another and the last from then on; null is no answer.
	 * @param ?int $endError How much more than the truth tell() answers while the stream
	 *   stands at its end; null refuses the seek from the end.
	 */
	public function __construct(string $data = '', private array $sizeErrors = [0], private ?int $endError = null)
	{
		parent::__construct($data);
	}

	public function getSize(): ?int
	{
		$error = count($this->sizeErrors) > 1 ? array_shift($this->sizeErrors) : $this->sizeErrors[0];
		return $error === null ? null : strlen($this->_data) + $error;
	}

	public function tell(): int
	{
		return $this->_pos + ($this->_pos === strlen($this->_data) ? (int) $this->endError : 0);
	}

	public function seek(int $offset, int $whence = SEEK_SET): void
	{
		if ($whence === SEEK_END && $this->endError === null) {
			throw new \RuntimeException('This stream does not seek from its end');
		}
		parent::seek($offset, $whence);
	}

	public function read(int $length): string
	{
		$this->reads++;
		return parent::read($length);
	}

	/**
	 * Makes the stream longer or shorter, as a file is that another handle writes to.
	 * @param string $data The bytes it holds from now on.
	 */
	public function replace(string $data): void
	{
		$this->_data = $data;
	}
}

/**
 * A window over part of a longer stream that is itself a stream: the bytes before and
 * after the window are in the stream under it and are never given.  It refuses a seek from
 * its end, and states its own length or, told to, the size of the stream under it -- which
 * is how a window can state more than it gives.
 */
class TestInnerWindowStream extends TestPsr7Stream
{
	/**
	 * @param StreamInterface $inner The longer stream.
	 * @param int $offset Where the window starts in it.
	 * @param int $length The length of the window.
	 * @param bool $reportsInnerSize Whether getSize() answers the size of the longer stream.
	 */
	public function __construct(private StreamInterface $inner, private int $offset, private int $length, private bool $reportsInnerSize = false)
	{
		parent::__construct();
	}

	public function getSize(): ?int
	{
		return $this->reportsInnerSize ? $this->inner->getSize() : $this->length;
	}

	public function eof(): bool
	{
		return $this->_pos >= $this->length;
	}

	public function seek(int $offset, int $whence = SEEK_SET): void
	{
		if ($whence === SEEK_END) {
			throw new \RuntimeException('This window does not seek from its end');
		}
		parent::seek($offset, $whence);
	}

	public function read(int $length): string
	{
		$length = min($length, $this->length - $this->_pos);
		if ($length < 1) {
			return '';
		}
		$this->inner->seek($this->offset + $this->_pos);
		$chunk = $this->inner->read($length);
		$this->_pos += strlen($chunk);
		return $chunk;
	}

	public function getContents(): string
	{
		return $this->read($this->length);
	}
}

/**
 * A PSR-7 stream that lets another fiber run before each read, as one over a socket or an
 * event loop does.  Outside a fiber it reads as its parent does.
 */
class TestSuspendingStream extends TestPsr7Stream
{
	public function read(int $length): string
	{
		if (\Fiber::getCurrent() !== null) {
			\Fiber::suspend();
		}
		return parent::read($length);
	}
}
