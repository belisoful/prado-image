<?php

use Prado\IO\Image\Meta\JUMBF\TJUMBFBox;
use Prado\IO\Image\Meta\TEXIF;
use Prado\IO\Image\Meta\TIPTCTags;
use Prado\IO\Image\Meta\TJFIF;
use Prado\IO\Image\Meta\TJFXX;
use Prado\IO\Image\Meta\TPictureInfo;
use Prado\IO\Image\Meta\TXMP;
use Prado\IO\Image\TIFF\TTIFFDataType;
use Prado\IO\Image\TJPEG;
use Prado\IO\Image\TPhotoshop8BIM;

/**
 * Segment-level tests for the {@see TJPEG} marker walk and the compose side: malformed
 * and unusual marker layouts, the multi-segment carriers (extended XMP, JUMBF, the
 * legacy Photoshop IPTC block), and the segment kinds whose metadata was dropped or
 * newly injected between the parse and the rewrite.
 */
class TJPEGSegmentsTest extends PHPUnit\Framework\TestCase
{
	/** @var string A start-of-frame: 8-bit precision, height 16, width 24, one component. */
	private const SOF = "\xFF\xC0\x00\x0B\x08\x00\x10\x00\x18\x01\x01\x11\x00";

	/** @var string A start-of-scan header for the one component. */
	private const SOS = "\xFF\xDA\x00\x08\x01\x01\x00\x00\x3F\x00";

	/** Builds a minimal 24x16 JPEG, optionally with segments injected after the SOI. */
	private function minimalJpeg(string $segments = ''): string
	{
		return "\xFF\xD8" . $segments . self::SOF . self::SOS . 'scandata' . "\xFF\xD9";
	}

	/** Builds one marker segment (marker, length, payload). */
	private function segment(int $marker, string $payload): string
	{
		return chr(TJPEG::MARKER_PREFIX) . chr($marker) . pack('n', strlen($payload) + 2) . $payload;
	}

	private function gdImage(int $w, int $h)
	{
		$im = imagecreatetruecolor($w, $h);
		imagefilledrectangle($im, 0, 0, $w - 1, $h - 1, imagecolorallocate($im, 10, 120, 200));
		return $im;
	}

	/** Builds one IPTC IIM dataset record for record 2 (application). */
	private function iimRecord(int $dataset, string $value): string
	{
		return "\x1C\x02" . chr($dataset) . pack('n', strlen($value)) . $value;
	}

	private function jpegBytes(int $w = 24, int $h = 24): string
	{
		$im = $this->gdImage($w, $h);
		ob_start();
		imagejpeg($im, null, 90);
		return ob_get_clean();
	}

	public function testMarkerWalkSkipsFillBytesAndStandaloneMarkers()
	{
		// Padding that is not a marker is stepped over one byte at a time...
		$padded = TJPEG::fromString("\xFF\xD8" . "\x00\x00" . substr($this->minimalJpeg(), 2));
		self::assertSame(24, $padded->getWidth());
		self::assertSame(16, $padded->getHeight());
		self::assertCount(1, $padded->getSegments());   // only the SOF was recorded
		self::assertSame(bin2hex($this->minimalJpeg()), bin2hex($padded->toBinary()));

		// ...and a standalone marker (no length field, no payload) two bytes at a time.
		$standalone = TJPEG::fromString($this->minimalJpeg("\xFF\x01"));   // TEM
		self::assertSame(24, $standalone->getWidth());
		self::assertSame(16, $standalone->getHeight());
		self::assertCount(1, $standalone->getSegments());
		self::assertSame(bin2hex($this->minimalJpeg()), bin2hex($standalone->toBinary()));
	}

	public function testTruncatedSegmentHeaderStopsTheWalk()
	{
		// An APP0 marker with no room for its length field: both walks stop there.
		$jpeg = TJPEG::fromString("\xFF\xD8\xFF\xE0");
		self::assertNull($jpeg->getWidth());
		self::assertNull($jpeg->getHeight());
		self::assertSame([], $jpeg->getSegments());
		self::assertSame('', $jpeg->getScan());
		self::assertSame(bin2hex("\xFF\xD8"), bin2hex($jpeg->toBinary()));
	}

	public function testUnterminatedScanRunsToEndOfFile()
	{
		// Entropy data with no following marker and no EOI: the scan is the rest of the file.
		$bytes = "\xFF\xD8" . self::SOF . self::SOS . 'scandata-without-a-marker';
		$jpeg = TJPEG::fromString($bytes);
		self::assertSame(24, $jpeg->getWidth());
		self::assertSame(16, $jpeg->getHeight());
		self::assertStringStartsWith("\xFF\xDA", $jpeg->getScan());
		self::assertSame(bin2hex($bytes), bin2hex($jpeg->toBinary()));
	}

