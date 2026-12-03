<?php

use Prado\IO\Image\TImageChunk;
use Prado\IO\Image\TImageFile;
use Prado\IO\Image\TPrivacyCategory;
use Prado\IO\Image\TRIFFChunkType;
use Prado\IO\Image\TWebP;

/**
 * A WebP is its chunks in the places the format gives them: the extended header first, an
 * animation's frames under a header that says it is one, a still's one picture.  A chunk of
 * the picture anywhere else is read by no decoder, and what a frame left in its source
 * holds is gone through there, so the eager and the lazy reader say the same of a file.
 */
class TWebPChunksTest extends PHPUnit\Framework\TestCase
{
	/** The smallest lossless picture there is: 1x1, whose header says it has transparency. */
	private const Picture = "\x2f\x00\x00\x00\x10\x07\x10\x11\x11\x88\x88\xfe\x07";

	private function chunk(string $id, string $payload): string
	{
		return ContainerFixtures::chunk($id, $payload);
	}

	private function webp(string ...$chunks): string
	{
		$body = 'WEBP' . implode('', $chunks);
		return 'RIFF' . pack('V', strlen($body)) . $body;
	}

	private function header(int $flags): string
	{
		return $this->chunk('VP8X', chr($flags) . str_repeat("\0", 9));
	}

	private function frame(string $inside = ''): string
	{
		return $this->chunk('ANMF', str_repeat("\0", 16) . $this->chunk('VP8L', self::Picture) . $inside);
	}

	private function lazy(string $bytes): TWebP
	{
		return TWebP::fromStreamLazy(TestIOHelper::dataResource($bytes));
	}

	private function streamed(TWebP $webp): string
	{
		$out = TestIOHelper::dataResource('');
		$webp->streamTo($out);
		rewind($out);
		return (string) stream_get_contents($out);
	}

	/** @return string[] The types of a file's chunks, in order. */
	private function types(string $bytes): array
	{
		return array_map(static fn (TImageChunk $chunk): string => $chunk->getType(), TWebP::fromString($bytes)->getRIFF()->getChunks());
	}

	public function testAChunkOfThePictureOutOfItsPlaceIsNoPartOfThePicture(): void
	{
		$picture = $this->chunk('VP8L', self::Picture);
		$profile = $this->chunk('ICCP', ICCProfileBuilder::sRgb());
		$bytes = $this->webp(
			$this->header(TWebP::Vp8xAlphaFlag | TWebP::Vp8xICCFlag),
			$profile,
			$picture,
			$this->chunk('ICCP', 'SECRET-profile'),
			$this->chunk('ANIM', 'SECRET-anim'),
			$this->chunk('ANMF', 'SECRET-frame'),
			$this->chunk('ALPH', 'SECRET-alpha'),
			$this->chunk('VP8 ', 'SECRET-second'),
			$this->chunk('VP8X', 'SECRET-header'),
			$this->chunk('ds64', 'SECRET-sizes'),
		);
		foreach ([TWebP::fromString($bytes), $this->lazy($bytes)] as $webp) {
			self::assertSame([
				'metadata chunks not read' => '1 chunk, 14 bytes: a second copy, or one that did not parse',
				TWebP::StrayChunks => '5 chunks, 61 bytes: a second one, or one in a file of another kind',
				'chunks of unknown purpose' => '1 chunk, 12 bytes: not a chunk this library knows',
			], $webp->getUnreadData());
			self::assertSame(3, $webp->clearPrivateData());
			$out = $this->streamed($webp);
			self::assertSame($this->webp($this->header(TWebP::Vp8xAlphaFlag | TWebP::Vp8xICCFlag), $profile, $picture), $out);
			self::assertSame([], TWebP::fromString($out)->getUnreadData());
		}

		// One flag takes one kind.
		$webp = TWebP::fromString($bytes);
		self::assertSame(1, $webp->clearPrivateData(TPrivacyCategory::UnreadCarrier));
		self::assertStringNotContainsString('SECRET-profile', $webp->toBinary());
		self::assertStringContainsString('SECRET-anim', $webp->toBinary());
	}

