<?php

use Prado\IO\Image\TPhotoshopIRB;
use Prado\IO\Image\Meta\TEXIFAudio;
use Prado\IO\Image\Meta\TPIM;
use Prado\IO\Image\Meta\TPictureInfo;
use Prado\IO\Image\Meta\TJFIF;
use Prado\Exceptions\TIOException;
use Prado\IO\Image\TAVI;
use Prado\IO\Image\BMFF\TBMFFBox;
use Prado\IO\Image\TBMFF;
use Prado\IO\Compression\TCCITTFaxCompressor;
use Prado\IO\Compression\TGIFLZWCompressor;
use Prado\IO\Compression\TLZWCompressor;
use Prado\IO\Compression\TPackBitsCompressor;
use Prado\IO\Image\TGIF;
use Prado\IO\Image\ICC\TICCProfile;
use Prado\IO\Image\TImageFile;
use Prado\IO\Image\TImageGraphics;
use Prado\IO\Image\TJPEG;
use Prado\IO\Image\TJXL;
use Prado\IO\Image\Meta\TEXIF;
use Prado\IO\Image\Meta\TEXIFTags;
use Prado\IO\Image\Meta\TIPTC;
use Prado\IO\Image\Meta\TJFXX;
use Prado\IO\Image\Meta\JUMBF\TJUMBFBox;
use Prado\IO\Image\Meta\Makernote\TCanonMakernote;
use Prado\IO\Image\Meta\Makernote\TKonicaMinoltaMakernote;
use Prado\IO\Image\Meta\Makernote\TMakernote;
use Prado\IO\Image\Meta\TXMP;
use Prado\IO\Image\TPNG;
use Prado\IO\Image\TPrivacyCategory;
use Prado\IO\Image\TRIFF;
use Prado\IO\Image\TRIFFList;
use Prado\IO\Image\TIFF\TTIFFDataType;
use Prado\IO\Image\TIFF\TTIFFDocument;
use Prado\IO\Image\TIFF\TTIFFIfd;
use Prado\IO\Image\TIFF\TTIFFRaster;
use Prado\IO\Image\TIFF\TTIFFTag;
use Prado\IO\Image\TTIFF;
use Prado\IO\Image\TWebP;
use Prado\IO\TStream;

/**
 * Files made to cost far more than their size, and files that state one thing and hold
 * another.  Each is built here the way an attacker would build it — a few hundred bytes
 * that claim gigabytes, a thousand pointers at one value, a field stored in a type its tag
 * does not take — and must be read, refused or decoded for what it actually holds: with an
 * exception a caller can catch, in time and memory that follow the bytes of the file and
 * not what the file says about itself.
 *
 * The sizes are chosen so that the work a file used to cause would take minutes or exhaust
 * the memory limit, while the work it may cause takes no time to speak of; nothing here
 * measures a clock.
 */
class THostileInputTest extends PHPUnit\Framework\TestCase
{
	/** @var string The memory limit the suite runs under, which the tests here move. */
	private string $_memoryLimit;

	protected function setUp(): void
	{
		// The ceilings follow the memory limit, so each test starts from none.
		$this->_memoryLimit = (string) ini_set('memory_limit', '-1');
	}

	protected function tearDown(): void
	{
		TImageFile::setMemoryBudget(null);
		TImageFile::setMaxParts(null);
		TImageGraphics::setMaxPixels(null);
		ini_set('memory_limit', $this->_memoryLimit);
		restore_error_handler();
	}

	/**
	 * Turns every warning, notice and deprecation into an exception for the rest of the
	 * test, the way an application that runs PHP strictly does.
	 */
	private function failOnAnyWarning(): void
	{
		set_error_handler(static function (int $level, string $message): bool {
			throw new \ErrorException($message, 0, $level);
		});
	}

	/**
	 * Builds a little-endian TIFF from fields given as [id, type, count, value], where the
	 * value is the four bytes of the entry or, for a string longer than four, bytes placed
	 * after the directory and pointed at.  An integer value is an offset used as given.
	 * @param array $fields The fields.
	 * @param string $tail Bytes appended after the values.
	 * @return string The TIFF bytes.
	 */
	private function tiff(array $fields, string $tail = ''): string
	{
		$at = 8 + 2 + 12 * count($fields) + 4;
		$entries = '';
		$values = '';
		foreach ($fields as [$id, $type, $count, $value]) {
			if (is_int($value)) {
				$field = pack('V', $value);
			} elseif (strlen($value) > 4) {
				$field = pack('V', $at + strlen($values));
				$values .= $value . (strlen($value) & 1 ? "\0" : '');
			} else {
				$field = str_pad($value, 4, "\0");
			}
			$entries .= pack('vvV', $id, $type, $count) . $field;
		}
		return "II*\0" . pack('V', 8) . pack('v', count($fields)) . $entries . pack('V', 0) . $values . $tail;
	}

	/**
	 * Builds a TIFF raster whose blocks follow the directory.
	 * @param array $fields The fields other than the block offsets and byte counts, as id => value.
	 * @param string[] $blocks The strips or tiles.
	 * @param int $offsetsTag The offsets tag: 273 for strips, 324 for tiles.
	 * @return TTIFFIfd The parsed image directory.
	 */
	private function raster(array $fields, array $blocks, int $offsetsTag = 273): TTIFFIfd
	{
		$list = [];
		foreach ($fields as $id => $value) {
			$list[] = is_array($value)
				? [$id, TTIFFDataType::UShort, count($value), pack('v*', ...$value)]
				: [$id, TTIFFDataType::ULong, 1, pack('V', $value)];
		}
		$count = count($blocks);
		$at = 8 + 2 + 12 * (count($list) + 2) + 4;
		foreach ($list as [, , , $value]) {
			$at += strlen($value) > 4 ? strlen($value) + (strlen($value) & 1) : 0;
		}
		$at += $count > 1 ? 8 * $count : 0;
		$offsets = '';
		$lengths = '';
		foreach ($blocks as $block) {
			$offsets .= pack('V', $at);
			$lengths .= pack('V', strlen($block));
			$at += strlen($block);
		}
		$list[] = [$offsetsTag, TTIFFDataType::ULong, $count, $offsets];
		$list[] = [$offsetsTag === 273 ? 279 : 325, TTIFFDataType::ULong, $count, $lengths];
		return TTIFFDocument::fromString($this->tiff($list, implode('', $blocks)))->getIfd(0);
	}

	/**
	 * Wraps an Exif block in the smallest JPEG that holds one.
	 * @param string $segments The segments to place after the start of image.
	 * @return string The JPEG bytes.
	 */
	private function jpeg(string $segments): string
	{
		return "\xFF\xD8" . $segments
			. "\xFF\xDB" . pack('n', 67) . "\0" . str_repeat("\x01", 64)
			. "\xFF\xC0" . pack('nCnnC', 11, 8, 1, 1, 1) . "\x01\x11\x00"
			. "\xFF\xDA" . pack('nC', 8, 1) . "\x01\x00\x00\x3F\x00" . "\x00\xFF\xD9";
	}

	/**
	 * Packs LZW codes the way a TIFF stores them: most significant bit first, the width
	 * growing a code early.  Every code after the first names the entry the decoder is
	 * about to add, so each decodes to a string one byte longer than the last.
	 * @param int $extra The codes to add once the dictionary is full, each naming its last entry.
	 * @return string The LZW bytes: a megabyte or so of output from a few kilobytes.
	 */
	private function tiffLzwBomb(int $extra = 0): string
	{
		$out = '';
		$buffer = 0;
		$bits = 0;
		$emit = static function (int $code, int $width) use (&$out, &$buffer, &$bits): void {
			$buffer = ($buffer << $width) | $code;
			$bits += $width;
			while ($bits >= 8) {
				$bits -= 8;
				$out .= chr(($buffer >> $bits) & 0xFF);
			}
			$buffer &= (1 << $bits) - 1;
		};
		$width = 9;
		$emit(256, $width);
		$emit(0, $width);
		for ($next = 258; $next < 4096;) {
			$emit($next, $width);
			$next++;
			if ($next + 1 === (1 << $width) && $width < 12) {
				$width++;
			}
		}
		for ($i = 0; $i < $extra; $i++) {
			$emit(4095, 12);
		}
		$emit(257, 12);
		return $out . chr(($buffer << (8 - $bits)) & 0xFF);
	}

	// ---- decoders stop at the length their caller's format states --------------------

	public function testAStreamThatNeverEndsIsReadNoFurtherThanTheFileCeiling()
	{
		// Nothing says that a stream ends, and every class that reads a carrier out of one
		// read until it did: only the containers stopped at the ceiling.
		$readers = [
			'EXIF' => TEXIF::fromStream(...),
			'TIFF document' => TTIFFDocument::fromStream(...),
			'XMP' => TXMP::fromStream(...),
			'IPTC' => static fn (mixed $stream): mixed => TIPTC::parse($stream),
			'Photoshop block' => TPhotoshopIRB::fromStream(...),
			'ICC profile' => TICCProfile::fromStream(...),
			'print matching' => TPIM::fromStream(...),
			'picture information' => TPictureInfo::fromStream(...),
			'JFIF' => TJFIF::parse(...),
			'JFXX' => TJFXX::parse(...),
			'boxes' => TBMFFBox::fromStream(...),
			'JPEG' => TJPEG::fromStream(...),
			'WAVE' => TEXIFAudio::fromStream(...),
		];
		$seen = [];
		TImageFile::setMaxFileSize(10000);
		try {
			foreach ($readers as $what => $read) {
				$stream = new TEndlessStream();
				try {
					$seen[$what] = [$read($stream), $stream->given];
				} catch (TIOException $e) {
					$seen[$what] = [str_contains($e->getMessage(), '10000 bytes'), $stream->given];
				}
			}
			// A length that is stated is held to the ceiling before a byte is read.
			$stream = new TEndlessStream();
			try {
				$region = [$stream, 10001];
				TIPTC::parse($region);
			} catch (TIOException) {
				$seen['a stated length'] = $stream->given;
			}
		} finally {
			TImageFile::setMaxFileSize(null);
		}
		self::assertSame(array_fill_keys(array_keys($readers), [true, 10001]) + ['a stated length' => 0], $seen);
	}

	public function testAPacketRefusedUnderALowCeilingIsReadOnceItIsRaised()
	{
		// What a packet read as was kept until its text changed, a refusal too: a caller
		// that raised the ceiling which had refused it was told there was none, for as long
		// as the file was open.
		$xmp = TXMP::blank();
		$xmp->setProperty(TXMP::NS_DC, 'subject', array_fill(0, 300, 'keyword'));
		$seen = [];
		foreach (['AVI' => TAVI::fromString(ContainerFixtures::avi()), 'WAVE' => TEXIFAudio::fromString(ContainerFixtures::wave())] as $what => $file) {
			$file->setXMP($xmp);
			$file = $file::fromString($file->toBinary());
			TImageFile::setMaxParts(20);
			try {
				$refused = [$file->getXMP(), array_keys($file->getUnreadData())];
			} finally {
				TImageFile::setMaxParts(null);
			}
			$seen[$what] = [...$refused, count($file->getXMP()?->getKeywords() ?? []), $file->getUnreadData()];
		}
		self::assertSame(array_fill_keys(['AVI', 'WAVE'], [null, ['XMP packet not read'], 300, []]), $seen);

		// A file ceiling that is set takes the bytes held out of what the budget pays for,
		// one of the length that was in force too.
		$text = mb_convert_encoding($xmp->toPacketText(false), 'UTF-16LE', 'UTF-8');
		$jpeg = TJPEG::fromString($this->jpegHolding("\xFF\xE1" . pack('n', strlen($text) + 31) . "http://ns.adobe.com/xap/1.0/\0" . $text));
		TImageFile::setMaxParts(100000);
		TImageFile::setMemoryBudget(4 * strlen($text) + 1000);
		try {
			$refused = $jpeg->getXMP();
			TImageFile::setMaxFileSize(TImageFile::getMaxFileSize());
			self::assertSame([null, 300], [$refused, count($jpeg->getXMP()?->getKeywords() ?? [])]);
		} finally {
			TImageFile::setMaxParts(null);
			TImageFile::setMemoryBudget(null);
			TImageFile::setMaxFileSize(null);
		}
	}

	private function jpegHolding(string $segment): string
	{
		return "\xFF\xD8" . $segment . "\xFF\xDA\0\2\xFF\xD9";
	}

	public function testLzwDecodingStopsAtTheLengthAskedFor()
	{
		$data = TLZWCompressor::compress(str_repeat("\x80", 20000));
		self::assertLessThan(1000, strlen($data));
		self::assertSame(str_repeat("\x80", 20000), TLZWCompressor::decompress($data));
		self::assertSame(str_repeat("\x80", 1000), TLZWCompressor::decompressUpTo($data, 1000));
		self::assertSame("\x80", TLZWCompressor::decompressUpTo($data, 1));   // the very first code is enough
		self::assertSame('', TLZWCompressor::decompressUpTo($data, 0));

		// The limit holds across the pieces a stream arrives in, and nothing follows it.
		$decoder = TLZWCompressor::decoder(1500);
		$out = $decoder->add(substr($data, 0, 20));
		$out .= $decoder->add(substr($data, 20));
		self::assertSame(str_repeat("\x80", 1500), $out);
		self::assertSame('', $decoder->add($data));
	}

	public function testAFullLzwDictionaryTakesNoMoreEntries()
	{
		// 3838 codes fill the dictionary; the hundred after them name its last entry, which
		// is 3839 bytes long.  A decoder that went on adding entries would hold a longer
		// string for each of them: the output is the same, and only the memory differs.
		$data = $this->tiffLzwBomb(100);
		$filled = 1 + (3839 * 3840 / 2 - 1);
		self::assertSame($filled + 100 * 3839, strlen(TLZWCompressor::decompress($data)));
		self::assertSame(4096, strlen(TLZWCompressor::decompressUpTo($data, 4096)));
	}

	public function testPackBitsDecodingStopsAtTheLengthAskedFor()
	{
		$data = str_repeat("\x81\x41", 500);   // each two bytes are a run of 128
		self::assertSame(64000, strlen(TPackBitsCompressor::decompress($data)));
		self::assertSame(str_repeat('A', 300), TPackBitsCompressor::decompressUpTo($data, 300));
		self::assertSame('', TPackBitsCompressor::decompressUpTo($data, 0));

		$decoder = TPackBitsCompressor::decoder(200);
		self::assertSame(str_repeat('A', 200), $decoder->add($data));
		self::assertSame('', $decoder->add($data));   // nothing more is looked at
		self::assertSame('', $decoder->finish());

		// A literal packet cut short gives the bytes it has, and no more of them than were asked for.
		$decoder = TPackBitsCompressor::decoder(2);
		self::assertSame('', $decoder->add("\x05abc"));
		self::assertSame('ab', $decoder->finish());
	}

	public function testGifLzwDecodingStopsAtTheLengthAskedFor()
	{
		$data = TGIFLZWCompressor::compress(str_repeat("\x01", 8000), 2);
		self::assertSame(8000, strlen(TGIFLZWCompressor::decompress($data, 0, 2)));
		self::assertSame(str_repeat("\x01", 100), TGIFLZWCompressor::decompressUpTo($data, 100, 2));
		// Data that ends with no end code is cut at the limit all the same.
		self::assertSame(str_repeat("\x01", 100), TGIFLZWCompressor::decompressUpTo(substr($data, 0, 12), 100, 2));
		self::assertSame('', TGIFLZWCompressor::decompressUpTo($data, 0, 2));
	}

