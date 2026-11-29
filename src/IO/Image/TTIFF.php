<?php

/**
 * TTIFF class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/pradosoft/prado
 * @license https://github.com/pradosoft/prado/blob/master/LICENSE
 */

namespace Prado\IO\Image;

use Prado\Exceptions\TIOException;
use Prado\IO\Compression\TCCITTFaxCompressor;
use Prado\IO\Compression\THorizontalPredictor;
use Prado\IO\Compression\TLZWCompressor;
use Prado\IO\Compression\TPackBitsCompressor;
use Prado\IO\Image\Meta\TEXIF;
use Prado\IO\Image\TIFF\TTIFFDataType;
use Prado\IO\Image\TIFF\TTIFFDocument;
use Prado\IO\Image\TIFF\TTIFFIfd;
use Prado\IO\Image\TIFF\TTIFFRaster;
use Prado\IO\Image\TIFF\TTIFFTag;
use Prado\IO\Stream\TFreeSpaceStream;
use Prado\IO\Stream\TReservedSpaceMode;
use Prado\IO\Stream\TReservedSpaceStream;
use Prado\IO\TStream;
use Prado\Prado;
use Psr\Http\Message\StreamInterface;

/**
 * TTIFF class.
 *
 * Reads a TIFF image file: the pixel dimensions from IFD0's ImageWidth/ImageLength,
 * the full EXIF-family metadata through {@see getEXIF()} (every IFD, the GPS and
 * makernote data, the embedded XMP and Photoshop IRB), the {@see getIPTC() IPTC}
 * record set from tag 33723 (falling back to the IRB's 0x0404 resource), and the
 * {@see getICCProfile() ICC profile} from tag 34675.
 *
 * The container is **read-write**: the strip/tile pixel data every IFD references is
 * captured on parse and re-emitted with recomputed offsets on {@see toBinary()}/
 * {@see save()}, so metadata edits through {@see getEXIF()}, {@see setIPTC()}, and
 * {@see setICCProfile()} rewrite the file with the image data intact.
 *
 * A write lays the file out afresh, this library's way: another writer's order of
 * directories and values, its gaps and its padding are not kept, so a file that was only
 * read is written as a different arrangement of the same content.  {@see setWriteAsRead()}
 * asks for the other thing: a file nothing was changed in is then written as the bytes it
 * was read from.  That is found out by reading those bytes a second time and comparing
 * what the two lay out to, which holds the file once more while it is written (measured
 * on a 20 MB file: 4.1 times its length at the peak of a write, where 3.1 is the usual),
 * and is why it is asked for and not the rule.  {@see getIsAsRead()} tells which a write
 * would be.  A file opened with {@see fromStreamLazy()} is not held and so has no bytes to
 * be written as.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 */
class TTIFF extends TImageFile
{
	/**
	 * @var class-string<TCCITTFaxCompressor> The class created for CCITT fax codecs.
	 *   A subclass names its own here to have that created instead.
	 */
	public const FaxCompressorClass = TCCITTFaxCompressor::class;

	/**
	 * @var class-string<TTIFFIfd> The class created for TIFF directories.
	 *   A subclass names its own here to have that created instead.
	 */
	public const IfdClass = TTIFFIfd::class;

	/**
	 * @var class-string<TTIFFRaster> The decoder this class reads its raster with.
	 *   A subclass names its own here to have that used instead.
	 */
	public const RasterClass = TTIFFRaster::class;

	/**
	 * @var class-string<TTIFFTag> The class created for TIFF fields.
	 *   A subclass names its own here to have that created instead.
	 */
	public const TagClass = TTIFFTag::class;

	/** The IFD0 ImageWidth tag. */
	public const WidthTag = 256;

	/** The IFD0 ImageLength tag. */
	public const HeightTag = 257;

	/** The IFD0 ICC profile (InterColorProfile) tag. */
	public const ICCTag = 34675;

	/** No compression (TIFF Compression 1). */
	public const CompressionNone = 1;

