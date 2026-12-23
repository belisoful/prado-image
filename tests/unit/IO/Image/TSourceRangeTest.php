<?php

use Prado\Exceptions\TIOException;
use Prado\IO\Image\TSourceRange;
use Prado\IO\TStream;

/**
 * Unit tests for {@see TSourceRange}, a deferred `[offset, length]` window into a still-open
 * source stream that copies straight to a target.
 */
class TSourceRangeTest extends PHPUnit\Framework\TestCase
{
	public function testWriteToCopiesTheWindowToAStream()
	{
		$range = new TSourceRange(TStream::fromString('HEADER' . 'PAYLOAD' . 'TRAILER'), 6, 7);
		self::assertSame(7, $range->getLength());

		$target = TStream::fromMemory();
		self::assertSame(7, $range->writeTo($target));
		$target->rewind();
		self::assertSame('PAYLOAD', $target->getContents());
	}

	public function testWriteToAcceptsAResourceTarget()
	{
		$range = new TSourceRange(TStream::fromString('....abcXYZ....'), 7, 3);
		$target = fopen('php://temp', 'r+b');
		self::assertSame(3, $range->writeTo($target));
		rewind($target);
		self::assertSame('XYZ', (string) stream_get_contents($target));
		fclose($target);
	}

	public function testWriteToRejectsAnInvalidTarget()
	{
		$this->expectException(\Prado\Exceptions\TInvalidDataTypeException::class);
		(new TSourceRange(TStream::fromString('abc'), 0, 3))->writeTo('not a stream');
	}

	public function testReadMaterializesTheWindow()
	{
		$range = new TSourceRange(TStream::fromString('....abcXYZ....'), 7, 3);
		self::assertSame('XYZ', $range->read());
	}

	public function testASliceIsAPartOfTheRangeAndNeverMore()
	{
		$range = new TSourceRange(TStream::fromString('....0123456789....'), 4, 10);
		self::assertSame('234', $range->slice(2, 3)->read());
		self::assertSame('89', $range->slice(8, 100)->read(), 'cut where the range ends');
		self::assertSame('', $range->slice(50, 5)->read());
		self::assertSame('0123456789', $range->slice(-3, 10)->read(), 'and it does not start before it');
		self::assertSame(0, $range->slice(2, -4)->getLength());
		self::assertSame('0123', $range->withLength(4)->read());
	}

	public function testPatchesAreWrittenInPlaceOfTheSourcesBytes()
	{
		$range = new TSourceRange(TStream::fromString('....0123456789....'), 4, 10);
		$patched = $range->withPatches([[6, 'XY'], [1, 2]]);
		self::assertSame(10, $patched->getLength());
		self::assertSame("0\0\0" . '345XY89', $patched->read(), 'runs in any order, zeros by their count');
		self::assertSame('0123456789', $range->read(), 'the range they were added to is as it was');

		// A run is cut where the range ends, one that lies outside it is dropped, and
		// where two overlap the earlier is written whole.
		$cut = $range->withPatches([[8, 'ABCD'], [20, 'gone'], [-2, 'ab'], [3, 'pqr'], [4, 'STUV'], [4, 'x']]);
		self::assertSame('012pqrUVAB', $cut->read());

		// A slice carries the runs that lie in it, cut to it, and more may be added.
		self::assertSame("\0" . '345X', $patched->slice(2, 5)->read());
		self::assertSame("\0" . 'Z45X', $patched->slice(2, 5)->withPatches([[1, 'Z']])->read());
		self::assertSame('5XY8', $patched->slice(5, 4)->read());
	}

	public function testALongRunOfZerosIsWrittenAPieceAtATime()
	{
		$length = 2 * 1048576 + 10;
		$range = (new TSourceRange(TStream::fromString(str_repeat('a', $length)), 0, $length))->withPatches([[5, $length - 10]]);
		$target = TStream::fromMemory();
		self::assertSame($length, $range->writeTo($target));
		$target->rewind();
		// Compared whole and asserted as one answer: PHPUnit writes out every value an
		// assertion is given, a passing one too, and two megabytes of zeros are eight
		// written out, which took a coverage run past its memory limit.
		self::assertTrue($target->getContents() === 'aaaaa' . str_repeat("\0", $length - 10) . 'aaaaa', 'the run of zeros is written whole');
	}

