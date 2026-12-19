<?php

use Prado\IO\Image\ICC\TICCProfile;
use Prado\IO\Image\Meta\TEXIF;
use Prado\IO\Image\TPrivacyCategory;
use Prado\IO\Image\Meta\TEXIFTags;
use Prado\IO\Image\TIFF\TTIFFDataType;
use Prado\IO\Image\TIFF\TTIFFDocument;
use Prado\IO\Image\TIFF\TTIFFIfd;
use Prado\IO\Image\TTIFF;
use Prado\IO\Image\TJPEG;

/** An Exif block that shows what it takes each field for. */
class TOpenEXIF extends TEXIF
{
	public const PrivacyTags = parent::PrivacyTags;

	public const PictureTags = parent::PictureTags;

	public const MainSpace = parent::MainSpace;

	public const UnvouchedTags = parent::UnvouchedTags;

	public const FieldForms = parent::FieldForms;

	public const TypeForms = parent::TypeForms;

	public static function category(string $space, int $id): int
	{
		return static::fieldCategory($space, $id);
	}

	public static function form(string $space, int $id): ?array
	{
		return static::fieldForm($space, $id);
	}
}

/** An Exif block that reads and cleans no more than two different color profiles. */
class TFewProfilesEXIF extends TEXIF
{
	public const MaxFurtherCopies = 2;
}

/** A JPEG whose Exif block reads no more than two different color profiles. */
class TFewProfilesJPEG extends TJPEG
{
	public const ExifClass = TFewProfilesEXIF::class;
}

/**
 * TEXIF::clearPrivateData(): removing identifying information by TPrivacyCategory category.
 * Every flag must remove exactly its category and nothing else, and the picture-describing
 * fields (exposure, colour, dimensions) must always survive.
 */
class TEXIFPrivacyTest extends PHPUnit\Framework\TestCase
{
	/** What the report says of a field kept by its number and not in the form of its definition. */
	private const Misheld = 'kept for the picture by their number, and stored in a type, at a length or in a layout that number does not have';

	/**
	 * An EXIF carrying every identifying category plus a few non-identifying picture
	 * fields, reparsed so it is a realistic on-disk block (pinned maker note, real IFDs).
	 */
	private function loaded(): TEXIF
	{
		$exif = new TEXIF();
		foreach ([
			'Make' => 'TestCam', 'Model' => 'ZZ-1', 'LensModel' => '50mm f/1.8',
			'Software' => 'Editor 1.0', 'HostComputer' => 'janes-laptop',
			'Artist' => 'Jane Doe', 'Copyright' => '(c) Jane Doe', 'CameraOwnerName' => 'Jane',
			'ImageDescription' => 'At home with the kids', 'UserComment' => 'birthday',
			'DateTime' => '2026:01:01 12:00:00', 'DateTimeOriginal' => '2026:01:01 12:00:00', 'SubSecTimeOriginal' => '123',
			'BodySerialNumber' => 'SN-000123', 'LensSerialNumber' => 'LS-999', 'ImageUniqueID' => 'deadbeef',
			// non-identifying picture fields that must survive every scrub
			'FNumber' => 2.8, 'ExposureTime' => 0.008, 'ISOSpeedRatings' => 400,
		] as $name => $value) {
			$exif->setValueByName($name, $value);
		}
		$exif->setLatitude(34.05);
		$exif->setLongitude(-118.24);
		$exif->getExifIfd(true)->setTagValues(TEXIF::MakerNoteTag, TTIFFDataType::Undefined, 'MAKER-PRIVATE-DATA-1234');
		$exif->getInteropIfd(true)->setTagValues(1, TTIFFDataType::Ascii, "R98\0");
		$exif->setThumbnail("\xFF\xD8\xFF\xD9");
		return TEXIF::fromSegment($exif->toBinary());
	}

	/** Reparses after a scrub so the assertion is about what survives composition. */
	private function scrubbed(int $types): TEXIF
	{
		$exif = $this->loaded();
		$exif->clearPrivateData($types);
		return TEXIF::fromSegment($exif->toBinary());
	}

	/** @return array<string, callable(TEXIF): bool> A probe per category: true when the category is still present. */
	private function probes(): array
	{
		return [
			'Location' => fn (TEXIF $e): bool => $e->getLatitude() !== null,
			'Author' => fn (TEXIF $e): bool => $e->getValueByName('Artist') !== null,
			'Description' => fn (TEXIF $e): bool => $e->getValueByName('UserComment') !== null,
			'CameraModel' => fn (TEXIF $e): bool => $e->getValueByName('Make') !== null,
			'SerialNumber' => fn (TEXIF $e): bool => $e->getValueByName('BodySerialNumber') !== null,
			'Timestamp' => fn (TEXIF $e): bool => $e->getValueByName('DateTime') !== null,
			'Software' => fn (TEXIF $e): bool => $e->getValueByName('Software') !== null,
			'MakerNote' => fn (TEXIF $e): bool => $e->getMakernoteData() !== null,
			'Thumbnail' => fn (TEXIF $e): bool => $e->getThumbnail() !== null,
			'Interoperability' => fn (TEXIF $e): bool => $e->getInteropIfd() !== null,
		];
	}

	private function flagFor(string $name): int
	{
		return constant(TPrivacyCategory::class . '::' . $name);
	}

	public function testTheFixtureCarriesEveryCategory()
	{
		$exif = $this->loaded();
		foreach ($this->probes() as $name => $probe) {
			self::assertTrue($probe($exif), "fixture should carry $name");
		}
	}

	public function testEachFlagRemovesExactlyItsCategory()
	{
		foreach ($this->probes() as $name => $probe) {
			$exif = $this->scrubbed($this->flagFor($name));
			self::assertFalse($probe($exif), "$name should be removed by its own flag");
			foreach ($this->probes() as $other => $otherProbe) {
				if ($other !== $name) {
					self::assertTrue($otherProbe($exif), "$name flag must not remove $other");
				}
			}
			// The picture-describing fields always survive.
			self::assertNotNull($exif->getValueByName('FNumber'), "$name must keep FNumber");
			self::assertNotNull($exif->getValueByName('ExposureTime'), "$name must keep ExposureTime");
		}
	}

	public function testDefaultClearsEverythingIdentifying()
	{
		$exif = $this->loaded();
		$removed = $exif->clearPrivateData();   // TPrivacyCategory::All
		self::assertGreaterThan(10, $removed);

		$exif = TEXIF::fromSegment($exif->toBinary());
		foreach ($this->probes() as $name => $probe) {
			self::assertFalse($probe($exif), "All should remove $name");
		}
		// ...and only the identifying data: the photo is still a described photo.
		self::assertNotNull($exif->getValueByName('FNumber'));
		self::assertNotNull($exif->getValueByName('ExposureTime'));
		self::assertNotNull($exif->getValueByName('ISOSpeedRatings'));

		// Every listed tag in every category is really gone, not just the probes.
		foreach (['Model', 'LensModel', 'HostComputer', 'Copyright', 'CameraOwnerName', 'ImageDescription',
			'DateTimeOriginal', 'SubSecTimeOriginal', 'LensSerialNumber', 'ImageUniqueID'] as $name) {
			self::assertNull($exif->getValueByName($name), "$name should be gone");
		}
		self::assertNull($exif->getLongitude());
		self::assertNull($exif->getGpsIfd());
	}

	public function testAllIsEveryBitSet()
	{
		self::assertSame(-1, TPrivacyCategory::All);
		foreach (['Location', 'Author', 'Description', 'CameraModel', 'SerialNumber', 'Timestamp',
			'Software', 'MakerNote', 'Thumbnail', 'Interoperability'] as $name) {
			$flag = $this->flagFor($name);
			self::assertSame($flag, TPrivacyCategory::All & $flag, "All must include $name");
			// One bit per category.
			self::assertSame(1, substr_count(decbin($flag), '1'), "$name must be a single bit");
		}
		// The presets are unions of their parts.
		self::assertSame(TPrivacyCategory::Author | TPrivacyCategory::SerialNumber | TPrivacyCategory::MakerNote, TPrivacyCategory::Identity);
		self::assertSame(TPrivacyCategory::Location | TPrivacyCategory::Timestamp | TPrivacyCategory::Software, TPrivacyCategory::Provenance);
	}

	public function testCategoriesAreDistinctBits()
	{
		$flags = [TPrivacyCategory::Location, TPrivacyCategory::Author, TPrivacyCategory::Description, TPrivacyCategory::CameraModel,
			TPrivacyCategory::SerialNumber, TPrivacyCategory::Timestamp, TPrivacyCategory::Software, TPrivacyCategory::MakerNote,
			TPrivacyCategory::Thumbnail, TPrivacyCategory::Interoperability];
		self::assertCount(count($flags), array_unique($flags), 'no two categories share a bit');
		foreach ($flags as $a) {
			foreach ($flags as $b) {
				if ($a !== $b) {
					self::assertSame(0, $a & $b, 'category bits must not overlap');
				}
			}
		}
	}