	/** CCITT Modified Huffman RLE (TIFF Compression 2). */
	public const CompressionCcittRle = 2;

	/** CCITT Group 3 / T.4 (TIFF Compression 3). */
	public const CompressionGroup3 = 3;

	/** CCITT Group 4 / T.6 (TIFF Compression 4). */
	public const CompressionGroup4 = 4;

	/** LZW (TIFF Compression 5). */
	public const CompressionLzw = 5;

	/** PackBits (TIFF Compression 32773). */
	public const CompressionPackBits = 32773;

	/**
	 * The IFD0 tags a TIFF keeps when its EXIF is replaced: the raster and its layout
	 * (dimensions, sampling, compression, photometrics, strips, tiles, colour tables,
	 * YCbCr and JPEG fields, sub-images) and the carriers written through their own
	 * setters — XMP (700), IPTC (33723), the Photoshop IRB (34377), and the ICC profile
	 * (34675).  Every other IFD0 tag is the TIFF's EXIF metadata.
	 */
	public const ImageTags = [
		254, 255, 256, 257, 258, 259, 262, 263, 264, 265, 266, 273, 277, 278, 279, 280,
		281, 284, 290, 291, 317, 318, 319, 320, 321, 322, 323, 324, 325, 330, 338, 339,
		340, 341, 513, 514, 529, 530, 531, 532, 700, 33723, 34377, 34675,
	];

	/**
	 * The IFD0 tags that state the raster's resolution: XResolution (282), YResolution
	 * (283) and ResolutionUnit (296).  Baseline TIFF requires the first two, so they stay
	 * with the image when its EXIF is replaced; unlike the {@see ImageTags}, an EXIF that
	 * states them itself replaces them.
	 */
	public const ResolutionTags = [282, 283, 296];

	/** @var ?TEXIF The parsed metadata. */
	private ?TEXIF $_exif = null;

	/**
	 * @var ?string The IPTC datasets' bytes as the file held them, or null when it held
	 *   none: what {@see syncIptc()} compares against, so only a changed set is written.
	 */
	private ?string $_iptcBytes = null;

	/**
	 * @var ?string The ICC profile as the file held it, or null when it held none that was
	 *   read: what {@see syncIcc()} compares against, so only a changed profile is written.
	 */
	private ?string $_iccBytes = null;

	/** @var bool Whether a file nothing was changed in is written as the bytes it was read from. */
	private bool $_writeAsRead = false;

	/**
	 * Indicates whether the bytes begin with a TIFF byte-order mark and magic number.
	 * @param string $data The candidate bytes.
	 * @return bool Whether the data is a TIFF.
	 */
	public static function isTIFF(string $data): bool
	{
		return strlen($data) >= 4
			&& (str_starts_with($data, "II\x2A\x00") || str_starts_with($data, "MM\x00\x2A"));
	}

	/**
	 * Returns the format name.
	 * @return string Always 'TIFF'.
	 */
	public function getFormat(): string
	{
		return 'TIFF';
	}

	/**
	 * Returns the parsed EXIF-family metadata.
	 * @return ?TEXIF The metadata, or null when parsing failed.
	 */
	public function getEXIF(): ?TEXIF
	{
		$this->_exif?->setIsTiffFile(true);   // its first directory is the file's, strips in it or not
		return $this->_exif;
	}