	public function testAOnePixelGifFrameDecodesOnePixel()
	{
		$lzw = TGIFLZWCompressor::compress(str_repeat("\x01", 20000), 2);
		$blocks = implode('', array_map(static fn (string $b): string => chr(strlen($b)) . $b, str_split($lzw, 255))) . "\0";
		$gif = 'GIF89a' . pack('vvCCC', 1, 1, 0x80, 0, 0) . "\0\0\0\xFF\xFF\xFF"
			. ',' . pack('vvvvC', 0, 0, 1, 1, 0) . "\x02" . $blocks . ';';
		self::assertSame("\x01", TGIF::fromString($gif)->getFrame(0)->getPixels());
	}

	// ---- a raster is sized by its samples and tiles, not its pixels alone -------------

	public function testARasterOfManySamplesAPixelIsRefused()
	{
		TImageGraphics::setMaxPixels(1 << 22);
		$chunky = $this->raster([256 => 2048, 257 => 2048, 258 => array_fill(0, 40, 8), 262 => 1, 277 => 40, 278 => 2048], ['x']);
		try {
			TTIFFRaster::toRgb($chunky, 2048, 2048, false);
			self::fail('forty samples a pixel were decoded');
		} catch (TIOException $e) {
			self::assertStringContainsString('40 bytes a pixel', $e->getMessage());
		}
		$planar = $this->raster([256 => 2048, 257 => 2048, 258 => [8, 8], 262 => 1, 277 => 60000, 278 => 2048, 284 => 2], ['x']);
		$this->expectException(TIOException::class);
		TTIFFRaster::toRgb($planar, 2048, 2048, false);
	}

	public function testSixteenBitSamplesCountDouble()
	{
		// Eight megapixels of sixteen-bit RGB are forty-eight megabytes of samples: half
		// again what a ceiling of eight megapixels allows.
		TImageGraphics::setMaxPixels(1 << 23);
		$ifd = $this->raster([256 => 4096, 257 => 2048, 258 => [16, 16, 16], 262 => 2, 277 => 3, 278 => 2048], ['x']);
		$this->expectException(TIOException::class);
		TTIFFRaster::toRgb($ifd, 4096, 2048, false);
	}

	public function testATileFarLargerThanThePictureIsRefused()
	{
		TImageGraphics::setMaxPixels(1 << 22);
		$ifd = $this->raster([256 => 1, 257 => 1, 258 => [8], 262 => 1, 277 => 1, 322 => 0x7FFFFFFF, 323 => 1], ['x'], 324);
		$this->expectException(TIOException::class);
		TTIFFRaster::toRgb($ifd, 1, 1, false);
	}

	public function testSubsampledUnitsAreHeldToTheFactorsOfTheFormatAndToTheSampleCeiling()
	{
		$this->failOnAnyWarning();
		// A picture of one pixel whose chroma is said to be shared by 65,535 lumas across
		// and as many down is one unit of four thousand million samples, and its strip,
		// the LZW of a run of zeros, was decoded to fill it: 198 KB of file ended the
		// process, whatever its memory limit.
		$bomb = $this->tiffLzwBomb();
		$fields = [256 => 1, 257 => 1, 258 => [8, 8, 8], 259 => 5, 262 => 6, 277 => 3, 278 => 1];
		$held = memory_get_usage();
		memory_reset_peak_usage();
		$decoded = [];
		foreach ([[65535, 65535], [1, 65535], [65535, 1], [3, 2], [2, 8]] as $factors) {
			$decoded[implode(' by ', $factors)] = TTIFFRaster::toRgb($this->raster($fields + [530 => $factors], [$bomb]), 1, 1, false);
		}
		self::assertSame(array_fill_keys(array_keys($decoded), null), $decoded);
		self::assertLessThan(1 << 20, memory_get_peak_usage() - $held, 'nothing was decoded for a unit the format does not have');

		// The units reach past a picture that is no whole number of them: a column of a
		// thousand pixels in units of four by four is 250 units of eighteen bytes, half
		// again the samples of the picture, and is held to the ceiling as those are.
		TImageGraphics::setMaxPixels(1000);
		$fields = [258 => [8, 8, 8], 262 => 6, 277 => 3, 278 => 1000, 530 => [4, 4]];
		self::assertSame(2400, strlen(TTIFFRaster::toRgb($this->raster($fields + [256 => 1, 257 => 800], ['x']), 1, 800, false)));
		try {
			TTIFFRaster::toRgb($this->raster($fields + [256 => 1, 257 => 1000], ['x']), 1, 1000, false);
			self::fail('units of more samples than the ceiling allows were decoded');
		} catch (TIOException $e) {
			self::assertStringContainsString('A 1x250 raster of 18 bytes a pixel exceeds the ceiling of 1000 pixels', $e->getMessage());
		}
	}

	public function testATileOfManySamplesIsRefusedEvenInASmallPicture()
	{
		TImageGraphics::setMaxPixels(1 << 16);
		$ifd = $this->raster([256 => 16, 257 => 16, 258 => [8, 8, 8, 8, 8, 8, 8, 8], 262 => 1, 277 => 8, 322 => 256, 323 => 256], ['x'], 324);
		try {
			TTIFFRaster::toRgb($ifd, 16, 16, false);
			self::fail('a tile of half a megabyte was decoded under a ceiling of a quarter');
		} catch (TIOException $e) {
			self::assertStringContainsString('256x256', $e->getMessage());
		}
	}

	public function testAStripDecodesNoFurtherThanItsRows()
	{
		$bomb = $this->tiffLzwBomb();
		$ifd = $this->raster([256 => 1, 257 => 1, 258 => [8], 259 => 5, 262 => 1, 277 => 1, 278 => 1], [$bomb]);
		self::assertSame("\0\0\0", TTIFFRaster::toRgb($ifd, 1, 1, false));

		$ifd = $this->raster([256 => 2, 257 => 1, 258 => [8], 259 => 32773, 262 => 1, 277 => 1, 278 => 1], [str_repeat("\x81\x41", 2000)]);
		self::assertSame('AAAAAA', TTIFFRaster::toRgb($ifd, 2, 1, false));
	}

	public function testAStripOfOneByteCostsOneRow()
	{
		// A picture of four million bilevel pixels whose only strip is one byte: the rows
		// the strip does not reach are filled, not walked.
		$ifd = $this->raster([256 => 2048, 257 => 2048, 258 => [1], 262 => 1, 277 => 1, 278 => 2048], ["\xFF"]);
		$rgb = TTIFFRaster::toRgb($ifd, 2048, 2048, false);
		self::assertSame(2048 * 2048 * 3, strlen($rgb));
		self::assertSame(str_repeat("\xFF", 24), substr($rgb, 0, 24));
		self::assertSame("\0\0\0", substr($rgb, 24, 3));
	}

	public function testStripsOfOneRowAreLaidDownInOrder()
	{
		// A strip to a row: placing each by rewriting the whole raster is the square of the rows.
		$rows = [];
		for ($y = 0; $y < 300; $y++) {
			$rows[] = chr($y & 0xFF) . chr(($y >> 8) & 0xFF) . "\x07\x09";
		}
		$ifd = $this->raster([256 => 4, 257 => 300, 258 => [8], 262 => 1, 277 => 1, 278 => 1], $rows);
		$rgb = TTIFFRaster::toRgb($ifd, 4, 300, false);
		self::assertSame(4 * 300 * 3, strlen($rgb));
		self::assertSame("\x2B\x2B\x2B\x01\x01\x01\x07\x07\x07\x09\x09\x09", substr($rgb, 299 * 12, 12));

		// More strips than the picture has rows for are not decoded, and a strip left out is black.
		$ifd = $this->raster([256 => 2, 257 => 2, 258 => [8], 262 => 1, 277 => 1, 278 => 1], ['ab', 'cd', 'ef', 'gh']);
		self::assertSame('aaabbbcccddd', TTIFFRaster::toRgb($ifd, 2, 2, false));
		$ifd = $this->raster([256 => 2, 257 => 3, 258 => [8], 262 => 1, 277 => 1, 278 => 1], ['ab', '', 'ef']);
		self::assertSame("aaabbb\0\0\0\0\0\0eeefff", TTIFFRaster::toRgb($ifd, 2, 3, false));
		$ifd = $this->raster([256 => 2, 257 => 3, 258 => [8], 262 => 1, 277 => 1, 278 => 1], ['ab']);
		self::assertSame("aaabbb" . str_repeat("\0", 12), TTIFFRaster::toRgb($ifd, 2, 3, false));
	}

	public function testTilesAreWrittenIntoPlace()
	{
		// Two tiles across and two down, each 2 by 2, over a 3 by 3 picture: the right and
		// lower tiles hang over the edge.
		$tiles = ['abcd', 'efgh', 'ijkl', 'mnop'];
		$ifd = $this->raster([256 => 3, 257 => 3, 258 => [8], 262 => 1, 277 => 1, 322 => 2, 323 => 2], $tiles, 324);
		$gray = static fn (string $s): string => implode('', array_map(static fn (string $c): string => $c . $c . $c, str_split($s)));
		self::assertSame($gray('abe' . 'cdg' . 'ijm'), TTIFFRaster::toRgb($ifd, 3, 3, false));

		// One tile across, wider than the picture, is cut to it a row at a time; a tile
		// past the last the picture has room for is not decoded.
		$ifd = $this->raster([256 => 3, 257 => 2, 258 => [8], 262 => 1, 277 => 1, 322 => 4, 323 => 1], ['abcd', 'efgh', 'ijkl'], 324);
		self::assertSame($gray('abc' . 'efg'), TTIFFRaster::toRgb($ifd, 3, 2, false));

		// A tile that holds fewer rows than it states supplies the rows it holds.
		$ifd = $this->raster([256 => 4, 257 => 2, 258 => [8], 262 => 1, 277 => 1, 322 => 2, 323 => 2], ['ab', 'cdef'], 324);
		self::assertSame($gray("abcd\0\0ef"), TTIFFRaster::toRgb($ifd, 4, 2, false));
	}

	public function testPlanesAreBuiltApartAndInterleaved()
	{
		$ifd = $this->raster([256 => 2, 257 => 2, 258 => [8, 8, 8], 262 => 2, 277 => 3, 278 => 1, 284 => 2], ['rR', 'sS', 'gG', 'hH', 'bB', 'cC', 'zz']);
		self::assertSame('rgbRGBshcSHC', TTIFFRaster::toRgb($ifd, 2, 2, false));
	}

	public function testSamplesNarrowerThanAByteAreExpandedARowAtATime()
	{
		// Three bilevel pixels a row: the five bits left in each byte belong to no pixel.
		$ifd = $this->raster([256 => 3, 257 => 2, 258 => [1], 262 => 1, 277 => 1, 278 => 2], ["\xBF\x5F"]);
		self::assertSame("\xFF\xFF\xFF\0\0\0\xFF\xFF\xFF" . "\0\0\0\xFF\xFF\xFF\0\0\0", TTIFFRaster::toRgb($ifd, 3, 2, false));

		// Eight to the byte with nothing left over is expanded in one pass; white is zero here.
		$ifd = $this->raster([256 => 8, 257 => 1, 258 => [1], 262 => 0, 277 => 1, 278 => 1], ["\xF0"]);
		self::assertSame(str_repeat("\0", 12) . str_repeat("\xFF", 12), TTIFFRaster::toRgb($ifd, 8, 1, false));

		// Four-bit gray, three to a row.
		$ifd = $this->raster([256 => 3, 257 => 1, 258 => [4], 262 => 1, 277 => 1, 278 => 1], ["\x0F\x50"]);
		self::assertSame("\0\0\0\xFF\xFF\xFF\x55\x55\x55", TTIFFRaster::toRgb($ifd, 3, 1, false));
	}

	public function testAGrayPixelWithAnExtraSampleIsLookedUpByItsFirst()
	{
		$ifd = $this->raster([256 => 2, 257 => 1, 258 => [8, 8], 262 => 1, 277 => 2, 278 => 1], ["\x10\xFF\x20\xFF"]);
		self::assertSame("\x10\x10\x10\x20\x20\x20", TTIFFRaster::toRgb($ifd, 2, 1, false));

		// A color pixel with one is three samples of the four; with none it is the bytes as they are.
		$ifd = $this->raster([256 => 2, 257 => 1, 258 => [8, 8, 8, 8], 262 => 2, 277 => 4, 278 => 1], ['rgbAstuA']);
		self::assertSame('rgbstu', TTIFFRaster::toRgb($ifd, 2, 1, false));
		$ifd = $this->raster([256 => 2, 257 => 1, 258 => [8, 8, 8], 262 => 2, 277 => 3, 278 => 1], ['rgbstu']);
		self::assertSame('rgbstu', TTIFFRaster::toRgb($ifd, 2, 1, false));
	}

	public function testAPaletteIsReadOnlyFromAColorMapOfShorts()
	{
		$map = array_merge(array_fill(0, 256, 0x1100), array_fill(0, 256, 0x2200), array_fill(0, 256, 0x3300));
		$fields = [256 => 2, 257 => 1, 258 => [8], 262 => 3, 277 => 1, 278 => 1];
		$ifd = $this->raster($fields + [320 => $map], ["\x00\x05"]);
		self::assertSame("\x11\x22\x33\x11\x22\x33", TTIFFRaster::toRgb($ifd, 2, 1, false));

		// A color map stored as rationals is no color map: the picture has no colors to
		// give, and says so without an error from arithmetic on a pair.
		$this->failOnAnyWarning();
		$ifd = $this->raster($fields, ["\x00\x05"]);
		$ifd->setTagValues(320, TTIFFDataType::URational, [[1, 2], [3, 4], [5, 6]]);
		self::assertNull(TTIFFRaster::toRgb($ifd, 2, 1, false));
		$ifd->removeTag(320);
		self::assertNull(TTIFFRaster::toRgb($ifd, 2, 1, false));
	}

	public function testSubsampledChromaIsWrittenIntoPlace()
	{
		// One 2 by 2 unit: four lumas, then the blue and red differences, both neutral.
		$fields = [256 => 2, 257 => 2, 258 => [8, 8, 8], 262 => 6, 277 => 3, 278 => 2, 530 => [2, 2]];
		$ifd = $this->raster($fields, ["\x10\x20\x30\x40\x80\x80"]);
		self::assertSame("\x10\x10\x10\x20\x20\x20\x30\x30\x30\x40\x40\x40", TTIFFRaster::toRgb($ifd, 2, 2, false));

		// Compressed, the strips are decoded no further than the units the picture has
		// room for, and a strip after that is not decoded at all.
		$unit = "\x10\x20\x30\x40\x80\x80";
		$ifd = $this->raster($fields + [259 => 32773], [str_repeat("\x81\x80", 2000), "\x81\x41"]);
		self::assertSame(str_repeat("\x80", 12), TTIFFRaster::toRgb($ifd, 2, 2, false));
		$ifd = $this->raster($fields + [259 => 5], [TLZWCompressor::compress($unit . str_repeat('x', 1000))]);
		self::assertSame("\x10\x10\x10\x20\x20\x20\x30\x30\x30\x40\x40\x40", TTIFFRaster::toRgb($ifd, 2, 2, false));
	}

	public function testALargeSubsampledRasterIsNotCopiedForEachPixel()
	{
		// Sixteen thousand pixels are enough to tell: copying the raster to set each one is
		// already eight hundred megabytes moved, and it grows with the square of the pixels.
		$units = str_repeat("\x40\x40\x80\x80", 64 * 128);
		$ifd = $this->raster([256 => 128, 257 => 128, 258 => [8, 8, 8], 262 => 6, 277 => 3, 278 => 128, 530 => [2, 1]], [$units]);
		self::assertSame(str_repeat("\x40", 128 * 128 * 3), TTIFFRaster::toRgb($ifd, 128, 128, false));
	}

