<?php

use Prado\Exceptions\TInvalidDataValueException;
use Prado\Exceptions\TInvalidOperationException;
use Prado\Exceptions\TIOException;
use Prado\IO\Image\ICC\TICCProfile;
use Prado\IO\Image\Meta\TEXIF;
use Prado\IO\Image\Meta\TIPTC;
use Prado\IO\Image\Meta\TIPTCTags;
use Prado\IO\Image\TIFF\TTIFFDataType;
use Prado\IO\Image\TIFF\TTIFFDocument;
use Prado\IO\Image\TIFF\TTIFFIfd;
use Prado\IO\Image\TIFF\TTIFFTag;
use Prado\IO\Image\TImageFile;
use Prado\IO\Image\TImageGraphics;
use Prado\IO\Image\TPrivacyCategory;
use Prado\IO\Image\TTIFF;

class TTIFFTest extends PHPUnit\Framework\TestCase
{
	private function tiffBytes(): string
	{
		$exif = new TEXIF();
		$exif->getIfd0()->setTagValues(TTIFF::WidthTag, TTIFFDataType::ULong, [320]);
		$exif->getIfd0()->setTagValues(TTIFF::HeightTag, TTIFFDataType::ULong, [200]);
		$exif->setValueByName('Make', 'PradoCam');
		$iptc = new TIPTC();
		$iptc[TIPTCTags::ObjectName] = 'TIFF Title';
		$exif->setIPTC($iptc);
		$exif->getIfd0()->setTagValues(TTIFF::ICCTag, TTIFFDataType::Undefined, 'ICCPROFILEBYTES!');
		return $exif->getTiff()->toBinary();
	}

	private function gdTiff(): TTIFF
	{
		$image = imagecreatetruecolor(6, 4);
		imagefilledrectangle($image, 0, 0, 5, 3, imagecolorallocate($image, 10, 120, 200));
		return TTIFF::fromImage($image);
	}

	private function artistExif(): TEXIF
	{
		$exif = new TEXIF();
		$exif->setSignature('');
		$exif->setValueByName('Artist', 'Jane Doe');
		$exif->setValueByName('FNumber', 2.8);
		$exif->setLatitude(34.05);
		$exif->setLongitude(-118.24);
		// A raster tag in the given EXIF describes some other image and must not be taken.
		$exif->getIfd0()->setTagValues(TTIFF::WidthTag, TTIFFDataType::ULong, [999]);
		return $exif;
	}

	public function testSetExifMergesIntoTheTiffAndKeepsItsPixels()
	{
		$tiff = $this->gdTiff();
		$pixels = bin2hex(TImageGraphics::rgbPixels($tiff->getImage()));
		$tiff->setXmpText('<x:xmpmeta xmlns:x="adobe:ns:meta/"></x:xmpmeta>');
		$tiff->setEXIF($this->artistExif());

		$round = TTIFF::fromString($tiff->toBinary());
		self::assertSame('Jane Doe', $round->getEXIF()->getValueByName('Artist'));
		self::assertEqualsWithDelta(34.05, $round->getEXIF()->getLatitude(), 1e-6);
		self::assertNotNull($round->getEXIF()->getValueByName('FNumber'));
		self::assertSame([6, 4], [$round->getWidth(), $round->getHeight()]);
		self::assertSame($pixels, bin2hex(TImageGraphics::rgbPixels($round->getImage())));
		self::assertNotNull($round->getXmpText(), 'a carrier with its own setter stays');

		$round->setEXIF(null);
		$bare = TTIFF::fromString($round->toBinary());
		self::assertNull($bare->getEXIF()->getValueByName('Artist'));
		self::assertNull($bare->getEXIF()->getLatitude());
		self::assertNull($bare->getEXIF()->getExifIfd());
		self::assertSame([6, 4], [$bare->getWidth(), $bare->getHeight()]);
		self::assertSame($pixels, bin2hex(TImageGraphics::rgbPixels($bare->getImage())));
		self::assertNotNull($bare->getXmpText());
	}

	public function testSetExifCopiesSoTheTwoStayApart()
	{
		$exif = $this->artistExif();
		$tiff = $this->gdTiff();
		$tiff->setEXIF($exif);
		$exif->setValueByName('Artist', 'Someone Else');
		$exif->getGpsIfd()->removeTag(2);
		self::assertSame('Jane Doe', $tiff->getEXIF()->getValueByName('Artist'));
		self::assertEqualsWithDelta(34.05, $tiff->getEXIF()->getLatitude(), 1e-6);

		// The live document was edited in place, so setting it back is a no-op.
		$tiff->setEXIF($tiff->getEXIF());
		self::assertSame('Jane Doe', $tiff->getEXIF()->getValueByName('Artist'));
	}

	public function testSetExifKeepsAPinnedValueAtItsOffset()
	{
		$exif = new TEXIF();
		$exif->setSignature('');
		$note = new TTIFFTag(37500, TTIFFDataType::Undefined, str_repeat('N', 32));
		$note->setOffset(400);
		$note->setPreserveOffset(true);
		$exif->getExifIfd(true)->setTag($note);

		$tiff = $this->gdTiff();
		$tiff->setEXIF($exif);
		$copy = $tiff->getEXIF()->getExifIfd()->getTag(37500);
		self::assertNotSame($note, $copy);
		self::assertSame(400, $copy->getOffset());
		self::assertTrue($copy->getPreserveOffset());
		self::assertSame(str_repeat('N', 32), substr($tiff->toBinary(), 400, 32));
	}

	public function testATiffMadeFromAPictureTakesTheByteOrderOfItsFirstExif()
	{
		// Given to a TIFF of the other order, a comment in UTF-16 was written as its bytes
		// were and read as other characters, and a maker note as a note of nothing.
		$exif = new TEXIF();
		$exif->setSignature('');
		$exif->getTiff()->setIsBigEndian(false);
		$exif->getExifIfd(true)->setTagValues(37510, TTIFFDataType::Undefined, "UNICODE\0H\0i\0");
		$tiff = $this->gdTiff();
		$tiff->setEXIF($exif);
		$round = TTIFF::fromString($tiff->toBinary());
		self::assertSame(['II', "UNICODE\0H\0i\0"], [$round->getEXIF()->getTiff()->getByteOrder(), $round->getEXIF()->getExifIfd()->getTagValue(37510)]);

		// A file that was read keeps its own order, whatever it is given.
		$round->setEXIF($this->artistExif());
		self::assertSame('II', $round->getEXIF()->getTiff()->getByteOrder());
		$this->expectException(TInvalidOperationException::class);
		$round->getEXIF()->getTiff()->setIsBigEndian(true);
	}

	public function testAMakerNoteGivenToATiffIsReadFromItsOwnBytes()
	{
		// The note kept the place it was read at and was decoded against the bytes of the
		// file it was given to: it read as a note of nothing until the file was saved.
		$note = pack('v', 1) . pack('vvVV', 0x0006, 2, 16, 80) . pack('V', 0) . "IMG:PowerShot\0\0\0";
		$block = "II*\0" . pack('V', 8)
			. pack('v', 2) . pack('vvVV', 271, 2, 6, 38) . pack('vvVV', 0x8769, 4, 1, 44) . pack('V', 0)
			. "Canon\0"
			. pack('v', 1) . pack('vvVV', 37500, 7, strlen($note), 62) . pack('V', 0)
			. $note;
		$exif = TEXIF::fromTiffString($block);
		$expected = $exif->getMakernote()->getValues();
		$tiff = $this->gdTiff();
		$tiff->setEXIF($exif);
		self::assertSame(['Image Type' => 'IMG:PowerShot'], array_intersect_key($expected, ['Image Type' => true]));
		self::assertSame($expected, $tiff->getEXIF()->getMakernote()->getValues());
		self::assertSame($expected, TTIFF::fromString($tiff->toBinary())->getEXIF()->getMakernote()->getValues());
	}

