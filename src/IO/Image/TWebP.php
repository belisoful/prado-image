<?php

/**
 * TWebP class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/pradosoft/prado
 * @license https://github.com/pradosoft/prado/blob/master/LICENSE
 */

namespace Prado\IO\Image;

use Prado\Exceptions\TInvalidDataTypeException;
use Prado\Exceptions\TIOException;
use Prado\IO\Image\Meta\TIPTC;
use Prado\IO\TStream;
use Prado\Prado;
use Psr\Http\Message\StreamInterface;

/**
 * TWebP class.
 *
 * Reads a WebP image, which is a {@see TRIFF} container with the `WEBP` form type.  It
 * reports the pixel dimensions from whichever bitstream chunk is present:
 *
 * | Chunk  | Variant   | Dimension source                                       |
 * |--------|-----------|--------------------------------------------------------|
 * | VP8&nbsp;  | lossy     | 14-bit width and height after the 0x9d012a start code. |
 * | VP8L   | lossless  | 14-bit width-1 and height-1 packed after the 0x2f sig. |
 * | VP8X   | extended  | 24-bit canvas width-1 and height-1.                    |
 *
 * The container is read-write: the `ICCP`, `EXIF`, and `XMP ` chunks are read and written
 * through {@see getICCProfile()}/{@see setICCProfile()}, {@see getEXIF()}/{@see setEXIF()},
 * and {@see getXMP()}/{@see setXMP()}, each placed by {@see ChunkOrder} with its `VP8X`
 * feature flag kept in step (a simple file gains the `VP8X` header the metadata requires).
 * The bitstream itself round-trips through {@see getImage()}/{@see setImage()}, which carry
 * the metadata onto the re-encoded pixels.  WebP defines no IPTC carrier, so
 * {@see setIPTC()} throws rather than silently dropping the records.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 */
class TWebP extends TImageFile
{
	/**
	 * @var class-string<TImageChunk> The class created for chunks.
	 *   A subclass names its own here to have that created instead.
	 */
	public const ChunkClass = TImageChunk::class;

	/**
	 * @var class-string<TRIFF> The class created for RIFF containers.
	 *   A subclass names its own here to have that created instead.
	 */
	public const RiffClass = TRIFF::class;

	/** The VP8X flag bit marking an XMP chunk present. */
	public const Vp8xXmpFlag = 0x04;

	/** The VP8X flag bit marking an EXIF chunk present. */
	public const Vp8xExifFlag = 0x08;

	/** The VP8X flag bit marking an ICC profile chunk present. */
	public const Vp8xICCFlag = 0x20;

	/** The `VP8X` flag saying the picture has transparency. */
	public const Vp8xAlphaFlag = 0x10;

	/** The `VP8X` flag saying the file is an animation: its picture is its frames. */
	public const Vp8xAnimationFlag = 0x02;

	/** The length of what an animation frame opens with: its place, its size, how long it is shown and how it is drawn. */
	public const FrameHeaderLength = 16;

	/** The chunks an animation frame's picture is made of. */
	public const FramePictureChunks = [TRIFFChunkType::Alpha, TRIFFChunkType::Vp8, TRIFFChunkType::Vp8Lossless];

	/**
	 * @var string[] The chunk order the WebP container specification defines: the
	 *   extended header, then the color profile, then the animation and image data, then
	 *   the metadata.  A new chunk is placed by this ranking rather than appended.
	 */
	public const ChunkOrder = [TRIFFChunkType::Vp8Extended, TRIFFChunkType::ICCProfile, TRIFFChunkType::Animation, TRIFFChunkType::AnimationFrame, TRIFFChunkType::Alpha, TRIFFChunkType::Vp8, TRIFFChunkType::Vp8Lossless, TRIFFChunkType::Exif, TRIFFChunkType::Xmp];

	/**
	 * @var string[] The chunks this class knows, each in the place the format gives it and
	 *   nowhere else ({@see classifyUnreadChunks()}).  The size table of a 64-bit container
	 *   is not among them: a WebP is a plain `RIFF` file, in which `ds64` means nothing.
	 */
	public const KnownChunks = self::ChunkOrder;

