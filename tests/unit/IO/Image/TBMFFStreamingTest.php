<?php

use Prado\Exceptions\TInvalidDataTypeException;
use Prado\Exceptions\TIOException;
use Prado\IO\Image\BMFF\TBMFFBox;
use Prado\IO\Image\BMFF\TBMFFFileBox;
use Prado\IO\Image\BMFF\TBMFFItem;
use Prado\IO\Image\TBMFF;
use Prado\IO\Image\TImageFile;
use Prado\IO\Image\Meta\TEXIF;
use Prado\IO\Image\Meta\TXMP;
use Prado\IO\Image\TPrivacyCategory;
use Prado\IO\Image\TSourceRange;
use Prado\IO\TStream;
use Prado\Util\TBehavior;

/**
 * Unit tests for the lazy reader of ISO base media files: {@see TBMFF::fromStreamLazy()}
 * reads every box but the media data, which stays in the source, and the file then reads,
 * is edited, is scrubbed and is written as one that was read whole -- without the media
 * data ever being held.  Each test holds the lazy reader to what the reader of the whole
 * file does with the same bytes.
 */
class TBMFFStreamingTest extends PHPUnit\Framework\TestCase
{
	protected function tearDown(): void
	{
		TImageFile::setMaxFileSize(null);
		TestIOHelper::removeTempFiles();
	}

	private function box(string $type, string $payload = ''): string
	{
		return pack('N', 8 + strlen($payload)) . $type . $payload;
	}

	private function fullBox(string $type, string $payload, int $version = 0): string
	{
		return $this->box($type, chr($version) . "\x00\x00\x00" . $payload);
	}

	private function exif(string $artist = 'SECRET-artist'): string
	{
		$exif = new TEXIF();
		$exif->setSignature('');
		$exif->setValueByName('Artist', $artist);
		$exif->setValueByName('Software', 'SECRET-software');
		return pack('N', 0) . $exif->toBinary();
	}

	private function packet(string $creator = 'SECRET-creator'): string
	{
		$xmp = new TXMP();
		$xmp->setProperty(TXMP::NS_DC, 'creator', $creator);
		$xmp->setProperty(TXMP::NS_XMP, 'CreatorTool', 'SECRET-tool');
		return $xmp->toPacketText();
	}

	/**
	 * A still of four items -- the picture, an Exif block, a packet and a thumbnail -- with
	 * a color profile, and bytes in its media data that no item names.
	 * @param bool $mediaFirst Whether the media data comes before the `meta` box.
	 * @param int $picture The length of the picture's bytes.
	 * @param string $after What follows the last box.
	 */
	private function still(bool $mediaFirst = false, int $picture = 40, string $after = ''): string
	{
		$parts = [1 => str_repeat("\x11", $picture), 2 => $this->exif(), 3 => $this->packet(), 4 => 'SECRET-thumbnail'];
		$types = [1 => 'hvc1', 2 => 'Exif', 3 => 'mime', 4 => 'hvc1'];
		$ftyp = $this->box('ftyp', 'heic' . pack('N', 0) . 'mif1heic');
		$meta = function (int $at) use ($parts, $types): string {
			$entries = '';
			$rows = '';
			foreach ($parts as $id => $bytes) {
				$entries .= $this->fullBox('infe', pack('nn', $id, 0) . $types[$id] . "\0" . ($types[$id] === 'mime' ? TBMFFItem::XmpContentType . "\0" : ''), 2);
				$rows .= pack('nnNnNN', $id, 0, $at, 1, 0, strlen($bytes));
				$at += strlen($bytes);
			}
			$reference = fn (string $type, int $from): string => $this->box($type, pack('nnn', $from, 1, 1));
			return $this->fullBox('meta', $this->box('hdlr', str_repeat("\0", 8) . 'pict' . str_repeat("\0", 12))
				. $this->fullBox('iinf', pack('n', count($parts)) . $entries)
				. $this->fullBox('iloc', chr(0x44) . chr(0x40) . pack('n', count($parts)) . $rows)
				. $this->fullBox('pitm', pack('n', 1))
				. $this->fullBox('iref', $reference('cdsc', 2) . $reference('cdsc', 3) . $reference('thmb', 4))
				. $this->box('iprp', $this->box('ipco', $this->fullBox('ispe', pack('NN', 6, 4)) . $this->box('colr', 'prof' . ICCProfileBuilder::sRgb()))
					. $this->fullBox('ipma', pack('N', 1) . pack('n', 1) . chr(2) . chr(1) . chr(2))));
		};
		$mdat = $this->box('mdat', implode('', $parts) . 'SECRET-unnamed');
		return $mediaFirst
			? $ftyp . $mdat . $meta(strlen($ftyp) + 8) . $after
			: $ftyp . $meta(strlen($ftyp) + strlen($meta(0)) + 8) . $mdat . $after;
	}

