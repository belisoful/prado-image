<?php

use Prado\Exceptions\TInvalidDataValueException;
use Prado\Exceptions\TIOException;
use Prado\IO\Image\TIFF\TTIFFDataType;
use Prado\IO\Image\TIFF\TTIFFDocument;
use Prado\IO\Image\TIFF\TTIFFIfd;
use Prado\IO\Image\TIFF\TTIFFTag;
use Prado\IO\Image\TImageFile;
use Prado\IO\Image\TJPEG;
use Prado\IO\TStream;

class TTIFFDocumentTest extends PHPUnit\Framework\TestCase
{
	private function sampleDocument(bool $bigEndian): TTIFFDocument
	{
		$tiff = new TTIFFDocument();
		$tiff->setIsBigEndian($bigEndian);
		$ifd0 = new TTIFFIfd();
		$ifd0->setTagValues(256, TTIFFDataType::ULong, [640]);
		$ifd0->setTagValues(257, TTIFFDataType::ULong, [480]);
		$ifd0->setTagValues(271, TTIFFDataType::Ascii, "PradoCam\0");
		$ifd0->setTagValues(282, TTIFFDataType::URational, [[72, 1]]);
		$exif = new TTIFFIfd();
		$exif->setTagValues(33434, TTIFFDataType::URational, [[1, 125]]);
		$exif->setTagValues(37377, TTIFFDataType::SRational, [[-7, 2]]);
		$pointer = $ifd0->setTagValues(TTIFFDocument::ExifIfdTag, TTIFFDataType::ULong, [0]);
		$pointer->setSubIfd($exif);
		$tiff->addIfd($ifd0);
		return $tiff;
	}

	public function testDataTypeSizes()
	{
		self::assertSame(1, TTIFFDataType::getSize(TTIFFDataType::UByte));
		self::assertSame(2, TTIFFDataType::getSize(TTIFFDataType::UShort));
		self::assertSame(4, TTIFFDataType::getSize(TTIFFDataType::Float));
		self::assertSame(8, TTIFFDataType::getSize(TTIFFDataType::Double));
		self::assertSame(8, TTIFFDataType::getSize(TTIFFDataType::SRational));
		self::assertFalse(TTIFFDataType::isValid(0));
		self::assertSame(4, TTIFFDataType::getSize(TTIFFDataType::Ifd));
		self::assertFalse(TTIFFDataType::isValid(14));
	}

	public function testDataTypePackUnpackRoundTrip()
	{
		$cases = [
			[TTIFFDataType::UByte, [0, 1, 255]],
			[TTIFFDataType::SByte, [-128, -1, 0, 127]],
			[TTIFFDataType::UShort, [0, 1, 65535]],
			[TTIFFDataType::SShort, [-32768, -1, 32767]],
			[TTIFFDataType::ULong, [0, 1, 4294967295]],
			[TTIFFDataType::SLong, [-2147483648, -1, 2147483647]],
			[TTIFFDataType::URational, [[1, 125], [4294967295, 1]]],
			[TTIFFDataType::SRational, [[-7, 2], [1, -3]]],
			[TTIFFDataType::Double, [0.0, -1.5, 1234.5678]],
		];
		foreach ($cases as [$type, $values]) {
			foreach ([true, false] as $bigEndian) {
				$packed = TTIFFDataType::pack($type, $values, $bigEndian);
				self::assertSame(TTIFFDataType::getSize($type) * count($values), strlen($packed));
				self::assertSame($values, TTIFFDataType::unpack($type, $packed, $bigEndian), "type $type");
			}
		}
		// Floats round-trip through 32-bit precision.
		foreach ([true, false] as $bigEndian) {
			$packed = TTIFFDataType::pack(TTIFFDataType::Float, [1.5, -0.25], $bigEndian);
			self::assertEqualsWithDelta([1.5, -0.25], TTIFFDataType::unpack(TTIFFDataType::Float, $packed, $bigEndian), 1e-6);
		}
		self::assertSame('abc', TTIFFDataType::pack(TTIFFDataType::Ascii, 'abc', true));
		self::assertSame("\x01\x02", TTIFFDataType::unpack(TTIFFDataType::Undefined, "\x01\x02", false));
	}

	public function testEveryKnownDataTypeIsPackable()
	{
		// Every type getSize() admits is handled: the three string types by the early
		// return, the other eleven by an arm of the pack/unpack match, so no value set that
		// clears getSize() can fall through the codec.
		$samples = [
			TTIFFDataType::UByte => [1],
			TTIFFDataType::Ascii => "a\0",
			TTIFFDataType::UShort => [1],
			TTIFFDataType::ULong => [1],
			TTIFFDataType::Ifd => [8],
			TTIFFDataType::URational => [[1, 2]],
			TTIFFDataType::SByte => [-1],
			TTIFFDataType::Undefined => "\x01\x02",
			TTIFFDataType::SShort => [-1],
			TTIFFDataType::SLong => [-1],
			TTIFFDataType::SRational => [[-1, 2]],
			TTIFFDataType::Float => [1.0],
			TTIFFDataType::Double => [1.0],
			TTIFFDataType::Utf8 => "\u{00E9}\0",
		];
		self::assertSame(array_keys(TTIFFDataType::Sizes), array_keys($samples));
		foreach ($samples as $type => $values) {
			$packed = TTIFFDataType::pack($type, $values, true);
			self::assertSame(TTIFFDataType::getSize($type) * TTIFFDataType::countOf($type, $values), strlen($packed), "type $type");
			self::assertSame($values, TTIFFDataType::unpack($type, $packed, true), "type $type");
		}
	}

	public function testComposeParseRoundTripBothOrders()
	{
		foreach ([true, false] as $bigEndian) {
			$bytes = $this->sampleDocument($bigEndian)->toBinary();
			self::assertSame($bigEndian ? 'MM' : 'II', substr($bytes, 0, 2));

			$tiff = TTIFFDocument::fromString($bytes);
			self::assertSame($bigEndian, $tiff->getIsBigEndian());
			self::assertSame([], $tiff->getWarnings());
			$ifd0 = $tiff->getIfd(0);
			self::assertSame(640, $ifd0->getTagValue(256));
			self::assertSame('PradoCam', $ifd0->getTagValue(271));
			self::assertSame([[72, 1]], $ifd0->getTag(282)->getValues());
			self::assertEqualsWithDelta(72.0, $ifd0->getTag(282)->getRational(), 1e-9);

			$exif = $ifd0->getTag(TTIFFDocument::ExifIfdTag)->getSubIfd();
			self::assertNotNull($exif);
			self::assertSame([[1, 125]], $exif->getTag(33434)->getValues());
			self::assertSame([[-7, 2]], $exif->getTag(37377)->getValues());
			self::assertEqualsWithDelta(-3.5, $exif->getTag(37377)->getRational(), 1e-9);
		}
	}

	public function testIfd1Chain()
	{
		$tiff = $this->sampleDocument(true);
		$ifd1 = new TTIFFIfd();
		$ifd1->setTagValues(513, TTIFFDataType::ULong, [1234]);
		$tiff->addIfd($ifd1);

		$reparsed = TTIFFDocument::fromString($tiff->toBinary());
		self::assertCount(2, $reparsed->getIfds());
		self::assertSame(1234, $reparsed->getIfd(1)->getTagValue(513));
		self::assertNull($reparsed->getIfd(2));
	}

	public function testPagesAreRemovedFromTheChainInOnePass()
	{
		$tiff = new TTIFFDocument();
		foreach (range(0, 4) as $page) {
			$ifd = new TTIFFIfd();
			$ifd->setTagValues(256, TTIFFDataType::ULong, [$page]);
			$tiff->addIfd($ifd);
		}
		// In any order, with an index that names no page passed over.
		self::assertSame(3, $tiff->removeIfds([3, 1, 9, 0]));
		self::assertSame([2, 4], array_map(static fn (TTIFFIfd $ifd): int => $ifd->getTagValue(256), $tiff->getIfds()));
		self::assertSame([0, 1], array_keys($tiff->getIfds()), 'and the chain is numbered again');
		self::assertSame(0, $tiff->removeIfds([]));
		self::assertCount(2, TTIFFDocument::fromString($tiff->toBinary())->getIfds());
	}

