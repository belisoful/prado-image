<?php

use Prado\IO\Image\Meta\TJFXX;
use Prado\IO\Image\Meta\TJFIF;
use Prado\IO\Image\ICC\TICCProfile;
use Prado\IO\Image\BMFF\TBMFFBox;
use Prado\IO\Image\TPhotoshop8BIM;
use Prado\IO\Image\TJXL;
use Prado\IO\Image\TBMFF;
use Prado\IO\Image\TAVI;
use Prado\IO\Image\TGIF;
use Prado\IO\Image\TPNG;
use Prado\IO\Image\TSourceReader;
use Prado\IO\Stream\TStreamDecorator;
use Prado\Exceptions\TInvalidDataTypeException;
use Prado\Exceptions\TInvalidDataValueException;
use Prado\Exceptions\TIOException;
use Prado\IO\Image\Meta\TEXIF;
use Prado\IO\Image\Meta\TEXIFAudio;
use Prado\IO\Image\Meta\TIPTC;
use Prado\IO\Image\Meta\TIPTCTags;
use Prado\IO\Image\Meta\TPictureInfo;
use Prado\IO\Image\Meta\TPIM;
use Prado\IO\Image\Meta\TXMP;
use Prado\IO\Image\TIFF\TTIFFDataType;
use Prado\IO\Image\TIFF\TTIFFDocument;
use Prado\IO\Image\TJPEG;
use Prado\IO\Image\TPhotoshopIRB;
use Prado\IO\Image\TPhotoshopResource;
use Prado\IO\Image\TTIFF;
use Prado\IO\Stream\TBinaryStream;
use Prado\IO\Stream\TCachingStream;
use Prado\IO\Stream\TDroppingStream;
use Prado\IO\Stream\TLazyOpenStream;
use Prado\IO\Stream\TLimitStream;
use Prado\IO\TStream;

class TStreamIOTest extends PHPUnit\Framework\TestCase
{
	private function jpegBytes(): string
	{
		$im = imagecreatetruecolor(12, 9);
		ob_start();
		imagejpeg($im);
		return ob_get_clean();
	}

	private function sampleExif(): TEXIF
	{
		$exif = new TEXIF();
		$exif->setValueByName('Make', 'PradoCam');
		$exif->getExifIfd(true)->setTagValues(33434, TTIFFDataType::URational, [[1, 250]]);
		return $exif;
	}

	public function testJpegFromStreamVariants()
	{
		$bytes = $this->jpegBytes();

		// TStream, TBinaryStream decorator, and a raw PHP resource all parse alike.
		$fromTStream = TJPEG::fromStream(TStream::fromString($bytes));
		$fromBinary = TJPEG::fromStream(new TBinaryStream(TStream::fromString($bytes)));
		$resource = fopen('php://memory', 'w+b');
		fwrite($resource, $bytes);
		$fromResource = TJPEG::fromStream($resource);
		fclose($resource);

		foreach ([$fromTStream, $fromBinary, $fromResource] as $jpeg) {
			self::assertSame(12, $jpeg->getWidth());
			self::assertSame(9, $jpeg->getHeight());
		}
	}

	public function testAStreamThatHasNothingYetIsNotTakenToHaveEnded()
	{
		// PHP's own whole-stream reads stop at the first read that gives nothing, which a
		// socket or a pipe gives before its next bytes have come: the file was read as its
		// first part, and a part of a file is often a file that reads.
		$bytes = $this->jpegBytes();
		$stalling = new TestScriptedStream(['', substr($bytes, 0, 100), '', substr($bytes, 100)]);
		self::assertSame(bin2hex($bytes), bin2hex(TJPEG::fromStream($stalling)->toBinary()));

		// One that gives nothing and never says it has ended is refused after a bounded
		// number of tries, and not waited on.
		$endless = new TestScriptedStream([$bytes]);
		$endless->eofWhenDrained = false;
		$sources = ['a stream' => $endless];
		if (defined('STREAM_PF_UNIX')) {
			[$near, $far] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
			fwrite($far, $bytes);
			stream_set_blocking($near, false);
			$sources['a socket whose other end is still open'] = $near;
		}
		foreach ($sources as $what => $source) {
			try {
				TJPEG::fromStream($source);
				self::fail("$what was read as a whole file");
			} catch (TIOException $e) {
				self::assertSame('streamio_source_stalled', $e->getErrorCode(), $what);
				self::assertStringContainsString('gave nothing ' . TJPEG::MaxEmptyReads . ' times running and does not say it has ended', $e->getMessage(), $what);
			}
		}
		if (isset($far, $near)) {
			fclose($far);
			fclose($near);
		}
	}

	public function testJpegWriteToStreamAndResource()
	{
		$jpeg = TJPEG::fromString($this->jpegBytes());
		$expected = $jpeg->toBinary();

		$stream = TStream::fromString('');
		self::assertSame(strlen($expected), $jpeg->writeTo($stream));
		$stream->rewind();
		self::assertSame(bin2hex($expected), bin2hex($stream->getContents()));

		$resource = fopen('php://memory', 'w+b');
		self::assertSame(strlen($expected), $jpeg->writeTo($resource));
		rewind($resource);
		self::assertSame(bin2hex($expected), bin2hex(stream_get_contents($resource)));
		fclose($resource);
	}

	public function testTiffRoundTripThroughStreams()
	{
		$exif = $this->sampleExif();
		$tiff = TTIFF::fromString($exif->getTiff()->toBinary());

		$stream = TStream::fromMemory('w+b');
		$tiff->writeTo($stream);
		$stream->rewind();
		$reparsed = TTIFF::fromStream($stream);
		self::assertSame('PradoCam', $reparsed->getEXIF()->getMake());
	}

	public function testTiffDocumentWindowedStream()
	{
		// The document reads from the stream's current position, so a TLimitStream
		// window inside a larger buffer scopes the parse.
		$tiffBytes = $this->sampleExif()->getTiff()->toBinary();
		$buffer = 'JUNKPREFIX--' . $tiffBytes . '--TRAILING';
		$window = new TLimitStream(TStream::fromString($buffer), strlen($tiffBytes), 12);

		$document = TTIFFDocument::fromStream($window);
		self::assertSame('PradoCam', $document->getIfd(0)->getTagValue(271));
	}

	public function testExifFromStreamAutoDetectsForm()
	{
		$exif = $this->sampleExif();

		$segment = TEXIF::fromStream(TStream::fromString($exif->toBinary()));   // Exif signature
		self::assertSame('PradoCam', $segment->getMake());

		$bare = TEXIF::fromStream(TStream::fromString($exif->getTiff()->toBinary()));   // bare TIFF
		self::assertSame('PradoCam', $bare->getMake());

		$written = TStream::fromString('');
		$exif->writeTo($written);
		$written->rewind();
		self::assertSame('PradoCam', TEXIF::fromStream($written)->getMake());
	}

	public function testMetadataClassesStreamRoundTrips()
	{
		$irb = new TPhotoshopIRB();
		$irb->setResource(new TPhotoshopResource(TPhotoshopResource::Url, 'https://stream.example'));
		$stream = TStream::fromString('');
		$irb->writeTo($stream);
		$stream->rewind();
		$reIrb = TPhotoshopIRB::fromStream($stream);
		self::assertSame('https://stream.example', $reIrb->getResource(TPhotoshopResource::Url)->decodeText());

		$xmp = TXMP::blank();
		$xmp->setTitle('Streamed');
		$stream = TStream::fromString('');
		$xmp->writeTo($stream);
		$stream->rewind();
		self::assertSame('Streamed', TXMP::fromStream($stream)->getTitle());

		$pim = new TPIM();
		$pim->setEntry(0x0009, 7);
		$stream = TStream::fromString('');
		$pim->writeTo($stream);
		$stream->rewind();
		self::assertSame(7, TPIM::fromStream($stream)->getEntryValue(0x0009));

		$info = new TPictureInfo();
		$info->setHeader('[picture info]');
		$info->setText("\r\nMode=Fine\r\n[end]");
		$stream = TStream::fromString('');
		$info->writeTo($stream);
		$stream->rewind();
		self::assertSame(['Mode' => 'Fine'], TPictureInfo::fromStream($stream)->getFields());

		$iptc = new TIPTC();
		$iptc[TIPTCTags::ObjectName] = 'Stream Title';
		$stream = TStream::fromString('');
		$iptc->writeTo($stream);
		$stream->rewind();
		$reIptc = TIPTC::parse($stream);
		self::assertSame('Stream Title', $reIptc[TIPTCTags::ObjectName]);
	}

