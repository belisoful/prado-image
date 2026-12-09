<?php

use Prado\Exceptions\TInvalidDataTypeException;
use Prado\Exceptions\TIOException;
use Prado\IO\Image\Meta\TIPTC;
use Prado\IO\Image\Meta\TXMP;
use Prado\IO\Image\TAVI;
use Prado\IO\Image\TImageChunk;
use Prado\IO\Image\TImageFile;
use Prado\IO\Image\TPrivacyCategory;
use Prado\IO\Image\TRIFFChunkType;
use Prado\IO\Image\TRIFFList;
use Prado\IO\TStream;

/**
 * An AVI is read and written for the carriers the format defines — the `LIST INFO` tags,
 * the `_PMX` XMP packet, and the `IDIT` timestamp — while the `LIST movi` media never
 * moves, because `idx1` and any OpenDML index address it.
 */
class TAVITest extends PHPUnit\Framework\TestCase
{
	private function chunk(string $id, string $payload): string
	{
		return $id . pack('V', strlen($payload)) . $payload . ((strlen($payload) & 1) ? "\0" : '');
	}

	private function riffList(string $listType, string ...$children): string
	{
		return $this->chunk(TRIFFChunkType::RiffList, $listType . implode('', $children));
	}

	private function riff(string $formType, string ...$chunks): string
	{
		$body = $formType . implode('', $chunks);
		return TRIFFChunkType::Riff . pack('V', strlen($body)) . $body;
	}

	/** A `MainAVIHeader`: 14 DWORDs, with the frame size in the ninth and tenth. */
	private function avih(int $width = 320, int $height = 240, int $frames = 12, int $rate = 40000): string
	{
		return pack('VVVVVVVVVVVVVV', $rate, 0, 0, 0x10, $frames, 0, 1, 0, $width, $height, 0, 0, 0, 0);
	}

	private function infoList(string ...$pairs): string
	{
		$children = '';
		foreach (array_chunk($pairs, 2) as [$id, $value]) {
			$children .= $this->chunk($id, $value . "\0");
		}
		return $this->chunk(TRIFFChunkType::RiffList, TRIFFChunkType::InfoList . $children);
	}

	/** An AVI whose leading chunks are headers, then the media, then the index. */
	private function avi(string ...$extra): string
	{
		return $this->riff(
			TAVI::FormType,
			$this->riffList(TRIFFChunkType::HeaderList, $this->chunk(TRIFFChunkType::AviHeader, $this->avih())),
			...[
				...$extra,
				$this->riffList(TRIFFChunkType::MovieList, $this->chunk('00dc', str_repeat("\x11", 64))),
				$this->chunk(TRIFFChunkType::Index, '00dc' . str_repeat("\x22", 12)),
			],
		);
	}

	/**
	 * An AVI whose `idx1` is correct and `movi`-relative, as a real writer's is — the shape
	 * that lets the chunks be rearranged instead of fitted into padding.  The single media
	 * chunk's header sits four bytes into the list's payload, right after the `movi` id.
	 * @param string[] $extra
	 */
	private function indexedAvi(string ...$extra): string
	{
		return $this->riff(
			TAVI::FormType,
			$this->riffList(TRIFFChunkType::HeaderList, $this->chunk(TRIFFChunkType::AviHeader, $this->avih())),
			...[
				...$extra,
				$this->riffList(TRIFFChunkType::MovieList, $this->chunk('00dc', str_repeat("\x11", 64))),
				$this->chunk(TRIFFChunkType::Index, '00dc' . pack('V', 0x10) . pack('V', 4) . pack('V', 64)),
			],
		);
	}

	/** Checks that every index entry still names the chunk it points at. */
	private function indexIsValid(string $bytes): bool
	{
		$index = TAVI::fromString($bytes)->getRIFF()->getChunk(TRIFFChunkType::Index)?->getData() ?? '';
		$movi = (int) strpos($bytes, TRIFFChunkType::MovieList);
		for ($i = 0; $i + 16 <= strlen($index); $i += 16) {
			if (substr($bytes, $movi + (int) unpack('V', substr($index, $i + 8, 4))[1], 4) !== substr($index, $i, 4)) {
				return false;
			}
		}
		return true;
	}

	/** The byte offset the media list sits at, which no metadata write may change. */
	private function moviOffset(string $bytes): int
	{
		return (int) strpos($bytes, TRIFFChunkType::MovieList);
	}

	//
	// ─── Detection and headers ───────────────────────────────────────────────
	//

	public function testDetection(): void
	{
		self::assertTrue(TAVI::isAVI($this->avi()));
		self::assertFalse(TAVI::isAVI('RIFF' . pack('V', 4) . 'WEBP'));
		self::assertFalse(TAVI::isAVI('RIFF'));
		self::assertInstanceOf(TAVI::class, TImageFile::fromString($this->avi()));
		self::assertSame('AVI', TAVI::fromString($this->avi())->getFormat());
	}

	public function testMainHeaderIsRead(): void
	{
		$avi = TAVI::fromString($this->avi());
		self::assertSame(320, $avi->getWidth());
		self::assertSame(240, $avi->getHeight());
		self::assertSame(12, $avi->getTotalFrames());
		self::assertSame(40000, $avi->getMicroSecPerFrame());
	}

	public function testAMissingOrShortMainHeaderLeavesTheFactsUnknown(): void
	{
		$noHdrl = TAVI::fromString($this->riff(TAVI::FormType, $this->chunk('JUNK', 'xxxx')));
		self::assertNull($noHdrl->getWidth());
		self::assertNull($noHdrl->getTotalFrames());

		$shortAvih = TAVI::fromString($this->riff(
			TAVI::FormType,
			$this->riffList(TRIFFChunkType::HeaderList, $this->chunk(TRIFFChunkType::AviHeader, str_repeat("\0", 12))),
		));
		self::assertNull($shortAvih->getWidth());
		self::assertNull($shortAvih->getMicroSecPerFrame());
	}

	public function testNonAviRiffIsRefused(): void
	{
		$this->expectException(TIOException::class);
		TAVI::fromString('RIFF' . pack('V', 4) . 'WAVE');
	}

	public function testUntouchedAviRewritesByteForByte(): void
	{
		$bytes = $this->avi($this->infoList('INAM', 'A Clip'), $this->chunk(TRIFFChunkType::XmpRiff, '<x:xmpmeta/>'));
		self::assertSame($bytes, TAVI::fromString($bytes)->toBinary());
	}

	public function testAFreshContainerStartsAnEmptyAviForm(): void
	{
		$avi = new TAVI();
		self::assertSame(TAVI::FormType, $avi->getRIFF()->getFormType());
		$avi->setInfoValue(TAVI::InfoName, 'Fresh');
		self::assertSame('Fresh', TAVI::fromString($avi->toBinary())->getInfoValue(TAVI::InfoName));
	}

	//
	// ─── The INFO list ───────────────────────────────────────────────────────
	//

	public function testInfoTagsAreRead(): void
	{
		$avi = TAVI::fromString($this->avi($this->infoList('INAM', 'A Clip', 'IART', 'A Director')));
		self::assertSame(['INAM' => 'A Clip', 'IART' => 'A Director'], $avi->getInfo());
		self::assertSame('A Clip', $avi->getInfoValue(TAVI::InfoName));
		self::assertNull($avi->getInfoValue(TAVI::InfoComment));
		self::assertSame([], TAVI::fromString($this->avi())->getInfo());
	}

	public function testInfoTagsAreWritten(): void
	{
		$avi = TAVI::fromString($this->avi());
		$avi->setInfoValue(TAVI::InfoName, 'Written');
		$avi->setInfoValue(TAVI::InfoArtist, 'Someone');
		$round = TAVI::fromString($avi->toBinary());
		self::assertSame(['INAM' => 'Written', 'IART' => 'Someone'], $round->getInfo());

		$round->setInfoValue(TAVI::InfoArtist, null);
		self::assertSame(['INAM' => 'Written'], TAVI::fromString($round->toBinary())->getInfo());
	}

	public function testOddLengthInfoValuesArePadded(): void
	{
		$avi = TAVI::fromString($this->avi());
		$avi->setInfo(['ICMT' => 'odd', 'INAM' => 'even']);      // 'odd' + NUL is even, 'even' + NUL is odd
		self::assertSame(['ICMT' => 'odd', 'INAM' => 'even'], TAVI::fromString($avi->toBinary())->getInfo());
	}

	public function testAnEmptyInfoArrayDropsTheList(): void
	{
		$avi = TAVI::fromString($this->avi($this->infoList('INAM', 'Gone')));
		$avi->setInfo([]);
		$round = TAVI::fromString($avi->toBinary());
		self::assertSame([], $round->getInfo());
		self::assertNull($round->getRIFF()->getList(TRIFFChunkType::InfoList));
	}

	//
	// ─── XMP and the digitization time ───────────────────────────────────────
	//

	public function testXmpRoundTrips(): void
	{
		$avi = TAVI::fromString($this->avi());
		self::assertNull($avi->getXMP());
		self::assertNull($avi->getXmpText());
		self::assertFalse($avi->hasXMP());

		$xmp = TXMP::blank();
		$xmp->setProperty(TXMP::NS_DC, 'title', 'An AVI');
		$avi->setXMP($xmp);

		$round = TAVI::fromString($avi->toBinary());
		self::assertTrue($round->hasXMP());
		self::assertSame(['An AVI'], $round->getXMP()?->getProperty(TXMP::NS_DC, 'title'), 'dc:title is a LangAlt, per TXMPSchemas');
		self::assertNotNull($round->getRIFF()->getChunk(TRIFFChunkType::XmpRiff));

		$round->setXMP(null);
		self::assertNull(TAVI::fromString($round->toBinary())->getXmpText());
	}

	public function testUnparsableXmpReadsAsAbsent(): void
	{
		$avi = TAVI::fromString($this->avi($this->chunk(TRIFFChunkType::XmpRiff, 'not xmp at all')));
		self::assertSame('not xmp at all', $avi->getXmpText());
		self::assertNull($avi->getXMP());
	}

	public function testDigitizationTimeRoundTrips(): void
	{
		$avi = TAVI::fromString($this->avi());
		self::assertNull($avi->getDigitizationTime());
		$avi->setDigitizationTime('Mon Sep 21 10:00:00 2026');
		self::assertSame('Mon Sep 21 10:00:00 2026', TAVI::fromString($avi->toBinary())->getDigitizationTime());

		$avi->setDigitizationTime(null);
		self::assertNull(TAVI::fromString($avi->toBinary())->getDigitizationTime());
	}

	//
	// ─── Carriers AVI does not have ──────────────────────────────────────────
	//

	public function testIptcIsRefusedRatherThanDropped(): void
	{
		$avi = TAVI::fromString($this->avi());
		self::assertNull($avi->getIPTC());
		self::assertFalse($avi->hasIPTC());
		$avi->setIPTC(null);    // clearing is always fine
		$this->expectException(TIOException::class);
		$avi->setIPTC(new TIPTC());
	}

	public function testIccProfileIsRefusedRatherThanDropped(): void
	{
		$avi = TAVI::fromString($this->avi());
		self::assertNull($avi->getICCProfile());
		self::assertFalse($avi->hasICCProfile());
		$avi->setICCProfile(null);
		$this->expectException(TIOException::class);
		$avi->setICCProfile('a profile');
	}

	public function testExifIsRefusedRatherThanDropped(): void
	{
		$avi = TAVI::fromString($this->avi());
		self::assertNull($avi->getEXIF());
		$this->expectException(TIOException::class);
		$avi->setEXIF(new \Prado\IO\Image\Meta\TEXIF());
	}

	//
	// ─── Placement: the media list never moves ───────────────────────────────
	//

	public function testANewMetadataChunkIsAppendedPastTheMedia(): void
	{
		$bytes = $this->avi();
		$avi = TAVI::fromString($bytes);
		$avi->setXmpText('<x:xmpmeta>a packet</x:xmpmeta>');
		$out = $avi->toBinary();
		self::assertSame($this->moviOffset($bytes), $this->moviOffset($out));
		self::assertSame(TRIFFChunkType::XmpRiff, $avi->getRIFF()->getChunks()[count($avi->getRIFF()->getChunks()) - 1]->getType());
	}