	public function testADirectoryRefusesAFieldPastWhatItsCountCanState()
	{
		// A directory states its count of fields in sixteen bits.  Written with 65,536,
		// the count was 0 and the fields after it were bytes no reader looks at; the
		// write refused it, after the setter had taken it.  The setter refuses it now,
		// and an id no two bytes can state, before anything changes.
		self::assertSame([0xFFFF, 0xFFFF], [TTIFFIfd::MaxEntries, TTIFFIfd::MaxTagId]);
		$narrow = new class () extends TTIFFIfd {
			public const MaxEntries = 2;
		};
		$narrow->setTagValues(256, TTIFFDataType::ULong, [1]);
		$narrow->setTagValues(257, TTIFFDataType::ULong, [1]);
		$narrow->setTagValues(256, TTIFFDataType::ULong, [2]);   // a field replaced is no field added
		$refused = [];
		foreach ([
			'setTagValues' => fn () => $narrow->setTagValues(258, TTIFFDataType::UShort, [8]),
			'setTag' => fn () => $narrow->setTag(new TTIFFTag(258, TTIFFDataType::UShort, [8])),
			'an id past two bytes' => fn () => (new TTIFFIfd())->setTagValues(0x10000, TTIFFDataType::UShort, [8]),
			'an id below zero' => fn () => (new TTIFFIfd())->setTag(new TTIFFTag(-1, TTIFFDataType::UShort, [8])),
		] as $how => $set) {
			try {
				$set();
				$refused[$how] = 'taken';
			} catch (TIOException|TInvalidDataValueException $e) {
				$refused[$how] = $e->getMessage();
			}
		}
		$full = 'A TIFF directory holds the 2 fields its count can state, and has no room for field 258.';
		self::assertSame([
			'setTagValues' => $full, 'setTag' => $full,
			'an id past two bytes' => 'A TIFF field id is two bytes: 65536 is not one.',
			'an id below zero' => 'A TIFF field id is two bytes: -1 is not one.',
		], $refused);
		self::assertSame([256 => [2], 257 => [1]], array_map(static fn (TTIFFTag $tag): array => $tag->getValues(), $narrow->getTags()), 'and nothing changed');
		$narrow->removeTag(257);
		$narrow->setTagValues(258, TTIFFDataType::UShort, [8]);
		self::assertSame([256, 258], array_keys($narrow->getTags()), 'a field removed makes room');
	}

	public function testPreserveOffsetPinsValueArea()
	{
		$tiff = $this->sampleDocument(false);
		$note = str_repeat("\xAB", 64);
		$noteTag = $tiff->getIfd(0)->getTag(TTIFFDocument::ExifIfdTag)->getSubIfd()
			->setTagValues(37500, TTIFFDataType::Undefined, $note);
		$noteTag->setOffset(0x200);
		$noteTag->setPreserveOffset(true);

		$bytes = $tiff->toBinary();
		self::assertSame($note, substr($bytes, 0x200, 64));

		$reparsed = TTIFFDocument::fromString($bytes);
		$reTag = $reparsed->getIfd(0)->getTag(TTIFFDocument::ExifIfdTag)->getSubIfd()->getTag(37500);
		self::assertSame($note, $reTag->getValues());
		self::assertSame(0x200, $reTag->getOffset());
	}

	public function testInlineValuesStayInline()
	{
		$tiff = new TTIFFDocument();
		$ifd = new TTIFFIfd();
		$ifd->setTagValues(305, TTIFFDataType::Ascii, "abc\0");     // exactly 4 bytes: inline
		$ifd->setTagValues(296, TTIFFDataType::UShort, [2]);
		$tiff->addIfd($ifd);
		$bytes = $tiff->toBinary();
		// header(8) + count(2) + 2 entries(24) + next(4) = 38 bytes, nothing out-of-line
		self::assertSame(38, strlen($bytes));
		$reparsed = TTIFFDocument::fromString($bytes);
		self::assertSame('abc', $reparsed->getIfd(0)->getTagValue(305));
		self::assertSame(2, $reparsed->getIfd(0)->getTagValue(296));
	}

	public function testEmptyDocumentComposesABareHeader()
	{
		// With no IFD to point at, the header's first-IFD pointer is zero and the file
		// is the eight header bytes and nothing else.
		$tiff = new TTIFFDocument();
		self::assertSame("MM\x00\x2A\x00\x00\x00\x00", $tiff->toBinary());

		$tiff->setIsBigEndian(false);
		self::assertSame("II\x2A\x00\x00\x00\x00\x00", $tiff->toBinary());

		$reparsed = TTIFFDocument::fromString($tiff->toBinary());
		self::assertSame([], $reparsed->getIfds());
		self::assertSame([], $reparsed->getWarnings());
	}

	public function testReservedSpacesAnswerLowestOffsetFirst()
	{
		// Make's ten-byte value area sits at 52 and Model's at 40, so the pins are
		// collected in tag order but must be reported in offset order.
		$bytes = "MM\x00\x2A\x00\x00\x00\x08"
			. "\x00\x02"
			. "\x01\x0F\x00\x02\x00\x00\x00\x0A\x00\x00\x00\x34"   // Make, 10 Ascii at 52
			. "\x01\x10\x00\x02\x00\x00\x00\x0A\x00\x00\x00\x28"   // Model, 10 Ascii at 40
			. "\x00\x00\x00\x00"
			. "\x00\x00"                                           // 38-39 pad
			. "Scanner-1\0"                                        // 40-49
			. "\x00\x00"                                           // 50-51 pad
			. "PradoCam1\0";                                       // 52-61

		$tiff = TTIFFDocument::fromString($bytes);
		self::assertSame('PradoCam1', $tiff->getIfd(0)->getTagValue(271));
		self::assertSame([], $tiff->getReservedSpaces());   // nothing is pinned yet

		$tiff->getIfd(0)->getTag(271)->setPreserveOffset(true);
		$tiff->getIfd(0)->getTag(272)->setPreserveOffset(true);
		self::assertSame([[40, 10], [52, 10]], $tiff->getReservedSpaces());

		// The writer places everything else around exactly those ranges.
		$out = $tiff->toBinary();
		self::assertSame("Scanner-1\0", substr($out, 40, 10));
		self::assertSame("PradoCam1\0", substr($out, 52, 10));
	}

	public function testMalformedHeaderThrows()
	{
		foreach (['', 'short', "XX\x00\x2A\x00\x00\x00\x08", "MM\x00\x2B\x00\x00\x00\x08"] as $bad) {
			try {
				TTIFFDocument::fromString($bad);
				self::fail('parse accepted malformed header');
			} catch (TIOException $e) {
				self::assertSame('tiff_invalid', $e->getErrorCode());
			}
		}
	}

	public function testTolerantParseCollectsWarnings()
	{
		// Valid header; IFD with one entry whose value offset runs past the data.
		$bytes = "MM\x00\x2A\x00\x00\x00\x08"
			. "\x00\x01"
			. "\x01\x0F\x00\x02\x00\x00\x00\x20\x00\x00\xFF\x00"   // Ascii count 32 at offset 0xFF00
			. "\x00\x00\x00\x00";
		$tiff = TTIFFDocument::fromString($bytes);
		self::assertNotSame([], $tiff->getWarnings());
		self::assertNull($tiff->getIfd(0)->getTag(271));
	}

