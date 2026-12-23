<?php

/**
 * TTIFFIfd class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/pradosoft/prado
 * @license https://github.com/pradosoft/prado/blob/master/LICENSE
 */

namespace Prado\IO\Image\TIFF;

use Prado\Exceptions\TInvalidDataValueException;
use Prado\Exceptions\TIOException;
use Prado\TComponent;

/**
 * TTIFFIfd class.
 *
 * One image file directory: an ordered set of {@see TTIFFTag} fields keyed by tag id.
 * {@see getTag()}/{@see setTag()}/{@see removeTag()} manage the fields;
 * {@see getTagValue()} is the one-step convenient read.  {@see setTagValues()} builds
 * and stores a field from an id, type, and value set in one call.
 *
 * Fields are kept sorted by id, as the TIFF specification requires of a written IFD.
 * A directory states its tag ids and its count of fields in sixteen bits each, so a
 * field is refused an id past them, and a directory holding {@see MaxEntries} fields is
 * refused another: a setter refuses what the write would fail on, before anything
 * changes.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 */
class TTIFFIfd extends TComponent implements \IteratorAggregate, \Countable
{
	/**
	 * @var class-string<TTIFFTag> The class created for TIFF fields.
	 *   A subclass names its own here to have that created instead.
	 */
	public const TagClass = TTIFFTag::class;

	/** @var int The most fields a directory can hold: its count of them is two bytes. */
	public const MaxEntries = 0xFFFF;

	/** @var int The greatest tag id: an id is two bytes. */
	public const MaxTagId = 0xFFFF;

	/** @var array<int, TTIFFTag> The fields, keyed by tag id. */
	private array $_tags = [];

	/** @var bool Whether the fields are held in the order of their ids. */
	private bool $_sorted = true;

	/**
	 * @var null|array<int, \WeakReference>|\WeakReference The scanned document that counts what the fields
	 *   hold ({@see TTIFFDocument::holdValue()}), or null; or, where several do, each by object id.
	 *   Each is held weakly, as a field holds its documents ({@see TTIFFTag::getHolders()}).
	 */
	private null|\WeakReference|array $_holder = null;

	/** @var ?\Closure What puts back a part of a directory a change in progress has changed ({@see keep()}). */
	private static ?\Closure $_putBack = null;

	/**
	 * Makes a directory, which a change in progress does not keep: putting it back drops
	 * the directory ({@see TTIFFDocument::noteMade()}).
	 */
	public function __construct()
	{
		TTIFFDocument::noteMade($this);
		parent::__construct();
	}

	/**
	 * Makes the copy a directory of no document, as a copied field is
	 * ({@see TTIFFTag::__clone()}), and one a change in progress does not keep.  Its fields
	 * are copied with it; a directory one of them names is the same directory, which a
	 * copy of the document copies ({@see TTIFFDocument::__clone()}).
	 */
	public function __clone()
	{
		$this->_tags = array_map(static fn (TTIFFTag $tag): TTIFFTag => clone $tag, $this->_tags);
		parent::__clone();
		$this->_holder = null;
		TTIFFDocument::noteMade($this);
	}

	/**
	 * Returns the scanned documents that count what the fields hold: those the directory
	 * is in.
	 * @return TTIFFDocument[] The documents, none for a directory of none.
	 */
	public function getHolders(): array
	{
		$holders = [];
		foreach (is_array($this->_holder) ? $this->_holder : [$this->_holder] as $reference) {
			if (($holder = $reference?->get()) !== null) {
				$holders[] = $holder;
			}
		}
		return $holders;
	}

	/**
	 * Indicates whether a scanned document counts what the fields hold.
	 * @param TTIFFDocument $holder The document.
	 * @return bool Whether it does.
	 */
	public function isHeldBy(TTIFFDocument $holder): bool
	{
		return (is_array($this->_holder) ? $this->_holder[spl_object_id($holder)] ?? null : $this->_holder)?->get() === $holder;
	}

	/**
	 * Says whether a scanned document counts what the fields hold: a field given to the
	 * directory is counted by each that does, and one removed let go.  The document says
	 * so, having counted the fields ({@see TTIFFDocument::exchangeTag()}).
	 * @param TTIFFDocument $holder The document.
	 * @param bool $held Whether it does.
	 */
	public function setHeldBy(TTIFFDocument $holder, bool $held): void
	{
		if ($held === $this->isHeldBy($holder)) {
			return;
		}
		$this->keep('_holder');
		$holders = [];
		foreach ($this->getHolders() as $other) {
			$holders[spl_object_id($other)] = \WeakReference::create($other);   // and none that is gone
		}
		if ($held) {
			$holders[spl_object_id($holder)] = \WeakReference::create($holder);
		} else {
			unset($holders[spl_object_id($holder)]);
		}
		$this->_holder = match (count($holders)) {
			0 => null,
			1 => reset($holders),
			default => $holders,
		};
	}

	/**
	 * Returns a field by tag id.
	 * @param int $id The tag id.
	 * @return ?TTIFFTag The field, or null when absent.
	 */
	public function getTag(int $id): ?TTIFFTag
	{
		return $this->_tags[$id] ?? null;
	}

	/**
	 * Indicates whether a field is present.
	 * @param int $id The tag id.
	 * @return bool Whether the field exists.
	 */
	public function hasTag(int $id): bool
	{
		return isset($this->_tags[$id]);
	}

