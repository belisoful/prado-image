<?php

/**
 * TJPEG class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/pradosoft/prado
 * @license https://github.com/pradosoft/prado/blob/master/LICENSE
 */

namespace Prado\IO\Image;

use Prado\Exceptions\TInvalidDataTypeException;
use Prado\Exceptions\TIOException;
use Prado\IO\Image\Meta\TEXIF;
use Prado\IO\Image\Meta\TJFIF;
use Prado\IO\Image\Meta\TJFXX;
use Prado\IO\Image\Meta\JUMBF\TJUMBFBox;
use Prado\IO\Image\Meta\TPictureInfo;
use Prado\IO\Image\Meta\TXMP;
use Prado\IO\Image\TIFF\TTIFFDataType;
use Prado\IO\Stream\TLimitStream;
use Prado\IO\TStream;
use Prado\IO\Util\TStreamHelper;
use Prado\Prado;
use Psr\Http\Message\StreamInterface;

/**
 * TJPEG class.
 *
 * Reads and rewrites a JFIF/EXIF JPEG at the marker-segment level.  Parsing keeps every
 * segment between the start-of-image and start-of-scan markers in order, parses the
 * APP0 JFIF/JFXX, the APP13 Photoshop IPTC block, and the APP2 ICC profile into editable
 * objects, and reads the pixel dimensions from the start-of-frame.  The entropy-coded
 * scan that follows is preserved verbatim, so the file round-trips and metadata can be
 * edited and saved without touching the image.
 *
 * ```php
 * $jpeg = TJPEG::fromFile('photo.jpg');
 * $jpeg->getIPTC()[TIPTCTags::CaptionAbstract] = 'Edited caption';
 * $jpeg->setComment('Processed by Prado');
 * $jpeg->save('photo-out.jpg');     // image data unchanged, metadata rewritten
 * ```
 *
 * Every JPEG marker is a named byte constant (see the {@see SOF0}/{@see APP0}/{@see COM}
 * family).  {@see markerName()}, {@see markerHasLength()}, and
 * {@see isStartOfFrameMarker()} classify them.  The parse/compose pipeline runs through
 * protected hooks ({@see ingestSegment()}, {@see readStartOfFrame()},
 * {@see composeSegment()}, {@see segmentBytes()}) so a subclass can handle additional
 * markers (e.g. APP1 EXIF/XMP) without reimplementing the walk.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @see https://www.w3.org/Graphics/JPEG/itu-t81.pdf JPEG official spec
 */
class TJPEG extends TImageFile
{
	/**
	 * @var class-string<TJFIF> The class created for JFIF headers.
	 *   A subclass names its own here to have that created instead.
	 */
	public const JfifClass = TJFIF::class;

	/**
	 * @var class-string<TJFXX> The class created for JFXX extensions.
	 *   A subclass names its own here to have that created instead.
	 */
	public const JfxxClass = TJFXX::class;

	/**
	 * @var class-string<TJUMBFBox> The class created for JUMBF boxes.
	 *   A subclass names its own here to have that created instead.
	 */
	public const JumbfBoxClass = TJUMBFBox::class;

	/**
	 * @var class-string<TPictureInfo> The class created for APP12 picture info.
	 *   A subclass names its own here to have that created instead.
	 */
	public const PictureInfoClass = TPictureInfo::class;

	/** @var int The byte that introduces every marker. */
	public const MARKER_PREFIX = 0xFF;

	/**
	 * @var int The most bytes a segment's payload may hold: its sixteen-bit length counts
	 *   the two bytes of the length itself.
	 */
	public const MaxSegmentPayload = 0xFFFD;

	// Standalone markers (no length field, no payload).
	public const TEM = 0x01;   // temporary, arithmetic coding
	public const RES = 0x02;   // reserved (0x02-0xBF)

	// Start-of-frame markers (C0-CF, excluding DHT/JPG/DAC).
	public const SOF0 = 0xC0;  // baseline DCT
	public const SOF1 = 0xC1;  // extended sequential DCT
	public const SOF2 = 0xC2;  // progressive DCT
	public const SOF3 = 0xC3;  // lossless (sequential)
	public const DHT = 0xC4;   // define Huffman table(s)
	public const SOF5 = 0xC5;  // differential sequential DCT
	public const SOF6 = 0xC6;  // differential progressive DCT
	public const SOF7 = 0xC7;  // differential lossless (sequential)
	public const JPG = 0xC8;   // JPEG extensions
	public const SOF9 = 0xC9;  // extended sequential DCT, arithmetic
	public const SOF10 = 0xCA; // progressive DCT, arithmetic
	public const SOF11 = 0xCB; // lossless (sequential), arithmetic
	public const DAC = 0xCC;   // define arithmetic coding conditioning
	public const SOF13 = 0xCD; // differential sequential DCT, arithmetic
	public const SOF14 = 0xCE; // differential progressive DCT, arithmetic
	public const SOF15 = 0xCF; // differential lossless (sequential), arithmetic

	// Restart markers (standalone).
	public const RST0 = 0xD0;
	public const RST1 = 0xD1;
	public const RST2 = 0xD2;
	public const RST3 = 0xD3;
	public const RST4 = 0xD4;
	public const RST5 = 0xD5;
	public const RST6 = 0xD6;
	public const RST7 = 0xD7;

	public const SOI = 0xD8;   // start of image (standalone)
	public const EOI = 0xD9;   // end of image (standalone)
	public const SOS = 0xDA;   // start of scan (entropy data follows)
	public const DQT = 0xDB;   // define quantization table(s)
	public const DNL = 0xDC;   // define number of lines
	public const DRI = 0xDD;   // define restart interval
	public const DHP = 0xDE;   // define hierarchical progression
	public const EXP = 0xDF;   // expand reference component(s)

	// Application segments (APP1 = EXIF/XMP, APP2 = ICC, APP13 = Photoshop/IPTC, APP14 = Adobe).
	public const APP0 = 0xE0;
	public const APP1 = 0xE1;
	public const APP2 = 0xE2;
	public const APP3 = 0xE3;
	public const APP4 = 0xE4;
	public const APP5 = 0xE5;
	public const APP6 = 0xE6;
	public const APP7 = 0xE7;
	public const APP8 = 0xE8;
	public const APP9 = 0xE9;
	public const APP10 = 0xEA;
	public const APP11 = 0xEB;
	public const APP12 = 0xEC;
	public const APP13 = 0xED;
	public const APP14 = 0xEE;
	public const APP15 = 0xEF;

	// JPEG extension markers.
	public const JPG0 = 0xF0;
	public const JPG1 = 0xF1;
	public const JPG2 = 0xF2;
	public const JPG3 = 0xF3;
	public const JPG4 = 0xF4;
	public const JPG5 = 0xF5;
	public const JPG6 = 0xF6;
	public const JPG7 = 0xF7;
	public const JPG8 = 0xF8;
	public const JPG9 = 0xF9;
	public const JPG10 = 0xFA;
	public const JPG11 = 0xFB;
	public const JPG12 = 0xFC;
	public const JPG13 = 0xFD;

	public const COM = 0xFE;   // comment

	/** @var array<int, string> The marker byte to mnemonic name map. */
	public const MARKER_NAMES = [
		self::TEM => 'TEM',
		self::RES => 'RES',
		self::SOF0 => 'SOF0', self::SOF1 => 'SOF1', self::SOF2 => 'SOF2', self::SOF3 => 'SOF3',
		self::DHT => 'DHT', self::SOF5 => 'SOF5', self::SOF6 => 'SOF6', self::SOF7 => 'SOF7',
		self::JPG => 'JPG', self::SOF9 => 'SOF9', self::SOF10 => 'SOF10', self::SOF11 => 'SOF11',
		self::DAC => 'DAC', self::SOF13 => 'SOF13', self::SOF14 => 'SOF14', self::SOF15 => 'SOF15',
		self::RST0 => 'RST0', self::RST1 => 'RST1', self::RST2 => 'RST2', self::RST3 => 'RST3',
		self::RST4 => 'RST4', self::RST5 => 'RST5', self::RST6 => 'RST6', self::RST7 => 'RST7',
		self::SOI => 'SOI', self::EOI => 'EOI', self::SOS => 'SOS', self::DQT => 'DQT',
		self::DNL => 'DNL', self::DRI => 'DRI', self::DHP => 'DHP', self::EXP => 'EXP',
		self::APP0 => 'APP0', self::APP1 => 'APP1', self::APP2 => 'APP2', self::APP3 => 'APP3',
		self::APP4 => 'APP4', self::APP5 => 'APP5', self::APP6 => 'APP6', self::APP7 => 'APP7',
		self::APP8 => 'APP8', self::APP9 => 'APP9', self::APP10 => 'APP10', self::APP11 => 'APP11',
		self::APP12 => 'APP12', self::APP13 => 'APP13', self::APP14 => 'APP14', self::APP15 => 'APP15',
		self::JPG0 => 'JPG0', self::JPG1 => 'JPG1', self::JPG2 => 'JPG2', self::JPG3 => 'JPG3',
		self::JPG4 => 'JPG4', self::JPG5 => 'JPG5', self::JPG6 => 'JPG6', self::JPG7 => 'JPG7',
		self::JPG8 => 'JPG8', self::JPG9 => 'JPG9', self::JPG10 => 'JPG10', self::JPG11 => 'JPG11',
		self::JPG12 => 'JPG12', self::JPG13 => 'JPG13', self::COM => 'COM',
	];

	/** @var int The maximum ICC payload bytes per APP2 segment (65533 - 14-byte header). */
	protected const ICC_CHUNK_SIZE = 65519;

	/** The most segments an ICC profile is split over: each states its number and the count in one byte. */
	public const MaxIccSegments = 255;

	/** @var string The ICC profile APP2 identifier. */
	protected const ICC_IDENTIFIER = "ICC_PROFILE\x00";

	/** @var string The XMP APP1 identifier. */
	public const XMP_IDENTIFIER = "http://ns.adobe.com/xap/1.0/\x00";

	/** @var string The extended-XMP APP1 identifier, for packets past the segment limit. */
	public const XMP_EXTENSION_IDENTIFIER = "http://ns.adobe.com/xmp/extension/\x00";

	/** @var int The maximum standard XMP packet bytes in one APP1 segment. */
	protected const XMP_CHUNK_SIZE = 65504;

	/**
	 * @var int The maximum extended-XMP bytes per APP1 segment: the segment payload
	 *   less the identifier, the 32-character digest, and the length and offset fields.
	 */
	protected const XMP_EXTENSION_CHUNK_SIZE = 65458;

	/** @var string The APP2 Multi-Picture Format (CIPA DC-007) index identifier. */
	public const MPF_IDENTIFIER = "MPF\x00";

	/** @var string The APP11 box-format identifier code (JPEG Systems). */
	public const JUMBF_IDENTIFIER = 'JP';

	/**
	 * @var int The maximum JUMBF box-payload bytes per APP11 segment: the 65533-byte
	 *   segment payload less the 'JP', instance, sequence, LBox, and TBox fields.
	 */
	protected const JUMBF_CHUNK_SIZE = 65517;

	/** @var array<int, array{marker: int, kind: string, payload: string}> The ordered segments (kind: raw|jfif|jfxx|iptc|irb|icc|exif|meta|xmp). */
	private array $_segments = [];

	/** @var array<string, true> The kinds of the segments in the list. */
	private array $_segmentKinds = [];

	/** @var ?TPhotoshopIRB The parsed Photoshop image resources (APP13), or null when absent. */
	private ?TPhotoshopIRB $_irb = null;

