<?php

use Prado\Exceptions\TIOException;
use Prado\IO\Image\TImageChunk;
use Prado\IO\Image\TRIFF;
use Prado\IO\Image\TRIFFChunkType;
use Prado\IO\Image\TRIFFList;
use Prado\IO\TStream;

/**
 * The three variants of the RIFF header: `RIFX`, whose every size is big-endian, and `RF64`
 * and `BW64`, which carry sizes past four gigabytes in a leading `ds64` chunk.  Each is read
 * and written back in the form it was found, and an edit keeps `ds64` in step with what was
 * actually written.
 */
class TRIFFVariantsTest extends PHPUnit\Framework\TestCase
{
	private function chunk(string $id, string $payload, bool $big = false, ?int $stored = null): string
	{
		return $id . pack($big ? 'N' : 'V', $stored ?? strlen($payload)) . $payload . ((strlen($payload) & 1) ? "\0" : '');
	}

	private function container(string $signature, string $formType, string ...$chunks): string
	{
		$big = $signature === TRIFFChunkType::Rifx;
		$body = $formType . implode('', $chunks);
		$size = ($signature === TRIFFChunkType::Riff || $big) ? strlen($body) : TRIFFChunkType::Size64Sentinel;
		return $signature . pack($big ? 'N' : 'V', $size) . $body;
	}

	/**
	 * A 64-bit container whose `ds64` states the true container size, as a real writer's does.
	 * The `ds64` chunk's own length does not depend on its contents, so the size can be
	 * computed from a first pass and patched in.
	 * @param string $signature
	 * @param string $formType
	 * @param string $ds64
	 * @param string[] $chunks
	 */
	private function rf64(string $signature, string $formType, string $ds64, string ...$chunks): string
	{
		$body = $formType . $this->chunk(TRIFFChunkType::DataSize64, $ds64) . implode('', $chunks);
		$ds64 = substr_replace($ds64, pack('P', strlen($body)), 0, 8);
		return $signature . pack('V', TRIFFChunkType::Size64Sentinel)
			. $formType . $this->chunk(TRIFFChunkType::DataSize64, $ds64) . implode('', $chunks);
	}

	/** A `ds64` payload: the container size, the `data` size, the sample count, then a table. */
	private function ds64(int $riffSize, int $dataSize, int $samples = 0, array $table = []): string
	{
		$payload = pack('P', $riffSize) . pack('P', $dataSize) . pack('P', $samples) . pack('V', count($table));
		foreach ($table as $id => $size) {
			$payload .= $id . pack('P', $size);
		}
		return $payload;
	}

	//
	// ─── RIFX: the same grammar, big-endian ──────────────────────────────────
	//

	public function testABigEndianContainerIsReadAndWrittenAsOne(): void
	{
		$bytes = $this->container(
			TRIFFChunkType::Rifx,
			'WAVE',
			$this->chunk('fmt ', str_repeat("\x01", 16), true),
			$this->chunk('data', str_repeat("\x7f", 10), true),
		);
		$riff = TRIFF::fromString($bytes);

		self::assertSame(TRIFFChunkType::Rifx, $riff->getSignature());
		self::assertTrue($riff->getIsBigEndian());
		self::assertFalse($riff->getIsSize64());
		self::assertSame(16, strlen((string) $riff->getChunk('fmt ')?->getData()));
		self::assertSame(str_repeat("\x7f", 10), $riff->getChunk('data')?->getData());
		self::assertSame($bytes, $riff->toBinary());
	}

	public function testABigEndianEditKeepsTheByteOrder(): void
	{
		$bytes = $this->container(TRIFFChunkType::Rifx, 'WAVE', $this->chunk('data', 'abcd', true));
		$riff = TRIFF::fromString($bytes);
		$riff->addChunk(new TImageChunk('note', 0, 0, 'a note'));
		$out = $riff->toBinary();

		// The container size and both chunk sizes must be big-endian.
		self::assertSame(strlen($out) - 8, (int) unpack('N', substr($out, 4, 4))[1]);
		$round = TRIFF::fromString($out);
		self::assertSame('a note', $round->getChunk('note')?->getData());
		self::assertSame('abcd', $round->getChunk('data')?->getData());
	}