	/**
	 * Replaces the EXIF metadata of the TIFF.  A TIFF has no separate EXIF carrier — its
	 * IFD0 *is* the EXIF IFD0 — so the given metadata is merged into the image: every IFD0
	 * tag that is not one of the {@see ImageTags} or the {@see ResolutionTags} is removed,
	 * then the given EXIF's own IFD0 metadata tags are copied in, its resolution over the
	 * image's where it states one, the EXIF, GPS, and Interoperability sub-IFDs as
	 * deep copies so later edits to either side stay apart.  The raster, the carriers
	 * with their own setters, and the TIFF's other pages are untouched; the given EXIF's
	 * IFD1 thumbnail is not copied, since a TIFF's IFD1 is its next page.  A copied value
	 * pinned at its offset (a maker note) keeps its pin, so internal absolute pointers
	 * that address it from the TIFF header stay valid.
	 *
	 * Passing the live document ({@see getEXIF()}) changes nothing, since it was edited in
	 * place; passing null leaves only the image tags and the resolution.
	 * @param ?TEXIF $exif The EXIF metadata, or null to remove it.
	 */
	public function setEXIF(?TEXIF $exif): void
	{
		if ($exif === $this->_exif) {
			return;
		}
		if ($this->_exif === null) {
			$this->_exif = new (static::ExifClass)();
			$this->_exif->setSignature('');
		}
		$ifd0 = $this->_exif->getIfd0();
		$kept = [...self::ImageTags, ...self::ResolutionTags];
		foreach (array_keys($ifd0->getTags()) as $id) {
			if (!in_array($id, $kept, true)) {
				$ifd0->removeTag($id);
			}
		}
		if ($exif === null) {
			return;
		}
		foreach ($exif->getIfd0()->getTags() as $id => $tag) {
			if (!in_array($id, self::ImageTags, true)) {
				$ifd0->setTag(self::copyTag($tag));
			}
		}
	}

	/**
	 * Copies a tag and, recursively, its sub-IFD, so the copy is laid out on its own and
	 * an edit to it leaves the original unchanged.
	 * @param TTIFFTag $tag The tag.
	 * @return TTIFFTag The copy.
	 */
	protected static function copyTag(TTIFFTag $tag): TTIFFTag
	{
		$copy = new (static::TagClass)($tag->getId(), $tag->getType(), $tag->getValues());
		$copy->setOffset($tag->getOffset());
		$copy->setPreserveOffset($tag->getPreserveOffset());
		$children = [];
		foreach ($tag->getSubIfds() as $sub) {
			$ifd = new (static::IfdClass)();
			foreach ($sub->getTags() as $subTag) {
				$ifd->setTag(self::copyTag($subTag));
			}
			$children[] = $ifd;
		}
		$copy->setSubIfds($children);
		return $copy;
	}

	/**
	 * Returns the underlying TIFF structure.
	 * @return ?TTIFFDocument The document, or null when parsing failed.
	 */
	public function getTiff(): ?TTIFFDocument
	{
		return $this->_exif?->getTiff();
	}

	/**
	 * Tells whether a file nothing was changed in is written as the bytes it was read from.
	 * @return bool Whether it is; false unless {@see setWriteAsRead()} asked for it.
	 */
	public function getWriteAsRead(): bool
	{
		return $this->_writeAsRead;
	}

	/**
	 * Says whether a file nothing was changed in is written as the bytes it was read from,
	 * where a write otherwise lays the same content out afresh.  It costs memory: the bytes
	 * are read a second time for each write, so that what they lay out to can be compared
	 * with what the file now lays out to.  A file with any change in it is written as
	 * always, as is one opened with {@see fromStreamLazy()}, whose bytes are not held.
	 * @param bool $value Whether to write an unchanged file as it was read.
	 */
	public function setWriteAsRead(bool $value): void
	{
		$this->_writeAsRead = $value;
	}

	/**
	 * Tells whether the file is still what it was read as: whether it lays out to the same
	 * bytes the file it was read from does, read again.  This is the comparison a write
	 * makes when {@see setWriteAsRead()} asks for it, at the same cost, and it changes
	 * nothing.
	 * @return bool Whether nothing in the file has changed since it was read; false for a
	 *   file that was not read from bytes that are held.
	 */
	public function getIsAsRead(): bool
	{
		$asRead = $this->composeAsRead();
		return $asRead !== null && $this->composeDocument() === $asRead;
	}

