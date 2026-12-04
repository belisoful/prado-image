<?php

use Prado\Exceptions\TInvalidDataTypeException;
use Prado\Exceptions\TInvalidDataValueException;
use Prado\IO\Compression\TCCITTFaxCompressor;
use Prado\IO\Compression\TGIFLZWCompressor;
use Prado\IO\Image\GIF\TGIFExtension;
use Prado\IO\Image\TGIF;
use Prado\IO\Image\TImageGraphics;
use Prado\IO\Image\TImageGraphicsGD;
use Prado\IO\Image\TImageGraphicsImagick;
use Prado\IO\Image\IImageGraphicsLibrary;
use Prado\IO\Image\TImageGraphicsMode;
use Prado\IO\Image\TJPEG;
use Prado\IO\Image\Meta\TJFXX;
use Prado\IO\Image\PNG\TAPNGFrame;
use Prado\IO\Image\TPNG;
use Prado\IO\Image\TWebP;

/**
 * What a setter is given it either writes or refuses, with one of the exceptions it
 * documents and before it changes anything.
 *
 * A list that was taken without a look at what it held was accepted, and the file then
 * could not be written: a PHP Error from `toBinary()`, long after the call that caused
 * it.  A number that is none, or that lies outside what a graphics library takes, ended
 * in a warning or an error of PHP's own, which is no exception a caller was told of.
 * Every test here runs with warnings, notices and deprecations thrown, as an application
 * whose error handler throws would see them.
 */
class TSetterArgumentsTest extends PHPUnit\Framework\TestCase
{
	protected function setUp(): void
	{
		set_error_handler(static function (int $level, string $message): bool {
			if ((error_reporting() & $level) === 0) {
				return false;
			}
			throw new \ErrorException($message, 0, $level);
		});
	}

	protected function tearDown(): void
	{
		restore_error_handler();
		TImageGraphics::setMaxDecodedPixels(null);
	}

	private static function jpeg(): string
	{
		return "\xFF\xD8\xFF\xDB" . pack('n', 67) . "\0" . str_repeat("\x01", 64)
			. "\xFF\xC0" . pack('nCnnC', 11, 8, 1, 1, 1) . "\x01\x11\x00"
			. "\xFF\xDA" . pack('nC', 8, 1) . "\x01\x00\x00\x3F\x00" . "\x00\xFF\xD9";
	}

	private static function gif(): string
	{
		return 'GIF89a' . pack('vvCCC', 1, 1, 0x80, 0, 0) . "\0\0\0\xFF\xFF\xFF"
			. "!\xF9\x04\x00\x05\x00\x00\x00" . ',' . pack('vvvvC', 0, 0, 1, 1, 0) . "\x02\x02\x44\x01\x00" . ';';
	}

	private static function picture(int $red = 200): \GdImage
	{
		$image = imagecreatetruecolor(8, 6);
		imagefilledrectangle($image, 0, 0, 7, 5, imagecolorallocate($image, $red, 40, 90));
		return $image;
	}

	/**
	 * Makes a call that is to be refused, and says what it was refused with.
	 * @param callable $call The call.
	 * @return string The class of what was thrown, or 'accepted'.
	 */
	private static function refusal(callable $call): string
	{
		try {
			$call();
		} catch (\Throwable $e) {
			return $e::class;
		}
		return 'accepted';
	}

	/** @return array<int, array<int, mixed>> Lists that hold what none of the setters can write. */
	private static function badLists(): array
	{
		return [['x'], [1, 2, 3], [null], [[1, 2]], [new \stdClass()], [1.5]];
	}

	public function testAListOfBoxesBlocksOrFramesIsRefusedForWhatItCannotWrite()
	{
		$jpeg = TJPEG::fromString(self::jpeg());
		$gif = TGIF::fromString(self::gif());
		$seen = [];
		foreach (self::badLists() as $list) {
			$seen[] = self::refusal(fn () => $jpeg->setJumbfBoxes($list));
			$seen[] = self::refusal(fn () => $gif->setBlocks($list));
		}
		self::assertSame([TInvalidDataTypeException::class], array_values(array_unique($seen)));
		// Nothing was changed by a call that was refused, and what is written is the file.
		self::assertSame(bin2hex(self::jpeg()), bin2hex($jpeg->toBinary()));
		self::assertSame(bin2hex(self::gif()), bin2hex($gif->toBinary()));

		// A list of what each takes is taken, whatever its keys.
		$blocks = $gif->getBlocks();
		$gif->setBlocks(['a' => $blocks[0]]);
		self::assertCount(1, $gif->getFrames());
		$jpeg->setJumbfBoxes([]);
		self::assertSame([], $jpeg->getJumbfBoxes());
	}