	public function testTheMakerNoteOfEveryPageKeepsItsPlace()
	{
		// Only the first page's note was pinned: the second moved, and its camera's
		// pointers into it named other bytes.
		$document = new TTIFFDocument();
		foreach ([400, 600] as $place) {
			$page = new TTIFFIfd();
			$page->setTagValues(TTIFF::WidthTag, TTIFFDataType::ULong, [16]);
			$page->setTagValues(TTIFF::HeightTag, TTIFFDataType::ULong, [16]);
			$note = new TTIFFTag(37500, TTIFFDataType::Undefined, str_repeat(chr($place >> 2), 32));
			$note->setOffset($place);
			$note->setPreserveOffset(true);
			$exif = new TTIFFIfd();
			$exif->setTag($note);
			$page->setTagValues(TTIFFDocument::ExifIfdTag, TTIFFDataType::ULong, [0])->setSubIfd($exif);
			$document->addIfd($page);
		}
		$tiff = TTIFF::fromString($document->toBinary());
		$tiff->getEXIF()->setValueByName('Artist', str_repeat('a long name ', 40));
		$written = $tiff->toBinary();
		self::assertSame([str_repeat('d', 32), str_repeat(chr(150), 32)], [substr($written, 400, 32), substr($written, 600, 32)]);
	}

	public function testSetExifOnAnEmptyTiff()
	{
		$tiff = new TTIFF();
		$tiff->setEXIF(null);
		self::assertNull($tiff->getEXIF(), 'clearing nothing does not conjure a document');

		$tiff->setEXIF($this->artistExif());
		self::assertSame('Jane Doe', $tiff->getEXIF()->getValueByName('Artist'));
		self::assertNull($tiff->getEXIF()->getIfd0()->getTag(TTIFF::WidthTag), 'no raster tag is taken');
	}

	public function testSetExifRefusesWhatTheDirectoryHasNoRoomForBeforeAnythingChanges()
	{
		// A directory holds no more fields than its count can state.  The merge took the
		// fields one at a time, and the one past that was refused with the image's
		// metadata already taken out and part of the given in.
		$tiff = new TNarrowTIFF();
		$tiff->setEXIF($this->artistExif());
		$ifd0 = $tiff->getEXIF()->getIfd0();
		self::assertInstanceOf(TNarrowIfd::class, $ifd0);
		$ifd0->removeTag(TTIFFDocument::GpsIfdTag);
		$ifd0->removeTag(TTIFFDocument::ExifIfdTag);
		$ifd0->setTagValues(TTIFF::WidthTag, TTIFFDataType::ULong, [6]);
		$ifd0->setTagValues(TTIFF::HeightTag, TTIFFDataType::ULong, [4]);
		$more = new TEXIF();
		foreach (['Artist' => 'Someone Else', 'Copyright' => 'Theirs', 'Make' => 'Camera'] as $name => $value) {
			$more->setValueByName($name, $value);
		}
		$before = array_keys($ifd0->getTags());
		try {
			$tiff->setEXIF($more);
			self::fail('five fields were taken into a directory of four');
		} catch (TIOException $e) {
			self::assertSame('A TIFF directory holds no more than 4 fields, and the image\'s and the given ones together are more.', $e->getMessage());
		}
		self::assertSame([$before, 'Jane Doe'], [array_keys($ifd0->getTags()), $tiff->getEXIF()->getValueByName('Artist')], 'nothing changed');
		$more->setValueByName('Make', null);
		$tiff->setEXIF($more);
		self::assertSame('Someone Else', $tiff->getEXIF()->getValueByName('Artist'));
	}

	public function testSetExifRefusesAFieldItCannotReadBeforeAnythingChanges()
	{
		// A field a lazy read left in its source, too long to read whole, was found when it
		// came to be copied: the image's metadata had been taken out by then.
		$source = ContainerFixtures::tiff(['P' => ['ifd', [[256, 4, pack('V', 1)], [270, 2, str_repeat('D', 2999) . "\0"], [315, 2, str_repeat('A', 2999) . "\0"]]]]);
		$tiff = TTIFF::fromString(ContainerFixtures::tiff(['P' => ['ifd', [[256, 4, pack('V', 1)], [305, 2, "Editor\0"]]]]));
		TImageFile::setMaxFileSize(2999);
		try {
			$lazy = TTIFF::fromStreamLazy(TestIOHelper::dataResource($source));
			try {
				$tiff->setEXIF($lazy->getEXIF());
				self::fail('a field that cannot be read is not copied');
			} catch (TIOException $e) {
				self::assertSame('Field 270 of the given EXIF holds 3000 bytes, which with the 0 bytes the TIFF would hold beside it are more than may be read whole: it cannot be copied.', $e->getMessage());
			}
		} finally {
			TImageFile::setMaxFileSize(null);
		}
		self::assertSame([256, 305], array_keys($tiff->getEXIF()->getIfd0()->getTags()), 'nothing changed');
	}

	public function testSetExifRefusesValuesThatTogetherAreLongerThanMayBeReadWhole()
	{
		// Each value left in the source was asked whether it could be read, and none
		// whether they could be held together: copies within the ceiling one by one were
		// held past the memory limit.
		$source = ContainerFixtures::tiff(['P' => ['ifd', [[256, 4, pack('V', 1)], [269, 2, str_repeat('N', 99) . "\0"], [270, 2, str_repeat('D', 99) . "\0"], [315, 2, str_repeat('A', 99) . "\0"]]]]);
		$tiff = TTIFF::fromString(ContainerFixtures::tiff(['P' => ['ifd', [[256, 4, pack('V', 1)], [305, 2, "Editor\0"]]]]));
		$results = [];
		foreach ([150, 200] as $ceiling) {
			TImageFile::setMaxFileSize(150);
			try {
				$lazy = TTIFF::fromStreamLazy(TestIOHelper::dataResource($source));
				TImageFile::setMaxFileSize($ceiling);
				$tiff->setEXIF($lazy->getEXIF());
				$results[] = array_keys($tiff->getEXIF()->getIfd0()->getTags());
			} catch (TIOException $e) {
				$results[] = [$e->getMessage(), array_keys($tiff->getEXIF()->getIfd0()->getTags())];
			} finally {
				TImageFile::setMaxFileSize(null);
			}
		}
		self::assertSame([
			['Field 315 of the given EXIF holds 100 bytes, which with the 100 bytes the TIFF would hold beside it are more than may be read whole: it cannot be copied.', [256, 305]],
			[256, 269, 270, 315],
		], $results);
	}

	public function testSetExifCountsTheCopiesWithWhatALazilyOpenedTiffHolds()
	{
		// The copies were checked alone, and held beside whatever the TIFF held: merged
		// into a file holding its ceiling's worth, a block within it was held past it.
		// What the TIFF lets go of in the merge is not counted, and what it keeps is.
		$given = TEXIF::fromTiffString(ContainerFixtures::tiff(['P' => ['ifd', [[270, 2, str_repeat('D', 99) . "\0"], [34665, 4, ['@', 'E']]]], 'E' => ['ifd', [[37510, 7, str_repeat('U', 60)]]]]));
		$target = ContainerFixtures::tiff(['P' => ['ifd', [[256, 4, pack('V', 1)], [282, 5, pack('VV', 72, 1)], [305, 2, str_repeat('S', 99) . "\0"]], 'Q'], 'Q' => ['ifd', [[256, 4, pack('V', 1)], [305, 2, str_repeat('T', 99) . "\0"]], null]]);
		$results = [];
		foreach ([260, 270] as $ceiling) {
			TImageFile::setMaxFileSize(300);
			try {
				$tiff = TTIFF::fromStreamLazy(TestIOHelper::dataResource($target));
				TImageFile::setMaxFileSize($ceiling);
				$tiff->setEXIF($given);
				$results[] = [array_keys($tiff->getEXIF()->getIfd0()->getTags()), $tiff->getTiff()->getHeldWithout([])];
			} catch (TIOException $e) {
				$results[] = [$e->getMessage(), array_keys($tiff->getEXIF()->getIfd0()->getTags())];
			} finally {
				TImageFile::setMaxFileSize(null);
			}
		}
		self::assertSame([
			['Field 37510 of the given EXIF holds 60 bytes, which with the 208 bytes the TIFF would hold beside it are more than may be read whole: it cannot be copied.', [256, 282, 305]],
			[[256, 270, 282, 34665], 268],
		], $results);
	}

