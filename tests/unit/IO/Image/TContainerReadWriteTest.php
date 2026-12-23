<?php

use Prado\IO\Image\TAVI;
use Prado\IO\Image\TBMFF;
use Prado\IO\Image\TJXL;
use Prado\Exceptions\TInvalidDataTypeException;
use Prado\Exceptions\TIOException;
use Prado\IO\Image\IImageGraphicsLibrary;
use Prado\IO\Image\Meta\TEXIF;
use Prado\IO\Image\Meta\TEXIFAudio;
use Prado\IO\Image\Meta\TIPTC;
use Prado\IO\Image\Meta\TIPTCTags;
use Prado\IO\Image\Meta\TXMP;
use Prado\IO\Image\TImageChunk;
use Prado\IO\Image\TImageFile;
use Prado\IO\Image\TImageGraphics;
use Prado\IO\Image\TJPEG;
use Prado\IO\Image\TPhotoshopIRB;
use Prado\IO\Image\TPhotoshopResource;
use Prado\IO\Image\TPNG;
use Prado\IO\Image\TPrivacyCategory;
use Prado\IO\Image\TIFF\TTIFFDataType;
use Prado\IO\Image\TTIFF;
use Prado\IO\Image\TRIFFChunkType;
use Prado\IO\Image\TWebP;
use Prado\IO\TStream;
use Prado\IO\Image\TGIF;
use Prado\IO\Image\GIF\TGIFBlockType;
use Prado\IO\Image\GIF\TGIFExtension;
use Prado\IO\Image\GIF\TGIFFrame;
use Prado\IO\Image\Meta\TJFXX;
use Prado\IO\Image\Meta\TPictureInfo;
use Prado\IO\Image\Meta\JUMBF\TJUMBFBox;
use Prado\IO\Image\TIFF\TTIFFIfd;
use Prado\IO\Image\TIFF\TTIFFTag;

/**
 * Every supported container reads AND writes each metadata carrier its format defines: a
 * setter must survive a compose-and-reparse cycle rather than being accepted and dropped.
 */
class TContainerReadWriteTest extends PHPUnit\Framework\TestCase
{
	private function gdImage(int $w = 6, int $h = 4): \GdImage
	{
		$image = imagecreatetruecolor($w, $h);
		imagefilledrectangle($image, 0, 0, $w - 1, $h - 1, imagecolorallocate($image, 10, 120, 200));
		return $image;
	}

	private function png(): string
	{
		ob_start();
		imagepng($this->gdImage());
		return (string) ob_get_clean();
	}

	private function webp(): string
	{
		if (!function_exists('imagewebp')) {
			self::markTestSkipped('GD lacks WebP support.');
		}
		ob_start();
		imagewebp($this->gdImage());
		return (string) ob_get_clean();
	}

	private function exif(string $artist = 'A. Photographer'): TEXIF
	{
		$exif = new TEXIF();
		$exif->setSignature('');
		$exif->setValueByName('Artist', $artist);
		return $exif;
	}

	private function iptc(string $title = 'A Title'): TIPTC
	{
		$iptc = new TIPTC();
		$iptc[TIPTCTags::ObjectName] = $title;
		$iptc[TIPTCTags::Keywords] = ['alpha', 'beta'];
		return $iptc;
	}

	private function xmp(): TXMP
	{
		$xmp = TXMP::blank();
		$xmp->setProperty(TXMP::NS_DC, 'title', 'Container test');
		return $xmp;
	}

	//
	// ─── The regression this suite exists for ────────────────────────────────
	//

	public function testEveryContainerPersistsWhatItAccepts()
	{
		TestExtensions::requireZlib();
		$profile = ICCProfileBuilder::sRgb();
		$cases = [
			'JPEG' => [TJPEG::class, $this->jpeg()],
			'PNG' => [TPNG::class, $this->png()],
			'TIFF' => [TTIFF::class, TTIFF::fromImage($this->gdImage())->toBinary()],
		];
		foreach ($cases as $name => [$class, $bytes]) {
			$file = $class::fromString($bytes);
			$file->setICCProfile($profile);
			$file->setIPTC($this->iptc("$name title"));

			$round = $class::fromString($file->toBinary());
			self::assertSame(bin2hex($profile), bin2hex((string) $round->getICCProfile()), "$name ICC profile");
			self::assertSame("$name title", $round->getIPTC()[TIPTCTags::ObjectName], "$name IPTC");
			self::assertTrue($round->hasICCProfile(), "$name hasICCProfile");
			self::assertTrue($round->hasIPTC(), "$name hasIPTC");
		}
	}

	/**
	 * The other half of the matrix: a carrier the format has no home for must be **refused**,
	 * not accepted and dropped.  Clearing is always allowed, and a refusal must leave the file
	 * as it was rather than half-written.  WebP is proved on its own below, because its fixture
	 * needs GD's optional WebP support and a skip here would take the other containers with it.
	 */
	public function testEveryContainerRefusesTheCarriersItHasNoHomeFor()
	{
		$cases = [
			'GIF' => [TGIF::class, fn (): string => $this->gif(), ['IPTC']],
			'AVI' => [TAVI::class, fn (): string => ContainerFixtures::avi(), ['EXIF', 'ICCProfile', 'IPTC']],
			'BMFF' => [TBMFF::class, fn (): string => ContainerFixtures::heif(), ['IPTC']],
			'JXL' => [TJXL::class, fn (): string => ContainerFixtures::jxl(), ['ICCProfile', 'IPTC']],
			'WAVE' => [TEXIFAudio::class, fn (): string => ContainerFixtures::wave(), ['EXIF', 'ICCProfile', 'IPTC']],
		];
		foreach ($cases as $name => [$class, $bytes, $missing]) {
			foreach ($missing as $carrier) {
				$file = $class::fromString($bytes());
				self::assertNull($file->{"get$carrier"}(), "$name get$carrier");
				self::assertFalse($file->{"has$carrier"}(), "$name has$carrier");
				$file->{"set$carrier"}(null);       // dropping what is not there is always fine

				try {
					$file->{"set$carrier"}($this->carrierValue($carrier));
					self::fail("$name::set$carrier() must throw rather than drop the data");
				} catch (TIOException) {
				}
				self::assertNull(
					$class::fromString($file->toBinary())->{"get$carrier"}(),
					"$name wrote $carrier despite refusing it",
				);
			}
		}
	}

	/** A value of the kind the named carrier's setter takes. */
	private function carrierValue(string $carrier): TEXIF|TIPTC|string
	{
		return match ($carrier) {
			'EXIF' => $this->exif(),
			'IPTC' => $this->iptc(),
			'ICCProfile' => ICCProfileBuilder::sRgb(),
		};
	}

	/**
	 * A file of every container that carries a packet, holding one that names its author.
	 * @return array<string, array{0: class-string<TImageFile>, 1: string}> By container: the
	 *   class that counts its parses, and the bytes.
	 */
	private function filesWithAPacket(): array
	{
		$xmp = $this->xmp();
		$xmp->setProperty(TXMP::NS_DC, 'creator', 'SECRET-creator');
		$cases = [
			'JPEG' => [TCountedXmpJpeg::class, $this->jpeg()],
			'PNG' => [TCountedXmpPng::class, $this->png()],
			'GIF' => [TCountedXmpGif::class, $this->gif()],
			'TIFF' => [TCountedXmpTiff::class, TTIFF::fromImage($this->gdImage())->toBinary()],
			'AVI' => [TCountedXmpAvi::class, ContainerFixtures::avi()],
			'HEIF' => [TCountedXmpBmff::class, ContainerFixtures::heif()],
			'movie' => [TCountedXmpBmff::class, ContainerFixtures::movie()],
			'JPEG XL' => [TCountedXmpJxl::class, ContainerFixtures::jxl()],
		];
		if (function_exists('imagewebp')) {
			$cases['WebP'] = [TCountedXmpWebp::class, $this->webp()];
		}
		foreach ($cases as $name => [$class, $bytes]) {
			$file = $class::fromString($bytes);
			$file->setXMP($xmp);
			$cases[$name][1] = $file->toBinary();
		}
		return $cases;
	}

	public function testEveryContainerParsesItsPacketOnceUntilItChanges()
	{
		// The packet was parsed again by every call that asked for it: nine times for a
		// report, a scrub, a report and three questions, two of them for each report and
		// each scrub alone.  Now it is parsed once for the packet the file was read with
		// and once for the one the scrub wrote.
		$parsed = [];
		$left = [];
		foreach ($this->filesWithAPacket() as $name => [$class, $bytes]) {
			$file = $class::fromString($bytes);
			TCountedXmp::$parsed = 0;
			$file->getUnreadData();
			$file->clearPrivateData(TPrivacyCategory::Author);
			$file->getUnreadData();
			$file->hasXMP();
			$file->getXMP();
			$file->getXMP();
			$parsed[$name] = TCountedXmp::$parsed;
			$left[$name] = [$file->getXMP()?->getLangAltValue(TXMP::NS_DC, 'title'), str_contains((string) $file->getXmpText(), 'SECRET')];
		}
		self::assertSame(array_fill_keys(array_keys($parsed), 2), $parsed);
		self::assertSame(array_fill_keys(array_keys($left), ['Container test', false]), $left);
	}

	public function testAPacketGivenOutIsACopyOfItsOwn()
	{
		// Each call gives a packet of its own, as it did when each call parsed the text: a
		// change made to one is in the file, and in what the next call gives, once it is
		// set, and not before -- nor after, made to the object that was set.
		$seen = [];
		foreach ($this->filesWithAPacket() as $name => [$class, $bytes]) {
			$file = $class::fromString($bytes);
			$text = $file->getXmpText();
			$first = $file->getXMP();
			$first->setProperty(TXMP::NS_DC, 'title', 'Changed');
			$unset = [$first !== $file->getXMP(), $file->getXMP()->getLangAltValue(TXMP::NS_DC, 'title'), $file->getXmpText() === $text];
			$file->setXMP($first);
			$first->setProperty(TXMP::NS_DC, 'title', 'Changed again');
			$set = [$file->getXMP() !== $first, $file->getXMP()->getLangAltValue(TXMP::NS_DC, 'title')];
			// A copy holds a document of its own.
			$copy = clone $first;
			$copy->setProperty(TXMP::NS_DC, 'title', 'Copied');
			$seen[$name] = [$unset, $set, $first->getLangAltValue(TXMP::NS_DC, 'title')];
		}
		$expected = [[true, 'Container test', true], [true, 'Changed'], 'Changed again'];
		self::assertSame(array_fill_keys(array_keys($seen), $expected), $seen);
	}

	private function jpeg(): string
	{
		ob_start();
		imagejpeg($this->gdImage());
		return (string) ob_get_clean();
	}

	//
	// ─── IPTC as another writer left it ──────────────────────────────────────
	//

	/**
	 * Datasets nothing like the library's own writing of them: out of the order of their
	 * ids, a repeated one split by another, a name longer than its dataset allows.
	 */
	private function foreignIptc(): string
	{
		return "\x1C\x02\x78\x00\x07caption"
			. "\x1C\x02\x19\x00\x03one"
			. "\x1C\x02\x05\x00\x46" . str_repeat('n', 70)
			. "\x1C\x02\x19\x00\x03two";
	}

	private function foreignIrb(): TPhotoshopIRB
	{
		$irb = new TPhotoshopIRB();
		$irb->setResource(new TPhotoshopResource(TPhotoshopResource::IptcNaa, $this->foreignIptc(), 'named'));
		return $irb;
	}

