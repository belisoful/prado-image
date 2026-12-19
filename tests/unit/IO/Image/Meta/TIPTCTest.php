<?php

use Prado\Exceptions\TInvalidDataTypeException;
use Prado\Exceptions\TInvalidDataValueException;
use Prado\Exceptions\TIOException;
use Prado\IO\Image\IImageGraphicsLibrary;
use Prado\IO\Image\Meta\TIPTC;
use Prado\IO\Image\Meta\TIPTCTags;
use Prado\IO\Image\TConformanceCategory;
use Prado\IO\Image\TImageFile;
use Prado\IO\Image\TImageGraphics;
use Prado\IO\Image\TJPEG;
use Prado\IO\Image\TPhotoshop8BIM;
use Prado\IO\Image\TPhotoshopIRB;
use Prado\IO\Image\TPrivacyCategory;
use Prado\IO\TStream;
use Prado\Prado;

class TIPTCTest extends PHPUnit\Framework\TestCase
{
	public $obj;
	public static $app;
	public static $assetDir;

	protected function setUp(): void
	{
		// Fake environment variables needed to determine path
		$_SERVER['HTTP_HOST'] = 'localhost';
		$_SERVER['SERVER_NAME'] = 'localhost';
		$_SERVER['SERVER_PORT'] = '80';
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_SERVER['REQUEST_URI'] = '/demos/personal/index.php?page=Links';
		$_SERVER['SCRIPT_NAME'] = '/demos/personal/index.php';
		$_SERVER['PHP_SELF'] = '/demos/personal/index.php';
		$_SERVER['QUERY_STRING'] = 'page=Links';
		$_SERVER['SCRIPT_FILENAME'] = __FILE__;
		$_SERVER['PATH_INFO'] = __FILE__;
		$_SERVER['HTTP_REFERER'] = 'https://github.com/pradosoft/prado';
		$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
		$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Macintosh; U; Intel Mac OS X; en-US; rv:1.8.1.3) Gecko/20070309 Firefox/2.0.0.3';
		$_SERVER['REMOTE_HOST'] = 'localhost';

		if (self::$app === null) {
			self::$app = new TApplication(__DIR__ . '/../../../Web/app');
		}

		if (self::$assetDir === null) {
			// A directory of this process's own: the branch run cuts the class into parts that
			// run side by side, and one made and removed in the tree by each was removed by
			// one part from under another.
			self::$assetDir = sys_get_temp_dir() . '/prado-image-assets-' . getmypid();
		}
		// Make asset directory if not exists
		if (!file_exists(self::$assetDir)) {
			if (is_writable(dirname(self::$assetDir))) {
				mkdir(self::$assetDir) ;
			} else {
				throw new Exception('Directory ' . dirname(self::$assetDir) . ' is not writable');
			}
		} elseif (!is_dir(self::$assetDir)) {
			throw new Exception(self::$assetDir . ' exists and is not a directory');
		}
		// Define an alias to asset directory
		prado::setPathofAlias('AssetAlias', self::$assetDir = realpath(self::$assetDir));

