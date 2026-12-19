<?php

use Prado\Exceptions\TInvalidDataTypeException;
use Prado\IO\Image\Meta\TEXIF;
use Prado\IO\Image\Meta\TEXIFTags;
use Prado\IO\Image\Meta\TIPTC;
use Prado\IO\Image\Meta\TIPTCTags;
use Prado\IO\Image\TIFF\TTIFFDataType;
use Prado\IO\Image\TIFF\TTIFFDocument;
use Prado\IO\Image\TIFF\TTIFFIfd;
use Prado\IO\Image\TJPEG;
use Prado\IO\Image\TTIFF;
use Prado\IO\TStream;

class TEXIFTest extends PHPUnit\Framework\TestCase
{
	private function sampleExif(): TEXIF
	{
		$exif = new TEXIF();
		$exif->setValueByName('Make', 'PradoCam');
		$exif->setValueByName('Model', 'PC-2000');
		$exif->getExifIfd(true)->setTagValues(33434, TTIFFDataType::URational, [[1, 125]]);
		$exif->getExifIfd(true)->setTagValues(34855, TTIFFDataType::UShort, [400]);
		$exif->getGpsIfd(true)->setTagValues(2, TTIFFDataType::URational, [[34, 1], [3, 1], [3000, 100]]);
		return $exif;
	}

	private function jpegBytes(int $w = 32, int $h = 24): string
	{
		$im = imagecreatetruecolor($w, $h);
		imagefilledrectangle($im, 0, 0, $w - 1, $h - 1, imagecolorallocate($im, 40, 90, 160));
		ob_start();
		imagejpeg($im, null, 85);
		return ob_get_clean();
	}

	public function testStreamToBuffersWhenAnExifSignatureIsPresent()
	{
		// A signature-bearing EXIF (an APP1 payload, not a bare TIFF document) must lead with
		// its signature, so streamTo composes in full and writes the same bytes toBinary would.
		$exif = $this->sampleExif();
		$target = TStream::fromMemory();
		$written = $exif->streamTo($target);
		$target->rewind();
		$out = $target->getContents();
		self::assertSame(strlen($out), $written);
		self::assertSame(bin2hex((string) $exif->toBinary()), bin2hex($out));
	}

	public function testSegmentRoundTrip()
	{
		$payload = $this->sampleExif()->toBinary();
		self::assertStringStartsWith(TEXIF::ExifSignature, $payload);

		$exif = TEXIF::fromSegment($payload);
		self::assertNotFalse($exif);
		self::assertFalse($exif->getIsMeta());
		self::assertSame('PradoCam', $exif->getMake());
		self::assertSame('PC-2000', $exif->getModel());
		self::assertSame([[1, 125]], $exif->getExifIfd()->getTag(33434)->getValues());
		self::assertSame(400, $exif->getValueByName('ISOSpeedRatings') ?? $exif->getExifIfd()->getTagValue(34855));
		self::assertSame([], $exif->getTiff()->getWarnings());
	}

	public function testFromSegmentRejectsOther()
	{
		self::assertFalse(TEXIF::fromSegment('not exif data'));
		self::assertFalse(TEXIF::isExifSegment("II*\x00"));
		self::assertTrue(TEXIF::isExifSegment(TEXIF::ExifSignature . 'x'));
		self::assertTrue(TEXIF::isExifSegment(TEXIF::MetaSignature . 'x'));
	}

	public function testNameAccessAndText()
	{
		$exif = $this->sampleExif();
		self::assertSame('PradoCam', $exif->getValueByName('Make'));
		self::assertSame([[1, 125]], $exif->getTagByName('ExposureTime')->getValues());
		self::assertSame('1/125 seconds', $exif->getTextByName('ExposureTime'));

		$exif->getIfd0()->setTagValues(274, TTIFFDataType::UShort, [1]);
		self::assertStringContainsString('No Rotation', $exif->getTextByName('Orientation'));

		self::assertSame('34° 3\' 30"', $exif->getTextByName('GPSLatitude'));

		self::assertTrue($exif->setValueByName('Artist', 'A. Photographer'));
		self::assertSame('A. Photographer', $exif->getValueByName('Artist'));
		self::assertTrue($exif->setValueByName('Artist', null));
		self::assertNull($exif->getValueByName('Artist'));
		self::assertFalse($exif->setValueByName('NotARealTagName', 1));
	}

