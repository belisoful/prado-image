<?php

/**
 * TPNGPaletteScan class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/pradosoft/prado
 * @license https://github.com/pradosoft/prado/blob/master/LICENSE
 */

namespace Prado\IO\Image\PNG;

use Prado\TComponent;

/**
 * TPNGPaletteScan class.
 *
 * Goes through the pixels of a palette PNG, a piece of its inflated image data at a time,
 * to find which entries of the palette none of them is drawn in.  Nothing is decoded to an
 * image: two rows are held, the one in hand and the one before it, which a filtered row is
 * worked out from.
 *
 * It looks only for the entries it is asked about, and is done once a pixel of each has
 * been met.  What it does is counted as work: a row costs {@see RowWork} and its length,
 * or a sixteenth of that where its bytes are the indexes themselves and need no working
 * out.  Where the work runs out, or the data is not the rows its picture has, no answer is
 * given and {@see getReason()} says why.
 *
 * ```php
 * $scan = new TPNGPaletteScan(8, false, [3 => true, 4 => true], 1 << 24, 1 << 20);
 * $scan->begin($width, $height);
 * $scan->add($inflated);      // as often as there is more
 * $scan->end();
 * $unused = $scan->getReason() === null ? $scan->getUnseen() : null;
 * ```
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @see https://www.w3.org/TR/png-3/#9Filters
 */
class TPNGPaletteScan extends TComponent
{
	/** @var int The work a row costs beside its length: finding which indexes its bytes are. */
	public const RowWork = 16;

	/** @var int[] The bit depths a palette index may have. */
	public const Depths = [1, 2, 4, 8];

	/**
	 * @var array<int, array{0: int, 1: int, 2: int, 3: int}> The passes of an interlaced
	 *   picture: the column and the row each begins at, and the steps between its columns
	 *   and between its rows.
	 */
	public const Passes = [[0, 0, 8, 8], [4, 0, 8, 8], [0, 4, 4, 8], [2, 0, 4, 4], [0, 2, 2, 4], [1, 0, 2, 2], [0, 1, 1, 2]];

	/** @var int The bits of an index. */
	private int $_depth;

	/** @var bool Whether the pictures are interlaced. */
	private bool $_interlaced;

	/** @var array<int, true> The entries no pixel has been met of, by index. */
	private array $_unseen;

	/** @var int The work left. */
	private int $_work;

	/** @var int The longest row that is held. */
	private int $_maxRow;

	/** @var ?string Why there is no answer, or null while there may be one. */
	private ?string $_reason = null;

	/** @var array<int, array{0: int, 1: int}> The passes of the picture in hand that are still to come: the pixels of a row and the rows. */
	private array $_passes = [];

	/** @var int The pixels in a row of the pass in hand. */
	private int $_width = 0;

	/** @var int The rows of the pass in hand still to come. */
	private int $_rows = 0;

	/** @var int The bytes in a row of the pass in hand. */
	private int $_length = 0;

	/** @var string The row before the one to come, worked out. */
	private string $_prior = '';

	/** @var string What has been given and is not a whole row yet. */
	private string $_buffer = '';

	/** @var array<int, bool> The bytes whose indexes have been looked at, by value. */
	private array $_met = [];

	/**
	 * Makes a scan.
	 * @param int $depth The bit depth of the picture.
	 * @param bool $interlaced Whether it is interlaced.
	 * @param array<int, true> $wanted The entries of the palette to look for, by index.
	 * @param int $work The work it may do.
	 * @param int $maxRow The longest row, in bytes, that may be held.
	 */
	public function __construct(int $depth, bool $interlaced, array $wanted, int $work, int $maxRow)
	{
		$this->_depth = $depth;
		$this->_interlaced = $interlaced;
		$this->_unseen = $wanted;
		$this->_work = $work;
		$this->_maxRow = $maxRow;
		if (!in_array($depth, self::Depths, true)) {
			$this->_reason = 'the picture states a bit depth no palette index has';
		}
		parent::__construct();
	}

	/**
	 * Begins a picture: the default image, or a frame of an animation.
	 * @param int $width The pixels across.
	 * @param int $height The pixels down.
	 */
	public function begin(int $width, int $height): void
	{
		$this->_buffer = '';
		$this->_rows = 0;
		$this->_passes = [];
		if ($this->getIsDone()) {
			return;
		}
		if ($width < 1 || $height < 1) {
			$this->_reason = 'a picture states no pixels';
			return;
		}
		foreach ($this->_interlaced ? self::Passes : [[0, 0, 1, 1]] as [$x, $y, $across, $down]) {
			if ($width > $x && $height > $y) {
				$this->_passes[] = [intdiv($width - $x - 1, $across) + 1, intdiv($height - $y - 1, $down) + 1];
			}
		}
		$this->beginPass();
	}

	/**
	 * Goes on to the next pass of the picture, where one is left.  The first row of a pass
	 * has none before it.
	 */
	private function beginPass(): void
	{
		if ($this->_passes === []) {
			return;
		}
		[$this->_width, $this->_rows] = array_shift($this->_passes);
		$this->_length = ($this->_width * $this->_depth + 7) >> 3;
		$this->_prior = '';
		if ($this->_length > $this->_maxRow) {
			$this->_reason ??= sprintf('a row is longer than the %d bytes that may be held', $this->_maxRow);
		}
	}