	public function testSetExifCopiesADirectoryTwoFieldsNameOnce()
	{
		// The copy of a field that named a directory another field held named the original,
		// which the copy did not hold: written, the GPS pointer was lost.
		$exif = TEXIF::fromTiffString(ContainerFixtures::tiff([
			'P' => ['ifd', [[271, 2, "Canon\0"], [34665, 4, ['@', 'E']], [34853, 4, ['@', 'G']]]],
			'E' => ['ifd', [[33434, 5, pack('VV', 1, 250)], [40965, 4, ['@', 'G']]]],
			'G' => ['ifd', [[1, 2, "N\0"]]],
		]));
		$tiff = TTIFF::fromString(ContainerFixtures::tiff(['P' => ['ifd', [[256, 4, pack('V', 1)]]]]));
		$tiff->setEXIF($exif);
		$again = TTIFF::fromString($tiff->toBinary())->getEXIF();
		self::assertSame([true, 'N', 3], [$again->getGpsIfd() === $again->getInteropIfd(), $again->getValueByName('GPSLatitudeRef'), count($again->getTiff()->getAllIfds())]);
		$exif->setValueByName('GPSLatitudeRef', 'S');
		self::assertSame('N', $tiff->getEXIF()->getValueByName('GPSLatitudeRef'), 'the copies are apart from the original');
	}

	public function testSetExifCopiesTheBlocksOfTheDirectoriesItCopies()
	{
		// A picture in a directory of the given EXIF was copied without its strips: the
		// copy named the places they had in the other file, which held something else in
		// this one, and the next write read whatever stood there as the picture.
		$bytes = ContainerFixtures::tiff([
			'P' => ['ifd', [[271, 2, "Maker\0"], [34665, 4, ['@', 'E']]]],
			'E' => ['ifd', [[273, 4, ['@', 'S']], [279, 4, pack('V', 8)], [36864, 7, '0232']]],
			'S' => ['raw', 'PICTURE!'],
		]);
		$target = ContainerFixtures::tiff(['P' => ['ifd', [[256, 4, pack('V', 1)]]]]);
		$expected = [];
		$found = [];
		foreach (['held' => TTIFF::fromString($bytes), 'left in the source' => TTIFF::fromStreamLazy(TestIOHelper::dataResource($bytes))] as $name => $source) {
			$tiff = TTIFF::fromString($target);
			$tiff->setEXIF($source->getEXIF());
			$copy = $tiff->getEXIF()->getExifIfd()->getTag(273);
			$written = $tiff->toBinary();
			$again = TTIFF::fromString($written);
			$found[$name] = [$copy->getExternalData(), $again->getEXIF()->getExifIfd()->getTag(273)->getExternalData(), $again->toBinary() === $written];
			$expected[$name] = [['PICTURE!'], ['PICTURE!'], true];
			$copy->setExternalData(['another!']);
			$found[$name][] = $source->getEXIF()->getExifIfd()->getTag(273)->getExternalData()[0] !== 'another!';
			$expected[$name][] = true;
		}
		self::assertSame($expected, $found);

		// A TIFF opened lazily counts what it holds, and holds the copies beside it.
		$tiff = TTIFF::fromStreamLazy(TestIOHelper::dataResource($target));
		$tiff->setEXIF(TTIFF::fromString($bytes)->getEXIF());
		self::assertSame(['PICTURE!'], $tiff->getEXIF()->getExifIfd()->getTag(273)->getExternalData());

		// A field of the kind that holds no whole numbers names no blocks, and is copied as it is.
		$fraction = TTIFF::fromString(ContainerFixtures::tiff(['P' => ['ifd', [[34665, 4, ['@', 'E']]]], 'E' => ['ifd', [[273, 11, pack('g', 0.5)], [36864, 7, '0232']]]]));
		$tiff = TTIFF::fromString($target);
		$tiff->setEXIF($fraction->getEXIF());
		self::assertSame([0.5], $tiff->getEXIF()->getExifIfd()->getTag(273)->getValues());

		// They are counted with the values, and those that are not held are no blocks to
		// copy: either is refused before anything changes.
		$refused = [];
		$tiff = TTIFF::fromString($target);
		$unplaced = TTIFF::fromString(ContainerFixtures::tiff([
			'P' => ['ifd', [[271, 2, "Maker\0"], [34665, 4, ['@', 'E']]]],
			'E' => ['ifd', [[273, 4, ['@', 'S']], [36864, 7, '0232']]],
			'S' => ['raw', 'PICTURE!'],
		]));
		$lazy = TTIFF::fromStreamLazy(TestIOHelper::dataResource($bytes));
		foreach (['no byte counts' => [$unplaced, null], 'longer than may be read' => [$lazy, 7]] as $name => [$source, $ceiling]) {
			TImageFile::setMaxFileSize($ceiling);
			try {
				$tiff->setEXIF($source->getEXIF());
			} catch (\Prado\Exceptions\TIOException $e) {
				$refused[$name] = [$e->getMessage(), array_keys($tiff->getEXIF()->getIfd0()->getTags())];
			} finally {
				TImageFile::setMaxFileSize(null);
			}
		}
		self::assertSame([
			'no byte counts' => ['Field 273 of a directory of the given EXIF names data that is not held: a copy would name places in the file it was read from.  Remove the field, or give it its data.', [256]],
			'longer than may be read' => ['Field 273 of the given EXIF holds 8 bytes, which with the 0 bytes the TIFF would hold beside it are more than may be read whole: it cannot be copied.', [256]],
		], $refused);
	}

	// ---- resolution: baseline TIFF requires XResolution (282) and YResolution (283) ----

	public function testAnAuthoredRasterStatesAResolution()
	{
		// An image has no resolution to carry over, so its TIFF gets 72 pixels an inch, the
		// convention for one that is not known.
		$ifd0 = TTIFF::fromString($this->gdTiff()->toBinary())->getEXIF()->getIfd0();
		foreach ([282, 283] as $id) {
			self::assertSame(TTIFFDataType::URational, $ifd0->getTag($id)->getType());
			self::assertSame([[72, 1]], $ifd0->getTag($id)->getValues());
		}
		self::assertSame([2], $ifd0->getTag(296)->getValues());
	}