	public function testNegationKeepsTheExcludedCategory()
	{
		$exif = $this->scrubbed(TPrivacyCategory::All & ~TPrivacyCategory::CameraModel);
		self::assertSame('TestCam', $exif->getValueByName('Make'));
		self::assertSame('ZZ-1', $exif->getValueByName('Model'));
		self::assertNull($exif->getValueByName('Artist'));
		self::assertNull($exif->getLatitude());
	}

	public function testCombinedFlagsAndPresets()
	{
		$exif = $this->scrubbed(TPrivacyCategory::Location | TPrivacyCategory::Identity);
		self::assertNull($exif->getLatitude());
		self::assertNull($exif->getValueByName('Artist'));
		self::assertNull($exif->getValueByName('BodySerialNumber'));
		self::assertNull($exif->getMakernoteData());
		// Not in the combination: still present.
		self::assertNotNull($exif->getValueByName('DateTime'));
		self::assertNotNull($exif->getValueByName('Make'));

		$exif = $this->scrubbed(TPrivacyCategory::Provenance);
		self::assertNull($exif->getLatitude());
		self::assertNull($exif->getValueByName('DateTime'));
		self::assertNull($exif->getValueByName('Software'));
		self::assertNotNull($exif->getValueByName('Artist'));
	}

	public function testReturnsTheRemovedCountAndIsIdempotent()
	{
		$exif = $this->loaded();
		$first = $exif->clearPrivateData();
		self::assertGreaterThan(0, $first);
		self::assertSame(0, $exif->clearPrivateData(), 'a second scrub finds nothing');
	}

	public function testZeroFlagsRemovesNothing()
	{
		$exif = $this->loaded();
		self::assertSame(0, $exif->clearPrivateData(0));
		foreach ($this->probes() as $name => $probe) {
			self::assertTrue($probe($exif), "0 must not remove $name");
		}
	}

	public function testEmptyAndPartialExifDoNotFail()
	{
		self::assertSame(0, (new TEXIF())->clearPrivateData());

		// A block with only picture fields and no GPS/EXIF sub-IFDs.
		$exif = new TEXIF();
		$exif->setValueByName('FNumber', 4.0);
		self::assertSame(0, $exif->clearPrivateData());
		self::assertNotNull($exif->getValueByName('FNumber'));
	}

	public function testScrubbingNeverCreatesDirectoriesAsASideEffect()
	{
		// An EXIF with only IFD0 fields: clearing must remove from directories that exist,
		// never conjure an empty EXIF/GPS/Interoperability IFD in order to remove from it.
		$exif = new TEXIF();
		$exif->setValueByName('Make', 'X');
		self::assertNull($exif->getExifIfd());
		self::assertNull($exif->getGpsIfd());

		$exif->clearPrivateData();
		self::assertNull($exif->getExifIfd(), 'no EXIF IFD created');
		self::assertNull($exif->getGpsIfd(), 'no GPS IFD created');
		self::assertNull($exif->getInteropIfd(), 'no Interoperability IFD created');
		self::assertCount(1, $exif->getTiff()->getIfds(), 'the IFD chain is unchanged');
		self::assertNull(TEXIF::fromSegment($exif->toBinary())->getValueByName('Make'));
	}

	public function testGpsRemovalDropsTheWholeDirectory()
	{
		$exif = $this->scrubbed(TPrivacyCategory::Location);
		self::assertNull($exif->getGpsIfd());
		self::assertNull($exif->getIfd0()->getTag(34853), 'the GPS pointer tag is gone');
		self::assertNull($exif->getLatitude());
		self::assertNull($exif->getLongitude());
	}

	public function testThumbnailRemovalDropsIfd1Entirely()
	{
		$exif = $this->scrubbed(TPrivacyCategory::Thumbnail);
		self::assertNull($exif->getThumbnail());
		self::assertNull($exif->getThumbnailIfd(), 'IFD1 itself is removed, not just the pointer pair');
	}

	public function testTheOtherPagesOfATiffAreNotThumbnails()
	{
		// Three pages, each a picture of one pixel with its strip after its directory.  In
		// an Exif block the second directory is the thumbnail; in a TIFF file it is page 2.
		$pages = function (array $extra = []): string {
			$out = "II*\0" . pack('V', 8);
			for ($page = 0; $page < 3; $page++) {
				$fields = [[256, 4, 1, 1], [257, 4, 1, 1], [258, 3, 1, 8], [259, 3, 1, 1], [262, 3, 1, 1], [273, 4, 1, 0], [279, 4, 1, 1]];
				$fields = array_merge($extra[$page] ?? [], $fields);
				sort($fields);
				$at = strlen($out);
				$length = 2 + 12 * count($fields) + 4;
				$out .= pack('v', count($fields));
				foreach ($fields as [$id, $type, $count, $value]) {
					$out .= pack('vvVV', $id, $type, $count, $id === 273 ? $at + $length : $value);
				}
				$out .= pack('V', $page < 2 ? $at + $length + 2 : 0) . chr(0x41 + $page) . "\0";
			}
			return $out;
		};
		$tiff = \Prado\IO\Image\TTIFF::fromString($pages());
		self::assertSame(0, $tiff->clearPrivateData(TPrivacyCategory::Thumbnail));
		self::assertCount(3, $tiff->getEXIF()->getTiff()->getIfds());

		// A page that says it is a reduced version of another is a thumbnail, by either tag.
		$tiff = \Prado\IO\Image\TTIFF::fromString($pages([1 => [[TEXIF::NewSubfileTypeTag, 4, 1, 1]], 2 => [[TEXIF::SubfileTypeTag, 3, 1, 2]]]));
		self::assertSame(1, $tiff->clearPrivateData(TPrivacyCategory::Thumbnail));
		self::assertCount(1, $tiff->getEXIF()->getTiff()->getIfds());
		$tiff = \Prado\IO\Image\TTIFF::fromString($pages([2 => [[TEXIF::NewSubfileTypeTag, 4, 1, 3]]]));
		self::assertSame(1, $tiff->clearPrivateData(TPrivacyCategory::Thumbnail));
		$ifds = \Prado\IO\Image\TTIFF::fromString($tiff->toBinary())->getEXIF()->getTiff()->getIfds();
		self::assertCount(2, $ifds);
		self::assertSame(['B'], $ifds[1]->getTag(273)->getExternalData());

		// A page marked as a page of a document, or with the tag in a type it does not take, is a page.
		$tiff = \Prado\IO\Image\TTIFF::fromString($pages([1 => [[TEXIF::NewSubfileTypeTag, 4, 1, 2]], 2 => [[TEXIF::NewSubfileTypeTag, 5, 1, 0]]]));
		self::assertSame(0, $tiff->clearPrivateData(TPrivacyCategory::Thumbnail));

		// A thumbnail set on an Exif block and not yet given its directory is removed all the same.
		$exif = new TEXIF();
		$exif->setThumbnail("\xFF\xD8\xFF\xD9");
		self::assertSame(1, $exif->clearPrivateData(TPrivacyCategory::Thumbnail));
		self::assertNull($exif->getThumbnail());
		self::assertSame(0, $exif->clearPrivateData(TPrivacyCategory::Thumbnail));
	}

	public function testAReducedPictureUnderSubIfdsGoesWithTheThumbnails()
	{
		// A reduced copy of the picture under SubIFDs is a thumbnail as a page that says so
		// is: it stayed through a scrub of the thumbnails, not being in the chain.
		$picture = static function (string $strip, array $extra = []): TTIFFIfd {
			$ifd = new TTIFFIfd();
			foreach ([[256, 1], [257, 1], [258, 8], [259, 1], [262, 1], ...$extra] as [$id, $value]) {
				$ifd->setTagValues($id, TTIFFDataType::ULong, [$value]);
			}
			$ifd->setTagValues(273, TTIFFDataType::ULong, [0])->setExternalData([$strip]);
			return $ifd;
		};
		$document = new TTIFFDocument();
		$page = $picture('A');
		$page->setTagValues(TTIFFDocument::SubIfdsTag, TTIFFDataType::Ifd, [0, 0])->setSubIfds([
			$picture('S', [[TEXIF::NewSubfileTypeTag, 1]]),
			$picture('F'),
		]);
		$document->addIfd($page);
		$tiff = TTIFF::fromString($document->toBinary());
		self::assertSame(1, $tiff->clearPrivateData(TPrivacyCategory::Thumbnail));
		$under = TTIFF::fromString($tiff->toBinary())->getEXIF()->getIfd0()->getTag(TTIFFDocument::SubIfdsTag)->getSubIfds();
		self::assertSame([['F']], array_map(static fn (TTIFFIfd $ifd): array => $ifd->getTag(273)->getExternalData(), $under));

		// One that is all there is under a page goes with its field.
		$document->getIfd(0)->getTag(TTIFFDocument::SubIfdsTag)->setSubIfds([$picture('S', [[TEXIF::SubfileTypeTag, 2]])]);
		$tiff = TTIFF::fromString($document->toBinary());
		self::assertSame(1, $tiff->clearPrivateData(TPrivacyCategory::Thumbnail));
		self::assertNull($tiff->getEXIF()->getIfd0()->getTag(TTIFFDocument::SubIfdsTag));
		self::assertSame(0, $tiff->clearPrivateData(TPrivacyCategory::Thumbnail));
	}

