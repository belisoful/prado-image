<?php

use Prado\Exceptions\TInvalidDataValueException;
use Prado\Exceptions\TIOException;
use Prado\IO\Image\BMFF\TBMFFBox;
use Prado\IO\Image\TAVI;
use Prado\IO\Image\TBMFF;
use Prado\IO\Image\TGIF;
use Prado\IO\Image\TImageFile;
use Prado\IO\Image\TImageGraphics;
use Prado\IO\Image\TJPEG;
use Prado\IO\Image\Meta\TEXIF;
use Prado\IO\Image\Meta\TEXIFAudio;
use Prado\IO\Image\TJXL;
use Prado\IO\Image\TPNG;
use Prado\IO\Image\TRIFF;
use Prado\IO\Image\TRIFFChunkType;
use Prado\IO\Image\TRIFFList;
use Prado\IO\Image\TIFF\TTIFFDocument;
use Prado\IO\Image\TTIFF;
use Prado\IO\Image\TWebP;
use Prado\IO\Stream\TLimitStream;
use Prado\IO\TStream;

/**
 * Every parser makes one record of each part it meets — a segment, a chunk, a box, a block —
 * and a record costs a few hundred bytes however small the part is on disk.  The part
 * ceiling is what stops a file of nothing but empty parts from costing many times its size:
 * each container is given such a file here, eagerly and through its lazy reader, and must
 * refuse it with an exception a caller can catch rather than exhaust the memory limit.
 */
class TPartCeilingTest extends PHPUnit\Framework\TestCase
{
	/** @var string The memory limit the suite runs under, which the tests here move. */
	private string $_memoryLimit;

	protected function setUp(): void
	{
		// The ceilings follow the memory limit, so each test starts from none: the fixed
		// defaults, whatever limit the suite itself was started with.
		$this->_memoryLimit = (string) ini_set('memory_limit', '-1');
	}

	protected function tearDown(): void
	{
		TImageFile::setMemoryBudget(null);
		TImageFile::setMaxParts(null);
		TImageFile::setMaxFileSize(null);
		TPNG::setMaxInflatedSize(null);
		TImageGraphics::setMaxPixels(null);
		ini_set('memory_limit', $this->_memoryLimit);
		array_map('unlink', $this->_tempFiles);
		$this->_tempFiles = [];
	}

	public function testAMemoryBudgetSetsTheThreeCeilings()
	{
		// 128 MiB is the budget the parts and inflation defaults were sized for.
		TImageFile::setMemoryBudget(128 * 1024 * 1024);
		self::assertSame(128 * 1024 * 1024, TImageFile::getMemoryBudget());
		self::assertSame(TImageFile::DefaultMaxParts, TImageFile::getMaxParts());
		self::assertSame(TPNG::MaxInflatedSize, TPNG::getMaxInflatedSize());
		self::assertSame(8 * 1024 * 1024, TImageGraphics::getMaxPixels());

		TImageFile::setMemoryBudget(32 * 1024 * 1024);
		self::assertSame(16384, TImageFile::getMaxParts());
		self::assertSame(4 * 1024 * 1024, TPNG::getMaxInflatedSize());
		self::assertSame(2 * 1024 * 1024, TImageGraphics::getMaxPixels());

		// Each ceiling's own setter moves it alone, and set back it is the budget's.
		TImageFile::setMaxParts(10);
		TPNG::setMaxInflatedSize(20);
		TImageGraphics::setMaxPixels(30);
		self::assertSame(10, TImageFile::getMaxParts());
		self::assertSame(20, TPNG::getMaxInflatedSize());
		self::assertSame(30, TImageGraphics::getMaxPixels());
		TImageFile::setMaxParts(null);
		self::assertSame(16384, TImageFile::getMaxParts());
		self::assertSame(20, TPNG::getMaxInflatedSize());

		// A ceiling set on its own outlasts a new budget, which moves only the others...
		TImageFile::setMemoryBudget(64 * 1024 * 1024);
		self::assertSame(32768, TImageFile::getMaxParts());
		self::assertSame(20, TPNG::getMaxInflatedSize());
		self::assertSame(30, TImageGraphics::getMaxPixels());

		// ...until its own setter hands it back.
		TPNG::setMaxInflatedSize(null);
		TImageGraphics::setMaxPixels(null);
		self::assertSame(8 * 1024 * 1024, TPNG::getMaxInflatedSize());
		self::assertSame(4 * 1024 * 1024, TImageGraphics::getMaxPixels());

		// With no budget and no memory limit, the fixed defaults -- and still a ceiling's own
		// value where it has one.
		TImageFile::setMaxParts(10);
		TImageFile::setMemoryBudget(null);
		self::assertSame(10, TImageFile::getMaxParts());
		TImageFile::setMaxParts(null);
		self::assertNull(TImageFile::getMemoryBudget());
		self::assertNull(TImageFile::getBudgetCeiling(TImageFile::BudgetBytesPerPart));
		self::assertSame(TImageFile::DefaultMaxParts, TImageFile::getMaxParts());
		self::assertSame(TPNG::MaxInflatedSize, TPNG::getMaxInflatedSize());
		self::assertSame(TImageGraphics::DefaultMaxPixels, TImageGraphics::getMaxPixels());
	}

	public function testTheBudgetIsHalfTheMemoryLimitUntilOneIsSet()
	{
		$gib = 1 << 30;
		self::assertSame(0.5, TImageFile::DefaultBudgetShare);
		// Half of what the limit leaves after the room PHP and the library's own classes
		// stand in, which no ratio has a term for: the limits set here are that much over
		// a round number.
		self::assertSame(8 << 20, TImageFile::BudgetReserve);

		ini_set('memory_limit', '16392M');
		self::assertSame(8 * $gib, TImageFile::getMemoryBudget());
		self::assertSame(intdiv(8 * $gib, TImageFile::BudgetBytesPerPart), TImageFile::getMaxParts());
		self::assertSame($gib, TPNG::getMaxInflatedSize());
		self::assertSame(intdiv($gib, 2), TImageGraphics::getMaxPixels());

		// The limit is read each time, in whichever way PHP was given it.
		ini_set('memory_limit', '32776m');
		self::assertSame(16 * $gib, TImageFile::getMemoryBudget());
		ini_set('memory_limit', (string) (64 * $gib + TImageFile::BudgetReserve));
		self::assertSame(32 * $gib, TImageFile::getMemoryBudget());
		self::assertSame(32 * $gib, TImageFile::getMemoryBudget(), 'and parsed once for each value it takes');

		// A budget that was set does not follow the limit, and unset it does again.
		TImageFile::setMemoryBudget($gib);
		self::assertSame($gib, TImageFile::getMemoryBudget());
		TImageFile::setMemoryBudget(null);
		self::assertSame(32 * $gib, TImageFile::getMemoryBudget());

		// No limit is no budget: nothing to take half of.
		ini_set('memory_limit', '-1');
		self::assertNull(TImageFile::getMemoryBudget());
		self::assertSame(TImageFile::DefaultMaxParts, TImageFile::getMaxParts());
	}