	public function testBinaryStreamAsWriteTarget()
	{
		// A TBinaryStream is a PSR-7 decorator, so it serves as a write target too.
		$exif = $this->sampleExif();
		$inner = TStream::fromMemory('w+b');
		$binary = new TBinaryStream($inner);
		$exif->writeTo($binary);
		$inner->rewind();
		self::assertSame('PradoCam', TEXIF::fromStream($inner)->getMake());
	}

	public function testWriteToHonorsPartialWritesAndStalls()
	{
		$jpeg = TJPEG::fromString($this->jpegBytes());
		$expected = $jpeg->toBinary();

		// A stream taking only a few bytes per call is written in as many calls as it
		// takes, and the bytes arrive in order.
		$trickle = new TChunkedWriteStream(5);
		self::assertSame(strlen($expected), $jpeg->writeTo($trickle));
		self::assertSame(bin2hex($expected), bin2hex($trickle->buffer));
		self::assertSame((int) ceil(strlen($expected) / 5), $trickle->writes);

		// A call is handed all there is to write, and once the stream has taken less than
		// it was given, a bounded piece of the rest: handed all of the rest every time,
		// the rest was copied for every call, the square of their count.
		$long = TJPEG::fromString($this->jpegBytes() . str_repeat('t', 300000));
		$slow = new TChunkedWriteStream(4000);
		self::assertSame(strlen($long->toBinary()), $long->writeTo($slow));
		self::assertSame(bin2hex($long->toBinary()), bin2hex($slow->buffer));
		self::assertSame([strlen($long->toBinary()), TJPEG::WriteSize], [$slow->largest, $slow->largestAfterFirst]);

		// A stream that stops accepting bytes raises rather than looping forever.
		$stalled = new TChunkedWriteStream(0);
		try {
			$jpeg->writeTo($stalled);
			self::fail('writeTo accepted a stream that never wrote');
		} catch (TIOException $e) {
			self::assertSame('streamio_write_failed', $e->getErrorCode());
		}
	}

	public function testAStreamOfComposedOutputHoldsEveryByteOrIsRefused()
	{
		// The framework's temporary stream is a file past two megabytes, and a full
		// directory takes part of what it is given: a stream that ends early is refused.
		$exif = $this->sampleExif();
		$bytes = $exif->toBinary();
		$tiff = TFillingTemporaryTiff::fromString($exif->getTiff()->toBinary());
		$held = TFillingTemporaryExif::fromSegment($bytes);
		self::assertInstanceOf(TFillingTemporaryExif::class, $held);

		TFillingTemporaryTiff::$room = TFillingTemporaryExif::$room = 1 << 20;
		self::assertSame(bin2hex($tiff->toBinary()), bin2hex((string) $tiff->toStream()));
		self::assertSame(0, $tiff->toStream()->tell());
		self::assertSame(bin2hex($bytes), bin2hex((string) $held->toFreeSpaceStream()));
		self::assertSame(bin2hex($bytes), bin2hex((string) $held->toReservedSpaceStream()));
		// Nothing is written for no bytes, and the stream is handed back as it was opened.
		self::assertSame('', (string) TFillingTemporaryTiff::emptyStream());

		TFillingTemporaryTiff::$room = TFillingTemporaryExif::$room = 16;
		$refused = [];
		foreach ([
			'toStream' => static fn () => $tiff->toStream(),
			'tiff reserved' => static fn () => $tiff->toReservedSpaceStream(),
			'tiff free' => static fn () => $tiff->toFreeSpaceStream(),
			'exif reserved' => static fn () => $held->toReservedSpaceStream(),
			'exif free' => static fn () => $held->toFreeSpaceStream(),
		] as $name => $make) {
			try {
				$make();
				$refused[$name] = 'a stream that holds part of the bytes';
			} catch (TIOException $e) {
				$refused[$name] = $e->getErrorCode();
			}
		}
		self::assertSame(array_fill_keys(array_keys($refused), 'streamio_write_failed'), $refused);
	}

	public function testInvalidTargetsAndSources()
	{
		$jpeg = TJPEG::fromString($this->jpegBytes());
		try {
			$jpeg->writeTo('a plain string is not a write target');
			self::fail('writeTo accepted a string target');
		} catch (TInvalidDataTypeException $e) {
			self::assertSame('streamio_target_invalid', $e->getErrorCode());
		}

		self::expectException(TInvalidDataTypeException::class);
		TTIFFDocument::fromStream(12345);
	}

	public function testAResourceThatIsNoStreamIsNotAByteSource()
	{
		$context = stream_context_create();
		$closed = fopen('php://memory', 'w+b');
		fclose($closed);
		$bytes = $this->jpegBytes();
		$tiff = TTIFF::fromImage(imagecreatetruecolor(4, 4))->toBinary();
		// Each of these was a TypeError out of PHP's own stream functions.
		$calls = [
			'a JPEG read' => static fn ($value) => TJPEG::fromStream($value),
			'a JPEG read lazily' => static fn ($value) => TJPEG::fromStreamLazy($value),
			'a JPEG written' => static fn ($value) => TJPEG::fromString($bytes)->writeTo($value),
			'a JPEG streamed' => static fn ($value) => TJPEG::fromString($bytes)->streamTo($value),
			'a RIFF container read lazily' => static fn ($value) => \Prado\IO\Image\TRIFF::fromStreamLazy($value, []),
			'a TIFF read lazily' => static fn ($value) => TTIFF::fromStreamLazy($value),
			'a TIFF streamed' => static fn ($value) => TTIFF::fromString($tiff)->streamTo($value),
			'a document read' => static fn ($value) => TTIFFDocument::fromStream($value),
			'a document scanned' => static fn ($value) => TTIFFDocument::scanStream($value),
			'an Exif block read' => static fn ($value) => TEXIF::fromStream($value),
			'an Exif block scanned' => static fn ($value) => TEXIF::scanStream($value),
			'a document streamed' => static fn ($value) => TTIFFDocument::fromString($tiff)->streamTo($value),
			'a JFIF segment' => static fn ($value) => \Prado\IO\Image\Meta\TJFIF::parse($value),
			'a JFXX segment' => static fn ($value) => \Prado\IO\Image\Meta\TJFXX::parse($value),
			'a file of any format' => static fn ($value) => \Prado\IO\Image\TImageFile::fromStream($value),
		];
		// An IPTC record set answers what is not a block with false, and a handle that was
		// closed is no longer a resource at all; a resource of another kind is refused.
		self::assertFalse((new TIPTC())->read($closed));
		try {
			(new TIPTC())->read($context);
			self::fail('an IPTC record set was read from a stream context');
		} catch (TInvalidDataTypeException $e) {
			self::assertSame('streamio_source_invalid', $e->getErrorCode());
		}
		// A block said to be longer than its source holds is not read as the shorter one.
		$short = [TStream::fromString(TIPTC::tagBinary(TIPTCTags::City, 'Bergen')), 64, 0];
		try {
			(new TIPTC())->read($short);
			self::fail('a block cut short was read');
		} catch (TIOException $e) {
			self::assertSame('binarystream_unexpected_eof', $e->getErrorCode());
		}
		foreach ($calls as $what => $call) {
			foreach (['a stream context' => $context, 'a closed handle' => $closed] as $which => $value) {
				try {
					$call($value);
					self::fail("$what accepted $which");
				} catch (TInvalidDataTypeException $e) {
					self::assertContains($e->getErrorCode(), ['streamio_source_invalid', 'streamio_target_invalid'], "$what, $which");
				}
			}
		}
	}

	// ---- save(): the file is replaced whole or left as it was ----

	/**
	 * Runs a test against a file in a directory of its own, removed afterwards.
	 * @param callable(string, string): void $test Given the file's path and its directory.
	 */
	private function withSavedFile(callable $test): void
	{
		$dir = sys_get_temp_dir() . '/save-' . bin2hex(random_bytes(6));
		mkdir($dir);
		$path = $dir . '/picture.jpg';
		file_put_contents($path, $this->jpegBytes());
		try {
			$test($path, $dir);
		} finally {
			foreach (array_diff((array) scandir($dir), ['.', '..']) as $name) {
				@unlink($dir . '/' . $name);
			}
			@rmdir($dir);
		}
	}

