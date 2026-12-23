<?php

use Prado\Exceptions\TIOException;
use Prado\IO\Compression\TGIFLZWCompressor;
use Prado\IO\Image\GIF\TGIFExtension;
use Prado\IO\Image\GIF\TGIFFrame;
use Prado\IO\Image\Meta\TXMP;
use Prado\IO\Image\TGIF;
use Prado\IO\Image\TImageFile;
use Prado\IO\Image\TImageGraphics;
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
	/** @var string The memory limit the suite was started with. */
	private string $_memoryLimit = '';

	protected function setUp(): void
	{
		// The file ceiling follows the memory limit, so each test starts from none.
		$this->_memoryLimit = (string) ini_set('memory_limit', '-1');
	}

	protected function tearDown(): void
	{
		TImageFile::setMemoryBudget(null);
		TImageFile::setMaxFileSize(null);
		TImageFile::setMaxParts(null);
		ini_set('memory_limit', $this->_memoryLimit);
		TestIOHelper::removeTempFiles();
	}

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
				self::assertStringNotContainsString('marker', $e->getMessage(), $what);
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

	//
	// ─── The two readers read one format ─────────────────────────────────────
	//

	/**
	 * Returns an Image Descriptor and its data: a 4x4 image of two colors.
	 * @param string $after Bytes in the image data after its end code.
	 */
	private function craftedImage(string $after = ''): string
	{
		$data = TGIFLZWCompressor::compress(str_repeat("\x00\x01", 8), 2) . $after;
		$out = "\x2C" . pack('vvvv', 0, 0, 4, 4) . "\x00\x02";
		foreach (str_split($data, 255) as $block) {
			$out .= chr(strlen($block)) . $block;
		}
		return $out . "\x00";
	}

	/**
	 * Returns an XMP extension as the format writes it.
	 * @param string $packet The packet.
	 */
	private function rawPacket(string $packet): string
	{
		return "\x21\xFF\x0BXMP DataXMP" . $packet . TGIFExtension::MagicTrailer;
	}

	/**
	 * Reads a file both ways and says what each made of it: the bytes it is written back
	 * as, its frames and what is unread in it, or the refusal.
	 * @param string $bytes The file.
	 * @return array<string, array<int, mixed>> By reader.
	 */
	private function readBothWays(string $bytes): array
	{
		$say = static function (callable $read): array {
			try {
				[$gif, $out] = $read();
				return [$out, $gif->getFrameCount(), $gif->getUnreadData(), $gif->getXmpText(), $gif->validate()];
			} catch (\Throwable $e) {
				return [get_class($e), $e->getMessage()];
			}
		};
		$lazy = static function ($source): array {
			$gif = TGIF::fromStreamLazy($source);
			$target = TestIOHelper::memoryResource();
			$gif->streamTo($target);
			return [$gif, TestIOHelper::contents($target)];
		};
		return [
			'whole' => $say(static function () use ($bytes): array {
				$gif = TGIF::fromString($bytes);
				return [$gif, $gif->toBinary()];
			}),
			'lazily, from memory' => $say(static function () use ($bytes, $lazy): array {
				// A stream in memory refuses a seek past its end, where a file allows it.
				$source = TestIOHelper::memoryResource();
				fwrite($source, $bytes);
				return $lazy($source);
			}),
			'lazily, from a file' => $say(static fn (): array => $lazy(TestIOHelper::fileResource(TestIOHelper::tempFile($bytes)))),
		];
	}

	public function testEveryTruncationIsReadOrRefusedTheSameWayByBothReaders()
	{
		// One of everything the block walk knows: a loop count, a packet in sub-blocks and
		// one written raw, a control block with a comment between it and its image, a
		// local table, a control block no image follows, a plain text extension, an
		// extension that names no application, bytes after the picture and after the trailer.
		$bytes = $this->craftedHeader()
			. "\x21\xFF\x0BNETSCAPE2.0\x03\x01\x00\x00\x00"
			. "\x21\xFF\x0BXMP DataXMP\x05<a/>!\x00"
			. "\x21\xF9\x04\x00\x0A\x00\x00\x00" . "\x21\xFE\x04note\x00" . $this->rawPacket('<b/>') . $this->craftedImage()
			. "\x21\xF9\x06\x04\x14\x00\x07XY\x00"
			. "\x2C" . pack('vvvv', 1, 1, 2, 2) . chr(0x80 | 0x18) . "\x00\x00\x00\xFF\xFF\xFF" . "\x02\x02\x44\x01\x00"
			. "\x21\xF9\x04\x00\x1E\x00\x00\x00"
			. "\x21\x01\x0C" . str_repeat("\x00", 12) . "\x02hi\x00"
			. "\x21\xFF\x03abc\x00"
			. $this->craftedImage('!!')
			. "\x21\xF9\x04\x00\x28\x00\x00\x00"
			. "\x3B" . '!!';

		$whole = $this->readBothWays($bytes);
		self::assertSame($bytes, $whole['whole'][0], 'the file is written as it was read');
		self::assertSame(3, $whole['whole'][1]);
		self::assertSame($whole['whole'], $whole['lazily, from memory']);
		self::assertSame($whole['whole'], $whole['lazily, from a file']);

		// The 258 bytes of the raw packet's trailer are one thing to a reader, but for where
		// the walk through this packet lands in them: the file is cut after each of the
		// first three, about that place, at every sixteenth and after each of the last
		// three, and at every other byte it holds.
		$trailer = strpos($bytes, TGIFExtension::MagicTrailer);
		$lands = 1 + ord('<') - strlen('<b/>');
		$refused = 0;
		$cuts = 0;
		for ($length = 0; $length < strlen($bytes); $length++) {
			$into = $length - $trailer;
			if ($into >= 3 && $into <= 254 && abs($into - $lands) > 1 && $into % 16 !== 0) {
				continue;
			}
			$cuts++;
			$read = $this->readBothWays(substr($bytes, 0, $length));
			self::assertSame($read['whole'], $read['lazily, from memory'], "cut at {$length}");
			self::assertSame($read['whole'], $read['lazily, from a file'], "cut at {$length}");
			if (count($read['whole']) === 2) {
				self::assertSame(TIOException::class, $read['whole'][0], "cut at {$length}");
				$refused++;
			} else {
				self::assertSame(substr($bytes, 0, $length), $read['whole'][0], "cut at {$length}, the file is written as it was read");
			}
		}
		self::assertGreaterThan($cuts / 2, $refused);
		self::assertLessThan($cuts, $refused, 'a file that ends between two blocks lacks only its trailer');
	}

	public function testALazyReadCountsItsPartsAgainstTheWholeSourceAsTheWholeReadDoes()
	{
		// Twelve comments, the picture, and a long tail after the trailer.  The ceiling
		// allows a part more for every 256 bytes of the data.  Counted against the bytes
		// walked so far, the comments were over it lazily in a file that the reader of the
		// whole accepts for its length.
		TImageFile::setMaxParts(4);
		$blocks = $this->craftedHeader() . str_repeat("\x21\xFE\x01c\x00", 12) . $this->craftedImage() . "\x3B";
		$bytes = $blocks . str_repeat('t', 16384);
		$read = $this->readBothWays($bytes);
		self::assertSame($bytes, $read['whole'][0]);
		self::assertSame(1, $read['whole'][1]);
		self::assertSame($read['whole'], $read['lazily, from memory']);
		self::assertSame($read['whole'], $read['lazily, from a file']);

		// Without the tail the file is over the ceiling, and each says so in the same words.
		$read = $this->readBothWays($blocks);
		self::assertSame(TIOException::class, $read['whole'][0]);
		self::assertStringStartsWith('The data holds more than the 4 parts', $read['whole'][1]);
		self::assertSame($read['whole'], $read['lazily, from memory']);
		self::assertSame($read['whole'], $read['lazily, from a file']);
	}

	public function testALazyReadCountsTheSubBlocksOfAnExtensionAsItReadsThem()
	{
		// A comment of 16K one-byte sub-blocks.  Counted only once the whole chain was read,
		// it was read a sub-block at a time, two reads each, before the ceiling refused it:
		// it is refused well before its end, from a few reads of the source.  The pieces
		// are made smaller, for the file to be several of them and the test light.
		$reader = new class () extends TGIF {
			protected const ReadPiece = 0x1000;
		};
		TImageFile::setMaxParts(64);
		$bytes = $this->craftedHeader() . "\x21\xFE" . str_repeat("\x01c", 0x4000) . "\x00" . $this->craftedImage() . "\x3B";
		$counting = new class ($bytes) extends TestPsr7Stream {
			public int $reads = 0;

			public function read(int $length): string
			{
				$this->reads++;
				return parent::read($length);
			}
		};
		try {
			$reader::fromStreamLazy($counting);
			self::fail('the comment was taken whole');
		} catch (TIOException $e) {
			self::assertSame('imagefile_too_many_parts', $e->getErrorCode());
		}
		self::assertLessThan(strlen($bytes) / 2, $counting->tell());
		self::assertLessThan(strlen($bytes) / 1024, $counting->reads, 'read a piece at a time, not a sub-block at a time');
		$read = $this->readBothWays($bytes);
		self::assertSame($read['whole'], $read['lazily, from memory']);

		// A frame's data of one-byte sub-blocks is stepped over a piece at a time, and
		// written back as it was.
		TImageFile::setMaxParts(null);
		$frame = "\x2C" . pack('vvvv', 0, 0, 4, 4) . "\x00\x02" . str_repeat("\x01\x00", 0x4000) . "\x00";
		$bytes = $this->craftedHeader() . $frame . "\x21\xFE\x01c\x00" . $frame . "\x3B";
		$counting->reads = 0;
		$source = new (get_class($counting))($bytes);
		$gif = $reader::fromStreamLazy($source);
		self::assertLessThan(strlen($bytes) / 1024, $source->reads, 'read a piece at a time, not a sub-block at a time');
		self::assertSame([2, ['c']], [$gif->getFrameCount(), $gif->getComments()]);
		$target = TestIOHelper::memoryResource();
		$gif->streamTo($target);
		self::assertSame($bytes, TestIOHelper::contents($target));

		// A source that ends after a whole sub-block ends the chain unterminated, and one that
		// ends inside a sub-block ends it inside that sub-block.
		TImageFile::setMaxParts(null);
		$seen = [];
		foreach (["\x03abc", "\x05ab"] as $chain) {
			try {
				TGIF::fromStreamLazy(new TestPsr7Stream($this->craftedHeader() . "\x21\xFE" . $chain));
			} catch (\Exception $e) {
				$seen[] = $e->getMessage();
			}
		}
		self::assertSame(['GIF data is invalid: a data sub-block chain is unterminated.', 'GIF data is invalid: a data sub-block runs past the end of the data.'], $seen);
	}

	public function testALazyReadBeginsWhereItsReaderIsGivenTheSource()
	{
		// The public reader rewinds its source; a subclass that hands the walk a source
		// positioned at a GIF further in is read from there, and a marker that is none is
		// named by its place in the GIF, as the reader of the whole names it.
		$gif = $this->craftedHeader() . $this->craftedImage() . "\x3B";
		$source = TStream::fromString('sixteen bytes...' . $gif);
		$source->seek(16);
		$read = new TGIF();
		(fn () => $this->parseStream($source))->call($read);
		self::assertSame(1, $read->getFrameCount());
		self::assertSame(TGIF::fromString($gif)->getFrame(0)->getPixels(), $read->getFrame(0)->getPixels());
		$target = TestIOHelper::memoryResource();
		$read->streamTo($target);
		self::assertSame($gif, TestIOHelper::contents($target));

		$bad = $this->craftedHeader() . "\x99";
		$source = TStream::fromString('sixteen bytes...' . $bad);
		$source->seek(16);
		try {
			TGIF::fromString($bad);
			self::fail('a marker the format has none of is refused');
		} catch (TIOException $e) {
			$words = $e->getMessage();
		}
		self::assertStringContainsString('0x99 at offset 19', $words);
		self::expectException(TIOException::class);
		self::expectExceptionMessage($words);
		(fn () => $this->parseStream($source))->call(new TGIF());
	}

	public function testBothReadersRefuseAMalformedFileInTheSameWords()
	{
		$descriptor = "\x2C" . pack('vvvv', 0, 0, 4, 4);
		$cut = [
			'missing GIF87a or GIF89a signature' => 'GIF89a' . "\x04\x00",
			'the global color table runs past the end of the data' => substr($this->craftedHeader(), 0, 16),
			'an extension block is truncated' => $this->craftedHeader() . "\x21",
			'a data sub-block chain is unterminated' => $this->craftedHeader() . "\x21\xFE\x02ab",
			'a data sub-block runs past the end of the data' => $this->craftedHeader() . "\x21\xFE\x05ab",
			'a graphic control extension is too short' => $this->craftedHeader() . "\x21\xF9\x02ab\x00",
			'an image descriptor is truncated' => $this->craftedHeader() . "\x2C\x00\x00",
			'a local color table runs past the end of the data' => $this->craftedHeader() . $descriptor . chr(0x80) . "\x00",
			'the image data is missing its minimum code size' => $this->craftedHeader() . $descriptor . chr(0),
			'an image states an LZW minimum code size of 12, and the format has none under 2 or over 8' => $this->craftedHeader() . $descriptor . chr(0) . "\x0C\x00\x3B",
			'unexpected block marker 0x99 at offset 27' => $this->craftedHeader() . "\x21\xFE\x04note\x00" . "\x99",
		];
		foreach ($cut as $what => $bytes) {
			foreach ($this->readBothWays($bytes) as $reader => $read) {
				self::assertSame([TIOException::class, "GIF data is invalid: {$what}."], $read, "read {$reader}");
			}
		}
		// Image data cut short is told apart as it is in an extension: no end, or a
		// sub-block said to be longer than what is left -- which is never looked for by
		// seeking there, since a stream in memory refuses that seek and a file allows it.
		foreach (['a data sub-block chain is unterminated' => "\x02\x02XX", 'a data sub-block runs past the end of the data' => "\x02\xF0XX"] as $what => $data) {
			foreach ($this->readBothWays($this->craftedHeader() . $descriptor . chr(0) . $data) as $reader => $read) {
				self::assertSame([TIOException::class, "GIF data is invalid: {$what}."], $read, "read {$reader}");
			}
		}
	}

	public function testALazyReadTellsARawPacketFromOneInSubBlocksAsTheWholeReadDoes()
	{
		$long = '<x:long>' . str_repeat('l', 900) . '</x:long>';
		$short = '<x:short/>';
		$files = [
			// Two raw packets, the longer first and the shorter first: where the first one's
			// trailer lay was remembered and taken for the second's, which was cut by it.
			'long, then short' => $this->rawPacket($long) . $this->rawPacket($short),
			'short, then long' => $this->rawPacket($short) . $this->rawPacket($long),
			// A packet in sub-blocks, with no trailer anywhere: refused, "the XMP packet
			// has no trailer", by the lazy reader alone.
			'in sub-blocks' => "\x21\xFF\x0BXMP DataXMP" . chr(strlen($short)) . $short . "\x00",
			// In sub-blocks and then raw, with the picture between them.
			'in sub-blocks, then raw' => "\x21\xFF\x0BXMP DataXMP" . chr(strlen($short)) . $short . "\x00" . $this->craftedImage() . $this->rawPacket($long),
		];
		foreach ($files as $what => $blocks) {
			$bytes = $this->craftedHeader() . $blocks . $this->craftedImage() . "\x3B";
			$read = $this->readBothWays($bytes);
			self::assertSame($bytes, $read['whole'][0], $what);
			self::assertSame($read['whole'], $read['lazily, from memory'], $what);
			self::assertSame($read['whole'], $read['lazily, from a file'], $what);
			self::assertSame($what === 'long, then short' ? $long : $short, $read['whole'][3], $what);
		}
		self::assertSame(2, $this->readBothWays($this->craftedHeader() . $files['in sub-blocks, then raw'] . $this->craftedImage() . "\x3B")['whole'][1]);
	}

	public function testALazyReadCountsNoSubBlocksInARawPacket()
	{
		// The walk through a raw packet goes by its text, a line feed taking the ten after it:
		// counted as the sub-blocks they are not, a long packet of short lines was refused
		// lazily and read whole.  In sub-blocks, it is counted as any other chain is.
		TImageFile::setMaxParts(16);
		$packet = str_repeat("\n234567890-", 3000);
		$bytes = $this->craftedHeader() . $this->rawPacket($packet) . $this->craftedImage() . "\x3B";
		$read = $this->readBothWays($bytes);
		self::assertSame($packet, $read['whole'][3]);
		self::assertSame($read['whole'], $read['lazily, from memory']);
		self::assertSame($read['whole'], $read['lazily, from a file']);
		$chain = implode('', array_map(static fn (string $piece): string => chr(strlen($piece)) . $piece, str_split($packet, 10)));
		foreach (["\x21\xFF\x0BXMP DataXMP", "\x21\xFE", "\x21\xFF\x0BXMP DataXMQ"] as $opening) {
			$read = $this->readBothWays($this->craftedHeader() . $opening . $chain . "\x00" . $this->craftedImage() . "\x3B");
			self::assertStringStartsWith('The data holds more than the ', (string) $read['whole'][1]);
			self::assertSame($read['whole'], $read['lazily, from memory']);
		}
	}

	//
	// ─── The picture of a file opened lazily ────────────────────────────────
	//

	public function testALazilyOpenedGifDecodesAsOneReadWholeDoes()
	{
		mt_srand(20261201);
		$indexes = '';
		for ($i = 0; $i < 48 * 48; $i++) {
			$indexes .= chr(mt_rand(0, 1));
		}
		$data = TGIFLZWCompressor::compress($indexes, 2);
		$frame = "\x2C" . pack('vvvv', 0, 0, 48, 48) . "\x00\x02";
		foreach (str_split($data, 255) as $block) {
			$frame .= chr(strlen($block)) . $block;
		}
		$bytes = "GIF89a" . pack('vv', 48, 48) . chr(0x80) . "\x00\x00" . "\x00\x00\x00\xFF\xFF\xFF" . $frame . "\x00\x3B";

		$source = TestIOHelper::dataResource($bytes);
		$lazy = TGIF::fromStreamLazy($source);
		self::assertNotNull($lazy->getFrame(0)->getDeferredData());
		// The data was left in the source, and is read from it for the picture: a frame
		// of nothing but its first color is what decoding no data gave.
		self::assertSame($indexes, $lazy->getFrame(0)->getPixels());
		self::assertSame($bytes, $lazy->toBinary());

		// Past the file ceiling the data is not read whole, and the refusal says so: the
		// picture is not handed back as a blank one, nor as false.
		TImageFile::setMaxFileSize(200);
		try {
			$lazy->getFrame(0)->getPixels();
			self::fail('a frame longer than the file ceiling was decoded');
		} catch (TIOException $e) {
			self::assertStringContainsString('was opened lazily and left ' . (strlen($frame) - 11 + 1) . ' bytes of image data in its source', $e->getMessage());
		}
		try {
			$lazy->toBinary();
			self::fail('a file longer than the file ceiling was composed whole');
		} catch (TIOException $e) {
			self::assertStringContainsString('was opened lazily and left ' . (strlen($frame) - 11 + 1) . ' bytes in its source', $e->getMessage());
		}
		// It is still written, a piece at a time, and still read lazily where reading it
		// whole is refused.
		$target = TestIOHelper::memoryResource();
		self::assertSame(strlen($bytes), $lazy->streamTo($target));
		self::assertSame($bytes, TestIOHelper::contents($target));
		try {
			TGIF::fromString($bytes);
			self::fail('a file longer than the file ceiling was read whole');
		} catch (TIOException $e) {
			self::assertStringContainsString('ceiling', $e->getMessage());
		}
		self::assertSame(1, TGIF::fromStreamLazy($source)->getFrameCount());
		TImageFile::setMaxFileSize(null);

		// Rendered, it is the picture a whole read gives.
		TestGraphics::requireLibrary();
		$image = $lazy->getImage();
		$whole = TGIF::fromString($bytes)->getImage();
		self::assertSame(TImageGraphics::getSize($whole), TImageGraphics::getSize($image));
		self::assertSame(TImageGraphics::rgbPixels($whole), TImageGraphics::rgbPixels($image));
		fclose($source);
	}

	//
	// ─── A scrub of a file opened lazily ─────────────────────────────────────
	//

	public function testALazyScrubRemovesWhatFollowsThePictureWithoutReadingItIn()
	{
		$bytes = $this->craftedHeader()
			. "\x21\xFF\x16NETSCAPE2.0SECRET-name\x03\x01\x00\x00\x06SECRET\x00"
			. "\x21\xFF\x03abc\x06SECRET\x00"
			. "\x21\xF9\x06\x00\x0A\x00\x00XY\x00" . $this->craftedImage(str_repeat('SECRET', 100))
			. $this->craftedImage()
			. "\x21\xF9\x04\x00\x0A\x00\x00\x00"
			. "\x3B" . 'SECRET after the trailer';

		$whole = TGIF::fromString($bytes);
		$source = TestIOHelper::dataResource($bytes);
		$lazy = TGIF::fromStreamLazy($source);
		self::assertSame($whole->getUnreadData(), $lazy->getUnreadData());
		self::assertSame(
			['data after the trailer', 'application extensions of unknown purpose', 'graphic control extensions with no image', 'bytes after an application identity', 'loop extensions holding more than the loop', 'graphic control extensions longer than the format defines', 'bytes after the image data'],
			array_keys($lazy->getUnreadData())
		);

		self::assertSame($whole->clearPrivateData(), $lazy->clearPrivateData());
		self::assertNotNull($lazy->getFrame(0)->getDeferredData(), 'the picture is still in its source');
		$target = TestIOHelper::memoryResource();
		$lazy->streamTo($target);
		$out = TestIOHelper::contents($target);
		self::assertSame($whole->toBinary(), $out);
		self::assertSame(
			$this->craftedHeader() . "\x21\xFF\x0BNETSCAPE2.0\x03\x01\x00\x00\x00" . "\x21\xF9\x04\x00\x0A\x00\x00\x00" . $this->craftedImage() . $this->craftedImage() . "\x3B",
			$out
		);
		self::assertSame([], $lazy->getUnreadData());
		self::assertSame(0, $lazy->clearPrivateData());
		fclose($source);
	}

	public function testFramesHeldAndFramesLeftInTheSourceAreWrittenTogether()
	{
		$bytes = $this->craftedHeader() . "\x21\xF9\x04\x00\x0A\x00\x00\x00" . "\x21\xFE\x04note\x00" . $this->craftedImage() . "\x3B";
		$source = TestIOHelper::dataResource($bytes);
		$lazy = TGIF::fromStreamLazy($source);

		// A frame the caller adds is held, beside the one that is not.
		$frame = new TGIFFrame();
		$frame->setWidth(2);
		$frame->setHeight(1);
		$frame->setDelayTime(20);
		$frame->setPixels("\x00\x01");
		$lazy->addFrame($frame);
		$target = TestIOHelper::memoryResource();
		$written = $lazy->streamTo($target);
		$out = TestIOHelper::contents($target);
		self::assertSame(strlen($out), $written);
		self::assertSame(substr($bytes, 0, -1) . $frame->toBinary() . "\x3B", $out);
		self::assertSame($out, $lazy->toBinary());

		// A file read whole is streamed as it is composed.
		$target = TestIOHelper::memoryResource();
		TGIF::fromString($out)->streamTo($target);
		self::assertSame($out, TestIOHelper::contents($target));
		fclose($source);
	}
}