	public function testNestedListsInheritTheByteOrder(): void
	{
		$inner = $this->chunk('IART', "Someone\0", true);
		$bytes = $this->container(
			TRIFFChunkType::Rifx,
			'WAVE',
			$this->chunk(TRIFFChunkType::RiffList, TRIFFChunkType::InfoList . $inner, true),
		);
		$riff = TRIFF::fromString($bytes);
		$list = $riff->getList(TRIFFChunkType::InfoList);

		self::assertInstanceOf(TRIFFList::class, $list);
		self::assertTrue($list->getIsBigEndian(), 'a list reads its children the way the container does');
		self::assertSame("Someone\0", $list->getChunk('IART')?->getData());
		self::assertSame($bytes, $riff->toBinary());

		$list->setChunk(new TImageChunk('ICMT', 0, 0, "Edited\0"));
		self::assertSame("Edited\0", TRIFF::fromString($riff->toBinary())->getList(TRIFFChunkType::InfoList)?->getChunk('ICMT')?->getData());
	}

	public function testTheByteOrderOfAListCanBeSet(): void
	{
		$list = new TRIFFList(TRIFFChunkType::RiffList, 4, 0, TRIFFChunkType::InfoList);
		self::assertFalse($list->getIsBigEndian(), 'a list authored from nothing is little-endian');
		$list->setIsBigEndian(true);
		self::assertTrue($list->getIsBigEndian());
	}

	//
	// ─── RF64 and BW64: the sizes live in ds64 ───────────────────────────────
	//

	/** @dataProvider size64Provider */
	public function testASixtyFourBitContainerTakesItsSizesFromDs64(string $signature): void
	{
		$data = str_repeat("\x7f", 10);
		$ds64 = $this->ds64(0, strlen($data), 5);
		$bytes = $this->container(
			$signature,
			'WAVE',
			$this->chunk(TRIFFChunkType::DataSize64, $ds64),
			$this->chunk('fmt ', str_repeat("\x01", 16)),
			$this->chunk('data', $data, false, TRIFFChunkType::Size64Sentinel),
		);
		$riff = TRIFF::fromString($bytes);

		self::assertSame($signature, $riff->getSignature());
		self::assertTrue($riff->getIsSize64());
		self::assertFalse($riff->getIsBigEndian());
		self::assertSame($data, $riff->getChunk('data')?->getData(), 'the sentinel resolved through ds64');
		self::assertSame(16, strlen((string) $riff->getChunk('fmt ')?->getData()), 'an ordinary size is still its own');
	}

	public static function size64Provider(): array
	{
		return [TRIFFChunkType::Rf64 => [TRIFFChunkType::Rf64], TRIFFChunkType::Bw64 => [TRIFFChunkType::Bw64]];
	}

	public function testTheSentinelAndDs64AreBothRewritten(): void
	{
		$data = str_repeat("\x7f", 10);
		$bytes = $this->container(
			TRIFFChunkType::Rf64,
			'WAVE',
			$this->chunk(TRIFFChunkType::DataSize64, $this->ds64(0, strlen($data), 5)),
			$this->chunk('data', $data, false, TRIFFChunkType::Size64Sentinel),
		);
		$riff = TRIFF::fromString($bytes);
		$riff->addChunk(new TImageChunk('note', 0, 0, str_repeat('Z', 40)));
		$out = $riff->toBinary();

		self::assertSame(TRIFFChunkType::Size64Sentinel, (int) unpack('V', substr($out, 4, 4))[1], 'the container keeps the sentinel');
		$round = TRIFF::fromString($out);
		$ds64 = (string) $round->getChunk(TRIFFChunkType::DataSize64)?->getData();
		self::assertSame(strlen($out) - 8, (int) unpack('P', substr($ds64, 0, 8))[1], 'ds64 states the new container size');
		self::assertSame(10, (int) unpack('P', substr($ds64, 8, 8))[1], 'and the unchanged data size');
		self::assertSame(5, (int) unpack('P', substr($ds64, 16, 8))[1], 'the sample count is left alone');
		self::assertSame($data, $round->getChunk('data')?->getData());
		self::assertSame(str_repeat('Z', 40), $round->getChunk('note')?->getData());
	}

