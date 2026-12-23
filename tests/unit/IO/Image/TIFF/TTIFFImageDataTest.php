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
use Prado\IO\Image\TIFF\TTIFFDocument;
use Prado\IO\Image\TIFF\TTIFFIfd;
use Prado\IO\Image\TIFF\TTIFFRaster;
use Prado\IO\Image\TIFF\TTIFFTag;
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

/** A field that counts how often its numbers are asked for. */
class TCountedTag extends TTIFFTag
{
	public static int $reads = 0;

	public function getIntegers(): array
	{
		self::$reads++;
		return parent::getIntegers();
	}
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

	private const Segments = 'application segments and comments a JPEG-coded strip or tile holds, segments under a reserved marker, and what a segment of the picture holds past its end, which no reader of the picture reads';

	/** The eight bytes of a gray picture four pixels wide and two high. */
	private const Rows = "\x10\x20\x30\x40\x50\x60\x70\x80";

	/** The same picture as its pixels, three bytes each. */
	private const Gray = "\x10\x10\x10\x20\x20\x20\x30\x30\x30\x40\x40\x40\x50\x50\x50\x60\x60\x60\x70\x70\x70\x80\x80\x80";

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

	/** Writes a TIFF to a stream and gives the bytes, which is how one opened lazily is written. */
	private function written(TTIFF $tiff): string
	{
		$target = fopen('php://temp', 'w+b');
		$tiff->streamTo($target);
		rewind($target);
		return (string) stream_get_contents($target);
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

	public function testWhatAnUncompressedTileHoldsPastThePictureIsFoundAndMadeZeros()
	{
		// Two tiles across and two down for a picture five pixels wide and three high: the
		// tiles at the right hold three columns no reader shows, and the ones below a row.
		// What stood there stayed through every scrub, and no report named it.
		$tiles = [
			256 => [TTIFFDataType::ULong, [5]], 257 => [TTIFFDataType::ULong, [3]],
			278 => [TTIFFDataType::ULong, []], 322 => [TTIFFDataType::ULong, [4]], 323 => [TTIFFDataType::ULong, [2]],
		];
		$blocks = ['ABCDabcd', 'EtopeSEC', 'FGHIPAST', 'JSECRETS'];
		$clean = ['ABCDabcd', "E\0\0\0e\0\0\0", "FGHI\0\0\0\0", "J\0\0\0\0\0\0\0"];
		$name = 'bytes of tiles outside the picture';
		$what = 'what the tiles at the edge of the picture hold past its last column or row, which no reader shows';
		$bytes = $this->tiffOf($blocks, $tiles, 324);
		$expected = [];
		$found = [];
		foreach (['held' => TTIFF::fromString($bytes), 'left in the source' => $this->lazily($bytes)] as $how => $tiff) {
			$expected[$how] = [[$name => "3 tiles, 17 bytes: $what"], 0, 1, $clean, [], 0];
			$found[$how] = [$tiff->getUnreadData(), $tiff->clearPrivateData(TPrivacyCategory::Location), $tiff->clearPrivateData()];
			$again = TTIFF::fromString($this->written($tiff));
			array_push($found[$how], $again->getEXIF()->getIfd0()->getTag(324)->getExternalData(), $tiff->getUnreadData(), $tiff->clearPrivateData());
		}
		self::assertSame($expected, $found);

		// A tile cut short holds what it holds, one with a tail loses it as well, a plane
		// of its own is a tile like any other, and a column that ends inside a byte leaves
		// the rest of that byte to the picture.
		$forms = [
			'cut short' => [$tiles, ['ABCDabcd', 'Eto', 'FGHIP', 'J'], ['ABCDabcd', "E\0\0", "FGHI\0", 'J'], [2, 3]],
			'with a tail' => [$tiles, ['ABCDabcd', "E\0\0\0e\0\0\0", 'FGHIPASTtail', "J\0\0\0"], ['ABCDabcd', "E\0\0\0e\0\0\0", "FGHI\0\0\0\0", "J\0\0\0"], [1, 4]],
			'planes' => [
				[256 => [TTIFFDataType::ULong, [3]], 257 => [TTIFFDataType::ULong, [2]], 258 => [TTIFFDataType::UShort, [8, 8]], 277 => [TTIFFDataType::UShort, [2]], 284 => [TTIFFDataType::UShort, [2]]] + $tiles,
				['ABCxabcy', 'DEFzdefw'], ["ABC\0abc\0", "DEF\0def\0"], [2, 4],
			],
			'two samples of four bits' => [
				[256 => [TTIFFDataType::ULong, [1]], 257 => [TTIFFDataType::ULong, [2]], 258 => [TTIFFDataType::UShort, [4, 4]], 277 => [TTIFFDataType::UShort, [2]]] + $tiles,
				['ABCDabcd'], ["A\0\0\0a\0\0\0"], [1, 6],
			],
			'five pixels of one bit' => [
				[258 => [TTIFFDataType::UShort, [1]], 322 => [TTIFFDataType::ULong, [16]], 323 => [TTIFFDataType::ULong, [4]]] + $tiles,
				["\xF7\x01\xF7\x02\xF7\x03\x04\x05"], ["\xF7\0\xF7\0\xF7\0\0\0"], [1, 5],
			],
		];
		$expected = [];
		$found = [];
		foreach ($forms as $form => [$tags, $held, $kept, [$count, $length]]) {
			$tiff = TTIFF::fromString($this->tiffOf($held, $tags, 324));
			$expected[$form] = [self::plural($count, 'tile') . ", $length bytes: $what", $kept];
			$report = $tiff->getUnreadData()[$name] ?? null;
			$tiff->clearPrivateData();
			$found[$form] = [$report, $tiff->getEXIF()->getIfd0()->getTag(324)->getExternalData()];
		}
		self::assertSame($expected, $found);

		// A tile as wide as any number a field holds is no more than the bytes of it: made
		// up to the width it states, one of eight bytes was a gigabyte.
		$wide = [256 => [TTIFFDataType::ULong, [2]], 257 => [TTIFFDataType::ULong, [1]], 322 => [TTIFFDataType::ULong, [1 << 30]]] + $tiles;
		$found = [];
		foreach ([TTIFF::fromString($this->tiffOf(['ABSECRET'], $wide, 324)), $this->lazily($this->tiffOf(['ABSECRET'], $wide, 324))] as $tiff) {
			memory_reset_peak_usage();
			$before = memory_get_usage();
			$removed = $tiff->clearPrivateData();
			$written = $this->written($tiff);
			$found[] = [$removed, str_contains($written, "AB\0\0\0\0\0\0"), str_contains($written, 'SECRET'), memory_get_peak_usage() - $before < 1 << 22];
		}
		self::assertSame([[1, true, false, true], [1, true, false, true]], $found);

		// Tiles in a coding are not looked into, and nor are those of a picture they fill.
		$tiff = TTIFF::fromString($this->tiffOf([TPackBitsCompressor::compress('ABCDSECR')], [256 => [TTIFFDataType::ULong, [4]], 257 => [TTIFFDataType::ULong, [1]], 259 => [TTIFFDataType::UShort, [32773]]] + $tiles, 324));
		self::assertSame([], $tiff->getUnreadData());

		// One left in its source that is longer than may be read whole is not looked into,
		// and says so; one the picture fills need not be.
		$tiff = $this->lazily($bytes);
		$whole = $this->lazily($this->tiffOf(['ABCDabcd'], [256 => [TTIFFDataType::ULong, [4]], 257 => [TTIFFDataType::ULong, [2]]] + $tiles, 324));
		TImageFile::setMaxFileSize(7);
		try {
			$found = [array_keys($tiff->getUnreadData()), $tiff->clearPrivateData(), $whole->getUnreadData()];
		} finally {
			TImageFile::setMaxFileSize(null);
		}
		self::assertSame([['image data not measured'], 0, []], $found);
	}

	/** Names a count of things as a report does. */
	private static function plural(int $count, string $what): string
	{
		return "$count $what" . ($count === 1 ? '' : 's');
	}

	public function testABlockWhosePictureIsNotMeasuredIsCleanedOfNothing()
	{
		// Nothing says where in such a block its picture lies, and nothing is taken for
		// what is outside it.
		$found = [];
		$cleaned = static function (TTIFFIfd $ifd, int $place): string {
			$offsets = $ifd->getTag(273);
			$offsets->setExternalData([$place => 'SECRET-tile']);
			TTIFFRaster::cleanBlocks($ifd, $offsets, [$place]);
			return $offsets->getExternalData()[$place];
		};
		foreach ([[256 => [TTIFFDataType::ULong, []]], [258 => [TTIFFDataType::UShort, [5]]], [257 => [TTIFFDataType::ULong, [0]]]] as $tags) {
			$ifd = TTIFF::fromString($this->tiffOf([self::Rows], $tags))->getEXIF()->getIfd0();
			$found[] = $cleaned($ifd, 0);
		}
		// And a block past the last the picture has room for is none of its tiles.
		$ifd = TTIFF::fromString($this->tiffOf([self::Rows]))->getEXIF()->getIfd0();
		$found[] = $cleaned($ifd, 3);
		self::assertSame(array_fill(0, 4, 'SECRET-tile'), $found);
	}

	public function testBitsAheadOfTheEndOfLineCodeOfAFaxCodedRowAreFoundAndMadeFill()
	{
		// A decoder of Group 3 data looks for the end-of-line code a row begins with and
		// passes over whatever comes before it: words put there decoded as nothing, and
		// stayed through every scrub without being reported.
		$rows = "\xF0\x0F\x00\xFF\xAA\x55";
		$bits = static fn (string $data): string => implode('', array_map(static fn (string $byte): string => str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT), str_split($data)));
		$bytes = static fn (string $bits): string => implode('', array_map(static fn (string $byte): string => chr(bindec(str_pad($byte, 8, '0'))), str_split($bits, 8)));
		$mirror = static fn (string $data): string => $bytes(implode('', array_map('strrev', str_split($bits($data), 8))));
		$eol = '000000000001';
		$name = 'bytes between fax-coded rows';
		$what = 'what stands ahead of the end-of-line code of a fax-coded row and is no fill, which a decoder passes over';
		$expected = [];
		$found = [];
		foreach ([0, 1] as $options) {
			$coded = $bits(TCCITTFaxCompressor::compress($rows, 16, $options === 1 ? TCCITTFaxCompressor::Group3TwoD : TCCITTFaxCompressor::Group3));
			$at = [];
			for ($from = 0; count($at) < 3; $from = end($at) + 12) {
				$at[] = strpos($coded, $eol, $from);
			}
			// Words before the first row, on whole bytes; one bit before the second; and
			// zeros before the third, which are fill.
			$first = $bits('SECRET');
			$dirty = $first . substr($coded, $at[0], $at[1] - $at[0]) . '1000' . substr($coded, $at[1], $at[2] - $at[1]) . '00000' . substr($coded, $at[2]);
			$clean = str_repeat('0', strlen($first)) . substr($coded, $at[0], $at[1] - $at[0]) . '0000' . substr($coded, $at[1], $at[2] - $at[1]) . '00000' . substr($coded, $at[2]);
			foreach ([1, 2] as $order) {
				$store = $order === 2 ? $mirror : static fn (string $data): string => $data;
				$file = $this->tiffOf([$store($bytes($dirty))], [
					256 => [TTIFFDataType::ULong, [16]], 257 => [TTIFFDataType::ULong, [3]], 258 => [TTIFFDataType::UShort, [1]],
					259 => [TTIFFDataType::UShort, [3]], 266 => [TTIFFDataType::UShort, [$order]], 278 => [TTIFFDataType::ULong, [3]], 292 => [TTIFFDataType::ULong, [$options]],
				]);
				foreach (['held' => TTIFF::fromString($file), 'left in the source' => $this->lazily($file)] as $how => $tiff) {
					$case = "options $options, fill order $order, $how";
					$before = TTIFFRaster::toRgb($tiff->getEXIF()->getIfd0(), 16, 3, false);
					$report = $tiff->getUnreadData();
					$removed = $tiff->clearPrivateData();
					$ifd = TTIFF::fromString($this->written($tiff))->getEXIF()->getIfd0();
					$found[$case] = [
						$report, $removed, $tiff->getUnreadData(), $tiff->clearPrivateData(),
						array_map('bin2hex', $ifd->getTag(273)->getExternalData()), TTIFFRaster::toRgb($ifd, 16, 3, false) === $before,
						bin2hex(substr((string) $before, 0, 48)),
					];
					$expected[$case] = [
						[$name => "2 rows, 7 bytes: $what"], 1, [], 0, [bin2hex($store($bytes($clean)))], true,
						str_repeat('ff', 12) . str_repeat('00', 24) . str_repeat('ff', 12),
					];
				}
			}
		}
		self::assertSame($expected, $found);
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
		$report = "$count segments, $length bytes: " . self::Segments;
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
		$picture = $segment(0xDB, "\0" . str_repeat("\x10", 64)) . $segment(0xDA, "\x01\x01\x00\x00\x3F\x00") . "\x12\xFF\x00\x34\xFF\xD9";
		$stream = "\xFF\xD8" . $camera . $picture;
		$kept = "\xFF\xD8" . $picture;
		$old = [259 => [TTIFFDataType::UShort, [6]]];
		$segments = '1 segment, ' . strlen($camera) . ' bytes: ' . self::Segments;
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

	public function testAStripOfManySegmentsIsMeasuredAndCleanedWithNoRecordOfEach()
	{
		// A record was made of every segment, and each was cut out of a copy of the strip:
		// comments of one byte, three megabytes of them, held a gigabyte and a call past a
		// minute.  They are counted, and the strip put together once: a record is some hundreds
		// of bytes a segment, and what is held now is less than a hundred.
		$picture = "\xFF\xDB\x00\x43\x00" . str_repeat("\x10", 64) . "\xFF\xDA\x00\x08\x01\x01\x00\x00\x3F\x00\x12\xFF\xD9";
		$number = 1000;
		$bytes = $this->tiffOf(["\xFF\xD8" . str_repeat("\xFF\xFE\x00\x03x", $number) . $picture], [259 => [TTIFFDataType::UShort, [7]]]);
		$expected = [];
		$found = [];
		foreach (['held' => TTIFF::fromString($bytes), 'left in the source' => $this->lazily($bytes)] as $how => $tiff) {
			memory_reset_peak_usage();
			$before = memory_get_usage();
			$report = $tiff->getUnreadData()['JPEG segments in image data'] ?? '';
			$removed = $tiff->clearPrivateData();
			$block = $tiff->getEXIF()->getIfd0()->getTag(273)->getExternalData()[0];
			$block = is_string($block) ? $block : $block->read();
			$found[$how] = [strstr($report, ':', true), $removed, md5($block), $tiff->getUnreadData(), memory_get_peak_usage() - $before < 100 * $number];
			$kept = $how === 'held' ? '' : str_repeat("\xFF\xFE\x00\x03\0", $number);
			$expected[$how] = ["$number segments, " . 5 * $number . ' bytes', 1, md5("\xFF\xD8" . $kept . $picture), [], true];
		}
		self::assertSame($expected, $found);
	}

	public function testWhatADirectorySaysOfItsBlocksIsReadOnceForAllOfThem()
	{
		// The geometry, the compression and the fill order were read again for every block
		// that was cleaned or cut, and a field is as long as the file makes it: three
		// thousand tiles beside a hundred thousand depths took twelve seconds.
		$segment = "\xFF\xD8\xFF\xFE\x00\x03x\xFF\xD9";
		$one = [256 => [TTIFFDataType::ULong, [1]], 278 => [TTIFFDataType::ULong, [1]]];
		$row = TCCITTFaxCompressor::compress("\xF0", 1, TCCITTFaxCompressor::Group3);
		$forms = [
			'tiles past the picture' => ["\x10x", $one + [322 => [TTIFFDataType::ULong, [2]], 323 => [TTIFFDataType::ULong, [1]]], 324],
			'segments of a JPEG stream' => [$segment, $one + [259 => [TTIFFDataType::UShort, [7]]], 273],
			'a tail after packets' => ["\0Axx", $one + [259 => [TTIFFDataType::UShort, [32773]], 266 => [TTIFFDataType::UShort, [1]]], 273],
			'a tail after samples' => ["\x10xx", $one, 273],
			'bits between fax-coded rows' => ["\x80" . $row, [258 => [TTIFFDataType::UShort, [1]], 259 => [TTIFFDataType::UShort, [3]]] + $one, 273],
		];
		$expected = [];
		$found = [];
		foreach ($forms as $form => [$block, $tags, $id]) {
			foreach (['held', 'left in the source'] as $how) {
				$reads = [];
				foreach ([2, 5] as $count) {
					$bytes = $this->tiffOf(array_fill(0, $count, $block), [257 => [TTIFFDataType::ULong, [$count]]] + $tags, $id);
					$tiff = $how === 'held' ? TTIFF::fromString($bytes) : $this->lazily($bytes);
					$ifd = $tiff->getEXIF()->getIfd0();
					TCountedTag::$reads = 0;
					foreach (array_intersect_key($ifd->getTags(), array_flip([256, 257, 258, 259, 262, 266, 277, 278, 284, 292, 322, 323, 339])) as $tag) {
						$ifd->setTag(new TCountedTag($tag->getId(), $tag->getType(), $tag->getValues()));
					}
					$removed = $tiff->clearPrivateData(TPrivacyCategory::UnknownBlock);
					TTIFFRaster::toRgb($ifd, 1, $count, false);
					$reads[] = [$removed, TCountedTag::$reads];
				}
				$found["$form, $how"] = [$reads[0][0], $reads[1][0], $reads[1][1] - $reads[0][1]];
				$expected["$form, $how"] = [1, 1, 0];
			}
		}
		self::assertSame($expected, $found);
	}

	public function testWhatIsHeldOfABlockCleanedInItsSourceIsTheBlocksOwn()
	{
		// Each tile was given a geometry, a place and a function of its own, two kilobytes
		// of them where its share of the memory budget is one: a file of 240 KB in tiles of
		// two bytes was a fatal error in a scrub.  What is held now is a range
		// and a number, and what one finding made of a block goes as the next takes its place.
		$forms = [
			'tiles past the picture' => ["\x10x", [322 => [TTIFFDataType::ULong, [2]], 323 => [TTIFFDataType::ULong, [1]]], 324],
			'a tail in a packet' => ["\3Axxx", [259 => [TTIFFDataType::UShort, [32773]]], 273],
			'bits between fax-coded rows, and a tail' => ["\x80" . TCCITTFaxCompressor::compress("\xF0", 1, TCCITTFaxCompressor::Group3) . 'tail', [258 => [TTIFFDataType::UShort, [1]], 259 => [TTIFFDataType::UShort, [3]]], 273],
		];
		$count = 100;
		$found = [];
		foreach ($forms as $form => [$block, $tags, $id]) {
			$tiff = $this->lazily($this->tiffOf(array_fill(0, $count, $block), $tags + [
				256 => [TTIFFDataType::ULong, [1]], 257 => [TTIFFDataType::ULong, [$count]], 278 => [TTIFFDataType::ULong, [1]],
			], $id));
			$tiff->getUnreadData();
			gc_mem_caches();   // what making the file left behind is given back, and not there to be used
			memory_reset_peak_usage();
			$before = memory_get_usage();
			$removed = $tiff->clearPrivateData(TPrivacyCategory::UnknownBlock);
			$held = memory_get_peak_usage() - $before;
			$found[$form] = [$removed > 0, $held < 900 * $count ? 'the block and a number' : "$held bytes", $tiff->getUnreadData()];
		}
		self::assertSame(array_fill_keys(array_keys($forms), [true, 'the block and a number', []]), $found);
	}

	public function testASegmentOfAJpegStripIsHeldToTheLengthItsDefinitionGivesIt()
	{
		// A segment a decoder reads was kept whatever it held past what is read of it, and a
		// table segment that holds no table as well: words put there stayed, unreported,
		// where a JPEG file loses them.
		$segment = static fn (int $marker, string $payload): string => "\xFF" . chr($marker) . pack('n', strlen($payload) + 2) . $payload;
		$quantization = "\0" . str_repeat("\x10", 64);
		$huffman = "\0\1" . str_repeat("\0", 15) . "\5";
		$adobe = "Adobe\0\x64\0\0\0\0\1";
		$scan = "\1\1\0\0\x3F\0";
		$long = [
			"Adobe's segment" => [0xEE, $adobe], 'the restart interval' => [0xDD, "\0\4"], 'a quantization table' => [0xDB, $quantization],
			'a Huffman table' => [0xC4, $huffman], 'the conditioning of a coder' => [0xCC, "\0\1"], 'a frame' => [0xC0, "\x08\0\2\0\4\1\1\x11\0"],
			'a hierarchical picture' => [0xDE, "\x08\0\2\0\4\1\1\x11\0"], 'the number of lines' => [0xDC, "\0\2"], 'a scan' => [0xDA, $scan],
			'no quantization table' => [0xDB, ''], 'no Huffman table' => [0xC4, ''], 'no conditioning' => [0xCC, ''],
		];
		$expected = [];
		$found = [];
		foreach ($long as $name => [$marker, $payload]) {
			// The scan is the picture's own; the others stand ahead of it, the lines behind.
			$rest = $marker === 0xDA ? '' : $segment(0xDA, $scan);
			$coded = "\x12\xFF\x00\x34";
			$stream = static fn (string $piece): string => "\xFF\xD8" . ($marker === 0xDC ? $rest . $coded . $piece : $piece . $rest . $coded) . "\xFF\xD9";
			$bytes = $this->tiffOf([$stream($segment($marker, $payload . 'SECRETS'))], [259 => [TTIFFDataType::UShort, [7]]]);
			$whole = $payload === '';
			$kept = $whole ? '' : $segment($marker, $payload);
			// Left in its source the block keeps its length, and what is gone is fill.
			foreach (['held' => [TTIFF::fromString($bytes), $kept], 'left in the source' => [$this->lazily($bytes), str_repeat("\xFF", $whole ? 11 : 7) . $kept]] as $how => [$tiff, $left]) {
				$report = strstr($tiff->getUnreadData()['JPEG segments in image data'] ?? '', ':', true);
				$removed = $tiff->clearPrivateData();
				$again = TTIFF::fromString($this->written($tiff));
				$found["$name, $how"] = [$report, $removed, array_map('bin2hex', $again->getEXIF()->getIfd0()->getTag(273)->getExternalData()), $again->getUnreadData(), $again->clearPrivateData()];
				$expected["$name, $how"] = [$whole ? '1 segment, 11 bytes' : '1 segment, 7 bytes', 1, [bin2hex($stream($left))], [], 0];
			}
		}
		self::assertSame($expected, $found);

		// A header that states more than it holds is none a decoder takes: what it holds is
		// not told, and it is said so and kept, and the comment beside it goes all the same.
		// One that holds nothing hides nothing, and is not worth a word.
		$expected = [];
		$found = [];
		// So is a table cut short, the first of its segment or one after others: ImageIO
		// decodes a strip with what there is of a quantization table, and the picture was
		// blank once the segment had gone.
		foreach ([[0xDE, 'SECRETS'], [0xDA, "\xFFSECRET"], [0xDD, 'S'], [0xDA, ''], [0xDD, "\0"],
			[0xDB, substr($quantization, 0, 40)], [0xDB, "$quantization\1SECRET"], [0xC4, substr($huffman, 0, 9)], [0xC4, "$huffman\x10"], [0xCC, "\0\1\1"], [0xDB, "$quantization\0\0\0"]] as [$marker, $held]) {
			$stream = "\xFF\xD8" . $segment($marker, $held) . $segment(0xFE, 'a word') . $segment(0xDA, $scan) . "\x12\xFF\xD9";
			$tiff = TTIFF::fromString($this->tiffOf([$stream], [259 => [TTIFFDataType::UShort, [7]]]));
			$found["$marker $held"] = [array_keys($tiff->getUnreadData()), $tiff->clearPrivateData(), array_keys($tiff->getUnreadData()), $tiff->getEXIF()->getIfd0()->getTag(273)->getExternalData()];
			$left = $held === '' || $held === "\0" || $held === "$quantization\0\0\0" ? [] : ['image data not measured'];
			$expected["$marker $held"] = [['JPEG segments in image data', ...$left], 1, $left, [str_replace($segment(0xFE, 'a word'), '', $stream)]];
		}
		self::assertSame($expected, $found);

		// So is one in the stream an older JPEG names in a field of its own.
		$stream = "\xFF\xD8" . $segment(0xDE, 'SECRETS') . $segment(0xDA, $scan) . "\x12\xFF\xD9";
		$old = TTIFF::fromString($this->tiffOf([], [259 => [TTIFFDataType::UShort, [6]], 513 => [TTIFFDataType::ULong, [0]], 514 => [TTIFFDataType::ULong, [strlen($stream)]]]));
		$old->getEXIF()->getIfd0()->getTag(513)->setExternalData([$stream]);
		self::assertSame([[], 1], array_slice(TTIFFRaster::measureBlocks($old->getEXIF()->getIfd0()), 0, 2));

		// A table a strip has no use for may be another's, or the scan's: none is judged by
		// its use, and a segment of nothing but its tables is as it was.
		$stream = "\xFF\xD8" . $segment(0xDB, $quantization . "\1" . str_repeat("\x11", 64)) . $segment(0xC4, $huffman) . $segment(0xDA, $scan) . "\x12\xFF\xD9";
		self::assertSame([], TTIFF::fromString($this->tiffOf([$stream], [259 => [TTIFFDataType::UShort, [7]]]))->getUnreadData());
	}

	public function testTheTablesStripsShareAreKeptWhereTheyAreCutShort()
	{
		// The same in the JPEGTables field: what there is of a table is what a decoder may
		// read, so it stays, and is told of with the image data it belongs to.  A restart
		// interval of one byte is read by none and goes, and a number of lines, which means
		// nothing there, no longer takes the tables after it along.
		$segment = static fn (int $marker, string $payload): string => "\xFF" . chr($marker) . pack('n', strlen($payload) + 2) . $payload;
		$quantization = "\0" . str_repeat("\x10", 64);
		$half = $segment(0xDB, substr($quantization, 0, 40));
		$table = $segment(0xDB, $quantization);
		$start = "\xFF\xD8";
		$end = "\xFF\xD9";
		$kept = ['image data not measured'];
		$misheld = ['EXIF fields holding other than they are defined to'];
		$cases = [
			'a quantization table' => [$start . $half . $end, $kept, 0, null],
			'one after a whole one' => [$start . $segment(0xDB, "$quantization\1SECRET") . $end, $kept, 0, null],
			'a Huffman table' => [$start . $table . $segment(0xC4, "\0\1\1") . $end, $kept, 0, null],
			'the conditioning of a coder' => [$start . $segment(0xCC, "\0\1\1") . $end, $kept, 0, null],
			'beside a comment' => [$start . $segment(0xFE, 'SECRET') . $half . $end, [...$misheld, ...$kept], 1, $start . $half . $end],
			'zeros where a table would begin' => [$start . $segment(0xDB, "$quantization\0\0") . $end, [], 0, null],
			'words where a table would begin' => [$start . $segment(0xDB, $quantization . 'SECRET') . $end, $misheld, 1, $start . $table . $end],
			'a restart interval of one byte' => [$start . $segment(0xDD, 'S') . $table . $end, $misheld, 1, $start . $table . $end],
			'a number of lines' => [$start . $segment(0xDC, "\0\2") . $table . $end, $misheld, 1, $start . $table . $end],
		];
		$stream = $start . $segment(0xDA, "\1\1\0\0\x3F\0") . "\x12" . $end;
		$expected = [];
		$found = [];
		foreach ($cases as $what => [$tables, $names, $removed, $left]) {
			foreach ([[273, []], [324, [278 => [TTIFFDataType::ULong, []], 322 => [TTIFFDataType::ULong, [4]], 323 => [TTIFFDataType::ULong, [2]]]]] as [$id, $tags]) {
				$bytes = $this->tiffOf([$stream], $tags + [259 => [TTIFFDataType::UShort, [7]], 347 => [TTIFFDataType::Undefined, $tables]], $id);
				$tiff = $id === 273 ? TTIFF::fromString($bytes) : $this->lazily($bytes);
				$report = array_keys($tiff->getUnreadData());
				$count = $tiff->clearPrivateData();
				$again = TTIFF::fromString($this->written($tiff));
				$found["$what, $id"] = [$report, $count, bin2hex($again->getEXIF()->getIfd0()->getTagValue(347)), array_keys($again->getUnreadData()), $again->clearPrivateData()];
				$expected["$what, $id"] = [$names, $removed, bin2hex($left ?? $tables), array_values(array_intersect($names, $kept)), 0];
			}
		}
		self::assertSame($expected, $found);

		// It is told of once for each image, and beside the blocks that are not measured.
		$tags = [259 => [TTIFFDataType::UShort, [7]], 347 => [TTIFFDataType::Undefined, $start . $half . $end]];
		self::assertSame(['image data not measured' => 'the JPEG tables of 2 images, which end inside a table: kept, with whatever there is of it'], TTIFF::fromString($this->tiffOf([$stream], $tags, 273, 2))->getUnreadData());
		$both = TTIFF::fromString($this->tiffOf([$start], $tags))->getUnreadData()['image data not measured'];
		self::assertSame([true, true], [str_starts_with($both, '1 strip or tile whose '), str_ends_with($both, '; the JPEG tables of 1 image, which end inside a table: kept, with whatever there is of it')]);

		// With no image data beside them, or none that they are read for, they are no
		// tables of a picture, and what there is of one goes.
		$alone = TTIFF::fromString($this->tiffOf([], $tags));
		$alone->clearPrivateData();
		self::assertSame(bin2hex("$start$end"), bin2hex($alone->getEXIF()->getIfd0()->getTagValue(347)));
		$other = TTIFF::fromString($this->tiffOf([self::Rows], [347 => $tags[347]]));
		self::assertSame([$misheld, 1, null], [array_keys($other->getUnreadData()), $other->clearPrivateData(), $other->getEXIF()->getIfd0()->getTag(347)]);

		// Longer than may be read whole they are left in the source, and nothing is told of them.
		$bytes = $this->tiffOf([$stream], [347 => [TTIFFDataType::Undefined, $start . $half . $segment(0xFE, str_repeat('long', 1000)) . $end]] + $tags);
		TImageFile::setMaxFileSize(2048);
		try {
			self::assertFalse(TTIFFRaster::hasTablesCutShort($this->lazily($bytes)->getEXIF()->getIfd0()));
		} finally {
			TImageFile::setMaxFileSize(null);
		}
		self::assertTrue(TTIFFRaster::hasTablesCutShort($this->lazily($bytes)->getEXIF()->getIfd0()));
	}

	public function testABlockChangedInAScrubThatIsRefusedIsPutBack()
	{
		// What a change sets of a field is kept before it is set, and a block that is made
		// again without what it held is such a change.  The scrub is stopped once it is done.
		$segment = static fn (int $marker, string $payload): string => "\xFF" . chr($marker) . pack('n', strlen($payload) + 2) . $payload;
		$stream = "\xFF\xD8" . $segment(0xFE, 'SECRET') . $segment(0xDA, "\1\1\0\0\x3F\0") . "\x12\xFF\xD9";
		$tile = "\x10\x20\x30\x40WORDS678\x50\x60\x70\x80WORDS678";
		$files = [
			'strip' => [$this->tiffOf([$stream], [259 => [TTIFFDataType::UShort, [7]]]), 273],
			'tile' => [$this->tiffOf([$tile], [278 => [TTIFFDataType::ULong, []], 322 => [TTIFFDataType::ULong, [12]], 323 => [TTIFFDataType::ULong, [2]]], 324), 324],
		];
		$expected = [];
		$found = [];
		foreach ($files as $what => [$bytes, $id]) {
			foreach (['held' => TTIFF::fromString($bytes), 'left in the source' => $this->lazily($bytes)] as $how => $tiff) {
				$tag = $tiff->getEXIF()->getIfd0()->getTag($id);
				$before = [$tag->getExternalData(), $this->written($tiff), $tiff->getUnreadData()];
				$changed = null;
				try {
					TTIFFDocument::keepChanges(static function () use ($tiff, $tag, $before, &$changed): void {
						$tiff->clearPrivateData();
						$changed = $tag->getExternalData() !== $before[0];
						throw new \LogicException('refused');
					});
				} catch (\LogicException) {
				}
				$found["$what $how"] = [$changed, [$tag->getExternalData(), $this->written($tiff), $tiff->getUnreadData()] === $before, $tiff->clearPrivateData()];
				$expected["$what $how"] = [true, true, 1];
			}
		}
		self::assertSame($expected, $found);
	}

	public function testAPictureOfMoreThanOneSliceIsNoFlatOne()
	{
		// A tile two slices deep is twice as long as its rows, and a picture two slices deep
		// has strips for both: the second slice was taken for bytes after the picture, and a
		// scrub cut it off.  The picture shown is the first slice, as other readers show it.
		$tiles = [278 => [TTIFFDataType::ULong, []], 322 => [TTIFFDataType::ULong, [4]], 323 => [TTIFFDataType::ULong, [2]]];
		$forms = [
			'a tile two deep' => [[self::Rows . 'the next'], $tiles + [32998 => [TTIFFDataType::ULong, [2]]], 324],
			'a picture two deep' => [[self::Rows, 'the next'], [32997 => [TTIFFDataType::ULong, [2]]], 273],
		];
		$found = [];
		$expected = [];
		foreach ($forms as $form => [$blocks, $tags, $id]) {
			$bytes = $this->tiffOf($blocks, $tags, $id);
			foreach ([TTIFF::fromString($bytes), $this->lazily($bytes)] as $at => $tiff) {
				$ifd = $tiff->getEXIF()->getIfd0();
				$found["$form $at"] = [array_keys($tiff->getUnreadData()), $tiff->clearPrivateData(), TTIFFRaster::toRgb($ifd, 4, 2, false), TTIFF::fromString($this->written($tiff))->getEXIF()->getIfd0()->getTag($id)->getExternalData()];
				$expected["$form $at"] = [['image data not measured'], 0, self::Gray, $blocks];
			}
		}
		self::assertSame($expected, $found);
		// One slice is what a file that says nothing has.
		$flat = TTIFF::fromString($this->tiffOf([self::Rows . 'SECRET'], [32997 => [TTIFFDataType::ULong, [1]], 32998 => [TTIFFDataType::ULong, [1]]]));
		self::assertSame([1, [self::Rows]], [$flat->clearPrivateData(), $flat->getEXIF()->getIfd0()->getTag(273)->getExternalData()]);
		// How deep its tiles are says nothing of a picture in strips.
		$strips = TTIFF::fromString($this->tiffOf([self::Rows . 'SECRET'], [32998 => [TTIFFDataType::ULong, [2]]]));
		self::assertSame([1, [self::Rows]], [$strips->clearPrivateData(), $strips->getEXIF()->getIfd0()->getTag(273)->getExternalData()]);
	}

	public function testAFieldThatNamesNoNumberIsNotTakenForItsDefault()
	{
		// A BitsPerSample stored as a fraction or as text was read as the one bit an absent
		// one stands for, and a scrub cut a strip of eight bits a sample to an eighth.  Such
		// a field is there to say the default may not be meant.  The scrub takes what it holds
		// and leaves it empty, since removed it would be the default to the next one.  The
		// picture is shown by the default all the same, as other readers show it.
		$fraction = [TTIFFDataType::URational, [[8, 1]]];
		$text = [TTIFFDataType::Ascii, "SECRET\0"];
		$found = [];
		$expected = [];
		$cases = [[258, $text, true], [258, $fraction, true]];
		foreach ([258, 259, 262, 266, 277, 278, 284, 32997] as $id) {
			$cases[] = [$id, $fraction, false];
		}
		foreach ($cases as $case => [$id, $field, $lazy]) {
			$bytes = $this->tiffOf([self::Rows, 'and more'], [$id => $field]);
			$tiff = $lazy ? $this->lazily($bytes) : TTIFF::fromString($bytes);
			$report = array_keys($tiff->getUnreadData());
			$rgb = TTIFFRaster::toRgb($tiff->getEXIF()->getIfd0(), 4, 2, false);
			$removed = $tiff->clearPrivateData();
			$again = TTIFF::fromString($this->written($tiff));
			$tag = $again->getEXIF()->getIfd0()->getTag($id);
			$found["$case: $id"] = [$report, $rgb, $removed, [$tag?->getType(), $tag?->getValues()], array_keys($again->getUnreadData()), $again->clearPrivateData(), $again->getEXIF()->getIfd0()->getTag(273)->getExternalData()];
			$shown = match (true) {
				$field === $text => null,   // the letter is the number of bits it is read as, and none that is modelled
				$id === 258 => str_repeat("\0", 9) . "\xFF\xFF\xFF" . str_repeat("\0", 6) . "\xFF\xFF\xFF\0\0\0",   // as one bit a sample
				default => self::Gray,
			};
			$expected["$case: $id"] = [['EXIF fields holding other than they are defined to', 'image data not measured'], $shown, 1, [TTIFFDataType::UShort, []], ['image data not measured'], 0, [self::Rows, 'and more']];
		}
		self::assertSame($expected, $found);

		// Numbers in bytes of no type are the numbers, and written as such; an option of a
		// coding the picture is not in is not asked for; and where there is no image data
		// beside it, a field that names no number says nothing, and goes.
		$tiff = TTIFF::fromString($this->tiffOf([self::Rows . 'SECRET'], [258 => [TTIFFDataType::Undefined, "\x08"], 292 => $fraction]));
		$ifd = $tiff->getEXIF()->getIfd0();
		self::assertSame([3, [TTIFFDataType::UShort, [8]], [self::Rows]], [$tiff->clearPrivateData(), [$ifd->getTag(258)->getType(), $ifd->getTag(258)->getValues()], $ifd->getTag(273)->getExternalData()]);
		// So of the rows of a strip in a picture of tiles; but the options of a fax-coded one
		// say how it is read.
		$tiles = TTIFF::fromString($this->tiffOf([self::Rows . 'SECRET'], [278 => $fraction, 322 => [TTIFFDataType::ULong, [4]], 323 => [TTIFFDataType::ULong, [2]]], 324));
		$tiles->clearPrivateData(TPrivacyCategory::UnknownBlock);
		self::assertSame([self::Rows], $tiles->getEXIF()->getIfd0()->getTag(324)->getExternalData());
		$coded = TCCITTFaxCompressor::compress("\xF0\x0F", 4, TCCITTFaxCompressor::Group3);
		self::assertSame([[], 1], $this->measured($this->tiffOf([$coded], [258 => [TTIFFDataType::UShort, [1]], 259 => [TTIFFDataType::UShort, [3]], 292 => $fraction])));
		$signed = TTIFF::fromString($this->tiffOf([self::Rows], [258 => [TTIFFDataType::SByte, [8]]]));
		self::assertSame([1, TTIFFDataType::SShort], [$signed->clearPrivateData(), $signed->getEXIF()->getIfd0()->getTag(258)->getType()]);
		$none = TTIFF::fromString($this->tiffOf([], [258 => $text]));
		$none->clearPrivateData();
		self::assertNull($none->getEXIF()->getIfd0()->getTag(258));
	}

	public function testFillBytesInTheCodedDataOfAScanAreNoEndOfIt()
	{
		// A restart marker may have fill bytes ahead of it, as any marker, and so may a
		// stuffed zero as decoders read it.  Two 0xFF in a row were taken for the start of
		// a marker that ends the scan: the strip was reported as not measured, and what
		// followed its end and the segments in it stayed.
		$segment = static fn (int $marker, string $payload): string => "\xFF" . chr($marker) . pack('n', strlen($payload) + 2) . $payload;
		$scan = $segment(0xDA, "\x01\x01\x00\x00\x3F\x00");
		$comment = $segment(0xFE, 'SECRET');
		$coded = [
			'a restart after fill' => "\x12\xFF\xFF\xD0\x34\xFF\xFF\xFF\xD1\x56",
			'a zero after fill' => "\x12\xFF\xFF\x00\x34",
			'a second scan after fill' => "\x12\xFF\xFF" . $scan . "\x34\xFF\xFF\xD0",
			'fill ahead of the end' => "\x12\xFF\x00\xFF\xFF",
		];
		$expected = [];
		$found = [];
		foreach ($coded as $name => $data) {
			$stream = "\xFF\xD8" . $comment . $scan . $data . "\xFF\xD9";
			$tiff = TTIFF::fromString($this->tiffOf([$stream . 'SECRET'], [259 => [TTIFFDataType::UShort, [7]]]));
			$found[$name] = [array_keys($tiff->getUnreadData()), $tiff->clearPrivateData(), $tiff->getEXIF()->getIfd0()->getTag(273)->getExternalData()];
			$expected[$name] = [['bytes after the image data', 'JPEG segments in image data'], 2, [str_replace($comment, '', $stream)]];
		}
		self::assertSame($expected, $found);
		// A scan whose data ends in fill has no end.
		self::assertSame([[], 1], $this->measured($this->tiffOf(["\xFF\xD8" . $scan . "\x12\xFF\xFF\xFF"], [259 => [TTIFFDataType::UShort, [7]]])));
	}

	public function testSegmentsUnderMarkersTheStandardReservesAreNoPartOfTheStream()
	{
		// JPEG reserves the markers 0xF0 to 0xFD and 0x02 to 0xBF, and a decoder skips
		// what stands under one: it was neither reported nor removed.
		$segment = static fn (int $marker, string $payload): string => "\xFF" . chr($marker) . pack('n', strlen($payload) + 2) . $payload;
		$frame = $segment(0xC0, "\x08\x00\x02\x00\x04\x01\x01\x11\x00");
		$rest = $segment(0xDB, "\0" . str_repeat("\x10", 64)) . $frame . $segment(0xDA, "\x01\x01\x00\x00\x3F\x00") . "\x12\xFF\xD9";
		$found = [];
		$expected = [];
		foreach ([0x02, 0xBF, 0xF0, 0xF8, 0xFD] as $marker) {
			$tiff = TTIFF::fromString($this->tiffOf(["\xFF\xD8" . $segment($marker, 'SECRET') . $rest], [259 => [TTIFFDataType::UShort, [7]]]));
			$found[$marker] = [strstr($tiff->getUnreadData()['JPEG segments in image data'] ?? '', ':', true), $tiff->clearPrivateData(), $tiff->getEXIF()->getIfd0()->getTag(273)->getExternalData()];
			$expected[$marker] = ['1 segment, 10 bytes', 1, ["\xFF\xD8" . $rest]];
		}
		self::assertSame($expected, $found);
		// The frame of JPEG-LS is under one of them, and its coded data is stuffed by
		// another rule: such a stream is not gone through.  After another frame it is
		// a segment like the others.
		$jpegLs = str_replace($frame, $segment(0xF7, substr($frame, 4)), $rest);
		self::assertSame([[], 1], $this->measured($this->tiffOf(["\xFF\xD8" . $jpegLs . 'SECRET'], [259 => [TTIFFDataType::UShort, [7]]])));
		$tiff = TTIFF::fromString($this->tiffOf(["\xFF\xD8" . $frame . $segment(0xF7, 'SECRET') . $rest], [259 => [TTIFFDataType::UShort, [7]]]));
		self::assertSame(1, $tiff->clearPrivateData());
		self::assertSame(["\xFF\xD8" . $frame . $rest], $tiff->getEXIF()->getIfd0()->getTag(273)->getExternalData());
	}

	public function testAJpegBlockEndsAtTheMarkerThatEndsItsStream()
	{
		// A strip of the newer JPEG is a JPEG stream.  Its end is come to through its
		// segments and its scans: the two bytes of the marker inside a segment are that
		// segment's, 0xFF in the coded data is data before a zero and a restart before
		// 0xD0 to 0xD7, and fill bytes may stand ahead of any marker.
		$segment = static fn (int $marker, string $payload): string => "\xFF" . chr($marker) . pack('n', strlen($payload) + 2) . $payload;
		$scan = $segment(0xDA, "\x01\x01\x00\x00\x3F\x00") . "\x12\xFF\x00\x34\xFF\xD0\x56\xFF\xD7\x78";
		$stream = "\xFF\xD8" . $segment(0xE0, "holds \xFF\xD9 and is not the end") . "\xFF\x01" . $segment(0xDB, "\0" . str_repeat("\x10", 64))
			. $scan . $segment(0xC4, "\0\1" . str_repeat("\0", 15) . "\5") . "\xFF\xFF" . $scan . "\xFF\xFF\xFF\xD9";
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
			'PackBits, a literal past the rows, reversed fill order' => [$mirror(chr(19) . self::Rows), [259 => [TTIFFDataType::UShort, [32773]], 266 => [TTIFFDataType::UShort, [2]]]],
			'LZW, reversed fill order' => [$mirror(TLZWCompressor::compress(self::Rows)), [259 => [TTIFFDataType::UShort, [5]], 266 => [TTIFFDataType::UShort, [2]]]],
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
		self::assertSame([$mirror(chr(7) . self::Rows)], $lazy['PackBits, a literal past the rows, reversed fill order, ' . TTIFF::MaxFaxWork][2], 'in the order of bits it is stored in');
	}
}
