<?php

use Prado\IO\Image\Meta\TIPTC;
use Prado\IO\Image\Meta\TIPTCTags;
use Prado\IO\Image\TImageFile;
use Prado\IO\Image\TJPEG;
use Prado\IO\Image\TPhotoshopIRB;
use Prado\IO\Image\TPhotoshopResource;
use Prado\IO\Image\TPhotoshopResourceNames;
use Prado\IO\Image\TPrivacyCategory;

class TPhotoshopIRBTest extends PHPUnit\Framework\TestCase
{
	public function testEveryResourceIsOneOfTheThreeThingsAScrubKnows()
	{
		// A resource says how the picture is shown and printed, and is kept; or identifies
		// someone or something, and is removed by its category; or is one this class can
		// say nothing of, reported and removed when that is asked for.
		$private = array_merge(...array_values(TOpenIRB::PrivacyResources));
		self::assertSame($private, array_values(array_unique($private)));
		self::assertSame(TOpenIRB::KeptResources, array_values(array_unique(TOpenIRB::KeptResources)));
		self::assertSame([], array_intersect($private, TOpenIRB::KeptResources));
		$carriers = [TPhotoshopResource::IptcNaa, ...TPhotoshopIRB::CarrierCopyResources];
		foreach ((new \ReflectionClass(TPhotoshopResource::class))->getConstants() as $name => $id) {
			if (is_int($id) && $id >= 0x03E8) {
				$lists = (int) in_array($id, $private, true) + (int) in_array($id, TOpenIRB::KeptResources, true) + (int) in_array($id, $carriers, true);
				self::assertSame(1, $lists, "$name is in one list");
				self::assertTrue(TOpenIRB::known($id), $name);
			}
		}
		self::assertTrue(TOpenIRB::known(2000));
		self::assertTrue(TOpenIRB::known(2997), 'a saved path');
		self::assertFalse(TOpenIRB::known(2998));
		self::assertFalse(TOpenIRB::known(0x0FA0), 'what a plug-in keeps for itself');

		$build = static function (): TPhotoshopIRB {
			$irb = new TPhotoshopIRB();
			$irb->setResource(new TPhotoshopResource(TPhotoshopResource::ResolutionInfo, str_repeat("\0", 16), 'a name of its own'));
			$irb->setResource(new TPhotoshopResource(0x03EE, "\x05Alpha"));
			$irb->setResource(new TPhotoshopResource(TPhotoshopResource::DocumentIds, pack('N', 77)));
			$irb->setResource(new TPhotoshopResource(0x03E9, 'a print record'));
			$irb->setResource(new TPhotoshopResource(0x0FA0, 'a plug-in resource'));
			$irb->setResource(new TPhotoshopResource(2000, 'a path', 'the name of the path'));
			return TPhotoshopIRB::parse($irb->toBinary());
		};
		$ids = static fn (TPhotoshopIRB $irb): array => array_map(static fn (TPhotoshopResource $r): int => $r->getId(), $irb->getResources());
		$names = static fn (TPhotoshopIRB $irb): array => array_values(array_filter(array_map(static fn (TPhotoshopResource $r): string => $r->getName(), $irb->getResources())));
		self::assertSame(['resources with no known purpose'], array_keys($build()->getUnreadData()));

		$cases = [
			TPrivacyCategory::Description => [3, [0x03EE], []],   // the channel names, and the two names resources were given
			TPrivacyCategory::SerialNumber => [1, [TPhotoshopResource::DocumentIds], ['a name of its own', 'the name of the path']],
			TPrivacyCategory::Software => [1, [0x03E9], ['a name of its own', 'the name of the path']],
			TPrivacyCategory::UnknownBlock => [1, [0x0FA0], ['a name of its own', 'the name of the path']],
		];
		foreach ($cases as $flag => [$count, $gone, $named]) {
			$irb = $build();
			self::assertSame($count, $irb->clearPrivateData($flag), "flag $flag");
			self::assertSame(array_values(array_diff($ids($build()), $gone)), $ids($irb), "flag $flag");
			self::assertSame($named, $names($irb), "flag $flag");
		}
		$irb = $build();
		self::assertSame(6, $irb->clearPrivateData());
		self::assertSame([TPhotoshopResource::ResolutionInfo, 2000], $ids($irb));
		self::assertSame(0, TPhotoshopIRB::parse($irb->toBinary())->clearPrivateData());
	}

