<?php

use Prado\Exceptions\TInvalidDataTypeException;
use Prado\Exceptions\TInvalidDataValueException;
use Prado\Exceptions\TIOException;
use Prado\IO\Image\TImageChunk;
use Prado\IO\Image\TImageFile;
use Prado\IO\Image\Meta\TEXIF;
use Prado\IO\Image\Meta\TIPTC;
use Prado\IO\Image\Meta\TXMP;
use Prado\IO\Image\PNG\TAPNGFrame;
use Prado\IO\Image\PNG\TPNGChunkType;
use Prado\IO\Image\TPNG;
use Prado\IO\Image\TPrivacyCategory;

/**
 * What writing to a PNG leaves in it: where a chunk is put, the form a carrier is written
 * in, the animation that is rebuilt, and the file a lazy read writes -- which is the file
 * the reader of a whole one writes, for every file.  Every file is built here, chunk by
 * chunk.
 */
class TPNGWritingTest extends PHPUnit\Framework\TestCase
{
	/** The image data of a picture of one grey pixel: a filter byte and the pixel, deflated. */
	private const Idat = "\x78\x9c\x63\x60\x00\x00\x00\x02\x00\x01";

	/** @var string The memory limit the test was started under. */
	private string $_memoryLimit;

	protected function setUp(): void
	{
		// The ceilings follow the memory limit, so each test starts from none.
		$this->_memoryLimit = (string) ini_set('memory_limit', '-1');
	}

	protected function tearDown(): void
	{
		TImageFile::setMemoryBudget(null);
		TImageFile::setMaxFileSize(null);
		TPNG::setMaxInflatedSize(null);
		ini_set('memory_limit', $this->_memoryLimit);
	}

	private static function chunk(string $type, string $data): string
	{
		return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
	}

	/**
	 * Builds a PNG of one grey pixel.
	 * @param string $chunks The chunks between the header and the image data.
	 * @param string $after The chunks between the image data and the end.
	 * @param ?string $idat The image data chunks, or null for the picture's own.
	 * @return string The PNG bytes.
	 */
	private static function png(string $chunks = '', string $after = '', ?string $idat = null): string
	{
		return "\x89PNG\r\n\x1A\n" . self::chunk('IHDR', pack('NNCCCCC', 1, 1, 8, 0, 0, 0, 0)) . $chunks
			. ($idat ?? self::chunk('IDAT', self::Idat)) . $after . self::chunk('IEND', '');
	}

	private static function text(string $keyword, string $text): string
	{
		return self::chunk('tEXt', $keyword . "\0" . $text);
	}

	/** The text of a raw profile as ImageMagick writes one. */
	private static function profile(string $name, string $bytes): string
	{
		return "\n" . $name . "\n" . sprintf('%8d', strlen($bytes)) . "\n" . rtrim(chunk_split(bin2hex($bytes), 72, "\n"), "\n") . "\n";
	}

	private static function exif(string $artist): string
	{
		$exif = new TEXIF();
		$exif->setValueByName('Artist', $artist);
		$exif->setValueByName('Orientation', 1);
		$exif->setSignature('');
		return $exif->toBinary();
	}

	private static function packet(string $creator = ''): string
	{
		$xmp = new TXMP();
		$xmp->setProperty(TXMP::NS_TIFF, 'Orientation', '1');
		if ($creator !== '') {
			$xmp->setProperty(TXMP::NS_DC, 'creator', [$creator]);
		}
		return $xmp->toPacketText();
	}

	private static function iptc(string $byline): TIPTC
	{
		$block = "\x1C\x02\x50" . pack('n', strlen($byline)) . $byline;
		$iptc = TIPTC::parse($block);
		self::assertInstanceOf(TIPTC::class, $iptc);
		return $iptc;
	}

	private static function control(int $sequence, int $width = 1, int $height = 1): string
	{
		return self::chunk('fcTL', pack('NNNNNnnCC', $sequence, $width, $height, 0, 0, 1, 10, 0, 0));
	}

	private static function frameData(int $sequence, string $bytes): string
	{
		return self::chunk('fdAT', pack('N', $sequence) . $bytes);
	}

	/** @return string[] The types of the chunks, in order. */
	private static function types(TPNG $png): array
	{
		return array_map(static fn (TImageChunk $chunk): string => $chunk->getType(), $png->getChunks());
	}

	/** What a file written to a stream holds. */
	private static function streamed(TPNG $png): string
	{
		$target = TestIOHelper::memoryResource();
		$written = $png->streamTo($target);
		$bytes = TestIOHelper::contents($target);
		self::assertSame(strlen($bytes), $written);
		return $bytes;
	}

