<?php

use Prado\Exceptions\TInvalidDataValueException;
use Prado\Exceptions\TIOException;
use Prado\IO\Compression\TGIFLZWCompressor;
use Prado\IO\Image\GIF\TGIFBlockType;
use Prado\IO\Image\GIF\TGIFExtension;
use Prado\IO\Image\GIF\TGIFFrame;
use Prado\IO\Image\TGIF;
use Prado\IO\Image\TConformanceCategory;
use Prado\IO\Image\TImageFile;
use Prado\IO\Image\TImageGraphics;
use Prado\IO\Image\TImageGraphicsMode;
use Prado\IO\Image\Meta\TXMP;
use Prado\IO\Image\TPrivacyCategory;

class TGIFTest extends PHPUnit\Framework\TestCase
{
	/** The four colors of the global table: red, green, blue, white. */
	private const GlobalTable = "\xff\x00\x00\x00\xff\x00\x00\x00\xff\xff\xff\xff";

	/** A distinct four-color local table. */
	private const LocalTable = "\x11\x22\x33\x44\x55\x66\x77\x88\x99\xaa\xbb\xcc";

	/**
	 * Frames pixel indexes into a minimum-code-size byte plus LZW sub-blocks.
	 * @param string $indexes
	 * @param int $minCodeSize
	 */
	private function lzwBlocks(string $indexes, int $minCodeSize): string
	{
		$out = chr($minCodeSize);
		foreach (str_split(TGIFLZWCompressor::compress($indexes, $minCodeSize), 255) as $block) {
			$out .= chr(strlen($block)) . $block;
		}
		return $out . "\x00";
	}

	/**
	 * Builds a GIF89a exercising the whole standard: a global table, a loop block, a
	 * private application extension, a comment, two frames with graphic control
	 * extensions, an interlaced first frame, and a local table plus sub-rectangle on
	 * the second.
	 */
	private function richGif(): string
	{
		$gif = TGIF::Signature89a . pack('vv', 4, 1) . chr(0x80 | 0x01) . chr(2) . chr(0) . self::GlobalTable;
		$gif .= "\x21\xff\x0bNETSCAPE2.0\x03\x01" . pack('v', 7) . "\x00";
		$gif .= "\x21\xff\x0b" . TGIF::XmpIdentity . chr(4) . 'xmp!' . "\x00";
		$gif .= "\x21\xfe" . chr(11) . 'prado-image' . "\x00";
		// Frame 1: 50cs delay, restore-background disposal, transparent index 3, interlaced.
		$gif .= "\x21\xf9\x04" . chr((2 << 2) | 0x01) . pack('v', 50) . chr(3) . "\x00";
		$gif .= "\x2c" . pack('vvvv', 0, 0, 4, 1) . chr(0x40) . $this->lzwBlocks("\x00\x01\x02\x03", 2);
		// Frame 2: 10cs delay, do-not-dispose, local color table, sub-rectangle at +1+0.
		$gif .= "\x21\xf9\x04" . chr(1 << 2) . pack('v', 10) . chr(0) . "\x00";
		$gif .= "\x2c" . pack('vvvv', 1, 0, 2, 1) . chr(0x80 | 0x01) . self::LocalTable . $this->lzwBlocks("\x03\x02", 2);
		return $gif . chr(TGIFBlockType::Trailer);
	}

	/** Generates a paletted GIF in memory with GD. */
	private function gdGif(int $width = 6, int $height = 4): string
	{
		$im = imagecreate($width, $height);
		$colors = [
			imagecolorallocate($im, 255, 0, 0),
			imagecolorallocate($im, 0, 255, 0),
			imagecolorallocate($im, 0, 0, 255),
		];
		for ($y = 0; $y < $height; $y++) {
			for ($x = 0; $x < $width; $x++) {
				imagesetpixel($im, $x, $y, $colors[($x + $y) % 3]);
			}
		}
		ob_start();
		imagegif($im);
		return ob_get_clean();
	}

	/**
	 * Returns the Image Descriptor's packed field: the byte after the separator and the
	 * four geometry words, past the fixed eight bytes of a Graphic Control Extension.
	 * @param TGIFFrame $frame
	 */
	private function packedField(TGIFFrame $frame): int
	{
		$binary = $frame->toBinary();
		$at = $frame->getHasGraphicControl() ? 8 : 0;
		self::assertSame(chr(TGIFBlockType::ImageSeparator), $binary[$at]);
		return ord($binary[$at + 9]);
	}

	//
	// ─── Parsing and byte faithfulness ───────────────────────────────────────
	//

	public function testParsesEveryPartOfTheStandard()
	{
		$gif = TGIF::fromString($this->richGif());

		self::assertSame('GIF', $gif->getFormat());
		self::assertSame(TGIF::Signature89a, $gif->getVersion());
		self::assertSame(4, $gif->getWidth());
		self::assertSame(1, $gif->getHeight());
		self::assertSame(2, $gif->getBackgroundIndex());
		self::assertSame(0, $gif->getAspectRatio());
		self::assertSame(self::GlobalTable, $gif->getGlobalColorTable());
		self::assertSame(7, $gif->getLoopCount());
		self::assertSame(['prado-image'], $gif->getComments());
		self::assertSame(2, $gif->getFrameCount());
		self::assertTrue($gif->getIsAnimated());
	}

	public function testFrameFieldsAreParsed()
	{
		$gif = TGIF::fromString($this->richGif());

		$first = $gif->getFrame(0);
		self::assertSame([0, 0, 4, 1], [$first->getLeft(), $first->getTop(), $first->getWidth(), $first->getHeight()]);
		self::assertTrue($first->getHasGraphicControl());
		self::assertSame(50, $first->getDelayTime());
		self::assertSame(TGIFFrame::DisposalRestoreBackground, $first->getDisposalMethod());
		self::assertSame(3, $first->getTransparentIndex());
		self::assertFalse($first->getUserInput());
		self::assertTrue($first->getInterlaced());
		self::assertFalse($first->getHasLocalColorTable());
		self::assertSame("\x00\x01\x02\x03", $first->getPixels());

		$second = $gif->getFrame(1);
		self::assertSame([1, 0, 2, 1], [$second->getLeft(), $second->getTop(), $second->getWidth(), $second->getHeight()]);
		self::assertSame(10, $second->getDelayTime());
		self::assertSame(TGIFFrame::DisposalNone, $second->getDisposalMethod());
		self::assertNull($second->getTransparentIndex());
		self::assertFalse($second->getInterlaced());
		self::assertTrue($second->getHasLocalColorTable());
		self::assertSame(self::LocalTable, $second->getLocalColorTable());
		self::assertSame("\x03\x02", $second->getPixels());

		self::assertNull($gif->getFrame(2));
	}

	public function testRoundTripIsByteFaithful()
	{
		$source = $this->richGif();
		self::assertSame($source, TGIF::fromString($source)->toBinary());

		// And stable across repeated cycles.
		$once = TGIF::fromString($source)->toBinary();
		self::assertSame($once, TGIF::fromString($once)->toBinary());
	}

	public function testGdWrittenGifRoundTripsByteFaithfully()
	{
		$bytes = $this->gdGif();
		$gif = TGIF::fromString($bytes);
		self::assertSame(6, $gif->getWidth());
		self::assertSame(4, $gif->getHeight());
		self::assertSame(1, $gif->getFrameCount());
		self::assertSame($bytes, $gif->toBinary());
	}

	public function testGif87aRoundTrips()
	{
		$bytes = TGIF::Signature87a . substr($this->gdGif(4, 4), 6);
		$gif = TGIF::fromString($bytes);
		self::assertSame(TGIF::Signature87a, $gif->getVersion());
		self::assertNull($gif->getLoopCount());
		self::assertSame($bytes, $gif->toBinary());
	}

	public function testTrailingBytesAfterTheTrailerArePreserved()
	{
		$bytes = $this->gdGif() . 'JUNKJUNK';
		self::assertSame($bytes, TGIF::fromString($bytes)->toBinary());
	}

	public function testTrailingBytesCanBeRemoved()
	{
		$gif = TGIF::fromString($this->gdGif() . 'JUNKJUNK');
		self::assertSame('JUNKJUNK', $gif->getTrailingData());
		self::assertTrue($gif->removeTrailingData());
		self::assertSame($this->gdGif(), $gif->toBinary());
		self::assertSame('', $gif->getTrailingData());
		self::assertFalse($gif->removeTrailingData(), 'nothing left to remove');
	}

	public function testSubBlockFramingIsPreserved()
	{
		// A comment deliberately split at an unusual boundary must be re-emitted
		// with the same split, not re-packed.
		$split = "\x21\xfe" . chr(3) . 'abc' . chr(2) . 'de' . "\x00";
		$bytes = substr($this->richGif(), 0, -1) . $split . chr(TGIFBlockType::Trailer);
		$gif = TGIF::fromString($bytes);
		self::assertContains('abcde', $gif->getComments());
		self::assertSame($bytes, $gif->toBinary());
	}

	//
	// ─── Application extensions ──────────────────────────────────────────────
	//

	public function testApplicationIdentityCaseIsPreserved()
	{
		$gif = TGIF::fromString($this->richGif());
		// The metadata identities are case-sensitive and must survive verbatim.
		$xmp = $gif->getApplicationExtension(TGIF::XmpIdentity);
		self::assertNotNull($xmp);
		self::assertSame('XMP DataXMP', $xmp->getApplicationIdentifier());
		self::assertSame('xmp!', $xmp->getApplicationData());
		self::assertNull($gif->getApplicationExtension('xmp dataxmp'));
		self::assertNull($gif->getApplicationExtension(TGIF::ICCIdentity));

		self::assertStringContainsString('XMP DataXMP', $gif->toBinary());
	}

	public function testExtensionAccessors()
	{
		$gif = TGIF::fromString($this->richGif());
		self::assertCount(3, $gif->getExtensions());
		self::assertCount(2, $gif->getExtensions(TGIFBlockType::ApplicationLabel));
		self::assertCount(1, $gif->getExtensions(TGIFBlockType::CommentLabel));
		self::assertCount(0, $gif->getExtensions(TGIFBlockType::PlainTextLabel));

		$comment = $gif->getExtensions(TGIFBlockType::CommentLabel)[0];
		self::assertFalse($comment->getIsApplication());
		self::assertNull($comment->getApplicationIdentifier());
		self::assertSame('', $comment->getApplicationData());
	}

	public function testExtensionDataSplitsAtTheSubBlockMaximum()
	{
		$extension = TGIFExtension::comment(str_repeat('x', 600));
		self::assertCount(3, $extension->getSubBlocks());
		self::assertSame([255, 255, 90], array_map('strlen', $extension->getSubBlocks()));
		self::assertSame(str_repeat('x', 600), $extension->getData());

		$empty = new TGIFExtension(TGIFBlockType::CommentLabel);
		$empty->setData('');
		self::assertSame([], $empty->getSubBlocks());
		self::assertSame("\x21\xfe\x00", $empty->toBinary());
	}

	public function testAddCommentAndPlainTextSurviveARoundTrip()
	{
		$gif = TGIF::fromString($this->gdGif());
		$gif->addComment('written by prado-image');
		$gif->addExtension(new TGIFExtension(TGIFBlockType::PlainTextLabel, ["\x00" . str_repeat("\x01", 11)]));

		$reread = TGIF::fromString($gif->toBinary());
		self::assertSame(['written by prado-image'], $reread->getComments());
		self::assertCount(1, $reread->getExtensions(TGIFBlockType::PlainTextLabel));
	}

	//
	// ─── Loop count ──────────────────────────────────────────────────────────
	//

	public function testLoopCountReadWriteAndRemove()
	{
		$gif = TGIF::fromString($this->gdGif());
		self::assertNull($gif->getLoopCount());

		$gif->setLoopCount(0);            // forever
		self::assertSame(0, $gif->getLoopCount());
		$reread = TGIF::fromString($gif->toBinary());
		self::assertSame(0, $reread->getLoopCount());
		// The loop block must precede the first frame.
		$blocks = $reread->getBlocks();
		self::assertInstanceOf(TGIFExtension::class, $blocks[0]);
		self::assertSame(TGIF::NetscapeIdentity, $blocks[0]->getApplicationIdentifier());

		$reread->setLoopCount(12);
		self::assertSame(12, $reread->getLoopCount());
		self::assertCount(1, $reread->getExtensions(TGIFBlockType::ApplicationLabel));

		$reread->setLoopCount(null);
		self::assertNull($reread->getLoopCount());
		self::assertCount(0, $reread->getExtensions(TGIFBlockType::ApplicationLabel));
		self::assertNull(TGIF::fromString($reread->toBinary())->getLoopCount());
	}

