<?php

use Prado\IO\TStream;
use Prado\IO\Image\TImageChunk;
use Prado\IO\Image\TRIFF;
use Prado\IO\Image\TRIFFChunkType;
use Prado\IO\Image\TRIFFList;
use Prado\IO\Image\TRIFFTags;

/**
 * A RIFF `LIST` holds a list type and a nested chunk sequence, so the walk recurses.  The
 * invariants: an untouched container rewrites byte-for-byte, a list that has been looked
 * into still rewrites byte-for-byte, and an edit to a nested child reaches the rewrite.
 */
class TRIFFListTest extends PHPUnit\Framework\TestCase
{
	/** Builds one chunk: id, little-endian size, payload, and the even-length pad. */
	private function chunk(string $id, string $payload): string
	{
		return $id . pack('V', strlen($payload)) . $payload . ((strlen($payload) & 1) ? "\0" : '');
	}

	/** Builds a LIST chunk of a list type around already-built child chunks. */
	private function riffList(string $listType, string ...$children): string
	{
		return $this->chunk(TRIFFChunkType::RiffList, $listType . implode('', $children));
	}

	/** Builds a whole RIFF container of a form type around already-built chunks. */
	private function riff(string $formType, string ...$chunks): string
	{
		$body = $formType . implode('', $chunks);
		return TRIFFChunkType::Riff . pack('V', strlen($body)) . $body;
	}

	/** A WAVE with an INFO list (one odd-length child, to exercise the pad) beside a data chunk. */
	private function wave(): string
	{
		return $this->riff(
			'WAVE',
			$this->chunk('fmt ', str_repeat("\x01", 16)),
			$this->riffList('INFO', $this->chunk('IART', "Photographer\0"), $this->chunk('ICMT', "Shot at dusk\0")),
			$this->chunk('data', str_repeat("\x7f", 10)),
		);
	}

	public function testListChunkReadsAsAList(): void
	{
		$riff = TRIFF::fromString($this->wave());
		$list = $riff->getChunk(TRIFFChunkType::RiffList);
		self::assertInstanceOf(TRIFFList::class, $list);
		self::assertSame('INFO', $list->getListType());
		self::assertSame(0, $list->getDepth());
		self::assertCount(2, $list->getChunks());
		self::assertSame(['IART', 'ICMT'], array_map(fn ($c) => $c->getType(), $list->getChunks()));
		self::assertSame("Photographer\0", $list->getChunk('IART')?->getData());
		self::assertNull($list->getChunk('ICOP'));
	}

	public function testANonListChunkIsUnaffected(): void
	{
		$riff = TRIFF::fromString($this->wave());
		self::assertNotInstanceOf(TRIFFList::class, $riff->getChunk('fmt '));
		self::assertSame(str_repeat("\x01", 16), $riff->getChunk('fmt ')?->getData());
	}

	public function testUntouchedContainerRewritesByteForByte(): void
	{
		$bytes = $this->wave();
		self::assertSame($bytes, TRIFF::fromString($bytes)->toBinary());
	}

	public function testAListThatHasBeenReadStillRewritesByteForByte(): void
	{
		$bytes = $this->wave();
		$riff = TRIFF::fromString($bytes);
		// Materializing the children switches getData() to recomposing them; it must be exact.
		self::assertCount(2, $riff->getList('INFO')?->getChunks() ?? []);
		self::assertSame($bytes, $riff->toBinary());
	}

	public function testEditingANestedChildReachesTheRewrite(): void
	{
		$riff = TRIFF::fromString($this->wave());
		$riff->getList('INFO')?->getChunk('IART')?->setData("Someone Else\0");
		$rewritten = TRIFF::fromString($riff->toBinary());
		self::assertSame("Someone Else\0", $rewritten->getList('INFO')?->getChunk('IART')?->getData());
		self::assertSame("Shot at dusk\0", $rewritten->getList('INFO')?->getChunk('ICMT')?->getData());
		self::assertSame(str_repeat("\x7f", 10), $rewritten->getChunk('data')?->getData());
	}