	public function testThumbnailRoundTrip()
	{
		$thumb = $this->jpegBytes(16, 12);
		$exif = $this->sampleExif();
		$exif->setThumbnail($thumb);
		$bytes = $exif->toBinary();

		$reparsed = TEXIF::fromSegment($bytes);
		self::assertSame($thumb, $reparsed->getThumbnail());
		self::assertSame(strlen($thumb), $reparsed->getThumbnailIfd()->getTagValue(TEXIF::ThumbnailLengthTag));

		$reparsed->setThumbnail(null);
		$again = TEXIF::fromSegment($reparsed->toBinary());
		self::assertNull($again->getThumbnail());
	}

	public function testEmbeddedIptcRoundTrip()
	{
		$iptc = new TIPTC();
		$iptc[TIPTCTags::ObjectName] = 'Embedded Title';
		$exif = $this->sampleExif();
		$exif->setIPTC($iptc);

		$reparsed = TEXIF::fromSegment($exif->toBinary());
		$reIptc = $reparsed->getIPTC();
		self::assertNotNull($reIptc);
		self::assertSame('Embedded Title', $reIptc[TIPTCTags::ObjectName]);

		$reparsed->setIPTC(null);
		self::assertNull(TEXIF::fromSegment($reparsed->toBinary())->getIPTC());
	}

	public function testIptcIsWrittenAsLongAndReadInAnyType()
	{
		$block = "\x1C\x02\x78\x00\x07caption" . "\x1C\x02\x05\x00\x04name";   // 22 bytes: two short of a whole number of four
		foreach ([false, true] as $bigEndian) {
			$exif = new TEXIF();
			$exif->getTiff()->setIsBigEndian($bigEndian);
			$exif->setIPTC(TIPTC::parse($block));

			// LONG, padded with zeros, and the datasets in their own order of bytes whatever
			// the byte order of the file: they are a stream, not numbers.
			$tag = $exif->getIfd0()->getTag(TEXIF::IptcTag);
			self::assertSame(TTIFFDataType::ULong, $tag->getType());
			self::assertSame(6, $tag->getCount());
			$binary = $exif->toBinary();
			self::assertStringContainsString($block . "\0\0", $binary);

			$reparsed = TEXIF::fromSegment($binary);
			self::assertSame(TTIFFDataType::ULong, $reparsed->getIfd0()->getTag(TEXIF::IptcTag)->getType());
			self::assertSame('caption', $reparsed->getIPTC()[TIPTCTags::CaptionAbstract]);
			self::assertSame('name', $reparsed->getIPTC()[TIPTCTags::ObjectName]);
		}
	}

	public function testSettingTheIptcATagAlreadyHoldsLeavesItsTypeAlone()
	{
		// Other writers use UNDEFINED or BYTE for this tag.  Read and set back unchanged, it
		// stays what it was; only a changed set is rewritten, as LONG.
		$block = "\x1C\x02\x78\x00\x07caption" . "\x1C\x02\x05\x00\x04name";
		$exif = $this->sampleExif();
		$exif->getIfd0()->setTagValues(TEXIF::IptcTag, TTIFFDataType::Undefined, $block);
		$exif = TEXIF::fromSegment($exif->toBinary());

		$iptc = $exif->getIPTC();
		$exif->setIPTC($iptc);
		$tag = $exif->getIfd0()->getTag(TEXIF::IptcTag);
		self::assertSame(TTIFFDataType::Undefined, $tag->getType());
		self::assertSame($block, $tag->getValues());

		$iptc[TIPTCTags::CaptionAbstract] = 'edited!';
		$exif->setIPTC($iptc);
		$tag = $exif->getIfd0()->getTag(TEXIF::IptcTag);
		self::assertSame(TTIFFDataType::ULong, $tag->getType());
		self::assertSame('edited!', TEXIF::fromSegment($exif->toBinary())->getIPTC()[TIPTCTags::CaptionAbstract]);
	}