	private function editedJpeg(string $path): TJPEG
	{
		$jpeg = TJPEG::fromFile($path);
		$jpeg->setEXIF($this->sampleExif());
		return $jpeg;
	}

	public function testSaveReplacesTheFileAndKeepsItsPermissions()
	{
		$this->withSavedFile(function (string $path, string $dir): void {
			chmod($path, 0o600);
			$before = fileinode($path);
			$jpeg = $this->editedJpeg($path);

			self::assertSame(strlen($jpeg->toBinary()), $jpeg->save($path));
			clearstatcache();
			// A new file took the old one's name, with its permissions, and nothing else
			// is left beside it.
			self::assertNotSame($before, fileinode($path));
			self::assertSame(0o600, fileperms($path) & 0o777);
			self::assertSame(bin2hex($jpeg->toBinary()), bin2hex((string) file_get_contents($path)));
			self::assertSame(['picture.jpg'], array_values(array_diff((array) scandir($dir), ['.', '..'])));
		});
	}

	public function testAWriteThatStopsShortLeavesTheOriginalAsItWas()
	{
		$this->withSavedFile(function (string $path, string $dir): void {
			$original = (string) file_get_contents($path);
			$jpeg = TFullDiskJpeg::fromString($original);
			$jpeg->setEXIF($this->sampleExif());
			try {
				$jpeg->save($path);
				self::fail('a short write was reported as a save');
			} catch (TIOException $e) {
				self::assertSame('imagefile_unwritable', $e->getErrorCode());
			}
			self::assertSame(bin2hex($original), bin2hex((string) file_get_contents($path)));
			self::assertSame(['picture.jpg'], array_values(array_diff((array) scandir($dir), ['.', '..'])));
		});
	}

	public function testSaveFollowsALinkToTheFileItNames()
	{
		$this->withSavedFile(function (string $path, string $dir): void {
			$link = $dir . '/link.jpg';
			symlink($path, $link);
			$jpeg = $this->editedJpeg($path);
			$jpeg->save($link);
			clearstatcache();
			self::assertTrue(is_link($link));
			self::assertSame(bin2hex($jpeg->toBinary()), bin2hex((string) file_get_contents($path)));
		});
	}

	public function testThePermissionBitsAreSetBeforeTheBytesAreWritten()
	{
		// Made with the process's defaults and corrected after the write, the new content
		// of a private file stood readable to others for as long as the write took.
		$this->withSavedFile(function (string $path, string $dir): void {
			chmod($path, 0o600);
			$jpeg = TModeWatchingJpeg::fromString((string) file_get_contents($path));
			$jpeg->setEXIF($this->sampleExif());
			$jpeg->save($path);
			self::assertSame(0o600, TModeWatchingJpeg::$modeWhileWriting);
			clearstatcache();
			self::assertSame(0o600, fileperms($path) & 0o777);
		});
	}

	public function testTheTemporaryFileIsPrivateFromTheMomentItIsMade()
	{
		// Made by opening a new name, it had what the mask allows -- readable to others --
		// until it was given the target's bits, and a handle opened on it in that time
		// read the new content of a private file.  It is made with the owner's bits alone.
		$this->withSavedFile(function (string $path, string $dir): void {
			chmod($path, 0o644);
			$jpeg = TCreationModeJpeg::fromString((string) file_get_contents($path));
			$jpeg->setEXIF($this->sampleExif());
			$jpeg->save($path);
			self::assertSame(0o600, TCreationModeJpeg::$modeWhenMade);
			clearstatcache();
			self::assertSame(0o644, fileperms($path) & 0o777, "and given the target's bits before the bytes");

			// A new file is given what the process's mask allows, as a file it opened would be.
			$jpeg->save($dir . '/new.jpg');
			self::assertSame(0o666 & ~umask(), fileperms($dir . '/new.jpg') & 0o777);
			self::assertSame(['new.jpg', 'picture.jpg'], array_values(array_diff((array) scandir($dir), ['.', '..'])));
		});
	}

	public function testAWriteThatThrowsLeavesNothingBesideTheFile()
	{
		// An application that turns warnings into exceptions: the write does not return.
		$this->withSavedFile(function (string $path, string $dir): void {
			$original = (string) file_get_contents($path);
			$jpeg = TThrowingWriteJpeg::fromString($original);
			$jpeg->setEXIF($this->sampleExif());
			try {
				$jpeg->save($path);
				self::fail('the write did not throw');
			} catch (\ErrorException $e) {
				self::assertSame('fwrite(): write failed', $e->getMessage());
			}
			self::assertSame(bin2hex($original), bin2hex((string) file_get_contents($path)));
			self::assertSame(['picture.jpg'], array_values(array_diff((array) scandir($dir), ['.', '..'])));
		});
	}

	public function testAFileUrlIsReplacedLikeAnyOtherFile()
	{
		$this->withSavedFile(function (string $path, string $dir): void {
			$before = fileinode($path);
			$jpeg = $this->editedJpeg($path);
			$jpeg->save('file://' . $path);
			clearstatcache();
			self::assertNotSame($before, fileinode($path), 'written beside and renamed over, not in place');
			self::assertSame(bin2hex($jpeg->toBinary()), bin2hex((string) file_get_contents($path)));
			// The long name may say which host the file is on, where that is this one.
			$before = fileinode($path);
			$jpeg->save('file://localhost' . $path);
			clearstatcache();
			self::assertNotSame($before, fileinode($path));
			self::assertSame(['picture.jpg'], array_values(array_diff((array) scandir($dir), ['.', '..'])));

			// And a write that fails leaves it whole, as for any other path.
			$original = (string) file_get_contents($path);
			$failing = TFullDiskJpeg::fromString($original);
			$failing->setEXIF($this->sampleExif());
			try {
				$failing->save('FILE://' . $path);
				self::fail('a short write was reported as a save');
			} catch (TIOException $e) {
				self::assertSame(bin2hex($original), bin2hex((string) file_get_contents($path)));
			}
		});
	}

	public function testALinkToNothingIsWrittenThroughWithoutWritingInPlace()
	{
		$this->withSavedFile(function (string $path, string $dir): void {
			$jpeg = $this->editedJpeg($path);
			// Two links to a file that is not there yet, the second named in full.
			symlink('second.jpg', $dir . '/first.jpg');
			symlink($dir . '/absent.jpg', $dir . '/second.jpg');
			$jpeg->save($dir . '/first.jpg');
			clearstatcache();
			self::assertTrue(is_link($dir . '/first.jpg') && is_link($dir . '/second.jpg'));
			self::assertSame(bin2hex($jpeg->toBinary()), bin2hex((string) file_get_contents($dir . '/absent.jpg')));

			// A write that fails leaves no half-written file where the links lead.
			unlink($dir . '/absent.jpg');
			$failing = TFullDiskJpeg::fromString((string) file_get_contents($path));
			$failing->setEXIF($this->sampleExif());
			try {
				$failing->save($dir . '/first.jpg');
				self::fail('a short write was reported as a save');
			} catch (TIOException $e) {
				self::assertFileDoesNotExist($dir . '/absent.jpg');
			}

			// Links that lead only to one another name no file at all.
			symlink('loop-b.jpg', $dir . '/loop-a.jpg');
			symlink('loop-a.jpg', $dir . '/loop-b.jpg');
			try {
				$jpeg->save($dir . '/loop-a.jpg');
				self::fail('a loop of links was written');
			} catch (TIOException $e) {
				self::assertStringContainsString('cannot be written', $e->getMessage());
			}
		});
	}

	public function testSaveThroughALinkToNothingWritesTheFileItNames()
	{
		$this->withSavedFile(function (string $path, string $dir): void {
			$link = $dir . '/link.jpg';
			symlink($dir . '/absent.jpg', $link);
			$jpeg = $this->editedJpeg($path);
			$jpeg->save($link);
			clearstatcache();
			self::assertTrue(is_link($link));
			self::assertSame(bin2hex($jpeg->toBinary()), bin2hex((string) file_get_contents($dir . '/absent.jpg')));
		});
	}