	public function testOddLengthChildrenKeepTheirPadOnRewrite(): void
	{
		$bytes = $this->riff('WAVE', $this->riffList('INFO', $this->chunk('IART', 'odd'), $this->chunk('ICMT', 'even')));
		$riff = TRIFF::fromString($bytes);
		self::assertSame('odd', $riff->getList('INFO')?->getChunk('IART')?->getData());
		self::assertSame($bytes, $riff->toBinary());
	}

	public function testNestedListsRecurse(): void
	{
		$bytes = $this->riff(
			'AVI ',
			$this->riffList('hdrl', $this->chunk('avih', str_repeat("\x02", 8)), $this->riffList('strl', $this->chunk('strh', 'vids'))),
		);
		$riff = TRIFF::fromString($bytes);
		$hdrl = $riff->getList('hdrl');
		self::assertInstanceOf(TRIFFList::class, $hdrl);
		self::assertSame(0, $hdrl->getDepth());
		$strl = $hdrl->getList('strl');
		self::assertInstanceOf(TRIFFList::class, $strl);
		self::assertSame(1, $strl->getDepth());
		self::assertSame('vids', $strl->getChunk('strh')?->getData());
		self::assertNull($strl->getList('odml'));
		self::assertSame($bytes, $riff->toBinary());
	}

	public function testNestingStopsAtTheDepthCap(): void
	{
		$inner = $this->chunk('data', 'deep');
		for ($i = 0; $i <= TRIFFList::MaxDepth; $i++) {
			$inner = $this->riffList('lvl' . ($i % 10), $inner);
		}
		$list = TRIFF::fromString($this->riff('AVI ', $inner))->getChunk(TRIFFChunkType::RiffList);
		self::assertInstanceOf(TRIFFList::class, $list);
		for ($depth = 0; $depth < TRIFFList::MaxDepth - 1; $depth++) {
			$child = $list->getChunks()[0];
			self::assertInstanceOf(TRIFFList::class, $child, "depth {$depth} should still nest");
			$list = $child;
		}
		// The next LIST would sit at MaxDepth, so it is kept opaque rather than walked.
		$deepest = $list->getChunks()[0];
		self::assertNotInstanceOf(TRIFFList::class, $deepest);
		self::assertSame(TRIFFChunkType::RiffList, $deepest->getType());
	}

	public function testAListTooShortForAListTypeStaysAPlainChunk(): void
	{
		$bytes = $this->riff('WAVE', $this->chunk(TRIFFChunkType::RiffList, 'IN'));
		$chunk = TRIFF::fromString($bytes)->getChunk(TRIFFChunkType::RiffList);
		self::assertNotInstanceOf(TRIFFList::class, $chunk);
		self::assertSame($bytes, TRIFF::fromString($bytes)->toBinary());
	}

	public function testTrailingBytesInsideAListSurviveARewrite(): void
	{
		// Three bytes cannot be a chunk header, so the walker hands them back as a remainder.
		$bytes = $this->riff('WAVE', $this->chunk(TRIFFChunkType::RiffList, 'INFO' . $this->chunk('IART', 'me') . "\x01\x02\x03"));
		$riff = TRIFF::fromString($bytes);
		$list = $riff->getChunk(TRIFFChunkType::RiffList);
		self::assertInstanceOf(TRIFFList::class, $list);
		self::assertCount(1, $list->getChunks());
		self::assertSame($bytes, $riff->toBinary());
	}

	public function testGetListReturnsNullForAnAbsentListType(): void
	{
		$riff = TRIFF::fromString($this->wave());
		self::assertNull($riff->getList('hdrl'));
		self::assertNull(TRIFF::fromString($this->riff('WAVE', $this->chunk('data', 'x')))->getList('INFO'));
	}