	public function testAChunkBeforeTheMediaIsRewrittenInPlaceAtTheSameLength(): void
	{
		$bytes = $this->avi($this->chunk(TRIFFChunkType::XmpRiff, '12345678'));
		$avi = TAVI::fromString($bytes);
		$avi->setXmpText('abcdefgh');   // same length, so nothing shifts and no JUNK is needed
		$out = $avi->toBinary();
		self::assertSame($this->moviOffset($bytes), $this->moviOffset($out));
		self::assertSame(strlen($bytes), strlen($out));
		self::assertStringNotContainsString(TRIFFChunkType::Junk, $out);
		self::assertSame('abcdefgh', TAVI::fromString($out)->getXmpText());
	}

	public function testASmallerChunkBeforeTheMediaKeepsItsSlot(): void
	{
		// 24 bytes of payload gives a 32-byte slot; 8 bytes of payload needs 16, leaving 16 —
		// room for a JUNK chunk of 8 payload bytes.
		$bytes = $this->avi($this->chunk(TRIFFChunkType::XmpRiff, str_repeat('x', 24)));
		$avi = TAVI::fromString($bytes);
		$avi->setXmpText(str_repeat('y', 8));
		$out = $avi->toBinary();

		self::assertSame($this->moviOffset($bytes), $this->moviOffset($out), 'the media does not move');
		self::assertSame(strlen($bytes), strlen($out), 'and the file is the same length');
		$chunks = $avi->getRIFF()->getChunks();
		self::assertSame(TRIFFChunkType::XmpRiff, $chunks[1]->getType(), 'the chunk stays where it was');
		self::assertSame(TRIFFChunkType::Junk, $chunks[2]->getType(), 'and the remainder is padding');
		self::assertSame(8, $chunks[2]->getSize());
		self::assertSame(str_repeat('y', 8), TAVI::fromString($out)->getXmpText());
	}

	public function testAChunkExactlyEightBytesSmallerStillKeepsItsSlot(): void
	{
		// The boundary: freeing exactly eight bytes leaves room for an empty JUNK chunk.
		$bytes = $this->avi($this->chunk(TRIFFChunkType::XmpRiff, str_repeat('x', 16)));
		$avi = TAVI::fromString($bytes);
		$avi->setXmpText(str_repeat('y', 8));
		$out = $avi->toBinary();

		self::assertSame($this->moviOffset($bytes), $this->moviOffset($out));
		self::assertSame(strlen($bytes), strlen($out));
		$chunks = $avi->getRIFF()->getChunks();
		self::assertSame(TRIFFChunkType::Junk, $chunks[2]->getType());
		self::assertSame(0, $chunks[2]->getSize(), 'an empty JUNK chunk is exactly eight bytes');
	}

	public function testAChunkTooLittleSmallerCannotKeepItsSlot(): void
	{
		// Freeing only two bytes leaves nowhere to put a padding chunk, so it has to move.
		$bytes = $this->avi($this->chunk(TRIFFChunkType::XmpRiff, str_repeat('x', 16)));
		$avi = TAVI::fromString($bytes);
		$avi->setXmpText(str_repeat('y', 14));
		$out = $avi->toBinary();

		self::assertSame($this->moviOffset($bytes), $this->moviOffset($out), 'the media still does not move');
		$chunks = $avi->getRIFF()->getChunks();
		self::assertSame(TRIFFChunkType::Junk, $chunks[1]->getType(), 'the old slot is vacated');
		self::assertSame(TRIFFChunkType::XmpRiff, $chunks[count($chunks) - 1]->getType(), 'and the chunk went to the end');
		self::assertSame(str_repeat('y', 14), TAVI::fromString($out)->getXmpText());
	}

	public function testAResizedChunkBeforeTheMediaBecomesJunkAndMovesToTheEnd(): void
	{
		$bytes = $this->avi($this->chunk(TRIFFChunkType::XmpRiff, '12345678'));
		$avi = TAVI::fromString($bytes);
		$avi->setXmpText('a much longer packet than before');
		$out = $avi->toBinary();

		self::assertSame($this->moviOffset($bytes), $this->moviOffset($out), 'the media list must not move');
		$chunks = $avi->getRIFF()->getChunks();
		self::assertSame(TRIFFChunkType::Junk, $chunks[1]->getType());
		self::assertSame(8, $chunks[1]->getSize(), 'the JUNK fills exactly the old slot');
		self::assertSame(TRIFFChunkType::XmpRiff, $chunks[count($chunks) - 1]->getType());
		self::assertSame('a much longer packet than before', TAVI::fromString($out)->getXmpText());
	}

	public function testRemovingAChunkBeforeTheMediaLeavesJunkBehind(): void
	{
		$bytes = $this->avi($this->chunk(TRIFFChunkType::XmpRiff, '12345678'));
		$avi = TAVI::fromString($bytes);
		$avi->setXmpText(null);
		$out = $avi->toBinary();
		self::assertSame($this->moviOffset($bytes), $this->moviOffset($out));
		self::assertNull(TAVI::fromString($out)->getXmpText());
		self::assertSame(TRIFFChunkType::Junk, $avi->getRIFF()->getChunks()[1]->getType());
	}

	public function testAChunkAfterTheMediaIsRewrittenWhereItIs(): void
	{
		$bytes = $this->riff(
			TAVI::FormType,
			$this->riffList(TRIFFChunkType::HeaderList, $this->chunk(TRIFFChunkType::AviHeader, $this->avih())),
			$this->riffList(TRIFFChunkType::MovieList, $this->chunk('00dc', str_repeat("\x11", 32))),
			$this->chunk(TRIFFChunkType::XmpRiff, 'short'),
		);
		$avi = TAVI::fromString($bytes);
		$avi->setXmpText('a considerably longer packet');
		$chunks = $avi->getRIFF()->getChunks();
		self::assertCount(3, $chunks, 'nothing is appended and no JUNK is added');
		self::assertSame(TRIFFChunkType::XmpRiff, $chunks[2]->getType());
		self::assertSame($this->moviOffset($bytes), $this->moviOffset($avi->toBinary()));

		$avi->setXmpText(null);
		self::assertCount(2, $avi->getRIFF()->getChunks(), 'and it is simply removed');
	}

	public function testWithoutMediaEveryChunkIsFreeToMove(): void
	{
		$bytes = $this->riff(TAVI::FormType, $this->chunk(TRIFFChunkType::XmpRiff, 'short'));
		$avi = TAVI::fromString($bytes);
		$avi->setXmpText('a considerably longer packet');
		self::assertCount(1, $avi->getRIFF()->getChunks());
		self::assertSame('a considerably longer packet', TAVI::fromString($avi->toBinary())->getXmpText());
	}

	public function testTheInfoListFollowsTheSamePlacementRule(): void
	{
		$bytes = $this->avi($this->infoList('INAM', 'A Clip'));
		$avi = TAVI::fromString($bytes);
		$avi->setInfoValue(TAVI::InfoComment, 'A much longer comment than the list held');
		$out = $avi->toBinary();
		self::assertSame($this->moviOffset($bytes), $this->moviOffset($out));
		self::assertSame(
			['INAM' => 'A Clip', 'ICMT' => 'A much longer comment than the list held'],
			TAVI::fromString($out)->getInfo(),
		);
		self::assertInstanceOf(TRIFFList::class, $avi->getRIFF()->getChunks()[count($avi->getRIFF()->getChunks()) - 1]);
	}

	public function testAGrownChunkIsWrittenIntoTheFilesOtherPadding(): void
	{
		// Padding the file already carries is space it has set aside, so filling it moves
		// nothing.  This file cannot be rearranged, so that is the only way to avoid growing.
		$bytes = $this->avi(
			$this->chunk(TRIFFChunkType::XmpRiff, 'short'),
			$this->chunk(TRIFFChunkType::Junk, str_repeat("\0", 200)),
		);
		$avi = TAVI::fromString($bytes);
		self::assertFalse($avi->getCanRearrange());

		$avi->setXmpText(str_repeat('a much longer packet ', 6));
		$out = $avi->toBinary();

		self::assertSame(strlen($bytes), strlen($out), 'the padding paid for it');
		self::assertSame($this->moviOffset($bytes), $this->moviOffset($out));
		self::assertSame(str_repeat('a much longer packet ', 6), TAVI::fromString($out)->getXmpText());
	}

	public function testAdjacentPaddingIsMergedSoItCanBeUsedTogether(): void
	{
		// The vacated slot is 14 bytes and the padding beside it 56; neither can take a
		// 60-byte chunk, but the 70 bytes they make together can.
		$bytes = $this->avi(
			$this->chunk(TRIFFChunkType::XmpRiff, 'short'),
			$this->chunk(TRIFFChunkType::Junk, str_repeat("\0", 48)),
		);
		$avi = TAVI::fromString($bytes);
		$avi->setXmpText(str_repeat('x', 52));
		$out = $avi->toBinary();

		self::assertSame(strlen($bytes), strlen($out));
		self::assertSame(str_repeat('x', 52), TAVI::fromString($out)->getXmpText());
		self::assertSame($this->moviOffset($bytes), $this->moviOffset($out));
	}

	public function testANewChunkAlsoLooksForPaddingFirst(): void
	{
		$bytes = $this->avi($this->chunk(TRIFFChunkType::Junk, str_repeat("\0", 200)));
		$avi = TAVI::fromString($bytes);
		$avi->setXmpText('<x:xmpmeta/>');
		$out = $avi->toBinary();

		self::assertSame(strlen($bytes), strlen($out), 'it went into the padding, not onto the end');
		self::assertSame('<x:xmpmeta/>', TAVI::fromString($out)->getXmpText());
		self::assertSame(TRIFFChunkType::XmpRiff, $avi->getRIFF()->getChunks()[1]->getType(), 'where the padding was');
	}

	public function testPaddingTooSmallStillSendsTheChunkToTheEnd(): void
	{
		$bytes = $this->avi(
			$this->chunk(TRIFFChunkType::XmpRiff, 'short'),
			$this->chunk(TRIFFChunkType::Junk, str_repeat("\0", 8)),
		);
		$avi = TAVI::fromString($bytes);
		$avi->setXmpText(str_repeat('y', 200));
		$out = $avi->toBinary();

		self::assertGreaterThan(strlen($bytes), strlen($out));
		self::assertSame($this->moviOffset($bytes), $this->moviOffset($out), 'the media still never moves');
		self::assertSame(TRIFFChunkType::XmpRiff, $avi->getRIFF()->getChunks()[count($avi->getRIFF()->getChunks()) - 1]->getType());
	}

	//
	// ─── Rearranging, when the file can be shown to tolerate it ──────────────
	//

	public function testAFileWithARelativeIndexMayBeRearranged(): void
	{
		$bytes = $this->indexedAvi($this->infoList('INAM', 'A Clip'));
		$avi = TAVI::fromString($bytes);
		self::assertTrue($avi->getCanRearrange());
		self::assertTrue($this->indexIsValid($bytes), 'the fixture itself is sound');

		$avi->setInfoValue(TAVI::InfoComment, str_repeat('A long comment. ', 8));
		$out = $avi->toBinary();

		self::assertGreaterThan(strlen($bytes), strlen($out), 'the file grows by what was added');
		self::assertStringNotContainsString(TRIFFChunkType::Junk, $out, 'and no padding is left behind');
		self::assertTrue($this->indexIsValid($out), 'the index still names what it points at');
		self::assertSame(str_repeat('A long comment. ', 8), TAVI::fromString($out)->getInfoValue(TAVI::InfoComment));
		self::assertSame('A Clip', TAVI::fromString($out)->getInfoValue(TAVI::InfoName));
	}

