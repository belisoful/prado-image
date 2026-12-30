<?php

use Prado\Exceptions\TInvalidDataTypeException;
use Prado\Exceptions\TIOException;
use Prado\IO\Image\Meta\TEXIF;
use Prado\IO\Image\Meta\TIPTC;
use Prado\IO\Image\Meta\TIPTCTags;
use Prado\IO\Image\TIFF\TTIFFDataType;
use Prado\IO\Image\TIFF\TTIFFDocument;
use Prado\IO\Image\TIFF\TTIFFIfd;
use Prado\IO\Image\TIFF\TTIFFTag;
use Prado\IO\Image\TImageFile;
use Prado\IO\Image\TPrivacyCategory;
use Prado\IO\Image\TTIFF;
use Prado\IO\Stream\TNoSeekStream;
use Prado\IO\Stream\TStreamDecorator;
use Prado\IO\TStream;

/**
 * A seekable stream that refuses to seek past its end, reporting the failure the PSR-7
 * way — with a plain \RuntimeException rather than the framework's TIOException.
 */
class TBoundedSeekStream extends TStreamDecorator
{
	/** @var int The number of seeks refused so far. */
	public int $refusals = 0;

	/**
	 * Seeks within the stream, refusing an absolute position past the end.
	 * @param int $offset The stream offset.
	 * @param int $whence SEEK_SET, SEEK_CUR, or SEEK_END.
	 * @throws \RuntimeException When the position lies past the end of the stream.
	 */
	public function seek(int $offset, int $whence = SEEK_SET): void
	{
		if ($whence === SEEK_SET && $offset > (int) $this->getSize()) {
			$this->refusals++;
			throw new \RuntimeException("Cannot seek to $offset, past the end of the stream");
		}
		parent::seek($offset, $whence);
	}
}

class TTIFFScanTest extends PHPUnit\Framework\TestCase
{
	/**
	 * Builds a TIFF file: EXIF-style metadata, an IFD1 JPEG thumbnail, and a large
	 * pixel strip the scanner must never read.
	 * @param int $stripSize
	 */
	private function bigTiffBytes(int $stripSize = 4194304): string
	{
		$exif = new TEXIF();
		$exif->setValueByName('Make', 'PradoCam');
		$exif->setValueByName('Model', 'Scanner-1');
		$exif->getExifIfd(true)->setTagValues(33434, TTIFFDataType::URational, [[1, 500]]);
		$exif->getExifIfd(true)->setTagValues(TEXIF::MakerNoteTag, TTIFFDataType::Undefined, 'NOTE' . str_repeat("\xA5", 28));
		$exif->setThumbnail("\xFF\xD8THUMBNAIL-JPEG-BYTES\xFF\xD9");

		$ifd0 = $exif->getIfd0();
		$ifd0->setTagValues(TTIFF::WidthTag, TTIFFDataType::ULong, [4000]);
		$ifd0->setTagValues(TTIFF::HeightTag, TTIFFDataType::ULong, [3000]);
		$offsets = $ifd0->setTagValues(273, TTIFFDataType::ULong, [0]);
		$ifd0->setTagValues(279, TTIFFDataType::ULong, [$stripSize]);
		$offsets->setExternalData([str_repeat("\x5A", $stripSize)]);

		$exif->setSignature('');
		return $exif->toBinary();
	}

	public function testScanFileReadsMetadataWithoutStrips()
	{
		$path = tempnam(sys_get_temp_dir(), 'tiffscan');
		try {
			file_put_contents($path, $this->bigTiffBytes());

			$before = memory_get_usage();
			$exif = TEXIF::scanFile($path);
			$grown = memory_get_usage() - $before;

			self::assertTrue($exif->getTiff()->getIsScanned());
			self::assertSame('PradoCam', $exif->getMake());
			self::assertSame('Scanner-1', $exif->getModel());
			self::assertSame([[1, 500]], $exif->getExifIfd()->getTag(33434)->getValues());
			self::assertSame("\xFF\xD8THUMBNAIL-JPEG-BYTES\xFF\xD9", $exif->getThumbnail());

			// The strip offsets tag survives as metadata, but its 4 MB of pixel data
			// was never read: no captured blocks, and far less than 4 MB allocated.
			$stripTag = $exif->getIfd0()->getTag(273);
			self::assertNotNull($stripTag);
			self::assertNull($stripTag->getExternalData());
			self::assertLessThan(1048576, $grown);

			// The makernote pin still applies on the scanned form.
			self::assertTrue($exif->getExifIfd()->getTag(TEXIF::MakerNoteTag)->getPreserveOffset());
		} finally {
			@unlink($path);
		}
	}

	public function testScanStreamFromResourceAndOffsetBase()
	{
		$tiff = $this->bigTiffBytes(65536);

		// Raw PHP resource in.
		$resource = fopen('php://memory', 'w+b');
		fwrite($resource, $tiff);
		rewind($resource);
		$scanned = TTIFFDocument::scanStream($resource);
		self::assertSame('PradoCam', $scanned->getIfd(0)->getTagValue(271));
		fclose($resource);

		// A TIFF embedded at a nonzero position scans from the current position.
		$stream = TStream::fromString('PREFIX-JUNK!' . $tiff);
		$stream->seek(12);
		$offsetScan = TTIFFDocument::scanStream($stream);
		self::assertSame('Scanner-1', $offsetScan->getIfd(0)->getTagValue(272));
		self::assertSame([], array_filter($offsetScan->getWarnings(), fn ($w) => !str_contains($w, 'scan cap')));
	}

	public function testScanFileRejectsAnUnreadablePath()
	{
		self::expectException(TIOException::class);
		TEXIF::scanFile('/no-such-directory-for-prado-image/missing.tif');
	}

	public function testScanFileRejectsAPathOfNoKnownKindWithItsOwnException()
	{
		// Asked whether such a path is a directory, PHP answers with a warning, which an
		// application that turns warnings into exceptions raised in place of the refusal.
		TestErrors::throwOnWarnings();
		try {
			foreach (['unknown://x', '/no-such-directory-for-php-image/missing.tif', sys_get_temp_dir()] as $path) {
				try {
					TEXIF::scanFile($path);
					self::fail("$path was scanned");
				} catch (TIOException $e) {
					self::assertSame("Image file '$path' cannot be read.", $e->getMessage());
				}
			}
		} finally {
			TestErrors::restore();
		}
	}

	public function testScanRequiresSeekableStream()
	{
		$stream = new TNoSeekStream(TStream::fromString($this->bigTiffBytes(1024)));
		try {
			TTIFFDocument::scanStream($stream);
			self::fail('scanStream accepted a non-seekable stream');
		} catch (TIOException $e) {
			self::assertSame('tiff_stream_unseekable', $e->getErrorCode());
		}
	}

	public function testScanTagSizeCapSkipsOversizedValues()
	{
		$exif = new TEXIF();
		$exif->setValueByName('Make', 'CapCam');
		$exif->getIfd0()->setTagValues(700, TTIFFDataType::UByte, array_fill(0, 8192, 65));   // 8 KB XMP
		$exif->setSignature('');
		$stream = TStream::fromString($exif->toBinary());

		$scanned = TTIFFDocument::scanStream($stream, null, 1024);
		self::assertSame('CapCam', $scanned->getIfd(0)->getTagValue(271));
		self::assertNull($scanned->getIfd(0)->getTag(700));
		self::assertNotEmpty(array_filter($scanned->getWarnings(), fn ($w) => str_contains($w, 'scan cap')));
	}

	public function testScanSkipsATagWhoseValueAreaRunsPastTheData()
	{
		// A tag whose value is larger than four bytes lives at an offset elsewhere in the
		// file.  When that offset points past the end, the read fails and the scan drops
		// the tag with a warning rather than aborting the whole directory.
		$exif = new TEXIF();
		$exif->setValueByName('Make', 'TruncCam');
		$exif->setValueByName('Model', 'ModelThatIsLongerThanFourBytes');
		$exif->setSignature('');
		$bytes = $exif->toBinary();

		// Repoint IFD0's Model tag at an offset well past the end of the file.
		$entry = strpos($bytes, pack('n', 272));
		self::assertNotFalse($entry, 'the Model tag entry is present');
		$bytes = substr_replace($bytes, pack('N', strlen($bytes) + 0x1000), $entry + 8, 4);

		$scanned = TTIFFDocument::scanStream(TStream::fromString($bytes));
		self::assertSame('TruncCam', $scanned->getIfd(0)->getTagValue(271), 'the sound tag still reads');
		self::assertNull($scanned->getIfd(0)->getTag(272), 'the unreadable tag is dropped');
		self::assertNotEmpty(
			array_filter($scanned->getWarnings(), fn ($w) => str_contains($w, 'runs past the data')),
			'the scan warns about the value area',
		);
	}

	public function testScanSkipsATagWhoseValueAreaRefusesToSeekThePsr7Way()
	{
		// The same file through a stream that raises when asked for what lies past its
		// end.  The scan knows the length of the stream and never asks: the value is
		// dropped by the same check, with the same warning, that the other reader makes.
		$exif = new TEXIF();
		$exif->setValueByName('Make', 'BoundCam');
		$exif->setValueByName('Model', 'ModelThatIsLongerThanFourBytes');
		$exif->setSignature('');
		$bytes = $exif->toBinary();
		$entry = strpos($bytes, pack('n', 272));
		self::assertNotFalse($entry, 'the Model tag entry is present');
		$bytes = substr_replace($bytes, pack('N', strlen($bytes) + 0x1000), $entry + 8, 4);

		$stream = new TBoundedSeekStream(TStream::fromString($bytes));
		$scanned = TTIFFDocument::scanStream($stream);

		self::assertSame(0, $stream->refusals, 'the stream is not asked for what lies past its end');
		self::assertSame('BoundCam', $scanned->getIfd(0)->getTagValue(271), 'the sound tag still reads');
		self::assertNull($scanned->getIfd(0)->getTag(272), 'the unreadable tag is dropped');
		self::assertNotEmpty(
			array_filter($scanned->getWarnings(), fn ($w) => str_contains($w, 'runs past the data')),
			'the scan warns about the value area',
		);
	}

	public function testScannedExifComposesMetadataOnlySegment()
	{
		$path = tempnam(sys_get_temp_dir(), 'tiffscan');
		try {
			file_put_contents($path, $this->bigTiffBytes(131072));
			$exif = TEXIF::scanFile($path);
			$exif->setValueByName('Artist', 'From A Scan');

			$reparsed = TEXIF::fromSegment($exif->toSegment());
			self::assertSame('PradoCam', $reparsed->getMake());
			self::assertSame('From A Scan', $reparsed->getValueByName('Artist'));
			self::assertSame("\xFF\xD8THUMBNAIL-JPEG-BYTES\xFF\xD9", $reparsed->getThumbnail());
		} finally {
			@unlink($path);
		}
	}

	public function testScanMatchesFullParse()
	{
		// The scanned metadata equals the in-memory parse of the same file, tag for tag.
		$bytes = $this->bigTiffBytes(32768);
		$full = TTIFFDocument::fromString($bytes);
		$scanned = TTIFFDocument::scanStream(TStream::fromString($bytes));

		foreach ($full->getIfds() as $index => $ifd) {
			$scannedIfd = $scanned->getIfd($index);
			self::assertNotNull($scannedIfd);
			self::assertSame(array_keys($ifd->getTags()), array_keys($scannedIfd->getTags()));
			foreach ($ifd->getTags() as $id => $tag) {
				$other = $scannedIfd->getTag($id);
				self::assertSame($tag->getType(), $other->getType(), "tag $id type");
				self::assertSame($tag->getValues(), $other->getValues(), "tag $id values");
			}
		}
		$fullExif = $full->getIfd(0)->getTag(TTIFFDocument::ExifIfdTag)->getSubIfd();
		$scanExif = $scanned->getIfd(0)->getTag(TTIFFDocument::ExifIfdTag)->getSubIfd();
		self::assertSame(array_keys($fullExif->getTags()), array_keys($scanExif->getTags()));
	}

	public function testScanRejectsANonStreamSource()
	{
		foreach (['MM\x00\x2A', 42, null] as $source) {
			try {
				TTIFFDocument::scanStream($source);
				self::fail('scanStream accepted ' . get_debug_type($source));
			} catch (TInvalidDataTypeException $e) {
				self::assertSame('streamio_source_invalid', $e->getErrorCode());
			}
		}
	}

	public function testScanReadsLittleEndian()
	{
		$doc = new TTIFFDocument();
		$doc->setIsBigEndian(false);
		$ifd = new TTIFFIfd();
		$ifd->setTagValues(271, TTIFFDataType::Ascii, "LittleCam\0");
		$ifd->setTagValues(256, TTIFFDataType::ULong, [1024]);
		$doc->addIfd($ifd);
		$bytes = $doc->toBinary();
		self::assertSame('II', substr($bytes, 0, 2));

		$scanned = TTIFFDocument::scanStream(TStream::fromString($bytes));
		self::assertFalse($scanned->getIsBigEndian());
		self::assertSame('LittleCam', $scanned->getIfd(0)->getTagValue(271));
		self::assertSame(1024, $scanned->getIfd(0)->getTagValue(256));
		self::assertSame([], $scanned->getWarnings());
	}

	public function testScanMalformedHeadersThrow()
	{
		$cases = [
			'',                                    // nothing at all
			'M',                                   // half a byte-order mark
			"XX\x00\x2A\x00\x00\x00\x08",          // no MM/II
			"MM\x00\x2B\x00\x00\x00\x08",          // wrong magic number
			"MM\x00\x2A",                          // no first-IFD pointer
		];
		foreach ($cases as $bad) {
			try {
				TTIFFDocument::scanStream(TStream::fromString($bad));
				self::fail('scanStream accepted ' . bin2hex($bad));
			} catch (TIOException $e) {
				self::assertSame('tiff_invalid', $e->getErrorCode());
			}
		}
	}

	public function testScanWarnsOnALoopingIfdChain()
	{
		// IFD0 at 8 chains to IFD1 at 26, whose next pointer loops back to IFD0.
		$bytes = "MM\x00\x2A\x00\x00\x00\x08"
			. "\x00\x01" . "\x01\x0F\x00\x02\x00\x00\x00\x04" . "abc\0" . "\x00\x00\x00\x1A"
			. "\x00\x01" . "\x01\x10\x00\x02\x00\x00\x00\x04" . "def\0" . "\x00\x00\x00\x08";

		$scanned = TTIFFDocument::scanStream(TStream::fromString($bytes));
		self::assertCount(2, $scanned->getIfds());
		self::assertSame('abc', $scanned->getIfd(0)->getTagValue(271));
		self::assertSame('def', $scanned->getIfd(1)->getTagValue(272));
		self::assertNotEmpty(array_filter($scanned->getWarnings(), fn ($w) => str_contains($w, 'loops back to offset 8')));
	}

