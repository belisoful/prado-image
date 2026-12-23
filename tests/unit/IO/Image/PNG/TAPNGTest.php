<?php

use Prado\Exceptions\TInvalidDataValueException;
use Prado\Exceptions\TIOException;
use Prado\IO\Image\PNG\TAPNGFrame;
use Prado\IO\Image\PNG\TPNGChunkType;
use Prado\IO\Image\TImageChunk;
use Prado\IO\Image\TImageGraphics;
use Prado\IO\Image\TPNG;

/**
 * Animated PNG (APNG): the acTL/fcTL/fdAT layer over the chunk model — authoring,
 * byte-faithful preservation, per-frame decode, and coexistence with metadata.
 */
class TAPNGTest extends PHPUnit\Framework\TestCase
{
	private function solid(int $r, int $g, int $b, int $w = 8, int $h = 6): \GdImage
	{
		$image = imagecreatetruecolor($w, $h);
		imagefilledrectangle($image, 0, 0, $w - 1, $h - 1, imagecolorallocate($image, $r, $g, $b));
		return $image;
	}

	private function animation(): TPNG
	{
		return TPNG::fromApngImages([$this->solid(200, 0, 0), $this->solid(0, 200, 0), $this->solid(0, 0, 200)], 0.2, 0);
	}

	public function testAuthorAndReadBack()
	{
		$apng = $this->animation();
		self::assertTrue($apng->getIsAnimated());
		self::assertSame(3, $apng->getFrameCount());
		self::assertSame(0, $apng->getPlayCount());
		self::assertSame([8, 6], [$apng->getWidth(), $apng->getHeight()]);

		// The acTL sits before IDAT, the default image's fcTL before IDAT, and each later
		// frame is an fcTL followed by fdAT.
		$types = array_map(fn (TImageChunk $c): string => $c->getType(), $apng->getChunks());
		self::assertSame(
			['IHDR', 'acTL', 'pHYs', 'fcTL', 'IDAT', 'fcTL', 'fdAT', 'fcTL', 'fdAT', 'IEND'],
			$types,
		);

		// A no-edit round trip is byte-faithful, and GD still reads the default image.
		$bytes = $apng->toBinary();
		self::assertSame(bin2hex($bytes), bin2hex(TPNG::fromString($bytes)->toBinary()));
		self::assertInstanceOf(\GdImage::class, @imagecreatefromstring($bytes));
	}

	public function testFramesReadWithGeometryAndDelay()
	{
		$frames = TPNG::fromString($this->animation()->toBinary())->getApngFrames();
		self::assertCount(3, $frames);

		self::assertTrue($frames[0]->getIsDefault());
		self::assertFalse($frames[1]->getIsDefault());
		foreach ($frames as $i => $frame) {
			self::assertSame([8, 6], [$frame->getWidth(), $frame->getHeight()], "frame $i size");
			self::assertEqualsWithDelta(0.2, $frame->getDelaySeconds(), 0.001, "frame $i delay");
			self::assertNotSame('', $frame->getData(), "frame $i data");
		}
	}

	public function testEachFrameDecodesToItsColor()
	{
		$apng = TPNG::fromString($this->animation()->toBinary());
		foreach ([0 => [200, 0, 0], 1 => [0, 200, 0], 2 => [0, 0, 200]] as $index => $expected) {
			$image = $apng->getApngFrameImage($index);
			self::assertInstanceOf(\GdImage::class, $image, "frame $index");
			self::assertSame([8, 6], TImageGraphics::getSize($image));
			$rgb = array_map('ord', str_split(substr(TImageGraphics::rgbPixels($image), 0, 3)));
			self::assertEqualsWithDelta($expected, $rgb, 4, "frame $index color");
		}
	}

	public function testGetApngFrameImageRejectsAnUnknownIndex()
	{
		self::expectException(TIOException::class);
		$this->animation()->getApngFrameImage(99);
	}