	/**
	 * A movie with user data, keyed metadata, a packet in an Adobe box and padding, its
	 * media data in the form given.
	 * @param ?string $media The media data box; the ordinary form when null.
	 */
	private function movie(?string $media = null): string
	{
		$text = fn (string $type, string $value): string => $this->box($type, pack('nn', strlen($value), 0x15C7) . $value);
		$keyed = $this->box('meta', $this->box('hdlr', str_repeat("\0", 8) . 'mdta' . str_repeat("\0", 13))
			. $this->box('keys', pack('NN', 0, 1) . $this->box('mdta', 'com.apple.quicktime.location.ISO6709'))
			. $this->box('ilst', $this->box(pack('N', 1), $this->box('data', pack('NN', 1, 0) . 'SECRET-keyed'))));
		return $this->box('ftyp', 'qt  ' . pack('N', 0) . 'qt  ')
			. $this->box('moov', $this->box('mvhd', "\0\0\0\0" . pack('NN', 7, 8) . str_repeat("\0", 88))
				. $this->box('udta', $text("\xA9xyz", 'SECRET-place') . $text("\xA9nam", 'A title') . $this->box('XMP_', $this->packet('SECRET-atom')))
				. $keyed)
			. $this->box('free', str_repeat("\0", 64))
			. $this->box('uuid', TBMFF::XmpUuid . $this->packet())
			. ($media ?? $this->box('mdat', str_repeat("\x22", 48)));
	}

	/** @return resource */
	private function source(string $bytes)
	{
		return TestIOHelper::dataResource($bytes);
	}

	private function streamed(TBMFF $file): string
	{
		$target = TestIOHelper::memoryResource();
		$written = $file->streamTo($target);
		$bytes = TestIOHelper::contents($target);
		self::assertSame(strlen($bytes), $written, 'streamTo() says how much it wrote');
		return $bytes;
	}

	/**
	 * Runs one thing on a file read whole and on the same file read lazily, and gives what
	 * each came to: the result or the exception, with the file as it is then written.
	 * @param string $bytes
	 * @param callable $do
	 * @return array{0: string, 1: string}
	 */
	private function both(string $bytes, callable $do): array
	{
		$results = [];
		foreach ([false, true] as $lazy) {
			$file = null;
			try {
				$file = $lazy ? TBMFF::fromStreamLazy($this->source($bytes)) : TBMFF::fromString($bytes);
				$result = json_encode($do($file));
			} catch (\Exception $e) {
				$result = get_class($e) . ': ' . $e->getMessage();
			}
			// A file that refused an edit is written as it was before it.
			$results[] = $result . ' ' . ($file === null ? '' : bin2hex($lazy ? $this->streamed($file) : $file->toBinary()));
		}
		return $results;
	}

	public function testAFileOpenedLazilyLeavesItsMediaDataInTheSourceAndIsWrittenAsItWas(): void
	{
		$long = pack('N', 1) . 'mdat' . pack('J', 16 + 48) . str_repeat("\x22", 48);
		$files = [
			'a still' => $this->still(),
			'a still whose media data comes first' => $this->still(true),
			'a still that ends in bytes that are no box' => $this->still(false, 40, 'SECRET-after'),
			'a movie' => $this->movie(),
			'media data with a 64-bit length' => $this->movie($long),
			'media data that runs to the end' => $this->movie(pack('N', 0) . 'mdat' . str_repeat("\x22", 48)),
			'media data cut short' => $this->movie(pack('N', 4096) . 'mdat' . str_repeat("\x22", 48)),
			'media data with a 64-bit length, cut short' => $this->movie(substr($long, 0, -10)),
			'a 64-bit length that is cut off itself' => $this->movie() . pack('N', 1) . 'mdat' . "\0\0\0",
			'two media data boxes' => $this->movie() . $this->box('mdat', 'more'),
		];
		$faults = [];
		foreach ($files as $what => $bytes) {
			$source = $this->source($bytes);
			$lazy = TBMFF::fromStreamLazy($source);
			$eager = TBMFF::fromString($bytes);
			$media = array_values(array_filter($lazy->getBoxes(), static fn (TBMFFBox $box): bool => $box->getType() === 'mdat'));
			$isLeft = $media !== [] && !in_array(false, array_map(static fn (TBMFFBox $box): bool => $box->getIsDeferred(), $media), true);
			$same = array_map(static fn (TBMFFBox $box): array => [$box->getType(), $box->getLength(), $box->getIsCutShort(), $box->getIsSizeToEnd(), $box->getUsesLargeSize()], $lazy->getBoxes())
				=== array_map(static fn (TBMFFBox $box): array => [$box->getType(), $box->getLength(), $box->getIsCutShort(), $box->getIsSizeToEnd(), $box->getUsesLargeSize()], $eager->getBoxes());
			if (!$isLeft || !$same || $this->streamed($lazy) !== $bytes || $lazy->toBinary() !== $bytes || $eager->toBinary() !== $bytes
				|| $lazy->getTrailingData() !== $eager->getTrailingData() || $lazy->getUnreadData() !== $eager->getUnreadData()) {
				$faults[] = $what;
			}
			fclose($source);
		}
		self::assertSame([], $faults);

		// Saved, it is written from its source to the new file.
		$path = TestIOHelper::tempFile();
		$bytes = $this->still();
		self::assertSame(strlen($bytes), TBMFF::fromStreamLazy($this->source($bytes))->save($path));
		self::assertSame($bytes, file_get_contents($path));

		// A PSR-7 stream is a source like any other.
		self::assertSame($bytes, $this->streamed(TBMFF::fromStreamLazy(new TestPsr7Stream($bytes))));
	}