		$this->obj = new TIPTC();
	}

	private function removeDirectory($dir)
	{
		// Let's be sure $dir is a directory to avoid any error. Clear the cache !
		clearstatcache();
		if (is_dir($dir)) {
			foreach (scandir($dir) as $content) {
				if ($content === '.' || $content === '..') {
					continue;
				} // skip . and ..
				$content = $dir . '/' . $content;
				if (is_dir($content)) {
					$this->removeDirectory($content);
				} // Recursively remove directories
				else {
					unlink($content);
				} // Remove file
			}
			// Now, directory should be empty, remove it
			rmdir($dir);
		}
	}

	protected function tearDown(): void
	{
		// It cleans it :)
		$this->removeDirectory(self::$assetDir);
	}

	/**
	 * The date a test should find where the library has stamped today's.  A test that runs
	 * through midnight reads two days from the clock, and either is right: this answers the
	 * stamped date where it is the day the test began on or the day it is now, and the day
	 * the test began on otherwise, so a date that is neither still fails against a right one.
	 * @param string $began
	 * @param mixed $stamped
	 */
	private function stampedDay(string $began, mixed $stamped): string
	{
		return in_array($stamped, [$began, date('Ymd')], true) ? $stamped : $began;
	}

	public function testIPTCDate()
	{
		self::assertEquals("20000101", TIPTC::formatIPTCDate(946684800));
		$began = date('Ymd');
		$date = TIPTC::formatIPTCDate();
		self::assertEquals($this->stampedDay($began, $date), $date);
	}

	public function testIPTCTime()
	{
		self::assertEquals("000000+0000", TIPTC::formatIPTCTime(946684800));
		// The clock is read here and in the call, and a second can end between the two.
		$began = time();
		$time = TIPTC::formatIPTCTime();
		self::assertContains($time, array_map(static fn (int $at): string => date('HisO', $at), range($began, time())));
	}

	public function testFormatTag()
	{
		self::assertEquals("1#090", TIPTC::formatTag(1, 90));
		self::assertEquals("1#090", TIPTC::formatTag('1', '90'));
	}

	/**
	 * Fills an TIPTC with datasets from every record the class models, the way a
	 * photo editor writes them.  The original framework test read these from a
	 * tdot.jpg fixture that was never committed; the block is built in memory here
	 * so the parse path is exercised without a binary fixture.
	 */
	private function sampleIPTC(): TIPTC
	{
		$iptc = new TIPTC();
		$iptc[TIPTCTags::FileFormat] = 11;
		$iptc[TIPTCTags::DateSent] = '20230105';
		$iptc[TIPTCTags::TimeSent] = '021159-0800';

		$iptc[TIPTCTags::ObjectName] = 'TDot Sample';
		$iptc[TIPTCTags::EditStatus] = 'Final Sample';
		$iptc[TIPTCTags::Urgency] = '3';
		$iptc[TIPTCTags::Keywords] = ['green, sample, Prado'];
		$iptc[TIPTCTags::ReleaseDate] = '20230201';
		$iptc[TIPTCTags::ReleaseTime] = '021159-0800';
		$iptc[TIPTCTags::ReferenceNumber] = ['00000422'];
		$iptc[TIPTCTags::OriginatingProgram] = 'Prado::TDot';
		$iptc[TIPTCTags::ByLine] = ['Brad: Anderson'];
		$iptc[TIPTCTags::ByLineTitle] = ['P-355335'];
		$iptc[TIPTCTags::City] = 'Los Angeles';
		$iptc[TIPTCTags::ProvinceState] = 'California';
		$iptc[TIPTCTags::CountryPrimaryLocationCode] = 'WGW';
		$iptc[TIPTCTags::CountryPrimaryLocationName] = 'World';
		$iptc[TIPTCTags::CopyrightNotice] = ' Prado License BSD 3 Paragraph';
		$iptc[TIPTCTags::Contact] = ['belisoful@icloud.com'];
		$iptc[TIPTCTags::CaptionAbstract] = 'This is a sample of the TDot.';
		$iptc[TIPTCTags::MasterDocumentID] = '4.2.2';

		$iptc[TIPTCTags::IPTCBitsPerSample] = 8;
		$iptc[TIPTCTags::ScanningDirection] = 0;
		$iptc[TIPTCTags::IPTCImageRotation] = 0;
		$iptc[TIPTCTags::BitsPerComponent] = 8;
		return $iptc;
	}

	/**
	 * Asserts a parsed block round-tripped every dataset of {@see sampleIPTC()}.
	 * @param TIPTC $data
	 */
	private function assertSampleIPTC(TIPTC $data): void
	{
		self::assertEquals(4, $data[TIPTCTags::EnvelopeRecordVersion]);
		self::assertEquals(11, $data[TIPTCTags::FileFormat]);
		self::assertEquals('20230105', $data[TIPTCTags::DateSent]);
		self::assertEquals('021159-0800', $data[TIPTCTags::TimeSent]);

		self::assertEquals(4, $data[TIPTCTags::ApplicationRecordVersion]);
		self::assertEquals('TDot Sample', $data[TIPTCTags::ObjectName]);

		self::assertEquals('Final Sample', $data[TIPTCTags::EditStatus]);
		self::assertEquals('3', $data[TIPTCTags::Urgency]);
		self::assertEquals(['green, sample, Prado'], $data[TIPTCTags::Keywords]);
		self::assertEquals('20230201', $data[TIPTCTags::ReleaseDate]);
		self::assertEquals('021159-0800', $data[TIPTCTags::ReleaseTime]);
		self::assertEquals(['00000422'], $data[TIPTCTags::ReferenceNumber]);
		self::assertEquals('Prado::TDot', $data[TIPTCTags::OriginatingProgram]);
		self::assertEquals(['Brad: Anderson'], $data[TIPTCTags::ByLine]);
		self::assertEquals(['P-355335'], $data[TIPTCTags::ByLineTitle]);
		self::assertEquals('Los Angeles', $data[TIPTCTags::City]);
		self::assertEquals('California', $data[TIPTCTags::ProvinceState]);
		self::assertEquals('WGW', $data[TIPTCTags::CountryPrimaryLocationCode]);
		self::assertEquals('World', $data[TIPTCTags::CountryPrimaryLocationName]);
		self::assertEquals(' Prado License BSD 3 Paragraph', $data[TIPTCTags::CopyrightNotice]);
		self::assertEquals(['belisoful@icloud.com'], $data[TIPTCTags::Contact]);
		self::assertEquals('This is a sample of the TDot.', $data[TIPTCTags::CaptionAbstract]);
		self::assertEquals('4.2.2', $data[TIPTCTags::MasterDocumentID]);

		self::assertEquals(4, $data[TIPTCTags::NewsPhotoVersion]);
		self::assertEquals(8, $data[TIPTCTags::IPTCBitsPerSample]);
		self::assertEquals(0, $data[TIPTCTags::ScanningDirection]);
		self::assertEquals(0, $data[TIPTCTags::IPTCImageRotation]);
		self::assertEquals(8, $data[TIPTCTags::BitsPerComponent]);
	}

	public function testIPTCparse()
	{
		$block = $this->sampleIPTC()->toBinary(true);
		// The Photoshop 8BIM wrapper is decoded before the datasets are read.
		self::assertSame("Photoshop 3.0\0", substr($block, 0, 14));

		$data = TIPTC::iptcparse($block);
		self::assertInstanceof(TIPTC::class, $data);
		$this->assertSampleIPTC($data);
		self::assertEquals(32, count($data));

		// An unwrapped IIM block parses the same way.
		$raw = $this->sampleIPTC()->toBinary(false);
		$data = TIPTC::iptcparse($raw);
		self::assertInstanceof(TIPTC::class, $data);
		$this->assertSampleIPTC($data);
	}

	public function testIPTCparseStream()
	{
		$block = $this->sampleIPTC()->toBinary(true);

		// A JPEG-shaped stream: SOI, a filler APP0, then the APP13 the parser wants.
		$jpeg = "\xFF\xD8" . "\xFF\xE0" . pack('n', 16) . str_repeat("\0", 14)
			. "\xFF\xED" . pack('n', strlen($block) + 2) . $block;
		$stream = fopen('php://memory', 'r+b');
		fwrite($stream, $jpeg);
		rewind($stream);

		$marker = fread($stream, 2);
		while (!feof($stream) && $marker !== "\xFF\xED") {
			$marker = $marker[1] . fgetc($stream);
		}
		self::assertEquals(22, ftell($stream));
		$length = unpack('n', fread($stream, 2))[1] - 2;
		self::assertEquals(strlen($block), $length);

		$data = TIPTC::iptcparse([$stream, $length]);
		self::assertInstanceof(TIPTC::class, $data);
		self::assertEquals(32, count($data));
		$this->assertSampleIPTC($data);
		fclose($stream);
	}

	public function testIPTCTagKeys()
	{
		$keys = TIPTC::getIPTCTagKeys();
		self::assertEquals(123, count($keys));
		self::assertTrue(array_key_exists('enveloperecordversion', $keys));

		$keys = TIPTC::getIPTCTagKeys(true);
		self::assertTrue(array_key_exists('enveloperecordversion', $keys));
		self::assertTrue(array_key_exists('copyright', $keys));

		$keys = TIPTC::getIPTCTagKeys(false);
		self::assertTrue(array_key_exists('EnvelopeRecordVersion', $keys));
		self::assertTrue(array_key_exists('Copyright', $keys));

		$keys = TIPTC::getIPTCTagKeys(true, false);
		self::assertTrue(array_key_exists('enveloperecordversion', $keys));
		self::assertFalse(array_key_exists('copyright', $keys));

		$keys = TIPTC::getIPTCTagKeys(false, false);
		self::assertTrue(array_key_exists('EnvelopeRecordVersion', $keys));
		self::assertFalse(array_key_exists('Copyright', $keys));
	}

	public function testMapToIPTCTagId()
	{
		self::assertEquals('2#005', TIPTC::mapToIPTCTagId('ObjectName'));
		self::assertEquals('2#005', TIPTC::mapToIPTCTagId('objectname'));
		self::assertEquals('2#005', TIPTC::mapToIPTCTagId('2#005'));
		self::assertEquals('2#005', TIPTC::mapToIPTCTagId('2#5'));
		self::assertEquals('2#005', TIPTC::mapToIPTCTagId(0x0205));
		self::assertEquals('2#005', TIPTC::mapToIPTCTagId(2, 5));
		self::assertEquals('2#005', TIPTC::mapToIPTCTagId('2', '5'));
		self::assertEquals('2#193', TIPTC::mapToIPTCTagId('2#193'));
		self::assertEquals(null, TIPTC::mapToIPTCTagId('11#3'));
		self::assertEquals(null, TIPTC::mapToIPTCTagId('invalidTag'));
		self::assertEquals(null, TIPTC::mapToIPTCTagId(0));
		self::assertEquals(null, TIPTC::mapToIPTCTagId(null));
	}

	public function testMapToIPTCTagName()
	{
		self::assertEquals(null, TIPTC::mapToIPTCTagName(''));
		self::assertEquals('ObjectName', TIPTC::mapToIPTCTagName('ObjectName'));
		self::assertEquals('ObjectName', TIPTC::mapToIPTCTagName('objectname'));
		self::assertEquals('ObjectName', TIPTC::mapToIPTCTagName('2#005'));
		self::assertEquals('ObjectName', TIPTC::mapToIPTCTagName('2#5'));
	}

	public function testComputeEnvelopeNumber()
	{
		$serviceId = 'PRADO4.2.3';
		$date = '20230518';
		$ref = 76564395;
		self::assertEquals($ref, TIPTC::computeEnvelopeNumber($serviceId, $date));
		self::assertEquals($ref, TIPTC::computeEnvelopeNumber($serviceId, $date));
		self::assertNotEquals($ref, TIPTC::computeEnvelopeNumber($serviceId, '20230517'));
		self::assertNotEquals($ref, TIPTC::computeEnvelopeNumber('PRADO4.2.4', $date));
	}

	public function testConstruct()
	{
		self::assertEquals(true, $this->obj->contains('1#090'));

		$this->obj = new TIPTC('');
		self::assertEquals(false, $this->obj->contains('1#090'));
	}

	public function testRasterizedCaptionImage()
	{
		$refImage = imageCreate(460, 128);
		$black = imagecolorallocate($refImage, 0, 0, 0);
		$white = imagecolorallocate($refImage, 255, 255, 255);
		imagesetpixel($refImage, 0, 127, $white);
		imagesetpixel($refImage, 0, 126, $white);
		$this->obj->setRasterizedCaptionImage($refImage);
		self::assertEquals(str_pad("\x03", 7360, "\x00"), $this->obj[TIPTCTags::RasterizedCaption]);

		imagecolorset($refImage, 0, 255, 255, 255);
		imagecolorset($refImage, 1, 0, 0, 0);

		$this->obj->setRasterizedCaptionImage($refImage);
		self::assertEquals(str_pad("\xFC", 7360, "\xFF"), $this->obj[TIPTCTags::RasterizedCaption]);

		imagecolorset($refImage, 0, 0, 0, 0);
		imagecolorset($refImage, 1, 255, 255, 255);

		// Deterministic noise: a random pattern would make the encoded caption -- and the
		// codec branches it exercises -- differ from run to run.
		$noise = PseudoRandomBytes::bytes(128 * 460, 'iptc-caption');
		for ($y = 0; $y < 128; $y++) {
			for ($x = 0; $x < 460; $x++) {
				imagesetpixel($refImage, $x, $y, (ord($noise[$y * 460 + $x]) & 1) ? $white : $black);
			}
		}
		$this->obj->setRasterizedCaptionImage($refImage);

		$image = $this->obj->getRasterizedCaptionImage();
		self::assertInstanceOf(\GdImage::class, $image);
		// Every pixel is compared, and the first that differs is the one asserted: an
		// assertion for each of the 58,880 is what made this test the longest of the
		// branch-coverage run, where the cost of a call grows with every call before it.
		$differs = null;
		for ($y = 0; $y < 128 && $differs === null; $y++) {
			for ($x = 0; $x < 460; $x++) {
				$ref = imagecolorsforindex($refImage, imagecolorat($refImage, $x, $y));
				$expected = ($ref['red'] << 16) | ($ref['green'] << 8) | $ref['blue'];
				if ($expected !== imagecolorat($image, $x, $y)) {
					$differs = [$x, $y, $expected, imagecolorat($image, $x, $y)];
					break;
				}
			}
		}
		self::assertNull($differs, 'the first pixel that differs, as x, y, expected and read');
	}

	public function testConformCompletesTheEnvelopeAndTheRecordVersions()
	{
		$this->obj[TIPTCTags::ApplicationRecordVersion] = 4;
		$this->obj[TIPTCTags::NewsPhotoVersion] = 4;
		self::assertEquals(3, count($this->obj));
		$began = date('Ymd');
		$this->obj->conform(TConformanceCategory::All);
		self::assertEquals(7, count($this->obj));
		self::assertEquals(false, $this->obj->contains(TIPTCTags::ApplicationRecordVersion));
		self::assertEquals(false, $this->obj->contains(TIPTCTags::NewsPhotoVersion));

		self::assertEquals(4, $this->obj[TIPTCTags::EnvelopeRecordVersion]);
		self::assertEquals(1, $this->obj[TIPTCTags::FileFormat]);
		self::assertEquals(4, $this->obj[TIPTCTags::FileVersion]);
		self::assertTrue(strncmp('PRADO', $this->obj[TIPTCTags::ServiceIdentifier], 5) === 0);
		self::assertEquals($this->stampedDay($began, $this->obj[TIPTCTags::DateSent]), $this->obj[TIPTCTags::DateSent]);
		self::assertEquals(8, strlen($this->obj[TIPTCTags::EnvelopeNumber]));


		$this->obj[TIPTCTags::JobID] = 'Job ID';
		$this->obj[TIPTCTags::IPTCPictureNumber] = "ABCDEF20230209YZ";

		$this->obj[TIPTCTags::EnvelopeRecordVersion] = 5;
		$this->obj[TIPTCTags::FileFormat] = 2;
		$this->obj[TIPTCTags::FileVersion] = 6;
		$this->obj[TIPTCTags::ServiceIdentifier] = '0123456789';
		$this->obj[TIPTCTags::DateSent] = '19991231';
		$envelope = $this->obj[TIPTCTags::EnvelopeNumber] = str_pad(crc32($this->obj[TIPTCTags::ServiceIdentifier] . $this->obj[TIPTCTags::DateSent]) % 100000000, 8, '0', STR_PAD_LEFT);
		$this->obj->conform(TConformanceCategory::All);
		self::assertEquals(true, $this->obj->contains(TIPTCTags::ApplicationRecordVersion));
		self::assertEquals(true, $this->obj->contains(TIPTCTags::NewsPhotoVersion));

		self::assertEquals(4, $this->obj[TIPTCTags::ApplicationRecordVersion]);
		self::assertEquals(4, $this->obj[TIPTCTags::NewsPhotoVersion]);

		self::assertEquals(5, $this->obj[TIPTCTags::EnvelopeRecordVersion]);
		self::assertEquals(2, $this->obj[TIPTCTags::FileFormat]);
		self::assertEquals(6, $this->obj[TIPTCTags::FileVersion]);
		self::assertEquals('0123456789', $this->obj[TIPTCTags::ServiceIdentifier]);
		self::assertEquals('19991231', $this->obj[TIPTCTags::DateSent]);
		self::assertEquals($envelope, $this->obj[TIPTCTags::EnvelopeNumber]);

		unset($this->obj[TIPTCTags::IPTCPictureNumber]);
		$this->obj->conform(TConformanceCategory::All);
		self::assertEquals(true, $this->obj->contains(TIPTCTags::ApplicationRecordVersion));
		self::assertEquals(false, $this->obj->contains(TIPTCTags::NewsPhotoVersion));
	}

	public function testToBinary()
	{
		$envVer = "\x1c\x01\x00\x00\x02\x00\x04";
		$char = "\x1c\x01\x5A\x00\x03\x1B\x25\x47";
		$ff = "\x1c\x01\x14\x00\x02\x00\x01";
		$fv = "\x1c\x01\x16\x00\x02\x00\x04";
		$svid = "\x1c\x01\x1E\x00\x0A" . 'PRADO' . substr(Prado::getVersion(), 0, 5);
		$began = date('Ymd');

		$this->obj[TIPTCTags::ByLine] = ['abc', '123'];
		$this->obj[TIPTCTags::ByLineTitle] = 'def';
		$appRec = "\x1c\x02\x00\x00\x02\x00\x04";
		$bl = "\x1c\x02\x50\x00\x03abc\x1c\x02\x50\x00\x03123";
		$blt = "\x1c\x02\x55\x00\x03def";

		$binary = $this->obj->toBinary(false);
		$day = $this->stampedDay($began, $this->obj[TIPTCTags::DateSent]);
		$date = "\x1c\x01\x46\x00\x08" . $day;
		$val = 'PRADO' . substr(Prado::getVersion(), 0, 5) . $day;
		$envNum = "\x1c\x01\x28\x00\x08" . str_pad(crc32($val) % 100000000, 8, '0', STR_PAD_LEFT);
		self::assertEquals($iptcData = $envVer . $ff . $fv . $svid . $envNum . $date . $char . $appRec . $bl . $blt, $binary);

		self::assertEquals("Photoshop 3.0\08BIM\x04\x04\0\0" . pack('N', strlen($iptcData)) . $iptcData, $this->obj->toBinary(true));
	}

	public function testTagBinary()
	{
		$data = "test string data";
		self::assertEquals("\x1c\x02\xCA\x00" . chr(strlen($data)) . $data, $this->obj->tagBinary('2#202', $data));

		$data = str_pad("test string data", 512);
		$len = strlen($data);
		self::assertEquals("\x1c\x02\xCA" . chr(($len >> 8) & 0xFF) . chr($len & 0xFF) . $data, $this->obj->tagBinary('2#202', $data));

		$data = str_pad("test string data", 0x8000);
		$len = strlen($data);
		self::assertEquals("\x1c\x02\xCA\x80\x04" . chr(($len >> 24) & 0xFF) . chr(($len >> 16) & 0xFF) . chr(($len >> 8) & 0xFF) . chr($len & 0xFF) . $data, $this->obj->tagBinary('2#202', $data));
	}

	public function testValidateIPTCValue()
	{
		// undefined upper boundary
		$value = str_pad("II\x00\x42\x00\x00", 5000);
		$this->obj[TIPTCTags::ExifCameraInfo] = $value;
		self::assertEquals(4096, strlen($this->obj[TIPTCTags::ExifCameraInfo]));

		$value = 0x58; // 8 bit
		$this->obj[TIPTCTags::ColorSequence] = $value;
		self::assertEquals(0x58, $this->obj[TIPTCTags::ColorSequence]);

		// A number its field has no room for is refused, and the value is as it was.
		try {
			$this->obj[TIPTCTags::ColorSequence] = 0x400;
			self::fail('a number past the field is refused');
		} catch (TInvalidDataValueException) {
		}
		self::assertEquals(0x58, $this->obj[TIPTCTags::ColorSequence]);

		$value = '15';
		$this->obj[TIPTCTags::ColorSequence] = $value;
		self::assertEquals(0x0F, $this->obj[TIPTCTags::ColorSequence]);

		$value = 0x9234;
		$this->obj[TIPTCTags::IPTCImageWidth] = $value;
		self::assertEquals(0x9234, $this->obj[TIPTCTags::IPTCImageWidth]);

		try {
			$this->obj[TIPTCTags::IPTCImageWidth] = 0xC9234;
			self::fail('a number past the field is refused');
		} catch (TInvalidDataValueException) {
		}
		self::assertEquals(0x9234, $this->obj[TIPTCTags::IPTCImageWidth]);

		$value = '1026';
		$this->obj[TIPTCTags::IPTCImageWidth] = $value;
		self::assertEquals(1026, $this->obj[TIPTCTags::IPTCImageWidth]);

		$value = 0x91235678; // 32 bit
		$this->obj[TIPTCTags::DataCompressionMethod] = $value;
		self::assertEquals(0x91235678, $this->obj[TIPTCTags::DataCompressionMethod]);

		$value = "8475628"; // 32 bit
		$this->obj[TIPTCTags::DataCompressionMethod] = $value;
		self::assertEquals(8475628, $this->obj[TIPTCTags::DataCompressionMethod]);

		$value = "b5"; // numeric string
		$this->obj[TIPTCTags::EditorialUpdate] = $value;
		self::assertEquals("5 ", $this->obj[TIPTCTags::EditorialUpdate]);

		$value = "b5c"; // alpha string
		$this->obj[TIPTCTags::CountryPrimaryLocationCode] = $value;
		self::assertEquals("bc ", $this->obj[TIPTCTags::CountryPrimaryLocationCode]);

		$value = "B5C"; // alpha string
		$this->obj[TIPTCTags::CountryPrimaryLocationCode] = $value;
		self::assertEquals("BC ", $this->obj[TIPTCTags::CountryPrimaryLocationCode]);


		$value = "abcABC0123()#@^&.,;'!*? \t\r\n"; // graphic char
		$this->obj[TIPTCTags::Destination] = $value;
		self::assertEquals("abcABC0123()#@^&.,;'!*?", $this->obj[TIPTCTags::Destination]);

		$value = "abcABC0123()#@^&.,;'!*? \t\r\n"; // graphic char + space
		$this->obj[TIPTCTags::Contact] = $value;
		self::assertEquals("abcABC0123()#@^&.,;'!*? \t", $this->obj[TIPTCTags::Contact]);

		$value = "abcABC0123()#@^&.,;'!*? \t\r\n"; // graphic char + space + \r\n
		$this->obj[TIPTCTags::DocumentNotes] = $value;
		self::assertEquals("abcABC0123()#@^&.,;'!*? \t\r\n", $this->obj[TIPTCTags::DocumentNotes]);

		$value = "abcABC0123()#@^&.,;'!*? \t\r\n"; // graphic char + object name
		$this->obj[TIPTCTags::UniqueObjectName] = $value;
		self::assertEquals("abcABC0123()#@^&.,;'!", $this->obj[TIPTCTags::UniqueObjectName]);
	}

	public function testTheFormatCharactersOfASpellingAreText()
	{
		// The zero-width non-joiner is how Persian writes a word, and the joiner how a
		// sequence of emoji is one: dropped as no graphic character, conform() and the
		// next value set changed the spelling.
		$word = "\u{0645}\u{06CC}\u{200C}\u{062E}\u{0648}\u{0627}\u{0647}\u{0645}";
		$iptc = new TIPTC();
		$iptc[TIPTCTags::CaptionAbstract] = $word;
		$iptc[TIPTCTags::Keywords] = ["\u{1F468}\u{200D}\u{1F469}"];
		$iptc->conform();
		self::assertSame([$word, ["\u{1F468}\u{200D}\u{1F469}"]], [$iptc[TIPTCTags::CaptionAbstract], $iptc[TIPTCTags::Keywords]]);
	}

	public function testRoundTrip()
	{
		$now = time();
		$this->obj['Destination'] = ['abc', 'efg'];
		$this->obj['ProductID'] = ['Product1', 'Product2'];
		$this->obj['EnvelopePriority'] = "2";
		$this->obj['TimeSent'] = $now;
		$this->obj['UniqueObjectName'] = "NAME:SUB:CONTEXT:LAST:variable";
		$this->obj['ARMIdentifier'] = 20;
		$this->obj['ARMVersion'] = 21;

		$this->obj['ObjectTypeReference'] = "11:ObjectRef";
		$this->obj['ObjectAttributeReference'] = ["12:ObjAttrRef", '13:SecondAttrRef'];
		$this->obj['ObjectName'] = "Object Name";
		$this->obj['EditStatus'] = "Unit Testing";
		$this->obj['EditorialUpdate'] = "23";
		$this->obj['Urgency'] = "1";
		$this->obj['SubjectReference'] = ["ABCDEF0123456789", "0123456789ABCDEF"];
		$this->obj['Category'] = "aEU";
		$this->obj['SupplementalCategories'] = ['test', 'iptc unit'];

		$this->obj['FixtureIdentifier'] = 'fixtureID1234';
		$this->obj['Keywords'] = ['first', 'iptc', 'test'];
		$this->obj['ContentLocationCode'] = ['ABC', 'BCD', 'CDE'];
		$this->obj['ContentLocationName'] = ['First', 'Second', 'Third'];
		$this->obj['ReleaseDate'] = $now;
		$this->obj['ReleaseTime'] = $now;
		$this->obj['ExpirationDate'] = $now;
		$this->obj['ExpirationTime'] = $now;
		$this->obj['SpecialInstructions'] = "These are special instructions.";
		$this->obj['ActionAdvised'] = "45";

		$this->obj['ReferenceService'] = ["PRADO4.2.0", "ANOTHER123"];
		$this->obj['ReferenceDate'] = [$now, '11/12/2013'];
		$this->obj['ReferenceNumber'] = ['47632500', '00008773'];

		$this->obj['DateCreated'] = $now;
		$this->obj['TimeCreated'] = $now;
		$this->obj['DigitalCreationDate'] = $now;
		$this->obj['DigitalCreationTime'] = $now;
		$this->obj['OriginatingProgram'] = 'PRADO';
		$this->obj['ProgramVersion'] = '4.2.2';
		$this->obj['ObjectCycle'] = 'A';
		$this->obj['By-line'] = ['author1', 'author 2'];
		$this->obj['By-lineTitle'] = ['doctor', 'PhD'];

		$this->obj['City'] = 'Los Angeles';
		$this->obj['Sub-location'] = 'Long Beach';
		$this->obj['Province-State'] = 'California';
		$this->obj['Country-PrimaryLocationCode'] = 'USA';
		$this->obj['Country-PrimaryLocationName'] = 'United Nations - MemberState \'gov\'';
		$this->obj['OriginalTransmissionReference'] = 'WGWC';

		$this->obj['Headline'] = 'Image gets an IPTC in PRADO - First Time!!';
		$this->obj['Credit'] = 'Brad Anderson';
		$this->obj['Source'] = 'belisoful [ut] icloud [dat] com';
		$this->obj['CopyrightNotice'] = 'Copyright ©2023 PRADO';
		$this->obj['Contact'] = ['brad anderson', 'belisoful'];
		$this->obj['Caption-Abstract'] = 'This is a caption of the data with the IPTC';
		$this->obj['LocalCaption'] = 'The local caption';
		$this->obj['Writer-Editor'] = ['editor', 'writer'];
		$this->obj['RasterizedCaption'] = str_pad('', 7360, "\x00");
		$this->obj['ImageType'] = '7A';
		$this->obj['ImageOrientation'] = 'L';
		$this->obj['LanguageIdentifier'] = 'en';

		$this->obj['AudioType'] = '8Z';
		$this->obj['AudioSamplingRate'] = '044100';
		$this->obj['AudioSamplingResolution'] = '08';
		$this->obj['AudioDuration'] = '000120';
		$this->obj['AudioOutcue'] = '....and....  cut';

		$this->obj['JobID'] = 'jobId $&#^ 234.:';
		$this->obj['MasterDocumentID'] = "Master Doc 12345";
		$this->obj['ShortDocumentID'] = "12345";
		$this->obj['UniqueDocumentID'] = "12345ABC";
		$this->obj['OwnerID'] = "belisoful";
		$this->obj['ObjectPreviewFileFormat'] = '11';
		$this->obj['ObjectPreviewFileVersion'] = '2';
		$this->obj['ObjectPreviewData'] = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';
		$this->obj['Prefs'] = 'quality: 75';
		$this->obj['ClassifyState'] = 'unclassified';
		$this->obj['SimilarityIndex'] = '484736';
		$this->obj['DocumentNotes'] = 'My Document Notes, Take heed, unit test ahead';
		$this->obj['DocumentHistory'] = 'checking all variables';
		$this->obj['ExifCameraInfo'] = 'II\x00\x42\x00\x00';
		$this->obj['CatalogSets'] = ['abc', 'def', 'ghi'];

		$this->obj['IPTCPictureNumber'] = "ABCDEF20230210-0";
		$this->obj['IPTCImageWidth'] = 1030;
		$this->obj['IPTCImageHeight'] = 512;
		$this->obj['IPTCPixelWidth'] = 700;
		$this->obj['IPTCPixelHeight'] = 800;
		$this->obj['SupplementalType'] = 3;
		$this->obj['ColorRepresentation'] = 289;
		$this->obj['InterchangeColorSpace'] = 3;
		$this->obj['ColorSequence'] = 3;
		$this->obj['ICC_Profile'] = "ABCDEFGHIJK0123456789";
		$this->obj['LookupTable'] = "1234123412341234";
		$this->obj['NumIndexEntries'] = 700;
		$this->obj['ColorPalette'] = '2345234523452345234523452345';
		$this->obj['IPTCBitsPerSample'] = 16;
		$this->obj['SampleStructure'] = 13;
		$this->obj['ScanningDirection'] = 2;
		$this->obj['IPTCImageRotation'] = 3;
		$this->obj['DataCompressionMethod'] = 0x91873477;
		$this->obj['QuantizationMethod'] = 5;
		$this->obj['EndPoints'] = '13';
		$this->obj['ExcursionTolerance'] = 99;
		$this->obj['BitsPerComponent'] = 8;
		$this->obj['MaximumDensityRange'] = 50899;
		$this->obj['GammaCompensatedValue'] = 30498;

		$this->obj['SizeMode'] = 3;
		$this->obj['MaxSubfileSize'] = 6;
		$this->obj['ObjectSizeAnnounced'] = 6;
		$this->obj['MaximumObjectSize'] = 6;

		$this->obj['SubFile'] = ['A', 'BC', 'DEF'];

		$this->obj['ConfirmedObjectSize'] = 6;

		self::assertEquals('UTF-8', $this->obj['CodedCharacterSet']);

		$data = $this->obj->toBinary(false);
		self::assertEquals(9168, strlen($data));
		$iptc = TIPTC::iptcparse($data);
		self::assertNotEquals(false, $iptc);
		self::assertEquals(115, $iptc->count()); //ColorCalibrationMatrix is obsolete, not set
		self::assertEquals(116, count(TIPTC::TAG_MAP));
		self::assertEquals(115, $this->obj->count()); //ColorCalibrationMatrix is obsolete, not set
		self::assertEquals($this->obj->toArray(), $iptc->toArray());

		foreach ($this->obj->toArray() as $key => $refVal) {
			self::assertEquals($this->obj[$key], $iptc[$key], "bad $key");
		}
	}


	public function testTList()
	{
		// itemAt, priorityAt, add, remove, and contains are tested.
		$now = time();

		//Add
		$this->obj->add('ProductID', $now);
		$this->obj->add(TIPTCTags::ObjectName, $now + 1);
		$this->obj->add('ICC_Profile', $now + 2);

		//Contains
		self::assertTrue($this->obj->contains(TIPTCTags::ProductID));
		self::assertTrue($this->obj->contains('ProductID'));
		self::assertTrue($this->obj->contains('productid'));

		self::assertTrue($this->obj->contains(TIPTCTags::ObjectName));
		self::assertTrue($this->obj->contains('ObjectName'));
		self::assertTrue($this->obj->contains('objectname'));

		self::assertTrue($this->obj->contains(TIPTCTags::ICC_Profile));
		self::assertTrue($this->obj->contains('ICC_Profile'));
		self::assertTrue($this->obj->contains('icc_profile'));

		//ItemAt
		self::assertEquals($now, $this->obj[TIPTCTags::ProductID]);
		self::assertEquals($now, $this->obj['ProductID']);
		self::assertEquals($now + 1, $this->obj[TIPTCTags::ObjectName]);
		self::assertEquals($now + 1, $this->obj['ObjectName']);
		self::assertEquals($now + 2, $this->obj[TIPTCTags::ICC_Profile]);
		self::assertEquals($now + 2, $this->obj['ICC_Profile']);

		//Add null: a date or a time takes it as now, and any other dataset refuses it
		$this->obj->add('ReleaseTime', null);
		foreach ([TIPTCTags::ObjectName, 'ICC_Profile'] as $key) {
			try {
				$this->obj->add($key, null);
				self::fail('a null is refused');
			} catch (TInvalidDataValueException) {
			}
		}
		self::assertEquals($now + 2, $this->obj['ICC_Profile']);

		//contains, null
		self::assertTrue($this->obj->contains(TIPTCTags::ObjectName));
		self::assertTrue($this->obj->contains('ObjectName'));
		self::assertTrue($this->obj->contains('objectname'));

		self::assertTrue($this->obj->contains(TIPTCTags::ReleaseTime));
		self::assertTrue($this->obj->contains('ReleaseTime'));
		self::assertTrue($this->obj->contains('releasetime'));

		//remove
		$this->obj->remove(TIPTCTags::ObjectName);
		$this->obj->remove('ReleaseTime');
		$this->obj->remove('ICC_Profile');

		//contains, false
		self::assertFalse($this->obj->contains(TIPTCTags::ObjectName));
		self::assertFalse($this->obj->contains('ObjectName'));
		self::assertFalse($this->obj->contains('objectname'));

		self::assertFalse($this->obj->contains(TIPTCTags::ReleaseTime));
		self::assertFalse($this->obj->contains('ReleaseTime'));
		self::assertFalse($this->obj->contains('releasetime'));
	}


	public function testTListAddTypes()
	{
		$now = $this->obj[TIPTCTags::TimeSent] = time();
		self::assertEquals(date('HisO', $now), $this->obj[TIPTCTags::TimeSent]);

		$this->obj[TIPTCTags::TimeSent] = '15:45:11';
		self::assertEquals('154511+0000', $this->obj[TIPTCTags::TimeSent]);

		$this->obj[TIPTCTags::DateSent] = $now;
		self::assertEquals(date('Ymd', $now), $this->obj[TIPTCTags::DateSent]);

		$this->obj[TIPTCTags::DateSent] = '12/01/2022';
		self::assertEquals('20221201', $this->obj[TIPTCTags::DateSent]);

		$this->obj[TIPTCTags::ReferenceDate] = ['01/01/2000', '11/29/2023'];
		self::assertEquals(['20000101', '20231129'], $this->obj[TIPTCTags::ReferenceDate]);

		$this->obj[TIPTCTags::ReferenceDate] = ['01/01/2000', '11/29/2023'];
		self::assertEquals(['20000101', '20231129'], $this->obj[TIPTCTags::ReferenceDate]);

		$this->obj[TIPTCTags::SupplementalType] = '45';
		self::assertEquals(45, $this->obj[TIPTCTags::SupplementalType]);
		self::assertTrue(is_int($this->obj[TIPTCTags::SupplementalType]));

		$this->obj[TIPTCTags::IPTCPixelHeight] = '45920';
		self::assertEquals(45920, $this->obj[TIPTCTags::IPTCPixelHeight]);
		self::assertTrue(is_int($this->obj[TIPTCTags::IPTCPixelHeight]));

		$this->obj[TIPTCTags::DataCompressionMethod] = '28746065';
		self::assertEquals(28746065, $this->obj[TIPTCTags::DataCompressionMethod]);
		self::assertTrue(is_int($this->obj[TIPTCTags::DataCompressionMethod]));

		$this->obj[TIPTCTags::ServiceIdentifier] = 'new value';
		$this->obj[TIPTCTags::DateSent] = time() - 10;
		$ref = $this->obj[TIPTCTags::EnvelopeNumber] = '12345678';
		self::assertEquals($ref, $this->obj[TIPTCTags::EnvelopeNumber]);

		$this->obj[TIPTCTags::ServiceIdentifier] = 'new value';
		self::assertEquals($ref, $this->obj[TIPTCTags::EnvelopeNumber]);

		$this->obj[TIPTCTags::EnvelopeNumber] = '12345678';
		$this->obj[TIPTCTags::DateSent] = time();
		self::assertEquals($ref, $this->obj[TIPTCTags::EnvelopeNumber]);

		unset($this->obj[TIPTCTags::EnvelopeNumber]);
	}

	public function testWidth()
	{
		self::assertNull($this->obj->getWidth());
		self::assertFalse($this->obj->contains(TIPTCTags::IPTCImageWidth));
		$this->obj->setWidth(55);
		self::assertTrue($this->obj->contains(TIPTCTags::IPTCImageWidth));
		self::assertEquals(55, $this->obj->getWidth());
		$this->obj->setWidth(null);
		self::assertFalse($this->obj->contains(TIPTCTags::IPTCImageWidth));
		self::assertNull($this->obj->getWidth());
	}

	public function testHeight()
	{
		self::assertNull($this->obj->getHeight());
		self::assertFalse($this->obj->contains(TIPTCTags::IPTCImageHeight));
		$this->obj->setHeight(55);
		self::assertTrue($this->obj->contains(TIPTCTags::IPTCImageHeight));
		self::assertEquals(55, $this->obj->getHeight());
		$this->obj->setHeight(null);
		self::assertFalse($this->obj->contains(TIPTCTags::IPTCImageHeight));
		self::assertNull($this->obj->getHeight());
	}

	public function testICCProfile()
	{
		self::assertFalse($this->obj->hasICCProfile());
		self::assertFalse($this->obj->contains(TIPTCTags::ICC_Profile));
		self::assertNull($this->obj->getICCProfile());

		$this->obj->setICCProfile($data = "abcdef0123456789");

		self::assertTrue($this->obj->contains(TIPTCTags::ICC_Profile));
		self::assertTrue($this->obj->hasICCProfile());
		self::assertEquals($data, $this->obj->getICCProfile());

		$this->obj->setICCProfile(null);

		self::assertFalse($this->obj->contains(TIPTCTags::ICC_Profile));
		self::assertFalse($this->obj->hasICCProfile());
		self::assertNull($this->obj->getICCProfile());
	}

	public function testTheColorProfileOfARecordSetIsCleanedByCategory()
	{
		// The profile a record set carries (3:66) was kept whole by a scrub of everything,
		// the maker of the device it was made for and a tag of no known purpose with it.
		$profile = ICCProfileBuilder::build([
			'desc' => ICCProfileBuilder::descTag('KEEP-description'),
			'wtpt' => ICCProfileBuilder::xyzTag(0.9642, 1.0, 0.8249),
			'dmnd' => ICCProfileBuilder::descTag('SECRET-maker'),
			'targ' => ICCProfileBuilder::textTag('SECRET-target'),
			'SECR' => ICCProfileBuilder::textTag('SECRET-private'),
		]);
		$block = "\x1C\x03\x42" . pack('n', strlen($profile)) . $profile;
		$iptc = TIPTC::parse($block);
		self::assertSame(['copy of ICC profile: ICC profile data of unknown purpose'], array_keys($iptc->getUnreadData()));
		self::assertSame(0, $iptc->clearPrivateData(TPrivacyCategory::Location));
		self::assertSame($block, $iptc->toBinary(null, false));
		self::assertSame(1, $iptc->clearPrivateData(TPrivacyCategory::CameraModel));
		self::assertSame(2, $iptc->clearPrivateData());
		$left = (string) $iptc->getICCProfile();
		self::assertStringContainsString('KEEP-description', $left);
		self::assertStringNotContainsString('SECRET-', $left);
		self::assertSame([], $iptc->getUnreadData());
		$written = $iptc->toBinary(null, false);
		self::assertSame(0, TIPTC::parse($written)->clearPrivateData());
		// A profile left with no tag describes no color, and the dataset goes.
		$only = ICCProfileBuilder::build(['dmnd' => ICCProfileBuilder::descTag('SECRET-maker')]);
		$block = "\x1C\x03\x42" . pack('n', strlen($only)) . $only;
		$iptc = TIPTC::parse($block);
		self::assertSame(1, $iptc->clearPrivateData(TPrivacyCategory::CameraModel));
		self::assertFalse($iptc->hasICCProfile());
	}

	public function testIPTC()
	{
		self::assertTrue($this->obj->hasIPTC());
		self::assertEquals($this->obj, $this->obj->getIPTC());

		$this->obj[TIPTCTags::TimeSent] = $time = time();
		$binary = $this->obj->toBinary();

		self::assertEquals(8, $this->obj->getCount());
		self::assertTrue($this->obj->setIPTC(null));
		self::assertEquals(0, $this->obj->getCount());

		self::assertTrue($this->obj->setIPTC($binary));
		self::assertEquals(8, $this->obj->getCount());
		self::assertEquals(TIPTC::formatIPTCTime($time), $this->obj[TIPTCTags::TimeSent]);

		$iptc = new TIPTC('');
		$iptc[TIPTCTags::DateSent] = $time;

		self::assertTrue($this->obj->setIPTC($iptc));
		self::assertEquals(1, $this->obj->getCount());
		self::assertEquals(TIPTC::formatIPTCDate($time), $this->obj[TIPTCTags::DateSent]);
		self::assertNull($this->obj[TIPTCTags::TimeSent]);
	}


	public function testEXIF()
	{
		self::assertFalse($this->obj->hasEXIF());
		self::assertFalse($this->obj->contains(TIPTCTags::ExifCameraInfo));
		self::assertNull($this->obj->getEXIF());

		self::assertTrue($this->obj->setEXIF($data = "abcdef0123456789"));

		self::assertTrue($this->obj->contains(TIPTCTags::ExifCameraInfo));
		self::assertTrue($this->obj->hasEXIF());
		self::assertEquals($data, $this->obj->getEXIF());

		$this->obj->setEXIF(null);

		self::assertFalse($this->obj->contains(TIPTCTags::ExifCameraInfo));
		self::assertFalse($this->obj->hasEXIF());
		self::assertNull($this->obj->getEXIF());
	}

	public function testXMP()
	{
		self::assertFalse($this->obj->hasXMP());
		self::assertFalse($this->obj->contains(TIPTCTags::ExifCameraInfo));
		self::assertNull($this->obj->getEXIF());

		self::assertTrue($this->obj->setEXIF($data = "abcdef0123456789"));

		self::assertTrue($this->obj->contains(TIPTCTags::ExifCameraInfo));
		self::assertTrue($this->obj->hasEXIF());
		self::assertEquals($data, $this->obj->getEXIF());

		$this->obj->setEXIF(null);

		self::assertFalse($this->obj->contains(TIPTCTags::ExifCameraInfo));
		self::assertFalse($this->obj->hasEXIF());
		self::assertNull($this->obj->getEXIF());
	}

	public function testReadRejectsANonStringSource()
	{
		$block = 42;
		self::assertFalse($this->obj->read($block));
		// The refused source leaves the existing record set alone.
		self::assertEquals(1, $this->obj->getCount());
		self::assertTrue($this->obj->contains(TIPTCTags::CodedCharacterSet));
	}

	public function testReadStopsWhenTheDeclaredSizeOutrunsTheData()
	{
		// The declared length runs past the end of the block: the reader takes the
		// datasets that are there and stops at the end of the data.
		$block = ["\x1C\x02\x05\x00\x04Test", 100, 0];
		self::assertTrue($this->obj->read($block));
		self::assertEquals('Test', $this->obj[TIPTCTags::ObjectName]);
	}

	public function testReadExtendedLengthDataset()
	{
		// The 0x8004 length marker introduces a 32-bit length.
		$block = ["\x1C\x02\x05" . pack('n', 0x8004) . pack('N', 4) . 'Test', null, 0];
		self::assertTrue($this->obj->read($block));
		self::assertEquals('Test', $this->obj[TIPTCTags::ObjectName]);
	}

	public function testADatasetOfTheExtendedFormStatesItsLengthInAsManyBytesAsItSays()
	{
		// The other fifteen bits of an extended length say how many bytes state it, and
		// IIM lets that be any number: read as a plain length, a caption whose length was
		// stated in two bytes took the city after it for its own.
		$city = "\x1C\x02\x5A\x00\x04Oslo";
		$read = [];
		foreach ([1, 2, 3, 8] as $width) {
			$block = "\x1C\x02\x78" . pack('n', 0x8000 | $width) . substr(pack('J', 5), 8 - $width) . 'hello' . $city;
			$iptc = $this->parsed($block);
			$read[] = [$iptc[TIPTCTags::CaptionAbstract], $iptc[TIPTCTags::City]];
		}
		self::assertSame(array_fill(0, 4, ['hello', 'Oslo']), $read);

		// A length stated in more than seven significant bytes, as one past the block,
		// is the rest of the block; one stated in bytes the block does not hold is none,
		// and the block does not read.
		$iptc = $this->parsed("\x1C\x02\x78" . pack('n', 0x8008) . "\x01" . str_repeat("\0", 7) . 'hello');
		self::assertSame('hello', $iptc[TIPTCTags::CaptionAbstract]);
		$short = "\x1C\x02\x78" . pack('n', 0x8006) . "\0\0\0";

		// A count of no bytes states a length of none, as ExifTool reads it: read as a plain
		// 32,768, the caption took the city after it.  A count past the eight bytes any
		// length takes is a plain length a writer put past 32,767: read as the extended
		// form, 0x9C40 took 7,232 bytes of the caption for a length and the city with it.
		$iptc = $this->parsed("\x1C\x02\x78" . pack('n', 0x8000) . $city . str_repeat("\0", 0x8000));
		$read = [[strlen($iptc[TIPTCTags::CaptionAbstract]), $iptc[TIPTCTags::City]]];
		foreach ([0x8009, 0x9C40] as $plain) {
			$iptc = $this->parsed("\x1C\x02\x78" . pack('n', $plain) . str_repeat('c', $plain) . $city);
			$read[] = [strlen($iptc[TIPTCTags::CaptionAbstract]), $iptc[TIPTCTags::City]];
		}
		self::assertSame([[0, 'Oslo'], [0x8009, 'Oslo'], [0x9C40, 'Oslo']], $read);
		self::assertFalse(TIPTC::parse($short));
	}

	public function testReadRejectsMalformedDatasets()
	{
		// Only one of the two length bytes is present.
		$block = ["\x1C\x02\x05\x00", 100, 0];
		self::assertFalse($this->obj->read($block));

		// The 32-bit extended length is cut short.
		$block = ["\x1C\x02\x05" . pack('n', 0x8004) . "\x00\x00", 100, 0];
		self::assertFalse($this->obj->read($block));

		// The length is declared but the value bytes are missing.
		$block = ["\x1C\x02\x05\x00\x04", 100, 0];
		self::assertFalse($this->obj->read($block));

		// Record 12 is not a record of the model at all.
		$block = "\x1C\x0C\x63\x00\x00";
		self::assertFalse($this->obj->read($block));
		$block = "\x1C\x00\x63\x00\x00";
		self::assertFalse($this->obj->read($block));
	}

	public function testTextWithNoDeclaredCharacterSetIsReadForWhatItIs()
	{
		TestExtensions::requireIconv();
		$dataset = static fn (int $tag, string $value): string => "\x1C\x02" . chr($tag) . pack('n', strlen($value)) . $value;
		$parse = static fn (string $block, ?string $charset = null): false|TIPTC => TIPTC::parse($block, $charset);
		// Declared nothing and wrote UTF-8, as much software does.
		$iptc = $parse($dataset(105, "gr\xC3\xBC\xC3\x9F"));
		self::assertSame('grüß', $iptc[TIPTCTags::Headline]);
		// Declared nothing and wrote Windows-1252: read as ASCII, this text failed to
		// convert and the first edit of the set then wrote the dataset empty.
		$latin = $dataset(105, "gr\xFC\xDF \x93so\x94") . $dataset(90, 'Oslo');
		$iptc = $parse($latin);
		self::assertSame('grüß “so”', $iptc[TIPTCTags::Headline]);
		self::assertSame($latin, $iptc->toBinary(null, false), 'unchanged, it is written back as read');
		// A byte Windows-1252 leaves undefined: as Latin-1, where every byte is a character
		// (and that one a control character, which a headline does not take: held as it was
		// read, reported, and removed when the set is asked to conform).
		$iptc = $parse($dataset(105, "a\x81\xE9"));
		self::assertSame("a\u{81}é", $iptc[TIPTCTags::Headline]);
		self::assertSame([TIPTCTags::Headline], array_keys($iptc->validate(TConformanceCategory::Type)));
		self::assertSame(1, $iptc->conform(TConformanceCategory::Type));
		self::assertSame('aé', $iptc[TIPTCTags::Headline]);
		self::assertSame([], $iptc->validate(TConformanceCategory::Type));

		// A fallback that is a real character set is the one used; a set given to read() is not second-guessed.
		$block = $dataset(105, "\xA3\xF3d\xBC");
		self::assertSame('Łódź', TLatin2IPTC::parse($block)[TIPTCTags::Headline]);
		$block = $dataset(105, "\xA3\xF3d\xBC");
		self::assertSame('Łódź', $parse($block, 'ISO-8859-2')[TIPTCTags::Headline]);
		// Where iconv is not loaded there is no conversion to ask for: as Latin-1.
		$block = $dataset(105, "gr\xFC\xDF");
		self::assertSame('grüß', TIPTCWithoutIconv::parse($block)[TIPTCTags::Headline]);
		// A declaration in the block ends the guessing.
		$declared = "\x1C\x01\x5A\x00\x03\x1B%G" . $dataset(105, "gr\xC3\xBC\xC3\x9F");
		self::assertSame('grüß', $parse($declared)[TIPTCTags::Headline]);
	}

	public function testAnEditedSetThatDeclaredNothingSaysWhatItIsWrittenIn()
	{
		TestExtensions::requireIconv();
		$dataset = static fn (int $tag, string $value): string => "\x1C\x02" . chr($tag) . pack('n', strlen($value)) . $value;
		$parse = static fn (string $block, ?string $charset = null): false|TIPTC => TIPTC::parse($block, $charset);
		$declaration = "\x1C\x01\x5A\x00\x03\x1B%G";
		$iptc = $parse($dataset(105, "gr\xFC\xDF") . $dataset(90, 'Oslo'));
		$iptc[TIPTCTags::City] = 'geändert';
		$written = $iptc->toBinary(null, false);
		self::assertSame($declaration . $dataset(105, 'grüß') . $dataset(90, 'geändert'), $written);
		$round = $parse($written);
		self::assertSame(['grüß', 'geändert'], [$round[TIPTCTags::Headline], $round[TIPTCTags::City]]);

		// Nothing beyond ASCII needs no declaration, and a set that has one keeps it as it is.
		$iptc = $parse($dataset(105, 'plain') . $dataset(90, 'Oslo'));
		$iptc[TIPTCTags::City] = 'Bergen';
		self::assertSame($dataset(105, 'plain') . $dataset(90, 'Bergen'), $iptc->toBinary(null, false));
		$iptc = $parse($declaration . $dataset(90, 'Oslo'));
		$iptc[TIPTCTags::City] = 'Tromsø';
		self::assertSame($declaration . $dataset(90, 'Tromsø'), $iptc->toBinary(null, false));

		// A caller that names the character set has chosen: nothing is declared for it.
		$iptc = $parse($dataset(90, 'Oslo'));
		$iptc[TIPTCTags::City] = 'Tromsø';
		self::assertSame($dataset(90, "Troms\xF8"), $iptc->toBinary('ISO-8859-1', false));

		// Numbers and the envelope's own text do not count as text to declare for.
		$iptc = $parse("\x1C\x02\x00\x00\x02\x00\x04" . $dataset(90, 'Oslo'));
		$iptc[TIPTCTags::City] = 'Bergen';
		self::assertStringNotContainsString("\x1B%G", $iptc->toBinary(null, false));
	}

	public function testTextTooLongForItsDatasetIsCutBetweenCharacters()
	{
		// Cut by bytes, a hundred characters of three bytes in a dataset of 256 ended on
		// the first byte of the eighty-sixth: what was written was no longer UTF-8.
		$iptc = new TIPTC();
		$iptc[TIPTCTags::Headline] = str_repeat('日', 100);
		self::assertSame(str_repeat('日', 85), $iptc[TIPTCTags::Headline]);
		$iptc[TIPTCTags::ObjectName] = str_repeat('a', 63) . 'é';
		self::assertSame(str_repeat('a', 63), $iptc[TIPTCTags::ObjectName]);
		$iptc[TIPTCTags::ObjectName] = str_repeat('a', 62) . 'é';
		self::assertSame(str_repeat('a', 62) . 'é', $iptc[TIPTCTags::ObjectName]);
		$iptc[TIPTCTags::Keywords] = [str_repeat('é', 40), 'kept'];
		self::assertSame([str_repeat('é', 32), 'kept'], $iptc[TIPTCTags::Keywords]);
		$written = $iptc->toBinary();
		$round = TIPTC::parse($written);
		self::assertSame(str_repeat('日', 85), $round[TIPTCTags::Headline]);
		self::assertSame([str_repeat('é', 32), 'kept'], $round[TIPTCTags::Keywords]);

		$fix = new class () extends TIPTC {
			public static function fix(string $value, ?int $lower, ?int $upper, bool $zero = false, bool $text = false): array
			{
				$adjusted = static::fixBoundary($value, $lower, $upper, $zero, $text);
				return [$value, $adjusted];
			}
		};
		// Bytes are cut as bytes; text that fits no whole character is cut to nothing.
		self::assertSame(["\xE6\x97", true], $fix::fix('日本', 0, 2));
		self::assertSame(['', true], $fix::fix('日本', 0, 2, false, true));
		// Text cut below the least its dataset may hold is padded back to it.
		self::assertSame(['é ', true], $fix::fix('éé', 3, 3, false, true));
		self::assertSame(['007', true], $fix::fix('7', 3, null, true));
		self::assertSame(['ab ', true], $fix::fix('ab', 3, 8));
		// Within its bounds, with no upper bound, or with no bounds at all, nothing changes.
		self::assertSame(['日本', false], $fix::fix('日本', 0, 6, false, true));
		self::assertSame(['日本', false], $fix::fix('日本', 0, -1, false, true));
		self::assertSame(['日本', false], $fix::fix('日本', null, null));
	}

	public function testADatasetWithNoDefinitionIsKeptAsItsBytes()
	{
		// One dataset this class does not define used to make the whole block read as
		// absent, and a container then dropped the block: the byline and the copyright
		// notice with it.
		$dataset = static fn (int $record, int $tag, string $value): string => "\x1C" . chr($record) . chr($tag) . pack('n', strlen($value)) . $value;
		$block = $dataset(2, 80, 'Photographer') . $dataset(2, 99, 'x') . $dataset(2, 116, '(c) Holder') . $dataset(9, 99, 'yz');
		$iptc = TIPTC::parse($block);
		self::assertNotFalse($iptc);
		self::assertSame(['Photographer'], $iptc[TIPTCTags::ByLine]);
		self::assertSame('(c) Holder', $iptc[TIPTCTags::CopyrightNotice]);
		self::assertSame([$dataset(2, 99, 'x'), $dataset(9, 99, 'yz')], $iptc->getUnknownDatasets());
		self::assertSame($block, $iptc->toBinary(null, false));

		// Edited, the block is written again with each where it stood.
		$iptc[TIPTCTags::CopyrightNotice] = '(c) Another';
		self::assertSame(
			$dataset(2, 80, 'Photographer') . $dataset(2, 99, 'x') . $dataset(2, 116, '(c) Another') . $dataset(9, 99, 'yz'),
			$iptc->toBinary('UTF-8', false),
		);

		// One that stood first stays first, and one whose neighbour is removed goes last.
		$block = $dataset(2, 99, 'first') . $dataset(2, 80, 'Photographer') . $dataset(2, 98, 'after') . $dataset(2, 116, '(c) Holder');
		$iptc = TIPTC::parse($block);
		unset($iptc[TIPTCTags::ByLine]);
		self::assertSame($dataset(2, 99, 'first') . $dataset(2, 116, '(c) Holder') . $dataset(2, 98, 'after'), $iptc->toBinary('UTF-8', false));

		// A value of 32768 bytes or more keeps its extended length.
		$long = "\x1C\x02\x63" . pack('nN', 0x8004, 40000) . str_repeat('v', 40000);
		$iptc = TIPTC::parse($long);
		$iptc[TIPTCTags::City] = 'Oslo';
		self::assertStringStartsWith($long, $iptc->toBinary('UTF-8', false));

		$iptc->clear();
		self::assertSame([], $iptc->getUnknownDatasets());
	}

	public function testADatasetKeptForThePictureIsHeldToItsDefinitionByAScrubOfEverything()
	{
		// The kind of audio is two characters, and is kept for saying it.  Held as it was
		// read, the dataset keeps whatever was put there under its number.
		$dataset = static fn (int $tag, string $value): string => "\x1C\x02" . chr($tag) . pack('n', strlen($value)) . $value;
		$block = $dataset(150, '1A and something that is none of its business') . $dataset(120, str_repeat('c', 3000));
		$iptc = TIPTC::parse($block);
		self::assertSame(['datasets holding more than they are defined to'], array_keys($iptc->getUnreadData()));
		self::assertSame(0, $iptc->clearPrivateData(TPrivacyCategory::All & ~(TPrivacyCategory::UnknownBlock | TPrivacyCategory::Description)));
		self::assertSame($block, $iptc->toBinary(null, false));
		self::assertSame(1, $iptc->clearPrivateData(TPrivacyCategory::UnknownBlock));
		self::assertSame('1A', $iptc[TIPTCTags::AudioType]);
		self::assertSame(3000, strlen($iptc[TIPTCTags::CaptionAbstract]), 'a caption is removed as a description, or left as it is');
		self::assertSame([], $iptc->getUnreadData());
		self::assertSame(0, $iptc->clearPrivateData(TPrivacyCategory::UnknownBlock));
	}

	private function parsed(string $block): TIPTC
	{
		return TIPTC::parse($block);
	}

	public function testADatasetKeptForThePictureIsWhatItsNumberSaysItIs()
	{
		// A record version is a number of two bytes, a character set a designation, a
		// colour profile a profile.  Kept by their numbers, each came through a scrub of
		// everything holding whatever was put under it.
		$dataset = static fn (int $record, int $tag, string $value): string => "\x1C" . chr($record) . chr($tag) . pack('n', strlen($value)) . $value;
		$profile = pack('N', 132) . str_repeat("\0", 32) . 'acsp' . str_repeat("\0", 92);
		$sound = $dataset(1, 0, "\0\4") . $dataset(1, 90, "\x1B%G") . $dataset(2, 0, "\0\4") . $dataset(3, 55, "\1") . $dataset(3, 66, $profile) . $dataset(3, 110, pack('N', 7));
		$iptc = $this->parsed($sound);
		self::assertSame([], $iptc->getUnreadData());
		self::assertSame(0, $iptc->clearPrivateData());
		self::assertSame($sound, $iptc->toBinary(null, false));

		$block = $dataset(1, 0, 'SECRET in a version')
			. $dataset(1, 90, "\x1B%G")
			. $dataset(2, 0, "\0\4")
			. $dataset(3, 55, 'SECRET in a byte')
			. $dataset(3, 66, 'SECRET in a profile')
			. $dataset(3, 110, 'SECRET in four bytes');
		$iptc = $this->parsed($block);
		$named = [TIPTCTags::EnvelopeRecordVersion, TIPTCTags::SupplementalType, TIPTCTags::ICC_Profile, TIPTCTags::DataCompressionMethod];
		self::assertSame(
			['datasets holding more than they are defined to' => '4 of them (' . implode(', ', $named) . '): kept for the picture, and holding text past their length or their characters, or bytes that are not what the dataset is'],
			$iptc->getUnreadData(),
		);
		self::assertSame(0, $iptc->clearPrivateData(TPrivacyCategory::All & ~TPrivacyCategory::UnknownBlock));
		self::assertSame($block, $iptc->toBinary(null, false));
		self::assertSame(4, $iptc->clearPrivateData(TPrivacyCategory::UnknownBlock));
		self::assertSame($dataset(1, 90, "\x1B%G") . $dataset(2, 0, "\0\4"), $iptc->toBinary(null, false));
		self::assertSame(0, $iptc->clearPrivateData());

		// A number a caller sets, or takes away, is no longer the one that was read.
		$iptc = $this->parsed($block);
		$iptc[TIPTCTags::EnvelopeRecordVersion] = 4;
		$iptc->remove(TIPTCTags::SupplementalType);
		$iptc[TIPTCTags::ICC_Profile] = $profile;
		self::assertStringContainsString('1 of them (' . TIPTCTags::DataCompressionMethod . ')', current($iptc->getUnreadData()));
		// A profile is the length it states, and one that is cut short is none.
		$iptc[TIPTCTags::ICC_Profile] = substr($profile, 0, 131);
		self::assertStringContainsString('2 of them', current($iptc->getUnreadData()));
		$iptc[TIPTCTags::ICC_Profile] = $profile . "\0";
		self::assertStringContainsString('2 of them', current($iptc->getUnreadData()));
		$iptc[TIPTCTags::ICC_Profile] = str_repeat("\0", 132);
		self::assertStringContainsString('2 of them', current($iptc->getUnreadData()), 'the length of a profile, and no profile');

		// A character set is declared in escape sequences.  One that reads as a name and
		// holds more than its sequences is kept as that name, and written as it alone.
		$iptc = $this->parsed($dataset(1, 90, "\x1B%G\x1BSECRET") . $dataset(2, 120, "caf\xC3\xA9"));
		self::assertSame('UTF-8', $iptc[TIPTCTags::CodedCharacterSet]);
		self::assertStringContainsString('1 of them (' . TIPTCTags::CodedCharacterSet . ')', current($iptc->getUnreadData()));
		self::assertSame(1, $iptc->clearPrivateData(TPrivacyCategory::UnknownBlock));
		self::assertSame($dataset(1, 90, "\x1B%G") . $dataset(2, 120, "caf\xC3\xA9"), $iptc->toBinary(null, false));
		self::assertSame(0, $iptc->clearPrivateData(TPrivacyCategory::UnknownBlock));
		// One that reads as no name and is not sequences at all is nothing to keep.
		$iptc = $this->parsed($dataset(1, 90, 'SECRET') . $dataset(2, 120, 'plain'));
		self::assertStringContainsString('1 of them (' . TIPTCTags::CodedCharacterSet . ')', current($iptc->getUnreadData()));
		self::assertSame(1, $iptc->clearPrivateData(TPrivacyCategory::UnknownBlock));
		self::assertSame($dataset(2, 120, 'plain'), $iptc->toBinary(null, false));
		// Sequences this library knows and cannot give one name are what they are, and
		// so is a name a caller set.
		$two = $dataset(1, 90, "\x1B-A\x1B-B") . $dataset(2, 10, '5');
		$iptc = $this->parsed($two);
		self::assertSame("\x1B-A\x1B-B", $iptc[TIPTCTags::CodedCharacterSet]);
		self::assertSame([], $iptc->getUnreadData());
		self::assertSame(0, $iptc->clearPrivateData());
		self::assertSame($two, $iptc->toBinary(null, false));
		$iptc = new TIPTC('ISO-8859-1');
		self::assertSame([], $iptc->getUnreadData());
		// A set read under one name and since given another is written under the other.
		$iptc = $this->parsed($dataset(1, 90, "\x1B%G\x1BSECRET") . $dataset(2, 10, '5'));
		$iptc[TIPTCTags::CodedCharacterSet] = 'ISO-8859-1';
		self::assertSame([], $iptc->getUnreadData());
		self::assertSame($dataset(1, 90, "\x1B-A") . $dataset(2, 10, '5'), $iptc->toBinary(null, false));

		// The tables of a news photo are bytes of any length, with nothing to tell a
		// table from anything else put under its number: of unknown purpose.
		$iptc = $this->parsed($dataset(3, 0, "\0\4") . $dataset(3, 85, 'SECRET in a palette') . $dataset(3, 70, 'a matrix') . $dataset(3, 80, 'a table') . $dataset(3, 125, 'end points'));
		self::assertSame(['datasets of unknown purpose'], array_keys($iptc->getUnreadData()));
		self::assertSame(4, $iptc->clearPrivateData(TPrivacyCategory::UnknownBlock));
		self::assertSame($dataset(3, 0, "\0\4"), $iptc->toBinary(null, false));
	}

	public function testBytesOfABlockThatNoDatasetReadHoldsAreReportedAndDropped()
	{
		// A dataset with one value is read where it first stands, and the reading stops at
		// the first byte that begins no dataset.  A set that was only read is written as
		// the bytes it was read from, so what was stated a second time and what followed
		// the last dataset went back into the file, and no scrub could see either.
		$dataset = static fn (int $tag, string $value): string => "\x1C\x02" . chr($tag) . pack('n', strlen($value)) . $value;
		$block = $dataset(0, "\0\4") . $dataset(120, 'the caption') . $dataset(120, 'SECRET the second') . $dataset(25, 'one') . $dataset(25, 'two') . "\0\0SECRET after\0";
		$iptc = $this->parsed($block);
		self::assertSame('the caption', $iptc[TIPTCTags::CaptionAbstract]);
		self::assertSame(['one', 'two'], $iptc[TIPTCTags::Keywords]);
		self::assertSame(['bytes outside the datasets read' => '34 bytes: a dataset stated a second time where it has one value, or what follows the last dataset'], $iptc->getUnreadData());
		self::assertSame([], $iptc->getUnreadData(TPrivacyCategory::UnreadCarrier));
		self::assertSame(0, $iptc->clearPrivateData(TPrivacyCategory::Location));
		self::assertSame($block, $iptc->toBinary(null, false), 'written as read until something is removed');

		self::assertSame(1, $iptc->clearPrivateData(TPrivacyCategory::UnknownBlock));
		self::assertSame($dataset(0, "\0\4") . $dataset(120, 'the caption') . $dataset(25, 'one') . $dataset(25, 'two'), $iptc->toBinary(null, false));
		self::assertSame([], $iptc->getUnreadData());
		self::assertSame(0, $iptc->clearPrivateData(TPrivacyCategory::UnknownBlock));

		// An edit lays the set out afresh, and they are not in it.
		$iptc = $this->parsed($block);
		$iptc[TIPTCTags::City] = 'Oslo';
		self::assertSame([], $iptc->getUnreadData());
		self::assertStringNotContainsString('SECRET', $iptc->toBinary(null, false));
		// Padding after the last dataset is padding.
		$padded = $dataset(120, 'the caption') . "\0\0\0";
		self::assertSame([], $this->parsed($padded)->getUnreadData());
		self::assertSame($padded, $this->parsed($padded)->toBinary(null, false));
	}

	public function testAScrubWritesNoEnvelopeDatasetTheSetDidNotHold()
	{
		// Asked to replace an envelope number in a set with no service identifier, a scrub
		// wrote one to derive the number from: the name of this library, in a file it had
		// only cleaned, which the next scrub then replaced in its turn.
		$dataset = static fn (int $record, int $tag, string $value): string => "\x1C" . chr($record) . chr($tag) . pack('n', strlen($value)) . $value;
		$sentinel = TIPTC::computeEnvelopeNumber(TIPTC::ScrubbedServiceIdentifier, TIPTC::ScrubbedDate);
		$cases = [
			'a number alone' => [$dataset(1, 40, '12345678'), $dataset(1, 40, $sentinel), 1],
			'a sender alone' => [$dataset(1, 30, 'ACME'), $dataset(1, 30, TIPTC::ScrubbedServiceIdentifier), 1],
			'a date alone' => [$dataset(1, 70, '20260717'), $dataset(1, 70, TIPTC::ScrubbedDate), 1],
			'a sender and a date' => [
				$dataset(1, 30, 'ACME') . $dataset(1, 70, '20260717'),
				$dataset(1, 30, TIPTC::ScrubbedServiceIdentifier) . $dataset(1, 70, TIPTC::ScrubbedDate),
				2,
			],
			'a date and a number' => [
				$dataset(1, 40, '12345678') . $dataset(1, 70, '20260717'),
				$dataset(1, 40, $sentinel) . $dataset(1, 70, TIPTC::ScrubbedDate),
				2,
			],
			'no envelope' => ['', '', 0],
		];
		foreach ($cases as $what => [$envelope, $scrubbed, $count]) {
			$iptc = $this->parsed($envelope . $dataset(2, 90, 'Oslo') . $dataset(2, 10, '5'));
			self::assertSame($count + 1, $iptc->clearPrivateData(), $what);
			$written = $iptc->toBinary(null, false);
			self::assertSame($scrubbed . $dataset(2, 10, '5'), $written, $what);
			self::assertStringNotContainsString('PRADO' . substr(Prado::getVersion(), 0, 5), $written, $what);
			self::assertSame(0, $iptc->clearPrivateData(), "$what: a second scrub");
			self::assertSame($written, $iptc->toBinary(null, false), $what);
			self::assertSame(0, $this->parsed($written)->clearPrivateData(), "$what: a scrub of what was written");
		}

		// A scrub of the dates alone derives the number again from the sender the set
		// names, and one of the sender alone from the date it states.
		$iptc = $this->parsed($dataset(1, 30, 'ACME') . $dataset(1, 40, '12345678'));
		self::assertSame(1, $iptc->clearPrivateData(TPrivacyCategory::Timestamp));
		self::assertSame($dataset(1, 30, 'ACME') . $dataset(1, 40, TIPTC::computeEnvelopeNumber('ACME', TIPTC::ScrubbedDate)), $iptc->toBinary(null, false));
		self::assertSame(0, $iptc->clearPrivateData(TPrivacyCategory::Timestamp));
		self::assertSame(2, $iptc->clearPrivateData(TPrivacyCategory::Author));
		self::assertSame($dataset(1, 30, TIPTC::ScrubbedServiceIdentifier) . $dataset(1, 40, $sentinel), $iptc->toBinary(null, false));
		self::assertSame(0, $iptc->clearPrivateData(TPrivacyCategory::Location));
	}

	public function testTextIsWrittenInTheCharacterSetTheSetDeclares()
	{
		// Latin-1 is declared by two sequences, one for each half of the code table.  Read
		// by its first, the set was taken for ASCII and its text for undeclared; written,
		// its text went out as UTF-8 under the declaration it was read with.
		TestExtensions::requireIconv();
		$dataset = static fn (int $record, int $tag, string $value): string => "\x1C" . chr($record) . chr($tag) . pack('n', strlen($value)) . $value;
		foreach (["\x1B(B\x1B-A", "\x1B-A", "\x1B,A", "\x1B.A\x1B(B"] as $designation) {
			$block = $dataset(1, 90, $designation) . $dataset(2, 120, "caf\xE9") . $dataset(2, 202, "\xC3\xA9");
			$iptc = $this->parsed($block);
			self::assertSame('ISO-8859-1', $iptc[TIPTCTags::CodedCharacterSet], bin2hex($designation));
			self::assertSame('café', $iptc[TIPTCTags::CaptionAbstract]);
			$iptc[TIPTCTags::City] = 'Ålesund';
			// The declaration is the one that was read, the text is in the set it names,
			// and a preview is bytes and not text.
			self::assertSame($block . $dataset(2, 90, "\xC5lesund"), $iptc->toBinary(null, false), bin2hex($designation));
			// Named a set of its own by the caller, a set that declares one is still
			// written in the one it declares.
			self::assertSame($block . $dataset(2, 90, "\xC5lesund"), $iptc->toBinary('ASCII', false));
		}

		// A set a caller builds is declared as ISO 2022 writes it.
		$iptc = new TIPTC('ISO-8859-1');
		$iptc[TIPTCTags::CaptionAbstract] = 'café';
		self::assertStringContainsString($dataset(1, 90, "\x1B-A"), $iptc->toBinary(null, false));
		self::assertStringContainsString($dataset(2, 120, "caf\xE9"), $iptc->toBinary(null, false));
	}

	public function testTextTheDeclaredCharacterSetCannotHoldIsWrittenAsUtf8AndSaysSo()
	{
		// A by-line the declared set has no characters for was written as UTF-8 under the
		// Latin-1 declaration, and read back as Latin-1 by everything else.
		$dataset = static fn (int $record, int $tag, string $value): string => "\x1C" . chr($record) . chr($tag) . pack('n', strlen($value)) . $value;
		$block = $dataset(1, 90, "\x1B-A") . $dataset(2, 0, "\0\4") . $dataset(2, 120, "caf\xE9") . $dataset(2, 25, 'one') . $dataset(2, 25, "tw\xF6");
		$unicode = $dataset(1, 90, "\x1B%G") . $dataset(2, 0, "\0\4") . $dataset(2, 120, "caf\xC3\xA9") . $dataset(2, 25, 'one') . $dataset(2, 25, "tw\xC3\xB6");
		$iptc = $this->parsed($block);
		self::assertSame('café', $iptc[TIPTCTags::CaptionAbstract]);
		$iptc[TIPTCTags::ByLine] = ['中村'];
		self::assertSame($unicode . $dataset(2, 80, '中村'), $iptc->toBinary(null, false));
		self::assertSame($unicode . $dataset(2, 80, '中村'), $iptc->toBinary('ISO-8859-1', false), 'the set declares one, whatever the caller names');
		$again = $this->parsed($iptc->toBinary(null, false));
		self::assertSame(['中村'], $again[TIPTCTags::ByLine]);
		self::assertSame(['one', 'twö'], $again[TIPTCTags::Keywords]);

		// With no extension to convert with, nothing beyond ASCII can be written in any
		// set but the one the text is held in.
		$iptc = TUnconvertingIPTC::parse($block);
		$iptc[TIPTCTags::City] = 'Oslo';
		self::assertSame($unicode . $dataset(2, 90, 'Oslo'), $iptc->toBinary(null, false));
		// Plain text is the same bytes in every set here, and is written under the
		// declaration it was read with.
		$plain = $dataset(1, 90, "\x1B-A") . $dataset(2, 120, 'plain');
		$iptc = TUnconvertingIPTC::parse($plain);
		$iptc[TIPTCTags::City] = 'Oslo';
		self::assertSame($plain . $dataset(2, 90, 'Oslo'), $iptc->toBinary(null, false));

		// An iconv that writes a character of its own choosing where the set has none
		// has not written the text.
		$iptc = TSubstitutingIPTC::parse($block);
		$iptc[TIPTCTags::City] = 'Oslo';
		self::assertSame($unicode . $dataset(2, 90, 'Oslo'), $iptc->toBinary(null, false));

		// A caller that names the set for one that declares none has chosen, and is told
		// when the text cannot be written in it: before, it was written as UTF-8 and said
		// to be in the set named.
		$iptc = $this->parsed($dataset(2, 120, 'plain'));
		$iptc[TIPTCTags::ByLine] = ['中村'];
		try {
			$iptc->toBinary('ISO-8859-1', false);
			self::fail('text was written in a character set that does not hold it');
		} catch (\Prado\Exceptions\TIOException $e) {
			self::assertSame('IPTC text cannot be written in the character set \'ISO-8859-1\': it holds a character the set does not, or there is no iconv extension to convert it with.', $e->getMessage());
		}
		self::assertSame($dataset(1, 90, "\x1B%G") . $dataset(2, 120, 'plain') . $dataset(2, 80, '中村'), $iptc->toBinary(null, false), 'the set is as it was');
		self::assertSame($dataset(2, 120, 'plain') . $dataset(2, 80, '中村'), $iptc->toBinary('UTF-8', false));

		// Where the fallback set can hold the text, an edited set that declares nothing
		// still says what it is written in.
		$plainBlock = $dataset(2, 120, 'plain');
		$iptc = TUtf8IPTC::parse($plainBlock);
		$iptc[TIPTCTags::City] = 'Ålesund';
		self::assertSame($dataset(1, 90, "\x1B%G") . $dataset(2, 120, 'plain') . $dataset(2, 90, "\xC3\x85lesund"), $iptc->toBinary(null, false));

		// A dataset of bytes is not text, and is not converted as if it were.
		self::assertSame("\x1C\x02\xCA\x00\x02\xC3\xA9", TIPTC::tagBinary(TIPTCTags::ObjectPreviewData, "\xC3\xA9", 'ISO-8859-1'));
	}

	public function testASequenceOfSeveralDesignationsNamesTheOneSetTheyMake()
	{
		// Latin-1 is ASCII in the lower half of the code table and its own upper half,
		// one designation each: read by the first alone, as the framework's converter
		// reads it, it was ASCII.
		self::assertSame('ISO-8859-1', TOpenIPTC::decodeEscapeCharset("\x1B(B\x1B-A"));
		self::assertSame('ISO-8859-1', TOpenIPTC::decodeEscapeCharset("\x1B-A\x1B(@"));
		self::assertSame('ISO-8859-2', TOpenIPTC::decodeEscapeCharset("\x1B(B\x1B-B\x1B.B"));
		self::assertSame('ASCII.en_US', TOpenIPTC::decodeEscapeCharset("\x1B(B"));
		self::assertSame('ASCII', TOpenIPTC::decodeEscapeCharset("\x1B(@\x1B(B"), 'the plain seven bits, twice over');
		// Two sets beyond the plain seven bits are no one set, and a sequence that
		// designates none says nothing.
		self::assertNull(TOpenIPTC::decodeEscapeCharset("\x1B-A\x1B-B"));
		self::assertNull(TOpenIPTC::decodeEscapeCharset("\x1B(B\x1B(K\x1B-A"));
		self::assertNull(TOpenIPTC::decodeEscapeCharset(''));
		self::assertNull(TOpenIPTC::decodeEscapeCharset("\x1B\x7F\x7F"));
		// A sequence it does not know beside one it does is passed over, as before.
		self::assertSame('UTF-8', TOpenIPTC::decodeEscapeCharset("\x1B%G\x1Bnothing"));
	}

	public function testBytesAreDesignationsOnlyWhenEveryOneOfThemIs()
	{
		self::assertTrue(TOpenIPTC::isEscapeCharset("\x1B%G"));
		self::assertTrue(TOpenIPTC::isEscapeCharset("\x1B(B\x1B-A"));
		self::assertTrue(TOpenIPTC::isEscapeCharset("\x1B-A\x1B-B"), 'known, though they name no one set');
		self::assertFalse(TOpenIPTC::isEscapeCharset("\x1B%G\x1Bnothing"));
		self::assertFalse(TOpenIPTC::isEscapeCharset("\x1B%Gand more"));
		self::assertFalse(TOpenIPTC::isEscapeCharset("text\x1B%G"));
		self::assertFalse(TOpenIPTC::isEscapeCharset("\x1B"));
		self::assertFalse(TOpenIPTC::isEscapeCharset(''));
		self::assertFalse(TOpenIPTC::isEscapeCharset('UTF-8'));
	}

	public function testEncodeEscapeCharset()
	{
		self::assertSame("\x1B\x25\x47", TOpenIPTC::encodeEscapeCharset('UTF-8'));
		self::assertNull(TOpenIPTC::encodeEscapeCharset('NO-SUCH-CHARSET'));
		// A set of the upper half of the code table is designated there, as ISO 2022 does
		// and other readers expect; one with no such sequence takes the first it has.
		self::assertSame("\x1B\x2D\x41", TOpenIPTC::encodeEscapeCharset('ISO-8859-1'));
		self::assertSame("\x1B\x28\x42", TOpenIPTC::encodeEscapeCharset('ASCII.en_US'));
	}

	public function testTheRegisteredPartsOfIso8859AreNamedByTheirDesignations()
	{
		// The register gives each part of ISO 8859 a final byte: those with none here were
		// read as no set and written under none.  ESC - E is the ECMA Cyrillic set, read
		// as ISO 8859-5 still, and never what ISO 8859-5 is written as.
		$named = [];
		foreach (['L' => 'ISO-8859-5', 'M' => 'ISO-8859-9', 'V' => 'ISO-8859-10', 'T' => 'ISO-8859-11', 'Y' => 'ISO-8859-13', '_' => 'ISO-8859-14', 'b' => 'ISO-8859-15', 'f' => 'ISO-8859-16'] as $final => $set) {
			$named[] = [TOpenIPTC::decodeEscapeCharset("\x1B-$final"), TOpenIPTC::encodeEscapeCharset($set)];
			$expected[] = [$set, "\x1B-$final"];
		}
		self::assertSame($expected, $named);
		self::assertSame('ISO-8859-5', TOpenIPTC::decodeEscapeCharset("\x1B-E"));
		self::assertTrue(TOpenIPTC::isEscapeCharset("\x1B(B\x1B-M"));
	}

	public function testTextASetHoldsNoAsciiForIsNotWrittenInItBecauseItCameBackUnchanged()
	{
		// ISO 5427 has Cyrillic where ASCII has Latin letters, and an iconv that does not
		// know it hands the text back as it was given: 'Rom' was written under that
		// declaration and read back as Cyrillic.  It is written as UTF-8, and says so.
		$dataset = static fn (int $record, int $tag, string $value): string => "\x1C" . chr($record) . chr($tag) . pack('n', strlen($value)) . $value;
		$iptc = $this->parsed($dataset(1, 90, "\x1B(N") . $dataset(2, 90, 'x'));
		$iptc[TIPTCTags::City] = 'Rom';
		$read = $this->parsed($iptc->toBinary(null, false));
		self::assertSame(['UTF-8', 'Rom'], [$read[TIPTCTags::CodedCharacterSet], $read[TIPTCTags::City]]);

		// In a set that holds ASCII, text that is ASCII is written in it as before.
		$iptc = $this->parsed($dataset(1, 90, "\x1B-A") . $dataset(2, 90, 'x'));
		$iptc[TIPTCTags::City] = 'Rom';
		self::assertSame($dataset(1, 90, "\x1B-A") . $dataset(2, 90, 'Rom'), $iptc->toBinary(null, false));

		// Unchanged text is believed in such a set only where the set is shown to be
		// converted at all: by an extension that does not know it, nothing is; by one
		// that does, the digits it shares with ASCII are written in it and the letters,
		// which read back as other letters, are not.
		$cyrillic = $dataset(1, 90, "\x1B(N") . $dataset(2, 90, '7');
		$written = [];
		foreach ([[TUnconvertingIPTC::class, '12'], [TLetterlessIPTC::class, '12'], [TLetterlessIPTC::class, 'Rom']] as [$class, $city]) {
			$iptc = $class::parse($cyrillic);
			$iptc[TIPTCTags::Headline] = $city;
			$written[] = $iptc->toBinary(null, false);
		}
		self::assertSame([
			$dataset(1, 90, "\x1B%G") . $dataset(2, 90, '7') . $dataset(2, 105, '12'),
			$cyrillic . $dataset(2, 105, '12'),
			$dataset(1, 90, "\x1B%G") . $dataset(2, 90, '7') . $dataset(2, 105, 'Rom'),
		], $written);
	}

	public function testAsciiIsWrittenAsItselfUnderADesignationThatLeavesTheSevenBitsAscii()
	{
		// ESC ) I puts the katakana of JIS X 0201 past 127 and leaves ASCII where it was.
		// A title in ASCII put beside katakana read with nothing to convert them was
		// refused, as if the set held no ASCII; under a designation into G0 it holds none.
		$dataset = static fn (int $record, int $tag, string $value): string => "\x1C" . chr($record) . chr($tag) . pack('n', strlen($value)) . $value;
		$outcomes = [];
		foreach (["\x1B)I", "\x1B(B\x1B)I", "\x1B$)B", "\x1B(I", "\x1B(J", "\x1B$(B"] as $designation) {
			$kana = $dataset(1, 90, $designation) . $dataset(2, 120, "\xB6\xC0\xB6\xC5");
			$iptc = TUnconvertingIPTC::parse($kana);
			$iptc[TIPTCTags::ObjectName] = 'Edited';
			try {
				$outcomes[] = $iptc->toBinary(null, false) === $kana . $dataset(2, 5, 'Edited');
			} catch (TIOException $e) {
				$outcomes[] = $e->getMessage();
			}
		}
		$refusal = 'IPTC text that was read unconverted cannot be written beside text the character set \'%s\' is not shown to hold: the set would have to be written as UTF-8, and that text as the misreading of it.';
		self::assertSame([true, true, true, sprintf($refusal, 'JIS_X0201'), sprintf($refusal, 'JIS_X0201'), sprintf($refusal, 'JIS0208')], $outcomes);

		// Past the seven bits, text is written in the set where the conversion gives bytes
		// past 127 that read back as it, and otherwise the set is written as UTF-8: an
		// iconv's JIS X 0201 may be the seven-bit form, which under ESC ) I reads as ASCII.
		$written = [];
		try {
			foreach (['eight', 'seven', 'none', 'misread'] as $form) {
				TKatakanaIPTC::$form = $form;
				$block = $dataset(1, 90, "\x1B)I") . $dataset(2, 120, 'x');
				$iptc = TKatakanaIPTC::parse($block);
				$iptc[TIPTCTags::Headline] = "Edited \u{FF76}\u{FF80}";
				$written[] = $iptc->toBinary(null, false);
			}
		} finally {
			TKatakanaIPTC::$form = 'eight';
		}
		$unicode = $dataset(1, 90, "\x1B%G") . $dataset(2, 120, 'x') . $dataset(2, 105, "Edited \u{FF76}\u{FF80}");
		self::assertSame([$dataset(1, 90, "\x1B)I") . $dataset(2, 120, 'x') . $dataset(2, 105, "Edited \xB6\xC0"), $unicode, $unicode, $unicode], $written);
	}

	public function testTextInTheRegisteredPartsOfIso8859IsReadAsThatText()
	{
		TestExtensions::requireIconv();
		// ESC - L is ISO 8859-5 and ESC - M is ISO 8859-9 in the ISO-IR register; named by
		// no designation, the text was read as Latin-1, and written back so after an edit.
		$dataset = static fn (int $record, int $tag, string $value): string => "\x1C" . chr($record) . chr($tag) . pack('n', strlen($value)) . $value;
		$cyrillic = $this->parsed($dataset(1, 90, "\x1B-L") . $dataset(2, 90, "\xBC\xDE\xE1\xDA\xD2\xD0"));
		$turkish = $this->parsed($dataset(1, 90, "\x1B-M") . $dataset(2, 90, "\xDDstanbul \xF0\xFD\xFE"));
		self::assertSame(['Москва', 'İstanbul ğış'], [$cyrillic[TIPTCTags::City], $turkish[TIPTCTags::City]]);
		$cyrillic[TIPTCTags::Headline] = 'Новости';
		$read = $this->parsed($cyrillic->toBinary(null, false));
		self::assertSame(['ISO-8859-5', 'Москва', 'Новости'], [$read[TIPTCTags::CodedCharacterSet], $read[TIPTCTags::City], $read[TIPTCTags::Headline]]);
		self::assertStringContainsString("\x1C\x01\x5A\x00\x03\x1B-L", $cyrillic->toBinary(null, false));
	}

	public function testARecordOfAVendorsOwnIsKeptAmongTheOthers()
	{
		// FotoStation writes a record 240 beside the application record.  Read as no
		// record set at all, the block was dropped by the first write: by-line with it.
		$dataset = static fn (int $record, int $tag, string $value): string => "\x1C" . chr($record) . chr($tag) . pack('n', strlen($value)) . $value;
		$block = $dataset(2, 80, 'Photographer') . $dataset(240, 10, 'station');
		$iptc = TIPTC::parse($block);
		self::assertNotFalse($iptc);
		self::assertSame(['Photographer'], $iptc[TIPTCTags::ByLine]);
		self::assertSame([$dataset(240, 10, 'station')], $iptc->getUnknownDatasets());
		self::assertSame($block, $iptc->toBinary(null, false));
		$iptc[TIPTCTags::City] = 'Oslo';
		self::assertSame($dataset(2, 80, 'Photographer') . $dataset(240, 10, 'station') . $dataset(2, 90, 'Oslo'), $iptc->toBinary('UTF-8', false));
	}

	public function testTextLongerThanItsDatasetAllowsIsHeldAsReadUntilTheSetIsAskedToConform()
	{
		$dataset = static fn (int $tag, string $value): string => "\x1C\x02" . chr($tag) . pack('n', strlen($value)) . $value;
		$caption = str_repeat('c', 3000);
		$block = $dataset(120, $caption) . $dataset(25, str_repeat('k', 100)) . $dataset(25, 'short') . $dataset(80, str_repeat('b', 60));
		$iptc = TIPTC::parse($block);

		// Editing something else used to cut each of them to its bound.
		$iptc[TIPTCTags::City] = 'Oslo';
		self::assertSame($caption, $iptc[TIPTCTags::CaptionAbstract]);
		self::assertSame($block . $dataset(90, 'Oslo'), $iptc->toBinary('UTF-8', false));

		// Reported, and cut when that is asked for -- a repeated dataset value by value.
		$found = $iptc->validate(TConformanceCategory::Type);
		self::assertSame([TIPTCTags::CaptionAbstract, TIPTCTags::Keywords, TIPTCTags::ByLine], array_keys($found));
		self::assertSame(3, $iptc->conform(TConformanceCategory::Type));
		self::assertSame(2000, strlen($iptc[TIPTCTags::CaptionAbstract]));
		self::assertSame([str_repeat('k', 64), 'short'], $iptc[TIPTCTags::Keywords]);
		self::assertSame([str_repeat('b', 32)], $iptc[TIPTCTags::ByLine]);
		self::assertSame([], $iptc->validate(TConformanceCategory::Type));

		// A value the caller sets is fitted as it is taken.
		$iptc[TIPTCTags::CaptionAbstract] = $caption;
		self::assertSame(2000, strlen($iptc[TIPTCTags::CaptionAbstract]));
	}

	public function testTextThatIsNotInTheCharacterSetItsBlockDeclaresIsNotLost()
	{
		$dataset = static fn (int $record, int $tag, string $value): string => "\x1C" . chr($record) . chr($tag) . pack('n', strlen($value)) . $value;
		// Declared UTF-8, written as Windows-1252: such a by-line was written empty by the
		// first edit of anything else, and by a scrub of another category.
		$block = $dataset(1, 90, "\x1B%G") . $dataset(2, 80, "Jos\xE9") . $dataset(2, 120, 'caption') . $dataset(2, 90, 'Oslo');
		$iptc = TIPTC::parse($block);
		self::assertSame(['José'], $iptc[TIPTCTags::ByLine]);
		self::assertSame($block, $iptc->toBinary(null, false), 'unchanged, it is written back as read');
		self::assertSame(1, $iptc->clearPrivateData(TPrivacyCategory::Location));
		self::assertSame($dataset(1, 90, "\x1B%G") . $dataset(2, 80, "Jos\xC3\xA9") . $dataset(2, 120, 'caption'), $iptc->toBinary(null, false));

		// Bytes a caller sets that are not UTF-8 are read the same way, and not emptied.
		$iptc = new TIPTC();
		$iptc[TIPTCTags::Headline] = "gr\xFC\xDF";
		self::assertSame('grüß', $iptc[TIPTCTags::Headline]);
	}

	public function testADesignationThisLibraryCannotNameIsReplacedWhereTheTextIsWrittenAsUtf8()
	{
		TestExtensions::requireIconv();
		$dataset = static fn (int $record, int $tag, string $value): string => "\x1C" . chr($record) . chr($tag) . pack('n', strlen($value)) . $value;
		$unnamed = $dataset(1, 90, "\x1B(~");
		$block = $unnamed . $dataset(2, 120, "caf\xE9");
		$iptc = TIPTC::parse($block);
		self::assertSame('café', $iptc[TIPTCTags::CaptionAbstract]);
		self::assertSame($block, $iptc->toBinary(null, false), 'unchanged, it is written back as read');

		// Edited, the text is written as UTF-8: under the designation it was read with it
		// would be said to be in a set it is no longer in.
		$iptc[TIPTCTags::City] = 'Oslo';
		self::assertSame(
			$dataset(1, 90, "\x1B%G") . $dataset(2, 120, "caf\xC3\xA9") . $dataset(2, 90, 'Oslo'),
			$iptc->toBinary(null, false),
		);
		// A caller that names a character set has chosen, and the designation is left.
		self::assertSame($unnamed . $dataset(2, 120, "caf\xE9") . $dataset(2, 90, 'Oslo'), $iptc->toBinary('ISO-8859-1', false));

		// Over plain text there is nothing a designation could be wrong about.
		$plain = $unnamed . $dataset(2, 120, 'plain');
		$iptc = TIPTC::parse($plain);
		$iptc[TIPTCTags::City] = 'Oslo';
		self::assertSame($plain . $dataset(2, 90, 'Oslo'), $iptc->toBinary(null, false));
	}

	public function testUnknownTagKeysAreRefused()
	{
		self::assertNull($this->obj['NotATag']);
		self::assertFalse($this->obj->contains('NotATag'));
		self::assertNull($this->obj->remove('NotATag'));
		self::assertEquals('', TIPTC::tagBinary('9#099', 'value'));

		self::expectException(TInvalidDataValueException::class);
		$this->obj['NotATag'] = 'value';
	}

	public function testAValueTheDatasetCannotBeWrittenWithIsRefusedWhenItIsSet()
	{
		// Each was taken, and was a warning, a value dropped at the write, an error of
		// PHP's own there, or a number written as another.  Refused, the set is as it was.
		$iptc = new TIPTC();
		$iptc[TIPTCTags::Headline] = 'kept';
		$iptc[TIPTCTags::MaxSubfileSize] = 7;
		$refused = [];
		foreach ([
			['2#250', 'text'], [TIPTCTags::Headline, ['a', 'b']], [TIPTCTags::Keywords, [['a']]], [TIPTCTags::Headline, null],
			[TIPTCTags::Headline, new \stdClass()], [TIPTCTags::MaxSubfileSize, 5000000000], [TIPTCTags::MaxSubfileSize, -1],
			[TIPTCTags::MaxSubfileSize, 1.5], [TIPTCTags::MaxSubfileSize, '12abc'], [TIPTCTags::MaxSubfileSize, true], [TIPTCTags::ExifCameraInfo, null],
		] as [$key, $value]) {
			try {
				$iptc[$key] = $value;
			} catch (TInvalidDataValueException) {
				$refused[] = $key;
			}
		}
		self::assertCount(11, $refused);
		self::assertSame([TIPTCTags::CodedCharacterSet => 'UTF-8', TIPTCTags::Headline => 'kept', TIPTCTags::MaxSubfileSize => 7], $iptc->toArray());

		// What can be written is taken: a list's values in order, a number in any form
		// that is a whole one, and text that stands for itself.
		$iptc[TIPTCTags::Keywords] = [3 => 'b', 1 => 'a'];
		$iptc[TIPTCTags::MaxSubfileSize] = ' +4294967295 ';
		$iptc[TIPTCTags::ObjectPreviewFileVersion] = 2.0;
		$iptc[TIPTCTags::Headline] = new class () {
			public function __toString(): string
			{
				return 'stands';
			}
		};
		$iptc[TIPTCTags::ExifCameraInfo] = new class () {
			public function __toString(): string
			{
				return 'II';
			}
		};
		$read = $this->parsed($iptc->toBinary(null, false));
		self::assertSame([['b', 'a'], 4294967295, 2, 'stands', 'II'], [$read[TIPTCTags::Keywords], $read[TIPTCTags::MaxSubfileSize], $read[TIPTCTags::ObjectPreviewFileVersion], $read[TIPTCTags::Headline], rtrim((string) $read[TIPTCTags::ExifCameraInfo])]);
	}

	public function testUnboundedDatasetIsStoredVerbatim()
	{
		// ColorCalibrationMatrix declares no size bounds, so nothing is padded or trimmed.
		$this->obj[TIPTCTags::ColorCalibrationMatrix] = "\x01\x02\x03";
		self::assertSame("\x01\x02\x03", $this->obj[TIPTCTags::ColorCalibrationMatrix]);
	}

	public function testEveryDatasetIsOneOfTheThreeThingsAScrubKnows()
	{
		// A dataset gives the record set its form or describes the picture, and is kept;
		// or identifies someone or something, and is removed by its category; or is one
		// this class can say nothing of, reported and removed when that is asked for.
		$private = array_merge(...array_values(TOpenIPTC::PrivacyDatasets));
		$lists = ['private' => $private, 'kept' => TOpenIPTC::KeptDatasets, 'unvouched' => TOpenIPTC::UnvouchedDatasets];
		foreach ($lists as $name => $list) {
			self::assertSame($list, array_values(array_unique($list)), "$name: each dataset once");
		}
		self::assertSame([], array_intersect($private, TOpenIPTC::KeptDatasets));
		self::assertSame([], array_intersect($private, TOpenIPTC::UnvouchedDatasets));
		self::assertSame([], array_intersect(TOpenIPTC::KeptDatasets, TOpenIPTC::UnvouchedDatasets));
		$named = array_filter((new \ReflectionClass(TIPTCTags::class))->getConstants(), static fn ($value): bool => is_string($value) && preg_match('/^\d#\d{3}$/', $value) === 1);
		$listed = array_merge(...array_values($lists));
		sort($named);
		sort($listed);
		self::assertSame(array_values($named), $listed, 'every dataset this library names is in one list');

		$iptc = new TIPTC('');
		$iptc[TIPTCTags::ServiceIdentifier] = 'ACME';
		$iptc[TIPTCTags::Urgency] = '5';
		$iptc[TIPTCTags::Prefs] = '0:0:0:000001';
		$iptc[TIPTCTags::CatalogSets] = 'a catalog';
		$iptc[TIPTCTags::IPTCPictureNumber] = '0123456789012345';
		self::assertSame(['datasets of unknown purpose' => '1 of them (' . TIPTCTags::Prefs . '): an application\'s own, or the object the record set carries'], $iptc->getUnreadData());
		self::assertSame([], $iptc->getUnreadData(TPrivacyCategory::UnreadCarrier));

		$scrub = static function (int $flag) use ($iptc): array {
			$copy = clone $iptc;
			return [$copy->clearPrivateData($flag), array_values(array_filter(
				[TIPTCTags::Urgency, TIPTCTags::Prefs, TIPTCTags::CatalogSets, TIPTCTags::IPTCPictureNumber],
				static fn (string $dataset): bool => $copy->contains($dataset),
			)), $copy[TIPTCTags::ServiceIdentifier]];
		};
		self::assertSame([1, [TIPTCTags::Urgency, TIPTCTags::CatalogSets, TIPTCTags::IPTCPictureNumber], 'ACME'], $scrub(TPrivacyCategory::UnknownBlock));
		self::assertSame([1, [TIPTCTags::Urgency, TIPTCTags::Prefs, TIPTCTags::IPTCPictureNumber], 'ACME'], $scrub(TPrivacyCategory::Description));
		self::assertSame([1, [TIPTCTags::Urgency, TIPTCTags::Prefs, TIPTCTags::CatalogSets], 'ACME'], $scrub(TPrivacyCategory::SerialNumber));
		self::assertSame([1, [TIPTCTags::Urgency, TIPTCTags::Prefs, TIPTCTags::CatalogSets, TIPTCTags::IPTCPictureNumber], TIPTC::ScrubbedServiceIdentifier], $scrub(TPrivacyCategory::Author));
		self::assertSame([4, [TIPTCTags::Urgency], TIPTC::ScrubbedServiceIdentifier], $scrub(TPrivacyCategory::All));
	}

	public function testClearPrivateDataRederivesAnInconsistentEnvelopeNumber()
	{
		$iptc = new TIPTC('');
		$iptc[TIPTCTags::ServiceIdentifier] = 'ACME';
		$iptc[TIPTCTags::DateSent] = '20260717';
		$iptc[TIPTCTags::EnvelopeNumber] = '12345678';   // not derived from the pair above
		$iptc[TIPTCTags::City] = 'Oslo';

		// The city goes, the envelope date and the name of the sender are replaced, and the
		// envelope number that no longer matches them is re-derived from what replaced them.
		self::assertEquals(4, $iptc->clearPrivateData());
		self::assertEquals(TIPTC::ScrubbedServiceIdentifier, $iptc[TIPTCTags::ServiceIdentifier]);
		self::assertFalse($iptc->contains(TIPTCTags::City));
		self::assertEquals(TIPTC::ScrubbedDate, $iptc[TIPTCTags::DateSent]);
		self::assertEquals(
			TIPTC::computeEnvelopeNumber(TIPTC::ScrubbedServiceIdentifier, TIPTC::ScrubbedDate),
			$iptc[TIPTCTags::EnvelopeNumber],
		);

		// A second scrub has nothing left to do.
		self::assertEquals(0, $iptc->clearPrivateData());
	}

	public function testRasterizedCaptionImageGuards()
	{
		self::assertNull($this->obj->getRasterizedCaptionImage());

		// A non-string value skips the dataset's size fixing, so the payload is not the
		// mandated 460x128 bitmap and the caption is reported as malformed.
		$this->obj[TIPTCTags::RasterizedCaption] = 12345;
		self::assertFalse($this->obj->getRasterizedCaptionImage());
	}

	/**
	 * Runs a callable with a stand-in graphics library registered for the GD mode.
	 * @param IImageGraphicsLibrary $library The stand-in library.
	 * @param callable $callback The code to run.
	 */
	private function withGraphicsLibrary(IImageGraphicsLibrary $library, callable $callback): void
	{
		$property = new ReflectionProperty(TImageGraphics::class, '_libraries');
		$saved = $property->getValue();
		$property->setValue(null, [TImageGraphics::GdLibraryClass => $library] + $saved);
		try {
			$callback();
		} finally {
			$property->setValue(null, $saved);
		}
	}

	public function testSetRasterizedCaptionImageReportsGraphicsFailures()
	{
		$source = imagecreatetruecolor(46, 13);

		$noResample = $this->createMock(IImageGraphicsLibrary::class);
		$noResample->method('resampled')->willReturn(false);
		$this->withGraphicsLibrary($noResample, function () use ($source) {
			self::assertFalse($this->obj->setRasterizedCaptionImage($source));
		});
		self::assertFalse($this->obj->contains(TIPTCTags::RasterizedCaption));

		$noMono = $this->createMock(IImageGraphicsLibrary::class);
		$noMono->method('resampled')->willReturn(imagecreatetruecolor(460, 128));
		$noMono->method('monoPixels')->willReturn(false);
		$this->withGraphicsLibrary($noMono, function () use ($source) {
			self::assertFalse($this->obj->setRasterizedCaptionImage($source));
		});
		self::assertFalse($this->obj->contains(TIPTCTags::RasterizedCaption));

	}

	public function testReadFromANonSeekableStream()
	{
		// A stream that cannot be seeked has no position to remember and no position to
		// restore: the window has to start where the stream already is.  The stub throws
		// from both tell() and seek(), so the read only succeeds if neither is called.
		$payload = TIPTC::tagBinary(TIPTCTags::ObjectName, 'Streamed Title')
			. TIPTC::tagBinary(TIPTCTags::City, 'Bergen');
		$block = new TIPTCNonSeekableStream($payload);

		self::assertTrue($this->obj->read($block));
		self::assertSame('Streamed Title', $this->obj[TIPTCTags::ObjectName]);
		self::assertSame('Bergen', $this->obj[TIPTCTags::City]);
		// The block variable is replaced by the bytes the window yielded.
		self::assertSame($payload, $block);
	}

	public function testShortValuesArePaddedToTheirDatasetMinimum()
	{
		// A numeric left-zero dataset is padded on the left with '0' ...
		$this->obj['ActionAdvised'] = '5';
		self::assertSame('05', $this->obj['ActionAdvised']);
		$this->obj['AudioDuration'] = '120';
		self::assertSame('000120', $this->obj['AudioDuration']);

		// ... while every other dataset is padded on the right with spaces.
		$this->obj['LanguageIdentifier'] = 'e';
		self::assertSame('e ', $this->obj['LanguageIdentifier']);
		$this->obj['ObjectTypeReference'] = '1';
		self::assertSame('1  ', $this->obj['ObjectTypeReference']);
		// The same holds for an undefined-type dataset, which is not character filtered.
		$this->obj['RasterizedCaption'] = "\x01\x02";
		self::assertSame(str_pad("\x01\x02", 7360, ' '), $this->obj['RasterizedCaption']);
	}

	public function testAnUnparsableDateBecomesTheCurrentDate()
	{
		// Neither an IPTC date nor anything strtotime() understands: the dataset falls
		// back to today rather than storing the text.
		$began = date('Ymd');
		$this->obj['DateCreated'] = 'not a date at all';
		self::assertSame($this->stampedDay($began, $this->obj['DateCreated']), $this->obj['DateCreated']);

		// A date it does understand is converted, not replaced.
		$this->obj['ReleaseDate'] = '17 July 2026';
		self::assertSame('20260717', $this->obj['ReleaseDate']);
	}

	public function testReadFromAStreamAtAnExplicitOffset()
	{
		// [source, length, offset] against a seekable stream: the window must start at the
		// offset given, not at wherever the stream happens to sit, and the surrounding
		// parse position must be restored afterwards.
		$iptc = new TIPTC();
		$iptc[TIPTCTags::ByLine] = ['Jane Doe'];
		$iptc[TIPTCTags::City] = 'Bergen';
		$block = $iptc->toBinary(false);

		$lead = str_repeat("\xEE", 37);
		$stream = TStream::fromString($lead . $block . str_repeat("\xDD", 11));
		$stream->seek(5);   // the surrounding parse sits somewhere else entirely

		$read = new TIPTC();
		$source = [$stream, strlen($block), strlen($lead)];
		self::assertTrue($read->read($source));
		self::assertSame(['Jane Doe'], $read[TIPTCTags::ByLine]);
		self::assertSame('Bergen', $read[TIPTCTags::City]);
		self::assertSame(5, $stream->tell(), 'the surrounding position is restored');

		// Without the offset the window would start at the stream position, which is not
		// an IIM block at all -- so the explicit offset is what made the read succeed.
		$stream->seek(5);
		$noOffset = new TIPTC();
		$plain = [$stream, strlen($block), null];
		self::assertFalse($noOffset->read($plain));
	}

	public function testAnUnrecognizedCharsetDesignationSurvivesARewrite()
	{
		// 1:90 names the charset as an ISO 2022 escape sequence.  One this library has no
		// name for is kept as it was read, so the file can still be written, and the text
		// after it stays in the fallback charset; an empty one is the same case.
		$dataset = fn (int $record, int $id, string $value): string => "\x1C" . chr($record) . chr($id) . pack('n', strlen($value)) . $value;
		foreach (["\x1B%5", ''] as $escape) {
			$block = $dataset(1, 90, $escape) . $dataset(2, 120, 'Caption');
			$iptc = TIPTC::parse($block, 'ASCII');
			self::assertInstanceOf(TIPTC::class, $iptc);
			self::assertSame($escape, $iptc[TIPTCTags::CodedCharacterSet]);
			self::assertSame('Caption', $iptc[TIPTCTags::CaptionAbstract]);

			$written = $iptc->toBinary('ASCII', false);
			self::assertStringContainsString($dataset(1, 90, $escape), $written);
			self::assertStringContainsString($dataset(2, 120, 'Caption'), $written);
			$round = TIPTC::parse($written, 'ASCII');
			self::assertSame($escape, $round[TIPTCTags::CodedCharacterSet]);
		}

		// A designation it does know still reads as the charset's name.
		$block = $dataset(1, 90, "\x1B%G") . $dataset(2, 120, 'Caption');
		self::assertSame('UTF-8', TIPTC::parse($block)[TIPTCTags::CodedCharacterSet]);
	}

	public function testANumericDatasetShorterThanItsTypeReadsAsASmallNumber()
	{
		// The record version is a two-byte number; one byte, or none, is the number those
		// bytes spell rather than a read past the end of the value.
		set_error_handler(static function (int $no, string $message): never {
			throw new \ErrorException($message, 0, $no);
		});
		try {
			$one = "\x1C\x02\x00\x00\x01\x04";
			self::assertSame(4, TIPTC::parse($one)[TIPTCTags::ApplicationRecordVersion]);
			$none = "\x1C\x02\x00\x00\x00";
			self::assertSame(0, TIPTC::parse($none)[TIPTCTags::ApplicationRecordVersion]);
			$whole = "\x1C\x02\x00\x00\x02\x01\x02";
			self::assertSame(258, TIPTC::parse($whole)[TIPTCTags::ApplicationRecordVersion]);
		} finally {
			restore_error_handler();
		}
	}

	public function testWithoutIconvTextPassesThroughUnconverted()
	{
		TestExtensions::requireIconv();
		// ext-iconv is only suggested.  Without it nothing can be converted, so text is
		// read and written as the bytes it is, which is what a failed conversion leaves.
		// The block names ISO 8859-1 and holds UTF-8, so a conversion shows as mojibake.
		$text = 'Café';
		$block = "\x1C\x01\x5A\x00\x03\x1B\x2E\x41" . "\x1C\x02\x78" . pack('n', strlen($text)) . $text;

		$converted = new TIPTC();
		self::assertTrue($converted->read($block));
		self::assertSame('ISO-8859-1', $converted[TIPTCTags::CodedCharacterSet]);
		self::assertSame('CafÃ©', $converted[TIPTCTags::CaptionAbstract]);

		$bare = new TIPTCWithoutIconv();
		self::assertTrue($bare->read($block));
		self::assertSame($text, $bare[TIPTCTags::CaptionAbstract]);

		// Writing: the stock class encodes the caption into the named charset, the bare
		// one writes the UTF-8 it was given.
		foreach ([[new TIPTC(), "Caf\xE9"], [new TIPTCWithoutIconv(), $text]] as [$iptc, $bytes]) {
			$iptc[TIPTCTags::CodedCharacterSet] = 'ISO-8859-1';
			$iptc[TIPTCTags::CaptionAbstract] = $text;
			self::assertStringContainsString("\x1C\x02\x78" . pack('n', strlen($bytes)) . $bytes, $iptc->toBinary(false), get_class($iptc));
		}
	}

	public function testANumericDatasetHoldingTextIsWrittenBackAsItWasRead()
	{
		// A file format, a preview format and a colour representation are two-byte
		// numbers; a writer that put text there had it cut to two bytes by the first edit
		// of anything else, and by a scrub of another category.
		$dataset = static fn (int $record, int $tag, string $value): string => "\x1C" . chr($record) . chr($tag) . pack('n', strlen($value)) . $value;
		$block = $dataset(1, 20, 'format-as-text') . $dataset(2, 80, 'byline') . $dataset(2, 200, 'preview-as-text') . $dataset(3, 60, "\x00\x01\x02");
		$iptc = TIPTC::parse($block);
		self::assertSame(0x666F, $iptc[TIPTCTags::FileFormat], 'the number its first bytes spell');
		self::assertSame(1, $iptc->clearPrivateData(TPrivacyCategory::Author));
		self::assertSame($dataset(1, 20, 'format-as-text') . $dataset(2, 200, 'preview-as-text') . $dataset(3, 60, "\x00\x01\x02"), $iptc->toBinary(null, false));
		// Copied into another set, they are still the bytes they were read as.
		$copy = new TIPTC('');
		self::assertTrue($copy->setIPTC($iptc));
		self::assertStringContainsString($dataset(1, 20, 'format-as-text'), $copy->toBinary(null, false));
		self::assertStringContainsString($dataset(2, 200, 'preview-as-text'), $copy->toBinary(null, false));

		// A kept one is what a scrub of unknown blocks takes, and a value set is a number.
		self::assertSame(['datasets holding more than they are defined to' => '2 of them (1#020, 3#060): kept for the picture, and holding text past their length or their characters, or bytes that are not what the dataset is'], $iptc->getUnreadData());
		$iptc[TIPTCTags::ObjectPreviewFileFormat] = 1;
		self::assertSame(2, $iptc->clearPrivateData(TPrivacyCategory::UnknownBlock));
		self::assertSame($dataset(2, 200, "\x00\x01"), $iptc->toBinary(null, false));
		self::assertSame(0, $iptc->clearPrivateData(TPrivacyCategory::UnknownBlock));
	}

	public function testTheSizesOfTheObjectDataAreNumbersOfUpToFourOctets()
	{
		// IIM gives the sizes of records 7 and 9 up to four octets, and ExifTool writes
		// four: read as two-byte numbers, an edit cut 70000 to 1, and a scrub of unknown
		// blocks took them as numbers stored in the wrong size.
		$dataset = static fn (int $record, int $tag, string $value): string => "\x1C" . chr($record) . chr($tag) . pack('n', strlen($value)) . $value;
		$sizes = $dataset(7, 20, pack('N', 70000)) . $dataset(7, 90, "\x01\x86\xA0") . $dataset(7, 95, "\x10") . $dataset(9, 10, pack('N', 123456));
		$block = $dataset(2, 80, 'byline') . $sizes;
		$iptc = TIPTC::parse($block);
		self::assertSame([70000, 100000, 16, 123456], [$iptc[TIPTCTags::MaxSubfileSize], $iptc[TIPTCTags::ObjectSizeAnnounced], $iptc[TIPTCTags::MaximumObjectSize], $iptc[TIPTCTags::ConfirmedObjectSize]]);
		self::assertSame([], $iptc->getUnreadData());
		self::assertSame(0, $iptc->clearPrivateData(TPrivacyCategory::UnknownBlock));
		$iptc[TIPTCTags::Keywords] = ['kw'];
		$block = $iptc->toBinary(null, false);
		$written = TIPTC::parse($block);
		self::assertSame([70000, 100000, 16, 123456], [$written[TIPTCTags::MaxSubfileSize], $written[TIPTCTags::ObjectSizeAnnounced], $written[TIPTCTags::MaximumObjectSize], $written[TIPTCTags::ConfirmedObjectSize]]);
		self::assertStringContainsString($dataset(7, 95, "\x00\x00\x00\x10"), $iptc->toBinary(null, false), 'written in four');

		// Nothing, or more than four, is no size.
		$block = $dataset(7, 20, '') . $dataset(9, 10, 'SECRET-text');
		$iptc = TIPTC::parse($block);
		self::assertSame(2, $iptc->clearPrivateData(TPrivacyCategory::UnknownBlock));
		self::assertSame(0, $iptc->getCount());
	}

	public function testADatasetRepeatedThousandsOfTimesIsReadInOnePass()
	{
		// Adding each keyword as it was met used to filter and copy every earlier one again:
		// twenty thousand of them were two hundred million steps, from a block of two
		// hundred kilobytes.  Five thousand show the same here, and are what a run that
		// measures every branch can afford: its cost grows with every call a process makes.
		$block = '';
		for ($i = 0; $i < 5000; $i++) {
			$block .= "\x1C\x02\x19\x00\x05" . sprintf('k%04x', $i);
		}
		$block .= "\x1C\x02\x78\x00\x07caption";

		$iptc = TIPTC::parse($block);

		self::assertCount(5000, $iptc[TIPTCTags::Keywords]);
		self::assertSame('k0000', $iptc[TIPTCTags::Keywords][0]);
		self::assertSame('k1387', $iptc[TIPTCTags::Keywords][4999], 'in the order they were stored');
		self::assertSame('caption', $iptc[TIPTCTags::CaptionAbstract]);
	}

	public function testASetReadFromBytesIsWrittenBackWithoutAnEnvelope()
	{
		// Most files carry no envelope record.  Stamping one on a rewrite added today's date
		// and a number derived from it to a file nobody had edited.
		$block = "\x1C\x02\x50\x00\x06Author" . "\x1C\x02\x78\x00\x07caption";
		$iptc = TIPTC::parse($block);

		self::assertSame(bin2hex($block), bin2hex($iptc->toBinary(false)));
		$iptc[TIPTCTags::CaptionAbstract] = 'edited';
		self::assertStringNotContainsString("\x1C\x01", $iptc->toBinary(false), 'an edit stamps nothing either');
		self::assertFalse($iptc->contains(TIPTCTags::DateSent));

		// Completing the set is still there for whoever asks for it...
		$iptc->conform(TConformanceCategory::All);
		self::assertTrue($iptc->contains(TIPTCTags::DateSent));
		self::assertTrue($iptc->contains(TIPTCTags::EnvelopeNumber));

		// ...and a set emptied to be built again is a new one, completed when written.
		$iptc->clear();
		$iptc[TIPTCTags::CaptionAbstract] = 'fresh';
		self::assertStringContainsString("\x1C\x01", $iptc->toBinary(false));
		self::assertTrue($iptc->contains(TIPTCTags::DateSent));
	}

	/**
	 * A block nothing like the one the library would write: datasets out of the order of
	 * their ids, a repeated one split by another, a name longer than its dataset allows, a
	 * record out of place holding a number shorter than its type, and padding after the last.
	 */
	private function blockAsAnotherWriterLeftIt(): string
	{
		return "\x1C\x02\x78\x00\x07caption"
			. "\x1C\x02\x19\x00\x03one"
			. "\x1C\x02\x05\x00\x46" . str_repeat('n', 70)
			. "\x1C\x02\x19\x00\x03two"
			. "\x1C\x01\x00\x00\x01\x04"
			. "\x00\x00";
	}

	public function testASetThatWasOnlyReadIsWrittenBackByteForByte()
	{
		$block = $this->blockAsAnotherWriterLeftIt();
		$iptc = TIPTC::parse($block);

		self::assertSame(bin2hex($block), bin2hex($iptc->toBinary(false)));
		self::assertSame(bin2hex(TPhotoshop8BIM::iptcEncode($block)), bin2hex($iptc->toBinary(true)));

		// Reading it changes nothing, and it reads in the order the file had.
		self::assertSame(['one', 'two'], $iptc[TIPTCTags::Keywords]);
		self::assertSame(str_repeat('n', 70), $iptc[TIPTCTags::ObjectName], 'longer than its dataset allows, and held as it was read');
		self::assertSame(4, $iptc[TIPTCTags::EnvelopeRecordVersion]);
		$order = [TIPTCTags::CaptionAbstract, TIPTCTags::Keywords, TIPTCTags::ObjectName, TIPTCTags::EnvelopeRecordVersion];
		self::assertSame($order, array_keys($iptc->toArray()));
		self::assertSame($order, array_keys(iterator_to_array($iptc)));
		self::assertSame($order, $iptc->getKeys());

		// Nor does setting what is already there, removing what is not, or a scrub that
		// finds nothing of its category.
		$iptc[TIPTCTags::CaptionAbstract] = 'caption';
		unset($iptc[TIPTCTags::City]);
		self::assertSame(0, $iptc->clearPrivateData(TPrivacyCategory::Location));
		self::assertSame(bin2hex($block), bin2hex($iptc->toBinary(false)));
	}

	public function testAnEditedSetKeepsTheOrderItWasReadIn()
	{
		$block = $this->blockAsAnotherWriterLeftIt();
		// The name is longer than its dataset allows: an edit of something else leaves it so.
		$name = "\x1C\x02\x05\x00\x46" . str_repeat('n', 70);
		// The version is a number stored in fewer bytes than its type has: written as read.
		$version = "\x1C\x01\x00\x00\x01\x04";

		// A changed value is written where the old one stood; what was read is now written
		// from its values, a repeated dataset's together where the first of them was.
		$iptc = TIPTC::parse($block);
		$iptc[TIPTCTags::CaptionAbstract] = 'edited';
		self::assertSame(
			bin2hex("\x1C\x02\x78\x00\x06edited" . "\x1C\x02\x19\x00\x03one" . "\x1C\x02\x19\x00\x03two" . $name . $version),
			bin2hex($iptc->toBinary(false)),
		);

		// A removed dataset leaves the others where they were.
		$iptc = TIPTC::parse($block);
		unset($iptc[TIPTCTags::Keywords]);
		self::assertSame(bin2hex("\x1C\x02\x78\x00\x07caption" . $name . $version), bin2hex($iptc->toBinary(false)));

		// So does one a scrub removes.
		$iptc = TIPTC::parse($block);
		self::assertSame(3, $iptc->clearPrivateData(TPrivacyCategory::Description));
		self::assertSame(bin2hex($version), bin2hex($iptc->toBinary(false)));
	}

	public function testADatasetAddedToASetThatWasReadGoesAheadOfTheNextRecord()
	{
		$block = "\x1C\x02\x78\x00\x07caption" . "\x1C\x02\x19\x00\x03one" . "\x1C\x03\x0A\x00\x10" . str_repeat('p', 16);
		$iptc = TIPTC::parse($block);

		// Among its own record's datasets it is the last; a record the file has none of
		// goes ahead of the first later one, or at the end when there is none.
		$iptc[TIPTCTags::City] = 'London';
		$iptc[TIPTCTags::ServiceIdentifier] = 'svc';
		$iptc[TIPTCTags::IPTCImageWidth] = 640;
		self::assertSame(
			[TIPTCTags::ServiceIdentifier, TIPTCTags::CaptionAbstract, TIPTCTags::Keywords, TIPTCTags::City, TIPTCTags::IPTCPictureNumber, TIPTCTags::IPTCImageWidth],
			array_keys($iptc->toArray()),
		);
		self::assertSame(
			bin2hex("\x1C\x01\x1E\x00\x03svc" . "\x1C\x02\x78\x00\x07caption" . "\x1C\x02\x19\x00\x03one" . "\x1C\x02\x5A\x00\x06London" . "\x1C\x03\x0A\x00\x10" . str_repeat('p', 16) . "\x1C\x03\x14\x00\x02\x02\x80"),
			bin2hex($iptc->toBinary(false)),
		);

		// What it was written as is what it reads back as, byte for byte.
		$written = $iptc->toBinary(false);
		self::assertSame(bin2hex($written), bin2hex(TIPTC::parse($written)->toBinary(false)));
	}

	public function testASetEmptiedToBeBuiltAgainIsWrittenAsANewOne()
	{
		// Even one that held nothing but padding: what it was read from is not written back
		// once it has been cleared.
		$block = '';
		$iptc = TIPTC::parse($block);
		self::assertSame('', $iptc->toBinary(false));
		$iptc->clear();
		self::assertStringContainsString("\x1C\x01", $iptc->toBinary(false));

		$block = $this->blockAsAnotherWriterLeftIt();
		$iptc = TIPTC::parse($block);
		$iptc->clear();
		$iptc[TIPTCTags::Keywords] = ['b', 'a'];
		$iptc[TIPTCTags::ObjectName] = 'name';
		$keys = array_keys($iptc->toArray());
		self::assertSame([TIPTCTags::ObjectName, TIPTCTags::Keywords], $keys, 'a set built from nothing is in the order of its tag ids');
		self::assertStringContainsString("\x1C\x01", $iptc->toBinary(false));
	}

	public function testClearLeavesNoDatasetBehindAndASecondReadIsTheFirst()
	{
		// An envelope number ahead of the sender and the date was made again from them by
		// each removal, and stayed: cleared, the set still held it, and a set read into
		// one that held a set before held the first one's number beside its own datasets.
		$dataset = static fn (int $record, int $tag, string $value): string => "\x1C" . chr($record) . chr($tag) . pack('n', strlen($value)) . $value;
		$block = $dataset(1, 40, '97283513') . $dataset(1, 30, 'ACME') . $dataset(1, 70, '20200101') . $dataset(2, 5, 'Title A');
		$iptc = $this->parsed($block);
		$iptc->clear();
		self::assertSame([], $iptc->toArray());
		$second = $dataset(2, 5, 'Title B');
		$iptc = $this->parsed($block);
		$iptc->read($second);
		self::assertSame([TIPTCTags::ObjectName => 'Title B'], $iptc->toArray());
		self::assertSame([], $iptc->getUnreadData());
	}

	public function testADeclaredSizeBelowNothingReadsAsAnEmptySet()
	{
		$source = ["\x1C\x02\x78\x00\x07caption", -5];
		$iptc = new TIPTC();
		self::assertTrue($iptc->read($source));
		self::assertCount(0, $iptc);
		self::assertSame('', $iptc->toBinary(false));
	}

	public function testABlockOfMoreDatasetsThanThePartCeilingAllowsReadsAsAbsent()
	{
		$datasets = fn (int $n) => str_repeat("\x1C\x02\x19\x00\x00", $n);
		TImageFile::setMaxParts(8);
		try {
			$eight = $datasets(8);
			self::assertCount(8, TIPTC::parse($eight)[TIPTCTags::Keywords]);
			$twelve = $datasets(12);
			self::assertFalse(TIPTC::parse($twelve));
		} finally {
			TImageFile::setMaxParts(null);
		}
	}

	public function testTextThatGrowsAsItIsReadIsPaidForOutOfTheBudget()
	{
		TestExtensions::requireIconv();
		// A caption of Latin-1 is as long again as the UTF-8 it is held as, and is held,
		// encoded and read back again in that length by a write: a file within every
		// ceiling ended an edit in a fatal memory error.  What it grows by is paid for
		// beside the bytes of the block, and a set that has no room reads as absent.
		$caption = static fn (int $length): string => "\x1C\x02\x5A\x00\x04Oslo\x1C\x02\x78" . pack('n', 0x8004) . pack('N', $length) . str_repeat("\xE9", $length);
		$fits = $caption(100000);
		$over = $caption(120000);
		try {
			TImageFile::setMemoryBudget(1 << 20);
			self::assertSame([100000, false], [mb_strlen((string) TIPTC::parse($fits)[TIPTCTags::CaptionAbstract]), TIPTC::parse($over)]);
			$segment = static fn (string $part): string => "\xFF\xED" . pack('n', strlen($part) + 16) . TPhotoshopIRB::Signature . $part;
			$jpeg = TJPEG::fromString("\xFF\xD8" . implode('', array_map($segment, str_split('8BIM' . pack('n', 0x0404) . "\0\0" . pack('N', strlen($over)) . $over, 65000))) . "\xFF\xD9");
			self::assertSame([null, ['IPTC resource not read']], [$jpeg->getIPTC(), array_keys($jpeg->getUnreadData())]);
			// Text that does not grow costs nothing more: the same length in UTF-8 is read.
			$utf8 = "\x1C\x01\x5A\x00\x03\x1B%G\x1C\x02\x78" . pack('n', 0x8004) . pack('N', 120000) . str_repeat("\xC3\xA9", 60000);
			self::assertSame(60000, mb_strlen((string) TIPTC::parse($utf8)[TIPTCTags::CaptionAbstract]));
		} finally {
			TImageFile::setMemoryBudget(null);
		}
	}

	public function testTextThatIsNotInItsDeclaredCharsetRaisesNothing()
	{
		// The block names UTF-8 and holds bytes that are not UTF-8; writing asks ASCII for a
		// character it does not have.  Neither conversion can succeed, and neither may
		// raise: the text is left unconverted, as the converter documents.
		TestErrors::throwOnWarnings();
		try {
			$block = "\x1C\x01\x5A\x00\x03\x1B\x25\x47" . "\x1C\x02\x78\x00\x03" . "a\xFFb";
			self::assertInstanceOf(TIPTC::class, TIPTC::parse($block));

			$iptc = new TIPTC();
			$iptc[TIPTCTags::CaptionAbstract] = 'Café';
			self::assertStringContainsString('Caf', $iptc->toBinary('ASCII', false));
		} finally {
			TestErrors::restore();
		}
	}

	public function testTextReadWithNothingToConvertItByIsWrittenAsTheBytesItWasReadIn()
	{
		// Without ext-iconv a Latin-2 caption is held as what its bytes spell in another
		// set.  The first edit of anything else wrote that misreading as UTF-8, under a
		// declaration that says UTF-8: the caption was other characters for good.
		$dataset = static fn (int $record, int $tag, string $value): string => "\x1C" . chr($record) . chr($tag) . pack('n', strlen($value)) . $value;
		$declared = $dataset(1, 90, "\x1B.B") . $dataset(2, 120, "\xA3\xF3d\xBC") . $dataset(2, 80, "\xA9koda") . $dataset(2, 80, 'plain');
		$iptc = TUnconvertingIPTC::parse($declared);
		self::assertSame("\u{A3}\u{F3}d\u{BC}", $iptc[TIPTCTags::CaptionAbstract], 'read as it can be: unconverted');
		$iptc[TIPTCTags::Keywords] = ['kw'];
		self::assertSame($declared . $dataset(2, 25, 'kw'), $iptc->toBinary(null, false));
		// A scrub is an edit like any other.
		$iptc->clearPrivateData(TPrivacyCategory::Author);
		self::assertSame($dataset(1, 90, "\x1B.B") . $dataset(2, 120, "\xA3\xF3d\xBC") . $dataset(2, 25, 'kw'), $iptc->toBinary(null, false));

		// A block that declares nothing is in whatever its writer used, and stays in it:
		// declared UTF-8, its bytes were no longer the text they had been.
		$undeclared = $dataset(2, 120, "\x93quoted\x94") . $dataset(2, 80, "O\x92Brien");
		$iptc = TUnconvertingIPTC::parse($undeclared);
		$iptc[TIPTCTags::Keywords] = ['kw'];
		self::assertSame($undeclared . $dataset(2, 25, 'kw'), $iptc->toBinary(null, false));
		self::assertSame($undeclared . $dataset(2, 25, 'kw'), $iptc->toBinary('ISO-8859-1', false), 'whatever the caller names for the rest');

		// Bytes that happen to be UTF-8 under a declaration that says otherwise are not
		// known to be: they are kept as they are too.
		$either = $dataset(1, 90, "\x1B.B") . $dataset(2, 120, "caf\xC3\xA9");
		$iptc = TUnconvertingIPTC::parse($either);
		self::assertSame('café', $iptc[TIPTCTags::CaptionAbstract]);
		$iptc[TIPTCTags::City] = 'Oslo';
		self::assertSame($either . $dataset(2, 90, 'Oslo'), $iptc->toBinary(null, false));

		// Text that is what it says is no part of this: UTF-8 declared, and plain text.
		$unicode = $dataset(1, 90, "\x1B%G") . $dataset(2, 120, "caf\xC3\xA9");
		$iptc = TUnconvertingIPTC::parse($unicode);
		$iptc[TIPTCTags::ByLine] = ['中村'];
		self::assertSame($unicode . $dataset(2, 80, '中村'), $iptc->toBinary(null, false));

		// Nor is Latin-1, which is read without the extension, each byte the character of
		// its number; nor Windows-1252 but for the bytes the two differ in.  Declared,
		// undeclared, or declared UTF-8 and not UTF-8, such text was converted after all.
		$written = [];
		foreach ([$dataset(1, 90, "\x1B-A"), '', $dataset(1, 90, "\x1B%G")] as $declaration) {
			$block = $declaration . $dataset(2, 120, "caf\xE9");
			$iptc = TUnconvertingIPTC::parse($block);
			$iptc[TIPTCTags::ByLine] = ['中村'];
			$written[] = $iptc->toBinary(null, false);
		}
		self::assertSame(array_fill(0, 3, $unicode . $dataset(2, 80, '中村')), $written);
		// Text that declares nothing where the application says it is in another set is
		// in that set, and not read by reading it as Latin-1.
		$block = $dataset(2, 120, "caf\xE9");
		$iptc = TUnconvertingLatin2IPTC::parse($block);
		$iptc[TIPTCTags::City] = 'Oslo';
		self::assertSame($block . $dataset(2, 90, 'Oslo'), $iptc->toBinary(null, false));
	}

	public function testTextReadUnconvertedIsHeldInAListSortedByItAndNotKeyedByIt()
	{
		// Text is what a file chooses, and texts a file chooses to hash alike made a table
		// keyed by them cost the square of their number to fill: 25,000 keywords took nine
		// seconds.  They are held in a list sorted by the text, and found by halving it.
		$dataset = static fn (int $record, int $tag, string $value): string => "\x1C" . chr($record) . chr($tag) . pack('n', strlen($value)) . $value;
		$block = $dataset(1, 90, "\x1B.B") . $dataset(2, 25, "\xA3c") . $dataset(2, 25, "\xA3a") . $dataset(2, 25, "\xA3b") . $dataset(2, 25, "\xA3a") . $dataset(2, 120, "\xA3a");
		$iptc = TUnconvertingIPTC::parse($block);
		$held = \Closure::bind(fn (): array => $this->_unconverted, $iptc, TIPTC::class)();
		self::assertSame([TIPTCTags::Keywords, TIPTCTags::CaptionAbstract], array_keys($held));
		self::assertSame(["\u{A3}a", "\u{A3}b", "\u{A3}c"], array_column($held[TIPTCTags::Keywords], 0));
		$iptc[TIPTCTags::City] = 'Oslo';
		self::assertSame($block . $dataset(2, 90, 'Oslo'), $iptc->toBinary(null, false), 'each is written back as the bytes it was read in');
	}

	public function testTextOfASetTheIconvCannotConvertFromIsWrittenAsTheBytesItWasReadIn()
	{
		// An iconv that converts Latin-1 need not know every set: the one of macOS has no
		// CSN 369103 and no JIS X 0201.  Text declared in such a set was read by the
		// reading of last resort, and an edit wrote that misreading as UTF-8 under a
		// declaration that said so.
		$dataset = static fn (int $record, int $tag, string $value): string => "\x1C" . chr($record) . chr($tag) . pack('n', strlen($value)) . $value;
		$declared = $dataset(1, 90, "\x1B.B") . $dataset(2, 120, "\xC3\x88es\xC3\xA1") . $dataset(2, 80, "\xA9koda");
		$iptc = TLatin1OnlyIPTC::parse($declared);
		$iptc[TIPTCTags::Keywords] = ['kw'];
		self::assertSame($declared . $dataset(2, 25, 'kw'), $iptc->toBinary(null, false));

		// Text put beside it that the set cannot be shown to hold is refused, and the
		// refusal changes nothing.
		$iptc[TIPTCTags::City] = 'Łódź';
		try {
			$iptc->toBinary(null, false);
			self::fail('a misreading was written as the text');
		} catch (TIOException $e) {
			self::assertStringContainsString('read unconverted', $e->getMessage());
		}
		unset($iptc[TIPTCTags::City]);
		self::assertSame($declared . $dataset(2, 25, 'kw'), $iptc->toBinary(null, false));

		// Latin-1, which it converts, is converted.
		$latin = $dataset(1, 90, "\x1B-A") . $dataset(2, 120, "caf\xE9");
		$iptc = TLatin1OnlyIPTC::parse($latin);
		$iptc[TIPTCTags::ByLine] = ['中村'];
		self::assertSame($dataset(1, 90, "\x1B%G") . $dataset(2, 120, 'café') . $dataset(2, 80, '中村'), $iptc->toBinary(null, false));
	}

	public function testTextTheSetCannotBeShownToHoldIsRefusedBesideTextThatWasNotConverted()
	{
		$dataset = static fn (int $record, int $tag, string $value): string => "\x1C" . chr($record) . chr($tag) . pack('n', strlen($value)) . $value;
		$declared = $dataset(1, 90, "\x1B.B") . $dataset(2, 120, "\xA3\xF3d\xBC");
		$refusal = 'IPTC text that was read unconverted cannot be written beside text the character set \'%s\' is not shown to hold: the set would have to be written as UTF-8, and that text as the misreading of it.';

		// A new value beyond ASCII would have to be converted to the set, or the whole set
		// to UTF-8, and there is nothing to do either with.
		$iptc = TUnconvertingIPTC::parse($declared);
		$iptc[TIPTCTags::City] = 'Łódź';
		try {
			$iptc->toBinary(null, false);
			self::fail('a misreading was written as the text');
		} catch (TIOException $e) {
			self::assertSame(sprintf($refusal, 'ISO-8859-2'), $e->getMessage());
		}
		// The refusal changed nothing: without the new value the set is written again.
		unset($iptc[TIPTCTags::City]);
		self::assertSame($declared, $iptc->toBinary(null, false));

		// Declared to be in another set, the bytes are no longer what the set says.
		$iptc[TIPTCTags::CodedCharacterSet] = 'ISO-8859-1';
		try {
			$iptc->toBinary(null, false);
			self::fail('bytes read as Latin-2 were written as Latin-1');
		} catch (TIOException $e) {
			self::assertSame(sprintf($refusal, 'ISO-8859-1'), $e->getMessage());
		}

		// So with a set that declared nothing.
		$undeclared = $dataset(2, 120, "\x93quoted\x94");
		$iptc = TUnconvertingIPTC::parse($undeclared);
		$iptc[TIPTCTags::City] = 'Łódź';
		try {
			$iptc->toBinary(null, false);
			self::fail('a misreading was written as the text');
		} catch (TIOException $e) {
			self::assertSame(sprintf($refusal, 'UTF-8'), $e->getMessage());   // the character set of the application
		}
		// A value that is changed is a new one, and the old bytes are not it.
		$iptc = TUnconvertingIPTC::parse($declared);
		$iptc[TIPTCTags::CaptionAbstract] = 'plain';
		self::assertSame($dataset(1, 90, "\x1B.B") . $dataset(2, 120, 'plain'), $iptc->toBinary(null, false));
		// And a set that is emptied holds none of them.
		$iptc = TUnconvertingIPTC::parse($declared);
		$iptc->clear();
		$iptc[TIPTCTags::CaptionAbstract] = "\u{A3}\u{F3}d\u{BC}";
		self::assertStringContainsString("\xC2\xA3\xC3\xB3d\xC2\xBC", $iptc->toBinary(null, false), 'a caller\'s own text, in UTF-8');
	}

	public function testTextThatWasNotConvertedGoesWithItsBytesIntoAnotherSet()
	{
		$dataset = static fn (int $record, int $tag, string $value): string => "\x1C" . chr($record) . chr($tag) . pack('n', strlen($value)) . $value;
		$declared = $dataset(1, 90, "\x1B.B") . $dataset(2, 120, "\xA3\xF3d\xBC") . $dataset(2, 80, "\xA9koda");
		$source = TUnconvertingIPTC::parse($declared);
		$copy = new TUnconvertingIPTC('');
		self::assertTrue($copy->setIPTC($source));
		$binary = $copy->toBinary(null, false);
		self::assertStringContainsString($dataset(2, 120, "\xA3\xF3d\xBC"), $binary);
		self::assertStringContainsString($dataset(2, 80, "\xA9koda"), $binary);
		self::assertStringNotContainsString("\xC2\xA3", $binary);

		// Read where there is something to convert with, text that does not convert has
		// no better reading than the one of last resort, and follows the set into UTF-8.
		TestExtensions::requireIconv();
		$iptc = $this->parsed($dataset(2, 120, "caf\x81"));
		$iptc[TIPTCTags::City] = 'Oslo';
		self::assertSame($dataset(1, 90, "\x1B%G") . $dataset(2, 120, "caf\xC2\x81") . $dataset(2, 90, 'Oslo'), $iptc->toBinary(null, false));
	}

	public function testAReferenceToAnObjectTypeIsANumberAColonAndTheNameOfThatNumber()
	{
		// Kept for the picture, the two references held whatever was put under their
		// numbers: sixty-four characters of it each.
		$dataset = static fn (int $record, int $tag, string $value): string => "\x1C" . chr($record) . chr($tag) . pack('n', strlen($value)) . $value;
		$iptc = $this->parsed(
			$dataset(2, 3, '01:SECRET-objtype') . $dataset(2, 4, '001:Current') . $dataset(2, 4, '002:SECRET-attribute')
			. $dataset(2, 4, 'SECRET-no-number') . $dataset(2, 120, 'caption'),
		);
		self::assertSame(
			['datasets holding more than they are defined to' => '2 of them (2#003, 2#004): kept for the picture, and holding text past their length or their characters, or bytes that are not what the dataset is'],
			$iptc->getUnreadData(),
		);
		self::assertSame(0, $iptc->clearPrivateData(TPrivacyCategory::Location));
		self::assertSame(2, $iptc->clearPrivateData(TPrivacyCategory::UnknownBlock));
		self::assertSame('01:', $iptc[TIPTCTags::ObjectTypeReference]);
		self::assertSame(['001:Current', '002:'], $iptc[TIPTCTags::ObjectAttributeReference], 'the name IIM gives the number is the reference');
		self::assertSame([], $iptc->getUnreadData());
		self::assertSame(0, $iptc->clearPrivateData(TPrivacyCategory::UnknownBlock));

		// The name is IIM's in any case, and a reference with no number is none.
		$iptc = $this->parsed($dataset(2, 3, '02:data') . $dataset(2, 4, 'SECRET') . $dataset(2, 120, 'caption'));
		self::assertSame(1, $iptc->clearPrivateData(TPrivacyCategory::UnknownBlock));
		self::assertSame('02:data', $iptc[TIPTCTags::ObjectTypeReference]);
		self::assertFalse(isset($iptc[TIPTCTags::ObjectAttributeReference]));
		$iptc = $this->parsed($dataset(2, 3, 'SECRET-objtype') . $dataset(2, 120, 'caption'));
		self::assertSame(1, $iptc->clearPrivateData(TPrivacyCategory::UnknownBlock));
		self::assertFalse(isset($iptc[TIPTCTags::ObjectTypeReference]));
	}

	public function testACopyRefusedForOneKeyLeavesTheSetAsItWas()
	{
		// The set was cleared before the first pair was added: a key that is no dataset
		// left it holding the pairs before that one, or nothing.
		$block = "\x1C\x02\x78\x00\x07caption" . "\x1C\x02\x19\x00\x03one";
		$iptc = TIPTC::parse($block);
		try {
			$iptc->copyFrom([TIPTCTags::City => 'Paris', 'not-a-tag' => 'x']);
			self::fail('a key that is no dataset was taken');
		} catch (TInvalidDataValueException $e) {
			self::assertSame($block, $iptc->toBinary(null, false), 'as it was read, and written as read');
		}

		// Text another set read unconverted is the bytes it read in the copy as well.
		$dataset = static fn (int $record, int $tag, string $value): string => "\x1C" . chr($record) . chr($tag) . pack('n', strlen($value)) . $value;
		$declared = $dataset(1, 90, "\x1B.B") . $dataset(2, 120, "\xA3\xF3d\xBC");
		$copy = new TUnconvertingIPTC('');
		$copy->copyFrom(TUnconvertingIPTC::parse($declared));
		self::assertStringContainsString($dataset(2, 120, "\xA3\xF3d\xBC"), $copy->toBinary(null, false));
	}

	public function testACopyOrAMergeOfNullLeavesTheSetAndOfANonIterableIsRefused()
	{
		// The two libraries' sets answer alike: null is nothing to copy or merge, as a map
		// takes it, and anything else that is not iterable is refused with the set kept.
		$block = "\x1C\x02\x78\x00\x07caption" . "\x1C\x02\x19\x00\x03one";
		$iptc = TIPTC::parse($block);
		$iptc->copyFrom(null);
		$iptc->mergeWith(null);
		$refused = 0;
		foreach (['copyFrom', 'mergeWith'] as $method) {
			try {
				$iptc->$method('not iterable');
			} catch (TInvalidDataTypeException $e) {
				$refused++;
			}
		}
		self::assertSame([2, $block], [$refused, $iptc->toBinary(null, false)]);
	}

	public function testAReplacementThatIsRefusedLeavesTheSetAsItWas()
	{
		$dataset = static fn (int $record, int $tag, string $value): string => "\x1C" . chr($record) . chr($tag) . pack('n', strlen($value)) . $value;
		$block = $dataset(2, 120, 'caption') . $dataset(2, 25, 'one');
		$iptc = $this->parsed($block);

		// A list whose last key is no dataset: the ones before it had been added, and the
		// set that was there was gone.
		try {
			$iptc->setIPTC(['2#025' => 'added-before-the-bad-one', 'not-a-tag' => 'x']);
			self::fail('a key that is no dataset was taken');
		} catch (TInvalidDataValueException $e) {
			self::assertSame('IPTC tag \'not-a-tag\' is not a valid record:dataset tag id.', $e->getMessage());
		}
		self::assertSame($block, $iptc->toBinary(null, false));
		try {
			$iptc->mergeWith(['2#090' => 'Oslo', 'not-a-tag' => 'x']);
			self::fail('a key that is no dataset was taken');
		} catch (TInvalidDataValueException $e) {
			self::assertFalse(isset($iptc[TIPTCTags::City]));
		}
		// A block that does not parse is refused by the answer, and changes as little.
		self::assertFalse($iptc->setIPTC('no record set'));
		self::assertSame($block, $iptc->toBinary(null, false));

		// What is not refused replaces the set as before.
		self::assertTrue($iptc->setIPTC(['2#025' => 'two']));
		self::assertSame('two', $iptc[TIPTCTags::Keywords]);
		self::assertFalse(isset($iptc[TIPTCTags::CaptionAbstract]));
		self::assertTrue($iptc->setIPTC($dataset(2, 120, 'again')));
		self::assertSame('again', $iptc[TIPTCTags::CaptionAbstract]);
		self::assertTrue($iptc->setIPTC(null));
		self::assertCount(0, $iptc);
	}

	public function testAKeyThatIsNoNameAndNoWholeNumberNamesNoDataset()
	{
		// Handed on to be converted, a fraction was cut to a whole number, a list was a
		// TypeError and, from PHP 8.5 on, a value that is no number a warning of PHP's own.
		$iptc = new TIPTC('');
		$iptc[TIPTCTags::Keywords] = ['one'];
		$answers = [];
		foreach ([2.5, 537.0, NAN, [2, 25], null, true, new \stdClass()] as $key) {
			$answers[] = [$iptc->itemAt($key), $iptc->contains($key), $iptc->remove($key)];
			try {
				$iptc->add($key, 'x');
				$answers[] = 'taken';
			} catch (TInvalidDataValueException $e) {
				$answers[] = $e->getMessage();
			}
		}
		$refusal = static fn (string $type): string => "IPTC tag '$type' is not a valid record:dataset tag id.";
		$none = [null, false, null];
		self::assertSame([
			$none, $refusal('float'), $none, $refusal('float'), $none, $refusal('float'), $none, $refusal('array'),
			$none, $refusal('null'), $none, $refusal('bool'), $none, $refusal('stdClass'),
		], $answers);
		self::assertSame(['one'], $iptc[537], 'a whole number is still the record and the dataset in one');
		self::assertSame(['2#025'], $iptc->getKeys());
	}
}