	public function testRearrangingShrinksAndRemovesWithoutPadding(): void
	{
		$bytes = $this->indexedAvi($this->infoList('INAM', str_repeat('A long title ', 4)));
		$avi = TAVI::fromString($bytes);

		$avi->setInfoValue(TAVI::InfoName, 'Short');
		$out = $avi->toBinary();
		self::assertLessThan(strlen($bytes), strlen($out), 'the file shrinks');
		self::assertStringNotContainsString(TRIFFChunkType::Junk, $out);
		self::assertTrue($this->indexIsValid($out));

		$dropped = TAVI::fromString($out);
		$dropped->setInfo([]);
		$gone = $dropped->toBinary();
		self::assertNull(TAVI::fromString($gone)->getInfoValue(TAVI::InfoName));
		self::assertStringNotContainsString(TRIFFChunkType::Junk, $gone, 'removal leaves nothing behind either');
		self::assertTrue($this->indexIsValid($gone));

		// Removing what is not there changes nothing at all.
		$absent = TAVI::fromString($gone);
		$absent->setXmpText(null);
		self::assertSame($gone, $absent->toBinary());
	}

	public function testANewChunkIsPlacedAheadOfTheMedia(): void
	{
		$avi = TAVI::fromString($this->indexedAvi());
		$avi->setXmpText('<x:xmpmeta/>');
		$types = array_map(fn ($c) => $c->getType(), $avi->getRIFF()->getChunks());
		self::assertSame(
			[TRIFFChunkType::RiffList, TRIFFChunkType::XmpRiff, TRIFFChunkType::RiffList, TRIFFChunkType::Index],
			$types,
			'metadata belongs before the media, not after the index',
		);
		self::assertTrue($this->indexIsValid($avi->toBinary()));
	}

	public function testAFileWithNoIndexAtAllMayBeRearranged(): void
	{
		$bytes = $this->riff(
			TAVI::FormType,
			$this->riffList(TRIFFChunkType::HeaderList, $this->chunk(TRIFFChunkType::AviHeader, $this->avih())),
			$this->riffList(TRIFFChunkType::MovieList, $this->chunk('00dc', 'media')),
		);
		self::assertTrue(TAVI::fromString($bytes)->getCanRearrange(), 'nothing addresses the media');
	}

	public function testAnAbsoluteIndexIsNotRearranged(): void
	{
		// The same file with an index measured from the start of the file instead.
		$relative = $this->indexedAvi();
		$absolute = str_replace(
			'00dc' . pack('V', 0x10) . pack('V', 4) . pack('V', 64),
			'00dc' . pack('V', 0x10) . pack('V', (int) strpos($relative, TRIFFChunkType::MovieList) + 4) . pack('V', 64),
			$relative,
		);
		self::assertFalse(TAVI::fromString($absolute)->getCanRearrange());
		self::assertTrue(TAVI::fromString($relative)->getCanRearrange());
	}

	public function testAnOpenDmlIndexIsNotRearranged(): void
	{
		$direct = $this->riff(
			TAVI::FormType,
			$this->riffList(
				TRIFFChunkType::HeaderList,
				$this->chunk(TRIFFChunkType::AviHeader, $this->avih()) . $this->chunk(TRIFFChunkType::OpenDmlIndex, str_repeat("\0", 32)),
			),
			$this->riffList(TRIFFChunkType::MovieList, $this->chunk('00dc', 'media')),
		);
		self::assertFalse(TAVI::fromString($direct)->getCanRearrange(), 'a super-index holds absolute positions');

		$nested = $this->riff(
			TAVI::FormType,
			$this->riffList(
				TRIFFChunkType::HeaderList,
				$this->chunk(TRIFFChunkType::AviHeader, $this->avih())
				. $this->riffList(TRIFFChunkType::StreamList, $this->chunk(TRIFFChunkType::OpenDmlIndex, str_repeat("\0", 32))),
			),
			$this->riffList(TRIFFChunkType::MovieList, $this->chunk('00dc', 'media')),
		);
		self::assertFalse(TAVI::fromString($nested)->getCanRearrange(), 'including one inside a stream list');
	}

	public function testAStandardIndexAnywhereIsNotRearranged(): void
	{
		// An OpenDML movie may index its streams with standard indexes alone: `ix##` and
		// `##ix` chunks in the media, in its record lists or beside it, and more of the movie
		// in AVIX segments, each naming the chunks it indexes by their place in the file.
		// Only a super-index in the header was looked for, so such a movie was rearranged and
		// every one of those places was wrong.
		$index = $this->chunk(TRIFFChunkType::Index, '00dc' . pack('V3', 0x10, 4, 8));
		$frame = $this->chunk('00dc', 'FRAME0..');
		$standard = $this->chunk('ix00', pack('vCCV', 2, 0, 1, 1) . '00dc' . pack('P', 0) . str_repeat("\0", 12));
		$header = $this->riffList(TRIFFChunkType::HeaderList, $this->chunk(TRIFFChunkType::AviHeader, $this->avih()));
		$movie = fn (string $media, string ...$after): string => $this->riff(TAVI::FormType, $header, $this->riffList(TRIFFChunkType::MovieList, $frame, $media), ...[...$after, $index]);
		$cases = [
			'in the media' => $movie($standard),
			'named for the stream first' => $movie($this->chunk('00ix', 'index..')),
			'in a record list' => $movie($this->riffList('rec ', $this->chunk('01wb', 'SOUND0..'), $standard)),
			'beside the media' => $movie('', $standard),
			'with a super-index in a list of the header that is no stream list' => $this->riff(TAVI::FormType, $this->riffList(TRIFFChunkType::HeaderList, $this->riffList('odml', $this->chunk(TRIFFChunkType::OpenDmlIndex, str_repeat("\0", 24)))), $this->riffList(TRIFFChunkType::MovieList, $frame), $index),
			'with a super-index in a stream list after the header' => $movie('', $this->riffList(TRIFFChunkType::StreamList, $this->chunk(TRIFFChunkType::OpenDmlIndex, str_repeat("\0", 24)))),
			'with segments' => $movie('') . $this->riff('AVIX', $this->riffList(TRIFFChunkType::MovieList, $frame)),
		];
		$answers = [];
		foreach ($cases as $what => $bytes) {
			$avi = TAVI::fromString($bytes);
			$answers[$what] = [$avi->getCanRearrange(), $avi->getCanRearrange(), TAVI::fromStreamLazy(TestIOHelper::dataResource($bytes))->getCanRearrange()];
		}
		self::assertSame(array_fill_keys(array_keys($cases), [false, false, false]), $answers);

		// Gone through by the headers of its chunks where the media was not read into chunks,
		// and by its chunks where it was; a list in it that groups no records is not looked
		// into, and a frame named like an index in no stream's form is a frame.
		$plain = $movie($this->riffList('zzzz', $standard), $this->chunk('ixyz', 'not an index'));
		self::assertTrue(TAVI::fromString($plain)->getCanRearrange());
		$avi = TAVI::fromString($plain);
		$avi->getRIFF()->getList(TRIFFChunkType::MovieList)->getChunks();   // reads the media into its chunks
		self::assertTrue($avi->getCanRearrange());
		$avi = TAVI::fromString($cases['in a record list']);
		$avi->getRIFF()->getList(TRIFFChunkType::MovieList)->getChunks();
		self::assertFalse($avi->getCanRearrange());
		$avi = TAVI::fromString($cases['in the media']);
		$avi->getRIFF()->getList(TRIFFChunkType::MovieList)->getChunks();
		self::assertFalse($avi->getCanRearrange());
		// A record list that states more than the media holds is gone through as far as it goes.
		self::assertTrue(TAVI::fromString($movie('LIST' . pack('V', 4000) . 'rec ' . $frame))->getCanRearrange());
		self::assertFalse(TAVI::fromString($movie('LIST' . pack('V', 4000) . 'rec ' . $standard))->getCanRearrange());

		// The answer follows the media as it changes.
		$avi = TAVI::fromString($plain);
		self::assertTrue($avi->getCanRearrange());
		$media = $avi->getRIFF()->getList(TRIFFChunkType::MovieList);
		$media->addChunk(new \Prado\IO\Image\TImageChunk('01ix', 8, 0, 'index...'));
		self::assertFalse($avi->getCanRearrange());

		// A movie read lazily, with no index at all, has media no one has read: nothing is proven.
		$unindexed = $this->riff(TAVI::FormType, $header, $this->riffList(TRIFFChunkType::MovieList, $frame));
		self::assertTrue(TAVI::fromString($unindexed)->getCanRearrange());
		self::assertFalse(TAVI::fromStreamLazy(TestIOHelper::dataResource($unindexed))->getCanRearrange());
	}

	public function testAnUnreadableMediaListIsNotRearranged(): void
	{
		// A deferred media list has not been read, so nothing can be proven about it.
		$bytes = $this->indexedAvi();
		$lazy = TAVI::fromStreamLazy(TStream::fromString($bytes));
		self::assertFalse($lazy->getCanRearrange());

		// Nor can a file whose index is too short to hold an entry, or which has no media.
		$short = $this->riff(
			TAVI::FormType,
			$this->riffList(TRIFFChunkType::MovieList, $this->chunk('00dc', 'media')),
			$this->chunk(TRIFFChunkType::Index, 'tiny'),
		);
		self::assertFalse(TAVI::fromString($short)->getCanRearrange());
		$noMedia = $this->riff(TAVI::FormType, $this->chunk(TRIFFChunkType::Index, str_repeat("\0", 16)));
		self::assertFalse(TAVI::fromString($noMedia)->getCanRearrange());
	}

	public function testAnEmptyMediaListIsNotRearranged(): void
	{
		$bytes = $this->riff(
			TAVI::FormType,
			$this->riffList(TRIFFChunkType::MovieList),
			$this->chunk(TRIFFChunkType::Index, str_repeat("\0", 16)),
		);
		self::assertFalse(TAVI::fromString($bytes)->getCanRearrange(), 'there is no first chunk to check against');
	}

	//
	// ─── Streaming ───────────────────────────────────────────────────────────
	//

	public function testLazyReadDefersTheMediaAndRewritesFaithfully(): void
	{
		$bytes = $this->avi($this->infoList('INAM', 'Streamed'));
		$avi = TAVI::fromStreamLazy(TStream::fromString($bytes));
		self::assertSame(320, $avi->getWidth());
		self::assertSame('Streamed', $avi->getInfoValue(TAVI::InfoName));

		$movi = $avi->getRIFF()->getChunks()[2];
		self::assertNotNull($movi->getDeferredRange(), 'the media list is never materialized');
		self::assertNotInstanceOf(TRIFFList::class, $movi);

		$target = TStream::fromString('');
		$avi->streamTo($target);
		$target->seek(0);
		self::assertSame($bytes, $target->getContents());
	}

	public function testLazyReadEditsMetadataWithoutMovingTheMedia(): void
	{
		$bytes = $this->avi();
		$source = TStream::fromString($bytes);
		$avi = TAVI::fromStreamLazy($source);
		$avi->setInfoValue(TAVI::InfoArtist, 'Streamer');

		$target = TStream::fromString('');
		$avi->streamTo($target);
		$target->seek(0);
		$out = $target->getContents();
		self::assertSame($this->moviOffset($bytes), $this->moviOffset($out));
		self::assertSame('Streamer', TAVI::fromString($out)->getInfoValue(TAVI::InfoArtist));
	}

	public function testLazyReadRefusesANonAviAndANonStream(): void
	{
		$avi = TAVI::fromStreamLazy(TStream::fromString($this->avi())->detach());
		self::assertSame(320, $avi->getWidth());   // a stream resource is accepted

		try {
			TAVI::fromStreamLazy(TStream::fromString('RIFF' . pack('V', 4) . 'WAVE'));
			self::fail('a non-AVI form type must be refused');
		} catch (TIOException $e) {
		}
		$this->expectException(TInvalidDataTypeException::class);
		TAVI::fromStreamLazy('not a stream');
	}

	//
	// ─── Privacy ─────────────────────────────────────────────────────────────
	//

	private function privateAvi(): string
	{
		return $this->avi(
			$this->infoList(
				'IART',
				'A Director',
				'ICOP',
				'(c) Someone',
				'INAM',
				'A Clip',
				'ICMT',
				'Filmed at home',
				'ICRD',
				'2026-09-21',
				'ISFT',
				'Some Editor 1.0',
			),
			$this->chunk(TRIFFChunkType::DigitizationTime, "Mon Sep 21 10:00:00 2026\0"),
		);
	}