	public function testSetImageKeepsTheResolutionAFileStates()
	{
		$image = imagecreatetruecolor(3, 2);

		// Both axes stated, in centimetres: all three tags are left as they are.
		$tiff = $this->gdTiff();
		$ifd0 = $tiff->getEXIF()->getIfd0();
		$ifd0->setTagValues(282, TTIFFDataType::URational, [[300, 1]]);
		$ifd0->setTagValues(283, TTIFFDataType::URational, [[150, 1]]);
		$ifd0->setTagValues(296, TTIFFDataType::UShort, [3]);
		$tiff->setImage($image);
		$ifd0 = TTIFF::fromString($tiff->toBinary())->getEXIF()->getIfd0();
		self::assertSame([[300, 1]], $ifd0->getTag(282)->getValues());
		self::assertSame([[150, 1]], $ifd0->getTag(283)->getValues());
		self::assertSame([3], $ifd0->getTag(296)->getValues());

		// One axis stated: the other takes the same, and the unit is not touched.
		foreach ([282 => 283, 283 => 282] as $stated => $missing) {
			$tiff = $this->gdTiff();
			$ifd0 = $tiff->getEXIF()->getIfd0();
			$ifd0->setTagValues($stated, TTIFFDataType::URational, [[300, 1]]);
			$ifd0->removeTag($missing);
			$ifd0->setTagValues(296, TTIFFDataType::UShort, [3]);
			$tiff->setImage($image);
			$ifd0 = TTIFF::fromString($tiff->toBinary())->getEXIF()->getIfd0();
			self::assertSame([[300, 1]], $ifd0->getTag($stated)->getValues());
			self::assertSame([[300, 1]], $ifd0->getTag($missing)->getValues());
			self::assertSame([3], $ifd0->getTag(296)->getValues());
		}

		// Copied in the type it is stored in: a resolution stored signed was given to an
		// unsigned field, which refused it once the raster had been replaced.
		$tiff = $this->gdTiff();
		$ifd0 = $tiff->getEXIF()->getIfd0();
		$ifd0->setTagValues(282, TTIFFDataType::SRational, [[-300, 1]]);
		$ifd0->removeTag(283);
		$tiff->setImage($image);
		$ifd0 = TTIFF::fromString($tiff->toBinary())->getEXIF()->getIfd0();
		self::assertSame([TTIFFDataType::SRational, [[-300, 1]]], [$ifd0->getTag(283)->getType(), $ifd0->getTag(283)->getValues()]);
	}

	public function testReplacingTheExifKeepsTheResolutionUnlessTheExifStatesOne()
	{
		// Removing the EXIF leaves the resolution with the image, which must have one.
		$tiff = $this->gdTiff();
		$tiff->setEXIF(null);
		$ifd0 = TTIFF::fromString($tiff->toBinary())->getEXIF()->getIfd0();
		self::assertSame([[72, 1]], $ifd0->getTag(282)->getValues());
		self::assertSame([[72, 1]], $ifd0->getTag(283)->getValues());
		self::assertSame([2], $ifd0->getTag(296)->getValues());

		// So does an EXIF that states none...
		$exif = new TEXIF();
		$exif->setValueByName('Artist', 'Somebody');
		$tiff->setEXIF($exif);
		$ifd0 = $tiff->getEXIF()->getIfd0();
		self::assertSame('Somebody', $tiff->getEXIF()->getValueByName('Artist'));
		self::assertSame([[72, 1]], $ifd0->getTag(282)->getValues());

		// ...while one that states its own replaces the image's.
		$exif->getIfd0()->setTagValues(282, TTIFFDataType::URational, [[300, 1]]);
		$exif->getIfd0()->setTagValues(283, TTIFFDataType::URational, [[300, 1]]);
		$exif->getIfd0()->setTagValues(296, TTIFFDataType::UShort, [3]);
		$tiff->setEXIF($exif);
		$ifd0 = TTIFF::fromString($tiff->toBinary())->getEXIF()->getIfd0();
		self::assertSame([[300, 1]], $ifd0->getTag(282)->getValues());
		self::assertSame([[300, 1]], $ifd0->getTag(283)->getValues());
		self::assertSame([3], $ifd0->getTag(296)->getValues());
	}

	public function testTiffFileRead()
	{
		$bytes = $this->tiffBytes();
		self::assertTrue(TTIFF::isTIFF($bytes));
		self::assertFalse(TTIFF::isTIFF('nope'));

		$tiff = TTIFF::fromString($bytes);
		self::assertSame('TIFF', $tiff->getFormat());
		self::assertSame(320, $tiff->getWidth());
		self::assertSame(200, $tiff->getHeight());
		self::assertSame('PradoCam', $tiff->getEXIF()->getMake());
		self::assertSame('TIFF Title', $tiff->getIPTC()[TIPTCTags::ObjectName]);
		self::assertSame('ICCPROFILEBYTES!', $tiff->getICCProfile());

		// Read-write: the recomposed bytes reparse identically.
		$again = TTIFF::fromString($tiff->toBinary());
		self::assertSame(320, $again->getWidth());
		self::assertSame('TIFF Title', $again->getIPTC()[TIPTCTags::ObjectName]);
		self::assertSame('ICCPROFILEBYTES!', $again->getICCProfile());
	}

	public function testUnloadedTiffComposesItsOwnBytes()
	{
		// Nothing parsed: there is no structure to recompose, so the bytes pass through.
		$tiff = new TTIFF();
		self::assertNull($tiff->getEXIF());
		self::assertNull($tiff->getTiff());
		self::assertSame('', $tiff->toBinary());
		self::assertSame([], $tiff->getReservedSpaces());
		// No IFD0 to read a raster geometry from, so there is no image to answer.
		self::assertFalse($tiff->getImage());
	}

	public function testALargeRecordSetIsHeldInItsFieldAsItsBytes()
	{
		// Unpacked into numbers, a set of nine megabytes was a list of two million of them,
		// and its copy, and no edit of the file ended in less than a fatal memory error.
		$tiff = TTIFF::fromString($this->tiffBytes());
		$iptc = new TIPTC();
		$iptc[TIPTCTags::CaptionAbstract] = str_repeat('caption ', 250);
		$tiff->setIPTC($iptc);
		$round = TTIFF::fromString($tiff->toBinary());
		$field = $tiff->getEXIF()->getIfd0()->getTag(TEXIF::IptcTag);
		self::assertSame([TTIFFDataType::ULong, true], [$field->getType(), is_string($field->getValues())]);
		self::assertSame(intdiv(strlen($field->getValues()), 4), $field->getCount());
		self::assertSame(str_repeat('caption ', 250), $round->getIPTC()[TIPTCTags::CaptionAbstract]);
	}

	public function testIccProfileTypedAsByteValues()
	{
		// Writers that type tag 34675 as BYTE rather than UNDEFINED deliver the profile
		// as an integer array, which must still read back as the profile's bytes.
		$profile = 'ICC-PROFILE-AS-BYTES';
		$exif = new TEXIF();
		$exif->getIfd0()->setTagValues(TTIFF::WidthTag, TTIFFDataType::ULong, [16]);
		$exif->getIfd0()->setTagValues(TTIFF::HeightTag, TTIFFDataType::ULong, [16]);
		$exif->getIfd0()->setTagValues(TTIFF::ICCTag, TTIFFDataType::UByte, array_map('ord', str_split($profile)));

		$tiff = TTIFF::fromString($exif->getTiff()->toBinary());
		self::assertSame(TTIFFDataType::UByte, $tiff->getEXIF()->getIfd0()->getTag(TTIFF::ICCTag)->getType());
		self::assertSame($profile, $tiff->getICCProfile());
	}

	public function testSetImageOnAnUnloadedTiffBuildsTheStructure()
	{
		$image = imagecreatetruecolor(4, 3);
		imagefilledrectangle($image, 0, 0, 3, 2, imagecolorallocate($image, 0x20, 0x40, 0x60));
		imagesetpixel($image, 3, 2, imagecolorallocate($image, 0xFF, 0x00, 0x80));

		$tiff = new TTIFF();
		$tiff->setImage($image, TTIFF::CompressionNone);
		self::assertNotNull($tiff->getEXIF());
		self::assertSame('', $tiff->getEXIF()->getSignature());   // a TIFF file has no Exif\0\0 signature
		self::assertSame(4, $tiff->getWidth());
		self::assertSame(3, $tiff->getHeight());

		$reparsed = TTIFF::fromString($tiff->toBinary());
		self::assertSame(4, $reparsed->getWidth());
		self::assertSame(3, $reparsed->getHeight());
		self::assertSame(
			bin2hex(Prado\IO\Image\TImageGraphics::rgbPixels($image)),
			bin2hex(Prado\IO\Image\TImageGraphics::rgbPixels($reparsed->getImage())),
		);
	}