	/**
	 * Asserts that a save is refused as one that cannot replace the file, and that the
	 * file and its directory are as they were.
	 * @param TJPEG $jpeg
	 * @param string $path
	 * @param string $dir
	 * @param string $why
	 */
	private function assertNotReplaced(TJPEG $jpeg, string $path, string $dir, string $why): void
	{
		$original = (string) file_get_contents($path);
		$before = fileinode($path);
		try {
			$jpeg->save($path);
			self::fail('a file that could not be replaced was reported as saved');
		} catch (TIOException $e) {
			self::assertSame($why, $e->getErrorCode());
			self::assertStringContainsString('writeTo()', $e->getMessage());
		}
		clearstatcache();
		self::assertSame($before, fileinode($path));   // the same file, never written over in place
		self::assertSame(bin2hex($original), bin2hex((string) file_get_contents($path)));
		self::assertSame(['picture.jpg'], array_values(array_diff((array) scandir($dir), ['.', '..'])));
	}

	public function testSaveThrowsWhenTheRenameIsRefusedAndLeavesTheFileAsItWas()
	{
		$this->withSavedFile(function (string $path, string $dir): void {
			$jpeg = TNoRenameJpeg::fromString((string) file_get_contents($path));
			$jpeg->setEXIF($this->sampleExif());
			$this->assertNotReplaced($jpeg, $path, $dir, 'imagefile_rename_refused');
		});
	}

	public function testSaveThrowsWhenTheDirectoryTakesNoTemporaryFile()
	{
		$this->withSavedFile(function (string $path, string $dir): void {
			// The file itself can be written, which is what a write in place would have
			// used; its directory takes no new file, so there is nothing to rename.
			chmod($dir, 0o555);
			try {
				if (@touch($dir . '/probe')) {
					self::markTestSkipped('this user writes to a read-only directory');
				}
				$this->assertNotReplaced($this->editedJpeg($path), $path, $dir, 'imagefile_no_temporary_file');
			} finally {
				chmod($dir, 0o755);
			}
		});
	}

	public function testAFileThatDoesNotAllowWritingIsNotReplaced()
	{
		$this->withSavedFile(function (string $path, string $dir): void {
			// Its directory takes a new file and a rename, which is all replacing it
			// needs: the file's own word that it is not to be written to is asked for.
			chmod($path, 0o444);
			clearstatcache();
			if (is_writable($path)) {
				self::markTestSkipped('this user writes to a read-only file');
			}
			$original = (string) file_get_contents($path);
			$before = fileinode($path);
			try {
				$this->editedJpeg($path)->save($path);
				self::fail('a file that does not allow writing was replaced');
			} catch (TIOException $e) {
				self::assertStringContainsString('does not allow writing', $e->getMessage());
			}
			clearstatcache();
			self::assertSame($before, fileinode($path));
			self::assertSame(bin2hex($original), bin2hex((string) file_get_contents($path)));
			self::assertSame(['picture.jpg'], array_values(array_diff((array) scandir($dir), ['.', '..'])));
		});
	}

	public function testSaveIntoADirectoryThatDoesNotExistThrows()
	{
		$this->withSavedFile(function (string $path, string $dir): void {
			try {
				$this->editedJpeg($path)->save($dir . '/absent/picture.jpg');
				self::fail('a file was saved into a directory that does not exist');
			} catch (TIOException $e) {
				self::assertSame('imagefile_no_temporary_file', $e->getErrorCode());
			}
			self::assertFalse(is_dir($dir . '/absent'));
		});
	}

	public function testSaveToANewFileWritesIt()
	{
		$this->withSavedFile(function (string $path, string $dir): void {
			$jpeg = $this->editedJpeg($path);
			self::assertSame(strlen($jpeg->toBinary()), $jpeg->save($dir . '/copy.jpg'));
			self::assertSame(bin2hex($jpeg->toBinary()), bin2hex((string) file_get_contents($dir . '/copy.jpg')));
			self::assertSame(['copy.jpg', 'picture.jpg'], array_values(array_diff((array) scandir($dir), ['.', '..'])));
		});
	}

	public function testSaveOverAFileWhoseNameIsAsLongAsANameMayBe()
	{
		$this->withSavedFile(function (string $path, string $dir): void {
			// The temporary file is not named after the target, so there is room for it.
			$long = $dir . '/' . str_repeat('n', 251) . '.jpg';
			copy($path, $long);
			$jpeg = $this->editedJpeg($long);
			self::assertSame(strlen($jpeg->toBinary()), $jpeg->save($long));
			self::assertSame(bin2hex($jpeg->toBinary()), bin2hex((string) file_get_contents($long)));
		});
	}

	public function testSaveOverSomethingThatIsNotAFileIsNotARename()
	{
		$this->withSavedFile(function (string $path, string $dir): void {
			$jpeg = $this->editedJpeg($path);
			// A directory is not a file to replace: the plain write is tried and refuses it.
			try {
				$jpeg->save($dir);
				self::fail('a directory was written over');
			} catch (TIOException $e) {
				self::assertTrue(is_dir($dir));
				self::assertSame(['picture.jpg'], array_values(array_diff((array) scandir($dir), ['.', '..'])));
			}
			// A device is no file to replace either, and is written directly.
			self::assertSame(strlen($jpeg->toBinary()), $jpeg->save('/dev/null'));
		});
	}

	public function testSaveRefusesAStreamWrapperBeforeAnythingIsWritten()
	{
		// A wrapper has no file to write beside and rename over, and a write to it that
		// failed had already destroyed what it was replacing: the one thing save() says it
		// never does.  The stream is the caller's to open and hand to writeTo().
		$this->withSavedFile(function (string $path, string $dir): void {
			$original = (string) file_get_contents($path);
			$wrapped = [
				'php://memory',
				'PHP://temp',
				'php://filter/write=string.rot13/resource=' . $path,
				'compress.zlib://' . $path,
				'data://text/plain,' . $path,
			];
			$jpeg = $this->editedJpeg($path);
			$lazy = TJPEG::fromStreamLazy(TestIOHelper::dataResource($original));
			$lazy->setEXIF($this->sampleExif());
			$audio = TEXIFAudio::fromString(ContainerFixtures::wave());
			$written = [];
			foreach ($wrapped as $name) {
				foreach (['an image' => $jpeg, 'a lazily opened image' => $lazy, 'a sound' => $audio] as $what => $file) {
					try {
						$file->save($name);
						$written[] = "$what to $name";
					} catch (TIOException $e) {
						if (!str_contains($e->getMessage(), "Image file '$name' cannot be written: it names a stream wrapper") || !str_contains($e->getMessage(), 'open a handle on it and hand it to writeTo()')) {
							$written[] = "$what to $name: " . $e->getMessage();
						}
					}
				}
			}
			self::assertSame([], $written);
			self::assertSame(bin2hex($original), bin2hex((string) file_get_contents($path)), 'nothing was written');
			self::assertSame(['picture.jpg'], array_values(array_diff((array) scandir($dir), ['.', '..'])));

			// The handle the message points at is written, and so is the file by its long name.
			$handle = fopen('php://memory', 'w+b');
			self::assertSame(strlen($jpeg->toBinary()), $jpeg->writeTo($handle));
			fclose($handle);
			self::assertSame(strlen($jpeg->toBinary()), $jpeg->save('file://' . $path));
		});
	}

	public function testAPathThatOnlyHoldsASchemeIsAFileAndIsReplacedLikeOne()
	{
		$this->withSavedFile(function (string $path, string $dir): void {
			// A directory named "x:" makes a path with "://" in it that no wrapper opens.
			mkdir($dir . '/x:');
			$odd = $dir . '/x://picture.jpg';
			$original = (string) file_get_contents($path);
			file_put_contents($odd, $original);
			try {
				$before = fileinode($odd);
				$jpeg = $this->editedJpeg($path);
				$jpeg->save($odd);
				clearstatcache();
				self::assertNotSame($before, fileinode($odd), 'written beside and renamed over, not in place');
				self::assertSame(bin2hex($jpeg->toBinary()), bin2hex((string) file_get_contents($odd)));

				// So a write that stops short leaves it whole, where it used to leave half.
				$kept = (string) file_get_contents($odd);
				$failing = TFullDiskJpeg::fromString($original);
				$failing->setEXIF($this->sampleExif());
				try {
					$failing->save($odd);
					self::fail('a short write was reported as a save');
				} catch (TIOException $e) {
					self::assertSame(bin2hex($kept), bin2hex((string) file_get_contents($odd)));
				}
				self::assertSame(['picture.jpg'], array_values(array_diff((array) scandir($dir . '/x:'), ['.', '..'])));

				// A scheme PHP has no wrapper for, at the start of a path, is a file's name too.
				$work = getcwd();
				chdir($dir);
				try {
					$jpeg->save('x://fresh.jpg');
				} finally {
					chdir((string) $work);
				}
				self::assertSame(bin2hex($jpeg->toBinary()), bin2hex((string) file_get_contents($dir . '/x:/fresh.jpg')));
			} finally {
				@unlink($dir . '/x:/fresh.jpg');
				@unlink($odd);
				@rmdir($dir . '/x:');
			}
		});
	}

