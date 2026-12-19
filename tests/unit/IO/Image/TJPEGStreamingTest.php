<?php

use Prado\IO\Image\Meta\TXMP;
use Prado\IO\Image\TJPEG;
use Prado\IO\Image\TPrivacyCategory;
use Prado\IO\Stream\TNoSeekStream;
use Prado\IO\TStream;

/**
 * Unit tests for the streaming (lazy) JPEG path: {@see TJPEG::fromStreamLazy()} reads the
 * segments but keeps the entropy scan (SOS to end) as a deferred range into the source, and
 * {@see TJPEG::streamTo()} rebuilds the segments and copies the scan straight through — a
 * metadata edit rewrites the file without holding its pixels.
 */
class TJPEGStreamingTest extends PHPUnit\Framework\TestCase
{
	/** SOF0 for a 24x16 frame. */
	private const SOF = "\xFF\xC0\x00\x0B\x08\x00\x10\x00\x18\x01\x01\x11\x00";

	/** A minimal SOS header. */
	private const SOS = "\xFF\xDA\x00\x08\x01\x01\x00\x00\x3F\x00";

	private function jpegBytes(int $w = 24, int $h = 16): string
	{
		$gd = imagecreatetruecolor($w, $h);
		for ($y = 0; $y < $h; $y++) {
			for ($x = 0; $x < $w; $x++) {
				imagesetpixel($gd, $x, $y, imagecolorallocate($gd, ($x * 11) & 255, ($y * 17) & 255, (($x + $y) * 7) & 255));
			}
		}
		ob_start();
		imagejpeg($gd, null, 90);
		$bytes = (string) ob_get_clean();
		return $bytes;
	}

	private function minimalJpeg(string $segments = ''): string
	{
		return "\xFF\xD8" . $segments . self::SOF . self::SOS . 'scandata' . "\xFF\xD9";
	}

	public function testStreamingProducesTheSameBytesAsAWholeParseCompose()
	{
		$bytes = $this->jpegBytes();
		$lazy = TJPEG::fromStreamLazy(TStream::fromString($bytes));
		$target = TStream::fromMemory();
		$written = $lazy->streamTo($target);
		$target->rewind();
		$out = $target->getContents();
		self::assertSame(strlen($out), $written);
		self::assertSame(bin2hex((string) TJPEG::fromString($bytes)->toBinary()), bin2hex($out), 'streamed == whole-parse compose');
	}

	public function testAStreamedJpegDropsItsTrailingDataWithoutLoadingTheScan()
	{
		$bytes = $this->jpegBytes();
		$lazy = TJPEG::fromStreamLazy(TStream::fromString($bytes . $bytes));
		self::assertSame($bytes, $lazy->getTrailingData());
		self::assertTrue($lazy->removeTrailingData());
		$target = TStream::fromMemory();
		$lazy->streamTo($target);
		$target->rewind();
		self::assertSame(bin2hex((string) TJPEG::fromString($bytes)->toBinary()), bin2hex($target->getContents()));
	}

	public function testAStreamedJpegComposesByMaterializingItsDeferredScan()
	{
		$bytes = $this->jpegBytes();
		$lazy = TJPEG::fromStreamLazy(TStream::fromString($bytes));
		self::assertSame(bin2hex((string) TJPEG::fromString($bytes)->toBinary()), bin2hex((string) $lazy->toBinary()));
	}

	public function testStreamingAMetadataEditKeepsThePixels()
	{
		$bytes = $this->jpegBytes();
		$jpeg = TJPEG::fromStreamLazy(TStream::fromString($bytes));
		self::assertSame([24, 16], [$jpeg->getWidth(), $jpeg->getHeight()]);

		$xmp = TXMP::blank();
		$xmp->setProperty(TXMP::NS_DC, 'title', 'Streamed edit');
		$jpeg->setXMP($xmp);

		$target = TStream::fromMemory();
		$jpeg->streamTo($target);
		$target->rewind();
		$round = TJPEG::fromString($target->getContents());
		self::assertSame('Streamed edit', $round->getXMP()?->getLangAltValue(TXMP::NS_DC, 'title'));
		self::assertSame([24, 16], [$round->getWidth(), $round->getHeight()]);
	}

