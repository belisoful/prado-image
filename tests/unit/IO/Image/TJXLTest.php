<?php

use Prado\Exceptions\TInvalidDataTypeException;
use Prado\Exceptions\TInvalidDataValueException;
use Prado\Exceptions\TIOException;
use Prado\IO\Image\BMFF\TBMFFBox;
use Prado\IO\Image\Meta\JUMBF\TJUMBFBox;
use Prado\IO\Image\Meta\TEXIF;
use Prado\IO\Image\Meta\TIPTC;
use Prado\IO\Image\Meta\TXMP;
use Prado\IO\Image\TImageFile;
use Prado\IO\Image\TJXL;
use Prado\IO\Image\TPNG;
use Prado\IO\Image\TPrivacyCategory;
use Prado\IO\Image\TIFF\TTIFFDataType;

/**
 * A JPEG XL is read and written for the boxes ISO/IEC 18181-2 defines — `Exif`, `xml `,
 * and `jumb` — over the shared {@see TBMFFBox} grammar.  A bare codestream has no boxes at
 * all, so setting metadata on one promotes it to a container rather than failing.
 */
class TJXLTest extends PHPUnit\Framework\TestCase
{
	private function box(string $type, string $payload = ''): string
	{
		return pack('N', 8 + strlen($payload)) . $type . $payload;
	}

	/** The fixed prologue of a container: the signature box, then the file-type box. */
	private function prologue(): string
	{
		return TJXL::Signature . $this->box(TJXL::FileTypeBox, TJXL::Brand . pack('N', 0) . TJXL::Brand);
	}

	/** A container file: the prologue, any extra boxes, then the codestream. */
	private function container(string ...$extra): string
	{
		return $this->prologue() . implode('', $extra) . $this->box(TJXL::CodestreamBox, 'codestream bytes');
	}

	private function bare(): string
	{
		return TJXL::CodestreamSignature . 'a bare codestream';
	}

	/** The first bytes of a real `cjxl` 64x48 file, which state the dimensions. */
	private function realCodestream(): string
	{
		return (string) hex2bin('ff0acb060013880200f000b5');
	}

	/** One part of a split codestream, behind its four-byte index. */
	private function partial(int $index, string $data, bool $last = false): string
	{
		return $this->box(TJXL::PartialCodestreamBox, pack('N', $last ? ($index | TJXL::PartialCodestreamLastFlag) : $index) . $data);
	}

	private function exif(string $artist = 'A. Photographer'): TEXIF
	{
		$exif = new TEXIF();
		$exif->setSignature('');
		$exif->setValueByName('Artist', $artist);
		return $exif;
	}

	/** An Exif block that holds nothing a scrub removes. */
	private function clean(): TEXIF
	{
		$exif = new TEXIF();
		$exif->setSignature('');
		$exif->setValueByName('Orientation', 1);
		return $exif;
	}

	private function xmp(string $title = 'A JXL'): TXMP
	{
		$xmp = TXMP::blank();
		$xmp->setProperty(TXMP::NS_DC, 'title', $title);
		return $xmp;
	}

	//
	// ─── Detection and shapes ────────────────────────────────────────────────
	//

	public function testDetection(): void
	{
		self::assertTrue(TJXL::isJXL($this->container()));
		self::assertTrue(TJXL::isJXL($this->bare()));
		self::assertFalse(TJXL::isJXL("\xFF\xD8\xFF\xE0"));
		self::assertFalse(TJXL::isJXL('RIFF' . pack('V', 4) . 'WEBP'));
		self::assertInstanceOf(TJXL::class, TImageFile::fromString($this->container()));
		self::assertInstanceOf(TJXL::class, TImageFile::fromString($this->bare()));
		self::assertSame('JXL', TJXL::fromString($this->bare())->getFormat());
	}

	public function testTheTwoShapesAreDistinguished(): void
	{
		$bare = TJXL::fromString($this->bare());
		self::assertTrue($bare->getIsBareCodestream());
		self::assertSame([], $bare->getBoxes());

		$container = TJXL::fromString($this->container());
		self::assertFalse($container->getIsBareCodestream());
		self::assertSame(
			[TJXL::SignatureBoxType, TJXL::FileTypeBox, TJXL::CodestreamBox],
			array_map(fn ($b) => $b->getType(), $container->getBoxes()),
		);
		self::assertSame(TJXL::SignatureBoxContent, $container->getBox(TJXL::SignatureBoxType)?->getPayload());
		self::assertNull($container->getBox(TJXL::LevelBox));
	}

	public function testSomethingThatIsNeitherShapeIsRefused(): void
	{
		$this->expectException(TIOException::class);
		TJXL::fromString("\x00\x00\x00\x0Cnope" . "\x0D\x0A\x87\x0A");
	}

	public function testUntouchedFilesRewriteByteForByte(): void
	{
		foreach ([$this->bare(), $this->container(), $this->container($this->box(TJXL::XmlBox, '<x:xmpmeta/>'))] as $bytes) {
			self::assertSame($bytes, TJXL::fromString($bytes)->toBinary());
		}
	}

	public function testTrailingBytesSurviveARewrite(): void
	{
		$bytes = $this->container() . 'tail';   // four bytes cannot be a box header
		self::assertSame($bytes, TJXL::fromString($bytes)->toBinary());
	}

	//
	// ─── The codestream and its dimensions ───────────────────────────────────
	//

	public function testABareCodestreamIsItsOwnCodestream(): void
	{
		$jxl = TJXL::fromString($this->realCodestream());
		self::assertSame($this->realCodestream(), $jxl->getCodestream());
		self::assertSame(64, $jxl->getWidth());
		self::assertSame(48, $jxl->getHeight());
		self::assertSame(3, $jxl->getSizeHeader()?->getAspectRatio());
	}

	public function testAWholeCodestreamBoxGivesTheDimensions(): void
	{
		$bytes = $this->prologue() . $this->box(TJXL::CodestreamBox, $this->realCodestream());
		$jxl = TJXL::fromString($bytes);
		self::assertSame($this->realCodestream(), $jxl->getCodestream());
		self::assertSame(64, $jxl->getWidth());
		self::assertSame(48, $jxl->getHeight());
	}

	public function testASplitCodestreamIsJoinedInIndexOrder(): void
	{
		$whole = $this->realCodestream();
		$bytes = $this->prologue()
			. $this->partial(1, substr($whole, 6), true)      // deliberately out of order
			. $this->box(TJXL::JpegReconstructionBox, 'reconstruction data')
			. $this->partial(0, substr($whole, 0, 6));
		$jxl = TJXL::fromString($bytes);

		self::assertSame($whole, $jxl->getCodestream(), 'the parts are joined by index, not by position');
		self::assertSame(64, $jxl->getWidth());
		self::assertSame(48, $jxl->getHeight());
		self::assertSame($bytes, $jxl->toBinary());
	}

	public function testAFileWithNoCodestreamHasNoDimensions(): void
	{
		$jxl = TJXL::fromString($this->prologue());
		self::assertNull($jxl->getCodestream());
		self::assertNull($jxl->getSizeHeader());
		self::assertNull($jxl->getWidth());
		self::assertNull($jxl->getHeight());
	}

	public function testATooShortPartialBoxIsIgnored(): void
	{
		$bytes = $this->prologue() . $this->box(TJXL::PartialCodestreamBox, 'ab');
		self::assertNull(TJXL::fromString($bytes)->getCodestream());
	}

	public function testAnUnreadableCodestreamLeavesTheDimensionsUnknown(): void
	{
		$jxl = TJXL::fromString($this->prologue() . $this->box(TJXL::CodestreamBox, 'not a codestream'));
		self::assertSame('not a codestream', $jxl->getCodestream());
		self::assertNull($jxl->getSizeHeader());
		self::assertNull($jxl->getWidth());
	}

	public function testPromotingABareCodestreamKeepsTheDimensions(): void
	{
		$jxl = TJXL::fromString($this->realCodestream());
		$jxl->setXmpText('<x:xmpmeta/>');
		$round = TJXL::fromString($jxl->toBinary());
		self::assertSame(64, $round->getWidth());
		self::assertSame(48, $round->getHeight());
		self::assertSame($this->realCodestream(), $round->getCodestream());
	}

	//
	// ─── XMP ─────────────────────────────────────────────────────────────────
	//

	public function testXmpRoundTrips(): void
	{
		$jxl = TJXL::fromString($this->container());
		self::assertNull($jxl->getXMP());
		self::assertNull($jxl->getXmpText());
		self::assertFalse($jxl->hasXMP());

		$jxl->setXMP($this->xmp());
		$round = TJXL::fromString($jxl->toBinary());
		self::assertTrue($round->hasXMP());
		self::assertSame(['A JXL'], $round->getXMP()?->getProperty(TXMP::NS_DC, 'title'));

		$round->setXMP(null);
		self::assertNull(TJXL::fromString($round->toBinary())->getXmpText());
	}

	public function testUnparsableXmpReadsAsAbsent(): void
	{
		$jxl = TJXL::fromString($this->container($this->box(TJXL::XmlBox, 'not xmp at all')));
		self::assertSame('not xmp at all', $jxl->getXmpText());
		self::assertNull($jxl->getXMP());
	}

	//
	// ─── EXIF ────────────────────────────────────────────────────────────────
	//

	public function testExifRoundTrips(): void
	{
		$jxl = TJXL::fromString($this->container());
		self::assertNull($jxl->getEXIF());
		self::assertFalse($jxl->hasEXIF());

		$jxl->setEXIF($this->exif());
		$round = TJXL::fromString($jxl->toBinary());
		self::assertSame('A. Photographer', $round->getEXIF()?->getValueByName('Artist'));
		self::assertSame("\x00\x00\x00\x00", substr((string) $round->getBox(TJXL::ExifBox)?->getPayload(), 0, 4));

		$round->setEXIF(null);
		self::assertNull(TJXL::fromString($round->toBinary())->getEXIF());
	}

	public function testANonZeroTiffOffsetIsHonoured(): void
	{
		$tiff = $this->exif('Offset Photographer')->toBinary();
		$jxl = TJXL::fromString($this->container($this->box(TJXL::ExifBox, pack('N', 3) . 'pad' . $tiff)));
		self::assertSame('Offset Photographer', $jxl->getEXIF()?->getValueByName('Artist'));
	}

	public function testAnUnreadableExifBoxReadsAsAbsent(): void
	{
		self::assertNull(TJXL::fromString($this->container($this->box(TJXL::ExifBox, 'ab')))->getEXIF());
		self::assertNull(TJXL::fromString($this->container($this->box(TJXL::ExifBox, pack('N', 0))))->getEXIF());
		self::assertNull(TJXL::fromString($this->container($this->box(TJXL::ExifBox, pack('N', 0) . 'garbage')))->getEXIF());
	}

	//
	// ─── JUMBF ───────────────────────────────────────────────────────────────
	//

	public function testJumbfBoxesRoundTrip(): void
	{
		$jxl = TJXL::fromString($this->container());
		self::assertSame([], $jxl->getJumbfBoxes());

		$jxl->setJumbfBoxes([TJUMBFBox::xml('annotation', '<rdf:RDF/>'), TJUMBFBox::json('ld', '{"a":1}')]);
		$round = TJXL::fromString($jxl->toBinary());
		$boxes = $round->getJumbfBoxes();
		self::assertCount(2, $boxes);
		self::assertSame('annotation', $boxes[0]->getLabel());
		self::assertSame('<rdf:RDF/>', $boxes[0]->getContentData());
		self::assertSame('{"a":1}', $boxes[1]->getContentData());

		$round->setJumbfBoxes([]);
		self::assertSame([], TJXL::fromString($round->toBinary())->getJumbfBoxes());
	}

	public function testAJumbBoxIsAlwaysReadableAsASuperbox(): void
	{
		$jxl = TJXL::fromString($this->container($this->box(TJXL::JumbfBox, '')));
		self::assertCount(1, $jxl->getJumbfBoxes(), 'an empty superbox still parses');
		self::assertNull($jxl->getJumbfBoxes()[0]->getLabel());

		// Content that is not a whole child box is kept as the superbox's remainder.
		$jxl->setBoxes([$jxl->getBoxes()[0], new TBMFFBox(TJXL::JumbfBox, 'x')]);
		self::assertCount(1, $jxl->getJumbfBoxes());
		self::assertSame('x', $jxl->getJumbfBoxes()[0]->getRemainder());
	}

	//
	// ─── Carriers JXL does not have ──────────────────────────────────────────
	//

	public function testIptcIsRefusedRatherThanDropped(): void
	{
		$jxl = TJXL::fromString($this->container());
		self::assertNull($jxl->getIPTC());
		self::assertFalse($jxl->hasIPTC());
		$jxl->setIPTC(null);
		$this->expectException(TIOException::class);
		$jxl->setIPTC(new TIPTC());
	}

	public function testIccProfileIsRefusedRatherThanDropped(): void
	{
		$jxl = TJXL::fromString($this->container());
		self::assertNull($jxl->getICCProfile());
		self::assertFalse($jxl->hasICCProfile());
		$jxl->setICCProfile(null);
		$this->expectException(TIOException::class);
		$jxl->setICCProfile('a profile');
	}

	//
	// ─── Placement and promotion ─────────────────────────────────────────────
	//

	public function testNewBoxesArePlacedBeforeTheCodestream(): void
	{
		$jxl = TJXL::fromString($this->container());
		$jxl->setXmpText('<x:xmpmeta/>');
		$jxl->setEXIF($this->exif());   // each lands before the codestream, in the order written
		self::assertSame(
			[TJXL::SignatureBoxType, TJXL::FileTypeBox, TJXL::XmlBox, TJXL::ExifBox, TJXL::CodestreamBox],
			array_map(fn ($b) => $b->getType(), $jxl->getBoxes()),
		);
	}

	public function testAnExistingBoxIsRewrittenWhereItIs(): void
	{
		$jxl = TJXL::fromString($this->container($this->box(TJXL::XmlBox, 'old')));
		$jxl->setXmpText('a much longer packet');
		self::assertSame(
			[TJXL::SignatureBoxType, TJXL::FileTypeBox, TJXL::XmlBox, TJXL::CodestreamBox],
			array_map(fn ($b) => $b->getType(), $jxl->getBoxes()),
		);
		self::assertSame('a much longer packet', $jxl->getXmpText());
	}

	public function testWithoutACodestreamANewBoxIsAppended(): void
	{
		$jxl = TJXL::fromString($this->prologue());
		$jxl->setXmpText('<x:xmpmeta/>');
		self::assertSame(
			[TJXL::SignatureBoxType, TJXL::FileTypeBox, TJXL::XmlBox],
			array_map(fn ($b) => $b->getType(), $jxl->getBoxes()),
		);
	}

	public function testSettingMetadataPromotesABareCodestream(): void
	{
		$jxl = TJXL::fromString($this->bare());
		$jxl->setXMP($this->xmp('Promoted'));

		self::assertFalse($jxl->getIsBareCodestream());
		$bytes = $jxl->toBinary();
		self::assertStringStartsWith(TJXL::Signature, $bytes);

		$round = TJXL::fromString($bytes);
		self::assertSame(
			[TJXL::SignatureBoxType, TJXL::FileTypeBox, TJXL::XmlBox, TJXL::CodestreamBox],
			array_map(fn ($b) => $b->getType(), $round->getBoxes()),
		);
		self::assertSame(['Promoted'], $round->getXMP()?->getProperty(TXMP::NS_DC, 'title'));
		self::assertSame(
			$this->bare(),
			$round->getBox(TJXL::CodestreamBox)?->getPayload(),
			'the codestream is carried over verbatim',
		);
	}