	private function jpegBytes(int $w = 24, int $h = 16): string
	{
		$im = imagecreatetruecolor($w, $h);
		imagefilledrectangle($im, 0, 0, $w - 1, $h - 1, imagecolorallocate($im, 200, 60, 20));
		ob_start();
		imagejpeg($im, null, 80);
		return ob_get_clean();
	}

	public function testResourceRoundTrip()
	{
		$irb = new TPhotoshopIRB();
		$irb->setResource(new TPhotoshopResource(TPhotoshopResource::Url, 'https://example.org'));
		$irb->setResource(new TPhotoshopResource(TPhotoshopResource::CopyrightFlag, "\x01"));
		$irb->setResource(new TPhotoshopResource(TPhotoshopResource::GlobalAngle, pack('N', 30)));
		$irb->setResource(new TPhotoshopResource(0x0999, 'odd', 'nm'));   // odd-length data + named

		$reparsed = TPhotoshopIRB::parse($irb->toBinary());
		self::assertNotFalse($reparsed);
		self::assertCount(4, $reparsed);
		self::assertSame('https://example.org', $reparsed->getResource(TPhotoshopResource::Url)->decodeText());
		self::assertTrue($reparsed->getResource(TPhotoshopResource::CopyrightFlag)->decodeBoolean());
		self::assertSame(30, $reparsed->getResource(TPhotoshopResource::GlobalAngle)->decodeInteger());
		self::assertSame('odd', $reparsed->getResource(0x0999)->getData());
		self::assertSame('nm', $reparsed->getResource(0x0999)->getName());
	}

	public function testIptcBridge()
	{
		$iptc = new TIPTC();
		$iptc[TIPTCTags::ObjectName] = 'IRB Title';
		$irb = new TPhotoshopIRB();
		$irb->setIPTC($iptc);

		$reparsed = TPhotoshopIRB::parse($irb->toBinary());
		self::assertSame('IRB Title', $reparsed->getIPTC()[TIPTCTags::ObjectName]);

		$reparsed->setIPTC(null);
		self::assertNull($reparsed->getIPTC());
		self::assertFalse($reparsed->getResource(TPhotoshopResource::IptcNaa) !== null);
	}

	public function testSettingTheIptcItAlreadyHoldsLeavesTheResourceAsItIs()
	{
		// Datasets no writer here would order this way, under a resource with a name.
		$block = "\x1C\x02\x78\x00\x07caption" . "\x1C\x02\x05\x00\x04name";
		$irb = new TPhotoshopIRB();
		$irb->setResource(new TPhotoshopResource(TPhotoshopResource::IptcNaa, $block, 'named'));
		$before = $irb->toBinary();

		$iptc = $irb->getIPTC();
		$irb->setIPTC($iptc);
		self::assertSame('named', $irb->getResource(TPhotoshopResource::IptcNaa)->getName());
		self::assertSame(bin2hex($before), bin2hex($irb->toBinary()));

		// A changed set replaces it.
		$iptc[TIPTCTags::CaptionAbstract] = 'edited';
		$irb->setIPTC($iptc);
		self::assertSame("\x1C\x02\x78\x00\x06edited" . "\x1C\x02\x05\x00\x04name", $irb->getResource(TPhotoshopResource::IptcNaa)->getData());
	}