	public function testAPictureIsNotEncodedInACompressionTheWriterHasNoEncoderFor()
	{
		// Asked for JPEG or Deflate, the writer stored the strips uncompressed and stated
		// the compression it was asked for: a file no reader could decode.
		self::assertSame([1, 2, 3, 4, 5, 32773], TTIFF::EncodedCompressions);
		$tiff = $this->gdTiff();
		$before = $tiff->toBinary();
		$image = imagecreatetruecolor(2, 2);
		$refused = [];
		foreach ([6, 7, 8, 0] as $compression) {
			foreach (['fromImage' => fn () => TTIFF::fromImage($image, $compression), 'setImage' => fn () => $tiff->setImage($image, $compression)] as $how => $write) {
				try {
					$write();
					$refused["$how $compression"] = 'encoded';
				} catch (TInvalidDataValueException $e) {
					$refused["$how $compression"] = str_starts_with($e->getMessage(), "A picture is not encoded in TIFF compression $compression: use one of 1, 2, 3, 4, 5, 32773.");
				}
			}
		}
		self::assertSame(['fromImage 6' => true, 'setImage 6' => true, 'fromImage 7' => true, 'setImage 7' => true, 'fromImage 8' => true, 'setImage 8' => true, 'fromImage 0' => true, 'setImage 0' => true], $refused);
		self::assertSame($before, $tiff->toBinary(), 'and the file is as it was');
		$empty = new TTIFF();
		try {
			$empty->setImage($image, 7);
		} catch (TInvalidDataValueException) {
		}
		self::assertNull($empty->getEXIF(), 'nor is an empty one given a directory');
	}

	public function testStripDataSurvivesMetadataRewrite()
	{
		// A minimal striped image: 4 rows in 2 strips of raw "pixel" bytes.
		$strip1 = str_repeat("\xAA", 24);
		$strip2 = str_repeat("\x55", 24);
		$exif = new TEXIF();
		$ifd0 = $exif->getIfd0();
		$ifd0->setTagValues(TTIFF::WidthTag, TTIFFDataType::ULong, [12]);
		$ifd0->setTagValues(TTIFF::HeightTag, TTIFFDataType::ULong, [4]);
		$ifd0->setTagValues(278, TTIFFDataType::ULong, [2]);   // RowsPerStrip
		$offsets = $ifd0->setTagValues(273, TTIFFDataType::ULong, [0, 0]);
		$ifd0->setTagValues(279, TTIFFDataType::ULong, [24, 24]);
		$offsets->setExternalData([$strip1, $strip2]);

		$tiff = TTIFF::fromString($exif->getTiff()->toBinary());
		$readBack = $tiff->getEXIF()->getIfd0()->getTag(273)->getExternalData();
		self::assertSame([$strip1, $strip2], $readBack);

		// Edit metadata (shifting every offset) and rewrite: strips must survive.
		$tiff->getEXIF()->setValueByName('Artist', 'Somebody With A Rather Long Name Indeed');
		$iptc = new TIPTC();
		$iptc[TIPTCTags::ObjectName] = 'Rewritten';
		$tiff->setIPTC($iptc);

		$rewritten = TTIFF::fromString($tiff->toBinary());
		self::assertSame([$strip1, $strip2], $rewritten->getEXIF()->getIfd0()->getTag(273)->getExternalData());
		self::assertSame([24, 24], $rewritten->getEXIF()->getIfd0()->getTag(279)->getValues());
		self::assertSame('Rewritten', $rewritten->getIPTC()[TIPTCTags::ObjectName]);
		self::assertSame('Somebody With A Rather Long Name Indeed', $rewritten->getEXIF()->getValueByName('Artist'));
		// The two strips landed at distinct, valid offsets.
		$reOffsets = $rewritten->getEXIF()->getIfd0()->getTag(273)->getValues();
		self::assertCount(2, array_unique($reOffsets));
	}

	/**
	 * A TIFF laid out another writer's way: the strip first, then a gap, the values and
	 * the directory last, with the ICC profile typed as bytes.
	 */
	private function foreignTiff(): string
	{
		$strip = 'PIXELS-12-B.';
		$artist = "Jane\0";
		$icc = 'ICCPROFILEBYTES!';
		$at = 8 + strlen($strip) + 4;
		$entry = fn (int $tag, int $type, int $count, int $value): string => pack('vvVV', $tag, $type, $count, $value);
		$entries = [
			$entry(256, 3, 1, 12), $entry(257, 3, 1, 1), $entry(258, 3, 1, 8), $entry(259, 3, 1, 1), $entry(262, 3, 1, 1),
			$entry(273, 4, 1, 8), $entry(277, 3, 1, 1), $entry(278, 3, 1, 1), $entry(279, 4, 1, strlen($strip)),
			$entry(315, 2, strlen($artist), $at), $entry(TTIFF::ICCTag, 1, strlen($icc), $at + 6),
		];
		return 'II*' . "\0" . pack('V', $at + 6 + strlen($icc)) . $strip . 'GAP!' . $artist . "\0" . $icc
			. pack('v', count($entries)) . implode('', $entries) . pack('V', 0);
	}

	public function testAFileIsLaidOutAfreshUnlessItIsAskedToBeWrittenAsRead()
	{
		$bytes = $this->foreignTiff();
		$tiff = TTIFF::fromString($bytes);
		self::assertSame('Jane', $tiff->getEXIF()->getValueByName('Artist'));
		self::assertSame('ICCPROFILEBYTES!', $tiff->getICCProfile());
		self::assertFalse($tiff->getWriteAsRead());
		self::assertTrue($tiff->getIsAsRead(), 'nothing has been changed');

		// The usual write: the same content, in this library's arrangement.
		$fresh = $tiff->toBinary();
		self::assertNotSame($bytes, $fresh);
		self::assertStringNotContainsString('GAP!', $fresh);
		$round = TTIFF::fromString($fresh);
		self::assertSame(['PIXELS-12-B.'], $round->getEXIF()->getIfd0()->getTag(273)->getExternalData());
		self::assertSame(TTIFFDataType::UByte, $round->getEXIF()->getIfd0()->getTag(TTIFF::ICCTag)->getType(), 'a profile that was not set keeps its type');

		// Asked for, the file that was only read is written as the bytes it was read from.
		$tiff->setWriteAsRead(true);
		self::assertTrue($tiff->getWriteAsRead());
		self::assertSame($bytes, $tiff->toBinary());
		$target = fopen('php://memory', 'w+b');
		self::assertSame(strlen($bytes), $tiff->streamTo($target));
		rewind($target);
		self::assertSame($bytes, stream_get_contents($target));

		// Nothing a caller does that changes nothing costs it that.
		self::assertSame(0, $tiff->clearPrivateData(TPrivacyCategory::Location));
		$tiff->setICCProfile('ICCPROFILEBYTES!');
		$tiff->setIPTC(null);
		self::assertTrue($tiff->getIsAsRead());
		self::assertSame($bytes, $tiff->toBinary());

		// A change of any kind is written, laid out afresh.
		$tiff->getEXIF()->setValueByName('Artist', 'Someone Else');
		self::assertFalse($tiff->getIsAsRead());
		$changed = $tiff->toBinary();
		self::assertNotSame($bytes, $changed);
		self::assertSame($fresh, TTIFF::fromString($bytes)->toBinary(), 'the usual write was not changed by any of this');
		$round = TTIFF::fromString($changed);
		self::assertSame('Someone Else', $round->getEXIF()->getValueByName('Artist'));
		self::assertSame('ICCPROFILEBYTES!', $round->getICCProfile());
		rewind($target);
		ftruncate($target, 0);
		$tiff->streamTo($target);
		rewind($target);
		self::assertSame($changed, stream_get_contents($target));

		// And put back, the file is once more what it was read as.
		$tiff->getEXIF()->setValueByName('Artist', 'Jane');
		self::assertSame($bytes, $tiff->toBinary());
	}

