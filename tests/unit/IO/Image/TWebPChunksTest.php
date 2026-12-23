<?php

use Prado\IO\Image\TImageChunk;
use Prado\IO\Image\TImageFile;
use Prado\IO\Image\TImageGraphicsMode;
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
			// A second picture with its plane, after the picture of the frame.
			$this->frame($this->chunk('ALPH', 'alpha') . $this->chunk('VP8 ', 'lossy')),
		);
		$eager = TWebP::fromString($bytes);
		$lazy = $this->lazy($bytes);
		self::assertSame(['chunks of unknown purpose in animation frames' => '5003 chunks, 80032 bytes: not a chunk a frame is made of'], $eager->getUnreadData());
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

	/**
	 * Builds a lossy picture chunk of a size: the three bytes of a key frame's tag, its
	 * start code and the two dimensions, then data.
	 * @param int $width The width the picture states.
	 * @param int $height The height it states.
	 * @param string $data What follows the header.
	 * @return string The chunk.
	 */
	private function lossy(int $width, int $height, string $data = 'data'): string
	{
		return $this->chunk('VP8 ', "\x10\x00\x00\x9D\x01\x2A" . pack('vv', $width, $height) . $data);
	}

	public function testWhatAnAlphaPlaneThatIsNotCompressedHoldsAfterItsPixelsIsRemoved(): void
	{
		// A plane that is not compressed is a byte for each pixel, after the one byte that
		// says so: what its chunk holds past them is read by no decoder.
		$header = $this->header(TWebP::Vp8xAlphaFlag);
		$plane = "\x00" . str_repeat("\x80", 6);
		$bytes = $this->webp($header, $this->chunk('ALPH', $plane . 'SECRET-alpha'), $this->lossy(3, 2));
		$clean = $this->webp($header, $this->chunk('ALPH', $plane), $this->lossy(3, 2));
		foreach ([TWebP::fromString($bytes), $this->lazy($bytes)] as $webp) {
			self::assertSame([TWebP::AlphaExcess => '1 chunk, 12 bytes: in an `ALPH` chunk that is not compressed, past the one byte it has for each pixel'], $webp->getUnreadData());
			self::assertSame(0, $webp->clearPrivateData(TPrivacyCategory::All & ~TPrivacyCategory::UnknownBlock));
			self::assertSame(1, $webp->clearPrivateData());
			self::assertSame(bin2hex($clean), bin2hex($this->streamed($webp)));
			self::assertSame([], $webp->getUnreadData());
		}

		// A plane left in its source is read to be cut, where it may be read whole.
		$lazy = $this->lazy($bytes);
		TImageFile::setMaxFileSize(8);
		try {
			$lazy->clearPrivateData(TPrivacyCategory::UnknownBlock);
			self::fail('a plane longer than may be read whole was read');
		} catch (\Prado\Exceptions\TIOException $e) {
			self::assertStringContainsString('may be read whole', $e->getMessage());
		} finally {
			TImageFile::setMaxFileSize(null);
		}
	}

	public function testOnlyAPlaneWhoseLengthIsKnownIsHeldToIt(): void
	{
		$header = $this->header(TWebP::Vp8xAlphaFlag);
		$tail = 'SECRET-alpha';
		$said = [];
		foreach ([
			// A plane that is compressed is one stream with no stated length: where it ends
			// is found by decoding it, so nothing is said of what follows it.
			'compressed' => [$this->chunk('ALPH', "\x01" . str_repeat("\x80", 6) . $tail), $this->lossy(3, 2)],
			// A plane that is as long as its pixels, or shorter, holds nothing past them.
			'exact' => [$this->chunk('ALPH', "\x00" . str_repeat("\x80", 6)), $this->lossy(3, 2)],
			'short' => [$this->chunk('ALPH', "\x00\x80"), $this->lossy(3, 2)],
			'empty' => [$this->chunk('ALPH', ''), $this->lossy(3, 2)],
			// The size is the picture's, which states it in a key frame's header alone.
			'no start code' => [$this->chunk('ALPH', "\x00" . str_repeat("\x80", 6) . $tail), $this->chunk('VP8 ', "\x10\x00\x00\x00\x00\x00\x03\x00\x02\x00data")],
			'short picture' => [$this->chunk('ALPH', "\x00" . str_repeat("\x80", 6) . $tail), $this->chunk('VP8 ', "\x10\x00\x00\x9D")],
			// A picture with no plane before it.
			'no plane' => [$this->lossy(3, 2)],
		] as $case => $chunks) {
			$webp = TWebP::fromString($this->webp($header, ...$chunks));
			$said[$case] = array_keys($webp->getUnreadData());
		}
		self::assertSame(array_fill_keys(array_keys($said), []), $said);

		// A plane that is no part of the picture is removed whole, and is not measured: a
		// second one, one beside a lossless picture, which holds its own, and one that no
		// picture follows.
		$raw = $this->chunk('ALPH', "\x00" . str_repeat("\x80", 6) . $tail);
		foreach ([
			[$this->chunk('ALPH', "\x00" . str_repeat("\x80", 6)), $raw, $this->lossy(3, 2)],
			[$raw, $this->chunk('VP8L', self::Picture)],
			[$raw],
		] as $chunks) {
			foreach ([TWebP::fromString($this->webp($header, ...$chunks)), $this->lazy($this->webp($header, ...$chunks))] as $webp) {
				self::assertSame([TWebP::StrayChunks => '1 chunk, 19 bytes: a second one, or one in a file of another kind'], $webp->getUnreadData());
				self::assertSame(1, $webp->clearPrivateData());
				self::assertStringNotContainsString('SECRET', $this->streamed($webp));
				self::assertSame([], $webp->getUnreadData());
			}
		}
	}

	public function testTheAlphaPlaneOfAFrameIsHeldToItsLengthLikeThatOfAStill(): void
	{
		$plane = "\x00" . str_repeat("\x80", 6);
		$frame = fn (string ...$chunks): string => $this->chunk('ANMF', str_repeat("\0", 16) . implode('', $chunks));
		$file = fn (string $first, string $second, string $note, string $beside): string => $this->webp(
			$this->header(TWebP::Vp8xAnimationFlag | TWebP::Vp8xAlphaFlag),
			$this->chunk('ANIM', str_repeat("\0", 6)),
			// A plane that is not compressed, as long as its pixels and then some.
			$frame($this->chunk('ALPH', $plane . $first), $this->lossy(3, 2)),
			// One that is compressed states no length, and one of the right length holds no more.
			$frame($this->chunk('ALPH', "\x01" . str_repeat("\x80", 6) . 'KEEP-compressed'), $this->lossy(3, 2)),
			$frame($this->chunk('ALPH', $plane), $this->lossy(3, 2)),
			// A lossless picture holds its own: a plane beside one is no part of it, and goes whole.
			$frame($beside, $this->chunk('VP8L', self::Picture)),
			$frame($this->chunk('ALPH', ''), $this->lossy(3, 2)),
			// A chunk of no purpose between a plane and its picture goes, and the plane is still cut.
			$frame($this->chunk('ALPH', $plane . $second), $note, $this->lossy(3, 2)),
			$frame($this->lossy(3, 2)),
		);
		$bytes = $file('SECRET-plane1', 'SECRET-plane2', $this->chunk('note', 'SECRET-note'), $this->chunk('ALPH', $plane . 'SECRET-lossless'));
		foreach ([TWebP::fromString($bytes), $this->lazy($bytes)] as $webp) {
			self::assertSame([
				'chunks of unknown purpose in animation frames' => '2 chunks, 50 bytes: not a chunk a frame is made of',
				TWebP::AlphaExcess => '2 chunks, 26 bytes: in an `ALPH` chunk that is not compressed, past the one byte it has for each pixel',
			], $webp->getUnreadData());
			self::assertSame(2, $webp->clearPrivateData());
			self::assertSame(bin2hex($file('', '', '', '')), bin2hex($this->streamed($webp)));
			self::assertSame([], $webp->getUnreadData());
		}

		// The planes alone, with nothing else in the frames to take out.
		$bytes = $file('SECRET-plane1', '', '', '');
		foreach ([TWebP::fromString($bytes), $this->lazy($bytes)] as $webp) {
			self::assertSame([TWebP::AlphaExcess], array_keys($webp->getUnreadData()));
			self::assertSame(1, $webp->clearPrivateData(TPrivacyCategory::UnknownBlock));
			self::assertSame(bin2hex($file('', '', '', '')), bin2hex($this->streamed($webp)));
		}
	}

	public function testAFrameIsOnePictureAndThePlaneOfALossyOne(): void
	{
		// Inside a frame every chunk of the picture was taken for the picture's, as many
		// as there were: a second picture was kept by a scrub of everything, and said
		// nothing of.  A frame has one, as a still has.
		$plane = $this->chunk('ALPH', "\x00" . str_repeat("\x80", 6));
		$lossy = $this->lossy(3, 2);
		$lossless = $this->chunk('VP8L', self::Picture);
		$stray = $this->chunk('ALPH', 'SECRET-alpha');
		$second = $this->lossy(3, 2, 'SECRET-second');
		$file = fn (string ...$inside): string => $this->webp(
			$this->header(TWebP::Vp8xAnimationFlag | TWebP::Vp8xAlphaFlag),
			$this->chunk('ANIM', str_repeat("\0", 6)),
			$this->chunk('ANMF', str_repeat("\0", 16) . implode('', $inside)),
		);
		$faults = [];
		foreach ([
			'a second picture' => [[$plane, $lossy, $second], [$plane, $lossy], 1],
			'a second picture with its plane' => [[$plane, $lossy, $stray, $second], [$plane, $lossy], 2],
			'a lossy picture after a lossless one' => [[$lossless, $second], [$lossless], 1],
			'a lossless picture after a lossy one' => [[$lossy, $this->chunk('VP8L', 'SECRET')], [$lossy], 1],
			'a second plane before the picture' => [[$plane, $stray, $lossy], [$plane, $lossy], 1],
			'a plane after the picture' => [[$lossy, $stray], [$lossy], 1],
			'a plane beside a lossless picture' => [[$stray, $lossless], [$lossless], 1],
			'a plane with no picture' => [[$stray], [], 1],
			'a picture and the padding after it' => [[$plane, $lossy, "\0\0\0"], [$plane, $lossy, "\0\0\0"], 0],
		] as $case => [$inside, $clean, $count]) {
			$bytes = $file(...$inside);
			foreach (['whole' => TWebP::fromString($bytes), 'lazy' => $this->lazy($bytes)] as $reader => $webp) {
				$report = $webp->getUnreadData();
				$said = $count === 0 ? $report === [] : array_keys($report) === ['chunks of unknown purpose in animation frames']
					&& str_starts_with(current($report), $count . ($count === 1 ? ' chunk, ' : ' chunks, '));
				$webp->clearPrivateData();
				if (!$said || $this->streamed($webp) !== $file(...$clean) || $webp->getUnreadData() !== [] || $webp->clearPrivateData() !== 0) {
					$faults[] = "$case, $reader";
				}
			}
		}
		self::assertSame([], $faults);
	}

	public function testAFrameIsGatheredOnceHoweverManyPlanesItHolds(): void
	{
		// What stays of a frame was built again, whole, for each plane that was cut: five
		// megabytes of planes and pictures of a few bytes took half a minute to report.
		// The walk hands back the few runs that stay, and measures one plane.
		$frame = str_repeat("\0", 16) . str_repeat($this->chunk('ALPH', "\x00\x80SECRET") . $this->lossy(1, 1), 500);
		TWebPCountingPlanes::$planes = 0;
		[$count, , $planes, $past, $kept] = TWebPCountingPlanes::sort($frame);
		self::assertSame(1, TWebPCountingPlanes::$planes);
		self::assertSame([998, 1, 6], [$count, $planes, $past]);
		self::assertSame(str_repeat("\0", 16) . $this->chunk('ALPH', "\x00\x80") . $this->lossy(1, 1), $kept);
		self::assertCount(5, TWebPCountingPlanes::walk($frame)[4], 'the header, the plane with its header and its pad byte, and the picture');
	}

	public function testAHeaderChunkIsHeldToItsFields(): void
	{
		// The extended header is ten bytes and the header of an animation six: what either
		// held past them was read by nothing, reported by nothing, and kept.
		$animation = fn (string $header, string $anim): string => $this->webp(
			$this->chunk('VP8X', chr(TWebP::Vp8xAnimationFlag) . str_repeat("\0", 9) . $header),
			$this->chunk('ANIM', str_repeat("\0", 6) . $anim),
			$this->frame(),
		);
		$bytes = $animation('SECRET-vp8x', 'SECRET-anim!');
		foreach ([TWebP::fromString($bytes), $this->lazy($bytes)] as $webp) {
			self::assertSame([TWebP::HeaderExcess => '2 chunks, 23 bytes: past the flags and the canvas, or the background and the loops'], $webp->getUnreadData());
			self::assertSame(0, $webp->clearPrivateData(TPrivacyCategory::All & ~TPrivacyCategory::UnknownBlock));
			self::assertSame($bytes, $this->streamed($webp));
			self::assertSame(1, $webp->clearPrivateData(TPrivacyCategory::UnknownBlock));
			self::assertSame($animation('', ''), $this->streamed($webp));
			self::assertSame([], $webp->getUnreadData());
		}

		// One that is out of its place goes whole, and is not counted here; one that is
		// shorter than its fields holds nothing else, and stays.
		$short = $this->webp($this->chunk('VP8X', "\x02\0\0"), $this->chunk('ANIM', "\0\0"), $this->frame());
		self::assertSame([], TWebP::fromString($short)->getUnreadData());
		$second = TWebP::fromString($this->webp($this->header(0), $this->chunk('VP8L', self::Picture), $this->chunk('VP8X', 'SECRET-second-header')));
		self::assertSame([TWebP::StrayChunks], array_keys($second->getUnreadData()));

		// A flag that goes with a chunk is cleared in the header that was cut.
		$webp = TWebP::fromString($this->webp($this->chunk('VP8X', chr(TWebP::Vp8xICCFlag) . str_repeat("\0", 9) . 'SECRET'), $this->chunk('ICCP', 'SECRET-profile'), $this->chunk('VP8L', self::Picture)));
		self::assertSame(2, $webp->clearPrivateData());
		self::assertSame($this->webp($this->header(0), $this->chunk('VP8L', self::Picture)), $webp->toBinary());
	}

	public function testAnExifBlockIsWrittenWithoutTheSignatureOfASegment(): void
	{
		// Some writers put the signature of a JPEG segment before the block.  It is read
		// past, and whatever writes the chunk leaves it out: a copy a scrub cleaned was
		// written with it.
		$block = function (string $artist): string {
			$exif = new \Prado\IO\Image\Meta\TEXIF();
			$exif->setSignature('');
			$exif->setValueByName('Artist', $artist);
			$exif->setValueByName('Orientation', 1);
			return $exif->toBinary();
		};
		$signature = \Prado\IO\Image\Meta\TEXIF::ExifSignature;
		$bytes = $this->webp(
			$this->header(TWebP::Vp8xExifFlag),
			$this->chunk('VP8L', self::Picture),
			$this->chunk('EXIF', $signature . $block('SECRET-first')),
			$this->chunk('EXIF', $signature . $block('SECRET-second')),
		);
		foreach ([TWebP::fromString($bytes), $this->lazy($bytes)] as $webp) {
			self::assertSame('SECRET-first', $webp->getEXIF()->getValueByName('Artist'));
			self::assertSame(2, $webp->clearPrivateData(TPrivacyCategory::Author));
			$out = $this->streamed($webp);
			self::assertStringNotContainsString('SECRET', $out);
			self::assertStringNotContainsString($signature, $out);
			$chunks = array_values(array_filter(TWebP::fromString($out)->getRIFF()->getChunks(), static fn (TImageChunk $chunk): bool => $chunk->getType() === 'EXIF'));
			self::assertCount(2, $chunks);
			self::assertSame($chunks[0]->getData(), $chunks[1]->getData());
		}
	}

	public function testANewPictureCarriesTheExifBlockWithoutTheSignatureOfASegment(): void
	{
		$image = imagecreatetruecolor(4, 3);
		if (!function_exists('imagewebp')) {
			self::markTestSkipped('GD on this installation cannot write WebP.');
		}
		$exif = new \Prado\IO\Image\Meta\TEXIF();
		$exif->setSignature('');
		$exif->setValueByName('Artist', 'A. Photographer');
		$block = $exif->toBinary();
		$signature = \Prado\IO\Image\Meta\TEXIF::ExifSignature;
		$carried = [];
		foreach (['signed' => $signature . $block, 'plain' => $block, 'the signature alone' => $signature, 'empty' => ''] as $case => $held) {
			$webp = TWebP::fromString($this->webp($this->header(TWebP::Vp8xExifFlag), $this->chunk('VP8L', self::Picture), $this->chunk('EXIF', $held)));
			$webp->setImage($image);
			$carried[$case] = TWebP::fromString($webp->toBinary())->getRIFF()->getChunk('EXIF')?->getData();
		}
		self::assertSame(['signed' => $block, 'plain' => $block, 'the signature alone' => null, 'empty' => ''], $carried);
	}

	public function testThePictureIsTheOneTheFileIsWrittenWith(): void
	{
		// The picture was decoded from the bytes that were read, so a file whose chunks
		// had been changed since showed a picture it no longer held; and the extended
		// header a carrier needs was given the canvas of the picture that had gone.
		if (!function_exists('imagewebp')) {
			self::markTestSkipped('GD on this installation cannot write WebP.');
		}
		$draw = static function (int $width, int $height): TWebP {
			$image = imagecreatetruecolor($width, $height);
			ob_start();
			imagewebp($image);
			return TWebP::fromString((string) ob_get_clean());
		};
		$webp = $draw(8, 6);
		$other = $draw(20, 10);
		$webp->getRIFF()->setChunk($other->getRIFF()->getChunk(TRIFFChunkType::Vp8));
		$shown = $webp->getImage(TImageGraphicsMode::GD);
		self::assertSame([20, 10], [imagesx($shown), imagesy($shown)]);
		$webp->setXmpText('<x:xmpmeta xmlns:x="adobe:ns:meta/"/>');
		$written = TWebP::fromString($webp->toBinary());
		self::assertSame([20, 10], [$written->getWidth(), $written->getHeight()]);
		self::assertSame([20, 10], [$webp->getWidth(), $webp->getHeight()]);
	}

	public function testAFrameIsCleanedForWhatItIsAndNotForWhereItStood(): void
	{
		// A packet and a profile that do not read stand ahead of the frames and are removed
		// first: the frame a scrub then cleaned was whichever stood where the one it had
		// found had stood, and the chunk hidden in that one was left for the next scrub.
		$bytes = $this->webp(
			$this->header(TWebP::Vp8xAnimationFlag | TWebP::Vp8xICCFlag | TWebP::Vp8xXmpFlag),
			$this->chunk('ICCP', 'SECRET-profile'),
			$this->chunk('XMP ', '<SECRET-packet'),
			$this->chunk('ANIM', str_repeat("\0", 6)),
			$this->frame($this->chunk('note', 'SECRET-note')),
			$this->frame(),
		);
		foreach ([TWebP::fromString($bytes), $this->lazy($bytes)] as $webp) {
			self::assertSame(3, $webp->clearPrivateData());
			$out = $this->streamed($webp);
			self::assertSame(bin2hex($this->webp($this->header(TWebP::Vp8xAnimationFlag), $this->chunk('ANIM', str_repeat("\0", 6)), $this->frame(), $this->frame())), bin2hex($out));
			self::assertSame(0, TWebP::fromString($out)->clearPrivateData());
		}
	}

	public function testAChunkIsRemovedForWhatItIsAndNotForWhereItStood(): void
	{
		// What a scrub removes it finds first and removes afterwards.  A file that opens
		// with a chunk of no known purpose has its extended header out of place, and so
		// its alpha plane too: once the first chunk had gone the header stood first, the
		// plane was the picture's again by where it stood, and it was kept.
		$bytes = $this->webp($this->chunk('note', 'SECRET-note'), $this->header(TWebP::Vp8xAlphaFlag), $this->chunk('ALPH', 'SECRET-alpha'), $this->lossy(3, 2));
		foreach ([TWebP::fromString($bytes), $this->lazy($bytes)] as $webp) {
			self::assertSame(['chunks of unknown purpose', TWebP::StrayChunks], array_keys($webp->getUnreadData()));
			self::assertSame(2, $webp->clearPrivateData());
			$out = $this->streamed($webp);
			self::assertStringNotContainsString('SECRET', $out);
			self::assertSame(0, TWebP::fromString($out)->clearPrivateData());
		}

		// A packet and a profile that do not read are removed as the chunks they were read
		// from, and the header no longer promises a kind the file then holds none of; a
		// second packet that reads is a copy, cleaned by category and kept.
		$xmp = new \Prado\IO\Image\Meta\TXMP();
		$xmp->setProperty(\Prado\IO\Image\Meta\TXMP::NS_DC, 'format', 'image/webp');
		$picture = $this->chunk('VP8L', self::Picture);
		$bytes = $this->webp(
			$this->header(TWebP::Vp8xAlphaFlag | TWebP::Vp8xICCFlag | TWebP::Vp8xXmpFlag),
			$this->chunk('ICCP', 'SECRET-profile'),
			$picture,
			$this->chunk('XMP ', '<SECRET-packet'),
			$this->chunk('XMP ', $xmp->toPacketText()),
		);
		$webp = TWebP::fromString($bytes);
		self::assertSame(2, $webp->clearPrivateData());
		self::assertSame(bin2hex($this->webp($this->header(TWebP::Vp8xAlphaFlag | TWebP::Vp8xXmpFlag), $picture, $this->chunk('XMP ', $xmp->toPacketText()))), bin2hex($webp->toBinary()));
		self::assertSame('image/webp', $webp->getXMP()->getProperty(\Prado\IO\Image\Meta\TXMP::NS_DC, 'format'));
		self::assertSame([], $webp->getUnreadData());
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

/** The class, counting the planes whose length it asks for. */
class TWebPCountingPlanes extends TWebP
{
	public static int $planes = 0;

	/** What sorting a frame hands back. */
	public static function sort(string $frame): array
	{
		return static::sortFrame($frame);
	}

	/** What the walk of a frame hands back. */
	public static function walk(string $frame): array
	{
		return static::walkFrame($frame);
	}

	protected static function planeLength(string $first, string $head): ?int
	{
		self::$planes++;
		return parent::planeLength($first, $head);
	}
}