	/** The name a scrub's report gives the chunks of a picture that lie where no decoder reads them. */
	public const StrayChunks = 'chunks of the picture where no decoder reads them';

	/** @var array<string, int> The metadata chunk ids and the `VP8X` flag each one sets. */
	public const MetaChunkFlags = [
		TRIFFChunkType::ICCProfile => self::Vp8xICCFlag,
		TRIFFChunkType::Exif => self::Vp8xExifFlag,
		TRIFFChunkType::Xmp => self::Vp8xXmpFlag,
	];

	/** @var ?TRIFF The parsed RIFF container backing the WebP. */
	private ?TRIFF $_riff = null;

	/**
	 * Returns the format name.
	 * @return string Always 'WebP'.
	 */
	public function getFormat(): string
	{
		return 'WebP';
	}

	/**
	 * Indicates whether the bytes are a RIFF container of the `WEBP` form type.
	 * @param string $data The candidate image bytes.
	 * @return bool Whether the data is a WebP.
	 */
	public static function isWebP(string $data): bool
	{
		return strlen($data) >= 12 && strncmp($data, 'RIFF', 4) === 0 && strncmp(substr($data, 8, 4), 'WEBP', 4) === 0;
	}

	/**
	 * Returns the RIFF container backing the WebP.
	 * @return ?TRIFF The RIFF container, or null before parsing.
	 */
	public function getRIFF(): ?TRIFF
	{
		return $this->_riff;
	}

	/**
	 * Returns the XMP packet text of the `XMP ` chunk.
	 * @return ?string The packet text, or null when absent.
	 */
	public function getXmpText(): ?string
	{
		return $this->_riff?->getChunk(TRIFFChunkType::Xmp)?->getData();
	}

	/**
	 * Sets (or removes, when null) the XMP packet.  WebP carries metadata only in the
	 * extended format, so a simple file gains a `VP8X` header (with the canvas size and
	 * the XMP flag) as the specification requires.
	 * @param ?string $xmp The packet text, or null to drop the chunk.
	 */
	public function setXmpText(?string $xmp): void
	{
		$this->setMetaChunk(TRIFFChunkType::Xmp, self::Vp8xXmpFlag, $xmp);
	}

	/**
	 * Stores (or removes, when null) a metadata chunk and keeps the matching `VP8X`
	 * feature flag in step.  WebP carries metadata only in the extended format, so a
	 * simple file gains a `VP8X` header with its canvas size as the specification
	 * requires, and the chunk is placed by {@see ChunkOrder} rather than appended.
	 * @param string $id The four-character chunk id.
	 * @param int $flag The `VP8X` feature flag bit for that chunk.
	 * @param ?string $data The chunk payload, or null to remove the chunk.
	 */
	protected function setMetaChunk(string $id, int $flag, ?string $data): void
	{
		if ($this->_riff === null) {
			return;
		}
		if ($data === null) {
			$this->_riff->removeChunk($id);
			$this->setVp8xFlag($flag, false);
			return;
		}
		$this->ensureVp8x();
		$this->_riff->setChunkInOrder(new (static::ChunkClass)($id, strlen($data), 0, $data), self::ChunkOrder);
		$this->setVp8xFlag($flag, true);
	}

	/**
	 * Returns the XMP packet parsed as a {@see \Prado\IO\Image\Meta\TXMP} DOM.
	 * @return ?\Prado\IO\Image\Meta\TXMP The XMP, or null when absent or unparsable.
	 */
	public function getXMP(): ?\Prado\IO\Image\Meta\TXMP
	{
		$text = $this->getXmpText();
		if ($text === null) {
			return null;
		}
		$xmp = static::XmpClass::parse($text);
		return $xmp === false ? null : $xmp;
	}

	/**
	 * Sets (or removes, when null) the XMP packet.
	 * @param ?\Prado\IO\Image\Meta\TXMP $xmp The XMP, or null to drop the chunk.
	 */
	public function setXMP(?\Prado\IO\Image\Meta\TXMP $xmp): void
	{
		$this->setXmpText($xmp?->toPacketText());
	}