	/**
	 * @var ?bool Whether the extended XMP packet that was read is named by its MD5 digest,
	 *   or null when the file held none.
	 */
	private ?bool $_extendedXmpDigestMatches = null;

	/**
	 * @var ?array{0: string, 1: string[]} The packet an extended XMP packet was merged
	 *   into, and what it was read from: the main packet, then the payload of each
	 *   extension segment.  Null when the file held none.
	 */
	private ?array $_extendedXmpAsRead = null;

	/** @var string The preserved entropy-coded scan (from the SOS marker to the end). */
	private string $_scan = '';

	/** @var ?StreamInterface The still-open source of a deferred scan, or null when loaded. */
	private ?StreamInterface $_scanSource = null;

	/** @var int The byte offset of the deferred scan within the source. */
	private int $_scanOffset = 0;

	/** @var int The length of the deferred scan in bytes. */
	private int $_scanLength = 0;

	/**
	 * @var ?int How far the scan began after the header of the Multi-Picture index in the
	 *   bytes that were read, or null when the file has no index or was not read whole.
	 *   The index gives each further image's place from its own header, so this is what
	 *   turns that into a place in the scan.
	 */
	private ?int $_mpOrigin = null;

	/** @var int The length of the first image in the bytes that were read, which its entry in the index states. */
	private int $_mpFirstLength = 0;

	/**
	 * @var array<string, string[]> The payloads of the segments a carrier was read from,
	 *   by its kind: what is written for a carrier that still composes to the same bytes.
	 */
	private array $_asRead = [];

	/** @var ?TJFIF The parsed JFIF (APP0), or null when absent. */
	private ?TJFIF $_jfif = null;

	/** @var ?TJFXX The parsed JFXX thumbnail extension (APP0), or null when absent. */
	private ?TJFXX $_jfxx = null;

	/** @var ?TEXIF The parsed EXIF (APP1), or null when absent. */
	private ?TEXIF $_exif = null;

	/** @var ?TEXIF The parsed Kodak Meta (APP3), or null when absent. */
	private ?TEXIF $_meta = null;

	/** @var ?string The raw XMP packet text (APP1), or null when absent. */
	private ?string $_xmpText = null;

	/** @var ?TPictureInfo The parsed legacy picture info (APP12), or null when absent. */
	private ?TPictureInfo $_pictureInfo = null;

	/** @var TJUMBFBox[] The parsed JUMBF boxes (APP11). */
	private array $_jumbfBoxes = [];

	/**
	 * Indicates whether the bytes begin with the JPEG start-of-image marker.
	 * @param string $data The candidate bytes.
	 * @return bool Whether the data is a JPEG.
	 */
	public static function isJPEG(string $data): bool
	{
		return strlen($data) >= 2 && ord($data[0]) === self::MARKER_PREFIX && ord($data[1]) === self::SOI;
	}

	/**
	 * Returns the mnemonic name of a marker byte.
	 * @param int $marker The marker byte (the second byte after 0xFF).
	 * @return ?string The marker name (e.g. 'SOF0', 'APP1'), or null when unknown.
	 */
	public static function markerName(int $marker): ?string
	{
		return self::MARKER_NAMES[$marker] ?? null;
	}

	/**
	 * Indicates whether a marker carries a two-byte length field and a payload.
	 * The standalone markers (SOI, EOI, TEM, RST0-RST7) do not.
	 * @param int $marker The marker byte.
	 * @return bool Whether the marker has a length-prefixed payload.
	 */
	public static function markerHasLength(int $marker): bool
	{
		if ($marker === self::TEM || $marker === self::SOI || $marker === self::EOI) {
			return false;
		}
		return $marker < self::RST0 || $marker > self::RST7;
	}

	/**
	 * Refuses a segment whose stated length is under the two bytes the length itself
	 * takes.  No such segment exists; read as one, its payload would be taken from a
	 * negative length — the rest of the file — while the walk moved on by two or three
	 * bytes to the next marker, holding the file again for every one of them.
	 * @param int $length The stated segment length.
	 * @throws TIOException When the length is 0 or 1.
	 */
	protected static function assertSegmentLength(int $length): void
	{
		if ($length < 2) {
			throw new TIOException('jpeg_invalid', 'a segment states a length shorter than the length field itself');
		}
	}

	/**
	 * Indicates whether a marker is a start-of-frame marker (which carries the
	 * image dimensions).  SOFn spans C0-CF except DHT, JPG, and DAC.
	 * @param int $marker The marker byte.
	 * @return bool Whether the marker is a start-of-frame marker.
	 */
	public static function isStartOfFrameMarker(int $marker): bool
	{
		return $marker >= self::SOF0 && $marker <= self::SOF15
			&& $marker !== self::DHT && $marker !== self::JPG && $marker !== self::DAC;
	}

	/**
	 * Returns the format name.
	 * @return string Always 'JPEG'.
	 */
	public function getFormat(): string
	{
		return 'JPEG';
	}

	/**
	 * Returns the segments in file order.  The kind `fill` is no segment: it is the `FF`
	 * bytes that stood before the marker of the segment after it, which any marker may
	 * have, kept so that the file is written as it was read.
	 * @return array<int, array{marker: int, kind: string, payload: string}> The segments.
	 */
	public function getSegments(): array
	{
		return $this->getSegmentsDirect();
	}

	/**
	 * Decodes the JPEG into a graphics-library image.
	 * @param ?string $mode The {@see TImageGraphicsMode} to decode in; null for the default.
	 * @return false|\GdImage|\Imagick The image, or false when undecodable.
	 */
	public function getImage(?string $mode = null): false|\GdImage|\Imagick
	{
		return static::GraphicsClass::decode($this->getBytesDirect(), $mode);
	}

	/**
	 * Replaces the pixels with a graphics-library image, keeping every metadata carrier.
	 *
	 * Unlike a metadata-only edit — which leaves the entropy-coded scan byte-identical —
	 * this **re-encodes** the image, so it costs a JPEG generation.  Only the frame and
	 * scan segments of the new encoding are taken; the parsed carriers (EXIF, XMP, IPTC,
	 * the ICC profile, the IRB, JFIF/JFXX, JUMBF, Picture Info, the comment) stay on this
	 * object and are re-emitted by {@see compose()}, so nothing needs enumerating here.
	 * @param \GdImage|\Imagick $image The source image.
	 * @param int $quality The JPEG quality. Default 75.
	 * @throws TIOException When the image's graphics library cannot write JPEG.
	 */
	public function setImage(\GdImage|\Imagick $image, int $quality = 75): void
	{
		$bytes = static::GraphicsClass::encode($image, IImageGraphicsLibrary::FormatJpeg, $quality);
		if ($bytes === false) {
			throw new TIOException('jpeg_encode_unavailable', static::GraphicsClass::getModeOf($image));
		}
		$fresh = static::fromString($bytes);
		// A frame segment (the quantization and Huffman tables, the frame header, the
		// restart interval, the start of scan) belongs to the pixels and is swapped; every
		// other segment stays, which keeps the carriers that live as raw segments — the
		// comment, and any application segment this class does not model — along with the
		// parsed ones.
		$isFrame = static fn (array $segment): bool => $segment['kind'] === 'raw'
			&& ($segment['marker'] < self::APP0 || $segment['marker'] > self::APP15)
			&& $segment['marker'] !== self::COM;
		$this->setSegmentsDirect(array_merge(
			array_values(array_filter($this->getSegmentsDirect(), static fn (array $s): bool => !$isFrame($s))),
			array_values(array_filter($fresh->getSegmentsDirect(), $isFrame)),
		));
		$this->setScanDirect($fresh->getScanDirect());
		$this->setWidthDirect($fresh->getWidth());
		$this->setHeightDirect($fresh->getHeight());
		$this->setBytesDirect($this->compose());
	}

	/**
	 * Creates a JPEG from a graphics-library image.
	 * @param \GdImage|\Imagick $image The source image.
	 * @param int $quality The JPEG quality. Default 75.
	 * @throws TIOException When the image's graphics library cannot write JPEG.
	 * @return static The new JPEG.
	 */
	public static function fromImage(\GdImage|\Imagick $image, int $quality = 75): static
	{
		$bytes = static::GraphicsClass::encode($image, IImageGraphicsLibrary::FormatJpeg, $quality);
		if ($bytes === false) {
			throw new TIOException('jpeg_encode_unavailable', static::GraphicsClass::getModeOf($image));
		}
		return static::fromString($bytes);
	}

	/**
	 * Returns the raw segment list (protected raw accessor).
	 * @return array<int, array{marker: int, kind: string, payload: string}> The segments.
	 */
	protected function getSegmentsDirect(): array
	{
		return $this->_segments;
	}

	/**
	 * Stores the raw segment list (protected raw accessor).
	 * @param array<int, array{marker: int, kind: string, payload: string}> $segments The segments.
	 */
	protected function setSegmentsDirect(array $segments): void
	{
		$this->_segments = $segments;
		$this->_segmentKinds = array_fill_keys(array_column($segments, 'kind'), true);
	}

	/**
	 * Appends a segment to the list (for parse-time recording and subclass hooks).
	 * @param int $marker The marker byte.
	 * @param string $kind The segment kind (raw|jfif|jfxx|iptc|icc, or a subclass kind).
	 * @param string $payload The payload (empty for metadata kinds regenerated on compose,
	 *   but for an IPTC segment of the older form, which may yet prove a second copy).
	 */
	protected function addSegment(int $marker, string $kind, string $payload = ''): void
	{
		$this->_segments[] = ['marker' => $marker, 'kind' => $kind, 'payload' => $payload];
		$this->_segmentKinds[$kind] = true;
	}

	/**
	 * Indicates whether a segment of the given kind was recorded during parsing.  The
	 * kinds are kept as a set beside the list, since this is asked for every segment read
	 * and looking through the list each time is the square of the segment count.
	 * @param string $kind The segment kind.
	 * @return bool Whether such a segment is present.
	 */
	protected function hasSegmentKind(string $kind): bool
	{
		return isset($this->_segmentKinds[$kind]);
	}

	/**
	 * Returns the parsed JFIF (APP0) metadata.
	 * @return ?TJFIF The JFIF, or null when absent.
	 */
	public function getJFIF(): ?TJFIF
	{
		return $this->_jfif;
	}

	/**
	 * Sets (or clears, when null) the JFIF (APP0) metadata written on {@see compose()}.
	 * @param ?TJFIF $jfif The JFIF, or null to drop it.
	 */
	public function setJFIF(?TJFIF $jfif): void
	{
		$this->_jfif = $jfif;
	}

	/**
	 * Returns the parsed JFXX thumbnail extension (APP0).
	 * @return ?TJFXX The JFXX, or null when absent.
	 */
	public function getJFXX(): ?TJFXX
	{
		return $this->_jfxx;
	}

	/**
	 * Sets (or clears, when null) the JFXX thumbnail extension written on {@see compose()}.
	 * @param ?TJFXX $jfxx The JFXX, or null to drop it.
	 */
	public function setJFXX(?TJFXX $jfxx): void
	{
		$this->_jfxx = $jfxx;
	}

	/**
	 * Returns the parsed EXIF (APP1) metadata.
	 * @return ?TEXIF The EXIF, or null when absent.
	 */
	public function getEXIF(): ?TEXIF
	{
		return $this->_exif;
	}

