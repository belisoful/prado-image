<?php

use Prado\Exceptions\TIOException;
use Prado\IO\Compression\TCCITTFaxCompressor;
use Prado\IO\Compression\TLZWCompressor;
use Prado\IO\Compression\TPackBitsCompressor;
use Prado\IO\Image\TImageFile;
use Prado\IO\Image\TImageGraphics;
use Prado\IO\Image\Meta\TEXIF;
use Prado\IO\Image\TIFF\TTIFFDataType;
use Prado\IO\Image\TIFF\TTIFFIfd;
use Prado\IO\Image\TIFF\TTIFFRaster;
use Prado\IO\Image\TTIFF;

/**
 * Exposes the protected reading of a floating-point raster's sample range, so that how
 * many pairs it makes can be counted: the decoder shows only the pixels they scale.
 */
class TTIFFRasterRangeProbe extends TTIFFRaster
{
	/**
	 * Reads the range each floating-point sample is scaled from.
	 * @param TTIFFIfd $ifd The image IFD.
	 * @param int $samples The samples per pixel.
	 * @return array<int, array{float, float}> The [low, high] pairs.
	 */
	public static function rangeOf(TTIFFIfd $ifd, int $samples): array
	{
		return static::sampleRange($ifd, $samples);
	}
}

class TTIFFRasterTest extends PHPUnit\Framework\TestCase
{
	protected function tearDown(): void
	{
		TImageGraphics::setMaxPixels(null);
		TImageFile::setMaxFileSize(null);
	}

	/**
	 * Builds a TIFF from explicit IFD tags and raster blocks.
	 * @param array $tags The tag id => [type, values] map.
	 * @param array $blocks The block payloads.
	 * @param int $offsetsTag The offsets tag (273 strips or 324 tiles).
	 * @param int $countsTag The matching byte-counts tag.
	 * @return string The TIFF bytes.
	 */
	private function tiffOf(array $tags, array $blocks, int $offsetsTag = 273, int $countsTag = 279): string
	{
		$exif = new TEXIF();
		$exif->setSignature('');
		$ifd = $exif->getIfd0();
		foreach ($tags as $id => [$type, $values]) {
			$ifd->setTagValues($id, $type, $values);
		}
		$offsets = $ifd->setTagValues($offsetsTag, TTIFFDataType::ULong, array_fill(0, count($blocks), 0));
		$ifd->setTagValues($countsTag, TTIFFDataType::ULong, array_map('strlen', $blocks));
		$offsets->setExternalData($blocks);
		return $exif->toBinary();
	}

	/**
	 * Returns the tags every raster needs, uncompressed and in one strip.
	 * @param int $width The image width.
	 * @param int $height The image height.
	 * @param int $photometric The photometric interpretation.
	 * @param array $bits The bits of each sample.
	 * @param int $samples The samples per pixel.
	 * @return array The tag id => [type, values] map.
	 */
	private function rasterTags(int $width, int $height, int $photometric, array $bits, int $samples): array
	{
		return [
			256 => [TTIFFDataType::ULong, [$width]],
			257 => [TTIFFDataType::ULong, [$height]],
			258 => [TTIFFDataType::UShort, $bits],
			259 => [TTIFFDataType::UShort, [1]],
			262 => [TTIFFDataType::UShort, [$photometric]],
			277 => [TTIFFDataType::ULong, [$samples]],
			278 => [TTIFFDataType::ULong, [$height]],
		];
	}

	/**
	 * Decodes a TIFF's raster with the decoder itself, which needs no graphics library.
	 * @param TTIFF $tiff The TIFF.
	 * @param bool $statedRange Whether floating-point samples are shown from the range the file states. Default false.
	 * @return ?string The RGB pixel bytes in hex, or null when the raster form is unsupported.
	 */
	private function rgbOf(TTIFF $tiff, bool $statedRange = false): ?string
	{
		$rgb = TTIFFRaster::toRgb($tiff->getEXIF()->getIfd0(), (int) $tiff->getWidth(), (int) $tiff->getHeight(), $tiff->getEXIF()->getTiff()->getIsBigEndian(), $statedRange);
		return $rgb === null ? null : bin2hex($rgb);
	}