	public function testAScrubThatRemovesSomethingIsWrittenAndOneThatDoesNotIsNot()
	{
		$bytes = $this->foreignTiff();
		$tiff = TTIFF::fromString($bytes);
		$tiff->setWriteAsRead(true);
		self::assertSame(0, $tiff->clearPrivateData(TPrivacyCategory::Location | TPrivacyCategory::Thumbnail));
		self::assertSame($bytes, $tiff->toBinary());
		self::assertSame(1, $tiff->clearPrivateData(TPrivacyCategory::Author));
		$out = $tiff->toBinary();
		self::assertStringNotContainsString('Jane', $out);
		self::assertStringContainsString('PIXELS-12-B.', $out);
	}

	public function testBytesNoFieldOwnsAreNotWrittenAsReadOnceTheyAreAskedToGo()
	{
		$bytes = $this->foreignTiff();
		$tiff = TTIFF::fromString($bytes);
		$tiff->setWriteAsRead(true);
		self::assertSame(
			['EXIF bytes no field owns' => '1 run, 4 bytes: what no directory, value or block accounts for, and a write that lays the fields out afresh does not carry'],
			$tiff->getUnreadData(TPrivacyCategory::UnknownBlock)
		);
		self::assertSame($bytes, $tiff->toBinary(), 'as read, they are still there');
		self::assertSame(1, $tiff->clearPrivateData(TPrivacyCategory::UnknownBlock));
		self::assertFalse($tiff->getIsAsRead());
		$out = $tiff->toBinary();
		self::assertStringNotContainsString('GAP!', $out);
		self::assertStringContainsString('PIXELS-12-B.', $out);
		self::assertSame('Jane', TTIFF::fromString($out)->getEXIF()->getValueByName('Artist'));
		self::assertSame([], TTIFF::fromString($out)->getUnreadData(TPrivacyCategory::UnknownBlock));
	}

	public function testAFileThatIsNotHeldHasNoBytesToBeWrittenAs()
	{
		// Opened lazily, the file is not held: the write is the usual one, asked or not.
		$bytes = $this->foreignTiff();
		$source = fopen('php://memory', 'w+b');
		fwrite($source, $bytes);
		$lazy = TTIFF::fromStreamLazy($source);
		self::assertFalse($lazy->getIsAsRead());
		$lazy->setWriteAsRead(true);
		$target = fopen('php://memory', 'w+b');
		$lazy->streamTo($target);
		rewind($target);
		self::assertSame(TTIFF::fromString($bytes)->toBinary(), stream_get_contents($target));

		// Nothing parsed at all.
		$empty = new TTIFF();
		$empty->setWriteAsRead(true);
		self::assertFalse($empty->getIsAsRead());
		self::assertSame('', $empty->toBinary());
	}

	public function testALazyReadThatFailsInsideItsSourceIsRefused()
	{
		// The read of a directory that failed was taken for the end of the data: the photo
		// opened as a file of no fields, and was saved over as one.
		$bytes = $this->foreignTiff();
		$table = unpack('V', $bytes, 4)[1];
		$failing = new class ($bytes) extends TestPsr7Stream {
			public int $failAt = -1;

			public function read(int $length): string
			{
				if ($this->tell() === $this->failAt) {
					$this->failAt = -1;
					throw new \RuntimeException('the read failed');
				}
				return parent::read($length);
			}
		};
		$failing->failAt = $table;
		try {
			TTIFF::fromStreamLazy($failing);
			self::fail('a lazy read that fails is refused');
		} catch (TIOException $e) {
			self::assertSame('The stream could not be read or written: the read failed.', $e->getMessage());
		}
		// A scan for the metadata alone writes nothing, and takes it for the end.
		$failing->failAt = $table;
		$failing->rewind();
		self::assertSame([], TEXIF::scanStream($failing)->getTiff()->getIfds());
	}

	public function testTheIccProfileIsWrittenOnlyWhenItWasChanged()
	{
		$tiff = TTIFF::fromString($this->foreignTiff());
		$tiff->setICCProfile('A-NEW-PROFILE');
		$round = TTIFF::fromString($tiff->toBinary());
		self::assertSame('A-NEW-PROFILE', $round->getICCProfile());
		self::assertSame(TTIFFDataType::Undefined, $round->getEXIF()->getIfd0()->getTag(TTIFF::ICCTag)->getType());
		$tiff->setICCProfile(null);
		$round = TTIFF::fromString($tiff->toBinary());
		self::assertNull($round->getICCProfile());
		self::assertNull($round->getEXIF()->getIfd0()->getTag(TTIFF::ICCTag));

		// A tag that did not read as a profile is not one this class removes by not knowing it.
		$exif = new TEXIF();
		$exif->getIfd0()->setTagValues(TTIFF::WidthTag, TTIFFDataType::ULong, [16]);
		$exif->getIfd0()->setTagValues(TTIFF::HeightTag, TTIFFDataType::ULong, [16]);
		$exif->getIfd0()->setTagValues(TTIFF::ICCTag, TTIFFDataType::URational, [[1, 2]]);
		$odd = TTIFF::fromString($exif->getTiff()->toBinary());
		self::assertNull($odd->getICCProfile());
		$round = TTIFF::fromString($odd->toBinary());
		self::assertSame(TTIFFDataType::URational, $round->getEXIF()->getIfd0()->getTag(TTIFF::ICCTag)->getType());
	}

	public function testNoMoreFieldsOfTheOtherPagesAreListedThanAreRead()
	{
		// Five pages after the first, each with a record set of its own; the first of them
		// holds bytes that are no record set.  Every field of every page was listed, with
		// a copy of its bytes and a function to write it, before the limit on how many are
		// read was looked at: a file of small pages cost many times its length.
		$exif = new TEXIF();
		$exif->setSignature('');
		$exif->getIfd0()->setTagValues(TTIFF::WidthTag, TTIFFDataType::ULong, [1]);
		foreach ([1, 2, 3, 4, 5] as $number) {
			$page = new TTIFFIfd();
			$exif->getTiff()->addIfd($page);
			$page->setTagValues(TTIFF::WidthTag, TTIFFDataType::ULong, [1]);
			$page->setTagValues(TEXIF::IptcTag, TTIFFDataType::Undefined, $number === 1 ? 'SECRET-junk1' : "\x1C\x02\x50\x00\x0CSECRET-page$number\x1C\x02\x83\x00\x01L");
		}
		$bytes = $exif->toBinary();
		$held = static fn (string $tiff): array => array_keys(array_filter(
			TTIFF::fromString($tiff)->getTiff()->getIfds(),
			static fn (TTIFFIfd $page): bool => $page->hasTag(TEXIF::IptcTag),
		));
		$rest = 'fields of other pages past those read';
		$report = [
			$rest => '3 fields, 69 bytes: XMP, IPTC and Photoshop fields of the pages after the first, past the 2 that are read',
			'IPTC fields of other pages not read' => '1 field, 12 bytes: held by a page after the first, and not what the field is for or one more than are read',
		];

		$few = TFewCopiesTIFF::fromString($bytes);
		self::assertSame($report, $few->getUnreadData());
		self::assertSame([], $few->getUnreadData(TPrivacyCategory::UnknownBlock));
		// A scrub of one category cleans the one that is read, and leaves and reports the rest.
		self::assertSame(1, $few->clearPrivateData(TPrivacyCategory::Author));
		$out = $few->toBinary();
		self::assertStringNotContainsString('SECRET-page2', $out);
		self::assertStringContainsString('SECRET-page5', $out);
		self::assertSame($report, TFewCopiesTIFF::fromString($out)->getUnreadData());
		self::assertSame([1, 2, 3, 4, 5], $held($out));

		// The unread go whole, each kind by its place: the ones past those read, and the
		// one among those read that is no record set.  The one that was read stays.
		$few = TFewCopiesTIFF::fromString($bytes);
		self::assertSame(2, $few->clearPrivateData(TPrivacyCategory::UnreadCarrier));
		$out = $few->toBinary();
		self::assertSame([2], $held($out));
		self::assertStringContainsString('SECRET-page2', $out);
		self::assertSame([], TFewCopiesTIFF::fromString($out)->getUnreadData());

		// Everything leaves nothing, and a second scrub finds nothing.
		$few = TFewCopiesTIFF::fromString($bytes);
		self::assertSame(3, $few->clearPrivateData());
		$out = $few->toBinary();
		self::assertStringNotContainsString('SECRET', $out);
		self::assertSame([2], $held($out));
		$round = TFewCopiesTIFF::fromString($out);
		self::assertSame([], $round->getUnreadData());
		self::assertSame(0, $round->clearPrivateData());

		// A file with no more fields than are read has none past them.
		$all = TTIFF::fromString($bytes);
		self::assertSame(['IPTC fields of other pages not read'], array_keys($all->getUnreadData()));
		self::assertSame(4, $all->clearPrivateData(TPrivacyCategory::Author));
	}