	/**
	 * Sets (or clears, when null) the EXIF (APP1) metadata written on {@see compose()}.
	 * @param ?TEXIF $exif The EXIF, or null to drop it.
	 */
	public function setEXIF(?TEXIF $exif): void
	{
		$this->_exif = $exif;
	}

	/**
	 * Returns the parsed Kodak Meta (APP3) metadata.
	 * @return ?TEXIF The Meta block, or null when absent.
	 */
	public function getMeta(): ?TEXIF
	{
		return $this->_meta;
	}

	/**
	 * Sets (or clears, when null) the Kodak Meta (APP3) metadata written on {@see compose()}.
	 * @param ?TEXIF $meta The Meta block, or null to drop it.
	 */
	public function setMeta(?TEXIF $meta): void
	{
		$this->_meta = $meta;
	}

	/**
	 * Returns the raw XMP packet text (APP1).
	 * @return ?string The XMP XML, or null when absent.
	 */
	public function getXmpText(): ?string
	{
		return $this->_xmpText;
	}

	/**
	 * Sets (or clears, when null) the raw XMP packet text written on {@see compose()}.
	 * @param ?string $xmp The XMP XML, or null to drop it.
	 */
	public function setXmpText(?string $xmp): void
	{
		$this->_xmpText = $xmp;
	}

	/**
	 * Returns the XMP packet parsed as a {@see TXMP} DOM.
	 * @return ?TXMP The XMP, or null when absent or unparsable.
	 */
	public function getXMP(): ?TXMP
	{
		$text = $this->getXmpText();
		if ($text === null) {
			return null;
		}
		$xmp = static::XmpClass::parse($text);
		return $xmp === false ? null : $xmp;
	}

	/**
	 * Sets (or clears, when null) the XMP packet written on {@see compose()}.
	 * @param ?TXMP $xmp The XMP, or null to drop the segment.
	 */
	public function setXMP(?TXMP $xmp): void
	{
		$this->setXmpText($xmp?->toPacketText());
	}

	/**
	 * Returns the JUMBF boxes carried in the APP11 segments (Exif 3.0 annotation data
	 * and other box-structured metadata), reassembled across segment fragments.
	 * @return TJUMBFBox[] The boxes, in file order.
	 */
	public function getJumbfBoxes(): array
	{
		return $this->_jumbfBoxes;
	}

	/**
	 * Sets the JUMBF boxes written as APP11 segments on {@see compose()}, split across
	 * as many segments as each box needs.
	 * @param TJUMBFBox[] $boxes The boxes, in order.
	 */
	public function setJumbfBoxes(array $boxes): void
	{
		$this->_jumbfBoxes = array_values($boxes);
	}

	/**
	 * Returns the first JUMBF box whose description carries a label.
	 * @param string $label The content label.
	 * @return ?TJUMBFBox The box, or null when absent.
	 */
	public function getJumbfBox(string $label): ?TJUMBFBox
	{
		foreach ($this->_jumbfBoxes as $box) {
			if ($box->getLabel() === $label) {
				return $box;
			}
		}
		return null;
	}

	/**
	 * Returns the parsed legacy picture info (APP12).
	 * @return ?TPictureInfo The picture info, or null when absent.
	 */
	public function getPictureInfo(): ?TPictureInfo
	{
		return $this->_pictureInfo;
	}

	/**
	 * Sets (or clears, when null) the legacy picture info written on {@see compose()}.
	 * @param ?TPictureInfo $info The picture info, or null to drop it.
	 */
	public function setPictureInfo(?TPictureInfo $info): void
	{
		$this->_pictureInfo = $info;
	}

	/**
	 * Returns the parsed Photoshop image-resource block set (APP13).
	 * @return ?TPhotoshopIRB The IRB, or null when absent.
	 */
	public function getPhotoshopIRB(): ?TPhotoshopIRB
	{
		return $this->_irb;
	}

	/**
	 * Sets (or clears, when null) the Photoshop image resources written on {@see compose()}.
	 * The IPTC record set travels inside the IRB: on compose {@see getIPTC()} is synced
	 * into resource 0x0404.
	 * @param ?TPhotoshopIRB $irb The IRB, or null to drop it.
	 */
	public function setPhotoshopIRB(?TPhotoshopIRB $irb): void
	{
		$this->_irb = $irb;
	}

	/**
	 * Returns the preserved entropy-coded scan bytes.
	 * @return string The scan, beginning with the SOS marker.
	 */
	public function getScan(): string
	{
		return $this->getScanDirect();
	}

	/**
	 * Returns the raw scan bytes (protected raw accessor).
	 * @return string The scan.
	 */
	protected function getScanDirect(): string
	{
		if ($this->_scanSource !== null) {
			return (new TLimitStream($this->_scanSource, $this->_scanLength, $this->_scanOffset))->getContents();
		}
		return $this->_scan;
	}

	/**
	 * Stores the raw scan bytes (protected raw accessor), loading it (a deferred range is
	 * dropped, since the scan is now held directly).
	 * @param string $scan The scan, beginning with the SOS marker.
	 */
	protected function setScanDirect(string $scan): void
	{
		$this->_scan = $scan;
		$this->_scanSource = null;
	}

	/**
	 * Returns the bytes after the end of the image: everything past the first top-level
	 * EOI marker, where a decoder of this image does not look.  That is where a
	 * Multi-Picture Format (MPF) file keeps its secondary images — each a whole JPEG with
	 * its own EXIF, GPS included — where a motion photo keeps its video, and where any
	 * appended file lands.  A scan with no EOI has none.
	 * @return string The trailing bytes, or '' when there are none.
	 */
	public function getTrailingData(): string
	{
		$scan = $this->getScanDirect();
		return substr($scan, $this->endOfImage($scan));
	}

	/**
	 * Removes the bytes after the end of the image ({@see getTrailingData()}) and the APP2
	 * MPF index segment that addresses the secondary images among them, which would
	 * otherwise point past the end of the file.  A deferred scan is shortened without
	 * being loaded into the object, though it is read once to find its end.
	 * {@see clearPrivateData()} does this when {@see TPrivacyCategory::TrailingData} is
	 * among the categories asked for, as it is by default: what the trailing bytes carry
	 * is a whole second set of metadata that no carrier reaches.
	 * @return bool Whether anything was removed.
	 */
	public function removeTrailingData(): bool
	{
		$segments = $this->getSegmentsDirect();
		$kept = array_values(array_filter(
			$segments,
			fn (array $segment): bool => !($segment['marker'] === self::APP2 && $segment['kind'] === 'raw'
				&& str_starts_with($segment['payload'], self::MPF_IDENTIFIER)),
		));
		$this->setSegmentsDirect($kept);
		$scan = $this->getScanDirect();
		$end = $this->endOfImage($scan);
		if ($end < strlen($scan)) {
			if ($this->_scanSource !== null) {
				$this->_scanLength = $end;
			} else {
				$this->setScanDirect(substr($scan, 0, $end));
			}
			return true;
		}
		return count($kept) < count($segments);
	}

	/**
	 * Finds the end of the image within the scan: the offset just past the first top-level
	 * EOI, crossing the entropy-coded data after each SOS and the tables, restart and fill
	 * bytes between progressive scans.
	 * @param string $scan The scan, beginning with the SOS (or EOI) marker.
	 * @return int The offset past the EOI, or the scan length when it has none.
	 */
	protected function endOfImage(string $scan): int
	{
		$len = strlen($scan);
		$i = 0;
		while ($i + 1 < $len) {
			if (ord($scan[$i]) !== self::MARKER_PREFIX) {
				$i++;
				continue;
			}
			$marker = ord($scan[$i + 1]);
			if ($marker === self::EOI) {
				return $i + 2;
			}
			if ($marker === self::MARKER_PREFIX) {
				$i++;   // a fill byte before a marker
				continue;
			}
			if (!self::markerHasLength($marker)) {
				$i += 2;
				continue;
			}
			if ($i + 3 >= $len) {
				break;
			}
			$i += 2 + ((ord($scan[$i + 2]) << 8) | ord($scan[$i + 3]));
			if ($marker === self::SOS) {
				$i = $this->skipEntropyData($scan, $i);
			}
		}
		return $len;
	}

	/**
	 * Returns the first JPEG comment (COM segment).
	 * @return ?string The comment, or null when absent.
	 */
	public function getComment(): ?string
	{
		foreach ($this->getSegments() as $segment) {
			if ($segment['marker'] === self::COM && $segment['kind'] === 'raw') {
				return $segment['payload'];
			}
		}
		return null;
	}

	/**
	 * Sets the JPEG comment, replacing the first COM segment or appending one.
	 * @param ?string $comment The comment, or null to remove all comments.
	 */
	public function setComment(?string $comment): void
	{
		$found = false;
		$segments = $this->getSegmentsDirect();
		foreach ($segments as $i => $segment) {
			if ($segment['marker'] !== self::COM || $segment['kind'] !== 'raw') {
				continue;
			}
			if ($comment === null || $found) {
				unset($segments[$i]);
				continue;
			}
			$segments[$i]['payload'] = $comment;
			$found = true;
		}
		$this->setSegmentsDirect(array_values($segments));
		if ($comment !== null && !$found) {
			$this->addSegment(self::COM, 'raw', $comment);
		}
	}

	/**
	 * Reports an extended XMP packet whose digest is not the name it goes by.  The packet
	 * is read all the same -- writers in the wild name them with digests of something
	 * else -- so this is advice, and a rewrite names the packet by its own digest.
	 * @param int $types The {@see TConformanceCategory} flags to report.
	 * @return array<string, string> What is wrong, by field.
	 */
	protected function validateFormat(int $types): array
	{
		if (($types & TConformanceCategory::Advisory) && $this->_extendedXmpDigestMatches === false) {
			return ['XMP xmpNote:HasExtendedXMP' => 'the extended packet is not named by its MD5 digest'];
		}
		return [];
	}

	/**
	 * Adds the pixel dimensions Exif requires beside the other fields of the Exif
	 * directory, which only the image can state.
	 * @param int $types The {@see TConformanceCategory} flags to correct.
	 * @return int The number of fields added.
	 */
	protected function conformFormat(int $types): int
	{
		$exif = $this->getEXIF()?->getExifIfd();
		$added = 0;
		foreach ([0xA002 => $this->getWidth(), 0xA003 => $this->getHeight()] as $id => $pixels) {
			if (($types & TConformanceCategory::Required) && $exif !== null && $pixels !== null && $exif->getTag($id) === null) {
				$exif->setTagValues($id, TTIFFDataType::ULong, [$pixels]);
				$added++;
			}
		}
		return $added;
	}

	/**
	 * Extends {@see clearPrivateData()} to the carriers only a JPEG has: the COM comment
	 * (free text, {@see TPrivacyCategory::Description}), the JFIF and JFXX APP0
	 * thumbnails ({@see TPrivacyCategory::Thumbnail} — the density fields stay), and the
	 * legacy APP12 Picture Info block, whose `Camera=`, `Serial=`, and `TimeDate=` lines
	 * make the whole block identifying ({@see TPrivacyCategory::CameraModel},
	 * {@see TPrivacyCategory::SerialNumber}, or {@see TPrivacyCategory::Timestamp}).
	 * What the file holds and this class does not read is not removed here but by its own
	 * flags ({@see findUnreadData()}).
	 * @param int $types The {@see TPrivacyCategory} flags to remove.
	 * @return int The number of fields removed.
	 */
	protected function clearFormatPrivateData(int $types): int
	{
		$removed = 0;
		if (($types & TPrivacyCategory::Description) && $this->getComment() !== null) {
			$this->setComment(null);
			$removed++;
		}
		if ($types & TPrivacyCategory::Thumbnail) {
			$jfif = $this->getJFIF();
			if ($jfif !== null && $jfif->hasImage()) {
				$jfif->setImage(null);   // keeps the density fields, drops only the pixels
				$this->setJFIF($jfif);
				$removed++;
			}
			if ($this->getJFXX() !== null) {
				$this->setJFXX(null);   // JFXX carries nothing but a thumbnail
				$removed++;
			}
		}
		if (($types & (TPrivacyCategory::CameraModel | TPrivacyCategory::SerialNumber | TPrivacyCategory::Timestamp))
			&& $this->getPictureInfo() !== null) {
			$this->setPictureInfo(null);
			$removed++;
		}
		return $removed + $this->clearMultiPictureImages($types);
	}