	public function testPromotionAlsoHappensForJumbfAndIsIdempotent(): void
	{
		$jxl = TJXL::fromString($this->bare());
		$jxl->setJumbfBoxes([TJUMBFBox::xml('l', '<a/>')]);
		self::assertFalse($jxl->getIsBareCodestream());
		self::assertCount(1, $jxl->getJumbfBoxes());

		$jxl->setXmpText('<x:xmpmeta/>');   // already a container: nothing is re-promoted
		self::assertSame(
			[TJXL::SignatureBoxType, TJXL::FileTypeBox, TJXL::JumbfBox, TJXL::XmlBox, TJXL::CodestreamBox],
			array_map(fn ($b) => $b->getType(), $jxl->getBoxes()),
		);
	}

	public function testBoxesCanBeReplacedWholesale(): void
	{
		$jxl = TJXL::fromString($this->bare());
		$jxl->setBoxes([new TBMFFBox(TJXL::SignatureBoxType, TJXL::SignatureBoxContent)]);
		self::assertFalse($jxl->getIsBareCodestream());
		self::assertCount(1, $jxl->getBoxes());
	}

	public function testBoxesGivenToABareCodestreamAreTheWholeOfTheFile(): void
	{
		// The codestream the file was stayed in the object beside the boxes it was given:
		// the file was composed without it and streamed, and so saved, with it ahead of
		// the signature, which is no JPEG XL container to any reader.
		$written = [];
		foreach (['whole' => TJXL::fromString($this->bare()), 'lazy' => TJXL::fromStreamLazy(TestIOHelper::dataResource($this->bare()))] as $reader => $jxl) {
			$jxl->setBoxes(TJXL::fromString($this->container())->getBoxes());
			$target = TestIOHelper::dataResource('');
			$jxl->streamTo($target);
			rewind($target);
			$written[$reader] = [$jxl->getIsBareCodestream(), $jxl->toBinary(), stream_get_contents($target)];
		}
		$expected = [false, $this->container(), $this->container()];
		self::assertSame(['whole' => $expected, 'lazy' => $expected], $written);
	}

	public function testTheSizeIsThatOfTheCodestreamAmongTheBoxes(): void
	{
		$file = fn (string $codestream): string => $this->prologue() . $this->box(TJXL::CodestreamBox, $codestream);
		$jxl = TJXL::fromString($file($this->realCodestream()));
		self::assertSame([64, 48], [$jxl->getWidth(), $jxl->getHeight()]);

		// Another picture: eight pixels square, in the compact form.
		$jxl->setBoxes(TJXL::fromString($file(TJXL::CodestreamSignature . "\x41\0\0"))->getBoxes());
		self::assertSame([8, 8], [$jxl->getWidth(), $jxl->getHeight()]);
		// No picture, and one that states no size.
		$jxl->setBoxes(TJXL::fromString($this->prologue())->getBoxes());
		self::assertSame([null, null], [$jxl->getWidth(), $jxl->getHeight()]);
		$jxl = TJXL::fromString($this->realCodestream());
		$jxl->setBoxes(TJXL::fromString($this->container())->getBoxes());
		self::assertSame([null, null], [$jxl->getWidth(), $jxl->getHeight()]);

		// Boxes whose codestream can no longer be read are refused, and the file is as it was.
		$source = TestIOHelper::dataResource($file($this->realCodestream()));
		$boxes = TJXL::fromStreamLazy($source)->getBoxes();
		fclose($source);
		$jxl = TJXL::fromString($this->realCodestream());
		try {
			$jxl->setBoxes($boxes);
			self::fail('a codestream that cannot be read was taken');
		} catch (TIOException $e) {
			self::assertSame('imagefile_stream_failed', $e->getErrorCode());
		}
		self::assertTrue($jxl->getIsBareCodestream());
		self::assertSame($this->realCodestream(), $jxl->toBinary());
		self::assertSame([64, 48], [$jxl->getWidth(), $jxl->getHeight()]);
	}

	public function testRemovingWhatAFileDoesNotHoldLeavesItAsItIs(): void
	{
		// Asked to drop a carrier it did not have, a bare codestream was made a container.
		$drops = [
			'XMP' => static fn (TJXL $jxl) => $jxl->setXMP(null),
			'XMP text' => static fn (TJXL $jxl) => $jxl->setXmpText(null),
			'Exif' => static fn (TJXL $jxl) => $jxl->setEXIF(null),
			'JUMBF' => static fn (TJXL $jxl) => $jxl->setJumbfBoxes([]),
			'everything' => static fn (TJXL $jxl) => $jxl->clearPrivateData(),
		];
		$changed = [];
		foreach ($drops as $what => $drop) {
			foreach ([$this->bare(), $this->container()] as $bytes) {
				foreach ([TJXL::fromString($bytes), TJXL::fromStreamLazy(TestIOHelper::dataResource($bytes))] as $jxl) {
					$bare = $jxl->getIsBareCodestream();
					$drop($jxl);
					if ($jxl->toBinary() !== $bytes || $jxl->getIsBareCodestream() !== $bare) {
						$changed[] = $what;
					}
				}
			}
		}
		self::assertSame([], $changed);
	}

	public function testAMetadataBoxOfAFileMadeFromAJpegKeepsItsLengthOrTakesTheReconstructionWithIt(): void
	{
		// The reconstruction box rebuilds the JPEG's Exif and XMP segments from these boxes
		// at the lengths they had: a box written no longer is padded to that length, and
		// one that cannot be takes the reconstruction with it.  A box added where the JPEG
		// had none leaves it.
		$block = pack('N', 0) . $this->exif('SECRET-artist, who took the picture')->toBinary();
		$packet = $this->xmp('A title')->toPacketText();
		$jbrd = $this->box(TJXL::JpegReconstructionBox, 'reconstruction data');
		$bytes = $this->container($this->box(TJXL::ExifBox, $block), $this->box(TJXL::XmlBox, $packet), $jbrd);

		$jxl = TJXL::fromString($bytes);
		self::assertTrue($jxl->getHasJpegReconstruction());
		self::assertSame(1, $jxl->clearPrivateData(TPrivacyCategory::Author));
		$out = $jxl->toBinary();
		self::assertSame(strlen($bytes), strlen($out), 'each box keeps its length');
		self::assertStringNotContainsString('SECRET', $out);
		self::assertStringContainsString($jbrd, $out);
		$jxl = TJXL::fromString($out);
		self::assertNull($jxl->getEXIF()?->getValueByName('Artist'));
		$jxl->setXMP($this->xmp('Short'));
		self::assertSame(strlen($bytes), strlen($jxl->toBinary()), 'a packet padded with spaces');
		self::assertStringContainsString('>Short<', (string) TJXL::fromString($jxl->toBinary())->getXmpText());

		$longer = TJXL::fromString($bytes);
		$longer->setXMP($this->xmp(str_repeat('a much longer title ', 40)));
		self::assertFalse($longer->getHasJpegReconstruction());
		self::assertStringNotContainsString('reconstruction data', $longer->toBinary());

		$dropped = TJXL::fromString($bytes);
		$dropped->setEXIF(null);
		self::assertFalse($dropped->getHasJpegReconstruction(), 'a segment the JPEG had is gone');
		$kept = TJXL::fromString($bytes);
		$kept->setJumbfBoxes([]);
		self::assertTrue($kept->getHasJpegReconstruction(), 'a box the reconstruction does not read changes nothing of it');

		$added = TJXL::fromString($this->container($this->box(TJXL::XmlBox, $packet), $jbrd));
		$added->setEXIF($this->exif());
		self::assertTrue($added->getHasJpegReconstruction(), 'the JPEG had no Exif segment for it to describe');

		// Two copies leave no one length to keep, and a scrub of unknown blocks removes the second.
		$twice = TJXL::fromString($this->container($this->box(TJXL::ExifBox, $block), $this->box(TJXL::ExifBox, $block), $jbrd));
		$twice->setEXIF($this->exif());
		self::assertFalse($twice->getHasJpegReconstruction());
		$second = TJXL::fromString($this->container($this->box(TJXL::XmlBox, $packet), $this->box(TJXL::XmlBox, $packet), $jbrd));
		self::assertSame(1, $second->clearPrivateData(TPrivacyCategory::UnreadCarrier));
		self::assertFalse($second->getHasJpegReconstruction());

		// A copy after the first is cleaned where it lies, at the length it had.
		$copies = TJXL::fromString($this->container($this->box(TJXL::ExifBox, $block), $jbrd, $this->box(TJXL::ExifBox, $block)));
		self::assertSame(2, $copies->clearPrivateData(TPrivacyCategory::Author));
		self::assertStringNotContainsString('SECRET', $copies->toBinary());
		self::assertFalse($copies->getHasJpegReconstruction(), 'the first is written over two');
	}

	public function testACompressedReconstructionBoxGoesWithTheBoxItCannotFollow(): void
	{
		// Compressed, the reconstruction box is the box it stands for, and it goes the
		// same way; a compressed carrier that does not open leaves no length to keep.
		$block = pack('N', 0) . $this->exif('SECRET-artist')->toBinary();
		$jxl = TJXLWithStandInBrotli::fromString($this->container($this->box(TJXL::ExifBox, $block), $this->compressed(TJXL::JpegReconstructionBox, 'reconstruction data')));
		self::assertTrue($jxl->getHasJpegReconstruction());
		$jxl->setEXIF($this->exif(str_repeat('a much longer name ', 20)));
		self::assertFalse($jxl->getHasJpegReconstruction());
		self::assertStringNotContainsString(TJXL::BrotliBox, $jxl->toBinary());

		$unopened = TJXLWithoutBrotli::fromString($this->container($this->compressed(TJXL::ExifBox, $block), $this->box(TJXL::JpegReconstructionBox, 'reconstruction data')));
		$unopened->setEXIF($this->exif());
		self::assertFalse($unopened->getHasJpegReconstruction());
	}

	public function testAProfileTheCodestreamCarriesIsReportedAndKept(): void
	{
		// The profile is coded with the picture: no box holds it, and taking it out means
		// encoding the picture again, so it stays, and is named for as long as it does.
		$profiled = $this->prologue() . $this->box(TJXL::CodestreamBox, (string) hex2bin('ff0ac5f003c2') . 'coded picture');
		$jxl = TJXL::fromString($profiled);
		self::assertNull($jxl->getICCProfile());
		self::assertSame([TJXL::CodestreamProfile], array_keys($jxl->getUnreadData()));
		self::assertSame([], $jxl->getUnreadData(TPrivacyCategory::TrailingData | TPrivacyCategory::UnknownBlock));
		self::assertSame(0, $jxl->clearPrivateData());
		self::assertSame($profiled, $jxl->toBinary());
		self::assertSame([TJXL::CodestreamProfile], array_keys($jxl->getUnreadData()), 'still there, and still said to be');
		self::assertSame([], TJXL::fromString($this->prologue() . $this->box(TJXL::CodestreamBox, (string) hex2bin('ff0ac5f00309') . 'coded picture'))->getUnreadData());
	}

	//
	// ─── Brotli-compressed carriers ──────────────────────────────────────────
	//

	/** A `brob` box standing for a type, its payload in the stand-in codec's form. */
	private function compressed(string $type, string $payload): string
	{
		return $this->box(TJXL::BrotliBox, $type . bin2hex($payload) . ';');
	}

	public function testACompressedCarrierIsReportedRatherThanMistakenForAbsence(): void
	{
		$jxl = TJXL::fromString($this->container($this->box(TJXL::BrotliBox, TJXL::XmlBox . 'brotli bytes')));
		self::assertNull($jxl->getXmpText(), 'not a Brotli stream, with the extension or without');
		self::assertTrue($jxl->getHasBrotliCarrier(TJXL::XmlBox));
		self::assertFalse($jxl->getHasBrotliCarrier(TJXL::ExifBox));
		self::assertFalse(TJXL::fromString($this->container())->getHasBrotliCarrier(TJXL::XmlBox));
	}

	public function testACompressedBoxIsReadAsTheBoxItStandsFor(): void
	{
		$packet = $this->xmp('compressed title')->toPacketText();
		$jumbf = $this->box('jumd', str_repeat("\x11", 16) . "\x03label\0") . $this->box('json', '{"a":1}');
		$bytes = $this->container(
			$this->compressed(TJXL::XmlBox, $packet),
			$this->compressed(TJXL::ExifBox, pack('N', 0) . $this->exif('Compressed Artist')->toBinary()),
			$this->compressed(TJXL::JumbfBox, $jumbf),
			$this->box(TJXL::JumbfBox, $jumbf),
		);
		$jxl = TJXLWithStandInBrotli::fromString($bytes);

		self::assertSame($packet, $jxl->getXmpText());
		self::assertInstanceOf(TXMP::class, $jxl->getXMP());
		self::assertSame('Compressed Artist', $jxl->getEXIF()->getValueByName('Artist'));
		self::assertCount(2, $jxl->getJumbfBoxes());
		self::assertTrue($jxl->getHasBrotliCarrier(TJXL::XmlBox), 'it is still said to be compressed');
		self::assertSame([], $jxl->getUnreadData(), 'a box that was opened is not an unread one');
		self::assertTrue($jxl->getCanOpenBrotli());
		self::assertSame($bytes, $jxl->toBinary(), 'reading one changes nothing');

		// Without the extension the same file reads as holding nothing, and says why.
		$without = TJXLWithoutBrotli::fromString($bytes);
		self::assertNull($without->getXmpText());
		self::assertNull($without->getEXIF());
		self::assertCount(1, $without->getJumbfBoxes());
		self::assertTrue($without->getHasBrotliCarrier(TJXL::ExifBox));
		self::assertFalse($without->getCanOpenBrotli());
		$report = $without->getUnreadData();
		self::assertSame(['compressed boxes not opened'], array_keys($report));
		self::assertStringStartsWith('3 boxes, ', $report['compressed boxes not opened']);
		self::assertStringEndsWith(' bytes: ' . TJXL::BrotliNoExtension, $report['compressed boxes not opened']);
	}

