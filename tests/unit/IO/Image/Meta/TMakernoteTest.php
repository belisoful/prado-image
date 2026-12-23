<?php

use Prado\IO\Image\TImageFile;
use Prado\IO\Image\Meta\Makernote\TCanonMakernote;
use Prado\IO\Image\Meta\Makernote\TKonicaMinoltaMakernote;
use Prado\IO\Image\Meta\Makernote\TMakernote;
use Prado\IO\Image\Meta\Makernote\TMakernoteTags;
use Prado\IO\Image\Meta\TEXIF;
use Prado\IO\Image\TIFF\TTIFFDataType;
use Prado\IO\Image\TIFF\TTIFFDocument;
use Prado\IO\Image\TIFF\TTIFFIfd;

class TMakernoteTest extends PHPUnit\Framework\TestCase
{
	/**
	 * Packs an IFD: entries as [tag, type, count, valueFieldBytes(4)], big/little endian.
	 * @param array $entries
	 * @param bool $bigEndian
	 * @param bool $nextPointer
	 */
	private function packIfd(array $entries, bool $bigEndian, bool $nextPointer = true): string
	{
		$n = $bigEndian ? 'n' : 'v';
		$out = pack($n, count($entries));
		foreach ($entries as [$tag, $type, $count, $field]) {
			$out .= pack($n, $tag) . pack($n, $type) . pack($bigEndian ? 'N' : 'V', $count) . str_pad($field, 4, "\0");
		}
		return $nextPointer ? $out . "\0\0\0\0" : $out;
	}

	/**
	 * Builds an EXIF whose makernote (with absolute in-TIFF offsets) survives via the
	 * two-pass pin: compose with a placeholder, find the note's offset, rebuild the note
	 * against that offset, recompose pinned.
	 * @param string $make
	 * @param callable $noteBuilder
	 */
	private function exifWithNote(string $make, callable $noteBuilder): TEXIF
	{
		$exif = new TEXIF();
		$exif->setValueByName('Make', $make);
		$placeholder = $noteBuilder(0);
		$exif->getExifIfd(true)->setTagValues(TEXIF::MakerNoteTag, TTIFFDataType::Undefined, $placeholder);

		$first = TEXIF::fromSegment($exif->toBinary());
		$offset = $first->getExifIfd()->getTag(TEXIF::MakerNoteTag)->getOffset();
		$note = $noteBuilder($offset);
		self::assertSame(strlen($placeholder), strlen($note), 'note builder must be length-stable');
		$first->getExifIfd()->getTag(TEXIF::MakerNoteTag)->setValues($note);

		return TEXIF::fromSegment($first->toBinary());
	}

	public function testCanonSettingsDecode()
	{
		$exif = $this->exifWithNote('Canon', function (int $base) {
			// Camera Settings 1: size word + 5 shorts (macro=1, timer=30, quality=3, flash=4)
			$settings = [12, 1, 30, 3, 4, 0];
			$dataPos = $base + 2 + 12 + 4;   // count + one entry + next pointer
			$ifd = $this->packIfd(
				[[TCanonMakernote::CameraSettings1Tag, TTIFFDataType::UShort, count($settings), pack('N', $dataPos)]],
				true,
			);
			return $ifd . pack('n*', ...$settings);
		});

		$note = $exif->getMakernote();
		self::assertInstanceOf(TCanonMakernote::class, $note);
		self::assertSame('Canon', $note->getMaker());
		self::assertTrue($note->getIsDecoded());
		$settings = $note->getCameraSettings();
		self::assertSame('Macro', $settings['Macro Mode']);
		self::assertSame('3 seconds', $settings['Self Timer Length']);
		self::assertSame('Fine', $settings['Quality']);
		self::assertSame('Slow Synchro', $settings['Flash Mode']);
	}