	public function testTheXmpAndPhotoshopFieldsAreWrittenInTheTypeTheyHave()
	{
		// TIFF and Exif define both fields as BYTE.  A Photoshop block was written back as
		// UNDEFINED after any edit, and a validator reported every such file.
		$irb = "8BIM\x04\x04\x00\x00\x00\x00\x00\x00";
		$xml = '<x:xmpmeta xmlns:x="adobe:ns:meta/"/>';
		$types = [];
		foreach (['new' => null, 'byte' => TTIFFDataType::UByte, 'undefined' => TTIFFDataType::Undefined, 'long' => TTIFFDataType::ULong] as $name => $type) {
			$exif = $this->sampleExif();
			if ($type !== null) {
				$exif->getIfd0()->setTagValues(TEXIF::IrbTag, $type, $type === TTIFFDataType::ULong ? [0] : 'old!');
				$exif->getIfd0()->setTagValues(TEXIF::XmpTag, $type, $type === TTIFFDataType::ULong ? [0] : 'old!');
			}
			$exif->setIrbData($irb);
			$exif->setXmpText($xml);
			$round = TEXIF::fromSegment($exif->toBinary());
			$types[$name] = [$round->getIfd0()->getTag(TEXIF::IrbTag)->getType(), $round->getIfd0()->getTag(TEXIF::XmpTag)->getType(), $round->getIrbData() === $irb && $round->getXmpText() === $xml];
		}
		self::assertSame([
			'new' => [TTIFFDataType::UByte, TTIFFDataType::UByte, true],
			'byte' => [TTIFFDataType::UByte, TTIFFDataType::UByte, true],
			'undefined' => [TTIFFDataType::Undefined, TTIFFDataType::Undefined, true],
			'long' => [TTIFFDataType::UByte, TTIFFDataType::UByte, true],
		], $types);
	}

	public function testEmbeddedXmpRoundTrip()
	{
		$xml = '<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#"/></x:xmpmeta>';
		$exif = $this->sampleExif();
		$exif->setXmpText($xml);
		self::assertSame($xml, TEXIF::fromSegment($exif->toBinary())->getXmpText());
	}

	public function testAPacketInUnitsOfTwoOrFourBytesIsReadWholeFromItsField()
	{
		// The padding after a packet is zero bytes, and so is half of every character of a
		// packet in UTF-16.  Cut at the last byte that is not zero, one that stores the low
		// byte of a unit first lost the end of its last character, and read as absent.
		$xml = '<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">'
			. '<rdf:Description rdf:about="" xmlns:dc="http://purl.org/dc/elements/1.1/" dc:format="image/tiff"/></rdf:RDF></x:xmpmeta>';
		$units = static fn (string $format): string => pack($format . '*', ...array_map('ord', str_split($xml)));
		$packets = [
			'UTF-16, low byte first' => [$units('v'), $units('v')],
			'UTF-16, high byte first' => [$units('n'), $units('n')],
			'UTF-16 after a byte order mark' => ["\xFF\xFE" . $units('v'), "\xFF\xFE" . $units('v')],
			'UTF-32, low byte first' => [$units('V'), $units('V')],
			'UTF-32, high byte first' => [$units('N'), $units('N')],
			'UTF-16 and padding' => [$units('v') . "\0\0\0\0", $units('v')],
			'UTF-16 and an odd number of bytes of padding' => [$units('v') . "\0\0\0", $units('v')],
			'UTF-8 and padding' => [$xml . "\0\0\0", $xml],
			'UTF-16 cut short of its last byte' => [substr($units('v'), 0, -1), substr($units('v'), 0, -1)],
		];
		$expected = [];
		$read = [];
		foreach ($packets as $name => [$stored, $text]) {
			$exif = $this->sampleExif();
			$exif->getIfd0()->setTagValues(TEXIF::XmpTag, TTIFFDataType::UByte, $stored);
			$block = TEXIF::fromSegment($exif->toBinary());
			$tiff = TTIFF::fromString(substr($exif->toBinary(), 6));
			$format = $name === 'UTF-16 cut short of its last byte' ? null : 'image/tiff';
			$expected[$name] = [$text, $format, $text, $format];
			$read[$name] = [
				$block->getXmpText(), $block->getXMP()?->getProperty('http://purl.org/dc/elements/1.1/', 'format'),
				$tiff->getXmpText(), $tiff->getXMP()?->getProperty('http://purl.org/dc/elements/1.1/', 'format'),
			];
		}
		self::assertSame($expected, $read);

		// The packet of a page after the first is given the same way.
		$exif = new TEXIF();
		$exif->getIfd0();
		$page = new TTIFFIfd();
		$exif->getTiff()->addIfd($page);
		$page->setTagValues(TEXIF::XmpTag, TTIFFDataType::UByte, $units('v') . "\0\0");
		self::assertSame($units('v'), $exif->getPageCarriers()[0][1]());
	}