	public function testLoopCountEditKeepsTheExistingBlockPosition()
	{
		$gif = TGIF::fromString($this->richGif());
		$gif->setLoopCount(1);
		$reread = TGIF::fromString($gif->toBinary());
		self::assertSame(1, $reread->getLoopCount());
		self::assertCount(2, $reread->getExtensions(TGIFBlockType::ApplicationLabel));
	}

	public function testTruncatedLoopBlockReadsAsNoLoopCountAndIsKeptAsWritten()
	{
		// The sub-block is a 1-byte id then a 16-bit count; a writer that emitted only the
		// id leaves no count to read.  The block itself is another writer's data, so it is
		// preserved rather than repaired or dropped.
		$gif = TGIF::fromString($this->gdGif());
		$gif->addExtension(TGIFExtension::application(TGIF::NetscapeIdentity, "\x01"));
		self::assertNull($gif->getLoopCount());

		$reread = TGIF::fromString($gif->toBinary());
		self::assertNull($reread->getLoopCount());
		self::assertSame("\x01", $reread->getApplicationExtension(TGIF::NetscapeIdentity)?->getApplicationData());

		// A whole block in the same place does have a count.
		$reread->setLoopCount(4);
		self::assertSame(4, $reread->getLoopCount());
		self::assertCount(1, $reread->getExtensions(TGIFBlockType::ApplicationLabel));
	}

	public function testTheLoopCountIsTheOneDecodersShow()
	{
		$netscape = TGIF::NetscapeIdentity;
		$count = static fn (int $loops): string => "\x01" . pack('v', $loops);
		$buffer = "\x02\x00\x10\x00\x00";
		$files = [
			// The count in a sub-block of its own, after a buffer size or a block cut short.
			'after a buffer size' => $this->application($netscape, $buffer, $count(3)),
			'after a count cut short' => $this->application($netscape, "\x01\x05", $count(3)),
			'in a longer block' => $this->application($netscape, $count(3) . 'more'),
			// ImageMagick and ImageIO show the last of several and read ANIMEXTS1.0 not at all.
			'of two' => $this->application($netscape, $count(9)) . $this->application($netscape, $count(3)),
			'of two, the first with a buffer size' => $this->application($netscape, $count(3), $buffer) . $this->application($netscape, $count(3)),
			'the last with no count' => $this->application($netscape, $count(3)) . $this->application($netscape, $buffer),
			'ahead of the other name' => $this->application($netscape, $count(3)) . $this->application('ANIMEXTS1.0', $count(9)),
			'by the other name' => $this->application($netscape, $buffer) . $this->application('ANIMEXTS1.0', $count(3)),
			'by the other name alone' => $this->application('ANIMEXTS1.0', $buffer, $count(3)),
			'by the other name, beside one of nothing' => $this->application($netscape, 'more') . $this->application('ANIMEXTS1.0', $count(3)),
			'twice in one' => $this->application($netscape, $count(3), $count(9)),
			// None states one.
			'none' => $this->application($netscape, $buffer),
			'a block split in two' => $this->application($netscape, "\x01", "\x05\x00"),
		];
		$read = [];
		$kept = [];
		$set = [];
		foreach ($files as $what => $blocks) {
			$gif = TGIF::fromString($this->file($blocks . $this->image()));
			$read[$what] = $gif->getLoopCount();
			// A scrub keeps the one count that was read, and no other statement of it.
			$gif->clearPrivateData();
			$kept[$what] = count($gif->getExtensions(TGIFBlockType::ApplicationLabel));
			self::assertSame([$read[$what], 0], [$gif->getLoopCount(), $gif->clearPrivateData()], $what);
			// Set, no extension states another, the last NETSCAPE2.0 one states it ahead of
			// all else, where ImageIO reads it, and again after a buffer size, where
			// ImageMagick does; and what else they hold is as it was.
			$gif = TGIF::fromString($this->file($blocks . $this->image()));
			$gif->setLoopCount(7);
			$set[$what] = array_map(static fn (TGIFExtension $extension): string => bin2hex($extension->getApplicationData()), $gif->getExtensions(TGIFBlockType::ApplicationLabel));
			self::assertSame(7, TGIF::fromString($gif->toBinary())->getLoopCount(), $what);
			// Set again, it is what the file states already, and nothing changes.
			$bytes = $gif->toBinary();
			$gif->setLoopCount(7);
			self::assertSame($bytes, $gif->toBinary(), $what);
			// And removed, none is left to say anything of it.
			$gif->setLoopCount(null);
			self::assertSame($this->file($this->image()), $gif->toBinary(), $what);
		}
		self::assertSame(['after a buffer size' => 3, 'after a count cut short' => 3, 'in a longer block' => 3, 'of two' => 3, 'of two, the first with a buffer size' => 3, 'the last with no count' => 3, 'ahead of the other name' => 3, 'by the other name' => 3, 'by the other name alone' => 3, 'by the other name, beside one of nothing' => 3, 'twice in one' => 3, 'none' => null, 'a block split in two' => null], $read);
		self::assertSame([
			'after a buffer size' => ['0107000200100000010700'],
			'after a count cut short' => ['0107000105'],
			'in a longer block' => ['010700' . bin2hex('more')],
			'of two' => ['010700', '010700'],
			'of two, the first with a buffer size' => ['0107000200100000', '010700'],
			'the last with no count' => ['010700', '0107000200100000010700'],
			'ahead of the other name' => ['010700', '010700'],
			'by the other name' => ['0107000200100000010700', '010700'],
			'by the other name alone' => ['0200100000010700', '010700'],
			'by the other name, beside one of nothing' => ['010700' . bin2hex('more'), '010700'],
			'twice in one' => ['010700010700'],
			'none' => ['0107000200100000010700'],
			'a block split in two' => ['010700010500'],
		], $set);
		// The buffer size ImageIO takes for a count stays beside a count it does not read:
		// without it the animation would play once there.
		self::assertSame(['by the other name' => 2], array_filter($kept, static fn (int $extensions): bool => $extensions !== 1));
	}

	public function testALoopCountStatedAgainAfterTheBufferSizeIsKeptByAScrubAndAnotherIsNot()
	{
		$count = static fn (int $loops): string => "\x01" . pack('v', $loops);
		$buffer = "\x02\x00\x10\x00\x00";
		$again = [$count(3), $buffer, $count(3)];
		// What the file holds, how much of it is more than the loop, and what a scrub leaves.
		$cases = [
			'the count again' => [$again, 0, $again],
			'more after it' => [[$count(3), $buffer, $count(3) . 'SECRET'], 6, $again],
			'and once more' => [[...$again, $count(3)], 3, $again],
			'another count' => [[$count(3), $buffer, $count(9)], 3, [$count(3), $buffer]],
			'the count again before the buffer size' => [[$count(3), $count(3), $buffer], 3, [$count(3), $buffer]],
			'the count again and no buffer size' => [[$count(3), $count(3)], 3, [$count(3)]],
		];
		$expected = [];
		$found = [];
		foreach ($cases as $what => [$blocks, $excess, $left]) {
			$gif = TGIF::fromString($this->file($this->application(TGIF::NetscapeIdentity, ...$blocks) . $this->image()));
			$expected[$what] = [$excess, (int) ($excess > 0), 3, $this->file($this->application(TGIF::NetscapeIdentity, ...$left) . $this->image())];
			$report = $gif->getUnreadData()['loop extensions holding more than the loop'] ?? '1 extension, 0 bytes: ';
			$found[$what] = [(int) substr($report, 13), $gif->clearPrivateData(), $gif->getLoopCount(), $gif->toBinary()];
		}
		self::assertSame($expected, $found);

		// A scrub takes nothing of a count that was set.
		$gif = TGIF::fromString($this->file($this->application(TGIF::NetscapeIdentity, ...$cases['another count'][0]) . $this->image()));
		$gif->setLoopCount(5);
		self::assertSame([0, $this->file($this->application(TGIF::NetscapeIdentity, $count(5), $buffer, $count(5)) . $this->image())], [$gif->clearPrivateData(), $gif->toBinary()]);
	}

	public function testAScrubKeepsTheLastBufferSizeBesideACountOfTheOtherName()
	{
		// ImageIO reads the last NETSCAPE2.0 extension, so of two it is that one that stays.
		$last = $this->application(TGIF::NetscapeIdentity, "\x02\x00\x20\x00\x00");
		$count = $this->application('ANIMEXTS1.0', "\x01\x03\x00");
		$gif = TGIF::fromString($this->file($this->application(TGIF::NetscapeIdentity, "\x02\x00\x10\x00\x00") . $last . $count . $this->image()));
		self::assertSame(1, $gif->clearPrivateData());
		self::assertSame($this->file($last . $count . $this->image()), $gif->toBinary());
	}

	public function testALoopCountInALongerBlockIsKeptByAScrubAndTheRestCut()
	{
		// The count is read from a sub-block that begins as one, so a scrub that dropped the
		// sub-block for its length would have an animation that loops play once.
		$gif = TGIF::fromString($this->file($this->application(TGIF::NetscapeIdentity, "\x01\x03\x00SECRET") . $this->image()));
		self::assertStringStartsWith('1 extension, 6 bytes: ', $gif->getUnreadData()['loop extensions holding more than the loop']);
		self::assertSame(1, $gif->clearPrivateData());
		self::assertSame($this->file($this->application(TGIF::NetscapeIdentity, "\x01\x03\x00") . $this->image()), $gif->toBinary());
	}

	//
	// ─── Privacy ─────────────────────────────────────────────────────────────
	//

	public function testCommentsAreRemovedOnlyByTheDescriptionCategory()
	{
		// A comment is free text, so it goes under Description; a scrub of any other
		// category leaves the GIF's own carrier alone rather than emptying it.
		$gif = TGIF::fromString($this->richGif());
		self::assertSame(['prado-image'], $gif->getComments());

		self::assertSame(0, $gif->clearPrivateData(TPrivacyCategory::Location | TPrivacyCategory::Author));
		self::assertSame(['prado-image'], $gif->getComments());
		self::assertSame($this->richGif(), $gif->toBinary());

		self::assertSame(1, $gif->clearPrivateData(TPrivacyCategory::Description));
		self::assertSame([], $gif->getComments());
		// Only the comment went: the frames, their controls, and the other extensions stay.
		self::assertSame(2, $gif->getFrameCount());
		self::assertSame(7, $gif->getLoopCount());
		self::assertNotNull($gif->getXmpText());
	}

	//
	// ─── Pixels and interlacing ──────────────────────────────────────────────
	//

	public function testInterlaceHelpersAreInverse()
	{
		$rows = '';
		for ($y = 0; $y < 9; $y++) {
			$rows .= str_repeat(chr($y), 3);
		}
		$woven = TGIFFrame::interlace($rows, 3, 9);
		self::assertNotSame($rows, $woven);
		self::assertSame($rows, TGIFFrame::deinterlace($woven, 3, 9));
		// Pass one is rows 0 and 8, so the woven data starts with row 0 then row 8.
		self::assertSame(str_repeat(chr(0), 3) . str_repeat(chr(8), 3), substr($woven, 0, 6));
	}

	public function testInterlacingAnEmptyFrameLeavesTheDataAlone()
	{
		// A frame with no rows or no columns has no pass structure to weave: the four-pass
		// loop would silently drop the data, so both helpers hand it back untouched.
		self::assertSame('abc', TGIFFrame::interlace('abc', 0, 4));
		self::assertSame('abc', TGIFFrame::interlace('abc', 4, 0));
		self::assertSame('abc', TGIFFrame::deinterlace('abc', 0, 4));
		self::assertSame('abc', TGIFFrame::deinterlace('abc', 4, 0));
		self::assertSame('', TGIFFrame::interlace('', 0, 0));
		self::assertSame('', TGIFFrame::deinterlace('', 0, 0));
	}