	public function testTheTwoReadersSayTheSameOfAFile(): void
	{
		$read = static fn (TBMFF $file): array => [
			bin2hex((string) $file->getEXIF()?->toBinary()),
			$file->getXmpText(),
			bin2hex((string) $file->getICCProfile()),
			array_map(static fn (TBMFFItem $item): array => [$item->getId(), $item->getType(), bin2hex((string) $file->getItemData($item))], $file->getItems()),
			$file->getUserDataAtoms(),
			$file->getKeyedMetadata(),
			$file->getUnreadData(),
			$file->getBrand(),
		];
		foreach (['a still' => $this->still(), 'a still whose media data comes first' => $this->still(true), 'a movie' => $this->movie()] as $what => $bytes) {
			[$eager, $lazy] = $this->both($bytes, $read);
			self::assertSame($eager, $lazy, $what);
			self::assertStringNotContainsString('Exception', $eager, $what);
		}
		// What a still keeps in its media data is read from the source: the block, the packet.
		$lazy = TBMFF::fromStreamLazy($this->source($this->still()));
		self::assertSame('SECRET-artist', $lazy->getEXIF()->getValueByName('Artist'));
		self::assertStringContainsString('SECRET-creator', (string) $lazy->getXmpText());

		// An item whose bytes run from one media data box into the next is read across them.
		$across = $this->box('ftyp', 'heic' . pack('N', 0) . 'mif1heic') . $this->box('mdat', 'first-') . $this->box('mdat', 'second');
		$meta = $this->fullBox('meta', $this->box('hdlr', str_repeat("\0", 8) . 'pict' . str_repeat("\0", 12))
			. $this->fullBox('iinf', pack('n', 1) . $this->fullBox('infe', pack('nn', 1, 0) . "hvc1\0", 2))
			. $this->fullBox('iloc', chr(0x44) . chr(0x40) . pack('n', 1) . pack('nnNnNN', 1, 0, 32 + 3, 1, 0, 3 + 8 + 4)));
		$lazy = TBMFF::fromStreamLazy($this->source($across . $meta));
		self::assertSame('st-' . pack('N', 14) . 'mdat' . 'seco', $lazy->getItemData($lazy->getItems()[0]));
		self::assertSame(TBMFF::fromString($across . $meta)->getItemData($lazy->getItems()[0]), $lazy->getItemData($lazy->getItems()[0]));

		// An item of nothing but zeros is one already removed, however long it is: it is
		// looked through a block at a time, in the source as in the file read whole.
		$zeros = $this->box('ftyp', 'heic' . pack('N', 0) . 'mif1heic') . $this->box('mdat', str_repeat("\0", TBMFFBox::BlockLength + 9));
		$meta = $this->fullBox('meta', $this->box('hdlr', str_repeat("\0", 8) . 'pict' . str_repeat("\0", 12))
			. $this->fullBox('iinf', pack('n', 1) . $this->fullBox('infe', pack('nn', 1, 0) . "Exif\0", 2))
			. $this->fullBox('iloc', chr(0x44) . chr(0x40) . pack('n', 1) . pack('nnNnNN', 1, 0, 32, 1, 0, TBMFFBox::BlockLength + 9)));
		[$eager, $lazy] = $this->both($zeros . $meta, static fn (TBMFF $file): array => $file->getUnreadData());
		self::assertSame($eager, $lazy);
		self::assertStringStartsWith('[] ', $eager);
	}