	/**
	 * Lays out the file the bytes were read from, read again.
	 * @return ?string What a write of the file would be had nothing in it been changed,
	 *   or null where no bytes are held: a file opened lazily.
	 */
	protected function composeAsRead(): ?string
	{
		$bytes = $this->getBytesDirect();
		if ($this->_exif === null || $bytes === '' || $this->_exif->getTiff()->getDropsUnowned()) {
			return null;   // bytes no field owns were asked to go, and the bytes as read hold them
		}
		return static::ExifClass::fromTiffString($bytes)->toBinary();
	}

	/**
	 * Parses the TIFF structure, dimensions, IPTC, and ICC profile.
	 */
	protected function parse(): void
	{
		$this->_exif = static::ExifClass::fromTiffString($this->getBytesDirect());
		$this->readMetadataFromExif();
	}

	/**
	 * Lazily reads a TIFF from a seekable stream: the metadata is scanned by seeking, and
	 * the strip/tile pixel data is kept as deferred ranges into the still-open source rather
	 * than loaded, so a TIFF far larger than memory opens for a metadata edit.  Pair it with
	 * {@see streamTo()}, which copies the strips straight through with their offsets
	 * rewritten; the source must stay open and seekable until then.
	 * @param mixed $stream The seekable {@see StreamInterface} or PHP stream resource.
	 * @throws TIOException When the stream is not seekable.
	 * @throws \Prado\Exceptions\TInvalidDataTypeException When the source is not a stream.
	 * @return static The lazily parsed TIFF.
	 */
	public static function fromStreamLazy(mixed $stream): static
	{
		return static::guardStream(static function () use ($stream): static {
			if (is_resource($stream)) {
				$stream = TStream::fromResource($stream, false);
			}
			if ($stream instanceof StreamInterface && $stream->isSeekable()) {
				$stream->seek(0);
			}
			$image = Prado::createComponent(static::class);
			$image->_exif = static::ExifClass::scanStream($stream, true);   // capture strips as deferred ranges
			$image->readMetadataFromExif();
			return $image;
		});
	}

	/**
	 * Reads the dimensions, IPTC, and ICC profile from the parsed EXIF/TIFF structure.
	 */
	protected function readMetadataFromExif(): void
	{
		$ifd0 = $this->_exif->getIfd0();
		$width = $ifd0->getTagValue(self::WidthTag);
		$height = $ifd0->getTagValue(self::HeightTag);
		$this->setWidthDirect(is_int($width) ? $width : null);
		$this->setHeightDirect(is_int($height) ? $height : null);
		$this->setIptcDirect($this->_exif->getIPTC() ?? $this->_exif->getIRB()?->getIPTC());
		$this->_iptcBytes = $this->getIptcDirect()?->toBinary(null, false);
		$icc = $ifd0->getTag(self::ICCTag);
		if ($icc !== null && ($bytes = $icc->getBytes()) !== '') {
			$this->setICCProfileDirect($bytes);   // a tag stored as rationals or floats holds no profile
		}
		$this->_iccBytes = $this->getICCProfileDirect();
	}

	/**
	 * Decodes the raster into a graphics-library image through {@see TTIFFRaster}:
	 * strips or tiles, either planar configuration, either byte order and fill order,
	 * unsigned, signed, and floating-point samples of 1 to 64 bits, the
	 * uncompressed/PackBits/LZW/CCITT codings with either predictor, and the grayscale,
	 * RGB, palette, CMYK, YCbCr, and L*a*b* photometrics.
	 * @param ?string $mode The {@see TImageGraphicsMode} to build in; null for the default.
	 * @return false|\GdImage|\Imagick The image, or false when the raster form is unsupported.
	 */
	public function getImage(?string $mode = null): false|\GdImage|\Imagick
	{
		$ifd0 = $this->_exif?->getIfd0();
		$rgb = $ifd0 === null ? null : static::RasterClass::toRgb($ifd0, (int) $this->getWidth(), (int) $this->getHeight(), $this->_exif->getTiff()->getIsBigEndian());
		if ($rgb === null) {
			return false;
		}
		return static::GraphicsClass::fromRgbPixels($rgb, $this->getWidth(), $this->getHeight(), $mode);
	}