	public function testAFrameIsHeldOnceBesideTheFileWhileItIsDecoded()
	{
		// The data joined from the chunks of a frame stayed beside the picture made of it,
		// a third copy, while a graphics library decoded that.
		$apng = TMeasuredPng::fromString($this->animation()->toBinary());
		$long = 3000000;
		$apng->setChunks(array_map(static fn (TImageChunk $chunk): TImageChunk => $chunk->getType() === TPNGChunkType::FrameData ? new TImageChunk($chunk->getType(), $long + 4, 0, substr($chunk->getData(), 0, 4) . str_repeat("\1", $long)) : $chunk, $apng->getChunks()));
		$held = memory_get_usage();
		self::assertFalse($apng->getApngFrameImage(1));
		self::assertLessThan(1.5 * $long, TMeasuringGraphics::$held - $held);
		self::assertGreaterThan($long, TMeasuringGraphics::$held - $held);
	}

	public function testAPictureIsHeldOnceBesideTheFileWhileItIsDecoded()
	{
		// The bytes a file was read from stayed beside its chunks, which hold them all: with
		// the file composed for the graphics library, three copies while it decoded that.
		$long = 3000000;
		$bytes = $this->animation()->toBinary();
		$held = memory_get_usage();
		$png = TMeasuredPng::fromString(substr($bytes, 0, -12) . pack('N', $long) . 'IDAT' . str_repeat("\1", $long) . pack('N', 0) . substr($bytes, -12));
		self::assertFalse($png->getImage());
		self::assertLessThan(2.5 * $long, TMeasuringGraphics::$held - $held);
		self::assertGreaterThan(1.9 * $long, TMeasuringGraphics::$held - $held);

		// The length is what the file is reckoned with, as read and as it now is after a
		// picture or the frames were replaced.
		$png = TMeasuredPng::fromString($bytes);
		$lengths = [[strlen($bytes), $png->getHeldSize()]];
		$png->setApngFrames(array_slice($png->getApngFrames(), 0, 1));
		$lengths[] = [strlen($png->toBinary()), $png->getHeldSize()];
		$png->setChunk(new TImageChunk(TPNGChunkType::Gamma, 4, 0, pack('N', 45455)));
		$png->setImage($this->solid(1, 2, 3));
		$lengths[] = [strlen($png->toBinary()), $png->getHeldSize()];
		foreach ($lengths as [$length, $reckoned]) {
			self::assertSame($length, $reckoned);
		}
		self::assertCount(3, array_unique(array_column($lengths, 0)));
	}

	public function testSetPlayCountAndAddFrame()
	{
		$apng = TPNG::fromString($this->animation()->toBinary());
		$apng->setPlayCount(5);
		$apng->addApngFrame($this->solid(50, 50, 50), 0.1, TAPNGFrame::DisposeBackground, TAPNGFrame::BlendOver);

		$round = TPNG::fromString($apng->toBinary());
		self::assertSame(4, $round->getFrameCount());
		self::assertSame(5, $round->getPlayCount());

		$frames = $round->getApngFrames();
		$last = $frames[count($frames) - 1];
		self::assertEqualsWithDelta(0.1, $last->getDelaySeconds(), 0.001);
		self::assertSame(TAPNGFrame::DisposeBackground, $last->getDisposeOp());
		self::assertSame(TAPNGFrame::BlendOver, $last->getBlendOp());
	}

	public function testSequenceNumbersAreContiguousAcrossFcTlAndFdAt()
	{
		// The single ascending sequence number is what a decoder validates; a gap or a
		// repeat rejects the file.
		$sequences = [];
		foreach (TPNG::fromString($this->animation()->toBinary())->getChunks() as $chunk) {
			if (in_array($chunk->getType(), [TPNGChunkType::FrameControl, TPNGChunkType::FrameData], true)) {
				$sequences[] = unpack('N', substr($chunk->getData(), 0, 4))[1];
			}
		}
		self::assertSame(range(0, count($sequences) - 1), $sequences);
	}

	public function testMetadataCoexistsWithAnimation()
	{
		TestExtensions::requireZlib();
		$apng = TPNG::fromString($this->animation()->toBinary());
		$apng->setXmpText('<x:xmpmeta xmlns:x="adobe:ns:meta/"></x:xmpmeta>');
		$apng->setICCProfile(ICCProfileBuilder::sRgb());

		$round = TPNG::fromString($apng->toBinary());
		self::assertNotNull($round->getXmpText());
		self::assertSame(ICCProfileBuilder::sRgb(), $round->getICCProfile());
		self::assertTrue($round->getIsAnimated());
		self::assertSame(3, $round->getFrameCount());
		self::assertInstanceOf(\GdImage::class, @imagecreatefromstring($round->toBinary()));
	}

