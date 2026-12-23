<?php

use Prado\Exceptions\TIOException;
use Prado\IO\Image\BMFF\TBMFFBox;
use Prado\IO\Image\TSourceRange;
use Prado\IO\TStream;

/**
 * A box subclass that declares containers of its own, standing in for the ISO file types
 * (`moov`, `trak`) so the generic nesting can be exercised without a format class.
 */
class TestContainerBox extends TBMFFBox
{
	public const ContainerTypes = ['moov', 'trak', 'meta'];

	/** `meta` is a FullBox: four bytes of version and flags sit before its children. */
	public const FullBoxContainers = ['meta' => 4];
}

/**
 * The ISO base media box grammar: the 32-bit length, the 64-bit extended length, the
 * run-to-the-end length, `uuid` user types, and nesting into whichever types a subclass
 * calls containers.  A rewrite keeps the size form it read and any trailing bytes, so it
 * is byte-faithful and not merely valid.
 */
class TBMFFBoxTest extends PHPUnit\Framework\TestCase
{
	/** Builds a box with the ordinary 32-bit length. */
	private function box(string $type, string $payload = ''): string
	{
		return pack('N', 8 + strlen($payload)) . $type . $payload;
	}

	/** Builds a box with the 64-bit extended length. */
	private function largeBox(string $type, string $payload = ''): string
	{
		return pack('N', 1) . $type . pack('NN', 0, 16 + strlen($payload)) . $payload;
	}

	public function testTheBaseGrammarReadsAFlatSequence(): void
	{
		$bytes = $this->box('ftyp', 'JXL ') . $this->box('jxlc', 'codestream');
		$boxes = TBMFFBox::parseBoxes($bytes);

		self::assertCount(2, $boxes);
		self::assertSame(['ftyp', 'jxlc'], array_map(fn ($b) => $b->getType(), $boxes));
		self::assertSame('JXL ', $boxes[0]->getPayload());
		self::assertFalse($boxes[0]->getIsContainer(), 'the base class names no container types');
		self::assertSame($bytes, $boxes[0]->toBinary() . $boxes[1]->toBinary());
	}

	public function testASubclassNamesItsOwnContainers(): void
	{
		$inner = $this->box('mvhd', 'header') . $this->box('trak', $this->box('tkhd', 'track'));
		$bytes = $this->box('moov', $inner) . $this->box('mdat', 'media');

		self::assertTrue(TestContainerBox::isContainerType('moov'));
		self::assertFalse(TestContainerBox::isContainerType('mdat'));

		$boxes = TestContainerBox::parseBoxes($bytes);
		self::assertCount(2, $boxes);
		$moov = $boxes[0];
		self::assertTrue($moov->getIsContainer());
		self::assertSame(['mvhd', 'trak'], array_map(fn ($b) => $b->getType(), $moov->getChildren()));
		self::assertSame('header', $moov->getChild('mvhd')?->getPayload());
		self::assertNull($moov->getChild('udta'));
		self::assertSame('track', $moov->getChild('trak')?->getChild('tkhd')?->getPayload());

		self::assertFalse($boxes[1]->getIsContainer());
		self::assertSame('media', $boxes[1]->getPayload());
		self::assertSame($bytes, $moov->toBinary() . $boxes[1]->toBinary());
	}

	public function testTheSameBytesReadFlatWithoutTheContainerNames(): void
	{
		$bytes = $this->box('moov', $this->box('mvhd', 'header'));
		$flat = TBMFFBox::parse($bytes);
		self::assertInstanceOf(TBMFFBox::class, $flat);
		self::assertFalse($flat->getIsContainer());
		self::assertSame([], $flat->getChildren());
		self::assertSame($this->box('mvhd', 'header'), $flat->getPayload());
		self::assertSame($bytes, $flat->toBinary());
	}

	public function testTheExtendedLengthFormIsKeptOnRewrite(): void
	{
		$bytes = $this->largeBox('free', 'padding');
		$box = TBMFFBox::parse($bytes);
		self::assertInstanceOf(TBMFFBox::class, $box);
		self::assertTrue($box->getUsesLargeSize());
		self::assertSame('padding', $box->getPayload());
		self::assertSame($bytes, $box->toBinary(), 'a 64-bit length is not re-encoded as a 32-bit one');
	}