	public function testARoundTripLeavesTheIptcOfAJpegOrPngByteForByte()
	{
		TestExtensions::requireZlib();
		// The block as Photoshop writes it into a JPEG: an APP13 segment after the SOI marker.
		$payload = "Photoshop 3.0\0" . $this->foreignIrb()->toBinary();
		$jpeg = $this->jpeg();
		$jpeg = substr($jpeg, 0, 2) . "\xFF\xED" . pack('n', strlen($payload) + 2) . $payload . substr($jpeg, 2);
		$png = TPNG::fromString($this->png());
		$png->setPhotoshopIRB($this->foreignIrb());

		foreach ([TJPEG::class => $jpeg, TPNG::class => $png->toBinary()] as $class => $bytes) {
			// One pass through the library settles the layout; the next must change nothing.
			$file = $class::fromString($bytes)->toBinary();

			// Read, looked at, and written: the same file.
			$read = $class::fromString($file);
			self::assertSame(['one', 'two'], $read->getIPTC()[TIPTCTags::Keywords], $class);
			self::assertSame(bin2hex($file), bin2hex($read->toBinary()), $class);
			self::assertSame('named', $read->getPhotoshopIRB()->getResource(TPhotoshopResource::IptcNaa)->getName(), $class);

			// Set back as it was read: still the same file.
			$read->setIPTC($read->getIPTC());
			self::assertSame(bin2hex($file), bin2hex($read->toBinary()), $class);

			// An edit is written, in the order the file had.
			$iptc = $read->getIPTC();
			$iptc[TIPTCTags::CaptionAbstract] = 'edited';
			$read->setIPTC($iptc);
			$edited = $class::fromString($read->toBinary())->getIPTC();
			self::assertSame('edited', $edited[TIPTCTags::CaptionAbstract], $class);
			self::assertSame([TIPTCTags::CaptionAbstract, TIPTCTags::Keywords, TIPTCTags::ObjectName], $edited->getKeys(), $class);
		}
	}

	/**
	 * A TIFF holding the foreign IPTC in tag 33723 under a type, in its Photoshop
	 * resources, or both.
	 * @param ?int $tagType
	 * @param bool $inResources
	 */
	private function tiffWithForeignIptc(?int $tagType, bool $inResources): string
	{
		$exif = $this->exif();
		$exif->getIfd0()->setTagValues(TTIFF::WidthTag, TTIFFDataType::ULong, [6]);
		$exif->getIfd0()->setTagValues(TTIFF::HeightTag, TTIFFDataType::ULong, [4]);
		if ($tagType !== null) {
			$exif->getIfd0()->setTagValues(TEXIF::IptcTag, $tagType, $tagType === TTIFFDataType::UByte ? array_map('ord', str_split($this->foreignIptc())) : $this->foreignIptc());
		}
		if ($inResources) {
			$exif->setIRB($this->foreignIrb());
		}
		return $exif->getTiff()->toBinary();
	}

	public function testARoundTripLeavesTheIptcOfATiffWhereAndAsItWas()
	{
		$undefined = TTIFFDataType::Undefined;
		$byte = TTIFFDataType::UByte;
		$homes = [
			'the tag, as UNDEFINED' => [$undefined, false],
			'the tag, as BYTE' => [$byte, false],
			'the Photoshop resources alone' => [null, true],
			'the tag and the Photoshop resources' => [$undefined, true],
		];
		foreach ($homes as $what => [$tagType, $inResources]) {
			// One pass through the library settles the layout; the next must change nothing.
			$file = TTIFF::fromString($this->tiffWithForeignIptc($tagType, $inResources))->toBinary();
			$read = TTIFF::fromString($file);
			self::assertSame(['one', 'two'], $read->getIPTC()[TIPTCTags::Keywords], $what);
			self::assertSame(bin2hex($file), bin2hex($read->toBinary()), $what);

			$tag = $read->getEXIF()->getIfd0()->getTag(TEXIF::IptcTag);
			self::assertSame($tagType, $tag?->getType(), "$what: no tag is added and none changes its type");
			self::assertSame($inResources ? 'named' : null, $read->getPhotoshopIRB()?->getResource(TPhotoshopResource::IptcNaa)->getName(), $what);

			// Set back as it was read, and written to a stream: still the same file.
			$read->setIPTC($read->getIPTC());
			$target = TStream::fromMemory('w+b');
			$read->streamTo($target);
			self::assertSame(bin2hex($file), bin2hex((string) $target), $what);
		}
	}

	public function testAChangedIptcIsWrittenToEveryHomeATiffKeepsItIn()
	{
		$undefined = TTIFFDataType::Undefined;
		foreach (['the tag' => [$undefined, false], 'the Photoshop resources' => [null, true], 'both' => [$undefined, true]] as $what => [$tagType, $inResources]) {
			$tiff = TTIFF::fromString($this->tiffWithForeignIptc($tagType, $inResources));
			$iptc = $tiff->getIPTC();
			$iptc[TIPTCTags::CaptionAbstract] = 'edited';
			$tiff->setIPTC($iptc);

			$read = TTIFF::fromString($tiff->toBinary());
			$tag = $read->getEXIF()->getIfd0()->getTag(TEXIF::IptcTag);
			self::assertSame(TTIFFDataType::ULong, $tag->getType(), "$what: a written tag is LONG");
			self::assertSame('edited', $read->getEXIF()->getIPTC()[TIPTCTags::CaptionAbstract], $what);
			self::assertSame($inResources ? 'edited' : null, $read->getPhotoshopIRB()?->getIPTC()[TIPTCTags::CaptionAbstract], "$what: the two never disagree");
			self::assertSame([TIPTCTags::CaptionAbstract, TIPTCTags::Keywords, TIPTCTags::ObjectName], $read->getIPTC()->getKeys(), $what);

			// Composing twice writes it once.
			self::assertSame(bin2hex($tiff->toBinary()), bin2hex($tiff->toBinary()), $what);

			// Dropped, it is gone from both.
			$read->setIPTC(null);
			$dropped = TTIFF::fromString($read->toBinary());
			self::assertNull($dropped->getIPTC(), $what);
			self::assertNull($dropped->getEXIF()->getIfd0()->getTag(TEXIF::IptcTag), $what);
			self::assertNull($dropped->getPhotoshopIRB()?->getResource(TPhotoshopResource::IptcNaa), $what);
		}
	}

	//
	// ─── JPEG ────────────────────────────────────────────────────────────────
	//

	public function testJpegRasterRoundTripKeepsEveryCarrier()
	{
		$profile = ICCProfileBuilder::sRgb();
		$jpeg = TJPEG::fromString($this->jpeg());
		$jpeg->setEXIF($this->exif());
		$jpeg->setIPTC($this->iptc('JPEG title'));
		$jpeg->setICCProfile($profile);
		$jpeg->setXMP($this->xmp());
		$jpeg->setComment('a comment');

		$loaded = TJPEG::fromString($jpeg->toBinary());
		$image = $loaded->getImage();
		self::assertInstanceOf(\GdImage::class, $image);
		self::assertSame([6, 4], TImageGraphics::getSize($image));

		$loaded->setImage(TImageGraphics::resampled($image, 12, 8), 90);
		$round = TJPEG::fromString($loaded->toBinary());

		self::assertSame([12, 8], [$round->getWidth(), $round->getHeight()]);
		self::assertSame('A. Photographer', $round->getEXIF()?->getValueByName('Artist'));
		self::assertSame('JPEG title', $round->getIPTC()[TIPTCTags::ObjectName]);
		self::assertSame(bin2hex($profile), bin2hex((string) $round->getICCProfile()));
		self::assertSame('Container test', $round->getXMP()?->getLangAltValue(TXMP::NS_DC, 'title'));
		// The comment lives as a raw segment rather than a parsed carrier: the frame swap
		// must keep those too.
		self::assertSame('a comment', $round->getComment());

		// And the result is a JPEG a decoder accepts.
		$size = getimagesizefromstring($round->toBinary());
		self::assertSame([12, 8], [$size[0], $size[1]]);
	}

	public function testJpegSetImageKeepsUnmodelledSegments()
	{
		// An application segment this class does not model is preserved; replacing the
		// pixels must not drop it.  (Adobe's own APP14 is the one that goes: it says how
		// the colors of the old scan were stored.)
		$jpeg = TJPEG::fromString($this->jpeg());
		$vendor = "Vendor\x00d\x80\x00\x00\x00\x00\x00";
		$segments = $jpeg->getSegments();
		$reflection = new ReflectionMethod(TJPEG::class, 'addSegment');
		$reflection->invoke($jpeg, 0xEE, 'raw', $vendor);
		self::assertCount(count($segments) + 1, $jpeg->getSegments());

		$jpeg->setImage($jpeg->getImage(), 85);
		$markers = array_column($jpeg->getSegments(), 'marker');
		self::assertContains(0xEE, $markers);
		self::assertSame($vendor, $jpeg->getSegments()[array_search(0xEE, $markers, true)]['payload']);
	}

	public function testJpegFromImage()
	{
		$jpeg = TJPEG::fromImage($this->gdImage(9, 7), 80);
		self::assertSame('JPEG', $jpeg->getFormat());
		self::assertSame([9, 7], [$jpeg->getWidth(), $jpeg->getHeight()]);
	}

	//
	// ─── PNG ─────────────────────────────────────────────────────────────────
	//

	public function testPngCarriersRoundTrip()
	{
		TestExtensions::requireZlib();
		$profile = ICCProfileBuilder::sRgb();
		$png = TPNG::fromString($this->png());
		$png->setICCProfile($profile);
		$png->setEXIF($this->exif());
		$png->setIPTC($this->iptc('PNG title'));
		$png->setXMP($this->xmp());

		$round = TPNG::fromString($png->toBinary());
		self::assertSame(bin2hex($profile), bin2hex((string) $round->getICCProfile()));
		self::assertSame('A. Photographer', $round->getEXIF()?->getValueByName('Artist'));
		self::assertSame('PNG title', $round->getIPTC()[TIPTCTags::ObjectName]);
		self::assertSame(['alpha', 'beta'], $round->getIPTC()[TIPTCTags::Keywords]);
		self::assertSame('Container test', $round->getXMP()?->getLangAltValue(TXMP::NS_DC, 'title'));
		self::assertInstanceOf(TPhotoshopIRB::class, $round->getPhotoshopIRB());

		// The chunk order the specification requires, and a file GD still reads.
		self::assertSame(
			['IHDR', 'iCCP', 'pHYs', 'eXIf', 'zTXt', 'iTXt', 'IDAT', 'IEND'],
			array_map(fn (TImageChunk $c): string => $c->getType(), $round->getChunks()),
		);
		self::assertInstanceOf(\GdImage::class, @imagecreatefromstring($round->toBinary()));
	}

	public function testPngCarriersAreRemovable()
	{
		TestExtensions::requireZlib();
		$png = TPNG::fromString($this->png());
		$png->setICCProfile(ICCProfileBuilder::sRgb());
		$png->setEXIF($this->exif());
		$png->setIPTC($this->iptc());
		$png->setXMP($this->xmp());

		$png->setICCProfile(null);
		$png->setEXIF(null);
		$png->setIPTC(null);
		$png->setXMP(null);

		$round = TPNG::fromString($png->toBinary());
		self::assertNull($round->getICCProfile());
		self::assertNull($round->getEXIF());
		self::assertNull($round->getIPTC());
		self::assertNull($round->getXMP());
		self::assertNull($round->getPhotoshopIRB());
		self::assertFalse($round->hasICCProfile());
		self::assertFalse($round->hasIPTC());
		self::assertSame(
			['IHDR', 'pHYs', 'IDAT', 'IEND'],
			array_map(fn (TImageChunk $c): string => $c->getType(), $round->getChunks()),
		);
	}