	public function testTheMemoryLimitIsReadAsPhpReadsIt()
	{
		$gib = 1 << 30;
		// Every one of these is 16,392 MiB to PHP, the last three with a warning as it is
		// set.  Read by a pattern of the library's own, each but the first was no limit:
		// no file ceiling at all, in a process that had a limit to run out of.
		foreach (['16392M', '+16392M', '0x400800000', '0b10000000000100000000000000000000000', '040010M', '16392.5M', ' 16392M'] as $text) {
			@ini_set('memory_limit', $text);
			self::assertSame($text, ini_get('memory_limit'));
			self::assertSame(8 * $gib, TImageFile::getMemoryBudget(), "'$text'");
			self::assertSame(2 * $gib, TImageFile::getMaxFileSize(), "'$text'");
		}
		// A leading zero is octal to PHP, and so here: 0100000M is 32,768 MiB.
		ini_set('memory_limit', '0100000M');
		self::assertSame(16 * $gib - TImageFile::BudgetReserve / 2, TImageFile::getMemoryBudget());

		// No limit is spelled one way.
		ini_set('memory_limit', '-1');
		self::assertNull(TImageFile::getMemoryBudget());
		self::assertNull(TImageFile::getMaxFileSize());
	}

	public function testABudgetMayBeASizeOrAShareOfTheMemoryLimit()
	{
		$sizes = [
			'1024' => 1024,
			'512K' => 512 << 10,
			'256M' => 256 << 20,
			'1G' => 1 << 30,
			'2g' => 2 << 30,
			' 64 M ' => 64 << 20,
			'0' => 0,
			'99999999999999999999G' => intdiv(PHP_INT_MAX, 1 << 30) << 30,
		];
		foreach ($sizes as $text => $bytes) {
			TImageFile::setMemoryBudget((string) $text);
			self::assertSame($bytes, TImageFile::getMemoryBudget(), "'$text'");
		}
		self::assertSame(intdiv(256 << 20, TImageFile::BudgetBytesPerPart), (function () {
			TImageFile::setMemoryBudget('256M');
			return TImageFile::getMaxParts();
		})());

		// A share is of the limit the process runs under, read when it is asked for.
		ini_set('memory_limit', '16392M');
		$gib = 1 << 30;
		foreach (['25%' => 4 * $gib, '12.5%' => 2 * $gib, ' 100 % ' => 16 * $gib, '0%' => 0] as $text => $bytes) {
			TImageFile::setMemoryBudget($text);
			self::assertSame($bytes, TImageFile::getMemoryBudget(), "'$text'");
		}
		TImageFile::setMemoryBudget('25%');
		ini_set('memory_limit', '32776M');
		self::assertSame(8 * $gib, TImageFile::getMemoryBudget());
		self::assertSame($gib, TPNG::getMaxInflatedSize());

		// A share of no limit is no budget.
		ini_set('memory_limit', '-1');
		self::assertNull(TImageFile::getMemoryBudget());
		self::assertSame(TImageGraphics::DefaultMaxPixels, TImageGraphics::getMaxPixels());
	}

	public function testABudgetThatIsNotOneIsRefused()
	{
		TImageFile::setMemoryBudget('256M');
		foreach ([-1, '-5M', '150%', '100.5%', '5.5M', '1T', '1GB', 'lots', '', '%'] as $budget) {
			try {
				TImageFile::setMemoryBudget($budget);
				self::fail("'$budget' is not a budget");
			} catch (TInvalidDataValueException $e) {
				self::assertSame('imagefile_budget_invalid', $e->getErrorCode());
				self::assertStringContainsString("'$budget'", $e->getMessage());
			}
			self::assertSame(256 << 20, TImageFile::getMemoryBudget(), 'and the budget is as it was');
		}
	}

	public function testABudgetIsWhatRefusesAFileThatWouldNotFitIt()
	{
		// Three hundred empty chunks are nothing to the default ceiling and too many for a
		// budget of a few hundred kilobytes, which allows two hundred.
		$png = $this->png(str_repeat($this->pngChunk('tEXt'), 300));
		self::assertInstanceOf(TPNG::class, TPNG::fromString($png));

		foreach ([200 * TImageFile::BudgetBytesPerPart, '400K'] as $budget) {
			TImageFile::setMemoryBudget($budget);
			try {
				TPNG::fromString($png);
				self::fail('a file over its budget was opened');
			} catch (TIOException $e) {
				self::assertSame('imagefile_too_many_parts', $e->getErrorCode());
			}
		}
	}

	/** @var string[] The files a test wrote, removed when it ends. */
	private array $_tempFiles = [];

	private function tempFile(string $contents): string
	{
		$path = (string) tempnam(sys_get_temp_dir(), 'ceiling');
		file_put_contents($path, $contents);
		return $this->_tempFiles[] = $path;
	}

	/** @return resource A rewound in-memory resource holding the bytes. */
	private function resource(string $bytes)
	{
		$handle = fopen('php://memory', 'w+b');
		fwrite($handle, $bytes);
		rewind($handle);
		return $handle;
	}

	// ---- the file ceiling: the length of a file read whole ----

	private function assertTooLong(callable $open, string $what): void
	{
		try {
			$open();
			self::fail("$what is over the file ceiling");
		} catch (TIOException $e) {
			self::assertStringContainsString('longer than the', $e->getMessage(), $what);
			self::assertStringContainsString('setMaxFileSize()', $e->getMessage(), $what);
		}
	}