	public function testTheJpegStreamOfASecondPageIsThatPagesAndNoThumbnail()
	{
		// Read as the thumbnail of an Exif block, it was kept and written again after the
		// scrub had removed the field that named it, and the next scrub found it.
		$preview = "\xFF\xD8\xFF\xFE\0\x10SECRET-preview\xFF\xD9";
		$document = new TTIFFDocument();
		foreach ([false, true] as $second) {
			$page = new TTIFFIfd();
			$page->setTagValues(256, TTIFFDataType::ULong, [1]);
			$page->setTagValues(257, TTIFFDataType::ULong, [1]);
			if ($second) {
				$page->setTagValues(TEXIF::ThumbnailOffsetTag, TTIFFDataType::ULong, [0])->setExternalData([$preview]);
			}
			$document->addIfd($page);
		}
		$tiff = TTIFF::fromString($document->toBinary());
		self::assertSame($preview, $tiff->getEXIF()->getThumbnail());
		self::assertSame(2, $tiff->clearPrivateData(TPrivacyCategory::Thumbnail), 'the offset and the length');
		$written = $tiff->toBinary();
		self::assertStringNotContainsString('SECRET', $written);
		self::assertSame(0, TTIFF::fromString($written)->clearPrivateData());

		// Read lazily, it is carried as the strips are, and read when it is asked for.
		$lazy = TTIFF::fromStreamLazy(TestIOHelper::dataResource($document->toBinary()));
		self::assertSame($preview, $lazy->getEXIF()->getThumbnail());
	}

	public function testEveryKnownFieldIsOneOfTheThreeThingsAScrubKnows()
	{
		// A field describes the picture and is kept, or identifies someone or something
		// and is removed by its category, or is of no known purpose: reported, and removed
		// when that is asked for.  A list of what to remove alone leaves in the file
		// whatever it does not name, and says nothing of it.
		$private = array_merge(...array_values(TOpenEXIF::PrivacyTags));
		self::assertSame($private, array_values(array_unique($private)), 'a field is removed by one category');
		self::assertSame(TOpenEXIF::PictureTags, array_values(array_unique(TOpenEXIF::PictureTags)));
		self::assertSame([], array_values(array_intersect($private, TOpenEXIF::PictureTags)), 'and is not kept as well');
		// A field with a name and nothing more to go by is in neither list: it is unknown.
		$unvouched = TOpenEXIF::UnvouchedTags;
		self::assertSame([], array_values(array_intersect($unvouched, [...$private, ...TOpenEXIF::PictureTags])));
		$flags = array_keys(TOpenEXIF::PrivacyTags);
		foreach ([TEXIFTags::TIFF, TEXIFTags::EXIF, TEXIFTags::Meta] as $group) {
			foreach (array_keys(TEXIFTags::Definitions[$group]) as $id) {
				$category = TOpenEXIF::category(TOpenEXIF::MainSpace, $id);
				if (in_array($id, $unvouched, true)) {
					self::assertSame(TPrivacyCategory::UnknownBlock, $category, "$group field $id is vouched for by nothing");
					continue;
				}
				self::assertTrue($category === 0 || in_array($category, $flags, true), "$group field $id is kept or is private");
				self::assertSame(in_array($id, $private, true), $category !== 0, "$group field $id");
				self::assertNotContains($id, TOpenEXIF::PictureTags, "$group field $id is known already");
			}
		}
		foreach ($unvouched as $id) {
			self::assertSame(TPrivacyCategory::UnknownBlock, TOpenEXIF::category(TOpenEXIF::MainSpace, $id), "field $id");
		}
		// What stores the raster of a TIFF file is the picture, and each field kept as the
		// picture's stays with it when the file's EXIF is replaced.
		self::assertSame([], array_values(array_diff(TOpenEXIF::PictureTags, TTIFF::ImageTags)));
		// But for the free space a TIFF file names, which stays with the file's own fields
		// and is the file's bytes, and which no reader of the picture reads.
		$free = [288, 289];
		self::assertSame($free, array_values(array_intersect(TOpenEXIF::UnvouchedTags, TTIFF::ImageTags)));
		foreach (array_diff([...TTIFF::ImageTags, ...TTIFF::ResolutionTags, ...TOpenEXIF::PictureTags], $free) as $id) {
			self::assertSame(0, TOpenEXIF::category(TOpenEXIF::MainSpace, $id), "field $id");
		}
		self::assertSame(TPrivacyCategory::UnknownBlock, TOpenEXIF::category(TOpenEXIF::MainSpace, 0x7777));
		// The GPS and Interoperability directories number their fields for themselves; a
		// field their tables do not define goes with the category its number has, as it
		// would from any other directory, and is otherwise of unknown purpose.
		self::assertSame(0, TOpenEXIF::category(TEXIFTags::GPS, 2));
		self::assertSame(TPrivacyCategory::Author, TOpenEXIF::category(TEXIFTags::GPS, 315));
		self::assertSame(0, TOpenEXIF::category(TEXIFTags::Interoperability, 4096));
		self::assertSame(TPrivacyCategory::Location, TOpenEXIF::category(TEXIFTags::Interoperability, TTIFFDocument::GpsIfdTag));
		self::assertSame(TPrivacyCategory::UnknownBlock, TOpenEXIF::category(TEXIFTags::Interoperability, 3));
		// A directory behind any other pointer holds ids there is no table for: none of its
		// fields is known, whatever its id would be in a directory that has one.
		self::assertSame(TPrivacyCategory::UnknownBlock, TOpenEXIF::category('', 0x7777));
		self::assertSame(TPrivacyCategory::UnknownBlock, TOpenEXIF::category('', 315));
	}

	public function testTheTimeAPositionWasFixedGoesWithTheOtherTimes()
	{
		// Filed under the position alone, a scrub of the times left the date and the time
		// of day the picture was taken, to the second, in the GPS directory.
		$build = static function (bool $position): TEXIF {
			$exif = new TEXIF();
			$exif->getIfd0()->setTagValues(33434, TTIFFDataType::URational, [[1, 60]]);
			$gps = $exif->getGpsIfd(true);
			$gps->setTagValues(TEXIF::GpsTimeStampTag, TTIFFDataType::URational, [[3, 1], [4, 1], [5, 1]]);
			$gps->setTagValues(TEXIF::GpsDateStampTag, TTIFFDataType::Ascii, "2026:01:02\0");
			if ($position) {
				$gps->setTagValues(2, TTIFFDataType::URational, [[59, 1], [54, 1], [0, 1]]);
			}
			return TEXIF::fromSegment($exif->toBinary());
		};
		$exif = $build(true);
		self::assertSame(2, $exif->clearPrivateData(TPrivacyCategory::Timestamp));
		self::assertSame([2], array_keys(TEXIF::fromSegment($exif->toBinary())->getGpsIfd()->getTags()), 'the position is left');
		// With nothing else in it, the directory is not kept for its pointer's sake.
		$exif = $build(false);
		self::assertSame(2, $exif->clearPrivateData(TPrivacyCategory::Timestamp));
		$round = TEXIF::fromSegment($exif->toBinary());
		self::assertNull($round->getGpsIfd());
		self::assertSame([33434], array_keys($round->getIfd0()->getTags()));
		// The position takes all of it, as before.
		$exif = $build(true);
		self::assertSame(1, $exif->clearPrivateData(TPrivacyCategory::Location));
		self::assertNull(TEXIF::fromSegment($exif->toBinary())->getGpsIfd());
	}

	public function testAPrivateFieldInTheGpsOrInteroperabilityDirectoryGoesWithItsCategory()
	{
		// Fields are removed by their category from whichever directory holds them.  Put
		// under the Interoperability or the GPS directory, an artist stayed through a scrub
		// of authors, and was said to be only of unknown purpose.
		$exif = new TEXIF();
		$exif->setValueByName('InteroperabilityIndex', 'R98');
		$exif->getInteropIfd()->setTagValues(315, TTIFFDataType::Ascii, "SECRET-artist\0");
		$exif->getInteropIfd()->setTagValues(270, TTIFFDataType::Ascii, "SECRET-caption\0");
		$exif->setValueByName('GPSAltitude', 12.5);
		$exif->getGpsIfd()->setTagValues(33432, TTIFFDataType::Ascii, "SECRET-copyright\0");
		$exif->getGpsIfd()->setTagValues(0x7777, TTIFFDataType::Ascii, "unknown\0");
		$exif = TEXIF::fromSegment($exif->toBinary());
		self::assertSame(['fields of unknown purpose' => '1 field, 8 bytes: not a field this library knows'], $exif->getUnreadData());
		$counts = [$exif->clearPrivateData(TPrivacyCategory::Author), $exif->clearPrivateData(TPrivacyCategory::Author)];
		$round = TEXIF::fromSegment($exif->toBinary());
		self::assertSame([2, 0], $counts, 'removed once');
		self::assertSame([[1, 270], [6, 0x7777]], [array_keys($round->getInteropIfd()->getTags()), array_keys($round->getGpsIfd()->getTags())]);
		self::assertSame(1, $round->clearPrivateData(TPrivacyCategory::Description));
		self::assertStringNotContainsString('SECRET', $round->toBinary());
	}