	public function testAResourceBlockThatHoldsNothingIsNoCarrier()
	{
		TestExtensions::requireZlib();
		// The software that wrote the file is all the block holds: a scrub empties it, and
		// written as a field or a chunk of no bytes it read as a block that did not parse,
		// which the next scrub had to remove.
		$irb = new TPhotoshopIRB();
		$irb->setResource(new TPhotoshopResource(TPhotoshopResource::VersionInfo, "\0\0\0\1\1\0\0\0\0\0\0\0\0\0\0\0\1"));
		$exif = $this->exif();
		$exif->getIfd0()->setTagValues(TTIFF::WidthTag, TTIFFDataType::ULong, [6]);
		$exif->getIfd0()->setTagValues(TTIFF::HeightTag, TTIFFDataType::ULong, [4]);
		$exif->setIRB($irb);
		$png = TPNG::fromString($this->png());
		$png->setPhotoshopIRB($irb);
		$counts = [];
		foreach ([TTIFF::class => $exif->getTiff()->toBinary(), TPNG::class => $png->toBinary()] as $class => $bytes) {
			$file = $class::fromString($bytes);
			$counts[$class] = $file->clearPrivateData();
			$read = $class::fromString($file->toBinary());
			self::assertNull($read->getPhotoshopIRB(), $class);
			self::assertSame([], $read->getUnreadData(), $class);
			self::assertSame(0, $read->clearPrivateData(), $class);
		}
		self::assertSame([TTIFF::class => 2, TPNG::class => 1], $counts);

		// Set as it is, it is no carrier either.
		$png->setPhotoshopIRB(new TPhotoshopIRB());
		self::assertSame(['IHDR', 'pHYs', 'IDAT', 'IEND'], array_map(fn (TImageChunk $c): string => $c->getType(), $png->getChunks()));
		$exif->setIRB(new TPhotoshopIRB());
		self::assertNull($exif->getIfd0()->getTag(TEXIF::IrbTag));
	}

	public function testPngChunkMutatorsKeepTheNormativeOrder()
	{
		$png = TPNG::fromString($this->png());

		// Each of these belongs before IDAT, wherever it is set from.
		$png->setChunk(new TImageChunk('gAMA', 4, 0, pack('N', 45455)));
		$png->setChunk(new TImageChunk('sRGB', 1, 0, "\x00"));
		$png->addChunk(new TImageChunk('tEXt', 0, 0, "Comment\x00first"));
		$png->addChunk(new TImageChunk('tEXt', 0, 0, "Author\x00second"));
		// An unknown ancillary type is legal anywhere, so it lands before IEND.
		$png->setChunk(new TImageChunk('prVt', 2, 0, 'hi'));

		$types = array_map(fn (TImageChunk $c): string => $c->getType(), $png->getChunks());
		self::assertSame(['IHDR', 'gAMA', 'sRGB', 'pHYs', 'tEXt', 'tEXt', 'IDAT', 'prVt', 'IEND'], $types);

		// Replacing is in place; the second call must not append a duplicate.
		$png->setChunk(new TImageChunk('gAMA', 4, 0, pack('N', 100000)));
		self::assertSame(1, count(array_filter($png->getChunks(), fn ($c) => $c->getType() === 'gAMA')));
		self::assertSame(pack('N', 100000), $png->getChunk('gAMA')?->getData());

		self::assertTrue($png->removeChunk('tEXt'));
		self::assertFalse($png->removeChunk('tEXt'));
		self::assertNull($png->getChunk('tEXt'));

		// The composed file re-reads, so the ordering is really valid.
		self::assertInstanceOf(TPNG::class, TPNG::fromString($png->toBinary()));
	}

	public function testPngSetChunksWholesale()
	{
		$png = TPNG::fromString($this->png());
		$chunks = $png->getChunks();
		$png->setChunks(array_reverse(array_reverse($chunks)));
		self::assertCount(count($chunks), $png->getChunks());

		self::expectException(TInvalidDataTypeException::class);
		$png->setChunks(['not a chunk']);
	}

	public function testPngRasterRoundTripCarriesMetadata()
	{
		TestExtensions::requireZlib();
		$profile = ICCProfileBuilder::sRgb();
		$png = TPNG::fromString($this->png());
		$png->setICCProfile($profile);
		$png->setEXIF($this->exif());
		$png->setXMP($this->xmp());

		$image = $png->getImage();
		self::assertInstanceOf(\GdImage::class, $image);
		self::assertSame([6, 4], TImageGraphics::getSize($image));

		$png->setImage(TImageGraphics::resampled($image, 12, 8));
		$round = TPNG::fromString($png->toBinary());
		self::assertSame(12, $round->getWidth());
		self::assertSame(8, $round->getHeight());
		self::assertSame(bin2hex($profile), bin2hex((string) $round->getICCProfile()));
		self::assertSame('A. Photographer', $round->getEXIF()?->getValueByName('Artist'));
		self::assertNotNull($round->getXMP());

		// Single-instance chunks must not double up when the encoder writes its own.
		$types = array_map(fn (TImageChunk $c): string => $c->getType(), $round->getChunks());
		self::assertSame(count($types), count(array_unique(array_diff($types, ['IDAT', 'tEXt', 'zTXt', 'iTXt']))) + count(array_intersect($types, ['IDAT', 'tEXt', 'zTXt', 'iTXt'])));
	}

	public function testPngFromImage()
	{
		$png = TPNG::fromImage($this->gdImage(9, 7));
		self::assertSame('PNG', $png->getFormat());
		self::assertSame([9, 7], [$png->getWidth(), $png->getHeight()]);
		self::assertSame('IHDR', $png->getChunks()[0]->getType());
	}

	public function testPngReadsForeignRawProfileForms()
	{
		TestExtensions::requireZlib();
		// A bare IIM block under the other keyword other writers use, and hexadecimal
		// broken across lines with stray whitespace, both decode.
		$png = TPNG::fromString($this->png());
		$iim = $this->iptc('From a bare block')->toBinary(false);
		$text = "\niptc\n" . sprintf('%8d', strlen($iim)) . "\n" . chunk_split(bin2hex($iim), 40, "\n");
		$payload = TPNG::IptcKeyword . "\x00" . $text;
		$png->addChunk(new TImageChunk('tEXt', strlen($payload), 0, $payload));

		$round = TPNG::fromString($png->toBinary());
		self::assertSame('From a bare block', $round->getIPTC()[TIPTCTags::ObjectName]);

		// Setting IPTC writes it where it was read, as the bare block it was.
		$round->setIPTC($this->iptc('Still bare'));
		$again = TPNG::fromString($round->toBinary());
		self::assertSame('Still bare', $again->getIPTC()[TIPTCTags::ObjectName]);
		self::assertNull($again->getPhotoshopIRB());
		self::assertStringContainsString(TPNG::IptcKeyword . "\x00\niptc\n", $again->toBinary());
		// A block set beside it is written under its own keyword, and the set it holds is the file's.
		$irb = new TPhotoshopIRB();
		$irb->setIPTC($this->iptc('Now in the IRB'));
		$again->setPhotoshopIRB($irb);
		$again = TPNG::fromString($again->toBinary());
		self::assertSame('Now in the IRB', $again->getIPTC()[TIPTCTags::ObjectName]);
		self::assertInstanceOf(TPhotoshopIRB::class, $again->getPhotoshopIRB());
	}

	public function testPngIgnoresMalformedRawProfiles()
	{
		$png = TPNG::fromString($this->png());
		foreach (['no newlines at all', "\nonly\ntwo", "\n8bim\n4\nnot hexadecimal!", "\n8bim\n1\nABC"] as $i => $text) {
			$payload = TPNG::IrbKeyword . "\x00" . $text;
			$fresh = TPNG::fromString($this->png());
			$fresh->addChunk(new TImageChunk('tEXt', strlen($payload), 0, $payload));
			self::assertNull($fresh->getPhotoshopIRB(), "case $i");
			self::assertNull($fresh->getIPTC(), "case $i");
		}
	}

	public function testPngRasterSettersRefuseAnImageTheirLibraryCannotWrite()
	{
		if (!extension_loaded('imagick')) {
			self::markTestSkipped('ext-imagick is not loaded.');
		}
		// An empty Imagick has no PNG bytes to give: the chunk model must not be replaced
		// with nothing, so both the setter and the factory refuse it.
		$png = TPNG::fromString($this->png());
		$before = $png->toBinary();
		try {
			$png->setImage(new Imagick());
			self::fail('an unwritable image was accepted');
		} catch (TIOException $e) {
		}
		self::assertSame(bin2hex($before), bin2hex($png->toBinary()));

		self::expectException(TIOException::class);
		TPNG::fromImage(new Imagick());
	}

	public function testPngDroppingIptcFromAFileThatHasNoneChangesNothing()
	{
		$png = TPNG::fromString($this->png());
		$before = $png->toBinary();
		$png->setIPTC(null);
		self::assertNull($png->getIPTC());
		self::assertNull($png->getPhotoshopIRB());
		// No empty 8BIM block is minted just to hold the absence.
		self::assertSame(bin2hex($before), bin2hex($png->toBinary()));
	}

	public function testPngAppendsAChunkWhenTheEndMarkerIsMissing()
	{
		// A type outside the normative order belongs before IEND; with no IEND to sit
		// before, it goes last instead of being dropped.
		$png = TPNG::fromString($this->png());
		self::assertTrue($png->removeChunk('IEND'));
		$png->addChunk(new TImageChunk('prVt', 2, 0, 'hi'));

		$types = array_map(fn (TImageChunk $c): string => $c->getType(), $png->getChunks());
		self::assertSame('prVt', end($types));
		self::assertSame('hi', $png->getChunk('prVt')?->getData());

		// Restoring the end marker puts it back after the private chunk, and the file reads.
		$png->addChunk(new TImageChunk('IEND', 0, 0, ''));
		$round = TPNG::fromString($png->toBinary());
		self::assertSame(
			['IHDR', 'pHYs', 'IDAT', 'prVt', 'IEND'],
			array_map(fn (TImageChunk $c): string => $c->getType(), $round->getChunks()),
		);
	}

	public function testPngReadsACompressedITxtPacketAndSkipsMalformedOnes()
	{
		TestExtensions::requireZlib();
		$packet = $this->xmp()->toPacketText();
		// iTXt: keyword, NUL, compression flag and method, language tag, translated
		// keyword, then the text — deflated when the flag is 1.
		$png = TPNG::fromString($this->png());
		$payload = TPNG::XmpKeyword . "\x00" . "\x01\x00" . "\x00" . "\x00" . gzcompress($packet);
		$png->setChunk(new TImageChunk('iTXt', strlen($payload), 0, $payload));
		self::assertSame($packet, $png->getXmpText());
		self::assertSame('Container test', $png->getXMP()?->getLangAltValue(TXMP::NS_DC, 'title'));

		// A compression flag with data that is not deflated reads as absent, not as noise.
		$bad = TPNG::XmpKeyword . "\x00" . "\x01\x00" . "\x00" . "\x00" . 'not deflated';
		$png->setChunk(new TImageChunk('iTXt', strlen($bad), 0, $bad));
		self::assertNull($png->getXmpText());

		// So do payloads missing the language tag or the translated keyword terminators.
		foreach (["\x00\x00", "\x00\x00en\x00"] as $i => $rest) {
			$fresh = TPNG::fromString($this->png());
			$truncated = TPNG::XmpKeyword . "\x00" . $rest;
			$fresh->setChunk(new TImageChunk('iTXt', strlen($truncated), 0, $truncated));
			self::assertNull($fresh->getXmpText(), "case $i");
			self::assertNull($fresh->getXMP(), "case $i");
		}

		// A malformed chunk does not hide a well-formed one written after it.
		$fresh = TPNG::fromString($this->png());
		$truncated = TPNG::XmpKeyword . "\x00" . "\x00\x00";
		$fresh->addChunk(new TImageChunk('iTXt', strlen($truncated), 0, $truncated));
		$fresh->addChunk(new TImageChunk('iTXt', strlen($payload), 0, $payload));
		self::assertSame($packet, $fresh->getXmpText());
	}

