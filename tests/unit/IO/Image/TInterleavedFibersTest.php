<?php

/**
 * TInterleavedFibersTest class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-image
 * @license https://github.com/belisoful/prado-image/blob/master/LICENSE
 */

use Prado\IO\Image\TAVI;
use Prado\IO\Image\TBMFF;
use Prado\IO\Image\TGIF;
use Prado\IO\Image\TImageFile;
use Prado\IO\Image\TJPEG;
use Prado\IO\Image\TJXL;
use Prado\IO\Image\Meta\TEXIF;
use Prado\IO\Image\Meta\TXMP;
use Prado\IO\Image\TPNG;
use Prado\IO\Image\TIFF\TTIFFDocument;
use Prado\IO\Image\TTIFF;
use Prado\IO\Image\TWebP;
use PHPUnit\Framework\TestCase;

/**
 * Several files gone through at once in one process, each in a fiber of its own that
 * another may run in the middle of: what one does is no part of what another does.
 */
class TInterleavedFibersTest extends TestCase
{
	protected function tearDown(): void
	{
		TImageFile::setContextResolver(null);
		TImageFile::setMemoryBudget(null);
	}

	/**
	 * A TIFF of two pages or more, each naming who made it, and with bytes after its image
	 * data, for which a scrub reads each strip as it comes to its page.
	 * @param string $who
	 * @param int $pages
	 */
	private function tiff(string $who, int $pages = 2): string
	{
		$page = fn (string $strip): array => [[256, 4, pack('V', 4)], [257, 4, pack('V', 1)], [258, 3, pack('v', 8)], [259, 3, pack('v', 1)], [262, 3, pack('v', 1)],
			[273, 4, ['@', $strip]], [277, 3, pack('v', 1)], [278, 4, pack('V', 1)], [279, 4, pack('V', strlen("abcdSECRET $who"))], [315, 2, "SECRET $who\0"]];
		$parts = [];
		for ($i = 0; $i < $pages; $i++) {
			$parts["P$i"] = ['ifd', $page("S$i"), $i + 1 < $pages ? 'P' . ($i + 1) : null];
			$parts["S$i"] = ['raw', "abcdSECRET $who"];
		}
		return ContainerFixtures::tiff($parts);
	}

	/** Runs each task in a fiber, a step of each in turn, and returns what each returned. */
	private function takingTurns(array $tasks): array
	{
		$fibers = array_map(fn (\Closure $task) => new \Fiber($task), $tasks);
		$steps = 0;
		do {
			$isRunning = false;
			foreach ($fibers as $fiber) {
				if (!$fiber->isTerminated()) {
					$fiber->isStarted() ? $fiber->resume() : $fiber->start();
					$isRunning = true;
					$steps++;
				}
			}
		} while ($isRunning);
		self::assertGreaterThan(2 * count($tasks), $steps, 'the tasks took turns');
		return array_map(fn (\Fiber $fiber) => $fiber->getReturn(), $fibers);
	}

	/** What a file is scrubbed to, opened from a source that lets others run at each read. */
	private function scrub(string $class, string $bytes): \Closure
	{
		return function () use ($class, $bytes): array {
			$file = $class::fromStreamLazy(new TestSuspendingStream($bytes));
			$removed = $file->clearPrivateData();
			$target = TestIOHelper::memoryResource();
			$file->streamTo($target);
			return [$removed, md5(TestIOHelper::contents($target)), str_contains(TestIOHelper::contents($target), 'SECRET')];
		};
	}

	public function testFilesScrubbedInTurnsAreScrubbedAsEachIsOnItsOwn()
	{
		$tasks = [];
		// As many pages that the scrub of the one ends in the middle of the scrub of the other.
		foreach (['one' => 12, 'another' => 13] as $who => $pages) {
			$xmp = TXMP::blank();
			$xmp->setProperty(TXMP::NS_DC, 'creator', ["SECRET $who"]);
			$exif = new TEXIF();
			$exif->setValueByName('Artist', "SECRET $who");
			$files = [[TTIFF::class, $this->tiff($who, $pages)]];
			foreach ([TAVI::class => 'avi', TBMFF::class => 'heif', TJXL::class => 'jxl'] as $class => $fixture) {
				$file = $class::fromString(ContainerFixtures::$fixture());
				$file->setXMP($xmp);
				$files[] = [$class, $file->toBinary()];
			}
			foreach ([TJPEG::class => 'imagejpeg', TPNG::class => 'imagepng', TWebP::class => 'imagewebp', TGIF::class => 'imagegif'] as $class => $function) {
				ob_start();
				$function(imagecreatetruecolor(8, 8));
				$file = $class::fromString((string) ob_get_clean());
				$class === TGIF::class ? $file->setXMP($xmp) : $file->setEXIF($exif);
				$files[] = [$class, $file->toBinary()];
			}
			foreach ($files as [$class, $bytes]) {
				$tasks["$class of $who"] = $this->scrub($class, $bytes);
			}
		}
		$alone = array_map(fn (\Closure $task) => $task(), $tasks);
		self::assertSame([], array_filter($alone, fn (array $result) => $result[0] === 0 || $result[2]), 'each scrub removes the name');
		self::assertSame($alone, $this->takingTurns($tasks));
	}