	public function testALazyReadCountsWhatItHoldsAgainstTheFileCeiling()
	{
		$source = static fn (string $bytes) => TStream::fromString($bytes);
		$held = function (callable $open, string $what): void {
			try {
				$open();
				self::fail("$what is read whole, and over the file ceiling");
			} catch (TIOException $e) {
				self::assertStringContainsString('read whole beside its picture data', $e->getMessage(), $what);
				self::assertStringContainsString('setMaxFileSize()', $e->getMessage(), $what);
			}
		};
		$long = str_repeat('t', 2000);
		$magic = "\x01" . implode('', array_map('chr', range(255, 0))) . "\0";
		$packet = "\x21\xFF\x0BXMP DataXMP" . $long . $magic;
		TImageFile::setMaxFileSize(1000);

		// The picture data stays in the source, however long it is.
		self::assertCount(3, TPNG::fromStreamLazy($source($this->png($this->pngChunk('IDAT', $long))))->getChunks());
		self::assertInstanceOf(TWebP::class, TWebP::fromStreamLazy($source($this->riff('WEBP', $this->chunk('VP8 ', $long)))));
		$frame = "\x2C" . pack('vvvv', 0, 0, 1, 1) . "\x00\x02" . str_repeat("\xFF" . str_repeat('p', 255), 8) . "\x00";
		self::assertInstanceOf(TGIF::class, TGIF::fromStreamLazy($source($this->gif($frame))));

		// What is read whole is counted.  A file that is one text chunk, one chunk of no
		// known kind, one extension, one packet or what follows its trailer was held like
		// a file read whole, three times over, with no ceiling asked.
		$held(fn () => TPNG::fromStreamLazy($source($this->png($this->pngChunk('tEXt', $long)))), 'a PNG text chunk');
		$two = $this->pngChunk('tEXt', str_repeat('t', 600)) . $this->pngChunk('zzZz', str_repeat('z', 600));
		$held(fn () => TPNG::fromStreamLazy($source($this->png($two))), 'two PNG chunks together');
		$held(fn () => TWebP::fromStreamLazy($source($this->riff('WEBP', $this->chunk('VNDR', $long)))), 'a WebP chunk');
		$comment = "\x21\xFE" . str_repeat("\xFF" . str_repeat('c', 255), 8) . "\x00";
		$held(fn () => TGIF::fromStreamLazy($source($this->gif($comment))), 'a GIF comment');
		$held(fn () => TGIF::fromStreamLazy($source($this->gif($packet))), 'a GIF XMP packet');
		$held(fn () => TGIF::fromStreamLazy($source($this->gif('') . $long)), 'what follows a GIF trailer');

		// A scan of a TIFF holds its values: fields may be many, and all name the same bytes.
		$fields = '';
		foreach ([0x9000, 0x9001, 0x9002] as $tag) {
			$fields .= pack('vvVV', $tag, 7, 600, 50);
		}
		$tiff = "II*\0" . pack('V', 8) . pack('v', 3) . $fields . pack('V', 0) . str_repeat('v', 600) . str_repeat("\0", 1400);
		$scanned = TTIFFDocument::scanStream($source($tiff));
		self::assertSame([0x9000], array_keys($scanned->getIfd(0)->getTags()));
		self::assertCount(2, preg_grep('/more than the scan may still hold/', $scanned->getWarnings()));

		// Under the ceiling each reads as it did.
		TImageFile::setMaxFileSize(100000);
		self::assertSame($long, TGIF::fromStreamLazy($source($this->gif('') . $long))->getTrailingData());
		self::assertSame($long, TGIF::fromStreamLazy($source($this->gif($packet)))->getXmpText());
		self::assertCount(3, TTIFFDocument::scanStream($source($tiff))->getIfd(0)->getTags());
		// A packet with more after it: the reader goes on from the end of the trailer.
		$gif = TGIF::fromStreamLazy($source($this->gif($packet . $comment)));
		self::assertSame($long, $gif->getXmpText());
		self::assertSame([str_repeat('c', 2040)], $gif->getComments());
	}

	public function testTheFileCeilingFollowsTheBudget()
	{
		// No memory limit and so no budget: a file may be any length.
		self::assertNull(TImageFile::getMaxFileSize());
		TImageFile::assertFileSize(PHP_INT_MAX);

		// Reading and saving a file peaks at up to 3.8 times its length, so a budget allows
		// a quarter of itself.  (The limit set here is one the suite's own memory fits under
		// however it is run: PHP refuses a limit below what is already in use.)
		ini_set('memory_limit', '16392M');
		self::assertSame(4, TImageFile::BudgetBytesPerFileByte);
		self::assertSame(2 << 30, TImageFile::getMaxFileSize());
		TImageFile::setMemoryBudget('100M');
		self::assertSame(25 << 20, TImageFile::getMaxFileSize());
		// Half of what PHP's stock 128M leaves is a budget of 60 MiB, and so a file of 15.
		TImageFile::setMemoryBudget(60 << 20);
		self::assertSame(15 << 20, TImageFile::getMaxFileSize());

		// Its own setter moves it alone and outlasts a new budget, until it is handed back.
		TImageFile::setMaxFileSize(1000);
		TImageFile::setMemoryBudget('1G');
		self::assertSame(1000, TImageFile::getMaxFileSize());
		TImageFile::assertFileSize(1000);   // exactly at the ceiling
		$this->assertTooLong(fn () => TImageFile::assertFileSize(1001), 'one byte more');
		TImageFile::setMaxFileSize(null);
		self::assertSame(1 << 28, TImageFile::getMaxFileSize());
	}

