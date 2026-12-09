<?php

use Prado\Exceptions\TInvalidDataValueException;
use Prado\IO\Image\Meta\TEXIF;
use Prado\IO\Image\Meta\TFileInfo;
use Prado\IO\Image\Meta\TIPTC;
use Prado\IO\Image\Meta\TIPTCTags;
use Prado\IO\Image\Meta\TXMP;
use Prado\IO\Image\TJPEG;
use Prado\IO\Image\TPhotoshopIRB;
use Prado\IO\Image\TPhotoshopResource;

class TFileInfoTest extends PHPUnit\Framework\TestCase
{
	private function jpeg(): TJPEG
	{
		$im = imagecreatetruecolor(16, 12);
		ob_start();
		imagejpeg($im);
		return TJPEG::fromString(ob_get_clean());
	}

	public function testFieldAccessAndValidation()
	{
		$info = new TFileInfo();
		$info['title'] = 'A Title';
		$info['keywords'] = ['one', 'two'];
		self::assertSame('A Title', $info['Title']);   // case-insensitive
		self::assertTrue(isset($info['title']));
		self::assertFalse(isset($info['caption']));
		unset($info['title']);
		self::assertNull($info['title']);

		self::expectException(TInvalidDataValueException::class);
		$info['nosuchfield'] = 'x';
	}

	public function testTextAPacketCannotHoldIsRefusedWhenItIsSet()
	{
		// Taken, it was refused by the XMP packet once applyTo() had begun.
		$info = new TFileInfo();
		foreach (['caption' => "a\x01b", 'author' => "Jos\xE9", 'keywords' => ['fine', "\x00"]] as $field => $value) {
			try {
				$info[$field] = $value;
				self::fail("$field: taken");
			} catch (TInvalidDataValueException $e) {
				self::assertSame("File Info '$field' must be valid UTF-8 and hold only characters XML allows.", $e->getMessage());
			}
		}
		self::assertSame([], $info->getFields());
	}

	public function testApplyToWritesAllThreeStores()
	{
		$jpeg = $this->jpeg();
		$info = new TFileInfo();
		$info['title'] = 'Sunset over Bergen';
		$info['author'] = 'A. Photographer';
		$info['caption'] = 'Long evening light.';
		$info['keywords'] = ['sunset', 'norway'];
		$info['city'] = 'Bergen';
		$info['country'] = 'Norway';
		$info['copyrightstatus'] = TFileInfo::Copyrighted;
		$info['copyrightnotice'] = '© 2026 A. Photographer';
		$info['ownerurl'] = 'https://example.org';
		$info['date'] = '2026-07-17';
		$info['urgency'] = '5';
		$info['jobname'] = 'Job 42';
		$info->applyTo($jpeg);

		$reparsed = TJPEG::fromString($jpeg->toBinary());

		// IPTC (inside the IRB)
		$iptc = $reparsed->getIPTC();
		self::assertSame('Sunset over Bergen', $iptc[TIPTCTags::ObjectName]);
		self::assertSame(['A. Photographer'], $iptc[TIPTCTags::ByLine]);
		self::assertSame(['sunset', 'norway'], $iptc[TIPTCTags::Keywords]);
		self::assertSame('Bergen', $iptc[TIPTCTags::City]);
		self::assertSame('20260717', $iptc[TIPTCTags::DateCreated]);
		self::assertSame(5, (int) $iptc[TIPTCTags::Urgency]);

		// XMP
		$xmp = $reparsed->getXMP();
		self::assertSame('Sunset over Bergen', $xmp->getTitle());
		self::assertSame(['A. Photographer'], $xmp->getCreators());
		self::assertSame(['sunset', 'norway'], $xmp->getKeywords());
		self::assertSame('True', $xmp->getProperty($xmp::NS_RIGHTS, 'Marked'));
		self::assertSame('https://example.org', $xmp->getProperty($xmp::NS_RIGHTS, 'WebStatement'));
		self::assertSame(['name' => 'Job 42'], $xmp->getProperty($xmp::NS_BJ, 'JobRef'));

		// EXIF
		self::assertSame('A. Photographer', $reparsed->getEXIF()->getValueByName('Artist'));
		self::assertSame('Long evening light.', $reparsed->getEXIF()->getValueByName('ImageDescription'));

		// IRB
		self::assertTrue($reparsed->getPhotoshopIRB()->getResource(TPhotoshopResource::CopyrightFlag)->decodeBoolean());
		self::assertSame('https://example.org', $reparsed->getPhotoshopIRB()->getResource(TPhotoshopResource::Url)->decodeText());
	}