	public function testAListOfSubBlocksIsRefusedForWhatIsNotAStringOfBytes()
	{
		$frame = TGIF::fromString(self::gif())->getFrames()[0];
		$before = bin2hex($frame->toBinary());
		$extension = new TGIFExtension();
		$extension->setSubBlocks(['NETSCAPE2.0', "\x01\x00\x00"]);
		$seen = [];
		foreach ([[1, 2, 3], [null], [[1, 2]], [new \stdClass()], [1.5], [NAN]] as $list) {
			$seen[] = self::refusal(fn () => $extension->setSubBlocks($list));
			$seen[] = self::refusal(fn () => $frame->setDataSubBlocks($list));
			$seen[] = self::refusal(fn () => $frame->setGraphicControlSubBlocks($list));
		}
		self::assertSame([TInvalidDataTypeException::class], array_values(array_unique($seen)));
		self::assertSame(['NETSCAPE2.0', "\x01\x00\x00"], $extension->getSubBlocks());
		self::assertSame($before, bin2hex($frame->toBinary()));

		// Strings are taken as they always were, a long one written as the sub-blocks it takes.
		$frame->setDataSubBlocks(["\x44", '', "\x01"]);
		self::assertSame(["\x44", "\x01"], $frame->getDataSubBlocks());
		$extension->setSubBlocks([str_repeat('B', 300)]);
		self::assertSame("!\xFE\xFF" . str_repeat('B', 255) . "\x2D" . str_repeat('B', 45) . "\0", $extension->toBinary());
	}

	public function testAListOfAnimationFramesIsRefusedForWhatIsNotAFrame()
	{
		TestGraphics::requireGd();
		$png = TPNG::fromImage(self::picture());
		$before = bin2hex($png->toBinary());
		$seen = [];
		foreach (self::badLists() as $list) {
			$seen[] = self::refusal(fn () => $png->setApngFrames($list));
			$seen[] = self::refusal(fn () => TPNG::fromApngImages($list));
		}
		$seen[] = self::refusal(fn () => $png->setApngFrames([new TAPNGFrame(), 'x']));
		$seen[] = self::refusal(fn () => TPNG::fromApngImages([self::picture(), 'x']));
		self::assertSame([TInvalidDataTypeException::class], array_values(array_unique($seen)));
		self::assertSame($before, bin2hex($png->toBinary()));
		self::assertFalse($png->getIsAnimated());
	}

	public function testAFrameDelayIsAFiniteNumberHeldToWhatItsTwoBytesSay()
	{
		$frame = new TAPNGFrame();
		$frame->setDelaySeconds(0.25);
		$seen = [];
		foreach ([NAN, INF, -INF] as $delay) {
			$seen[] = self::refusal(fn () => $frame->setDelaySeconds($delay));
		}
		self::assertSame([TInvalidDataValueException::class], array_values(array_unique($seen)));
		self::assertSame([25, 100], [$frame->getDelayNum(), $frame->getDelayDen()]);

		// A delay past what the field holds is the longest it holds, and never one that
		// wrapped round to a short one; a delay below zero is none.
		$held = [];
		foreach ([-1.5, 0.0, 655.35, 655.36, 700.0, 1e30, -1e30] as $delay) {
			$frame->setDelaySeconds($delay);
			$held[] = $frame->getDelayNum();
		}
		self::assertSame([0, 0, 65535, 65535, 65535, 65535, 0], $held);
		self::assertSame(TAPNGFrame::MaxDelaySeconds, $frame->getDelaySeconds() + 655.35);
	}

