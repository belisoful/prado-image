<?php

use Prado\Exceptions\TInvalidDataValueException;
use Prado\IO\Image\ICC\TICCProfile;
use Prado\IO\Image\Meta\TEXIF;
use Prado\IO\Image\Meta\TEXIFTags;
use Prado\IO\Image\Meta\TPIM;
use Prado\IO\Image\TPrivacyCategory;
use Prado\IO\Image\TIFF\TTIFFDataType;
use Prado\IO\Image\TIFF\TTIFFDocument;
use Prado\IO\Image\TTIFF;

/** An EXIF that shows the forms a scrub holds its kept fields to, and what it makes of each field. */
class TFormsEXIF extends TEXIF
{
	public const PictureTags = parent::PictureTags;

	public const MainSpace = parent::MainSpace;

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

	/** @return array<int, array{0: int, 1: bool}> By tag id, the last of each: what the field is, and whether only for its form. */
	public function classified(): array
	{
		$found = [];
		foreach ($this->classifyFields() as [, $tag, $category, $misheld]) {
			$found[$tag->getId()] = [$category, $misheld];
		}
		return $found;
	}
}

/**
 * A field a scrub keeps for the picture is kept as what its definition makes it: stored in
 * a type and at a length its tag takes, and laid out as that tag is.  In any other form it
 * is whatever was put under its number.
 */
class TEXIFFieldFormsTest extends PHPUnit\Framework\TestCase
{
	private const Misheld = 'kept for the picture by their number, and stored in a type, at a length or in a layout that number does not have';

	/**
	 * Builds a block from fields of its first directory.
	 * @param array<int, array{0: int, 1: int, 2: array|string}> $fields Each field: its id, type and values.
	 * @param ?bool $tiff Whether the block is the directory of a TIFF file.
	 */
	private function block(array $fields, ?bool $tiff = null): TFormsEXIF
	{
		$exif = new TFormsEXIF();
		foreach ($fields as [$id, $type, $values]) {
			$exif->getIfd0()->setTagValues($id, $type, $values);
		}
		$exif->setIsTiffFile($tiff);
		return $exif;
	}

	/** Says what a block makes of one of its fields: 'kept', 'misheld', or the category that removes it. */
	private function verdict(array $fields, int $id, ?bool $tiff = null): string
	{
		[$category, $misheld] = $this->block($fields, $tiff)->classified()[$id];
		return $category === 0 ? 'kept' : ($misheld ? 'misheld' : (string) $category);
	}

	public function testEveryFieldAScrubKeepsHasAFormAndEveryFormIsOfSuchAField()
	{
		$runs = [
			TFormsEXIF::MainSpace => [
				...array_keys(TEXIFTags::Definitions[TEXIFTags::TIFF]), ...array_keys(TEXIFTags::Definitions[TEXIFTags::EXIF]),
				...array_keys(TEXIFTags::Definitions[TEXIFTags::Meta]), ...TFormsEXIF::PictureTags, ...TTIFF::ImageTags,
			],
			TEXIFTags::GPS => array_keys(TEXIFTags::Definitions[TEXIFTags::GPS]),
			TEXIFTags::Interoperability => array_keys(TEXIFTags::Definitions[TEXIFTags::Interoperability]),
		];
		$formless = [];
		foreach ($runs as $run => $ids) {
			foreach ($ids as $id) {
				if (TFormsEXIF::category($run, $id) === 0 && TFormsEXIF::form($run, $id) === null) {
					$formless[] = "$run $id";
				}
			}
		}
		self::assertSame([], $formless, 'a field with no form is kept whatever it holds');

		$known = array_reduce(TFormsEXIF::TypeForms, static fn (int $all, int $form): int => $all | $form, 0);
		$faults = [];
		$seen = [];
		foreach (TFormsEXIF::FieldForms as $run => $groups) {
			foreach ($groups as [$forms, $least, $most, $ids]) {
				if ($forms === 0 || ($forms & ~$known) !== 0 || $least > $most) {
					$faults[] = "$run: a form of no type, or of no length";
				}
				foreach ($ids as $id) {
					if (TFormsEXIF::category($run, $id) !== 0 || isset($seen[$run][$id])) {
						$faults[] = "$run $id is not kept, or has two forms";
					}
					$seen[$run][$id] = true;
				}
			}
		}
		self::assertSame([], $faults);
		self::assertNull(TFormsEXIF::form(TFormsEXIF::MainSpace, 0x7777));
		self::assertNull(TFormsEXIF::form('', 256));
	}

