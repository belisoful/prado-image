<?php

/**
 * TImageChunk class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/pradosoft/prado
 * @license https://github.com/pradosoft/prado/blob/master/LICENSE
 */

namespace Prado\IO\Image;

use Prado\Exceptions\TInvalidDataValueException;
use Prado\Exceptions\TIOException;
use Prado\TComponent;

/**
 * TImageChunk class.
 *
 * Describes one chunk of a chunked image container (a PNG chunk or a RIFF chunk).  It
 * records the four-character {@see getType() type}, the payload {@see getSize() size},
 * the byte {@see getOffset() offset} of the payload within the file, and the payload
 * {@see getData() bytes}.
 *
 * A chunk read by a streaming (lazy) parse may hold its bytes as a {@see getDeferredRange()
 * deferred range} into the still-open source instead of loading them, so a large payload
 * (a PNG `IDAT`, the media of an AVI) is written from the source on {@see \Prado\IO\Image\TImageFile::streamTo()}
 * rather than materialized, copied as it lies or read a piece at a time where the writer
 * states a checksum of its own; {@see getData()} materializes it on demand for the
 * whole-string path, and {@see setData()} loads it.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @phpstan-consistent-constructor
 */
class TImageChunk extends TComponent
{
	/** @var string The four-character chunk type. */
	private string $_type;

	/** @var int The payload size in bytes. */
	private int $_size;

	/** @var int The byte offset of the payload within the file. */
	private int $_offset;

	/** @var string The payload bytes (materialized; a deferred chunk fills this on demand). */
	private string $_data;

	/** @var ?TSourceRange The deferred whole-chunk range (length + type + payload + CRC), or null when loaded. */
	private ?TSourceRange $_range = null;

	/** @var ?string The byte that pads an odd payload where it was read as other than zero, '' where there was none, or null for the zero a writer puts there. */
	private ?string $_pad = null;

	/**
	 * @param string $type The four-character chunk type.
	 * @param int $size The payload size in bytes.
	 * @param int $offset The byte offset of the payload within the file.
	 * @param string $data The payload bytes.
	 * @throws TInvalidDataValueException When the type is not four bytes: written, a
	 *   shorter or a longer one moved every byte after it, and the file read back as
	 *   other chunks from there on.
	 */
	public function __construct(string $type, int $size, int $offset, string $data)
	{
		if (strlen($type) !== 4) {
			throw new TInvalidDataValueException('imagechunk_type_invalid', strlen($type));
		}
		$this->_type = $type;
		$this->_size = $size;
		$this->_offset = $offset;
		$this->_data = $data;
		parent::__construct();
	}

	/**
	 * Builds a chunk whose payload is deferred to a range in a still-open source, for a
	 * streaming parse that reads the framing but not the bytes.
	 * @param string $type The four-character chunk type.
	 * @param int $size The payload size in bytes.
	 * @param int $offset The byte offset of the payload within the source.
	 * @param TSourceRange $wholeChunk The whole on-disk chunk range (length + type + payload + CRC).
	 * @throws TInvalidDataValueException When the type is not four bytes.
	 * @return static The deferred chunk.
	 */
	public static function deferred(string $type, int $size, int $offset, TSourceRange $wholeChunk): static
	{
		$chunk = new static($type, $size, $offset, '');
		$chunk->_range = $wholeChunk;
		return $chunk;
	}

	/**
	 * Returns the deferred whole-chunk range, or null when the payload is loaded.  A
	 * streaming writer writes this range from the source and never holds it whole; a loaded
	 * chunk it rebuilds.
	 * @return ?TSourceRange The deferred whole-chunk range.
	 */
	public function getDeferredRange(): ?TSourceRange
	{
		return $this->_range;
	}

	/**
	 * Gives a chunk that was left in its source the range it is written from: the range it
	 * had with some of its bytes changed where they lie ({@see TSourceRange::withPatches()}),
	 * its length the same.  The chunk stays the chunk it was to whatever holds it; a new
	 * one made in its place was no longer the chunk a container had read as its last, and
	 * was written with a byte of padding the file did not have.
	 * @param TSourceRange $wholeChunk The whole chunk range (length + type + payload + CRC).
	 */
	public function setDeferredRange(TSourceRange $wholeChunk): void
	{
		$this->_range = $wholeChunk;
	}

	/**
	 * Returns what a RIFF file held after the chunk's odd payload, where a byte of zero pads
	 * it to an even length: null for that zero, and for a chunk that was not read; the byte
	 * itself where it was another; and '' where there was none and the next chunk, or the
	 * end, came at once.
	 * @return ?string The byte, '' for none, or null for the zero that belongs there.
	 */
	public function getPad(): ?string
	{
		return $this->_pad;
	}

	/**
	 * Sets what is written after the chunk's payload where its length is odd
	 * ({@see getPad()}), so that a file that was only read is written as it was read.
	 * @param ?string $value The byte, '' for none, or null for the zero that belongs there.
	 */
	public function setPad(?string $value): void
	{
		$this->_pad = $value === "\0" ? null : $value;
	}

	/**
	 * Returns the four-character chunk type.
	 * @return string The chunk type.
	 */
	public function getType(): string
	{
		return $this->_type;
	}

	/**
	 * Returns the payload size in bytes.
	 * @return int The payload size.
	 */
	public function getSize(): int
	{
		return $this->_size;
	}

	/**
	 * Returns the number of payload bytes the chunk holds: the length of its data or, for
	 * a deferred chunk, the size it states.  A chunk the end of the file cut short states
	 * more than it holds, and a report of what a file holds counts these.
	 * @return int The payload bytes held.
	 */
	public function getHeldSize(): int
	{
		return $this->getDeferredRange() !== null ? $this->getSize() : strlen($this->getData());
	}

	/**
	 * Returns the byte offset of the payload within the file.
	 * @return int The payload offset.
	 */
	public function getOffset(): int
	{
		return $this->_offset;
	}

	/**
	 * Returns the payload bytes, materializing a deferred chunk from its source on demand.
	 * A chunk is deferred because it may be longer than memory, so one left in its source
	 * is read whole only where a file of that length would be
	 * ({@see TImageFile::assertFileSize()}).
	 * @throws TIOException When the chunk was left in its source and is longer than may be
	 *   read whole, or its source ends before it does.
	 * @return string The payload.
	 */
	public function getData(): string
	{
		if ($this->_range !== null) {
			TImageFile::assertFileSize($this->_size);
			return $this->_range->slice(8, $this->_size)->read();   // past the 4-byte length + 4-byte type
		}
		return $this->_data;
	}

	/**
	 * Sets the payload bytes, updating the recorded size and loading the chunk (a deferred
	 * range is dropped, since the payload is now held directly).  A payload of another
	 * length is padded as one is, whatever followed the old one ({@see getPad()}).
	 * @param string $value The payload.
	 */
	public function setData(string $value): void
	{
		$this->_pad = strlen($value) === $this->getHeldSize() ? $this->_pad : null;
		$this->_data = $value;
		$this->_size = strlen($value);
		$this->_range = null;
	}
}