	public function testScanDoesNotFollowASubIfdPointerBackAtAnIfdAlreadyRead()
	{
		// IFD0 holds the Exif IFD pointer twice, both back at IFD0 itself.
		$bytes = "MM\x00\x2A\x00\x00\x00\x08" . pack('n', 2) . str_repeat(pack('nnNN', 0x8769, 4, 1, 8), 2) . pack('N', 0);

		$scanned = TTIFFDocument::scanStream(TStream::fromString($bytes));

		self::assertCount(1, $scanned->getIfds());
		self::assertSame([$scanned->getIfd(0), []], [$scanned->getIfd(0)->getTag(0x8769)->getSubIfd(), $scanned->getWarnings()]);
	}

	public function testScanRefusesADocumentOverThePartCeiling()
	{
		$bytes = "MM\x00\x2A\x00\x00\x00\x08" . pack('n', 12) . str_repeat(pack('nnNN', 0x0100, 4, 1, 1), 12) . pack('N', 0);
		TImageFile::setMaxParts(8);
		try {
			TTIFFDocument::scanStream(TStream::fromString($bytes));
			self::fail('twelve entries are over a ceiling of eight');
		} catch (TIOException $e) {
			self::assertStringContainsString('parts', $e->getMessage());
		} finally {
			TImageFile::setMaxParts(null);
		}
	}

	public function testScanWarnsOnAnIfdOutsideTheData()
	{
		// A header whose first-IFD pointer addresses the very end of the stream.
		$scanned = TTIFFDocument::scanStream(TStream::fromString("MM\x00\x2A\x00\x00\x00\x08"));
		self::assertSame([], $scanned->getIfds());
		self::assertSame(['IFD offset 8 is outside the data'], $scanned->getWarnings());
	}

	public function testScanToleratesPsr7SeekFailures()
	{
		// A stream that raises the PSR-7 \RuntimeException from its own seek is never
		// asked for what lies past its end: the scan warns as the other reader does, and
		// carries on with what it can read.
		$stream = new TBoundedSeekStream(TStream::fromString("MM\x00\x2A\x00\x00\x00\x40"));
		$scanned = TTIFFDocument::scanStream($stream);
		self::assertSame(0, $stream->refusals);
		self::assertSame([], $scanned->getIfds());
		self::assertSame(['IFD offset 64 is outside the data'], $scanned->getWarnings());

		// The same for a tag whose value area lies past the end of the stream.
		$bytes = "MM\x00\x2A\x00\x00\x00\x08"
			. "\x00\x02"
			. "\x01\x0F\x00\x02\x00\x00\x00\x20\x00\x00\xFF\x00"
			. "\x01\x10\x00\x02\x00\x00\x00\x04" . "def\0"
			. "\x00\x00\x00\x00";

		$stream = new TBoundedSeekStream(TStream::fromString($bytes));
		$scanned = TTIFFDocument::scanStream($stream);
		self::assertSame(0, $stream->refusals);
		self::assertNull($scanned->getIfd(0)->getTag(271));
		self::assertSame('def', $scanned->getIfd(0)->getTagValue(272));
		self::assertSame(['tag 271 value at 65280 runs past the data'], $scanned->getWarnings());
	}

	public function testAScanReadsWhatAWholeReadReadsOfAFileThatIsNotSound()
	{
		// The two readers are one reader to a caller: a file one opens the other opens, with
		// the same fields and the same warnings.  A value said to run past the data was
		// claimed by the scan before it was looked at, and a file the whole read opened
		// with a warning was refused for claiming more bytes than the data holds.
		$entry = static fn (int $id, int $type, int $count, string $value): string => pack('nnN', $id, $type, $count) . str_pad($value, 4, "\0");
		$files = [
			'a value said to be far longer than the file' => "MM\x00\x2A\x00\x00\x00\x08" . pack('n', 2)
				. $entry(270, TTIFFDataType::Ascii, 0x7FFFFFF0, pack('N', 40)) . $entry(272, TTIFFDataType::Ascii, 4, "abc\0") . pack('N', 0) . str_repeat('x', 64),
			'a thousand such values' => "MM\x00\x2A\x00\x00\x00\x08" . pack('n', 1000)
				. str_repeat($entry(270, TTIFFDataType::Undefined, 0x00FFFFFF, pack('N', 8)), 1000) . pack('N', 0),
			'a directory that states more fields than the data holds' => "MM\x00\x2A\x00\x00\x00\x08" . pack('n', 100)
				. $entry(271, TTIFFDataType::Ascii, 4, "abc\0") . $entry(272, TTIFFDataType::Ascii, 4, "def\0") . "\x01",
			'a directory that states more than it holds, with room for the pointer after what it does' => "MM\x00\x2A\x00\x00\x00\x08" . pack('n', 100)
				. $entry(271, TTIFFDataType::Ascii, 4, "abc\0") . $entry(272, TTIFFDataType::Ascii, 4, "def\0") . pack('N', 8) . "\x01",
			'a directory whose count is the last two bytes' => "MM\x00\x2A\x00\x00\x00\x08" . pack('n', 0),
			'a directory with no room for the pointer after it' => "MM\x00\x2A\x00\x00\x00\x08" . pack('n', 1) . $entry(271, TTIFFDataType::Ascii, 4, "abc\0") . "\x00\x00",
			'a value that ends where the data does' => "MM\x00\x2A\x00\x00\x00\x08" . pack('n', 1)
				. $entry(270, TTIFFDataType::Ascii, 6, pack('N', 26)) . pack('N', 0) . "hello\0",
			'a value one byte longer than that' => "MM\x00\x2A\x00\x00\x00\x08" . pack('n', 1)
				. $entry(270, TTIFFDataType::Ascii, 7, pack('N', 26)) . pack('N', 0) . "hello\0",
			'a pointer at a directory past the end' => "MM\x00\x2A\x00\x00\x00\x08" . pack('n', 1)
				. $entry(TTIFFDocument::ExifIfdTag, TTIFFDataType::ULong, 1, pack('N', 0x7FFFFFFF)) . pack('N', 0x7FFFFFF0),
		];
		$describe = static function (TTIFFDocument $tiff): array {
			$fields = [];
			foreach ($tiff->getIfds() as $index => $ifd) {
				foreach ($ifd->getTags() as $id => $tag) {
					$fields["$index:$id"] = [$tag->getType(), $tag->getValues(), count($tag->getSubIfds())];
				}
			}
			return [$fields, $tiff->getWarnings()];
		};
		foreach ($files as $what => $bytes) {
			$whole = $describe(TTIFFDocument::fromString($bytes));
			self::assertSame($whole, $describe(TTIFFDocument::scanStream(TestIOHelper::dataResource($bytes))), $what);
			self::assertSame($whole, $describe(TTIFFDocument::scanStream(new TestPsr7Stream($bytes))), $what);
			self::assertSame($what !== 'a value that ends where the data does', $whole[1] !== [], "$what: warned of, or sound");
		}
		self::assertSame(['tag 270 value at 40 runs past the data'], $describe(TTIFFDocument::fromString($files['a value said to be far longer than the file']))[1]);

		// What refuses one refuses the other: fields that claim the same bytes over and over.
		$claims = "MM\x00\x2A\x00\x00\x00\x08" . pack('n', 40) . str_repeat($entry(270, TTIFFDataType::Undefined, 400, pack('N', 8)), 40) . pack('N', 0);
		foreach (['whole', 'scanned'] as $how) {
			try {
				$how === 'whole' ? TTIFFDocument::fromString($claims) : TTIFFDocument::scanStream(TestIOHelper::dataResource($claims));
				self::fail("forty fields of four hundred bytes are not held by five hundred, $how");
			} catch (\Prado\Exceptions\TIOException $e) {
				self::assertStringContainsString('claim more bytes than the data holds', $e->getMessage(), $how);
			}
		}
	}

	public function testAScanHoldsAValueOfAnyLengthTheFileCeilingAllows()
	{
		// A scan left out every value over 16 MiB, which a whole read of the same file
		// holds: the cap is the caller's to set, and the file ceiling is what bounds a scan.
		// The megabytes are let go before the limit the suite was started with is put back,
		// since a process that still held them -- a coverage run holds hundreds of
		// megabytes more -- was over that limit, and PHP warned that it could not be set.
		$limit = (string) ini_set('memory_limit', '-1');
		try {
			(function (): void {
				$long = str_repeat('P', 17 * 1024 * 1024);
				$bytes = "II*\0" . pack('V', 8) . pack('v', 1) . pack('vvVV', 34675, TTIFFDataType::Undefined, strlen($long), 26) . pack('V', 0) . $long;
				$source = TestIOHelper::dataResource($bytes);
				$scanned = TTIFFDocument::scanStream($source);
				self::assertSame([], $scanned->getWarnings());
				self::assertSame(strlen($long), $scanned->getIfd(0)->getTag(34675)->getCount());
				rewind($source);
				$capped = TTIFFDocument::scanStream($source, null, 16777216);
				self::assertNull($capped->getIfd(0)->getTag(34675));
				self::assertSame(['tag 34675 value of 17825792 bytes exceeds the 16777216-byte scan cap'], $capped->getWarnings());
				fclose($source);
			})();
			gc_collect_cycles();
		} finally {
			TImageFile::setMaxFileSize(null);
			ini_set('memory_limit', $limit);
		}
	}

	public function testALazyReadOfAFileToBeWrittenLeavesAValueItCannotHoldInTheSource()
	{
		// A scan for the metadata leaves a value past the file ceiling out, with a warning;
		// a lazy read of a file to be written left it out as well, and the file was saved
		// without the field -- twenty megabytes of a Photoshop file's layers.  It is left in
		// the source as a strip is: written from there, and read whole only when asked for.
		$layers = str_repeat('L', 3000);
		$numbers = range(1, 1600);
		$tables = "\xFF\xD8" . str_repeat("\xFF\xDB\0\x43\0" . str_repeat("\1", 64), 40) . "\xFF\xD9";
		$bytes = "MM\0*" . pack('N', 8) . pack('n', 3) . pack('nnNN', 347, TTIFFDataType::Undefined, strlen($tables), 50)
			. pack('nnNN', 37724, TTIFFDataType::Undefined, strlen($layers), 50 + strlen($tables))
			. pack('nnNN', 50000, TTIFFDataType::UShort, count($numbers), 50 + strlen($tables) + strlen($layers)) . pack('N', 0) . $tables . $layers . pack('n*', ...$numbers);
		TImageFile::setMaxFileSize(2000);
		try {
			$scanned = TTIFFDocument::scanStream(TestIOHelper::dataResource($bytes));
			self::assertSame([null, ['tag 347 value of 2764 bytes is more than the scan may still hold', 'tag 37724 value of 3000 bytes is more than the scan may still hold', 'tag 50000 value of 3200 bytes is more than the scan may still hold']], [$scanned->getIfd(0)->getTag(37724), $scanned->getWarnings()]);
			$lazy = TTIFF::fromStreamLazy(TestIOHelper::dataResource($bytes));
			$field = $lazy->getEXIF()->getIfd0()->getTag(50000);
			$target = TestIOHelper::memoryResource();
			$lazy->streamTo($target);
			rewind($target);
			self::assertSame([$bytes, 1600, 8964], [stream_get_contents($target), $field->getCount(), $lazy->getEXIF()->getTiff()->getDeferredLength()]);
			// Tables too long to be read whole are judged by their type and length alone,
			// and kept: what they hold is not known, and is not what they are removed for.
			self::assertSame(['EXIF fields holding other than they are defined to' => '1 field, 3200 bytes: kept for the picture by their number, and stored in a type, at a length or in a layout that number does not have'], $lazy->getUnreadData());
			fclose($target);
			try {
				$field->getValues();
				self::fail('a value longer than may be read whole is not read');
			} catch (TIOException $e) {
				self::assertStringContainsString('more than the 2000 bytes that may be read whole', $e->getMessage());
			}
			// A scrub takes the layers with the thumbnails without reading them.
			$scrubbed = TTIFF::fromStreamLazy(TestIOHelper::dataResource($bytes));
			$scrubbed->clearPrivateData(TPrivacyCategory::Thumbnail);
			$target = TestIOHelper::memoryResource();
			$scrubbed->streamTo($target);
			rewind($target);
			self::assertStringNotContainsString('LLLL', stream_get_contents($target));
			fclose($target);
		} finally {
			TImageFile::setMaxFileSize(null);
		}
		// Asked for where it may be held, it is what a read of the whole gives.
		self::assertSame([$numbers, $layers], [$field->getValues(), $lazy->getEXIF()->getIfd0()->getTag(37724)->getBytes()]);
		// And where the part ceiling has no room for its numbers, it is held as its bytes,
		// as a field read whole is.
		TImageFile::setMaxFileSize(2000);
		$held = TTIFF::fromStreamLazy(TestIOHelper::dataResource($bytes));
		TImageFile::setMaxFileSize(null);
		TImageFile::setMaxParts(10);
		try {
			self::assertSame(pack('n*', ...$numbers), $held->getEXIF()->getIfd0()->getTag(50000)->getValues());
		} finally {
			TImageFile::setMaxParts(null);
		}
	}

	public function testALazyReadOfAFileWhoseCarriersAreTooLongToHoldReportsThemUnread()
	{
		// A carrier left in the source that may not be read whole reads as absent and is
		// reported as a carrier not read: asked for to report on it, the file threw.
		$fill = fn (string $c): string => str_repeat($c, 3000);
		$directory = function (int $at, array $fields, int $next): string {
			$table = pack('n', count($fields));
			$values = '';
			$place = $at + 2 + 12 * count($fields) + 4;
			foreach ($fields as [$id, $type, $bytes]) {
				$table .= pack('nnNN', $id, $type, strlen($bytes), $place + strlen($values));
				$values .= $bytes;
			}
			return $table . pack('N', $next) . $values;
		};
		$first = [[700, TTIFFDataType::UByte, $fill('X')], [33723, TTIFFDataType::Undefined, $fill('I')], [34377, TTIFFDataType::UByte, $fill('P')], [34675, TTIFFDataType::Undefined, $fill('C')]];
		$length = strlen($directory(8, $first, 0));
		$bytes = "MM\0*" . pack('N', 8) . $directory(8, $first, 8 + $length)
			. $directory(8 + $length, [[700, TTIFFDataType::UByte, $fill('Y')], [34675, TTIFFDataType::Undefined, $fill('D')]], 0);
		$written = function (TTIFF $tiff): string {
			$target = TestIOHelper::memoryResource();
			$tiff->streamTo($target);
			rewind($target);
			return stream_get_contents($target);
		};
		TImageFile::setMaxFileSize(2000);
		try {
			$lazy = TTIFF::fromStreamLazy(TestIOHelper::dataResource($bytes));
			$field = $lazy->getEXIF()->getIfd0()->getTag(34675);
			self::assertSame([null, [], '', null, null, null], [$field->getValue(), $field->getIntegers(), $field->getBytes(), $lazy->getICCProfile(), $lazy->getXmpText(), $lazy->getIPTC()]);
			self::assertSame([
				'ICC profile fields past those read' => '1 profile, 3000 bytes: ICC profile fields of the directories of the file beside its own profile, past the 1024 different ones that are read',
				'XMP field not read' => '3000 bytes, more than may be read whole',
				'IPTC field not read' => '3000 bytes, more than may be read whole',
				'Photoshop field not read' => '3000 bytes, more than may be read whole',
				'ICC profile field not read' => '3000 bytes, more than may be read whole',
				'XMP fields of other pages not read' => '1 field, 3000 bytes: held by a page after the first, and not what the field is for or one more than are read',
			], $lazy->getUnreadData());
			self::assertSame([0, $bytes], [$lazy->clearPrivateData(TPrivacyCategory::Location), $written($lazy)]);
			self::assertSame(6, $lazy->clearPrivateData());
			$scrubbed = $written($lazy);
			self::assertSame([[], 0], [$lazy->getUnreadData(), preg_match('/XXX|III|PPP|CCC|YYY|DDD/', $scrubbed)]);
		} finally {
			TImageFile::setMaxFileSize(null);
		}
	}