	public function testEachScrubLeavesTheFileTheReaderOfTheWholeFileLeaves(): void
	{
		// With a file ceiling the media data is longer than, so that a scrub that read it
		// whole would be refused: it is looked through in the source, a block at a time.
		$categories = (new \ReflectionClass(TPrivacyCategory::class))->getConstants();
		$files = ['a still' => $this->still(false, 30000), 'a still whose media data comes first' => $this->still(true, 30000), 'a movie' => $this->movie($this->box('mdat', str_repeat("\x22", 30000)))];
		$faults = [];
		// Every category on one file, and on the others the ones that write differently
		// there; a category that is others added together is each of those.  What is then
		// reported of the file in memory is compared on the others, which keeps this light.
		$chosen = ['a still whose media data comes first' => ['All', 'Thumbnail'], 'a movie' => ['All', 'Location']];
		foreach ($files as $what => $bytes) {
			foreach ($categories as $name => $flag) {
				if (!in_array($name, $chosen[$what] ?? array_diff(array_keys($categories), ['Identity', 'Provenance', 'Unread']), true)) {
					continue;
				}
				TImageFile::setMaxFileSize(null);
				$eager = TBMFF::fromString($bytes);
				$count = $eager->clearPrivateData($flag);
				TImageFile::setMaxFileSize(20000);
				$lazy = TBMFF::fromStreamLazy($this->source($bytes));
				if ($lazy->clearPrivateData($flag) !== $count || $this->streamed($lazy) !== $eager->toBinary()
					|| (isset($chosen[$what]) && $lazy->getUnreadData() !== $eager->getUnreadData())) {
					$faults[] = "$what, $name";
				}
			}
		}
		self::assertSame([], $faults);

		// And what the scrub was for is true of the file a lazy read wrote: nothing is left.
		TImageFile::setMaxFileSize(20000);
		$lazy = TBMFF::fromStreamLazy($this->source($files['a still']));
		self::assertGreaterThan(0, $lazy->clearPrivateData());
		$out = $this->streamed($lazy);
		self::assertSame(strlen($files['a still']), strlen($out));
		self::assertStringNotContainsString('SECRET', $out);
		self::assertStringContainsString(str_repeat("\x11", 30000), $out, 'the picture is where it was');
		TImageFile::setMaxFileSize(null);
		self::assertSame([], TBMFF::fromString($out)->getUnreadData());
		self::assertSame(0, TBMFF::fromString($out)->clearPrivateData());
	}

	public function testTheTracksOfAMovieOpenedLazilyGoWithSamplesThatAreNotRead(): void
	{
		// The samples of a track are media data, which a lazy read leaves in its source.
		// Where they lie is said by the tables of the movie box, which is held, and the
		// zeros are held beside the source: with a file ceiling the media data is longer
		// than, a scrub that read it would be refused.
		$entry = [ContainerFixtures::class, 'sampleEntry'];
		$movie = ContainerFixtures::movieOfTracks([
			['vide', $entry('avc1'), [str_repeat("\x11", 30000)]],
			['meta', $entry('gpmd'), ["SECRET-gps\0"]],
			['text', $entry('text'), ["SECRET-chapter\0"]],
			['meta', $entry('mett'), ["SECRET-other\0"]],
			['hint', $entry('rtp '), ["SECRET-hint\0"]],
		]);
		$faults = [];
		$flags = ['Location' => TPrivacyCategory::Location, 'Description' => TPrivacyCategory::Description, 'UnreadCarrier' => TPrivacyCategory::UnreadCarrier, 'All' => TPrivacyCategory::All];
		foreach ($flags as $name => $flag) {
			TImageFile::setMaxFileSize(null);
			$eager = TBMFF::fromString($movie);
			$report = $eager->getUnreadData();
			$count = $eager->clearPrivateData($flag);
			TImageFile::setMaxFileSize(20000);
			$lazy = TBMFF::fromStreamLazy($this->source($movie));
			if ($count === 0 || $lazy->getUnreadData() !== $report || $lazy->clearPrivateData($flag) !== $count
				|| ($out = $this->streamed($lazy)) !== $eager->toBinary() || $lazy->getUnreadData() !== $eager->getUnreadData()) {
				$faults[] = $name;
			}
		}
		self::assertSame([], $faults);
		self::assertSame(strlen($movie), strlen($out));
		self::assertStringNotContainsString('SECRET', $out);
		self::assertSame(strpos($movie, str_repeat("\x11", 30000)), strpos($out, str_repeat("\x11", 30000)), 'the pictures are where they were');
	}