	/**
	 * Returns the EXIF metadata of the `EXIF` chunk, whose payload is bare TIFF bytes
	 * (WebP carries no `Exif\0\0` segment signature).
	 * @return ?\Prado\IO\Image\Meta\TEXIF The EXIF, or null when absent or unparsable.
	 */
	public function getEXIF(): ?\Prado\IO\Image\Meta\TEXIF
	{
		$data = $this->_riff?->getChunk(TRIFFChunkType::Exif)?->getData();
		if ($data === null || $data === '') {
			return null;
		}
		try {
			// Some writers put the signature of a JPEG segment before the TIFF structure.
			$exif = static::ExifClass::fromSegment($data) ?: static::ExifClass::fromTiffString($data);
		} catch (TIOException $e) {
			return null;
		}
		$exif->setSignature('');
		$exif->setIsTiffFile(false);   // a block inside a WebP, whatever its first directory holds
		return $exif;
	}

	/**
	 * Sets (or removes, when null) the EXIF metadata, writing the bare TIFF bytes the
	 * `EXIF` chunk carries and flagging the feature in `VP8X`.
	 * @param ?\Prado\IO\Image\Meta\TEXIF $exif The EXIF, or null to drop the chunk.
	 */
	public function setEXIF(?\Prado\IO\Image\Meta\TEXIF $exif): void
	{
		if ($exif !== null) {
			$exif->setSignature('');   // the chunk holds no segment signature
		}
		$this->setMetaChunk(TRIFFChunkType::Exif, self::Vp8xExifFlag, $exif?->toBinary());
	}

	/**
	 * Returns the ICC color profile of the `ICCP` chunk.
	 * @return ?string The ICC profile bytes, or null when absent.
	 */
	public function getICCProfile(): ?string
	{
		$data = $this->_riff?->getChunk(TRIFFChunkType::ICCProfile)?->getData();
		return $data === '' ? null : $data;
	}

	/**
	 * Sets (or removes, when null) the ICC color profile, writing the `ICCP` chunk and
	 * flagging the feature in `VP8X`.
	 * @param ?string $profile The ICC profile bytes, or null to drop the chunk.
	 */
	public function setICCProfile(?string $profile): void
	{
		$this->setMetaChunk(TRIFFChunkType::ICCProfile, self::Vp8xICCFlag, $profile);
	}

	/**
	 * Returns the IPTC record set, which a WebP container cannot carry.
	 * @return ?TIPTC Always null.
	 */
	public function getIPTC(): ?TIPTC
	{
		return null;
	}

	/**
	 * Refuses an IPTC record set: the WebP container specification defines chunks for
	 * EXIF, XMP, and an ICC profile only, and there is no established convention for IIM
	 * records.  Rather than accept data it would drop on {@see save()}, this throws — put
	 * the equivalent properties in {@see setXMP() XMP}, which WebP does carry.
	 * @param ?TIPTC $iptc The IPTC record set; only null is accepted.
	 * @throws TIOException When an IPTC record set is given.
	 */
	public function setIPTC(?TIPTC $iptc): void
	{
		if ($iptc !== null) {
			throw new TIOException('webp_iptc_unsupported');
		}
	}

	/**
	 * Decodes the WebP bitstream into a graphics-library image.
	 * @param ?string $mode The {@see TImageGraphicsMode} to decode in; null for the default.
	 * @throws TIOException When the file was opened lazily and its picture is more than may
	 *   be read whole.
	 * @return false|\GdImage|\Imagick The image, or false when the build cannot read WebP.
	 */
	public function getImage(?string $mode = null): false|\GdImage|\Imagick
	{
		// A file opened lazily holds no bytes of its own: the picture is in its source, and
		// is read from there where the file may be read whole.
		$bytes = $this->getBytesDirect();
		return static::GraphicsClass::decode($bytes === '' && $this->_riff !== null ? $this->toBinary() : $bytes, $mode);
	}