	public function testADirectoryTheFileAlreadyHadEmptyIsLeftWithItsPointer()
	{
		// A scrub drops the pointer of a directory it emptied.  One that was empty as the
		// file came is the file's own, and nothing of it is a scrub's to change.
		$exif = new TEXIF();
		$exif->getIfd0()->setTagValues(315, TTIFFDataType::Ascii, "artist\0");
		$exif->getIfd0()->setTagValues(TTIFFDocument::SubIfdsTag, TTIFFDataType::ULong, [0])->setSubIfd(new TTIFFIfd());
		$exif = TEXIF::fromSegment($exif->toBinary());
		self::assertSame(1, $exif->clearPrivateData(TPrivacyCategory::Author));
		$round = TEXIF::fromSegment($exif->toBinary());
		self::assertSame([TTIFFDocument::SubIfdsTag], array_keys($round->getIfd0()->getTags()));
		self::assertSame([], $round->getIfd0()->getTag(TTIFFDocument::SubIfdsTag)->getSubIfds()[0]->getTags());
	}

	public function testADirectoryBehindAnyOtherPointerIsLeftAsItIs()
	{
		// A field is judged by the run of ids its directory holds.  Behind a pointer this
		// class does not know, or behind any pointer of a directory that is not one of the
		// main run, the ids mean what their writer meant by them, and nothing is said of
		// them: the pointer is what is of unknown purpose, and its directory goes with it.
		$exif = new TEXIF();
		$private = new TTIFFIfd();
		$exif->getIfd0()->setTagValues(0x7778, TTIFFDataType::ULong, [0])->setSubIfd($private);
		$private->setTagValues(315, TTIFFDataType::Ascii, "an artist, by its id\0");
		$deeper = new TTIFFIfd();
		$private->setTagValues(0x7779, TTIFFDataType::ULong, [0])->setSubIfd($deeper);
		$deeper->setTagValues(0x7777, TTIFFDataType::Ascii, "unknown, by its id\0");
		// A field of the GPS directory is held to its definition as one of the first is.
		$gps = new TTIFFIfd();
		$exif->getIfd0()->setTagValues(TTIFFDocument::GpsIfdTag, TTIFFDataType::ULong, [0])->setSubIfd($gps);
		$gps->setTagValues(5, TTIFFDataType::Ascii, "text where one of two values belongs\0");   // GPSAltitudeRef

		self::assertSame([
			'fields of unknown purpose' => '1 field, 4 bytes: not a field this library knows',
			'fields holding other than they are defined to' => '1 field, 37 bytes: ' . self::Misheld,
		], $exif->getUnreadData());
		self::assertSame(0, $exif->clearPrivateData(TPrivacyCategory::Author));
		self::assertSame("an artist, by its id\0", $private->getTag(315)->getValues());
		self::assertSame(1, $exif->clearPrivateData(TPrivacyCategory::Location));
		self::assertSame(['fields of unknown purpose' => '1 field, 4 bytes: not a field this library knows'], $exif->getUnreadData());
		self::assertSame(1, $exif->clearPrivateData(TPrivacyCategory::UnknownBlock));
		self::assertSame([], $exif->getIfd0()->getTags());
	}

	public function testTheFieldsOfADirectoryThereIsNoTableForAreOfUnknownPurpose()
	{
		// The two Kodak pointers are known and kept, and lead to directories whose ids this
		// library has no table for.  Every field there was kept whatever it was, by a scrub
		// of everything too, and nothing was said of it: an artist and a copyright line by
		// their ids in the first directory stayed in the file with an empty report.
		$build = static function (): TEXIF {
			$exif = new TEXIF();
			$exif->getIfd0()->setTagValues(33434, TTIFFDataType::URational, [[1, 60]]);
			$kodak = new TTIFFIfd();
			$exif->getIfd0()->setTagValues(50030, TTIFFDataType::ULong, [0])->setSubIfd($kodak);
			$kodak->setTagValues(315, TTIFFDataType::Ascii, "SECRET-kodak.Artist\0");
			$kodak->setTagValues(33432, TTIFFDataType::Ascii, "SECRET-kodak.Copyright\0");
			return TEXIF::fromSegment($exif->toBinary());
		};
		$exif = $build();
		self::assertNotNull($exif->getIfd0()->getTag(50030)->getSubIfd(), 'the directory is read');
		$report = ['fields of unknown purpose' => '2 fields, 43 bytes: not a field this library knows'];
		self::assertSame($report, $exif->getUnreadData());
		self::assertSame($report, $exif->getUnreadData(TPrivacyCategory::UnknownBlock));
		self::assertSame([], $exif->getUnreadData(TPrivacyCategory::UnreadCarrier));

		// Their ids say nothing of them: no category but the unknown removes one.
		self::assertSame(0, $exif->clearPrivateData(TPrivacyCategory::All & ~TPrivacyCategory::UnknownBlock));
		self::assertStringContainsString('SECRET-kodak.Artist', $exif->toBinary());
		self::assertSame(2, $exif->clearPrivateData(TPrivacyCategory::UnknownBlock));
		$round = TEXIF::fromSegment($exif->toBinary());
		self::assertStringNotContainsString('SECRET', $round->toBinary());
		self::assertSame([33434], array_keys($round->getIfd0()->getTags()), 'the pointer goes with the directory it emptied');
		self::assertSame([], $round->getUnreadData());
		self::assertSame(0, $round->clearPrivateData());

		// A scrub of everything through a container is the same.
		$segment = $build()->toSegment();
		$jpeg = TJPEG::fromString("\xFF\xD8\xFF\xE1" . pack('n', 2 + strlen($segment)) . $segment . "\xFF\xD9");
		self::assertSame(['EXIF fields of unknown purpose' => $report['fields of unknown purpose']], $jpeg->getUnreadData());
		self::assertSame(2, $jpeg->clearPrivateData());
		self::assertStringNotContainsString('SECRET', $jpeg->toBinary());
		self::assertSame([], TJPEG::fromString($jpeg->toBinary())->getUnreadData());
	}

	public function testACarrierFieldInADirectoryItIsNotReadFromIsAnUnreadCarrier()
	{
		// An XMP packet, an IPTC record set and a Photoshop resource block are read from
		// the fields of the first directory, and by a TIFF file from those of its pages.
		// In any other directory the field is the picture's by its id and was kept, with
		// whatever its carrier held: read by nothing, cleaned by nothing, and unreported.
		$build = static function (): TEXIF {
			$exif = new TEXIF();
			$exif->getIfd0()->setTagValues(33434, TTIFFDataType::URational, [[1, 60]]);
			$under = new TTIFFIfd();
			$exif->getIfd0()->setTagValues(TTIFFDocument::SubIfdsTag, TTIFFDataType::ULong, [0])->setSubIfd($under);
			$under->setTagValues(256, TTIFFDataType::ULong, [1]);
			$under->setTagValues(TEXIF::XmpTag, TTIFFDataType::Undefined, 'SECRET-underxmp');
			$under->setTagValues(TEXIF::IptcTag, TTIFFDataType::Undefined, 'SECRET-underiptc');
			$second = new TTIFFIfd();
			$exif->getTiff()->addIfd($second);
			$second->setTagValues(256, TTIFFDataType::ULong, [1]);
			$second->setTagValues(TEXIF::IrbTag, TTIFFDataType::Undefined, 'SECRET-secondirb');
			return TEXIF::fromSegment($exif->toBinary());
		};
		$what = 'an XMP packet, an IPTC record set or a Photoshop resource block in a directory it is not read from';
		$exif = $build();
		self::assertSame(['carrier fields not read' => "3 fields, 47 bytes: $what"], $exif->getUnreadData());
		self::assertSame([], $exif->getUnreadData(TPrivacyCategory::UnknownBlock));
		self::assertSame(0, $exif->clearPrivateData(TPrivacyCategory::All & ~TPrivacyCategory::UnreadCarrier & ~TPrivacyCategory::Thumbnail));
		self::assertSame(3, $exif->clearPrivateData(TPrivacyCategory::UnreadCarrier));
		self::assertStringNotContainsString('SECRET', $exif->toBinary());
		self::assertSame([], TEXIF::fromSegment($exif->toBinary())->getUnreadData());

		// In a TIFF file the fields of a page are the file's, which answers for them; the
		// ones of a picture under a page are still read by nothing.
		$exif = $build();
		$exif->setIsTiffFile(true);
		self::assertSame(['carrier fields not read' => "2 fields, 31 bytes: $what"], $exif->getUnreadData());
		$exif->setSignature('');
		$file = TTIFF::fromString($exif->toBinary());
		self::assertSame(['EXIF carrier fields not read', 'Photoshop fields of other pages not read'], array_keys($file->getUnreadData()));
		self::assertSame(3, $file->clearPrivateData(TPrivacyCategory::UnreadCarrier));
		self::assertStringNotContainsString('SECRET', $file->toBinary());
		self::assertSame([], TTIFF::fromString($file->toBinary())->getUnreadData());

		// Behind a pointer of unknown purpose the id says nothing, of a carrier either: the
		// directory goes with its pointer, which is the one thing counted.
		$exif = new TEXIF();
		$private = new TTIFFIfd();
		$exif->getIfd0()->setTagValues(0x7778, TTIFFDataType::ULong, [0])->setSubIfd($private);
		$private->setTagValues(TEXIF::XmpTag, TTIFFDataType::Undefined, 'SECRET-privatexmp');
		$deeper = new TTIFFIfd();
		$private->setTagValues(0x7779, TTIFFDataType::ULong, [0])->setSubIfd($deeper);
		$deeper->setTagValues(TEXIF::IptcTag, TTIFFDataType::Undefined, 'SECRET-deeperiptc');
		self::assertSame(['fields of unknown purpose' => '1 field, 4 bytes: not a field this library knows'], $exif->getUnreadData());
		self::assertSame(0, $exif->clearPrivateData(TPrivacyCategory::UnreadCarrier));
		self::assertSame(1, $exif->clearPrivateData(TPrivacyCategory::UnknownBlock));
		self::assertSame([], $exif->getIfd0()->getTags());
	}