	/**
	 * Opens a TIFF lazily from a stream of its own, which leaves its strips and tiles there.
	 * @param string $bytes The TIFF bytes.
	 * @param mixed &$stream The stream, for a test that closes it.
	 * @return TTIFF The lazily opened TIFF.
	 */
	private function lazily(string $bytes, mixed &$stream = null): TTIFF
	{
		$stream = fopen('php://temp', 'w+b');
		fwrite($stream, $bytes);
		return TTIFF::fromStreamLazy($stream);
	}

	private function colorImage(int $w = 40, int $h = 25): \GdImage
	{
		$im = imagecreatetruecolor($w, $h);
		for ($y = 0; $y < $h; $y++) {
			for ($x = 0; $x < $w; $x++) {
				imagesetpixel($im, $x, $y, (($x * 6) & 0xFF) << 16 | (($y * 9) & 0xFF) << 8 | (($x + $y) & 0xFF));
			}
		}
		return $im;
	}

	private function monoImage(int $w = 64, int $h = 16): \GdImage
	{
		$im = imagecreatetruecolor($w, $h);
		$white = imagecolorallocate($im, 255, 255, 255);
		imagefilledrectangle($im, 0, 0, $w - 1, $h - 1, imagecolorallocate($im, 0, 0, 0));
		imagefilledrectangle($im, 8, 2, 40, 11, $white);
		imagesetpixel($im, 63, 15, $white);
		return $im;
	}

	public function testRgbRoundTripPerCompression()
	{
		$source = $this->colorImage();
		$expected = TImageGraphics::rgbPixels($source);
		foreach ([TTIFF::CompressionNone, TTIFF::CompressionLzw, TTIFF::CompressionPackBits] as $compression) {
			$tiff = TTIFF::fromImage($source, $compression);
			self::assertSame(40, $tiff->getWidth(), "compression $compression");
			self::assertSame(25, $tiff->getHeight());
			self::assertSame($compression, $tiff->getEXIF()->getIfd0()->getTagValue(259));

			$reparsed = TTIFF::fromString($tiff->toBinary());
			$image = $reparsed->getImage();
			self::assertNotFalse($image, "compression $compression");
			self::assertSame(bin2hex($expected), bin2hex(TImageGraphics::rgbPixels($image)), "compression $compression");
		}
	}

	public function testBilevelRoundTripPerCompression()
	{
		$source = $this->monoImage();
		$expected = TImageGraphics::rgbPixels($source);
		foreach ([TTIFF::CompressionCcittRle, TTIFF::CompressionGroup3, TTIFF::CompressionGroup4] as $compression) {
			$tiff = TTIFF::fromImage($source, $compression);
			$reparsed = TTIFF::fromString($tiff->toBinary());
			self::assertSame(0, $reparsed->getEXIF()->getIfd0()->getTagValue(262));   // WhiteIsZero
			$image = $reparsed->getImage();
			self::assertNotFalse($image, "compression $compression");
			self::assertSame(bin2hex($expected), bin2hex(TImageGraphics::rgbPixels($image)), "compression $compression");
		}
	}

	public function testGroup4TiffIsCompactForText()
	{
		$source = $this->monoImage(400, 100);
		$g4 = TTIFF::fromImage($source, TTIFF::CompressionGroup4);
		$raw = TTIFF::fromImage($source, TTIFF::CompressionNone);
		self::assertLessThan(strlen($raw->toBinary()) / 4, strlen($g4->toBinary()));
	}