	// ─── Where a chunk is put ────────────────────────────────────────────────

	public function testAChunkThatGoesByThePaletteIsPutAfterIt()
	{
		// A text chunk may stand before the palette, and ranks after the chunks that must
		// follow it: placed before the first chunk that ranks with it or after, the
		// transparency came before the palette it indexes.
		$png = TPNG::fromString(self::png(self::text('Comment', 'before') . self::chunk('PLTE', "\0\0\0\xFF\xFF\xFF")));
		$png->setChunk(new TImageChunk(TPNGChunkType::Transparency, 1, 0, "\0"));
		$png->setChunk(new TImageChunk(TPNGChunkType::BackgroundColor, 1, 0, "\1"));
		$png->setChunk(new TImageChunk(TPNGChunkType::Histogram, 4, 0, "\0\1\0\1"));
		self::assertSame(['IHDR', 'tEXt', 'PLTE', 'bKGD', 'hIST', 'tRNS', 'IDAT', 'IEND'], self::types($png));
		// A chunk that does not go by the palette is put where the order has it, as before.
		$png->setChunk(new TImageChunk(TPNGChunkType::Gamma, 4, 0, pack('N', 45455)));
		self::assertSame(['IHDR', 'gAMA', 'tEXt', 'PLTE', 'bKGD', 'hIST', 'tRNS', 'IDAT', 'IEND'], self::types($png));
		// And in a picture with no palette the transparency has none to follow.
		$png = TPNG::fromString(self::png(self::text('Comment', 'before')));
		$png->setChunk(new TImageChunk(TPNGChunkType::Transparency, 2, 0, "\0\0"));
		self::assertSame(['IHDR', 'tRNS', 'tEXt', 'IDAT', 'IEND'], self::types($png));
		// A file that ends before any chunk that ranks with it takes the chunk at its end.
		$png = TPNG::fromString(substr(self::png(), 0, 33));
		$png->setChunk(new TImageChunk(TPNGChunkType::Gamma, 4, 0, pack('N', 45455)));
		self::assertSame(['IHDR', 'gAMA'], self::types($png));
	}

	public function testAChunkListThatHoldsSomethingElseIsRefusedByItsName()
	{
		$png = TPNG::fromString(self::png());
		try {
			$png->setChunks([new \stdClass()]);
			self::fail('a list of something else was taken');
		} catch (TInvalidDataTypeException $e) {
			self::assertSame('A PNG chunk list holds a stdClass; every entry must be a TImageChunk.', $e->getMessage());
		}
		self::assertSame(['IHDR', 'IDAT', 'IEND'], self::types($png));
	}

	public function testAChunkTypeIsFourBytes()
	{
		// A type of three bytes or five was written as it was, and every byte after it read
		// as other chunks: the picture did not decode.
		$png = TPNG::fromString(self::png());
		$refused = 0;
		foreach (['abc', 'abcde', ''] as $type) {
			try {
				$png->setChunk(new TImageChunk($type, 4, 0, 'data'));
			} catch (TInvalidDataValueException) {
				$refused++;
			}
		}
		self::assertSame(3, $refused);
		self::assertSame(self::png(), $png->toBinary());
	}

	// ─── The form a carrier is written in ────────────────────────────────────

	public function testSettingAnExifBlockLeavesNoSecondOne()
	{
		$png = TPNG::fromString(self::png(
			self::chunk('eXIf', self::exif('SECRET-first')) . self::text('Comment', 'between') . self::chunk('eXIf', self::exif('SECRET-second')),
		));
		$exif = $png->getEXIF();
		$exif->setValueByName('Artist', 'someone else');
		$png->setEXIF($exif);
		self::assertSame(['IHDR', 'eXIf', 'tEXt', 'IDAT', 'IEND'], self::types($png));
		self::assertStringNotContainsString('SECRET-', $png->toBinary());
		$png->setEXIF(null);
		self::assertSame(['IHDR', 'tEXt', 'IDAT', 'IEND'], self::types($png));

		// A scrub cleans the second where it lies, and both stay.
		$png = TPNG::fromString(self::png(self::chunk('eXIf', self::exif('SECRET-first')) . self::chunk('eXIf', self::exif('SECRET-second'))));
		self::assertSame(2, $png->clearPrivateData(TPrivacyCategory::Author));
		self::assertSame(['IHDR', 'eXIf', 'eXIf', 'IDAT', 'IEND'], self::types($png));
		self::assertStringNotContainsString('SECRET-', $png->toBinary());
		self::assertSame(0, $png->clearPrivateData(TPrivacyCategory::Author));
	}