	public function testANoteWithMoreFieldsThanTheCeilingAllowsReadsAsNotDecoded()
	{
		// A maker note is metadata inside metadata.  One over the part ceiling raised the
		// exception a file is refused with, from getMakernote() and from everything that
		// asks for it, where metadata that cannot be read is to read as absent.
		$exif = $this->exifWithNote('Canon', fn (int $base) => $this->packIfd(
			array_map(static fn (int $i): array => [0x7000 + $i, TTIFFDataType::UShort, 1, pack('n', $i)], range(0, 11)),
			true,
		));
		$bytes = $exif->toBinary();
		self::assertCount(12, $exif->getMakernote()->getIfd()->getTags());

		TImageFile::setMaxParts(4);
		try {
			$note = $exif->getMakernote();
			self::assertInstanceOf(TCanonMakernote::class, $note);
			self::assertFalse($note->getIsDecoded());
			self::assertNull($note->getIfd());
			self::assertSame([], $note->getValues());
			self::assertCount(1, $note->getWarnings());
			self::assertStringContainsString('was not read: The data holds more than', $note->getWarnings()[0]);
			// The block that holds it is none the worse.
			self::assertSame($bytes, $exif->toBinary());
		} finally {
			TImageFile::setMaxParts(null);
		}
		self::assertTrue($exif->getMakernote()->getIsDecoded());
	}

	/**
	 * Builds a big-endian TIFF with a Ricoh maker note of two directories -- the note's
	 * own, and the camera information it points at -- where the first directory of the
	 * file, the note's and the camera information's hold one, one and two fields of forty
	 * rationals, all of them the same forty.
	 * @param bool $relative Whether the offsets of the note are measured from its own
	 *   start: how a note handed over alone is read.  Otherwise they are measured from the
	 *   start of the file, as a Ricoh note's are.
	 * @param bool $holdsAll Whether the note holds everything its directories name: what
	 *   is read of a note where the bytes around it are not held.  Default as $relative.
	 * @return array{0: string, 1: string} The file, and the note with everything it names.
	 */
	private function ricohFile(bool $relative, ?bool $holdsAll = null): array
	{
		$holdsAll ??= $relative;
		$count = 32;
		$makeAt = 8 + 2 + 12 * 3 + 4;
		$exifAt = $makeAt + 6;
		$noteAt = $exifAt + 2 + 12 + 4;
		$headLength = 8 + 2 + 12 * 2 + 4;
		$blockHead = 20 + 2 + 12 * 2;
		$blockLength = $blockHead + 8 * $count;
		$base = $relative ? 0 : $noteAt;
		$first = pack('n', 3) . pack('nnNN', 271, TTIFFDataType::Ascii, 6, $makeAt) . pack('nnNN', 34665, TTIFFDataType::ULong, 1, $exifAt)
			. pack('nnNN', 50000, TTIFFDataType::URational, $count, $noteAt + $headLength + $blockHead) . pack('N', 0);
		$exif = pack('n', 1) . pack('nnNN', TEXIF::MakerNoteTag, TTIFFDataType::Undefined, $holdsAll ? $headLength + $blockLength : $headLength, $noteAt) . pack('N', 0);
		$note = "RICOH\0\0\0" . pack('n', 2) . pack('nnNN', 1, TTIFFDataType::URational, $count, $base + $headLength + $blockHead)
			. pack('nnNN', 0x2001, TTIFFDataType::Undefined, $blockLength, $base + $headLength) . pack('N', 0);
		$block = "[Ricoh Camera Info]\0" . pack('n', 2) . str_repeat(pack('nnNN', 1, TTIFFDataType::URational, $count, $blockHead), 2);
		$block = substr_replace($block, pack('n', 2), 20 + 2 + 12, 2);   // the second field is tag 2
		$values = implode('', array_map(static fn (int $i): string => pack('NN', $i, 3), range(1, $count)));
		return ["MM\0*" . pack('N', 8) . $first . "RICOH\0" . $exif . $note . $block . $values, $note . $block . $values];
	}

