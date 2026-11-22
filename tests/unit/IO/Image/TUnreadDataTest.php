<?php

use Prado\Exceptions\TConfigurationException;
use Prado\Exceptions\TInvalidDataValueException;
use Prado\Exceptions\TIOException;
use Prado\IO\Image\TAVI;
use Prado\IO\Image\BMFF\TBMFFItem;
use Prado\IO\Image\TBMFF;
use Prado\IO\Image\TGIF;
use Prado\IO\Image\TImageFile;
use Prado\IO\Image\TJPEG;
use Prado\IO\Image\TJXL;
use Prado\IO\Image\Meta\TEXIF;
use Prado\IO\Image\Meta\TIPTC;
use Prado\IO\Image\Meta\TJFXX;
use Prado\IO\Image\Meta\TXMP;
use Prado\IO\Image\TPhotoshopIRB;
use Prado\IO\Image\TPhotoshopResource;
use Prado\IO\Image\TPNG;
use Prado\IO\Image\TPrivacyCategory;
use Prado\IO\Image\TIFF\TTIFFDataType;
use Prado\IO\Image\TTIFF;
use Prado\IO\Image\TWebP;

/** Stands in for an installation without ext-dom, which is suggested and not required. */
class TNoDomXMP extends TXMP
{
	protected static function hasDom(): bool
	{
		return false;
	}
}

/** A JPEG whose packets are read by a class that has no DOM to read them with. */
class TNoDomJPEG extends TJPEG
{
	public const XmpClass = TNoDomXMP::class;
}

/**
 * What a file holds that the library does not read.  A scrub by category cleans what is
 * read; the rest it cannot look inside, so it is reported ({@see TImageFile::getUnreadData()})
 * and removed whole only when its own flag is asked for, as every flag is by default.
 *
 * Each test plants a marker — `SECRET-` and where it is — in every place its format can
 * hold metadata that the library does not model: a second copy of a carrier, one that
 * does not parse, another tool's form of one, a vendor's block, data after the end of the
 * picture.  A scrub of everything must leave none of them in the file; a scrub of one
 * category must leave them all, and the report must say they are there.
 */
class TUnreadDataTest extends PHPUnit\Framework\TestCase
{
	/**
	 * Builds an Exif block that names an artist.
	 * @param string $artist The marker.
	 * @param bool $segment Whether to give it the signature a JPEG segment carries.
	 * @return string The block.
	 */
	private function exif(string $artist, bool $segment = false): string
	{
		$exif = new TEXIF();
		$exif->setValueByName('Artist', $artist);
		$exif->setSignature($segment ? TEXIF::ExifSignature : '');
		return $exif->toBinary();
	}

	/**
	 * Wraps segments in the smallest JPEG that holds them.
	 * @param string $segments The segments after the start of image.
	 * @param string $trailing Bytes after the end of image.
	 * @return string The JPEG bytes.
	 */
	private function jpeg(string $segments, string $trailing = ''): string
	{
		return "\xFF\xD8" . $segments
			. "\xFF\xDB" . pack('n', 67) . "\0" . str_repeat("\x01", 64)
			. "\xFF\xC0" . pack('nCnnC', 11, 8, 1, 1, 1) . "\x01\x11\x00"
			. "\xFF\xDA" . pack('nC', 8, 1) . "\x01\x00\x00\x3F\x00" . "\x00\xFF\xD9" . $trailing;
	}

	/**
	 * Returns an XMP packet that holds nothing: one the library reads.
	 * @return string The packet text.
	 */
	private function packet(): string
	{
		return (new TXMP())->toPacketText();
	}

	private function segment(int $marker, string $payload): string
	{
		return "\xFF" . chr($marker) . pack('n', strlen($payload) + 2) . $payload;
	}

	private function pngChunk(string $type, string $data): string
	{
		return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
	}

	private function png(string $chunks): string
	{
		return "\x89PNG\r\n\x1A\n" . $this->pngChunk('IHDR', pack('NNCCCCC', 1, 1, 8, 0, 0, 0, 0)) . $chunks
			. $this->pngChunk('IDAT', (string) gzcompress("\0\0")) . $this->pngChunk('IEND', '');
	}