	public function testEditingFrameFieldsAndRebuilding()
	{
		$apng = TPNG::fromString($this->animation()->toBinary());
		$frames = $apng->getApngFrames();
		$frames[1]->setDelaySeconds(0.5);
		$frames[1]->setDisposeOp(TAPNGFrame::DisposePrevious);
		$apng->setApngFrames($frames, 2);

		$round = TPNG::fromString($apng->toBinary());
		self::assertSame(2, $round->getPlayCount());
		self::assertSame(3, $round->getFrameCount());
		$reFrames = $round->getApngFrames();
		self::assertEqualsWithDelta(0.5, $reFrames[1]->getDelaySeconds(), 0.001);
		self::assertSame(TAPNGFrame::DisposePrevious, $reFrames[1]->getDisposeOp());
	}

	public function testSetApngFramesRejectsAnEmptyList()
	{
		self::expectException(TIOException::class);
		$this->animation()->setApngFrames([]);
	}

	public function testFromApngImagesRejectsAnEmptyList()
	{
		self::expectException(TIOException::class);
		TPNG::fromApngImages([]);
	}

	public function testStillPngIsNotAnimated()
	{
		ob_start();
		imagepng($this->solid(1, 2, 3));
		$still = TPNG::fromString((string) ob_get_clean());
		self::assertFalse($still->getIsAnimated());
		self::assertSame(0, $still->getFrameCount());
		self::assertSame(0, $still->getPlayCount());
		self::assertSame([], $still->getApngFrames());
		$still->setPlayCount(4);   // a no-op on a still image
		self::assertSame(0, $still->getPlayCount());
	}

	public function testFramesWithOffsetsSetTheCanvas()
	{
		// A frame placed at an offset extends the canvas the header reports.
		$png = TPNG::fromImage($this->solid(10, 20, 30, 4, 4));
		$base = $png->getApngFrames();   // none yet
		self::assertSame([], $base);

		$a = new TAPNGFrame();
		$a->setWidth(10);
		$a->setHeight(6);
		$a->setData($this->frameData($this->solid(10, 20, 30, 10, 6)));
		$b = new TAPNGFrame();
		$b->setWidth(4);
		$b->setHeight(4);
		$b->setXOffset(6);
		$b->setYOffset(2);
		$b->setData($this->frameData($this->solid(30, 20, 10, 4, 4)));

		$png->setApngFrames([$a, $b], 0);
		self::assertSame(10, $png->getWidth());   // 6 + 4
		self::assertSame(6, $png->getHeight());   // 2 + 4
		$round = TPNG::fromString($png->toBinary());
		self::assertSame([6, 2], [$round->getApngFrames()[1]->getXOffset(), $round->getApngFrames()[1]->getYOffset()]);
	}

	public function testTheFirstFrameIsTheWholeCanvas()
	{
		// The first frame is the default image, whose data a decoder reads at the size of
		// the header: a later frame that reaches past it, or a first frame set off its
		// corner, would leave a file whose picture does not decode.
		$png = TPNG::fromImage($this->solid(10, 20, 30, 4, 4));
		$bytes = $png->toBinary();
		$frame = static function (int $width, int $height, int $x, int $y, string $data): TAPNGFrame {
			$frame = new TAPNGFrame();
			$frame->setWidth($width);
			$frame->setHeight($height);
			$frame->setXOffset($x);
			$frame->setYOffset($y);
			$frame->setData($data);
			return $frame;
		};
		$small = $this->frameData($this->solid(30, 20, 10, 4, 4));
		$refused = 0;
		foreach ([[$frame(4, 4, 0, 0, $small), $frame(4, 4, 6, 2, $small)], [$frame(4, 4, 1, 0, $small)]] as $frames) {
			try {
				$png->setApngFrames($frames, 0);
			} catch (TInvalidDataValueException) {
				$refused++;
			}
		}
		self::assertSame(2, $refused);
		self::assertSame($bytes, $png->toBinary(), 'nothing is changed');
		self::assertInstanceOf(\GdImage::class, $png->getImage());
	}