	public function testSetImageLeavesNothingOfTheRasterItReplaces()
	{
		// The fields that said how the old raster was stored were left in the file: the
		// new strips were read as its tiles, its planes, its floating-point samples, and
		// the tiles still held the old picture.
		$forms = [];
		$tags = $this->rasterTags(4, 4, TTIFFRaster::BlackIsZero, [8], 1);
		$tags[322] = [TTIFFDataType::ULong, [16]];
		$tags[323] = [TTIFFDataType::ULong, [16]];
		$forms['tiles'] = $this->tiffOf($tags, [str_repeat('OLD-TILE', 32)], 324, 325);
		$tags = $this->rasterTags(4, 4, TTIFFRaster::Rgb, [8, 8, 8], 3);
		$tags[284] = [TTIFFDataType::UShort, [2]];
		$forms['planes'] = $this->tiffOf($tags, [str_repeat("\x10", 16), str_repeat("\x20", 16), str_repeat("\x30", 16)]);
		$tags = $this->rasterTags(4, 4, TTIFFRaster::BlackIsZero, [32], 1);
		$tags[339] = [TTIFFDataType::UShort, [3]];
		$tags[340] = [TTIFFDataType::Float, [0.0]];
		$tags[341] = [TTIFFDataType::Float, [2.0]];
		$forms['floating point'] = $this->tiffOf($tags, [str_repeat(pack('g', 0.5), 16)]);
		$tags = $this->rasterTags(4, 4, TTIFFRaster::WhiteIsZero, [1], 1);
		$tags[266] = [TTIFFDataType::UShort, [2]];
		$forms['fill order'] = $this->tiffOf($tags, [str_repeat("\xF0", 4)]);
		$tags = $this->rasterTags(4, 4, TTIFFRaster::Palette, [8], 1);
		$tags[320] = [TTIFFDataType::UShort, array_fill(0, 768, 0xFFFF)];
		$forms['palette'] = $this->tiffOf($tags, [str_repeat("\x00", 16)]);
		$tags = $this->rasterTags(4, 4, TTIFFRaster::WhiteIsZero, [1], 1);
		$tags[259] = [TTIFFDataType::UShort, [TTIFF::CompressionGroup3]];
		$tags[292] = [TTIFFDataType::ULong, [1]];
		$twoD = (new TCCITTFaxCompressor(4, TCCITTFaxCompressor::Group3TwoD))->encode("\xC0\x60\x30\x10");
		$forms['fax options'] = $this->tiffOf($tags, [$twoD]);

		$color = $this->colorImage(6, 5);
		$mono = $this->monoImage(16, 8);
		$wrong = [];
		foreach ($forms as $form => $bytes) {
			self::assertNotNull($this->rgbOf(TTIFF::fromString($bytes)), "$form: the fixture is a picture");
			foreach ([[$color, TTIFF::CompressionLzw], [$color, TTIFF::CompressionNone], [$mono, TTIFF::CompressionGroup3]] as [$image, $compression]) {
				$tiff = TTIFF::fromString($bytes);
				$tiff->setImage($image, $compression);
				$written = $tiff->toBinary();
				$again = TTIFF::fromString($written);
				$left = array_intersect(array_keys($again->getEXIF()->getIfd0()->getTags()), TTIFF::RasterFormTags);
				if ($this->rgbOf($again) !== $this->rgbOf(TTIFF::fromImage($image, $compression)) || $left !== [] || str_contains($written, 'OLD-TILE')) {
					$wrong[] = "$form, compression $compression: fields " . implode(',', $left);
				}
			}
		}
		self::assertSame([], $wrong);
	}

	public function testReplacingTheExifKeepsWhatTheRasterIsReadWith()
	{
		// The options a fax-coded raster is decoded by were removed with the metadata, and
		// the picture then no longer decoded.
		$tags = $this->rasterTags(4, 4, TTIFFRaster::WhiteIsZero, [1], 1);
		$tags[259] = [TTIFFDataType::UShort, [TTIFF::CompressionGroup3]];
		$tags[292] = [TTIFFDataType::ULong, [1]];
		$tags[271] = [TTIFFDataType::Ascii, 'OldCam'];
		$bytes = $this->tiffOf($tags, [(new TCCITTFaxCompressor(4, TCCITTFaxCompressor::Group3TwoD))->encode("\xC0\x60\x30\x10")]);
		$picture = $this->rgbOf(TTIFF::fromString($bytes));
		self::assertNotNull($picture);

		$exif = new TEXIF();
		$exif->setValueByName('Make', 'NewCam');
		$exif->getIfd0()->setTagValues(292, TTIFFDataType::ULong, [0]);   // another file's options are not this raster's
		foreach ([[$exif, 'NewCam'], [null, null]] as [$given, $make]) {
			$tiff = TTIFF::fromString($bytes);
			$tiff->setEXIF($given);
			$again = TTIFF::fromString($tiff->toBinary());
			self::assertSame($picture, $this->rgbOf($again));
			self::assertSame([1], $again->getEXIF()->getIfd0()->getTag(292)->getValues());
			self::assertSame($make, $again->getEXIF()->getMake());
		}
	}