	/**
	 * Asserts the three behaviours every container owes its unread data: a scrub of one
	 * category leaves it and the report names it, each flag removes its own kind, and a
	 * scrub of everything leaves no marker.
	 * @param string $bytes The file.
	 * @param array<string, int> $expected The names the report gives, each with its flag.
	 * @param string[] $kept Markers a scrub of everything must leave: what is the picture's.
	 * @return TImageFile The file after a scrub of everything, read back.
	 */
	private function assertUnread(string $bytes, array $expected, array $kept = []): TImageFile
	{
		$markers = static function (string $data): array {
			preg_match_all('/(?:SECRET|KEEP)-[A-Za-z0-9]+/', $data, $found);
			$found = array_values(array_unique($found[0]));
			sort($found);
			return $found;
		};
		$planted = $markers($bytes);

		// One category: nothing unread is touched, and the report says what is there.
		$file = TImageFile::fromString($bytes);
		$file->clearPrivateData(TPrivacyCategory::Interoperability);
		self::assertSame($planted, $markers($file->toBinary()), 'a scrub of one category leaves what is not read');
		$file = TImageFile::fromString($bytes);
		$report = $file->getUnreadData();
		self::assertSame(array_keys($expected), array_keys($report));
		foreach ($expected as $name => $flag) {
			self::assertSame($report[$name], $file->getUnreadData($flag)[$name] ?? null, "$name is reported under its flag");
			self::assertSame([], array_intersect_key($file->getUnreadData(TPrivacyCategory::Unread & ~$flag), [$name => 1]), "$name is under no other flag");
		}
		self::assertSame($file->toBinary(), TImageFile::fromString($bytes)->toBinary(), 'the report changes nothing');

		// Each flag removes its own kinds and no others.
		foreach (array_unique($expected) as $flag) {
			$file = TImageFile::fromString($bytes);
			// At least one for each kind: a record set held in a resource block is counted there too.
			self::assertGreaterThanOrEqual(count(array_keys($expected, $flag, true)), $file->clearPrivateData($flag));
			$left = array_keys(TImageFile::fromString($file->toBinary())->getUnreadData());
			self::assertSame(array_keys(array_filter($expected, static fn (int $each): bool => $each !== $flag)), $left);
		}

		// Everything: no marker of a person is left, the file still reads, and a second scrub finds nothing.
		$file = TImageFile::fromString($bytes);
		self::assertGreaterThanOrEqual(count($expected), $file->clearPrivateData());
		$out = $file->toBinary();
		self::assertSame($kept, $markers($out));
		$round = TImageFile::fromString($out);
		self::assertSame([], $round->getUnreadData());
		self::assertSame(0, $round->clearPrivateData());
		return $round;
	}

	public function testTheUnreadFlagsAreThreeKindsAndPartOfEverything()
	{
		self::assertSame(TPrivacyCategory::TrailingData | TPrivacyCategory::UnreadCarrier | TPrivacyCategory::UnknownBlock, TPrivacyCategory::Unread);
		self::assertSame(TPrivacyCategory::Unread, TPrivacyCategory::All & TPrivacyCategory::Unread);
		self::assertSame(0, TPrivacyCategory::Unread & (TPrivacyCategory::Identity | TPrivacyCategory::Provenance | TPrivacyCategory::Thumbnail));
		self::assertSame([], (new TXMP())->getUnreadData());
	}

	public function testJpegSegmentsThatAreNotRead()
	{
		$jpeg = $this->jpeg(
			$this->segment(0xE1, $this->exif('first', true))
			. $this->segment(0xE1, $this->exif('SECRET-exif2', true))
			. $this->segment(0xE1, TJPEG::XMP_IDENTIFIER . $this->packet())
			. $this->segment(0xE1, TJPEG::XMP_IDENTIFIER . '<x:xmpmeta xmlns:x="adobe:ns:meta/">SECRET-xmp2</x:xmpmeta>')
			. $this->segment(0xE3, TEXIF::MetaSignature . 'SECRET-badmeta')
			. $this->segment(0xE6, "GoPro\0SECRET-vendor")
			. $this->segment(0xED, 'Adobe_CM SECRET-app13')
			. $this->segment(0xEE, "Adobe\0\x64\0\0\0\0\0KEEP-adobe"),
			'SECRET-trailing',
		);
		$round = $this->assertUnread($jpeg, [
			'data after the end of the image' => TPrivacyCategory::TrailingData,
			'Exif segments not read' => TPrivacyCategory::UnreadCarrier,
			'XMP segments not read' => TPrivacyCategory::UnreadCarrier,
			'Meta segments not read' => TPrivacyCategory::UnreadCarrier,
			'application segments of unknown purpose' => TPrivacyCategory::UnknownBlock,
		], ['KEEP-adobe']);
		self::assertInstanceOf(TJPEG::class, $round);
		self::assertSame([1, 1], [$round->getWidth(), $round->getHeight()]);

		$report = TJPEG::fromString($jpeg)->getUnreadData();
		self::assertStringStartsWith('15 bytes and 0 index segments:', $report['data after the end of the image']);
		self::assertStringStartsWith('2 segments, ', $report['application segments of unknown purpose']);
		self::assertStringStartsWith('1 segment, ', $report['Exif segments not read']);
	}