	public function testFlippingInterlacePreservesPixels()
	{
		$gif = TGIF::fromString($this->gdGif(8, 8));
		$frame = $gif->getFrame(0);
		$before = $frame->getPixels();

		$frame->setInterlaced(true);
		self::assertTrue($frame->getInterlaced());
		self::assertSame($before, $frame->getPixels());

		$frame->setInterlaced(false);
		self::assertSame($before, $frame->getPixels());

		// Setting the same value again is a no-op.
		$frame->setInterlaced(false);
		self::assertSame($before, $frame->getPixels());
	}

	public function testPixelEditRoundTrips()
	{
		$gif = TGIF::fromString($this->gdGif());
		$frame = $gif->getFrame(0);
		$flooded = str_repeat(chr(1), $frame->getWidth() * $frame->getHeight());
		$frame->setPixels($flooded);

		$reread = TGIF::fromString($gif->toBinary());
		self::assertSame($flooded, $reread->getFrame(0)->getPixels());
	}

	public function testMinCodeSizeRisesToFitTheIndexes()
	{
		$frame = new TGIFFrame();
		$frame->setWidth(4);
		$frame->setHeight(1);
		self::assertSame(8, $frame->getMinCodeSize());

		$frame->setMinCodeSize(2);
		// Index 9 needs four bits, so the code size is raised rather than failing.
		$frame->setPixels("\x00\x09\x02\x03");
		self::assertSame(4, $frame->getMinCodeSize());
		self::assertSame("\x00\x09\x02\x03", $frame->getPixels());

		self::assertSame(2, TGIFFrame::minCodeSizeForPixels("\x00\x01\x03"));
		self::assertSame(3, TGIFFrame::minCodeSizeForPixels("\x00\x04"));
		self::assertSame(8, TGIFFrame::minCodeSizeForPixels("\xff"));
		self::assertSame(2, TGIFFrame::minCodeSizeForPixels(''));
	}

	public function testExplicitMinCodeSizeTooSmallIsRejected()
	{
		$frame = new TGIFFrame();
		$frame->setWidth(2);
		$frame->setHeight(1);
		self::expectException(TInvalidDataValueException::class);
		$frame->setPixels("\x00\x09", 2);
	}

	public function testExplicitMinCodeSizeAboveWhatTheIndexesNeedIsKept()
	{
		// A code size wider than the indexes require is legal — it is the palette's size,
		// not the pixels' — so an explicit one is stored as given rather than shrunk.
		$gif = TGIF::fromString($this->gdGif(4, 2));
		$frame = $gif->getFrame(0);
		$pixels = str_repeat("\x01\x00", 4);
		$frame->setPixels($pixels, 7);
		self::assertSame(7, $frame->getMinCodeSize());

		$reread = TGIF::fromString($gif->toBinary());
		self::assertSame(7, $reread->getFrame(0)->getMinCodeSize());
		self::assertSame($pixels, $reread->getFrame(0)->getPixels());
	}

	public function testPixelCountMustMatchTheFrame()
	{
		$frame = new TGIFFrame();
		$frame->setWidth(4);
		$frame->setHeight(2);
		self::expectException(TInvalidDataValueException::class);
		$frame->setPixels("\x00\x01");
	}

	public function testShortAndLongLzwDataAreNormalizedToTheFrameSize()
	{
		$frame = new TGIFFrame();
		$frame->setWidth(4);
		$frame->setHeight(1);
		$frame->setMinCodeSize(2);
		// Six pixels of data in a four-pixel frame is truncated...
		$frame->setLzwData(TGIFLZWCompressor::compress("\x01\x02\x03\x00\x01\x02", 2));
		self::assertSame("\x01\x02\x03\x00", $frame->getPixels());
		// ...and two pixels of data is zero-filled.
		$frame->setLzwData(TGIFLZWCompressor::compress("\x01\x02", 2));
		self::assertSame("\x01\x02\x00\x00", $frame->getPixels());
	}

	public function testSubBlocksOfAnyLengthAreWrittenAsSubBlocksThatFit()
	{
		// A caller may hand the data over in pieces of its own.  One longer than a sub-block
		// may be is written as several, and an empty one -- which would read as the
		// terminator in the middle of the data -- is not kept.
		$frame = new TGIFFrame();
		$frame->setWidth(2);
		$frame->setHeight(1);
		$frame->setMinCodeSize(2);
		$frame->setDataSubBlocks([str_repeat('x', 300), '', 'yz']);

		self::assertSame([str_repeat('x', 300), 'yz'], $frame->getDataSubBlocks());
		self::assertStringEndsWith("\xFF" . str_repeat('x', 255) . "\x2D" . str_repeat('x', 45) . "\x02yz\x00", $frame->toBinary());
		self::assertSame(implode('', $frame->toParts()), $frame->toBinary());
	}

	public function testEmptyLzwDataLeavesNoSubBlocks()
	{
		$frame = new TGIFFrame();
		$frame->setWidth(2);
		$frame->setHeight(1);
		$frame->setMinCodeSize(2);
		$frame->setPixels("\x01\x02");
		self::assertNotSame([], $frame->getDataSubBlocks());

		// Emptying the data writes no sub-block at all, not a zero-length one — a
		// zero-length sub-block is the terminator, so an empty block would end the chain
		// twice.
		$frame->setLzwData('');
		self::assertSame([], $frame->getDataSubBlocks());
		self::assertSame('', $frame->getLzwData());
		$binary = $frame->toBinary();
		self::assertSame(chr(2) . "\x00", substr($binary, -2));
		self::assertSame(12, strlen($binary));   // separator, geometry, packed, code size, terminator

		// The frame still reports its declared pixel count, zero-filled.
		self::assertSame("\x00\x00", $frame->getPixels());
	}

	//
	// ─── Color tables ────────────────────────────────────────────────────────
	//

	public function testColorTablesArePaddedToAPowerOfTwo()
	{
		// Three colors pad to four entries.
		$frame = new TGIFFrame();
		$frame->setLocalColorTable("\x01\x02\x03\x04\x05\x06\x07\x08\x09");
		self::assertSame(12, strlen($frame->getLocalColorTable()));
		self::assertSame("\x00\x00\x00", substr($frame->getLocalColorTable(), 9, 3));
		self::assertSame(1, TGIFFrame::tableSizeBits($frame->getLocalColorTable()));

		self::assertSame(0, TGIFFrame::tableSizeBits(str_repeat("\0", 6)));      // 2 colors
		self::assertSame(7, TGIFFrame::tableSizeBits(str_repeat("\0", 768)));    // 256 colors
		// Four colors need two bits, eight need three; GIF never goes below two.
		self::assertSame(2, TGIFFrame::minCodeSizeFor(str_repeat("\0", 12)));
		self::assertSame(2, TGIFFrame::minCodeSizeFor(str_repeat("\0", 6)));
		self::assertSame(3, TGIFFrame::minCodeSizeFor(str_repeat("\0", 24)));
		self::assertSame(8, TGIFFrame::minCodeSizeFor(str_repeat("\0", 768)));
		self::assertSame(8, TGIFFrame::minCodeSizeFor(null));
	}

	public function testMalformedColorTablesAreRejected()
	{
		$frame = new TGIFFrame();
		self::expectException(TInvalidDataValueException::class);
		$frame->setLocalColorTable("\x01\x02");    // not whole triplets
	}

	public function testOversizedColorTableIsRejected()
	{
		$gif = TGIF::fromString($this->gdGif());
		self::expectException(TInvalidDataValueException::class);
		$gif->setGlobalColorTable(str_repeat("\0", 3 * 257));
	}

	public function testGlobalColorTableCanBeClearedAndSet()
	{
		$gif = TGIF::fromString($this->gdGif());
		self::assertNotNull($gif->getGlobalColorTable());
		$gif->setGlobalColorTable(null);
		self::assertNull($gif->getGlobalColorTable());
		// With no global table the packed field drops its flag.
		self::assertSame(0, ord($gif->toBinary()[10]) & 0x80);

		$gif->setGlobalColorTable(self::GlobalTable);
		self::assertSame(self::GlobalTable, TGIF::fromString($gif->toBinary())->getGlobalColorTable());
	}

	public function testClearingALocalColorTableSendsTheFrameBackToTheGlobalOne()
	{
		$gif = TGIF::fromString($this->richGif());
		$frame = $gif->getFrame(1);
		self::assertTrue($frame->getHasLocalColorTable());
		$withTable = strlen($frame->toBinary());

		$frame->setLocalColorTable(null);
		self::assertNull($frame->getLocalColorTable());
		self::assertFalse($frame->getHasLocalColorTable());

		// The descriptor drops the local-table flag and its size bits with the table.
		self::assertSame(0, $this->packedField($frame) & 0x87);
		self::assertSame($withTable - strlen(self::LocalTable), strlen($frame->toBinary()));

		// So the frame now renders against the file's global table.
		self::assertSame(self::GlobalTable, $gif->getFramePalette(1));
		$reread = TGIF::fromString($gif->toBinary());
		self::assertFalse($reread->getFrame(1)->getHasLocalColorTable());
		self::assertSame("\x03\x02", $reread->getFrame(1)->getPixels());
	}

	public function testSortedLocalColorTableFlagIsWrittenAndRead()
	{
		$gif = TGIF::fromString($this->richGif());
		$frame = $gif->getFrame(1);
		self::assertFalse($frame->getSorted());
		self::assertSame(0, $this->packedField($frame) & 0x20);

		// The sort flag says the table is ordered by importance; it is the writer's claim
		// about its own table, so it must survive the trip rather than being normalized.
		$frame->setSorted(true);
		self::assertSame(0x20, $this->packedField($frame) & 0x20);

		$reread = TGIF::fromString($gif->toBinary());
		self::assertTrue($reread->getFrame(1)->getSorted());
		self::assertSame(self::LocalTable, $reread->getFrame(1)->getLocalColorTable());
	}

	//
	// ─── Frame collection ────────────────────────────────────────────────────
	//

	public function testFramesCanBeAddedAndRemoved()
	{
		$gif = TGIF::fromString($this->richGif());
		self::assertSame(2, $gif->getFrameCount());

		$frame = new TGIFFrame();
		$frame->setWidth(4);
		$frame->setHeight(1);
		$frame->setDelayTime(5);
		$frame->setPixels("\x01\x01\x01\x01");
		$gif->addFrame($frame);
		self::assertSame(3, $gif->getFrameCount());

		$reread = TGIF::fromString($gif->toBinary());
		self::assertSame(3, $reread->getFrameCount());
		self::assertSame(5, $reread->getFrame(2)->getDelayTime());

		self::assertTrue($reread->removeFrame(1));
		self::assertSame(2, $reread->getFrameCount());
		// The remaining frames keep their order and their extensions survive.
		self::assertSame(50, $reread->getFrame(0)->getDelayTime());
		self::assertSame(5, $reread->getFrame(1)->getDelayTime());
		self::assertSame(['prado-image'], $reread->getComments());
		self::assertFalse($reread->removeFrame(9));
	}

	public function testGraphicControlIsImpliedByItsFields()
	{
		$frame = new TGIFFrame();
		self::assertFalse($frame->getHasGraphicControl());

		$frame->setDelayTime(10);
		self::assertTrue($frame->getHasGraphicControl());

		$other = new TGIFFrame();
		$other->setTransparentIndex(4);
		self::assertTrue($other->getHasGraphicControl());

		$third = new TGIFFrame();
		$third->setDisposalMethod(TGIFFrame::DisposalRestorePrevious);
		self::assertTrue($third->getHasGraphicControl());

		$fourth = new TGIFFrame();
		$fourth->setUserInput(true);
		self::assertTrue($fourth->getHasGraphicControl());
	}

	public function testUserInputAndReservedBitsRoundTrip()
	{
		$gif = TGIF::fromString($this->gdGif());
		$frame = $gif->getFrame(0);
		$frame->setUserInput(true);
		$frame->setGraphicControlReserved(5);
		$frame->setTransparentIndex(2);

		$reread = TGIF::fromString($gif->toBinary())->getFrame(0);
		self::assertTrue($reread->getUserInput());
		self::assertSame(5, $reread->getGraphicControlReserved());
		self::assertSame(2, $reread->getTransparentIndex());

		// Clearing transparency keeps the extension (user input still needs it) but
		// drops the flag and the index.
		$frame->setTransparentIndex(null);
		$cleared = TGIF::fromString($gif->toBinary())->getFrame(0);
		self::assertNull($cleared->getTransparentIndex());
		self::assertTrue($cleared->getHasGraphicControl());
		self::assertTrue($cleared->getUserInput());
	}