	public function testAScanToleratesAStreamThatDoesNotGiveWhatItSaidItHeld()
	{
		// The scan asks a stream only for what lies inside the length it reported.  One
		// that fails all the same -- a file cut short while it is read, a network stream
		// gone away -- costs the directory or the value that was being read, with the
		// warning a whole read gives of bytes that are not there.
		$bytes = "MM\x00\x2A\x00\x00\x00\x08" . pack('n', 2)
			. pack('nnNN', 271, TTIFFDataType::Ascii, 6, 38) . pack('nnN', 272, TTIFFDataType::Ascii, 4) . "def\0"
			. pack('N', 0) . "hello\0";
		$sound = TTIFFDocument::scanStream(new TestRefusingStream($bytes, []));
		self::assertSame(['hello', 'def'], [$sound->getIfd(0)->getTagValue(271), $sound->getIfd(0)->getTagValue(272)]);
		self::assertSame([], $sound->getWarnings());

		foreach ([8 => 'the count of the directory', 10 => 'its table'] as $at => $what) {
			$scanned = TTIFFDocument::scanStream(new TestRefusingStream($bytes, [$at]));
			self::assertSame([], $scanned->getIfds(), $what);
			self::assertSame(['IFD offset 8 is outside the data'], $scanned->getWarnings(), $what);
		}
		$scanned = TTIFFDocument::scanStream(new TestRefusingStream($bytes, [38]));
		self::assertNull($scanned->getIfd(0)->getTag(271));
		self::assertSame('def', $scanned->getIfd(0)->getTagValue(272));
		self::assertSame(['tag 271 value at 38 runs past the data'], $scanned->getWarnings());

		// The framework's own streams say so with a TIOException where a PSR-7 stream
		// raises a \RuntimeException, and the scan answers for both.
		$scanned = TTIFFDocument::scanStream(new TestRefusingFrameworkStream($bytes, [38]));
		self::assertNull($scanned->getIfd(0)->getTag(271));
		self::assertSame('def', $scanned->getIfd(0)->getTagValue(272));
		self::assertSame(['tag 271 value at 38 runs past the data'], $scanned->getWarnings());
	}

	public function testAStreamThatFailsUnderTheDocumentIsAnsweredWithTheLibrarysOwnException()
	{
		// The document's entry points are a caller's as a container's are.  What a PSR-7
		// stream raises under one, where there is no reading to give up for it, comes
		// out as the exception this library answers a file with, the stream's own kept.
		$exif = new TEXIF();
		$exif->setValueByName('Make', 'FailCam');
		$exif->setSignature('');
		$bytes = $exif->toBinary();
		$work = [
			'a scan' => static fn () => TTIFFDocument::scanStream(new TestFailingStream($bytes)),
			'a whole read' => static fn () => TTIFFDocument::fromStream(new TestFailingStream($bytes)),
			'a whole read of a block' => static fn () => TEXIF::fromStream(new TestFailingStream($bytes)),
			'a write' => static fn () => TTIFFDocument::fromString($bytes)->streamTo(new TestFailingStream('')),
		];
		foreach ($work as $what => $run) {
			try {
				$run();
				self::fail("$what went through a stream that failed");
			} catch (TIOException $e) {
				self::assertSame('imagefile_stream_failed', $e->getErrorCode(), $what);
				self::assertInstanceOf(\RuntimeException::class, $e->getPrevious(), $what);
			}
		}
	}

	public function testAScannedThumbnailIsReadOnlyWhereItLiesInTheStreamAndMayBeHeld()
	{
		// An empty first directory, then the thumbnail's: where it lies and how long it is.
		$file = static fn (int $at, int $length, string $tail, int $type = TTIFFDataType::ULong, int $lengthTag = 514): string => 'II*' . "\0" . pack('V', 8)
			. pack('v', 0) . pack('V', 14)
			. pack('v', 2) . pack('vvVV', 513, $type, 1, $at) . pack('vvVV', $lengthTag, 4, 1, $length) . pack('V', 0) . $tail;

		self::assertSame('THUMBNAIL', TEXIF::scanStream(TestIOHelper::dataResource($file(44, 9, 'THUMBNAIL')))->getThumbnail());
		// Scanned with the strips left in the source, a block's thumbnail is still held as
		// that, and not left there as the second page of a file would be.
		$deferred = TEXIF::scanStream(TestIOHelper::dataResource($file(44, 9, 'THUMBNAIL')), true);
		self::assertSame(['THUMBNAIL', null], [$deferred->getThumbnail(), $deferred->getTiff()->getIfd(1)->getTag(513)->getExternalData()]);
		// One said to run past the stream, to have no length, to lie before the stream
		// begins or past its end, or stated with no length at all, is no thumbnail -- as
		// it is none to a whole read.
		$none = [
			'longer than the stream' => $file(44, 1000, 'THUMBNAIL'),
			'of no length' => $file(44, 0, 'THUMBNAIL'),
			'past the end' => $file(0x7FFFFFF0, 9, 'THUMBNAIL'),
			'before the start' => $file(0xFFFFFFFF, 9, 'THUMBNAIL', TTIFFDataType::SLong),
			'with no length stated' => $file(44, 9, 'THUMBNAIL', TTIFFDataType::ULong, 515),
		];
		foreach ($none as $what => $bytes) {
			self::assertNull(TEXIF::scanStream(TestIOHelper::dataResource($bytes))->getThumbnail(), $what);
			self::assertNull(TEXIF::fromTiffString($bytes)->getThumbnail(), $what);
		}
		self::assertNull(TEXIF::scanStream(new TestRefusingStream($file(44, 9, 'THUMBNAIL'), [44]))->getThumbnail());
		self::assertNull(TEXIF::scanStream(new TestRefusingFrameworkStream($file(44, 9, 'THUMBNAIL'), [44]))->getThumbnail());

		// It is read whole and held, so its length is asked of the ceiling before a byte
		// of it is: the second directory of a long file can state any length there is.
		$limit = (string) ini_set('memory_limit', '-1');
		try {
			TImageFile::setMaxFileSize(64);
			$long = $file(44, 100, str_repeat('T', 100));
			try {
				TEXIF::scanStream(TestIOHelper::dataResource($long));
				self::fail('a thumbnail of a hundred bytes was held under a ceiling of sixty-four');
			} catch (\Prado\Exceptions\TIOException $e) {
				self::assertStringContainsString('may be read whole beside its picture data', $e->getMessage());
			}
			self::assertSame(str_repeat('T', 60), TEXIF::scanStream(TestIOHelper::dataResource($file(44, 60, str_repeat('T', 60))))->getThumbnail());
		} finally {
			TImageFile::setMaxFileSize(null);
			ini_set('memory_limit', $limit);
		}
	}

	public function testScanSkipsAnUnknownDataType()
	{
		$bytes = "MM\x00\x2A\x00\x00\x00\x08"
			. "\x00\x02"
			. "\x01\x0F\x00\x63\x00\x00\x00\x04\x00\x00\x00\x00"    // tag 271, data type 99
			. "\x01\x10\x00\x02\x00\x00\x00\x04" . "def\0"
			. "\x00\x00\x00\x00";

		$scanned = TTIFFDocument::scanStream(TStream::fromString($bytes));
		self::assertNull($scanned->getIfd(0)->getTag(271));
		self::assertSame('def', $scanned->getIfd(0)->getTagValue(272));
		self::assertSame(['tag 271 has unknown data type 99'], $scanned->getWarnings());
	}

	public function testScanSkipsAValueAreaPastTheEnd()
	{
		// A 32-byte Ascii value declared at offset 0xFF00, far beyond the stream.
		$bytes = "MM\x00\x2A\x00\x00\x00\x08"
			. "\x00\x02"
			. "\x01\x0F\x00\x02\x00\x00\x00\x20\x00\x00\xFF\x00"
			. "\x01\x10\x00\x02\x00\x00\x00\x04" . "def\0"
			. "\x00\x00\x00\x00";

		$scanned = TTIFFDocument::scanStream(TStream::fromString($bytes));
		self::assertNull($scanned->getIfd(0)->getTag(271));
		self::assertSame('def', $scanned->getIfd(0)->getTagValue(272));
		self::assertSame(['tag 271 value at 65280 runs past the data'], $scanned->getWarnings());
	}

	public function testALazyReadTakesAPointerBelowZeroAsNoDirectory()
	{
		// A pointer stored in a signed type that reads below zero was sought to, and the
		// lazy read threw where a read of the whole names no directory and warns.
		$results = [];
		foreach ([[9, pack('V', -8 & 0xFFFFFFFF)], [8, pack('v', -1 & 0xFFFF)], [6, chr(-18 & 0xFF)]] as [$type, $value]) {
			$bytes = ContainerFixtures::tiff(['P' => ['ifd', [[256, 4, pack('V', 1)], [271, 2, "Can\0"], [34665, $type, $value]]]]);
			$whole = TTIFF::fromString($bytes)->getEXIF()->getTiff()->getWarnings();
			$results[] = [$whole, TTIFF::fromStreamLazy(TestIOHelper::dataResource($bytes))->getEXIF()->getTiff()->getWarnings(), TTIFFDocument::scanStream(TestIOHelper::dataResource($bytes))->getWarnings()];
		}
		self::assertSame([
			[['IFD offset -8 is outside the data'], ['IFD offset -8 is outside the data'], ['IFD offset -8 is outside the data']],
			[['IFD offset -1 is outside the data'], ['IFD offset -1 is outside the data'], ['IFD offset -1 is outside the data']],
			[['IFD offset -18 is outside the data'], ['IFD offset -18 is outside the data'], ['IFD offset -18 is outside the data']],
		], $results);
	}

	public function testAValueLeftInTheSourceIsReadEachTimeItIsAskedForAndLetGo()
	{
		// Read to be judged or reported on, a value left in the source was kept: the values
		// of a file read for a scrub were then held together, past the memory limit.
		$text = str_repeat('D', 3000);
		$bytes = ContainerFixtures::tiff(['P' => ['ifd', [[256, 4, pack('V', 1)], [270, 2, $text], [305, 2, str_repeat('S', 2999) . "\0"]]]]);
		TImageFile::setMaxFileSize(4000);
		try {
			$field = TTIFF::fromStreamLazy(TestIOHelper::dataResource($bytes))->getEXIF()->getIfd0()->getTag(305);
			$range = $field->getDeferredValue();
			self::assertSame([3000, true, $range], [strlen($field->getBytes()), $field->getValue() === str_repeat('S', 2999), $field->getDeferredValue()]);
			// A change is held, where the ceiling has room for it beside what the read holds.
			TImageFile::setMaxFileSize(6000);
			$field->setType(7);
			self::assertSame([null, 3000], [$field->getDeferredValue(), strlen($field->getBytes())]);
		} finally {
			TImageFile::setMaxFileSize(null);
		}
	}

	public function testALazyWriteRefusesOffsetsItCannotRead()
	{
		// Offsets too long to read whole were written as they were read, and their strips
		// not at all: the file named places that held other bytes.
		$bytes = ContainerFixtures::tiff([
			'P' => ['ifd', [[256, 4, pack('V', 1)], [257, 4, pack('V', 12)], [273, 4, ['@', ...array_fill(0, 12, 'S')]], [278, 4, pack('V', 1)], [279, 3, pack('v*', ...array_fill(0, 12, 1))]]],
			'S' => ['raw', 'PICTURE'],
		]);
		TImageFile::setMaxFileSize(40);
		try {
			$lazy = TTIFF::fromStreamLazy(TestIOHelper::dataResource($bytes));
			$target = TestIOHelper::memoryResource();
			try {
				$lazy->streamTo($target);
				self::fail('offsets that cannot be read are not written');
			} catch (TIOException $e) {
				self::assertSame(['TIFF data is invalid: tag 273 is 48 bytes left in the source, more than may be read whole, so the blocks it names cannot be told apart and a write would lose them.', ''], [$e->getMessage(), TestIOHelper::contents($target)]);
			}
			$document = $lazy->getEXIF()->getTiff();
			self::assertSame([[273, 'tag 273 is 48 bytes left in the source, more than may be read whole'], 1], [array_slice($document->getUnplacedBlocks()[0], 1), $document->removeUnplacedBlocks()]);
			$lazy->streamTo($target);
		} finally {
			TImageFile::setMaxFileSize(null);
		}
		$written = TTIFF::fromString(TestIOHelper::contents($target))->getEXIF()->getIfd0();
		self::assertSame([null, null, 12], [$written->getTag(273), $written->getTag(279), $written->getTagValue(257)]);
	}

	public function testALazyReadJudgesAValueItLeftInTheSourceAsAHeldOneWhereItCanBeRead()
	{
		// JPEG tables left in the source were judged as a field holding other than its
		// definition, whether they could be read or not, and a scrub of the unknown blocks
		// removed them: no strip decoded after.
		$tables = "\xFF\xD8\xFF\xDB\0\x43\0" . str_repeat("\1", 64) . "\xFF\xD9";
		$bytes = ContainerFixtures::tiff(['P' => ['ifd', [[256, 4, pack('V', 1)], [257, 4, pack('V', 1)], [259, 3, pack('v', 7)], [270, 2, str_repeat('D', 2999) . "\0"], [347, 7, $tables]]]]);
		$whole = TTIFF::fromString($bytes);
		TImageFile::setMaxFileSize(3010);
		try {
			$results = [];
			foreach ([$whole, TTIFF::fromStreamLazy(TestIOHelper::dataResource($bytes))] as $read) {
				$deferred = $read->getEXIF()->getIfd0()->getTag(347)->getDeferredValue() !== null;
				$unread = $read->getUnreadData();
				$read->clearPrivateData(TPrivacyCategory::UnknownBlock);
				$results[] = [$deferred, $unread, $read->getEXIF()->getIfd0()->getTag(347)?->getBytes()];
			}
			self::assertSame([[false, [], $tables], [true, [], $tables]], $results);
		} finally {
			TImageFile::setMaxFileSize(null);
		}
	}