	public function testATableEntryGivesAnyChunkASixtyFourBitSize(): void
	{
		$big = str_repeat('B', 30);
		$bytes = $this->container(
			TRIFFChunkType::Rf64,
			'WAVE',
			$this->chunk(TRIFFChunkType::DataSize64, $this->ds64(0, 0, 0, ['huge' => strlen($big)])),
			$this->chunk('huge', $big, false, TRIFFChunkType::Size64Sentinel),
		);
		$riff = TRIFF::fromString($bytes);
		self::assertSame($big, $riff->getChunk('huge')?->getData());

		// The table entry is rewritten with whatever the chunk now holds.
		$riff->getChunk('huge')?->setData(str_repeat('C', 50));
		$out = $riff->toBinary();
		$ds64 = (string) TRIFF::fromString($out)->getChunk(TRIFFChunkType::DataSize64)?->getData();
		self::assertSame('huge', substr($ds64, 28, 4));
		self::assertSame(50, (int) unpack('P', substr($ds64, 32, 8))[1]);
		self::assertSame(str_repeat('C', 50), TRIFF::fromString($out)->getChunk('huge')?->getData());
	}

	public function testAChunkWithNoSixtyFourBitEntryKeepsItsOwnSize(): void
	{
		$bytes = $this->rf64(
			TRIFFChunkType::Rf64,
			'WAVE',
			$this->ds64(0, 4),
			$this->chunk('data', 'abcd', false, TRIFFChunkType::Size64Sentinel),
			$this->chunk('fmt ', str_repeat("\x01", 16)),
		);
		$out = TRIFF::fromString($bytes)->toBinary();
		self::assertSame(16, (int) unpack('V', substr($out, (int) strpos($out, 'fmt ') + 4, 4))[1]);
		self::assertSame($bytes, $out, 'and the whole container is byte-faithful');
	}

	public function testWithoutAUsableDs64TheRealSizeIsWrittenInstead(): void
	{
		// A 64-bit signature whose first chunk is not ds64: nothing can resolve a sentinel.  A
		// file that was only read is written as it was read; a write that changes its length
		// states the size it actually wrote rather than keeping an unreadable one.
		$bytes = $this->container(TRIFFChunkType::Rf64, 'WAVE', $this->chunk('fmt ', 'abcd'));
		$riff = TRIFF::fromString($bytes);
		self::assertSame('abcd', $riff->getChunk('fmt ')?->getData());
		self::assertSame($bytes, $riff->toBinary());
		$riff->addChunk(new TImageChunk('data', 2, 0, 'ef'));
		$out = $riff->toBinary();
		self::assertSame(strlen($out) - 8, (int) unpack('V', substr($out, 4, 4))[1]);
		self::assertSame(TRIFFChunkType::Rf64, $riff->getSignature(), 'the signature is still kept');

		// A ds64 too short to read is carried through untouched, and cannot size anything.
		$short = $this->container(TRIFFChunkType::Rf64, 'WAVE', $this->chunk(TRIFFChunkType::DataSize64, 'tiny'));
		$riff = TRIFF::fromString($short);
		self::assertSame('tiny', $riff->getChunk(TRIFFChunkType::DataSize64)?->getData());
		$riff->addChunk(new TImageChunk('data', 2, 0, 'ef'));
		self::assertSame(strlen($riff->toBinary()) - 8, (int) unpack('V', substr($riff->toBinary(), 4, 4))[1]);
	}

	public function testATruncatedTableStopsTheRead(): void
	{
		// A table claiming two entries but holding one.
		$payload = pack('P', 0) . pack('P', 0) . pack('P', 0) . pack('V', 2) . 'huge' . pack('P', 30);
		$bytes = $this->rf64(
			TRIFFChunkType::Rf64,
			'WAVE',
			$payload,
			$this->chunk('huge', str_repeat('B', 30), false, TRIFFChunkType::Size64Sentinel),
		);
		$riff = TRIFF::fromString($bytes);
		self::assertSame(str_repeat('B', 30), $riff->getChunk('huge')?->getData());
		self::assertSame($bytes, $riff->toBinary());
	}