	public function testLazyParseSkipsAStandaloneMarkerAndReadsDnl()
	{
		$dnl = "\xFF\xDC\x00\x04\x00\x10";   // DNL declaring 16 lines
		$jpeg = $this->minimalJpeg("\xFF\x01" . $dnl);
		$lazy = TJPEG::fromStreamLazy(TStream::fromString($jpeg));
		$target = TStream::fromMemory();
		$lazy->streamTo($target);
		$target->rewind();
		self::assertSame(bin2hex((string) TJPEG::fromString($jpeg)->toBinary()), bin2hex($target->getContents()));
	}

	public function testLazyParseToleratesAHeaderThatEndsBeforeTheScan()
	{
		$jpeg = "\xFF\xD8" . self::SOF;   // SOI + frame, no SOS/EOI
		$lazy = TJPEG::fromStreamLazy(TStream::fromString($jpeg));
		self::assertSame([24, 16], [$lazy->getWidth(), $lazy->getHeight()]);
		$target = TStream::fromMemory();
		$lazy->streamTo($target);
		$target->rewind();
		self::assertSame(bin2hex((string) TJPEG::fromString($jpeg)->toBinary()), bin2hex($target->getContents()));
	}

	public function testFromStreamLazyAcceptsAStreamResource()
	{
		$r = fopen('php://temp', 'r+b');
		fwrite($r, $this->jpegBytes());
		rewind($r);
		self::assertInstanceOf(TJPEG::class, TJPEG::fromStreamLazy($r));
		fclose($r);
	}

	public function testFromStreamLazyRejectsANonStreamSource()
	{
		$this->expectException(\Prado\Exceptions\TInvalidDataTypeException::class);
		TJPEG::fromStreamLazy(42);
	}

	public function testFromStreamLazyRejectsANonSeekableStream()
	{
		$this->expectException(\Prado\Exceptions\TIOException::class);
		TJPEG::fromStreamLazy(new TNoSeekStream(TStream::fromString($this->jpegBytes())));
	}

	public function testFromStreamLazyRejectsBytesThatAreNotJpeg()
	{
		$this->expectException(\Prado\Exceptions\TIOException::class);
		TJPEG::fromStreamLazy(TStream::fromString('this is not a JPEG file'));
	}

	public function testStreamToAcceptsAStreamResourceTarget()
	{
		$bytes = $this->jpegBytes();
		$jpeg = TJPEG::fromStreamLazy(TStream::fromString($bytes));
		$r = fopen('php://temp', 'r+b');
		$jpeg->streamTo($r);
		rewind($r);
		self::assertSame(bin2hex((string) TJPEG::fromString($bytes)->toBinary()), bin2hex((string) stream_get_contents($r)));
		fclose($r);
	}

	public function testStreamToRejectsANonStreamTarget()
	{
		$jpeg = TJPEG::fromStreamLazy(TStream::fromString($this->jpegBytes()));
		$this->expectException(\Prado\Exceptions\TInvalidDataTypeException::class);
		$jpeg->streamTo('not a stream');
	}

