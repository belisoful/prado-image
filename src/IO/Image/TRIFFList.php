<?php

/**
 * TRIFFList class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/pradosoft/prado
 * @license https://github.com/pradosoft/prado/blob/master/LICENSE
 */

namespace Prado\IO\Image;

use Prado\Exceptions\TInvalidDataTypeException;
use Prado\Exceptions\TIOException;

/**
 * TRIFFList class.
 *
 * One `LIST` chunk of a RIFF container.  A list's payload is a four-character list type
 * (such as `INFO`, `hdrl`, or `exif`) followed by a nested chunk sequence in exactly the
 * grammar the container itself uses, so a list is both a {@see TImageChunk} to whatever
 * holds it and a chunk collection in its own right.  Lists nest: AVI's `LIST hdrl` holds
 * a `LIST strl` per stream.
 *
 * The children are **materialized on demand** — a list nobody looks into keeps its payload
 * exactly as it was read.  Once they are materialized the payload is always recomposed
 * from them, so a child edited in place is never lost to a stale copy, and the payload is
 * let go: held beside its children, every list read was held twice, and a file whose
 * header lists were large stood at six times its length.  Recomposition is byte-faithful
 * because the walker hands back any trailing bytes that are not a whole chunk and
 * {@see getData()} re-appends them, and a last child the list held less of than it states
 * states what it stated while it is still the last ({@see TRIFF::statedLength()}).
 *
 * A **deferred** list (one {@see TRIFF::fromStreamLazy()} was told to keep as a range into
 * its source, such as AVI's multi-gigabyte `LIST movi`) is deliberately not one of these:
 * it stays an opaque {@see TImageChunk} that streams straight through, because parsing it
 * is the one thing a lazy read exists to avoid.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 */
class TRIFFList extends TImageChunk
{
	/**
	 * @var class-string<TRIFF> The container whose chunks this list's children are read as.
	 *   A subclass names its own here to have that used instead.
	 */
	public const RiffClass = TRIFF::class;

	/**
	 * The deepest list nesting the walker follows.  Beyond it a `LIST` is kept as a plain
	 * {@see TImageChunk}, so a cyclic or hostile file cannot recurse without bound.
	 */
	public const MaxDepth = 16;

	/** @var string The four-character list type (e.g. 'INFO', 'hdrl', 'exif'). */
	private string $_listType;

	/** @var int The nesting depth of this list, counted from the container's own chunks. */
	private int $_depth;

	/** @var ?array<int, TImageChunk> The child chunks, or null until materialized. */
	private ?array $_children = null;

	/** @var string Trailing payload bytes that are not a whole chunk, kept for a faithful rewrite. */
	private string $_remainder = '';

	/** @var ?TImageChunk The last child as it was read, where its length is odd and the list ended on it unpadded. */
	private ?TImageChunk $_unpadded = null;

	/**
	 * @var ?array{0: TImageChunk, 1: int, 2: int} The last child as it was read, where it
	 *   states more than the list holds of it: the child, the size it states and the bytes it held.
	 */
	private ?array $_cutShort = null;

	/** @var bool Whether the container's sizes are big-endian, as an `RIFX` container's are. */
	private bool $_bigEndian = false;

	/**
	 * @var int The chunks counted in the walk this list was found by; shared with it by
	 *   reference.  The property states no type on purpose, and neither does the next: PHP
	 *   checks a value assigned through a reference against every typed property the
	 *   reference is bound to, so with a type here each chunk counted cost a check for
	 *   every list the walk had found -- the square of the lists a file holds.
	 */
	private $_partCount = 0;

	/** @var ?int The length of the data that walk covers, or null when this list is a walk of its own. */
	private $_partBytes;

	/** @var ?int The length of the source that walk was a lazy read of, or null when it read the whole. */
	private ?int $_partLength = null;

	/**
	 * @param string $type The four-character chunk type (`LIST`).
	 * @param int $size The payload size in bytes.
	 * @param int $offset The byte offset of the payload within the file.
	 * @param string $data The payload bytes (the list type, then the child chunks).
	 * @param int $depth The nesting depth of this list.
	 * @param bool $bigEndian Whether the container's sizes are big-endian (`RIFX`).
	 */
	public function __construct(string $type, int $size, int $offset, string $data, int $depth = 0, bool $bigEndian = false)
	{
		$this->_listType = substr($data, 0, 4);
		$this->_depth = $depth;
		$this->_bigEndian = $bigEndian;
		parent::__construct($type, $size, $offset, $data);
	}