	public function testTheDirectoriesOfANoteAreCountedWithTheBlockTheNoteLiesIn()
	{
		// Each directory of a note was read by a document of its own, which began its own
		// counts: three directories of rationals, in the file, in the note and under the
		// note, each held to the whole of the allowance, and a file of 144 KB ended a
		// process allowed 32 MB.  They are counted as one now, in the order they are read:
		// the file's eleven parts, then the note's seven, then the twelve under it.
		$blocks = [
			'read whole' => TEXIF::fromTiffString($this->ricohFile(false)[0]),
			'scanned' => TEXIF::scanStream(TestIOHelper::dataResource($this->ricohFile(false, true)[0])),
		];
		$found = [];
		$warnings = [];
		$all = [];
		try {
			foreach ($blocks as $how => $exif) {
				foreach ([12, 20, 30] as $ceiling) {
					TImageFile::setMaxParts($ceiling);
					$note = $exif->getMakernote();
					$found["$how, $ceiling"] = [$note->getMaker(), $note->getIsDecoded(), count($note->getSubIfds()), count($note->getWarnings())];
					$warnings["$how, $ceiling"] = implode("\n", $note->getWarnings());
				}
			}
		} finally {
			TImageFile::setMaxParts(null);
		}
		$expected = [12 => ['Ricoh', false, 0, 1], 20 => ['Ricoh', true, 0, 1], 30 => ['Ricoh', true, 1, 0]];
		foreach (array_keys($blocks) as $how) {
			foreach ($expected as $ceiling => $state) {
				$all["$how, $ceiling"] = $state;
			}
		}
		self::assertSame($all, $found);
		self::assertStringContainsString('was not read: The data holds more than', $warnings['read whole, 12']);
		self::assertStringContainsString('was not read: The data holds more than', $warnings['scanned, 20']);

		// With no ceiling to speak of the note reads as it did, the camera information with it.
		$note = $blocks['read whole']->getMakernote();
		self::assertSame([[1, 3], [2, 3]], array_slice($note->getIfd()->getTag(1)->getValues(), 0, 2));
		self::assertSame([[32, 3]], array_slice($note->getSubIfds()['RicohSubIFD']->getTag(2)->getValues(), 31));
		self::assertSame([], $note->getWarnings());
	}

	public function testANoteReadOnItsOwnHasOneAllowanceForItsDirectories()
	{
		// Handed over with no document it was read with, the note's directories are still
		// counted with one another: seven parts, and twelve more under them.
		$bytes = $this->ricohFile(true)[1];
		$found = [];
		try {
			foreach ([12, 20] as $ceiling) {
				TImageFile::setMaxParts($ceiling);
				$note = TMakernote::fromNote($bytes, 'RICOH');
				$found[$ceiling] = [$note->getIsDecoded(), count($note->getSubIfds()), count($note->getWarnings())];
			}
		} finally {
			TImageFile::setMaxParts(null);
		}
		self::assertSame([12 => [true, 0, 1], 20 => [true, 1, 0]], $found);
	}

	public function testAnEmbeddedTiffIsCountedWithTheBlockItsNoteLiesIn()
	{
		// Nikon's third form is a TIFF structure of its own, parsed whole: twelve fields
		// and their directory, beside the five parts of the block the note lies in.
		$exif = $this->exifWithNote('NIKON CORPORATION', function (int $base) {
			$inner = new TTIFFDocument();
			$inner->setIsBigEndian(false);
			$ifd = new TTIFFIfd();
			foreach (range(1, 12) as $id) {
				$ifd->setTagValues($id, TTIFFDataType::UShort, [$id]);
			}
			$inner->addIfd($ifd);
			return "Nikon\x00\x02\x10\x00\x00" . $inner->toBinary();
		});
		$found = [];
		try {
			foreach ([14, 20] as $ceiling) {
				TImageFile::setMaxParts($ceiling);
				$note = $exif->getMakernote();
				$found[$ceiling] = [$note->getVariant(), $note->getIsDecoded(), implode("\n", $note->getWarnings())];
			}
		} finally {
			TImageFile::setMaxParts(null);
		}
		self::assertSame(['Nikon Type 3', true, ''], $found[20]);
		self::assertSame(['Nikon Type 3', false], array_slice($found[14], 0, 2));
		self::assertStringContainsString('embedded TIFF header did not parse: The data holds more than', $found[14][2]);
	}