	public function testFillBytesBeforeAMarkerAreNoMarker()
	{
		// Any marker may have FF bytes before it.  Read as a marker, the first of them took
		// the two bytes after it for a length and the rest of the file for its segment: the
		// picture had no dimensions and no metadata, and any write of it destroyed it.
		// They are kept where they stood, so the file is still written as it was read.
		$comment = "\xFF\xFE\x00\x07hello";
		$frame = "\xFF\xC0\x00\x0B\x08\x00\x10\x00\x18\x01\x01\x11\x00";
		$scan = "\xFF\xDA\x00\x08\x01\x01\x00\x00\x3F\x00" . 'scandata' . "\xFF\xD9";
		$filled = "\xFF\xD8\xFF" . $comment . "\xFF\xFF\xFF" . $frame . "\xFF\xFF" . $scan;

		$jpeg = TJPEG::fromString($filled);
		self::assertSame([24, 16], [$jpeg->getWidth(), $jpeg->getHeight()]);
		self::assertSame('hello', $jpeg->getComment());
		self::assertSame(bin2hex($filled), bin2hex((string) $jpeg->toBinary()));
		self::assertSame(["\xFF", "\xFF\xFF\xFF", "\xFF\xFF"], array_column(array_filter($jpeg->getSegments(), static fn (array $s): bool => $s['kind'] === 'fill'), 'payload'));

		// They stay where they stood when a segment between them changes.
		$jpeg->setComment('goodbye');
		self::assertSame(bin2hex(str_replace("\x00\x07hello", "\x00\x09goodbye", $filled)), bin2hex((string) $jpeg->toBinary()));

		$lazy = TJPEG::fromStreamLazy(TStream::fromString($filled));
		self::assertSame([24, 16], [$lazy->getWidth(), $lazy->getHeight()]);
		self::assertSame('hello', $lazy->getComment());
		$target = fopen('php://temp', 'r+b');
		$lazy->streamTo($target);
		rewind($target);
		self::assertSame(bin2hex($filled), bin2hex((string) stream_get_contents($target)));
		fclose($target);

		// A run of them is one part of the file, and counts as one: fill before each of
		// forty segments is otherwise a record each that nothing counts.
		$runs = "\xFF\xD8" . str_repeat("\xFF\xFF\xFE\x00\x02", 40) . $scan;
		TJPEG::setMaxParts(20);
		try {
			foreach (['read whole' => static fn () => TJPEG::fromString($runs), 'read lazily' => static fn () => TJPEG::fromStreamLazy(TStream::fromString($runs))] as $how => $read) {
				try {
					$read();
					self::fail('a file of nothing but fill was ' . $how);
				} catch (\Prado\Exceptions\TIOException $e) {
					self::assertStringContainsString('parts', $e->getMessage(), $how);
				}
			}
		} finally {
			TJPEG::setMaxParts(null);
		}

		// Fill bytes that no marker follows end the walk like the end of the data.
		$ended = TJPEG::fromStreamLazy(TStream::fromString("\xFF\xD8" . $comment . "\xFF\xFF"));
		self::assertSame('hello', $ended->getComment());
		self::assertSame('hello', TJPEG::fromString("\xFF\xD8" . $comment . "\xFF\xFF")->getComment());
	}

	public function testAJpegThatEndsInsideASegmentIsReadAsFarAsItGoesByEitherReader()
	{
		// The reader of a whole file took what there was of the segment; the lazy one threw
		// an exception of its own, so half of all damaged files opened one way and not the
		// other.  Both now read it, and write it back as it was.
		foreach (['its length' => ["\xFF\xD8\xFF\xFE\x00", null], 'its payload' => ["\xFF\xD8\xFF\xFE\x00\x07he", 'he']] as $what => [$bytes, $comment]) {
			$whole = TJPEG::fromString($bytes);
			$lazy = TJPEG::fromStreamLazy(TStream::fromString($bytes));
			self::assertSame($comment, $whole->getComment(), $what);
			self::assertSame($whole->getSegments(), $lazy->getSegments(), $what);
			self::assertSame($whole->getUnreadData(), $lazy->getUnreadData(), $what);
			self::assertSame(bin2hex($bytes), bin2hex($whole->toBinary()), $what);
			self::assertSame(bin2hex($bytes), bin2hex($lazy->toBinary()), $what);
		}

		// Changed, the segment is written with the length it has.
		$whole = TJPEG::fromString("\xFF\xD8\xFF\xFE\x00\x07he");
		$whole->setComment('hello');
		self::assertSame(bin2hex("\xFF\xD8\xFF\xFE\x00\x07hello"), bin2hex($whole->toBinary()));
	}

	/** Builds one marker segment (marker, length, payload). */
	private function segment(int $marker, string $payload): string
	{
		return "\xFF" . chr($marker) . pack('n', strlen($payload) + 2) . $payload;
	}

	/** Writes a JPEG to memory the way a lazily opened one is saved. */
	private function written(TJPEG $jpeg): string
	{
		$target = TStream::fromMemory();
		$jpeg->streamTo($target);
		$target->rewind();
		return $target->getContents();
	}