	public function testACompressedBoxThatCannotBeOpenedReadsAsAbsent(): void
	{
		$limit = (string) ini_set('memory_limit', '-1');
		try {
			$packet = $this->xmp()->toPacketText();
			$whole = bin2hex($packet) . ';';
			$read = fn (string $stream, string $class = TJXLWithStandInBrotli::class): ?string
				=> $class::fromString($this->container($this->box(TJXL::BrotliBox, TJXL::XmlBox . $stream)))->getXmpText();

			// Why a box was not opened, as the report of unread data gives it.
			$why = function (string $stream, string $class = TJXLWithStandInBrotli::class): ?string {
				$report = $class::fromString($this->container($this->box(TJXL::BrotliBox, TJXL::XmlBox . $stream)))->getUnreadData();
				return isset($report['compressed boxes not opened']) ? explode(' bytes: ', $report['compressed boxes not opened'])[1] : null;
			};

			self::assertSame($packet, $read($whole), 'with no memory limit there is no budget to fall short of');
			self::assertNull($why($whole));
			self::assertNull($read('!' . $whole), 'a byte the decoder refuses');
			self::assertSame(TJXL::BrotliNotAStream, $why('!' . $whole));
			self::assertNull($read(substr($whole, 0, -1)), 'a stream that stops short');
			self::assertSame(TJXL::BrotliNotAStream, $why(substr($whole, 0, -1)));
			self::assertNull($read(''), 'no stream at all');
			self::assertSame(TJXL::BrotliNotAStream, $why(''));
			self::assertNull($read($whole, TJXLWithRefusingBrotli::class), 'a decoder that will not begin');
			self::assertSame(TJXL::BrotliNotAStream, $why($whole, TJXLWithRefusingBrotli::class));
			$short = TJXLWithStandInBrotli::fromString($this->container($this->box(TJXL::BrotliBox, 'xm')));
			self::assertNull($short->getXmpText(), 'a box too short to name a type');
			self::assertSame('1 box, 2 bytes: ' . TJXL::BrotliNotAStream, $short->getUnreadData()['compressed boxes not opened']);

			// The ceiling: what the stream would open to, and the stream itself.
			TPNG::setMaxInflatedSize(strlen($whole) - 1);
			self::assertNull($read($whole), 'longer than the ceiling, and not measured');
			self::assertSame(TJXL::BrotliOverCeiling, $why($whole));
			TPNG::setMaxInflatedSize(strlen($whole) + 100);
			self::assertSame($packet, $read($whole));
			self::assertNull($read('*' . $whole), 'one byte that releases more than the ceiling');
			self::assertSame(TJXL::BrotliOverCeiling, $why('*' . $whole));
			// Boxes not opened for different reasons are one kind, each reason said once.
			$mixed = TJXLWithStandInBrotli::fromString($this->container(
				$this->box(TJXL::BrotliBox, TJXL::XmlBox . '!'),
				$this->box(TJXL::BrotliBox, TJXL::JumbfBox . '!!'),
				$this->box(TJXL::BrotliBox, TJXL::ExifBox . '*' . $whole),
			));
			self::assertSame(
				'3 boxes, ' . (15 + strlen($whole) + 1) . ' bytes: ' . TJXL::BrotliNotAStream . '; ' . TJXL::BrotliOverCeiling,
				$mixed->getUnreadData()['compressed boxes not opened'],
			);
			self::assertTrue($mixed->getCanOpenBrotli(), 'boxes are opened here; these three could not be');
			TPNG::setMaxInflatedSize(0);
			self::assertNull($read(';'), 'no ceiling is not a ceiling of nothing');
			TPNG::setMaxInflatedSize(null);

			// The budget: a step can release sixteen megabytes whatever the ceiling.
			TImageFile::setMemoryBudget(2 * TJXL::BrotliBurst);
			self::assertSame($packet, $read($whole));
			TImageFile::setMemoryBudget(2 * TJXL::BrotliBurst - 1);
			self::assertNull($read($whole), 'a budget that could not hold what one byte may release');
			self::assertSame(TJXL::BrotliNoBudget, $why($whole));
			self::assertSame(TJXL::BrotliNoBudget, $why('!'), 'no box is so much as begun');
			self::assertFalse(TJXLWithStandInBrotli::fromString($this->container())->getCanOpenBrotli());

			// What a box opened to is read again when the ceiling it was opened within moves.
			$jxl = TJXLWithStandInBrotli::fromString($this->container($this->box(TJXL::BrotliBox, TJXL::XmlBox . $whole)));
			self::assertNull($jxl->getXmpText());
			TImageFile::setMemoryBudget(null);
			self::assertSame($packet, $jxl->getXmpText());
			TPNG::setMaxInflatedSize(16);
			self::assertNull($jxl->getXmpText());
			$jxl->getBoxes()[2]->setPayload(TJXL::XmlBox . bin2hex('1234') . ';');
			self::assertSame('1234', $jxl->getXmpText());
		} finally {
			TPNG::setMaxInflatedSize(null);
			TImageFile::setMemoryBudget(null);
			ini_set('memory_limit', $limit);
		}
	}

	public function testWritingACarrierReplacesItsCompressedStandIn(): void
	{
		$bytes = $this->container(
			$this->box(TJXL::BrotliBox, TJXL::XmlBox . 'brotli bytes'),
			$this->box(TJXL::BrotliBox, TJXL::ExifBox . 'brotli bytes'),
			$this->box(TJXL::XmlBox, 'a second packet'),
		);
		$jxl = TJXL::fromString($bytes);
		$jxl->setXmpText('<x:xmpmeta/>');

		self::assertFalse($jxl->getHasBrotliCarrier(TJXL::XmlBox), 'the stale compressed copy is gone');
		self::assertTrue($jxl->getHasBrotliCarrier(TJXL::ExifBox), 'and an unrelated one is left alone');
		self::assertSame('<x:xmpmeta/>', $jxl->getXmpText());
		self::assertSame(
			[TJXL::SignatureBoxType, TJXL::FileTypeBox, TJXL::XmlBox, TJXL::BrotliBox, TJXL::CodestreamBox],
			array_map(fn ($b) => $b->getType(), $jxl->getBoxes()),
			'the plain box stands where the compressed one stood',
		);

		$jxl->setJumbfBoxes([]);
		$jumbf = $this->box('jumd', str_repeat("\x11", 16) . "\x03label\0");
		$jxl = TJXLWithStandInBrotli::fromString($this->container($this->compressed(TJXL::JumbfBox, $jumbf), $this->box(TJXL::BrotliBox, TJXL::JumbfBox . '!')));
		self::assertCount(1, $jxl->getJumbfBoxes());
		$jxl->setJumbfBoxes([]);
		self::assertFalse($jxl->getHasBrotliCarrier(TJXL::JumbfBox), 'replacing the JUMBF boxes takes the compressed ones too');
		self::assertSame([], $jxl->getJumbfBoxes());
	}

	public function testCompressedBoxesAreOpenedWithinOneCeilingForAllOfThem(): void
	{
		// Twenty boxes, each a few bytes that open to the ceiling, were twenty times the
		// ceiling held, in a file of 572 bytes: every box was opened to find one of a type,
		// and what each opened to was kept.
		$block = fn (string $artist): string => pack('N', 0) . $this->exif($artist)->toBinary();
		$first = $this->compressed(TJXL::ExifBox, $block('first-artist..'));
		$second = $this->compressed(TJXL::ExifBox, $block('SECRET-second.'));
		$packet = $this->compressed(TJXL::XmlBox, $this->xmp()->toPacketText());
		$bytes = $this->container($first, $second, $packet);

		// Each is read as it is asked for, one after another and again.
		$file = TJXLWithStandInBrotli::fromString($bytes);
		self::assertStringContainsString('A JXL', (string) $file->getXmpText());
		self::assertSame('first-artist..', $file->getEXIF()->getValueByName('Artist'));
		self::assertNotNull($file->getXMP());
		self::assertSame([], $file->getUnreadData());
		self::assertSame(2, $file->clearPrivateData(TPrivacyCategory::Author));
		self::assertStringNotContainsString('SECRET', $file->toBinary());
		self::assertStringNotContainsString(bin2hex('SECRET'), $file->toBinary());

		// What one opens to is taken from what the next may: with room for the first and
		// little more, the second does not open, though alone it would.
		try {
			TPNG::setMaxInflatedSize(strlen($first) - 8 - 4 + 3);
			$alone = TJXLWithStandInBrotli::fromString($this->container($second));
			self::assertSame('SECRET-second.', $alone->getEXIF()->getValueByName('Artist'));
			$file = TJXLWithStandInBrotli::fromString($bytes);
			self::assertSame('first-artist..', $file->getEXIF()->getValueByName('Artist'));
			self::assertNull($file->getXMP());
			$report = $file->getUnreadData();
			self::assertSame(['compressed boxes not opened'], array_keys($report));
			self::assertStringStartsWith('2 boxes', $report['compressed boxes not opened']);
			self::assertStringEndsWith(TJXL::BrotliOverCeiling, $report['compressed boxes not opened']);
		} finally {
			TPNG::setMaxInflatedSize(null);
		}
	}

	public function testTheCompressedBoxesOfAFileAreMeasuredWithinOneBudget(): void
	{
		// Three thousand boxes of 39 bytes, each measured to the ceiling and then refused,
		// took a reading of the file half a minute: what a box was measured to was taken
		// from what the next might be only where the box opened.
		$packet = $this->xmp()->toPacketText();
		$good = $this->compressed(TJXL::XmlBox, $packet);
		$bomb = $this->box(TJXL::BrotliBox, 'vndr****;');
		try {
			TPNG::setMaxInflatedSize(strlen($good) + 100);
			self::assertSame($packet, TJXLWithStandInBrotli::fromString($this->container($good))->getXmpText(), 'alone, it opens');
			$file = TJXLWithStandInBrotli::fromString($this->container($bomb, $good, $good));
			self::assertNull($file->getXmpText(), 'what the first was measured to is spent, though it did not open');
			self::assertSame(
				['compressed boxes not opened' => '3 boxes, ' . (9 + 2 * (strlen($good) - 8)) . ' bytes: ' . TJXL::BrotliOverCeiling . '; ' . TJXL::BrotliOverBudget],
				$file->getUnreadData(),
			);
		} finally {
			TPNG::setMaxInflatedSize(null);
		}

		// And no more than a fixed number are measured, however little each of them holds.
		$padding = $this->compressed('free', "\0");
		$file = TJXLMeasuringTwoBoxes::fromString($this->container($padding, $padding, $good));
		self::assertNull($file->getXmpText());
		self::assertSame(['compressed boxes not opened' => '1 box, ' . (strlen($good) - 8) . ' bytes: ' . TJXL::BrotliOverBudget], $file->getUnreadData());
		self::assertSame(1, $file->clearPrivateData(TPrivacyCategory::UnreadCarrier));
		self::assertSame($this->container($padding, $padding), $file->toBinary());
	}

	public function testWhatACompressedBoxHoldsAfterItsStreamIsCutOff(): void
	{
		// A Brotli stream says where it ends and the extension reads no further, so a box
		// could hold anything after it: read by nothing, reported by nothing, and kept by
		// a scrub of everything.
		$xmp = new TXMP();
		$xmp->setProperty(TXMP::NS_TIFF, 'Orientation', '1');
		$packet = $xmp->toPacketText();
		$brob = fn (string $stream): string => $this->box(TJXL::BrotliBox, TJXL::XmlBox . $stream);
		$forms = [
			'a stream that ends with the last byte it gives anything for' => bin2hex($packet) . ';',
			'a stream that closes with bytes that give nothing' => bin2hex($packet) . '~~~|',
		];
		$faults = [];
		foreach ($forms as $what => $stream) {
			$bytes = $this->container($brob($stream . 'SECRET-after-the-stream'));
			$jxl = TJXLWithStandInBrotli::fromString($bytes);
			$report = $jxl->getUnreadData();
			$kept = $jxl->clearPrivateData(TPrivacyCategory::All & ~TPrivacyCategory::UnknownBlock);
			$unchanged = $jxl->toBinary() === $bytes;
			$faults[$what] = [
				$jxl->getXmpText() === $packet,
				$report,
				$kept,
				$unchanged,
				$jxl->clearPrivateData(),
				$jxl->toBinary() === $this->container($brob($stream)),
				$jxl->getXmpText() === $packet,
				$jxl->clearPrivateData(),
			];
		}
		$expected = [
			true,
			[TJXL::StreamTails => '1 run, 23 bytes: what a compressed box holds that is no part of the box it opens to'],
			0,
			true,
			1,
			true,   // the bytes are cut off the box where it lies, and the stream stays as it is
			true,
			0,
		];
		self::assertSame(array_fill_keys(array_keys($forms), $expected), $faults);

		// Zeros say nothing; and bytes that end no stream are no stream, whatever they gave.
		$stream = $forms['a stream that ends with the last byte it gives anything for'];
		self::assertSame([], TJXLWithStandInBrotli::fromString($this->container($brob($stream . "\0\0\0")))->getUnreadData());
		// One byte that holds no more than the two bits a stream may close with is the
		// stream's, or says as little; one that holds more is found.
		self::assertSame([], TJXLWithStandInBrotli::fromString($this->container($brob($stream . "\x03")))->getUnreadData());
		self::assertStringStartsWith('1 run, 1 bytes: ', TJXLWithStandInBrotli::fromString($this->container($brob($stream . 'X')))->getUnreadData()[TJXL::StreamTails]);
		$open = TJXLWithStandInBrotli::fromString($this->container($brob(bin2hex($packet) . '~~')));
		self::assertNull($open->getXmpText());
		self::assertStringEndsWith(': ' . TJXL::BrotliNotAStream, $open->getUnreadData()['compressed boxes not opened']);

		// The bytes after the stream of a box that goes for another reason go with it.
		$vendor = TJXLWithStandInBrotli::fromString($this->container($this->box(TJXL::BrotliBox, 'vndr' . $stream . 'SECRET-tail')));
		self::assertSame(['boxes of unknown purpose', TJXL::StreamTails], array_keys($vendor->getUnreadData()));
		self::assertSame(2, $vendor->clearPrivateData());
		self::assertSame($this->container(), $vendor->toBinary());
	}

	public function testTheBrotliExtensionEndsAStreamWhereItEnds(): void
	{
		if (!extension_loaded('brotli')) {
			self::markTestSkipped('The brotli extension is not loaded.');
		}
		$limit = (string) ini_set('memory_limit', '-1');
		try {
			$xmp = new TXMP();
			$xmp->setProperty(TXMP::NS_TIFF, 'Orientation', '1');
			$packet = $xmp->toPacketText();
			$brob = fn (string $rest): string => $this->box(TJXL::BrotliBox, TJXL::XmlBox . brotli_compress($packet) . $rest);
			$jxl = TJXL::fromString($this->container($brob('SECRET-after-the-stream')));
			self::assertSame($packet, $jxl->getXmpText());
			self::assertSame([TJXL::StreamTails], array_keys($jxl->getUnreadData()));
			self::assertStringStartsWith('1 run, 23 bytes: ', $jxl->getUnreadData()[TJXL::StreamTails]);
			self::assertSame(1, $jxl->clearPrivateData());
			self::assertSame($this->container($brob('')), $jxl->toBinary());
			self::assertSame($packet, TJXL::fromString($jxl->toBinary())->getXmpText());

			// Many boxes that each open to more than the ceiling: one is measured.
			$bomb = $this->box(TJXL::BrotliBox, 'vndr' . brotli_compress(str_repeat("\0", 1 << 20)));
			TPNG::setMaxInflatedSize(1 << 16);
			$many = TJXL::fromString($this->container(...array_fill(0, 200, $bomb)));
			self::assertStringEndsWith(' bytes: ' . TJXL::BrotliOverCeiling . '; ' . TJXL::BrotliOverBudget, $many->getUnreadData()['compressed boxes not opened']);
		} finally {
			TPNG::setMaxInflatedSize(null);
			ini_set('memory_limit', $limit);
		}
	}

	public function testACompressedCarrierIsCleanedByCategory(): void
	{
		$credited = function (string $creator): string {
			$xmp = new TXMP();
			$xmp->setProperty(TXMP::NS_DC, 'creator', $creator);
			$xmp->setProperty(TXMP::NS_TIFF, 'Orientation', '1');
			return $xmp->toPacketText();
		};
		$exif = fn (string $artist): string => pack('N', 0) . $this->exif($artist)->toBinary();
		$bytes = $this->container(
			$this->compressed(TJXL::ExifBox, $exif('SECRET-exif')),
			$this->compressed(TJXL::ExifBox, $exif('SECRET-exif2')),
			$this->compressed(TJXL::XmlBox, $credited('SECRET-xmp')),
			$this->box(TJXL::BrotliBox, TJXL::XmlBox . bin2hex('not a packet') . ';'),
			$this->compressed('vndr', 'a vendor box'),
			$this->compressed('free', str_repeat("\0", 7)),
		);
		$jxl = TJXLWithStandInBrotli::fromString($bytes);
		self::assertSame(['metadata boxes not read', 'boxes of unknown purpose'], array_keys($jxl->getUnreadData()));

		// A category the file holds nothing of costs it nothing, the compression included.
		self::assertSame(0, $jxl->clearPrivateData(TPrivacyCategory::Location));
		self::assertSame($bytes, $jxl->toBinary());

		self::assertSame(3, $jxl->clearPrivateData(TPrivacyCategory::Author));
		self::assertNull($jxl->getEXIF()->getValueByName('Artist'));
		self::assertNull($jxl->getXMP()->getProperty(TXMP::NS_DC, 'creator'));
		self::assertSame('1', $jxl->getXMP()->getProperty(TXMP::NS_TIFF, 'Orientation'));
		// A cleaned carrier is written as the plain box, the one of its kind the file is left
		// with; what was not touched stays as it was.
		self::assertSame(
			[TJXL::SignatureBoxType, TJXL::FileTypeBox, TJXL::ExifBox, TJXL::XmlBox, TJXL::BrotliBox, TJXL::BrotliBox, TJXL::CodestreamBox],
			array_map(fn ($b) => $b->getType(), $jxl->getBoxes()),
		);
		$out = $jxl->toBinary();
		foreach (['SECRET-exif', 'SECRET-exif2', 'SECRET-xmp'] as $secret) {
			self::assertStringNotContainsString(bin2hex($secret), $out);
			self::assertStringNotContainsString($secret, $out);
		}

		// A full scrub takes the box of no known purpose.
		self::assertSame(['boxes of unknown purpose'], array_keys($jxl->getUnreadData()));
		$jxl->clearPrivateData();
		self::assertSame([], $jxl->getUnreadData());
		self::assertSame(
			[TJXL::SignatureBoxType, TJXL::FileTypeBox, TJXL::ExifBox, TJXL::XmlBox, TJXL::BrotliBox, TJXL::CodestreamBox],
			array_map(fn ($b) => $b->getType(), $jxl->getBoxes()),
		);
		self::assertTrue($jxl->getHasBrotliCarrier('free'), 'compressed padding is still padding');
	}