	public function testSetImageKeepsMetadata()
	{
		$tiff = TTIFF::fromImage($this->colorImage(), TTIFF::CompressionNone);
		$tiff->getEXIF()->setValueByName('Make', 'PradoCam');
		$tiff->setImage($this->monoImage(), TTIFF::CompressionGroup4);

		$reparsed = TTIFF::fromString($tiff->toBinary());
		self::assertSame('PradoCam', $reparsed->getEXIF()->getMake());
		self::assertSame(64, $reparsed->getWidth());
		self::assertSame(TTIFF::CompressionGroup4, $reparsed->getEXIF()->getIfd0()->getTagValue(259));
		self::assertNotFalse($reparsed->getImage());
	}

	public function testUnsupportedRasterReturnsFalse()
	{
		// Metadata-only TIFF: no strips at all.
		$exif = new Prado\IO\Image\Meta\TEXIF();
		$exif->setValueByName('Make', 'NoPixels');
		$exif->getIfd0()->setTagValues(TTIFF::WidthTag, Prado\IO\Image\TIFF\TTIFFDataType::ULong, [10]);
		$exif->getIfd0()->setTagValues(TTIFF::HeightTag, Prado\IO\Image\TIFF\TTIFFDataType::ULong, [10]);
		$tiff = TTIFF::fromString($exif->getTiff()->toBinary());
		self::assertFalse($tiff->getImage());
	}

	public function testDecodingARasterOverThePixelCeilingIsRefused()
	{
		// The file is a few hundred bytes and claims 50000 by 50000.  The decoder sizes
		// its buffers from those tags, so the claim is refused before anything is allocated.
		$image = imagecreatetruecolor(4, 4);
		$tiff = TTIFF::fromString(TTIFF::fromImage($image, TTIFF::CompressionNone)->toBinary());
		$ifd = $tiff->getEXIF()->getIfd0();
		$ifd->setTagValues(256, TTIFFDataType::ULong, [50000]);
		$ifd->setTagValues(257, TTIFFDataType::ULong, [50000]);
		$claimed = TTIFF::fromString($tiff->toBinary());
		self::assertSame(50000, $claimed->getWidth());
		try {
			$claimed->getImage();
			self::fail('a raster over the ceiling must be refused');
		} catch (TIOException $e) {
			self::assertSame('imagegraphics_raster_too_large', $e->getErrorCode());
		}

		// The ceiling is the caller's to move: an honest raster decodes at or under it.
		$honest = TTIFF::fromImage($image, TTIFF::CompressionNone);
		try {
			TImageGraphics::setMaxPixels(15);
			try {
				$honest->getImage();
				self::fail('a 4x4 raster is over a ceiling of 15 pixels');
			} catch (TIOException) {
			}
			TImageGraphics::setMaxPixels(16);
			self::assertNotFalse($honest->getImage());
		} finally {
			TImageGraphics::setMaxPixels(null);
		}
	}

	public function testSamplesAreAskedOfTheCeilingBeforeAnythingIsSizedFromThem()
	{
		// A floating-point raster of one pixel that states 2^31-1 samples: 138 bytes on
		// disk.  A range was once made for every stated sample before the ceiling had been
		// asked, and that ended the process; the claim is now refused first.
		$float = [339 => [TTIFFDataType::UShort, [TTIFFRaster::FormatFloat]]];
		$tags = $float + $this->rasterTags(1, 1, TTIFFRaster::BlackIsZero, [32], 0x7FFFFFFF);
		$claimed = TTIFF::fromString($this->tiffOf($tags, [pack('G', 0.5)]));
		TImageGraphics::setMaxPixels(1 << 20);
		try {
			$this->rgbOf($claimed);
			self::fail('samples over the ceiling must be refused');
		} catch (TIOException $e) {
			self::assertStringContainsString('raster of ' . 4 * 0x7FFFFFFF . ' bytes a pixel exceeds the ceiling of ' . (1 << 20) . ' pixels', $e->getMessage());
		}

		// The same pixel stating one sample decodes.
		$tags = $float + $this->rasterTags(1, 1, TTIFFRaster::BlackIsZero, [32], 1);
		self::assertSame('808080', $this->rgbOf(TTIFF::fromString($this->tiffOf($tags, [pack('G', 0.5)]))));
	}