	public function testTheHeaderOfAProfileAnExifBlockHoldsIsClearedWhereAsked()
	{
		// The header of a profile held as a field of an Exif block names the device it was
		// made on: reported, kept by a scrub, and cleared by category where the file asks.
		$profile = TICCProfile::parse(ICCProfileBuilder::sRgb());
		$profile->setModel('SEC9');
		$exif = new TEXIF();
		$exif->getIfd0()->setTagValues(33434, TTIFFDataType::URational, [[1, 60]]);
		$exif->getExifIfd(true)->setTagValues(TEXIF::IccTag, TTIFFDataType::Undefined, $profile->toBinary());
		$segment = $exif->toSegment();
		$bytes = "\xFF\xD8\xFF\xE1" . pack('n', 2 + strlen($segment)) . $segment . "\xFF\xD9";
		$file = TJPEG::fromString($bytes);
		self::assertSame(['EXIF ICC profile 1 (field 34675)' => ['Model' => 'SEC9']], $file->getProfileHeaderFields(TPrivacyCategory::CameraModel));
		self::assertSame([0, $bytes], [$file->clearPrivateData(TPrivacyCategory::CameraModel), $file->toBinary()]);
		$file->setClearProfileHeader(true);
		self::assertSame(1, $file->clearPrivateData(TPrivacyCategory::CameraModel));
		$again = TJPEG::fromString($file->toBinary());
		self::assertSame([], $again->getProfileHeaderFields(TPrivacyCategory::CameraModel));
	}

	public function testTheColorProfilesAnExifBlockHoldsLoseTheirTextByCategory()
	{
		// A color profile held as a field of an Exif block -- in its first directory, the
		// Exif directory or the thumbnail's -- is read by no container, which reads its
		// own: a scrub held it to the form of a profile and left the device and the dates
		// it named.  Each is cleaned by category where it lies, as any other profile is.
		$profile = static function (string $name): string {
			$profile = TICCProfile::parse(ICCProfileBuilder::sRgb());
			$profile->setTag('dmnd', ICCProfileBuilder::descTag("SECRET-maker-$name"));
			$profile->setTag('calt', 'dtim' . "\0\0\0\0" . pack('n6', 2026, 1, strlen($name), 3, 4, 5));
			return $profile->toBinary();
		};
		$jpeg = static function (string $first, string $exifIfd, string $thumbnail): string {
			$exif = new TEXIF();
			$exif->getIfd0()->setTagValues(33434, TTIFFDataType::URational, [[1, 60]]);
			$exif->getIfd0()->setTagValues(TEXIF::IccTag, TTIFFDataType::Undefined, $first);
			$exif->getExifIfd(true)->setTagValues(TEXIF::IccTag, TTIFFDataType::UByte, $exifIfd);
			$second = new TTIFFIfd();
			$exif->getTiff()->addIfd($second);
			$second->setTagValues(256, TTIFFDataType::ULong, [1]);
			$second->setTagValues(TEXIF::IccTag, TTIFFDataType::Undefined, $thumbnail);
			$segment = $exif->toSegment();
			return "\xFF\xD8\xFF\xE1" . pack('n', 2 + strlen($segment)) . $segment . "\xFF\xD9";
		};
		$tags = static function (TJPEG $file): array {
			$found = [];
			foreach ($file->getEXIF()->getTiff()->getAllIfds() as $directory) {
				$tag = $directory->getTag(TEXIF::IccTag);
				if ($tag !== null) {
					$found[] = [$tag->getType(), TICCProfile::parse($tag->getBytes())?->getTagSignatures()];
				}
			}
			return $found;
		};
		$colour = TICCProfile::parse(ICCProfileBuilder::sRgb())->getTagSignatures();
		$bytes = $jpeg($profile('first'), $profile('exif'), $profile('thumbnail'));

		$file = TJPEG::fromString($bytes);
		self::assertSame([], $file->getUnreadData());
		self::assertSame(3, $file->clearPrivateData(TPrivacyCategory::CameraModel));
		$round = TJPEG::fromString($file->toBinary());
		self::assertStringNotContainsString('SECRET', $round->toBinary());
		$cleaned = [...$colour, 'calt'];
		self::assertSame([[TTIFFDataType::Undefined, $cleaned], [TTIFFDataType::UByte, $cleaned], [TTIFFDataType::Undefined, $cleaned]], $tags($round));
		self::assertSame(0, $round->clearPrivateData(TPrivacyCategory::CameraModel));
		// Everything takes the thumbnail with its profile, and the dates out of the others.
		self::assertSame(1 + 2, $round->clearPrivateData());
		self::assertSame([[TTIFFDataType::Undefined, $colour], [TTIFFDataType::UByte, $colour]], $tags(TJPEG::fromString($round->toBinary())));

		// Past the different profiles that are read, a field is an unread carrier; the same
		// bytes in two fields are one profile, read once and written to both.
		$few = TFewProfilesJPEG::fromString($bytes);
		$past = '1 field, ' . strlen($profile('thumbnail')) . ' bytes: color profiles past the 2 different ones that are read and cleaned by category';
		self::assertSame(['EXIF ICC profile fields past those read' => $past], $few->getUnreadData());
		self::assertSame(2, $few->clearPrivateData(TPrivacyCategory::CameraModel));
		self::assertStringContainsString('SECRET-maker-thumbnail', $few->toBinary());
		self::assertSame(1, $few->clearPrivateData(TPrivacyCategory::UnreadCarrier));
		self::assertSame([[], 0], [$few->getUnreadData(), $few->clearPrivateData(TPrivacyCategory::CameraModel)]);
		$shared = TFewProfilesJPEG::fromString($jpeg($profile('first'), $profile('exif'), $profile('first')));
		self::assertSame([], $shared->getUnreadData());
		self::assertSame(3, $shared->clearPrivateData(TPrivacyCategory::CameraModel));
		self::assertStringNotContainsString('SECRET', $shared->toBinary());

		// A profile that is nothing but such tags describes no color, and goes with its
		// field; a directory that leaves empty goes with the field that points at it.
		$exif = new TEXIF();
		$exif->getIfd0()->setTagValues(33434, TTIFFDataType::URational, [[1, 60]]);
		$under = new TTIFFIfd();
		$exif->getIfd0()->setTagValues(TTIFFDocument::SubIfdsTag, TTIFFDataType::ULong, [0])->setSubIfd($under);
		$under->setTagValues(TEXIF::IccTag, TTIFFDataType::Undefined, ICCProfileBuilder::build(['dmnd' => ICCProfileBuilder::descTag('SECRET-maker')]));
		$exif = TEXIF::fromSegment($exif->toBinary());
		self::assertSame(1, $exif->clearPrivateData(TPrivacyCategory::CameraModel));
		self::assertSame([33434], array_keys($exif->getIfd0()->getTags()));
	}