	public function testMakernotePreservedAtOriginalOffset()
	{
		$exif = $this->sampleExif();
		$note = 'MAKER' . str_repeat("\x5A", 40);
		$exif->getExifIfd(true)->setTagValues(TEXIF::MakerNoteTag, TTIFFDataType::Undefined, $note);
		$first = TEXIF::fromSegment($exif->toBinary());
		$originalOffset = $first->getExifIfd()->getTag(TEXIF::MakerNoteTag)->getOffset();
		self::assertNotNull($originalOffset);

		// Edit an unrelated tag and rewrite: the makernote must stay at its offset.
		$first->setValueByName('Artist', 'Somebody With A Longer Name Than Before');
		$rewritten = $first->toBinary();
		self::assertSame($note, substr($rewritten, strlen(TEXIF::ExifSignature) + $originalOffset, strlen($note)));

		$second = TEXIF::fromSegment($rewritten);
		self::assertSame($originalOffset, $second->getExifIfd()->getTag(TEXIF::MakerNoteTag)->getOffset());
		self::assertSame($note, $second->getMakernoteData());
	}

	public function testMetaSegment()
	{
		$exif = new TEXIF();
		$exif->setIsMeta(true);
		$exif->getIfd0()->setTagValues(0xC350, TTIFFDataType::Ascii, "KodakFirmware\0");
		$meta = TEXIF::fromSegment($exif->toBinary());
		self::assertNotFalse($meta);
		self::assertTrue($meta->getIsMeta());
		self::assertSame('KodakFirmware', $meta->getIfd0()->getTagValue(0xC350));
		self::assertStringStartsWith(TEXIF::MetaSignature, $meta->toBinary());
	}

	public function testJpegIntegrationRoundTrip()
	{
		$jpeg = TJPEG::fromString($this->jpegBytes());
		self::assertNull($jpeg->getEXIF());

		$exif = $this->sampleExif();
		$exif->setThumbnail($this->jpegBytes(8, 6));
		$jpeg->setEXIF($exif);
		$xml = '<x:xmpmeta xmlns:x="adobe:ns:meta/"/>';
		$jpeg->setXmpText($xml);

		$reparsed = TJPEG::fromString($jpeg->toBinary());
		self::assertNotNull($reparsed->getEXIF());
		self::assertSame('PradoCam', $reparsed->getEXIF()->getMake());
		self::assertSame('1/125 seconds', $reparsed->getEXIF()->getTextByName('ExposureTime'));
		self::assertNotNull($reparsed->getEXIF()->getThumbnail());
		self::assertSame($xml, $reparsed->getXmpText());
		self::assertSame($reparsed->getWidth(), 32);

		// Dropping the EXIF removes the segment entirely.
		$reparsed->setEXIF(null);
		$reparsed->setXmpText(null);
		$stripped = TJPEG::fromString($reparsed->toBinary());
		self::assertNull($stripped->getEXIF());
		self::assertNull($stripped->getXmpText());
	}

	public function testTiffFileRead()
	{
		$exif = $this->sampleExif();
		$tiffBytes = $exif->getTiff()->toBinary();
		$fromTiff = TEXIF::fromTiffString($tiffBytes);
		self::assertSame('PradoCam', $fromTiff->getMake());
		// A signatureless TIFF source still composes to a valid APP1 payload.
		self::assertStringStartsWith(TEXIF::ExifSignature, $fromTiff->toSegment());
	}

	public function testExifTagsKnowledge()
	{
		self::assertSame('FNumber', TEXIFTags::nameOf(TEXIFTags::EXIF, 33437));
		self::assertSame(['GPS', 2], TEXIFTags::findByName('GPSLatitude'));
		self::assertNull(TEXIFTags::findByName('BogusTag'));
		self::assertNull(TEXIFTags::definition(TEXIFTags::TIFF, 999999));
		self::assertCount(7, TEXIFTags::Definitions);
	}

	/**
	 * Packs an IFD: entries as [tag, type, count, valueFieldBytes(4)], big-endian.
	 * @param array $entries
	 * @param int $next
	 */
	private function packIfd(array $entries, int $next): string
	{
		$out = pack('n', count($entries));
		foreach ($entries as [$tag, $type, $count, $field]) {
			$out .= pack('n', $tag) . pack('n', $type) . pack('N', $count) . str_pad($field, 4, "\0");
		}
		return $out . pack('N', $next);
	}

	public function testScanStreamAcceptsAPhpResource()
	{
		$exif = $this->sampleExif();
		$exif->setThumbnail($this->jpegBytes(8, 6));
		$exif->setSignature('');
		$tiff = $exif->toBinary();

		$resource = fopen('php://memory', 'w+b');
		fwrite($resource, $tiff);
		rewind($resource);
		try {
			$scanned = TEXIF::scanStream($resource);
			self::assertTrue($scanned->getTiff()->getIsScanned());
			self::assertSame('PradoCam', $scanned->getMake());
			self::assertSame('1/125 seconds', $scanned->getTextByName('ExposureTime'));
			self::assertSame($exif->getThumbnail(), $scanned->getThumbnail());
		} finally {
			fclose($resource);
		}
	}