	public function testPngIgnoresAnUndecodableICCOrExifChunk()
	{
		$png = TPNG::fromString($this->png());
		$png->setChunk(new TImageChunk('iCCP', 8, 0, "name\x00\x00garbage"));
		$png->setChunk(new TImageChunk('eXIf', 4, 0, 'junk'));
		self::assertNull($png->getICCProfile());
		self::assertNull($png->getEXIF());

		// A payload without the name terminator, and an empty one.
		$png->setChunk(new TImageChunk('iCCP', 4, 0, 'name'));
		self::assertNull($png->getICCProfile());
		$png->setChunk(new TImageChunk('eXIf', 0, 0, ''));
		self::assertNull($png->getEXIF());
	}

	public function testPngTextThatIsNotTheCarrierItClaimsReadsAsAbsent()
	{
		// The chunk is well formed and its text decodes; what it holds is not a packet.
		$png = TPNG::fromString($this->png());
		$png->setXmpText('this is not an XMP packet');
		self::assertSame('this is not an XMP packet', $png->getXmpText());
		self::assertNull($png->getXMP());

		// The same for a raw profile whose hexadecimal decodes to bytes that are not IIM:
		// the profile is read, the record set is not, and the two must not be confused.
		$iim = $this->iptc('A real record set')->toBinary(false);
		foreach (['not IIM' => "\x00\x01\x02\x03", 'IIM' => $iim] as $label => $bytes) {
			$text = "\niptc\n" . sprintf('%8d', strlen($bytes)) . "\n" . chunk_split(bin2hex($bytes), 72, "\n");
			$payload = TPNG::IptcKeyword . "\x00" . $text;
			$fresh = TPNG::fromString($this->png());
			$fresh->addChunk(new TImageChunk('tEXt', strlen($payload), 0, $payload));
			if ($label === 'IIM') {
				self::assertSame('A real record set', $fresh->getIPTC()[TIPTCTags::ObjectName]);
			} else {
				self::assertNull($fresh->getIPTC(), $label);
			}
		}
	}

	public function testPngUninflatableCompressedTextReadsAsAbsent()
	{
		TestExtensions::requireZlib();
		// A zTXt chunk holds one compression-method byte and then deflated bytes; when
		// those do not inflate the carrier is absent, not partially read.
		$png = TPNG::fromString($this->png());
		$broken = TPNG::IrbKeyword . "\x00" . "\x00" . 'not deflated at all';
		$png->addChunk(new TImageChunk('zTXt', strlen($broken), 0, $broken));
		self::assertNull($png->getPhotoshopIRB());
		self::assertNull($png->getIPTC());
		self::assertFalse($png->hasIPTC());

		// The same keyword, properly deflated, reads — so it is the inflation that failed.
		$png->setIPTC($this->iptc('Deflated'));
		self::assertSame('Deflated', $png->getIPTC()[TIPTCTags::ObjectName]);
	}

	public function testPngEmptyOrCutShortXmpTextReadsAsAbsent()
	{
		// An iTXt chunk with the XMP keyword and no packet behind it: an empty text, and a
		// payload cut off before or inside its two flag bytes.  Each reads as absent, and
		// a scrub by category, which asks every carrier, passes over it.  One whose text
		// cannot be got at all is a carrier that was not read, which a scrub of everything
		// removes whole.
		$cases = ['empty text' => ["\x00\x00" . "\x00" . "\x00", 0], 'no flag bytes' => ['', 1], 'one flag byte' => ["\x00", 1]];
		foreach ($cases as $label => [$rest, $unread]) {
			$png = TPNG::fromString($this->png());
			$payload = TPNG::XmpKeyword . "\x00" . $rest;
			$png->setChunk(new TImageChunk('iTXt', strlen($payload), 0, $payload));
			self::assertNull($png->getXMP(), $label);
			self::assertSame(0, $png->clearPrivateData(TPrivacyCategory::All & ~TPrivacyCategory::Unread), $label);
			self::assertCount($unread, $png->getUnreadData(), $label);
			self::assertSame($unread, $png->clearPrivateData(), $label);
			self::assertSame([], $png->getUnreadData(), $label);
		}
	}

	public function testPngCompressedChunksInflateOnlyUpToTheCeiling()
	{
		TestExtensions::requireZlib();
		// Each of the three compressed carriers inflates past the probe's 1 KiB ceiling:
		// the stock class reads them, the probe reads them as absent rather than
		// allocating whatever the stream asks for.
		$profile = str_repeat("\x00", 4096);
		$packet = str_repeat('x', 4096);
		$png = TPNG::fromString($this->png());
		$png->setICCProfile($profile);                                  // iCCP
		$iptc = $this->iptc('Big');
		$iptc[TIPTCTags::CaptionAbstract] = str_repeat('A', 600);
		$png->setIPTC($iptc);                                           // zTXt, as hexadecimal
		$payload = TPNG::XmpKeyword . "\x00" . "\x01\x00" . "\x00" . "\x00" . gzcompress($packet);
		$png->addChunk(new TImageChunk('iTXt', strlen($payload), 0, $payload));
		$bytes = $png->toBinary();
		self::assertLessThan(1024, strlen($bytes), 'the file itself is small');

		$full = TPNG::fromString($bytes);
		self::assertSame($profile, $full->getICCProfile());
		self::assertSame(str_repeat('A', 600), $full->getIPTC()[TIPTCTags::CaptionAbstract]);
		self::assertSame($packet, $full->getXmpText());

		$capped = TSmallInflatePNG::fromString($bytes);
		self::assertNull($capped->getICCProfile());
		self::assertNull($capped->getIPTC());
		self::assertNull($capped->getXmpText());

		self::assertSame(16 * 1024 * 1024, TPNG::MaxInflatedSize);
		self::assertSame(1024, TSmallInflatePNG::getMaxInflatedSize());

		// A subclass that states its own ceiling is held to it, not to the memory budget.
		try {
			TImageFile::setMemoryBudget('1G');
			self::assertSame(128 << 20, TPNG::getMaxInflatedSize());
			self::assertSame(1024, TSmallInflatePNG::getMaxInflatedSize());
		} finally {
			TImageFile::setMemoryBudget(null);
		}

		// The ceiling also moves at run time, for every PNG class; none at all refuses each
		// compressed chunk rather than asking zlib for no limit.
		try {
			foreach ([1024, 0] as $ceiling) {
				TPNG::setMaxInflatedSize($ceiling);
				self::assertSame($ceiling, TPNG::getMaxInflatedSize());
				$capped = TPNG::fromString($bytes);
				self::assertNull($capped->getICCProfile());
				self::assertNull($capped->getIPTC());
				self::assertNull($capped->getXmpText());
			}
		} finally {
			TPNG::setMaxInflatedSize(null);
		}
		self::assertSame(TImageFile::getBudgetCeiling(TImageFile::BudgetBytesPerInflatedByte) ?? TPNG::MaxInflatedSize, TPNG::getMaxInflatedSize(), 'set back, the ceiling is the memory budget\'s again');
		self::assertSame($profile, TPNG::fromString($bytes)->getICCProfile());
	}

	public function testPngWithoutZlibReadsCompressedChunksAsAbsentAndRefusesToWriteThem()
	{
		TestExtensions::requireZlib();
		$png = TPNG::fromString($this->png());
		$png->setICCProfile(ICCProfileBuilder::sRgb());
		$png->setIPTC($this->iptc('Deflated'));
		$payload = TPNG::XmpKeyword . "\x00" . "\x01\x00" . "\x00" . "\x00" . gzcompress('a packet');
		$png->addChunk(new TImageChunk('iTXt', strlen($payload), 0, $payload));
		$bytes = $png->toBinary();

		// ext-zlib is only suggested.  Without it a compressed chunk cannot be read...
		$bare = TNoZlibPNG::fromString($bytes);
		self::assertNull($bare->getICCProfile());
		self::assertNull($bare->getIPTC());
		self::assertNull($bare->getXmpText());

		// ...and cannot be written, which is said rather than failing as an undefined
		// function; the refusal leaves the file as it was.
		foreach ([fn () => $bare->setICCProfile(ICCProfileBuilder::sRgb()), fn () => $bare->setIPTC($this->iptc('Other'))] as $i => $write) {
			try {
				$write();
				self::fail("write $i must be refused without ext-zlib");
			} catch (TIOException) {
			}
		}
		self::assertSame(bin2hex($bytes), bin2hex($bare->toBinary()));

		// A carrier that is not compressed needs no zlib.
		$bare->setXmpText('plain');
		self::assertSame('plain', $bare->getXmpText());
	}

	public function testWebPEmptyXmpChunkReadsAsAbsent()
	{
		// The chunk is there and holds nothing: no packet, and nothing for the scrub to trip on.
		$webp = TWebP::fromString($this->webp());
		$webp->setXMP($this->xmp());
		$bytes = $webp->toBinary();
		$at = strpos($bytes, 'XMP ');
		$length = unpack('V', substr($bytes, $at + 4, 4))[1];
		$emptied = substr($bytes, 0, $at) . 'XMP ' . pack('V', 0) . substr($bytes, $at + 8 + $length + ($length & 1));
		$emptied = substr_replace($emptied, pack('V', strlen($emptied) - 8), 4, 4);

		$round = TWebP::fromString($emptied);
		self::assertNull($round->getXMP());
		self::assertSame(0, $round->clearPrivateData());
	}

	public function testPngKeepsTheResourceBlockWhenOnlyItsIptcIsDropped()
	{
		TestExtensions::requireZlib();
		// The 8BIM block carries more than IPTC; dropping the record set must redact it
		// out of the block, not throw the block (and the other resources) away.
		$png = TPNG::fromString($this->png());
		$irb = new TPhotoshopIRB();
		$irb->setResource(new TPhotoshopResource(TPhotoshopResource::Url, 'https://example.org/photo'));
		$irb->setIPTC($this->iptc('PNG title'));
		$png->setPhotoshopIRB($irb);

		$png->setIPTC(null);
		$round = TPNG::fromString($png->toBinary());
		self::assertNull($round->getIPTC());
		self::assertFalse($round->hasIPTC());
		$kept = $round->getPhotoshopIRB();
		self::assertInstanceOf(TPhotoshopIRB::class, $kept);
		self::assertSame('https://example.org/photo', $kept->getResource(TPhotoshopResource::Url)?->getData());
		self::assertNull($kept->getResource(TPhotoshopResource::IptcNaa));
	}

	public function testPngTextChunkWithoutAKeywordSeparatorScrubsAsDescription()
	{
		// A writer that omitted the keyword NUL leaves a chunk that is all text: it has no
		// keyword, so only the Description category reaches it.
		$png = TPNG::fromString($this->png());
		$png->addChunk(new TImageChunk('tEXt', 10, 0, 'no keyword'));

		self::assertSame(0, $png->clearPrivateData(TPrivacyCategory::Author));
		self::assertSame('no keyword', $png->getChunk('tEXt')?->getData());

		self::assertSame(1, $png->clearPrivateData(TPrivacyCategory::Description));
		self::assertNull($png->getChunk('tEXt'));
	}

	//
	// ─── WebP ────────────────────────────────────────────────────────────────
	//

	public function testWebPCarriersRoundTrip()
	{
		$profile = ICCProfileBuilder::sRgb();
		$webp = TWebP::fromString($this->webp());
		// A simple file has no VP8X; metadata must add one.
		self::assertNull($webp->getRIFF()?->getChunk(TRIFFChunkType::Vp8Extended));

		$webp->setICCProfile($profile);
		$webp->setEXIF($this->exif());
		$webp->setXMP($this->xmp());

		$round = TWebP::fromString($webp->toBinary());
		self::assertSame(bin2hex($profile), bin2hex((string) $round->getICCProfile()));
		self::assertSame('A. Photographer', $round->getEXIF()?->getValueByName('Artist'));
		self::assertSame('Container test', $round->getXMP()?->getLangAltValue(TXMP::NS_DC, 'title'));
		self::assertSame([6, 4], [$round->getWidth(), $round->getHeight()]);

		// The specification's chunk order, and every feature flag set.
		self::assertSame(
			['VP8X', 'ICCP', 'VP8 ', 'EXIF', 'XMP '],
			array_map(fn (TImageChunk $c): string => $c->getType(), (array) $round->getRIFF()?->getChunks()),
		);
		$flags = ord((string) $round->getRIFF()?->getChunk(TRIFFChunkType::Vp8Extended)?->getData()[0]);
		self::assertSame(TWebP::Vp8xICCFlag, $flags & TWebP::Vp8xICCFlag);
		self::assertSame(TWebP::Vp8xExifFlag, $flags & TWebP::Vp8xExifFlag);
		self::assertSame(TWebP::Vp8xXmpFlag, $flags & TWebP::Vp8xXmpFlag);
	}