	/**
	 * Builds a new TIFF from a graphics-library image.
	 * @param \GdImage|\Imagick $image The source image.
	 * @param int $compression A Compression* constant. The CCITT modes reduce the image
	 *   to black-and-white; the others store 8-bit RGB. Default {@see CompressionLzw}.
	 * @return static The composed TIFF.
	 */
	public static function fromImage(\GdImage|\Imagick $image, int $compression = self::CompressionLzw): static
	{
		$tiff = Prado::createComponent(static::class);
		$exif = new (static::ExifClass)();
		$exif->setSignature('');
		$tiff->_exif = $exif;
		$tiff->encodeImage($image, $compression);
		$tiff->load($tiff->compose());
		return $tiff;
	}

	/**
	 * Replaces the raster with an image, keeping the other metadata tags.
	 * @param \GdImage|\Imagick $image The source image.
	 * @param int $compression A Compression* constant. Default {@see CompressionLzw}.
	 */
	public function setImage(\GdImage|\Imagick $image, int $compression = self::CompressionLzw): void
	{
		if ($this->_exif === null) {
			$this->_exif = new (static::ExifClass)();
			$this->_exif->setSignature('');
		}
		$this->encodeImage($image, $compression);
		$this->setBytesDirect($this->compose());
		$this->setWidthDirect($this->_exif->getIfd0()->getTagValue(self::WidthTag));
		$this->setHeightDirect($this->_exif->getIfd0()->getTagValue(self::HeightTag));
	}

	/**
	 * Encodes an image into IFD0's raster tags and strip data.  Baseline TIFF requires a
	 * resolution, so a raster that states none is given 72 pixels an inch, the convention
	 * for one that is not known; a resolution the file already states is kept, and where
	 * it states only one axis the other takes the same.
	 * @param \GdImage|\Imagick $image The source image.
	 * @param int $compression A Compression* constant.
	 */
	protected function encodeImage(\GdImage|\Imagick $image, int $compression): void
	{
		[$width, $height] = static::GraphicsClass::getSize($image);
		$ifd0 = $this->_exif->getIfd0();
		$bilevel = $compression === self::CompressionCcittRle || $compression === self::CompressionGroup3 || $compression === self::CompressionGroup4;

		if ($bilevel) {
			$mono = static::GraphicsClass::monoPixels($image, true);
			$rowBytes = intdiv($width + 7, 8);
			$data = str_repeat("\0", $rowBytes * $height);
			for ($y = 0; $y < $height; $y++) {
				for ($x = 0; $x < $width; $x++) {
					if ($mono[$y * $width + $x] === "\x00") {   // black pixel: set bit
						$i = $y * $rowBytes + ($x >> 3);
						$data[$i] = chr(ord($data[$i]) | (0x80 >> ($x & 7)));
					}
				}
			}
			$mode = match ($compression) {
				self::CompressionCcittRle => TCCITTFaxCompressor::ModifiedHuffman,
				self::CompressionGroup3 => TCCITTFaxCompressor::Group3,
				default => TCCITTFaxCompressor::Group4,
			};
			$strip = (new (static::FaxCompressorClass)($width, $mode))->encode($data);
			$bits = [1];
			$samples = 1;
			$photometric = 0;   // white is zero: a set bit is black
		} else {
			$data = static::GraphicsClass::rgbPixels($image);
			$strip = match ($compression) {
				self::CompressionPackBits => TPackBitsCompressor::compress($data),
				self::CompressionLzw => TLZWCompressor::compress(THorizontalPredictor::encode($data, $width, 3)),
				default => $data,
			};
			$bits = [8, 8, 8];
			$samples = 3;
			$photometric = 2;
		}

		$ifd0->setTagValues(self::WidthTag, TTIFFDataType::ULong, [$width]);
		$ifd0->setTagValues(self::HeightTag, TTIFFDataType::ULong, [$height]);
		$ifd0->setTagValues(258, TTIFFDataType::UShort, $bits);
		$ifd0->setTagValues(259, TTIFFDataType::UShort, [$compression]);
		$ifd0->setTagValues(262, TTIFFDataType::UShort, [$photometric]);
		$ifd0->setTagValues(277, TTIFFDataType::UShort, [$samples]);
		$ifd0->setTagValues(278, TTIFFDataType::ULong, [$height]);
		if ($compression === self::CompressionLzw) {
			$ifd0->setTagValues(317, TTIFFDataType::UShort, [2]);
		} else {
			$ifd0->removeTag(317);
		}
		$offsets = $ifd0->setTagValues(273, TTIFFDataType::ULong, [0]);
		$ifd0->setTagValues(279, TTIFFDataType::ULong, [strlen($strip)]);
		$offsets->setExternalData([$strip]);

		$x = $ifd0->getTag(282)?->getValues();
		$y = $ifd0->getTag(283)?->getValues();
		if (($x ?? $y) === null) {
			$ifd0->setTagValues(296, TTIFFDataType::UShort, [2]);   // inches
		}
		if ($x === null) {
			$ifd0->setTagValues(282, TTIFFDataType::URational, $y ?? [[72, 1]]);
		}
		if ($y === null) {
			$ifd0->setTagValues(283, TTIFFDataType::URational, $x ?? [[72, 1]]);
		}
	}

