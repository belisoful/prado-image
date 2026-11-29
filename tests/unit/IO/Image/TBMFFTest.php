<?php

use Prado\Exceptions\TIOException;
use Prado\IO\Image\BMFF\TBMFFFileBox;
use Prado\IO\Image\BMFF\TBMFFItem;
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
		// A box inside iinf that is not an infe entry, an infe of a version older than the
		// one that defines this layout, and an unterminated item name.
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
		self::assertCount(1, $items, 'the stray box and the obsolete entry are skipped');
		self::assertSame('unterminated', $items[0]->getName());
		self::assertSame($data, TBMFF::fromString($bytes)->getItemData($items[0]));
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
			. $this->box('ilst', $this->box(pack('N', 1), $this->box('data', pack('NN', 1, 0) . 'KEEP-live')));
		$keyed = pack('N', 1) . 'meta' . pack('J', 16 + strlen($inner)) . $inner;
		$movie = $this->box('ftyp', 'qt  ' . pack('N', 0) . 'qt  ')
			. $this->box('mdat', str_repeat("\x11", 32))
			. $this->box('moov', $this->fullBox('mvhd', str_repeat("\0", 96)) . $keyed);

		$file = TBMFF::fromString($movie);
		self::assertSame([$key => 'KEEP-live'], $file->getKeyedMetadata());
		self::assertSame(1, $file->clearPrivateData(TPrivacyCategory::Software));
		$out = $file->toBinary();
		self::assertStringNotContainsString('SECRET', $out);
		self::assertSame(strlen($movie), strlen($out));
		self::assertSame(substr($keyed, 0, 16), substr($out, strpos($movie, $keyed), 16), 'the box keeps the header it had');
		self::assertSame([$key => 'KEEP-live'], TBMFF::fromString($out)->getKeyedMetadata());
		self::assertSame(0, TBMFF::fromString($out)->clearPrivateData(TPrivacyCategory::Software));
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
			$this->fullBox('infe', str_repeat("\0", 12), 1),       // an entry of a layout long out of use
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
				self::assertStringContainsString('thumbnail', $e->getMessage(), $case);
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
		$entries = [$this->infe(1, 'hvc1'), $this->infe(2, 'hvc1'), $this->infe(3, 'hvc1'), $this->infe(4, 'hvc1')];
		$iloc = fn (int $at): string => $this->fullBox('iloc', chr(0x44) . chr(0x40) . pack('n', 4)
			. $this->row(1, 0, $at, [0, 4], [21, 4])      // the picture, in two extents
			. $this->row(2, 0, $at, [29, 5])
			. $this->row(3, 1, 0, [0, 4])                 // in the item data box: no place in the file
			. $this->row(4, 0, $at, [4, 0]), 1);          // an item that holds nothing
		$still = $this->still($entries, $iloc, '', $media);
		$bytes = $still . $this->box('mdat', 'SECRET-secondbox');

		$what = 'bytes of a media data box that no item is stored in';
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
			'a movie' => $bytes . $this->box('moov', $this->box('mvhd', str_repeat("\0", 100))),
			'a movie in fragments' => $bytes . $this->box('moof'),
			'a table cut short' => $this->still($entries, fn (int $at): string => $this->fullBox('iloc', chr(0x44) . chr(0x40) . pack('n', 4) . $this->row(1, null, $at, [0, 4])), '', $media),
			'extents cut short' => $this->still($entries, fn (int $at): string => $this->fullBox('iloc', chr(0x44) . chr(0x40) . pack('n', 1) . substr($this->row(1, null, $at, [0, 4], [21, 4]), 0, 20)), '', $media),
			'a place that is none in any file' => $this->still($entries, fn (int $at): string => $this->fullBox('iloc', chr(0x84) . chr(0x40) . pack('n', 1) . pack('n', 1) . pack('n', 0) . pack('N', $at) . pack('n', 1) . pack('J', PHP_INT_MAX) . pack('N', 4)), '', $media),
			'extents of no stated length' => $this->still($entries, fn (int $at): string => $this->fullBox('iloc', chr(0x40) . chr(0x40) . pack('n', 1) . pack('n', 1) . pack('n', 0) . pack('N', $at) . pack('n', 1) . pack('N', 0)), '', $media),
			'no table' => $this->still($entries, static fn (int $at): string => '', '', $media),
		];
		foreach ($silent as $case => $file) {
			self::assertArrayNotHasKey('media data no item names', TBMFF::fromString($file)->getUnreadData(), $case);
		}
		// Nor of one with more extents than a file of its length is read for.
		$file = TBMFF::fromString($bytes);
		TImageFile::setMaxParts(4);   // the four entries, and not the five extents
		try {
			self::assertSame([], $file->getUnreadData());
		} finally {
			TImageFile::setMaxParts(null);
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
			'cannot be repointed in place' => [TBMFFItem::FileConstruction, 8, 2, 0, 4],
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
				self::assertStringContainsString('does not fit', $e->getMessage(), $case);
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