	public function testEveryContainerRefusesAFileLongerThanTheFileCeiling(): void
	{
		foreach ($this->filesOfEmptyParts() as $what => [$class, $bytes, $hasLazy]) {
			$path = $this->tempFile($bytes);
			$opens = [
				'from a string' => fn () => $class::fromString($bytes),
				'from a file' => fn () => $class::fromFile($path),
				'from a resource' => fn () => $class::fromStream($this->resource($bytes)),
				'from a stream' => fn () => $class::fromStream(TStream::fromString($bytes)),
				'from a file, whatever it holds' => fn () => TImageFile::fromFile($path),
			];
			foreach ($opens as $how => $open) {
				TImageFile::setMaxFileSize(strlen($bytes));
				self::assertInstanceOf($class, $open(), "$what $how: a file exactly at the ceiling is read");
				TImageFile::setMaxFileSize(strlen($bytes) - 1);
				$this->assertTooLong($open, "$what $how");
			}
			if ($hasLazy) {
				// A lazy read holds the structure and leaves the payloads where they are.
				self::assertInstanceOf($class, $class::fromStreamLazy($this->resource($bytes)), "$what, read lazily");
			}
		}
	}

	public function testAStreamIsReadNoFurtherThanTheFileCeiling(): void
	{
		$long = $this->png(str_repeat($this->pngChunk('tEXt', str_repeat('a', 100)), 20));
		TImageFile::setMaxFileSize(100);

		// One byte past the ceiling is all it takes to know, and all that is read.
		$stream = TStream::fromString($long);
		$this->assertTooLong(fn () => TPNG::fromStream($stream), 'a stream');
		self::assertSame(101, $stream->tell());

		$resource = $this->resource($long);
		$this->assertTooLong(fn () => TPNG::fromStream($resource), 'a resource');
		self::assertSame(101, ftell($resource));

		// With no memory limit there is no ceiling, and a stream or a file is read to its end.
		TImageFile::setMaxFileSize(null);
		self::assertNull(TImageFile::getMaxFileSize());
		self::assertInstanceOf(TPNG::class, TPNG::fromStream(TStream::fromString($long)));
		self::assertInstanceOf(TPNG::class, TPNG::fromFile($this->tempFile($long)));

		// The largest ceiling there is still reads a stream to its end.
		TImageFile::setMaxFileSize(PHP_INT_MAX);
		self::assertInstanceOf(TPNG::class, TPNG::fromStream(TStream::fromString($long)));
		self::assertInstanceOf(TPNG::class, TPNG::fromStream($this->resource($long)));
	}

	public function testTheOtherWholeFileReadersKeepToTheFileCeiling(): void
	{
		$wave = $this->riff('WAVE', $this->chunk('JUNK', str_repeat('a', 64)));
		$tiff = "MM\x00\x2A\x00\x00\x00\x08" . pack('n', 1) . pack('nnNN', 0x0100, 4, 1, 1) . pack('N', 0);
		$wavePath = $this->tempFile($wave);
		$tiffPath = $this->tempFile($tiff);
		$opens = [
			'a RIFF container from a string' => [fn () => TRIFF::fromString($wave), strlen($wave)],
			'a RIFF container from a stream' => [fn () => TRIFF::fromStream(TStream::fromString($wave)), strlen($wave)],
			'a RIFF container from a file' => [fn () => TRIFF::fromFile($wavePath), strlen($wave)],
			'an Exif audio file from a string' => [fn () => TEXIFAudio::fromString($wave), strlen($wave)],
			'an Exif audio file from a stream' => [fn () => TEXIFAudio::fromStream($this->resource($wave)), strlen($wave)],
			'an Exif audio file from a file' => [fn () => TEXIFAudio::fromFile($wavePath), strlen($wave)],
			'the EXIF of a TIFF file' => [fn () => TEXIF::fromTiffFile($tiffPath), strlen($tiff)],
		];
		foreach ($opens as $what => [$open, $length]) {
			TImageFile::setMaxFileSize($length);
			self::assertIsObject($open(), "$what: exactly at the ceiling");
			TImageFile::setMaxFileSize($length - 1);
			$this->assertTooLong($open, $what);
		}

		// A file that cannot be opened is still that, not a matter of its length.
		TImageFile::setMaxFileSize(null);
		foreach ([fn () => TImageFile::fromFile($tiffPath . '.absent'), fn () => TRIFF::fromFile($tiffPath . '.absent'), fn () => TEXIFAudio::fromFile($tiffPath . '.absent'), fn () => TEXIF::fromTiffFile($tiffPath . '.absent')] as $open) {
			try {
				$open();
				self::fail('a file that is not there was read');
			} catch (TIOException $e) {
				self::assertStringContainsString('cannot be read', $e->getMessage());
			}
		}
	}

	private function chunk(string $id, string $payload = ''): string
	{
		return ContainerFixtures::chunk($id, $payload);
	}

	private function riff(string $form, string $body): string
	{
		return 'RIFF' . pack('V', 4 + strlen($body)) . $form . $body;
	}

	private function pngChunk(string $type, string $payload = ''): string
	{
		return pack('N', strlen($payload)) . $type . $payload . pack('N', crc32($type . $payload));
	}

	private function png(string $chunks): string
	{
		return "\x89PNG\r\n\x1a\n" . $this->pngChunk('IHDR', pack('NNCCCCC', 1, 1, 8, 0, 0, 0, 0)) . $chunks . $this->pngChunk('IEND');
	}

	private function gif(string $blocks): string
	{
		return 'GIF89a' . pack('vv', 1, 1) . "\x00\x00\x00" . $blocks . "\x3B";
	}

	private function assertRefused(callable $open, string $what): void
	{
		try {
			$open();
			self::fail("$what is over the part ceiling");
		} catch (TIOException $e) {
			self::assertStringContainsString('parts its ceiling and length allow', $e->getMessage(), $what);
		}
	}

	public function testPartCeiling(): void
	{
		self::assertSame(1 << 16, TImageFile::DefaultMaxParts);
		self::assertSame(TImageFile::DefaultMaxParts, TImageFile::getMaxParts());
		TImageFile::assertPartCount(65536);   // exactly at the ceiling
		$this->assertRefused(fn () => TImageFile::assertPartCount(65537), 'one part more');

		// A file earns one more part for every 256 bytes of its length, so a large file of
		// ordinary parts is never refused for being large.
		TImageFile::assertPartCount(65537, 256);
		TImageFile::assertPartCount(65536 + 4096, 1 << 20);
		$this->assertRefused(fn () => TImageFile::assertPartCount(65538, 511), 'two parts more in 511 bytes');

		TImageFile::setMaxParts(4);
		self::assertSame(4, TImageFile::getMaxParts());
		self::assertTrue(TImageFile::allowsPartCount(4));
		self::assertFalse(TImageFile::allowsPartCount(5), 'the same answer as a question, for metadata that reads as absent');
		self::assertTrue(TImageFile::allowsPartCount(5, 256));
		TImageFile::assertPartCount(4);
		$this->assertRefused(fn () => TImageFile::assertPartCount(5), 'five parts under a ceiling of four');

		TImageFile::setMaxParts(null);
		self::assertSame(TImageFile::DefaultMaxParts, TImageFile::getMaxParts());
	}

