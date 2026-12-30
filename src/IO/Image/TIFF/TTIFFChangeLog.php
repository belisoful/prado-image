<?php

/**
 * TTIFFChangeLog class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-image
 * @license https://github.com/belisoful/prado-image/blob/master/LICENSE
 */

namespace Prado\IO\Image\TIFF;

/**
 * TTIFFChangeLog class.
 *
 * What the changes in progress in one fiber keep, to put back what they changed where one
 * is refused ({@see TTIFFDocument::keepChanges()}).  {@see TTIFFDocument} makes one as an
 * outermost change begins, lets it go as that change ends, and is the only one to use it.
 * Each fiber has its own ({@see \Prado\IO\Image\TImageFile::getContext()}): held once for
 * the process, a change refused in one fiber put back a scrub another had finished
 * meanwhile, and the names that scrub had reported removed were in its file again.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 */
class TTIFFChangeLog
{
	/**
	 * @var list<mixed> What puts back what the changes have changed, four entries a
	 *   record: what puts it back, the object, the part of it, and what that part was
	 *   ({@see TTIFFDocument::keepChange()}).
	 */
	public array $records = [];

	/**
	 * @var array<int|string, int|true> The objects the innermost change has kept whole, by
	 *   object id, each with where its record lies among the records
	 *   ({@see TTIFFDocument::keeps()}), and the parts of directories it has kept, by object
	 *   id and part ({@see TTIFFDocument::keepsPart()}).
	 */
	public array $kept = [];

	/** @var int The number of the innermost change ({@see TTIFFDocument::getChange()}). */
	public int $change = 0;

	/** @var int The number of the outermost change ({@see TTIFFDocument::getFirstChange()}). */
	public int $first = 0;

	/**
	 * @var array<int, int> The documents, blocks and directories made while a change was
	 *   in progress, by object id, each with the number of the change that made it
	 *   ({@see TTIFFDocument::noteMade()}): that change does not keep them, and a change
	 *   inside it does.
	 */
	public array $made = [];

	/**
	 * @var array<int, array{0: TTIFFDocument, 1: int}> The documents that count what the
	 *   changes keep, by object id, each with the bytes of the values it counts; the
	 *   records it counts as parts.
	 */
	public array $keepers = [];
}
