<?php

use Prado\Exceptions\TIOException;
use Prado\IO\Image\Meta\TEXIFAudio;
use Prado\IO\Image\TImageChunk;
use Prado\IO\Image\TRIFF;
use Prado\IO\Image\TRIFFChunkType;
use Prado\IO\Image\TRIFFList;
use Prado\IO\Image\TRIFFTags;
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

	public function testACopyIsWrittenInTheFormTheFileWasReadIn(): void
	{
		// What a container knows of a chunk it was read with -- that it had no pad byte,
		// that it was cut short, that it stated its own size -- it knew by the chunk, which
		// is another in a copy: the copy was then written in another form than the file.
		$fmt = $this->chunk('fmt ', str_repeat("\x01", 16));
		$riff = static fn (string $body): string => 'RIFF' . pack('V', 4 + strlen($body)) . 'WAVE' . $body;
		$inner = 'INFO' . $this->chunk('INAM', 'even') . 'IART' . pack('V', 50) . 'cut';
		$odd = 'INFO' . $this->chunk('INAM', 'even') . 'IART' . pack('V', 3) . 'odd';
		$stated = $fmt . $this->chunk('data', str_repeat("\x80", 100));
		$files = [
			'no pad byte' => $riff($fmt . 'data' . pack('V', 5) . 'ABCDE'),
			'cut short' => $riff($fmt . 'data' . pack('V', 100) . 'ABCD'),
			'no pad byte in a list' => $riff('LIST' . pack('V', strlen($odd)) . $odd . "\0"),
			'cut short in a list' => $riff('LIST' . pack('V', strlen($inner)) . $inner),
			'sizes of its own' => TRIFFChunkType::Rf64 . pack('V', 40 + strlen($stated)) . 'WAVE' . $this->chunk(TRIFFChunkType::DataSize64, pack('PPPV', 40 + strlen($stated), 100, 100, 0)) . $stated,
		];
		$written = [];
		foreach ($files as $name => $bytes) {
			$file = TRIFF::fromString($bytes);
			$file->getList('INFO')?->getChunks();
			$copy = clone $file;
			$written[$name] = [$copy->toBinary() === $bytes];
			$copy->getChunks()[0]->setData('INFO');
			$written[$name][] = $file->toBinary() === $bytes;
			// And it is the chunk of the copy that is known, not the one it was made of: one
			// that is no longer among the chunks says nothing of those that are.
			$chunks = $file->getChunks();
			array_pop($chunks);
			$file->setChunks($chunks);
			$written[$name][] = (clone $file)->toBinary() === $file->toBinary();
		}
		self::assertSame(array_fill_keys(array_keys($files), [true, true, true]), $written);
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

	//
	// ─── What pads an odd chunk ──────────────────────────────────────────────
	//

	/**
	 * What both readers make of a container: the types of its chunks, whether each writes it
	 * back as it was read, and the types of the children of its lists after them.
	 * @param string $bytes
	 * @return array{0: string, 1: bool, 2: bool, 3: bool}
	 */
	private function readTwice(string $bytes): array
	{
		$types = [];
		$same = [];
		foreach ([TRIFF::fromString($bytes), TRIFF::fromStreamLazy(TestIOHelper::dataResource($bytes), ['data'])] as $riff) {
			$types[] = implode(',', array_map(static fn (TImageChunk $chunk): string => $chunk->getType(), $riff->getChunks()));
			foreach ($riff->getChunks() as $chunk) {
				if ($chunk instanceof TRIFFList) {
					$types[count($types) - 1] .= '(' . implode(',', array_map(static fn (TImageChunk $child): string => $child->getType(), $chunk->getChunks())) . ')';
				}
			}
			$target = TestIOHelper::tempResource();
			$riff->streamTo($target);
			$same[] = $riff->toBinary() === $bytes && TestIOHelper::contents($target) === $bytes;
		}
		return [$types[0], $types[0] === $types[1], ...$same];
	}

	public function testAPadByteThatIsNotZeroIsWrittenAsItWasRead(): void
	{
		// The byte after an odd payload was written as a zero whatever the file had there,
		// so a file that was only read came back another file.
		$odd = static fn (string $id, string $payload, string $pad, bool $big = false): string => $id . pack($big ? 'N' : 'V', strlen($payload)) . $payload . $pad;
		$read = [];
		foreach ([TRIFFChunkType::Riff, TRIFFChunkType::Rifx] as $signature) {
			$big = $signature === TRIFFChunkType::Rifx;
			$list = 'INFO' . $odd('INAM', 'abc', 'q', $big) . $odd('ISFT', 'abcde', "\xFF", $big);
			$read[] = $this->readTwice($this->container($signature, 'WAVE', $odd('data', 'abc', ' ', $big), $this->chunk('LIST', $list, $big), $odd('note', 'a', "\x01", $big)));
		}
		$rest = $odd('data', 'abc', ' ') . $odd('note', 'a', '!');
		$read[] = $this->readTwice($this->rf64(TRIFFChunkType::Rf64, 'WAVE', $this->ds64(0, 3), $rest));
		self::assertSame([['data,LIST,note(INAM,ISFT)', true, true, true], ['data,LIST,note(INAM,ISFT)', true, true, true], ['ds64,data,note', true, true, true]], $read);

		// The byte goes with the payload it followed: another of its length keeps it, one of
		// another length is padded as any chunk is, and a zero is what belongs there.
		$chunk = TRIFF::fromString($this->container(TRIFFChunkType::Riff, 'WAVE', $odd('note', 'abc', 'x')))->getChunks()[0];
		$pads = [$chunk->getPad()];
		foreach (['xyz', 'vwxyz'] as $payload) {
			$chunk->setData($payload);
			$pads[] = $chunk->getPad();
		}
		$chunk->setPad("\0");
		$pads[] = $chunk->getPad();
		self::assertSame(['x', 'x', null, null], $pads);

		$list = TRIFF::fromString($this->container(TRIFFChunkType::Riff, 'WAVE', $odd('LIST', 'INFOabc', 'x')))->getChunks()[0];
		self::assertInstanceOf(TRIFFList::class, $list);
		$list->getChunks();
		$list->setData('INFOxyz');
		$pads = [$list->getPad()];
		$list->setData('INFO');
		$pads[] = $list->getPad();
		self::assertSame(['x', null], $pads, 'a list that was read into chunks answers the same');
	}

	public function testAnOddChunkWithNoPadByteIsFollowedByTheNextAtOnce(): void
	{
		// Some writers leave the pad byte out.  Read as padded, the header of what follows
		// was read from its second byte and stated a chunk of gigabytes, which was the last.
		$none = static fn (string $id, string $payload, bool $big = false, ?int $stored = null): string => $id . pack($big ? 'N' : 'V', $stored ?? strlen($payload)) . $payload;
		$read = [];
		foreach ([TRIFFChunkType::Riff, TRIFFChunkType::Rifx] as $signature) {
			$big = $signature === TRIFFChunkType::Rifx;
			$list = $this->chunk('LIST', 'INFO' . $none('INAM', 'abc', $big) . $none('ISFT', 'abcde', $big) . $this->chunk('ICMT', 'end!', $big), $big);
			$read[] = $this->readTwice($this->container($signature, 'WAVE', $none('note', 'a', $big), $list, $none('data', 'abc', $big), $none('smpl', 'abc', $big)));
		}
		$sentinel = TRIFFChunkType::Size64Sentinel;
		$read[] = $this->readTwice($this->rf64(TRIFFChunkType::Rf64, 'WAVE', $this->ds64(0, 5, 0, ['axml' => 3]), $none('data', 'abcde', false, $sentinel), $none('axml', 'abc', false, $sentinel), $this->chunk('note', 'a')));
		$both = ['note,LIST,data,smpl(INAM,ISFT,ICMT)', true, true, true];
		self::assertSame([$both, $both, ['ds64,data,axml,note', true, true, true]], $read);
	}

	public function testAByteIsThePadUnlessNoChunkCanBeginAfterIt(): void
	{
		$fits = 'LIST' . pack('V', 6) . 'INFO' . "\0\0";
		$cases = [
			'a chunk of the format, and none after the byte' => [$fits, true],
			'one that ends the bytes' => ['data' . pack('V', 0), true],
			'a chunk of media' => ['00dc' . pack('V', 2) . 'ab', true],
			'an id no format defines' => ['LISt' . pack('V', 6) . 'INFO' . "\0\0", false],
			'a chunk that is not all there' => ['LIST' . pack('V', 90) . 'INFO' . "\0\0", false],
			'a size of all ones, which is no more than a size here' => ["LIST\xFF\xFF\xFF\xFFINFO\0\0", false],
			'a chunk after the byte as well' => ['data' . pack('V', 4) . "\0abc" . $fits, false],
			'one that ends the bytes there' => ["data\x01\0\0\0\0", false],
			'one that just fits there' => ["data\x01\x05\0\0\0" . str_repeat('b', 0x501 - 1), false],
			'the same, one byte short of it' => ["data\x05\0\0\0" . "\0" . 'abcd', false],
			'too few bytes for a header' => ['LIST' . pack('v', 0) . "\0", false],
		];
		$found = [];
		$same = [];
		foreach ($cases as $name => [$rest]) {
			$bytes = $this->container(TRIFFChunkType::Riff, 'WAVE', 'note' . pack('V', 3) . 'abc' . $rest);
			$found[$name] = TRIFF::fromString($bytes)->getChunks()[0]->getPad() === '';
			$same[$name] = array_slice($this->readTwice($bytes), 1);
		}
		self::assertSame(array_map(static fn (array $case): bool => $case[1], $cases), $found);
		self::assertSame(array_fill_keys(array_keys($cases), [true, true, true]), $same, 'both readers agree, and each writes what it read');

		// A chunk that runs past the end says nothing where the bytes may have been cut off:
		// the size of the container, or of a list, that would say where they end does not.
		$rest = 'note' . pack('V', 3) . 'abc' . $fits;
		$cut = [
			'RIFF' . pack('V', 90000) . 'WAVE' . $rest,
			'RIFF' . pack('V', 0) . 'WAVE' . $rest,
			'RIFF' . pack('V', 8 + 4 + strlen($rest) + 4) . 'WAVELIST' . pack('V', 90000) . 'adtl' . $rest,
		];
		$pads = [];
		foreach ($cut as $bytes) {
			$riff = TRIFF::fromString($bytes);
			$pads[] = ($riff->getList('adtl') ?? $riff)->getChunks()[0]->getPad();
			$same[] = array_slice($this->readTwice($bytes), 1);
		}
		self::assertSame([['L', 'L', 'L'], array_fill(0, 3, [true, true, true])], [$pads, array_slice($same, -3)]);
	}

	public function testTheIdsAChunkIsToldByAreTheOnesTheFormatsDefine(): void
	{
		$ids = [];
		foreach ([\Prado\IO\Image\TAVI::ReadOnceChunks, \Prado\IO\Image\TAVI::KnownChunks, \Prado\IO\Image\TWebP::KnownChunks, TEXIFAudio::AudioChunks, TEXIFAudio::WaveListChunks, TEXIFAudio::PaddingChunks, TEXIFAudio::CarrierChunks] as $list) {
			array_push($ids, ...$list);
		}
		foreach ([TRIFFTags::PrivacyInfoTags, TRIFFTags::PrivacyExifTags] as $lists) {
			array_push($ids, ...array_merge(...array_values($lists)));
		}
		array_push($ids, ...array_keys(TRIFFTags::KeptInfoTags), ...array_keys(TRIFFTags::KeptExifTags));
		self::assertSame([], array_values(array_diff(array_filter($ids, static fn (string $id): bool => strlen($id) === 4), TRIFF::KnownIds)));
		// None is another from its second character on, so where the header at once is one, a
		// reader that goes by the header after the byte finds no chunk that it knows there.
		$heads = array_map(static fn (string $id): string => substr($id, 0, 3), TRIFF::KnownIds);
		self::assertSame([], array_values(array_filter(TRIFF::KnownIds, static fn (string $id): bool => in_array(substr($id, 1), $heads, true))));
	}

	public function testWhatFollowsAPaddedChunkIsReadWhateverTheFileEndsWith(): void
	{
		// The byte that pads a chunk may be any: `~` before a `LIST` was taken for the first
		// of a `~LIS` where the file ended in zeros or held a chunk of no readable id, and
		// all that followed was lost to a scrub.
		$ends = ['', "\0\0\0\0\0\0\0\0\0\0", $this->chunk("\1\2ab", 'x'), "\0\0\0"];
		$read = [];
		foreach ([TRIFFChunkType::Riff, TRIFFChunkType::Rifx] as $signature) {
			$big = $signature === TRIFFChunkType::Rifx;
			$odd = static fn (string $id, string $payload, string $pad): string => $id . pack($big ? 'N' : 'V', strlen($payload)) . $payload . $pad;
			foreach ($ends as $end) {
				foreach (['~', 'd', "\xFF"] as $pad) {
					$tags = $odd('LIST', 'INFO' . $odd('IZZZ', 'a', $pad) . $odd('INAM', 'abc', $pad) . $odd('ISFT', 'abc', $pad) . $end . "\0", strlen($end) & 1 ? '' : $pad);
					$bytes = $this->container($signature, 'WAVE', $odd('JUNK', 'a', $pad), $odd('data', 'abc', $pad), $tags, $odd('note', 'abc', $pad), $end);
					$found = $this->readTwice($bytes);
					$read[str_starts_with($found[0], 'JUNK,data,LIST,note') && str_contains($found[0], '(IZZZ,INAM,ISFT') && $found[1] && $found[2] && $found[3] ? 'whole' : $found[0]] = true;
				}
			}
		}
		self::assertSame(['whole'], array_keys($read));
	}

	public function testAPadByteDoesNotHideWhatOtherReadersShow(): void
	{
		// `d` before a small chunk `ata\x80` opens a `data` of the length of the rest: read so,
		// the tags in it were the sound, and a scrub of everything left them there.
		$tags = $this->chunk('LIST', 'INFO' . $this->chunk('IART', 'SECRET'));
		$sound = $this->chunk('data', str_repeat("\x80", 100));
		$bytes = $this->container(TRIFFChunkType::Riff, 'WAVE', $this->chunk('fmt ', pack('vvVVvv', 1, 1, 8000, 8000, 1, 8)), 'JUNK' . pack('V', 1) . "\0d", 'ata' . chr(strlen($sound . $tags) + 1) . "\0\0\0\0" . $sound . $tags);
		$wave = TEXIFAudio::fromString($bytes);
		self::assertGreaterThan(0, $wave->clearPrivateData());
		self::assertStringNotContainsString('SECRET', $wave->toBinary());
		self::assertStringContainsString($sound, $wave->toBinary());
	}

	public function testAChunkWithNoPadByteIsGivenOneOnlyWhereItsReaderWouldTakeOne(): void
	{
		$none = 'data' . pack('V', 3) . 'abc';
		$list = $this->chunk('LIST', 'INFO' . $this->chunk('INAM', 'abc'));
		$bytes = $this->container(TRIFFChunkType::Riff, 'WAVE', $none, $list, $this->chunk('note', 'xy'), $this->chunk('bext', "\0z"), $this->chunk('junk', ''));
		$written = [];
		foreach ([[], ['LIST'], ['LIST', 'note'], ['LIST', 'note', 'bext'], ['LIST', 'note', 'bext', 'junk']] as $gone) {
			$riff = TRIFF::fromString($bytes);
			$pads = $riff->getChunks()[0]->getPad() === '' ? 1 : 0;
			foreach ($gone as $type) {
				$riff->removeChunk($type);
			}
			$again = TRIFF::fromString($riff->toBinary());
			$written[] = [$pads, $again->getChunks()[0]->getPad(), count($again->getChunks()), $again->toBinary() === $riff->toBinary()];
		}
		// Before the `bext` alone, whose first byte is a zero, a reader finds a chunk after the
		// pad as well.
		self::assertSame([[1, '', 5, true], [1, '', 4, true], [1, null, 3, true], [1, '', 2, true], [1, '', 1, true]], $written);

		// A list left in its source and one read are asked for the same byte.
		$riff = TRIFF::fromStreamLazy(TestIOHelper::dataResource($bytes), ['LIST']);
		self::assertSame($bytes, $riff->toBinary());
	}

	public function testAFurtherRiffChunkMayFollowAnOddContainerAtOnce(): void
	{
		$first = $this->container(TRIFFChunkType::Riff, 'AVI ', 'note' . pack('V', 3) . 'abc');
		$next = $this->container(TRIFFChunkType::Riff, 'AVIX', 'note' . pack('V', 1) . 'a');
		$last = $this->container(TRIFFChunkType::Riff, 'AVIX', $this->chunk('note', 'ab'));
		$bytes = $first . $next . $last;
		$read = [];
		foreach ([TRIFF::fromString($bytes), TRIFF::fromStreamLazy(TestIOHelper::dataResource($bytes), ['data'])] as $riff) {
			$read[] = [$riff->getSegmentForm(), $riff->getSegmentPlaces(), $riff->getTrailingLength(), $riff->toBinary() === $bytes];
		}
		self::assertSame(array_fill(0, 2, ['AVIX', [[0, strlen($next)], [strlen($next), strlen($last)]], 0, true]), $read);
	}

	public function testFurtherRiffChunksOfAMovieAreFoundAfterZerosAndCutShort(): void
	{
		$first = $this->container(TRIFFChunkType::Riff, 'AVI ', $this->chunk('note', 'ab'));
		$segment = $this->container(TRIFFChunkType::Riff, 'AVIX', $this->chunk('note', 'abcdefgh'));
		$other = $this->container(TRIFFChunkType::Riff, 'WAVE', $this->chunk('note', 'abcdefgh'));
		$whole = strlen($segment);
		$cases = [
			'cut short' => [substr($segment, 0, -5), [[0, $whole - 5]]],
			'after zeros' => [str_repeat("\0", 8) . $segment . str_repeat("\0", 3) . $segment, [[8, $whole], [8 + $whole + 3, $whole]]],
			'after more zeros than a writer pads with' => [str_repeat("\0", TRIFF::MaxSegmentPadding + 1) . $segment, []],
			'zeros and no more' => [str_repeat("\0", 40), []],
			'another form, whole' => [$other, [[0, $whole]]],
			'another form, cut short' => [substr($other, 0, -5), []],
			'another form, after zeros' => [str_repeat("\0", 8) . $other, []],
		];
		$found = [];
		foreach ($cases as $name => [$rest]) {
			$bytes = $first . $rest;
			$eager = TRIFF::fromString($bytes);
			$lazy = TRIFF::fromStreamLazy(TestIOHelper::dataResource($bytes), ['data']);
			$found[$name] = $eager->getSegmentPlaces();
			if ($lazy->getSegmentPlaces() !== $found[$name] || $lazy->getTrailingLength() !== $eager->getTrailingLength() || $eager->toBinary() !== $bytes || $lazy->toBinary() !== $bytes) {
				$found[$name] = 'the readers disagree, or write another file';
			}
		}
		self::assertSame(array_map(static fn (array $case): array => $case[1], $cases), $found);
		$riff = TRIFF::fromString($first . $segment);
		$riff->removeSegments();
		self::assertSame([], $riff->getSegmentPlaces());
	}

	//
	// ─── Sizes ───────────────────────────────────────────────────────────────
	//

	public function testAFurtherRiffChunkIsPaddedByItsOwnLengthWhereverItLies(): void
	{
		// The place it ends at was asked, and not its length: after an odd run of zeros the
		// first byte of the next was taken for the pad of an even one, and the end of a movie
		// that was cut off for an appended file.
		$movie = $this->container(TRIFFChunkType::Riff, 'AVI ', $this->chunk('LIST', 'movi' . $this->chunk('00dc', 'FRAME0..')));
		$segment = $this->container(TRIFFChunkType::Riff, 'AVIX', $this->chunk('LIST', 'movi' . $this->chunk('00dc', 'FRAME1..')));
		$odd = $this->container(TRIFFChunkType::Riff, 'AVIX', 'JUNK' . pack('V', 1) . "\0");
		$found = [];
		foreach ([[1, $segment, ''], [3, $segment, ''], [1, $odd, "\0"], [2, $odd, 'x']] as [$zeros, $first, $pad]) {
			$bytes = $movie . str_repeat("\0", $zeros) . $first . $pad . substr($segment, 0, -9);
			$riff = TRIFF::fromString($bytes);
			$found[] = [$riff->getSegmentPlaces() === [[$zeros, strlen($first . $pad)], [$zeros + strlen($first . $pad), strlen($segment) - 9]], $riff->getTrailingLength(), ...$this->readTwice($bytes)];
		}
		self::assertSame(array_fill(0, 4, [true, 0, 'LIST(00dc)', true, true, true]), $found);
	}

	public function testTheSizeTableIsReadBeforeWhatPadsItIsJudged(): void
	{
		// Of a table of an odd length the lazy reader asked for the pad before it knew the
		// sizes and where the container ends, and read the file as another than the eager one.
		$rest = $this->chunk('fmt ', pack('vvVVvv', 1, 1, 8000, 8000, 1, 8)) . $this->chunk('data', 'SOUND0..');
		$found = [];
		$bytes = '';
		foreach (['', "\0", 'x'] as $pad) {
			$table = fn (int $size): string => 'ds64' . pack('V', 29) . $this->ds64($size, 8) . 'x' . $pad;
			$bytes = 'RF64' . pack('V', 0xFFFFFFFF) . 'WAVE' . $table(4 + strlen($table(0) . $rest)) . $rest;
			$stream = fopen('php://memory', 'w+b');
			fwrite($stream, $bytes);
			foreach ([TRIFF::fromString($bytes), TRIFF::fromStreamLazy($stream, ['data'])] as $riff) {
				$found[] = [array_map(static fn ($chunk): string => $chunk->getType(), $riff->getChunks()), (string) $riff->getChunks()[0]->getPad(), $riff->toBinary() === $bytes];
			}
		}
		self::assertSame([
			...array_fill(0, 4, [['ds64', 'fmt ', 'data'], '', true]),
			...array_fill(0, 2, [['ds64', 'fmt ', 'data'], 'x', true]),
		], $found);
		// Cut off inside the header of the table, or in it, the file is read alike as well.
		foreach ([14, 18, 20, 30, 49] as $length) {
			self::assertSame([true, true, true], array_slice($this->readTwice(substr($bytes, 0, $length)), 1));
		}
	}

	public function testTheRowsOfASizeTableAreCountedAndNotKeyedByWhatTheFileSays(): void
	{
		// Each row was an entry of an array, counted by nothing: a table of six hundred
		// thousand was a fatal error, and one of ids chosen to share a bucket took a second.
		$table = [];
		for ($i = 0; $i < 300; $i++) {
			$table[pack('N', 0x41414141 + $i)] = $i;
		}
		$bytes = $this->rf64(TRIFFChunkType::Rf64, 'WAVE', $this->ds64(0, 4, 0, $table), $this->chunk('data', 'abcd'));
		$sizes = TReadingSizes::sizes($this->ds64(0, 4, 0, $table));
		self::assertSame([301, []], [count($sizes), array_filter(array_keys($sizes), 'is_string')], 'one entry for each id and for `data`, by number');
		self::assertSame([], array_intersect(array_keys($sizes), array_map(static fn (string $id): int => unpack('N', $id)[1], array_keys($table))), 'and by no number the file states');

		\Prado\IO\Image\TImageFile::setMaxParts(200);
		$refused = 0;
		try {
			foreach ([static fn () => TRIFF::fromString($bytes), static fn () => TRIFF::fromStreamLazy(TestIOHelper::dataResource($bytes), [])] as $read) {
				try {
					$read();
				} catch (TIOException) {
					$refused++;
				}
			}
		} finally {
			\Prado\IO\Image\TImageFile::setMaxParts(null);
		}
		self::assertSame(2, $refused);
		self::assertSame($bytes, TRIFF::fromString($bytes)->toBinary());
	}

	public function testTheFirstRowOfAnIdIsTheOneReadAndTheOneWritten(): void
	{
		$sentinel = TRIFFChunkType::Size64Sentinel;
		$ds64 = $this->ds64(0, 0, 0, ['axml' => 4]) . 'axml' . pack('P', 2);
		$ds64 = substr_replace($ds64, pack('V', 2), 24, 4);
		$bytes = $this->rf64(TRIFFChunkType::Rf64, 'WAVE', $ds64, $this->chunk('axml', 'abcd', false, $sentinel), $this->chunk('note', 'xy'));
		$riff = TRIFF::fromString($bytes);
		self::assertSame([['ds64', 'axml', 'note'], true], [array_map(static fn (TImageChunk $chunk): string => $chunk->getType(), $riff->getChunks()), $riff->toBinary() === $bytes]);
		$riff->getChunk('axml')->setData('abcdef');
		self::assertSame('abcdef', TRIFF::fromString($riff->toBinary())->getChunk('axml')->getData());
	}

	public function testASizeTableThatWasOnlyReadIsWrittenAsItWas(): void
	{
		// `data` states its own size and the table another, which nothing reads it by.
		$plain = $this->rf64(TRIFFChunkType::Rf64, 'WAVE', $this->ds64(0, 0, 7), $this->chunk('data', 'abcd'));
		self::assertSame([true, true], array_slice($this->readTwice($plain), 2));
		// A size with its top bit set is none, and the chunk ends with the file.
		$negative = $this->rf64(TRIFFChunkType::Rf64, 'WAVE', $this->ds64(0, -5), $this->chunk('data', 'abcd', false, TRIFFChunkType::Size64Sentinel));
		self::assertSame(['ds64,data', true, true, true], $this->readTwice($negative));
		// `data` cut off at its first byte, where the table states none either.
		$cut = 'RF64' . pack('V', 0xFFFFFFFF) . 'WAVE' . $this->chunk('ds64', $this->ds64(872, 0)) . 'data' . pack('V', 800);
		self::assertSame([true, true], array_slice($this->readTwice($cut), 2));
		// A table that is not the first chunk is no table, and is left as it is.
		$late = $this->container(TRIFFChunkType::Rf64, 'WAVE', $this->chunk('data', 'abcd'), $this->chunk('ds64', $this->ds64(1, 2)));
		self::assertSame(['data,ds64', true, true, true], $this->readTwice($late));

		// Once the chunk is given another payload, the table says what every chunk is.
		$riff = TRIFF::fromString($this->rf64(TRIFFChunkType::Rf64, 'WAVE', $this->ds64(0, 4), $this->chunk('data', 'abcd')));
		$riff->getChunk('data')->setData('abcdef');
		$round = TRIFF::fromString($riff->toBinary());
		self::assertSame(6, unpack('P', $round->getChunk('ds64')->getData(), 8)[1]);
	}

	public function testASizeFourBytesDoNotHoldIsRefusedBeforeAnythingIsWritten(): void
	{
		// Packed, it was the size less four gigabytes, under a file of all the bytes.
		$source = new \Prado\IO\Image\TSourceRange(TStream::fromResource(TestIOHelper::dataResource('x'), true), 0, 1);
		$refused = [];
		foreach ([TRIFF::MaxSize + 1, TRIFF::MaxSize - 8] as $size) {
			$riff = new TRIFF();
			$riff->setFormType('AVI ');
			$riff->addChunk(new TImageChunk('note', 2, 0, 'ab'));
			$riff->addChunk(TImageChunk::deferred('LIST', $size, 0, $source));
			$target = TestIOHelper::tempResource();
			try {
				$riff->streamTo($target);
			} catch (TIOException $e) {
				$refused[] = [str_contains($e->getMessage(), '4294967295'), TestIOHelper::contents($target)];
			}
		}
		self::assertSame([[true, ''], [true, '']], $refused, 'a chunk past it, and a container that only its chunks together take past it');
		self::assertSame("\xFF\xFF\xFF\xFF", TRIFF::packSize(TRIFF::MaxSize, false));
	}

	//
	// ─── A change of the signature ───────────────────────────────────────────
	//

	public function testAChangeOfTheByteOrderReachesEveryList(): void
	{
		$tags = $this->chunk('LIST', 'INFO' . $this->chunk('INAM', 'abc') . $this->chunk('ISFT', 'de') . $this->chunk('ICMT', 'f'));
		$bytes = $this->container(TRIFFChunkType::Riff, 'WAVE', $this->chunk('LIST', 'outr' . $tags . $this->chunk('note', 'xyz')), $tags, $this->chunk('LIST', 'none'));
		$riff = TRIFF::fromString($bytes);
		$riff->setSignature(TRIFFChunkType::Rifx);
		$turned = $riff->toBinary();
		$round = TRIFF::fromString($turned);
		$types = static fn (?TRIFFList $list): array => array_map(static fn (TImageChunk $chunk): string => $chunk->getType(), $list?->getChunks() ?? []);
		self::assertSame(
			[strlen($bytes), ['LIST', 'note'], ['INAM', 'ISFT', 'ICMT'], ['INAM', 'ISFT', 'ICMT']],
			[strlen($turned), $types($round->getList('outr')), $types($round->getList('outr')?->getList('INFO')), $types($round->getList('INFO'))],
		);
		$round->setSignature(TRIFFChunkType::Riff);
		self::assertSame($bytes, $round->toBinary(), 'and back');
	}

	public function testASignatureTheContentsCannotFollowIsRefusedAndNothingChanged(): void
	{
		$tags = $this->chunk('LIST', 'INFO' . $this->chunk('INAM', 'abc'));
		$deep = $tags;
		for ($i = 0; $i <= TRIFFList::MaxDepth; $i++) {
			$deep = $this->chunk('LIST', 'nest' . $deep);
		}
		$lazily = $this->container(TRIFFChunkType::Riff, 'WAVE', $tags, $this->chunk('LIST', 'movi' . $this->chunk('00dc', 'ab')));
		$movie = $this->container(TRIFFChunkType::Riff, 'AVI ', $tags) . $this->container(TRIFFChunkType::Riff, 'AVIX', $this->chunk('note', 'ab'));
		$cases = [
			[TRIFF::fromStreamLazy(TestIOHelper::dataResource($lazily), ['LIST:movi']), $lazily, TRIFFChunkType::Rifx],
			[TRIFF::fromString($nested = $this->container(TRIFFChunkType::Riff, 'WAVE', $tags, $deep)), $nested, TRIFFChunkType::Rifx],
			[TRIFF::fromString($movie), $movie, TRIFFChunkType::Rf64],
		];
		$left = [];
		foreach ($cases as [$riff, $bytes, $signature]) {
			try {
				$riff->setSignature($signature);
			} catch (TIOException) {
				$left[] = [$riff->getSignature(), $riff->toBinary() === $bytes];
			}
		}
		self::assertSame(array_fill(0, 3, [TRIFFChunkType::Riff, true]), $left);
		// What it is already is no change, whatever the container holds.
		$cases[2][0]->setSignature(TRIFFChunkType::Riff);
		self::assertSame($movie, $cases[2][0]->toBinary());
	}

	public function testAnOddChunkThatBecomesTheLastIsPaddedWhereOtherBytesFollow(): void
	{
		// With nothing after it, the first byte of what is no chunk would be read as its pad.
		$none = 'data' . pack('V', 3) . 'abc';
		$note = $this->chunk('note', 'xy');
		$plain = $this->container(TRIFFChunkType::Riff, 'WAVE', $none, $note);
		$found = [];
		foreach (['its own' => $this->container(TRIFFChunkType::Riff, 'WAVE', $none, $note, 'T'), 'after it' => $plain . 'TAIL', 'none' => $plain, 'of a list' => $this->container(TRIFFChunkType::Riff, 'WAVE', $this->chunk('LIST', 'INFO' . $none . $note . 'T'))] as $name => $bytes) {
			$riff = TRIFF::fromString($bytes);
			$same = $riff->toBinary() === $bytes;
			$holder = $riff->getList('INFO') ?? $riff;
			$holder->removeChunk('note');
			$round = TRIFF::fromString($riff->toBinary());
			$left = $round->getList('INFO') ?? $round;
			$found[$name] = [$same, count($left->getChunks()), $left->getChunks()[0]->getData(), $left->getChunks()[0]->getPad(), $round->getTrailingData() . ($left === $round ? '' : $left->getRemainder())];
		}
		self::assertSame(['its own' => [true, 1, 'abc', null, 'T'], 'after it' => [true, 1, 'abc', null, 'TAIL'], 'none' => [true, 1, 'abc', '', ''], 'of a list' => [true, 1, 'abc', null, 'T']], $found);

		// One that was read as the last had nothing, whatever follows: here a further RIFF
		// chunk, cut off inside its header.
		$cut = 'RIFF' . pack('V', 4 + strlen($none)) . 'WAVE' . $none . 'RIFF' . pack('V', 90);
		self::assertSame(['data', true, true, true], $this->readTwice($cut));
	}

	public function testPadBytesAreReportedAndMadeZeros(): void
	{
		$padded = static fn (string $id, string $payload, string $pad): string => $id . pack('V', strlen($payload)) . $payload . $pad;
		$tags = $this->chunk('LIST', 'INFO' . $padded('INAM', 'abc', 'S'));
		$label = $this->chunk('LIST', 'adtl' . $padded('labl', "\1\0\0\0abc", 'C') . $padded('note', "\2\0\0\0abc", 'R'));
		$wave = $this->container(TRIFFChunkType::Riff, 'WAVE', $this->chunk('fmt ', pack('vvVVvv', 1, 1, 8000, 8000, 1, 8)), $tags, $padded('data', 'abc', 'E'), $label);
		$avi = $this->container(TRIFFChunkType::Riff, 'AVI ', $tags, $padded('LIST', 'movi' . $padded('00dc', 'x', ''), 'C'), $this->chunk('JUNK', str_repeat("\0", 2)));
		$webp = $this->container(TRIFFChunkType::Riff, 'WEBP', $padded('VP8L', "\x2F\0\0\0\0", 'R'));
		$found = [];
		foreach ([[TEXIFAudio::class, $wave], [\Prado\IO\Image\TAVI::class, $avi], [\Prado\IO\Image\TWebP::class, $webp]] as [$class, $bytes]) {
			$file = $class::fromString($bytes);
			$same = $file->toBinary() === $bytes;
			$report = $file->getUnreadData()[TRIFF::PaddedName] ?? null;
			$file->clearPrivateData(\Prado\IO\Image\TPrivacyCategory::Location);
			$same = $same && $file->toBinary() === $bytes;
			$file->clearPrivateData(\Prado\IO\Image\TPrivacyCategory::UnknownBlock);
			$out = $file->toBinary();
			$found[] = [$same, $report, $out === strtr($bytes, ["abcS" => "abc\0", "abcE" => "abc\0", "abcC" => "abc\0", "abcR" => "abc\0", "xC" => "x\0", "\0R" => "\0\0"]), $class::fromString($out)->getUnreadData()];
		}
		$one = '1 byte where a chunk of an odd length is padded';
		self::assertSame([[true, '4 bytes where a chunk of an odd length is padded', true, []], [true, '2 bytes where a chunk of an odd length is padded', true, []], [true, $one, true, []]], $found);
	}
}

/** A container that hands out the size table it reads. */
class TReadingSizes extends TRIFF
{
	/**
	 * @param string $payload
	 * @return array<int|string, int>
	 */
	public static function sizes(string $payload): array
	{
		$count = 0;
		return self::readSize64Chunk($payload, $count, strlen($payload));
	}
}