	public function testCommentAppendedWhenNoneExists()
	{
		$jpeg = TJPEG::fromString($this->minimalJpeg());
		self::assertNull($jpeg->getComment());

		$jpeg->setComment('appended comment');
		$reloaded = TJPEG::fromString($jpeg->toBinary());
		self::assertSame('appended comment', $reloaded->getComment());
		self::assertSame(24, $reloaded->getWidth());   // the frame is untouched
	}

	public function testExtendedXmpFragmentTooShortIsIgnored()
	{
		// An extension segment shorter than the digest/length/offset header carries nothing,
		// whether or not a main packet is waiting for an extension.
		$payload = TJPEG::XMP_EXTENSION_IDENTIFIER . 'tooshort';
		$jpeg = TJPEG::fromString($this->minimalJpeg($this->segment(TJPEG::APP1, $payload)));
		self::assertNull($jpeg->getXmpText());
		self::assertNull($jpeg->getXMP());
		self::assertSame(bin2hex($this->minimalJpeg()), bin2hex($jpeg->toBinary()));

		$main = $this->mainNaming(str_repeat('A', 32));
		$jpeg = TJPEG::fromString($this->minimalJpeg($main . $this->segment(TJPEG::APP1, $payload)));
		self::assertSame(str_repeat('A', 32), $jpeg->getXMP()?->getProperty(TXMP::NS_NOTE, 'HasExtendedXMP'));
		self::assertSame(bin2hex($this->minimalJpeg($main)), bin2hex($jpeg->toBinary()));
	}

	public function testExtendedXmpUnparsablePacketIsIgnored()
	{
		// A well-formed extension header, named by the main packet and complete, whose
		// reassembled body is not an XMP packet.
		$body = 'not xml at all';
		$payload = TJPEG::XMP_EXTENSION_IDENTIFIER . str_repeat('A', 32)
			. pack('N', strlen($body)) . pack('N', 0) . $body;
		$main = $this->mainNaming(str_repeat('A', 32));
		$jpeg = TJPEG::fromString($this->minimalJpeg($main . $this->segment(TJPEG::APP1, $payload)));
		self::assertSame(str_repeat('A', 32), $jpeg->getXMP()?->getProperty(TXMP::NS_NOTE, 'HasExtendedXMP'));
		self::assertSame(bin2hex($this->minimalJpeg($main)), bin2hex($jpeg->toBinary()));
	}

	/** The APP1 segment of a main XMP packet that names an extended packet by its digest. */
	private function mainNaming(string $digest): string
	{
		$main = TXMP::blank();
		$main->setProperty(TXMP::NS_NOTE, 'HasExtendedXMP', $digest);
		return $this->segment(TJPEG::APP1, TJPEG::XMP_IDENTIFIER . $main->toPacketText(false));
	}

	public function testExtendedXmpFragmentsAreJoinedInOffsetOrder()
	{
		$xmp = TXMP::blank();
		$xmp->setProperty(TXMP::NS_DC, 'title', 'Extended Title');
		$text = $xmp->toPacketText(false);
		$half = (int) ceil(strlen($text) / 2);
		$digest = strtoupper(md5($text));
		$chunk = fn (int $offset, string $part): string => TJPEG::XMP_EXTENSION_IDENTIFIER
			. $digest . pack('N', strlen($text)) . pack('N', $offset) . $part;
		$main = TXMP::blank();
		$main->setProperty(TXMP::NS_NOTE, 'HasExtendedXMP', $digest);
		$mainSegment = $this->segment(TJPEG::APP1, TJPEG::XMP_IDENTIFIER . $main->toPacketText(false));

		// The fragments arrive out of order.
		$bytes = $this->minimalJpeg(
			$mainSegment
			. $this->segment(TJPEG::APP1, $chunk($half, substr($text, $half)))
			. $this->segment(TJPEG::APP1, $chunk(0, substr($text, 0, $half))),
		);
		$jpeg = TJPEG::fromString($bytes);
		self::assertSame(['Extended Title'], $jpeg->getXMP()?->getProperty(TXMP::NS_DC, 'title'));

		// Unchanged, the packet is written as the main packet and the extension it was
		// read from: composed afresh, a packet too long for one segment goes to the
		// extension whole, and a reader of the main packet alone then sees none of it.
		self::assertSame(bin2hex($bytes), bin2hex($jpeg->toBinary()));

		// Changed, it is written back as one standard XMP segment, since it fits in one.
		$xmp = $jpeg->getXMP();
		$xmp->setProperty(TXMP::NS_DC, 'format', 'image/jpeg');
		$jpeg->setXMP($xmp);
		$out = $jpeg->toBinary();
		self::assertStringContainsString(TJPEG::XMP_IDENTIFIER, $out);
		self::assertStringNotContainsString(TJPEG::XMP_EXTENSION_IDENTIFIER, $out);
		self::assertSame(['Extended Title'], TJPEG::fromString($out)->getXMP()?->getProperty(TXMP::NS_DC, 'title'));

		// A packet with a fragment missing is not the packet its segments describe.
		$partial = TJPEG::fromString($this->minimalJpeg(
			$mainSegment . $this->segment(TJPEG::APP1, $chunk(0, substr($text, 0, $half))),
		));
		self::assertNull($partial->getXMP()?->getProperty(TXMP::NS_DC, 'title'));
		self::assertSame($digest, $partial->getXMP()?->getProperty(TXMP::NS_NOTE, 'HasExtendedXMP'));
	}