	// ---- many pointers at the same bytes ----------------------------------------------

	public function testFieldsThatShareOneValueAreNotEachGivenACopy()
	{
		// Three hundred fields, each a value of sixty kilobytes at the same place: eighteen
		// megabytes of values from a file of sixty-four kilobytes.
		$fields = [];
		for ($i = 0; $i < 300; $i++) {
			$fields[] = [0x1000 + $i, TTIFFDataType::UByte, 60000, 8 + 2 + 12 * 300 + 4];
		}
		$tiff = $this->tiff($fields, str_repeat('A', 60000));
		try {
			TTIFFDocument::fromString($tiff);
			self::fail('every field was given the value');
		} catch (TIOException $e) {
			self::assertStringContainsString('claim more bytes', $e->getMessage());
		}

		// In a JPEG such an Exif block reads as absent, and the file is still written back whole.
		$jpeg = $this->jpeg("\xFF\xE1" . pack('n', strlen($tiff) + 8) . "Exif\0\0" . $tiff);
		$image = TJPEG::fromString($jpeg);
		self::assertNull($image->getEXIF());
		self::assertSame($jpeg, $image->toBinary());
	}

	public function testTwoFieldsMayShareAValue()
	{
		// What real writers do: both resolutions at the one rational.
		$at = 8 + 2 + 12 * 2 + 4;
		$tiff = $this->tiff([[282, TTIFFDataType::URational, 1, $at], [283, TTIFFDataType::URational, 1, $at]], pack('VV', 300, 1));
		$ifd = TTIFFDocument::fromString($tiff)->getIfd(0);
		self::assertSame([[300, 1]], $ifd->getTag(282)->getValues());
		self::assertSame([[300, 1]], $ifd->getTag(283)->getValues());
	}

	public function testStripsThatShareOneRangeAreNotEachGivenACopy()
	{
		$count = 400;
		$at = 8 + 2 + 12 * 2 + 4;
		$length = $at + 8 * $count + 20000;
		$tiff = "II*\0" . pack('V', 8) . pack('v', 2)
			. pack('vvVV', 273, TTIFFDataType::ULong, $count, $at)
			. pack('vvVV', 279, TTIFFDataType::ULong, $count, $at + 4 * $count)
			. pack('V', 0)
			. str_repeat(pack('V', 0), $count) . str_repeat(pack('V', $length - 1), $count)
			. str_repeat("\0", 20000);
		self::assertSame($length, strlen($tiff));
		try {
			TTIFFDocument::fromString($tiff);
			self::fail('every strip was given the file');
		} catch (TIOException $e) {
			self::assertStringContainsString('claim more bytes', $e->getMessage());
		}

		// Read lazily the strips are not held, but written out each would be the file again.
		$stream = TStream::fromString($tiff);
		try {
			TTIFFDocument::scanStream($stream, null, 16777216, true);
			self::fail('every strip was deferred');
		} catch (TIOException $e) {
			self::assertStringContainsString('claim more bytes', $e->getMessage());
		}
	}

	public function testStripsAreCountedWhateverTheirFieldsAreStoredAs()
	{
		$this->failOnAnyWarning();
		// Two bytes of the file for a strip: its offset and its byte count, each a BYTE.
		// A long field of bytes is held as a string and had cost nothing, and stored as
		// numbers the two cost sixty-four bytes, where every strip went on to be a block,
		// a place in the lists it is measured and written through, and a record of each:
		// a file of 300 KB ended a process allowed 32 MB, on a plain read.
		TImageFile::setMaxParts(600);
		$read = [];
		$refused = [];
		foreach ([TTIFFDataType::UByte => 1, TTIFFDataType::UShort => 2, TTIFFDataType::ULong => 4] as $type => $size) {
			$tiff = static function (int $strips) use ($type, $size): string {
				$at = 8 + 2 + 12 * 4 + 4;
				return "II*\0" . pack('V', 8) . pack('v', 4)
					. pack('vvVV', 256, TTIFFDataType::ULong, 1, 1) . pack('vvVV', 257, TTIFFDataType::ULong, 1, $strips)
					. pack('vvVV', 273, $type, $strips, $at) . pack('vvVV', 279, $type, $strips, $at + $size * $strips)
					. pack('V', 0) . str_repeat("\0", 2 * $size * $strips);
			};
			$readers = [
				'whole' => static fn (string $bytes): TTIFF => TTIFF::fromString($bytes),
				'lazily' => static fn (string $bytes): TTIFF => TTIFF::fromStreamLazy(TestIOHelper::dataResource($bytes)),
			];
			foreach ($readers as $how => $open) {
				// Eleven hundred strips are 183 parts held and 550 left in the source, and are read.
				$read["$type $how"] = count($open($tiff(1100))->getEXIF()->getIfd0()->getTag(273)->getExternalData());
				try {
					$open($tiff(4000));
					$refused["$type $how"] = 'read';
				} catch (TIOException $e) {
					$refused["$type $how"] = str_contains($e->getMessage(), 'parts its ceiling and length allow') ? 'refused' : $e->getMessage();
				}
			}
		}
		self::assertSame(array_fill_keys(array_keys($read), 1100), $read);
		self::assertSame(array_fill_keys(array_keys($refused), 'refused'), $refused);

		// In a JPEG such an Exif block reads as absent, and the file is still written back whole.
		$at = 8 + 2 + 12 * 2 + 4;
		$tiff = "II*\0" . pack('V', 8) . pack('v', 2) . pack('vvVV', 273, TTIFFDataType::UByte, 4000, $at)
			. pack('vvVV', 279, TTIFFDataType::UByte, 4000, $at + 4000) . pack('V', 0) . str_repeat("\0", 8000);
		$jpeg = $this->jpeg("\xFF\xE1" . pack('n', strlen($tiff) + 8) . "Exif\0\0" . $tiff);
		$image = TJPEG::fromString($jpeg);
		self::assertNull($image->getEXIF());
		self::assertSame($jpeg, $image->toBinary());
	}

	public function testNoRecordIsMadeForAStripToMeasureItOrToWriteIt()
	{
		// Four thousand strips of one row.  Measuring them for a report made a record
		// of six fields for each and writing them one of two, sorted among the tables and
		// values: four hundred bytes a strip and then two hundred and fifty, which is
		// what a file of two bytes a strip ran a scrub out of memory with.  The two took
		// two megabytes for these, and take under one.
		$count = 4000;
		$at = 8 + 2 + 12 * 9 + 4;
		$offsets = '';
		for ($strip = 0; $strip < $count; $strip++) {
			$offsets .= pack('V', $at + 6 * $count + 2 * $strip);
		}
		$short = static fn (int $id, int $value): string => pack('vvVV', $id, TTIFFDataType::UShort, 1, $value);
		$tiff = "II*\0" . pack('V', 8) . pack('v', 9)
			. $short(256, 2) . pack('vvVV', 257, TTIFFDataType::ULong, 1, $count) . $short(258, 8) . $short(259, 1) . $short(262, 1)
			. pack('vvVV', 273, TTIFFDataType::ULong, $count, $at) . $short(277, 1) . $short(278, 1)
			. pack('vvVV', 279, TTIFFDataType::UShort, $count, $at + 4 * $count) . pack('V', 0)
			. $offsets . str_repeat(pack('v', 2), $count) . str_repeat("\x55\xAA", $count);
		$image = TTIFF::fromString($tiff);
		$held = memory_get_usage();
		memory_reset_peak_usage();
		self::assertSame([], $image->getUnreadData());
		self::assertSame($tiff, $image->toBinary());
		self::assertLessThan(1 << 20, memory_get_peak_usage() - $held);
	}

	public function testAToneCurveOfMoreSamplesThanAreReadIsNotDecoded()
	{
		// The count of a sampled curve is bounded only by the length of its tag, and a
		// profile arrives deflated a thousand to one: 2,698 bytes of PNG were three curves
		// of sixteen million numbers each.
		$curve = static fn (int $samples): string => 'curv' . "\0\0\0\0" . pack('N', $samples) . str_repeat("\x80\x00", $samples);
		$profile = static function (string $curve): TICCProfile {
			$icc = TICCProfile::parse(ICCProfileBuilder::sRgb());
			foreach (['rTRC', 'gTRC', 'bTRC'] as $signature) {
				$icc->setTag($signature, $curve);
			}
			return TShortCurveProfile::parse($icc->toBinary());
		};
		self::assertGreaterThanOrEqual(4096, TICCProfile::MaxCurveSamples, 'what profiles in use state is read');
		$most = $profile($curve(TShortCurveProfile::MaxCurveSamples));
		self::assertCount(TShortCurveProfile::MaxCurveSamples, $most->decodeCurve('rTRC')['samples']);
		self::assertNotNull($most->getToneCurves());
		$over = $profile($curve(TShortCurveProfile::MaxCurveSamples + 1));
		self::assertNull($over->decodeCurve('rTRC'));
		self::assertNull($over->getToneCurves(), 'so the caller falls back, as for a lookup table');
	}

	public function testAFaxRowThatDoesNotMoveAlongIsDamage()
	{
		// A vertical code may place a change left of the last one, and two runs of no
		// length place two where the last one was: neither moves along the row, and a row
		// of them grew its list of changes for as long as the data lasted -- two megabytes
		// of it, for a picture of 64 by 2.
		$bytes = static fn (string $bits): string => implode('', array_map(
			static fn (string $byte): string => chr((int) bindec(str_pad($byte, 8, '0'))),
			str_split($bits, 8),
		));
		$left = $bytes(str_repeat('010', 8000));   // vertical, one to the left
		self::assertSame(16, strlen(TCCITTFaxCompressor::decompress($left, 0, 64, TCCITTFaxCompressor::Group4, 2)));
		self::assertLessThan(8 * 8000, strlen(TCCITTFaxCompressor::decompress($left, 0, 64, TCCITTFaxCompressor::Group4)));

		$none = '00110101' . '0000110111';   // a white run and a black run of no length
		$still = $bytes(str_repeat('001' . $none, 2000));   // horizontal, both runs of none
		self::assertSame(1, strlen(TCCITTFaxCompressor::decompress($still, 0, 8, TCCITTFaxCompressor::Group4, 1)));
		self::assertSame(1, strlen(TCCITTFaxCompressor::decompress($bytes(str_repeat($none, 2000)), 0, 8, TCCITTFaxCompressor::ModifiedHuffman, 1)));
	}

	public function testAPictureOverTheCeilingIsNotGivenToAGraphicsLibrary()
	{
		// A graphics library sizes a picture from its header before it reads a pixel: 693
		// bytes that state 15,000 by 15,000 took gigabytes, in memory PHP's limit does not
		// count where the library is the system's own.
		$jpeg = "\xFF\xD8" . "\xFF\xC0\x00\x0B\x08" . pack('nn', 15000, 15000) . "\x01\x01\x11\x00" . "\xFF\xD9";
		// A limit a coverage run can be given too: one under what the process already holds
		// is refused.  The budget is 8 GiB, half of what the reserve leaves.
		$limit = (string) ini_set('memory_limit', '16399M');
		try {
			self::assertSame(1 << 31, TImageGraphics::getMaxDecodedPixels(), 'four bytes of the budget a pixel');
			ini_set('memory_limit', '-1');
			self::assertSame(TImageGraphics::DefaultMaxPixels, TImageGraphics::getMaxDecodedPixels());
			TImageGraphics::setMaxDecodedPixels(1000000);
			self::assertSame(1000000, TImageGraphics::getMaxDecodedPixels());
			TImageGraphics::assertDecodedPixelCount(1000, 1000);
			TestGraphics::requireLibrary();
			try {
				TJPEG::fromString($jpeg)->getImage();
				self::fail('a picture of 225 million pixels was given to a graphics library');
			} catch (TIOException $e) {
				self::assertStringContainsString('15000x15000', $e->getMessage());
				self::assertStringContainsString('setMaxDecodedPixels', $e->getMessage());
			}
		} finally {
			TImageGraphics::setMaxDecodedPixels(null);
			ini_set('memory_limit', $limit);
		}
	}

	public function testWhatIsNoFileAndNoPictureIsRefusedAsOne()
	{
		// A path that names no file -- none at all, one with a NUL in it, a directory --
		// is answered like any file that cannot be opened, and not with an error of
		// another kind from the function that was to open it.
		foreach (['', "a\0b", __DIR__] as $path) {
			foreach ([static fn () => TJPEG::fromFile($path), static fn () => TEXIF::scanFile($path)] as $read) {
				try {
					$read();
					self::fail('a path that names no file was read');
				} catch (TIOException $e) {
					self::assertStringContainsString('cannot be read', $e->getMessage());
				}
			}
		}
		$jpeg = TJPEG::fromString($this->jpeg(''));
		foreach (['', "a\0b"] as $path) {
			try {
				$jpeg->save($path);
				self::fail('a path that names no file was written');
			} catch (TIOException $e) {
				self::assertStringContainsString('cannot be written', $e->getMessage());
			}
		}

		// A thumbnail of pixels cut off before the two bytes that state its size is none.
		self::assertFalse(TJFXX::parse("JFXX\0\x11\x05"));
		self::assertFalse(TJFXX::parse("JFXX\0\x13"));
		self::assertNotFalse(TJFXX::parse("JFXX\0\x13\x01\x01abc"));
		// Fewer pixels than the dimensions state build no image.
		self::assertFalse(TImageGraphics::fromRgbPixels('abc', 2, 2));
	}