	public function testEachEditOfAFileOpenedLazilyWritesWhatTheReaderOfTheWholeFileWrites(): void
	{
		$exif = function (string $artist): TEXIF {
			$exif = new TEXIF();
			$exif->setSignature('');
			$exif->setValueByName('Artist', $artist);
			return $exif;
		};
		$still = [
			'a shorter Exif block, written where the old one lay' => static fn (TBMFF $file) => $file->setEXIF($exif('A')),
			'a longer Exif block, appended' => static fn (TBMFF $file) => $file->setEXIF($exif(str_repeat('long ', 200))),
			'no Exif block' => static fn (TBMFF $file) => $file->setEXIF(null),
			'a longer packet' => fn (TBMFF $file) => $file->setXmpText($this->packet(str_repeat('long ', 600))),
			'no packet' => static fn (TBMFF $file) => $file->setXmpText(null),
			'another profile' => static fn (TBMFF $file) => $file->setICCProfile(ICCProfileBuilder::wideGamut()),
			'no profile' => static fn (TBMFF $file) => $file->setICCProfile(null),
			'an item added' => static fn (TBMFF $file) => $file->addItem('mime', 'new bytes', 'note', 'text/plain')->getId(),
			'an item written twice' => static function (TBMFF $file) use ($exif): void {
				$file->setEXIF($exif(str_repeat('long ', 200)));
				$file->setEXIF($exif('B'));
			},
			'an item with a long name' => static fn (TBMFF $file) => $file->addItem('Exif', str_repeat('x', 16), str_repeat('n', 70000))->getId(),
			'the thumbnail removed' => static fn (TBMFF $file) => $file->clearPrivateData(TPrivacyCategory::Thumbnail),
		];
		$movie = [
			'a packet' => fn (TBMFF $file) => $file->setXmpText($this->packet('other')),
			'a longer packet' => fn (TBMFF $file) => $file->setXmpText($this->packet(str_repeat('long ', 600))),
			'a title' => static fn (TBMFF $file) => $file->setUserDataValue("\xA9nam", 'Another'),
			'a longer title, which the padding pays for' => static fn (TBMFF $file) => $file->setUserDataValue("\xA9nam", 'Another title, and a longer one'),
			'a title no padding can pay for, refused and undone' => static fn (TBMFF $file) => $file->setUserDataValue("\xA9nam", str_repeat('long ', 40)),
			'an item, which a movie cannot take, refused and undone' => static fn (TBMFF $file) => $file->addItem('Exif', 'bytes'),
		];
		$faults = [];
		foreach ([[$this->still(), $still], [$this->still(true, 40, 'after'), $still], [$this->movie(), $movie]] as $index => [$bytes, $edits]) {
			foreach ($edits as $what => $edit) {
				[$eager, $lazy] = $this->both($bytes, $edit);
				if ($eager !== $lazy) {
					$faults[] = "$index: $what";
				}
			}
		}
		self::assertSame([], $faults);

		// The edits are real ones: a longer block lands in a media data box of its own, held,
		// while the picture stays in the source.
		$bytes = $this->still();
		$lazy = TBMFF::fromStreamLazy($this->source($bytes));
		$lazy->setEXIF($exif(str_repeat('long ', 200)));
		[$first, $second] = array_values(array_filter($lazy->getBoxes(), static fn (TBMFFBox $box): bool => $box->getType() === 'mdat'));
		self::assertTrue($first->getIsDeferred());
		self::assertFalse($second->getIsDeferred());
		$out = $this->streamed($lazy);
		self::assertStringNotContainsString('SECRET-artist', $out, 'the old block is not left behind');
		self::assertSame(str_repeat('long ', 200), TBMFF::fromString($out)->getEXIF()->getValueByName('Artist'));
	}

	public function testTheTwoReadersAgreeOnAFileCutAnywhere(): void
	{
		// Cut a byte before every box, inside its header and inside what it holds: each
		// reader reads what the other reads or refuses what the other refuses.
		$faults = [];
		foreach ([$this->still(), $this->movie()] as $index => $bytes) {
			$cuts = [0, 7, 12, 15, strlen($bytes) - 20];
			foreach (TBMFFBox::scan($bytes) as [, $at, $payloadAt]) {
				array_push($cuts, $at - 1, $at + 7, $payloadAt + 9);
			}
			foreach (array_unique($cuts) as $cut) {
				$read = static fn (TBMFF $file): array => [$file->getUnreadData(), $file->getTrailingLength(), bin2hex((string) $file->getXmpText())];
				[$eager, $lazy] = $this->both(substr($bytes, 0, max(0, $cut)), $read);
				if ($eager !== $lazy) {
					$faults[] = "$index: cut at $cut";
				}
			}
		}
		self::assertSame([], $faults);
	}

	public function testWhatALazyReadHoldsIsHeldToTheCeilings(): void
	{
		$bytes = $this->still(false, 30000);
		TImageFile::setMaxFileSize(20000);
		$lazy = TBMFF::fromStreamLazy($this->source($bytes));

		// The file is not given as one string where what was left in the source is too long.
		try {
			$lazy->toBinary();
			self::fail('a file longer than may be read whole was composed');
		} catch (TIOException $e) {
			self::assertStringContainsString('opened lazily and left 3', $e->getMessage());
		}
		// An item is read when it is asked for, within the ceiling.
		try {
			$lazy->getItemData($lazy->getItems()[0]);
			self::fail('an item longer than may be read whole was read');
		} catch (TIOException $e) {
			self::assertStringContainsString('more than the 20000 bytes that may be read whole', $e->getMessage());
		}
		self::assertSame($this->exif(), $lazy->getItemData($lazy->getItems()[1]));
		// So is the payload of the media data box, asked for whole or in part.
		$media = $lazy->getBox('mdat');
		self::assertSame(str_repeat("\x11", 8), $media->readPayload(0, 8));
		foreach ([fn () => $media->getPayload(), fn () => $media->readPayload(0, 20001), fn () => $media->toBinary()] as $read) {
			try {
				$read();
				self::fail('media data longer than may be read whole was read');
			} catch (TIOException $e) {
				self::assertStringContainsString('may be read whole', $e->getMessage());
			}
		}

		// What is held counts: a `meta` box, and the bytes after the last box, longer than
		// may be held refuse the file, as they do when it is read whole.
		foreach ([[400, $bytes], [20000, $this->still(false, 40, str_repeat('after', 5000))]] as [$ceiling, $file]) {
			TImageFile::setMaxFileSize($ceiling);
			try {
				TBMFF::fromStreamLazy($this->source($file));
				self::fail('more was held than the file ceiling allows');
			} catch (TIOException $e) {
				self::assertStringContainsString('may be read whole beside its picture data', $e->getMessage());
			}
		}
	}