	public function testBytesNoFieldOwnsAreReportedAndGoWithTheUnknown()
	{
		$build = static function (string $gap, string $tail): string {
			$at = 8 + strlen($gap);
			return 'II*' . "\0" . pack('V', $at) . $gap . pack('v', 1) . pack('vvVV', 256, 3, 1, 4) . pack('V', 0) . $tail;
		};
		$what = 'what no directory, value or block accounts for, and a write that lays the fields out afresh does not carry';
		self::assertSame([], TEXIF::fromTiffString($build('', ''))->getUnreadData());
		self::assertSame(['bytes no field owns' => "1 run, 4 bytes: $what"], TEXIF::fromTiffString($build('GAP!', ''))->getUnreadData());

		$exif = TEXIF::fromTiffString($build('GAP!', 'TAIL'));
		self::assertSame(['bytes no field owns' => "2 runs, 8 bytes: $what"], $exif->getUnreadData());
		self::assertSame([], $exif->getUnreadData(TPrivacyCategory::UnreadCarrier | TPrivacyCategory::TrailingData));
		self::assertSame(0, $exif->clearPrivateData(TPrivacyCategory::All & ~TPrivacyCategory::UnknownBlock));
		self::assertSame(['bytes no field owns' => "2 runs, 8 bytes: $what"], $exif->getUnreadData());
		self::assertSame(2, $exif->clearPrivateData(TPrivacyCategory::UnknownBlock));
		self::assertSame([], $exif->getUnreadData());
		self::assertSame(0, $exif->clearPrivateData());
		self::assertSame([256], array_keys($exif->getIfd0()->getTags()), 'the fields are as they were');
	}

	public function testStripsInAnExifBlockOutsideItsThumbnailAreOfUnknownPurpose()
	{
		// Strips in the first directory of a block are bytes of the block no reader of the
		// picture reads, and they were kept by a full scrub and not reported.
		$block = 'II*' . "\0" . pack('V', 8) . pack('v', 2) . pack('vvVV', 273, 4, 1, 38) . pack('vvVV', 279, 4, 1, 12) . pack('V', 0) . 'SECRET-strip';
		$exif = TEXIF::fromSegment(TEXIF::ExifSignature . $block);
		self::assertSame(['fields of unknown purpose'], array_keys($exif->getUnreadData()));
		self::assertSame(2, $exif->clearPrivateData(TPrivacyCategory::UnknownBlock));
		self::assertStringNotContainsString('SECRET', $exif->toBinary());

		// In the directory of its thumbnail they are the thumbnail, and in a TIFF file a page.
		$thumbnail = 'II*' . "\0" . pack('V', 8) . pack('v', 0) . pack('V', 14)
			. pack('v', 2) . pack('vvVV', 273, 4, 1, 44) . pack('vvVV', 279, 4, 1, 12) . pack('V', 0) . 'SECRET-strip';
		self::assertSame([], TEXIF::fromSegment(TEXIF::ExifSignature . $thumbnail)->getUnreadData());
		self::assertSame(0, TTIFF::fromString($block)->clearPrivateData(TPrivacyCategory::UnknownBlock));
	}

	public function testFreeSpaceIsOfUnknownPurposeAndGoesWithItsBytes()
	{
		// FreeOffsets and FreeByteCounts were kept as the picture's, and the bytes they
		// name with them: what the file does not use, and anything may be left in.
		$block = 'II*' . "\0" . pack('V', 8) . pack('v', 2) . pack('vvVV', 288, 4, 1, 38) . pack('vvVV', 289, 4, 1, 11) . pack('V', 0) . 'SECRET-free';
		foreach ([TEXIF::fromSegment(TEXIF::ExifSignature . $block), TTIFF::fromString($block)] as $read) {
			self::assertSame(['2 fields, 8 bytes: not a field this library knows'], array_values($read->getUnreadData()));
			self::assertSame(2, $read->clearPrivateData(TPrivacyCategory::UnknownBlock));
			self::assertStringNotContainsString('SECRET', $read->toBinary());
		}
	}

	public function testAPointerThatLeadsToNoDirectoryGoesWithItsUnknownBlocks()
	{
		// An Exif pointer of zero was kept through a full scrub, which other readers refuse
		// the file for; and one held as text or bytes that names no directory made the
		// whole file unreadable, its zeros given as numbers to a field of text.
		$tiff = static fn (int $type, int $count, string $field): string => 'II*' . "\0" . pack('V', 8) . pack('v', 4)
			. pack('vvVV', 256, 4, 1, 1) . pack('vvVV', 257, 4, 1, 1) . pack('vvVV', 271, 2, 4, 0x6E6F6341)
			. pack('vvV', 34665, $type, $count) . $field . pack('V', 0);
		$results = [];
		foreach ([[4, 1, pack('V', 0)], [7, 4, "\xF0\0\0\0"], [2, 2, "\xF0\0\0\0"], [4, 1, pack('V', 4000)]] as [$type, $count, $field]) {
			$bytes = $tiff($type, $count, $field);
			foreach ([TEXIF::fromSegment(TEXIF::ExifSignature . $bytes), TTIFF::fromString($bytes)] as $read) {
				$unread = $read->getUnreadData();
				$read->clearPrivateData();
				$again = $read instanceof TEXIF ? TEXIF::fromSegment($read->toBinary()) : TTIFF::fromString($read->toBinary())->getEXIF();
				$results[] = [preg_replace('/^EXIF /', '', array_keys($unread)), $again->getIfd0()->getTag(34665), $again->getIfd0()->getTagValue(256)];
			}
		}
		self::assertSame(array_fill(0, 8, [['fields holding other than they are defined to'], null, 1]), $results);
	}

	public function testAThumbnailOwnsItsBytesWhereTheyAreAllThere()
	{
		// An empty first directory, then the thumbnail's: where it lies and how long it is.
		$block = static fn (int $type, int $at, int $length, string $tail): string => 'II*' . "\0" . pack('V', 8)
			. pack('v', 0) . pack('V', 14)
			. pack('v', 2) . pack('vvVV', 513, $type, 1, $at) . pack('vvVV', 514, 4, 1, $length) . pack('V', 0) . $tail;

		$exif = TEXIF::fromTiffString($block(4, 44, 9, 'THUMBNAIL'));
		self::assertSame('THUMBNAIL', $exif->getThumbnail());
		self::assertSame([], $exif->getTiff()->getUnownedRanges());

		// One said to run past the data is not read as one, and owns nothing...
		$exif = TEXIF::fromTiffString($block(4, 44, 1000, 'STRAY'));
		self::assertNull($exif->getThumbnail());
		self::assertSame([[44, 5]], $exif->getTiff()->getUnownedRanges());

		// ...and neither is one said to lie before the block begins.
		$exif = TEXIF::fromTiffString($block(9, 0xFFFFFFFB, 5, 'STRAY'));
		self::assertNull($exif->getThumbnail());
		self::assertSame([[44, 5]], $exif->getTiff()->getUnownedRanges());
	}

	public function testPhotoshopLayersGoWithTheThumbnail()
	{
		// A layered TIFF holds the picture as it was before it was flattened: what a crop
		// or a redaction took out of the image is still in its layers.
		$exif = new TEXIF();
		$exif->getIfd0()->setTagValues(37724, TTIFFDataType::Undefined, "Adobe Photoshop Document Data Block\0" . '8BIMLayr');
		$exif->getIfd0()->setTagValues(33434, TTIFFDataType::URational, [[1, 60]]);
		$bytes = $exif->toBinary();

		$exif = TEXIF::fromSegment($bytes);
		self::assertSame([], $exif->getUnreadData(), 'a field with a name, and no unknown one');
		self::assertSame(0, $exif->clearPrivateData(TPrivacyCategory::All & ~TPrivacyCategory::Thumbnail));
		self::assertNotNull($exif->getIfd0()->getTag(37724));
		self::assertSame(1, $exif->clearPrivateData(TPrivacyCategory::Thumbnail));
		self::assertSame([33434], array_keys($exif->getIfd0()->getTags()));
		self::assertStringNotContainsString('8BIMLayr', $exif->toBinary());
	}