	/**
	 * Re-encodes the WebP from a graphics-library image, carrying the existing ICC
	 * profile and EXIF/XMP metadata onto the new bitstream so an edit does not strip it.
	 * @param \GdImage|\Imagick $image The source image.
	 * @param int $quality The WebP quality. Default 80.
	 * @throws TIOException When the image's graphics library cannot write WebP.
	 */
	public function setImage(\GdImage|\Imagick $image, int $quality = 80): void
	{
		$bytes = static::GraphicsClass::encode($image, IImageGraphicsLibrary::FormatWebP, $quality);
		if ($bytes === false) {
			throw new TIOException('webp_encode_unavailable', static::GraphicsClass::getModeOf($image));
		}
		$carried = [];
		foreach (self::MetaChunkFlags as $id => $flag) {
			$data = $this->_riff?->getChunk($id)?->getData();
			if ($data !== null) {
				$carried[$id] = $data;
			}
		}
		$this->load($bytes);
		foreach ($carried as $id => $data) {
			$this->setMetaChunk($id, self::MetaChunkFlags[$id], $data);
		}
		$this->setBytesDirect($this->compose());
	}

	/**
	 * Creates a WebP from a graphics-library image.
	 * @param \GdImage|\Imagick $image The source image.
	 * @param int $quality The WebP quality. Default 80.
	 * @throws TIOException When the image's graphics library cannot write WebP.
	 * @return static The new WebP.
	 */
	public static function fromImage(\GdImage|\Imagick $image, int $quality = 80): static
	{
		$bytes = static::GraphicsClass::encode($image, IImageGraphicsLibrary::FormatWebP, $quality);
		if ($bytes === false) {
			throw new TIOException('webp_encode_unavailable', static::GraphicsClass::getModeOf($image));
		}
		return static::fromString($bytes);
	}

	/**
	 * Adds the extended-format `VP8X` header when the file lacks one, carrying the
	 * canvas size the simple bitstream declares and the transparency a lossless one has.
	 */
	protected function ensureVp8x(): void
	{
		if ($this->_riff === null || $this->_riff->getChunk(TRIFFChunkType::Vp8Extended) !== null) {
			return;
		}
		$width = max(1, (int) $this->getWidth());
		$height = max(1, (int) $this->getHeight());
		// A lossless picture says in its own header whether it has transparency, and the
		// extended header has to say so too: libwebp refuses a file whose two disagree.
		$lossless = $this->_riff->getChunk(TRIFFChunkType::Vp8Lossless);
		$head = $lossless === null ? '' : self::readHead($lossless, 5);
		$alpha = strlen($head) === 5 && $head[0] === "\x2f" && (ord($head[4]) & 0x10) !== 0;
		$payload = chr($alpha ? self::Vp8xAlphaFlag : 0) . "\x00\x00\x00"
			. substr(pack('V', $width - 1), 0, 3)
			. substr(pack('V', $height - 1), 0, 3);
		$this->_riff->prependChunk(new (static::ChunkClass)(TRIFFChunkType::Vp8Extended, strlen($payload), 0, $payload));
	}

	/**
	 * Sets or clears a `VP8X` feature flag.
	 * @param int $flag The flag bit.
	 * @param bool $on Whether the feature is present.
	 */
	protected function setVp8xFlag(int $flag, bool $on): void
	{
		$vp8x = $this->_riff?->getChunk(TRIFFChunkType::Vp8Extended);
		if ($vp8x === null || strlen($vp8x->getData()) < 10) {
			return;
		}
		$data = $vp8x->getData();
		$flags = ord($data[0]);
		$data[0] = chr($on ? ($flags | $flag) : ($flags & ~$flag));
		$vp8x->setData($data);
	}

	/**
	 * Rebuilds the WebP from its RIFF container.
	 * @return string The composed WebP bytes.
	 */
	protected function compose(): string
	{
		return $this->_riff === null ? $this->getBytesDirect() : $this->_riff->toBinary();
	}