	public function testExtendedXmpWithNoMainPacketToNameItIsNotRead()
	{
		$xmp = TXMP::blank();
		$xmp->setProperty(TXMP::NS_DC, 'title', 'Left Behind');
		$text = $xmp->toPacketText(false);
		$chunk = TJPEG::XMP_EXTENSION_IDENTIFIER . strtoupper(md5($text))
			. pack('N', strlen($text)) . pack('N', 0) . $text;

		$jpeg = TJPEG::fromString($this->minimalJpeg($this->segment(TJPEG::APP1, $chunk)));
		self::assertNull($jpeg->getXMP());
		// A rewrite drops what no packet names.
		self::assertStringNotContainsString('Left Behind', $jpeg->toBinary());
	}

	public function testJumbfFragmentTooShortIsIgnored()
	{
		// An APP11 that is box-signed but shorter than the instance/sequence/box header.
		$jpeg = TJPEG::fromString($this->minimalJpeg(
			$this->segment(TJPEG::APP11, TJPEG::JUMBF_IDENTIFIER . "\x00\x01\x00\x00"),
		));
		self::assertSame([], $jpeg->getJumbfBoxes());
		self::assertSame(bin2hex($this->minimalJpeg()), bin2hex($jpeg->toBinary()));
	}

	public function testMalformedKodakMetaSegmentStaysRaw()
	{
		// The APP3 carries the Meta signature but no readable TIFF structure behind it.
		$payload = TEXIF::MetaSignature . 'garbage!!';
		$bytes = $this->minimalJpeg($this->segment(TJPEG::APP3, $payload));
		$jpeg = TJPEG::fromString($bytes);
		self::assertNull($jpeg->getMeta());

		// Kept verbatim as a raw segment, so the file still round-trips byte for byte.
		$segments = $jpeg->getSegments();
		self::assertSame(TJPEG::APP3, $segments[0]['marker']);
		self::assertSame('raw', $segments[0]['kind']);
		self::assertSame($payload, $segments[0]['payload']);
		self::assertSame(bin2hex($bytes), bin2hex($jpeg->toBinary()));
	}

	public function testLegacyPhotoshopIptcSegmentIsReadAndRewritten()
	{
		// A Photoshop 2.5 APP13: not the 3.0 IRB signature, but an IPTC 8BIM resource.
		$iim = $this->iimRecord(0x78, 'Legacy');   // 2#120 Caption-Abstract
		$payload = str_replace("Photoshop 3.0\x00", "Photoshop 2.5\x00", TPhotoshop8BIM::iptcEncode($iim));

		$jpeg = TJPEG::fromString($this->minimalJpeg($this->segment(TJPEG::APP13, $payload)));
		self::assertNull($jpeg->getPhotoshopIRB());   // no image-resource block, just the records
		self::assertTrue($jpeg->hasIPTC());
		self::assertSame('Legacy', $jpeg->getIPTC()[TIPTCTags::CaptionAbstract]);

		// The records are re-emitted from the live object as a single APP13.
		$jpeg->getIPTC()[TIPTCTags::CaptionAbstract] = 'Rewritten';
		$reloaded = TJPEG::fromString($jpeg->toBinary());
		self::assertSame('Rewritten', $reloaded->getIPTC()[TIPTCTags::CaptionAbstract]);
		self::assertSame(24, $reloaded->getWidth());
	}

	public function testJfxxSegmentRecomposedFromItsParsedKind()
	{
		$jfxx = new TJFXX();
		$thumb = $this->gdImage(8, 8);
		$jfxx->setImage($thumb, TJFXX::COLOR_THUMB);

		$jpeg = TJPEG::fromString($this->jpegBytes());
		$jpeg->setJFXX($jfxx);                             // injected: no jfxx segment yet
		$parsed = TJPEG::fromString($jpeg->toBinary());    // now the segment list has one
		$again = TJPEG::fromString($parsed->toBinary());   // rewritten from the parsed kind

		self::assertSame(TJFXX::COLOR_THUMB, $again->getJFXX()?->getFormat());
		self::assertSame(8, $again->getJFXX()->getXThumbnail());
		self::assertSame(bin2hex($parsed->toBinary()), bin2hex($again->toBinary()));
	}