	/**
	 * Tells whether the children have been read out of the payload.  Until they are, the
	 * payload is held as it was read and {@see getData()} hands it back without composing
	 * anything; after, it is composed from them on every ask.
	 * @return bool Whether the children are materialized.
	 */
	public function getIsMaterialized(): bool
	{
		return $this->_children !== null;
	}

	/**
	 * Returns the four-character list type.
	 * @return string The list type (e.g. 'INFO').
	 */
	public function getListType(): string
	{
		return $this->_listType;
	}

	/**
	 * Sets the four-character list type, keeping the children.
	 * @param string $value The list type; padded or truncated to four characters.
	 */
	public function setListType(string $value): void
	{
		$this->getChunks();  // materialize before the payload is recomposed from the children
		$this->_listType = substr(str_pad($value, 4), 0, 4);
	}

	/**
	 * Indicates whether the child sizes are written big-endian, as an `RIFX` container's are.
	 * @return bool Whether the sizes are big-endian.
	 */
	public function getIsBigEndian(): bool
	{
		return $this->_bigEndian;
	}

	/**
	 * Sets whether the child sizes are written big-endian, in this list and in every list
	 * under it.  The payload was read in the order the list has, so the children are read
	 * out of it first; set for this list alone, the order it was then read in was not the
	 * one it was written in, and its chunks were lost.
	 * @param bool $value Whether the sizes are big-endian.
	 * @throws TIOException When a list holds more chunks than its ceiling allows.
	 * @throws TIOException When a list under this one cannot be read into chunks, before
	 *   anything is changed.
	 */
	public function setIsBigEndian(bool $value): void
	{
		foreach (static::findNested([$this]) as $list) {
			$list->_bigEndian = $value;
		}
	}

	/**
	 * Lists every list among chunks and under them, each read into its children, for a
	 * change of the byte order of them all.  A `LIST` chunk that is no list to read -- one
	 * left in its source by a lazy read, or lying deeper than {@see MaxDepth} -- holds sizes
	 * that cannot be turned round.
	 * @param array<int, TImageChunk> $chunks The chunks.
	 * @throws TIOException When a list holds more chunks than its ceiling allows.
	 * @throws TIOException When a list among them cannot be read into chunks.
	 * @return array<int, TRIFFList> The lists.
	 */
	public static function findNested(array $chunks): array
	{
		$lists = [];
		$pending = [$chunks];
		for ($next = 0; $next < count($pending); $next++) {
			foreach ($pending[$next] as $chunk) {
				if ($chunk instanceof self) {
					$lists[] = $chunk;
					$pending[] = $chunk->getChunks();
				} elseif ($chunk->getType() === TRIFFChunkType::RiffList && $chunk->getHeldSize() > 4) {
					throw new TIOException('riff_list_order_fixed');
				}
			}
		}
		return $lists;
	}

	/**
	 * Returns the nesting depth of this list, counted from the container's own chunks.
	 * @return int The nesting depth.
	 */
	public function getDepth(): int
	{
		return $this->_depth;
	}

	/**
	 * Copies the children with the list, where they have been read, so that a change to
	 * either leaves the other as it was.  The copy and the lists in it count their parts apart
	 * from the walk that found this one, going on from what it had counted
	 * ({@see joinPartCount()}).
	 */
	public function __clone()
	{
		parent::__clone();
		if ($this->_children !== null) {
			[$this->_children, $this->_unpadded, $this->_cutShort] = static::RiffClass::copyChunks($this->_children, $this->_unpadded, $this->_cutShort);
		}
		$count = null;
		$this->joinPartCount($count);
	}

	/**
	 * Joins this list to the walk that found it, so the chunks it holds count against the
	 * same {@see TImageFile::getMaxParts() part ceiling} as the container's own.  A list is
	 * walked only when it is first asked for its children, which is why the count is shared
	 * rather than passed: without it every list would start again from nothing, and a file of
	 * many lists would hold many times the ceiling.
	 * @param int $count The chunks counted so far, by reference.
	 * @param int $bytes The length of the data the walk covers, by reference: what a lazy
	 *   read holds, which grows as it reads.
	 * @param ?int $length The length of the source of a lazy read; null for a read of the whole.
	 */
	public function sharePartCount(int &$count, int &$bytes, ?int $length = null): void
	{
		$this->_partCount = &$count;
		$this->_partBytes = &$bytes;
		$this->_partLength = $length;
	}