	/**
	 * Returns the XMP packet text of IFD0's tag 700.
	 * @return ?string The packet text, or null when absent.
	 */
	public function getXmpText(): ?string
	{
		return $this->_exif?->getXmpText();
	}

	/**
	 * Sets (or removes, when null) the XMP packet in IFD0's tag 700.
	 * @param ?string $xmp The packet text, or null to drop the tag.
	 */
	public function setXmpText(?string $xmp): void
	{
		if ($this->_exif === null) {
			if ($xmp === null) {
				return;
			}
			$this->_exif = new (static::ExifClass)();
			$this->_exif->setSignature('');
		}
		$this->_exif->setXmpText($xmp);
	}

	/**
	 * Returns the XMP packet parsed as a {@see \Prado\IO\Image\Meta\TXMP} DOM.
	 * @return ?\Prado\IO\Image\Meta\TXMP The XMP, or null when absent or unparsable.
	 */
	public function getXMP(): ?\Prado\IO\Image\Meta\TXMP
	{
		return $this->_exif?->getXMP();
	}

	/**
	 * Sets (or removes, when null) the XMP packet.
	 * @param ?\Prado\IO\Image\Meta\TXMP $xmp The XMP, or null to drop the tag.
	 */
	public function setXMP(?\Prado\IO\Image\Meta\TXMP $xmp): void
	{
		$this->setXmpText($xmp?->toPacketText());
	}

	/**
	 * Returns the Photoshop image-resource block of IFD0's tag 34377.
	 * @return ?TPhotoshopIRB The resource block, or null when absent.
	 */
	public function getPhotoshopIRB(): ?TPhotoshopIRB
	{
		return $this->_exif?->getIRB();
	}

	/**
	 * Sets (or removes, when null) the Photoshop image-resource block.
	 * @param ?TPhotoshopIRB $irb The resource block, or null to drop the tag.
	 */
	public function setPhotoshopIRB(?TPhotoshopIRB $irb): void
	{
		if ($this->_exif === null) {
			if ($irb === null) {
				return;
			}
			$this->_exif = new (static::ExifClass)();
			$this->_exif->setSignature('');
		}
		$this->_exif->setIRB($irb);
	}

	/**
	 * @var int The most fields of the pages after the first that are read and cleaned by
	 *   category.  A field is written back where it lies at the cost of its own bytes, so
	 *   a file of many pages has each of them cleaned.
	 */
	public const MaxFurtherCopies = 1024;