	/**
	 * Each container, given forty of the smallest part its format has.
	 * @return array<string, array{0: class-string<TImageFile>, 1: string, 2: bool}> The class, the bytes,
	 *   and whether the class has a lazy reader.
	 */
	private function filesOfEmptyParts(): array
	{
		return [
			'JPEG segments' => [TJPEG::class, "\xFF\xD8" . str_repeat("\xFF\xE5\x00\x02", 40) . "\xFF\xD9", true],
			'PNG chunks' => [TPNG::class, $this->png(str_repeat($this->pngChunk('tEXt'), 40)), true],
			'GIF blocks' => [TGIF::class, $this->gif(str_repeat("\x21\xFE\x00", 40)), true],
			'GIF data sub-blocks' => [TGIF::class, $this->gif("\x21\xFE" . str_repeat("\x01x", 40 * TGIF::SubBlocksPerPart) . "\x00"), true],
			'WebP chunks' => [TWebP::class, $this->riff('WEBP', str_repeat($this->chunk('JUNK'), 40)), true],
			'AVI chunks' => [TAVI::class, $this->riff('AVI ', str_repeat($this->chunk('JUNK'), 40)), true],
			'HEIF boxes' => [TBMFF::class, ContainerFixtures::box('ftyp', 'heic' . pack('N', 0) . 'mif1heic') . str_repeat(ContainerFixtures::box('free'), 40), true],
			'JPEG XL boxes' => [TJXL::class, ContainerFixtures::jxl(...array_fill(0, 40, ContainerFixtures::box('free'))), true],
			'TIFF directory entries' => [TTIFF::class, "MM\x00\x2A\x00\x00\x00\x08" . pack('n', 40) . str_repeat(pack('nnNN', 0x0100, 4, 1, 1), 40) . pack('N', 0), true],
		];
	}

	public function testEveryContainerRefusesAFileOfMorePartsThanItsCeilingAllows(): void
	{
		foreach ($this->filesOfEmptyParts() as $what => [$class, $bytes, $hasLazy]) {
			TImageFile::setMaxParts(null);
			self::assertInstanceOf($class, $class::fromString($bytes), "$what: forty parts are nothing under the default ceiling");

			TImageFile::setMaxParts(8);
			$this->assertRefused(fn () => $class::fromString($bytes), $what);
			if ($hasLazy) {
				$this->assertRefused(fn () => $class::fromStreamLazy(TStream::fromString($bytes)), "$what, read lazily");
			}
		}
	}

	public function testUnderABudgetTheBytesHeldAndThePartsArePaidForTogether(): void
	{
		TImageFile::setMemoryBudget(1 << 20);
		self::assertSame(512, TImageFile::getMaxParts());
		self::assertSame(1 << 18, TImageFile::getMaxFileSize());

		// Four bytes of the budget for a byte held and 2048 for a part, out of the one budget.
		self::assertSame(512, TImageFile::getPartAllowance());
		self::assertSame(511, TImageFile::getPartAllowance(512));
		self::assertSame(256, TImageFile::getPartAllowance(1 << 17), 'half the file ceiling leaves half the parts');
		self::assertSame(0, TImageFile::getPartAllowance(1 << 18), 'a file as long as its ceiling has nothing left for parts');
		self::assertSame(0, TImageFile::getPartAllowance(PHP_INT_MAX), 'nor has a length no budget pays for');
		self::assertTrue(TImageFile::allowsPartCount(256, 1 << 17));
		self::assertFalse(TImageFile::allowsPartCount(257, 1 << 17));
		TImageFile::assertPartCount(256, 1 << 17);
		try {
			TImageFile::assertPartCount(257, 1 << 17);
			self::fail('one part more than the bytes held leave room for');
		} catch (TIOException $e) {
			self::assertStringContainsString('more than the 256 parts', $e->getMessage());
			self::assertStringContainsString('the memory budget', $e->getMessage());
		}
		// Bytes that take the whole budget are named as what leaves no room, not as a ceiling of no parts.
		foreach ([1 << 18, (1 << 18) - 1] as $held) {
			try {
				TImageFile::assertPartCount(1, $held);
				self::fail('nothing of the budget is left for a part');
			} catch (TIOException $e) {
				self::assertSame('imagefile_no_room_for_parts', $e->getErrorCode());
				self::assertStringContainsString("held in {$held} bytes, which leaves none of the memory budget for its parts", $e->getMessage());
			}
		}

		// What a lazy reader leaves in its source costs nothing: only what it holds is paid for.
		self::assertSame(512, TImageFile::getPartAllowance(0, 1 << 30));
		self::assertSame(256, TImageFile::getPartAllowance(1 << 17, 1 << 30));

		// A file ceiling set on its own is the caller's answer for the bytes.
		TImageFile::setMaxFileSize(1 << 19);
		self::assertSame(512, TImageFile::getPartAllowance(1 << 18));
		TImageFile::setMaxFileSize(null);

		// A part ceiling set on its own is the caller's too, and a long source earns more.
		TImageFile::setMaxParts(10);
		self::assertSame(14, TImageFile::getPartAllowance(1024));
		self::assertSame(18, TImageFile::getPartAllowance(1024, 2048));
		self::assertTrue(TImageFile::allowsPartCount(18, 1024, 2048));
		self::assertFalse(TImageFile::allowsPartCount(19, 1024, 2048));
		TImageFile::setMaxParts(null);

		// And so is the default of a process with no memory limit, where there is no budget.
		TImageFile::setMemoryBudget(null);
		self::assertNull(TImageFile::getMemoryBudget());
		self::assertSame(TImageFile::DefaultMaxParts + 4, TImageFile::getPartAllowance(1024));
		self::assertSame(TImageFile::DefaultMaxParts + 8, TImageFile::getPartAllowance(0, 2048));
	}