	/**
	 * Has the list, and every list read out of it, count its parts with others: those of a
	 * copy of the container that holds them ({@see TRIFF::__clone()}).
	 * @param ?int &$count The chunks counted so far, or null for none.  It goes on from the
	 *   greatest count any of the lists had: one made by the caller has counted only its own.
	 */
	public function joinPartCount(?int &$count): void
	{
		$count = max((int) $count, $this->_partCount);
		$bytes = $this->_partBytes;
		$this->_partCount = &$count;
		$this->_partBytes = &$bytes;   // no longer that of the walk that found it
		foreach ($this->_children ?? [] as $child) {
			if ($child instanceof self) {
				$child->joinPartCount($count);
			}
		}
	}

	/**
	 * Returns the child chunks in order, walking the payload on the first call.
	 * @throws TIOException When the walk meets more chunks than its ceiling and length allow.
	 * @return array<int, TImageChunk> The child chunks.
	 */
	public function getChunks(): array
	{
		if ($this->_children === null) {
			$payload = parent::getData();
			$this->_listType = substr($payload, 0, 4);
			$this->_partBytes ??= strlen($payload);
			[$this->_children, $this->_remainder, $this->_cutShort] = static::RiffClass::parseChunks($payload, 4, strlen($payload), $this->getOffset(), $this->_depth + 1, $this->_bigEndian, [], $this->_partCount, $this->_partBytes, $this->_partLength, parent::getSize() <= strlen($payload));
			$this->_unpadded = static::RiffClass::findUnpadded($this->_children, $this->getOffset() + strlen($payload));
			// The children hold the bytes now, and the payload is recomposed from them.
			$pad = $this->getPad();
			parent::setData('');
			$this->setPad($pad);
		}
		return $this->_children;
	}

	/**
	 * Replaces the child chunks wholesale.
	 * @param array<int, TImageChunk> $value The child chunks in order.
	 * @throws TInvalidDataTypeException When a value of the list is not a chunk.
	 */
	public function setChunks(array $value): void
	{
		static::RiffClass::assertChunks($value);
		$this->getChunks();  // materialize, so the list type and remainder are known
		$this->_children = array_values($value);
	}

	/**
	 * Returns the bytes the list ends with that are no whole chunk: fewer than the eight a
	 * chunk opens with.  They are written back after the chunks.
	 * @return string The bytes; empty for a list that ends with its last chunk.
	 */
	public function getRemainder(): string
	{
		$this->getChunks();
		return $this->_remainder;
	}

	/**
	 * Sets the bytes written after the last chunk of the list.
	 * @param string $value The bytes.
	 */
	public function setRemainder(string $value): void
	{
		$this->getChunks();
		$this->_remainder = $value;
	}

	/**
	 * Returns the first child chunk of a given id.
	 * @param string $id The four-character chunk id.
	 * @return ?TImageChunk The chunk, or null when absent.
	 */
	public function getChunk(string $id): ?TImageChunk
	{
		foreach ($this->getChunks() as $chunk) {
			if ($chunk->getType() === $id) {
				return $chunk;
			}
		}
		return null;
	}

	/**
	 * Returns the first nested list of a given list type.
	 * @param string $listType The four-character list type (e.g. 'strl').
	 * @return ?TRIFFList The nested list, or null when absent.
	 */
	public function getList(string $listType): ?TRIFFList
	{
		foreach ($this->getChunks() as $chunk) {
			if ($chunk instanceof self && $chunk->getListType() === $listType) {
				return $chunk;
			}
		}
		return null;
	}

	/**
	 * Stores a child chunk: replaces the first child with the same id, or appends.
	 * @param TImageChunk $chunk The chunk.
	 */
	public function setChunk(TImageChunk $chunk): void
	{
		$children = $this->getChunks();
		foreach ($children as $i => $existing) {
			if ($existing->getType() === $chunk->getType()) {
				$children[$i] = $chunk;
				$this->_children = $children;
				return;
			}
		}
		$children[] = $chunk;
		$this->_children = $children;
	}