	/**
	 * Lazily reads a WebP from a seekable stream: the small metadata chunks are read, but
	 * each large pixel chunk (`VP8 `, `VP8L`, `ANMF`, `ALPH`) is kept as a deferred range
	 * into the still-open source, so a WebP far larger than memory opens for a metadata
	 * edit.  Pair it with {@see streamTo()}; the source must stay open and seekable until
	 * then.  The canvas size is read from the small header of the pixel chunk without
	 * loading it.
	 * @param mixed $stream The seekable {@see StreamInterface} or PHP stream resource.
	 * @throws TInvalidDataTypeException When the source is not a stream.
	 * @throws TIOException When the stream is not seekable or the RIFF form type is not WEBP.
	 * @return static The lazily parsed WebP.
	 */
	public static function fromStreamLazy(mixed $stream): static
	{
		return static::guardStream(static function () use ($stream): static {
			if (static::isStreamResource($stream)) {
				$stream = TStream::fromResource($stream, false);
			}
			if (!$stream instanceof StreamInterface) {
				throw new TInvalidDataTypeException('streamio_source_invalid', get_debug_type($stream));
			}
			$riff = static::RiffClass::fromStreamLazy($stream, [TRIFFChunkType::Vp8, TRIFFChunkType::Vp8Lossless, TRIFFChunkType::AnimationFrame, TRIFFChunkType::Alpha]);
			if ($riff->getFormType() !== 'WEBP') {
				throw new TIOException('webp_invalid', 'RIFF form type is not WEBP');
			}
			$image = Prado::createComponent(static::class);
			$image->_riff = $riff;
			if (($vp8x = $riff->getChunk(TRIFFChunkType::Vp8Extended)) !== null) {
				$image->readVp8x($vp8x->getData());   // VP8X is small and loaded
			} elseif (($vp8l = $riff->getChunk(TRIFFChunkType::Vp8Lossless)) !== null) {
				$image->readVp8l(self::readHead($vp8l, 10));
			} elseif (($vp8 = $riff->getChunk(TRIFFChunkType::Vp8)) !== null) {
				$image->readVp8(self::readHead($vp8, 10));
			}
			return $image;
		});
	}

	/**
	 * Reads the first bytes of a chunk's payload -- the header a picture opens with --
	 * from its source where the chunk was left there, without reading the rest of it.
	 * @param TImageChunk $chunk The chunk.
	 * @param int $length How many bytes are wanted.
	 * @return string The first bytes of the payload, fewer where it is shorter.
	 */
	private static function readHead(TImageChunk $chunk, int $length): string
	{
		$range = $chunk->getDeferredRange();
		return $range === null ? substr($chunk->getData(), 0, $length) : $range->slice(8, min($length, $chunk->getHeldSize()))->read();
	}

	/**
	 * Tells how many bytes of the file a lazy read left in its source.
	 * @return int The bytes of the chunks that were not read.
	 */
	protected function getDeferredSize(): int
	{
		return (int) $this->_riff?->getDeferredSize();
	}

	/**
	 * Writes the WebP to a target, copying each deferred pixel chunk straight from the
	 * source in bounded memory and rebuilding the metadata chunks (with their `VP8X`
	 * feature flags already in step from the setters), so a WebP opened with
	 * {@see fromStreamLazy()} is rewritten around a metadata edit without holding its pixels.
	 * @param mixed $target A writable {@see StreamInterface} or PHP stream resource.
	 * @throws TInvalidDataTypeException When the target is neither.
	 * @throws TIOException When the target stops accepting bytes.
	 * @return int The number of bytes written.
	 */
	public function streamTo(mixed $target): int
	{
		return static::guardStream(function () use ($target): int {
			return $this->_riff === null ? $this->writeTo($target) : $this->_riff->streamTo($target);
		});
	}

	/**
	 * Parses the RIFF/WEBP container and reads the dimensions from its bitstream chunk.
	 * @throws TIOException When the bytes are not a RIFF/WEBP container.
	 */
	protected function parse(): void
	{
		$riff = static::RiffClass::fromString($this->getBytesDirect());
		if ($riff->getFormType() !== 'WEBP') {
			throw new TIOException('webp_invalid', 'RIFF form type is not WEBP');
		}
		$this->_riff = $riff;
		if (($vp8x = $riff->getChunk(TRIFFChunkType::Vp8Extended)) !== null) {
			$this->readVp8x($vp8x->getData());
		} elseif (($vp8l = $riff->getChunk(TRIFFChunkType::Vp8Lossless)) !== null) {
			$this->readVp8l($vp8l->getData());
		} elseif (($vp8 = $riff->getChunk(TRIFFChunkType::Vp8)) !== null) {
			$this->readVp8($vp8->getData());
		}
	}