	public function testCorrectionsOfValuesLeftInTheSourceAreReadWhenTheyAreMade()
	{
		// JPEG tables a scrub cuts to the tables were cut when the fields were judged, and
		// kept in what the judgement gave: a report or a scrub of a file of many pages held
		// every page's at once, past the memory limit.  Made, the corrections are refused
		// together where the ceiling has no room for them.
		$tables = "\xFF\xD8\xFF\xDB\0\x43\0" . str_repeat("\1", 64) . "\xFF\xE1\0\x0Enot a table!" . "\xFF\xD9";
		$cut = "\xFF\xD8\xFF\xDB\0\x43\0" . str_repeat("\1", 64) . "\xFF\xD9";
		$page = static fn (array $more, ?string $next): array => ['ifd', [[256, 4, pack('V', 1)], [257, 4, pack('V', 1)], [259, 3, pack('v', 7)], ...$more, [347, 7, $tables]], $next];
		$bytes = ContainerFixtures::tiff(['P0' => $page([[269, 2, str_repeat('N', 99) . "\0"]], 'P1'), 'P1' => $page([], null)]);
		$results = [];
		foreach ([150, 250] as $ceiling) {
			TImageFile::setMaxFileSize(150);
			try {
				$lazy = TJudgedTiff::fromStreamLazy(TestIOHelper::dataResource($bytes));
				$document = $lazy->getEXIF()->getTiff();
				$judged = $lazy->getEXIF()->corrections();
				TImageFile::setMaxFileSize($ceiling);
				try {
					$results[] = $lazy->clearPrivateData(TPrivacyCategory::UnknownBlock);
				} catch (TIOException $e) {
					$results[] = $e->getMessage();
				}
			} finally {
				TImageFile::setMaxFileSize(null);
			}
			$results[] = [$judged, array_map(static fn (TTIFFIfd $ifd): array => [$ifd->getTag(347)->getDeferredValue() === null, $ifd->getTag(347)->getBytes() === $cut], $document->getIfds())];
		}
		self::assertSame([
			'The file holds more than the 150 bytes that may be read whole beside its picture data; raise that ceiling with TImageFile::setMaxFileSize() or the memory budget.',
			[[[7, null, 73], [7, null, 73]], [[false, false], [false, false]]],
			2,
			[[[7, null, 73], [7, null, 73]], [[true, true], [true, true]]],
		], $results);
	}

	public function testValuesLeftInTheSourceAreCountedAgainstTheCeilingAsAScrubHoldsThem()
	{
		// Each page's packet, left in the source, was read, cleaned and held, and nothing
		// counted what the scrub held: every page's at once, past the memory limit.  The
		// second page's, a copy beside the file's own, is cleaned first, and the file's
		// is refused where the ceiling has room for one -- and the second page's is then
		// as it was, the scrub undone.  What a packet held before it was cleaned is held
		// until the scrub ends, to put back, so a scrub of both has room for three.
		$packet = static fn (string $name): string => '<?xpacket begin="" id="W5M0MpCehiHzreSzNTczkc9d"?><x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#"><rdf:Description rdf:about="" xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:creator><rdf:Seq><rdf:li>' . $name . '</rdf:li></rdf:Seq></dc:creator></rdf:Description></rdf:RDF></x:xmpmeta><?xpacket end="w"?>';
		$page = static fn (string $name, array $more, ?string $next): array => ['ifd', [[256, 4, pack('V', 1)], ...$more, [700, 1, $packet($name)]], $next];
		$bytes = ContainerFixtures::tiff(['P0' => $page('Alice', [[269, 2, str_repeat('N', 99) . "\0"]], 'P1'), 'P1' => $page('Bob', [], null)]);
		$length = strlen($packet('Alice'));
		$results = [];
		foreach ([100 + $length, 100 + 3 * $length] as $ceiling) {
			TImageFile::setMaxFileSize(99 + $length);
			try {
				$lazy = TTIFF::fromStreamLazy(TestIOHelper::dataResource($bytes));
				$document = $lazy->getEXIF()->getTiff();
				TImageFile::setMaxFileSize($ceiling);
				try {
					$results[] = $lazy->clearPrivateData(TPrivacyCategory::Author) > 0;
				} catch (TIOException $e) {
					$results[] = $e->getMessage();
				}
			} finally {
				TImageFile::setMaxFileSize(null);
			}
			$results[] = array_map(static fn (TTIFFIfd $ifd): array => [$ifd->getTag(700)->getDeferredValue() === null, str_contains($ifd->getTag(700)->getBytes(), 'rdf:li')], $document->getIfds());
		}
		self::assertSame([
			sprintf('The file holds more than the %d bytes that may be read whole beside its picture data; raise that ceiling with TImageFile::setMaxFileSize() or the memory budget.', 100 + $length),
			[[false, true], [true, true]],
			true,
			[[true, false], [true, false]],
		], $results);
	}

	public function testAScrubRefusedPartOfTheWayThroughLeavesTheFileAsItWas()
	{
		// Refused at the third page for a packet it had no room to hold, a scrub had
		// cleaned the second, and a file written then held two authors in three.  It is
		// undone: the file writes as it did, reports what it did, and a scrub given room
		// counts everything a fresh one does; the record set the file was read with is as
		// it was.
		$packet = static fn (string $name): string => '<?xpacket begin="" id="W5M0MpCehiHzreSzNTczkc9d"?><x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#"><rdf:Description rdf:about="" xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:creator><rdf:Seq><rdf:li>' . $name . '</rdf:li></rdf:Seq></dc:creator></rdf:Description></rdf:RDF></x:xmpmeta><?xpacket end="w"?>';
		$page = static fn (string $name, ?string $next, array $more = []): array => ['ifd', [[256, 4, pack('V', 1)], [315, 2, "$name\0"], [700, 1, $packet($name)], ...$more], $next];
		$iptc = new TIPTC();
		$iptc[TIPTCTags::ByLine] = 'Erin';
		$bytes = ContainerFixtures::tiff(['P0' => $page('Alice', 'P1', [[33723, 7, $iptc->toBinary()]]), 'P1' => $page('Bob', 'P2'), 'P2' => $page('Carol', 'T'), 'T' => ['ifd', [[254, 4, pack('V', 1)], [256, 4, pack('V', 1)], [315, 2, "Dave\0"]], null]]);
		$length = strlen($packet('Alice'));
		$written = static function (TTIFF $tiff): string {
			$handle = fopen('php://memory', 'w+b');
			$tiff->streamTo($handle);
			rewind($handle);
			return stream_get_contents($handle);
		};
		TImageFile::setMaxFileSize($length);
		try {
			$lazy = TTIFF::fromStreamLazy(TestIOHelper::dataResource($bytes));
			$before = [$written($lazy), $lazy->getUnreadData(), $lazy->getIPTC()->toBinary()];
			TImageFile::setMaxFileSize(2 * $length + 100);
			try {
				$refused = $lazy->clearPrivateData();
			} catch (TIOException $e) {
				$refused = $e->getMessage();
			}
			$after = [$written($lazy), $lazy->getUnreadData(), $lazy->getIPTC()->toBinary()];
			TImageFile::setMaxFileSize(null);
			$count = $lazy->clearPrivateData();
			$fresh = TTIFF::fromStreamLazy(TestIOHelper::dataResource($bytes));
			$results = [$refused, $after === $before, $count, $fresh->clearPrivateData(), $written($lazy) === $written($fresh)];
		} finally {
			TImageFile::setMaxFileSize(null);
		}
		self::assertSame([
			sprintf('The file holds more than the %d bytes that may be read whole beside its picture data; raise that ceiling with TImageFile::setMaxFileSize() or the memory budget.', 2 * $length + 100),
			true, 11, 11, true,
		], $results);
	}

	public function testWhatPutsAContainerBackKeepsItsRecordSetAsItWas()
	{
		// A scrub cleans the record set in place, so what a refused scrub puts back keeps
		// a copy of it and not the set the scrub went on to clean.
		$iptc = new TIPTC();
		$iptc[TIPTCTags::ByLine] = 'Erin';
		$bytes = ContainerFixtures::tiff(['P0' => ['ifd', [[256, 4, pack('V', 1)], [33723, 7, $iptc->toBinary()]], null]]);
		$tiff = TKeptTiff::fromStreamLazy(TestIOHelper::dataResource($bytes));
		$putBack = $tiff->putBack();
		$removed = $tiff->getIPTC()->clearPrivateData(TPrivacyCategory::Author);
		$putBack();
		self::assertSame([3, ['Erin']], [$removed, $tiff->getIPTC()[TIPTCTags::ByLine]]);
	}

	public function testAnExifScrubRefusedAfterRemovingTheThumbnailPutsItBack()
	{
		// The thumbnail pages went first, and the corrections the ceiling had no room for
		// were refused after: the file had lost its thumbnail to a scrub that did nothing.
		$tables = "\xFF\xD8\xFF\xDB\0\x43\0" . str_repeat("\1", 64) . "\xFF\xE1\0\x0Enot a table!" . "\xFF\xD9";
		$page = static fn (array $more, ?string $next): array => ['ifd', [[256, 4, pack('V', 1)], [257, 4, pack('V', 1)], [259, 3, pack('v', 7)], [315, 2, "Alice\0"], ...$more, [347, 7, $tables]], $next];
		$bytes = ContainerFixtures::tiff(['P0' => $page([[269, 2, str_repeat('N', 99) . "\0"]], 'P1'), 'P1' => $page([], 'T'), 'T' => ['ifd', [[254, 4, pack('V', 1)], [256, 4, pack('V', 1)], [315, 2, "Dave\0"]], null]]);
		$results = [];
		foreach ([150, 300] as $ceiling) {
			TImageFile::setMaxFileSize(150);
			try {
				$exif = TTIFF::fromStreamLazy(TestIOHelper::dataResource($bytes))->getEXIF();
				$before = $exif->getTiff()->toBinary();
				TImageFile::setMaxFileSize($ceiling);
				try {
					$results[] = $exif->clearPrivateData();
				} catch (TIOException $e) {
					$results[] = $e->getMessage();
				}
				TImageFile::setMaxFileSize(null);
				$results[] = [count($exif->getTiff()->getIfds()), $exif->getTiff()->toBinary() === $before];
			} finally {
				TImageFile::setMaxFileSize(null);
			}
		}
		self::assertSame([
			'The file holds more than the 150 bytes that may be read whole beside its picture data; raise that ceiling with TImageFile::setMaxFileSize() or the memory budget.',
			[3, true],
			6,
			[2, false],
		], $results);
	}

	public function testAScrubOfABlockReadWholeLetsGoOfWhatItReplacesAsItGoes()
	{
		// What a scrub keeps to put back is held until it ends: a block read whole is not
		// refused part of the way through, and kept, a HEIF's Exif block holding a
		// Photoshop field of 15 MB was held twice and the scrub ran out of memory.  A
		// lazily read one keeps it, and a file read whole leaves nothing kept behind it:
		// kept with no change in progress, it began a list that nothing ended.
		$packet = '<?xpacket begin="" id="W5M0MpCehiHzreSzNTczkc9d"?><x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#"><rdf:Description rdf:about="" xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:creator><rdf:Seq><rdf:li>Alice</rdf:li></rdf:Seq></dc:creator></rdf:Description></rdf:RDF></x:xmpmeta><?xpacket end="w"?>';
		$bytes = ContainerFixtures::tiff(['P' => ['ifd', [[256, 4, pack('V', 1)], [700, 1, $packet]]]]);
		TWatchedDocument::$seen = [];
		TTIFF::fromString($bytes)->clearPrivateData(TPrivacyCategory::Author);   // and a file read whole keeps nothing after it
		foreach ([TWatchedExif::fromTiffString($bytes), TWatchedExif::scanStream(TestIOHelper::dataResource($bytes))] as $exif) {
			TWatchedDocument::$watch = \WeakReference::create($exif->getIfd0()->getTag(700));
			$exif->clearPrivateData(TPrivacyCategory::Author);
		}
		self::assertSame([false, true], TWatchedDocument::$seen);
	}

	public function testAScrubKeepsWhatHeldAFieldInTheListAndNotAsACopyOfIt()
	{
		// A scrub keeps what it changes to put back where it is refused, and what held
		// each field it let go of was kept as a copy of the field: a thousand bytes each,
		// where a scrub of a large file let go of every field.  The directory it removes
		// and its fields are kept with the document, in its list of directories, and
		// nothing is kept for each field: the document and the block are what is kept.
		$fields = [];
		for ($id = 0; $id < 20; $id++) {
			$fields[] = [40000 + $id, 2, str_repeat('t', 9) . "\0"];
		}
		$bytes = ContainerFixtures::tiff(['P' => ['ifd', [[256, 4, pack('V', 1)]], 'T'], 'T' => ['ifd', $fields, null]]);
		TWatchedDocument::$journal = [];
		$exif = TWatchedExif::scanStream(TestIOHelper::dataResource($bytes));
		$removed = $exif->clearPrivateData(TPrivacyCategory::Thumbnail);
		self::assertSame([1, [2]], [$removed, TWatchedDocument::$journal]);
	}