	public function testSonyInlineNote()
	{
		$exif = $this->exifWithNote('Sony', function (int $base) {
			// Signature + IFD at 12 with one inline short, no next-IFD pointer.
			return "SONY DSC \x00\x00\x00" . $this->packIfd(
				[[0x9001, TTIFFDataType::UShort, 1, pack('n', 7)]],
				true,
				false,
			);
		});
		$note = $exif->getMakernote();
		self::assertNotNull($note);
		self::assertSame('Sony', $note->getMaker());
		self::assertSame(7, $note->getIfd()->getTagValue(0x9001));
	}

	public function testFujifilmRelativeOffsetsAndNikonFallback()
	{
		// A Fujifilm-signed note on a Nikon body (Coolpix 775): II, note-relative offsets.
		$exif = $this->exifWithNote('NIKON', function (int $base) {
			$version = "0130";
			$ifd = $this->packIfd(
				[[0x0000, TTIFFDataType::Undefined, 4, $version]],
				false,
			);
			return 'FUJIFILM' . pack('V', 12) . $ifd;
		});
		$note = $exif->getMakernote();
		self::assertNotNull($note);
		self::assertSame('Fujifilm', $note->getMaker());
		self::assertSame('0130', $note->getIfd()->getTag(0x0000)->getValues());
	}

	public function testNikonType3EmbeddedTiff()
	{
		$exif = $this->exifWithNote('NIKON CORPORATION', function (int $base) {
			$inner = new TTIFFDocument();
			$inner->setIsBigEndian(false);
			$ifd = new TTIFFIfd();
			$ifd->setTagValues(0x0001, TTIFFDataType::Undefined, "0210");
			$ifd->setTagValues(0x0002, TTIFFDataType::UShort, [0, 400]);   // ISO
			$inner->addIfd($ifd);
			return "Nikon\x00\x02\x10\x00\x00" . $inner->toBinary();
		});
		$note = $exif->getMakernote();
		self::assertNotNull($note);
		self::assertSame('Nikon Type 3', $note->getVariant());
		self::assertSame([0, 400], $note->getIfd()->getTag(0x0002)->getValues());
		self::assertArrayHasKey('ISO Speed Used', $note->getValues());
	}

	public function testACopyOfANoteHoldsItsOwnFields()
	{
		$note = TMakernote::fromNote("SONY DSC \x00\x00\x00" . $this->packIfd([[0x9001, TTIFFDataType::UShort, 1, pack('n', 7)]], true, false), 'Sony', '', 0, true);
		$copy = clone $note;
		$copy->getIfd()->setTagValues(0x9001, TTIFFDataType::UShort, [8]);
		self::assertSame([7, 8], [$note->getIfd()->getTagValue(0x9001), $copy->getIfd()->getTagValue(0x9001)]);
		// One that is plain text holds none.
		self::assertNull((clone TMakernote::fromNote('Rv1.00;Rg1.0;', 'RICOH', '', 0, true))->getIfd());
	}