	public function testTheBrotliExtensionOpensACompressedBoxWithinTheCeiling(): void
	{
		if (!extension_loaded('brotli')) {
			self::markTestSkipped('The brotli extension is not loaded.');
		}
		$limit = (string) ini_set('memory_limit', '-1');
		try {
			$packet = $this->xmp('a real Brotli stream')->toPacketText();
			$brob = fn (string $type, string $payload): string => $this->box(TJXL::BrotliBox, $type . brotli_compress($payload));
			$bytes = $this->container($brob(TJXL::XmlBox, $packet), $brob(TJXL::ExifBox, pack('N', 0) . $this->exif('Real Artist')->toBinary()));
			$jxl = TJXL::fromString($bytes);
			self::assertSame($packet, $jxl->getXmpText());
			self::assertSame('Real Artist', $jxl->getEXIF()->getValueByName('Artist'));
			self::assertSame($bytes, $jxl->toBinary());
			self::assertSame(1, $jxl->clearPrivateData(TPrivacyCategory::Author));
			self::assertNull($jxl->getEXIF()->getValueByName('Artist'));
			self::assertSame($packet, $jxl->getXmpText());

			// A stream cut short is refused whole, where reading it in pieces gave its first part.
			$cut = TJXL::fromString($this->container($this->box(TJXL::BrotliBox, TJXL::XmlBox . substr(brotli_compress($packet), 0, -4))));
			self::assertTrue($cut->getCanOpenBrotli());
			self::assertNull($cut->getXmpText());
			self::assertStringEndsWith(': ' . TJXL::BrotliNotAStream, $cut->getUnreadData()['compressed boxes not opened']);

			// A megabyte of zeros is some twenty bytes, and is not opened past the ceiling.
			$bomb = brotli_compress(str_repeat("\0", 1 << 20));
			self::assertLessThan(100, strlen($bomb));
			TPNG::setMaxInflatedSize(1 << 16);
			$before = memory_get_peak_usage();
			$hostile = TJXL::fromString($this->container($this->box(TJXL::BrotliBox, TJXL::XmlBox . $bomb)));
			self::assertNull($hostile->getXmpText());
			self::assertLessThan(1 << 20, memory_get_peak_usage() - $before, 'the megabyte was never held');
			self::assertSame('1 box, ' . (4 + strlen($bomb)) . ' bytes: ' . TJXL::BrotliOverCeiling, $hostile->getUnreadData()['compressed boxes not opened']);
			TPNG::setMaxInflatedSize(1 << 21);
			self::assertSame(1 << 20, strlen((string) TJXL::fromString($this->container($this->box(TJXL::BrotliBox, TJXL::XmlBox . $bomb)))->getXmpText()));
		} finally {
			TPNG::setMaxInflatedSize(null);
			ini_set('memory_limit', $limit);
		}
	}

	//
	// ─── Privacy and streaming ───────────────────────────────────────────────
	//

	public function testScrubbingReachesTheCarriers(): void
	{
		$jxl = TJXL::fromString($this->container());
		$jxl->setEXIF($this->exif());
		$xmp = TXMP::blank();
		$xmp->setProperty(TXMP::NS_DC, 'creator', 'A Director');
		$jxl->setXMP($xmp);

		self::assertGreaterThan(0, $jxl->clearPrivateData());
		self::assertNull($jxl->getEXIF()?->getValueByName('Artist'));
		self::assertNull($jxl->getXMP()?->getProperty(TXMP::NS_DC, 'creator'));
		self::assertSame('codestream bytes', $jxl->getBox(TJXL::CodestreamBox)?->getPayload(), 'the picture is untouched');
	}

	public function testStreamingOut(): void
	{
		$bytes = $this->container($this->box(TJXL::XmlBox, '<x:xmpmeta/>'));
		$target = fopen('php://temp', 'r+b');
		$written = TJXL::fromString($bytes)->streamTo($target);
		rewind($target);
		self::assertSame($bytes, (string) stream_get_contents($target));
		self::assertSame(strlen($bytes), $written);
		fclose($target);
	}

	//
	// ─── What a scrub sorts, and what a file can put in its way ──────────────
	//

	public function testTheBoxesAreJudgedOnceHoweverManyThereAre(): void
	{
		// Which compressed boxes open is found for all of them together.  Found again for
		// each box that was asked about, a file of ten thousand twelve-byte boxes was gone
		// through ten thousand times by the reading of its Exif block alone.
		$bytes = $this->container(...array_fill(0, 400, $this->box(TJXL::BrotliBox, TJXL::ExifBox)));
		$jxl = TJXLCountingJudgements::fromString($bytes);
		TJXLCountingJudgements::$judgements = 0;
		self::assertNull($jxl->getEXIF());
		self::assertNull($jxl->getXmpText());
		self::assertSame('400 boxes, 1600 bytes: ' . TJXL::BrotliNotAStream, $jxl->getUnreadData()['compressed boxes not opened']);
		self::assertSame(1, $jxl->clearPrivateData(TPrivacyCategory::UnreadCarrier));
		self::assertLessThan(40, TJXLCountingJudgements::$judgements, 'no call asks once for each box');
		self::assertSame($this->container(), $jxl->toBinary());

		// A codestream split into as many parts is read by their index, each looked up and not searched for.
		$parts = [];
		for ($i = 0; $i < 400; $i++) {
			$parts[] = $this->partial($i, $i === 0 ? $this->realCodestream() : 'x', $i === 399);
		}
		$split = TJXL::fromString($this->prologue() . implode('', $parts));
		self::assertSame($this->realCodestream() . str_repeat('x', 399), $split->getCodestream());
		self::assertSame([], $split->getUnreadData());
	}

	public function testTheCompressedBoxesAreMeasuredOnceForAScrub(): void
	{
		// Each copy a scrub wrote changed the boxes, and the ones left were all measured
		// again: a file of 14 MB took over half a minute.  What was found of a box is kept
		// until the scrub ends.
		$exif = fn (string $artist): string => $this->compressed(TJXL::ExifBox, pack('N', 0) . $this->exif($artist)->toBinary());
		$copies = array_map(static fn (int $n): string => $exif("SECRET-$n"), range(1, 9));
		$long = $this->compressed('free', str_repeat("\0", 600));
		$bytes = $this->container(...[...$copies, $long, $long]);
		$jxl = TJXLCountingMeasurements::fromString($bytes);
		TJXLCountingMeasurements::$measured = 0;
		self::assertSame(9, $jxl->clearPrivateData(TPrivacyCategory::Author));
		self::assertSame(11, TJXLCountingMeasurements::$measured, 'each box once');
		self::assertStringNotContainsString('SECRET', $jxl->toBinary());
		self::assertStringNotContainsString(bin2hex('SECRET'), $jxl->toBinary());

		// What a report finds serves the scrub after it, where nothing has changed.
		$jxl = TJXLCountingMeasurements::fromString($bytes);
		TJXLCountingMeasurements::$measured = 0;
		$jxl->getUnreadData();
		$jxl->clearPrivateData();
		self::assertSame(11, TJXLCountingMeasurements::$measured);
	}

	public function testWhatOpensDoesNotChangeInTheCourseOfAScrub(): void
	{
		// The boxes of a file share one ceiling.  What the boxes a scrub has written spent
		// of it stays spent for as long as the file is as the scrub left it, so the same
		// scrub called again finds what the first did.  The file read again is another.
		$exif = fn (string $artist): string => $this->compressed(TJXL::ExifBox, pack('N', 0) . $this->exif($artist)->toBinary());
		[$first, $second] = [$exif('SECRET-1'), $exif('SECRET-2')];
		$packet = $this->xmp();
		$packet->setProperty(TXMP::NS_DC, 'creator', ['SECRET-xmp']);
		$packet = $this->compressed(TJXL::XmlBox, $packet->toPacketText());
		try {
			TPNG::setMaxInflatedSize(max(strlen($first) + strlen($second), strlen($packet)));
			$jxl = TJXLCountingMeasurements::fromString($this->container($first, $second, $packet));
			TJXLCountingMeasurements::$measured = 0;
			self::assertNull($jxl->getXMP());
			$said = ['compressed boxes not opened' => '1 box, ' . (strlen($packet) - 8) . ' bytes: ' . TJXL::BrotliOverCeiling];
			self::assertSame($said, $jxl->getUnreadData());
			self::assertSame(2, $jxl->clearPrivateData(TPrivacyCategory::Author));
			self::assertNull($jxl->getXMP());
			self::assertSame($said, $jxl->getUnreadData());
			self::assertSame(0, $jxl->clearPrivateData(TPrivacyCategory::Author));
			self::assertSame(3, TJXLCountingMeasurements::$measured, 'each box once');
			$again = TJXLWithStandInBrotli::fromString($jxl->toBinary());
			self::assertSame([], $again->getUnreadData());
			self::assertSame(1, $again->clearPrivateData(TPrivacyCategory::Author));
			self::assertDoesNotMatchRegularExpression('/SECRET|' . bin2hex('SECRET') . '/', $again->toBinary());

			$jxl = TJXLCountingMeasurements::fromString($this->container($first, $second, $packet));
			self::assertNull($jxl->pass(static function () use ($jxl): ?TXMP {
				$jxl->setEXIF(null);
				return $jxl->getXMP();
			}), 'in the course of it nothing more opens');
			self::assertNull($jxl->getXMP(), 'nor after it');
			$jxl->setBoxes([...$jxl->getBoxes(), new TBMFFBox(TJXL::BrotliBox, 'free')]);
			self::assertNotNull($jxl->getXMP(), 'until the compressed boxes are changed');

			// What went before a scrub began is not counted in it.
			$jxl = TJXLWithStandInBrotli::fromString($this->container($first, $second, $packet));
			self::assertNull($jxl->getXMP());
			$jxl->setEXIF(null);
			self::assertSame([], $jxl->getUnreadData());
			self::assertSame(2, $jxl->clearPrivateData());
		} finally {
			TPNG::setMaxInflatedSize(null);
		}

		// A box whose bytes after its stream were cut off is the box it was, though the
		// ceiling has no room to measure it again.
		$tailed = $this->box(TJXL::BrotliBox, TJXL::ExifBox . substr($first, 12) . 'SECRET-tail');
		try {
			TPNG::setMaxInflatedSize(strlen($first));
			$jxl = TJXLCountingMeasurements::fromString($this->container($tailed));
			TJXLCountingMeasurements::$measured = 0;
			self::assertSame(2, $jxl->clearPrivateData(TPrivacyCategory::Author | TPrivacyCategory::UnknownBlock));
			self::assertSame(1, TJXLCountingMeasurements::$measured);
			self::assertStringNotContainsString('SECRET', $jxl->toBinary());
			self::assertNull($jxl->getEXIF()?->getValueByName('Artist'));

			// A pass within a pass is the one around it, and a ceiling that moves is followed.
			$jxl = TJXLCountingMeasurements::fromString($this->container($first));
			TJXLCountingMeasurements::$measured = 0;
			self::assertTrue($jxl->pass(static fn (): bool => $jxl->pass(static fn (): bool => $jxl->getEXIF() !== null)));
			self::assertSame(1, TJXLCountingMeasurements::$measured);
			self::assertNull($jxl->pass(static function () use ($jxl): ?TEXIF {
				TPNG::setMaxInflatedSize(8);
				return $jxl->getEXIF();
			}));
		} finally {
			TPNG::setMaxInflatedSize(null);
		}
	}

	public function testNoMoreSecondCopiesAreReadThanAScrubCleans(): void
	{
		// Each copy a scrub reads is opened and cleaned by category.  Past the ceiling a
		// copy is an unread carrier: counted where it lies, with no row made for it, and
		// removed whole when that is asked.
		$exif = fn (string $artist): string => $this->box(TJXL::ExifBox, pack('N', 0) . $this->exif($artist)->toBinary());
		$bytes = $this->container($exif('SECRET-1'), $exif('SECRET-2'), $exif('SECRET-3'), $exif('SECRET-4'), $exif('SECRET-5'));
		$jxl = TJXLOfTwoCopies::fromString($bytes);
		self::assertStringStartsWith('2 boxes, ', $jxl->getUnreadData()['metadata boxes not read']);
		// The block that is read and the two copies that are: three names.  Writing the
		// block leaves the file with that one box of its kind.
		self::assertSame(3, $jxl->clearPrivateData(TPrivacyCategory::Author));
		self::assertStringNotContainsString('SECRET', $jxl->toBinary());
		$jxl = TJXLOfTwoCopies::fromString($bytes);
		self::assertSame(1, $jxl->clearPrivateData(TPrivacyCategory::UnreadCarrier));
		self::assertSame(3, preg_match_all('/SECRET-\d/', $jxl->toBinary()), 'the two that no scrub reads are gone, and nothing else');
		$jxl->clearPrivateData();
		self::assertStringNotContainsString('SECRET', $jxl->toBinary());
		self::assertSame([], TJXLOfTwoCopies::fromString($jxl->toBinary())->getUnreadData());
	}

	public function testEveryPairingOfCopiesThatReadAndCopiesThatDoNotIsScrubbedInOnePass(): void
	{
		// A removal names the boxes it removes.  One that looked again for boxes of its
		// kind found, after another had run, that a second copy was no longer a second:
		// so the order of what a scrub removed decided what it left.
		$exif = fn (bool $reads, int $n): string => $this->box(TJXL::ExifBox, pack('N', 0) . ($reads ? $this->exif("SECRET-$n")->toBinary() : "SECRET-$n that is no block"));
		$packet = function (bool $reads, int $n): string {
			$xmp = new TXMP();
			$xmp->setProperty(TXMP::NS_DC, 'creator', "SECRET-$n");
			return $this->box(TJXL::XmlBox, $reads ? $xmp->toPacketText() : "SECRET-$n that is no packet");
		};
		$faults = [];
		foreach (['gg', 'gb', 'bg', 'bb', 'bgb', 'bbb', 'gbg'] as $pairing) {
			foreach (['Exif' => $exif, 'XMP' => $packet] as $carrier => $make) {
				$boxes = [];
				foreach (str_split($pairing) as $n => $form) {
					$boxes[] = $make($form === 'g', $n);
				}
				$jxl = TJXL::fromString($this->container(...$boxes));
				$jxl->clearPrivateData();
				$out = $jxl->toBinary();
				$again = TJXL::fromString($out);
				if (str_contains($out, 'SECRET') || $again->getUnreadData() !== [] || $again->clearPrivateData() !== 0) {
					$faults[] = "$carrier $pairing";
				}
			}
		}
		self::assertSame([], $faults);

		// A packet that does not read is removed, and the one after it that does is kept.
		$jxl = TJXL::fromString($this->container($packet(false, 1), $this->box(TJXL::XmlBox, $this->xmp('kept')->toPacketText())));
		self::assertSame(1, $jxl->clearPrivateData(TPrivacyCategory::UnreadCarrier));
		self::assertStringContainsString('kept', (string) $jxl->getXMP()?->toPacketText());
	}