	/**
	 * Appends a child chunk, even when one of the same id is present.
	 * @param TImageChunk $chunk The chunk.
	 */
	public function addChunk(TImageChunk $chunk): void
	{
		$children = $this->getChunks();
		$children[] = $chunk;
		$this->_children = $children;
	}

	/**
	 * Removes every child chunk with an id.
	 * @param string $id The four-character chunk id.
	 * @return bool Whether a chunk was removed.
	 */
	public function removeChunk(string $id): bool
	{
		$children = $this->getChunks();
		$this->_children = array_values(array_filter($children, fn ($c) => $c->getType() !== $id));
		return count($this->_children) !== count($children);
	}

	/**
	 * Returns the payload: the stored bytes while the children are untouched, otherwise the
	 * list type, the recomposed children, and any trailing bytes the walker could not read
	 * as a whole chunk.
	 * @return string The payload.
	 */
	public function getData(): string
	{
		return $this->_children === null ? parent::getData() : implode('', $this->toParts());
	}

	/**
	 * Returns the payload as the pieces it is held in, for a writer that joins the whole
	 * file once: the stored bytes while the children are untouched, otherwise the list
	 * type, the header and the pieces of each child -- a list's own, gone into in the same
	 * way -- and any trailing bytes the walker could not read as a whole chunk.  Joined,
	 * they are {@see getData()}.
	 * @return array<int, string> The pieces, in order.
	 */
	public function toParts(): array
	{
		if ($this->_children === null) {
			return [parent::getData()];
		}
		$parts = [$this->_listType];
		[$stated, $pads] = $this->layChildren();
		foreach ($this->_children as $i => $chunk) {
			$parts[] = $chunk->getType() . TRIFF::packSize($stated[$i], $this->_bigEndian);
			foreach ($chunk instanceof self ? $chunk->toParts() : [$chunk->getData()] as $part) {
				$parts[] = $part;
			}
			// Padded to an even length, but for a child that was read with no byte after
			// it: a list that was only read is written as it was.
			$parts[] = $pads[$i];
		}
		$parts[] = $this->_remainder;
		return $parts;
	}

	/**
	 * Works out the size each child's header states and what pads each
	 * ({@see TRIFF::padsOf()}).  Each child is measured once, since a list measures
	 * its own: twice at each depth would be two to the power of it.
	 * @return array{0: array<int, int>, 1: array<int, string>, 2: array<int, int>} The sizes
	 *   stated, the byte that pads each or '', and the length each has, by the child's place.
	 */
	private function layChildren(): array
	{
		$children = $this->getChunks();
		$held = array_map(static fn (TImageChunk $chunk): int => $chunk->getHeldSize(), $children);
		$stated = array_map(fn (TImageChunk $chunk, int $length): int => static::RiffClass::statedLength($chunk, $length, $children, $this->_cutShort), $children, $held);
		return [$stated, static::RiffClass::padsOf($children, $held, $stated, $this->_unpadded, $this->_remainder, $this->_remainder !== '', $this->_bigEndian), $held];
	}

	/**
	 * Returns the length of the payload, measured and not composed: the stored bytes while
	 * the children are untouched, otherwise what {@see getData()} would join, worked out
	 * from the lengths of the children.
	 * @return int The length in bytes.
	 */
	public function getHeldSize(): int
	{
		if ($this->_children === null) {
			return parent::getHeldSize();
		}
		[, $pads, $held] = $this->layChildren();
		return strlen($this->_listType) + strlen($this->_remainder) + 8 * count($held) + array_sum($held) + strlen(implode('', $pads));
	}

	/**
	 * Returns the payload size, measuring the recomposed payload once the children are
	 * materialized so an edited list reports what it will write.
	 * @return int The payload size.
	 */
	public function getSize(): int
	{
		return $this->_children === null ? parent::getSize() : $this->getHeldSize();
	}

	/**
	 * Replaces the payload wholesale, dropping any materialized children so the new bytes
	 * are the list rather than a stale parse of the old ones.
	 * @param string $value The payload (the list type, then the child chunks).
	 */
	public function setData(string $value): void
	{
		$pad = strlen($value) === $this->getHeldSize() ? $this->getPad() : null;
		$this->_children = null;
		$this->_remainder = '';
		$this->_unpadded = null;
		$this->_cutShort = null;
		$this->_listType = substr($value, 0, 4);
		parent::setData($value);
		$this->setPad($pad);
	}
}