	public function testScanStreamToleratesADanglingThumbnailPointer()
	{
		// IFD1 points its thumbnail far past the end of the file: the scan keeps the
		// metadata it did read and simply has no thumbnail, as the in-memory parse does.
		$ifd1Offset = 8 + 18;         // header + a one-entry IFD0
		$makeOffset = $ifd1Offset + 30;   // + a two-entry IFD1
		$ifd0 = $this->packIfd([[271, TTIFFDataType::Ascii, 9, pack('N', $makeOffset)]], $ifd1Offset);
		$ifd1 = $this->packIfd([
			[TEXIF::ThumbnailOffsetTag, TTIFFDataType::ULong, 1, pack('N', 0x00100000)],
			[TEXIF::ThumbnailLengthTag, TTIFFDataType::ULong, 1, pack('N', 4096)],
		], 0);
		$tiff = "MM\x00\x2A" . pack('N', 8) . $ifd0 . $ifd1 . "PradoCam\0";

		$scanned = TEXIF::scanStream(TStream::fromString($tiff));
		self::assertSame('PradoCam', $scanned->getMake());
		self::assertSame(4096, $scanned->getThumbnailIfd()->getTagValue(TEXIF::ThumbnailLengthTag));
		self::assertNull($scanned->getThumbnail());
	}

	public function testScanStreamToleratesAThumbnailRunningPastTheEnd()
	{
		// The thumbnail pointer is inside the file but its length is not: the seek
		// succeeds and the read hits the end, which the scan tolerates exactly as it
		// tolerates a pointer that never lands in the file at all.
		$ifd1Offset = 8 + 18;              // header + a one-entry IFD0
		$makeOffset = $ifd1Offset + 30;    // + a two-entry IFD1
		$ifd0 = $this->packIfd([[271, TTIFFDataType::Ascii, 9, pack('N', $makeOffset)]], $ifd1Offset);
		$ifd1 = $this->packIfd([
			[TEXIF::ThumbnailOffsetTag, TTIFFDataType::ULong, 1, pack('N', $makeOffset + 4)],
			[TEXIF::ThumbnailLengthTag, TTIFFDataType::ULong, 1, pack('N', 4096)],
		], 0);
		$tiff = "MM\x00\x2A" . pack('N', 8) . $ifd0 . $ifd1 . "PradoCam\0";
		self::assertGreaterThan($makeOffset + 4, strlen($tiff));

		$scanned = TEXIF::scanStream(TStream::fromString($tiff));
		self::assertSame('PradoCam', $scanned->getMake());
		self::assertSame(4096, $scanned->getThumbnailIfd()->getTagValue(TEXIF::ThumbnailLengthTag));
		self::assertNull($scanned->getThumbnail());
	}

	public function testScanStreamRejectsASourceThatIsNoStreamAtAll()
	{
		try {
			TEXIF::scanStream('MM\x00\x2A raw bytes are not a stream');
			self::fail('scanStream() accepted a string source');
		} catch (TInvalidDataTypeException $e) {
			self::assertSame('streamio_source_invalid', $e->getErrorCode());
		}
	}

	public function testIsMetaTurnedBackOffRestoresTheExifSignature()
	{
		$exif = new TEXIF();
		$exif->setIsMeta(true);
		self::assertSame(TEXIF::MetaSignature, $exif->getSignature());

		$exif->setIsMeta(false);
		self::assertFalse($exif->getIsMeta());
		self::assertSame(TEXIF::ExifSignature, $exif->getSignature());
		self::assertStringStartsWith(TEXIF::ExifSignature, $exif->toBinary());
		self::assertFalse(TEXIF::fromSegment($exif->toBinary())->getIsMeta());
	}

	public function testUnparsableEmbeddedCarriersReadAsAbsent()
	{
		// The carrier tags are present but hold bytes none of the parsers accept: the
		// accessors answer null rather than handing back a broken object.
		$exif = new TEXIF();
		self::assertNull($exif->getXMP(), 'no field, no packet');
		$exif->getIfd0()->setTagValues(TEXIF::IptcTag, TTIFFDataType::Undefined, 'not an IIM record at all');
		$exif->getIfd0()->setTagValues(TEXIF::XmpTag, TTIFFDataType::UByte, array_map('ord', str_split('<not-well-formed')));
		$exif->getIfd0()->setTagValues(TEXIF::PimTag, TTIFFDataType::Undefined, 'NotPrintIM entries');

		self::assertNotNull($exif->getIfd0()->getTag(TEXIF::IptcTag));
		self::assertNull($exif->getIPTC());
		self::assertSame('<not-well-formed', $exif->getXmpText());
		self::assertNull($exif->getXMP());
		self::assertSame('NotPrintIM entries', $exif->getPimData());
		self::assertNull($exif->getPIM());
	}