	public function testASchemePhpDoesNotKnowIsAFileNameAndRaisesNoWarning()
	{
		// Asked of such a path as it stands, every function that touches a file warns that
		// the wrapper is missing, and an application that turns warnings into exceptions
		// had one of those in place of the file or of the library's own exception.
		$this->withSavedFile(function (string $path, string $dir): void {
			TestErrors::throwOnWarnings();
			$work = getcwd();
			chdir($dir);
			try {
				$jpeg = $this->editedJpeg($path);
				try {
					$jpeg->save('unknown://picture.jpg');
					self::fail('a file was written under a directory that does not exist');
				} catch (TIOException $e) {
					self::assertStringContainsString('its directory does not take the temporary file', $e->getMessage());
				}
				mkdir('unknown:');
				self::assertSame(strlen($jpeg->toBinary()), $jpeg->save('unknown://picture.jpg'));
				self::assertSame(bin2hex($jpeg->toBinary()), bin2hex(TJPEG::fromFile('unknown://picture.jpg')->toBinary()));
				self::assertSame(['picture.jpg'], array_values(array_diff((array) scandir('unknown:'), ['.', '..'])));
			} finally {
				chdir((string) $work);
				TestErrors::restore();
				@unlink($dir . '/unknown:/picture.jpg');
				@rmdir($dir . '/unknown:');
			}
		});
	}

	public function testFromFileOpensNoStreamWrapper()
	{
		// A name that comes from elsewhere, handed to fromFile(), read the process's input,
		// decompressed or filtered another file, unpacked an archive or fetched a URL.
		// A file of this machine is all a path names; a stream is given to fromStream().
		$this->withSavedFile(function (string $path, string $dir): void {
			$wrapped = [
				'data:image/jpeg;base64,' . base64_encode((string) file_get_contents($path)),
				'data://image/jpeg;base64,' . base64_encode((string) file_get_contents($path)),
				'php://filter/resource=' . $path,
				'PHP://stdin',
				'compress.zlib://' . $path,
				'phar://' . $dir . '/archive.phar/picture.jpg',
				'http://127.0.0.1:9/picture.jpg',
			];
			$opened = [];
			foreach ($wrapped as $name) {
				foreach ([fn () => TJPEG::fromFile($name), fn () => TEXIF::scanFile($name)] as $read) {
					try {
						$read();
						$opened[] = $name;
					} catch (TIOException $e) {
						if ($e->getErrorCode() !== 'imagefile_wrapper_unread') {
							$opened[] = "$name: " . $e->getMessage();
						}
					}
				}
			}
			self::assertSame([], $opened);

			// The file by its long name is a file, and the stream is read where it is given.
			self::assertSame(12, TJPEG::fromFile('file://' . $path)->getWidth());
			self::assertSame(12, TJPEG::fromFile('file://localhost' . $path)->getWidth());
			$handle = fopen($wrapped[1], 'rb');
			self::assertSame(12, TJPEG::fromStream($handle)->getWidth());
			fclose($handle);
		});
	}

	public function testAFileUrlThatNamesAnotherHostIsRefused()
	{
		$this->withSavedFile(function (string $path, string $dir): void {
			$jpeg = $this->editedJpeg($path);
			$work = getcwd();
			chdir($dir);
			try {
				foreach (['file://other.example/picture.jpg', 'file://picture.jpg', 'FILE://localhost'] as $url) {
					try {
						$jpeg->save($url);
						self::fail("$url was written");
					} catch (TIOException $e) {
						self::assertStringContainsString('another host', $e->getMessage());
					}
				}
			} finally {
				chdir((string) $work);
			}
			// Nothing was written under the working directory, which is where it went.
			self::assertSame(['picture.jpg'], array_values(array_diff((array) scandir($dir), ['.', '..'])));
		});
	}

	public function testALinkPointedElsewhereSinceItWasLastFollowedIsFollowedAnew()
	{
		$this->withSavedFile(function (string $path, string $dir): void {
			$original = (string) file_get_contents($path);
			$other = $dir . '/other.jpg';
			$link = $dir . '/link.jpg';
			file_put_contents($other, $original);
			symlink($path, $link);
			try {
				self::assertSame(realpath($path), realpath($link));   // PHP now remembers where it led
				// Another process points the link elsewhere: PHP's memory of it is not told.
				exec('ln -sfn ' . escapeshellarg($other) . ' ' . escapeshellarg($link), $output, $status);
				if ($status !== 0) {
					self::markTestSkipped('no ln to move the link with');
				}
				$jpeg = $this->editedJpeg($path);
				$jpeg->save($link);
				clearstatcache();
				self::assertSame(bin2hex($original), bin2hex((string) file_get_contents($path)), 'the file the link used to name is left alone');
				self::assertSame(bin2hex($jpeg->toBinary()), bin2hex((string) file_get_contents($other)));
			} finally {
				@unlink($link);
				@unlink($other);
			}
		});
	}

	public function testTheGroupIsKeptOrTheFileComesBackNarrower()
	{
		$this->withSavedFile(function (string $path, string $dir): void {
			chmod($path, 0o664);
			$group = filegroup($path);
			$jpeg = $this->editedJpeg($path);
			$jpeg->save($path);
			clearstatcache();
			self::assertSame($group, filegroup($path));
			self::assertSame(0o664, fileperms($path) & 0o777);

			// Where the new file cannot be given the old one's group, the group it has is
			// allowed what everyone is and no more: never what the old group alone was.
			foreach ([0o664 => 0o644, 0o640 => 0o600, 0o660 => 0o600, 0o644 => 0o644, 0o675 => 0o655] as $from => $to) {
				chmod($path, $from);
				$other = TOtherGroupJpeg::fromFile($path);
				$other->setEXIF($this->sampleExif());
				$other->save($path);
				clearstatcache();
				self::assertSame(decoct($to), decoct(fileperms($path) & 0o777), decoct($from));
			}
		});
	}

	public function testAFileOpenedLazilyIsSavedWithoutBeingHeld()
	{
		$this->withSavedFile(function (string $path, string $dir): void {
			$expected = $this->editedJpeg($path)->toBinary();
			$source = fopen($path, 'rb');
			try {
				$jpeg = TStreamWatchingJpeg::fromStreamLazy($source);
				$jpeg->setEXIF($this->sampleExif());
				$before = fileinode($path);
				// Over the very file it is being read from: the new one is made beside it.
				self::assertSame(strlen($expected), $jpeg->save($path));
				clearstatcache();
				self::assertSame(1, TStreamWatchingJpeg::$streamed, 'written as streamTo() writes it');
				self::assertSame(0, TStreamWatchingJpeg::$composed, 'and never composed whole');
				self::assertNotSame($before, fileinode($path));
				self::assertSame(bin2hex($expected), bin2hex((string) file_get_contents($path)));
				self::assertSame(['picture.jpg'], array_values(array_diff((array) scandir($dir), ['.', '..'])));

				// To a device there is nothing to rename over, and it is streamed there.
				self::assertSame(strlen($expected), $jpeg->save('/dev/null'));
				self::assertSame(2, TStreamWatchingJpeg::$streamed);
			} finally {
				fclose($source);
			}
		});
	}