	/**
	 * Reads the canvas dimensions from a VP8X (extended) chunk.
	 * @param string $data The VP8X payload (flags, reserved, then two 24-bit sizes).
	 */
	private function readVp8x(string $data): void
	{
		if (strlen($data) >= 10) {
			$this->setWidthDirect(((ord($data[4]) | (ord($data[5]) << 8) | (ord($data[6]) << 16)) & 0xFFFFFF) + 1);
			$this->setHeightDirect(((ord($data[7]) | (ord($data[8]) << 8) | (ord($data[9]) << 16)) & 0xFFFFFF) + 1);
		}
	}

	/**
	 * Reads the dimensions from a VP8L (lossless) chunk.
	 * @param string $data The VP8L payload (0x2f signature, then packed 14-bit sizes).
	 */
	private function readVp8l(string $data): void
	{
		if (strlen($data) >= 5 && $data[0] === "\x2f") {
			$bits = ord($data[1]) | (ord($data[2]) << 8) | (ord($data[3]) << 16) | (ord($data[4]) << 24);
			$this->setWidthDirect(($bits & 0x3FFF) + 1);
			$this->setHeightDirect((($bits >> 14) & 0x3FFF) + 1);
		}
	}

	/**
	 * Reads the dimensions from a VP8 (lossy) key-frame chunk.
	 * @param string $data The VP8 payload (frame tag, 0x9d012a start code, then sizes).
	 */
	private function readVp8(string $data): void
	{
		if (strlen($data) >= 10 && substr($data, 3, 3) === "\x9d\x01\x2a") {
			$this->setWidthDirect((ord($data[6]) | (ord($data[7]) << 8)) & 0x3FFF);
			$this->setHeightDirect((ord($data[8]) | (ord($data[9]) << 8)) & 0x3FFF);
		}
	}

	/**
	 * Finds what a WebP holds that this class does not read
	 * ({@see classifyUnreadChunks()}).
	 * @return array<string, array{0: int, 1: string, 2: \Closure}> By name: the flag, what
	 *   it is and how much, and a function that removes it.
	 */
	protected function findUnreadData(): array
	{
		$chunks = $this->_riff?->getChunks() ?? [];
		$kinds = [];
		foreach ($this->classifyUnreadChunks() as $index => [$name, $category, $what]) {
			$kinds[$name] ??= [$category, $what, 0, 0];
			$kinds[$name][2]++;
			$kinds[$name][3] += $chunks[$index]->getHeldSize();
		}
		$found = [];
		// A frame of an animation is its place, its picture and nothing more: a chunk of
		// any other kind inside one is read by no decoder, whatever it is named.  A frame
		// left in its source by a lazy read is gone through there, a chunk header at a
		// time, so that the two readers say the same of a file.
		$inFrames = [0, 0];
		$frames = [];
		foreach ($chunks as $index => $chunk) {
			if ($chunk->getType() !== TRIFFChunkType::AnimationFrame) {
				continue;
			}
			$range = $chunk->getDeferredRange();
			[$count, $bytes] = $range === null ? static::sortFrame($chunk->getData()) : static::measureFrame($range->slice(8, $chunk->getHeldSize()));
			if ($count > 0) {
				$inFrames = [$inFrames[0] + $count, $inFrames[1] + $bytes];
				$frames[] = $index;
			}
		}
		if ($inFrames[0] > 0) {
			$found['chunks of unknown purpose in animation frames'] = [
				TPrivacyCategory::UnknownBlock,
				self::describeUnread($inFrames[0], 'chunk', $inFrames[1], 'not a chunk a frame is made of'),
				function () use ($frames): void {
					$all = $this->_riff->getChunks();
					$held = 0;
					foreach ($frames as $index) {
						// Only a frame that holds such a chunk is read, and no more of
						// them than may be held beside the picture.
						if ($all[$index]->getDeferredRange() !== null) {
							self::assertHeldSize($held += $all[$index]->getHeldSize());
						}
						$all[$index]->setData(static::sortFrame($all[$index]->getData())[2]);
					}
				},
			];
		}
		// A RIFF chunk after the picture's own is an appended file, like any other bytes there.
		$trailing = (int) $this->_riff?->getSegmentsLength() + (int) $this->_riff?->getTrailingLength();
		if ($trailing > 0) {
			$found['data after the end of the image'] = [
				TPrivacyCategory::TrailingData,
				sprintf('%d bytes where no decoder of the picture looks', $trailing),
				function (): void {
					$this->_riff->removeSegments();
					$this->_riff->removeTrailingData();
				},
			];
		}
		foreach ($kinds as $name => [$category, $what, $count, $bytes]) {
			$found[$name] = [$category, self::describeUnread($count, 'chunk', $bytes, $what), function () use ($name): void {
				$unread = array_filter($this->classifyUnreadChunks(), static fn (array $kind): bool => $kind[0] === $name);
				$this->_riff->setChunks(array_values(array_diff_key($this->_riff->getChunks(), $unread)));
				foreach (self::MetaChunkFlags as $id => $flag) {
					if ($this->_riff->getChunk($id) === null) {
						$this->setVp8xFlag($flag, false);   // the header no longer promises a chunk that is gone
					}
				}
			}];
		}
		return $found;
	}