	public function testTheRunToTheEndLengthFormIsKeptOnRewrite(): void
	{
		$bytes = pack('N', 0) . 'mdat' . 'everything that follows';
		$box = TBMFFBox::parse($bytes);
		self::assertInstanceOf(TBMFFBox::class, $box);
		self::assertTrue($box->getIsSizeToEnd());
		self::assertSame('everything that follows', $box->getPayload());
		self::assertSame($bytes, $box->toBinary());
	}

	public function testTheSizeFormCanBeChosenWhenAuthoring(): void
	{
		$box = new TBMFFBox('free', 'pad');
		self::assertFalse($box->getUsesLargeSize());
		self::assertFalse($box->getIsSizeToEnd());
		self::assertSame($this->box('free', 'pad'), $box->toBinary());

		$box->setUsesLargeSize(true);
		self::assertSame($this->largeBox('free', 'pad'), $box->toBinary());

		$box->setIsSizeToEnd(true);   // the zero size wins: it is the last box of the file
		self::assertSame(pack('N', 0) . 'free' . 'pad', $box->toBinary());

		$box->setIsSizeToEnd(false);
		$box->setUsesLargeSize(false);
		self::assertSame($this->box('free', 'pad'), $box->toBinary());
	}

	public function testAContainersTrailingBytesSurviveARewrite(): void
	{
		// Four bytes cannot be a box header, so they are kept as the remainder.
		$bytes = $this->box('moov', $this->box('mvhd', 'header') . 'tail');
		$moov = TestContainerBox::parse($bytes);
		self::assertInstanceOf(TestContainerBox::class, $moov);
		self::assertCount(1, $moov->getChildren());
		self::assertSame('tail', $moov->getRemainder());
		self::assertSame($bytes, $moov->toBinary());
		self::assertSame('', TestContainerBox::parse($this->box('mdat', 'x'))->getRemainder());
	}

	public function testEightZeroBytesAreNoBox(): void
	{
		// A length of none says the box runs to the end, and zeros where its type would be
		// say it is none: a run of zeros read as a box swallowed whatever followed it.  A
		// box of that type that states its length -- a tag of keyed metadata numbered zero
		// -- is a box of that type still.
		$zeros = str_repeat("\0", 8) . 'after';
		$found = [];
		foreach (['top' => $this->box('mvhd', 'header') . $zeros, 'nested' => $this->box('moov', $this->box('mvhd', 'header') . $zeros)] as $where => $bytes) {
			[$boxes, $remainder] = TestContainerBox::parseSequence($bytes);
			$held = $where === 'top' ? $boxes : $boxes[0]->getChildren();
			$found[$where] = [count($held), $where === 'top' ? $remainder : $boxes[0]->getRemainder(), TestContainerBox::countSequence($bytes), implode('', array_map(static fn (TBMFFBox $box): string => $box->toBinary(), $boxes)) . $remainder === $bytes];
		}
		self::assertSame(['top' => [1, $zeros, 1, true], 'nested' => [1, $zeros, 2, true]], $found);
		self::assertSame(["\0\0\0\0", "\0\0\0\0"], array_map(static fn (TBMFFBox $box): string => $box->getType(), TBMFFBox::parseBoxes($this->box("\0\0\0\0", 'zero') . $this->box("\0\0\0\0"))));
	}

	public function testUuidBoxesSplitTheirUserType(): void
	{
		$userType = "\xBE\x7A\xCF\xCB\x97\xA9\x42\xE8\x9C\x71\x99\x94\x91\xE3\xAF\xAC";
		$box = TBMFFBox::uuidBox($userType, '<x:xmpmeta/>');
		self::assertSame(TBMFFBox::UuidBox, $box->getType());
		self::assertSame($userType, $box->getUserType());
		self::assertSame('<x:xmpmeta/>', $box->getUserPayload());
		self::assertSame($userType . '<x:xmpmeta/>', $box->getPayload(), 'the payload is stored whole');

		$round = TBMFFBox::parse($box->toBinary());
		self::assertInstanceOf(TBMFFBox::class, $round);
		self::assertSame($userType, $round->getUserType());
		self::assertSame('<x:xmpmeta/>', $round->getUserPayload());

		// A short user type is padded, and a non-uuid box has none.
		self::assertSame(str_pad('short', 16, "\0"), TBMFFBox::uuidBox('short')->getUserType());
		self::assertNull((new TBMFFBox('free', 'x'))->getUserType());
		self::assertNull((new TBMFFBox('free', 'x'))->getUserPayload());
		self::assertNull((new TBMFFBox(TBMFFBox::UuidBox, 'too short'))->getUserType());
	}