	public function testALazyFileIsNotStreamedOverTheFileItIsStillReadFrom()
	{
		$this->withSavedFile(function (string $path, string $dir): void {
			$original = (string) file_get_contents($path);
			$source = fopen($path, 'r+b');
			$second = fopen($path, 'r+b');
			try {
				$jpeg = TJPEG::fromStreamLazy($source);
				$jpeg->setEXIF($this->sampleExif());
				// The handle it was read from, a framework stream over it, another handle on
				// the file, a decorator over a stream of the file, and a stream of another
				// make that says which file it is: each is the source.
				$targets = [
					'the same handle' => $source,
					'a framework stream over the handle' => TStream::fromResource($source, false),
					'a second handle on the file' => $second,
					'a decorator over a stream of the file' => new TBinaryStream(TStream::fromFile($path, 'r+b')),
					'a stream over the file' => new TFileNamingStream($path),
				];
				foreach ($targets as $what => $target) {
					try {
						$jpeg->streamTo($target);
						self::fail("$what was written over");
					} catch (TInvalidDataValueException $e) {
						self::assertSame('streamio_target_is_source', $e->getErrorCode(), $what);
					}
				}
				self::assertSame(bin2hex($original), bin2hex((string) file_get_contents($path)), 'nothing was written');

				// Another file, and memory, are not the source; save() over the file writes
				// beside it and renames.
				$memory = fopen('php://memory', 'w+b');
				self::assertSame(strlen($this->editedJpeg($path)->toBinary()), $jpeg->streamTo($memory));
				fclose($memory);
				$jpeg->save($path);
				self::assertSame(bin2hex($this->editedJpeg($path)->toBinary()), bin2hex((string) file_get_contents($path)));
			} finally {
				fclose($source);
				fclose($second);
			}
		});
	}

	public function testReadBytesReadsOnPastAReadThatGivesNothing()
	{
		// It took a read of nothing for the end of the source, which every reader of a whole
		// stream did not: the same file opened whole was refused read lazily.
		$source = new TestScriptedStream(['ab', '', '', 'cd']);
		$reader = new TSourceReader($source);
		self::assertSame('', $reader->read(0));
		self::assertSame('abcd', $reader->readBytes(4));
		$source->eofWhenDrained = false;
		$this->expectException(TIOException::class);
		$this->expectExceptionMessage('gave nothing 16 times running');
		$reader->readBytes(1);
	}

	public function testAStreamWhoseTimeRanOutIsNotReadAgain()
	{
		// A read of a socket waits for the whole of the timeout set on it before it gives
		// nothing, and sixteen of them were waited for.
		$source = new TestScriptedStream(['ab', '']);
		$source->eofWhenDrained = false;
		$source->timedOut = true;
		try {
			TPictureInfo::fromStream($source);
			self::fail('a stream whose time ran out was read as one that had ended');
		} catch (TIOException $e) {
			self::assertSame('streamio_source_timed_out', $e->getErrorCode());
		}
		self::assertSame([], $source->reads);
		// One that has ended has not run out of time, whatever it says of itself.
		$source = new TestScriptedStream(['ab']);
		$source->timedOut = true;
		self::assertSame('ab', (new TSourceReader($source))->readBytes(2));
	}

	public function testASourceThatHasNothingToGiveForAMomentIsReadWhole()
	{
		// The framework's typed reads and its copy take a read of nothing for the end: an
		// IPTC set was read short with nothing to say so, a GIF came out of a lazy read with
		// its frames cut, and any other file was refused.
		$files = [TTIFF::class => ContainerFixtures::tiff(['P0' => ['ifd', [[256, 4, pack('V', 1)], [270, 2, str_repeat('a', 99) . "\0"]], null]])];
		foreach (['imagejpeg' => TJPEG::class, 'imagepng' => TPNG::class, 'imagegif' => TGIF::class] as $function => $class) {
			ob_start();
			$function(imagecreatetruecolor(12, 9));
			$files[$class] = (string) ob_get_clean();
		}
		$files += [TAVI::class => ContainerFixtures::avi(), TBMFF::class => ContainerFixtures::heif(), TJXL::class => ContainerFixtures::jxl()];
		$seen = $expected = [];
		foreach ($files as $class => $bytes) {
			$source = new TStallingStream(TStream::fromString($bytes));
			$target = fopen('php://memory', 'w+b');
			$class::fromStreamLazy($source)->streamTo($target);
			rewind($target);
			$seen[$class] = bin2hex((string) stream_get_contents($target));
			$expected[$class] = bin2hex($class::fromString($bytes)->toBinary());
		}
		self::assertSame($expected, $seen);
		$set = new TIPTC();
		$set[TIPTCTags::CaptionAbstract] = str_repeat('caption ', 100);
		$bytes = $set->toBinary();
		$jfif = (new TJFIF())->toBinary();
		$read = [];
		foreach ([null, strlen($bytes)] as $length) {
			$region = [new TStallingStream(TStream::fromString($bytes)), $length];
			$read[] = TIPTC::parse($region)[TIPTCTags::CaptionAbstract];
		}
		$read[] = bin2hex(TJFIF::parse(new TStallingStream(TStream::fromString($jfif)))->toBinary());
		self::assertSame([str_repeat('caption ', 100), str_repeat('caption ', 100), bin2hex($jfif)], $read);
	}

	public function testAStreamToTheSourceBehindAResourceMadeOfItIsRefused()
	{
		// TStream::asResource() hands out a resource that reads and writes the stream it was
		// made of, which names no file: written to it, the file was laid over the source its
		// picture data was still read from.
		$bytes = $this->jpegBytes();
		$stream = TStream::fromString($bytes);
		$jpeg = TJPEG::fromStreamLazy($stream);
		$jpeg->setEXIF($this->sampleExif());
		$lazy = TJPEG::fromStreamLazy(TStream::fromResource(TStream::asResource($stream)));
		$window = new TLimitStream($stream, strlen($bytes));
		$held = TStream::asResource($stream);
		self::assertSame([true, true, true, true, false], [
			$this->refusesTarget($jpeg, TStream::asResource($stream)),
			$this->refusesTarget($jpeg, new TFileNamingStream('', wrapper: 'user-space', wrapped: stream_get_meta_data($held)['wrapper_data'])),   // in a PSR-7 stream of another make
			$this->refusesTarget($lazy, $stream),
			$this->refusesTarget($jpeg, TStream::asResource($window)),
			$this->refusesTarget($jpeg, TStream::asResource(TStream::fromString(''))),
		]);
		self::assertSame(bin2hex($bytes), bin2hex((string) $stream));
	}

	public function testAStreamThatCannotBeReadIsTheDocumentedException()
	{
		// Three reads were outside what turns the framework's exception into the one the
		// methods document.
		$readers = [
			'JFIF' => TJFIF::parse(...),
			'JFXX' => TJFXX::parse(...),
			'Photoshop' => static fn (mixed $stream): mixed => TPhotoshop8BIM::iptcDecode($stream),
			'picture information' => TPictureInfo::fromStream(...),
			'print matching' => TPIM::fromStream(...),
			'XMP' => TXMP::fromStream(...),
			'profile' => TICCProfile::fromStream(...),
			'boxes' => TBMFFBox::fromStream(...),
		];
		$seen = [];
		foreach ($readers as $what => $read) {
			$path = tempnam(sys_get_temp_dir(), 'img');
			$handle = fopen($path, 'wb');
			try {
				$read($handle);
				$seen[$what] = 'read';
			} catch (TIOException $e) {
				$seen[$what] = $e->getErrorCode();
			} catch (\Exception $e) {
				$seen[$what] = $e::class;
			} finally {
				fclose($handle);
				unlink($path);
			}
		}
		self::assertSame(array_fill_keys(array_keys($readers), 'imagefile_stream_failed'), $seen);
	}