	public function testASourceThatFailsIsRefusedWithTheDocumentedExceptions(): void
	{
		$bytes = $this->still();
		// A value that is no stream is refused as a source and as a target, as the stream layer
		// refuses it everywhere.
		try {
			TBMFF::fromStreamLazy('not a stream');
			self::fail('text was read as a stream');
		} catch (TInvalidDataTypeException $e) {
			self::assertSame('streamio_source_invalid', $e->getErrorCode());
		}
		try {
			TBMFF::fromStreamLazy($this->source($bytes))->streamTo('not a stream');
			self::fail('text was written to as a stream');
		} catch (TInvalidDataTypeException $e) {
			self::assertSame('streamio_target_invalid', $e->getErrorCode());
		}
		// At open: a source that does not seek, and one that is no file of the format.
		try {
			TBMFF::fromStreamLazy(new TestNonSeekableStream($bytes));
			self::fail('a source that does not seek was read lazily');
		} catch (TIOException $e) {
			self::assertSame('Lazily reading an ISO base media file requires a seekable stream.', $e->getMessage());
		}
		foreach (['', 'short', str_repeat('x', 40), pack('N', 4000) . 'ftyp' . str_repeat('x', 40), pack('N', 8) . 'ftyp' . str_repeat('x', 40)] as $not) {
			try {
				TBMFF::fromStreamLazy($this->source($not));
				self::fail('bytes that are no file of the format were read lazily');
			} catch (TIOException $e) {
				self::assertSame('ISO base media data is invalid: missing a leading ftyp box.', $e->getMessage());
			}
		}
		// One that states more than it gives: it is refused as it is measured.
		try {
			TBMFF::fromStreamLazy(new TBMFFOverstatedStream($this->still(true)));
			self::fail('a source shorter than it said was read');
		} catch (TIOException $e) {
			self::assertStringContainsString('does not end where it says it does', $e->getMessage());
		}

		// Later: a source that was closed, and one that has become shorter.
		$source = $this->source($bytes);
		$lazy = TBMFF::fromStreamLazy($source);
		fclose($source);
		foreach ([fn () => $this->streamed($lazy), fn () => $lazy->getEXIF(), fn () => $lazy->clearPrivateData(), fn () => $lazy->toBinary()] as $use) {
			try {
				$use();
				self::fail('a closed source was read');
			} catch (TIOException $e) {
				self::assertSame('imagefile_stream_failed', $e->getErrorCode());
			}
		}
		$source = new TBMFFOverstatedStream($bytes, 0);
		$lazy = TBMFF::fromStreamLazy($source);
		$source->cut(strlen($bytes) - 30);
		try {
			$this->streamed($lazy);
			self::fail('a source that ended early was written from');
		} catch (TIOException $e) {
			self::assertSame('imagefile_stream_failed', $e->getErrorCode());
			self::assertStringContainsString('source ended after', $e->getMessage());
		}
	}