	public function testScrubbingByCategoryIsIsolated(): void
	{
		$avi = TAVI::fromString($this->privateAvi());
		self::assertSame(2, $avi->clearPrivateData(TPrivacyCategory::Author));
		$info = $avi->getInfo();
		self::assertArrayNotHasKey('IART', $info);
		self::assertArrayNotHasKey('ICOP', $info);
		self::assertSame('A Clip', $info['INAM'], 'another category is untouched');
		self::assertSame('Some Editor 1.0', $info['ISFT']);

		$avi = TAVI::fromString($this->privateAvi());
		self::assertSame(2, $avi->clearPrivateData(TPrivacyCategory::Timestamp));
		self::assertArrayNotHasKey('ICRD', $avi->getInfo());
		self::assertNull($avi->getDigitizationTime());
		self::assertSame('A Director', $avi->getInfoValue(TAVI::InfoArtist));

		$avi = TAVI::fromString($this->privateAvi());
		self::assertSame(1, $avi->clearPrivateData(TPrivacyCategory::Software));
		self::assertArrayNotHasKey('ISFT', $avi->getInfo());
	}

	public function testScrubbingEverythingLeavesThePlayableFacts(): void
	{
		$bytes = $this->privateAvi();
		$avi = TAVI::fromString($bytes);
		self::assertGreaterThan(0, $avi->clearPrivateData());
		$out = $avi->toBinary();
		$round = TAVI::fromString($out);

		self::assertSame([], $round->getInfo());
		self::assertNull($round->getDigitizationTime());
		self::assertSame(320, $round->getWidth(), 'the video itself still describes itself');
		self::assertSame(12, $round->getTotalFrames());
		self::assertSame($this->moviOffset($bytes), $this->moviOffset($out), 'and the media never moved');

		self::assertSame(0, $round->clearPrivateData(), 'a scrub is idempotent');
	}

	public function testScrubbingAFileWithNothingPrivateChangesNothing(): void
	{
		$bytes = $this->avi();
		$avi = TAVI::fromString($bytes);
		self::assertSame(0, $avi->clearPrivateData());
		self::assertSame($bytes, $avi->toBinary());
	}

	public function testScrubbingReachesTheXmpCarrier(): void
	{
		$avi = TAVI::fromString($this->avi());
		$xmp = TXMP::blank();
		$xmp->setProperty(TXMP::NS_DC, 'creator', 'A Director');
		$avi->setXMP($xmp);
		self::assertGreaterThan(0, $avi->clearPrivateData(TPrivacyCategory::Author));
		self::assertNull($avi->getXMP()?->getProperty(TXMP::NS_DC, 'creator'));
	}

	public function testChunksCanBeReplacedWholesale(): void
	{
		$avi = TAVI::fromString($this->avi());
		$riff = $avi->getRIFF();
		$riff->setChunks([new TImageChunk('JUNK', 4, 0, 'keep')]);
		self::assertCount(1, $riff->getChunks());
		self::assertSame('keep', $riff->getChunks()[0]->getData());
	}

	public function testTheSmallestSufficientPaddingRunTakesTheChunk(): void
	{
		// Two runs can hold the 20-byte chunk: 208 bytes with 188 to spare, and 28 with 8.
		// Best fit takes the tighter one, leaving the larger run whole for a larger write.
		$bytes = $this->avi(
			$this->chunk(TRIFFChunkType::Junk, str_repeat("\0", 200)),
			$this->chunk(TRIFFChunkType::Junk, str_repeat("\0", 20)),
		);
		$avi = TAVI::fromString($bytes);
		self::assertFalse($avi->getCanRearrange());

		$avi->setXmpText('<x:xmpmeta/>');
		$out = $avi->toBinary();

		self::assertSame(strlen($bytes), strlen($out), 'the padding paid for it');
		self::assertSame($this->moviOffset($bytes), $this->moviOffset($out));
		self::assertSame('<x:xmpmeta/>', TAVI::fromString($out)->getXmpText());

		$chunks = TAVI::fromString($out)->getRIFF()->getChunks();
		self::assertSame(
			['LIST', TRIFFChunkType::Junk, TRIFFChunkType::XmpRiff, TRIFFChunkType::Junk, 'LIST', TRIFFChunkType::Index],
			array_map(fn ($c) => $c->getType(), $chunks),
			'the second, tighter run took the chunk',
		);
		self::assertSame(200, $chunks[1]->getSize(), 'the larger run is untouched');
	}

	//
	// ─── Every place of a file that can hold bytes ───────────────────────────
	//

	/** A `strh` of 56 bytes: the stream header, ending with the frame rectangle as four shorts. */
	private function strh(string $kind = 'vids'): string
	{
		return $kind . 'MJPG' . pack('VvvVVVVVVVV', 0, 0, 0, 0, 1, 5, 0, 2, 0, 0, 0) . pack('v4', 0, 0, 64, 48);
	}

	/** A `BITMAPINFOHEADER` of 40 bytes. */
	private function strf(): string
	{
		return pack('VVVvv', 40, 64, 48, 1, 24) . 'MJPG' . str_repeat("\0", 20);
	}

	/** Writes a file through the lazy reader, as `streamTo()` gives it. */
	private function streamed(TAVI $avi): string
	{
		$out = TestIOHelper::dataResource('');
		$avi->streamTo($out);
		rewind($out);
		return (string) stream_get_contents($out);
	}

	/**
	 * An AVI with a canary in every place its writer may put bytes of its own choosing: past
	 * the end of each header structure, in the header's own lists and chunks, in second
	 * lists, between the frames and after the entries of the index.
	 */
	private function placesAvi(): string
	{
		$superIndex = pack('vvV', 4, 0, 0) . '00dc' . str_repeat("\0", 12);
		$strl = $this->riffList(
			'strl',
			$this->chunk('strh', $this->strh() . 'SECRET-strh.tail'),
			$this->chunk('strf', $this->strf() . 'KEEP-strf.extra'),
			$this->chunk('strd', 'KEEP-strd.codec'),
			$this->chunk('strn', "SECRET-strn\0"),
			$this->chunk('indx', $superIndex . 'SECRET-indx.tail'),
			$this->chunk('vprp', 'SECRET-vprp'),
		);
		$hdrl = $this->riffList(
			TRIFFChunkType::HeaderList,
			$this->chunk(TRIFFChunkType::AviHeader, $this->avih() . 'SECRET-avih.tail'),
			$strl,
			$this->riffList('strl', $this->chunk('strh', $this->strh('auds')), $this->chunk('strf', $this->strf())),   // the sound, stream 01
			$this->riffList('odml', $this->chunk('dmlh', pack('V', 2) . 'SECRET-dmlh.reserved')),
			$this->chunk(TRIFFChunkType::DigitizationTime, "SECRET-hdrl.IDIT\0"),
			$this->riffList(TRIFFChunkType::InfoList, $this->chunk('IART', "SECRET-hdrl.INFO\0")),
		);
		$top = $this->infoList('IART', 'SECRET-top.IART', 'ICRD', '2026-01-02')
			. $this->riffList('exif', $this->chunk('ever', '0230'), $this->chunk('ecor', "SECRET-exif\0"))
			. $this->riffList('exif', $this->chunk('ever', '0230'), $this->chunk('ecor', "SECRET-exif2\0"))
			. $this->chunk('ds64', 'SECRET-ds64')
			. $this->chunk('indx', 'SECRET-top.indx')
			. $this->chunk('LIST', 'SE')
			. $this->riffList('xtra', $this->chunk('note', 'SECRET-xtra'))
			. $this->chunk(TRIFFChunkType::Junk, str_repeat("\0", 64));
		$between = $this->chunk(TRIFFChunkType::Junk, 'SECRET-movi.JUNK')
			. $this->infoList('ICMT', 'SECRET-movi.INFO')
			. $this->chunk(TRIFFChunkType::Junk, str_repeat("\0", 6))
			. $this->chunk('note', 'SECRET-movi.note');
		$record = $this->riffList('rec ', $this->chunk('00dc', 'FRAME1..'), $this->chunk('note', 'SECRET-rec.note'), $this->chunk('01wb', 'SOUND1..'));
		$movi = $this->riffList(TRIFFChunkType::MovieList, $this->chunk('ix00', 'INDEX0..'), $this->chunk('00dc', 'FRAME0..'), $between, $record, 'SECR');
		$index = $this->chunk(TRIFFChunkType::Index, '00dc' . pack('V3', 0x10, 0x7000, 8) . 'rec ' . pack('V3', 0x10, 0x7100, 8) . 'SECRET-idx1.slack');
		return $this->riff(
			TAVI::FormType,
			$hdrl,
			$top,
			$movi,
			$this->riffList(TRIFFChunkType::MovieList, $this->chunk(TRIFFChunkType::Junk, 'SECRET-movi2')),
			$this->riffList(TRIFFChunkType::HeaderList, $this->chunk('strn', "SECRET-hdrl2.strn\0")),
			$index,
		);
	}

	public function testTheSizeTableOfA64BitFileIsItsOwnAndNoOtherFiles(): void
	{
		$rest = $this->riffList(TRIFFChunkType::HeaderList, $this->chunk(TRIFFChunkType::AviHeader, $this->avih()))
			. $this->riffList(TRIFFChunkType::MovieList, $this->chunk('00dc', 'FRAME0..'));
		// The table states the length of the container, as a write of it does.
		$table = $this->chunk('ds64', pack('P', 4 + 36 + strlen($rest)) . str_repeat("\0", 20));
		// In a file of the 64-bit form the table is how its sizes are read: nothing to report.
		$wide = 'RF64' . substr($this->riff(TAVI::FormType, $table, $rest), 4);
		$avi = TAVI::fromString($wide);
		self::assertTrue($avi->getRIFF()->getIsSize64());
		self::assertSame([], $avi->getUnreadData());
		self::assertSame(0, $avi->clearPrivateData(TPrivacyCategory::Unread));
		self::assertSame(bin2hex($wide), bin2hex($avi->toBinary()));
		// In any other file a chunk of that name is one more chunk nothing here knows.
		$plain = TAVI::fromString($this->riff(TAVI::FormType, $table, $rest));
		self::assertSame(['chunks of unknown purpose'], array_keys($plain->getUnreadData()));
		self::assertSame(1, $plain->clearPrivateData(TPrivacyCategory::UnknownBlock));
		self::assertSame([], $plain->getUnreadData());
	}

	public function testEveryPlaceOfAFileIsExaminedByAScrub(): void
	{
		$bytes = $this->placesAvi();
		$avi = TAVI::fromString($bytes);
		self::assertSame([
			'lists after the first of their kind' => '3 chunks, 92 bytes: a second list, where only the first is read',
			'chunks of unknown purpose' => '2 chunks, 26 bytes: not a chunk this library knows',
			'lists of unknown purpose' => '2 chunks, 26 bytes: not a list this library knows',
			'bytes after the end of a header chunk' => '4 chunks, 84 bytes: past what the chunk is defined to hold',
			'lists in the header not read' => '1 chunk, 30 bytes: a list where the header has none this library reads',
			'header chunks of unknown purpose' => '1 chunk, 11 bytes: not a chunk of the header this library knows',
			'index bytes that are no entry' => '17 bytes after the last entry of the index that names a chunk of the media',
			TAVI::StrayMediaChunks => '5 chunks, 81 bytes: not a frame, an index or padding',
		], $avi->getUnreadData());

		self::assertGreaterThan(0, $avi->clearPrivateData());
		$out = $avi->toBinary();
		self::assertStringNotContainsString('SECRET', $out);
		self::assertStringContainsString('KEEP-strf.extra', $out, 'what a stream keeps for its codec stays');
		self::assertStringContainsString('KEEP-strd.codec', $out);
		foreach (['FRAME0..', 'FRAME1..', 'SOUND1..', 'INDEX0..'] as $media) {
			self::assertSame(strpos($bytes, $media), strpos($out, $media), 'the media is where it was');
		}
		$round = TAVI::fromString($out);
		self::assertSame([], $round->getUnreadData());
		self::assertSame(0, $round->clearPrivateData(), 'a scrub is idempotent');
		self::assertSame(320, $round->getWidth());

		// The lazy reader leaves the media in its source, goes through it there and
		// writes the same file.
		$lazy = TAVI::fromStreamLazy(TestIOHelper::dataResource($bytes));
		self::assertSame(TAVI::fromString($bytes)->getUnreadData(), $lazy->getUnreadData());
		$lazy->clearPrivateData();
		self::assertSame($out, $this->streamed($lazy));
		self::assertSame($out, $lazy->toBinary());
	}