	public function testWhatAFileIsDecidesWhichChunksAreItsPicture(): void
	{
		$picture = $this->chunk('VP8L', self::Picture);
		$alpha = $this->chunk('ALPH', 'alpha');

		// A still under an extended header: one alpha plane before the picture, and no other.
		$still = $this->webp($this->header(TWebP::Vp8xAlphaFlag), $alpha, $this->chunk('VP8 ', 'lossy'), $alpha);
		self::assertSame([TWebP::StrayChunks => '1 chunk, 5 bytes: a second one, or one in a file of another kind'], TWebP::fromString($still)->getUnreadData());
		$twice = $this->webp($this->header(TWebP::Vp8xAlphaFlag), $alpha, $alpha, $this->chunk('VP8 ', 'lossy'));
		self::assertStringStartsWith('1 chunk, ', TWebP::fromString($twice)->getUnreadData()[TWebP::StrayChunks]);

		// A simple file has no extended header, and so no alpha plane and no frames.
		$simple = $this->webp($alpha, $picture, $this->frame());
		$webp = TWebP::fromString($simple);
		self::assertStringStartsWith('2 chunks, ', $webp->getUnreadData()[TWebP::StrayChunks]);
		$webp->clearPrivateData(TPrivacyCategory::UnknownBlock);
		self::assertSame($this->webp($picture), $webp->toBinary());

		// An animation is its frames: a picture beside them is none of them.
		$animation = $this->webp($this->header(TWebP::Vp8xAnimationFlag), $this->chunk('ANIM', str_repeat("\0", 6)), $this->frame(), $picture, $alpha, $this->chunk('ANIM', 'SECRET'), $this->frame());
		$webp = TWebP::fromString($animation);
		self::assertStringStartsWith('3 chunks, ', $webp->getUnreadData()[TWebP::StrayChunks]);
		$webp->clearPrivateData();
		self::assertSame(['VP8X', 'ANIM', 'ANMF', 'ANMF'], $this->types($webp->toBinary()));

		// A header with no flag byte says nothing, and an empty file holds nothing.
		self::assertSame([], TWebP::fromString($this->webp($this->chunk('VP8X', ''), $picture))->getUnreadData());
		self::assertSame([], TWebP::fromString($this->webp())->getUnreadData());
	}

	public function testAFrameLeftInItsSourceIsGoneThroughThere(): void
	{
		// More small chunks than one window of headers holds, bytes that are no chunk
		// after them, and a frame that ends in padding.
		$notes = str_repeat($this->chunk('note', 'SECRETxx'), 5000);
		$bytes = $this->webp(
			$this->header(TWebP::Vp8xAnimationFlag),
			$this->chunk('ANIM', str_repeat("\0", 6)),
			$this->frame($notes . "\x01\x02\x03\x04"),
			$this->frame("\0\0"),
			$this->frame($this->chunk('ALPH', 'alpha') . $this->chunk('VP8 ', 'lossy')),
		);
		$eager = TWebP::fromString($bytes);
		$lazy = $this->lazy($bytes);
		self::assertSame(['chunks of unknown purpose in animation frames' => '5001 chunks, 80004 bytes: not a chunk a frame is made of'], $eager->getUnreadData());
		self::assertSame($eager->getUnreadData(), $lazy->getUnreadData());
		self::assertSame(1, $eager->clearPrivateData());
		self::assertSame(1, $lazy->clearPrivateData());
		self::assertSame($eager->toBinary(), $this->streamed($lazy));
		self::assertStringNotContainsString('SECRET', $eager->toBinary());
		self::assertSame([], $this->lazy($eager->toBinary())->getUnreadData());

		// Only a frame that holds such a chunk is read, and no more of them than may be held.
		$lazy = $this->lazy($bytes);
		TImageFile::setMaxFileSize(1024);
		try {
			$lazy->clearPrivateData(TPrivacyCategory::UnknownBlock);
			self::fail('a frame longer than may be read whole was read');
		} catch (\Prado\Exceptions\TIOException $e) {
			self::assertStringContainsString('may be read whole', $e->getMessage());
		} finally {
			TImageFile::setMaxFileSize(null);
		}
	}