	public function testAFieldKeptForThePictureIsHeldToTheTypeAndTheLengthOfItsDefinition()
	{
		// Text under the width of the picture said nothing of the picture, and stayed
		// through every scrub unreported.
		$exif = $this->block([
			[256, TTIFFDataType::Ascii, "the width, they said\0"],            // one whole number
			[257, TTIFFDataType::UShort, [480]],
			[274, TTIFFDataType::UShort, [1, 6]],                             // one, and here two
			[282, TTIFFDataType::URational, [[72, 1]]],
			[283, TTIFFDataType::Undefined, 'not a resolution'],              // a number, never bytes
			[0x7777, TTIFFDataType::UByte, [1, 2, 3, 4]],
		]);
		$verdicts = array_map(static fn (array $is): string => $is[0] === 0 ? 'kept' : ($is[1] ? 'misheld' : 'unknown'), $exif->classified());
		self::assertSame([256 => 'misheld', 257 => 'kept', 274 => 'misheld', 282 => 'kept', 283 => 'misheld', 0x7777 => 'unknown'], $verdicts);
		self::assertSame([
			'fields of unknown purpose' => '1 field, 4 bytes: not a field this library knows',
			'fields holding other than they are defined to' => '3 fields, 41 bytes: ' . self::Misheld,
		], $exif->getUnreadData());
		self::assertSame([], $exif->getUnreadData(TPrivacyCategory::UnreadCarrier | TPrivacyCategory::TrailingData));

		// A scrub of one category leaves them, and says so; a scrub of everything does not.
		self::assertSame(0, $exif->clearPrivateData(TPrivacyCategory::Location));
		self::assertCount(2, $exif->getUnreadData());
		self::assertSame(4, $exif->clearPrivateData());
		self::assertSame([], $exif->getUnreadData());
		self::assertSame([257, 282], array_keys($exif->getIfd0()->getTags()));
		self::assertSame(0, $exif->clearPrivateData(), 'and a second scrub finds nothing');
	}