	public function testAFieldIsRemovedFromWhicheverDirectoryHoldsIt()
	{
		// Bound to the directory a field belongs in, a list is one a file gets round by
		// putting the field in another.
		$build = static function (): TEXIF {
			$exif = new TEXIF();
			$first = $exif->getIfd0();
			$first->setTagValues(42033, TTIFFDataType::Ascii, "serial\0");               // BodySerialNumber, in the first directory
			$first->setTagValues(TEXIF::MakerNoteTag, TTIFFDataType::Undefined, 'note');  // the maker note, in the first directory
			$first->setTagValues(33434, TTIFFDataType::URational, [[1, 60]]);            // ExposureTime: the picture's
			$first->setTagValues(50721, TTIFFDataType::SRational, [[1, 1]]);             // DNG ColorMatrix1: the picture's
			$first->setTagValues(0x7777, TTIFFDataType::Ascii, "unknown\0");
			$first->setTagValues(41986, TTIFFDataType::Ascii, "text where one of three values belongs\0");   // ExposureMode
			$inner = $exif->getExifIfd(true);
			$inner->setTagValues(315, TTIFFDataType::Ascii, "artist\0");                 // Artist, in the Exif directory
			$inner->setTagValues(41986, TTIFFDataType::UShort, [1]);
			$gps = new TTIFFIfd();
			$inner->setTagValues(TTIFFDocument::GpsIfdTag, TTIFFDataType::ULong, [0])->setSubIfd($gps);   // a GPS directory under the Exif one
			$gps->setTagValues(1, TTIFFDataType::Ascii, "N\0");
			$gps->setTagValues(0x7777, TTIFFDataType::Ascii, "unknown too\0");
			$under = new TTIFFIfd();
			$first->setTagValues(TTIFFDocument::SubIfdsTag, TTIFFDataType::ULong, [0])->setSubIfd($under);   // a picture under the first
			$under->setTagValues(305, TTIFFDataType::Ascii, "software\0");
			$exif->getTiff()->addIfd(new TTIFFIfd());
			$exif->getTiff()->addIfd(new TTIFFIfd());   // a third directory, which an Exif block does not define
			$exif->getTiff()->getIfd(2)->setTagValues(315, TTIFFDataType::Ascii, "another\0");
			return TEXIF::fromSegment($exif->toBinary());
		};
		$held = static function (TEXIF $exif): array {
			$found = [];
			$pending = $exif->getTiff()->getIfds();
			while ($pending !== []) {
				foreach (array_shift($pending)->getTags() as $id => $tag) {
					$found[] = $id;
					array_push($pending, ...$tag->getSubIfds());
				}
			}
			sort($found);
			return $found;
		};
		$all = $held($build());

		$report = $build()->getUnreadData();
		self::assertSame([
			'fields of unknown purpose' => '2 fields, 20 bytes: not a field this library knows',
			'fields holding other than they are defined to' => '1 field, 39 bytes: ' . self::Misheld,
		], $report);
		self::assertSame([], $build()->getUnreadData(TPrivacyCategory::UnreadCarrier | TPrivacyCategory::TrailingData));

		foreach ([TPrivacyCategory::SerialNumber => [42033], TPrivacyCategory::MakerNote => [TEXIF::MakerNoteTag], TPrivacyCategory::Author => [315, 315],
			TPrivacyCategory::Software => [305, TTIFFDocument::SubIfdsTag], TPrivacyCategory::Location => [1, 0x7777, TTIFFDocument::GpsIfdTag], TPrivacyCategory::UnknownBlock => [41986, 0x7777, 0x7777]] as $flag => $gone) {
			$exif = $build();
			// A directory goes with the field that points at it, and counts once; so does
			// the field pointing at a directory left with nothing in it, which counts for nothing.
			$counted = [TPrivacyCategory::Location => 1, TPrivacyCategory::Software => 1][$flag] ?? count($gone);
			self::assertSame($counted, $exif->clearPrivateData($flag));
			$left = $all;
			foreach ($gone as $id) {
				unset($left[array_search($id, $left, true)]);
			}
			self::assertSame(array_values($left), $held(TEXIF::fromSegment($exif->toBinary())), "flag $flag");
		}

		// Everything: what describes the picture is what stays, and a second scrub finds nothing.
		$exif = $build();
		self::assertGreaterThan(0, $exif->clearPrivateData());
		$round = TEXIF::fromSegment($exif->toBinary());
		// The picture under the first held only what went, and is not kept for its pointer's sake.
		self::assertSame([33434, TTIFFDocument::ExifIfdTag, 41986, 50721], $held($round));
		self::assertCount(1, $round->getTiff()->getIfds(), 'the directories after the first went with the thumbnail');
		self::assertSame([], $round->getUnreadData());
		self::assertSame(0, $round->clearPrivateData());
		self::assertSame($exif->toBinary(), $round->toBinary());
	}

	public function testEveryDirectoryOfTheChainIsScrubbed()
	{
		// The pages of a TIFF file after its first each state an author, a camera and a
		// place of their own, in directories of their own.
		$exif = new TEXIF();
		$exif->setSignature('');
		$exif->getIfd0()->setTagValues(256, TTIFFDataType::ULong, [1]);
		$page = new TTIFFIfd();
		$exif->getTiff()->addIfd($page);
		foreach ([315 => 'author', 270 => 'described', 271 => 'make', 306 => '2026:01:02 03:04:05', 305 => 'software'] as $id => $text) {
			$page->setTagValues($id, TTIFFDataType::Ascii, $text . "\0");
		}
		$page->setTagValues(256, TTIFFDataType::ULong, [1]);
		$sub = new TTIFFIfd();
		$page->setTagValues(TTIFFDocument::ExifIfdTag, TTIFFDataType::ULong, [0])->setSubIfd($sub);
		$sub->setTagValues(42033, TTIFFDataType::Ascii, "serial\0");
		$sub->setTagValues(TEXIF::MakerNoteTag, TTIFFDataType::Undefined, 'a maker note');
		$sub->setTagValues(33434, TTIFFDataType::URational, [[1, 60]]);
		$interop = new TTIFFIfd();
		$sub->setTagValues(TTIFFDocument::InteropIfdTag, TTIFFDataType::ULong, [0])->setSubIfd($interop);
		$interop->setTagValues(1, TTIFFDataType::Ascii, "R98\0");
		$gps = new TTIFFIfd();
		$page->setTagValues(TTIFFDocument::GpsIfdTag, TTIFFDataType::ULong, [0])->setSubIfd($gps);
		$gps->setTagValues(1, TTIFFDataType::Ascii, "N\0");
		$bytes = $exif->toBinary();

		// Where each category's field lies on the second page: in the page, or in its Exif directory.
		$fields = [
			TPrivacyCategory::Author => [false, 315],
			TPrivacyCategory::Description => [false, 270],
			TPrivacyCategory::CameraModel => [false, 271],
			TPrivacyCategory::Timestamp => [false, 306],
			TPrivacyCategory::Software => [false, 305],
			TPrivacyCategory::Location => [false, TTIFFDocument::GpsIfdTag],
			TPrivacyCategory::SerialNumber => [true, 42033],
			TPrivacyCategory::MakerNote => [true, TEXIF::MakerNoteTag],
			TPrivacyCategory::Interoperability => [true, TTIFFDocument::InteropIfdTag],
		];
		$held = static function (string $tiff) use ($fields): array {
			$second = TTIFF::fromString($tiff)->getEXIF()->getTiff()->getIfd(1);
			$inner = $second->getTag(TTIFFDocument::ExifIfdTag)->getSubIfd();
			return array_keys(array_filter($fields, static fn (array $field): bool => ($field[0] ? $inner : $second)->hasTag($field[1])));
		};
		self::assertSame(array_keys($fields), $held($bytes));
		foreach (array_keys($fields) as $flag) {
			$tiff = TTIFF::fromString($bytes);
			self::assertSame(1, $tiff->clearPrivateData($flag));
			self::assertSame(array_values(array_diff(array_keys($fields), [$flag])), $held($tiff->toBinary()));
		}
		$tiff = TTIFF::fromString($bytes);
		self::assertSame(count($fields), $tiff->clearPrivateData());
		self::assertSame([], $held($tiff->toBinary()));
		// What describes the picture stays, on that page as on the first.
		$second = TTIFF::fromString($tiff->toBinary())->getEXIF()->getTiff()->getIfd(1);
		self::assertSame([[1, 60]], $second->getTag(TTIFFDocument::ExifIfdTag)->getSubIfd()->getTag(33434)->getValues());

		// The thumbnail of an Exif block is a directory too, and one that stays is cleaned.
		$block = new TEXIF();
		$block->getThumbnailIfd(true)->setTagValues(271, TTIFFDataType::Ascii, "make\0");
		self::assertSame(0, $block->clearPrivateData(TPrivacyCategory::Author));
		self::assertSame(1, $block->clearPrivateData(TPrivacyCategory::CameraModel));
		self::assertNotNull($block->getThumbnailIfd());
		self::assertFalse($block->getThumbnailIfd()->hasTag(271));
	}

	public function testMakerNoteRemovalLeavesTheExifIfdIntact()
	{
		$exif = $this->scrubbed(TPrivacyCategory::MakerNote);
		self::assertNull($exif->getMakernoteData());
		self::assertNull($exif->getExifIfd()?->getTag(TEXIF::MakerNoteTag));
		self::assertNotNull($exif->getExifIfd(), 'the EXIF IFD survives');
		self::assertNotNull($exif->getValueByName('FNumber'));
	}

	public function testScrubbedExifStillEmbedsInAJpeg()
	{
		// The end-to-end use: scrub, write into a container, and read a clean file back.
		$image = imagecreatetruecolor(4, 4);
		ob_start();
		imagejpeg($image);
		$jpeg = TJPEG::fromString((string) ob_get_clean());
		$jpeg->setEXIF($this->loaded());

		$exif = $jpeg->getEXIF();
		$exif->clearPrivateData();
		$jpeg->setEXIF($exif);

		$round = TJPEG::fromString($jpeg->toBinary());
		self::assertNull($round->getEXIF()?->getLatitude());
		self::assertNull($round->getEXIF()?->getValueByName('Artist'));
		self::assertNull($round->getEXIF()?->getMakernoteData());
		self::assertNotNull($round->getEXIF()?->getValueByName('FNumber'));
		self::assertSame([4, 4], [$round->getWidth(), $round->getHeight()]);
	}