	public function testAProfileIsRemovedForWhatItHoldsAndNotForTheFirstOfItsKeyword()
	{
		// An APP1 profile holds either carrier.  Judged by the first of the keyword, writing
		// a packet removed the Exif block in the profile after it, and the packet stayed
		// that stood after an Exif block.
		$app1 = static fn (string $bytes): string => self::text('Raw profile type APP1', self::profile('APP1', $bytes));
		$exif = $app1(TEXIF::ExifSignature . self::exif('KEEP-artist'));
		$packet = $app1(\Prado\IO\Image\TJPEG::XMP_IDENTIFIER . self::packet('SECRET-creator'));
		$png = TPNG::fromString(self::png($packet . $exif));
		$png->setXMP(new TXMP());
		self::assertSame('KEEP-artist', TPNG::fromString($png->toBinary())->getEXIF()->getValueByName('Artist'));
		self::assertStringNotContainsString('SECRET-', $png->toBinary());
		$png = TPNG::fromString(self::png($exif . $packet));
		$png->setXMP(null);
		self::assertStringNotContainsString('SECRET-', $png->toBinary());
		self::assertSame('KEEP-artist', TPNG::fromString($png->toBinary())->getEXIF()->getValueByName('Artist'));
		$png->setEXIF(null);
		self::assertSame(['IHDR', 'IDAT', 'IEND'], self::types($png));
	}

	public function testTheProfilesTakenApartAreDecodedUpToOneInflationCeiling()
	{
		TestExtensions::requireZlib();
		// Each APP1 profile is decoded to know what it holds, in the order they stand, and
		// all of them together inflate to no more than the ceiling: a profile past it is not
		// known to hold the packet and stays, a copy a scrub cleans where it lies.
		$app1 = static fn (string $bytes): string => self::chunk('zTXt', "Raw profile type APP1\0\0" . gzcompress(self::profile('APP1', $bytes)));
		$packet = $app1(\Prado\IO\Image\TJPEG::XMP_IDENTIFIER . self::packet('SECRET-creator'));
		TPNG::setMaxInflatedSize(strlen(self::profile('APP1', \Prado\IO\Image\TJPEG::XMP_IDENTIFIER . self::packet('SECRET-creator'))));
		$png = TPNG::fromString(self::png($app1(TEXIF::ExifSignature . self::exif('KEEP-artist')) . $packet . $packet . $packet));
		$png->setXMP(null);
		self::assertSame(['IHDR', 'zTXt', 'zTXt', 'IDAT', 'IEND'], self::types($png));
		self::assertSame(2, $png->clearPrivateData(TPrivacyCategory::Author), 'the artist, and the creator in the copy');
		$texts = array_map(static fn (TImageChunk $chunk): string => (string) @gzuncompress(substr($chunk->getData(), 23)), $png->getChunks());
		self::assertStringNotContainsString('SECRET-', implode('', $texts));
	}

	public function testACompressedPacketIsWrittenBackCompressed()
	{
		TestExtensions::requireZlib();
		$packet = self::packet('SECRET-author');
		$chunk = self::chunk('iTXt', TPNG::XmpKeyword . "\0\1\0\0\0" . gzcompress($packet));
		$png = TPNG::fromString(self::png($chunk));
		self::assertSame(1, $png->clearPrivateData(TPrivacyCategory::Author));
		$data = $png->getChunk(TPNGChunkType::InternationalText)->getData();
		self::assertSame("\1", $data[strlen(TPNG::XmpKeyword) + 1]);
		self::assertLessThan(strlen($chunk), strlen($data), 'a packet is mostly padding: plain, the chunk was many times the one it replaced');
		self::assertStringNotContainsString('SECRET-author', (string) $png->getXmpText());
		self::assertNotNull($png->getXMP());
		// One that was plain stays plain, and so does one the file did not have.
		$png = TPNG::fromString(self::png(self::chunk('iTXt', TPNG::XmpKeyword . "\0\0\0\0\0" . $packet)));
		$png->setXmpText(self::packet());
		self::assertSame("\0", $png->getChunk(TPNGChunkType::InternationalText)->getData()[strlen(TPNG::XmpKeyword) + 1]);
		$png = TPNG::fromString(self::png());
		$png->setXmpText($packet);
		self::assertSame(TPNG::XmpKeyword . "\0\0\0\0\0" . $packet, $png->getChunk(TPNGChunkType::InternationalText)->getData());
		$png->setXmpText(null);
		self::assertSame(['IHDR', 'IDAT', 'IEND'], self::types($png));
	}

