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
	 *   field was lost.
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
		$this->_sorted = $this->_sorted && (isset($this->_tags[$id]) || $this->_tags === [] || $id > array_key_last($this->_tags));
		$this->_tags[$id] = $tag;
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
		unset($this->_tags[$id]);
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