	public function testInvalidFrameFieldsAreRejected()
	{
		$frame = new TGIFFrame();
		try {
			$frame->setDisposalMethod(9);
			self::fail('an out-of-range disposal method was accepted');
		} catch (TInvalidDataValueException $e) {
		}
		try {
			$frame->setTransparentIndex(300);
			self::fail('an out-of-range transparent index was accepted');
		} catch (TInvalidDataValueException $e) {
		}
		// A code size of 1 is what some files state, and is kept as read; none is under it.
		$frame->setMinCodeSize(1);
		self::assertSame(1, $frame->getMinCodeSize());
		self::expectException(TInvalidDataValueException::class);
		$frame->setMinCodeSize(0);
	}

	public function testInvalidVersionIsRejected()
	{
		$gif = TGIF::fromString($this->gdGif());
		$gif->setVersion(TGIF::Signature87a);
		self::assertSame(TGIF::Signature87a, $gif->getVersion());
		self::expectException(TInvalidDataValueException::class);
		$gif->setVersion('GIF90a');
	}

	//
	// ─── Raster conversion ───────────────────────────────────────────────────
	//

	public function testFrameRendersThroughTheGraphicsSeam()
	{
		$gif = TGIF::fromString($this->gdGif());
		$image = $gif->getFrameImage(0);
		self::assertSame(6, imagesx($image));
		self::assertSame(4, imagesy($image));

		// The palette maps index 0 to red, 1 to green, 2 to blue, laid out (x+y)%3.
		$rgb = imagecolorat($image, 0, 0);
		self::assertSame(0xFF0000, $rgb & 0xFFFFFF);
		self::assertSame(0x00FF00, imagecolorat($image, 1, 0) & 0xFFFFFF);
		self::assertSame(0x0000FF, imagecolorat($image, 2, 0) & 0xFFFFFF);

		// getImage() is the first frame.
		$first = $gif->getImage();
		self::assertSame(6, imagesx($first));
	}

	public function testFrameWithLocalTableRendersAgainstIt()
	{
		TestGraphics::requireLibrary();
		$gif = TGIF::fromString($this->richGif());
		self::assertSame(self::LocalTable, $gif->getFramePalette(1));
		self::assertSame(self::GlobalTable, $gif->getFramePalette(0));

		$image = $gif->getFrameImage(1);
		// Frame 2 is indexes 3 then 2 against the local table.
		self::assertSame(0xAABBCC, imagecolorat($image, 0, 0) & 0xFFFFFF);
		self::assertSame(0x778899, imagecolorat($image, 1, 0) & 0xFFFFFF);
	}

	public function testIndexesPastTheEndOfTheTableRenderAsEntryZero()
	{
		TestGraphics::requireGd();
		// A frame may hold indexes its table has no entry for — a code size of two allows
		// four indexes against a two-color table.  Those pixels take entry zero rather
		// than reading past the table.
		$frame = new TGIFFrame();
		$frame->setWidth(3);
		$frame->setHeight(1);
		$frame->setPixels("\x01\x03\x00");

		$image = $frame->getImage("\xff\x00\x00" . "\x00\xff\x00", TImageGraphicsMode::GD);
		self::assertSame(0x00FF00, imagecolorat($image, 0, 0) & 0xFFFFFF);   // index 1: green
		self::assertSame(0xFF0000, imagecolorat($image, 1, 0) & 0xFFFFFF);   // index 3: past the end
		self::assertSame(0xFF0000, imagecolorat($image, 2, 0) & 0xFFFFFF);   // index 0: red
	}

	public function testAPaletteTooShortForOneColorRendersFromWhatItHas()
	{
		TestGraphics::requireGd();
		// Less than a whole triplet is not a color table; every index then takes what
		// stands at the start of it, the missing bytes as zero, and nothing is warned of.
		$frame = new TGIFFrame();
		$frame->setWidth(1);
		$frame->setHeight(1);
		$frame->setPixels("\x05");

		$image = $frame->getImage("\xaa\xbb", TImageGraphicsMode::GD);
		self::assertSame([1, 1], TImageGraphics::getSize($image));
		self::assertSame(0xAABB00, imagecolorat($image, 0, 0) & 0xFFFFFF);
	}

	public function testSetImageOnAnInterlacedFrameStoresTheRowsInterlaced()
	{
		// The interlace flag is the frame's own, kept as authored; quantizing an image
		// into it must write the rows in the four-pass order the flag promises.
		$source = imagecreatetruecolor(8, 8);
		for ($y = 0; $y < 8; $y++) {
			imagefilledrectangle($source, 0, $y, 7, $y, imagecolorallocate($source, $y * 30, 255 - $y * 30, 60));
		}

		$plain = new TGIFFrame();
		$plain->setImage($source);

		$interlaced = new TGIFFrame();
		$interlaced->setInterlaced(true);
		$interlaced->setImage($source);

		// Same pixels, laid down in a different order: the stored bytes differ, and
		// getPixels() undoes the interlace to give the rows back top to bottom.
		self::assertTrue($interlaced->getInterlaced());
		self::assertSame($plain->getPixels(), $interlaced->getPixels());
		self::assertNotSame($plain->getLzwData(), $interlaced->getLzwData());
		self::assertSame(
			TGIFFrame::interlace($plain->getPixels(), 8, 8),
			TGIFLZWCompressor::decompress($interlaced->getLzwData(), 0, $interlaced->getMinCodeSize()),
		);

		// And the rows still read back as the colors they were drawn with.
		$image = $interlaced->getImage((string) $interlaced->getLocalColorTable(), TImageGraphicsMode::GD);
		for ($y = 0; $y < 8; $y++) {
			$rgb = imagecolorat($image, 0, $y) & 0xFFFFFF;
			self::assertEqualsWithDelta($y * 30, ($rgb >> 16) & 0xFF, 8, "row $y red");
			self::assertEqualsWithDelta(255 - $y * 30, ($rgb >> 8) & 0xFF, 8, "row $y green");
		}
	}

	public function testSetImageQuantizesIntoTheFrame()
	{
		$source = imagecreatetruecolor(12, 6);
		for ($y = 0; $y < 6; $y++) {
			for ($x = 0; $x < 12; $x++) {
				imagesetpixel($source, $x, $y, imagecolorallocate($source, $x * 20, $y * 40, 128));
			}
		}
		$gif = TGIF::fromString($this->gdGif());
		$frame = $gif->getFrame(0);
		$frame->setImage($source);

		self::assertSame(12, $frame->getWidth());
		self::assertSame(6, $frame->getHeight());
		self::assertTrue($frame->getHasLocalColorTable());
		self::assertSame(72, strlen($frame->getPixels()));

		$gif->setScreenSize(12, 6);
		$reread = TGIF::fromString($gif->toBinary());
		self::assertSame(12, $reread->getWidth());
		self::assertSame(72, strlen($reread->getFrame(0)->getPixels()));
	}

	public function testFromImageBuildsASingleFrameGif()
	{
		$source = imagecreatetruecolor(20, 10);
		for ($y = 0; $y < 10; $y++) {
			for ($x = 0; $x < 20; $x++) {
				imagesetpixel($source, $x, $y, imagecolorallocate($source, $x * 12, $y * 25, 90));
			}
		}
		$gif = TGIF::fromImage($source);

		self::assertSame(20, $gif->getWidth());
		self::assertSame(10, $gif->getHeight());
		self::assertSame(1, $gif->getFrameCount());
		self::assertFalse($gif->getIsAnimated());
		self::assertNotNull($gif->getGlobalColorTable());

		$bytes = $gif->toBinary();
		self::assertSame($bytes, TGIF::fromString($bytes)->toBinary());

		// GD must accept what we produced.
		$decoded = @imagecreatefromstring($bytes);
		self::assertNotFalse($decoded);
		self::assertSame(20, imagesx($decoded));
		self::assertSame(10, imagesy($decoded));
	}

	public function testRenderingRejectsMissingFramesAndTables()
	{
		$gif = TGIF::fromString($this->gdGif());
		try {
			$gif->getFrameImage(7);
			self::fail('an out-of-range frame index was accepted');
		} catch (TInvalidDataValueException $e) {
		}

		// A frame with no color table is what the file lacks, not what the caller passed.
		$gif->setGlobalColorTable(null);
		self::expectException(TIOException::class);
		$gif->getFrameImage(0);
	}

	public function testRenderingAnEmptyFrameIsRejected()
	{
		$frame = new TGIFFrame();
		self::expectException(TIOException::class);
		$frame->getImage(self::GlobalTable);
	}

	public function testAFrameTooLargeForTheLibraryIsRejected()
	{
		TestGraphics::requireGd();
		// The image descriptor's size fields are 16 bits, so a frame may legally declare
		// 65535x65535 — more than GD will allocate.  The renderer must say so rather than
		// hand back a broken image.  getPixels() is overridden only to keep the test from
		// materializing the four gigabytes of indexes such a frame would pad out to.
		$frame = new class () extends TGIFFrame {
			public function getPixels(): string
			{
				return "\x00\x01";
			}
		};
		$frame->setWidth(65535);
		$frame->setHeight(65535);

		self::expectException(TIOException::class);
		// GD warns as it declines the allocation; the refusal is the exception, not the warning.
		@$frame->getImage(self::GlobalTable, TImageGraphicsMode::GD);
	}

	//
	// ─── The composed file is decodable by other readers ─────────────────────
	//

	public function testComposedAnimationIsReadableByGd()
	{
		$bytes = $this->richGif();
		$recomposed = TGIF::fromString($bytes)->toBinary();
		$decoded = @imagecreatefromstring($recomposed);
		self::assertNotFalse($decoded, 'GD could not decode the recomposed animation');
		self::assertSame(4, imagesx($decoded));
	}

	public function testBuiltAnimationIsReadableByImagick()
	{
		if (!extension_loaded('imagick')) {
			self::markTestSkipped('ext-imagick is not loaded.');
		}
		$gif = TGIF::fromString($this->gdGif(8, 8));
		$gif->setLoopCount(0);
		$gif->getFrame(0)->setDelayTime(50);

		$second = new TGIFFrame();
		$second->setWidth(8);
		$second->setHeight(8);
		$second->setDelayTime(25);
		$second->setDisposalMethod(TGIFFrame::DisposalRestoreBackground);
		$second->setPixels(str_repeat(chr(2), 64));
		$gif->addFrame($second);

		$imagick = new Imagick();
		$imagick->readImageBlob($gif->toBinary());
		self::assertSame(2, $imagick->getNumberImages());
		$delays = [];
		foreach ($imagick as $frame) {
			$delays[] = $frame->getImageDelay();
		}
		$imagick->clear();
		self::assertSame([50, 25], $delays);
	}

	//
	// ─── Malformed input ─────────────────────────────────────────────────────
	//

	public function testDetectionOfGifBytes()
	{
		self::assertTrue(TGIF::isGIF($this->gdGif()));
		self::assertTrue(TGIF::isGIF(TGIF::Signature87a . 'rest'));
		self::assertFalse(TGIF::isGIF('GIF88a' . 'rest'));
		self::assertFalse(TGIF::isGIF(''));
	}

	public function testRejectsNonGifData()
	{
		self::expectException(TIOException::class);
		TGIF::fromString(str_repeat("\x00", 32));
	}

	public function testRejectsTruncatedHeader()
	{
		self::expectException(TIOException::class);
		TGIF::fromString(TGIF::Signature89a . "\x01\x00");
	}

	public function testRejectsTruncatedGlobalColorTable()
	{
		// Declares a 256-entry table but supplies nothing.
		self::expectException(TIOException::class);
		TGIF::fromString(TGIF::Signature89a . pack('vv', 1, 1) . chr(0x80 | 0x07) . "\x00\x00");
	}

	public function testRejectsUnknownBlockMarker()
	{
		$bytes = substr($this->gdGif(), 0, -1) . "\x99" . chr(TGIFBlockType::Trailer);
		self::expectException(TIOException::class);
		TGIF::fromString($bytes);
	}