	public function testAnExifBlockInAJpegHoldsCarriersNothingReads()
	{
		// An XMP packet, an IPTC record set and a Photoshop block as fields of the Exif
		// block: in a TIFF file they are the file's carriers, here they are plain values.
		$exif = new TEXIF();
		$exif->setValueByName('Artist', 'someone');
		$ifd0 = $exif->getIfd0();
		$ifd0->setTagValues(TEXIF::XmpTag, TTIFFDataType::UByte, array_values(unpack('C*', '<x>SECRET-xmp</x>')));
		$ifd0->setTagValues(TEXIF::IptcTag, TTIFFDataType::Undefined, "\x1C\x02\x50\x00\x0BSECRET-iptc");
		$ifd0->setTagValues(TEXIF::IrbTag, TTIFFDataType::Undefined, "8BIM\x04\x0B\0\0\0\0\0\x0ASECRET-irb");
		self::assertSame(
			['field holding an XMP packet', 'field holding an IPTC record set', 'field holding a Photoshop resource block'],
			array_keys($exif->getUnreadData()),
		);
		self::assertSame('17 bytes held as a field of the Exif block, where nothing reads it', $exif->getUnreadData()['field holding an XMP packet']);
		self::assertSame([], $exif->getUnreadData(TPrivacyCategory::UnknownBlock | TPrivacyCategory::TrailingData));
		$exif->setSignature(TEXIF::ExifSignature);
		$this->assertUnread($this->jpeg($this->segment(0xE1, $exif->toBinary())), [
			'EXIF field holding an XMP packet' => TPrivacyCategory::UnreadCarrier,
			'EXIF field holding an IPTC record set' => TPrivacyCategory::UnreadCarrier,
			'EXIF field holding a Photoshop resource block' => TPrivacyCategory::UnreadCarrier,
		]);

		// The same fields in a TIFF file are read by the file, and are not reported.
		$tiff = new TTIFF();
		$tiff->setXmpText($this->packet());
		self::assertSame([], TTIFF::fromString($tiff->toBinary())->getUnreadData());
		self::assertSame([], $tiff->getEXIF()->getUnreadData());
		$directory = $tiff->getEXIF();
		$directory->setIsTiffFile(null);   // told by nobody, it has no strips to tell by
		self::assertSame(['field holding an XMP packet'], array_keys($directory->getUnreadData()));
	}