	/**
	 * Finds what a JPEG holds that this class does not read: the bytes after the end of
	 * the image with the index segment that addresses them, and the segments kept as raw
	 * bytes that are, or may be, metadata ({@see classifyUnreadSegment()}).
	 * @return array<string, array{0: int, 1: string, 2: \Closure}> By name: the flag, what
	 *   it is and how much, and a function that removes it.
	 */
	protected function findUnreadData(): array
	{
		$found = [];
		$trailing = strlen($this->getTrailingData());
		$kinds = [];
		$indexes = 0;
		// The further images an index accounts for are read, and cleaned by category:
		// what is left of the trailing data is what lies around them.
		$pictures = $this->findMultiPictureImages();
		if ($pictures !== null) {
			$around = $trailing - array_sum(array_column($pictures['images'], 1));
			if ($around > 0) {
				$found['data after the end of the image'] = [
					TPrivacyCategory::TrailingData,
					sprintf('%d bytes around the further images: video, or anything appended', $around),
					fn () => $this->writeMultiPictureImages($pictures, [], false),
				];
			}
			$trailing = 0;
		}
		$read = $this->findReadCopies();
		$between = $this->findScanSegments();
		if ($between !== []) {
			$found['segments between the scans'] = [
				TPrivacyCategory::UnreadCarrier,
				self::describeUnread(count($between), 'segment', array_sum(array_column($between, 1)), 'application and comment segments after the first scan began, where none is read'),
				fn () => $this->removeScanSegments(),
			];
		}
		foreach ($this->getSegmentsDirect() as $place => $segment) {
			if ($segment['kind'] !== 'raw') {
				continue;
			}
			if ($segment['marker'] === self::APP2 && str_starts_with($segment['payload'], self::MPF_IDENTIFIER)) {
				$indexes += $pictures === null ? 1 : 0;
				continue;
			}
			$kind = $this->classifyUnreadSegment($segment['marker'], $segment['payload'], isset($read[$place]));
			if ($kind !== null) {
				[$name, $category, $what] = $kind;
				$kinds[$name] ??= [$category, $what, 0, 0];
				$kinds[$name][2]++;
				$kinds[$name][3] += strlen($segment['payload']);
			}
		}
		if ($trailing > 0 || $indexes > 0) {
			$found['data after the end of the image'] = [
				TPrivacyCategory::TrailingData,
				sprintf('%d bytes and %d index segment%s: further images or video, each with metadata of its own', $trailing, $indexes, $indexes === 1 ? '' : 's'),
				fn () => $this->removeTrailingData(),
			];
		}
		foreach ($kinds as $name => [$category, $what, $count, $bytes]) {
			$found[$name] = [$category, self::describeUnread($count, 'segment', $bytes, $what), function () use ($name): void {
				$read = $this->findReadCopies();
				$this->setSegmentsDirect(array_values(array_filter(
					$this->getSegmentsDirect(),
					fn (array $segment, int $place): bool => $segment['kind'] !== 'raw'
						|| ($this->classifyUnreadSegment($segment['marker'], $segment['payload'], isset($read[$place]))[0] ?? null) !== $name,
					ARRAY_FILTER_USE_BOTH,
				)));
			}];
		}
		return $found;
	}

	/**
	 * Finds the application and comment segments that lie after the first scan began and
	 * before the end of the image.  A picture stored in several scans has tables between
	 * them, and may have anything else a segment can hold: the segments are read up to the
	 * first scan, so an Exif block, a packet or a comment placed after it is one no
	 * accessor reaches, though other readers show it.  A file opened lazily does not hold
	 * its scan, and none are found in it.
	 * @return array<int, array{0: int, 1: int}> Where each begins in the scan, and its length.
	 */
	protected function findScanSegments(): array
	{
		$scan = $this->getScanDirect();
		$len = strlen($scan);
		$found = [];
		$i = 0;
		while ($i + 3 < $len) {
			$marker = ord($scan[$i + 1]);
			if (ord($scan[$i]) !== self::MARKER_PREFIX || $marker === self::MARKER_PREFIX) {
				$i++;   // not a marker, or a fill byte before one
				continue;
			}
			if ($marker === self::EOI) {
				break;
			}
			if (!self::markerHasLength($marker)) {
				$i += 2;
				continue;
			}
			$length = 2 + ((ord($scan[$i + 2]) << 8) | ord($scan[$i + 3]));
			if (($marker >= self::APP0 && $marker <= self::APP15) || $marker === self::COM) {
				$found[] = [$i, min($length, $len - $i)];
			}
			$i += $length;
			if ($marker === self::SOS) {
				$i = $this->skipEntropyData($scan, $i);
			}
		}
		return $found;
	}

	/**
	 * Takes the {@see findScanSegments() segments between the scans} out of the scan.
	 * The images a Multi-Picture index lists then lie that much nearer, which the index
	 * is told as it is for any other change to the first image.
	 */
	protected function removeScanSegments(): void
	{
		$scan = $this->getScanDirect();
		$parts = [];
		$at = 0;
		$cut = 0;
		foreach ($this->findScanSegments() as [$from, $length]) {
			$parts[] = substr($scan, $at, $from - $at);
			$at = $from + $length;
			$cut += $length;
		}
		$parts[] = substr($scan, $at);
		$this->setScanDirect(implode('', $parts));
		if ($this->_mpOrigin !== null) {
			$this->_mpOrigin += $cut;
		}
	}

	/**
	 * Tells whether a segment is of a kind that is read once: an Exif or Meta block, or
	 * an XMP packet.
	 * @param int $marker The segment's marker.
	 * @param string $payload Its payload.
	 * @return ?array{0: string, 1: string} `Exif` or `XMP` and the identifier the bytes of
	 *   the carrier follow, or null for any other segment.
	 */
	protected function furtherCopyOf(int $marker, string $payload): ?array
	{
		if ($marker === self::APP1 && str_starts_with($payload, self::XMP_IDENTIFIER)) {
			return ['XMP', self::XMP_IDENTIFIER];
		}
		$exif = $marker === self::APP1 && str_starts_with($payload, TEXIF::ExifSignature);
		return $exif || ($marker === self::APP3 && str_starts_with($payload, TEXIF::MetaSignature)) ? ['Exif', ''] : null;
	}

	/**
	 * Lists the Exif, Meta and XMP segments beside the one of each that is read.
	 * @return array<int, array{0: string, 1: string, 2: \Closure}> The copies by the place
	 *   of each segment, as {@see TImageFile::findFurtherCopies()} gives them.
	 */
	protected function findFurtherCopies(): array
	{
		$copies = [];
		foreach ($this->getSegmentsDirect() as $index => $segment) {
			$copy = $segment['kind'] === 'raw' ? $this->furtherCopyOf($segment['marker'], $segment['payload']) : null;
			if ($copy !== null) {
				[$kind, $prefix] = $copy;
				$copies[$index] = [$kind, substr($segment['payload'], strlen($prefix)), function (string $bytes) use ($index, $prefix): void {
					$segments = $this->getSegmentsDirect();
					$segments[$index]['payload'] = $prefix . $bytes;
					$this->setSegmentsDirect($segments);
				}];
			}
		}
		return $copies;
	}

	/**
	 * Says what a segment kept as raw bytes is, when it is something a scrub should know
	 * of.  A carrier this class models once and met a second time, or one that did not
	 * parse, is an unread carrier; any other application segment is a block of unknown
	 * purpose, where vendors keep what they like.  The tables, the frame and the scan are
	 * the picture, and Adobe's APP14 says how its colors are stored: none of those is
	 * reported.  A segment under a marker the standard reserves, or longer than its marker
	 * allows ({@see isPictureMarker()}), is a block of unknown purpose as well: no decoder
	 * reads it, which is what makes it a place to keep something.
	 * @param int $marker The marker byte.
	 * @param string $payload The segment payload.
	 * @param bool $read Whether the segment is a {@see findReadCopies() further copy that is read}.
	 * @return ?array{0: string, 1: int, 2: string} The name of its kind, the
	 *   {@see TPrivacyCategory::Unread} flag, and what it is; null for a segment that is
	 *   part of the picture.
	 */
	protected function classifyUnreadSegment(int $marker, string $payload, bool $read = false): ?array
	{
		if ($read) {
			return null;   // a second copy that is read is cleaned by category like the first
		}
		if ($marker < self::APP0 || $marker > self::APP15) {
			return static::isPictureMarker($marker, $payload) ? null
				: ['segments under a reserved marker', TPrivacyCategory::UnknownBlock, 'a marker the standard defines no segment for, where no decoder looks'];
		}
		if ($marker === self::APP14 && str_starts_with($payload, 'Adobe')) {
			return null;   // how the colors are stored; any other APP14 is a vendor's own
		}
		$carrier = match (true) {
			$marker === self::APP1 && str_starts_with($payload, TEXIF::ExifSignature) => 'Exif',
			$marker === self::APP1 && (str_starts_with($payload, self::XMP_IDENTIFIER) || str_starts_with($payload, self::XMP_EXTENSION_IDENTIFIER)) => 'XMP',
			$marker === self::APP3 && str_starts_with($payload, TEXIF::MetaSignature) => 'Meta',
			$marker === self::APP0 && (TJFIF::isJFIF($payload) || TJFXX::isJFXX($payload)) => 'JFIF',
			$marker === self::APP12 && TPictureInfo::isPictureInfo($payload) => 'picture information',
			$marker === self::APP13 && $this->isIptc($payload) => 'IPTC',
			$marker === self::APP13 && str_starts_with($payload, TPhotoshopIRB::Signature) => 'Photoshop',
			default => null,
		};
		if ($carrier !== null) {
			return ["$carrier segments not read", TPrivacyCategory::UnreadCarrier, 'a second copy that did not parse, one more than are read, or one the library does not read twice'];
		}
		return ['application segments of unknown purpose', TPrivacyCategory::UnknownBlock, 'not a carrier this library knows'];
	}

	/**
	 * Tells whether a segment outside the application markers is one the picture is made
	 * of or a comment: a frame header, a table, the restart interval, the number of lines,
	 * the two segments of a hierarchical picture.  `EXP` holds one byte by its definition,
	 * and one holding more is not that segment.  What is left is `JPG` and `JPG0` to
	 * `JPG13`, which the standard reserves, and the markers below `SOF0`.
	 * @param int $marker The marker byte.
	 * @param string $payload The segment payload.
	 * @return bool Whether a decoder of the picture, or {@see getComment()}, reads the segment.
	 */
	protected static function isPictureMarker(int $marker, string $payload): bool
	{
		return match (true) {
			$marker === self::JPG => false,
			$marker >= self::SOF0 && $marker <= self::SOF15 => true,   // the frames, and the Huffman and arithmetic tables among them
			$marker === self::EXP => strlen($payload) === 1,
			default => in_array($marker, [self::DQT, self::DNL, self::DRI, self::DHP, self::COM], true),
		};
	}