	public function testTheLazyReaderLooksForAMarkerAsTheReaderOfAWholeFileDoes()
	{
		// The lazy walk took the two bytes after a segment for a marker whatever they
		// were.  Four bytes that are no marker, the second of them the DNL marker and the
		// last two a length, made the Exif segment that followed the payload of a segment
		// of the picture: no Exif to read, none to scrub, and none in the report.
		$tiff = "II*\0" . pack('V', 8) . pack('v', 1) . pack('vvVV', 0x010F, 2, 12, 26) . pack('V', 0) . "SECRET-make\0";
		$exif = $this->segment(0xE1, "Exif\0\0" . $tiff);
		$junk = "\x41\xDC" . pack('n', strlen($exif) + 2);
		$file = $this->minimalJpeg($junk . $exif . "\xFF\x01" . "\xFF\x00" . 'zz');
		$whole = TJPEG::fromString($file);
		$lazy = TJPEG::fromStreamLazy(TStream::fromString($file));
		foreach (['read whole' => $whole, 'read lazily' => $lazy] as $how => $jpeg) {
			self::assertSame('SECRET-make', $jpeg->getEXIF()?->getValueByName('Make'), $how);
			self::assertSame([24, 16], [$jpeg->getWidth(), $jpeg->getHeight()], $how);
			self::assertSame(['bytes between the segments'], array_keys($jpeg->getUnreadData()), $how);
			self::assertSame(bin2hex($file), bin2hex($this->written($jpeg)), $how);
		}
		self::assertSame($whole->getSegments(), $lazy->getSegments());
		self::assertSame($whole->getUnreadData(), $lazy->getUnreadData());
		foreach (['read whole' => $whole, 'read lazily' => $lazy] as $how => $jpeg) {
			self::assertSame(2, $jpeg->clearPrivateData(), $how);
			$out = $this->written($jpeg);
			self::assertStringNotContainsString('SECRET-make', $out, $how);
			self::assertStringNotContainsString($junk, $out, $how);
			self::assertSame([], TJPEG::fromString($out)->getUnreadData(), $how);
		}
	}

	public function testALazyReadCountsWhatItHoldsAgainstTheFileCeiling()
	{
		// The segments before the scan were read whole however long they were, and a
		// report or a scrub read the scan into one string to look through it: a file too
		// long to read whole could be opened lazily and then not asked anything.
		$scan = self::SOS . str_repeat('d', 400000) . "\xFF\xD9";
		$trailing = str_repeat('t', 300000);
		$long = "\xFF\xD8" . $this->segment(0xFE, 'hello') . self::SOF . $scan . $trailing;
		$heavy = $this->minimalJpeg(str_repeat($this->segment(0xFE, str_repeat('c', 60000)), 6));
		TJPEG::setMaxFileSize(200000);
		try {
			foreach ([$long, $heavy] as $file) {
				try {
					TJPEG::fromString($file);
					self::fail('a file over the ceiling was read whole');
				} catch (\Prado\Exceptions\TIOException $e) {
					self::assertStringContainsString('setMaxFileSize', $e->getMessage());
				}
			}
			try {
				TJPEG::fromStreamLazy(TStream::fromString($heavy));
				self::fail('segments longer than may be read whole were read');
			} catch (\Prado\Exceptions\TIOException $e) {
				self::assertStringContainsString('read whole beside its picture data', $e->getMessage());
			}

			// The scan is the source's and counts for nothing, read or not.
			$lazy = TJPEG::fromStreamLazy(TStream::fromString($long));
			self::assertSame([24, 16], [$lazy->getWidth(), $lazy->getHeight()]);
			self::assertSame(300000, $lazy->getTrailingLength());
			self::assertSame(['data after the end of the image'], array_keys($lazy->getUnreadData()));
			self::assertSame(0, $lazy->clearPrivateData(TPrivacyCategory::Location));
			self::assertSame(md5($long), md5($this->written($lazy)));

			// What would hold it in one string is refused, with an exception a caller can catch.
			foreach (['getScan', 'getTrailingData', 'toBinary', 'getImage'] as $method) {
				try {
					$lazy->$method();
					self::fail($method . '() read a scan longer than may be read whole');
				} catch (\Prado\Exceptions\TIOException $e) {
					self::assertStringContainsString('opened lazily', $e->getMessage(), $method);
					self::assertStringContainsString('setMaxFileSize', $e->getMessage(), $method);
				}
			}

			// A scrub of everything walks it where it lies, and the file is saved without it.
			self::assertSame(2, $lazy->clearPrivateData());
			self::assertSame(0, $lazy->getTrailingLength());
			self::assertSame(md5("\xFF\xD8" . self::SOF . $scan), md5($this->written($lazy)));
		} finally {
			TJPEG::setMaxFileSize(null);
		}
	}