/**
 * A read-only stream that cannot be seeked and refuses to report its position, so
 * {@see TIPTC::read()} must take its window from where the stream already is.
 */
class TIPTCNonSeekableStream implements Psr\Http\Message\StreamInterface
{
	private int $_position = 0;

	public function __construct(private string $buffer)
	{
	}

	public function read(int $length): string
	{
		$bytes = substr($this->buffer, $this->_position, $length);
		$this->_position += strlen($bytes);
		return $bytes;
	}

	public function eof(): bool
	{
		return $this->_position >= strlen($this->buffer);
	}

	public function getContents(): string
	{
		$bytes = substr($this->buffer, $this->_position);
		$this->_position = strlen($this->buffer);
		return $bytes;
	}

	public function __toString(): string
	{
		return $this->buffer;
	}

	public function close(): void
	{
	}

	public function detach()
	{
		return null;
	}

	public function getSize(): ?int
	{
		return strlen($this->buffer);
	}

	public function tell(): int
	{
		throw new RuntimeException('the position of a non-seekable stream is not reported');
	}

	public function isSeekable(): bool
	{
		return false;
	}

	public function seek(int $offset, int $whence = SEEK_SET): void
	{
		throw new RuntimeException('not seekable');
	}

	public function rewind(): void
	{
		throw new RuntimeException('not seekable');
	}