	public function testAResourceNameLongerThanItsLengthByteCanStateIsRefused()
	{
		// The name is stored behind one byte that states its length.  One of 300 bytes was
		// written with a length of 44, and the rest of it read back as the resource's data.
		$name = str_repeat('n', 255);
		$irb = new TPhotoshopIRB();
		$irb->setResource(new TPhotoshopResource(0x0BB7, 'data', $name));
		$round = TPhotoshopIRB::parse($irb->toBinary());
		self::assertSame($name, $round->getResource(0x0BB7)->getName());
		self::assertSame('data', $round->getResource(0x0BB7)->getData());

		$resource = new TPhotoshopResource(0x0BB7, 'data');
		try {
			$resource->setName($name . 'n');
			self::fail('a name of 256 bytes cannot be stated');
		} catch (\Prado\Exceptions\TInvalidDataValueException $refused) {
			self::assertStringContainsString('at most 255 bytes', $refused->getMessage());
		}
		self::assertSame('', $resource->getName());
		$this->expectException(\Prado\Exceptions\TInvalidDataValueException::class);
		new TPhotoshopResource(0x0BB7, 'data', $name . 'n');
	}

	public function testGetIptcAnswersNullForAnUnparsableResource()
	{
		$irb = new TPhotoshopIRB();
		$irb->setResource(new TPhotoshopResource(TPhotoshopResource::IptcNaa, 'not an IIM dataset'));

		// The resource is there but its bytes are not IPTC, so nothing is returned ...
		self::assertNull($irb->getIPTC());
		// ... and the resource itself is left exactly as it was found.
		self::assertSame('not an IIM dataset', $irb->getResource(TPhotoshopResource::IptcNaa)->getData());
		self::assertCount(1, $irb);

		// It is told apart from a block with none, reported, and removed only when a
		// carrier that was not read is asked to go.
		self::assertTrue($irb->getHasUnreadIptc());
		self::assertSame(['IPTC resource not read'], array_keys($irb->getUnreadData()));
		self::assertSame(['IPTC resource not read'], array_keys($irb->getUnreadData(TPrivacyCategory::UnreadCarrier)));
		self::assertSame(0, $irb->clearPrivateData(TPrivacyCategory::All & ~TPrivacyCategory::UnreadCarrier));
		self::assertCount(1, $irb);
		self::assertSame(1, $irb->clearPrivateData(TPrivacyCategory::UnreadCarrier));
		self::assertCount(0, $irb);

		self::assertFalse($irb->getHasUnreadIptc());
		$irb->setResource(new TPhotoshopResource(TPhotoshopResource::IptcNaa, ''));
		self::assertFalse($irb->getHasUnreadIptc(), 'an empty resource holds nothing to read');
		$irb->setResource(new TPhotoshopResource(TPhotoshopResource::IptcNaa, "\x1C\x02\x05\x00\x04name"));
		self::assertFalse($irb->getHasUnreadIptc());
		self::assertSame([], $irb->getUnreadData());
	}

	public function testDecoders()
	{
		$resolution = new TPhotoshopResource(
			TPhotoshopResource::ResolutionInfo,
			pack('N', 72 * 0x10000) . pack('n', 1) . pack('n', 2) . pack('N', 144 * 0x10000) . pack('n', 1) . pack('n', 1),
		);
		$decoded = $resolution->decodeResolutionInfo();
		self::assertEqualsWithDelta(72.0, $decoded['hRes'], 1e-9);
		self::assertEqualsWithDelta(144.0, $decoded['vRes'], 1e-9);

		$quality = new TPhotoshopResource(TPhotoshopResource::JpegQuality, pack('n', 8) . pack('n', 0x0101) . pack('n', 3));
		$decoded = $quality->decodeJpegQuality();
		self::assertSame(12, $decoded['quality']);
		self::assertSame('Progressive', $decoded['format']);
		self::assertSame(5, $decoded['progressiveScans']);

		$halftone = new TPhotoshopResource(
			TPhotoshopResource::GrayscaleHalftone,
			pack('N', 53 * 0x10000) . pack('n', 1) . pack('N', 45 * 0x10000) . pack('n', 1) . pack('n', 1) . str_repeat("\0", 4),
		);
		$channels = $halftone->decodeHalftone();
		self::assertEqualsWithDelta(53.0, $channels[0]['frequency'], 1e-9);
		self::assertEqualsWithDelta(45.0, $channels[0]['angle'], 1e-9);
		self::assertSame('Ellipse', $channels[0]['shape']);

		$curvePoints = [0, 0xFFFF, 100, 0xFFFF, 0xFFFF, 500, 0xFFFF, 0xFFFF, 0xFFFF, 900, 0xFFFF, 0xFFFF, 1000];
		$transfer = new TPhotoshopResource(
			TPhotoshopResource::GrayscaleTransferFunction,
			pack('n13', ...$curvePoints) . pack('n', 1),
		);
		$channels = $transfer->decodeTransferFunction();
		self::assertSame(0.0, $channels[0]['curve'][0]);
		self::assertSame(-1, $channels[0]['curve'][1]);
		self::assertSame(100.0, $channels[0]['curve'][12]);
		self::assertTrue($channels[0]['override']);

		$thumbJpeg = $this->jpegBytes(8, 6);
		$thumb = new TPhotoshopResource(
			TPhotoshopResource::Thumbnail5,
			pack('N', 1) . pack('N', 8) . pack('N', 6) . pack('N', 24) . pack('N', 144) . pack('N', strlen($thumbJpeg)) . pack('n', 24) . pack('n', 1) . $thumbJpeg,
		);
		$decoded = $thumb->decodeThumbnail();
		self::assertSame(8, $decoded['width']);
		self::assertSame($thumbJpeg, $decoded['jpeg']);

		$names = new TPhotoshopResource(TPhotoshopResource::IptcNaa);
		self::assertSame('IPTC-NAA record', $names->getResourceName());
		self::assertSame('Path Information', TPhotoshopResourceNames::nameOf(0x0800));
	}