	/**
	 * Each container as two files of the same 150 small parts: one of them alone, and one
	 * with 200,000 bytes of picture data beside them.
	 * @return array<string, array{0: class-string<TImageFile>, 1: string, 2: string, 3: bool}> The
	 *   class, the short file, the long one, and whether the class has a lazy reader.
	 */
	private function filesOfPartsAndPicture(): array
	{
		$fill = str_repeat("\0", 200000);
		$jpeg = "\xFF\xD8" . str_repeat("\xFF\xE5\x00\x02", 150);
		$png = str_repeat($this->pngChunk('tEXt'), 150);
		$gif = str_repeat("\x21\xFE\x00", 150);
		$frame = "\x2C" . pack('vvvv', 0, 0, 1, 1) . "\x00\x02" . str_repeat("\xFF" . str_repeat("\0", 255), 782) . "\x00";
		$junk = str_repeat($this->chunk('JUNK'), 150);
		$heif = ContainerFixtures::box('ftyp', 'heic' . pack('N', 0) . 'mif1heic') . str_repeat(ContainerFixtures::box('free'), 150);
		$boxes = array_fill(0, 150, ContainerFixtures::box('free'));
		// The TIFF's picture is a strip, which a lazy read claims and leaves in the source.
		$tiff = "MM\x00\x2A\x00\x00\x00\x08" . pack('n', 150) . str_repeat(pack('nnNN', 0x0100, 4, 1, 1), 148);
		$strip = $tiff . pack('nnNN', 0x0111, 4, 1, 8 + 2 + 150 * 12 + 4) . pack('nnNN', 0x0117, 4, 1, strlen($fill)) . pack('N', 0) . $fill;
		$tiff .= str_repeat(pack('nnNN', 0x0100, 4, 1, 1), 2) . pack('N', 0);
		return [
			'JPEG' => [TJPEG::class, $jpeg . "\xFF\xD9", $jpeg . "\xFF\xDA\x00\x02" . $fill . "\xFF\xD9", true],
			'PNG' => [TPNG::class, $this->png($png), $this->png($png . $this->pngChunk('IDAT', $fill)), true],
			'GIF' => [TGIF::class, $this->gif($gif), $this->gif($gif . $frame), true],
			'WebP' => [TWebP::class, $this->riff('WEBP', $junk), $this->riff('WEBP', $junk . $this->chunk('VP8 ', $fill)), true],
			'AVI' => [TAVI::class, $this->riff('AVI ', $junk), $this->riff('AVI ', $junk . $this->chunk('LIST', 'movi' . $fill)), true],
			'HEIF' => [TBMFF::class, $heif, $heif . ContainerFixtures::box('mdat', $fill), true],
			'JPEG XL' => [TJXL::class, ContainerFixtures::jxl(...$boxes), ContainerFixtures::jxl(...$boxes, ...[ContainerFixtures::box('jxlp', $fill)]), true],
			'TIFF' => [TTIFF::class, $tiff, $strip, true],
		];
	}

	public function testAPartCeilingOfTheLargestIntegerIsNoCeiling(): void
	{
		// The largest integer is how a caller says "no ceiling".  The allowance for the
		// length is added to it without overflow: the sum is no integer, and returned as
		// one it was a TypeError from every reader of a file of 256 bytes or more.
		TImageFile::setMaxParts(PHP_INT_MAX);
		self::assertSame(PHP_INT_MAX, TImageFile::getPartAllowance());
		self::assertSame(PHP_INT_MAX, TImageFile::getPartAllowance(1 << 20));
		self::assertSame(PHP_INT_MAX, TImageFile::getPartAllowance(0, PHP_INT_MAX));
		TImageFile::setMaxParts(PHP_INT_MAX - 2);
		self::assertSame(PHP_INT_MAX - 1, TImageFile::getPartAllowance(TImageFile::BytesPerExtraPart), 'under the largest integer the sum is exact');
		self::assertSame(PHP_INT_MAX, TImageFile::getPartAllowance(2 * TImageFile::BytesPerExtraPart), 'exactly the largest integer');
		self::assertSame(PHP_INT_MAX, TImageFile::getPartAllowance(3 * TImageFile::BytesPerExtraPart), 'and no further');

		TImageFile::setMaxParts(PHP_INT_MAX);
		foreach ($this->filesOfPartsAndPicture() as $what => [$class, , $long, $hasLazy]) {
			self::assertInstanceOf($class, $class::fromString($long), "$what: read whole");
			if ($hasLazy) {
				self::assertInstanceOf($class, $class::fromStreamLazy(TestIOHelper::dataResource($long)), "$what, read lazily");
			}
		}
	}

	public function testANumberNoCeilingCanBeReckonedFromIsTakenAsTheLeastThereIs(): void
	{
		// A length under zero is no length and a ratio under one no ratio.  Taken as they
		// came, the first carried a sum past what an integer holds, a TypeError, and the
		// second was a division by zero.
		TImageFile::setMemoryBudget(1 << 20);
		self::assertSame(TImageFile::getPartAllowance(), TImageFile::getPartAllowance(PHP_INT_MIN));
		self::assertSame(TImageFile::getPartAllowance(), TImageFile::getPartAllowance(-1, PHP_INT_MIN));
		self::assertTrue(TImageFile::allowsPartCount(1, PHP_INT_MIN, PHP_INT_MIN));
		self::assertSame(1 << 20, TImageFile::getBudgetCeiling(0));
		self::assertSame(1 << 20, TImageFile::getBudgetCeiling(PHP_INT_MIN));
		self::assertSame(1 << 19, TImageFile::getBudgetCeiling(2));

		TImageFile::setMemoryBudget(null);
		TImageFile::setMaxParts(100);
		self::assertSame(100, TImageFile::getPartAllowance(PHP_INT_MIN));
		self::assertSame(100, TImageFile::getPartAllowance(0, PHP_INT_MIN));
		self::assertSame(101, TImageFile::getPartAllowance(PHP_INT_MIN, TImageFile::BytesPerExtraPart), 'the length of the source is what counts');
	}