	//
	// ─── The signature itself ────────────────────────────────────────────────
	//

	public function testAnOrdinaryContainerIsUnchanged(): void
	{
		$bytes = $this->container(TRIFFChunkType::Riff, 'WEBP', $this->chunk('VP8 ', 'pixels'));
		$riff = TRIFF::fromString($bytes);
		self::assertSame(TRIFFChunkType::Riff, $riff->getSignature());
		self::assertFalse($riff->getIsBigEndian());
		self::assertFalse($riff->getIsSize64());
		self::assertSame($bytes, $riff->toBinary());
	}

	public function testTheSignatureIsWritable(): void
	{
		$riff = TRIFF::fromString($this->container(TRIFFChunkType::Riff, 'WAVE', $this->chunk('data', 'abcd')));
		$riff->setSignature(TRIFFChunkType::Rifx);
		$out = $riff->toBinary();
		self::assertStringStartsWith(TRIFFChunkType::Rifx, $out);
		self::assertSame('abcd', TRIFF::fromString($out)->getChunk('data')?->getData(), 'and the sizes follow');
	}

	public function testAnUnknownSignatureIsRefused(): void
	{
		$riff = new TRIFF();
		$this->expectException(TIOException::class);
		$riff->setSignature('JUNK');
	}

	public function testSomethingThatIsNoVariantIsRefused(): void
	{
		$this->expectException(TIOException::class);
		TRIFF::fromString('FORM' . pack('V', 4) . 'AIFF');
	}

	//
	// ─── Streaming ───────────────────────────────────────────────────────────
	//

	public function testAVariantStreamsOutAsItself(): void
	{
		foreach ([TRIFFChunkType::Rifx, TRIFFChunkType::Riff] as $signature) {
			$big = $signature === TRIFFChunkType::Rifx;
			$bytes = $this->container($signature, 'WAVE', $this->chunk('data', str_repeat('d', 20), $big));
			$riff = TRIFF::fromStreamLazy(TStream::fromString($bytes), ['data']);

			self::assertSame($signature, $riff->getSignature());
			self::assertNotNull($riff->getChunk('data')?->getDeferredRange());
			$target = TStream::fromString('');
			$riff->streamTo($target);
			$target->seek(0);
			self::assertSame($bytes, $target->getContents(), $signature . ' streams back unchanged');
		}
	}

	public function testASixtyFourBitContainerStreamsWithItsSizesResolved(): void
	{
		$data = str_repeat('d', 20);
		$bytes = $this->container(
			TRIFFChunkType::Rf64,
			'WAVE',
			$this->chunk(TRIFFChunkType::DataSize64, $this->ds64(0, strlen($data), 7)),
			$this->chunk('data', $data, false, TRIFFChunkType::Size64Sentinel),
		);
		$riff = TRIFF::fromStreamLazy(TStream::fromString($bytes), ['data']);
		self::assertSame(strlen($data), $riff->getChunk('data')?->getSize(), 'the deferred chunk knows its real size');

		$target = TStream::fromString('');
		$riff->streamTo($target);
		$target->seek(0);
		$out = $target->getContents();
		self::assertSame(TRIFFChunkType::Size64Sentinel, (int) unpack('V', substr($out, 4, 4))[1]);
		self::assertSame($data, TRIFF::fromString($out)->getChunk('data')?->getData());
	}

	//
	// ─── Written as it was read ──────────────────────────────────────────────
	//

	/** Writes a container through the lazy reader. */
	private function streamed(string $bytes, array $defer = ['data']): string
	{
		$riff = TRIFF::fromStreamLazy(TestIOHelper::dataResource($bytes), $defer);
		$out = TestIOHelper::dataResource('');
		$riff->streamTo($out);
		rewind($out);
		return (string) stream_get_contents($out);
	}