	public function testChildMutators(): void
	{
		$list = TRIFF::fromString($this->wave())->getList('INFO');
		self::assertInstanceOf(TRIFFList::class, $list);

		$list->setChunk(new TImageChunk('IART', 3, 0, 'new'));    // replaces in place
		self::assertCount(2, $list->getChunks());
		self::assertSame('new', $list->getChunk('IART')?->getData());

		$list->setChunk(new TImageChunk('ICOP', 2, 0, 'cc'));     // appends an absent id
		self::assertCount(3, $list->getChunks());
		self::assertSame('ICOP', $list->getChunks()[2]->getType());

		$list->addChunk(new TImageChunk('ICOP', 2, 0, 'dd'));     // appends even when present
		self::assertCount(4, $list->getChunks());

		self::assertTrue($list->removeChunk('ICOP'));             // removes every match
		self::assertCount(2, $list->getChunks());
		self::assertFalse($list->removeChunk('ICOP'));

		$list->setChunks([new TImageChunk('IART', 2, 0, 'me')]);
		self::assertSame(['IART'], array_map(fn ($c) => $c->getType(), $list->getChunks()));
	}

	public function testListTypeIsWritable(): void
	{
		$riff = TRIFF::fromString($this->wave());
		$list = $riff->getList('INFO');
		self::assertInstanceOf(TRIFFList::class, $list);
		$list->setListType('exif');
		self::assertSame('exif', $list->getListType());
		self::assertNull($riff->getList('INFO'));
		self::assertSame('IART', TRIFF::fromString($riff->toBinary())->getList('exif')?->getChunks()[0]->getType());

		$list->setListType('ab');   // padded to four characters
		self::assertSame('ab  ', $list->getListType());
	}

	public function testSizeTracksTheRecomposedPayload(): void
	{
		$riff = TRIFF::fromString($this->wave());
		$list = $riff->getList('INFO');
		self::assertInstanceOf(TRIFFList::class, $list);
		$stored = $list->getSize();                  // reported from the parse, before materializing
		self::assertSame($stored, strlen($list->getData()));

		$list->removeChunk('ICMT');                  // materialized and edited: measured from the children
		self::assertSame(strlen($list->getData()), $list->getSize());
		self::assertLessThan($stored, $list->getSize());
	}

	public function testSetDataReplacesTheListWholesale(): void
	{
		$riff = TRIFF::fromString($this->wave());
		$list = $riff->getList('INFO');
		self::assertInstanceOf(TRIFFList::class, $list);
		self::assertCount(2, $list->getChunks());    // materialize first, so a stale parse would show

		$list->setData('exif' . $this->chunk('ever', '1.0'));
		self::assertSame('exif', $list->getListType());
		self::assertSame(['ever'], array_map(fn ($c) => $c->getType(), $list->getChunks()));
		self::assertSame('1.0', $list->getChunk('ever')?->getData());
	}

	public function testLazyParseReadsListsAndDefersByQualifiedType(): void
	{
		$bytes = $this->riff(
			'AVI ',
			$this->riffList('hdrl', $this->chunk('avih', str_repeat("\x03", 8))),
			$this->riffList('INFO', $this->chunk('ISFT', "Writer\0")),
			$this->riffList('movi', $this->chunk('00dc', str_repeat("\x04", 64))),
			$this->chunk('idx1', str_repeat("\x05", 16)),
		);
		$source = TStream::fromString($bytes);
		$riff = TRIFF::fromStreamLazy($source, [TRIFFChunkType::RiffList . ':movi']);

		$lists = array_values(array_filter($riff->getChunks(), fn ($c) => $c->getType() === TRIFFChunkType::RiffList));
		self::assertCount(3, $lists);
		self::assertInstanceOf(TRIFFList::class, $lists[0]);           // hdrl was read
		self::assertSame('hdrl', $lists[0]->getListType());
		self::assertInstanceOf(TRIFFList::class, $lists[1]);           // INFO was read
		self::assertSame("Writer\0", $lists[1]->getChunk('ISFT')?->getData());
		self::assertNotInstanceOf(TRIFFList::class, $lists[2]);        // movi stayed opaque
		self::assertNotNull($lists[2]->getDeferredRange());

		$target = TStream::fromString('');
		$riff->streamTo($target);
		$target->seek(0);
		self::assertSame($bytes, $target->getContents());
	}