	public function testMakeAndModelAbsentOrNotText()
	{
		$exif = new TEXIF();
		self::assertNull($exif->getMake());
		self::assertNull($exif->getModel());

		// Present but written with a numeric type: still not a make or model string.
		$exif->getIfd0()->setTagValues(271, TTIFFDataType::UShort, [1, 2]);
		$exif->getIfd0()->setTagValues(272, TTIFFDataType::ULong, [3]);
		self::assertNull($exif->getMake());
		self::assertNull($exif->getModel());
	}

	public function testSubIfdPointerWithoutAChildIsNotFabricated()
	{
		// A pointer tag whose target never parsed (a dangling offset) reads as absent
		// rather than yielding an empty sub-IFD.
		$exif = new TEXIF();
		$exif->getIfd0()->setTagValues(TTIFFDocument::ExifIfdTag, TTIFFDataType::ULong, [0]);
		self::assertNotNull($exif->getIfd0()->getTag(TTIFFDocument::ExifIfdTag));
		self::assertNull($exif->getExifIfd());

		// Asking for it created only on request, reusing the existing pointer tag.
		self::assertNotNull($exif->getExifIfd(true));
		self::assertSame($exif->getExifIfd(true), $exif->getIfd0()->getTag(TTIFFDocument::ExifIfdTag)->getSubIfd());
	}

	public function testUnknownAndUnreachableTagNames()
	{
		$exif = $this->sampleExif();
		self::assertNull($exif->getTagByName('NotARealTagName'));
		self::assertNull($exif->getTextByName('NotARealTagName'));
		self::assertNull($exif->getValueByName('NotARealTagName'));

		// A known name whose group has no IFD in an EXIF block (the Kodak APP3 Meta
		// sub-records) resolves but cannot be written.
		self::assertSame('KodakSpecialEffects', TEXIFTags::findByName('DigitalEffectsName')[0]);
		self::assertFalse($exif->setValueByName('DigitalEffectsName', 'Sepia'));
		self::assertNull($exif->getTextByName('DigitalEffectsName'));
	}

	public function testInteroperabilityIfdByName()
	{
		$exif = new TEXIF();
		self::assertNull($exif->getInteropIfd());
		self::assertTrue($exif->setValueByName('InteroperabilityIndex', 'R98'));

		$reparsed = TEXIF::fromSegment($exif->toBinary());
		self::assertNotNull($reparsed->getInteropIfd());
		self::assertSame('R98', $reparsed->getValueByName('InteroperabilityIndex'));
		self::assertSame('R98', $reparsed->getTextByName('InteroperabilityIndex'));
	}

	public function testSetValueByNameArrayForms()
	{
		$exif = new TEXIF();
		// An array of pairs writes rationals; an array of integers writes the whole numbers
		// the field takes, shorts where they fit.
		self::assertTrue($exif->setValueByName('GPSLatitude', [[34, 1], [3, 1], [3000, 100]]));
		self::assertTrue($exif->setValueByName('BitsPerSample', [8, 8, 8]));

		$reparsed = TEXIF::fromSegment($exif->toBinary());
		self::assertSame(TTIFFDataType::URational, $reparsed->getTagByName('GPSLatitude')->getType());
		self::assertSame([[34, 1], [3, 1], [3000, 100]], $reparsed->getTagByName('GPSLatitude')->getValues());
		self::assertSame('34° 3\' 30"', $reparsed->getTextByName('GPSLatitude'));
		self::assertSame(TTIFFDataType::UShort, $reparsed->getTagByName('BitsPerSample')->getType());
		self::assertSame([8, 8, 8], $reparsed->getTagByName('BitsPerSample')->getValues());
	}