	public function testABoxWhosePayloadIsLeftInItsSourceGivesAndTakesRunsOfIt(): void
	{
		$payload = str_repeat("\0", TBMFFBox::BlockLength) . str_repeat('ab', 8) . str_repeat("\0", 40) . 'tail';
		$source = $this->source('--------' . $payload);
		$box = TBMFFFileBox::deferred('mdat', new TSourceRange(TStream::fromResource($source, false), 8, strlen($payload)));
		$held = new TBMFFFileBox('mdat', $payload);
		self::assertTrue($box->getIsDeferred());
		self::assertFalse($held->getIsDeferred());
		self::assertNull($held->getPayloadRange());
		self::assertFalse($box->getIsContainer());
		foreach ([$box, $held] as $one) {
			self::assertSame(strlen($payload), $one->getPayloadLength());
			self::assertSame(8 + strlen($payload), $one->getLength());
			self::assertSame($payload, $one->getPayload());
			self::assertSame('abab', $one->readPayload(TBMFFBox::BlockLength, 4));
			self::assertSame('tail', $one->readPayload(strlen($payload) - 4, 100), 'what there is of a part that runs past the end');
			self::assertSame('', $one->readPayload(strlen($payload) + 5, 4));
			self::assertFalse($one->holdsData(0, TBMFFBox::BlockLength));
			self::assertTrue($one->holdsData(0, TBMFFBox::BlockLength + 1), 'found in the second block');
			self::assertFalse($one->holdsData(TBMFFBox::BlockLength + 16, 40));
			self::assertTrue($one->holdsData(TBMFFBox::BlockLength + 16, 400), 'as far as the payload goes');
			self::assertFalse($one->holdsData(strlen($payload) + 5, 4), 'nothing past the end');
			self::assertSame(pack('N', 8 + strlen($payload)) . 'mdat' . $payload, $one->toBinary());
		}
		self::assertSame(strlen($payload), $box->getDeferredLength());
		self::assertSame(0, $held->getDeferredLength());
		self::assertSame(strlen($payload), (new TBMFFFileBox('moov', '', [$box]))->getDeferredLength(), 'a box answers for the boxes it holds');
		self::assertInstanceOf(TSourceRange::class, $box->toPieces()[1]);

		// Runs written over the payload are held beside the source; each takes the place of
		// what was written there before, and the box keeps its length.  A box that is held
		// is written to the same bytes.
		$at = TBMFFBox::BlockLength;
		$writes = [
			[[$at, 'ABCDEFGH'], [$at + 12, 2]],
			[[$at + 2, 'xy'], [$at + 6, 4], [$at + 7, 'overlapped by the run before it']],
			[[$at - 2, 'pq'], [$at + 3, 'Z'], [$at + 8, 'Q'], [$at + 20, 0], [$at + 21, '']],
			[[strlen($payload) - 2, 'LONGER'], [strlen($payload) + 9, 'past the end'], [0, 1]],
			[],
		];
		foreach ($writes as $runs) {
			$box->patchPayload($runs);
			$held->patchPayload($runs);
			self::assertSame(bin2hex(substr($held->getPayload(), $at - 4, 40)), bin2hex($box->readPayload($at - 4, 40)));
		}
		self::assertSame('pqABxZEFz', str_replace("\0", 'z', $box->readPayload($at - 2, 9)));
		self::assertSame('taLO', $box->readPayload(strlen($payload) - 4, 4));
		self::assertSame($held->getPayload(), $box->getPayload());
		self::assertSame(strlen($payload), $box->getPayloadLength());
		self::assertTrue($box->getIsDeferred());
		$target = TestIOHelper::memoryResource();
		$box->getPayloadRange()->writeTo($target);
		self::assertSame($held->getPayload(), TestIOHelper::contents($target), 'copied from the source with what was written over it');

		// A copy of a box is a copy of the boxes it holds, and of what was written over it.
		$parent = new TBMFFFileBox('moov', '', [new TBMFFFileBox('free', 'abc')]);
		$copy = clone $parent;
		$copy->getChildren()[0]->setPayload('xyz');
		self::assertSame('abc', $parent->getChildren()[0]->getPayload());
		$copy = clone $box;
		$copy->patchPayload([[0, 'copy']]);
		self::assertSame("\0\0\0\0", $box->readPayload(0, 4));

		// A box is a component, and a copy of one is the framework's copy of a component as
		// well: a behavior of its own, and of each box it holds, attached to the copy.
		$parent->attachBehavior('note', new TBehavior());
		$parent->getChildren()[0]->attachBehavior('note', new TBehavior());
		$copy = clone $parent;
		self::assertNotSame($parent->asa('note'), $copy->asa('note'));
		self::assertSame($copy, $copy->asa('note')->getOwner());
		self::assertSame($parent, $parent->asa('note')->getOwner());
		self::assertSame($copy->getChildren()[0], $copy->getChildren()[0]->asa('note')->getOwner());
		self::assertSame('abc', $copy->getChildren()[0]->getPayload());

		// Given bytes of its own, the box holds them and nothing of it is in the source.
		$cut = TBMFFFileBox::deferred('mdat', new TSourceRange(TStream::fromResource($source, false), 8, 4), true, false, 4096);
		self::assertTrue($cut->getIsCutShort());
		self::assertTrue($cut->getUsesLargeSize());
		$cut->patchPayload([[0, 'same']]);
		self::assertTrue($cut->getIsCutShort(), 'a run written over it does not change its length');
		$cut->setPayload('more than it had');
		self::assertFalse($cut->getIsDeferred());
		self::assertFalse($cut->getIsCutShort());
		self::assertSame('more than it had', $cut->getPayload());
		fclose($source);
	}

	public function testAnItemOfManyExtentsIsWrittenOverEachBoxOnce(): void
	{
		// Written an extent at a time, the runs already held over a payload left in its
		// source were gone through again for each: an item of ten thousand extents held a
		// scrub for half a minute.
		$tiff = $this->exif('SECRET-artist');
		$ftyp = $this->box('ftyp', 'heic' . pack('N', 0) . 'mif1heic');
		$meta = fn (int $at): string => $this->fullBox('meta', $this->box('hdlr', str_repeat("\0", 8) . 'pict' . str_repeat("\0", 12))
			. $this->fullBox('iinf', pack('n', 2) . $this->fullBox('infe', pack('nn', 1, 0) . "hvc1\0", 2) . $this->fullBox('infe', pack('nn', 2, 0) . "Exif\0", 2))
			. $this->fullBox('iloc', "\x44\x40" . pack('n', 2) . pack('nnNnNN', 1, 0, $at, 1, 0, 8) . pack('nnNn', 2, 0, $at + 8, strlen($tiff))
				. implode('', array_map(static fn (int $i): string => pack('NN', $i, 1), range(0, strlen($tiff) - 1))))
			. $this->fullBox('pitm', pack('n', 1)));
		$bytes = $ftyp . $meta(strlen($ftyp) + strlen($meta(0)) + 8) . $this->box('mdat', 'PICTURE!' . $tiff);
		$file = TPatchCountingBMFF::fromStreamLazy($this->source($bytes));
		TPatchCountingBox::$patches = 0;
		$exif = new TEXIF();
		$exif->setSignature('');
		$exif->setValueByName('Artist', 'B. Other');
		$file->setEXIF($exif);
		self::assertSame(1, TPatchCountingBox::$patches);
		$out = $this->streamed($file);
		self::assertSame(strlen($bytes), strlen($out));
		self::assertSame('B. Other', TBMFF::fromString($out)->getEXIF()?->getValueByName('Artist'));
	}