	public function testARecordSetThatCannotBeWrittenLeavesTheFileAsItWas()
	{
		TestExtensions::requireZlib();
		// Without ext-zlib a compressed profile is not read, and the chunk that would take
		// its place cannot be deflated: the write is refused before anything goes.
		$bare = self::text(TPNG::IptcKeyword, self::profile('iptc', "\x1C\x02\x50\x00\x0CSECRET-first"));
		$bytes = self::png(self::chunk('zTXt', TPNG::IrbKeyword . "\0\0" . gzcompress(self::profile('8bim', '8BIM' . "\x03\xED\0\0" . pack('N', 16) . str_repeat("\0", 16)))));
		$png = TPngWritingNoZlib::fromString($bytes);
		try {
			$png->setIPTC(self::iptc('someone'));
			self::fail('a chunk that could not be deflated was written');
		} catch (TIOException $e) {
			self::assertStringContainsString('zlib', $e->getMessage());
		}
		self::assertSame($bytes, $png->toBinary());

		// A record set in a profile that is plain text is written back there, plain: the
		// profile used to go first and the write be refused after, which left the file with
		// neither.
		$png = TPngWritingNoZlib::fromString(self::png($bare));
		self::assertSame(['SECRET-first'], $png->getIPTC()->itemAt('2#080'));
		$png->setIPTC(self::iptc('someone'));
		self::assertSame(['IHDR', 'tEXt', 'IDAT', 'IEND'], self::types($png));
		self::assertStringStartsWith(TPNG::IptcKeyword . "\0", $png->getChunk(TPNGChunkType::Text)->getData());
		self::assertSame(['someone'], TPNG::fromString($png->toBinary())->getIPTC()->itemAt('2#080'));
		// A file with neither has no form to follow, and the chunk is deflated: refused.
		$png = TPngWritingNoZlib::fromString(self::png());
		try {
			$png->setIPTC(self::iptc('someone'));
			self::fail('a chunk that could not be deflated was written');
		} catch (TIOException $e) {
			self::assertSame(self::png(), $png->toBinary());
		}
		// With zlib that chunk is deflated, and a plain one stays plain.
		$png = TPNG::fromString(self::png());
		$png->setIPTC(self::iptc('someone'));
		self::assertSame(['IHDR', 'zTXt', 'IDAT', 'IEND'], self::types($png));
		$png->setIPTC(self::iptc('someone else'));
		self::assertSame(['IHDR', 'zTXt', 'IDAT', 'IEND'], self::types($png));
		$png->setIPTC(null);
		self::assertSame(['IHDR', 'IDAT', 'IEND'], self::types($png));
		$png = TPNG::fromString(self::png($bare));
		$png->setIPTC(null);
		self::assertSame(['IHDR', 'IDAT', 'IEND'], self::types($png));
	}

	public function testReEncodingThePictureKeepsEveryCarriedChunkInItsOrder()
	{
		TestGraphics::requireGd();
		$chunks = self::chunk('gAMA', pack('N', 45455)) . self::chunk('pHYs', pack('NNC', 2835, 2835, 1));
		$expected = [];
		for ($i = 0; $i < 300; $i++) {
			// Two of every keyword: each is kept, and none takes the other's place.
			$chunks .= self::text('Note' . ($i % 150), "text $i");
			$expected[] = 'Note' . ($i % 150) . "\0text $i";
		}
		$chunks .= self::chunk('eXIf', self::exif('KEEP-artist'));
		$png = TPNG::fromString(self::png($chunks, self::text('Last', 'after the image data')));
		$expected[] = "Last\0after the image data";
		$image = imagecreatetruecolor(3, 2);
		$png->setImage($image);
		$round = TPNG::fromString($png->toBinary());
		self::assertSame([3, 2], [$round->getWidth(), $round->getHeight()]);
		$texts = [];
		foreach ($round->getChunks() as $chunk) {
			if ($chunk->getType() === TPNGChunkType::Text) {
				$texts[] = $chunk->getData();
			}
		}
		self::assertSame($expected, $texts);
		self::assertSame(pack('N', 45455), $round->getChunk(TPNGChunkType::Gamma)->getData(), 'the file\'s own, where the encoder wrote one too');
		self::assertCount(1, array_keys(self::types($round), 'gAMA', true));
		self::assertCount(1, array_keys(self::types($round), 'pHYs', true));
		self::assertSame('KEEP-artist', $round->getEXIF()->getValueByName('Artist'));
		$types = self::types($round);
		self::assertSame('IEND', end($types));
		self::assertLessThan(array_search('IDAT', $types, true), array_search('eXIf', $types, true));
		self::assertNotFalse($round->getImage());
	}