	/**
	 * Goes through what an animation frame holds after its sixteen bytes of place, size
	 * and timing: the picture -- `ALPH`, `VP8 ` or `VP8L` -- and whatever else was put
	 * there.  Nothing is kept of the walk but the count, so a frame of any number of
	 * chunks costs no more than its length.  A frame opened lazily is not held, and is not
	 * gone through.
	 * @param string $data The frame chunk's payload.
	 * @return array{0: int, 1: int, 2: string} The chunks that are no part of the picture,
	 *   bytes that are no chunk counted as one; their length; and the frame without them.
	 */
	protected static function sortFrame(string $data): array
	{
		$length = strlen($data);
		$kept = substr($data, 0, self::FrameHeaderLength);
		$count = 0;
		$at = self::FrameHeaderLength;
		while ($at + 8 <= $length) {
			$size = unpack('V', substr($data, $at + 4, 4))[1];
			$whole = min($length - $at, 8 + $size + ($size & 1));
			if (in_array(substr($data, $at, 4), self::FramePictureChunks, true)) {
				$kept .= substr($data, $at, $whole);
			} else {
				$count++;
			}
			$at += $whole;
		}
		if ($at < $length && trim(substr($data, $at), "\0") !== '') {
			$count++;   // what is left is no chunk, and is not padding either
		} else {
			$kept .= substr($data, $at);
		}
		return [$count, $length - strlen($kept), $kept];
	}

	/**
	 * Counts what {@see sortFrame()} would take out of a frame that was left in its source,
	 * reading no more of it than the eight bytes each of its chunks opens with -- a window
	 * of the frame at a time, so a frame of very many small chunks is not a read apiece.
	 * @param TSourceRange $frame The frame chunk's payload, in its source.
	 * @return array{0: int, 1: int} The chunks that are no part of the picture, bytes that
	 *   are no chunk counted as one; and their length.
	 */
	protected static function measureFrame(TSourceRange $frame): array
	{
		$length = $frame->getLength();
		$count = 0;
		$bytes = 0;
		$at = self::FrameHeaderLength;
		$window = '';
		$from = 0;
		while ($at + 8 <= $length) {
			if ($at + 8 > $from + strlen($window)) {
				$window = $frame->slice($from = $at, 65536)->read();
			}
			$size = unpack('V', substr($window, $at - $from + 4, 4))[1];
			$whole = min($length - $at, 8 + $size + ($size & 1));
			if (!in_array(substr($window, $at - $from, 4), self::FramePictureChunks, true)) {
				$count++;
				$bytes += $whole;
			}
			$at += $whole;
		}
		if ($at < $length && trim($frame->slice($at, $length - $at)->read(), "\0") !== '') {
			$count++;   // what is left is no chunk, and is not padding either
			$bytes += $length - $at;
		}
		return [$count, $bytes];
	}