	public function testALastChunkWithNoPadByteIsWrittenWithoutOne(): void
	{
		// Some writers end a file on an odd chunk and no byte to pad it.
		$body = 'WAVE' . $this->chunk('fmt ', str_repeat("\x01", 16)) . 'data' . pack('V', 5) . 'ABCDE';
		$bytes = 'RIFF' . pack('V', strlen($body)) . $body;
		self::assertSame($bytes, TRIFF::fromString($bytes)->toBinary());
		self::assertSame($bytes, $this->streamed($bytes));
		self::assertSame($bytes, $this->streamed($bytes, []));

		// It is padded again once it is no longer the last, or the list is set anew.
		$riff = TRIFF::fromString($bytes);
		$riff->addChunk(new TImageChunk('note', 2, 0, 'hi'));
		self::assertStringEndsWith("ABCDE\0note" . pack('V', 2) . 'hi', $riff->toBinary());

		// The same inside a list, at any depth.
		$inner = 'INFO' . $this->chunk('INAM', 'even') . 'IART' . pack('V', 3) . 'odd';
		$listed = 'RIFF' . pack('V', 4 + 8 + strlen($inner) + 1) . 'WAVE' . 'LIST' . pack('V', strlen($inner)) . $inner . "\0";
		$riff = TRIFF::fromString($listed);
		self::assertCount(2, $riff->getList('INFO')->getChunks());
		self::assertSame($listed, $riff->toBinary());
		$riff->getList('INFO')->addChunk(new TImageChunk('ICMT', 2, 0, 'hi'));
		self::assertStringContainsString("odd\0ICMT", $riff->toBinary());
		$riff = TRIFF::fromString($listed);
		$riff->getList('INFO')->getChunks();
		$riff->getList('INFO')->setData('INFO' . 'IART' . pack('V', 3) . 'new');
		$riff->getList('INFO')->getChunks();
		self::assertSame($riff->toBinary(), TRIFF::fromString($riff->toBinary())->toBinary());

		// A file with no chunk at all has no last chunk.
		self::assertNull(TRIFF::findUnpadded([], 12));
	}

	public function testALastChunkCutShortStatesWhatItStated(): void
	{
		// A file cut off inside its last chunk: the chunk is read with what the file has of
		// it, and a file that was only read is written back stating the length it stated,
		// by either reader -- written with the length it held, a tool that only read the
		// file changed it.  Once something follows it, or it holds other bytes, it states
		// what it holds.
		$fmt = $this->chunk('fmt ', str_repeat("\x01", 16));
		$cut = 'WAVE' . $fmt . 'data' . pack('V', 100) . str_repeat("\x80", 10);
		$bytes = 'RIFF' . pack('V', strlen($cut)) . $cut;
		$riff = TRIFF::fromString($bytes);
		self::assertSame(str_repeat("\x80", 10), $riff->getChunk('data')->getData());
		self::assertSame([$bytes, $bytes, $bytes], [$riff->toBinary(), $this->streamed($bytes), $this->streamed($bytes, [])]);
		$riff->getChunk('data')->setData(str_repeat("\x81", 12));
		self::assertSame('RIFF' . pack('V', strlen($cut) + 2) . 'WAVE' . $fmt . 'data' . pack('V', 12) . str_repeat("\x81", 12), $riff->toBinary());
		$riff = TRIFF::fromString($bytes);
		$riff->addChunk(new TImageChunk('note', 2, 0, 'hi'));
		self::assertStringContainsString('data' . pack('V', 10) . str_repeat("\x80", 10) . 'note', $riff->toBinary());

		// The same for the last child of a list that ends the file, at any depth, read
		// whole or into its children.
		$inner = 'INFO' . $this->chunk('INAM', 'even') . 'IART' . pack('V', 50) . 'cut';
		$listed = 'RIFF' . pack('V', 4 + 8 + strlen($inner)) . 'WAVE' . 'LIST' . pack('V', strlen($inner)) . $inner;
		$riff = TRIFF::fromString($listed);
		self::assertSame($listed, $riff->toBinary());
		self::assertSame('cut', $riff->getList('INFO')->getChunk('IART')->getData());
		self::assertSame($listed, $riff->toBinary());
		self::assertSame($listed, $this->streamed($listed, []));
		$riff->getList('INFO')->addChunk(new TImageChunk('ICMT', 2, 0, 'hi'));
		self::assertStringContainsString('IART' . pack('V', 3) . "cut\0ICMT", $riff->toBinary());

		// A 64-bit file cut off in its sound keeps the size its table states for the sound.
		$rest = $fmt . 'data' . pack('V', TRIFFChunkType::Size64Sentinel) . str_repeat("\x80", 10);
		$wide = $this->rf64(TRIFFChunkType::Rf64, 'WAVE', pack('PPPV', 0, 5000, 5000, 0), $rest);
		$riff = TRIFF::fromString($wide);
		self::assertSame(str_repeat("\x80", 10), $riff->getChunk('data')->getData());
		self::assertSame([$wide, $wide], [$riff->toBinary(), $this->streamed($wide)]);
	}

