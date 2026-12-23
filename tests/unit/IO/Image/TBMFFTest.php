<?php

use Prado\Exceptions\TIOException;
use Prado\Exceptions\TInvalidDataTypeException;
use Prado\Exceptions\TInvalidDataValueException;
use Prado\IO\Image\BMFF\TBMFFFileBox;
use Prado\IO\Image\BMFF\TBMFFItem;
use Prado\IO\Image\ICC\TICCProfile;
use Prado\IO\Image\Meta\TEXIF;
use Prado\IO\Image\Meta\TIPTC;
use Prado\IO\Image\Meta\TXMP;
use Prado\IO\Image\TBMFF;
use Prado\IO\Image\TImageFile;
use Prado\IO\Image\TPrivacyCategory;

/**
 * An ISO base media file is read and written for the two carriers the format actually has —
 * the Adobe `uuid` box a movie carries and the `meta` items a HEIF does — while nothing in
 * the file ever moves, because `iloc` extents and `stco` chunk offsets address it absolutely.
 *
 * The structures here are the ones real writers emit: the layouts were checked against files
 * from libheif (HEIC, AVIF) and ffmpeg (MP4, MOV), including libheif's habit of putting an
 * item's whole address in the `iloc` base offset and leaving the extent offset zero.
 */
class TBMFFTest extends PHPUnit\Framework\TestCase
{
	private function box(string $type, string $payload = ''): string
	{
		return pack('N', 8 + strlen($payload)) . $type . $payload;
	}

	private function fullBox(string $type, string $payload, int $version = 0): string
	{
		return $this->box($type, chr($version) . "\x00\x00\x00" . $payload);
	}

	private function ftyp(string $brand = 'heic', string ...$compatible): string
	{
		return $this->box('ftyp', $brand . pack('N', 0) . implode('', $compatible ?: ['mif1', $brand]));
	}

	/** One `infe` entry: version 2 ids are 16-bit, version 3 ids are 32-bit. */
	private function infe(int $id, string $type, string $name = '', string $contentType = '', int $version = 2): string
	{
		$body = ($version === 2 ? pack('n', $id) : pack('N', $id)) . pack('n', 0) . $type . $name . "\0";
		if ($type === TBMFFItem::MimeType) {
			$body .= $contentType . "\0";
		}
		return $this->fullBox('infe', $body, $version);
	}

	private function iinf(string ...$entries): string
	{
		return $this->fullBox('iinf', pack('n', count($entries)) . implode('', $entries));
	}

	/**
	 * An `iloc` version 0 with 4-byte offset, length and base-offset fields — the widths
	 * libheif writes.  Each entry is [id, baseOffset, extentOffset, length].
	 * @param array<int, array{0: int, 1: int, 2: int, 3: int}> $entries
	 */
	private function iloc(array $entries): string
	{
		$body = chr(0x44) . chr(0x40) . pack('n', count($entries));
		foreach ($entries as [$id, $base, $offset, $length]) {
			$body .= pack('n', $id) . pack('n', 0) . pack('N', $base) . pack('n', 1) . pack('N', $offset) . pack('N', $length);
		}
		return $this->fullBox('iloc', $body);
	}

	private function meta(string ...$children): string
	{
		return $this->fullBox('meta', $this->box('hdlr', str_repeat("\0", 8) . 'pict' . str_repeat("\0", 12)) . implode('', $children));
	}

	/**
	 * A HEIF holding one item whose bytes sit in a trailing `mdat`, laid out the way
	 * libheif does it: the address in the base offset, the extent offset zero.
	 * @param string $itemType
	 * @param string $data
	 * @param string $contentType
	 */
	private function heif(string $itemType = TBMFFItem::ExifType, string $data = "\x00\x00\x00\x00MM\x00\x2a\x00\x00\x00\x08", string $contentType = ''): string
	{
		$ftyp = $this->ftyp();
		$build = fn (int $base) => $this->meta(
			$this->iinf($this->infe(1, $itemType, $itemType, $contentType)),
			$this->iloc([[1, $base, 0, strlen($data)]]),
			$this->fullBox('pitm', pack('n', 1)),
		);
		$mdatOffset = strlen($ftyp) + strlen($build(0)) + 8;
		return $ftyp . $build($mdatOffset) . $this->box('mdat', $data);
	}

	private function movie(string ...$extra): string
	{
		return $this->ftyp('isom', 'isom', 'mp41')
			. $this->box('mdat', str_repeat("\x11", 32))
			. $this->box('moov', $this->box('mvhd', str_repeat("\0", 8)) . $this->box('udta', $this->meta()))
			. implode('', $extra);
	}

	/** A classic QuickTime user-data text atom: length, language, then the text. */
	private function atom(string $type, string $text, int $language = TBMFF::UndefinedLanguage): string
	{
		return $this->box($type, pack('n', strlen($text)) . pack('n', $language) . $text);
	}

	/** One iTunes key holding a UTF-8 `data` value. */
	private function ilstKey(string $key, string $text, int $typeIndicator = TBMFF::TextTypeIndicator): string
	{
		return $this->box($key, $this->box('data', pack('N', $typeIndicator) . pack('N', 0) . $text));
	}

	/** A movie whose `moov` is last, so resizing it moves nothing. */
	private function movieWithUserData(string $udta): string
	{
		return $this->ftyp('isom', 'isom', 'mp41')
			. $this->box('mdat', str_repeat("\x11", 32))
			. $this->box('moov', $this->box('mvhd', str_repeat("\0", 8)) . $this->box('udta', $udta));
	}

	/** A faststart movie: `moov` comes first, with a free-space box before the media. */
	private function faststart(string $udta, int $freePayload = 0): string
	{
		return $this->ftyp('isom', 'isom', 'mp41')
			. $this->box('moov', $this->box('mvhd', str_repeat("\0", 8)) . $this->box('udta', $udta))
			. $this->box('free', str_repeat("\0", $freePayload))
			. $this->box('mdat', str_repeat("\x11", 32));
	}

	/** An `ipma` entry list: one item with [essential, index] associations. */
	private function ipma(int $item, array $associations, int $version = 0, int $flags = 0): string
	{
		$body = pack('N', 1) . ($version < 1 ? pack('n', $item) : pack('N', $item)) . chr(count($associations));
		foreach ($associations as [$essential, $index]) {
			$top = ($flags & 1) ? 0x8000 : 0x80;
			$value = $index | ($essential ? $top : 0);
			$body .= ($flags & 1) ? pack('n', $value) : chr($value);
		}
		return $this->box('ipma', chr($version) . substr(pack('N', $flags), 1) . $body);
	}

	/**
	 * A still holding one item whose bytes are in a trailing `mdat`, with an `iprp` tree of
	 * item properties — the shape a HEIF keeps an ICC profile in.
	 * @param array $properties
	 * @param ?string $ipma
	 * @param string $data
	 */
	private function heifWithProperties(array $properties, ?string $ipma = null, string $data = 'item bytes'): string
	{
		$ipco = $this->box('ipco', implode('', $properties));
		$associations = [];
		for ($i = 1; $i <= count($properties); $i++) {
			$associations[] = [false, $i];
		}
		$iprp = $this->box('iprp', $ipco . ($ipma ?? $this->ipma(1, $associations)));
		$ftyp = $this->ftyp();
		$build = fn (int $base) => $this->meta(
			$this->iinf($this->infe(1, 'hvc1', 'image')),
			$this->iloc([[1, $base, 0, strlen($data)]]),
			$this->fullBox('pitm', pack('n', 1)),
			$iprp,
		);
		return $ftyp . $build(strlen($ftyp) + strlen($build(0)) + 8) . $this->box('mdat', $data);
	}

	public function testAPrimaryItemBoxTooShortForItsVersionNamesNoItem()
	{
		// Version 1 states the id in four bytes: a box with room for two has stated none,
		// so there is no picture for a profile to be given to.
		$named = $this->fullBox('pitm', pack('n', 1));
		$short = $this->fullBox('pitm', pack('n', 1), 1);
		self::assertSame(strlen($named), strlen($short));
		$bare = TBMFF::fromString(str_replace($named, $short, $this->heif()));
		try {
			$bare->setICCProfile(str_repeat('Q', 32));
			self::fail('a profile was given to no item');
		} catch (TIOException $e) {
			self::assertSame('bmff_icc_no_primary_item', $e->getErrorCode());
		}
	}

	/** A `colr` box of a colour type. */
	private function colr(string $type, string $payload): string
	{
		return $this->box('colr', $type . $payload);
	}

	private function exif(string $artist = 'A. Photographer'): TEXIF
	{
		$exif = new TEXIF();
		$exif->setSignature('');
		$exif->setValueByName('Artist', $artist);
		return $exif;
	}

	//
	// ─── Detection and brands ────────────────────────────────────────────────
	//

	public function testDetection(): void
	{
		self::assertTrue(TBMFF::isBMFF($this->heif()));
		self::assertTrue(TBMFF::isBMFF($this->movie()));
		self::assertFalse(TBMFF::isBMFF('short'));
		self::assertFalse(TBMFF::isBMFF(str_repeat('x', 32)));
		self::assertFalse(TBMFF::isBMFF(pack('N', 999) . 'ftyp' . str_repeat('x', 16)), 'a length past the data is not a ftyp');
		self::assertInstanceOf(TBMFF::class, TImageFile::fromString($this->heif()));
	}

	public function testBrandsNameTheFormat(): void
	{
		self::assertSame('HEIF', TBMFF::fromString($this->heif())->getFormat());
		self::assertSame('heic', TBMFF::fromString($this->heif())->getBrand());
		self::assertSame(['mif1', 'heic'], TBMFF::fromString($this->heif())->getCompatibleBrands());

		self::assertSame('MP4', TBMFF::fromString($this->movie())->getFormat());
		self::assertSame('AVIF', TBMFF::fromString($this->ftyp('avif', 'mif1', 'avif'))->getFormat());
		self::assertSame('MOV', TBMFF::fromString($this->ftyp('qt  ', 'qt  '))->getFormat());
		self::assertSame('BMFF', TBMFF::fromString($this->ftyp('zzzz', 'zzzz'))->getFormat(), 'an unknown brand is still readable');
	}

	public function testSomethingWithoutAFtypIsRefused(): void
	{
		$this->expectException(TIOException::class);
		TBMFF::fromString($this->box('moov', 'x') . $this->box('mdat', 'y'));
	}

	public function testUntouchedFilesRewriteByteForByte(): void
	{
		foreach ([$this->heif(), $this->movie(), $this->heif() . 'tail'] as $bytes) {
			self::assertSame($bytes, TBMFF::fromString($bytes)->toBinary());
		}
	}

	//
	// ─── Items ───────────────────────────────────────────────────────────────
	//

	public function testItemsJoinTheirDescriptionToTheirLocation(): void
	{
		$bmff = TBMFF::fromString($this->heif());
		$items = $bmff->getItems();
		self::assertCount(1, $items);

		$item = $items[0];
		self::assertSame(1, $item->getId());
		self::assertSame(TBMFFItem::ExifType, $item->getType());
		self::assertSame(TBMFFItem::ExifType, $item->getName());
		self::assertSame(TBMFFItem::FileConstruction, $item->getConstructionMethod());
		self::assertSame(12, $item->getLength());
		self::assertTrue($item->getIsWritable());
		self::assertGreaterThan(0, $item->getBaseOffset(), 'libheif puts the address in the base offset');
		self::assertSame($item->getBaseOffset(), $item->getOffset(), 'and leaves the extent offset zero');

		self::assertSame("\x00\x00\x00\x00MM\x00\x2a\x00\x00\x00\x08", $bmff->getItemData($item));
		self::assertSame($item, $bmff->getItem(TBMFFItem::ExifType));
		self::assertNull($bmff->getItem('av01'));
		self::assertSame([], TBMFF::fromString($this->ftyp())->getItems(), 'a file with no meta box has no items');
	}

	public function testAMimeItemCarriesItsContentType(): void
	{
		$bmff = TBMFF::fromString($this->heif(TBMFFItem::MimeType, '<x:xmpmeta/>', TBMFFItem::XmpContentType));
		$item = $bmff->getItem(TBMFFItem::MimeType);
		self::assertNotNull($item);
		self::assertSame(TBMFFItem::XmpContentType, $item->getContentType());
		self::assertTrue($item->getIsXmp());
		self::assertSame('<x:xmpmeta/>', $bmff->getItemData($item));

		$other = TBMFF::fromString($this->heif(TBMFFItem::MimeType, 'data', 'text/plain'));
		self::assertFalse($other->getItem(TBMFFItem::MimeType)?->getIsXmp());
	}

	public function testVersionThreeEntriesUseAWiderItemId(): void
	{
		$data = 'payload';
		$ftyp = $this->ftyp();
		$build = fn (int $base) => $this->meta(
			$this->iinf($this->infe(70000, TBMFFItem::ExifType, 'big', '', 3)),
			$this->iloc([[70000, $base, 0, strlen($data)]]),
		);
		$bytes = $ftyp . $build(strlen($ftyp) + strlen($build(0)) + 8) . $this->box('mdat', $data);
		$item = TBMFF::fromString($bytes)->getItems()[0] ?? null;
		self::assertSame(70000, $item?->getId());
		self::assertSame('big', $item?->getName());
	}

	public function testAnItemLocatedInIdatIsRead(): void
	{
		$bytes = $this->ftyp() . $this->meta(
			$this->iinf($this->infe(1, TBMFFItem::ExifType)),
			$this->box('idat', 'XXhello'),
			$this->fullBox('iloc', chr(0x44) . chr(0x40) . pack('n', 1)
				. pack('n', 1) . pack('n', 1) . pack('n', 0) . pack('N', 0) . pack('n', 1) . pack('N', 2) . pack('N', 5), 1),
		);
		$item = TBMFF::fromString($bytes)->getItems()[0] ?? null;
		self::assertSame(TBMFFItem::IdatConstruction, $item?->getConstructionMethod());
		self::assertSame('hello', TBMFF::fromString($bytes)->getItemData($item));
		self::assertFalse($item->getIsWritable(), 'an idat item is not repointed into a new mdat');
	}

	public function testAnItemInIdatIsWrittenNoFurtherThanTheBoxGoes(): void
	{
		// The item says it is two gigabytes long; the box holds five bytes of it.
		$build = fn (int $offset, int $length): string => $this->ftyp() . $this->meta(
			$this->iinf($this->infe(1, TBMFFItem::ExifType)),
			$this->box('idat', 'XXhello'),
			$this->fullBox('iloc', chr(0x44) . chr(0x40) . pack('n', 1)
				. pack('n', 1) . pack('n', 1) . pack('n', 0) . pack('N', 0) . pack('n', 1) . pack('N', $offset) . pack('N', $length), 1),
		);
		$bytes = $build(2, 0x7FFFFFF0);
		$bmff = TBMFF::fromString($bytes);
		self::assertSame('hello', $bmff->getItemData($bmff->getItems()[0]));
		$bmff->setItemData($bmff->getItems()[0], 'bye');
		$out = $bmff->toBinary();
		self::assertSame(strlen($bytes), strlen($out));
		self::assertStringContainsString("idatXXbye\0\0", $out);
		try {
			$bmff->setItemData($bmff->getItems()[0], 'longer');
			self::fail('six bytes were written where the box holds five');
		} catch (TIOException $e) {
		}
		self::assertSame($out, $bmff->toBinary());

		// An item that begins past the end of the box has nothing there to write over.
		$outside = TBMFF::fromString($build(100, 5));
		self::assertNull($outside->getItemData($outside->getItems()[0]));
		$outside->setItemData($outside->getItems()[0], '');
		self::assertSame($build(100, 5), $outside->toBinary());
		$this->expectException(TIOException::class);
		$outside->setItemData($outside->getItems()[0], 'x');
	}

	public function testBytesAppendedToAFileWithBytesAfterItsLastBoxAreFoundAgain(): void
	{
		// Bytes after the last box that are no box stay last; the new media data goes
		// before them, and the item has to say so.
		$bytes = $this->heif(TBMFFItem::ExifType, 'short') . 'END';
		$bmff = TBMFF::fromString($bytes);
		$bmff->setItemData($bmff->getItem(TBMFFItem::ExifType), 'longer than it was');
		$out = $bmff->toBinary();
		self::assertStringEndsWith('longer than it wasEND', $out);
		$round = TBMFF::fromString($out);
		self::assertSame('longer than it was', $round->getItemData($round->getItem(TBMFFItem::ExifType)));
	}

	public function testUnreadableLocationsReadAsNull(): void
	{
		$bmff = TBMFF::fromString($this->heif());
		$zero = new TBMFFItem(9, TBMFFItem::ExifType);
		self::assertNull($bmff->getItemData($zero), 'an item with no length has no data');

		$other = new TBMFFItem(9, TBMFFItem::ExifType);
		$other->setLocation(2, 0, -1, 0, 0, 4, 0, 4, 4, 4, true);
		self::assertNull($bmff->getItemData($other), 'construction method 2 is not resolved');

		$past = new TBMFFItem(9, TBMFFItem::ExifType);
		$past->setLocation(TBMFFItem::FileConstruction, 0, -1, 0, 1 << 24, 4, 0, 4, 4, 4, true);
		self::assertNull($bmff->getItemData($past));

		$noIdat = new TBMFFItem(9, TBMFFItem::ExifType);
		$noIdat->setLocation(TBMFFItem::IdatConstruction, 0, -1, 0, 0, 4, 0, 4, 4, 4, true);
		self::assertNull($bmff->getItemData($noIdat), 'there is no idat box to read from');
	}

	public function testOddlyShapedItemTablesAreToleratedRatherThanTrusted(): void
	{
		// A box inside iinf that is not an infe entry, an infe of the older layout that
		// states no item type, and an unterminated item name.
		$data = 'payload';
		$ftyp = $this->ftyp();
		$entries = $this->box('free', 'pad')
			. $this->fullBox('infe', pack('n', 5) . pack('n', 0) . 'Exif' . 'old', 0)
			. $this->fullBox('infe', pack('n', 1) . pack('n', 0) . TBMFFItem::ExifType . 'unterminated', 2);
		$build = fn (int $base) => $this->meta(
			$this->fullBox('iinf', pack('n', 3) . $entries),
			$this->iloc([[1, $base, 0, strlen($data)]]),
		);
		$bytes = $ftyp . $build(strlen($ftyp) + strlen($build(0)) + 8) . $this->box('mdat', $data);

		$items = TBMFF::fromString($bytes)->getItems();
		self::assertCount(2, $items, 'the stray box is skipped');
		self::assertSame([5, TBMFFItem::UntypedType, 'Exifold'], [$items[0]->getId(), $items[0]->getType(), $items[0]->getName()], 'an entry of the older layout describes an item of no type');
		self::assertSame('unterminated', $items[1]->getName());
		self::assertSame($data, TBMFF::fromString($bytes)->getItemData($items[1]));
	}

	public function testAVersionTwoItemLocationTableIsRead(): void
	{
		// iloc version 2 widens the item count and the ids to 32 bits and carries a
		// construction method per item.
		$data = 'in the file';
		$ftyp = $this->ftyp();
		$build = fn (int $base) => $this->meta(
			$this->iinf($this->infe(70000, TBMFFItem::ExifType, 'wide', '', 3)),
			$this->fullBox('iloc', chr(0x44) . chr(0x40) . pack('N', 1)
				. pack('N', 70000) . pack('n', TBMFFItem::FileConstruction) . pack('n', 0)
				. pack('N', $base) . pack('n', 1) . pack('N', 0) . pack('N', strlen($data)), 2),
		);
		$bytes = $ftyp . $build(strlen($ftyp) + strlen($build(0)) + 8) . $this->box('mdat', $data);

		$item = TBMFF::fromString($bytes)->getItems()[0] ?? null;
		self::assertSame(70000, $item?->getId());
		self::assertSame(TBMFFItem::FileConstruction, $item?->getConstructionMethod());
		self::assertSame($data, TBMFF::fromString($bytes)->getItemData($item));
	}

	//
	// ─── Writing an item without moving the file ─────────────────────────────
	//

	public function testRepointingAnItemMovesNothingThatWasAlreadyThere(): void
	{
		$old = "\x00\x00\x00\x00MM\x00\x2a\x00\x00\x00\x08";
		$bytes = $this->heif();
		$bmff = TBMFF::fromString($bytes);
		$item = $bmff->getItem(TBMFFItem::ExifType);
		self::assertNotNull($item);

		$bmff->setItemData($item, 'a considerably longer exif payload than before');
		$out = $bmff->toBinary();

		// Every byte of the original file is where it was, except the two iloc fields and
		// the item's old bytes, which are zeroed rather than left behind.
		$was = strpos($bytes, $old);
		$differing = [];
		for ($i = 0; $i < strlen($bytes); $i++) {
			if ($out[$i] !== $bytes[$i] && ($i < $was || $i >= $was + strlen($old))) {
				$differing[] = $i;
			}
		}
		self::assertCount(2, $differing, 'only the extent offset and length change');
		self::assertSame(str_repeat("\0", strlen($old)), substr($out, $was, strlen($old)), 'the old bytes are zeroed');
		self::assertSame(strpos($bytes, 'mdat'), strpos($out, 'mdat'), 'the media does not move');
		self::assertGreaterThan(strlen($bytes), strlen($out), 'the new bytes are appended');

		$round = TBMFF::fromString($out);
		self::assertSame('a considerably longer exif payload than before', $round->getItemData($round->getItem(TBMFFItem::ExifType)));
	}

	public function testBytesNoLongerThanTheOldAreWrittenOverThem(): void
	{
		$bytes = $this->heif(TBMFFItem::ExifType, 'the name of a person');
		$bmff = TBMFF::fromString($bytes);

		$bmff->setItemData($bmff->getItem(TBMFFItem::ExifType), 'nobody');
		$out = $bmff->toBinary();

		self::assertSame(strlen($bytes), strlen($out), 'the slot keeps its size, so nothing is appended');
		self::assertSame(1, substr_count($out, 'mdat'));
		self::assertStringNotContainsString('person', $out, 'none of the old bytes are left behind');
		self::assertStringEndsWith('nobody' . str_repeat("\0", 14), $out, 'the remainder of the slot is zeroed');
		$round = TBMFF::fromString($out);
		self::assertSame('nobody', $round->getItemData($round->getItem(TBMFFItem::ExifType)));

		// The same length is the same case, and so is nothing at all.
		$bmff->setItemData($bmff->getItem(TBMFFItem::ExifType), 'no one');
		self::assertSame(strlen($bytes), strlen($bmff->toBinary()));
		$bmff->setItemData($bmff->getItem(TBMFFItem::ExifType), '');
		self::assertStringEndsWith(str_repeat("\0", 20), $bmff->toBinary());
		self::assertNull($bmff->getItemData($bmff->getItem(TBMFFItem::ExifType)));

		// An emptied item locates nothing, so its next bytes have no slot to go back into.
		$bmff->setItemData($bmff->getItem(TBMFFItem::ExifType), 'x');
		self::assertSame(2, substr_count($bmff->toBinary(), 'mdat'));
	}

	public function testAnItemHeldFromBeforeAnEditIsTheItemOfItsId(): void
	{
		// An item states where its bytes lay when it was read.  Written through one held
		// from before a profile moved everything, the bytes went over the picture that lies
		// there now, and the item itself kept the old ones.
		$iprp = $this->box('iprp', $this->box('ipco', $this->box('ispe', str_repeat("\0", 12))) . $this->ipma(1, [[false, 1]]));
		$bytes = $this->still([$this->infe(1, 'hvc1'), $this->infe(2, 'Exif'), $this->infe(3, 'abcd')], fn (int $at): string => $this->iloc([[1, $at, 0, 40], [2, $at, 40, 40], [3, $at, 80, 4]]), '', str_repeat('P', 40) . str_repeat('E', 40) . 'ABCD', $iprp);
		$file = TBMFF::fromString($bytes);
		[$picture, $exif, $other] = $file->getItems();
		$file->setICCProfile(str_repeat('p', 40));
		self::assertNotSame($exif, $file->getItemById(2));
		self::assertSame(str_repeat('E', 40), $file->getItemData($exif));
		$file->setItemData($exif, str_repeat('N', 40));
		self::assertSame(str_repeat('N', 40), $file->getItemData($file->getItemById(2)));
		self::assertSame(str_repeat('P', 40), $file->getItemData($picture));

		// One the file no longer holds, or whose id is now another kind of item's, is none.
		$file->clearPrivateData();
		$gone = [new TBMFFItem(9, 'hvc1'), new TBMFFItem(1, 'Exif')];
		self::assertNull($file->getItemData($gone[0]));
		$before = $file->toBinary();
		foreach ($gone as $item) {
			self::assertNull($file->getItemData($item));
			try {
				$file->setItemData($item, 'x');
				self::fail('an item the file does not hold was written');
			} catch (TIOException $e) {
				self::assertStringContainsString('no such item', $e->getMessage());
			}
		}
		self::assertSame($before, $file->toBinary());
	}

	/**
	 * A still whose `mdat` holds 'AAAABBBBCCCC', with an Exif item over the middle four bytes
	 * and whatever second entry the caller gives the location table.
	 * @param string $other The second `iloc` entry, given the offset of the media bytes.
	 * @param int $version The `iloc` version.
	 * @param string $infe The second item's description.
	 */
	private function heifSharing(callable $other, int $version = 0, ?string $infe = null): string
	{
		$ftyp = $this->ftyp();
		$build = function (int $media) use ($other, $version, $infe): string {
			$method = $version === 0 ? '' : pack('n', TBMFFItem::FileConstruction);
			return $this->meta(
				$this->iinf($this->infe(1, TBMFFItem::ExifType, 'Exif'), $infe ?? $this->infe(2, 'hvc1', 'image')),
				$this->fullBox('iloc', chr(0x44) . chr(0x40) . pack('n', 2)
					. pack('n', 1) . $method . pack('n', 0) . pack('N', $media + 4) . pack('n', 1) . pack('N', 0) . pack('N', 4)
					. $other($media), $version),
				$this->fullBox('pitm', pack('n', 2)),
			);
		};
		return $ftyp . $build(strlen($ftyp) + strlen($build(0)) + 8) . $this->box('mdat', 'AAAABBBBCCCC');
	}

	public function testBytesAnotherExtentSharesAreNeitherReusedNorZeroed(): void
	{
		$entry = fn (int $base, array $extents, string $method = '') => pack('n', 2) . $method . pack('n', 0) . pack('N', $base) . pack('n', count($extents))
			. implode('', array_map(fn (array $e) => pack('N', $e[0]) . pack('N', $e[1]), $extents));
		$shared = [
			'an extent over the same bytes' => fn (int $m) => $entry($m, [[2, 8]]),
			'a later extent of a split item' => fn (int $m) => $entry($m, [[0, 2], [6, 6]]),
		];
		foreach ($shared as $case => $other) {
			$bmff = TBMFF::fromString($this->heifSharing($other));
			$bmff->setItemData($bmff->getItem(TBMFFItem::ExifType), 'xy');
			$out = $bmff->toBinary();
			self::assertStringContainsString('AAAABBBBCCCC', $out, "$case: the shared bytes are left as they were");
			self::assertSame(2, substr_count($out, 'mdat'), "$case: the new bytes are appended instead");
			self::assertSame('xy', TBMFF::fromString($out)->getItemData(TBMFF::fromString($out)->getItem(TBMFFItem::ExifType)));
		}

		$alone = [
			'extents on either side' => [fn (int $m) => $entry($m, [[0, 4], [8, 4]]), 0],
			'an empty extent inside it' => [fn (int $m) => $entry($m, [[5, 0]]), 0],
			'an extent measured from idat' => [fn (int $m) => $entry(0, [[4, 4]], pack('n', TBMFFItem::IdatConstruction)), 1],
			'an extent no file could hold' => [fn (int $m) => $entry(0, [[0xFFFFFFFF, 0xFFFFFFFF]]), 0],
			'an entry declaring more extents than it has' => [fn (int $m) => pack('n', 2) . pack('n', 0) . pack('N', $m) . pack('n', 9) . pack('N', 0) . pack('N', 2), 0],
		];
		foreach ($alone as $case => [$other, $version]) {
			$bmff = TBMFF::fromString($this->heifSharing($other, $version));
			$bmff->setItemData($bmff->getItem(TBMFFItem::ExifType), 'xy');
			self::assertStringEndsWith("AAAAxy\0\0CCCC", $bmff->toBinary(), "$case: the item's own bytes are written over");
		}
	}

	public function testItemNamesAreFoundInEitherWidthOfEntry(): void
	{
		// The list of entries counts them in two bytes or, past its first version, in
		// four, and an entry of version 3 gives its item's id four bytes where the others
		// give it two: the name follows either.
		$ftyp = $this->ftyp();
		$data = 'PICTURE-BYTES!';
		$build = fn (int $media): string => $this->meta(
			$this->fullBox('iinf', pack('N', 2) . $this->infe(1, 'hvc1', 'SECRET-picturename') . $this->infe(70000, 'hvc1', 'SECRET-widename', '', 3), 1),
			$this->iloc([[1, $media, 0, strlen($data)]]),
			$this->fullBox('pitm', pack('n', 1)),
		);
		$bytes = $ftyp . $build(strlen($ftyp) + strlen($build(0)) + 8) . $this->box('mdat', $data);

		$file = TBMFF::fromString($bytes);
		self::assertSame(2, $file->clearPrivateData(TPrivacyCategory::Description));
		$out = $file->toBinary();
		self::assertStringNotContainsString('SECRET', $out);
		self::assertSame(strlen($bytes), strlen($out));
		self::assertSame(strpos($bytes, $data), strpos($out, $data));
		self::assertSame(0, TBMFF::fromString($out)->clearPrivateData(TPrivacyCategory::Description));
	}

	public function testAKeyedHandlerNameIsEmptiedInABoxOfEitherHeader(): void
	{
		// Keyed metadata as QuickTime writes it is not read as a box of boxes, so the name
		// its handler gives itself is found by where it lies in the box -- past a header
		// of eight bytes, or of sixteen where the box states its length in eight.
		$handler = $this->fullBox('hdlr', pack('N', 0) . 'mdta' . str_repeat("\0", 12) . "SECRET-keyedhandler\0");
		$key = 'com.apple.quicktime.live-photo.auto';
		$inner = $handler . $this->fullBox('keys', pack('N', 1) . pack('N', 8 + strlen($key)) . 'mdta' . $key)
			. $this->box('ilst', $this->box(pack('N', 1), $this->box('data', pack('NN', 22, 0) . "\x01")));
		$keyed = pack('N', 1) . 'meta' . pack('J', 16 + strlen($inner)) . $inner;
		$movie = $this->box('ftyp', 'qt  ' . pack('N', 0) . 'qt  ')
			. $this->box('mdat', str_repeat("\x11", 32))
			. $this->box('moov', $this->fullBox('mvhd', str_repeat("\0", 96)) . $keyed);

		$file = TBMFF::fromString($movie);
		self::assertSame([], $file->getUnreadData(), 'the key describes the video, and says a number of it');
		self::assertSame(1, $file->clearPrivateData(TPrivacyCategory::Software));
		$out = $file->toBinary();
		self::assertStringNotContainsString('SECRET', $out);
		self::assertSame(strlen($movie), strlen($out));
		self::assertSame(substr($keyed, 0, 16), substr($out, strpos($movie, $keyed), 16), 'the box keeps the header it had');
		self::assertStringContainsString($key, $out, 'the key is still there');
		self::assertSame(0, TBMFF::fromString($out)->clearPrivateData(TPrivacyCategory::Software));
	}

	public function testTheWallClockOfAFragmentAndTheVendorOfAHandlerAreZeroedWhereTheyLie(): void
	{
		// A fragment's producer reference states the time of day its media was made, by
		// the clock of the network: a time like any other the file holds.  QuickTime gives
		// the twelve bytes before a handler's name to the maker of the component, its flags
		// and their mask, which name the writer.
		$ntp = pack('NN', 0xE9000000, 0x12345678);
		$prft = $this->fullBox('prft', pack('N', 1) . $ntp . pack('N', 1234));
		$wide = $this->fullBox('prft', pack('N', 2) . $ntp . pack('J', 1234), 1);
		$unset = $this->fullBox('prft', pack('N', 3) . str_repeat("\0", 8) . pack('N', 1234));
		$short = $this->fullBox('prft', pack('N', 4) . "\xE9\x01");
		$handler = $this->fullBox('hdlr', pack('N', 0) . 'vide' . 'appl' . pack('NN', 0x40000000, 0x0001001F) . "SECRET-handler\0");
		$plain = $this->fullBox('hdlr', pack('N', 0) . 'soun' . str_repeat("\0", 12) . "\0");
		$movie = $this->ftyp('isom', 'isom', 'mp41')
			. $this->box('moov', $this->fullBox('mvhd', str_repeat("\0", 96))
				. $this->box('trak', $this->box('mdia', $handler)) . $this->box('trak', $this->box('mdia', $plain)))
			. $prft . $wide . $unset . $short
			. $this->box('mdat', str_repeat("\x11", 32));

		$file = TBMFF::fromString($movie);
		self::assertSame(3, $file->clearPrivateData(TPrivacyCategory::Timestamp), 'three of the four state a time');
		$out = $file->toBinary();
		self::assertSame(strlen($movie), strlen($out));
		self::assertStringNotContainsString($ntp, $out);
		self::assertStringContainsString(pack('N', 4) . "\0\0", $out, 'what there is of a time cut short is zeroed');
		self::assertStringContainsString(pack('N', 1) . str_repeat("\0", 8) . pack('N', 1234), $out, 'the media time is the media\'s, and stays');
		self::assertStringContainsString('appl', $out, 'the vendor goes with the software, not with the time');

		self::assertSame(1, $file->clearPrivateData(TPrivacyCategory::Software));
		$out = $file->toBinary();
		self::assertStringNotContainsString('appl', $out);
		self::assertStringNotContainsString('SECRET', $out);
		self::assertStringContainsString(pack('N', 0) . 'vide' . str_repeat("\0", 12), $out, 'the handler still says what it handles');
		self::assertSame(0, TBMFF::fromString($out)->clearPrivateData(TPrivacyCategory::Software | TPrivacyCategory::Timestamp));
	}

	//
	// ─── A removal names what it removes; what is kept is held to its form ───
	//

	/** A still whose picture is described by further items, each with its bytes. */
	private function stillOfCopies(string $type, string $contentType, array $copies): string
	{
		$parts = [1 => 'PICTURE-BYTES!'] + array_combine(range(2, count($copies) + 1), $copies);
		$iloc = function (int $at) use ($parts): string {
			$rows = [];
			foreach ($parts as $id => $bytes) {
				$rows[] = [$id, $at, 0, strlen($bytes)];
				$at += strlen($bytes);
			}
			return $this->iloc($rows);
		};
		$entries = [$this->infe(1, 'hvc1')];
		$references = '';
		foreach (array_slice(array_keys($parts), 1) as $id) {
			$entries[] = $this->infe($id, $type, '', $contentType);
			$references .= $this->reference('cdsc', $id, 1);
		}
		return $this->still($entries, $iloc, $references, implode('', $parts));
	}

	public function testEveryPairingOfCopiesThatReadAndCopiesThatDoNotIsScrubbedInOnePass(): void
	{
		// A removal names the boxes and the items it removes.  One that looked again for
		// boxes of its kind found, once the first of two `uuid` boxes that are no packet
		// had become free space, that the second was now the first: a scrub of everything
		// left it, and the next scrub removed it.
		$packet = function (bool $reads, int $n): string {
			$xmp = new TXMP();
			$xmp->setProperty(TXMP::NS_DC, 'creator', "SECRET-$n");
			return $reads ? $xmp->toPacketText() : "SECRET-$n that is no packet";
		};
		$block = fn (bool $reads, int $n): string => pack('N', 0) . ($reads ? $this->exif("SECRET-$n")->toBinary() : "SECRET-$n that is no block");
		$profile = fn (bool $reads, int $n): string => $reads ? ICCProfileBuilder::sRgb() : "SECRET-$n that is no profile";
		$carriers = [
			'the uuid box of a movie' => [$packet, fn (array $copies): string => $this->movie(...array_map(fn (string $text): string => $this->box('uuid', TBMFF::XmpUuid . $text), $copies))],
			'the atom of a movie' => [$packet, fn (array $copies): string => $this->movieWithUserData(implode('', array_map(fn (string $text): string => $this->box('XMP_', $text), $copies)))],
			'the packet item of a still' => [$packet, fn (array $copies): string => $this->stillOfCopies(TBMFFItem::MimeType, TBMFFItem::XmpContentType, $copies)],
			'the Exif item of a still' => [$block, fn (array $copies): string => $this->stillOfCopies(TBMFFItem::ExifType, '', $copies)],
			'the profile of a still' => [$profile, fn (array $copies): string => $this->heifWithProperties(array_map(fn (string $bytes): string => $this->colr('prof', $bytes), $copies))],
		];
		$faults = [];
		foreach (['gg', 'gb', 'bg', 'bb', 'bgb', 'bbb', 'gbg'] as $pairing) {
			foreach ($carriers as $carrier => [$make, $build]) {
				$copies = [];
				foreach (str_split($pairing) as $n => $form) {
					$copies[] = $make($form === 'g', $n);
				}
				$bmff = TBMFF::fromString($bytes = $build($copies));
				$bmff->clearPrivateData();
				$out = $bmff->toBinary();
				$again = TBMFF::fromString($out);
				if (str_contains($out, 'SECRET') || strlen($out) !== strlen($bytes) || $again->getUnreadData() !== [] || $again->clearPrivateData() !== 0) {
					$faults[] = "$carrier, $pairing";
				}
				// An Adobe box that reads is a copy of the packet wherever it stands, and is
				// cleaned where it lies: every one that reads is still there, and no other.
				if ($carrier === 'the uuid box of a movie' && substr_count($out, TBMFF::XmpUuid) !== substr_count($pairing, 'g')) {
					$faults[] = "$carrier, $pairing: the boxes that stay";
				}
				// The lazy reader comes to the same file.
				if (in_array($pairing, ['gg', 'bgb'], true)) {
					$lazy = TBMFF::fromStreamLazy(TestIOHelper::dataResource($bytes));
					$lazy->clearPrivateData();
					if ($lazy->toBinary() !== $out) {
						$faults[] = "$carrier, $pairing, read lazily";
					}
				}
			}
		}
		self::assertSame([], $faults);

		// A second Adobe box is cleaned by category like the first, and keeps its length; one
		// more than a scrub reads is a box found again, and so is one that is no packet.
		$boxes = array_map(fn (int $n): string => $this->box('uuid', TBMFF::XmpUuid . $packet(true, $n)), range(0, TBMFF::MaxFurtherCopies + 1));
		$bmff = TBMFF::fromString($bytes = $this->movie(...$boxes));
		self::assertSame(['boxes after the first of their kind' => sprintf('1 box, %d bytes: a box the format has once where it lies, found again', strlen(end($boxes)))], $bmff->getUnreadData());
		self::assertSame(TBMFF::MaxFurtherCopies + 1, $bmff->clearPrivateData(TPrivacyCategory::Author), 'the first and each copy that is read');
		$out = $bmff->toBinary();
		self::assertSame(strlen($bytes), strlen($out));
		self::assertSame(1, substr_count($out, 'SECRET'), 'the one that was not read is not cleaned by category');
		self::assertSame(1, $bmff->clearPrivateData(TPrivacyCategory::UnreadCarrier));
		self::assertStringNotContainsString('SECRET', $bmff->toBinary());
		// What a copy is cleaned to is written where it lay.  A packet that would be longer
		// than the one it replaces cannot be, and the box becomes free space.
		$bmff = TBMFF::fromString($bytes = $this->movie($boxes[0], $boxes[1]));
		$write = (fn () => $this->findFurtherCopies())->call($bmff)[0][2];
		$write('shorter');
		self::assertStringContainsString(TBMFF::XmpUuid . 'shorter   ', $bmff->toBinary());
		$write(str_repeat('longer ', 1000));
		self::assertSame(strlen($bytes), strlen($bmff->toBinary()));
		self::assertSame(1, substr_count($bmff->toBinary(), TBMFF::XmpUuid));

		// A profile after the first that is none is found beside a first that reads, and
		// goes as the property it is: the first stays the profile of the file.
		$bmff = TBMFF::fromString($this->heifWithProperties([$this->colr('prof', ICCProfileBuilder::sRgb()), $this->colr('rICC', 'SECRET-other')]));
		self::assertSame(['ICC profiles of other pictures not read' => '1 profile, 24 bytes: properties that do not parse as one'], $bmff->getUnreadData());
		self::assertSame(1, $bmff->clearPrivateData(TPrivacyCategory::UnreadCarrier));
		self::assertSame(ICCProfileBuilder::sRgb(), $bmff->getICCProfile());
		self::assertStringNotContainsString('SECRET', $bmff->toBinary());
	}

	public function testWhatOneReportFindsIsNotKeptForTheNext(): void
	{
		// A report or a scrub sorts the boxes and reads the further copies once, and keeps
		// what it found only while it runs: a box changed in place between two, which no
		// setter of the file is told of, is seen by the second.
		$xmp = new TXMP();
		$xmp->setProperty(TXMP::NS_DC, 'creator', 'SECRET');
		$bmff = TBMFF::fromString($this->movie($this->box('uuid', TBMFF::XmpUuid . $xmp->toPacketText()), $this->box('uuid', TBMFF::XmpUuid . $xmp->toPacketText())));
		self::assertSame([], $bmff->getUnreadData());
		$boxes = $bmff->getBoxes();
		end($boxes)->setPayload(TBMFF::XmpUuid . 'SECRET that is no packet');
		self::assertSame(['boxes after the first of their kind'], array_keys($bmff->getUnreadData()));
		$bmff->setBoxes([...$boxes, TBMFFFileBox::uuidBox(str_repeat("\x01", 16), 'SECRET')]);
		self::assertSame(['boxes after the first of their kind', 'uuid boxes of unknown purpose'], array_keys($bmff->getUnreadData()));
		self::assertSame(2, $bmff->clearPrivateData(TPrivacyCategory::Unread));
		self::assertSame([], $bmff->getUnreadData());
	}

	public function testAProfileIsHeldToWhatAProfileIs(): void
	{
		// A profile stayed whole through every scrub, a writer's own tag with it.  The tag
		// goes and the profile stays where it lay: nothing in the file moves.
		$private = function (string $marker, bool $alone = false): string {
			$profile = TICCProfile::parse($alone ? ICCProfileBuilder::build(['zzzz' => 'data' . "\0\0\0\0" . $marker]) : ICCProfileBuilder::sRgb());
			$profile->setTag('zzzz', 'data' . "\0\0\0\0" . $marker);
			return $profile->toBinary();
		};
		$tags = TICCProfile::parse(ICCProfileBuilder::sRgb())->getTagSignatures();
		$bytes = $this->heifWithProperties([$this->colr('prof', $private('SECRET-private'))]);
		$bmff = TBMFF::fromString($bytes);
		self::assertSame(['ICC profile data of unknown purpose' => '1 tag of no registered purpose or form (zzzz) and 0 bytes no tag holds, 22 bytes in all'], $bmff->getUnreadData());
		self::assertSame(0, $bmff->clearPrivateData(TPrivacyCategory::Location | TPrivacyCategory::UnreadCarrier));
		self::assertSame(1, $bmff->clearPrivateData(TPrivacyCategory::UnknownBlock));
		$out = $bmff->toBinary();
		self::assertSame(strlen($bytes), strlen($out));
		self::assertSame(strpos($bytes, 'item bytes'), strpos($out, 'item bytes'), 'the picture is where it was');
		self::assertStringNotContainsString('SECRET', $out);
		$again = TBMFF::fromString($out);
		self::assertSame($tags, TICCProfile::parse((string) $again->getICCProfile())->getTagSignatures());
		self::assertSame([], $again->getUnreadData());
		self::assertSame(0, $again->clearPrivateData(TPrivacyCategory::Unread));

		// The profile of another picture is held to the same: one with a tag of a writer's
		// own, and one that is nothing else, which goes as the property it is.
		$bytes = $this->heifWithProperties([
			$this->colr('prof', ICCProfileBuilder::sRgb()),
			$this->colr('rICC', $private('SECRET-second')),
			$this->fullBox('ispe', pack('NN', 6, 4)),
			$this->colr('rICC', $private('SECRET-third', true)),
		]);
		$bmff = TBMFF::fromString($bytes);
		self::assertSame(['ICC profile data of unknown purpose in the profiles of other pictures' => '2 profiles, 41 bytes: tags of no registered purpose or form, and bytes no tag holds'], $bmff->getUnreadData());
		self::assertSame(1, $bmff->clearPrivateData(TPrivacyCategory::UnknownBlock));
		$out = $bmff->toBinary();
		self::assertSame(strlen($bytes), strlen($out));
		self::assertSame(strpos($bytes, 'item bytes'), strpos($out, 'item bytes'));
		self::assertStringNotContainsString('SECRET', $out);
		$again = TBMFF::fromString($out);
		self::assertSame(ICCProfileBuilder::sRgb(), $again->getICCProfile(), 'the first is as it was');
		self::assertSame([1, 1], [substr_count($out, 'colrprof'), substr_count($out, 'colrrICC')], 'the second stays, under the type its box had, and the third is free space');
		self::assertSame([], $again->getUnreadData());
		self::assertSame(0, $again->clearPrivateData(TPrivacyCategory::Unread));

		// A few bytes no tag holds are fewer than the properties can turn into padding: a
		// still is made that much shorter, and the picture is found where it then lies.
		$laidOut = TICCProfile::parse(ICCProfileBuilder::sRgb());
		$laidOut->setTag('zzzz', 'x');
		$laidOut->removeTag('zzzz');   // changed, and so laid out as this library lays a profile out: only the four bytes go
		$loose = $laidOut->toBinary() . 'SEC!';
		$bytes = $this->heifWithProperties([$this->colr('prof', ICCProfileBuilder::sRgb()), $this->colr('rICC', pack('N', strlen($loose)) . substr($loose, 4))]);
		$bmff = TBMFF::fromString($bytes);
		self::assertSame(['ICC profile data of unknown purpose in the profiles of other pictures' => '1 profile, 6 bytes: tags of no registered purpose or form, and bytes no tag holds'], $bmff->getUnreadData());
		self::assertSame(1, $bmff->clearPrivateData(TPrivacyCategory::UnknownBlock));
		$out = $bmff->toBinary();
		self::assertSame(strlen($bytes) - 4, strlen($out));
		self::assertStringNotContainsString('SEC!', $out);
		self::assertSame(1, substr_count($out, 'colrrICC'), 'a restricted profile stays one');
		$again = TBMFF::fromString($out);
		self::assertSame('item bytes', $again->getItemData($again->getItems()[0]));
		self::assertSame([], $again->getUnreadData());

		// And a caller's profile takes the place of a restricted one under that type: only a
		// property that is new is written as an unrestricted profile.
		$bmff = TBMFF::fromString($this->heifWithProperties([$this->colr('rICC', ICCProfileBuilder::sRgb())]));
		$bmff->setICCProfile(ICCProfileBuilder::wideGamut());
		self::assertSame([0, 1], [substr_count($bmff->toBinary(), 'colrprof'), substr_count($bmff->toBinary(), 'colrrICC')]);
		self::assertSame(ICCProfileBuilder::wideGamut(), $bmff->getICCProfile());
	}

	public function testTheTextOfEveryProfileGoesByItsCategoryWhereItLies(): void
	{
		// The maker and the model a profiling tool was given went through every scrub, in
		// the profile of the picture and in those of the others.  Each goes by its
		// category, and the profile stays where it lay: nothing in the file moves.
		$named = function (string $marker, bool $alone = false): string {
			$profile = TICCProfile::parse($alone ? ICCProfileBuilder::build(['dmnd' => ICCProfileBuilder::descTag($marker)]) : ICCProfileBuilder::sRgb());
			$profile->setTag('dmnd', ICCProfileBuilder::descTag($marker));
			$profile->setTag('dmdd', ICCProfileBuilder::descTag($marker));
			return $profile->toBinary();
		};
		$bytes = $this->heifWithProperties([
			$this->colr('prof', $named('SECRET-first')),
			$this->colr('rICC', $named('SECRET-second')),
			$this->fullBox('ispe', pack('NN', 6, 4)),
			$this->colr('rICC', $named('SECRET-third', true)),
		]);
		$bmff = TBMFF::fromString($bytes);
		self::assertSame([], $bmff->getUnreadData());
		self::assertSame(0, $bmff->clearPrivateData(TPrivacyCategory::Location | TPrivacyCategory::Unread));
		self::assertSame(6, $bmff->clearPrivateData(TPrivacyCategory::CameraModel));
		$out = $bmff->toBinary();
		self::assertSame([strlen($bytes), strpos($bytes, 'item bytes')], [strlen($out), strpos($out, 'item bytes')]);
		self::assertStringNotContainsString('SECRET', $out);
		$again = TBMFF::fromString($out);
		self::assertSame(TICCProfile::parse(ICCProfileBuilder::sRgb())->getTagSignatures(), TICCProfile::parse((string) $again->getICCProfile())->getTagSignatures());
		self::assertSame([1, 1], [substr_count($out, 'colrprof'), substr_count($out, 'colrrICC')], 'the second stays, and the third, which held nothing else, is free space');
		self::assertSame([[], 0], [$again->getUnreadData(), $again->clearPrivateData(TPrivacyCategory::CameraModel)]);
	}

	public function testTheHeaderOfEveryProfileIsClearedWhereItLiesWhereAsked(): void
	{
		// The device a profile names in its header, in the profile of the picture and in
		// those of the others: reported, kept by a scrub, and cleared where the file is
		// asked to, each profile written where it lay.
		$named = static function (string $model): string {
			$profile = TICCProfile::parse(ICCProfileBuilder::sRgb());
			$profile->setModel($model);
			return $profile->toBinary();
		};
		$bytes = $this->heifWithProperties([
			$this->colr('prof', $named('SEC1')),
			$this->fullBox('ispe', pack('NN', 6, 4)),
			$this->colr('rICC', $named('SEC2')),
		]);
		$bmff = TBMFF::fromString($bytes);
		self::assertSame(['ICC profile' => ['Model' => 'SEC1'], 'ICC profile of property 2' => ['Model' => 'SEC2']], $bmff->getProfileHeaderFields(TPrivacyCategory::CameraModel));
		self::assertSame([0, $bytes], [$bmff->clearPrivateData(TPrivacyCategory::CameraModel), $bmff->toBinary()]);
		$bmff->setClearProfileHeader(true);
		self::assertSame(2, $bmff->clearPrivateData(TPrivacyCategory::CameraModel));
		$out = $bmff->toBinary();
		self::assertSame([strlen($bytes), strpos($bytes, 'item bytes'), false], [strlen($out), strpos($out, 'item bytes'), strpos($out, 'SEC')]);
		$again = TBMFF::fromString($out);
		$again->setClearProfileHeader(true);
		self::assertSame([[], 0], [$again->getProfileHeaderFields(TPrivacyCategory::CameraModel), $again->clearPrivateData(TPrivacyCategory::CameraModel)]);
	}

	public function testAKeyThatDescribesTheVideoIsKeptForTheNumberItSays(): void
	{
		// The keys that describe the video were kept by their name, whatever they held:
		// text under the name of a focal length stayed through a scrub of everything.
		$handler = $this->box('hdlr', str_repeat("\0", 8) . 'mdta' . str_repeat("\0", 13));
		$names = [
			1 => 'com.apple.quicktime.camera.focal_length.35mm_equivalent',
			2 => 'com.apple.quicktime.live-photo.auto',
			3 => 'com.apple.quicktime.live-photo.vitality-score',
			4 => 'com.apple.quicktime.full-frame-rate-playback-intent',
			5 => 'com.android.capture.fps',
			6 => 'com.apple.quicktime.live-photo.vitality-scoring-version',
		];
		$data = fn (int $type, string $value, int $locale = 0): string => $this->box('data', pack('NN', $type, $locale) . $value);
		$movie = fn (string ...$values): string => $this->ftyp('qt  ', 'qt  ')
			. $this->box('moov', $this->box('mvhd', str_repeat("\0", 100)) . $this->box('meta', $handler
				. $this->box('keys', pack('NN', 0, count($names)) . implode('', array_map(fn (string $name): string => $this->box('mdta', $name), $names)))
				. $this->box('ilst', implode('', $values))))
			. $this->box('mdat', str_repeat("\x11", 32));
		$value = fn (int $key, string $held): string => $this->box(pack('N', $key), $held);

		// A number of each form the keys are written in: all of them stay.
		$numbers = $movie($value(1, $data(22, "\x1C")), $value(2, $data(21, "\x01")), $value(3, $data(23, pack('G', 0.5))), $value(4, $data(22, pack('J', 1))), $value(5, $data(23, pack('G', 30.0))));
		$bmff = TBMFF::fromString($numbers);
		self::assertSame([], $bmff->getUnreadData());
		self::assertSame(0, $bmff->clearPrivateData());
		self::assertSame($numbers, $bmff->toBinary());

		// Anything else under those names is nobody's: text, a number of a length its type
		// does not have, one stated for a country, two boxes where one is the value, a
		// value of no box at all, and a second value beside one that is a number.
		$text = $movie(
			$value(1, $data(1, 'SECRET-text')),
			$value(2, $data(22, 'SECRET-length')),
			$value(3, $data(23, 'SECR', 0x55530000)),
			$value(4, $data(22, "\x01") . $this->box('name', 'SECRET-beside')),
			$value(5, 'SECRET-nobox......'),
			$value(6, $data(22, "\x02")),
			$value(6, $data(1, 'SECRET-second')),
		);
		$bmff = TBMFF::fromString($text);
		self::assertStringStartsWith('6 keys, ', $bmff->getUnreadData()['keyed metadata of unknown purpose']);
		self::assertSame(0, $bmff->clearPrivateData(TPrivacyCategory::All & ~TPrivacyCategory::UnknownBlock));
		self::assertSame(1, $bmff->clearPrivateData());
		$out = $bmff->toBinary();
		self::assertStringNotContainsString('SECR', $out);
		self::assertSame(strlen($text), strlen($out), 'the media after the movie box has not moved');
		self::assertSame([], TBMFF::fromString($out)->getUnreadData());
	}

	public function testTheLayersLightAndScaleOfAPictureAreHeldToTheirLengthAndAColourOfNoKnownTypeIsUnknown(): void
	{
		// The sizes of the layers of an AV1 picture, in two bytes each or, as the low bit
		// of the first byte says, in four; the light it was mastered for; the size of its
		// tiles; its scale.  A colour box of a type no standard gives is of unknown purpose.
		$properties = [
			$this->box('a1lx', "\x00" . pack('nnn', 1, 2, 3) . 'SECRET-a1lx-short'),
			$this->box('a1lx', "\x01" . pack('NNN', 1, 2, 3) . 'SECRET-a1lx-long'),
			$this->box('amve', pack('Nnn', 1, 2, 3) . 'SECRET-amve'),
			$this->fullBox('tols', pack('n', 64) . 'SECRET-tols'),
			$this->fullBox('iscl', pack('nnnn', 1, 2, 1, 2) . 'SECRET-iscl'),
			$this->colr('nclc', pack('nnn', 1, 1, 1)),
			$this->colr('zzzz', 'SECRET-colr'),
			$this->box('a1lx', ''),
		];
		$bmff = TBMFF::fromString($bytes = $this->heifWithProperties($properties));
		$report = $bmff->getUnreadData();
		self::assertSame(['item properties of unknown purpose', TBMFF::DefinedExcess], array_keys($report));
		self::assertStringStartsWith('1 property, ', $report['item properties of unknown purpose']);
		self::assertStringStartsWith('5 runs, ', $report[TBMFF::DefinedExcess]);
		self::assertSame(2, $bmff->clearPrivateData(TPrivacyCategory::UnknownBlock));
		$out = $bmff->toBinary();
		self::assertSame(strlen($bytes), strlen($out));
		self::assertStringNotContainsString('SECRET', $out);
		self::assertStringContainsString('nclc' . pack('nnn', 1, 1, 1), $out, 'the colour of a QuickTime picture is of a known type');
		self::assertStringContainsString("\x01" . pack('NNN', 1, 2, 3), $out, 'the long sizes are the property\'s own');
	}

	public function testAnItemPropertyIsHeldToTheFormItHas(): void
	{
		// A property is a box, and a box can be longer than what its type says is in it.
		// The name of an auxiliary picture ends the property that states it, unless the
		// name is one that goes on to describe the plane of a picture the file has.
		$depth = "urn:mpeg:hevc:2015:auxid:2\0";
		$properties = [
			$this->fullBox('ispe', pack('NN', 6, 4) . 'SECRET-ispe'),
			$this->box('irot', "\x01SECRET-irot"),
			$this->fullBox('pixi', "\x03\x08\x08\x08SECRET-pixi"),
			$this->colr('nclx', pack('nnn', 1, 13, 6) . "\x80SECRET-nclx"),
			$this->fullBox('auxC', $depth . 'KEEP-depth-message'),
			$this->fullBox('auxC', "urn:example:plane\0SECRET-unknown-name"),
			$this->fullBox('auxC', $depth . 'SECRET-no-item'),
			$this->fullBox('auxC', 'SECRET-name-with-no-end'),
			$this->box('hvcC', 'KEEP-configuration'),
			$this->box('altt', "\0\0\0\0SECRET-alt-text\0en\0"),
			$this->box('pasp', pack('NN', 1, 1)),
		];
		$ipma = $this->ipma(1, [[false, 1], [false, 2], [false, 3], [false, 4], [false, 5], [false, 6], [true, 9], [false, 10], [false, 11]]);
		$bytes = $this->heifWithProperties($properties, $ipma);
		$bmff = TBMFF::fromString($bytes);
		$report = $bmff->getUnreadData();
		// The names of planes that are no picture's, an item being associated with neither; and what five others hold past their form.
		self::assertSame(['item properties of unknown purpose', TBMFF::DefinedExcess], array_keys($report));
		self::assertStringStartsWith('2 properties, ', $report['item properties of unknown purpose']);
		self::assertSame('5 runs, 63 bytes: what an item property, a header or a table of a movie, or a reference to media in this file holds past its form', $report[TBMFF::DefinedExcess]);
		self::assertSame(0, $bmff->clearPrivateData(TPrivacyCategory::Location));
		self::assertSame($bytes, $bmff->toBinary());

		self::assertSame(2, $bmff->clearPrivateData(TPrivacyCategory::UnknownBlock));
		$out = $bmff->toBinary();
		self::assertSame(strlen($bytes), strlen($out), 'each property keeps its length, so nothing moves');
		self::assertSame(['SECRET-alt-text'], array_values(array_unique(preg_match_all('/SECRET-[a-z-]+/', $out, $left) ? $left[0] : [])), 'the text that stands for the picture is not of unknown purpose');
		self::assertStringContainsString($depth . 'KEEP-depth-message', $out);
		self::assertStringContainsString("urn:example:plane\0", $out, 'the name stays: it says what the plane is');
		self::assertStringContainsString('KEEP-configuration', $out);
		self::assertSame([], TBMFF::fromString($out)->getUnreadData());

		// The text that stands for the picture goes with what describes it, as a user's
		// description of it does, and keeps its place among the properties.
		self::assertSame(2, $bmff->clearPrivateData(TPrivacyCategory::Description), 'that text, and the name the item has');
		self::assertStringNotContainsString('SECRET', $bmff->toBinary());
		self::assertSame(strlen($bytes), strlen($bmff->toBinary()));
		self::assertSame(0, TBMFF::fromString($bmff->toBinary())->clearPrivateData());
	}

	public function testAPropertyOnlyAThumbnailNeededGoesWithTheThumbnail(): void
	{
		// A property of no known type that an item marks essential is kept, being what the
		// item is read by.  Judged while the thumbnail was still there, one that only the
		// thumbnail needed was kept, and the next scrub found it.
		$properties = $this->box('ipco', $this->box('ispe', str_repeat("\0", 12)) . $this->box('vndr', 'SECRET-vendor') . $this->box('kept', 'KEEP-needed'));
		$ipma = $this->fullBox('ipma', pack('N', 2) . pack('n', 1) . "\x02\x01\x83" . pack('n', 2) . "\x02\x01\x82");
		$bytes = $this->still([$this->infe(1, 'hvc1'), $this->infe(2, 'hvc1')], fn (int $at): string => $this->iloc([[1, $at, 0, 8], [2, $at, 8, 8]]), $this->reference('thmb', 2, 1), 'PICTURE!SECRET!!', $this->box('iprp', $properties . $ipma));
		$file = TBMFF::fromString($bytes);
		self::assertSame([], $file->getUnreadData(), 'the thumbnail is there, and needs it');
		self::assertSame(0, TBMFF::fromString($bytes)->clearPrivateData(TPrivacyCategory::UnknownBlock), 'and stays');
		self::assertSame(2, $file->clearPrivateData());
		$out = $file->toBinary();
		self::assertStringNotContainsString('SECRET', $out);
		self::assertStringContainsString('KEEP-needed', $out);
		self::assertSame(0, $file->clearPrivateData(), 'asked again');
		self::assertSame(0, TBMFF::fromString($out)->clearPrivateData());
		$file = TBMFF::fromStreamLazy(TestIOHelper::dataResource($bytes));
		self::assertSame([2, 0], [$file->clearPrivateData(), $file->clearPrivateData()]);
		self::assertSame($out, $this->streamed($file));

		// The same for what an item past the part ceiling needed.
		[$plain] = $this->stillPastTheCeiling(3, 40, false);
		$iprp = $this->box('iprp', $this->box('ipco', $this->box('vndr', 'SECRET-vendor')) . $this->fullBox('ipma', pack('N', 1) . pack('n', 2) . "\x01\x81"));
		$iloc = fn (int $at): string => $this->fullBox('iloc', "\x44\x40" . pack('n', 2) . $this->row(1, null, $at, [0, 3]) . $this->row(2, null, $at, ...array_fill(0, 40, [3, 4])));
		$bytes = $this->still([$this->infe(1, 'hvc1'), $this->infe(2, 'Exif')], $iloc, '', 'PIC' . 'SECR', $iprp);
		TImageFile::setMaxParts(30);
		try {
			$file = TBMFF::fromString($bytes);
			self::assertSame([TBMFF::ItemsPastCeiling], array_keys($file->getUnreadData()));
			self::assertSame(2, $file->clearPrivateData());
			self::assertSame(0, TBMFF::fromString($file->toBinary())->clearPrivateData());
		} finally {
			TImageFile::setMaxParts(null);
		}
	}

	public function testAPropertyThatIsRemovedIsNobodysAnyMore(): void
	{
		// The text that stands for a picture became free space that its picture was still
		// associated with, and a profile written into that space was then that picture's too.
		$iprp = $this->box('iprp', $this->box('ipco', $this->box('ispe', str_repeat("\0", 12)) . $this->fullBox('altt', "SECRET-text-that-stands-for-it\0en\0") . $this->box('udes', 'SECRET-description-of-the-picture'))
			. $this->fullBox('ipma', pack('N', 2) . pack('n', 1) . "\x01\x01" . pack('n', 2) . "\x03\x01\x02\x03"));
		$still = fn (string $iprp): string => $this->still([$this->infe(1, 'hvc1'), $this->infe(2, 'hvc1')], fn (int $at): string => $this->iloc([[1, $at, 0, 8], [2, $at, 8, 8]]), '', 'PICTURE!PICTURE2', $iprp);
		$bytes = $still($iprp);
		$associated = static function (string $bytes): array {
			$table = substr((string) TBMFF::fromString($bytes)->getBox('meta')->getChild('iprp')->getChild('ipma')->getPayload(), 8);
			$found = [];
			for ($at = 0; $at < strlen($table); $at += 3 + ord($table[$at + 2])) {
				$found[unpack('n', $table, $at)[1]] = array_values(unpack('C*', substr($table, $at + 3, ord($table[$at + 2]))));
			}
			return $found;
		};
		self::assertSame([1 => [1], 2 => [1, 2, 3]], $associated($bytes));
		$file = TBMFF::fromString($bytes);
		self::assertSame(2, $file->clearPrivateData(TPrivacyCategory::Description));
		self::assertSame(strlen($bytes), strlen($file->toBinary()));
		self::assertSame([1 => [1], 2 => [1]], $associated($file->toBinary()));
		$file->setICCProfile('0123456789');
		self::assertSame([1 => [1, 3], 2 => [1]], $associated($file->toBinary()));

		// So is one of no known type.
		$file = TBMFF::fromString($still(str_replace(['altt', 'udes'], ['vnd1', 'vnd2'], $iprp)));
		self::assertSame(1, $file->clearPrivateData(TPrivacyCategory::UnknownBlock));
		self::assertSame([1 => [1], 2 => [1]], $associated($file->toBinary()));

		// Free space an item other than the primary one is still associated with, as an
		// earlier scrub left it, is not what a profile is written into.
		$file = TBMFF::fromString($still(str_replace(['altt', 'udes', 'SECRET'], ['ispe', 'free', "\0\0\0\0\0\0"], $iprp)));
		$file->setICCProfile('0123456789');
		self::assertSame([1 => [1, 4], 2 => [1, 2, 3]], $associated($file->toBinary()));
		self::assertSame('0123456789', TBMFF::fromString($file->toBinary())->getICCProfile());

		// The primary item's own is, and is not named a second time.
		$own = strtr($iprp, ["\x01\x01" . pack('n', 2) => "\x03\x01\x02\x03" . pack('n', 2), "\x03\x01\x02\x03" => "\x01\x01"]);
		$file = TBMFF::fromString($still(str_replace(['altt', 'udes', 'SECRET'], ['ispe', 'free', "\0\0\0\0\0\0"], $own)));
		$file->setICCProfile('0123456789');
		self::assertSame([1 => [1, 2, 3], 2 => [1]], $associated($file->toBinary()));
		self::assertSame('0123456789', TBMFF::fromString($file->toBinary())->getICCProfile());
	}

	/** A movie of one track: its handler, the entries of its data references and the descriptions of its samples. */
	private function movieOfATrack(string $handler, string $references, string $descriptions, string $version = "\0"): string
	{
		$track = $this->box('trak', $this->box('tkhd', str_repeat("\0", 84)) . $this->box(
			'mdia',
			$this->box('hdlr', str_repeat("\0", 8) . $handler . str_repeat("\0", 13))
			. $this->box('minf', $this->box('dinf', $this->box('dref', pack('NN', 0, 1) . $references))
				. $this->box('stbl', $this->box('stsd', $version . "\0\0\0" . pack('N', 1) . $descriptions)))
		));
		return $this->ftyp('isom', 'isom', 'mp41') . $this->box('moov', $this->box('mvhd', str_repeat("\0", 100)) . $track) . $this->box('mdat', str_repeat("\x11", 32));
	}

	public function testAReferenceToMediaInThisFileHoldsNothingAndOneToAnotherFileIsTheCallersToRemove(): void
	{
		// An entry that says the media is in this file is defined to hold nothing more, and
		// held a path all the same.  One that says the media is in another file says where:
		// that is what plays the track, and is kept unless the caller asks.
		$here = $this->box('url ', "\0\0\0\1" . 'SECRET-here') . $this->box('alis', "\0\0\0\1") . $this->box('urn ', "\0\0\0\1\0\0\0\0") . 'SECRET';
		$picture = $this->box('mp4v', str_repeat("\0", 78));
		$bytes = $this->movieOfATrack('vide', $here, $picture);
		$bmff = TBMFF::fromString($bytes);
		self::assertSame([TBMFF::DefinedExcess => '2 runs, 17 bytes: what an item property, a header or a table of a movie, or a reference to media in this file holds past its form'], $bmff->getUnreadData());
		self::assertSame(0, $bmff->getDataReferenceLength());
		self::assertSame(1, $bmff->clearPrivateData());
		$out = $bmff->toBinary();
		self::assertSame(strlen($bytes), strlen($out));
		self::assertStringNotContainsString('SECRET', $out);
		self::assertStringContainsString("url \0\0\0\1" . str_repeat("\0", 11) . pack('N', 12) . 'alis', $out, 'each entry keeps its flags and its length');
		self::assertSame([], TBMFF::fromString($out)->getUnreadData());

		$elsewhere = $this->box('url ', "\0\0\0\0" . "file:///Users/SECRET-name/movie.mp4\0") . $this->box('alis', "\0\0\0\0" . 'SECRET-alias-record');
		$bytes = $this->movieOfATrack('vide', $elsewhere, $picture);
		$bmff = TBMFF::fromString($bytes);
		self::assertFalse($bmff->getRemoveDataReferences());
		self::assertSame([], $bmff->getUnreadData(), 'kept, and so not listed');
		self::assertSame(55, $bmff->getDataReferenceLength(), 'and said to be there');
		self::assertSame(0, $bmff->clearPrivateData());
		self::assertSame($bytes, $bmff->toBinary());

		$bmff->setRemoveDataReferences(true);
		self::assertTrue($bmff->getRemoveDataReferences());
		self::assertSame([TBMFF::DataReferences => '2 references, 55 bytes: where a track says its media lies outside this file'], $bmff->getUnreadData());
		self::assertSame(0, $bmff->clearPrivateData(TPrivacyCategory::All & ~TPrivacyCategory::UnknownBlock));
		self::assertSame(1, $bmff->clearPrivateData());
		$out = $bmff->toBinary();
		self::assertSame(strlen($bytes), strlen($out));
		self::assertStringNotContainsString('SECRET', $out);
		self::assertSame(0, TBMFF::fromString($out)->getDataReferenceLength());
	}

	public function testTheDescriptionOfATracksSamplesHoldsTheBoxesACodecHasThere(): void
	{
		// After its own fields the description of a track's samples is boxes, and a writer
		// can put one of any type among them.  A box no codec has there becomes free space
		// of its length, and nothing after it moves.
		$fields = str_repeat("\0", 78);
		$known = $this->box('avcC', 'KEEP-configuration') . $this->box('pasp', pack('NN', 1, 1));
		$picture = $this->box('avc1', $fields . $known . $this->box('SECe', 'SECRET-vendor') . $this->box('free', 'SECRET-padding') . $this->box('skip', "\0\0") . 'SEC')
			. $this->box('avc1', $fields . $this->box('uuid', str_repeat("\x77", 16) . 'SECRET-uuid') . "\0\0\0\0")
			. $this->box('avc1', $fields . $known . pack('N', 999) . 'KEEP-not-boxes')   // boxes that do not end where it does
			. $this->box('avc1', substr($fields, 0, 20));
		$bytes = $this->movieOfATrack('vide', $this->box('url ', "\0\0\0\1"), $picture);
		$bmff = TBMFF::fromString($bytes);
		self::assertSame([TBMFF::SampleEntryStrangers => "4 boxes, 73 bytes: not a box this library knows in the description of a track's samples, or bytes there that are no box"], $bmff->getUnreadData());
		self::assertSame(1, $bmff->clearPrivateData(TPrivacyCategory::UnknownBlock));
		$out = $bmff->toBinary();
		self::assertSame(strlen($bytes), strlen($out));
		self::assertStringNotContainsString('SECRET', $out);
		self::assertStringContainsString($known . pack('N', 21) . 'free' . str_repeat("\0", 13) . pack('N', 22) . 'free' . str_repeat("\0", 14) . $this->box('skip', "\0\0") . "\0\0\0", $out);
		self::assertStringContainsString('KEEP-not-boxes', $out, 'a description that is not what it was taken for is left as it is');
		self::assertSame([], TBMFF::fromString($out)->getUnreadData());

		// Sound, in the form of the format and in the two longer ones QuickTime writes.
		$sound = fn (int $version, int $length): string => $this->box('mp4a', str_repeat("\0", 8) . pack('n', $version) . str_repeat("\0", $length - 10) . $this->box('esds', 'KEEP-esds') . $this->box('SECe', 'SECRET-sound'));
		$faults = [];
		foreach ([[0, 28, "\0"], [1, 44, "\0"], [2, 64, "\0"], [1, 28, "\1"]] as [$version, $length, $ofBox]) {
			$bytes = $this->movieOfATrack('soun', $this->box('url ', "\0\0\0\1"), $sound($version, $length), $ofBox);
			$bmff = TBMFF::fromString($bytes);
			$bmff->clearPrivateData();
			$out = $bmff->toBinary();
			if (str_contains($out, 'SECRET') || !str_contains($out, $this->box('esds', 'KEEP-esds') . pack('N', 20) . 'free') || strlen($out) !== strlen($bytes)) {
				$faults[] = "version $version of length $length";
			}
		}
		self::assertSame([], $faults);

		// A default scrub does not cost a track the configuration it is decoded by: a box a
		// coding has there stays, in a picture track and in a sound track.
		$kept = ['vide' => $this->box('avc1', $fields . $this->box('mvcC', 'KEEP-views') . $this->box('uncC', 'KEEP-raw') . $this->box('strf', 'KEEP-format')),
			'soun' => $this->box('mp4a', str_repeat("\0", 28) . $this->box('mhaC', 'KEEP-mpegh') . $this->box('wfex', 'KEEP-wave') . $this->box('glbl', 'KEEP-global'))];
		foreach ($kept as $handler => $description) {
			$bytes = $this->movieOfATrack($handler, $this->box('url ', "\0\0\0\1"), $description);
			$bmff = TBMFF::fromString($bytes);
			self::assertSame([], $bmff->getUnreadData(), $handler);
			self::assertSame(0, $bmff->clearPrivateData(), $handler);
			self::assertSame($bytes, $bmff->toBinary(), $handler);
		}

		// The pictures of an image sequence and an auxiliary plane describe their samples
		// as a video does, the name of the encoder included.  A timecode has no box a
		// reader needs after its own fields: the one QuickTime defines there names the tape.
		$named = substr($fields, 0, 42) . str_pad("\x0CSECRET-coder", 32, "\0") . substr($fields, 74);
		$others = [
			'pict' => $this->box('hvc1', $named . $this->box('hvcC', 'KEEP-configuration') . $this->box('SECe', 'SECRET-vendor')),
			'auxv' => $this->box('hvc1', $named . $this->box('hvcC', 'KEEP-configuration') . $this->box('auxi', 'KEEP-plane') . $this->box('uuid', str_repeat("\x77", 16) . 'SECRET-uuid')),
			'tmcd' => $this->box('tmcd', str_repeat("\0", 26) . $this->box('name', pack('nn', 11, 0) . 'SECRET-reel') . $this->box('free', "\0\0")),
		];
		$faults = [];
		foreach ($others as $handler => $description) {
			$bytes = $this->movieOfATrack($handler, $this->box('url ', "\0\0\0\1"), $description);
			$bmff = TBMFF::fromString($bytes);
			$report = array_keys($bmff->getUnreadData());
			$removed = [$bmff->clearPrivateData(TPrivacyCategory::Software), $bmff->clearPrivateData()];
			$out = $bmff->toBinary();
			if ($report !== [TBMFF::SampleEntryStrangers] || $removed !== [$handler === 'tmcd' ? 0 : 1, 1] || str_contains($out, 'SECRET') || strlen($out) !== strlen($bytes)
				|| substr_count($out, 'KEEP') !== substr_count($bytes, 'KEEP') || TBMFF::fromString($out)->getUnreadData() !== []) {
				$faults[] = $handler;
			}
		}
		self::assertSame([], $faults);

		// A track of any other kind describes its samples in a form of its own, which is
		// not gone into: the track goes whole, by what it is.
		$text = $this->movieOfATrack('text', $this->box('url ', "\0\0\0\1"), $this->box('tx3g', $fields . $this->box('SECe', 'SECRET-with-the-track')));
		$bmff = TBMFF::fromString($text);
		self::assertSame([], $bmff->getUnreadData());
		self::assertSame(1, $bmff->clearPrivateData(TPrivacyCategory::Description));
		self::assertStringNotContainsString('SECRET', $bmff->toBinary());
	}

	public function testThePaletteOfAPictureStaysInItsDescription(): void
	{
		// QuickTime lays the colors of an 8-bit picture out ahead of the boxes, where the
		// number of its color table is zero.  Read as boxes, they were of unknown purpose,
		// and the picture was shown in black.
		$fields = fn (int $table): string => str_repeat("\0", 74) . pack('nn', 8, $table);
		$palette = fn (int $flags, int $colors): string => pack('Nnn', 0, $flags, $colors - 1) . substr(str_repeat("\0\0\xAA\xBB\0\x10VN", $colors), 0, 8 * $colors);
		$known = $this->box('pasp', pack('NN', 1, 1));
		$vendor = $this->box('SECe', 'SECRET-vendor');
		$kept = ['', $known, $palette(0, 256), $palette(0x8000, 2) . $known];
		foreach ($kept as $i => $held) {
			$bytes = $this->movieOfATrack('vide', $this->box('url ', "\0\0\0\1"), $this->box('rle ', $fields(0) . $held));
			$file = TBMFF::fromString($bytes);
			self::assertSame([], $file->getUnreadData(), "case $i");
			self::assertSame(0, $file->clearPrivateData(), "case $i");
			self::assertSame($bytes, $file->toBinary(), "case $i");
		}
		// What follows the palette is judged like what follows any other; and with a table
		// of another number, with flags that are none, or longer than there is room for, it
		// is no palette.
		$bytes = $this->movieOfATrack('vide', $this->box('url ', "\0\0\0\1"), $this->box('rle ', $fields(0) . $palette(0, 4) . $vendor));
		$file = TBMFF::fromString($bytes);
		self::assertSame(1, $file->clearPrivateData());
		self::assertStringContainsString($palette(0, 4), $file->toBinary());
		self::assertStringNotContainsString('SECRET', $file->toBinary());
		foreach ([$fields(0xFFFF) . $vendor, $fields(0) . $vendor, $fields(0) . $this->box("\0\0\0\xFF", 'SECRET')] as $i => $description) {
			$file = TBMFF::fromString($this->movieOfATrack('vide', $this->box('url ', "\0\0\0\1"), $this->box('rle ', $description)));
			self::assertSame(1, $file->clearPrivateData(), "case $i");
			self::assertStringNotContainsString('SECRET', $file->toBinary(), "case $i");
		}
	}

	public function testAListSetterRefusesWhatItCannotWrite(): void
	{
		// A list was taken as it came: a value that is no box stopped the next write with
		// an Error, and boxes without the box every file begins with were written as a
		// file nothing would open.
		$bmff = TBMFF::fromString($bytes = $this->heif());
		$refused = [
			'a value that is no box' => fn () => $bmff->setBoxes(['x']),
			'no boxes at all' => fn () => $bmff->setBoxes([]),
			'boxes without the ftyp box' => fn () => $bmff->setBoxes(array_slice($bmff->getBoxes(), 1)),
			'a ftyp box that names no brand' => fn () => $bmff->setBoxes([new TBMFFFileBox('ftyp', 'heic')]),
			'a value that is no box, after the ftyp box' => fn () => $bmff->setBoxes([$bmff->getBoxes()[0], null]),
			'a child that is no box' => fn () => $bmff->getBoxes()[1]->setChildren([1]),
			'a box made of a child that is no box' => fn () => new TBMFFFileBox('moov', '', ['x']),
		];
		$faults = [];
		foreach ($refused as $what => $set) {
			try {
				$set();
				$faults[] = "$what: taken";
			} catch (TInvalidDataTypeException | TInvalidDataValueException) {
				if ($bmff->toBinary() !== $bytes) {
					$faults[] = "$what: the file was changed";
				}
			}
		}
		self::assertSame([], $faults);
		$bmff->setBoxes($bmff->getBoxes());
		self::assertSame($bytes, $bmff->toBinary());
	}

	/**
	 * A still built from its tables.
	 * @param string[] $entries The entries of `iinf`.
	 * @param callable $iloc Gives the `iloc` box, told where the media data begins; or nothing.
	 * @param string $references The boxes of `iref`.
	 * @param string $media The bytes of the media data box.
	 * @param string ...$more More boxes of `meta`.
	 */
	private function still(array $entries, callable $iloc, string $references, string $media, string ...$more): string
	{
		$ftyp = $this->ftyp();
		$build = fn (int $at): string => $this->meta(
			$this->iinf(...$entries),
			$iloc($at),
			$this->fullBox('pitm', pack('n', 1)),
			$this->fullBox('iref', $references),
			...$more,
		);
		return $ftyp . $build(strlen($ftyp) + strlen($build(0)) + 8) . $this->box('mdat', $media);
	}

	/** One item reference: its type, the item it is from and the items it names. */
	private function reference(string $type, int $from, int ...$to): string
	{
		return $this->box($type, pack('n', $from) . pack('n', count($to)) . implode('', array_map(static fn (int $id): string => pack('n', $id), $to)));
	}

	/** A row of a version 0 or 1 `iloc` with four-byte fields: an item, where it lies, and its extents as [offset, length]. */
	private function row(int $id, ?int $construction, int $base, array ...$extents): string
	{
		return pack('n', $id) . ($construction === null ? '' : pack('n', $construction)) . pack('n', 0) . pack('N', $base) . pack('n', count($extents))
			. implode('', array_map(static fn (array $extent): string => pack('NN', ...$extent), $extents));
	}

	public function testAThumbnailGoesWithWhatIsOnlyItsOwn(): void
	{
		// A thumbnail is a small copy of the picture, and may show what a crop or a
		// redaction took out of it.  What refers to it and to nothing else is part of it.
		$parts = [1 => 'PICTURE-BYTES!', 2 => 'ALPHA-OF-PICTURE', 3 => 'SECRET-thumbnail', 4 => 'SECRET-thumbalpha'];
		$iloc = function (int $at) use ($parts): string {
			$rows = [];
			foreach ($parts as $id => $bytes) {
				$rows[] = [$id, $at, 0, strlen($bytes)];
				$at += strlen($bytes);
			}
			return $this->iloc($rows);
		};
		$references = $this->reference('auxl', 2, 1, 3)   // the alpha plane of the picture, and of its thumbnail
			. $this->reference('thmb', 3, 1)
			. $this->reference('auxl', 4, 3)              // the alpha plane of the thumbnail alone
			. $this->reference('cdsc', 1, 3)              // the picture, said to describe its own thumbnail
			. $this->reference('cdsc', 6);                // a reference that names nothing
		$ipma = $this->box('ipma', "\0\0\0\0" . pack('N', 2) . pack('n', 1) . "\x01\x01" . pack('n', 3) . "\x01\x01");
		$bytes = $this->still(
			array_map(fn (int $id): string => $this->infe($id, 'hvc1'), array_keys($parts)),
			$iloc,
			$references,
			implode('', $parts),
			$this->box('iprp', $this->box('ipco', $this->fullBox('ispe', pack('NN', 6, 4))) . $ipma),
		);

		$file = TBMFF::fromString($bytes);
		self::assertSame([], $file->getUnreadData());
		self::assertSame(0, $file->clearPrivateData(TPrivacyCategory::All & ~TPrivacyCategory::Thumbnail));
		self::assertStringContainsString('SECRET-thumbnail', $file->toBinary());
		self::assertSame(2, $file->clearPrivateData(TPrivacyCategory::Thumbnail));
		$out = $file->toBinary();
		self::assertSame(strlen($bytes), strlen($out), 'nothing in the file has moved');
		self::assertSame(strpos($bytes, 'PICTURE-BYTES!'), strpos($out, 'PICTURE-BYTES!'));
		self::assertStringContainsString('ALPHA-OF-PICTURE', $out);
		self::assertStringNotContainsString('SECRET', $out);

		$round = TBMFF::fromString($out);
		self::assertSame([1, 2], array_map(static fn (TBMFFItem $item): int => $item->getId(), $round->getItems()));
		self::assertSame('PICTURE-BYTES!', $round->getItemData($round->getItemById(1)));
		self::assertSame('ALPHA-OF-PICTURE', $round->getItemData($round->getItemById(2)));
		$meta = $round->getBox('meta');
		$left = array_map(static fn ($box): string => $box->getType() . ':' . bin2hex($box->getPayload()), $meta->getChild('iref')->getChildren());
		self::assertSame(['auxl:' . bin2hex(pack('nnn', 2, 1, 1)), 'cdsc:' . bin2hex(pack('nn', 6, 0))], $left, 'no reference leads to an item that is gone');
		self::assertSame(bin2hex("\0\0\0\0" . pack('N', 1) . pack('n', 1) . "\x01\x01"), bin2hex($meta->getChild('iprp')->getChild('ipma')->getPayload()));
		$children = $meta->getChildren();
		self::assertSame('free', end($children)->getType(), 'the box keeps its length by free space of its own');
		self::assertSame(0, $round->clearPrivateData(TPrivacyCategory::Thumbnail));
		self::assertSame([], $round->getUnreadData());
	}

	public function testAPictureIsNotTakenOutForBeingAThumbnailAsWell(): void
	{
		// A tile of the picture that the file also names as its thumbnail is the picture: a
		// grid without it does not decode.  What the tile is made of stays with it, and so
		// does what describes it; another thumbnail goes with its own.
		$parts = [1 => 'GRID!', 2 => 'TILE-ONE', 3 => 'TILE-TWO', 4 => 'ALPHA-OF-ONE', 5 => 'BASE-OF-ONE', 6 => 'SECRET-thumbnail', 7 => 'SECRET-its-alpha'];
		$iloc = function (int $at) use ($parts): string {
			$rows = [];
			foreach ($parts as $id => $bytes) {
				$rows[] = [$id, $at, 0, strlen($bytes)];
				$at += strlen($bytes);
			}
			return $this->iloc($rows);
		};
		$references = $this->reference('dimg', 1, 2, 3) . $this->reference('thmb', 2, 1) . $this->reference('base', 2, 5)
			. $this->reference('thmb', 5, 1) . $this->reference('auxl', 4, 2) . $this->reference('thmb', 6, 1) . $this->reference('auxl', 7, 6)
			. $this->reference('dimg', 6, 6);   // what goes needs nothing
		$entries = array_map(fn (int $id): string => $this->infe($id, $id === 1 ? 'grid' : 'hvc1'), array_keys($parts));
		$bytes = $this->still($entries, $iloc, $references, implode('', $parts));
		$file = TBMFF::fromString($bytes);
		self::assertSame(2, $file->clearPrivateData(TPrivacyCategory::Thumbnail));
		$round = TBMFF::fromString($file->toBinary());
		self::assertSame([1, 2, 3, 4, 5], array_map(static fn (TBMFFItem $item): int => $item->getId(), $round->getItems()));
		foreach ($round->getItems() as $item) {
			self::assertSame($parts[$item->getId()], $round->getItemData($item));
		}
		self::assertStringNotContainsString('SECRET', $file->toBinary());
		self::assertSame(0, $round->clearPrivateData(TPrivacyCategory::Thumbnail));
	}

	public function testAThumbnailIsTakenOutWhereverTheItemsWereRead(): void
	{
		// A row of an id no entry describes names nothing, and the reader neither reads nor
		// counts it: counted here, a row of four hundred extents refused the scrub at every
		// ceiling that leaves no room for them, though every item was read.  A second row of
		// the thumbnail's own id still goes with it.
		$media = 'PICTURE!' . 'SECRET-thumbnail' . 'SECRET-second';
		$iloc = fn (int $at): string => $this->fullBox('iloc', "\x44\x40" . pack('n', 4)
			. $this->row(1, null, $at, [0, 4], [4, 4])
			. $this->row(2, null, $at, [8, 16])
			. $this->row(9, null, $at, ...array_fill(0, 400, [8, 1]))
			. $this->row(2, null, $at, [24, 13]));
		$bytes = $this->still([$this->infe(1, 'hvc1'), $this->infe(2, 'hvc1')], $iloc, $this->reference('thmb', 2, 1), $media);
		$taken = 0;
		try {
			for ($parts = 1; $parts < 60; $parts++) {
				TImageFile::setMaxParts($parts);
				try {
					$file = TBMFF::fromString($bytes);
				} catch (TIOException $e) {
					continue;
				}
				if ($file->getItemById(1)?->getLength() > 0 && $file->getItemById(2)?->getLength() > 0) {
					self::assertSame(1, $file->clearPrivateData(TPrivacyCategory::Thumbnail), "ceiling $parts");
					$out = $file->toBinary();
					self::assertStringContainsString('PICTURE!', $out, "ceiling $parts");
					self::assertStringNotContainsString('SECRET', $out, "ceiling $parts");
					$taken++;
				}
			}
		} finally {
			TImageFile::setMaxParts(null);
		}
		self::assertGreaterThan(0, $taken);
	}

	public function testThumbnailsAreRemovedFromTablesOfEitherWidth(): void
	{
		$ftyp = $this->ftyp();
		$row = static fn (int $id, int $base, int $length): string => pack('N', $id) . pack('n', 0) . pack('n', 0) . pack('N', $base) . pack('n', 1) . pack('N', 0) . pack('N', $length);
		$associations = "\x01\0\0\x01" . pack('N', 2) . pack('N', 1) . "\x01" . pack('n', 0x8001) . pack('N', 70000) . "\x01" . pack('n', 1);
		$build = fn (int $at): string => $this->meta(
			$this->fullBox('iinf', pack('N', 2) . $this->infe(1, 'hvc1', '', '', 3) . $this->infe(70000, 'hvc1', '', '', 3), 1),
			$this->fullBox('iloc', chr(0x44) . chr(0x40) . pack('N', 2) . $row(1, $at, 14) . $row(70000, $at + 14, 16), 2),
			$this->fullBox('pitm', pack('N', 1), 1),
			$this->fullBox('iref', $this->box('thmb', pack('N', 70000) . pack('n', 1) . pack('N', 1)), 1),
			$this->box('iprp', $this->box('ipco', $this->fullBox('ispe', pack('NN', 6, 4))) . $this->box('ipma', $associations)),
		);
		$bytes = $ftyp . $build(strlen($ftyp) + strlen($build(0)) + 8) . $this->box('mdat', 'PICTURE-BYTES!' . 'SECRET-thumbnail');

		$file = TBMFF::fromString($bytes);
		self::assertSame(1, $file->clearPrivateData(TPrivacyCategory::Thumbnail));
		$out = $file->toBinary();
		self::assertSame(strlen($bytes), strlen($out));
		self::assertStringNotContainsString('SECRET', $out);
		$round = TBMFF::fromString($out);
		self::assertSame([1], array_map(static fn (TBMFFItem $item): int => $item->getId(), $round->getItems()));
		self::assertSame('PICTURE-BYTES!', $round->getItemData($round->getItemById(1)));
		$meta = $round->getBox('meta');
		self::assertSame([], $meta->getChild('iref')->getChildren());
		self::assertSame(bin2hex("\x01\0\0\x01" . pack('N', 1) . pack('N', 1) . "\x01" . pack('n', 0x8001)), bin2hex($meta->getChild('iprp')->getChild('ipma')->getPayload()));
	}

	public function testAThumbnailTakesNoBytesAnItemThatStaysIsStoredIn(): void
	{
		$picture = 'PICTURE-BYTES!';
		$entries = [$this->infe(1, 'hvc1'), $this->infe(2, 'hvc1')];
		$thumbnail = $this->reference('thmb', 2, 1);
		$cases = [
			'the same bytes as the picture' => [$picture, fn (int $at): string => $this->row(2, null, $at, [0, 14]), $picture],
			'bytes that run on from the picture' => [$picture . 'SECRET-thumbnail', fn (int $at): string => $this->row(2, null, $at, [8, 22]), $picture . str_repeat("\0", 16)],
			'two extents' => ['SECRET-one' . $picture . 'SECRET-two', fn (int $at): string => $this->row(2, null, $at, [0, 10], [24, 10]), str_repeat("\0", 10) . $picture . str_repeat("\0", 10)],
		];
		foreach ($cases as $case => [$media, $second, $left]) {
			$at = (int) strpos($media, $picture);
			$iloc = fn (int $base): string => $this->fullBox('iloc', chr(0x44) . chr(0x40) . pack('n', 2) . $this->row(1, null, $base, [$at, 14]) . $second($base));
			// The picture has a property and the thumbnail none: a table that lists no
			// thumbnail is left as it is.
			$properties = $this->box('iprp', $this->box('ipco', $this->fullBox('ispe', pack('NN', 6, 4))) . $this->ipma(1, [[false, 1]]));
			$bytes = $this->still($entries, $iloc, $thumbnail, $media, $properties);
			$file = TBMFF::fromString($bytes);
			self::assertSame(1, $file->clearPrivateData(TPrivacyCategory::Thumbnail), $case);
			$out = $file->toBinary();
			self::assertSame(strlen($bytes), strlen($out), $case);
			self::assertSame($left, substr($out, -strlen($media)), $case);
			self::assertStringContainsString($properties, $out, $case);
			$round = TBMFF::fromString($out);
			self::assertCount(1, $round->getItems(), $case);
			self::assertSame($picture, $round->getItemData($round->getItemById(1)), $case);
			self::assertSame([], $round->getUnreadData(), $case);
		}
	}

	public function testAThumbnailInTheItemDataBoxOrInNoPlaceAtAll(): void
	{
		// Bytes in the item data box are zeroed there; an item that says it is made of
		// another's bytes, or lies in a box the file does not have, has none of its own.
		$entries = [
			$this->infe(1, 'hvc1'), $this->infe(2, 'hvc1'),
			$this->box('skip', 'xx'),                              // no entry at all
			$this->fullBox('infe', "\0\0", 1),                     // an entry too short to describe an item
		];
		$thumbnail = $this->box('thmb', pack('n', 2) . pack('n', 5) . pack('n', 1));   // five items said, one named
		$cases = [
			'in the item data box' => [1, $this->box('idat', 'SECRET-thumbnail'), true],
			'in an item data box the file has none of' => [1, '', false],
			'made of the bytes of another item' => [2, $this->box('idat', 'KEPT-BY-ANOTHER!'), false],
		];
		foreach ($cases as $case => [$construction, $idat, $zeroed]) {
			$iloc = fn (int $at): string => $this->fullBox('iloc', chr(0x44) . chr(0x40) . pack('n', 2)
				. $this->row(1, 0, $at, [0, 14]) . $this->row(2, $construction, 0, [0, 16]), 1);
			$bytes = $this->still($entries, $iloc, $thumbnail, 'PICTURE-BYTES!', ...array_filter([$idat]));
			$file = TBMFF::fromString($bytes);
			self::assertSame(1, $file->clearPrivateData(TPrivacyCategory::Thumbnail), $case);
			$out = $file->toBinary();
			self::assertSame(strlen($bytes), strlen($out), $case);
			self::assertStringNotContainsString('SECRET', $out, $case);
			self::assertSame($zeroed ? str_repeat("\0", 16) : substr($idat, 8), (string) TBMFF::fromString($out)->getBox('meta')->getChild('idat')?->getPayload(), $case);
			$round = TBMFF::fromString($out);
			self::assertCount(1, $round->getItems(), $case);
			self::assertSame('PICTURE-BYTES!', $round->getItemData($round->getItemById(1)), $case);
			self::assertStringContainsString('skip', $out, $case);
		}

		// With no location table there are no bytes to look for, and the items still go.
		$bytes = $this->still([$this->infe(1, 'hvc1'), $this->infe(2, 'hvc1')], static fn (int $at): string => '', $this->reference('thmb', 2, 1), 'PICTURE-BYTES!');
		$file = TBMFF::fromString($bytes);
		self::assertSame(1, $file->clearPrivateData(TPrivacyCategory::Thumbnail));
		self::assertCount(1, TBMFF::fromString($file->toBinary())->getItems());
		self::assertSame(strlen($bytes), strlen($file->toBinary()));
	}

	public function testAThumbnailThatCannotBeTakenOutOfTheFileIsRefused(): void
	{
		$entries = [$this->infe(1, 'hvc1'), $this->infe(2, 'hvc1')];
		$thumbnail = $this->reference('thmb', 2, 1);
		$tables = [
			'a table cut short' => fn (int $at): string => $this->fullBox('iloc', chr(0x44) . chr(0x40) . pack('n', 2) . $this->row(1, null, $at, [0, 14]) . substr($this->row(2, null, $at, [14, 16]), 0, 12)),
			'bytes that lie in no media data box' => fn (int $at): string => $this->fullBox('iloc', chr(0x44) . chr(0x40) . pack('n', 2) . $this->row(1, null, $at, [0, 14]) . $this->row(2, null, 0, [0, 8])),
		];
		foreach ($tables as $case => $iloc) {
			$bytes = $this->still($entries, $iloc, $thumbnail, 'PICTURE-BYTES!' . 'SECRET-thumbnail');
			$file = TBMFF::fromString($bytes);
			try {
				$file->clearPrivateData(TPrivacyCategory::Thumbnail);
				self::fail($case . ': a removal the file would not show was reported');
			} catch (TIOException $e) {
				self::assertStringContainsString('cannot be taken out of the file', $e->getMessage(), $case);
			}
			self::assertSame($bytes, $file->toBinary(), $case . ': nothing was changed');
		}
	}

	public function testMediaDataNoItemNamesIsReportedAndZeroed(): void
	{
		// In a still the location table is every reference there is to the media data:
		// what it does not name is no part of any picture -- what an editor left behind
		// when it gave an item new bytes elsewhere, or anything put there.
		$media = 'PICT' . 'SECRET-leftbehind' . 'URE!' . "\0\0\0\0" . 'ALPHA';
		$entries = [$this->infe(1, 'hvc1'), $this->infe(2, 'hvc1'), $this->infe(3, 'hvc1'), $this->infe(4, TBMFFItem::ExifType)];
		$iloc = fn (int $at): string => $this->fullBox('iloc', chr(0x44) . chr(0x40) . pack('n', 4)
			. $this->row(1, 0, $at, [0, 4], [21, 4])      // the picture, in two extents
			. $this->row(2, 0, $at, [29, 5])
			. $this->row(3, 1, 0, [0, 4])                 // in the item data box: no place in the file
			. $this->row(4, 0, $at, [4, 0]), 1);          // an item that holds nothing
		$still = $this->still($entries, $iloc, '', $media);
		$bytes = $still . $this->box('mdat', 'SECRET-secondbox');

		$what = 'bytes of a media data box, of the item data box or of another box an item is stored in, that no item is stored in';
		$file = TBMFF::fromString($bytes);
		self::assertSame(['media data no item names' => "2 runs, 33 bytes: $what"], $file->getUnreadData());
		self::assertSame([], $file->getUnreadData(TPrivacyCategory::UnreadCarrier | TPrivacyCategory::TrailingData));
		self::assertSame(0, $file->clearPrivateData(TPrivacyCategory::All & ~TPrivacyCategory::UnknownBlock));
		self::assertSame($bytes, $file->toBinary());
		self::assertGreaterThan(0, $file->clearPrivateData(TPrivacyCategory::UnknownBlock));
		$out = $file->toBinary();
		self::assertSame(strlen($bytes), strlen($out), 'nothing in the file has moved');
		self::assertStringNotContainsString('SECRET', $out);
		foreach (['PICT', 'URE!', 'ALPHA'] as $kept) {
			self::assertSame(strpos($bytes, $kept), strpos($out, $kept), $kept);
		}
		$round = TBMFF::fromString($out);
		self::assertSame([], $round->getUnreadData());
		self::assertSame(0, $round->clearPrivateData());

		// Nothing is said of a file that a movie's tables address too, nor of one whose
		// table does not say where everything lies.
		$silent = [
			'a movie' => $bytes . $this->box('moov', $this->box('mvhd', str_repeat("\0", 100)) . $this->box('trak', $this->box('tkhd', str_repeat("\0", 84)))),
			'a movie of an item location table' => $bytes . $this->box('moov', $this->box('mvhd', str_repeat("\0", 100)) . $this->fullBox('meta', $this->fullBox('iloc', chr(0x44) . chr(0x40) . pack('n', 0)))),
			'a movie in fragments' => $bytes . $this->box('moof'),
			'a table cut short' => $this->still($entries, fn (int $at): string => $this->fullBox('iloc', chr(0x44) . chr(0x40) . pack('n', 4) . $this->row(1, null, $at, [0, 4])), '', $media),
			'extents cut short' => $this->still($entries, fn (int $at): string => $this->fullBox('iloc', chr(0x44) . chr(0x40) . pack('n', 1) . substr($this->row(1, null, $at, [0, 4], [21, 4]), 0, 20)), '', $media),
			'a place that is none in any file' => $this->still($entries, fn (int $at): string => $this->fullBox('iloc', chr(0x84) . chr(0x40) . pack('n', 1) . pack('n', 1) . pack('n', 0) . pack('N', $at) . pack('n', 1) . pack('J', PHP_INT_MAX) . pack('N', 4)), '', $media),
			'extents of no stated length' => $this->still($entries, fn (int $at): string => $this->fullBox('iloc', chr(0x40) . chr(0x40) . pack('n', 1) . pack('n', 1) . pack('n', 0) . pack('N', $at) . pack('n', 1) . pack('N', 0)), '', $media),
		];
		foreach ($silent as $case => $file) {
			self::assertArrayNotHasKey('media data no item names', TBMFF::fromString($file)->getUnreadData(), $case);
		}
		// With no table at all no item is stored anywhere, and all of it is nobody's.
		$unlocated = TBMFF::fromString($this->still($entries, static fn (int $at): string => '', '', $media));
		self::assertStringStartsWith('1 run, ' . strlen($media) . ' bytes', $unlocated->getUnreadData()['media data no item names']);
		// A movie box with neither a track nor a table of its own addresses nothing, and
		// the still beside it is a still.
		$header = TBMFF::fromString($bytes . $this->box('moov', $this->box('mvhd', str_repeat("\0", 100)) . $this->box('udta', $this->box('free'))));
		self::assertSame("2 runs, 33 bytes: $what", $header->getUnreadData()['media data no item names']);
		$header->clearPrivateData(TPrivacyCategory::UnknownBlock);
		self::assertStringNotContainsString('SECRET', $header->toBinary());
		// The extents are counted as the items' were when they were read: the lowest
		// ceiling the file opens under, which has room for its boxes, its four items, the
		// four rows that locate them and the picture's second extent, says what any other
		// does.  A row of an id no entry describes names nothing and was not counted, so it
		// is not counted here either, however many extents it states.
		$crowded = $this->still($entries, fn (int $at): string => $this->fullBox('iloc', chr(0x44) . chr(0x40) . pack('n', 5)
			. $this->row(1, 0, $at, [0, 4], [21, 4]) . $this->row(2, 0, $at, [29, 5]) . $this->row(3, 1, 0, [0, 4]) . $this->row(4, 0, $at, [4, 0])
			. $this->row(9, 0, $at, ...array_fill(0, 10, [0, 4])), 1), '', $media) . $this->box('mdat', 'SECRET-secondbox');
		$unceiled = TBMFF::fromString($crowded)->getUnreadData();
		self::assertArrayHasKey('media data no item names', $unceiled);
		try {
			foreach ([[$bytes, ['media data no item names' => "2 runs, 33 bytes: $what"]], [$crowded, $unceiled]] as [$data, $expected]) {
				for ($file = null, $parts = 1; $file === null; $parts++) {
					TImageFile::setMaxParts($parts);
					try {
						$file = TBMFF::fromString($data);
					} catch (TIOException $e) {
					}
				}
				self::assertSame($expected, $file->getUnreadData());
			}
		} finally {
			TImageFile::setMaxParts(null);
		}
	}

	public function testAScrubThatIsRefusedPutsTheFileBackAsItWas(): void
	{
		// The thumbnail lies in no media data box and cannot be taken out, which was found
		// when other categories had been removed: the caller was told it failed, and held a
		// file that was neither.
		$item = pack('N', 0) . $this->exif('SECRET-artist')->toBinary();
		$entries = [$this->infe(1, 'hvc1'), $this->infe(2, 'hvc1'), $this->infe(3, 'Exif')];
		$bytes = $this->still($entries, fn (int $at): string => $this->iloc([[1, $at, 0, 7], [2, 0, 0, 8], [3, $at, 7, strlen($item)]]), $this->reference('thmb', 2, 1), 'PICTURE' . $item) . $this->box('zzzz', 'SECRET-unknown');
		foreach ([false, true] as $isLazy) {
			$file = $isLazy ? TBMFF::fromStreamLazy(TestIOHelper::dataResource($bytes)) : TBMFF::fromString($bytes);
			$report = $file->getUnreadData();
			foreach ([TPrivacyCategory::All, TPrivacyCategory::Thumbnail | TPrivacyCategory::Author, TPrivacyCategory::Thumbnail | TPrivacyCategory::UnknownBlock] as $flags) {
				try {
					$file->clearPrivateData($flags);
					self::fail('a removal the file would not show was reported');
				} catch (TIOException $e) {
					self::assertStringContainsString('cannot be taken out of the file', $e->getMessage());
				}
				self::assertSame($bytes, $this->streamed($file));
				self::assertSame($report, $file->getUnreadData());
			}
			self::assertSame('SECRET-artist', $file->getEXIF()?->getValueByName('Artist'));
			self::assertSame(1, $file->clearPrivateData(TPrivacyCategory::Author), 'and what can be removed still is');
			self::assertStringNotContainsString('SECRET-artist', $this->streamed($file));
		}
	}

	public function testAScrubThatIsRefusedForgetsWhatItKeptInAPicture(): void
	{
		// The first picture is cleaned, and what it shares with the second is that one's; the
		// third lies in no media data box and cannot be taken out, and the first shares bytes
		// as it did.  Once the second is stored elsewhere there is nothing left to say.
		[$jpeg, $at] = $this->jpegHolding('another picture');
		$length = strlen($jpeg);
		$entries = [$this->infe(1, 'jpeg'), $this->infe(2, 'hvc1'), $this->infe(3, 'jpeg')];
		$iloc = fn (int $from): string => $this->iloc([[1, $from, 0, $length], [2, $from, $at, 15], [3, $from, $length + 16, $length]]);
		$file = TBMFF::fromString($this->still($entries, $iloc, '', $jpeg) . $this->box('moov', $this->box('free', $jpeg)));
		$report = $file->getUnreadData();
		try {
			$file->clearPrivateData(TPrivacyCategory::Author);
			self::fail('a picture that no media data box holds was cleaned');
		} catch (TIOException $e) {
			self::assertStringContainsString('cannot be taken out of the file', $e->getMessage());
		}
		self::assertSame($report, $file->getUnreadData());
		self::assertArrayHasKey(TBMFF::SharedPictures, $report);
		$file->setItemData($file->getItemById(2), str_repeat('another picture', 2));
		self::assertArrayNotHasKey(TBMFF::SharedPictures, $file->getUnreadData());
	}

	public function testAnItemItsDataReferencePlacesElsewhereIsNotWritten(): void
	{
		// Counted from the identifier of a media data box, or stored in another file: the new
		// bytes went where no reader that follows the reference looks, and the old ones
		// stayed without a word, even where the item was to be emptied.
		$item = pack('N', 0) . $this->exif('SECRET-artist')->toBinary();
		$row = fn (int $id, int $reference, int $at, int $length): string => pack('nnnNnNN', $id, 0, $reference, $at, 1, 0, $length);
		$references = $this->box('dinf', $this->fullBox('dref', pack('N', 3) . $this->box('imdt', pack('NN', 1, 7)) . $this->box('url ', "\0\0\0\0a.heic\0") . $this->box('url ', "\0\0\0\1")));
		foreach ([1 => true, 2 => true, 3 => false, 4 => false] as $reference => $isElsewhere) {
			$iloc = fn (int $at): string => $this->fullBox('iloc', "\x44\x40" . pack('n', 2) . $row(1, 0, $at, 7) . $row(2, $reference, $at + 7, strlen($item)), 1);
			$file = TBMFF::fromString($this->still([$this->infe(1, 'hvc1'), $this->infe(2, 'Exif')], $iloc, '', 'PICTURE' . $item, $references));
			$bytes = $file->toBinary();
			foreach ([null, $this->exif(str_repeat('longer', 20))] as $exif) {
				$isRefused = false;
				try {
					$file->setEXIF($exif);
				} catch (TIOException $e) {
					$isRefused = str_contains($e->getMessage(), 'its data reference says');
				}
				self::assertSame($isElsewhere, $isRefused, "$reference");
				self::assertSame($isElsewhere, $file->toBinary() === $bytes, "$reference");
				self::assertSame($isElsewhere, str_contains($file->toBinary(), 'SECRET'), "$reference");
			}
		}
	}

	public function testAnExifItemThatRunsIntoAPictureEndsWhereThePictureBegins(): void
	{
		// Its block ends ahead of the picture, whose first bytes were zeroed with what the
		// item held after it.  A block that does go on into the picture is taken out of it.
		$item = pack('N', 0) . $this->exif('SECRET-artist')->toBinary();
		$length = strlen($item);
		$build = function (int $picture, int $run, bool $isInside) use ($item, $length): string {
			$rows = [[1, $picture, 40], [2, 0, $run], [3, 0, $length]];
			$iloc = fn (int $at): string => $isInside
				? $this->fullBox('iloc', "\x44\x40" . pack('n', 3) . implode('', array_map(fn (array $row): string => $this->row($row[0], 1, 0, [$row[1], $row[2]]), $rows)), 1)
				: $this->iloc(array_map(static fn (array $row): array => [$row[0], $at, $row[1], $row[2]], $rows));
			$data = $item . str_repeat('picture!', 8);
			return $this->still([$this->infe(1, 'hvc1'), $this->infe(2, 'Exif'), $this->infe(3, 'Exif')], $iloc, '', $isInside ? 'x' : $data, ...($isInside ? [$this->box('idat', $data)] : []));
		};
		foreach ([false, true] as $isInside) {
			foreach ([TPrivacyCategory::Author, TPrivacyCategory::All] as $flags) {
				foreach ([[$length, true], [$length - 8, false], [0, false]] as [$picture, $isWhole]) {
					$file = TBMFF::fromString($build($picture, $length + 20, $isInside));
					self::assertGreaterThan(0, $file->clearPrivateData($flags));
					$round = TBMFF::fromString($file->toBinary());
					self::assertSame($isWhole, $round->getItemData($round->getItemById(1)) === str_repeat('picture!', 5), "$picture $flags");
					self::assertStringNotContainsString('SECRET', $file->toBinary());
					self::assertSame(0, $round->clearPrivateData($flags));
				}
			}
		}

		// The rest of a picture may lie ahead of the item, and is not where it ends.
		$iloc = fn (int $at): string => $this->fullBox('iloc', "\x44\x40" . pack('n', 2) . $this->row(1, 0, $at, [0, 5], [5 + $length, 8]) . $this->row(2, 0, $at, [5, $length + 8]), 1);
		$file = TBMFF::fromString($this->still([$this->infe(1, 'hvc1'), $this->infe(2, 'Exif')], $iloc, '', 'ahead' . $item . 'picture!'));
		$file->clearPrivateData(TPrivacyCategory::Author);
		self::assertSame('aheadpicture!', $file->getItemData($file->getItemById(1)));
		self::assertStringNotContainsString('SECRET', $file->toBinary());

		// What the item holds behind the picture goes with it: nothing named it any more, so
		// the next scrub of a still found it, and of a file with a movie none did.
		$iloc = fn (int $at): string => $this->iloc([[1, $at, $length, 8], [2, $at, 0, $length + 19]]);
		$bytes = $this->still([$this->infe(1, 'hvc1'), $this->infe(2, 'Exif')], $iloc, '', $item . 'picture!' . 'SECRET-rest');
		$movie = $this->box('moov', $this->box('mvhd', str_repeat("\0", 100)) . $this->box('trak', $this->box('tkhd', str_repeat("\0", 84))));
		foreach ([$bytes, $bytes . $movie] as $i => $whole) {
			foreach ([false, true] as $isLazy) {
				$file = $isLazy ? TBMFF::fromStreamLazy(TestIOHelper::dataResource($whole)) : TBMFF::fromString($whole);
				$file->clearPrivateData();
				self::assertSame([0, []], [$file->clearPrivateData(), $file->getUnreadData()], "$i");
				$written = $file->toBinary();
				self::assertSame([1, 0], [substr_count($written, 'picture!'), substr_count($written, 'SECRET')], "$i");
				self::assertSame('picture!', $file->getItemData($file->getItemById(1)), "$i");
			}
		}
	}

	public function testAnItemStoredUnderAnIdentifierIsTheItemItIs(): void
	{
		// Media data under an identifier holds items as any other does: one could be neither
		// cleaned nor removed, and a thumbnail there refused the whole scrub.  What no item
		// names in it is kept, since what counts from the identifier is not read.
		$item = pack('N', 0) . $this->exif('SECRET-artist')->toBinary();
		$entries = [$this->infe(1, 'hvc1'), $this->infe(2, 'hvc1'), $this->infe(3, 'Exif')];
		$still = function (string $rest, string ...$more) use ($entries, $item): string {
			$iloc = fn (int $at): string => $this->iloc([[1, $at, 0, 7], [2, $at + 19, 0, 16], [3, $at + 19, 16, strlen($item)]]);   // past the picture, and a box with its identifier
			return $this->still($entries, $iloc, $this->reference('thmb', 2, 1) . $this->reference('cdsc', 3, 1), 'PICTURE', ...$more) . $this->box('imda', "\0\0\0\7" . 'SECRET-thumbnail' . $item . $rest);
		};
		$open = static fn (string $bytes, bool $isLazy): TBMFF => $isLazy ? TBMFF::fromStreamLazy(TestIOHelper::dataResource($bytes)) : TBMFF::fromString($bytes);
		foreach ([false, true] as $isLazy) {
			$file = $open($bytes = $still(''), $isLazy);
			self::assertSame([], $file->getUnreadData());
			self::assertSame(2, $file->clearPrivateData());
			$out = $this->streamed($file);
			self::assertSame(strlen($bytes), strlen($out));
			self::assertStringNotContainsString('SECRET', $out);
			self::assertSame(0, TBMFF::fromString($out)->clearPrivateData());

			$file = $open($bytes, $isLazy);
			$file->setEXIF(null);
			self::assertStringNotContainsString('SECRET-artist', $this->streamed($file));
			$file = $open($bytes, $isLazy);
			$file->setEXIF($this->exif(str_repeat('longer', 20)));
			$round = TBMFF::fromString($this->streamed($file));
			self::assertSame(str_repeat('longer', 20), $round->getEXIF()?->getValueByName('Artist'));

			$file = $open($bytes = $still('KEEP'), $isLazy);
			$file->clearPrivateData();
			$out = $this->streamed($file);
			self::assertStringNotContainsString('SECRET', $out);
			self::assertStringEndsWith('KEEP', $out);
			self::assertSame([TBMFF::OpaqueData], array_keys($file->getUnreadData()));
			self::assertSame([TBMFF::OpaqueData], array_keys(TBMFF::fromString($out)->getUnreadData()));

			// Where a data reference counts from the identifier, a place in the table is none
			// in that box: taken for one, bytes of the picture there were zeroed.
			$counted = $still('KEEP', $this->box('dinf', $this->fullBox('dref', pack('N', 1) . $this->fullBox('imdt', pack('N', 7)))));
			$file = $open($counted, $isLazy);
			self::assertSame([TBMFF::OpaqueData], array_keys($file->getUnreadData()));
			try {
				$file->clearPrivateData(TPrivacyCategory::Thumbnail);
				self::fail('bytes that are not known to be the thumbnail were zeroed');
			} catch (TIOException $e) {
				self::assertStringContainsString('cannot be taken out of the file', $e->getMessage());
			}
			self::assertSame($counted, $this->streamed($file));
		}
	}

	public function testAnItemPlacedInsideAnotherItemReadsAsNone(): void
	{
		// Offsets relative to another item are not worked out, and are not taken for the file's.
		$iloc = fn (int $at): string => $this->fullBox('iloc', "\x44\x40" . pack('n', 1) . $this->row(1, 2, $at, [0, 8]), 1);
		$file = TBMFF::fromString($this->still([$this->infe(1, 'hvc1')], $iloc, '', 'PICTURE!'));
		self::assertSame(8, $file->getItemById(1)->getDataLength());
		self::assertNull($file->getItemData($file->getItemById(1)));
	}

	public function testAPictureWhoseExtentStatesNoLengthGoesOnToTheEndOfWhatItLiesIn(): void
	{
		// ISO/IEC 14496-12, 8.11.3: one extent that states a length of none is the rest of
		// what it lies in.  Taken for one that holds nothing, the picture was media data no
		// item names, and a scrub of everything zeroed it.
		$infes = [$this->infe(1, 'hvc1'), $this->infe(2, 'hvc1'), $this->infe(3, 'hvc1'), $this->infe(4, TBMFFItem::ExifType)];
		$table = static fn (string $rows, int $sizes = 0x44): string => chr($sizes) . "\x40" . pack('n', 4) . $rows;
		$iloc = fn (int $at): string => $this->fullBox('iloc', $table($this->row(1, 0, $at, [0, 0])
			. $this->row(2, 0, $at, [8, 0])        // to where the next one begins
			. $this->row(3, 0, $at, [16, 6])
			. $this->row(4, 0, $at, [2, 0])), 1);  // an item of any other kind holds nothing then
		$bytes = $this->still($infes, $iloc, '', 'PICTURE!' . 'PICTURE2' . 'STATED');
		$file = TBMFF::fromString($bytes);
		$read = fn (TBMFF $file): array => array_map(fn (int $id): ?string => $file->getItemData($file->getItemById($id)), [1, 2, 3, 4]);
		self::assertSame(['PICTURE!', 'PICTURE2', 'STATED', null], $read($file));
		self::assertSame([], $file->getUnreadData());
		self::assertSame(0, $file->clearPrivateData());
		self::assertSame($bytes, $file->toBinary());

		// After the last box, in the item data box, and in a box of no known type: to the end
		// of each.  One that begins inside bytes another item states holds none.
		$places = fn (int $at): string => $this->fullBox('iloc', $table($this->row(1, 0, $at, [30, 0]) . $this->row(2, 1, 0, [4, 0])
			. $this->row(3, 0, $at, [16, 0]) . $this->row(4, 0, $at, [14, 6])), 1);
		$bytes = $this->still($infes, $places, '', '0123456789012345678901', $this->box('idat', 'idatPICTURE!')) . "\0\0\0\0\0\0\0\0PICTURE!";
		$file = TBMFF::fromString($bytes);
		self::assertSame(['PICTURE!', 'PICTURE!', null], array_slice($read($file), 0, 3));
		$file->clearPrivateData();
		self::assertSame(['PICTURE!', 'PICTURE!'], array_slice($read(TBMFF::fromString($file->toBinary())), 0, 2));

		// A box added after the last one must be no part of it: the length is stated first,
		// where its field can state it.
		foreach ([0x44 => 9, 0x41 => 0] as $sizes => $stated) {
			$row = fn (int $id, int $at): string => pack('nnnNnN', $id, 0, 0, $at, 1, 0) . str_repeat("\0", $sizes & 0xF);
			$last = str_repeat('P', $stated ?: 300);
			$bytes = $this->still([$infes[0]], fn (int $at): string => $this->fullBox('iloc', chr($sizes) . "\x40" . pack('n', 1) . $row(1, $at), 1), '', $last);
			$file = TBMFF::fromString($bytes);
			$file->setBoxes($file->getBoxes());
			$file->addItem('Exif', 'APPENDED');
			$table = (string) TBMFF::fromString($file->toBinary())->getBox('meta')->getChild('iloc')->getPayload();
			self::assertSame($stated, (int) unpack($stated > 0 ? 'N' : 'C', $table, 8 + 16)[1]);
			self::assertSame($last, $file->getItemData($file->getItemById(1)));
		}

		// Given no bytes, a picture is written as one zero, not as a length of none.
		$file = TBMFF::fromString($this->still([$infes[0]], fn (int $at): string => $this->iloc([[1, $at, 0, 8]]), '', 'SECRET!!'));
		$file->setItemData($file->getItemById(1), '');
		$again = TBMFF::fromString($file->toBinary());
		self::assertSame("\0", $again->getItemData($again->getItemById(1)));
		self::assertStringNotContainsString('SECRET', $file->toBinary());

		// A table that does not say where everything lies does not say where one ends.
		$cut = $this->still([$infes[0], $infes[1]], fn (int $at): string => $this->fullBox('iloc', "\x44\x40" . pack('n', 2) . $this->row(1, null, $at, [0, 0]) . substr($this->row(2, null, $at, [8, 0]), 0, 9)), '', 'PICTURE!');
		$file = TBMFF::fromString($cut);
		self::assertNull($file->getItemData($file->getItemById(1)));
		self::assertSame([], $file->getUnreadData());
	}

	public function testAProfileThatDoesNotFitInPlaceMovesAPictureThatStatesNoLength(): void
	{
		// The profile was tried in place first, which had the items read again once the box
		// had grown: the picture then lay in no media data, and was moved without its row.
		$media = 'the picture goes on to the end';
		$bytes = $this->still([$this->infe(1, 'hvc1')], fn (int $at): string => $this->iloc([[1, $at, 0, 0]]), '', $media, $this->box('iprp', $this->box('ipco', $this->box('ispe', str_repeat("\0", 12))) . $this->ipma(1, [[0, 1]])));
		foreach ([false, true] as $isRead) {
			$file = TBMFF::fromString($bytes);
			$isRead ? $file->getItems() : null;
			$file->setICCProfile($profile = ICCProfileBuilder::sRgb());
			$out = $file->toBinary();
			$round = TBMFF::fromString($out);
			self::assertSame($profile, $round->getICCProfile());
			self::assertSame(strpos($out, $media), $round->getItemById(1)->getOffset());
			self::assertSame($media, $round->getItemData($round->getItemById(1)));
			$round->setICCProfile(ICCProfileBuilder::sRgb() . str_repeat("\0", 600));
			$round->setICCProfile(null);
			$round = TBMFF::fromString($round->toBinary());
			self::assertSame($media, $round->getItemData($round->getItemById(1)));
		}
	}

	public function testAStillHoldsNothingAScrubDoesNotKnow(): void
	{
		// Beside the Exif item and the packet a still has items of any kind of metadata,
		// a name for each item, and properties in which a user describes one.
		$parts = ['picture' => 'PICTURE-BYTES!', 'json' => '{"owner":"SECRET-json"}', 'uri' => 'SECRET-uribody', 'jumb' => 'SECRET-credentials'];
		$ftyp = $this->ftyp();
		$build = function (int $media) use ($parts): string {
			$locations = [];
			foreach (array_values($parts) as $index => $bytes) {
				$locations[] = [$index + 1, $media, 0, strlen($bytes)];
				$media += strlen($bytes);
			}
			return $this->meta(
				$this->iinf(
					$this->infe(1, 'hvc1', 'SECRET-picturename'),
					$this->infe(2, TBMFFItem::MimeType, 'SECRET-jsonname', 'application/json'),
					$this->fullBox('infe', pack('n', 3) . pack('n', 0) . 'uri ' . "uri\0" . "urn:SECRET-uritype\0", 2),
					$this->infe(4, 'jumb', 'jumb'),
					$this->infe(5, 'zzzz', 'another'),
				),
				$this->iloc($locations),
				$this->fullBox('pitm', pack('n', 1)),
				$this->box('iprp', $this->box('ipco', $this->fullBox('ispe', pack('NN', 6, 4)) . $this->fullBox('udes', "en\0SECRET-udesname\0SECRET-udestext\0\0"))),
			);
		};
		$bytes = $ftyp . $build(strlen($ftyp) + strlen($build(0)) + 8) . $this->box('mdat', implode('', $parts));

		$report = TBMFF::fromString($bytes)->getUnreadData();
		self::assertSame(['items of unknown purpose'], array_keys($report));
		self::assertStringStartsWith('2 items, ', $report['items of unknown purpose']);

		$cases = [
			TPrivacyCategory::Description => [4, ['SECRET-picturename', 'SECRET-jsonname', 'another', 'SECRET-udesname', 'SECRET-udestext']],
			TPrivacyCategory::ContentCredentials => [1, ['SECRET-credentials']],
			TPrivacyCategory::UnknownBlock => [1, ['SECRET-json"', 'SECRET-uribody', 'SECRET-jsonname', 'SECRET-uritype', 'application/json']],
			TPrivacyCategory::All => [5, ['SECRET', 'another']],
		];
		foreach ($cases as $flag => [$count, $gone]) {
			$file = TBMFF::fromString($bytes);
			self::assertSame($count, $file->clearPrivateData($flag), "flag $flag");
			$out = $file->toBinary();
			self::assertSame(strlen($bytes), strlen($out), "flag $flag: nothing in the file has moved");
			foreach ($gone as $text) {
				self::assertStringNotContainsString($text, $out, "flag $flag");
			}
			self::assertStringContainsString('PICTURE-BYTES!', $out, "flag $flag");
			$round = TBMFF::fromString($out);
			self::assertCount(5, $round->getItems(), "flag $flag");
			self::assertSame(0, $round->clearPrivateData($flag), "flag $flag");
			self::assertSame($flag === TPrivacyCategory::All || $flag === TPrivacyCategory::UnknownBlock ? [] : ['items of unknown purpose'], array_keys($round->getUnreadData()), "flag $flag");
		}
		// A name that only says what kind of item it is stays; an item of a kind this
		// class has no name for is a picture for all it knows, and stays whole.
		$file = TBMFF::fromString($bytes);
		$file->clearPrivateData();
		self::assertSame(['', '', '', 'jumb', ''], array_map(static fn (TBMFFItem $item): string => trim($item->getName()), $file->getItems()));
	}

	public function testWhatAnItemWithNoDataSaysAndWhatFollowsTheAssociationsAreFound(): void
	{
		// The kind of data an item held and the address of what defines it are text of a
		// writer's choosing, and stayed where the item holds nothing; and so did what the
		// table of associations goes on to hold.
		$ipma = $this->fullBox('ipma', pack('N', 1) . pack('n', 1) . "\x01\x01" . 'SECRET-ipma');
		$iprp = $this->box('iprp', $this->box('ipco', $this->box('ispe', str_repeat("\0", 12))) . $ipma . $this->fullBox('ipma', pack('N', 0) . "\0\0"));
		$entries = [$this->infe(1, 'hvc1'), $this->infe(2, 'mime', 'name', 'text/SECRET-type'), $this->infe(3, 'uri ', "\0urn:SECRET-uri"), $this->infe(4, 'mime', 'XMP', TBMFFItem::XmpContentType), $this->infe(5, 'mime', 'name', '')];
		$bytes = $this->still($entries, fn (int $at): string => $this->iloc([[1, $at, 0, 8]]), '', 'PICTURE!', $iprp);
		$file = TBMFF::fromString($bytes);
		$report = $file->getUnreadData();
		self::assertSame(['items of unknown purpose', TBMFF::DefinedExcess], array_keys($report));
		self::assertStringStartsWith('2 items, 0 bytes', $report['items of unknown purpose']);
		self::assertStringStartsWith('1 run, 11 bytes', $report[TBMFF::DefinedExcess]);
		self::assertSame(2, $file->clearPrivateData(TPrivacyCategory::UnknownBlock));
		$out = $file->toBinary();
		self::assertSame(strlen($bytes), strlen($out));
		self::assertStringNotContainsString('SECRET', $out);
		$round = TBMFF::fromString($out);
		self::assertSame([1, 2, 3, 4, 5], array_map(static fn (TBMFFItem $item): int => $item->getId(), $round->getItems()));
		self::assertSame(TBMFFItem::XmpContentType, $round->getItemById(4)->getContentType());
		self::assertSame([], $round->getUnreadData());

		// Where an association goes in the same scrub, what follows the last one moves up:
		// zeroed where it had been, a part of it stayed for the next scrub to find.
		$ipma = $this->fullBox('ipma', pack('N', 1) . pack('n', 1) . "\x02\x81\x02" . 'SECRET-ipma');
		$iprp = $this->box('iprp', $this->box('ipco', $this->box('ispe', str_repeat("\0", 12)) . $this->box('zzzz', 'SECRET')) . $ipma);
		$file = TBMFF::fromString($this->still([$this->infe(1, 'hvc1')], fn (int $at): string => $this->iloc([[1, $at, 0, 8]]), '', 'PICTURE!', $iprp));
		self::assertSame(2, $file->clearPrivateData());
		self::assertSame([[], 0], [$file->getUnreadData(), $file->clearPrivateData()]);
		self::assertSame(pack('NNn', 0, 1, 1) . "\x01\x81", rtrim((string) $file->getBox('meta')->getChild('iprp')->getChild('ipma')->getPayload(), "\0"));
	}

	public function testAnItemThatIsAJpegFileIsCleanedAsTheFileItIs(): void
	{
		// An item of type `jpeg` is a whole file, with segments of its own for an Exif block,
		// a comment and all the rest, and was kept as a picture without a look at them.
		$segment = static fn (int $marker, string $payload): string => "\xFF" . chr($marker) . pack('n', strlen($payload) + 2) . $payload;
		$jpeg = fn (string $name): string => "\xFF\xD8" . $segment(0xE1, "Exif\0\0" . $this->exif("SECRET-$name")->toBinary()) . $segment(0xFE, 'SECRET-comment') . $segment(0xE9, 'SECRET-vendor')
			. "\xFF\xC0\x00\x0B\x08\x00\x10\x00\x18\x01\x01\x11\x00" . "\xFF\xDA\x00\x08\x01\x01\x00\x00\x3F\x00" . "scandata$name" . "\xFF\xD9";
		$still = function (string ...$data): string {
			$rows = [];
			$at = 0;
			foreach ($data as $i => $bytes) {
				$rows[] = [$i + 1, $at, strlen($bytes)];
				$at += strlen($bytes);
			}
			$iloc = fn (int $media): string => $this->iloc(array_map(static fn (array $row): array => [$row[0], $media, $row[1], $row[2]], $rows));
			return $this->still(array_map(fn (array $row): string => $this->infe($row[0], 'jpeg'), $rows), $iloc, '', implode('', $data));
		};
		$bytes = $still($one = $jpeg('one'), $two = $jpeg('two'), 'no JPEG file');
		$file = TBMFF::fromString($bytes);
		$report = $file->getUnreadData();
		self::assertSame(['image of item 1: application segments of unknown purpose', 'image of item 2: application segments of unknown purpose', TBMFF::UnreadPictures], array_keys($report));
		self::assertStringStartsWith('1 item, 12 bytes', $report[TBMFF::UnreadPictures]);
		self::assertSame(2, $file->clearPrivateData(TPrivacyCategory::Author));
		self::assertStringContainsString('SECRET-comment', $file->toBinary());
		$file->clearPrivateData();
		$out = $file->toBinary();
		self::assertSame(strlen($bytes), strlen($out), 'each is written back where it lay');
		self::assertStringNotContainsString('SECRET', $out);
		$round = TBMFF::fromString($out);
		self::assertStringStartsWith("\xFF\xD8", $round->getItemData($round->getItemById(2)));
		self::assertStringContainsString('scandatatwo', $round->getItemData($round->getItemById(2)));
		self::assertSame([TBMFF::UnreadPictures], array_keys($round->getUnreadData()));
		self::assertSame(0, $round->clearPrivateData());

		// In several extents it keeps their lengths, and the zeros that fill them are no
		// data after the image.
		$parts = $this->still([$this->infe(1, 'jpeg')], fn (int $at): string => $this->fullBox('iloc', "\x44\x40" . pack('n', 1) . $this->row(1, null, $at, [0, 20], [20, strlen($one) - 20])), '', $one);
		$file = TBMFF::fromString($parts);
		self::assertGreaterThan(0, $file->clearPrivateData());
		self::assertStringNotContainsString('SECRET', $file->toBinary());
		$round = TBMFF::fromString($file->toBinary());
		self::assertSame([], $round->getUnreadData());
		self::assertSame(0, $round->clearPrivateData());

		// No more of them than a scrub reads copies of a carrier, whether each has bytes of
		// its own or all have the same, and no longer than the file may be read for.
		$many = TBMFF::fromString($still(...array_fill(0, TBMFF::MaxFurtherCopies + 2, $one)));
		self::assertStringStartsWith('2 items, ', $many->getUnreadData()[TBMFF::UnreadPictures]);
		$ids = range(1, TBMFF::MaxFurtherCopies + 2);
		$shared = $this->still(array_map(fn (int $id): string => $this->infe($id, 'jpeg'), $ids), fn (int $at): string => $this->iloc(array_map(static fn (int $id): array => [$id, $at, 0, strlen($one)], $ids)), '', $one);
		$file = TBMFF::fromString($shared);
		$opened = array_filter(array_keys($file->getUnreadData()), static fn (string $name): bool => str_starts_with($name, 'image of item'));
		self::assertCount(TBMFF::MaxFurtherCopies, $opened);
		$file->clearPrivateData();
		self::assertSame(strlen($shared), strlen($file->toBinary()), 'they are all cleaned where they lie');
		self::assertStringNotContainsString('SECRET', $file->toBinary());
		self::assertSame(0, TBMFF::fromString($file->toBinary())->clearPrivateData());

		// Nor is one longer than may be read whole, or one that breaks off inside a segment.
		$source = TestIOHelper::dataResource($still("\xFF\xD8" . $segment(0xFE, str_repeat('long', 5000)) . substr($one, 2)));
		$file = TBMFF::fromStreamLazy($source);
		TImageFile::setMaxFileSize(20000);
		try {
			self::assertSame([TBMFF::UnreadPictures], array_keys($file->getUnreadData()));
		} finally {
			TImageFile::setMaxFileSize(null);
		}
		$file = TBMFF::fromString($still("\xFF\xD8\xFF\xE1\0\0no segment"));
		self::assertSame([TBMFF::UnreadPictures], array_keys($file->getUnreadData()));

		// The fields of the header of a profile inside one, by the setting of the file.
		$icc = $segment(0xE2, "ICC_PROFILE\0\1\1" . ICCProfileBuilder::sRgb());
		$file = TBMFF::fromString($still("\xFF\xD8" . $icc . substr($one, 2)));
		$fields = $file->getProfileHeaderFields();
		self::assertSame(['image of item 1: ICC profile'], array_keys($fields));
		$file->setClearProfileHeader(true);
		$file->clearPrivateData();
		self::assertSame([], $file->getProfileHeaderFields());
	}

	/** A JPEG file with an Exif block, its artist named and a picture in the segment that follows, and where that picture lies in it. */
	private function jpegHolding(string $picture): array
	{
		$segment = static fn (int $marker, string $payload): string => "\xFF" . chr($marker) . pack('n', strlen($payload) + 2) . $payload;
		$ahead = "\xFF\xD8" . $segment(0xE1, "Exif\0\0" . $this->exif('SECRET-artist')->toBinary());
		return [$ahead . $segment(0xE9, $picture) . "\xFF\xC0\x00\x0B\x08\x00\x10\x00\x18\x01\x01\x11\x00\xFF\xDA\x00\x08\x01\x01\x00\x00\x3F\x00scan\xFF\xD9", strlen($ahead) + 4];
	}

	/** What a file is written as, a piece at a time. */
	private function streamed(TBMFF $file): string
	{
		$target = TestIOHelper::tempResource();
		$file->streamTo($target);
		return TestIOHelper::contents($target);
	}

	public function testAPictureStoredInsideAJpegItemIsNotWrittenOver(): void
	{
		// The clean file is shorter than the one it replaces, and was written over it with
		// zeros after: a second picture stored inside the first was gone, whatever the
		// flags.  It is written elsewhere, and only the bytes no other item has are zeroed.
		$inner = "\xFF\xD8\xFF\xC0\x00\x0B\x08\x00\x10\x00\x18\x01\x01\x11\x00\xFF\xDA\x00\x08\x01\x01\x00\x00\x3F\x00inner\xFF\xD9";
		foreach (['jpeg' => $inner, 'hvc1' => 'another picture'] as $type => $picture) {
			[$jpeg, $at] = $this->jpegHolding($picture);
			$rows = [[1, 0, strlen($jpeg)], [2, $at, strlen($picture)]];
			$inMedia = $this->still([$this->infe(1, 'jpeg'), $this->infe(2, $type)], fn (int $from): string => $this->iloc(array_map(static fn (array $row): array => [$row[0], $from, $row[1], $row[2]], $rows)), '', $jpeg);
			$table = $this->fullBox('iloc', "\x44\x40" . pack('n', 2) . $this->row(1, 1, 0, [0, strlen($jpeg)]) . $this->row(2, 1, 0, [$at, strlen($picture)]), 1);
			$inTable = $this->still([$this->infe(1, 'jpeg'), $this->infe(2, $type)], static fn (int $from): string => $table, '', 'x', $this->box('idat', $jpeg));
			foreach ([$inMedia, $inTable] as $where => $bytes) {
				foreach ([false, true] as $isLazy) {
					foreach ([TPrivacyCategory::Author, TPrivacyCategory::All] as $flags) {
						$file = $isLazy ? TBMFF::fromStreamLazy(TestIOHelper::dataResource($bytes)) : TBMFF::fromString($bytes);
						$reports = [$file->getUnreadData()['pictures stored in the bytes of a JPEG item'] ?? null];
						self::assertGreaterThan(0, $file->clearPrivateData($flags));
						$reports[] = $file->getUnreadData()['pictures stored in the bytes of a JPEG item'] ?? null;
						self::assertSame(0, $file->clearPrivateData($flags));
						$out = $this->streamed($file);
						$round = TBMFF::fromString($out);
						self::assertSame($picture, $round->getItemData($round->getItemById(2)), "$type $where $flags");
						self::assertStringContainsString('scan', $round->getItemData($round->getItemById(1)));
						self::assertStringNotContainsString('SECRET', $out);
						self::assertSame(0, $round->clearPrivateData($flags));
						// What that picture is stored in was the first one's, and stays with it.
						$said = '1 item, 15 bytes: pictures that are not looked into, stored in the bytes of a JPEG item: what that item holds there of its own stays with them';
						self::assertSame($type === 'jpeg' ? [null, null] : [$said, $said], $reports);
					}
				}
			}
		}
	}

	public function testAPlaceInTheItemDataBoxIsNoPlaceInTheFile(): void
	{
		// The same numbers name other bytes there: taken for shared, an Exif block that is
		// alone where it lies was taken for one that shares its bytes with another, and was
		// written at the end of the file.
		$item = pack('N', 0) . $this->exif('SECRET-artist')->toBinary();
		$iloc = fn (int $at): string => $this->fullBox('iloc', "\x44\x40" . pack('n', 2) . $this->row(1, 1, 0, [$at, 60]) . $this->row(2, 0, $at, [0, strlen($item)]), 1);
		$bytes = $this->still([$this->infe(1, 'Exif'), $this->infe(2, 'Exif')], $iloc, '', $item, $this->box('idat', str_repeat('another!', 100)));
		$file = TBMFF::fromString($bytes);
		self::assertSame(1, $file->clearPrivateData(TPrivacyCategory::Author));
		self::assertSame(strlen($bytes), strlen($file->toBinary()));
		self::assertStringNotContainsString('SECRET', $file->toBinary());
	}

	public function testSharedBytesAreOverwrittenWhereThatIsAskedFor(): void
	{
		$entry = fn (int $base, array $extents) => pack('n', 2) . pack('n', 0) . pack('N', $base) . pack('n', count($extents))
			. implode('', array_map(fn (array $e) => pack('N', $e[0]) . pack('N', $e[1]), $extents));
		$sharing = $this->heifSharing(fn (int $m) => $entry($m, [[2, 8]]));
		$bmff = TBMFF::fromString($sharing);
		self::assertFalse($bmff->getOverwriteShared());
		$bmff->setOverwriteShared(true);
		self::assertTrue($bmff->getOverwriteShared());

		// New bytes that fit are written over the old, shared or not, and the rest zeroed.
		$bmff->setItemData($bmff->getItem(TBMFFItem::ExifType), 'xy');
		self::assertStringEndsWith("AAAAxy\0\0CCCC", $bmff->toBinary());

		// Longer ones are appended, and the old ones zeroed where they lay.
		$bmff = TBMFF::fromString($sharing);
		$bmff->setOverwriteShared(true);
		$bmff->setItemData($bmff->getItem(TBMFFItem::ExifType), 'longer');
		self::assertStringEndsWith($this->box('mdat', "AAAA\0\0\0\0CCCC") . $this->box('mdat', 'longer'), $bmff->toBinary());

		// Old bytes that no media data box holds cannot be zeroed, so the write is refused.
		$ftyp = $this->ftyp();
		$outside = fn (int $length): string => $ftyp . $this->meta(
			$this->iinf($this->infe(1, TBMFFItem::ExifType, 'Exif')),
			$this->iloc([[1, 8, 0, $length]]),
		) . $this->box('mdat', 'media');
		$bmff = TBMFF::fromString($outside(4));
		$bmff->setOverwriteShared(true);
		try {
			$bmff->setItemData($bmff->getItem(TBMFFItem::ExifType), 'xy');
			self::fail('bytes that could not be taken out of the file were left in it');
		} catch (TIOException $e) {
			self::assertStringContainsString('cannot be taken out of the file', $e->getMessage());
		}
		self::assertSame($outside(4), $bmff->toBinary(), 'and nothing was changed');

		// An item that held nothing leaves nothing behind, and is written like any other.
		$bmff = TBMFF::fromString($outside(0));
		$bmff->setOverwriteShared(true);
		$bmff->setItemData($bmff->getItem(TBMFFItem::ExifType), 'xy');
		self::assertStringEndsWith($this->box('mdat', 'media') . $this->box('mdat', 'xy'), $bmff->toBinary());
	}

	public function testAScrubLeavesNoneOfAnItemsBytesWhereAnotherExtentSharesThem(): void
	{
		// One more item, whose extent takes in the bytes of the Exif item: the block was
		// cleaned, written elsewhere, and the whole of the old one left where it lay.
		$data = pack('N', 0) . $this->exif('SECRET-artist')->toBinary();
		$ftyp = $this->ftyp();
		$build = fn (int $media) => $this->meta(
			$this->iinf($this->infe(1, TBMFFItem::ExifType, 'Exif'), $this->infe(2, 'hvc1', 'image')),
			$this->iloc([[1, $media, 0, strlen($data)], [2, $media, 0, strlen($data) + 7]]),
			$this->fullBox('pitm', pack('n', 2)),
		);
		$bytes = $ftyp . $build(strlen($ftyp) + strlen($build(0)) + 8) . $this->box('mdat', $data . 'PICTURE');

		// A rewrite outside a scrub leaves bytes that are shared, as it says it does.
		$bmff = TBMFF::fromString($bytes);
		$exif = $bmff->getEXIF();
		$exif->clearPrivateData(TPrivacyCategory::Author);
		$bmff->setEXIF($exif);
		self::assertStringContainsString('SECRET-artist', $bmff->toBinary());

		$bmff = TBMFF::fromString($bytes);
		self::assertSame(1, $bmff->clearPrivateData(TPrivacyCategory::Author));
		$out = $bmff->toBinary();
		self::assertStringNotContainsString('SECRET-artist', $out);
		self::assertStringContainsString('PICTURE', $out);
		self::assertSame(strlen($bytes), strlen($out), 'written where it lay');
		self::assertFalse($bmff->getOverwriteShared(), 'the scrub leaves the setting as it found it');
		$round = TBMFF::fromString($out);
		self::assertNotNull($round->getEXIF());
		self::assertNull($round->getEXIF()->getValueByName('Artist'));
	}

	public function testAScrubKeepsWhatAnotherCarrierIsStoredInAndTakesOutTheRest(): void
	{
		// The XMP item's extent takes in the end of the Exif item's: writing the cleaned
		// block over those bytes would break the packet, which is cleaned as what it is.
		// The block is written elsewhere, and what was its own alone is zeroed.
		$block = pack('N', 0) . $this->exif('SECRET-artist')->toBinary();
		$packet = (new TXMP())->toPacketText();
		$tail = substr($block, -6);
		$ftyp = $this->ftyp();
		$build = fn (int $media) => $this->meta(
			$this->iinf($this->infe(1, 'hvc1', 'image'), $this->infe(2, TBMFFItem::ExifType, 'Exif'), $this->infe(3, TBMFFItem::MimeType, 'XMP', 'application/rdf+xml')),
			$this->iloc([[1, $media, 0, 7], [2, $media, 7, strlen($block)], [3, $media, 7 + strlen($block) - 6, 6 + strlen($packet)]]),
			$this->fullBox('pitm', pack('n', 1)),
		);
		$bytes = $ftyp . $build(strlen($ftyp) + strlen($build(0)) + 8) . $this->box('mdat', 'PICTURE' . $block . $packet);
		$bmff = TBMFF::fromString($bytes);
		self::assertSame(1, $bmff->clearPrivateData(TPrivacyCategory::Author));
		$out = $bmff->toBinary();
		self::assertStringNotContainsString('SECRET-artist', $out);
		self::assertStringContainsString($tail . $packet, $out, 'the bytes the packet is stored in are left to it');
		$round = TBMFF::fromString($out);
		self::assertNull($round->getEXIF()?->getValueByName('Artist'));
		self::assertSame($tail . $packet, $round->getItemData($round->getItem(TBMFFItem::MimeType)));
		self::assertSame('PICTURE', $round->getItemData($round->getItem('hvc1')));
		self::assertSame(str_repeat("\0", strlen($block) - 6), substr($out, strpos($bytes, $block), strlen($block) - 6));

		// Where the table does not say where every item lies, which bytes are the block's
		// own cannot be told, and the scrub is refused rather than leave them.
		$rows = static fn (int $media): string => pack('nnNnNN', 1, 0, $media, 1, 0, 7) . pack('nnNnNN', 2, 0, $media, 1, 7, strlen($block))
			. pack('nnNnNN', 3, 0, $media, 1, 7 + strlen($block) - 6, 6 + strlen($packet)) . pack('nnN', 4, 0, $media);
		$build = fn (int $media) => $this->meta(
			$this->iinf($this->infe(1, 'hvc1', 'image'), $this->infe(2, TBMFFItem::ExifType, 'Exif'), $this->infe(3, TBMFFItem::MimeType, 'XMP', 'application/rdf+xml')),
			$this->fullBox('iloc', chr(0x44) . chr(0x40) . pack('n', 4) . $rows($media)),
			$this->fullBox('pitm', pack('n', 1)),
		);
		$bmff = TBMFF::fromString($ftyp . $build(strlen($ftyp) + strlen($build(0)) + 8) . $this->box('mdat', 'PICTURE' . $block . $packet));
		try {
			$bmff->clearPrivateData(TPrivacyCategory::Author);
			self::fail('the bytes of a block were left where they lay');
		} catch (TIOException $e) {
			self::assertStringContainsString('its item location table does not say where every item lies', $e->getMessage());
		}
	}

	/**
	 * A still with five Exif items: the first reads, and the four after it do not.  The
	 * second lies in the first media data box behind the first item, the third and the
	 * fourth name overlapping bytes of the second box, and the fifth lies in the item
	 * data box.
	 * @param ?array{0: int, 1: int, 2: int, 3: int, 4: int} $odd One more entry of the
	 *   location table, for a sixth Exif item: its construction method, base offset,
	 *   extent count, extent offset and length.
	 * @return string The file.
	 */
	private function heifOfUnreadItems(?array $odd = null): string
	{
		$first = pack('N', 0) . $this->exif('KEEP-artist')->toBinary();
		$ftyp = $this->ftyp();
		$entry = static fn (int $id, int $method, int $base, int $count, int $offset, int $length): string
			=> pack('n', $id) . pack('n', $method) . pack('n', 0) . pack('N', $base) . pack('n', $count) . pack('N', $offset) . pack('N', $length);
		$build = function (int $media) use ($first, $entry, $odd): string {
			$second = $media + strlen($first) + 8 + 10;   // past the first box's payload and the header of the second
			$entries = $entry(1, 0, $media, 1, 0, strlen($first))
				. $entry(2, 0, $media, 1, strlen($first), 10)
				. $entry(3, 0, $second, 1, 0, 12)
				. $entry(4, 0, $second, 1, 6, 18)
				. $entry(5, TBMFFItem::IdatConstruction, 0, 1, 0, 400);
			$infes = array_map(fn (int $id): string => $this->infe($id, TBMFFItem::ExifType, 'Exif'), range(1, $odd === null ? 5 : 6));
			if ($odd !== null) {
				$entries .= $entry(6, ...$odd);
			}
			return $this->meta(
				$this->iinf(...$infes),
				$this->fullBox('iloc', chr(0x44) . chr(0x40) . pack('n', count($infes)) . $entries, 1),
				$this->box('idat', 'SECRET-idat'),
				$this->fullBox('pitm', pack('n', 1)),
			);
		};
		return $ftyp . $build(strlen($ftyp) + strlen($build(0)) + 8)
			. $this->box('mdat', $first . 'SECRET-two')
			. $this->box('mdat', 'SECRET-three-SECRET-four');
	}

	public function testUnreadItemsAreEmptiedInOnePassOverTheFile(): void
	{
		// One at a time, each item wrote the media data and the location table again: four
		// thousand of them in a file of 380 kilobytes did not finish in thirty seconds.
		$bytes = $this->heifOfUnreadItems();
		$bmff = TBMFF::fromString($bytes);
		self::assertSame('KEEP-artist', $bmff->getEXIF()->getValueByName('Artist'));
		$report = $bmff->getUnreadData();
		self::assertSame(['metadata items not read'], array_keys($report));
		self::assertStringStartsWith('4 items', $report['metadata items not read']);

		self::assertSame(1, $bmff->clearPrivateData(TPrivacyCategory::UnreadCarrier));
		$out = $bmff->toBinary();
		self::assertSame(strlen($bytes), strlen($out), 'nothing in the file has moved');
		self::assertStringNotContainsString('SECRET', $out);
		self::assertStringEndsWith($this->box('mdat', str_repeat("\0", 24)), $out);
		$round = TBMFF::fromString($out);
		self::assertSame('KEEP-artist', $round->getEXIF()->getValueByName('Artist'));
		self::assertSame([], $round->getUnreadData());
		self::assertSame([0, 0, 0], array_map(static fn (TBMFFItem $item): int => $item->getLength(), array_slice($round->getItems(), 1, 3)));

		// One whose bytes no media data box holds, or that lies in more than one place,
		// cannot be emptied: the scrub says so, and does not count it done.
		$refused = [
			'cannot be taken out of the file' => [TBMFFItem::FileConstruction, 8, 1, 0, 4],
			'does not say where every item lies' => [TBMFFItem::FileConstruction, 8, 2, 0, 4],
		];
		foreach ($refused as $why => $odd) {
			$bmff = TBMFF::fromString($this->heifOfUnreadItems($odd) . pack('N', 0) . pack('N', 0));
			try {
				$bmff->clearPrivateData(TPrivacyCategory::UnreadCarrier);
				self::fail('an item that ' . $why . ' was counted as removed');
			} catch (TIOException $e) {
				self::assertStringContainsString($why, $e->getMessage());
			}
		}
	}

	public function testBytesOutsideAMediaDataBoxAreLeftAlone(): void
	{
		// The Exif item is located inside the ftyp box: bytes no item should be rewriting.
		$ftyp = $this->ftyp();
		$bytes = $ftyp . $this->meta(
			$this->iinf($this->infe(1, TBMFFItem::ExifType, 'Exif')),
			$this->iloc([[1, 8, 0, 4]]),
		) . $this->box('mdat', 'media');
		$bmff = TBMFF::fromString($bytes);

		$bmff->setItemData($bmff->getItem(TBMFFItem::ExifType), 'xy');

		self::assertStringStartsWith($ftyp, $bmff->toBinary(), 'the box the extent pointed into is untouched');
		self::assertStringEndsWith($this->box('mdat', 'xy'), $bmff->toBinary());
	}

	//
	// ─── A location table that cannot be believed ────────────────────────────
	//

	public function testATableOfZeroWidthFieldsCostsNoMoreThanItsEntries(): void
	{
		// Every field zero bytes wide and every item declaring 65535 extents: reading each
		// extent would be 65535 steps an item with none of them moving forward.
		$entries = '';
		for ($id = 1; $id <= 10000; $id++) {
			$entries .= pack('n', $id) . pack('n', 0) . pack('n', 0xFFFF);
		}
		$bytes = $this->ftyp() . $this->meta(
			$this->iinf($this->infe(1, TBMFFItem::ExifType, 'Exif')),
			$this->fullBox('iloc', "\x00\x00" . pack('n', 0xFFFF) . $entries),
		) . $this->box('mdat', 'media');

		$bmff = TBMFF::fromString($bytes);

		self::assertCount(1, $bmff->getItems());
		self::assertNull($bmff->getEXIF(), 'an extent with no offset and no length locates nothing');
		self::assertFalse($bmff->getItems()[0]->getIsWritable());
	}

	public function testAnItemDeclaringNoExtentsHasNoLocation(): void
	{
		$bytes = $this->ftyp() . $this->meta(
			$this->iinf($this->infe(1, TBMFFItem::ExifType, 'Exif')),
			$this->fullBox('iloc', chr(0x44) . chr(0x40) . pack('n', 2)
				. pack('n', 1) . pack('n', 0) . pack('N', 0) . pack('n', 0)
				. pack('n', 9) . pack('n', 0) . pack('N', 0) . pack('n', 1) . pack('N', 0) . pack('N', 4)),
		) . $this->box('mdat', 'media');

		$item = TBMFF::fromString($bytes)->getItems()[0];

		self::assertSame(0, $item->getLength());
		self::assertSame(-1, $item->getOffsetField(), 'nothing was recorded for it, nor for the entry no item answers to');
	}

	public function testALocationNoFileCouldHoldIsNotRecorded(): void
	{
		// iloc can spell its fields in eight bytes, so it can state numbers whose sum is no
		// longer an integer, and ones that read as negative.
		$near = "\x7F\xFF\xFF\xFF\xFF\xFF\xFF\xF0";
		$zero = pack('J', 0);
		$cases = [
			'an offset and length near 2^63' => [$zero, $near, "\x7F\xFF\xFF\xFF\xFF\xFF\xFF\xFF"],
			'a base and an offset whose sum overflows' => [$near, $near, pack('J', 4)],
			'an offset with its top bit set' => [$zero, "\xFF\xFF\xFF\xFF\xFF\xFF\xFF\xF0", pack('J', 4)],
			'a length with its top bit set' => [$zero, pack('J', 8), "\x80\x00\x00\x00\x00\x00\x00\x00"],
		];
		foreach ($cases as $case => [$base, $offset, $length]) {
			$bytes = $this->ftyp() . $this->meta(
				$this->iinf($this->infe(1, TBMFFItem::ExifType, 'Exif')),
				$this->fullBox('iloc', chr(0x88) . chr(0x80) . pack('n', 1)
					. pack('n', 1) . pack('n', 0) . pack('n', 0) . $base . pack('n', 1) . $offset . $length, 1),
				$this->fullBox('pitm', pack('n', 1)),
			) . $this->box('mdat', "\x00\x00\x00\x00MM\x00\x2a\x00\x00\x00\x08");
			$bmff = TBMFF::fromString($bytes);

			self::assertNull($bmff->getEXIF(), "$case: the item reads as holding nothing");
			self::assertFalse($bmff->getItems()[0]->getIsWritable(), $case);
			self::assertSame(0, $bmff->clearPrivateData(), $case);
			try {
				$bmff->setXmpText('<x:xmpmeta xmlns:x="adobe:ns:meta/"/>');
				self::fail("$case: a write that has to move the item is refused");
			} catch (TIOException $e) {
				self::assertStringContainsString('does not say where every item lies', $e->getMessage(), $case);
			}
			self::assertSame($bytes, $bmff->toBinary(), "$case: the refusal leaves the file as it was");
		}

		// Such an extent overlaps nothing, so it does not stop a sound item beside it from
		// being written over where it lies.
		$ftyp = $this->ftyp();
		$build = fn (int $media) => $this->meta(
			$this->iinf($this->infe(1, TBMFFItem::ExifType, 'Exif'), $this->infe(2, 'hvc1', 'image')),
			$this->fullBox('iloc', chr(0x88) . chr(0x80) . pack('n', 2)
				. pack('n', 1) . pack('n', 0) . pack('n', 0) . pack('J', $media) . pack('n', 1) . $zero . pack('J', 4)
				. pack('n', 2) . pack('n', 0) . pack('n', 0) . $zero . pack('n', 1) . "\xFF\xFF\xFF\xFF\xFF\xFF\xFF\xF0" . pack('J', 4), 1),
		);
		$bmff = TBMFF::fromString($ftyp . $build(strlen($ftyp) + strlen($build(0)) + 8) . $this->box('mdat', 'AAAA'));
		$bmff->setItemData($bmff->getItem(TBMFFItem::ExifType), 'xy');
		self::assertStringEndsWith($this->box('mdat', "xy\0\0"), $bmff->toBinary());

		self::assertTrue(TBMFFItem::isLocatable(0, TBMFFItem::MaxAddress, TBMFFItem::MaxAddress));
		self::assertFalse(TBMFFItem::isLocatable(TBMFFItem::MaxAddress + 1, 0, 0));
		self::assertFalse(TBMFFItem::isLocatable(0, 0, -1));
	}

	public function testAnItemThatCannotBeRepointedThrows(): void
	{
		$bmff = TBMFF::fromString($this->heif());
		$fresh = new TBMFFItem(9, TBMFFItem::ExifType);   // never located, so not writable
		$this->expectException(TIOException::class);
		$bmff->setItemData($fresh, 'data');
	}

	public function testWritingWithoutAnIlocThrows(): void
	{
		$bmff = TBMFF::fromString($this->heif());
		$item = $bmff->getItem(TBMFFItem::ExifType);
		self::assertNotNull($item);
		$bmff->setBoxes([new TBMFFFileBox('ftyp', 'heic' . pack('N', 0) . 'heic')]);
		$this->expectException(TIOException::class);
		$bmff->setItemData($item, 'data');
	}

	public function testALocationThatWouldNotFitItsFieldsThrows(): void
	{
		// A one-byte length field cannot hold a payload of 300 bytes.
		$data = 'x';
		$ftyp = $this->ftyp();
		$narrow = fn (int $base) => $this->meta(
			$this->iinf($this->infe(1, TBMFFItem::ExifType)),
			$this->fullBox('iloc', chr(0x41) . chr(0x40) . pack('n', 1)
				. pack('n', 1) . pack('n', 0) . pack('N', $base) . pack('n', 1) . pack('N', 0) . chr(strlen($data))),
		);
		$bytes = $ftyp . $narrow(strlen($ftyp) + strlen($narrow(0)) + 8) . $this->box('mdat', $data);
		$bmff = TBMFF::fromString($bytes);
		$item = $bmff->getItem(TBMFFItem::ExifType);
		self::assertNotNull($item);
		self::assertSame('x', $bmff->getItemData($item));

		$this->expectException(TIOException::class);
		$bmff->setItemData($item, str_repeat('y', 300));
	}

	//
	// ─── EXIF ────────────────────────────────────────────────────────────────
	//

	public function testExifRoundTripsThroughItsItem(): void
	{
		$bmff = TBMFF::fromString($this->heif());
		self::assertNull($bmff->getEXIF()?->getValueByName('Artist'), 'the stub TIFF carries no tags yet');

		$bmff->setEXIF($this->exif());
		$round = TBMFF::fromString($bmff->toBinary());
		self::assertSame('A. Photographer', $round->getEXIF()?->getValueByName('Artist'));
		self::assertTrue($round->hasEXIF());
	}

	public function testANonZeroTiffOffsetIsHonoured(): void
	{
		$tiff = $this->exif('Offset Photographer')->toBinary();
		$bmff = TBMFF::fromString($this->heif(TBMFFItem::ExifType, pack('N', 3) . 'pad' . $tiff));
		self::assertSame('Offset Photographer', $bmff->getEXIF()?->getValueByName('Artist'));
	}

	public function testUnreadableExifReadsAsAbsent(): void
	{
		self::assertNull(TBMFF::fromString($this->heif(TBMFFItem::ExifType, 'ab'))->getEXIF());
		self::assertNull(TBMFF::fromString($this->heif(TBMFFItem::ExifType, pack('N', 0)))->getEXIF());
		self::assertNull(TBMFF::fromString($this->heif(TBMFFItem::ExifType, pack('N', 0) . 'garbage'))->getEXIF());
	}

	public function testExifOnAMovieIsRefusedRatherThanDropped(): void
	{
		// A movie has a meta box but its item locations cannot be corrected, so no item can
		// be added to it.
		$bmff = TBMFF::fromString($this->movie());
		self::assertNull($bmff->getEXIF());
		$bmff->setEXIF(null);   // clearing what is not there is a no-op
		$this->expectException(TIOException::class);
		$bmff->setEXIF($this->exif());
	}

	public function testExifCreatesItsItemWhenTheFileHasNone(): void
	{
		$bytes = $this->heifWithProperties([$this->box('ispe', str_repeat("\0", 12))]);
		$bmff = TBMFF::fromString($bytes);
		$image = $bmff->getItems()[0];
		$pixels = $bmff->getItemData($image);
		self::assertNull($bmff->getEXIF());

		$bmff->setEXIF($this->exif());
		$round = TBMFF::fromString($bmff->toBinary());

		self::assertSame('A. Photographer', $round->getEXIF()?->getValueByName('Artist'));
		self::assertCount(2, $round->getItems(), 'the Exif item joined the picture');
		self::assertSame($pixels, $round->getItemData($round->getItemById($image->getId())), 'the picture is intact');

		// The new item says it describes the picture, which is how a reader finds it.
		$cdsc = $round->getBox('meta')?->getChild('iref')?->getChild('cdsc');
		self::assertNotNull($cdsc);
		self::assertSame(
			bin2hex(pack('n', $image->getId() + 1) . pack('n', 1) . pack('n', $image->getId())),
			bin2hex($cdsc->getPayload()),
		);
	}

	public function testAnItemIsAddedWithItsDescriptionLocationAndReference(): void
	{
		$bytes = $this->heifWithProperties([$this->box('ispe', str_repeat("\0", 12))]);
		$bmff = TBMFF::fromString($bytes);
		$image = $bmff->getItems()[0];

		$item = $bmff->addItem('mime', 'some bytes', 'note', 'text/plain');
		self::assertSame(2, $item->getId(), 'the id is the next one free');
		self::assertSame('mime', $item->getType());

		$round = TBMFF::fromString($bmff->toBinary());
		$added = $round->getItemById(2);
		self::assertNotNull($added);
		self::assertSame('note', $added->getName());
		self::assertSame('text/plain', $added->getContentType());
		self::assertSame('some bytes', $round->getItemData($added));
		self::assertSame($bmff->getItemData($image), $round->getItemData($round->getItemById(1)));
	}

	public function testAnItemThatItsEntryCannotDescribeIsRefused(): void
	{
		// The entry holds its fields one after the other: a type of five characters and a
		// zero inside a name each moved what follows into the next field, and a content type
		// given to an item that has none was dropped without a word.
		$file = TBMFF::fromString($bytes = $this->heif());
		$refused = 0;
		foreach ([['abcde'], ['abc'], ['mime', "n\0m", 'text/plain'], ['mime', 'name', "text\0"], ['hvc1', "a\0"], ['hvc1', '', 'image/x']] as $case) {
			try {
				$file->addItem($case[0], 'data', $case[1] ?? '', $case[2] ?? '');
			} catch (TInvalidDataValueException $e) {
				$refused++;
			}
		}
		self::assertSame(6, $refused);
		self::assertSame($bytes, $file->toBinary());
	}

	public function testAnItemCanBeAddedWhenTheFileHasNoItemTables(): void
	{
		// A meta box with only a primary item: iinf, iloc and iref are all created.
		$bytes = $this->ftyp() . $this->meta($this->fullBox('pitm', pack('n', 1)));
		$bmff = TBMFF::fromString($bytes);
		self::assertSame([], $bmff->getItems());

		$item = $bmff->addItem(TBMFFItem::ExifType, pack('N', 0) . $this->exif()->toBinary(), 'Exif');
		self::assertSame(1, $item->getId());

		$round = TBMFF::fromString($bmff->toBinary());
		self::assertSame('A. Photographer', $round->getEXIF()?->getValueByName('Artist'));
		self::assertNotNull($round->getBox('meta')?->getChild('iinf'));
		self::assertNotNull($round->getBox('meta')?->getChild('iloc'));
		self::assertNull($round->getBox('meta')?->getChild('iref'), 'the new item is the primary one, so it describes nothing');
	}

	public function testAWiderItemInfoCountIsKept(): void
	{
		// An iinf of version 1 counts its entries in four bytes rather than two.
		$data = 'item bytes';
		$ftyp = $this->ftyp();
		$build = fn (int $base) => $this->meta(
			$this->fullBox('iinf', pack('N', 1) . $this->infe(1, 'hvc1'), 1),
			$this->iloc([[1, $base, 0, strlen($data)]]),
			$this->fullBox('pitm', pack('n', 1)),
		);
		$bytes = $ftyp . $build(strlen($ftyp) + strlen($build(0)) + 8) . $this->box('mdat', $data);

		$bmff = TBMFF::fromString($bytes);
		$bmff->addItem('mime', 'x', 'n', 'text/plain');
		$round = TBMFF::fromString($bmff->toBinary());
		self::assertCount(2, $round->getItems());
		self::assertSame(1, ord(substr((string) $round->getBox('meta')?->getChild('iinf')?->getPayload(), 0, 1)), 'the version is unchanged');
		self::assertSame($data, $round->getItemData($round->getItemById(1)));
	}

	public function testAddingAnItemToAVersionOneLocationTable(): void
	{
		// An iloc of version 1 carries a construction method per entry, so a new entry must too.
		$data = 'item bytes';
		$ftyp = $this->ftyp();
		$build = fn (int $base) => $this->meta(
			$this->iinf($this->infe(1, 'hvc1')),
			$this->fullBox('iloc', chr(0x44) . chr(0x40) . pack('n', 1)
				. pack('n', 1) . pack('n', TBMFFItem::FileConstruction) . pack('n', 0)
				. pack('N', $base) . pack('n', 1) . pack('N', 0) . pack('N', strlen($data)), 1),
			$this->fullBox('pitm', pack('n', 1)),
		);
		$bytes = $ftyp . $build(strlen($ftyp) + strlen($build(0)) + 8) . $this->box('mdat', $data);

		$bmff = TBMFF::fromString($bytes);
		$bmff->addItem(TBMFFItem::ExifType, pack('N', 0) . $this->exif()->toBinary(), 'Exif');
		$round = TBMFF::fromString($bmff->toBinary());

		self::assertSame('A. Photographer', $round->getEXIF()?->getValueByName('Artist'));
		self::assertSame(TBMFFItem::FileConstruction, $round->getItemById(2)?->getConstructionMethod());
		self::assertSame($data, $round->getItemData($round->getItemById(1)), 'the picture is intact');
	}

	public function testAFileWithNoItemIdLeftIsRefused(): void
	{
		// An entry describes its item in sixteen bits, so 65535 is the last usable id: a
		// file that uses it and leaves lower ones free is given the lowest of those, and
		// only one that uses them all is refused.
		$data = 'x';
		$ftyp = $this->ftyp();
		$build = fn (int $base) => $this->meta(
			$this->iinf($this->infe(65535, 'hvc1')),
			$this->iloc([[65535, $base, 0, strlen($data)]]),
			$this->fullBox('pitm', pack('n', 65535)),
		);
		$bytes = $ftyp . $build(strlen($ftyp) + strlen($build(0)) + 8) . $this->box('mdat', $data);

		$bmff = TFullBMFFFile::fromString($bytes);
		self::assertSame(65535, $bmff->getItems()[0]->getId());
		try {
			$bmff->addItem(TBMFFItem::ExifType, 'data');
			self::fail('there is no id left to give');
		} catch (TIOException $e) {
		}
		self::assertSame($bytes, $bmff->toBinary(), 'the refused addition is undone');

		$bmff = TBMFF::fromString($bytes);
		self::assertSame(1, $bmff->addItem(TBMFFItem::ExifType, 'data')->getId());
		self::assertSame(2, $bmff->addItem(TBMFFItem::ExifType, 'more')->getId());
		$round = TBMFF::fromString($bmff->toBinary());
		self::assertSame('data', $round->getItemData($round->getItemById(1)));
		self::assertSame($data, $round->getItemData($round->getItemById(65535)), 'the picture is intact');
	}

	public function testAddingAnItemToAFileWithNoMetaBoxIsRefused(): void
	{
		$bmff = TBMFF::fromString($this->ftyp());
		$this->expectException(TIOException::class);
		$bmff->addItem(TBMFFItem::ExifType, 'data');
	}

	public function testAnAbsentItemIdReadsAsNull(): void
	{
		self::assertNull(TBMFF::fromString($this->heif())->getItemById(99));
	}

	public function testXmpOnAStillBecomesAMimeItem(): void
	{
		$bytes = $this->heifWithProperties([$this->box('ispe', str_repeat("\0", 12))]);
		$bmff = TBMFF::fromString($bytes);

		$xmp = TXMP::blank();
		$xmp->setProperty(TXMP::NS_DC, 'title', 'A Still');
		$bmff->setXMP($xmp);
		$out = $bmff->toBinary();

		self::assertStringNotContainsString('uuid', $out, 'a still uses the item form HEIF defines');
		$round = TBMFF::fromString($out);
		self::assertSame(['A Still'], $round->getXMP()?->getProperty(TXMP::NS_DC, 'title'));
		self::assertTrue($round->getItemById(2)?->getIsXmp());

		// Rewriting goes back through the same item, and clearing empties it.
		$round->setXmpText('<x:xmpmeta>replaced</x:xmpmeta>');
		self::assertSame('<x:xmpmeta>replaced</x:xmpmeta>', TBMFF::fromString($round->toBinary())->getXmpText());
		$round->setXmpText(null);
		self::assertNull(TBMFF::fromString($round->toBinary())->getXmpText());
	}

	public function testClearingExifEmptiesItsItem(): void
	{
		$bmff = TBMFF::fromString($this->heif());
		$bmff->setEXIF($this->exif());
		$bmff->setEXIF(null);
		self::assertNull(TBMFF::fromString($bmff->toBinary())->getEXIF());
	}

	//
	// ─── XMP ─────────────────────────────────────────────────────────────────
	//

	public function testXmpRoundTripsThroughTheAdobeUuidBox(): void
	{
		$bytes = $this->movie();
		$bmff = TBMFF::fromString($bytes);
		self::assertNull($bmff->getXmpText());
		self::assertFalse($bmff->hasXMP());

		$xmp = TXMP::blank();
		$xmp->setProperty(TXMP::NS_DC, 'title', 'A Movie');
		$bmff->setXMP($xmp);
		$out = $bmff->toBinary();
		self::assertSame(strpos($bytes, 'mdat'), strpos($out, 'mdat'), 'the media does not move');

		$round = TBMFF::fromString($out);
		self::assertSame(['A Movie'], $round->getXMP()?->getProperty(TXMP::NS_DC, 'title'));
		self::assertTrue($round->hasXMP());
	}

	public function testRewritingTheUuidBoxKeepsTheFileStillWhenItCan(): void
	{
		$bmff = TBMFF::fromString($this->movie());
		$bmff->setXmpText('12345678');
		$bytes = $bmff->toBinary();

		$same = TBMFF::fromString($bytes);
		$same->setXmpText('abcdefgh');   // identical length: rewritten in place
		self::assertSame(strlen($bytes), strlen($same->toBinary()));
		self::assertStringNotContainsString('free', $same->toBinary());
		self::assertSame('abcdefgh', $same->getXmpText());

		$grown = TBMFF::fromString($bytes);
		$grown->setXmpText('a much longer packet than the slot holds');
		$out = $grown->toBinary();
		self::assertStringContainsString('free', $out, 'the vacated slot is padded');
		self::assertSame('a much longer packet than the slot holds', TBMFF::fromString($out)->getXmpText());
		self::assertSame(strpos($bytes, 'mdat'), strpos($out, 'mdat'));
	}

	public function testABoxIsAddedAheadOfBytesThatNothingInTheFileAddresses(): void
	{
		// No item location table and no track: there is no offset the bytes at the end of the
		// file could be named by, and they stay the end of it.
		$file = TBMFF::fromString($this->ftyp('isom') . $this->box('moov', $this->fullBox('mvhd', str_repeat("\0", 96))) . 'abc');
		$xmp = TXMP::blank();
		$xmp->setProperty(TXMP::NS_DC, 'format', 'video/mp4');
		$file->setXMP($xmp);
		$out = $file->toBinary();
		self::assertStringEndsWith('abc', $out);
		self::assertSame('video/mp4', TBMFF::fromString($out)->getXMP()?->getProperty(TXMP::NS_DC, 'format'));
	}

	public function testAPacketThatHasNoPlaceLeavesTheOneThatWasThere(): void
	{
		// The file ends in bytes that are no box, so nothing is added after the last one: a
		// longer packet was refused, and the packet that was there had been made free space.
		$bytes = $this->movieOfATrack('vide', $this->box('url ', "\0\0\0\1"), $this->box('mp4v', str_repeat("\0", 78))) . $this->box('uuid', TBMFF::XmpUuid . 'a short packet') . "\xFF\xFF\xFF\xF0tail";
		$file = TBMFF::fromString($bytes);
		try {
			$file->setXmpText(str_repeat('x', 500));
			self::fail('a box was added ahead of bytes that something may address');
		} catch (TIOException $e) {
			self::assertStringContainsString('A box cannot be added', $e->getMessage());
		}
		self::assertSame('a short packet', $file->getXmpText());
		self::assertSame($bytes, $file->toBinary());
	}

	public function testASmallerUuidBoxKeepsItsSlot(): void
	{
		$bmff = TBMFF::fromString($this->movie());
		$bmff->setXmpText(str_repeat('x', 40));
		$bytes = $bmff->toBinary();

		$shrunk = TBMFF::fromString($bytes);
		$shrunk->setXmpText(str_repeat('y', 20));   // frees 20 bytes, more than a free box needs
		$out = $shrunk->toBinary();

		self::assertSame(strlen($bytes), strlen($out), 'the file is the same length');
		self::assertSame(strpos($bytes, 'mdat'), strpos($out, 'mdat'));
		$types = array_map(fn ($b) => $b->getType(), $shrunk->getBoxes());
		self::assertSame('uuid', $types[3], 'the box stays where it was');
		self::assertSame('free', $types[4], 'and the remainder is free space');
		self::assertSame(str_repeat('y', 20), TBMFF::fromString($out)->getXmpText());
	}

	public function testAUuidBoxTooLittleSmallerCannotKeepItsSlot(): void
	{
		$bmff = TBMFF::fromString($this->movie());
		$bmff->setXmpText(str_repeat('x', 40));
		$bytes = $bmff->toBinary();

		$shrunk = TBMFF::fromString($bytes);
		$shrunk->setXmpText(str_repeat('y', 36));   // frees only four bytes
		$out = $shrunk->toBinary();

		$types = array_map(fn ($b) => $b->getType(), $shrunk->getBoxes());
		self::assertSame('free', $types[3], 'the old slot is vacated');
		self::assertSame('uuid', $types[count($types) - 1], 'and the box went to the end');
		self::assertSame(str_repeat('y', 36), TBMFF::fromString($out)->getXmpText());
		self::assertSame(strpos($bytes, 'mdat'), strpos($out, 'mdat'));
	}

	public function testAGrownUuidBoxIsWrittenIntoTheFilesOtherFreeSpace(): void
	{
		$bytes = $this->ftyp('isom', 'isom', 'mp41')
			. $this->box('mdat', str_repeat("\x11", 32))
			. $this->box('free', str_repeat("\0", 200))
			. $this->box('moov', $this->box('mvhd', str_repeat("\0", 8)) . $this->box('udta', $this->meta()));
		$bmff = TBMFF::fromString($bytes);
		$bmff->setXmpText('<x:xmpmeta/>');
		$out = $bmff->toBinary();

		self::assertSame(strlen($bytes), strlen($out), 'the free space paid for it');
		self::assertSame(strpos($bytes, 'mdat'), strpos($out, 'mdat'));
		self::assertSame('<x:xmpmeta/>', TBMFF::fromString($out)->getXmpText());
		self::assertSame('uuid', $bmff->getBoxes()[2]->getType(), 'where the free space was');
	}

	public function testAdjacentFreeSpaceIsMergedSoItCanBeUsedTogether(): void
	{
		$bytes = $this->ftyp('isom', 'isom', 'mp41')
			. $this->box('mdat', str_repeat("\x11", 32))
			. $this->box('uuid', TBMFF::XmpUuid . 'short')
			. $this->box('free', str_repeat("\0", 40))
			. $this->box('moov', $this->box('mvhd', str_repeat("\0", 8)));
		$bmff = TBMFF::fromString($bytes);
		// The vacated slot is 29 bytes and the free run beside it 48; neither can take the
		// 60-byte box, but the 77 they make together can.
		$bmff->setXmpText(str_repeat('x', 36));
		$out = $bmff->toBinary();

		self::assertSame(strlen($bytes), strlen($out));
		self::assertSame(str_repeat('x', 36), TBMFF::fromString($out)->getXmpText());
		self::assertSame(strpos($bytes, 'mdat'), strpos($out, 'mdat'));
	}

	public function testFreeSpaceAnItemIsStoredInIsNotWrittenInto(): void
	{
		// A writer that made free space of a box, and left the picture in it, or stored it
		// there: a packet that fitted was written over the picture, and two runs with the
		// picture between them were made one of zeros.
		$still = function (string $free, ?string $iloc = null): string {
			$tables = fn (int $at): string => $this->meta($this->iinf($this->infe(1, 'hvc1')), $iloc ?? $this->iloc([[1, $at + 8, 0, 8]]), $this->fullBox('pitm', pack('n', 1)));
			$ftyp = $this->ftyp();
			return $ftyp . $tables(strlen($ftyp) + strlen($tables(0)) + 608) . $this->box('free', str_repeat("\0", 600)) . $this->box('free', $free) . $this->box('uuid', TBMFF::XmpUuid . str_repeat(' ', 40));
		};
		$bytes = $still(str_pad('PICTURE!', 3000, "\0"));
		$file = TBMFF::fromString($bytes);
		$packet = str_repeat('x', 2000);
		$file->setXmpText($packet);
		$round = TBMFF::fromString($file->toBinary());
		self::assertSame('PICTURE!', $round->getItemData($round->getItemById(1)));
		self::assertSame($packet, $round->getXmpText());
		self::assertSame(strlen($bytes) + 2024, strlen($round->toBinary()), 'it went after the last box');

		// Where the table does not say where everything lies, padding that holds anything may
		// be where an item is stored; padding of zeros is free all the same.
		$cut = $this->fullBox('iloc', "\x44\x40" . pack('n', 9));
		$file = TBMFF::fromString($still(str_pad('PICTURE?', 3000, "\0"), $cut));
		$file->setXmpText($packet);
		self::assertStringContainsString('PICTURE?', $file->toBinary());
		$length = strlen($still(str_repeat("\0", 3000), $cut));
		$file = TBMFF::fromString($still(str_repeat("\0", 3000), $cut));
		$file->setXmpText($packet);
		self::assertSame($length, strlen($file->toBinary()));

		// Nor is it what a movie box grows into, or moves by shrinking.
		$ftyp = $this->ftyp('isom', 'isom');
		$movie = $this->box('moov', $this->box('mvhd', str_repeat("\0", 100)) . $this->box('udta', $this->atom(TBMFF::KeyTitle, 'A title')));
		$tables = fn (int $at): string => $this->meta($this->iinf($this->infe(1, 'hvc1')), $this->iloc([[1, $at + 8, 0, 8]]), $this->fullBox('pitm', pack('n', 1)));
		$build = fn (string $type): string => $ftyp . $tables(strlen($ftyp . $tables(0) . $movie)) . $movie . $this->box($type, str_pad('PICTURE!', 200, "\0"));
		foreach (['free', 'zzzz', 'imda'] as $type) {
			$file = TBMFF::fromString($build($type));
			try {
				$file->setUserDataAtom(TBMFF::KeyTitle, 'A longer title');
				self::fail("$type: the picture was moved");
			} catch (TIOException $e) {
				self::assertStringNotContainsString('was moved', $e->getMessage());
			}
			self::assertSame($build($type), $file->toBinary(), $type);
		}
	}

	public function testRemovingTheUuidBoxLeavesFreeSpaceBehind(): void
	{
		$bmff = TBMFF::fromString($this->movie());
		$bmff->setXmpText('<x:xmpmeta/>');
		$bytes = $bmff->toBinary();

		$dropped = TBMFF::fromString($bytes);
		$dropped->setXMP(null);
		$out = $dropped->toBinary();
		self::assertNull(TBMFF::fromString($out)->getXmpText());
		self::assertStringContainsString('free', $out);
		self::assertSame(strlen($bytes), strlen($out), 'the slot is padded, not removed');
	}

	public function testXmpInAMimeItemIsRewrittenAsAnItem(): void
	{
		$bmff = TBMFF::fromString($this->heif(TBMFFItem::MimeType, '<x:xmpmeta>old</x:xmpmeta>', TBMFFItem::XmpContentType));
		self::assertSame('<x:xmpmeta>old</x:xmpmeta>', $bmff->getXmpText());

		$bmff->setXmpText('<x:xmpmeta>new and longer</x:xmpmeta>');
		$out = $bmff->toBinary();
		self::assertSame('<x:xmpmeta>new and longer</x:xmpmeta>', TBMFF::fromString($out)->getXmpText());
		self::assertStringNotContainsString('uuid', $out, 'an item file keeps using its item');
	}

	public function testUnparsableXmpReadsAsAbsent(): void
	{
		$bmff = TBMFF::fromString($this->movie());
		$bmff->setXmpText('not xmp at all');
		self::assertSame('not xmp at all', $bmff->getXmpText());
		self::assertNull($bmff->getXMP());
	}

	public function testAPacketOfZerosIsNoPacket(): void
	{
		// An item of several extents keeps their lengths when its packet is removed, and is
		// then zeros: they were handed back as the text of a packet, and reported as one
		// that did not parse.
		$packet = TXMP::blank()->toPacketText();
		$length = strlen($packet);
		$iloc = fn (int $at): string => $this->fullBox('iloc', "\x44\x40" . pack('n', 2) . $this->row(1, null, $at, [0, 8]) . $this->row(2, null, $at + 8, [0, 100], [100, $length - 100]));
		$file = TBMFF::fromString($this->still([$this->infe(1, 'hvc1'), $this->infe(2, 'mime', 'XMP', TBMFFItem::XmpContentType)], $iloc, '', 'PICTURE!' . $packet));
		self::assertSame($packet, $file->getXmpText());
		$file->setXmpText(null);
		$round = TBMFF::fromString($file->toBinary());
		self::assertNull($round->getXmpText());
		self::assertFalse($round->hasXMP());
		self::assertSame([], $round->getUnreadData());
	}

	//
	// ─── User data: the two conventions ──────────────────────────────────────
	//

	public function testQuickTimeTextAtomsAreRead(): void
	{
		$bmff = TBMFF::fromString($this->movieWithUserData(
			$this->atom(TBMFF::KeyTitle, 'A Clip') . $this->atom(TBMFF::KeyEncoder, 'Lavf63.1.101'),
		));
		self::assertSame(
			[TBMFF::KeyTitle => 'A Clip', TBMFF::KeyEncoder => 'Lavf63.1.101'],
			$bmff->getUserDataAtoms(),
		);
		self::assertSame('A Clip', $bmff->getUserDataValue(TBMFF::KeyTitle));
		self::assertNull($bmff->getUserDataValue(TBMFF::KeyArtist));
		self::assertSame([], $bmff->getItunesTags());
		self::assertSame([], TBMFF::fromString($this->heif())->getUserDataAtoms(), 'a still has no movie user data');
	}

	public function testATruncatedTextAtomIsSkipped(): void
	{
		$bmff = TBMFF::fromString($this->movieWithUserData($this->box(TBMFF::KeyTitle, 'ab')));
		self::assertSame([], $bmff->getUserDataAtoms());
	}

	public function testItunesTagsAreRead(): void
	{
		$bmff = TBMFF::fromString($this->movieWithUserData($this->fullBox(
			'meta',
			$this->box('hdlr', str_repeat("\0", 8) . 'mdir' . 'appl' . str_repeat("\0", 9))
			. $this->box('ilst', $this->ilstKey(TBMFF::KeyTitle, 'A Clip') . $this->ilstKey(TBMFF::KeyArtist, 'A Director')),
		)));
		self::assertSame([TBMFF::KeyTitle => 'A Clip', TBMFF::KeyArtist => 'A Director'], $bmff->getItunesTags());
		self::assertSame('A Director', $bmff->getUserDataValue(TBMFF::KeyArtist));
		self::assertSame([], $bmff->getUserDataAtoms(), 'the iTunes meta box is not a text atom');
	}

	public function testOnlyTextValuesAreReadFromTheItunesList(): void
	{
		$bmff = TBMFF::fromString($this->movieWithUserData($this->fullBox('meta', $this->box(
			'ilst',
			$this->ilstKey('covr', 'binary cover art', 13)     // 13 is JPEG, not text
			. $this->box('trkn', $this->box('free', 'no data box here'))
			. $this->box('shrt', $this->box('data', 'tiny'))   // too short for a header
			. $this->ilstKey(TBMFF::KeyTitle, 'A Clip'),
		))));
		self::assertSame([TBMFF::KeyTitle => 'A Clip'], $bmff->getItunesTags());
	}

	public function testATextAtomRoundTripsAndKeepsItsLanguage(): void
	{
		$bytes = $this->movieWithUserData($this->atom(TBMFF::KeyTitle, 'Old', 0x15C7));
		$bmff = TBMFF::fromString($bytes);
		$bmff->setUserDataAtom(TBMFF::KeyTitle, 'A considerably longer title');
		$out = $bmff->toBinary();

		self::assertSame('A considerably longer title', TBMFF::fromString($out)->getUserDataAtoms()[TBMFF::KeyTitle]);
		self::assertSame(strpos($bytes, 'mdat'), strpos($out, 'mdat'), 'moov is last, so nothing moves');
		$payload = TBMFF::fromString($out)->getBox('moov')?->getChild('udta')?->getChild(TBMFF::KeyTitle)?->getPayload();
		self::assertSame(0x15C7, (int) unpack('n', substr((string) $payload, 2, 2))[1], 'the language is kept');

		$bmff->setUserDataAtom(TBMFF::KeyTitle, null);
		self::assertSame([], TBMFF::fromString($bmff->toBinary())->getUserDataAtoms());
	}

	public function testTheTextOfA3gppMovieIsReadAndWrittenInItsOwnForm(): void
	{
		// 3GPP gives the title, the author and the rest a version and flags, a language and
		// a text a zero ends (TS 26.244, 8).  Read as QuickTime's form, each was empty, and
		// written in it, no other reader found the text.
		$text = fn (string $type, string $value, int $language = 0x15C7): string => $this->box($type, "\0\0\0\0" . pack('n', $language) . $value);
		$udta = $text('titl', "Title text\0") . $text('albm', "Album\0\x07") . $text('perf', 'no end') . $this->atom('gnre', 'QuickTime') . $this->box('dscp', "\0\0\0\0\0");
		$file = TBMFF::fromString($this->movieWithUserData($udta));
		self::assertSame(['titl' => 'Title text', 'albm' => 'Album', 'perf' => 'no end', 'gnre' => 'QuickTime', 'dscp' => ''], $file->getUserDataAtoms());

		// Each keeps the form, the language and the number of the track it had.
		$file->setUserDataAtom('titl', 'Näw');
		$file->setUserDataAtom('albm', 'Other');
		$file->setUserDataAtom('gnre', 'Still QuickTime');
		$file->setUserDataAtom('cprt', 'new');
		$out = $file->toBinary();
		self::assertStringContainsString($text('titl', "Näw\0"), $out);
		self::assertStringContainsString($text('albm', "Other\0\x07"), $out);
		self::assertStringContainsString($this->atom('gnre', 'Still QuickTime'), $out);
		self::assertStringContainsString($text('cprt', "new\0", TBMFF::UndefinedLanguage), $out, 'a new one is in the form the format gives it');
		$round = TBMFF::fromString($out);
		self::assertSame(['Näw', 'Other', 'new'], [$round->getUserDataAtoms()['titl'], $round->getUserDataAtoms()['albm'], $round->getUserDataAtoms()['cprt']]);
		$round->setUserDataAtom('titl', null);
		self::assertArrayNotHasKey('titl', $round->getUserDataAtoms());

		// In a QuickTime movie a new one is QuickTime's.
		$movie = $this->ftyp('qt  ') . $this->box('moov', $this->box('mvhd', str_repeat("\0", 100)) . $this->box('udta', ''));
		$file = TBMFF::fromString($movie);
		$file->setUserDataAtom('titl', 'Title');
		self::assertStringContainsString($this->atom('titl', 'Title'), $file->toBinary());

		// What a text that a zero ends cannot hold is refused before anything changes, and
		// the length its form does not state is no limit.
		$file = TBMFF::fromString($bytes = $this->movieWithUserData($udta));
		foreach (["a\0b", "\xFFlatin"] as $value) {
			try {
				$file->setUserDataAtom('titl', $value);
				self::fail('text the atom cannot hold was written');
			} catch (TInvalidDataValueException $e) {
				self::assertStringContainsString('"titl"', $e->getMessage());
			}
		}
		self::assertSame($bytes, $file->toBinary());
		$long = str_repeat('x', TBMFF::MaxAtomText + 1);
		$file->setUserDataAtom('titl', $long);
		self::assertTrue(TBMFF::fromString($file->toBinary())->getUserDataAtoms()['titl'] === $long);
	}

	public function testA3gppTextMayBeInUtf16(): void
	{
		TestExtensions::requireIconv();
		$atom = fn (string $text): string => $this->movieWithUserData($this->box('titl', "\0\0\0\0\x15\xC7\xFE\xFF" . $text));
		self::assertSame(['titl' => 'Āb'], TBMFF::fromString($atom("\x01\0\0b\0\0\0x"))->getUserDataAtoms(), 'to the first unit that is zero');
		self::assertSame(['titl' => 'Āb'], TBMFF::fromString($atom("\x01\0\0b\0"))->getUserDataAtoms());
	}

	public function testAn3gppAtomThatIsMoreThanATextIsNotWrittenAsOne(): void
	{
		// A year, a rating, a classification, keywords and a place are records of 3GPP's:
		// each read as an empty text, and a text given to one was written over it in the
		// form of another format.
		$record = fn (string $type, string $value): string => $this->box($type, "\0\0\0\0" . $value);
		$records = ['yrrc' => pack('n', 1999), 'rtng' => "MPAAPG  \x15\xC7text\0", 'clsf' => "vend\0\1\x15\xC7text\0", 'kywd' => "\x15\xC7\1\5word\0", 'loci' => "\x15\xC7name\0\1" . str_repeat("\0", 12) . "earth\0\0"];
		$file = TBMFF::fromString($bytes = $this->movieWithUserData(implode('', array_map($record, array_keys($records), $records))));
		self::assertSame([], $file->getUserDataAtoms());
		foreach (array_keys($records) as $type) {
			foreach (['setUserDataAtom', 'setUserDataValue'] as $setter) {
				try {
					$file->$setter($type, 'text');
					self::fail("a text was written over $type");
				} catch (TInvalidDataValueException $e) {
					self::assertStringContainsString("\"$type\"", $e->getMessage());
				}
			}
		}
		self::assertSame($bytes, $file->toBinary());
		foreach (array_keys($records) as $type) {
			$file->setUserDataAtom($type, null);
			self::assertNull($file->getBox('moov')?->getChild('udta')?->getChild($type));
		}
		// Nor is a new one made as a text, but in a QuickTime movie, whose form it has.
		$file = TBMFF::fromString($quick = $this->ftyp('qt  ') . $this->box('moov', $this->box('mvhd', str_repeat("\0", 100)) . $this->box('udta', $this->atom('kywd', 'old'))));
		self::assertSame(['kywd' => 'old'], $file->getUserDataAtoms());
		$file->setUserDataAtom('kywd', 'new');
		self::assertSame(str_replace('old', 'new', $quick), $file->toBinary());
		$this->expectException(TInvalidDataValueException::class);
		TBMFF::fromString($this->movieWithUserData(''))->setUserDataAtom('kywd', 'text');
	}

	public function testAnAlbumGainsNoTrackNumberItDidNotHave(): void
	{
		// The number is the one byte after the zero that ends the title.  In UTF-16 that zero
		// is two bytes, and the second was taken for a track of zero.
		TestExtensions::requireIconv();
		$album = fn (string $value): string => $this->movieWithUserData($this->box('albm', "\0\0\0\0\x15\xC7" . $value));
		$cases = [["\xFE\xFF\0A\0\0", ''], ["\xFE\xFF\0A\0\0\7", "\7"], ["A\0", ''], ["A\0\7", "\7"], ["A\0\0", "\0"], ['A', '']];
		foreach ($cases as $i => [$value, $track]) {
			$file = TBMFF::fromString($album($value));
			$file->setUserDataAtom('albm', 'New');
			self::assertSame($album("New\0" . $track), $file->toBinary(), "case $i");
		}
	}

	public function testATypeThatNamesNoEntryOfUserDataIsRefused(): void
	{
		// Of another length the type was padded or cut to four and found by no name, and one
		// of a box user data holds beside its text took the whole of that box with it.
		$bytes = $this->movieWithUserData($this->meta($this->box('ilst', $this->ilstKey(TBMFF::KeyTitle, 'A title'))) . $this->atom(TBMFF::KeyArtist, 'An artist'));
		$file = TBMFF::fromString($bytes);
		$taken = [];
		foreach (['ab', 'abcde', '', 'meta', 'uuid', 'free', 'XMP_'] as $type) {
			foreach (['setUserDataAtom', 'setItunesTag', 'setUserDataValue'] as $setter) {
				foreach (['text', null] as $value) {
					try {
						$file->$setter($type, $value);
						$taken[] = "$setter($type)";
					} catch (TInvalidDataValueException $e) {
						$taken = str_contains($e->getMessage(), "\"$type\"") ? $taken : [...$taken, $e->getMessage()];
					}
				}
			}
		}
		self::assertSame([], $taken);
		self::assertSame($bytes, $file->toBinary());
	}

	public function testAnItunesTagRoundTripsAndBuildsTheChainItNeeds(): void
	{
		$bytes = $this->movieWithUserData('');
		$bmff = TBMFF::fromString($bytes);
		self::assertSame([], $bmff->getItunesTags());

		$bmff->setItunesTag(TBMFF::KeyTitle, 'Built From Nothing');
		$out = $bmff->toBinary();
		$round = TBMFF::fromString($out);
		self::assertSame(['mdir'], [substr((string) $round->getBox('moov')?->getChild('udta')?->getChild('meta')?->getChild('hdlr')?->getPayload(), 8, 4)]);
		self::assertSame([TBMFF::KeyTitle => 'Built From Nothing'], $round->getItunesTags());

		$round->setItunesTag(TBMFF::KeyTitle, 'Replaced');
		self::assertSame(['\xA9nam' => 'Replaced'][TBMFF::KeyTitle] ?? 'Replaced', TBMFF::fromString($round->toBinary())->getItunesTags()[TBMFF::KeyTitle]);

		$round->setItunesTag(TBMFF::KeyTitle, null);
		self::assertSame([], TBMFF::fromString($round->toBinary())->getItunesTags());
	}

	public function testTheConventionFollowsTheFileAndThenTheBrand(): void
	{
		// A file already using text atoms keeps using them.
		$atoms = TBMFF::fromString($this->movieWithUserData($this->atom(TBMFF::KeyTitle, 'Old')));
		$atoms->setUserDataValue(TBMFF::KeyTitle, 'New');
		self::assertSame(['\xA9nam' => 'New'][TBMFF::KeyTitle] ?? 'New', $atoms->getUserDataAtoms()[TBMFF::KeyTitle]);
		self::assertSame([], $atoms->getItunesTags());

		// An MP4 with neither gets the iTunes list.
		$mp4 = TBMFF::fromString($this->movieWithUserData(''));
		$mp4->setUserDataValue(TBMFF::KeyTitle, 'Tagged');
		self::assertSame('Tagged', $mp4->getItunesTags()[TBMFF::KeyTitle]);
		self::assertSame([], $mp4->getUserDataAtoms());

		// A QuickTime movie with neither gets a text atom.
		$mov = TBMFF::fromString($this->ftyp('qt  ', 'qt  ') . $this->box('mdat', 'x')
			. $this->box('moov', $this->box('udta', '')));
		$mov->setUserDataValue(TBMFF::KeyTitle, 'Atomised');
		self::assertSame('Atomised', $mov->getUserDataAtoms()[TBMFF::KeyTitle]);
		self::assertSame([], $mov->getItunesTags());
	}

	public function testRemovingAValueClearsBothConventions(): void
	{
		$bmff = TBMFF::fromString($this->movieWithUserData(
			$this->atom(TBMFF::KeyTitle, 'From an atom')
			. $this->fullBox('meta', $this->box('ilst', $this->ilstKey(TBMFF::KeyTitle, 'From a tag'))),
		));
		self::assertSame('From a tag', $bmff->getUserDataValue(TBMFF::KeyTitle), 'the iTunes list is read first');

		$bmff->setUserDataValue(TBMFF::KeyTitle, null);
		$round = TBMFF::fromString($bmff->toBinary());
		self::assertNull($round->getUserDataValue(TBMFF::KeyTitle));
		self::assertSame([], $round->getUserDataAtoms());
		self::assertSame([], $round->getItunesTags());
	}

	public function testAMovieWithoutAUserDataBoxGetsOne(): void
	{
		$bytes = $this->ftyp('isom', 'isom') . $this->box('mdat', 'x')
			. $this->box('moov', $this->box('mvhd', str_repeat("\0", 8)));
		$bmff = TBMFF::fromString($bytes);
		self::assertSame([], $bmff->getUserDataAtoms());

		$bmff->setUserDataAtom(TBMFF::KeyTitle, 'Fresh');
		$round = TBMFF::fromString($bmff->toBinary());
		self::assertSame('Fresh', $round->getUserDataAtoms()[TBMFF::KeyTitle]);
		self::assertNotNull($round->getBox('moov')?->getChild('udta'));
	}

	public function testUserDataOnAFileWithoutAMovieIsRefused(): void
	{
		$this->expectException(TIOException::class);
		TBMFF::fromString($this->heif())->setUserDataValue(TBMFF::KeyTitle, 'nowhere to put this');
	}

	//
	// ─── Resizing the movie without moving the media ─────────────────────────
	//

	public function testAMovieBeforeTheMediaAbsorbsAShrinkIntoItsFreeBox(): void
	{
		$bytes = $this->faststart($this->atom(TBMFF::KeyTitle, 'A long enough title'), 4);
		$bmff = TBMFF::fromString($bytes);
		$bmff->setUserDataValue(TBMFF::KeyTitle, null);
		$out = $bmff->toBinary();

		self::assertNull(TBMFF::fromString($out)->getUserDataValue(TBMFF::KeyTitle));
		self::assertSame(strpos($bytes, 'mdat'), strpos($out, 'mdat'), 'the media does not move');
		self::assertSame(strlen($bytes), strlen($out), 'the free box took up the slack');
	}

	public function testAMovieBeforeTheMediaAbsorbsAGrowthWhenThereIsRoom(): void
	{
		$bytes = $this->faststart($this->atom(TBMFF::KeyTitle, 'Short'), 64);
		$bmff = TBMFF::fromString($bytes);
		$bmff->setUserDataValue(TBMFF::KeyTitle, 'A considerably longer title than before');
		$out = $bmff->toBinary();

		self::assertSame('A considerably longer title than before', TBMFF::fromString($out)->getUserDataValue(TBMFF::KeyTitle));
		self::assertSame(strpos($bytes, 'mdat'), strpos($out, 'mdat'));
		self::assertSame(strlen($bytes), strlen($out));
	}

	public function testAGrowthWithNoRoomIsRefusedAndTheFileIsLeftIntact(): void
	{
		$bytes = $this->faststart($this->atom(TBMFF::KeyTitle, 'Short'), 0);
		$bmff = TBMFF::fromString($bytes);
		try {
			$bmff->setUserDataValue(TBMFF::KeyTitle, 'A considerably longer title than before');
			self::fail('growing the movie past the free box must be refused');
		} catch (TIOException $e) {
		}
		self::assertSame($bytes, $bmff->toBinary(), 'the refused edit is undone, not half-applied');
		self::assertSame('Short', $bmff->getUserDataValue(TBMFF::KeyTitle));
	}

	public function testAGrowthWithNoFreeBoxAtAllIsRefused(): void
	{
		$bytes = $this->ftyp('isom', 'isom') . $this->box('moov', $this->box('udta', $this->atom(TBMFF::KeyTitle, 'S')))
			. $this->box('mdat', str_repeat("\x11", 16));
		$bmff = TBMFF::fromString($bytes);
		$this->expectException(TIOException::class);
		$bmff->setUserDataValue(TBMFF::KeyTitle, 'A much longer title');
	}

	//
	// ─── Carriers the format does not have ───────────────────────────────────
	//

	public function testIptcIsRefusedRatherThanDropped(): void
	{
		$bmff = TBMFF::fromString($this->heif());
		self::assertNull($bmff->getIPTC());
		self::assertFalse($bmff->hasIPTC());
		$bmff->setIPTC(null);
		$this->expectException(TIOException::class);
		$bmff->setIPTC(new TIPTC());
	}

	//
	// ─── The ICC colour property ─────────────────────────────────────────────
	//

	public function testAnIccProfileIsReadFromTheColourProperty(): void
	{
		$profile = str_repeat('P', 64);
		$bmff = TBMFF::fromString($this->heifWithProperties([
			$this->box('ispe', str_repeat("\0", 12)),
			$this->colr(TBMFF::ColourTypeProfile, $profile),
		]));
		self::assertSame($profile, $bmff->getICCProfile());
		self::assertTrue($bmff->hasICCProfile());

		// The restricted form is a profile too.
		$restricted = TBMFF::fromString($this->heifWithProperties([$this->colr(TBMFF::ColourTypeRestrictedProfile, 'rp')]));
		self::assertSame('rp', $restricted->getICCProfile());
	}

	public function testAColourBoxThatOnlyNamesAColourSpaceIsNotAProfile(): void
	{
		// `nclx` states coefficients rather than carrying a profile: the real shape libheif writes.
		$bmff = TBMFF::fromString($this->heifWithProperties([$this->colr('nclx', "\x00\x01\x00\x0d\x00\x06\x80")]));
		self::assertNull($bmff->getICCProfile());
		self::assertFalse($bmff->hasICCProfile());
		self::assertNull(TBMFF::fromString($this->heif())->getICCProfile(), 'and a file with no properties has none');
	}

	public function testAProfileOfTheSameLengthIsWrittenInPlace(): void
	{
		$bytes = $this->heifWithProperties([$this->colr(TBMFF::ColourTypeProfile, str_repeat('P', 64))]);
		$bmff = TBMFF::fromString($bytes);
		$before = $bmff->getItems()[0]->getOffset();

		$bmff->setICCProfile(str_repeat('Q', 64));
		$out = $bmff->toBinary();
		self::assertSame(strlen($bytes), strlen($out), 'nothing changes length');
		self::assertSame($before, TBMFF::fromString($out)->getItems()[0]->getOffset(), 'so nothing moves');
		self::assertSame(str_repeat('Q', 64), TBMFF::fromString($out)->getICCProfile());
	}

	public function testAddingAProfileShiftsTheItemLocationsToMatch(): void
	{
		$bytes = $this->heifWithProperties([$this->box('ispe', str_repeat("\0", 12))]);
		$bmff = TBMFF::fromString($bytes);
		$data = $bmff->getItemData($bmff->getItems()[0]);
		$before = $bmff->getItems()[0]->getOffset();

		$profile = str_repeat('P', 200);
		$bmff->setICCProfile($profile);
		$out = $bmff->toBinary();
		$round = TBMFF::fromString($out);

		self::assertSame($profile, $round->getICCProfile());
		self::assertGreaterThan($before, $round->getItems()[0]->getOffset(), 'the media moved down');
		self::assertSame($data, $round->getItemData($round->getItems()[0]), 'and iloc was corrected to match');
		self::assertSame(strlen($bytes) + 8 + 4 + 200 + 1, strlen($out), 'the colr box plus one association byte');
	}

	public function testReplacingAProfileWithADifferentLengthShiftsTheItems(): void
	{
		$bytes = $this->heifWithProperties([$this->colr(TBMFF::ColourTypeProfile, str_repeat('P', 64))]);
		$bmff = TBMFF::fromString($bytes);
		$data = $bmff->getItemData($bmff->getItems()[0]);

		$bmff->setICCProfile(str_repeat('Q', 200));   // longer, so meta grows and the media moves
		$round = TBMFF::fromString($bmff->toBinary());

		self::assertSame(str_repeat('Q', 200), $round->getICCProfile());
		self::assertSame($data, $round->getItemData($round->getItems()[0]), 'iloc was corrected');
		self::assertSame(strlen($bytes) + 136, strlen($bmff->toBinary()), 'exactly the profile difference');
	}

	public function testRemovingAProfileWithNoAssociationBox(): void
	{
		// An ipco holding the profile but no ipma to repair.
		$data = 'item bytes';
		$ftyp = $this->ftyp();
		$iprp = $this->box('iprp', $this->box('ipco', $this->colr(TBMFF::ColourTypeProfile, 'gone')));
		$build = fn (int $base) => $this->meta(
			$this->iinf($this->infe(1, 'hvc1')),
			$this->iloc([[1, $base, 0, strlen($data)]]),
			$this->fullBox('pitm', pack('n', 1)),
			$iprp,
		);
		$bytes = $ftyp . $build(strlen($ftyp) + strlen($build(0)) + 8) . $this->box('mdat', $data);

		$bmff = TBMFF::fromString($bytes);
		self::assertSame('gone', $bmff->getICCProfile());
		$bmff->setICCProfile(null);
		$round = TBMFF::fromString($bmff->toBinary());
		self::assertNull($round->getICCProfile());
		self::assertSame($data, $round->getItemData($round->getItems()[0]));
	}

	public function testAFileWithNoItemLocationsNeedsNoCorrection(): void
	{
		$bytes = $this->ftyp() . $this->meta(
			$this->iinf($this->infe(1, 'hvc1')),
			$this->fullBox('pitm', pack('n', 1)),
			$this->box('iprp', $this->box('ipco', '')),
		);
		$bmff = TBMFF::fromString($bytes);
		$bmff->setICCProfile('a profile');
		self::assertSame('a profile', TBMFF::fromString($bmff->toBinary())->getICCProfile());
	}

	//
	// ─── Trading with the padding property, so nothing moves ─────────────────
	//

	public function testAShorterProfileKeepsItsSlotAndPadsTheRemainder(): void
	{
		$bytes = $this->heifWithProperties([$this->colr(TBMFF::ColourTypeProfile, str_repeat('P', 64))]);
		$bmff = TBMFF::fromString($bytes);
		$data = $bmff->getItemData($bmff->getItems()[0]);

		$bmff->setICCProfile(str_repeat('Q', 20));   // frees 44 bytes, plenty for a free box
		$out = $bmff->toBinary();

		self::assertSame(strlen($bytes), strlen($out), 'the file is the same length');
		$round = TBMFF::fromString($out);
		self::assertSame(str_repeat('Q', 20), $round->getICCProfile());
		self::assertSame($data, $round->getItemData($round->getItems()[0]), 'the media never moved');
		$ipco = $round->getBox('meta')?->getChild('iprp')?->getChild('ipco');
		self::assertSame(['colr', 'free'], array_map(fn ($p) => $p->getType(), $ipco?->getChildren() ?? []));
	}

	public function testAShorterProfileWithTooLittleFreedCannotKeepItsSlot(): void
	{
		// Freeing four bytes leaves nowhere to put a padding property, so the container resizes.
		$bytes = $this->heifWithProperties([$this->colr(TBMFF::ColourTypeProfile, str_repeat('P', 64))]);
		$bmff = TBMFF::fromString($bytes);
		$bmff->setICCProfile(str_repeat('Q', 60));
		$out = $bmff->toBinary();

		self::assertSame(strlen($bytes) - 4, strlen($out), 'the container shrank instead');
		$round = TBMFF::fromString($out);
		self::assertSame(str_repeat('Q', 60), $round->getICCProfile());
		self::assertSame(['colr'], array_map(fn ($p) => $p->getType(), $round->getBox('meta')?->getChild('iprp')?->getChild('ipco')?->getChildren() ?? []));
	}

	public function testAProfileGrowsBackIntoThePaddingItLeft(): void
	{
		$bytes = $this->heifWithProperties([$this->colr(TBMFF::ColourTypeProfile, str_repeat('P', 64))]);
		$shrunk = TBMFF::fromString($bytes);
		$shrunk->setICCProfile(str_repeat('Q', 20));
		$withPadding = $shrunk->toBinary();

		$grown = TBMFF::fromString($withPadding);
		$grown->setICCProfile(str_repeat('R', 50));   // takes 30 bytes back from the padding
		$out = $grown->toBinary();

		self::assertSame(strlen($withPadding), strlen($out), 'still the same length');
		self::assertSame(str_repeat('R', 50), TBMFF::fromString($out)->getICCProfile());

		// Growing by exactly the padding's whole length removes it outright.
		$exact = TBMFF::fromString($withPadding);
		$exact->setICCProfile(str_repeat('S', 20 + 36 + 8));
		$out = $exact->toBinary();
		self::assertSame(strlen($withPadding), strlen($out));
		self::assertSame(['colr'], array_map(fn ($p) => $p->getType(), TBMFF::fromString($out)->getBox('meta')?->getChild('iprp')?->getChild('ipco')?->getChildren() ?? []));
	}

	public function testShrinkingAgainJustGrowsThePaddingThatIsAlreadyThere(): void
	{
		$bytes = $this->heifWithProperties([$this->colr(TBMFF::ColourTypeProfile, str_repeat('P', 64))]);
		$first = TBMFF::fromString($bytes);
		$first->setICCProfile(str_repeat('Q', 40));
		$withPadding = $first->toBinary();

		$second = TBMFF::fromString($withPadding);
		$second->setICCProfile(str_repeat('R', 10));   // no minimum this time: the padding just grows
		$out = $second->toBinary();

		self::assertSame(strlen($withPadding), strlen($out));
		$round = TBMFF::fromString($out);
		self::assertSame(str_repeat('R', 10), $round->getICCProfile());
		self::assertSame(['colr', 'free'], array_map(fn ($p) => $p->getType(), $round->getBox('meta')?->getChild('iprp')?->getChild('ipco')?->getChildren() ?? []));

		// Even a two-byte shortfall works once there is padding to put it in.
		$third = TBMFF::fromString($out);
		$third->setICCProfile(str_repeat('S', 8));
		self::assertSame(strlen($out), strlen($third->toBinary()));
	}

	public function testAProfileTooBigForThePaddingResizesInstead(): void
	{
		$bytes = $this->heifWithProperties([$this->colr(TBMFF::ColourTypeProfile, str_repeat('P', 64))]);
		$shrunk = TBMFF::fromString($bytes);
		$shrunk->setICCProfile(str_repeat('Q', 20));
		$withPadding = $shrunk->toBinary();

		$grown = TBMFF::fromString($withPadding);
		$grown->setICCProfile(str_repeat('R', 400));
		$out = $grown->toBinary();
		self::assertGreaterThan(strlen($withPadding), strlen($out), 'the container had to grow');
		self::assertSame(str_repeat('R', 400), TBMFF::fromString($out)->getICCProfile());
	}

	public function testAProfileIsAddedIntoExistingPaddingWithoutResizing(): void
	{
		// A container that already carries padding can take a profile out of it.
		$bytes = $this->heifWithProperties([
			$this->box('ispe', str_repeat("\0", 12)),
			$this->box('free', str_repeat("\0", 60)),
		]);
		$bmff = TBMFF::fromString($bytes);
		$data = $bmff->getItemData($bmff->getItems()[0]);

		$bmff->setICCProfile(str_repeat('P', 40));
		$out = $bmff->toBinary();

		self::assertSame(strlen($bytes), strlen($out), 'the padding paid for it');
		$round = TBMFF::fromString($out);
		self::assertSame(str_repeat('P', 40), $round->getICCProfile());
		self::assertSame($data, $round->getItemData($round->getItems()[0]));
		self::assertSame(
			['ispe', 'colr', 'free'],
			array_map(fn ($p) => $p->getType(), $round->getBox('meta')?->getChild('iprp')?->getChild('ipco')?->getChildren() ?? []),
			'the new property goes before the padding, so the padding stays last',
		);
		// ispe keeps index 1 and the new colr takes index 2.
		self::assertStringContainsString(chr(1) . chr(2), (string) $round->getBox('meta')?->getChild('iprp')?->getChild('ipma')?->getPayload());
	}

	public function testPaddingThatIsNotLastIsNotTradedWith(): void
	{
		// A free box in the middle holds an index the associations count past, so it is left
		// alone and the container resizes instead.
		$bytes = $this->heifWithProperties([
			$this->box('free', str_repeat("\0", 60)),
			$this->box('ispe', str_repeat("\0", 12)),
		]);
		$bmff = TBMFF::fromString($bytes);
		$bmff->setICCProfile(str_repeat('P', 40));
		$out = $bmff->toBinary();

		self::assertGreaterThan(strlen($bytes), strlen($out), 'the middle padding was not touched');
		self::assertSame(str_repeat('P', 40), TBMFF::fromString($out)->getICCProfile());
	}

	public function testAddingIntoPaddingStillNeedsAPrimaryItem(): void
	{
		$bytes = $this->ftyp() . $this->meta(
			$this->box('iprp', $this->box('ipco', $this->box('free', str_repeat("\0", 60)))),
		);
		$bmff = TBMFF::fromString($bytes);
		try {
			$bmff->setICCProfile(str_repeat('P', 40));
			self::fail('there is nothing to associate the profile with');
		} catch (TIOException $e) {
		}
		self::assertSame($bytes, $bmff->toBinary(), 'the refused write is undone');
	}

	public function testRemovingAProfileWhenThereIsNoAssociationBox(): void
	{
		$data = 'item bytes';
		$ftyp = $this->ftyp();
		$iprp = $this->box('iprp', $this->box('ipco', $this->colr(TBMFF::ColourTypeProfile, 'gone')));
		$build = fn (int $base) => $this->meta(
			$this->iinf($this->infe(1, 'hvc1')),
			$this->iloc([[1, $base, 0, strlen($data)]]),
			$this->fullBox('pitm', pack('n', 1)),
			$iprp,
		);
		$bytes = $ftyp . $build(strlen($ftyp) + strlen($build(0)) + 8) . $this->box('mdat', $data);

		$bmff = TBMFF::fromString($bytes);
		$bmff->setICCProfile(null);
		$out = $bmff->toBinary();
		self::assertSame(strlen($bytes), strlen($out), 'nothing to disassociate, so nothing changes length');
		self::assertNull(TBMFF::fromString($out)->getICCProfile());
		self::assertSame($data, TBMFF::fromString($out)->getItemData(TBMFF::fromString($out)->getItems()[0]));
	}

	public function testRemovingAProfileThatIsNotThereWithNoProperties(): void
	{
		$bytes = $this->heif();
		$bmff = TBMFF::fromString($bytes);
		$bmff->setICCProfile(null);
		self::assertSame($bytes, $bmff->toBinary());
	}

	public function testAddingAProfileAssociatesItNonEssentially(): void
	{
		$bmff = TBMFF::fromString($this->heifWithProperties([$this->box('ispe', str_repeat("\0", 12))]));
		$bmff->setICCProfile('profile');
		$ipma = TBMFF::fromString($bmff->toBinary())->getBox('meta')?->getChild('iprp')?->getChild('ipma');
		self::assertNotNull($ipma);

		// version 0, flags 0, one entry for item 1 with ispe (1) and the new colr (2).
		self::assertSame(
			bin2hex(chr(0) . "\x00\x00\x00" . pack('N', 1) . pack('n', 1) . chr(2) . chr(1) . chr(2)),
			bin2hex($ipma->getPayload()),
		);
	}

	public function testRemovingAProfileKeepsEveryPropertyIndex(): void
	{
		$bytes = $this->heifWithProperties(
			[$this->box('ispe', str_repeat("\0", 12)), $this->colr(TBMFF::ColourTypeProfile, 'gone'), $this->box('pixi', 'xx')],
			$this->ipma(1, [[true, 1], [false, 2], [false, 3]]),
		);
		$bmff = TBMFF::fromString($bytes);
		$data = $bmff->getItemData($bmff->getItems()[0]);

		$bmff->setICCProfile(null);
		$out = $bmff->toBinary();
		$round = TBMFF::fromString($out);

		self::assertNull($round->getICCProfile());
		self::assertSame($data, $round->getItemData($round->getItems()[0]), 'the item still resolves');
		self::assertSame(strlen($bytes), strlen($out), 'and the file is the same length, so nothing moved');

		// The profile's slot becomes padding, so `pixi` keeps index 3 and nothing renumbers.
		$ipco = $round->getBox('meta')?->getChild('iprp')?->getChild('ipco');
		self::assertSame(['ispe', 'free', 'pixi'], array_map(fn ($p) => $p->getType(), $ipco?->getChildren() ?? []));
		$ipma = $round->getBox('meta')?->getChild('iprp')?->getChild('ipma');
		self::assertSame(
			bin2hex(chr(0) . "\x00\x00\x00" . pack('N', 1) . pack('n', 1) . chr(2) . chr(0x81) . chr(3)),
			bin2hex((string) $ipma?->getPayload()),
			'only the association naming the profile is gone',
		);
	}

	public function testRemovingAProfileThatIsNotThereChangesNothing(): void
	{
		$bytes = $this->heifWithProperties([$this->box('ispe', str_repeat("\0", 12))]);
		$bmff = TBMFF::fromString($bytes);
		$bmff->setICCProfile(null);
		self::assertSame($bytes, $bmff->toBinary());
	}

	public function testWideAssociationFormsAreReadAndWritten(): void
	{
		// version 1 widens the item id to 32 bits, flags bit 0 widens the index to 15.
		$bytes = $this->heifWithProperties(
			[$this->box('ispe', str_repeat("\0", 12))],
			$this->ipma(1, [[true, 1]], 1, 1),
		);
		$bmff = TBMFF::fromString($bytes);
		$bmff->setICCProfile('profile');
		$ipma = TBMFF::fromString($bmff->toBinary())->getBox('meta')?->getChild('iprp')?->getChild('ipma');
		self::assertSame(
			bin2hex(chr(1) . "\x00\x00\x01" . pack('N', 1) . pack('N', 1) . chr(2) . pack('n', 0x8001) . pack('n', 2)),
			bin2hex((string) $ipma?->getPayload()),
		);
	}

	public function testAProfileIsRefusedWhenTheFileIsNotAStill(): void
	{
		// A movie's stco and fragment offsets address the file too, and are not rewritten.
		// The properties are present, so the refusal really is about the movie box.
		$bytes = $this->ftyp('isom', 'isom')
			. $this->meta(
				$this->iinf($this->infe(1, 'hvc1')),
				$this->iloc([[1, 200, 0, 5]]),
				$this->fullBox('pitm', pack('n', 1)),
				$this->box('iprp', $this->box('ipco', $this->box('ispe', str_repeat("\0", 12))) . $this->ipma(1, [[false, 1]])),
			)
			. $this->box('moov', $this->box('mvhd', str_repeat("\0", 8))) . $this->box('mdat', 'media');
		$bmff = TBMFF::fromString($bytes);
		self::assertNotNull($bmff->getBox('meta')?->getChild('iprp'), 'the properties are there to write into');

		try {
			$bmff->setICCProfile('profile');
			self::fail('a movie must be refused');
		} catch (TIOException $e) {
		}
		self::assertSame($bytes, $bmff->toBinary(), 'the refused edit is undone');
	}

	public function testAProfileIsRefusedWithNoMetaBoxAtAll(): void
	{
		$bmff = TBMFF::fromString($this->ftyp());
		$this->expectException(TIOException::class);
		$bmff->setICCProfile('profile');
	}

	public function testAProfileIsRefusedWithNoPrimaryItem(): void
	{
		// A meta box with properties but nothing to associate the profile with.
		$bytes = $this->ftyp() . $this->meta($this->box('iprp', $this->box('ipco', '')));
		$bmff = TBMFF::fromString($bytes);
		try {
			$bmff->setICCProfile('profile');
			self::fail('a file with no primary item must be refused');
		} catch (TIOException $e) {
		}
		self::assertSame($bytes, $bmff->toBinary(), 'the refused edit is undone, not half-applied');
	}

	public function testThePropertyTreeIsBuiltWhenTheFileHasNone(): void
	{
		// A still with a primary item but no iprp at all: both it and ipco are created.
		$data = 'item bytes';
		$ftyp = $this->ftyp();
		$build = fn (int $base) => $this->meta(
			$this->iinf($this->infe(1, 'hvc1')),
			$this->iloc([[1, $base, 0, strlen($data)]]),
			$this->fullBox('pitm', pack('n', 1)),
		);
		$bytes = $ftyp . $build(strlen($ftyp) + strlen($build(0)) + 8) . $this->box('mdat', $data);

		$bmff = TBMFF::fromString($bytes);
		$bmff->setICCProfile('a profile');
		$round = TBMFF::fromString($bmff->toBinary());

		self::assertSame('a profile', $round->getICCProfile());
		self::assertSame($data, $round->getItemData($round->getItems()[0]), 'the item still resolves');
		$iprp = $round->getBox('meta')?->getChild('iprp');
		self::assertNotNull($iprp?->getChild('ipco'));
		self::assertNotNull($iprp?->getChild('ipma'), 'the association box is created too');
	}

	public function testAnItemInIdatIsNotShifted(): void
	{
		// An idat item's offset is relative to that box, so a resize must leave it alone.
		$ftyp = $this->ftyp();
		$build = fn () => $this->meta(
			$this->iinf($this->infe(1, 'hvc1')),
			$this->box('idat', 'XXhello'),
			$this->fullBox('iloc', chr(0x44) . chr(0x40) . pack('n', 1)
				. pack('n', 1) . pack('n', 1) . pack('n', 0) . pack('N', 0) . pack('n', 1) . pack('N', 2) . pack('N', 5), 1),
			$this->fullBox('pitm', pack('n', 1)),
			$this->box('iprp', $this->box('ipco', '') . $this->ipma(1, [])),
		);
		$bmff = TBMFF::fromString($ftyp . $build());
		$bmff->setICCProfile('a profile');
		$round = TBMFF::fromString($bmff->toBinary());

		self::assertSame('a profile', $round->getICCProfile());
		self::assertSame('hello', $round->getItemData($round->getItems()[0]), 'the idat item is untouched');
	}

	public function testAShiftThatWouldNotFitIsRefused(): void
	{
		// A one-byte base offset cannot hold the address after a 200-byte profile is added.
		$ftyp = $this->ftyp();
		$build = fn () => $this->meta(
			$this->iinf($this->infe(1, 'hvc1')),
			$this->fullBox('iloc', chr(0x44) . chr(0x10) . pack('n', 1)
				. pack('n', 1) . pack('n', 0) . chr(250) . pack('n', 1) . pack('N', 0) . pack('N', 4)),
			$this->fullBox('pitm', pack('n', 1)),
			$this->box('iprp', $this->box('ipco', '') . $this->ipma(1, [])),
		);
		$bytes = $ftyp . $build() . $this->box('mdat', 'data');
		$bmff = TBMFF::fromString($bytes);
		try {
			$bmff->setICCProfile(str_repeat('P', 200));
			self::fail('a location that cannot record the move must be refused');
		} catch (TIOException $e) {
		}
		self::assertSame($bytes, $bmff->toBinary(), 'the refused edit is undone');
	}

	public function testAMultiExtentItemCannotBeShifted(): void
	{
		$item = new TBMFFItem(1, 'hvc1');
		$item->setLocation(TBMFFItem::FileConstruction, 0, 4, 4, 100, 10, 8, 4, 12, 4, false);
		self::assertFalse($item->canShift(8), 'a split item has no single location to move');
	}

	public function testAssociationsForOtherItemsAreLeftAlone(): void
	{
		$properties = [$this->box('ispe', str_repeat("\0", 12))];
		$ipma = $this->box('ipma', chr(0) . "\x00\x00\x00" . pack('N', 2)
			. pack('n', 7) . chr(1) . chr(1)          // a different item comes first
			. pack('n', 1) . chr(1) . chr(1));
		$bmff = TBMFF::fromString($this->heifWithProperties($properties, $ipma));
		$bmff->setICCProfile('p');

		[, , $entries] = (function (TBMFF $b) {
			$read = new ReflectionMethod($b, 'readAssociations');
			$ipma = $b->getBox('meta')?->getChild('iprp')?->getChild('ipma');
			return $read->invoke($b, (string) $ipma?->getPayload());
		})(TBMFF::fromString($bmff->toBinary()));

		self::assertSame(7, $entries[0][0]);
		self::assertCount(1, $entries[0][1], 'the other item gains nothing');
		self::assertCount(2, $entries[1][1], 'the primary item gains the colour property');
	}

	public function testAnItemHasOneEntryInAllTheAssociationBoxes(): void
	{
		// The primary item's entry is in the second of two tables: given another in the
		// first, a reader took that for all the item has, and lost how it is decoded.
		$tables = $this->fullBox('ipma', pack('N', 1) . pack('n', 7) . "\x01\x01") . $this->ipma(1, [[true, 1]], 1);
		$bytes = $this->heifWithProperties([$this->box('ispe', str_repeat("\0", 12))], $tables);
		$file = TBMFF::fromString($bytes);
		$data = $file->getItemData($file->getItemById(1));
		$file->setICCProfile('0123456789');
		$round = TBMFF::fromString($file->toBinary());
		$left = array_map(static fn ($box): string => bin2hex(substr($box->getPayload(), 8)), array_slice($round->getBox('meta')->getChild('iprp')->getChildren(), 1));
		self::assertSame(['0007' . '0101', '00000001' . '028102'], $left);
		self::assertSame('0123456789', $round->getICCProfile());
		self::assertSame($data, $round->getItemData($round->getItemById(1)));

		// Taken out again, the slack of both tables is made up and nothing has moved.
		$length = strlen($round->toBinary());
		$round->setICCProfile(null);
		self::assertSame($length, strlen($round->toBinary()));
		self::assertNull(TBMFF::fromString($round->toBinary())->getICCProfile());
		self::assertSame($data, $round->getItemData($round->getItemById(1)));
	}

	public function testTheProfileOfAnotherPictureIsNotTheFilesOwn(): void
	{
		// Each picture may have a profile of its own.  The file's is the primary picture's:
		// the first in the file was read as it, and a profile set was written over another's.
		$colr = fn (string $profile): string => $this->colr(TBMFF::ColourTypeProfile, $profile);
		$still = fn (string $associations, string $references = '', string $more = ''): string => $this->still(
			[$this->infe(1, 'grid'), $this->infe(2, 'hvc1'), $this->infe(3, 'hvc1')],
			fn (int $at): string => $this->iloc([[1, $at, 0, 4], [2, $at, 4, 4], [3, $at, 8, 4]]),
			$references,
			'ONE!TWO!THR!',
			$this->box('iprp', $this->box('ipco', $colr('second') . $colr('third.') . $more) . $this->fullBox('ipma', $associations))
		);
		$profile = static fn (TBMFF $file, int $i): string => substr($file->getBox('meta')->getChild('iprp')->getChild('ipco')->getChildren()[$i]->getPayload(), 4);
		$ofOthers = pack('N', 2) . pack('n', 2) . "\x01\x01" . pack('n', 3) . "\x01\x02";

		$file = TBMFF::fromString($still($ofOthers));
		self::assertNull($file->getICCProfile());
		$file->setICCProfile(null);
		self::assertSame($still($ofOthers), $file->toBinary(), 'there is none to remove');
		$file->setICCProfile('of the first');
		$round = TBMFF::fromString($file->toBinary());
		self::assertSame(['second', 'third.', 'of the first'], [$profile($round, 0), $profile($round, 1), $round->getICCProfile()]);
		$round->setICCProfile(null);
		self::assertSame(['second', 'third.', null], [$profile($round, 0), $profile($round, 1), $round->getICCProfile()]);

		// The tiles a grid is made of say what its colors are, the nearest first, however the
		// references go round; and removed, all of them go.
		$tiles = $this->reference('dimg', 1, 3, 1) . $this->reference('dimg', 3, 2, 3);
		$file = TBMFF::fromString($still($ofOthers, $tiles));
		self::assertSame('third.', $file->getICCProfile());
		$file->setICCProfile('THIRD.');
		self::assertSame(['second', 'THIRD.'], [$profile($file, 0), $profile($file, 1)]);
		$file->setICCProfile(null);
		self::assertNull($file->getICCProfile());
		self::assertSame([], array_filter($file->getBox('meta')->getChild('iprp')->getChild('ipco')->getChildren(), static fn ($box): bool => $box->getType() === 'colr'));

		// One no item is associated with is nobody's but the file's, after the picture's own.
		$file = TBMFF::fromString($still(pack('N', 1) . pack('n', 2) . "\x01\x01"));
		self::assertSame('third.', $file->getICCProfile());
		$file = TBMFF::fromString($still(pack('N', 0)));
		self::assertSame('second', $file->getICCProfile());

		// A file that names no primary item has the first, grown into the free space after it.
		$bytes = str_replace('pitm', 'free', $still($ofOthers, '', $this->box('free', str_repeat("\0", 20))));
		$file = TBMFF::fromString($bytes);
		self::assertSame('second', $file->getICCProfile());
		$file->setICCProfile('longer one');
		self::assertSame('longer one', TBMFF::fromString($file->toBinary())->getICCProfile());
		self::assertSame(strlen($bytes), strlen($file->toBinary()));
	}

	public function testAnItemWithNoAssociationEntryGainsOne(): void
	{
		// An ipma that names a different item entirely: the primary item needs a new entry.
		$ipma = $this->box('ipma', chr(0) . "\x00\x00\x00" . pack('N', 1) . pack('n', 9) . chr(1) . chr(1));
		$bmff = TBMFF::fromString($this->heifWithProperties([$this->box('ispe', str_repeat("\0", 12))], $ipma));
		$bmff->setICCProfile('p');
		$round = TBMFF::fromString($bmff->toBinary());
		self::assertSame('p', $round->getICCProfile());
		self::assertStringContainsString(pack('n', 1) . chr(1) . chr(2), (string) $round->getBox('meta')?->getChild('iprp')?->getChild('ipma')?->getPayload());
	}

	public function testAMalformedAssociationBoxReadsAsEmpty(): void
	{
		$bmff = TBMFF::fromString($this->heifWithProperties([$this->box('ispe', str_repeat("\0", 12))], $this->box('ipma', 'tiny')));
		$bmff->setICCProfile('p');
		self::assertSame('p', TBMFF::fromString($bmff->toBinary())->getICCProfile());
	}

	public function testAnIndexTooWideForTheShortFormIsRefused(): void
	{
		// 127 properties already, so the new colour property would be index 128.
		$properties = array_fill(0, 127, $this->box('ispe', str_repeat("\0", 12)));
		$bmff = TBMFF::fromString($this->heifWithProperties($properties, $this->ipma(1, [[false, 1]])));
		$this->expectException(TIOException::class);
		$bmff->setICCProfile('p');
	}

	//
	// ─── Boxes, privacy, streaming ───────────────────────────────────────────
	//

	public function testBoxAccess(): void
	{
		$bmff = TBMFF::fromString($this->movie());
		self::assertSame(['ftyp', 'mdat', 'moov'], array_map(fn ($b) => $b->getType(), $bmff->getBoxes()));
		self::assertNotNull($bmff->getBox('moov'));
		self::assertNull($bmff->getBox('trak'), 'getBox looks only at the top level');

		$bmff->setBoxes([new TBMFFFileBox('ftyp', 'isom' . pack('N', 0) . 'isom')]);
		self::assertCount(1, $bmff->getBoxes());
		self::assertSame([], $bmff->getItems(), 'replacing the boxes forgets the items');
	}

	public function testScrubbingRemovesIdentifyingUserData(): void
	{
		$bmff = TBMFF::fromString($this->movieWithUserData(
			$this->atom(TBMFF::KeyArtist, 'A Director')
			. $this->atom(TBMFF::KeyLocation, '+51.5074-000.1278/')
			. $this->atom(TBMFF::KeyDate, '2026-09-21')
			. $this->atom(TBMFF::KeyEncoder, 'Some Encoder 1.0')
			. $this->atom(TBMFF::KeyTitle, 'A Clip'),
		));

		self::assertSame(1, $bmff->clearPrivateData(TPrivacyCategory::Location));
		self::assertNull($bmff->getUserDataValue(TBMFF::KeyLocation), 'the GPS atom is the location');
		self::assertSame('A Director', $bmff->getUserDataValue(TBMFF::KeyArtist), 'another category is untouched');

		self::assertSame(1, $bmff->clearPrivateData(TPrivacyCategory::Author));
		self::assertNull($bmff->getUserDataValue(TBMFF::KeyArtist));
		self::assertSame('2026-09-21', $bmff->getUserDataValue(TBMFF::KeyDate));

		self::assertGreaterThan(0, $bmff->clearPrivateData());
		self::assertSame([], $bmff->getUserDataAtoms());
		self::assertSame(0, $bmff->clearPrivateData(), 'a scrub is idempotent');
	}

	public function testScrubbingReachesTheCarriers(): void
	{
		$bmff = TBMFF::fromString($this->heif());
		$bmff->setEXIF($this->exif());
		$xmp = TXMP::blank();
		$xmp->setProperty(TXMP::NS_DC, 'creator', 'A Director');
		$bmff->setXMP($xmp);

		self::assertGreaterThan(0, $bmff->clearPrivateData());
		self::assertNull($bmff->getEXIF()?->getValueByName('Artist'));
		self::assertNull($bmff->getXMP()?->getProperty(TXMP::NS_DC, 'creator'));
	}

	public function testStreamingOut(): void
	{
		$bytes = $this->heif();
		$target = fopen('php://temp', 'r+b');
		$written = TBMFF::fromString($bytes)->streamTo($target);
		rewind($target);
		self::assertSame($bytes, (string) stream_get_contents($target));
		self::assertSame(strlen($bytes), $written);
		fclose($target);
	}

	//
	// ─── Table forms other writers emit ──────────────────────────────────────
	//
	// The default fixtures are shaped the way libheif writes a HEIC: version 0 tables with
	// the item address in the `iloc` base offset.  The format allows more than that, and the
	// readers and writers here claim to handle it, so these prove the claim.

	/**
	 * A still whose `iloc` has **no base offset field**, so the item address rides the extent
	 * offset instead — the layout writers other than libheif produce.
	 */
	private function heifExtentAddressed(): string
	{
		$data = 'picture bytes';
		$ftyp = $this->ftyp();
		$build = fn (int $offset): string => $this->meta(
			$this->iinf($this->infe(1, 'hvc1', 'image')),
			// offset_size 4, length_size 4, base_offset_size 0.
			$this->fullBox('iloc', chr(0x44) . chr(0x00) . pack('n', 1)
				. pack('n', 1) . pack('n', 0) . pack('n', 1) . pack('N', $offset) . pack('N', strlen($data))),
			$this->fullBox('pitm', pack('n', 1)),
		);
		return $ftyp . $build(strlen($ftyp) + strlen($build(0)) + 8) . $this->box('mdat', $data);
	}

	/**
	 * A still using the wide table forms: a version 2 `iloc` (32-bit item ids, a construction
	 * method and an extent index), a version 1 `iinf` (32-bit entry count), a version 1 `pitm`
	 * (32-bit primary id), and a version 1 `iref` (32-bit reference ids).
	 */
	private function heifWideTables(): string
	{
		$data = 'picture bytes';
		$ftyp = $this->ftyp();
		$build = fn (int $base): string => $this->meta(
			$this->fullBox('iinf', pack('N', 1) . $this->infe(1, 'hvc1', 'image'), 1),
			// version 2: offset_size 4, length_size 4, base_offset_size 4, index_size 0.
			$this->fullBox('iloc', chr(0x44) . chr(0x40) . pack('N', 1)
				. pack('N', 1) . pack('n', 0) . pack('n', 0) . pack('N', $base)
				. pack('n', 1) . pack('N', 0) . pack('N', strlen($data)), 2),
			$this->fullBox('pitm', pack('N', 1), 1),
			$this->box('iref', chr(1) . "\x00\x00\x00"),
		);
		return $ftyp . $build(strlen($ftyp) + strlen($build(0)) + 8) . $this->box('mdat', $data);
	}

	/** The picture item, whatever position it holds once other items are added. */
	private function pictureItem(TBMFF $bmff): TBMFFItem
	{
		foreach ($bmff->getItems() as $item) {
			if ($item->getType() === 'hvc1') {
				return $item;
			}
		}
		self::fail('the fixture has no picture item');
	}

	public function testAnItemAddressedByItsExtentOffsetShiftsCorrectly(): void
	{
		$bmff = TBMFF::fromString($this->heifExtentAddressed());
		self::assertSame('picture bytes', $bmff->getItemData($this->pictureItem($bmff)));

		// Creating an item grows `meta`, so every location must move by exactly that much —
		// here through the extent offset, since the table has no base offset to carry it.
		$bmff->setEXIF($this->exif());
		$round = TBMFF::fromString($bmff->toBinary());
		self::assertSame('picture bytes', $round->getItemData($this->pictureItem($round)), 'the picture still reads');
		self::assertSame('A. Photographer', $round->getEXIF()?->getValueByName('Artist'));
	}

	public function testTheWideTableFormsAreReadAndAppendedTo(): void
	{
		$bmff = TBMFF::fromString($this->heifWideTables());
		self::assertSame('picture bytes', $bmff->getItemData($this->pictureItem($bmff)));

		$bmff->setEXIF($this->exif());
		$bmff->setXmpText('<x:xmpmeta xmlns:x="adobe:ns:meta/"/>');
		$round = TBMFF::fromString($bmff->toBinary());

		self::assertSame('picture bytes', $round->getItemData($this->pictureItem($round)), 'the picture still reads');
		self::assertSame('A. Photographer', $round->getEXIF()?->getValueByName('Artist'));
		self::assertStringContainsString('xmpmeta', (string) $round->getXmpText());

		// The appended entries keep the table in the version and widths it already used.
		$iloc = (string) $round->getBox(TBMFF::MetaBox)?->getChild(TBMFF::ItemLocationBox)?->getPayload();
		self::assertSame(2, ord($iloc[0]), 'the `iloc` stays version 2');
		self::assertSame(3, (int) unpack('N', substr($iloc, 6, 4))[1], 'three located items');
		$iinf = (string) $round->getBox(TBMFF::MetaBox)?->getChild(TBMFF::ItemInfoBox)?->getPayload();
		self::assertSame(1, ord($iinf[0]), 'the `iinf` stays version 1');
		self::assertSame(3, (int) unpack('N', substr($iinf, 4, 4))[1], 'three described items');
	}

	public function testAWideIrefGetsWideReferences(): void
	{
		$bmff = TBMFF::fromString($this->heifWideTables());
		$bmff->setEXIF($this->exif());
		$round = TBMFF::fromString($bmff->toBinary());

		$iref = $round->getBox(TBMFF::MetaBox)?->getChild(TBMFF::ItemReferenceBox);
		self::assertNotNull($iref);
		$cdsc = $iref->getChildren()[0] ?? null;
		self::assertNotNull($cdsc, 'the new item says which picture it describes');
		// Version 1 ids are 32-bit: from item 2, one reference, to item 1.
		self::assertSame(
			bin2hex(pack('N', 2) . pack('n', 1) . pack('N', 1)),
			bin2hex((string) $cdsc->getPayload()),
		);
	}

	public function testTheSmallestSufficientFreeRunTakesTheBox(): void
	{
		// Two runs can hold the 60-byte box: 208 bytes with 148 to spare, and 68 with 8.
		// Best fit takes the tighter one and leaves the larger run whole for a larger write.
		$bytes = $this->ftyp('isom', 'isom', 'mp41')
			. $this->box('mdat', str_repeat("\x11", 32))
			. $this->box('free', str_repeat("\0", 200))
			. $this->box('free', str_repeat("\0", 60))
			. $this->box('moov', $this->box('mvhd', str_repeat("\0", 8)));
		$bmff = TBMFF::fromString($bytes);
		$bmff->setXmpText(str_repeat('x', 36));
		$out = $bmff->toBinary();

		self::assertSame(strlen($bytes), strlen($out), 'the padding paid for it');
		self::assertSame(
			['ftyp', 'mdat', 'free', 'uuid', 'free', 'moov'],
			array_map(fn ($b) => $b->getType(), TBMFF::fromString($out)->getBoxes()),
			'the second, tighter run took the box and the larger one is untouched',
		);
		self::assertSame(208, strlen(TBMFF::fromString($out)->getBoxes()[2]->toBinary()), 'the larger run is whole');
		self::assertSame(str_repeat('x', 36), TBMFF::fromString($out)->getXmpText());
	}

	public function testAUserDataValueOfTheSameLengthResizesNothing(): void
	{
		$bytes = $this->movieWithUserData($this->atom(TBMFF::KeyTitle, 'AAAA'));
		$bmff = TBMFF::fromString($bytes);
		$bmff->setUserDataValue(TBMFF::KeyTitle, 'BBBB');
		$out = $bmff->toBinary();

		self::assertSame(strlen($bytes), strlen($out), 'a same-length value changes no box length');
		self::assertSame(strpos($bytes, 'mdat'), strpos($out, 'mdat'));
		self::assertSame('BBBB', TBMFF::fromString($out)->getUserDataValue(TBMFF::KeyTitle));
	}

	public function testRemovingAProfileThatIsNotTheFirstPropertyKeepsTheRest(): void
	{
		$bytes = $this->heifWithProperties([
			$this->fullBox('ispe', pack('NN', 6, 4)),
			$this->colr(TBMFF::ColourTypeProfile, 'gone'),
		]);
		$bmff = TBMFF::fromString($bytes);
		self::assertSame('gone', $bmff->getICCProfile());

		$bmff->setICCProfile(null);
		$out = $bmff->toBinary();
		$round = TBMFF::fromString($out);

		self::assertNull($round->getICCProfile());
		self::assertSame(strlen($bytes), strlen($out), 'padding replaced the profile, so nothing moved');
		self::assertSame('item bytes', $round->getItemData($round->getItems()[0]), 'the picture still reads');
		// The property that came first keeps its index, so no association had to be renumbered.
		$ipco = $round->getBox(TBMFF::MetaBox)?->getChild('iprp')?->getChild('ipco');
		self::assertSame(['ispe', 'free'], array_map(fn ($p) => $p->getType(), $ipco?->getChildren() ?? []));
	}

	public function testAnItemInfoEntryWithNoPayloadReadsAsAbsent(): void
	{
		$data = 'picture bytes';
		$ftyp = $this->ftyp();
		$build = fn (int $base): string => $this->meta(
			$this->iinf($this->infe(1, 'hvc1', 'image'), $this->box('infe', '')),
			$this->iloc([[1, $base, 0, strlen($data)]]),
			$this->fullBox('pitm', pack('n', 1)),
		);
		$bytes = $ftyp . $build(strlen($ftyp) + strlen($build(0)) + 8) . $this->box('mdat', $data);

		$items = TBMFF::fromString($bytes)->getItems();
		self::assertCount(1, $items, 'the empty entry is skipped, the real one is not');
		self::assertSame('hvc1', $items[0]->getType());
	}

	public function testAnItemAddedToATruncatedItemInfoTableGetsAValidOne(): void
	{
		// An `iinf` too short to hold its own version and entry count has no count to bump;
		// the new table states the one entry it now describes rather than staying broken.
		$data = 'picture bytes';
		$ftyp = $this->ftyp();
		$build = fn (int $base): string => $this->meta(
			$this->box('iinf', ''),
			$this->iloc([[1, $base, 0, strlen($data)]]),
			$this->fullBox('pitm', pack('n', 1)),
		);
		$bytes = $ftyp . $build(strlen($ftyp) + strlen($build(0)) + 8) . $this->box('mdat', $data);

		$bmff = TBMFF::fromString($bytes);
		self::assertSame([], $bmff->getItems(), 'nothing is described yet');

		$bmff->setEXIF($this->exif());
		$round = TBMFF::fromString($bmff->toBinary());

		$iinf = (string) $round->getBox(TBMFF::MetaBox)?->getChild(TBMFF::ItemInfoBox)?->getPayload();
		self::assertSame(0, ord($iinf[0]), 'a fresh version 0 table');
		self::assertSame(1, (int) unpack('n', substr($iinf, 4, 2))[1], 'naming its one entry');
		self::assertSame('A. Photographer', $round->getEXIF()?->getValueByName('Artist'));
	}

	//
	// ─── Tables, layouts and limits a file can put an edit or a scrub in front of ──
	//

	/**
	 * Counts the parts a file is read as: the lowest ceiling it opens under, and what its
	 * length adds to any ceiling.
	 * @param string $bytes
	 */
	private function countParts(string $bytes): int
	{
		try {
			for ($parts = 1; $parts < 4096; $parts++) {
				TImageFile::setMaxParts($parts);
				try {
					TBMFF::fromString($bytes);
					return $parts + intdiv(strlen($bytes), 256);
				} catch (TIOException $e) {
				}
			}
		} finally {
			TImageFile::setMaxParts(null);
		}
		self::fail('the file opens under no ceiling');
	}

	/** A movie whose keyed metadata names a number of keys, each with a value. */
	private function keyedMovie(int $keys, string $ahead = ''): string
	{
		$names = $values = '';
		for ($i = 1; $i <= $keys; $i++) {
			$names .= $this->box('mdta', "com.vendor.k$i");
			$values .= $this->box(pack('N', $i), $this->box('data', pack('NN', 1, 0) . "v$i"));
		}
		$keyed = $this->box('meta', $this->box('hdlr', str_repeat("\0", 8) . 'mdta' . str_repeat("\0", 13))
			. $this->box('keys', pack('NN', 0, $keys) . $names) . $this->box('ilst', $values));
		return $this->ftyp('qt  ', 'qt  ') . $ahead . $this->box('moov', $this->box('mvhd', str_repeat("\0", 100)) . $keyed) . $this->box('mdat', str_repeat("\x11", 32));
	}

	public function testTheHeadersAndTablesOfAMovieAreHeldToTheirLength(): void
	{
		// A header of a fixed form, a table of entries after their count, the sizes of
		// samples where no one size is stated, the runs and the track header of a fragment
		// by the fields their flags name: what each holds past that is of unknown purpose.
		// A version the type does not have says nothing of its length.
		$tail = 'SECRET';
		$handler = $this->fullBox('hdlr', pack('N', 0) . 'vide' . str_repeat("\0", 12) . "\0");
		$track = $this->box('trak', $this->box('tkhd', "\x01" . str_repeat("\0", 95) . $tail)
			. $this->box('edts', $this->fullBox('elst', pack('N', 1) . str_repeat("\0", 20) . $tail, 1))
			. $this->box('mdia', $this->box('mdhd', "\x02" . str_repeat("\0", 23) . 'KEEP') . $handler
				. $this->box('minf', $this->box('stbl', $this->fullBox('stts', pack('N', 0) . 'KEEP', 1)
					. $this->fullBox('stsz', pack('NN', 0, 2) . pack('NN', 5, 6) . $tail)))));
		$constant = $this->box('trak', $this->box('mdia', $handler . $this->box('minf', $this->box('stbl', $this->fullBox('stsz', pack('NN', 7, 5) . $tail)))));
		$fragment = $this->box('moof', $this->fullBox('mfhd', pack('N', 1)) . $this->box(
			'traf',
			$this->box('tfhd', "\0\0\0\x09" . pack('N', 1) . pack('J', 0) . pack('N', 0) . $tail)
			. $this->box('trun', "\0\0\x03\x01" . pack('N', 1) . pack('N', 0) . pack('NN', 1, 2) . $tail)
			. $this->box('trun', "\x02\0\0\0" . pack('N', 0) . 'KEEP')
		));
		$movie = $this->ftyp('isom', 'isom') . $this->box('moov', $this->box('mvhd', str_repeat("\0", 100) . $tail) . $track . $constant)
			. $fragment . $this->box('mdat', str_repeat("\x11", 16));

		$file = TBMFF::fromString($movie);
		self::assertSame([TBMFF::DefinedExcess => '7 runs, 42 bytes: what an item property, a header or a table of a movie, or a reference to media in this file holds past its form'], $file->getUnreadData());
		self::assertSame(1, $file->clearPrivateData(TPrivacyCategory::UnknownBlock));
		$out = $file->toBinary();
		self::assertSame(strlen($movie), strlen($out));
		self::assertStringNotContainsString($tail, $out);
		self::assertSame(3, substr_count($out, 'KEEP'));
	}

	public function testEveryBoxAMovieKeepsIsHeldToTheFormItHas(): void
	{
		// The headers, tables and indexes a scrub keeps, each as its format defines it: two
		// samples, one chunk.  None is of unknown purpose, and what each goes on to hold is.
		$descriptor = "\x10\x80\x80\x13\0\x4F\xFF\xFF\xFF\xFF\xFF\x0E\x04\0\0\0\1\x0E\x04\0\0\0\2";
		$build = function (string $tail) use ($descriptor): string {
			$full = fn (string $type, string $payload, int $version = 0, int $flags = 0): string => $this->box($type, chr($version) . substr(pack('N', $flags), 1) . $payload . $tail);
			$stbl = $full('stsz', pack('NNN', 0, 2, 4) . pack('N', 4)) . $full('sdtp', '12') . $full('stdp', pack('n2', 1, 2))
				. $full('padb', pack('N', 3) . '12') . $full('stsh', pack('N', 1) . pack('NN', 1, 2)) . $full('stps', pack('NN', 1, 1)) . $full('cslg', str_repeat("\1", 20))
				. $full('sbgp', 'roll' . pack('N', 1) . pack('NN', 2, 1)) . $full('sbgp', 'seig' . pack('NN', 7, 1) . pack('NN', 2, 1), 1)
				. $full('sgpd', 'roll' . pack('N', 2) . '1122') . $full('sgpd', 'abcd' . pack('NN', 3, 2) . '111222', 1) . $full('sgpd', 'abcd' . pack('NN', 0, 2) . pack('N', 1) . '1' . pack('N', 3) . '222', 1) . $full('sgpd', 'seig' . pack('NN', 1, 1) . 'k', 1)
				. $full('csgp', 'roll' . pack('N', 1) . "\x22\x10") . $full('csgp', 'seig' . pack('NNNn', 7, 1, 2, 2) . pack('nn', 1, 1), 0, 0x40 | 0x3 << 4 | 0x2 << 2 | 0x2)
				. $full('subs', pack('N', 2) . pack('Nn', 1, 1) . '12345678' . pack('Nn', 1, 0)) . $full('subs', pack('N', 1) . pack('Nn', 1, 1) . '1234567890', 1)
				. $full('saiz', "\0" . pack('N', 2) . '12') . $full('saiz', 'cenc' . pack('N', 0) . "\x08" . pack('N', 2), 0, 1)
				. $full('saio', pack('NN', 1, 5)) . $full('saio', 'cenc' . pack('N', 0) . pack('NJ', 1, 5), 1, 1);
			$minf = $full('hmhd', str_repeat("\1", 16)) . $full('sthd', '') . $full('nmhd', '')
				. $this->box('gmhd', $full('gmin', str_repeat("\1", 12)) . $this->box('text', str_repeat("\1", 36) . $tail) . $this->box('tmcd', $this->box('tcmi', str_repeat("\1", 24) . "\4Font") . $tail) . $this->box('gpmd', '12345678' . $tail))
				. $this->box('stbl', $stbl);
			$trak = $this->box('tkhd', str_repeat("\0", 84)) . $this->box('load', str_repeat("\1", 16) . $tail)
				. $this->box('trgr', $full('msrc', pack('N', 1)) . $full('ster', pack('NN', 1, 0)))
				. $this->box('tapt', $full('clef', '12345678') . $full('prof', '12345678') . $full('enof', '12345678'))
				. $this->box('mdia', $full('elng', "en-US\0") . $this->fullBox('hdlr', "\0\0\0\0" . 'vide' . str_repeat("\0", 13)) . $this->box('minf', $minf));
			$levels = "\5" . pack('N', 1) . "\0" . 'abcd' . pack('N', 1) . "\x81" . 'abcd1234' . pack('N', 1) . "\2" . pack('N', 1) . "\3" . pack('N', 1) . "\4" . '1234';
			$moov = $this->box('mvhd', str_repeat("\0", 100)) . $full('iods', $descriptor)
				. $full('pssh', str_repeat('S', 16) . pack('N', 0)) . $full('pssh', str_repeat('S', 16) . pack('N', 1) . str_repeat('K', 16) . pack('N', 0), 1)
				. $this->box('ctab', pack('Nnn', 0, 0x8000, 1) . pack('n8', 0, 1, 2, 3, 1, 4, 5, 6) . $tail) . $this->box('clip', $this->box('crgn', pack('n5', 10, 0, 0, 8, 8) . $tail))
				. $this->box('rmra', $this->box('rmda', $full('rdrf', 'url ' . pack('N', 0), 0, 1) . $full('rmdr', '1234') . $full('rmcs', '12') . $full('rmvc', 'qtim' . '12345678' . "\0\1") . $full('rmcd', str_repeat('c', 24)) . $this->box('rmqu', '1234' . $tail)))
				. $this->box('trak', $trak) . $this->box('trak', $this->box('mdia', $this->box('minf', $this->box('stbl', $full('stz2', pack('NN', 4, 3) . "\x12\x30") . $full('sdtp', '123')))))
				. $this->box('mvex', $full('leva', $levels) . $full('trep', pack('N', 1) . $this->fullBox('assp', '1234')));
			$index = $full('sidx', pack('NNNNnn', 1, 1, 0, 0, 0, 1) . str_repeat('i', 12)) . $full('sidx', pack('NNJJnn', 1, 1, 0, 0, 0, 1) . str_repeat('i', 12), 1)
				. $full('ssix', pack('N', 2) . pack('N', 1) . '1234' . pack('N', 0));
			$random = $this->box('mfra', $full('tfra', pack('NNN', 1, 0b000110, 2) . str_repeat('r', 8 + 1 + 2 + 3) . str_repeat('r', 14)) . $full('tfra', pack('NNN', 1, 0, 1) . str_repeat('r', 19), 1) . $full('mfro', pack('N', 1)));
			$fragment = $this->box('moof', $full('mfhd', pack('N', 1)) . $this->box('traf', $full('tfhd', pack('N', 1)) . $full('trun', pack('NN', 2, 7), 0, 4) . $full('trun', pack('N', 1)) . $full('sdtp', "\x20\x10\x04") . $full('csgp', 'roll' . pack('N', 1) . "\x12\x10")));
			return $this->ftyp('isom', 'isom') . $this->box('moov', $moov) . $this->box('styp', 'msdh' . "\0\0\0\0" . 'msdhmsix' . substr($tail, 0, 3)) . $index . $fragment . $random;
		};
		$bytes = $build('');
		$file = TBMFF::fromString($bytes);
		self::assertSame([], $file->getUnreadData());
		self::assertSame(0, $file->clearPrivateData());

		$held = $build('SECRET');
		$file = TBMFF::fromString($held);
		self::assertSame([TBMFF::DefinedExcess], array_keys($file->getUnreadData()));
		self::assertSame(1, $file->clearPrivateData());
		self::assertSame(str_replace(['SECRET', 'SEC'], ["\0\0\0\0\0\0", "\0\0\0"], $held), $file->toBinary());
		self::assertSame([], $file->getUnreadData());
	}

	public function testATableThatIsNotOneHoldsNothingAScrubKeeps(): void
	{
		// A table cut short, or that states what its format does not have, is as long as
		// what can be read of it; one whose length its form does not say is left as it is.
		$tag = static fn (string $body): string => "\0\0\0\0" . $body;
		$boxes = [
			'iods' => [[$tag('SECRET'), 4], [$tag("\x10\x02\0\x6FSECRET"), 4], [$tag("\x11\x0A\0\x0F" . "\x0A\x06SECRET"), 8], [$tag("\x10\x01\0"), 4]],
			'pssh' => [[$tag('SECRET'), 4]],
		];
		$tables = [
			'elng' => [
				[$tag("SECRET-name\0"), 4], [$tag("en\0SECRET"), 7], [$tag('SECRETnoend'), 4], [$tag("en_US\0SECRET"), 10], [$tag("zh_Hant-TW\0"), 15],
				[$tag('en' . str_repeat('-abcdefg', 4) . "-\0"), 4], [$tag('eng' . str_repeat('-abcdefg', 4) . "\0"), 40], [$tag('eng' . str_repeat('-abcdefg', 4) . "-a\0"), 4],
			],
		];
		$indexes = [
			'sidx' => [[$tag('SECRET'), 4]],
			'ssix' => [[$tag(pack('N', 9) . pack('N', 9) . 'SECRET'), 8]],
		];
		$levels = [
			'leva' => [[$tag("\2" . pack('N', 1) . "\x09" . 'SECRET'), 5]],
			'trep' => [
				[$tag(pack('N', 1) . $this->fullBox('assp', '1234') . $this->box('vndr', 'SECRET')), 24], [$tag(pack('N', 1) . $this->fullBox('assp', '1234SECRET')), 8], [$tag(pack('N', 1) . $this->fullBox('vndr', 'SECR')), 8],
				[$tag(pack('N', 1) . $this->fullBox('assp', pack('N', 16) . str_repeat("\1", 128), 1) . 'SECRET'), 152], [$tag(pack('N', 1) . $this->fullBox('assp', pack('N', 17) . str_repeat("\1", 136), 1)), 8], [$tag(pack('N', 1) . 'SECRET'), 8],
			],
		];
		$build = fn (string $moov, string $mdia, string $mvex, string $after): string => $this->ftyp('isom', 'isom') . $this->box('moov', $this->box('mvhd', str_repeat("\0", 100)) . $moov
			. $this->box('trak', $this->box('mdia', $mdia . $this->fullBox('hdlr', "\0\0\0\0" . 'vide' . str_repeat("\0", 13)))) . $this->box('mvex', $mvex)) . $after;
		$faults = [];
		foreach ([$boxes, $tables, $levels, $indexes] as $where => $kinds) {
			foreach ($kinds as $type => $cases) {
				foreach ($cases as $i => [$payload, $defined]) {
					$parts = ['', '', '', ''];
					$parts[$where] = $this->box($type, $payload);
					$file = TBMFF::fromString($bytes = $build(...$parts));
					$file->clearPrivateData();
					$parts[$where] = $this->box($type, str_pad(substr($payload, 0, $defined), strlen($payload), "\0"));
					if ($file->toBinary() !== $build(...$parts)) {
						$faults[] = "$type $i";
					}
				}
			}
		}
		self::assertSame([], $faults);

		// Of a kind or a version whose lengths are not known, and a count of bits that is none.
		// A length and a count whose product is past the integers say nothing either.
		$unsaid = $this->fullBox('sgpd', 'abcd' . "\xFF\xFF\xFF\xFF\xFF\xFF\xFF\xFF" . 'KEEP', 1) . $this->fullBox('sgpd', 'abcd' . pack('N', 1) . 'KEEP') . $this->fullBox('sgpd', 'roll' . pack('NN', 1, 0) . 'KEEP', 2)
			. $this->fullBox('stz2', pack('NN', 5, 1) . 'KEEP');
		$movie = $this->ftyp('isom', 'isom') . $this->box('moov', $this->box('mvhd', str_repeat("\0", 100)) . $this->box('trak', $this->box('mdia', $this->box('minf', $this->box('stbl', $unsaid)))));
		$file = TBMFF::fromString($movie);
		self::assertSame([], $file->getUnreadData());
		self::assertSame(0, $file->clearPrivateData());
		self::assertSame($movie, $file->toBinary());
	}

	public function testTheBoxesAFormatDefinesAreNotOfUnknownPurpose(): void
	{
		// What a QuickTime movie is played by: its clip, the colors it is shown in, the samples that can be decoded in part, its groups in their compact
		// form, and the other files it may be played from.  Each was made free space.
		$reference = fn (int $flags, string $name): string => $this->box('rdrf', pack('N', $flags) . 'url ' . pack('N', strlen($name)) . $name);
		$rmda = fn (string $rdrf): string => $this->box('rmda', $rdrf . $this->fullBox('rmdr', "\1\1\1\1") . $this->fullBox('rmcs', "\1\1") . $this->fullBox('rmvc', 'qtim' . pack('NNn', 0x05000000, 0xFFFF0000, 0))
			. $this->fullBox('rmcd', str_repeat("\1", 24)) . $this->box('rmqu', "\1\1\1\1"));
		$clip = $this->box('clip', $this->box('crgn', pack('n5', 10, 0, 0, 8, 8)));
		$stbl = $this->fullBox('stsz', pack('NN', 4, 2)) . $this->fullBox('stps', pack('NN', 1, 1)) . $this->fullBox('sgpd', 'roll' . pack('NN', 2, 1) . '11', 1) . $this->fullBox('csgp', 'roll' . pack('N', 1) . "\x12\x10");
		$movie = fn (string $names): string => $this->ftyp('qt  ') . $this->box('moov', $this->box('mvhd', str_repeat("\0", 100)) . $clip . $this->box('ctab', pack('Nnn', 0, 0, 255) . str_repeat(pack('n4', 0, 1, 2, 3), 256))
			. $this->box('trak', $clip . $this->box('mdia', $this->box('minf', $this->box('stbl', $stbl)))) . $this->box('rmra', $names));
		$bytes = $movie($rmda($reference(0, 'SECRET.mov')) . $rmda($reference(0, 'other.mov')));
		$file = TBMFF::fromString($bytes);
		self::assertSame([], $file->getUnreadData());
		self::assertSame(19, $file->getDataReferenceLength(), 'the names of the files are said to be there');
		self::assertSame(0, $file->clearPrivateData());
		self::assertSame($bytes, $file->toBinary());
		$file->setRemoveDataReferences(true);
		self::assertSame(1, $file->clearPrivateData());
		self::assertStringNotContainsString('SECRET', $file->toBinary());

		// One that says it is this file names none.
		$file = TBMFF::fromString($movie($rmda($reference(1, 'SECRET.mov')) . $rmda($reference(1, ''))));
		self::assertSame([TBMFF::DefinedExcess], array_keys($file->getUnreadData()));
		self::assertSame(1, $file->clearPrivateData());
		self::assertStringNotContainsString('SECRET', $file->toBinary());
	}

	public function testABoxThatIsThePictureInAnotherFormIsKeptAndSaidToBeThere(): void
	{
		// A still in its minimized form, the compressed header of a movie, media data items
		// may count from by an identifier, the shape of a track, what a protection system
		// hands its player and what samples are decrypted by: each is what the file is shown
		// by, and none is looked into.
		$movie = fn (string ...$boxes): string => $this->ftyp('qt  ') . $this->box('moov', implode('', $boxes));
		$system = str_repeat('S', 16);
		$cases = [
			'a still in its minimized form' => [$this->ftyp('mif3') . $this->box('mini', 'KEEP'), '1 box, 12 bytes'],
			'the compressed header of a movie' => [$movie($this->box('cmov', 'KEEP')), '1 box, 12 bytes'],
			'media data under an identifier of its own that no item names' => [$this->heif() . $this->box('imda', "\0\0\0\1") . $this->box('imda', "\0\0\0\2" . 'KEEP'), '2 boxes, 28 bytes'],
			'the shape of a track as a compressed picture' => [$movie($this->box('trak', $this->box('matt', $this->box('kmat', 'KEEP')))), '1 box, 12 bytes'],
			'a region that is no rectangle' => [$movie($this->box('clip', $this->box('crgn', pack('n5', 14, 0, 0, 8, 8) . 'KEEP'))), '1 box, 22 bytes'],
			'what samples are decrypted by, in no form this library knows' => [$movie($this->box('trak', $this->box('senc', 'KEEP'))), '1 box, 12 bytes'],
			'the data of a protection system' => [$movie($this->fullBox('pssh', $system . pack('N', 4) . 'KEEP'), $this->fullBox('pssh', $system . pack('N', 0))) . $this->box('moof', $this->fullBox('pssh', $system . pack('N', 1) . $system . pack('N', 4) . 'KEEP', 1)), '2 boxes, 92 bytes'],
		];
		foreach ($cases as $what => [$bytes, $size]) {
			$file = TBMFF::fromString($bytes);
			$report = [TBMFF::OpaqueData => "$size: $what: kept, since nothing is shown without it, with whatever else it holds"];
			self::assertSame($report, $file->getUnreadData());
			self::assertSame([], $file->getUnreadData(TPrivacyCategory::UnknownBlock));
			self::assertSame(0, $file->clearPrivateData());
			self::assertSame($bytes, $file->toBinary());
		}
	}

	public function testABoxAMovieIsPlayedByIsKeptOnlyInTheFormItHas(): void
	{
		// Known by its type alone, each of these kept whatever it held, and said nothing: a
		// text in the place of one was removed before it was known, and stayed once it was.
		$full = fn (string $type, string $payload, int $flags = 0): string => $this->box($type, pack('N', $flags) . $payload);
		$rmda = fn (string $box): string => $this->box('rmra', $this->box('rmda', $box));
		$name = $full('rdrf', 'url ' . pack('N', 1) . 'a');
		$text = 'SECRET-text-of-a-length-past-any';
		$sizes = $this->fullBox('stsz', pack('NN', 4, 6)) . $this->fullBox('sgpd', 'roll' . pack('NN', 2, 1) . '11', 1);
		$colors = static fn (int ...$places): string => pack('Nnn', 0, 0, count($places) - 1) . implode('', array_map(static fn (int $place): string => pack('n4', $place, 1, 2, 3), $places));
		$moov = [
			...array_map($rmda, [$this->box('rdrf', $text), $this->box('rdrf', 'SECRET'), $full('rdrf', 'SECRET')]),
			...array_map(fn (string $type): string => $rmda($name . $this->box($type, $text)), ['rmdr', 'rmcs', 'rmvc', 'rmcd']),
			$rmda($name . $full('rmvc', 'SECRET-SECRET-')), $rmda($name . $this->box('rmqu', 'SEC')), $rmda($full('rmdr', 'SECR')),
			$this->box('ctab', $text), $this->box('ctab', pack('Nnn', 0, 0x8000, 1) . $text), $this->box('ctab', pack('Nnn', 0, 0, 40) . $text), $this->box('ctab', pack('Nnn', 0, 0, 0) . pack('n', 5) . 'SECRET'),
			$this->box('ctab', $colors(0, 2, 1)), $this->box('ctab', $colors(...range(0, 256))),
			$this->box('clip', $this->box('crgn', $text)), $this->box('clip', $this->box('crgn', pack('n', 4) . $text)),
		];
		$stbl = [
			$this->box('stps', $text), $full('stps', pack('N', 2) . 'SECRET-!'), $full('stps', pack('NNN', 2, 2, 1) . ''), $full('stps', pack('NN', 9, 1)), $full('stps', pack('NN', 1, 7)),
			$this->box('csgp', $text), $full('csgp', 'roll' . pack('N', 9) . 'SECRET'), $full('csgp', 'roll' . pack('N', 1) . "\x17\x10"), $full('csgp', 'roll' . pack('N', 1) . "\x12\x10", 0x10),
			$full('csgp', 'roll' . pack('N', 1) . "\x12\x10", 0x100), $this->fullBox('csgp', 'roll' . pack('N', 1) . "\x12\x10", 1),
		];
		$traf = [$full('sdtp', "\x10SECRET"), $full('sdtp', "\x10"), $full('sdtp', "\x30\0\0\0\0\0"), $full('csgp', 'roll' . pack('N', 2) . "\x14\x14\x11")];
		$run = $this->fullBox('trun', pack('N', 6));
		$movie = fn (string $moov, string $stbl = '', string $traf = ''): string => $this->ftyp('qt  ') . $this->box('moov', $this->box('mvhd', str_repeat("\0", 100)) . $moov
			. $this->box('trak', $this->box('mdia', $this->box('minf', $this->box('stbl', $stbl . $sizes))))) . $this->box('moof', $this->box('traf', $run . $traf));
		$cases = [
			...array_map(static fn (string $box): string => $movie($box), $moov),
			...array_map(static fn (string $box): string => $movie('', $box), $stbl),
			...array_map(static fn (string $box): string => $movie('', '', $box), $traf),
		];
		$faults = [];
		foreach ($cases as $i => $bytes) {
			$file = TBMFF::fromString($bytes);
			$names = array_keys($file->getUnreadData());
			$count = $file->clearPrivateData();
			$out = $file->toBinary();
			if ($names !== ['boxes of unknown purpose'] || $count !== 1 || strlen($out) !== strlen($bytes) || str_contains($out, 'SEC') || $file->getUnreadData() !== []) {
				$faults[] = $i;
			}
		}
		self::assertSame([], $faults);
	}

	public function testAReferenceToAnotherFileIsFoundAfterABoxThatNamesOne(): void
	{
		// A count of runs and a list of them went by one name: a movie with an object
		// descriptor, or one that names other movies, ahead of a track whose data reference
		// holds bytes could be neither reported on nor scrubbed.
		$track = fn (int $isHere): string => $this->box('trak', $this->box('mdia', $this->box('minf', $this->box('dinf', $this->fullBox('dref', pack('N', 1) . $this->box('url ', pack('N', $isHere) . 'a.mov'))))));
		$descriptor = $this->fullBox('iods', "\x10\x07\0\x4F\1\1\1\1\1");
		$reference = $this->box('rmra', $this->box('rmda', $this->fullBox('rdrf', 'url ' . pack('N', 3) . 'b.m')));
		$movie = fn (string $moov): string => $this->ftyp('qt  ') . $this->box('moov', $this->box('mvhd', str_repeat("\0", 100)) . $moov);
		$cases = [
			[$movie($descriptor . $track(0)), 0, 5, 0],
			[$movie($descriptor . $track(1)), 5, 0, 1],
			[$movie($reference . $track(0)), 0, 8, 0],
		];
		foreach ($cases as $i => [$bytes, $excess, $elsewhere, $count]) {
			foreach ([false, true] as $isLazy) {
				$file = $isLazy ? TBMFF::fromStreamLazy(TestIOHelper::dataResource($bytes)) : TBMFF::fromString($bytes);
				$report = $file->getUnreadData()[TBMFF::DefinedExcess] ?? '';
				self::assertSame($excess === 0 ? '' : "1 run, $excess bytes", substr($report, 0, 14), "$i");
				self::assertSame([$elsewhere, $count], [$file->getDataReferenceLength(), $file->clearPrivateData()], "$i");
			}
		}
	}

	public function testAMovieNamesNoMoreThanAFewFilesToBePlayedInItsPlace(): void
	{
		// What a player needs to play one of them is said once for each, and the properties
		// of a track once for each track: any number of them was kept, and nothing said.
		$more = fn (string $type, int $bytes): string => $this->fullBox($type, str_repeat("\1", $bytes));
		$checks = $more('rmcd', 24) . $this->fullBox('rmvc', 'qtim' . str_repeat("\1", 8) . "\0\0") . $more('rmdr', 4) . $this->box('rmqu', "\0\0\0\1");
		$file = fn (int $count, string $second, int ...$tracks): TBMFF => TBMFF::fromString($this->ftyp('qt  ') . $this->box('moov', $this->box('mvhd', str_repeat("\0", 100))
			. $this->box('rmra', str_repeat($this->box('rmda', $this->fullBox('rdrf', 'url ' . pack('N', 1) . 'a') . $checks . $second), $count))
			. $this->box('mvex', implode('', array_map(fn (int $track): string => $this->fullBox('trex', pack('N', $track) . str_repeat("\1", 16)), $tracks)) . $more('trep', 4) . $more('trep', 4))));
		$cases = [
			[$file(16, '', 1, 2), ''],
			[$file(17, '', 1, 2), '1 box, 119 bytes'],
			[$file(1, '', 1), '1 box, 16 bytes'],
			[$file(1, '', 1, 1), '1 box, 16 bytes'],
			[$file(1, $checks, 1, 2), '4 boxes, 90 bytes'],
		];
		foreach ($cases as $i => [$movie, $said]) {
			$report = $movie->getUnreadData();
			self::assertSame($said === '' ? [] : ['boxes after the first of their kind'], array_keys($report), "$i");
			self::assertSame($said, substr((string) reset($report), 0, strlen($said)), "$i");
			self::assertSame([$said === '' ? 0 : 1, 0, []], [$movie->clearPrivateData(), $movie->clearPrivateData(), $movie->getUnreadData()], "$i");
		}
	}

	public function testTheCompactGroupsOfSamplesAreGroupsThatAreDescribed(): void
	{
		// A pattern as long as the samples it is for, and in it groups that are there: those
		// of the track, and in a fragment its own as well, told by the highest bit of the
		// number or by its being past 65,536.  Any number passed, and with them a text.
		$groups = fn (string $kind, int $count): string => $this->fullBox('sgpd', $kind . pack('NN', 1, $count) . str_repeat('g', $count), 1);
		$table = fn (int $flags, string $rest, string $kind = 'roll'): string => $this->box('csgp', pack('N', $flags) . $kind . $rest);
		$movie = fn (string $stbl, string $traf): TBMFF => TBMFF::fromString($this->ftyp('isom', 'isom') . $this->box('moov', $this->box('trak', $this->box('mdia', $this->box('minf', $this->box('stbl', $this->fullBox('stsz', pack('NN', 4, 4)) . $stbl)))))
			. $this->box('moof', $this->box('traf', $this->fullBox('trun', pack('N', 4)) . $traf)));
		$one = pack('N', 1);
		$words = 0x2A;   // each number in two bytes
		$isKept = [
			'none, and the last that is there' => [$groups('roll', 2) . $table(0, $one . "\x24\x20"), '', true],
			'one past the last' => [$groups('roll', 2) . $table(0, $one . "\x24\x30"), '', false],
			'one past the last, in the lower half' => [$groups('roll', 2) . $table(0, $one . "\x24\x03"), '', false],
			'in two bytes' => [$groups('roll', 2) . $table($words, $one . pack('n4', 2, 4, 2, 0)), '', true],
			'in two bytes, past the last' => [$groups('roll', 2) . $table($words, $one . pack('n4', 2, 4, 2, 3)), '', false],
			'a pattern longer than its samples' => [$groups('roll', 2) . $table(0, $one . "\x42\x11\x11"), '', false],
			'groups of another kind' => [$groups('rap ', 2) . $table(0, $one . "\x24\x20"), '', false],
			'a table of no lengths' => [$this->fullBox('sgpd', 'roll' . pack('N', 1) . 'gg') . $table(0, $one . "\x14\x10"), '', true],
			'past the last of a table of no lengths' => [$this->fullBox('sgpd', 'roll' . pack('N', 1) . 'gg') . $table(0, $one . "\x14\x20"), '', false],
			'a table that says which group is the default' => [$this->fullBox('sgpd', 'roll' . pack('NN', 2, 2) . 'gg', 2) . $table(0, $one . "\x14\x20"), '', true],
			'a count the table has no room for' => [$this->fullBox('sgpd', 'roll' . pack('NN', 0, 9) . pack('N', 1) . 'g', 1) . $table(0, $one . "\x14\x20"), '', false],
			'one kind told twice' => [$groups('roll', 2) . $table(0, $one . "\x24\x20") . $table(0, $one . "\x24\x20"), '', false],
			'two kinds' => [$groups('roll', 2) . $groups('rap ', 1) . $table(0, $one . "\x24\x20") . $table(0, $one . "\x14\x10", 'rap '), '', true],
			'of the track, in a fragment' => [$groups('roll', 2), $table(0, $one . "\x24\x20"), true],
			'of the fragment, by the highest bit' => [$groups('roll', 1), $groups('roll', 2) . $table(0x80, $one . "\x24\x1A"), true],
			'of the fragment, past its last' => [$groups('roll', 3), $groups('roll', 2) . $table(0x80, $one . "\x24\x1B"), false],
			'of the fragment, by none of its own' => [$groups('roll', 3), $groups('roll', 2) . $table(0x80, $one . "\x24\x18"), false],
			'of the fragment, past 65,536' => ['', $groups('roll', 2) . $table(0x2B, $one . pack('n2N2', 2, 4, 0x10002, 0)), true],
			'of a track, past 65,536' => [$groups('roll', 2) . $table(0x2B, $one . pack('n2N2', 2, 4, 0x10002, 0)), '', false],
		];
		$faults = [];
		foreach ($isKept as $case => [$stbl, $traf, $kept]) {
			$file = $movie($stbl, $traf);
			$report = array_keys($file->getUnreadData());
			if ($report !== ($kept ? [] : ['boxes of unknown purpose']) || $file->clearPrivateData() !== ($kept ? 0 : 1) || $file->clearPrivateData() !== 0) {
				$faults[] = $case;
			}
		}
		self::assertSame([], $faults);
	}

	public function testListsOfMoreSamplesThanArePassedOverAreSaidToBeThere(): void
	{
		// A fragment may state any number of samples without a byte to show for them, and a
		// list for them is as long as that: a million bytes of it stayed without a word.
		$groups = $this->fullBox('sgpd', 'roll' . pack('NN', 1, 255) . str_repeat('g', 255), 1);
		$table = fn (int $samples): string => $this->box('csgp', pack('N', 0x29) . 'roll' . pack('Nnn', 1, $samples, $samples) . str_repeat('t', $samples));
		$depends = fn (int $samples): string => $this->fullBox('sdtp', str_repeat("\x24", $samples));
		$movie = fn (string $stbl, int $samples, string ...$trafs): TBMFF => TBMFF::fromString($this->ftyp('isom', 'isom')
			. $this->box('moov', $this->box('trak', $this->box('mdia', $this->box('minf', $this->box('stbl', $this->fullBox('stsz', pack('NN', 4, 5000)) . $groups . $stbl)))))
			. implode('', array_map(fn (string $traf): string => $this->box('moof', $this->box('traf', $this->fullBox('trun', pack('N', $samples)) . $traf)), $trafs)));
		$most = TBMFF::MaxSampleLists;
		$cases = [
			'the most' => [$movie('', $most, $table($most - 16)), ''],
			'one more' => [$movie('', $most, $table($most - 15)), '1 box, 4105 bytes'],
			'the most that depend on others' => [$movie('', $most - 4, $depends($most - 4)), ''],
			'one more that does' => [$movie('', $most - 3, $depends($most - 3)), '1 box, 4105 bytes'],
			'of two fragments' => [$movie('', 2047, $depends(2047), $depends(2047)), '2 boxes, 4118 bytes'],
			'groups of a track' => [$movie($table($most - 15), 0), '1 box, 4105 bytes'],
			'what was always kept of a track' => [$movie($depends(5000), 0), ''],
		];
		foreach ($cases as $case => [$file, $said]) {
			$bytes = $file->toBinary();
			$report = $file->getUnreadData();
			self::assertSame($said === '' ? [] : [TBMFF::OpaqueData], array_keys($report), $case);
			self::assertSame($said, substr((string) reset($report), 0, strlen($said)), $case);
			self::assertSame([0, true], [$file->clearPrivateData(), $file->toBinary() === $bytes], $case);
		}
		// One that goes is reported as what it goes as, and is none of them.
		$file = $movie('', 3000, $depends(3000) . $depends(3000));
		self::assertSame(['boxes after the first of their kind'], array_keys($file->getUnreadData()));
	}

	public function testTheReferenceOfAReferenceMovieIsCountedAsLongAsItSays(): void
	{
		// The name of the other movie, as long as the box says it is: what follows it is of
		// unknown purpose.  One said to be longer than the box, and one of a type no movie
		// has, is a name from where the box stops saying what is known.
		$movie = fn (string $payload): string => $this->ftyp('qt  ') . $this->box('moov', $this->box('mvhd', str_repeat("\0", 100)) . $this->box('rmra', $this->box('rmda', $this->box('rdrf', $payload))));
		$cases = [
			[pack('N', 0) . 'url ' . pack('N', 6) . 'a.movie' . 'SECRET', 6, 'a.movi', 1],
			[pack('N', 0) . 'url ' . pack('N', 99) . 'SECRET', 10, 'SECRET', 0],
			[pack('N', 0) . 'SECR' . pack('N', 2) . 'ET', 10, 'SECR', 0],
		];
		foreach ($cases as [$payload, $length, $kept, $count]) {
			$file = TBMFF::fromString($movie($payload));
			self::assertSame($length, $file->getDataReferenceLength());
			self::assertSame($count === 0 ? [] : [TBMFF::DefinedExcess], array_keys($file->getUnreadData()));
			self::assertSame($count, $file->clearPrivateData());
			self::assertStringContainsString($kept, $file->toBinary());
			self::assertSame($count === 1, !str_contains($file->toBinary(), 'SECR'));
			$file->setRemoveDataReferences(true);
			self::assertSame(1, $file->clearPrivateData());
			self::assertStringNotContainsString($kept, $file->toBinary());
			self::assertSame(0, $file->getDataReferenceLength());
		}

		// A movie may say where its object descriptor is, in the place of what it is.
		$movie = fn (string $tail): string => $this->ftyp('isom', 'isom') . $this->box('moov', $this->box('mvhd', str_repeat("\0", 100)) . $this->fullBox('iods', "\x10\x0E\0\x6F\x0Bhttp://a.b/" . $tail));
		$file = TBMFF::fromString($movie('SECRET'));
		self::assertSame(11, $file->getDataReferenceLength());
		self::assertSame([TBMFF::DefinedExcess], array_keys($file->getUnreadData()));
		self::assertSame(1, $file->clearPrivateData());
		self::assertSame($movie("\0\0\0\0\0\0"), $file->toBinary());
		$file->setRemoveDataReferences(true);
		self::assertSame(1, $file->clearPrivateData());
		self::assertStringNotContainsString('a.b', $file->toBinary());
	}

	public function testABoxOfAnotherKindInWhatSaysHowATrackIsPlayedIsKeptAndSaidToBeThere(): void
	{
		// The groups a track is of, the sizes it is shown at and the header of QuickTime's
		// own media may hold more kinds than are known here, and a player may need them.
		// They were made free space.  What is no box in them goes.
		$track = fn (string $trgr, string $gmhd): string => $this->ftyp('qt  ') . $this->box('moov', $this->box('mvhd', str_repeat("\0", 100))
			. $this->box('trak', $this->box('trgr', $trgr) . $this->box('tapt', $this->fullBox('clef', '12345678') . $this->box('zzzz', 'KEEP')) . $this->box('mdia', $this->box('minf', $this->box('gmhd', $gmhd)))));
		$group = $this->fullBox('msrc', pack('N', 1));
		$other = $this->fullBox('2dsr', pack('N', 1) . 'KEEP');
		$bytes = $track($group . $other, $this->box('tmcd', 'KEEP') . $this->box('zzzz', 'KEEP'));
		$file = TBMFF::fromString($bytes);
		$said = '4 boxes, 56 bytes: a box of a kind this library does not know in what says how a track is played: kept, since nothing is shown without it, with whatever else it holds';
		self::assertSame([TBMFF::OpaqueData => $said], $file->getUnreadData());
		self::assertSame(0, $file->clearPrivateData());
		self::assertSame($bytes, $file->toBinary());

		$file = TBMFF::fromString($track('SECRET', $this->box('text', str_repeat("\0", 36)) . 'SECRET'));
		$file->clearPrivateData();
		self::assertSame($track("\0\0\0\0\0\0", $this->box('text', str_repeat("\0", 36)) . "\0\0\0\0\0\0"), $file->toBinary());
	}

	/** A protected movie of two samples, its vectors of a length, with boxes in the tables of its track, in the track and after the movie box. */
	private function protectedMovie(int $vector, string $inTable = '', string $inTrack = '', string $after = ''): string
	{
		$description = $vector < 0 ? '' : $this->box('stsd', "\0\0\0\0\0\0\0\1" . $this->box('encv', $this->box('tenc', "\0\0\0\0\0\0\1" . chr($vector) . str_repeat('K', 16))));
		return $this->ftyp('isom', 'isom') . $this->box('moov', $this->box('mvhd', str_repeat("\0", 100)) . $this->box('trak', $inTrack
			. $this->box('mdia', $this->box('minf', $this->box('stbl', $description . $this->fullBox('stsz', pack('NN', 4, 2)) . $inTable))))) . $after;
	}

	public function testWhatSamplesAreDecryptedByIsKeptWhereverItLies(): void
	{
		// In the tables of a track, where a movie of no fragments has it: made free space,
		// the movie could not be decrypted any more.  How long the vector of a sample is is
		// what the description of the samples says.
		$fragment = fn (string $senc): string => $this->box('moof', $this->box('traf', $this->fullBox('trun', pack('N', 1)) . $this->fullBox('trun', pack('N', 1)) . $senc));
		foreach ([8, 16] as $vector) {
			$parts = str_repeat("\1", $vector) . pack('nnN', 1, 5, 9);
			foreach ([0 => str_repeat("\1", 2 * $vector), 2 => $parts . $parts] as $flags => $vectors) {
				$senc = fn (string $tail): string => $this->box('senc', pack('NN', $flags, 2) . $vectors . $tail);
				foreach (['stbl', 'trak', 'traf'] as $where) {
					$movie = fn (string $tail): string => $this->protectedMovie($vector, $where === 'stbl' ? $senc($tail) : '', $where === 'trak' ? $senc($tail) : '', $where === 'traf' ? $fragment($senc($tail)) : '');
					$file = TBMFF::fromString($movie(''));
					self::assertSame([[], 0], [$file->getUnreadData(), $file->clearPrivateData()], $where);
					self::assertSame($movie(''), $file->toBinary());
					$file = TBMFF::fromString($movie('SECRET-SECRET-SECRET'));
					self::assertSame([[TBMFF::DefinedExcess], 1], [array_keys($file->getUnreadData()), $file->clearPrivateData()], $where);
					self::assertSame($movie(str_repeat("\0", 20)), $file->toBinary());
				}
			}
		}
	}

	public function testWhatSamplesAreDecryptedByIsCutOnlyWhereItsLengthIsKnown(): void
	{
		// More vectors than there are samples, and vectors no description states the length
		// of, are kept and said to be there; so is a list that may be longer than it seems.
		$fragment = fn (string $senc, string $more = ''): string => $this->box('moof', $this->box('traf', $this->fullBox('trun', pack('N', 2)) . $more . $senc));
		$senc = $this->box('senc', pack('NN', 0, 2) . str_repeat("\1", 16));
		$tail = $this->box('senc', pack('NN', 0, 2) . str_repeat("\1", 16) . 'KEEP');
		$keys = $this->fullBox('sgpd', 'seig' . pack('NN', 20, 1) . "\0\0\1\x08" . str_repeat('K', 16), 1);
		$cases = [
			'more than the samples' => [$this->protectedMovie(8, $this->box('senc', pack('NN', 0, 3) . str_repeat("\1", 24))), true],
			'more than the samples of a fragment' => [$this->protectedMovie(8, '', '', $fragment($this->box('senc', pack('NN', 0, 3) . str_repeat("\1", 24)))), true],
			'a movie that is not protected' => [$this->protectedMovie(-1, '', $senc), true],
			'a fragment of one' => [$this->protectedMovie(-1, '', '', $fragment($senc)), true],
			'flags it does not have' => [$this->protectedMovie(8, $this->box('senc', pack('NN', 1, 2) . str_repeat("\1", 16))), true],
			'flags it does not have, and the parts of samples' => [$this->protectedMovie(8, $this->box('senc', pack('NN', 3, 2) . str_repeat(str_repeat("\1", 8) . pack('nnN', 1, 5, 9), 2))), true],
			'a fragment with no movie' => [$this->ftyp('isom', 'isom') . $fragment($senc), false],
			'a fragment with no movie, and more' => [$this->ftyp('isom', 'isom') . $fragment($tail), true],
			'keys by group' => [$this->protectedMovie(0, $keys . $senc), false],
			'keys by group, and more' => [$this->protectedMovie(0, $keys . $tail), true],
			'keys by group in a fragment' => [$this->protectedMovie(0, '', '', $fragment($senc, $keys)), false],
			'keys by group in the movie of a fragment' => [$this->protectedMovie(0, $keys, '', $fragment($senc)), false],
			'keys by group in the movie of a fragment, and more' => [$this->protectedMovie(0, $keys, '', $fragment($tail)), true],
		];
		foreach ($cases as $case => [$bytes, $isSaid]) {
			$file = TBMFF::fromString($bytes);
			self::assertSame($isSaid ? [TBMFF::OpaqueData] : [], array_keys($file->getUnreadData()), $case);
			self::assertSame(0, $file->clearPrivateData(), $case);
			self::assertSame($bytes, $file->toBinary(), $case);
		}
	}

	public function testWhatSamplesAreDecryptedByIsAsLongAsTheLongestListOfThem(): void
	{
		// Two descriptions, and two lengths a vector may have: cut at the shorter, half of
		// the vectors were taken for what follows them.
		$entry = fn (int $vector): string => $this->box('encv', $this->box('tenc', "\0\0\0\0\0\0\1" . chr($vector) . str_repeat('K', 16)));
		$movie = fn (string $tail): string => $this->ftyp('isom', 'isom') . $this->box('moov', $this->box('mvhd', str_repeat("\0", 100)) . $this->box('trak', $this->box('mdia', $this->box('minf', $this->box(
			'stbl',
			$this->box('stsd', "\0\0\0\0\0\0\0\2" . $entry(16) . $entry(8)) . $this->fullBox('stsz', pack('NN', 4, 2)) . $this->box('senc', pack('NN', 0, 2) . str_repeat("\1", 32) . $tail)
		)))));
		$file = TBMFF::fromString($movie('SECRET'));
		self::assertSame(1, $file->clearPrivateData());
		self::assertSame($movie("\0\0\0\0\0\0"), $file->toBinary());
	}

	public function testTheReservedTimesOfAMovieHeaderAreTimesOnlyInQuickTime(): void
	{
		// The base format reserves six numbers after the matrix, as zeros; QuickTime gives
		// them to the times of a preview, a poster frame, a selection and the current
		// place, each within the movie.
		$header = fn (int $version, int $duration, array $times): string => $this->box('mvhd', $version === 1
			? "\x01\0\0\0" . str_repeat("\0", 20) . pack('J', $duration) . str_repeat("\0", 52) . pack('N6', ...$times) . pack('N', 2)
			: str_repeat("\0", 16) . pack('N', $duration) . str_repeat("\0", 52) . pack('N6', ...$times) . pack('N', 2));
		$movie = fn (string $brand, string $mvhd): string => $this->ftyp($brand, $brand) . $this->box('moov', $mvhd) . $this->box('mdat', 'media');
		$within = [10, 20, 30, 40, 50, 60];
		$cases = [
			'QuickTime, within the movie' => [$movie('qt  ', $header(0, 100, $within)), false],
			'QuickTime, a long header, within' => [$movie('qt  ', $header(1, 100, $within)), false],
			'QuickTime, a preview that runs past the end' => [$movie('qt  ', $header(0, 100, [90, 20, 0, 0, 0, 0])), true],
			'QuickTime, a poster past the end' => [$movie('qt  ', $header(0, 100, [0, 0, 101, 0, 0, 0])), true],
			'QuickTime, a selection that runs past the end' => [$movie('qt  ', $header(0, 100, [0, 0, 0, 60, 41, 0])), true],
			'QuickTime, a current time past the end' => [$movie('qt  ', $header(0, 100, [0, 0, 0, 0, 0, 101])), true],
			'the base format, any number' => [$movie('isom', $header(0, 100, [0, 0, 0, 0, 0, 1])), true],
			'the base format, zeros' => [$movie('isom', $header(0, 100, [0, 0, 0, 0, 0, 0])), false],
			'a header of no version this class reads' => [$movie('isom', "\x02" . substr($header(0, 100, $within), 1)), false],
			'a header cut short' => [$movie('isom', $this->box('mvhd', str_repeat("\x01", 40))), false],
		];
		$wrong = [];
		foreach ($cases as $name => [$bytes, $reported]) {
			$file = TBMFF::fromString($bytes);
			if (isset($file->getUnreadData()[TBMFF::ReservedData]) !== $reported) {
				$wrong[] = $name;
			}
		}
		self::assertSame([], $wrong);

		$file = TBMFF::fromString($bytes = $cases['the base format, any number'][0]);
		self::assertStringStartsWith('1 run, 24 bytes: ', $file->getUnreadData()[TBMFF::ReservedData]);
		self::assertSame(1, $file->clearPrivateData(TPrivacyCategory::UnknownBlock));
		self::assertSame(strlen($bytes), strlen($out = $file->toBinary()));
		self::assertStringContainsString(str_repeat("\0", 24) . pack('N', 2), $out);
		self::assertSame([], TBMFF::fromString($out)->getUnreadData());
	}

	public function testTheAtomsAndKeysCamerasAndEditorsWriteAreCleanedByTheirCategory(): void
	{
		// A drone's position, a camera's serial number and maker note, an editor's names
		// and dates: each is removed by the category it falls under and by no other.
		$atoms = [
			"\xA9fpt" => TPrivacyCategory::Location, 'slno' => TPrivacyCategory::SerialNumber, 'PXMN' => TPrivacyCategory::MakerNote,
			'thmb' => TPrivacyCategory::Thumbnail, 'CNCV' => TPrivacyCategory::Software, 'date' => TPrivacyCategory::Timestamp,
			'GoPr' => TPrivacyCategory::CameraModel, 'keyw' => TPrivacyCategory::Description, "\xA9com" => TPrivacyCategory::Author,
		];
		$keys = [
			'com.apple.quicktime.location.date' => TPrivacyCategory::Location | TPrivacyCategory::Timestamp,
			'com.apple.quicktime.artwork' => TPrivacyCategory::Thumbnail, 'com.apple.quicktime.encoder' => TPrivacyCategory::Software,
		];
		$udta = '';
		foreach (array_keys($atoms) as $type) {
			$udta .= $this->atom($type, "SECRET-$type");
		}
		$names = $values = '';
		foreach (array_keys($keys) as $i => $key) {
			$names .= $this->box('mdta', $key);
			$values .= $this->box(pack('N', $i + 1), $this->box('data', pack('NN', 1, 0) . "SECRET-$key"));
		}
		$keyed = $this->box('meta', $this->box('hdlr', str_repeat("\0", 8) . 'mdta' . str_repeat("\0", 13))
			. $this->box('keys', pack('NN', 0, count($keys)) . $names) . $this->box('ilst', $values));
		$movie = $this->ftyp('qt  ', 'qt  ') . $this->box('moov', $this->box('mvhd', str_repeat("\0", 100)) . $keyed . $this->box('udta', $udta)) . $this->box('mdat', str_repeat("\x11", 32));
		self::assertSame([], TBMFF::fromString($movie)->getUnreadData());

		$removed = [];
		foreach ([TPrivacyCategory::Location, TPrivacyCategory::Timestamp, TPrivacyCategory::SerialNumber, TPrivacyCategory::MakerNote, TPrivacyCategory::Thumbnail,
			TPrivacyCategory::Software, TPrivacyCategory::CameraModel, TPrivacyCategory::Description, TPrivacyCategory::Author] as $category) {
			$out = TBMFF::fromString($movie);
			$out->clearPrivateData($category);
			$bytes = $out->toBinary();
			foreach ($atoms + $keys as $name => $by) {
				if (str_contains($bytes, "SECRET-$name") === (bool) ($by & $category)) {
					$removed[] = "$name by $category";
				}
			}
		}
		self::assertSame([], $removed, 'each is removed by its own categories, and by those alone');
	}

	public function testTheRowsOfEveryTableCountAsPartsOfTheFile(): void
	{
		// A row of a table is a few bytes in the file and an array of numbers once read, and
		// no box counts it: 600,000 rows in six megabytes passed the memory limit of the
		// process, which no caller can catch.  Each is a part of the file like a box.
		$entries = [$this->infe(1, 'hvc1', 'image')];
		$located = fn (int $rows): string => $this->still($entries, fn (int $at): string => $this->fullBox('iloc', chr(0x44) . chr(0x40) . pack('n', 1 + $rows)
			. $this->row(1, null, $at, [0, 5]) . implode('', array_map(fn (int $i): string => $this->row(100 + $i, null, 0, [0, 0]), range(1, $rows)))), '', 'media');
		$associated = fn (int $rows): string => $this->heifWithProperties([$this->fullBox('ispe', pack('NN', 6, 4))], $this->ipma(1, array_fill(0, $rows, [false, 1])));
		$referring = fn (int $rows): string => $this->still($entries, fn (int $at): string => $this->iloc([[1, $at, 0, 5]]), $this->reference('dimg', 1, ...range(2, 1 + $rows)), 'media');
		$tables = ['item locations' => $located, 'property associations' => $associated, 'item references' => $referring, 'keys' => fn (int $rows): string => $this->keyedMovie($rows)];
		foreach ($tables as $what => $build) {
			self::assertGreaterThanOrEqual(59, $this->countParts($build(60)) - $this->countParts($build(1)), $what);
			try {
				TImageFile::setMaxParts(40);
				TBMFF::fromString($build(60));
				self::fail("$what: sixty rows under a ceiling of forty");
			} catch (TIOException $e) {
				self::assertStringContainsString('TImageFile::setMaxParts()', $e->getMessage(), $what);
			} finally {
				TImageFile::setMaxParts(null);
			}
		}

		// The extents of an item are rows as well: past the ceiling the item is not
		// located, and reads as holding nothing, while the others read as they are.
		$split = $this->still([$this->infe(1, 'hvc1', 'image'), $this->infe(2, TBMFFItem::ExifType, 'Exif')], fn (int $at): string => $this->fullBox('iloc', chr(0x44) . chr(0x40) . pack('n', 2)
			. $this->row(1, null, $at, [0, 5]) . $this->row(2, null, $at, ...array_fill(0, 60, [0, 1]))), '', 'media');
		try {
			TImageFile::setMaxParts(40);
			$file = TBMFF::fromString($split);
			self::assertSame([], $file->getItem(TBMFFItem::ExifType)?->getExtents());
			self::assertSame('media', $file->getItemData($file->getItem('hvc1')));
		} finally {
			TImageFile::setMaxParts(null);
		}
		self::assertCount(60, TBMFF::fromString($split)->getItem(TBMFFItem::ExifType)?->getExtents());
	}

	public function testItemEntriesAreReadWhereTheyLieAndCountedOnce(): void
	{
		// An entry is read in the table and makes one item and no box: read as a box as
		// well, each was held twice, and under a count of its own that its table's length raised.
		$entries = array_map(fn (int $id): string => $this->infe($id, 'hvc1', 'image'), range(1, 30));
		$bytes = $this->still($entries, fn (int $at): string => $this->iloc([[1, $at, 0, 5]]), '', 'media');
		$one = $this->still([$entries[0]], fn (int $at): string => $this->iloc([[1, $at, 0, 5]]), '', 'media');
		self::assertSame(29, $this->countParts($bytes) - $this->countParts($one));
		self::assertCount(30, TBMFF::fromString($bytes)->getItems());
		self::assertSame([], TBMFF::fromString($bytes)->getBox(TBMFF::MetaBox)?->getChild(TBMFF::ItemInfoBox)?->getChildren());
	}

	public function testAStillWhoseMediaComesBeforeItsTablesIsEditedWithoutMovingThePicture(): void
	{
		// The format fixes no order of the two.  An edit that resizes the tables then moves
		// nothing that lies ahead of them, and an offset "corrected" for the growth led
		// into the middle of the picture, which no longer decoded.
		$ftyp = $this->ftyp();
		$data = 'picture bytes';
		$bytes = $ftyp . $this->box('mdat', $data) . $this->meta(
			$this->iinf($this->infe(1, 'hvc1', 'image')),
			$this->iloc([[1, strlen($ftyp) + 8, 0, strlen($data)]]),
			$this->fullBox('pitm', pack('n', 1)),
		);
		$bmff = TBMFF::fromString($bytes);
		$bmff->setEXIF($this->exif());                       // a new item: the tables grow
		$packet = (new TXMP())->toPacketText();
		$bmff->setXmpText($packet);                          // and again, now with an item after them
		$bmff->setICCProfile(ICCProfileBuilder::sRgb());
		$out = $bmff->toBinary();

		self::assertSame(strlen($ftyp) + 8, strpos($out, $data), 'the picture is where it was');
		$round = TBMFF::fromString($out);
		self::assertSame($data, $round->getItemData($this->pictureItem($round)));
		self::assertSame('A. Photographer', $round->getEXIF()?->getValueByName('Artist'));
		self::assertSame($packet, $round->getXmpText());
		self::assertSame(ICCProfileBuilder::sRgb(), $round->getICCProfile());
		self::assertSame([], $round->getUnreadData());
	}

	public function testAnItemStoredInTheTablesOrAcrossThemRefusesAResizeOfThem(): void
	{
		// An item that lies inside the box that changes its length, or on both sides of
		// it, has no one correction: the edit is refused and undone.
		$ftyp = $this->ftyp();
		$inside = fn (int $from, int $length): string => $ftyp . $this->meta(
			$this->iinf($this->infe(1, 'hvc1', 'image')),
			$this->iloc([[1, $from, 0, $length]]),
			$this->fullBox('pitm', pack('n', 1)),
		) . $this->box('mdat', 'picture bytes');
		foreach (['in the tables' => $inside(strlen($ftyp) + 12, 20), 'across their end' => $inside(strlen($ftyp) + 40, 400)] as $what => $bytes) {
			$bmff = TBMFF::fromString($bytes);
			try {
				$bmff->setICCProfile(ICCProfileBuilder::sRgb());
				self::fail($what);
			} catch (TIOException $e) {
				self::assertStringContainsString('would move the hvc1 item, which is not stored wholly after it', $e->getMessage(), $what);
			}
			self::assertSame($bytes, $bmff->toBinary(), "$what: the edit is undone");
		}
	}

	public function testAMovieWhoseMediaIsCutShortIsReadAsItIsAndNothingIsWrittenAfterIt(): void
	{
		// An interrupted download: the media data box states more than the file holds.
		// Left among the bytes that are no box, it was not seen to follow the movie box,
		// and an edit pushed the samples the movie's tables address.
		$media = pack('N', 4096) . 'mdat' . str_repeat("\x11", 32);
		$bytes = $this->ftyp('isom', 'isom', 'mp41')
			. $this->box('moov', $this->box('mvhd', str_repeat("\0", 100)) . $this->box('udta', $this->atom("\xA9nam", 'a title') . $this->atom("\xA9xyz", '+48.1+009.5/')))
			. $media;
		$bmff = TBMFF::fromString($bytes);
		$boxes = $bmff->getBoxes();
		self::assertSame('mdat', end($boxes)->getType());
		self::assertTrue(end($boxes)->getIsCutShort());
		self::assertSame(str_repeat("\x11", 32), end($boxes)->getPayload());
		self::assertSame(0, $bmff->getTrailingLength());
		self::assertSame($bytes, $bmff->toBinary(), 'a file that was only read is the bytes it was');

		// The movie box may not grow: the media follows it.
		try {
			$bmff->setUserDataValue(TBMFF::KeyTitle, 'a title that is longer than the one it had');
			self::fail('the movie box grew ahead of its media');
		} catch (TIOException $e) {
			self::assertStringContainsString('would move the media', $e->getMessage());
		}
		// And nothing can follow a box that says the rest of the file is its own.
		foreach ([fn () => $bmff->setXmpText('<x:xmpmeta xmlns:x="adobe:ns:meta/"/>'), fn () => $bmff->setBoxes([...$bmff->getBoxes(), new TBMFFFileBox('free')])] as $write) {
			try {
				$write();
				self::fail('a box was written after one that is cut short');
			} catch (TIOException $e) {
				self::assertStringContainsString('Nothing can be written after the mdat box', $e->getMessage());
			}
		}
		self::assertSame($bytes, $bmff->toBinary(), 'every refused edit is undone');

		// A scrub gives up the place and the media stays where the tables say it is.
		self::assertSame(1, $bmff->clearPrivateData(TPrivacyCategory::Location));
		$out = $bmff->toBinary();
		self::assertSame(strlen($bytes), strlen($out));
		self::assertSame(strpos($bytes, $media), strpos($out, $media));
		self::assertStringNotContainsString('+48.1', $out);

		// Only a media data box is read so: the beginning of any other box is bytes after the last.
		$other = TBMFF::fromString($this->movie() . pack('N', 4096) . 'uuid' . 'SECRET');
		self::assertSame(14, $other->getTrailingLength());
		self::assertCount(3, $other->getBoxes());
	}

	public function testBytesAfterTheLastBoxOfAMovieAreNotMovedByAnEdit(): void
	{
		// What follows the last box may be the samples of a movie written without a media
		// data box around them, and its tables address them like any others.
		$tail = 'bytes that are no box';
		$bytes = $this->ftyp('isom', 'isom', 'mp41') . $this->box('mdat', str_repeat("\x11", 32))
			. $this->box('moov', $this->box('mvhd', str_repeat("\0", 8)) . $this->box('trak', $this->box('tkhd', str_repeat("\0", 84))) . $this->box('udta', $this->atom("\xA9nam", 'a title'))) . $tail;
		$bmff = TBMFF::fromString($bytes);
		foreach ([fn () => $bmff->setUserDataValue(TBMFF::KeyTitle, 'a longer title than before'), fn () => $bmff->setXmpText('<x:xmpmeta xmlns:x="adobe:ns:meta/"/>')] as $what => $write) {
			try {
				$write();
				self::fail("edit $what moved the bytes after the last box");
			} catch (TIOException $e) {
				self::assertMatchesRegularExpression('/would move the media|ends in bytes that are no whole box/', $e->getMessage());
			}
			self::assertSame($bytes, $bmff->toBinary());
		}
		// A still's tables say what is stored there, and nothing of this one is.
		$still = TBMFF::fromString($this->heif() . $tail);
		$still->setXmpText('<x:xmpmeta xmlns:x="adobe:ns:meta/"/>');
		$round = TBMFF::fromString($still->toBinary());
		self::assertSame('<x:xmpmeta xmlns:x="adobe:ns:meta/"/>', $round->getXmpText());
		self::assertStringEndsWith($tail, $round->toBinary());
	}

	public function testABoxThatRanToTheEndOfTheFileStatesItsLengthOnceSomethingFollowsIt(): void
	{
		// A size of zero means "to the end of the file".  A box appended after one that
		// said so was taken for its payload when the file was next read, and the packet
		// a setter had accepted read back as none.
		$media = str_repeat("\x11", 32);
		$bytes = $this->ftyp('isom', 'isom', 'mp41') . $this->box('moov', $this->box('mvhd', str_repeat("\0", 100))) . pack('N', 0) . 'mdat' . $media;
		$bmff = TBMFF::fromString($bytes);
		self::assertSame($bytes, $bmff->toBinary());
		$bmff->setXmpText('<x:xmpmeta xmlns:x="adobe:ns:meta/"/>');
		$out = $bmff->toBinary();

		self::assertSame(strpos($bytes, $media), strpos($out, $media), 'the media has not moved');
		self::assertStringContainsString(pack('N', 8 + strlen($media)) . 'mdat', $out, 'four bytes of its header say what it holds');
		self::assertSame('<x:xmpmeta xmlns:x="adobe:ns:meta/"/>', TBMFF::fromString($out)->getXmpText());
	}

	public function testBytesAfterTheLastBoxAroundAnItemStoredThereAreTrailingData(): void
	{
		// An item stored after the last box names its own bytes there and no others: what
		// lies before them becomes zeros, so they do not move, and what follows is cut off.
		$ftyp = $this->ftyp();
		$data = 'picture bytes';
		$gap = 'SECRET-gap';
		$tables = fn (int $at): string => $this->meta(
			$this->iinf($this->infe(1, 'hvc1', 'image')),
			$this->iloc([[1, $at + strlen($gap), 0, strlen($data)]]),
			$this->fullBox('pitm', pack('n', 1))
		);
		$bytes = $ftyp . $tables(strlen($ftyp) + strlen($tables(0))) . $gap . $data . 'SECRET-tail';
		$file = TBMFF::fromString($bytes);
		self::assertSame(strlen($gap) + 11, $file->getTrailingLength());
		self::assertSame('21 bytes that are no box', $file->getUnreadData(TPrivacyCategory::TrailingData)['data after the last box']);
		self::assertSame(1, $file->clearPrivateData(TPrivacyCategory::TrailingData));
		$out = $file->toBinary();
		self::assertSame(substr($bytes, 0, -11 - strlen($data) - strlen($gap)) . str_repeat("\0", strlen($gap)) . $data, $out);
		self::assertSame($data, TBMFF::fromString($out)->getItemData(TBMFF::fromString($out)->getItem('hvc1')));
		self::assertSame(0, TBMFF::fromString($out)->getTrailingLength());

		// Fewer than eight zeroed, with the picture, read as a box that runs to the end:
		// one the picture is stored in, which is not taken out with it.
		$short = TBMFF::fromString($ftyp . $tables(strlen($ftyp) + strlen($tables(0)) - strlen($gap) + 4) . 'SECR' . $data . 'SECRET-tail');
		self::assertTrue($short->removeTrailingData());
		self::assertSame("\0\0\0\0" . $data, $short->getTrailingData());
		$again = TBMFF::fromString($short->toBinary());
		self::assertSame([[], 0, $data], [$again->getUnreadData(), $again->clearPrivateData(TPrivacyCategory::Unread), $again->getItemData($again->getItem('hvc1'))]);

		// In a movie the tables that address its media are not read, and all of it is trailing data.
		$movie = TBMFF::fromString($this->ftyp('isom', 'isom') . $this->box('moov', $this->box('mvhd', str_repeat("\0", 100))
			. $this->box('trak', '')) . $this->box('mdat', 'media') . 'SECRET-after');
		self::assertSame(12, $movie->getTrailingLength());
		self::assertTrue($movie->removeTrailingData());
		self::assertSame('', $movie->getTrailingData());
	}

	public function testARowOfNoItemDoesNotMakeAPictureAfterTheLastBoxTrailingData(): void
	{
		// A row of an id no entry describes names nothing.  Read among the rows that locate
		// items, one that named no place in any file made the table say nothing of where
		// they lie, and the picture stored after the last box was cut off as trailing data.
		$ftyp = $this->ftyp();
		$data = 'picture bytes';
		$gap = 'SECRET-gap';
		$row = static fn (int $id, int $at, int $length): string => pack('n', $id) . pack('n', 0) . pack('N', 0) . pack('n', 1) . pack('N', $at) . pack('J', $length);
		$tables = fn (int $at): string => $this->meta(
			$this->iinf($this->infe(1, 'hvc1', 'image')),
			$this->fullBox('iloc', "\x48\x40" . pack('n', 2) . $row(1, $at + strlen($gap), strlen($data)) . $row(9, 0, 1 << 62)),
			$this->fullBox('pitm', pack('n', 1))
		);
		$bytes = $ftyp . $tables(strlen($ftyp) + strlen($tables(0))) . $gap . $data . 'SECRET-tail';
		$file = TBMFF::fromString($bytes);
		self::assertSame('21 bytes that are no box', $file->getUnreadData(TPrivacyCategory::TrailingData)['data after the last box']);
		self::assertSame(1, $file->clearPrivateData(TPrivacyCategory::TrailingData));
		$out = $file->toBinary();
		self::assertSame(substr($bytes, 0, -11 - strlen($data) - strlen($gap)) . str_repeat("\0", strlen($gap)) . $data, $out);
		self::assertSame($data, TBMFF::fromString($out)->getItemData(TBMFF::fromString($out)->getItem('hvc1')));

		// Nor is a box of no type the format defines, that the picture is stored in, taken
		// out whole as a box of unknown purpose.
		$bytes = $ftyp . $tables(strlen($ftyp) + strlen($tables(0)) + 8) . $this->box('zzzz', $gap . $data);
		$file = TBMFF::fromString($bytes);
		self::assertSame(1, $file->clearPrivateData(TPrivacyCategory::UnknownBlock));
		$out = $file->toBinary();
		self::assertSame(substr($bytes, 0, -strlen($data) - strlen($gap)) . str_repeat("\0", strlen($gap)) . $data, $out);
	}

	/**
	 * A still whose item is stored after its last box, behind bytes that are given.
	 * @param string $before What lies between the last box and the item.
	 * @param string $data The item's bytes.
	 * @param string $after What follows them.
	 * @param ?int $from Where in what lies before them the item begins; null for after it.
	 * @param ?string $head The boxes ahead of `meta`; null for a file type box.
	 */
	private function stillAfterItsLastBox(string $before, string $data, string $after = '', ?int $from = null, ?string $head = null): string
	{
		$ftyp = $head ?? $this->ftyp();
		$from ??= strlen($before);
		$tables = fn (int $at): string => $this->meta(
			$this->iinf($this->infe(1, 'hvc1', 'image')),
			$this->iloc([[1, $at + $from, 0, strlen($before) - $from + strlen($data)]]),
			$this->fullBox('pitm', pack('n', 1))
		);
		return $ftyp . $tables(strlen($ftyp) + strlen($tables(0))) . $before . $data . $after;
	}

	public function testABoxAnItemIsStoredInIsNotRemovedWithIt(): void
	{
		// Eight zero bytes read as a box of no type that runs to the end of the file, and
		// four as a box that does whose type is the bytes that follow them: a scrub of
		// everything blanked either as a box of unknown purpose, and the picture stored
		// after it with it.  Zeros are no box; and a box an item is stored in is where the
		// item is stored, emptied of what no item names and of nothing else.
		$data = 'picture bytes';
		$found = [];
		foreach (['ten zeros' => [str_repeat("\0", 10), ''], 'five zeros' => ["\0\0\0\0\0", ''], 'a box' => [pack('N', 14 + strlen($data)) . 'abcd' . 'SECRET', 'SECRET-tail']] as $what => [$before, $after]) {
			$bytes = $this->stillAfterItsLastBox($before, $data, $after);
			foreach (['whole' => TBMFF::fromString($bytes), 'lazy' => TBMFF::fromStreamLazy(TestIOHelper::dataResource($bytes))] as $how => $file) {
				$reported = array_keys($file->getUnreadData());
				$file->clearPrivateData();
				$out = $file->toBinary();
				$again = TBMFF::fromString($out);
				$found["$what, $how"] = [$reported, strlen($out) === strlen($bytes) - strlen($after), $again->getItemData($again->getItem('hvc1')), $again->getUnreadData(), $again->clearPrivateData(), str_contains($out, 'SECRET')];
			}
		}
		$kept = [[], true, $data, [], 0, false];
		$box = [['media data no item names', 'data after the last box'], true, $data, [], 0, false];
		self::assertSame(['ten zeros, whole' => $kept, 'ten zeros, lazy' => $kept, 'five zeros, whole' => $kept, 'five zeros, lazy' => $kept, 'a box, whole' => $box, 'a box, lazy' => $box], $found);
		// The zeros are the bytes after the last box, and are left as they are.
		$zeros = TBMFF::fromString($this->stillAfterItsLastBox(str_repeat("\0", 10), $data));
		self::assertSame(str_repeat("\0", 10) . $data, $zeros->getTrailingData());

		// Padding, a uuid box of another writer's, and a box of a movie that is none of its own.
		$found = [];
		$movie = $this->ftyp('isom', 'isom') . $this->box('moov', $this->box('mvhd', str_repeat("\0", 100)) . $this->box('trak', ''));
		foreach (['free' => ['free', '', null], 'uuid' => ['uuid', str_repeat("\x42", 16), null], 'movie' => ['abcd', '', $movie]] as $what => [$type, $user, $head]) {
			$file = TBMFF::fromString($this->stillAfterItsLastBox(pack('N', 14 + strlen($user) + strlen($data)) . $type . $user . 'SECRET', $data, '', null, $head));
			$reported = array_keys($file->getUnreadData());
			$file->clearPrivateData();
			$again = TBMFF::fromString($out = $file->toBinary());
			$found[$what] = [$reported, $again->getItemData($again->getItem('hvc1')), $again->clearPrivateData(), str_contains($out, 'SECRET')];
		}
		$box = [['media data no item names'], $data, 0, false];
		self::assertSame(['free' => $box, 'uuid' => $box, 'movie' => $box], $found);
	}

	public function testABoxWhoseItemsAreGoneGoesWithThem(): void
	{
		// A box of no known type is kept while an item is stored in it.  Once a scrub has
		// emptied the item it is of unknown purpose like any other: left, the next one found
		// it.  One that holds an item that stays is kept.
		$data = 'SECRET-unknown';
		$tables = fn (int $at): string => $this->meta(
			$this->iinf($this->infe(1, 'hvc1'), $this->infe(2, 'abcd'), $this->infe(3, 'abcd')),
			$this->iloc([[1, $at, 8, 8], [2, $at, 24, strlen($data)], [3, $at, 40 + strlen($data), 8]]),
			$this->fullBox('pitm', pack('n', 1))
		);
		$ftyp = $this->ftyp();
		$bytes = $ftyp . $tables(strlen($ftyp) + strlen($tables(0))) . $this->box('zzz1', 'PICTURE!') . $this->box('zzz2', $data) . $this->box('uuid', str_repeat("\x42", 8) . 'SECRET!!');
		$file = TBMFF::fromString($bytes);
		self::assertSame(['items of unknown purpose', 'media data no item names'], array_keys($file->getUnreadData()));
		$file->clearPrivateData(TPrivacyCategory::UnknownBlock);
		self::assertSame(['zzz1', 'free', 'free'], array_map(static fn ($box): string => $box->getType(), array_slice($file->getBoxes(), 2)));
		self::assertSame(strlen($bytes), strlen($file->toBinary()));
		self::assertSame(0, TBMFF::fromString($file->toBinary())->clearPrivateData());
		$file = TBMFF::fromString($bytes);
		$file->clearPrivateData(TPrivacyCategory::Location);
		self::assertSame($bytes, $file->toBinary());
	}

	public function testAPictureStoredBehindTheMovieBoxStaysWhenThatChangesItsLength(): void
	{
		// Where the picture lay was looked up once the movie box had another length, and no
		// box was there any more: free space that held it took up the difference, and one of
		// no known type was moved.
		$text = str_repeat('SECRET! ', 5);
		$moov = $this->box('moov', $this->box('mvhd', str_repeat("\0", 100)) . $this->box('trak', $this->box('tkhd', str_repeat("\0", 84))) . $this->box('udta', $this->box("\xA9des", pack('nn', strlen($text), 0x55C4) . $text)));
		$ftyp = $this->ftyp('qt  ');
		$tables = fn (int $at): string => $this->meta($this->iinf($this->infe(1, 'hvc1')), $this->iloc([[1, $at, 8, 16]]), $this->fullBox('pitm', pack('n', 1)));
		$at = strlen($ftyp . $moov . $tables(0));
		$edits = [
			static fn (TBMFF $file): int => $file->clearPrivateData(TPrivacyCategory::Description),
			static fn (TBMFF $file): int => $file->clearPrivateData(),
			static fn (TBMFF $file) => $file->setUserDataValue("\xA9des", null),
			static fn (TBMFF $file) => $file->setUserDataValue("\xA9nam", str_repeat('x', 300)),
		];
		foreach (['free', 'zzzz'] as $type) {
			$bytes = $ftyp . $moov . $tables($at) . $this->box($type, 'PICTURE!PICTURE!' . str_repeat("\0", 400));
			foreach ($edits as $i => $edit) {
				$file = TBMFF::fromString($bytes);
				$refused = false;
				try {
					$edit($file);
				} catch (TIOException) {
					$refused = true;
				}
				self::assertSame([$i === 3, $i === 3], [$refused, $file->toBinary() === $bytes], "$type $i");
				$round = TBMFF::fromString($file->toBinary());
				self::assertSame('PICTURE!PICTURE!', $round->getItemData($round->getItemById(1)), "$type $i");
			}
		}
	}

	public function testFreeSpaceWhoseItemIsGoneIsEmptiedWithIt(): void
	{
		// An item that does not read, stored in free space with more after it: once it is
		// emptied the rest is what is left where free space is declared, and the next scrub
		// found it.
		$tables = fn (int $at): string => $this->meta($this->iinf($this->infe(1, 'hvc1'), $this->infe(2, 'Exif')), $this->iloc([[1, $at, 8, 8], [2, $at, 24, 8]]), $this->fullBox('pitm', pack('n', 1)));
		$ftyp = $this->ftyp();
		$file = TBMFF::fromString($ftyp . $tables(strlen($ftyp) + strlen($tables(0))) . $this->box('mdat', 'PICTURE!') . $this->box('free', 'no block' . 'SECRET-rest'));
		$file->clearPrivateData();
		self::assertStringNotContainsString('SECRET', $file->toBinary());
		self::assertSame([0, []], [$file->clearPrivateData(), $file->getUnreadData()]);
	}

	public function testZerosAheadOfAnItemAfterTheLastBoxBecomeTheHeaderOfABoxThatHoldsIt(): void
	{
		// Read as a box that ran to the end, ten zeros and the picture after them took a
		// new box after them.  Read as the bytes after the last box they are, they would
		// refuse one, since an item is stored there: their first eight bytes are made the
		// header of free space that holds the rest, and the new box follows it.
		$data = 'picture bytes';
		$file = TBMFF::fromString($this->stillAfterItsLastBox(str_repeat("\0", 10), $data));
		$file->setEXIF($this->exif());
		$out = $file->toBinary();
		$round = TBMFF::fromString($out);
		self::assertSame([$data, 'A. Photographer', [], ''], [$round->getItemData($round->getItem('hvc1')), $round->getEXIF()?->getValueByName('Artist'), $round->getUnreadData(), $round->getTrailingData()]);

		// Zeros an item is stored in, or fewer than eight, are not written over.
		foreach ([[str_repeat("\0", 10), 0], ["\0\0\0", 3]] as [$before, $from]) {
			$named = TBMFF::fromString($bytes = $this->stillAfterItsLastBox($before, $data, '', $from));
			try {
				$named->setEXIF($this->exif());
				self::fail('a box was added ahead of an item stored after the last box');
			} catch (TIOException $e) {
				self::assertStringContainsString('it ends in bytes that are no whole box', $e->getMessage());
				self::assertSame($bytes, $named->toBinary());
			}
		}
	}

	public function testZerosAfterTheLastBoxAreNoBoxAndAreNotData(): void
	{
		// A file padded with zeros held a box of no type, which a scrub reported and blanked.
		$bytes = $this->heif() . str_repeat("\0", 16);
		$padded = TBMFF::fromString($bytes);
		self::assertSame([[], 0, str_repeat("\0", 16)], [$padded->getUnreadData(), $padded->clearPrivateData(), $padded->getTrailingData()]);
		self::assertSame($bytes, $padded->toBinary());
		$data = TBMFF::fromString($this->heif() . str_repeat("\0", 16) . 'SECRET');
		self::assertSame(['data after the last box' => '22 bytes that are no box'], $data->getUnreadData());
	}

	public function testBytesAfterTheLastBoxAreZeroedOnceAndNotReportedAgain(): void
	{
		// Zeroed, the bytes ahead of an item stored after the last box could read as the
		// header of a box: they were put back as they were, reported again, and a scrub
		// counted a removal it did not make every time it ran.  Zeros that were there
		// already were counted as data beside data that was not.
		$data = 'picture bytes';
		$found = [];
		foreach (['XY' . "\0\0\0", 'WXYZ', "\0\0\0\0\0"] as $before) {
			$file = TBMFF::fromString($bytes = $this->stillAfterItsLastBox($before, $data, 'JUNK'));
			$length = $file->getTrailingLength();
			$first = $file->clearPrivateData(TPrivacyCategory::TrailingData | TPrivacyCategory::UnknownBlock);
			$out = $file->toBinary();
			$again = TBMFF::fromString($out);
			$found[bin2hex($before)] = [$length, $first, $again->getUnreadData(), $again->clearPrivateData(TPrivacyCategory::TrailingData | TPrivacyCategory::UnknownBlock), $again->getItemData($again->getItem('hvc1')), preg_match('/XY|WXYZ|JUNK/', $out)];
		}
		self::assertSame([
			'5859000000' => [9, 1, [], 0, $data, 0],
			'5758595a' => [8, 1, [], 0, $data, 0],
			// Five zeros and the picture read as a box that runs to the end, which the picture is stored in.
			'0000000000' => [0, 1, [], 0, $data, 0],
		], $found);
	}

	public function testAnItemStoredAfterTheLastBoxIsEmptiedWhereItLies(): void
	{
		// An item of unknown purpose may lie after the last box, in no media data box: its
		// bytes are zeroed there, and what follows them stays the trailing data it was.
		$ftyp = $this->ftyp();
		$tables = fn (int $at): string => $this->meta(
			$this->iinf($this->infe(1, 'hvc1', 'image'), $this->infe(2, 'abcd', 'strange')),
			$this->iloc([[1, $at + 8, 0, 7], [2, $at + 15, 0, 14]]),
			$this->fullBox('pitm', pack('n', 1))
		);
		$bytes = $ftyp . $tables(strlen($ftyp) + strlen($tables(0))) . $this->box('mdat', 'PICTURE') . 'SECRET-strange' . 'SECRET-after';
		$file = TBMFF::fromString($bytes);
		self::assertSame(['items of unknown purpose', 'data after the last box'], array_keys($file->getUnreadData()));
		self::assertSame(1, $file->clearPrivateData(TPrivacyCategory::UnknownBlock));
		$out = $file->toBinary();
		self::assertSame(strlen($bytes), strlen($out));
		self::assertStringEndsWith('PICTURE' . str_repeat("\0", 14) . 'SECRET-after', $out);
		self::assertStringNotContainsString('SECRET-strange', $out);
		self::assertSame(['data after the last box'], array_keys(TBMFF::fromString($out)->getUnreadData()));
	}

	public function testACarrierStoredAfterTheLastBoxIsCleanedWhereItLies(): void
	{
		// No box can be added after bytes that something addresses, so an Exif item stored
		// there was refused by every scrub that had anything to take out of it -- unless a
		// part ceiling kept it from being read, when it was taken out whole.
		$tiff = pack('N', 0) . $this->exif('SECRET-artist')->toBinary();
		$split = [[0, 40], [44, strlen($tiff) - 40]];
		$tables = fn (int $at): string => $this->meta(
			$this->iinf($this->infe(1, 'hvc1'), $this->infe(2, 'Exif')),
			$this->fullBox('iloc', "\x44\x40" . pack('n', 2) . $this->row(1, null, $at, [strlen($tiff) + 12, 8]) . $this->row(2, null, $at + 8, ...$split)),
			$this->fullBox('pitm', pack('n', 1)),
			$this->fullBox('iref', $this->reference('cdsc', 2, 1))
		);
		$ftyp = $this->ftyp();
		$bytes = $ftyp . $tables(strlen($ftyp) + strlen($tables(0))) . "\xFF\xFF\xFF\xF0junk" . substr($tiff, 0, 40) . 'GAP!' . substr($tiff, 40) . 'PICTURE!';
		$file = TBMFF::fromString($bytes);
		self::assertSame('SECRET-artist', $file->getEXIF()->getValueByName('Artist'));
		self::assertGreaterThan(0, $file->clearPrivateData());
		$out = $file->toBinary();
		self::assertSame(strlen($bytes), strlen($out));
		self::assertStringNotContainsString('SECRET', $out);
		self::assertStringNotContainsString('GAP!', $out);
		self::assertStringEndsWith('PICTURE!', $out);
		$round = TBMFF::fromString($out);
		self::assertNotNull($round->getEXIF());
		self::assertSame(0, $round->clearPrivateData());

		// Longer bytes have nowhere to go, and leave the file as it was; ahead of zeros they
		// do, in a box after the one those bytes become.
		$file = TBMFF::fromString($bytes);
		try {
			$file->setItemData($file->getItem('Exif'), str_repeat('x', 2000));
			self::fail('a box was added ahead of bytes an item is stored in');
		} catch (TIOException $e) {
			self::assertStringContainsString('A box cannot be added', $e->getMessage());
		}
		self::assertSame($bytes, $file->toBinary());
		$bytes = str_replace("\xFF\xFF\xFF\xF0junk", "\0\0\0\0\0\0\0\0", $bytes);
		$file = TBMFF::fromString($bytes);
		$file->setOverwriteShared(true);
		$file->setItemData($file->getItem('Exif'), str_repeat('x', 2000));
		$round = TBMFF::fromString($file->toBinary());
		self::assertSame(str_repeat('x', 2000), $round->getItemData($round->getItem('Exif')));
		self::assertSame('PICTURE!', $round->getItemData($round->getItem('hvc1')));
		self::assertStringNotContainsString('SECRET', $file->toBinary());
	}

	public function testABoxOfBoxesTooShortForItsOwnHeaderIsWrittenBackAsItIs(): void
	{
		// A `meta` box of two bytes has no room for its version and flags.  Read as a box
		// of boxes it was written back with four, two longer than it was, and everything
		// after it in the file moved without being touched.
		$media = str_repeat("\x11", 32);
		$bytes = $this->ftyp('isom', 'isom', 'mp41')
			. $this->box('moov', $this->box('mvhd', str_repeat("\0", 100)) . $this->box('udta', $this->box('meta', "\0\0")))
			. $this->box('mdat', $media);
		$bmff = TBMFF::fromString($bytes);
		self::assertSame($bytes, $bmff->toBinary());
		self::assertSame(1, $bmff->clearPrivateData(), 'it is a box that does not read as its type says');
		$out = $bmff->toBinary();
		self::assertSame(strlen($bytes), strlen($out));
		self::assertSame(strpos($bytes, $media), strpos($out, $media));
		self::assertSame([], TBMFF::fromString($out)->getUnreadData());
	}

	public function testACountTheFormatStatesInOneByteOrTwoIsNotWrapped(): void
	{
		// An item's entry counts its associations in one byte.  A 256th wrote the count as
		// zero, and the item lost every property it had: the one that says how to decode it too.
		$ispe = $this->fullBox('ispe', pack('NN', 6, 4));
		$full = TBMFF::fromString($bytes = $this->heifWithProperties([$ispe], $this->ipma(1, array_fill(0, 255, [false, 1]))));
		try {
			$full->setICCProfile(ICCProfileBuilder::sRgb());
			self::fail('a 256th association was written');
		} catch (TIOException $e) {
			self::assertSame('Item 1 already has 255 property associations, the most an entry can state.', $e->getMessage());
		}
		self::assertSame($bytes, $full->toBinary(), 'the edit is undone');
		$room = TBMFF::fromString($this->heifWithProperties([$ispe], $this->ipma(1, array_fill(0, 254, [false, 1]))));
		$room->setICCProfile(ICCProfileBuilder::sRgb());
		self::assertSame(ICCProfileBuilder::sRgb(), TBMFF::fromString($room->toBinary())->getICCProfile());

		// A QuickTime text atom states its length in two: one byte more wrote it as zero.
		$movie = TBMFF::fromString($this->movieWithUserData(''));
		try {
			$movie->setUserDataAtom("\xA9nam", str_repeat('a', 65536));
			self::fail('text longer than its length can state was accepted');
		} catch (TInvalidDataValueException $e) {
			self::assertSame('A QuickTime text atom holds at most 65535 bytes of text, and this one holds 65536.', $e->getMessage());
		}
		$movie->setUserDataAtom("\xA9nam", str_repeat('a', 65535));
		self::assertSame(65535, strlen((string) TBMFF::fromString($movie->toBinary())->getUserDataAtoms()["\xA9nam"]));
	}

	public function testAnAssociationTableCutShortIsWrittenAsLongAsItWas(): void
	{
		// An entry that states two hundred associations where the box ends was read as two
		// hundred of nothing and written back as that: longer than the box, by a padding
		// of a negative length -- an error of PHP's and none of this library's.
		$ipma = $this->box('ipma', "\0\0\0\0" . pack('N', 2) . pack('n', 1) . chr(2) . chr(1) . chr(2) . pack('n', 9) . chr(200));
		$bytes = $this->heifWithProperties([$this->fullBox('ispe', pack('NN', 6, 4)), $this->colr('prof', ICCProfileBuilder::sRgb())], $ipma);
		$bmff = TBMFF::fromString($bytes);
		self::assertSame(ICCProfileBuilder::sRgb(), $bmff->getICCProfile());
		$bmff->setICCProfile(null);
		$out = $bmff->toBinary();
		self::assertSame(strlen($bytes), strlen($out));
		$round = TBMFF::fromString($out);
		self::assertNull($round->getICCProfile());
		self::assertSame('item bytes', $round->getItemData($this->pictureItem($round)));
		// The entry that was cut off states what it holds, which is none.
		self::assertStringContainsString(pack('N', 2) . pack('n', 1) . chr(1) . chr(1) . pack('n', 9) . chr(0), $out);
	}

	public function testALocationTableTooShortToReadRefusesAnItemAndIsLeftAsItWas(): void
	{
		// A table with no payload, or with its version and flags alone, says nothing of
		// where anything lies.  Adding an item to it read past its end -- a warning, which
		// an application that turns warnings into exceptions took for a crash -- and left
		// the entry it had already added in the file.
		foreach (['none' => '', 'a version and flags' => "\0\0\0\0"] as $what => $payload) {
			$bytes = $this->ftyp() . $this->meta($this->fullBox('pitm', pack('n', 1)), $this->box('iloc', $payload)) . $this->box('mdat', str_repeat("\x55", 32));
			$bmff = TBMFF::fromString($bytes);
			set_error_handler(static function (int $level, string $message): never {
				throw new \ErrorException($message, 0, $level);
			});
			try {
				for ($attempt = 1; $attempt <= 2; $attempt++) {
					try {
						$bmff->setEXIF($this->exif());
						self::fail("$what: an item was added to a table that locates nothing");
					} catch (TIOException $e) {
						self::assertStringContainsString('does not say where every item lies', $e->getMessage(), $what);
					}
					self::assertSame($bytes, $bmff->toBinary(), "$what, attempt $attempt: nothing of the edit is left");
					self::assertSame([], $bmff->getItems());
				}
			} finally {
				restore_error_handler();
			}
		}
	}

	public function testBytesAfterTheLastBoxAreTrailingDataUnlessAnItemIsStoredThere(): void
	{
		// A still may keep an item's bytes after its last box, with no media data box
		// around them, and those are the item's.
		$ftyp = $this->ftyp();
		$data = 'picture bytes';
		$build = function (callable $iloc) use ($ftyp, $data): string {
			$tables = fn (int $at): string => $this->meta($this->iinf($this->infe(1, 'hvc1', 'image')), $iloc($at), $this->fullBox('pitm', pack('n', 1)));
			return $ftyp . $tables(strlen($ftyp) + strlen($tables(0))) . $data;
		};
		$named = TBMFF::fromString($bytes = $build(fn (int $at): string => $this->iloc([[1, $at, 0, strlen($data)]])));
		self::assertSame($data, $named->getTrailingData());
		self::assertSame(0, $named->getTrailingLength());
		self::assertFalse($named->removeTrailingData());
		self::assertSame([], $named->getUnreadData());
		self::assertSame(0, $named->clearPrivateData(TPrivacyCategory::Unread));
		self::assertSame($bytes, $named->toBinary());
		// And nothing is put ahead of them, which would move them.
		try {
			$named->setEXIF($this->exif());
			self::fail('a box was added ahead of an item stored after the last box');
		} catch (TIOException $e) {
			self::assertStringContainsString('it ends in bytes that are no whole box', $e->getMessage());
		}
		self::assertSame($bytes, $named->toBinary(), 'the item that was added with it is gone again');

		// A table whose extents state no length does not say where anything ends, and
		// shows nothing of the bytes: they are counted, and removed when that is asked.
		$unsaid = TBMFF::fromString($build(fn (int $at): string => $this->fullBox('iloc', chr(0x40) . chr(0x40) . pack('n', 1)
			. pack('n', 1) . pack('n', 0) . pack('N', $at) . pack('n', 1) . pack('N', 0))));
		self::assertSame(strlen($data), $unsaid->getTrailingLength());
		self::assertSame(strlen($data) . ' bytes that are no box', $unsaid->getUnreadData(TPrivacyCategory::TrailingData)['data after the last box']);
		// Nor is a box put ahead of them, which would move what the table may name.
		$block = pack('N', 0) . $this->exif()->toBinary();
		$cut = TBMFF::fromString($this->still([$this->infe(1, TBMFFItem::ExifType, 'Exif')], fn (int $at): string => $this->fullBox('iloc', chr(0x44) . chr(0x40) . pack('n', 2)
			. $this->row(1, null, $at, [0, strlen($block)]) . substr($this->row(2, null, $at, [0, 4]), 0, 8)), '', $block) . 'trailing bytes');
		try {
			$cut->setEXIF($this->exif(str_repeat('a much longer name ', 8)));
			self::fail('a box was added ahead of bytes the table may name');
		} catch (TIOException $e) {
			self::assertStringContainsString('it ends in bytes that are no whole box', $e->getMessage());
		}
		self::assertSame(0, $unsaid->clearPrivateData(TPrivacyCategory::Location));
		self::assertStringEndsWith($data, $unsaid->toBinary());
		self::assertTrue($unsaid->removeTrailingData());
		self::assertSame('', $unsaid->getTrailingData());

		// Zeros after the last box are nothing.
		$padded = TBMFF::fromString($this->heif() . "\0\0\0");
		self::assertSame(0, $padded->getTrailingLength());
		self::assertSame("\0\0\0", $padded->getTrailingData());
	}

	/**
	 * A still of a picture, an XMP item and a third item, the third stored in bytes of
	 * the second's.
	 * @param string $packet The bytes of the XMP item.
	 * @param string $type The type of the third item.
	 * @param int $from Where in the packet the third item begins.
	 */
	private function stillSharingAPacket(string $packet, string $type, int $from): string
	{
		$data = 'picture bytes';
		return $this->still(
			[$this->infe(1, 'hvc1', 'image'), $this->infe(2, TBMFFItem::MimeType, 'XMP', TBMFFItem::XmpContentType), $this->infe(3, $type, $type)],
			fn (int $at): string => $this->fullBox('iloc', chr(0x44) . chr(0x40) . pack('n', 3) . $this->row(1, null, $at, [0, strlen($data)])
				. $this->row(2, null, $at + strlen($data), [0, strlen($packet)]) . $this->row(3, null, $at + strlen($data) + $from, [0, strlen($packet) - $from])),
			'',
			$data . $packet,
		);
	}

	public function testAnItemThatIsNotReadTakesNoBytesOfTheOnesThatAre(): void
	{
		// An item that does not read is emptied before the carriers are cleaned.  Emptied
		// of bytes the XMP packet is stored in too, it left the packet as text that no
		// longer parsed: nothing after cleaned it, and the names in it stayed in the file.
		$xmp = new TXMP();
		$xmp->setProperty(TXMP::NS_DC, 'creator', ['SECRET-creator']);
		$xmp->setProperty(TXMP::NS_TIFF, 'Orientation', '1');
		$packet = $xmp->toPacketText();
		$bytes = $this->stillSharingAPacket($packet, TBMFFItem::ExifType, 40);
		$bmff = TBMFF::fromString($bytes);
		self::assertSame(['metadata items not read'], array_keys($bmff->getUnreadData()));
		self::assertGreaterThanOrEqual(2, $bmff->clearPrivateData());
		$out = $bmff->toBinary();
		self::assertSame(strlen($bytes), strlen($out));
		self::assertStringNotContainsString('SECRET-creator', $out);
		$round = TBMFF::fromString($out);
		self::assertSame('1', $round->getXMP()?->getProperty(TXMP::NS_TIFF, 'Orientation'), 'the packet was cleaned by category, and is still one');
		self::assertSame('picture bytes', $round->getItemData($this->pictureItem($round)));
		self::assertSame(0, $round->getItem(TBMFFItem::ExifType)?->getLength(), 'the item that did not read holds nothing now');
		self::assertSame([], $round->getUnreadData());
		self::assertSame(0, $round->clearPrivateData());

		// A packet that does not read is emptied the same way: of what is its own.
		$bytes = $this->stillSharingAPacket('SECRET-notapacket and the grid', 'grid', 22);
		$bmff = TBMFF::fromString($bytes);
		self::assertSame(['XMP packet not read'], array_keys($bmff->getUnreadData()));
		self::assertSame(1, $bmff->clearPrivateData(TPrivacyCategory::UnreadCarrier));
		$round = TBMFF::fromString($bmff->toBinary());
		self::assertStringNotContainsString('SECRET-notapacket', $round->toBinary());
		self::assertSame('the grid', $round->getItemData($round->getItem('grid')), 'the bytes an item that stays is stored in are that item\'s');
		self::assertSame([], $round->getUnreadData());
	}

	public function testAnItemOfSeveralExtentsIsEmptiedInEachOfThem(): void
	{
		// The length of each extent of an item is written as none, and the bytes of each
		// are zeroed where they lie: an item of two extents was refused, and with it every
		// scrub of what it is.
		$data = 'picture bytes';
		$bytes = $this->still(
			[$this->infe(1, 'hvc1', 'image'), $this->infe(2, 'abcd', 'strange')],
			fn (int $at): string => $this->fullBox('iloc', chr(0x44) . chr(0x40) . pack('n', 2) . $this->row(1, null, $at, [0, strlen($data)])
				. $this->row(2, null, $at + strlen($data), [0, 4], [4, 4])),
			'',
			$data . 'SECRETS!',
		);
		$bmff = TBMFF::fromString($bytes);
		$strange = $bmff->getItem('abcd');
		self::assertSame('SECRETS!', $bmff->getItemData($strange));
		self::assertSame(8, $strange->getDataLength());
		self::assertSame(['items of unknown purpose'], array_keys($bmff->getUnreadData()));
		self::assertSame(1, $bmff->clearPrivateData(TPrivacyCategory::UnknownBlock));
		$out = $bmff->toBinary();
		self::assertSame(strlen($bytes), strlen($out));
		self::assertStringNotContainsString('SECRETS!', $out);
		$round = TBMFF::fromString($out);
		self::assertSame([[strpos($bytes, 'SECRETS!'), 0], [strpos($bytes, 'SECRETS!') + 4, 0]], $round->getItem('abcd')->getExtents());
		self::assertSame($data, $round->getItemData($round->getItem('hvc1')));
		self::assertSame([], $round->getUnreadData());
	}

	/**
	 * A still whose Exif item lies in two extents with the picture between them, the
	 * table of the given widths: [offset, length, base offset].
	 * @param string $block
	 * @param int $offsetSize
	 * @param int $baseSize
	 */
	private function splitExif(string $block, int $offsetSize = 4, int $baseSize = 4): string
	{
		$picture = 'PICTURE-BYTES!';
		$half = intdiv(strlen($block), 2);
		[$first, $second] = [substr($block, 0, $half), substr($block, $half)];
		$field = static fn (int $size, int $value): string => $size === 8 ? pack('J', $value) : ($size === 4 ? pack('N', $value) : '');
		$row = function (int $id, int $at, array ...$extents) use ($field, $offsetSize, $baseSize): string {
			$body = pack('n', $id) . pack('n', 0) . $field($baseSize, $baseSize ? $at : 0) . pack('n', count($extents));
			foreach ($extents as [$offset, $length]) {
				$body .= $field($offsetSize, $baseSize ? $offset : $at + $offset) . pack('N', $length);
			}
			return $body;
		};
		return $this->still(
			[$this->infe(1, 'hvc1', 'image'), $this->infe(2, TBMFFItem::ExifType, 'Exif')],
			fn (int $at): string => $this->fullBox('iloc', chr($offsetSize << 4 | 4) . chr($baseSize << 4) . pack('n', 2)
				. $row(1, $at, [strlen($first), strlen($picture)])
				. $row(2, $at, [0, strlen($first)], [strlen($first) + strlen($picture), strlen($second)])),
			$this->reference('cdsc', 2, 1),
			$first . $picture . $second,
		);
	}

	public function testAnItemOfSeveralExtentsIsReadAndWrittenInEachOfThem(): void
	{
		// An item may be stored in pieces, the bytes of another between them: it is what
		// its extents hold, in order, and it is written back over them, each keeping its
		// length, or appended, the extents laid end to end with those lengths, the last
		// taking the rest.
		$block = pack('N', 0) . $this->exif('SECRET-artist, who took the picture')->toBinary();
		$bytes = $this->splitExif($block);
		$file = TBMFF::fromString($bytes);
		self::assertSame('SECRET-artist, who took the picture', $file->getEXIF()?->getValueByName('Artist'));
		self::assertSame(strlen($block), $file->getItem(TBMFFItem::ExifType)->getDataLength());
		self::assertSame([], $file->getUnreadData());

		// A scrub writes over where the block lay, and moves nothing.
		$extents = $file->getItem(TBMFFItem::ExifType)->getExtents();
		self::assertSame(1, $file->clearPrivateData(TPrivacyCategory::Author));
		$out = $file->toBinary();
		self::assertSame(strlen($bytes), strlen($out));
		self::assertStringNotContainsString('SECRET', $out);
		self::assertSame(strpos($bytes, 'PICTURE-BYTES!'), strpos($out, 'PICTURE-BYTES!'));
		$round = TBMFF::fromString($out);
		self::assertSame($extents, $round->getItem(TBMFFItem::ExifType)->getExtents(), 'each extent keeps its place and its length');
		self::assertNull($round->getEXIF()?->getValueByName('Artist'));
		self::assertSame('PICTURE-BYTES!', $round->getItemData($round->getItem('hvc1')));

		// A longer block is appended, and what the pieces held is zeroed.
		$round->setEXIF($this->exif(str_repeat('a much longer name ', 8)));
		$out = $round->toBinary();
		$again = TBMFF::fromString($out);
		self::assertSame(str_repeat('a much longer name ', 8), $again->getEXIF()?->getValueByName('Artist'));
		[[$first, $length], [$second]] = $again->getItem(TBMFFItem::ExifType)->getExtents();
		self::assertSame($extents[0][1], $length, 'the first extent keeps its length');
		self::assertSame($first + $length, $second, 'and the second follows it');
		self::assertSame(str_repeat("\0", $extents[0][1]), substr($out, $extents[0][0], $extents[0][1]));
		self::assertSame(str_repeat("\0", $extents[1][1]), substr($out, $extents[1][0], $extents[1][1]));
		self::assertSame('PICTURE-BYTES!', $again->getItemData($again->getItem('hvc1')));

		// Where the table states no base offset, each extent is moved by the growth of
		// the box ahead of it on its own.
		$bare = TBMFF::fromString($this->splitExif($block, 4, 0));
		self::assertSame('SECRET-artist, who took the picture', $bare->getEXIF()?->getValueByName('Artist'));
		$bare->setICCProfile(ICCProfileBuilder::sRgb());
		$moved = TBMFF::fromString($bare->toBinary());
		self::assertSame('SECRET-artist, who took the picture', $moved->getEXIF()?->getValueByName('Artist'));
		self::assertSame('PICTURE-BYTES!', $moved->getItemData($moved->getItem('hvc1')));
	}

	public function testAnItemOfSeveralExtentsThatCannotBeWrittenIsRefusedBeforeAnythingChanges(): void
	{
		// Fields of eight bytes are read, and a place no file can have leaves the item
		// with no location; a table of four-byte fields cannot locate bytes past what four
		// bytes can say.
		$block = pack('N', 0) . $this->exif('SECRET-artist')->toBinary();
		$wide = TBMFF::fromString($this->splitExif($block, 8));
		self::assertSame('SECRET-artist', $wide->getEXIF()?->getValueByName('Artist'));
		$bytes = $this->splitExif($block, 8, 0);
		$far = str_replace(pack('J', TBMFF::fromString($bytes)->getItem(TBMFFItem::ExifType)->getExtents()[1][0]), pack('J', 1 << 61), $bytes);
		self::assertNull(TBMFF::fromString($far)->getEXIF(), 'an item stored nowhere a file can be holds nothing');

		// A table that states no offset for an extent locates each at its base, and has
		// no way to say where a second one appended after the first would begin: the item
		// is written where it lies or not at all.
		$bytes = $this->still(
			[$this->infe(1, 'hvc1', 'image'), $this->infe(2, TBMFFItem::ExifType, 'Exif')],
			fn (int $at): string => $this->fullBox('iloc', chr(0x04) . chr(0x40) . pack('n', 2)
				. pack('nnNn', 1, 0, $at + strlen($block), 1) . pack('N', 14)
				. pack('nnNn', 2, 0, $at, 2) . pack('N', 8) . pack('N', strlen($block) - 8)),
			$this->reference('cdsc', 2, 1),
			$block . 'PICTURE-BYTES!',
		);
		$file = TBMFF::fromString($bytes);
		try {
			$file->setEXIF($this->exif(str_repeat('a much longer name ', 8)));
			self::fail('a location that does not fit the table was written');
		} catch (TIOException $e) {
			self::assertStringContainsString('its extents are not all located in the file', $e->getMessage());
		}
		self::assertSame($bytes, $file->toBinary());

		// Each new place is held to the width of the field it goes in, and there is one for each extent.
		$item = new TBMFFItem(2, TBMFFItem::ExifType);
		$item->setLocation(TBMFFItem::FileConstruction, 100, 4, 4, 100, 10, 8, 4, 12, 4, false);
		$item->setFurtherExtents([[120, 6, 16, 20]]);
		self::assertTrue($item->fitsExtents([[200, 10], [210, 6]]));
		self::assertFalse($item->fitsExtents([[200, 16]]), 'one place for two extents');
		self::assertFalse($item->fitsExtents([[200, 10], [1 << 33, 6]]), 'a place past what four bytes say');
		self::assertFalse($item->fitsExtents([[50, 10], [210, 6]]), 'a place ahead of the base');
	}

	public function testNoMoreSecondCopiesAreReadThanAScrubCleans(): void
	{
		// Each copy a scrub reads is read whole and cleaned by category.  A file of
		// thousands of them is not read that many times: the ones past the ceiling are
		// unread carriers, reported as that and removed whole when that is asked.
		$bmff = new class () extends TBMFF {
			public const MaxFurtherCopies = 2;
		};
		$heif = $bmff::fromString(ContainerFixtures::heif());
		for ($i = 1; $i <= 5; $i++) {
			$heif->addItem(TBMFFItem::ExifType, pack('N', 0) . $this->exif("SECRET-artist$i")->toBinary());
		}
		$bytes = $heif->toBinary();
		$file = $bmff::fromString($bytes);
		self::assertStringStartsWith('2 items, ', $file->getUnreadData()['metadata items not read']);
		// The block that is read and the two copies that are lose the name, and the two that are not keep it.
		self::assertSame(3, $file->clearPrivateData(TPrivacyCategory::Author));
		$out = $file->toBinary();
		self::assertSame(2, preg_match_all('/SECRET-artist\d/', $out));
		$file = $bmff::fromString($bytes);
		$file->clearPrivateData();
		self::assertStringNotContainsString('SECRET-artist', $file->toBinary());
		self::assertSame([], $bmff::fromString($file->toBinary())->getUnreadData());

		// The packets QuickTime keeps in atoms count toward the same ceiling.
		$packet = (new TXMP())->toPacketText();
		$movie = $bmff::fromString($this->movieWithUserData(str_repeat($this->box('XMP_', $packet), 4)));
		self::assertStringStartsWith('2 boxes, ', $movie->getUnreadData()['movie metadata not read']);
	}

	public function testEachKeyedMetadataBoxKeepsItsLengthSoTheMovieIsLaidOutOnce(): void
	{
		// A track may hold keyed metadata of its own, and a movie any number of tracks.
		// Laid out again for each of them, a scrub cost the square of their number.
		$handler = $this->box('hdlr', str_repeat("\0", 8) . 'mdta' . str_repeat("\0", 13));
		$keyed = fn (int $n): string => $this->box('meta', $handler
			. $this->box('keys', pack('NN', 0, 2) . $this->box('mdta', 'com.apple.quicktime.location.ISO6709') . $this->box('mdta', 'com.apple.quicktime.live-photo.auto'))
			. $this->box('ilst', $this->box(pack('N', 1), $this->box('data', pack('NN', 1, 0) . "+48.1+009.5/SECRET$n")) . $this->box(pack('N', 2), $this->box('data', pack('NN', 22, 0) . "\x01"))));
		$tracks = '';
		for ($i = 0; $i < 40; $i++) {
			$tracks .= $this->box('trak', $this->box('tkhd', str_repeat("\0", 84)) . $keyed($i));
		}
		$media = str_repeat("\x11", 32);
		$bytes = $this->ftyp('qt  ', 'qt  ') . $this->box('moov', $this->box('mvhd', str_repeat("\0", 100)) . $tracks) . $this->box('mdat', $media);
		$bmff = TBMFF::fromString($bytes);
		self::assertSame(40, $bmff->clearPrivateData(TPrivacyCategory::Location));
		$out = $bmff->toBinary();
		self::assertSame(strlen($bytes), strlen($out));
		self::assertSame(strpos($bytes, $media), strpos($out, $media), 'the media is where the tables say it is');
		self::assertStringNotContainsString('SECRET', $out);
		self::assertSame(40, substr_count($out, 'com.apple.quicktime.live-photo.auto'));
		self::assertSame(0, substr_count($out, 'location.ISO6709'));
		self::assertSame(0, TBMFF::fromString($out)->clearPrivateData());

		// A key whose metadata has no list of values, and a value whose number names no key.
		$bare = $this->ftyp('qt  ', 'qt  ') . $this->box('moov', $this->box('mvhd', str_repeat("\0", 100))
			. $this->box('meta', $handler . $this->box('keys', pack('NN', 0, 1) . $this->box('mdta', 'com.vendor.SECRET')))
			. $this->box('trak', $this->box('tkhd', str_repeat("\0", 84)) . $this->box('meta', $handler . $this->box('keys', pack('NN', 0, 0))
				. $this->box('ilst', $this->box(pack('N', 7), $this->box('data', pack('NN', 1, 0) . 'SECRET-dangling')))))) . $this->box('mdat', $media);
		$bmff = TBMFF::fromString($bare);
		self::assertStringStartsWith('2 keys, ', $bmff->getUnreadData()['keyed metadata of unknown purpose']);
		// A value no key names is of unknown purpose, and a scrub of where it was taken leaves it as it leaves the others.
		self::assertSame(0, $bmff->clearPrivateData(TPrivacyCategory::All & ~TPrivacyCategory::Unread));
		self::assertSame($bare, $bmff->toBinary());
		self::assertStringStartsWith('2 keys, ', $bmff->getUnreadData()['keyed metadata of unknown purpose'], 'and it is still reported');
		self::assertSame(1, $bmff->clearPrivateData(TPrivacyCategory::UnknownBlock), 'one kind of thing, however many of it');
		self::assertSame(strlen($bare), strlen($bmff->toBinary()));
		self::assertStringNotContainsString('SECRET', $bmff->toBinary());
		self::assertSame([], TBMFF::fromString($bmff->toBinary())->getUnreadData());
	}

	public function testAnEditOfTheMovieBoxChangesTheLengthOfNothingElse(): void
	{
		// What a movie box gains or gives up is paid for where the media is not moved.
		// An edit that changed a box outside it has no such account: it is refused, and undone.
		$bytes = $this->movieWithUserData($this->atom("\xA9nam", 'a title'));
		$bmff = new class () extends TBMFF {
			public function editOutside(): void
			{
				$this->rewriteMovie(fn () => $this->getBox(self::MediaDataBox)?->setPayload('shorter'));
			}
		};
		$file = $bmff::fromString($bytes);
		try {
			$file->editOutside();
			self::fail('a box outside the movie box changed its length');
		} catch (TIOException $e) {
			self::assertSame('A box outside the movie box cannot change its length: everything after it would move.', $e->getMessage());
		}
		self::assertSame($bytes, $file->toBinary());
	}

	public function testItemsAreDescribedByEntriesOfEveryVersion(): void
	{
		// Versions 0 and 1 of an entry state no item type: an id, a name, a content type
		// and a content encoding, which is how a file of that age describes its packet.
		$packet = (new TXMP())->toPacketText();
		$old = fn (string $encoding): string => $this->fullBox('infe', pack('nn', 2, 0) . "XMP\0" . TBMFFItem::XmpContentType . "\0" . $encoding, 1);
		$build = fn (string $second): string => $this->still(
			[$this->infe(1, 'hvc1', 'image'), $second, $this->fullBox('infe', pack('nn', 3, 0) . 'uri ' . "name\0" . "urn:example:SECRET\0", 2)],
			fn (int $at): string => $this->fullBox('iloc', chr(0x44) . chr(0x40) . pack('n', 2) . $this->row(1, null, $at, [0, 13]) . $this->row(2, null, $at + 13, [0, strlen($packet)])),
			'',
			'picture bytes' . $packet,
		);
		$bmff = TBMFF::fromString($build($old("\0")));
		$item = $bmff->getItemById(2);
		self::assertSame(TBMFFItem::UntypedType, $item?->getType());
		self::assertSame(TBMFFItem::XmpContentType, $item?->getContentType());
		self::assertSame('', $item?->getContentEncoding());
		self::assertTrue($item?->getIsXmp());
		self::assertSame($packet, $bmff->getXmpText());
		// A `uri ` item states the type of what it holds where a `mime` item states a content type.
		self::assertSame('', $bmff->getItemById(3)?->getContentType());

		// A packet that was compressed is not one this class reads: its bytes are no text.
		$deflated = TBMFF::fromString($build($old("deflate\0")));
		self::assertSame('deflate', $deflated->getItemById(2)?->getContentEncoding());
		self::assertTrue($deflated->getItemById(2)?->getIsXmpTyped());
		self::assertFalse($deflated->getItemById(2)?->getIsXmp());
		self::assertNull($deflated->getXmpText());
		self::assertSame(['items of unknown purpose'], array_keys($deflated->getUnreadData()));
	}

	public function testAnItemsLocationIsMovedInACopyOfTheTable(): void
	{
		$bmff = TBMFF::fromString($this->heif());
		$iloc = (string) $bmff->getBox(TBMFF::MetaBox)?->getChild(TBMFF::ItemLocationBox)?->getPayload();
		$item = $bmff->getItems()[0];
		$at = (int) $item->getOffset();
		$moved = $item->shift($iloc, 16);
		self::assertSame(pack('N', $at), substr($iloc, 12, 4), 'the table that was given is as it was');
		self::assertSame(pack('N', $at + 16), substr($moved, 12, 4));
		self::assertSame(substr_replace($iloc, pack('N', $at + 16), 12, 4), $moved);
		self::assertSame($at + 16, $item->getOffset());
	}

	public function testAnItemAReferenceMakesPartOfAPictureIsKeptUnlessItIsMetadata(): void
	{
		// An item of a type this class does not know is the picture's when a reference
		// of the kind pictures are built from names it; an item of a metadata type is
		// never made the picture's by one.
		$parts = [1 => 'PICTURE-BYTES!', 2 => 'KEEP-auxiliary', 3 => 'SECRET-linkedmime', 4 => 'SECRET-stranger'];
		$iloc = function (int $at) use ($parts): string {
			$rows = [];
			foreach ($parts as $id => $bytes) {
				$rows[] = [$id, $at, 0, strlen($bytes)];
				$at += strlen($bytes);
			}
			return $this->iloc($rows);
		};
		$bytes = $this->still(
			[$this->infe(1, 'hvc1'), $this->infe(2, 'abcd'), $this->infe(3, TBMFFItem::MimeType, '', 'application/octet-stream'), $this->infe(4, 'efgh')],
			$iloc,
			$this->reference('auxl', 2, 1) . $this->reference('auxl', 3, 1),
			implode('', $parts),
		);
		$bmff = TBMFF::fromString($bytes);
		self::assertStringStartsWith('2 items, ', $bmff->getUnreadData()['items of unknown purpose']);

		self::assertSame(1, $bmff->clearPrivateData(TPrivacyCategory::UnknownBlock));
		$out = $bmff->toBinary();
		self::assertSame(strlen($bytes), strlen($out));
		self::assertStringContainsString('PICTURE-BYTES!', $out);
		self::assertStringContainsString('KEEP-auxiliary', $out, 'the item a picture reference names is part of the picture');
		self::assertStringNotContainsString('SECRET', $out);
		self::assertSame([], TBMFF::fromString($out)->getUnreadData());
	}

	public function testBytesInABoxTooFewToBeABoxAreZeroedWhereTheyLie(): void
	{
		// Eight bytes or more that are no box become free space; fewer cannot, and are
		// zeroed.  Either way the box that held them keeps its length.
		$movie = $this->ftyp('isom') . $this->box('moov', $this->box('mvhd', str_repeat("\0", 100)) . 'SECRT') . $this->box('mdat', 'media');
		$bmff = TBMFF::fromString($movie);
		self::assertStringStartsWith('1 box, 5 bytes: ', $bmff->getUnreadData()['bytes in a box that are no box']);

		self::assertSame(1, $bmff->clearPrivateData(TPrivacyCategory::UnknownBlock));
		$out = $bmff->toBinary();
		self::assertSame(str_replace('SECRT', "\0\0\0\0\0", $movie), $out);
		self::assertSame([], TBMFF::fromString($out)->getUnreadData());
		self::assertSame(0, TBMFF::fromString($out)->clearPrivateData());
	}

	public function testBytesAfterTheLastBoxOfAStillWithNoItemTableAreTrailingData(): void
	{
		// With no item location table nothing in a still addresses anything, so what
		// follows the last box is nobody's.
		$still = $this->ftyp() . $this->box('mdat', 'media');
		$bmff = TBMFF::fromString($still . 'TAIL');
		self::assertSame(4, $bmff->getTrailingLength());
		self::assertSame('4 bytes that are no box', $bmff->getUnreadData(TPrivacyCategory::TrailingData)['data after the last box']);
		self::assertTrue($bmff->removeTrailingData());
		self::assertSame($still, $bmff->toBinary());
	}

	//
	// ─── What a file states and does not hold ────────────────────────────────
	//

	public function testAnItemIsNotPaddedToTheLengthsItsExtentsOnlyState(): void
	{
		// An extent may state far more than the file holds: padded out to what it states,
		// a scrub of a file of a few hundred bytes asked for two gigabytes.
		$xmp = new TXMP();
		$xmp->setProperty(TXMP::NS_DC, 'creator', 'SECRET-creator');
		$cases = [
			['Exif', '', pack('N', 0) . $this->exif('SECRET-artist')->toBinary(), 0x7FFFFFFF],
			[TBMFFItem::MimeType, TBMFFItem::XmpContentType, $xmp->toPacketText(), 200000000],
		];
		foreach ($cases as [$type, $content, $data, $claim]) {
			$iloc = fn (int $at): string => $this->fullBox('iloc', "\x44\x40" . pack('n', 2) . $this->row(1, null, $at, [0, 8]) . $this->row(2, null, $at, [8, strlen($data)], [0x7FFFFF00, $claim]));
			$bytes = $this->still([$this->infe(1, 'hvc1'), $this->infe(2, $type, '', $content)], $iloc, $this->reference('cdsc', 2, 1), 'PICTURE!' . $data);
			$file = TBMFF::fromString($bytes);
			self::assertGreaterThan(0, $file->clearPrivateData(), $type);
			$out = $file->toBinary();
			self::assertSame(strlen($bytes), strlen($out), $type . ': an extent past the end of the file holds nothing of it, and the rest is written where it lies');
			self::assertStringNotContainsString('SECRET', $out, $type);
		}
	}

	public function testExtentsThatNameTheSameBytesAreWrittenEndToEndAndPaidFor(): void
	{
		// Spread over extents that name the same bytes, each part of the new block was
		// written over the one before it, and the item read back as the last of them.
		$tiff = pack('N', 0) . $this->exif()->toBinary();
		$iloc = fn (int $at): string => $this->fullBox('iloc', "\x44\x40" . pack('n', 2) . $this->row(1, null, $at, [0, 8]) . $this->row(2, null, $at, ...array_fill(0, 50, [8, strlen($tiff)])));
		$bytes = $this->still([$this->infe(1, 'hvc1'), $this->infe(2, 'Exif')], $iloc, $this->reference('cdsc', 2, 1), 'PICTURE!' . $tiff);
		$file = TBMFF::fromString($bytes);
		$file->setEXIF($this->exif('B. Other'));
		self::assertSame('B. Other', TBMFF::fromString($file->toBinary())->getEXIF()?->getValueByName('Artist'));

		// What is appended is what the extents hold together, and is paid for before anything is changed.
		$file = TBMFF::fromString($bytes);
		TImageFile::setMaxFileSize(strlen($bytes) + 50 * strlen($tiff) - 1);
		try {
			$file->setEXIF($this->exif('B. Other'));
			self::fail('the bytes the extents hold together were appended past the ceiling');
		} catch (TIOException $e) {
			self::assertStringContainsString('read whole', $e->getMessage());
		} finally {
			TImageFile::setMaxFileSize(null);
		}
		self::assertSame($bytes, $file->toBinary());
	}

	public function testLengthsPastTheIntegersAreAddedUpToTheLargest(): void
	{
		// Extents of eight-byte lengths, each stating 2^60: added up, they passed the
		// integers and the length of the item was a float.
		$tiff = pack('N', 0) . $this->exif('SECRET-artist')->toBinary();
		$wide = static fn (int $id, int $at, array ...$extents): string => pack('nnNn', $id, 0, $at, count($extents)) . implode('', array_map(static fn (array $extent): string => pack('NJ', ...$extent), $extents));
		$iloc = fn (int $at): string => $this->fullBox('iloc', "\x48\x40" . pack('n', 2) . $wide(1, $at, [0, 8]) . $wide(2, $at, [8, strlen($tiff)], ...array_fill(0, 8, [8, 1 << 60])));
		$bytes = $this->still([$this->infe(1, 'hvc1'), $this->infe(2, 'Exif')], $iloc, $this->reference('cdsc', 2, 1), 'PICTURE!' . $tiff);
		$file = TBMFF::fromString($bytes);
		$item = $file->getItem(TBMFFItem::ExifType);
		self::assertSame(PHP_INT_MAX, $item?->getDataLength());
		self::assertGreaterThan(0, $file->clearPrivateData());
		self::assertStringNotContainsString('SECRET', $file->toBinary());

		// Nine items of no known type of 2^60 bytes each, reported.
		$rows = $wide(1, 0, [0, 8]);
		$entries = [$this->infe(1, 'hvc1')];
		for ($id = 2; $id <= 10; $id++) {
			$rows .= $wide($id, 0, [8, 1 << 60]);
			$entries[] = $this->infe($id, 'abcd');
		}
		$file = TBMFF::fromString($this->still($entries, fn (int $at): string => $this->fullBox('iloc', "\x48\x40" . pack('n', 10) . $rows), '', 'PICTURE!'));
		self::assertSame('9 items, ' . PHP_INT_MAX . ' bytes: not an item this library knows', $file->getUnreadData()['items of unknown purpose']);
	}

	public function testKeyedMetadataTooShortForItsKeysIsLeftAsItIs(): void
	{
		// A keys box too short for its count, and a value that names no key: the keys are
		// written again only where one of them goes, and none can.
		$keyed = $this->box('meta', $this->fullBox('hdlr', "\0\0\0\0mdta" . str_repeat("\0", 13)) . $this->box('keys', "\0\0\0\0") . $this->box('ilst', $this->box(pack('N', 1))));
		$movie = $this->ftyp('qt  ', 'qt  ') . $this->box('mdat', str_repeat("\x11", 16)) . $this->box('moov', $this->box('mvhd', str_repeat("\0", 100)) . $keyed);
		$file = TBMFF::fromString($movie);
		self::assertSame(1, $file->clearPrivateData());
		self::assertSame(strlen($movie), strlen($file->toBinary()));
	}

	//
	// ─── Work bounded by what was read ───────────────────────────────────────
	//

	public function testColourProfilesThatDoNotReadAreRemovedInOneEdit(): void
	{
		// Each removed by an edit of its own went through every property and association
		// again: 128 KB of them held a default scrub past the time limit.
		$bytes = $this->heifWithProperties(array_fill(0, 40, $this->colr('prof', 'SECRET')));
		$file = TColourCountingBMFF::fromString($bytes);
		self::assertGreaterThan(0, $file->clearPrivateData());
		self::assertSame(2, $file->removals, 'the profile the accessor reads, and all the others together');
		$out = $file->toBinary();
		self::assertSame(strlen($bytes), strlen($out));
		self::assertStringNotContainsString('SECRET', $out);
		self::assertSame([], TBMFF::fromString($out)->getUnreadData());
	}

	public function testWhichItemsHoldDataIsFoundForAllOfThemAtOnce(): void
	{
		// Items of no known purpose, one byte each and laid out last first, every third
		// holding a byte that is not zero, one of two extents whose second holds it, and
		// one naming the bytes of two others.  Asked an item at a time, what was found was
		// kept in lists put in order as it came, which cost the square of the items.
		$build = function (int $count): string {
			$entries = '';
			$rows = '';
			$data = str_repeat("\0", 2 * $count + 4);
			for ($id = 1; $id <= $count; $id++) {
				$entries .= $this->fullBox('infe', pack('nn', $id, 0) . "zzzz\0", 2);
				if ($id % 3 === 0 && $id < $count - 1) {
					$data[2 * ($count - $id)] = 'D';
				}
			}
			$meta = function (int $at) use ($count, $entries): string {
				$rows = '';
				for ($id = 1; $id < $count - 1; $id++) {
					$rows .= pack('nnnnNN', $id, 0, 0, 1, $at + 2 * ($count - $id), 1);
				}
				// Two extents, the second on the byte of item 3; and one over items 6 and 5.
				$rows .= pack('nnnnNNNN', $count - 1, 0, 0, 2, $at + 2 * $count, 1, $at + 2 * ($count - 3), 1);
				$rows .= pack('nnnnNN', $count, 0, 0, 1, $at + 2 * ($count - 6), 3);
				return $this->fullBox('meta', $this->box('hdlr', str_repeat("\0", 8) . 'pict' . str_repeat("\0", 13))
					. $this->fullBox('iloc', "\x44\x00" . pack('n', $count) . $rows, 1) . $this->fullBox('iinf', pack('n', $count) . $entries));
			};
			$ftyp = $this->box('ftyp', 'heic' . pack('N', 0) . 'mif1heic');
			return $ftyp . $meta(strlen($ftyp) + strlen($meta(0)) + 8) . $this->box('mdat', $data);
		};
		$asked = [];
		foreach ([30, 60] as $count) {
			$file = TColourCountingBMFF::fromString($build($count));
			$holding = intdiv($count - 2, 3) + 2;   // every third of the plain ones, and the last two
			self::assertSame(['items of unknown purpose'], array_keys($file->getUnreadData()));
			self::assertStringStartsWith($holding . ' items, ', $file->getUnreadData()['items of unknown purpose']);
			self::assertSame(1, $file->clearPrivateData(TPrivacyCategory::UnknownBlock));
			self::assertSame([], TColourCountingBMFF::fromString($file->toBinary())->getUnreadData());
			$asked[] = $file->dataLookups;
		}
		self::assertGreaterThan(0, $asked[0]);
		self::assertSame($asked[0], $asked[1], 'the items are asked about together, however many they are');
	}

	public function testItemIdsThatShareTheirLowBitsDoNotShareAKey(): void
	{
		// PHP finds an integer key by its low bits: ids that are all multiples of 65,536
		// made every table of items a list, and thirty thousand of them took half a minute.
		$low = [];
		$keys = [];
		for ($i = 1; $i <= 4096; $i++) {
			$key = TColourCountingBMFF::keyOf($i << 16);
			$keys[$key] = true;
			$low[$key & 0xFFF] = true;
		}
		self::assertCount(4096, $keys, 'no two ids share a key');
		self::assertGreaterThan(2048, count($low), 'and the low bits of the keys are spread');
	}

	public function testARunOfFreeSpaceIsMadeOneBoxOnce(): void
	{
		// Merged a box at a time, the run so far was made again for each box that joined it.
		$file = TColourCountingBMFF::fromString($this->heif() . str_repeat($this->box('free'), 50) . $this->box('skip', "\0\0"));
		$file->merge();
		self::assertSame(1, $file->freeBoxes);
		$boxes = $file->getBoxes();
		self::assertSame('free', $boxes[count($boxes) - 1]->getType());
		self::assertSame(50 * 8 + 2, $boxes[count($boxes) - 1]->getPayloadLength());
	}

	//
	// ─── What a scrub leaves ─────────────────────────────────────────────────
	//

	public function testRemovalsAfterAnUndoneEditActOnTheBoxesInTheFile(): void
	{
		// A colour profile that could not be rewritten in place put the boxes back as
		// copies: the removals found before it then blanked boxes no longer in the file.
		// Four bytes no tag holds are too few to leave as padding of their own, so the edit
		// that cleans the profile in place is undone and the profile is written by moving the media after it.
		$profile = ICCProfileBuilder::build([
			'wtpt' => ICCProfileBuilder::xyzTag(0.9642, 1.0, 0.8249),
			'rXYZ' => ICCProfileBuilder::xyzTag(0.4360, 0.2225, 0.0139),
			'gXYZ' => ICCProfileBuilder::xyzTag(0.3851, 0.7169, 0.0971),
			'bXYZ' => ICCProfileBuilder::xyzTag(0.1431, 0.0606, 0.7141),
			'rTRC' => ICCProfileBuilder::curvGamma(2.2),
			'gTRC' => ICCProfileBuilder::curvGamma(2.3),
			'bTRC' => ICCProfileBuilder::curvGamma(2.4),
		]) . "\1\2\3\4";
		$profile = pack('N', strlen($profile)) . substr($profile, 4);
		$after = $this->box('vndx', 'SECRET-vendor-box') . $this->box('uuid', str_repeat('U', 16) . 'SECRET-uuid-box') . $this->box('free', 'SECRET-free-space');
		$bytes = $this->heifWithProperties([$this->colr('prof', $profile), $this->box('abcd', 'SECRET-property')], $this->ipma(1, [[false, 1]])) . $after;
		$file = TBMFF::fromString($bytes);
		self::assertGreaterThan(3, $file->clearPrivateData());
		$out = $file->toBinary();
		self::assertStringNotContainsString('SECRET', $out);
		self::assertSame([], TBMFF::fromString($out)->getUnreadData());
	}

	public function testTheBlocksADashcamListsGoWithTheList(): void
	{
		// Its positions lie in the media data, and a box in the movie lists where: blanked
		// alone, the list left them there for any reader that looks through the media.
		$ftyp = $this->ftyp('isom', 'isom', 'mp41');
		$at = strlen($ftyp) + 8;
		$block = str_pad("\0\0\1\0freeGPS SECRET-dashcam", 64, "\0");
		$video = ContainerFixtures::track(1, 'vide', ContainerFixtures::sampleEntry('avc1'), ContainerFixtures::sampleTables([$at => [16]]));
		$list = $this->fullBox('gps ', pack('N', 1) . pack('NN', $at + 16, strlen($block)));
		$movie = $ftyp . $this->box('mdat', str_repeat("\x11", 16) . $block) . $this->box('moov', $this->fullBox('mvhd', str_repeat("\0", 96)) . $video . $list);
		$file = TBMFF::fromString($movie);
		self::assertSame([], $file->getUnreadData());
		self::assertSame(0, $file->clearPrivateData(TPrivacyCategory::All & ~TPrivacyCategory::Location));
		self::assertSame(1, $file->clearPrivateData(TPrivacyCategory::Location));
		$out = $file->toBinary();
		self::assertSame(strlen($movie), strlen($out));
		self::assertStringNotContainsString('SECRET', $out);
		self::assertStringContainsString(str_repeat("\x11", 16), $out, 'the video is kept');

		// A list that names a block in no media data box does not locate it, and stays.
		$stray = str_replace(pack('NN', $at + 16, strlen($block)), pack('NN', 4, strlen($block)), $movie);
		$file = TBMFF::fromString($stray);
		self::assertArrayHasKey(TBMFF::UnlocatedTracks, $file->getUnreadData());
		$file->clearPrivateData();
		self::assertStringContainsString('SECRET-dashcam', $file->toBinary());
	}

	public function testASecondMovieBoxGoesWithTheSamplesOfItsTracks(): void
	{
		// No accessor reads it, and blanked alone it left its subtitles and positions in
		// the media data, where no report could name them again.
		$ftyp = $this->ftyp('isom', 'isom', 'mp41');
		$at = strlen($ftyp) + 8;
		$text = pack('n', 15) . 'SECRET-subtitle';
		$video = ContainerFixtures::track(1, 'vide', ContainerFixtures::sampleEntry('avc1'), ContainerFixtures::sampleTables([$at => [16]]));
		$mvhd = $this->fullBox('mvhd', str_repeat("\0", 96));
		$second = $mvhd . ContainerFixtures::track(1, 'vide', ContainerFixtures::sampleEntry('avc1'), ContainerFixtures::sampleTables([$at => [16]]))
			. ContainerFixtures::track(2, 'sbtl', ContainerFixtures::sampleEntry('tx3g'), ContainerFixtures::sampleTables([$at + 16 => [strlen($text)]]));
		$movie = $ftyp . $this->box('mdat', str_repeat("\x11", 16) . $text) . $this->box('moov', $mvhd . $video) . $this->box('moov', $second);
		$file = TBMFF::fromString($movie);
		self::assertArrayHasKey('boxes after the first of their kind', $file->getUnreadData());
		self::assertSame(1, $file->clearPrivateData(TPrivacyCategory::UnreadCarrier));
		$out = $file->toBinary();
		self::assertSame(strlen($movie), strlen($out));
		self::assertStringNotContainsString('SECRET', $out);
		self::assertStringContainsString(str_repeat("\x11", 16), $out, 'the samples the first movie box names are kept');
		self::assertSame([], TBMFF::fromString($out)->getUnreadData());

		// One a track of which is not located goes all the same, with the place it states:
		// kept for its samples, it kept that too.  The samples that are not located are
		// named before the scrub, by the track that says they are there, and stay.
		$where = '+48.8584+002.2945/SECRET-place';
		$place = $this->box('udta', $this->box("\xA9xyz", pack('nn', strlen($where), 0x15C7) . $where));
		$strayed = str_replace(ContainerFixtures::sampleTables([$at + 16 => [strlen($text)]]), ContainerFixtures::sampleTables([4 => [strlen($text)]]), $second);
		$subtitles = ContainerFixtures::track(2, 'sbtl', ContainerFixtures::sampleEntry('tx3g'), ContainerFixtures::sampleTables([4 => [strlen($text)]]));
		$stray = $ftyp . $this->box('mdat', str_repeat("\x11", 16) . $text) . $this->box('moov', $mvhd . $video) . $this->box('moov', $strayed . $place);
		$file = TBMFF::fromString($stray);
		self::assertSame(['boxes after the first of their kind', TBMFF::UnlocatedData], array_keys($file->getUnreadData()));
		self::assertSame('1 box, ' . strlen($subtitles) . ' bytes: a track or item table of a box not read, whose data the file does not say where all of lies: a scrub takes the box out, and leaves that data where it is', $file->getUnreadData()[TBMFF::UnlocatedData]);
		self::assertSame(1, $file->clearPrivateData(TPrivacyCategory::UnreadCarrier));
		$out = $file->toBinary();
		self::assertSame(strlen($stray), strlen($out));
		self::assertStringNotContainsString('SECRET-place', $out);
		self::assertSame(1, substr_count($out, 'moov'));
		self::assertSame([], TBMFF::fromString($out)->getUnreadData());

		// In a movie of fragments the tables say where no sample lies: it goes all the same.
		$fragment = $this->box('moof', $this->box('mfhd', pack('NN', 0, 1)) . $this->box('traf', $this->box('tfhd', pack('NN', 0, 1)) . $this->box('trun', pack('NN', 0, 1))));
		$file = TBMFF::fromString($ftyp . $this->box('mdat', str_repeat("\x11", 16) . $text) . $this->box('moov', $mvhd . $video) . $fragment . $this->box('moov', $second . $place));
		self::assertStringStartsWith('2 boxes, ', $file->getUnreadData()[TBMFF::UnlocatedData]);
		self::assertSame(1, $file->clearPrivateData(TPrivacyCategory::UnreadCarrier));
		self::assertStringNotContainsString('SECRET-place', $file->toBinary());
		self::assertSame([], $file->getUnreadData());

		// Beside one that is located, both go, and the samples of the other with it.
		$file = TBMFF::fromString($stray . $this->box('moov', $second));
		self::assertSame(1, $file->clearPrivateData(TPrivacyCategory::UnreadCarrier));
		$out = $file->toBinary();
		self::assertStringNotContainsString('SECRET', $out, 'the samples of the one that is located went with it');
		self::assertStringContainsString(str_repeat("\x11", 16), $out);
		self::assertSame(1, substr_count($out, 'moov'));
		self::assertSame([], $file->getUnreadData());
	}

	public function testAMetaBoxOfItemsInTheMovieGoesWithItsItems(): void
	{
		// A meta box of items in the movie is no carrier the accessors read: blanked
		// alone, it left the Exif block it located in the media data.
		$ftyp = $this->ftyp('isom', 'isom', 'mp41');
		$at = strlen($ftyp) + 8 + 16;
		$tiff = pack('N', 0) . $this->exif('SECRET-artist')->toBinary();
		$video = ContainerFixtures::track(1, 'vide', ContainerFixtures::sampleEntry('avc1'), ContainerFixtures::sampleTables([$at - 16 => [16]]));
		$movie = fn (string $iloc): string => $ftyp . $this->box('mdat', str_repeat("\x11", 16) . $tiff)
			. $this->box('moov', $this->fullBox('mvhd', str_repeat("\0", 96)) . $video . $this->meta($this->iinf($this->infe(1, 'Exif')), $iloc));
		$bytes = $movie($this->fullBox('iloc', "\x44\x40" . pack('n', 1) . $this->row(1, null, 0, [$at, strlen($tiff)])));
		$file = TBMFF::fromString($bytes);
		self::assertArrayHasKey('movie metadata not read', $file->getUnreadData());
		self::assertSame(1, $file->clearPrivateData(TPrivacyCategory::UnreadCarrier));
		$out = $file->toBinary();
		self::assertSame(strlen($bytes), strlen($out));
		self::assertStringNotContainsString('SECRET', $out);
		self::assertStringContainsString(str_repeat("\x11", 16), $out);

		// One whose table states no lengths does not say where its items lie: it goes all
		// the same, what it locates having been named before the scrub, and that stays.
		$bytes = $movie($this->fullBox('iloc', "\x40\x40" . pack('n', 1) . pack('nnNnN', 1, 0, 0, 1, $at)));
		$file = TBMFF::fromString($bytes);
		self::assertSame(['movie metadata not read', TBMFF::UnlocatedData], array_keys($file->getUnreadData()));
		self::assertSame(1, $file->clearPrivateData(TPrivacyCategory::UnreadCarrier));
		$out = $file->toBinary();
		self::assertSame(strlen($bytes), strlen($out));
		self::assertStringNotContainsString('iloc', $out);
		self::assertSame([], TBMFF::fromString($out)->getUnreadData());
	}

	public function testATrackWithNoHandlerIsJudgedByItsSampleDescription(): void
	{
		// Passed over for naming no handler, a track of subtitles was neither removed nor
		// reported; a track that does not describe itself as text, metadata or a place is
		// still kept, so that a damaged video is not taken out of the movie.
		$ftyp = $this->ftyp('isom', 'isom', 'mp41');
		$at = strlen($ftyp) + 8;
		$text = pack('n', 15) . 'SECRET-subtitle';
		$track = fn (int $id, string $description, int $from, int $length): string => $this->box('trak', $this->fullBox('tkhd', str_repeat("\0", 8) . pack('N', $id) . str_repeat("\0", 68))
			. $this->box('mdia', $this->box('minf', $this->box('stbl', $this->fullBox('stsd', pack('N', 1) . $description) . ContainerFixtures::sampleTables([$from => [$length]])))));
		$movie = $ftyp . $this->box('mdat', str_repeat("\x11", 16) . $text . 'ABCDEFGH') . $this->box('moov', $this->fullBox('mvhd', str_repeat("\0", 96))
			. $track(1, ContainerFixtures::sampleEntry('avc1'), $at, 16) . $track(2, ContainerFixtures::sampleEntry('tx3g'), $at + 16, strlen($text))
			. $track(3, ContainerFixtures::sampleEntry('rle '), $at + 16 + strlen($text), 4)
			. $track(4, ContainerFixtures::sampleEntry('abcd'), $at + 20 + strlen($text), 4));   // a coding of no known kind
		$file = TBMFF::fromString($movie);
		self::assertSame([], $file->getUnreadData());
		self::assertSame(0, $file->clearPrivateData(TPrivacyCategory::All & ~TPrivacyCategory::Description));
		self::assertSame(1, $file->clearPrivateData(TPrivacyCategory::Description));
		$out = $file->toBinary();
		self::assertSame(strlen($movie), strlen($out));
		self::assertStringNotContainsString('SECRET', $out);
		self::assertStringContainsString(str_repeat("\x11", 16) . str_repeat("\0", strlen($text)) . 'ABCDEFGH', $out, 'the videos are kept');
	}

	public function testATrackWhoseHandlerIsOfNoKnownTypeIsWhatItsSampleDescriptionSays(): void
	{
		// A handler damaged to a type nobody defines made the video and the sound of a
		// movie tracks of unknown purpose, which a full scrub took out with their samples.
		// Their descriptions say what they are, and what those hold is judged as a video's
		// and a sound's.
		$ftyp = $this->ftyp('isom', 'isom', 'mp41');
		$at = strlen($ftyp) + 8;
		$track = fn (int $id, string $handler, string $description, int $from, int $length): string => $this->box('trak', $this->fullBox('tkhd', str_repeat("\0", 8) . pack('N', $id) . str_repeat("\0", 68))
			. $this->box('mdia', $this->fullBox('hdlr', str_repeat("\0", 4) . $handler . str_repeat("\0", 13))
				. $this->box('minf', $this->box('stbl', $this->fullBox('stsd', pack('N', 1) . $description) . ContainerFixtures::sampleTables([$from => [$length]])))));
		$video = ContainerFixtures::sampleEntry('avc1', str_repeat("\0", 70) . $this->box('zzzz', 'SECRET-box'));
		$movie = $ftyp . $this->box('mdat', str_repeat("\x11", 16) . str_repeat("\x22", 8)) . $this->box('moov', $this->fullBox('mvhd', str_repeat("\0", 96))
			. $track(1, "\0\0\0\0", $video, $at, 16) . $track(2, 'abcd', ContainerFixtures::sampleEntry('mp4a'), $at + 16, 8));
		$file = TBMFF::fromString($movie);
		self::assertSame([TBMFF::SampleEntryStrangers], array_keys($file->getUnreadData()));
		self::assertSame(1, $file->clearPrivateData());
		$out = $file->toBinary();
		self::assertSame(strlen($movie), strlen($out));
		self::assertStringNotContainsString('SECRET', $out);
		self::assertStringContainsString(str_repeat("\x11", 16) . str_repeat("\x22", 8), $out, 'the video and the sound are kept');
		self::assertSame(2, substr_count($out, 'trak'));
	}

	public function testAnItemOfMoreExtentsThanAreReadIsReportedAndTakenOutOfAStill(): void
	{
		// Left unrecorded, an Exif item of forty thousand extents read as holding nothing,
		// outlived a full scrub, and no report named it.  An item after it that the
		// ceiling has room for is read as any other: counted with it, it was past the
		// ceiling too.
		$tiff = pack('N', 0) . $this->exif('SECRET-artist')->toBinary();
		$packet = (new TXMP())->toPacketText();
		$extents = array_map(static fn (int $i): array => [8 + $i, 1], range(0, strlen($tiff) - 1));
		$after = 8 + strlen($tiff);
		$iloc = fn (int $at): string => $this->fullBox('iloc', "\x44\x40" . pack('n', 3) . $this->row(1, null, $at, [0, 8]) . $this->row(2, null, $at, ...$extents)
			. $this->row(3, null, $at, [$after, 10], [$after + 10, strlen($packet) - 10]));
		$entries = [$this->infe(1, 'hvc1'), $this->infe(2, 'Exif'), $this->infe(3, TBMFFItem::MimeType, '', TBMFFItem::XmpContentType)];
		$properties = $this->box('iprp', $this->box('ipco', $this->fullBox('ispe', pack('NN', 6, 4)))
			. $this->box('ipma', "\0\0\0\0" . pack('N', 2) . pack('n', 1) . "\x01\x81" . pack('n', 2) . "\x01\x01"));
		$bytes = $this->still($entries, $iloc, $this->reference('cdsc', 2, 1), 'PICTURE!' . $tiff . $packet, $properties);
		$movie = $bytes . $this->box('moov', $this->fullBox('mvhd', str_repeat("\0", 96)) . ContainerFixtures::track(1, 'vide', ContainerFixtures::sampleEntry('avc1')));
		TImageFile::setMaxParts(40);
		try {
			$file = TBMFF::fromString($bytes);
			self::assertNull($file->getEXIF());
			self::assertSame($packet, $file->getXmpText());
			self::assertSame([TBMFF::ItemsPastCeiling => '1 item, ' . strlen($tiff) . ' bytes: not a picture, and stored in more extents than the file is read for beside the items before it'], $file->getUnreadData());
			self::assertSame(0, $file->clearPrivateData(TPrivacyCategory::All & ~TPrivacyCategory::UnreadCarrier));
			self::assertSame(1, $file->clearPrivateData(TPrivacyCategory::UnreadCarrier));
			$out = $file->toBinary();
			self::assertSame(strlen($bytes), strlen($out), 'nothing moves');
			self::assertStringNotContainsString('SECRET', $out, 'the bytes no item names any more are zeroed');
			self::assertStringContainsString('PICTURE!', $out);
			self::assertStringNotContainsString(pack('n', 2) . "\x01\x01", $out, 'nor are its properties');
			$file = TBMFF::fromString($out);
			self::assertNull($file->getItem(TBMFFItem::ExifType));
			self::assertSame($packet, $file->getXmpText());
			self::assertSame([], $file->getUnreadData());

			// A movie's media data is addressed by its tables too: the scrub is refused
			// before anything is changed.
			$file = TBMFF::fromString($movie);
			try {
				$file->clearPrivateData();
				self::fail('an item no scrub can find the bytes of was left in a scrubbed file');
			} catch (TIOException $e) {
				self::assertStringContainsString('more than the file may be read for', $e->getMessage());
			}
			self::assertSame($movie, $file->toBinary());
		} finally {
			TImageFile::setMaxParts(null);
		}
		$file = TBMFF::fromString($bytes);
		self::assertArrayNotHasKey(TBMFF::ItemsPastCeiling, $file->getUnreadData());
		$file->clearPrivateData();
		self::assertStringNotContainsString('SECRET', $file->toBinary());
	}

	public function testItemsPastTheCeilingAreNotTakenOutOfATableThatDoesNotLocateTheRest(): void
	{
		// Where the table does not say where every item that stays lies, the bytes that
		// are the removed item's alone cannot be told from theirs: the rows went, every
		// byte of the Exif block stayed where it lay, and the file reported nothing.
		$tiff = pack('N', 0) . $this->exif('SECRET-artist')->toBinary();
		$extents = array_map(static fn (int $i): array => [8 + $i, 1], range(0, strlen($tiff) - 1));
		$row = static fn (int $id, int $base, array ...$extents): string => pack('nnNn', $id, 0, $base, count($extents))
			. implode('', array_map(static fn (array $extent): string => pack('JN', ...$extent), $extents));
		$cases = [
			'a table of one row more than it holds' => fn (int $at): string => $this->fullBox('iloc', "\x84\x40" . pack('n', 3) . $row(1, $at, [0, 8]) . $row(2, $at, ...$extents)),
			'a row that names no place in any file' => fn (int $at): string => $this->fullBox('iloc', "\x84\x40" . pack('n', 3) . $row(1, $at, [0, 8]) . $row(2, $at, ...$extents) . $row(9, 0, [1 << 61, 4])),
		];
		// The row of the second case locates an item: one of an id no entry describes
		// names nothing, wherever it says.
		$entries = [$this->infe(1, 'hvc1'), $this->infe(2, 'Exif'), $this->infe(9, 'hvc1')];
		TImageFile::setMaxParts(40);
		try {
			foreach ($cases as $case => $iloc) {
				$bytes = $this->still($entries, $iloc, $this->reference('cdsc', 2, 1), 'PICTURE!' . $tiff);
				$file = TBMFF::fromString($bytes);
				self::assertArrayHasKey(TBMFF::ItemsPastCeiling, $file->getUnreadData(), $case);
				try {
					$file->clearPrivateData();
					self::fail("$case: the item's rows were taken out and its bytes left");
				} catch (TIOException $e) {
					self::assertStringContainsString('cannot be found once it is gone', $e->getMessage(), $case);
				}
				self::assertSame($bytes, $file->toBinary(), "$case: nothing is changed");
				self::assertArrayHasKey(TBMFF::ItemsPastCeiling, $file->getUnreadData(), "$case: and it is still reported");
			}

			// Where only the item that goes names a place that is none, the rest is located.
			$iloc = fn (int $at): string => $this->fullBox('iloc', "\x84\x40" . pack('n', 2) . $row(1, $at, [0, 8]) . $row(2, $at, ...$extents, ...[[1 << 61, 4]]));
			$file = TBMFF::fromString($this->still([$this->infe(1, 'hvc1'), $this->infe(2, 'Exif')], $iloc, $this->reference('cdsc', 2, 1), 'PICTURE!' . $tiff));
			self::assertSame(1, $file->clearPrivateData(TPrivacyCategory::UnreadCarrier));
			self::assertStringNotContainsString('SECRET', $file->toBinary());
		} finally {
			TImageFile::setMaxParts(null);
		}
	}

	public function testAnItemPastTheCeilingTakesOnlyItsOwnBytes(): void
	{
		// Zeroed from the first byte its extents name to the last, the item took the media
		// data between them with it, which a scrub of unread carriers was not asked for; and
		// media data no item names, which its extents had hidden from the report, came to
		// light only once it was gone, so that a second full scrub found more.
		$tiff = pack('N', 0) . $this->exif('SECRET-artist')->toBinary();
		$media = 'PICTURE!' . implode('', array_map(static fn (string $byte): string => $byte . '#', str_split($tiff))) . 'OUTMARK!';
		$extents = [...array_map(static fn (int $i): array => [8 + 2 * $i, 1], range(0, strlen($tiff) - 1)), [8, 0]];
		$iloc = fn (int $at): string => $this->fullBox('iloc', "\x44\x40" . pack('n', 2) . $this->row(1, null, $at, [0, 8]) . $this->row(2, null, $at, ...$extents));
		$bytes = $this->still([$this->infe(1, 'hvc1'), $this->infe(2, 'Exif')], $iloc, $this->reference('cdsc', 2, 1), $media);
		$at = strpos($bytes, 'PICTURE!') + 8;
		$span = 2 * strlen($tiff) + 8;
		TImageFile::setMaxParts(40);
		try {
			$file = TBMFF::fromString($bytes);
			self::assertSame([TBMFF::ItemsPastCeiling], array_keys($file->getUnreadData()));
			self::assertSame(1, $file->clearPrivateData(TPrivacyCategory::UnreadCarrier));
			$out = $file->toBinary();
			self::assertSame(str_repeat("\0#", strlen($tiff)) . 'OUTMARK!', substr($out, $at, $span), 'only the bytes of its extents are its own');
			$file = TBMFF::fromString($out);
			self::assertSame(['media data no item names'], array_keys($file->getUnreadData()));
			self::assertSame(0, $file->clearPrivateData(TPrivacyCategory::UnreadCarrier));

			// Asked for blocks of unknown purpose as well, what comes to light goes in the
			// same scrub, and a second finds nothing.
			$file = TBMFF::fromString($bytes);
			self::assertSame(2, $file->clearPrivateData(TPrivacyCategory::UnreadCarrier | TPrivacyCategory::UnknownBlock));
			$out = $file->toBinary();
			self::assertSame(str_repeat("\0", $span), substr($out, $at, $span));
			self::assertStringContainsString('PICTURE!', $out);
			$file = TBMFF::fromString($out);
			self::assertSame([], $file->getUnreadData());
			self::assertSame(0, $file->clearPrivateData(TPrivacyCategory::UnreadCarrier | TPrivacyCategory::UnknownBlock));
		} finally {
			TImageFile::setMaxParts(null);
		}
	}

	public function testALaterRowOfAnItemTakenOutIsNotWhereItIsStored(): void
	{
		// An item is located by the first row of its id.  What a later one names is media
		// data no item names, and a scrub that was not asked for that zeroed it.
		$iloc = fn (int $at): string => $this->fullBox('iloc', "\x44\x40" . pack('n', 3) . $this->row(1, null, $at, [0, 8])
			. $this->row(2, null, $at, ...array_fill(0, 40, [8, 7])) . $this->row(2, null, $at, [15, 8]));
		$bytes = $this->still([$this->infe(1, 'hvc1'), $this->infe(2, 'Exif')], $iloc, $this->reference('cdsc', 2, 1), 'PICTURE!' . 'SECRET!' . 'LEFTOVER');
		$found = [];
		foreach ([30, null] as $parts) {
			TImageFile::setMaxParts($parts);
			try {
				$file = TBMFF::fromString($bytes);
				$report = array_keys($file->getUnreadData());
				$file->clearPrivateData(TPrivacyCategory::UnreadCarrier);
				$out = $file->toBinary();
				$again = array_keys(TBMFF::fromString($out)->getUnreadData());
				$found[] = [$report, str_contains($out, 'SECRET'), str_contains($out, 'LEFTOVER'), $again];
			} finally {
				TImageFile::setMaxParts(null);
			}
		}
		$unnamed = 'media data no item names';
		self::assertSame([
			[[TBMFF::ItemsPastCeiling], false, true, [$unnamed]],
			[['metadata items not read', $unnamed], false, true, [$unnamed]],
		], $found);
	}

	public function testAnItemPastTheCeilingDoesNotHideWhereTheOthersLie(): void
	{
		// With an item of more extents than the file is read for, the location table was
		// taken to say nothing at all: a box of no known type that the picture is stored in
		// was blanked, and one stored after the last box was cut off, by a scrub that asked
		// for either; and items that did not read could not be taken out.
		$tables = function (int $picture, int $media) {
			$many = array_map(static fn (int $i): array => [2 * $i, 1], range(0, 59));
			$iloc = $this->fullBox('iloc', "\x44\x40" . pack('n', 3) . $this->row(1, null, $picture, [0, 4], [4, 4]) . $this->row(3, null, $media, [120, 8]) . $this->row(2, null, $media, ...$many));
			return $this->meta($this->iinf($this->infe(1, 'hvc1'), $this->infe(2, 'Exif'), $this->infe(3, 'abcd')), $iloc, $this->fullBox('pitm', pack('n', 1)));
		};
		$mdat = $this->box('mdat', str_repeat('S#', 60) . 'UNKNOWN!');
		$at = strlen($this->ftyp() . $tables(0, 0));
		$found = [];
		foreach (['a box' => $this->box('zzzz', 'PICTURE!'), 'after the last box' => 'PICTURE!'] as $where => $end) {
			$bytes = $this->ftyp() . $tables($at + strlen($mdat) + strlen($end) - 8, $at + 8) . $mdat . $end;
			foreach (['UnknownBlock' => TPrivacyCategory::UnknownBlock, 'TrailingData' => TPrivacyCategory::TrailingData, 'Unread' => TPrivacyCategory::Unread] as $name => $types) {
				TImageFile::setMaxParts(30);
				try {
					$file = TBMFF::fromString($bytes);
					$report = array_keys($file->getUnreadData());
					$file->clearPrivateData($types);
				} finally {
					TImageFile::setMaxParts(null);
				}
				$out = $file->toBinary();
				$found["$where, $name"] = [$report, TBMFF::fromString($out)->getItemData(new TBMFFItem(1, 'hvc1')), str_contains($out, 'UNKNOWN!'), str_contains($out, 'S'), strlen($out) === strlen($bytes)];
			}
		}
		$report = [TBMFF::ItemsPastCeiling, 'items of unknown purpose'];
		$each = [
			'UnknownBlock' => [$report, 'PICTURE!', false, true, true],
			'TrailingData' => [$report, 'PICTURE!', true, true, true],
			'Unread' => [$report, 'PICTURE!', false, false, true],
		];
		$expected = [];
		foreach (['a box', 'after the last box'] as $where) {
			foreach ($each as $name => $what) {
				$expected["$where, $name"] = $what;
			}
		}
		self::assertSame($expected, $found);
	}

	public function testAThumbnailWhoseBytesCannotBeToldApartIsLeftWhole(): void
	{
		// The picture lies over its thumbnail.  Where its extents are few, or follow on from
		// each other, the bytes that are the thumbnail's alone go; where either is in more
		// pieces than the file may be read for, the thumbnail stays and the file as it was.
		$apart = array_map(static fn (int $i): array => [2 * $i, 1], range(0, 59));
		$joined = array_map(static fn (int $i): array => [$i, 1], range(0, 59));
		$media = str_repeat('P', 60) . str_repeat('T', 60);
		$found = [];
		foreach (['joined' => [$joined, [[0, 120]]], 'the picture in pieces' => [$apart, [[0, 120]]], 'the thumbnail in pieces' => [[[0, 60]], $apart]] as $case => [$picture, $thumbnail]) {
			$iloc = fn (int $at): string => $this->fullBox('iloc', "\x44\x40" . pack('n', 2) . $this->row(1, null, $at, ...$picture) . $this->row(2, null, $at, ...$thumbnail));
			$bytes = $this->still([$this->infe(1, 'hvc1'), $this->infe(2, 'hvc1')], $iloc, $this->reference('thmb', 2, 1), $media);
			$file = TBMFF::fromString($bytes);
			TImageFile::setMaxParts(30);
			try {
				$removed = $file->clearPrivateData(TPrivacyCategory::Thumbnail);
			} catch (TIOException) {
				$removed = null;
			} finally {
				TImageFile::setMaxParts(null);
			}
			$out = $file->toBinary();
			$found[$case] = [$removed, substr_count(substr($out, -120), 'P'), substr_count(substr($out, -120), 'T'), $out === $bytes];
		}
		self::assertSame(['joined' => [1, 60, 0, false], 'the picture in pieces' => [null, 60, 60, true], 'the thumbnail in pieces' => [null, 60, 60, true]], $found);
	}

	public function testBytesBetweenMoreExtentsThanAreHeldAreTakenForThePictures(): void
	{
		// More extents after the last box than the file may be read for: what lies between
		// them is left for the picture's sake, and what follows the last of them still goes.
		$extents = array_map(static fn (int $i): array => [2 * $i, 1], range(0, 49));
		$tables = fn (int $at): string => $this->meta($this->iinf($this->infe(1, 'hvc1')), $this->fullBox('iloc', "\x44\x40" . pack('n', 1) . $this->row(1, null, $at, ...$extents)), $this->fullBox('pitm', pack('n', 1)));
		$ftyp = $this->ftyp();
		$bytes = $ftyp . $tables(strlen($ftyp) + strlen($tables(0))) . "\xFF" . substr(str_repeat('P#', 50), 1) . 'TRAILING';
		$out = [];
		foreach ([20, null] as $parts) {
			TImageFile::setMaxParts($parts);
			try {
				$file = TBMFF::fromString($bytes);
				$file->clearPrivateData(TPrivacyCategory::TrailingData);
				$out[] = substr($file->toBinary(), strlen($ftyp) + strlen($tables(0)));
			} finally {
				TImageFile::setMaxParts(null);
			}
		}
		$left = array_map(static fn (string $bytes): array => [strlen($bytes), substr_count($bytes, 'P'), str_ends_with($bytes, '#P')], $out);
		self::assertSame([[99, 49, true], [99, 49, false]], $left);
	}

	public function testItemsPastTheCeilingAreZeroedWithoutReadingTheTableForEachBatch(): void
	{
		// The extents are gone through as many at a time as the ceiling leaves room for,
		// one at a time here.  The bytes of each batch were looked for afresh -- the table
		// read again, every extent sorted, every media data box gone through -- so that a
		// scrub cost the batches times the extents.  The table is read as often however
		// many the batches.
		$reads = [];
		foreach ([40, 80] as $count) {
			[$bytes, $at] = $this->stillPastTheCeiling(20, $count, true);
			$parts = $this->lowestCeilingPastIt($bytes, static fn (string $data): TBMFF => TItemCountingBMFF::fromString($data));
			TImageFile::setMaxParts($parts);
			try {
				$file = TItemCountingBMFF::fromString($bytes);
				$file->reads = 0;
				self::assertSame(1, $file->clearPrivateData(TPrivacyCategory::UnreadCarrier));
				$reads[$count] = $file->reads;
				self::assertSame(str_repeat('P', 20) . str_repeat("\0#", $count), substr($file->toBinary(), $at, 20 + 2 * $count));
			} finally {
				TImageFile::setMaxParts(null);
			}
		}
		self::assertSame($reads[40], $reads[80]);
	}

	public function testItemsPastTheCeilingAreTakenOutWhereverTheOtherItemsWereRead(): void
	{
		// The extents of the items that stay were counted each, while the reader counts
		// those after an item's first: between the two, a still whose every other item was
		// read was refused.
		// A row of an id no entry describes names nothing, and the reader neither reads
		// nor counts it: counted here, however many extents it stated refused the scrub.
		$pictures = 12;
		$media = str_repeat('PQ', $pictures) . str_repeat('S#', 40);
		foreach (['the items alone' => 0, 'a row of no item' => 400] as $case => $stray) {
			$iloc = function (int $at) use ($pictures, $stray): string {
				$rows = $this->row($pictures + 1, null, $at, ...array_map(static fn (int $i): array => [2 * $pictures + 2 * $i, 1], range(0, 39)));
				foreach (range(1, $pictures) as $id) {
					$rows .= $this->row($id, null, $at, [2 * $id - 2, 1], [2 * $id - 1, 1]);
				}
				$rows .= $stray === 0 ? '' : $this->row(99, null, $at, ...array_map(static fn (int $i): array => [2 * $pictures + 2 * ($i % 40), 1], range(1, $stray)));
				return $this->fullBox('iloc', "\x44\x40" . pack('n', $pictures + ($stray === 0 ? 1 : 2)) . $rows);
			};
			$entries = [...array_map(fn (int $id): string => $this->infe($id, 'hvc1'), range(1, $pictures)), $this->infe($pictures + 1, 'Exif')];
			$bytes = $this->still($entries, $iloc, $this->reference('cdsc', $pictures + 1, 1), $media);
			// The ceilings under which every picture is read and the Exif item is past: the
			// first and the last of them, and the two either side of where the extents of
			// the pictures fit counted each as well.
			$first = $this->lowestCeiling(function () use ($bytes, $pictures): bool {
				$file = TBMFF::fromString($bytes);
				$read = array_filter($file->getItems(), static fn (TBMFFItem $item): bool => $item->getType() === 'hvc1' && $item->getLength() > 0);
				return count($read) === $pictures || $file->getItem(TBMFFItem::ExifType)?->getLength() > 0;   // the Exif item, once it fits, is read ahead of them
			});
			$read = $this->lowestCeiling(static fn (): bool => TBMFF::fromString($bytes)->getItem(TBMFFItem::ExifType)?->getLength() > 0);
			self::assertGreaterThan($first + $pictures, $read, $case);
			$wrong = [];
			try {
				foreach ([$first, $first + $pictures - 1, $first + $pictures, $read - 1] as $parts) {
					TImageFile::setMaxParts($parts);
					$file = TBMFF::fromString($bytes);
					$isPast = isset($file->getUnreadData()[TBMFF::ItemsPastCeiling]);
					$removed = $file->clearPrivateData(TPrivacyCategory::UnreadCarrier);
					if (!$isPast || $removed !== 1 || !str_contains($file->toBinary(), str_repeat('PQ', $pictures) . str_repeat("\0#", 40))) {
						$wrong[] = $parts;
					}
				}
			} finally {
				TImageFile::setMaxParts(null);
			}
			self::assertSame([], $wrong, $case);
		}
	}

	public function testItemsPastTheCeilingAreZeroedWithoutGoingThroughTheKeptExtentsForEachRange(): void
	{
		// The extents of the Exif item lie in turn over the whole of a picture of one-byte
		// extents and on a byte beside it, so that none joins the one before it.  Each that
		// lay over the picture went through every extent of it again, which cost the
		// extents of the one times those of the other.  A run of the media data is gone
		// through once: one more extent of the Exif item costs the same however many the
		// picture's.
		$work = [];
		foreach ([20, 40] as $picture) {
			foreach ([100, 200] as $exif) {
				$media = str_repeat('EP', $picture) . "\0E";
				$iloc = fn (int $at): string => $this->fullBox('iloc', "\x44\x40" . pack('n', 2)
					. $this->row(2, null, $at, ...array_map(static fn (int $i): array => $i % 2 === 0 ? [0, 2 * $picture] : [2 * $picture + 1, 1], range(0, $exif - 1)))
					. $this->row(1, null, $at, ...array_map(static fn (int $i): array => [2 * $i + 1, 1], range(0, $picture - 1))));
				$bytes = $this->still([$this->infe(1, 'hvc1'), $this->infe(2, 'Exif')], $iloc, $this->reference('cdsc', 2, 1), $media);
				$parts = $this->lowestCeilingPastIt($bytes, static fn (string $data): TBMFF => TRunCountingBMFF::fromString($data));
				TImageFile::setMaxParts($parts);
				try {
					$file = TRunCountingBMFF::fromString($bytes);
					TRunCountingBox::$runs = 0;
					self::assertSame(1, $file->clearPrivateData(TPrivacyCategory::UnreadCarrier));
					$work[$picture][$exif] = TRunCountingBox::$runs;
					self::assertStringEndsWith(str_repeat("\0P", $picture) . "\0\0", $file->toBinary());
				} finally {
					TImageFile::setMaxParts(null);
				}
			}
		}
		self::assertSame($work[20][200] - $work[20][100], $work[40][200] - $work[40][100]);
	}

	public function testItemsPastTheCeilingAreZeroedInMediaDataLeftInTheSource(): void
	{
		// Zeroed one run at a time, the runs were sorted among those before them each
		// time, and held beside the source past the ceiling the item was not read for.
		// They are written together, or, where they are more than may be held, the media
		// data is read whole first, as the file may hold it, or the item is not taken out.
		foreach (['one run' => false, 'a run a byte' => true] as $case => $apart) {
			[$bytes, $at] = $this->stillPastTheCeiling(20, 40, $apart, str_repeat("\0", 4000));
			// Above the lowest ceiling the single run is held beside the source.
			$parts = $this->lowestCeilingPastIt($bytes, static fn (string $data): TBMFF => TBMFF::fromStreamLazy(TestIOHelper::dataResource($data)));
			TImageFile::setMaxParts($parts + ($apart ? 0 : 2));
			try {
				$whole = TBMFF::fromString($bytes);
				$whole->clearPrivateData(TPrivacyCategory::UnreadCarrier);
				$lazy = TBMFF::fromStreamLazy(TestIOHelper::dataResource($bytes));
				self::assertSame(1, $lazy->clearPrivateData(TPrivacyCategory::UnreadCarrier), $case);
				self::assertSame($whole->toBinary(), $lazy->toBinary(), $case);
				self::assertSame(!$apart, $lazy->getBox('mdat')->getIsDeferred(), $case);
				self::assertSame(str_repeat('P', 20) . ($apart ? str_repeat("\0#", 40) : str_repeat("\0", 40) . str_repeat('#', 40)), substr($lazy->toBinary(), $at, 100), $case);
			} finally {
				TImageFile::setMaxParts(null);
			}
		}
		// The media data is more than may be read whole: beyond the file ceiling, or
		// beyond what the budget leaves beside what the file holds.
		// Read whole, it is held beside all the file holds already.
		$length = 20 + 80 + 4000;
		$limits = [
			'the file ceiling' => static fn () => TImageFile::setMaxFileSize($length - 1),
			'the file ceiling, with what the file holds' => static fn () => TImageFile::setMaxFileSize($length + 1),
			'the budget' => static fn () => TImageFile::setMemoryBudget(TImageFile::BudgetBytesPerFileByte * ($length + 1)),
		];
		foreach ($limits as $case => $limit) {
			TImageFile::setMaxParts($parts);
			$limit();
			try {
				$lazy = TBMFF::fromStreamLazy(TestIOHelper::dataResource($bytes));
				try {
					$lazy->clearPrivateData(TPrivacyCategory::UnreadCarrier);
					self::fail("$case: the runs were held past the ceiling");
				} catch (TIOException $e) {
					self::assertStringContainsString('more than may be read whole', $e->getMessage(), $case);
				}
				$target = TestIOHelper::dataResource('');
				$lazy->streamTo($target);
				rewind($target);
				self::assertSame($bytes, stream_get_contents($target), "$case: nothing is changed");
				self::assertTrue($lazy->getBox('mdat')->getIsDeferred(), $case);
			} finally {
				TImageFile::setMaxParts(null);
				TImageFile::setMaxFileSize(null);
				TImageFile::setMemoryBudget(null);
			}
		}
	}

	/**
	 * A still of a picture of one-byte extents, and an Exif item of one-byte extents after
	 * it, a byte apart or one after another.
	 * @param int $picture
	 * @param int $exif
	 * @param bool $apart
	 * @param string $more
	 * @return array{0: string, 1: int} The file, and where its media data begins.
	 */
	private function stillPastTheCeiling(int $picture, int $exif, bool $apart, string $more = ''): array
	{
		$media = str_repeat('P', $picture) . ($apart ? str_repeat('S#', $exif) : str_repeat('S', $exif) . str_repeat('#', $exif)) . $more;
		$iloc = fn (int $at): string => $this->fullBox('iloc', "\x44\x40" . pack('n', 2)
			. $this->row(1, null, $at, ...array_map(static fn (int $i): array => [$i, 1], range(0, $picture - 1)))
			. $this->row(2, null, $at, ...array_map(static fn (int $i): array => [$picture + ($apart ? 2 * $i : $i), 1], range(0, $exif - 1))));
		$bytes = $this->still([$this->infe(1, 'hvc1'), $this->infe(2, 'Exif')], $iloc, $this->reference('cdsc', 2, 1), $media);
		return [$bytes, strrpos($bytes, $media)];
	}

	/**
	 * Finds the lowest part ceiling under which a file opens with its picture read whole
	 * and an item past the ceiling: the one that leaves the least room beside them.
	 * @param string $bytes The file.
	 * @param callable(string): TBMFF $open How the file is opened.
	 * @return int The ceiling.
	 */
	private function lowestCeilingPastIt(string $bytes, callable $open): int
	{
		// Of the two, the one whose row is first is read first once it fits: under a higher
		// ceiling that may be the Exif item, and the picture is the one past it.
		$parts = $this->lowestCeiling(static function () use ($bytes, $open): bool {
			$file = $open($bytes);
			return $file->getItem('hvc1')?->getLength() > 0 || $file->getItem(TBMFFItem::ExifType)?->getLength() > 0;
		});
		TImageFile::setMaxParts($parts);
		try {
			self::assertArrayHasKey(TBMFF::ItemsPastCeiling, $open($bytes)->getUnreadData(), 'the ceiling leaves the picture read and the Exif item past it');
		} finally {
			TImageFile::setMaxParts(null);
		}
		return $parts;
	}

	/**
	 * Finds the lowest part ceiling under which something of a file is read, by halving:
	 * what one ceiling has room for, every higher one has.  Gone through from the first,
	 * the ceilings were a hundred readings of the file, which the branch run took half an
	 * hour over.
	 * @param callable(): bool $isRead Whether it is, under the ceiling that is set; a file refused for its parts is not.
	 * @return int The ceiling.
	 */
	private function lowestCeiling(callable $isRead): int
	{
		$low = 0;
		$high = 512;
		try {
			while ($high - $low > 1) {
				$parts = ($low + $high) >> 1;
				TImageFile::setMaxParts($parts);
				try {
					$holds = $isRead();
				} catch (TIOException $e) {
					$holds = false;
				}
				[$low, $high] = $holds ? [$low, $parts] : [$parts, $high];
			}
		} finally {
			TImageFile::setMaxParts(null);
		}
		return $high;
	}

	public function testAnExifItemTheBudgetHasNoRoomToCleanIsAnUnreadCarrier(): void
	{
		// Read, parsed and written back beside the file, an Exif item as long as the file
		// held five more copies of itself at once.
		$tiff = pack('N', 0) . $this->exif('SECRET-artist')->toBinary();
		$iloc = fn (int $at): string => $this->iloc([[1, $at, 0, 8], [2, $at + 8, 0, strlen($tiff)]]);
		$bytes = $this->still([$this->infe(1, 'hvc1'), $this->infe(2, 'Exif')], $iloc, $this->reference('cdsc', 2, 1), 'PICTURE!' . $tiff);
		TImageFile::setMemoryBudget(strlen($bytes) * TImageFile::BudgetBytesPerFileByte + strlen($tiff) * TImageFile::BudgetBytesPerFileByte - 1);
		TImageFile::setMaxParts(1000);
		try {
			$file = TBMFF::fromString($bytes);
			self::assertNull($file->getEXIF());
			self::assertStringStartsWith('1 item, ', $file->getUnreadData()['metadata items not read']);
			self::assertSame(0, $file->clearPrivateData(TPrivacyCategory::Author));
			self::assertStringContainsString('SECRET-artist', $file->toBinary());
			$file->clearPrivateData();
			self::assertStringNotContainsString('SECRET', $file->toBinary());
		} finally {
			TImageFile::setMemoryBudget(null);
			TImageFile::setMaxParts(null);
		}
		self::assertSame('SECRET-artist', TBMFF::fromString($bytes)->getEXIF()?->getValueByName('Artist'));
	}

	public function testTheFileIsNotHeldBesideItsBoxes(): void
	{
		// The boxes hold what they were read from: kept beside them, the file was one
		// more copy of every byte through every edit and write.
		$file = TBMFF::fromString($this->heif());
		$file->setEXIF($this->exif('B. Other'));
		self::assertSame($file->toBinary(), $file->getBytes());
		// A file read lazily is not held, and its media data is not read for it.
		$stream = fopen('php://memory', 'w+b');
		fwrite($stream, $this->heif());
		rewind($stream);
		self::assertSame('', TBMFF::fromStreamLazy($stream)->getBytes());
	}
}

/**
 * A file whose every item id is taken, which only 65535 items make true.
 */
class TFullBMFFFile extends TBMFF
{
	protected function nextItemId(): int
	{
		return 65536;
	}
}

/**
 * A file that counts how often its items are asked for.
 */
class TItemCountingBMFF extends TBMFF
{
	public int $reads = 0;

	public function getItems(): array
	{
		$this->reads++;
		return parent::getItems();
	}
}

/**
 * A file whose boxes count the runs written over them.
 */
class TRunCountingBMFF extends TBMFF
{
	public const BoxClass = TRunCountingBox::class;
}

/**
 * A box that counts the runs written over it.
 */
class TRunCountingBox extends TBMFFFileBox
{
	public static int $runs = 0;

	public function patchPayload(array $runs): void
	{
		static::$runs += count($runs);
		parent::patchPayload($runs);
	}
}

/**
 * A file that counts the edits that remove colour profiles and the free boxes it makes,
 * and lets a test merge its free space and see the key an id is kept under.
 */
class TColourCountingBMFF extends TBMFF
{
	public int $removals = 0;

	public int $freeBoxes = 0;

	protected function removeColoursInPlace(array $boxes): void
	{
		$this->removals += $boxes === [] ? 0 : 1;
		parent::removeColoursInPlace($boxes);
	}

	protected function freeBox(int $payload): TBMFFFileBox
	{
		$this->freeBoxes++;
		return parent::freeBox($payload);
	}

	public function merge(): void
	{
		$this->mergeAdjacentFreeSpace();
	}

	public static function keyOf(int $id): int
	{
		return static::idKey($id);
	}

	public int $dataLookups = 0;

	protected function findItemsHoldingData(array $items, ?array &$layout): array
	{
		$this->dataLookups++;
		return parent::findItemsHoldingData($items, $layout);
	}
}