	public function testReEncodingThePictureKeepsACarrierReadFromADraftChunk()
	{
		TestGraphics::requireGd();
		// The Exif block and the packet the getters read from the chunks of the drafts
		// before the standard are carried as the standard's chunks; they were dropped, and
		// so were the chunks that say how the colors of a picture are coded.
		$png = TPNG::fromString(self::png(
			self::chunk('cICP', "\x09\x10\x00\x01") . self::chunk('exIf', self::exif('KEEP-artist')) . self::chunk('tXMP', self::packet('KEEP-creator')),
		));
		$png->setImage(imagecreatetruecolor(3, 2));
		$round = TPNG::fromString($png->toBinary());
		self::assertSame('KEEP-artist', $round->getEXIF()?->getValueByName('Artist'));
		self::assertStringContainsString('KEEP-creator', (string) $round->getXmpText());
		self::assertSame("\x09\x10\x00\x01", $round->getChunk('cICP')?->getData());
		self::assertSame([], array_intersect(['exIf', 'tXMP'], self::types($round)));
	}

	public function testAnExifChunkIsWrittenWithoutTheSignatureOfAJpegSegment()
	{
		TestGraphics::requireGd();
		// An `eXIf` chunk is read past the signature of a JPEG segment some writers put
		// before the block, and is written without it: carried into a new picture as it
		// was read, the block kept it, and ExifTool called it improper.  So is a copy a
		// scrub cleans where it lies.
		$signed = static fn (string $artist): string => self::chunk('eXIf', "Exif\0\0" . self::exif($artist));
		$png = TPNG::fromString(self::png($signed('KEEP-artist')));
		$png->setImage(imagecreatetruecolor(3, 2));
		$round = TPNG::fromString($png->toBinary());
		self::assertSame(self::exif('KEEP-artist'), $round->getChunk('eXIf')?->getData());
		self::assertSame('KEEP-artist', $round->getEXIF()?->getValueByName('Artist'));
		$png = TPNG::fromString(self::png($signed('SECRET-artist') . $signed('SECRET-copy')));
		self::assertSame(2, $png->clearPrivateData(TPrivacyCategory::Author));
		$written = $png->toBinary();
		self::assertStringNotContainsString('SECRET', $written);
		self::assertStringNotContainsString("eXIfExif\0\0", $written);
		// A chunk that held the signature and nothing else, or nothing, holds no block, and
		// is not carried into a new picture: written empty, it was a chunk no report named.
		foreach (["Exif\0\0", ''] as $data) {
			$png = TPNG::fromString(self::png(self::chunk('eXIf', $data)));
			$png->setImage(imagecreatetruecolor(3, 2));
			self::assertNotContains('eXIf', self::types(TPNG::fromString($png->toBinary())));
		}
		// ExifTool, where it is installed, reads the chunk without a warning.
		$exiftool = trim((string) shell_exec('command -v exiftool 2>/dev/null'));
		if ($exiftool !== '') {
			$path = tempnam(sys_get_temp_dir(), 'png') . '.png';
			try {
				file_put_contents($path, $round->toBinary());
				self::assertStringNotContainsString('Improper', (string) shell_exec(escapeshellarg($exiftool) . ' -validate -warning -a ' . escapeshellarg($path) . ' 2>&1'));
			} finally {
				@unlink($path);
				@unlink(substr($path, 0, -4));
			}
		}
	}

	public function testThePictureIsTheOneTheFileWouldBeWrittenWith()
	{
		TestExtensions::requireZlib();
		TestGraphics::requireGd();
		// The picture was decoded from the bytes the file was read from, before any edit
		// since: a palette set through setChunk() was not in it.
		$indexes = gzcompress(str_repeat("\0\0\1", 2));
		$png = TPNG::fromString("\x89PNG\r\n\x1A\n" . self::chunk('IHDR', pack('NNCCCCC', 2, 2, 8, 3, 0, 0, 0))
			. self::chunk('PLTE', "\xFF\0\0\0\0\xFF") . self::chunk('IDAT', $indexes) . self::chunk('IEND', ''));
		$png->setChunk(new TImageChunk('PLTE', 6, 0, "\0\xFF\0\xFF\xFF\xFF"));
		$image = $png->getImage();
		self::assertInstanceOf(\GdImage::class, $image);
		self::assertSame([0, 255, 0], array_values(array_slice(imagecolorsforindex($image, imagecolorat($image, 0, 0)), 0, 3)));
	}

	// ─── The animation that is rebuilt ───────────────────────────────────────

