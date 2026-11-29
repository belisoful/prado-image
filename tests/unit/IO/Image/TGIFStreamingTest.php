<?php

use Prado\IO\Image\GIF\TGIFExtension;
use Prado\IO\Image\GIF\TGIFFrame;
use Prado\IO\Image\Meta\TXMP;
use Prado\IO\Image\TGIF;
use Prado\IO\Stream\TNoSeekStream;
use Prado\IO\TStream;

/**
 * Unit tests for the streaming (lazy) GIF path: {@see TGIF::fromStreamLazy()} reads the
 * block structure but keeps each frame's LZW image-data run as a deferred range into the
 * source, and {@see TGIF::streamTo()} copies those runs straight through while rebuilding
 * the rest — a metadata edit rewrites the file without holding its pixels.
 */
class TGIFStreamingTest extends PHPUnit\Framework\TestCase
{
	private function gifBytes(int $w = 24, int $h = 16): string
	{
		$gd = imagecreatetruecolor($w, $h);
		for ($y = 0; $y < $h; $y++) {
			for ($x = 0; $x < $w; $x++) {
				imagesetpixel($gd, $x, $y, imagecolorallocate($gd, ($x * 11) & 255, ($y * 17) & 255, (($x + $y) * 7) & 255));
			}
		}
		ob_start();
		imagegif($gd);
		$bytes = (string) ob_get_clean();
		return $bytes;
	}

	/** A GIF carrying a comment, a NETSCAPE loop extension, and a raw XMP application block. */
	private function richGif(): string
	{
		$gif = TGIF::fromString($this->gifBytes());
		$gif->addComment('a streamed comment');
		$gif->setLoopCount(3);
		$xmp = TXMP::blank();
		$xmp->setProperty(TXMP::NS_DC, 'title', 'Streamed edit');
		$gif->setXMP($xmp);
		return (string) $gif->toBinary();
	}

	/** A 4x4 GIF header with a 2-colour global table. */
	private function craftedHeader(): string
	{
		return "GIF89a" . pack('v', 4) . pack('v', 4) . chr(0x80) . chr(0) . chr(0) . "\x00\x00\x00\xFF\xFF\xFF";
	}

	public function testStreamingRoundTripIsByteFaithful()
	{
		$bytes = $this->richGif();
		$gif = TGIF::fromStreamLazy(TStream::fromString($bytes));
		$target = TStream::fromMemory();
		$written = $gif->streamTo($target);
		$target->rewind();
		$out = $target->getContents();
		self::assertSame(strlen($out), $written);
		self::assertSame(bin2hex($bytes), bin2hex($out), 'A no-edit streamed rewrite is byte-identical.');
	}

	public function testAStreamedGifComposesByMaterializingItsDeferredPixels()
	{
		$bytes = $this->richGif();
		$gif = TGIF::fromStreamLazy(TStream::fromString($bytes));
		self::assertSame(bin2hex($bytes), bin2hex((string) $gif->toBinary()));
		self::assertNotEmpty($gif->getFrames()[0]->getDataSubBlocks());
	}

	public function testStreamingAMetadataEditKeepsThePixels()
	{
		$bytes = $this->gifBytes();
		$gif = TGIF::fromStreamLazy(TStream::fromString($bytes));
		self::assertSame([24, 16], [$gif->getWidth(), $gif->getHeight()]);

		$xmp = TXMP::blank();
		$xmp->setProperty(TXMP::NS_DC, 'title', 'Streamed edit');
		$gif->setXMP($xmp);

		$target = TStream::fromMemory();
		$gif->streamTo($target);
		$target->rewind();
		$round = TGIF::fromString($target->getContents());
		self::assertSame('Streamed edit', $round->getXMP()?->getLangAltValue(TXMP::NS_DC, 'title'));
		self::assertSame([24, 16], [$round->getWidth(), $round->getHeight()]);
	}

	public function testLazyParseHandlesLocalTablesGraphicControlEmptyExtensionsAndTrailingBytes()
	{
		$emptyComment = "\x21\xFE\x00";
		$gce = "\x21\xF9\x04\x00\x0A\x00\x00\x00";
		$frame = "\x2C" . pack('vvvv', 0, 0, 4, 4) . chr(0x80)
			. "\x00\x00\x00\xFF\xFF\xFF"
			. "\x02" . "\x02XX" . "\x00";
		$gif = $this->craftedHeader() . $emptyComment . $gce . $frame . "\x3B" . 'trailing';

		$lazy = TGIF::fromStreamLazy(TStream::fromString($gif));
		$target = TStream::fromMemory();
		$lazy->streamTo($target);
		$target->rewind();
		self::assertSame(bin2hex((string) TGIF::fromString($gif)->toBinary()), bin2hex($target->getContents()));
	}

	public function testALazyReadOfAGifWithNoTrailerEndsWhereTheFileDoes()
	{
		$gif = 'GIF89a' . pack('vv', 1, 1) . "\x00\x00\x00" . "\x21\xFE\x04keep\x00";
		$image = TGIF::fromStreamLazy(TStream::fromString($gif));
		self::assertSame(['keep'], $image->getComments());
		self::assertSame('', $image->getTrailingData());
	}