	public function testALongFieldOfBytesIsHeldAsItsBytes()
	{
		// A number in an array takes sixteen times what a byte does, and whatever reads
		// the array into another takes that again: a color profile stored as two million
		// values of the BYTE type, in a file of two megabytes, did not open in 128.
		$long = str_repeat("\x01\xFE", 50000);
		$tiff = TTIFF::fromString($this->tiff([
			[256, 4, 1, pack('V', 4)], [257, 4, 1, pack('V', 4)],
			[700, 1, strlen($long), $long],
			[34675, 6, strlen($long), $long],
			[0x9C9B, 1, 4, 'abcd'],
		]));
		$ifd = $tiff->getEXIF()->getIfd0();
		self::assertSame($long, $ifd->getTag(700)->getValues(), 'held as it lies in the file');
		self::assertSame($long, $ifd->getTag(34675)->getValues());
		self::assertSame($long, $tiff->getICCProfile());
		self::assertSame(100000, $ifd->getTag(700)->getCount());
		self::assertSame([97, 98, 99, 100], $ifd->getTag(0x9C9B)->getValues(), 'and a short one as its numbers');
		// Asked for as numbers, either form answers the same, a signed type signed.
		self::assertSame([1, 254, 1], array_slice($ifd->getTag(700)->getIntegers(), 0, 3));
		self::assertSame([1, -2, 1], array_slice($ifd->getTag(34675)->getIntegers(), 0, 3));
		self::assertSame('(100000 bytes)', TEXIFTags::textValue($ifd->getTag(700), 'none'));
		self::assertSame($tiff->toBinary(), TTIFF::fromString($tiff->toBinary())->toBinary());

		// A field is held in the form its length calls for, whichever it is given in.
		$tag = new TTIFFTag(700, TTIFFDataType::UByte, array_fill(0, 2000, 65));
		self::assertSame(str_repeat('A', 2000), $tag->getValues());
		$tag->setValues('AB');
		self::assertSame([65, 66], $tag->getValues());
		$tag->setValues([67]);
		self::assertSame([67], $tag->getValues());
		self::assertSame(67, $tag->getValue());
		$tag->setValues(str_repeat('B', 2000));
		self::assertSame(str_repeat('B', 2000), $tag->getValue());
		$tag = new TTIFFTag(700, TTIFFDataType::Undefined, 'AB');
		$tag->setType(TTIFFDataType::UByte);
		self::assertSame([65, 66], $tag->getValues());
		self::assertSame(2, TTIFFDataType::countOf(TTIFFDataType::UShort, [1, 2]));
		self::assertSame('ABC', TTIFFDataType::pack(TTIFFDataType::UByte, 'ABC', false));

		// The packet a caller sets is held as it is given, and not as a number for each byte.
		$exif = new TEXIF();
		$packet = '<x:xmpmeta xmlns:x="adobe:ns:meta/">' . str_repeat(' ', 4000) . '</x:xmpmeta>';
		$exif->setXmpText($packet);
		self::assertSame($packet, $exif->getIfd0()->getTag(TEXIF::XmpTag)->getValues());
		self::assertSame($packet, TEXIF::fromSegment($exif->toBinary())->getXmpText());

		// Numbers are given as bytes a run at a time, and not as a character for each.
		$shorts = new TTIFFTag(34675, TTIFFDataType::UShort, array_map(static fn (int $i): int => $i % 300, range(0, 9999)));
		$bytes = $shorts->getBytes();
		self::assertSame(10000, strlen($bytes));
		self::assertSame([0, 255, 0, 43], [ord($bytes[0]), ord($bytes[255]), ord($bytes[256]), ord($bytes[299])]);
		self::assertSame('', (new TTIFFTag(1, TTIFFDataType::UShort, []))->getBytes());

		// And bytes are given as numbers a run at a time, into the one list: unpacked all
		// at once they came back under keys of their own, three times what the list holds.
		$long = implode('', array_map(static fn (int $i): string => chr($i % 251), range(0, 9999)));
		$numbers = (new TTIFFTag(700, TTIFFDataType::UByte, $long))->getIntegers();
		self::assertSame([10000, 0, 4095 % 251, 4096 % 251, 9999 % 251], [count($numbers), $numbers[0], $numbers[4095], $numbers[4096], $numbers[9999]]);
		self::assertTrue(array_is_list($numbers));
		$signed = (new TTIFFTag(700, TTIFFDataType::SByte, $long))->getIntegers();
		self::assertSame([10000, 127, -128, 9999 % 251 - 256], [count($signed), $signed[127], $signed[128], $signed[9999]]);

		// Bytes too many to be numbers within the part ceiling are no numbers.
		TImageFile::setMaxParts(10);
		try {
			self::assertSame([], (new TTIFFTag(700, TTIFFDataType::Undefined, str_repeat('A', 2000)))->getIntegers());
			self::assertCount(600, (new TTIFFTag(700, TTIFFDataType::Undefined, str_repeat('A', 600)))->getIntegers());
		} finally {
			TImageFile::setMaxParts(null);
		}
	}

	public function testAStripOffsetOrByteCountBelowZeroIsNoStrip()
	{
		$this->failOnAnyWarning();
		// Byte counts stored as signed numbers: a count of -1 passed the check against the
		// length of the data, lowered the tally of the bytes claimed, and was then read as a
		// length measured from the end: nearly the whole file, once for every strip.
		$count = 400;
		$at = 8 + 2 + 12 * 2 + 4;
		$cases = [
			'count' => [TTIFFDataType::ULong, 8, TTIFFDataType::SLong, 0xFFFFFFFF],
			'offset' => [TTIFFDataType::SLong, 0xFFFFFFFF, TTIFFDataType::ULong, 1],
		];
		foreach ($cases as $which => [$offsetType, $offset, $countType, $length]) {
			$tiff = "II*\0" . pack('V', 8) . pack('v', 2)
				. pack('vvVV', 273, $offsetType, $count, $at)
				. pack('vvVV', 279, $countType, $count, $at + 4 * $count)
				. pack('V', 0)
				. str_repeat(pack('V', $offset), $count) . str_repeat(pack('V', $length), $count)
				. str_repeat("\0", 20000);

			// Such a strip is no bytes at all, and the field is kept with what its strips
			// do hold, so that a write states the lengths that are true of it.
			$document = TTIFFDocument::fromString($tiff);
			self::assertSame(array_fill(0, $count, ''), $document->getIfd(0)->getTag(273)->getExternalData(), $which);
			self::assertStringContainsString('runs past the data', implode("\n", $document->getWarnings()), $which);
			self::assertLessThan(strlen($tiff), strlen($document->toBinary()), $which);

			$lazy = TTIFFDocument::scanStream(TStream::fromString($tiff), null, 16777216, true);
			self::assertSame(array_fill(0, $count, ''), $lazy->getIfd(0)->getTag(273)->getExternalData(), $which);
			self::assertStringContainsString('negative offset or byte count', implode("\n", $lazy->getWarnings()), $which);
			self::assertSame($document->getWarnings(), $lazy->getWarnings(), $which);
		}
	}

	public function testStripOffsetsStoredAsRationalsNameNoStrips()
	{
		$this->failOnAnyWarning();
		$at = 8 + 2 + 12 * 2 + 4;
		$tiff = "II*\0" . pack('V', 8) . pack('v', 2)
			. pack('vvVV', 273, TTIFFDataType::URational, 1, $at)
			. pack('vvVV', 279, TTIFFDataType::ULong, 1, 4)
			. pack('V', 0) . pack('VV', 8, 1);
		$document = TTIFFDocument::fromString($tiff);
		self::assertNull($document->getIfd(0)->getTag(273)->getExternalData());
		self::assertStringContainsString('0 offsets but 1 byte counts', implode("\n", $document->getWarnings()));
		$lazy = TTIFFDocument::scanStream(TStream::fromString($tiff), null, 16777216, true);
		self::assertNull($lazy->getIfd(0)->getTag(273)->getExternalData());
	}

	public function testAScanCountsTheValuesItReads()
	{
		$fields = [];
		for ($i = 0; $i < 50; $i++) {
			$fields[] = [0x1000 + $i, TTIFFDataType::Undefined, 5000, 8 + 2 + 12 * 50 + 4];
		}
		$stream = TStream::fromString($this->tiff($fields, str_repeat('A', 5000)));
		$this->expectException(TIOException::class);
		$this->expectExceptionMessage('claim more bytes');
		TTIFFDocument::scanStream($stream);
	}

	public function testUnpackedNumbersCountAgainstThePartCeiling()
	{
		// Five thousand shorts are ten kilobytes in the file and a hundred and sixty as an
		// array: seventy-eight parts' worth.
		$tiff = $this->tiff([[0x1000, TTIFFDataType::UShort, 5000, str_repeat("\x01\x00", 5000)]]);
		self::assertCount(5000, TTIFFDocument::fromString($tiff)->getIfd(0)->getTag(0x1000)->getValues());
		self::assertCount(5000, TTIFFDocument::scanStream(TStream::fromString($tiff))->getIfd(0)->getTag(0x1000)->getValues());

		self::assertSame(0, TTIFFDataType::getUnpackedSize(TTIFFDataType::Undefined));
		self::assertSame(TTIFFDataType::UnpackedValueSize, TTIFFDataType::getUnpackedSize(TTIFFDataType::UShort));
		self::assertSame(TTIFFDataType::UnpackedRationalSize, TTIFFDataType::getUnpackedSize(TTIFFDataType::SRational));

		TImageFile::setMaxParts(30);
		try {
			TTIFFDocument::scanStream(TStream::fromString($tiff));
			self::fail('the scan unpacked the values');
		} catch (TIOException $e) {
			self::assertStringContainsString('parts', $e->getMessage());
		}
		$this->expectException(TIOException::class);
		TTIFFDocument::fromString($tiff);
	}

	public function testADirectoryIsSortedOnceHoweverItsFieldsArrive()
	{
		$ifd = new TTIFFIfd();
		foreach ([5, 3, 9, 3, 1, 12] as $id) {
			$ifd->setTagValues($id, TTIFFDataType::UShort, [$id]);
		}
		self::assertSame([1, 3, 5, 9, 12], array_keys($ifd->getTags()));
		$ifd->setTagValues(20, TTIFFDataType::UShort, [20]);   // above every other: still in order
		$ifd->setTagValues(9, TTIFFDataType::UShort, [90]);    // replacing one: still in order
		self::assertSame([1, 3, 5, 9, 12, 20], array_keys(iterator_to_array($ifd)));
		self::assertSame(90, $ifd->getTagValue(9));
		$ifd->setTagValues(2, TTIFFDataType::UShort, [2]);
		self::assertSame([1, 2, 3, 5, 9, 12, 20], array_keys(iterator_to_array($ifd)));

		// Four thousand fields in falling order, each of which used to sort all before it.
		$fields = '';
		for ($id = 4000; $id > 0; $id--) {
			$fields .= pack('vvVV', $id, TTIFFDataType::UShort, 1, 0);
		}
		$document = TTIFFDocument::fromString("II*\0" . pack('V', 8) . pack('v', 4000) . $fields . pack('V', 0));
		self::assertSame(range(1, 4000), array_keys($document->getIfd(0)->getTags()));
	}

	public function testProfileTagsThatShareBytesShareOneCopy()
	{
		// A profile's three tone curves at one element, as profiles are written.
		$curve = ICCProfileBuilder::curvGamma(2.2);
		$profile = TICCProfile::parse(ICCProfileBuilder::build(['rTRC' => $curve, 'gTRC' => $curve, 'bTRC' => $curve]));
		self::assertNotNull($profile);
		self::assertTrue($profile->sharesData('rTRC', 'bTRC'));

		// A thousand entries, each naming all of the profile but for a byte more or less.
		$count = 1000;
		$length = 128 + 4 + 12 * $count + 16000;
		$table = '';
		for ($i = 0; $i < $count; $i++) {
			$table .= pack('NNN', 0x41000000 + $i, 1, $length - 2 - $i);
		}
		$bytes = pack('N', $length) . str_repeat("\0", 32) . 'acsp' . str_repeat("\0", 88) . pack('N', $count) . $table . str_repeat("\0", 16000);
		self::assertNull(TICCProfile::parse($bytes));

		// The same thousand at exactly the same bytes are one copy, and a profile.
		$table = '';
		for ($i = 0; $i < $count; $i++) {
			$table .= pack('NNN', 0x41000000 + $i, 1, $length - 1);
		}
		$bytes = pack('N', $length) . str_repeat("\0", 32) . 'acsp' . str_repeat("\0", 88) . pack('N', $count) . $table . str_repeat("\0", 16000);
		self::assertCount($count, TICCProfile::parse($bytes)->getTagSignatures());
	}

	// ---- JPEG segments ----------------------------------------------------------------

	public function testASegmentShorterThanItsOwnLengthFieldIsRefused()
	{
		// Each such marker used to be given the rest of the file as its payload.
		foreach ([0, 1] as $length) {
			$jpeg = $this->jpeg(str_repeat("\xFF\xE1" . pack('n', $length), 2000));
			try {
				TJPEG::fromString($jpeg);
				self::fail("a segment of length $length was read");
			} catch (TIOException $e) {
				self::assertStringContainsString('shorter than the length field', $e->getMessage());
			}
			try {
				TJPEG::fromStreamLazy(TStream::fromString($jpeg));
				self::fail("a segment of length $length was read lazily");
			} catch (TIOException $e) {
				self::assertStringContainsString('shorter than the length field', $e->getMessage());
			}
		}
	}

	public function testThousandsOfSegmentsAreReadOnce()
	{
		// Asking, for every segment, whether one of its kind was seen by looking through
		// all of them is the square of their number.
		$segment = "\xFF\xED" . pack('n', 4) . 'ab';
		$jpeg = $this->jpeg(str_repeat($segment, 4000));
		$image = TJPEG::fromString($jpeg);
		self::assertSame($jpeg, $image->toBinary());
	}

	public function testASegmentTooLongForItsLengthIsNotWritten()
	{
		// Written anyway, the sixteen-bit length wraps and the rest of the file is read as
		// something else: no picture is left.
		// The setter refuses such a block; one that grows once it is set is refused by
		// the write.
		$image = TJPEG::fromString($this->jpeg(''));
		$exif = new TEXIF();
		$exif->getExifIfd(true)->setTagValues(0x927C, TTIFFDataType::Undefined, str_repeat('m', 70000));
		try {
			$image->setEXIF($exif);
			self::fail('A block longer than a segment was taken.');
		} catch (TIOException $e) {
			self::assertStringContainsString('at most 65533 bytes', $e->getMessage());
		}
		self::assertNull($image->getEXIF());
		$exif = new TEXIF();
		$image->setEXIF($exif);
		$exif->getExifIfd(true)->setTagValues(0x927C, TTIFFDataType::Undefined, str_repeat('m', 70000));
		$this->expectException(TIOException::class);
		$this->expectExceptionMessage('at most 65533 bytes');
		$image->toBinary();
	}

	public function testTheTablesOfASegmentAreJudgedWithoutARecordOfEach()
	{
		// The conditioning of an arithmetic coder is two bytes a table, so a segment holds
		// a table for every two bytes of it.  A record of each, to say which the picture
		// uses, cost over a hundred times the bytes they were read from, counted by no
		// ceiling: a quarter of a megabyte of them ran a report and every scrub out of
		// memory under a limit of thirty-two.  They are gone through where they lie.
		$tables = str_repeat("\x00\x10\x11\x20", 500);   // DC table 0, which the scans select, and AC table 1, which none does
		$segment = "\xFF\xCC" . pack('n', 2 + strlen($tables)) . $tables;
		$quantization = "\xFF\xDB" . pack('n', 67) . "\0" . str_repeat("\x01", 64);
		$scan = "\xFF\xDA" . pack('nC', 8, 1) . "\x01\x00\x00\x3F\x00" . "\x00";
		$picture = static fn (int $frame, string $conditioning): string => "\xFF\xD8" . $quantization . $conditioning
			. "\xFF" . chr($frame) . pack('nCnnC', 11, 8, 1, 1, 1) . "\x01\x11\x00" . $scan . $conditioning . $scan . "\xFF\xD9";
		$used = "\xFF\xCC" . pack('n', 4) . "\x00\x10";
		$readers = [
			'read whole' => static fn (string $bytes): TJPEG => TJPEG::fromString($bytes),
			'read lazily' => static fn (string $bytes): TJPEG => TJPEG::fromStreamLazy(TestIOHelper::dataResource($bytes)),
		];
		// In a picture coded with it, the last table of a number a scan selects is the
		// picture's; in one coded with Huffman tables the segments go whole.
		$cases = [
			'arithmetic' => [TJPEG::SOF9, $picture(TJPEG::SOF9, $used), '2 segments, ' . 2 * (strlen($tables) - 2) . ' bytes: '],
			'Huffman' => [TJPEG::SOF0, $picture(TJPEG::SOF0, ''), '2 segments, ' . 2 * strlen($tables) . ' bytes: '],
		];
		$found = [];
		$expected = [];
		$peak = 0;
		foreach ($cases as $coding => [$frame, $clean, $count]) {
			$file = $picture($frame, $segment);
			foreach ($readers as $how => $read) {
				$read($clean)->clearPrivateData();   // every class a scrub loads, before memory is measured
				$jpeg = $read($file);
				memory_reset_peak_usage();
				$held = memory_get_usage();
				$report = $jpeg->getUnreadData()['tables the picture does not use'] ?? '';
				$removed = $jpeg->clearPrivateData(TPrivacyCategory::UnknownBlock);
				$peak = max($peak, memory_get_peak_usage() - $held);
				$target = TestIOHelper::memoryResource();
				$jpeg->streamTo($target);
				rewind($target);
				$found["$coding, $how"] = [substr($report, 0, strlen($count)), $removed, bin2hex((string) stream_get_contents($target))];
				$expected["$coding, $how"] = [$count, 1, bin2hex($clean)];
			}
		}
		// A record of each table was three hundred times the segment, over half a megabyte
		// here; what is held is the segment in hand, and what a scrub holds of any file.
		self::assertLessThan(64 * strlen($segment), $peak);
		self::assertSame($expected, $found);
	}