	public function testASampleRangeIsAsLongAsTheTagsThatStateIt()
	{
		// Three million samples a pixel is under the ceiling a process of 128 megabytes has,
		// since a pixel may have four bytes of samples for each pixel of the ceiling -- but
		// a range for every one of them was seven hundred megabytes of PHP arrays, from a
		// file of 150 bytes.  There is a pair for each value the range tags hold, the first
		// standing for the samples past them.
		$float = [339 => [TTIFFDataType::UShort, [TTIFFRaster::FormatFloat]]];
		$tags = $float + $this->rasterTags(1, 1, TTIFFRaster::BlackIsZero, [32], 3000000);
		$tiff = TTIFF::fromString($this->tiffOf($tags, [pack('G', 0.5)]));
		self::assertSame([[0.0, 1.0]], TTIFFRasterRangeProbe::rangeOf($tiff->getEXIF()->getIfd0(), 3000000));

		// The tags name two samples of three: the third is scaled as the first is.
		$tags = $float + $this->rasterTags(1, 1, TTIFFRaster::Rgb, [32, 32, 32], 3) + [
			340 => [TTIFFDataType::Double, [10.0, 0.0]],
			341 => [TTIFFDataType::Double, [20.0, 4.0]],
		];
		$tiff = TTIFF::fromString($this->tiffOf($tags, [pack('G*', 15.0, 1.0, 20.0)]));
		self::assertSame([[10.0, 20.0], [0.0, 4.0]], TTIFFRasterRangeProbe::rangeOf($tiff->getEXIF()->getIfd0(), 3));
		self::assertSame('8040ff', $this->rgbOf($tiff, true));

		// And tags that name more samples than the pixel has are read no further than it.
		self::assertSame([[10.0, 20.0]], TTIFFRasterRangeProbe::rangeOf($tiff->getEXIF()->getIfd0(), 1));
	}

	public function testASeparatePlaneIsMadeForABlockAndNotForTheStatedCount()
	{
		// Separate planes, two million of them stated and one strip held.  A buffer was
		// once made for every stated plane; one is made for each plane a block supplies,
		// and the planes none supplies are the zeros the pixel starts as.
		TImageGraphics::setMaxPixels(1000000);
		$tags = $this->rasterTags(1, 1, TTIFFRaster::BlackIsZero, [8], 2000000);
		$tags[284] = [TTIFFDataType::UShort, [2]];
		$tiff = TTIFF::fromString($this->tiffOf($tags, ["\x80"]));
		$held = memory_get_usage();
		memory_reset_peak_usage();
		self::assertSame('808080', $this->rgbOf($tiff));
		self::assertLessThan(16 << 20, memory_get_peak_usage() - $held);

		// Planes of an honest picture are interleaved as before, a plane cut short being
		// black from where it ends and a plane with no strip black throughout.
		$tags = $this->rasterTags(2, 2, TTIFFRaster::Rgb, [8, 8, 8], 3);
		$tags[284] = [TTIFFDataType::UShort, [2]];
		$tiff = TTIFF::fromString($this->tiffOf($tags, ["\x11\x12\x13\x14", "\x21\x22"]));
		self::assertSame('112100' . '122200' . '130000' . '140000', $this->rgbOf($tiff));

		// One plane, and a strip that stops short of the picture: the rows it lacks are black.
		$tags = $this->rasterTags(1, 2, TTIFFRaster::BlackIsZero, [8], 1);
		self::assertSame('ffffff' . '000000', $this->rgbOf(TTIFF::fromString($this->tiffOf($tags, ["\xFF"]))));
		// A tiled picture with no tile at all is black.
		$tags = $this->rasterTags(2, 1, TTIFFRaster::BlackIsZero, [8], 1);
		$tags[322] = [TTIFFDataType::ULong, [1]];
		$tags[323] = [TTIFFDataType::ULong, [1]];
		self::assertSame(str_repeat('00', 6), $this->rgbOf(TTIFF::fromString($this->tiffOf($tags, [], 324, 325))));
	}

	/**
	 * Returns four rows of 64 pixels, each a run shifted one pixel right of the last,
	 * packed a bit a pixel.
	 * @return string The packed rows, eight bytes each.
	 */
	private function faxRows(): string
	{
		$bits = '';
		for ($y = 0; $y < 4; $y++) {
			$bits .= str_repeat('0', 8 + $y) . str_repeat('1', 24) . str_repeat('0', 32 - $y);
		}
		return implode('', array_map(static fn (string $byte): string => chr(bindec($byte)), str_split($bits, 8)));
	}