	public function testAFurtherImageTooLongToReadWholeIsNoImageThisClassReads()
	{
		// The further images of a Multi-Picture file are read one at a time, each as the
		// JPEG it is.  One longer than may be read whole is not read at all, and the file
		// is then one with data after its end, which a scrub can still remove.
		$second = $this->minimalJpeg($this->segment(0xFE, str_repeat('c', 3000)));
		$entries = static fn (int $first, int $offset): string => pack('V3v2', 0x20030000, $first, 0, 0, 0) . pack('V3v2', 0x020002, strlen($second), $offset, 0, 0);
		$index = static fn (string $table): string => "MPF\0II*\0" . pack('V', 8) . pack('v', 3)
			. pack('vvV', 0xB000, 7, 4) . '0100' . pack('vvVV', 0xB001, 4, 1, 2) . pack('vvVV', 0xB002, 7, 32, 50) . pack('V', 0) . $table;
		$first = strlen($this->minimalJpeg($this->segment(0xE2, $index($entries(0, 0)))));
		$file = $this->minimalJpeg($this->segment(0xE2, $index($entries($first, $first - 10)))) . $second;

		$lazy = TJPEG::fromStreamLazy(TStream::fromString($file));
		self::assertSame([], $lazy->getUnreadData(), 'the index accounts for the image, and it is read');
		TJPEG::setMaxFileSize(2000);
		try {
			$lazy = TJPEG::fromStreamLazy(TStream::fromString($file));
			$unread = $lazy->getUnreadData();
			self::assertSame(['data after the end of the image'], array_keys($unread));
			self::assertStringContainsString(strlen($second) . ' bytes and 1 index segment', $unread['data after the end of the image']);
			self::assertSame(0, $lazy->clearPrivateData(TPrivacyCategory::Description));
			self::assertSame(1, $lazy->clearPrivateData(TPrivacyCategory::TrailingData));
			self::assertSame(bin2hex($this->minimalJpeg()), bin2hex($this->written($lazy)));
		} finally {
			TJPEG::setMaxFileSize(null);
		}
	}

	public function testAScrubThatWouldHoldMoreThanMayBeReadWholeIsRefusedWithTheIndexStillTrue()
	{
		// Each further image a scrub cleans is held as bytes until the file is written.
		// Beside a scan left in its source they count as bytes read whole.
		$image = fn (string $comment): string => $this->minimalJpeg($this->segment(0xE5, str_repeat('v', 1500)) . $this->segment(0xFE, $comment));
		$others = [$image('one'), $image('two'), $image('three')];
		$index = static fn (string $table): string => "MPF\0II*\0" . pack('V', 8) . pack('v', 3)
			. pack('vvV', 0xB000, 7, 4) . '0100' . pack('vvVV', 0xB001, 4, 1, 4) . pack('vvVV', 0xB002, 7, 64, 50) . pack('V', 0) . $table;
		$first = strlen($this->minimalJpeg($this->segment(0xE2, $index(str_repeat("\0", 64)))));
		$table = pack('V3v2', 0x20030000, $first, 0, 0, 0);
		foreach ($others as $number => $other) {
			$table .= pack('V3v2', 0x020002, strlen($other), $first - 10 + $number * strlen($others[0]), 0, 0);
		}
		$file = $this->minimalJpeg($this->segment(0xE2, $index($table))) . implode('', $others);
		TJPEG::setMaxFileSize(4000);
		try {
			$lazy = TJPEG::fromStreamLazy(TStream::fromString($file));
			try {
				$lazy->clearPrivateData(TPrivacyCategory::Description);
				self::fail('three images of 1,500 bytes each were held under a ceiling of 4,000');
			} catch (\Prado\Exceptions\TIOException $e) {
				self::assertStringContainsString('read whole beside its picture data', $e->getMessage());
			}
			self::assertSame(bin2hex($file), bin2hex($this->written($lazy)), 'the images and their index are as they were');
		} finally {
			TJPEG::setMaxFileSize(null);
		}
		$lazy = TJPEG::fromStreamLazy(TStream::fromString($file));
		self::assertSame(3, $lazy->clearPrivateData(TPrivacyCategory::Description));
		self::assertSame(strlen($file) - 3 * 4 - strlen('onetwothree'), strlen($this->written($lazy)));
	}