	public function testZerosManyItemsNameAreReadOnce(): void
	{
		// Each item of no known purpose is looked through for anything but zeros: items
		// that name the same bytes had them read again for each.
		$ftyp = $this->box('ftyp', 'heic' . pack('N', 0) . 'mif1heic');
		$count = 20;
		$entries = $this->fullBox('infe', pack('nn', 1, 0) . "hvc1\0", 2);
		for ($id = 2; $id <= $count + 1; $id++) {
			$entries .= $this->fullBox('infe', pack('nn', $id, 0) . "abcd\0", 2);
		}
		$meta = function (int $at) use ($entries, $count): string {
			$rows = pack('nnNnNN', 1, 0, $at, 1, 0, 8);
			for ($id = 2; $id <= $count + 1; $id++) {
				$rows .= pack('nnNnNN', $id, 0, $at + 8, 1, 0, 4096);
			}
			return $this->fullBox('meta', $this->box('hdlr', str_repeat("\0", 8) . 'pict' . str_repeat("\0", 12))
				. $this->fullBox('iinf', pack('n', $count + 1) . $entries) . $this->fullBox('iloc', "\x44\x40" . pack('n', $count + 1) . $rows) . $this->fullBox('pitm', pack('n', 1)));
		};
		$bytes = $ftyp . $meta(strlen($ftyp) + strlen($meta(0)) + 8) . $this->box('mdat', 'PICTURE!' . str_repeat("\0", 4096));
		$source = new TReadCountingStream($bytes);
		$file = TBMFF::fromStreamLazy($source);
		$source->read = 0;
		self::assertSame([], $file->getUnreadData());
		self::assertLessThan(4 * strlen($bytes), $source->read);
	}

	public function testBytesWrittenOverTheSourceArePaidForBesideIt(): void
	{
		// What is written over media data left in the source is held beside it until the
		// file is written: six copies of a block of 13 MB were each within the ceiling, and
		// together ran out of memory.
		$bytes = $this->still();
		$exif = $this->exif();
		$file = TBMFF::fromStreamLazy($this->source($bytes));
		$media = 40 + strlen($exif) + strlen($this->packet()) + strlen('SECRET-thumbnail') + strlen('SECRET-unnamed');
		TImageFile::setMaxFileSize(strlen($bytes) - $media + strlen($exif) + 8);
		$item = $file->getItem(TBMFFItem::ExifType);
		$file->setItemData($item, $this->exif('B. Other'));
		// Written again over its own bytes, it takes the place of what was written there,
		// and is not paid for again: counted each time, the fifty-ninth of two hundred
		// writes of one block was refused.
		for ($write = 0; $write < 4; $write++) {
			$file->setItemData($item, $this->exif('C. Other'));
		}
		try {
			$file->setItemData($file->getItem(TBMFFItem::MimeType), $this->packet());
			self::fail('the bytes written over the source were not paid for');
		} catch (TIOException $e) {
			self::assertStringContainsString('read whole', $e->getMessage());
		}
		TImageFile::setMaxFileSize(null);
		self::assertSame('C. Other', TBMFF::fromString($this->streamed($file))->getEXIF()?->getValueByName('Artist'));
	}
}

/** A stream that states more bytes than it holds, and can be made shorter. */
class TBMFFOverstatedStream extends TestWindowStream
{
	public function __construct(string $data, private int $more = 30)
	{
		parent::__construct($data);
	}

	public function getSize(): ?int
	{
		return strlen($this->_data) + $this->more;
	}

	public function cut(int $length): void
	{
		$this->_data = substr($this->_data, 0, $length);
		$this->more = 0;
	}
}

/** A box that counts the runs written over it, one count a call. */
class TPatchCountingBox extends TBMFFFileBox
{
	public static int $patches = 0;

	public function patchPayload(array $runs): void
	{
		self::$patches++;
		parent::patchPayload($runs);
	}
}

/** A file of {@see TPatchCountingBox}es. */
class TPatchCountingBMFF extends TBMFF
{
	public const BoxClass = TPatchCountingBox::class;
}

/** A stream that counts the bytes read from it. */
class TReadCountingStream extends TestPsr7Stream
{
	public int $read = 0;

	public function read(int $length): string
	{
		$bytes = parent::read($length);
		$this->read += strlen($bytes);
		return $bytes;
	}
}