	/**
	 * Walks the JPEG marker segments, parsing JFIF/JFXX/IPTC/ICC and preserving the scan.
	 * @throws TIOException When the bytes are not a JPEG (no SOI marker).
	 */
	protected function parse(): void
	{
		$bytes = $this->getBytesDirect();
		$len = strlen($bytes);
		if (!self::isJPEG($bytes)) {
			throw new TIOException('jpeg_invalid', 'missing SOI marker');
		}

		$this->scanDimensions($bytes);

		$chunks = ['icc' => [], 'irb' => [], 'jumbf' => [], 'xmpext' => []];
		$parts = 0;
		$index = null;
		$fill = 0;
		$i = 2;
		while ($i + 1 < $len) {
			if (ord($bytes[$i]) !== self::MARKER_PREFIX) {
				$i++;
				continue;
			}
			$marker = ord($bytes[$i + 1]);
			if ($marker === self::MARKER_PREFIX) {
				// A fill byte: any marker may have FF bytes before it (ISO 10918-1, B.1.1.2).
				// Read as a marker it took the two bytes after it for a length, and the
				// rest of the file for its segment.
				$fill++;
				$i++;
				continue;
			}
			if ($fill > 0) {   // kept where they stood, so the file is written as it was read
				self::assertPartCount(++$parts, $len);
				$this->addSegment(self::MARKER_PREFIX, 'fill', str_repeat("\xFF", $fill));
				$fill = 0;
			}
			if ($marker === self::EOI || $marker === self::SOS) { // keep the rest as the scan
				$this->setScanDirect(substr($bytes, $i));
				if ($index !== null) {
					$this->_mpOrigin = $i - $index;
					$this->_mpFirstLength = $i + $this->endOfImage($this->getScanDirect());
				}
				break;
			}
			if (!self::markerHasLength($marker)) {
				$i += 2;
				continue;
			}
			if ($i + 3 >= $len) {
				break;
			}
			$segLen = (ord($bytes[$i + 2]) << 8) | ord($bytes[$i + 3]);
			self::assertSegmentLength($segLen);
			$payload = substr($bytes, $i + 4, $segLen - 2);
			self::assertPartCount(++$parts, $len);
			if ($marker === self::APP2 && $index === null && str_starts_with($payload, self::MPF_IDENTIFIER)) {
				$index = $i + 4 + strlen(self::MPF_IDENTIFIER);   // where the header of the index begins
			}
			$this->ingestSegment($marker, $payload, $chunks);
			$i += 2 + $segLen;
		}
		$this->finalizeParsedChunks($chunks);
	}

	/**
	 * Reassembles the multi-segment carriers gathered during a parse into their objects:
	 * the (ordered) ICC profile, the Photoshop IRB and its IPTC, the JUMBF boxes, and the
	 * extended XMP.
	 * @param array{icc: array<int, string>, irb: string[], jumbf: string[], xmpext: string[]} $chunks
	 */
	protected function finalizeParsedChunks(array $chunks): void
	{
		if ($chunks['icc'] !== []) {
			ksort($chunks['icc']);
			$this->setICCProfileDirect(implode('', $chunks['icc']));
		}
		if ($chunks['irb'] !== []) {
			$irb = static::IrbClass::parse(static::IrbClass::joinSegments($chunks['irb']));
			if ($irb === false) {
				// Not read, and so not written from what was read: the segments go back as
				// they came, in the place of the first, where a block that reads as absent
				// was a block the first write dropped.
				$segments = [];
				foreach ($this->getSegmentsDirect() as $segment) {
					foreach ($segment['kind'] === 'irb' ? $chunks['irb'] : [null] as $payload) {
						$segments[] = $payload === null ? $segment : ['marker' => self::APP13, 'kind' => 'raw', 'payload' => $payload];
					}
				}
				$this->setSegmentsDirect($segments);
			} else {
				$this->setPhotoshopIRB($irb);
				$this->_asRead['irb'] = $chunks['irb'];
				// The record set the block holds is the file's.  A segment of the older
				// form that was read as it went by is then a second copy, kept as the
				// bytes it is; where the block holds none, that segment's set stands.
				if ($irb->getIPTC() !== null) {
					$this->setIptcDirect($irb->getIPTC());
					$this->setSegmentsDirect(array_map(
						static fn (array $segment): array => $segment['kind'] === 'iptc' ? array_replace($segment, ['kind' => 'raw']) : $segment,
						$this->getSegmentsDirect(),
					));
				}
			}
		}
		if ($chunks['jumbf'] !== []) {
			$this->setJumbfBoxes($this->reassembleJumbf($chunks['jumbf']));
		}
		if ($chunks['xmpext'] !== []) {
			$this->mergeExtendedXmp($chunks['xmpext']);
		}
	}

	/**
	 * Lazily reads a JPEG from a seekable stream: every segment before the scan is read,
	 * but the entropy-coded scan (from the `SOS` marker to the end) is kept as a deferred
	 * range into the still-open source rather than loaded, so a JPEG far larger than memory
	 * opens for a metadata edit.  Pair it with {@see streamTo()}; the source must stay open
	 * and seekable until then.
	 * @param mixed $stream The seekable {@see StreamInterface} or PHP stream resource.
	 * @throws TInvalidDataTypeException When the source is not a stream.
	 * @throws TIOException When the stream is not seekable or lacks the SOI marker.
	 * @return static The lazily parsed JPEG.
	 */
	public static function fromStreamLazy(mixed $stream): static
	{
		return static::guardStream(static function () use ($stream): static {
			if (is_resource($stream)) {
				$stream = TStream::fromResource($stream, false);
			}
			if (!$stream instanceof StreamInterface) {
				throw new TInvalidDataTypeException('streamio_source_invalid', get_debug_type($stream));
			}
			$image = Prado::createComponent(static::class);
			$image->parseStream($stream);
			return $image;
		});
	}

	/**
	 * Walks the segments of a seekable stream, ingesting each and deferring the scan.
	 * @param StreamInterface $stream The seekable source, positioned at the JPEG start.
	 * @throws TIOException When the stream is not seekable or lacks the SOI marker.
	 */
	protected function parseStream(StreamInterface $stream): void
	{
		if (!$stream->isSeekable()) {
			throw new TIOException('imagefile_stream_not_seekable');
		}
		$stream->seek(0);
		if (!self::isJPEG(TStreamHelper::copyToString($stream, 2))) {
			throw new TIOException('jpeg_invalid', 'missing SOI marker');
		}
		$chunks = ['icc' => [], 'irb' => [], 'jumbf' => [], 'xmpext' => []];
		$parts = 0;
		while (($marker = $this->nextMarker($stream)) !== null) {
			[$m, $markerOffset, $fill] = $marker;
			if ($fill > 0) {
				self::assertPartCount(++$parts, $markerOffset);
				$this->addSegment(self::MARKER_PREFIX, 'fill', str_repeat("\xFF", $fill));
			}
			if ($m === self::SOS || $m === self::EOI) {   // the rest of the file is the scan
				$stream->seek(0, SEEK_END);
				$this->_scan = '';
				$this->_scanSource = $stream;
				$this->_scanOffset = $markerOffset;
				$this->_scanLength = $stream->tell() - $markerOffset;
				break;
			}
			if (!self::markerHasLength($m)) {
				continue;
			}
			$length = TStreamHelper::copyToString($stream, 2);
			if (strlen($length) < 2) {
				throw new TIOException('jpeg_invalid', 'the data ends inside a segment');
			}
			$segLen = (int) unpack('n', $length)[1];
			self::assertSegmentLength($segLen);
			$payload = TStreamHelper::copyToString($stream, $segLen - 2);
			if (strlen($payload) < $segLen - 2) {
				throw new TIOException('jpeg_invalid', 'the data ends inside a segment');
			}
			self::assertPartCount(++$parts, $stream->tell());
			if (self::isStartOfFrameMarker($m) || $m === self::DHP) {
				$this->readStartOfFrame($payload);
			} elseif ($m === self::DNL) {
				$this->readDefineNumberOfLines($payload);
			}
			$this->ingestSegment($m, $payload, $chunks);
		}
		$this->finalizeParsedChunks($chunks);
	}

	/**
	 * Reads the next JPEG marker (the two-byte `0xFF` code) that follows an exactly-sized
	 * segment, so the reader is always positioned on it.
	 * @param StreamInterface $stream The source.
	 * @return ?array{0: int, 1: int, 2: int} The marker code, the offset of its leading `0xFF`
	 *   and the number of fill bytes that stood before it, or null at end of stream.
	 */
	private function nextMarker(StreamInterface $stream): ?array
	{
		$fill = 0;
		$marker = TStreamHelper::copyToString($stream, 2);
		while (strlen($marker) === 2 && $marker[1] === "\xFF") {
			$marker = "\xFF" . TStreamHelper::copyToString($stream, 1);   // a fill byte before the marker
			$fill++;
		}
		if (strlen($marker) < 2) {
			return null;   // end of stream
		}
		return [ord($marker[1]), $stream->tell() - 2, $fill];
	}

	/**
	 * Writes the JPEG to a target, rebuilding the (loaded or edited) segments and copying
	 * the deferred entropy scan straight from the source in bounded memory, so a JPEG opened
	 * with {@see fromStreamLazy()} is rewritten around a metadata edit without holding its
	 * pixels.  A fully loaded JPEG streams the same bytes {@see toBinary()} would.
	 * @param mixed $target A writable {@see StreamInterface} or PHP stream resource.
	 * @throws TInvalidDataTypeException When the target is neither.
	 * @throws TIOException When the target stops accepting bytes.
	 * @return int The number of bytes written.
	 */
	public function streamTo(mixed $target): int
	{
		return static::guardStream(function () use ($target): int {
			if (is_resource($target)) {
				$target = TStream::fromResource($target, false);
			}
			if (!$target instanceof StreamInterface) {
				throw new TInvalidDataTypeException('streamio_target_invalid', get_debug_type($target));
			}
			$head = $this->markerBytes(self::SOI) . $this->composeInjectedHead();
			$iccEmitted = false;
			foreach ($this->getSegments() as $segment) {
				$head .= $this->composeSegment($segment, $iccEmitted);
			}
			$written = TStreamHelper::copyToStream(TStream::fromString($head), $target);
			if ($this->_scanSource !== null) {
				return $written + TStreamHelper::copyRange($this->_scanSource, $this->_scanOffset, $this->_scanLength, $target);
			}
			return $written + TStreamHelper::copyToStream(TStream::fromString($this->_scan), $target);
		});
	}