	public function testAContainerSizeThatSaysNothingIsWrittenAsItWasRead(): void
	{
		// A size under four, or one that reaches past the file, says nothing of where the
		// container ends, which is then the end of the file.  A file that was only read is
		// written with the size it stated; one whose chunks changed in length states the
		// length it has.  So is the container size in the table of a 64-bit file.
		$chunks = $this->chunk('fmt ', str_repeat("\x01", 16)) . $this->chunk('data', str_repeat("\x80", 10));
		$written = [];
		foreach ([0, 3, 5000] as $stated) {
			$bytes = 'RIFF' . pack('V', $stated) . 'WAVE' . $chunks;
			$riff = TRIFF::fromString($bytes);
			$written[] = [$riff->toBinary() === $bytes, $this->streamed($bytes) === $bytes, $this->streamed($bytes, []) === $bytes];
			$riff->getChunk('data')->setData(str_repeat("\x80", 12));
			$written[] = substr($riff->toBinary(), 4, 4) === pack('V', 4 + strlen($chunks) + 2);
		}
		self::assertSame(array_merge(...array_fill(0, 3, [[true, true, true], true])), $written);

		// The table's own size of the container says nothing where it cannot hold the table:
		// read as the end, the two readers disagreed on whether the file had a table.
		foreach ([7, 5000] as $stated) {
			$wide = TRIFFChunkType::Rf64 . pack('V', TRIFFChunkType::Size64Sentinel) . 'WAVE' . $this->chunk(TRIFFChunkType::DataSize64, pack('PPPV', $stated, 10, 10, 0)) . $chunks;
			$riff = TRIFF::fromString($wide);
			self::assertCount(3, $riff->getChunks());
			self::assertSame([$wide, $wide], [$riff->toBinary(), $this->streamed($wide)]);
			$riff->getChunk('data')->setData(str_repeat("\x80", 12));
			self::assertSame(pack('P', 4 + 36 + strlen($chunks) + 2), substr($riff->toBinary(), 20, 8));
		}
	}