	public function testAFieldWithALayoutOfItsOwnIsHeldToThatLayout()
	{
		$u = TTIFFDataType::Undefined;
		$opcode = static fn (int $id, string $data): string => pack('NNNN', $id, 0x01030000, 0, strlen($data)) . $data;
		$tables = "\xFF\xD8\xFF\xDB\x00\x04ab\xFF\xC4\x00\x03c\xFF\xDD\x00\x04\x00\x08\xFF\xD9";
		$profile = ICCProfileBuilder::sRgb();
		$private = TICCProfile::parse($profile);
		$private->setTag('zzzz', "data\0\0\0\0SECRET-private");
		$pim = new TPIM();
		$pim->setEntry(1, 2);
		$cases = [
			// The least and the greatest of the samples: no more of them than the picture has samples.
			'one for each sample' => ['kept', 340, [[277, TTIFFDataType::UShort, [3]], [340, TTIFFDataType::UShort, [0, 0, 0]]]],
			'more than the samples' => ['misheld', 340, [[277, TTIFFDataType::UShort, [3]], [340, TTIFFDataType::UShort, [0, 0, 0, 83, 69]]]],
			'a range for each ink' => ['kept', 336, [[277, TTIFFDataType::UShort, [1]], [336, TTIFFDataType::UByte, [0, 255]]]],
			'more ranges than inks' => ['misheld', 336, [[336, TTIFFDataType::UByte, [0, 255, 83, 69]]]],
			// A version is four digits.
			'a version' => ['kept', 36864, [[36864, $u, '0232']]],
			'four bytes that are no version' => ['misheld', 36864, [[36864, $u, 'SECR']]],
			// The colors of a mosaic, each one of seven.
			'component colors' => ['kept', 37121, [[37121, $u, "\1\2\3\0"]]],
			'four bytes that are no colors' => ['misheld', 37121, [[37121, $u, 'SECR']]],
			'a mosaic of DNG' => ['kept', 33422, [[33422, TTIFFDataType::UByte, [0, 1, 1, 2]]]],
			'a mosaic of Exif, counted high byte first' => ['kept', 41730, [[41730, $u, "\0\2\0\2\0\1\1\2"]]],
			'a mosaic of Exif, counted low byte first' => ['kept', 41730, [[41730, $u, "\2\0\2\0\0\1\1\2"]]],
			'a mosaic of other than its counts' => ['misheld', 41730, [[41730, $u, "\0\2\0\2\0\1\1\2\1"]]],
			'a mosaic of no colors' => ['misheld', 41730, [[41730, $u, "\0\2\0\2SECR"]]],
			// A count and that many pairs.
			'learning intentions' => ['kept', 37511, [[37511, $u, "\0\2\0\1\0\1\0\2\0\1"]]],
			'intentions of another count' => ['misheld', 37511, [[37511, $u, "\0\1\0\1\0\1SECRET"]]],
			'no intentions at all' => ['misheld', 37511, [[37511, $u, "\0\0SECRET"]]],
			// A list of opcodes a converter runs, to the last byte.
			'an opcode list' => ['kept', 51008, [[51008, $u, pack('N', 2) . $opcode(1, 'abcd') . $opcode(9, '')]]],
			'an empty opcode list' => ['kept', 51009, [[51009, $u, pack('N', 0)]]],
			'an opcode no converter runs' => ['misheld', 51008, [[51008, $u, pack('N', 1) . $opcode(99, 'SECRET')]]],
			'bytes after the last opcode' => ['misheld', 51022, [[51022, $u, pack('N', 1) . $opcode(1, '') . 'SECRET']]],
			'fewer opcodes than it counts' => ['misheld', 51008, [[51008, $u, pack('N', 3) . $opcode(1, '')]]],
			// A PrintIM block that is its entries and nothing else.
			'a PrintIM block' => ['kept', TEXIF::PimTag, [[TEXIF::PimTag, $u, $pim->toBinary()]]],
			'a PrintIM block with more in it' => ['misheld', TEXIF::PimTag, [[TEXIF::PimTag, $u, $pim->toBinary() . 'SECRET']]],
			'no PrintIM block' => ['misheld', TEXIF::PimTag, [[TEXIF::PimTag, $u, 'SECRET']]],
			// A color profile that holds no tag of unknown purpose.
			'a color profile' => ['kept', TEXIF::IccTag, [[TEXIF::IccTag, $u, $profile]]],
			'a profile with a tag of its own' => ['misheld', TEXIF::IccTag, [[TEXIF::IccTag, $u, $private->toBinary()]]],
			'no profile' => ['misheld', 50831, [[50831, $u, str_repeat('SECRET', 30)]]],
			// A color map, in a picture that is palette-colored.
			'a color map' => ['kept', 320, [[262, TTIFFDataType::UShort, [3]], [258, TTIFFDataType::UShort, [2]], [320, TTIFFDataType::UShort, array_fill(0, 12, 0)]]],
			'a color map of an indexed picture' => ['kept', 320, [[346, TTIFFDataType::UShort, [1]], [320, TTIFFDataType::UShort, array_fill(0, 6, 0)]]],
			'a color map of another length' => ['misheld', 320, [[262, TTIFFDataType::UShort, [3]], [258, TTIFFDataType::UShort, [2]], [320, TTIFFDataType::UShort, array_fill(0, 9, 0)]]],
			'a color map no picture uses' => ['misheld', 320, [[262, TTIFFDataType::UShort, [2]], [258, TTIFFDataType::UShort, [8]], [320, TTIFFDataType::UShort, array_fill(0, 768, 0)]]],
			'a color map of a depth no palette has' => ['misheld', 320, [[262, TTIFFDataType::UShort, [3]], [258, TTIFFDataType::UShort, [0]], [320, TTIFFDataType::UShort, [0, 0, 0]]]],
			// The names of the inks, in a separated picture that is not CMYK.
			'ink names' => ['kept', 333, [[262, TTIFFDataType::UShort, [5]], [332, TTIFFDataType::UShort, [2]], [334, TTIFFDataType::UShort, [2]], [333, TTIFFDataType::Ascii, "gold\0silver\0"]]],
			'ink names of a CMYK picture' => ['misheld', 333, [[262, TTIFFDataType::UShort, [5]], [333, TTIFFDataType::Ascii, "c\0m\0y\0k\0"]]],
			'ink names of a picture with no inks' => ['misheld', 333, [[262, TTIFFDataType::UShort, [2]], [332, TTIFFDataType::UShort, [2]], [333, TTIFFDataType::Ascii, "a\0b\0c\0d\0"]]],
			'more names than inks' => ['misheld', 333, [[262, TTIFFDataType::UShort, [5]], [332, TTIFFDataType::UShort, [2]], [334, TTIFFDataType::UShort, [1]], [333, TTIFFDataType::Ascii, "gold\0SECRET\0"]]],
			// The tables of a picture stored as JPEG streams.
			'JPEG tables' => ['kept', 347, [[259, TTIFFDataType::UShort, [7]], [347, $u, $tables]]],
			'JPEG tables of a picture that is not JPEG' => ['misheld', 347, [[259, TTIFFDataType::UShort, [5]], [347, $u, $tables]]],
			'tables with no end' => ['misheld', 347, [[259, TTIFFDataType::UShort, [7]], [347, $u, "\xFF\xD8\xFF\xDB\x00\x04ab"]]],
			'a segment that is no table' => ['misheld', 347, [[259, TTIFFDataType::UShort, [7]], [347, $u, "\xFF\xD8\xFF\xFE\x00\x08SECRET\xFF\xD9"]]],
			'a table shorter than its length' => ['misheld', 347, [[259, TTIFFDataType::UShort, [7]], [347, $u, "\xFF\xD8\xFF\xDB\x00\x01ab\xFF\xD9"]]],
			'bytes between the tables' => ['misheld', 347, [[259, TTIFFDataType::UShort, [34892]], [347, $u, "\xFF\xD8\xFF\xDB\x00\x04abSEC\xFF\xD9"]]],
		];
		$wrong = [];
		foreach ($cases as $name => [$expected, $id, $fields]) {
			$verdict = $this->verdict($fields, $id);
			if ($verdict !== $expected) {
				$wrong[] = "$name: $verdict";
			}
		}
		self::assertSame([], $wrong);
	}

