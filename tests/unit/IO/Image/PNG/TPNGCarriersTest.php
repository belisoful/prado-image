<?php

use Prado\Exceptions\TInvalidDataValueException;
use Prado\Exceptions\TIOException;
use Prado\IO\Image\TImageChunk;
use Prado\IO\Image\TImageFile;
use Prado\IO\Image\TImageGraphics;
use Prado\IO\Image\Meta\TEXIF;
use Prado\IO\Image\Meta\TXMP;
use Prado\IO\Image\TPhotoshopIRB;
use Prado\IO\Image\PNG\TPNGPaletteScan;
use Prado\IO\Image\TPNG;
use Prado\IO\Image\TPrivacyCategory;

/**
 * What a PNG's chunks hold and what a scrub does with each: the chunk a carrier is read
 * from, the copies beside it, what a chunk holds beside what it is defined to, the chunks
 * kept as the picture's, the keywords of its text, and where its image data ends.  Every
 * file is built here, chunk by chunk.
 */
class TPNGCarriersTest extends PHPUnit\Framework\TestCase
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

	/** Image data of the rows given, filter bytes and all, in a stream that is not compressed. */
	private static function stored(string $rows): string
	{
		return "\x78\x01\x01" . pack('v', strlen($rows)) . pack('v', ~strlen($rows) & 0xFFFF) . $rows . hash('adler32', $rows, true);
	}

	/**
	 * Builds a palette picture.
	 * @param int $width The pixels across.
	 * @param string $rows The rows, filter bytes and all.
	 * @param string $chunks The chunks between the header and the image data.
	 * @param int $height The rows down.
	 * @param int $depth The bit depth.
	 * @param string $after The chunks between the image data and the end.
	 */
	private static function indexed(int $width, string $rows, string $chunks, int $height = 1, int $depth = 8, string $after = ''): string
	{
		return "\x89PNG\r\n\x1A\n" . self::chunk('IHDR', pack('NNCCCCC', $width, $height, $depth, 3, 0, 0, 0)) . $chunks
			. self::chunk('IDAT', self::stored($rows)) . $after . self::chunk('IEND', '');
	}

	private static function text(string $keyword, string $text): string
	{
		return self::chunk('tEXt', $keyword . "\0" . $text);
	}

	private static function ztxt(string $keyword, string $text, string $tail = ''): string
	{
		return self::chunk('zTXt', $keyword . "\0\0" . gzcompress($text) . $tail);
	}

	private static function itxt(string $keyword, string $text, bool $compressed = false, string $language = '', string $translated = '', string $tail = ''): string
	{
		return self::chunk('iTXt', $keyword . "\0" . ($compressed ? "\1" : "\0") . "\0" . $language . "\0" . $translated . "\0" . ($compressed ? gzcompress($text) : $text) . $tail);
	}

	/** The text of a raw profile as ImageMagick writes one. */
	private static function profile(string $name, string $bytes): string
	{
		return "\n" . $name . "\n" . sprintf('%8d', strlen($bytes)) . "\n" . rtrim(chunk_split(bin2hex($bytes), 72, "\n"), "\n") . "\n";
	}

	private static function exif(string $artist, string $signature = ''): string
	{
		$exif = new TEXIF();
		$exif->setValueByName('Artist', $artist);
		$exif->setValueByName('Orientation', 1);
		$exif->setSignature($signature);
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

	/** An IPTC record set of a byline and an orientation, as its datasets. */
	private static function records(string $byline): string
	{
		return "\x1C\x02\x50" . pack('n', strlen($byline)) . $byline . "\x1C\x02\x83\x00\x01L";
	}

	/** A Photoshop resource block: a resolution, and a record set where a byline is given. */
	private static function block(string $byline = ''): string
	{
		$resource = static fn (int $id, string $data): string => '8BIM' . pack('n', $id) . "\0\0" . pack('N', strlen($data)) . $data . (strlen($data) % 2 === 1 ? "\0" : '');
		return $resource(0x03ED, str_repeat("\0", 16)) . ($byline === '' ? '' : $resource(0x0404, self::records($byline)));
	}

	/** @return string[] The types of the chunks, in order. */
	private static function types(TPNG $png): array
	{
		return array_map(static fn (TImageChunk $chunk): string => $chunk->getType(), $png->getChunks());
	}

	/**
	 * Lists the markers a file holds: in the payload of each chunk, in what a compressed
	 * chunk inflates to, in what a profile holds as hexadecimal, and after the last chunk.
	 * @param string $bytes The PNG bytes.
	 * @return string[] The markers, sorted.
	 */
	private static function markers(string $bytes): array
	{
		$seen = '';
		for ($at = 8; $at + 12 <= strlen($bytes); $at += 12 + $size) {
			$size = unpack('N', $bytes, $at)[1];
			$data = substr($bytes, $at + 8, $size);
			$texts = [$data];
			// The stream of a compressed chunk begins after a NUL and a method byte.
			for ($nul = strpos($data, "\0"); $nul !== false && function_exists('gzuncompress'); $nul = strpos($data, "\0", $nul + 1)) {
				$texts[] = (string) @gzuncompress(substr($data, $nul + 2));
				$texts[] = (string) @gzuncompress(substr($data, $nul + 1));
				if (count($texts) > 12) {
					break;
				}
			}
			foreach ($texts as $text) {
				$seen .= "\n" . $text;
				preg_match_all('/(?:[0-9a-f]{2}\s?){8,}/', $text, $runs);
				foreach ($runs[0] as $run) {
					$seen .= "\n" . hex2bin((string) preg_replace('/\s/', '', $run));
				}
			}
		}
		$seen .= "\n" . substr($bytes, $at);
		preg_match_all('/(?:SECRET|KEEP)-[A-Za-z0-9]+/', $seen, $found);
		$found = array_values(array_unique($found[0]));
		sort($found);
		return $found;
	}

	/**
	 * Asserts what a scrub owes a place it does not read: a scrub of another category
	 * leaves the file as it was and the report names the place under its flag, a scrub
	 * of that flag removes it, and a second scrub finds nothing.
	 * @param string $bytes The file.
	 * @param array<string, int> $expected The names the report gives, each with its flag.
	 * @param string[] $kept The markers a scrub of everything leaves.
	 * @return TPNG The file after a scrub of everything, read back.
	 */
	private function assertHidden(string $bytes, array $expected, array $kept = []): TPNG
	{
		$png = TPNG::fromString($bytes);
		self::assertSame(0, $png->clearPrivateData(TPrivacyCategory::Interoperability));
		self::assertSame($bytes, $png->toBinary(), 'a scrub of another category leaves the file as it was');
		$report = $png->getUnreadData();
		self::assertSame(array_keys($expected), array_keys($report));
		foreach ($expected as $name => $flag) {
			self::assertArrayHasKey($name, $png->getUnreadData($flag));
			self::assertArrayNotHasKey($name, $png->getUnreadData(TPrivacyCategory::Unread & ~$flag));
		}
		self::assertSame($bytes, $png->toBinary(), 'the report changes nothing');

		$png = TPNG::fromString($bytes);
		self::assertGreaterThan(0, $png->clearPrivateData());
		$round = TPNG::fromString($png->toBinary());
		self::assertSame($kept, self::markers($round->toBinary()));
		self::assertSame([], $round->getUnreadData());
		self::assertSame(0, $round->clearPrivateData(), 'a second scrub removes nothing');
		self::assertSame($png->toBinary(), $round->toBinary());
		return $round;
	}

	// ─── A compressed chunk is inflated once ─────────────────────────────────

	public function testACompressedCarrierIsInflatedOnceForAScrubAndOnceForAReport()
	{
		TestExtensions::requireZlib();
		$png = self::png(
			self::itxt(TPNG::XmpKeyword, self::packet('KEEP-author'), true)
			. self::ztxt(TPNG::IrbKeyword, self::profile('8bim', self::block('KEEP-byline')))
			. self::ztxt('Raw profile type exif', self::profile('exif', self::exif('KEEP-artist', TEXIF::ExifSignature)))
			. self::chunk('iCCP', "ICC Profile\0\0" . gzcompress(ICCProfileBuilder::sRgb())),
		);
		$counting = TPngCounting::fromString($png);
		self::assertSame(0, $counting->clearPrivateData(TPrivacyCategory::Location));
		self::assertSame(4, $counting->inflated, 'the packet, the two profiles and the color profile, each once');
		$counting = TPngCounting::fromString($png);
		self::assertSame([], $counting->getUnreadData());
		self::assertSame(4, $counting->inflated);
		// And every carrier was read.
		self::assertSame('KEEP-artist', $counting->getEXIF()->getValueByName('Artist'));
		self::assertNotNull($counting->getXMP());
		self::assertNotNull($counting->getIPTC());
		self::assertSame(4, $counting->inflated, 'what a chunk decodes to is kept for the next reader');
	}

	public function testCopiesOfACompressedPacketAreEachInflatedOnce()
	{
		TestExtensions::requireZlib();
		$chunks = '';
		for ($i = 0; $i < 5; $i++) {
			$chunks .= self::itxt(TPNG::XmpKeyword, self::packet("SECRET-author$i"), true);
		}
		$counting = TPngCounting::fromString(self::png($chunks));
		// Which copies do not read is not asked for, so none is read to find out.
		self::assertSame(0, $counting->clearPrivateData(TPrivacyCategory::Location));
		self::assertSame(5, $counting->inflated);
		$counting = TPngCounting::fromString(self::png($chunks));
		self::assertSame([], $counting->getUnreadData());
		self::assertSame(5, $counting->inflated);
		// A scrub of everything reads each copy to know that it reads and again to clean it,
		// from the bytes the first reading kept.
		$counting = TPngCounting::fromString(self::png($chunks));
		self::assertSame(5, $counting->clearPrivateData());
		self::assertSame(5, $counting->inflated);
		// Listing the copies reads none of them.
		$counting = TPngCounting::fromString(self::png($chunks));
		$copies = $counting->copies();
		self::assertCount(4, $copies);
		self::assertSame(1, $counting->inflated, 'the packet that is read, to know it is the one');
		self::assertStringContainsString('SECRET-author3', $copies[4][1]());
		self::assertSame(2, $counting->inflated);
	}

	public function testWhatTheChunksDecodeToIsHeldToOneInflationCeiling()
	{
		TestExtensions::requireZlib();
		$packet = self::packet('KEEP-author');
		$block = self::block('KEEP-byline');
		$block .= str_repeat("\0", intdiv(strlen($packet), 2) - 100 - strlen($block));
		$png = self::png(
			self::ztxt(TPNG::IrbKeyword, self::profile('8bim', $block))
			. self::itxt(TPNG::XmpKeyword, $packet, true),
		);
		// Each inflates to under the ceiling, and what the two decode to is more together:
		// the first is let go when the second is read, and read again when it is next asked for.
		TPNG::setMaxInflatedSize(strlen($packet) + 100);
		$counting = TPngCounting::fromString($png);
		self::assertNotNull($counting->getPhotoshopIRB());
		self::assertNotNull($counting->getPhotoshopIRB());
		self::assertSame(1, $counting->inflated);
		self::assertSame($packet, $counting->getXmpText());
		self::assertSame($packet, $counting->getXmpText());
		self::assertSame(2, $counting->inflated);
		self::assertNotNull($counting->getPhotoshopIRB());
		self::assertSame(3, $counting->inflated);

		// A copy beside the packet that is read is kept only where there is room: the
		// packet is not let go for it, to be inflated again for the next copy.
		$counting = TPngCounting::fromString(self::png(
			self::itxt(TPNG::XmpKeyword, $packet, true) . self::itxt(TPNG::XmpKeyword, $packet, true) . self::itxt(TPNG::XmpKeyword, $packet, true),
		));
		self::assertSame([], $counting->getUnreadData());
		self::assertSame(3, $counting->inflated);
		self::assertSame($packet, $counting->getXmpText());
		self::assertSame(3, $counting->inflated);
		// A scrub of everything reads each copy to know that it reads and again to clean
		// it: twice, where what the first reading decoded could not be kept.
		self::assertSame(3, $counting->clearPrivateData());
		self::assertSame(5, $counting->inflated);
	}

	public function testACompressedChunkInflatesToTheCeilingAndNoFurther()
	{
		TestExtensions::requireZlib();
		$packet = self::packet('KEEP-author');
		$png = self::png(self::itxt(TPNG::XmpKeyword, $packet, true));
		TPNG::setMaxInflatedSize(strlen($packet));
		self::assertSame($packet, TPNG::fromString($png)->getXmpText());
		// One byte under what the chunk inflates to, it reads as absent: asked of zlib whole,
		// with the ceiling as a bound, a chunk an eighth past the ceiling was still read.
		TPNG::setMaxInflatedSize(strlen($packet) - 1);
		$file = TPNG::fromString($png);
		self::assertNull($file->getXmpText());
		self::assertSame(['metadata chunks not read'], array_keys($file->getUnreadData()));
		TPNG::setMaxInflatedSize(0);
		self::assertNull(TPNG::fromString($png)->getXmpText());
		TPNG::setMaxInflatedSize(null);

		// A stream that is cut short, and one that is no stream, read as absent too.
		$cut = self::chunk('zTXt', TPNG::IrbKeyword . "\0\0" . substr(gzcompress(self::profile('8bim', self::block('SECRET-byline'))), 0, -6));
		$none = self::chunk('zTXt', TPNG::IrbKeyword . "\0\0" . 'SECRET-nostream');
		foreach ([$cut, $none, self::chunk('zTXt', TPNG::IrbKeyword . "\0")] as $chunk) {
			$file = TPNG::fromString(self::png($chunk));
			self::assertNull($file->getPhotoshopIRB());
			self::assertSame(['metadata chunks not read'], array_keys($file->getUnreadData()));
		}
	}

	public function testEveryProfileTriedCountsAgainstTheCopiesThatAreRead()
	{
		TestExtensions::requireZlib();
		// A profile after the first of its keyword that decodes to neither carrier was
		// inflated and parsed and not counted: every one of them was, at 3.3 seconds a
		// megabyte of the file.  Each one tried counts.
		$copies = str_repeat(self::ztxt(TPNG::IptcKeyword, self::profile('iptc', 'SECRET-neither')), 3 * TPNG::MaxFurtherCopies);
		$counting = TPngCounting::fromString(self::png(self::text(TPNG::IptcKeyword, self::profile('iptc', self::records('KEEP-byline'))) . $copies));
		self::assertStringStartsWith(sprintf('%d chunks, ', 3 * TPNG::MaxFurtherCopies), $counting->getUnreadData()['metadata chunks not read']);
		self::assertSame(TPNG::MaxFurtherCopies, $counting->inflated);
	}

	public function testWhatIsHeldOfTheChunksIsKeptCountAsItChanges()
	{
		// What the chunks decode to is held within one ceiling, and the bytes held were
		// added up again for every chunk held, by going through the facts of every chunk:
		// the square of the chunks, and 8,000 raw profiles held a report for nine seconds.
		// The count is kept as values are held and let go, and is always what is held.
		$held = static function (TPNG $file): array {
			$facts = (new \ReflectionProperty(TPNG::class, '_facts'))->getValue($file);
			$bytes = 0;
			foreach ($facts as $fact) {
				$bytes += strlen($fact['value'] ?? '');
			}
			return [(new \ReflectionProperty(TPNG::class, '_heldValues'))->getValue($file), $bytes];
		};
		$copies = str_repeat(self::text(TPNG::IptcKeyword, self::profile('iptc', self::records('SECRET-byline'))), 40);
		$file = TPNG::fromString(self::png(self::text(TPNG::IptcKeyword, self::profile('iptc', self::records('KEEP-byline'))) . $copies));
		$file->getUnreadData();
		[$count, $bytes] = $held($file);
		self::assertGreaterThan(0, $bytes);
		self::assertSame($bytes, $count, 'held after a report');
		$file->clearPrivateData(TPrivacyCategory::Author);
		$file->getUnreadData();
		[$count, $bytes] = $held($file);
		self::assertGreaterThan(0, $bytes);
		self::assertSame($bytes, $count, 'held once the chunks changed');
		// Past the ceiling what is held is let go, and the count with it.
		TPNG::setMaxInflatedSize(100);
		$file = TPNG::fromString(self::png(self::text(TPNG::IptcKeyword, self::profile('iptc', self::records('KEEP-byline'))) . $copies));
		$file->getUnreadData();
		[$count, $bytes] = $held($file);
		self::assertSame($bytes, $count, 'held within a ceiling');
		self::assertLessThanOrEqual(100, $count);
	}

	// ─── The chunk a carrier is read from ────────────────────────────────────

	public function testAChunkThatDoesNotDecodeIsNotTheOneThatIsRead()
	{
		// A packet's chunk with no text by its grammar, then a sound one: the sound one is
		// read, and the other is a carrier nothing reads -- wherever it stands.
		$bad = self::chunk('iTXt', TPNG::XmpKeyword . "\0\0\0SECRET-undecodable no NUL follows");
		$png = self::png($bad . self::itxt(TPNG::XmpKeyword, self::packet('SECRET-author')));
		$file = TPNG::fromString($png);
		self::assertStringContainsString('SECRET-author', (string) $file->getXmpText());
		self::assertStringStartsWith('1 chunk, ', $file->getUnreadData()['metadata chunks not read']);
		$round = $this->assertHidden($png, ['metadata chunks not read' => TPrivacyCategory::UnreadCarrier]);
		self::assertNotNull($round->getXMP(), 'the packet stays, cleaned');

		// One that stands after the packet that is read is no copy of it either.
		$png = self::png(self::itxt(TPNG::XmpKeyword, self::packet('SECRET-author')) . $bad);
		self::assertStringStartsWith('1 chunk, ', TPNG::fromString($png)->getUnreadData()['metadata chunks not read']);
		$this->assertHidden($png, ['metadata chunks not read' => TPrivacyCategory::UnreadCarrier]);

		// The same under the keywords of the resource block and of another tool's Exif.
		foreach ([[TPNG::IrbKeyword, self::profile('8bim', self::block('SECRET-byline'))], ['Raw profile type exif', self::profile('exif', self::exif('SECRET-artist', TEXIF::ExifSignature))]] as [$keyword, $profile]) {
			$png = self::png(self::chunk('iTXt', $keyword . "\0\0\0SECRET-undecodable") . self::text($keyword, $profile));
			$file = TPNG::fromString($png);
			self::assertTrue($file->hasIPTC() || $file->hasEXIF(), 'the sound chunk is the one read');
			$this->assertHidden($png, ['metadata chunks not read' => TPrivacyCategory::UnreadCarrier]);
		}

		// A profile under a name this library has no reader for is another tool's form of
		// a carrier, whatever it holds.
		$this->assertHidden(self::png(self::text('Raw profile type unheard', self::profile('unheard', 'SECRET-unheard'))), ['metadata chunks not read' => TPrivacyCategory::UnreadCarrier]);

		// A cut-off chunk: no method byte, no language tag.
		foreach (["\0", "\0\0\0", "\0\0\0en"] as $rest) {
			$file = TPNG::fromString(self::png(self::chunk('iTXt', TPNG::XmpKeyword . $rest)));
			self::assertNull($file->getXmpText());
			self::assertArrayHasKey('metadata chunks not read', $file->getUnreadData());
		}
	}

	public function testACompressedPacketIsNotReadWithoutZlibAndTheNextOneIs()
	{
		TestExtensions::requireZlib();
		$png = self::png(
			self::itxt(TPNG::XmpKeyword, self::packet('SECRET-first'), true)
			. self::itxt(TPNG::XmpKeyword, self::packet('SECRET-second')),
		);
		$file = TPngNoZlib::fromString($png);
		self::assertStringContainsString('SECRET-second', (string) $file->getXmpText());
		self::assertSame(['metadata chunks not read'], array_keys($file->getUnreadData()));
		self::assertGreaterThan(0, $file->clearPrivateData());
		self::assertSame(['IHDR', 'iTXt', 'IDAT', 'IEND'], self::types($file));
		self::assertSame([], self::markers($file->toBinary()));
		self::assertSame([], $file->getUnreadData());
	}

	public function testNoMoreChunksOfAKeywordAreTriedThanCopiesAreRead()
	{
		$bad = self::chunk('iTXt', TPNG::XmpKeyword . "\0\0\0");
		$sound = self::itxt(TPNG::XmpKeyword, self::packet('KEEP-author'));
		// Sixteen that do not decode and then a sound one: that one is still found.
		$file = TPNG::fromString(self::png(str_repeat($bad, TPNG::MaxFurtherCopies - 1) . $sound));
		self::assertNotNull($file->getXmpText());
		// One more, and the search has ended before it: it is a carrier nothing reads.
		$file = TPNG::fromString(self::png(str_repeat($bad, TPNG::MaxFurtherCopies) . $sound));
		self::assertNull($file->getXmpText());
		self::assertStringStartsWith('17 chunks, ', $file->getUnreadData()['metadata chunks not read']);
	}

	public function testTheChunksThatDoNotDecodeAreTriedUpToOneInflationCeilingForTheFile()
	{
		TestExtensions::requireZlib();
		// Chunks of several keywords that inflate to text that is no profile: tried each
		// to its own ceiling, every keyword sixteen times over, they held the first read
		// for seconds.  Together they are tried up to one ceiling, and no further.
		TPNG::setMaxInflatedSize(4096);
		$bad = '';
		foreach ([TPNG::IrbKeyword, TPNG::IptcKeyword, 'Raw profile type exif', 'Raw profile type xmp'] as $keyword) {
			$bad .= str_repeat(self::ztxt($keyword, str_repeat('z', 3000)), 3);
		}
		$png = self::png($bad . self::text(TPNG::IrbKeyword, self::profile('8bim', self::block('SECRET-byline'))));
		$seen = [];
		foreach (['getPhotoshopIRB', 'getEXIF', 'getXmpText', 'getIPTC'] as $first) {
			$counting = TPngCounting::fromString($png);
			$counting->$first();
			$seen[] = [$counting->getPhotoshopIRB(), $counting->getEXIF(), $counting->getXmpText(), $counting->getIPTC(), $counting->inflated];
		}
		// Two inflate past the ceiling between them, and the block after them is not looked
		// for, whichever carrier is asked for first.
		self::assertSame([[null, null, null, null, 2]], array_values(array_unique($seen, SORT_REGULAR)));
		self::assertSame(['metadata chunks not read'], array_keys($counting->getUnreadData()));
		self::assertSame(2, $counting->inflated);
		self::assertSame(1, $counting->clearPrivateData());
		self::assertSame(['IHDR', 'IDAT', 'IEND'], self::types($counting));

		// Under the ceiling, the block is found past every one that does not decode.
		TPNG::setMaxInflatedSize(null);
		self::assertNotNull(TPngCounting::fromString($png)->getPhotoshopIRB());
	}

	public function testAChunkAnotherToolNamedIsReadAsTheCarrierItHolds()
	{
		TestExtensions::requireZlib();
		// ExifTool reads an Exif block in a chunk of the names of the drafts before the
		// standard's, whatever the case of their letters, compressed where its data opens
		// with a zero byte -- the zero, the length of the block, a zlib stream -- and a
		// packet in the `tXMP` chunk of a draft of XMP.  With nothing of the standard's,
		// each is the file's carrier, written back as the standard's chunk.
		$zxif = static fn (string $block, string $tail = '', ?int $stated = null, string $type = 'zxIf'): string => self::chunk($type, "\0" . pack('N', $stated ?? strlen($block)) . gzcompress($block) . $tail);
		$forms = [
			'exIf' => self::chunk('exIf', self::exif('SECRET-exif', TEXIF::ExifSignature)),
			'zxIf' => $zxif(self::exif('SECRET-exif')),
			'zXIf, uncompressed' => self::chunk('zXIf', self::exif('SECRET-exif')),
		];
		$seen = [];
		foreach ($forms as $form => $chunk) {
			$file = TPNG::fromString(self::png($chunk));
			$read = $file->getEXIF()?->getValueByName('Artist');
			$unread = $file->getUnreadData();
			$file->clearPrivateData(TPrivacyCategory::Author);
			$seen[$form] = [$read, $unread, self::types($file), self::markers($file->toBinary())];
		}
		self::assertSame(['SECRET-exif', [], ['IHDR', 'eXIf', 'IDAT', 'IEND'], []], array_values(array_unique($seen, SORT_REGULAR))[0]);
		self::assertCount(1, array_unique($seen, SORT_REGULAR));
		$file = TPNG::fromString(self::png(self::chunk('tXMP', self::packet('SECRET-creator'))));
		self::assertStringContainsString('SECRET-creator', (string) $file->getXmpText());
		self::assertGreaterThan(0, $file->clearPrivateData(TPrivacyCategory::Author));
		self::assertSame(['IHDR', 'iTXt', 'IDAT', 'IEND'], self::types($file));
		self::assertSame([], self::markers($file->toBinary()));

		// Beside the standard's chunks each is a copy, cleaned where it lies and in its form;
		// as for a raw profile, a packet written leaves the file with that one alone.
		$png = self::png(self::chunk('eXIf', self::exif('SECRET-a')) . $zxif(self::exif('SECRET-b')) . self::chunk('tXMP', self::packet('SECRET-c')) . self::itxt(TPNG::XmpKeyword, self::packet('SECRET-d')));
		$file = TPNG::fromString($png);
		self::assertSame([], $file->getUnreadData());
		self::assertSame(0, $file->clearPrivateData(TPrivacyCategory::Location));
		self::assertSame($png, $file->toBinary());
		self::assertGreaterThan(3, $file->clearPrivateData(TPrivacyCategory::Author));
		self::assertSame(['IHDR', 'eXIf', 'zxIf', 'iTXt', 'IDAT', 'IEND'], self::types($file));
		$copy = $file->getChunks()[2]->getData();
		$block = (string) gzuncompress(substr($copy, 5));
		self::assertSame(["\0", strlen($block)], [$copy[0], unpack('N', $copy, 1)[1]]);
		self::assertSame([], self::markers($file->toBinary() . $block));
		$round = TPNG::fromString($file->toBinary());
		self::assertSame([[], 0], [$round->getUnreadData(), $round->clearPrivateData()]);

		// One that does not decode is a carrier nothing reads: a zero with no length after
		// it, which is not ExifTool's form, and one that is no Exif block at all.
		$this->assertHidden(self::png(self::chunk('zxIf', "\0" . gzcompress(self::exif('SECRET-nolength')))), ['metadata chunks not read' => TPrivacyCategory::UnreadCarrier]);
		$this->assertHidden(self::png(self::chunk('exIf', 'SECRET-no block')), ['metadata chunks not read' => TPrivacyCategory::UnreadCarrier]);
		// Nor does one that holds nothing: empty, the signature alone, a zero too short to
		// state a length, and a stream that inflates to nothing.
		foreach (['tXMP' => '', 'exIf' => TEXIF::ExifSignature, 'zxIf' => "\0\0\0", 'zXIf' => "\0\0\0\0\0" . gzcompress('')] as $type => $data) {
			$this->assertHidden(self::png(self::chunk($type, $data)), ['metadata chunks not read' => TPrivacyCategory::UnreadCarrier]);
		}

		// What a compressed one holds past its stream, and a length that is not its block's,
		// are bytes it has no place for: it is written in its form without them.
		$file = TPNG::fromString(self::png($zxif(self::exif('KEEP-z'), 'SECRET-tail', 3)));
		self::assertSame(['bytes a chunk has no place for'], array_keys($file->getUnreadData()));
		self::assertSame(1, $file->clearPrivateData(TPrivacyCategory::UnknownBlock));
		self::assertSame(self::png($zxif(self::exif('KEEP-z'))), $file->toBinary());
		self::assertSame('KEEP-z', TPNG::fromString($file->toBinary())->getEXIF()?->getValueByName('Artist'));

		// A chunk of any other type this class does not know is of unknown purpose.
		self::assertSame(['chunks of unknown purpose'], array_keys(TPNG::fromString(self::png(self::chunk('xmPf', self::packet('SECRET-x'))))->getUnreadData()));
	}

	public function testAProfileThatDecodesAndIsNotItsCarrierIsNotRead()
	{
		// A resource block's chunk that holds something else, and another tool's Exif
		// profile that holds none: each decodes, and reads as nothing.
		$png = self::png(self::text(TPNG::IrbKeyword, self::profile('8bim', 'SECRET-notablock')));
		self::assertNull(TPNG::fromString($png)->getPhotoshopIRB());
		self::assertNull(TPNG::fromString($png)->getIPTC());
		$this->assertHidden($png, ['metadata chunks not read' => TPrivacyCategory::UnreadCarrier]);
		$png = self::png(self::text('Raw profile type exif', self::profile('exif', 'SECRET-notexif')));
		self::assertNull(TPNG::fromString($png)->getEXIF());
		$this->assertHidden($png, ['metadata chunks not read' => TPrivacyCategory::UnreadCarrier]);
		$png = self::png(self::text(TPNG::IptcKeyword, self::profile('iptc', 'SECRET-neither')));
		self::assertNull(TPNG::fromString($png)->getIPTC());
		$this->assertHidden($png, ['metadata chunks not read' => TPrivacyCategory::UnreadCarrier]);
		// A packet's chunk that holds no packet is the container's to report as one.
		$file = TPNG::fromString(self::png(self::itxt(TPNG::XmpKeyword, 'SECRET-notapacket')));
		self::assertSame('SECRET-notapacket', $file->getXmpText());
		self::assertNull($file->getXMP());
		self::assertSame(['XMP packet not read'], array_keys($file->getUnreadData()));
	}

	public function testTheRecordSetIsReadFromTheProfileAnotherToolLeavesItIn()
	{
		// ImageMagick keeps the resource block it takes from a JPEG under the keyword of
		// the record set, and ExifTool writes one there: with no chunk of the block's own
		// keyword, that is the file's, and it is written back where it lies, in its form.
		$moved = self::text(TPNG::IptcKeyword, self::profile('iptc', self::block('SECRET-byline')));
		$file = TPNG::fromString(self::png($moved));
		self::assertNotNull($file->getPhotoshopIRB());
		self::assertSame(['SECRET-byline'], $file->getIPTC()->itemAt('2#080'));
		self::assertSame([], $file->getUnreadData());
		self::assertGreaterThan(0, $file->clearPrivateData(TPrivacyCategory::Author));
		self::assertSame([], self::markers($file->toBinary()));
		self::assertSame(['IHDR', 'tEXt', 'IDAT', 'IEND'], self::types($file));
		self::assertStringStartsWith(TPNG::IptcKeyword . "\0\niptc\n", $file->getChunks()[1]->getData(), 'written under the keyword it was read from');
		self::assertNotNull(TPNG::fromString($file->toBinary())->getPhotoshopIRB());
		// Beside a chunk of the block's own keyword it is a second copy, cleaned where it lies.
		$own = self::text(TPNG::IrbKeyword, self::profile('8bim', self::block()));
		$file = TPNG::fromString(self::png($own . $moved));
		self::assertNull($file->getIPTC(), 'the block that is read holds no record set');
		self::assertSame([], $file->getUnreadData());
		self::assertGreaterThan(0, $file->clearPrivateData(TPrivacyCategory::Author));
		self::assertSame(['IHDR', 'tEXt', 'tEXt', 'IDAT', 'IEND'], self::types($file));
		self::assertSame([], self::markers($file->toBinary()));

		// A bare record set is the file's where the block holds none, and a copy where it does.
		$bare = self::text(TPNG::IptcKeyword, self::profile('iptc', self::records('SECRET-bare')));
		$file = TPNG::fromString(self::png($bare));
		self::assertSame(['SECRET-bare'], $file->getIPTC()->itemAt('2#080'));
		self::assertSame([], $file->getUnreadData());
		$file = TPNG::fromString(self::png($own . $bare));
		self::assertSame(['SECRET-bare'], $file->getIPTC()->itemAt('2#080'));
		self::assertSame([], $file->getUnreadData());
		$file = TPNG::fromString(self::png(self::text(TPNG::IrbKeyword, self::profile('8bim', self::block('SECRET-byline'))) . $bare));
		self::assertSame(['SECRET-byline'], $file->getIPTC()->itemAt('2#080'));
		self::assertSame([], $file->getUnreadData());
		self::assertGreaterThan(0, $file->clearPrivateData(TPrivacyCategory::Author));
		self::assertSame([], self::markers($file->toBinary()));
	}

	public function testARecordSetIsWrittenBackToTheProfileItWasReadFrom()
	{
		// ImageMagick writes a resource block that holds no record set beside the record
		// set's own profile.  The set is read from the profile, and was written into the
		// block: the scrub, which writes back only the chunk a set was read from, left the
		// profile as it was and reported the file clean.
		$own = self::text(TPNG::IrbKeyword, self::profile('8bim', self::block()));
		$bare = self::text(TPNG::IptcKeyword, self::profile('iptc', self::records('SECRET-byline')));
		$file = TPNG::fromString(self::png($own . $bare));
		self::assertSame(1, $file->clearPrivateData(TPrivacyCategory::Author));
		self::assertSame([], self::markers($file->toBinary()));
		self::assertSame($own, substr($file->toBinary(), 33, strlen($own)), 'the block is as it was');
		self::assertSame(0, TPNG::fromString($file->toBinary())->clearPrivateData(), 'a second scrub finds nothing');
		// Set outside a scrub, it goes to the profile too, and an empty set takes the profile away.
		$file = TPNG::fromString(self::png($own . $bare));
		$iptc = $file->getIPTC();
		$iptc['2#080'] = ['KEEP-other'];
		$file->setIPTC($iptc);
		self::assertSame(['KEEP-other'], TPNG::fromString($file->toBinary())->getIPTC()->itemAt('2#080'));
		self::assertSame(['IHDR', 'tEXt', 'tEXt', 'IDAT', 'IEND'], self::types($file));
		$file->setIPTC(null);
		self::assertSame(['IHDR', 'tEXt', 'IDAT', 'IEND'], self::types($file));
		self::assertNotNull($file->getPhotoshopIRB());
		// A set a scrub leaves with nothing in it goes with its profile.
		$byline = "\x1C\x02\x50\x00\x0DSECRET-byline";
		$file = TPNG::fromString(self::png($own . self::text(TPNG::IptcKeyword, self::profile('iptc', $byline))));
		self::assertSame(1, $file->clearPrivateData(TPrivacyCategory::Author));
		self::assertSame(['IHDR', 'tEXt', 'IDAT', 'IEND'], self::types($file));
		self::assertSame(substr($own, 8, -4), $file->getChunks()[1]->getData());
	}

	public function testAResourceBlockIsWrittenInThePlaceAndTheFormOfTheOneItReplaces()
	{
		TestExtensions::requireZlib();
		$block = TPhotoshopIRB::parse(self::block('KEEP-byline'));
		self::assertInstanceOf(TPhotoshopIRB::class, $block);
		// Into a file with none: deflated, as a profile is.
		$file = TPNG::fromString(self::png());
		$file->setPhotoshopIRB($block);
		self::assertSame(['IHDR', 'zTXt', 'IDAT', 'IEND'], self::types($file));
		// Over one another tool left under the keyword of the record set: where that was, and
		// plain, as that was.
		$file = TPNG::fromString(self::png(self::text('Comment', 'first') . self::text(TPNG::IptcKeyword, self::profile('iptc', self::block('SECRET-byline')))));
		$file->setPhotoshopIRB($block);
		self::assertSame(['IHDR', 'tEXt', 'tEXt', 'IDAT', 'IEND'], self::types($file));
		self::assertStringStartsWith(TPNG::IptcKeyword . "\0", $file->getChunks()[2]->getData());
		self::assertSame(['KEEP-byline'], self::markers($file->toBinary()));
		// Emptied, it goes, and is not written as a profile that holds nothing.
		$file->setPhotoshopIRB(new TPhotoshopIRB());
		self::assertSame(['IHDR', 'tEXt', 'IDAT', 'IEND'], self::types($file));
		self::assertNull($file->getPhotoshopIRB());
		// A bare record set beside it is not the block's to remove.
		$bare = self::text(TPNG::IptcKeyword, self::profile('iptc', self::records('KEEP-bare')));
		$file = TPNG::fromString(self::png($bare));
		$file->setPhotoshopIRB($block);
		self::assertSame(['IHDR', 'tEXt', 'zTXt', 'IDAT', 'IEND'], self::types($file));
		// Removing the record set leaves a block that holds anything else.
		$file->setIPTC(null);
		self::assertSame(['IHDR', 'zTXt', 'IDAT', 'IEND'], self::types($file));
		self::assertNotNull($file->getPhotoshopIRB());
		self::assertNull($file->getIPTC());
		$file->setPhotoshopIRB(null);
		self::assertSame(['IHDR', 'IDAT', 'IEND'], self::types($file));
		// And a subclass that writes one from its own scrub, into a file that has none.
		$file = TPngWritesBlock::fromString(self::png());
		self::assertSame(0, $file->clearPrivateData(TPrivacyCategory::Author));
		self::assertSame(['IHDR', 'zTXt', 'IDAT', 'IEND'], self::types($file));
	}

	public function testWhatAPngSaysOfItself()
	{
		TestExtensions::requireZlib();
		$file = TPNG::fromString(self::png());
		self::assertSame('PNG', $file->getFormat());
		self::assertTrue(TPNG::isPNG(self::png()));
		self::assertFalse(TPNG::isPNG('GIF89a'));
		self::assertNull($file->getICCProfile());
		self::assertSame([], $file->validate());
		// A chunk list is replaced whole, and a chunk of a type the order does not name is
		// put before the end.
		$file->setChunks($file->getChunks());
		$file->addChunk(new TImageChunk('prIv', 3, 0, 'own'));
		self::assertSame(['IHDR', 'IDAT', 'prIv', 'IEND'], self::types($file));

		// A profile that does not inflate reads as absent.
		self::assertNull(TPNG::fromString(self::png(self::chunk('iCCP', "ICC Profile\0\0not a stream")))->getICCProfile());
		// The standard color space beside a profile, and a checksum that is not the chunk's.
		$bytes = self::png(self::chunk('sRGB', "\0") . self::chunk('iCCP', "ICC Profile\0\0" . gzcompress(ICCProfileBuilder::sRgb())));
		$bytes = substr($bytes, 0, -1) . "\0";
		$file = TPNG::fromString($bytes);
		self::assertSame(['PNG checksums', 'PNG sRGB'], array_keys($file->validate()));
		self::assertSame(2, $file->conform());
		self::assertSame([], $file->validate());
		self::assertSame(['IHDR', 'iCCP', 'IDAT', 'IEND'], self::types($file));

		// A subclass states an inflation ceiling of its own.
		$packet = self::png(self::itxt(TPNG::XmpKeyword, self::packet(), true));
		self::assertNotNull(TPNG::fromString($packet)->getXmpText());
		self::assertSame(64, TPngSmallInflation::getMaxInflatedSize());
		self::assertNull(TPngSmallInflation::fromString($packet)->getXmpText());
		// And reads the first profile of a keyword that decodes.
		$probe = TPngSmallInflation::fromString(self::png(self::text(TPNG::IrbKeyword, 'not a profile') . self::text(TPNG::IrbKeyword, self::profile('8bim', 'bytes'))));
		self::assertSame('bytes', $probe->rawProfile(TPNG::IrbKeyword));
		self::assertNull($probe->rawProfile(TPNG::IptcKeyword));
	}

	public function testAPictureThatCannotBeEncodedIsRefused()
	{
		TestGraphics::requireGd();
		$image = imagecreatetruecolor(1, 1);
		try {
			TPngNoEncoder::fromImage($image);
			self::fail('a picture with no bytes was taken');
		} catch (TIOException $e) {
			self::assertStringContainsString('cannot write PNG', $e->getMessage());
		}
		$file = TPngNoEncoder::fromString(self::png());
		try {
			$file->setImage($image);
			self::fail('a picture with no bytes was taken');
		} catch (TIOException $e) {
			self::assertSame(self::png(), $file->toBinary());
		}
	}

	// ─── Copies beside the one that is read ──────────────────────────────────

	public function testNoMoreCopiesAreListedThanAreRead()
	{
		$chunks = self::chunk('eXIf', self::exif('SECRET-first'));
		for ($i = 0; $i < TPNG::MaxFurtherCopies + 3; $i++) {
			$chunks .= self::chunk('eXIf', self::exif("SECRET-copy$i"));
		}
		$probe = TPngCounting::fromString(self::png($chunks));
		self::assertCount(TPNG::MaxFurtherCopies, $probe->copies());
		foreach ($probe->copies() as [$kind, $bytes, $write]) {
			self::assertSame('Exif', $kind);
			self::assertInstanceOf(\Closure::class, $bytes);
			self::assertInstanceOf(\Closure::class, $write);
		}
		// The rest are carriers nothing reads: reported, and removed whole when asked.
		$file = TPNG::fromString(self::png($chunks));
		self::assertStringStartsWith('3 chunks, ', $file->getUnreadData()['metadata chunks not read']);
		self::assertSame(1, $file->clearPrivateData(TPrivacyCategory::UnreadCarrier));
		self::assertCount(TPNG::MaxFurtherCopies + 1, array_keys(self::types($file), 'eXIf', true));
		// The copies that are read are cleaned where they lie.
		self::assertSame(TPNG::MaxFurtherCopies + 1, $file->clearPrivateData(TPrivacyCategory::Author));
		self::assertSame([], self::markers($file->toBinary()));
		self::assertCount(TPNG::MaxFurtherCopies + 1, array_keys(self::types($file), 'eXIf', true));
	}

	public function testACopyWithNothingLeftInItIsRemoved()
	{
		// A resource block that holds a record set, and a bare record set beside it: the
		// second copy is emptied by the scrub.  Written back empty it read as a carrier
		// that does not parse, and a second scrub removed what the first had left.
		$png = self::png(
			self::text(TPNG::IrbKeyword, self::profile('8bim', self::block('SECRET-byline')))
			. self::text(TPNG::IptcKeyword, self::profile('iptc', "\x1C\x02\x50\x00\x0DSECRET-second")),
		);
		$file = TPNG::fromString($png);
		self::assertSame([], $file->getUnreadData());
		self::assertGreaterThan(0, $file->clearPrivateData());
		self::assertSame(['IHDR', 'tEXt', 'IDAT', 'IEND'], self::types($file));
		$round = TPNG::fromString($file->toBinary());
		self::assertSame([], $round->getUnreadData());
		self::assertSame(0, $round->clearPrivateData());
		self::assertSame($file->toBinary(), $round->toBinary());
		self::assertSame([], self::markers($round->toBinary()));
	}

	public function testACopyIsWrittenBackInTheFormItHad()
	{
		TestExtensions::requireZlib();
		// A compressed packet beside the one that is read, a compressed profile of another
		// tool's beside an Exif chunk, and a packet in a profile with the identifier a
		// JPEG segment gives one.
		$png = self::png(
			self::chunk('eXIf', self::exif('SECRET-first'))
			. self::itxt(TPNG::XmpKeyword, self::packet())
			. self::itxt(TPNG::XmpKeyword, self::packet('SECRET-second'), true)
			. self::ztxt('Raw profile type exif', self::profile('exif', self::exif('SECRET-third', TEXIF::ExifSignature)))
			. self::text('Raw profile type APP1', self::profile('APP1', "http://ns.adobe.com/xap/1.0/\0" . self::packet('SECRET-fourth'))),
		);
		$file = TPNG::fromString($png);
		self::assertSame([], $file->getUnreadData());
		self::assertSame(4, $file->clearPrivateData(TPrivacyCategory::Author));
		// The packet that is read held nothing to remove and was not written, so every
		// copy is still there, each in the chunk and the form it had.
		self::assertSame(['IHDR', 'eXIf', 'iTXt', 'iTXt', 'zTXt', 'tEXt', 'IDAT', 'IEND'], self::types($file));
		$round = TPNG::fromString($file->toBinary());
		self::assertSame([], self::markers($round->toBinary()));
		self::assertSame("\1", $round->getChunks()[3]->getData()[strlen(TPNG::XmpKeyword) + 1], 'the second packet is still compressed');
		self::assertStringContainsString(bin2hex("http://ns.adobe.com/xap/1.0/\0"), $round->getChunks()[5]->getData(), 'the identifier stays before the packet');
		self::assertSame([], $round->getUnreadData());
		self::assertSame(0, $round->clearPrivateData(TPrivacyCategory::Author));

		// A packet that is written leaves the file with that one; an Exif block read from
		// another tool's profile is written as the chunk in its place, beside the copies.
		$png = self::png(
			self::chunk('eXIf', '')
			. self::text('Raw profile type exif', self::profile('exif', self::exif('SECRET-first', TEXIF::ExifSignature)))
			. self::text('Raw profile type APP1', self::profile('APP1', self::exif('SECRET-second', TEXIF::ExifSignature)))
			. self::itxt(TPNG::XmpKeyword, self::packet('SECRET-author'))
			. self::itxt(TPNG::XmpKeyword, self::packet('SECRET-other')),
		);
		$file = TPNG::fromString($png);
		self::assertSame('SECRET-first', $file->getEXIF()->getValueByName('Artist'));
		self::assertSame(4, $file->clearPrivateData(TPrivacyCategory::Author));
		self::assertSame(['IHDR', 'eXIf', 'tEXt', 'iTXt', 'IDAT', 'IEND'], self::types($file));
		self::assertSame([], self::markers($file->toBinary()));
		self::assertNotNull($file->getEXIF());
		self::assertSame([], $file->getUnreadData());
		self::assertSame(0, $file->clearPrivateData(TPrivacyCategory::Author));

		// Outside a scrub a block that is set is the only one the file is left with.
		$file = TPNG::fromString($png);
		$file->setEXIF($file->getEXIF());
		self::assertSame(['IHDR', 'eXIf', 'iTXt', 'iTXt', 'IDAT', 'IEND'], self::types($file));
		// And a subclass that writes one from its own scrub, into a file that has none.
		$file = TPngWritesExif::fromString(self::png());
		self::assertSame(0, $file->clearPrivateData(TPrivacyCategory::Author));
		self::assertSame(['IHDR', 'eXIf', 'IDAT', 'IEND'], self::types($file));
	}

	public function testACopyThatDoesNotReadIsACarrierNothingReads()
	{
		// A second Exif chunk that is no Exif block, and a second packet that is none.
		$png = self::png(
			self::chunk('eXIf', self::exif('SECRET-first'))
			. self::chunk('eXIf', 'SECRET-notexif')
			. self::itxt(TPNG::XmpKeyword, self::packet('SECRET-author'))
			. self::itxt(TPNG::XmpKeyword, 'SECRET-notapacket'),
		);
		self::assertStringStartsWith('2 chunks, ', TPNG::fromString($png)->getUnreadData()['metadata chunks not read']);
		$file = TPNG::fromString($png);
		// A scrub that does not remove unread carriers does not have to know which they are.
		self::assertSame(1, $file->clearPrivateData(TPrivacyCategory::CameraModel | TPrivacyCategory::Location) + 1);
		self::assertSame(['SECRET-author', 'SECRET-first', 'SECRET-notapacket', 'SECRET-notexif'], self::markers($file->toBinary()));
		self::assertSame(1, $file->clearPrivateData(TPrivacyCategory::UnreadCarrier));
		self::assertSame(['SECRET-author', 'SECRET-first'], self::markers($file->toBinary()));
		self::assertSame(['IHDR', 'eXIf', 'iTXt', 'IDAT', 'IEND'], self::types($file));
		// A packet that is written leaves no other chunk of its keyword, read or not.
		$file = TPNG::fromString($png);
		self::assertSame(2, $file->clearPrivateData(TPrivacyCategory::Author));
		self::assertSame(['SECRET-notexif'], self::markers($file->toBinary()));
		// The one Exif chunk of a file is no more read than a second, where it is no Exif block.
		$file = TPNG::fromString(self::png(self::chunk('eXIf', 'SECRET-notexif')));
		self::assertNull($file->getEXIF());
		self::assertStringStartsWith('1 chunk, ', $file->getUnreadData()['metadata chunks not read']);
		self::assertSame(1, $file->clearPrivateData(TPrivacyCategory::UnreadCarrier));
		self::assertSame([], self::markers($file->toBinary()));
	}

	public function testASecondResourceBlockIsACopyCleanedWhereItLies()
	{
		// A second chunk of the block's keyword was a carrier nothing read, and the block
		// written back by a scrub of one category took every chunk of its keyword with it:
		// the copy that reads, and the one that does not, which only a scrub of unread
		// carriers is to remove.  Read from the profile another tool keeps it in, the
		// block took the other chunks of that keyword the same way.
		$chunks = static fn (string $keyword, string $name, string $last): string => self::text($keyword, self::profile($name, self::block('SECRET-first')))
			. self::text($keyword, self::profile($name, self::block('SECRET-second')))
			. self::text($keyword, self::profile($name, $last));
		foreach ([
			// The second block is a copy, read and cleaned; the third is no block.
			TPNG::IrbKeyword => [$chunks(TPNG::IrbKeyword, '8bim', 'SECRET-notablock'), 2, ['SECRET-notablock']],
			// So under the keyword another tool keeps it in.
			TPNG::IptcKeyword => [$chunks(TPNG::IptcKeyword, 'iptc', 'SECRET-notarecord'), 2, ['SECRET-notarecord']],
			// A record set the scrub empties goes, and only that one.
			'a record set' => [self::text(TPNG::IptcKeyword, self::profile('iptc', "\x1C\x02\x50\x00\x0DSECRET-byline")) . self::text(TPNG::IptcKeyword, self::profile('iptc', 'SECRET-notarecord')), 1, ['SECRET-notarecord']],
		] as $keyword => [$text, $cleaned, $left]) {
			$file = TPNG::fromString(self::png($text));
			$types = $keyword === 'a record set' ? ['IHDR', 'tEXt', 'IDAT', 'IEND'] : self::types($file);
			self::assertArrayHasKey('metadata chunks not read', $file->getUnreadData(), $keyword);
			self::assertSame($cleaned, $file->clearPrivateData(TPrivacyCategory::Author), $keyword);
			self::assertSame([$types, $left], [self::types($file), self::markers($file->toBinary())], $keyword);
			self::assertSame(0, $file->clearPrivateData(TPrivacyCategory::Author), $keyword);
			self::assertSame(1, $file->clearPrivateData(TPrivacyCategory::UnreadCarrier), $keyword);
			self::assertSame([[], []], [self::markers($file->toBinary()), $file->getUnreadData()], $keyword);
		}
		// Outside a scrub a block that is set is the only one the file is left with.
		$file = TPNG::fromString(self::png($chunks(TPNG::IrbKeyword, '8bim', 'SECRET-notablock')));
		$file->setPhotoshopIRB($file->getPhotoshopIRB());
		self::assertSame([['IHDR', 'tEXt', 'IDAT', 'IEND'], ['SECRET-first']], [self::types($file), self::markers($file->toBinary())]);
	}

	public function testALaterRawProfileOfAKeywordIsACopyCleanedWhereItLies()
	{
		TestExtensions::requireZlib();
		// A second chunk of another tool's keyword was a carrier nothing read: a scrub of a
		// category left it whole, the name or the place in it too.  It is a copy now, read,
		// cleaned where it lies and written back in the form it had, compressed as it was;
		// one that does not decode is still a carrier nothing reads.
		$exif = static fn (string $artist): string => self::profile('exif', self::exif($artist, TEXIF::ExifSignature));
		$app1 = static fn (string $creator): string => self::profile('APP1', "http://ns.adobe.com/xap/1.0/\0" . self::packet($creator));
		$zxif = static fn (string $artist): string => self::chunk('zxIf', "\0" . pack('N', strlen(self::exif($artist))) . gzcompress(self::exif($artist)));
		foreach ([
			// The block read from the first goes into the standard's chunk.
			'Raw profile type exif' => [self::text('Raw profile type exif', $exif('SECRET-first')) . self::ztxt('Raw profile type exif', $exif('SECRET-second')), 2, ['IHDR', 'eXIf', 'zTXt', 'zTXt', 'IDAT', 'IEND']],
			// A first packet that holds nothing to remove is not written, and takes no copy with it.
			'Raw profile type xmp' => [self::text('Raw profile type xmp', self::profile('xmp', self::packet())) . self::ztxt('Raw profile type xmp', self::profile('xmp', self::packet('SECRET-second'))), 1, ['IHDR', 'tEXt', 'zTXt', 'zTXt', 'IDAT', 'IEND']],
			'Raw profile type APP1' => [self::text('Raw profile type APP1', $app1('')) . self::ztxt('Raw profile type APP1', $app1('SECRET-second')), 1, ['IHDR', 'tEXt', 'zTXt', 'zTXt', 'IDAT', 'IEND']],
			// A record set is written back where it was read from.
			TPNG::IptcKeyword => [self::text(TPNG::IptcKeyword, self::profile('iptc', self::records('SECRET-first'))) . self::ztxt(TPNG::IptcKeyword, self::profile('iptc', self::records('SECRET-second'))), 2, ['IHDR', 'tEXt', 'zTXt', 'zTXt', 'IDAT', 'IEND']],
			// And a chunk of a draft's name the same.
			'zxIf' => [$zxif('SECRET-first') . $zxif('SECRET-second'), 2, ['IHDR', 'zxIf', 'zxIf', 'eXIf', 'IDAT', 'IEND']],
		] as $keyword => [$chunks, $cleaned, $types]) {
			$bad = $keyword === 'zxIf' ? self::chunk('zxIf', "\0" . pack('N', 9) . 'SECRET-nostream') : self::ztxt($keyword, 'SECRET-nothex');
			$file = TPNG::fromString(self::png($chunks . $bad));
			self::assertStringStartsWith('1 chunk, ', $file->getUnreadData()['metadata chunks not read'], $keyword);
			self::assertSame($cleaned, $file->clearPrivateData(TPrivacyCategory::Author), $keyword);
			$out = $file->toBinary();
			self::assertSame([$keyword === 'zxIf' ? 'SECRET-nostream' : 'SECRET-nothex'], self::markers($out), $keyword);
			// The copy is in its own chunk, of its type, compressed as it was.
			self::assertSame($types, self::types($file), $keyword);
			$round = TPNG::fromString($out);
			self::assertSame([0, 1, [], []], [$round->clearPrivateData(TPrivacyCategory::Author), $round->clearPrivateData(TPrivacyCategory::UnreadCarrier), self::markers($round->toBinary()), $round->getUnreadData()], $keyword);
		}

		// The copies that are read are no more than the file's ceiling for them; the rest
		// are carriers nothing reads.
		$many = str_repeat(self::text('Raw profile type exif', $exif('SECRET-copy')), TPNG::MaxFurtherCopies + 2) . str_repeat(self::chunk('exIf', self::exif('SECRET-copy')), 2);
		self::assertStringStartsWith('3 chunks, ', TPNG::fromString(self::png($many))->getUnreadData()['metadata chunks not read']);
	}

	// ─── What a chunk holds beside what it is defined to ─────────────────────

	public function testWhatACarrierChunkHoldsBesideItsCarrierIsFound()
	{
		TestExtensions::requireZlib();
		$name = 'bytes a chunk has no place for';
		// The language tag and the translated keyword of a packet's chunk.
		$round = $this->assertHidden(self::png(self::itxt(TPNG::XmpKeyword, self::packet(), false, 'x-SECRET-language', 'SECRET-translated')), [$name => TPrivacyCategory::UnknownBlock]);
		self::assertNotNull($round->getXMP());

		// What follows the end of the zlib stream of a compressed packet, which stays
		// compressed, and of a color profile, which keeps its name.
		$png = self::png(
			self::chunk('iCCP', "KEEP-screen\0\0" . gzcompress(ICCProfileBuilder::sRgb()) . 'SECRET-afterprofile')
			. self::itxt(TPNG::XmpKeyword, self::packet(), true, 'en', '', 'SECRET-afterpacket'),
		);
		$file = TPNG::fromString($png);
		self::assertSame(1, $file->clearPrivateData(TPrivacyCategory::UnknownBlock));
		self::assertSame(['KEEP-screen'], self::markers($file->toBinary()));
		$round = $this->assertHidden($png, [$name => TPrivacyCategory::UnknownBlock]);
		self::assertSame(ICCProfileBuilder::sRgb(), $round->getICCProfile());
		self::assertSame("\1", $round->getChunks()[2]->getData()[strlen(TPNG::XmpKeyword) + 1], 'the packet is still compressed');
		self::assertNotNull($round->getXMP());

		// The name line and the length line of a raw profile, and what lies among its
		// hexadecimal that is neither a digit nor white space.
		$text = "\nSECRET-name\nSECRET-length\n" . "ZZ SKRT-NOHX ZZ\n" . bin2hex(self::block()) . "\n";
		$file = TPNG::fromString(self::png(self::text(TPNG::IrbKeyword, $text)));
		self::assertStringStartsWith('1 chunk, ' . (strlen('SECRET-name') + strlen('SECRET-length') + strlen('ZZSKRT-NOHXZZ')) . ' bytes', $file->getUnreadData()[$name]);
		self::assertSame(1, $file->clearPrivateData(TPrivacyCategory::UnknownBlock));
		self::assertSame([], self::markers($file->toBinary()));
		self::assertNotNull($file->getPhotoshopIRB());
		self::assertSame([], $file->getUnreadData());

		// The names other tools give a profile are no one's text.
		foreach (['generic profile', 'IPTC profile', 'exif', 'ICC Profile'] as $named) {
			$text = "\n$named\n" . sprintf('%8d', strlen(self::block())) . "\n" . bin2hex(self::block()) . "\n";
			self::assertSame([], TPNG::fromString(self::png(self::text(TPNG::IrbKeyword, $text)))->getUnreadData());
		}
		// Text that is no profile at all.
		foreach (['SECRET-oneline', "\nname\n      12\n", "\nname\n       1\nabc\n"] as $text) {
			self::assertArrayHasKey('metadata chunks not read', TPNG::fromString(self::png(self::text(TPNG::IrbKeyword, $text)))->getUnreadData());
		}
	}

	public function testAColorProfileKeptInATextChunkIsHeldToBeingOne()
	{
		// Text under the keyword of a color profile is kept as the picture's only where it
		// is one; kept for its keyword alone, the chunk was a place for anything.
		$png = self::png(
			self::text('Raw profile type icc', 'SECRET-plaintext 51.5007N 0.1246W')
			. self::text('Raw profile type icm', self::profile('icm', 'SECRET-notaprofile')),
		);
		$this->assertHidden($png, ['metadata chunks not read' => TPrivacyCategory::UnreadCarrier]);

		// A profile stays, and a second chunk of its keyword is a carrier nothing reads.
		$profile = ICCProfileBuilder::sRgb();
		$png = self::png(self::text('Raw profile type icc', self::profile('icc', $profile)) . self::text('Raw profile type icc', self::profile('icc', $profile . 'SECRET-second')));
		$round = $this->assertHidden($png, ['metadata chunks not read' => TPrivacyCategory::UnreadCarrier]);
		self::assertSame(['IHDR', 'tEXt', 'IDAT', 'IEND'], self::types($round));

		// Bytes past the length a profile states for itself are no part of it.
		$png = self::png(self::text('Raw profile type icc', self::profile('icc', $profile . 'SECRET-pastprofile')) . self::chunk('iCCP', "ICC Profile\0\0" . (function_exists('gzcompress') ? gzcompress($profile . 'SECRET-pastchunk') : '')));
		if (function_exists('gzcompress')) {
			$round = $this->assertHidden($png, ['bytes a chunk has no place for' => TPrivacyCategory::UnknownBlock]);
			self::assertSame($profile, $round->getICCProfile());
		}
	}

	public function testAColorProfileKeptInATextChunkIsCleanedByCategory()
	{
		// ImageMagick and ExifTool keep a color profile in text, and it is the picture's as
		// an iCCP chunk is: a scrub that left it kept the maker and the serial number of the
		// device it was made for, and the text and bytes no tag defines.
		$profile = ICCProfileBuilder::build([
			'desc' => ICCProfileBuilder::descTag('KEEP-description'),
			'wtpt' => ICCProfileBuilder::xyzTag(0.9642, 1.0, 0.8249),
			'dmnd' => ICCProfileBuilder::descTag('SECRET-maker'),
			'mmod' => 'mmod' . "\0\0\0\0" . str_pad('SECRET-serial', 32, "\0"),
			'zzzz' => ICCProfileBuilder::textTag('SECRET-unknown'),
		], ['manufacturer' => 'SECM', 'model' => 'SECR']);
		foreach (['Raw profile type icc' => 'icc', 'Raw profile type icm' => 'icm'] as $keyword => $name) {
			$png = self::png(self::text($keyword, self::profile($name, $profile)));
			$file = TPNG::fromString($png);
			self::assertSame(["$keyword: ICC profile data of unknown purpose"], array_keys($file->getUnreadData()));
			self::assertSame([$keyword], array_keys($file->getProfileHeaderFields()));
			self::assertSame(0, $file->clearPrivateData(TPrivacyCategory::Location));
			self::assertSame($png, $file->toBinary());
			self::assertSame(2, $file->clearPrivateData(TPrivacyCategory::CameraModel | TPrivacyCategory::SerialNumber));
			$file->setClearProfileHeader(true);
			self::assertGreaterThan(1, $file->clearPrivateData());
			$round = TPNG::fromString($file->toBinary());
			self::assertSame(['KEEP-description'], self::markers($round->toBinary()));
			self::assertSame([], $round->getUnreadData());
			self::assertSame([], $round->getProfileHeaderFields());
			self::assertSame(0, $round->clearPrivateData());
			self::assertSame(['IHDR', 'tEXt', 'IDAT', 'IEND'], self::types($round));
		}
		// A profile left with no tag describes no color, and goes with its chunk.
		$file = TPNG::fromString(self::png(self::text('Raw profile type icc', self::profile('icc', ICCProfileBuilder::build(['dmnd' => ICCProfileBuilder::descTag('SECRET-maker')])))));
		self::assertSame(1, $file->clearPrivateData(TPrivacyCategory::CameraModel));
		self::assertSame(['IHDR', 'IDAT', 'IEND'], self::types($file));
	}

	public function testACarrierIsCleanedInTheChunkItWasReadFromWhateverTheScrubMoves()
	{
		// An Exif block and a packet each in an APP1 profile, and the file's packet in the
		// xmp profile after them.  The Exif block, cleaned, is written as an eXIf chunk: the
		// APP1 packet was then the first of its keyword, taken for the carrier and cleaned
		// a second time, and the packet the file was read with stayed as it was.
		$app1 = static fn (string $bytes): string => self::text('Raw profile type APP1', self::profile('APP1', $bytes));
		$png = self::png(
			$app1(TEXIF::ExifSignature . self::exif('SECRET-artist'))
			. $app1(\Prado\IO\Image\TJPEG::XMP_IDENTIFIER . self::packet('SECRET-copy'))
			. self::text('Raw profile type xmp', self::profile('xmp', self::packet('SECRET-creator'))),
		);
		$file = TPNG::fromString($png);
		self::assertStringContainsString('SECRET-creator', $file->getXmpText());
		self::assertSame(3, $file->clearPrivateData(TPrivacyCategory::Author));
		$round = TPNG::fromString($file->toBinary());
		self::assertSame([], self::markers($round->toBinary()));
		self::assertSame(0, $round->clearPrivateData(TPrivacyCategory::Author), 'a second scrub finds nothing');
	}

	public function testSettingAColorProfileLeavesNoOtherToDisagreeWithIt()
	{
		TestExtensions::requireZlib();
		$profile = ICCProfileBuilder::sRgb();
		$png = self::png(
			self::text('Comment', 'before')
			. self::chunk('iCCP', "ICC Profile\0\0" . gzcompress($profile))
			. self::chunk('iCCP', "ICC Profile\0\0" . gzcompress($profile . 'SECRET-second'))
			. self::text('Raw profile type icm', self::profile('icm', $profile)),
		);
		$file = TPNG::fromString($png);
		self::assertStringStartsWith('1 chunk, ', $file->getUnreadData()['metadata chunks not read']);
		$file->setICCProfile(ICCProfileBuilder::wideGamut());
		self::assertSame(['IHDR', 'tEXt', 'iCCP', 'IDAT', 'IEND'], self::types($file), 'in the place of the first');
		self::assertSame(ICCProfileBuilder::wideGamut(), $file->getICCProfile());
		$file->setICCProfile(null);
		self::assertSame(['IHDR', 'tEXt', 'IDAT', 'IEND'], self::types($file));
	}

	public function testAColorProfileChunkThatHoldsNoneIsACarrierNothingReads()
	{
		TestExtensions::requireZlib();
		$name = 'ICC profile not read';
		// Not a zlib stream; a stream that inflates to something else; no name at all.
		foreach (["ICC Profile\0\0SECRET-nostream", "ICC Profile\0\0" . gzcompress('SECRET-notaprofile'), 'SECRET-noname'] as $payload) {
			$png = self::png(self::chunk('gAMA', pack('N', 45455)) . self::chunk('iCCP', $payload));
			$round = $this->assertHidden($png, [$name => TPrivacyCategory::UnreadCarrier]);
			self::assertSame(['IHDR', 'gAMA', 'IDAT', 'IEND'], self::types($round), 'only that chunk goes');
		}
		// One that inflates past the ceiling, and any at all where zlib is not loaded.
		$png = self::png(self::chunk('iCCP', "ICC Profile\0\0" . gzcompress(ICCProfileBuilder::sRgb())));
		self::assertSame([$name], array_keys(TPngNoZlib::fromString($png)->getUnreadData()));
		TPNG::setMaxInflatedSize(100);
		self::assertSame([$name], array_keys(TPNG::fromString($png)->getUnreadData()));
	}

	// ─── Chunks kept as the picture's ────────────────────────────────────────

	public function testAChunkKeptAsThePicturesIsHeldToItsDefinition()
	{
		// A chunk longer than its type is passed over whole by a decoder, so it goes whole:
		// cut to the length of its type, a gamma or a scale no decoder had read would apply.
		// The end marker ends the file whatever it holds, and what it holds is cut.
		$png = self::png(
			self::chunk('gAMA', pack('N', 45455) . 'SECRET-gamma')
			. self::chunk('pHYs', pack('NNC', 2835, 2835, 1) . 'SECRET-phys')
			. self::chunk('oFFs', pack('NNC', 0, 0, 0) . 'SECRET-offs')
			. self::chunk('sTER', "\0" . 'SECRET-ster'),
		);
		$png = substr($png, 0, -12) . self::chunk('IEND', 'SECRET-end');
		$file = TPNG::fromString($png);
		self::assertStringStartsWith('4 chunks, ', $file->getUnreadData()['chunks not in the form of their type']);
		self::assertStringStartsWith('1 chunk, ', $file->getUnreadData()['bytes a chunk has no place for']);
		$round = $this->assertHidden($png, ['chunks not in the form of their type' => TPrivacyCategory::UnknownBlock, 'bytes a chunk has no place for' => TPrivacyCategory::UnknownBlock]);
		self::assertSame(['IHDR', 'IDAT', 'IEND'], self::types($round));
		self::assertSame('', $round->getChunk('IEND')->getData());

		// A calibration, a scale and a suggested palette hold what their types define.
		$sound = self::chunk('pCAL', "KEEP-cal\0" . pack('NNCC', 0, 255, 0, 2) . "mm\0" . "0\0" . '1.5e3')
			. self::chunk('sCAL', "\1" . "0.25\0" . '0.5')
			. self::chunk('sPLT', "KEEP-pal\0\x08" . str_repeat("\1\2\3\4\0\5", 2))
			. self::chunk('sPLT', "KEEP-order\0\x08" . "\1\2\3\4\1\0\1\2\3\4\0\xFF\7\2\3\4\0\xFF\7\2\3\4\0\0")
			. self::chunk('sPLT', "KEEP-deep\0\x10" . str_repeat("\1", 10));
		self::assertSame([], TPNG::fromString(self::png($sound))->getUnreadData());
		// Text where they define a number, and a palette that is no whole number of entries.
		$name = 'chunks not in the form of their type';
		foreach ([
			self::chunk('pCAL', "cal\0" . pack('NNCC', 0, 255, 0, 2) . "mm\0" . "0\0" . 'SECRET-param'),
			self::chunk('pCAL', "cal\0" . pack('NNCC', 0, 255, 9, 0) . 'mm'),
			self::chunk('pCAL', "cal\0" . pack('NN', 0, 255)),
			self::chunk('pCAL', 'SECRET-noname'),
			self::chunk('sCAL', "\1" . "SECRET-width\0SECRET-height"),
			self::chunk('sPLT', "pal\0\x08" . 'SECRET-entries'),
			// Entries that do not stand in decreasing order of how often each is used.
			self::chunk('sPLT', "pal\0\x08" . 'SECRET-entries...8'),
			self::chunk('sPLT', "pal\0\x08" . "\1\2\3\4\0\5\1\2\3\4\0\6"),
			self::chunk('sPLT', "pal\0\x10" . str_repeat("\1", 8) . "\0\5" . str_repeat("\1", 8) . "\1\0"),
			self::chunk('sPLT', "pal\0\x07" . str_repeat("\1", 6)),
			self::chunk('sPLT', "pal\0"),
		] as $chunk) {
			$this->assertHidden(self::png($chunk), [$name => TPrivacyCategory::UnknownBlock]);
		}

		// A chunk of a type nobody defines, whether the file calls it critical or not, and
		// one more of a chunk a file holds one of.
		$this->assertHidden(self::png(self::chunk('PRIV', 'SECRET-critical') . self::chunk('prIv', 'SECRET-ancillary')), ['chunks of unknown purpose' => TPrivacyCategory::UnknownBlock]);
		$round = $this->assertHidden(self::png(self::chunk('gAMA', pack('N', 45455)) . self::chunk('gAMA', 'SECRET-second')), ['chunks a file holds one of' => TPrivacyCategory::UnknownBlock]);
		self::assertSame(pack('N', 45455), $round->getChunk('gAMA')->getData());
	}

	public function testAChunkIsHeldToTheFormThisPictureGivesIt()
	{
		// Held to the longest form of its type alone, the transparency of a gray picture kept
		// 254 bytes no decoder reads, a palette of one bit 762, and a chunk shorter than its
		// type -- read by no decoder -- was kept whole.
		// A palette picture is drawn in every index its depth has, a color no pixel is drawn
		// in being a finding of its own.
		$picture = static fn (int $depth, int $color, string $chunks): string => $color === 3
			? self::indexed(1 << $depth, $depth === 1 ? "\0\x40" : "\0" . implode('', array_map(chr(...), range(0, 255))), $chunks, 1, $depth)
			: "\x89PNG\r\n\x1A\n" . self::chunk('IHDR', pack('NNCCCCC', 1, 1, $depth, $color, 0, 0, 0)) . $chunks . self::chunk('IDAT', self::Idat) . self::chunk('IEND', '');
		$black = "\0\0\0\xFF\xFF\xFF";
		TestErrors::throwOnWarnings();
		try {
			// The colors of a palette past those its bit depth gives indexes to are dropped
			// by a decoder, and cut; what goes by the palette is held to the palette as it is
			// written, so that the next scrub finds what this one did.
			$name = 'bytes a chunk has no place for';
			$round = $this->assertHidden($picture(1, 3, self::chunk('PLTE', $black . 'SECRET-onebit..')), [$name => TPrivacyCategory::UnknownBlock]);
			self::assertSame($black, $round->getChunk('PLTE')->getData());
			$round = $this->assertHidden($picture(1, 3, self::chunk('PLTE', $black . 'SECRET-onebit..') . self::chunk('tRNS', "\0\xFF") . self::chunk('bKGD', "\1") . self::chunk('hIST', "\0\1\0\2")), [$name => TPrivacyCategory::UnknownBlock]);
			self::assertSame(['IHDR', 'PLTE', 'tRNS', 'bKGD', 'hIST', 'IDAT', 'IEND'], self::types($round));
			self::assertSame("\0\1\0\2", $round->getChunk('hIST')->getData());
			// A palette of more than 256 colors is cut to them, and what fits them stays.
			$round = $this->assertHidden($picture(8, 3, self::chunk('PLTE', str_repeat("\1\2\3", 256) . 'SECRET-25') . self::chunk('tRNS', "\0\x80") . self::chunk('bKGD', "\2")), [$name => TPrivacyCategory::UnknownBlock]);
			self::assertSame(['IHDR', 'PLTE', 'tRNS', 'bKGD', 'IDAT', 'IEND'], self::types($round));
			self::assertSame(768, strlen($round->getChunk('PLTE')->getData()));
			// A histogram of the palette as it was read has a count too many for it as it is written.
			$round = $this->assertHidden($picture(1, 3, self::chunk('PLTE', $black . 'SECRET-onebit..') . self::chunk('hIST', str_repeat("\0\1", 7))), ['chunks not in the form of their type' => TPrivacyCategory::UnknownBlock, $name => TPrivacyCategory::UnknownBlock]);
			self::assertSame(['IHDR', 'PLTE', 'IDAT', 'IEND'], self::types($round));

			// Any other chunk of a length its type does not have in this picture is passed
			// over whole by a decoder, and goes whole: cut to a length the picture gives it,
			// a transparency no decoder had read made the picture transparent.  So does one
			// this picture has no use for, and a background that is no color of the palette.
			$name = 'chunks not in the form of their type';
			foreach ([
				[8, 0, self::chunk('tRNS', "\0\1" . 'SECRET-gray')],
				[8, 0, self::chunk('tRNS', "\0\x10\0\x10\0\x10")],
				[8, 0, self::chunk('bKGD', "\0\1" . 'SECRET-gray')],
				[8, 0, self::chunk('sBIT', "\x08" . 'SECRET-gray')],
				[8, 0, self::chunk('gAMA', pack('N', 45455) . 'SECRET-gamma')],
				[1, 3, self::chunk('PLTE', $black) . self::chunk('tRNS', "\0\0\0")],
				[1, 3, self::chunk('PLTE', $black) . self::chunk('tRNS', "\0\xFF" . 'SECRET-alphas')],
				[1, 3, self::chunk('PLTE', $black) . self::chunk('hIST', "\0\1\0\2" . 'SECRET-counts')],
				[1, 3, self::chunk('PLTE', $black) . self::chunk('bKGD', "\1" . 'SECRET-index')],
				[1, 3, self::chunk('PLTE', $black) . self::chunk('bKGD', "\2")],
				[8, 0, self::chunk('PLTE', str_repeat("\1\2\3", 4)) . self::chunk('hIST', str_repeat("\0\1", 5))],
				[8, 2, self::chunk('PLTE', str_repeat("\1\2\3", 260)) . self::chunk('hIST', str_repeat("\0\1", 260))],
				[8, 2, self::chunk('PLTE', str_repeat("\1\2\3", 4) . 'SECRET-part')],
				[8, 0, self::chunk('cHRM', 'SECRET-short')],
				[8, 0, self::chunk('gAMA', 'abc')],
				[8, 0, self::chunk('PLTE', "\0\0\0" . 'SECRET-graypalette')],
				[8, 4, self::chunk('tRNS', "\0\1")],
				[8, 6, self::chunk('tRNS', 'SECRET-alpha')],
				[8, 2, self::chunk('hIST', "\0\1")],
				[1, 3, self::chunk('PLTE', $black) . self::chunk('hIST', "\0")],
				[8, 2, self::chunk('acTL', "\0\0\0\1")],
			] as [$depth, $color, $chunks]) {
				$round = $this->assertHidden($picture($depth, $color, $chunks), [$name => TPrivacyCategory::UnknownBlock]);
				self::assertSame(['IHDR', 'IDAT', 'IEND'], array_values(array_diff(self::types($round), ['PLTE'])));
			}
		} finally {
			TestErrors::restore();
		}
		// What the header says it may have, it keeps: a palette, its alphas and a background.
		$sound = $picture(8, 3, self::chunk('PLTE', "\0\0\0\xFF\xFF\xFF") . self::chunk('tRNS', "\0") . self::chunk('bKGD', "\1") . self::chunk('sBIT', "\x08\x08\x08"));
		self::assertSame([], TPNG::fromString($sound)->getUnreadData());
		$sound = $picture(16, 6, self::chunk('PLTE', str_repeat("\1", 768)) . self::chunk('bKGD', str_repeat("\1", 6)) . self::chunk('sBIT', "\x10\x10\x10\x10"));
		self::assertSame([], TPNG::fromString($sound)->getUnreadData());
	}

	public function testAColorNoPixelIsDrawnInIsZeroedInThePalette()
	{
		TestExtensions::requireZlib();
		// An entry of the palette that no pixel is drawn in is shown by no decoder: three
		// bytes of anything.  As in a GIF it is made black and never cut, so that every
		// index keeps its place.  Pixels are drawn in 0 and 1, the first clear color is 5
		// and the background 6; the alpha and the count of an unused color go with it.
		$name = 'colors no pixel uses';
		$count = "\0\1";
		$none = "\0\0";
		$png = self::indexed(
			2,
			"\0\0\1\1\1\0",
			self::chunk('PLTE', 'KEEP-a' . 'SECRET-01' . 'KEEP-b' . 'SECRET-02' . str_repeat("\0", 9))
				. self::chunk('tRNS', "\xFF\x80" . "ab\xFF" . "\0\xFF" . "c\0\xFF" . "x\xFF")
				. self::chunk('bKGD', "\6")
				. self::chunk('hIST', $count . $count . 'ab' . $none . 'cd' . $count . $count . $none . $none . $none . $none . 'ef' . $none),
			2
		);
		self::assertSame('1 color table, 24 bytes: 8 entries that no pixel of the picture is drawn in, nor the background or a transparent color named', TPNG::fromString($png)->getUnreadData()[$name]);
		$round = $this->assertHidden($png, [$name => TPrivacyCategory::UnknownBlock], ['KEEP-a', 'KEEP-b']);
		self::assertSame('KEEP-a' . str_repeat("\0", 9) . 'KEEP-b' . str_repeat("\0", 18), $round->getChunk('PLTE')->getData());
		self::assertSame("\xFF\x80\xFF\xFF\xFF\0\xFF\xFF\0\xFF\xFF\xFF", $round->getChunk('tRNS')->getData());
		self::assertSame($count . $count . str_repeat($none, 3) . $count . $count . str_repeat($none, 6), $round->getChunk('hIST')->getData());
		// Read lazily, the picture is gone through from its source and the file is the same.
		$source = TestIOHelper::dataResource($png);
		$lazy = TPNG::fromStreamLazy($source);
		self::assertSame(1, $lazy->clearPrivateData());
		$target = TestIOHelper::memoryResource();
		$lazy->streamTo($target);
		self::assertSame(bin2hex($round->toBinary()), bin2hex(TestIOHelper::contents($target)));

		// One entry, and what goes by a palette in a form no decoder takes: neither counts,
		// since the scrub that zeroes the color removes them.
		$file = TPNG::fromString(self::indexed(1, "\0\0", self::chunk('PLTE', "abcdef") . self::chunk('bKGD', "\1\1") . self::chunk('tRNS', "\xFF\0\0")));
		self::assertStringStartsWith('1 color table, 3 bytes: 1 entry that no pixel', $file->getUnreadData()[$name]);
		self::assertSame(2, $file->clearPrivateData());
		self::assertSame(["abc\0\0\0", 0], [$file->getChunk('PLTE')->getData(), TPNG::fromString($file->toBinary())->clearPrivateData()]);
		// The palette of a truecolor picture is a suggestion, and no index is into it.
		self::assertSame([], TPNG::fromString(self::png(self::chunk('PLTE', 'abc'), '', null))->getUnreadData(TPrivacyCategory::TrailingData));
	}

	public function testTheFramesOfAnAnimationUseThePalette()
	{
		TestExtensions::requireZlib();
		// The default image is drawn in color 0, the first frame played in 1 and the second,
		// of two rows of one pixel, in 2; the frame past them is played by no decoder.
		$control = static fn (int $sequence, int $width, int $height): string => self::chunk('fcTL', pack('NNNNNnnCC', $sequence, $width, $height, 0, 0, 1, 10, 0, 0));
		$data = static fn (int $sequence, string $rows): string => self::chunk('fdAT', pack('N', $sequence) . self::stored($rows));
		$frames = $control(0, 2, 1) . $data(1, "\0\1\1") . $control(2, 1, 2) . $data(3, "\0\2\2\0");
		$palette = self::chunk('acTL', pack('NN', 2, 0)) . self::chunk('PLTE', 'KEEP-frms' . 'SECRET-un');
		$round = $this->assertHidden(
			self::indexed(2, "\0\0\0", $palette, 1, 8, $frames . $control(4, 1, 1) . $data(5, "\0\3")),
			['animation chunks no frame reaches' => TPrivacyCategory::UnknownBlock, 'colors no pixel uses' => TPrivacyCategory::UnknownBlock],
			['KEEP-frms']
		);
		self::assertSame('KEEP-frms' . str_repeat("\0", 9), $round->getChunk('PLTE')->getData());

		// A frame that holds no data, or a frame control too short to say its size, leaves
		// it unsaid what is drawn there.
		foreach ([$control(0, 2, 1) . $control(1, 1, 1) . $data(2, "\0\1"), self::chunk('fcTL', "\0\0\0\0") . $data(1, "\0\1")] as $broken) {
			$file = TPNG::fromString(self::indexed(2, "\0\0\0", $palette, 1, 8, $broken));
			self::assertArrayHasKey('colors not judged', $file->getUnreadData());
			self::assertArrayNotHasKey('colors no pixel uses', $file->getUnreadData());
		}
	}

	public function testColorsAreNotJudgedWhereNotEveryPixelWasLookedAt()
	{
		TestExtensions::requireZlib();
		$palette = self::chunk('PLTE', "\1\2\3" . 'KEEP-kept');
		$said = '%d entries of the palette that no pixel was found drawn in, but not every pixel was looked at (%s): kept';
		foreach ([
			'the image data ends before the last row of a picture' => self::indexed(2, "\0\0\0", $palette, 2),
			'a row is written through a filter the format does not define' => self::indexed(2, "\0\0\0\5\0\0", $palette, 2),
			'a picture states no pixels' => self::indexed(0, "\0\0", $palette),
			'the picture states a bit depth no palette index has' => self::indexed(1, "\0\0\0", $palette, 1, 16),
		] as $reason => $png) {
			$file = TPNG::fromString($png);
			self::assertSame(['colors not judged' => sprintf($said, str_starts_with($reason, 'a picture') || str_starts_with($reason, 'the picture') ? 4 : 3, $reason)], $file->getUnreadData());
			self::assertSame([], $file->getUnreadData(TPrivacyCategory::UnreadCarrier));
			self::assertSame(0, $file->clearPrivateData());
			self::assertSame($png, $file->toBinary());
		}
		// Image data that is not measured: both are said.
		$png = str_replace(self::chunk('IDAT', self::stored("\0\0")), self::chunk('IDAT', substr(self::stored("\0\0"), 0, 9)), self::indexed(1, "\0\0", $palette));
		self::assertSame(['image data not measured', 'colors not judged'], array_keys(TPNG::fromString($png)->getUnreadData()));
		self::assertStringStartsWith('1 entry of the palette that', TPNG::fromString(self::indexed(1, "\0\0", self::chunk('PLTE', 'KEEP-1'), 2))->getUnreadData()['colors not judged']);
		self::assertStringContainsString('the image data is not measured', TPNG::fromString($png)->getUnreadData()['colors not judged']);
		// Once every color was met, it does not matter what of the picture was not looked at.
		self::assertSame([], TPNG::fromString(self::indexed(4, "\0\0\1\2\3", $palette, 2))->getUnreadData());

		// The picture is looked through up to the work the file is given.
		$png = self::indexed(2, "\0\0\0\0\1\0", $palette, 2);
		$file = TPNG::fromString($png);
		self::assertSame(TPNG::MaxPaletteWork, $file->getMaxPaletteWork());
		$seen = [];
		foreach ([0, 2 * TPNGPaletteScan::RowWork - 1, 2 * TPNGPaletteScan::RowWork, null] as $work) {
			$file->setMaxPaletteWork($work);
			$seen[] = array_keys($file->getUnreadData());
		}
		self::assertSame([['colors not judged'], ['colors not judged'], ['colors no pixel uses'], ['colors no pixel uses']], $seen);
		$file->setMaxPaletteWork(0);
		self::assertStringContainsString('setMaxPaletteWork() raises): kept', $file->getUnreadData()['colors not judged']);
		self::assertSame(0, $file->clearPrivateData());
		self::assertSame($png, $file->toBinary());
		$file->setMaxPaletteWork(5);
		try {
			$file->setMaxPaletteWork(-1);
			self::fail('work under zero was taken');
		} catch (TInvalidDataValueException $e) {
			self::assertStringContainsString('-1', $e->getMessage());
		}
		self::assertSame(5, $file->getMaxPaletteWork());
		// A row longer than a compressed chunk may inflate to is not held.
		TPNG::setMaxInflatedSize(1);
		$file->setMaxPaletteWork(null);
		self::assertStringContainsString('longer than the 1 bytes', $file->getUnreadData()['colors not judged']);
		// Without zlib no picture is looked at, and nothing is said of its colors.
		self::assertSame([], TPngNoZlib::fromString($png)->getUnreadData());
	}

	public function testTheFormOfThePictureIsReadOnceForTheChunksAScrubCuts()
	{
		// What the picture's header and palette give is found by going through the chunks,
		// and was found again for every chunk a scrub cut: 8,000 frame controls past their
		// length held a scrub for ten seconds.
		$controls = '';
		for ($i = 0; $i < 200; $i++) {
			$controls .= self::chunk('fcTL', pack('NNNNNnnCC', $i, 1, 1, 0, 0, 1, 10, 0, 0) . 'x');
		}
		$file = TPngCountingLookups::fromString(self::png(self::chunk('acTL', pack('NN', 200, 0)) . $controls));
		self::assertSame(1, $file->clearPrivateData(TPrivacyCategory::UnknownBlock));
		self::assertLessThan(100, $file->lookups);
		self::assertSame([26], array_values(array_unique(array_map(static fn ($chunk): int => strlen($chunk->getData()), array_filter($file->getChunks(), static fn ($chunk): bool => $chunk->getType() === 'fcTL')))));
	}

	public function testTheUnitOfACalibrationGoesWithItsName()
	{
		$png = self::png(
			self::chunk('pCAL', "SECRET-name\0" . pack('NNCC', 0, 255, 0, 1) . "SECRET-unit\0" . '2.5')
			. self::chunk('pCAL', "SECRET-second\0" . pack('NNCC', 0, 255, 0, 0) . 'SECRET-unit2')
			. self::chunk('sPLT', 'SECRET-noname'),
		);
		$file = TPNG::fromString($png);
		self::assertSame(0, $file->clearPrivateData(TPrivacyCategory::Author));
		self::assertSame(2, $file->clearPrivateData(TPrivacyCategory::Description));
		self::assertSame("calibration\0" . pack('NNCC', 0, 255, 0, 1) . "\0" . '2.5', $file->getChunks()[1]->getData());
		self::assertSame("calibration 2\0" . pack('NNCC', 0, 255, 0, 0), $file->getChunks()[2]->getData());
		self::assertSame(0, $file->clearPrivateData(TPrivacyCategory::Description), 'a name it has already is not given again');
	}

	// ─── Text chunks ─────────────────────────────────────────────────────────

	public function testTextIsRemovedByWhatItsKeywordSays()
	{
		$texts = [
			'date:create' => 'SECRET-datecreate', 'date:modify' => 'SECRET-datemodify', 'create-date' => 'SECRET-createdate',
			'Creation Time' => 'SECRET-creationtime', 'exif:DateTimeOriginal' => 'SECRET-exifdate', 'Thumb::MTime' => 'SECRET-mtime',
			'Artist' => 'SECRET-artist', 'author' => 'SECRET-lowercase', 'Author' => 'SECRET-author', 'icc:copyright' => 'SECRET-rights',
			'Make' => 'SECRET-make', 'exif:Model' => 'SECRET-model',
			'GPSLatitude' => 'SECRET-latitude', 'exif:GPSLongitude' => 'SECRET-longitude',
			'Software' => 'SECRET-software', 'parameters' => 'SECRET-prompt',
			'Title' => 'SECRET-title',
		];
		$chunks = '';
		foreach ($texts as $keyword => $text) {
			$chunks .= self::text($keyword, $text);
		}
		$left = static function (int $types) use ($chunks): array {
			$file = TPNG::fromString(self::png($chunks));
			$before = count($file->getChunks());
			$removed = $file->clearPrivateData($types);
			self::assertSame($before - count($file->getChunks()), $removed, 'each chunk removed is counted');
			return self::markers($file->toBinary());
		};
		$all = self::markers(self::png($chunks));
		self::assertSame([], TPNG::fromString(self::png($chunks))->getUnreadData(), 'every keyword is one that is known');
		self::assertSame(['SECRET-createdate', 'SECRET-creationtime', 'SECRET-datecreate', 'SECRET-datemodify', 'SECRET-exifdate', 'SECRET-mtime'], array_values(array_diff($all, $left(TPrivacyCategory::Timestamp))));
		self::assertSame(['SECRET-artist', 'SECRET-author', 'SECRET-lowercase', 'SECRET-rights'], array_values(array_diff($all, $left(TPrivacyCategory::Author))));
		self::assertSame(['SECRET-make', 'SECRET-model'], array_values(array_diff($all, $left(TPrivacyCategory::CameraModel))));
		self::assertSame(['SECRET-latitude', 'SECRET-longitude'], array_values(array_diff($all, $left(TPrivacyCategory::Location))));
		self::assertSame(['SECRET-prompt', 'SECRET-software'], array_values(array_diff($all, $left(TPrivacyCategory::Software))));
		self::assertSame([], $left(TPrivacyCategory::Description), 'every text chunk is text about the picture');
		self::assertSame($all, $left(TPrivacyCategory::Interoperability));
	}

	public function testTextUnderAKeywordOfNoKnownPurposeIsReported()
	{
		// A scrub of one category cannot say such text is not of that category, so the
		// report names it; a scrub of descriptions removes it as it does all text.
		$png = self::png(self::text('X-Owner-Badge', 'SECRET-badge') . self::text('zz:unheard', 'SECRET-unheard') . self::chunk('tEXt', 'SECRET-nokeyword'));
		$this->assertHidden($png, ['text chunks of unknown purpose' => TPrivacyCategory::UnknownBlock]);
		$file = TPNG::fromString($png);
		self::assertSame(0, $file->clearPrivateData(TPrivacyCategory::Author | TPrivacyCategory::Timestamp));
		self::assertStringStartsWith('3 chunks, ', $file->getUnreadData()['text chunks of unknown purpose']);
		self::assertSame(1, $file->clearPrivateData(TPrivacyCategory::UnknownBlock), 'as one kind of unknown block');
		self::assertSame(3, TPNG::fromString($png)->clearPrivateData(TPrivacyCategory::Description), 'or chunk by chunk, as text');
		self::assertSame(3, TPNG::fromString($png)->clearPrivateData(), 'and counted so by a scrub of everything');
	}

	public function testTheTimeAPictureWasChangedGoesWithTimestamps()
	{
		$png = self::png(self::chunk('tIME', pack('nCCCCC', 2026, 5, 4, 10, 11, 12)));
		$file = TPNG::fromString($png);
		self::assertSame(0, $file->clearPrivateData(TPrivacyCategory::Author));
		self::assertSame(1, $file->clearPrivateData(TPrivacyCategory::Timestamp));
		self::assertSame(['IHDR', 'IDAT', 'IEND'], self::types($file));
	}

	// ─── Where the image data ends ───────────────────────────────────────────

	public function testImageDataAfterTheEndOfThePictureIsFound()
	{
		TestExtensions::requireZlib();
		$name = 'image data after the end of the picture';
		// A second chunk the stream never reaches, and bytes after its end in the chunk it ends in.
		$round = $this->assertHidden(self::png('', '', self::chunk('IDAT', self::Idat) . self::chunk('IDAT', 'SECRET-second') . self::chunk('IDAT', '')), [$name => TPrivacyCategory::UnknownBlock]);
		self::assertSame(['IHDR', 'IDAT', 'IDAT', 'IEND'], self::types($round), 'a chunk that holds nothing hides nothing');
		$round = $this->assertHidden(self::png('', '', self::chunk('IDAT', self::Idat . 'SECRET-tail')), [$name => TPrivacyCategory::UnknownBlock]);
		self::assertSame(self::Idat, $round->getChunk('IDAT')->getData());
		// A stream split over chunks ends in the last of them.
		$split = self::chunk('IDAT', substr(self::Idat, 0, 4)) . self::chunk('IDAT', substr(self::Idat, 4) . 'SECRET-tail') . self::chunk('IDAT', 'SECRET-third');
		$file = TPNG::fromString(self::png('', '', $split));
		self::assertStringStartsWith('2 chunks, 23 bytes', $file->getUnreadData()[$name]);
		self::assertSame(1, $file->clearPrivateData(TPrivacyCategory::UnknownBlock));
		self::assertSame(self::png('', '', self::chunk('IDAT', substr(self::Idat, 0, 4)) . self::chunk('IDAT', substr(self::Idat, 4))), $file->toBinary());

		// A picture cut short has no end for anything to follow, and what it holds is not
		// known to be the picture's: it is reported, and kept.
		$file = TPNG::fromString(self::png('', '', self::chunk('IDAT', substr(self::Idat, 0, 6))));
		self::assertSame(['image data not measured'], array_keys($file->getUnreadData()));
		self::assertSame(0, $file->clearPrivateData());
		// Nothing is measured for a scrub or a report that did not ask.
		$file = TPNG::fromString(self::png('', '', self::chunk('IDAT', self::Idat . 'SECRET-tail')));
		self::assertSame([], $file->getUnreadData(TPrivacyCategory::UnreadCarrier | TPrivacyCategory::TrailingData));
		self::assertSame(0, $file->clearPrivateData(TPrivacyCategory::All & ~TPrivacyCategory::UnknownBlock));
		self::assertSame(['SECRET-tail'], self::markers($file->toBinary()));
		// Nor where there is nothing to measure with.
		self::assertSame([], TPngNoZlib::fromString(self::png('', '', self::chunk('IDAT', self::Idat . 'SECRET-tail')))->getUnreadData());
	}

	public function testImageDataThatCannotBeMeasuredIsReportedAndKept()
	{
		TestExtensions::requireZlib();
		// Image data that is no stream: the picture, or what is left of one, is not the
		// scrub's to remove, and the report says it was not looked into.
		$png = self::png('', '', self::chunk('IDAT', 'KEEP-notastream'));
		$file = TPNG::fromString($png);
		self::assertSame(['image data not measured'], array_keys($file->getUnreadData()));
		self::assertStringContainsString('not a compressed stream', $file->getUnreadData()['image data not measured']);
		self::assertSame([], $file->getUnreadData(TPrivacyCategory::UnreadCarrier));
		self::assertSame(0, $file->clearPrivateData());
		self::assertSame($png, $file->toBinary());

		// More picture than is measured.
		$noise = implode('', array_map(static fn (int $i): string => md5((string) $i, true), range(1, 400)));
		$png = self::png('', '', self::chunk('IDAT', gzcompress($noise) . 'KEEP-tail'));
		self::assertStringContainsString('more than the 4096 bytes', TPngShortMeasure::fromString($png)->getUnreadData()['image data not measured']);
		self::assertArrayHasKey('image data after the end of the picture', TPNG::fromString($png)->getUnreadData());

		// Apple's optimized pictures hold a stream with no zlib header about it.
		$raw = substr(self::Idat, 2, -4);
		$png = "\x89PNG\r\n\x1A\n" . self::chunk('CgBI', "\x50\0\x20\x02") . substr(self::png('', '', self::chunk('IDAT', $raw . 'SECRET-tail')), 8);
		$this->assertHidden($png, ['image data after the end of the picture' => TPrivacyCategory::UnknownBlock]);
	}

	public function testFrameDataIsMeasuredFrameByFrame()
	{
		TestExtensions::requireZlib();
		$control = static fn (int $sequence): string => self::chunk('fcTL', pack('NNNNNnnCC', $sequence, 1, 1, 0, 0, 1, 10, 0, 0));
		$data = static fn (int $sequence, string $bytes): string => self::chunk('fdAT', pack('N', $sequence) . $bytes);
		$animation = self::chunk('acTL', pack('NN', 2, 0));
		// The default image is the first frame; the second holds a tail, a chunk past its
		// end, and a chunk of a sequence number alone.
		$png = self::png($animation . $control(0), $control(1) . $data(2, self::Idat . 'SECRET-tail') . $data(3, 'SECRET-past') . $data(4, ''));
		$file = TPNG::fromString($png);
		self::assertStringStartsWith('2 chunks, 26 bytes', $file->getUnreadData()['image data after the end of the picture']);
		self::assertSame(1, $file->clearPrivateData(TPrivacyCategory::UnknownBlock));
		self::assertSame(self::png($animation . $control(0), $control(1) . $data(2, self::Idat) . $data(3, '')), $file->toBinary(), 'the chunks that stay are numbered again');
		self::assertSame([], $file->getUnreadData());

		// Frame data no frame control introduces, and animation chunks in a file that is
		// no animation, are read by no decoder.
		$name = 'animation chunks no frame reaches';
		$this->assertHidden(self::png($animation . $control(0) . $data(1, 'SECRET-before'), $data(2, 'SECRET-orphan') . $control(3) . $data(4, self::Idat)), [$name => TPrivacyCategory::UnknownBlock]);
		$this->assertHidden(self::png($control(0), $control(1) . $data(2, 'SECRET-still')), [$name => TPrivacyCategory::UnknownBlock]);
		$frames = TPNG::fromString(self::png($animation . $control(0), $data(1, 'SECRET-orphan') . $control(2) . $data(3, self::Idat)))->getApngFrames();
		self::assertSame([self::Idat, self::Idat], [$frames[0]->getData(), $frames[1]->getData()], 'frame data no frame control introduces is no frame\'s');
	}

	public function testFramesNoDecoderPlaysAreReported()
	{
		TestExtensions::requireZlib();
		// A decoder plays as many frames as the animation control states, and none where it
		// states none or stands after the image data: the frames past those were whole
		// pictures a scrub kept and never reported.
		$control = static fn (int $sequence): string => self::chunk('fcTL', pack('NNNNNnnCC', $sequence, 1, 1, 0, 0, 1, 10, 0, 0));
		$data = static fn (int $sequence, string $bytes): string => self::chunk('fdAT', pack('N', $sequence) . $bytes);
		$name = 'animation chunks no frame reaches';
		$frames = $control(1) . $data(2, self::Idat . 'SECRET-frame');
		$round = $this->assertHidden(self::png(self::chunk('acTL', pack('NN', 1, 0)) . $control(0), $frames), [$name => TPrivacyCategory::UnknownBlock]);
		self::assertSame(['IHDR', 'acTL', 'fcTL', 'IDAT', 'IEND'], self::types($round));
		$this->assertHidden(self::png(self::chunk('acTL', pack('NN', 0, 0)) . $control(0), $frames), [$name => TPrivacyCategory::UnknownBlock]);
		$late = self::png($control(0), self::chunk('acTL', pack('NN', 2, 0)) . $frames);
		self::assertArrayHasKey($name, TPNG::fromString($late)->getUnreadData());
	}

	public function testImageDataWhoseStreamDoesNotEndIsReportedAndKept()
	{
		TestExtensions::requireZlib();
		// A stream that runs out before its end says nothing of where the picture ends, so
		// nothing is known of what it holds past the rows: it was neither cut nor reported.
		$stream = gzcompress(str_repeat("\0\1", 400), 0);
		$png = self::png('', '', self::chunk('IDAT', substr($stream, 0, 40) . 'SECRET-noend'));
		$file = TPNG::fromString($png);
		self::assertSame(['image data not measured'], array_keys($file->getUnreadData(TPrivacyCategory::UnknownBlock)));
		self::assertSame(0, $file->clearPrivateData());
		self::assertSame($png, $file->toBinary(), 'the picture is not the scrub\'s to remove');
	}

	public function testTheFramesOfAnAnimationAreMeasuredInOnePassOverTheChunks()
	{
		TestExtensions::requireZlib();
		// Whether a file is one of Apple's optimized pictures says how every stream of it
		// is wrapped.  It was looked up for each frame, each time by a search of every
		// chunk: an animation of fourteen thousand frames, 896 kilobytes, held a scrub and
		// a report for a quarter of a minute.  It is found in the one pass that finds the
		// frames, so the chunks are searched no more often for many frames than for few.
		$control = static fn (int $sequence): string => self::chunk('fcTL', pack('NNNNNnnCC', $sequence, 1, 1, 0, 0, 1, 10, 0, 0));
		$data = static fn (int $sequence, string $bytes): string => self::chunk('fdAT', pack('N', $sequence) . $bytes);
		$animation = static function (int $frames, string $stream, string $tail = 'SECRET-tail') use ($control, $data): string {
			$chunks = '';
			for ($i = 1; $i <= $frames; $i++) {
				$chunks .= $control(2 * $i - 1) . $data(2 * $i, $stream . ($i === $frames ? $tail : ''));
			}
			return self::png(self::chunk('acTL', pack('NN', $frames + 1, 0)) . $control(0), $chunks, self::chunk('IDAT', $stream));
		};
		$lookups = [];
		foreach ([2, 80] as $frames) {
			$file = TPngCountingLookups::fromString($animation($frames, self::Idat));
			self::assertStringStartsWith('1 chunk, 11 bytes', $file->getUnreadData()['image data after the end of the picture']);
			self::assertSame(1, $file->clearPrivateData());
			$lookups[] = $file->lookups;
			self::assertSame($animation($frames, self::Idat, ''), $file->toBinary(), 'the last frame ends where its stream does');
		}
		self::assertSame($lookups[0], $lookups[1], 'no chunk is looked up once for each frame');

		// Every frame of one of Apple's is a stream with no zlib header about it, as its picture is.
		$apple = "\x89PNG\r\n\x1A\n" . self::chunk('CgBI', "\x50\0\x20\x02") . substr($animation(3, substr(self::Idat, 2, -4)), 8);
		$this->assertHidden($apple, ['image data after the end of the picture' => TPrivacyCategory::UnknownBlock]);
	}
}