	public function testFromJpegMergesAcrossStores()
	{
		$jpeg = $this->jpeg();
		$info = new TFileInfo();
		$info['title'] = 'Merged Title';
		$info['author'] = 'Author One';
		$info['keywords'] = ['alpha', 'beta'];
		$info['headline'] = 'The Headline';
		$info['copyrightstatus'] = TFileInfo::PublicDomain;
		$info->applyTo($jpeg);

		$merged = TFileInfo::fromJpeg(TJPEG::fromString($jpeg->toBinary()));
		self::assertSame('Merged Title', $merged['title']);
		self::assertSame('Author One', $merged['author']);
		self::assertSame(['alpha', 'beta'], $merged['keywords']);
		self::assertSame('The Headline', $merged['headline']);
		self::assertSame(TFileInfo::PublicDomain, $merged['copyrightstatus']);
	}

	public function testTextAFileHoldsIsGatheredAsTextThatCanBeAppliedBack()
	{
		// An EXIF or Photoshop field names no character set, and a by-line in Latin-1 or a
		// description with a control character in it made File Info that could not be
		// applied back to the file it was read from.
		$jpeg = $this->jpeg();
		$exif = new TEXIF();
		// Planted as the bytes a file holds: the setter refuses text the field cannot hold.
		$exif->getIfd0()->setTagValues(315, \Prado\IO\Image\TIFF\TTIFFDataType::Ascii, "Jos\xE9\0");
		$exif->getIfd0()->setTagValues(270, \Prado\IO\Image\TIFF\TTIFFDataType::Ascii, "a\x01b\x7F\0");
		$jpeg->setEXIF($exif);
		$irb = new TPhotoshopIRB();
		$irb->setResource(new TPhotoshopResource(TPhotoshopResource::Url, "http://example.org/caf\xE9"));
		$jpeg->setPhotoshopIRB($irb);
		$read = TJPEG::fromString($jpeg->toBinary());

		$info = TFileInfo::fromJpeg($read);
		self::assertSame(['José', "ab\x7F", 'http://example.org/café'], [$info['author'], $info['caption'], $info['ownerurl']]);
		$info->applyTo($read);
		$again = TFileInfo::fromJpeg(TJPEG::fromString($read->toBinary()));
		self::assertSame(['José', "ab\x7F", 'http://example.org/café'], [$again['author'], $again['caption'], $again['ownerurl']]);
	}

	public function testIptcLengthLimits()
	{
		$jpeg = $this->jpeg();
		$info = new TFileInfo();
		$info['title'] = str_repeat('T', 100);
		$info->applyTo($jpeg);
		$reparsed = TJPEG::fromString($jpeg->toBinary());
		self::assertSame(64, strlen($reparsed->getIPTC()[TIPTCTags::ObjectName]));
		self::assertSame(str_repeat('T', 100), $reparsed->getXMP()->getTitle());   // XMP keeps the full value

		// A limit counts bytes, and a character that straddles it is left out whole.
		$info['author'] = str_repeat('a', 31) . 'é';
		$info->applyTo($jpeg);
		self::assertSame([str_repeat('a', 31)], TJPEG::fromString($jpeg->toBinary())->getIPTC()[TIPTCTags::ByLine]);
	}

	public function testFromJpegReadsIptcDateUrgencyAndTheIrbCopyrightFlag()
	{
		$jpeg = $this->jpeg();
		$iptc = new TIPTC();
		$iptc[TIPTCTags::DateCreated] = '20260717';
		$iptc[TIPTCTags::Urgency] = 5;
		$jpeg->setIPTC($iptc);
		$irb = new TPhotoshopIRB();
		$irb->setResource(new TPhotoshopResource(TPhotoshopResource::CopyrightFlag, "\x01"));
		$jpeg->setPhotoshopIRB($irb);

		// No XMP names any of these, so the IPTC and IRB stores supply them.
		$info = TFileInfo::fromJpeg(TJPEG::fromString($jpeg->toBinary()));
		self::assertSame('2026-07-17', $info['date']);
		self::assertSame('5', $info['urgency']);
		self::assertSame(TFileInfo::Copyrighted, $info['copyrightstatus']);

		// A cleared flag reads as an unknown status, not as public domain.
		$other = $this->jpeg();
		$clearIrb = new TPhotoshopIRB();
		$clearIrb->setResource(new TPhotoshopResource(TPhotoshopResource::CopyrightFlag, "\x00"));
		$other->setPhotoshopIRB($clearIrb);
		self::assertSame(
			TFileInfo::CopyrightUnknown,
			TFileInfo::fromJpeg(TJPEG::fromString($other->toBinary()))['copyrightstatus'],
		);
	}

	public function testFromJpegTakesThePrimaryValueOfArrayXmpProperties()
	{
		$jpeg = $this->jpeg();
		$xmp = TXMP::blank();
		$xmp->setProperty(TXMP::NS_PHOTOSHOP, 'DateCreated', ['2026-07-17', '2020-01-01'], 'Bag');
		$xmp->setProperty(TXMP::NS_PHOTOSHOP, 'Urgency', ['level' => '5']);   // a structure has no primary string
		$jpeg->setXMP($xmp);

		$info = TFileInfo::fromJpeg(TJPEG::fromString($jpeg->toBinary()));
		self::assertSame('2026-07-17', $info['date']);
		self::assertNull($info['urgency']);
	}

