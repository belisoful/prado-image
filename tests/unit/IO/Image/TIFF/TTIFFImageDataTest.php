<?php

use Prado\Exceptions\TInvalidDataValueException;
use Prado\Exceptions\TIOException;
use Prado\IO\Compression\TCCITTFaxCompressor;
use Prado\IO\Compression\TLZWCompressor;
use Prado\IO\Image\TImageFile;
use Prado\IO\Image\TImageGraphics;
use Prado\IO\Compression\TPackBitsCompressor;
use Prado\IO\Image\Meta\TEXIF;
use Prado\IO\Image\TPrivacyCategory;
use Prado\IO\Image\TSourceRange;
use Prado\IO\Image\TIFF\TTIFFDataType;
use Prado\IO\Image\TIFF\TTIFFIfd;
use Prado\IO\Image\TIFF\TTIFFRaster;
use Prado\IO\Image\TTIFF;

/** A raster decoder of an installation without ext-zlib. */
class TNoZlibRaster extends TTIFFRaster
{
	protected static function hasZlib(): bool
	{
		return false;
	}
}

/** A TIFF file of an installation without ext-zlib. */
class TNoZlibTIFF extends TTIFF
{
	public const RasterClass = TNoZlibRaster::class;
}

/** A TIFF file that reads no more than four bytes after the picture data of a block left in its source. */
class TShortSlackTIFF extends TTIFF
{
	protected const MaxSlackRead = 4;
}

/**
 * What a strip or a tile holds after its picture data: a strip is as long as its byte
 * count says and the picture as long as its rows, so what the count states beyond them is
 * read by no decoder.  It is measured where the coding tells where the picture ends, and
 * is then of unknown purpose; where it does not, the block is reported as not measured.
 */
class TTIFFImageDataTest extends PHPUnit\Framework\TestCase
{
	private const Slack = 'what a strip or a tile holds after the last byte its rows are decoded from';

	/** The eight bytes of a gray picture four pixels wide and two high. */
	private const Rows = "\x10\x20\x30\x40\x50\x60\x70\x80";

	/**
	 * Builds a TIFF of a gray picture four pixels wide and two high.
	 * @param string[] $blocks The strips or tiles.
	 * @param array<int, array{0: int, 1: array}> $tags Fields over the ones every such picture has.
	 * @param int $offsetsTag The offsets field: 273 for strips, 324 for tiles.
	 * @param int $pages How many pages the file has, each that picture.
	 */
	private function tiffOf(array $blocks, array $tags = [], int $offsetsTag = 273, int $pages = 1): string
	{
		$exif = new TEXIF();
		$exif->setSignature('');
		$tags += [
			256 => [TTIFFDataType::ULong, [4]], 257 => [TTIFFDataType::ULong, [2]], 258 => [TTIFFDataType::UShort, [8]],
			259 => [TTIFFDataType::UShort, [1]], 262 => [TTIFFDataType::UShort, [1]], 277 => [TTIFFDataType::UShort, [1]],
			278 => [TTIFFDataType::ULong, [2]],
		];
		for ($page = 0; $page < $pages; $page++) {
			$ifd = $exif->getIfd0();
			if ($page > 0) {
				$exif->getTiff()->addIfd($ifd = new TTIFFIfd());
			}
			foreach ($tags as $id => [$type, $values]) {
				if ($values !== []) {
					$ifd->setTagValues($id, $type, $values);
				}
			}
			$offsets = $ifd->setTagValues($offsetsTag, TTIFFDataType::ULong, array_fill(0, count($blocks), 0));
			$ifd->setTagValues($offsetsTag === 273 ? 279 : 325, TTIFFDataType::ULong, array_map('strlen', $blocks));
			$offsets->setExternalData($blocks);
		}
		return $exif->toBinary();
	}

	/** Opens a TIFF lazily, which leaves its strips and tiles in the stream. */
	private function lazily(string $bytes, string $class = TTIFF::class): TTIFF
	{
		$stream = fopen('php://temp', 'w+b');
		fwrite($stream, $bytes);
		return $class::fromStreamLazy($stream);
	}

	/** Measures the first image of a TIFF: what its blocks hold of the picture, and how many were not measured. */
	private function measured(string $bytes): array
	{
		return array_slice(TTIFFRaster::measureBlocks(TTIFF::fromString($bytes)->getEXIF()->getIfd0()), 0, 2);
	}

	public function testBytesAfterThePictureDataOfAStripAreFoundAndTakenAway()
	{
		// The text a strip held after its picture stayed through every scrub, unreported.
		$codings = [
			1 => self::Rows,
			5 => TLZWCompressor::compress(self::Rows),
			32773 => TPackBitsCompressor::compress(self::Rows),
		];
		$faults = [];
		foreach ($codings as $compression => $coded) {
			$bytes = $this->tiffOf([$coded . 'SECRET-slack'], [259 => [TTIFFDataType::UShort, [$compression]]]);
			$tiff = TTIFF::fromString($bytes);
			$before = TTIFFRaster::toRgb($tiff->getEXIF()->getIfd0(), 4, 2, false);
			$report = $tiff->getUnreadData();
			$kept = $tiff->clearPrivateData(TPrivacyCategory::Location);
			$stillThere = $tiff->getUnreadData(TPrivacyCategory::UnknownBlock);
			$removed = $tiff->clearPrivateData();
			$written = $tiff->toBinary();
			$again = TTIFF::fromString($written);
			$ifd = $again->getEXIF()->getIfd0();
			$state = [
				$report, $kept, $stillThere === $report, $tiff->getUnreadData(TPrivacyCategory::TrailingData), $removed,
				str_contains($written, 'SECRET'), $ifd->getTag(273)->getExternalData(), $ifd->getTag(279)->getIntegers(),
				TTIFFRaster::toRgb($ifd, 4, 2, false) === $before, $again->getUnreadData(), $again->clearPrivateData(),
			];
			$expected = [
				['bytes after the image data' => '1 block, 12 bytes: ' . self::Slack], 0, true, [], 1,
				false, [$coded], [strlen($coded)], true, [], 0,
			];
			if ($state !== $expected) {
				$faults[$compression] = $state;
			}
		}
		self::assertSame([], $faults);
	}