	public function testThePicturesUnderAPictureAreWrittenBack()
	{
		// A small picture in the first directory and the real one under its SubIFDs field
		// is how a DNG and most camera raw files are laid out.  The field was read as a
		// number, so a write left it pointing where the directory had been, and the
		// directory, its strips and a JPEG preview behind tags 513 and 514 were gone.
		$picture = static function (string $strip, int $kind): TTIFFIfd {
			$ifd = new TTIFFIfd();
			$ifd->setTagValues(254, TTIFFDataType::ULong, [$kind]);
			$ifd->setTagValues(256, TTIFFDataType::ULong, [1]);
			$ifd->setTagValues(273, TTIFFDataType::ULong, [0])->setExternalData([$strip]);
			$ifd->setTagValues(279, TTIFFDataType::ULong, [strlen($strip)]);
			return $ifd;
		};
		foreach ([TTIFFDataType::ULong, TTIFFDataType::Ifd] as $type) {
			$tiff = new TTIFFDocument();
			$first = $picture('SMALL', 1);
			$first->setTagValues(TTIFFDocument::SubIfdsTag, $type, [0, 0])->setSubIfds([$picture('FULL-PICTURE', 0), $picture('ANOTHER-LEVEL', 1)]);
			$first->setTagValues(513, TTIFFDataType::ULong, [0])->setExternalData(['A-JPEG-PREVIEW']);
			$first->setTagValues(514, TTIFFDataType::ULong, [14]);
			$tiff->addIfd($first);
			$bytes = $tiff->toBinary();

			$read = TTIFFDocument::fromString($bytes);
			self::assertSame([], $read->getWarnings());
			$field = $read->getIfd(0)->getTag(TTIFFDocument::SubIfdsTag);
			self::assertSame($type, $field->getType());
			self::assertCount(2, $field->getSubIfds());
			self::assertSame($field->getSubIfds()[0], $field->getSubIfd());
			self::assertSame(['FULL-PICTURE'], $field->getSubIfds()[0]->getTag(273)->getExternalData());
			self::assertSame(['ANOTHER-LEVEL'], $field->getSubIfds()[1]->getTag(273)->getExternalData());
			self::assertSame(['A-JPEG-PREVIEW'], $read->getIfd(0)->getTag(513)->getExternalData());
			self::assertSame($bytes, $read->toBinary(), 'and a write gives the file back');

			// Each offset leads to its directory, wherever a write puts it.
			$read->getIfd(0)->setTagValues(270, TTIFFDataType::Ascii, str_repeat('moved ', 20) . "\0");
			$again = TTIFFDocument::fromString($read->toBinary());
			self::assertSame(['FULL-PICTURE'], $again->getIfd(0)->getTag(TTIFFDocument::SubIfdsTag)->getSubIfds()[0]->getTag(273)->getExternalData());
			self::assertSame(['ANOTHER-LEVEL'], $again->getIfd(0)->getTag(TTIFFDocument::SubIfdsTag)->getSubIfds()[1]->getTag(273)->getExternalData());

			// Read without its strips, they are carried through a write all the same.
			$scanned = TTIFFDocument::scanStream(TStream::fromString($bytes), null, 16777216, true);
			self::assertCount(2, $scanned->getIfd(0)->getTag(TTIFFDocument::SubIfdsTag)->getSubIfds());
			$target = fopen('php://temp', 'r+b');
			$scanned->streamTo($target);
			rewind($target);
			self::assertSame($bytes, stream_get_contents($target));
			fclose($target);
		}

		// One directory is read once, however many offsets lead to it, and an offset that
		// leads to none is left out: the field keeps the directories that were read.
		$at = strpos($bytes, pack('nnN', TTIFFDocument::SubIfdsTag, TTIFFDataType::Ifd, 2));
		$offsets = unpack('N', substr($bytes, $at + 8, 4))[1];
		$same = substr_replace($bytes, substr($bytes, $offsets, 4), $offsets + 4, 4);
		$read = TTIFFDocument::fromString($same);
		self::assertCount(1, $read->getIfd(0)->getTag(TTIFFDocument::SubIfdsTag)->getSubIfds());
		self::assertStringContainsString('already read', implode(' ', $read->getWarnings()));
		$none = substr_replace($bytes, pack('N', strlen($bytes) + 100), $offsets + 4, 4);
		self::assertCount(1, TTIFFDocument::fromString($none)->getIfd(0)->getTag(TTIFFDocument::SubIfdsTag)->getSubIfds());

		// A field with no directory read for it is a plain value again.
		$field = new TTIFFTag(TTIFFDocument::SubIfdsTag, TTIFFDataType::ULong, [8]);
		$field->setSubIfd(new TTIFFIfd());
		$field->setSubIfd(null);
		self::assertSame([], $field->getSubIfds());
		self::assertNull($field->getSubIfd());

		// The thumbnail of an Exif block is the block's own to keep: the second directory
		// of the chain is where it lies, and its pair is not captured there.
		$exif = new \Prado\IO\Image\Meta\TEXIF();
		$exif->setThumbnail("\xFF\xD8thumb\xFF\xD9");
		$block = \Prado\IO\Image\Meta\TEXIF::fromSegment($exif->toBinary());
		self::assertNull($block->getTiff()->getIfd(1)->getTag(513)->getExternalData());
		self::assertSame("\xFF\xD8thumb\xFF\xD9", $block->getThumbnail());
	}

	public function testDataTypeSizeRejectsAnUnknownType()
	{
		foreach ([0, 14, 128] as $type) {
			try {
				TTIFFDataType::getSize($type);
				self::fail("getSize accepted data type $type");
			} catch (TInvalidDataValueException $e) {
				self::assertSame('tiff_datatype_invalid', $e->getErrorCode());
			}
		}
	}

	public function testAFieldRefusesValuesOfAFormItsTypeDoesNotHold()
	{
		// A list where text belongs was written as the word "Array", with a warning for each
		// value.  A field takes the bytes of any type, or a list of the values its type holds,
		// and checks that before it takes them.
		$refused = [
			[TTIFFDataType::Ascii, ['Me']],
			[TTIFFDataType::UShort, [1, 2.5]],
			[TTIFFDataType::ULong, ['7']],
			[TTIFFDataType::URational, [1, 2]],
			[TTIFFDataType::SRational, [[1, 2.0]]],
			[TTIFFDataType::Double, [1.5, 'x']],
		];
		$accepted = [];
		foreach ($refused as [$type, $values]) {
			try {
				new TTIFFTag(315, $type, $values);
				$accepted[] = $type;
			} catch (TInvalidDataValueException $e) {
				$last = $e;
			}
		}
		self::assertSame([], $accepted);
		self::assertSame('tiff_values_invalid', $last->getErrorCode());

		$kept = [
			new TTIFFTag(315, TTIFFDataType::Ascii, "Me\0"),
			new TTIFFTag(315, TTIFFDataType::Ascii),   // no values: the empty string
			new TTIFFTag(282, TTIFFDataType::URational, [[72, 1]]),
			new TTIFFTag(340, TTIFFDataType::Double, [1, 2.5]),
			new TTIFFTag(33723, TTIFFDataType::ULong, "\x1C\x02\x00\x00"),   // the bytes, of any type
		];
		self::assertSame(["Me\0", '', [[72, 1]], [1, 2.5], "\x1C\x02\x00\x00"], array_map(fn ($tag) => $tag->getValues(), $kept));

		// A change that is refused leaves the field, and the directory, as they were.
		$tag = new TTIFFTag(256, TTIFFDataType::UShort, [640]);
		$ifd = new TTIFFIfd();
		$changes = [
			fn () => $tag->setValues([640.5]),
			fn () => $tag->setType(TTIFFDataType::Ascii),
			fn () => $ifd->setTagValues(315, TTIFFDataType::Ascii, ['Me']),
		];
		$taken = 0;
		foreach ($changes as $change) {
			try {
				$change();
				$taken++;
			} catch (TInvalidDataValueException) {
			}
		}
		self::assertSame([0, TTIFFDataType::UShort, [640], null], [$taken, $tag->getType(), $tag->getValues(), $ifd->getTag(315)]);
	}

	public function testParseWarnsOnALoopingIfdChain()
	{
		// IFD0 at 8 chains to IFD1 at 26, whose next pointer loops back to IFD0.
		$bytes = "MM\x00\x2A\x00\x00\x00\x08"
			. "\x00\x01" . "\x01\x0F\x00\x02\x00\x00\x00\x04" . "abc\0" . "\x00\x00\x00\x1A"
			. "\x00\x01" . "\x01\x10\x00\x02\x00\x00\x00\x04" . "def\0" . "\x00\x00\x00\x08";

		$tiff = TTIFFDocument::fromString($bytes);
		self::assertCount(2, $tiff->getIfds());
		self::assertSame('abc', $tiff->getIfd(0)->getTagValue(271));
		self::assertSame('def', $tiff->getIfd(1)->getTagValue(272));
		self::assertNotEmpty(array_filter($tiff->getWarnings(), fn ($w) => str_contains($w, 'loops back to offset 8')));
	}