	public function testChunkingSplitsLargeBlocks()
	{
		$irb = new TPhotoshopIRB();
		$irb->setResource(new TPhotoshopResource(0x0999, str_repeat('A', 70000)));
		$segments = $irb->toSegments();
		self::assertGreaterThan(2, count($segments));
		foreach ($segments as $segment) {
			self::assertStringStartsWith(TPhotoshopIRB::Signature, $segment);
			self::assertLessThanOrEqual(TPhotoshopIRB::ChunkSize + strlen(TPhotoshopIRB::Signature), strlen($segment));
		}
		$reparsed = TPhotoshopIRB::parse(TPhotoshopIRB::joinSegments($segments));
		self::assertSame(str_repeat('A', 70000), $reparsed->getResource(0x0999)->getData());
	}

	public function testTheSignatureInsideAResourceIsItsOwnText()
	{
		// A caption that holds the bytes of the signature: taken out wherever they occur,
		// the caption lost them.
		$caption = 'Text before ' . TPhotoshopIRB::Signature . ' and after';
		$irb = new TPhotoshopIRB();
		$irb->setResource(new TPhotoshopResource(0x03F0, $caption));
		$segments = $irb->toSegments();
		self::assertSame($caption, TPhotoshopIRB::parse($segments[0])->getResource(0x03F0)->getData());
		self::assertSame($caption, TPhotoshopIRB::parse(TPhotoshopIRB::joinSegments($segments))->getResource(0x03F0)->getData());
		// A piece with no signature of its own is joined as it is.
		self::assertSame('8BIMab', TPhotoshopIRB::joinSegments([TPhotoshopIRB::Signature . '8BIM', 'ab']));
	}

