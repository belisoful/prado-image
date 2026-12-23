<?php

use Prado\IO\Image\PNG\TPNGPaletteScan;

/**
 * The search of a palette picture for the colors no pixel is drawn in: every bit depth,
 * filter and interlacing against the indexes the picture was made of.
 */
class TPNGPaletteScanTest extends PHPUnit\Framework\TestCase
{
	/**
	 * Writes the rows of a picture, or of a pass of one, as filtered image data.
	 * @param array<int, int[]> $rows The indexes, by row.
	 * @param int $depth The bit depth.
	 * @param \Closure $filter Which filter a row is written through, by its place.
	 * @param int $spare The bits written past the last pixel of a row.
	 */
	private static function filtered(array $rows, int $depth, \Closure $filter, int $spare = 0): string
	{
		$out = '';
		$prior = [];
		foreach ($rows as $y => $row) {
			$bits = implode('', array_map(static fn (int $index): string => str_pad(decbin($index), $depth, '0', STR_PAD_LEFT), $row));
			$bits .= str_repeat((string) $spare, (8 - strlen($bits) % 8) % 8);
			$bytes = array_map(bindec(...), str_split($bits, 8));
			$type = $filter($y);
			$out .= chr($type);
			foreach ($bytes as $i => $byte) {
				[$left, $above, $corner] = [$bytes[$i - 1] ?? 0, $prior[$i] ?? 0, $i > 0 ? $prior[$i - 1] ?? 0 : 0];
				$near = [abs($above - $corner), abs($left - $corner), abs($left + $above - 2 * $corner)];
				$out .= chr($byte - [0, $left, $above, intdiv($left + $above, 2), [$left, $above, $corner][array_search(min($near), $near, true)]][$type] & 0xFF);
			}
			$prior = $bytes;
		}
		return $out;
	}

	/**
	 * Scans data and answers what it finds.
	 * @param array<int, array{0: int, 1: int, 2: string}> $pictures Each width, height and data.
	 * @param int $piece How many bytes of the data are given at a time.
	 * @param int $depth The bit depth.
	 * @param bool $interlaced Whether the pictures are interlaced.
	 * @param int[] $wanted The entries looked for.
	 * @param int $work The work the scan may do.
	 * @param int $row The longest row it may hold.
	 * @param int $piece
	 * @param int $depth
	 * @param bool $interlaced
	 * @param array $wanted
	 * @param int $work
	 * @param int $row
	 * @return array{0: int[], 1: ?string} The entries not met, and why they are not known to be unused.
	 */
	private static function scan(array $pictures, int $piece, int $depth, bool $interlaced, array $wanted, int $work = PHP_INT_MAX, int $row = 1024): array
	{
		$scan = new TPNGPaletteScan($depth, $interlaced, array_fill_keys($wanted, true), $work, $row);
		foreach ($pictures as [$width, $height, $data]) {
			$scan->begin($width, $height);
			foreach ($data === '' ? [] : str_split($data, $piece) as $bytes) {
				$scan->add($bytes);
			}
			$scan->end();
		}
		return [$scan->getUnseen(), $scan->getReason()];
	}

