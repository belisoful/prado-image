<?php

use Prado\IO\Image\Meta\TXMP;
use Prado\IO\Image\TJPEG;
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

		// A run of them is one part of the file, and counts as one: three bytes of fill and
		// of a marker with no length are otherwise a record each that nothing counts.
		$runs = "\xFF\xD8" . str_repeat("\xFF\xFF\x01", 40) . $scan;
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

	public function testALazyReadOfAJpegThatEndsInsideASegmentFails()
	{
		foreach (['its length' => "\xFF\xD8\xFF\xFE\x00", 'its payload' => "\xFF\xD8\xFF\xFE\x00\x07he"] as $what => $jpeg) {
			try {
				TJPEG::fromStreamLazy(TStream::fromString($jpeg));
				self::fail('a segment cut short in ' . $what . ' was read');
			} catch (\Prado\Exceptions\TIOException $e) {
				self::assertStringContainsString('ends inside a segment', $e->getMessage(), $what);
			}
		}
	}
}