	public function testWhatADocumentCountsAsHeldIsWhatItsFieldsHold()
	{
		// A value made shorter, a field removed, a field new to its directory, one given
		// back to its own directory, a copy of a counted field: each drifted the count from
		// what the fields hold, up or down, until a scrub that fit was refused or one that
		// did not was let through.
		$page = static fn (string $text, ?string $next): array => ['ifd', [[256, 4, pack('V', 1)], [270, 2, $text . "\0"]], $next];
		$bytes = ContainerFixtures::tiff(['P0' => $page(str_repeat('a', 99), 'P1'), 'P1' => $page(str_repeat('b', 99), 'P2'), 'P2' => $page(str_repeat('c', 99), 'P3'), 'P3' => $page(str_repeat('d', 99), null)]);
		TImageFile::setMaxFileSize(250);
		try {
			$document = TTIFF::fromStreamLazy(TestIOHelper::dataResource($bytes))->getEXIF()->getTiff();
			[$p0, $p1, $p2, $p3] = $document->getIfds();
			$held = static function () use ($document): int {
				$tags = [];
				foreach ($document->getAllIfds() as $ifd) {
					foreach ($ifd->getTags() as $tag) {
						$tags[spl_object_id($tag)] = $tag->getHeldBytes();
					}
				}
				return array_sum($tags);
			};
			$steps = [];
			$counted = new \ReflectionProperty(TTIFFDocument::class, '_heldBytes');
			$step = static function (string $name, callable $change) use (&$steps, $document, $held, $counted): void {
				try {
					$change();
				} catch (TIOException $e) {
					$name .= ' refused';
				} catch (\Error $e) {
					$name .= ' not made';   // a step before it was refused
				}
				$steps[] = [$name, $counted->getValue($document), $held()];
			};
			$step('read', static fn () => null);
			$step('grown', static fn () => $p2->getTag(270)->setValues(str_repeat('x', 50)));
			$step('shrunk', static fn () => $p2->getTag(270)->setValues(str_repeat('x', 10)));
			$step('removed', static fn () => $p2->removeTag(270));
			$step('new', static fn () => $p2->setTagValues(305, TTIFFDataType::Ascii, str_repeat('s', 30)));
			$step('own', static fn () => $p2->setTag($p2->getTag(305)));
			$step('moved', static fn () => $p3->setTag($p2->removeTag(305)));
			$step('copied', static function () use ($p0, $p3): void {
				$copy = clone $p3->getTag(305);
				$copy->setValues(str_repeat('q', 20));
				$p0->setTag($copy);
			});
			$step('shared', static fn () => $p1->setTag($p0->getTag(305)));
			$without = [$document->getHeldWithout(array_filter([$p1->getTag(305)])), $document->getHeldWithout([$p1->getTag(270)])];
			$step('shared replaced', static fn () => $p0->setTagValues(305, TTIFFDataType::Ascii, str_repeat('r', 3)));
			$step('left one', static fn () => $p0->removeTag(305));
			$step('left both', static fn () => $p1->removeTag(305));
			$step('page gone', static fn () => $document->removeIfd(0));
			$step('gone page changed', static fn () => $p0->removeTag(270));
			$step('too long', static fn () => $p3->getTag(305)->setValues(str_repeat('z', 300)));
			$step('left in the source', static fn () => $p3->getTag(305)->setDeferredValue($p3->getTag(270)->getDeferredValue(), false));
			$d = new TTIFFIfd();
			$d->setTagValues(270, TTIFFDataType::Ascii, str_repeat('e', 40));
			$d->setTag($p3->getTag(256));
			$e = new TTIFFIfd();
			$e->setTag($d->getTag(270));
			$pointer = new TTIFFTag(330, TTIFFDataType::ULong, [0, 0, 0]);
			$pointer->setSubIfds([$d, $d, $e]);
			$step('pointer given', static fn () => $p3->setTag($pointer));
			$f = new TTIFFIfd();
			$f->setTagValues(305, TTIFFDataType::Ascii, str_repeat('f', 20));
			$step('pointer renamed', static fn () => $pointer->setSubIfds([$e, $f]));
			$step('pointer removed', static fn () => $p3->removeTag(330));
			$step('settled', static fn () => $document->settleHeld());
			$step('pointer given again', static fn () => $p3->setTag($pointer));
			$step('pointer removed again', static fn () => $p3->removeTag(330));
			$step('held past what is counted', static fn () => $p1->getTag(270)->setValues(str_repeat('y', 199)));
			$step('settled again', static fn () => $document->settleHeld());
			$copy = clone $p3;
			$copy->setTagValues(305, TTIFFDataType::Ascii, str_repeat('c', 30));
			$step('page copied', static fn () => $document->addIfd($copy));
			$step('page empty', static fn () => $document->addIfd(new TTIFFIfd()));
			// A field given to another document's directory is that document's to count.
			$other = TTIFF::fromStreamLazy(TestIOHelper::dataResource($bytes))->getEXIF()->getTiff();
			[$o0] = $other->getIfds();
			$step('taken', static fn () => $o0->setTag($copy->getTag(305)));
			$step('taken away', static fn () => $copy->removeTag(305));
			$step('settled after it', static fn () => $document->settleHeld());
			$without[] = $other->getHeldWithout([$o0->getTag(305)]);
			$without[] = $document->getHeldWithout([$o0->getTag(305)]);
			$step('given back', static fn () => $copy->setTag($o0->getTag(305)));
			$step('taken again', static fn () => $o0->setTag($copy->getTag(305)));
			$step('replaced', static fn () => $copy->setTagValues(305, TTIFFDataType::Ascii, str_repeat('n', 15)));
			$step('settled at last', static fn () => $document->settleHeld());
			$without[] = $document->getHeldWithout([$o0->getTag(305)]);
			$without[] = $other->getHeldWithout([$o0->getTag(305)]);
		} finally {
			TImageFile::setMaxFileSize(null);
		}
		// A page removed and a directory that leaves with a pointer are counted until the
		// document is next walked -- by a scrub, a merge, or a value that the count would
		// refuse -- and never less than what is held; a field another document has taken
		// is counted by both while both hold it.
		self::assertSame([[
			['read', 200, 200], ['grown', 250, 250], ['shrunk', 210, 210], ['removed', 200, 200],
			['new', 230, 230], ['own', 230, 230], ['moved', 230, 230], ['copied', 250, 250],
			['shared', 250, 250], ['shared replaced', 250, 250], ['left one', 250, 250], ['left both', 230, 230],
			['page gone', 230, 130], ['gone page changed', 130, 130], ['too long refused', 130, 130],
			['left in the source', 100, 100], ['pointer given', 152, 152], ['pointer renamed', 172, 172],
			['pointer removed', 160, 100], ['settled', 100, 100], ['pointer given again', 172, 172],
			['pointer removed again', 160, 100], ['held past what is counted', 199, 199], ['settled again', 199, 199],
			['page copied', 229, 229], ['page empty', 229, 229], ['taken', 229, 229],
			['taken away', 199, 199], ['settled after it', 199, 199], ['given back', 229, 229],
			['taken again', 229, 229], ['replaced', 214, 214], ['settled at last', 214, 214],
		], [250, 150, 200, 199, 214, 200]], [$steps, $without]);
	}

	public function testARefusedChangePutsBackWhatAFieldCountsWithItsValue()
	{
		// A change that gave a field a longer value and then let go of it was undone, and
		// what the field counted was put back after its value, at the longer length:
		// removed for real, the field then let go of more than the document had counted
		// for it.  What a field counts is what its value holds, put back with it.
		$bytes = ContainerFixtures::tiff(['P0' => ['ifd', [[256, 4, pack('V', 1)], [270, 2, str_repeat('a', 99) . "\0"], [305, 2, str_repeat('s', 49) . "\0"]], null]]);
		$document = TTIFF::fromStreamLazy(TestIOHelper::dataResource($bytes))->getEXIF()->getTiff();
		$ifd = $document->getIfd(0);
		$counted = new \ReflectionProperty(TTIFFDocument::class, '_heldBytes');
		$state = static function () use ($document, $ifd, $counted): array {
			$walked = 0;
			foreach ($ifd->getTags() as $tag) {
				$walked += $tag->getHeldBytes();
			}
			$tag = $ifd->getTag(270);
			return [$counted->getValue($document), $walked, $tag?->getHeld(), $tag?->getHeldBytes()];
		};
		$results = [$state()];
		try {
			TTIFFDocument::keepChanges(static function () use ($ifd): void {
				$ifd->getTag(270)->setValues(str_repeat('b', 300));
				$ifd->removeTag(270);
				throw new \RuntimeException('refused');
			});
		} catch (\RuntimeException $e) {
			$results[] = $state();
		}
		$ifd->removeTag(270);
		$document->settleHeld();
		$results[] = $state();
		self::assertSame([[150, 150, 100, 100], [150, 150, 100, 100], [50, 50, null, null]], $results);
	}

	public function testAFieldTwoDocumentsHoldIsCountedByBoth()
	{
		// A field one lazily read document gave another was counted by the one that took
		// it alone, and once that one let it go, by neither: the first grew it past its
		// ceiling and wrote it.  Each document that holds a field counts it, and a value
		// one of them has no room for is refused.
		$page = static fn (string $text, ?string $next): array => ['ifd', [[256, 4, pack('V', 1)], [270, 2, str_repeat($text, 99) . "\0"]], $next];
		$bytes = ContainerFixtures::tiff(['P0' => $page('a', 'P1'), 'P1' => $page('b', null)]);
		TImageFile::setMaxFileSize(250);
		try {
			$p = TTIFF::fromStreamLazy(TestIOHelper::dataResource($bytes))->getEXIF()->getTiff();
			$q = TTIFF::fromStreamLazy(TestIOHelper::dataResource($bytes))->getEXIF()->getTiff();
			$counted = new \ReflectionProperty(TTIFFDocument::class, '_heldBytes');
			$results = [];
			$step = static function (string $name, callable $change) use (&$results, $p, $q, $counted): void {
				try {
					$change();
				} catch (TIOException $e) {
					$name .= ' refused';
				}
				$walked = [];
				foreach ([$p, $q] as $document) {
					$tags = [];
					foreach ($document->getAllIfds() as $ifd) {
						foreach ($ifd->getTags() as $tag) {
							$tags[spl_object_id($tag)] = $tag->getHeldBytes();
						}
					}
					$walked[] = array_sum($tags);
				}
				$results[] = [$name, $counted->getValue($p), $walked[0], $counted->getValue($q), $walked[1]];
			};
			$field = $p->getIfd(0)->getTag(270);
			$step('q lets go of its own', static function () use ($q): void {
				$q->getIfd(0)->removeTag(270);
				$q->getIfd(1)->removeTag(270);
			});
			$step('q takes the field of p', static fn () => $q->getIfd(0)->setTag($field));
			$step('grown through q', static fn () => $field->setValues(str_repeat('c', 200)));
			$step('a little through q', static fn () => $field->setValues(str_repeat('c', 140)));
			$step('q lets go of it', static fn () => $q->getIfd(0)->removeTag(270));
			$step('grown through p', static fn () => $field->setValues(str_repeat('d', 200)));
		} finally {
			TImageFile::setMaxFileSize(null);
		}
		self::assertSame([
			['q lets go of its own', 200, 200, 0, 0],
			['q takes the field of p', 200, 200, 100, 100],
			['grown through q refused', 200, 200, 100, 100],
			['a little through q', 240, 240, 140, 140],
			['q lets go of it', 240, 240, 0, 0],
			['grown through p refused', 240, 240, 0, 0],
		], $results);
	}

	public function testRemovingThePagesOfALazyFileWalksItOnce()
	{
		// Each page removed walked the whole document to count what it held, and
		// removing every page of a file walked it once a page.  It is walked once, when
		// the count is next asked for.
		$pages = [];
		for ($number = 0; $number < 20; $number++) {
			$pages["P$number"] = ['ifd', [[256, 4, pack('V', 1)], [270, 2, str_repeat('a', 99) . "\0"]], $number < 19 ? 'P' . ($number + 1) : null];
		}
		$document = TCountedExif::scanStream(TestIOHelper::dataResource(ContainerFixtures::tiff($pages)))->getTiff();
		TCountedDocument::$walks = 0;
		for ($number = 19; $number >= 0; $number--) {
			$document->removeIfd($number);
		}
		$walks = TCountedDocument::$walks;
		$document->settleHeld();
		self::assertSame([0, 1, 0], [$walks, TCountedDocument::$walks, (new \ReflectionProperty(TTIFFDocument::class, '_heldBytes'))->getValue($document)]);
	}

	public function testMovingFieldsBetweenLazyFilesWalksNeither()
	{
		// A field given from one lazily read document to another left the first to be
		// walked again before its next value was counted, and a field moved from each
		// page walked the document once a page.  Neither is walked: each counts what it
		// takes and lets go of as it does.
		$pages = [];
		for ($number = 0; $number < 20; $number++) {
			$pages["P$number"] = ['ifd', [[256, 4, pack('V', 1)], [270, 2, str_repeat('a', 99) . "\0"]], $number < 19 ? 'P' . ($number + 1) : null];
		}
		$bytes = ContainerFixtures::tiff($pages);
		TImageFile::setMaxFileSize(100 * 20 + 50);
		try {
			$p = TCountedExif::scanStream(TestIOHelper::dataResource($bytes))->getTiff();
			$q = TCountedExif::scanStream(TestIOHelper::dataResource($bytes))->getTiff();
			TCountedDocument::$walks = 0;
			foreach ($p->getIfds() as $number => $ifd) {
				$q->getIfd($number)->removeTag(270);
				$q->getIfd($number)->setTag($ifd->getTag(270));
				$ifd->removeTag(270);
				$ifd->setTagValues(270, TTIFFDataType::Ascii, str_repeat('b', 99) . "\0");
			}
			$counted = new \ReflectionProperty(TTIFFDocument::class, '_heldBytes');
			self::assertSame([0, 2000, 2000], [TCountedDocument::$walks, $counted->getValue($p), $counted->getValue($q)]);
		} finally {
			TImageFile::setMaxFileSize(null);
		}
	}

	public function testWhatALazyScrubKeepsToPutBackCostsLittleBesideTheScrub()
	{
		// A lazy scrub keeps what it changes, to put back where it is refused, and kept a
		// copy of each field it corrected: a file of 2,000 pages whose every field a scrub
		// cut held four times what a scrub of the file read whole held, and under a limit
		// of 128M one inside every ceiling ended the process.  It keeps what changed, as
		// little as it can be held in.
		$limit = (string) ini_set('memory_limit', '-1');
		try {
			$ids = [259, 262, 266, 274, 277, 284, 290, 296];
			$pages = [];
			for ($number = 0; $number < 20; $number++) {
				$fields = [[256, 4, pack('V', 1)], [257, 4, pack('V', 1)]];
				foreach ($ids as $id) {
					$fields[] = [$id, 3, pack('v3', 1, 1, 1)];
				}
				$pages["P$number"] = ['ifd', $fields, $number < 19 ? 'P' . ($number + 1) : null];
			}
			$bytes = ContainerFixtures::tiff($pages);
			$peaks = [];
			foreach ([false, true, false, true] as $lazy) {
				$tiff = $lazy ? TTIFF::fromStreamLazy(TestIOHelper::dataResource($bytes)) : TTIFF::fromString($bytes);
				gc_collect_cycles();
				memory_reset_peak_usage();
				$before = memory_get_usage();
				$removed = $tiff->clearPrivateData();
				$peaks[(int) $lazy] = [$removed, memory_get_peak_usage() - $before];
				unset($tiff);
			}
			self::assertSame([160, 160], [$peaks[0][0], $peaks[1][0]]);
			self::assertLessThan(1.5 * $peaks[0][1], $peaks[1][1], sprintf('a lazy scrub peaked at %d, one of the file read whole at %d', $peaks[1][1], $peaks[0][1]));
		} finally {
			ini_set('memory_limit', $limit);
		}
	}