	public function testAListSetterRefusesWhatItCannotWrite(): void
	{
		// A list was taken as it came: a value that is no box stopped the next write with
		// an Error, and boxes without the signature were written as a file that is no
		// JPEG XL to any reader.
		$jxl = TJXL::fromString($bytes = $this->container());
		$refused = [
			'a value that is no box' => fn () => $jxl->setBoxes(['x']),
			'boxes without the signature box' => fn () => $jxl->setBoxes([new TBMFFBox(TJXL::JumbfBox, 'x')]),
			'no boxes at all' => fn () => $jxl->setBoxes([]),
			'a value that is no box, after the signature' => fn () => $jxl->setBoxes([$jxl->getBoxes()[0], 1]),
			'a number given as a JUMBF box' => fn () => $jxl->setJumbfBoxes([1]),
			'a plain box given as a JUMBF box' => fn () => $jxl->setJumbfBoxes([new TBMFFBox(TJXL::JumbfBox)]),
		];
		$faults = [];
		foreach ($refused as $what => $set) {
			try {
				$set();
				$faults[] = "$what: taken";
			} catch (TInvalidDataTypeException | TInvalidDataValueException) {
				if ($jxl->toBinary() !== $bytes) {
					$faults[] = "$what: the file was changed";
				}
			}
		}
		self::assertSame([], $faults);

		// A bare codestream that is refused a list is still a bare codestream.
		$bare = TJXL::fromString($this->bare());
		try {
			$bare->setJumbfBoxes(['x']);
			self::fail('a string was taken as a JUMBF box');
		} catch (TInvalidDataTypeException $e) {
			self::assertSame('jpeg_jumbf_invalid', $e->getErrorCode());
			self::assertSame('A JUMBF box list holds a string; every entry must be a TJUMBFBox.', $e->getMessage());
		}
		self::assertTrue($bare->getIsBareCodestream());
	}

	public function testABoxIsHeldToTheFormTheFormatGivesIt(): void
	{
		// A box of a known type is not thereby a box the format has there: a second level
		// or file-type box, a level that is not its one byte, a codestream box beside the
		// one the picture is read from, an index of frames nothing can check, and a
		// compressed box that claims to be one the format never compresses.
		$bytes = $this->prologue()
			. $this->box(TJXL::LevelBox, "\x0A")
			. $this->box(TJXL::LevelBox, 'SECRET-level2')
			. $this->box(TJXL::FileTypeBox, 'SECRET-ftyp2')
			. $this->box(TJXL::FrameIndexBox, 'SECRET-index')
			. $this->compressed(TJXL::LevelBox, 'SECRET-brob-level')
			. $this->compressed(TJXL::CodestreamBox, 'SECRET-brob-codestream')
			. $this->compressed('free', 'SECRET-brob-free')
			. $this->box(TJXL::CodestreamBox, $this->realCodestream())
			. $this->partial(0, 'SECRET-part', true);
		$jxl = TJXLWithStandInBrotli::fromString($bytes);
		$report = $jxl->getUnreadData();
		self::assertSame(['boxes of unknown purpose', 'padding that holds data'], array_keys($report));
		self::assertStringStartsWith('6 boxes, ', $report['boxes of unknown purpose']);
		self::assertStringStartsWith('1 box, ', $report['padding that holds data']);
		self::assertSame($this->realCodestream(), $jxl->getCodestream(), 'the whole codestream box is the picture, and the part beside it is not');
		self::assertSame(2, $jxl->clearPrivateData(TPrivacyCategory::UnknownBlock));
		self::assertSame($this->prologue() . $this->box(TJXL::LevelBox, "\x0A") . $this->box(TJXL::CodestreamBox, $this->realCodestream()), $jxl->toBinary());

		// A level box of the wrong length is no level, even the first.
		$odd = TJXL::fromString($this->container($this->box(TJXL::LevelBox, 'SECRET')));
		self::assertStringStartsWith('1 box, 6 bytes: ', $odd->getUnreadData()['boxes of unknown purpose']);
	}

	public function testABoxThatIsNotInItsFormIsNotTheFirstOfItsKind(): void
	{
		// A level box of the wrong length, or one that claims to be compressed, was the
		// first level box of the file, and the level of the picture after it a second one:
		// a scrub removed both, and a decoder that needs level 10 refused the picture.
		$level = $this->box(TJXL::LevelBox, "\x0A");
		$faults = [];
		foreach ([
			'two bytes' => $this->box(TJXL::LevelBox, "\x05\x05"),
			'no bytes' => $this->box(TJXL::LevelBox),
			'compressed' => $this->compressed(TJXL::LevelBox, "\x05"),
		] as $what => $bad) {
			$jxl = TJXLWithStandInBrotli::fromString($this->container($bad, $level, $level));
			$said = $jxl->getUnreadData()['boxes of unknown purpose'] ?? '';
			$jxl->clearPrivateData();
			if (!str_starts_with($said, '2 boxes, ') || $jxl->toBinary() !== $this->container($level)) {
				$faults[] = $what;
			}
		}
		self::assertSame([], $faults);
	}

	public function testAPartAfterTheLastIsNoPartOfThePicture(): void
	{
		// The index of a part says whether it is the last.  A decoder refuses a part
		// after that one; it was read here as more of the codestream, and kept.
		$whole = $this->realCodestream();
		$parts = [$this->partial(0, substr($whole, 0, 6)), $this->partial(1, substr($whole, 6), true)];
		$clean = $this->prologue() . implode('', $parts);
		$faults = [];
		foreach ([
			'an index past it' => [...$parts, $this->partial(2, 'SECRET-part')],
			'an index past it, before it in the file' => [$this->partial(7, 'SECRET-part'), ...$parts],
			'an index past it, that says it is the last too' => [...$parts, $this->partial(9, 'SECRET-part', true)],
			'the index of the last again' => [...$parts, $this->partial(1, 'SECRET-part')],
			'the index of the first again' => [...$parts, $this->partial(0, 'SECRET-part')],
		] as $what => $boxes) {
			$bytes = $this->prologue() . implode('', $boxes);
			foreach (['whole' => TJXL::fromString($bytes), 'lazy' => TJXL::fromStreamLazy(TestIOHelper::dataResource($bytes))] as $reader => $jxl) {
				$read = $jxl->getCodestream() === $whole && $jxl->toBinary() === $bytes;
				$said = $jxl->getUnreadData()['boxes of unknown purpose'] ?? '';
				$jxl->clearPrivateData();
				if (!$read || !str_starts_with($said, '1 box, 15 bytes: ') || $jxl->toBinary() !== $clean) {
					$faults[] = "$what, $reader";
				}
			}
		}
		self::assertSame([], $faults);

		// Parts none of which says it is the last are all the picture's, as in a file cut off.
		$open = TJXL::fromString($this->prologue() . $this->partial(0, substr($whole, 0, 6)) . $this->partial(1, substr($whole, 6)));
		self::assertSame($whole, $open->getCodestream());
		self::assertSame([], $open->getUnreadData());
	}

	public function testABoxThatDoesNotOpenIsNamedAndGoesOnlyWhole(): void
	{
		// One refused for what another had spent opened when the scrub was over: it was
		// neither cleaned nor reported.
		$exif = $this->exif('SECRET-exif');
		$exif->setValueByName('ImageDescription', str_repeat('x', 3000));
		$exif = $this->compressed(TJXL::ExifBox, pack('N', 0) . $exif->toBinary());
		$xmp = $this->xmp();
		$xmp->setProperty(TXMP::NS_DC, 'creator', ['SECRET-xmp']);
		$xmp = $this->compressed(TJXL::XmlBox, $xmp->toPacketText());
		$padding = $this->compressed('free', 'SECRET-' . str_repeat('a', 400));
		$superbox = $this->box('jumb', $this->box('jumd', str_repeat("\0", 16) . "\3c2pa\0") . $this->box('json', '{"by":"SECRET"}'));
		$jumbf = $this->compressed(TJXL::JumbfBox, substr($superbox, 8));   // the last a scrub takes out
		$found = [];
		try {
			foreach ([
				[[$exif, $xmp], TPrivacyCategory::Author],
				[[$padding, $exif], TPrivacyCategory::UnknownBlock],
				[[$jumbf, $exif], TPrivacyCategory::Author | TPrivacyCategory::ContentCredentials],
			] as [$boxes, $types]) {
				TPNG::setMaxInflatedSize(max(array_map(strlen(...), $boxes)) + 50);
				foreach ([$types, $types | TPrivacyCategory::UnreadCarrier] as $flags) {
					$jxl = TJXLWithStandInBrotli::fromString($this->container(...$boxes));
					$found[] = [
						$jxl->clearPrivateData($flags),
						array_keys($jxl->getUnreadData(TPrivacyCategory::UnreadCarrier)),
						preg_match_all('/SECRET|' . bin2hex('SECRET') . '/', $jxl->toBinary()),
						$jxl->clearPrivateData($flags),
					];
				}
			}
		} finally {
			TPNG::setMaxInflatedSize(null);
		}
		$left = ['compressed boxes not opened'];
		self::assertSame(array_merge(...array_fill(0, 3, [[1, $left, 1, 0], [2, [], 0, 0]])), $found);
	}

	/** A compressed packet with a title, a format as it is given and a creator, in the stream {@see TJXLWithBursts} reads. */
	private function burst(string $format, ?string $creator = 'SECRET'): string
	{
		$xmp = $this->xmp();
		$xmp->setProperty(TXMP::NS_DC, 'creator', $creator === null ? null : [$creator]);
		$xmp->setProperty(TXMP::NS_DC, 'format', '[format]');
		return $this->box(TJXL::BrotliBox, TJXL::XmlBox . str_replace('[format]', $format, $xmp->toPacketText(false)) . ';');
	}

	public function testAScrubLeavesAFileThatCanBeReadAgain(): void
	{
		// Each cleaned copy is written as the plain box: a kilobyte became a file longer
		// than may be read.  The copies there is room for are cleaned, and what was written
		// can be read again; the others stay as they were.
		$copy = $this->burst('***');
		$boxes = [$this->box(TJXL::XmlBox, $this->xmp()->toPacketText(false)), ...array_fill(0, 5, $copy)];
		$found = [];
		try {
			TImageFile::setMaxFileSize(3 * 16384);
			TPNG::setMaxInflatedSize(5 * 16384);
			// Of a file read lazily, what lies in its source takes no room.
			foreach (['whole' => 100, 'lazy' => 100, 'long' => 5 * 16384] as $reader => $length) {
				$bytes = $this->prologue() . implode('', $boxes) . $this->box(TJXL::CodestreamBox, str_repeat('c', $length));
				$jxl = $reader === 'whole' ? TJXLWithBursts::fromString($bytes) : TJXLWithBursts::fromStreamLazy(TestIOHelper::dataResource($bytes));
				$found[$reader] = [$jxl->clearPrivateData(TPrivacyCategory::Author), $jxl->getUnreadData(TPrivacyCategory::UnreadCarrier), $jxl->clearPrivateData(TPrivacyCategory::Author)];
				$target = fopen('php://memory', 'w+b');
				$jxl->streamTo($target);
				rewind($target);
				$again = TJXLWithBursts::fromStreamLazy($target);
				$found[$reader][] = $again->getUnreadData(TPrivacyCategory::UnreadCarrier);
				$found[$reader][] = count($again->getBoxes());
			}
		} finally {
			TImageFile::setMaxFileSize(null);
			TPNG::setMaxInflatedSize(null);
		}
		$left = [3, ['compressed boxes not opened' => '2 boxes, ' . 2 * (strlen($copy) - 8) . ' bytes: ' . TJXL::BrotliNoRoom], 0, [], 9];
		self::assertSame(['whole' => $left, 'lazy' => $left], array_slice($found, 0, 2));
		self::assertSame(array_slice($left, 0, 4), array_slice($found['long'], 0, 4));
	}

	public function testACleanedBoxIsHeldToTheLengthItIsWrittenAt(): void
	{
		// `>` is written as `&gt;`, so a packet can be written at four times what it opened to.
		$copy = $this->burst('^');
		$opened = strlen((string) jxl_stand_in_literal(substr($copy, 12)));
		$clean = $this->burst('^', null);
		$bytes = $this->container($copy);
		$plain = $this->box(TJXL::XmlBox, $this->xmp()->toPacketText(false));   // the first, which is written alone
		$scrub = static function (string $bytes, int $types = TPrivacyCategory::Author): array {
			$jxl = TJXLWithBursts::fromString($bytes);
			$removed = $jxl->clearPrivateData($types);
			return [$removed, $jxl->toBinary() === $bytes, $jxl->getUnreadData(TPrivacyCategory::UnreadCarrier), $jxl->clearPrivateData($types), count($jxl->getBoxes())];
		};
		$said = ['compressed boxes not opened' => '1 box, ' . (strlen($copy) - 8) . ' bytes: ' . TJXL::BrotliNoRoom];
		$found = [];
		try {
			// Room for what it opens to, three times, and not for what is written.
			TImageFile::setMaxFileSize(strlen($bytes) + 3 * $opened);
			$found['the file ceiling'] = $scrub($bytes);
			$found['unread carriers too'] = $scrub($bytes, TPrivacyCategory::Author | TPrivacyCategory::UnreadCarrier);
			$found['nothing to clean'] = $scrub($this->container($clean));
			// Behind more copies of the other kind than a scrub reads.
			$many = str_repeat($this->box(TJXL::ExifBox, pack('N', 0) . $this->clean()->toBinary()), TJXL::MaxFurtherCopies + 2);
			TImageFile::setMaxFileSize(strlen($bytes) + strlen($many) + 3 * $opened);
			$found['behind many'] = array_slice($scrub($this->container($many, $copy)), 0, 2);
			TImageFile::setMaxFileSize(strlen($bytes) + 3 * $opened);
			$jxl = TJXLWithBursts::fromString($bytes);
			$jxl->clearPrivateData(TPrivacyCategory::Author);
			$found['still read'] = $jxl->getXMP()?->getProperty(TXMP::NS_DC, 'creator');
			TImageFile::setMaxFileSize(1 << 30);
			$found['a ceiling raised'] = [$jxl->clearPrivateData(TPrivacyCategory::Author), $jxl->getUnreadData(TPrivacyCategory::UnreadCarrier)];
			// A ceiling the caller set answers for the bytes held, and not for what is made.
			TPNG::setMaxInflatedSize(1 << 20);
			TImageFile::setMaxParts(1000);
			TImageFile::setMemoryBudget(2 * TJXL::BrotliBurst);
			$large = $this->container($plain, $this->burst(str_repeat('*', 500)), $this->burst(str_repeat('^', 256)));
			TPNG::setMaxInflatedSize(4 << 20);
			$jxl = TJXLWithBursts::fromString($large);
			$found['the memory budget'] = [$jxl->clearPrivateData(TPrivacyCategory::Author), array_keys($jxl->getUnreadData(TPrivacyCategory::UnreadCarrier))];
			TImageFile::setMemoryBudget(1 << 30);
			$found['a budget raised'] = [$jxl->clearPrivateData(TPrivacyCategory::Author), $jxl->getUnreadData(TPrivacyCategory::UnreadCarrier)];
		} finally {
			TImageFile::setMaxFileSize(null);
			TImageFile::setMemoryBudget(null);
			TImageFile::setMaxParts(null);
			TPNG::setMaxInflatedSize(null);
		}
		self::assertSame([
			'the file ceiling' => [0, true, $said, 0, 4],
			'unread carriers too' => [1, false, [], 0, 3],
			'nothing to clean' => [0, true, [], 0, 4],
			'behind many' => [0, true],
			'still read' => ['SECRET'],
			'a ceiling raised' => [1, []],
			'the memory budget' => [1, ['compressed boxes not opened']],
			'a budget raised' => [1, []],
		], $found);
	}