	public function testALazyReadMeasuresASourceThatDoesNotSeekFromItsEnd(): void
	{
		// A window over part of a longer stream seeks from its start and refuses a seek
		// from its end; a lazy reader that measured its source by seeking there refused
		// the stream outright, where the reader of a whole file read it.
		foreach ($this->filesOfPartsAndPicture() as $what => [$class, , $long, $hasLazy]) {
			if (!$hasLazy) {
				continue;
			}
			$lazy = $class::fromStreamLazy(new TestWindowStream($long));
			self::assertSame($class::fromString($long)->toBinary(), $lazy->toBinary(), "$what: written as the reader of the whole file writes it");

			// One that states no size either cannot be measured, and says so itself.
			try {
				$class::fromStreamLazy(new TestWindowStream($long, false));
				self::fail("$what: a source of unknown length was read by offsets");
			} catch (TIOException $e) {
				self::assertStringContainsString('does not seek from its end', $e->getMessage(), $what);
			}
		}

		// The framework's own window is such a stream: one block of a longer stream.
		$png = $this->filesOfPartsAndPicture()['PNG'][2];
		$window = new TLimitStream(TStream::fromString('before' . $png . 'after'), strlen($png), 6);
		self::assertSame(TPNG::fromString($png)->toBinary(), TPNG::fromStreamLazy($window)->toBinary());

		// The scan of a TIFF's metadata measures its source the same way, for the thumbnail.
		$tiff = $this->filesOfPartsAndPicture()['TIFF'][2];
		self::assertSame(1, TEXIF::scanStream(new TestWindowStream($tiff))->getTiff()->getIfd(0)->getTagValue(0x0100));
	}

	public function testUnderABudgetALongFileHasFewerPartsThanAShortOne(): void
	{
		// A megabyte pays for 512 parts or for 262,144 bytes held, and not for both.  The
		// 150 parts open alone; beside 200,000 bytes read whole there is room for 121.
		TImageFile::setMemoryBudget(1 << 20);
		foreach ($this->filesOfPartsAndPicture() as $what => [$class, $short, $long, $hasLazy]) {
			self::assertInstanceOf($class, $class::fromString($short), "$what: the parts alone");
			self::assertLessThan(TImageFile::getMaxFileSize(), strlen($long), "$what: under the file ceiling");
			$this->assertRefused(fn () => $class::fromString($long), "$what: the same parts beside 200,000 bytes held");
			if ($hasLazy) {
				// The picture stays in its source, and what is not held is not paid for.
				self::assertInstanceOf($class, $class::fromStreamLazy(TestIOHelper::dataResource($long)), "$what, read lazily");
			}
		}
		// The same files under the budget of a larger limit open whole.
		TImageFile::setMemoryBudget(2 << 20);
		foreach ($this->filesOfPartsAndPicture() as $what => [$class, , $long]) {
			self::assertInstanceOf($class, $class::fromString($long), "$what: under twice the budget");
		}
	}

	public function testALazyReadPaysForItsPartsBesideWhatItHolds(): void
	{
		TImageFile::setMemoryBudget(1 << 20);
		$source = static fn (string $bytes) => TestIOHelper::dataResource($bytes);
		$text = str_repeat('t', 200000);
		$picture = str_repeat("\0", 300000);
		$blocks = str_repeat("\xFF" . str_repeat('c', 255), 782) . "\x00";
		$junk = str_repeat($this->chunk('JUNK'), 150);
		$segments = str_repeat("\xFF\xE5\xFD\xE8" . str_repeat('s', 64998), 3) . str_repeat("\xFF\xE5\x00\x02", 150);
		$fields = pack('vvVV', 0x9000, 7, 200000, 8 + 2 + 151 * 12 + 4) . str_repeat(pack('vvVV', 0x0100, 4, 1, 1), 150);
		$lazy = [
			// What is read whole comes first, then the small parts: refused as they are counted.
			'a PNG text chunk, then the chunks' => fn () => TPNG::fromStreamLazy($source($this->png($this->pngChunk('tEXt', $text) . str_repeat($this->pngChunk('tEXt'), 150) . $this->pngChunk('IDAT', $picture)))),
			// And last: refused as it is about to be read.
			'the PNG chunks, then a text chunk' => fn () => TPNG::fromStreamLazy($source($this->png(str_repeat($this->pngChunk('tEXt'), 150) . $this->pngChunk('IDAT', $picture) . $this->pngChunk('tEXt', $text)))),
			'a WebP chunk, then the chunks' => fn () => TWebP::fromStreamLazy($source($this->riff('WEBP', $this->chunk('VNDR', $text) . $junk . $this->chunk('VP8 ', $picture)))),
			'the WebP chunks, then a chunk' => fn () => TWebP::fromStreamLazy($source($this->riff('WEBP', $junk . $this->chunk('VP8 ', $picture) . $this->chunk('VNDR', $text)))),
			'the AVI chunks, then a chunk' => fn () => TAVI::fromStreamLazy($source($this->riff('AVI ', $junk . $this->chunk('LIST', 'movi' . $picture) . $this->chunk('VNDR', $text)))),
			'a GIF comment, then the blocks' => fn () => TGIF::fromStreamLazy($source($this->gif("\x21\xFE" . $blocks . str_repeat("\x21\xFE\x00", 150)))),
			'the GIF blocks, then what follows the trailer' => fn () => TGIF::fromStreamLazy($source($this->gif(str_repeat("\x21\xFE\x00", 150)) . $text)),
			'JPEG segments' => fn () => TJPEG::fromStreamLazy($source("\xFF\xD8" . $segments . "\xFF\xDA\x00\x02" . $picture . "\xFF\xD9")),
			'the fields of a TIFF, then a value' => fn () => TTIFFDocument::scanStream($source("II*\0" . pack('V', 8) . pack('v', 151) . $fields . pack('V', 0) . $text . $picture)),
		];
		foreach ($lazy as $what => $open) {
			$this->assertRefused($open, $what);
		}
		// Each opens where the budget pays for both.
		TImageFile::setMemoryBudget(2 << 20);
		foreach ($lazy as $what => $open) {
			self::assertIsObject($open(), $what);
		}
	}