	public function testListValuedFieldsJoinForSingleValuedStores()
	{
		$jpeg = $this->jpeg();
		$info = new TFileInfo();
		$info['title'] = ['First', 'Second'];
		$info->applyTo($jpeg);

		$reparsed = TJPEG::fromString($jpeg->toBinary());
		self::assertSame('First, Second', $reparsed->getXMP()->getTitle());
		self::assertSame('First', $reparsed->getIPTC()[TIPTCTags::ObjectName]);
	}

	public function testFromJpegReadsArrayValuedXmpPropertiesAndStructures()
	{
		$jpeg = $this->jpeg();
		$xmp = TXMP::blank();
		$xmp->setProperty(TXMP::NS_PHOTOSHOP, 'City', ['Bergen', 'Oslo'], 'Bag');   // an array field takes its first item
		$xmp->setProperty(TXMP::NS_PHOTOSHOP, 'Credit', ['by' => 'nobody']);        // a structure has no first item
		$xmp->setProperty(TXMP::NS_BJ, 'JobRef', ['name' => 'Job 42']);
		$jpeg->setXMP($xmp);

		$info = TFileInfo::fromJpeg(TJPEG::fromString($jpeg->toBinary()));
		self::assertSame('Bergen', $info['city']);
		self::assertNull($info['credit']);
		self::assertSame('Job 42', $info['jobname']);

		// A job reference structure with no name field names no job.
		$other = $this->jpeg();
		$otherXmp = TXMP::blank();
		$otherXmp->setProperty(TXMP::NS_BJ, 'JobRef', ['id' => '42']);
		$other->setXMP($otherXmp);
		self::assertNull(TFileInfo::fromJpeg(TJPEG::fromString($other->toBinary()))['jobname']);
	}

	public function testSupplementalCategoriesRoundTripThroughXmpAndIptc()
	{
		$jpeg = $this->jpeg();
		$info = new TFileInfo();
		$info['supplementalcategories'] = ['news', 'wire'];
		$info->applyTo($jpeg);

		$reparsed = TJPEG::fromString($jpeg->toBinary());
		self::assertSame(['news', 'wire'], $reparsed->getXMP()->getProperty(TXMP::NS_PHOTOSHOP, 'SupplementalCategories'));
		self::assertSame(['news', 'wire'], $reparsed->getIPTC()[TIPTCTags::SupplementalCategories]);
		self::assertSame(['news', 'wire'], TFileInfo::fromJpeg($reparsed)['supplementalcategories']);

		// An empty list removes the property instead of writing an empty collection.
		$empty = $this->jpeg();
		(new TFileInfo())->applyTo($empty);
		$stripped = TJPEG::fromString($empty->toBinary());
		self::assertNull($stripped->getXMP()->getProperty(TXMP::NS_PHOTOSHOP, 'SupplementalCategories'));
		self::assertNull(TFileInfo::fromJpeg($stripped)['supplementalcategories']);
	}

	public function testFromJpegReadsTheMarkedRightsProperty()
	{
		// xmpRights:Marked is the only store here, so the status comes from it alone.
		$jpeg = $this->jpeg();
		$xmp = TXMP::blank();
		$xmp->setProperty(TXMP::NS_RIGHTS, 'Marked', true);
		$jpeg->setXMP($xmp);
		self::assertSame(
			TFileInfo::Copyrighted,
			TFileInfo::fromJpeg(TJPEG::fromString($jpeg->toBinary()))['copyrightstatus'],
		);

		// The comparison is case-insensitive, and anything else is public domain.
		$lower = $this->jpeg();
		$lowerXmp = TXMP::blank();
		$lowerXmp->setProperty(TXMP::NS_RIGHTS, 'Marked', 'true');
		$lower->setXMP($lowerXmp);
		self::assertSame(
			TFileInfo::Copyrighted,
			TFileInfo::fromJpeg(TJPEG::fromString($lower->toBinary()))['copyrightstatus'],
		);

		$unmarked = $this->jpeg();
		$unmarkedXmp = TXMP::blank();
		$unmarkedXmp->setProperty(TXMP::NS_RIGHTS, 'Marked', false);
		$unmarked->setXMP($unmarkedXmp);
		self::assertSame(
			TFileInfo::PublicDomain,
			TFileInfo::fromJpeg(TJPEG::fromString($unmarked->toBinary()))['copyrightstatus'],
		);
	}

	public function testInvalidDateThrows()
	{
		$info = new TFileInfo();
		$info['date'] = '17/07/2026';
		$info['title'] = 'Not written';
		$jpeg = $this->jpeg();
		$xmp = TXMP::blank();
		$jpeg->setXMP($xmp);
		try {
			$info->applyTo($jpeg);
			self::fail('a date that is no date was taken');
		} catch (TInvalidDataValueException $e) {
			self::assertNull($xmp->getTitle(), 'refused before anything was changed');
		}
	}
}