	public function testAPlaceStoredOverAFieldThatStaysLeavesNoneOfItsBytesBehind()
	{
		// A compact writer may store a short value as the start of a longer one.  Here the
		// maker of the camera is the first eight bytes of the GPS processing method: the
		// place goes, and what is written holds the maker's eight bytes and not the rest.
		$area = "KEPTCAM\0" . 'SECRET-LOC_method-here';
		$block = "Exif\0\0" . 'II' . pack('vV', 42, 8)
			. pack('v', 2) . pack('vvVV', 271, TTIFFDataType::Ascii, 8, 56) . pack('vvVV', 34853, TTIFFDataType::ULong, 1, 38) . pack('V', 0)
			. pack('v', 1) . pack('vvVV', 27, TTIFFDataType::Undefined, 30, 56) . pack('V', 0)
			. $area;
		$exif = TEXIF::fromSegment($block);
		self::assertSame($area, $exif->getGpsIfd()->getTag(27)->getBytes());
		self::assertSame(1, $exif->clearPrivateData(TPrivacyCategory::Location));
		$written = $exif->toBinary();
		self::assertStringNotContainsString('SECRET', $written);
		self::assertSame('KEPTCAM', TEXIF::fromSegment($written)->getValueByName('Make'));
		self::assertSame([], $exif->getUnreadData(), 'and nothing of the place is left for the report to find');
	}

	public function testNewIdentifyingTagsAreInTheFactTable()
	{
		// The Windows XP* fields and the TIFF host/document fields were added so the scrub
		// can reach them; they must resolve by name and by id.
		foreach (['XPTitle' => 40091, 'XPComment' => 40092, 'XPAuthor' => 40093, 'XPKeywords' => 40094,
			'XPSubject' => 40095, 'HostComputer' => 316, 'DocumentName' => 269, 'PageName' => 285] as $name => $id) {
			self::assertSame([TEXIFTags::TIFF, $id], TEXIFTags::findByName($name), $name);
			self::assertSame($name, TEXIFTags::nameOf(TEXIFTags::TIFF, $id), "$id");
		}
	}

	public function testAPictureThatNamesTheDirectoryOfARemovedThumbnailKeepsIt()
	{
		// A reduced picture under SubIFDs held the Exif directory the full picture named as
		// well: the thumbnails removed, the directory went with it, and the full picture
		// lost its Exif.
		$bytes = ContainerFixtures::tiff([
			'P' => ['ifd', [[256, 4, pack('V', 1)], [330, 4, ['@', 'R', 'F']]]],
			'R' => ['ifd', [[254, 4, pack('V', 1)], [256, 4, pack('V', 1)], [34665, 4, ['@', 'E']]]],
			'F' => ['ifd', [[254, 4, pack('V', 0)], [256, 4, pack('V', 2)], [34665, 4, ['@', 'E']]]],
			'E' => ['ifd', [[33434, 5, pack('VV', 1, 250)]]],
		]);
		$tiff = TTIFF::fromString($bytes);
		$removed = $tiff->clearPrivateData(TPrivacyCategory::Thumbnail);
		$again = TTIFF::fromString($tiff->toBinary())->getEXIF();
		$pictures = $again->getIfd0()->getTag(330)->getNamedIfds();
		self::assertSame([1, 1, 2, [1, 250]], [$removed, count($pictures), $pictures[0]->getTagValue(256), $pictures[0]->getTag(34665)?->getSubIfd()?->getTag(33434)?->getValues()[0]]);
	}

	public function testADirectoryTwoPagesNameIsJudgedAndCleanedOnce()
	{
		$bytes = ContainerFixtures::tiff([
			'P0' => ['ifd', [[256, 4, pack('V', 1)], [34665, 4, ['@', 'E']]], 'P1'],
			'P1' => ['ifd', [[256, 4, pack('V', 2)], [34665, 4, ['@', 'E']]]],
			'E' => ['ifd', [[36867, 2, "2020:01:02 03:04:05\0"], [0xC7FF, 4, pack('V', 7)]]],
		]);
		$tiff = TTIFF::fromString($bytes);
		$unread = $tiff->getEXIF()->getUnreadData();
		$removed = $tiff->clearPrivateData(TPrivacyCategory::Timestamp | TPrivacyCategory::UnknownBlock);
		$again = TTIFF::fromString($tiff->toBinary())->getEXIF()->getTiff();
		// Emptied, the directory goes with the fields that name it.
		self::assertSame([['fields of unknown purpose' => '1 field, 4 bytes: not a field this library knows'], 2, [null, null]], [$unread, $removed, [$again->getIfd(0)->getTag(34665), $again->getIfd(1)->getTag(34665)]]);
	}

	public function testAFieldOfADirectoryNamedInTwoRolesIsUnknownOnlyWhereNeitherDefinesIt()
	{
		// Judged as the GPS directory, the Exif fields of a directory that is both were of
		// no known purpose, and as the Exif directory, the position was: a scrub of the
		// unknown blocks emptied it.
		$exif = TEXIF::fromTiffString(ContainerFixtures::tiff([
			'P' => ['ifd', [[271, 2, "Canon\0"], [34665, 4, ['@', 'E']], [34853, 4, ['@', 'E']]]],
			'E' => ['ifd', [[1, 2, "N\0"], [2, 5, pack('V*', 51, 1, 30, 1, 0, 1)], [33434, 5, pack('VV', 1, 250)], [0xC7FF, 4, pack('V', 7)]]],
		]));
		$unread = $exif->getUnreadData();
		$removed = $exif->clearPrivateData(TPrivacyCategory::UnknownBlock);
		self::assertSame([['fields of unknown purpose' => '1 field, 4 bytes: not a field this library knows'], 1, [1, 2, 33434]], [$unread, $removed, array_keys($exif->getExifIfd()->getTags())]);
		// The GPS pointer goes, and the position with it; the directory stays as the Exif one.
		self::assertSame([3, [33434], null], [$exif->clearPrivateData(TPrivacyCategory::Location), array_keys($exif->getExifIfd()->getTags()), $exif->getGpsIfd()]);
	}

	public function testAGpsPointerFirstComeToInAnotherRoleStillTakesThePositionWithIt()
	{
		// The second page is the Interoperability directory of the first page's Exif
		// directory as well, and is come to that way first; its GPS pointer names a picture
		// under the first page.  Taken as a field of the Interoperability directory, the
		// pointer went with the places and the position stayed in the picture, to be
		// removed by the next scrub as fields of no known purpose.
		$tiff = TTIFF::fromString(ContainerFixtures::tiff([
			'P0' => ['ifd', [[256, 4, pack('V', 1)], [330, 4, ['@', 'G']], [34665, 4, ['@', 'E']]], 'P1'],
			'E' => ['ifd', [[33434, 5, pack('VV', 1, 250)], [40965, 4, ['@', 'P1']]]],
			'P1' => ['ifd', [[256, 4, pack('V', 2)], [34853, 4, ['@', 'G']]]],
			'G' => ['ifd', [[1, 2, "N\0"], [2, 5, pack('V*', 51, 1, 30, 1, 0, 1)], [256, 4, pack('V', 3)]]],
		]));
		$removed = $tiff->clearPrivateData(TPrivacyCategory::Location);
		$again = TTIFF::fromString($tiff->toBinary());
		self::assertSame([3, [256], 0], [$removed, array_keys($again->getEXIF()->getIfd0()->getTag(330)->getSubIfd()->getTags()), $again->clearPrivateData(TPrivacyCategory::Location | TPrivacyCategory::UnknownBlock)]);
	}

	public function testADirectoryThatIsBothTheGpsAndTheInteroperabilityDirectoryLosesThePositionWithTheGpsPointer()
	{
		// Judged only as the Interoperability directory it was read as, the position stayed
		// through a scrub of the places once the GPS pointer was gone.
		$bytes = ContainerFixtures::tiff([
			'P' => ['ifd', [[271, 2, "Canon\0"], [34665, 4, ['@', 'E']], [34853, 4, ['@', 'G']]]],
			'E' => ['ifd', [[33434, 5, pack('VV', 1, 250)], [40965, 4, ['@', 'G']]]],
			'G' => ['ifd', [[0, 1, "\2\3\0\0"], [1, 2, "N\0"], [2, 5, pack('V*', 51, 1, 30, 1, 0, 1)]]],
		]);
		$exif = TEXIF::fromTiffString($bytes);
		$removed = $exif->clearPrivateData(TPrivacyCategory::Location);
		$again = TEXIF::fromTiffString($exif->getTiff()->toBinary());
		self::assertSame([4, null, null, 0, [1, 250]], [$removed, $again->getGpsIfd(), $again->getInteropIfd(), $again->clearPrivateData(TPrivacyCategory::Location), $again->getExifIfd()->getTag(33434)->getValues()[0]]);
	}
}