	public function testBlocksLeftInTheSourceOfALazilyOpenedFileAreDecoded()
	{
		// A file opened lazily leaves its strips and tiles in the source, and the decoder
		// was handed the ranges where it wanted strings: a TypeError.  Each form is decoded
		// from its source to the pixels the file read whole gives.
		$rgbRows = ["\x11\x22\x33\x44\x55\x66", "\x77\x88\x99\xAA\xBB\xCC"];
		$unit = "\xFF\xFF\x00\x00" . "\x80\x80";
		$forms = [];

		$tags = $this->rasterTags(2, 2, TTIFFRaster::Rgb, [8, 8, 8], 3);
		$tags[278] = [TTIFFDataType::ULong, [1]];
		$forms['uncompressed strips'] = $this->tiffOf($tags, $rgbRows);
		$tags[259] = [TTIFFDataType::UShort, [TTIFF::CompressionLzw]];
		$forms['LZW strips'] = $this->tiffOf($tags, array_map(static fn (string $row): string => TLZWCompressor::compress($row), $rgbRows));
		$tags[259] = [TTIFFDataType::UShort, [TTIFF::CompressionPackBits]];
		$forms['PackBits strips'] = $this->tiffOf($tags, array_map(static fn (string $row): string => TPackBitsCompressor::compress($row), $rgbRows));

		$tags = $this->rasterTags(2, 2, TTIFFRaster::Rgb, [8, 8, 8], 3);
		$tags[284] = [TTIFFDataType::UShort, [2]];
		$forms['separate planes'] = $this->tiffOf($tags, ["\x11\x12\x13\x14", "\x21\x22\x23\x24", "\x31\x32\x33\x34"]);

		$tags = $this->rasterTags(2, 2, TTIFFRaster::BlackIsZero, [8], 1);
		unset($tags[278]);
		$tags[322] = [TTIFFDataType::ULong, [1]];
		$tags[323] = [TTIFFDataType::ULong, [1]];
		$forms['tiles'] = $this->tiffOf($tags, ["\x10", "\x20", "\x30", "\x40"], 324, 325);

		$tags = $this->rasterTags(64, 4, TTIFFRaster::WhiteIsZero, [1], 1);
		$tags[259] = [TTIFFDataType::UShort, [TTIFF::CompressionGroup4]];
		$forms['Group 4 strip'] = $this->tiffOf($tags, [(new TCCITTFaxCompressor(64, TCCITTFaxCompressor::Group4))->encode($this->faxRows())]);

		$tags = $this->rasterTags(2, 2, TTIFFRaster::YCbCr, [8, 8, 8], 3);
		$tags[530] = [TTIFFDataType::UShort, [2, 2]];
		$forms['subsampled YCbCr'] = $this->tiffOf($tags, [$unit]);
		$tags[259] = [TTIFFDataType::UShort, [TTIFF::CompressionLzw]];
		$forms['subsampled YCbCr, LZW'] = $this->tiffOf($tags, [TLZWCompressor::compress($unit)]);

		foreach ($forms as $form => $bytes) {
			$expected = $this->rgbOf(TTIFF::fromString($bytes));
			self::assertNotNull($expected, $form);
			$lazy = $this->lazily($bytes);
			self::assertNotSame([], array_filter(
				$lazy->getEXIF()->getIfd0()->getTag($form === 'tiles' ? 324 : 273)->getExternalData(),
				static fn (mixed $block): bool => !is_string($block),
			), "$form: the blocks were left in the source");
			self::assertSame($expected, $this->rgbOf($lazy), $form);
		}

		// Through the container, where a graphics library is there to take the pixels.
		TestGraphics::requireLibrary();
		$lazy = $this->lazily($forms['LZW strips']);
		self::assertSame(bin2hex(implode('', $rgbRows)), bin2hex(TImageGraphics::rgbPixels($lazy->getImage())));
	}