	public function testAnIccProfileOfMoreSegmentsThanTheirCountCanStateIsRefused()
	{
		// Each segment states its number and the count of them in one byte.  A profile of
		// 256 segments was written numbered 1/0 to 0/0, which no reader can put together.
		$jpeg = TShortIccJpeg::fromString($this->jpegBytes());
		$jpeg->setICCProfile(str_repeat('p', 255 * 16));
		self::assertSame(str_repeat('p', 255 * 16), TJPEG::fromString($jpeg->toBinary())->getICCProfile());
		$jpeg->setICCProfile(str_repeat('p', 255 * 16 + 1));
		$this->expectException(\Prado\Exceptions\TIOException::class);
		$this->expectExceptionMessage('in 255 segments');
		$jpeg->toBinary();
	}

	public function testDroppedIccProfileEmitsNoSegment()
	{
		$jpeg = TJPEG::fromString($this->jpegBytes());
		$jpeg->setICCProfile(str_repeat('IC', 100));
		$withProfile = TJPEG::fromString($jpeg->toBinary());
		self::assertTrue($withProfile->hasICCProfile());

		$withProfile->setICCProfile(null);   // the icc segment kind stays, its payload is gone
		$out = $withProfile->toBinary();
		self::assertStringNotContainsString('ICC_PROFILE', $out);
		self::assertFalse(TJPEG::fromString($out)->hasICCProfile());
		self::assertSame(24, TJPEG::fromString($out)->getWidth());
	}

	public function testDroppedPhotoshopIrbEmitsNoSegment()
	{
		$path = tempnam(sys_get_temp_dir(), 'irb');
		try {
			file_put_contents($path, $this->jpegBytes());
			$embedded = iptcembed($this->iimRecord(0x78, 'Original'), $path);
		} finally {
			@unlink($path);
		}
		self::assertNotFalse($embedded);

		$jpeg = TJPEG::fromString($embedded);
		self::assertNotNull($jpeg->getPhotoshopIRB());

		$jpeg->setPhotoshopIRB(null);
		$jpeg->setIPTC(null);
		$out = $jpeg->toBinary();
		self::assertStringNotContainsString('Photoshop', $out);
		self::assertNull(TJPEG::fromString($out)->getPhotoshopIRB());
		self::assertFalse(TJPEG::fromString($out)->hasIPTC());
		self::assertSame(24, TJPEG::fromString($out)->getWidth());
	}

	public function testJfifInjectedIntoAJpegWithoutApp0()
	{
		$jpeg = TJPEG::fromString($this->minimalJpeg());
		self::assertNull($jpeg->getJFIF());

		$jfif = new TJFIF();
		$jfif->setUnits(TJFIF::UNITS_PPI);
		$jfif->setXDensity(150);
		$jfif->setYDensity(150);
		$jpeg->setJFIF($jfif);

		$reloaded = TJPEG::fromString($jpeg->toBinary());
		self::assertInstanceOf(TJFIF::class, $reloaded->getJFIF());
		self::assertSame(150, $reloaded->getJFIF()->getXDensity());
		self::assertSame(TJFIF::UNITS_PPI, $reloaded->getJFIF()->getUnits());
		self::assertSame(24, $reloaded->getWidth());
	}

	public function testUnparsableXmpPacketReadsAsNoXmpButIsKeptVerbatim()
	{
		// The APP1 is XMP-signed, but the packet behind the identifier is not XML.
		$text = '<x:xmpmeta>truncated';
		$bytes = $this->minimalJpeg($this->segment(TJPEG::APP1, TJPEG::XMP_IDENTIFIER . $text));
		$jpeg = TJPEG::fromString($bytes);

		self::assertSame($text, $jpeg->getXmpText());   // the raw text is still there...
		self::assertNull($jpeg->getXMP());              // ...but there is no DOM to answer
		self::assertSame(bin2hex($bytes), bin2hex($jpeg->toBinary()));

		// A packet that does parse answers the DOM from the same accessor.
		$xmp = TXMP::blank();
		$xmp->setProperty(TXMP::NS_DC, 'title', 'Readable');
		$jpeg->setXmpText($xmp->toPacketText(false));
		self::assertSame(['Readable'], $jpeg->getXMP()?->getProperty(TXMP::NS_DC, 'title'));
	}