	public function testTheIndexesOfEveryDepthFilterAndInterlacingAreFound()
	{
		mt_srand(20261222);
		$wrong = [];
		foreach (TPNGPaletteScan::Depths as $depth) {
			foreach ([false, true] as $interlaced) {
				foreach ([[1, 1], [3, 2], [9, 5], [13, 11]] as [$width, $height]) {
					// Of 60 entries at most, so that some are not used at every depth but one bit.
					$most = min(60, 1 << $depth);
					$picture = [];
					for ($y = 0; $y < $height; $y++) {
						for ($x = 0; $x < $width; $x++) {
							$picture[$y][$x] = mt_rand(0, 3) === 0 ? mt_rand(0, $most - 1) : ($picture[$y][$x - 1] ?? 0);
						}
					}
					$data = '';
					foreach ($interlaced ? TPNGPaletteScan::Passes : [[0, 0, 1, 1]] as [$left, $top, $across, $down]) {
						$pass = [];
						for ($y = $top; $y < $height; $y += $down) {
							for ($x = $left; $x < $width; $x += $across) {
								$pass[$y][] = $picture[$y][$x];
							}
						}
						// The bits past a row's end are ones, which would be the last index.
						$data .= self::filtered(array_values($pass), $depth, static fn (int $row): int => mt_rand(0, 4), 1);
					}
					$expected = array_values(array_diff(range(0, $most - 1), array_unique(array_merge(...$picture))));
					if (self::scan([[$width, $height, $data . 'more']], mt_rand(1, 9), $depth, $interlaced, range(0, $most - 1)) !== [$expected, null]) {
						$wrong[] = [$depth, $interlaced, $width, $height];
					}
				}
			}
		}
		self::assertSame([], $wrong);
	}

	public function testARowLikeTheOneAboveAndTheFirstOfAPictureNeedNoWorkingOut()
	{
		// Through filter 2 a row of zeros is the row above, and the first row is as it is.
		$rows = [[1, 2, 1], [1, 2, 1], [1, 2, 3]];
		$data = self::filtered($rows, 8, static fn (int $row): int => 2);
		self::assertSame("\2\0\0\0", substr($data, 4, 4));
		$work = 3 * TPNGPaletteScan::RowWork + 3;   // the last row's three bytes
		self::assertSame([[0, 4], null], self::scan([[3, 3, $data]], 5, 8, false, range(0, 4), $work));
		self::assertStringContainsString('setMaxPaletteWork()', (string) self::scan([[3, 3, $data]], 5, 8, false, range(0, 4), $work - 1)[1]);

		// The first row of the next picture has none above it.
		self::assertSame([[0, 3, 4], null], self::scan([[3, 1, "\0\1\2\1"], [3, 1, "\2\1\1\1"]], 5, 8, false, range(0, 4)));
	}

	public function testAnAnswerIsGivenOnlyForWhatWasLookedThrough()
	{
		$data = "\0\1\2\0\2\1";
		self::assertSame([[0], null], self::scan([[2, 2, $data]], 1, 8, false, [0, 1, 2]));
		$reasons = [
			'the image data ends before the last row of a picture' => [[2, 3, $data]],
			'a row is written through a filter the format does not define' => [[2, 2, "\0\1\2\5\1\1"]],
			'a picture states no pixels' => [[2, 0, $data]],
			'a row is longer than the 1024 bytes that may be held' => [[1025, 1, $data]],
		];
		$seen = [];
		foreach ($reasons as $reason => $pictures) {
			$seen[$reason] = self::scan($pictures, 100, 8, false, [0, 1, 2])[1];
			// Said once, it stays said, whatever the next picture is.
			self::assertSame($seen[$reason], self::scan([...$pictures, [2, 2, $data]], 100, 8, false, [0, 1, 2])[1]);
		}
		self::assertSame(array_combine(array_keys($reasons), array_keys($reasons)), $seen);
		self::assertSame('the picture states a bit depth no palette index has', self::scan([[2, 2, $data]], 9, 16, false, [0])[1]);
		self::assertSame('the image data ends before the last row of a picture', self::scan([[2, 2, '']], 9, 8, false, [0])[1]);

		// Once each entry looked for has been met there is no more to look at, and what the
		// data goes on to is of no account.
		self::assertSame([[], null], self::scan([[2, 2, "\0\1\2\7"], [0, 0, '']], 100, 8, false, [1, 2]));
		$scan = new TPNGPaletteScan(8, false, [1 => true], 1000, 1024);
		$scan->begin(1, 4);
		self::assertFalse($scan->getIsDone());
		$scan->add("\0\1\0");
		self::assertTrue($scan->getIsDone());
		$scan->end();
		self::assertNull($scan->getReason());
	}
}