	public function testNestingStopsAtTheDepthCap(): void
	{
		$inner = $this->box('tkhd', 'deep');
		for ($i = 0; $i <= TBMFFBox::MaxDepth; $i++) {
			$inner = $this->box('moov', $inner);
		}
		$box = TestContainerBox::parse($inner);
		self::assertInstanceOf(TestContainerBox::class, $box);
		for ($depth = 1; $depth < TBMFFBox::MaxDepth; $depth++) {
			$box = $box->getChildren()[0];
			self::assertTrue($box->getIsContainer(), "depth {$depth} should still nest");
		}
		// The next `moov` sits at the cap, so it is kept whole rather than walked.
		$deepest = $box->getChildren()[0];
		self::assertSame('moov', $deepest->getType());
		self::assertSame([], $deepest->getChildren());
		self::assertNotSame('', $deepest->getPayload());
		self::assertSame($inner, TestContainerBox::parse($inner)->toBinary());
	}

	public function testAccessors(): void
	{
		$box = new TBMFFBox();
		self::assertSame('    ', $box->getType(), 'a type is padded to four characters');
		$box->setType('verylong');
		self::assertSame('very', $box->getType(), 'and truncated to four');

		$box->setPayload('bytes');
		self::assertSame('bytes', $box->getPayload());

		$container = new TestContainerBox('moov');
		$container->addChild(new TestContainerBox('mvhd', 'one'));
		$container->addChild(new TestContainerBox('udta', 'two'));
		self::assertCount(2, $container->getChildren());

		$container->setChildren([3 => new TestContainerBox('mvhd', 'only')]);
		self::assertSame([0], array_keys($container->getChildren()), 'children are reindexed');
		self::assertSame('only', $container->getChildren()[0]->getPayload());
	}

	public function testAFullBoxContainerKeepsItsVersionAndFlags(): void
	{
		self::assertSame(4, TestContainerBox::fullBoxHeaderLength('meta'));
		self::assertSame(0, TestContainerBox::fullBoxHeaderLength('moov'));

		// Without the prefix the version and flags would be read as a box length and the
		// whole walk would desynchronize.
		$bytes = $this->box('meta', "\x00\x00\x00\x00" . $this->box('hdlr', 'pict') . $this->box('iloc', 'where'));
		$meta = TestContainerBox::parse($bytes);
		self::assertInstanceOf(TestContainerBox::class, $meta);
		self::assertSame(['hdlr', 'iloc'], array_map(fn ($b) => $b->getType(), $meta->getChildren()));
		self::assertSame("\x00\x00\x00\x00", $meta->getFullBoxHeader());
		self::assertSame($bytes, $meta->toBinary());

		$meta->setFullBoxHeader("\x01\x00\x00\x02");
		self::assertSame("\x01\x00\x00\x02", TestContainerBox::parse($meta->toBinary())?->getFullBoxHeader());

		// A plain container has none, and reads the same bytes quite differently.
		self::assertSame('', TestContainerBox::parse($this->box('moov', $this->box('mvhd', 'x')))?->getFullBoxHeader());
	}

	public function testTheRangeOfAPayloadLeftInItsSourceIsMadeOnceForWhatIsWrittenOverIt(): void
	{
		// Every question about the payload made the range again with every run written over
		// it: with thousands of runs, and a question for each, the square of them.
		$source = TStream::fromResource(TestIOHelper::dataResource('0123456789'), false);
		$box = TBMFFBox::deferred('mdat', new TSourceRange($source, 0, 10));
		$box->patchPayload([[2, 'AB']]);
		$range = $box->getPayloadRange();
		self::assertFalse($box->holdsData(2, 0));
		self::assertTrue($box->holdsData(2, 2));
		self::assertSame('1AB4', $box->readPayload(1, 4));
		self::assertSame($range, $box->getPayloadRange());

		// Whatever changes the payload is seen by the next.
		$state = $box->getState();
		$box->patchPayload([[6, 'CD']]);
		self::assertNotSame($range, $box->getPayloadRange());
		self::assertSame('01AB45CD89', $box->getPayload());
		$copy = clone $box;
		$copy->patchPayload([[0, 'E']]);
		self::assertSame(['E1AB45CD89', '01AB45CD89'], [$copy->getPayload(), $box->getPayload()]);
		$box->restoreState($state);
		self::assertSame('01AB456789', $box->getPayload());
		$box->setPayload('held');
		self::assertNull($box->getPayloadRange());
		self::assertSame('held', $box->getPayload());
	}

