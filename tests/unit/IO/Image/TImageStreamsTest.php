<?php

use Belisoful\Image\Meta\EXIF;
use Belisoful\Image\TIFF\TIFFDataType;
use Belisoful\Image\TIFFImage;
use Prado\Exceptions\TIOException;
use Prado\IO\Image\TImageStreams;
use Prado\IO\Stream\TFreeSpaceStream;
use Prado\IO\Stream\TReservedSpaceMode;
use Prado\IO\Stream\TReservedSpaceStream;
use Prado\IO\Stream\TStreamDecorator;
use Prado\IO\TStream;
use Psr\Http\Message\StreamInterface;

/**
 * The private-spaces bridge: EXIF and TIFFImage hand their composed bytes to the framework's
 * reserved/free-space stream decorators, so a consumer can edit an EXIF or TIFF while the
 * maker notes — pinned at their original offsets — are protected exactly as the writer
 * protects them.
 */
class TImageStreamsTest extends PHPUnit\Framework\TestCase
{
	private const MAKER = 'MAKERNOTE-PRIVATE-BYTES-1234567890';

	/**
	 * A parsed EXIF whose maker note carries a real on-disk offset (so it is pinned). A
	 * freshly built tag has no offset to preserve, which is why the source is reparsed.
	 */
	private function exifWithMakerNote(): EXIF
	{
		$build = new EXIF();
		$build->setValueByName('Make', 'TestCam');
		$build->getExifIfd(true)->setTagValues(EXIF::MakerNoteTag, TIFFDataType::Undefined, self::MAKER);
		return EXIF::fromSegment($build->toBinary());   // reparse: pinMakernote() runs
	}

	public function testReservedSpaceLandsExactlyOnTheMakerNote()
	{
		$exif = $this->exifWithMakerNote();
		$bytes = $exif->toBinary();
		$spaces = $exif->getReservedSpaces();

		self::assertCount(1, $spaces);
		[$offset, $length] = $spaces[0];
		self::assertSame(strlen(self::MAKER), $length);
		// The reserved range indexes the composed output, past the 'Exif\0\0' signature.
		self::assertSame(self::MAKER, substr($bytes, $offset, $length));
		self::assertGreaterThanOrEqual(strlen($exif->getSignature()), $offset);

		// A built-but-never-parsed maker note has no offset to pin, so nothing is reserved.
		$fresh = new EXIF();
		$fresh->getExifIfd(true)->setTagValues(EXIF::MakerNoteTag, TIFFDataType::Undefined, self::MAKER);
		self::assertSame([], $fresh->getReservedSpaces());
	}

	public function testSkipModeWritesThroughButPreservesTheMakerNote()
	{
		$exif = $this->exifWithMakerNote();
		$bytes = $exif->toBinary();
		[$offset, $length] = $exif->getReservedSpaces()[0];

		$stream = TImageStreams::toReservedSpaceStream($exif, TReservedSpaceMode::Skip);
		self::assertInstanceOf(TReservedSpaceStream::class, $stream);
		$stream->seek(0);
		// Skip consumes the whole input, laying it into the free space and jumping the
		// reserved gap (writing the remainder past it), so every byte is accounted for.
		$written = $stream->write(str_repeat('X', strlen($bytes)));
		$after = (string) $stream->getStream();

		// The maker note is byte-identical; the free bytes on either side were clobbered.
		self::assertSame(strlen($bytes), $written);
		self::assertSame(self::MAKER, substr($after, $offset, $length));
		self::assertSame('X', $after[$offset - 1], 'a free byte before the reserved region was overwritten');
		self::assertSame('X', $after[$offset + $length], 'a free byte after it was overwritten');
	}

	public function testClipModeStopsAtTheReservedBoundary()
	{
		$exif = $this->exifWithMakerNote();
		[$offset, $length] = $exif->getReservedSpaces()[0];

		// The default mode is Clip.
		$stream = TImageStreams::toReservedSpaceStream($exif);
		self::assertSame(TReservedSpaceMode::Clip, $stream->getMode());

		// A write reaching the reserved space stops at its boundary.
		$stream->seek($offset - 3);
		self::assertSame(3, $stream->write('ABCDEF'), 'clipped at the reserved boundary');

		// A write starting inside the reserved space handles nothing.
		$stream->seek($offset + 1);
		self::assertSame(0, $stream->write('ZZZ'));

		self::assertSame(self::MAKER, substr((string) $stream->getStream(), $offset, $length));
	}

	public function testTheStreamItselfNeverReadsTheBlockBackWhole()
	{
		// The framework keeps the reserved ranges from a read as from a write, so what the
		// stream reads is not the block: the stream underneath is.
		$exif = $this->exifWithMakerNote();
		$bytes = $exif->toBinary();
		[$offset, $length] = $exif->getReservedSpaces()[0];

		$clip = TImageStreams::toReservedSpaceStream($exif);
		$clip->seek(0);
		self::assertSame(substr($bytes, 0, $offset), $clip->getContents(), 'Clip stops before the maker note');
		self::assertSame($bytes, (string) $clip->getStream());

		$skip = TImageStreams::toReservedSpaceStream($exif, TReservedSpaceMode::Skip);
		$skip->seek(0);
		self::assertSame(substr($bytes, 0, $offset) . substr($bytes, $offset + $length), $skip->getContents(), 'Skip leaves the maker note out');
		self::assertSame($bytes, (string) $skip->getStream());

		$fail = TImageStreams::toReservedSpaceStream($exif, TReservedSpaceMode::Fail);
		$fail->seek(0);
		try {
			$fail->getContents();
			self::fail('Fail read across the maker note');
		} catch (TIOException $e) {
			self::assertSame($bytes, (string) $fail->getStream());
		}

		// And the stream is over a copy: nothing written to it reaches the object.
		$skip->seek(0);
		$skip->write(str_repeat('X', 8));
		self::assertSame($bytes, $exif->toBinary());
	}