	/** A two-color palette image: blue on the left half, red (transparent) on the right. */
	private function paletted(int $w = 8, int $h = 6): \GdImage
	{
		$image = imagecreate($w, $h);
		$red = imagecolorallocate($image, 250, 40, 40);
		$blue = imagecolorallocate($image, 20, 30, 240);
		imagefilledrectangle($image, 0, 0, intdiv($w, 2) - 1, $h - 1, $blue);
		imagecolortransparent($image, $red);
		return $image;
	}

	public function testAPalettedFrameDecodesThroughThePaletteAndTransparencyChunks()
	{
		// A paletted APNG keeps its colors in PLTE/tRNS, which no frame carries: the
		// standalone PNG rebuilt for a frame has to bring them along or the indexes in the
		// frame data mean nothing.
		ob_start();
		imagepng($this->paletted());
		$png = TPNG::fromString((string) ob_get_clean());
		self::assertSame(
			['IHDR', 'PLTE', 'tRNS', 'pHYs', 'IDAT', 'IEND'],
			array_map(fn (TImageChunk $c): string => $c->getType(), $png->getChunks()),
		);

		$png->addApngFrame($this->paletted(), 0.2);
		$png->addApngFrame($this->paletted(), 0.2);
		self::assertSame(2, $png->getFrameCount());

		$image = $png->getApngFrameImage(1);
		self::assertInstanceOf(\GdImage::class, $image);
		self::assertSame([8, 6], TImageGraphics::getSize($image));
		$rgb = TImageGraphics::rgbPixels($image);
		self::assertSame([20, 30, 240], array_map('ord', str_split(substr($rgb, 0, 3))));
		self::assertSame([250, 40, 40], array_map('ord', str_split(substr($rgb, -3))));
	}

	public function testAFrameIsEncodedInTheFormOfTheFile()
	{
		// Every frame is decoded by the one header, palette and transparency of the file: a
		// frame of other colors was taken, and read as palette indexes, or without its alpha.
		ob_start();
		imagepng($this->paletted());
		$paletted = TPNG::fromString((string) ob_get_clean());
		$truecolor = TPNG::fromApngImages([$this->solid(1, 2, 3)], 0.1, 0);
		$alpha = $this->solid(1, 2, 3);
		imagesavealpha($alpha, true);
		imagealphablending($alpha, false);
		imagesetpixel($alpha, 0, 0, imagecolorallocatealpha($alpha, 1, 2, 3, 64));
		$refused = 0;
		foreach ([[$paletted, $this->solid(1, 2, 3)], [$truecolor, $this->paletted()], [$truecolor, $alpha]] as [$png, $image]) {
			$bytes = $png->toBinary();
			try {
				$png->addApngFrame($image, 0.1);
			} catch (TInvalidDataValueException) {
				$refused++;
			}
			self::assertSame($bytes, $png->toBinary(), 'nothing is changed');
		}
		self::assertSame(3, $refused);
		// One in the file's form is taken.
		$truecolor->addApngFrame($this->solid(4, 5, 6), 0.1);
		self::assertSame(2, $truecolor->getFrameCount());
		// The suggested palette and the transparent color of a truecolor file are not what
		// its frames' samples are decoded by, and a truecolor frame is taken beside either.
		foreach ([[TPNGChunkType::Palette, str_repeat("\1\2\3", 4)], [TPNGChunkType::Transparency, "\0\1\0\2\0\3"]] as [$type, $data]) {
			$file = TPNG::fromApngImages([$this->solid(1, 2, 3)], 0.1, 0);
			$file->addChunk(new TImageChunk($type, strlen($data), 0, $data));
			$file->addApngFrame($this->solid(4, 5, 6), 0.1);
			$read = TPNG::fromString($file->toBinary());
			self::assertSame(2, $read->getFrameCount());
			self::assertNotFalse($read->getApngFrameImage(1));
		}
		// What differs is said once, and a palette that is not the file's is said to be.
		try {
			$paletted->addApngFrame($this->solid(1, 2, 3), 0.1);
		} catch (TInvalidDataValueException $e) {
			self::assertStringContainsString("color type is 2, the animation's 3", $e->getMessage());
			self::assertStringNotContainsString('palette', strstr($e->getMessage(), 'Every', true));
		}
		$other = $this->paletted();
		imagecolorset($other, 1, 0, 0, 0);
		try {
			$paletted->addApngFrame($other, 0.1);
			self::fail('A frame of another palette was taken.');
		} catch (TInvalidDataValueException $e) {
			self::assertStringContainsString("palette is not the animation's", $e->getMessage());
		}
	}