	public function testAPackBitsLiteralThatCarriesBytesPastTheRowsIsCutToThem()
	{
		// One literal packet of twenty bytes, eight of them the rows: the other twelve
		// were measured as picture data and stayed through every scrub.
		$literal = chr(19) . self::Rows . 'SECRET-slack';
		$tiff = TTIFF::fromString($this->tiffOf([$literal], [259 => [TTIFFDataType::UShort, [32773]]]));
		$before = TTIFFRaster::toRgb($tiff->getEXIF()->getIfd0(), 4, 2, false);
		self::assertSame(['bytes after the image data' => '1 block, 12 bytes: ' . self::Slack], $tiff->getUnreadData());
		self::assertSame(1, $tiff->clearPrivateData());
		// Cut, the packet states the eight bytes it keeps, and decodes as it did.
		$ifd = TTIFF::fromString($tiff->toBinary())->getEXIF()->getIfd0();
		self::assertSame([chr(7) . self::Rows], $ifd->getTag(273)->getExternalData());
		self::assertSame($before, TTIFFRaster::toRgb($ifd, 4, 2, false));
		self::assertSame(0, $tiff->clearPrivateData());
	}

	public function testZerosAfterThePictureDataArePaddingAndAreLeft()
	{
		$bytes = $this->tiffOf([self::Rows . "\0\0\0"]);
		$tiff = TTIFF::fromString($bytes);
		self::assertSame([], $tiff->getUnreadData());
		self::assertSame(0, $tiff->clearPrivateData());
		self::assertSame([self::Rows . "\0\0\0"], $tiff->getEXIF()->getIfd0()->getTag(273)->getExternalData());
		// A strip shorter than its rows is what the file holds of it, and is all picture.
		self::assertSame([[], 0], $this->measured($this->tiffOf([substr(self::Rows, 0, 5)])));
		// And a picture with no image data holds none to measure.
		$exif = new TEXIF();
		self::assertSame([[], 0, 0, []], TTIFFRaster::measureBlocks($exif->getIfd0()));
	}

	public function testABlockThePictureHasNoRowsForIsNoneOfIt()
	{
		// Two strips where the rows fill one, and a tile past the last the picture has.
		$tiff = TTIFF::fromString($this->tiffOf([self::Rows, 'SECRET-strip', 'SECRET-other']));
		self::assertSame(['bytes after the image data' => '2 blocks, 24 bytes: ' . self::Slack], $tiff->getUnreadData());
		self::assertSame(1, $tiff->clearPrivateData(TPrivacyCategory::UnknownBlock));
		self::assertSame([self::Rows, '', ''], $tiff->getEXIF()->getIfd0()->getTag(273)->getExternalData());
		self::assertStringNotContainsString('SECRET', $tiff->toBinary());

		$tiles = [322 => [TTIFFDataType::ULong, [4]], 323 => [TTIFFDataType::ULong, [2]], 278 => [TTIFFDataType::ULong, []]];
		$tiff = TTIFF::fromString($this->tiffOf([self::Rows . 'SECRET', 'SECRET-tile'], $tiles, 324));
		self::assertSame(['bytes after the image data' => '2 blocks, 17 bytes: ' . self::Slack], $tiff->getUnreadData());
		self::assertSame(1, $tiff->clearPrivateData());
		self::assertSame([self::Rows, ''], $tiff->getEXIF()->getIfd0()->getTag(324)->getExternalData());
	}

	public function testTileFieldsOfNoEntriesAreMeasuredWithoutAWarning()
	{
		// A picture in strips whose directory states tiles as well, with offsets and
		// counts of no entries: measuring it warned twice, and an application that turns
		// warnings into exceptions could not report on the file or scrub it.
		$entry = static fn (int $id, int $type, int $count, string $value): string => pack('vvV', $id, $type, $count) . str_pad($value, 4, "\0");
		$short = static fn (int $id, int $value): string => $entry($id, 3, 1, pack('v', $value));
		$fields = [
			$short(256, 2), $short(257, 1), $short(258, 8), $short(259, 1), $short(262, 1), null, $short(277, 1), $short(278, 1),
			$entry(279, 4, 1, pack('V', 2)), $short(322, 16), $short(323, 16), $entry(324, 4, 0, ''), $entry(325, 4, 0, ''),
		];
		$fields[5] = $entry(273, 4, 1, pack('V', 8 + 2 + 12 * count($fields) + 4));
		$bytes = "II*\0" . pack('V', 8) . pack('v', count($fields)) . implode('', $fields) . pack('V', 0) . "\x10\x20";
		TestErrors::throwOnWarnings();
		try {
			$tiff = TTIFF::fromString($bytes);
			self::assertSame([[], 1, 0, []], TTIFFRaster::measureBlocks($tiff->getEXIF()->getIfd0()));
			self::assertArrayHasKey('image data not measured', $tiff->getUnreadData());
			self::assertGreaterThan(0, $tiff->clearPrivateData());
		} finally {
			TestErrors::restore();
		}
	}