	/**
	 * Tells whether there is no more to find: every entry looked for has been met, or
	 * there will be no answer.
	 * @return bool Whether what follows need not be given.
	 */
	public function getIsDone(): bool
	{
		return $this->_unseen === [] || $this->_reason !== null;
	}

	/**
	 * Returns the entries looked for that no pixel met so far is drawn in.
	 * @return array<int, int> The indexes, in the order they were asked for.
	 */
	public function getUnseen(): array
	{
		return array_keys($this->_unseen);
	}

	/**
	 * Returns why what was not met is not known to be unused.
	 * @return ?string The reason, or null where every pixel given was looked at.
	 */
	public function getReason(): ?string
	{
		return $this->_reason;
	}

	/**
	 * Goes through a piece of the inflated image data of the picture in hand.  What follows
	 * its last row is passed over.
	 * @param string $bytes The bytes.
	 */
	public function add(string $bytes): void
	{
		if ($this->_rows === 0 || $this->getIsDone()) {
			return;
		}
		$this->_buffer .= $bytes;
		$at = 0;
		$held = strlen($this->_buffer);
		while ($this->_rows > 0 && $held - $at > $this->_length) {
			$this->readRow(ord($this->_buffer[$at]), substr($this->_buffer, $at + 1, $this->_length));
			if ($this->getIsDone()) {
				$this->_buffer = '';
				return;
			}
			$at += $this->_length + 1;
			if (--$this->_rows === 0) {
				$this->beginPass();
			}
		}
		$this->_buffer = substr($this->_buffer, $at);
	}

	/**
	 * Ends the picture in hand.  One whose data did not hold all of its rows is drawn
	 * otherwise by each decoder, and gives no answer.
	 */
	public function end(): void
	{
		if ($this->_rows > 0 && !$this->getIsDone()) {
			$this->_reason = 'the image data ends before the last row of a picture';
		}
		$this->_rows = 0;
		$this->_buffer = '';
	}

	/**
	 * Works out a row from the filter it was written through and looks at the indexes in it.
	 * @param int $filter The filter type.
	 * @param string $row The filtered bytes.
	 */
	private function readRow(int $filter, string $row): void
	{
		if ($filter > 4) {
			$this->_reason = 'a row is written through a filter the format does not define';
			return;
		}
		$length = $this->_length;
		// The row above the first is of zeros, and a row of no differences from the one above
		// is that one: neither needs working out, nor the second looking at.
		$first = $this->_prior === '';
		$same = $filter === 2 && !$first && strspn($row, "\0") === $length;
		$plain = $filter === 0 || $same || ($filter === 2 && $first);
		$this->_work -= self::RowWork + ($plain ? $length >> 4 : $length);
		if ($this->_work < 0) {
			$this->_reason = 'the picture is more than is looked through in one file, which setMaxPaletteWork() raises';
			return;
		}
		if ($same) {
			return;
		}
		if (!$plain) {
			$row = self::unfilter($filter, $row, $first ? str_repeat("\0", $length) : $this->_prior);
		}
		$this->_prior = $row;
		// The bits past the last pixel of a row are no pixel's.
		$spare = $length * 8 - $this->_width * $this->_depth;
		if ($spare > 0) {
			$this->look(ord($row[$length - 1]), $spare);
			$row = substr($row, 0, -1);
		}
		foreach (count_chars($row, 1) as $byte => $count) {
			if (!isset($this->_met[$byte])) {
				$this->_met[$byte] = true;
				$this->look($byte, 0);
			}
		}
	}

	/**
	 * Notes the indexes a byte holds as met.
	 * @param int $byte The byte.
	 * @param int $spare How many of its low bits are no pixel's.
	 */
	private function look(int $byte, int $spare): void
	{
		$mask = (1 << $this->_depth) - 1;
		for ($shift = 8 - $this->_depth; $shift >= $spare; $shift -= $this->_depth) {
			unset($this->_unseen[($byte >> $shift) & $mask]);
		}
	}

	/**
	 * Undoes the filter of a row.  A pixel of a palette picture is a byte or less, so the
	 * byte to the left is the one before.
	 * @param int $filter The filter: 1 the left byte, 2 the byte above, 3 their average, 4
	 *   the one of the left, the above and the upper left that is nearest to their sum.
	 * @param string $row The filtered bytes.
	 * @param string $prior The row above, worked out.
	 * @return string The row.
	 */
	private static function unfilter(int $filter, string $row, string $prior): string
	{
		$left = 0;
		$corner = 0;
		for ($i = 0, $length = strlen($row); $i < $length; $i++) {
			$above = ord($prior[$i]);
			if ($filter === 1) {
				$from = $left;
			} elseif ($filter === 2) {
				$from = $above;
			} elseif ($filter === 3) {
				$from = ($left + $above) >> 1;
			} else {
				$a = abs($above - $corner);           // how far the left is from the sum less the corner
				$b = abs($left - $corner);            // and the above
				$c = abs($left + $above - 2 * $corner);   // and the corner
				$from = $a <= $b && $a <= $c ? $left : ($b <= $c ? $above : $corner);
				$corner = $above;
			}
			$left = (ord($row[$i]) + $from) & 0xFF;
			$row[$i] = chr($left);
		}
		return $row;
	}
}