	public function testTheColorProfilesOfThePagesAfterTheFirstLoseTheirTextByCategory()
	{
		// Each page of a TIFF may hold a color profile of its own.  A scrub cleaned the
		// first page's of the device and the dates it names, and left every other page's.
		$profile = static function (string $page): string {
			$profile = TICCProfile::parse(ICCProfileBuilder::sRgb());
			$profile->setTag('dmnd', ICCProfileBuilder::descTag("SECRET-maker-$page"));
			$profile->setTag('calt', 'dtim' . "\0\0\0\0" . pack('n6', 2026, 1, strlen($page), 3, 4, 5));
			return $profile->toBinary();
		};
		$exif = new TEXIF();
		$exif->setSignature('');
		$exif->getIfd0()->setTagValues(TTIFF::WidthTag, TTIFFDataType::ULong, [1]);
		$exif->getIfd0()->setTagValues(TTIFF::ICCTag, TTIFFDataType::Undefined, $profile('first'));
		// Two pages hold the same profile, and the last one more than are read.
		foreach (['shared', 'shared', 'third', 'past'] as $name) {
			$page = new TTIFFIfd();
			$exif->getTiff()->addIfd($page);
			$page->setTagValues(TTIFF::WidthTag, TTIFFDataType::ULong, [1]);
			$page->setTagValues(TTIFF::ICCTag, $name === 'third' ? TTIFFDataType::UByte : TTIFFDataType::Undefined, $profile($name));
		}
		$bytes = $exif->toBinary();
		$tags = static fn (string $tiff): array => array_map(
			static fn (TTIFFIfd $page): ?array => TICCProfile::parse((string) $page->getTag(TTIFF::ICCTag)?->getBytes())?->getTagSignatures(),
			TTIFF::fromString($tiff)->getTiff()->getIfds(),
		);
		$colour = TICCProfile::parse(ICCProfileBuilder::sRgb())->getTagSignatures();

		$few = TFewCopiesTIFF::fromString($bytes);
		$past = 'ICC profile fields past those read';
		self::assertSame([$past => '1 profile, ' . strlen($profile('past')) . ' bytes: ICC profile fields of the directories of the file beside its own profile, past the 2 different ones that are read'], $few->getUnreadData());
		// A scrub of one category takes its tags out of every profile that is read, each
		// written to its own field in the type it had, and leaves and reports the rest.
		self::assertSame(4, $few->clearPrivateData(TPrivacyCategory::CameraModel));
		$out = $few->toBinary();
		self::assertSame(array_fill(0, 4, [...$colour, 'calt']) + [4 => [...$colour, 'dmnd', 'calt']], $tags($out));
		self::assertSame(TTIFFDataType::UByte, TTIFF::fromString($out)->getTiff()->getIfd(3)->getTag(TTIFF::ICCTag)->getType());
		self::assertSame([$past], array_keys(TFewCopiesTIFF::fromString($out)->getUnreadData()));

		// Everything leaves no text and no profile unread, and a second scrub finds nothing.
		$few = TFewCopiesTIFF::fromString($bytes);
		self::assertSame(9, $few->clearPrivateData());
		$out = $few->toBinary();
		self::assertSame(array_fill(0, 4, $colour) + [4 => null], $tags($out));
		self::assertStringNotContainsString('SECRET', $out);
		$round = TFewCopiesTIFF::fromString($out);
		self::assertSame([[], 0], [$round->getUnreadData(), $round->clearPrivateData()]);

		// A profile that is nothing but such tags describes no color, and goes whole.
		$exif = TTIFF::fromString($bytes)->getEXIF();
		$exif->getTiff()->getIfd(1)->setTagValues(TTIFF::ICCTag, TTIFFDataType::Undefined, ICCProfileBuilder::build(['dmnd' => ICCProfileBuilder::descTag('SECRET-maker')]));
		$tiff = TTIFF::fromString($exif->toBinary());
		self::assertSame(1 + 2 * 4, $tiff->clearPrivateData(TPrivacyCategory::CameraModel | TPrivacyCategory::Timestamp));
		self::assertSame(null, $tags($tiff->toBinary())[1]);
	}

	public function testTheColorProfilesOfThePicturesUnderAPageLoseTheirTextByCategory()
	{
		// The profiles of the pages after the first were cleaned by category, and those of
		// the pictures under a page, at any depth, and DNG's of the page itself were held
		// to the form of a profile and kept the device and the dates they named.
		$profile = static function (string $name): string {
			$profile = TICCProfile::parse(ICCProfileBuilder::sRgb());
			$profile->setTag('dmnd', ICCProfileBuilder::descTag("SECRET-maker-$name"));
			$profile->setTag('calt', 'dtim' . "\0\0\0\0" . pack('n6', 2026, 1, strlen($name), 3, 4, 5));
			return $profile->toBinary();
		};
		$exif = new TEXIF();
		$exif->setSignature('');
		$exif->getIfd0()->setTagValues(TTIFF::WidthTag, TTIFFDataType::ULong, [1]);
		$exif->getIfd0()->setTagValues(TTIFF::ICCTag, TTIFFDataType::Undefined, $profile('file'));
		$exif->getIfd0()->setTagValues(50831, TTIFFDataType::UByte, $profile('as shot'));
		$under = new TTIFFIfd();
		$exif->getIfd0()->setTagValues(TTIFFDocument::SubIfdsTag, TTIFFDataType::ULong, [0])->setSubIfd($under);
		$under->setTagValues(TTIFF::WidthTag, TTIFFDataType::ULong, [1]);
		$under->setTagValues(TTIFF::ICCTag, TTIFFDataType::Undefined, $profile('under'));
		$deeper = new TTIFFIfd();
		$under->setTagValues(TTIFFDocument::SubIfdsTag, TTIFFDataType::ULong, [0])->setSubIfd($deeper);
		$deeper->setTagValues(TTIFF::WidthTag, TTIFFDataType::ULong, [1]);
		$deeper->setTagValues(TTIFF::ICCTag, TTIFFDataType::UByte, $profile('deeper'));
		$bytes = $exif->toBinary();
		$tags = static function (string $tiff): array {
			$found = [];
			foreach (TTIFF::fromString($tiff)->getTiff()->getAllIfds() as $directory) {
				foreach ([TTIFF::ICCTag, 50831] as $id) {
					$tag = $directory->getTag($id);
					if ($tag !== null) {
						$found[] = [$id, $tag->getType(), TICCProfile::parse($tag->getBytes())?->getTagSignatures()];
					}
				}
			}
			return $found;
		};
		$colour = TICCProfile::parse(ICCProfileBuilder::sRgb())->getTagSignatures();

		// Each is cleaned by category where it lies, in the type its field had.
		$tiff = TTIFF::fromString($bytes);
		self::assertSame([], $tiff->getUnreadData());
		self::assertSame(4, $tiff->clearPrivateData(TPrivacyCategory::CameraModel));
		$out = $tiff->toBinary();
		self::assertStringNotContainsString('SECRET', $out);
		self::assertSame([
			[TTIFF::ICCTag, TTIFFDataType::Undefined, [...$colour, 'calt']], [50831, TTIFFDataType::UByte, [...$colour, 'calt']],
			[TTIFF::ICCTag, TTIFFDataType::Undefined, [...$colour, 'calt']], [TTIFF::ICCTag, TTIFFDataType::UByte, [...$colour, 'calt']],
		], $tags($out));
		self::assertSame(0, TTIFF::fromString($out)->clearPrivateData(TPrivacyCategory::CameraModel));

		// Past the profiles that are read, the deepest is an unread carrier, reported and
		// removed on request; a second scrub finds nothing.
		$few = TFewCopiesTIFF::fromString($bytes);
		$past = '1 profile, ' . strlen($profile('deeper')) . ' bytes: ICC profile fields of the directories of the file beside its own profile, past the 2 different ones that are read';
		self::assertSame(['ICC profile fields past those read' => $past], $few->getUnreadData());
		self::assertSame(1 + 3 * 2, $few->clearPrivateData(TPrivacyCategory::UnreadCarrier | TPrivacyCategory::CameraModel | TPrivacyCategory::Timestamp));
		$out = $few->toBinary();
		self::assertSame([[TTIFF::ICCTag, TTIFFDataType::Undefined, $colour], [50831, TTIFFDataType::UByte, $colour], [TTIFF::ICCTag, TTIFFDataType::Undefined, $colour]], $tags($out));
		$round = TFewCopiesTIFF::fromString($out);
		self::assertSame([[], 0], [$round->getUnreadData(), $round->clearPrivateData()]);
	}