	public function testWhatOneScrubWroteIsCountedInTheNext(): void
	{
		// There is room to write either packet and none for both, whichever scrub writes them.
		$copy = $this->burst('***', null);
		$plain = $this->box(TJXL::XmlBox, TXMP::blank()->toPacketText(false));   // the first, which is written alone
		try {
			TImageFile::setMaxFileSize(20000);
			TPNG::setMaxInflatedSize(3 * 16384);
			$jxl = TJXLWithBursts::fromString($this->container($plain, $this->burst('***'), $copy));
			$found = [$jxl->clearPrivateData(TPrivacyCategory::Author), $jxl->getUnreadData(TPrivacyCategory::UnreadCarrier)];
			$found[] = $jxl->clearPrivateData(TPrivacyCategory::Description);
			$found[] = $jxl->getUnreadData(TPrivacyCategory::UnreadCarrier);
			$found[] = TJXLWithBursts::fromString($this->container($plain, $copy))->clearPrivateData(TPrivacyCategory::Description);
		} finally {
			TImageFile::setMaxFileSize(null);
			TPNG::setMaxInflatedSize(null);
		}
		self::assertSame([1, [], 1, ['compressed boxes not opened' => '1 box, ' . (strlen($copy) - 8) . ' bytes: ' . TJXL::BrotliNoRoom], 1], $found);
	}

	/** A compressed box each run of 4096 `x` of which is one byte of its stream, for {@see TJXLWithStandInBrotli}. */
	private function shortened(string $type, string $payload): string
	{
		return $this->box(TJXL::BrotliBox, $type . str_replace(str_repeat('78', 4096), '^', bin2hex($payload)) . ';');
	}

	public function testWhatIsWrittenForMoreThanACategoryIsHeldToTheRoomThereIs(): void
	{
		// The bytes before an Exif block and the header of a profile are taken out of a
		// block that holds nothing else to clean, and it is written plain for them too.
		$block = $this->clean();
		$block->setValueByName('SpectralSensitivity', str_repeat('x', 3 * 4096));
		$prefixed = $this->shortened(TJXL::ExifBox, pack('N', 6) . 'SECRET' . $block->toBinary());
		$plain = $this->box(TJXL::ExifBox, pack('N', 6) . 'SECRET' . $this->clean()->toBinary());
		$block->getIfd0()->setTagValues(34675, TTIFFDataType::Undefined, ICCProfileBuilder::sRgb());
		$headed = $this->shortened(TJXL::ExifBox, pack('N', 0) . $block->toBinary());
		$found = [];
		foreach ([[$prefixed, TPrivacyCategory::UnknownBlock], [$plain . $prefixed, TPrivacyCategory::UnknownBlock], [$headed, TPrivacyCategory::Timestamp]] as [$boxes, $types]) {
			$jxl = TJXLWithStandInBrotli::fromString($this->container($boxes));
			$jxl->setClearProfileHeader(true);
			$jxl->clearPrivateData($types);
			$length = strlen($jxl->toBinary());
			foreach ([$length - 1, $length] as $ceiling) {
				try {
					TImageFile::setMaxFileSize($ceiling);
					$jxl = TJXLWithStandInBrotli::fromString($this->container($boxes));
					$jxl->setClearProfileHeader(true);
					$found[] = [$jxl->clearPrivateData($types), array_keys($jxl->getUnreadData(TPrivacyCategory::UnreadCarrier))];
				} finally {
					TImageFile::setMaxFileSize(null);
				}
			}
		}
		$jxl = TJXLWithStandInBrotli::fromString($this->container($prefixed));
		$found[] = [$jxl->clearPrivateData(TPrivacyCategory::Location), $jxl->toBinary() === $this->container($prefixed)];
		$left = ['compressed boxes not opened'];
		self::assertSame([[0, $left], [1, []], [1, $left], [1, []], [0, $left], [1, []], [0, true]], $found);
	}

	public function testTheRoomLeavesTheLongestCarrierToBeReadAgain(): void
	{
		// Beside what a scrub writes there is to be room in the memory budget to read the
		// longest carrier again, whether it is stored plain or compressed.  The first packet
		// is read wherever its file is, one there was no room for before is not read either
		// way, and one that is itself still to be written is asked about when it is.  The
		// budget is 128 bursts of 4096 for the file and that carrier together.
		$short = $this->burst(str_repeat('*', 16));
		$first = $this->box(TJXL::XmlBox, TXMP::blank()->toPacketText(false));
		$exif = function (int $bursts): string {
			$block = $this->clean();
			$block->setValueByName('SpectralSensitivity', str_repeat('x', $bursts * 4096));
			return $this->box(TJXL::ExifBox, pack('N', 0) . $block->toBinary());
		};
		$plain = function (string $creator, string $format): string {
			$xmp = TXMP::blank();
			$xmp->setProperty(TXMP::NS_DC, 'creator', [$creator]);
			$xmp->setProperty(TXMP::NS_DC, 'format', $format === '' ? 'x' : $format);
			$text = $xmp->toPacketText(false);
			return $this->box(TJXL::XmlBox, $format === '' ? $text : str_replace('&gt;', '>', $text));   // written longer than it is read
		};
		$found = [];
		foreach ([
			'no room beside it' => [$first, $exif(116), $short],
			'room beside it' => [$first, $exif(108), $short],
			'one not read' => [$first, $exif(131), $short],
			'the first packet' => [$this->box(TJXL::BrotliBox, TJXL::XmlBox . '!;'), $this->box(TJXL::XmlBox, $this->xmp(str_repeat('x', 116 * 4096))->toPacketText(false)), $short],
			'a compressed one' => [$first, $short, $this->burst(str_repeat('*', 116), null)],
			'one to be written' => [$first, $this->burst(str_repeat('*', 116)), $short],
			'no room to read a copy' => [$this->burst(str_repeat('*', 131))],
			'under the budget alone' => [$first, $exif(56), $this->burst(str_repeat('*', 32))],
			'one not read by then' => [$first, $plain('SECRET', str_repeat('>', 28000)), $exif(59), $this->burst(str_repeat('*', 8))],
			'one not read until then' => [$first, $plain(str_repeat('n', 1 << 15), ''), $exif(62), $short],
		] as $what => $boxes) {
			try {
				TPNG::setMaxInflatedSize(1 << 24);
				TImageFile::setMaxFileSize(in_array($what, ['under the budget alone', 'one not read by then', 'one not read until then'], true) ? null : 1 << 30);
				TImageFile::setMaxParts(1000);
				TImageFile::setMemoryBudget(128 * 4096 * TImageFile::BudgetBytesPerFileByte);
				$jxl = TJXLWithBurstsUnderAnyBudget::fromString($this->container(...$boxes));
				$found[$what] = $jxl->clearPrivateData(TPrivacyCategory::Author);
			} finally {
				TImageFile::setMaxFileSize(null);
				TImageFile::setMemoryBudget(null);
				TImageFile::setMaxParts(null);
				TPNG::setMaxInflatedSize(null);
			}
		}
		self::assertSame(['no room beside it' => 0, 'room beside it' => 1, 'one not read' => 1, 'the first packet' => 1, 'a compressed one' => 0, 'one to be written' => 1, 'no room to read a copy' => 0, 'under the budget alone' => 0, 'one not read by then' => 2, 'one not read until then' => 2], $found);
	}

	public function testABoxThatIsShortOnceCleanedIsCleaned(): void
	{
		// Reckoned by what it opened to, a block that was nearly all description had no room
		// in a file near the ceiling: `Description` left it, and a scrub of everything took
		// it out whole, with the orientation the picture is shown by.
		$block = $this->clean();
		$block->setValueByName('ImageDescription', str_repeat('x', 8 * 4096));
		$bytes = $this->container($this->shortened(TJXL::ExifBox, pack('N', 0) . $block->toBinary()));
		$found = [];
		try {
			TImageFile::setMaxFileSize(strlen($bytes) + 100);
			foreach ([TPrivacyCategory::Description, TPrivacyCategory::All] as $types) {
				$jxl = TJXLWithStandInBrotli::fromString($bytes);
				$found[] = [$jxl->clearPrivateData($types), $jxl->getEXIF()?->getValueByName('Orientation'), $jxl->getEXIF()?->getValueByName('ImageDescription'), $jxl->getUnreadData()];
			}
			// One that is written no longer than it was makes nothing worse, whatever the ceiling is by then.
			$jxl = TJXLWithStandInBrotli::fromString($this->container($this->compressed(TJXL::ExifBox, pack('N', 0) . $this->exif()->toBinary())));
			TImageFile::setMaxFileSize(10);
			$found[] = $jxl->clearPrivateData(TPrivacyCategory::Author);
		} finally {
			TImageFile::setMaxFileSize(null);
		}
		self::assertSame([[1, 1, null, []], [1, 1, null, []], 1], $found);
	}

	public function testTheRoomIsForTheBytesThatAreWrittenAndNoMore(): void
	{
		// At the length of the file as it is written there is room, and at one byte less none:
		// the first packet with its padding, the block behind its four bytes, a copy as it is.
		$block = $this->exif();
		$block->setValueByName('SpectralSensitivity', str_repeat('x', 3 * 4096));
		$first = $this->box(TJXL::XmlBox, TXMP::blank()->toPacketText(false));
		$found = [];
		foreach ([
			'the first packet' => [TJXLWithBursts::class, $this->container($this->burst('^'))],
			'the block' => [TJXLWithStandInBrotli::class, $this->container($this->shortened(TJXL::ExifBox, pack('N', 0) . $block->toBinary()))],
			'a copy' => [TJXLWithBursts::class, $this->container($first, $this->burst('^'))],
		] as $what => [$class, $bytes]) {
			$jxl = $class::fromString($bytes);
			$jxl->clearPrivateData(TPrivacyCategory::Author);
			$whole = $jxl->toBinary();
			foreach (['room' => 0, 'a byte short' => 1] as $how => $short) {
				try {
					TImageFile::setMaxFileSize(strlen($whole) - $short);
					$jxl = $class::fromString($bytes);
					$removed = $jxl->clearPrivateData(TPrivacyCategory::Author);
					$found["$what, $how"] = [$removed, $jxl->toBinary() === ($short ? $bytes : $whole), array_keys($jxl->getUnreadData(TPrivacyCategory::UnreadCarrier))];
				} finally {
					TImageFile::setMaxFileSize(null);
				}
			}
		}
		$room = [1, true, []];
		$none = [0, true, ['compressed boxes not opened']];
		self::assertSame(['the first packet, room' => $room, 'the first packet, a byte short' => $none, 'the block, room' => $room, 'the block, a byte short' => $none, 'a copy, room' => $room, 'a copy, a byte short' => $none], $found);
	}

	public function testNoCopyTakesThePlaceOfOneThatWasLeft(): void
	{
		// The copies past those a scrub reads moved up into the places of the ones there was
		// no room to write, and were written with no room asked for.
		$first = $this->box(TJXL::XmlBox, TXMP::blank()->toPacketText(false));
		$bytes = $this->container($first, ...array_fill(0, 6, $this->burst('***')));
		try {
			TImageFile::setMaxFileSize(strlen($bytes) + 1000);
			$jxl = TJXLWithBurstsOfTwoCopies::fromString($bytes);
			$found = [$jxl->clearPrivateData(TPrivacyCategory::Author), $jxl->toBinary() === $bytes, array_keys($jxl->getUnreadData(TPrivacyCategory::UnreadCarrier)), $jxl->clearPrivateData(TPrivacyCategory::Author)];
		} finally {
			TImageFile::setMaxFileSize(null);
		}
		self::assertSame([0, true, ['compressed boxes not opened', 'metadata boxes not read'], 0], $found);
	}

	public function testWhatFitsInTheEndIsWrittenAsItIsWithNoCeiling(): void
	{
		// A box with no room at its turn is tried again once the rest is as the scrub leaves
		// it: the copies are gone with the writing of the first packet, a title is shorter,
		// a record of the file's making is removed.  One that went with them is no box left.
		$packet = static fn (string $box): string => TJXL::XmlBox . rtrim(substr($box, 12), ';');
		$block = $this->exif();
		$block->setValueByName('SpectralSensitivity', str_repeat('x', 3 * 4096));
		$exif = $this->shortened(TJXL::ExifBox, pack('N', 0) . $block->toBinary());
		$clean = $this->clean();
		$clean->setValueByName('SpectralSensitivity', str_repeat('x', 3 * 4096));
		$prefixed = $this->shortened(TJXL::ExifBox, pack('N', 6) . 'SECRET' . $clean->toBinary());
		$named = $this->box(TJXL::XmlBox, substr($packet($this->burst('')), 4));
		$blank = $this->box(TJXL::XmlBox, TXMP::blank()->toPacketText(false));
		$padded = $this->box(TJXL::BrotliBox, str_replace('<?xpacket end', str_repeat(' ', 500) . '<?xpacket end', substr($this->burst('***'), 8)));
		$titled = $this->box(TJXL::XmlBox, $this->xmp(str_repeat('t', 9000))->toPacketText(false));
		$titledExif = $this->clean();
		$titledExif->setValueByName('ImageDescription', str_repeat('t', 9000));
		$titledExif = $this->box(TJXL::ExifBox, pack('N', 0) . $titledExif->toBinary());
		$made = $this->box(TJXL::JumbfBox, $this->box('free', str_repeat('m', 9000)));
		$both = TPrivacyCategory::Author | TPrivacyCategory::Description;
		$cases = [
			'the block, the copies gone' => [[$named, $this->burst('***'), $exif], TPrivacyCategory::Author],
			'a copy that went' => [[$named, $this->burst('****')], TPrivacyCategory::Author | TPrivacyCategory::UnreadCarrier],
			'a copy, the block shorter' => [[$blank, $padded, $titledExif], $both],
			'a further block, the packet shorter' => [[$this->box(TJXL::ExifBox, pack('N', 0) . $this->clean()->toBinary()), $exif, $titled], $both],
			'the bytes before a block' => [[$titled, $prefixed], TPrivacyCategory::Description | TPrivacyCategory::UnknownBlock],
			'the first packet and its copy' => [[$this->burst('***'), $blank, $made], TPrivacyCategory::Author | TPrivacyCategory::ContentCredentials],
		];
		$faults = [];
		foreach ($cases as $what => [$boxes, $types]) {
			$found = [];
			foreach ([null, 15500] as $ceiling) {
				try {
					TImageFile::setMaxFileSize($ceiling);
					$jxl = TJXLWithRuns::fromString($this->container(...$boxes));
					$found[] = [$jxl->clearPrivateData($types), $jxl->toBinary(), $jxl->getUnreadData(TPrivacyCategory::UnreadCarrier)];
				} finally {
					TImageFile::setMaxFileSize(null);
				}
			}
			if ($found[0] !== $found[1] || $found[0][0] < 2 || $found[0][2] !== []) {
				$faults[$what] = [$found[0][0], $found[1][0], strlen($found[0][1]), strlen($found[1][1]), $found[1][2]];
			}
		}
		self::assertSame([], $faults);
	}

	public function testABoxLeftIsTriedAgainByTheNextScrubThatIsForIt(): void
	{
		$clean = $this->clean();
		$clean->setValueByName('SpectralSensitivity', str_repeat('x', 3 * 4096));
		$prefixed = $this->shortened(TJXL::ExifBox, pack('N', 6) . 'SECRET' . $clean->toBinary());
		$bytes = $this->container($this->box(TJXL::XmlBox, $this->xmp(str_repeat('t', 9000))->toPacketText(false)), $prefixed);
		$found = [];
		try {
			TImageFile::setMaxFileSize(15500);
			foreach ([TPrivacyCategory::Location, TPrivacyCategory::UnreadCarrier, TPrivacyCategory::All] as $types) {
				$jxl = TJXLWithRuns::fromString($bytes);
				$before = $jxl->clearPrivateData(TPrivacyCategory::UnknownBlock);
				$jxl->setXMP(null);   // and there is room
				$found[] = [$before, $jxl->clearPrivateData($types), $jxl->getEXIF()?->getValueByName('Orientation'), str_contains($jxl->toBinary(), bin2hex('SECRET')), array_keys($jxl->getUnreadData(TPrivacyCategory::UnreadCarrier))];
			}
		} finally {
			TImageFile::setMaxFileSize(null);
		}
		self::assertSame([[0, 0, 1, true, ['compressed boxes not opened']], [0, 1, null, false, []], [0, 2, 1, false, []]], $found);
	}