	public function testRejectsTruncatedImageDescriptor()
	{
		$bytes = TGIF::Signature89a . pack('vv', 4, 4) . chr(0) . "\x00\x00" . "\x2c" . "\x00\x00";
		self::expectException(TIOException::class);
		TGIF::fromString($bytes);
	}

	public function testRejectsUnterminatedSubBlockChain()
	{
		// A comment whose sub-block chain never reaches the zero terminator.
		$bytes = TGIF::Signature89a . pack('vv', 1, 1) . chr(0) . "\x00\x00" . "\x21\xfe" . chr(4) . 'abcd';
		self::expectException(TIOException::class);
		TGIF::fromString($bytes);
	}

	public function testRejectsSubBlockRunningPastTheEnd()
	{
		$bytes = TGIF::Signature89a . pack('vv', 1, 1) . chr(0) . "\x00\x00" . "\x21\xfe" . chr(200) . 'abcd';
		self::expectException(TIOException::class);
		TGIF::fromString($bytes);
	}

	public function testRejectsAnExtensionIntroducerWithNoLabel()
	{
		// The last byte of the data is an extension introducer, so the label is missing.
		$bytes = TGIF::Signature89a . pack('vv', 1, 1) . chr(0) . "\x00\x00" . chr(TGIFBlockType::ExtensionIntroducer);
		self::expectException(TIOException::class);
		TGIF::fromString($bytes);
	}

	public function testApplicationExtensionWithAForeignBlockSizeReadsAsSubBlocks()
	{
		// The specification fixes the identity block at 11 bytes; a writer that used
		// another size is not a raw XMP packet, so it is read through the ordinary
		// sub-block path and its framing is kept byte for byte.
		$bytes = TGIF::Signature89a . pack('vv', 1, 1) . chr(0) . "\x00\x00"
			. chr(TGIFBlockType::ExtensionIntroducer) . chr(TGIFBlockType::ApplicationLabel)
			. chr(5) . 'ODD01' . chr(3) . 'xyz' . "\x00"
			. chr(TGIFBlockType::Trailer);

		$gif = TGIF::fromString($bytes);
		$extension = $gif->getExtensions(TGIFBlockType::ApplicationLabel)[0];
		self::assertSame(['ODD01', 'xyz'], $extension->getSubBlocks());
		self::assertFalse($extension->getIsRaw());
		self::assertSame($bytes, $gif->toBinary());
	}

	public function testRejectsTruncatedGraphicControlExtension()
	{
		$bytes = TGIF::Signature89a . pack('vv', 1, 1) . chr(0) . "\x00\x00" . "\x21\xf9" . chr(2) . "\x00\x00" . "\x00";
		self::expectException(TIOException::class);
		TGIF::fromString($bytes);
	}

	public function testRejectsTruncatedLocalColorTable()
	{
		$bytes = TGIF::Signature89a . pack('vv', 4, 1) . chr(0) . "\x00\x00"
			. "\x2c" . pack('vvvv', 0, 0, 4, 1) . chr(0x80 | 0x07);
		self::expectException(TIOException::class);
		TGIF::fromString($bytes);
	}

	public function testRejectsMissingMinimumCodeSize()
	{
		$bytes = TGIF::Signature89a . pack('vv', 4, 1) . chr(0) . "\x00\x00"
			. "\x2c" . pack('vvvv', 0, 0, 4, 1) . chr(0);
		self::expectException(TIOException::class);
		TGIF::fromString($bytes);
	}

	//
	// ─── Stream IO ───────────────────────────────────────────────────────────
	//

	public function testStreamRoundTrip()
	{
		$bytes = $this->richGif();
		$in = fopen('php://temp', 'w+b');
		fwrite($in, $bytes);
		rewind($in);
		$gif = TGIF::fromStream($in);
		fclose($in);
		self::assertSame(2, $gif->getFrameCount());

		$out = fopen('php://temp', 'w+b');
		$written = $gif->writeTo($out);
		rewind($out);
		$composed = stream_get_contents($out);
		fclose($out);
		self::assertSame(strlen($bytes), $written);
		self::assertSame($bytes, $composed);
	}

	public function testSaveAndLoadFromFile()
	{
		$path = tempnam(sys_get_temp_dir(), 'tgif') . '.gif';
		$gif = TGIF::fromString($this->richGif());
		$gif->save($path);
		$loaded = TGIF::fromFile($path);
		unlink($path);
		self::assertSame(2, $loaded->getFrameCount());
		self::assertSame($this->richGif(), $loaded->toBinary());
	}

	public function testDecodingAFrameOverThePixelCeilingIsRefused()
	{
		// Short pixel data is padded out to the frame's stated size, so a frame that
		// claims 65535 by 65535 is refused before that padding is built.
		$frame = new TGIFFrame();
		$frame->setWidth(65535);
		$frame->setHeight(65535);
		try {
			$frame->getPixels();
			self::fail('a frame over the ceiling must be refused');
		} catch (TIOException $e) {
			self::assertSame('imagegraphics_raster_too_large', $e->getErrorCode());
		}
	}

	//
	// ─── A file built block by block ─────────────────────────────────────────
	//

	/**
	 * Wraps blocks in a 2x2 GIF89a with the four-color global table.
	 * @param string $blocks The block stream.
	 * @param bool $trailer Whether the file ends with its trailer byte.
	 */
	private function file(string $blocks, bool $trailer = true): string
	{
		return TGIF::Signature89a . pack('vv', 2, 2) . chr(0x80 | 0x01) . "\x00\x00" . self::GlobalTable
			. $blocks . ($trailer ? chr(TGIFBlockType::Trailer) : '');
	}

	/**
	 * Returns an Image Descriptor and its data: a 2x2 image of the four colors.
	 * @param int $packed The descriptor's packed field.
	 * @param string $indexes The pixel indexes.
	 */
	private function image(int $packed = 0, string $indexes = "\x00\x01\x02\x03"): string
	{
		return "\x2c" . pack('vvvv', 0, 0, 2, 2) . chr($packed) . $this->lzwBlocks($indexes, 2);
	}

	/**
	 * Returns a Graphic Control Extension.
	 * @param int $delay The delay, in hundredths of a second.
	 * @param string $more Bytes after the four the format defines.
	 */
	private function control(int $delay, string $more = ''): string
	{
		return "\x21\xf9" . chr(4 + strlen($more)) . "\x00" . pack('v', $delay) . "\x00" . $more . "\x00";
	}

	/**
	 * Returns an application extension in ordinary data sub-blocks.
	 * @param string $identity The first sub-block, which names the application.
	 * @param string ...$subBlocks The sub-blocks after it.
	 */
	private function application(string $identity, string ...$subBlocks): string
	{
		$out = "\x21\xff";
		foreach ([$identity, ...$subBlocks] as $block) {
			$out .= chr(strlen($block)) . $block;
		}
		return $out . "\x00";
	}

	/**
	 * Returns an XMP extension as the format writes it: the packet as it is, then the
	 * magic trailer.
	 * @param string $packet The packet.
	 */
	private function rawPacket(string $packet): string
	{
		return "\x21\xff\x0b" . TGIF::XmpIdentity . $packet . TGIFExtension::MagicTrailer;
	}

	/**
	 * Returns an XMP packet.
	 * @param array<int, array{0: string, 1: string, 2: string}> $properties Each namespace, name and value.
	 */
	private function packet(array $properties): string
	{
		$xmp = TXMP::blank();
		foreach ($properties as [$namespace, $name, $value]) {
			$xmp->setProperty($namespace, $name, $value);
		}
		return $xmp->toPacketText(false);
	}

	//
	// ─── An XMP extension ends where a reader's walk ends it ─────────────────
	//

	public function testAPacketInSubBlocksDoesNotSwallowTheFramesBeforeALaterRawPacket()
	{
		// The first packet is in ordinary sub-blocks, as some writers frame it; the second,
		// two frames on, is raw.  The first was taken to run to the first magic trailer
		// anywhere in the file: both frames inside it, and a scrub of the "packet" that
		// did not parse then removed the picture.
		$first = $this->packet([[TXMP::NS_DC, 'source', 'SECRET-first'], [TXMP::NS_EXIF, 'GPSLatitude', '51,30.04N']]);
		$second = $this->packet([[TXMP::NS_DC, 'source', 'SECRET-second'], [TXMP::NS_EXIF, 'GPSLongitude', '0,7.5W']]);
		$bytes = $this->file(
			$this->application(TGIF::NetscapeIdentity, "\x01\x00\x00")
			. $this->application(TGIF::XmpIdentity, ...str_split($first, 255))
			. $this->control(10) . $this->image()
			. $this->control(20) . $this->image()
			. $this->rawPacket($second)
		);
		$gif = TGIF::fromString($bytes);
		self::assertSame(2, $gif->getFrameCount());
		self::assertSame($first, $gif->getXmpText());
		self::assertFalse($gif->getApplicationExtension(TGIF::XmpIdentity)->getIsRaw());
		self::assertSame([], $gif->getUnreadData());
		self::assertSame($bytes, $gif->toBinary());

		// A scrub of the location cleans both packets and keeps the animation.
		self::assertSame(2, $gif->clearPrivateData(TPrivacyCategory::Location));
		$out = TGIF::fromString($gif->toBinary());
		self::assertSame(2, $out->getFrameCount());
		self::assertSame([10, 20], [$out->getFrame(0)->getDelayTime(), $out->getFrame(1)->getDelayTime()]);
		self::assertSame(0, $out->getLoopCount());
		self::assertStringNotContainsString('GPSL', $out->toBinary());
		self::assertStringContainsString('SECRET-first', $out->toBinary());
		self::assertStringContainsString('SECRET-second', $out->toBinary());

		// A scrub of everything leaves the picture and no word of either.
		$gif = TGIF::fromString($bytes);
		$gif->clearPrivateData();
		$out = TGIF::fromString($gif->toBinary());
		self::assertSame(2, $out->getFrameCount());
		self::assertSame("\x00\x01\x02\x03", $out->getFrame(1)->getPixels());
		self::assertStringNotContainsString('SECRET', $out->toBinary());
		self::assertSame(0, $out->clearPrivateData());
	}

	public function testAnXmpExtensionIsRawOnlyWhereItsOwnWalkEndsOnTheTrailer()
	{
		$image = $this->image();

		// A walk that ends before any trailer: sub-blocks, and what follows is the next block.
		$gif = TGIF::fromString($this->file($this->application(TGIF::XmpIdentity, 'abc') . $image . $this->rawPacket('<x/>')));
		self::assertSame('abc', $gif->getXmpText());
		self::assertSame(1, $gif->getFrameCount());
		self::assertCount(3, $gif->getBlocks());

		// An extension of the identity alone, which is shorter than a trailer.
		$gif = TGIF::fromString($this->file($this->application(TGIF::XmpIdentity) . $image));
		self::assertNull($gif->getXmpText());
		self::assertSame(1, $gif->getFrameCount());

		// A chain as long as a trailer that is none.
		$gif = TGIF::fromString($this->file($this->application(TGIF::XmpIdentity, str_repeat('p', 255), str_repeat('q', 40)) . $image));
		self::assertSame(295, strlen($gif->getXmpText()));
		self::assertFalse($gif->getApplicationExtension(TGIF::XmpIdentity)->getIsRaw());

		// The raw form, with a packet of any length before the trailer and with none.
		foreach (['', '<x/>', str_repeat('<long/>', 200)] as $packet) {
			$bytes = $this->file($this->rawPacket($packet) . $image);
			$gif = TGIF::fromString($bytes);
			self::assertSame($packet === '' ? null : $packet, $gif->getXmpText());
			self::assertTrue($gif->getBlocks()[0]->getIsRaw());
			self::assertSame(1, $gif->getFrameCount());
			self::assertSame($bytes, $gif->toBinary());
		}

		// Another application's extension is never raw, whatever it ends with.
		$bytes = $this->file("\x21\xff\x0bICCRGBG1012<x/>" . TGIFExtension::MagicTrailer . $image);
		$gif = TGIF::fromString($bytes);
		self::assertFalse($gif->getBlocks()[0]->getIsRaw());
		self::assertSame($bytes, $gif->toBinary());

		// A packet that the file ends in is no extension at all.
		foreach ([$this->file("\x21\xff\x0b" . TGIF::XmpIdentity . '<x/>', false), $this->file("\x21\xff", false)] as $cut) {
			try {
				TGIF::fromString($cut);
				self::fail('an extension with no end was read');
			} catch (TIOException $e) {
				self::assertStringContainsString('sub-block', $e->getMessage());
			}
		}
	}