	public function testDataSubBlocksOfAGifAreCountedSixteenToAPart(): void
	{
		TImageFile::setMaxParts(8);
		// One comment of a hundred one-byte sub-blocks is seven parts: the block and six more.
		$gif = $this->gif("\x21\xFE" . str_repeat("\x01x", 100) . "\x00");
		self::assertSame([str_repeat('x', 100)], TGIF::fromString($gif)->getComments());
		self::assertSame([str_repeat('x', 100)], TGIF::fromStreamLazy(TestIOHelper::dataResource($gif))->getComments());
		// Sixteen times as many are not.
		$gif = $this->gif("\x21\xFE" . str_repeat("\x01x", 1600) . "\x00");
		$this->assertRefused(fn () => TGIF::fromString($gif), 'a comment of 1600 sub-blocks');
		$this->assertRefused(fn () => TGIF::fromStreamLazy(TestIOHelper::dataResource($gif)), 'a comment of 1600 sub-blocks, read lazily');
	}

	public function testTheEntriesOfATiffAndItsUnpackedValuesAreCountedTogether(): void
	{
		// A megabyte pays for 512 parts.  Three hundred fields are 301 of them, and 2,400
		// rationals unpack into the memory of 300 more: either opens, and both do not.
		TImageFile::setMemoryBudget(1 << 20);
		$count = 2400;
		self::assertSame(300, intdiv($count * \Prado\IO\Image\TIFF\TTIFFDataType::getUnpackedSize(5, $count), TImageFile::BudgetBytesPerPart));
		$tiff = function (int $fields, int $values): string {
			$entries = str_repeat(pack('vvVV', 0x0100, 4, 1, 1), $fields);
			$at = 8 + 2 + 12 * ($fields + 1) + 4;
			$entries .= pack('vvVV', 0x9000, 5, $values, $at);
			return "II*\0" . pack('V', 8) . pack('v', $fields + 1) . $entries . pack('V', 0) . str_repeat(pack('VV', 1, 2), $values);
		};
		self::assertInstanceOf(TTIFFDocument::class, TTIFFDocument::fromString($tiff(300, 1)));
		self::assertInstanceOf(TTIFFDocument::class, TTIFFDocument::fromString($tiff(1, $count)));
		$this->assertRefused(fn () => TTIFFDocument::fromString($tiff(300, $count)), 'the fields and the values together');
		$this->assertRefused(fn () => TTIFFDocument::scanStream(TestIOHelper::dataResource($tiff(300, $count))), 'the same, scanned');
	}

	public function testALargeFileOfOrdinaryPartsIsNotRefused(): void
	{
		// Eight chunks under a ceiling of two: allowed, because they span over 1800 bytes.
		TImageFile::setMaxParts(2);
		$bytes = $this->png(str_repeat($this->pngChunk('tEXt', str_repeat('a', 300)), 6));

		self::assertCount(8, TPNG::fromString($bytes)->getChunks());
		self::assertCount(8, TPNG::fromStreamLazy(TStream::fromString($bytes))->getChunks());
	}

	public function testNestedBoxesCountTowardTheOneCeiling(): void
	{
		// No level holds more than eight boxes, but the file holds thirteen.
		$free = ContainerFixtures::box('free');
		$bytes = ContainerFixtures::box('ftyp', 'isom' . pack('N', 0) . 'isommp41')
			. ContainerFixtures::box('moov', str_repeat($free, 6))
			. str_repeat($free, 5);
		TImageFile::setMaxParts(13);
		self::assertInstanceOf(TBMFF::class, TBMFF::fromString($bytes));

		TImageFile::setMaxParts(8);
		$this->assertRefused(fn () => TBMFF::fromString($bytes), 'thirteen boxes across two levels');

		// A walk started on its own is counted on its own.
		self::assertCount(5, TBMFFBox::parseBoxes(str_repeat($free, 5)));
		$this->assertRefused(fn () => TBMFFBox::parseBoxes(str_repeat($free, 9)), 'nine boxes');
	}

	public function testAListsChunksCountTowardItsContainersCeiling(): void
	{
		// A list is walked only when it is asked for its children, so each list of a file
		// would otherwise start counting again from nothing.
		$list = fn (string $type, int $children) => $this->chunk('LIST', $type . str_repeat($this->chunk('JUNK'), $children));
		$bytes = $this->riff('AVI ', $list('hdrl', 6) . str_repeat($this->chunk('JUNK'), 4));
		TImageFile::setMaxParts(8);

		$riff = TRIFF::fromString($bytes);
		self::assertCount(5, $riff->getChunks(), 'the five top-level chunks are under the ceiling');
		$this->assertRefused(fn () => $riff->getList('hdrl')->getChunks(), 'six more chunks in a list of that container');

		$lazy = TRIFF::fromStreamLazy(TStream::fromString($bytes), [TRIFFChunkType::RiffList . ':movi']);
		$this->assertRefused(fn () => $lazy->getList('hdrl')->getChunks(), 'the same list of a lazily read container');

		// A lazily read container counts a list's chunks by the length of its source, as it
		// counts its own: the picture left there earns them, as it does for a file read whole.
		TImageFile::setMaxParts(2);
		$bytes = $this->riff('AVI ', $list('hdrl', 6) . $this->chunk('LIST', 'movi' . str_repeat("\0", 2000)));
		self::assertCount(6, TRIFF::fromString($bytes)->getList('hdrl')->getChunks());
		$lazy = TRIFF::fromStreamLazy(TestIOHelper::dataResource($bytes), [TRIFFChunkType::RiffList . ':movi']);
		self::assertCount(6, $lazy->getList('hdrl')->getChunks());
		TImageFile::setMaxParts(8);

		// A list built on its own is a walk of its own.
		$payload = fn (int $children) => 'INFO' . str_repeat($this->chunk('JUNK'), $children);
		self::assertCount(6, (new TRIFFList('LIST', strlen($payload(6)), 0, $payload(6)))->getChunks());
		$this->assertRefused(fn () => (new TRIFFList('LIST', strlen($payload(9)), 0, $payload(9)))->getChunks(), 'nine chunks in a list on its own');
	}
}