	public function testAJumbfBoxIsPutTogetherFromTheSegmentsWhereTheyLie()
	{
		// The fragments of every box were gathered as a list, joined, read into a box and
		// written out again to be compared, so a file that is one box was held four times
		// over beside itself while it was opened.  A box is joined from the bytes of the
		// file, one box at a time, and read: the box in hand, and the box as it is kept.
		$box = pack('N', 8 + 2000000) . 'json' . str_repeat('j', 2000000);
		$box = pack('N', 8 + 25 + strlen($box)) . 'jumb' . pack('N', 25) . 'jumd' . str_repeat("\x11", 16) . "\0" . $box;
		$segments = '';
		foreach (str_split(substr($box, 8), 60000) as $index => $fragment) {
			$segments .= "\xFF\xEB" . pack('n', 2 + 16 + strlen($fragment)) . 'JP' . pack('nN', 1, $index + 1) . substr($box, 0, 8) . $fragment;
		}
		$file = $this->jpeg($segments);
		TJPEG::fromString($this->jpeg(''));   // the classes a read loads, before memory is measured
		memory_reset_peak_usage();
		$held = memory_get_usage();
		$jpeg = TJPEG::fromString($file);
		$peak = memory_get_peak_usage() - $held;
		self::assertCount(1, $jpeg->getJumbfBoxes());
		self::assertSame(2000000, strlen((string) $jpeg->getJumbfBoxes()[0]->getContentData()));
		self::assertSame($file, $jpeg->toBinary());
		self::assertLessThan(3 * strlen($file), $peak);
	}

	public function testFragmentsAreSortedByTheirNumbersWhateverTheNumbersAre()
	{
		// The fragments of a JUMBF box and the parts of an extended packet are put in the
		// order of the numbers the file gives them, and a number taken twice is found:
		// numbered far apart, out of the order of the file, or twice, they read as they say.
		$count = 48;
		$jumbf = function (array $numbers): TJPEG {
			// One box of as many boxes as fragments, the fragment numbered n holding the box
			// that is n-th in the sequence, whatever its place in the file.
			$order = $numbers;
			sort($order);
			$length = 8 + 12 * count($numbers);
			$segments = '';
			foreach ($numbers as $number) {
				$segments .= "\xFF\xEB" . pack('n', 2 + 16 + 12) . 'JP' . pack('nN', 1, $number) . pack('N', $length) . 'jumb' . pack('N', 12) . 'free' . pack('N', (int) array_search($number, $order, true));
			}
			return TJPEG::fromString($this->jpeg($segments));
		};
		$box = static fn (TJPEG $jpeg): array => array_map(static fn (TJUMBFBox $box): string => bin2hex($box->toBinary()), $jpeg->getJumbfBoxes());
		$inOrder = $box($jumbf(range(0, $count - 1)));
		self::assertCount(1, $inOrder);
		$far = range(0, 65536 * ($count - 1), 65536);
		$read = [
			'numbered far apart' => $box($jumbf($far)),
			'out of the order of the file' => $box($jumbf(array_reverse($far))),
			'a number twice' => $box($jumbf([...range(0, $count - 2), 7])),
		];
		self::assertSame(['numbered far apart' => $inOrder, 'out of the order of the file' => $inOrder, 'a number twice' => []], $read);

		// Boxes of other types, numbered so that the keys of their types share a slot of
		// PHP's hash table (DJBX33A), are each read, in the order of the file.
		$names = [];
		$segments = '';
		for ($i = 0; count($names) < $count; $i++) {
			$type = chr(97 + $i % 26) . chr(97 + intdiv($i, 26) % 26) . 'zz';
			$hash = 5381;
			foreach (str_split($type) as $character) {
				$hash = ($hash * 33 + ord($character)) & 0xFFFFFFFF;
			}
			$need = (0x1234 - ($hash * 1089)) & 0xFFFF;
			if ($need > 33 * 255 + 32) {
				continue;
			}
			$high = min(255, intdiv($need, 33));
			$segments .= "\xFF\xEB" . pack('n', 18) . 'JP' . chr($high) . chr($need - 33 * $high) . pack('N', 1) . pack('N', 8) . $type;
			$names[] = $type;
		}
		$types = array_map(static fn (TJUMBFBox $box): string => $box->getType(), TJPEG::fromString($this->jpeg($segments))->getJumbfBoxes());
		self::assertSame($names, $types);

		// The parts of an extended packet, out of order and with a second part at one
		// offset after the first, are the packet; parts numbered past its length are not.
		$packet = TXMP::blank();
		$packet->setProperty(TXMP::NS_DC, 'source', str_repeat('extended ', 200));
		$text = $packet->toPacketText(false);
		$digest = strtoupper(md5($text));
		$main = TXMP::blank();
		$main->setProperty(TXMP::NS_NOTE, 'HasExtendedXMP', $digest);
		$extended = function (array $parts, int $total) use ($main, $digest): TJPEG {
			$payload = TJPEG::XMP_IDENTIFIER . $main->toPacketText(false);
			$segments = "\xFF\xE1" . pack('n', 2 + strlen($payload)) . $payload;
			foreach ($parts as [$offset, $bytes]) {
				$payload = TJPEG::XMP_EXTENSION_IDENTIFIER . $digest . pack('NN', $total, $offset) . $bytes;
				$segments .= "\xFF\xE1" . pack('n', 2 + strlen($payload)) . $payload;
			}
			return TJPEG::fromString($this->jpeg($segments));
		};
		$parts = array_map(static fn (int $offset): array => [$offset, substr($text, $offset, 40)], range(0, strlen($text) - 1, 40));
		$source = static fn (TJPEG $jpeg): mixed => $jpeg->getXMP()?->getProperty(TXMP::NS_DC, 'source');
		$read = [
			'in order' => $source($extended($parts, strlen($text))),
			'out of order, an offset twice' => $source($extended([...array_reverse($parts), [40, str_repeat('x', 40)]], strlen($text))),
			'numbered far apart' => $source($extended(array_map(static fn (int $at): array => [$at * 65536, 'x'], range(0, $count - 1)), 1)),
		];
		self::assertSame(['in order' => str_repeat('extended ', 200), 'out of order, an offset twice' => str_repeat('extended ', 200), 'numbered far apart' => null], $read);
	}

	public function testWhatTheFileNumbersIsSortedAsAList()
	{
		// Kept in tables keyed by the numbers the file gives them, and boxes by a key made
		// of their type, fragments whose numbers or names all fall to one slot of PHP's hash
		// table cost the square of their count to store: 26,000 segments took a second and
		// a half to open.  What the file numbers is sorted as a list, and the list is what
		// the boxes and the packet are read from.
		$jumbf = '';
		foreach ([65536 * 2, 0, 65536] as $number) {
			$jumbf .= "\xFF\xEB" . pack('n', 18) . 'JP' . pack('nN', 1, $number) . pack('N', 8) . 'jumb';
		}
		$packet = TXMP::blank();
		$packet->setProperty(TXMP::NS_DC, 'source', 'extended');
		$text = $packet->toPacketText(false);
		$digest = strtoupper(md5($text));
		$main = TXMP::blank();
		$main->setProperty(TXMP::NS_NOTE, 'HasExtendedXMP', $digest);
		$payload = TJPEG::XMP_IDENTIFIER . $main->toPacketText(false);
		$extended = "\xFF\xE1" . pack('n', 2 + strlen($payload)) . $payload;
		foreach ([[40, substr($text, 40)], [0, substr($text, 0, 40)]] as [$offset, $part]) {
			$payload = TJPEG::XMP_EXTENSION_IDENTIFIER . $digest . pack('NN', strlen($text), $offset) . $part;
			$extended .= "\xFF\xE1" . pack('n', 2 + strlen($payload)) . $payload;
		}
		$file = $this->jpeg($jumbf . $extended);
		TSortingJpeg::$sorted = [];
		$sorting = TSortingJpeg::fromString($file);
		$plain = TJPEG::fromString($file);
		$read = static fn (TJPEG $jpeg): array => [
			array_map(static fn (TJUMBFBox $box): string => bin2hex($box->toBinary()), $jpeg->getJumbfBoxes()),
			$jpeg->getXMP()?->getProperty(TXMP::NS_DC, 'source'),
		];
		self::assertSame([[bin2hex(pack('N', 8) . 'jumb')], 'extended'], $read($plain));
		self::assertSame($read($plain), $read($sorting));
		self::assertSame(['finalizeJumbf' => [3, true], 'mergeExtendedXmp' => [2, true]], TSortingJpeg::$sorted);
	}

	public function testTheSegmentsOfACarrierAreComparedWithWhereItWasReadOnce()
	{
		// Every segment of a carrier compared the carrier's places in the list with those it
		// was read from, so a carrier of n segments cost n times n: 55,000 Photoshop
		// segments, a megabyte, took a minute to open.  The places of each carrier are
		// compared once a list, however many segments it has.
		$segment = static fn (int $marker, string $payload): string => "\xFF" . chr($marker) . pack('n', 2 + strlen($payload)) . $payload;
		$files = [
			'Photoshop segments' => static fn (int $at): string => $segment(0xED, "Photoshop 3.0\0" . ($at === 0 ? '8BIM' : 'x')),
			'JUMBF segments' => static fn (int $at): string => $segment(0xEB, 'JP' . pack('nN', 1, $at + 1)),
		];
		$found = [];
		foreach ($files as $what => $one) {
			$file = $this->jpeg($segment(0xFE, 'a comment') . implode('', array_map($one, range(0, 199))));
			TPlaceComparingJpeg::$compared = 0;
			$jpeg = TPlaceComparingJpeg::fromString($file);
			$jpeg->replaceSegments($jpeg->getSegments());
			$jpeg->clearPrivateData(TPrivacyCategory::Description);
			$found[$what] = TPlaceComparingJpeg::$compared <= 8;
		}
		self::assertSame(['Photoshop segments' => true, 'JUMBF segments' => true], $found);
	}

	public function testTheFurtherImagesAreReadOnceHoweverManyRemovalsAScrubMakes()
	{
		// Every removal from the first image changes its segments, and each change had the
		// further images read again to see that they still were images: a file of three
		// images and a dozen findings took most of a minute.  They are read again only when
		// the bytes they lie in change.
		$further = $this->jpeg("\xFF\xFE" . pack('n', 9) . 'comment');
		$segment = static fn (int $marker, string $payload): string => "\xFF" . chr($marker) . pack('n', 2 + strlen($payload)) . $payload;
		$jfif = $segment(0xE0, "JFIF\0\1\1\0\0\1\0\1\0\0x");
		$findings = 'stray' . $segment(0xF5, 'x') . $segment(0xE5, 'x') . $segment(0xDC, 'xx') . $segment(0xDD, "\0\0x") . $segment(0xDB, "\x0F" . str_repeat('t', 64))
			. $jfif . $jfif . $segment(0xEC, 'Type=x') . $segment(0xE1, TJPEG::XMP_EXTENSION_IDENTIFIER . 'x');
		$index = static fn (string $table): string => "MPF\0II*\0" . pack('V', 8) . pack('v', 3)
			. pack('vvV', 0xB000, 7, 4) . '0100' . pack('vvVV', 0xB001, 4, 1, 2) . pack('vvVV', 0xB002, 7, 32, 50) . pack('V', 0) . $table;
		$app2 = static fn (string $table): string => "\xFF\xE2" . pack('n', 2 + strlen($index($table))) . $index($table);
		$first = strlen($this->jpeg($app2(str_repeat("\0", 32)) . $findings));
		$file = $this->jpeg($app2(pack('V3v2', 0x20030000, $first, 0, 0, 0) . pack('V3v2', 0x020002, strlen($further), $first - 10, 0, 0)) . $findings) . $further;
		$jpeg = TCountingJpeg::fromString($file);
		self::assertSame([10, 3], [$jpeg->clearPrivateData(), $jpeg->reads]);
	}

	// ---- reads are bounded by what the stream holds -----------------------------------

	public function testAThumbnailThatClaimsTwoGigabytesIsNoThumbnail()
	{
		// The scan reads the thumbnail with one more seek, at the length the second
		// directory states for it: asked of a reader that makes room before it reads, the
		// forty bytes that are there cost two gigabytes.
		$ifd0 = pack('v', 1) . pack('vvVV', 0x0100, 3, 1, 1) . pack('V', 26);
		$ifd1 = pack('v', 2) . pack('vvVV', 0x0201, 4, 1, 56) . pack('vvVV', 0x0202, 4, 1, 0x7FFFFFF0) . pack('V', 0);
		$tiff = "II*\0" . pack('V', 8) . $ifd0 . $ifd1 . str_repeat('t', 40);
		$exif = TEXIF::scanStream(TStream::fromString($tiff));
		self::assertNull($exif->getThumbnail());
		self::assertSame(1, $exif->getIfd0()->getTagValue(0x0100));
		// One that is all there is still read.
		$tiff = substr_replace($tiff, pack('V', 40), 48, 4);
		$exif = TEXIF::scanStream(TStream::fromString($tiff));
		self::assertSame(str_repeat('t', 40), $exif->getThumbnail());
	}

	public function testALazyReadOfAPngChunkThatClaimsTwoGigabytesHoldsWhatTheFileDoes()
	{
		// Neither reader asks the file for the length the chunk states: each reads the
		// forty bytes that are there, and the two say and write the same.
		$png = "\x89PNG\r\n\x1A\n" . pack('N', 13) . 'IHDR' . pack('NNCCCCC', 1, 1, 8, 0, 0, 0, 0) . pack('N', 0)
			. pack('N', 0x7FFFFFF0) . 'tEXt' . str_repeat('x', 40);
		$lazy = TPNG::fromStreamLazy(TStream::fromString($png));
		$eager = TPNG::fromString($png);
		self::assertSame(str_repeat('x', 40), $lazy->getChunks()[1]->getData());
		self::assertSame($eager->getUnreadData(), $lazy->getUnreadData());
		self::assertSame($eager->toBinary(), $lazy->toBinary());
	}

	public function testALazyReadOfARiffChunkThatClaimsTwoGigabytesHoldsWhatTheFileDoes()
	{
		// Cut where the container ends, as the eager reader cuts it: nothing is counted,
		// held or sought by the number the chunk states.
		$webp = 'RIFF' . pack('V', 60) . 'WEBP' . 'EXIF' . pack('V', 0x7FFFFFF0) . str_repeat('x', 40);
		$lazy = TWebP::fromStreamLazy(TStream::fromString($webp));
		$eager = TWebP::fromString($webp);
		self::assertSame(str_repeat('x', 40), $lazy->getRIFF()->getChunk('EXIF')->getData());
		self::assertSame($eager->getRIFF()->getChunk('EXIF')->getData(), $lazy->getRIFF()->getChunk('EXIF')->getData());
		self::assertSame($eager->toBinary(), $lazy->toBinary());
	}

	// ---- nesting, searching and tables ------------------------------------------------