	//
	// ─── A file that was only read is written as it was read ────────────────
	//

	public function testExtensionsBetweenAGraphicControlAndItsImageStayThere()
	{
		// The layout ExifTool leaves when it adds a comment and a packet to an animation:
		// control block, comment, XMP, image.  The control was written back directly
		// before its image, after the two.
		$packet = $this->rawPacket($this->packet([[TXMP::NS_DC, 'title', 'a title']]));
		$bytes = $this->file(
			$this->application(TGIF::NetscapeIdentity, "\x01\x00\x00")
			. $this->control(10) . "\x21\xfe\x04note\x00" . $packet . $this->image()
			. $this->control(20) . $this->image()
		);
		$gif = TGIF::fromString($bytes);
		self::assertSame($bytes, $gif->toBinary());
		self::assertSame($gif->getBlocks()[1], $gif->getFrame(0)->getGraphicControlAnchor(), 'the comment stood behind the control');
		self::assertNull($gif->getFrame(1)->getGraphicControlAnchor());
		self::assertSame(10, $gif->getFrame(0)->getDelayTime());
		// The control is the frame's, and no block of the stream.
		self::assertCount(5, $gif->getBlocks());
		self::assertSame([], $gif->getUnreadData());

		// An extension added before the image stands behind the control with the others.
		$gif->addComment('late');
		$blocks = $gif->getBlocks();
		array_splice($blocks, 3, 0, [array_pop($blocks)]);
		$gif->setBlocks($blocks);
		$out = $gif->toBinary();
		self::assertStringContainsString($this->control(10) . "\x21\xfe\x04note\x00" . $packet . "\x21\xfe\x04late\x00" . $this->image() . $this->control(20), $out);
		self::assertSame($out, TGIF::fromString($out)->toBinary());

		// With the packet gone the control still stands ahead of the comment,
		$gif = TGIF::fromString($bytes);
		$gif->setXmpText(null);
		self::assertStringContainsString($this->control(10) . "\x21\xfe\x04note\x00" . $this->image(), $gif->toBinary());
		// and with the comment gone, the block it stood ahead of, it is written where the
		// format has it: directly before its image, and ahead of no other block.
		$gif = TGIF::fromString($bytes);
		self::assertSame(2, $gif->clearPrivateData(TPrivacyCategory::Description), 'the comment, and the title in the packet');
		self::assertStringContainsString("\x00" . $this->control(10) . $this->image() . $this->control(20) . $this->image(), $gif->toBinary());
		$gif->setXmpText(null);
		self::assertSame(
			$this->file($this->application(TGIF::NetscapeIdentity, "\x01\x00\x00") . $this->control(10) . $this->image() . $this->control(20) . $this->image()),
			$gif->toBinary()
		);

		// It is not written ahead of an image or another control, either of which would
		// make it something else's: a block that is no longer among the extensions before
		// the image is no place for it.
		$gif = TGIF::fromString($this->file("\x21\xfe\x01a\x00" . $this->image() . $this->control(10) . "\x21\xfe\x01b\x00" . $this->image()));
		$gif->getFrame(1)->setGraphicControlAnchor($gif->getBlocks()[0]);
		self::assertSame($this->file("\x21\xfe\x01a\x00" . $this->image() . "\x21\xfe\x01b\x00" . $this->control(10) . $this->image()), $gif->toBinary());
		$gif = TGIF::fromString($this->file("\x21\xfe\x01a\x00" . $this->control(5) . "\x21\xfe\x01b\x00" . $this->control(10) . $this->image()));
		$gif->getFrame(0)->setGraphicControlAnchor($gif->getBlocks()[0]);
		self::assertSame($this->file("\x21\xfe\x01a\x00" . $this->control(5) . "\x21\xfe\x01b\x00" . $this->control(10) . $this->image()), $gif->toBinary());
		$gif->getFrame(0)->setGraphicControlAnchor($gif->getBlocks()[2]);
		self::assertSame($this->file("\x21\xfe\x01a\x00" . $this->control(5) . $this->control(10) . "\x21\xfe\x01b\x00" . $this->image()), $gif->toBinary());
	}

	public function testAGraphicControlBeforeAPlainTextExtensionIsTheNextImages()
	{
		// The format gives the control to the text, which no decoder draws: each shows the
		// next image by it.  Kept with the text as no image's, a scrub took both and the
		// frame was shown for no time.  What the file holds, the delays of its frames, what
		// is reported and what a scrub leaves.
		$plain = "\x21\x01\x0c" . str_repeat("\x00", 12) . "\x02hi\x00";
		$note = "\x21\xfe\x04note\x00";
		$shown = $this->control(10) . $this->image();
		$text = ['plain text extensions'];
		$both = ['graphic control extensions with no image', 'plain text extensions'];
		$cases = [
			'the text' => [$this->control(10) . $plain . $this->image(), [10], $text, $shown],
			'two of them' => [$this->control(10) . $plain . $plain . $this->image(), [10], $text, $shown],
			'and a comment' => [$this->control(10) . $plain . $note . $this->image(), [10], $text, $note . $shown],
			'a comment and the text' => [$this->control(10) . $note . $plain . $this->image(), [10], $text, $this->control(10) . $note . $this->image()],
			'an image with its own' => [$this->control(5) . $plain . $shown, [10], $both, $shown],
			'the text ahead of both' => [$plain . $shown, [10], $text, $shown],
			'two images' => [$this->control(10) . $plain . $this->image() . $this->image(), [10, 0], $text, $shown . $this->image()],
			'no image' => [$this->image() . $this->control(10) . $plain, [0], $both, $this->image()],
		];
		$expected = [];
		$found = [];
		foreach ($cases as $what => [$blocks, $delays, $unread, $left]) {
			$bytes = $this->file($blocks);
			$expected[$what] = [$bytes, $delays, $unread, $this->file($left), $delays, true];
			$gif = TGIF::fromString($bytes);
			$delay = static fn (TGIFFrame $frame): int => $frame->getDelayTime();
			$found[$what] = [$gif->toBinary(), array_map($delay, $gif->getFrames()), array_keys($gif->getUnreadData())];
			$gif->clearPrivateData(TPrivacyCategory::UnknownBlock);
			array_push($found[$what], $gif->toBinary(), array_map($delay, $gif->getFrames()));

			$source = fopen('php://memory', 'w+');
			fwrite($source, $bytes);
			$lazy = TGIF::fromStreamLazy($source);
			$read = $lazy->toBinary() === $bytes;
			$lazy->clearPrivateData(TPrivacyCategory::UnknownBlock);
			$found[$what][] = $read && $lazy->toBinary() === $gif->toBinary();
		}
		self::assertSame($expected, $found);
	}

	public function testACopyKeepsAGraphicControlWhereItStood()
	{
		// The control of a frame stands ahead of a block it knows by the object, which in a
		// copy is another: it was then written behind the comment, before its image.
		$bytes = $this->file($this->control(10) . "\x21\xfe\x04note\x00" . $this->image() . $this->control(20) . $this->image());
		$gif = TGIF::fromString($bytes);
		$copy = clone $gif;
		self::assertSame($bytes, $copy->toBinary());
		self::assertSame($copy->getBlocks()[0], $copy->getFrame(0)->getGraphicControlAnchor());
		$copy->getFrame(1)->setDelayTime(99);
		$copy->clearPrivateData();
		self::assertSame($bytes, $gif->toBinary());
		// One whose block has gone from the file has none in a copy of it either.
		$gif->setBlocks(array_slice($gif->getBlocks(), 1));
		$copy = clone $gif;
		self::assertNull($copy->getFrame(0)->getGraphicControlAnchor());
		self::assertSame($gif->toBinary(), $copy->toBinary());
	}

	public function testAGraphicControlThatNoImageFollowsStaysABlockOfItsOwn()
	{
		$plain = "\x21\x01\x0c" . str_repeat("\x00", 12) . "\x02hi\x00";
		// One before a plain text extension, which it controls; two in a row, of which the
		// second is the image's; and one at the end of the file.
		$bytes = $this->file(
			$this->control(1) . $plain
			. $this->control(2) . "\x21\xfe\x01a\x00" . $this->control(3) . $this->image()
			. $this->control(4)
		);
		$gif = TGIF::fromString($bytes);
		self::assertSame($bytes, $gif->toBinary());
		self::assertSame(1, $gif->getFrameCount());
		self::assertSame(3, $gif->getFrame(0)->getDelayTime());
		self::assertNull($gif->getFrame(0)->getGraphicControlAnchor());
		$labels = array_map(static fn ($block) => $block instanceof TGIFFrame ? 'image' : $block->getLabel(), $gif->getBlocks());
		self::assertSame([TGIFBlockType::GraphicControlLabel, TGIFBlockType::PlainTextLabel, TGIFBlockType::GraphicControlLabel, TGIFBlockType::CommentLabel, 'image', TGIFBlockType::GraphicControlLabel], $labels);

		// A control with no image shows nothing, and a scrub of everything removes it
		// with the text it stood before.
		$unread = $gif->getUnreadData();
		self::assertSame(['graphic control extensions with no image', 'plain text extensions'], array_keys($unread));
		self::assertStringStartsWith('3 extensions, 12 bytes: ', $unread['graphic control extensions with no image']);
		self::assertSame([], $gif->getUnreadData(TPrivacyCategory::UnreadCarrier));
		$gif->clearPrivateData(TPrivacyCategory::UnknownBlock);
		self::assertSame($this->file("\x21\xfe\x01a\x00" . $this->control(3) . $this->image()), $gif->toBinary());
		self::assertSame([], $gif->getUnreadData());

		// A new picture replaces every frame, and takes no control that had none.
		$gif = TGIF::fromString($bytes);
		$frame = new TGIFFrame();
		$frame->setWidth(1);
		$frame->setHeight(1);
		$frame->setPixels("\x00");
		$gif->setBlocks([...array_filter($gif->getBlocks(), static fn ($block): bool => $block instanceof TGIFExtension), $frame]);
		// Written before an image, the control that was the last block of the file is read as that image's.
		$read = TGIF::fromString($gif->toBinary());
		self::assertSame(4, $read->getFrame(0)->getDelayTime());
		// The new picture is drawn in one of the four colors, and the others are no picture's.
		self::assertSame(['graphic control extensions with no image', 'plain text extensions', 'colors no pixel uses'], array_keys($read->getUnreadData()));
		self::assertStringStartsWith('2 extensions, ', $read->getUnreadData()['graphic control extensions with no image']);
	}

	public function testAGraphicControlInAFormOfItsWritersOwnIsWrittenBackInIt()
	{
		// Six bytes where the format has four, an index with no transparent color, and
		// four bytes split over two sub-blocks.
		$bytes = $this->file(
			$this->control(10, 'XY') . $this->image()
			. "\x21\xf9\x04\x00" . pack('v', 20) . "\x09\x00" . $this->image()
			. "\x21\xf9\x02\x04\x1e\x02\x00\x00\x00" . $this->image()
		);
		$gif = TGIF::fromString($bytes);
		self::assertSame($bytes, $gif->toBinary());
		self::assertSame([10, 20, 30], array_map(static fn (TGIFFrame $frame): int => $frame->getDelayTime(), $gif->getFrames()));
		self::assertNull($gif->getFrame(1)->getTransparentIndex());
		self::assertSame(TGIFFrame::DisposalNone, $gif->getFrame(2)->getDisposalMethod());

		// The two bytes no decoder reads are reported, and removed by a scrub of them.
		// So is the index that names no transparent color, a byte of anything.
		$unread = $gif->getUnreadData();
		self::assertSame(['graphic control extensions longer than the format defines', 'transparent color indexes that name no color'], array_keys($unread));
		self::assertStringStartsWith('1 extension, 2 bytes: ', $unread['graphic control extensions longer than the format defines']);
		self::assertSame('1 extension, 1 bytes: in a control that states there is no transparent color', $unread['transparent color indexes that name no color']);
		self::assertSame(2, $gif->clearPrivateData(TPrivacyCategory::UnknownBlock));
		self::assertSame(str_replace(['XY', "\x21\xf9\x06", "\x09\x00\x2c"], ['', "\x21\xf9\x04", "\x00\x00\x2c"], $bytes), $gif->toBinary());
		self::assertSame([], $gif->getUnreadData());

		// A control shorter than its four bytes is no control.
		try {
			TGIF::fromString($this->file("\x21\xf9\x02\x04\x1e\x00" . $this->image()));
			self::fail('a graphic control of two bytes was read');
		} catch (TIOException $e) {
			self::assertSame('GIF data is invalid: a graphic control extension is too short.', $e->getMessage());
		}
	}