	public function testAChangeThatIsRefusedUndoesNothingOfAnotherFibers()
	{
		// One change is in progress, and waits; a file is scrubbed whole meanwhile; then the
		// first is refused.  Held in one log for the process, the scrub was put back with it:
		// it had reported the names removed, and they were in the file again.
		$other = TTIFF::fromString($this->tiff('other'));
		$own = TTIFF::fromString($this->tiff('own'));
		$refused = new \Fiber(function () use ($own): string {
			try {
				TTIFFDocument::keepChanges(function () use ($own): void {
					$own->getEXIF()->getIfd0()->removeTag(315);
					\Fiber::suspend();
					throw new \RuntimeException('refused');
				});
			} catch (\RuntimeException $e) {
				return $e->getMessage();
			}
			return '';
		});
		$refused->start();
		$isKeeping = TTIFFDocument::getIsKeeping();
		$removed = $other->clearPrivateData();   // two names, and what follows the image data
		$refused->resume();
		self::assertSame([false, 3, false, 'refused', true, false], [
			$isKeeping, $removed, str_contains($other->toBinary(), 'SECRET'),
			$refused->getReturn(), str_contains($own->toBinary(), 'SECRET own'), TTIFFDocument::getIsKeeping(),
		]);
	}

	public function testAChangeLeftUnfinishedLeavesNoneInProgress()
	{
		$fiber = new \Fiber(fn () => TTIFFDocument::keepChanges(fn () => \Fiber::suspend()));
		$fiber->start();
		$logs = new \ReflectionProperty(TTIFFDocument::class, '_logs');
		self::assertCount(1, $logs->getValue());
		unset($fiber);
		gc_collect_cycles();
		self::assertNull($logs->getValue());
	}

	public function testAHostSaysWhoseWorkIsInProgress()
	{
		// Coroutines that are no fibers of PHP's are told apart by what the host answers.
		$first = new \stdClass();
		$second = new \stdClass();
		$current = $first;
		TImageFile::setContextResolver(function () use (&$current): ?object {
			return $current;
		});
		self::assertSame($first, TImageFile::getContext());
		$file = TTIFF::fromString($this->tiff('other'));
		try {
			TTIFFDocument::keepChanges(function () use (&$current, $first, $second, $file): void {
				$current = $second;
				$file->clearPrivateData();
				$current = $first;
				throw new \RuntimeException('refused');
			});
		} catch (\RuntimeException $e) {
		}
		$current = null;
		$none = TImageFile::getContext();
		TImageFile::setContextResolver(null);
		self::assertSame([false, true], [str_contains($file->toBinary(), 'SECRET'), $none === TImageFile::getContext()]);
	}

	public function testAFileBeingGoneThroughTakesNoRoomFromAnotherFibers()
	{
		// A preview is made again where there is room beside the files of its own scrub.
		TImageFile::setMemoryBudget(2000000);
		$pass = new \ReflectionMethod(TImageFile::class, 'holdInPass');
		$large = TJXL::fromString(ContainerFixtures::jxl(ContainerFixtures::box('free', str_repeat("\0", 400000))));
		$ask = fn (): bool => TImageFile::allowsPreviewCut(250000);
		$beside = null;
		$fiber = new \Fiber(function () use ($pass, $large, $ask, &$beside): void {
			$pass->invoke($large, function () use ($ask, &$beside): void {
				$beside = $ask();
				\Fiber::suspend();
			});
		});
		$fiber->start();
		$meanwhile = $ask();
		$fiber->resume();
		self::assertSame([false, true, true], [$beside, $meanwhile, $ask()]);
	}
}