	public function testAScrubOfALazyFileStopsAtTheImageThatPassesTheCeilingAndChangesNothing()
	{
		// The cleaned images were gathered, all of them, before the ceiling was asked: a
		// file of fourteen images of two megabytes each ran a process of 32 MB out of memory
		// instead of being refused.  The ceiling is asked as each is held.  And the first
		// image was cleaned before the further ones, so a refusal left it changed.
		$image = fn (string $comment): string => $this->minimalJpeg($this->segment(0xE5, str_repeat('v', 1500)) . $this->segment(0xFE, $comment));
		$others = [$image('one'), $image('two'), $image('three'), $image('four')];
		$index = static fn (string $table): string => "MPF\0II*\0" . pack('V', 8) . pack('v', 3)
			. pack('vvV', 0xB000, 7, 4) . '0100' . pack('vvVV', 0xB001, 4, 1, 5) . pack('vvVV', 0xB002, 7, 80, 50) . pack('V', 0) . $table;
		$comment = $this->segment(0xFE, 'SECRET-first');
		$make = function (string $scan) use ($comment, $index, $others): string {
			$jpeg = fn (string $table): string => "\xFF\xD8" . $comment . $this->segment(0xE2, $index($table)) . self::SOF . self::SOS . $scan . "\xFF\xD9";
			$first = strlen($jpeg(str_repeat("\0", 80)));
			$table = pack('V3v2', 0x20030000, $first, 0, 0, 0);
			$at = $first - 10 - strlen($comment);
			foreach ($others as $other) {
				$table .= pack('V3v2', 0x020002, strlen($other), $at, 0, 0);
				$at += strlen($other);
			}
			return $jpeg($table) . implode('', $others);
		};
		$file = $make('scandata');
		// A scan a cut has written into is held in part, which counts beside the images.
		$cut = $make('scandata' . $this->segment(0xDA, "\x01\x01\x00\x00\x3F\x00SECRET-tail") . 'more');
		TJPEG::setMaxFileSize(4000);
		try {
			$lazy = TJPEG::fromStreamLazy(TestIOHelper::dataResource($cut));
			$lazy->clearPrivateData(TPrivacyCategory::UnknownBlock);
			$cleaned = $lazy->clearPrivateData(TPrivacyCategory::Description);
			self::assertSame([5, 0], [$cleaned, substr_count($this->written($lazy), 'SECRET')]);
			$lazy = TReadCountingJpeg::fromStreamLazy(TestIOHelper::dataResource($file));
			$lazy->getUnreadData();
			$lazy->reads = 0;
			$refused = 'no';
			try {
				$lazy->clearPrivateData(TPrivacyCategory::Description);
			} catch (\Prado\Exceptions\TIOException $e) {
				$refused = 'refused';
			}
			self::assertSame(['refused', 3, 'SECRET-first', md5($file)], [$refused, $lazy->reads, $lazy->getComment(), md5($this->written($lazy))]);
		} finally {
			TJPEG::setMaxFileSize(null);
		}
	}

	public function testALazilyOpenedJpegGivesItsPictureWhereItMayBeReadWhole()
	{
		// getImage() decoded the bytes the file was read from, which a lazy read does not
		// hold: it answered false for every file opened that way.
		$bytes = $this->jpegBytes();
		$lazy = TJPEG::fromStreamLazy(TStream::fromString($bytes));
		TestGraphics::requireLibrary();
		$image = $lazy->getImage();
		self::assertNotFalse($image);
		self::assertSame([24, 16], [imagesx($image), imagesy($image)]);
	}
}

/** Counts the further images of a Multi-Picture file it reads. */
class TReadCountingJpeg extends TJPEG
{
	/** @var int The images read. */
	public int $reads = 0;

	protected function readMultiPictureImage(int $start, int $length): static
	{
		$this->reads++;
		return parent::readMultiPictureImage($start, $length);
	}
}