	public function testANoteIsReadInTheByteOrderOfItsOwnDirectory()
	{
		// The values of a note are numbers in the order its directory was read in, and so
		// is the text of a field: a note's text was decoded with no order at all, where
		// a field of a block is decoded in the block's.
		$sony = fn (bool $bigEndian): string => "SONY DSC \x00\x00\x00" . $this->packIfd([[0x9001, TTIFFDataType::UShort, 1, pack($bigEndian ? 'n' : 'v', 7)]], $bigEndian, false);
		$orders = [];
		foreach ([true, false] as $bigEndian) {
			$note = TMakernote::fromNote($sony($bigEndian), 'Sony', '', 0, $bigEndian);
			$orders[] = [$note->getIsBigEndian(), $note->getIfd()->getTagValue(0x9001)];
		}
		// A Nikon note embeds a TIFF structure of its own order, and Fujifilm's is always little-endian.
		$inner = new TTIFFDocument();
		$inner->setIsBigEndian(false);
		$ifd = new TTIFFIfd();
		$ifd->setTagValues(0x0002, TTIFFDataType::UShort, [0, 400]);
		$inner->addIfd($ifd);
		$orders[] = TMakernote::fromNote("Nikon\x00\x02\x10\x00\x00" . $inner->toBinary(), 'NIKON CORPORATION', '', 0, true)->getIsBigEndian();
		$orders[] = TMakernote::fromNote('FUJIFILM' . pack('V', 12) . $this->packIfd([[0x0000, TTIFFDataType::Undefined, 4, '0130']], false), 'FUJIFILM', '', 0, true)->getIsBigEndian();
		// A note that is no directory has no order, and neither has a Nikon structure
		// that holds none.
		$orders[] = TMakernote::fromNote('Rv1.00;Rg1.0;', 'RICOH DC-3Z')->getIsBigEndian();
		$orders[] = TMakernote::fromNote("Nikon\x00\x02\x10\x00\x00MM\x00\x2A\x00\x00\x00\x00", 'NIKON CORPORATION', '', 0, false)->getIsBigEndian();
		self::assertSame([[true, 7], [false, 7], false, false, null, null], $orders);
	}

	public function testRicohTextNote()
	{
		$note = TMakernote::fromNote('Rv1.00;Rg1.0;', 'RICOH DC-3Z');
		self::assertNotNull($note);
		self::assertSame('Ricoh', $note->getMaker());
		self::assertTrue($note->getIsDecoded());
		self::assertSame('Rv1.00;Rg1.0;', $note->getText());
		self::assertNull($note->getIfd());
	}

	public function testMinoltaUndecodableRecognized()
	{
		$note = TMakernote::fromNote("MLY0123456789", 'Minolta DiMAGE');
		self::assertNotNull($note);
		self::assertSame('Konica Minolta', $note->getMaker());
		self::assertInstanceOf(TKonicaMinoltaMakernote::class, $note);
		self::assertFalse($note->getIsDecoded());
	}

	public function testMinoltaCameraSettingsDecode()
	{
		$exif = $this->exifWithNote('MINOLTA CO.,LTD', function (int $base) {
			$settings = array_fill(0, 8, 0);
			$settings[2] = 1;   // Exposure Mode: A
			$settings[4] = 3;   // White Balance: Tungsten
			$dataPos = $base + 2 + 12 + 4;
			$ifd = $this->packIfd(
				[[TKonicaMinoltaMakernote::CameraSettingsTag, TTIFFDataType::ULong, count($settings), pack('N', $dataPos)]],
				true,
			);
			return $ifd . pack('N*', ...$settings);
		});
		$note = $exif->getMakernote();
		self::assertInstanceOf(TKonicaMinoltaMakernote::class, $note);
		$settings = $note->getCameraSettings();
		self::assertSame('A', $settings['Exposure Mode']);
		self::assertSame('Tungsten', $settings['White Balance']);
	}

