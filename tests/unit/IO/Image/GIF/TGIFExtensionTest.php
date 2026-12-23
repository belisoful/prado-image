<?php

use Prado\Exceptions\TInvalidDataTypeException;
use Prado\Exceptions\TInvalidDataValueException;
use Prado\IO\Image\GIF\TGIFBlockType;
use Prado\IO\Image\GIF\TGIFExtension;
use Prado\IO\Image\TGIF;

/**
 * Unit tests for what {@see TGIFExtension} knows of a chain of data sub-blocks: where a
 * reader that goes by their lengths alone ends it, whether a payload written without
 * them is read back as it is, and how a chain is cut to a length of its data.
 */
class TGIFExtensionTest extends PHPUnit\Framework\TestCase
{
	public function testAChainEndsAtItsZeroLengthBlock()
	{
		// Two sub-blocks of three and one bytes, then the terminator, then what follows.
		$bytes = "\x03abc\x01d\x00\x2c";
		self::assertSame(7, TGIFExtension::chainEnd($bytes));
		// From the second sub-block the walk comes to the same end,
		self::assertSame(7, TGIFExtension::chainEnd($bytes, 4));
		// and from inside the first it is another chain: 'a' is 97, and the bytes end first.
		self::assertNull(TGIFExtension::chainEnd($bytes, 1));

		self::assertSame(1, TGIFExtension::chainEnd("\x00"));
		self::assertNull(TGIFExtension::chainEnd(''));
		self::assertNull(TGIFExtension::chainEnd("\x05ab"), 'a sub-block cut short has no end');
		self::assertNull(TGIFExtension::chainEnd("\x02ab"), 'a chain with no terminator has no end');
	}

	public function testTheWalkThroughAnyTextEndsAtTheLastByteOfTheMagicTrailer()
	{
		// The trailer is built for this: wherever in it the walk lands, the length it
		// reads there takes it to the trailer's last zero.
		mt_srand(20261201);
		for ($length = 0; $length < 600; $length++) {
			$text = '';
			for ($i = 0; $i < $length; $i++) {
				$text .= chr(mt_rand(1, 255));
			}
			self::assertTrue(TGIFExtension::canBeRaw($text));
			self::assertSame($length + 258, TGIFExtension::chainEnd($text . TGIFExtension::MagicTrailer . "\x2c"), "length={$length}");
		}
	}

	public function testAPayloadTheWalkEndsInsideCannotBeWrittenRaw()
	{
		// The walk reads 3, steps over 'abc' and lands on a zero: for every reader of the
		// file the extension ends there, and the rest of the payload is the next block.
		$payload = "\x03abc\x00<the rest>";
		self::assertFalse(TGIFExtension::canBeRaw($payload));
		// A zero the walk steps over ends nothing.
		self::assertTrue(TGIFExtension::canBeRaw("\x03a\x00c<the rest>"));

		// Written raw it would not be read back, so it is written in sub-blocks, which
		// hold any byte.
		$extension = TGIFExtension::rawApplication(TGIF::XmpIdentity, $payload);
		self::assertTrue($extension->getIsRaw());
		self::assertSame(
			"\x21\xff\x0b" . TGIF::XmpIdentity . chr(strlen($payload)) . $payload . "\x00",
			$extension->toBinary()
		);

		// In a file, it is read back as the payload it was.
		$gif = TGIF::Signature89a . pack('vv', 1, 1) . "\x00\x00\x00" . $extension->toBinary()
			. "\x2c" . pack('vvvv', 0, 0, 1, 1) . "\x00\x02\x02\x44\x01\x00" . chr(TGIFBlockType::Trailer);
		$read = TGIF::fromString($gif);
		self::assertSame($payload, $read->getXmpText());
		self::assertSame(1, $read->getFrameCount());
		self::assertSame($gif, $read->toBinary());

		// A payload the walk goes through is written raw, as before.
		$raw = TGIFExtension::rawApplication(TGIF::XmpIdentity, '<x/>');
		self::assertSame("\x21\xff\x0b" . TGIF::XmpIdentity . '<x/>' . TGIFExtension::MagicTrailer, $raw->toBinary());
	}