	public function testWebPCarriersAreRemovableAndClearTheirFlags()
	{
		$webp = TWebP::fromString($this->webp());
		$webp->setICCProfile(ICCProfileBuilder::sRgb());
		$webp->setEXIF($this->exif());
		$webp->setXMP($this->xmp());

		$webp->setICCProfile(null);
		$webp->setEXIF(null);
		$webp->setXMP(null);

		$round = TWebP::fromString($webp->toBinary());
		self::assertNull($round->getICCProfile());
		self::assertNull($round->getEXIF());
		self::assertNull($round->getXMP());
		self::assertSame(0, ord((string) $round->getRIFF()?->getChunk(TRIFFChunkType::Vp8Extended)?->getData()[0]));
	}

	public function testWebPRefusesIptcRatherThanDroppingIt()
	{
		$webp = TWebP::fromString($this->webp());
		self::assertNull($webp->getIPTC());
		self::assertFalse($webp->hasIPTC());
		$webp->setIPTC(null);   // a null is accepted: nothing to store

		self::expectException(TIOException::class);
		$webp->setIPTC($this->iptc());
	}

	public function testWebPRasterRoundTripCarriesMetadata()
	{
		$profile = ICCProfileBuilder::sRgb();
		$webp = TWebP::fromString($this->webp());
		$webp->setICCProfile($profile);
		$webp->setEXIF($this->exif());
		$webp->setXMP($this->xmp());

		$image = $webp->getImage();
		self::assertTrue(TImageGraphics::isImage($image));
		$webp->setImage(TImageGraphics::resampled($image, 12, 8), 90);

		$round = TWebP::fromString($webp->toBinary());
		self::assertSame([12, 8], [$round->getWidth(), $round->getHeight()]);
		self::assertSame(bin2hex($profile), bin2hex((string) $round->getICCProfile()));
		self::assertSame('A. Photographer', $round->getEXIF()?->getValueByName('Artist'));
		self::assertNotNull($round->getXMP());
	}

	public function testWebPFromImage()
	{
		if (!TImageGraphics::supports(IImageGraphicsLibrary::CapabilityWebP)) {
			self::markTestSkipped('the default graphics library cannot write WebP.');
		}
		$webp = TWebP::fromImage($this->gdImage(9, 7));
		self::assertSame('WebP', $webp->getFormat());
		self::assertSame([9, 7], [$webp->getWidth(), $webp->getHeight()]);
	}

	public function testWebPIgnoresAnUndecodableExifChunk()
	{
		$webp = TWebP::fromString($this->webp());
		$webp->setEXIF($this->exif());
		$webp->getRIFF()?->getChunk(TRIFFChunkType::Exif)?->setData('not TIFF');
		self::assertNull($webp->getEXIF());

		$webp->getRIFF()?->getChunk(TRIFFChunkType::Exif)?->setData('');
		self::assertNull($webp->getEXIF());
	}

	//
	// ─── GIF ─────────────────────────────────────────────────────────────────
	//

	/**
	 * A file of every container, holding every carrier it takes, each naming its author.
	 * @return array<string, array{0: class-string, 1: string}> By container: its class, and
	 *   the bytes.
	 */
	private function filesOfEveryCarrier(): array
	{
		$xmp = $this->xmp();
		$xmp->setProperty(TXMP::NS_DC, 'creator', 'SECRET-xmp');
		$iptc = $this->iptc();
		$iptc[TIPTCTags::ByLine] = 'SECRET-iptc';
		$carriers = ['EXIF' => $this->exif('SECRET-exif'), 'IPTC' => $iptc, 'XMP' => $xmp];
		$cases = [
			'JPEG' => [TJPEG::class, $this->jpeg(), ['EXIF', 'IPTC', 'XMP']],
			'PNG' => [TPNG::class, $this->png(), ['EXIF', 'IPTC', 'XMP']],
			'GIF' => [TGIF::class, $this->gif(), ['XMP']],
			'TIFF' => [TTIFF::class, TTIFF::fromImage($this->gdImage())->toBinary(), ['EXIF', 'IPTC', 'XMP']],
			'AVI' => [TAVI::class, ContainerFixtures::avi(), ['XMP']],
			'WAVE' => [TEXIFAudio::class, ContainerFixtures::wave(), ['XMP']],
			'HEIF' => [TBMFF::class, ContainerFixtures::heif(), ['EXIF', 'XMP']],
			'movie' => [TBMFF::class, ContainerFixtures::movie(), ['XMP']],
			'JPEG XL' => [TJXL::class, ContainerFixtures::jxl(), ['EXIF', 'XMP']],
		];
		if (function_exists('imagewebp')) {
			$cases['WebP'] = [TWebP::class, $this->webp(), ['EXIF', 'XMP']];
		}
		if (!function_exists('gzcompress')) {
			unset($cases['PNG']);   // which writes a new carrier deflated
		}
		$files = [];
		foreach ($cases as $name => [$class, $bytes, $takes]) {
			$file = $class::fromString($bytes);
			foreach ($takes as $carrier) {
				$file->{"set$carrier"}($carriers[$carrier]);
			}
			$files[$name] = [$class, $file->toBinary()];
		}
		return $files;
	}

	public function testACopyOfAFileIsAFileOfItsOwn()
	{
		// A copy shared the carriers and the chunks of the file it was made of: scrubbed, it
		// took the metadata out of the file its caller had kept to go on with.
		$seen = [];
		foreach ($this->filesOfEveryCarrier() as $name => [$class, $bytes]) {
			$readers = ['whole' => static fn () => $class::fromString($bytes)];
			if (method_exists($class, 'fromStreamLazy')) {
				$readers['lazily'] = static fn () => $class::fromStreamLazy(TestIOHelper::dataResource($bytes));
			}
			foreach ($readers as $how => $open) {
				$written = static function (object $file): string {
					$handle = TestIOHelper::memoryResource();
					$file instanceof TImageFile ? $file->streamTo($handle) : $file->writeTo($handle);
					return TestIOHelper::contents($handle);
				};
				$alone = $open();
				$count = $alone->clearPrivateData();
				$scrubbed = $written($alone);

				$file = $open();
				$file->getUnreadData();     // whatever a file keeps of what it found is not the copy's
				$read = $written($file);
				$copy = clone $file;
				$results = [$copy->clearPrivateData() === $count, $written($copy) === $scrubbed, $written($file) === $read];
				// The other way about: what is done to the file is not done to its copy.
				$copy = clone $file;
				$file->clearPrivateData();
				$seen["$name read $how"] = [...$results, $written($file) === $scrubbed, $written($copy) === $read, str_contains($read, 'SECRET'), str_contains($scrubbed, 'SECRET')];
			}
		}
		self::assertSame(array_fill_keys(array_keys($seen), [true, true, true, true, true, true, false]), $seen);
	}

	public function testACarrierOfACopyIsNotTheCarrierOfTheFile()
	{
		// What a getter hands out live is changed by its caller, and that reached the file
		// the copy was made of, or the other way about.
		$seen = [];
		foreach ($this->filesOfEveryCarrier() as $name => [$class, $bytes]) {
			$file = $class::fromString($bytes);
			$copy = clone $file;
			$copy->getEXIF()?->setValueByName('Artist', 'Someone else');
			$iptc = $copy->getIPTC();
			if ($iptc !== null) {
				$iptc[TIPTCTags::ByLine] = 'Someone else';
			}
			$seen[$name] = [$file->getEXIF()?->getValueByName('Artist') ?? 'SECRET-exif', $file->getIPTC()[TIPTCTags::ByLine] ?? ['SECRET-iptc'], $file->toBinary() === $bytes];
		}
		self::assertSame(array_fill_keys(array_keys($seen), ['SECRET-exif', ['SECRET-iptc'], true]), $seen);
	}

	public function testACopyOfAJpegHoldsItsOwnThumbnailsAndBoxes()
	{
		$jpeg = TJPEG::fromString($this->jpeg());
		$jfxx = new TJFXX();
		$jfxx->setImage($this->gdImage());
		$jpeg->setJFXX($jfxx);
		$meta = new TEXIF();
		$meta->setSignature(TEXIF::MetaSignature);
		$jpeg->setMeta($meta);
		$info = new TPictureInfo();
		$info->setText("Type=X\r\n");
		$jpeg->setPictureInfo($info);
		$jpeg->setJumbfBoxes([new TJUMBFBox('free', 'zeros')]);
		$copy = clone $jpeg;
		$shared = [];
		foreach (['getJFIF', 'getJFXX', 'getMeta', 'getPictureInfo'] as $getter) {
			$shared[$getter] = $jpeg->$getter() === null ? null : $copy->$getter() === $jpeg->$getter();
		}
		$shared['getJumbfBoxes'] = $copy->getJumbfBoxes()[0] === $jpeg->getJumbfBoxes()[0];
		self::assertSame(array_fill_keys(['getJFIF', 'getJFXX', 'getMeta', 'getPictureInfo', 'getJumbfBoxes'], false), $shared);
		self::assertSame(bin2hex($jpeg->toBinary()), bin2hex($copy->toBinary()));
	}

	public function testTheMetadataOfATiffFileIsABlockInAnother()
	{
		// The metadata of a TIFF file went into another container as it is: its strips with
		// it, its other pages, and the word that its XMP and IPTC fields are the file's to
		// read, so that no scrub of the file they were put in reached them.
		$xmp = $this->xmp();
		$xmp->setProperty(TXMP::NS_DC, 'creator', 'SECRET-xmp');
		$tiff = TTIFF::fromImage($this->gdImage(), TTIFF::CompressionNone);
		$tiff->setXMP($xmp);
		$tiff->getEXIF()->setValueByName('Artist', 'SECRET-exif');
		$second = new TTIFFIfd();
		$tiff->getEXIF()->getTiff()->addIfd($second);
		$second->setTagValues(270, TTIFFDataType::Ascii, 'SECRET-page');
		$tiff = TTIFF::fromString($tiff->toBinary());
		$before = $tiff->toBinary();
		$picture = str_repeat("\x0A\x78\xC8", 6);

		$cases = [
			'JPEG' => TJPEG::fromString($this->jpeg()),
			'PNG' => TPNG::fromString($this->png()),
			'HEIF' => TBMFF::fromString(ContainerFixtures::heif()),
			'JPEG XL' => TJXL::fromString(ContainerFixtures::jxl()),
		];
		if (function_exists('imagewebp')) {
			$cases['WebP'] = TWebP::fromString($this->webp());
		}
		$seen = [];
		foreach ($cases as $name => $file) {
			$file->setEXIF($tiff->getEXIF());
			$bytes = $file->toBinary();
			$copied = [str_contains($bytes, 'SECRET-exif'), str_contains($bytes, 'SECRET-xmp'), str_contains($bytes, 'SECRET-page'), str_contains($bytes, $picture)];
			$file->clearPrivateData();
			$again = $file::fromString($file->toBinary());
			$seen[$name] = [...$copied, str_contains($file->toBinary(), 'SECRET'), $again->getUnreadData(), $again->clearPrivateData()];
		}
		self::assertSame(array_fill_keys(array_keys($seen), [true, true, false, false, false, [], 0]), $seen);
		// The TIFF is as it was, and what is no TIFF file's goes in as the object it is.
		self::assertSame(bin2hex($before), bin2hex($tiff->toBinary()));
		$exif = $this->exif();
		self::assertSame($exif, $exif->toBlock());
		// So with the block a Photoshop resource holds.
		$irb = new TPhotoshopIRB();
		$irb->setEXIF($tiff->getEXIF());
		self::assertStringNotContainsString($picture, $irb->toBinary());
		self::assertStringContainsString('SECRET-exif', $irb->toBinary());
		// A thumbnail set in the metadata goes with it, in a directory of its own.
		$pages = TTIFF::fromString($before)->getEXIF();
		$pages->setThumbnail("\xFF\xD8\xFF\xD9");
		$block = $pages->toBlock();
		self::assertSame(["\xFF\xD8\xFF\xD9", false], [$block->getThumbnail(), str_contains($block->toBinary(), 'SECRET-page')]);
	}