	public function testExtendedXmpTheMainPacketDoesNotNameIsNotRead()
	{
		// An editor that rewrites the main packet and leaves the old extension segments in
		// place produces exactly this: a packet no longer named, or named by a digest that
		// is not the one present.  Neither is merged into what is read.
		$extended = TXMP::blank();
		$extended->setProperty(TXMP::NS_DC, 'description', 'From The Extension');
		$text = $extended->toPacketText(false);
		$chunk = $this->segment(TJPEG::APP1, TJPEG::XMP_EXTENSION_IDENTIFIER . strtoupper(md5($text))
			. pack('N', strlen($text)) . pack('N', 0) . $text);

		$unnamed = TXMP::blank();
		$unnamed->setProperty(TXMP::NS_DC, 'title', 'Main Title');
		$other = TXMP::blank();
		$other->setProperty(TXMP::NS_DC, 'title', 'Main Title');
		$other->setProperty(TXMP::NS_NOTE, 'HasExtendedXMP', str_repeat('A', 32));

		foreach ([$unnamed, $other] as $main) {
			$jpeg = TJPEG::fromString($this->minimalJpeg(
				$this->segment(TJPEG::APP1, TJPEG::XMP_IDENTIFIER . $main->toPacketText(false)) . $chunk,
			));
			self::assertSame(['Main Title'], $jpeg->getXMP()?->getProperty(TXMP::NS_DC, 'title'));
			self::assertNull($jpeg->getXMP()?->getProperty(TXMP::NS_DC, 'description'));
			self::assertStringNotContainsString('From The Extension', $jpeg->toBinary());
		}
	}

	public function testExtendedXmpPrefersThePacketTheMainOneNames()
	{
		// Two complete extension packets arrive; the digest in xmpNote:HasExtendedXMP
		// picks the second one although the first is the earlier segment.
		$packet = function (string $description): array {
			$xmp = TXMP::blank();
			$xmp->setProperty(TXMP::NS_DC, 'description', $description);
			$text = $xmp->toPacketText(false);
			return [strtoupper(md5($text)), $text];
		};
		[$otherDigest, $otherText] = $packet('Other Packet');
		[$namedDigest, $namedText] = $packet('Named Packet');
		$chunk = fn (string $digest, string $text): string => TJPEG::XMP_EXTENSION_IDENTIFIER
			. $digest . pack('N', strlen($text)) . pack('N', 0) . $text;

		$main = TXMP::blank();
		$main->setProperty(TXMP::NS_NOTE, 'HasExtendedXMP', $namedDigest);
		$jpeg = TJPEG::fromString($this->minimalJpeg(
			$this->segment(TJPEG::APP1, TJPEG::XMP_IDENTIFIER . $main->toPacketText(false))
			. $this->segment(TJPEG::APP1, $chunk($otherDigest, $otherText))
			. $this->segment(TJPEG::APP1, $chunk($namedDigest, $namedText)),
		));
		self::assertSame(['Named Packet'], $jpeg->getXMP()?->getProperty(TXMP::NS_DC, 'description'));
		self::assertNull($jpeg->getXMP()?->getProperty(TXMP::NS_NOTE, 'HasExtendedXMP'));
	}

	public function testEmptyJumbfBoxEmitsOneHeaderOnlySegment()
	{
		// A box with no payload still has to be written: one APP11 carrying the eight
		// header bytes and nothing else.
		$jpeg = TJPEG::fromString($this->minimalJpeg());
		$jpeg->setJumbfBoxes([new TJUMBFBox('json', '')]);

		$expected = $this->minimalJpeg($this->segment(
			TJPEG::APP11,
			TJPEG::JUMBF_IDENTIFIER . pack('n', 1) . pack('N', 1) . pack('N', 8) . 'json',
		));
		self::assertSame(bin2hex($expected), bin2hex($jpeg->toBinary()));

		$reloaded = TJPEG::fromString($jpeg->toBinary());
		self::assertCount(1, $reloaded->getJumbfBoxes());
		self::assertSame('json', $reloaded->getJumbfBoxes()[0]->getType());
		self::assertSame('', $reloaded->getJumbfBoxes()[0]->getPayload());
	}

	public function testTruncatedJfifSegmentIsUnparsableAndDropped()
	{
		// The APP0 carries the JFIF identifier but stops before the density fields.
		$bytes = $this->minimalJpeg($this->segment(TJPEG::APP0, TJFIF::IDENTIFIER . "\x01\x01\x00"));
		$jpeg = TJPEG::fromString($bytes);
		self::assertNull($jpeg->getJFIF());
		self::assertSame('jfif', $jpeg->getSegments()[0]['kind']);

		// The kind stays in the list, but there is no JFIF left to write for it.
		self::assertSame(bin2hex($this->minimalJpeg()), bin2hex($jpeg->toBinary()));

		// A complete APP0 is re-emitted from the parsed object.
		$intact = TJPEG::fromString($this->jpegBytes());
		self::assertNotNull($intact->getJFIF());
		self::assertStringContainsString(TJFIF::IDENTIFIER, $intact->toBinary());
	}