	public function testMalformedSequencesAreTolerated(): void
	{
		self::assertSame([], TBMFFBox::parseBoxes('tiny'));
		self::assertFalse(TBMFFBox::parse(''));
		self::assertSame([], TBMFFBox::parseBoxes(pack('N', 9999) . 'moov' . 'short'));
		self::assertSame([], TBMFFBox::parseBoxes(pack('N', 1) . 'moov' . pack('N', 0)));
		self::assertSame([], TBMFFBox::parseBoxes(pack('N', 4) . 'moov'), 'a length inside its own header stops the walk');
	}

	public function testBoxesReadFromAStream(): void
	{
		$bytes = $this->box('ftyp', 'JXL ');
		$stream = fopen('php://temp', 'r+b');
		fwrite($stream, $bytes);
		rewind($stream);
		$box = TBMFFBox::fromStream($stream);
		self::assertInstanceOf(TBMFFBox::class, $box);
		self::assertSame('JXL ', $box->getPayload());
		fclose($stream);
	}

	public function testABoxCutShortIsReadAsTheBoxItIs(): void
	{
		// The last box of a file that was cut off states more than there is of it.  The
		// walk leaves it among the bytes that are no box; a format that knows what it is
		// reads it as that box, with as much of its payload as there is.
		$bytes = pack('N', 4096) . 'mdat' . 'what there is';
		[$boxes, $remainder] = TBMFFBox::parseSequence($bytes);
		self::assertSame([], $boxes);
		self::assertSame($bytes, $remainder);

		$box = TBMFFBox::parseCutShort($bytes);
		self::assertSame('mdat', $box?->getType());
		self::assertSame('what there is', $box?->getPayload());
		self::assertTrue($box?->getIsCutShort());
		self::assertFalse($box?->getIsContainer());
		self::assertSame($bytes, $box?->toBinary(), 'it is written stating the length it stated');

		// The 64-bit form of the length is read the same way.
		$large = pack('N', 1) . 'mdat' . pack('J', 1 << 33) . 'what there is';
		$box = TBMFFBox::parseCutShort($large);
		self::assertTrue($box?->getUsesLargeSize());
		self::assertSame('what there is', $box?->getPayload());
		self::assertSame($large, $box?->toBinary());

		// Not the header of a box, a box that is whole, a length of none and one that is no length.
		self::assertNull(TBMFFBox::parseCutShort('mdat'));
		self::assertNull(TBMFFBox::parseCutShort($this->box('mdat', 'whole')));
		self::assertNull(TBMFFBox::parseCutShort(pack('N', 0) . 'mdat' . 'to the end'));
		self::assertNull(TBMFFBox::parseCutShort(pack('N', 1) . 'mdat' . 'short'));
		self::assertFalse(TBMFFBox::parseBoxes($this->box('mdat', 'whole'))[0]->getIsCutShort());
	}

	public function testOnlyTheLastBoxOfARunMayRunToTheEnd(): void
	{
		// A box written with a zero size takes everything after it for its payload when
		// the data is next read: each box but the last is made to state its length.
		$open = TBMFFBox::parseBoxes(pack('N', 0) . 'mdat' . 'payload')[0];
		$last = new TBMFFBox('free', 'x');
		$last->setIsSizeToEnd(true);
		$run = TBMFFBox::boundSequence([7 => $open, 9 => $last]);
		self::assertSame([0, 1], array_keys($run));
		self::assertFalse($open->getIsSizeToEnd());
		self::assertTrue($last->getIsSizeToEnd());
		self::assertSame($this->box('mdat', 'payload') . pack('N', 0) . 'freex', $run[0]->toBinary() . $run[1]->toBinary());

		// A box that is cut short cannot be given a length it does not have.
		$cut = TBMFFBox::parseCutShort(pack('N', 4096) . 'mdat' . 'what there is');
		self::assertSame([$open, $cut], TBMFFBox::boundSequence([$open, $cut]));
		$this->expectException(TIOException::class);
		$this->expectExceptionMessage('Nothing can be written after the mdat box: it is cut short, and states a length that takes in whatever follows it.');
		TBMFFBox::boundSequence([$cut, $open]);
	}