	/**
	 * Lists the XMP, IPTC and Photoshop fields of the pages after the first, each a
	 * carrier with identifying data of its own that the accessors, which read the first
	 * page, do not reach.
	 * @return array<int, array{0: string, 1: string, 2: \Closure}> The fields, as
	 *   {@see TImageFile::findFurtherCopies()} gives them.
	 */
	protected function findFurtherCopies(): array
	{
		return $this->_exif?->getPageCarriers() ?? [];
	}

	/**
	 * Finds the fields that are a carrier's and do not read as one: on the first page the
	 * IPTC, Photoshop and ICC profile fields, and on the pages after it the XMP, IPTC and
	 * Photoshop fields.  A scrub by category has nothing in them to clean.
	 * @return array<string, array{0: int, 1: string, 2: \Closure}> By name: the flag, what
	 *   it is and how much, and a function that removes it.
	 */
	protected function findUnreadData(): array
	{
		$exif = $this->_exif;
		if ($exif === null) {
			return [];
		}
		// What was set and not yet written is in the fields first, so that it is the
		// fields as they will be written that are judged.
		$this->syncIptc();
		$this->syncIcc();
		$ifd0 = $exif->getIfd0();
		$fields = [
			'IPTC field not read' => [TEXIF::IptcTag, static fn (): bool => $exif->getIPTC() === null],
			'Photoshop field not read' => [TEXIF::IrbTag, static fn (): bool => $exif->getIRB() === null],
			'ICC profile field not read' => [self::ICCTag, fn (): bool => $this->getICCProfileDirect() === null],
		];
		$found = [];
		foreach ($fields as $name => [$id, $unread]) {
			$tag = $ifd0->getTag($id);
			if ($tag !== null && $unread()) {
				$found[$name] = [
					TPrivacyCategory::UnreadCarrier,
					sprintf('%d bytes that do not read as what the field is for', $tag->getCount() * TTIFFDataType::getSize($tag->getType())),
					static fn () => $ifd0->removeTag($id),
				];
			}
		}
		$pages = [];
		$read = $this->findReadCopies();
		foreach ($exif->getPageCarriers() as $place => [$kind, $bytes, $write]) {
			if (!isset($read[$place])) {
				$pages[$kind][] = [strlen($bytes), $write];
			}
		}
		foreach ($pages as $kind => $unread) {
			$found["$kind fields of other pages not read"] = [
				TPrivacyCategory::UnreadCarrier,
				self::describeUnread(count($unread), 'field', array_sum(array_column($unread, 0)), 'held by a page after the first, and not what the field is for or one more than are read'),
				static function () use ($unread): void {
					foreach ($unread as [, $write]) {
						$write(null);
					}
				},
			];
		}
		return $found;
	}

	/**
	 * Returns the reserved private spaces within {@see toBinary()}: the maker note and any
	 * other {@see \Prado\IO\Image\TIFF\TTIFFTag::setPreserveOffset() pinned} value area, as
	 * `[offset, length]` pairs — the same ranges the writer lays every other field around.
	 * @return array<int, array{0: int, 1: int}> The reserved [offset, length] pairs.
	 */
	public function getReservedSpaces(): array
	{
		return $this->_exif?->getReservedSpaces() ?? [];
	}

	/**
	 * Returns the composed TIFF as a {@see TReservedSpaceStream}: the file stays
	 * addressable at its own offsets while the reserved private spaces are protected on
	 * write according to $mode.
	 * @param string $mode A {@see TReservedSpaceMode} constant. Default Clip.
	 * @return TReservedSpaceStream The reserved-space view of the composed bytes.
	 */
	public function toReservedSpaceStream(string $mode = TReservedSpaceMode::Clip): TReservedSpaceStream
	{
		$bytes = $this->toBinary();
		return new TReservedSpaceStream(TStream::fromString($bytes), $this->getReservedSpaces(), $mode);
	}