	public function testARangeIsReadFromItsOffsetWhereverTheSourceStands()
	{
		// A window of the framework's own does not seek to an offset of zero: the bytes
		// came from wherever the source stood.
		$source = TStream::fromString('0123456789');
		$source->seek(7);
		self::assertSame('0123', (new TSourceRange($source, 0, 4))->read());
		$source->seek(9);
		$target = TStream::fromMemory();
		self::assertSame(3, (new TSourceRange($source, 0, 3))->writeTo($target));
		self::assertSame('012', (string) $target);
	}

	public function testASourceThatEndsBeforeTheRangeDoesIsRefusedAndNeverAShorterAnswer()
	{
		// The same window answered with the bytes there were and said nothing, so a
		// payload cut short was written back as a whole one.
		$range = new TSourceRange(TStream::fromString('0123456789'), 6, 40);
		foreach ([static fn () => $range->read(), static fn () => $range->writeTo(TStream::fromMemory()), static fn () => $range->slice(2, 30)->read()] as $index => $take) {
			try {
				$take();
				self::fail("take $index gave fewer bytes than the range has");
			} catch (\Prado\Exceptions\TIOException $e) {
				self::assertSame('imagefile_stream_failed', $e->getErrorCode());
				self::assertInstanceOf(\RuntimeException::class, $e->getPrevious(), 'what the stream said is kept');
			}
		}
		// A resource that is not a stream is no target.
		try {
			$range->writeTo(stream_context_create());
			self::fail('a stream context was written to');
		} catch (\Prado\Exceptions\TInvalidDataTypeException $e) {
			self::assertSame('streamio_target_invalid', $e->getErrorCode());
		}
	}

	public function testAnEditIsMadeWhenTheBytesAreTakenAndGoesWithEverySlice()
	{
		$source = TStream::fromString('....0123456789....');
		$range = new TSourceRange($source, 4, 10);
		$asked = [];
		$edited = $range->withPatches([[1, 'ab']])->withEdit(static function (string $bytes) use (&$asked): string {
			$asked[] = $bytes;
			return strrev($bytes);
		});
		self::assertSame([10, []], [$edited->getLength(), $asked], 'nothing is read until the bytes are taken');
		self::assertSame('9876543ba0', $edited->read());
		self::assertSame(['0ab3456789'], $asked, 'the edit is of the range as it was patched');
		self::assertSame('0123456789', $range->read(), 'which is as it was');
		// A slice of it, a slice of that, runs put over either, and an edit of an edit.
		self::assertSame('6543', $edited->slice(3, 4)->read());
		self::assertSame('54', $edited->slice(3, 4)->slice(1, 2)->read());
		self::assertSame('9876', $edited->withLength(4)->read());
		self::assertSame('6XY3', $edited->slice(3, 4)->withPatches([[1, 'XY']])->read());
		self::assertSame("6X\0" . '3', $edited->withPatches([[4, 'X'], [5, 1]])->slice(3, 4)->read());
		self::assertSame('3456', $edited->slice(3, 4)->withEdit(static fn (string $bytes): string => strrev($bytes))->read());
		// One function serves many ranges, told which it is given by the number of each.
		$numbered = static fn (string $bytes, int $number): string => str_repeat((string) $number, strlen($bytes));
		self::assertSame(['000', '777', '77'], [$range->slice(0, 3)->withEdit($numbered)->read(), $range->slice(0, 3)->withEdit($numbered, 7)->read(), $range->withEdit($numbered, 7)->slice(4, 2)->read()]);
		$target = TStream::fromMemory();
		self::assertSame(4, $edited->slice(3, 4)->writeTo($target));
		$target->rewind();
		self::assertSame('6543', $target->getContents());

		$this->expectException(\Prado\Exceptions\TIOException::class);
		$this->expectExceptionMessage('An edit of a range of 10 bytes gave back 9.');
		$range->withEdit(static fn (string $bytes): string => substr($bytes, 1))->read();
	}