	public function testResourcesOfAPhotoshopBlockThatAreNotRead()
	{
		$resource = static fn (int $id, string $data): string => '8BIM' . pack('n', $id) . "\0\0" . pack('N', strlen($data)) . $data . (strlen($data) & 1 ? "\0" : '');
		$block = $resource(0x03ED, str_repeat("\0", 16))   // resolution: the picture's
			. $resource(TPhotoshopResource::IptcNaa, "\x1C\x02\x69\x00\x04kept")
			. $resource(TPhotoshopResource::IptcNaa, "\x1C\x02\x50\x00\x0CSECRET-iptc2")
			. $resource(0x0422, 'SECRET-exifcopy')
			. $resource(0x0424, 'SECRET-xmpcopy')
			. $resource(0x0FA5, 'SECRET-plugin');
		$irb = TPhotoshopIRB::parse($block);

		self::assertSame(
			['copies of Exif and XMP', 'resources that repeat an id', 'resources with no known purpose'],
			array_keys($irb->getUnreadData()),
		);
		self::assertStringStartsWith('2 of them, 29 bytes:', $irb->getUnreadData()['copies of Exif and XMP']);
		self::assertSame(['resources with no known purpose'], array_keys($irb->getUnreadData(TPrivacyCategory::UnknownBlock)));
		self::assertSame(0, $irb->clearPrivateData(TPrivacyCategory::Interoperability));
		self::assertCount(6, $irb->getResources());
		self::assertSame(1, $irb->clearPrivateData(TPrivacyCategory::UnknownBlock));
		self::assertSame(2, $irb->clearPrivateData(TPrivacyCategory::UnreadCarrier));
		self::assertStringNotContainsString('SECRET', $irb->toBinary());
		self::assertCount(2, $irb->getResources());

		// In a file, the block's report is named for the block, and its record set's for IPTC.
		$read = "\x1C\x02\x69\x00\x04kept" . "\x1C\x02\x63\x00\x0ESECRET-dataset";
		$block = $resource(TPhotoshopResource::IptcNaa, $read . "\0")
			. $resource(TPhotoshopResource::IptcNaa, "\x1C\x02\x50\x00\x0CSECRET-iptc2")
			. $resource(0x0422, 'SECRET-exifcopy')
			. $resource(0x0FA5, 'SECRET-plugin');
		self::assertSame(
			['resources with no known purpose', 'IPTC datasets with no definition'],
			array_keys(TPhotoshopIRB::parse($block)->getUnreadData(TPrivacyCategory::UnknownBlock)),
		);
		$this->assertUnread($this->jpeg($this->segment(0xED, TPhotoshopIRB::Signature . $block)), [
			'PhotoshopIRB copies of Exif and XMP' => TPrivacyCategory::UnreadCarrier,
			'PhotoshopIRB resources that repeat an id' => TPrivacyCategory::UnreadCarrier,
			'PhotoshopIRB resources with no known purpose' => TPrivacyCategory::UnknownBlock,
			'IPTC datasets with no definition' => TPrivacyCategory::UnknownBlock,
		]);
	}

	public function testAPacketThatDoesNotParseIsAnUnreadCarrier()
	{
		// Text where a packet belongs: nothing in it can be cleaned by category, so it is
		// reported, and removed whole when asked.  A packet that reads is not reported.
		$jpeg = $this->jpeg($this->segment(0xE1, TJPEG::XMP_IDENTIFIER . '<x:xmpmeta>not RDF, SECRET-notxmp</x:xmpmeta>'));
		self::assertNull(TJPEG::fromString($jpeg)->getXMP());
		$this->assertUnread($jpeg, ['XMP packet not read' => TPrivacyCategory::UnreadCarrier]);
		self::assertSame(
			['XMP packet not read' => '45 bytes that do not parse as a packet'],
			TJPEG::fromString($jpeg)->getUnreadData(),
		);
		$jpeg = $this->jpeg($this->segment(0xE1, TJPEG::XMP_IDENTIFIER . $this->packet()));
		self::assertSame([], TJPEG::fromString($jpeg)->getUnreadData());
	}

	public function testWithoutTheDomExtensionAPacketReadsAsAbsentAndIsStillRemoved()
	{
		// The extension is suggested: without it a packet cannot be read, which is no
		// reason for opening the file or scrubbing it to end in an undefined class.
		self::assertFalse(TNoDomXMP::parse($this->packet()));
		try {
			new TNoDomXMP();
			self::fail('a packet was made without the DOM');
		} catch (TConfigurationException $e) {
			self::assertStringContainsString('dom extension', $e->getMessage());
		}
		$jpeg = TNoDomJPEG::fromString($this->jpeg($this->segment(0xE1, TJPEG::XMP_IDENTIFIER . str_replace('<rdf:RDF', '<!-- SECRET-packet --><rdf:RDF', $this->packet()))));
		self::assertNull($jpeg->getXMP());
		self::assertSame(['XMP packet not read'], array_keys($jpeg->getUnreadData()));
		self::assertSame(0, $jpeg->clearPrivateData(TPrivacyCategory::Location));
		self::assertStringContainsString('SECRET-packet', $jpeg->toBinary());
		self::assertSame(1, $jpeg->clearPrivateData());
		self::assertStringNotContainsString('SECRET-packet', $jpeg->toBinary());
		self::assertNull($jpeg->getXmpText());
	}