/** A PNG that counts how often a compressed chunk is inflated, and lists its further copies. */
class TPngCounting extends TPNG
{
	/** @var int How many streams were inflated. */
	public int $inflated = 0;

	protected function inflate(string $data): false|string
	{
		$this->inflated++;
		return parent::inflate($data);
	}

	public function copies(): array
	{
		return $this->findFurtherCopies();
	}
}

/** A PNG that counts how often its chunks are searched for one of a type. */
class TPngCountingLookups extends TPNG
{
	/** @var int How many times a chunk was looked up by its type. */
	public int $lookups = 0;

	public function getChunk(string $type): ?TImageChunk
	{
		$this->lookups++;
		return parent::getChunk($type);
	}
}

/** A PNG on an installation without ext-zlib. */
class TPngNoZlib extends TPNG
{
	protected function hasZlib(): bool
	{
		return false;
	}
}

/** A PNG whose own scrub writes an Exif block. */
class TPngWritesExif extends TPNG
{
	protected function clearFormatPrivateData(int $types): int
	{
		$exif = new TEXIF();
		$exif->setValueByName('Orientation', 1);
		$this->setEXIF($exif);
		return parent::clearFormatPrivateData($types);
	}
}

/** A PNG whose scrub writes a resource block of its own. */
class TPngWritesBlock extends TPNG
{
	protected function clearFormatPrivateData(int $types): int
	{
		$this->setPhotoshopIRB(TPhotoshopIRB::parse('8BIM' . pack('n', 0x03ED) . "\0\0" . pack('N', 16) . str_repeat("\0", 16)));
		return parent::clearFormatPrivateData($types);
	}
}

/** A PNG with an inflation ceiling of its own, that hands out a raw profile. */
class TPngSmallInflation extends TPNG
{
	public const MaxInflatedSize = 64;

	public function rawProfile(string $keyword): ?string
	{
		return $this->getRawProfile($keyword);
	}
}

/** The graphics facade of an installation whose library writes no PNG. */
class TPngNoEncoderGraphics extends TImageGraphics
{
	public static function encode(\GdImage|\Imagick $image, string $format = 'jpeg', int $quality = 75): false|string
	{
		return false;
	}
}

/** A PNG whose pictures cannot be encoded. */
class TPngNoEncoder extends TPNG
{
	public const GraphicsClass = TPngNoEncoderGraphics::class;
}

/** A PNG that measures little image data. */
class TPngShortMeasure extends TPNG
{
	public const MaxMeasuredImageData = 4096;
}