	public function testImageDataWhoseEndOnlyADecoderOfThePictureCanTellIsReportedAndKept()
	{
		// The older JPEG is laid out by fields of its own, and a coding this library has
		// no decoder for ends where only that decoder says: such a block is kept whole, and
		// the report says that it was not measured.
		$one = 'image data not measured';
		$what = ' whose coding, raster or place does not let the end of the picture data be told without decoding the picture: kept, with whatever follows that end';
		$bytes = $this->tiffOf([self::Rows, self::Rows . 'SECRET'], [259 => [TTIFFDataType::UShort, [6]], 278 => [TTIFFDataType::ULong, [1]]]);
		$tiff = TTIFF::fromString($bytes);
		self::assertSame([$one => '2 strips or tiles' . $what], $tiff->getUnreadData());
		self::assertSame([], $tiff->getUnreadData(TPrivacyCategory::UnreadCarrier | TPrivacyCategory::TrailingData), 'asked of other kinds, nothing is measured');
		self::assertSame(0, $tiff->clearPrivateData());
		self::assertStringContainsString('SECRET', $tiff->toBinary());
		$tiff = TTIFF::fromString($this->tiffOf([self::Rows . 'SECRET'], [259 => [TTIFFDataType::UShort, [32771]]]));
		self::assertSame([$one => '1 strip or tile' . $what], $tiff->getUnreadData());

		// So are the blocks of a raster this library does not model, of a picture with no
		// size, and of one whose size is past anything a file holds.
		$unmeasured = [
			'no width' => $this->tiffOf([self::Rows], [256 => [TTIFFDataType::ULong, []]]),
			'no height' => $this->tiffOf([self::Rows], [257 => [TTIFFDataType::ULong, [0]]]),
			'samples of different depths' => $this->tiffOf([self::Rows], [258 => [TTIFFDataType::UShort, [5, 6, 5]], 277 => [TTIFFDataType::UShort, [3]]]),
			'more samples a pixel than any picture' => $this->tiffOf([self::Rows], [277 => [TTIFFDataType::ULong, [0x10000]]]),
			'color laid out in units' => $this->tiffOf([self::Rows], [
				262 => [TTIFFDataType::UShort, [6]], 258 => [TTIFFDataType::UShort, [8, 8, 8]],
				277 => [TTIFFDataType::UShort, [3]], 530 => [TTIFFDataType::UShort, [2, 2]],
			]),
			'tiles stated and strips held' => $this->tiffOf([self::Rows], [322 => [TTIFFDataType::ULong, [4]], 323 => [TTIFFDataType::ULong, [2]]]),
			'rows longer than a file' => $this->tiffOf([self::Rows], [
				256 => [TTIFFDataType::ULong, [0xFFFFFFFF]], 257 => [TTIFFDataType::ULong, [0xFFFFFFFF]], 278 => [TTIFFDataType::ULong, [0xFFFFFFFF]],
				258 => [TTIFFDataType::UShort, [64]], 339 => [TTIFFDataType::UShort, [3]], 277 => [TTIFFDataType::UShort, [0xFFFF]],
			]),
		];
		self::assertSame(array_fill_keys(array_keys($unmeasured), [[], 1]), array_map($this->measured(...), $unmeasured));

		// Color with a value of each kind for every pixel is laid out as any other samples are.
		$whole = $this->tiffOf([str_repeat("\x10", 24) . 'SECRET'], [
			262 => [TTIFFDataType::UShort, [6]], 258 => [TTIFFDataType::UShort, [8, 8, 8]],
			277 => [TTIFFDataType::UShort, [3]], 530 => [TTIFFDataType::UShort, [1, 1]],
		]);
		self::assertSame([[273 => [0 => 24]], 0], $this->measured($whole));

		// Samples stored a plane to the strip are a strip of one sample for each.
		$planes = $this->tiffOf([self::Rows, self::Rows . 'SECRET', self::Rows], [
			262 => [TTIFFDataType::UShort, [2]], 258 => [TTIFFDataType::UShort, [8, 8, 8]],
			277 => [TTIFFDataType::UShort, [3]], 284 => [TTIFFDataType::UShort, [2]],
		]);
		self::assertSame([[273 => [1 => 8]], 0], $this->measured($planes));

		// A picture stored in tiles that holds strips as well is not stored in those.
		$exif = TTIFF::fromString($this->tiffOf([self::Rows . 'SECRET'], [322 => [TTIFFDataType::ULong, [4]], 323 => [TTIFFDataType::ULong, [2]]], 324))->getEXIF();
		$exif->getIfd0()->setTagValues(273, TTIFFDataType::ULong, [0])->setExternalData(['a strip', 'another']);
		self::assertSame([[324 => [0 => 8]], 2, 0, []], TTIFFRaster::measureBlocks($exif->getIfd0()));
	}

	public function testAFieldThatHidTheEndOfThePictureIsMeasuredPastOnceItIsGone()
	{
		// The image data was measured before the misformed field that kept it from being
		// measured was removed: the strip's tail stayed, and the next scrub found it.
		$bytes = $this->tiffOf([self::Rows . 'SECRET-afterrows'], [339 => [TTIFFDataType::Undefined, "\x09"]]);
		$tiff = TTIFF::fromString($bytes);
		self::assertSame(['EXIF fields holding other than they are defined to', 'image data not measured'], array_keys($tiff->getUnreadData()));
		self::assertSame(2, $tiff->clearPrivateData(), 'the field, and the tail it hid');
		$written = $tiff->toBinary();
		self::assertStringNotContainsString('SECRET', $written);
		self::assertSame([[], 0], [TTIFF::fromString($written)->getUnreadData(), TTIFF::fromString($written)->clearPrivateData()]);

		// Asked to keep what it does not know, the scrub leaves the field, and the tail with it.
		$tiff = TTIFF::fromString($bytes);
		self::assertSame(0, $tiff->clearPrivateData(TPrivacyCategory::All & ~TPrivacyCategory::UnknownBlock));
		self::assertStringContainsString('SECRET', $tiff->toBinary());
	}