	public function testIptcDatasetsWithNoDefinition()
	{
		$block = "\x1C\x02\x69\x00\x04kept" . "\x1C\x02\x63\x00\x0ESECRET-dataset";
		$iptc = TIPTC::parse($block);
		self::assertSame(['datasets with no definition' => '1 of them, 19 bytes, kept as read and not interpreted'], $iptc->getUnreadData());
		self::assertSame([], $iptc->getUnreadData(TPrivacyCategory::UnreadCarrier));
		self::assertSame(0, $iptc->clearPrivateData(TPrivacyCategory::Location));
		self::assertSame($block, $iptc->toBinary(null, false));
		self::assertSame(1, $iptc->clearPrivateData(TPrivacyCategory::UnknownBlock));
		self::assertSame("\x1C\x02\x69\x00\x04kept", $iptc->toBinary('UTF-8', false));
		self::assertSame([], $iptc->getUnreadData());
		self::assertSame(0, $iptc->clearPrivateData(TPrivacyCategory::UnknownBlock));
	}

	public function testGifExtensionsThatAreNotRead()
	{
		$application = static fn (string $identity, string $data): string => "!\xFF\x0B" . $identity . chr(strlen($data)) . $data . "\0";
		$magic = "\x01" . implode('', array_map('chr', range(255, 0))) . "\0";
		$packet = static fn (string $xmp): string => "!\xFF\x0BXMP DataXMP" . $xmp . $magic;
		$gif = 'GIF89a' . pack('vvCCC', 1, 1, 0x80, 0, 0) . "\0\0\0\xFF\xFF\xFF"
			. $application('NETSCAPE2.0', "\x01\x00\x00")
			. $packet($this->packet())
			. $packet('<x:xmpmeta xmlns:x="adobe:ns:meta/">SECRET-xmp2</x:xmpmeta>')
			. $application('MGKIPTC0000', 'SECRET-mgk')
			. $application('VENDORAPP10', 'SECRET-vendor')
			. ',' . pack('vvvvC', 0, 0, 1, 1, 0) . "\x02\x02\x44\x01\x00" . ';' . 'SECRET-trailing';
		$round = $this->assertUnread($gif, [
			'data after the trailer' => TPrivacyCategory::TrailingData,
			'metadata extensions not read' => TPrivacyCategory::UnreadCarrier,
			'application extensions of unknown purpose' => TPrivacyCategory::UnknownBlock,
		]);
		self::assertInstanceOf(TGIF::class, $round);
		self::assertSame(0, $round->getLoopCount(), 'the loop count is the animation\'s, and stays');
		self::assertStringStartsWith('2 extensions, ', TGIF::fromString($gif)->getUnreadData()['metadata extensions not read']);
	}

	public function testPngChunksThatAreNotRead()
	{
		$text = fn (string $keyword, string $value): string => $this->pngChunk('tEXt', $keyword . "\0" . $value);
		$xmp = fn (string $packet): string => $this->pngChunk('iTXt', TPNG::XmpKeyword . "\0\0\0\0\0" . $packet);
		$png = $this->png(
			$this->pngChunk('eXIf', $this->exif('first'))
			. $this->pngChunk('eXIf', $this->exif('SECRET-exif2'))
			. $xmp($this->packet())
			. $xmp('<x:xmpmeta xmlns:x="adobe:ns:meta/">SECRET-xmp2</x:xmpmeta>')
			. $text('Raw profile type exif', "\nexif\n      14\n" . bin2hex('SECRET-rawexif') . "\n")
			. $text('Raw profile type icc', "\nicc\n       8\n" . bin2hex('KEEP-icc') . "\n")
			. $text('Title', 'an ordinary text chunk')
			. $this->pngChunk('prVt', 'SECRET-private')
			. $this->pngChunk('gAMA', pack('N', 45455)),
		);
		$round = $this->assertUnread($png, [
			'metadata chunks not read' => TPrivacyCategory::UnreadCarrier,
			'chunks of unknown purpose' => TPrivacyCategory::UnknownBlock,
		]);
		self::assertInstanceOf(TPNG::class, $round);
		self::assertStringStartsWith('3 chunks, ', TPNG::fromString($png)->getUnreadData()['metadata chunks not read']);

		// An Exif chunk that does not parse is one too, though it is the only one.
		$png = $this->png($this->pngChunk('eXIf', "Exif\0\0" . $this->exif('SECRET-prefixed')));
		$this->assertUnread($png, ['metadata chunks not read' => TPrivacyCategory::UnreadCarrier]);

		// A chunk a decoder must understand is the picture's, whatever it is; an empty Exif chunk holds nothing.
		$png = $this->png($this->pngChunk('PRVT', 'KEEP-critical') . $this->pngChunk('eXIf', ''));
		self::assertSame([], TPNG::fromString($png)->getUnreadData());
	}