	public function testOneCategoryRemovesTheTimeInTheHeaderAndLeavesTheRest(): void
	{
		$bytes = $this->placesAvi();
		$avi = TAVI::fromString($bytes);
		self::assertSame('SECRET-hdrl.IDIT', $avi->getDigitizationTime(), 'read from the header where the top level has none');
		self::assertSame(2, $avi->clearPrivateData(TPrivacyCategory::Timestamp), 'the date tag and the time in the header');
		$out = $avi->toBinary();
		self::assertSame(strlen($bytes), strlen($out));
		self::assertStringNotContainsString('SECRET-hdrl.IDIT', $out);
		self::assertStringNotContainsString('2026-01-02', $out);
		self::assertStringContainsString('SECRET-strn', $out);
		self::assertStringContainsString('SECRET-movi.note', $out);
		self::assertNull(TAVI::fromString($out)->getDigitizationTime());
	}

	public function testTheTimeInTheHeaderIsWrittenWhereItLies(): void
	{
		$hdrl = fn (string ...$more): string => $this->riffList(TRIFFChunkType::HeaderList, $this->chunk(TRIFFChunkType::AviHeader, $this->avih()), ...$more);
		$tail = $this->riffList(TRIFFChunkType::MovieList, $this->chunk('00dc', 'FRAME0..')) . $this->chunk(TRIFFChunkType::Index, '00dc' . str_repeat("\x22", 12));
		$time = fn (string $text): string => $this->chunk(TRIFFChunkType::DigitizationTime, $text);
		$bytes = $this->riff(TAVI::FormType, $hdrl($time("Fri Jan 02 03:04:05 2026\n\0"), $time("Sat Jan 03 2026\0")), $tail);

		// No longer than the one in the header: written there, at the length that had,
		// and a second one there becomes padding.
		$avi = TAVI::fromString($bytes);
		$avi->setDigitizationTime('Mon Feb 02 2026');
		$out = $avi->toBinary();
		self::assertSame(strlen($bytes), strlen($out));
		self::assertSame($this->moviOffset($bytes), $this->moviOffset($out));
		self::assertStringNotContainsString('Jan', $out);
		$round = TAVI::fromString($out);
		self::assertSame('Mon Feb 02 2026', $round->getDigitizationTime());
		self::assertNull($round->getRIFF()->getChunk(TRIFFChunkType::DigitizationTime), 'still in the header');
		self::assertSame([TRIFFChunkType::AviHeader, TRIFFChunkType::DigitizationTime, TRIFFChunkType::Junk], array_map(static fn (TImageChunk $chunk): string => $chunk->getType(), $round->getRIFF()->getList(TRIFFChunkType::HeaderList)->getChunks()));

		// Longer: it goes to the top level, and the header states none.
		$avi = TAVI::fromString($bytes);
		$avi->setDigitizationTime('Monday the second of February, 2026, in the afternoon');
		$out = $avi->toBinary();
		self::assertSame($this->moviOffset($bytes), $this->moviOffset($out));
		self::assertStringNotContainsString('Jan', $out);
		$round = TAVI::fromString($out);
		self::assertSame('Monday the second of February, 2026, in the afternoon', $round->getDigitizationTime());
		self::assertNotNull($round->getRIFF()->getChunk(TRIFFChunkType::DigitizationTime));

		// Removed: from the header as well.
		$avi = TAVI::fromString($bytes);
		$avi->setDigitizationTime(null);
		$out = $avi->toBinary();
		self::assertSame(strlen($bytes), strlen($out));
		self::assertStringNotContainsString('Jan', $out);
		self::assertNull(TAVI::fromString($out)->getDigitizationTime());

		// One at the top level is the one read, and the one written.
		$both = $this->riff(TAVI::FormType, $hdrl($time("Fri Jan 02 2026\0")), $time("Sun Jan 04 2026\0"), $tail);
		$avi = TAVI::fromString($both);
		self::assertSame('Sun Jan 04 2026', $avi->getDigitizationTime());
		$avi->setDigitizationTime('Tue Feb 03 2026');
		$round = TAVI::fromString($avi->toBinary());
		self::assertSame('Tue Feb 03 2026', $round->getDigitizationTime());
		self::assertStringNotContainsString('Jan', $round->toBinary());
	}

	public function testATagListKeepsItsOrderItsRepeatsAndItsByteOrder(): void
	{
		$list = $this->chunk('INAM', "first\0") . $this->chunk('IART', "artist\0") . $this->chunk('INAM', "second\0") . $this->chunk('ICMT', "\xFF\xFEh\0");
		$bytes = $this->avi($this->riffList(TRIFFChunkType::InfoList, $list));
		$avi = TAVI::fromString($bytes);
		self::assertSame('first', $avi->getInfoValue('INAM'), 'the first of an id is the tag');

		// Removing a tag the list lacks, or setting nothing, writes nothing.
		$avi->setInfoValue('ISFT', null);
		self::assertSame($bytes, $avi->toBinary());

		// A tag is replaced where it stands, and the second of its id goes.
		$avi->setInfoValue('INAM', 'title');
		$tags = TAVI::fromString($avi->toBinary())->getRIFF()->getList(TRIFFChunkType::InfoList)->getChunks();
		self::assertSame(['INAM', 'IART', 'ICMT'], array_map(static fn (TImageChunk $chunk): string => $chunk->getType(), $tags));
		self::assertSame("title\0", $tags[0]->getData());
		self::assertSame("\xFF\xFEh\0", $tags[2]->getData(), 'a tag that was not set keeps its bytes');

		// A new one is added at the end, and the last removed takes the list with it.
		$avi->setInfoValue('ISFT', 'writer');
		self::assertSame('writer', TAVI::fromString($avi->toBinary())->getInfoValue('ISFT'));
		foreach (['INAM', 'IART', 'ICMT', 'ISFT'] as $id) {
			$avi->setInfoValue($id, null);
		}
		self::assertNull(TAVI::fromString($avi->toBinary())->getRIFF()->getList(TRIFFChunkType::InfoList));

		// In a big-endian container the list is written big-endian.
		$big = 'RIFX' . pack('N', 4 + 8 + 4 + 8 + 6) . TAVI::FormType . 'LIST' . pack('N', 4 + 8 + 6) . TRIFFChunkType::InfoList . 'INAM' . pack('N', 6) . "title\0";
		$avi = TAVI::fromString($big);
		$avi->setInfo(['INAM' => 'other', 'IART' => 'someone']);
		$round = TAVI::fromString($avi->toBinary());
		self::assertSame(['INAM' => 'other', 'IART' => 'someone'], $round->getInfo());
		self::assertStringContainsString('IART' . pack('N', 8) . "someone\0", $round->toBinary());
	}

	public function testAHeaderChunkIsHeldToTheLengthItIsDefinedToHave(): void
	{
		$stream = fn (string ...$chunks): string => $this->riffList(
			TRIFFChunkType::HeaderList,
			$this->chunk(TRIFFChunkType::AviHeader, $this->avih()),
			$this->riffList('strl', $this->chunk('strh', $this->strh()), $this->chunk('strf', $this->strf()), ...$chunks),
		);
		$file = fn (string $hdrl): string => $this->riff(TAVI::FormType, $hdrl, $this->riffList(TRIFFChunkType::MovieList, $this->chunk('00dc', 'FRAME0..')));
		$video = static fn (int $fields, int $first = 4): string => pack('V9', 1, 0, 60, 640, $first, 0x00040003, 640, 480, $fields)
			. str_repeat(pack('V8', 480, 640, 480, 640, 0, 0, 0, 0), min($fields, 3));

		// The frame rectangle a stream header may end with, an index and its entries, and
		// video properties of one field or two: each as long as it is defined to be.
		$sound = $this->chunk('strh', substr($this->strh(), 0, 48) . pack('V4', 0, 0, 320, 240));
		$whole = $file($this->riffList(
			TRIFFChunkType::HeaderList,
			$this->chunk(TRIFFChunkType::AviHeader, $this->avih()),
			$this->riffList('strl', $sound, $this->chunk('strf', $this->strf()), $this->chunk('indx', pack('vvV', 4, 0, 1) . '00dc' . str_repeat("\0", 12) . pack('PVV', 2048, 32, 1)), $this->chunk('vprp', $video(2))),
			$this->riffList('strl', $this->chunk('strh', $this->strh()), $this->chunk('indx', 'short'), $this->chunk('vprp', $video(1))),
			$this->riffList('odml', $this->chunk('dmlh', pack('V', 2) . str_repeat("\0", 244))),
		));
		$avi = TAVI::fromString($whole);
		self::assertSame([], $avi->getUnreadData());
		self::assertSame(0, $avi->clearPrivateData());
		self::assertSame($whole, $avi->toBinary());

		// Bytes past that are no part of it: made zeros where they lie.
		$avi = TAVI::fromString($file($stream($this->chunk('vprp', $video(1) . 'SECRET-tail'))));
		self::assertSame(['bytes after the end of a header chunk' => '1 chunk, 11 bytes: past what the chunk is defined to hold'], $avi->getUnreadData());
		self::assertSame(1, $avi->clearPrivateData(TPrivacyCategory::UnknownBlock));
		self::assertStringNotContainsString('SECRET', $avi->toBinary());
		self::assertSame(strlen($file($stream($this->chunk('vprp', $video(1) . 'SECRET-tail')))), strlen($avi->toBinary()));
		self::assertSame([], TAVI::fromString($avi->toBinary())->getUnreadData());

		// Video properties whose numbers are none a picture has, or of more fields than a
		// frame, are no video properties at all.
		foreach ([$video(3), $video(1, 0x45524345), 'SECRET'] as $odd) {
			$avi = TAVI::fromString($file($stream($this->chunk('vprp', $odd))));
			self::assertSame(['header chunks of unknown purpose'], array_keys($avi->getUnreadData()));
			self::assertSame(1, $avi->clearPrivateData(TPrivacyCategory::UnknownBlock));
			self::assertSame([TRIFFChunkType::Junk], array_values(array_filter(
				array_map(static fn (TImageChunk $chunk): string => $chunk->getType(), TAVI::fromString($avi->toBinary())->getRIFF()->getList(TRIFFChunkType::HeaderList)->getList('strl')->getChunks()),
				static fn (string $type): bool => !in_array($type, ['strh', 'strf'], true),
			)));
		}
	}

	public function testChunksInTheMediaThatAreNoMediaBecomePadding(): void
	{
		$stray = $this->chunk('note', 'SECRET-a') . $this->chunk('note', 'SECRET-b');
		$zeros = $this->chunk(TRIFFChunkType::Junk, str_repeat("\0", 8));
		$record = $this->riffList('rec ', $this->chunk('00dc', 'FRAME1..'), $this->chunk('LIST', 'SECRET-rec'));
		$movi = $this->riffList(TRIFFChunkType::MovieList, $this->chunk('00dc', 'FRAME0..'), $stray, $zeros, $record, $this->chunk('note', 'SECRET-c'), "\x01\x02");
		$bytes = $this->riff(TAVI::FormType, $this->riffList(TRIFFChunkType::HeaderList, $this->chunk(TRIFFChunkType::AviHeader, $this->avih())), $movi);

		$avi = TAVI::fromString($bytes);
		self::assertSame([TAVI::StrayMediaChunks => '5 chunks, 36 bytes: not a frame, an index or padding'], $avi->getUnreadData());
		self::assertSame(1, $avi->clearPrivateData(TPrivacyCategory::UnknownBlock));
		$out = $avi->toBinary();
		self::assertSame(strlen($bytes), strlen($out));
		self::assertStringNotContainsString('SECRET', $out);
		self::assertSame(strpos($bytes, 'FRAME1..'), strpos($out, 'FRAME1..'));
		self::assertStringContainsString(TRIFFChunkType::Junk . pack('V', strlen($stray) - 8) . str_repeat("\0", strlen($stray) - 8) . $zeros, $out, 'chunks side by side become one run of padding');
		self::assertSame([], TAVI::fromString($out)->getUnreadData());

		// Left in its source, the media is patched there: the same bytes, and none of it read whole.
		$lazy = TAVI::fromStreamLazy(TestIOHelper::dataResource($bytes));
		self::assertSame(TAVI::fromString($bytes)->getUnreadData(), $lazy->getUnreadData());
		$lazy->clearPrivateData(TPrivacyCategory::UnknownBlock);
		self::assertSame($out, $this->streamed($lazy));

		// Media with nothing in it but media is left as it is, read either way.
		$clean = $this->riff(TAVI::FormType, $this->riffList(TRIFFChunkType::MovieList, $this->chunk('00dc', 'FRAME0..'), $zeros));
		self::assertSame([], TAVI::fromString($clean)->getUnreadData());
		$lazy = TAVI::fromStreamLazy(TestIOHelper::dataResource($clean));
		self::assertSame([], $lazy->getUnreadData());
		self::assertSame($clean, $this->streamed($lazy));
	}