	public function testASixtyFourBitFileThatStatesItsSizesItselfIsWrittenSo(): void
	{
		// A file under four gigabytes may be written with a size table and real sizes
		// in the headers as well: it is written back that way, eagerly and lazily.
		$chunks = $this->chunk('fmt ', str_repeat("\x01", 16)) . $this->chunk('JUNK', str_repeat("\0", 20)) . $this->chunk('JUNK', str_repeat("\0", 20)) . $this->chunk('data', str_repeat("\x80", 100));
		$size = 4 + 8 + 28 + strlen($chunks);
		$bytes = TRIFFChunkType::Rf64 . pack('V', $size) . 'WAVE' . $this->chunk(TRIFFChunkType::DataSize64, pack('PPPV', $size, 100, 100, 0)) . $chunks;
		self::assertSame($bytes, TRIFF::fromString($bytes)->toBinary());
		self::assertSame($bytes, $this->streamed($bytes));

		// A table entry speaks for the chunk that was read through it; a second chunk of
		// that id states its own size, as it did.
		$rest = $this->chunk('fmt ', str_repeat("\x01", 16)) . 'axml' . pack('V', TRIFFChunkType::Size64Sentinel) . str_repeat('A', 40) . $this->chunk('axml', str_repeat('B', 20))
			. 'data' . pack('V', TRIFFChunkType::Size64Sentinel) . str_repeat("\x80", 100);
		$ds64 = $this->chunk(TRIFFChunkType::DataSize64, pack('PPPV', 4 + 8 + 40 + strlen($rest), 100, 100, 1) . 'axml' . pack('P', 40));
		$bytes = TRIFFChunkType::Rf64 . pack('V', TRIFFChunkType::Size64Sentinel) . 'WAVE' . $ds64 . $rest;
		self::assertSame($bytes, TRIFF::fromString($bytes)->toBinary());
		self::assertSame($bytes, $this->streamed($bytes));

		// Two chunks of one id read through the one entry are of one length, and stay so
		// written; when one of them is changed, it states its own size.
		$twice = $this->chunk('fmt ', str_repeat("\x01", 16)) . str_repeat('axml' . pack('V', TRIFFChunkType::Size64Sentinel) . str_repeat('A', 40), 2) . $this->chunk('data', str_repeat("\x80", 100));
		$ds64 = $this->chunk(TRIFFChunkType::DataSize64, pack('PPPV', 4 + 8 + 40 + strlen($twice), 100, 100, 1) . 'axml' . pack('P', 40));
		$bytes = TRIFFChunkType::Rf64 . pack('V', TRIFFChunkType::Size64Sentinel) . 'WAVE' . $ds64 . $twice;
		$riff = TRIFF::fromString($bytes);
		self::assertSame($bytes, $riff->toBinary());
		$riff->getChunks()[3]->setData('changed!');
		$round = TRIFF::fromString($riff->toBinary());
		self::assertSame([40, 8], [strlen($round->getChunks()[2]->getData()), strlen($round->getChunks()[3]->getData())]);
		self::assertSame($riff->toBinary(), $round->toBinary());
	}

	public function testWhatALazyReadLeftInItsSourceIsCounted(): void
	{
		$bytes = $this->container(TRIFFChunkType::Riff, 'AVI ', $this->chunk('fmt ', 'abcd'), $this->chunk('data', str_repeat('x', 50)))
			. $this->container(TRIFFChunkType::Riff, 'AVIX', $this->chunk('data', str_repeat('y', 20)))
			. 'trailing';
		self::assertSame(0, TRIFF::fromString($bytes)->getDeferredSize());
		$lazy = TRIFF::fromStreamLazy(TestIOHelper::dataResource($bytes), ['data']);
		self::assertSame(50 + (12 + 8 + 20) + 8, $lazy->getDeferredSize());
		self::assertSame(40, $lazy->getSegmentsLength());
		self::assertSame($bytes, $lazy->toBinary());

		// The chunks that follow the container are handed over as they are held, and taken back.
		$segments = $lazy->getSegments();
		self::assertNotSame('', $segments);
		$lazy->setSegments(str_repeat('z', 40));
		self::assertSame(str_repeat('z', 40), $lazy->getSegments());
		self::assertStringContainsString(str_repeat('z', 40) . 'trailing', $lazy->toBinary());
	}

	public function testADeferredChunkIsReadWholeOnlyWhereAFileOfItsLengthWouldBe(): void
	{
		$bytes = $this->container(TRIFFChunkType::Riff, 'WAVE', $this->chunk('data', str_repeat('x', 5000)));
		$lazy = TRIFF::fromStreamLazy(TestIOHelper::dataResource($bytes), ['data']);
		self::assertSame(str_repeat('x', 5000), $lazy->getChunk('data')->getData());
		\Prado\IO\Image\TImageFile::setMaxFileSize(1024);
		try {
			$lazy->getChunk('data')->getData();
			self::fail('a chunk longer than may be read whole was read');
		} catch (\Prado\Exceptions\TIOException $e) {
			self::assertStringContainsString('may be read whole', $e->getMessage());
		} finally {
			\Prado\IO\Image\TImageFile::setMaxFileSize(null);
		}
	}
}