	public function testWebpChunksThatAreNotRead()
	{
		$chunk = [ContainerFixtures::class, 'chunk'];
		$webp = fn (string $chunks): string => 'RIFF' . pack('V', 4 + strlen($chunks)) . 'WEBP' . $chunks;
		$vp8x = $chunk('VP8X', "\x0C" . str_repeat("\0", 9));
		$bytes = $webp($vp8x
			. $chunk('EXIF', $this->exif('first'))
			. $chunk('EXIF', $this->exif('SECRET-exif2'))
			. $chunk('XMP ', $this->packet())
			. $chunk('XMP ', '<x:xmpmeta xmlns:x="adobe:ns:meta/">SECRET-xmp2</x:xmpmeta>')
			. $chunk('VNDR', 'SECRET-vendor'));
		$round = $this->assertUnread($bytes, [
			'metadata chunks not read' => TPrivacyCategory::UnreadCarrier,
			'chunks of unknown purpose' => TPrivacyCategory::UnknownBlock,
		]);
		self::assertInstanceOf(TWebP::class, $round);

		// A chunk with the signature a JPEG segment carries does not parse: the only Exif
		// chunk, and still not read.  Once it is gone the header no longer promises one.
		$bytes = $webp($chunk('VP8X', "\x08" . str_repeat("\0", 9)) . $chunk('EXIF', "Exif\0\0" . $this->exif('SECRET-prefixed')));
		self::assertNull(TWebP::fromString($bytes)->getEXIF());
		$round = $this->assertUnread($bytes, ['metadata chunks not read' => TPrivacyCategory::UnreadCarrier]);
		self::assertSame(0, ord($round->getRIFF()->getChunk('VP8X')->getData()[0]) & TWebP::Vp8xExifFlag);
		self::assertSame([], (new TWebP())->getUnreadData());
	}

	public function testAviChunksThatAreNotRead()
	{
		$chunk = [ContainerFixtures::class, 'chunk'];
		$info = static fn (string $artist): string => $chunk('LIST', 'INFO' . $chunk('IART', $artist . "\0"));
		$avi = ContainerFixtures::avi($info('first'), $info('SECRET-info2'), $chunk('_PMX', $this->packet()), $chunk('_PMX', '<x>SECRET-xmp2</x>'), $chunk('vndr', 'SECRET-vendor'));
		$round = $this->assertUnread($avi, [
			'metadata chunks not read' => TPrivacyCategory::UnreadCarrier,
			'chunks of unknown purpose' => TPrivacyCategory::UnknownBlock,
		]);
		self::assertInstanceOf(TAVI::class, $round);
		self::assertStringStartsWith('2 chunks, ', TAVI::fromString($avi)->getUnreadData()['metadata chunks not read']);
	}

	public function testJpegXlBoxesThatAreNotRead()
	{
		$box = [ContainerFixtures::class, 'box'];
		$jxl = ContainerFixtures::jxl(
			$box('Exif', pack('N', 0) . $this->exif('first')),
			$box('Exif', pack('N', 0) . $this->exif('SECRET-exif2')),
			$box('brob', 'Exif' . 'SECRET-brotli'),
			$box('jbrd', 'SECRET-jbrd'),
			$box('vndr', 'SECRET-vendor'),
			$box('free', 'KEEP-free'),
		);
		$round = $this->assertUnread($jxl, [
			'metadata boxes not read' => TPrivacyCategory::UnreadCarrier,
			'boxes of unknown purpose' => TPrivacyCategory::UnknownBlock,
		], ['KEEP-free']);
		self::assertInstanceOf(TJXL::class, $round);
		self::assertSame([64, 48], [$round->getWidth(), $round->getHeight()]);
		self::assertStringStartsWith('3 boxes, ', TJXL::fromString($jxl)->getUnreadData()['metadata boxes not read']);
	}