	public function testAChunkOfAStreamTheMovieDoesNotHaveIsNoMedia(): void
	{
		// What a chunk of a stream holds is the stream's and is never read, so a chunk was
		// taken for one by the form of its id alone: named for the hundredth stream of a
		// movie of one, it is played by nothing, and a scrub of everything kept it.
		$hdrl = fn (int $streams): string => $this->riffList(
			TRIFFChunkType::HeaderList,
			$this->chunk(TRIFFChunkType::AviHeader, $this->avih()),
			// The pictures, then sound.
			...array_map(fn (int $i): string => $this->riffList('strl', $this->chunk('strh', $this->strh($i === 0 ? 'vids' : 'auds')), $this->chunk('strf', $this->strf())), array_keys(array_fill(0, $streams, 0))),
		);
		$movi = $this->riffList(
			TRIFFChunkType::MovieList,
			$this->chunk('00dc', 'FRAME0..'),
			$this->chunk('99zz', 'SECRET-a'),
			$this->chunk('01wb', 'SOUND-01'),
			$this->chunk('0Adc', 'SECRET-b'),
			$this->chunk('ix07', 'SECRET-c'),
			$this->chunk('00dc', 'FRAME1..'),
		);
		$segment = $this->riff('AVIX', $this->riffList(TRIFFChunkType::MovieList, $this->chunk('00dc', 'FRAME2..'), $this->chunk('05dc', 'SECRET-d')));
		$bytes = $this->riff(TAVI::FormType, $hdrl(2), $movi) . $segment;

		$outputs = [];
		foreach ([TAVI::fromString($bytes), TAVI::fromStreamLazy(TestIOHelper::dataResource($bytes))] as $avi) {
			self::assertSame([TAVI::StrayMediaChunks => '4 chunks, 32 bytes: not a frame, an index or padding'], $avi->getUnreadData());
			self::assertSame(1, $avi->clearPrivateData());
			$outputs[] = $this->streamed($avi);
		}
		[$out, $lazy] = $outputs;
		self::assertSame($out, $lazy, 'media left in its source is gone through the same way');
		self::assertSame(strlen($bytes), strlen($out));
		self::assertStringNotContainsString('SECRET', $out);
		self::assertSame(
			array_map(fn (string $media): int|false => strpos($bytes, $media), ['FRAME0..', 'SOUND-01', 'FRAME1..', 'FRAME2..']),
			array_map(fn (string $media): int|false => strpos($out, $media), ['FRAME0..', 'SOUND-01', 'FRAME1..', 'FRAME2..']),
			'the chunks of the streams the movie has are where they were',
		);
		self::assertSame([], TAVI::fromString($out)->getUnreadData());

		// With one stream the sound is no stream's either; with ten, only the hundredth is not.
		$count = fn (int $streams): string => TAVI::fromString($this->riff(TAVI::FormType, $hdrl($streams), $movi))->getUnreadData()[TAVI::StrayMediaChunks];
		self::assertStringStartsWith('4 chunks, ', $count(1));
		self::assertStringStartsWith('2 chunks, ', $count(10), 'digits that are a decimal number are read as one');
		// A header that lists no stream says nothing about which chunks are one's.
		self::assertSame([], TAVI::fromString($this->riff(TAVI::FormType, $hdrl(0), $movi))->getUnreadData());
	}

	public function testTheChunksOfAStreamPastTheNinetyNinthAreItsUnderEitherNaming(): void
	{
		// Two characters name a stream.  Video for Windows writes them as hex, and FFmpeg as
		// the tens and the units, so that the tens of stream 100 are the character after
		// `9`: `:0wb`.  Taken for hex alone, the sound of the hundredth stream of a movie of
		// a hundred and one was chunks of no stream, and a scrub of everything made padding
		// of it.
		$hdrl = fn (int $streams): string => $this->riffList(
			TRIFFChunkType::HeaderList,
			$this->chunk(TRIFFChunkType::AviHeader, $this->avih()),
			...array_map(fn (int $i): string => $this->riffList('strl', $this->chunk('strh', $this->strh($i === 0 ? 'vids' : 'auds'))), range(0, $streams - 1)),
		);
		$movi = $this->riffList(
			TRIFFChunkType::MovieList,
			$this->chunk('00dc', 'FRAME0..'),
			$this->chunk(':0wb', 'SOUND100'),   // FFmpeg's stream 100
			$this->chunk('64wb', 'SOUND-64'),   // stream 100 in hex, stream 64 in decimal
			$this->chunk('ix:0', 'INDEX100'),
			$this->chunk('J0wb', 'SECRET-a'),   // FFmpeg's stream 260
			$this->chunk(':0dc', 'SECRET-b'),   // stream 100 is sound
		);
		$avi = TAVI::fromString($this->riff(TAVI::FormType, $hdrl(101), $movi));
		self::assertSame([TAVI::StrayMediaChunks => '2 chunks, 16 bytes: not a frame, an index or padding'], $avi->getUnreadData());
		self::assertSame(1, $avi->clearPrivateData());
		$out = $avi->toBinary();
		self::assertSame([true, true, true, false], [str_contains($out, 'SOUND100'), str_contains($out, 'SOUND-64'), str_contains($out, 'INDEX100'), str_contains($out, 'SECRET')]);

		// A movie of a hundred streams has no stream 100 under either naming.
		self::assertStringStartsWith('4 chunks, ', TAVI::fromString($this->riff(TAVI::FormType, $hdrl(100), $movi))->getUnreadData()[TAVI::StrayMediaChunks]);
	}

	/**
	 * A movie of pictures and sound whose header has a list for the pictures alone.
	 * @param int $stated How many streams the main header states.
	 * @param int $length How many bytes of the main header the file holds.
	 * @param ?string $index The entries of the index, or null for a movie without one.
	 * @param string $inStream What the one stream list holds after its header and format.
	 * @param string $sound The id the sound is stored under.
	 * @return string The AVI bytes.
	 */
	private function unlistedSoundAvi(int $stated, ?string $index, string $inStream = '', string $sound = '01wb', int $length = 56): string
	{
		return $this->riff(
			TAVI::FormType,
			$this->riffList(
				TRIFFChunkType::HeaderList,
				$this->chunk(TRIFFChunkType::AviHeader, substr(pack('V14', 40000, 0, 0, 0x10, 12, 0, $stated, 0, 320, 240, 0, 0, 0, 0), 0, $length)),
				$this->riffList('strl', $this->chunk('strh', $this->strh()), $this->chunk('strf', $this->strf()), $inStream),
			),
			$this->riffList(TRIFFChunkType::MovieList, $this->chunk('00dc', 'FRAME0..'), $this->chunk($sound, 'SOUND-0.'), $this->chunk('00dc', 'FRAME1..'), $this->chunk($sound, 'SOUND-1.')),
			...($index === null ? [] : [$this->chunk(TRIFFChunkType::Index, $index)]),
		);
	}

	public function testMediaOfAStreamTheHeaderHasNoListForIsKeptWhereTheFileSaysTheMovieHasIt(): void
	{
		// The streams were counted by the lists of the header alone.  A movie whose main
		// header stated two streams and listed one had its sound taken for chunks of no
		// stream, and a scrub made padding of chunks the index went on naming.
		$entries = '00dc' . pack('V3', 0x10, 4, 8) . '01wb' . pack('V3', 0x10, 20, 8) . '00dc' . pack('V3', 0x10, 36, 8) . '01wb' . pack('V3', 0x10, 52, 8);
		$kept = '2 chunks, 16 bytes: named for a stream the header has no list for, which its count of streams or an index names: kept, unless setRemoveUnlistedMedia() asks for them to go';
		$bytes = $this->unlistedSoundAvi(2, $entries);
		$outputs = [];
		foreach ([TAVI::fromString($bytes), TAVI::fromStreamLazy(TestIOHelper::dataResource($bytes))] as $avi) {
			self::assertFalse($avi->getRemoveUnlistedMedia());
			self::assertSame([TAVI::UnlistedMedia => $kept], $avi->getUnreadData());
			self::assertSame([], $avi->getUnreadData(TPrivacyCategory::Unread & ~TPrivacyCategory::UnknownBlock));
			self::assertSame(16, $avi->getUnlistedMediaLength());
			self::assertSame(0, $avi->clearPrivateData());
			self::assertSame($bytes, $this->streamed($avi), 'the sound is where it was, and the index names it still');

			// Asked for, it is chunks that are no media, like any other.
			$avi->setRemoveUnlistedMedia(true);
			self::assertTrue($avi->getRemoveUnlistedMedia());
			self::assertSame([TAVI::StrayMediaChunks => '2 chunks, 16 bytes: not a frame, an index or padding'], $avi->getUnreadData());
			self::assertSame(16, $avi->getUnlistedMediaLength(), 'how much there is does not depend on what is asked');
			self::assertSame(1, $avi->clearPrivateData(TPrivacyCategory::UnknownBlock));
			$outputs[] = $this->streamed($avi);
		}
		self::assertSame($outputs[0], $outputs[1], 'media left in its source is gone through the same way');
		self::assertSame([strlen($bytes), false, strpos($bytes, 'FRAME1..')], [strlen($outputs[0]), strpos($outputs[0], 'SOUND'), strpos($outputs[0], 'FRAME1..')]);

		// Each of the three says it alone: the count of the main header, an entry of the
		// index, and an OpenDML index in the header, in a stream list or beside one.  The
		// digits of a stream are the same stream in either case of a letter.
		$super = $this->chunk(TRIFFChunkType::OpenDmlIndex, pack('vCCV', 4, 0, 0, 0) . '01wb' . str_repeat("\0", 12));
		$beside = $this->riff(TAVI::FormType, $this->riffList(TRIFFChunkType::HeaderList, $super, $this->riffList('strl', $this->chunk('strh', $this->strh()))), $this->riffList(TRIFFChunkType::MovieList, $this->chunk('01wb', 'SOUND-0.'), $this->chunk('ix01', 'SOUND-1.')));
		$named = [
			$this->unlistedSoundAvi(2, null),
			$this->unlistedSoundAvi(1, $entries),
			$this->unlistedSoundAvi(1, 'rec ' . pack('V3', 1, 4, 64) . $entries),
			$this->unlistedSoundAvi(1, null, $super),
			$this->unlistedSoundAvi(1, '0bwb' . pack('V3', 0x10, 20, 8), '', '0Bwb'),
			$beside,
		];
		$reports = [];
		foreach ($named as $movie) {
			$avi = TAVI::fromString($movie);
			$reports[] = [$avi->getUnreadData(), $avi->clearPrivateData(), $avi->toBinary() === $movie];
		}
		self::assertSame(array_fill(0, count($named), [[TAVI::UnlistedMedia => $kept], 0, true]), $reports);

		// Where nothing in the file says the movie has the stream, its chunks are no media:
		// with no index and a count of one, with a main header too short to hold its count,
		// and with an index that names the sound only after bytes that are no entry.
		$unnamed = [
			$this->unlistedSoundAvi(1, null),
			$this->unlistedSoundAvi(2, null, '', '01wb', 36),
			$this->unlistedSoundAvi(1, '00dc' . pack('V3', 0x10, 4, 8) . str_repeat("\0", 16) . '01wb' . pack('V3', 0x10, 20, 8)),
		];
		$reports = [];
		foreach ($unnamed as $movie) {
			$avi = TAVI::fromString($movie);
			$reports[] = [$avi->getUnreadData()[TAVI::StrayMediaChunks] ?? null, $avi->getUnlistedMediaLength()];
		}
		self::assertSame(array_fill(0, count($unnamed), ['2 chunks, 16 bytes: not a frame, an index or padding', 0]), $reports);
	}