	/** IFD0 holding the Exif IFD pointer as many times as asked, each one back at IFD0. */
	private function selfPointingTiff(int $pointers): string
	{
		return "MM\x00\x2A\x00\x00\x00\x08" . pack('n', $pointers)
			. str_repeat(pack('nnNN', 0x8769, 4, 1, 8), $pointers) . pack('N', 0);
	}

	/**
	 * A chain of IFDs with no loop in it: each points at the next twice, through the Exif
	 * and the GPS pointer, so following every pointer doubles the work at every level.
	 * @param int $levels
	 */
	private function twicePointingTiff(int $levels): string
	{
		$bytes = "MM\x00\x2A\x00\x00\x00\x08";
		for ($i = 1; $i < $levels; $i++) {
			$next = 8 + $i * 30;
			$bytes .= pack('n', 2) . pack('nnNN', 0x8769, 4, 1, $next) . pack('nnNN', 0x8825, 4, 1, $next) . pack('N', 0);
		}
		return $bytes . pack('n', 0) . pack('N', 0);   // the last level points nowhere
	}

	public function testASubIfdPointerBackAtAnIfdAlreadyReadIsNotFollowed()
	{
		// Two pointers back at their own IFD used to double the work at each of 64 levels.
		$tiff = TTIFFDocument::fromString($this->selfPointingTiff(2));

		self::assertCount(1, $tiff->getIfds());
		self::assertNull($tiff->getIfd(0)->getTag(0x8769)->getSubIfd(), 'IFD0 is not read again as its own sub-IFD');
		self::assertCount(2, array_filter($tiff->getWarnings(), fn ($w) => str_contains($w, 'tag 34665 points at the IFD at offset 8, which was already read')));
	}

	public function testEachIfdIsReadOnceHoweverManyPointersLeadToIt()
	{
		$tiff = TTIFFDocument::fromString($this->twicePointingTiff(40));

		$depth = 0;
		for ($ifd = $tiff->getIfd(0); $ifd !== null; $ifd = $ifd->getTag(0x8769)?->getSubIfd()) {
			$depth++;
			self::assertNull($ifd->getTag(0x8825)?->getSubIfd(), 'the second pointer to the same IFD is not followed');
		}
		self::assertSame(40, $depth, 'the first pointer at every level is');
		self::assertCount(39, array_filter($tiff->getWarnings(), fn ($w) => str_contains($w, 'which was already read')));
	}

	public function testADocumentOverThePartCeilingIsRefused()
	{
		$entries = fn (int $n) => "MM\x00\x2A\x00\x00\x00\x08" . pack('n', $n) . str_repeat(pack('nnNN', 0x0100, 4, 1, 1), $n) . pack('N', 0);
		TImageFile::setMaxParts(8);
		try {
			// The directory is a part as each of its fields is: seven fields make eight.
			self::assertCount(1, TTIFFDocument::fromString($entries(7))->getIfds());
			try {
				TTIFFDocument::fromString($entries(8));
				self::fail('eight entries and their directory are over a ceiling of eight');
			} catch (\Prado\Exceptions\TIOException $e) {
				self::assertStringContainsString('parts', $e->getMessage());
			}
			try {
				TTIFFDocument::fromString($entries(12));
				self::fail('twelve entries are over a ceiling of eight');
			} catch (TIOException $e) {
				self::assertStringContainsString('parts', $e->getMessage());
			}
			// A JPEG keeps such a block as a segment it does not interpret, and still opens.
			$jpeg = TJPEG::fromString("\xFF\xD8\xFF\xE1" . pack('n', 8 + strlen($entries(12))) . "Exif\0\0" . $entries(12) . "\xFF\xD9");
			self::assertNull($jpeg->getEXIF());
			self::assertStringContainsString($entries(12), $jpeg->toBinary());

			// A read through readIfdAt() is a count of its own each time.
			$reader = new TTIFFDocument();
			foreach ([1, 2] as $read) {
				[$ifd] = $reader->readIfdAt($entries(6), 8);
				self::assertNotNull($ifd, "read $read");
			}
		} finally {
			TImageFile::setMaxParts(null);
		}
	}

	/**
	 * Builds a TIFF whose one field is SubIFDs, pointing at empty directories.
	 * @param int $children How many offsets the field holds, two or more.
	 * @param bool $distinct Whether each names a directory of its own, or all name the one.
	 */
	private function fanOutTiff(int $children, bool $distinct): string
	{
		$values = 8 + 2 + 12 + 4;
		$first = $values + 4 * $children;
		$offsets = '';
		for ($i = 0; $i < $children; $i++) {
			$offsets .= pack('N', $distinct ? $first + 6 * $i : $first);
		}
		return "MM\x00\x2A\x00\x00\x00\x08" . pack('n', 1) . pack('nnNN', TTIFFDocument::SubIfdsTag, 4, $children, $values) . pack('N', 0)
			. $offsets . str_repeat(pack('n', 0) . pack('N', 0), $distinct ? $children : 1);
	}

	public function testEveryDirectoryAFieldPointsAtIsAPart()
	{
		// An empty directory added nothing to the count and cost an object and its place
		// in two lists; an offset already read cost a line among the warnings.  Either was
		// had for five bytes of file, and 750 KB of them passed a limit of 128 MiB.
		TImageFile::setMaxParts(40);
		try {
			foreach ([true, false] as $distinct) {
				$which = $distinct ? 'distinct' : 'repeated';
				$small = $this->fanOutTiff(30, $distinct);
				$read = [TTIFFDocument::fromString($small), TTIFFDocument::scanStream(TestIOHelper::dataResource($small))];
				foreach ($read as $tiff) {
					self::assertCount($distinct ? 30 : 1, $tiff->getIfd(0)->getTag(TTIFFDocument::SubIfdsTag)->getSubIfds(), $which);
					self::assertCount($distinct ? 0 : 29, $tiff->getWarnings(), $which);
				}
				$large = $this->fanOutTiff(60, $distinct);
				$readers = [
					'whole' => static fn () => TTIFFDocument::fromString($large),
					'scanned' => static fn () => TTIFFDocument::scanStream(TestIOHelper::dataResource($large)),
				];
				foreach ($readers as $how => $reader) {
					try {
						$reader();
						self::fail("sixty $which directories are over a ceiling of forty, $how");
					} catch (\Prado\Exceptions\TIOException $e) {
						self::assertStringContainsString('parts', $e->getMessage(), "$which, $how");
					}
				}
				// Inside a JPEG the block is a segment that is not interpreted, and the file opens.
				$jpeg = TJPEG::fromString("\xFF\xD8\xFF\xE1" . pack('n', 8 + strlen($large)) . "Exif\0\0" . $large . "\xFF\xD9");
				self::assertNull($jpeg->getEXIF(), $which);
				self::assertStringContainsString($large, $jpeg->toBinary(), $which);
			}
		} finally {
			TImageFile::setMaxParts(null);
		}
	}

	public function testAChainIsAsLongAsItIsAndEachOfItsDirectoriesIsAPart()
	{
		// The chain stopped at sixty-four directories without a word: the pages after that
		// were not read, and a rewrite of the file did not have them.
		$tiff = new TTIFFDocument();
		for ($page = 1; $page <= 70; $page++) {
			$ifd = new TTIFFIfd();
			$ifd->setTagValues(256, TTIFFDataType::ULong, [$page]);
			$tiff->addIfd($ifd);
		}
		$bytes = $tiff->toBinary();
		$whole = TTIFFDocument::fromString($bytes);
		$scanned = TTIFFDocument::scanStream(TestIOHelper::dataResource($bytes));
		foreach ([$whole, $scanned] as $read) {
			self::assertCount(70, $read->getIfds());
			self::assertSame(70, $read->getIfd(69)->getTagValue(256));
			self::assertSame([], $read->getWarnings());
		}
		self::assertSame($bytes, $whole->toBinary());

		// What bounds it is the ceiling every other record is counted against.
		TImageFile::setMaxParts(100);
		try {
			foreach (['whole', 'scanned'] as $how) {
				try {
					$how === 'whole' ? TTIFFDocument::fromString($bytes) : TTIFFDocument::scanStream(TestIOHelper::dataResource($bytes));
					self::fail("seventy directories of one field each are over a ceiling of a hundred, $how");
				} catch (\Prado\Exceptions\TIOException $e) {
					self::assertStringContainsString('parts', $e->getMessage(), $how);
				}
			}
		} finally {
			TImageFile::setMaxParts(null);
		}
	}

