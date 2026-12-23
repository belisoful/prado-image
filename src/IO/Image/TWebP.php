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
use Prado\IO\Image\ICC\TICCProfile;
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

	/** The chunks an animation frame's picture is made of: one plane of alpha before a lossy picture, or a lossless one. */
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

	/**
	 * @var array<string, int> The chunks that are fields and nothing else, and how long the
	 *   fields of each are: the flags and the canvas, and the background and the number of
	 *   loops.  What such a chunk holds past them no reader looks at, and libwebp's
	 *   decoder refuses a file whose extended header is of another length.
	 */
	public const HeaderLengths = [TRIFFChunkType::Vp8Extended => 10, TRIFFChunkType::Animation => 6];

	/** The name a scrub's report gives what a chunk of {@see HeaderLengths} holds past its fields. */
	public const HeaderExcess = 'bytes after the fields of a header chunk';

	/** The name a scrub's report gives the chunks of a picture that lie where no decoder reads them. */
	public const StrayChunks = 'chunks of the picture where no decoder reads them';

	/** The name a scrub's report gives what the chunk of an alpha plane holds after the plane. */
	public const AlphaExcess = 'bytes after the alpha plane';

	/** The name a report gives what an `ICCP` chunk holds past the length its profile states. */
	public const ProfileExcess = 'bytes after the color profile';

	/** The two bits of the byte an `ALPH` chunk opens with that say how the plane is compressed: zero when it is not. */
	public const AlphaCompressionMask = 0x03;

	/** @var array<string, int> The metadata chunk ids and the `VP8X` flag each one sets. */
	public const MetaChunkFlags = [
		TRIFFChunkType::ICCProfile => self::Vp8xICCFlag,
		TRIFFChunkType::Exif => self::Vp8xExifFlag,
		TRIFFChunkType::Xmp => self::Vp8xXmpFlag,
	];

	/** @var ?TRIFF The parsed RIFF container backing the WebP. */
	private ?TRIFF $_riff = null;

	/**
	 * Copies the RIFF container with the file ({@see TRIFF::__clone()}).
	 */
	public function __clone()
	{
		parent::__clone();
		$this->_riff = $this->_riff === null ? null : clone $this->_riff;
	}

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
		$exif = $exif?->toBlock();
		if ($exif !== null) {
			$exif->setSignature('');   // the chunk holds no segment signature
		}
		$this->setMetaChunk(TRIFFChunkType::Exif, self::Vp8xExifFlag, $exif?->toBinary());
	}

	/**
	 * Returns a block as an `EXIF` chunk holds it: without the signature of a JPEG segment,
	 * which some writers put before the TIFF structure and which is read past and never
	 * written.  Whatever writes the chunk goes through here or gives the block no signature.
	 * @param string $bytes The block, with or without the signature.
	 * @return string The TIFF structure alone.
	 */
	private static function bareExif(string $bytes): string
	{
		return str_starts_with($bytes, static::ExifClass::ExifSignature) ? substr($bytes, strlen(static::ExifClass::ExifSignature)) : $bytes;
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
	 * Decodes the WebP bitstream into a graphics-library image: the picture the file would
	 * be written with, whatever its chunks have been changed to since it was read, and of
	 * a file opened lazily the one in its source, where that may be read whole.
	 * @param ?string $mode The {@see TImageGraphicsMode} to decode in; null for the default.
	 * @throws TIOException When the file was opened lazily and its picture is more than may
	 *   be read whole.
	 * @return false|\GdImage|\Imagick The image, or false when the build cannot read WebP.
	 */
	public function getImage(?string $mode = null): false|\GdImage|\Imagick
	{
		return static::GraphicsClass::decode($this->toBinary(), $mode);
	}

	/**
	 * Re-encodes the WebP from a graphics-library image, carrying the existing ICC
	 * profile and EXIF/XMP metadata onto the new bitstream so an edit does not strip it.
	 * An `EXIF` chunk is carried without the signature of a JPEG segment, and one that
	 * holds nothing besides is not carried.
	 * @param \GdImage|\Imagick $image The source image.
	 * @param int $quality The WebP quality, from 0 to 100; one outside that is taken as
	 *   the nearer of the two. Default 80.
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
			if ($data === null) {
				continue;
			}
			$bare = $id === TRIFFChunkType::Exif ? self::bareExif($data) : $data;
			if ($bare !== '' || $data === '') {
				$carried[$id] = $bare;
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
	 * @param int $quality The WebP quality, from 0 to 100; one outside that is taken as
	 *   the nearer of the two. Default 80.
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
		// The canvas is the picture's as it stands now, whatever was read: its chunk may
		// have been replaced since.
		$this->readDimensions();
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
			$image->readDimensions();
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
		$this->readDimensions();
	}

	/**
	 * Reads the dimensions from the chunk that states them: the extended header, or else
	 * the first bytes of the picture, wherever they lie.
	 */
	private function readDimensions(): void
	{
		if (($vp8x = $this->_riff->getChunk(TRIFFChunkType::Vp8Extended)) !== null) {
			$this->readVp8x(self::readHead($vp8x, 10));
		} elseif (($vp8l = $this->_riff->getChunk(TRIFFChunkType::Vp8Lossless)) !== null) {
			$this->readVp8l(self::readHead($vp8l, 10));
		} elseif (($vp8 = $this->_riff->getChunk(TRIFFChunkType::Vp8)) !== null) {
			$this->readVp8(self::readHead($vp8, 10));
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
		$unread = $this->classifyUnreadChunks();
		foreach ($unread as $index => [$name, $category, $what]) {
			$kinds[$name] ??= [$category, $what, 0, 0, []];
			$kinds[$name][2]++;
			$kinds[$name][3] += $chunks[$index]->getHeldSize();
			$kinds[$name][4][] = $chunks[$index];
		}
		$found = [];
		// A frame of an animation is its place, its one picture and nothing more: a chunk of
		// any other kind inside one is read by no decoder, whatever it is named, and nor is
		// a second picture or a plane that is not the picture's.  A frame
		// left in its source by a lazy read is gone through there, a chunk header at a
		// time, so that the two readers say the same of a file.
		$inFrames = [0, 0];
		$planes = [0, 0];
		$frames = [];
		foreach ($chunks as $chunk) {
			if ($chunk->getType() !== TRIFFChunkType::AnimationFrame) {
				continue;
			}
			$range = $chunk->getDeferredRange();
			[$count, $bytes, $cut, $past] = $range === null ? static::sortFrame($chunk->getData()) : static::measureFrame($range->slice(8, $chunk->getHeldSize()));
			$inFrames = [$inFrames[0] + $count, $inFrames[1] + $bytes];
			$planes = [$planes[0] + $cut, $planes[1] + $past];
			if ($count + $cut > 0) {
				$frames[] = $chunk;
			}
		}
		// The frames that were found, and not the chunks that stand where they stood when
		// the function is called: by then a chunk ahead of them may be gone, and the frame
		// a scrub had just reported was left as it was for the next one to find.
		$sort = static function () use ($frames): void {
			$held = 0;
			foreach ($frames as $frame) {
				// Only a frame that holds what is taken out is read, and no more of them
				// than may be held beside the picture.
				if ($frame->getDeferredRange() !== null) {
					self::assertHeldSize($held += $frame->getHeldSize());
				}
				$frame->setData(static::sortFrame($frame->getData())[4]);
			}
		};
		if ($inFrames[0] > 0) {
			$found['chunks of unknown purpose in animation frames'] = [
				TPrivacyCategory::UnknownBlock,
				self::describeUnread($inFrames[0], 'chunk', $inFrames[1], 'not a chunk a frame is made of'),
				$sort,
			];
		}
		// An alpha plane that is not compressed is a byte for each pixel, and what its chunk
		// holds after them no decoder reads: the plane of a still, and of each frame.
		$alpha = $this->findAlphaExcess($unread);
		if ($alpha !== null) {
			$planes = [$planes[0] + 1, $planes[1] + $alpha[0]->getHeldSize() - $alpha[1]];
		}
		if ($planes[0] > 0) {
			$found[self::AlphaExcess] = [
				TPrivacyCategory::UnknownBlock,
				self::describeUnread($planes[0], 'chunk', $planes[1], 'in an `ALPH` chunk that is not compressed, past the one byte it has for each pixel'),
				static function () use ($alpha, $sort): void {
					$sort();
					if ($alpha !== null) {
						[$chunk, $plane] = $alpha;
						if ($chunk->getDeferredRange() !== null) {
							self::assertHeldSize($chunk->getHeldSize());   // read to be cut, and no more of it than may be held
						}
						$chunk->setData(substr($chunk->getData(), 0, $plane));
					}
				},
			];
		}
		// The extended header and the header of an animation are fields of a known length.
		$headers = $this->findLongHeaders($unread);
		if ($headers !== []) {
			$found[self::HeaderExcess] = [
				TPrivacyCategory::UnknownBlock,
				self::describeUnread(count($headers), 'chunk', array_sum(array_map(static fn (TImageChunk $chunk): int => $chunk->getHeldSize() - self::HeaderLengths[$chunk->getType()], $headers)), 'past the flags and the canvas, or the background and the loops'),
				static function () use ($headers): void {
					foreach ($headers as $chunk) {
						$chunk->setData(substr($chunk->getData(), 0, self::HeaderLengths[$chunk->getType()]));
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
		foreach ($kinds as $name => [$category, $what, $count, $bytes, $these]) {
			// The chunks that were found, and not the ones that would be told apart when the
			// function is called: by then a chunk ahead of one of them may be gone, a second
			// copy the first of its kind or a header the first chunk of the file, and a
			// scrub of everything would have kept what it had just reported.
			$found[$name] = [$category, self::describeUnread($count, 'chunk', $bytes, $what), fn () => $this->dropChunks($these)];
		}
		return $found + static::RiffClass::findUnreadPads([$chunks]);
	}

	/**
	 * Finds an XMP packet that does not read as one ({@see TImageFile::findUnreadPacket()}).
	 * What is removed is the chunk it was read from and no other: a second `XMP ` chunk is
	 * a copy, cleaned by category where it reads and removed under its own name where it
	 * does not ({@see classifyUnreadChunks()}), so that no chunk is one scrub's to remove
	 * twice, nor a chunk that reads lost for the one before it.
	 * @return array<string, array{0: int, 1: string, 2: \Closure}> The packet, in the form
	 *   {@see findUnreadData()} gives; empty when there is none or it reads.
	 */
	protected function findUnreadPacket(): array
	{
		$found = parent::findUnreadPacket();
		foreach (array_keys($found) as $name) {
			$chunk = $this->_riff->getChunk(TRIFFChunkType::Xmp);
			$found[$name][2] = fn () => $this->dropChunks([$chunk]);
		}
		return $found;
	}

	/**
	 * Finds a color profile that does not read as one, or that reads and holds more than
	 * a profile is ({@see TImageFile::findUnreadProfile()}).  What is removed, or written
	 * without what it held beside a profile, is the `ICCP` chunk it was read from: one
	 * after it is an unread carrier under its own name, which a scrub that is asked for
	 * this one removes as well.  A profile that stays is written into that chunk, which is
	 * then still the chunk it is to whatever else a scrub found in it.
	 *
	 * The chunk of a profile that reads is held to where the profile ends as well
	 * ({@see TImageFile::profileLength()}, {@see ProfileExcess}): what follows is no part
	 * of it, and no reader of the profile looks there.
	 * @return array<string, array{0: int, 1: string, 2: \Closure}> The profile, in the form
	 *   {@see findUnreadData()} gives; empty when there is none, or it reads and holds
	 *   nothing but a profile.
	 */
	protected function findUnreadProfile(): array
	{
		$profile = $this->getICCProfile();
		if ($profile === null) {
			return [];
		}
		$chunk = $this->_riff->getChunk(TRIFFChunkType::ICCProfile);
		$parsed = static::IccClass::parse($profile);
		$found = parent::findUnreadProfile();
		foreach (array_keys($found) as $name) {
			$found[$name][2] = function () use ($chunk, $parsed): void {
				$parsed?->removeUnknownData();
				$this->writeProfileChunk($chunk, $parsed);
			};
		}
		$excess = $parsed === null ? 0 : strlen($profile) - self::profileLength($profile);
		if ($excess > 0) {
			// Cut where the profile the chunk then holds ends: it may have been written
			// afresh by the time the function is called, and ends where it then states.
			$found[self::ProfileExcess] = [
				TPrivacyCategory::UnknownBlock,
				self::describeUnread(1, 'chunk', $excess, 'past the length the profile states'),
				static fn () => $chunk->setData(substr($chunk->getData(), 0, self::profileLength($chunk->getData()))),
			];
		}
		return $found;
	}

	/**
	 * Writes a color profile a scrub has cleaned into the `ICCP` chunk it was read from
	 * ({@see writeProfileChunk()}).
	 * @param TICCProfile $profile The profile, as cleaned.
	 */
	protected function writeCleanedProfile(TICCProfile $profile): void
	{
		$this->writeProfileChunk($this->_riff->getChunk(TRIFFChunkType::ICCProfile), $profile);
	}

	/**
	 * Writes a color profile into an `ICCP` chunk, which stays the chunk it is to whatever
	 * else a scrub found in it.  Bytes that are no profile, or a profile left with no tag,
	 * describe no color, and go with their chunk.
	 * @param TImageChunk $chunk The chunk.
	 * @param ?TICCProfile $profile The profile, or null where the chunk holds none.
	 */
	private function writeProfileChunk(TImageChunk $chunk, ?TICCProfile $profile): void
	{
		if ($profile === null || $profile->getTagSignatures() === []) {
			$this->dropChunks([$chunk]);
			return;
		}
		$chunk->setData($profile->toBinary());
	}

	/**
	 * Removes chunks, each known by what it is and not by where it stood when it was
	 * found, and takes out of the extended header the promise of a kind of chunk the file
	 * then holds none of.
	 * @param TImageChunk[] $chunks The chunks to remove.
	 */
	private function dropChunks(array $chunks): void
	{
		$gone = [];
		foreach ($chunks as $chunk) {
			$gone[spl_object_id($chunk)] = true;
		}
		$this->_riff->setChunks(array_filter($this->_riff->getChunks(), static fn (TImageChunk $chunk): bool => !isset($gone[spl_object_id($chunk)])));
		foreach (self::MetaChunkFlags as $id => $flag) {
			if ($this->_riff->getChunk($id) === null) {
				$this->setVp8xFlag($flag, false);
			}
		}
	}

	/**
	 * Tells how long the chunk of an alpha plane is defined to be, where that can be told.
	 * An `ALPH` chunk opens with one byte that says how the plane is stored.  Stored as it is,
	 * the plane is a byte for each pixel of the lossy picture it belongs to, whose size that
	 * picture's own header states, and whatever follows is read by no decoder.  A plane
	 * that is compressed is one stream with no stated length, as the pictures themselves
	 * are: where such a stream ends is found only by decoding it, and nothing is said of
	 * what may follow it in its chunk.
	 * @param string $first The first byte of the plane's chunk, or '' where it holds none.
	 * @param string $head The first ten bytes of the `VP8 ` chunk the plane belongs to.
	 * @return ?int The length, or null where the plane is compressed or the picture does
	 *   not open as a key frame, which alone states a size.
	 */
	protected static function planeLength(string $first, string $head): ?int
	{
		if ($first === '' || (ord($first) & self::AlphaCompressionMask) !== 0 || strlen($head) < 10 || substr($head, 3, 3) !== "\x9d\x01\x2a") {
			return null;
		}
		return 1 + ((ord($head[6]) | (ord($head[7]) << 8)) & 0x3FFF) * ((ord($head[8]) | (ord($head[9]) << 8)) & 0x3FFF);
	}

	/**
	 * Finds the alpha plane of a still picture whose chunk holds more than the plane
	 * ({@see planeLength()}).
	 * @param array<int, mixed> $unread The chunks that are no part of the picture, by their
	 *   place in the file ({@see classifyUnreadChunks()}).
	 * @return ?array{0: TImageChunk, 1: int} The chunk and the length of what it is defined
	 *   to hold, or null when the file has no such plane or its chunk holds no more.
	 */
	protected function findAlphaExcess(array $unread): ?array
	{
		$chunks = $this->_riff?->getChunks() ?? [];
		$alpha = null;
		foreach ($chunks as $index => $chunk) {
			if (isset($unread[$index])) {
				continue;
			}
			if ($chunk->getType() === TRIFFChunkType::Alpha) {
				$alpha = $chunk;
			} elseif ($chunk->getType() === TRIFFChunkType::Vp8 && $alpha !== null) {
				$plane = static::planeLength(self::readHead($alpha, 1), self::readHead($chunk, 10));
				return $plane !== null && $alpha->getHeldSize() > $plane ? [$alpha, $plane] : null;
			}
		}
		return null;
	}

	/**
	 * Finds the chunks of {@see HeaderLengths} that hold more than their fields, each in the
	 * place a decoder reads it.  One that is out of its place goes whole; one that is
	 * shorter holds nothing but fields, and is left as it is.
	 * @param array<int, mixed> $unread The chunks that are out of their place, by their
	 *   place in the file ({@see classifyUnreadChunks()}).
	 * @return array<int, TImageChunk> The chunks.
	 */
	protected function findLongHeaders(array $unread): array
	{
		$long = [];
		foreach ($this->_riff?->getChunks() ?? [] as $index => $chunk) {
			$length = self::HeaderLengths[$chunk->getType()] ?? null;
			if ($length !== null && $chunk->getHeldSize() > $length && !isset($unread[$index])) {
				$long[] = $chunk;
			}
		}
		return $long;
	}

	/**
	 * Goes through what an animation frame holds after its sixteen bytes of place, size
	 * and timing, and returns it with the picture alone ({@see walkFrame()}).  What stays
	 * is a few runs of the frame and is joined once: built again for each plane that was
	 * cut, a frame of four hundred thousand small chunks took half a minute.
	 * @param string $data The frame chunk's payload.
	 * @return array{0: int, 1: int, 2: int, 3: int, 4: string} What {@see measureFrame()}
	 *   says of the frame, and the frame without any of it.
	 */
	protected static function sortFrame(string $data): array
	{
		[$count, $bytes, $planes, $past, $runs] = static::walkFrame($data);
		$kept = [];
		foreach ($runs as $run) {
			$kept[] = is_string($run) ? $run : substr($data, $run[0], $run[1]);
		}
		return [$count, $bytes, $planes, $past, implode('', $kept)];
	}

	/**
	 * Counts what {@see sortFrame()} would take out of a frame that was left in its source.
	 * @param TSourceRange $frame The frame chunk's payload, in its source.
	 * @return array{0: int, 1: int, 2: int, 3: int} The chunks that are no part of the
	 *   picture, bytes that are no chunk counted as one; their length; the alpha planes
	 *   whose chunks hold more than the plane; and the length of what they hold past it.
	 */
	protected static function measureFrame(TSourceRange $frame): array
	{
		[$count, $bytes, $planes, $past] = static::walkFrame($frame);
		return [$count, $bytes, $planes, $past];
	}

	/**
	 * Walks the chunks of an animation frame.  A frame is one picture, as a still is: the
	 * first `VP8 ` or `VP8L` chunk, and before a `VP8 ` one the first `ALPH` chunk, its
	 * plane of alpha.  A decoder reads no other: not a second picture, nor a plane after
	 * the picture, beside a lossless one, which holds its own, or with no picture to
	 * belong to, nor a chunk of any other kind.
	 *
	 * Nothing is kept of the walk but the count and the places of those two, so a frame of
	 * any number of chunks costs no more than its length.  Of a frame left in its source no
	 * more is read than the eight bytes each of its chunks opens with -- a window of the
	 * frame at a time, so a frame of very many small chunks is not a read apiece -- and the
	 * first bytes of the two chunks, by which the length of the plane is told.
	 *
	 * The plane is held to its length like a still's ({@see planeLength()}): what the chunk
	 * of one that is not compressed holds after its pixels is cut, the size being that of
	 * the picture it is followed by.
	 * @param string|TSourceRange $frame The frame chunk's payload, or where it lies in its source.
	 * @return array{0: int, 1: int, 2: int, 3: int, 4: array<int, array{0: int, 1: int}|string>}
	 *   What {@see measureFrame()} says of the frame; and what stays of it in order, each a
	 *   place in the frame and a length, or bytes.
	 */
	protected static function walkFrame(TSourceRange|string $frame): array
	{
		$length = is_string($frame) ? strlen($frame) : $frame->getLength();
		$window = is_string($frame) ? $frame : '';
		$from = 0;
		$count = 0;
		$bytes = 0;
		$alpha = null;   // the first plane, and the picture: where each lies, how long it is with its header, and what it holds
		$picture = null;
		$isLossy = false;
		$at = self::FrameHeaderLength;
		while ($at + 8 <= $length) {
			if ($at + 8 > $from + strlen($window)) {
				$window = self::readFrame($frame, $from = $at, 65536);
			}
			$size = unpack('V', substr($window, $at - $from + 4, 4))[1];
			$whole = min($length - $at, 8 + $size + ($size & 1));
			$type = substr($window, $at - $from, 4);
			$run = [$at, $whole, min($size, $whole - 8)];
			$at += $whole;
			if ($picture === null && $alpha === null && $type === TRIFFChunkType::Alpha) {
				$alpha = $run;
			} elseif ($picture === null && $type !== TRIFFChunkType::Alpha && in_array($type, self::FramePictureChunks, true)) {
				$picture = $run;
				$isLossy = $type === TRIFFChunkType::Vp8;
			} else {
				$count++;
				$bytes += $whole;
			}
		}
		$runs = [[0, self::FrameHeaderLength]];
		$past = 0;
		if ($alpha !== null && !$isLossy) {
			$count++;
			$bytes += $alpha[1];
		} elseif ($alpha !== null) {
			$plane = static::planeLength(self::readFrame($frame, $alpha[0] + 8, min(1, $alpha[2])), self::readFrame($frame, $picture[0] + 8, min(10, $picture[2])));
			$past = $plane === null ? 0 : max(0, $alpha[2] - $plane);
			if ($past > 0) {
				array_push($runs, TRIFFChunkType::Alpha . pack('V', $plane), [$alpha[0] + 8, $plane], str_repeat("\0", $plane & 1));
			} else {
				$runs[] = [$alpha[0], $alpha[1]];
			}
		}
		if ($picture !== null) {
			$runs[] = [$picture[0], $picture[1]];
		}
		if ($at < $length) {
			if (trim(self::readFrame($frame, $at, $length - $at), "\0") !== '') {
				$count++;   // what is left is no chunk, and is not padding either
				$bytes += $length - $at;
			} else {
				$runs[] = [$at, $length - $at];
			}
		}
		return [$count, $bytes, $past > 0 ? 1 : 0, $past, $runs];
	}

	/**
	 * Reads a run of an animation frame, held or left in its source.
	 * @param string|TSourceRange $frame The frame chunk's payload, or where it lies in its source.
	 * @param int $at Where in the frame the run begins.
	 * @param int $length How long it is.
	 * @return string The bytes, fewer where the frame ends before.
	 */
	private static function readFrame(TSourceRange|string $frame, int $at, int $length): string
	{
		return is_string($frame) ? substr($frame, $at, $length) : $frame->slice($at, $length)->read();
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
				// A copy that was read with the signature of a segment is written without it; no packet opens with one.
				$copies[$index] = [$type === TRIFFChunkType::Exif ? 'Exif' : 'XMP', $chunk->getData(), static fn (string $bytes) => $chunk->setData(self::bareExif($bytes))];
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
	 * chunk, and one `ALPH` chunk before a `VP8 ` one under an extended header.  A decoder
	 * reads no other -- a second header, a frame in a still, a picture after the picture,
	 * an alpha plane beside a lossless picture, which holds its own -- so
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
		// An alpha plane is the plane of a lossy picture: a lossless one holds its own, and
		// a decoder given both reads the picture's.
		$lossy = false;
		foreach ($chunks as $chunk) {
			if ($chunk->getType() === TRIFFChunkType::Vp8 || $chunk->getType() === TRIFFChunkType::Vp8Lossless) {
				$lossy = $chunk->getType() === TRIFFChunkType::Vp8;
				break;
			}
		}
		foreach ($chunks as $index => $chunk) {
			$type = $chunk->getType();
			$again = isset($seen[$type]);
			$seen[$type] = true;
			if ($type === TRIFFChunkType::Exif || $type === TRIFFChunkType::Xmp) {
				$second = $again && !isset($further[$index]);
				// The first `EXIF` chunk is the one that is read: a second one answers for
				// itself, and is no unread carrier for the first not reading.
				if ($second || (!$again && $type === TRIFFChunkType::Exif && $chunk->getSize() > 0 && $this->getEXIF() === null)) {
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
				TRIFFChunkType::Alpha => $extended && !$animated && !$again && !$picture && $lossy,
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