	public function testLazyParseDefersEveryListByTheBareId(): void
	{
		$bytes = $this->riff('AVI ', $this->riffList('INFO', $this->chunk('ISFT', "Writer\0")), $this->chunk('idx1', 'xxxx'));
		$riff = TRIFF::fromStreamLazy(TStream::fromString($bytes), [TRIFFChunkType::RiffList]);
		$list = $riff->getChunk(TRIFFChunkType::RiffList);
		self::assertNotInstanceOf(TRIFFList::class, $list);
		self::assertNotNull($list?->getDeferredRange());
		self::assertNull($riff->getChunk('idx1')?->getDeferredRange());
	}

	public function testLazyParseLeavesAShortListOpaque(): void
	{
		$bytes = $this->riff('WAVE', $this->chunk(TRIFFChunkType::RiffList, 'IN'), $this->chunk('data', 'ok'));
		$riff = TRIFF::fromStreamLazy(TStream::fromString($bytes), []);
		self::assertNotInstanceOf(TRIFFList::class, $riff->getChunk(TRIFFChunkType::RiffList));
		self::assertSame('ok', $riff->getChunk('data')?->getData());
	}

	public function testTheCountAListSharesIsBoundToNoTypedProperty(): void
	{
		// Every list of a walk shares the count of its chunks by reference, and PHP checks
		// a value assigned through a reference against every typed property the reference
		// is bound to.  With a type on the property, each chunk counted cost a check for
		// every list the walk had found: the square of the lists a file holds, and 28,000
		// lists in a header held the reading of an AVI for a quarter of a second.
		foreach (['_partCount', '_partBytes'] as $name) {
			self::assertFalse((new \ReflectionProperty(TRIFFList::class, $name))->hasType(), $name);
		}
		// The count is shared all the same: what a list holds is counted in the walk that found it.
		$count = 5;
		$bytes = 64;
		$list = new TRIFFList(TRIFFChunkType::RiffList, 28, 0, 'INFO' . $this->chunk('INAM', 'name') . $this->chunk('IART', 'who.'));
		$list->sharePartCount($count, $bytes);
		self::assertCount(2, $list->getChunks());
		self::assertSame([7, 64], [$count, $bytes]);
		// A list that is a walk of its own counts from nothing, by the length of what it holds.
		$alone = new TRIFFList(TRIFFChunkType::RiffList, 28, 0, 'INFO' . $this->chunk('INAM', 'name') . $this->chunk('IART', 'who.'));
		self::assertCount(2, $alone->getChunks());
	}

	public function testTheListsOfACopyCountTheirPartsApart(): void
	{
		// The lists of a container share one count, by reference, and a copy of an object
		// shares its references: what was read out of the copy was counted against the
		// container it was made of, until that refused a list it had room for.
		$count = static fn (TRIFFList $list): int => (new \ReflectionProperty(TRIFFList::class, '_partCount'))->getValue($list);
		$riff = TRIFF::fromString($this->riff('WAVE', $this->riffList('INFO', $this->chunk('INAM', 'name')), $this->riffList('exif', $this->riffList('more', $this->chunk('ever', '0230')), $this->riffList('last', $this->chunk('etim', '12:00')))));
		$riff->getList('exif')->getChunks();
		self::assertSame([4, 4], [$count($riff->getList('INFO')), $count($riff->getList('exif'))]);
		$copy = clone $riff;
		$copy->getList('INFO')->getChunks();
		$copy->getList('exif')->getList('more')->getChunks();
		self::assertSame([6, 6, 6], [$count($copy->getList('INFO')), $count($copy->getList('exif')), $count($copy->getList('exif')->getList('last'))]);
		self::assertSame([4, 4], [$count($riff->getList('INFO')), $count($riff->getList('exif')->getList('last'))]);
		self::assertSame($riff->toBinary(), $copy->toBinary());

		// A list put in front by the caller has counted only its own, and the count goes on
		// from the greatest of them.
		$led = clone $riff;
		$led->setChunks([new TRIFFList(TRIFFChunkType::RiffList, 28, 0, 'INFO' . $this->chunk('INAM', 'name')), ...$led->getChunks()]);
		self::assertSame([4, 4], array_map(static fn (TRIFFList $list): int => $count($list), array_slice((clone $led)->getChunks(), 0, 2)));

		// So with a copy of a list alone, whose children are its own.
		$list = clone $riff->getList('exif');
		$list->getList('last')->getChunk('etim')->setData('00:00');
		self::assertSame([5, 4], [$count($list), $count($riff->getList('exif'))]);
		self::assertSame('12:00', $riff->getList('exif')->getList('last')->getChunk('etim')->getData());
	}