	public function testIntentionsAreCountedInTheByteOrderOfTheBlock()
	{
		$exif = new TFormsEXIF();
		$exif->getIfd0()->setTagValues(37511, TTIFFDataType::Undefined, "\2\0\0\1\0\1\0\2\0\1");
		$little = TFormsEXIF::fromSegment($exif->toBinary());
		$little->getTiff()->setIsBigEndian(false);
		self::assertSame(0, $little->classified()[37511][0]);
		$little->getTiff()->setIsBigEndian(true);
		self::assertSame(TPrivacyCategory::UnknownBlock, $little->classified()[37511][0]);
	}

	public function testAJpegStreamNamedByItsOffsetIsThePictureOnlyWhereThePictureIsStoredSo()
	{
		// The offset and length of a JPEG stream in the first directory of an Exif block
		// name a preview: they stayed, with the stream, through a scrub of the thumbnails.
		$fields = [[513, TTIFFDataType::ULong, [8]], [514, TTIFFDataType::ULong, [4]]];
		$thumbnail = (string) TPrivacyCategory::Thumbnail;
		self::assertSame($thumbnail, $this->verdict($fields, 513));
		self::assertSame($thumbnail, $this->verdict($fields, 514));
		self::assertSame($thumbnail, $this->verdict($fields, 513, true), 'nor in a TIFF file that stores its picture another way');
		$old = [...$fields, [259, TTIFFDataType::UShort, [6]]];
		self::assertSame('kept', $this->verdict($old, 513, true), 'the old way of storing a JPEG picture in a TIFF file');
		self::assertSame('kept', $this->verdict($old, 514, true));
		self::assertSame($thumbnail, $this->verdict($old, 513), 'which an Exif block has no picture to store by');

		$exif = $this->block($fields);
		self::assertSame(0, $exif->clearPrivateData(TPrivacyCategory::Unread));
		self::assertSame(2, $exif->clearPrivateData(TPrivacyCategory::Thumbnail));
		self::assertSame([], $exif->getIfd0()->getTags());
	}