	/**
	 * Reassembles the extended-XMP segments and merges their properties into the main
	 * packet, so a packet that outgrew one segment reads back as a single XMP.  Each
	 * segment carries the 32-character digest of the whole extended packet, its total
	 * length, and this chunk's offset.
	 *
	 * Only the packet the main one names in `xmpNote:HasExtendedXMP` is its extension, and
	 * only when every byte of it arrived (XMP Part 3, 1.1.3.1).  Any other is what an editor
	 * that rewrote the main packet left behind, so it is not read, and a rewrite drops it.
	 * The digest is matched as a name and not recomputed from the text: writers in the wild
	 * name their packets with digests of something else, and refusing those would lose
	 * metadata that every other reader accepts.
	 * @param string[] $payloads The extension payloads (identifier already stripped).
	 */
	protected function mergeExtendedXmp(array $payloads): void
	{
		$main = $this->getXMP();
		$wanted = $main?->getProperty(TXMP::NS_NOTE, 'HasExtendedXMP');
		if (!is_string($wanted)) {
			return;
		}
		$parts = [];
		$total = null;
		foreach ($payloads as $payload) {
			if (strlen($payload) < 40 || substr($payload, 0, 32) !== $wanted) {
				continue;
			}
			['total' => $total, 'offset' => $offset] = unpack('Ntotal/Noffset', substr($payload, 32, 8));
			$parts[$offset] = substr($payload, 40);
		}
		ksort($parts);
		$text = implode('', $parts);
		$extended = strlen($text) === $total ? static::XmpClass::parse($text) : false;
		if ($extended === false) {
			return;
		}
		$this->_extendedXmpDigestMatches = strtoupper(md5($text)) === strtoupper($wanted);
		$read = [(string) $this->getXmpText()];
		foreach ($payloads as $payload) {
			if (strlen($payload) >= 40 && substr($payload, 0, 32) === $wanted) {
				$read[] = $payload;
			}
		}
		$main->merge($extended);
		$main->removeProperty(TXMP::NS_NOTE, 'HasExtendedXMP');
		$this->setXmpText($main->toPacketText());
		$this->_extendedXmpAsRead = [(string) $this->getXmpText(), $read];
	}

	/**
	 * Emits the XMP packet as APP1 segments: one standard segment when it fits, or a
	 * main packet holding the extended-XMP digest plus the chunked extension segments
	 * when it does not.
	 * @return string The concatenated APP1 segments (empty when there is no XMP).
	 */
	protected function composeXmp(): string
	{
		$text = $this->getXmpText();
		if ($text === null) {
			return '';
		}
		if ($this->_extendedXmpAsRead !== null && $this->_extendedXmpAsRead[0] === $text) {
			// The packet the two were read as, unchanged: written as the main packet and
			// the extension the file had.  Composed afresh, everything went to the
			// extension, and a reader that knows only the main packet then saw none of
			// what the file had shown it.
			$out = '';
			foreach ($this->_extendedXmpAsRead[1] as $index => $payload) {
				$out .= $this->segmentBytes(self::APP1, ($index === 0 ? self::XMP_IDENTIFIER : self::XMP_EXTENSION_IDENTIFIER) . $payload);
			}
			return $out;
		}
		if (strlen($text) <= static::XMP_CHUNK_SIZE) {
			return $this->segmentBytes(self::APP1, self::XMP_IDENTIFIER . $text);
		}

		// Too large for one segment: the whole packet moves to the extension segments
		// and the main packet keeps only the digest that links them.
		$digest = strtoupper(md5($text));
		$main = static::XmpClass::blank();
		$main->setProperty(TXMP::NS_NOTE, 'HasExtendedXMP', $digest);
		$out = $this->segmentBytes(self::APP1, self::XMP_IDENTIFIER . $main->toPacketText(false));

		$total = strlen($text);
		foreach (str_split($text, static::XMP_EXTENSION_CHUNK_SIZE) as $index => $chunk) {
			$offset = $index * static::XMP_EXTENSION_CHUNK_SIZE;
			$out .= $this->segmentBytes(
				self::APP1,
				self::XMP_EXTENSION_IDENTIFIER . $digest . pack('N', $total) . pack('N', $offset) . $chunk,
			);
		}
		return $out;
	}

	/**
	 * Reassembles JUMBF boxes from APP11 segment payloads: fragments of one box share
	 * a box-instance number and are ordered by their packet-sequence number, with the
	 * length and type fields repeated in every fragment.
	 * @param string[] $payloads The APP11 payloads, in file order.
	 * @return TJUMBFBox[] The reassembled boxes.
	 */
	protected function reassembleJumbf(array $payloads): array
	{
		$instances = [];
		foreach ($payloads as $order => $payload) {
			if (strlen($payload) < 16 || !str_starts_with($payload, self::JUMBF_IDENTIFIER)) {
				continue;
			}
			$instance = unpack('n', substr($payload, 2, 2))[1];
			$sequence = unpack('N', substr($payload, 4, 4))[1];
			$instances[$instance] ??= ['order' => $order, 'header' => substr($payload, 8, 8), 'fragments' => []];
			$instances[$instance]['fragments'][$sequence] = substr($payload, 16);
		}
		uasort($instances, fn ($a, $b) => $a['order'] <=> $b['order']);

		$boxes = [];
		foreach ($instances as $instance) {
			ksort($instance['fragments']);
			$box = static::JumbfBoxClass::parse($instance['header'] . implode('', $instance['fragments']));
			if ($box !== false) {
				$boxes[] = $box;
			}
		}
		return $boxes;
	}

	/**
	 * Emits the JUMBF boxes as APP11 segments, splitting a box that outgrows one
	 * segment into sequence-numbered fragments.
	 * @return string The concatenated APP11 segments (empty when there are no boxes).
	 */
	protected function composeJumbf(): string
	{
		$out = '';
		foreach ($this->_jumbfBoxes as $index => $box) {
			$bytes = $box->toBinary();
			$header = substr($bytes, 0, 8);
			$payload = substr($bytes, 8);
			$fragments = $payload === '' ? [''] : str_split($payload, static::JUMBF_CHUNK_SIZE);
			foreach ($fragments as $sequence => $fragment) {
				$out .= $this->segmentBytes(
					self::APP11,
					self::JUMBF_IDENTIFIER . pack('n', $index + 1) . pack('N', $sequence + 1) . $header . $fragment,
				);
			}
		}
		return $out;
	}

	/**
	 * Classifies one segment (JFIF, JFXX, EXIF, XMP, Meta, Photoshop IRB/IPTC, ICC, or
	 * raw) and records it in order.  Dimensions are read separately by
	 * {@see scanDimensions()}.  Subclasses override to recognize more markers; call the
	 * parent for the default handling.
	 * @param int $marker The marker byte.
	 * @param string $payload The segment payload.
	 * @param array{icc: array<int, string>, irb: list<string>, jumbf: list<string>, xmpext: list<string>} &$chunks The accumulating multi-segment chunks.
	 */
	protected function ingestSegment(int $marker, string $payload, array &$chunks): void
	{
		if ($marker === self::APP1 && !$this->hasSegmentKind('exif') && str_starts_with($payload, TEXIF::ExifSignature)) {
			// A malformed EXIF block is kept as a raw segment so the file still round-trips.
			try {
				$exif = static::ExifClass::fromSegment($payload);
			} catch (TIOException $e) {
				$exif = false;
			}
			$this->setEXIF($exif === false ? null : $exif);
			$this->addSegment($marker, $exif === false ? 'raw' : 'exif', $exif === false ? $payload : '');
			$this->_asRead['exif'] = [$payload];
			return;
		} elseif ($marker === self::APP1 && !$this->hasSegmentKind('xmp') && str_starts_with($payload, self::XMP_IDENTIFIER)) {
			$this->setXmpText(substr($payload, strlen(self::XMP_IDENTIFIER)));
			$this->addSegment($marker, 'xmp');
			return;
		} elseif ($marker === self::APP1 && str_starts_with($payload, self::XMP_EXTENSION_IDENTIFIER)) {
			$chunks['xmpext'][] = substr($payload, strlen(self::XMP_EXTENSION_IDENTIFIER));
			return;   // reassembled after the walk, then merged into the main packet
		} elseif ($marker === self::APP3 && !$this->hasSegmentKind('meta') && str_starts_with($payload, TEXIF::MetaSignature)) {
			try {
				$meta = static::ExifClass::fromSegment($payload);
			} catch (TIOException $e) {
				$meta = false;
			}
			$this->setMeta($meta === false ? null : $meta);
			$this->addSegment($marker, $meta === false ? 'raw' : 'meta', $meta === false ? $payload : '');
			$this->_asRead['meta'] = [$payload];
			return;
		}
		if ($marker === self::APP0 && !$this->hasSegmentKind('jfif') && TJFIF::isJFIF($payload)) {
			$jfif = static::JfifClass::parse($payload);
			$this->setJFIF($jfif === false ? null : $jfif);
			$this->addSegment($marker, 'jfif');
			return;
		} elseif ($marker === self::APP0 && !$this->hasSegmentKind('jfxx') && TJFXX::isJFXX($payload)) {
			$jfxx = static::JfxxClass::parse($payload);
			$this->setJFXX($jfxx === false ? null : $jfxx);
			$this->addSegment($marker, 'jfxx');
			return;
		} elseif ($marker === self::APP11 && str_starts_with($payload, self::JUMBF_IDENTIFIER)) {
			$chunks['jumbf'][] = $payload;
			if (!$this->hasSegmentKind('jumbf')) {
				$this->addSegment($marker, 'jumbf');
			}
			return;
		} elseif ($marker === self::APP12 && !$this->hasSegmentKind('pictureinfo') && TPictureInfo::isPictureInfo($payload)) {
			$info = static::PictureInfoClass::parse($payload);
			$this->setPictureInfo($info === false ? null : $info);
			$this->addSegment($marker, $info === false ? 'raw' : 'pictureinfo', $info === false ? $payload : '');
			return;
		} elseif ($marker === self::APP13 && str_starts_with($payload, TPhotoshopIRB::Signature)) {
			$chunks['irb'][] = $payload;
			if (!$this->hasSegmentKind('irb')) {
				$this->addSegment($marker, 'irb');
			}
			return;
		} elseif ($marker === self::APP13 && !$this->hasSegmentKind('iptc') && $this->isIptc($payload)) {
			$segment = $payload;   // reading narrows the payload to the datasets
			$iptc = static::IptcClass::parse($payload);
			$this->setIptcDirect($iptc === false ? null : $iptc);
			$this->addSegment($marker, 'iptc', $segment);   // kept, should a Photoshop block prove to hold the set
			return;
		} elseif ($marker === self::APP2 && strlen($payload) > 14 && str_starts_with($payload, static::ICC_IDENTIFIER)) {
			$chunks['icc'][ord($payload[12])] = substr($payload, 14);
			$this->_asRead['icc'][] = $payload;
			if (!$this->hasSegmentKind('icc')) {
				$this->addSegment($marker, 'icc');
			}
			return;
		}
		$this->addSegment($marker, 'raw', $payload);
	}

	/**
	 * Scans the whole file for the image dimensions, crossing every frame.  It reads each
	 * start-of-frame and the hierarchical DHP header, skipping the entropy-coded data
	 * after each scan, and locks the first non-zero height (with its width).  A frame may
	 * declare a height of 0, deferring the true number of lines to a DNL marker that
	 * appears after a scan; the DNL is read as the fallback.
	 * @param string $bytes The full JPEG bytes.
	 */
	protected function scanDimensions(string $bytes): void
	{
		$len = strlen($bytes);
		$i = 2;
		while ($i + 1 < $len) {
			if (ord($bytes[$i]) !== self::MARKER_PREFIX) {
				$i++;
				continue;
			}
			$marker = ord($bytes[$i + 1]);
			if ($marker === self::EOI) {
				break;
			}
			if ($marker === self::MARKER_PREFIX) {
				$i++;   // a fill byte before a marker
				continue;
			}
			if (!self::markerHasLength($marker)) {
				$i += 2;
				continue;
			}
			if ($i + 3 >= $len) {
				break;
			}
			$segLen = (ord($bytes[$i + 2]) << 8) | ord($bytes[$i + 3]);
			if ($segLen < 2) {
				break;   // not a segment; the walk that follows refuses the file
			}
			if (self::isStartOfFrameMarker($marker) || $marker === self::DHP) {
				$this->readStartOfFrame(substr($bytes, $i + 4, $segLen - 2));
			} elseif ($marker === self::DNL) {
				$this->readDefineNumberOfLines(substr($bytes, $i + 4, $segLen - 2));
			}
			$i += 2 + $segLen;
			if ($marker === self::SOS) {
				$i = $this->skipEntropyData($bytes, $i);
			}
		}
	}