	public function testACopySharesNoObjectWithTheFile()
	{
		// What a file has worked out of itself is kept in it as objects too -- the packet it
		// has read, the chunks and boxes it has judged -- and a copy that kept those answered
		// for the file it was made of.
		$shared = [];
		$profile = ICCProfileBuilder::sRgb();
		$chunk = "Raw profile type icc\0\nicc\n" . sprintf("%8d\n", strlen($profile)) . bin2hex($profile);
		$chunk = pack('N', strlen($chunk)) . 'tEXt' . $chunk . pack('N', crc32('tEXt' . $chunk));
		$files = $this->filesOfEveryCarrier() + [
			'PNG with a raw profile' => [TPNG::class, substr_replace($this->png(), $chunk, 33, 0)],
			'JPEG XL with a compressed box' => [TJXL::class, ContainerFixtures::jxl(pack('N', 13) . 'brobxml ' . '?')],
		];
		foreach ($files as $name => [$class, $bytes]) {
			$file = $class::fromString($bytes);
			$file->getUnreadData();
			$file->hasXMP();
			if ($file instanceof TAVI) {
				$file->getCanRearrange();
			}
			$copy = clone $file;
			$shared[$name] = array_values(array_intersect_key(self::objectsOf($file), self::objectsOf($copy)));
		}
		self::assertSame(array_fill_keys(array_keys($shared), []), $shared);
	}

	/**
	 * Gathers every object an object holds, at any depth, but for the nodes of a document.
	 * @param object $root
	 * @return array<int, class-string> The class of each, by its number.
	 */
	private static function objectsOf(object $root): array
	{
		$found = [];
		$pending = [$root];
		while ($pending !== []) {
			$value = array_pop($pending);
			if (is_object($value)) {
				if ($value instanceof \DOMNode || isset($found[spl_object_id($value)])) {
					continue;
				}
				$found[spl_object_id($value)] = $value::class;
				if ($value instanceof \WeakMap) {
					foreach ($value as $key => $held) {
						array_push($pending, $key, $held);
					}
					continue;
				}
				$value = (array) $value;
			}
			array_push($pending, ...array_values(array_filter($value, static fn (mixed $held): bool => is_object($held) || is_array($held))));
		}
		return $found;
	}

	/** A TIFF of one page of pixels and a second directory of the fields given, which may name `picture`. */
	private function tiffWithSecondPage(array $fields, string $picture): string
	{
		return ContainerFixtures::tiff([
			'page' => ['ifd', [[256, 3, "\2\0"], [257, 3, "\1\0"], [258, 3, "\x08\0"], [259, 3, "\1\0"], [262, 3, "\1\0"], [273, 4, ['@', 'pixels']], [277, 3, "\1\0"], [278, 3, "\1\0"], [279, 4, "\2\0\0\0"], [315, 2, "SECRET-exif\0"]], 'second'],
			'pixels' => ['raw', "\x7F\x3F"],
			'second' => ['ifd', $fields],
			'picture' => ['raw', $picture],
			'sub' => ['ifd', [[270, 2, "SECRET-page\0"]]],
		]);
	}

	public function testTheThumbnailOfATiffFileGoesWithItsMetadata()
	{
		// It went with nothing: the second directory was left with the pages, whatever it was.
		$drawn = TJPEG::fromString($this->jpeg());
		$drawn->setComment(null);   // GD's own
		$jpeg = $drawn->toBinary();
		$comment = substr($jpeg, 0, 2) . "\xFF\xFE" . pack('n', 14) . 'SECRET-inner' . substr($jpeg, 2);
		$reduced = [254, 4, "\1\0\0\0"];
		$size = static fn (string $picture): string => pack('V', strlen($picture));
		$stream = static fn (string $picture, array ...$more): array => [$reduced, [259, 3, "\6\0"], ...$more, [513, 4, ['@', 'picture']], [514, 4, $size($picture)], [700, 1, 'SECRET-page']];
		$strips = static fn (string $picture, int $compression, array ...$more): array => [...$more, [256, 3, pack('v', strlen($picture))], [257, 3, "\1\0"], [259, 3, pack('v', $compression)], [273, 4, ['@', 'picture']], [279, 4, $size($picture)]];
		$long = $jpeg . str_repeat("\0", TJPEG::MaxSegmentPayload);
		$pages = [
			'a JPEG stream' => [$stream($jpeg, [273, 4, ['@', 'pixels']], [279, 4, "\2\0\0\0"], [330, 4, ['@', 'sub']], [519, 4, ['@', 'picture']]), $jpeg],   // stored in strips as well, with a picture under it and a table of the older JPEG
			'a JPEG stream marked by the older field' => [[[255, 3, "\2\0"], [513, 4, ['@', 'picture']], [514, 4, $size($jpeg)]], $jpeg],
			'one with a comment of its own' => [$stream($comment), $comment],
			'uncompressed strips' => [$strips('eight by', 1, $reduced), 'eight by'],
			'a page of its own' => [[[513, 4, ['@', 'picture']], [514, 4, $size($jpeg)]], $jpeg],
			'a page of strips' => [$strips('eight by', 1), 'eight by'],
			'strips of a compression Exif does not have' => [$strips('eight by', 5, $reduced), 'eight by'],
			'a stream longer than a segment' => [$stream($long), $long],
			'strips longer than a segment' => [$strips($long, 1, $reduced), $long],
			'no picture' => [[$reduced, [270, 2, "SECRET-page\0"]], ''],
		];
		$seen = [];
		foreach ($pages as $name => [$fields, $picture]) {
			$bytes = $this->tiffWithSecondPage($fields, $picture);
			foreach ([TTIFF::fromString($bytes), TTIFF::fromStreamLazy(TestIOHelper::dataResource($bytes))] as $tiff) {
				$before = $tiff->getEXIF()->getTiff()->getIfd(1)->getTags();
				$file = TJPEG::fromString($this->jpeg());
				$file->setEXIF($tiff->getEXIF());
				$written = $file->toBinary();
				$read = TJPEG::fromString($written);
				$answer = [
					$read->getEXIF()->getThumbnail() === null ? null : $read->getEXIF()->getThumbnail() === $picture,
					$picture !== '' && str_contains($written, $picture),
					count($read->getEXIF()->getTiff()->getIfds()),
					str_contains($written, 'SECRET-exif') && !str_contains($written, 'SECRET-page'),
					array_keys($file->getUnreadData()),
					$before === $tiff->getEXIF()->getTiff()->getIfd(1)->getTags(),
				];
				$removed = $file->clearPrivateData(TPrivacyCategory::Thumbnail);
				$answer[] = [$removed > 0, $picture !== '' && str_contains($file->toBinary(), $picture)];
				$file->clearPrivateData();
				$answer[] = TJPEG::fromString($file->toBinary())->clearPrivateData();
				$seen[$name][] = $answer;
			}
		}
		$carried = [true, true, 2, true, [], true, [true, false], 0];
		$left = [null, false, 1, true, [], true, [false, false], 0];
		self::assertSame(array_map(static fn (array $answer): array => [$answer, $answer], [
			'a JPEG stream' => $carried,
			'a JPEG stream marked by the older field' => $carried,
			'one with a comment of its own' => [true, true, 2, true, ['EXIF thumbnail holding metadata'], true, [true, false], 0],
			'uncompressed strips' => [null, true, 2, true, [], true, [true, false], 0],
			'a page of its own' => $left,
			'a page of strips' => $left,
			'strips of a compression Exif does not have' => $left,
			'a stream longer than a segment' => $left,
			'strips longer than a segment' => $left,
			'no picture' => $left,
		]), $seen);

		// Read as an Exif block and told by its strips, it has the stream for its thumbnail
		// whatever the directory says, and it is that that goes.
		$block = TEXIF::fromTiffString($this->tiffWithSecondPage(...$pages['a page of its own']))->toBlock();
		self::assertSame([true, false], [$block->getThumbnail() === $jpeg, $block->getIfd0()->hasTag(273)]);
		$block = TEXIF::fromTiffString($this->tiffWithSecondPage(...$pages['a JPEG stream']))->toBlock();
		self::assertSame([true, [254, 259]], [$block->getThumbnail() === $jpeg, array_map(static fn (TTIFFTag $tag): int => $tag->getId(), array_values($block->getTiff()->getIfd(1)?->getTags() ?? []))]);
	}

	public function testAScrubCleansARecordSetThatCannotBeWrittenAsItIs()
	{
		// A set is laid out before a JPEG is scrubbed, so that the scrub cleans what is
		// written.  One read unconverted, with text put beside it that its character set
		// cannot be shown to hold, cannot be: that refused the scrub, which is what takes
		// the text that stands in the way.
		$dataset = static fn (int $record, int $tag, string $value): string => "\x1C" . chr($record) . chr($tag) . pack('n', strlen($value)) . $value;
		$block = $dataset(1, 90, "\x1B.B") . $dataset(2, 0, "\0\4") . $dataset(2, 80, "SECRET-J\xE1n") . $dataset(2, 90, 'SECRET-Praha');
		$resource = "Photoshop 3.0\0" . '8BIM' . pack('nnN', TPhotoshopResource::IptcNaa, 0, strlen($block)) . $block . (strlen($block) & 1 ? "\0" : '');
		$jpeg = $this->jpeg();
		$given = [
			'a set of the older form' => [$jpeg, true],
			'a Photoshop block' => [substr($jpeg, 0, 2) . "\xFF\xED" . pack('n', strlen($resource) + 2) . $resource . substr($jpeg, 2), false],
		];
		$seen = [];
		foreach ($given as $name => [$bytes, $set]) {
			foreach ([TPrivacyCategory::All, TPrivacyCategory::Description | TPrivacyCategory::Author, TPrivacyCategory::Location] as $types) {
				$file = TBytewiseJpeg::fromString($bytes);
				if ($set) {
					$file->setIPTC(TBytewiseIptc::parse($block));
				}
				$file->getIPTC()->add(TIPTCTags::CaptionAbstract, 'SECRET-日本');
				$removed = $file->clearPrivateData($types) > 0;
				$text = array_intersect_key($file->getIPTC()?->toArray() ?? [], array_flip([TIPTCTags::ByLine, TIPTCTags::City, TIPTCTags::CaptionAbstract]));
				try {
					$written = $file->toBinary();
					$seen[$name][] = [$removed, array_keys($text), substr_count($written, 'SECRET'), $file->clearPrivateData($types)];
				} catch (TIOException $e) {
					// What it still holds cannot be written, and is still there.
					$seen[$name][] = [$removed, array_keys($text), 'refused', $file->clearPrivateData($types)];
				}
			}
		}
		$cleaned = [[true, [], 0, 0], [true, [TIPTCTags::City], 1, 0], [true, [TIPTCTags::ByLine, TIPTCTags::CaptionAbstract], 'refused', 0]];
		self::assertSame(['a set of the older form' => $cleaned, 'a Photoshop block' => $cleaned], $seen);
	}