	public function testCalibrationsTheSignaturesWithholdFromThePictureAreNoPartOfIt()
	{
		$matrix = [50723, TTIFFDataType::SRational, array_fill(0, 9, [1, 1])];
		$camera = static fn (string $text): array => [50931, TTIFFDataType::Ascii, $text . "\0"];
		$profile = static fn (string $text): array => [50932, TTIFFDataType::Ascii, $text . "\0"];
		$unknown = (string) TPrivacyCategory::UnknownBlock;
		// A converter applies a calibration where the two signatures are the same text.
		self::assertSame('kept', $this->verdict([$matrix], 50723), 'neither stated: the same empty text');
		self::assertSame('kept', $this->verdict([$matrix, $camera('one'), $profile('one')], 50723));
		// The signatures are text of the writer's choosing, and of unknown purpose; removed
		// alone, they would bring into use a calibration the picture was developed without.
		self::assertSame($unknown, $this->verdict([$matrix, $camera('one'), $profile('one')], 50931));
		self::assertSame($unknown, $this->verdict([$matrix, $camera('one'), $profile('two')], 50723));
		self::assertSame($unknown, $this->verdict([$matrix, $camera('SECRET')], 50723));

		$exif = $this->block([$matrix, [50724, TTIFFDataType::SRational, array_fill(0, 9, [1, 1])], $camera('SECRET'), [256, TTIFFDataType::UShort, [640]]]);
		self::assertSame(['fields of unknown purpose' => '3 fields, 151 bytes: not a field this library knows'], $exif->getUnreadData());
		self::assertSame(3, $exif->clearPrivateData());
		self::assertSame([256], array_keys($exif->getIfd0()->getTags()));
	}

	public function testAPointerIsKeptAsTheDirectoriesItLeadsToOrAsOneWholeNumber()
	{
		$exif = new TFormsEXIF();
		$exif->getIfd0()->setTagValues(256, TTIFFDataType::UShort, [640]);
		$exif->getExifIfd(true)->setTagValues(33437, TTIFFDataType::URational, [[28, 10]]);
		$read = TFormsEXIF::fromSegment($exif->toBinary());
		self::assertSame([0, false], $read->classified()[TTIFFDocument::ExifIfdTag], 'a pointer whose directory was read');
		// One whose directory was not is the number it holds, and held to being one.
		self::assertSame('kept', $this->verdict([[TTIFFDocument::ExifIfdTag, TTIFFDataType::ULong, [4000]]], TTIFFDocument::ExifIfdTag));
		self::assertSame('misheld', $this->verdict([[TTIFFDocument::ExifIfdTag, TTIFFDataType::Ascii, "SECRET\0"]], TTIFFDocument::ExifIfdTag));
	}

	public function testTheProfileFieldOfATiffFileIsItsContainersToJudge()
	{
		// The file reads its color profile from this field, reports on it and cleans it.
		$fields = [[TEXIF::IccTag, TTIFFDataType::Undefined, str_repeat('no profile ', 20)]];
		self::assertSame('kept', $this->verdict($fields, TEXIF::IccTag, true));
		self::assertSame('misheld', $this->verdict($fields, TEXIF::IccTag, false));
	}

	public function testAPositionOrAMeasureThatIsNoNumberIsRefusedBeforeAnythingChanges()
	{
		// Converted to the whole numbers a field holds, a value that is not a number was
		// written as zero, and is a warning of PHP's own from PHP 8.5 on.
		$exif = new TEXIF();
		$refused = [];
		$calls = [
			'setLatitude' => [NAN, INF, -INF, 90.5, -91.0],
			'setLongitude' => [NAN, INF, 180.5],
			'setAltitude' => [NAN, -INF, 1.0E+300],
		];
		foreach ($calls as $setter => $values) {
			foreach ($values as $value) {
				try {
					$exif->$setter($value);
				} catch (TInvalidDataValueException $e) {
					$refused[] = $e->getMessage();
				}
			}
		}
		self::assertCount(11, $refused);
		self::assertSame('GPS latitude must be a number from -90 to 90; NAN given.', $refused[0]);
		self::assertSame('GPS altitude must be a number from -4294967.295 to 4294967.295; 1.0E+300 given.', $refused[10]);
		self::assertNull($exif->getGpsIfd(), 'and no directory was made for a position that was refused');

		try {
			$exif->setValueByName('FNumber', NAN);
			self::fail('a float that is no number was written');
		} catch (TInvalidDataValueException $e) {
			self::assertSame('The Exif field \'FNumber\' must be a number from -4294.967295 to 4294.967295; NAN given.', $e->getMessage());
		}
		self::assertNull($exif->getExifIfd());
		self::assertFalse($exif->setValueByName('NoSuchField', NAN), 'a name that is no field is still only that');

		// What is a position is taken as before.
		$exif->setLatitude(-90.0);
		$exif->setLongitude(180.0);
		$exif->setAltitude(-12.5);
		self::assertSame([-90.0, 180.0, -12.5], [$exif->getLatitude(), $exif->getLongitude(), $exif->getAltitude()]);
		$exif->setLatitude(null);
		$exif->setAltitude(null);
		self::assertNull($exif->getLatitude());
	}
}