	public function testAChunkOfAStreamIsOfWhatItsStreamIs(): void
	{
		// Two characters after the digits say what a chunk of the media is, and a stream's
		// header says what its chunks may be: frames and palette changes of pictures, sound
		// of sound, text of text.  Taken by its digits alone, a chunk of any name was kept
		// as the stream's, and a scrub of everything left it.
		$stream = fn (string $kind, bool $header = true): string => $this->riffList('strl', ...[...($header ? [$this->chunk('strh', $this->strh($kind))] : []), $this->chunk('strf', $this->strf())]);
		$hdrl = $this->riffList(
			TRIFFChunkType::HeaderList,
			$this->chunk(TRIFFChunkType::AviHeader, pack('V14', 40000, 0, 0, 0x10, 12, 0, 5, 0, 320, 240, 0, 0, 0, 0)),
			$stream('vids'),
			$stream('auds'),
			$stream('txts'),
			$stream('mids'),
			$stream('', false),
		);
		$movi = $this->riffList(
			TRIFFChunkType::MovieList,
			$this->chunk('00dc', 'FRAME0..'),
			$this->chunk('00db', 'FRAME1..'),
			$this->chunk('00pc', 'palette.'),
			$this->chunk('00sb', 'subtitle'),
			$this->chunk('00wb', 'SECRET-a'),
			$this->chunk('01wb', 'SOUND-0.'),
			$this->chunk('01dc', 'SECRET-b'),
			$this->chunk('02tx', 'caption.'),
			$this->chunk('02sb', 'caption.'),
			$this->chunk('02wb', 'SECRET-c'),
			$this->chunk('03md', 'midi....'),
			$this->chunk('04zz', 'unknown.'),
			$this->chunk('01ix', 'index...'),
			$this->chunk('00zz', 'NAMED-0.'),
		);
		// The index names one chunk in no form of its stream: what it names is what it says.
		$index = $this->chunk(TRIFFChunkType::Index, '00zz' . pack('V3', 0x10, 4, 8));
		$bytes = $this->riff(TAVI::FormType, $hdrl, $movi, $index);
		$outputs = [];
		foreach ([TAVI::fromString($bytes), TAVI::fromStreamLazy(TestIOHelper::dataResource($bytes))] as $avi) {
			self::assertSame([TAVI::StrayMediaChunks => '3 chunks, 24 bytes: not a frame, an index or padding'], $avi->getUnreadData());
			self::assertSame(1, $avi->clearPrivateData());
			$outputs[] = $this->streamed($avi);
		}
		self::assertSame($outputs[0], $outputs[1]);
		self::assertSame(strlen($bytes), strlen($outputs[0]));
		self::assertStringNotContainsString('SECRET', $outputs[0]);
		self::assertSame(substr_count($bytes, '.'), substr_count($outputs[0], '.'), 'every chunk of its stream is where it was');
		self::assertSame(TAVI::StreamChunkCodes, ['vids' => ['db', 'dc', 'pc', 'sb'], 'auds' => ['wb'], 'txts' => ['tx', 'sb']]);
	}

	public function testWhatAFormatChunkHoldsPastItsHeaderIsTheCodecs(): void
	{
		// A stream's format chunk is a bitmap header for pictures and a wave format for sound,
		// and what follows the header is the codec's, as stream data is: kept, counted, and
		// made zeros where it lies only when the caller asks.  It was the chunk's, and a scrub
		// of everything left whatever it held.
		$bitmap = static fn (int $size, int $bits, int $compression, int $colors): string => pack('VVVvvVVVVVV', $size, 64, 48, 1, $bits, $compression, 0, 0, 0, $colors, 0);
		$formats = [
			// The kind, the chunk, the bytes past its header.
			'24-bit pictures' => ['vids', $bitmap(40, 24, 0, 0) . 'SECRET-codec', 12],
			'a palette of every color of 8 bits' => ['vids', $bitmap(40, 8, 0, 0) . str_repeat("\x01", 1024) . 'SECRET-codec', 12],
			'a palette of the colors it states' => ['vids', $bitmap(40, 8, 0, 2) . str_repeat("\x01", 8) . 'SECRET-codec', 12],
			'the masks of bit fields' => ['vids', $bitmap(40, 16, 3, 0) . str_repeat("\x01", 12) . 'SECRET-codec', 12],
			'a longer header' => ['vids', $bitmap(108, 32, 3, 0) . str_repeat("\x01", 68) . 'SECRET-codec', 12],
			'no stated depth' => ['vids', $bitmap(40, 0, 0, 1) . str_repeat("\x01", 4) . 'SECRET-codec', 12],
			'a short bitmap header' => ['vids', 'SECRET-short', 0],
			'sound' => ['auds', pack('vvVVvvv', 1, 2, 44100, 176400, 4, 16, 2) . "\x01\x01" . 'SECRET-codec', 12],
			'sound of the older form' => ['auds', pack('vvVVvv', 1, 2, 44100, 176400, 4, 16), 0],
			'text' => ['txts', 'SECRET-text.', 0],
		];
		$results = [];
		foreach ($formats as $what => [$kind, $strf, $past]) {
			$hdrl = $this->riffList(TRIFFChunkType::HeaderList, $this->chunk(TRIFFChunkType::AviHeader, $this->avih()), $this->riffList('strl', $this->chunk('strh', $this->strh($kind)), $this->chunk('strf', $strf)));
			$media = '00' . ['vids' => 'dc', 'auds' => 'wb', 'txts' => 'tx'][$kind];
			$bytes = $this->riff(TAVI::FormType, $hdrl, $this->riffList(TRIFFChunkType::MovieList, $this->chunk($media, 'FRAME0..')));
			$avi = TAVI::fromString($bytes);
			$kept = [$avi->getStreamDataLength(), $avi->getUnreadData(), $avi->clearPrivateData(), $avi->toBinary() === $bytes];
			$avi->setRemoveStreamData(true);
			$asked = [$avi->getUnreadData() !== [], $avi->clearPrivateData(TPrivacyCategory::UnknownBlock), $avi->getStreamDataLength()];
			$out = $avi->toBinary();
			$results[$what] = [$kept, $asked, strlen($out) === strlen($bytes), str_contains($out, 'SECRET-codec'), strpos($out, 'FRAME0..') === strpos($bytes, 'FRAME0..')];
		}
		$expected = [];
		foreach ($formats as $what => [, , $past]) {
			$expected[$what] = [[$past, [], 0, true], [$past > 0, (int) ($past > 0), 0], true, false, true];
		}
		self::assertSame($expected, $results);
	}

	public function testAStreamListAfterTheHeaderIsAStreamsList(): void
	{
		// A writer that gives the header a length ending before its last stream leaves that
		// stream's list after it.  A player reads it as the stream it is; taken for a list of
		// no known purpose, a scrub made padding of it and the movie had sound with no header.
		$sound = $this->riffList('strl', $this->chunk('strh', $this->strh('auds')), $this->chunk('strf', pack('vvVVvvv', 1, 1, 8000, 16000, 2, 16, 0)), $this->chunk('strn', "SECRET-name\0"), $this->chunk('zzzz', 'SECRET-other'));
		$bytes = $this->riff(
			TAVI::FormType,
			$this->riffList(TRIFFChunkType::HeaderList, $this->chunk(TRIFFChunkType::AviHeader, pack('V14', 40000, 0, 0, 0x10, 12, 0, 2, 0, 320, 240, 0, 0, 0, 0)), $this->riffList('strl', $this->chunk('strh', $this->strh()), $this->chunk('strf', $this->strf()))),
			$sound,
			$this->riffList(TRIFFChunkType::MovieList, $this->chunk('00dc', 'FRAME0..'), $this->chunk('01wb', 'SOUND0..'), $this->chunk('01dc', 'SECRET-frame')),
		);
		$avi = TAVI::fromString($bytes);
		self::assertSame(['header chunks of unknown purpose', TAVI::StrayMediaChunks], array_keys($avi->getUnreadData()));
		self::assertSame(1, $avi->clearPrivateData(TPrivacyCategory::Description), 'the stream\'s name goes with its category');
		self::assertSame(2, $avi->clearPrivateData());
		$out = $avi->toBinary();
		self::assertStringNotContainsString('SECRET', $out);
		self::assertSame(strlen($bytes), strlen($out));
		self::assertSame(2, substr_count($out, 'strl'), 'both lists are still the streams\'');
		self::assertStringContainsString('SOUND0..', $out);
		self::assertSame([], TAVI::fromString($out)->getUnreadData());
	}

	public function testAMovieOfOrdinaryShapeIsLeftAsItIs(): void
	{
		// Pictures, sound, text and interleaved DV, each with its list: frames, palette changes and sound in
		// record lists and beside them, the indexes of an OpenDML movie in its streams and
		// in its media, an index of the first chunk, and more of the movie in a second.
		$stream = fn (string $id, string $kind): string => $this->riffList('strl', $this->chunk('strh', $this->strh($kind)), $this->chunk('strf', $this->strf()), $this->chunk(TRIFFChunkType::OpenDmlIndex, pack('vCCV', 4, 0, 0, 0) . $id . str_repeat("\0", 12)));
		$header = $this->riffList(
			TRIFFChunkType::HeaderList,
			$this->chunk(TRIFFChunkType::AviHeader, pack('V14', 40000, 0, 0, 0x10, 12, 0, 4, 0, 320, 240, 0, 0, 0, 0)),
			$stream('00dc', 'vids'),
			$stream('01wb', 'auds'),
			$stream('02tx', 'txts'),
			$stream('03__', 'iavs'),
			$this->riffList('odml', $this->chunk('dmlh', pack('V', 12))),
		);
		$media = fn (int $n): string => $this->riffList(
			TRIFFChunkType::MovieList,
			$this->riffList('rec ', $this->chunk('00dc', "FRAME$n.."), $this->chunk('01wb', "SOUND-$n.")),
			$this->chunk('00db', "FRAME$n.b"),
			$this->chunk('00pc', 'palette.'),
			$this->chunk('02tx', 'caption.'),
			$this->chunk('03__', 'dv......'),
			$this->chunk('ix00', str_repeat("\0", 24)),
			$this->chunk('ix01', str_repeat("\0", 24)),
			$this->chunk('02ix', str_repeat("\0", 24)),
		);
		$index = 'rec ' . pack('V3', 1, 4, 36) . '00dc' . pack('V3', 0x10, 16, 8) . '01wb' . pack('V3', 0, 32, 8) . '00db' . pack('V3', 0x10, 48, 8);
		$bytes = $this->riff(TAVI::FormType, $header, $media(0), $this->chunk(TRIFFChunkType::Index, $index)) . $this->riff('AVIX', $media(1));

		$results = [];
		foreach ([TAVI::fromString($bytes), TAVI::fromStreamLazy(TestIOHelper::dataResource($bytes))] as $avi) {
			$results[] = [$avi->getUnreadData(), $avi->getUnlistedMediaLength(), $avi->clearPrivateData(), $this->streamed($avi) === $bytes];
		}
		self::assertSame(array_fill(0, 2, [[], 0, 0, true]), $results);
	}