	public function testWhatIsHeldIsCountedFromTheBoxesThereAre(): void
	{
		// Added up from what was written, it only rose: a file whose boxes were put back, or
		// whose scrub was refused after the writing, had no room in the end for a box it
		// had room for in the beginning.
		$large = pack('N', 1) . TJXL::CodestreamBox . pack('J', 16 + strlen($this->realCodestream())) . $this->realCodestream();
		$bytes = $this->prologue() . $this->burst('***') . $large . 'tail';
		$found = [];
		try {
			TImageFile::setMaxFileSize(30000);
			$jxl = TJXLWithBurstsRefusing::fromString($bytes);
			$boxes = $jxl->getBoxes();
			foreach ([false, false, false, true, true, true] as $jxl->refuses) {
				$jxl->setBoxes($boxes);
				$found['put back'][] = $jxl->held() === strlen($bytes);
				try {
					$found['removed'][] = $jxl->clearPrivateData(TPrivacyCategory::Author);
				} catch (\LogicException $e) {
					$found['removed'][] = $e->getMessage();
				}
				$found['written'][] = $jxl->held() === strlen($jxl->toBinary());
			}
			$before = $jxl->held();
			$jxl->refuses = false;
			$jxl->clearPrivateData(TPrivacyCategory::Description);
			$found['the same through a scrub'] = $jxl->atTheEnd === $before && $jxl->held() < $before;
			$jxl->setXMP(null);
			$found['removed whole'] = $jxl->held() === strlen($bytes);   // and no less than was read
			$jxl = TJXLWithBurstsRefusing::fromString($bytes);
			$jxl->setXMP($this->xmp());
			$found['an edit is not counted'] = $jxl->held() === strlen($bytes);
			$found['what a lazy read holds'] = TJXLWithBurstsRefusing::fromStreamLazy(TestIOHelper::dataResource($bytes))->held() >= strlen($this->burst('***')) - 8;
		} finally {
			TImageFile::setMaxFileSize(null);
		}
		$always = array_fill(0, 6, true);
		self::assertSame(['put back' => $always, 'removed' => [1, 1, 1, 'refused', 'refused', 'refused'], 'written' => $always, 'the same through a scrub' => true, 'removed whole' => true, 'an edit is not counted' => true, 'what a lazy read holds' => true], $found);
	}

	public function testACodestreamLeftInItsSourceTakesNoRoomFromACarrier(): void
	{
		$stream = TestIOHelper::dataResource(str_pad($this->realCodestream(), 40000, "\0"));
		try {
			TImageFile::setMemoryBudget(80000);   // a file of a quarter of that, held whole
			TImageFile::setMaxParts(1000);
			$jxl = TJXL::fromStreamLazy($stream);
			$jxl->setEXIF($this->exif());
			self::assertSame('A. Photographer', $jxl->getEXIF()?->getValueByName('Artist'));
		} finally {
			TImageFile::setMemoryBudget(null);
			TImageFile::setMaxParts(null);
		}
	}

	public function testAFileWithNoCompressedBoxIsReadNoMoreThanItIsCleaned(): void
	{
		$packet = $this->box(TJXL::XmlBox, $this->xmp()->toPacketText(false));
		$read = [];
		foreach ([[$packet, $packet, $packet], [$packet, $packet, $packet, $this->compressed('free', " ")]] as $boxes) {
			$jxl = TJXLCountingPackets::fromString($this->container(...$boxes));
			TXMPCountingReads::$read = 0;
			$jxl->clearPrivateData(TPrivacyCategory::Author);
			$read[] = TXMPCountingReads::$read;
		}
		self::assertSame([5, 5], $read, 'the copies twice, to tell what is read and to clean them, and the first once');
	}

	public function testWhatIsHeldIsAskedOfNoBox(): void
	{
		// What the file holds is asked for with every copy read, and added up from the boxes
		// it took ten seconds of a file of twenty-five thousand parts.
		$parts = implode('', array_map(fn (int $n): string => $this->partial($n, 'part', $n === 9), range(0, 9)));
		$asked = [];
		foreach ([1, 9] as $copies) {
			$jxl = TJXLCountingLengths::fromStreamLazy(TestIOHelper::dataResource($this->prologue() . str_repeat($this->box(TJXL::XmlBox, $this->xmp()->toPacketText()), $copies) . $parts));
			TBMFFBoxCountingPieces::$made = 0;
			$jxl->getUnreadData();
			$jxl->clearPrivateData(TPrivacyCategory::Author);
			$asked[] = TBMFFBoxCountingPieces::$made <= 2 * count($jxl->getBoxes());
		}
		self::assertSame([true, true], $asked, 'no more than once for a report and once for a scrub');
	}

	public function testFreeingSpaceClosesNoBox(): void
	{
		// The room for a compressed box was reckoned beside the longest plain carrier that
		// could be read, and one that could be read only once the file was shorter took the
		// room of a box that had been open: the next scrub of everything removed it.
		$exif = $this->compressed(TJXL::ExifBox, pack('N', 0) . $this->clean()->toBinary());
		$packet = $this->box(TJXL::XmlBox, str_pad($this->xmp()->toPacketText(false), 3000));
		$faults = [];
		try {
			foreach ([0, 500, 1000, 2000, 2900, 3100, 6000] as $room) {
				$bytes = $this->container($packet, $exif) . str_pad('appended', 700, 'v');
				TImageFile::setMaxFileSize(strlen($bytes) + $room);
				$jxl = TJXLWithStandInBrotli::fromString($bytes);
				$before = $jxl->getEXIF() !== null;
				$jxl->clearPrivateData();
				if (!$before || $jxl->getEXIF() === null || TJXLWithStandInBrotli::fromString($jxl->toBinary())->getEXIF() === null || $jxl->clearPrivateData() !== 0) {
					$faults[] = $room;
				}
			}
		} finally {
			TImageFile::setMaxFileSize(null);
		}
		self::assertSame([], $faults);
	}

	public function testACloneMadeInTheCourseOfAScrubIsAFileOfItsOwn(): void
	{
		$first = $this->compressed(TJXL::ExifBox, pack('N', 0) . $this->exif()->toBinary());
		$packet = $this->compressed(TJXL::XmlBox, $this->xmp()->toPacketText());
		try {
			TPNG::setMaxInflatedSize(max(strlen($first), strlen($packet)));
			$jxl = TJXLCountingMeasurements::fromString($this->container($first, $packet));
			[$copy, $isClosed] = $jxl->pass(static function () use ($jxl): array {
				$copy = clone $jxl;
				$copy->setEXIF(null);
				$isOpen = $copy->getXMP() !== null;
				$jxl->setEXIF(null);
				return [$copy, $isOpen && $jxl->getXMP() === null];
			});
			self::assertTrue($isClosed, 'the copy is in no scrub, and its boxes are judged as it stands');
			$copy->setXMP(null);
			self::assertSame([], $copy->getUnreadData());
		} finally {
			TPNG::setMaxInflatedSize(null);
		}
	}

	/** A gain map box's payload: no numbers but four bytes of them, no colour encoding, a profile and a codestream. */
	private function gainMap(string $numbers = "\0\0\0\0", string $profile = 'profile'): string
	{
		return "\0" . pack('n', strlen($numbers)) . $numbers . "\0" . pack('N', strlen($profile)) . $profile . $this->realCodestream();
	}

	public function testAGainMapIsKeptAndNamed(): void
	{
		// The map by which a picture is shown on a display of another range was a box of
		// no known purpose, and a scrub of everything took it out of the picture.  Nothing
		// here reads what it holds, so it is named for as long as it is there.
		$map = $this->gainMap();
		$said = [TJXL::GainMap => '1 box, ' . strlen($map) . ' bytes: kept with the picture, and not read: its numbers, its colour profile and its own codestream'];
		$bytes = $this->container($this->box(TJXL::GainMapBox, $map));
		$jxl = TJXL::fromString($bytes);
		self::assertSame($said, $jxl->getUnreadData());
		self::assertSame([], $jxl->getUnreadData(TPrivacyCategory::UnknownBlock | TPrivacyCategory::TrailingData));
		self::assertSame(strlen($map), $jxl->getGainMapLength());
		self::assertSame(0, $jxl->clearPrivateData());
		self::assertSame($bytes, $jxl->toBinary());
		self::assertSame($said, $jxl->getUnreadData(), 'a scrub of every category does not seem to have left nothing');

		// It goes where the caller asks for that.
		self::assertFalse($jxl->getRemoveGainMap());
		$jxl->setRemoveGainMap(true);
		self::assertTrue($jxl->getRemoveGainMap());
		self::assertSame([TJXL::GainMap], array_keys($jxl->getUnreadData()));
		self::assertSame(0, $jxl->clearPrivateData(TPrivacyCategory::All & ~TPrivacyCategory::UnreadCarrier));
		self::assertSame(1, $jxl->clearPrivateData());
		self::assertSame($this->container(), $jxl->toBinary());
		self::assertSame(0, $jxl->getGainMapLength());
		self::assertSame([], $jxl->getUnreadData());

		// Compressed it is the same box, and one that is not opened is an unread carrier.
		$packed = $this->compressed(TJXL::GainMapBox, $map);
		$jxl = TJXLWithStandInBrotli::fromString($this->container($packed));
		self::assertSame([TJXL::GainMap => '1 box, ' . (strlen($packed) - 8) . ' bytes: kept with the picture, and not read: its numbers, its colour profile and its own codestream (in a compressed box, counted as compressed)'], $jxl->getUnreadData());
		self::assertSame(strlen($packed) - 8, $jxl->getGainMapLength());
		self::assertSame(['compressed boxes not opened'], array_keys(TJXLWithoutBrotli::fromString($this->container($packed))->getUnreadData()));
	}

	public function testAGainMapIsSaidToHoldWhatItHolds(): void
	{
		$said = [];
		foreach ([
			$this->gainMap('', ''),
			$this->gainMap("\0\0", ''),
			"\0\0\0\1\x50\0\0\0\0" . $this->realCodestream(),
		] as $map) {
			$jxl = TJXL::fromString($this->container($this->box(TJXL::GainMapBox, $map)));
			$kept = explode(': ', $jxl->getUnreadData()[TJXL::GainMap])[2];
			$jxl->setRemoveGainMap(true);
			$said[] = [$kept, explode(': ', $jxl->getUnreadData()[TJXL::GainMap])[1]];
		}
		self::assertSame([
			['its own codestream', 'its own codestream'],
			['its numbers and its own codestream', 'its numbers and its own codestream'],
			['its colour encoding and its own codestream', 'its colour encoding and its own codestream'],
		], $said);
	}

	public function testEveryGainMapGoesWhereThatIsAsked(): void
	{
		// The second of two was of unknown purpose while the first was there, and a gain
		// map once it had gone: a second scrub of the same kind found it.
		$map = $this->gainMap();
		$faults = [];
		foreach ([
			'both plain' => [$this->box(TJXL::GainMapBox, $map), $this->box(TJXL::GainMapBox, $map)],
			'the first compressed' => [$this->compressed(TJXL::GainMapBox, $map), $this->box(TJXL::GainMapBox, $map)],
		] as $what => $maps) {
			$jxl = TJXLWithStandInBrotli::fromString($this->container(...$maps));
			$jxl->setRemoveGainMap(true);
			$found = [array_keys($jxl->getUnreadData()), $jxl->clearPrivateData(TPrivacyCategory::UnknownBlock), $jxl->clearPrivateData(TPrivacyCategory::UnreadCarrier), $jxl->clearPrivateData()];
			if ($found !== [[TJXL::GainMap], 0, 1, 0] || $jxl->toBinary() !== $this->container()) {
				$faults[$what] = $found;
			}
		}
		self::assertSame([], $faults);
	}

	public function testAGainMapIsHeldToTheFormOfOne(): void
	{
		$good = $this->box(TJXL::GainMapBox, $this->gainMap());
		$map = $this->gainMap();
		$faults = [];
		foreach ([
			'text' => 'SECRET-map',
			'nothing' => '',
			'another version' => "\x01" . substr($map, 1),
			'numbers that run past the end' => "\0\xFF\xFF" . substr($map, 3),
			'a length cut off' => substr($map, 0, 10),
			'no codestream after the profile' => substr($map, 0, 1 + 6 + 1 + 4 + 7) . 'SECRET',
			'a codestream that states no size' => substr($map, 0, 1 + 6 + 1 + 4 + 7) . TJXL::CodestreamSignature,
		] as $what => $payload) {
			$jxl = TJXL::fromString($this->container($this->box(TJXL::GainMapBox, $payload), $good));
			$report = $jxl->getUnreadData();
			$removed = $jxl->clearPrivateData();
			// The one that is no map goes, and the one after it is the file's.
			if (array_keys($report) !== ['boxes of unknown purpose', TJXL::GainMap] || $removed !== 1 || $jxl->toBinary() !== $this->container($good)) {
				$faults[] = $what;
			}
		}
		self::assertSame([], $faults);

		// A file has one: a second is of unknown purpose.
		$jxl = TJXL::fromString($this->container($good, $good));
		self::assertSame(1, $jxl->clearPrivateData());
		self::assertSame($this->container($good), $jxl->toBinary());
	}

	public function testAnExifBoxThatDoesNotReadIsAnUnreadCarrier(): void
	{
		// The box opens with the offset of its block.  A block written with none, or bytes
		// that are no block, read as no Exif -- and were kept by a scrub of everything,
		// with every name in them.
		foreach (['a block with no offset before it' => $this->exif('SECRET-artist')->toBinary(), 'no block at all' => pack('N', 0) . 'SECRET-notablock'] as $what => $payload) {
			$jxl = TJXL::fromString($bytes = $this->container($this->box(TJXL::ExifBox, $payload)));
			self::assertNull($jxl->getEXIF(), $what);
			self::assertSame(['metadata boxes not read'], array_keys($jxl->getUnreadData()), $what);
			self::assertSame(0, $jxl->clearPrivateData(TPrivacyCategory::Author), $what);
			self::assertSame($bytes, $jxl->toBinary(), $what);
			self::assertSame(1, $jxl->clearPrivateData(), $what);
			self::assertSame($this->container(), $jxl->toBinary(), $what);
		}
	}

	public function testBytesBeforeTheExifBlockAreZeroedWhereTheyLie(): void
	{
		// The offset may be any number, and nothing defines what lies between it and the block.
		$block = $this->exif('A. Photographer')->toBinary();
		$bytes = $this->container($this->box(TJXL::ExifBox, pack('N', 13) . 'SECRET-prefix' . $block));
		$jxl = TJXL::fromString($bytes);
		self::assertSame('A. Photographer', $jxl->getEXIF()?->getValueByName('Artist'));
		self::assertSame(['bytes before the Exif block' => '1 run, 13 bytes: what the Exif box holds between its offset and the block'], $jxl->getUnreadData());
		self::assertSame(0, $jxl->clearPrivateData(TPrivacyCategory::Location));
		self::assertSame($bytes, $jxl->toBinary());
		self::assertSame(1, $jxl->clearPrivateData(TPrivacyCategory::UnknownBlock));
		self::assertSame($this->container($this->box(TJXL::ExifBox, pack('N', 13) . str_repeat("\0", 13) . $block)), $jxl->toBinary());
		self::assertSame('A. Photographer', $jxl->getEXIF()?->getValueByName('Artist'));
		self::assertSame([], $jxl->getUnreadData());

		// The signature of a JPEG segment, which some writers put there, says nothing.
		$signed = TJXL::fromString($this->container($this->box(TJXL::ExifBox, pack('N', 6) . TEXIF::ExifSignature . $block)));
		self::assertSame([], $signed->getUnreadData());
		// In a compressed box they are found the same, and the box is written plain.
		$packed = TJXLWithStandInBrotli::fromString($this->container($this->compressed(TJXL::ExifBox, pack('N', 13) . 'SECRET-prefix' . $block)));
		self::assertSame(1, $packed->clearPrivateData(TPrivacyCategory::UnknownBlock));
		self::assertSame($this->container($this->box(TJXL::ExifBox, pack('N', 13) . str_repeat("\0", 13) . $block)), $packed->toBinary());
	}