	public function isWritable(): bool
	{
		return false;
	}

	public function write(string $string): int
	{
		throw new RuntimeException('not writable');
	}

	public function isReadable(): bool
	{
		return true;
	}

	public function getMetadata(?string $key = null)
	{
		return $key === null ? [] : null;
	}
}

/**
 * The record set on an installation without ext-iconv: the extension check is the seam
 * the charset conversion routes through, so overriding it stands in for its absence.
 */
class TIPTCWithoutIconv extends TIPTC
{
	protected static function hasIconv(): bool
	{
		return false;
	}
}/** A record set in an application whose character set is Latin-2, which is where the fallback comes from. */
class TLatin2IPTC extends TIPTC
{
	protected static function defaultCharset(): string
	{
		return 'ISO-8859-2';
	}
}

/** A record set where nothing converts text: an installation without ext-iconv. */
class TUnconvertingIPTC extends TIPTC
{
	protected static function convertText(string $text, string $charset, bool $toUtf8): string
	{
		return $text;
	}
}

/** The same in an application whose character set is Latin-2. */
class TUnconvertingLatin2IPTC extends TUnconvertingIPTC
{
	protected static function defaultCharset(): string
	{
		return 'ISO-8859-2';
	}
}

/** A record set whose iconv knows a set with no Latin letters, ISO 5427 among them. */
class TLetterlessIPTC extends TIPTC
{
	protected static function convertText(string $text, string $charset, bool $toUtf8): string
	{
		return $toUtf8 ? (string) preg_replace('/[A-Za-z]/', "\u{0416}", $text) : $text;
	}
}