	public function testSubBlocksAreCutToALengthOfTheirData()
	{
		$blocks = ['abc', 'defg', 'hi'];
		self::assertSame($blocks, TGIFExtension::truncateSubBlocks($blocks, 9));
		self::assertSame($blocks, TGIFExtension::truncateSubBlocks($blocks, 100));
		self::assertSame(['abc', 'defg', 'h'], TGIFExtension::truncateSubBlocks($blocks, 8));
		self::assertSame(['abc', 'defg'], TGIFExtension::truncateSubBlocks($blocks, 7));
		self::assertSame(['abc', 'de'], TGIFExtension::truncateSubBlocks($blocks, 5));
		self::assertSame(['a'], TGIFExtension::truncateSubBlocks($blocks, 1));
		self::assertSame([], TGIFExtension::truncateSubBlocks($blocks, 0));
		self::assertSame([], TGIFExtension::truncateSubBlocks($blocks, -3));
		self::assertSame([], TGIFExtension::truncateSubBlocks([], 4));
	}

	public function testAnExtensionIsRefusedForWhatItCannotBeWrittenWith()
	{
		// A graphic control of fewer than its four bytes was written, and no reader opened
		// the file; a sub-block that is no string was found out only when it was.
		$control = new TGIFExtension(TGIFBlockType::GraphicControlLabel, ["\x00\x05", "\x00\x00"]);
		$comment = TGIFExtension::comment('abc');
		$refused = [];
		foreach ([
			static fn () => new TGIFExtension(TGIFBlockType::GraphicControlLabel),
			static fn () => new TGIFExtension(TGIFBlockType::GraphicControlLabel, ["\x04"]),
			static fn () => new TGIFExtension(TGIFBlockType::CommentLabel, [['no string']]),
			static fn () => $control->setSubBlocks(["\x00\x05", "\x00"]),
			static fn () => $control->setData("\x00\x05"),
			static fn () => $comment->setLabel(TGIFBlockType::GraphicControlLabel),
		] as $index => $call) {
			try {
				$call();
			} catch (TInvalidDataTypeException | TInvalidDataValueException $e) {
				$refused[$index] = $e->getMessage();
			}
		}
		self::assertSame([
			'A GIF graphic control extension holds four bytes; 0 were given.',
			'A GIF graphic control extension holds four bytes; 1 were given.',
			'A GIF sub-block list holds a array; every entry must be a string of bytes.',
			'A GIF graphic control extension holds four bytes; 3 were given.',
			'A GIF graphic control extension holds four bytes; 2 were given.',
			'A GIF graphic control extension holds four bytes; 3 were given.',
		], $refused);
		self::assertSame(["\x00\x05", "\x00\x00"], $control->getSubBlocks());
		self::assertSame([TGIFBlockType::CommentLabel, 'abc'], [$comment->getLabel(), $comment->getData()]);
		$comment->setData('abcd');
		$comment->setLabel(TGIFBlockType::GraphicControlLabel);
		self::assertSame("\x21\xf9\x04abcd\x00", $comment->toBinary());
	}

	public function testOnlyAnApplicationOfElevenBytesIsWrittenRaw()
	{
		// The raw form is told by the eleven bytes of the identity: under any other name, or
		// another label, it is read as sub-blocks, and the payload's bytes as their lengths.
		$long = TGIFExtension::rawApplication(TGIF::XmpIdentity, '<x/>');
		$long->setSubBlocks([TGIF::XmpIdentity . '!', '<x/>']);
		self::assertSame("\x21\xff\x0c" . TGIF::XmpIdentity . "!\x04<x/>\x00", $long->toBinary());
		$other = TGIFExtension::rawApplication(TGIF::XmpIdentity, '<x/>');
		$other->setLabel(TGIFBlockType::CommentLabel);
		self::assertSame("\x21\xfe\x0b" . TGIF::XmpIdentity . "\x04<x/>\x00", $other->toBinary());
	}
}