	public function testCopyRangeReadsOnPastAReadThatGivesNothing()
	{
		// A read of nothing was taken for the end of the source, so a stream that had to
		// wait for its next bytes lost the picture data that lay past them.
		$source = new TestScriptedStream(['ab', '', 'cd', '', '']);
		$source->seekable = true;
		$target = TestIOHelper::memoryResource();
		self::assertSame(4, (new TSourceRange($source, 0, 4))->writeTo($target));
		self::assertSame('abcd', TestIOHelper::contents($target));
		// One that never ends and gives nothing is not waited on.
		$source = new TestScriptedStream(['ab']);
		$source->seekable = true;
		$source->eofWhenDrained = false;
		$this->expectException(TIOException::class);
		$this->expectExceptionMessage('gave nothing 16 times running');
		(new TSourceRange($source, 0, 4))->writeTo(TestIOHelper::memoryResource());
	}

	public function testRunsAddedLaterArePutAmongTheEarlierAsTheyWouldHaveBeenWhole()
	{
		// The runs are kept apart once given, so that a slice finds them by halving;
		// what is kept of a run still goes by where the run began.  Put among them by where
		// what was kept of them begins, a later run was written over an earlier one.
		$range = new TSourceRange(TStream::fromString(str_repeat('.', 20)), 0, 20);
		self::assertSame('AAAAABBBBBBBB.......', $range->withPatches([[0, 'AAAAA'], [3, 'BBBBBBBBBB']])->withPatches([[4, 'CCCCCC']])->read());
		self::assertSame('AAAA' . str_repeat("\0", 15) . '.', $range->withPatches([[0, 'AAAA'], [-1, 20]])->read(), 'two that begin at one place, in the order given');
		self::assertSame('AAABBBC...', $range->withPatches([[1, 'AAAAAAA'], [4, 'BBBBBBB']])->slice(5, 10)->withPatches([[3, 'CCCC']])->read(), 'and in a slice, as they began in it');
	}

	public function testASourceThatWasClosedIsRefusedAsOneThatCannotBeRead()
	{
		// A lazily opened file whose source was closed answers with the exception a file
		// that cannot be read is answered with, whatever the stream says of itself.
		$resource = fopen('php://temp', 'w+b');
		fwrite($resource, '0123456789');
		$stream = TStream::fromResource($resource, false);
		$range = new TSourceRange($stream, 2, 4);
		self::assertSame('2345', $range->read());
		fclose($resource);
		$refused = [];
		foreach (['read' => static fn () => $range->read(), 'write' => static fn () => $range->writeTo(TStream::fromMemory()), 'slice' => static fn () => $range->slice(1, 2)->read()] as $how => $take) {
			try {
				$take();
				$refused[$how] = 'bytes';
			} catch (\Prado\Exceptions\TIOException $e) {
				$refused[$how] = $e->getErrorCode();
			}
		}
		self::assertSame(array_fill_keys(array_keys($refused), 'imagefile_stream_failed'), $refused);
	}

	public function testATargetThatStopsTakingBytesIsRefused()
	{
		$range = (new TSourceRange(TStream::fromString('0123456789'), 0, 10))->withPatches([[2, 'XYZ']]);
		try {
			$range->writeTo(new TChunkedWriteStream(0));
			self::fail('a write that took nothing was reported as made');
		} catch (\Prado\Exceptions\TIOException $e) {
			self::assertSame('imagefile_stream_failed', $e->getErrorCode());
		}
		// Where the first bytes are a patch's, it is this class that finds the write refused.
		$patched = (new TSourceRange(TStream::fromString('0123456789'), 0, 10))->withPatches([[0, 'XYZ']]);
		try {
			$patched->writeTo(new TChunkedWriteStream(0));
			self::fail('a patch that was not taken was reported as written');
		} catch (\Prado\Exceptions\TIOException $e) {
			self::assertSame('streamio_write_failed', $e->getErrorCode());
		}
		// One that takes a byte at a time gets them all, the patch included.
		$slow = new TChunkedWriteStream(1);
		self::assertSame(10, $range->writeTo($slow));
		self::assertSame('01XYZ56789', (string) $slow);
	}
}