	public function testJpegIntegrationWithIrbAndIptcSync()
	{
		$jpeg = TJPEG::fromString($this->jpegBytes());

		$iptc = new TIPTC();
		$iptc[TIPTCTags::ObjectName] = 'Original';
		$irb = new TPhotoshopIRB();
		$irb->setIPTC($iptc);
		$irb->setResource(new TPhotoshopResource(TPhotoshopResource::Url, 'https://prado.example'));
		$jpeg->setPhotoshopIRB($irb);
		$jpeg->setIPTC($iptc);

		$reparsed = TJPEG::fromString($jpeg->toBinary());
		self::assertNotNull($reparsed->getPhotoshopIRB());
		self::assertSame('https://prado.example', $reparsed->getPhotoshopIRB()->getResource(TPhotoshopResource::Url)->decodeText());
		self::assertSame('Original', $reparsed->getIPTC()[TIPTCTags::ObjectName]);

		// Editing the live IPTC syncs into the IRB on the next compose.
		$reparsed->getIPTC()[TIPTCTags::ObjectName] = 'Edited';
		$again = TJPEG::fromString($reparsed->toBinary());
		self::assertSame('Edited', $again->getIPTC()[TIPTCTags::ObjectName]);
		self::assertSame('Edited', $again->getPhotoshopIRB()->getIPTC()[TIPTCTags::ObjectName]);

		// A large IRB round-trips across multiple APP13 segments.
		$again->getPhotoshopIRB()->setResource(new TPhotoshopResource(0x0998, str_repeat('B', 66000)));
		$multi = TJPEG::fromString($again->toBinary());
		self::assertSame(str_repeat('B', 66000), $multi->getPhotoshopIRB()->getResource(0x0998)->getData());
	}

	public function testParseStopsAtATruncatedResourceHeader()
	{
		$irb = new TPhotoshopIRB();
		$irb->setResource(new TPhotoshopResource(TPhotoshopResource::Url, 'https://example.org'));
		// A trailing 8BIM header that ends before its four size bytes is dropped.
		$stub = TPhotoshopIRB::ResourceSignature . pack('n', 0x0999) . "\x00\x00" . "\x00\x00";
		self::assertSame(10, strlen($stub));

		$reparsed = TPhotoshopIRB::parse($irb->toBinary() . $stub);
		self::assertCount(1, $reparsed);
		self::assertSame('https://example.org', $reparsed->getResource(TPhotoshopResource::Url)->decodeText());
		self::assertNull($reparsed->getResource(0x0999));

		// A block that is nothing but the truncated header holds no resource at all.
		self::assertFalse(TPhotoshopIRB::parse($stub));
	}

	public function testABlockOfMoreResourcesThanThePartCeilingAllowsReadsAsAbsent()
	{
		// Twelve bytes make an empty resource and each becomes an object, so a block of
		// nothing else is bounded the way a container's own parts are — but as metadata it
		// reads as absent rather than refusing the file that carries it.
		$empty = TPhotoshopIRB::ResourceSignature . pack('n', 0x0FA0) . "\x00\x00" . pack('N', 0);
		TImageFile::setMaxParts(8);
		try {
			self::assertCount(8, TPhotoshopIRB::parse(str_repeat($empty, 8)));
			self::assertFalse(TPhotoshopIRB::parse(str_repeat($empty, 12)));

			$jpeg = TJPEG::fromString("\xFF\xD8\xFF\xED" . pack('n', 2 + 14 + 144) . TPhotoshopIRB::Signature . str_repeat($empty, 12) . "\xFF\xD9");
			self::assertNull($jpeg->getPhotoshopIRB());
		} finally {
			TImageFile::setMaxParts(null);
		}
	}

	public function testEmptyIrbHasNoSegments()
	{
		$irb = new TPhotoshopIRB();
		self::assertSame('', $irb->toBinary());
		self::assertSame([], $irb->toSegments());

		$irb->setResource(new TPhotoshopResource(TPhotoshopResource::Url, 'https://example.org'));
		self::assertCount(1, $irb->toSegments());
	}

	public function testExifIrbBridge()
	{
		$irb = new TPhotoshopIRB();
		$irb->setResource(new TPhotoshopResource(TPhotoshopResource::Url, 'https://embedded.example'));

		$exif = new Prado\IO\Image\Meta\TEXIF();
		$exif->setIRB($irb);
		$reparsed = Prado\IO\Image\Meta\TEXIF::fromSegment($exif->toBinary());
		self::assertSame('https://embedded.example', $reparsed->getIRB()->getResource(TPhotoshopResource::Url)->decodeText());
	}
}

/** A resource block that shows the lists a scrub goes by. */
class TOpenIRB extends TPhotoshopIRB
{
	public const PrivacyResources = parent::PrivacyResources;

	public const KeptResources = parent::KeptResources;

	public static function known(int $id): bool
	{
		return static::isKnownResource($id);
	}
}