	public function testUnpackedValuesAreHeldToTheCeilingWhateverTheLengthOfTheData()
	{
		// A rational is 8 bytes in the file and 320 unpacked.  Counted against the part
		// ceiling with its allowance for the length of the data, every 256 bytes of file
		// bought 2,048 bytes of arrays: padding alone made room for any number of them.
		$rationals = static fn (int $count, int $padding): string => "II*\0" . pack('V', 8) . pack('v', 1)
			. pack('vvVV', 0x9999, TTIFFDataType::URational, $count, 26) . pack('V', 0)
			. str_repeat(pack('VV', 1, 3), $count) . str_repeat("\0", $padding);
		TImageFile::setMaxParts(8);
		try {
			// Eight parts of 2,048 bytes hold fifty-seven rationals, and not one more, however
			// much of the file there is beside them.
			foreach ([64, 1048576] as $padding) {
				$held = $rationals(57, $padding);
				self::assertCount(57, TTIFFDocument::fromString($held)->getIfd(0)->getTagValue(0x9999), "padding $padding");
				self::assertCount(57, TTIFFDocument::scanStream(TestIOHelper::dataResource($held))->getIfd(0)->getTagValue(0x9999), "padding $padding");
				$over = $rationals(58, $padding);
				foreach (['whole', 'scanned'] as $how) {
					try {
						$how === 'whole' ? TTIFFDocument::fromString($over) : TTIFFDocument::scanStream(TestIOHelper::dataResource($over));
						self::fail("fifty-eight rationals are held, $how, padding $padding");
					} catch (\Prado\Exceptions\TIOException $e) {
						self::assertStringContainsString('more than the 8 parts', $e->getMessage(), "$how, padding $padding");
					}
				}
			}

			// A directory inside metadata that is over a ceiling reads as absent, and says so.
			$reader = new TTIFFDocument();
			$reader->setIsBigEndian(false);
			self::assertSame([null, 0], $reader->readIfdAt($rationals(58, 64), 8));
			self::assertCount(1, $reader->getWarnings());
			self::assertStringStartsWith('IFD at 8 was not read: The data holds more than the 8 parts', $reader->getWarnings()[0]);
			[$ifd] = $reader->readIfdAt($rationals(57, 64), 8);
			self::assertCount(57, $ifd->getTagValue(0x9999));
		} finally {
			TImageFile::setMaxParts(null);
		}
	}

	/**
	 * Builds a little-endian TIFF of one directory: a width, strip offsets, and byte counts
	 * as given, with the strips after the values.
	 * @param ?int[] $counts The byte counts the file states, or null for no such field.
	 * @param string ...$strips The strips.
	 */
	private function stripsTiff(?array $counts, string ...$strips): string
	{
		$fields = [256 => [2], 273 => array_fill(0, count($strips), 0)] + ($counts === null ? [] : [279 => $counts]);
		$at = 8 + 2 + 12 * count($fields) + 4;
		$areas = [];
		foreach ($fields as $id => $values) {
			if (count($values) > 1) {
				$areas[$id] = $at;
				$at += 4 * count($values);
			}
		}
		foreach ($strips as $index => $strip) {
			$fields[273][$index] = $at;
			$at += strlen($strip);
		}
		$table = '';
		$data = '';
		foreach ($fields as $id => $values) {
			$packed = implode('', array_map(static fn (int $value): string => pack('V', $value), $values));
			$table .= pack('vvV', $id, TTIFFDataType::ULong, count($values)) . (isset($areas[$id]) ? pack('V', $areas[$id]) : str_pad($packed, 4, "\0"));
			$data .= isset($areas[$id]) ? $packed : '';
		}
		return "II*\0" . pack('V', 8) . pack('v', count($fields)) . $table . pack('V', 0) . $data . implode('', $strips);
	}

	public function testStripsThatCannotBeToldApartAreReportedAndTheWriteRefused()
	{
		// Two offsets and one byte count: nothing says where a strip ends, so none is held.
		// The file was written all the same, twelve bytes shorter, its offsets naming
		// places in the new layout where the strips no longer were.
		$cases = [
			'tag 273 has 2 offsets but 1 byte counts' => $this->stripsTiff([12], 'STRIP-ONE!!!', 'STRIP-TWO!!!'),
			'tag 273 has 2 offsets but 0 byte counts' => $this->stripsTiff([], 'STRIP-ONE!!!', 'STRIP-TWO!!!'),
			'tag 273 has 2 offsets and no byte counts (tag 279)' => $this->stripsTiff(null, 'STRIP-ONE!!!', 'STRIP-TWO!!!'),
		];
		foreach ($cases as $why => $bytes) {
			$readers = [
				'whole' => static fn (): TTIFFDocument => TTIFFDocument::fromString($bytes),
				'scanned' => static fn (): TTIFFDocument => TTIFFDocument::scanStream(TestIOHelper::dataResource($bytes), null, null, true),
			];
			foreach ($readers as $how => $read) {
				$tiff = $read();
				$ifd = $tiff->getIfd(0);
				$offsets = $ifd->getTag(273)->getValues();
				self::assertSame([$why], $tiff->getWarnings(), $how);
				self::assertSame([[$ifd, 273, $why]], $tiff->getUnplacedBlocks(), $how);
				$writes = [
					'toBinary' => static fn () => $tiff->toBinary(),
					'streamTo' => static fn () => $tiff->streamTo(TestIOHelper::memoryResource()),
					'getComposedLength' => static fn () => $tiff->getComposedLength(),
				];
				foreach ($writes as $name => $write) {
					try {
						$write();
						self::fail("$name wrote a document that names strips it does not hold, $how");
					} catch (\Prado\Exceptions\TIOException $e) {
						self::assertSame("TIFF data is invalid: $why, so the blocks it names cannot be told apart and a write would lose them.", $e->getMessage(), "$name, $how");
					}
				}
				self::assertSame($offsets, $ifd->getTag(273)->getValues(), "nothing was changed by the refusal, $how");
				self::assertNull($ifd->getTag(273)->getExternalData(), $how);

				// The caller may write it without them, and says so.
				self::assertSame(1, $tiff->removeUnplacedBlocks(), $how);
				self::assertSame([256], array_keys($ifd->getTags()), $how);
				self::assertSame([], $tiff->getUnplacedBlocks(), $how);
				self::assertSame(0, $tiff->removeUnplacedBlocks(), $how);
				self::assertSame([256], array_keys(TTIFFDocument::fromString($tiff->toBinary())->getIfd(0)->getTags()), $how);
			}
		}

		// A scan that leaves the strips where they are captures none, and has none to lose.
		$bytes = $this->stripsTiff([12], 'STRIP-ONE!!!', 'STRIP-TWO!!!');
		$scanned = TTIFFDocument::scanStream(TestIOHelper::dataResource($bytes));
		self::assertSame([], $scanned->getUnplacedBlocks());
		self::assertSame([], $scanned->getWarnings());
		self::assertSame([256, 273, 279], array_keys(TTIFFDocument::fromString($scanned->toBinary())->getIfd(0)->getTags()));

		// Offsets that are no numbers name no blocks: there is nothing to lose.
		$none = "II*\0" . pack('V', 8) . pack('v', 1) . pack('vvVV', 273, TTIFFDataType::URational, 1, 26) . pack('V', 0) . pack('VV', 8, 1);
		$tiff = TTIFFDocument::fromString($none);
		self::assertSame([], $tiff->getUnplacedBlocks());
		self::assertSame([], $tiff->getWarnings());
		self::assertSame(strlen($none), strlen($tiff->toBinary()));
	}