/** A record set whose iconv writes the katakana of JIS X 0201 in the form {@see $form} names. */
class TKatakanaIPTC extends TIPTC
{
	/** @var string 'eight' (past 127), 'seven' (the seven-bit form), 'none' (not converted) or 'misread' (two to one byte). */
	public static string $form = 'eight';

	protected static function convertText(string $text, string $charset, bool $toUtf8): string
	{
		$table = match (static::$form) {
			'eight' => ["\u{FF76}" => "\xB6", "\u{FF80}" => "\xC0"],
			'seven' => ["\u{FF76}" => '6', "\u{FF80}" => '@'],
			'misread' => ["\u{FF76}" => "\xB6", "\u{FF80}" => "\xB6"],
			default => [],
		};
		return strtr($text, $toUtf8 ? array_flip($table) : $table);
	}
}

/** A record set whose iconv converts Latin-1 and knows no other set, as an iconv may. */
class TLatin1OnlyIPTC extends TIPTC
{
	protected static function convertText(string $text, string $charset, bool $toUtf8): string
	{
		if (strcasecmp($charset, 'ISO-8859-1') !== 0) {
			return $text;
		}
		return $toUtf8
			? (string) preg_replace_callback('/[\x80-\xFF]/', static fn (array $b): string => chr(0xC0 | (ord($b[0]) >> 6)) . chr(0x80 | (ord($b[0]) & 0x3F)), $text)
			: (string) preg_replace_callback('/[\xC2\xC3][\x80-\xBF]/', static fn (array $c): string => chr(((ord($c[0][0]) & 0x03) << 6) | (ord($c[0][1]) & 0x3F)), $text);
	}
}

/** A record set whose iconv writes a question mark for a character the set does not hold. */
class TSubstitutingIPTC extends TIPTC
{
	protected static function convertText(string $text, string $charset, bool $toUtf8): string
	{
		return $toUtf8 ? parent::convertText($text, $charset, true) : (string) preg_replace('/[^\x00-\x7F]/u', '?', $text);
	}

	protected static function canConvert(): bool
	{
		return true;
	}
}

/** A record set in an application whose character set is UTF-8. */
class TUtf8IPTC extends TIPTC
{
	protected static function defaultCharset(): string
	{
		return 'UTF-8';
	}
}

/** A record set that shows the lists a scrub goes by. */
class TOpenIPTC extends TIPTC
{
	public const PrivacyDatasets = parent::PrivacyDatasets;

	public const KeptDatasets = parent::KeptDatasets;

	public const UnvouchedDatasets = parent::UnvouchedDatasets;

	public static function decodeEscapeCharset(string $charset): ?string
	{
		return parent::decodeEscapeCharset($charset);
	}

	public static function isEscapeCharset(string $charset): bool
	{
		return parent::isEscapeCharset($charset);
	}

	public static function encodeEscapeCharset(string $charset): ?string
	{
		return parent::encodeEscapeCharset($charset);
	}
}
