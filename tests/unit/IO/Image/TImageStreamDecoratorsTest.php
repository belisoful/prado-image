<?php

use Belisoful\Image\AVIImage;
use Belisoful\Image\BMFFFile;
use Belisoful\Image\GIFImage;
use Belisoful\Image\ImageFile;
use Belisoful\Image\JPEGImage;
use Belisoful\Image\JXLImage;
use Belisoful\Image\Meta\EXIF;
use Belisoful\Image\PNGImage;
use Belisoful\Image\Stream\SourceRange;
use Belisoful\Image\TIFFImage;
use Belisoful\Image\WebPImage;
use PHPUnit\Framework\TestCase;
use Prado\Exceptions\TIOException;
use Prado\IO\Stream\TBinaryStream;
use Prado\IO\Stream\TCachingStream;
use Prado\IO\Stream\TLazyOpenStream;
use Prado\IO\Stream\TLimitStream;
use Prado\IO\Stream\TStreamDecorator;
use Prado\IO\TStream;

/**
 * php-image over PRADO's streams: every container is read and written through them, and a
 * file read lazily is never written over its own source through one, which
 * src/IO/Image/register.php sees to.
 */
class TImageStreamDecoratorsTest extends TestCase
{
	/** A JPEG of coded data that is no picture, which nothing here decodes. */
	private static function jpeg(): string
	{
		return "\xFF\xD8\xFF\xC0" . pack('nCnnC', 11, 8, 4, 4, 1) . "\x01\x11\x00"
			. "\xFF\xDA\x00\x08\x01\x01\x00\x00\x3F\x00" . str_repeat("\x55", 500) . "\xFF\xD9";
	}

	public function testALazyFileIsNotWrittenOverItsSourceThroughAStreamOfPrado(): void
	{
		$bytes = self::jpeg();
		$source = TStream::fromString($bytes);
		$cases = [
			'a window' => [$source, new TLimitStream($source)],
			'a decorator over a window' => [$source, new TBinaryStream(new TLimitStream($source))],
			'one opened when used' => [$source, new TLazyOpenStream(static fn () => $source)],
			'read through a window' => [new TLimitStream($source), $source],
			'a cache that fills from it' => [new TCachingStream($source), $source],
			'a cache kept in it' => [$source, new TCachingStream($source, new TLimitStream($source))],
			'another stream over its resource' => [TStream::fromResource($source->getResource(), false), new TBinaryStream($source)],
			'a handle over it' => [$source, TStream::asResource($source)],
			'read through a handle over it' => [TStream::fromResource(TStream::asResource($source)), $source],
			'a handle over a window' => [$source, TStream::asResource(new TLimitStream($source))],
		];
		foreach ($cases as $name => [$from, $to]) {
			$source->rewind();
			$image = JPEGImage::fromStreamLazy($from);
			$exif = new EXIF();
			$exif->setValueByName('Artist', str_repeat('a', 900));
			$image->setEXIF($exif);
			try {
				$image->streamTo($to);
				$refused = false;
			} catch (\InvalidArgumentException) {
				$refused = true;
			}
			$source->rewind();
			self::assertTrue($refused && $source->getContents() === $bytes, $name);
		}
	}

	public function testAnotherStreamIsWritten(): void
	{
		$source = TStream::fromString($bytes = self::jpeg());
		$target = TStream::fromTemp();
		JPEGImage::fromStreamLazy($source)->streamTo(new TBinaryStream($target));
		$target->rewind();
		self::assertSame($bytes, $target->getContents());
	}

	public function testAnExceptionOfAPradoStreamIsTheDocumentedOne(): void
	{
		$stream = new class (TStream::fromString(self::jpeg())) extends TStreamDecorator {
			private int $reads = 0;

			public function read(int $length): string
			{
				return ++$this->reads === 1 ? parent::read($length) : throw new TIOException('imagestreams_write_incomplete', 0, 0);
			}
		};
		try {
			JPEGImage::fromStreamLazy($stream);
			self::fail('The stream was read.');
		} catch (\RuntimeException $e) {
			for ($first = $e; $first->getPrevious() !== null; $first = $first->getPrevious());
			self::assertInstanceOf(TIOException::class, $first);
		}
	}

