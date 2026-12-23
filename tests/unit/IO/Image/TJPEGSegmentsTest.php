<?php

use Prado\Exceptions\TInvalidDataValueException;
use Prado\Exceptions\TIOException;
use Prado\IO\Image\ICC\TICCProfile;
use Prado\IO\Image\Meta\JUMBF\TJUMBFBox;
use Prado\IO\Image\Meta\TEXIF;
use Prado\IO\Image\Meta\TIPTC;
use Prado\IO\Image\Meta\TIPTCTags;
use Prado\IO\Image\Meta\TJFIF;
use Prado\IO\Image\Meta\TJFXX;
use Prado\IO\Image\Meta\TPictureInfo;
use Prado\IO\Image\Meta\TXMP;
use Prado\IO\Image\TConformanceCategory;
use Prado\IO\Image\TIFF\TTIFFDataType;
use Prado\IO\Image\TImageGraphics;
use Prado\IO\Image\TImageGraphicsMode;
use Prado\IO\Image\TJPEG;
use Prado\IO\Image\TPhotoshop8BIM;
use Prado\IO\Image\TPrivacyCategory;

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

	public function testMarkerWalkKeepsTheBytesBetweenSegmentsAndStandaloneMarkers()
	{
		// Bytes that are no marker are stepped over, and kept where they lay: a reader
		// that skipped them wrote the file back without them.
		$bytes = "\xFF\xD8" . "\x00\x00" . substr($this->minimalJpeg(), 2);
		$padded = TJPEG::fromString($bytes);
		self::assertSame(24, $padded->getWidth());
		self::assertSame(16, $padded->getHeight());
		self::assertSame([[0, 'gap', "\x00\x00", [2, 2]], [TJPEG::SOF0, 'raw', substr(self::SOF, 4), [4, 13]]], array_map(array_values(...), $padded->getSegments()));
		self::assertSame(bin2hex($bytes), bin2hex($padded->toBinary()));

		// So is a standalone marker (no length field, no payload), fill bytes before it and all.
		$bytes = $this->minimalJpeg("\xFF\xFF\x01" . "\xFF\xD0" . 'xy' . "\xFF\x00");
		$standalone = TJPEG::fromString($bytes);
		self::assertSame(24, $standalone->getWidth());
		self::assertSame(16, $standalone->getHeight());
		self::assertSame(['gap', 'raw'], array_column($standalone->getSegments(), 'kind'));
		self::assertSame(bin2hex($bytes), bin2hex($standalone->toBinary()));

		// A scrub is told of them, and removes them only with what is of no known purpose.
		self::assertSame(['bytes between the segments' => '1 run, 9 bytes: bytes that are no segment, and markers that take none, which a reader skips'], $standalone->getUnreadData());
		self::assertSame(0, $standalone->clearPrivateData(TPrivacyCategory::All & ~TPrivacyCategory::UnknownBlock));
		self::assertSame(bin2hex($bytes), bin2hex($standalone->toBinary()));
		self::assertSame(1, $standalone->clearPrivateData());
		self::assertSame([], $standalone->getUnreadData());
		self::assertSame(bin2hex($this->minimalJpeg()), bin2hex($standalone->toBinary()));
	}

	public function testTruncatedSegmentHeaderStopsTheWalk()
	{
		// An APP0 marker with no room for its length field: the walk stops there, and the
		// two bytes are kept as the last of the file, by either reader.
		foreach ([TJPEG::fromString("\xFF\xD8\xFF\xE0"), TJPEG::fromStreamLazy(TestIOHelper::dataResource("\xFF\xD8\xFF\xE0"))] as $jpeg) {
			self::assertNull($jpeg->getWidth());
			self::assertNull($jpeg->getHeight());
			self::assertSame([['marker' => 0, 'kind' => 'gap', 'payload' => "\xFF\xE0", 'read' => [2, 2]]], $jpeg->getSegments());
			self::assertSame('', $jpeg->getScan());
			self::assertSame(0, $jpeg->getTrailingLength());
			self::assertSame(bin2hex("\xFF\xD8\xFF\xE0"), bin2hex($jpeg->toBinary()));
		}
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

	public function testExtendedXmpFragmentTooShortIsNotReadAndIsKept()
	{
		// An extension segment shorter than the digest/length/offset header carries nothing,
		// whether or not a main packet is waiting for an extension.  It is no part of what
		// is read, and stays in the file as the segment it is.
		$payload = TJPEG::XMP_EXTENSION_IDENTIFIER . 'tooshort';
		$bytes = $this->minimalJpeg($this->segment(TJPEG::APP1, $payload));
		$jpeg = TJPEG::fromString($bytes);
		self::assertNull($jpeg->getXmpText());
		self::assertNull($jpeg->getXMP());
		self::assertSame('raw', $jpeg->getSegments()[0]['kind']);
		self::assertSame(bin2hex($bytes), bin2hex($jpeg->toBinary()));

		$main = $this->mainNaming(str_repeat('A', 32));
		$bytes = $this->minimalJpeg($main . $this->segment(TJPEG::APP1, $payload));
		$jpeg = TJPEG::fromString($bytes);
		self::assertSame(str_repeat('A', 32), $jpeg->getXMP()?->getProperty(TXMP::NS_NOTE, 'HasExtendedXMP'));
		self::assertSame(bin2hex($bytes), bin2hex($jpeg->toBinary()));
		self::assertSame(['XMP segments not read'], array_keys($jpeg->getUnreadData()));
	}

	public function testExtendedXmpUnparsablePacketIsNotReadAndIsKept()
	{
		// A well-formed extension header, named by the main packet and complete, whose
		// reassembled body is not an XMP packet.
		$body = 'not xml at all';
		$payload = TJPEG::XMP_EXTENSION_IDENTIFIER . str_repeat('A', 32)
			. pack('N', strlen($body)) . pack('N', 0) . $body;
		$main = $this->mainNaming(str_repeat('A', 32));
		$bytes = $this->minimalJpeg($main . $this->segment(TJPEG::APP1, $payload));
		$jpeg = TJPEG::fromString($bytes);
		self::assertSame(str_repeat('A', 32), $jpeg->getXMP()?->getProperty(TXMP::NS_NOTE, 'HasExtendedXMP'));
		self::assertSame(bin2hex($bytes), bin2hex($jpeg->toBinary()));

		// It is an unread carrier, and goes with them.
		self::assertSame(['XMP segments not read'], array_keys($jpeg->getUnreadData()));
		self::assertSame(1, $jpeg->clearPrivateData(TPrivacyCategory::UnreadCarrier));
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

	public function testAnExtendedPacketIsWrittenAsItWasReadWhileItIsTheTextThatWasRead()
	{
		$xmp = TXMP::blank();
		$xmp->setProperty(TXMP::NS_DC, 'title', 'Extended Title');
		$text = $xmp->toPacketText(false);
		$digest = strtoupper(md5($text));
		$main = $this->mainNaming($digest);
		$extension = TJPEG::XMP_EXTENSION_IDENTIFIER . $digest . pack('N', strlen($text)) . pack('N', 0) . $text;
		$bytes = $this->minimalJpeg($main . $this->segment(TJPEG::APP1, $extension));
		foreach ($this->readers() as $name => $read) {
			$jpeg = $read($bytes);
			$merged = (string) $jpeg->getXmpText();
			self::assertSame(bin2hex($bytes), bin2hex($this->written($jpeg)), $name);

			// With no packet, or another, the segments the packet came in are not written.
			$jpeg->setXmpText(null);
			self::assertSame(bin2hex($this->minimalJpeg()), bin2hex($this->written($jpeg)), $name);
			$jpeg->setXmpText(str_replace('Extended Title', 'Another Title', $merged));
			$other = $this->written($jpeg);
			self::assertStringContainsString('Another Title', $other, $name);
			self::assertStringNotContainsString(TJPEG::XMP_EXTENSION_IDENTIFIER, $other, $name);

			// The text that was read, set again, is that packet again.  It is told by a
			// fingerprint taken when the packet was first replaced: a copy of it kept for
			// the comparison was the packet held a second time.
			$jpeg->setXmpText($merged);
			self::assertSame(bin2hex($bytes), bin2hex($this->written($jpeg)), $name);
		}

		// Segments handed over outside a parse hold their own bytes, and the extension is
		// read from them as it is from the bytes of a file.  There being no file to write
		// them from, the packet is written as it composes: short enough, in one segment.
		$built = new TVendorJpeg();
		$built->ingest([[TJPEG::APP1, substr($main, 4)], [TJPEG::APP1, $extension]]);
		self::assertSame(['Extended Title'], $built->getXMP()?->getProperty(TXMP::NS_DC, 'title'));
		self::assertSame(bin2hex("\xFF\xD8" . $this->segment(TJPEG::APP1, TJPEG::XMP_IDENTIFIER . $built->getXmpText())), bin2hex($built->toBinary()));
	}

	public function testExtendedXmpWithNoMainPacketToNameItIsNotRead()
	{
		$xmp = TXMP::blank();
		$xmp->setProperty(TXMP::NS_DC, 'title', 'Left Behind');
		$text = $xmp->toPacketText(false);
		$chunk = TJPEG::XMP_EXTENSION_IDENTIFIER . strtoupper(md5($text))
			. pack('N', strlen($text)) . pack('N', 0) . $text;

		$bytes = $this->minimalJpeg($this->segment(TJPEG::APP1, $chunk));
		foreach ([TJPEG::fromString($bytes), TJPEG::fromStreamLazy(TestIOHelper::dataResource($bytes))] as $jpeg) {
			self::assertNull($jpeg->getXMP());
			// What no packet names is not read, and a file that was only read is written as
			// it was: a report says the packet is there, and a scrub of everything removes it.
			self::assertSame(bin2hex($bytes), bin2hex($jpeg->toBinary()));
			self::assertSame(['XMP segments not read'], array_keys($jpeg->getUnreadData()));
			self::assertSame(0, $jpeg->clearPrivateData(TPrivacyCategory::Location | TPrivacyCategory::Description));
			self::assertStringContainsString('Left Behind', $jpeg->toBinary());
			self::assertSame(1, $jpeg->clearPrivateData());
			self::assertStringNotContainsString('Left Behind', $jpeg->toBinary());
			self::assertSame([], $jpeg->getUnreadData());
		}
	}

	public function testJumbfFragmentTooShortIsNoBoxAndIsKept()
	{
		// An APP11 that is box-signed but shorter than the instance/sequence/box header.
		$bytes = $this->minimalJpeg($this->segment(TJPEG::APP11, TJPEG::JUMBF_IDENTIFIER . "\x00\x01\x00\x00"));
		$jpeg = TJPEG::fromString($bytes);
		self::assertSame([], $jpeg->getJumbfBoxes());
		self::assertSame('raw', $jpeg->getSegments()[0]['kind']);
		self::assertSame(bin2hex($bytes), bin2hex($jpeg->toBinary()));
		self::assertSame(['application segments of unknown purpose'], array_keys($jpeg->getUnreadData()));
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

	public function testAThumbnailInNoFormOfItsOwnIsNotSaidToBeWritten()
	{
		// It was written as nothing, and the caller told that nothing was what it took.
		$jfxx = new TJFXX();
		$jfxx->setThumbnail('jpeg bytes', true);
		$jfxx->setFormat(TJFXX::JPEG_THUMB);
		$target = TestIOHelper::memoryResource();
		self::assertSame([16, "JFXX\0\x10jpeg bytes"], [$jfxx->writeTo($target), TestIOHelper::contents($target)]);
		$jfxx->setFormat(0x7F);
		$this->expectException(TInvalidDataValueException::class);
		$this->expectExceptionMessage('A JFXX thumbnail of format 0x7F is in no form a JFXX segment has.');
		$jfxx->writeTo($target);
	}

	public function testAnIccProfileOfMoreSegmentsThanTheirCountCanStateIsRefused()
	{
		// Each segment states its number and the count of them in one byte.  A profile of
		// 256 segments was written numbered 1/0 to 0/0, which no reader can put together.
		$jpeg = TShortIccJpeg::fromString($this->jpegBytes());
		$jpeg->setICCProfile(str_repeat('p', 255 * 16));
		self::assertSame(str_repeat('p', 255 * 16), TJPEG::fromString($jpeg->toBinary())->getICCProfile());
		$written = $jpeg->toBinary();
		try {
			$jpeg->setICCProfile(str_repeat('p', 255 * 16 + 1));
			self::fail('A profile of 256 segments was taken.');
		} catch (TIOException $e) {
			self::assertStringContainsString('in 255 segments', $e->getMessage());
		}
		self::assertSame(bin2hex($written), bin2hex($jpeg->toBinary()), 'the refusal changed nothing');
	}

	public function testASetterRefusesWhatNoSegmentCanHold()
	{
		// Each was taken and the next write failed on it: what a setter accepts, the write
		// has to take.  Refused, the file is as it was.
		$jpeg = TJPEG::fromString($this->minimalJpeg());
		$before = $jpeg->toBinary();
		$jfif = TJFIF::parse("JFIF\0\x01\x02\x00\x00\x01\x00\x01\x96\x96" . str_repeat("\x01", 3 * 150 * 150));
		$jfxx = new TJFXX();
		$jfxx->setFormat(TJFXX::JPEG_THUMB);
		$jfxx->setThumbnail(str_repeat('j', 65534));
		$form = new TJFXX();
		$form->setFormat(0x7F);
		$info = new TPictureInfo();
		$info->setHeader('[picture info]');
		$info->setText(str_repeat('i', 65534));
		$exif = new TEXIF();
		$exif->getExifIfd(true)->setTagValues(0x927C, TTIFFDataType::Undefined, str_repeat('m', 65534));
		$meta = new TEXIF();
		$meta->setIsMeta(true);
		$meta->getExifIfd(true)->setTagValues(0x927C, TTIFFDataType::Undefined, str_repeat('m', 65534));
		$refused = [
			'a comment' => [fn () => $jpeg->setComment(str_repeat('c', 65534)), TIOException::class],
			'a JFIF thumbnail' => [fn () => $jpeg->setJFIF($jfif), TIOException::class],
			'a JFXX thumbnail' => [fn () => $jpeg->setJFXX($jfxx), TIOException::class],
			'a JFXX thumbnail in no form' => [fn () => $jpeg->setJFXX($form), TInvalidDataValueException::class],
			'picture information' => [fn () => $jpeg->setPictureInfo($info), TIOException::class],
			'an Exif block' => [fn () => $jpeg->setEXIF($exif), TIOException::class],
			'a Meta block' => [fn () => $jpeg->setMeta($meta), TIOException::class],
			'boxes past their numbers' => [fn () => $jpeg->setJumbfBoxes(array_fill(0, TJPEG::MaxJumbfBoxes + 1, new TJUMBFBox('jumb'))), TIOException::class],
		];
		foreach ($refused as $what => [$set, $class]) {
			try {
				$set();
				self::fail("$what was taken");
			} catch (TIOException|TInvalidDataValueException $e) {
				self::assertInstanceOf($class, $e, $what);
			}
			self::assertSame(bin2hex($before), bin2hex($jpeg->toBinary()), "$what: the refusal changed nothing");
		}

		// What a segment does hold is taken and written.
		$jpeg->setComment(str_repeat('c', TJPEG::MaxSegmentPayload));
		self::assertSame(TJPEG::MaxSegmentPayload, strlen((string) TJPEG::fromString($jpeg->toBinary())->getComment()));
	}

	public function testABlockOrPictureInformationThatWouldNotReadBackAsGivenIsRefused()
	{
		// A block under the Exif signature given to setMeta() was written under it and read
		// back as the file's Exif; one under the Meta signature given to setEXIF() the other
		// way about.  Picture information with no header and a text that does not open with
		// Type= was written and not read back at all.
		$jpeg = TJPEG::fromString($this->minimalJpeg());
		$before = $jpeg->toBinary();
		$exif = new TEXIF();
		$exif->setValueByName('Artist', 'A. Name');
		$meta = clone $exif;
		$meta->setIsMeta(true);
		$info = new TPictureInfo();
		$info->setText("Camera=X\r\n");
		$refused = [];
		foreach (['an Exif block to setMeta()' => fn () => $jpeg->setMeta($exif), 'a Meta block to setEXIF()' => fn () => $jpeg->setEXIF($meta), 'picture information under no header' => fn () => $jpeg->setPictureInfo($info)] as $what => $call) {
			try {
				$call();
				$refused[$what] = 'taken';
			} catch (TInvalidDataValueException $e) {
				$refused[$what] = 'refused';
			}
		}
		self::assertSame(['an Exif block to setMeta()' => 'refused', 'a Meta block to setEXIF()' => 'refused', 'picture information under no header' => 'refused'], $refused);
		self::assertSame(bin2hex($before), bin2hex($jpeg->toBinary()));

		// Each where it belongs is written and read back.
		$jpeg->setEXIF($exif);
		$jpeg->setMeta($meta);
		$info->setText("Type=X\r\n");
		$jpeg->setPictureInfo($info);
		$read = TJPEG::fromString($jpeg->toBinary());
		self::assertSame(['A. Name', 'A. Name', "Type=X\r\n"], [$read->getEXIF()?->getValueByName('Artist'), $read->getMeta()?->getValueByName('Artist'), $read->getPictureInfo()?->getText()]);
	}

	/**
	 * Builds the TIFF of an Exif block a few bytes under what a segment holds, whose odd
	 * values lie without the pad byte a fresh layout gives each: laid out again, it is
	 * longer than a segment holds.
	 * @return string The TIFF bytes.
	 */
	private function tightExif(): string
	{
		$entries = [];
		for ($i = 0; $i < 150; $i++) {
			$entries[] = [0xC100 + $i, 2, 5, sprintf('V%03d', $i) . "\0"];
		}
		$entries[] = [0x0132, 2, 20, "2026:01:02 03:04:05\0"];
		$entries[] = [0xCF00, 7, 0, ''];
		$fill = 65520 - (8 + 2 + 12 * count($entries) + 4 + 5 * 150 + 20);
		$entries[count($entries) - 1] = [0xCF00, 7, $fill, str_repeat('Z', $fill)];
		$at = 8 + 2 + 12 * count($entries) + 4;
		$directory = pack('v', count($entries));
		$values = '';
		foreach ($entries as [$tag, $type, $count, $bytes]) {
			$directory .= pack('vvVV', $tag, $type, $count, $at + strlen($values));
			$values .= $bytes;
		}
		return 'II' . pack('vV', 42, 8) . $directory . pack('V', 0) . $values;
	}

	public function testAnExifBlockACleaningWouldLeaveTooLongIsRefusedAndTheFileLeftAsItWas()
	{
		// A scrub or a correction counted its change, and then no write of the file could
		// be made.  The block as it was read is still taken back, being written as the
		// segment it came in; changed, it is refused, and the file holds what it held.
		$file = $this->minimalJpeg($this->segment(TJPEG::APP1, TEXIF::ExifSignature . $this->tightExif()));
		foreach ($this->readers() as $how => $read) {
			$jpeg = $read($file);
			$jpeg->setEXIF($jpeg->getEXIF());
			self::assertSame(bin2hex($file), bin2hex($this->written($jpeg)), "$how: the block as it was read is taken back");
			foreach (['a scrub' => fn () => $jpeg->clearPrivateData(TPrivacyCategory::Timestamp), 'a correction' => fn () => $jpeg->conform(TConformanceCategory::Required)] as $what => $change) {
				try {
					$change();
					self::fail("$what of a block it leaves too long was counted, $how");
				} catch (TIOException $e) {
					self::assertStringContainsString('at most 65533 bytes', $e->getMessage(), "$what, $how");
				}
				self::assertSame('2026:01:02 03:04:05', $jpeg->getEXIF()->getValueByName('DateTime'), "$what, $how");
				self::assertSame(bin2hex($file), bin2hex($this->written($jpeg)), "$what, $how: the file is as it was");
			}
		}

		// So is a second copy, cleaned where it lies.
		$first = new TEXIF();
		$first->setValueByName('Artist', 'first');
		$file = $this->minimalJpeg($this->segment(TJPEG::APP1, $first->toSegment()) . $this->segment(TJPEG::APP1, TEXIF::ExifSignature . $this->tightExif()));
		$jpeg = TJPEG::fromString($file);
		try {
			$jpeg->clearPrivateData(TPrivacyCategory::Timestamp);
			self::fail('the cleaning of a copy it leaves too long was counted');
		} catch (TIOException $e) {
			self::assertStringContainsString('at most 65533 bytes', $e->getMessage());
		}
		self::assertSame(bin2hex($file), bin2hex($jpeg->toBinary()));

		// And a Kodak Meta block, read again from its own segment.
		$file = $this->minimalJpeg($this->segment(TJPEG::APP3, TEXIF::MetaSignature . $this->tightExif()));
		$jpeg = TJPEG::fromString($file);
		try {
			$jpeg->clearPrivateData(TPrivacyCategory::Timestamp);
			self::fail('the cleaning of a Meta block it leaves too long was counted');
		} catch (TIOException $e) {
			self::assertStringContainsString('at most 65533 bytes', $e->getMessage());
		}
		self::assertSame('2026:01:02 03:04:05', $jpeg->getMeta()->getValueByName('DateTime'));
		self::assertSame(bin2hex($file), bin2hex($jpeg->toBinary()));
	}

	public function testARecordSetLongerThanASegmentIsWrittenOverSeveral()
	{
		// A set with no Photoshop block to carry it was written as one segment, and one of
		// more text than a segment holds could be set and never written.  It is written as
		// the block a JPEG keeps one in, spread over the segments it needs.
		$datasets = '';
		for ($i = 0; $i < 1000; $i++) {
			$datasets .= $this->iimRecord(0x19, str_pad("k$i-", 64, 'x'));
		}
		$iptc = TIPTC::parse($datasets);
		$jpeg = TJPEG::fromString($this->minimalJpeg());
		$jpeg->setIPTC($iptc);
		$out = $jpeg->toBinary();
		foreach ($this->readers() as $how => $read) {
			$round = $read($out);
			self::assertGreaterThan(1, count(array_keys(array_column($round->getSegments(), 'kind'), 'irb')), $how);
			self::assertCount(1000, $round->getIPTC()[TIPTCTags::Keywords], $how);
			self::assertSame(bin2hex($out), bin2hex($this->written($round)), $how);
		}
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

	public function testTheRecordSetOfAPhotoshopBlockThatIsSetIsWritten()
	{
		// A block given to setPhotoshopIRB() had the record set it holds dropped for the
		// file's own, here none, where PNG and TIFF write the set the block holds.
		$iptc = new TIPTC();
		$iptc[TIPTCTags::CaptionAbstract] = 'A caption';
		$irb = new \Prado\IO\Image\TPhotoshopIRB();
		$irb->setIPTC($iptc);
		$irb->setResource(new \Prado\IO\Image\TPhotoshopResource(0x040B, 'http://example.test/'));
		$jpeg = TJPEG::fromString($this->minimalJpeg());
		$jpeg->setPhotoshopIRB($irb);
		$read = TJPEG::fromString($jpeg->toBinary());
		self::assertSame(['A caption', 'http://example.test/'], [$read->getIPTC()?->offsetGet(TIPTCTags::CaptionAbstract), $read->getPhotoshopIRB()?->getResource(0x040B)?->getData()]);

		// The block the file holds, given again, keeps the set the file has.
		$read->setIPTC(null);
		$read->setPhotoshopIRB($read->getPhotoshopIRB());
		self::assertNull(TJPEG::fromString($read->toBinary())->getIPTC());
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
			// Not read, and not lost by a write that changed nothing: it is reported, and
			// goes with what is unread.
			self::assertStringContainsString('From The Extension', $jpeg->toBinary());
			self::assertSame(['XMP segments not read'], array_keys($jpeg->getUnreadData()));
			$jpeg->clearPrivateData(TPrivacyCategory::UnreadCarrier);
			self::assertStringNotContainsString('From The Extension', $jpeg->toBinary());
			self::assertSame(['Main Title'], TJPEG::fromString($jpeg->toBinary())->getXMP()?->getProperty(TXMP::NS_DC, 'title'));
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

	public function testAnExtendedPacketThatHoldsMoreThanItIsReadAsIsWrittenAfreshByAScrub()
	{
		// The main packet and its extension are written as they were read while the packet
		// is unchanged.  What they held that the merged packet does not -- a comment, an
		// instruction or an element that is no property in the extension, a property both
		// held of which one is read -- was in the file after a full scrub, and no report
		// named it.
		$open = '<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">'
			. '<rdf:Description rdf:about="" xmlns:tiff="http://ns.adobe.com/tiff/1.0/">';
		$close = '</rdf:Description></rdf:RDF></x:xmpmeta>';
		$extensions = [
			'a comment' => $open . '<tiff:ResolutionUnit>2</tiff:ResolutionUnit>' . $close . '<!--SECRET-->',
			'an instruction' => '<?note SECRET?>' . $open . '<tiff:ResolutionUnit>2</tiff:ResolutionUnit>' . $close,
			'an element of no property' => $open . '<tiff:ResolutionUnit>2</tiff:ResolutionUnit></rdf:Description><other>SECRET</other></rdf:RDF></x:xmpmeta>',
			'a property twice' => $open . '<tiff:ResolutionUnit>2</tiff:ResolutionUnit><tiff:ResolutionUnit>SECRET</tiff:ResolutionUnit>' . $close,
			'a property of the main packet' => $open . '<tiff:Orientation>1</tiff:Orientation><tiff:ResolutionUnit>2</tiff:ResolutionUnit>' . $close,
		];
		$found = [];
		foreach ($extensions as $what => $text) {
			$digest = strtoupper(md5($text));
			$main = TXMP::blank();
			$main->setProperty(TXMP::NS_NOTE, 'HasExtendedXMP', $digest);
			$main->setProperty(TXMP::NS_TIFF, 'Orientation', $what === 'a property of the main packet' ? 'SECRET' : '1');
			$file = $this->minimalJpeg($this->segment(TJPEG::APP1, TJPEG::XMP_IDENTIFIER . $main->toPacketText(false))
				. $this->segment(TJPEG::APP1, TJPEG::XMP_EXTENSION_IDENTIFIER . $digest . pack('N', strlen($text)) . pack('N', 0) . $text));
			$jpeg = TJPEG::fromString($file);
			$unread = array_keys($jpeg->getUnreadData());
			$removed = $jpeg->clearPrivateData();
			$out = $jpeg->toBinary();
			$found[$what] = [$unread, $removed, str_contains($out, 'SECRET'), TJPEG::fromString($out)->getXMP()?->getProperty(TXMP::NS_TIFF, 'ResolutionUnit'), TJPEG::fromString($out)->clearPrivateData()];
		}
		$cleaned = [['XMP segments not merged whole'], 1, false, '2', 0];
		self::assertSame(array_fill_keys(array_keys($extensions), $cleaned), $found);

		// What the two hold is the packet they are read as, laid out with the white space
		// other writers put between properties: nothing is said of them.
		$text = $open . "\n\t<tiff:ResolutionUnit>2</tiff:ResolutionUnit>\n" . $close;
		$main = $this->mainNaming(strtoupper(md5($text)));
		$file = $this->minimalJpeg($main . $this->segment(TJPEG::APP1, TJPEG::XMP_EXTENSION_IDENTIFIER . strtoupper(md5($text)) . pack('N', strlen($text)) . pack('N', 0) . $text));
		$jpeg = TJPEG::fromString($file);
		self::assertSame([[], 0, bin2hex($file)], [$jpeg->getUnreadData(), $jpeg->clearPrivateData(), bin2hex($jpeg->toBinary())]);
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

	public function testANewBoxIsNumberedPastTheBoxesThatWereNotRead()
	{
		// Two segments under one number make no box and stay as they are.  The boxes that
		// were read were numbered again from one when a box was added, and the first of them
		// took the number of the two: read back, it was joined with them and lost.
		$segment = fn (TJUMBFBox $box, int $number): string => $this->segment(0xEB, 'JP' . pack('nN', $number, 1) . $box->toBinary());
		$file = $this->minimalJpeg($segment(TJUMBFBox::json('broken', '{"a":1}'), 1) . $segment(TJUMBFBox::json('broken', '{"a":1}'), 1) . $segment(TJUMBFBox::json('sound', '{"b":2}'), 2));
		$jpeg = TJPEG::fromString($file);
		$jpeg->setJumbfBoxes([...$jpeg->getJumbfBoxes(), TJUMBFBox::json('added', '{}')]);
		$labels = static fn (TJPEG $image): array => array_map(static fn (TJUMBFBox $box): ?string => $box->getLabel(), $image->getJumbfBoxes());
		self::assertSame(['sound', 'added'], $labels(TJPEG::fromString($jpeg->toBinary())));

		// The numbers the segments not read hold count against the numbers a file has.
		$refused = 'taken';
		try {
			$jpeg->setJumbfBoxes(array_fill(0, TJPEG::MaxJumbfBoxes, TJUMBFBox::json('box', '{}')));
		} catch (TIOException $e) {
			$refused = 'refused';
		}
		self::assertSame(['refused', ['sound', 'added']], [$refused, $labels($jpeg)]);
	}

	public function testTruncatedJfifSegmentIsNotReadAndIsKept()
	{
		// The APP0 carries the JFIF identifier but stops before the density fields.
		$bytes = $this->minimalJpeg($this->segment(TJPEG::APP0, TJFIF::IDENTIFIER . "\x01\x01\x00"));
		$jpeg = TJPEG::fromString($bytes);
		self::assertNull($jpeg->getJFIF());
		self::assertSame('raw', $jpeg->getSegments()[0]['kind']);

		// It is no JFIF and is not written from one: the segment stays as it came, where a
		// report names it and a scrub of what is unread removes it.
		self::assertSame(bin2hex($bytes), bin2hex($jpeg->toBinary()));
		self::assertSame(['JFIF segments not read'], array_keys($jpeg->getUnreadData()));
		self::assertSame(1, $jpeg->clearPrivateData(TPrivacyCategory::UnreadCarrier));
		self::assertSame(bin2hex($this->minimalJpeg()), bin2hex($jpeg->toBinary()));

		// A complete APP0 is re-emitted from the parsed object.
		$intact = TJPEG::fromString($this->jpegBytes());
		self::assertNotNull($intact->getJFIF());
		self::assertStringContainsString(TJFIF::IDENTIFIER, $intact->toBinary());
	}

	public function testTruncatedJfxxSegmentIsNotReadAndIsKept()
	{
		// The APP0 carries the JFXX identifier and not one byte more.
		$bytes = $this->minimalJpeg($this->segment(TJPEG::APP0, TJFXX::IDENTIFIER));
		$jpeg = TJPEG::fromString($bytes);
		self::assertNull($jpeg->getJFXX());
		self::assertSame('raw', $jpeg->getSegments()[0]['kind']);
		self::assertSame(bin2hex($bytes), bin2hex($jpeg->toBinary()));
		self::assertSame(['JFIF segments not read'], array_keys($jpeg->getUnreadData()));
	}

	public function testMalformedLegacyIptcSegmentIsNotReadAndIsKept()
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
		self::assertSame('raw', $jpeg->getSegments()[0]['kind']);
		self::assertSame(bin2hex($bytes), bin2hex($jpeg->toBinary()));
		self::assertSame(['IPTC segments not read'], array_keys($jpeg->getUnreadData()));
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

		// Only read, the file is written as it was, the older form and all.
		self::assertSame(bin2hex($this->minimalJpeg($this->legacyIptc('First') . $second)), bin2hex($jpeg->toBinary()));

		// Once it is changed, the set is written as a Photoshop block; the second segment is
		// still the second, not promoted to the file's set by the first having changed form.
		$jpeg->getIPTC()[TIPTCTags::Keywords] = 'added';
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

	public function testAnOlderFormBlockThatHoldsMoreThanTheRecordSetIsThePhotoshopBlock()
	{
		// A Photoshop 2.5 block was read as its record set alone: the resources beside it
		// went with the first write of the set, and no scrub by category reached them.
		$resource = static fn (int $id, string $data): string => '8BIM' . pack('n', $id) . "\0\0" . pack('N', strlen($data)) . $data . (strlen($data) & 1 ? "\0" : '');
		$block = "Photoshop 2.5\x00"
			. $resource(0x0404, $this->iimRecord(0x50, 'SECRET-byline') . $this->iimRecord(0x5A, 'SECRET-city'))
			. $resource(0x03ED, pack('nnnnnnnn', 300, 0, 1, 1, 300, 0, 1, 1))
			. $resource(0x040B, 'http://example.com/SECRET-url');
		$file = $this->minimalJpeg($this->segment(TJPEG::APP13, $block));
		foreach ($this->readers() as $how => $read) {
			$jpeg = $read($file);
			self::assertSame([0x0404, 0x03ED, 0x040B], array_map(static fn ($each): int => $each->getId(), $jpeg->getPhotoshopIRB()->getResources()), $how);
			self::assertSame('SECRET-city', $jpeg->getIPTC()[TIPTCTags::City], $how);
			self::assertSame([], $jpeg->getUnreadData(), $how);
			self::assertSame(bin2hex($file), bin2hex($this->written($jpeg)), "$how: only read, it is written as it was");

			// A scrub of the place keeps the address and the resolution.
			self::assertGreaterThan(0, $jpeg->clearPrivateData(TPrivacyCategory::Location), $how);
			$round = TJPEG::fromString($this->written($jpeg));
			self::assertSame([0x0404, 0x03ED, 0x040B], array_map(static fn ($each): int => $each->getId(), $round->getPhotoshopIRB()->getResources()), $how);
			self::assertNull($round->getIPTC()[TIPTCTags::City], $how);
			self::assertSame(['SECRET-byline'], $round->getIPTC()[TIPTCTags::ByLine], $how);

			// And a scrub of the author reaches the address.
			$jpeg = $read($file);
			self::assertGreaterThan(0, $jpeg->clearPrivateData(TPrivacyCategory::Author), $how);
			$out = $this->written($jpeg);
			self::assertStringNotContainsString('SECRET-url', $out, $how);
			self::assertStringNotContainsString('SECRET-byline', $out, $how);
			self::assertStringContainsString('SECRET-city', $out, $how);
		}

		// A set given in its place keeps the other resources.
		$jpeg = TJPEG::fromString($file);
		$iptc = new TIPTC();
		$iptc[TIPTCTags::City] = 'Oslo';
		$jpeg->setIPTC($iptc);
		$round = TJPEG::fromString($jpeg->toBinary());
		self::assertSame('Oslo', $round->getIPTC()[TIPTCTags::City]);
		self::assertCount(3, $round->getPhotoshopIRB()->getResources());
	}

	public function testAPhotoshop25SegmentUnderAdobesNameIsTheOlderForm()
	{
		// Photoshop 2.5 named its segment `Adobe_Photoshop2.5:`, and ExifTool reads it as the
		// Photoshop block, the resources a few bytes after the name.  It was a segment of
		// no known purpose here: kept by a scrub of the place it held, and its record set
		// never read.
		$resource = static fn (int $id, string $data): string => '8BIM' . pack('n', $id) . "\0\0" . pack('N', strlen($data)) . $data . (strlen($data) & 1 ? "\0" : '');
		$set = $resource(0x0404, $this->iimRecord(0x50, 'SECRET-byline') . $this->iimRecord(0x5A, 'SECRET-city'));
		$url = $resource(0x040B, 'http://example.com/SECRET-url');
		foreach (['the set alone' => ['Adobe_Photoshop2.5:' . $set, []], 'with more, after a header' => ['Adobe_Photoshop2.5:' . str_repeat("\0", 8) . $set . $url, [0x0404, 0x040B]]] as $case => [$payload, $ids]) {
			$file = $this->minimalJpeg($this->segment(TJPEG::APP13, $payload));
			foreach ($this->readers() as $how => $read) {
				$jpeg = $read($file);
				self::assertSame(['SECRET-city', []], [$jpeg->getIPTC()[TIPTCTags::City], $jpeg->getUnreadData()], "$case, $how");
				self::assertSame($ids, array_map(static fn ($each): int => $each->getId(), $jpeg->getPhotoshopIRB()?->getResources() ?? []), "$case, $how");
				self::assertSame(bin2hex($file), bin2hex($this->written($jpeg)), "$case, $how: only read, it is written as it was");
				self::assertGreaterThan(0, $jpeg->clearPrivateData(TPrivacyCategory::Location | TPrivacyCategory::Author), "$case, $how");
				$out = $this->written($jpeg);
				self::assertSame([0, 0, 0], [substr_count($out, 'SECRET-city'), substr_count($out, 'SECRET-byline'), substr_count($out, 'SECRET-url')], "$case, $how");
				self::assertSame([], TJPEG::fromString($out)->getUnreadData(), "$case, $how");
			}
		}

		// One that does not read is a carrier nothing reads, and so is one with no record
		// set, which is read only as a part of the file's block.
		$cut = $this->minimalJpeg($this->segment(TJPEG::APP13, 'Adobe_Photoshop2.5:8BIM' . pack('n', 0x0404) . "\0\0" . pack('N', 999) . 'SECRET-cut')
			. $this->segment(TJPEG::APP13, 'Adobe_Photoshop2.5:' . $url));
		$jpeg = TJPEG::fromString($cut);
		self::assertSame(['IPTC segments not read', 'Photoshop segments not read'], array_keys($jpeg->getUnreadData()));
		self::assertSame(0, $jpeg->clearPrivateData(TPrivacyCategory::Author | TPrivacyCategory::UnknownBlock));
		self::assertSame(2, $jpeg->clearPrivateData(TPrivacyCategory::UnreadCarrier));
		self::assertSame(bin2hex($this->minimalJpeg()), bin2hex($jpeg->toBinary()));
	}

	public function testWhatAnOlderFormSegmentHoldsAfterItsRecordSetIsReportedAndRemoved()
	{
		// The older form is a signature and one resource: what the segment holds after that
		// was written back from the bytes that were read, and no report named it.  It is
		// cut, and the set is then written as any set that changed is.
		$segment = substr($this->legacyIptc('Older'), 4);
		$file = $this->minimalJpeg($this->segment(TJPEG::APP13, $segment . 'SECRET-after'));
		$found = [];
		foreach ($this->readers() as $how => $read) {
			$jpeg = $read($file);
			$found[$how] = [$jpeg->getIPTC()[TIPTCTags::CaptionAbstract], array_keys($jpeg->getUnreadData()), $jpeg->clearPrivateData(TPrivacyCategory::UnknownBlock), bin2hex($this->written($jpeg))];
		}
		// Changed, the set is written as a Photoshop block, as it is after any change.
		$clean = ['Older', ['bytes past the end of a segment'], 1, bin2hex($this->minimalJpeg($this->segment(TJPEG::APP13, str_replace("Photoshop 2.5\0", "Photoshop 3.0\0", $segment))))];
		self::assertSame(['read whole' => $clean, 'read lazily' => $clean], $found);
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

	public function testFillBytesInTheCodedDataBeforeARestartMarkerOrAStuffedZeroAreTheScans()
	{
		// Fill bytes may stand before any marker (ISO 10918-1, B.1.1.2), a restart marker in
		// the coded data among them, and libjpeg reads FF FF 00 as the one data byte FF.
		// Taken for the end of the scan, what followed was read as segments and the bytes
		// between them, and a scrub cut the picture there.
		$coded = "ab\xFF\xFF\xD0cd\xFF\xFF\xFF\x00ef\xFF\xD1gh\xFF\xFF\xFF\xD2ij\xFF\xFF";
		$dri = $this->segment(TJPEG::DRI, "\x00\x01");
		$results = [];
		foreach (['baseline' => self::SOF, 'progressive' => "\xFF\xC2" . substr(self::SOF, 2)] as $how => $frame) {
			$scans = self::SOS . $coded . "\xFF\xFF" . self::SOS . $coded;
			$file = "\xFF\xD8" . $this->segment(TJPEG::COM, 'SECRET-comment') . $dri . $frame . $scans . "\xFF\xD9";
			foreach ($this->readers() as $name => $read) {
				$jpeg = $read($file);
				$results["$how, $name"] = [$jpeg->getUnreadData(), $jpeg->clearPrivateData(), bin2hex($this->written($jpeg)), $jpeg->clearPrivateData()];
			}
			$expected[$how] = [[], 1, bin2hex("\xFF\xD8" . $dri . $frame . $scans . "\xFF\xD9"), 0];
		}
		self::assertSame([
			'baseline, read whole' => $expected['baseline'], 'baseline, read lazily' => $expected['baseline'],
			'progressive, read whole' => $expected['progressive'], 'progressive, read lazily' => $expected['progressive'],
		], $results);
	}

	public function testAScrubKeepsThePixelsOfAScanWhoseCodedDataHoldsFillBytes()
	{
		TestGraphics::requireGd();
		// A picture of noise, so that its coded data holds the stuffed pair FF 00, given a
		// fill byte before each and a comment to remove.
		$image = imagecreatetruecolor(32, 32);
		mt_srand(17);
		for ($y = 0; $y < 32; $y++) {
			for ($x = 0; $x < 32; $x++) {
				imagesetpixel($image, $x, $y, mt_rand(0, 0xFFFFFF));
			}
		}
		ob_start();
		imagejpeg($image, null, 95);
		$plain = (string) ob_get_clean();
		$scan = strpos($plain, "\xFF\xDA");
		self::assertGreaterThan(0, substr_count($plain, "\xFF\x00", $scan));
		$file = substr($plain, 0, 2) . $this->segment(TJPEG::COM, 'SECRET-comment') . substr($plain, 2, $scan - 2)
			. str_replace("\xFF\x00", "\xFF\xFF\x00", substr($plain, $scan));
		$jpeg = TJPEG::fromString($file);
		self::assertSame(1, $jpeg->clearPrivateData());
		$out = $jpeg->toBinary();
		self::assertStringEndsWith(substr($file, strpos($file, "\xFF\xDA")), $out);
		$pixels = static function (string $bytes): array {
			$picture = imagecreatefromstring($bytes);
			$colors = [];
			for ($y = 0; $y < 32; $y++) {
				for ($x = 0; $x < 32; $x++) {
					$colors[] = imagecolorat($picture, $x, $y);
				}
			}
			return $colors;
		};
		self::assertTrue($pixels($file) === $pixels($out));
	}

	public function testThePictureIsTheOneTheFileIsWrittenWith()
	{
		// getImage() decoded the bytes the file was read from, which an edit that changes
		// what the scan is decoded with leaves behind: it showed a picture the file no
		// longer held.  Here a subclass doubles the quantization tables.
		TestGraphics::requireGd();
		$image = imagecreatetruecolor(16, 16);
		mt_srand(23);
		for ($y = 0; $y < 16; $y++) {
			for ($x = 0; $x < 16; $x++) {
				imagesetpixel($image, $x, $y, mt_rand(0, 0xFFFFFF));
			}
		}
		ob_start();
		imagejpeg($image, null, 90);
		$file = (string) ob_get_clean();
		$jpeg = TVendorJpeg::fromString($file);
		$segments = $jpeg->getSegments();
		foreach ($segments as $place => $segment) {
			if ($segment['marker'] === TJPEG::DQT) {
				$tables = '';
				for ($i = 0; $i + 65 <= strlen($segment['payload']); $i += 65) {
					$tables .= $segment['payload'][$i] . implode('', array_map(static fn (int $value): string => chr(min(255, 2 * $value)), array_values(unpack('C64', $segment['payload'], $i + 1))));
				}
				$segments[$place]['payload'] = $tables;
			}
		}
		$jpeg->replaceSegments($segments);
		$pixels = static function (\GdImage $picture): string {
			$colors = '';
			for ($y = 0; $y < 16; $y++) {
				for ($x = 0; $x < 16; $x++) {
					$colors .= pack('N', imagecolorat($picture, $x, $y));
				}
			}
			return md5($colors);
		};
		$shown = $jpeg->getImage(TImageGraphicsMode::GD);
		self::assertInstanceOf(\GdImage::class, $shown);
		$written = $pixels(imagecreatefromstring($jpeg->toBinary()));
		self::assertSame([$written, true], [$pixels($shown), $written !== $pixels(imagecreatefromstring($file))]);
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

	//
	// ─── Multi-Picture files ──────────────────────────────────────────────────
	//

	/**
	 * Gives the two ways a file is read, which must agree on every file.
	 * @return array<string, \Closure(string): TJPEG> Each by a name for a failure message.
	 */
	private function readers(): array
	{
		return [
			'read whole' => static fn (string $bytes): TJPEG => TJPEG::fromString($bytes),
			'read lazily' => static fn (string $bytes): TJPEG => TJPEG::fromStreamLazy(TestIOHelper::dataResource($bytes)),
		];
	}

	/** Writes a JPEG the way a lazily opened one is saved, which is right for one read whole as well. */
	private function written(TJPEG $jpeg): string
	{
		$target = TestIOHelper::memoryResource();
		$length = $jpeg->streamTo($target);
		rewind($target);
		$out = (string) stream_get_contents($target);
		fclose($target);
		self::assertSame(strlen($out), $length);
		return $out;
	}

	/**
	 * Builds a Multi-Picture file (CIPA DC-007) from the format's definition: a first image
	 * whose APP2 index lists the images after it.
	 * @param array<int, array{0: string, 1?: int, 2?: int, 3?: int}> $others Each further
	 *   image: its bytes, the attribute of its entry, and the two images that entry names.
	 * @param array<string, mixed> $options `big` for a big-endian index; `head` and `rest`,
	 *   what the first image holds before and after the index; `gap` and `tail`, the bytes
	 *   before and after the further images; `uids`, the list of image identifiers;
	 *   `fields`, more rows of the index directory, and `attributes`, the rows of a
	 *   directory after it, each [tag, type, count, value]; `after`, bytes after everything
	 *   the index is made of; `names`, the two images the first entry names.
	 * @return string The file.
	 */
	private function multiPicture(array $others, array $options = []): string
	{
		$big = $options['big'] ?? false;
		$long = $big ? 'N' : 'V';
		$short = $big ? 'n' : 'v';
		$count = count($others) + 1;
		$rows = [[0xB000, 7, 4, '0100'], [0xB001, 4, 1, pack($long, $count)], [0xB002, 7, 16 * $count, null]];
		if (isset($options['uids'])) {
			$rows[] = [0xB003, 7, strlen($options['uids']), $options['uids']];
		}
		$rows = array_merge($rows, $options['fields'] ?? []);
		$table = 8 + 2 + 12 * count($rows) + 4;
		$directory = static function (array $rows, int $values, int $next) use ($long, $short, $table): array {
			$fields = pack($short, count($rows));
			$data = '';
			foreach ($rows as [$tag, $type, $number, $value]) {
				$fields .= pack($short . $short . $long, $tag, $type, $number);
				if ($value === null) {
					$fields .= pack($long, $table);
				} elseif (strlen($value) <= 4) {
					$fields .= str_pad($value, 4, "\0");
				} else {
					$fields .= pack($long, $values + strlen($data));
					$data .= $value;
				}
			}
			return [$fields . pack($long, $next), $data];
		};
		$values = $table + 16 * $count;
		$data = $directory($rows, $values, 0)[1];
		$attributes = $options['attributes'] ?? [];
		$second = $values + strlen($data);
		$fields = $directory($rows, $values, $attributes === [] ? 0 : $second)[0];
		$more = $attributes === [] ? '' : implode('', $directory($attributes, $second + 2 + 12 * count($attributes) + 4, 0));
		$index = static fn (string $entries): string => "MPF\0" . ($big ? "MM\0*" : "II*\0") . pack($long, 8) . $fields . $entries . $data . $more . ($options['after'] ?? '');
		$head = "\xFF\xD8" . ($options['head'] ?? '');
		$rest = $options['rest'] ?? self::SOF . self::SOS . 'scandata' . "\xFF\xD9";
		$first = strlen($head . $this->segment(0xE2, $index(str_repeat("\0", 16 * $count))) . $rest);
		$header = strlen($head) + 8;   // past the marker, the length and the identifier
		$entries = pack($long . '3' . $short . '2', 0x20030000, $first, 0, ...($options['names'] ?? [0, 0]));
		$at = $first + strlen($options['gap'] ?? '');
		foreach ($others as $other) {
			$entries .= pack($long . '3' . $short . '2', $other[1] ?? 0x020002, strlen($other[0]), $at - $header, $other[2] ?? 0, $other[3] ?? 0);
			$at += strlen($other[0]);
		}
		return $head . $this->segment(0xE2, $index($entries)) . $rest . ($options['gap'] ?? '') . implode('', array_column($others, 0)) . ($options['tail'] ?? '');
	}

	/**
	 * Reads the index of a Multi-Picture file by its definition alone, the way any other
	 * reader would, and checks it against the file.
	 * @param string $bytes The file.
	 * @return array{fields: array<int, array{0: int, 1: int}>, entries: array<int, array{0: int, 1: ?string, 2: int, 3: int}>}
	 *   The fields of the index directory by tag, each its count and its value or the
	 *   place of it, and the entries: the attribute, the image it leads to (null for the
	 *   first), and the two images it names.
	 */
	private function readIndex(string $bytes): array
	{
		$header = (int) strpos($bytes, "MPF\0") + 4;
		$big = substr($bytes, $header, 2) === 'MM';
		$long = $big ? 'N' : 'V';
		$short = $big ? 'n' : 'v';
		$directory = $header + unpack($long, $bytes, $header + 4)[1];
		$fields = [];
		for ($field = 0, $count = unpack($short, $bytes, $directory)[1]; $field < $count; $field++) {
			$row = substr($bytes, $directory + 2 + 12 * $field, 12);
			$fields[unpack($short, $row)[1]] = [unpack($long, $row, 4)[1], unpack($long, $row, 8)[1]];
		}
		[$size, $table] = $fields[0xB002];
		self::assertSame($fields[0xB001][1], intdiv($size, 16), 'the index counts as many images as it has entries');
		$entries = [];
		for ($image = 0; $image < intdiv($size, 16); $image++) {
			[$attribute, $length, $offset] = array_values(unpack($long . '3', $bytes, $header + $table + 16 * $image));
			[$one, $other] = array_values(unpack($short . '2', $bytes, $header + $table + 16 * $image + 12));
			if ($offset === 0) {
				self::assertSame("\xFF\xD9", substr($bytes, $length - 2, 2), 'the first entry ends where the first image does');
			}
			$entries[] = [$attribute, $offset === 0 ? null : substr($bytes, $header + $offset, $length), $one, $other];
		}
		return ['fields' => $fields, 'entries' => $entries];
	}

	public function testAnImageThatIsAPreviewOfTheFirstGoesWithTheThumbnails()
	{
		// A camera writes a rendering of the shot for its monitor after the picture, and the
		// index types it a Large Thumbnail.  It was cleaned of its metadata and kept: the
		// picture as it was before it was cropped, in a file scrubbed of its thumbnails.
		$preview = $this->minimalJpeg($this->segment(TJPEG::COM, 'PREVIEW-vga'));
		$pair = $this->minimalJpeg($this->segment(TJPEG::COM, 'PAIR'));
		$large = $this->minimalJpeg($this->segment(TJPEG::COM, 'PREVIEW-hd'));
		$uids = implode('', array_map(static fn (int $image): string => str_pad('UID-' . $image, 33, '.'), range(0, 3)));
		foreach ([false, true] as $big) {
			$file = $this->multiPicture(
				[[$preview, 0x010001, 3, 0], [$pair, 0x020002, 2, 4], [$large, 0x010002]],
				['big' => $big, 'uids' => $uids, 'names' => [3, 2], 'gap' => "\0\0", 'tail' => 'TAIL', 'attributes' => [[0xB101, 4, 1, pack($big ? 'N' : 'V', 1)]]],
			);
			self::assertSame([null, $preview, $pair, $large], array_column($this->readIndex($file)['entries'], 1));
			foreach ($this->readers() as $how => $read) {
				$jpeg = $read($file);
				self::assertSame(0, $jpeg->clearPrivateData(TPrivacyCategory::Location), $how);
				self::assertSame(bin2hex($file), bin2hex($this->written($jpeg)), $how);
				self::assertSame(2, $jpeg->clearPrivateData(TPrivacyCategory::Thumbnail), $how);
				$out = $this->written($jpeg);
				self::assertStringNotContainsString('PREVIEW', $out, $how);
				self::assertSame(strlen($file) - strlen($preview) - strlen($large), strlen($out), $how);
				self::assertStringEndsWith($pair . 'TAIL', $out, $how);

				// The entries that stay name each other by their new numbers, one that named
				// an image that went names none, and the identifiers go with their images.
				$index = $this->readIndex($out);
				self::assertSame([[0x20030000, null, 2, 0], [0x020002, $pair, 0, 0]], $index['entries'], $how);
				[$size, $at] = $index['fields'][0xB003];
				self::assertSame(substr($uids, 0, 33) . substr($uids, 66, 33), substr($out, (int) strpos($out, "MPF\0") + 4 + $at, $size), $how);
				self::assertStringNotContainsString('UID-1', $out, $how);
				self::assertStringNotContainsString('UID-3', $out, $how);
				self::assertSame(0, TJPEG::fromString($out)->clearPrivateData(TPrivacyCategory::Thumbnail), $how);
			}
		}

		// With its only further image gone the index lists none, and goes with it.
		$file = $this->multiPicture([[$preview, 0x010001]]);
		foreach ($this->readers() as $how => $read) {
			$jpeg = $read($file);
			self::assertSame(1, $jpeg->clearPrivateData(), $how);
			self::assertSame(bin2hex($this->minimalJpeg()), bin2hex($this->written($jpeg)), $how);
		}
	}

	public function testAGainMapKeepsItsParametersAndTheDirectorySaysHowLongItIs()
	{
		// An Ultra HDR picture: its packet lists the files after it with the length of each,
		// and the gain map's packet says how the HDR rendition is made from it.  A scrub took
		// out the parameters, which left a map no reader can apply, and cleaned the map
		// shorter while the directory still stated the length it had.
		$namespaces = 'xmlns:Container="http://ns.google.com/photos/1.0/container/" xmlns:Item="http://ns.google.com/photos/1.0/container/item/" xmlns:hdrgm="http://ns.adobe.com/hdr-gain-map/1.0/"';
		$packet = static fn (string $properties): string => TJPEG::XMP_IDENTIFIER . '<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">'
			. '<rdf:Description rdf:about="" ' . $namespaces . '>' . $properties . '</rdf:Description></rdf:RDF></x:xmpmeta>';
		$map = $this->minimalJpeg($this->segment(TJPEG::APP1, $packet('<hdrgm:Version>1.0</hdrgm:Version><hdrgm:GainMapMax>2.5</hdrgm:GainMapMax><hdrgm:HDRCapacityMax>2.5</hdrgm:HDRCapacityMax>'))
			. $this->segment(TJPEG::COM, 'SECRET-in the gain map'));
		$directory = static fn (int $length): string => '<Container:Directory><rdf:Seq>'
			. '<rdf:li rdf:parseType="Resource"><Container:Item rdf:parseType="Resource"><Item:Semantic>Primary</Item:Semantic><Item:Mime>image/jpeg</Item:Mime></Container:Item></rdf:li>'
			. '<rdf:li rdf:parseType="Resource"><Container:Item rdf:parseType="Resource"><Item:Semantic>GainMap</Item:Semantic><Item:Mime>image/jpeg</Item:Mime><Item:Length>' . $length . '</Item:Length></Container:Item></rdf:li>'
			. '</rdf:Seq></Container:Directory><hdrgm:Version>1.0</hdrgm:Version>';
		$file = $this->multiPicture([[$map]], ['head' => $this->segment(TJPEG::APP1, $packet($directory(strlen($map))))]);
		$jpeg = TJPEG::fromString($file);
		self::assertSame([], $jpeg->getUnreadData());
		self::assertSame(1, $jpeg->clearPrivateData());
		$out = $jpeg->toBinary();
		$length = strlen($map) - strlen($this->segment(TJPEG::COM, 'SECRET-in the gain map'));
		$cleaned = (string) $this->readIndex($out)['entries'][1][1];
		$again = TJPEG::fromString($out);
		self::assertSame(
			[$length, ['2.5'], [], 0],
			[strlen($cleaned), [TJPEG::fromString($cleaned)->getXMP()?->getProperty(TXMP::NS_HDRGM, 'GainMapMax')], $again->getUnreadData(), $again->clearPrivateData()],
		);
		self::assertStringContainsString('<Item:Length>' . $length . '</Item:Length>', (string) $again->getXmpText());
	}

	public function testTheHeaderOfTheProfileOfAFurtherImageIsClearedWhereAsked()
	{
		// The profile of the second image of a stereo pair names the device in its header:
		// reported under the image's number, and cleared with the first image's only where
		// the file is asked to.
		$profile = TICCProfile::parse(ICCProfileBuilder::sRgb());
		$profile->setModel('SEC2');
		$icc = $this->segment(0xE2, "ICC_PROFILE\0\x01\x01" . $profile->toBinary());
		$file = $this->multiPicture([[$this->minimalJpeg($icc)]], ['head' => $icc]);
		foreach ($this->readers() as $how => $read) {
			$jpeg = $read($file);
			self::assertSame(['ICC profile' => ['Model' => 'SEC2'], 'image 2: ICC profile' => ['Model' => 'SEC2']], $jpeg->getProfileHeaderFields(TPrivacyCategory::CameraModel), $how);
			self::assertSame([0, bin2hex($file)], [$jpeg->clearPrivateData(TPrivacyCategory::CameraModel), bin2hex($this->written($jpeg))], $how);
			$jpeg->setClearProfileHeader(true);
			self::assertSame(2, $jpeg->clearPrivateData(TPrivacyCategory::CameraModel), $how);
			$out = $this->written($jpeg);
			self::assertSame([strlen($file), false], [strlen($out), strpos($out, 'SEC2')], $how);
			self::assertSame([], TJPEG::fromString($out)->getProfileHeaderFields(TPrivacyCategory::CameraModel), $how);
		}
	}

	public function testAMultiPictureIndexIsCleanedOfWhatItsStandardDoesNotDefine()
	{
		// The index is a small file of its own.  Kept whole for its entries, it kept the
		// identifiers of the images, any field its standard does not define, and whatever
		// lay between and after the parts of it.
		$second = $this->minimalJpeg();
		$file = $this->multiPicture([[$second]], [
			'uids' => str_pad('SECRET-uid-one', 33, '.') . str_pad('SECRET-uid-two', 33, '.'),
			'fields' => [[0xC001, 2, 13, "SECRET-field\0"], [0xB004, 7, 8, 'SECRET-l'], [0xC003, 2, 4, 'SEKR']],
			'attributes' => [[0xB101, 4, 1, pack('V', 1)], [0xC002, 2, 16, 'SECRET-attribute']],
			'after' => 'SECRET-after',
		]);
		foreach ($this->readers() as $how => $read) {
			$jpeg = $read($file);
			self::assertSame(['Multi-Picture index: fields of no known purpose', 'Multi-Picture index: bytes no field owns'], array_keys($jpeg->getUnreadData()), $how);
			self::assertSame([], $jpeg->getUnreadData(TPrivacyCategory::TrailingData | TPrivacyCategory::UnreadCarrier), $how);
			self::assertSame(0, $jpeg->clearPrivateData(TPrivacyCategory::Location), $how);
			self::assertSame(bin2hex($file), bin2hex($this->written($jpeg)), $how);

			// The identifiers are serial numbers: nothing else in the index goes with them.
			self::assertSame(1, $jpeg->clearPrivateData(TPrivacyCategory::SerialNumber), $how);
			$out = $this->written($jpeg);
			self::assertSame(strlen($file), strlen($out), $how . ': nothing in the index moves');
			self::assertStringNotContainsString('SECRET-uid', $out, $how);
			foreach (['SECRET-field', 'SECRET-l', 'SEKR', 'SECRET-attribute', 'SECRET-after'] as $kept) {
				self::assertStringContainsString($kept, $out, $how);
			}
			$index = $this->readIndex($out);
			self::assertSame([0xB000, 0xB001, 0xB002, 0xC001, 0xB004, 0xC003], array_keys($index['fields']), $how);
			self::assertSame($second, $index['entries'][1][1], $how);

			self::assertSame(2, $jpeg->clearPrivateData(TPrivacyCategory::UnknownBlock), $how);
			$out = $this->written($jpeg);
			self::assertSame(strlen($file), strlen($out), $how);
			self::assertStringNotContainsString('SECRET', $out, $how);
			self::assertStringNotContainsString('SEKR', $out, $how);
			$index = $this->readIndex($out);
			self::assertSame([0xB000, 0xB001, 0xB002], array_keys($index['fields']), $how);
			self::assertSame($second, $index['entries'][1][1], $how);
			self::assertStringContainsString(pack('v', 1) . pack('vvVV', 0xB101, 4, 1, 1) . pack('V', 0), $out, $how . ': the attribute directory keeps the field that is defined');
			self::assertSame([], TJPEG::fromString($out)->getUnreadData(), $how);
			self::assertSame(0, TJPEG::fromString($out)->clearPrivateData(), $how);
		}

		// An index in the other byte order is cleaned in that order.
		$file = $this->multiPicture([[$second]], ['big' => true, 'fields' => [[0xC001, 2, 13, "SECRET-field\0"]]]);
		$jpeg = TJPEG::fromString($file);
		self::assertSame(['Multi-Picture index: fields of no known purpose'], array_keys($jpeg->getUnreadData()));
		self::assertSame(1, $jpeg->clearPrivateData(TPrivacyCategory::UnknownBlock));
		$out = $jpeg->toBinary();
		self::assertSame(strlen($file), strlen($out));
		self::assertStringNotContainsString('SECRET', $out);
		$index = $this->readIndex($out);
		self::assertSame([0xB000, 0xB001, 0xB002], array_keys($index['fields']));
		self::assertSame($second, $index['entries'][1][1]);

		// A directory that names itself as the one after it has none after it: its fields
		// are not read a second time as the attributes of the images.
		$file = $this->multiPicture([[$second]]);
		$next = (int) strpos($file, "MPF\0") + 4 + 8 + 2 + 12 * 3;
		$file = substr_replace($file, pack('V', 8), $next, 4);
		$jpeg = TJPEG::fromString($file);
		self::assertSame([], $jpeg->getUnreadData());
		self::assertSame(0, $jpeg->clearPrivateData());
		self::assertSame(bin2hex($file), bin2hex($jpeg->toBinary()));
	}

	public function testTheAttributeDirectoryOfAFurtherImageIsKeptAndCleaned()
	{
		// Each image after the first of a stereo pair or a panorama states what it is in an
		// APP2 directory of its own (CIPA DC-007, 5.2.4), which lists no images.  Read as an
		// index that did not read, it and everything after it were trailing data of that
		// image, and the numbers that describe the pair went with a full scrub.
		$attributes = static function (string $more): string {
			$fields = [[0xB000, 7, 4, '0100'], [0xB101, 4, 1, pack('V', 2)], [0xB204, 4, 1, pack('V', 1)]];
			$extra = $more === '' ? [] : [[0xC001, 2, strlen($more), pack('V', 8 + 2 + 12 * 4 + 4)]];
			$directory = pack('v', count($fields) + count($extra));
			foreach (array_merge($fields, $extra) as [$tag, $type, $count, $value]) {
				$directory .= pack('vvV', $tag, $type, $count) . $value;
			}
			return "MPF\0II*\0" . pack('V', 8) . $directory . pack('V', 0) . $more;
		};
		$picture = fn (string $more): string => $this->minimalJpeg($this->segment(0xE2, $attributes($more)));
		$file = $this->multiPicture([[$picture("SECRET-field\0")]]);
		$jpeg = TJPEG::fromString($file);
		self::assertSame(['image 2: Multi-Picture index: fields of no known purpose'], array_keys($jpeg->getUnreadData()));
		self::assertSame(1, $jpeg->clearPrivateData());
		$out = $jpeg->toBinary();
		self::assertStringNotContainsString('SECRET', $out);
		self::assertStringContainsString(substr($attributes(''), 0, 8 + 2 + 12 * 3), $out);
		self::assertSame([[], 0], [TJPEG::fromString($out)->getUnreadData(), TJPEG::fromString($out)->clearPrivateData()]);

		// One that holds nothing else is nothing to report, and a directory that holds a
		// field of an index is no attribute directory.
		self::assertSame([], TJPEG::fromString($this->multiPicture([[$picture('')]]))->getUnreadData());
		$index = $this->minimalJpeg($this->segment(0xE2, str_replace(pack('vvV', 0xB101, 4, 1), pack('vvV', 0xB001, 4, 1), $attributes(''))));
		self::assertSame(['image 2: data after the end of the image'], array_keys(TJPEG::fromString($this->multiPicture([[$index]]))->getUnreadData()));
	}

	public function testASecondMultiPictureIndexIsNotReadAndIsAnUnreadCarrier()
	{
		// One index is read, the first.  A second is a carrier this class knows and did not
		// read, and an APP2 segment that is neither an index nor a profile is a vendor's.
		$second = $this->minimalJpeg($this->segment(TJPEG::COM, 'second'));
		$other = $this->segment(0xE2, "MPF\0II*\0" . pack('V', 8) . pack('v', 0) . pack('V', 0) . 'SECRET-index');
		$vendor = $this->segment(0xE2, "FPXR\0" . 'SECRET-vendor');
		$rest = self::SOF . self::SOS . 'scandata' . "\xFF\xD9";
		$file = $this->multiPicture([[$second]], ['rest' => $other . $vendor . $rest]);
		foreach ($this->readers() as $how => $read) {
			$jpeg = $read($file);
			self::assertSame(['Multi-Picture index segments not read', 'application segments of unknown purpose'], array_keys($jpeg->getUnreadData()), $how);
			self::assertSame(bin2hex($file), bin2hex($this->written($jpeg)), $how);

			self::assertSame(1, $jpeg->clearPrivateData(TPrivacyCategory::UnreadCarrier), $how);
			$out = $this->written($jpeg);
			self::assertSame(bin2hex($this->multiPicture([[$second]], ['rest' => $vendor . $rest])), bin2hex($out), $how . ': the index that is read leads to its image still');
			self::assertSame([null, $second], array_column($this->readIndex($out)['entries'], 1), $how);

			self::assertSame(1, $jpeg->clearPrivateData(TPrivacyCategory::UnknownBlock), $how);
			self::assertSame(bin2hex($this->multiPicture([[$second]])), bin2hex($this->written($jpeg)), $how);
		}
	}

	public function testAStreamedMultiPictureFileHasItsIndexCorrectedLikeOneComposedWhole()
	{
		// streamTo() wrote the index as it was read.  After any edit that moved the end of
		// the first image, every entry led short of its image or past it.
		$second = $this->minimalJpeg($this->segment(TJPEG::COM, 'second'));
		$file = $this->multiPicture([[$second]], [
			'rest' => $this->segment(TJPEG::COM, 'first') . self::SOF . self::SOS . 'scandata' . "\xFF\xD9",
			'tail' => 'TAIL',
		]);
		foreach ($this->readers() as $how => $read) {
			$jpeg = $read($file);
			$jpeg->setComment('a comment that is longer than the one the file had');   // after the index: the scan moves away from it
			$out = $this->written($jpeg);
			self::assertSame([null, $second], array_column($this->readIndex($out)['entries'], 1), $how);
			self::assertSame(bin2hex($jpeg->toBinary()), bin2hex($out), $how);

			$jpeg->setICCProfile(str_repeat('p', 300));   // before the index: the first image grows and nothing else
			$out = $this->written($jpeg);
			self::assertSame([null, $second], array_column($this->readIndex($out)['entries'], 1), $how);
			self::assertSame(bin2hex($jpeg->toBinary()), bin2hex($out), $how);
			self::assertSame($second . 'TAIL', TJPEG::fromString($out)->getTrailingData(), $how);
		}
	}

	public function testANewPictureKeepsWhatFollowsTheFirstImage()
	{
		// setImage() replaced the scan and everything after it: the further images of a
		// Multi-Picture file and a motion photo's video went, and the index still listed them.
		$primary = $this->jpegBytes(24, 24);
		$second = $this->jpegBytes(8, 8);
		$file = $this->multiPicture([[$second]], ['rest' => substr($primary, 2), 'tail' => 'TAIL']);
		foreach ($this->readers() as $how => $read) {
			$jpeg = $read($file);
			$jpeg->setImage($this->gdImage(32, 16));
			self::assertSame([32, 16], [$jpeg->getWidth(), $jpeg->getHeight()], $how);
			$out = $this->written($jpeg);
			self::assertSame([null, $second], array_column($this->readIndex($out)['entries'], 1), $how);
			$round = TJPEG::fromString($out);
			self::assertSame([32, 16], [$round->getWidth(), $round->getHeight()], $how);
			self::assertSame($second . 'TAIL', $round->getTrailingData(), $how);
		}

		// A file that only has something appended keeps it as well.
		$jpeg = TJPEG::fromString($primary . 'APPENDED');
		$jpeg->setImage($this->gdImage(32, 16));
		self::assertSame('APPENDED', $jpeg->getTrailingData());
		self::assertStringEndsWith("\xFF\xD9APPENDED", $jpeg->toBinary());
	}

	public function testANewPictureReplacesTheSegmentsThatDescribedTheOldPixels()
	{
		// Adobe's segment says how the colors of the scan are stored, and stayed: over a
		// file it had stated as RGB, a new picture coded as YCbCr was shown as that RGB.
		// The layers JPEG XT adds to a picture stayed as well, over pixels they were not made from.
		$plain = $this->jpegBytes(16, 16);
		self::assertSame("\xFF\xE0", substr($plain, 2, 2));
		$rest = substr($plain, 4 + unpack('n', $plain, 4)[1]);   // without its JFIF segment, as Adobe's own files are
		$adobe = $this->segment(TJPEG::APP14, 'Adobe' . "\x00\x64\x00\x00\x00\x00\x00");
		$layer = $this->segment(TJPEG::APP11, 'JP' . "\x00\x01\x00\x00\x00\x01\x00\x00\x00\x10" . 'RESI' . 'OLD-LAYER');
		$vendor = $this->segment(TJPEG::APP14, 'Vendor-own');
		$file = "\xFF\xD8" . $adobe . $layer . $vendor . $this->segment(TJPEG::COM, 'a note') . $rest;
		foreach ($this->readers() as $how => $read) {
			$jpeg = $read($file);
			$jpeg->setImage($this->gdImage(32, 16));
			$out = $this->written($jpeg);
			self::assertStringNotContainsString('Adobe', $out, $how);
			self::assertStringNotContainsString('OLD-LAYER', $out, $how);
			self::assertStringContainsString('Vendor-own', $out, "$how: a vendor's own segment is not the picture's");
			self::assertSame('a note', TJPEG::fromString($out)->getComment(), $how);
			$decoded = TImageGraphics::decode($out);
			self::assertNotFalse($decoded, $how);
			$rgb = TImageGraphics::rgbPixels($decoded);
			self::assertEqualsWithDelta([10, 120, 200], [ord($rgb[0]), ord($rgb[1]), ord($rgb[2])], 6, "$how: the picture that was set");
		}
	}

	//
	// ─── What a segment holds that nothing reads ──────────────────────────────
	//

	public function testWhatThePictureDoesNotUseIsReportedAndRemovedWhereverItLies()
	{
		// A segment under a marker of the picture was kept whole on the strength of the
		// marker: text after the tables of a table segment, a table defined again before
		// any scan, named by no component or selected by no scan, the conditioning of a
		// coder the picture is not coded with, bytes after a frame header or a restart
		// interval -- and the same between the scans, with whatever lay there under a
		// marker the standard reserves.
		$table = static fn (int $name, string $fill): string => chr($name) . str_pad($fill, 64, "\x01");
		$codes = static fn (int $name, string $symbols): string => chr($name) . chr(strlen($symbols)) . str_repeat("\0", 15) . $symbols;
		$frame = "\x08\x00\x10\x00\x18\x01\x01\x11\x00";   // one component, which names table 0
		$dirty = $this->segment(TJPEG::DQT, $table(0, 'SECRET-redefined') . $table(1, 'SECRET-unused'))
			. 'SECRET-gap'
			. $this->segment(TJPEG::DQT, $table(0, '') . 'SECRET-dqt-tail')
			. $this->segment(TJPEG::DHT, $codes(0x00, 'SECRET-huffman') . $codes(0x01, 'c'))
			. $this->segment(TJPEG::DHT, $codes(0x00, 'a') . $codes(0x10, 'b') . 'SECRET-dht-tail')
			. $this->segment(TJPEG::SOF0, $frame . 'SECRET-sof-tail')
			. $this->segment(TJPEG::DRI, "\x00\x04" . 'SECRET-dri-tail')
			. $this->segment(TJPEG::DAC, "\x00\x00" . 'Z')
			. $this->segment(TJPEG::DNL, "\x00\x07");
		// The two tables the scans select stay.  The one no scan selects goes like the one
		// defined again, and with them the conditioning of an arithmetic coder, which a
		// picture coded with Huffman tables is not decoded with.
		$clean = $this->segment(TJPEG::DQT, $table(0, ''))
			. $this->segment(TJPEG::DHT, $codes(0x00, 'a') . $codes(0x10, 'b'))
			. $this->segment(TJPEG::SOF0, $frame)
			. $this->segment(TJPEG::DRI, "\x00\x04");
		$between = $this->segment(TJPEG::DRI, "\x00\x04" . 'SECRET-dri-between')
			. 'SECRET-gap-between'
			. $this->segment(TJPEG::DNL, "\x00\x10" . 'SECRET-dnl-between')
			. $this->segment(TJPEG::JPG, 'SECRET-reserved')
			. $this->segment(TJPEG::COM, 'SECRET-comment-between')
			. $this->segment(TJPEG::EXP, "\x11" . 'SECRET-exp')
			. $this->segment(TJPEG::EXP, "\x11");
		$kept = $this->segment(TJPEG::DRI, "\x00\x04") . $this->segment(TJPEG::DNL, "\x00\x10") . $this->segment(TJPEG::EXP, "\x11");
		$file = "\xFF\xD8" . $dirty . self::SOS . 'ab' . $between . self::SOS . 'cd' . "\xFF\xD9";
		$names = [
			'tables the picture does not use' => TPrivacyCategory::UnknownBlock,
			'bytes between the segments' => TPrivacyCategory::UnknownBlock,
			'bytes past the end of a segment' => TPrivacyCategory::UnknownBlock,
			'segments out of place' => TPrivacyCategory::UnknownBlock,
			'segments under a reserved marker' => TPrivacyCategory::UnknownBlock,
			'segments between the scans' => TPrivacyCategory::UnreadCarrier,
		];
		foreach ($this->readers() as $how => $read) {
			$jpeg = $read($file);
			self::assertSame([24, 16], [$jpeg->getWidth(), $jpeg->getHeight()], $how);
			self::assertEqualsCanonicalizing(array_keys($names), array_keys($jpeg->getUnreadData()), $how);
			self::assertSame(['segments between the scans'], array_keys($jpeg->getUnreadData(TPrivacyCategory::UnreadCarrier)), $how);
			self::assertSame(0, $jpeg->clearPrivateData(TPrivacyCategory::Location), $how);
			self::assertSame(bin2hex($file), bin2hex($this->written($jpeg)), $how);

			self::assertSame(1, $jpeg->clearPrivateData(TPrivacyCategory::UnreadCarrier), $how);
			$out = $this->written($jpeg);
			self::assertSame(bin2hex(str_replace($this->segment(TJPEG::COM, 'SECRET-comment-between'), '', $file)), bin2hex($out), $how);

			self::assertSame(5, $jpeg->clearPrivateData(TPrivacyCategory::UnknownBlock), $how);
			$out = $this->written($jpeg);
			self::assertSame(bin2hex("\xFF\xD8" . $clean . self::SOS . 'ab' . $kept . self::SOS . 'cd' . "\xFF\xD9"), bin2hex($out), $how);
			self::assertSame([], TJPEG::fromString($out)->getUnreadData(), $how);
			self::assertSame(0, TJPEG::fromString($out)->clearPrivateData(), $how);
		}

		// The tables of a lossless or a hierarchical picture are named in ways this class
		// does not follow, and none of them is called unused.
		foreach ([TJPEG::SOF3, TJPEG::DHP] as $marker) {
			$lossless = "\xFF\xD8" . $this->segment(TJPEG::DQT, $table(1, '')) . $this->segment($marker, $frame) . self::SOS . 'ab' . "\xFF\xD9";
			self::assertSame([], TJPEG::fromString($lossless)->getUnreadData());
		}

		// An image that never ends is walked to the end of the file, and what lies after
		// its last segment is no part of it.
		$open = "\xFF\xD8" . self::SOF . self::SOS . 'ab' . $this->segment(TJPEG::DRI, "\x00\x04") . 'SECRET-open';
		foreach ($this->readers() as $how => $read) {
			$jpeg = $read($open);
			self::assertSame(['bytes between the segments'], array_keys($jpeg->getUnreadData()), $how);
			self::assertSame(0, $jpeg->getTrailingLength(), $how);
			self::assertSame(1, $jpeg->clearPrivateData(), $how);
			self::assertSame(bin2hex(substr($open, 0, -11)), bin2hex($this->written($jpeg)), $how);
		}
	}

	/** Builds a Huffman table that is all there: the byte that names it, sixteen counts, the symbols. */
	private static function codes(int $name, string $symbols): string
	{
		return chr($name) . chr(strlen($symbols)) . str_repeat("\0", 15) . $symbols;
	}

	/** Builds the header of a scan of the one component, which selects DC table 0 and AC table 0. */
	private function scan(int $from = 0, int $to = 63, int $refined = 0, string $selected = "\x00"): string
	{
		return $this->segment(TJPEG::SOS, "\x01\x01" . $selected . chr($from) . chr($to) . chr($refined << 4));
	}

	/**
	 * Asserts what a scrub owes the tables a picture is not decoded with, read whole and
	 * read lazily: a scrub of another kind leaves them and the report names them, a scrub
	 * of unknown blocks leaves the file without them, and nothing is left to find.
	 * @param string $file The file.
	 * @param string $clean What it is without them.
	 * @param string $count How the report counts them.
	 */
	private function assertTablesAreRemoved(string $file, string $clean, string $count): void
	{
		foreach ($this->readers() as $how => $read) {
			$jpeg = $read($file);
			$report = $jpeg->getUnreadData();
			self::assertSame(['tables the picture does not use'], array_keys($report), $how);
			self::assertStringStartsWith($count, $report['tables the picture does not use'], $how);
			self::assertSame(0, $jpeg->clearPrivateData(TPrivacyCategory::UnreadCarrier | TPrivacyCategory::Location), $how);
			self::assertSame(bin2hex($file), bin2hex($this->written($jpeg)), $how);
			self::assertSame(1, $jpeg->clearPrivateData(), $how);
			$out = $this->written($jpeg);
			self::assertSame(bin2hex($clean), bin2hex($out), $how);
			self::assertSame([], TJPEG::fromString($out)->getUnreadData(), $how);
			self::assertSame(0, TJPEG::fromString($out)->clearPrivateData(), $how);
		}
	}

	public function testATableNoScanSelectsIsNotThePictures()
	{
		// A Huffman table was the picture's for being a Huffman table: one under a number no
		// scan selects was kept by a scrub of everything, with whatever its symbols spelled,
		// and so was the conditioning of an arithmetic coder in a picture coded without one.
		$quantization = $this->segment(TJPEG::DQT, "\x00" . str_repeat("\x01", 64));
		$file = "\xFF\xD8" . $quantization
			. $this->segment(TJPEG::DHT, self::codes(0x00, 'a') . self::codes(0x03, 'SECRET-joined'))   // beside one that is used
			. $this->segment(TJPEG::DHT, self::codes(0x13, 'SECRET-alone'))
			. $this->segment(TJPEG::DHT, self::codes(0x10, 'b'))
			. $this->segment(TJPEG::DAC, "\x00\x10" . 'SECRET-conditioning')
			. self::SOF . $this->scan() . 'ab' . "\xFF\xD9";
		$clean = "\xFF\xD8" . $quantization
			. $this->segment(TJPEG::DHT, self::codes(0x00, 'a'))
			. $this->segment(TJPEG::DHT, self::codes(0x10, 'b'))
			. self::SOF . $this->scan() . 'ab' . "\xFF\xD9";
		$this->assertTablesAreRemoved($file, $clean, '3 segments, ' . (30 + 29 + 21) . ' bytes');

		// Each image of a Multi-Picture file is a picture with tables of its own, and the
		// index leads to the second as surely once both are without theirs.
		$unselected = $this->segment(TJPEG::DHT, self::codes(0x03, 'SECRET-table'));
		$picture = self::SOF . self::SOS . 'scandata' . "\xFF\xD9";
		foreach ($this->readers() as $how => $read) {
			$jpeg = $read($this->multiPicture([["\xFF\xD8" . $unselected . $picture]], ['rest' => $unselected . $picture]));
			self::assertSame(['tables the picture does not use', 'image 2: tables the picture does not use'], array_keys($jpeg->getUnreadData()), $how);
			self::assertSame(2, $jpeg->clearPrivateData(), $how);
			self::assertSame(bin2hex($this->multiPicture([["\xFF\xD8" . $picture]])), bin2hex($this->written($jpeg)), $how);
		}
	}

	public function testEveryScanOfAProgressivePictureIsAskedWhichTablesItUses()
	{
		// A progressive picture defines the tables of each scan as it comes to it, and each
		// scan is coded with one class of them or with none: the first pass over the DC
		// coefficients with DC tables, the passes that refine them with none, a pass over AC
		// coefficients with AC tables.  A table is the picture's where a scan after it uses
		// it, and nobody's where it is defined again first or no scan ever does.
		$head = "\xFF\xD8" . $this->segment(TJPEG::DQT, "\x00" . str_repeat("\x01", 64))
			. $this->segment(TJPEG::SOF2, "\x08\x00\x10\x00\x18\x01\x01\x11\x00");
		$file = $head
			. $this->segment(TJPEG::DHT, self::codes(0x00, 'd') . self::codes(0x10, 'SECRET-early'))   // the AC table is defined again before a scan uses it
			. $this->scan(0, 0) . 'ab'
			. $this->segment(TJPEG::DHT, self::codes(0x10, 'e') . self::codes(0x00, 'SECRET-late'))   // no later scan is coded with a DC table
			. $this->scan(1, 63) . 'cd'
			. $this->segment(TJPEG::DHT, self::codes(0x11, 'SECRET-other'))
			. $this->segment(TJPEG::DQT, "\x02" . str_pad('SECRET-quantization', 64, "\x01"))
			. $this->segment(TJPEG::DAC, "\x00\x10")
			. $this->scan(0, 0, 1) . 'ef'
			. $this->segment(TJPEG::DHT, self::codes(0x10, 'SECRET-after'))
			. "\xFF\xD9";
		$clean = $head
			. $this->segment(TJPEG::DHT, self::codes(0x00, 'd'))
			. $this->scan(0, 0) . 'ab'
			. $this->segment(TJPEG::DHT, self::codes(0x10, 'e'))
			. $this->scan(1, 63) . 'cd'
			. $this->scan(0, 0, 1) . 'ef'
			. "\xFF\xD9";
		$this->assertTablesAreRemoved($file, $clean, '6 segments, ');
		self::assertSame([24, 16], [TJPEG::fromString($clean)->getWidth(), TJPEG::fromString($clean)->getHeight()]);
	}

	public function testAnArithmeticCodedPictureUsesItsConditioningAndNoHuffmanTable()
	{
		// In a picture coded with the arithmetic coder it is the Huffman tables that nothing
		// reads, wherever they lie, and the conditioning that the scans select: one byte for
		// each class and number, the picture's where a scan after it selects it.
		$head = "\xFF\xD8" . $this->segment(TJPEG::DQT, "\x00" . str_repeat("\x01", 64))
			. $this->segment(TJPEG::SOF9, "\x08\x00\x10\x00\x18\x01\x01\x11\x00");
		$file = $head
			. $this->segment(TJPEG::DHT, self::codes(0x00, 'SECRET-huffman'))
			. $this->segment(TJPEG::DAC, "\x00S\x00\x10" . "\x13E" . "\x10\x05")   // DC 0 twice, an AC table no scan selects, AC 0
			. $this->scan() . 'ab'
			. $this->segment(TJPEG::DHT, self::codes(0x10, 'SECRET-between') . self::codes(0x00, 'SECRET-joined'))
			. $this->scan() . 'cd'
			. "\xFF\xD9";
		$clean = $head
			. $this->segment(TJPEG::DAC, "\x00\x10" . "\x10\x05")
			. $this->scan() . 'ab'
			. $this->scan() . 'cd'
			. "\xFF\xD9";
		$this->assertTablesAreRemoved($file, $clean, '3 segments, ');

		// What a conditioning segment holds after the last of its tables is no table.
		foreach ($this->readers() as $how => $read) {
			$jpeg = $read($head . $this->segment(TJPEG::DAC, "\x00\x10" . 'SECRET-tail') . $this->scan() . 'ab' . $this->segment(TJPEG::DAC, "\x10\x05" . 'SECRET-between') . $this->scan() . 'cd' . "\xFF\xD9");
			self::assertStringStartsWith('2 segments, 25 bytes', $jpeg->getUnreadData()['bytes past the end of a segment'], $how);
			self::assertSame(1, $jpeg->clearPrivateData(), $how);
			self::assertSame(bin2hex($head . $this->segment(TJPEG::DAC, "\x00\x10") . $this->scan() . 'ab' . $this->segment(TJPEG::DAC, "\x10\x05") . $this->scan() . 'cd' . "\xFF\xD9"), bin2hex($this->written($jpeg)), $how);
		}
	}

	public function testATableIsOnlyCalledUnusedWhereTheFileSaysWhichAreUsed()
	{
		$quantization = $this->segment(TJPEG::DQT, "\x00" . str_repeat("\x01", 64));
		$unselected = $this->segment(TJPEG::DHT, self::codes(0x03, 'KEEP-unselected'));
		$between = $this->segment(TJPEG::DHT, self::codes(0x13, 'KEEP-between'));
		$kept = [
			// The tables that wait for a scan when the image breaks off are the ones the rest
			// of it would have been decoded with.
			'an image that does not end' => "\xFF\xD8" . $quantization . $unselected . self::SOF . $this->scan() . 'ab' . $between,
			// A scan header that does not read says nothing of which tables it leaves unused.
			'a scan of no component' => "\xFF\xD8" . $quantization . $unselected . self::SOF . $this->segment(TJPEG::SOS, "\x00") . 'ab' . $between . $this->segment(TJPEG::SOS, "\x05\x01\x00") . 'cd' . "\xFF\xD9",
			// A second frame is a picture of its own, with scans of its own: not even a table
			// defined again before the first scan is judged, since which frame it was for is
			// not for one frame header to say.
			'two frames' => "\xFF\xD8" . $quantization . $unselected . self::SOF . self::SOF . $this->scan() . 'ab' . "\xFF\xD9",
			'two frames, a table defined twice' => "\xFF\xD8" . $quantization . $this->segment(TJPEG::DHT, self::codes(0x00, 'KEEP-first')) . $this->segment(TJPEG::DHT, self::codes(0x00, 'a')) . self::SOF . self::SOF . $this->scan() . 'ab' . "\xFF\xD9",
			'a frame after the first scan' => "\xFF\xD8" . $quantization . $unselected . self::SOF . $this->scan() . 'ab' . self::SOF . $between . $this->scan() . 'cd' . "\xFF\xD9",
			// No frame before the scan: which tables the scan is decoded with is not said.
			'no frame before the scan' => "\xFF\xD8" . $this->segment(TJPEG::DHT, self::codes(0x00, 'KEEP-first')) . $this->segment(TJPEG::DHT, self::codes(0x00, 'a')) . $this->scan() . 'ab' . "\xFF\xD9",
			// Tables with no frame are tables for another file's picture.
			'tables alone' => "\xFF\xD8" . $quantization . $unselected . "\xFF\xD9",
		];
		foreach ($kept as $what => $file) {
			foreach ($this->readers() as $how => $read) {
				$jpeg = $read($file);
				self::assertSame($what === 'a scan of no component' ? ['image data not measured'] : [], array_keys($jpeg->getUnreadData()), "$what, $how");
				self::assertSame(0, $jpeg->clearPrivateData(), "$what, $how");
				self::assertSame(bin2hex($file), bin2hex($this->written($jpeg)), "$what, $how");
			}
		}

		// The same tables in a whole picture of one frame, where every scan has been asked.
		$whole = "\xFF\xD8" . $quantization . $unselected . self::SOF . $this->scan() . 'ab' . $between . $this->scan() . 'cd' . "\xFF\xD9";
		$this->assertTablesAreRemoved($whole, "\xFF\xD8" . $quantization . self::SOF . $this->scan() . 'ab' . $this->scan() . 'cd' . "\xFF\xD9", '2 segments, ');
	}

	public function testAQuantizationTableIsUsedByTheScansOfTheComponentsThatNameIt()
	{
		// A decoder takes a quantization table up at a scan of a component that names its
		// number, and one defined again after the last of those scans was used by nothing:
		// every quantization table the frame named was kept wherever it stood, and sixty-four
		// bytes a table could be carried past every scrub.
		$table = fn (int $name, string $fill): string => $this->segment(TJPEG::DQT, chr($name) . str_pad($fill, 64, "\x01"));
		$end = "\xFF\xD9";

		// After the only scan of a sequential picture.
		$picture = "\xFF\xD8" . $table(0, '') . self::SOF . $this->scan() . 'ab';
		$this->assertTablesAreRemoved($picture . $table(0, 'SECRET-after') . $end, $picture . $end, '1 segment, 65 bytes: ');

		// Defined again after the scan of the component that names it, before the scan of
		// another component that names another number: the second is used, the first not.
		$frame = $this->segment(TJPEG::SOF0, "\x08\x00\x10\x00\x18\x03" . "\x01\x11\x00" . "\x02\x11\x01" . "\x03\x11\x01");
		$first = $this->segment(TJPEG::SOS, "\x01\x01\x00" . "\x00\x3F\x00");
		$rest = $this->segment(TJPEG::SOS, "\x02\x02\x00\x03\x00" . "\x00\x3F\x00");
		$head = "\xFF\xD8" . $table(0, '') . $frame . $first . 'ab';
		$this->assertTablesAreRemoved(
			$head . $table(0, 'SECRET-latched') . $table(1, 'KEEP-later') . $rest . 'cd' . $end,
			$head . $table(1, 'KEEP-later') . $rest . 'cd' . $end,
			'1 segment, 65 bytes: ',
		);

		// A scan of a component the frame does not have says nothing of which it uses.
		$stray = $this->segment(TJPEG::SOS, "\x01\x07\x00" . "\x00\x3F\x00");
		$file = $head . $table(0, 'KEEP-stray') . $stray . 'cd' . $end;
		foreach ($this->readers() as $how => $read) {
			self::assertSame([], $read($file)->getUnreadData(), $how);
		}

		// In a progressive picture the tables the end of the image finds are used as well: a
		// decoder that dequantizes once every scan is in takes them up there.
		$progressive = "\xFF\xD8" . $table(0, '') . $this->segment(TJPEG::SOF2, substr(self::SOF, 4))
			. $this->scan(0, 0) . 'ab' . $this->scan(1, 63) . 'cd' . $table(0, 'KEEP-end') . $end;
		foreach ($this->readers() as $how => $read) {
			$jpeg = $read($progressive);
			self::assertSame([], $jpeg->getUnreadData(), $how);
			self::assertSame(0, $jpeg->clearPrivateData(), $how);
			self::assertSame(bin2hex($progressive), bin2hex($this->written($jpeg)), $how);
		}
	}

	public function testTheTablesThatStayAreWrittenInTheOrderTheyHadAndTheOthersCountedOnce()
	{
		// Which tables go was kept as a record of every table, and what was left of a
		// segment made by cutting each out of it in turn.  It is kept now as the runs of
		// the segment that stay: quantization tables a later scan takes up stay wherever
		// they are defined between the scans, beside one that goes, and with them what the
		// segment holds after its tables.
		$table = static fn (int $name, string $fill): string => chr($name) . str_pad($fill, 64, "\x01");
		// Three components, each naming its own quantization table: 0, 1 and 3.
		$frame = $this->segment(TJPEG::SOF0, "\x08\x00\x10\x00\x18\x03" . "\x01\x11\x00" . "\x02\x11\x01" . "\x03\x11\x03");
		$all = $this->segment(TJPEG::SOS, "\x03\x01\x00\x02\x00\x03\x00" . "\x00\x3F\x00");
		$head = "\xFF\xD8" . $this->segment(TJPEG::DQT, $table(0, ''))
			. $this->segment(TJPEG::DHT, self::codes(0x00, 'a') . self::codes(0x10, 'b')) . $frame;
		$file = $head
			. $this->segment(TJPEG::DAC, "\x00\x10\x00\x11\x00\x12" . 'T')   // one table three times and a byte: seven bytes, and counted as seven
			. $this->scan() . 'ab'
			. $this->segment(TJPEG::DQT, $table(0, 'one') . $table(1, 'two') . $table(2, 'SECRET-unnamed') . $table(3, 'three') . 'SECRET-tail')
			. $this->segment(TJPEG::DAC, '')   // the conditioning of a coder the picture has none of, holding nothing
			. $all . 'cd' . "\xFF\xD9";
		$kept = $this->segment(TJPEG::DQT, $table(0, 'one') . $table(1, 'two') . $table(3, 'three'));
		foreach ($this->readers() as $how => $read) {
			$jpeg = $read($file);
			$report = $jpeg->getUnreadData();
			self::assertSame(['tables the picture does not use', 'bytes past the end of a segment'], array_keys($report), $how);
			self::assertStringStartsWith('3 segments, ' . (7 + 65 + 0) . ' bytes: ', $report['tables the picture does not use'], $how);
			self::assertStringStartsWith('1 segment, 11 bytes: ', $report['bytes past the end of a segment'], $how);
			self::assertSame(2, $jpeg->clearPrivateData(TPrivacyCategory::UnknownBlock), $how);
			$out = $this->written($jpeg);
			self::assertSame(bin2hex($head . $this->scan() . 'ab' . $kept . $all . 'cd' . "\xFF\xD9"), bin2hex($out), $how);
			self::assertSame([], TJPEG::fromString($out)->getUnreadData(), $how);
		}

		// A file of two frames is not judged at all: which tables its scans take up is not
		// for one frame header to say.
		$twice = "\xFF\xD8" . $this->segment(TJPEG::DHT, self::codes(0x00, 'SECRET-first')) . $this->segment(TJPEG::DHT, self::codes(0x00, 'a') . self::codes(0x03, 'unselected'));
		$jpeg = TJPEG::fromString($twice . self::SOF . self::SOF . $this->scan() . 'ab' . "\xFF\xD9");
		self::assertArrayNotHasKey('tables the picture does not use', $jpeg->getUnreadData());
		self::assertSame(0, $jpeg->clearPrivateData());
	}

	public function testARestartIntervalDefinedAgainBeforeAScanUsesItIsReportedAndRemoved()
	{
		// A restart interval is a table of one number: one defined again before a scan has
		// used it is no part of the picture, and two bytes of anything a segment.
		$intervals = '';
		foreach (str_split('SECRET-spelled.', 2) as $two) {
			$intervals .= $this->segment(TJPEG::DRI, str_pad($two, 2, "\0"));
		}
		$last = $this->segment(TJPEG::DRI, "\x00\x00");
		$file = $this->minimalJpeg($intervals . $last);
		$jpeg = TJPEG::fromString($file);
		self::assertStringContainsString('restart intervals', $jpeg->getUnreadData()['tables the picture does not use']);
		self::assertSame(1, $jpeg->clearPrivateData(TPrivacyCategory::UnknownBlock));
		self::assertSame(bin2hex($this->minimalJpeg($last)), bin2hex($jpeg->toBinary()));

		// One the scan uses is kept, and so is one defined between the scans that the next
		// one uses.
		$used = "\xFF\xD8" . self::SOF . $this->segment(TJPEG::DRI, "\x00\x04") . self::SOS . 'scan' . $this->segment(TJPEG::DRI, "\x00\x08") . self::SOS . "more\xFF\xD9";
		self::assertSame([], TJPEG::fromString($used)->getUnreadData());
	}

	public function testTheSegmentsBetweenTheScansAreCountedAsParts()
	{
		// Each segment and stray run between the scans is a record once it is asked for,
		// and nothing counted them: two megabytes of four-byte segments after the first scan
		// ran a report out of memory.  They count with the segments before the scan, and a
		// file of more than its ceiling allows is refused by whatever asks.
		$file = "\xFF\xD8" . self::SOF . self::SOS . 'ab' . str_repeat("\xFF\xDB\x00\x02", 40) . "\xFF\xD9" . 'trailing';
		TJPEG::setMaxParts(20);
		try {
			foreach ($this->readers() as $how => $read) {
				$jpeg = $read($file);
				self::assertSame(24, $jpeg->getWidth(), $how);   // stated before the scan, and read without it
				foreach (['getUnreadData', 'clearPrivateData', 'getTrailingLength', 'removeTrailingData'] as $method) {
					try {
						$jpeg->$method();
						self::fail("$method() went through a scan of nothing but segments, $how");
					} catch (\Prado\Exceptions\TIOException $e) {
						self::assertStringContainsString('parts', $e->getMessage(), "$method, $how");
					}
				}
				self::assertSame(bin2hex($file), bin2hex($this->written($jpeg)), "$how: the refusals changed nothing");
			}
			TJPEG::setMaxParts(60);
			self::assertSame(8, TJPEG::fromString($file)->getTrailingLength());
		} finally {
			TJPEG::setMaxParts(null);
		}
	}

	public function testACarrierOfAnAppSegmentIsWrittenAsItWasReadAndWhatFollowsItIsReported()
	{
		// A JFIF header, a JFXX thumbnail and a camera's picture information were read
		// into an object and composed from it on every write: whatever the segment held
		// after them went the first time the file was saved with nothing changed, and
		// until then no scrub saw it.
		$jfif = "JFIF\0\x01\x02\x01\x00\x48\x00\x48\x01\x01" . 'rgb';
		$jfxx = "JFXX\0\x13\x01\x01" . 'rgb';
		$info = "[picture info]\r\nResolution=1\r\n[end]";
		$file = $this->minimalJpeg($this->segment(0xE0, $jfif . 'SECRET-jfif-tail') . $this->segment(0xE0, $jfxx . 'SECRET-jfxx-tail') . $this->segment(0xEC, $info . 'SECRET-info-tail'));
		$clean = $this->minimalJpeg($this->segment(0xE0, $jfif) . $this->segment(0xE0, $jfxx) . $this->segment(0xEC, $info));
		foreach ($this->readers() as $how => $read) {
			$jpeg = $read($file);
			self::assertSame('rgb', $jpeg->getJFIF()->getThumbnail(), $how);
			self::assertSame('rgb', $jpeg->getJFXX()->getThumbnail(), $how);
			self::assertSame(bin2hex($file), bin2hex($this->written($jpeg)), $how);

			// Set to what it already is, a carrier is still as it was read.
			$jpeg->setJFIF($jpeg->getJFIF());
			$jpeg->setJFXX($jpeg->getJFXX());
			$jpeg->setPictureInfo($jpeg->getPictureInfo());
			self::assertSame(bin2hex($file), bin2hex($this->written($jpeg)), $how);

			$unread = $jpeg->getUnreadData();
			self::assertSame(['bytes past the end of a segment', 'picture information'], array_keys($unread), $how);
			self::assertStringContainsString('3 segments', $unread['bytes past the end of a segment'], $how);
			self::assertSame(0, $jpeg->clearPrivateData(TPrivacyCategory::Location), $how);
			self::assertSame(1, $jpeg->clearPrivateData(TPrivacyCategory::UnknownBlock), $how);
			self::assertSame(bin2hex($clean), bin2hex($this->written($jpeg)), $how);
			self::assertSame(['picture information'], array_keys(TJPEG::fromString($clean)->getUnreadData()), $how);

			// The picture information is one block to a scrub by category, and goes whole
			// with the carriers that are not read.
			self::assertSame(1, $jpeg->clearPrivateData(TPrivacyCategory::UnreadCarrier), $how);
			self::assertNull($jpeg->getPictureInfo(), $how);
			self::assertStringNotContainsString('picture info', $this->written($jpeg), $how);
		}

		// One that is changed is written as it composes, and the others as they were read.
		$jpeg = TJPEG::fromString($file);
		$header = $jpeg->getJFIF();
		$header->setXDensity(96);
		$jpeg->setJFIF($header);
		$out = $jpeg->toBinary();
		self::assertStringNotContainsString('SECRET-jfif-tail', $out);
		self::assertStringContainsString($this->segment(0xE0, $jfxx . 'SECRET-jfxx-tail') . $this->segment(0xEC, $info . 'SECRET-info-tail'), $out);
		self::assertStringContainsString('2 segments', $jpeg->getUnreadData()['bytes past the end of a segment']);
		self::assertSame(96, TJPEG::fromString($out)->getJFIF()->getXDensity());

		$extension = $jpeg->getJFXX();
		$extension->setThumbnail('bgr');
		$jpeg->setJFXX($extension);
		$out = $jpeg->toBinary();
		self::assertStringNotContainsString('SECRET-jfxx-tail', $out);
		self::assertStringContainsString($this->segment(0xE0, "JFXX\0\x13\x01\x01" . 'bgr') . $this->segment(0xEC, $info . 'SECRET-info-tail'), $out);
	}

	public function testAHeaderAfterTheFirstScanIsHeldToItsDefinedLength()
	{
		// A scan header, a frame header and a DHP segment are as long as the components they
		// list, wherever they lie; what one holds past that is no part of the picture.
		$frame = "\x08\x00\x10\x00\x18\x01\x01\x11\x00";
		$found = [];
		foreach ([TJPEG::SOS => ["\x01\x01\x00\x00\x3F\x00", 'more'], 0xC0 => [$frame, ''], 0xDE => [$frame, '']] as $marker => [$header, $coded]) {
			$file = "\xFF\xD8" . self::SOF . self::SOS . 'scandata' . $this->segment($marker, $header . 'SECRET-after') . $coded . "\xFF\xD9";
			$jpeg = TJPEG::fromString($file);
			$found[$marker] = [array_keys($jpeg->getUnreadData()), $jpeg->clearPrivateData(), bin2hex($jpeg->toBinary())];
			$expected[$marker] = [['bytes past the end of a segment'], 1, bin2hex("\xFF\xD8" . self::SOF . self::SOS . 'scandata' . $this->segment($marker, $header) . $coded . "\xFF\xD9")];
		}
		// One too short to say how many components it lists goes whole, where a whole frame
		// stands ahead of it and a segment between it and the coded data, and one of nothing
		// holds nothing.
		$live = $this->segment(TJPEG::DRI, "\0\4");
		foreach (['a scan header of nothing' => [TJPEG::SOS, ''], 'a frame header of three bytes' => [0xC1, "\x08\x00\x10"], 'a DHP segment of five' => [0xDE, "\x08\x00\x10\x00\x18"]] as $what => [$marker, $header]) {
			$file = "\xFF\xD8" . self::SOF . self::SOS . 'scandata' . $live . $this->segment($marker, $header) . self::SOS . "more\xFF\xD9";
			$jpeg = TJPEG::fromString($file);
			$found[$what] = [array_keys($jpeg->getUnreadData()), $jpeg->clearPrivateData(), bin2hex($jpeg->toBinary())];
			$expected[$what] = $header === '' ? [[], 0, bin2hex($file)] : [['headers cut short'], 1, bin2hex("\xFF\xD8" . self::SOF . self::SOS . 'scandata' . $live . self::SOS . "more\xFF\xD9")];
		}
		self::assertSame($expected, $found);
	}

	public function testAHeaderThatEndsBeforeWhatItStatesIsNotPassedOverInSilence()
	{
		// Every byte of a header that states more components than it holds is the header's,
		// so nothing was past its end and nothing was said of it: a text in one stayed
		// through a scrub of everything.  One the picture is read without goes.
		$frame = $this->segment(0xC0, "\x08\x00\x10\x00\x18\xFFSECRET");
		$scan = $this->segment(TJPEG::SOS, "\xFFSECRET");
		$deep = $this->segment(0xDE, 'SECRETS');
		$interval = $this->segment(TJPEG::DRI, 'S');
		$table = $this->segment(TJPEG::DQT, "\x00" . str_repeat("\x01", 64));
		$again = $this->segment(TJPEG::DQT, "\x00" . str_repeat("\x02", 64));
		$lossless = $this->segment(0xF7, "\x08\x00\x10\x00\x18\x01\x01\x11\x00");
		$live = $this->segment(TJPEG::DRI, "\0\4");
		$reserved = $this->segment(0xF3, 'SECRET');
		$word = $this->segment(TJPEG::COM, 'SECRET');
		$start = "\xFF\xD8";
		$end = "\xFF\xD9";
		$whole = $start . $table . self::SOF . self::SOS . 'one' . self::SOS . 'two' . $end;
		$under = 'segments under a reserved marker';
		$between = 'segments between the scans';
		$tails = 'bytes past the end of a segment';
		$short = ['headers cut short'];
		$kept = ['image data not measured'];
		$cases = [
			'before the scan' => [$start . $deep . $frame . $interval . self::SOF . $table . $frame . self::SOS . 'one' . $end, $short, 1, $start . self::SOF . $table . self::SOS . 'one' . $end],
			'between the scans' => [$start . $table . self::SOF . self::SOS . 'one' . $again . $deep . $frame . $interval . $this->segment(TJPEG::DNL, 'S') . $scan . self::SOS . 'two' . $end, $short, 1, $start . $table . self::SOF . self::SOS . 'one' . $again . self::SOS . 'two' . $end],
			'ahead of fill' => [$start . self::SOF . self::SOS . 'one' . $scan . "\xFF" . self::SOS . 'two' . $end, $short, 1, $start . self::SOF . self::SOS . 'one' . "\xFF" . self::SOS . 'two' . $end],
			'ahead of the first scan header' => [$start . $table . self::SOF . $scan . $scan . self::SOS . 'one' . self::SOS . 'two' . $end, $short, 1, $whole],
			// With the fill before its marker, which would join what follows.
			'after the last scan' => [$start . $table . self::SOF . self::SOS . 'one' . self::SOS . 'two' . "\xFF" . $scan . $end, $short, 1, $whole],
			// What it stood beside is judged as it is without it, or a second scrub found more.
			'beside a table nothing uses' => [$start . $table . $frame . self::SOF . self::SOS . 'one' . self::SOS . 'two' . $again . $deep . $end, [...$short, 'tables the picture does not use'], 2, $whole],
			// The picture hangs on these: they are said to be there, and stay.
			'the frame' => [$start . $frame . self::SOS . 'one' . $end, $kept, 0, null],
			'the scan' => [$start . self::SOF . $scan . 'one' . $end, $kept, 0, null],
			'a later scan' => [$start . self::SOF . self::SOS . 'one' . $scan . 'two' . $end, $kept, 0, null],
			'the scan of a file that ends in it' => [$start . self::SOF . self::SOS . 'one' . $scan, $kept, 0, null],
			'the scan of a file that ends two bytes after it' => [$start . self::SOF . self::SOS . 'one' . $scan . 'tw', $kept, 0, null],
			// One the file ends inside states what it states: read as one of no components,
			// it was cut to the four bytes such a one has.
			'a scan header the file ends inside' => [$start . self::SOF . "\xFF\xDA\x00\x0C\x03\x01\x00\x02\x11\x03\x11", $kept, 0, null],
			// Damage makes a frame marker of coded data, which ImageIO decodes on behind it.
			'a frame after coded data' => [$start . self::SOF . self::SOS . 'one' . $frame . self::SOS . 'two' . $end, $kept, 0, null],
			'a DHP segment after coded data' => [$start . self::SOF . self::SOS . 'one' . $deep . $end, $kept, 0, null],
			'a frame where coded data begins' => [$start . self::SOF . self::SOS . $frame . $end, $kept, 0, null],
			'a frame after another and a scan header of no data' => [$start . self::SOF . self::SOS . 'one' . $deep . $scan . $frame . $end, [...$short, ...$kept], 1, $start . self::SOF . self::SOS . 'one' . $deep . $frame . $end],
			'a frame after coded data and what goes' => [$start . self::SOF . self::SOS . 'one' . $reserved . $frame . $end, [$under, ...$kept], 1, $start . self::SOF . self::SOS . 'one' . $frame . $end],
			'a frame after coded data and one of zeros' => [$start . self::SOF . self::SOS . 'one' . $this->segment(0xDE, "\0\0\0") . $frame . $end, $kept, 0, null],
			'a frame the file ends inside, after an interval' => [$start . self::SOF . self::SOS . 'one' . $live . "\xFF\xC0\x00\x11\x08SECRET", $kept, 0, null],
			'a later frame, with no whole one' => [$start . self::SOS . 'one' . $live . $frame . $end, $kept, 0, null],
			// Not where a segment that stays stands between, one of zeros among them.
			'a DHP segment after an interval, with no frame' => [$start . self::SOS . 'one' . $live . $deep . $end, $short, 1, $start . self::SOS . 'one' . $live . $end],
			'a frame after an interval' => [$start . self::SOF . self::SOS . 'one' . $live . $frame . self::SOS . 'two' . $end, $short, 1, $start . self::SOF . self::SOS . 'one' . $live . self::SOS . 'two' . $end],
			'a frame after a number of lines of zeros' => [$start . self::SOF . self::SOS . 'one' . $this->segment(TJPEG::DNL, "\0") . $frame . $end, $short, 1, $start . self::SOF . self::SOS . 'one' . $this->segment(TJPEG::DNL, "\0") . $end],
			'a frame after a scan header of no data and an interval' => [$start . self::SOF . self::SOS . 'one' . $live . $scan . $frame . self::SOS . 'two' . $end, $short, 1, $start . self::SOF . self::SOS . 'one' . $live . self::SOS . 'two' . $end],
			'a frame the file ends inside' => [$start . self::SOF . self::SOS . 'one' . "\xFF\xC0\x00\x11\x08\x00\x10\x00\x18\x03\x01", $kept, 0, null],
			'a whole frame of a segment the file ends inside' => [$start . self::SOF . self::SOS . 'one' . "\xFF\xC1\xE0\x61\x08\x00\x10\x00\x18\x01\x01\x11\x00SECRET", $kept, 0, null],
			'a DHP segment the file ends inside' => [$start . self::SOF . self::SOS . 'one' . "\xFF\xDE\x00\x40\x08SECRET", $kept, 0, null],
			'a frame of zeros the file ends inside' => [$start . self::SOF . self::SOS . 'one' . "\xFF\xC0\x00\x11\x00\x00\x00", [], 0, null],
			'a whole scan header of a segment the file ends inside' => [$start . self::SOF . "\xFF\xDA\x00\x14\x01\x01\x00\x00\x3F\x00SECRET", ['bytes past the end of a segment'], 1, $start . self::SOF . self::SOS],
			// What follows the first scan header is judged as the same scrub leaves it: judged
			// as it was, the header went with the second scrub.
			'the first scan, a comment and another' => [$start . self::SOF . $scan . $word . self::SOS . 'one' . $end, [...$short, $between], 2, $start . self::SOF . self::SOS . 'one' . $end],
			// Stray bytes behind a comment are the data of the scan once the comment is gone.
			'a scan, a comment and stray bytes' => [$start . self::SOF . self::SOS . 'one' . $word . $live . $scan . $word . 'gap' . self::SOS . 'two' . $end, [...$short, $between, 'bytes between the segments'], 3, $start . self::SOF . self::SOS . 'one' . $live . self::SOS . 'two' . $end],
			'the first scan, what no decoder reads and another' => [$start . $table . self::SOF . $scan . $reserved . $frame . $deep . $interval . $scan . $this->segment(TJPEG::DHT, 'words') . 'gap' . self::SOS . 'one' . $end, [...$short, $under, $tails, 'bytes between the segments'], 4, $start . $table . self::SOF . self::SOS . 'one' . $end],
			'the first scan, tables nothing uses and another' => [$start . $table . self::SOF . $scan . $this->segment(TJPEG::DQT, "\x03" . str_repeat("\x01", 64)) . $this->segment(TJPEG::DQT, "\x03" . str_repeat("\x01", 64) . 'words') . $this->segment(TJPEG::DHT, 'words') . $this->segment(TJPEG::DAC, "\0\1") . self::SOS . 'one' . $end, [...$short, 'tables the picture does not use', $tails], 3, $start . $table . self::SOF . self::SOS . 'one' . $end],
			'the first scan, an interval and another' => [$start . self::SOF . $scan . $live . self::SOS . 'one' . $end, $kept, 0, null],
			'the first scan, an empty table segment and another' => [$start . self::SOF . $scan . $this->segment(TJPEG::DQT, '') . self::SOS . 'one' . $end, $kept, 0, null],
			'the first scan and a table' => [$start . $table . self::SOF . $scan . $this->segment(TJPEG::DHT, 'words') . $end, [$tails, ...$kept], 1, $start . $table . self::SOF . $scan . $end],
			// The scan begins with a scan header, and none is left to begin it.
			'the only scan, of no data' => [$start . self::SOF . $scan . $end, $kept, 0, null],
			'the first scan, of no data, and no other' => [$start . self::SOF . $scan . $deep . $end, [...$short, ...$kept], 1, $start . self::SOF . $scan . $end],
			// Zeros hold nothing.
			'zeros' => [$start . $this->segment(0xDE, "\0\0\0") . self::SOF . self::SOS . 'one' . $this->segment(TJPEG::DRI, "\0") . self::SOS . 'two' . $end, [], 0, null],
			// The frame of JPEG-LS is a frame header like any other.
			'the frame of JPEG-LS' => [$start . $this->segment(0xF7, "\x08\x00\x10\x00\x18\xFFSECRET") . self::SOS . 'one' . $end, $kept, 0, null],
			'a second frame of JPEG-LS' => [$start . $lossless . self::SOS . 'one' . $live . $this->segment(0xF7, "\x08\x00\x10\x00\x18\xFFSECRET") . $end, $short, 1, $start . $lossless . self::SOS . 'one' . $live . $end],
			'and one after coded data' => [$start . $lossless . self::SOS . 'one' . $this->segment(0xF7, "\x08\x00\x10\x00\x18\xFFSECRET") . $end, $kept, 0, null],
			'what a frame of JPEG-LS holds past its end' => [$start . $this->segment(0xF7, "\x08\x00\x10\x00\x18\x01\x01\x11\x00SECRET") . self::SOS . 'one' . $end, ['bytes past the end of a segment'], 1, $start . $lossless . self::SOS . 'one' . $end],
			'what a second one holds past its end' => [$start . $lossless . self::SOS . 'one' . $this->segment(0xF7, "\x08\x00\x10\x00\x18\x01\x01\x11\x00SECRET") . $end, ['bytes past the end of a segment'], 1, $start . $lossless . self::SOS . 'one' . $lossless . $end],
			// In a file of another coding it is a segment under a reserved marker, and that alone.
			'a frame of JPEG-LS in another picture' => [$start . $this->segment(0xF7, "\x08\x00\x10\x00\x18\xFFSECRET") . self::SOF . self::SOS . 'one' . $this->segment(0xF7, "\x08\x00\x10\x00\x18\xFFSECRET") . $end, ['segments under a reserved marker'], 1, $start . self::SOF . self::SOS . 'one' . $end],
			'and no whole frame for the one there is' => [$start . $lossless . $frame . self::SOS . 'one' . $end, ['segments under a reserved marker', ...$kept], 1, $start . $frame . self::SOS . 'one' . $end],
		];
		$expected = [];
		$found = [];
		foreach ($cases as $what => [$file, $names, $removed, $left]) {
			foreach ($this->readers() as $how => $read) {
				$jpeg = $read($file);
				$found["$what, $how"] = [array_keys($jpeg->getUnreadData()), $jpeg->clearPrivateData(), bin2hex($out = $this->written($jpeg)), array_keys($read($out)->getUnreadData()), $read($out)->clearPrivateData()];
				$expected["$what, $how"] = [$names, $removed, bin2hex($left ?? $file), array_values(array_intersect($names, $kept)), 0];
			}
		}
		self::assertSame($expected, $found);

		// It is an unknown block, and told of with those alone.
		$jpeg = TJPEG::fromString($cases['the scan'][0]);
		self::assertStringStartsWith('1 header, 7 bytes: ', TJPEG::fromString($cases['the only scan, of no data'][0])->getUnreadData()['image data not measured']);
		self::assertSame([], $jpeg->getUnreadData(TPrivacyCategory::UnreadCarrier | TPrivacyCategory::TrailingData));
		self::assertStringStartsWith('1 header, 7 bytes: ', $jpeg->getUnreadData()['image data not measured']);
	}

	/** The results of a case, the file they end with in hex. */
	private static function inHex(array $cases): array
	{
		return array_map(static fn (array $case): array => [...array_slice($case, 0, -1), bin2hex(end($case))], $cases);
	}

	public function testAHeaderIsJudgedByWhatTheKindsAskedForLeaveAroundIt()
	{
		$scan = $this->segment(TJPEG::SOS, "\xFFSECRET");
		$deep = $this->segment(0xDE, 'SECRETS');
		$word = $this->segment(TJPEG::COM, 'SECRET');
		$start = "\xFF\xD8" . self::SOF;
		$end = "\xFF\xD9";
		$blocks = TPrivacyCategory::UnknownBlock;
		$carriers = TPrivacyCategory::UnreadCarrier;
		// The comment between the two goes with unread carriers: without them the scan
		// would have begun with it, and with them the header is the comment's to wait for.
		$first = $start . $scan . $word . self::SOS . 'one' . $end;
		$after = $start . self::SOS . 'one' . $word . $deep . self::SOS . 'two' . $end;
		$cases = [
			'the first header, unknown blocks' => [$first, [$blocks, $blocks], [['image data not measured'], 0, 0, $first]],
			'the first header, unread carriers and then unknown blocks' => [$first, [$carriers, $blocks, $blocks], [['segments between the scans'], 1, 1, 0, $start . self::SOS . 'one' . $end]],
			'the first header, unknown blocks and then everything' => [$first, [$blocks, TPrivacyCategory::All, $blocks], [['image data not measured'], 0, 2, 0, $start . self::SOS . 'one' . $end]],
			'the first header, a description' => [$first, [TPrivacyCategory::Description, $blocks | $carriers], [[], 0, 2, $start . self::SOS . 'one' . $end]],
			'after coded data, unknown blocks' => [$after, [$blocks, $blocks], [['headers cut short'], 1, 0, $start . self::SOS . 'one' . $word . self::SOS . 'two' . $end]],
			'after coded data, unread carriers and then unknown blocks' => [$after, [$carriers, $blocks], [['segments between the scans'], 1, 0, $start . self::SOS . 'one' . $deep . self::SOS . 'two' . $end]],
			'after coded data, both' => [$after, [$blocks | $carriers, $blocks], [['segments between the scans', 'image data not measured'], 1, 0, $start . self::SOS . 'one' . $deep . self::SOS . 'two' . $end]],
		];
		$expected = [];
		$found = [];
		foreach ($cases as $what => [$file, $scrubs, $results]) {
			foreach ($this->readers() as $how => $read) {
				$jpeg = $read($file);
				$again = $file;   // the file read again before each scrub
				$found["$what, $how"] = [array_keys($jpeg->getUnreadData($scrubs[0]))];
				$reread = $found["$what, $how"];
				foreach ($scrubs as $types) {
					$found["$what, $how"][] = $jpeg->clearPrivateData($types);
					$next = $read($again);
					$reread[] = $next->clearPrivateData($types);
					$again = $this->written($next);
				}
				$found["$what, $how"][] = $this->written($jpeg);
				$found["$what, $how, read again"] = [...$reread, $again];
				$expected["$what, $how"] = $results;
				$expected["$what, $how, read again"] = $results;
			}
		}
		self::assertSame(self::inHex($expected), self::inHex($found));

		// The kinds of a scrub are its own: a report asked for afterwards names them all.
		$jpeg = TJPEG::fromString($first);
		$jpeg->clearPrivateData($blocks);
		self::assertSame(['headers cut short', 'segments between the scans'], array_keys($jpeg->getUnreadData()));
	}

	public function testWhatADecoderReadsOfASegmentIsToldByItsMarkerAndItsBytes()
	{
		$table = "\x00" . str_repeat("\x01", 64);
		$box = TJPEG::JUMBF_IDENTIFIER . "\0\1\0\0\0\1";
		$cases = [
			'whole tables' => [TJPEG::DQT, $table, 65],
			'words after them' => [TJPEG::DQT, $table . 'words', 65],
			'a table cut short after them' => [TJPEG::DQT, $table . "\1words", null],
			'words of wide values after them' => [TJPEG::DQT, $table . "\x1Fwords", null],
			'zeros after them' => [TJPEG::DQT, $table . "\0\0", 67],
			'words' => [TJPEG::DHT, 'words', 0],
			'nothing' => [TJPEG::DHT, '', 0],
			'a comment' => [TJPEG::COM, 'words', 0],
			'a reserved marker' => [0xF3, 'words', 0],
			'an interval of one byte' => [TJPEG::DRI, "\1", null],
			'an interval and more' => [TJPEG::DRI, "\0\1more", 2],
			// A box of JPEG XT that goes on in the next segment is longer than this one.
			'a box in parts' => [TJPEG::APP11, $box . "\0\0\1\0SPECpart", 20],
			'a box and more' => [TJPEG::APP11, $box . "\0\0\0\x0CSPECpartmore", 20],
		];
		$found = [];
		foreach ($cases as $what => [$marker, $payload]) {
			$found[$what] = TJPEG::pictureLength($marker, $payload);
		}
		self::assertSame(array_map(static fn (array $case): ?int => $case[2], $cases), $found);

		// The tables a TIFF file holds for its strips: up to what ends them.
		$interval = $this->segment(TJPEG::DRI, "\0\1");
		$word = $this->segment(TJPEG::COM, 'word');
		$both = [[TJPEG::DRI, "\0\1"], [TJPEG::COM, 'word']];
		$streams = [
			"\xFF\xD8" . $interval . "\xFF\xFF" . $word . "\xFF\xD9" . $interval => $both,
			"\xFF\xD8" . $interval . $word . self::SOF . $interval => $both,
			"\xFF\xD8" . $interval . $word . $this->segment(0xF3, 'x') . $interval => $both,
			"\xFF\xD8" . $interval . $word . "\xFF\xDD\0\1" . $interval => $both,
			"\xFF\xD8" . $interval . $word . "\xFF\xDD\0\5\0" => $both,
			"\xFF\xD8" . $interval . $word . 'words' . $interval => $both,
			$interval . $word => [],
		];
		foreach ($streams as $stream => $segments) {
			self::assertSame($segments, iterator_to_array(TJPEG::tableSegments($stream), false), bin2hex($stream));
		}
	}

	public function testACarrierThatWasChangedIsWrittenOnceWhereItsFirstSegmentStood()
	{
		// A Photoshop block read from two segments and then changed is written as one
		// block where the first of them stood, and a JFIF header taken away is not written.
		$one = '8BIM' . pack('n', 0x03ED) . "\0\0" . pack('N', 16) . str_repeat("\0", 16);
		$two = '8BIM' . pack('n', 0x0BB8) . "\0\0" . pack('N', 4) . 'data';
		$three = '8BIM' . pack('n', 0x0BB9) . "\0\0" . pack('N', 4) . 'more';
		$jfif = $this->segment(0xE0, "JFIF\0\x01\x02\x01\x00\x48\x00\x48\x00\x00");
		$comment = $this->segment(TJPEG::COM, 'between');
		$file = $this->minimalJpeg($jfif . $this->segment(0xED, "Photoshop 3.0\0" . $one) . $comment . $this->segment(0xED, "Photoshop 3.0\0" . $two));
		foreach ($this->readers() as $how => $read) {
			$jpeg = $read($file);
			self::assertSame(bin2hex($file), bin2hex($this->written($jpeg)), $how);
			$jpeg->getPhotoshopIRB()->setResource(new \Prado\IO\Image\TPhotoshopResource(0x0BB9, 'more'));
			$jpeg->setJFIF(null);
			self::assertSame(bin2hex($this->minimalJpeg($this->segment(0xED, "Photoshop 3.0\0" . $one . $two . $three) . $comment)), bin2hex($this->written($jpeg)), $how);
		}

		// Bytes that run from the last segment to the end of the file with no marker among
		// them are bytes between the segments like any others.
		$file = "\xFF\xD8" . $comment . 'SECRET-no-marker-after';
		foreach ($this->readers() as $how => $read) {
			$jpeg = $read($file);
			self::assertSame('between', $jpeg->getComment(), $how);
			self::assertSame(['bytes between the segments'], array_keys($jpeg->getUnreadData()), $how);
			self::assertSame(bin2hex($file), bin2hex($this->written($jpeg)), $how);
			self::assertSame(1, $jpeg->clearPrivateData(TPrivacyCategory::UnknownBlock), $how);
			self::assertSame(bin2hex("\xFF\xD8" . $comment), bin2hex($this->written($jpeg)), $how);
		}
	}

	public function testTheFillAndTheStrayBytesOfARemovedSegmentGoWithIt()
	{
		// A comment between the scans with fill bytes before it and bytes that are no
		// segment after it.  Removed, it left its fill bytes to run into the stray bytes and
		// make a marker of them, and the stray bytes the report named stayed.
		$file = "\xFF\xD8" . self::SOF . self::SOS . 'scan' . "\xFF\xFF" . $this->segment(TJPEG::COM, 'SECRET-between') . "\x41\x20\x00SECRET-stray" . self::SOS . "more\xFF\xD9";
		$found = [];
		foreach ($this->readers() as $how => $read) {
			$jpeg = $read($file);
			$found[$how] = [$jpeg->clearPrivateData(), bin2hex($this->written($jpeg))];
		}
		$clean = [2, bin2hex("\xFF\xD8" . self::SOF . self::SOS . 'scan' . self::SOS . "more\xFF\xD9")];
		self::assertSame(['read whole' => $clean, 'read lazily' => $clean], $found);

		// Before the scan, an edit takes the fill bytes with the segment, and the bytes that
		// are no segment are written after the next one, where they stood after a segment.
		$jpeg = TJPEG::fromString($this->minimalJpeg("\xFF\xFF" . $this->segment(TJPEG::COM, 'a comment') . "\x41\x30\x00stray"));
		$jpeg->setComment(null);
		self::assertSame(bin2hex("\xFF\xD8" . self::SOF . "\x41\x30\x00stray" . self::SOS . "scandata\xFF\xD9"), bin2hex($jpeg->toBinary()));

		// So does a carrier taken out whose segment is written as nothing, and the fill bytes
		// of a segment a subclass takes out of the list.
		$packet = $this->segment(TJPEG::APP1, TJPEG::XMP_IDENTIFIER . TXMP::blank()->toPacketText(false));
		$jpeg = TJPEG::fromString($this->minimalJpeg($this->segment(TJPEG::COM, 'kept') . "\xFF\xFF" . $packet . "\x41\x30\x00stray"));
		$jpeg->setXmpText(null);
		self::assertSame(bin2hex($this->minimalJpeg($this->segment(TJPEG::COM, 'kept') . "\x41\x30\x00stray")), bin2hex($jpeg->toBinary()));
		$jpeg = TVendorJpeg::fromString($this->minimalJpeg($this->segment(TJPEG::COM, 'kept') . "\xFF\xFF" . $this->segment(TJPEG::COM, 'a comment') . "\x41\x30\x00stray"));
		$jpeg->replaceSegments(array_values(array_filter($jpeg->getSegments(), static fn (array $segment): bool => $segment['payload'] !== 'a comment')));
		self::assertSame(bin2hex($this->minimalJpeg($this->segment(TJPEG::COM, 'kept') . "\x41\x30\x00stray")), bin2hex($jpeg->toBinary()));
	}

	public function testTheFillBytesOfASegmentAfterAScanThatHasNoEndGoWithIt()
	{
		// A file with no end-of-image marker, whose scan is followed by fill bytes and a
		// segment under a reserved marker.  Removed, the segment left its fill bytes at the
		// end of the file, which the next reading reported as bytes between the segments and
		// the next scrub removed: a scrub that a second one found more to do after.
		$file = "\xFF\xD8" . self::SOF . self::SOS . 'scan' . "\xFF\xFF" . $this->segment(0x45, 'SECRET-trail');
		$found = [];
		foreach ($this->readers() as $how => $read) {
			$jpeg = $read($file);
			$removed = $jpeg->clearPrivateData();
			$written = $this->written($jpeg);
			$found[$how] = [$removed, bin2hex($written), TJPEG::fromString($written)->clearPrivateData()];
		}
		$clean = [1, bin2hex("\xFF\xD8" . self::SOF . self::SOS . 'scan'), 0];
		self::assertSame(['read whole' => $clean, 'read lazily' => $clean], $found);
	}

	public function testTheFillBytesOfASegmentTheFileCutsShortGoWithIt()
	{
		// A file that ends inside a segment, with fill bytes before it.  A scrub removed the
		// segment and wrote the fill bytes at the end of the file, where the next reading
		// found them as bytes between the segments.
		$file = "\xFF\xD8" . $this->segment(TJPEG::COM, 'SECRET-comment') . "\xFF\xFF\xFF" . "\xFF\xDB\x00\x43\x01\x05\x05";
		$found = [];
		foreach ($this->readers() as $how => $read) {
			$jpeg = $read($file);
			$removed = $jpeg->clearPrivateData();
			$written = $this->written($jpeg);
			$found[$how] = [$removed, bin2hex($written), TJPEG::fromString($written)->clearPrivateData()];
		}
		$clean = [2, bin2hex("\xFF\xD8"), 0];
		self::assertSame(['read whole' => $clean, 'read lazily' => $clean], $found);
	}

	public function testAFileCutShortAfterFillBytesIsWrittenAsItWasRead()
	{
		// Fill bytes and then a marker the file ends at: nothing was removed, and the fill
		// bytes were still dropped, so a file that was only read was written a byte short.
		$file = "\xFF\xD8" . $this->segment(TJPEG::COM, 'comment') . "\xFF\xFF\xE1";
		$found = [];
		foreach ($this->readers() as $how => $read) {
			$found[$how] = bin2hex($this->written($read($file)));
		}
		self::assertSame(['read whole' => bin2hex($file), 'read lazily' => bin2hex($file)], $found);
	}

	public function testAListOfSegmentsHandedBackUnchangedIsWrittenAsItWasRead()
	{
		// The records of getSegments() said nothing of where each lay, and handed back
		// unchanged they were taken for new ones: fill bytes before bytes that are no
		// segment were dropped as though their segment had gone, and stray bytes right
		// after the start of the image were moved past the next segment.  A record that is
		// taken out still takes its fill bytes with it.
		$files = [
			'cut short after fill bytes' => "\xFF\xD8" . $this->segment(TJPEG::COM, 'comment') . "\xFF\xFF\xE1",
			'stray bytes after the start of the image' => "\xFF\xD8\x01\x02\x03\x04" . substr($this->minimalJpeg($this->segment(TJPEG::COM, 'comment')), 2),
			'fill bytes before stray bytes' => $this->minimalJpeg($this->segment(TJPEG::COM, 'kept') . "\xFF\xFF" . $this->segment(TJPEG::COM, 'second') . "\x41\x30\x00stray"),
		];
		$readers = [
			'read whole' => static fn (string $bytes): TVendorJpeg => TVendorJpeg::fromString($bytes),
			'read lazily' => static fn (string $bytes): TVendorJpeg => TVendorJpeg::fromStreamLazy(TestIOHelper::dataResource($bytes)),
		];
		$found = [];
		foreach ($files as $what => $file) {
			foreach ($readers as $how => $read) {
				$jpeg = $read($file);
				$jpeg->replaceSegments($jpeg->getSegments());
				$found["$what, $how"] = bin2hex($this->written($jpeg)) === bin2hex($file);
			}
		}
		self::assertSame(array_fill_keys(array_keys($found), true), $found);

		$jpeg = TVendorJpeg::fromString($files['fill bytes before stray bytes']);
		$jpeg->replaceSegments(array_values(array_filter($jpeg->getSegments(), static fn (array $segment): bool => $segment['payload'] !== 'second')));
		self::assertSame(bin2hex($this->minimalJpeg($this->segment(TJPEG::COM, 'kept') . "\x41\x30\x00stray")), bin2hex($jpeg->toBinary()));
	}

	public function testARecordIsWrittenFromWhereItWasReadOnlyWhereThatPlaceHoldsIt()
	{
		// A record handed back says where it was read, and was written from there whatever
		// the place held: the records of another file read the bytes of this one, a warning
		// where they lay past its end; fill or stray bytes said to lie there were a
		// ValueError; a segment said to lie before the start wrote the end of the file; and
		// stray bytes made a segment of a marker of their own were written as the stray
		// bytes.  Each is written as the record says, as a record that says nothing is.
		$file = $this->minimalJpeg($this->segment(TJPEG::APP6, 'vendor-six') . $this->segment(TJPEG::COM, 'a comment') . "\x41\x30\x00\x05stray");
		$other = $this->minimalJpeg($this->segment(TJPEG::COM, str_repeat('c', 200)) . "\x41\x30\x00\x05stray" . $this->segment(TJPEG::APP7, 'other-seven'));
		$theirs = TVendorJpeg::fromString($other)->getSegments();
		$edits = [
			'the records of another file' => static fn (array $records): array => $theirs,
			'the records of another file after its own' => static fn (array $records): array => array_merge($records, $theirs),
			'stray bytes said to lie past the end' => static fn (array $records): array => [...$records, ['marker' => 0, 'kind' => 'gap', 'payload' => 'xx', 'read' => [100000, 2]]],
			'fill bytes said to lie past the end' => static fn (array $records): array => [...$records, ['marker' => 0xFF, 'kind' => 'fill', 'payload' => "\xFF", 'read' => [100000, 1]]],
			'a segment said to lie past the end' => static fn (array $records): array => [...$records, ['marker' => TJPEG::APP7, 'kind' => 'raw', 'payload' => 'xx', 'read' => [100000, 6]]],
			'a segment said to lie before the start' => static fn (array $records): array => [...$records, ['marker' => 0xD9, 'kind' => 'raw', 'payload' => '', 'read' => [-2, 4]]],
			'a segment given another marker' => static fn (array $records): array => array_map(static fn (array $record): array => $record['marker'] === TJPEG::APP6 ? ['marker' => TJPEG::APP8] + $record : $record, $records),
			'stray bytes made a segment' => static fn (array $records): array => array_map(static fn (array $record): array => $record['kind'] === 'gap'
				? ['marker' => 0x30, 'kind' => 'raw', 'payload' => substr($record['payload'], 4)] + $record : $record, $records),
			'stray bytes changed' => static fn (array $records): array => array_map(static fn (array $record): array => $record['kind'] === 'gap' ? ['payload' => strtoupper($record['payload'])] + $record : $record, $records),
			'stray bytes lengthened' => static fn (array $records): array => array_map(static fn (array $record): array => $record['kind'] === 'gap' ? ['payload' => $record['payload'] . '-more'] + $record : $record, $records),
			'a segment changed' => static fn (array $records): array => array_map(static fn (array $record): array => $record['marker'] === TJPEG::APP6 ? ['payload' => 'vendor-SIX'] + $record : $record, $records),
			'a segment lengthened' => static fn (array $records): array => array_map(static fn (array $record): array => $record['marker'] === TJPEG::APP6 ? ['payload' => 'vendor-six-and-more'] + $record : $record, $records),
			'a segment said to be of no length at all' => static fn (array $records): array => [...$records, ['marker' => TJPEG::APP7, 'kind' => 'raw', 'payload' => 'xx', 'read' => [2, -1]]],
			'a segment said to be shorter than its header' => static fn (array $records): array => [...$records, ['marker' => TJPEG::APP6, 'kind' => 'raw', 'payload' => '', 'read' => [2, 2]]],
			'a segment said to hold less than it states' => static fn (array $records): array => [...$records, ['marker' => TJPEG::APP6, 'kind' => 'raw', 'payload' => 'vendor-s', 'read' => [2, 12]]],
			'a segment said to hold more than it states' => static fn (array $records): array => [...$records, ['marker' => TJPEG::APP6, 'kind' => 'raw', 'payload' => 'vendor-six' . "\xFF\xFE\x00\x0Ba ", 'read' => [2, 20]]],
		];
		$found = [];
		$expected = [];
		TestErrors::throwOnWarnings();
		try {
			foreach ($this->vendorReaders() as $how => $read) {
				foreach ($edits as $what => $edit) {
					$records = $edit($read($file)->getSegments());
					$jpeg = $read($file);
					$jpeg->replaceSegments($records);
					$found["$what, $how"] = bin2hex($this->written($jpeg));
					$plain = $read($file);
					$plain->replaceSegments(array_map(static fn (array $record): array => array_diff_key($record, ['read' => true]), $records));
					$expected["$what, $how"] = bin2hex($this->written($plain));
				}
			}
		} finally {
			TestErrors::restore();
		}
		self::assertSame($expected, $found);
	}

	public function testASubclassAddsARecordWithAPlaceOnlyWhereThatPlaceHoldsIt()
	{
		// A record a subclass adds may say where it was read, and is written from there:
		// only where the place holds it, and never for a carrier, whose segments are where
		// the parse read them.
		$file = $this->minimalJpeg($this->segment(TJPEG::COM, 'a comment') . $this->segment(TJPEG::APP2, "ICC_PROFILE\0\x01\x01" . ICCProfileBuilder::sRgb()));
		$records = [
			[TJPEG::COM, 'raw', 'a comment', [2, 13]],
			[TJPEG::APP7, 'raw', 'xx', [100000, 6]],
			[TJPEG::COM, 'raw', 'a COMMENT', [2, 13]],
			[TJPEG::APP2, 'icc', '', [15, 14]],
		];
		$found = [];
		$expected = [];
		TestErrors::throwOnWarnings();
		try {
			foreach ($records as $at => [$marker, $kind, $payload, $read]) {
				$jpeg = TVendorJpeg::fromString($file);
				$jpeg->addRecord($marker, $kind, $payload, $read);
				$found[$at] = [bin2hex($this->written($jpeg)), array_map(static fn (array $record): ?array => $record['read'] ?? null, $jpeg->getSegments())];
				$plain = TVendorJpeg::fromString($file);
				$plain->addRecord($marker, $kind, $payload, null);
				$places = array_map(static fn (array $record): ?array => $record['read'] ?? null, $plain->getSegments());
				$expected[$at] = [bin2hex($this->written($plain)), $at === 0 ? [...array_slice($places, 0, -1), $read] : $places];
			}
		} finally {
			TestErrors::restore();
		}
		self::assertSame($expected, $found);
	}

	public function testASegmentTheFileCutsShortIsWrittenAsItWasReadOnlyWhileItIsLast()
	{
		// A comment that states more than the file holds of it, read at the end of the
		// file.  Handed back ahead of the segment it followed, it was written from where it
		// was read, stating that length still, and swallowed the segment after it.
		$file = "\xFF\xD8" . $this->segment(TJPEG::APP6, 'vendor') . "\xFF\xFE\x00\x64" . 'cut-comment';
		$found = [];
		foreach ($this->vendorReaders() as $how => $read) {
			$jpeg = $read($file);
			[$vendor, $comment] = $jpeg->getSegments();
			$jpeg->replaceSegments([$comment, $vendor]);
			$moved = $this->written($jpeg);
			$jpeg->replaceSegments([$comment]);
			$found[$how] = [bin2hex($moved), array_column(TJPEG::fromString($moved)->getSegments(), 'payload'), bin2hex($this->written($jpeg))];
		}
		$written = [bin2hex("\xFF\xD8" . $this->segment(TJPEG::COM, 'cut-comment') . $this->segment(TJPEG::APP6, 'vendor')), ['cut-comment', 'vendor'], bin2hex("\xFF\xD8\xFF\xFE\x00\x64cut-comment")];
		self::assertSame(['read whole' => $written, 'read lazily' => $written], $found);
	}

	public function testACarrierHandedBackWithoutEachOfItsSegmentsOnceIsComposedWhole()
	{
		// The segments of a carrier handed back with one of them taken out, or one twice,
		// were written as they were read, each from its place: a profile missing a part,
		// one with a part twice that the next reading took for a second profile, and a
		// packet that names an extension that was no longer there.  A carrier is written
		// as it was read only from all of its places, each once.
		$profile = ICCProfileBuilder::sRgb();
		$third = intdiv(strlen($profile), 3);
		$parts = [substr($profile, 0, $third), substr($profile, $third, $third), substr($profile, 2 * $third)];
		$icc = $this->minimalJpeg(implode('', array_map(fn (int $at): string => $this->segment(TJPEG::APP2, "ICC_PROFILE\0" . chr($at + 1) . "\x03" . $parts[$at]), [0, 1, 2])));
		$text = '<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">'
			. '<rdf:Description rdf:about="" xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:source>extended-source</dc:source></rdf:Description></rdf:RDF></x:xmpmeta>';
		$digest = strtoupper(md5($text));
		$half = intdiv(strlen($text), 2);
		$extension = fn (int $offset, string $part): string => $this->segment(TJPEG::APP1, TJPEG::XMP_EXTENSION_IDENTIFIER . $digest . pack('NN', strlen($text), $offset) . $part);
		$xmp = $this->minimalJpeg($this->mainNaming($digest) . $extension(0, substr($text, 0, $half)) . $extension($half, substr($text, $half)));
		$without = static function (string $kind, int $which): \Closure {
			return static function (array $records) use ($kind, $which): array {
				$count = 0;
				return array_values(array_filter($records, static fn (array $record): bool => $record['kind'] !== $kind || ++$count !== $which));
			};
		};
		$twice = static fn (array $records): array => array_merge(...array_map(static fn (array $record): array => $record['kind'] === 'icc' ? [$record, $record] : [$record], $records));
		$cases = [
			'a part of the profile taken out' => [$icc, $without('icc', 2)],
			'each part of the profile twice' => [$icc, $twice],
			'the extension taken out' => [$xmp, static fn (array $records): array => array_values(array_filter($records, static fn (array $record): bool => $record['kind'] !== 'xmpext'))],
			'a part of the extension taken out' => [$xmp, $without('xmpext', 1)],
		];
		$found = [];
		foreach ($this->vendorReaders() as $how => $read) {
			foreach ($cases as $what => [$file, $edit]) {
				$jpeg = $read($file);
				$jpeg->replaceSegments($edit($jpeg->getSegments()));
				$again = TJPEG::fromString($this->written($jpeg));
				$found["$what, $how"] = [$again->getICCProfile() === ($file === $icc ? $profile : null), str_contains((string) $again->getXmpText(), 'extended-source') === ($file === $xmp), $again->getUnreadData()];
			}
		}
		self::assertSame(array_fill_keys(array_keys($found), [true, true, []]), $found);
	}

	/** @return array<string, callable(string): TVendorJpeg> */
	private function vendorReaders(): array
	{
		return [
			'read whole' => static fn (string $bytes): TVendorJpeg => TVendorJpeg::fromString($bytes),
			'read lazily' => static fn (string $bytes): TVendorJpeg => TVendorJpeg::fromStreamLazy(TestIOHelper::dataResource($bytes)),
		];
	}

	public function testTheIndexIsCorrectedWhereStrayBytesBeforeItWaitForTheNextSegment()
	{
		// A comment, stray bytes, then the index.  Once a scrub took the comment out, the
		// stray bytes waited for the index to be written ahead of them, and the index was
		// looked up by the count of what was written before it: the stray bytes were taken
		// for it, it was not corrected, and the further image was lost to the next scrub.
		$second = $this->minimalJpeg();
		$file = $this->multiPicture([[$second]], ['head' => $this->segment(TJPEG::COM, 'SECRET-comment') . "\x01\x02\x03\x04"]);
		$found = [];
		foreach ($this->readers() as $how => $read) {
			$jpeg = $read($file);
			$removed = $jpeg->clearPrivateData(TPrivacyCategory::Description);
			$out = $this->written($jpeg);
			$found[$how] = [$removed, str_contains($out, 'SECRET'), array_column($this->readIndex($out)['entries'], 1), array_keys(TJPEG::fromString($out)->getUnreadData())];
		}
		$clean = [1, false, [null, $second], ['bytes between the segments']];
		self::assertSame(['read whole' => $clean, 'read lazily' => $clean], $found);
	}

	public function testAnExtendedPacketOfPropertiesOfNoKnownPurposeIsMergedWhole()
	{
		// Properties this library does not know are merged like any other, and the packet
		// reports them.  They were reported a second time, as the segments not merged
		// whole, and counted twice by the scrub that removed them.
		$text = '<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">'
			. '<rdf:Description rdf:about="" xmlns:GDepth="http://ns.google.com/photos/1.0/depthmap/">'
			. '<GDepth:Format>RangeInverse</GDepth:Format></rdf:Description></rdf:RDF></x:xmpmeta>';
		$digest = strtoupper(md5($text));
		$file = $this->minimalJpeg($this->mainNaming($digest)
			. $this->segment(TJPEG::APP1, TJPEG::XMP_EXTENSION_IDENTIFIER . $digest . pack('N', strlen($text)) . pack('N', 0) . $text));
		$jpeg = TJPEG::fromString($file);
		$alone = TXMP::parse((string) $jpeg->getXmpText());
		self::assertNotFalse($alone);
		$unread = array_keys($jpeg->getUnreadData());
		$removed = $jpeg->clearPrivateData(TPrivacyCategory::UnknownBlock);
		$out = $jpeg->toBinary();
		$found = [$unread, $removed, str_contains($out, 'RangeInverse'), TJPEG::fromString($out)->getUnreadData()];
		self::assertSame([['XMP properties of unknown purpose'], $alone->clearPrivateData(TPrivacyCategory::UnknownBlock), false, []], $found);
	}

	public function testMarkupAnExtendedPacketCarriesIntoTheMergedPacketIsReportedOnce()
	{
		// A comment, an instruction or text inside a description of the extension is
		// carried into the packet the two are merged into, which reports it.  It was
		// reported a second time, as the segments not merged whole, and counted twice.
		$found = [];
		foreach (['a comment' => '<!--SECRET-->', 'an instruction' => '<?note SECRET?>', 'text' => 'SECRET'] as $what => $markup) {
			$text = '<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">'
				. '<rdf:Description rdf:about="" xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:source>v</dc:source>' . $markup . '</rdf:Description></rdf:RDF></x:xmpmeta>';
			$digest = strtoupper(md5($text));
			$jpeg = TJPEG::fromString($this->minimalJpeg($this->mainNaming($digest)
				. $this->segment(TJPEG::APP1, TJPEG::XMP_EXTENSION_IDENTIFIER . $digest . pack('N', strlen($text)) . pack('N', 0) . $text)));
			$alone = TXMP::parse((string) $jpeg->getXmpText());
			self::assertNotFalse($alone, $what);
			$unread = array_keys($jpeg->getUnreadData());
			$removed = $jpeg->clearPrivateData(TPrivacyCategory::UnknownBlock);
			$found[$what] = [$unread, $removed === $alone->clearPrivateData(TPrivacyCategory::UnknownBlock), str_contains($jpeg->toBinary(), 'SECRET')];
		}
		$once = [['XMP properties of unknown purpose'], true, false];
		self::assertSame(['a comment' => $once, 'an instruction' => $once, 'text' => $once], $found);
	}

	public function testWhatAMergeDropsOfAnExtendedPacketIsReportedWhateverItRemovesItUnder()
	{
		// The name of a description of the extension that holds no property, and the
		// toolkit named on its wrapper, are not merged: the segments written as they were
		// read still held them, and as a scrub would remove them under a category of their
		// own, they were not counted as lost, not reported, and left by every scrub.  The
		// toolkit the main packet names alike is no loss, as the files of the tools that
		// write extended packets have it.
		$open = static fn (string $toolkit): string => '<x:xmpmeta xmlns:x="adobe:ns:meta/" x:xmptk="' . $toolkit . '"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">';
		$close = '</rdf:RDF></x:xmpmeta>';
		$property = '<rdf:Description rdf:about="" xmlns:tiff="http://ns.adobe.com/tiff/1.0/"><tiff:Orientation>1</tiff:Orientation></rdf:Description>';
		$found = [];
		foreach ([
			'the name of a description of no property' => $open('Tool 1.0') . $property . '<rdf:Description rdf:about="SECRET-about"/>' . $close,
			'another toolkit' => $open('SECRET-tool') . $property . $close,
			'the toolkit the main packet names' => $open('Tool 1.0') . $property . $close,
		] as $what => $text) {
			$digest = strtoupper(md5($text));
			$main = $open('Tool 1.0') . '<rdf:Description rdf:about="" xmlns:xmpNote="http://ns.adobe.com/xmp/note/" xmpNote:HasExtendedXMP="' . $digest . '"/>' . $close;
			$file = $this->minimalJpeg($this->segment(TJPEG::APP1, TJPEG::XMP_IDENTIFIER . $main)
				. $this->segment(TJPEG::APP1, TJPEG::XMP_EXTENSION_IDENTIFIER . $digest . pack('NN', strlen($text), 0) . $text));
			$jpeg = TJPEG::fromString($file);
			$unread = array_keys($jpeg->getUnreadData());
			$jpeg->clearPrivateData();
			$found[$what] = [$unread, str_contains($jpeg->toBinary(), 'SECRET'), TJPEG::fromString($file)->toBinary() === $file];
		}
		self::assertSame([
			'the name of a description of no property' => [['XMP segments not merged whole'], false, true],
			'another toolkit' => [['XMP segments not merged whole'], false, true],
			'the toolkit the main packet names' => [[], false, true],
		], $found);
	}

	public function testWhatAnApp11SegmentHoldsAfterItsBoxIsReportedAndRemoved()
	{
		// A box of JPEG XT states its length as JUMBF does, in the same framing: what the
		// segment holds past it is no part of the picture.  So is what follows a box stated
		// in the long form, and a segment too short to state one is not judged.
		$long = 'JP' . pack('nN', 2, 1) . pack('N', 1) . 'RESI' . pack('NN', 0, 18) . 'xy';
		$found = [];
		foreach (['short' => 'JP' . pack('nN', 1, 1) . pack('N', 10) . 'SPEC' . 'xy', 'long' => $long] as $how => $segment) {
			$jpeg = TJPEG::fromString($this->minimalJpeg($this->segment(0xEB, $segment . 'SECRET-after')));
			$found[$how] = [array_keys($jpeg->getUnreadData()), $jpeg->clearPrivateData(), bin2hex($jpeg->toBinary())];
			$expected[$how] = [['bytes past the end of a segment'], 1, bin2hex($this->minimalJpeg($this->segment(0xEB, $segment)))];
		}
		$short = $this->minimalJpeg($this->segment(0xEB, 'JP' . pack('nN', 1, 1) . 'SP'));
		$found['too short'] = [array_keys(TJPEG::fromString($short)->getUnreadData())];
		$expected['too short'] = [['application segments of unknown purpose']];
		// A box that states less than its own header, in either form, says nothing of where
		// it ends: the segment is not judged by it, and nothing in it is reported.
		foreach (['under its header' => 'JP' . pack('nN', 1, 1) . pack('N', 4) . 'SPEC', 'under its long header' => 'JP' . pack('nN', 1, 1) . pack('N', 1) . 'SPEC' . pack('NN', 0, 12)] as $how => $segment) {
			$found[$how] = array_keys(TJPEG::fromString($this->minimalJpeg($this->segment(0xEB, $segment . 'after')))->getUnreadData());
			$expected[$how] = [];
		}
		self::assertSame($expected, $found);
	}

	public function testOnlyTheSegmentsAnIccProfileCountsAreItsOwnAndOnlyTheBytesItStates()
	{
		// Joined by number alone, a second segment under a number replaced the first, one
		// past the count was joined on, and both were written back; and the bytes a
		// segment held after the length the profile states were part of it to every scrub.
		$profile = ICCProfileBuilder::sRgb();
		$part = static fn (int $number, int $count, string $bytes): string => "ICC_PROFILE\0" . chr($number) . chr($count) . $bytes;
		$file = $this->minimalJpeg(
			$this->segment(0xE2, $part(1, 1, $profile . 'SECRET-icc-tail'))
			. $this->segment(0xE2, $part(1, 1, 'SECRET-icc-again'))
			. $this->segment(0xE2, $part(2, 1, 'SECRET-icc-beyond'))
			. $this->segment(0xE2, $part(1, 2, 'SECRET-icc-counted-otherwise')),
		);
		foreach ($this->readers() as $how => $read) {
			$jpeg = $read($file);
			self::assertSame($profile . 'SECRET-icc-tail', $jpeg->getICCProfile(), $how);
			self::assertSame(bin2hex($file), bin2hex($this->written($jpeg)), $how);
			$unread = $jpeg->getUnreadData();
			self::assertSame(['ICC segments not read', 'bytes after the end of the ICC profile'], array_keys($unread), $how);
			self::assertStringContainsString('3 segments', $unread['ICC segments not read'], $how);
			self::assertStringContainsString('15 bytes', $unread['bytes after the end of the ICC profile'], $how);
			self::assertSame(0, $jpeg->clearPrivateData(TPrivacyCategory::Location), $how);
			self::assertSame(1, $jpeg->clearPrivateData(TPrivacyCategory::UnknownBlock), $how);
			self::assertSame($profile, $jpeg->getICCProfile(), $how);
			self::assertSame(1, $jpeg->clearPrivateData(TPrivacyCategory::UnreadCarrier), $how);
			self::assertSame(bin2hex($this->minimalJpeg($this->segment(0xE2, $part(1, 1, $profile)))), bin2hex($this->written($jpeg)), $how);
		}
	}

	public function testAProfileThatIsRemovedTakesTheSegmentsOfTheProfilesNotReadWithIt()
	{
		// Two profiles under the same number: the first is read and the second is an unread
		// carrier.  The first emptied by a scrub and removed, the second was the file's
		// profile the next time the file was read, and a second scrub found it.
		$part = static fn (string $bytes): string => "ICC_PROFILE\0\x01\x01" . $bytes;
		$profile = static function (string $text): string {
			$bytes = str_repeat("\0", 128) . pack('N', 1) . pack('NNN', 0x41000000, 144, 12) . "text\0\0\0\0" . $text;
			$bytes = substr_replace(substr_replace(substr_replace($bytes, 'acsp', 36, 4), "\x02\x10\0\0", 8, 4), 'RGB XYZ ', 16, 8);
			return substr_replace($bytes, pack('N', strlen($bytes)), 0, 4);
		};
		$file = $this->minimalJpeg($this->segment(0xE2, $part($profile('one'))) . $this->segment(0xE2, $part($profile('two'))));
		$jpeg = TJPEG::fromString($file);
		self::assertSame(1, $jpeg->clearPrivateData(TPrivacyCategory::UnknownBlock));
		$out = $jpeg->toBinary();
		self::assertSame([bin2hex($this->minimalJpeg()), 0], [bin2hex($out), TJPEG::fromString($out)->clearPrivateData()]);
	}

	public function testNoMoreFurtherCopiesAreListedThanAreRead()
	{
		// Twenty packets beside the one that is read: sixteen are cleaned by category, one
		// at a time, and the rest are carriers that are not read.  All twenty were listed
		// with their bytes, a second copy of each, to be told that four were too many.
		$packet = static function (string $creator): string {
			$xmp = TXMP::blank();
			$xmp->setProperty(TXMP::NS_DC, 'creator', $creator);
			return TJPEG::XMP_IDENTIFIER . $xmp->toPacketText(false);
		};
		$segments = '';
		for ($copy = 0; $copy <= 20; $copy++) {
			$segments .= $this->segment(0xE1, $packet(sprintf('SECRET-%02d', $copy)));
		}
		$file = $this->minimalJpeg($segments);
		foreach ($this->readers() as $how => $read) {
			$jpeg = $read($file);
			$unread = $jpeg->getUnreadData();
			self::assertSame(['XMP segments not read'], array_keys($unread), $how);
			self::assertStringContainsString('4 segments', $unread['XMP segments not read'], $how);
			self::assertSame(17, $jpeg->clearPrivateData(TPrivacyCategory::Author), $how);
			$out = $this->written($jpeg);
			self::assertSame(4, substr_count($out, 'SECRET-'), $how);
			self::assertStringContainsString('SECRET-17', $out, $how);
			self::assertSame(1, $jpeg->clearPrivateData(TPrivacyCategory::UnreadCarrier), $how);
			self::assertStringNotContainsString('SECRET-', $this->written($jpeg), $how);
		}
	}

	public function testTheNumberOfLinesIsReadWhereTheStandardPutsIt()
	{
		// A DNL segment states the lines of a frame that stated none, and comes after
		// that frame's first scan.  One met before the frame gave the picture its height,
		// and the frame header that followed was then not read: a height and no width.
		$file = $this->minimalJpeg($this->segment(TJPEG::DNL, "\x00\x07"));
		foreach ($this->readers() as $how => $read) {
			$jpeg = $read($file);
			self::assertSame([24, 16], [$jpeg->getWidth(), $jpeg->getHeight()], $how);
			self::assertSame(['segments out of place'], array_keys($jpeg->getUnreadData()), $how);
			self::assertSame(bin2hex($file), bin2hex($this->written($jpeg)), $how);
			self::assertSame(1, $jpeg->clearPrivateData(TPrivacyCategory::UnknownBlock), $how);
			self::assertSame(bin2hex($this->minimalJpeg()), bin2hex($this->written($jpeg)), $how);
		}

		// Where the standard puts it, it is read, by both readers: the lazy one left the
		// scan unread and the height at none.
		$open = "\xFF\xC0\x00\x0B\x08\x00\x00\x00\x18\x01\x01\x11\x00";   // a frame of 24 columns that states no lines
		$file = "\xFF\xD8" . $open . self::SOS . 'scandata' . $this->segment(TJPEG::DNL, "\x00\x20") . "\xFF\xD9";
		foreach ($this->readers() as $how => $read) {
			$jpeg = $read($file);
			self::assertSame([24, 32], [$jpeg->getWidth(), $jpeg->getHeight()], $how);
			self::assertSame([], $jpeg->getUnreadData(), $how);
			self::assertSame(bin2hex($file), bin2hex($this->written($jpeg)), $how);
		}

		// A frame that states its lines keeps them whatever a DNL says after.
		$file = "\xFF\xD8" . self::SOF . self::SOS . 'scandata' . $this->segment(TJPEG::DNL, "\x00\x20") . "\xFF\xD9";
		foreach ($this->readers() as $how => $read) {
			$jpeg = $read($file);
			self::assertSame([24, 16], [$jpeg->getWidth(), $jpeg->getHeight()], $how);
		}
	}

	public function testAPictureWhoseHeightIsNotFoundIsRefusedEveryTimeItIsAskedFor()
	{
		// A frame of no height, looked for its number of lines after the scan, where more
		// segments lie than the file may have: the first ask threw, and the second answered
		// none, the walk having been noted as made.
		$file = "\xFF\xD8" . $this->segment(0xC0, "\x08\x00\x00\x00\x10\x01\x01\x11\x00") . self::SOS . "\x00" . str_repeat($this->segment(TJPEG::COM, ''), 40) . "\xFF\xD9";
		$asks = [];
		TJPEG::setMaxParts(20);
		try {
			foreach ($this->readers() as $how => $read) {
				$jpeg = $read($file);
				foreach ([1, 2] as $ask) {
					try {
						$asks["$how, ask $ask"] = $jpeg->getHeight();
					} catch (TIOException $e) {
						$asks["$how, ask $ask"] = 'refused';
					}
				}
			}
		} finally {
			TJPEG::setMaxParts(null);
		}
		self::assertSame(['refused'], array_values(array_unique($asks)));
	}

	public function testAJpegLsFrameIsThePicturesAndItsCodedDataIsWalkedByItsOwnRule()
	{
		// A file whose only frame is JPEG-LS (T.87: SOF55, marker F7) keeps it through a
		// scrub, and so does its preset parameters segment (LSE, F8).  In its coded data an
		// FF followed by a byte under 80 is data: a scan that holds FF 7F does not end there.
		$frame = $this->segment(0xF7, "\x08\x00\x04\x00\x04\x01\x01\x11\x00");
		$preset = $this->segment(0xF8, "\x01\x00\xFF\x00\x01\x00\x02\x00\x03\x00\x40");
		$scan = $this->segment(TJPEG::SOS, "\x01\x01\x00\x00\x00\x00") . "\x00\xFF\x7F\xFF\x30\x01\xFF\xFF\xD9";
		$file = "\xFF\xD8" . $this->segment(TJPEG::COM, 'SECRET-comment') . $frame . $preset . $scan;
		$jpeg = TJPEG::fromString($file);
		self::assertTrue($jpeg->getIsJpegLs());
		self::assertSame([[], 1], [$jpeg->getUnreadData(), $jpeg->clearPrivateData()]);
		self::assertSame(bin2hex("\xFF\xD8" . $frame . $preset . $scan), bin2hex($jpeg->toBinary()));

		// A frame of another coding put in its place has the coded data walked by that
		// coding's rule, where FF 30 is a marker.
		$other = TVendorJpeg::fromString("\xFF\xD8" . $frame . $this->segment(TJPEG::SOS, "\x01\x01\x00\x00\x00\x00") . "\x00\xFF\x30\x00\x06abcd\x00\xFF\xD9");
		self::assertSame([], $other->getUnreadData());
		$other->replaceSegments(array_map(static fn (array $segment): array => $segment['marker'] === 0xF7 ? ['marker' => 0xC0, 'kind' => 'raw', 'payload' => $segment['payload']] : $segment, $other->getSegments()));
		self::assertFalse($other->getIsJpegLs());
		self::assertContains('segments under a reserved marker', array_keys($other->getUnreadData()));

		// Beside a frame of another coding, F7 and F8 are what they are to that coding: not
		// the picture's.
		$mixed = TJPEG::fromString($this->minimalJpeg($this->segment(0xF7, 'SECRET-f7')));
		self::assertFalse($mixed->getIsJpegLs());
		self::assertSame(['segments under a reserved marker'], array_keys($mixed->getUnreadData()));
	}

	public function testAPhotoshopBlockAScrubTookLooseBytesFromIsNotWrittenAsItWasRead()
	{
		// The block is told apart by its resources, and written as the segments it was
		// read from while they are the same.  The bytes it holds that are no resource's
		// are not among them: dropped by a scrub, they were written back with the block.
		$resource = '8BIM' . pack('n', 0x03ED) . "\0\0" . pack('N', 16) . str_repeat("\0", 16);
		$file = $this->minimalJpeg($this->segment(0xED, "Photoshop 3.0\0" . $resource . 'SECRET-loose-bytes'));
		foreach ($this->readers() as $how => $read) {
			$jpeg = $read($file);
			self::assertSame(0, $jpeg->clearPrivateData(TPrivacyCategory::Location), $how);
			self::assertSame(bin2hex($file), bin2hex($this->written($jpeg)), $how);
			self::assertGreaterThan(0, $jpeg->clearPrivateData(TPrivacyCategory::UnknownBlock), $how);
			self::assertSame(bin2hex($this->minimalJpeg($this->segment(0xED, "Photoshop 3.0\0" . $resource))), bin2hex($this->written($jpeg)), $how);
		}
	}

	public function testAJpegIsReadChangedAndWrittenInTheMemoryTheFileCeilingAllowsFor()
	{
		// The file ceiling admits a file a quarter of the memory budget long, on the
		// measure that reading one, holding its parts and writing it back peaks at three
		// times its length.  A JPEG of long carriers cost eight: each was held as the
		// segments it came in, joined, read, composed, and composed a second time to see
		// whether it had changed -- and a file the ceiling admitted ended the process.
		$limit = (string) ini_set('memory_limit', '-1');
		try {
			$resources = '';
			for ($number = 0; $number < 40; $number++) {
				$resources .= '8BIM' . pack('n', 0x0BB8 + $number) . "\0\0" . pack('N', 60000) . str_repeat(chr(65 + $number % 26), 60000);
			}
			$segments = '';
			foreach (str_split($resources, 65000) as $part) {
				$segments .= $this->segment(0xED, "Photoshop 3.0\0" . $part);
			}
			foreach (str_split(str_repeat('i', 1600000), 65000) as $number => $part) {
				$segments .= $this->segment(0xE2, "ICC_PROFILE\0" . chr($number + 1) . chr(25) . $part);
			}
			$file = "\xFF\xD8" . $segments . self::SOF . self::SOS . 'data' . "\xFF\xD9";
			$length = strlen($file);
			$path = TestIOHelper::tempFile($file);
			unset($file, $segments, $resources, $part);
			foreach ([false, true] as $changed) {
				memory_reset_peak_usage();
				$before = memory_get_usage();
				$jpeg = TJPEG::fromFile($path);
				if ($changed) {
					$jpeg->setComment('edited');
				}
				$out = $jpeg->toBinary();
				$peak = memory_get_peak_usage() - $before;
				self::assertSame($length + ($changed ? 10 : 0), strlen($out));
				self::assertCount(40, $jpeg->getPhotoshopIRB()->getResources());
				self::assertSame(1600000, strlen((string) $jpeg->getICCProfile()));
				self::assertLessThan(4 * $length, $peak, sprintf('reading and writing %d bytes peaked at %d', $length, $peak));
				unset($jpeg, $out);
			}
		} finally {
			ini_set('memory_limit', $limit);
			TestIOHelper::removeTempFiles();
		}
	}

	public function testAPacketInExtensionSegmentsIsNotHeldAgainToBeReadOrToBeWritten()
	{
		// A packet too long for one segment is nearly the whole of its file.  Reading it
		// held the file, the payloads of its segments gathered into a list, the packet
		// joined from them and the packet merged: four times the file.  Changed and
		// written, it was held a fifth time, as the text that was read, kept so as to tell
		// whether the packet was still that one.
		$limit = (string) ini_set('memory_limit', '-1');
		try {
			$xmp = TXMP::blank();
			$xmp->setProperty(TXMP::NS_DC, 'source', str_repeat('s', 3000000));
			$text = $xmp->toPacketText(false);
			$digest = strtoupper(md5($text));
			$segments = $this->mainNaming($digest);
			foreach (str_split($text, 65000) as $number => $part) {
				$segments .= $this->segment(TJPEG::APP1, TJPEG::XMP_EXTENSION_IDENTIFIER . $digest . pack('N', strlen($text)) . pack('N', 65000 * $number) . $part);
			}
			$file = $this->minimalJpeg($segments);
			$length = strlen($file);
			$path = TestIOHelper::tempFile($file);
			unset($file, $segments, $text, $xmp, $part);
			foreach ([false, true] as $changed) {
				memory_reset_peak_usage();
				$before = memory_get_usage();
				$jpeg = TJPEG::fromFile($path);
				$read = memory_get_peak_usage() - $before;
				if ($changed) {
					$jpeg->setXmpText(str_replace('<dc:source>s', '<dc:source>t', (string) $jpeg->getXmpText()));
				}
				$out = $jpeg->toBinary();
				$peak = memory_get_peak_usage() - $before;
				self::assertSame($changed ? 't' : 's', TJPEG::fromString($out)->getXMP()?->getProperty(TXMP::NS_DC, 'source')[0]);
				self::assertLessThan(3.5 * $length, $read, sprintf('reading %d bytes peaked at %d', $length, $read));
				self::assertLessThan(($changed ? 4.5 : 3.5) * $length, $peak, sprintf('reading and writing %d bytes peaked at %d', $length, $peak));
				unset($jpeg, $out);
			}
		} finally {
			ini_set('memory_limit', $limit);
			TestIOHelper::removeTempFiles();
		}
	}

	//
	// ─── The two readers, and the hooks of a subclass ─────────────────────────
	//

	public function testAScanIsWalkedTheSameWhereverTheBlocksItIsReadInEnd()
	{
		// A scan left in its source is walked a block at a time, and nothing is kept of a
		// block but what was found in it: a marker, a length or a frame header that lies
		// across two blocks is read all the same.
		$frame = $this->segment(TJPEG::SOF2, "\x08\x00\x20\x00\x28\x01\x01\x11\x00");   // 40 by 32, stated after the first scan
		$structure = "\xFF\x00\xFF\xD3" . $this->segment(TJPEG::DRI, "\x00\x04") . "\xFF\xFF" . $frame . 'gap' . "\xFF\xFF\xFF"
			. $this->segment(TJPEG::COM, 'between') . self::SOS . "more\xFF\xD9" . 'trailing';
		$end = "\xFF\x00\xFF\xD3" . $this->segment(TJPEG::DRI, "\x00\x04") . "\xFF\xFF" . $frame . self::SOS . "more\xFF\xD9";
		$names = ['data after the end of the image', 'bytes between the segments', 'segments between the scans'];
		$block = TJPEG::ReadSize;
		$fill = '';
		// Each place the end of a block can fall is tried for what the walk finds, and one
		// in eight for what a scrub leaves: every walk reads the scan from its source, and a
		// run that counts every branch pays for each call by all the process has made.
		for ($shift = 0; $shift <= strlen($structure); $shift++) {
			$fill = "\xFF\xD8" . self::SOS . str_repeat('d', $block - strlen(self::SOS) - $shift);
			$lazy = TJPEG::fromStreamLazy(TestIOHelper::dataResource($fill . $structure));
			self::assertSame([40, 32, 8, $names], [$lazy->getWidth(), $lazy->getHeight(), $lazy->getTrailingLength(), array_keys($lazy->getUnreadData())], "shift $shift");
			if ($shift % 8 === 0 || $shift === strlen($structure)) {
				self::assertSame(3, $lazy->clearPrivateData(), "shift $shift");
				self::assertSame(md5($fill . $end), md5($this->written($lazy)), "shift $shift");
			}
		}

		// The reader of the whole file finds the same in it, and leaves the same.
		$whole = TJPEG::fromString($fill . $structure);
		self::assertSame([40, 32, 8, $names, 3], [$whole->getWidth(), $whole->getHeight(), $whole->getTrailingLength(), array_keys($whole->getUnreadData()), $whole->clearPrivateData()]);
		self::assertSame(md5($fill . $end), md5($whole->toBinary()));
	}

	public function testTheTwoReadersAgreeOnEveryDamagedFile()
	{
		// Half of all damaged files opened one way and not the other, or opened as two
		// different files.  Whatever is done to a file, both readers refuse it with the
		// same words or read the same segments, report the same and write the same bytes.
		$tiff = "II*\0" . pack('V', 8) . pack('v', 1) . pack('vvVV', 0x0112, 3, 1, 1) . pack('V', 0);
		$base = "\xFF\xD8" . $this->segment(0xE0, "JFIF\0\x01\x02\x01\x00\x48\x00\x48\x00\x00") . $this->segment(TJPEG::COM, 'hello')
			. "\xFF\xFF" . $this->segment(0xE1, TEXIF::ExifSignature . $tiff) . $this->segment(0xEB, 'JP' . pack('nN', 1, 1) . pack('N', 12) . 'jsonhi!!')
			. $this->segment(TJPEG::DQT, "\0" . str_repeat("\x01", 64)) . self::SOF . $this->segment(TJPEG::DRI, "\x00\x04")
			. self::SOS . "ab\xFF\x00cd\xFF\xD0ef" . $this->segment(TJPEG::DNL, "\x00\x10") . self::SOS . "gh\xFF\xD9" . 'trailing';
		$outcome = function (\Closure $read, string $bytes): array {
			try {
				$jpeg = $read($bytes);
				$seen = [$jpeg->getSegments(), $jpeg->getWidth(), $jpeg->getHeight(), $jpeg->getComment(), $jpeg->getTrailingLength(), $jpeg->getUnreadData(), bin2hex($this->written($jpeg))];
				$seen[] = $jpeg->clearPrivateData();
				$seen[] = bin2hex($this->written($jpeg));
				return $seen;
			} catch (\Prado\Exceptions\TIOException $e) {
				return [$e->getMessage()];
			}
		};
		// Each kind of damage is done as often as the others, and the cases are few: a run
		// that counts every branch pays for each call by all that the process has run.
		$cases = 96;
		$random = array_values(unpack('n*', PseudoRandomBytes::bytes(6 * $cases, 'jpeg readers')));
		$opened = 0;
		for ($case = 0; $case < $cases; $case++) {
			[$where, $what, $more] = array_slice($random, 3 * $case, 3);
			$at = $where % strlen($base);
			$bytes = match ($case % 6) {
				0 => substr_replace($base, chr($what & 0xFF), $at, 1),
				1 => substr_replace($base, "\xFF", $at, 1),
				2 => substr_replace($base, '', $at, 1 + $more % 3),
				3 => substr_replace($base, pack('n', $what), $at, 0),
				4 => substr($base, 0, max(2, $at)),
				default => substr_replace(substr_replace($base, chr($what & 0xFF), $at, 1), chr($what >> 8), $more % strlen($base), 1),
			};
			$readers = $this->readers();
			$whole = $outcome($readers['read whole'], $bytes);
			self::assertSame($whole, $outcome($readers['read lazily'], $bytes), 'case ' . $case . ': ' . bin2hex($bytes));
			if (count($whole) > 1) {
				self::assertSame(bin2hex($bytes), $whole[6], 'case ' . $case . ' is written as it was read');
				$opened++;
			}
		}
		self::assertGreaterThan(5 * intdiv($cases, 6), $opened, 'most damaged files still open');
	}

	public function testASubclassAddsACarrierOfItsOwnThroughTheHooks()
	{
		$file = $this->minimalJpeg($this->segment(TJPEG::APP5, 'one'));
		$jpeg = TVendorJpeg::fromString($file);
		self::assertSame('vendor', array_column($jpeg->getSegments(), 'kind', 'marker')[TJPEG::APP5]);
		self::assertSame(bin2hex($file), bin2hex($jpeg->toBinary()), 'a kind this class does not know is written from its segment');

		// A segment the subclass adds beside one that was read: neither is as read then.
		$jpeg->addVendor('two');
		self::assertSame(bin2hex("\xFF\xD8" . $this->segment(TJPEG::APP5, 'one') . self::SOF . $this->segment(TJPEG::APP5, 'two') . self::SOS . "scandata\xFF\xD9"), bin2hex($jpeg->toBinary()));

		// Fill bytes it puts before a marker are written as they are given.
		$jpeg->addVendor("\xFF\xFF", 'fill');
		self::assertStringContainsString($this->segment(TJPEG::APP5, 'two') . "\xFF\xFF" . self::SOS, $jpeg->toBinary());

		// The scan is the subclass's to replace, or to remove.
		$jpeg->replaceScan(self::SOS . "new\xFF\xD9");
		self::assertStringEndsWith($this->segment(TJPEG::APP5, 'two') . "\xFF\xFF" . self::SOS . "new\xFF\xD9", $jpeg->toBinary());
		$jpeg->replaceScan('');
		self::assertStringEndsWith($this->segment(TJPEG::APP5, 'two') . "\xFF\xFF", $jpeg->toBinary());
		self::assertSame('', $jpeg->getScan());

		// Segments handed over outside a parse hold their own bytes, and are read from them.
		$built = new TVendorJpeg();
		$resource = '8BIM' . pack('n', 0x03ED) . "\0\0" . pack('N', 16) . str_repeat("\0", 16);
		$built->ingest([[0xED, "Photoshop 3.0\0" . $resource], [0xE2, "ICC_PROFILE\0\x01\x01" . 'profile'], [0xE5, 'three']]);
		self::assertCount(1, $built->getPhotoshopIRB()->getResources());
		self::assertSame('profile', $built->getICCProfile());
		self::assertSame(bin2hex("\xFF\xD8" . $this->segment(0xED, "Photoshop 3.0\0" . $resource) . $this->segment(0xE2, "ICC_PROFILE\0\x01\x01" . 'profile') . $this->segment(0xE5, 'three')), bin2hex($built->toBinary()));

		// What the file is written from is the subclass's to say as well: places in the
		// bytes that were read are written in the order they are given, whether or not
		// that is the order they were read in, and one given twice is written twice.
		$ordered = TVendorJpeg::fromString($file);
		$ordered->pieces = [[2, 4], 'x', [0, 2], [2, strlen($file) - 2]];
		self::assertSame(bin2hex(substr($file, 2, 4) . 'x' . $file), bin2hex($ordered->toBinary()));
		$ordered->pieces = [[0, 6], [2, strlen($file) - 2]];
		self::assertSame(bin2hex(substr($file, 0, 6) . substr($file, 2)), bin2hex($ordered->toBinary()));
	}

	public function testARefusedScrubOrReportIsNotTakenForOneOfItsCategoriesAfterwards()
	{
		// What is asked for is noted while a file is gone through, since what stays hangs
		// on it: left noted where that throws, a later look at the file is one of those
		// categories alone.
		$file = TFailingJpeg::fromString("\xFF\xD8" . $this->segment(0xFE, 'text') . "\xFF\xD9");
		$noted = new \ReflectionProperty(TJPEG::class, '_types');
		$seen = [];
		foreach (['clearPrivateData', 'getUnreadData'] as $method) {
			try {
				$file->$method(TPrivacyCategory::UnknownBlock);
			} catch (\RuntimeException $e) {
				$seen[$method] = [$e->getMessage(), $noted->getValue($file)];
			}
		}
		self::assertSame(array_fill_keys(['clearPrivateData', 'getUnreadData'], ['no more of the file', TPrivacyCategory::All]), $seen);
	}
}

/** A JPEG that cuts an ICC profile into short segments, so a profile of too many is a small one. */
class TShortIccJpeg extends TJPEG
{
	protected const ICC_CHUNK_SIZE = 16;
}

/** A JPEG whose unread data cannot be found, as where the source of a file fails. */
class TFailingJpeg extends TJPEG
{
	protected function findUnreadData(): array
	{
		throw new \RuntimeException('no more of the file');
	}
}

/** A JPEG that reads a vendor's APP5 segment as a carrier of its own, the way a subclass adds one. */
class TVendorJpeg extends TJPEG
{
	/** @var ?array<int, array{0: int, 1: int}|string> What the file is written from, where the test says. */
	public ?array $pieces = null;

	protected function composeParts(): array
	{
		return $this->pieces ?? parent::composeParts();
	}

	protected function ingestSegment(int $marker, string $payload, array &$chunks): void
	{
		if ($marker === self::APP5) {
			$this->addSegment($marker, 'vendor', $payload);
			return;
		}
		parent::ingestSegment($marker, $payload, $chunks);
	}

	public function addVendor(string $payload, string $kind = 'vendor'): void
	{
		$this->addSegment(self::APP5, $kind, $payload);
	}

	/** @param ?array{0: int, 1: int} $read Where the record says it was read. */
	public function addRecord(int $marker, string $kind, string $payload, ?array $read): void
	{
		$this->addSegment($marker, $kind, $payload, $read);
	}


	public function replaceScan(string $scan): void
	{
		$this->setScanDirect($scan);
	}

	/** @param array<int, array{marker: int, kind: string, payload: string, read?: array{0: int, 1: int}}> $segments The segments. */
	public function replaceSegments(array $segments): void
	{
		$this->setSegmentsDirect($segments);
	}

	/** @param array<int, array{0: int, 1: string}> $segments Each segment's marker and payload. */
	public function ingest(array $segments): void
	{
		$chunks = [];
		foreach ($segments as [$marker, $payload]) {
			$this->ingestSegment($marker, $payload, $chunks);
		}
		$this->finalizeParsedChunks($chunks);
	}
}