	public function testBoxesNestedSixteenDeepAreWalkedWhereTheyLie()
	{
		// Walked on a copy of each payload, sixteen levels hold the file thirty-two times.
		$inner = ContainerFixtures::box('free', str_repeat("\0", 1 << 20));
		for ($i = 0; $i < 17; $i++) {
			$inner = ContainerFixtures::box('moov', $inner);
		}
		$bytes = ContainerFixtures::box('ftyp', 'isom' . pack('N', 0) . 'isom') . $inner;
		$file = TBMFF::fromString($bytes);
		self::assertSame($bytes, $file->toBinary());

		// A FullBox too short for its own header holds no children, and is written as the
		// bytes it is: padded out to the header, it moved everything after it.
		$ftyp = ContainerFixtures::box('ftyp', 'heic' . pack('N', 0) . 'mif1');
		$short = TBMFF::fromString($ftyp . ContainerFixtures::box('meta', "\0\0") . ContainerFixtures::box('free', 'x'));
		self::assertSame($ftyp . ContainerFixtures::box('meta', "\0\0") . ContainerFixtures::box('free', 'x'), $short->toBinary());

		// A sixty-four-bit length and a box that runs to the end, nested, written back as found.
		$large = pack('N', 1) . 'moov' . pack('NN', 0, 16 + 12) . ContainerFixtures::box('free', 'abcd');
		$toEnd = pack('N', 0) . 'moov' . ContainerFixtures::box('free', 'tail') . 'xyz';
		[$boxes, $rest] = TBMFFBox::parseSequence($large . 'r');
		self::assertSame('r', $rest);
		self::assertSame($large, $boxes[0]->toBinary());
		[$boxes] = TBMFF::BoxClass::parseSequence($large . $toEnd);
		self::assertSame($large . $toEnd, implode('', array_map(static fn (TBMFFBox $box): string => $box->toBinary(), $boxes)));
	}

	public function testTheRowsOfAStillsTablesAreCountedAsItsBoxesAre()
	{
		// A row of the item location table is ten bytes in the file and an array of
		// numbers once read, and no box counts it: 600,000 of them in six megabytes took
		// more memory than a process of 128 MiB has, which no caller can catch.  The same
		// goes for the associations of items with properties, a byte each.
		$box = [ContainerFixtures::class, 'box'];
		$full = [ContainerFixtures::class, 'fullBox'];
		$ftyp = $box('ftyp', 'heic' . pack('N', 0) . 'mif1heic');
		$handler = $box('hdlr', str_repeat("\0", 8) . 'pict' . str_repeat("\0", 12));
		$tables = [
			'item locations' => $full('iloc', chr(0x44) . chr(0) . pack('N', 20000) . str_repeat(pack('NnnnNN', 7, 0, 0, 1, 0, 0), 20000), 2),
			'property associations' => $box('iprp', $box('ipco') . $box('ipma', pack('NN', 0, 100) . str_repeat(pack('n', 7) . chr(255) . str_repeat("\x01", 255), 100))),
		];
		// Under a ceiling a small process has, so that the test costs what such a process could pay.
		TImageFile::setMaxParts(4096);
		foreach ($tables as $what => $table) {
			$bytes = $ftyp . $full('meta', $handler . $table) . $box('mdat', 'picture bytes');
			try {
				TBMFF::fromString($bytes);
				self::fail("$what: a table of more rows than the file may hold parts was read");
			} catch (TIOException $e) {
				self::assertStringContainsString('TImageFile::setMaxParts()', $e->getMessage(), $what);
			}
		}
		// The entries that describe items make an item each and no box: under the ceiling
		// both ways, a file of them is read at the cost of its items.
		$entries = str_repeat($full('infe', pack('nn', 1, 0) . 'hvc1' . "\0", 2), 5000);
		$file = TBMFF::fromString($ftyp . $full('meta', $handler . $full('iinf', pack('n', 0xFFFF) . $entries)) . $box('mdat', 'picture bytes'));
		self::assertCount(1, $file->getItems(), 'an entry that repeats an id describes nothing');
		self::assertSame([], $file->getBox(TBMFF::MetaBox)?->getChild(TBMFF::ItemInfoBox)?->getChildren());
	}

	public function testTheExtentsOfAnItemThatNameTheSameBytesAreNotReadOverAndOver()
	{
		// An item is what its extents hold, in turn, and every extent may name the whole
		// file: two hundred of them in a file of a megabyte would be read as two hundred
		// megabytes.  What they reach together is held to what the file holds, and past
		// that the item reads as none; extents in the item data box alike.
		$box = [ContainerFixtures::class, 'box'];
		$full = [ContainerFixtures::class, 'fullBox'];
		$ftyp = $box('ftyp', 'heic' . pack('N', 0) . 'mif1heic');
		$handler = $box('hdlr', str_repeat("\0", 8) . 'pict' . str_repeat("\0", 12));
		$entries = $full('iinf', pack('n', 2) . $full('infe', pack('nn', 1, 0) . 'hvc1' . "\0", 2) . $full('infe', pack('nn', 2, 0) . 'Exif' . "\0", 2));
		$media = str_repeat("\x11", 1 << 16);
		$faults = [];
		foreach ([0 => 'the file', 1 => 'the item data box'] as $method => $where) {
			$rows = pack('nnnNn', 1, 0, 0, 0, 1) . pack('NN', 0, 16)
				. pack('nnnNn', 2, $method, 0, 0, 200) . str_repeat(pack('NN', 0, 1 << 16), 200);
			$bytes = $ftyp . $full('meta', $handler . $entries . $full('iloc', chr(0x44) . chr(0x40) . pack('n', 2) . $rows, 1)
				. $box('idat', $media)) . $box('mdat', $media);
			$file = TBMFF::fromString($bytes);
			if ($file->getEXIF() !== null || $file->getItemData($file->getItem('Exif')) !== null) {
				$faults[] = $where;
			}
		}
		self::assertSame([], $faults);
	}

	public function testTheTablesOfATrackAreWalkedByTheirBytesAndNotByWhatTheyState()
	{
		// The tables that say where a track's samples lie state three counts in four
		// bytes each: how many chunks, how many samples in each, and how many sizes.
		// Four thousand million of any is twelve bytes of table.  The walk steps through
		// the rows the tables hold and multiplies where every sample has one size, and of
		// a track that stays no chunk is kept, however many it has.
		$full = [ContainerFixtures::class, 'fullBox'];
		$entry = [ContainerFixtures::class, 'sampleEntry'];
		$ftyp = ContainerFixtures::box('ftyp', 'isom' . pack('N', 0) . 'isommp41');
		// A thousand chunks of one sample: of a byte each, the first so many bytes after the last.
		$chunks = static function (int $step, int $size): string {
			for ($offsets = '', $i = 0; $i < 1000; $i++) {
				$offsets .= pack('N', 32 + $step * $i);
			}
			return ContainerFixtures::fullBox('stco', pack('N', 1000) . $offsets) . ContainerFixtures::fullBox('stsc', pack('NNNN', 1, 1, 1, 1)) . ContainerFixtures::fullBox('stsz', pack('NN', $size, 1000));
		};
		$movie = static fn (string $media, string $pictures, string $telemetry, string $more = ''): string => $ftyp . ContainerFixtures::box('mdat', $media)
			. ContainerFixtures::box('moov', $full('mvhd', str_repeat("\0", 96))
				. ContainerFixtures::track(1, 'vide', $entry('avc1'), $pictures, $more) . ContainerFixtures::track(2, 'meta', $entry('gpmd'), $telemetry));
		$frames = str_repeat("\x11", 1000);
		$stated = [
			'chunks' => $full('stco', pack('NN', 0xFFFFFFFF, 1032)) . $full('stsc', pack('NNNN', 1, 1, 1, 1)) . $full('stsz', pack('NNN', 0, 1, 11)),
			'samples of one size in a chunk' => $full('stco', pack('NN', 1, 1032)) . $full('stsc', pack('NNNN', 1, 1, 0xFFFFFFFF, 1)) . $full('stsz', pack('NN', 1, 0xFFFFFFFF)),
			'samples of a size each in a chunk' => $full('stco', pack('NN', 1, 1032)) . $full('stsc', pack('NNNN', 1, 1, 0xFFFFFFFF, 1)) . $full('stsz', pack('NNN', 0, 0xFFFFFFFF, 11)),
		];
		$faults = [];
		foreach ($stated as $what => $tables) {
			$file = TBMFF::fromString($bytes = $movie($frames . "SECRET-gps\0", $chunks(1, 1), $tables));
			if (!isset($file->getUnreadData()[TBMFF::UnlocatedTracks]) || $file->clearPrivateData() !== 0 || $file->toBinary() !== $bytes) {
				$faults[] = $what;
			}
		}
		self::assertSame([], $faults);

		// Chunks may name the same bytes any number of times, and are joined before one
		// list is held against another.  Held each against each, eight thousand chunks
		// that were the whole of the media data against eight thousand of a byte took 25
		// seconds, and the other way about more than a gibibyte; a thousand of each are
		// here to be joined.
		$zeroed = [];
		foreach ([[$chunks(0, 2000), $chunks(2, 1)], [$chunks(2, 1), $chunks(0, 2000)]] as [$pictures, $telemetry]) {
			$file = TBMFF::fromString($movie(str_repeat("\x11", 2000), $pictures, $telemetry));
			$file->clearPrivateData(TPrivacyCategory::Location);
			$zeroed[] = substr_count(substr($file->toBinary(), 32, 2000), "\x11\0");
		}
		self::assertSame([0, 1000], $zeroed, 'bytes the pictures name too stay, and the rest of the track is zeros');

		// The references a track makes to a track that goes are written where they lie:
		// forty thousand of them, each copied with the rest to be changed, were the
		// square of half a megabyte.
		$references = ContainerFixtures::box('tref', str_repeat(ContainerFixtures::box('cdsc', pack('N', 2)), 40000));
		$file = TBMFF::fromString($movie("KEEP-frame\0SECRET-gps\0", ContainerFixtures::sampleTables([32 => [11]]), ContainerFixtures::sampleTables([43 => [11]]), $references));
		self::assertSame(1, $file->clearPrivateData(TPrivacyCategory::Location));
		self::assertSame([0, 1], [substr_count($file->toBinary(), 'cdsc'), substr_count($file->toBinary(), 'KEEP-frame')]);

		// Runs of chunks are as many as the table holds, whatever it states.  And under
		// the ceiling of a small process the thousand chunks of the video are gone
		// through and not held: the one chunk of the track that goes is all that is.
		$bytes = $movie($frames . "SECRET-gps\0", $chunks(1, 1), $full('stco', pack('NN', 1, 1032)) . $full('stsc', pack('NNNN', 0xFFFFFFFF, 1, 1, 1)) . $full('stsz', pack('NNN', 0, 1, 11)));
		TImageFile::setMaxParts(100);
		$file = TBMFF::fromString($bytes);
		self::assertSame(1, $file->clearPrivateData(TPrivacyCategory::Location));
		self::assertStringEndsWith($frames . str_repeat("\0", 11), substr($file->toBinary(), 0, 1043));
	}

	public function testTheElementsOfAPacketAreGoneThroughOnce()
	{
		// Every element of a packet was gone through as a list by tag name, which PHP 8.2
		// walks from its start again for each element it hands out: twenty thousand
		// keywords took over a second to report on and as long again to merge.  Asked of
		// XPath, the list is made once.
		$keywords = '';
		for ($i = 0; $i < 10000; $i++) {
			$keywords .= "<rdf:li>k$i</rdf:li>";
		}
		$packet = TXMP::parse('<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">'
			. '<rdf:Description rdf:about="" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:unused="u:unused"><dc:subject><rdf:Bag>'
			. $keywords . '</rdf:Bag></dc:subject></rdf:Description></rdf:RDF></x:xmpmeta>');
		$merged = TXMP::blank();
		$merged->merge($packet);
		self::assertSame([['properties of unknown purpose'], 10000], [array_keys($packet->getUnreadData()), count((array) $merged->getProperty(TXMP::NS_DC, 'subject'))]);
	}

	public function testAPacketWithNoTrailerIsLookedForOnce()
	{
		// Four thousand XMP extensions and no trailer anywhere in a megabyte: looked for from
		// each of them, that is the file read four thousand times.
		$extension = "!\xFF\x0BXMP DataXMP\0";
		$gif = 'GIF89a' . pack('vvCCC', 1, 1, 0, 0, 0) . str_repeat($extension, 4000) . ';' . str_repeat("\x01\xFF", 500000);
		$image = TGIF::fromString($gif);
		self::assertNull($image->getXmpText());
		self::assertCount(4000, $image->getBlocks());

		// Two packets, each with its trailer: the second is found past the first.
		$magic = "\x01" . implode('', array_map('chr', range(255, 0))) . "\0";
		$packet = static fn (string $xmp): string => "!\xFF\x0BXMP DataXMP" . $xmp . $magic;
		$gif = 'GIF89a' . pack('vvCCC', 1, 1, 0, 0, 0) . $packet('<x:one/>') . $packet('<x:two/>') . ';';
		$image = TGIF::fromString($gif);
		self::assertSame($gif, $image->toBinary());
		self::assertSame('<x:one/>', $image->getXmpText());
	}

	public function testAPacketIsMergedInOneWalkOfEach()
	{
		// Extended XMP is merged into the main packet as a JPEG is opened.  Each property
		// was looked up in both packets in turn, and the namespaces of every description
		// listed for it besides: 363 kilobytes of properties took over thirty seconds.
		$open = '<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#"';
		$description = '<rdf:Description rdf:about="" xmlns:e="http://example.org/e/"';
		$properties = '';
		for ($i = 0; $i < 300; $i++) {
			$properties .= "<e:p$i>v</e:p$i>";
		}
		$main = TCountingXMP::parse($open . '>' . $description . ' e:p0="main"/></rdf:RDF></x:xmpmeta>');
		$other = TCountingXMP::parse($open . '>' . $description . '>' . $properties . '</rdf:Description></rdf:RDF></x:xmpmeta>');
		$main->merge($other);
		self::assertLessThan(10, $main->walks);
		self::assertLessThan(10, $other->walks);
		self::assertCount(300, $main->getPropertyNames());
		self::assertSame('v', $main->getProperty('http://example.org/e/', 'p0'));

		// Namespaces declared once, above the descriptions, are read once: asked of every
		// description they cost the square of their number each time.
		$declared = '';
		for ($i = 0; $i < 300; $i++) {
			$declared .= " xmlns:n$i=\"u:$i\"";
		}
		$wide = TXMP::parse($open . $declared . '>' . str_repeat('<rdf:Description rdf:about=""/>', 300) . '</rdf:RDF></x:xmpmeta>');
		self::assertCount(300, $wide->getNamespaces());
		self::assertSame('n299', $wide->prefixFor('u:299'));
	}