	/**
	 * Stores a field, replacing any field with the same id.
	 * @param TTIFFTag $tag The field.
	 * @throws TInvalidDataValueException When the field's id is not one a directory can
	 *   state: below zero or past {@see MaxTagId}.  Written, it was another field's.
	 * @throws TIOException When the field is new to a directory that already holds
	 *   {@see MaxEntries} fields: written with one more, its count was none and every
	 *   field was lost; or when the directory is a scanned document's, and the document
	 *   would hold more than may be read whole with what the field holds
	 *   ({@see TTIFFDocument::exchangeTag()}), before anything changes.
	 */
	public function setTag(TTIFFTag $tag): void
	{
		$id = $tag->getId();
		if ($id < 0 || $id > static::MaxTagId) {
			throw new TInvalidDataValueException('tiff_tag_id_invalid', $id);
		}
		if (!isset($this->_tags[$id]) && count($this->_tags) >= static::MaxEntries) {
			throw new TIOException('tiff_ifd_full', static::MaxEntries, $id);
		}
		// A field replacing one, or with an id above every other, leaves the order as it
		// is; anything else is put in order when the fields are next asked for.  Sorting
		// here instead sorts the whole directory once for every field it is given.
		// What the field holds is counted by a scanned document, and what it replaces let go.
		$old = $this->_tags[$id] ?? null;
		if ($old !== $tag) {
			$holders = $this->getHolders();
			foreach ($holders as $holder) {
				$holder->assertExchange($old, $tag);
			}
			foreach ($holders as $holder) {
				$holder->exchangeTag($old, $tag);
			}
		}
		$sorted = $this->_sorted && (isset($this->_tags[$id]) || $this->_tags === [] || $id > array_key_last($this->_tags));
		$this->keep($id);   // a field put back leaves the fields to be put in order
		$this->_sorted = $sorted;
		$this->_tags[$id] = $tag;
	}

	/**
	 * Keeps parts of the directory as they are, for a change in progress to put back
	 * ({@see TTIFFDocument::keepChanges()}): the field of an id, or none, and any other part
	 * the change sets, each as it was, once for a change ({@see TTIFFDocument::keepsPart()}),
	 * and not a copy of the directory.  A field put back leaves the fields to be put in
	 * order when they are next asked for.
	 * @param int|string ...$parts The ids of the fields, and the names of other parts.
	 */
	private function keep(int|string ...$parts): void
	{
		if (TTIFFDocument::getIsKeeping()) {
			self::$_putBack ??= static function (self $ifd, int|string $part, mixed $value): void {
				if (is_string($part)) {
					$ifd->$part = $value;
				} elseif ($value === null) {
					unset($ifd->_tags[$part]);
				} else {
					$ifd->_tags[$part] = $value;
					$ifd->_sorted = false;
				}
			};
			$holders = null;
			foreach ($parts as $part) {
				if (TTIFFDocument::keepsPart($this, $part)) {
					TTIFFDocument::keepChange(self::$_putBack, $this, $part, is_string($part) ? $this->$part : $this->_tags[$part] ?? null, $holders ??= $this->getHolders());
				}
			}
		}
	}

	/**
	 * Builds and stores a field from its parts.
	 * @param int $id The tag id.
	 * @param int $type The {@see TTIFFDataType}.
	 * @param array|string $values The value set.
	 * @throws TInvalidDataValueException When the id is not one a directory can state.
	 * @throws TIOException When the field is new to a directory that has no room
	 *   for another ({@see setTag()}).
	 * @return TTIFFTag The stored field.
	 */
	public function setTagValues(int $id, int $type, array|string $values): TTIFFTag
	{
		$tag = new (static::TagClass)($id, $type, $values);
		$this->setTag($tag);
		return $tag;
	}

	/**
	 * Removes a field.
	 * @param int $id The tag id.
	 * @return ?TTIFFTag The removed field, or null when absent.
	 */
	public function removeTag(int $id): ?TTIFFTag
	{
		$tag = $this->_tags[$id] ?? null;
		if ($tag !== null) {
			foreach ($this->getHolders() as $holder) {
				$holder->releaseTag($tag);
			}
			$this->keep($id);
			unset($this->_tags[$id]);
		}
		return $tag;
	}

	/**
	 * Returns a field's convenient value form ({@see TTIFFTag::getValue()}).
	 * @param int $id The tag id.
	 * @return mixed The value, or null when the field is absent.
	 */
	public function getTagValue(int $id): mixed
	{
		return isset($this->_tags[$id]) ? $this->_tags[$id]->getValue() : null;
	}

	/**
	 * Returns all fields keyed by tag id, sorted by id.
	 * @return array<int, TTIFFTag> The fields.
	 */
	public function getTags(): array
	{
		if (!$this->_sorted) {
			ksort($this->_tags);
			$this->_sorted = true;
		}
		return $this->_tags;
	}

	/**
	 * Returns the number of fields.
	 * @return int The field count.
	 */
	public function count(): int
	{
		return count($this->_tags);
	}

	/**
	 * Iterates the fields in tag-id order.
	 * @return \Iterator The field iterator.
	 */
	public function getIterator(): \Iterator
	{
		return new \ArrayIterator($this->getTags());
	}
}