	public function testTruncatedJfxxSegmentIsUnparsableAndDropped()
	{
		// The APP0 carries the JFXX identifier and not one byte more.
		$bytes = $this->minimalJpeg($this->segment(TJPEG::APP0, TJFXX::IDENTIFIER));
		$jpeg = TJPEG::fromString($bytes);
		self::assertNull($jpeg->getJFXX());
		self::assertSame('jfxx', $jpeg->getSegments()[0]['kind']);
		self::assertSame(bin2hex($this->minimalJpeg()), bin2hex($jpeg->toBinary()));
	}

	public function testMalformedLegacyIptcSegmentIsUnparsableAndDropped()
	{
		// A Photoshop 2.5 IPTC resource whose payload does not start with the IIM tag
		// marker: the block is recognized, the records behind it are not.
		$payload = str_replace(
			"Photoshop 3.0\x00",
			"Photoshop 2.5\x00",
			TPhotoshop8BIM::iptcEncode("\x00\x00\x00\x00"),
		);
		$bytes = $this->minimalJpeg($this->segment(TJPEG::APP13, $payload));
		$jpeg = TJPEG::fromString($bytes);

		self::assertNull($jpeg->getIPTC());
		self::assertFalse($jpeg->hasIPTC());
		self::assertSame('iptc', $jpeg->getSegments()[0]['kind']);
		self::assertSame(bin2hex($this->minimalJpeg()), bin2hex($jpeg->toBinary()));
	}

	/** Builds an IPTC segment of the older form: a Photoshop 2.5 block that holds one caption. */
	private function legacyIptc(string $caption): string
	{
		$block = TPhotoshop8BIM::iptcEncode($this->iimRecord(0x78, $caption));
		return $this->segment(TJPEG::APP13, str_replace("Photoshop 3.0\x00", "Photoshop 2.5\x00", $block));
	}

	public function testASecondLegacyIptcSegmentIsKeptAsItIsThroughEveryRewrite()
	{
		$second = $this->legacyIptc('Other');
		$jpeg = TJPEG::fromString($this->minimalJpeg($this->legacyIptc('First') . $second));
		self::assertSame(['iptc', 'raw'], array_slice(array_column($jpeg->getSegments(), 'kind'), 0, 2));
		self::assertSame('First', $jpeg->getIPTC()[TIPTCTags::CaptionAbstract]);

		// The set that was read is written as a Photoshop block; the second segment is
		// still the second, not promoted to the file's set by the first having changed form.
		$once = $jpeg->toBinary();
		self::assertSame(1, substr_count($once, $second));
		$round = TJPEG::fromString($once);
		self::assertSame(['irb', 'raw'], array_slice(array_column($round->getSegments(), 'kind'), 0, 2));
		self::assertSame('First', $round->getIPTC()[TIPTCTags::CaptionAbstract]);
		self::assertCount(1, $round->getPhotoshopIRB()->getResources());
		self::assertSame(['IPTC segments not read'], array_keys($round->getUnreadData()));

		// And a second rewrite changes nothing: neither set is lost, neither is written twice.
		self::assertSame(bin2hex($once), bin2hex($round->toBinary()));
		self::assertSame(1, substr_count($once, 'First'));
		self::assertSame(1, substr_count($once, 'Other'));
	}

	public function testALegacyIptcSegmentBesideAPhotoshopBlockIsTheSecondCopy()
	{
		$legacy = $this->legacyIptc('Older');
		$block = $this->segment(TJPEG::APP13, TPhotoshop8BIM::iptcEncode($this->iimRecord(0x78, 'Block')));

		// Whichever comes first, the set the block holds is the file's.
		foreach ([$legacy . $block, $block . $legacy] as $segments) {
			$bytes = $this->minimalJpeg($segments);
			$jpeg = TJPEG::fromString($bytes);
			self::assertSame('Block', $jpeg->getIPTC()[TIPTCTags::CaptionAbstract]);
			self::assertEqualsCanonicalizing(['irb', 'raw'], array_slice(array_column($jpeg->getSegments(), 'kind'), 0, 2));
			self::assertSame(['IPTC segments not read'], array_keys($jpeg->getUnreadData()));
			self::assertSame(bin2hex($bytes), bin2hex($jpeg->toBinary()), 'a file that was only read is written as it was');
		}
	}