	public function testADefaultImageKeptApartFromTheFramesIsKept()
	{
		$animation = self::chunk('acTL', pack('NN', 1, 0));
		$bytes = self::png($animation, self::control(0) . self::frameData(1, self::Idat));
		$png = TPNG::fromString($bytes);
		self::assertTrue($png->getHasSeparateDefaultImage());
		$frames = $png->getApngFrames();
		self::assertCount(1, $frames);
		self::assertFalse($frames[0]->getIsDefault());
		// Rebuilt from its own frames the animation is the one it was: the image a viewer
		// that plays no animation shows used to be replaced by the first frame.
		$png->setApngFrames($frames);
		self::assertSame($bytes, $png->toBinary());
		$frames[] = clone $frames[0];
		$png->setApngFrames($frames, 3);
		self::assertSame(['IHDR', 'acTL', 'IDAT', 'fcTL', 'fdAT', 'fcTL', 'fdAT', 'IEND'], self::types($png));
		self::assertSame([2, 3], [$png->getFrameCount(), $png->getPlayCount()]);
		self::assertTrue($png->getHasSeparateDefaultImage());
		$sequence = [];
		foreach ($png->getChunks() as $chunk) {
			if (in_array($chunk->getType(), ['fcTL', 'fdAT'], true)) {
				$sequence[] = unpack('N', $chunk->getData())[1];
			}
		}
		self::assertSame([0, 1, 2, 3], $sequence);

		// The canvas is that image's size, so a frame that does not lie within it is
		// refused, and nothing is changed.
		$before = $png->toBinary();
		$wide = new TAPNGFrame();
		$wide->setWidth(2);
		$wide->setHeight(1);
		$wide->setData(self::Idat);
		try {
			$png->setApngFrames([$wide]);
			self::fail('a frame past the default image was taken');
		} catch (TInvalidDataValueException $e) {
			self::assertSame('The frames reach 2 by 1 pixels, past the 1 by 1 of the default image this animation keeps apart from them; remove that image first to have the first frame take its place.', $e->getMessage());
		}
		$tall = clone $wide;
		$tall->setWidth(1);
		$tall->setYOffset(1);
		try {
			$png->setApngFrames([$tall]);
			self::fail('a frame past the default image was taken');
		} catch (TInvalidDataValueException $e) {
			self::assertStringStartsWith('The frames reach 1 by 2 pixels', $e->getMessage());
		}
		self::assertSame($before, $png->toBinary());
		// With that image removed the first frame takes its place, as in a still picture.
		$png->removeChunk(TPNGChunkType::ImageData);
		self::assertFalse($png->getHasSeparateDefaultImage());
		$png->setApngFrames([$wide]);
		self::assertSame(['IHDR', 'acTL', 'fcTL', 'IDAT', 'IEND'], self::types($png));
		self::assertSame([2, 1], [$png->getWidth(), $png->getHeight()]);
		self::assertFalse($png->getHasSeparateDefaultImage());

		// A still picture keeps none apart, nor does an animation whose first frame is its
		// default image.
		self::assertFalse(TPNG::fromString(self::png())->getHasSeparateDefaultImage());
		self::assertFalse(TPNG::fromString(self::png($animation . self::control(0)))->getHasSeparateDefaultImage());
	}

	public function testAFrameIsReadFromItsOwnChunks()
	{
		$animation = self::chunk('acTL', pack('NN', 3, 0));
		$png = TPNG::fromString(self::png(
			$animation . self::control(0),
			self::control(1) . self::frameData(2, 'second-') . self::frameData(3, 'frame') . self::control(4) . self::frameData(5, 'third'),
		));
		$frames = $png->getApngFrames();
		self::assertSame([self::Idat, 'second-frame', 'third'], array_map(static fn (TAPNGFrame $frame): string => $frame->getData(), $frames));
		self::assertSame([true, false, false], array_map(static fn (TAPNGFrame $frame): bool => $frame->getIsDefault(), $frames));
		// Asked for one frame, the image data of that one alone is joined.
		TestGraphics::requireLibrary();
		$probe = TPngFrameProbe::fromString($png->toBinary());
		$probe->getApngFrameImage(1);
		self::assertSame('second-frame', $probe->asked->getData());
		$probe->getApngFrameImage(0);
		self::assertSame(self::Idat, $probe->asked->getData());
		self::expectException(TIOException::class);
		$probe->getApngFrameImage(3);
	}

	// ─── A file that was opened lazily ───────────────────────────────────────