	public function testFramesAreAppendedWhenTheEndMarkerIsMissing()
	{
		// The frame region belongs before IEND; with no IEND to sit before, it goes last
		// rather than being dropped.
		$png = TPNG::fromImage($this->solid(90, 90, 90, 4, 4));
		self::assertTrue($png->removeChunk(TPNGChunkType::End));

		$png->addApngFrame($this->solid(10, 190, 10, 4, 4), 0.1);
		$types = array_map(fn (TImageChunk $c): string => $c->getType(), $png->getChunks());
		self::assertSame('IDAT', end($types));
		self::assertNotContains(TPNGChunkType::End, $types);
		self::assertSame(1, $png->getFrameCount());
		self::assertSame(4, $png->getApngFrames()[0]->getWidth());
	}

	public function testFrameEncodingRefusesAnImageItsLibraryCannotWrite()
	{
		if (!extension_loaded('imagick')) {
			self::markTestSkipped('ext-imagick is not loaded.');
		}
		TestExtensions::requireZlib();
		// encodeFrameData turns an image into the IDAT payload a frame carries; when the
		// library cannot produce PNG bytes for it, the frame is refused rather than stored
		// empty.
		$png = new class () extends TPNG {
			public function frameData(\GdImage|\Imagick $image): string
			{
				return $this->encodeFrameData($image);
			}
		};
		// A GD image gives the whole zlib stream of its encoding — four filtered rows of
		// four RGB pixels, so a decoder reading the frame gets a complete image...
		$data = $png->frameData($this->solid(4, 5, 6, 4, 4));
		self::assertSame(4 * (1 + 4 * 3), strlen((string) @gzuncompress($data)));

		// ...and an image no PNG bytes can be had from is refused.
		self::expectException(TIOException::class);
		$png->frameData(new \Imagick());
	}

	private function frameData(\GdImage $image): string
	{
		ob_start();
		imagepng($image);
		$data = '';
		foreach (TPNG::fromString((string) ob_get_clean())->getChunks() as $chunk) {
			if ($chunk->getType() === 'IDAT') {
				$data .= $chunk->getData();
			}
		}
		return $data;
	}

	public function testFrameValueObjectAccessors()
	{
		$frame = new TAPNGFrame();
		$frame->setWidth(0);
		self::assertSame(0, $frame->getWidth());
		$frame->setHeight(12);
		$frame->setXOffset(3);
		$frame->setYOffset(4);
		$frame->setDelayNum(50);
		$frame->setDelayDen(0);                    // 0 denominator means hundredths
		self::assertSame(0.5, $frame->getDelaySeconds());
		$frame->setDelayDen(25);
		$frame->setDelayNum(5);
		self::assertEqualsWithDelta(0.2, $frame->getDelaySeconds(), 0.001);

		// The fcTL fields round-trip through loadFcTl (with a leading sequence number).
		$payload = pack('N', 7) . $frame->fcTlFields();
		self::assertSame(26, strlen($payload));
		$reloaded = (new TAPNGFrame())->loadFcTl($payload);
		self::assertSame(12, $reloaded->getHeight());
		self::assertSame([3, 4], [$reloaded->getXOffset(), $reloaded->getYOffset()]);
		self::assertSame(5, $reloaded->getDelayNum());
		self::assertSame(25, $reloaded->getDelayDen());

		// A short payload leaves the defaults.
		self::assertSame(0, (new TAPNGFrame())->loadFcTl('too short')->getWidth());
	}
}

/**
 * A graphics library that says what the process held when it was given a picture.
 */
class TMeasuringGraphics extends TImageGraphics
{
	/** @var int The bytes held. */
	public static int $held = 0;

	public static function decode(string $bytes, ?string $mode = null): false|\GdImage|\Imagick
	{
		self::$held = memory_get_usage();
		return false;
	}
}

/**
 * A PNG that hands its pictures to {@see TMeasuringGraphics}.
 */
class TMeasuredPng extends TPNG
{
	public const GraphicsClass = TMeasuringGraphics::class;

	public function getHeldSize(): int
	{
		return parent::getHeldSize();
	}
}