	public function testAScrubWhoseRecordsThePartCeilingHasNoRoomForIsRefused()
	{
		// What a lazy scrub keeps to put back was counted nowhere.  Each record of what
		// it changed is counted as part of a part, and a scrub the ceiling has no room for
		// is refused, and put back.
		$ids = [259, 262, 266, 274, 277, 284, 290, 296];
		$pages = [];
		for ($number = 0; $number < 10; $number++) {
			$fields = [[256, 4, pack('V', 1)], [257, 4, pack('V', 1)], [315, 2, "Alice\0"]];
			foreach ($ids as $id) {
				$fields[] = [$id, 3, pack('v3', 1, 1, 1)];
			}
			$pages["P$number"] = ['ifd', $fields, $number < 9 ? 'P' . ($number + 1) : null];
		}
		$bytes = ContainerFixtures::tiff($pages);
		$written = static function (TTIFF $tiff): string {
			$handle = fopen('php://memory', 'w+b');
			$tiff->streamTo($handle);
			rewind($handle);
			return stream_get_contents($handle);
		};
		$results = [];
		foreach ([0, null] as $ceiling) {
			$tiff = TTIFF::fromStreamLazy(TestIOHelper::dataResource($bytes));
			$before = $written($tiff);
			TImageFile::setMaxParts($ceiling);
			try {
				$results[] = $tiff->clearPrivateData();
			} catch (TIOException $e) {
				$results[] = 'refused';
			} finally {
				TImageFile::setMaxParts(null);
			}
			$results[] = $written($tiff) === $before;
		}
		self::assertSame(['refused', true, 90, false], $results);
	}

	public function testAScrubKeepsNothingOfTheBlocksItMakes()
	{
		// A scrub reads the Exif block a Photoshop field holds, cleans it and writes the
		// field again, and it kept what it changed in the block to put back: every
		// directory and field of a block the scrub had made, with the packet each held,
		// until the scrub ended.  What the scrub makes is not kept: only the file's own
		// directory, the field it gives up, and the document's lists of what it holds.
		$packet = '<?xpacket begin="" id="W5M0MpCehiHzreSzNTczkc9d"?><x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#"><rdf:Description rdf:about="" xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:creator><rdf:Seq><rdf:li>Alice</rdf:li></rdf:Seq></dc:creator></rdf:Description></rdf:RDF></x:xmpmeta><?xpacket end="w"?>';
		$exif = ContainerFixtures::tiff(['I' => ['ifd', [[256, 4, pack('V', 1)], [315, 2, "Bob\0"], [700, 1, $packet]], null]]);
		$block = '8BIM' . pack('n', 0x0422) . "\0\0" . pack('N', strlen($exif)) . $exif . (strlen($exif) % 2 === 1 ? "\0" : '');
		$bytes = ContainerFixtures::tiff(['P' => ['ifd', [[256, 4, pack('V', 1)], [257, 4, pack('V', 1)], [34377, 1, $block]], null]]);
		$tiff = TRecordedTiff::fromStreamLazy(TestIOHelper::dataResource($bytes));
		self::assertSame([2, ['TTIFFDocument' => 2, 'TTIFFTag' => 1, 'TTIFFIfd' => 1]], [$tiff->clearPrivateData(TPrivacyCategory::Author), TRecordedTiff::$records]);
	}

	public function testAChangeKeepsAValueAsNarrowlyAsItsFormAllows()
	{
		// A change kept each value it replaced as the list it was, and a rational of a
		// list is three hundred bytes: a scrub that cut every field of a file held more to
		// put back than the file.  A list of whole numbers, of pairs of them or of
		// floating-point numbers is kept packed, and comes back the list it was; any
		// other is kept as it is.
		$values = [
			[TTIFFDataType::Float, [1.5, 2.25]],
			[TTIFFDataType::Double, [1.5, 2]],
			[TTIFFDataType::Double, [2, 1.5]],
			[TTIFFDataType::URational, [[1, 2], [3, 4]]],
			[TTIFFDataType::SRational, [[1, 2], [1 => 4, 0 => 3]]],
			[TTIFFDataType::ULong, [1, 70000]],
			[TTIFFDataType::SLong, [-1, 5]],
			[TTIFFDataType::UShort, [1, 2]],
		];
		$document = new TTIFFDocument();
		$ifd = new TTIFFIfd();
		$document->addIfd($ifd);
		foreach ($values as $id => [$type, $list]) {
			$ifd->setTagValues(1000 + $id, $type, $list);
		}
		$kept = [];
		try {
			TTIFFDocument::keepChanges(static function () use ($ifd, $values, &$kept): void {
				foreach ($values as $id => [$type]) {
					$ifd->getTag(1000 + $id)->setValues($type === TTIFFDataType::URational || $type === TTIFFDataType::SRational ? [[7, 8]] : [9]);
				}
				$ifd->getTag(1000)->setPreserveOffset(true);
				$log = (new \ReflectionMethod(TTIFFDocument::class, 'getLog'))->invoke(null)->records;
				for ($at = 0; $at < count($log); $at += 4) {
					$kept[] = is_int($log[$at + 2]) ? gettype($log[$at + 3]) : $log[$at + 2];
				}
				throw new \RuntimeException('put back');
			});
		} catch (\RuntimeException $e) {
		}
		$back = [];
		foreach ($values as $id => [$type, $list]) {
			$tag = $ifd->getTag(1000 + $id);
			$back[] = $tag->getType() === $type && $tag->getValues() === $list;
		}
		self::assertSame([
			['string', 'array', 'array', 'string', 'array', 'string', 'string', 'string', '_preserveOffset'],
			[true, true, true, true, true, true, true, true],
			false,
		], [$kept, $back, $ifd->getTag(1000)->getPreserveOffset()]);
	}

	public function testADirectoryTwoDocumentsHoldIsCountedByBoth()
	{
		// A directory one lazily read document gave another is held by both, and what its
		// fields come to hold is counted by each: a value one of them has no room for is
		// refused, and a field that leaves the directory is let go by both.
		$page = static fn (string $text, ?string $next): array => ['ifd', [[256, 4, pack('V', 1)], [270, 2, str_repeat($text, 99) . "\0"]], $next];
		$bytes = ContainerFixtures::tiff(['P0' => $page('a', 'P1'), 'P1' => $page('b', null)]);
		TImageFile::setMaxFileSize(250);
		try {
			$p = TTIFF::fromStreamLazy(TestIOHelper::dataResource($bytes))->getEXIF()->getTiff();
			$q = TTIFF::fromStreamLazy(TestIOHelper::dataResource($bytes))->getEXIF()->getTiff();
			$counted = new \ReflectionProperty(TTIFFDocument::class, '_heldBytes');
			$results = [];
			$step = static function (string $name, callable $change) use (&$results, $p, $q, $counted): void {
				try {
					$change();
				} catch (TIOException $e) {
					$name .= ' refused';
				}
				$walked = [];
				foreach ([$p, $q] as $document) {
					$tags = [];
					foreach ($document->getAllIfds() as $ifd) {
						foreach ($ifd->getTags() as $tag) {
							$tags[spl_object_id($tag)] = $tag->getHeldBytes();
						}
					}
					$walked[] = array_sum($tags);
				}
				$results[] = [$name, $counted->getValue($p), $walked[0], $counted->getValue($q), $walked[1]];
			};
			$shared = $p->getIfd(1);
			$step('q lets go of its own', static function () use ($q): void {
				$q->getIfd(0)->removeTag(270);
				$q->getIfd(1)->removeTag(270);
			});
			$step('q takes a page of p', static fn () => $q->addIfd($shared));
			$step('grown a little', static fn () => $shared->getTag(270)->setValues(str_repeat('c', 140)));
			$step('grown past p', static fn () => $shared->getTag(270)->setValues(str_repeat('d', 200)));
			$step('q takes it again', static fn () => $q->addIfd($shared));
			$step('let go', static fn () => $shared->removeTag(270));
			$holders = count($shared->getHolders());
		} finally {
			TImageFile::setMaxFileSize(null);
		}
		self::assertSame([
			[
				['q lets go of its own', 200, 200, 0, 0],
				['q takes a page of p', 200, 200, 100, 100],
				['grown a little', 240, 240, 140, 140],
				['grown past p refused', 240, 240, 140, 140],
				['q takes it again', 240, 240, 140, 140],
				['let go', 100, 100, 0, 0],
			],
			2,
		], [$results, $holders]);
	}

	public function testAScrubCountsOnceWhatItKeepsOfAFieldReadWhole()
	{
		// A lazy scrub that rewrites a Photoshop field read whole keeps the field's old
		// bytes to put back, beside the new.  The document counted them as it read them,
		// and does not count them again: counted twice, a scrub the memory held was refused
		// by the ceiling.  Put back, the field is held as it was, and kept as its place in
		// the source, it read from there and a document that no longer needed its source
		// needed it again.  A field removed outside a change is not kept, and still holds
		// its bytes.
		$packet = '<?xpacket begin="" id="W5M0MpCehiHzreSzNTczkc9d"?><x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#"><rdf:Description rdf:about="" xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:creator><rdf:Seq><rdf:li>Alice</rdf:li></rdf:Seq></dc:creator><dc:subject><rdf:Bag><rdf:li>' . str_repeat('k', 6000) . '</rdf:li></rdf:Bag></dc:subject></rdf:Description></rdf:RDF></x:xmpmeta><?xpacket end="w"?>';
		$exif = ContainerFixtures::tiff(['I' => ['ifd', [[256, 4, pack('V', 1)], [315, 2, "Bob\0"], [700, 1, $packet]], null]]);
		$block = '8BIM' . pack('n', 0x0422) . "\0\0" . pack('N', strlen($exif)) . $exif . (strlen($exif) % 2 === 1 ? "\0" : '');
		$bytes = ContainerFixtures::tiff(['P' => ['ifd', [[256, 4, pack('V', 1)], [257, 4, pack('V', 1)], [34377, 1, $block]], null]]);
		$written = static function (TTIFF $tiff): string {
			$handle = fopen('php://memory', 'w+b');
			$tiff->streamTo($handle);
			rewind($handle);
			return stream_get_contents($handle);
		};
		TImageFile::setMaxFileSize(strlen($block) + strlen($block) / 2);
		try {
			$tiff = TTIFF::fromStreamLazy(TestIOHelper::dataResource($bytes));
			$document = $tiff->getEXIF()->getTiff();
			$before = $written($tiff);
			try {
				TTIFFDocument::keepChanges(static function () use ($tiff): void {
					$tiff->clearPrivateData(TPrivacyCategory::Author);
					throw new \RuntimeException('put back');
				});
			} catch (\RuntimeException $e) {
			}
			$walked = 0;
			foreach ($document->getIfd(0)->getTags() as $tag) {
				$walked += $tag->getHeldBytes();
			}
			$results = [
				$written($tiff) === $before,
				(new \ReflectionProperty(TTIFFDocument::class, '_heldBytes'))->getValue($document) === $walked,
				$document->getIfd(0)->getTag(34377)->getDeferredValue(),
				$tiff->clearPrivateData(TPrivacyCategory::Author),
				str_contains($written($tiff), 'Alice'),
				TTIFF::fromStreamLazy(TestIOHelper::dataResource($bytes))->getEXIF()->getTiff()->getIfd(0)->removeTag(34377)->getHeldBytes() === strlen($block),
			];
		} finally {
			TImageFile::setMaxFileSize(null);
		}
		self::assertSame([true, true, null, 2, false, true], $results);
	}

	public function testWhatAChangeKeepsUncountedIsNoMoreThanTheDocumentHeldAsItBegan()
	{
		// A change keeps the values it replaces, and a value the document held as the
		// change began is not counted again: those are kept once, so what is kept and not
		// counted is never more than the document held.  A value the change gave a field
		// and then replaced is counted.  Every held value of three pages is replaced, a
		// field of each page removed, and the values replaced again in a change inside.
		$page = static fn (?string $next): array => ['ifd', [[256, 4, pack('V', 1)], [270, 2, str_repeat('d', 1999) . "\0"], [315, 2, str_repeat('a', 999) . "\0"]], $next];
		$bytes = ContainerFixtures::tiff(['P0' => $page('P1'), 'P1' => $page('P2'), 'P2' => $page(null)]);
		$document = TTIFF::fromStreamLazy(TestIOHelper::dataResource($bytes))->getEXIF()->getTiff();
		$held = (new \ReflectionProperty(TTIFFDocument::class, '_heldBytes'))->getValue($document);
		$found = [];
		try {
			TTIFFDocument::keepChanges(static function () use ($document, &$found): void {
				foreach ($document->getIfds() as $ifd) {
					$ifd->getTag(270)->setValues(str_repeat('e', 2999) . "\0");
					$ifd->removeTag(315);
				}
				TTIFFDocument::keepChanges(static function () use ($document): void {
					foreach ($document->getIfds() as $ifd) {
						$ifd->getTag(270)->setValues(str_repeat('f', 499) . "\0");   // kept again, and counted
					}
				});
				$log = (new \ReflectionMethod(TTIFFDocument::class, 'getLog'))->invoke(null)->records;
				$kept = 0;
				for ($at = 0; $at < count($log); $at += 4) {
					if ($log[$at + 1] instanceof TTIFFTag && is_string($log[$at + 3])) {
						$kept += strlen($log[$at + 3]);   // a value replaced
					} elseif ($log[$at + 1] instanceof TTIFFIfd && $log[$at + 3] instanceof TTIFFTag && $log[$at + 1]->getTag($log[$at + 2]) === null) {
						$kept += $log[$at + 3]->getHeldBytes();   // a field removed
					}
				}
				$counted = (new \ReflectionMethod(TTIFFDocument::class, 'getLog'))->invoke(null)->keepers[spl_object_id($document)][1];
				$found = [$kept - $counted, $counted];
				throw new \RuntimeException('put back');
			});
		} catch (\RuntimeException $e) {
		}
		self::assertSame([[3 * 3000, 3 * 3000], 3 * 3000], [$found, $held]);
	}

	public function testAChangeCountsWhatItKeepsOfAFieldADocumentWasGivenDuringIt()
	{
		// A field a document came to hold during a change was not counted by it as it was
		// read, and what the change keeps of its value is counted; what it keeps of a
		// value the document held as the change began is not.
		$bytes = ContainerFixtures::tiff(['P0' => ['ifd', [[256, 4, pack('V', 1)], [270, 2, str_repeat('d', 1999) . "\0"], [315, 2, str_repeat('a', 999) . "\0"]], null]]);
		$p = TTIFF::fromStreamLazy(TestIOHelper::dataResource($bytes))->getEXIF()->getTiff();
		$q = TTIFF::fromStreamLazy(TestIOHelper::dataResource($bytes))->getEXIF()->getTiff();
		$counted = null;
		TTIFFDocument::keepChanges(static function () use ($p, $q, &$counted): void {
			$p->getIfd(0)->setTag($q->getIfd(0)->getTag(315));
			$p->getIfd(0)->getTag(315)->setValues("b\0\0\0\0\0");
			$p->getIfd(0)->getTag(270)->setValues("c\0\0\0\0\0");
			$counted = (new \ReflectionMethod(TTIFFDocument::class, 'getLog'))->invoke(null)->keepers[spl_object_id($p)][1];
		});
		// Once the change is made, nothing is changed by one in progress.
		self::assertSame([1000, false], [$counted, $p->getIfd(0)->getTag(315)->getIsChanged()]);
	}