	public function testTheFileALazyReadLeavesItsDataInIsToldByAnyNameItIsOpenedBy()
	{
		// A file was told only by a handle PHP calls a plain one: opened as a descriptor,
		// behind a filter, or by a path that leads nowhere once the process has changed
		// its directory, it was written over while its picture data was still read from it.
		$this->withSavedFile(function (string $path, string $dir): void {
			$original = (string) file_get_contents($path);
			$source = fopen($path, 'r+b');
			$work = getcwd();
			chdir($dir);
			$handles = [];
			try {
				$descriptor = null;
				foreach ((array) @scandir('/dev/fd') as $number) {
					if (is_numeric($number) && ($stat = @stat("/dev/fd/$number")) !== false && $stat['ino'] === fileinode($path)) {
						$descriptor = $number;
					}
				}
				$handles = array_filter([
					'a descriptor' => $descriptor === null ? null : @fopen("php://fd/$descriptor", 'r+b'),
					'a filter' => fopen('php://filter/write=string.toupper/resource=' . $path, 'r+b'),
				]);
				// A PSR-7 stream gives only the address of its own, whatever that leads through.
				$streams = array_filter([
					'a stream on a descriptor' => isset($handles['a descriptor']) ? new TFileNamingStream("php://fd/$descriptor", wrapper: 'PHP') : null,
					'a stream through a filter' => new TFileNamingStream("php://filter/read=string.toupper/resource=$path", wrapper: 'PHP'),
					'a stream through two' => new TFileNamingStream("php://filter/resource=php://filter/write=string.rot13/resource=file://$path", wrapper: 'PHP'),
					'a stream through a compressor' => new TFileNamingStream("compress.zlib://$path", wrapper: 'ZLIB'),
				]);
				$jpeg = TJPEG::fromStreamLazy($source);
				$jpeg->setEXIF($this->sampleExif());
				$seen = [];
				foreach ($handles + $streams as $what => $target) {
					$seen[$what] = $this->refusesTarget($jpeg, $target);
				}
				// A source named by a relative path is the file it was when it was read.
				$named = new TFileNamingStream('picture.jpg', $original);
				$lazy = TJPEG::fromStreamLazy($named);
				$cached = TJPEG::fromStreamLazy(new TCachingStream(new TFileNamingStream('picture.jpg', $original)));
				chdir((string) $work);
				$seen['the path of the source'] = $this->refusesTarget($lazy, $source);
				$seen['the path of the source a cache fills from'] = $this->refusesTarget($cached, $source);
				self::assertSame(array_fill_keys(array_keys($seen), true), $seen);
				// A stream that names no file, or one that is not there, is on none.
				$others = [];
				foreach ([$dir . '/none.jpg' => 'plainfile', 'php://filter/resource=' . $dir . '/none.jpg' => 'PHP', 'php://filter/resource=http://localhost/picture.jpg' => 'PHP', 'php://fd/1000000' => 'PHP', 'php://stdin' => 'PHP', 'php://memory' => 'PHP'] as $uri => $wrapper) {
					$others[$uri] = $this->refusesTarget($jpeg, new TFileNamingStream($uri, wrapper: $wrapper));
				}
				$others['no address'] = $this->refusesTarget($jpeg, new TFileNamingStream(null));
				self::assertSame(array_fill_keys(array_keys($others), false), $others);
				self::assertSame(bin2hex($original), bin2hex((string) file_get_contents($path)));
			} finally {
				chdir((string) $work);
				array_map(fclose(...), [$source, ...array_values($handles)]);
			}
		});
	}

	private function refusesTarget(TJPEG $jpeg, mixed $target): bool
	{
		try {
			$jpeg->streamTo($target);
			return false;
		} catch (TInvalidDataValueException $e) {
			return str_contains($e->getMessage(), 'is the source the file was read from lazily');
		}
	}

	public function testADirectoryPointedElsewhereSinceItWasLastFollowedIsFollowedAnew()
	{
		// PHP remembers where each directory on the way to a file leads, and told to forget
		// the file alone it still did: a release switched by moving a link was saved into
		// the release before it.
		$this->withSavedFile(function (string $path, string $dir): void {
			$original = (string) file_get_contents($path);
			mkdir("$dir/old");
			mkdir("$dir/new");
			copy($path, "$dir/old/picture.jpg");
			copy($path, "$dir/new/picture.jpg");
			symlink("$dir/old", "$dir/current");
			try {
				self::assertSame(realpath("$dir/old/picture.jpg"), realpath("$dir/current/picture.jpg"));
				exec('ln -sfn ' . escapeshellarg("$dir/new") . ' ' . escapeshellarg("$dir/current"), $output, $status);
				if ($status !== 0) {
					self::markTestSkipped('no ln to move the link with');
				}
				$jpeg = $this->editedJpeg($path);
				$jpeg->save("$dir/current/picture.jpg");
				self::assertSame(bin2hex($original), bin2hex((string) file_get_contents("$dir/old/picture.jpg")));
				self::assertSame(bin2hex($jpeg->toBinary()), bin2hex((string) file_get_contents("$dir/new/picture.jpg")));
			} finally {
				@unlink("$dir/current");
				foreach (['old', 'new'] as $name) {
					array_map(unlink(...), glob("$dir/$name/{,.}[!.]*", GLOB_BRACE) ?: []);
					rmdir("$dir/$name");
				}
			}
		});
	}

	public function testAByteSourceIsAStringOrAStreamReadToItsEnd()
	{
		$drain = (new class () {
			use \Prado\IO\Image\TStreamIOTrait;

			public function drain(): \Closure
			{
				return static::sourceBytes(...);
			}
		})->drain();
		$stream = fopen('php://temp', 'w+b');
		fwrite($stream, 'source');
		fseek($stream, 2);
		self::assertSame(['source', 'urce', ''], [$drain('source'), $drain($stream), $drain($stream)]);
	}