	public function testTheBitsThatSayNothingAreWrittenAsRead()
	{
		// The descriptor's reserved bits and the size of a local table that is not there,
		// and the size of a global table that is not there.
		$bytes = TGIF::Signature89a . pack('vv', 2, 2) . chr(0x70 | 0x05) . "\x00\x00"
			. $this->image(0x1b) . $this->image(0x40 | 0x07)
			. "\x2c" . pack('vvvv', 0, 0, 2, 2) . chr(0x80 | 0x18 | 0x01) . self::LocalTable . $this->lzwBlocks("\x00\x01\x02\x03", 2)
			. chr(TGIFBlockType::Trailer);
		$gif = TGIF::fromString($bytes);
		self::assertSame($bytes, $gif->toBinary());
		self::assertNull($gif->getGlobalColorTable());
		self::assertSame([0x1b, 0x07, 0x18], array_map(static fn (TGIFFrame $frame): int => $frame->getDescriptorSpare(), $gif->getFrames()));
		self::assertTrue($gif->getFrame(1)->getInterlaced());

		// Given a table, the bits are its size.
		$gif->setGlobalColorTable(self::GlobalTable);
		self::assertSame(chr(0x80 | 0x70 | 0x01), $gif->toBinary()[10]);
	}

	public function testAFileWithoutItsTrailerIsWrittenWithoutIt()
	{
		$bytes = $this->file($this->control(10) . $this->image(), false);
		$gif = TGIF::fromString($bytes);
		self::assertFalse($gif->getHasTrailer());
		self::assertSame($bytes, $gif->toBinary());

		// It is reported, and conform() gives the file the byte that closes it.
		self::assertSame(['GIF trailer' => 'the file ends without the trailer byte that closes it'], $gif->validate());
		self::assertSame([], $gif->validate(TConformanceCategory::Type | TConformanceCategory::Required));
		self::assertSame(0, $gif->conform(TConformanceCategory::Type));
		self::assertFalse($gif->getHasTrailer());
		self::assertSame(1, $gif->conform());
		self::assertTrue($gif->getHasTrailer());
		self::assertSame($bytes . chr(TGIFBlockType::Trailer), $gif->toBinary());
		self::assertSame([], $gif->validate());
		self::assertSame(0, $gif->conform());

		// The caller may say so as well, and bytes that follow where the trailer goes
		// mean it is there.
		$gif->setHasTrailer(false);
		self::assertSame($bytes, $gif->toBinary());
		$gif = TGIF::fromString($bytes . chr(TGIFBlockType::Trailer) . 'after');
		$gif->setHasTrailer(false);
		self::assertTrue($gif->getHasTrailer());
		self::assertSame($bytes . chr(TGIFBlockType::Trailer) . 'after', $gif->toBinary());
		$gif->removeTrailingData();
		self::assertFalse($gif->getHasTrailer());
		self::assertSame($bytes, $gif->toBinary());

		// A file with its trailer says so, and one built from nothing has it.
		self::assertTrue(TGIF::fromString($bytes . chr(TGIFBlockType::Trailer))->getHasTrailer());
		self::assertTrue((new TGIF())->getHasTrailer());

		// Both findings of a file are corrected together.
		$old = TGIF::Signature87a . substr($bytes, 6);
		$gif = TGIF::fromString($old);
		self::assertSame(['GIF version', 'GIF trailer'], array_keys($gif->validate()));
		self::assertSame(2, $gif->conform());
		self::assertSame(TGIF::Signature89a . substr($bytes, 6) . chr(TGIFBlockType::Trailer), $gif->toBinary());
	}

	public function testAMinimumCodeSizeOfOneIsWrittenBackAsOne()
	{
		// Clear (2), 0, 1, then 1, 0 and the end code a bit wider: 2x2 pixels at a code
		// size of 1, which was read and written back as 2 -- other codes altogether.
		$data = "\x52\x30";
		$bytes = $this->file("\x2c" . pack('vvvv', 0, 0, 2, 2) . "\x00\x01\x02" . $data . "\x00");
		$gif = TGIF::fromString($bytes);
		self::assertSame(1, $gif->getFrame(0)->getMinCodeSize());
		self::assertSame($bytes, $gif->toBinary());
		self::assertSame("\x00\x01\x01\x00", $gif->getFrame(0)->getPixels());
		// Codes of one bit name two colors, and the other two of the table are none of the picture's.
		self::assertSame(['colors no pixel uses'], array_keys($gif->getUnreadData()));
		self::assertSame([0, 1], $gif->getFrame(0)->getUsedIndexes());

		// A size no decoder reads is no picture's, and the file is refused as data is.
		foreach ([0, 9, 200] as $size) {
			try {
				TGIF::fromString($this->file("\x2c" . pack('vvvv', 0, 0, 2, 2) . "\x00" . chr($size) . "\x02" . $data . "\x00"));
				self::fail("a minimum code size of {$size} was read");
			} catch (TIOException $e) {
				self::assertSame("GIF data is invalid: an image states an LZW minimum code size of {$size}, and the format has none under 2 or over 8.", $e->getMessage());
			}
		}
	}

	//
	// ─── What is kept is held to its definition ─────────────────────────────
	//

	public function testAnApplicationExtensionThatNamesNoApplicationIsAnUnknownBlock()
	{
		// The first sub-block is shorter than the eleven bytes of a name, so the extension
		// has no identity to be known by: it was neither kept for one nor reported.
		$bytes = $this->file($this->application('SECRET-ab', 'SECRET-block2') . "\x21\xff\x00" . $this->image());
		$gif = TGIF::fromString($bytes);
		self::assertNull($gif->getBlocks()[0]->getApplicationIdentifier());
		$unread = $gif->getUnreadData();
		self::assertSame(['application extensions of unknown purpose'], array_keys($unread));
		self::assertSame('2 extensions, 22 bytes: not an application this library knows', $unread['application extensions of unknown purpose']);
		self::assertSame($unread, $gif->getUnreadData(TPrivacyCategory::UnknownBlock));
		self::assertSame(1, $gif->clearPrivateData());
		self::assertSame($this->file($this->image()), $gif->toBinary());
	}

	public function testAnExtensionUnderALabelTheFormatDoesNotDefineIsAnUnknownBlock()
	{
		// The format defines four labels.  An extension under any other is kept through a
		// rewrite, sub-block for sub-block, and is a block of unknown purpose to a scrub.
		$bytes = $this->file("\x21\x99\x0bSECRET-what\x00" . $this->image());
		$gif = TGIF::fromString($bytes);
		self::assertSame($bytes, $gif->toBinary());
		self::assertSame(['extensions of unknown purpose' => '1 extension, 11 bytes: under a label the format does not define'], $gif->getUnreadData());
		self::assertSame([], $gif->getUnreadData(TPrivacyCategory::UnreadCarrier));
		self::assertSame(0, $gif->clearPrivateData(TPrivacyCategory::UnreadCarrier));
		self::assertSame(1, $gif->clearPrivateData(TPrivacyCategory::UnknownBlock));
		self::assertSame($this->file($this->image()), $gif->toBinary());
	}

	public function testAnExtensionKeptForItsIdentityIsHeldToItsDefinition()
	{
		$profile = ICCProfileBuilder::sRgb();
		$bytes = $this->file(
			// The loop count, a second loop count, a block the application does not
			// define, the buffer size and a block of its kind that is too long.
			$this->application(TGIF::NetscapeIdentity . 'SECRET-identity', "\x01\x05\x00", "\x01\x09\x00", 'SECRET-block', "\x02\x00\x00\x01\x00", "\x02SECRET-buffer")
			. $this->application(TGIF::NetscapeIdentity, "\x02\x00\x00\x01\x00", 'SECRET-second')
			. $this->application('ANIMEXTS1.0', "\x01\x00\x00", 'SECRET-animexts')
			// A profile, and bytes after the length it states.
			. $this->application(TGIF::ICCIdentity . 'SECRET-icc-identity', ...str_split($profile . 'SECRET-after-the-profile', 255))
			. $this->image()
		);
		$gif = TGIF::fromString($bytes);
		self::assertSame(5, $gif->getLoopCount());
		self::assertSame($profile . 'SECRET-after-the-profile', $gif->getICCProfile());
		self::assertSame($bytes, $gif->toBinary());

		$unread = $gif->getUnreadData();
		self::assertSame(['loop extensions the loop count is not read from', 'bytes after an application identity', 'loop extensions holding more than the loop', 'bytes after the color profile'], array_keys($unread));
		self::assertSame('2 extensions, 58 bytes: a further statement of how the animation loops', $unread['loop extensions the loop count is not read from']);
		self::assertSame('2 extensions, 34 bytes: in the sub-block that names the application, past the eleven bytes of its name', $unread['bytes after an application identity']);
		self::assertSame('1 extension, 29 bytes: sub-blocks the application does not define', $unread['loop extensions holding more than the loop']);
		self::assertSame('1 extension, 24 bytes: past the length the profile states', $unread['bytes after the color profile']);
		self::assertSame($unread, $gif->getUnreadData(TPrivacyCategory::UnknownBlock));

		// A scrub of one category leaves all of it; a scrub of everything leaves the
		// loop, the buffer size and the profile, and nothing else.
		self::assertSame(0, $gif->clearPrivateData(TPrivacyCategory::Location));
		self::assertSame($bytes, $gif->toBinary());
		self::assertSame(4, $gif->clearPrivateData());
		self::assertSame(
			$this->file(
				$this->application(TGIF::NetscapeIdentity, "\x01\x05\x00", "\x02\x00\x00\x01\x00")
				. $this->application(TGIF::ICCIdentity, ...str_split($profile, 255))
				. $this->image()
			),
			$gif->toBinary()
		);
		self::assertSame([], $gif->getUnreadData());
		self::assertSame(0, $gif->clearPrivateData());
		self::assertSame($profile, $gif->getICCProfile());
	}

	public function testAProfileIsAsLongAsItsHeaderAndItsTagsSay()
	{
		$profile = ICCProfileBuilder::sRgb();
		$read = static fn (string $data): TGIF => TGIF::fromString(
			TGIF::Signature89a . pack('vv', 1, 1) . "\x00\x00\x00"
			. "\x21\xff\x0b" . TGIF::ICCIdentity . implode('', array_map(static fn (string $block): string => chr(strlen($block)) . $block, str_split($data, 255))) . "\x00"
			. "\x2c" . pack('vvvv', 0, 0, 1, 1) . "\x00\x02\x02\x44\x01\x00" . chr(TGIFBlockType::Trailer)
		);

		// A profile and no more: nothing is past it.
		self::assertSame([], $read($profile)->getUnreadData());

		// A header that states less than the tags reach: the tags are the profile's, and
		// the two bytes that pad the last of them to a whole number of four are not.
		$short = pack('N', 200) . substr($profile, 4);
		self::assertStringStartsWith('1 extension, 2 bytes: ', $read($short)->getUnreadData()['bytes after the color profile']);
		self::assertStringStartsWith('1 extension, 8 bytes: ', $read($short . 'SECRET')->getUnreadData()['bytes after the color profile']);
		self::assertStringStartsWith('1 extension, 6 bytes: ', $read($profile . 'SECRET')->getUnreadData()['bytes after the color profile']);

		// A header that states more than there is: all of it is the profile, and what a
		// profile holds that none of its tags does is reported as the profile's.
		$long = pack('N', strlen($profile) + 6) . substr($profile, 4);
		self::assertSame(['ICC profile data of unknown purpose'], array_keys($read($long . 'SECRET')->getUnreadData()));

		// A tag said to lie past the end is none, and says nothing of the length: here
		// the header states the table of tags alone, and the rest is past it.
		$count = unpack('N', $profile, 128)[1];
		$table = 132 + $count * 12;
		$broken = pack('N', $table) . substr($profile, 4, 128) . str_repeat('desc' . pack('NN', 0x7FFFFFF0, 64), $count) . substr($profile, $table);
		$gif = $read($broken);
		self::assertStringStartsWith(sprintf('1 extension, %d bytes: ', strlen($profile) - $table), $gif->getUnreadData()['bytes after the color profile']);
		$gif->clearPrivateData(TPrivacyCategory::UnknownBlock);
		self::assertSame(substr($broken, 0, $table), $gif->getICCProfile());

		// Bytes that are no profile are not measured as one; they are an unread carrier.
		self::assertSame(['ICC profile not read'], array_keys($read('SECRET that is no profile')->getUnreadData()));

		// A second profile is an unread carrier whole, and is not looked into.
		$gif = $read($profile);
		$gif->addExtension(TGIFExtension::application(TGIF::ICCIdentity . 'SECRET', $profile . 'SECRET'));
		self::assertSame(['metadata extensions not read'], array_keys($gif->getUnreadData()));
	}