	public function testACopyMadeDuringAChangeCountsWhatItsOwnFieldsHold()
	{
		// What a change keeps of the values of a document that came to be during the change
		// around it is counted with what that document holds, and is no part of a copy of
		// it: counted in the copy as well, the copy came nearer its ceiling by bytes that
		// nothing holds for it.
		$bytes = ContainerFixtures::tiff(['P0' => ['ifd', [[256, 4, pack('V', 1)], [270, 2, str_repeat('d', 29) . "\0"], [305, 2, str_repeat('s', 49) . "\0"]], null]]);
		$document = TTIFF::fromStreamLazy(TestIOHelper::dataResource($bytes))->getEXIF()->getTiff();
		$counted = [];
		TTIFFDocument::keepChanges(static function () use ($document, &$counted): void {
			$made = clone $document;
			TTIFFDocument::keepChanges(static function () use ($made, &$counted): void {
				$made->getIfd(0)->getTag(305)->setValues("t\0");   // held in its field, and its old value by the change
				$copy = clone $made;
				$counted = array_map((new \ReflectionProperty(TTIFFDocument::class, '_heldBytes'))->getValue(...), [$made, $copy]);
			});
		});
		self::assertSame([80, 30], $counted);
	}

	public function testARollbackLeavesEachValueHeldOrLeftInTheSourceAsItWas()
	{
		// A value held before a change is held once the change is put back, and one left
		// in the source is left there, in the byte order of the file: held values came
		// back as places in the source, and a file whose source then changed was written
		// with the source's new bytes.
		$text = str_repeat('a', 1100) . "\0";
		$numbers = range(1, 600);
		$bytes = "MM\0*" . pack('N', 8) . pack('n', 3)
			. pack('nnNN', 256, TTIFFDataType::ULong, 1, 1)
			. pack('nnNN', 305, TTIFFDataType::Ascii, strlen($text), 50)
			. pack('nnNN', 65000, TTIFFDataType::UShort, count($numbers), 1152)
			. pack('N', 0) . $text . "\0" . pack('n*', ...$numbers);
		TImageFile::setMaxFileSize(1500);
		try {
			$tiff = TTIFF::fromStreamLazy(TestIOHelper::dataResource($bytes));
			$ifd = $tiff->getEXIF()->getTiff()->getIfd(0);
			$before = [$ifd->getTag(305)->getDeferredValue() === null, $ifd->getTag(65000)->getDeferredValue() !== null];
			try {
				TTIFFDocument::keepChanges(static function () use ($ifd): void {
					$ifd->getTag(305)->setDeferredValue($ifd->removeTag(65000)->getDeferredValue(), true);
					throw new \RuntimeException('put back');
				});
			} catch (\RuntimeException $e) {
			}
			$after = [$ifd->getTag(305)->getDeferredValue() === null, $ifd->getTag(65000)->getDeferredValue() !== null];
			$values = [$ifd->getTag(305)->getValues() === $text, $ifd->getTag(65000)->getValues() === $numbers];
		} finally {
			TImageFile::setMaxFileSize(null);
		}
		self::assertSame([[true, true], [true, true], [true, true]], [$before, $after, $values]);
	}

	public function testAFieldAnotherDocumentWasGivenStaysHeldThroughAScrubOfTheFirst()
	{
		// A scrub that removed a field from its directory let go of the value it held, so
		// that the document the field had been given read it from the source of the one
		// it came from, and could not be written once that source was closed.  A change
		// that is made changes nothing of how a value is held.
		$page = ['ifd', [[256, 4, pack('V', 1)], [270, 2, str_repeat('d', 2999) . "\0"]], null];
		$bytes = ContainerFixtures::tiff(['P0' => $page]);
		$p = TTIFF::fromStreamLazy(TestIOHelper::dataResource($bytes));
		$q = TTIFF::fromStreamLazy(TestIOHelper::dataResource($bytes));
		$field = $p->getEXIF()->getTiff()->getIfd(0)->getTag(270);
		$q->getEXIF()->getTiff()->getIfd(0)->setTag($field);
		$removed = $p->clearPrivateData();
		self::assertSame([true, null, 3000], [$removed > 0, $field->getDeferredValue(), strlen($field->getValues())]);
	}

	public function testAValueTwoPagesShareIsWrittenAsItWasOnceAChangeIsPutBack()
	{
		// A field read whole that two pages hold is written a copy each.  Put back as its
		// place in the source, it was written once, and the file was shorter than it had
		// been before the change.
		$text = str_repeat('s', 1999) . "\0";
		$bytes = 'II*' . "\0" . pack('V', 8)
			. pack('v', 2) . pack('vvVV', 256, TTIFFDataType::ULong, 1, 1) . pack('vvVV', 270, TTIFFDataType::Ascii, strlen($text), 50) . pack('V', 38)
			. pack('v', 1) . pack('vvVV', 256, TTIFFDataType::ULong, 1, 1) . pack('V', 0)
			. $text;
		$written = static function (TTIFF $tiff): string {
			$handle = fopen('php://memory', 'w+b');
			$tiff->streamTo($handle);
			rewind($handle);
			return stream_get_contents($handle);
		};
		$tiff = TTIFF::fromStreamLazy(TestIOHelper::dataResource($bytes));
		$document = $tiff->getEXIF()->getTiff();
		$document->getIfd(1)->setTag($document->getIfd(0)->getTag(270));
		$before = $written($tiff);
		try {
			TTIFFDocument::keepChanges(static function () use ($document): void {
				$document->getIfd(0)->removeTag(270);
				$document->getIfd(1)->removeTag(270);
				throw new \RuntimeException('put back');
			});
		} catch (\RuntimeException $e) {
		}
		self::assertSame([strlen($before), true], [strlen($written($tiff)), $written($tiff) === $before]);
	}

	public function testARollbackWritesADirectoryInTheOrderOfItsIds()
	{
		// A change that gave a directory a field below its last, which leaves it to be put
		// in order, and removed another put back the order as it had been before the field
		// it removed was put back: the directory was written with that field last.
		$bytes = ContainerFixtures::tiff(['P0' => ['ifd', [[256, 4, pack('V', 1)], [257, 4, pack('V', 1)], [259, 3, pack('v', 1) . "\0\0"], [262, 3, pack('v', 1) . "\0\0"]], null]]);
		$written = static function (TTIFF $tiff): string {
			$handle = fopen('php://memory', 'w+b');
			$tiff->streamTo($handle);
			rewind($handle);
			return stream_get_contents($handle);
		};
		$tiff = TTIFF::fromStreamLazy(TestIOHelper::dataResource($bytes));
		$ifd = $tiff->getEXIF()->getTiff()->getIfd(0);
		$before = $written($tiff);
		try {
			TTIFFDocument::keepChanges(static function () use ($ifd): void {
				$ifd->setTagValues(254, TTIFFDataType::ULong, [0]);
				$ifd->removeTag(259);
				throw new \RuntimeException('put back');
			});
		} catch (\RuntimeException $e) {
		}
		self::assertSame([[256, 257, 259, 262], true], [array_keys($ifd->getTags()), $written($tiff) === $before]);
	}

	public function testADroppedDocumentIsNotKeptByTheFieldsAnotherWasGiven()
	{
		// A field given to another document's directory named the document it came from
		// among those that count it, and so kept that document, with all it read and its
		// source, for as long as the field lived.  It names them weakly.
		$bytes = ContainerFixtures::tiff(['P0' => ['ifd', [[256, 4, pack('V', 1)], [270, 2, str_repeat('e', 99) . "\0"]], null]]);
		$q = TTIFF::fromStreamLazy(TestIOHelper::dataResource($bytes))->getEXIF()->getTiff();
		$gone = [];
		for ($number = 0; $number < 4; $number++) {
			$p = TTIFF::fromStreamLazy(TestIOHelper::dataResource($bytes))->getEXIF()->getTiff();
			$q->addIfd($p->getIfd(0));
			$q->getIfd(0)->setTag($p->getIfd(0)->getTag(270));
			$gone[] = \WeakReference::create($p);
			unset($p);
		}
		gc_collect_cycles();
		$alive = count(array_filter($gone, static fn (\WeakReference $reference): bool => $reference->get() !== null));
		self::assertSame([0, 1], [$alive, count($q->getIfd(0)->getTag(270)->getHolders())]);
	}

	public function testACopyOfADocumentCountsWhatItsOwnFieldsHold()
	{
		// A copy shared the directories, and what was done to it was counted, and done, in
		// the document it was made of.  Its directories and fields are its own: a field two
		// directories hold is one field in the copy as well, a directory two fields name is
		// one directory, and a value left in the source stays there.
		$page = static fn (string $text, ?string $next, array $more = []): array => ['ifd', [[256, 4, pack('V', 1)], [270, 2, $text . "\0"], ...$more], $next];
		$bytes = ContainerFixtures::tiff([
			'P0' => $page(str_repeat('a', 99), 'P1', [[34665, 4, ['@', 'E']]]),
			'P1' => $page(str_repeat('b', 99), 'P2', [[34665, 4, ['@', 'E']]]),
			'P2' => $page(str_repeat('c', 299), null),
			'E' => ['ifd', [[42033, 2, str_repeat('n', 49) . "\0"]], null],
		]);
		$written = static function (TTIFFDocument $document): string {
			$handle = TestIOHelper::memoryResource();
			$document->streamTo($handle);
			return TestIOHelper::contents($handle);
		};
		$counted = new \ReflectionProperty(TTIFFDocument::class, '_heldBytes');
		TImageFile::setMaxFileSize(299);
		try {
			$document = TTIFF::fromStreamLazy(TestIOHelper::dataResource($bytes))->getEXIF()->getTiff();
			$document->getIfd(2)->setTag($document->getIfd(0)->getTag(256));   // a field two directories hold
			$before = [$written($document), $counted->getValue($document)];
			$copy = clone $document;
			$shape = static fn (TTIFFDocument $tiff): array => [
				count($tiff->getAllIfds()),
				$tiff->getIfd(2)->getTag(256) === $tiff->getIfd(0)->getTag(256),
				$tiff->getIfd(0)->getTag(34665)->getNamedIfds() === $tiff->getIfd(1)->getTag(34665)->getNamedIfds(),
				$tiff->getIfd(2)->getTag(270)->getDeferredValue() !== null,
			];
			self::assertSame([[4, true, true, true], [4, true, true, true]], [$shape($document), $shape($copy)]);
			self::assertSame($before, [$written($copy), $counted->getValue($copy)]);

			$copy->getIfd(0)->removeTag(270);
			$copy->getIfd(0)->getTag(34665)->getNamedIfds()[0]->removeTag(42033);
			$copy->settleHeld();
			self::assertSame($before, [$written($document), $counted->getValue($document)]);
			self::assertSame($before[1] - 150, $counted->getValue($copy));
			self::assertSame([], array_uintersect($document->getAllIfds(), $copy->getAllIfds(), static fn (object $a, object $b): int => spl_object_id($a) <=> spl_object_id($b)));
			// The copy is held to its own ceiling, by what it holds.
			$copy->getIfd(0)->setTagValues(270, TTIFFDataType::Ascii, str_repeat('x', 100));
			self::assertSame([$before[1], $before[1] - 50], [$counted->getValue($document), $counted->getValue($copy)]);
		} finally {
			TImageFile::setMaxFileSize(null);
		}
	}

	public function testACopyOfADocumentIsToldFromAnotherThatHoldsItsDirectory()
	{
		// What a change keeps is counted by the document that was changed, and a copy knows
		// the one it was made of by the directories they share: not by the first of them alone,
		// which another document may hold as well.
		$bytes = ContainerFixtures::tiff(['P0' => ['ifd', [[256, 4, pack('V', 1)], [270, 2, str_repeat('a', 99) . "\0"]], null]]);
		$open = static fn (): TTIFFDocument => TTIFF::fromStreamLazy(TestIOHelper::dataResource($bytes))->getEXIF()->getTiff();
		$first = $open();
		$second = $open();
		$second->removeIfd(0);
		$second->addIfd($first->getIfd(0));
		$second->addIfd($open()->getIfd(0));
		$second->settleHeld();
		$counted = new \ReflectionProperty(TTIFFDocument::class, '_heldBytes');
		$seen = [];
		TTIFFDocument::keepChanges(static function () use ($first, $second, $counted, &$seen): void {
			$second->getIfd(1)->getTag(270)->setValues('b');
			$copy = clone $second;
			$copy->settleHeld();
			$seen = [$counted->getValue($copy), $copy->getIfd(0) === $first->getIfd(0)];
		});
		self::assertSame([100, false], $seen);
	}

	public function testACopyMadeDuringAChangeIsNoPartOfIt()
	{
		// What a change keeps of the values it replaces is counted by the document they are
		// of.  A copy made meanwhile counts what its own fields hold and none of that, and
		// outlives the change as it was made, whether the change is made or put back.
		$bytes = ContainerFixtures::tiff(['P0' => ['ifd', [[256, 4, pack('V', 1)], [270, 2, str_repeat('a', 99) . "\0"], [305, 2, str_repeat('s', 49) . "\0"]], null]]);
		$counted = new \ReflectionProperty(TTIFFDocument::class, '_heldBytes');
		$seen = [];
		foreach ([true, false] as $made) {
			$document = TTIFF::fromStreamLazy(TestIOHelper::dataResource($bytes))->getEXIF()->getTiff();
			$untouched = clone $document;
			$copy = null;
			try {
				TTIFFDocument::keepChanges(static function () use ($document, $made, &$copy): void {
					$document->getIfd(0)->getTag(270)->setValues(str_repeat('b', 30));
					$copy = clone $document;
					$copy->getIfd(0)->removeTag(305);
					$copy->settleHeld();
					if (!$made) {
						throw new \RuntimeException('put back');
					}
				});
			} catch (\RuntimeException) {
			}
			$document->settleHeld();
			$seen[] = [$counted->getValue($document), $counted->getValue($copy), $counted->getValue($untouched), $document->getIfd(0)->getTag(270)->getValues()[0], $copy->getIfd(0)->getTag(270)->getValues(), $copy->getIfd(0)->hasTag(305), $document->getIfd(0)->hasTag(305)];
		}
		self::assertSame([
			[80, 30, 150, 'b', str_repeat('b', 30), false, true],
			[150, 30, 150, 'a', str_repeat('b', 30), false, true],
		], $seen);
		// One of a document with no directory is a document with none.
		self::assertSame([], (clone new TTIFFDocument())->getIfds());
	}