	/**
	 * Advances past entropy-coded scan data to the next real marker.  Stuffed 0xFF 0x00
	 * bytes and restart markers (RST0-RST7) are part of the scan, not boundaries.
	 * @param string $bytes The full JPEG bytes.
	 * @param int $i The offset just past the start-of-scan header.
	 * @return int The offset of the next marker, or the end of the data.
	 */
	protected function skipEntropyData(string $bytes, int $i): int
	{
		$len = strlen($bytes);
		while ($i + 1 < $len) {
			if (ord($bytes[$i]) === self::MARKER_PREFIX) {
				$next = ord($bytes[$i + 1]);
				if ($next !== 0x00 && !($next >= self::RST0 && $next <= self::RST7)) {
					return $i;
				}
			}
			$i++;
		}
		return $len;
	}

	/**
	 * Reads the height and width from a start-of-frame (or DHP) payload, keeping the
	 * first non-zero height.  Layout: precision (1), height (2), width (2).
	 * @param string $payload The SOFn/DHP segment payload.
	 */
	protected function readStartOfFrame(string $payload): void
	{
		$height = $this->getHeightDirect();
		if (($height === null || $height === 0) && strlen($payload) >= 5) {
			$this->setHeightDirect((ord($payload[1]) << 8) | ord($payload[2]));
			$this->setWidthDirect((ord($payload[3]) << 8) | ord($payload[4]));
		}
	}

	/**
	 * Resolves a deferred height from a DNL (Define Number of Lines) payload, when a
	 * start-of-frame declared a height of 0.  Layout: number of lines (2).
	 * @param string $payload The DNL segment payload.
	 */
	protected function readDefineNumberOfLines(string $payload): void
	{
		$height = $this->getHeightDirect();
		if (($height === null || $height === 0) && strlen($payload) >= 2) {
			$this->setHeightDirect((ord($payload[0]) << 8) | ord($payload[1]));
		}
	}

	/**
	 * Indicates whether an APP13 payload carries an IPTC resource.
	 * @param string $payload The APP13 segment payload.
	 * @return bool Whether the payload is a Photoshop IPTC block.
	 */
	protected function isIptc(string $payload): bool
	{
		$copy = $payload;
		$length = TPhotoshop8BIM::iptcDecode($copy);
		return $length !== false && $length !== null;
	}

	/**
	 * Rebuilds the JPEG, regenerating the JFIF/JFXX/IPTC/ICC segments and preserving the scan.
	 * @return string The composed JPEG bytes.
	 */
	protected function compose(): string
	{
		$out = $this->markerBytes(self::SOI);
		$out .= $this->composeInjectedHead();
		$iccEmitted = false;
		$index = null;
		foreach ($this->getSegments() as $segment) {
			if ($index === null && $this->_mpOrigin !== null && $this->isMultiPictureIndex($segment)) {
				$index = strlen($out) + 4;   // past the marker and the length, where the payload begins
			}
			$out .= $this->composeSegment($segment, $iccEmitted);
		}
		$scan = $this->getScanDirect();
		if ($index !== null) {
			// The index states where each further image lies from its own header, and how
			// long the first image is: both move when a segment before the scan changes.
			$length = (int) (unpack('n', substr($out, $index - 2, 2))[1]) - 2;
			$moved = (strlen($out) - $index - strlen(self::MPF_IDENTIFIER)) - $this->_mpOrigin;
			$grown = strlen($out) + $this->endOfImage($scan) - $this->_mpFirstLength;
			$out = substr_replace($out, $this->shiftMultiPictureIndex(substr($out, $index, $length), $moved, $grown), $index, $length);
		}
		return $out . $scan;
	}

	//
	// ─── The further images of a Multi-Picture file ──────────────────────────
	//

	/**
	 * Indicates whether a segment is the index of a Multi-Picture file: the APP2 segment
	 * that lists the images after the first.
	 * @param array{marker: int, kind: string, payload: string} $segment The segment.
	 * @return bool Whether it is one.
	 */
	protected function isMultiPictureIndex(array $segment): bool
	{
		return $segment['marker'] === self::APP2 && $segment['kind'] === 'raw' && str_starts_with($segment['payload'], self::MPF_IDENTIFIER);
	}

	/**
	 * Reads the entries of a Multi-Picture index: for each image its length and how far
	 * it lies after the header of the index, which is none for the first.
	 * @param string $payload The payload of the index segment.
	 * @return ?array{big: bool, table: int, entries: array<int, array{0: int, 1: int}>} The
	 *   byte order, where the table of entries begins in the payload, and each entry's
	 *   length and offset; null when the payload holds no table that reads.
	 */
	protected function readMultiPictureIndex(string $payload): ?array
	{
		$base = strlen(self::MPF_IDENTIFIER);
		$header = substr($payload, $base, 4);
		if ($header !== "II*\0" && $header !== "MM\0*") {
			return null;
		}
		$big = $header === "MM\0*";
		$long = $big ? 'N' : 'V';
		$short = $big ? 'n' : 'v';
		$number = static fn (string $format, int $at): int => (int) (unpack($format, str_pad(substr($payload, $at, 4), 4, "\0"))[1]);
		$directory = $base + $number($long, $base + 4);
		$count = $number($short, $directory);
		for ($field = $directory + 2; $count > 0 && $field + 12 <= strlen($payload); $field += 12, $count--) {
			if ($number($short, $field) !== 0xB002) {
				continue;
			}
			$table = $base + $number($long, $field + 8);
			$images = intdiv($number($long, $field + 4), 16);
			if ($images < 1 || $table + 16 * $images > strlen($payload)) {
				return null;
			}
			$entries = [];
			for ($image = 0; $image < $images; $image++) {
				$entries[] = [$number($long, $table + 16 * $image + 4), $number($long, $table + 16 * $image + 8)];
			}
			return ['big' => $big, 'table' => $table, 'entries' => $entries];
		}
		return null;
	}

	/**
	 * Writes the entries of a Multi-Picture index back into its payload.
	 * @param string $payload The payload of the index segment.
	 * @param array{big: bool, table: int, entries: array<int, array{0: int, 1: int}>} $index The index, as read.
	 * @return string The payload, each entry's length and offset replaced.
	 */
	protected function writeMultiPictureIndex(string $payload, array $index): string
	{
		foreach ($index['entries'] as $image => [$length, $offset]) {
			$payload = substr_replace($payload, pack($index['big'] ? 'NN' : 'VV', $length, $offset), $index['table'] + 16 * $image + 4, 8);
		}
		return $payload;
	}

	/**
	 * Corrects a Multi-Picture index for a first image that is written differently from
	 * the way it was read.
	 * @param string $payload The payload of the index segment.
	 * @param int $moved How much further after the header of the index the scan begins.
	 * @param int $grown How much longer the first image is.
	 * @return string The payload: the same bytes when neither changed, or it holds no table.
	 */
	protected function shiftMultiPictureIndex(string $payload, int $moved, int $grown): string
	{
		$index = $this->readMultiPictureIndex($payload);
		if ($index === null || ($moved === 0 && $grown === 0)) {
			return $payload;
		}
		foreach ($index['entries'] as $image => [$length, $offset]) {
			$index['entries'][$image] = $offset === 0 ? [$length + $grown, 0] : [$length, $offset + $moved];
		}
		return $this->writeMultiPictureIndex($payload, $index);
	}

	/**
	 * Finds the images a Multi-Picture file keeps after its first, each a whole JPEG with
	 * metadata of its own, and reads each.  They are read only where the index accounts
	 * for all of them: every entry lies after the end of the first image, within the
	 * file, apart from every other, and reads as a JPEG.  An index that does not is left
	 * alone, and what follows the first image is then data that is not read.  Entries that
	 * share bytes are no account of the file: an entry costs sixteen bytes, and a thousand
	 * naming one image were each read as an image of their own and each written out.
	 * @return ?array{segment: int, index: array{big: bool, table: int, entries: array<int, array{0: int, 1: int}>}, images: array<int, array{0: int, 1: int, 2: static}>}
	 *   The place of the index among the segments, the index, and for each further image,
	 *   by its number in the index: where it begins in the scan, its length, and the image.
	 *   Null when there is no index, or it does not account for its images.
	 */
	protected function findMultiPictureImages(): ?array
	{
		if ($this->_mpOrigin === null) {
			return null;
		}
		foreach ($this->getSegmentsDirect() as $place => $segment) {
			if (!$this->isMultiPictureIndex($segment)) {
				continue;
			}
			$index = $this->readMultiPictureIndex($segment['payload']);
			$scan = $this->getScanDirect();
			$places = [];
			foreach ($index['entries'] ?? [] as $image => [$length, $offset]) {
				if ($offset !== 0) {   // zero is the first image, which is this one
					$places[$image] = [$offset - $this->_mpOrigin, $length];
				}
			}
			$ordered = $places;
			uasort($ordered, static fn (array $one, array $other): int => $one[0] <=> $other[0]);
			$end = $this->endOfImage($scan);
			foreach ($ordered as [$start, $length]) {
				if ($start < $end || $length < 4 || $start + $length > strlen($scan)) {
					return null;
				}
				$end = $start + $length;
			}
			$images = [];
			foreach ($places as $image => [$start, $length]) {
				try {
					$picture = static::fromString(substr($scan, $start, $length));
				} catch (TIOException $e) {
					return null;
				}
				$picture->_mpOrigin = null;   // an image inside an image is not looked for
				$images[$image] = [$start, $length, $picture];
			}
			return $images === [] ? null : ['segment' => $place, 'index' => $index, 'images' => $images];
		}
		return null;
	}

	/**
	 * Puts the further images of a Multi-Picture file back after the first, in the order
	 * they lay in, and makes the index say where each now is.
	 * @param array{segment: int, index: array{big: bool, table: int, entries: array<int, array{0: int, 1: int}>}, images: array<int, array{0: int, 1: int, 2: static}>} $found
	 *   The images, as {@see findMultiPictureImages()} gave them.
	 * @param array<int, string> $bytes The bytes to write for an image, by its number;
	 *   the others are written as they lie.
	 * @param bool $between Whether to keep the bytes around the images that are none of them.
	 */
	protected function writeMultiPictureImages(array $found, array $bytes, bool $between): void
	{
		$scan = $this->getScanDirect();
		$images = $found['images'];
		uasort($images, static fn (array $one, array $other): int => $one[0] <=> $other[0]);
		$at = $this->endOfImage($scan);
		$out = substr($scan, 0, $at);
		foreach ($images as $image => [$start, $length]) {
			$out .= $between ? substr($scan, $at, max(0, $start - $at)) : '';
			$data = $bytes[$image] ?? substr($scan, $start, $length);
			$found['index']['entries'][$image] = [strlen($data), strlen($out) + $this->_mpOrigin];
			$out .= $data;
			$at = max($at, $start + $length);
		}
		$out .= $between ? substr($scan, $at) : '';
		$segments = $this->getSegmentsDirect();
		$segments[$found['segment']]['payload'] = $this->writeMultiPictureIndex($segments[$found['segment']]['payload'], $found['index']);
		$this->setSegmentsDirect($segments);
		$this->setScanDirect($out);
	}