	public function testMinoltaCameraSettingsAreReadNoFurtherThanTheirTable()
	{
		// A block of settings stored as bytes was unpacked whole, a number of eighty bytes
		// and more for each of its words: a TIFF of 2.4 MB ended a process allowed 32 MB.
		// Only the words the table names are read.
		$words = array_fill(0, 52, 0);
		$words[2] = 1;   // Exposure Mode: A
		$words[4] = 3;   // White Balance: Tungsten
		$block = pack('N*', ...$words) . str_repeat("\xFF", 1 << 20);
		$noteAt = 8 + (2 + 12 * 2 + 4) + 8 + (2 + 12 + 4);
		$note = pack('n', 1) . pack('nnNN', TKonicaMinoltaMakernote::CameraSettingsTag, TTIFFDataType::Undefined, strlen($block), $noteAt + 2 + 12 + 4) . pack('N', 0) . $block;
		$tiff = "MM\0*" . pack('N', 8) . pack('n', 2) . pack('nnNN', 271, 2, 8, 8 + 2 + 12 * 2 + 4) . pack('nnNN', 34665, 4, 1, 8 + 2 + 12 * 2 + 4 + 8) . pack('N', 0)
			. "MINOLTA\0" . pack('n', 1) . pack('nnNN', TEXIF::MakerNoteTag, TTIFFDataType::Undefined, strlen($note), $noteAt) . pack('N', 0) . $note;
		$note = TEXIF::fromTiffString($tiff)->getMakernote();
		self::assertInstanceOf(TKonicaMinoltaMakernote::class, $note);
		$before = memory_get_usage();
		memory_reset_peak_usage();
		$settings = $note->getCameraSettings();
		$grew = memory_get_peak_usage() - $before;
		self::assertSame(['A', 'Tungsten', 47], [$settings['Exposure Mode'], $settings['White Balance'], count($settings)]);
		self::assertLessThan(1 << 18, $grew, 'the block was unpacked past its table');
	}

	public function testCasioThumbnailExtraction()
	{
		$jpeg = "\x00\xD8\xFF\xE0" . str_repeat("\x11", 12);   // corrupt SOI first byte: gets repaired
		$fixed = "\xFF" . substr($jpeg, 1);
		$exif = $this->exifWithNote('CASIO COMPUTER CO.,LTD.', function (int $base) use ($jpeg) {
			$dataPos = $base + 6 + 2 + 12 + 4;
			$ifd = $this->packIfd(
				[[0x2000, TTIFFDataType::Undefined, strlen($jpeg), pack('N', $dataPos)]],
				true,
			);
			return "QVC\x00\x00\x00" . $ifd . $jpeg;
		});
		$note = $exif->getMakernote();
		self::assertNotNull($note);
		self::assertSame('Casio Type 2', $note->getVariant());
		self::assertSame($fixed, $note->getThumbnail());
	}

	public function testCasioThumbnailStoredAsByteValues()
	{
		// The same preview written with the byte type rather than as opaque bytes: the
		// values arrive as an integer array and still assemble into the JPEG.
		$jpeg = "\xFF\xD8\xFF\xE0" . str_repeat("\x22", 12);
		$dataPos = 6 + 2 + 12 + 4;   // header + count + one entry + next pointer
		$ifd = $this->packIfd(
			[[0x0004, TTIFFDataType::UByte, strlen($jpeg), pack('N', $dataPos)]],
			true,
		);
		$note = "QVC\x00\x00\x00" . $ifd . $jpeg;

		$parsed = TMakernote::fromNote($note, 'CASIO COMPUTER CO.,LTD.', $note, 0, true);
		self::assertSame('Casio Type 2', $parsed->getVariant());
		self::assertIsArray($parsed->getIfd()->getTag(0x0004)->getValues());
		self::assertSame($jpeg, $parsed->getThumbnail());
	}

	public function testUnrecognizedMakeReturnsNull()
	{
		self::assertNull(TMakernote::fromNote('whatever bytes', 'Unknown Camera Co'));
	}

	public function testFromExifWithoutAMakernote()
	{
		// No EXIF sub-IFD at all, and an EXIF sub-IFD without the makernote tag.
		self::assertNull(TMakernote::fromExif(new TEXIF()));

		$exif = new TEXIF();
		$exif->getExifIfd(true)->setTagValues(34855, TTIFFDataType::UShort, [200]);
		self::assertNull(TMakernote::fromExif($exif));
	}