	public function testABlockLeftInTheSourceIsReadOnlyWithinTheFileCeiling()
	{
		// The length of a strip is the file's word, and a strip is read whole to be decoded.
		// An uncompressed one is its rows and nothing else, so no more of it is read than
		// those: this one states a megabyte and the picture takes six bytes of it.
		$tags = $this->rasterTags(2, 1, TTIFFRaster::Rgb, [8, 8, 8], 3);
		$long = "\x11\x22\x33\x44\x55\x66" . str_repeat("\xEE", 1 << 20);
		$lazy = $this->lazily($this->tiffOf($tags, [$long]));
		TImageFile::setMaxFileSize(4096);
		$held = memory_get_usage();
		memory_reset_peak_usage();
		self::assertSame('112233445566', $this->rgbOf($lazy));
		self::assertLessThan(1 << 19, memory_get_peak_usage() - $held, 'the megabyte was never read');

		// The units of a subsampled picture likewise.
		$ycc = $this->rasterTags(2, 2, TTIFFRaster::YCbCr, [8, 8, 8], 3);
		$ycc[530] = [TTIFFDataType::UShort, [2, 2]];
		TImageFile::setMaxFileSize(null);
		$lazy = $this->lazily($this->tiffOf($ycc, ["\xFF\xFF\x00\x00\x80\x80" . str_repeat("\xEE", 1 << 20)]));
		TImageFile::setMaxFileSize(4096);
		self::assertSame('ffffff' . 'ffffff' . '000000' . '000000', $this->rgbOf($lazy));

		// A compressed strip has to be read whole, and one longer than may be held is refused
		// as the file would be, with the exception a refused file gives.
		foreach ([$tags, $ycc] as $form) {
			$form[259] = [TTIFFDataType::UShort, [TTIFF::CompressionLzw]];
			TImageFile::setMaxFileSize(null);
			$lazy = $this->lazily($this->tiffOf($form, [str_repeat("\x80", 8192)]));
			TImageFile::setMaxFileSize(4096);
			try {
				$this->rgbOf($lazy);
				self::fail('a strip longer than the file ceiling was read whole');
			} catch (TIOException $e) {
				self::assertStringContainsString('4096 bytes that may be read whole', $e->getMessage());
			}
			// The ceiling is the caller's to move.
			TImageFile::setMaxFileSize(8192);
			$this->rgbOf($lazy);
		}
	}

	public function testABlockThatCannotBeReadIsNeverATypeError()
	{
		// A source closed before the picture is asked for cannot supply its strips: that is
		// one of the exceptions a refused file gives, not an error of type.
		$tags = $this->rasterTags(2, 1, TTIFFRaster::Rgb, [8, 8, 8], 3);
		$bytes = $this->tiffOf($tags, ["\x11\x22\x33\x44\x55\x66"]);
		$stream = null;
		$lazy = $this->lazily($bytes, $stream);
		fclose($stream);
		try {
			$this->rgbOf($lazy);
			self::fail('strips were read from a closed source');
		} catch (TIOException $e) {
			self::assertSame('imagefile_stream_failed', $e->getErrorCode());
		}

		// A source cut short of the strips its directory names.
		$lazy = $this->lazily($bytes, $stream);
		ftruncate($stream, strlen($bytes) - 3);
		try {
			$this->rgbOf($lazy);
			self::fail('strips were read past the end of their source');
		} catch (TIOException $e) {
			self::assertSame('imagefile_stream_failed', $e->getErrorCode());
		}

		// A block a caller set that is neither bytes nor a range of a source is no picture.
		$tiff = TTIFF::fromString($bytes);
		$tiff->getEXIF()->getIfd0()->getTag(273)->setExternalData([123]);
		self::assertNull($this->rgbOf($tiff));
		$ycc = $this->rasterTags(2, 2, TTIFFRaster::YCbCr, [8, 8, 8], 3);
		$ycc[530] = [TTIFFDataType::UShort, [2, 2]];
		$tiff = TTIFF::fromString($this->tiffOf($ycc, ["\xFF\xFF\x00\x00\x80\x80"]));
		$tiff->getEXIF()->getIfd0()->getTag(273)->setExternalData([null]);
		self::assertNull($this->rgbOf($tiff));
	}