	public function testALazyReadReadsNoImageDataToReadOrCleanTheMetadata()
	{
		$packet = self::packet('SECRET-author');
		$picture = str_repeat('KEEP-pixels ', 2000);
		$bytes = self::png(
			self::chunk('iTXt', TPNG::XmpKeyword . "\0\0\0\0\0" . $packet) . self::text('Author', 'SECRET-text'),
			'',
			self::chunk('IDAT', $picture),
		) . str_repeat('SECRET-appended ', 1500);
		$eager = TPNG::fromString($bytes);
		$eager->clearPrivateData(TPrivacyCategory::Author);

		// What may be read whole is less than the image data and less than what follows
		// the last chunk: reading either is refused, so nothing below read them.
		TImageFile::setMaxFileSize(strlen($packet) + 500);
		$source = TestIOHelper::dataResource($bytes);
		$png = TPNG::fromStreamLazy($source);
		self::assertSame($packet, $png->getXmpText());
		self::assertSame(['data after the end of the image'], array_keys($png->getUnreadData(TPrivacyCategory::UnreadCarrier | TPrivacyCategory::TrailingData)));
		self::assertSame(24000, $png->getTrailingLength());
		self::assertSame(2, $png->clearPrivateData(TPrivacyCategory::Author));
		self::assertSame($eager->toBinary(), self::streamed($png));
		foreach ([static fn () => $png->toBinary(), static fn () => $png->getImage(), static fn () => $png->getTrailingData(), static fn () => $png->getChunk(TPNGChunkType::ImageData)->getData()] as $read) {
			try {
				$read();
				self::fail('what was left in the source was read whole');
			} catch (TIOException $e) {
				self::assertStringContainsString('may be read whole', $e->getMessage());
			}
		}

		// A scrub of everything measures the image data a piece at a time, finds it is no
		// stream that inflates, and says so where zlib could have measured it.
		$report = $png->getUnreadData();
		self::assertSame(function_exists('inflate_init'), isset($report['image data not measured']));
		self::assertSame(1, $png->clearPrivateData());
		$eager->clearPrivateData();
		self::assertSame($eager->toBinary(), self::streamed($png));
		self::assertStringNotContainsString('SECRET-', self::streamed($png));
		fclose($source);
	}

	public function testImageDataPastTheEndOfThePictureIsCutWhereItWasLeft()
	{
		TestExtensions::requireZlib();
		$bytes = self::png('', '', self::chunk('IDAT', self::Idat . 'SECRET-tail') . self::chunk('IDAT', 'SECRET-second'));
		$eager = TPNG::fromString($bytes);
		$source = TestIOHelper::dataResource($bytes);
		$png = TPNG::fromStreamLazy($source);
		self::assertSame($eager->getUnreadData(), $png->getUnreadData());
		self::assertSame(1, $eager->clearPrivateData(TPrivacyCategory::UnknownBlock));
		self::assertStringStartsWith('2 chunks, 24 bytes', TPNG::fromStreamLazy($source)->getUnreadData()['image data after the end of the picture']);
		self::assertSame(1, $png->clearPrivateData(TPrivacyCategory::UnknownBlock));
		// The chunk the picture ends in is still in its source, and shorter.
		self::assertNotNull($png->getChunk(TPNGChunkType::ImageData)->getDeferredRange());
		self::assertSame(strlen(self::Idat), $png->getChunk(TPNGChunkType::ImageData)->getSize());
		self::assertSame(self::png(), self::streamed($png));
		self::assertSame(self::png(), $eager->toBinary());
		self::assertSame([], $png->getUnreadData());
		self::assertSame(0, $png->clearPrivateData());
		fclose($source);
	}

	public function testALazyReadGivesThePictureWhereTheFileMayBeReadWhole()
	{
		TestGraphics::requireLibrary();
		$bytes = self::png() . str_repeat('appended', 20);
		$png = TPNG::fromStreamLazy(TestIOHelper::dataResource($bytes));
		self::assertNotFalse($png->getImage(), 'answered as a picture that does not decode, the file was never asked for its image data');
		self::assertSame($bytes, $png->toBinary());
		TImageFile::setMaxFileSize(100);
		self::expectException(TIOException::class);
		$png->getImage();
	}