	public function testALegacyIptcSegmentIsTheFilesSetWhereThePhotoshopBlockHoldsNone()
	{
		// A resource block with the resolution and no record set, then the older form.
		$block = "Photoshop 3.0\x00" . '8BIM' . pack('n', 0x03ED) . "\0\0" . pack('N', 16) . pack('nnnnnnnn', 72, 0, 1, 1, 72, 0, 1, 1);
		$jpeg = TJPEG::fromString($this->minimalJpeg($this->segment(TJPEG::APP13, $block) . $this->legacyIptc('Older')));
		self::assertSame('Older', $jpeg->getIPTC()[TIPTCTags::CaptionAbstract]);
		self::assertSame(['irb', 'iptc'], array_slice(array_column($jpeg->getSegments(), 'kind'), 0, 2));
		self::assertSame([], $jpeg->getUnreadData());

		// Written, the block carries the set, once.
		$out = $jpeg->toBinary();
		self::assertSame(1, substr_count($out, 'Older'));
		self::assertStringNotContainsString('Photoshop 2.5', $out);
		$round = TJPEG::fromString($out);
		self::assertSame('Older', $round->getIPTC()[TIPTCTags::CaptionAbstract]);
		self::assertCount(2, $round->getPhotoshopIRB()->getResources());
		self::assertSame([], $round->getUnreadData());
		self::assertSame(bin2hex($out), bin2hex($round->toBinary()));
	}

	public function testKodakMetaSegmentIsRewrittenAndDroppable()
	{
		$meta = new TEXIF();
		$meta->setSignature(TEXIF::MetaSignature);
		$meta->getIfd0(true)->setTagValues(0x010E, TTIFFDataType::Ascii, "Kodak Meta\0");
		$jpeg = TJPEG::fromString($this->minimalJpeg($this->segment(TJPEG::APP3, $meta->toBinary())));

		self::assertNotNull($jpeg->getMeta());
		self::assertSame('meta', $jpeg->getSegments()[0]['kind']);

		// Written back from the live object...
		$rewritten = TJPEG::fromString($jpeg->toBinary());
		self::assertSame('Kodak Meta', $rewritten->getMeta()?->getIfd0()?->getTagValue(0x010E));

		// ...and the APP3 disappears once the Meta block is dropped.
		$rewritten->setMeta(null);
		$out = $rewritten->toBinary();
		self::assertStringNotContainsString(TEXIF::MetaSignature, $out);
		self::assertSame(bin2hex($this->minimalJpeg()), bin2hex($out));
		self::assertNull(TJPEG::fromString($out)->getMeta());
	}

	public function testPictureInfoSegmentIsRewrittenAndDroppable()
	{
		$info = new TPictureInfo();
		$info->setHeader('[picture info]');
		$info->setText("\r\nResolution=1024x768\r\n[end]");
		$payload = $info->toBinary();
		$jpeg = TJPEG::fromString($this->minimalJpeg($this->segment(TJPEG::APP12, $payload)));

		self::assertSame(['Resolution' => '1024x768'], $jpeg->getPictureInfo()?->getFields());
		self::assertSame('pictureinfo', $jpeg->getSegments()[0]['kind']);

		// The APP12 is regenerated from the parsed object, byte for byte...
		self::assertSame(
			bin2hex($this->minimalJpeg($this->segment(TJPEG::APP12, $payload))),
			bin2hex($jpeg->toBinary()),
		);

		// ...and vanishes when the picture info is dropped.
		$jpeg->setPictureInfo(null);
		self::assertSame(bin2hex($this->minimalJpeg()), bin2hex($jpeg->toBinary()));
	}

	public function testTrailingDataIsEverythingPastTheFirstTopLevelEndOfImage()
	{
		// Between scans: a fill byte, a restart marker outside entropy data, a stray
		// non-marker byte, and a table segment; inside the entropy data a stuffed 0xFF00
		// and a restart marker, neither of which ends the scan.
		$scan = self::SOS . "ab\xFF\x00cd\xFF\xD0ef" . "\xFF\xFF\xD1" . "\x00" . $this->segment(0xC4, 'tbl')
			. self::SOS . 'more' . "\xFF\xD9";
		$appended = "\xFF\xD8\xFF\xD9 secondary";
		$jpeg = TJPEG::fromString("\xFF\xD8" . self::SOF . $scan . $appended);
		self::assertSame($appended, $jpeg->getTrailingData());
		self::assertTrue($jpeg->removeTrailingData());
		self::assertSame("\xFF\xD8" . self::SOF . $scan, $jpeg->toBinary());
		self::assertFalse($jpeg->removeTrailingData(), 'nothing left to remove');

		// A scan that never ends, or whose last segment is cut short, has no trailing data.
		foreach ([self::SOS . 'no end', self::SOS . "x\xFF\xC4\x00"] as $open) {
			$cut = TJPEG::fromString("\xFF\xD8" . self::SOF . $open);
			self::assertSame('', $cut->getTrailingData());
			self::assertFalse($cut->removeTrailingData());
			self::assertSame("\xFF\xD8" . self::SOF . $open, $cut->toBinary());
		}
	}