	public function testTheCarrierFieldsOfTheOtherPagesAreListedCountedAndRemovedByPlace()
	{
		// Three pages after the first, each with a packet and a record set of its own.
		$exif = new TEXIF();
		$exif->getIfd0()->setTagValues(TEXIF::XmpTag, TTIFFDataType::Undefined, 'first-page');
		foreach (['one', 'two', 'three'] as $name) {
			$page = new TTIFFIfd();
			$exif->getTiff()->addIfd($page);
			$page->setTagValues(TEXIF::XmpTag, TTIFFDataType::UByte, array_map('ord', str_split("xmp-$name\0\0")));
			$page->setTagValues(TEXIF::IptcTag, TTIFFDataType::ULong, [0x61626364]);
		}
		$all = $exif->getPageCarriers();
		self::assertSame(['XMP', 'IPTC', 'XMP', 'IPTC', 'XMP', 'IPTC'], array_column($all, 0));
		self::assertSame('xmp-one', $all[0][1](), 'a packet is given without the padding its field ends in');
		self::assertSame(4, strlen($all[1][1]()));
		self::assertCount(2, $exif->getPageCarriers(2));
		self::assertSame([], $exif->getPageCarriers(0));

		// Counted past the first so many, with nothing listed or read for it.
		self::assertSame([6, 9 + 9 + 11 + 3 * 4], $exif->countPageCarriers());
		self::assertSame([4, 9 + 11 + 2 * 4], $exif->countPageCarriers(2));
		self::assertSame([0, 0], $exif->countPageCarriers(6));

		// Written back in the type the field had, padded to a whole number of its values.
		$all[1][2]('abcdefg');
		self::assertSame(TTIFFDataType::ULong, $exif->getTiff()->getIfd(1)->getTag(TEXIF::IptcTag)->getType());
		self::assertSame(2, $exif->getTiff()->getIfd(1)->getTag(TEXIF::IptcTag)->getCount());
		$all[0][2](null);
		self::assertFalse($exif->getTiff()->getIfd(1)->hasTag(TEXIF::XmpTag));
		$all[2][2]('');
		self::assertFalse($exif->getTiff()->getIfd(2)->hasTag(TEXIF::XmpTag));

		// Removed past the first so many, and the first page is no part of any of it.
		self::assertSame(['IPTC', 'IPTC', 'XMP', 'IPTC'], array_column($exif->getPageCarriers(), 0));
		self::assertSame(2, $exif->removePageCarriers(2));
		self::assertSame(['IPTC', 'IPTC'], array_column($exif->getPageCarriers(), 0));
		self::assertSame(2, $exif->removePageCarriers());
		self::assertSame([], $exif->getPageCarriers());
		self::assertSame(0, $exif->removePageCarriers());
		self::assertSame('first-page', $exif->getIfd0()->getTagValue(TEXIF::XmpTag));
	}

	public function testABareBlockWithAThumbnailStreamsTheBytesItComposes()
	{
		// The thumbnail goes after the structure, on an even offset.  Streaming composed
		// the whole of it first whenever there was one, a lazily read file with it.
		foreach (['odd' => 'abcde', 'even' => 'abcd'] as $which => $text) {
			$exif = $this->sampleExif();
			$exif->getIfd0()->setTagValues(270, TTIFFDataType::Ascii, $text . "\0");
			$exif->setThumbnail("\xFF\xD8THUMBNAIL\xFF\xD9");
			foreach (['', TEXIF::ExifSignature] as $signature) {
				$exif->setSignature($signature);
				$bytes = $exif->toBinary();
				$target = TestIOHelper::memoryResource();
				self::assertSame(strlen($bytes), $exif->streamTo($target), $which);
				rewind($target);
				self::assertSame(bin2hex($bytes), bin2hex((string) stream_get_contents($target)), $which);
				fclose($target);
				$round = $signature === '' ? TEXIF::fromTiffString($bytes) : TEXIF::fromSegment($bytes);
				self::assertSame("\xFF\xD8THUMBNAIL\xFF\xD9", $round->getThumbnail(), $which);
				self::assertSame(strlen($bytes) - strlen($signature), $exif->getThumbnailIfd()->getTagValue(TEXIF::ThumbnailOffsetTag) + 13, $which);
			}
		}
		// With none, the structure is all there is.
		$exif = $this->sampleExif();
		$exif->setSignature('');
		$target = TestIOHelper::memoryResource();
		self::assertSame(strlen($exif->toBinary()), $exif->streamTo($target));
		fclose($target);
	}