	public function testAListLetsGoOfItsPayloadOnceItsChildrenAreRead(): void
	{
		// Held beside its children, every list read was held twice: a file whose header
		// lists were large stood at six times its length.  Once read into its children the
		// payload is composed from them, and only as it is asked for.
		$riff = TRIFF::fromString($this->wave());
		$list = $riff->getList('INFO');
		self::assertFalse($list->getIsMaterialized());
		$whole = $list->getData();
		self::assertSame([$whole], $list->toParts(), 'one part, the payload as read');
		$list->getChunks();
		self::assertTrue($list->getIsMaterialized());
		self::assertSame($whole, $list->getData());
		self::assertSame($whole, implode('', $list->toParts()));
		self::assertSame(strlen($whole), $list->getHeldSize());
		self::assertSame(strlen($whole), $list->getSize());
		self::assertSame($this->wave(), $riff->toBinary());

		// A list in a list is a part of its own, and gathered with it.
		$nested = $this->riff('AVI ', $this->riffList('hdrl', $this->chunk('avih', str_repeat("\0", 56)), $this->riffList('strl', $this->chunk('strh', 'odd'))));
		$riff = TRIFF::fromString($nested);
		$header = $riff->getList('hdrl');
		$header->getList('strl')->getChunks();
		self::assertSame($nested, $riff->toBinary());
		self::assertSame(strlen($nested) - 20, $header->getHeldSize());
	}

	public function testTheBytesAListEndsWithCanBeReadAndSet(): void
	{
		$inner = 'INFO' . 'INAM' . pack('V', 4) . 'name' . "\x01\x02\x03";
		$bytes = 'RIFF' . pack('V', 4 + 8 + strlen($inner) + 1) . 'WAVE' . 'LIST' . pack('V', strlen($inner)) . $inner . "\0";
		$riff = TRIFF::fromString($bytes);
		$list = $riff->getList('INFO');
		self::assertSame("\x01\x02\x03", $list->getRemainder());
		$list->setRemainder("\0\0\0");
		self::assertSame("\0\0\0", $list->getRemainder());
		self::assertSame(strlen($bytes), strlen($riff->toBinary()));
		self::assertStringNotContainsString("\x01\x02\x03", $riff->toBinary());
	}

	public function testTheFormOfTheDimensionsIsMatchedInOneReading(): void
	{
		// Digits could be shared out between the numbers of the form in as many ways as there
		// are of them, and each was tried on text that is none: a thousand tags of 63 bytes
		// held a report for seconds.  Matched in one reading, no match gives anything back.
		$held = static fn (string $text): ?int => TRIFFTags::heldLength('INFO', new TImageChunk('IDIM', strlen($text), 0, $text));
		$kept = ['8.5 in h, 11 in w', '10.5x8 in', "8.5 x 11 in.\0", '8 1/2" x 11"', '210mm x 297mm', '8,10', '8,10.5', '8,5,3.5 cm', '8.5,11.5', ' 12 , 9 ', str_repeat('1', 63), '9 by 12 inches high'];
		$none = [str_repeat('1', 62) . '!', str_repeat('1,', 31) . '!', str_repeat('1 ', 31) . '!', str_repeat('1.5', 20) . 'a', 'eight', '', '8 inchworms', str_repeat('1', 65), ' .5'];
		$limits = [ini_set('pcre.jit', '0'), ini_set('pcre.backtrack_limit', '300')];
		try {
			$found = [array_filter($kept, static fn (string $text): bool => $held($text) !== null || preg_last_error() !== PREG_NO_ERROR), array_filter($none, static fn (string $text): bool => $held($text) !== 0 || preg_last_error() !== PREG_NO_ERROR)];
		} finally {
			ini_set('pcre.jit', (string) $limits[0]);
			ini_set('pcre.backtrack_limit', (string) $limits[1]);
		}
		self::assertSame([[], []], $found);
	}
}