	public function testALazyReadOfAGifThatEndsInsideABlockFails()
	{
		// A reader that goes on with the bytes there were never learns the file has ended:
		// the search for an XMP packet's trailer read nothing, for ever, on 27 bytes.
		$descriptor = "\x2C" . pack('vvvv', 0, 0, 4, 4);
		$cut = [
			'a packet with no trailer' => "\x21\xFF\x0BXMP DataXMP<x/>",
			'an extension with no label' => "\x21",
			'an extension with no length' => "\x21\xFE",
			'a block shorter than its length' => "\x21\xFE\x05ab",
			'a chain with no end' => "\x21\xFE\x02ab",
			'an application identity cut short' => "\x21\xFF\x0BXMP",
			'an application chain with no end' => "\x21\xFF\x0BNETSCAPE2.0\x03\x01",
			'an image descriptor cut short' => "\x2C\x00\x00",
			'a local table cut short' => $descriptor . chr(0x80) . "\x00",
			'a frame with no code size' => $descriptor . chr(0),
			'frame data with no end' => $descriptor . chr(0) . "\x02\x02XX",
		];
		$gifs = array_map(fn (string $rest): string => $this->craftedHeader() . $rest, $cut);
		$gifs['a global table cut short'] = substr($this->craftedHeader(), 0, 16);
		foreach ($gifs as $what => $gif) {
			try {
				TGIF::fromStreamLazy(TStream::fromString($gif));
				self::fail($what . ' was read');
			} catch (\Prado\Exceptions\TIOException $e) {
				self::assertSame('gif_invalid', $e->getErrorCode(), $what);
				self::assertStringContainsString('ends inside a block', $e->getMessage(), $what);
			}
		}
	}

	public function testLazyParseRejectsAnUnexpectedBlockMarker()
	{
		$this->expectException(\Prado\Exceptions\TIOException::class);
		TGIF::fromStreamLazy(TStream::fromString($this->craftedHeader() . "\x99"));
	}

	public function testALazyReadFindsTheEndOfAPacketLongerThanOnePiece()
	{
		// The trailer of an XMP packet is looked for in what is read a piece at a time: a
		// packet longer than a piece ends in a later one, and here the trailer itself lies
		// across the end of the first.
		$piece = 0x10000;
		$build = function (int $length): string {
			$gif = TGIF::fromString($this->gifBytes());
			$xmp = TXMP::blank();
			$xmp->setProperty(TXMP::NS_PHOTOSHOP, 'Instructions', str_repeat('i', $length));
			$gif->setXMP($xmp);
			return (string) $gif->toBinary();
		};
		$trailerAt = static function (string $bytes): int {
			$start = strpos($bytes, 'XMP DataXMP') + 11;
			return strpos($bytes, TGIFExtension::MagicTrailer, $start) - $start;
		};
		$bytes = $build(1);
		$bytes = $build(1 + $piece - 100 - $trailerAt($bytes));
		self::assertSame($piece - 100, $trailerAt($bytes), 'the trailer begins in one piece and ends in the next');

		$gif = TGIF::fromStreamLazy(TStream::fromString($bytes));
		self::assertSame($piece - 100 - $trailerAt($build(1)) + 1, strlen((string) $gif->getXMP()?->getProperty(TXMP::NS_PHOTOSHOP, 'Instructions')));
		self::assertSame(bin2hex($bytes), bin2hex((string) $gif->toBinary()));
	}

	public function testFromStreamLazyRejectsANonSeekableStream()
	{
		$this->expectException(\Prado\Exceptions\TIOException::class);
		TGIF::fromStreamLazy(new TNoSeekStream(TStream::fromString($this->gifBytes())));
	}

	public function testFromStreamLazyRejectsBytesThatAreNotGif()
	{
		$this->expectException(\Prado\Exceptions\TIOException::class);
		TGIF::fromStreamLazy(TStream::fromString('this is not a GIF at all'));
	}

	public function testFromStreamLazyAcceptsAStreamResource()
	{
		$r = fopen('php://temp', 'r+b');
		fwrite($r, $this->gifBytes());
		rewind($r);
		self::assertInstanceOf(TGIF::class, TGIF::fromStreamLazy($r));
		fclose($r);
	}

	public function testFromStreamLazyRejectsANonStreamSource()
	{
		$this->expectException(\Prado\Exceptions\TInvalidDataTypeException::class);
		TGIF::fromStreamLazy(42);
	}

	public function testStreamToAcceptsAStreamResourceTarget()
	{
		$bytes = $this->gifBytes();
		$gif = TGIF::fromStreamLazy(TStream::fromString($bytes));
		$r = fopen('php://temp', 'r+b');
		$gif->streamTo($r);
		rewind($r);
		self::assertSame(bin2hex($bytes), bin2hex((string) stream_get_contents($r)));
		fclose($r);
	}

	public function testStreamToRejectsANonStreamTarget()
	{
		$gif = TGIF::fromStreamLazy(TStream::fromString($this->gifBytes()));
		$this->expectException(\Prado\Exceptions\TInvalidDataTypeException::class);
		$gif->streamTo('not a stream');
	}

	public function testCopyDeferredToRejectsALoadedFrame()
	{
		$frame = new TGIFFrame();
		$this->expectException(\RuntimeException::class);
		$frame->copyDeferredTo(TStream::fromMemory());
	}
}