	public function testALazyReadOfAnAnimationRebuildsItFromItsSource()
	{
		$animation = self::chunk('acTL', pack('NN', 1, 0));
		$apart = self::png($animation, self::control(0) . self::frameData(1, self::Idat));
		$source = TestIOHelper::dataResource($apart);
		$png = TPNG::fromStreamLazy($source);
		$png->setApngFrames($png->getApngFrames());
		// The default image is still in its source, so the file is not composed for it.
		self::assertNotNull($png->getChunk(TPNGChunkType::ImageData)->getDeferredRange());
		self::assertSame($apart, self::streamed($png));
		self::assertSame($apart, $png->toBinary());

		// A default image that is the first frame is read for it, where it may be.
		$first = self::png($animation . self::control(0));
		$png = TPNG::fromStreamLazy(TestIOHelper::dataResource($first));
		$frames = $png->getApngFrames();
		self::assertSame(self::Idat, $frames[0]->getData());
		$png->setApngFrames($frames);
		self::assertSame($first, $png->toBinary());
		$long = self::png($animation . self::control(0), '', self::chunk('IDAT', str_repeat('p', 60)) . self::chunk('IDAT', str_repeat('q', 60)));
		$png = TPNG::fromStreamLazy(TestIOHelper::dataResource($long));
		TImageFile::setMaxFileSize(100);
		self::expectException(TIOException::class);
		$png->getApngFrames();
	}

	public function testTheLazyReaderAndTheReaderOfAWholeFileAgreeOnEveryFile()
	{
		// A small file with no carrier in it, and most of it only read and written: this is
		// a test of the two readers, and every variant of it is run under branch coverage too.
		$bytes = self::png(self::text('Author', 'someone') . self::chunk('prIv', 'private'), self::text('Comment', 'after'));
		$lengths = [];
		$parts = [strlen($bytes) + 8];
		for ($at = 8; $at < strlen($bytes); $at += 12 + $size) {
			$size = unpack('N', $bytes, $at)[1];
			// The bytes of a chunk's length, and a place in each part of it and after it.
			array_push($lengths, $at, $at + 1, $at + 2, $at + 3);
			array_push($parts, $at + 2, $at + 6, $at + 9, $at + 10 + $size, $at + 12 + $size);
		}
		$bytes .= 'appended';
		$variants = [];
		// Every length the file can be cut to, every byte of it put to its highest, and the
		// bytes of each chunk's length to the other two extremes as well.
		for ($length = 0; $length <= strlen($bytes); $length++) {
			$variants["cut to $length"] = [substr($bytes, 0, $length), in_array($length, $parts, true)];
		}
		for ($at = 0; $at < strlen($bytes); $at++) {
			foreach (in_array($at, $lengths, true) ? ["\xFF", "\x00", "\x7F"] : ["\xFF"] as $byte) {
				$variants["byte $at as " . bin2hex($byte)] = [substr_replace($bytes, $byte, $at, 1), false];
			}
		}
		$differing = [];
		foreach ($variants as $name => [$variant, $whole]) {
			$source = TestIOHelper::dataResource($variant);
			$outcomes = [];
			foreach ([static fn (): TPNG => TPNG::fromString($variant), static fn (): TPNG => TPNG::fromStreamLazy($source)] as $lazy => $open) {
				try {
					$png = $open();
					$outcome = [self::types($png), $png->getTrailingLength(), bin2hex($png->toBinary())];
					if ($lazy === 1 && bin2hex(self::streamed($png)) !== $outcome[2]) {
						// Written to a stream it is the same file.
						$differing[] = $name . ' (streamed)';
					}
					if ($whole) {
						// What it holds unread, and cleaned of everything it is the same file again.
						array_push($outcome, $png->getUnreadData(), $png->clearPrivateData(), bin2hex($png->toBinary()));
					}
				} catch (TIOException $e) {
					$outcome = [get_class($e), $e->getMessage()];
				}
				$outcomes[] = $outcome;
			}
			fclose($source);
			if ($outcomes[0] !== $outcomes[1]) {
				$differing[] = $name;
			}
		}
		self::assertSame([], $differing);
	}

	public function testAFileIsReadFromWhereItsStreamStands()
	{
		// A stream that is not at its start is read from its start, and one of memory that
		// a chunk reaches past is not sought past its end.
		$bytes = self::png(self::text('Author', 'someone'));
		$cut = substr($bytes, 0, -20);
		$source = TestIOHelper::memoryResource();
		fwrite($source, $cut);
		$png = TPNG::fromStreamLazy($source);
		self::assertSame(TPNG::fromString($cut)->toBinary(), self::streamed($png));
		self::assertSame(TPNG::fromString($cut)->toBinary(), $png->toBinary());
	}
}

/** A PNG on an installation without ext-zlib. */
class TPngWritingNoZlib extends TPNG
{
	protected function hasZlib(): bool
	{
		return false;
	}
}

/** A PNG that keeps the frame it was asked to make a picture of. */
class TPngFrameProbe extends TPNG
{
	/** @var ?TAPNGFrame The frame last handed to {@see frameToPng()}. */
	public ?TAPNGFrame $asked = null;

	protected function frameToPng(TAPNGFrame $frame): string
	{
		$this->asked = $frame;
		return parent::frameToPng($frame);
	}
}