	public function testAKodakMetaBlockAndTheBytesNoFieldOwnsAreABlockToo()
	{
		$bytes = $this->tiffWithSecondPage([[270, 2, "SECRET-page\0"]], '') . 'SECRET-tail';
		$tiff = TTIFF::fromString($bytes);
		self::assertSame(['bytes no field owns'], array_keys($tiff->getEXIF()->getUnreadData()));
		self::assertSame([], $tiff->getEXIF()->toBlock()->getUnreadData());
		$meta = $tiff->getEXIF();
		$meta->setIsMeta(true);
		$file = TJPEG::fromString($this->jpeg());
		$file->setMeta($meta);
		$ids = array_map(static fn (TTIFFTag $tag): int => $tag->getId(), array_values(TJPEG::fromString($file->toBinary())->getMeta()->getIfd0()->getTags()));
		$file->clearPrivateData();
		self::assertSame([[315], 0], [$ids, TJPEG::fromString($file->toBinary())->clearPrivateData()]);
	}

	public function testACopyOfAFileThatHoldsNothingYetHoldsNothing()
	{
		$holds = [];
		foreach ([new TJPEG(), new TAVI(), new TWebP(), new TTIFF()] as $file) {
			$holds[] = (clone $file)->hasXMP();
		}
		self::assertSame([false, false, false, false], $holds);
	}

	public function testTheBytesOfAFileAreTheFileAsItNowIs()
	{
		// They were the bytes a file was read from, whatever had been done to it since: a
		// caller that scrubbed a file and stored its bytes stored what it had scrubbed.
		$seen = [];
		foreach ($this->filesOfEveryCarrier() as $name => [$class, $bytes]) {
			if (!is_subclass_of($class, TImageFile::class)) {
				continue;
			}
			$file = $class::fromString($bytes);
			$read = $file->getBytes() === $bytes;
			$file->clearPrivateData();
			$now = $file->getBytes();
			$lazy = $class::fromStreamLazy(TestIOHelper::dataResource($bytes));
			$seen[$name] = [$read, $now === $file->toBinary(), str_contains($now, 'SECRET'), $lazy->getBytes()];
		}
		self::assertSame(array_fill_keys(array_keys($seen), [true, true, false, '']), $seen);
	}

	public function testARecordSetInAPhotoshopBlockIsCountedOnce()
	{
		// The set lies in the block, and a scrub of the file counted it with the block and
		// then once more as the set the file answers with: the name, and the date and the
		// number of the envelope the set was given.
		$counts = [];
		$files = [TJPEG::fromString($this->jpeg()), TTIFF::fromImage($this->gdImage())];
		if (function_exists('gzcompress')) {
			$files[] = TPNG::fromString($this->png());
		}
		foreach ($files as $file) {
			$iptc = $this->iptc();
			$iptc[TIPTCTags::ByLine] = 'SECRET-iptc';
			$irb = new TPhotoshopIRB();
			$irb->setIPTC($iptc);
			$file->setPhotoshopIRB($irb);
			$read = $file::fromString($file->toBinary());
			$counts[$file::class] = [$read->clearPrivateData(TPrivacyCategory::Author), $read->clearPrivateData(TPrivacyCategory::Author), str_contains($read->toBinary(), 'SECRET')];
		}
		self::assertSame(array_fill_keys(array_keys($counts), [3, 0, false]), $counts);
	}

	public function testAScrubPutsNothingIntoARecordSetBuiltFromNothing()
	{
		// A set built from nothing is completed when it is written, with the date of today, a
		// number made of it and the name of this library.  In a JPEG with no Photoshop block
		// that was after the scrub, and the next one found three things to remove.
		$files = ['JPEG' => TJPEG::fromString($this->jpeg()), 'TIFF' => TTIFF::fromImage($this->gdImage())];
		$files['JPEG with a Photoshop block'] = TJPEG::fromString($this->jpeg());
		$files['JPEG with a Photoshop block']->setPhotoshopIRB(new TPhotoshopIRB());
		$files['JPEG with a set of the older form'] = TJPEG::fromString($this->jpeg());
		$files['JPEG with a set of the older form']->setIPTC($this->iptc());
		$files['JPEG with a set of the older form'] = TJPEG::fromString($files['JPEG with a set of the older form']->toBinary());
		if (function_exists('gzcompress')) {
			$files['PNG'] = TPNG::fromString($this->png());
		}
		$seen = [];
		foreach ($files as $name => $file) {
			$iptc = new TIPTC();
			$iptc[TIPTCTags::City] = 'SECRET-city';
			$file->setIPTC($iptc);
			$types = ~TPrivacyCategory::Description;   // GD writes a comment into a JPEG
			$first = $file->clearPrivateData($types);
			$again = $file->clearPrivateData($types);
			$read = $file::fromString($file->toBinary());
			$set = $read->getIPTC();
			$seen[$name] = [$first, $again, $set[TIPTCTags::DateSent] ?? null, $set[TIPTCTags::ServiceIdentifier] ?? null, $set[TIPTCTags::City] ?? null, $read->clearPrivateData($types)];
		}
		self::assertSame(array_fill_keys(array_keys($files), [4, 0, TIPTC::ScrubbedDate, TIPTC::ScrubbedServiceIdentifier, null, 0]), $seen);
	}

	private function gif(): string
	{
		ob_start();
		imagegif($this->gdImage());
		return (string) ob_get_clean();
	}

	public function testGifCarriersRoundTrip()
	{
		$profile = ICCProfileBuilder::sRgb();
		$gif = TGIF::fromString($this->gif());
		$gif->setICCProfile($profile);
		$gif->setXMP($this->xmp());
		$gif->addComment('a comment');
		$gif->setLoopCount(0);

		$bytes = $gif->toBinary();
		$round = TGIF::fromString($bytes);
		self::assertSame(bin2hex($profile), bin2hex((string) $round->getICCProfile()));
		self::assertSame('Container test', $round->getXMP()?->getLangAltValue(TXMP::NS_DC, 'title'));
		self::assertSame(['a comment'], $round->getComments());
		self::assertSame(0, $round->getLoopCount());
		self::assertSame([6, 4], [$round->getWidth(), $round->getHeight()]);
		self::assertSame(1, $round->getFrameCount());

		// The XMP packet comes back byte-identical: the magic trailer means no byte of it
		// was mistaken for a sub-block length.
		self::assertSame($this->xmp()->toPacketText(), $round->getXmpText());

		// And the file still decodes, so a reader that knows nothing of XMP walks past the
		// raw block correctly.
		self::assertInstanceOf(\GdImage::class, @imagecreatefromstring($bytes));

		// The metadata extensions sit before the first frame.
		$blocks = $round->getBlocks();
		$firstFrame = null;
		foreach ($blocks as $index => $block) {
			if ($block instanceof TGIFFrame) {
				$firstFrame = $index;
				break;
			}
		}
		self::assertNotNull($firstFrame);
		self::assertGreaterThan(0, $firstFrame, 'the extensions precede the frame');
	}

	public function testGifCarriersAreRemovable()
	{
		$gif = TGIF::fromString($this->gif());
		$gif->setICCProfile(ICCProfileBuilder::sRgb());
		$gif->setXMP($this->xmp());

		$gif->setICCProfile(null);
		$gif->setXMP(null);
		// Removing what is already absent is a no-op, not an error.
		$gif->setICCProfile(null);
		$gif->setXmpText(null);

		$round = TGIF::fromString($gif->toBinary());
		self::assertNull($round->getICCProfile());
		self::assertNull($round->getXmpText());
		self::assertNull($round->getXMP());
		self::assertFalse($round->hasICCProfile());
	}

	public function testGifReplacingACarrierKeepsItsPlace()
	{
		$gif = TGIF::fromString($this->gif());
		$gif->setXMP($this->xmp());
		$before = count($gif->getBlocks());
		$position = array_search(
			$gif->getApplicationExtension(TGIF::XmpIdentity),
			$gif->getBlocks(),
			true,
		);

		$replacement = TXMP::blank();
		$replacement->setProperty(TXMP::NS_DC, 'title', 'Replaced');
		$gif->setXMP($replacement);

		self::assertCount($before, $gif->getBlocks());
		self::assertSame($position, array_search($gif->getApplicationExtension(TGIF::XmpIdentity), $gif->getBlocks(), true));
		self::assertSame('Replaced', $gif->getXMP()?->getLangAltValue(TXMP::NS_DC, 'title'));
	}

	public function testGifWithNoFramesStillCarriesItsMetadata()
	{
		// A metadata extension goes before the first frame; with no frame to precede, it
		// still has to land in the block list rather than being dropped.
		$bytes = TGIF::Signature89a . pack('vv', 4, 2) . chr(0) . "\x00\x00" . chr(TGIFBlockType::Trailer);
		$gif = TGIF::fromString($bytes);
		self::assertSame(0, $gif->getFrameCount());

		$gif->setXMP($this->xmp());
		$gif->setICCProfile(ICCProfileBuilder::sRgb());
		self::assertCount(2, $gif->getBlocks());

		$round = TGIF::fromString($gif->toBinary());
		self::assertSame(0, $round->getFrameCount());
		self::assertSame('Container test', $round->getXMP()?->getLangAltValue(TXMP::NS_DC, 'title'));
		self::assertSame(bin2hex(ICCProfileBuilder::sRgb()), bin2hex((string) $round->getICCProfile()));
	}

	public function testGifRefusesIptcRatherThanDroppingIt()
	{
		$gif = TGIF::fromString($this->gif());
		self::assertNull($gif->getIPTC());
		self::assertFalse($gif->hasIPTC());
		$gif->setIPTC(null);

		self::expectException(TIOException::class);
		$gif->setIPTC($this->iptc());
	}

	public function testGifRasterRoundTripKeepsExtensions()
	{
		$profile = ICCProfileBuilder::sRgb();
		$gif = TGIF::fromString($this->gif());
		$gif->setICCProfile($profile);
		$gif->setXMP($this->xmp());
		$gif->addComment('kept');
		$gif->setLoopCount(3);

		$image = $gif->getImage();
		self::assertTrue(TImageGraphics::isImage($image));

		$gif->setImage(TImageGraphics::resampled($image, 12, 8));
		$round = TGIF::fromString($gif->toBinary());

		self::assertSame([12, 8], [$round->getWidth(), $round->getHeight()]);
		self::assertSame(1, $round->getFrameCount());
		self::assertSame(bin2hex($profile), bin2hex((string) $round->getICCProfile()));
		self::assertNotNull($round->getXMP());
		self::assertSame(['kept'], $round->getComments());
		self::assertSame(3, $round->getLoopCount());
		self::assertInstanceOf(\GdImage::class, @imagecreatefromstring($round->toBinary()));
	}

	public function testGifSetImageCollapsesAnimationToOneFrame()
	{
		$gif = TGIF::fromString($this->gif());
		$second = new TGIFFrame();
		$second->setWidth(6);
		$second->setHeight(4);
		$second->setMinCodeSize(TGIFFrame::minCodeSizeFor((string) $gif->getGlobalColorTable()));
		$second->setPixels(str_repeat("\x00", 24));
		$gif->addFrame($second);
		self::assertSame(2, $gif->getFrameCount());

		$gif->setImage($gif->getImage());
		self::assertSame(1, $gif->getFrameCount());
	}

	public function testGifReadsAnXmpBlockWrittenInOrdinarySubBlocks()
	{
		// A writer that framed the packet normally (no magic trailer) still reads, through
		// the ordinary sub-block path.
		$gif = TGIF::fromString($this->gif());
		$packet = $this->xmp()->toPacketText();
		$gif->addExtension(TGIFExtension::application(TGIF::XmpIdentity, $packet));

		$round = TGIF::fromString($gif->toBinary());
		self::assertSame($packet, $round->getXmpText());
		self::assertFalse($round->getApplicationExtension(TGIF::XmpIdentity)?->getIsRaw());
	}