	public function testFurtherCopiesAreReadOneAtATimeAndOnlySoMany()
	{
		TestExtensions::requireZlib();
		// Every copy of a carrier beside the one that is read was read and held before any
		// was cleaned: twenty compressed packets of eight megabytes each, in a file of 156
		// kilobytes, were 160 megabytes at once.  Each is now read, cleaned and let go
		// before the next, and only so many are read at all.
		$packet = static function (?string $creator): string {
			$xmp = new TXMP();
			$xmp->setProperty(TXMP::NS_TIFF, 'Orientation', '1');
			if ($creator !== null) {
				$xmp->setProperty(TXMP::NS_DC, 'creator', [$creator]);
			}
			return $xmp->toPacketText();
		};
		$chunk = static fn (string $type, string $data): string => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
		$png = "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', 1, 1, 8, 0, 0, 0, 0));
		for ($i = 0; $i < 20; $i++) {
			// The first is the file's packet and names no one: writing it would leave the file with that one alone.
			$png .= $chunk('iTXt', "XML:com.adobe.xmp\0\x01\0\0\0" . gzcompress($packet($i === 0 ? null : sprintf('SECRET-%02d', $i))));
		}
		$png .= $chunk('IDAT', (string) gzcompress("\0\0")) . $chunk('IEND', '');
		$creators = static fn (TPNG $file): int => count(array_filter(
			$file->getChunks(),
			static fn ($held): bool => str_contains($held->getData(), 'SECRET-') || str_contains((string) @gzuncompress(substr($held->getData(), 22)), 'SECRET-'),
		));

		// The first packet is the file's; of the nineteen beside it sixteen are read.
		$file = TLivePNG::fromString($png);
		self::assertSame(19, $creators($file));
		$report = $file->getUnreadData();
		self::assertSame(['metadata chunks not read'], array_keys($report));
		self::assertStringStartsWith('3 chunks', $report['metadata chunks not read']);
		self::assertSame(16, $file->clearPrivateData(TPrivacyCategory::Author));
		self::assertLessThanOrEqual(3, TLiveXMP::$most, 'the packets are never all held at once');
		$round = TPNG::fromString($file->toBinary());
		self::assertSame(3, $creators($round), 'the ones that were not read are as they were');
		self::assertSame(array_keys($report), array_keys($round->getUnreadData()));

		// A scrub of everything removes whole the ones it did not read.
		$file = TPNG::fromString($png);
		$file->clearPrivateData();
		$round = TPNG::fromString($file->toBinary());
		self::assertSame(0, $creators($round));
		self::assertSame([], $round->getUnreadData());

		// A subclass that names a higher number has more of them read.
		$file = TPatientPNG::fromString($png);
		self::assertSame([], $file->getUnreadData());
		$file->clearPrivateData(TPrivacyCategory::Author);
		self::assertSame(0, $creators(TPNG::fromString($file->toBinary())));

		// A container is held to that number whatever it lists: a copy past it is not
		// asked for its bytes.
		$file = TListingGIF::fromString('GIF89a' . pack('vvCCC', 1, 1, 0, 0, 0) . ';');
		$file->listed = TGIF::MaxFurtherCopies + 4;
		self::assertSame(TGIF::MaxFurtherCopies, $file->countReadCopies());
		self::assertSame(TGIF::MaxFurtherCopies, $file->asked);
	}

	public function testAPacketOfMoreMarkupThanIsReadIsNoPacket()
	{
		// The parser under this class compares each attribute of a tag with every other
		// before version 2.12 of it: 40,000 on one tag took three seconds, in a file of
		// half a megabyte.  A packet is judged from its text before the parser sees it.
		$open = '<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#" xmlns:e="u:e">';
		$close = '</rdf:RDF></x:xmpmeta>';
		$description = static function (int $attributes, string $prefix): string {
			$tag = '<rdf:Description rdf:about=""';
			for ($i = 0; $i < $attributes - 1; $i++) {
				$tag .= " e:$prefix$i=\"v\"";
			}
			return $tag . '/>';
		};
		// As many attributes as one tag may have, and as many again on another, are read.
		$most = TXMP::MaxAttributes;
		$packet = TXMP::parse($open . $description($most, 'a') . $description($most, 'b') . $close);
		self::assertNotFalse($packet);
		self::assertSame('v', $packet->getProperty('u:e', 'b7'));
		// One more on a tag is not, though a subclass may name a higher number.
		$over = $open . $description($most + 1, 'a') . $close;
		self::assertFalse(TXMP::parse($over));
		self::assertNotFalse(TPatientXMP::parse($over));

		// Its tags and attributes count as parts, as each becomes a node.
		$small = $open . str_repeat('<rdf:Description rdf:about="" e:p="v"/>', 40) . $close;
		self::assertNotFalse(TXMP::parse($small));
		TImageFile::setMaxParts(100);
		try {
			self::assertFalse(TXMP::parse($small));
			self::assertNotFalse(TXMP::parse($open . str_repeat('<rdf:Description rdf:about="" e:p="v"/>', 20) . $close));
			// The file that holds one says so, and a scrub of everything removes it.
			$exif = new TEXIF();
			$exif->setSignature('');
			$exif->getIfd0()->setTagValues(256, TTIFFDataType::ULong, [1]);
			$exif->setXmpText(str_replace('"v"', '"SECRET-creator"', $small));
			$file = TTIFF::fromString($exif->toBinary());
			self::assertNull($file->getXMP());
			self::assertSame(['XMP packet not read'], array_keys($file->getUnreadData()));
			$file->clearPrivateData();
			self::assertStringNotContainsString('SECRET', $file->toBinary());
		} finally {
			TImageFile::setMaxParts(null);
		}
	}

	public function testAviChunksOfAKindAreRemovedInOnePass()
	{
		// Each removal read the whole chunk list again and merged its padding, and a chunk
		// costs eight bytes: 160 kilobytes of them held a scrub for the whole time limit.
		$chunk = [ContainerFixtures::class, 'chunk'];
		$riff = static fn (string $body): string => 'RIFF' . pack('V', strlen($body)) . $body;
		$body = substr(ContainerFixtures::avi(str_repeat($chunk('vndr', 'SECRET-a'), 300)), 8);
		$after = $chunk('vndr', 'SECRET-b');

		// The index does not measure from the media list, so nothing before it may move:
		// the chunks before it become one run of padding, and the one after it leaves.
		$avi = $riff($body . $after);
		$file = TCountingAVI::fromString($avi);
		self::assertGreaterThan(0, $file->clearPrivateData(TPrivacyCategory::UnknownBlock));
		self::assertLessThan(10, $file->classified);
		$out = $file->toBinary();
		self::assertStringNotContainsString('SECRET', $out);
		self::assertSame(strlen($avi) - strlen($after), strlen($out));
		self::assertSame(strpos($avi, 'movi'), strpos($out, 'movi'));
		self::assertSame(1, substr_count($out, 'JUNK'));
		self::assertSame([], TAVI::fromString($out)->getUnreadData());

		// With no index nothing addresses the media, and with no media list nothing can:
		// the chunks leave and no padding takes their place.
		$noIndex = $riff(substr($body, 0, -24));
		$noMedia = $riff(substr($body, 0, strpos($body, 'LIST', 8)) . substr($body, -24));
		foreach ([$noIndex, $noMedia] as $bytes) {
			$file = TAVI::fromString($bytes);
			$file->clearPrivateData(TPrivacyCategory::UnknownBlock);
			$out = $file->toBinary();
			self::assertStringNotContainsString('SECRET', $out);
			self::assertStringNotContainsString('JUNK', $out);
			self::assertSame(strlen($bytes) - 300 * strlen($chunk('vndr', 'SECRET-a')), strlen($out));
		}
	}

	public function testTheChunksOfAnAviHeaderArePlacedInOnePass()
	{
		// A chunk of the header that goes is found again in its list when it is removed,
		// since removing another kind first may have moved it.  Each was searched for
		// through the whole list: twenty-eight thousand chunks of unknown purpose, in a
		// header of 280 kilobytes, held a scrub for seconds.  A list is gone through once
		// for all of them, so it is asked for its chunks no more often for many than for few.
		$chunk = [ContainerFixtures::class, 'chunk'];
		$file = static function (int $count) use ($chunk): string {
			$stream = $chunk('LIST', 'strl' . $chunk('strh', str_repeat("\0", 56)) . str_repeat($chunk('vndr', 'SECRET-b') . $chunk('dmlh', pack('V', 1) . 'SECRET-c'), $count));
			$header = $chunk('avih', pack('V14', 40000, 0, 0, 0x10, 12, 0, 1, 0, 320, 240, 0, 0, 0, 0) . 'SECRET-f') . $stream
				. str_repeat($chunk('vndr', 'SECRET-a') . $chunk('JUNK', 'SECRET-d'), $count) . $chunk('LIST', 'vndrSECRET-e');
			$body = 'AVI ' . $chunk('LIST', 'hdrl' . $header) . $chunk('LIST', 'movi' . $chunk('00dc', str_repeat("\x11", 64))) . $chunk('idx1', '00dc' . pack('V3', 0x10, 0, 64));
			return 'RIFF' . pack('V', strlen($body)) . $body;
		};
		$asked = [];
		foreach ([3, 100] as $count) {
			$bytes = $file($count);
			$avi = TAviOfCountingLists::fromString($bytes);
			TCountingRiffList::$asked = 0;
			self::assertSame(4, $avi->clearPrivateData(), 'four kinds of them: chunks of unknown purpose, padding that holds data, bytes after the end of a chunk, and a list');
			$asked[] = TCountingRiffList::$asked;
			$out = $avi->toBinary();
			self::assertStringNotContainsString('SECRET', $out);
			self::assertSame([strlen($bytes), strpos($bytes, 'movi')], [strlen($out), strpos($out, 'movi')], 'the header keeps its length, and the media its place');
			self::assertSame([], TAVI::fromString($out)->getUnreadData());
		}
		self::assertSame($asked[0], $asked[1], 'no list is asked for its chunks once for each of them');
	}

	public function testASizeTableIsGoneThroughOnceForAWrite()
	{
		// Ten thousand entries: splicing each size in copies the table every time.
		$count = 10000;
		$table = pack('PPPV', 0, 0, 0, $count) . str_repeat('JUNK' . pack('P', 5), $count - 1) . 'XMP ' . pack('P', 5);
		$body = 'WEBP' . ContainerFixtures::chunk('ds64', $table)
			. ContainerFixtures::chunk('VP8X', "\x04\0\0\0" . str_repeat("\0", 6))
			. ContainerFixtures::chunk('XMP ', '<x/>x');
		$image = TWebP::fromString('RF64' . pack('V', 0xFFFFFFFF) . $body);
		$image->setXmpText('<x:xmpmeta/>');
		$out = $image->toBinary();
		$ds64 = substr($out, 20, strlen($table));
		self::assertSame('XMP ' . pack('P', 12), substr($ds64, -12));
		self::assertSame('JUNK' . pack('P', 5), substr($ds64, 28, 12));   // a chunk the file does not hold keeps its size
		self::assertSame(strlen($out) - 8, unpack('P', $ds64)[1]);
		self::assertSame('XMP ' . pack('V', 0xFFFFFFFF) . '<x:xmpmeta/>', substr($out, -20));

		// A table that states more entries than it holds is read for the ones it holds.
		$table = pack('PPPV', 0, 0, 0, 1000) . 'XMP ' . pack('P', 5);
		$image = TWebP::fromString('RF64' . pack('V', 0xFFFFFFFF) . 'WEBP' . ContainerFixtures::chunk('ds64', $table) . ContainerFixtures::chunk('XMP ', '<x/>x'));
		$out = $image->toBinary();
		self::assertSame('XMP ' . pack('P', 5), substr($out, 20 + 28, 12));
	}

	// ---- a field stored in a type its tag does not take --------------------------------

	/**
	 * A size table states sizes of eight bytes, so one may be a number to which no header
	 * can be added: the sum is no integer, and where the next chunk lies was a type error.
	 * A size is compared with the room left, wherever a RIFF file states one.
	 */
	public function testASizeNothingCanBeAddedToIsComparedWithTheRoomLeft()
	{
		$chunk = static fn (string $id, string $payload, ?int $size = null, string $pad = "\0"): string => $id . pack('V', $size ?? strlen($payload)) . $payload . (strlen($payload) & 1 ? $pad : '');
		$riff = static fn (string $form, string $body, ?int $size = null): string => 'RIFF' . pack('V', $size ?? 4 + strlen($body)) . $form . $body;
		$format = $chunk('fmt ', pack('vvVVvv', 1, 1, 8000, 8000, 1, 8));
		$tags = $chunk('LIST', 'INFO' . $chunk('IART', "SECRET name\0"));
		// A 64-bit file: what its table states for the container, for the sound and for the
		// chunks of one more id, and what follows the format.
		$long = static function (string $body, int $sound = 4, string $id = 'zzzz', int $size = 4, ?int $own = null) use ($chunk, $format): string {
			$table = static fn (int $own): string => $chunk('ds64', pack('PPPV', $own, $sound, 0, 1) . $id . pack('P', $size));
			$body = $format . $body;
			return 'RF64' . pack('V', 0xFFFFFFFF) . 'WAVE' . $table($own ?? 4 + strlen($table(0) . $body)) . $body;
		};
		$sound = 'data' . pack('V', 0xFFFFFFFF) . 'SOUND';   // an odd length, with the end of the file after it
		$movie = static fn (string $header, string $media): string => $riff('AVI ', $chunk('LIST', 'hdrl' . $chunk('avih', str_repeat("\0", 56)) . $header) . $chunk('LIST', 'movi' . $media));
		$frame = $chunk('00dc', 'FRAME0..');
		$places = [
			'the sound' => static fn (int $size): string => $long($tags . $sound, $size),
			'after an odd chunk, the next' => static fn (int $size): string => $long($tags . $chunk('JUNK', "\0", null, '') . $sound, $size),
			'after an odd chunk, one behind its pad' => static fn (int $size): string => $long($chunk('JUNK', "\0", null, '') . $chunk('data', "\xFFSSS", 0xFFFFFFFF) . $tags, 4, "ata\xFF", $size),
			'a chunk the table has a row for' => static fn (int $size): string => $long($tags . 'zzzz' . pack('V', 0xFFFFFFFF) . 'SECRET!', 4, 'zzzz', $size),
			'the container' => static fn (int $size): string => $long($tags . $chunk('data', 'SOUND0..'), 4, 'zzzz', 4, $size),
			'a list' => static fn (int $size): string => $long($chunk('data', 'SOUND0..') . $chunk('LIST', substr($tags, 8), 0xFFFFFFFF), 4, 'LIST', $size),
			'a wave list' => static fn (int $size): string => $long($tags . $chunk('LIST', 'wavl' . $chunk('data', 'SOUND0..'), 0xFFFFFFFF), 4, 'LIST', $size),
			'a chunk of a wave list' => static fn (int $size): string => $riff('WAVE', $format . $tags . $chunk('LIST', 'wavl' . $chunk('data', 'SOUND', null, '') . $chunk('data', 'SOUND0..', $size))),
			'the header of a movie' => static fn (int $size): string => $movie($chunk('IDIT', 'SECRET', null) . $chunk('JUNK', "\0\0", $size), $frame),
			'the media of a movie' => static fn (int $size): string => $movie('', $chunk('LIST', 'rec ' . $chunk('00dc', 'FRAME', null, '') . $chunk('00dc', 'FRAME0..', $size))),
			'a further RIFF chunk' => static fn (int $size): string => $movie('', $frame) . $riff('AVIX', $chunk('LIST', 'movi' . $frame, $size), $size),
			'a chunk of a frame' => static fn (int $size): string => $riff('WEBP', $chunk('VP8X', str_repeat("\0", 10)) . $chunk('ANMF', str_repeat("\0", 16) . $chunk('ALPH', "\0", $size))),
		];
		$classes = ['WAVE' => \Prado\IO\Image\Meta\TEXIFAudio::class, 'AVI ' => TAVI::class, 'WEBP' => TWebP::class];
		$lazily = static function (string $class, string $bytes, mixed ...$more): object {
			$stream = fopen('php://memory', 'w+b');
			fwrite($stream, $bytes);
			return $class::fromStreamLazy($stream, ...$more);
		};
		$read = static fn (TRIFF $riff): array => [$riff->toBinary(), array_map(static fn ($chunk): array => [$chunk->getType(), $chunk->getHeldSize(), $chunk->getPad()], $riff->getChunks())];
		$faults = [];
		foreach ($places as $place => $build) {
			foreach ([PHP_INT_MAX, PHP_INT_MAX - 8, PHP_INT_MIN, 0xFFFFFFF7] as $size) {
				$bytes = $build($size);
				$class = $classes[substr($bytes, 8, 4)];
				try {
					$chunks = $read(TRIFF::fromString($bytes));
					$file = $class::fromString($bytes);
					$file->clearPrivateData();
					$again = $class::fromString($file->toBinary());
					$found = [$chunks[0] === $bytes, $chunks === $read($lazily(TRIFF::class, $bytes, [])), str_contains($file->toBinary(), 'SECRET'), $again->getUnreadData(), $again->clearPrivateData()];
					if ($class !== \Prado\IO\Image\Meta\TEXIFAudio::class) {
						$lazy = $lazily($class, $bytes);
						$lazy->clearPrivateData();
						$found[] = $lazy->toBinary() === $file->toBinary();
					}
				} catch (\Throwable $error) {
					$found = $error::class . ': ' . $error->getMessage();
				}
				if ($found !== [true, true, false, [], 0] && $found !== [true, true, false, [], 0, true]) {
					$faults["{$place}, {$size}"] = $found;
				}
			}
		}
		self::assertSame([], $faults);
	}