	public function testRemovingTrailingDataDropsTheMpfIndexEvenWithNothingAppended()
	{
		$mpf = $this->segment(0xE2, TJPEG::MPF_IDENTIFIER . 'MM');
		$other = $this->segment(0xE2, 'OTHER');
		$jpeg = TJPEG::fromString($this->minimalJpeg($mpf . $other));
		self::assertSame('', $jpeg->getTrailingData());
		self::assertTrue($jpeg->removeTrailingData());
		self::assertSame($this->minimalJpeg($other), $jpeg->toBinary());
	}

	public function testACarrierThatWasOnlyReadIsWrittenAsItWasRead()
	{
		// Each carrier here is valid and is not laid out the way this library lays one
		// out: an Exif block whose value lies before its directory with a gap between, a
		// Meta block whose fields are out of order, a Photoshop block whose first resource
		// has no pad byte, and a colour profile cut into segments of forty bytes.
		$value = "A. Photographer\0";
		$tiff = "II*\0" . pack('V', 28) . $value . "\xAA\xBB\xCC\xDD"
			. pack('v', 2) . pack('vvVV', 0x013B, 2, 16, 8) . pack('vvVV', 0x0112, 3, 1, 1) . pack('V', 0);
		$meta = "II*\0" . pack('V', 8) . pack('v', 2) . pack('vvVV', 0x0112, 3, 1, 1) . pack('vvVV', 0x010F, 2, 4, 0x00585858) . pack('V', 0);
		$block = '8BIM' . pack('n', 0x0404) . "\0\0" . pack('N', 7) . "\x1C\x02\x69\x00\x02hi"
			. '8BIM' . pack('n', 0x03ED) . "\0\0" . pack('N', 16) . str_repeat("\0", 16);
		$profile = str_repeat('0123456789', 10);
		$icc = '';
		foreach (str_split($profile, 40) as $index => $chunk) {
			$icc .= $this->segment(0xE2, "ICC_PROFILE\0" . chr($index + 1) . chr(3) . $chunk);
		}
		$bytes = $this->minimalJpeg(
			$this->segment(0xE1, TEXIF::ExifSignature . $tiff) . $this->segment(0xE3, TEXIF::MetaSignature . $meta)
			. $this->segment(0xED, "Photoshop 3.0\0" . $block) . $icc,
		);
		$jpeg = TJPEG::fromString($bytes);
		self::assertSame('A. Photographer', $jpeg->getEXIF()->getValueByName('Artist'));
		self::assertCount(2, $jpeg->getPhotoshopIRB()->getResources(), 'a resource with no pad byte does not hide the one after it');
		self::assertSame('hi', $jpeg->getIPTC()[TIPTCTags::Headline]);
		self::assertSame($profile, $jpeg->getICCProfile());
		self::assertSame($bytes, $jpeg->toBinary());

		// Set to what it already is, a carrier still composes the same and is still written as read.
		$jpeg->setEXIF($jpeg->getEXIF());
		$jpeg->setPhotoshopIRB($jpeg->getPhotoshopIRB());
		$jpeg->setICCProfile($profile);
		self::assertSame($bytes, $jpeg->toBinary());

		// One that is changed is written as it composes, and the others as they were read.
		$jpeg->getEXIF()->setValueByName('Artist', 'Somebody Else');
		$out = $jpeg->toBinary();
		self::assertStringNotContainsString("\xAA\xBB\xCC\xDD", $out);
		self::assertStringContainsString($this->segment(0xE3, TEXIF::MetaSignature . $meta) . $this->segment(0xED, "Photoshop 3.0\0" . $block) . $icc, $out);
		self::assertSame('Somebody Else', TJPEG::fromString($out)->getEXIF()->getValueByName('Artist'));

		$jpeg = TJPEG::fromString($bytes);
		$jpeg->getMeta()->setValueByName('Make', 'YYY');
		$iptc = $jpeg->getIPTC();
		$iptc[TIPTCTags::Headline] = 'hello';
		$jpeg->setIPTC($iptc);
		$jpeg->setICCProfile($profile . '!');
		$out = $jpeg->toBinary();
		self::assertStringContainsString($this->segment(0xE1, TEXIF::ExifSignature . $tiff), $out);
		$round = TJPEG::fromString($out);
		self::assertSame(['YYY', 'hello', $profile . '!'], [$round->getMeta()->getValueByName('Make'), $round->getIPTC()[TIPTCTags::Headline], $round->getICCProfile()]);
		self::assertCount(2, $round->getPhotoshopIRB()->getResources());
	}
}

/** A JPEG that cuts an ICC profile into short segments, so a profile of too many is a small one. */
class TShortIccJpeg extends TJPEG
{
	protected const ICC_CHUNK_SIZE = 16;
}