	public function testALoopExtensionOfNoDefinedBlockKeepsNone()
	{
		// Built by a caller: a sub-block of no bytes, and one of a kind no application has.
		$gif = TGIF::fromString($this->file($this->image()));
		$gif->addExtension(new TGIFExtension(TGIFBlockType::ApplicationLabel, [TGIF::NetscapeIdentity, '', "\x03SECRET"]));
		self::assertStringStartsWith('1 extension, 7 bytes: ', $gif->getUnreadData()['loop extensions holding more than the loop']);
		$gif->clearPrivateData(TPrivacyCategory::UnknownBlock);
		self::assertSame([TGIF::NetscapeIdentity], $gif->getApplicationExtension(TGIF::NetscapeIdentity)->getSubBlocks());
		self::assertSame([], $gif->getUnreadData());
	}

	public function testBytesAfterTheImageDataAreReportedAndRemoved()
	{
		// After the end code, in the picture's own sub-blocks: no decoder reads on.
		$data = TGIFLZWCompressor::compress("\x00\x01\x02\x03", 2);
		$tail = 'SECRET after the end code';
		$frame = "\x2c" . pack('vvvv', 0, 0, 2, 2) . "\x00\x02";
		$bytes = $this->file(
			$frame . chr(strlen($data . $tail)) . $data . $tail . "\x00"
			. $this->control(5) . $frame . chr(strlen($data)) . $data . chr(6) . 'SECRET' . "\x00"
			. $this->image()
		);
		$gif = TGIF::fromString($bytes);
		self::assertSame($bytes, $gif->toBinary());
		$unread = $gif->getUnreadData();
		self::assertSame(['bytes after the image data'], array_keys($unread));
		self::assertSame('2 frames, 31 bytes: in the sub-blocks of the picture, past where it ends', $unread['bytes after the image data']);
		self::assertSame($unread, $gif->getUnreadData(TPrivacyCategory::UnknownBlock));
		self::assertSame([], $gif->getUnreadData(TPrivacyCategory::TrailingData | TPrivacyCategory::UnreadCarrier));

		// One category leaves them; unknown blocks, and everything, remove them and
		// leave the three pictures as they were.
		self::assertSame(0, $gif->clearPrivateData(TPrivacyCategory::Author));
		self::assertSame($bytes, $gif->toBinary());
		self::assertSame(1, $gif->clearPrivateData(TPrivacyCategory::UnknownBlock));
		self::assertSame($this->file($this->image() . $this->control(5) . $this->image() . $this->image()), $gif->toBinary());
		self::assertSame([], $gif->getUnreadData());
		self::assertSame(0, $gif->clearPrivateData());
	}

	public function testEveryKindOfExcessIsRemovedByItsOwnName()
	{
		// Two kinds in one file: each is listed once, and removing one leaves the other
		// until its own turn.
		$data = TGIFLZWCompressor::compress("\x00\x01\x02\x03", 2);
		$bytes = $this->file(
			$this->application('VENDORAPP10', 'SECRET-vendor')
			. $this->application(TGIF::XmpIdentity, '<a/>')
			. $this->application(TGIF::XmpIdentity, 'SECRET that is no packet')
			. $this->control(5, 'SECRET') . "\x2c" . pack('vvvv', 0, 0, 2, 2) . "\x00\x02" . chr(strlen($data) + 6) . $data . 'SECRET' . "\x00"
		);
		$gif = TGIF::fromString($bytes);
		self::assertSame(
			['XMP packet not read', 'application extensions of unknown purpose', 'metadata extensions not read', 'graphic control extensions longer than the format defines', 'bytes after the image data'],
			array_keys($gif->getUnreadData())
		);
		$found = (fn () => $this->findUnreadData())->call($gif);
		$found['bytes after the image data'][2]();
		self::assertSame(
			['XMP packet not read', 'application extensions of unknown purpose', 'metadata extensions not read', 'graphic control extensions longer than the format defines'],
			array_keys($gif->getUnreadData())
		);
		$found['application extensions of unknown purpose'][2]();
		self::assertSame(['XMP packet not read', 'metadata extensions not read', 'graphic control extensions longer than the format defines'], array_keys($gif->getUnreadData()));
		$gif->clearPrivateData();
		self::assertSame($this->file($this->control(5) . $this->image()), $gif->toBinary());
	}

	//
	// ─── Further copies ──────────────────────────────────────────────────────
	//

	public function testNoMoreFurtherCopiesAreListedThanAreRead()
	{
		// Forty packets after the first.  Every one was listed with a copy of its bytes,
		// for a scrub that reads sixteen.
		$copies = '';
		for ($i = 0; $i < 40; $i++) {
			$copies .= $this->rawPacket($this->packet([[TXMP::NS_DC, 'source', "SECRET-copy{$i}"], [TXMP::NS_EXIF, 'GPSLatitude', '51,30.04N']]));
		}
		$bytes = $this->file($this->rawPacket($this->packet([[TXMP::NS_TIFF, 'Orientation', '6']])) . $copies . $this->image());
		$gif = TGIF::fromString($bytes);

		$listed = (fn () => $this->findFurtherCopies())->call($gif);
		self::assertCount(TImageFile::MaxFurtherCopies, $listed);
		self::assertSame(range(1, 16), array_keys($listed));
		foreach ($listed as [$kind, $read, $write]) {
			self::assertSame('XMP', $kind);
			self::assertInstanceOf(\Closure::class, $read, 'the bytes are read when they are asked for');
			self::assertInstanceOf(\Closure::class, $write);
		}
		self::assertStringContainsString('SECRET-copy0', $listed[1][1]());

		// The ones past those are unread carriers: reported, and removed whole.
		$unread = $gif->getUnreadData();
		self::assertSame(['metadata extensions not read'], array_keys($unread));
		self::assertStringStartsWith('24 extensions, ', $unread['metadata extensions not read']);

		// A scrub of the location cleans the sixteen and leaves the rest as they are,
		$each = substr_count($bytes, 'GPSLatitude') / 40;
		self::assertSame(16, $gif->clearPrivateData(TPrivacyCategory::Location));
		$out = $gif->toBinary();
		self::assertSame(24 * $each, substr_count($out, 'GPSLatitude'));
		self::assertSame(40, substr_count($out, 'SECRET-copy'));
		// and a scrub of everything leaves the first packet alone.
		$gif->clearPrivateData();
		$out = TGIF::fromString($gif->toBinary());
		self::assertStringNotContainsString('SECRET', $out->toBinary());
		self::assertSame('6', $out->getXMP()->getProperty(TXMP::NS_TIFF, 'Orientation'));
		self::assertSame(1, $out->getFrameCount());
	}

	public function testAFurtherCopyIsWrittenBackInTheFormItHad()
	{
		$bytes = $this->file(
			$this->rawPacket('<first/>')
			. $this->rawPacket('<second/>')
			. $this->application('MGKIPTC0000', 'records')
			. $this->image()
		);
		$gif = TGIF::fromString($bytes);
		$listed = (fn () => $this->findFurtherCopies())->call($gif);
		self::assertSame([1 => 'XMP', 2 => 'IPTC'], array_map(static fn (array $copy): string => $copy[0], $listed));
		self::assertSame('<second/>', $listed[1][1]());
		self::assertSame('records', $listed[2][1]());

		// A packet goes back raw, a record set in sub-blocks, each where it stood.
		$listed[1][2]('<changed/>');
		$listed[2][2]('other');
		self::assertSame(
			$this->file($this->rawPacket('<first/>') . $this->rawPacket('<changed/>') . $this->application('MGKIPTC0000', 'other') . $this->image()),
			$gif->toBinary()
		);
		// A copy cleaned of all it held is removed.
		$listed[1][2]('');
		self::assertSame($this->file($this->rawPacket('<first/>') . $this->application('MGKIPTC0000', 'other') . $this->image()), $gif->toBinary());
		self::assertSame(1, $gif->getFrameCount());
	}

	//
	// ─── The frames are listed once ──────────────────────────────────────────
	//

	public function testTheFrameListFollowsEveryChangeToTheBlocks()
	{
		$gif = TGIF::fromString($this->file($this->control(1) . $this->image() . $this->control(2) . $this->image()));
		$frames = $gif->getFrames();
		self::assertCount(2, $frames);
		self::assertSame($frames[1], $gif->getFrame(1));
		self::assertSame(2, $gif->getFrameCount());
		self::assertSame(self::GlobalTable, $gif->getFramePalette(1));

		$added = new TGIFFrame();
		$added->setDelayTime(3);
		$gif->addFrame($added);
		self::assertSame(3, $gif->getFrameCount());
		self::assertSame($added, $gif->getFrame(2));

		self::assertTrue($gif->removeFrame(0));
		self::assertSame([2, 3], array_map(static fn (TGIFFrame $frame): int => $frame->getDelayTime(), $gif->getFrames()));
		self::assertFalse($gif->removeFrame(5));

		// Extensions come and go around them: a comment, the loop count, a packet, a profile.
		$gif->addComment('note');
		$gif->setLoopCount(2);
		$gif->setXmpText('<x/>');
		$gif->setICCProfile('profile');
		self::assertSame(2, $gif->getFrameCount());
		$gif->setXmpText('<y/>');
		$gif->setXmpText(null);
		$gif->setLoopCount(null);
		$gif->clearPrivateData(TPrivacyCategory::Description);
		self::assertSame([2, 3], array_map(static fn (TGIFFrame $frame): int => $frame->getDelayTime(), $gif->getFrames()));
		self::assertSame($added, $gif->getFrame(1));

		$gif->setBlocks([$added]);
		self::assertSame([$added], $gif->getFrames());
		$gif->setBlocks([]);
		self::assertSame(0, $gif->getFrameCount());
		self::assertNull($gif->getFrame(0));
	}

	//
	// ─── A file that cannot be rendered is refused as data is ───────────────
	//

	public function testAFileWithNoImageOrNoPixelsIsRefusedAsDataIs()
	{
		// No image at all.
		$gif = TGIF::fromString($this->file("\x21\xfe\x04note\x00"));
		try {
			$gif->getImage();
			self::fail('a file with no image was rendered');
		} catch (TIOException $e) {
			self::assertSame('GIF data is invalid: the file holds no image.', $e->getMessage());
		}

		// An image of no width: one catch of the exception a malformed file raises covers it.
		$gif = TGIF::fromString($this->file("\x2c" . pack('vvvv', 0, 0, 0, 2) . "\x00" . $this->lzwBlocks('', 2)));
		try {
			$gif->getImage();
			self::fail('an image of no width was rendered');
		} catch (TIOException $e) {
			self::assertSame('gif_frame_empty', $e->getErrorCode());
		}

		// No color table for the image to be shown in.
		$gif = TGIF::fromString(TGIF::Signature89a . pack('vv', 2, 2) . "\x00\x00\x00" . $this->image() . chr(TGIFBlockType::Trailer));
		try {
			$gif->getImage();
			self::fail('an image with no color table was rendered');
		} catch (TIOException $e) {
			self::assertSame('GIF data is invalid: frame 0 has neither a local color table nor a global one to render against.', $e->getMessage());
		}

		// A frame the caller asks for that the file does not have is the caller's mistake.
		self::expectException(TInvalidDataValueException::class);
		$gif->getFrameImage(3);
	}
}