	/** @return array<class-string<ImageFile>, string> A file of each container. */
	private static function files(): array
	{
		$files = [
			JPEGImage::class => self::jpeg(),
			TIFFImage::class => ContainerFixtures::tiff(['P0' => ['ifd', [[256, 4, pack('V', 1)], [270, 2, str_repeat('a', 99) . "\0"]], null]]),
			AVIImage::class => ContainerFixtures::avi(),
			BMFFFile::class => ContainerFixtures::heif(),
			JXLImage::class => ContainerFixtures::jxl(),
			// One black pixel each.
			GIFImage::class => 'GIF89a' . pack('vvCCC', 1, 1, 0x80, 0, 0) . "\0\0\0\xFF\xFF\xFF," . pack('vvvvC', 0, 0, 1, 1, 0) . "\x02\x02\x44\x01\x00;",
			WebPImage::class => 'RIFF' . pack('V', 26) . 'WEBPVP8L' . pack('V', 13) . "\x2F\0\0\0\x10\x07\x10\x11\x11\x88\x88\xFE\x07\0",
		];
		$png = "\x89PNG\r\n\x1A\n";
		// The image data is a stored block of zlib's, so that no extension is needed.
		foreach (['IHDR' => pack('NNC5', 1, 1, 8, 0, 0, 0, 0), 'IDAT' => "\x78\x01\x01" . pack('vv', 2, 0xFFFD) . "\0\0" . pack('N', 0x00020001), 'IEND' => ''] as $type => $data) {
			$png .= pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
		}
		return $files + [PNGImage::class => $png];
	}

	public function testEveryContainerIsReadAndWrittenThroughAStreamOfPrado(): void
	{
		$seen = $expected = [];
		foreach (self::files() as $class => $bytes) {
			$written = bin2hex($class::fromString($bytes)->toBinary());
			// The source gives nothing on every other read, and few bytes on the rest; the
			// target takes a few at a time.
			$slow = new class (TStream::fromString($bytes)) extends TStreamDecorator {
				private bool $stalls = false;

				public function read(int $length): string
				{
					$this->stalls = !$this->stalls;
					return $this->stalls ? '' : parent::read(min($length, 100));
				}
			};
			$target = TStream::fromTemp();
			$class::fromStreamLazy($slow)->streamTo(new class ($target) extends TStreamDecorator {
				public function write(string $string): int
				{
					return parent::write(substr($string, 0, 5));
				}
			});
			$target->rewind();
			$seen[$class]['slow'] = bin2hex($target->getContents());

			// As a resource, both ways, and through a window over part of a longer stream.
			$resource = TStream::fromString($bytes)->detach();
			$class::fromStreamLazy($resource)->streamTo($handle = fopen('php://memory', 'w+b'));
			$seen[$class]['resource'] = bin2hex((string) stream_get_contents($handle, -1, 0));
			$window = new TLimitStream(TStream::fromString('before' . $bytes . 'after'), strlen($bytes), 6);
			$class::fromStreamLazy($window)->streamTo($target = TStream::fromTemp());
			$target->rewind();
			$seen[$class]['window'] = bin2hex($target->getContents());
			$seen[$class]['whole'] = bin2hex($class::fromStream(TStream::fromString($bytes))->toBinary());
			$expected[$class] = array_fill_keys(['slow', 'resource', 'window', 'whole'], $written);
		}
		self::assertCount(8, $seen);
		self::assertSame($expected, $seen);
	}

	public function testARangeOfAPradoStreamIsReadFromItsPlaceOrRefused(): void
	{
		$source = TStream::fromString('0123456789');
		$source->seek(7);
		self::assertSame('0123', (new SourceRange($source, 0, 4))->read());
		$short = new SourceRange($source, 6, 40);
		foreach ([static fn () => $short->read(), static fn () => $short->writeTo(TStream::fromMemory())] as $index => $take) {
			try {
				$take();
				self::fail("Take $index gave fewer bytes than the range has.");
			} catch (\RuntimeException $e) {
				self::assertNotSame('', $e->getMessage());
			}
		}
	}
}