	/**
	 * Returns the composed TIFF as a {@see TFreeSpaceStream}: only the non-reserved bytes
	 * appear as one contiguous stream, so a consumer edits around the maker notes without
	 * seeing them.
	 * @return TFreeSpaceStream The free-space view of the composed bytes.
	 */
	public function toFreeSpaceStream(): TFreeSpaceStream
	{
		$bytes = $this->toBinary();
		return new TFreeSpaceStream(TStream::fromString($bytes), $this->getReservedSpaces());
	}

	/**
	 * Writes the IPTC record set into the file's structure when it is not the one the file
	 * was read with.  An unchanged set is left wherever the file kept it -- tag 33723, the
	 * Photoshop resources, or both -- in the bytes and the type it had.  A changed one goes
	 * to tag 33723 and, where the Photoshop resources hold a copy, into that as well, so the
	 * file never carries two that disagree.
	 */
	protected function syncIptc(): void
	{
		$iptc = $this->getIptcDirect();
		$bytes = $iptc?->toBinary(null, false);
		if ($bytes === $this->_iptcBytes) {
			return;
		}
		$this->_iptcBytes = $bytes;
		$this->_exif->setIPTC($iptc);
		$irb = $this->_exif->getIRB();
		if ($irb?->getResource(TPhotoshopResource::IptcNaa) !== null) {
			$irb->setIPTC($iptc);
			$this->_exif->setIRB($irb);
		}
	}

	/**
	 * Writes the ICC profile into the file's structure when it is not the one the file was
	 * read with.  An unchanged profile is left in the tag as the file kept it, in the type
	 * it had, as is a tag whose value did not read as a profile.
	 */
	protected function syncIcc(): void
	{
		$icc = $this->getICCProfileDirect();
		if ($icc === $this->_iccBytes) {
			return;
		}
		$this->_iccBytes = $icc;
		if ($icc === null) {
			$this->_exif->getIfd0()->removeTag(self::ICCTag);
		} else {
			$this->_exif->getIfd0()->setTagValues(self::ICCTag, TTIFFDataType::Undefined, $icc);
		}
	}

	/**
	 * Lays the file out afresh: the live IPTC and ICC profile are synced into their tags,
	 * every offset is recomputed, and the captured strip/tile data is re-emitted.
	 * @return string The composed TIFF bytes.
	 */
	protected function composeDocument(): string
	{
		$this->syncIptc();
		$this->syncIcc();
		return $this->_exif->toBinary();
	}

	/**
	 * Recomposes the TIFF ({@see composeDocument()}), or, where
	 * {@see setWriteAsRead()} asked for it and the file lays out to what the file it was
	 * read from does, returns the bytes it was read from.  The file as read is laid out
	 * first and its document let go, so the two documents are never held together.
	 * @return string The composed TIFF bytes.
	 */
	protected function compose(): string
	{
		if ($this->_exif === null) {
			return $this->getBytesDirect();
		}
		$asRead = $this->_writeAsRead ? $this->composeAsRead() : null;
		$composed = $this->composeDocument();
		return $composed === $asRead ? $this->getBytesDirect() : $composed;
	}

	/**
	 * Writes the TIFF to a target, copying each deferred strip/tile straight from the source
	 * in bounded memory (offsets rewritten), so a TIFF opened with {@see fromStreamLazy()}
	 * is rewritten around a metadata edit without holding its pixels.  A fully loaded TIFF
	 * streams the same bytes {@see toBinary()} would.
	 * @param mixed $target A writable {@see StreamInterface} or PHP stream resource.
	 * @throws \Prado\Exceptions\TInvalidDataTypeException When the target is neither.
	 * @throws TIOException When the target stops accepting bytes.
	 * @return int The number of bytes written.
	 */
	public function streamTo(mixed $target): int
	{
		return static::guardStream(function () use ($target): int {
			if ($this->_exif === null) {
				return $this->writeTo($target);
			}
			if ($this->_writeAsRead && $this->getBytesDirect() !== '') {
				return $this->writeTo($target);
			}
			$this->syncIptc();
			$this->syncIcc();
			return $this->_exif->streamTo($target);
		});
	}
}