	/**
	 * Lists the copies of the Exif block and the XMP packet after the first of each, as
	 * many as a scrub reads ({@see TImageFile::MaxFurtherCopies}): a copy past those is an
	 * unread carrier whatever it holds, and listing it would cost what reading it is
	 * spared.
	 * @return array<int, array{0: string, 1: string, 2: \Closure}> The copies by the place
	 *   of each, as {@see TImageFile::findFurtherCopies()} gives them.
	 */
	protected function findFurtherCopies(): array
	{
		$copies = [];
		$seen = [];
		foreach ($this->_riff?->getChunks() ?? [] as $index => $chunk) {
			$type = $chunk->getType();
			if ($type !== TRIFFChunkType::Exif && $type !== TRIFFChunkType::Xmp) {
				continue;
			}
			if (isset($seen[$type])) {
				$copies[$index] = [$type === TRIFFChunkType::Exif ? 'Exif' : 'XMP', $chunk->getData(), fn (string $bytes) => $chunk->setData($bytes)];
				if (count($copies) >= static::MaxFurtherCopies) {
					break;
				}
			}
			$seen[$type] = true;
		}
		return $copies;
	}

	/**
	 * Says which chunks a scrub should know of.  An `EXIF` or `XMP ` chunk after the
	 * first, and an `EXIF` chunk that does not parse, are unread carriers, and so is a
	 * second color profile.  A chunk of the picture is the picture's in its own place only:
	 * the extended header where a file opens with it; one `ANIM` chunk and the frames in a
	 * file whose header says it is an animation; in any other, the first `VP8 ` or `VP8L`
	 * chunk, and one `ALPH` chunk before it under an extended header.  A decoder reads no
	 * other -- a second header, a frame in a still, a picture after the picture -- so
	 * whatever such a chunk holds is not the picture, and it is a block of unknown purpose
	 * like a chunk of any other name.
	 * @return array<int, array{0: string, 1: int, 2: string}> By the chunk's place in the
	 *   file: the name of its kind, the {@see TPrivacyCategory::Unread} flag, and what it is.
	 */
	protected function classifyUnreadChunks(): array
	{
		$unread = [];
		$seen = [];
		// The second copies that are read are cleaned by category, and are not unread.
		$further = $this->findReadCopies();
		$chunks = $this->_riff?->getChunks() ?? [];
		$extended = isset($chunks[0]) && $chunks[0]->getType() === TRIFFChunkType::Vp8Extended;
		$animated = $extended && (ord($chunks[0]->getData()[0] ?? "\0") & self::Vp8xAnimationFlag) !== 0;
		$picture = false;
		foreach ($chunks as $index => $chunk) {
			$type = $chunk->getType();
			$again = isset($seen[$type]);
			$seen[$type] = true;
			if ($type === TRIFFChunkType::Exif || $type === TRIFFChunkType::Xmp) {
				$second = $again && !isset($further[$index]);
				if ($second || ($type === TRIFFChunkType::Exif && $chunk->getSize() > 0 && $this->getEXIF() === null)) {
					$unread[$index] = ['metadata chunks not read', TPrivacyCategory::UnreadCarrier, 'a second copy, or one that did not parse'];
				}
				continue;
			}
			if (!in_array($type, self::KnownChunks, true)) {
				$unread[$index] = ['chunks of unknown purpose', TPrivacyCategory::UnknownBlock, 'not a chunk this library knows'];
				continue;
			}
			if ($type === TRIFFChunkType::ICCProfile) {
				if ($again) {
					$unread[$index] = ['metadata chunks not read', TPrivacyCategory::UnreadCarrier, 'a second copy, or one that did not parse'];
				}
				continue;
			}
			$isPicture = $type === TRIFFChunkType::Vp8 || $type === TRIFFChunkType::Vp8Lossless;
			$inPlace = match ($type) {
				TRIFFChunkType::Vp8Extended => $index === 0,
				TRIFFChunkType::Animation => $animated && !$again,
				TRIFFChunkType::AnimationFrame => $animated,
				TRIFFChunkType::Alpha => $extended && !$animated && !$again && !$picture,
				default => !$animated && !$picture,
			};
			$picture = $picture || $isPicture;
			if (!$inPlace) {
				$unread[$index] = [self::StrayChunks, TPrivacyCategory::UnknownBlock, 'a second one, or one in a file of another kind'];
			}
		}
		return $unread;
	}
}