	public function testTheHeaderOfTheColorProfileOfEveryPageIsClearedWhereAsked()
	{
		// Each page's profile names in its header the device and when it was made: kept by
		// a scrub, reported, and cleared by category in every page where the file is asked.
		$profile = static function (string $model): string {
			$profile = TICCProfile::parse(ICCProfileBuilder::sRgb());
			$profile->setModel($model);
			return $profile->toBinary();
		};
		$exif = new TEXIF();
		$exif->setSignature('');
		$exif->getIfd0()->setTagValues(TTIFF::WidthTag, TTIFFDataType::ULong, [1]);
		$exif->getIfd0()->setTagValues(TTIFF::ICCTag, TTIFFDataType::Undefined, $profile('SEC1'));
		// Two pages hold the same profile, reported once; one a profile whose header says
		// nothing; and the last one more than a file that reads two different ones reads.
		foreach (['SEC2', 'SEC2', '', 'SEC5'] as $model) {
			$page = new TTIFFIfd();
			$exif->getTiff()->addIfd($page);
			$page->setTagValues(TTIFF::WidthTag, TTIFFDataType::ULong, [1]);
			$page->setTagValues(TTIFF::ICCTag, TTIFFDataType::Undefined, $model === '' ? ICCProfileBuilder::build(['wtpt' => ICCProfileBuilder::xyzTag(0.9642, 1.0, 0.8249)], ['date' => [0, 0, 0, 0, 0, 0]]) : $profile($model));
		}
		$bytes = $exif->toBinary();
		$tiff = TTIFF::fromString($bytes);
		self::assertSame(
			['ICC profile' => ['Model' => 'SEC1'], 'ICC profile 1 (field 34675)' => ['Model' => 'SEC2'], 'ICC profile 3 (field 34675)' => ['Model' => 'SEC5']],
			$tiff->getProfileHeaderFields(TPrivacyCategory::CameraModel),
		);
		self::assertSame([0, $bytes], [$tiff->clearPrivateData(TPrivacyCategory::CameraModel), $tiff->toBinary()]);
		$tiff->setClearProfileHeader(true);
		self::assertSame([4, 4], [$tiff->clearPrivateData(TPrivacyCategory::CameraModel), $tiff->clearPrivateData(TPrivacyCategory::Timestamp)]);
		$again = TTIFF::fromString($tiff->toBinary());
		$again->setClearProfileHeader(true);
		self::assertSame([[], 0], [$again->getProfileHeaderFields(), $again->clearPrivateData()]);
		// A profile past those read is an unread carrier, and not reported here.
		self::assertSame(['ICC profile', 'ICC profile 1 (field 34675)'], array_keys(TFewCopiesTIFF::fromString($bytes)->getProfileHeaderFields()));
	}

	public function testAFileThatNamesStripsItCannotTellApartIsNotWrittenWithoutThem()
	{
		// The second page has two strip offsets and one byte count.  Its strips are not
		// held, and the file was written all the same: shorter, with offsets that named
		// places where the strips no longer were, and nothing said so.
		$tiff = "II*\0" . pack('V', 8) . pack('v', 1) . pack('vvVV', 256, 4, 1, 2) . pack('V', 26)
			. pack('v', 3) . pack('vvVV', 256, 4, 1, 2) . pack('vvVV', 273, 4, 2, 68) . pack('vvVV', 279, 4, 1, 12)
			. pack('V', 0) . pack('VV', 76, 88) . 'STRIP-ONE!!!STRIP-TWO!!!';
		$why = 'tag 273 has 2 offsets but 1 byte counts';

		$file = TTIFF::fromString($tiff);
		self::assertSame([$why], $file->getTiff()->getWarnings());
		self::assertCount(1, $file->getTiff()->getUnplacedBlocks());
		$file->setWriteAsRead(true);
		$source = TestIOHelper::dataResource($tiff);
		$lazy = TTIFF::fromStreamLazy($source);
		$target = TestIOHelper::memoryResource();
		$writes = [
			'toBinary' => static fn () => $file->toBinary(),
			'getIsAsRead' => static fn () => $file->getIsAsRead(),
			'streamTo' => static fn () => $file->streamTo(TestIOHelper::memoryResource()),
			'a lazy streamTo' => static fn () => $lazy->streamTo($target),
			'a lazy toBinary' => static fn () => $lazy->toBinary(),
		];
		foreach ($writes as $name => $write) {
			try {
				$write();
				self::fail("$name wrote the file without its strips");
			} catch (\Prado\Exceptions\TIOException $e) {
				self::assertStringContainsString($why, $e->getMessage(), $name);
			}
		}
		self::assertSame(0, ftell($target), 'nothing was written before the refusal');
		// A scrub changes nothing of that: the file is refused, not written without them.
		$file->clearPrivateData();
		try {
			$file->toBinary();
			self::fail('a scrubbed file was written without its strips');
		} catch (\Prado\Exceptions\TIOException $e) {
			self::assertStringContainsString($why, $e->getMessage());
		}

		// Writing it without them is the caller's to choose.
		foreach ([$file, $lazy] as $which) {
			self::assertSame(1, $which->getTiff()->removeUnplacedBlocks());
			$round = TTIFF::fromString($which->toBinary());
			self::assertSame([256], array_keys($round->getTiff()->getIfd(1)->getTags()));
			self::assertSame([], $round->getTiff()->getWarnings());
		}
		fclose($source);
		fclose($target);
	}
}

/** A directory with room for four fields. */
class TNarrowIfd extends TTIFFIfd
{
	public const MaxEntries = 4;
}

/** An EXIF whose directories have room for four fields. */
class TNarrowExif extends TEXIF
{
	public const IfdClass = TNarrowIfd::class;
}

/** A TIFF whose first directory has room for four fields. */
class TNarrowTIFF extends TTIFF
{
	public const ExifClass = TNarrowExif::class;
}

/** A TIFF that reads the carrier fields of fewer of its pages than most. */
class TFewCopiesTIFF extends TTIFF
{
	public const MaxFurtherCopies = 2;
}