	public function testAFaxCodedBlockEndsWithItsLastRowAndTheCodesThatEndIt()
	{
		// A picture sixteen pixels wide and three high, in each of the fax codings: the
		// data is its rows and the codes that end them, and what follows those is found
		// and taken away like the rest.
		$rows = "\xF0\x0F\x00\xFF\xAA\x55";
		$mirror = static fn (string $data): string => implode('', array_map(static fn (string $byte): string => chr(bindec(strrev(str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT)))), str_split($data)));
		$codings = [
			'Modified Huffman' => [2, 0, TCCITTFaxCompressor::ModifiedHuffman],
			'Group 3' => [3, 0, TCCITTFaxCompressor::Group3],
			'Group 3, two-dimensional' => [3, 1, TCCITTFaxCompressor::Group3TwoD],
			'Group 4' => [4, 0, TCCITTFaxCompressor::Group4],
		];
		$expected = [];
		$found = [];
		foreach ($codings as $name => [$compression, $options, $mode]) {
			$coded = TCCITTFaxCompressor::compress($rows, 16, $mode);
			$tags = [
				256 => [TTIFFDataType::ULong, [16]], 257 => [TTIFFDataType::ULong, [3]], 258 => [TTIFFDataType::UShort, [1]],
				259 => [TTIFFDataType::UShort, [$compression]], 278 => [TTIFFDataType::ULong, [3]], 292 => [TTIFFDataType::ULong, [$options]],
			];
			$tiff = TTIFF::fromString($this->tiffOf([$coded . 'SECRET'], $tags));
			// In the reversed fill order the codes are stored the other way about, and read the same.
			$reversed = TTIFF::fromString($this->tiffOf([$mirror($coded) . 'SECRET'], $tags + [266 => [TTIFFDataType::UShort, [2]]]));
			$pixels = static fn (TTIFF $image): string => bin2hex((string) TTIFFRaster::toRgb($image->getEXIF()->getIfd0(), 16, 3, false));
			$expected[$name] = [
				[], ['bytes after the image data' => '1 block, 6 bytes: ' . self::Slack], 1, [$coded],
				['bytes after the image data' => '1 block, 6 bytes: ' . self::Slack], 1, [$mirror($coded)], $pixels($tiff),
			];
			$found[$name] = [
				TTIFF::fromString($this->tiffOf([$coded . "\0\0"], $tags))->getUnreadData(),
				$tiff->getUnreadData(), $tiff->clearPrivateData(), $tiff->getEXIF()->getIfd0()->getTag(273)->getExternalData(),
				$reversed->getUnreadData(), $reversed->clearPrivateData(), $reversed->getEXIF()->getIfd0()->getTag(273)->getExternalData(), $pixels($reversed),
			];
		}
		self::assertSame($expected, $found);
		self::assertSame(str_repeat('f', 24) . '000000', substr($found['Group 4'][7], 0, 30), 'and the rows are the picture: four pixels of one color, then the other');