	public function testHeifItemsThatAreNotRead()
	{
		// A second Exif item, and an XMP item beside the uuid box that is read in its place.
		$heif = TBMFF::fromString(ContainerFixtures::heif());
		$first = new TEXIF();
		$first->setValueByName('Artist', 'first');
		$heif->setEXIF($first);
		$heif->addItem(TBMFFItem::ExifType, pack('N', 0) . $this->exif('SECRET-exif2'));
		$heif->setXmpText('<x:xmpmeta xmlns:x="adobe:ns:meta/">SECRET-xmpitem</x:xmpmeta>');
		$bytes = $heif->toBinary()
			. ContainerFixtures::box('uuid', TBMFF::XmpUuid . $this->packet())
			. ContainerFixtures::box('uuid', str_repeat("\xAB", 16) . 'SECRET-uuid');
		$round = $this->assertUnread($bytes, [
			'metadata items not read' => TPrivacyCategory::UnreadCarrier,
			'uuid boxes of unknown purpose' => TPrivacyCategory::UnknownBlock,
		]);
		self::assertSame(strlen($bytes), strlen($round->toBinary()), 'nothing in the file moved');
		self::assertSame('picture bytes', $round->getItemData($round->getItem('hvc1')));
		self::assertStringStartsWith('2 items, ', TBMFF::fromString($bytes)->getUnreadData()['metadata items not read']);

		// The packet that is read is the one that is written.
		$file = TBMFF::fromString($bytes);
		$file->setXmpText('<x:xmpmeta xmlns:x="adobe:ns:meta/">rewritten</x:xmpmeta>');
		self::assertStringContainsString('rewritten', (string) TBMFF::fromString($file->toBinary())->getXmpText());
	}

	public function testAnExifItemInTheItemDataBoxIsWrittenWhereItLies()
	{
		$box = [ContainerFixtures::class, 'box'];
		$full = [ContainerFixtures::class, 'fullBox'];
		$build = function (string ...$payloads) use ($box, $full): string {
			$idat = '';
			$entries = $full('infe', pack('nn', 1, 0) . "hvc1\0", 2);
			$locations = pack('nnnnNN', 1, 0, 0, 1, 0, 0);
			foreach ($payloads as $index => $payload) {
				$entries .= $full('infe', pack('nn', $index + 2, 0) . "Exif\0", 2);
				$locations .= pack('nnnnNN', $index + 2, 1, 0, 1, strlen($idat), strlen($payload));
				$idat .= $payload;
			}
			return $box('ftyp', 'heic' . pack('N', 0) . 'mif1heic') . $full('meta', $box('hdlr', str_repeat("\0", 8) . 'pict' . str_repeat("\0", 12))
				. $full('pitm', pack('n', 1))
				. $full('iinf', pack('n', count($payloads) + 1) . $entries)
				. $full('iloc', "\x44\x00" . pack('n', count($payloads) + 1) . $locations, 1)
				. $box('idat', $idat));
		};
		$exif = new TEXIF();
		$exif->setValueByName('Artist', 'SECRET-idat');
		$exif->setValueByName('Make', 'KEEP-make');
		$exif->setSignature('');
		$bytes = $build(pack('N', 0) . $exif->toBinary(), pack('N', 0) . $this->exif('SECRET-second'));

		// The first is cleaned by category where it lies; the second is zeroed, since it is not read.
		$file = TBMFF::fromString($bytes);
		self::assertSame('SECRET-idat', $file->getEXIF()->getValueByName('Artist'));
		self::assertSame(1, $file->clearPrivateData(TPrivacyCategory::Author));
		$round = TBMFF::fromString($file->toBinary());
		self::assertNull($round->getEXIF()->getValueByName('Artist'));
		self::assertSame('KEEP-make', $round->getEXIF()->getValueByName('Make'));
		self::assertStringContainsString('SECRET-second', $round->toBinary());
		self::assertSame(strlen($bytes), strlen($round->toBinary()));
		$round = $this->assertUnread($file->toBinary(), ['metadata items not read' => TPrivacyCategory::UnreadCarrier]);
		self::assertSame(strlen($bytes), strlen($round->toBinary()));

		// A first Exif item that does not parse is not read either.
		$this->assertUnread($build('SECRET-notexif'), ['metadata items not read' => TPrivacyCategory::UnreadCarrier]);

		// Bytes longer than the ones in the item data box have nowhere to go.
		$file = TBMFF::fromString($bytes);
		$this->expectException(TIOException::class);
		$file->setItemData($file->getItem(TBMFFItem::ExifType), str_repeat('x', 5000));
	}