	public function testAFrameWithADelayThatIsNoNumberIsNotAdded()
	{
		TestGraphics::requireGd();
		$png = TPNG::fromApngImages([self::picture(), self::picture(20)], 0.2);
		$before = bin2hex($png->toBinary());
		$seen = [];
		foreach ([NAN, INF, -INF] as $delay) {
			$seen[] = self::refusal(fn () => $png->addApngFrame(self::picture(90), $delay));
			$seen[] = self::refusal(fn () => TPNG::fromApngImages([self::picture()], $delay));
		}
		self::assertSame([TInvalidDataValueException::class], array_values(array_unique($seen)));
		self::assertSame($before, bin2hex($png->toBinary()));

		$png->addApngFrame(self::picture(90), 1e30);
		self::assertSame([3, 65535], [$png->getFrameCount(), $png->getApngFrames()[2]->getDelayNum()]);
	}

	/**
	 * Encodes a picture at qualities inside and outside the range, by one library.
	 * @param IImageGraphicsLibrary $library The library.
	 * @param \GdImage|\Imagick $image The picture.
	 * @return string[] What differs from the encoding at the nearer end of the range.
	 */
	private static function qualitiesOutOfRange(IImageGraphicsLibrary $library, \GdImage|\Imagick $image): array
	{
		$wrong = [];
		foreach ([IImageGraphicsLibrary::FormatJpeg, IImageGraphicsLibrary::FormatWebP, IImageGraphicsLibrary::FormatPng] as $format) {
			$lowest = $library->encode($image, $format, IImageGraphicsLibrary::MinQuality);
			$highest = $library->encode($image, $format, IImageGraphicsLibrary::MaxQuality);
			foreach ([-1 => $lowest, PHP_INT_MIN => $lowest, 101 => $highest, 255 => $highest, PHP_INT_MAX => $highest] as $quality => $expected) {
				if ($library->encode($image, $format, $quality) !== $expected) {
					$wrong[] = "$format at $quality";
				}
			}
		}
		return $wrong;
	}

	public function testAQualityOutsideItsRangeIsTakenAsTheNearerEndOfIt()
	{
		TestGraphics::requireGd();
		self::assertSame([], self::qualitiesOutOfRange(new TImageGraphicsGD(), self::picture()));

		// The containers and the thumbnail carrier hand the quality on as it was given.
		$jpeg = TJPEG::fromImage(self::picture(), 255);
		self::assertSame(bin2hex(TJPEG::fromImage(self::picture(), 100)->toBinary()), bin2hex($jpeg->toBinary()));
		$jpeg = TJPEG::fromImage(self::picture(), 0);
		$lowest = bin2hex($jpeg->toBinary());
		$jpeg->setImage(self::picture(), PHP_INT_MIN);
		self::assertSame($lowest, bin2hex($jpeg->toBinary()));
		self::assertSame(TImageGraphics::encodeJpeg(self::picture(), 100), TImageGraphics::encodeJpeg(self::picture(), 1000));
		$thumbnail = new TJFXX();
		self::assertTrue($thumbnail->setImage(self::picture(), TJFXX::JPEG_THUMB, 255));
		self::assertSame(TImageGraphics::encodeJpeg(self::picture(), 100), $thumbnail->getThumbnail());
	}

	public function testAWebPIsWrittenAtAQualityOutsideItsRangeAndFromAPaletteImage()
	{
		TestGraphics::requireGd();
		if (!TImageGraphics::supports(IImageGraphicsLibrary::CapabilityWebP, TImageGraphicsMode::GD)) {
			self::markTestSkipped('This build of GD does not write WebP.');
		}
		$webp = TWebP::fromImage(self::picture(), PHP_INT_MIN);
		self::assertSame(bin2hex(TWebP::fromImage(self::picture(), 0)->toBinary()), bin2hex($webp->toBinary()));
		$webp->setImage(self::picture(), PHP_INT_MAX);
		self::assertSame(bin2hex(TWebP::fromImage(self::picture(), 100)->toBinary()), bin2hex($webp->toBinary()));

		// GD writes WebP from full color alone: a palette image is written from a copy in
		// full color, its transparent color still transparent, and is left as it was.
		$palette = imagecreate(4, 2);
		$clear = imagecolorallocate($palette, 255, 0, 255);
		$blue = imagecolorallocate($palette, 0, 0, 255);
		imagecolortransparent($palette, $clear);
		imagefilledrectangle($palette, 2, 0, 3, 1, $blue);
		$decoded = imagecreatefromstring(TWebP::fromImage($palette, 100)->toBinary());
		self::assertFalse(imageistruecolor($palette));
		$left = imagecolorsforindex($decoded, imagecolorat($decoded, 0, 0));
		$right = imagecolorsforindex($decoded, imagecolorat($decoded, 3, 1));
		self::assertSame([127, 0], [$left['alpha'], $right['alpha']]);
		self::assertGreaterThan(200, $right['blue']);
	}