	public function testFailModeThrowsOnAnOverlappingWrite()
	{
		$exif = $this->exifWithMakerNote();
		[$offset] = $exif->getReservedSpaces()[0];

		$stream = TImageStreams::toReservedSpaceStream($exif, TReservedSpaceMode::Fail);
		$stream->seek($offset - 2);
		self::expectException(TIOException::class);
		$stream->write('AAAAAA');
	}

	public function testFreeSpaceViewExcludesTheMakerNote()
	{
		$exif = $this->exifWithMakerNote();
		$bytes = $exif->toBinary();
		[, $length] = $exif->getReservedSpaces()[0];

		$stream = TImageStreams::toFreeSpaceStream($exif);
		self::assertInstanceOf(TFreeSpaceStream::class, $stream);
		self::assertSame(strlen($bytes) - $length, $stream->getSize());
		$contents = (string) $stream;
		self::assertStringNotContainsString(self::MAKER, $contents);
		self::assertSame(strlen($bytes) - $length, strlen($contents));
	}

	public function testEmptyWhenThereAreNoPrivateSpaces()
	{
		// An EXIF with no maker note reserves nothing; the whole stream is free.
		$exif = new EXIF();
		$exif->setValueByName('Make', 'TestCam');
		self::assertSame([], $exif->getReservedSpaces());

		$bytes = $exif->toBinary();
		$free = TImageStreams::toFreeSpaceStream($exif);
		self::assertSame(strlen($bytes), $free->getSize());
		self::assertSame(bin2hex($bytes), bin2hex((string) $free));

		// A reserved-space stream with no reserved ranges writes straight through.
		$reserved = TImageStreams::toReservedSpaceStream($exif);
		$reserved->seek(0);
		self::assertSame(strlen($bytes), $reserved->write(str_repeat('Y', strlen($bytes))));
	}

	public function testTiffContainerBridgesToItsExif()
	{
		// A bare-TIFF (signature '') carrying a pinned maker note, loaded as a TIFF file.
		$tiffBytes = $this->exifWithMakerNote()->getTiff()->toBinary();
		$tiff = TIFFImage::fromString($tiffBytes);

		$spaces = $tiff->getReservedSpaces();
		self::assertCount(1, $spaces);
		[$offset, $length] = $spaces[0];
		// No signature on a TIFF file, so the offset indexes the file directly.
		self::assertSame(self::MAKER, substr($tiff->toBinary(), $offset, $length));

		$stream = TImageStreams::toReservedSpaceStream($tiff, TReservedSpaceMode::Skip);
		$stream->seek(0);
		$stream->write(str_repeat('X', strlen($tiff->toBinary())));
		self::assertSame(self::MAKER, substr((string) $stream->getStream(), $offset, $length));

		self::assertInstanceOf(TFreeSpaceStream::class, TImageStreams::toFreeSpaceStream($tiff));
	}

	public function testTiffWithoutExifReservesNothing()
	{
		$tiff = new TIFFImage();
		self::assertSame([], $tiff->getReservedSpaces());
	}

	public function testAStreamHoldsEveryByteOrIsRefused(): void
	{
		// The framework's temporary stream is a file past two megabytes, and a full directory
		// takes part of what it is given.
		$exif = $this->exifWithMakerNote();
		TImageStreamsTestFilling::$room = PHP_INT_MAX;
		self::assertSame($exif->toBinary(), $this->written(TImageStreamsTestFilling::toReservedSpaceStream($exif, TReservedSpaceMode::Skip)->getStream()));
		TImageStreamsTestFilling::$room = 16;
		foreach (['toReservedSpaceStream', 'toFreeSpaceStream'] as $make) {
			try {
				TImageStreamsTestFilling::$make($exif);
				self::fail("$make() gave a stream that holds part of the bytes.");
			} catch (TIOException $e) {
				self::assertSame('imagestreams_write_incomplete', $e->getErrorCode());
			}
		}
	}

	private function written(StreamInterface $stream): string
	{
		self::assertSame(0, $stream->tell());
		return $stream->getContents();
	}
}

/** Takes seven bytes at a time, and none past the room it has. */
class TImageStreamsTestFilling extends TImageStreams
{
	public static int $room = 0;

	protected static function openTemporaryStream(): StreamInterface
	{
		return new class (TStream::fromTemp(), self::$room) extends TStreamDecorator {
			public function __construct(StreamInterface $stream, private int $room)
			{
				parent::__construct($stream);
			}

			public function write(string $string): int
			{
				$taken = min(7, $this->room, strlen($string));
				$this->room -= $taken;
				return $taken === 0 ? 0 : parent::write(substr($string, 0, $taken));
			}
		};
	}
}
