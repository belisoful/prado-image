<?php

use Prado\Exceptions\TInvalidDataTypeException;
use Prado\Exceptions\TIOException;
use Prado\IO\Image\Meta\TEXIF;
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
use Prado\IO\Stream\TDroppingStream;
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
		self::assertSame([strlen($long->toBinary()), 0x10000], [$slow->largest, $slow->largestAfterFirst]);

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
			// A stream wrapper has no rename to rely on and is written directly.
			self::assertSame(strlen($jpeg->toBinary()), $jpeg->save('php://memory'));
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

				// To a wrapper there is nothing to rename over, and it is streamed there.
				self::assertSame(strlen($expected), $jpeg->save('php://memory'));
				self::assertSame(2, TStreamWatchingJpeg::$streamed);
			} finally {
				fclose($source);
			}
		});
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

	public function testAFailureToOpenOrWriteIsTheDocumentedExceptionUnderAStrictHandler()
	{
		set_error_handler(static function (int $level, string $message): bool {
			if ((error_reporting() & $level) === 0) {
				return false;
			}
			throw new \ErrorException($message, 0, $level);
		});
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
					TJPEG::fromString($this->jpegBytes())->writeTo($near);
					self::fail('a write to a broken socket was reported as made');
				} catch (TIOException $e) {
					// The framework's stream is what found the write refused.
					self::assertSame('imagefile_stream_failed', $e->getErrorCode());
					self::assertInstanceOf(\RuntimeException::class, $e->getPrevious());
				}
				fclose($near);
			}
		} finally {
			restore_error_handler();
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
