<?php

use Prado\Exceptions\TInvalidDataValueException;
use Prado\Exceptions\TIOException;
use Prado\IO\Compression\TGIFLZWCompressor;
use Prado\IO\Image\GIF\TGIFExtension;
use Prado\IO\Image\GIF\TGIFFrame;
use Prado\IO\Image\TImageFile;
use Prado\IO\Image\TSourceRange;
use Prado\IO\TStream;

/**
 * Unit tests for what a {@see TGIFFrame} keeps of the bytes it was read from -- the bits
 * of its descriptor that say nothing, a graphic control in a form of its writer's own --
 * and for what it finds in its image data after the picture, held or left in its source.
 */
class TGIFFrameTest extends PHPUnit\Framework\TestCase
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
		ini_set('memory_limit', $this->_memoryLimit);
	}

	/**
	 * Builds a frame of four-color pixels, one row.
	 * @param string $pixels The palette indexes.
	 */
	private function frame(string $pixels): TGIFFrame
	{
		$frame = new TGIFFrame();
		$frame->setWidth(strlen($pixels));
		$frame->setHeight(1);
		$frame->setPixels($pixels, 2);
		return $frame;
	}

	/**
	 * Frames image data as a file holds it, the sub-blocks behind their lengths and the
	 * terminator after them, and returns a range over it in a stream of its own.
	 * @param array<int, string> $subBlocks The sub-blocks.
	 * @param string $before Bytes the stream holds ahead of the data.
	 */
	private function deferred(array $subBlocks, string $before = 'ahead of the data'): TSourceRange
	{
		$run = '';
		foreach ($subBlocks as $block) {
			$run .= chr(strlen($block)) . $block;
		}
		$run .= "\x00";
		return new TSourceRange(TStream::fromString($before . $run . 'after it'), strlen($before), strlen($run));
	}

	/**
	 * Encodes two-color pixels at a minimum code size of 1 with no code but the pixels'
	 * own, widening where a decoder of one of the two readings does.
	 * @param string $pixels The pixel indexes, each 0 or 1.
	 * @param bool $widensAtFirst Whether the width grows after the first code (giflib,
	 *   ImageIO) or once the first entry is added (GD, ImageMagick).
	 */
	private function sizeOneData(string $pixels, bool $widensAtFirst): string
	{
		$codes = [[2, 2]];
		$width = 2;
		$next = 4;
		foreach (str_split($pixels) as $count => $pixel) {
			$codes[] = [ord($pixel), $width];
			if ($count >= 1) {
				$next++;
			}
			if (($count >= 1 || $widensAtFirst) && $next >= (1 << $width)) {
				$width++;
			}
		}
		$codes[] = [3, $width];
		$bits = 0;
		$held = 0;
		$out = '';
		foreach ($codes as [$code, $size]) {
			$bits |= $code << $held;
			for ($held += $size; $held >= 8; $held -= 8) {
				$out .= chr($bits & 0xFF);
				$bits >>= 8;
			}
		}
		return $held > 0 ? $out . chr($bits & 0xFF) : $out;
	}

	//
	// ─── The descriptor ──────────────────────────────────────────────────────
	//

	public function testTheDescriptorBitsThatSayNothingAreWrittenAsRead()
	{
		$frame = $this->frame("\x00\x01");
		self::assertSame(0, $frame->getDescriptorSpare());
		self::assertSame(0x00, ord($frame->frameHeaderBytes()[9]));

		// The two reserved bits and the three that would size a table: nothing else.
		$frame->setDescriptorSpare(0x1F);
		self::assertSame(0x1F, $frame->getDescriptorSpare());
		self::assertSame(0x1F, ord($frame->frameHeaderBytes()[9]));

		// The interlace and sort flags are the frame's own, beside them.
		$frame->setSorted(true);
		self::assertSame(0x20 | 0x1F, ord($frame->frameHeaderBytes()[9]));
		$frame->setSorted(false);

		// With a table, its size is what the three bits say; the reserved two stay.
		$frame->setLocalColorTable(str_repeat("\x10\x20\x30", 4));
		self::assertSame(0x80 | 0x18 | 0x01, ord($frame->frameHeaderBytes()[9]));
		$frame->setLocalColorTable(null);
		self::assertSame(0x1F, ord($frame->frameHeaderBytes()[9]));
	}

	//
	// ─── The graphic control ─────────────────────────────────────────────────
	//

	public function testAGraphicControlIsReadFromItsSubBlocksAndWrittenBackInThem()
	{
		$frame = $this->frame("\x00");
		self::assertNull($frame->getGraphicControlSubBlocks());
		self::assertSame(0, $frame->getGraphicControlExcess());
		self::assertSame('', $frame->graphicControlBytes());

		// Six bytes where the format has four: restore-background, user input, a
		// transparent color, a delay of 300 and index 2, then two bytes of the writer's.
		$packed = (5 << 5) | (2 << 2) | 0x02 | 0x01;
		$frame->setGraphicControlSubBlocks([chr($packed) . pack('v', 300) . "\x02" . 'XY']);
		self::assertTrue($frame->getHasGraphicControl());
		self::assertSame(5, $frame->getGraphicControlReserved());
		self::assertSame(TGIFFrame::DisposalRestoreBackground, $frame->getDisposalMethod());
		self::assertTrue($frame->getUserInput());
		self::assertSame(300, $frame->getDelayTime());
		self::assertSame(2, $frame->getTransparentIndex());
		self::assertSame(2, $frame->getGraphicControlExcess());
		$asRead = "\x21\xf9\x06" . chr($packed) . pack('v', 300) . "\x02" . 'XY' . "\x00";
		self::assertSame($asRead, $frame->graphicControlBytes());
		self::assertSame($asRead, substr($frame->toBinary(), 0, 10));

		// A field that is changed is written where it belongs, the rest as it was.
		$frame->setDelayTime(7);
		self::assertSame("\x21\xf9\x06" . chr($packed) . pack('v', 7) . "\x02" . 'XY' . "\x00", $frame->graphicControlBytes());

		// The container writes the extension itself where others stand between it and the
		// image, and asks the frame for the rest.
		self::assertSame("\x2c", $frame->frameHeaderBytes(false)[0]);
		self::assertSame("\x2c", $frame->toParts(false)[0][0]);
		self::assertSame("\x21", $frame->toParts()[0][0]);

		// Null writes it the format's way: the fields stay, the bytes past them go.
		$frame->setGraphicControlSubBlocks(null);
		self::assertNull($frame->getGraphicControlSubBlocks());
		self::assertSame(0, $frame->getGraphicControlExcess());
		self::assertSame("\x21\xf9\x04" . chr($packed) . pack('v', 7) . "\x02" . "\x00", $frame->graphicControlBytes());
	}

	public function testAnIndexStatedWithNoTransparentColorIsKept()
	{
		$frame = $this->frame("\x00");
		// The transparent-color flag is clear and the index byte is 9 all the same.
		$frame->setGraphicControlSubBlocks(["\x04" . pack('v', 10) . "\x09"]);
		self::assertNull($frame->getTransparentIndex());
		self::assertSame(0, $frame->getGraphicControlExcess());
		self::assertSame("\x21\xf9\x04\x04" . pack('v', 10) . "\x09\x00", $frame->graphicControlBytes());

		// Once the frame has a transparent color, the byte is that color's.
		$frame->setTransparentIndex(3);
		self::assertSame("\x21\xf9\x04\x05" . pack('v', 10) . "\x03\x00", $frame->graphicControlBytes());
	}

	public function testAGraphicControlKeepsTheFramingItWasReadWith()
	{
		$frame = $this->frame("\x00");
		// Split two and two, with an empty block between that frames nothing and a block
		// longer than a sub-block may be.
		$long = str_repeat('z', 300);
		$frame->setGraphicControlSubBlocks(["\x00\x05", '', "\x00\x00", $long]);
		self::assertSame(["\x00\x05", "\x00\x00", substr($long, 0, 255), substr($long, 255)], $frame->getGraphicControlSubBlocks());
		self::assertSame(5, $frame->getDelayTime());
		self::assertSame(300, $frame->getGraphicControlExcess());
		self::assertSame(
			"\x21\xf9\x02\x00\x05\x02\x00\x00\xff" . substr($long, 0, 255) . chr(45) . substr($long, 255) . "\x00",
			$frame->graphicControlBytes()
		);

		// Dropping the extension drops its form and its place with it.
		$comment = TGIFExtension::comment('between the two');
		self::assertNull($frame->getGraphicControlAnchor());
		$frame->setGraphicControlAnchor($comment);
		self::assertSame($comment, $frame->getGraphicControlAnchor());
		$frame->setHasGraphicControl(false);
		self::assertNull($frame->getGraphicControlSubBlocks());
		self::assertNull($frame->getGraphicControlAnchor());
		self::assertSame('', $frame->graphicControlBytes());
		$frame->setHasGraphicControl(true);
		self::assertSame("\x21\xf9\x04\x00\x05\x00\x00\x00", $frame->graphicControlBytes());

		$frame->setGraphicControlAnchor($comment);
		$frame->setGraphicControlAnchor(null);
		self::assertNull($frame->getGraphicControlAnchor());
	}

	public function testAGraphicControlOfFewerThanFourBytesIsRefused()
	{
		$frame = $this->frame("\x00");
		try {
			$frame->setGraphicControlSubBlocks(["\x00\x05", "\x00"]);
			self::fail('three bytes were taken for a graphic control');
		} catch (TInvalidDataValueException $e) {
			self::assertSame('A GIF graphic control extension holds four bytes; 3 were given.', $e->getMessage());
		}
		self::assertFalse($frame->getHasGraphicControl(), 'the frame is as it was');
	}

	//
	// ─── The minimum code size ───────────────────────────────────────────────
	//

	public function testAMinimumCodeSizeOfOneIsKeptAndNoOtherOutsideTheFormat()
	{
		$frame = new TGIFFrame();
		$frame->setMinCodeSize(1);
		self::assertSame(1, $frame->getMinCodeSize());
		foreach ([0, 9, -1] as $size) {
			try {
				$frame->setMinCodeSize($size);
				self::fail("a minimum code size of {$size} was accepted");
			} catch (TInvalidDataValueException $e) {
				self::assertSame("GIF LZW minimum code size '{$size}' must be between 2 and 8, or the 1 some files state.", $e->getMessage());
			}
		}

		// Data of that size decodes as GD and ImageMagick read it.
		$frame->setWidth(4);
		$frame->setHeight(1);
		$frame->setLzwData($this->sizeOneData("\x00\x01\x01\x00", false));
		self::assertSame("\x00\x01\x01\x00", $frame->getPixels());
		// Pixels the caller sets are encoded at a size the format has.
		$frame->setPixels("\x01\x00\x00\x01");
		self::assertSame(2, $frame->getMinCodeSize(), 'the frame\'s own encoder never writes less than 2');
		self::assertSame("\x01\x00\x00\x01", $frame->getPixels());
	}

	//
	// ─── What lies after the picture ─────────────────────────────────────────
	//

	public function testBytesAfterTheEndCodeAreFoundAndRemoved()
	{
		$frame = $this->frame("\x00\x01\x02\x03\x03\x02\x01\x00");
		$data = $frame->getLzwData();
		self::assertSame(0, $frame->getDataExcess());
		self::assertSame(0, $frame->trimData());
		self::assertSame($data, $frame->getLzwData());

		// In the sub-block the picture ends in, and in sub-blocks of their own after it.
		$frame->setDataSubBlocks([$data . 'SECRET-1', 'SECRET-2', 'SECRET-3']);
		self::assertSame(24, $frame->getDataExcess());
		self::assertSame("\x00\x01\x02\x03\x03\x02\x01\x00", $frame->getPixels(), 'a decoder stops at the end code');
		self::assertSame(24, $frame->trimData());
		self::assertSame([$data], $frame->getDataSubBlocks());
		self::assertSame(0, $frame->getDataExcess());
		self::assertSame(0, $frame->trimData(), 'a second trim finds nothing');

		// The sub-blocks before the end keep their framing, and an end that falls between
		// two leaves nothing of the second.
		$frame->setDataSubBlocks([substr($data, 0, 2), substr($data, 2), 'SECRET']);
		self::assertSame(6, $frame->trimData());
		self::assertSame([substr($data, 0, 2), substr($data, 2)], $frame->getDataSubBlocks());
		self::assertSame("\x00\x01\x02\x03\x03\x02\x01\x00", $frame->getPixels());
	}

	public function testDataThatGoesOnPastThePixelsIsCutAndEnded()
	{
		// Sixteen pixels of data in a frame of four: a decoder stops at the fourth.
		$frame = $this->frame("\x00\x01\x02\x03");
		$sixteen = TGIFLZWCompressor::compress("\x00\x01\x02\x03\x03\x03\x03\x03\x02\x02\x02\x02\x01\x01\x01\x01", 2);
		$frame->setLzwData($sixteen);
		self::assertSame("\x00\x01\x02\x03", $frame->getPixels());
		$excess = $frame->getDataExcess();
		self::assertGreaterThan(0, $excess);
		self::assertSame($excess, $frame->trimData());
		self::assertLessThan(strlen($sixteen), strlen($frame->getLzwData()));
		self::assertSame("\x00\x01\x02\x03", $frame->getPixels());
		self::assertSame(TGIFLZWCompressor::compress("\x00\x01\x02\x03", 2), $frame->getLzwData(), 'ended as an encoder ends it');
		self::assertSame(0, $frame->getDataExcess());

		// The answer is for the frame as it is: a wider frame, a taller one, another code
		// size or other data each ask again.
		$frame->setLzwData($sixteen);
		self::assertGreaterThan(0, $frame->getDataExcess());
		$frame->setWidth(16);
		self::assertSame(0, $frame->getDataExcess());
		$frame->setWidth(2);
		$frame->setHeight(8);
		self::assertSame(0, $frame->getDataExcess());
		$frame->setHeight(1);
		self::assertGreaterThan(0, $frame->getDataExcess());
		$frame->setMinCodeSize(8);   // read as nine-bit codes, the same bytes are other codes
		[$keep, $end, $total] = TGIFLZWCompressor::measure($sixteen, 8, 2);
		self::assertNotSame($excess, $total - $keep - strlen($end));
		self::assertSame($total - $keep - strlen($end), $frame->getDataExcess());
	}

	public function testDataCutAtACodeThatIsNoneKeepsWhatDecodersShow()
	{
		// Clear, 0, then 7 where the dictionary extends to 5, and bytes after it.  GD reads
		// on past such a code and draws two pixels for it, so the picture is whole one code
		// later, and what follows that goes.
		$frame = $this->frame("\x00\x01\x00\x00");
		$frame->setDataSubBlocks(["\xc4\x03", 'SECRET']);
		self::assertTrue($frame->getIsMeasurable());
		self::assertSame(6, $frame->getDataExcess());
		self::assertSame(6, $frame->trimData());
		self::assertSame(["\xc4\x53"], $frame->getDataSubBlocks(), 'clear, 0, 7, 1 and the end');
		self::assertSame(0, $frame->getDataExcess());
		self::assertNull($frame->getUsedIndexes(), 'decoders do not agree on the pixels of that code');
		self::assertSame([0, 1], $frame->getUsedIndexes(true), 'the colors the codes name');

		// Where the codes run out before the pixels do, nothing is cut, and the frame says
		// that its data is not measured.
		$frame->setWidth(100);
		$data = ["\xc4\x01", "\0\0\0"];
		$frame->setDataSubBlocks($data);
		self::assertFalse($frame->getIsMeasurable());
		self::assertSame(0, $frame->getDataExcess());
		self::assertSame(0, $frame->trimData());
		self::assertSame($data, $frame->getDataSubBlocks());
		self::assertNull($frame->getUsedIndexes());

		// Once every pixel is drawn a decoder reads no more, and the same code ends the data.
		$frame->setDataSubBlocks(["\xc4\x01", 'SECRET']);
		$frame->setWidth(1);
		self::assertTrue($frame->getIsMeasurable());
		self::assertSame([0], $frame->getUsedIndexes());
		self::assertGreaterThan(0, $frame->getDataExcess());
		$frame->trimData();
		self::assertSame(TGIFLZWCompressor::compress("\x00", 2), $frame->getLzwData());
		self::assertSame("\x00", $frame->getPixels());

		// A frame of no data has nothing after its picture.
		$frame->setLzwData('');
		self::assertTrue($frame->getIsMeasurable());
		self::assertSame(0, $frame->getDataExcess());
		self::assertSame(0, $frame->trimData());
	}

	public function testAFrameHoldsTheColorsItIsDrawnInAsAByteEach()
	{
		// Every color of 256 in each frame: held as a list of numbers they were eight
		// kilobytes a frame, and a file of 2 MB ran a process of 128M out of memory.
		$indexes = implode('', array_map(chr(...), range(0, 255)));
		$frames = [];
		for ($i = 0; $i < 100; $i++) {
			$frames[$i] = new TGIFFrame();
			$frames[$i]->setWidth(256);
			$frames[$i]->setHeight(1);
			$frames[$i]->setPixels($indexes);
		}
		self::assertSame(range(0, 255), $frames[0]->getUsedIndexes());
		$before = memory_get_usage();
		foreach ($frames as $frame) {
			$frame->getUsedIndexes();
		}
		self::assertLessThan(100 * 1536, memory_get_usage() - $before);
	}

	public function testAPictureGivenToAFrameIsCheckedFirstAndLeavesItOpaque()
	{
		TestGraphics::requireGd();
		$frame = $this->frame("\x00\x01\x00\x00");
		$frame->setTransparentIndex(1);
		$frame->setDelayTime(12);
		$before = $frame->toBinary();
		foreach ([[3, 65536], [65536, 3]] as [$width, $height]) {
			try {
				$frame->setImage(imagecreate($width, $height));
				self::fail('a side past two bytes was taken');
			} catch (TInvalidDataValueException $e) {
				self::assertStringContainsString('65536', $e->getMessage());
			}
		}
		self::assertSame(bin2hex($before), bin2hex($frame->toBinary()), 'the frame is as it was');

		// Index 1 named a color of the picture before, and in the table of the new one it
		// would be whatever color came second.
		$image = imagecreatetruecolor(4, 2);
		imagefill($image, 0, 0, 0xCC0000);
		imagesetpixel($image, 1, 0, 0x00CC00);
		$frame->setImage($image);
		self::assertNull($frame->getTransparentIndex());
		self::assertSame(12, $frame->getDelayTime());
		self::assertSame("\x21\xf9\x04\x00" . pack('v', 12) . "\x00\x00", $frame->graphicControlBytes());
	}

	public function testTheIndexOfAControlThatNamesNoColorIsToldAndCleared()
	{
		$frame = $this->frame("\x00");
		self::assertSame(0, $frame->getSpareTransparentIndex());
		$frame->clearSpareTransparentIndex();
		// In one sub-block, in one of its own, and ahead of bytes past the definition.
		$seen = [];
		foreach ([["\x04\x0a\x00S"], ["\x04\x0a", "\x00", 'S'], ["\x04\x0a\x00", 'SECRET']] as $blocks) {
			$frame->setGraphicControlSubBlocks($blocks);
			$seen[] = $frame->getSpareTransparentIndex();
			$frame->clearSpareTransparentIndex();
			$seen[] = [$frame->getSpareTransparentIndex(), $frame->getGraphicControlSubBlocks()];
		}
		self::assertSame([
			ord('S'), [0, ["\x04\x0a\x00\x00"]],
			ord('S'), [0, ["\x04\x0a", "\x00", "\x00"]],
			ord('S'), [0, ["\x04\x0a\x00", "\x00ECRET"]],
		], $seen);

		// The bytes past the four go and the index stays, each being told of by itself.
		$frame->setGraphicControlSubBlocks(["\x04\x0a", "\x00SECRET"]);
		$frame->trimGraphicControl();
		self::assertSame([ord('S'), 0, ["\x04\x0a\x00S"]], [$frame->getSpareTransparentIndex(), $frame->getGraphicControlExcess(), $frame->getGraphicControlSubBlocks()]);
		$frame->trimGraphicControl();
		self::assertSame(["\x04\x0a\x00S"], $frame->getGraphicControlSubBlocks());

		// An index the control names is a color; made opaque, the frame writes none.
		$frame->setGraphicControlSubBlocks(["\x05\x0a\x00S"]);
		self::assertSame(0, $frame->getSpareTransparentIndex());
		$frame->setTransparentIndex(null);
		self::assertSame(0, $frame->getSpareTransparentIndex());
		self::assertSame("\x21\xf9\x04\x04\x0a\x00\x00\x00", $frame->graphicControlBytes());
	}

	public function testAnEndThatFillsASubBlockIsFramedAsTwo()
	{
		// Noise, so that the data is long, in sub-blocks of 255: for some width of frame
		// the picture is cut in the last byte of a full sub-block, and the end code after
		// that byte makes the sub-block longer than one may be.
		mt_srand(20261201);
		$indexes = '';
		for ($i = 0; $i < 600; $i++) {
			$indexes .= chr(mt_rand(0, 255));
		}
		$data = TGIFLZWCompressor::compress($indexes, 8);
		for ($pixels = 1, $last = 0; $last <= 255 && $pixels < 600; $pixels++) {
			[$keep, $end] = TGIFLZWCompressor::measure($data, 8, $pixels);
			$last = $keep % 255 + strlen($end);
		}
		self::assertGreaterThan(255, $last, 'no frame width put the end of the picture at the end of a sub-block');
		$pixels--;
		$frame = new TGIFFrame();
		$frame->setWidth($pixels);
		$frame->setHeight(1);
		$frame->setMinCodeSize(8);
		$frame->setLzwData($data);
		self::assertGreaterThan(0, $frame->trimData());
		$blocks = $frame->getDataSubBlocks();
		self::assertSame(intdiv($keep, 255) + 2, count($blocks));
		self::assertSame(255, strlen($blocks[count($blocks) - 2]));
		self::assertSame($last - 255, strlen($blocks[count($blocks) - 1]));
		self::assertSame(substr($indexes, 0, $pixels), $frame->getPixels());
		self::assertSame(0, $frame->getDataExcess());
	}

	public function testDataOfCodeSizeOneIsCutByTheReadingItWasWrittenFor()
	{
		$pixels = '';
		for ($i = 0; $i < 60; $i++) {
			$pixels .= chr((($i * 5) >> 1) & 1);
		}
		foreach ([false, true] as $widensAtFirst) {
			$data = $this->sizeOneData($pixels, $widensAtFirst);
			$frame = new TGIFFrame();
			$frame->setWidth(60);
			$frame->setHeight(1);
			$frame->setMinCodeSize(1);
			$frame->setLzwData($data . 'SECRET');
			self::assertSame(6, $frame->getDataExcess(), 'the end code is found by the reading that comes to it');
			self::assertSame(6, $frame->trimData());
			self::assertSame($data, $frame->getLzwData());
			self::assertSame(0, $frame->getDataExcess());
		}

		// Data neither reading comes to the end of is cut as the library decodes it: an
		// end code met before the pixels are all there (clear, end),
		$frame = new TGIFFrame();
		$frame->setWidth(60);
		$frame->setHeight(1);
		$frame->setMinCodeSize(1);
		$frame->setDataSubBlocks(["\x0e", 'SECRET']);
		self::assertSame(6, $frame->getDataExcess());
		self::assertSame(6, $frame->trimData());
		self::assertSame(["\x0e"], $frame->getDataSubBlocks());
		// and a code that is none by either (clear, 0, 1, then 7 at three bits by the one,
		// 5 by the other where 4 is the next): the data is cut where GD has drawn the frame.
		$frame->setWidth(5);
		$frame->setDataSubBlocks(["\xd2\x01", 'SECRET']);
		self::assertTrue($frame->getIsMeasurable());
		self::assertSame(6, $frame->getDataExcess());
		self::assertSame(6, $frame->trimData());
		self::assertSame(0, $frame->getDataExcess());
		self::assertSame("\xd2\x31", $frame->getLzwData(), 'clear, 0, 1, 7, 0 and the end');

		// A code that is none keeps a reading from being the one the data was written for,
		// though it comes to an end code with every pixel drawn: the first reading of these
		// bytes, whose second draws three pixels in index 1 and no code that is none,
		$frame->setWidth(3);
		$frame->setDataSubBlocks(["\xc6\x75", 'SECRET']);
		self::assertSame([1], $frame->getUsedIndexes());
		// and the second of these, which would end a byte later than the first.
		$frame->setWidth(8);
		$frame->setDataSubBlocks(["\x12SECRET"]);
		self::assertNull($frame->getUsedIndexes());
		self::assertSame(4, $frame->getDataExcess());
	}

	//
	// ─── Data left in its source ─────────────────────────────────────────────
	//

	public function testAFrameLeftInItsSourceIsReadFromItWhenThePictureIsAskedFor()
	{
		$pixels = "\x00\x01\x02\x03\x03\x02\x01\x00";
		$data = $this->frame($pixels)->getLzwData();
		$frame = new TGIFFrame();
		$frame->setWidth(8);
		$frame->setHeight(1);
		$frame->setMinCodeSize(2);
		$frame->setDeferredData($this->deferred([substr($data, 0, 3), substr($data, 3)]));

		self::assertNotNull($frame->getDeferredData());
		self::assertSame([substr($data, 0, 3), substr($data, 3)], $frame->getDataSubBlocks());
		self::assertSame($data, $frame->getLzwData());
		self::assertSame($pixels, $frame->getPixels());
		self::assertNotNull($frame->getDeferredData(), 'reading the data leaves it where it is');

		// Interlacing a frame re-orders the pixels it has, wherever they are held.
		$frame->setHeight(2);
		$frame->setWidth(4);
		$frame->setInterlaced(true);
		self::assertNull($frame->getDeferredData());
		self::assertSame($pixels, $frame->getPixels());
	}

	public function testDeferredDataIsGoneThroughAPieceAtATime()
	{
		mt_srand(20261201);
		$indexes = '';
		for ($i = 0; $i < 300; $i++) {
			$indexes .= chr(mt_rand(0, 255));
		}
		$data = TGIFLZWCompressor::compress($indexes, 8);
		// Sub-blocks of every length from 1 up, so their edges fall everywhere in a piece.
		$blocks = [];
		for ($at = 0, $size = 1; $at < strlen($data); $at += $size, $size = $size % 40 + 1) {
			$blocks[] = substr($data, $at, $size);
		}
		foreach ([1, 2, 7, 64, 0x10000] as $piece) {
			$frame = match ($piece) {
				1 => new class () extends TGIFFrame {
					protected const ReadPiece = 1;
				},
				2 => new class () extends TGIFFrame {
					protected const ReadPiece = 2;
				},
				7 => new class () extends TGIFFrame {
					protected const ReadPiece = 7;
				},
				64 => new class () extends TGIFFrame {
					protected const ReadPiece = 64;
				},
				default => new TGIFFrame(),
			};
			$frame->setWidth(300);
			$frame->setHeight(1);
			$frame->setMinCodeSize(8);
			$frame->setDeferredData($this->deferred([...$blocks, 'SECRET after the picture']));
			self::assertSame([...$blocks, 'SECRET after the picture'], $frame->getDataSubBlocks(), "pieces of {$piece}");
			self::assertSame($indexes, $frame->getPixels(), "pieces of {$piece}");
			self::assertSame(24, $frame->getDataExcess(), "pieces of {$piece}");
		}
	}

	public function testBytesAfterThePictureAreRemovedFromDataLeftInItsSource()
	{
		$pixels = "\x00\x01\x02\x03\x03\x02\x01\x00";
		$data = $this->frame($pixels)->getLzwData();

		// After the end code, in the sub-block it lies in and in one of its own.
		$frame = $this->frame($pixels);
		$frame->setDeferredData($this->deferred([substr($data, 0, 2), substr($data, 2) . 'SECRET-1', 'SECRET-2']));
		self::assertSame(16, $frame->getDataExcess());
		self::assertSame(16, $frame->trimData());
		$range = $frame->getDeferredData();
		self::assertNotNull($range, 'the data stays in its source');
		// The range is cut where the picture ends, and its last bytes written in place.
		self::assertSame(chr(2) . substr($data, 0, 2) . chr(strlen($data) - 2) . substr($data, 2) . "\x00", $range->read());
		self::assertSame([substr($data, 0, 2), substr($data, 2)], $frame->getDataSubBlocks());
		self::assertSame($pixels, $frame->getPixels());
		self::assertSame(0, $frame->getDataExcess());
		self::assertSame(0, $frame->trimData());

		// An end that falls between two sub-blocks leaves the terminator where the second began.
		$frame->setDeferredData($this->deferred([$data, 'SECRET']));
		self::assertSame(6, $frame->trimData());
		self::assertSame(chr(strlen($data)) . $data . "\x00", $frame->getDeferredData()->read());

		// Data that goes on past its pixels is given the end code it lacks.
		$four = $this->frame("\x00\x01\x02\x03");
		$sixteen = TGIFLZWCompressor::compress("\x00\x01\x02\x03\x03\x03\x03\x03\x02\x02\x02\x02\x01\x01\x01\x01", 2);
		$four->setDeferredData($this->deferred([$sixteen]));
		self::assertGreaterThan(0, $four->trimData());
		$ended = TGIFLZWCompressor::compress("\x00\x01\x02\x03", 2);
		self::assertSame(chr(strlen($ended)) . $ended . "\x00", $four->getDeferredData()->read());
		self::assertSame("\x00\x01\x02\x03", $four->getPixels());
	}

	public function testDeferredDataLongerThanTheFileCeilingIsNotReadWhole()
	{
		$pixels = "\x00\x01\x02\x03\x03\x02\x01\x00";
		$data = $this->frame($pixels)->getLzwData();
		$frame = $this->frame($pixels);
		$frame->setDeferredData($this->deferred([$data, str_repeat('x', 200)]));
		$length = $frame->getDeferredData()->getLength();

		TImageFile::setMaxFileSize($length - 1);
		foreach (['getDataSubBlocks', 'getLzwData', 'getPixels'] as $method) {
			try {
				$frame->$method();
				self::fail("{$method}() read data longer than the file ceiling");
			} catch (TIOException $e) {
				self::assertSame(
					sprintf('The GIF frame was opened lazily and left %d bytes of image data in its source, more than the %d that may be read whole; raise that ceiling with TImageFile::setMaxFileSize() or the memory budget.', $length, $length - 1),
					$e->getMessage()
				);
			}
		}
		// What follows the picture is found and removed all the same, the data not held.
		self::assertSame(200, $frame->getDataExcess());
		self::assertSame(200, $frame->trimData());

		// At the ceiling, and now under it, the data is read.
		TImageFile::setMaxFileSize($frame->getDeferredData()->getLength());
		self::assertSame($pixels, $frame->getPixels());
	}

	//
	// ─── Rendering ───────────────────────────────────────────────────────────
	//

	public function testAFrameOfNoPixelsIsRefusedAsDataIs()
	{
		$frame = new TGIFFrame();
		$frame->setWidth(4);
		try {
			$frame->getImage("\x00\x00\x00");
			self::fail('a frame of no height was rendered');
		} catch (TIOException $e) {
			self::assertSame('A GIF frame with no pixel dimensions cannot be rendered.', $e->getMessage());
		}
		$frame->setWidth(0);
		$frame->setHeight(4);
		self::expectException(TIOException::class);
		$frame->getImage("\x00\x00\x00");
	}
}