	public function testGifACarrierExtensionWithNoPayloadReadsAsAbsent()
	{
		// The identity block with nothing after it: the extension is in the file, the
		// carrier is not.  An empty packet or profile must read as absent rather than as
		// a zero-byte value a caller would then try to parse or embed.
		$gif = TGIF::fromString($this->gif());
		$gif->addExtension(TGIFExtension::application(TGIF::ICCIdentity, ''));
		$gif->addExtension(TGIFExtension::rawApplication(TGIF::XmpIdentity, ''));

		// Both before and after a compose-and-reparse cycle, which keeps the two blocks.
		foreach (['authored' => $gif, 'reparsed' => TGIF::fromString($gif->toBinary())] as $state => $subject) {
			self::assertNotNull($subject->getApplicationExtension(TGIF::ICCIdentity), $state);
			self::assertSame('', $subject->getApplicationExtension(TGIF::ICCIdentity)?->getApplicationData(), $state);
			self::assertSame('', $subject->getApplicationExtension(TGIF::XmpIdentity)?->getApplicationData(), $state);

			self::assertNull($subject->getICCProfile(), $state);
			self::assertFalse($subject->hasICCProfile(), $state);
			self::assertNull($subject->getXmpText(), $state);
			self::assertNull($subject->getXMP(), $state);
		}
	}

	public function testGifHeaderAccessors()
	{
		$gif = TGIF::fromString($this->gif());

		$gif->setColorResolution(5);
		self::assertSame(5, $gif->getColorResolution());
		$gif->setColorResolution(7);
		self::assertSame(7, $gif->getColorResolution());

		self::assertFalse($gif->getGlobalSorted());
		$gif->setGlobalSorted(true);
		self::assertTrue($gif->getGlobalSorted());

		$gif->setBackgroundIndex(0xFF);
		self::assertSame(0xFF, $gif->getBackgroundIndex());
		$gif->setAspectRatio(0x42);
		self::assertSame(0x42, $gif->getAspectRatio());

		// Every field survives a compose and reparse.
		$round = TGIF::fromString($gif->toBinary());
		self::assertSame(7, $round->getColorResolution());
		self::assertTrue($round->getGlobalSorted());
		self::assertSame(0xFF, $round->getBackgroundIndex());
		self::assertSame(0x42, $round->getAspectRatio());
	}

	public function testGifBlockListAndExtensionAccessors()
	{
		$gif = TGIF::fromString($this->gif());
		$blocks = $gif->getBlocks();
		$gif->setBlocks(array_values($blocks));
		self::assertCount(count($blocks), $gif->getBlocks());

		$extension = TGIFExtension::comment('text');
		self::assertSame(TGIFBlockType::CommentLabel, $extension->getLabel());
		$extension->setLabel(TGIFBlockType::PlainTextLabel);
		self::assertSame(TGIFBlockType::PlainTextLabel, $extension->getLabel());
		self::assertFalse($extension->getIsRaw());
		$extension->setIsRaw(true);
		self::assertTrue($extension->getIsRaw());

		// A frame exposes its sort flag and the sub-block framing of its pixel data.
		$frame = $gif->getFrame(0);
		self::assertNotNull($frame);
		self::assertIsBool($frame->getSorted());
		self::assertNotEmpty($frame->getDataSubBlocks());
	}

	//
	// ─── TIFF ────────────────────────────────────────────────────────────────
	//

	public function testTiffXmpAndIrbFacades()
	{
		$tiff = TTIFF::fromImage($this->gdImage());
		self::assertNull($tiff->getXMP());
		self::assertNull($tiff->getXmpText());

		$tiff->setXMP($this->xmp());
		$irb = new TPhotoshopIRB();
		$irb->setIPTC($this->iptc('In the IRB'));
		$tiff->setPhotoshopIRB($irb);

		$round = TTIFF::fromString($tiff->toBinary());
		self::assertSame('Container test', $round->getXMP()?->getLangAltValue(TXMP::NS_DC, 'title'));
		self::assertNotNull($round->getXmpText());
		self::assertSame('In the IRB', $round->getPhotoshopIRB()?->getIPTC()[TIPTCTags::ObjectName]);

		// And both are removable.
		$round->setXMP(null);
		$round->setPhotoshopIRB(null);
		$bare = TTIFF::fromString($round->toBinary());
		self::assertNull($bare->getXMP());
		self::assertNull($bare->getPhotoshopIRB());
	}

	public function testTiffXmpOnAnEmptyContainer()
	{
		// Setting null on a TIFF with no EXIF must not conjure one.
		$tiff = new TTIFF();
		$tiff->setXmpText(null);
		$tiff->setPhotoshopIRB(null);
		self::assertNull($tiff->getXmpText());
		self::assertNull($tiff->getPhotoshopIRB());

		$tiff->setXmpText('<x:xmpmeta xmlns:x="adobe:ns:meta/"></x:xmpmeta>');
		self::assertNotNull($tiff->getXmpText());

		// An image-resource block with no resources composes to nothing, so it reads back
		// as absent; one carrying a resource survives.
		$fresh = new TTIFF();
		$fresh->setPhotoshopIRB(new TPhotoshopIRB());
		self::assertNull($fresh->getPhotoshopIRB());

		$irb = new TPhotoshopIRB();
		$irb->setIPTC($this->iptc('Present'));
		$fresh->setPhotoshopIRB($irb);
		self::assertSame('Present', $fresh->getPhotoshopIRB()?->getIPTC()[TIPTCTags::ObjectName]);
	}

	//
	// ─── AVI ─────────────────────────────────────────────────────────────────
	//

	public function testAviCarriersRoundTrip()
	{
		$avi = TAVI::fromString(ContainerFixtures::avi());
		self::assertNull($avi->getXMP());
		self::assertFalse($avi->hasXMP());

		$avi->setXMP($this->xmp());
		$round = TAVI::fromString($avi->toBinary());
		self::assertTrue($round->hasXMP());
		self::assertSame('Container test', $round->getXMP()?->getLangAltValue(TXMP::NS_DC, 'title'));

		$round->setXMP(null);
		self::assertNull(TAVI::fromString($round->toBinary())->getXMP());
	}

	//
	// ─── Exif WAVE ───────────────────────────────────────────────────────────
	//

	public function testWaveCarriersRoundTrip()
	{
		// The packet goes in the `_PMX` chunk, after the sound where the file had none and in
		// place of the one it had where it had one; the sound stays as it was.
		$wave = TEXIFAudio::fromString(ContainerFixtures::wave());
		self::assertNull($wave->getXmpText());
		self::assertFalse($wave->hasXMP());
		$wave->setXmpText(null);
		self::assertSame(ContainerFixtures::wave(), $wave->toBinary(), 'removing a packet the file lacks changes nothing');

		$wave->setXMP($this->xmp());
		$round = TEXIFAudio::fromString($wave->toBinary());
		self::assertTrue($round->hasXMP());
		self::assertSame('Container test', $round->getXMP()?->getLangAltValue(TXMP::NS_DC, 'title'));
		self::assertSame(['fmt ', 'data', '_PMX'], array_map(static fn ($chunk): string => $chunk->getType(), $round->getRiff()->getChunks()));

		$round->setXmpText('<x:xmpmeta xmlns:x="adobe:ns:meta/"/>');
		self::assertSame(['fmt ', 'data', '_PMX'], array_map(static fn ($chunk): string => $chunk->getType(), $round->getRiff()->getChunks()), 'replaced where it lies');
		self::assertNull($round->getXMP(), 'text that is no packet reads as none');
		$round->setXMP(null);
		self::assertSame(ContainerFixtures::wave(), $round->toBinary());
	}

	//
	// ─── ISO BMFF ────────────────────────────────────────────────────────────
	//

	public function testBmffCarriersRoundTrip()
	{
		$profile = ICCProfileBuilder::sRgb();
		$bmff = TBMFF::fromString(ContainerFixtures::heif());
		self::assertNull($bmff->getEXIF());
		self::assertNull($bmff->getICCProfile());

		$bmff->setEXIF($this->exif());
		$bmff->setXMP($this->xmp());
		$bmff->setICCProfile($profile);

		$round = TBMFF::fromString($bmff->toBinary());
		self::assertSame('A. Photographer', $round->getEXIF()?->getValueByName('Artist'));
		self::assertSame('Container test', $round->getXMP()?->getLangAltValue(TXMP::NS_DC, 'title'));
		self::assertSame(bin2hex($profile), bin2hex((string) $round->getICCProfile()));
		self::assertSame([true, true, true], [$round->hasEXIF(), $round->hasXMP(), $round->hasICCProfile()]);
	}

	public function testBmffCarriersAreRemovable()
	{
		$bmff = TBMFF::fromString(ContainerFixtures::heif());
		$bmff->setEXIF($this->exif());
		$bmff->setICCProfile(ICCProfileBuilder::sRgb());
		$bmff = TBMFF::fromString($bmff->toBinary());

		$bmff->setICCProfile(null);
		$round = TBMFF::fromString($bmff->toBinary());
		self::assertNull($round->getICCProfile());
		self::assertSame('A. Photographer', $round->getEXIF()?->getValueByName('Artist'));
	}

	//
	// ─── JPEG XL ─────────────────────────────────────────────────────────────
	//

	public function testJxlCarriersRoundTrip()
	{
		$jxl = TJXL::fromString(ContainerFixtures::jxl());
		self::assertSame([64, 48], [$jxl->getWidth(), $jxl->getHeight()]);

		$jxl->setEXIF($this->exif());
		$jxl->setXMP($this->xmp());

		$round = TJXL::fromString($jxl->toBinary());
		self::assertSame('A. Photographer', $round->getEXIF()?->getValueByName('Artist'));
		self::assertSame('Container test', $round->getXMP()?->getLangAltValue(TXMP::NS_DC, 'title'));
		self::assertSame([64, 48], [$round->getWidth(), $round->getHeight()]);
	}
}

/** A PNG whose compressed chunks may inflate to a kibibyte, to prove the ceiling cheaply. */
class TSmallInflatePNG extends TPNG
{
	public const MaxInflatedSize = 1024;
}

/**
 * A PNG on an installation without ext-zlib: the extension check is the seam the
 * compressed-chunk codec routes through, so overriding it stands in for its absence.
 */
class TNoZlibPNG extends TPNG
{
	protected function hasZlib(): bool
	{
		return false;
	}
}

/** An XMP packet that counts how often a packet's text is parsed. */
class TCountedXmp extends TXMP
{
	public static int $parsed = 0;

	public static function readDocument(string $xml, ?int $held = null): ?array
	{
		self::$parsed++;
		return parent::readDocument($xml, $held);
	}
}

/** A record set where nothing converts text: an installation without ext-iconv. */
class TBytewiseIptc extends TIPTC
{
	protected static function convertText(string $text, string $charset, bool $toUtf8): string
	{
		return $text;
	}
}

class TBytewiseIrb extends TPhotoshopIRB
{
	public const IptcClass = TBytewiseIptc::class;
}

class TBytewiseJpeg extends TJPEG
{
	public const IptcClass = TBytewiseIptc::class;
	public const IrbClass = TBytewiseIrb::class;
}

class TCountedXmpJpeg extends TJPEG
{
	public const XmpClass = TCountedXmp::class;
}

class TCountedXmpPng extends TPNG
{
	public const XmpClass = TCountedXmp::class;
}

class TCountedXmpWebp extends TWebP
{
	public const XmpClass = TCountedXmp::class;
}

class TCountedXmpGif extends TGIF
{
	public const XmpClass = TCountedXmp::class;
}

class TCountedXmpTiff extends TTIFF
{
	public const XmpClass = TCountedXmp::class;
}

class TCountedXmpAvi extends TAVI
{
	public const XmpClass = TCountedXmp::class;
}

class TCountedXmpBmff extends TBMFF
{
	public const XmpClass = TCountedXmp::class;
}

class TCountedXmpJxl extends TJXL
{
	public const XmpClass = TCountedXmp::class;
}