	public function testAMovieCutShortIsWrittenTheSameByBothReaders(): void
	{
		// A movie that was cut off inside its media is read by both readers with what there
		// is of it, and its last chunk is written without the byte of padding the file did
		// not have.  A scrub that put padding in the media made a new chunk of the list where
		// it was left in its source, which was no longer the chunk read as the last: so the
		// lazy reader wrote a file one byte longer than the reader of a whole file did.
		$bytes = $this->riff(
			TAVI::FormType,
			$this->riffList(TRIFFChunkType::HeaderList, $this->chunk(TRIFFChunkType::AviHeader, $this->avih())),
			$this->riffList(TRIFFChunkType::MovieList, $this->chunk('00dc', 'FRAME0..'), $this->chunk('note', 'SECRET-stray'), $this->chunk('00dc', 'FRAME1.'), $this->chunk('00dc', 'FRAME2..')),
		);
		$cuts = [
			strpos($bytes, 'FRAME0..') + 3,
			strpos($bytes, 'SECRET-stray') + 5,
			strpos($bytes, 'SECRET-stray') + 14,   // two bytes into the header of the next chunk
			strpos($bytes, 'FRAME1.') + 4,
			strpos($bytes, 'FRAME1.') + 7,          // a whole chunk of odd length, and no byte after it
			strpos($bytes, 'FRAME2..') + 1,
		];
		$faults = [];
		foreach ($cuts as $cut) {
			$part = substr($bytes, 0, $cut);
			$whole = TAVI::fromString($part);
			$lazy = TAVI::fromStreamLazy(TestIOHelper::dataResource($part));
			$removed = [$whole->clearPrivateData(), $lazy->clearPrivateData()];
			$out = $whole->toBinary();
			if ($this->streamed($lazy) !== $out || strlen($out) !== $cut || $removed[0] !== $removed[1] || str_contains($out, 'SECRET')) {
				$faults[] = $cut;
			}
		}
		self::assertSame([], $faults, 'the lengths at which the two readers disagree, or write a file of another length');
	}

	public function testEveryPairingOfPacketsThatReadAndPacketsThatDoNotIsScrubbedInOnePass(): void
	{
		// A removal names the chunks it removes.  One that looked again for chunks of its
		// kind found, once the first packet had gone, that the second was no longer a
		// second copy, and left it: of two packets that do not read, a scrub kept one.
		$packet = function (bool $reads, int $n): string {
			$xmp = new TXMP();
			$xmp->setProperty(TXMP::NS_DC, 'creator', "SECRET-$n");
			return $this->chunk(TRIFFChunkType::XmpRiff, $reads ? $xmp->toPacketText() : "SECRET-$n that is no packet");
		};
		$faults = [];
		foreach (['gg', 'gb', 'bg', 'bb', 'bgb', 'bbb', 'gbg'] as $pairing) {
			$chunks = [];
			foreach (str_split($pairing) as $n => $form) {
				$chunks[] = $packet($form === 'g', $n);
			}
			// Ahead of the media, where a chunk that goes leaves padding; and after it.
			foreach (['ahead' => $this->avi(...$chunks), 'after' => $this->avi() . implode('', $chunks)] as $where => $bytes) {
				$bytes = substr_replace($bytes, pack('V', strlen($bytes) - 8), 4, 4);
				$avi = TAVI::fromString($bytes);
				$avi->clearPrivateData();
				$out = $avi->toBinary();
				$again = TAVI::fromString($out);
				if (str_contains($out, 'SECRET') || $again->getUnreadData() !== [] || $again->clearPrivateData() !== 0) {
					$faults[] = "$pairing $where";
				}
			}
		}
		self::assertSame([], $faults);

		// A packet that does not read is removed, and the one after it that does is kept.
		$avi = TAVI::fromString($this->avi($packet(false, 1), $this->chunk(TRIFFChunkType::XmpRiff, TXMP::blank()->toPacketText())));
		self::assertSame(1, $avi->clearPrivateData(TPrivacyCategory::UnreadCarrier));
		self::assertNotNull($avi->getXMP());
	}

	public function testAListSetterRefusesWhatItCannotWrite(): void
	{
		// A list was taken as it came, and a value that is no text or no chunk stopped the
		// next write with an Error: the file could no longer be written at all.
		$avi = TAVI::fromString($bytes = $this->avi($this->infoList('IART', 'An Artist')));
		$refused = [
			'a tag that is a list' => fn () => $avi->setInfo(['INAM' => 'A Name', 'IART' => []]),
			'a tag that is nothing' => fn () => $avi->setInfo(['IART' => null]),
			'a chunk that is text' => fn () => $avi->getRIFF()->setChunks(['x']),
			'a chunk of a list that is a number' => fn () => $avi->getRIFF()->getList(TRIFFChunkType::InfoList)->setChunks([1]),
		];
		$faults = [];
		foreach ($refused as $what => $set) {
			try {
				$set();
				$faults[] = "$what: taken";
			} catch (TInvalidDataTypeException) {
				if ($avi->toBinary() !== $bytes) {
					$faults[] = "$what: the file was changed";
				}
			}
		}
		self::assertSame([], $faults);

		// A number is text once it is written.
		$avi->setInfo(['IDPI' => 300, 'ILGT' => 1.5]);
		self::assertSame(['IDPI' => '300', 'ILGT' => '1.5'], $avi->getInfo());
	}

	public function testTheSegmentsOfAnOpenDmlMovieAreGoneThrough(): void
	{
		$first = $this->riff(TAVI::FormType, $this->riffList(TRIFFChunkType::HeaderList, $this->chunk(TRIFFChunkType::AviHeader, $this->avih())), $this->riffList(TRIFFChunkType::MovieList, $this->chunk('00dc', 'FRAME0..')));
		$segment = $this->riff(
			'AVIX',
			$this->riffList(TRIFFChunkType::MovieList, $this->chunk('00dc', 'FRAME1..')),
			$this->chunk(TRIFFChunkType::Junk, 'SECRET-junk'),
			$this->infoList('IART', 'SECRET-info'),
			$this->chunk('note', 'SECRET-note'),
		);
		$bytes = $first . $segment . $this->riff('AVIX', $this->riffList(TRIFFChunkType::MovieList, $this->chunk('00dc', 'FRAME2..')));

		foreach ([TAVI::fromString($bytes), TAVI::fromStreamLazy(TestIOHelper::dataResource($bytes))] as $avi) {
			self::assertTrue($avi->getHasMovieSegments());
			self::assertSame([TAVI::StrayMediaChunks => '3 chunks, 46 bytes: not a frame, an index or padding'], $avi->getUnreadData());
			self::assertSame(1, $avi->clearPrivateData());
			$out = $this->streamed($avi);
			self::assertSame(strlen($bytes), strlen($out));
			self::assertStringNotContainsString('SECRET', $out);
			self::assertSame(strpos($bytes, 'FRAME2..'), strpos($out, 'FRAME2..'), 'no frame of a later segment moved');
			self::assertSame([], TAVI::fromString($out)->getUnreadData());
		}
	}

	public function testIndexBytesThatAreNoEntryAreMadeZeros(): void
	{
		$entry = '00dc' . pack('V3', 0x10, 4, 8);
		$file = fn (string $index): string => $this->riff(
			TAVI::FormType,
			$this->riffList(TRIFFChunkType::HeaderList, $this->chunk(TRIFFChunkType::AviHeader, $this->avih())),
			$this->riffList(TRIFFChunkType::MovieList, $this->chunk('00dc', 'FRAME0..')),
			$this->chunk(TRIFFChunkType::Index, $index),
		);
		$avi = TAVI::fromString($file($entry . 'SECRET-entry....' . $entry . 'SEC'));
		self::assertSame(['index bytes that are no entry' => '35 bytes after the last entry of the index that names a chunk of the media'], $avi->getUnreadData());
		self::assertSame(1, $avi->clearPrivateData(TPrivacyCategory::UnknownBlock));
		self::assertSame($file($entry . str_repeat("\0", 35)), $avi->toBinary());

		// Entries, and zeros after them, are an index.
		self::assertSame([], TAVI::fromString($file($entry . $entry . "\0\0\0"))->getUnreadData());
	}

	public function testBytesAListEndsWithThatAreNoChunkAreMadeZeros(): void
	{
		$list = fn (string $type, string $body): string => $this->chunk(TRIFFChunkType::RiffList, $type . $body);
		$hdrl = $list(TRIFFChunkType::HeaderList, $this->chunk(TRIFFChunkType::AviHeader, $this->avih()) . $list('strl', $this->chunk('strh', $this->strh()) . 'SEC') . $list('odml', $this->chunk('dmlh', pack('V', 2)) . "\0\0") . 'RET');
		$file = fn (string ...$more): string => $this->riff(TAVI::FormType, $hdrl, ...$more);
		$bytes = $file($list(TRIFFChunkType::InfoList, $this->chunk('INAM', "Title\0") . '-tag'), $list(TRIFFChunkType::ExifList, $this->chunk('ever', '0230')), $this->riffList(TRIFFChunkType::MovieList, $this->chunk('00dc', 'FRAME0..')));

		$avi = TAVI::fromString($bytes);
		self::assertSame([TAVI::ListRemainders => '10 bytes after the last chunk of a list'], $avi->getUnreadData());
		self::assertSame(1, $avi->clearPrivateData(TPrivacyCategory::UnknownBlock));
		$out = $avi->toBinary();
		self::assertSame(strlen($bytes), strlen($out));
		self::assertSame($this->moviOffset($bytes), $this->moviOffset($out));
		foreach (['SEC', 'RET', '-tag'] as $left) {
			self::assertStringNotContainsString($left, $out);
		}
		self::assertSame('Title', TAVI::fromString($out)->getInfoValue('INAM'));
		self::assertSame([], TAVI::fromString($out)->getUnreadData());
	}

	public function testMediaLeftInItsSourceIsGoneThroughAWindowAtATime(): void
	{
		// More frames than one window of headers holds, padding of zeros longer than is
		// read at once, padding that holds data, and a chunk that is no media between them.
		$frames = '';
		for ($i = 0; $i < 300; $i++) {
			$frames .= $this->chunk($i % 2 ? '01wb' : '00dc', str_repeat(chr(65 + $i % 26), 40 + $i % 7));
		}
		$zeros = $this->chunk(TRIFFChunkType::Junk, str_repeat("\0", 1048576 + 100));
		$data = $this->chunk(TRIFFChunkType::Junk, str_repeat("\0", 1048576) . 'SECRET-junk!');
		$movi = $this->riffList(TRIFFChunkType::MovieList, $frames, $zeros, $this->chunk('note', 'SECRET-note'), $frames, $data, 'SE');
		$bytes = $this->riff(TAVI::FormType, $this->riffList(TRIFFChunkType::HeaderList, $this->chunk(TRIFFChunkType::AviHeader, $this->avih())), $movi);

		$eager = TAVI::fromString($bytes);
		$lazy = TAVI::fromStreamLazy(TestIOHelper::dataResource($bytes));
		self::assertSame([TAVI::StrayMediaChunks => '3 chunks, 1048601 bytes: not a frame, an index or padding'], $eager->getUnreadData());
		self::assertSame($eager->getUnreadData(), $lazy->getUnreadData());
		self::assertSame(1, $eager->clearPrivateData());
		self::assertSame(1, $lazy->clearPrivateData());
		$out = $this->streamed($lazy);
		self::assertSame(md5($eager->toBinary()), md5($out));
		self::assertSame(strlen($bytes), strlen($out));
		self::assertStringNotContainsString('SECRET', $out);
		self::assertSame([], TAVI::fromStreamLazy(TestIOHelper::dataResource($out))->getUnreadData());
		self::assertSame(strlen($movi) - 8, TAVI::fromStreamLazy(TestIOHelper::dataResource($bytes))->getRIFF()->getDeferredSize());
	}

	public function testMoreRunsOfStrayChunksThanTheFileMayHavePartsAreRefused(): void
	{
		// Every second chunk is none of the media's, so each is a run of its own.
		$media = str_repeat($this->chunk('note', '') . $this->chunk('00dc', ''), 200);
		$bytes = $this->riff(TAVI::FormType, $this->riffList(TRIFFChunkType::MovieList, $media));
		$lazy = TAVI::fromStreamLazy(TestIOHelper::dataResource($bytes));
		TImageFile::setMaxParts(50);
		try {
			$lazy->getUnreadData();
			self::fail('more runs than the part ceiling allows were listed');
		} catch (\Prado\Exceptions\TIOException $e) {
			self::assertStringContainsString('parts', $e->getMessage());
		} finally {
			TImageFile::setMaxParts(null);
		}
	}
}