	public function testNikonType3WithABrokenEmbeddedTiff()
	{
		// The Nikon Type 3 signature promises a TIFF header that is not there: the note
		// stays recognized and reports the failure instead of throwing.
		$note = TMakernote::fromNote("Nikon\x00\x02\x10\x00\x00" . 'GARBAGE-NOT-A-TIFF', 'NIKON CORPORATION');
		self::assertNotNull($note);
		self::assertSame('Nikon Type 3', $note->getVariant());
		self::assertFalse($note->getIsDecoded());
		self::assertNull($note->getIfd());
		self::assertCount(1, $note->getWarnings());
		self::assertStringContainsString('embedded TIFF header did not parse', $note->getWarnings()[0]);
	}

	public function testUndecodedNoteHasNoValuesOrThumbnail()
	{
		// The Ricoh plain-text form has no IFD, so neither the tag map nor the
		// thumbnail lookup has anything to work with.
		$text = TMakernote::fromNote('Rv1.00;Rg1.0;', 'RICOH DC-3Z');
		self::assertSame([], $text->getValues());
		self::assertNull($text->getThumbnail());

		// A decoded maker that defines no thumbnail tags at all reports none either.
		$ifd = $this->packIfd([[0x0001, TTIFFDataType::UShort, 1, pack('n', 2)]], true, false);
		$panasonic = TMakernote::fromNote("Panasonic\x00\x00\x00" . $ifd, 'Panasonic DMC');
		self::assertNotNull($panasonic->getIfd());
		self::assertNull($panasonic->getThumbnail());
	}

	public function testThumbnailTagTooShortToBeAJpeg()
	{
		// Casio carries its preview in tag 0x0004 or 0x2000: a two-byte value is not a
		// JPEG and no repair is attempted on it.
		$note = "QVC\x00\x00\x00" . $this->packIfd(
			[[0x0004, TTIFFDataType::Undefined, 2, "\x01\x02"]],
			true,
		);
		$parsed = TMakernote::fromNote($note, 'CASIO COMPUTER CO.,LTD.', $note, 0, true);
		self::assertSame('Casio Type 2', $parsed->getVariant());
		self::assertSame("\x01\x02", $parsed->getIfd()->getTag(0x0004)->getValues());
		self::assertNull($parsed->getThumbnail());
	}

	public function testThumbnailTagHoldingSomethingOtherThanAJpeg()
	{
		// Casio's first preview tag holds four bytes that are no JPEG and cannot be
		// repaired into one, so the search moves on to the second tag.
		$jpeg = "\xFF\xD8\xFF\xE1" . str_repeat("\x33", 12);
		$notJpeg = "\x89PNG";
		$entries = 2;
		$dataPos = 6 + 2 + $entries * 12 + 4;
		$ifd = $this->packIfd([
			[0x0004, TTIFFDataType::Undefined, strlen($notJpeg), $notJpeg],
			[0x2000, TTIFFDataType::Undefined, strlen($jpeg), pack('N', $dataPos)],
		], true);
		$note = "QVC\x00\x00\x00" . $ifd . $jpeg;

		$parsed = TMakernote::fromNote($note, 'CASIO COMPUTER CO.,LTD.', $note, 0, true);
		self::assertSame($notJpeg, $parsed->getIfd()->getTag(0x0004)->getValues());
		self::assertSame($jpeg, $parsed->getThumbnail());
	}

	public function testTagKnowledge()
	{
		self::assertSame(13, count(TMakernoteTags::Headers));
		self::assertSame(13, count(TMakernoteTags::Definitions));
		self::assertSame('Casio Preview Thumbnail', TMakernoteTags::nameOf('Casio Type 2', 0x2000));
		self::assertNotNull(TMakernoteTags::Definitions['Canon'] ?? null);
		self::assertSame(['Nikon Type 3', 2], TMakernoteTags::findByName('ISO Speed Used', 'Nikon Type 3'));
		// The makernote knowledge base still resolves the base EXIF groups' API shape.
		self::assertNull(TMakernoteTags::findByName('NoSuchTag'));
	}
}