	/**
	 * Removes identifying information from the further images of a Multi-Picture file,
	 * each cleaned as the JPEG it is and written back where it lay.
	 * @param int $types The {@see PrivacyCategory} flags to remove.
	 * @return int What was removed from them, counted as each image counts it.
	 */
	protected function clearMultiPictureImages(int $types): int
	{
		$found = $this->findMultiPictureImages();
		$removed = 0;
		$bytes = [];
		foreach ($found['images'] ?? [] as $image => [, , $picture]) {
			$count = $picture->clearPrivateData($types);
			if ($count > 0) {
				$bytes[$image] = $picture->toBinary();
				$removed += $count;
			}
		}
		if ($found !== null && $bytes !== []) {
			$this->writeMultiPictureImages($found, $bytes, true);
		}
		return $removed;
	}

	/**
	 * Reports what the file holds unread, with what each further image of a
	 * Multi-Picture file reports of its own, under the number the index gives it.
	 * @param int $types The {@see TPrivacyCategory::Unread} kinds to report. Default all three.
	 * @return array<string, string> What is unread, by name.
	 */
	public function getUnreadData(int $types = TPrivacyCategory::Unread): array
	{
		$unread = parent::getUnreadData($types);
		foreach ($this->findMultiPictureImages()['images'] ?? [] as $image => [, , $picture]) {
			foreach ($picture->getUnreadData($types) as $name => $what) {
				$unread[sprintf('image %d: %s', $image + 1, $name)] = $what;
			}
		}
		return $unread;
	}

	/**
	 * Emits the bytes for one parsed segment, regenerating metadata kinds from their
	 * current objects.  Subclasses override to emit additional kinds.
	 * @param array{marker: int, kind: string, payload: string} $segment The segment.
	 * @param bool &$iccEmitted Whether the (possibly multi-chunk) ICC profile was already emitted.
	 * @return string The segment bytes (may be empty when the metadata was dropped).
	 */
	protected function composeSegment(array $segment, bool &$iccEmitted): string
	{
		switch ($segment['kind']) {
			case 'exif':
				return $this->getEXIF() === null ? '' : $this->segmentBytes(self::APP1, $this->blockAsReadOr('exif', $this->getEXIF()));
			case 'xmp':
				return $this->composeXmp();
			case 'meta':
				return $this->getMeta() === null ? '' : $this->segmentBytes(self::APP3, $this->blockAsReadOr('meta', $this->getMeta()));
			case 'jumbf':
				return $this->composeJumbf();
			case 'pictureinfo':
				return $this->getPictureInfo() === null ? '' : $this->segmentBytes(self::APP12, $this->getPictureInfo()->toBinary());
			case 'jfif':
				return $this->getJFIF() === null ? '' : $this->segmentBytes(self::APP0, $this->getJFIF()->toBinary());
			case 'jfxx':
				if ($this->getJFXX() !== null && ($bin = $this->getJFXX()->toBinary()) !== false) {
					return $this->segmentBytes(self::APP0, $bin);
				}
				return '';
			case 'iptc':
				// A Photoshop block carries the set where the file has one: written here
				// as well, the two would read back as one block holding it twice.
				return $this->getIptcDirect() === null || $this->getPhotoshopIRB() !== null ? '' : $this->segmentBytes(self::APP13, $this->getIptcDirect()->toBinary(true));
			case 'irb':
				return $this->composeIrb();
			case 'icc':
				if (!$iccEmitted && $this->getICCProfileDirect() !== null) {
					$iccEmitted = true;
					return $this->composeICC($this->getICCProfileDirect());
				}
				return '';
			case 'fill':
				return $segment['payload'];   // the fill bytes before a marker, as they were read
			default:
				return $this->segmentBytes($segment['marker'], $segment['payload']);
		}
	}

	/**
	 * Emits JFIF/JFXX/IPTC/ICC segments that were newly set on an image that lacked them.
	 * @return string The injected segment bytes (possibly empty).
	 */
	protected function composeInjectedHead(): string
	{
		$head = '';
		if ($this->getEXIF() !== null && !$this->hasSegmentKind('exif')) {
			$head .= $this->segmentBytes(self::APP1, $this->getEXIF()->toSegment());
		}
		if ($this->getXmpText() !== null && !$this->hasSegmentKind('xmp')) {
			$head .= $this->composeXmp();
		}
		if ($this->getMeta() !== null && !$this->hasSegmentKind('meta')) {
			$head .= $this->segmentBytes(self::APP3, $this->getMeta()->toSegment());
		}
		if ($this->_jumbfBoxes !== [] && !$this->hasSegmentKind('jumbf')) {
			$head .= $this->composeJumbf();   // APP11 follows APP1 and APP2
		}
		if ($this->getPictureInfo() !== null && !$this->hasSegmentKind('pictureinfo')) {
			$head .= $this->segmentBytes(self::APP12, $this->getPictureInfo()->toBinary());
		}
		if ($this->getJFIF() !== null && !$this->hasSegmentKind('jfif')) {
			$head .= $this->segmentBytes(self::APP0, $this->getJFIF()->toBinary());
		}
		if ($this->getJFXX() !== null && !$this->hasSegmentKind('jfxx') && ($bin = $this->getJFXX()->toBinary()) !== false) {
			$head .= $this->segmentBytes(self::APP0, $bin);
		}
		if ($this->getPhotoshopIRB() !== null && !$this->hasSegmentKind('irb')) {
			$head .= $this->composeIrb();
		}
		if ($this->getIptcDirect() !== null && $this->getPhotoshopIRB() === null && !$this->hasSegmentKind('iptc')) {
			$head .= $this->segmentBytes(self::APP13, $this->getIptcDirect()->toBinary(true));
		}
		if ($this->getICCProfileDirect() !== null && !$this->hasSegmentKind('icc')) {
			$head .= $this->composeICC($this->getICCProfileDirect());
		}
		return $head;
	}

	/**
	 * Emits the Photoshop IRB as chunked APP13 segments, syncing the live IPTC record
	 * set into resource 0x0404 first.
	 * @return string The concatenated APP13 segments (empty when the IRB was dropped).
	 */
	protected function composeIrb(): string
	{
		$irb = $this->getPhotoshopIRB();
		if ($irb === null) {
			return '';
		}
		// The file's record set goes into the block -- and a resource that did not read as
		// one stays where it is: there being no set to write is then no reason to remove it.
		$iptc = $this->getIptcDirect();
		if ($iptc !== null || !$irb->getHasUnreadIptc()) {
			$irb->setIPTC($iptc);
		}
		// Read again from the segments it came in, the block composes to nothing when it
		// does not read and to its own segments otherwise.
		$recompose = static fn (array $read): array => array_merge([], ...array_map(
			static fn (TPhotoshopIRB $block): array => $block->toSegments(),
			array_filter([static::IrbClass::parse(static::IrbClass::joinSegments($read))]),
		));
		$out = '';
		foreach ($this->asReadOr('irb', $irb->toSegments(), $recompose) as $payload) {
			$out .= $this->segmentBytes(self::APP13, $payload);
		}
		return $out;
	}

	/**
	 * Returns the payloads to write for a carrier: the ones it was read from, where it
	 * still composes to what those compose to.  A carrier that was only read is then
	 * written as it was, and not laid out afresh the way this library would lay it out;
	 * one that was changed in any way composes differently, and is written as composed.
	 * @param string $kind The kind of segment the carrier is held in.
	 * @param string[] $composed The payloads the carrier composes to now.
	 * @param callable $recompose Reads the payloads the carrier was read from and composes them.
	 * @return string[] The payloads to write.
	 */
	protected function asReadOr(string $kind, array $composed, callable $recompose): array
	{
		$read = $this->_asRead[$kind] ?? [];
		if ($read === [] || $read === $composed) {
			return $composed;
		}
		return $recompose($read) === $composed ? $read : $composed;
	}

	/**
	 * Returns the payload to write for an Exif or Meta block: the one it was read from
	 * where it still composes to what that composes to ({@see asReadOr()}) -- unless bytes
	 * of it that no field owns were asked to go, which the payload as read holds still.
	 * @param string $kind `exif` or `meta`.
	 * @param TEXIF $block The block.
	 * @return string The payload to write.
	 */
	protected function blockAsReadOr(string $kind, TEXIF $block): string
	{
		$composed = $block->toSegment();
		return $block->getTiff()->getDropsUnowned() ? $composed : $this->asReadOr($kind, [$composed], $this->recomposeExif(...))[0];
	}

	/**
	 * Reads an Exif or Meta segment again and composes it, for {@see asReadOr()}.
	 * @param string[] $read The payload the block was read from.
	 * @return string[] The payload it composes to.
	 */
	protected function recomposeExif(array $read): array
	{
		$signature = substr($read[0], 0, strlen(TEXIF::ExifSignature));
		$exif = static::ExifClass::fromTiffString(substr($read[0], strlen($signature)));
		$exif->setSignature($signature);
		return [$exif->toSegment()];
	}

	/**
	 * Splits an ICC profile into APP2 segments.
	 * @param string $profile The ICC profile bytes.
	 * @return string The concatenated APP2 ICC segments.
	 */
	protected function composeICC(string $profile): string
	{
		// Split into segments of the library's size, a profile that was only read
		// differs from the way it came in by nothing but where it is cut.
		$split = static function (string $profile): array {
			$chunks = str_split($profile, static::ICC_CHUNK_SIZE);
			if (count($chunks) > self::MaxIccSegments) {
				// One more and the count wraps to zero: a profile no reader can put together.
				throw new TIOException('jpeg_icc_too_long', self::MaxIccSegments * static::ICC_CHUNK_SIZE, self::MaxIccSegments, strlen($profile));
			}
			return array_map(static fn (int $index): string => static::ICC_IDENTIFIER . chr($index + 1) . chr(count($chunks)) . $chunks[$index], array_keys($chunks));
		};
		$join = static function (array $read): string {
			$chunks = [];
			foreach ($read as $payload) {
				$chunks[ord($payload[12])] = substr($payload, 14);
			}
			ksort($chunks);
			return implode('', $chunks);
		};
		$out = '';
		foreach ($this->asReadOr('icc', $split($profile), static fn (array $read): array => $split($join($read))) as $payload) {
			$out .= $this->segmentBytes(self::APP2, $payload);
		}
		return $out;
	}

	/**
	 * Builds one marker segment from its marker byte and payload (marker, length, payload).
	 * @param int $marker The marker byte.
	 * @param string $payload The segment payload.
	 * @throws TIOException When the payload is longer than a segment's sixteen-bit
	 *   length can state: written anyway, the length would wrap and every byte after it
	 *   would be read as something else.
	 * @return string The segment bytes.
	 */
	protected function segmentBytes(int $marker, string $payload): string
	{
		if (strlen($payload) > self::MaxSegmentPayload) {
			throw new TIOException('jpeg_segment_too_long', self::MaxSegmentPayload, strlen($payload));
		}
		return $this->markerBytes($marker) . pack('n', strlen($payload) + 2) . $payload;
	}

	/**
	 * Returns the two raw bytes of a marker (0xFF then the marker byte).
	 * @param int $marker The marker byte.
	 * @return string The two-byte marker.
	 */
	protected function markerBytes(int $marker): string
	{
		return chr(self::MARKER_PREFIX) . chr($marker);
	}
}