	public function testImageMagickTakesAQualityOutsideItsRangeAndRefusesAnObjectThatHoldsNoPicture()
	{
		if (!TImageGraphics::hasImagick()) {
			self::markTestSkipped('ext-imagick is not loaded.');
		}
		$library = new TImageGraphicsImagick();
		$image = new \Imagick();
		$image->newImage(8, 6, new \ImagickPixel('rgb(200,40,90)'));
		self::assertSame([], self::qualitiesOutOfRange($library, $image));

		// An object made with no picture in it: ImageMagick throws an exception of its own
		// when it is asked for a size or a pixel.
		$empty = new \Imagick();
		$seen = [
			self::refusal(fn () => TImageGraphics::getSize($empty)),
			self::refusal(fn () => TImageGraphics::rgbPixels($empty)),
			self::refusal(fn () => TImageGraphics::monoPixels($empty)),
			self::refusal(fn () => TImageGraphics::paletteQuantize($empty)),
			self::refusal(fn () => TGIF::fromImage($empty)),
			self::refusal(fn () => (new TJFXX())->setImage($empty)),
		];
		self::assertSame([TInvalidDataValueException::class], array_values(array_unique($seen)));
		// Encoding one is still a failure of the encoding, which a container reports as such.
		self::assertFalse(TImageGraphics::encode($empty));
	}

	public function testAPictureIsNotResampledToASizePastTheCeiling()
	{
		TestGraphics::requireGd();
		TImageGraphics::setMaxDecodedPixels(400);
		$made = [];
		foreach ([[21, 20], [PHP_INT_MAX, 1], [1, PHP_INT_MAX], [PHP_INT_MAX, PHP_INT_MAX], [0, PHP_INT_MAX]] as [$width, $height]) {
			$made[] = TImageGraphics::resampled(self::picture(), $width, $height);
		}
		self::assertSame([false], array_values(array_unique($made)));
		self::assertSame([20, 20], TImageGraphics::getSize(TImageGraphics::resampled(self::picture(), 20, 20)));
	}

	public function testAFaxRowIsNoWiderThanAPictureStates()
	{
		$seen = [];
		foreach ([0, -1, TCCITTFaxCompressor::MaxColumns + 1, PHP_INT_MAX - 8, PHP_INT_MAX] as $columns) {
			$seen[] = self::refusal(fn () => TCCITTFaxCompressor::decompress('x', $columns));
			$seen[] = self::refusal(fn () => TCCITTFaxCompressor::compress('x', $columns));
		}
		self::assertSame([TInvalidDataValueException::class], array_values(array_unique($seen)));
		self::assertSame(1 << 29, (new TCCITTFaxCompressor(TCCITTFaxCompressor::MaxColumns))->getRowBytes());
	}

	public function testLzwDataIsMeasuredFromStringsOfBytesAlone()
	{
		$data = TGIFLZWCompressor::compress("\0\1\0\1", 2);
		self::assertSame(TGIFLZWCompressor::measure($data, 2), TGIFLZWCompressor::measure(str_split($data), 2));
		$seen = [];
		foreach ([[1, 2, 3], [null], [[1, 2]], [1.5], [$data, new \stdClass()]] as $pieces) {
			$seen[] = self::refusal(fn () => TGIFLZWCompressor::measure($pieces, 2));
		}
		self::assertSame([TInvalidDataTypeException::class], array_values(array_unique($seen)));
	}
}