	public function testAFieldOfUnplacedBlocksIsNoLongerOneOnceItIsChanged()
	{
		$bytes = $this->stripsTiff([12], 'STRIP-ONE!!!', 'STRIP-TWO!!!');

		// Given its blocks, the field is written with them and the lengths that are true.
		$tiff = TTIFFDocument::fromString($bytes);
		$tiff->getIfd(0)->getTag(273)->setExternalData(['STRIP-ONE!!!', 'STRIP-TWO!!!']);
		self::assertSame([], $tiff->getUnplacedBlocks());
		$round = TTIFFDocument::fromString($tiff->toBinary());
		self::assertSame(['STRIP-ONE!!!', 'STRIP-TWO!!!'], $round->getIfd(0)->getTag(273)->getExternalData());
		self::assertSame([12, 12], $round->getIfd(0)->getTagValue(279));
		self::assertSame([], $round->getWarnings());

		// Replaced by a field of the caller's own, it is the caller's.
		$tiff = TTIFFDocument::fromString($bytes);
		$tiff->getIfd(0)->setTagValues(273, TTIFFDataType::ULong, [1, 2]);
		self::assertSame([], $tiff->getUnplacedBlocks());
		self::assertSame([1, 2], TTIFFDocument::fromString($tiff->toBinary())->getIfd(0)->getTagValue(273));

		// Removed, or gone with its directory, it is no field at all.
		$tiff = TTIFFDocument::fromString($bytes);
		$tiff->getIfd(0)->removeTag(273);
		self::assertSame([], $tiff->getUnplacedBlocks());
		self::assertSame([256, 279], array_keys(TTIFFDocument::fromString($tiff->toBinary())->getIfd(0)->getTags()));
		$tiff = TTIFFDocument::fromString($bytes);
		$tiff->removeIfd(0);
		self::assertSame([], $tiff->getUnplacedBlocks());
		self::assertSame("II*\0\0\0\0\0", $tiff->toBinary());
	}

	public function testAStripThatRunsPastTheDataIsWhatTheDataHoldsOfIt()
	{
		// One strip stated longer than the data used to cost the field every strip it had:
		// none was held, and the rewrite had none.  The strip is what there is of it.
		$bytes = $this->stripsTiff([12, 500], 'STRIP-ONE!!!', 'STRIP-TWO!!!');
		$why = 'tag 273 has 1 of its blocks cut short: each runs past the data, or has a negative offset or byte count';
		$whole = TTIFFDocument::fromString($bytes);
		self::assertSame(['STRIP-ONE!!!', 'STRIP-TWO!!!'], $whole->getIfd(0)->getTag(273)->getExternalData());
		self::assertSame([$why], $whole->getWarnings());
		self::assertSame([], $whole->getUnplacedBlocks());
		self::assertSame([], $whole->getUnownedRanges());

		$source = TestIOHelper::dataResource($bytes);
		$scanned = TTIFFDocument::scanStream($source, null, null, true);
		self::assertSame([$why], $scanned->getWarnings());
		self::assertSame(24, $scanned->getDeferredLength());
		self::assertSame(0, $whole->getDeferredLength());
		self::assertSame($whole->toBinary(), $scanned->toBinary());

		// The write states the lengths that are true of the strips.
		$round = TTIFFDocument::fromString($whole->toBinary());
		self::assertSame([12, 12], $round->getIfd(0)->getTagValue(279));
		self::assertSame(['STRIP-ONE!!!', 'STRIP-TWO!!!'], $round->getIfd(0)->getTag(273)->getExternalData());
		self::assertSame([], $round->getWarnings());

		// A strip that begins past the end of the data is no bytes at all.
		$past = substr_replace($bytes, pack('V', strlen($bytes) + 100), 8 + 2 + 12 * 3 + 4 + 4, 4);
		foreach ([TTIFFDocument::fromString($past), TTIFFDocument::scanStream(TestIOHelper::dataResource($past), null, null, true)] as $tiff) {
			self::assertSame([$why], $tiff->getWarnings());
			self::assertSame(['STRIP-ONE!!!', ''], array_map(static fn ($block): string => is_string($block) ? $block : $block->read(), $tiff->getIfd(0)->getTag(273)->getExternalData()));
		}
		fclose($source);
	}

	public function testTheLengthOfAWriteIsKnownWithoutWritingIt()
	{
		$tiff = $this->sampleDocument(true);
		self::assertSame(strlen($tiff->toBinary()), $tiff->getComposedLength());
		// A value pinned past everything else is where the document ends.
		$note = $tiff->getIfd(0)->setTagValues(37500, TTIFFDataType::Undefined, str_repeat("\xAB", 64));
		$note->setOffset(0x400);
		$note->setPreserveOffset(true);
		self::assertSame(0x440, $tiff->getComposedLength());
		self::assertSame(0x440, strlen($tiff->toBinary()));
		self::assertSame(8, (new TTIFFDocument())->getComposedLength());

		// And the zeros ahead of a pinned value are written a piece at a time.
		$small = new TSmallGapDocument();
		$small->addIfd($tiff->getIfd(0));
		$target = TestIOHelper::memoryResource();
		self::assertSame(0x440, $small->streamTo($target));
		rewind($target);
		self::assertSame($small->toBinary(), stream_get_contents($target));
		fclose($target);
	}

	public function testBlocksAreWrittenInTheirPlacesAmongTheTablesAndThePinnedValues()
	{
		// The strips are written from the lists their field holds, taken in turn among
		// the sorted tables and values, and no record is made of each to sort it with
		// them.  A value pinned where a strip would have gone is written between two of
		// them, one pinned past them all after the last, and a strip of no bytes shares
		// its place with whatever is written there.
		$tiff = TTIFFDocument::fromString($this->stripsTiff([8, 8, 0, 8], 'STRIP-01', 'STRIP-02', '', 'STRIP-04'));
		$ifd = $tiff->getIfd(0);
		$between = $ifd->setTagValues(37500, TTIFFDataType::Undefined, 'PINNED-A');
		$after = $ifd->setTagValues(37510, TTIFFDataType::Undefined, 'PINNED-B');
		// Where the strips go once the two values, of eight bytes each, are pinned elsewhere.
		$first = TTIFFDocument::fromString($tiff->toBinary())->getIfd(0)->getTag(273)->getIntegers()[0] - 16;
		$between->setOffset($first + 10);
		$between->setPreserveOffset(true);
		$after->setOffset(0x200);
		$after->setPreserveOffset(true);

		$bytes = $tiff->toBinary();
		self::assertSame(0x208, strlen($bytes));
		self::assertSame(0x208, $tiff->getComposedLength());
		self::assertSame('PINNED-A', substr($bytes, $first + 10, 8));
		self::assertSame('PINNED-B', substr($bytes, 0x200, 8));
		$target = TestIOHelper::memoryResource();
		self::assertSame(0x208, $tiff->streamTo($target));
		rewind($target);
		self::assertSame($bytes, stream_get_contents($target));
		fclose($target);

		$again = TTIFFDocument::fromString($bytes)->getIfd(0);
		self::assertSame(['STRIP-01', 'STRIP-02', '', 'STRIP-04'], $again->getTag(273)->getExternalData());
		self::assertSame([$first, $first + 18, $first + 26, $first + 26], $again->getTag(273)->getIntegers(), 'the second strip is placed past the pinned value');
		self::assertSame('PINNED-A', $again->getTag(37500)->getValues());
	}