	public function testAFaxCodedRowCountsItsChangeListsAgainstThePixelCeiling()
	{
		// The fax codec decodes a row through the list of its changes of colour, beside the
		// list of the row above where the block has one: at a change a pixel, 32 bytes a
		// column for each list, where the ceiling allows a pixel 16.  So each column of a
		// row counts as two pixels more for a block of one row and four for a block of
		// several, and a row of 2,200,000 columns -- 1.2 megabytes on disk, under the
		// ceiling as a picture -- is refused before it is decoded.
		$fax = static fn (int $mode): TCCITTFaxCompressor => new TCCITTFaxCompressor(64, $mode);
		$rows = $this->faxRows();
		$expected = '';
		foreach (str_split(implode('', array_map(static fn (string $byte): string => sprintf('%08b', ord($byte)), str_split($rows))), 1) as $bit) {
			$expected .= $bit === '1' ? '000000' : 'ffffff';   // WhiteIsZero
		}

		// One strip of four rows: 256 pixels and 64 columns at four each.
		$tags = $this->rasterTags(64, 4, TTIFFRaster::WhiteIsZero, [1], 1);
		$tags[259] = [TTIFFDataType::UShort, [TTIFF::CompressionGroup4]];
		$tiff = TTIFF::fromString($this->tiffOf($tags, [$fax(TCCITTFaxCompressor::Group4)->encode($rows)]));
		TImageGraphics::setMaxPixels(256 + 64 * 4 - 1);
		try {
			$this->rgbOf($tiff);
			self::fail('rows over the ceiling were decoded');
		} catch (TIOException $e) {
			self::assertSame('A 64x4 fax-coded raster with rows of 64 columns exceeds the ceiling of 511 pixels, each column of a row counting as 4 more; raise it with TImageGraphics::setMaxPixels().', $e->getMessage());
		}
		TImageGraphics::setMaxPixels(256 + 64 * 4);
		self::assertSame($expected, $this->rgbOf($tiff));

		// A strip to a row: no row above is kept, so a column counts as two.
		$tags[259] = [TTIFFDataType::UShort, [TTIFF::CompressionCcittRle]];
		$tags[278] = [TTIFFDataType::ULong, [1]];
		$strips = array_map(static fn (string $row): string => $fax(TCCITTFaxCompressor::ModifiedHuffman)->encode($row), str_split($rows, 8));
		$tiff = TTIFF::fromString($this->tiffOf($tags, $strips));
		TImageGraphics::setMaxPixels(256 + 64 * 2 - 1);
		try {
			$this->rgbOf($tiff);
			self::fail('rows over the ceiling were decoded');
		} catch (TIOException $e) {
			self::assertStringContainsString('each column of a row counting as 2 more', $e->getMessage());
		}
		TImageGraphics::setMaxPixels(256 + 64 * 2);
		self::assertSame($expected, $this->rgbOf($tiff));
		// A strip that states no rows is one row, and one that states more than the picture
		// has is as many as the picture has.
		$tags[278] = [TTIFFDataType::ULong, [0]];
		self::assertSame(substr($expected, 0, 64 * 6), substr((string) $this->rgbOf(TTIFF::fromString($this->tiffOf($tags, $strips))), 0, 64 * 6));
		$tags = $this->rasterTags(64, 1, TTIFFRaster::WhiteIsZero, [1], 1);
		$tags[259] = [TTIFFDataType::UShort, [TTIFF::CompressionCcittRle]];
		$tags[278] = [TTIFFDataType::ULong, [1000]];
		TImageGraphics::setMaxPixels(64 + 64 * 2);
		self::assertSame(substr($expected, 0, 64 * 6), $this->rgbOf(TTIFF::fromString($this->tiffOf($tags, [$strips[0]]))));

		// Tiles are coded at their own width, which may be far more than the picture's.
		$wide = implode('', array_map(static fn (string $row): string => $row . str_repeat("\0", 8), str_split($rows, 8)));
		$tags = $this->rasterTags(64, 4, TTIFFRaster::WhiteIsZero, [1], 1);
		unset($tags[278]);
		$tags[259] = [TTIFFDataType::UShort, [TTIFF::CompressionGroup4]];
		$tags[322] = [TTIFFDataType::ULong, [128]];
		$tags[323] = [TTIFFDataType::ULong, [4]];
		$tiff = TTIFF::fromString($this->tiffOf($tags, [(new TCCITTFaxCompressor(128, TCCITTFaxCompressor::Group4))->encode($wide)], 324, 325));
		TImageGraphics::setMaxPixels(256 + 128 * 4 - 1);
		try {
			$this->rgbOf($tiff);
			self::fail('tile rows over the ceiling were decoded');
		} catch (TIOException $e) {
			self::assertStringContainsString('A 64x4 fax-coded raster with rows of 128 columns', $e->getMessage());
		}
		TImageGraphics::setMaxPixels(256 + 128 * 4);
		self::assertSame($expected, $this->rgbOf($tiff));
	}
}