	public function testBytesBeforeTheBlockOfEveryExifBoxAreFound(): void
	{
		// Only the first Exif box was looked at.  What lay before the block of a second was
		// kept and said nothing of, until the first had gone: a second scrub then found it.
		$block = $this->exif('A. Photographer')->toBinary();
		$plain = $this->box(TJXL::ExifBox, pack('N', 0) . $block);
		$padded = fn (string $prefix): string => $this->box(TJXL::ExifBox, pack('N', strlen($prefix)) . $prefix . $block);
		$jxl = TJXLWithStandInBrotli::fromString($this->container($plain, $padded('SECRET-second'), $this->compressed(TJXL::ExifBox, pack('N', 12) . 'SECRET-third' . $block)));
		self::assertSame(['bytes before the Exif block' => '2 runs, 25 bytes: what the Exif box holds between its offset and the block'], $jxl->getUnreadData());
		self::assertSame(1, $jxl->clearPrivateData(TPrivacyCategory::UnknownBlock));
		self::assertSame($this->container($plain, $padded(str_repeat("\0", 13)), $padded(str_repeat("\0", 12))), $jxl->toBinary());
		self::assertSame([], $jxl->getUnreadData());

		// A first box that does not read goes whole, and the one after it is then the
		// first: with zeros before its block, or its name taken out of a block written
		// without the signature of a segment, which was read in a copy and not in the first.
		$bad = $this->box(TJXL::ExifBox, pack('N', 1) . $block);
		$signed = fn (string $artist): string => $this->box(TJXL::ExifBox, pack('N', 0) . TEXIF::ExifSignature . $this->exif($artist)->toBinary());
		$faults = [];
		foreach (['bytes before the block' => [$padded('SECRET-second'), TPrivacyCategory::Unread], 'a signature, cleaned' => [$signed('SECRET-artist'), TPrivacyCategory::All], 'a signature, kept' => [$signed('A. Photographer'), TPrivacyCategory::Unread]] as $what => [$second, $types]) {
			$jxl = TJXL::fromString($this->container($bad, $second));
			$jxl->clearPrivateData($types);
			$out = $jxl->toBinary();
			$again = TJXL::fromString($out);
			if (str_contains($out, 'SECRET') || $again->getEXIF() === null || $again->getUnreadData() !== [] || $again->clearPrivateData($types) !== 0) {
				$faults[] = $what;
			}
		}
		self::assertSame([], $faults);

		// A copy that is cleaned beside a first box that stays is written without the signature.
		$kept = new TEXIF();
		$kept->setSignature('');
		$kept->setValueByName('Orientation', 1);
		$first = $this->box(TJXL::ExifBox, pack('N', 0) . $kept->toBinary());
		$kept->setValueByName('Artist', 'SECRET-copy');
		$jxl = TJXL::fromString($this->container($first, $this->box(TJXL::ExifBox, pack('N', 0) . TEXIF::ExifSignature . $kept->toBinary())));
		self::assertSame(1, $jxl->clearPrivateData(TPrivacyCategory::Author));
		self::assertSame(bin2hex($this->container($first, $first)), bin2hex($jxl->toBinary()));

		// A box past the copies a scrub reads is an unread carrier, whole.
		$many = TJXLOfTwoCopies::fromString($this->container($plain, $plain, $plain, $padded('SECRET-fourth')));
		self::assertSame(['metadata boxes not read'], array_keys($many->getUnreadData()));
	}

	public function testBytesAfterTheLastBoxAreTrailingData(): void
	{
		$jxl = TJXL::fromString($this->container() . 'SECRET-appended');
		self::assertSame(15, $jxl->getTrailingLength());
		self::assertSame('SECRET-appended', $jxl->getTrailingData());
		self::assertSame(['data after the last box' => '15 bytes that are no box'], $jxl->getUnreadData());
		self::assertSame([], $jxl->getUnreadData(TPrivacyCategory::UnknownBlock | TPrivacyCategory::UnreadCarrier));
		self::assertSame(0, $jxl->clearPrivateData(TPrivacyCategory::Location));
		self::assertSame(1, $jxl->clearPrivateData(TPrivacyCategory::TrailingData));
		self::assertSame($this->container(), $jxl->toBinary());
		self::assertFalse($jxl->removeTrailingData());

		// Zeros are nothing, and are kept.
		$padded = TJXL::fromString($this->container() . "\0\0\0");
		self::assertSame(0, $padded->getTrailingLength());
		self::assertSame([], $padded->getUnreadData());
		self::assertTrue(TJXL::fromString($this->container() . 'x')->removeTrailingData());
	}

	public function testZerosAfterTheLastBoxAreNoBox(): void
	{
		// Eight zero bytes read as a box of no type that runs to the end of the file: a
		// file padded with zeros held a box of unknown purpose, which a scrub took out.
		$found = [];
		foreach (['zeros' => str_repeat("\0", 16), 'zeros and data' => str_repeat("\0", 16) . 'SECRET'] as $what => $tail) {
			$bytes = $this->container() . $tail;
			foreach (['whole' => TJXL::fromString($bytes), 'lazy' => TJXL::fromStreamLazy(TestIOHelper::dataResource($bytes))] as $how => $jxl) {
				$found["$what, $how"] = [count($jxl->getBoxes()), $jxl->getTrailingData() === $tail, $jxl->getUnreadData()];
			}
		}
		$trailing = [3, true, ['data after the last box' => '22 bytes that are no box']];
		self::assertSame(['zeros, whole' => [3, true, []], 'zeros, lazy' => [3, true, []], 'zeros and data, whole' => $trailing, 'zeros and data, lazy' => $trailing], $found);
	}

	public function testACodestreamBoxCutShortIsStillThePicture(): void
	{
		// A download that was cut off: the codestream box states more than there is.  Left
		// among the bytes that are no box, the picture was trailing data, and a scrub of
		// everything removed it.
		$bytes = $this->prologue() . pack('N', 4096) . TJXL::CodestreamBox . $this->realCodestream();
		$jxl = TJXL::fromString($bytes);
		self::assertSame([64, 48], [$jxl->getWidth(), $jxl->getHeight()]);
		self::assertSame($this->realCodestream(), $jxl->getCodestream());
		self::assertSame(0, $jxl->getTrailingLength());
		self::assertSame([], $jxl->getUnreadData());
		self::assertSame(0, $jxl->clearPrivateData());
		self::assertSame($bytes, $jxl->toBinary());

		// Metadata goes ahead of the codestream, so the box that is cut short stays last.
		$jxl->setXMP($this->xmp());
		$round = TJXL::fromString($jxl->toBinary());
		self::assertSame($this->xmp()->toPacketText(), $round->getXmpText());
		self::assertStringEndsWith(pack('N', 4096) . TJXL::CodestreamBox . $this->realCodestream(), $round->toBinary());
		// Nothing can be put after it.
		$this->expectException(TIOException::class);
		$this->expectExceptionMessage('Nothing can be written after the jxlc box');
		$jxl->setBoxes([...$jxl->getBoxes(), new TBMFFBox('free')]);
	}

	public function testAnExifBoxTheBudgetHasNoRoomToCleanIsAnUnreadCarrier(): void
	{
		// Read, parsed and written back beside the file, a block as long as the file held
		// more copies of itself than the budget has room for: one 15 MB long, with the
		// packet a Photoshop block inside it held, ran out of memory.
		$exif = new TEXIF();
		$exif->setSignature('');
		$exif->setValueByName('Artist', 'SECRET-artist');
		$block = pack('N', 0) . $exif->toBinary();
		$bytes = ContainerFixtures::jxl($this->box('Exif', $block), $this->box('Exif', $block));
		TImageFile::setMemoryBudget((strlen($bytes) + strlen($block)) * TImageFile::BudgetBytesPerFileByte - 1);
		TImageFile::setMaxParts(1000);
		try {
			$file = TJXL::fromString($bytes);
			self::assertNull($file->getEXIF());
			$unread = $file->getUnreadData();
			self::assertArrayHasKey('metadata boxes not read', $unread);
			self::assertSame(0, $file->clearPrivateData(TPrivacyCategory::Author));
			self::assertSame(2, substr_count($file->toBinary(), 'SECRET-artist'), 'neither copy is read, and neither is changed');
			$file->clearPrivateData();
			self::assertStringNotContainsString('SECRET', $file->toBinary());
		} finally {
			TImageFile::setMemoryBudget(null);
			TImageFile::setMaxParts(null);
		}
		self::assertSame('SECRET-artist', TJXL::fromString($bytes)->getEXIF()?->getValueByName('Artist'));
	}

	public function testTheFileIsNotHeldBesideItsBoxes(): void
	{
		// The boxes hold what they were read from: kept beside them, the file was one
		// more copy of every byte through every edit and write.
		$file = TJXL::fromString(ContainerFixtures::jxl());
		$file->setXmpText('<x:xmpmeta xmlns:x="adobe:ns:meta/"/>');
		self::assertSame($file->toBinary(), $file->getBytes());
		// A file read lazily is not held, and its media data is not read for it.
		$stream = fopen('php://memory', 'w+b');
		fwrite($stream, ContainerFixtures::jxl());
		rewind($stream);
		self::assertSame('', TJXL::fromStreamLazy($stream)->getBytes());
	}
}

/** The beginning of a stream, as the stand-in for the brotli extension gives it. */
function jxl_stand_in_begin(): \stdClass|false
{
	return new \stdClass();
}

/** A decoder that will not begin. */
function jxl_stand_in_refuse(): \stdClass|false
{
	return false;
}

/**
 * One byte of a stand-in stream: `!` is refused, `*` releases a burst, `^` one of `>`, `~` gives nothing,
 * `;` ends the stream and is itself, `|` ends it and gives nothing, any other is itself.
 * A stream that has ended gives nothing more, as the extension's does.
 * @param \stdClass $stream
 * @param string $byte
 */
function jxl_stand_in_add(\stdClass $stream, string $byte): string|false
{
	if (isset($stream->ended)) {
		return '';
	}
	if ($byte === ';' || $byte === '|') {
		$stream->ended = true;
	}
	return match ($byte) {
		'!' => false,
		'*' => str_repeat('x', 4096),
		'^' => str_repeat('>', 4096),
		'~', '|' => '',
		default => $byte,
	};
}

/**
 * A whole stand-in stream: the payload in hexadecimal, `^` a run of `x`, up to the byte that ends it.  What
 * follows that byte is not read, and bytes without one are no whole stream.
 * @param string $data
 */
function jxl_stand_in_whole(string $data): string|false
{
	$end = strcspn($data, ';|');
	return $end < strlen($data) ? hex2bin(strtr(substr($data, 0, $end), ['*' => '', '~' => '', '^' => str_repeat('78', 4096)])) : false;
}

/**
 * A whole stand-in stream that is its bytes as they are, each burst written out.
 * @param string $data
 */
function jxl_stand_in_literal(string $data): string|false
{
	$end = strpos($data, ';');
	return $end === false ? false : strtr(substr($data, 0, $end), ['*' => str_repeat('x', 4096), '^' => str_repeat('>', 4096)]);
}

/**
 * A JPEG XL whose compressed boxes are opened by a stand-in for the brotli extension, so
 * that the reading is tested where the extension is not loaded.
 */
class TJXLWithStandInBrotli extends TJXL
{
	public const BrotliFunctions = ['jxl_stand_in_begin', 'jxl_stand_in_add', 'jxl_stand_in_whole'];
}

/** The class as it behaves on an installation without the brotli extension. */
class TJXLWithoutBrotli extends TJXLWithStandInBrotli
{
	protected function hasBrotli(): bool
	{
		return false;
	}
}

/** The class where the extension will not begin a stream. */
class TJXLWithRefusingBrotli extends TJXLWithStandInBrotli
{
	public const BrotliFunctions = ['jxl_stand_in_refuse', 'jxl_stand_in_add', 'jxl_stand_in_whole'];
}

/** The class, counting how often it finds which of its compressed boxes open. */
class TJXLCountingJudgements extends TJXLWithStandInBrotli
{
	public static int $judgements = 0;

	protected function judgeBoxes(): array
	{
		self::$judgements++;
		return parent::judgeBoxes();
	}
}

/** The class, counting the compressed boxes it measures. */
class TJXLCountingMeasurements extends TJXLWithStandInBrotli
{
	public static int $measured = 0;

	protected function inflateBrotli(string $data, int $ceiling): array
	{
		self::$measured++;
		return parent::inflateBrotli($data, $ceiling);
	}

	/** Runs what is given as a scrub or a report runs. */
	public function pass(\Closure $work): mixed
	{
		return $this->holdInPass($work);
	}
}

/** The class where no more than two compressed boxes of a file are measured. */
class TJXLMeasuringTwoBoxes extends TJXLWithStandInBrotli
{
	public const MaxOpenedBoxes = 2;
}

/** A packet, counting how often one is read. */
class TXMPCountingReads extends TXMP
{
	public static int $read = 0;

	public static function parse(string $xml, ?int $held = null): false|static
	{
		self::$read++;
		return parent::parse($xml, $held);
	}
}

/** The class with packets that count how often they are read. */
class TJXLCountingPackets extends TJXLWithStandInBrotli
{
	public const XmpClass = TXMPCountingReads::class;
}

/** The class with streams that are their bytes as they are, but for the one that releases a burst. */
class TJXLWithBursts extends TJXL
{
	public const BrotliFunctions = ['jxl_stand_in_begin', 'jxl_stand_in_add', 'jxl_stand_in_literal'];
}

/** A JPEG XL with bursts, of which a scrub reads two copies beside the first. */
class TJXLWithBurstsOfTwoCopies extends TJXLWithBursts
{
	public const MaxFurtherCopies = 2;
}

/** A JPEG XL with bursts, opened under a memory budget that has no room for what one byte of a true stream may give. */
class TJXLWithBurstsUnderAnyBudget extends TJXLWithBursts
{
	protected function getBrotliRefusal(): ?string
	{
		return null;
	}
}

/** A JPEG XL with bursts whose scrub can be refused at its end, and that says what it holds. */
class TJXLWithBurstsRefusing extends TJXLWithBursts
{
	public bool $refuses = false;
	public int $atTheEnd = 0;

	public function held(): int
	{
		return $this->getHeldSize();
	}

	protected function clearFormatPrivateData(int $types): int
	{
		$this->atTheEnd = $this->getHeldSize();
		return $this->refuses ? throw new \LogicException('refused') : parent::clearFormatPrivateData($types);
	}
}

/**
 * A whole stand-in stream of either kind: a packet as it is, and anything else in hexadecimal.
 * @param string $data
 */
function jxl_stand_in_either(string $data): string|false
{
	return str_starts_with($data, '<') ? jxl_stand_in_literal($data) : jxl_stand_in_whole($data);
}

/** The class with compressed boxes of either kind of stand-in stream. */
class TJXLWithRuns extends TJXL
{
	public const BrotliFunctions = ['jxl_stand_in_begin', 'jxl_stand_in_add', 'jxl_stand_in_either'];
}

/** A box, counting how often one is asked for its pieces. */
class TBMFFBoxCountingPieces extends TBMFFBox
{
	public static int $made = 0;

	public function toPieces(): array
	{
		self::$made++;
		return parent::toPieces();
	}
}

/** The class with boxes that count how often they are asked for their pieces. */
class TJXLCountingLengths extends TJXL
{
	public const BoxClass = TBMFFBoxCountingPieces::class;
}

/** The class where a scrub reads two second copies of a carrier and no more. */
class TJXLOfTwoCopies extends TJXL
{
	public const MaxFurtherCopies = 2;
}