	public function testStripsThatCannotBeToldApartAreLeftOutOfABlockAndRefusedOfAFile()
	{
		// Two strip offsets and one byte count: the strips are not held.
		$tiff = "II*\0" . pack('V', 8) . pack('v', 3)
			. pack('vvVV', 256, 4, 1, 2) . pack('vvVV', 273, 4, 2, 50) . pack('vvVV', 279, 4, 1, 12)
			. pack('V', 0) . pack('VV', 58, 70) . 'STRIP-ONE!!!STRIP-TWO!!!';

		// In a block inside another format they were never carried: they are bytes no
		// field owns, and reported, and strips in the first directory of a block are no
		// picture's.  The field is left out with them, where it used to be written naming
		// a place in the new layout that holds something else.
		$block = TEXIF::fromSegment(TEXIF::ExifSignature . $tiff);
		self::assertCount(1, $block->getTiff()->getUnplacedBlocks());
		self::assertSame(['fields of unknown purpose', 'bytes no field owns'], array_keys($block->getUnreadData()));
		$round = TEXIF::fromSegment($block->toBinary());
		self::assertSame([256], array_keys($round->getIfd0()->getTags()));
		self::assertSame([], $round->getTiff()->getWarnings());
		$target = TestIOHelper::memoryResource();
		$bare = TEXIF::fromSegment(TEXIF::ExifSignature . $tiff);
		$bare->setSignature('');
		$bare->setIsTiffFile(false);
		self::assertSame(26, $bare->streamTo($target));
		fclose($target);

		// A file that was only read is still written as it was read.
		$jpeg = "\xFF\xD8\xFF\xE1" . pack('n', 2 + 6 + strlen($tiff)) . TEXIF::ExifSignature . $tiff . "\xFF\xD9";
		self::assertSame(bin2hex($jpeg), bin2hex(TJPEG::fromString($jpeg)->toBinary()));
		$edited = TJPEG::fromString($jpeg);
		$exif = $edited->getEXIF();
		$exif->setValueByName('Artist', 'Somebody');
		$edited->setEXIF($exif);
		self::assertSame([256, 315], array_keys(TJPEG::fromString($edited->toBinary())->getEXIF()->getIfd0()->getTags()));

		// In a TIFF file they are the picture, and the write is refused: nothing is lost.
		$file = TEXIF::fromTiffString($tiff);
		foreach ([fn () => $file->toBinary(), fn () => $file->streamTo(TestIOHelper::memoryResource()), fn () => $file->toSegment()] as $write) {
			try {
				$write();
				self::fail('a TIFF file was written without the strips it names');
			} catch (\Prado\Exceptions\TIOException $e) {
				self::assertStringContainsString('tag 273 has 2 offsets but 1 byte counts', $e->getMessage());
			}
		}
		self::assertSame([256, 273, 279], array_keys($file->getIfd0()->getTags()));
	}

	public function testTheAccessorsGiveADirectoryAnotherFieldHolds()
	{
		// Where the Exif and GPS pointers of the first directory named directories read
		// under other fields first, the accessors gave none, and a value set by name made a
		// second directory, written beside the first.
		$bytes = ContainerFixtures::tiff([
			'P' => ['ifd', [[256, 4, pack('V', 1)], [330, 4, ['@', 'D']], [34665, 4, ['@', 'E']], [34853, 4, ['@', 'G']]]],
			'D' => ['ifd', [[256, 4, pack('V', 1)], [34665, 4, ['@', 'E']]]],
			'E' => ['ifd', [[36867, 2, "2020:01:02 03:04:05\0"], [40965, 4, ['@', 'G']]]],
			'G' => ['ifd', [[1, 2, "N\0"]]],
		]);
		$exif = TEXIF::fromTiffString($bytes);
		$held = $exif->getIfd0()->getTag(330)->getSubIfd()->getTag(34665)->getSubIfd();
		self::assertSame([true, true, ['2020:01:02 03:04:05', 'N']], [$exif->getExifIfd() === $held, $exif->getGpsIfd() === $held->getTag(40965)->getSubIfd(), [$exif->getValueByName('DateTimeOriginal'), $exif->getValueByName('GPSLatitudeRef')]]);
		$exif->setValueByName('DateTimeOriginal', '2022:02:02 02:02:02');
		$exif->setValueByName('GPSLatitudeRef', 'S');
		$again = TEXIF::fromTiffString($exif->getTiff()->toBinary());
		self::assertSame([4, ['2022:02:02 02:02:02', 'S'], '2022:02:02 02:02:02'], [count($again->getTiff()->getAllIfds()), [$again->getValueByName('DateTimeOriginal'), $again->getValueByName('GPSLatitudeRef')], $again->getIfd0()->getTag(330)->getSubIfd()->getTag(34665)->getSubIfd()->getTagValue(36867)]);
	}
}