	public function testACopyOfADocumentWithBlocksThatCannotBeToldApartHasThemToo()
	{
		$bytes = ContainerFixtures::tiff(['P0' => ['ifd', [[256, 4, pack('V', 1)], [273, 4, pack('V', 8)]], 'P1'], 'P1' => ['ifd', [[256, 4, pack('V', 1)], [324, 4, pack('V', 8)]], null]]);
		$document = TTIFFDocument::fromString($bytes);
		$document->removeIfd(1);     // what has left the document is not the copy's either
		$copy = clone $document;
		self::assertSame([$copy->getIfd(0), 273], array_slice($copy->getUnplacedBlocks()[0], 0, 2));
		self::assertCount(1, $copy->getUnplacedBlocks());
		self::assertSame([1, 0, 1], [$copy->removeUnplacedBlocks(), count($copy->getUnplacedBlocks()), count($document->getUnplacedBlocks())]);
		self::assertTrue($document->getIfd(0)->hasTag(273));
	}

	public function testADocumentThatTakesTheIdOfOneGoneDoesNotHoldItsFields()
	{
		// A field names the documents that hold it weakly, by object id, and a document
		// made once one of them is gone may be given its id: it holds none of the field.
		$bytes = ContainerFixtures::tiff(['P0' => ['ifd', [[256, 4, pack('V', 1)], [270, 2, str_repeat('e', 99) . "\0"]], null]]);
		$q = TTIFF::fromStreamLazy(TestIOHelper::dataResource($bytes))->getEXIF()->getTiff();
		$p = TTIFF::fromStreamLazy(TestIOHelper::dataResource($bytes))->getEXIF()->getTiff();
		$field = $p->getIfd(0)->getTag(270);
		$q->getIfd(0)->setTag($field);
		$id = spl_object_id($p);
		unset($p);
		gc_collect_cycles();
		$made = [];
		do {
			$made[] = new TTIFFDocument();
		} while (spl_object_id(end($made)) !== $id && count($made) < 64);
		self::assertSame([$id, 0, 1, [$q]], [spl_object_id(end($made)), $field->getUsesIn(end($made)), $field->getUsesIn($q), $field->getHolders()]);
	}

	public function testAChangePutsBackWhatAnInnerChangeDidToWhatItMade()
	{
		// A change inside another that was put back left what it had done to a directory
		// the other had made, where the other went on: none of the changes kept what was
		// made since the outermost began.  A change keeps everything but what it made.
		$bytes = ContainerFixtures::tiff(['P0' => ['ifd', [[256, 4, pack('V', 1)], [257, 4, pack('V', 1)], [315, 2, "Old\0"]], null]]);
		$document = TTIFF::fromStreamLazy(TestIOHelper::dataResource($bytes))->getEXIF()->getTiff();
		$results = [];
		TTIFFDocument::keepChanges(static function () use ($document, &$results): void {
			$made = new TTIFFIfd();
			$made->setTagValues(256, TTIFFDataType::ULong, [1]);
			$made->setTagValues(315, TTIFFDataType::Ascii, "New\0");
			$document->addIfd($made);
			try {
				TTIFFDocument::keepChanges(static function () use ($document, $made): void {
					$document->getIfd(0)->removeTag(315);
					$made->removeTag(315);
					throw new \RuntimeException('put back');
				});
			} catch (\RuntimeException $e) {
			}
			$results = [$document->getIfd(0)->getTagValue(315), $made->getTagValue(315)];
		});
		self::assertSame(['Old', 'New'], $results);
	}

	public function testAChangeInsideAnotherCostsWhatItTakesOffTheLog()
	{
		// A change inside another took its records off the log by splicing it, which made
		// the whole log again, the records of every change around it with it, and held it
		// twice while it did: even a change that took nothing off.  The log is shortened
		// only where a change takes records off it, and by those alone.
		$bytes = ContainerFixtures::tiff(['P0' => ['ifd', [[256, 4, pack('V', 1)], [257, 4, pack('V', 1)]], null]]);
		$document = TTIFF::fromStreamLazy(TestIOHelper::dataResource($bytes))->getEXIF()->getTiff();
		TCutLogDocument::$cuts = [];
		TCutLogDocument::keepChanges(static function () use ($document): void {
			$document->addIfd(new TTIFFIfd());
			for ($i = 0; $i < 100; $i++) {
				$document->getIfd(0)->setTagValues(60000 + $i, TTIFFDataType::Ascii, "x\0");
			}
			for ($i = 0; $i < 20; $i++) {
				TCutLogDocument::keepChanges(static fn () => null);
			}
			for ($i = 0; $i < 3; $i++) {
				TCutLogDocument::keepChanges(static fn () => $document->addIfd(new TTIFFIfd()));
			}
			try {
				TCutLogDocument::keepChanges(static function () use ($document): void {
					$document->getIfd(0)->setTagValues(270, TTIFFDataType::Ascii, "y\0");
					throw new \RuntimeException('put back');
				});
			} catch (\RuntimeException $e) {
			}
		});
		self::assertSame([4, 4, 4, 12], TCutLogDocument::$cuts);
	}

	public function testAChangeInsideAnotherLetsGoOfWhatTheOtherKeptWhole()
	{
		// Every change inside a change kept whole what it changed, though the change
		// around had kept it already and puts it back last: a file scrubbed 7,000 times in
		// one change was a fatal error at 128 MB.  What it keeps first is kept for the
		// change around it, and put back by either.
		$bytes = ContainerFixtures::tiff(['P0' => ['ifd', [[256, 4, pack('V', 1)], [257, 4, pack('V', 1)]], null]]);
		$first = TTIFF::fromStreamLazy(TestIOHelper::dataResource($bytes))->getEXIF()->getTiff();
		$second = TTIFF::fromStreamLazy(TestIOHelper::dataResource($bytes))->getEXIF()->getTiff();
		$add = static function (TTIFFDocument $document): void {
			TTIFFDocument::keepChanges(static fn () => $document->addIfd(new TTIFFIfd()));
		};
		$results = [];
		try {
			TTIFFDocument::keepChanges(static function () use ($first, $second, $add, &$results): void {
				$first->addIfd(new TTIFFIfd());
				try {
					TTIFFDocument::keepChanges(static function () use ($first, $second, $add): void {
						$add($first);
						$second->addIfd(new TTIFFIfd());
						throw new \RuntimeException('put back');
					});
				} catch (\RuntimeException $e) {
				}
				$results[] = [count($first->getIfds()), count($second->getIfds())];
				TTIFFDocument::keepChanges(static function () use ($first, $second, $add): void {
					$add($first);
					$second->addIfd(new TTIFFIfd());
				});
				for ($i = 0; $i < 3; $i++) {
					$add($first);
				}
				$log = (new \ReflectionMethod(TTIFFDocument::class, 'getLog'))->invoke(null)->records;
				$whole = 0;
				for ($at = 0; $at < count($log); $at += 4) {
					$whole += $log[$at + 1] === null ? 1 : 0;
				}
				$results[] = [count($first->getIfds()), count($second->getIfds()), $whole];
				throw new \RuntimeException('put back');
			});
		} catch (\RuntimeException $e) {
		}
		$results[] = [count($first->getIfds()), count($second->getIfds())];
		self::assertSame([[2, 1], [6, 2, 2], [1, 1]], $results);
	}

	public function testAChangeLetsGoOfWhatItMadeAndReplaced()
	{
		// A field a change made and then replaced, and a directory it made and then
		// removed, were kept to put back until the change ended, though putting it back
		// drops them: a field of 1 MB given to a page 150 times was a fatal error at
		// 128 MB.  What a change around it made is kept, and put back.
		$bytes = ContainerFixtures::tiff(['P0' => ['ifd', [[256, 4, pack('V', 1)], [257, 4, pack('V', 1)]], null]]);
		$document = TTIFF::fromStreamLazy(TestIOHelper::dataResource($bytes))->getEXIF()->getTiff();
		$results = [];
		TTIFFDocument::keepChanges(static function () use ($document, &$results): void {
			$fields = [];
			for ($i = 0; $i < 5; $i++) {
				$fields[] = \WeakReference::create($document->getIfd(0)->setTagValues(60000, TTIFFDataType::Ascii, str_repeat(chr(97 + $i), 1000) . "\0"));
			}
			$made = new TTIFFIfd();
			$made->setTagValues(256, TTIFFDataType::ULong, [1]);
			$document->addIfd($made);
			$directory = \WeakReference::create($made);
			unset($made);
			$document->removeIfd(1);
			$document->settleHeld();
			$outer = $document->getIfd(0)->getTag(60000);
			try {
				TTIFFDocument::keepChanges(static function () use ($document): void {
					$document->getIfd(0)->setTagValues(60000, TTIFFDataType::Ascii, "x\0");
					throw new \RuntimeException('put back');
				});
			} catch (\RuntimeException $e) {
			}
			gc_collect_cycles();
			$results = [
				count(array_filter($fields, static fn (\WeakReference $field): bool => $field->get() !== null)),
				$directory->get() === null,
				$document->getIfd(0)->getTag(60000) === $outer,
			];
		});
		self::assertSame([1, true, true], $results);
	}

	public function testValuesLeftInTheSourceThatNameTheSameBytesAreWrittenOnce()
	{
		// Two pages that name one long value, left in the source, wrote it once for each.
		$page = static fn (int $next): string => pack('v', 2) . pack('vvVV', 256, 4, 1, 1) . pack('vvVV', 270, 2, 3000, 68) . pack('V', $next);
		$bytes = "II*\0" . pack('V', 8) . $page(38) . $page(0) . str_repeat('X', 2999) . "\0";
		$results = [];
		// None held, then the first held and the others left in the source.
		foreach ([2999, 3020] as $ceiling) {
			TImageFile::setMaxFileSize($ceiling);
			try {
				$lazy = TTIFF::fromStreamLazy(TestIOHelper::dataResource($bytes));
				$held = $lazy->getEXIF()->getTiff()->getIfd(0)->getTag(270)->getDeferredValue() === null;
				$target = TestIOHelper::memoryResource();
				$lazy->streamTo($target);
			} finally {
				TImageFile::setMaxFileSize(null);
			}
			$written = TestIOHelper::contents($target);
			$results[] = [$held, substr_count($written, str_repeat('X', 100)), TTIFF::fromString($written)->getEXIF()->getTiff()->getIfd(1)->getTagValue(270) === str_repeat('X', 2999)];
		}
		self::assertSame([[false, 29, true], [true, 29, true]], $results);
	}
}

/**
 * A stream that raises when asked to seek to one of the positions it was given, though each
 * lies inside the length it reports: a source that stops giving what it said it held.
 */
class TestRefusingStream extends TestPsr7Stream
{
	/**
	 * @param string $data The bytes.
	 * @param int[] $refused The positions a seek to which fails.
	 */
	public function __construct(string $data, private array $refused)
	{
		parent::__construct($data);
	}

	public function seek(int $offset, int $whence = SEEK_SET): void
	{
		if ($whence === SEEK_SET && in_array($offset, $this->refused, true)) {
			throw new \RuntimeException("Cannot seek to $offset");
		}
		parent::seek($offset, $whence);
	}
}

/**
 * The same source failing the way the framework's own streams do: with a TIOException
 * where a PSR-7 stream raises a \RuntimeException.
 */
class TestRefusingFrameworkStream extends TestRefusingStream
{
	public function seek(int $offset, int $whence = SEEK_SET): void
	{
		try {
			parent::seek($offset, $whence);
		} catch (\RuntimeException $e) {
			throw new TIOException('imagefile_stream_failed', $e->getMessage());
		}
	}
}

/**
 * A stream that raises from every read and write, as a PSR-7 stream over a network that
 * has gone away does.
 */
class TestFailingStream extends TestPsr7Stream
{
	public function read(int $length): string
	{
		throw new \RuntimeException('The stream has gone away');
	}

	public function getContents(): string
	{
		throw new \RuntimeException('The stream has gone away');
	}

	public function write(string $string): int
	{
		throw new \RuntimeException('The stream has gone away');
	}
}

/**
 * An EXIF block that says what its judgement of the fields keeps of those it corrects.
 */
/**
 * A document that notes, as a scrub ends, whether the field it watches is still held.
 */
class TWatchedDocument extends TTIFFDocument
{
	public static array $seen = [];
	public static ?\WeakReference $watch = null;
	public static array $journal = [];

	public function settleHeld(): void
	{
		self::$journal[] = intdiv(count((new \ReflectionMethod(TTIFFDocument::class, 'getLog'))->invoke(null)?->records ?? []), 4);
		self::$seen[] = self::$watch?->get() !== null;
		parent::settleHeld();
	}
}

class TWatchedExif extends TEXIF
{
	public const TiffDocumentClass = TWatchedDocument::class;
}

class TKeptTiff extends TTIFF
{
	public function putBack(): \Closure
	{
		return $this->keptState();
	}
}

class TJudgedExif extends TEXIF
{
	public function corrections(): array
	{
		return array_values(array_filter(array_column($this->classifyFields(), 4)));
	}
}

/**
 * A TIFF file whose EXIF says that.
 */
class TJudgedTiff extends TTIFF
{
	public const ExifClass = TJudgedExif::class;
}

/**
 * A document that counts the walks made to count what it holds.
 */
class TCountedDocument extends TTIFFDocument
{
	public static int $walks = 0;

	protected function recountHeld(): void
	{
		self::$walks++;
		parent::recountHeld();
	}
}

class TCountedExif extends TEXIF
{
	public const TiffDocumentClass = TCountedDocument::class;
}

/**
 * A TIFF file that notes, as its scrub ends, how many parts of documents, directories
 * and fields the scrub keeps to put back, by the class of the object.
 */
class TCutLogDocument extends TTIFFDocument
{
	public static array $cuts = [];

	protected static function cutLog(int $length): int
	{
		return self::$cuts[] = parent::cutLog($length);
	}
}

class TRecordedTiff extends TTIFF
{
	public static array $records = [];

	protected function clearFilePrivateData(int $types): int
	{
		$removed = parent::clearFilePrivateData($types);
		$log = (new \ReflectionMethod(TTIFFDocument::class, 'getLog'))->invoke(null)?->records ?? [];
		self::$records = [];
		for ($at = 0; $at < count($log); $at += 4) {
			if (is_object($log[$at + 1])) {
				$name = (new \ReflectionClass($log[$at + 1]))->getShortName();
				self::$records[$name] = (self::$records[$name] ?? 0) + 1;
			}
		}
		return $removed;
	}
}