	public function testAContainerTooShortForItsVersionAndFlagsIsKeptAsItsBytes(): void
	{
		// Padded out to the four bytes it should open with, such a box grew on every
		// write, and whatever followed it in the file moved.
		$bytes = $this->box('moov', $this->box('meta', "\x01\x02") . $this->box('trak'));
		$moov = TestContainerBox::parseBoxes($bytes)[0];
		$meta = $moov->getChild('meta');
		self::assertFalse($meta?->getIsContainer());
		self::assertSame("\x01\x02", $meta?->getPayload());
		self::assertSame($bytes, $moov->toBinary());
	}

	public function testBoxesAreCountedAsAWalkMakesThemWithoutBeingMade(): void
	{
		// What a walk would make is counted before it is made, so that the boxes inside a
		// part of a file can be held to the ceiling of that file: every box, in the
		// containers a subclass names, down to the depth the walk stops at.
		$made = static function (array $boxes) use (&$made): int {
			$count = count($boxes);
			foreach ($boxes as $box) {
				$count += $made($box->getChildren());
			}
			return $count;
		};
		$deep = $this->box('tkhd', 'deep');
		for ($i = 0; $i <= TBMFFBox::MaxDepth; $i++) {
			$deep = $this->box('moov', $deep);
		}
		$sequences = [
			'nested' => $this->box('moov', $this->box('trak', $this->box('tkhd', 'a') . $this->largeBox('mdia', 'b')) . $this->box('free')) . $this->box('free') . 'tail',
			'a full box' => $this->box('meta', "\0\0\0\0" . $this->box('hdlr', 'h') . $this->box('free')),
			'a full box too short to hold a box' => $this->box('moov', $this->box('meta', "\x01\x02") . $this->box('trak')),
			'deeper than is walked' => $deep,
			'nothing' => '',
		];
		$counted = [];
		$expected = [];
		foreach ($sequences as $what => $bytes) {
			$counted[$what] = TestContainerBox::countSequence($bytes);
			$expected[$what] = $made(TestContainerBox::parseBoxes($bytes));
		}
		self::assertSame($expected, $counted);
		self::assertSame(['nested' => 6, 'a full box' => 3, 'a full box too short to hold a box' => 3, 'deeper than is walked' => TBMFFBox::MaxDepth + 1, 'nothing' => 0], $counted);

		// The base grammar names no containers, and a sequence that starts at a depth is
		// walked no deeper for it.
		self::assertSame(2, TBMFFBox::countSequence($sequences['nested']));
		self::assertSame(1, TestContainerBox::countSequence($this->box('moov', $this->box('trak')), TBMFFBox::MaxDepth));
	}

	public function testBoxesAreSteppedOverWhereTheyLie(): void
	{
		// A table of boxes is read in place, at the cost of the step and of no box.
		$bytes = 'head' . $this->box('one ', 'a') . $this->largeBox('two ', 'bb') . pack('N', 0) . 'thre' . 'ccc';
		$steps = iterator_to_array(TBMFFBox::scan($bytes, 4), false);
		self::assertSame([
			['one ', 4, 12, 13, false, false],
			['two ', 13, 29, 31, true, false],
			['thre', 31, 39, 42, false, true],
		], $steps);
		// It stops where the walk that makes boxes does: at a length that does not fit.
		self::assertSame([['one ', 4, 12, 13, false, false]], iterator_to_array(TBMFFBox::scan($bytes, 4, 30), false));
		self::assertSame([], iterator_to_array(TBMFFBox::scan(pack('N', 4) . 'tiny'), false));
		self::assertSame([], iterator_to_array(TBMFFBox::scan(pack('N', 1) . 'big ' . 'short'), false));

		// A container's trailing bytes can be set as they can be read.
		$moov = TestContainerBox::parseBoxes($this->box('moov', $this->box('trak') . 'tail'))[0];
		self::assertSame('tail', $moov->getRemainder());
		$moov->setRemainder('');
		self::assertSame($this->box('moov', $this->box('trak')), $moov->toBinary());
	}
}