	public function testAReadCountedWithAnotherGoesOnFromItsCounts()
	{
		// A directory of four fields, read from bytes of its own.
		$directory = pack('v', 4) . str_repeat(pack('vvVV', 0x0100, TTIFFDataType::ULong, 1, 1), 4);
		TImageFile::setMaxParts(6);
		try {
			// A read of its own begins its own counts, as often as it is made.
			$first = new TTIFFDocument();
			$first->setIsBigEndian(false);
			self::assertNotNull($first->readIfdAt($directory, 0, 0, false)[0]);
			self::assertNotNull($first->readIfdAt($directory, 0, 0, false)[0]);
			self::assertSame([], $first->getWarnings());

			// One counted with another begins where that one stood: four and four are over six.
			$second = new TTIFFDocument();
			$second->setIsBigEndian(false);
			$second->countWith($first);
			self::assertNull($second->readIfdAt($directory, 0, 0, false)[0]);
			self::assertCount(1, $second->getWarnings());
			self::assertStringContainsString('was not read: The data holds more than', $second->getWarnings()[0]);
			// Nothing was given back to the first, which reads as it did.
			self::assertNotNull($first->readIfdAt($directory, 0, 0, false)[0]);

			// So does a document parsed whole: its directory, and a directory counted with it.
			$whole = "II*\0" . pack('V', 8) . $directory . pack('V', 0);
			$parsed = TTIFFDocument::fromString($whole);
			self::assertCount(1, $parsed->getIfd(0)->getTags());
			try {
				TTIFFDocument::fromString($whole, null, $parsed);
				self::fail('the second parse was counted alone');
			} catch (TIOException $e) {
				self::assertStringContainsString('parts its ceiling and length allow', $e->getMessage());
			}
		} finally {
			TImageFile::setMaxParts(null);
		}
		self::assertCount(1, TTIFFDocument::fromString($whole, null, $parsed)->getIfd(0)->getTags());
	}

	public function testAReadCountedWithAnotherPaysForTheValuesItCopies()
	{
		// One field of a hundred thousand bytes.  Under a budget of a megabyte the file is
		// paid for at four bytes of it a byte, and so is each copy a read counted with it
		// makes of the value: one more fits, and a second leaves nothing for a part.
		$at = 8 + 2 + 12 + 4;
		$whole = "II*\0" . pack('V', 8) . pack('v', 1) . pack('vvVV', 0x9000, TTIFFDataType::Undefined, 100000, $at) . pack('V', 0) . str_repeat('v', 100000);
		$limit = (string) ini_set('memory_limit', '-1');
		TImageFile::setMemoryBudget(1 << 20);
		try {
			$parsed = TTIFFDocument::fromString($whole);
			$readers = [$parsed];
			$read = [];
			foreach ([1, 2] as $copy) {
				$reader = new TTIFFDocument();
				$reader->setIsBigEndian(false);
				$reader->countWith($readers[$copy - 1]);
				$read[$copy] = $reader->readIfdAt($whole, 8)[0] !== null;
				$readers[$copy] = $reader;
			}
			self::assertSame([1 => true, 2 => false], $read);
			self::assertStringContainsString('which leaves none of the memory budget for its parts', $readers[2]->getWarnings()[0]);
			// A read of its own is paid for beside the bytes it is given, as it was.
			$alone = new TTIFFDocument();
			$alone->setIsBigEndian(false);
			self::assertNotNull($alone->readIfdAt($whole, 8)[0]);

			// A scan is paid for beside the values it holds, and a read counted with it beside those.
			$scanned = TTIFFDocument::scanStream(TestIOHelper::dataResource($whole));
			$reader = new TTIFFDocument();
			$reader->setIsBigEndian(false);
			$reader->countWith($scanned);
			self::assertNotNull($reader->readIfdAt($whole, 8)[0]);
			$third = new TTIFFDocument();
			$third->setIsBigEndian(false);
			$third->countWith($reader);
			self::assertNull($third->readIfdAt($whole, 8)[0]);
		} finally {
			TImageFile::setMemoryBudget(null);
			ini_set('memory_limit', $limit);
		}
	}

	public function testParseWarnsOnAnIfdOutsideTheData()
	{
		// A valid header whose first-IFD pointer addresses the very end of the data.
		$tiff = TTIFFDocument::fromString("MM\x00\x2A\x00\x00\x00\x08");
		self::assertSame([], $tiff->getIfds());
		self::assertSame(['IFD offset 8 is outside the data'], $tiff->getWarnings());
	}

	public function testParseClampsAnEntryCountBeyondTheData()
	{
		// The table declares five entries but only one fits in the data.
		$bytes = "MM\x00\x2A\x00\x00\x00\x08"
			. "\x00\x05"
			. "\x01\x0F\x00\x02\x00\x00\x00\x04" . "abc\0"
			. "\x00\x00\x00\x00";

		$tiff = TTIFFDocument::fromString($bytes);
		self::assertSame('abc', $tiff->getIfd(0)->getTagValue(271));
		self::assertCount(1, $tiff->getIfd(0)->getTags());
		self::assertSame(['IFD at 8 declares 5 entries beyond the data'], $tiff->getWarnings());
	}

	public function testParseSkipsAnUnknownDataType()
	{
		$bytes = "MM\x00\x2A\x00\x00\x00\x08"
			. "\x00\x02"
			. "\x01\x0F\x00\x63\x00\x00\x00\x04\x00\x00\x00\x00"    // tag 271, data type 99
			. "\x01\x10\x00\x02\x00\x00\x00\x04" . "def\0"
			. "\x00\x00\x00\x00";

		$tiff = TTIFFDocument::fromString($bytes);
		self::assertNull($tiff->getIfd(0)->getTag(271));
		self::assertSame('def', $tiff->getIfd(0)->getTagValue(272));
		self::assertSame(['tag 271 has unknown data type 99'], $tiff->getWarnings());
	}

	public function testMismatchedOffsetAndCountTagsAreNotCaptured()
	{
		$tiff = new TTIFFDocument();
		$ifd = new TTIFFIfd();
		$ifd->setTagValues(256, TTIFFDataType::ULong, [4]);
		$ifd->setTagValues(273, TTIFFDataType::ULong, [8, 8]);   // two strip offsets
		$ifd->setTagValues(279, TTIFFDataType::ULong, [4]);      // but one byte count
		$tiff->addIfd($ifd);

		$reparsed = TTIFFDocument::fromString($tiff->toBinary());
		self::assertNull($reparsed->getIfd(0)->getTag(273)->getExternalData());
		self::assertSame(['tag 273 has 2 offsets but 1 byte counts'], $reparsed->getWarnings());
	}

	public function testScannedMismatchedOffsetAndCountTagsAreNotDeferred()
	{
		$tiff = new TTIFFDocument();
		$ifd = new TTIFFIfd();
		$ifd->setTagValues(256, TTIFFDataType::ULong, [4]);
		$ifd->setTagValues(273, TTIFFDataType::ULong, [8, 8]);   // two strip offsets
		$ifd->setTagValues(279, TTIFFDataType::ULong, [4]);      // but one byte count
		$tiff->addIfd($ifd);

		$scanned = TTIFFDocument::scanStream(TStream::fromString($tiff->toBinary()), null, 16777216, true);
		self::assertNull($scanned->getIfd(0)->getTag(273)->getExternalData());
		self::assertSame(['tag 273 has 2 offsets but 1 byte counts'], $scanned->getWarnings());
	}

	public function testBytesNoFieldOwnsAreFoundAndPaddingIsNot()
	{
		// Between the directories, the values and the blocks, and after the last of them,
		// a file has room for anything: what a vendor's own pointer leads to, or what an
		// editor left when it removed a field by unlinking it.
		$build = static function (string $gap, string $tail = ''): string {
			$at = 8 + strlen($gap);
			return 'II*' . "\0" . pack('V', $at) . $gap
				. pack('v', 1) . pack('vvVV', 270, 2, 8, $at + 18) . pack('V', 0) . "caption\0" . $tail;
		};
		self::assertSame([], TTIFFDocument::fromString($build(''))->getUnownedRanges());
		self::assertSame([], TTIFFDocument::fromString($build("\0\0\0\0", "\0\0"))->getUnownedRanges(), 'zeros are padding');
		self::assertSame([[8, 4]], TTIFFDocument::fromString($build('GAP!'))->getUnownedRanges());
		self::assertSame([[38, 4]], TTIFFDocument::fromString($build("\0\0\0\0", 'TAIL'))->getUnownedRanges());

		$document = TTIFFDocument::fromString($build('GAP!', 'TAIL'));
		self::assertSame([[8, 4], [38, 4]], $document->getUnownedRanges());
		self::assertFalse($document->getDropsUnowned());
		self::assertStringNotContainsString('GAP!', $document->toBinary(), 'a fresh layout does not carry them');
		self::assertSame(2, $document->dropUnowned());
		self::assertSame([], $document->getUnownedRanges());
		self::assertTrue($document->getDropsUnowned());
		self::assertSame(0, $document->dropUnowned());
		self::assertTrue($document->getDropsUnowned(), 'said once, it stays said');

		// A document that was built holds none, and has none to let go.
		$built = new TTIFFDocument();
		self::assertSame([], $built->getUnownedRanges());
		self::assertSame(0, $built->dropUnowned());
		self::assertFalse($built->getDropsUnowned());
		self::assertSame([], TTIFFDocument::fromString($built->toBinary())->getUnownedRanges());
	}