		// Data that does not decode to the rows of its block is for a decoder to make sense
		// of, and so are samples no fax coding has and rows wider than may be decoded.
		$coded = TCCITTFaxCompressor::compress($rows, 16, TCCITTFaxCompressor::Group4);
		$fax = [256 => [TTIFFDataType::ULong, [16]], 257 => [TTIFFDataType::ULong, [3]], 258 => [TTIFFDataType::UShort, [1]], 259 => [TTIFFDataType::UShort, [4]], 278 => [TTIFFDataType::ULong, [3]]];
		$unmeasured = [
			'fewer rows than the block has' => $this->tiffOf([$coded . 'SECRET'], [257 => [TTIFFDataType::ULong, [4]], 278 => [TTIFFDataType::ULong, [4]]] + $fax),
			'a code that is none' => $this->tiffOf(["\0\0\0\0SECRET"], $fax),
			'samples of eight bits' => $this->tiffOf([$coded . 'SECRET'], [258 => [TTIFFDataType::UShort, [8]]] + $fax),
			'three samples a pixel' => $this->tiffOf([$coded . 'SECRET'], [258 => [TTIFFDataType::UShort, [1, 1, 1]], 277 => [TTIFFDataType::UShort, [3]], 262 => [TTIFFDataType::UShort, [2]]] + $fax),
		];
		self::assertSame(array_fill_keys(array_keys($unmeasured), [[], 1]), array_map($this->measured(...), $unmeasured));
		// A tile is rows of its own width, and is measured as a strip is.
		$tiles = [322 => [TTIFFDataType::ULong, [16]], 323 => [TTIFFDataType::ULong, [3]]] + $fax;
		self::assertSame([[324 => [0 => strlen($coded)]], 0], $this->measured($this->tiffOf([$coded . 'SECRET'], $tiles, 324)));
		TImageGraphics::setMaxPixels(40);
		try {
			$gated = $this->measured($this->tiffOf([$coded . 'SECRET'], $fax));
		} finally {
			TImageGraphics::setMaxPixels(null);
		}
		self::assertSame([[], 1], $gated);
	}

	public function testFaxCodedDataIsMeasuredByItsRowsWhateverThePixelsOfThePicture()
	{
		// Passing over the rows of a block holds the lists of a row's changes and no
		// picture.  So a block is measured where those lists fit, though the picture
		// itself is more pixels than may be decoded: the two lists of a row of sixteen
		// pixels count as sixty-four, and the picture as forty-eight more.
		$coded = TCCITTFaxCompressor::compress("\xF0\x0F\x00\xFF\xAA\x55", 16, TCCITTFaxCompressor::Group4);
		$bytes = $this->tiffOf([$coded . 'SECRET'], [
			256 => [TTIFFDataType::ULong, [16]], 257 => [TTIFFDataType::ULong, [3]], 258 => [TTIFFDataType::UShort, [1]],
			259 => [TTIFFDataType::UShort, [4]], 278 => [TTIFFDataType::ULong, [3]],
		]);
		TImageGraphics::setMaxPixels(70);
		try {
			$found = $this->measured($bytes);
			try {
				$found[] = TTIFFRaster::toRgb(TTIFF::fromString($bytes)->getEXIF()->getIfd0(), 16, 3, false);
			} catch (TIOException $e) {
				$found[] = 'not decoded';
			}
		} finally {
			TImageGraphics::setMaxPixels(null);
		}
		self::assertSame([[273 => [0 => strlen($coded)]], 0, 'not decoded'], $found);
	}

	public function testTheFaxCodedDataOneFileHasMeasuredIsCountedInItsBytesAndRows()
	{
		// Fax-coded data is measured by passing over its rows, which takes longer than
		// any other coding does, so a file is given so much of it: a block counts as its
		// bytes and its rows together, and one that would pass what is left is reported
		// as not measured and kept.
		$coded = TCCITTFaxCompressor::compress("\xF0\x0F\x00\xFF\xAA\x55", 16, TCCITTFaxCompressor::Group4);
		$fax = [
			256 => [TTIFFDataType::ULong, [16]], 257 => [TTIFFDataType::ULong, [3]], 258 => [TTIFFDataType::UShort, [1]],
			259 => [TTIFFDataType::UShort, [4]], 278 => [TTIFFDataType::ULong, [3]],
		];
		$length = strlen($coded);
		$work = $length + 6 + 3;   // the bytes of the block, what follows the picture with them, and its three rows
		$strips = $this->tiffOf([$coded . 'SECRET', $coded . 'SECRET'], [257 => [TTIFFDataType::ULong, [6]]] + $fax);
		$found = [];
		foreach ([$work, 2 * $work + 5, 0, null] as $given) {
			$left = $given;
			$found[] = [TTIFFRaster::measureBlocks(TTIFF::fromString($strips)->getEXIF()->getIfd0(), $left), $left];
		}
		self::assertSame([
			[[[273 => [0 => $length]], 1, 1, []], 0],
			[[[273 => [0 => $length, 1 => $length]], 0, 0, []], 5],
			[[[], 2, 2, []], 0],
			[[[273 => [0 => $length, 1 => $length]], 0, 0, []], null],
		], $found);
		// A block of many rows and few bytes counts the rows its bytes can hold: no row
		// is coded in less than a bit.
		$tall = $this->tiffOf(["\x80SECRET"], [257 => [TTIFFDataType::ULong, [1 << 30]], 278 => [TTIFFDataType::ULong, [1 << 30]]] + $fax);
		$left = 100;
		TTIFFRaster::measureBlocks(TTIFF::fromString($tall)->getEXIF()->getIfd0(), $left);
		self::assertSame(100 - 7 - 56, $left);

		// The number is one for the file, which every page of it draws on.
		$tiff = TTIFF::fromString($this->tiffOf([$coded . 'SECRET'], $fax, 273, 2));
		$slack = '1 block, 6 bytes: ' . self::Slack;
		$unmeasured = '1 strip or tile whose coding, raster or place does not let the end of the picture data be told without decoding the picture: kept, with whatever follows that end';
		$data = static fn (): array => array_map(static fn (TTIFFIfd $ifd): array => $ifd->getTag(273)->getExternalData(), $tiff->getEXIF()->getTiff()->getAllIfds());
		$found = ['by default' => [$tiff->getMaxFaxWork(), $tiff->getUnreadData()]];
		$tiff->setMaxFaxWork($work);
		$found['one block of work'] = [$tiff->getMaxFaxWork(), $tiff->getUnreadData(), $tiff->clearPrivateData(TPrivacyCategory::UnknownBlock), $data()];
		$tiff->setMaxFaxWork(0);
		$found['none'] = [$tiff->getMaxFaxWork(), $tiff->getUnreadData()];
		$tiff->setMaxFaxWork(null);
		$found['the default again'] = [$tiff->getMaxFaxWork(), $tiff->getUnreadData(), $tiff->clearPrivateData(TPrivacyCategory::UnknownBlock), $data()];
		self::assertSame([
			'by default' => [TTIFF::MaxFaxWork, ['bytes after the image data' => '2 blocks, 12 bytes: ' . self::Slack]],
			'one block of work' => [$work, [
				'bytes after the image data' => $slack,
				'image data not measured' => $unmeasured . "; 1 of them fax-coded data past the $work bytes and rows of it that are measured in one file, which setMaxFaxWork() raises",
			], 1, [[$coded], [$coded . 'SECRET']]],
			'none' => [0, ['image data not measured' => str_replace('1 strip or tile', '2 strips or tiles', $unmeasured) . '; 2 of them fax-coded data past the 0 bytes and rows of it that are measured in one file, which setMaxFaxWork() raises']],
			'the default again' => [TTIFF::MaxFaxWork, ['bytes after the image data' => $slack], 1, [[$coded], [$coded]]],
		], $found);
		self::assertSame(1 << 22, TTIFF::MaxFaxWork);

		$this->expectException(TInvalidDataValueException::class);
		$tiff->setMaxFaxWork(-1);
	}

	public function testTheApplicationSegmentsOfAJpegStripAreNoPartOfItsPicture()
	{
		// A JPEG-coded strip is a JPEG stream, and the Exif block, the comments and the
		// other application segments a camera or an editor put in it were kept through
		// every scrub: the TIFF's own fields were cleaned and the strip's were not.  The
		// two that say how the stream is coded -- Adobe's, and a bare JFIF header -- stay.
		TestGraphics::requireGd();
		$image = imagecreatetruecolor(16, 8);
		imagefilledrectangle($image, 0, 0, 7, 7, imagecolorallocate($image, 200, 40, 40));
		imagefilledrectangle($image, 8, 0, 15, 7, imagecolorallocate($image, 40, 40, 200));
		ob_start();
		imagejpeg($image, null, 90);
		$written = (string) ob_get_clean();
		$segment = static fn (int $marker, string $payload): string => "\xFF" . chr($marker) . pack('n', strlen($payload) + 2) . $payload;
		$jfif = substr($written, 2, 18);
		self::assertSame("\xFF\xE0\x00\x10JFIF\0", substr($jfif, 0, 9), 'GD begins with a bare JFIF header');
		$adobe = $segment(0xEE, "Adobe\x00\x64\x00\x00\x00\x00\x01");
		$camera = $segment(0xE1, "Exif\0\0SECRET camera block");
		$comment = $segment(0xFE, 'SECRET comment');
		$kept = "\xFF\xD8" . $jfif . $adobe . substr($written, 20);
		$stream = "\xFF\xD8" . $camera . $jfif . $adobe . $comment . substr($written, 20);
		// GD writes a comment of its own, which goes as well.
		$gd = preg_match('/\xFF\xFE(..)/s', $kept, $match) === 1 ? substr($kept, strpos($kept, "\xFF\xFE"), unpack('n', $match[1])[1] + 2) : '';
		$kept = str_replace($gd, '', $kept);
		$tiff = TTIFF::fromString($this->tiffOf([$stream, $stream], [
			256 => [TTIFFDataType::ULong, [16]], 257 => [TTIFFDataType::ULong, [16]], 258 => [TTIFFDataType::UShort, [8, 8, 8]],
			259 => [TTIFFDataType::UShort, [7]], 262 => [TTIFFDataType::UShort, [6]], 277 => [TTIFFDataType::UShort, [3]],
			278 => [TTIFFDataType::ULong, [8]],
		]));
		$length = 2 * (strlen($camera) + strlen($comment) + strlen($gd));
		$count = $gd === '' ? 4 : 6;
		$report = "$count segments, $length bytes: application segments and comments a JPEG-coded strip or tile holds, which no reader of the picture reads";
		self::assertSame(['JPEG segments in image data' => $report], $tiff->getUnreadData());
		self::assertSame(0, $tiff->clearPrivateData(TPrivacyCategory::Location));
		self::assertSame([$stream, $stream], $tiff->getEXIF()->getIfd0()->getTag(273)->getExternalData());
		self::assertSame(1, $tiff->clearPrivateData(TPrivacyCategory::UnknownBlock), 'one kind of unread data');
		self::assertSame([$kept, $kept], $tiff->getEXIF()->getIfd0()->getTag(273)->getExternalData());
		self::assertSame(0, $tiff->clearPrivateData(), 'and a second scrub finds nothing');
		self::assertSame([], TTIFF::fromString($tiff->toBinary())->getUnreadData());
		// The stream decodes as it did.
		self::assertSame(bin2hex(TImageGraphics::rgbPixels(imagecreatefromstring($stream))), bin2hex(TImageGraphics::rgbPixels(imagecreatefromstring($kept))));
	}

	public function testTheSegmentsOfTheOlderJpegAndOfJpegBlocksLeftInTheSourceAreFoundToo()
	{
		// The segments of a JPEG stream that are no part of its picture were found in the
		// strips of the newer JPEG held whole, and nowhere else: not in the older JPEG,
		// whose strips may each be a stream and whose directory names a stream of its own,
		// and not in a strip a lazy read left in its source.
		$segment = static fn (int $marker, string $payload): string => "\xFF" . chr($marker) . pack('n', strlen($payload) + 2) . $payload;
		$camera = $segment(0xE1, "Exif\0\0SECRET camera block" . str_repeat('.', 3000));
		$picture = $segment(0xDB, str_repeat("\x10", 65)) . $segment(0xDA, "\x01\x01\x00\x00\x3F\x00") . "\x12\xFF\x00\x34\xFF\xD9";
		$stream = "\xFF\xD8" . $camera . $picture;
		$kept = "\xFF\xD8" . $picture;
		$old = [259 => [TTIFFDataType::UShort, [6]]];
		$segments = '1 segment, ' . strlen($camera) . ' bytes: application segments and comments a JPEG-coded strip or tile holds, which no reader of the picture reads';
		$slack = '1 block, 6 bytes: ' . self::Slack;

		// A strip of the older JPEG that is a whole stream is measured as one of the newer.
		$tiff = TTIFF::fromString($this->tiffOf([$stream . 'SECRET'], $old));
		self::assertSame(['bytes after the image data' => $slack, 'JPEG segments in image data' => $segments], $tiff->getUnreadData());
		self::assertSame(2, $tiff->clearPrivateData(TPrivacyCategory::UnknownBlock));
		self::assertSame([$kept], $tiff->getEXIF()->getIfd0()->getTag(273)->getExternalData());

		// Its coded data alone is not, and the stream JPEGInterchangeFormat names is.
		$exif = TTIFF::fromString($this->tiffOf([self::Rows], $old))->getEXIF();
		$exif->getIfd0()->setTagValues(513, TTIFFDataType::ULong, [0])->setExternalData([$stream . 'SECRET']);
		$exif->getIfd0()->setTagValues(514, TTIFFDataType::ULong, [strlen($stream) + 6]);
		$tiff = TTIFF::fromString($exif->toBinary());
		self::assertSame(['bytes after the image data', 'JPEG segments in image data', 'image data not measured'], array_keys($tiff->getUnreadData()));
		self::assertSame(2, $tiff->clearPrivateData(TPrivacyCategory::UnknownBlock));
		$round = TTIFF::fromString($tiff->toBinary());
		self::assertSame([[$kept], [strlen($kept)], [self::Rows]], [
			$round->getEXIF()->getIfd0()->getTag(513)->getExternalData(), $round->getEXIF()->getIfd0()->getTag(514)->getValues(),
			$round->getEXIF()->getIfd0()->getTag(273)->getExternalData(),
		]);
		self::assertSame(['image data not measured'], array_keys($round->getUnreadData()));
		// The stream the field names is measured where a lazy read left it as well.
		$lazy = $this->lazily($exif->toBinary());
		self::assertInstanceOf(TSourceRange::class, $lazy->getEXIF()->getIfd0()->getTag(513)->getExternalData()[0]);
		self::assertSame(['bytes after the image data', 'JPEG segments in image data', 'image data not measured'], array_keys($lazy->getUnreadData()));
		// A stream with no end, in the strips or in the field, is not measured.
		$exif->getIfd0()->getTag(513)->setExternalData(["\xFF\xD8" . $camera]);
		$exif->getIfd0()->setTagValues(514, TTIFFDataType::ULong, [2 + strlen($camera)]);
		self::assertSame([[], 2, 0, []], TTIFFRaster::measureBlocks(TTIFF::fromString($exif->toBinary())->getEXIF()->getIfd0()));

		// A JPEG strip a lazy read left in its source is read where it may be read whole,
		// and keeps its length: the segment's marker and length stay, and what it held is
		// zeros, which no measuring finds again.
		$tiff = $this->lazily($this->tiffOf([$stream . 'SECRET'], [259 => [TTIFFDataType::UShort, [7]]]));
		self::assertInstanceOf(TSourceRange::class, $tiff->getEXIF()->getIfd0()->getTag(273)->getExternalData()[0]);
		self::assertSame(['bytes after the image data' => $slack, 'JPEG segments in image data' => $segments], $tiff->getUnreadData());
		self::assertSame(2, $tiff->clearPrivateData());
		$target = fopen('php://temp', 'w+b');
		$tiff->streamTo($target);
		rewind($target);
		$written = TTIFF::fromString(stream_get_contents($target));
		$blanked = "\xFF\xD8" . substr($camera, 0, 4) . str_repeat("\0", strlen($camera) - 4) . $picture;
		self::assertSame([[$blanked], []], [$written->getEXIF()->getIfd0()->getTag(273)->getExternalData(), $written->getUnreadData()]);
		// One longer than may be read whole is not measured, and says so.
		$bytes = $this->tiffOf([$stream], [259 => [TTIFFDataType::UShort, [7]]]);
		$tiff = $this->lazily($bytes);
		TImageFile::setMaxFileSize(2048);
		try {
			self::assertSame(['image data not measured'], array_keys($tiff->getUnreadData()));
		} finally {
			TImageFile::setMaxFileSize(null);
		}
		self::assertSame(['JPEG segments in image data'], array_keys($tiff->getUnreadData()));
	}

	public function testAJpegBlockEndsAtTheMarkerThatEndsItsStream()
	{
		// A strip of the newer JPEG is a JPEG stream.  Its end is come to through its
		// segments and its scans: the two bytes of the marker inside a segment are that
		// segment's, 0xFF in the coded data is data before a zero and a restart before
		// 0xD0 to 0xD7, and fill bytes may stand ahead of any marker.
		$segment = static fn (int $marker, string $payload): string => "\xFF" . chr($marker) . pack('n', strlen($payload) + 2) . $payload;
		$scan = $segment(0xDA, "\x01\x01\x00\x00\x3F\x00") . "\x12\xFF\x00\x34\xFF\xD0\x56\xFF\xD7\x78";
		$stream = "\xFF\xD8" . $segment(0xE0, "holds \xFF\xD9 and is not the end") . "\xFF\x01" . $segment(0xDB, str_repeat("\x10", 65))
			. $scan . $segment(0xC4, str_repeat("\x01", 20)) . "\xFF\xFF" . $scan . "\xFF\xFF\xFF\xD9";
		$jpeg = static fn (int $number = 7): array => [
			259 => [TTIFFDataType::UShort, [$number]], 262 => [TTIFFDataType::UShort, [6]], 258 => [TTIFFDataType::UShort, [8, 8, 8]],
			277 => [TTIFFDataType::UShort, [3]], 530 => [TTIFFDataType::UShort, [2, 2]],
		];
		$tiff = TTIFF::fromString($this->tiffOf([$stream . 'SECRET'], $jpeg()));
		self::assertSame('bytes after the image data', array_key_first($tiff->getUnreadData()));
		self::assertSame('1 block, 6 bytes: ' . self::Slack, $tiff->getUnreadData()['bytes after the image data']);
		// The application segment is no part of the picture either, and goes with it.
		self::assertSame(2, $tiff->clearPrivateData());
		$application = $segment(0xE0, "holds \xFF\xD9 and is not the end");
		self::assertSame([str_replace($application, '', $stream)], $tiff->getEXIF()->getIfd0()->getTag(273)->getExternalData());
		self::assertSame([], TTIFF::fromString($tiff->toBinary())->getUnreadData());
		self::assertSame([[273 => [0 => strlen($stream)]], 0], $this->measured($this->tiffOf([$stream . 'SECRET'], $jpeg(34892))), 'the lossy JPEG of DNG is the same stream');

		// What is no such stream, or has no end, is for a decoder to make sense of.
		$unmeasured = [
			'no start of image' => substr($stream, 2),
			'bytes between two segments' => "\xFF\xD8" . 'stray' . substr($stream, 2),
			'a zero where a marker stands' => "\xFF\xD8\xFF\x00" . substr($stream, 2),
			'a segment shorter than its own length' => "\xFF\xD8\xFF\xE0\x00\x01" . substr($stream, 2),
			'a segment longer than the block' => "\xFF\xD8" . substr($segment(0xE0, 'cut short'), 0, -3),
			'a segment cut off in its length' => "\xFF\xD8\xFF\xE0\x00",
			'a scan with no end' => "\xFF\xD8" . $segment(0xDA, "\x01\x01\x00\x00\x3F\x00") . 'coded data',
			'a scan that ends in half a marker' => "\xFF\xD8" . $segment(0xDA, "\x01\x01\x00\x00\x3F\x00") . "coded\xFF",
			'no end of image' => "\xFF\xD8" . $segment(0xE0, 'and nothing after'),
		];
		$measured = array_map(fn (string $block): array => $this->measured($this->tiffOf([$block . 'SECRET'], $jpeg())), $unmeasured);
		self::assertSame(array_fill_keys(array_keys($unmeasured), [[], 1]), $measured);
		// And so is a block that ends with a segment, or inside the length of one.
		self::assertSame([[], 1], $this->measured($this->tiffOf(["\xFF\xD8" . $segment(0xE0, 'the block ends with it')], $jpeg())));
		self::assertSame([[], 1], $this->measured($this->tiffOf(["\xFF\xD8\xFF\xE0\x00"], $jpeg())));
	}

	public function testADeflateBlockEndsWhereItsStreamDoes()
	{
		TestExtensions::requireZlib();
		$coded = gzcompress(self::Rows);
		$deflate = static fn (int $number): array => [259 => [TTIFFDataType::UShort, [$number]]];
		foreach ([8, 32946] as $number) {
			$tiff = TTIFF::fromString($this->tiffOf([$coded . 'SECRET'], $deflate($number)));
			self::assertSame(['bytes after the image data' => '1 block, 6 bytes: ' . self::Slack], $tiff->getUnreadData());
			self::assertSame(1, $tiff->clearPrivateData());
			self::assertSame([$coded], $tiff->getEXIF()->getIfd0()->getTag(273)->getExternalData());
		}
		// A stream cut short is all there is of the picture; one that is no stream, or
		// inflates past the rows of its block, is for a decoder to make sense of.
		self::assertSame([[], 0], $this->measured($this->tiffOf([substr($coded, 0, -3)], $deflate(8))));
		self::assertSame([[], 1], $this->measured($this->tiffOf(['no stream at all'], $deflate(8))));
		self::assertSame([[], 1], $this->measured($this->tiffOf([gzcompress(str_repeat("\0", 100000)) . 'SECRET'], $deflate(8))));
		// And where there is no ext-zlib, nothing follows the stream to its end.
		$tiff = TNoZlibTIFF::fromString($this->tiffOf([$coded . 'SECRET'], $deflate(8)));
		self::assertSame(['image data not measured'], array_keys($tiff->getUnreadData()));
		self::assertSame(0, $tiff->clearPrivateData());
	}

	public function testAFileOpenedLazilyIsMeasuredWithoutItsImageDataBeingRead()
	{
		// An uncompressed block left in its source ends after the bytes of its rows,
		// whatever they are; only what follows them is read, to tell padding from the rest.
		$tiff = $this->lazily($this->tiffOf([self::Rows . 'SECRET-slack', self::Rows . "\0\0"], [257 => [TTIFFDataType::ULong, [4]]]));
		self::assertInstanceOf(TSourceRange::class, $tiff->getEXIF()->getIfd0()->getTag(273)->getExternalData()[0]);
		self::assertSame(['bytes after the image data' => '1 block, 12 bytes: ' . self::Slack], $tiff->getUnreadData());
		self::assertSame(1, $tiff->clearPrivateData());
		$target = fopen('php://temp', 'w+b');
		$tiff->streamTo($target);
		rewind($target);
		$written = stream_get_contents($target);
		self::assertStringNotContainsString('SECRET', $written);
		self::assertSame([self::Rows, self::Rows . "\0\0"], TTIFF::fromString($written)->getEXIF()->getIfd0()->getTag(273)->getExternalData());

		// A run longer than is read for this is taken to hold something.
		$bytes = $this->tiffOf([self::Rows . "\0\0\0\0\0\0"]);
		self::assertSame([], $this->lazily($bytes)->getUnreadData());
		self::assertSame(['bytes after the image data' => '1 block, 6 bytes: ' . self::Slack], $this->lazily($bytes, TShortSlackTIFF::class)->getUnreadData());

		// A compressed block is read whole to be measured, and one longer than may be read
		// whole is not measured, and says so.
		$tiff = $this->lazily($this->tiffOf([TLZWCompressor::compress(self::Rows) . 'SECRET'], [259 => [TTIFFDataType::UShort, [5]]]));
		TImageFile::setMaxFileSize(8);
		try {
			$found = [array_keys($tiff->getUnreadData()), $tiff->clearPrivateData()];
		} finally {
			TImageFile::setMaxFileSize(null);
		}
		self::assertSame([['image data not measured'], 0], $found);
	}

	public function testBothReadersMeasureTheImageDataOfEveryCodingAlike()
	{
		// A JPEG block a lazy read left in its source was read to be measured, and a block
		// in any other coding was not: the same file, opened lazily, kept what followed
		// the picture in its LZW, PackBits, Deflate and fax-coded strips through every
		// scrub, and reported them as not measured.
		$fax = [
			256 => [TTIFFDataType::ULong, [16]], 257 => [TTIFFDataType::ULong, [3]], 258 => [TTIFFDataType::UShort, [1]],
			278 => [TTIFFDataType::ULong, [3]],
		];
		$faxRows = "\xF0\x0F\x00\xFF\xAA\x55";
		$mirror = static fn (string $data): string => implode('', array_map(static fn (string $byte): string => chr(bindec(strrev(str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT)))), str_split($data)));
		$codings = [
			'LZW' => [TLZWCompressor::compress(self::Rows), [259 => [TTIFFDataType::UShort, [5]]]],
			'PackBits' => [TPackBitsCompressor::compress(self::Rows), [259 => [TTIFFDataType::UShort, [32773]]]],
			'PackBits, a literal past the rows' => [chr(19) . self::Rows, [259 => [TTIFFDataType::UShort, [32773]]]],
			'Deflate' => [hex2bin('789c1350307008482868000007880241'), [259 => [TTIFFDataType::UShort, [8]]]],
			'Group 4' => [TCCITTFaxCompressor::compress($faxRows, 16, TCCITTFaxCompressor::Group4), [259 => [TTIFFDataType::UShort, [4]]] + $fax],
			'Group 3, reversed fill order' => [
				$mirror(TCCITTFaxCompressor::compress($faxRows, 16, TCCITTFaxCompressor::Group3)),
				[259 => [TTIFFDataType::UShort, [3]], 266 => [TTIFFDataType::UShort, [2]]] + $fax,
			],
		];
		$state = static function (TTIFF $tiff, int $faxWork): array {
			$tiff->setMaxFaxWork($faxWork);
			$report = $tiff->getUnreadData();
			$removed = $tiff->clearPrivateData();
			$target = fopen('php://temp', 'w+b');
			$tiff->streamTo($target);
			rewind($target);
			$written = TTIFF::fromString(stream_get_contents($target));
			return [$report, $removed, $written->getEXIF()->getIfd0()->getTag(273)->getExternalData(), $written->getUnreadData()];
		};
		$eager = [];
		$lazy = [];
		$over = [];
		foreach ($codings as $name => [$coded, $tags]) {
			$bytes = $this->tiffOf([$coded . 'SECRET-slack'], $tags);
			// And the fax-coded data a file has measured counts the same, by either reader.
			foreach ([TTIFF::MaxFaxWork, 0] as $work) {
				$eager["$name, $work"] = $state(TTIFF::fromString($bytes), $work);
				$lazy["$name, $work"] = $state($this->lazily($bytes), $work);
			}
			// A block longer than may be read whole is not measured, and costs no work.
			$tiff = $this->lazily($bytes);
			TImageFile::setMaxFileSize(16);
			try {
				$over[$name] = [$tiff->getUnreadData(), $tiff->clearPrivateData()];
			} finally {
				TImageFile::setMaxFileSize(null);
			}
		}
		self::assertSame($eager, $lazy);
		$unmeasured = '1 strip or tile whose coding, raster or place does not let the end of the picture data be told without decoding the picture: kept, with whatever follows that end';
		self::assertSame(array_fill_keys(array_keys($codings), [['image data not measured' => $unmeasured], 0]), $over);
		$slack = static fn (array $found): array => [$found[0]['bytes after the image data'] ?? null, str_contains(serialize($found[2]), 'SECRET')];
		self::assertSame(
			// Where there is no ext-zlib, neither reader follows a Deflate stream.
			array_merge(array_fill_keys(array_keys($codings), ['1 block, 12 bytes: ' . self::Slack, false]), function_exists('inflate_init') ? [] : ['Deflate' => [null, true]]),
			array_combine(array_keys($codings), array_map(static fn (string $name): array => $slack($lazy["$name, " . TTIFF::MaxFaxWork]), array_keys($codings))),
		);
		self::assertSame([chr(7) . self::Rows], $lazy['PackBits, a literal past the rows, ' . TTIFF::MaxFaxWork][2], 'the literal states the bytes it keeps');
	}
}