	public function testAFieldIsReadAsWholeNumbersOrBytesWhateverItsType()
	{
		$this->failOnAnyWarning();
		self::assertSame([1, 2, 255], (new TTIFFTag(1, TTIFFDataType::UByte, [1, 2, 255]))->getIntegers());
		self::assertSame([-1, 70000], (new TTIFFTag(1, TTIFFDataType::SLong, [3 => -1, 7 => 70000]))->getIntegers());
		self::assertSame([65, 0], (new TTIFFTag(1, TTIFFDataType::Undefined, "A\0"))->getIntegers());
		self::assertSame([], (new TTIFFTag(1, TTIFFDataType::Ascii, ''))->getIntegers());
		self::assertSame([], (new TTIFFTag(1, TTIFFDataType::URational, [[1, 2]]))->getIntegers());
		self::assertSame([], (new TTIFFTag(1, TTIFFDataType::Double, [1.5]))->getIntegers());

		self::assertSame("A\0", (new TTIFFTag(1, TTIFFDataType::Undefined, "A\0"))->getBytes());
		self::assertSame("\x01\xFF\x34", (new TTIFFTag(1, TTIFFDataType::SShort, [1, -1, 0x1234]))->getBytes());
		self::assertSame('', (new TTIFFTag(1, TTIFFDataType::SRational, [[1, 2]]))->getBytes());

		self::assertTrue(TTIFFDataType::isInteger(TTIFFDataType::SByte));
		self::assertFalse(TTIFFDataType::isInteger(TTIFFDataType::Float));
		self::assertFalse(TTIFFDataType::isInteger(TTIFFDataType::Ascii));
	}

	public function testAProfileTagStoredAsRationalsIsNoProfile()
	{
		$this->failOnAnyWarning();
		$tiff = $this->tiff([
			[256, TTIFFDataType::UShort, 1, pack('v', 1)],
			[257, TTIFFDataType::UShort, 1, pack('v', 1)],
			[34675, TTIFFDataType::URational, 1, pack('VV', 1, 2)],
		]);
		$image = TTIFF::fromString($tiff);
		self::assertNull($image->getICCProfile());
		self::assertFalse($image->hasICCProfile());

		$tiff = $this->tiff([[34675, TTIFFDataType::UByte, 6, 'abcdef']]);
		self::assertSame('abcdef', TTIFF::fromString($tiff)->getICCProfile());
	}

	public function testTextOfAFieldStoredAsRationalsIsNotAnError()
	{
		$this->failOnAnyWarning();
		$exif = new TEXIF();
		$exif->getExifIfd(true)->setTagValues(0x9101, TTIFFDataType::URational, [[1, 2], [3, 4]]);   // ComponentsConfiguration
		$exif->getExifIfd(true)->setTagValues(0xA302, TTIFFDataType::URational, [[1, 2]]);            // CFAPattern
		$exif->getIfd0()->setTagValues(0x0212, TTIFFDataType::URational, [[2, 1], [1, 1]]);           // YCbCrSubSampling
		self::assertSame('', $exif->getTextByName('ComponentsConfiguration'));
		self::assertNull($exif->getTextByName('CFAPattern'));
		self::assertSame('', $exif->getTextByName('YCbCrSubSampling'));

		$exif->getExifIfd(true)->setTagValues(0x9101, TTIFFDataType::Undefined, "\x01\x02\x03\x00");
		$exif->getExifIfd(true)->setTagValues(0xA302, TTIFFDataType::UByte, [0, 2, 0, 2, 0, 1, 1, 2]);
		$exif->getIfd0()->setTagValues(0x0212, TTIFFDataType::UShort, [2, 1]);
		self::assertSame('Y Cb Cr -', $exif->getTextByName('ComponentsConfiguration'));
		self::assertSame('RG / GB', $exif->getTextByName('CFAPattern'));
		self::assertSame('YCbCr 4:2:2', $exif->getTextByName('YCbCrSubSampling'));
	}

	public function testMakerNoteBlocksStoredAsRationalsHoldNoSettings()
	{
		$this->failOnAnyWarning();
		$entry = static fn (int $tag, int $count, int $at): string => pack('nnNN', $tag, TTIFFDataType::URational, $count, $at);
		$rationals = str_repeat(pack('NN', 3, 1), 4);

		$note = pack('n', 2) . $entry(0x0001, 4, 30) . $entry(TCanonMakernote::CustomFunctionsTag, 3, 30) . "\0\0\0\0" . $rationals;
		$canon = TMakernote::fromNote($note, 'Canon', $note, 0, true);
		self::assertInstanceOf(TCanonMakernote::class, $canon);
		self::assertSame([], $canon->getCustomFunctions());
		self::assertSame([], $canon->getCameraSettings());

		$note = pack('n', 1) . $entry(TKonicaMinoltaMakernote::CameraSettingsTag, 4, 18) . "\0\0\0\0" . $rationals;
		$minolta = TMakernote::fromNote($note, 'Minolta DiMAGE', $note, 0, true);
		self::assertInstanceOf(TKonicaMinoltaMakernote::class, $minolta);
		self::assertSame([], $minolta->getCameraSettings());
	}

	public function testAnItemEntryAndAPrimaryItemBoxCutShortAreNotErrors()
	{
		$this->failOnAnyWarning();
		$ftyp = ContainerFixtures::box('ftyp', 'heic' . pack('N', 0) . 'mif1heic');
		$hdlr = ContainerFixtures::box('hdlr', str_repeat("\0", 8) . 'pict' . str_repeat("\0", 12));
		// An entry of version 3 whose twelve bytes end before its name: the four-byte id
		// puts the name two bytes past them.
		$infe = ContainerFixtures::box('infe', "\x03\0\0\0" . pack('N', 1) . pack('n', 0) . 'Ex');
		// A primary item box of a later version that holds two bytes of the four its id takes.
		$pitm = ContainerFixtures::box('pitm', "\x01\0\0\0" . pack('n', 1));
		$file = TBMFF::fromString($ftyp . ContainerFixtures::fullBox('meta', $hdlr . $pitm . ContainerFixtures::fullBox('iinf', pack('n', 1) . $infe)));
		self::assertNull($file->getEXIF());
		self::assertNull($file->getICCProfile());

		// The same box with all four bytes names its item.
		$pitm = ContainerFixtures::box('pitm', "\x01\0\0\0" . pack('N', 1));
		$file = TBMFF::fromString($ftyp . ContainerFixtures::fullBox('meta', $hdlr . $pitm));
		self::assertNull($file->getICCProfile());
	}

	public function testAnIptcBlockThatEndsInsideADatasetHeaderIsNoBlock()
	{
		$this->failOnAnyWarning();
		$whole = "\x1C\x02\x78" . pack('n', 3) . 'abc';
		self::assertNotFalse(TIPTC::parse($whole));
		foreach ([1, 2, 3] as $extra) {
			$cut = $whole . substr("\x1C\x02\x05\x00", 0, $extra);
			self::assertFalse(TIPTC::parse($cut), "a header of $extra bytes");
		}
	}

	public function testABrotliStreamThatStatesAQuarterOfAGigabyteIsNotOpened()
	{
		if (!extension_loaded('brotli')) {
			self::markTestSkipped('The brotli extension is not loaded.');
		}
		$this->failOnAnyWarning();
		// 421 bytes that hold 256 MiB of zeros, in a box that says it is an XMP packet.
		$stream = (string) hex2bin(
			'cbffff3ff82700e2b14020f7fe8fffff7ff04f00c4611180eefd1fffffffe09f0088c30200ddfb3ffeffffc13f0110870500'
			. 'baf77ffcffff837f02200e0b0074effff8ffff07ff04401c1600e8defff1ffff0ffe0980382c00d0bdffe3ffff1ffc130071'
			. '5800a07bffc7ffff3ff82700e2b00040f7fe8fffff7ff04f00c4610180eefd1fffffffe09f0088c30200ddfb3ffeffffc13f'
			. '0110870500baf77ffcffff837f02200e0b0074effff8ffff07ff04401c1600e8defff1ffff0ffe0980382c00d0bdffe3ffff'
			. '1ffc1300715800a07bffc7ffff3ff82700e2b00040f7fe8fffff7ff04f00c4610180eefd1fffffffe09f0088c30200ddfb3f'
			. 'feffffc13f0110870500baf77ffcffff837f02200e0b0074effff8ffff07ff04401c1600e8defff1ffff0ffe0980382c00d0'
			. 'bdffe3ffff1ffc1300715800a07bffc7ffff3ff82700e2b00040f7fe8fffff7ff04f00c4610180eefd1fffffffe09f0088c3'
			. '0200ddfb3ffeffffc13f0110870500baf77ffcffff837f02200e0b0074effff8ffff07ff04401c1600e8defff1ffff0ffe09'
			. '80382c00d0bdffcbffff3ffc1300715800a07bff07',
		);
		$jxl = TJXL::fromString(ContainerFixtures::jxl(ContainerFixtures::box('brob', 'xml ' . $stream)));
		memory_reset_peak_usage();
		$held = memory_get_usage();
		self::assertNull($jxl->getXmpText(), 'more than the sixteen megabytes a compressed box may open to');
		self::assertSame(['compressed boxes not opened' => '1 box, 425 bytes: ' . TJXL::BrotliOverCeiling], $jxl->getUnreadData());
		// One step of the measuring holds one meta-block; the quarter gigabyte is never held.
		self::assertLessThan(2 * TJXL::BrotliBurst, memory_get_peak_usage() - $held);

		// A budget that could not hold what one byte may release does not begin.
		TImageFile::setMemoryBudget(TJXL::BrotliBurst);
		$small = TJXL::fromString(ContainerFixtures::jxl(ContainerFixtures::box('brob', 'xml ' . brotli_compress('<x:xmpmeta/>'))));
		self::assertNull($small->getXmpText());
		self::assertFalse($small->getCanOpenBrotli());
		self::assertStringEndsWith(': ' . TJXL::BrotliNoBudget, $small->getUnreadData()['compressed boxes not opened']);
		TImageFile::setMemoryBudget(null);
		self::assertSame('<x:xmpmeta/>', $small->getXmpText());
	}
}

/**
 * A packet that counts how often its descriptions are listed.
 */
class TCountingXMP extends TXMP
{
	/** @var int The times the descriptions were listed. */
	public int $walks = 0;

	protected function getDescriptions(): array
	{
		$this->walks++;
		return parent::getDescriptions();
	}
}

/** Counts the further images of a Multi-Picture file it reads. */
class TSortingJpeg extends TJPEG
{
	/** @var array<string, array{0: int, 1: bool}> For each caller, how many it sorted and whether they were a list. */
	public static array $sorted = [];

	protected static function sortList(array $list, int $flags = SORT_REGULAR): array
	{
		self::$sorted[debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1]['function']] = [count($list), array_is_list($list)];
		return parent::sortList($list, $flags);
	}
}

/** A JPEG that counts how often a carrier's places are compared with where it was read. */
class TPlaceComparingJpeg extends TJPEG
{
	/** @var int How many times. */
	public static int $compared = 0;

	protected static function samePlaces(array $now, array $was): bool
	{
		self::$compared++;
		return parent::samePlaces($now, $was);
	}

	/** @param array<int, array{marker: int, kind: string, payload: string, read?: array{0: int, 1: int}}> $segments The segments. */
	public function replaceSegments(array $segments): void
	{
		$this->setSegmentsDirect($segments);
	}
}

class TCountingJpeg extends TJPEG
{
	/** @var int The images read. */
	public int $reads = 0;

	protected function readMultiPictureImage(int $start, int $length): static
	{
		$this->reads++;
		return parent::readMultiPictureImage($start, $length);
	}
}

/** A profile whose sampled curves are read to fewer samples than most, so the test of the ceiling is a cheap one. */
class TShortCurveProfile extends TICCProfile
{
	public const MaxCurveSamples = 16;
}

/** A packet with more attributes to a tag read than most. */
class TPatientXMP extends TXMP
{
	public const MaxAttributes = 8192;
}

/** Counts the packets that are held at one time. */
class TLiveXMP extends TXMP
{
	public static int $live = 0;

	public static int $most = 0;

	public static function parse(string $xml, ?int $held = null): false|static
	{
		$xmp = parent::parse($xml, $held);
		if ($xmp !== false) {
			self::$most = max(self::$most, ++self::$live);
		}
		return $xmp;
	}

	public function __destruct()
	{
		self::$live--;
		parent::__destruct();
	}
}

/** A PNG whose packets are counted. */
class TLivePNG extends TPNG
{
	public const XmpClass = TLiveXMP::class;
}

/** A PNG that has more copies of a carrier read than most. */
class TPatientPNG extends TPNG
{
	public const MaxFurtherCopies = 32;
}

/** A GIF that lists as many copies of a packet as it is told to, however many are read. */
class TListingGIF extends TGIF
{
	/** @var int The copies to list. */
	public int $listed = 0;

	/** @var int The copies whose bytes were asked for. */
	public int $asked = 0;

	public function countReadCopies(): int
	{
		return count($this->findReadCopies());
	}

	protected function findFurtherCopies(): array
	{
		$xmp = new TXMP();
		$xmp->setProperty(TXMP::NS_TIFF, 'Orientation', '1');
		$packet = $xmp->toPacketText();
		$read = function () use ($packet): string {
			$this->asked++;
			return $packet;
		};
		return array_fill(0, $this->listed, ['XMP', $read, static function (?string $bytes): void {
		}]);
	}
}

/**
 * An AVI that counts how often its chunks are classified.
 */
class TCountingAVI extends TAVI
{
	/** @var int The times the chunks were classified. */
	public int $classified = 0;

	protected function classifyUnreadChunks(): array
	{
		$this->classified++;
		return parent::classifyUnreadChunks();
	}
}

/**
 * A RIFF list that counts how often a list is asked for its chunks.
 */
class TCountingRiffList extends TRIFFList
{
	public const RiffClass = TRiffOfCountingLists::class;

	/** @var int The times a list was asked for its chunks. */
	public static int $asked = 0;

	public function getChunks(): array
	{
		self::$asked++;
		return parent::getChunks();
	}
}

/** A RIFF container whose lists are {@see TCountingRiffList}s. */
class TRiffOfCountingLists extends TRIFF
{
	public const ListClass = TCountingRiffList::class;
}

/** An AVI whose lists are {@see TCountingRiffList}s. */
class TAviOfCountingLists extends TAVI
{
	public const RiffClass = TRiffOfCountingLists::class;

	public const ListClass = TCountingRiffList::class;
}

/** A stream that gives as much as it is asked for and never ends. */
class TEndlessStream extends TestScriptedStream
{
	/** @var int The bytes it has given. */
	public int $given = 0;

	public function eof(): bool
	{
		return false;
	}

	public function read(int $length): string
	{
		$this->given += $length;
		if ($this->given > 1 << 24) {
			throw new \LogicException('A stream that never ends was read without end.');
		}
		return str_repeat("\xFF", $length);
	}
}