	public function testByteCountsTagIsRetypedForExternalData()
	{
		// A byte-counts tag of an inapplicable type is retyped to ULong on compose.
		$strip = str_repeat("\xC3", 40);
		$tiff = new TTIFFDocument();
		$ifd = new TTIFFIfd();
		$offsets = $ifd->setTagValues(273, TTIFFDataType::ULong, [0]);
		$ifd->setTagValues(279, TTIFFDataType::Ascii, "40\0");
		$offsets->setExternalData([$strip]);
		$tiff->addIfd($ifd);

		$reparsed = TTIFFDocument::fromString($tiff->toBinary());
		$counts = $reparsed->getIfd(0)->getTag(279);
		self::assertSame(TTIFFDataType::ULong, $counts->getType());
		self::assertSame([40], $counts->getValues());
		self::assertSame([$strip], $reparsed->getIfd(0)->getTag(273)->getExternalData());
	}

	public function testTagConvenienceAccessors()
	{
		$tag = new TTIFFTag(305, TTIFFDataType::Ascii, "Prado\0");
		self::assertSame('Prado', $tag->getValue());
		self::assertSame(6, $tag->getCount());

		$multi = new TTIFFTag(532, TTIFFDataType::ULong, [1, 2, 3]);
		self::assertSame([1, 2, 3], $multi->getValue());
		self::assertNull($multi->getRational());

		$ifd = new TTIFFIfd();
		$ifd->setTag($tag);
		self::assertTrue($ifd->hasTag(305));
		self::assertSame('Prado', $ifd->getTagValue(305));
		self::assertSame($tag, $ifd->removeTag(305));
		self::assertFalse($ifd->hasTag(305));
		self::assertNull($ifd->getTagValue(305));
	}

	/**
	 * Builds a little-endian TIFF of one directory whose fields read their values from one
	 * area, wherever in it each begins.
	 * @param array<int, array{0: int, 1: int}> $fields By tag id: where in the area the
	 *   bytes of the field begin, and how many they are.
	 * @param string $area The area.
	 * @param string $after What follows the area.
	 */
	private function sharingTiff(array $fields, string $area, string $after = ''): string
	{
		$base = 8 + 2 + 12 * count($fields) + 4;
		$table = '';
		foreach ($fields as $id => [$at, $length]) {
			$table .= pack('vvVV', $id, TTIFFDataType::Undefined, $length, $base + $at);
		}
		return 'II' . pack('vV', 42, 8) . pack('v', count($fields)) . $table . pack('V', 0) . $area . $after;
	}

	public function testValuesThatWereReadFromTheSameBytesAreWrittenAsOneCopy()
	{
		// Fields may name the same bytes, or bytes that overlap.  Each written out, a block
		// that was read came to more than the segment it has to fit in, and a file that
		// could be read could not be written back after any change to it.
		$area = str_repeat('0123456789', 5);
		$bytes = $this->sharingTiff([0x9000 => [0, 40], 0x9001 => [0, 40], 0x9002 => [30, 20], 0x9003 => [10, 5]], $area);
		$doc = TTIFFDocument::fromString($bytes);
		$written = $doc->toBinary();
		self::assertSame(strlen($bytes), strlen($written), 'no longer than it was read');
		self::assertSame(1, substr_count($written, '0123456789012345678901234567890123456789'));
		$again = TTIFFDocument::fromString($written);
		$values = static fn (TTIFFDocument $read): array => array_map(static fn ($tag): string => $tag->getBytes(), $read->getIfd(0)->getTags());
		self::assertSame($values($doc), $values($again));
		self::assertSame(substr($area, 30, 20), $again->getIfd(0)->getTag(0x9002)->getBytes());
		self::assertSame($written, $again->toBinary(), 'and the same again');

		// A value that has been changed is no longer the bytes it shared, and has its own.
		$doc->getIfd(0)->getTag(0x9001)->setValues(str_repeat('x', 40));
		$again = TTIFFDocument::fromString($doc->toBinary());
		self::assertSame(str_repeat('x', 40), $again->getIfd(0)->getTag(0x9001)->getBytes());
		self::assertSame(substr($area, 0, 40), $again->getIfd(0)->getTag(0x9000)->getBytes());
		self::assertSame(substr($area, 30, 20), $again->getIfd(0)->getTag(0x9002)->getBytes());

		// Where the first of a run is the one that changed, the ones that overlapped it
		// and each other are left with no run, and each is written for itself.
		$doc = TTIFFDocument::fromString($this->sharingTiff([0x9000 => [0, 40], 0x9001 => [30, 20], 0x9002 => [45, 5]], $area));
		$doc->getIfd(0)->getTag(0x9000)->setValues(str_repeat('y', 40));
		$again = TTIFFDocument::fromString($doc->toBinary());
		self::assertSame(
			[0x9000 => str_repeat('y', 40), 0x9001 => substr($area, 30, 20), 0x9002 => substr($area, 45, 5)],
			$values($again),
		);
	}

	public function testAFieldThatGoesTakesItsBytesOutOfAnAreaItShared()
	{
		// What is written of a shared area is what the fields that stay hold of it, and no
		// more: the bytes only a removed field read are not carried along with the others.
		$area = 'AAAAAAAAAA' . 'gone-gone-gone-gone-' . 'BBBBBBBBBBCCCCCCCCCC';
		$doc = TTIFFDocument::fromString($this->sharingTiff([0x9000 => [0, 50], 0x9001 => [0, 10], 0x9002 => [30, 20], 0x9003 => [35, 10]], $area));
		$doc->getIfd(0)->removeTag(0x9000);
		$written = $doc->toBinary();
		self::assertStringNotContainsString('gone', $written);
		self::assertSame(1, substr_count($written, 'BBBBBCCCCC'), 'the two that still overlap are one copy');
		self::assertSame(
			[0x9001 => 'AAAAAAAAAA', 0x9002 => 'BBBBBBBBBBCCCCCCCCCC', 0x9003 => 'BBBBBCCCCC'],
			array_map(static fn ($tag): string => $tag->getBytes(), TTIFFDocument::fromString($written)->getIfd(0)->getTags()),
		);
	}

	public function testADocumentThatSharesItsValuesIsWrittenNoShorterThanItsOwnReaderAllows()
	{
		// Each field that reads a value claims all of it, and a document may claim twice
		// its length: one that came within that by what it held beside its values is
		// written with zeros where that was, so that what is written can be read again.
		$area = str_repeat('abcdefghij', 100);
		$bytes = $this->sharingTiff([0x9000 => [0, 1000], 0x9001 => [0, 1000], 0x9002 => [0, 1000]], $area, str_repeat("\0", 500));
		$doc = TTIFFDocument::fromString($bytes);
		$written = $doc->toBinary();
		self::assertSame(1500, strlen($written));
		self::assertLessThanOrEqual(strlen($bytes), strlen($written));
		self::assertSame(1, substr_count($written, $area));
		self::assertSame($doc->getComposedLength(), strlen($written));
		$again = TTIFFDocument::fromString($written);
		self::assertSame($area, $again->getIfd(0)->getTag(0x9002)->getBytes());
		$target = fopen('php://memory', 'w+b');
		self::assertSame(1500, $again->streamTo($target));
		rewind($target);
		self::assertSame($written, stream_get_contents($target));
	}
}

/**
 * A document that fills the gap ahead of a pinned value seven bytes at a time, so that a
 * gap of a few hundred bytes is written the way one of gigabytes is.
 */
class TSmallGapDocument extends TTIFFDocument
{
	protected const GapPiece = 7;
}