	public function testMovieMetadataThatIsNotRead()
	{
		$box = [ContainerFixtures::class, 'box'];
		$keys = $box('meta', $box('hdlr', str_repeat("\0", 8) . 'mdta' . str_repeat("\0", 13))
			. $box('keys', pack('NN', 0, 1) . $box('mdta', 'com.apple.quicktime.location.ISO6709'))
			. $box('ilst', $box(pack('N', 1), $box('data', pack('NN', 1, 0) . '+48.1+009.5/SECRET-keyed'))));
		$movie = $box('ftyp', 'qt  ' . pack('N', 0) . 'qt  ')
			. $box('moov', $box('mvhd', str_repeat("\0", 100))
				. $keys
				. $box('trak', $box('tkhd', str_repeat("\0", 84)) . $box('udta', ContainerFixtures::userDataAtom("\xA9xyz", 'SECRET-track')) . $box('meta', 'SECRET-trackmeta'))
				. $box('udta', ContainerFixtures::userDataAtom("\xA9nam", 'a title') . $box('XMP_', '<x:xmpmeta>SECRET-xmp</x:xmpmeta>')))
			. $box('mdat', str_repeat("\x11", 32));
		$round = $this->assertUnread($movie, ['movie metadata not read' => TPrivacyCategory::UnreadCarrier]);
		self::assertSame(strlen($movie), strlen($round->toBinary()), 'the media after the movie box has not moved');
		self::assertStringStartsWith('4 boxes, ', TBMFF::fromString($movie)->getUnreadData()['movie metadata not read']);
		self::assertSame([], TBMFF::fromString(ContainerFixtures::movie())->getUnreadData());
	}

	public function testAMovieAheadOfItsMediaGivesUpALocationWithoutMoving()
	{
		// The movie box first and the media straight after it, with no free space between:
		// taking the location out cannot shorten the movie box, so the bytes become free
		// space inside it.
		$box = [ContainerFixtures::class, 'box'];
		$movie = $box('ftyp', 'qt  ' . pack('N', 0) . 'qt  ')
			. $box('moov', $box('mvhd', str_repeat("\0", 100)) . $box('udta', ContainerFixtures::userDataAtom("\xA9xyz", '+48.1234+009.5678/')))
			. $box('mdat', str_repeat("\x11", 32));
		$file = TBMFF::fromString($movie);
		self::assertSame(1, $file->clearPrivateData(TPrivacyCategory::Location));
		$out = $file->toBinary();
		self::assertSame(strlen($movie), strlen($out));
		self::assertSame(strpos($movie, 'mdat'), strpos($out, 'mdat'));
		self::assertStringNotContainsString('+48.1234', $out);
		self::assertNull(TBMFF::fromString($out)->getUserDataValue("\xA9xyz"));

		// Fewer than the eight bytes a free-space box takes cannot be given up this way.
		$file = TBMFF::fromString($movie);
		$this->expectException(TIOException::class);
		$file->setUserDataValue("\xA9xyz", '+48.1234+009.56/');
	}

	public function testAJpegThumbnailInAJfxxSegmentHasNoSizeLimit()
	{
		// A side is a byte in the palette and color forms.  A JPEG thumbnail states its own.
		$jfxx = new TJFXX();
		$jfxx->setFormat(TJFXX::JPEG_THUMB);
		$jfxx->setXThumbnail(300);
		$jfxx->setYThumbnail(300);
		$jfxx->setThumbnail("\xFF\xD8thumb\xFF\xD9");
		self::assertStringEndsWith("\xFF\xD8thumb\xFF\xD9", (string) $jfxx->toBinary());
		$jfxx->setFormat(TJFXX::COLOR_THUMB);
		try {
			$jfxx->toBinary();
			self::fail('a color thumbnail of 300 pixels a side was written');
		} catch (TInvalidDataValueException $e) {
			self::assertStringContainsString('255x255', $e->getMessage());
		}
		if (!function_exists('imagecreatetruecolor')) {
			self::markTestSkipped('ext-gd is required to make a thumbnail from an image');
		}
		$image = imagecreatetruecolor(300, 20);
		self::assertTrue($jfxx->setImage($image, TJFXX::EFFICIENCY_THUMB));
		self::assertSame(TJFXX::JPEG_THUMB, $jfxx->getFormat(), 'the smallest encoding of a larger picture can only be a JPEG');
		self::assertTrue($jfxx->setImage($image, TJFXX::JPEG_THUMB));
		$this->expectException(TInvalidDataValueException::class);
		$jfxx->setImage($image, TJFXX::PALETTE_THUMB);
	}
}