	public function testAPathOutsideOpenBasedirIsTheDocumentedExceptionUnderAStrictHandler()
	{
		// Each question asked of a path open_basedir keeps from the process is answered
		// with a warning as well, which an application's handler may make an exception of
		// its own.  The setting cannot be taken back, so it is made in a process of its own.
		$this->withSavedFile(function (string $path, string $dir): void {
			$script = "$dir/save.php";
			$autoload = dirname((string) (new \ReflectionClass(\Composer\Autoload\ClassLoader::class))->getFileName(), 2) . '/autoload.php';
			file_put_contents($script, '<?php
				require $argv[1];
				set_error_handler(static function (int $level, string $message): bool {
					if (error_reporting() & $level) {
						throw new \ErrorException($message);
					}
					return false;
				});
				$file = ' . TJPEG::class . '::fromFile($argv[2]);
				$roots = array_map(static fn (string $class): string => dirname((new ReflectionClass($class))->getFileName(), 2), [' . TJPEG::class . '::class, Composer\Autoload\ClassLoader::class]);
				ini_set("open_basedir", implode(PATH_SEPARATOR, [dirname($argv[1], 2), ...$roots, dirname($argv[2])]));
				foreach (array_slice($argv, 3) as $target) {
					try {
						$file->save($target);
						echo "written\n";
					} catch (Throwable $e) {
						echo $e::class, "\n";
					}
				}
			');
			$outside = dirname($dir) . '/outside-' . basename($dir);
			mkdir($outside);
			symlink("$outside/target.jpg", "$dir/link.jpg");
			try {
				$command = array_map(escapeshellarg(...), [PHP_BINARY, $script, $autoload, $path, "$outside/new.jpg", "$dir/link.jpg", $path]);
				exec(implode(' ', $command) . ' 2>/dev/null', $output);
				self::assertSame([TIOException::class, TIOException::class, 'written'], $output);
				self::assertSame([], array_values(array_diff((array) scandir($outside), ['.', '..'])));
			} finally {
				rmdir($outside);
			}
		});
	}

	public function testALazyFileIsNotStreamedOverADecoratorOfTheStreamItIsReadFrom()
	{
		// A stream in memory names no file, so a framework decorator over the stream a
		// lazy file was read from was another stream to the check, and was written over.
		// A framework decorator says what it reads and writes, and is seen through.
		$bytes = $this->jpegBytes();
		$cases = [];
		$source = TStream::fromString($bytes);
		$cases['a window over the source'] = [$source, new TLimitStream($source)];
		$cases['a typed reader over a window over the source'] = [$source, new TBinaryStream(new TLimitStream($source))];
		$cases['a stream that opens the source when first used'] = [$source, new TLazyOpenStream(fn () => $source)];
		$cases['the stream under a window it was read through'] = [new TLimitStream($source), $source];
		$cases['the stream a cache it was read through fills from'] = [new TCachingStream($source), $source];
		// Reached twice, by its window and as what the cache fills from, the source is named once.
		$cases['a cache kept in a window over the stream it fills from'] = [$source, new TCachingStream($source, new TLimitStream($source))];
		$cases['a stream under its own framework stream'] = [TStream::fromResource($source->getResource(), false), new TBinaryStream($source)];
		$faults = [];
		foreach ($cases as $what => [$from, $target]) {
			$source->seek(0);
			$source->write($bytes);
			$source->seek(0);
			$jpeg = TJPEG::fromStreamLazy($from);
			$jpeg->setEXIF($this->sampleExif());
			try {
				$jpeg->streamTo($target);
				$faults[] = "$what was written over";
			} catch (TInvalidDataValueException|TIOException $e) {
				if ($e->getErrorCode() !== 'streamio_target_is_source') {
					$faults[] = "$what: " . $e->getMessage();
				}
			}
			$source->seek(0);
			if ($source->getContents() !== $bytes) {
				$faults[] = "$what: the source was changed";
			}
		}
		// A decorator over another stream is another stream.
		$jpeg = TJPEG::fromStreamLazy(TStream::fromString($bytes));
		$other = TStream::fromString('');
		self::assertSame(strlen(TJPEG::fromString($bytes)->toBinary()), $jpeg->streamTo(new TBinaryStream(new TLimitStream($other))));
		self::assertSame([], $faults);
	}

	public function testALazySaveThatFailsLeavesTheOriginalAsItWas()
	{
		$this->withSavedFile(function (string $path, string $dir): void {
			$original = (string) file_get_contents($path);
			$source = fopen($path, 'rb');
			try {
				$jpeg = TBrokenStreamJpeg::fromStreamLazy($source);
				$jpeg->setEXIF($this->sampleExif());
				try {
					$jpeg->save($path);
					self::fail('a write that stopped was reported as a save');
				} catch (TIOException $e) {
					self::assertSame('The target stream stopped accepting bytes after 2 of 9.', $e->getMessage());
				}
				self::assertSame(bin2hex($original), bin2hex((string) file_get_contents($path)));
				self::assertSame(['picture.jpg'], array_values(array_diff((array) scandir($dir), ['.', '..'])));
			} finally {
				fclose($source);
			}
		});
	}

	public function testALazySaveFromASourceThatHasChangedLeavesTheOriginalOrWritesTheFileThatWasRead()
	{
		$this->withSavedFile(function (string $path, string $dir): void {
			$original = (string) file_get_contents($path);
			$source = new TestMisstatedStream($original);
			$jpeg = TJPEG::fromStreamLazy($source);

			// Shorter than it was when it was read: the scan left in it is not all there.
			$source->replace(substr($original, 0, -10));
			foreach ([fn () => $jpeg->save($path), fn () => $jpeg->toBinary()] as $write) {
				try {
					$write();
					self::fail('a file was written from a source that no longer holds all of it');
				} catch (TIOException $e) {
					self::assertStringContainsString('source ended after', $e->getMessage());
				}
			}
			self::assertSame(bin2hex($original), bin2hex((string) file_get_contents($path)));
			self::assertSame(['picture.jpg'], array_values(array_diff((array) scandir($dir), ['.', '..'])));

			// Longer: the file is the one that was read, and what came after is no part of it.
			$source->replace($original . 'appended since');
			self::assertSame(strlen($original), $jpeg->save($path));
			self::assertSame(bin2hex($original), bin2hex((string) file_get_contents($path)));
		});
	}

	public function testAFailureToOpenOrWriteIsTheDocumentedExceptionUnderAStrictHandler()
	{
		$picture = TJPEG::fromString($this->jpegBytes());
		TestErrors::throwOnWarnings();
		try {
			// Asked of a scheme PHP does not know, even is_dir() warns.
			try {
				TJPEG::fromFile('unknown://picture.jpg');
				self::fail('a file of no known scheme was read');
			} catch (TIOException $e) {
				self::assertStringContainsString('cannot be read', $e->getMessage());
			}
			// A write PHP reports as failed with a notice is still the library's to report.
			if (defined('STREAM_PF_UNIX')) {
				[$near, $far] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
				fclose($far);
				try {
					$picture->writeTo($near);
					self::fail('a write to a broken socket was reported as made');
				} catch (TIOException $e) {
					// The framework's stream is what found the write refused.
					self::assertSame('imagefile_stream_failed', $e->getErrorCode());
					self::assertInstanceOf(\RuntimeException::class, $e->getPrevious());
				}
				fclose($near);
			}
		} finally {
			TestErrors::restore();
		}
	}
}

/**
 * A JPEG run by a process that may not give a file the group the old one had.
 */
class TOtherGroupJpeg extends TJPEG
{
	protected function changeGroup(string $file, int $group): bool
	{
		return false;
	}
}

/**
 * A JPEG that counts how it was written.
 */
class TStreamWatchingJpeg extends TJPEG
{
	/** @var int The times the file was streamed. */
	public static int $streamed = 0;

	/** @var int The times the file was composed whole. */
	public static int $composed = 0;

	public function streamTo(mixed $target): int
	{
		self::$streamed++;
		return parent::streamTo($target);
	}

	protected function compose(): string
	{
		self::$composed++;
		return parent::compose();
	}
}

/**
 * A TIFF whose temporary stream takes only so many bytes, as one in a full directory does.
 */
class TFillingTemporaryTiff extends TTIFF
{
	public static int $room = 0;

	public static function emptyStream(): Psr\Http\Message\StreamInterface
	{
		return static::streamOf('');
	}

	protected static function openTemporaryStream(): Psr\Http\Message\StreamInterface
	{
		return new TDroppingStream(TStream::fromTemp(), self::$room);
	}
}

/**
 * An EXIF block whose temporary stream takes only so many bytes.
 */
class TFillingTemporaryExif extends TEXIF
{
	public static int $room = 0;

	protected static function openTemporaryStream(): Psr\Http\Message\StreamInterface
	{
		return new TDroppingStream(TStream::fromTemp(), self::$room);
	}
}

/**
 * A JPEG whose stream stops taking bytes, as a disk that fills does.
 */
class TBrokenStreamJpeg extends TJPEG
{
	public function streamTo(mixed $target): int
	{
		fwrite($target, 'ab');
		throw new TIOException('streamio_write_failed', 2, 9);
	}
}

/**
 * A JPEG on a disk that fills half-way through a write.
 */
class TFullDiskJpeg extends TJPEG
{
	protected function writeHandle($handle, string $bytes): false|int
	{
		return fwrite($handle, substr($bytes, 0, intdiv(strlen($bytes), 2)));
	}
}

/**
 * A JPEG that notes the permission bits of the file it is being written to.
 */
class TModeWatchingJpeg extends TJPEG
{
	/** @var ?int The permission bits the file had while the bytes went into it. */
	public static ?int $modeWhileWriting = null;

	protected function writeHandle($handle, string $bytes): false|int
	{
		self::$modeWhileWriting = fstat($handle)['mode'] & 0o777;
		return parent::writeHandle($handle, $bytes);
	}
}

/**
 * A JPEG that notes the permission bits its temporary file was made with, before it is
 * given the target's.
 */
class TCreationModeJpeg extends TJPEG
{
	/** @var ?int The permission bits the temporary file had when it was made. */
	public static ?int $modeWhenMade = null;

	protected function changeGroup(string $file, int $group): bool
	{
		clearstatcache();
		self::$modeWhenMade = fileperms($file) & 0o777;
		return parent::changeGroup($file, $group);
	}
}

/**
 * A PSR-7 stream of another make that says which file of this machine it is.
 */
class TFileNamingStream extends TestPsr7Stream
{
	public function __construct(private ?string $path, string $data = '', private string $wrapper = 'plainfile', private mixed $wrapped = null)
	{
		parent::__construct($data);
	}

	public function getMetadata(?string $key = null): mixed
	{
		$meta = ['wrapper_type' => $this->wrapper, 'uri' => $this->path, 'wrapper_data' => $this->wrapped];
		return $key === null ? $meta : ($meta[$key] ?? null);
	}
}

/**
 * A JPEG whose write does not return: the application's error handler throws instead.
 */
class TThrowingWriteJpeg extends TJPEG
{
	protected function writeHandle($handle, string $bytes): false|int
	{
		throw new \ErrorException('fwrite(): write failed');
	}
}

/**
 * A JPEG whose temporary file is gone by the time it is to be renamed, as when the
 * directory refuses the rename.
 */
class TNoRenameJpeg extends TJPEG
{
	protected function writeHandle($handle, string $bytes): false|int
	{
		$written = fwrite($handle, $bytes);
		unlink(stream_get_meta_data($handle)['uri']);
		return $written;
	}
}

/** A stream that gives nothing at every other read, and has not ended. */
class TStallingStream extends TStreamDecorator
{
	private bool $_stalls = false;

	public function read(int $length): string
	{
		$this->_stalls = !$this->_stalls;
		return $this->_stalls ? '' : parent::read(min($length, 100));
	}
}