	public function testASimpleLosslessPictureWithTransparencySaysSoInItsHeader(): void
	{
		$flags = static fn (TWebP $webp): int => ord($webp->getRIFF()->getChunk(TRIFFChunkType::Vp8Extended)->getData()[0]);
		$simple = $this->webp($this->chunk('VP8L', self::Picture));
		foreach ([TWebP::fromString($simple), $this->lazy($simple)] as $webp) {
			$webp->setXmpText('<x:xmpmeta xmlns:x="adobe:ns:meta/"/>');
			self::assertSame(TWebP::Vp8xAlphaFlag | TWebP::Vp8xXmpFlag, $flags($webp));
			self::assertSame(TWebP::Vp8xAlphaFlag | TWebP::Vp8xXmpFlag, $flags(TWebP::fromString($this->streamed($webp))));
		}

		// A picture that says it has none, and one that is not lossless, get no such flag.
		$opaque = self::Picture;
		$opaque[4] = "\x00";
		foreach ([$this->chunk('VP8L', $opaque), $this->chunk('VP8L', 'x'), $this->chunk('VP8 ', str_repeat("\0", 10))] as $picture) {
			$webp = TWebP::fromString($this->webp($picture));
			$webp->setXmpText('<x:xmpmeta xmlns:x="adobe:ns:meta/"/>');
			self::assertSame(TWebP::Vp8xXmpFlag, $flags($webp));
		}
	}

	public function testAFileOpenedLazilyIsComposedOnlyWhereItMayBeReadWhole(): void
	{
		$bytes = $this->webp($this->chunk('VP8L', self::Picture . str_repeat("\0", 2001))) . "\x01trailing";
		$lazy = $this->lazy($bytes);
		self::assertSame($bytes, $lazy->toBinary());
		self::assertSame($bytes, (string) $lazy);
		self::assertSame($bytes, $lazy->toStream()->getContents());

		TImageFile::setMaxFileSize(1024);
		try {
			self::assertSame($bytes, $this->streamed($lazy), 'written from its source without being held');
			$lazy->toBinary();
			self::fail('a file longer than may be read whole was composed');
		} catch (\Prado\Exceptions\TIOException $e) {
			self::assertStringContainsString('opened lazily', $e->getMessage());
		} finally {
			TImageFile::setMaxFileSize(null);
		}
		// A file that was read whole is held already, and is composed whatever the ceiling.
		$eager = TWebP::fromString($bytes);
		TImageFile::setMaxFileSize(1024);
		try {
			self::assertSame($bytes, $eager->toBinary());
		} finally {
			TImageFile::setMaxFileSize(null);
		}
	}

	public function testAPictureOpenedLazilyIsDecodedFromItsSource(): void
	{
		TestGraphics::requireLibrary();
		$decoded = $this->lazy($this->webp($this->chunk('VP8L', self::Picture)))->getImage();
		if ($decoded === false) {
			self::markTestSkipped('The graphics library on this installation cannot read WebP.');
		}
		self::assertNotFalse($decoded);
	}

	public function testOnlyAsManySecondCopiesAreListedAsAScrubReads(): void
	{
		$packet = '<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#"><rdf:Description rdf:about="" xmlns:dc="http://purl.org/dc/elements/1.1/" dc:creator="SECRET"/></rdf:RDF></x:xmpmeta>';
		$copies = TImageFile::MaxFurtherCopies + 4;
		$bytes = $this->webp($this->header(TWebP::Vp8xXmpFlag), $this->chunk('VP8L', self::Picture), str_repeat($this->chunk('XMP ', $packet), 1 + $copies));
		$webp = TWebP::fromString($bytes);
		self::assertSame(['metadata chunks not read' => sprintf('4 chunks, %d bytes: a second copy, or one that did not parse', 4 * strlen($packet))], $webp->getUnreadData());

		// The copies that are read are cleaned by category, where they lie; the rest stay
		// until what is unread is asked for.
		$webp->clearPrivateData(TPrivacyCategory::Author);
		self::assertSame(4, substr_count($webp->toBinary(), 'SECRET'));
		self::assertSame(1 + $copies, substr_count($webp->toBinary(), 'XMP '));
		$webp->clearPrivateData();
		self::assertStringNotContainsString('SECRET', $webp->toBinary());
	}
}
