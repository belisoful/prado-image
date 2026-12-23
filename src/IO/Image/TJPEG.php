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
use Prado\Exceptions\TInvalidDataValueException;
use Prado\Exceptions\TIOException;
use Prado\IO\Image\Meta\TEXIF;
use Prado\IO\Image\Meta\TIPTC;
use Prado\IO\Image\Meta\TJFIF;
use Prado\IO\Image\Meta\TJFXX;
use Prado\IO\Image\Meta\JUMBF\TJUMBFBox;
use Prado\IO\Image\Meta\TPictureInfo;
use Prado\IO\Image\Meta\TXMP;
use Prado\IO\Image\TIFF\TTIFFDataType;
use Prado\IO\TStream;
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
 * Every byte between the start of the image and its scan is recorded where it lay: a
 * segment, the fill bytes before a marker, or bytes between two segments that belong to
 * neither.  Each record keeps its place in the bytes that were read, and whatever is as
 * it was read is written from there: a file that was only read is written byte for
 * byte, and a carrier that was not changed is written as the segments it came in, not
 * laid out afresh.  The scan is a list of runs -- a place in those bytes, a range left
 * in the source of a lazy read, or bytes held here -- so it is never copied to be
 * written and never read whole to be looked through ({@see scanInfo()}).  The reader of
 * a whole file and the lazy one ({@see fromStreamLazy()}) share one walk of the
 * segments, and agree on every file.
 *
 * Every JPEG marker is a named byte constant (see the {@see SOF0}/{@see APP0}/{@see COM}
 * family).  {@see markerName()}, {@see markerHasLength()}, and
 * {@see isStartOfFrameMarker()} classify them.  The parse/compose pipeline runs through
 * protected hooks ({@see ingestSegment()}, {@see finalizeParsedChunks()},
 * {@see readStartOfFrame()}, {@see isAsRead()}, {@see composeSegment()},
 * {@see segmentBytes()}) so a subclass can handle additional markers without
 * reimplementing the walk.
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

	// JPEG-LS (ITU-T T.87), under markers ISO 10918-1 reserves for extensions.
	public const SOF55 = 0xF7; // start of a JPEG-LS frame
	public const LSE = 0xF8;   // JPEG-LS preset parameters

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

	/** The most JUMBF boxes a JPEG holds: each is numbered in two bytes, from one. */
	public const MaxJumbfBoxes = 0xFFFF;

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

	/**
	 * @var array<string, string> The identifiers other tools open an APP1 segment with for
	 *   a carrier this class reads under the standard's own, with the kind of carrier each
	 *   is the form of: an Exif block whose identifier is in the other case, or ends in a
	 *   byte other than the second zero, and the XMP packet under the identifier of Adobe's
	 *   first drafts.  ExifTool reads each as the carrier, and so a scrub has to: the bytes
	 *   after the identifier are read and cleaned where they lie like a second copy, and
	 *   written back in the form they had ({@see findFurtherCopies()}); ones that do not read
	 *   as the carrier are an unread carrier ({@see classifyUnreadSegment()}).  An Exif
	 *   identifier of one zero, with the TIFF header in the place of the second, is not
	 *   among them: no reader looks for the header there, and the segment is a block of
	 *   unknown purpose.
	 */
	public const OtherCarrierIdentifiers = [
		"exif\x00\x00" => 'Exif',
		"EXIF\x00\x00" => 'Exif',
		"Exif\x00\xFF" => 'Exif',
		"XMP\x00" => 'XMP',
	];

	/** @var string The APP2 Multi-Picture Format (CIPA DC-007) index identifier. */
	public const MPF_IDENTIFIER = "MPF\x00";

	/** @var string What an APP13 segment of the older form of the Photoshop block opens with. */
	public const PS25_SIGNATURE = "Photoshop 2.5\x00";

	/**
	 * @var string The name Photoshop 2.5 also gave its APP13 segment, which ExifTool reads
	 *   as the Photoshop block, the resources {@see PS25_HEADER_BYTES} bytes after it.  It
	 *   is read as the older form ({@see olderForm()}).
	 */
	public const PS25_IDENTIFIER = 'Adobe_Photoshop2.5:';

	/** @var int The most bytes that stand between {@see PS25_IDENTIFIER} and the first resource. */
	public const PS25_HEADER_BYTES = 8;

	/** @var string The APP11 box-format identifier code (JPEG Systems). */
	public const JUMBF_IDENTIFIER = 'JP';

	/**
	 * @var int The maximum JUMBF box-payload bytes per APP11 segment: the 65533-byte
	 *   segment payload less the 'JP', instance, sequence, LBox, and TBox fields.
	 */
	protected const JUMBF_CHUNK_SIZE = 65517;

	/** @var int How much of a stream a lazy read takes at a time while it looks for the scan. */
	protected const HeadBlockSize = 0x10000;

	/**
	 * @var int The class of Multi-Picture image types that are a rendering of the first
	 *   image for a monitor: `Large Thumbnail (VGA equivalent)` (0x010001) and `(full HD
	 *   equivalent)` (0x010002).  The low sixteen bits of the type are the kind within it.
	 */
	public const MpTypeLargeThumbnail = 0x010000;

	/**
	 * @var int The part of a Multi-Picture entry's attribute that is the class of its
	 *   image's type: the attribute holds flags and the format of the image above the type.
	 */
	public const MpTypeClassMask = 0xFF0000;

	/** @var array<int, int> The bytes one value of each TIFF field type takes, which the fields of a Multi-Picture index are stored in. */
	protected const MultiPictureTypeSizes = [1 => 1, 2 => 1, 3 => 2, 4 => 4, 5 => 8, 6 => 1, 7 => 1, 8 => 2, 9 => 4, 10 => 8, 11 => 4, 12 => 8];

	/** @var int The tag of the Multi-Picture index that lists a unique identifier for each image. */
	public const MpImageUidListTag = 0xB003;

	/** @var int The tag of the Multi-Picture index that holds the entries. */
	public const MpEntryTag = 0xB002;

	/** @var int The tag of the Multi-Picture index that states how many images there are. */
	public const MpNumberOfImagesTag = 0xB001;

	/**
	 * @var array<int, ?int> The fields a Multi-Picture index and its attribute directory
	 *   define (CIPA DC-007), each with the most bytes its value takes: null for the table
	 *   of entries, whose length is the number of images.  Every one but the list of image
	 *   identifiers ({@see MpImageUidListTag}) is a number that describes the pictures, and
	 *   is kept by a scrub; a field not named here, or one longer than its definition, is
	 *   of no known purpose.
	 */
	public const MultiPictureTags = [
		0xB000 => 4,      // MPFVersion
		0xB001 => 4,      // NumberOfImages
		0xB002 => null,   // MPEntry
		0xB004 => 4,      // TotalFrames
		0xB101 => 4,      // MPIndividualNum
		0xB201 => 4,      // PanOrientation
		0xB202 => 8,      // PanOverlapH
		0xB203 => 8,      // PanOverlapV
		0xB204 => 4,      // BaseViewpointNum
		0xB205 => 8,      // ConvergenceAngle
		0xB206 => 8,      // BaselineLength
		0xB207 => 8,      // VerticalDivergence
		0xB208 => 8,      // AxisDistanceX
		0xB209 => 8,      // AxisDistanceY
		0xB20A => 8,      // AxisDistanceZ
		0xB20B => 8,      // YawAngle
		0xB20C => 8,      // PitchAngle
		0xB20D => 8,      // RollAngle
	];

	/**
	 * @var string[] The types of the boxes JPEG XT (ISO/IEC 18477-3) keeps in APP11
	 *   segments, in the framing JUMBF shares: the residual and refinement data of a
	 *   picture of more than eight bits, its alpha channel, and how the layers are merged.
	 *   They are the picture's, read by a decoder of that standard, and stay through a
	 *   scrub; a box of a type not named here, that is no JUMBF box either, is of no known
	 *   purpose.
	 */
	public const XtBoxTypes = ['SPEC', 'RESI', 'FINE', 'RFIN', 'ASPC', 'ARES', 'AFIN', 'ARRF', 'TONE', 'FTON', 'CURV', 'MTRX', 'FTRX', 'LCHK'];

	/**
	 * The most a scan header holds of what says which tables the scan is decoded with: the
	 * count of its components, two bytes for each of the four it may have, and the three
	 * bytes that say which part of the spectrum it is and how fine.
	 */
	protected const ScanHeaderLength = 12;

	/** @var string The name a report gives the bytes that lie between two segments and belong to neither. */
	protected const UnreadGaps = 'bytes between the segments';

	/** @var string The name a report gives what a segment holds past the end of its definition. */
	protected const UnreadTails = 'bytes past the end of a segment';

	/** @var string The name a report gives the headers that end before what they state and that the picture is read without. */
	protected const UnreadHeaders = 'headers cut short';

	/** @var string The name a report gives the tables no part of the picture is decoded with. */
	protected const UnreadTables = 'tables the picture does not use';

	/** @var string What a report says of a header that {@see findShortHeaders()} says goes. */
	private const ShortHeader = 'a header that ends before the components or the number it states, which no decoder of the picture needs';

	/** @var string The name a report gives the bytes of a Multi-Picture index that no field of it owns. */
	protected const UnreadIndexBytes = 'Multi-Picture index: bytes no field owns';

	/** @var string The name a report gives the fields of a Multi-Picture index its standard does not define. */
	protected const UnreadIndexFields = 'Multi-Picture index: fields of no known purpose';

	/**
	 * @var array<int, array{marker: int, kind: string, payload: string, read?: array{0: int, 1: int}}>
	 *   The ordered segments (kind: raw|fill|gap|jfif|jfxx|iptc|irb|icc|exif|meta|xmp|xmpext|jumbf|pictureinfo).
	 *   `read` is where the segment lay in {@see $_read}: the place of its marker and its
	 *   whole length, which is what is written for a segment that is as it was read.
	 */
	private array $_segments = [];

	/** @var array<string, true> The kinds of the segments in the list. */
	private array $_segmentKinds = [];

	/**
	 * @var string The bytes the segments were read from: the file when it was read whole,
	 *   and what lies before the scan when it was opened lazily.  It is never changed, so
	 *   a segment or a run of the scan that is as it was read is written from here and is
	 *   not held a second time.
	 */
	private string $_read = '';

	/** @var ?array{0: int, 1: int} Where the segment being read lies in {@see $_read}, during a parse. */
	private ?array $_reading = null;

	/** @var ?TPhotoshopIRB The parsed Photoshop image resources (APP13), or null when absent. */
	private ?TPhotoshopIRB $_irb = null;

	/** @var ?string What told the Photoshop block apart when it was read ({@see irbFingerprint()}). */
	private ?string $_irbPrint = null;

	/** @var ?string The ICC profile as it was read, which is what the segments it came in are written for. */
	private ?string $_iccAsRead = null;

	/** @var ?string What told the JUMBF boxes apart when they were read ({@see jumbfFingerprint()}). */
	private ?string $_jumbfPrint = null;

	/**
	 * @var int The JUMBF boxes that were read from the segments, at every depth.  Each is a
	 *   part of the file, counted with its segments and with what lies between its scans.
	 */
	private int $_boxParts = 0;

	/** @var int The length of the file the segments were read from, which its parts are counted in. */
	private int $_sourceLength = 0;

	/**
	 * @var array<string, true> The carriers that are composed afresh whatever they compare
	 *   to, by the kind of their segments: ones a scrub took bytes out of that the segments
	 *   as read still hold.
	 */
	private array $_fresh = [];

	/**
	 * @var ?bool Whether the extended XMP packet that was read is named by its MD5 digest,
	 *   or null when the file held none.
	 */
	private ?bool $_extendedXmpDigestMatches = null;

	/**
	 * @var bool Whether the main packet and its extension, as read, held more than the
	 *   packet they were merged into: markup of the extension that is no property, or a
	 *   copy of a property that is not read ({@see mergeExtendedXmp()}).
	 */
	private bool $_extendedXmpExcess = false;

	/**
	 * @var bool Whether the packet in hand is the one the main packet and its extension
	 *   were read as, merged.  While it is, the segments the two came in are written, and
	 *   nothing has to be compared to know it.
	 */
	private bool $_extendedXmpInHand = false;

	/**
	 * @var ?string The fingerprint ({@see xmpFingerprint()}) of the packet that was read
	 *   with its extension, taken when another packet was set in its place, or null while
	 *   none was.  A packet set later that has it is that packet again.  The text itself is
	 *   not kept: beside a packet that was changed it was a second packet held, as long as
	 *   the file.
	 */
	private ?string $_extendedXmpPrint = null;

	/** @var ?string The fingerprint of the packet as it now is, or null until it is asked for; a new packet has none. */
	private ?string $_xmpPrint = null;

	/**
	 * @var array<int, array{0: int, 1: int}|string|TSourceRange> The scan, from the SOS marker
	 *   to the end, as the runs it is made of in order: a place and a length in
	 *   {@see $_read}, a range left in the source of a lazy read, or bytes held here.
	 */
	private array $_scan = [];

	/** @var ?array{end: int, ended: bool, cut: ?int, length: int, parts: array<int, array{0: int, 1: int, 2: int, 3: int, 4: bool}>, frames: array<int, array{0: int, 1: string}>, scans: array<int, string>} What a walk of the scan found, until the scan changes. */
	private ?array $_scanInfo = null;

	/** @var int[] Where each run of the scan begins in it, and after them where the scan ends. */
	private array $_scanStarts = [0];

	/** @var ?array{0: ?array<string, mixed>} What a search for the further images last found, until the segments or the scan change. */
	private ?array $_pictures = null;

	/** @var ?array<int, array{0: int, 1: int}> The further images last seen to read as JPEGs, where each begins in the scan and its length, until the scan changes. */
	private ?array $_imagesRead = null;

	/** @var array<int, true> The markers of the frame headers before the scan, a JPEG-LS frame's among them. */
	private array $_frameMarkers = [];

	/** @var bool Whether the scan has yet to be asked for the dimensions the segments before it did not give. */
	private bool $_dimensionsPending = false;

	/** @var int The {@see TPrivacyCategory} flags a scrub or a report is at work with, by which it is told what goes with what. */
	private int $_types = TPrivacyCategory::All;

	/**
	 * @var ?int How far the scan begins after the header of the Multi-Picture index, or
	 *   null when the file has no index.  The index gives each further image's place from
	 *   its own header, so this is what turns that into a place in the scan; it moves with
	 *   every change to the part of the scan that is the first image.
	 */
	private ?int $_mpOrigin = null;

	/** @var int Where the header of the Multi-Picture index lay in the bytes that were read. */
	private int $_mpHeader = 0;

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
	 * Copies the carriers the file holds as objects with the file.  The bytes it was read
	 * from are never changed and are shared, as the segments that lie in them are.
	 */
	public function __clone()
	{
		parent::__clone();
		$this->_irb = $this->_irb === null ? null : clone $this->_irb;
		$this->_jfif = $this->_jfif === null ? null : clone $this->_jfif;
		$this->_jfxx = $this->_jfxx === null ? null : clone $this->_jfxx;
		$this->_exif = $this->_exif === null ? null : clone $this->_exif;
		$this->_meta = $this->_meta === null ? null : clone $this->_meta;
		$this->_pictureInfo = $this->_pictureInfo === null ? null : clone $this->_pictureInfo;
		$this->_jumbfBoxes = array_map(static fn (TJUMBFBox $box): TJUMBFBox => clone $box, $this->_jumbfBoxes);
	}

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
	 * The standalone markers (SOI, EOI, TEM, RST0-RST7) do not, and neither does the
	 * zero that follows an `FF` which is data and no marker.
	 * @param int $marker The marker byte.
	 * @return bool Whether the marker has a length-prefixed payload.
	 */
	public static function markerHasLength(int $marker): bool
	{
		if ($marker === 0x00 || $marker === self::TEM || $marker === self::SOI || $marker === self::EOI) {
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
	 * Returns the segments in file order.  Two kinds are no segment: `fill` is the `FF`
	 * bytes that stood before the marker of the segment after it, which any marker may
	 * have, and `gap` is bytes between two segments that belong to neither -- bytes that
	 * are no marker, and markers that take no segment.  Both are kept so that the file is
	 * written as it was read.  A carrier spread over several segments has one entry for
	 * each, of its kind and with no payload: the carrier is read through its accessor.  A
	 * segment that was read says where it lay in the bytes of the file, its offset and
	 * length under `read`: a list handed back to a subclass's {@see setSegmentsDirect()}
	 * keeps it, so that what was not changed is written as it was read, and the fill
	 * bytes of a segment taken out of the list are told from those of one that stays.
	 * @return array<int, array{marker: int, kind: string, payload: string, read?: array{0: int, 1: int}}> The segments.
	 */
	public function getSegments(): array
	{
		return array_map(
			static fn (array $segment): array => ['marker' => $segment['marker'], 'kind' => $segment['kind'], 'payload' => $segment['payload']]
				+ (isset($segment['read']) ? ['read' => $segment['read']] : []),
			$this->getSegmentsDirect(),
		);
	}

	/**
	 * Decodes the JPEG into a graphics-library image: the picture the file would be
	 * written with, not the bytes it was read from, which an edit to the segments a scan
	 * is decoded with leaves behind.  A file that was opened lazily is read whole for
	 * this, which is refused where what was left in its source is more than may be read
	 * whole.
	 * @param ?string $mode The {@see TImageGraphicsMode} to decode in; null for the default.
	 * @throws TIOException When the file was opened lazily and is longer than
	 *   the {@see getMaxFileSize() file ceiling}.
	 * @return false|\GdImage|\Imagick The image, or false when undecodable.
	 */
	public function getImage(?string $mode = null): false|\GdImage|\Imagick
	{
		return static::GraphicsClass::decode($this->toBinary(), $mode);
	}

	/**
	 * Replaces the pixels with a graphics-library image, keeping every metadata carrier.
	 *
	 * Unlike a metadata-only edit — which leaves the entropy-coded scan byte-identical —
	 * this **re-encodes** the image, so it costs a JPEG generation.  Only the frame and
	 * scan segments of the new encoding are taken; the parsed carriers (EXIF, XMP, IPTC,
	 * the ICC profile, the IRB, JFIF/JFXX, JUMBF, Picture Info, the comment) stay on this
	 * object and are re-emitted by {@see compose()}, so nothing needs enumerating here.
	 * An application segment that is the picture's own ({@see isPictureSegment()}: Adobe's,
	 * which says how the colors of the scan are stored, and the layers of JPEG XT) is
	 * replaced with the pixels it describes.
	 *
	 * What follows the first image stays as well -- the further images of a Multi-Picture
	 * file, a motion photo's video, anything appended -- after the new pixels, and the
	 * index is corrected for where it now lies.  It is not this method's to remove, and
	 * some of it no longer fits the picture: a preview or a gain map made from the old
	 * pixels, like the thumbnails the carriers hold.  {@see removeTrailingData()} takes
	 * all of it out, and {@see clearPrivateData()} with {@see TPrivacyCategory::Thumbnail}
	 * the previews.
	 * @param \GdImage|\Imagick $image The source image.
	 * @param int $quality The JPEG quality, from 0 to 100; one outside that is taken as
	 *   the nearer of the two. Default 75.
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
		// restart interval, the start of scan) belongs to the pixels and is swapped, and so
		// does an application segment that is the picture's own: Adobe's, which says how
		// the colors of the scan are stored, and the layers of JPEG XT.  Left in place they
		// describe the new scan, and a picture coded as YCbCr is shown as the RGB the old
		// one was.  Every other segment stays, which keeps the carriers that live as raw
		// segments — the comment, and any application segment this class does not model —
		// along with the parsed ones.
		$isFrame = static fn (array $segment): bool => $segment['kind'] === 'raw' && $segment['marker'] !== self::COM
			&& ($segment['marker'] < self::APP0 || $segment['marker'] > self::APP15 || static::isPictureSegment($segment['marker'], $segment['payload']));
		$frames = [];
		foreach ($fresh->getSegmentsDirect() as $segment) {
			if ($isFrame($segment)) {
				unset($segment['read']);   // it lay in the bytes of the new encoding, not in this file's
				$frames[] = $segment;
			}
		}
		$old = $this->scanInfo();
		$new = $fresh->scanInfo();
		$pieces = array_merge([$fresh->readScan(0, $new['end'])], $this->sliceScan($old['end'], $old['length'] - $old['end']));
		$this->setScanPieces($pieces);   // refused before anything is changed, where it would hold too much
		$this->setSegmentsDirect(array_merge(
			self::withoutSegments($this->getSegmentsDirect(), array_keys(array_filter($this->getSegmentsDirect(), $isFrame))),
			$frames,
		));
		if ($this->_mpOrigin !== null) {
			$this->_mpOrigin -= $new['end'] - $old['end'];   // the further images lie that much later in the scan
		}
		$this->_dimensionsPending = false;
		$this->setWidthDirect($fresh->getWidth());
		$this->setHeightDirect($fresh->getHeight());
		if ($this->getDeferredSize() === 0) {
			$this->setBytesDirect($this->compose());
		}
	}

	/**
	 * Creates a JPEG from a graphics-library image.
	 * @param \GdImage|\Imagick $image The source image.
	 * @param int $quality The JPEG quality, from 0 to 100; one outside that is taken as
	 *   the nearer of the two. Default 75.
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
	 * @return array<int, array{marker: int, kind: string, payload: string, read?: array{0: int, 1: int}}> The segments.
	 */
	protected function getSegmentsDirect(): array
	{
		return $this->_segments;
	}

	/**
	 * Stores the raw segment list (protected raw accessor).  Fill bytes whose segment was
	 * taken out of the list go with it where bytes that are no segment now follow them:
	 * left there, the last of them and the first of those bytes were read as a marker,
	 * which took the segments after it for its own.  Fill bytes that still stand before
	 * what followed them where they were read stay, as they were read; of a list that
	 * does not say where its records were read, no fill bytes stand before such bytes.
	 * A record keeps where it was read only where that place still holds it
	 * ({@see withPlacesThatHold()}), since it is written from there.
	 * @param array<int, array{marker: int, kind: string, payload: string, read?: array{0: int, 1: int}}> $segments The segments.
	 */
	protected function setSegmentsDirect(array $segments): void
	{
		$segments = $this->withPlacesThatHold(array_values($segments));
		foreach ($segments as $place => $segment) {
			$next = $segments[$place + 1] ?? null;
			if ($segment['kind'] === 'fill' && in_array($next['kind'] ?? null, ['fill', 'gap'], true)
				&& (!isset($segment['read'], $next['read']) || $next['read'][0] !== $segment['read'][0] + $segment['read'][1])) {
				unset($segments[$place]);
			}
		}
		$segments = array_values($segments);
		$this->_segments = $segments;
		$this->_segmentKinds = array_fill_keys(array_column($segments, 'kind'), true);
		$this->_pictures = null;
		$ls = $this->getIsJpegLs();
		$this->_frameMarkers = [];
		foreach ($segments as $segment) {
			$this->noteFrame($segment);
		}
		if ($ls !== $this->getIsJpegLs()) {
			$this->_scanInfo = null;   // its coded data is read by the other rule
		}
	}

	/**
	 * Notes the marker of a frame header among the segments before the scan.
	 * @param array{marker: int, kind: string, payload: string, read?: array{0: int, 1: int}} $segment A segment.
	 */
	private function noteFrame(array $segment): void
	{
		if ($segment['kind'] === 'raw' && (self::isStartOfFrameMarker($segment['marker']) || $segment['marker'] === self::SOF55)) {
			$this->_frameMarkers[$segment['marker']] = true;
		}
	}

	/**
	 * Tells whether the picture is coded in JPEG-LS (ITU-T T.87): its frame header is
	 * under `F7`, a marker ISO 10918-1 reserves, and no frame of ISO 10918-1 is beside
	 * it.  The frame and the preset parameters (`F8`) of such a file are its picture,
	 * which a scrub keeps, and in its coded data an `FF` followed by a byte whose high
	 * bit is clear is data and no marker.  Beside a frame of ISO 10918-1, a segment under
	 * either marker is reserved, and reported.
	 * @return bool Whether the file is JPEG-LS.
	 */
	public function getIsJpegLs(): bool
	{
		return $this->_frameMarkers === [self::SOF55 => true];
	}

	/**
	 * Takes segments out of a list, each with the fill bytes that stood before its marker:
	 * those are the segment's, and left behind they stand before whatever follows.
	 * @param array<int, array{marker: int, kind: string, payload: string, read?: array{0: int, 1: int}}> $segments The segments, as a list.
	 * @param int[] $places The places of the ones to take out, in order.
	 * @return array<int, array{marker: int, kind: string, payload: string, read?: array{0: int, 1: int}}> What is left, as a list.
	 */
	protected static function withoutSegments(array $segments, array $places): array
	{
		foreach ($places as $place) {
			unset($segments[$place]);
			if (($segments[$place - 1]['kind'] ?? null) === 'fill') {
				unset($segments[$place - 1]);
			}
		}
		return array_values($segments);
	}

	/**
	 * Keeps where each record of a list was read only where that is still so, since a
	 * record is written from that place and read from it.  Fill bytes, bytes that are no
	 * segment and a segment of any other kind keep it where the place holds them
	 * ({@see holdsPlace()}); a segment cut short by the end of the file states more than
	 * it holds, and keeps its place while it is still the last of the list.  The
	 * segments of a carrier keep theirs only where they are the places the carrier was
	 * read from, all of them, each once and in the order they were read: a carrier
	 * missing one of its segments, or given one twice or one of another, is composed
	 * whole.  A packet and the extension that was merged into it are one carrier.
	 * @param array<int, array{marker: int, kind: string, payload: string, read?: array{0: int, 1: int}}> $segments The segments, a list.
	 * @return array<int, array{marker: int, kind: string, payload: string, read?: array{0: int, 1: int}}> The segments.
	 */
	private function withPlacesThatHold(array $segments): array
	{
		$places = static function (array $list): array {
			$found = [];
			foreach ($list as $segment) {
				if (isset($segment['read']) && !in_array($segment['kind'], ['raw', 'fill', 'gap'], true)) {
					$found[$segment['kind'] === 'xmpext' ? 'xmp' : $segment['kind']][] = $segment['read'];
				}
			}
			return $found;
		};
		$was = $places($this->_segments);
		$now = $places($segments);
		$last = array_key_last($segments);
		// Each carrier's places are compared once, and not once for each of its segments:
		// a carrier of many segments was the square of their number.
		$same = [];
		foreach ($segments as $place => $segment) {
			$carrier = $segment['kind'] === 'xmpext' ? 'xmp' : $segment['kind'];
			if (isset($segment['read']) && (!$this->holdsPlace($segment, $place === $last)
				|| !($same[$carrier] ??= static::samePlaces($now[$carrier] ?? [], $was[$carrier] ?? [])))) {
				unset($segments[$place]['read']);
			}
		}
		return $segments;
	}

	/**
	 * Tells whether a carrier's segments lie where it was read from: the places of its
	 * segments in a list, against the places it was read from.
	 * @param array<int, array{0: int, 1: int}> $now The places the list gives the carrier, in order.
	 * @param array<int, array{0: int, 1: int}> $was The places it was read from, in order.
	 * @return bool Whether they are the same places, each once and in the same order.
	 */
	protected static function samePlaces(array $now, array $was): bool
	{
		return $now === $was;
	}

	/**
	 * Tells whether the place a record says it was read from holds it: the place lies in
	 * the bytes that were read, and holds fill bytes or bytes that are no segment as they
	 * are, and a segment as its marker after an `FF`, the length it holds, and for a raw
	 * segment its payload.  A segment cut short by the end of the file states more than
	 * it holds, which is the segment it was only where it ends those bytes and nothing
	 * follows it.
	 * @param array{marker: int, kind: string, payload: string, read: array{0: int, 1: int}} $segment The record.
	 * @param bool $last Whether nothing follows it.
	 * @return bool Whether it is written from the place.
	 */
	private function holdsPlace(array $segment, bool $last): bool
	{
		[$at, $size] = $segment['read'];
		$length = strlen($this->_read);
		if ($at < 0 || $size < 0 || $at + $size > $length) {
			return false;
		}
		$payload = $segment['payload'];
		if ($segment['kind'] === 'fill' || $segment['kind'] === 'gap') {
			return $size === strlen($payload) && substr_compare($this->_read, $payload, $at, $size) === 0;
		}
		if ($size < 4 || substr_compare($this->_read, "\xFF" . chr($segment['marker']), $at, 2) !== 0) {
			return false;
		}
		$stated = unpack('n', $this->_read, $at + 2)[1];
		if ($stated !== $size - 2 && !($last && $stated > $size - 2 && $at + $size === $length)) {
			return false;
		}
		return $segment['kind'] !== 'raw' || ($size === strlen($payload) + 4 && substr_compare($this->_read, $payload, $at + 4, $size - 4) === 0);
	}

	/**
	 * Appends a segment to the list (for parse-time recording and subclass hooks).
	 * @param int $marker The marker byte.
	 * @param string $kind The segment kind (raw|fill|gap, a carrier's, or a subclass kind).
	 * @param string $payload The payload (empty for the kinds a carrier is composed for).
	 * @param ?array{0: int, 1: int} $read Where the segment lay in the bytes that were
	 *   read; null for the segment a parse is reading, and for one that was not read.
	 *   Kept for fill bytes, bytes that are no segment and a raw segment, where the place
	 *   holds the record as {@see holdsPlace()} tells: a carrier's segments are where the
	 *   parse read them.
	 */
	protected function addSegment(int $marker, string $kind, string $payload = '', ?array $read = null): void
	{
		if ($read !== null && (!in_array($kind, ['raw', 'fill', 'gap'], true)
			|| !$this->holdsPlace(['marker' => $marker, 'kind' => $kind, 'payload' => $payload, 'read' => $read], false))) {
			$read = null;
		}
		$read ??= $this->_reading;
		$this->_segments[] = ['marker' => $marker, 'kind' => $kind, 'payload' => $payload] + ($read === null ? [] : ['read' => $read]);
		$this->_segmentKinds[$kind] = true;
		$this->_pictures = null;
		$this->noteFrame(end($this->_segments));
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
	 * Returns the payload a segment was read with, from the bytes it lay in.
	 * @param array{marker: int, kind: string, payload: string, read?: array{0: int, 1: int}} $segment The segment.
	 * @return string The payload: the segment's own where it was not read from anywhere.
	 */
	protected function payloadAsRead(array $segment): string
	{
		return $this->payloadPart($segment, 0);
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
	 * @throws TInvalidDataValueException When its thumbnail is larger than the format allows.
	 * @throws TIOException When it is longer than a segment holds; the JFIF the file
	 *   has is left as it is.
	 */
	public function setJFIF(?TJFIF $jfif): void
	{
		if ($jfif !== null) {
			self::assertSegmentPayload(strlen($jfif->toBinary()));
		}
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
	 * @throws TInvalidDataValueException When its thumbnail is larger than the format
	 *   allows, or is in no form a JFXX segment has: accepted, it was written as nothing.
	 * @throws TIOException When it is longer than a segment holds; the JFXX the file
	 *   has is left as it is.
	 */
	public function setJFXX(?TJFXX $jfxx): void
	{
		if ($jfxx !== null) {
			$bytes = $jfxx->toBinary();
			if ($bytes === false) {
				throw new TInvalidDataValueException('jpeg_jfxx_form_unknown', sprintf('0x%02X', $jfxx->getFormat()));
			}
			self::assertSegmentPayload(strlen($bytes));
		}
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
	 * A block is laid out to be measured: one longer than a segment holds is refused, but
	 * for the block the file was read with, which is written as the segment it came in
	 * ({@see assertBlockFits()}).  A scrub writes back what it cleaned through here, so a
	 * block that a scrub left longer than a segment holds is refused before the scrub
	 * counts it.
	 * A block under the signature of a Kodak Meta block is refused: written in the APP1
	 * segment under that signature, nothing read it back.
	 * The file holds the object it is given, but for the metadata of a TIFF file, of which
	 * it holds a copy that is a block, without the TIFF's picture ({@see TEXIF::toBlock()}).
	 * @param ?TEXIF $exif The EXIF, or null to drop it.
	 * @throws TInvalidDataValueException When the block is a Meta block ({@see TEXIF::getIsMeta()}).
	 * @throws TIOException When the block is longer than a segment holds; the block
	 *   the file has is left as it is.
	 */
	public function setEXIF(?TEXIF $exif): void
	{
		if ($exif !== null) {
			self::assertBlockSignature('exif', $exif);
			$exif = $exif->toBlock();
			$this->assertBlockFits('exif', $exif);
		}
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
	 * Sets (or clears, when null) the Kodak Meta (APP3) metadata written on {@see compose()},
	 * measured as {@see setEXIF()} measures an Exif block.  The block must be under the
	 * Meta signature ({@see TEXIF::setIsMeta()}): an Exif block, written in the APP3
	 * segment under its own, was read back by nothing.
	 * @param ?TEXIF $meta The Meta block, or null to drop it.
	 * @throws TInvalidDataValueException When the block is not under the Meta signature.
	 * @throws TIOException When the block is longer than a segment holds; the block
	 *   the file has is left as it is.
	 */
	public function setMeta(?TEXIF $meta): void
	{
		if ($meta !== null) {
			self::assertBlockSignature('meta', $meta);
			$meta = $meta->toBlock();
			$this->assertBlockFits('meta', $meta);
		}
		$this->_meta = $meta;
	}

	/**
	 * Refuses a block under the signature of the other segment: a Meta block for the Exif
	 * segment, and anything but a Meta block for the Meta segment.
	 * @param string $kind `exif` or `meta`.
	 * @param TEXIF $block The block.
	 * @throws TInvalidDataValueException When the block is under the other signature.
	 */
	private static function assertBlockSignature(string $kind, TEXIF $block): void
	{
		if ($block->getIsMeta() !== ($kind === 'meta')) {
			throw new TInvalidDataValueException($kind === 'meta' ? 'jpeg_meta_signature' : 'jpeg_exif_signature');
		}
	}

	/**
	 * Refuses an Exif or Meta block that the next write could not hold in its segment: one
	 * longer laid out than a segment holds, unless it is the block the file was read with,
	 * which is written as the segment it came in ({@see isAsRead()}).
	 *
	 * The block a scrub or a correction is given back is the one the file holds, changed
	 * in place ({@see TImageFile::clearPrivateData()}, {@see TImageFile::conform()}): refused,
	 * it is read again from the segment it came in, so that the refusal leaves the file
	 * as it was and the next write writes that segment.  Left changed and refused, the
	 * file could be written by nothing.
	 * @param string $kind `exif` or `meta`.
	 * @param TEXIF $block The block.
	 * @throws TIOException When the block is longer than a segment holds.
	 */
	private function assertBlockFits(string $kind, TEXIF $block): void
	{
		$composed = $block->toSegment();
		if (strlen($composed) <= self::MaxSegmentPayload) {
			return;
		}
		$first = $this->firstAsRead($kind);
		if ($first !== null && $this->isBlockAsRead($first, $block, $composed)) {
			return;
		}
		if ($first !== null && $block === ($kind === 'exif' ? $this->_exif : $this->_meta)) {
			$read = static::ExifClass::fromSegment($this->payloadAsRead($first));
			if ($kind === 'exif') {
				$this->_exif = $read;
			} else {
				$this->_meta = $read;
			}
		}
		self::assertSegmentPayload(strlen($composed));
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
		if ($this->_extendedXmpInHand) {
			// The packet that was read with its extension goes: what tells it apart from
			// another is taken first, and only now, so that a file which is read and
			// written as it is costs no digest of its packet.
			$this->_extendedXmpPrint = $this->xmpFingerprint();
			$this->_extendedXmpInHand = false;
		}
		$this->_xmpText = $xmp;
		$this->_xmpPrint = null;
	}

	/**
	 * Tells the packet apart from any other text by a digest of it and its length, which
	 * is taken once for a packet and kept until another is set.
	 * @return string The fingerprint.
	 */
	private function xmpFingerprint(): string
	{
		return $this->_xmpPrint ??= strlen((string) $this->_xmpText) . ':' . hash('sha256', (string) $this->_xmpText, true);
	}

	/**
	 * Tells whether the packet is the one the main packet and its extension were read as:
	 * the very one, or one set since that is the same text.
	 * @return bool Whether it is.
	 */
	private function isExtendedXmpAsRead(): bool
	{
		return $this->_extendedXmpInHand || ($this->_xmpText !== null && $this->xmpFingerprint() === $this->_extendedXmpPrint);
	}

	/**
	 * Returns part of the payload a segment was read with, from the bytes it lay in and
	 * without the rest of it.
	 * @param array{marker: int, kind: string, payload: string, read?: array{0: int, 1: int}} $segment The segment.
	 * @param int $from Where the part begins in the payload.
	 * @param ?int $length Its length, or null for all that follows.
	 * @return string The part: shorter, or empty, where the payload is.
	 */
	private function payloadPart(array $segment, int $from, ?int $length = null): string
	{
		if (!isset($segment['read'])) {
			return substr($segment['payload'], $from, $length);
		}
		$held = max(0, $segment['read'][1] - 4 - $from);
		return substr($this->_read, $segment['read'][0] + 4 + $from, min($length ?? $held, $held));
	}

	/**
	 * Returns the JUMBF boxes carried in the APP11 segments (Exif 3.0 annotation data
	 * and other box-structured metadata), reassembled across segment fragments.  The
	 * boxes of another standard that shares the framing ({@see XtBoxTypes}) are not among
	 * them: they stay the segments they are.
	 * @return TJUMBFBox[] The boxes, in file order.
	 */
	public function getJumbfBoxes(): array
	{
		return $this->_jumbfBoxes;
	}

	/**
	 * Sets the JUMBF boxes written as APP11 segments on {@see compose()}, split across
	 * as many segments as each box needs.  Each box is numbered in two bytes, which the
	 * segments of one box repeat, so there are at most {@see MaxJumbfBoxes} of them.
	 * @param TJUMBFBox[] $boxes The boxes, in order.
	 * @throws TInvalidDataTypeException When a value is not a {@see TJUMBFBox}; the boxes
	 *   the file has are left as they are.
	 * @throws TIOException When there are more boxes than can be numbered; the boxes
	 *   the file has are left as they are.
	 */
	public function setJumbfBoxes(array $boxes): void
	{
		foreach ($boxes as $box) {
			if (!$box instanceof TJUMBFBox) {
				throw new TInvalidDataTypeException('jpeg_jumbf_invalid', get_debug_type($box));
			}
		}
		self::assertJumbfCount(count($boxes) + count($this->takenJumbfNumbers()));
		$this->_jumbfBoxes = array_values($boxes);
		$this->_boxParts = 0;   // the boxes that were read are gone, and these are the caller's to answer for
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
	 * What a reader would not read back as the header and the text it was given is
	 * refused: text with no vendor's header before it, unless it opens with `Type=`, is
	 * an APP12 segment of no known purpose, which the next scrub of everything removed.
	 * @param ?TPictureInfo $info The picture info, or null to drop it.
	 * @throws TInvalidDataValueException When it would not read back as it is.
	 * @throws TIOException When it is longer than a segment holds; the picture
	 *   info the file has is left as it is.
	 */
	public function setPictureInfo(?TPictureInfo $info): void
	{
		if ($info !== null) {
			$bytes = $info->toBinary();
			$again = static::PictureInfoClass::parse($bytes);
			if ($again === false || $again->getHeader() !== $info->getHeader() || $again->getText() !== $info->getText()) {
				throw new TInvalidDataValueException('jpeg_picture_info_unread');
			}
			self::assertSegmentPayload(strlen($bytes));
		}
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
	 * into resource 0x0404.  A block other than the one the file holds brings the record
	 * set it holds with it, which becomes the file's, as a PNG or a TIFF file takes it:
	 * written with the file's set, or none, a block copied from another file lost its
	 * caption.  The block the file holds, given back, is written with the file's set.
	 * @param ?TPhotoshopIRB $irb The IRB, or null to drop it.
	 */
	public function setPhotoshopIRB(?TPhotoshopIRB $irb): void
	{
		$iptc = $irb === null || $irb === $this->_irb ? null : $irb->getIPTC();
		$this->_irb = $irb;
		if ($iptc !== null) {
			$this->setIptcDirect($iptc);
		}
	}

	/**
	 * Sets (or clears, when null) the ICC color profile written as APP2 segments on
	 * {@see compose()}: refused where it is longer than the segments can number, which
	 * the write would refuse ({@see composeICC()}).  Dropped, it takes with it the ICC
	 * segments that were not part of it: left in a file that has no profile, the next
	 * reading took the first of them for the profile, and a scrub that had emptied the
	 * profile found one again.
	 * @param ?string $profile The ICC profile bytes, or null to drop it.
	 * @throws TIOException When the profile is longer than the segments can number;
	 *   the profile the file has is left as it is.
	 */
	public function setICCProfile(?string $profile): void
	{
		if ($profile !== null) {
			static::assertIccLength(strlen($profile));
		} else {
			$segments = $this->getSegmentsDirect();
			$strays = array_keys(array_filter($segments, static fn (array $segment): bool => $segment['kind'] === 'raw' && $segment['marker'] === self::APP2
				&& strlen($segment['payload']) > 14 && str_starts_with($segment['payload'], static::ICC_IDENTIFIER)));
			if ($strays !== []) {
				$this->setSegmentsDirect(self::withoutSegments($segments, $strays));
			}
		}
		parent::setICCProfile($profile);
	}

	/**
	 * Returns the pixel width.  The segments before the scan state it for all but a
	 * picture whose frame comes later; for that one the scan is walked, which reads it
	 * once from the source of a file that was opened lazily.
	 * @return ?int The width in pixels, or null when unknown.
	 */
	public function getWidth(): ?int
	{
		$this->resolveDimensions();
		return parent::getWidth();
	}

	/**
	 * Returns the pixel height.  A frame may state a height of 0 and leave the number of
	 * lines to a DNL segment after its first scan; the scan is walked for that, which
	 * reads it once from the source of a file that was opened lazily.
	 * @return ?int The height in pixels, or null when unknown.
	 */
	public function getHeight(): ?int
	{
		$this->resolveDimensions();
		return parent::getHeight();
	}

	/**
	 * Takes from the scan the dimensions the segments before it did not give: a frame
	 * that comes after the first scan, and the number of lines a DNL segment states for a
	 * frame that stated none.
	 */
	protected function resolveDimensions(): void
	{
		if (!$this->_dimensionsPending) {
			return;
		}
		// Asked again where the walk was refused: answered after a refusal, the height was
		// the 0 the frame states, as though the file had told it.
		foreach ($this->scanInfo()['frames'] as [$marker, $payload]) {
			if ($marker === self::DNL) {
				$this->readDefineNumberOfLines($payload);
			} else {
				$this->readStartOfFrame($payload);
			}
		}
		$this->_dimensionsPending = false;
	}

	//
	// ─── The scan ────────────────────────────────────────────────────────────
	//

	/**
	 * Returns the preserved entropy-coded scan bytes.
	 * @throws TIOException When the file was opened lazily and its scan is
	 *   longer than the {@see getMaxFileSize() file ceiling}.
	 * @return string The scan, beginning with the SOS marker.
	 */
	public function getScan(): string
	{
		return $this->getScanDirect();
	}

	/**
	 * Returns the raw scan bytes (protected raw accessor), reading what a lazy read left
	 * in its source.
	 * @throws TIOException When that is more than may be read whole.
	 * @return string The scan.
	 */
	protected function getScanDirect(): string
	{
		$this->assertReadable($this->getDeferredSize());
		return $this->joinParts($this->_scan);
	}

	/**
	 * Stores the raw scan bytes (protected raw accessor), loading it (a deferred range is
	 * dropped, since the scan is now held directly).
	 * @param string $scan The scan, beginning with the SOS marker.
	 */
	protected function setScanDirect(string $scan): void
	{
		$this->setScanPieces($scan === '' ? [] : [$scan]);
	}

	/**
	 * Tells how many bytes of the scan a lazy read left in its source.
	 * @return int The bytes left in the source: none for a file that was read whole.
	 */
	protected function getDeferredSize(): int
	{
		return self::deferredIn($this->_scan);
	}

	/**
	 * Tells how many bytes of some runs of the scan lie in the source of a lazy read.
	 * @param array<int, array{0: int, 1: int}|string|TSourceRange> $pieces The runs.
	 * @return int Their length together.
	 */
	private static function deferredIn(array $pieces): int
	{
		$deferred = 0;
		foreach ($pieces as $piece) {
			$deferred += $piece instanceof TSourceRange ? $piece->getLength() : 0;
		}
		return $deferred;
	}

	/**
	 * Refuses to read into one string more of what a lazy read left in its source than
	 * may be read whole: running out of memory is no exception a caller can catch.
	 * @param int $deferred The bytes that would be read from the source.
	 * @throws TIOException When they are over the {@see getMaxFileSize() file ceiling}.
	 */
	protected function assertReadable(int $deferred): void
	{
		$ceiling = self::getMaxFileSize();
		if ($ceiling !== null && $deferred > $ceiling) {
			throw new TIOException('jpeg_lazy_too_long', $deferred, $ceiling);
		}
	}

	/**
	 * Returns the length of one run of the scan.
	 * @param array{0: int, 1: int}|string|TSourceRange $piece The run.
	 * @return int Its length in bytes.
	 */
	private static function pieceLength(array|TSourceRange|string $piece): int
	{
		return match (true) {
			is_string($piece) => strlen($piece),
			is_array($piece) => $piece[1],
			default => $piece->getLength(),
		};
	}

	/**
	 * Returns the bytes of one run.
	 * @param array{0: int, 1: int}|string|TSourceRange $piece The run.
	 * @return string Its bytes.
	 */
	private function pieceBytes(array|TSourceRange|string $piece): string
	{
		return match (true) {
			is_string($piece) => $piece,
			is_array($piece) => substr($this->_read, $piece[0], $piece[1]),
			default => $piece->read(),
		};
	}

	/**
	 * Replaces the runs the scan is made of.  Bytes held here beside a scan that was left
	 * in its source count as bytes read whole, and are refused past that ceiling before
	 * anything is changed.
	 * @param array<int, array{0: int, 1: int}|string|TSourceRange> $pieces The runs, in order.
	 * @throws TIOException When the runs held as bytes are over the
	 *   {@see getMaxFileSize() file ceiling}.
	 */
	private function setScanPieces(array $pieces): void
	{
		$held = 0;
		foreach ($pieces as $piece) {
			$held += is_string($piece) ? strlen($piece) : 0;
		}
		if (self::deferredIn($pieces) > 0) {
			self::assertHeldSize($held);
		}
		$this->_scan = self::mergeWindows($pieces);
		$this->_scanStarts = [0];
		foreach ($this->_scan as $piece) {
			$this->_scanStarts[] = end($this->_scanStarts) + self::pieceLength($piece);
		}
		$this->_scanInfo = null;
		$this->_pictures = null;
		$this->_imagesRead = null;
	}

	/**
	 * Returns part of the scan as runs, reading nothing.  The first run is found by where
	 * the runs begin and not by going through them, since a scan a scrub has rewritten
	 * image by image is as many runs as it has images, and each image is asked for.
	 * @param int $from The first byte wanted.
	 * @param int $length How many bytes.
	 * @return array<int, array{0: int, 1: int}|string|TSourceRange> The runs that make up that part.
	 */
	private function sliceScan(int $from, int $length): array
	{
		$to = $from + $length;
		$count = count($this->_scan);
		$low = 0;
		$high = $count;
		while ($low < $high) {
			$middle = ($low + $high) >> 1;
			if ($this->_scanStarts[$middle + 1] <= $from) {
				$low = $middle + 1;
			} else {
				$high = $middle;
			}
		}
		$pieces = [];
		for ($run = $low; $run < $count && $this->_scanStarts[$run] < $to; $run++) {
			$piece = $this->_scan[$run];
			$at = $this->_scanStarts[$run];
			$start = max($from, $at);
			$stop = min($to, $this->_scanStarts[$run + 1]);
			$pieces[] = match (true) {
				is_string($piece) => substr($piece, $start - $at, $stop - $start),
				is_array($piece) => [$piece[0] + $start - $at, $stop - $start],
				default => $piece->slice($start - $at, $stop - $start),
			};
		}
		return $pieces;
	}

	/**
	 * Reads part of the scan.
	 * @param int $from The first byte wanted.
	 * @param int $length How many bytes.
	 * @return string The bytes: fewer where the scan ends first.
	 */
	private function readScan(int $from, int $length): string
	{
		return implode('', array_map($this->pieceBytes(...), $this->sliceScan($from, $length)));
	}

	/**
	 * Takes runs of bytes out of the scan, reading none of it, and puts in the place of a
	 * run the bytes that are given for it.
	 * @param array<int, array{0: int, 1: int, 2?: string}> $runs Where each run begins, its
	 *   length, and what takes its place where anything does, in order.
	 * @return int How many bytes shorter the scan then is.
	 */
	private function cutScan(array $runs): int
	{
		$pieces = [];
		$at = 0;
		$cut = 0;
		foreach ($runs as $run) {
			[$from, $length] = $run;
			array_push($pieces, ...$this->sliceScan($at, $from - $at));
			if (isset($run[2])) {
				$pieces[] = $run[2];
			}
			$at = $from + $length;
			$cut += $length - strlen($run[2] ?? '');
		}
		array_push($pieces, ...$this->sliceScan($at, end($this->_scanStarts) - $at));
		$this->setScanPieces($pieces);
		return $cut;
	}

	/**
	 * Walks the scan once and tells what lies in it: where the image ends, the segments
	 * and the stray bytes between its scans, and the frames and the number of lines stated
	 * after the first scan began.  The scan of a file that was opened lazily is read a
	 * block at a time and never held, and the walk stops at the end of the image, so what
	 * follows it is not read at all.  The result is kept until the scan changes.
	 *
	 * What the walk finds is counted with the segments before the scan, and the JUMBF
	 * boxes read from them, against the
	 * {@see TImageFile::assertPartCount() part ceiling}: a record is kept of each, and a
	 * scan region made of segments of four bytes was otherwise a list no ceiling had
	 * counted, as long as the file let it be.
	 * @throws TIOException When the segments and stray runs between the
	 *   scans, with the segments before them, are more than the part ceiling allows.
	 * @return array{end: int, ended: bool, cut: ?int, length: int, parts: array<int, array{0: int, 1: int, 2: int, 3: int, 4: bool}>, frames: array<int, array{0: int, 1: string}>, scans: array<int, string>}
	 *   The offset just past the first top-level EOI, or the length of the scan when it
	 *   has none, and whether it has one; that length; each segment before the end by its
	 *   marker, where it begins and its whole length, how many fill bytes stand before its
	 *   marker, and whether coded data stands before those, with -1 for a run of bytes that
	 *   belong to no segment; the leading bytes of each frame header and DNL segment; and
	 *   the leading bytes of each scan header, frame header, DHP and DNL segment, by where
	 *   its segment begins.
	 */
	protected function scanInfo(): array
	{
		if ($this->_scanInfo !== null) {
			return $this->_scanInfo;
		}
		$length = end($this->_scanStarts);
		$deferred = $this->getDeferredSize();
		$state = ['state' => 'marker', 'pos' => 0, 'region' => 0, 'fill' => 0, 'coded' => false, 'ls' => $this->getIsJpegLs(), 'skip' => 0, 'want' => 0, 'prefix' => '', 'marker' => 0, 'at' => 0, 'bytes' => '', 'end' => null, 'parts' => [], 'frames' => [], 'scans' => [],
			// What the parts are counted with and in: the segments before the scan and the
			// JUMBF boxes read from them, the bytes held, and the length of the source where
			// the scan was left in it.
			'count' => count($this->_segments) + $this->_boxParts, 'held' => strlen($this->_read), 'source' => $deferred > 0 ? strlen($this->_read) + $deferred : null];
		foreach ($this->scanViews() as [$data, $from, $to]) {
			if ($this->walkScanBlock($data, $from, $to, $state)) {
				break;
			}
		}
		if ($state['end'] === null && in_array($state['state'], ['marker', 'marker-ff', 'length'], true) && $length > $state['region']) {
			$state['parts'][] = [-1, $state['region'], $length - $state['region'], 0, false];   // bytes after the last segment of an image that does not end
		}
		$cut = $state['state'] === 'skip' ? $state['at'] : null;
		if ($cut !== null && $state['marker'] === self::SOS) {
			$state['scans'][$cut] = $state['prefix'];   // a scan header the file ends inside: what there is of it says what it states
		}
		$parts = [];
		foreach ($state['parts'] as [$marker, $at, $size, $fill, $coded]) {
			$parts[] = [$marker, $at, min($size, $length - $at), $fill, $coded];
		}
		return $this->_scanInfo = ['end' => $state['end'] ?? $length, 'ended' => $state['end'] !== null, 'cut' => $cut, 'length' => $length, 'parts' => $parts, 'frames' => $state['frames'], 'scans' => $state['scans']];
	}

	/**
	 * Hands the scan to a walk a block at a time, without copying what is held: each
	 * block is a string with the part of it that is the scan's.
	 * @return \Generator<int, array{0: string, 1: int, 2: int}> The bytes, and where the
	 *   block begins and ends in them.
	 */
	private function scanViews(): \Generator
	{
		foreach ($this->_scan as $piece) {
			if (is_string($piece)) {
				yield [$piece, 0, strlen($piece)];
			} elseif (is_array($piece)) {
				yield [$this->_read, $piece[0], $piece[0] + $piece[1]];
			} else {
				for ($at = 0, $length = $piece->getLength(); $at < $length; $at += self::ReadSize) {
					$block = $piece->slice($at, self::ReadSize)->read();
					yield [$block, 0, strlen($block)];
				}
			}
		}
	}

	/**
	 * Walks one block of the scan, carrying on from where the block before it ended: the
	 * entropy-coded data after each SOS, in which a stuffed `FF 00` and the restart
	 * markers are data -- with the fill bytes any marker may have before it, `FF FF D0`
	 * and `FF FF 00` among them, which a decoder skips as it skips them before any other
	 * marker -- and between the scans the segments, the fill bytes before a marker, and
	 * whatever else lies there.  Nothing is kept of a block but what was found
	 * in it, so a marker or a length that lies across two blocks is read all the same.
	 * @param string $data The bytes the block lies in.
	 * @param int $i Where the block begins in them.
	 * @param int $end Where it ends.
	 * @param array<string, mixed> &$s The state of the walk.
	 * @throws TIOException When the file holds more parts than its ceiling allows.
	 * @return bool Whether the end of the image was found, and the walk is over.
	 */
	private function walkScanBlock(string $data, int $i, int $end, array &$s): bool
	{
		$base = $s['pos'] - $i;
		while ($i < $end) {
			switch ($s['state']) {
				case 'skip':   // inside a segment: its length is known, and its first bytes may be wanted
					$count = min($s['skip'], $end - $i);
					if ($s['want'] > 0) {
						$take = min($count, $s['want']);
						$s['prefix'] .= substr($data, $i, $take);
						$s['want'] -= $take;
					}
					$i += $count;
					$s['skip'] -= $count;
					if ($s['skip'] === 0) {
						self::endScanSegment($s, $base + $i);
					}
					break;
				case 'entropy':
					$next = strpos($data, "\xFF", $i);
					if ($next === false || $next >= $end) {
						$i = $end;
						break;
					}
					$i = $next + 1;
					$s['fill'] = 0;
					$s['state'] = 'entropy-ff';
					break;
				case 'entropy-ff':   // the byte that ends a run of FF in the coded data says whether it was data
					$byte = ord($data[$i]);
					if ($byte === self::MARKER_PREFIX) {
						$s['fill']++;   // the FF before this one was a fill byte, which any marker may have (B.1.1.2)
						$i++;
						break;
					}
					if ($byte === 0x00 || ($byte >= self::RST0 && $byte <= self::RST7) || ($s['ls'] && $byte < 0x80)) {
						$i++;
						$s['state'] = 'entropy';   // a stuffed zero, a restart marker or a byte JPEG-LS stuffs a bit into, fill bytes and all: still the coded data
						break;
					}
					$s['region'] = $base + $i - 1 - $s['fill'];
					$s['coded'] = true;   // what the marker ahead opens follows the coded data
					$s['state'] = 'marker-ff';
					break;
				case 'marker':
					if ($data[$i] !== "\xFF") {
						$next = strpos($data, "\xFF", $i);
						$s['fill'] = 0;
						if ($next === false || $next >= $end) {
							$i = $end;
							break;
						}
						$i = $next;
					}
					$i++;
					$s['state'] = 'marker-ff';
					break;
				case 'marker-ff':
					$marker = ord($data[$i]);
					if ($marker === self::MARKER_PREFIX) {
						$s['fill']++;   // the FF before this one was a fill byte
						$i++;
						break;
					}
					$i++;
					if (!self::markerHasLength($marker) && $marker !== self::EOI) {
						$s['fill'] = 0;
						$s['coded'] = false;
						$s['state'] = 'marker';
						break;
					}
					$at = $base + $i - 2 - $s['fill'];   // where the fill bytes before the marker begin
					if ($at > $s['region']) {
						self::assertPartCount(++$s['count'], $s['held'], $s['source']);
						$s['parts'][] = [-1, $s['region'], $at - $s['region'], 0, false];
					}
					$s['region'] = $at;
					if ($marker === self::EOI) {
						$s['end'] = $base + $i;
						$s['pos'] = $base + $i;
						return true;
					}
					$s['marker'] = $marker;
					$s['at'] = $base + $i - 2;
					$s['bytes'] = '';
					$s['state'] = 'length';
					break;
				default:   // the two bytes of a segment's length
					$s['bytes'] .= $data[$i++];
					if (strlen($s['bytes']) === 2) {
						$length = max(2, (int) unpack('n', $s['bytes'])[1]);
						self::assertPartCount(++$s['count'], $s['held'], $s['source']);
						$s['parts'][] = [$s['marker'], $s['at'], 2 + $length, $s['fill'], $s['coded']];
						$s['skip'] = $length - 2;
						$frame = self::isStartOfFrameMarker($s['marker']) || in_array($s['marker'], [self::SOF55, self::DHP, self::DNL], true);
						// Of a frame, what states its size and how many components it has; of a
						// scan, which tables it selects.
						$s['want'] = min($s['skip'], $frame ? 6 : ($s['marker'] === self::SOS ? self::ScanHeaderLength : 0));
						$s['prefix'] = '';
						$s['state'] = 'skip';
						if ($s['skip'] === 0) {
							self::endScanSegment($s, $base + $i);
						}
					}
			}
		}
		$s['pos'] = $base + $i;
		return false;
	}

	/**
	 * Ends a segment of the scan in the state of its walk: a frame header, a DNL segment or
	 * a scan header is noted with the bytes that were wanted of it -- a scan header, a
	 * frame header and a DHP segment by where it begins as well, which is what it is held
	 * to its length by -- and what follows is coded data after an SOS and the place of the
	 * next marker after anything else.
	 * @param array<string, mixed> &$s The state of the walk.
	 * @param int $position Where the segment ends in the scan.
	 */
	private static function endScanSegment(array &$s, int $position): void
	{
		if ($s['marker'] === self::SOS || $s['marker'] === self::SOF55) {
			$s['scans'][$s['at']] = $s['prefix'];
		} elseif (self::isStartOfFrameMarker($s['marker']) || $s['marker'] === self::DHP || $s['marker'] === self::DNL) {
			$s['frames'][] = [$s['marker'], $s['prefix']];
			$s['scans'][$s['at']] = $s['prefix'];
		}
		$s['state'] = $s['marker'] === self::SOS ? 'entropy' : 'marker';
		$s['region'] = $position;
		$s['fill'] = 0;
		$s['coded'] = false;
	}

	/**
	 * Returns the bytes after the end of the image: everything past the first top-level
	 * EOI marker, where a decoder of this image does not look.  That is where a
	 * Multi-Picture Format (MPF) file keeps its secondary images — each a whole JPEG with
	 * its own EXIF, GPS included — where a motion photo keeps its video, and where any
	 * appended file lands.  A scan with no EOI has none.  {@see getTrailingLength()} says
	 * how much there is without reading it.
	 * @throws TIOException When the file was opened lazily and the bytes are
	 *   more than the {@see getMaxFileSize() file ceiling}.
	 * @return string The trailing bytes, or '' when there are none.
	 */
	public function getTrailingData(): string
	{
		$info = $this->scanInfo();
		$pieces = $this->sliceScan($info['end'], $info['length'] - $info['end']);
		$this->assertReadable(self::deferredIn($pieces));
		return implode('', array_map($this->pieceBytes(...), $pieces));
	}

	/**
	 * Returns how many bytes lie after the end of the image ({@see getTrailingData()}),
	 * reading none of them.
	 * @return int The length of the trailing data.
	 */
	public function getTrailingLength(): int
	{
		$info = $this->scanInfo();
		return $info['length'] - $info['end'];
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
		$indexes = array_keys(array_filter($segments, fn (array $segment): bool => $this->isMultiPictureIndex($segment)));
		$info = $this->scanInfo();
		if ($info['end'] < $info['length']) {
			$this->setScanPieces($this->sliceScan(0, $info['end']));
		}
		$this->setSegmentsDirect(self::withoutSegments($segments, $indexes));
		$this->_mpOrigin = null;
		return $info['end'] < $info['length'] || $indexes !== [];
	}

	/**
	 * Returns the first JPEG comment (COM segment).
	 * @return ?string The comment, or null when absent.
	 */
	public function getComment(): ?string
	{
		foreach ($this->getSegmentsDirect() as $segment) {
			if ($segment['marker'] === self::COM && $segment['kind'] === 'raw') {
				return $segment['payload'];
			}
		}
		return null;
	}

	/**
	 * Sets the JPEG comment, replacing the first COM segment or appending one.
	 * @param ?string $comment The comment, or null to remove all comments.
	 * @throws TIOException When the comment is longer than a segment holds; the
	 *   comments the file has are left as they are.
	 */
	public function setComment(?string $comment): void
	{
		if ($comment !== null) {
			self::assertSegmentPayload(strlen($comment));
		}
		$found = false;
		$segments = $this->getSegmentsDirect();
		$drop = [];
		foreach ($segments as $i => $segment) {
			if ($segment['marker'] !== self::COM || $segment['kind'] !== 'raw') {
				continue;
			}
			if ($comment === null || $found) {
				$drop[] = $i;
				continue;
			}
			$segments[$i]['payload'] = $comment;
			$found = true;
		}
		$this->setSegmentsDirect(self::withoutSegments($segments, $drop));
		if ($comment !== null && !$found) {
			$this->addSegment(self::COM, 'raw', $comment);
		}
	}

	/**
	 * Reports an extended XMP packet whose digest is not the name it goes by, while the
	 * file is written with the segments it was read from.  The packet is read all the
	 * same -- writers in the wild name them with digests of something else -- so this is
	 * advice, and a rewrite names the packet by its own digest: once the packet is
	 * replaced or removed, there is nothing to report.
	 * @param int $types The {@see TConformanceCategory} flags to report.
	 * @return array<string, string> What is wrong, by field.
	 */
	protected function validateFormat(int $types): array
	{
		if (($types & TConformanceCategory::Advisory) && $this->_extendedXmpDigestMatches === false && $this->isAsRead('xmpext')) {
			return ['XMP xmpNote:HasExtendedXMP' => 'the extended packet is not named by its MD5 digest'];
		}
		return [];
	}

	/**
	 * Adds the pixel dimensions Exif requires beside the other fields of the Exif
	 * directory, which only the image can state.  The block is written back through
	 * {@see setEXIF()}, which refuses it where the fields leave it longer than a segment
	 * holds: corrected, it could not be written.
	 * @param int $types The {@see TConformanceCategory} flags to correct.
	 * @throws TIOException When the block is then longer than a segment holds.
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
		if ($added > 0) {
			$this->setEXIF($this->getEXIF());
		}
		return $added;
	}

	/**
	 * Extends {@see clearPrivateData()} to the carriers only a JPEG has: the COM comment
	 * (free text, {@see TPrivacyCategory::Description}), the JFIF and JFXX APP0
	 * thumbnails ({@see TPrivacyCategory::Thumbnail} — the density fields stay), the
	 * legacy APP12 Picture Info block, whose `Camera=`, `Serial=`, and `TimeDate=` lines
	 * make the whole block identifying ({@see TPrivacyCategory::CameraModel},
	 * {@see TPrivacyCategory::SerialNumber}, or {@see TPrivacyCategory::Timestamp}), and
	 * the identifiers a Multi-Picture index lists for its images
	 * ({@see TPrivacyCategory::SerialNumber}).  The further images of such a file are
	 * cleaned as well, and the ones that are a preview of the first removed with the
	 * thumbnails ({@see clearMultiPictureImages()}).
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
		if ($types & TPrivacyCategory::SerialNumber) {
			$removed += $this->cleanMultiPictureIndex('identifiers');
		}
		return $removed + $this->clearFurtherCopies($types);
	}

	/**
	 * Removes identifying information from the whole file by category
	 * ({@see TImageFile::clearPrivateData()}).  The further images of a Multi-Picture file
	 * are cleaned first ({@see clearMultiPictureImages()}): a scrub they are refused is
	 * refused before anything else in the file is changed, where cleaned after the first
	 * image, the refusal left that one cleaned and the others as they were.
	 * @param int $types The {@see TPrivacyCategory} flags to remove. Default {@see TPrivacyCategory::All}.
	 * @throws TIOException When the cleaned further images of a file whose
	 *   scan was left in its source are more than may be held; nothing is changed.
	 * @return int The number of fields, records, resources, and directories removed.
	 */
	public function clearPrivateData(int $types = TPrivacyCategory::All): int
	{
		$held = $this->_types;
		$this->_types = $types;
		try {
			$removed = $this->clearMultiPictureImages($types);
			return $removed + parent::clearPrivateData($types);
		} finally {
			$this->_types = $held;
		}
	}

	/**
	 * Cleans the segments of the kinds read once -- JFIF, JFXX and the picture information
	 * -- that stand beside the first of each, by the categories the first is cleaned by:
	 * the thumbnail of a JFIF segment goes with {@see TPrivacyCategory::Thumbnail} and its
	 * density fields stay, a JFXX segment holds nothing but a thumbnail and goes whole, and
	 * the picture information goes whole with the model, the serial number or the time.
	 * Left as they were, the copy after a first that a scrub removed was the first once
	 * the file was read again, and a second scrub of the same categories removed it: a
	 * scrub is the same the second time only when it leaves no copy to take the place of
	 * the one it removed.  The copies stay unread carriers for what else they hold
	 * ({@see classifyUnreadSegment()}).
	 * @param int $types The {@see TPrivacyCategory} flags to remove.
	 * @return int The number of copies cleaned.
	 */
	protected function clearFurtherCopies(int $types): int
	{
		$thumbnail = ($types & TPrivacyCategory::Thumbnail) !== 0;
		$info = ($types & (TPrivacyCategory::CameraModel | TPrivacyCategory::SerialNumber | TPrivacyCategory::Timestamp)) !== 0;
		$removed = 0;
		$segments = $this->getSegmentsDirect();
		$drop = [];
		foreach ($segments as $place => $segment) {
			$payload = $segment['payload'];
			if ($segment['kind'] === 'raw' && $segment['marker'] === self::APP12 && $info && TPictureInfo::isPictureInfo($payload)) {
				$drop[] = $place;
				continue;
			}
			if ($segment['kind'] === 'raw' && $segment['marker'] === self::APP0 && $thumbnail) {
				if (TJFXX::isJFXX($payload) && static::JfxxClass::parse($payload) !== false) {
					$drop[] = $place;
					continue;
				}
				$jfif = TJFIF::isJFIF($payload) ? static::JfifClass::parse($payload) : false;
				if ($jfif !== false && $jfif->hasImage()) {
					// The density fields stay, and whatever followed the pixels.
					$held = strlen($jfif->toBinary());
					$jfif->clearThumbnail();
					$segments[$place]['payload'] = $jfif->toBinary() . substr($payload, $held);
					$removed++;
				}
			}
		}
		$removed += count($drop);
		if ($removed > 0) {
			$this->setSegmentsDirect(self::withoutSegments($segments, $drop));
		}
		return $removed;
	}

	/**
	 * Finds what a JPEG holds that this class does not read, or reads and cannot clean by
	 * category: the bytes after the end of the image with the index segment that
	 * addresses them; the segments kept as raw bytes that are, or may be, metadata
	 * ({@see classifyUnreadSegment()}); the bytes between segments that belong to none;
	 * what a segment of the picture holds past its definition, and the tables no part of
	 * the picture uses; the same between the scans; what a Multi-Picture index holds that
	 * its standard does not define; the bytes after the end of an ICC profile; and the
	 * picture information, which only goes whole.  The JUMBF boxes are named by
	 * {@see getUnreadData()} and by nothing here: they have a category of their own, and
	 * no flag for what is unread removes them.
	 * @return array<string, array{0: int, 1: string, 2: \Closure}> By name: the flag, what
	 *   it is and how much, and a function that removes it.
	 */
	protected function findUnreadData(): array
	{
		$found = [];
		$trailing = $this->getTrailingLength();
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
		$kinds = [];
		$tally = static function (array $finding) use (&$kinds): void {
			[$name, $category, $what, $bytes] = $finding;
			$kinds[$name] ??= [$category, $what, 0, 0];
			$kinds[$name][2]++;
			$kinds[$name][3] += $bytes;
		};
		$read = $this->findReadCopies();
		$dead = $this->findDeadTables();
		$short = $this->findShortHeaders();
		foreach ($this->getSegmentsDirect() as $place => $segment) {
			if ($this->isMultiPictureIndex($segment) && ($pictures === null || $place === $pictures['segment'])) {
				$indexes += $pictures === null ? 1 : 0;   // the one that is read is cleaned field by field
				continue;
			}
			foreach ($this->segmentFindings($segment, isset($read[$place]), $dead[0][$place] ?? null, isset($short[0][$place])) as $finding) {
				$tally($finding);
			}
		}
		$heads = $this->scanInfo()['scans'];
		foreach ($this->scanInfo()['parts'] as [$marker, $at, $size]) {
			$finding = $this->scanPartFinding($marker, $size, $heads[$at] ?? '', isset($short[1][$at]));
			if ($finding !== null) {
				$tally($finding);
			}
			foreach ($this->scanTableFindings($marker, $at, $size, $dead[1][$at] ?? null) as $finding) {
				$tally($finding);
			}
		}
		if ($trailing > 0 || $indexes > 0) {
			$found['data after the end of the image'] = [
				TPrivacyCategory::TrailingData,
				sprintf('%d bytes and %d index segment%s: further images or video, each with metadata of its own', $trailing, $indexes, $indexes === 1 ? '' : 's'),
				fn () => $this->removeTrailingData(),
			];
		}
		// The short headers go first, by what then stands around them: a comment gone ahead
		// of them made coded data of the stray bytes behind it, which is what they are judged by.
		foreach (array_intersect_key([self::UnreadHeaders => true], $kinds) + $kinds as $name => $kind) {
			[$category, $what, $count, $bytes] = $kinds[$name];
			$found[$name] = [$category, self::describeUnread($count, $name === self::UnreadGaps ? 'run' : 'segment', $bytes, $what), fn () => $this->removeUnread($name)];
		}
		// A JFXX thumbnail in JPEG is a JPEG like any other: it stays, without them.
		$jfxx = $this->getJFXX();
		$thumbnail = $jfxx !== null && $jfxx->getFormat() === TJFXX::JPEG_THUMB ? (string) $jfxx->getThumbnail() : '';
		$preview = static::findPreviewMetadata($thumbnail);
		$whole = isset($preview[self::PreviewNotCut]);   // one that cannot be made again within the memory budget
		foreach (static::describePreviewFindings($preview, 'JFXX thumbnail', 'the thumbnail') as $name => [$category, $what]) {
			$found[$name] = [$category, $what, function (int $types) use ($jfxx, $category, $whole): ?string {
				if ($whole || ($types & TPrivacyCategory::Thumbnail)) {
					// It goes whole, as the scrub would take it, and is counted once: by
					// whichever of its kinds comes first.
					$gone = $this->getJFXX() === null;
					$this->setJFXX(null);
					return $gone ? self::RemovedAlready : null;
				}
				// Found again in the thumbnail as it is by now: what the other kind took out
				// has moved what follows it.
				$jfxx->setThumbnail(static::stripPreviewMetadata((string) $jfxx->getThumbnail(), $category));
				$this->setJFXX($jfxx);
				return null;
			}];
		}
		return $found + $this->findUnreadIndexData() + $this->findUnreadCarrierData();
	}

	/**
	 * Says what one segment holds that a scrub should know of, each with what is left of
	 * the segment once it is removed.
	 * @param array{marker: int, kind: string, payload: string, read?: array{0: int, 1: int}} $segment The segment.
	 * @param bool $read Whether the segment is a {@see findReadCopies() further copy that is read}.
	 * @param ?array{0: array<int, int>, 1: int, 2: int} $dead What {@see findDeadTables()} found in it.
	 * @param bool $short Whether it is a header that {@see findShortHeaders()} says goes.
	 * @return array<int, array{0: string, 1: int, 2: string, 3: int, 4: ?string}> For each:
	 *   the name of its kind, the {@see TPrivacyCategory::Unread} flag, what it is, how many
	 *   bytes, and the payload the segment has without it -- null when the segment goes whole.
	 */
	protected function segmentFindings(array $segment, bool $read, ?array $dead, bool $short = false): array
	{
		if ($segment['kind'] === 'gap') {
			return [[self::UnreadGaps, TPrivacyCategory::UnknownBlock, 'bytes that are no segment, and markers that take none, which a reader skips', strlen($segment['payload']), null]];
		}
		$tails = 'what a segment holds after everything its definition gives it, where no reader looks';
		$carrier = match ($segment['kind']) {
			'jfif' => $this->getJFIF(),
			'jfxx' => $this->getJFXX(),
			'pictureinfo' => $this->getPictureInfo(),
			default => null,
		};
		if ($carrier !== null) {
			// Written as it was read, the segment holds what its carrier does not: the
			// bytes after a header and its thumbnail, the text after the end of the lines.
			$tail = strlen($this->payloadAsRead($segment)) - strlen((string) $carrier->toBinary());
			return $tail > 0 && $this->isAsRead($segment['kind']) ? [[self::UnreadTails, TPrivacyCategory::UnknownBlock, $tails, $tail, null]] : [];
		}
		if ($segment['kind'] === 'iptc') {
			// And an IPTC segment of the older form what follows its one resource.
			$read = $this->payloadAsRead($segment);
			$tail = strlen($read) - static::olderFormLength($read);
			return $tail > 0 && $this->isAsRead('iptc') ? [[self::UnreadTails, TPrivacyCategory::UnknownBlock, $tails, $tail, null]] : [];
		}
		if ($segment['kind'] !== 'raw') {
			return [];
		}
		$payload = $segment['payload'];
		$kind = $this->classifyUnreadSegment($segment['marker'], $payload, $read);
		if ($kind !== null) {
			return [[$kind[0], $kind[1], $kind[2], strlen($payload), null]];
		}
		if ($short) {
			return [[self::UnreadHeaders, TPrivacyCategory::UnknownBlock, self::ShortHeader, strlen($payload), null]];
		}
		$findings = [];
		$left = $dead === null ? null : self::withoutTables($payload, $dead);
		if ($dead !== null) {
			$findings[] = [self::UnreadTables, TPrivacyCategory::UnknownBlock, 'quantization and Huffman tables and restart intervals that are defined again before a scan uses them, tables that no component of the frame names or that no scan selects, and tables of a coding the picture is not in', $dead[1], $left];
		}
		// Of a segment that goes whole with its tables, nothing is left to be past its end,
		// and its tables are not gone through to find where that is.
		$defined = $dead !== null && $left === null ? null : static::definedLength($segment['marker'], $payload);
		if ($defined !== null && $defined < strlen($payload)) {
			$findings[] = [self::UnreadTails, TPrivacyCategory::UnknownBlock, $tails, strlen($payload) - $defined, $defined === 0 ? null : substr($payload, 0, $defined)];
		}
		return $findings;
	}

	/**
	 * Says what a segment, or a run of stray bytes, that lies between the scans is, when
	 * it is something a scrub should know of.  It is judged by its marker, its length and
	 * the leading bytes the walk of the scan keeps of a header, which the walk gives
	 * without the scan being held: a scan header is held to the two bytes for each of its
	 * components and the four around them, a frame header and a DHP segment to the six
	 * bytes and three for each component they are before the first scan, and the number of
	 * lines to its two bytes.  The restart interval is a table of one number
	 * ({@see scanTableFindings()}).
	 * @param int $marker The marker byte, or -1 for bytes that belong to no segment.
	 * @param int $size The whole length of the segment or the run.
	 * @param string $head The leading bytes of a scan header, a frame header or a DHP
	 *   segment, as the walk kept them; '' for any other.
	 * @param bool $short Whether it is a header that {@see findShortHeaders()} says goes.
	 * @return ?array{0: string, 1: int, 2: string, 3: int, 4: int} The name of its kind, the
	 *   {@see TPrivacyCategory::Unread} flag, what it is, how many bytes of it, and how many
	 *   bytes of the segment stay; null for a segment of the picture.
	 */
	protected function scanPartFinding(int $marker, int $size, string $head = '', bool $short = false): ?array
	{
		if ($marker === -1) {
			return [self::UnreadGaps, TPrivacyCategory::UnknownBlock, 'bytes that are no segment, and markers that take none, which a reader skips', $size, 0];
		}
		if (($marker >= self::APP0 && $marker <= self::APP15) || $marker === self::COM) {
			return ['segments between the scans', TPrivacyCategory::UnreadCarrier, 'application and comment segments after the first scan began, where none is read', $size, 0];
		}
		if (!static::isPictureMarker($marker, max(0, $size - 4)) && !$this->isJpegLsMarker($marker)) {
			return ['segments under a reserved marker', TPrivacyCategory::UnknownBlock, 'a marker the standard defines no segment for, where no decoder looks', $size, 0];
		}
		if ($short) {
			return [self::UnreadHeaders, TPrivacyCategory::UnknownBlock, self::ShortHeader, $size, 0];
		}
		$defined = match (true) {
			$marker === self::DNL => 2,
			$marker === self::SOS => 4 + 2 * ord($head[0] ?? "\0"),
			$marker === self::DHP, $marker === self::SOF55, self::isStartOfFrameMarker($marker) => strlen($head) > 5 ? 6 + 3 * ord($head[5]) : null,
			default => null,
		};
		if ($defined !== null && $size - 4 > $defined) {
			return [self::UnreadTails, TPrivacyCategory::UnknownBlock, 'what a segment holds after everything its definition gives it, where no reader looks', $size - 4 - $defined, 4 + $defined];
		}
		return null;
	}

	/**
	 * Says what a table segment between the scans holds that a scrub should know of: the
	 * tables in it that the picture is not decoded with, and what it holds past the last
	 * of its tables.  A restart interval is such a table, of one number.  It is read from the scan for the asking and judged as a table segment
	 * before the scan is ({@see segmentFindings()}); a segment of any other kind is judged
	 * by its marker and its length alone ({@see scanPartFinding()}).
	 * @param int $marker The marker byte.
	 * @param int $at Where the segment begins in the scan.
	 * @param int $size Its whole length.
	 * @param ?array{0: array<int, int>, 1: int, 2: int} $dead What {@see findDeadTables()} found in it.
	 * @return array<int, array{0: string, 1: int, 2: string, 3: int, 4: ?string}> As
	 *   {@see segmentFindings()} gives them; none for a segment that holds no tables.
	 */
	protected function scanTableFindings(int $marker, int $at, int $size, ?array $dead): array
	{
		if (!in_array($marker, [self::DQT, self::DHT, self::DAC, self::DRI], true)) {
			return [];
		}
		return $this->segmentFindings(['marker' => $marker, 'kind' => 'raw', 'payload' => $this->readScan($at + 4, max(0, $size - 4))], false, $dead);
	}

	/**
	 * Removes everything of one kind that {@see findUnreadData()} names: the segments
	 * before the scan that are of it, or the part of each that is, and the same between
	 * the scans.  The images a Multi-Picture index lists then lie that much nearer, which
	 * the index is told as it is for any other change to the first image.
	 * @param string $name The name of the kind.
	 */
	protected function removeUnread(string $name): void
	{
		$read = $this->findReadCopies();
		$dead = $name === self::UnreadTables ? $this->findDeadTables() : [[], []];
		$short = $name === self::UnreadHeaders ? $this->findShortHeaders() : [[], []];
		$pictures = $this->findMultiPictureImages();
		$segments = $this->getSegmentsDirect();
		$drop = [];
		$fresh = [];
		foreach ($segments as $place => $segment) {
			$read[$place] ??= $pictures !== null && $place === $pictures['segment'];   // the index that is read is no unread segment
			foreach ($this->segmentFindings($segment, $read[$place], $dead[0][$place] ?? null, isset($short[0][$place])) as [$kind, , , , $left]) {
				if ($kind !== $name) {
					continue;
				}
				if (!in_array($segment['kind'], ['raw', 'gap'], true)) {
					$fresh[$segment['kind']] = true;   // composed, the carrier is all the segment holds
				} elseif ($left === null) {
					$drop[] = $place;
					continue 2;
				} else {
					$segments[$place]['payload'] = $left;
				}
			}
		}
		$runs = [];
		$info = $this->scanInfo();
		foreach ($info['parts'] as $number => [$marker, $at, $size]) {
			$finding = $this->scanPartFinding($marker, $size, $info['scans'][$at] ?? '', isset($short[1][$at]));
			if ($finding !== null && $finding[0] === $name) {
				if ($finding[4] > 0) {
					$runs[] = [$at + 2, 2, pack('n', $finding[4] - 2)];   // the length the segment has without it
					$runs[] = [$at + $finding[4], $size - $finding[4]];
				} else {
					$runs[] = self::wholePartRun($info['parts'], $number);
				}
			}
			// A table segment is read only for the two kinds of thing one can hold.
			foreach (in_array($name, [self::UnreadTables, self::UnreadTails], true) ? $this->scanTableFindings($marker, $at, $size, $dead[1][$at] ?? null) : [] as [$kind, , , , $left]) {
				if ($kind === $name) {
					// The segment without it, or nothing where nothing of it is left.
					$runs[] = $left === null ? self::wholePartRun($info['parts'], $number) : [$at, $size, $this->segmentBytes($marker, $left)];
				}
			}
		}
		if ($runs !== []) {
			$cut = $this->cutScan($runs);   // refused before anything is changed, where it would hold too much
			// The further images lie that much nearer, in the scan and so to the index.
			$this->_mpOrigin = $this->_mpOrigin === null ? null : $this->_mpOrigin + $cut;
		}
		$this->_fresh += $fresh;
		$this->setSegmentsDirect(self::withoutSegments($segments, $drop));
	}

	/**
	 * Tells whether a segment ends before what its definition gives it: a frame header or
	 * a DHP segment and a scan header before the components they state, a restart interval
	 * and a number of lines before their two bytes.
	 * @param int $marker The marker byte.
	 * @param int $length The length of its payload.
	 * @param string $head The leading bytes of the payload, the count of components among them.
	 * @return bool Whether it does; not of a segment of any other kind.
	 */
	protected static function endsEarly(int $marker, int $length, string $head): bool
	{
		return $length < match (true) {
			$marker === self::SOS => 4 + 2 * ord($head[0] ?? "\0"),
			$marker === self::DRI, $marker === self::DNL => 2,
			$marker === self::DHP, $marker === self::SOF55, self::isStartOfFrameMarker($marker) => 6 + 3 * ord($head[5] ?? "\0"),
			default => 0,
		};
	}

	/**
	 * Finds the headers that end before what they state ({@see endsEarly()}) and hold
	 * something.  Every byte of one was the header's by what it stated, and a text in it
	 * stayed through every scrub with nothing said of it.
	 *
	 * One the picture is read without goes: a DHP segment, a restart interval and a number
	 * of lines, a frame header where a whole one stands ahead of the first scan, and a
	 * scan header no coded data follows.  One that the picture hangs on stays, and is
	 * reported as not measured: the frame header of a file with no whole one, and the
	 * header of a scan, since a decoder that stops there has shown the scans before it,
	 * and shows something else once the data of that scan has no header.  The scan header
	 * the scan begins with goes only where another is what follows it once the same scrub
	 * is done ({@see scanBeginsAnew()}), since a file read again has its scan begin with
	 * the first there is.
	 *
	 * A frame header or a DHP segment that follows coded data stays as well, and is
	 * reported the same way, and so is one the file ends inside, whole or not.  Damage to
	 * the coded data makes such a marker of it, and ImageIO goes on decoding what lies
	 * behind the marker.  One follows the coded data where nothing stands between the two
	 * but what goes with the same scrub and other headers of the kind that stay; the data
	 * of a scan begins right after its header.
	 *
	 * What goes with the same scrub is told by the categories asked for: a comment between
	 * two scans stays through a scrub of unknown blocks alone, and so does what is judged
	 * by it.  These headers go before anything else in the scan does
	 * ({@see findUnreadData()}), so what a report says of them is what is done.
	 * @throws TIOException When the scan holds more parts than the part ceiling allows.
	 * @return array{0: array<int, true>, 1: array<int, true>, 2: array{0: int, 1: int}} Those
	 *   that go, before the scan by their place and in it by where each begins; and how
	 *   many stay, and the bytes they hold.
	 */
	protected function findShortHeaders(): array
	{
		$gone = [[], []];
		$kept = [0, 0];
		$frames = [];
		$whole = false;
		foreach ($this->getSegmentsDirect() as $place => $segment) {
			if ($segment['kind'] !== 'raw') {
				continue;
			}
			$length = strlen($segment['payload']);
			$frame = $this->isFrameHeader($segment['marker']);
			if (!$frame && $segment['marker'] === self::SOF55) {
				continue;   // no frame of this file, which goes whole as the reserved marker it is
			}
			if (!self::endsEarly($segment['marker'], $length, $segment['payload'])) {
				$whole = $whole || $frame;
			} elseif (strspn($segment['payload'], "\0") < $length) {
				if ($frame) {
					$frames[$place] = $length;
				} else {
					$gone[0][$place] = true;
				}
			}
		}
		if ($whole) {
			$gone[0] += array_fill_keys(array_keys($frames), true);
		} else {
			$kept = [count($frames), array_sum($frames)];
		}
		$info = $this->scanInfo();
		$goes = [];       // what goes whole with the same scrub, these headers aside
		$coded = false;   // whether the part follows coded data, by what will stand between them
		$empty = false;   // whether the part before is a short scan header with nothing after it
		foreach ($info['parts'] as $number => [$marker, $at, $size, , $follows]) {
			$coded = $coded || ($follows && !$empty);
			$empty = false;
			$head = $info['scans'][$at] ?? '';
			$finding = $this->scanPartFinding($marker, $size, $head);
			if ($finding !== null && $finding[4] === 0) {
				if ($this->_types & $finding[1]) {
					$goes[$at] = true;
				} else {
					$coded = false;
				}
				continue;
			}
			$length = max(0, $size - 4);
			$frame = $marker === self::DHP || $this->isFrameHeader($marker);
			$cut = $frame && $at === $info['cut'];
			if (!$cut && !self::endsEarly($marker, $length, $head)) {
				$coded = false;   // the walk says of what comes after a scan header that it follows coded data
				continue;
			}
			if (strspn($this->readScan($at + 4, $length), "\0") === $length) {
				$coded = $coded && $frame;   // it holds nothing, and stays
			} elseif ($frame ? $cut || $coded || ($marker !== self::DHP && !$whole) : $marker === self::SOS && self::headsScan($info, $number)) {
				$kept = [$kept[0] + 1, $kept[1] + $length];
			} else {
				$gone[1][$at] = true;
				$empty = $marker === self::SOS;
			}
		}
		// What the scan begins with stays, unless a scan header is what then follows.
		[, $at, $size] = $info['parts'][0] ?? [0, 0, 0];
		if (isset($gone[1][$at]) && !$this->scanBeginsAnew($gone, $goes)) {
			unset($gone[1][$at]);
			$kept = [$kept[0] + 1, $kept[1] + $size - 4];
		}
		return [...$gone, $kept];
	}

	/**
	 * Tells whether the scan begins with a scan header once a scrub has taken the one it
	 * begins with, which ends before what it states, and everything else that goes.  What
	 * stands between the two is judged as it is with that header gone: a table there that
	 * nothing uses goes, and left out of this it was seen by the next scrub only, which
	 * then found the header to remove as well.
	 * @param array{0: array<int, true>, 1: array<int, true>} $gone The headers that go, the first of the scan among them ({@see findShortHeaders()}).
	 * @param array<int, true> $goes What else of the scan goes whole, by where it begins; the table segments are asked for here.
	 * @throws TIOException When the scan holds more parts than the part ceiling allows.
	 * @return bool Whether it does.
	 */
	private function scanBeginsAnew(array $gone, array $goes): bool
	{
		$dead = null;
		foreach ($this->scanInfo()['parts'] as [$marker, $at, $size]) {
			if (isset($gone[1][$at]) || isset($goes[$at])) {
				continue;
			}
			if (!in_array($marker, [self::DQT, self::DHT, self::DAC, self::DRI], true)) {
				return $marker === self::SOS;
			}
			$dead ??= $this->findDeadTables($gone)[1];
			$payload = $this->readScan($at + 4, max(0, $size - 4));
			$left = isset($dead[$at]) ? (string) self::withoutTables($payload, $dead[$at]) : $payload;
			// It goes whole where its tables were all it held, or what it holds is no table.
			if ($left === '' ? !isset($dead[$at]) : static::definedLength($marker, $left) !== 0) {
				return false;
			}
		}
		return false;
	}

	/**
	 * Tells whether a segment under a marker is a frame header of this file: that of
	 * JPEG-LS is one only where every frame is ({@see getIsJpegLs()}).
	 * @param int $marker The marker byte.
	 * @return bool Whether it is.
	 */
	private function isFrameHeader(int $marker): bool
	{
		return self::isStartOfFrameMarker($marker) || ($marker === self::SOF55 && $this->getIsJpegLs());
	}

	/**
	 * Tells whether the picture hangs on a scan header: whether coded data follows it.
	 * @param array{end: int, ended: bool, parts: array<int, array{0: int, 1: int, 2: int, 3: int, 4: bool}>} $info What the walk of the scan found ({@see scanInfo()}).
	 * @param int $number Which of its parts is the header.
	 * @return bool Whether it does.
	 */
	private static function headsScan(array $info, int $number): bool
	{
		[, $at, $size] = $info['parts'][$number];
		$next = $info['parts'][$number + 1] ?? null;
		// Where the fill before the next marker begins, or the marker that ends the image.
		$follows = $next !== null ? $next[1] - $next[3] : ($info['ended'] ? $info['end'] - 2 : null);
		return $follows !== $at + $size;
	}

	/**
	 * Tells what goes when a part of the scan goes whole: the segment, and the fill bytes
	 * before its marker, which left behind join whatever follows into a marker of their
	 * own.  A segment that follows the coded data of a scan takes the stray bytes right
	 * after it with it: left there, they follow the coded data and are read as more of it,
	 * where nothing names them again -- a scrub of one category made bytes it was told of
	 * vanish from every later report.
	 * @param array<int, array{0: int, 1: int, 2: int, 3: int, 4: bool}> $parts What the
	 *   walk of the scan found ({@see scanInfo()}).
	 * @param int $number Which of them goes.
	 * @return array{0: int, 1: int} Where the run begins in the scan, and its length.
	 */
	private static function wholePartRun(array $parts, int $number): array
	{
		[, $at, $size, $fill, $coded] = $parts[$number];
		$next = $parts[$number + 1] ?? null;
		if ($coded && $next !== null && $next[0] === -1 && $next[1] === $at + $size) {
			$size += $next[2];
		}
		return [$at - $fill, $size + $fill];
	}

	/**
	 * Finds what the carriers only a JPEG has hold that a scrub by category does not
	 * reach.  The picture information is read, but is one block to a scrub: it goes whole
	 * with the model, the serial number or the time, and a scrub of other categories
	 * leaves what it says of an owner or a tool.  So it is an unread carrier for as long
	 * as the file holds it, and goes with those as well.  The bytes of an ICC profile past
	 * where it ends ({@see TImageFile::profileLength()}: the length its header states, or
	 * the end of its last tag where that lies further) are no part of it.
	 * @return array<string, array{0: int, 1: string, 2: \Closure}> In the form
	 *   {@see findUnreadData()} gives.
	 */
	protected function findUnreadCarrierData(): array
	{
		$found = [];
		$profile = $this->getICCProfileDirect();
		$excess = $profile !== null && static::IccClass::parse($profile) !== null ? strlen($profile) - self::profileLength($profile) : 0;
		if ($excess > 0) {
			$found['bytes after the end of the ICC profile'] = [
				TPrivacyCategory::UnknownBlock,
				sprintf('%d bytes past the length the profile states', $excess),
				// Cut where the profile the file then holds ends, and not the one that was
				// found: a scrub that took a tag of no known purpose out of it has written
				// it afresh by then, or has removed it, and the profile that was found put
				// back cut is that tag put back.
				function (): void {
					$profile = $this->getICCProfileDirect();
					if ($profile !== null) {
						$this->setICCProfileDirect(substr($profile, 0, self::profileLength($profile)));
					}
				},
			];
		}
		if ($this->_extendedXmpExcess && $this->isAsRead('xmpext')) {
			// Written as they were read, the main packet and its extension hold what the
			// packet they read as does not: composed afresh, they hold that packet.
			$found['XMP segments not merged whole'] = [
				TPrivacyCategory::UnknownBlock,
				'markup of an extended packet that is no property, and copies of a property that are not read, which the segments the packet was read from still hold',
				function (): void {
					$this->_fresh += ['xmp' => true, 'xmpext' => true];
				},
			];
		}
		$info = $this->getPictureInfo();
		if ($info !== null) {
			$found['picture information'] = [
				TPrivacyCategory::UnreadCarrier,
				sprintf('%d bytes of a camera\'s own text, which a scrub of fewer categories than its three leaves whole', strlen($info->toBinary())),
				fn () => $this->setPictureInfo(null),
			];
		}
		return $found;
	}

	/**
	 * Tells whether a segment is of a kind that is read once: an Exif or Meta block, or
	 * an XMP packet, under the standard's identifier or another tool's
	 * ({@see OtherCarrierIdentifiers}).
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
		if ($exif || ($marker === self::APP3 && str_starts_with($payload, TEXIF::MetaSignature))) {
			return ['Exif', ''];
		}
		$identifier = $marker === self::APP1 ? static::otherCarrierIdentifier($payload) : null;
		return $identifier === null ? null : [static::OtherCarrierIdentifiers[$identifier], $identifier];
	}

	/**
	 * Tells which of {@see OtherCarrierIdentifiers} an APP1 payload opens with.
	 * @param string $payload The segment payload.
	 * @return ?string The identifier, or null for none of them.
	 */
	protected static function otherCarrierIdentifier(string $payload): ?string
	{
		foreach (array_keys(static::OtherCarrierIdentifiers) as $identifier) {
			if (str_starts_with($payload, $identifier)) {
				return $identifier;
			}
		}
		return null;
	}

	/**
	 * Lists the Exif, Meta and XMP segments beside the one of each that is read: the
	 * first {@see MaxFurtherCopies} of them, which is as many as are read.  The bytes of
	 * each are given as a function, so listing them copies none.  Every one after those
	 * is not listed, and so is an unread carrier like any other segment of its kind that
	 * is not read ({@see classifyUnreadSegment()}).
	 * @return array<int, array{0: string, 1: \Closure, 2: \Closure}> The copies by the place
	 *   of each segment, as {@see TImageFile::findFurtherCopies()} gives them.
	 */
	protected function findFurtherCopies(): array
	{
		$copies = [];
		foreach ($this->getSegmentsDirect() as $index => $segment) {
			$copy = $segment['kind'] === 'raw' ? $this->furtherCopyOf($segment['marker'], $segment['payload']) : null;
			if ($copy === null) {
				continue;
			}
			if (count($copies) >= static::MaxFurtherCopies) {
				break;
			}
			[$kind, $prefix] = $copy;
			$copies[$index] = [
				$kind,
				fn (): string => substr($this->getSegmentsDirect()[$index]['payload'], strlen($prefix)),
				function (string $bytes) use ($index, $prefix): void {
					// Cleaned, a block laid out afresh can be longer than a segment holds:
					// refused before it is put in place, and so before the scrub counts it.
					self::assertSegmentPayload(strlen($prefix) + strlen($bytes));
					$segments = $this->getSegmentsDirect();
					$segments[$index]['payload'] = $prefix . $bytes;
					$this->setSegmentsDirect($segments);
				},
			];
		}
		return $copies;
	}

	/**
	 * Says what a segment kept as raw bytes is, when it is something a scrub should know
	 * of.  A carrier this class models once and met a second time, or one that did not
	 * parse, is an unread carrier; any other application segment is a block of unknown
	 * purpose, where vendors keep what they like.  The tables, the frame and the scan are
	 * the picture, Adobe's APP14 says how its colors are stored, and the boxes of JPEG XT
	 * ({@see XtBoxTypes}) are more of the picture: none of those is reported.  A segment
	 * under a marker the standard reserves, or longer than its marker allows
	 * ({@see isPictureMarker()}), is a block of unknown purpose as well: no decoder reads
	 * it, which is what makes it a place to keep something.  So is a DNL segment before
	 * the scan, since the number of lines is stated after the first scan or not at all.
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
		if ($marker === self::DNL) {
			return ['segments out of place', TPrivacyCategory::UnknownBlock, 'a segment where its marker means nothing, which no decoder reads'];
		}
		if ($marker < self::APP0 || $marker > self::APP15) {
			return static::isPictureMarker($marker, strlen($payload)) || $this->isJpegLsMarker($marker) ? null
				: ['segments under a reserved marker', TPrivacyCategory::UnknownBlock, 'a marker the standard defines no segment for, where no decoder looks'];
		}
		if (static::isPictureSegment($marker, $payload) || $this->isMultiPictureAttributes(['marker' => $marker, 'kind' => 'raw', 'payload' => $payload])) {
			return null;   // how the colors are stored, a layer of the picture, or what the image is among the images of a file
		}
		$box = $marker === self::APP11 && strlen($payload) >= 16 && str_starts_with($payload, self::JUMBF_IDENTIFIER) ? substr($payload, 12, 4) : null;
		$other = $marker === self::APP1 ? static::otherCarrierIdentifier($payload) : null;
		$carrier = match (true) {
			$marker === self::APP1 && str_starts_with($payload, TEXIF::ExifSignature) => 'Exif',
			$other !== null => static::OtherCarrierIdentifiers[$other],
			$marker === self::APP1 && (str_starts_with($payload, self::XMP_IDENTIFIER) || str_starts_with($payload, self::XMP_EXTENSION_IDENTIFIER)) => 'XMP',
			$marker === self::APP3 && str_starts_with($payload, TEXIF::MetaSignature) => 'Meta',
			$marker === self::APP0 && (TJFIF::isJFIF($payload) || TJFXX::isJFXX($payload)) => 'JFIF',
			$marker === self::APP2 && str_starts_with($payload, static::ICC_IDENTIFIER) => 'ICC',
			$marker === self::APP2 && str_starts_with($payload, self::MPF_IDENTIFIER) => 'Multi-Picture index',
			$box !== null => 'JUMBF',
			$marker === self::APP12 && TPictureInfo::isPictureInfo($payload) => 'picture information',
			$marker === self::APP13 && $this->isIptc($payload) => 'IPTC',
			$marker === self::APP13 && (str_starts_with($payload, TPhotoshopIRB::Signature) || str_starts_with(static::olderForm($payload), self::PS25_SIGNATURE)) => 'Photoshop',
			default => null,
		};
		if ($carrier !== null) {
			return ["$carrier segments not read", TPrivacyCategory::UnreadCarrier, 'a second copy that did not parse, one more than are read, or one the library does not read twice'];
		}
		return ['application segments of unknown purpose', TPrivacyCategory::UnknownBlock, 'not a carrier this library knows'];
	}

	/**
	 * Tells whether an application segment is the picture's own and no metadata: Adobe's
	 * APP14, which says how the colors of the scan are stored -- any other APP14 is a
	 * vendor's own -- and a box of JPEG XT ({@see XtBoxTypes}), a layer of the picture in
	 * the framing JUMBF shares.  A scrub keeps both, and {@see setImage()} replaces them
	 * with the pixels they describe.
	 * @param int $marker The marker byte.
	 * @param string $payload The segment payload.
	 * @return bool Whether a decoder reads the segment to show the picture.
	 */
	protected static function isPictureSegment(int $marker, string $payload): bool
	{
		if ($marker === self::APP14) {
			return strlen($payload) >= 12 && str_starts_with($payload, 'Adobe');
		}
		return $marker === self::APP11 && strlen($payload) >= 16 && str_starts_with($payload, self::JUMBF_IDENTIFIER)
			&& in_array(substr($payload, 12, 4), static::XtBoxTypes, true);
	}

	/**
	 * Tells whether a segment outside the application markers is one the picture is made
	 * of or a comment: a frame header, a table, the restart interval, the number of lines,
	 * the two segments of a hierarchical picture.  `EXP` holds one byte by its definition,
	 * and one holding more is not that segment.  What is left is `JPG` and `JPG0` to
	 * `JPG13`, which the standard reserves, and the markers below `SOF0`.
	 * @param int $marker The marker byte.
	 * @param int $length The length of the segment's payload.
	 * @return bool Whether a decoder of the picture, or {@see getComment()}, reads the segment.
	 */
	protected static function isPictureMarker(int $marker, int $length): bool
	{
		return match (true) {
			$marker === self::JPG => false,
			$marker >= self::SOF0 && $marker <= self::SOF15 => true,   // the frames, and the Huffman and arithmetic tables among them
			$marker === self::EXP => $length === 1,
			default => in_array($marker, [self::SOS, self::DQT, self::DNL, self::DRI, self::DHP, self::COM], true),
		};
	}

	/**
	 * Tells whether a marker is one of the two a JPEG-LS picture is decoded with, in a
	 * file that is one ({@see getIsJpegLs()}): only there, since anywhere else they are
	 * reserved and a segment under them hid whatever it liked.
	 * @param int $marker The marker byte.
	 * @return bool Whether the segment is the picture's.
	 */
	protected function isJpegLsMarker(int $marker): bool
	{
		return ($marker === self::SOF55 || $marker === self::LSE) && $this->getIsJpegLs();
	}

	/**
	 * Tells how long the payload of a segment of the picture is by its definition, where
	 * that can be told from the segment alone: Adobe's APP14 is twelve bytes, the restart
	 * interval and the number of lines two, a frame header six and three for each
	 * component, a table segment as long as the tables in it -- the conditioning of an
	 * arithmetic coder among them, two bytes a table -- and a box of JPEG XT as long as
	 * the box, after the eight bytes that number it: a box in several segments is longer
	 * than each of them, so one that holds more than its box holds what no reader looks
	 * at.  What a payload holds past that no decoder reads.
	 * @param int $marker The marker byte.
	 * @param string $payload The segment payload.
	 * @return ?int The length, or null where the definition gives none or the payload does
	 *   not reach it.
	 */
	protected static function definedLength(int $marker, string $payload): ?int
	{
		return match (true) {
			$marker === self::APP14 => 12,
			$marker === self::APP11 => self::xtBoxLength($payload),
			$marker === self::DRI => 2,
			$marker === self::DQT, $marker === self::DHT, $marker === self::DAC => self::tablesLength($marker, $payload),
			$marker === self::DHP, $marker === self::SOF55, self::isStartOfFrameMarker($marker) => 6 + 3 * ord($payload[5] ?? "\0"),
			default => null,
		};
	}

	/**
	 * Tells how much of a segment a decoder of the picture reads, for a stream that is not
	 * a file of its own and is judged by the same rules: a strip or a tile of a TIFF file,
	 * and the tables its strips share.  It is none of a segment under a marker the picture
	 * is not made of ({@see isPictureMarker()}, {@see isPictureSegment()}) or of a table
	 * segment that holds nothing like a table, and of any other what its definition gives
	 * it ({@see definedLength()}), a scan header being four bytes and two for each of its
	 * components and the number of lines two.  Whether the picture uses a table is not
	 * asked, since a strip and the tables it shares are each only part of a stream.
	 *
	 * Of a segment that ends before what its definition gives it nothing tells what it
	 * holds: a header that states more than is there, a restart interval of one byte, and
	 * a table segment that ends inside a table, the first in it or one after others.  A
	 * decoder may take what there is of such a table -- ImageIO does of a quantization
	 * table in a TIFF file, and shows the picture, which was blank without it.  One that
	 * ends in zeros where a table would begin holds nothing there, and is read to its end.
	 * @param int $marker The marker byte.
	 * @param string $payload The segment payload.
	 * @return ?int The leading bytes of the payload that are read, or null for a segment
	 *   that ends before what its definition gives it.
	 */
	public static function pictureLength(int $marker, string $payload): ?int
	{
		$length = strlen($payload);
		if ($marker === self::COM || (!static::isPictureMarker($marker, $length) && !static::isPictureSegment($marker, $payload))) {
			return 0;
		}
		$defined = match ($marker) {
			self::DNL => 2,
			self::SOS => 4 + 2 * ord($payload[0] ?? "\0"),
			default => static::definedLength($marker, $payload) ?? $length,
		};
		if ($defined < $length && in_array($marker, [self::DQT, self::DHT, self::DAC], true)) {
			if (strspn($payload, "\0", $defined) === $length - $defined) {
				return $length;
			}
			return ord($payload[$defined]) >> 4 > 1 ? $defined : null;   // what begins as a table does is one cut short
		}
		return $defined > $length && $marker !== self::APP11 ? null : min($length, $defined);   // a box of JPEG XT may go on in the next segment
	}

	/**
	 * Goes through the segments of a stream of JPEG tables, as the JPEGTables field of a
	 * TIFF file holds one for its strips: table segments and restart intervals, with the
	 * application segments, comments and numbers of lines among them, which decoders step
	 * over, to the first segment of any other kind -- a frame and a scan end the tables --
	 * or one that is not all there.  The fill before a marker is stepped over.
	 * @param string $tables The stream.
	 * @return \Generator<int, array{0: int, 1: string}> The marker of each segment and its
	 *   payload; none of bytes that do not begin a JPEG stream.
	 */
	public static function tableSegments(string $tables): \Generator
	{
		$length = str_starts_with($tables, "\xFF\xD8") ? strlen($tables) : 0;
		$size = 0;
		for ($at = 2; $at + 4 <= $length && $tables[$at] === "\xFF"; $at += 2 + $size) {
			$marker = ord($tables[$at + 1]);
			if ($marker === self::MARKER_PREFIX) {
				$size = -1;   // fill: the next byte is the marker
				continue;
			}
			$size = unpack('n', $tables, $at + 2)[1];
			if ($size < 2 || $at + 2 + $size > $length) {
				return;
			}
			if (!in_array($marker, [self::DQT, self::DHT, self::DAC, self::DRI, self::DNL, self::COM], true) && ($marker < self::APP0 || $marker > self::APP15)) {
				return;
			}
			yield [$marker, substr($tables, $at + 4, $size - 2)];
		}
	}

	/**
	 * Tells how far a box of JPEG XT reaches in the APP11 segment that holds it: the eight
	 * bytes that say which box and which part of it, and the box's length, in its own
	 * field or, where that is 1, in the eight bytes after its type.
	 * @param string $payload The APP11 segment payload, which holds a box of JPEG XT.
	 * @return ?int The length, or null for a box that runs to the end ({@see BMFFBox}),
	 *   states a length shorter than its header or one no segment can reach.
	 */
	private static function xtBoxLength(string $payload): ?int
	{
		$length = (int) unpack('N', $payload, 8)[1];
		if ($length === 1 && strlen($payload) >= 24 && substr($payload, 16, 4) === "\0\0\0\0") {
			$length = (int) unpack('N', $payload, 20)[1];
			return $length < 16 ? null : 8 + $length;
		}
		return $length < 8 ? null : 8 + $length;
	}

	/**
	 * Goes through the tables of a DQT, DHT or DAC segment: each is a byte that names it
	 * and a length that follows from it -- 64 values of one or two bytes, sixteen counts and
	 * the symbols they add up to, or the one byte an arithmetic coder is conditioned with.
	 * The tables are handed over one at a time and no list of them is made: a segment
	 * holds one for every two bytes of it where it is conditioning, and a list of those
	 * cost a hundred times the bytes they were read from.
	 * @param int $marker `DQT`, `DHT` or `DAC`.
	 * @param string $payload The segment payload.
	 * @return \Generator<int, array{0: int, 1: int, 2: int}> For each table that is all
	 *   there: the byte that names it, where it begins in the payload, and its length.
	 */
	protected static function tableRuns(int $marker, string $payload): \Generator
	{
		$length = strlen($payload);
		for ($at = 0; $at < $length; $at += $size) {
			$name = ord($payload[$at]);
			$size = match ($marker) {
				self::DQT => 1 + 64 * (($name >> 4) + 1),
				self::DAC => 2,
				default => 17 + array_sum(unpack('C*', substr($payload, $at + 1, 16))),
			};
			if (($name >> 4) > 1 || $at + $size > $length) {
				break;   // not a table, or one cut short: what is left is none
			}
			yield [$name, $at, $size];
		}
	}

	/**
	 * Tells where the tables of a DQT, DHT or DAC segment end: what its payload holds
	 * after the last table that is all there is no table.
	 * @param int $marker `DQT`, `DHT` or `DAC`.
	 * @param string $payload The segment payload.
	 * @return int The length of the tables together.
	 */
	protected static function tablesLength(int $marker, string $payload): int
	{
		$end = 0;
		foreach (self::tableRuns($marker, $payload) as [, $at, $size]) {
			$end = $at + $size;
		}
		return $end;
	}

	/**
	 * Notes a run of bytes that stays in a table segment.  A run that begins where the one
	 * noted before it ends is one run with it, so that tables kept one after another are
	 * a record together and not one each.
	 * @param array<int, int> &$runs The runs noted so far: where each begins, and its length.
	 * @param int $at Where the run begins in the payload.
	 * @param int $size Its length.
	 */
	private static function keepRun(array &$runs, int $at, int $size): void
	{
		$last = array_key_last($runs);
		if ($last !== null && $last + $runs[$last] === $at) {
			$runs[$last] += $size;
		} else {
			$runs[$at] = $size;
		}
	}

	/**
	 * Returns the payload of a table segment without the tables the picture is not decoded
	 * with: the tables that stay, in their order, and whatever the payload holds after the
	 * last of its tables, which is not a table to be judged as one.
	 * @param string $payload The segment payload.
	 * @param array{0: array<int, int>, 1: int, 2: int} $dead What {@see findDeadTables()}
	 *   found in it.
	 * @return ?string The payload, or null when nothing is left of it.
	 */
	private static function withoutTables(string $payload, array $dead): ?string
	{
		$parts = [];
		foreach ($dead[0] as $at => $size) {
			$parts[] = substr($payload, $at, $size);
		}
		$parts[] = substr($payload, $dead[2]);
		$left = implode('', $parts);
		return $left === '' ? null : $left;
	}

	/**
	 * Finds the tables no part of the picture is decoded with: a quantization table no
	 * component of the frame names, or that no scan takes up for a component before it is
	 * defined again or the image ends; a table of the picture's coding -- a Huffman table,
	 * or the conditioning of an arithmetic coder -- that no scan selects before it is
	 * defined again or the image ends, every scan of a progressive picture being asked for
	 * the class of table it is coded with; and every table of the coding the picture is
	 * not in, a Huffman table of an arithmetic-coded picture and the conditioning segments
	 * of a Huffman-coded one.  A text of sixty-four bytes under an unused number is a table
	 * to every reader and data to none.  The restart interval is a table of one number,
	 * which every scan takes up: a DRI segment that another defines again before a scan,
	 * or that follows the last scan of an image that ends, goes whole, and two bytes a
	 * segment otherwise spelled whatever a file liked through every scrub.
	 *
	 * A table that a later scan uses is used, wherever it is defined and whatever else its
	 * segment holds: a progressive file defines the tables of each scan as it comes to it,
	 * and those are the picture.  A quantization table is used by a scan of a component
	 * that names its number: a decoder takes the table up there, at the first scan of the
	 * component or, for one that dequantizes as it goes, at each.  In a progressive picture
	 * the table each named number holds when the image ends is used as well, since a
	 * decoder that dequantizes once every scan is in takes the tables up then.  One defined
	 * again after the scans of its components and before the end of a sequential picture
	 * is nobody's.  A scan whose header does not read is taken to use every table defined
	 * so far, and so is a scan of a component the frame does not have, and whatever would
	 * have followed in an image that does not reach its end.
	 *
	 * Nothing at all is judged in a file whose tables a decoder could take up in ways this
	 * class does not follow: one with no frame before its scan or more than one frame, a
	 * hierarchical one, or a lossless one, where which tables are used is not for the one
	 * frame header to say.
	 *
	 * The table segments and the scans are gone through once, in the order a decoder meets
	 * them, and what is kept on the way is bounded by the segments and not by the tables:
	 * the tables that wait to be used, one for each number a table can have, and the runs
	 * of bytes that stay in each segment ({@see keepRun()}).  The table segments between
	 * the scans are read one at a time, and none is held.  A record of every table was a
	 * list no ceiling had counted: a file of nothing but two-byte tables ran a report and
	 * every scrub out of memory at a hundred times its length.
	 * @param ?array{0: array<int, true>, 1: array<int, true>} $short The short headers to
	 *   judge as gone, or null for those that go ({@see findShortHeaders()}).
	 * @throws TIOException When the scan holds more parts than the part ceiling allows.
	 * @return array{0: array<int, array{0: array<int, int>, 1: int, 2: int}>, 1: array<int, array{0: array<int, int>, 1: int, 2: int}>}
	 *   For each segment that holds such a table: the runs of its payload that stay of its
	 *   tables, where each begins and its length, in order; how many bytes the tables that
	 *   go are; and where its tables end ({@see withoutTables()} makes the payload it has
	 *   without them).  The segments before the scan by their place, and those between the
	 *   scans by where each begins in the scan.
	 */
	protected function findDeadTables(?array $short = null): array
	{
		$picture = $this->tablePicture($short ?? $this->findShortHeaders());
		if ($picture === null) {
			return [[], []];
		}
		[$steps, $coding, $progressive, $components, $ended] = $picture;
		$named = [];   // the numbers of the quantization tables the frame names
		foreach ($components as $tables) {
			$named += $tables;
		}
		$kept = [];      // by step: the runs of the segment's tables that stay
		$ends = [];      // by step: where the tables of the segment end, which is where the segment ends when it goes whole
		$whole = [];     // the steps whose segments go whole, whatever they hold
		$waiting = [];   // the tables that nothing has used or defined again yet, by marker and name: the step, where it begins, its length
		foreach ($steps as $step => $what) {
			if (is_string($what)) {
				self::takeUpTables($what, $progressive, $components, $waiting, $kept);
			} else {
				$this->defineTables($step, $what, $coding, $named, $waiting, $kept, $ends, $whole);
			}
		}
		foreach ($waiting as $key => [$step, $at, $size]) {
			// Whatever would have followed in an image that does not reach its end; and in a
			// progressive picture the quantization tables the end of the image finds.
			if (!$ended || ($progressive && $key >> 8 === self::DQT)) {
				self::keepRun($kept[$step], $at, $size);
			}
		}
		$found = [[], []];
		foreach ($kept as $step => $runs) {
			[, , $place, $from] = $steps[$step];
			ksort($runs);
			$bytes = $ends[$step] - array_sum($runs);
			if ($bytes > 0 || isset($whole[$step])) {
				$found[$place === null ? 1 : 0][$place ?? $from] = [$runs, $bytes, $ends[$step]];
			}
		}
		return $found;
	}

	/**
	 * Gathers what {@see findDeadTables()} goes through, where the file says which tables
	 * its picture uses: a file of one frame before its scan and none after it, neither
	 * hierarchical nor lossless.  Kept apart from the walk so that neither function holds
	 * more ways through it than a branch run can count.  A header that goes with the same
	 * scrub is judged as gone: a file it made one of two frames was judged by the next
	 * scrub, which found more to remove.
	 * @param array{0: array<int, true>, 1: array<int, true>} $short The headers that go ({@see findShortHeaders()}).
	 * @throws TIOException When the scan holds more parts than the part ceiling allows.
	 * @return ?array{0: array<int, array{0: int, 1: int, 2: ?int, 3: ?int}|string>, 1: int, 2: bool, 3: array<int, array<int, true>>, 4: bool}
	 *   What a decoder meets, in order -- a table segment as its marker, the length of its
	 *   payload, and its place before the scan or where it begins in it; a scan as the
	 *   header it opens with -- the marker of the tables the scans select, whether the
	 *   picture is progressive, the quantization tables each component names, by the
	 *   component, and whether the image reaches its end; or null where nothing is judged.
	 */
	private function tablePicture(array $short): ?array
	{
		$frames = [];
		$steps = [];
		foreach ($this->getSegmentsDirect() as $place => $segment) {
			$marker = $segment['kind'] === 'raw' && !isset($short[0][$place]) ? $segment['marker'] : null;
			if ($marker === self::DHP || in_array($marker, [self::SOF3, self::SOF7, self::SOF11, self::SOF15], true)) {
				return null;
			}
			if ($marker !== null && self::isStartOfFrameMarker($marker)) {
				$frames[] = [$marker, $segment['payload']];
			} elseif (in_array($marker, [self::DQT, self::DHT, self::DAC, self::DRI], true)) {
				$steps[] = [$marker, strlen($segment['payload']), $place, null];
			}
		}
		if (count($frames) !== 1) {
			return null;
		}
		$info = $this->scanInfo();
		foreach ($info['parts'] as [$marker, $at, $size]) {
			if (isset($short[1][$at])) {
				continue;
			}
			if ($marker === self::DHP || self::isStartOfFrameMarker($marker)) {
				return null;   // a frame after the first scan: a picture of its own, with scans of its own
			}
			if ($marker === self::SOS) {
				$steps[] = $info['scans'][$at] ?? '';
			} elseif (in_array($marker, [self::DQT, self::DHT, self::DAC, self::DRI], true)) {
				$steps[] = [$marker, max(0, $size - 4), null, $at];
			}
		}
		[$frame, $header] = $frames[0];
		$coding = in_array($frame, [self::SOF9, self::SOF10, self::SOF13, self::SOF14], true) ? self::DAC : self::DHT;
		$progressive = in_array($frame, [self::SOF2, self::SOF6, self::SOF10, self::SOF14], true);
		return [$steps, $coding, $progressive, self::frameComponents($header), $info['ended']];
	}

	/**
	 * Reads which quantization table each component of a frame names.
	 * @param string $header The payload of the frame header.
	 * @return array<int, array<int, true>> The number of each component's table, by the component.
	 */
	private static function frameComponents(string $header): array
	{
		$components = [];
		for ($at = 6, $count = ord($header[5] ?? "\0"); $count > 0 && $at + 2 < strlen($header); $at += 3, $count--) {
			$components[ord($header[$at])][ord($header[$at + 2])] = true;
		}
		return $components;
	}

	/**
	 * Takes up, at a scan, the waiting tables it is decoded with: those of its coding it
	 * selects, and the quantization tables its components name.
	 * @param string $header The leading bytes of the scan header.
	 * @param bool $progressive Whether the frame is a progressive one.
	 * @param array<int, array<int, true>> $components The quantization tables each component names.
	 * @param array<int, array{0: int, 1: int, 2: int}> &$waiting The tables waiting to be used.
	 * @param array<int, array<int, int>> &$kept The runs that stay, by step.
	 */
	private static function takeUpTables(string $header, bool $progressive, array $components, array &$waiting, array &$kept): void
	{
		$selected = self::selectedTables($header, $progressive);
		$quantized = self::scanQuantizationTables($header, $components);
		foreach ($waiting as $key => [$from, $at, $size]) {
			$wanted = match ($key >> 8) {
				self::DRI => true,   // every scan is restarted at the interval it finds
				self::DQT => $quantized === null || isset($quantized[$key & 0x0F]),
				default => $selected === null || isset($selected[$key & 0xFF]),
			};
			if ($wanted) {
				self::keepRun($kept[$from], $at, $size);
				unset($waiting[$key]);
			}
		}
	}

	/**
	 * Goes through the tables of one segment: each defines its number again, leaving the
	 * table that waited under it unused, unless it is a table nothing can use -- a
	 * quantization table the frame does not name, a Huffman table of an arithmetic-coded
	 * picture, or the conditioning of a coder the picture is not coded with, whose
	 * segment goes whole.
	 * @param int $step The segment's step.
	 * @param array{0: int, 1: int, 2: ?int, 3: ?int} $segment Its marker, the length of its
	 *   payload, and its place before the scan or where it begins in it.
	 * @param int $coding The marker of the tables the scans select.
	 * @param array<int, true> $named The numbers of the quantization tables the frame names.
	 * @param array<int, array{0: int, 1: int, 2: int}> &$waiting The tables waiting to be used.
	 * @param array<int, array<int, int>> &$kept The runs that stay, by step.
	 * @param array<int, int> &$ends Where the tables of each segment end, by step.
	 * @param array<int, true> &$whole The steps whose segments go whole.
	 */
	private function defineTables(int $step, array $segment, int $coding, array $named, array &$waiting, array &$kept, array &$ends, array &$whole): void
	{
		[$marker, $length, $place, $from] = $segment;
		$kept[$step] = [];
		$ends[$step] = 0;
		if ($marker === self::DAC && $coding === self::DHT) {
			$ends[$step] = $length;   // the conditioning of a coder the picture is not coded with: all of it
			$whole[$step] = true;
			return;
		}
		if ($marker === self::DRI) {
			if ($length >= 2) {
				// A table of one number, the restart interval, which a segment of its own
				// defines again: one that no scan takes up before then goes whole.
				$ends[$step] = $length;
				$waiting[self::DRI << 8] = [$step, 0, $length];
			}
			return;
		}
		$payload = $place === null ? $this->readScan($from + 4, $length) : $this->getSegmentsDirect()[$place]['payload'];
		foreach (self::tableRuns($marker, $payload) as [$name, $at, $size]) {
			$ends[$step] = $at + $size;
			if ($marker === self::DQT) {
				$name &= 0x0F;   // the high four bits are the precision of its values
				if (!isset($named[$name])) {
					continue;   // no component of the frame names it
				}
			} elseif ($marker === self::DHT && $coding === self::DAC) {
				continue;   // a Huffman table of a picture that is coded without one
			}
			// The table that waited under the number is defined again before anything used it.
			$waiting[$marker << 8 | $name] = [$step, $at, $size];
		}
	}

	/**
	 * Tells which quantization tables a scan takes up: those its components name in the
	 * frame header, each component of the scan being named by the byte the frame gives it.
	 * @param string $header The leading bytes of the scan header ({@see ScanHeaderLength}).
	 * @param array<int, array<int, true>> $components The quantization tables each
	 *   component of the frame names, by the component.
	 * @return ?array<int, true> The numbers of the tables, or null for a header that does
	 *   not read as one or names a component the frame does not have.
	 */
	private static function scanQuantizationTables(string $header, array $components): ?array
	{
		$count = ord($header[0] ?? "\0");
		if ($count < 1 || $count > 4 || strlen($header) < 2 * $count + 4) {
			return null;
		}
		$tables = [];
		for ($at = 1; $at < 2 * $count; $at += 2) {
			$named = $components[ord($header[$at])] ?? null;
			if ($named === null) {
				return null;
			}
			$tables += $named;
		}
		return $tables;
	}

	/**
	 * Tells which tables of its coding a scan is decoded with -- Huffman tables, or the
	 * conditioning of an arithmetic coder, which a scan selects by the same two numbers --
	 * from the header it opens with: for each of its components the DC table and the AC
	 * table.  A scan of a progressive picture uses one class of them or none: the DC
	 * tables where it is the first pass over the DC coefficients, none where it refines
	 * them, and the AC tables where it holds AC coefficients.
	 * @param string $header The leading bytes of the scan header ({@see ScanHeaderLength}).
	 * @param bool $progressive Whether the frame is a progressive one.
	 * @return ?array<int, true> The tables, each by the byte a DHT or DAC segment names it
	 *   with -- the class in its high four bits, the number in its low -- or null for a
	 *   header that does not read as one.
	 */
	private static function selectedTables(string $header, bool $progressive): ?array
	{
		$count = ord($header[0] ?? "\0");
		if ($count < 1 || $count > 4 || strlen($header) < 2 * $count + 4) {
			return null;
		}
		$first = !$progressive || (ord($header[2 * $count + 1]) === 0 && ord($header[2 * $count + 3]) >> 4 === 0);
		$rest = !$progressive || ord($header[2 * $count + 2]) > 0;
		$selected = [];
		for ($at = 2; $at <= 2 * $count; $at += 2) {
			$byte = ord($header[$at]);
			if ($first) {
				$selected[$byte >> 4] = true;
			}
			if ($rest) {
				$selected[0x10 | ($byte & 0x0F)] = true;
			}
		}
		return $selected;
	}

	//
	// ─── Reading ─────────────────────────────────────────────────────────────
	//

	/**
	 * Walks the JPEG marker segments, reading the carriers into their objects and
	 * keeping the scan where it lies.
	 * @throws TIOException When the bytes are not a JPEG (no SOI marker).
	 */
	protected function parse(): void
	{
		$bytes = $this->getBytesDirect();
		if (!self::isJPEG($bytes)) {
			throw new TIOException('jpeg_invalid', 'missing SOI marker');
		}
		$this->_read = $bytes;
		$scan = $this->readSegments(strlen($bytes), null);
		$this->setScanPieces([[$scan, strlen($bytes) - $scan]]);
	}

	/**
	 * Lazily reads a JPEG from a seekable stream: every segment before the scan is read,
	 * but the entropy-coded scan (from the `SOS` marker to the end) is kept as a deferred
	 * range into the still-open source rather than loaded, so a JPEG far larger than memory
	 * opens for a metadata edit.  Pair it with {@see streamTo()}; the source must stay open
	 * and seekable until then.  The segments are read as {@see fromString()} reads them:
	 * the two accept and refuse the same files, and report the same of each.  What is read
	 * whole -- everything before the scan -- counts against the file ceiling
	 * ({@see TImageFile::assertHeldSize()}); whatever later needs the scan walks it a block
	 * at a time, and what would have to hold it whole is refused past that ceiling.
	 * @param mixed $stream The seekable {@see StreamInterface} or PHP stream resource.
	 * @throws TInvalidDataTypeException When the source is neither a stream nor a stream resource.
	 * @throws TIOException When the stream is not seekable or fails, the bytes lack the
	 *   SOI marker, or the segments before the scan are more than may be held.
	 * @return static The lazily parsed JPEG.
	 */
	public static function fromStreamLazy(mixed $stream): static
	{
		if (static::isStreamResource($stream)) {
			$stream = TStream::fromResource($stream, false);
		}
		if (!$stream instanceof StreamInterface) {
			throw new TInvalidDataTypeException('streamio_source_invalid', get_debug_type($stream));
		}
		return static::guardStream(static function () use ($stream): static {
			$image = Prado::createComponent(static::class);
			$image->parseStream($stream);
			$image->setSource($stream);
			return $image;
		});
	}

	/**
	 * Walks the segments of a seekable stream, reading it a block at a time for as long
	 * as there are segments and deferring the scan.
	 * @param StreamInterface $stream The seekable source.
	 * @throws TIOException When the stream is not seekable, the bytes lack the SOI marker,
	 *   or the segments before the scan are more than may be held.
	 */
	protected function parseStream(StreamInterface $stream): void
	{
		if (!$stream->isSeekable()) {
			throw new TIOException('imagefile_stream_not_seekable', 'a JPEG');
		}
		$binary = new TSourceReader($stream);
		$total = self::sourceEnd($binary);
		$binary->seek(0);
		$this->_read = $binary->readBytes(min($total, static::HeadBlockSize));
		if (!self::isJPEG($this->_read)) {
			throw new TIOException('jpeg_invalid', 'missing SOI marker');
		}
		$scan = $this->readSegments($total, function (int $need) use ($binary, $total): void {
			$held = strlen($this->_read);
			$want = min(max(static::HeadBlockSize, $need - $held), $total - $held);
			self::assertHeldSize($held + $want);   // before it is read: running out of memory is no exception
			$this->_read .= $binary->readBytes($want);
		});
		// The scan is the source's, all of it.  What was read of it on the way -- less than
		// a block -- stays held and is not looked at again: letting it go would copy
		// everything before it.
		$this->setScanPieces([new TSourceRange($stream, $scan, max(0, $total - $scan))]);
	}

	/**
	 * Walks the segments before the scan in {@see $_read}, for both readers.  Every byte
	 * between the SOI marker and the scan is recorded where it lay: as a segment, as the
	 * fill bytes before a marker, or as bytes between two segments that belong to
	 * neither -- bytes that are no marker, and markers that take no segment.  A reader
	 * that skipped the last kind wrote the file back without them, and one that took
	 * whatever two bytes came next for a marker read a segment out of the middle of
	 * another.  A segment the file ends inside is taken as far as it goes.
	 * @param int $total The length of the file.  The parts are counted against what has
	 *   been read of it, which is all of it for the reader of the whole file.
	 * @param ?\Closure $more Reads more of the file into {@see $_read}, given the length
	 *   that is wanted of it; null when all of it is there.
	 * @throws TIOException When a segment states a length under two, or the
	 *   file holds more segments than the part ceiling allows.
	 * @return int Where the scan begins: the length of what was read when there is none.
	 */
	private function readSegments(int $total, ?\Closure $more): int
	{
		$has = function (int $need) use ($more): bool {
			if ($more !== null && strlen($this->_read) < $need) {
				$more($need);
			}
			return strlen($this->_read) >= $need;
		};
		$chunks = ['icc' => [], 'irb' => [], 'jumbf' => [], 'xmpext' => []];
		$this->_sourceLength = $total;
		$parts = 0;
		$scan = null;
		$index = null;
		$region = 2;   // where the bytes not yet recorded begin
		$i = 2;
		while ($has($i + 1)) {
			if ($this->_read[$i] !== "\xFF") {
				$next = strpos($this->_read, "\xFF", $i);
				$i = $next === false ? strlen($this->_read) : $next;
				continue;
			}
			// Any marker may have FF bytes before it (ISO 10918-1, B.1.1.2): the last of a
			// run is the marker's own.
			$run = $i;
			do {
				$i += strspn($this->_read, "\xFF", $i);
			} while ($i >= strlen($this->_read) && $has($i + 1));
			if ($i >= strlen($this->_read)) {
				break;
			}
			$marker = ord($this->_read[$i++]);
			if ($marker !== self::EOI && !self::markerHasLength($marker)) {
				continue;   // it takes no segment, and is one of the bytes between two that do
			}
			$at = $i - 2;
			if ($run > $region) {
				self::assertPartCount(++$parts, strlen($this->_read), $total);
				$this->addSegment(0, 'gap', substr($this->_read, $region, $run - $region), [$region, $run - $region]);
			}
			if ($at > $run) {
				self::assertPartCount(++$parts, strlen($this->_read), $total);
				$this->addSegment(self::MARKER_PREFIX, 'fill', str_repeat("\xFF", $at - $run), [$run, $at - $run]);
			}
			$region = $at;
			if ($marker === self::EOI || $marker === self::SOS) {   // the rest of the file is the scan
				$scan = $at;
				break;
			}
			if (!$has($at + 4)) {
				break;   // a marker and no length: the last bytes of the file, kept as they are
			}
			$length = (int) unpack('n', $this->_read, $at + 2)[1];
			self::assertSegmentLength($length);
			$has($at + 2 + $length);
			$size = min(2 + $length, strlen($this->_read) - $at);
			$payload = substr($this->_read, $at + 4, $size - 4);
			self::assertPartCount(++$parts, strlen($this->_read), $total);
			if ($marker === self::APP2 && $index === null && str_starts_with($payload, self::MPF_IDENTIFIER)) {
				$index = $at + 4 + strlen(self::MPF_IDENTIFIER);   // where the header of the index begins
			}
			if (self::isStartOfFrameMarker($marker) || $marker === self::DHP) {
				$this->readStartOfFrame($payload);
			}
			$this->_reading = [$at, $size];
			$this->ingestSegment($marker, $payload, $chunks);
			$this->_reading = null;
			$i = $at + $size;
			$region = $i;
		}
		$end = strlen($this->_read);
		if ($scan === null && $end > $region) {
			self::assertPartCount(++$parts, strlen($this->_read), $total);
			$this->addSegment(0, 'gap', substr($this->_read, $region), [$region, $end - $region]);
		}
		if ($scan !== null && $index !== null) {
			$this->_mpHeader = $index;
			$this->_mpOrigin = $scan - $index;
		}
		$this->finalizeParsedChunks($chunks);
		// A frame after the first scan, or the number of lines a DNL segment states for a
		// frame that stated none, is asked of the scan when the dimensions are.
		$this->_dimensionsPending = $scan !== null && ($this->getHeightDirect() ?? 0) === 0;
		return $scan ?? $end;
	}

	/**
	 * Returns the places of the segments of one kind.
	 * @param string $kind The kind.
	 * @return int[] Their places in the list, in order.
	 */
	private function placesOfKind(string $kind): array
	{
		return array_keys(array_column($this->_segments, 'kind'), $kind, true);
	}

	/**
	 * Joins the segments of the Photoshop block, a segment at a time, so that the block is
	 * not held a second time as the list of its segments while it is put together: of
	 * each, what follows the signature of the standard form, or, of a segment of the
	 * older form, what follows its name.
	 * @param int[] $places The places of the segments, in order.
	 * @param ?int $older The place of the segment of the older form among them, or null.
	 * @return string The block.
	 */
	private function joinIrb(array $places, ?int $older): string
	{
		$block = '';
		foreach ($places as $place) {
			$payload = $this->payloadAsRead($this->_segments[$place]);
			$block .= $place === $older ? substr($payload, (int) strpos($payload, TPhotoshopIRB::ResourceSignature)) : static::IrbClass::joinSegments([$payload]);
		}
		return $block;
	}

	/**
	 * Makes segments that were taken for a carrier's the raw segments they were read as:
	 * what does not read as its place says is kept as its bytes, where a write keeps it
	 * and a report names it.
	 * @param int[] $places Their places in the list.
	 */
	private function segmentsToRaw(array $places): void
	{
		// Each where it lies in the list: made in a copy of the list, every record that
		// was changed was held twice until the copy took the place of the list.
		foreach ($places as $place) {
			$this->_segments[$place] = array_replace($this->_segments[$place], ['kind' => 'raw', 'payload' => $this->payloadAsRead($this->_segments[$place])]);
		}
		$this->setSegmentsDirect($this->_segments);
	}

	/**
	 * Reassembles the carriers that come in several segments into their objects, once the
	 * walk has recorded each segment where it lay: the ICC profile, the Photoshop block
	 * and its IPTC, the JUMBF boxes, and the extended XMP.  A segment that is no part of
	 * what its carrier reads as -- an ICC segment numbered outside its count or twice, a
	 * box that does not reassemble, an extension the main packet does not name, a block
	 * that does not parse -- becomes a raw segment again.
	 * @param array<string, mixed> $chunks What a subclass gathered during the walk; this
	 *   class gathers from the segments themselves.
	 */
	protected function finalizeParsedChunks(array $chunks): void
	{
		$this->finalizeIcc();
		$this->finalizeIrb();
		$this->finalizeJumbf();
		$places = $this->placesOfKind('xmpext');
		if ($places !== []) {
			$this->segmentsToRaw(array_values(array_diff($places, array_keys($this->mergeExtendedXmp($places)))));
		}
	}

	/**
	 * Joins the ICC profile from its segments.  Each states its number and how many there
	 * are; the profile is the ones numbered within the count the first states, each number
	 * once.  Any other is not part of it: joined by number alone, a second segment under a
	 * number replaced the first and was written back beside it all the same.
	 */
	private function finalizeIcc(): void
	{
		$chunks = [];
		$count = null;
		$stray = [];
		foreach ($this->placesOfKind('icc') as $place) {
			$payload = $this->payloadAsRead($this->_segments[$place]);
			$number = ord($payload[12]);
			$count ??= ord($payload[13]);
			if (ord($payload[13]) !== $count || $number < 1 || $number > $count || isset($chunks[$number])) {
				$stray[] = $place;
				continue;
			}
			$chunks[$number] = substr($payload, 14);
		}
		$this->segmentsToRaw($stray);
		if ($chunks !== []) {
			ksort($chunks);
			$this->_iccAsRead = implode('', $chunks);
			$this->setICCProfileDirect($this->_iccAsRead);
		}
	}

	/**
	 * Reads the Photoshop block from its segments, and takes the record set it holds for
	 * the file's.  A segment of the older form ({@see isIptc()}) that holds the record set
	 * and more resources beside it, where no block of the standard form holds a set, is a
	 * part of the block: read only as the set, the other resources were dropped by the
	 * first write of it, and a scrub by category never reached them.  It is read as the
	 * resources after its own name, written back as it was read while the block is, and
	 * as the standard form once the block is changed.  One that holds the set alone stays
	 * the set, which loses nothing written in the standard form.
	 */
	private function finalizeIrb(): void
	{
		$places = $this->placesOfKind('irb');
		$irb = $places === [] ? false : static::IrbClass::parse($this->joinIrb($places, null));
		$older = $this->placesOfKind('iptc')[0] ?? null;
		if ($older !== null && ($irb === false || $irb->getIPTC() === null)) {
			$payload = $this->payloadAsRead($this->_segments[$older]);
			$own = static::IrbClass::parse(substr($payload, (int) strpos($payload, TPhotoshopIRB::ResourceSignature)));
			$joined = array_merge($places, [$older]);
			sort($joined);
			$whole = $own !== false && count($own->getResources()) > 1 ? static::IrbClass::parse($this->joinIrb($joined, $older)) : false;
			if ($whole !== false) {
				$this->_segments[$older] = array_replace($this->_segments[$older], ['kind' => 'irb', 'payload' => isset($this->_segments[$older]['read']) ? '' : $payload]);
				$this->setSegmentsDirect($this->_segments);
				[$places, $irb] = [$joined, $whole];
			}
		}
		if ($places === []) {
			return;
		}
		if ($irb === false) {
			// Not read, and so not written from what was read: the segments stay as they
			// came, where a block that reads as absent was a block the first write dropped.
			$this->segmentsToRaw($places);
			return;
		}
		$this->_irb = $irb;
		$this->_irbPrint = self::irbFingerprint($irb);
		// The record set the block holds is the file's.  A segment of the older form that
		// was read as it went by is then a second copy, kept as the bytes it is; where the
		// block holds none, that segment's set stands.
		$iptc = $irb->getIPTC();
		if ($iptc !== null) {
			$this->setIptcDirect($iptc);
			$this->segmentsToRaw($this->placesOfKind('iptc'));
		}
	}

	/**
	 * Tells a Photoshop block apart from any other by what it holds: the number, the name
	 * and the data of each resource in order, and how many bytes it holds that are no
	 * resource's ({@see TPhotoshopIRB::getLooseLength()}), which is all the block is
	 * written from.  It is taken when the block is read and again when it is written, and
	 * where the two are the same the segments it was read from are written.  Composing
	 * the block a second time to compare held it several times over, for a block as long
	 * as the file.  The loose bytes are told by their number alone: nothing changes them
	 * but a scrub that drops them, and written as read the block kept what was dropped.
	 * @param TPhotoshopIRB $irb The block.
	 * @return string The fingerprint.
	 */
	private static function irbFingerprint(TPhotoshopIRB $irb): string
	{
		$hash = hash_init('sha256');
		foreach ($irb->getResources() as $resource) {
			hash_update($hash, pack('nNN', $resource->getId(), strlen($resource->getName()), strlen($resource->getData())) . $resource->getName());
			hash_update($hash, $resource->getData());
		}
		hash_update($hash, pack('J', $irb->getLooseLength()));
		return hash_final($hash, true);
	}

	/**
	 * Reassembles the JUMBF boxes from the APP11 segments.  The framing is shared with
	 * JPEG XT (ISO/IEC 18477-3), where a box is its type and its instance number
	 * together, so that is what its fragments are gathered by; each repeats the length
	 * and the type, with the eight-byte length where the box has one, and states its
	 * place in the sequence.  A box that reassembles -- every fragment under the same
	 * header, no place taken twice, and the bytes one box and nothing more -- is read as
	 * a box, unless its type is one of JPEG XT's ({@see XtBoxTypes}), which are layers of
	 * the picture.  The segments of any other stay as they are.
	 *
	 * The boxes are parts of the file, at every depth, and are counted with its segments
	 * against the one {@see TImageFile::getPartAllowance() part allowance} of the bytes
	 * read: a box whose boxes the file has no room left for is not read, and its segments
	 * stay as they are, where a report names them and a scrub of unread carriers removes
	 * them.  Counted box by box, each against its own bytes, a file of half a megabyte
	 * held seventy thousand boxes and ran out of memory being opened.  And a box is put
	 * together from the bytes of the file one box at a time: gathered first as the
	 * fragments of every box, the boxes were held twice over before one was read.  What is
	 * kept of a box until then is the header its fragments repeat and the place of each,
	 * since a file can hold a box to a segment.
	 *
	 * The fragments are sorted by box and by their number in the sequence, and a number
	 * taken twice is found beside its twin: kept in tables keyed by what the file states,
	 * numbers sixty-five thousand apart shared a slot, and a file of half a megabyte took
	 * seconds to open.
	 */
	private function finalizeJumbf(): void
	{
		// What a fragment opens with: the identifier, the instance number, its place in
		// the sequence, and the header of the box.  Each is kept as the type and the
		// instance number of its box, its number and its place, in a string that sorts
		// as they do, with the header by its place.
		$fragments = [];
		$headers = [];
		$stray = [];
		foreach ($this->placesOfKind('jumbf') as $place) {
			$head = $this->payloadPart($this->_segments[$place], 0, 24);
			$header = substr($head, 8, 4) === "\0\0\0\1" ? 16 : 8;
			if (strlen($head) < 8 + $header) {
				$stray[] = $place;
				continue;
			}
			$fragments[] = substr($head, 12, 4) . substr($head, 2, 2) . substr($head, 4, 4) . pack('N', $place);
			$headers[$place] = substr($head, 8, $header);
		}
		$fragments = static::sortList($fragments, SORT_STRING);
		// The boxes, each its first place in the file, its key, the header its fragments
		// repeat, whether they are sound -- each under that header, and no number taken
		// twice -- and their places in the order of the sequence.
		$groups = [];
		$last = null;
		foreach ($fragments as $at => $fragment) {
			$key = substr($fragment, 0, 6);
			$place = (int) unpack('N', $fragment, 10)[1];
			if ($last === null || $groups[$last][1] !== $key) {
				$groups[] = [$place, $key, $headers[$place], true, []];
				$last = array_key_last($groups);
			} elseif ($groups[$last][2] !== $headers[$place] || substr($fragments[$at - 1], 0, 10) === substr($fragment, 0, 10)) {
				$groups[$last][3] = false;   // under another header, or in a place that is taken: no part of a box, and the box is none
			}
			$groups[$last][0] = min($groups[$last][0], $place);
			$groups[$last][4][] = $place;
		}
		unset($fragments, $headers);
		usort($groups, static fn (array $one, array $other): int => $one[0] <=> $other[0]);   // in the order the boxes begin in the file
		$boxes = [];
		$count = count($this->_segments);
		foreach ($groups as [, $key, $header, $sound, $places]) {
			$box = null;
			if ($sound && !in_array(substr($key, 0, 4), static::XtBoxTypes, true)) {
				$bytes = $header;
				foreach ($places as $place) {
					$bytes .= $this->payloadPart($this->_segments[$place], 8 + strlen($header));
				}
				$box = $this->readJumbfBox($bytes, $count);
			}
			if ($box === null) {
				array_push($stray, ...$places);
				continue;
			}
			$boxes[] = $box;
		}
		unset($groups);
		sort($stray);
		$this->segmentsToRaw($stray);
		$this->_jumbfBoxes = $boxes;
		$this->_boxParts = $count - count($this->_segments);
		$this->_jumbfPrint = $this->jumbfFingerprint();
	}

	/**
	 * Reads the bytes a group of APP11 segments reassembles to as the one JUMBF box they
	 * are, where the file has room left for the boxes it is made of.  The boxes are
	 * counted before any is made ({@see TBMFFBox::countSequence()}), so that a box that is
	 * not read costs nothing.
	 * @param string $bytes The bytes of the box, its header first.
	 * @param int &$count The parts of the file counted so far: its segments, and the boxes
	 *   read before this one.  The boxes of this one are added where it is read.
	 * @return ?TJUMBFBox The box, or null where the bytes are not one box and nothing
	 *   more, or hold more boxes than the part allowance of the file has left.
	 */
	private function readJumbfBox(string $bytes, int &$count): ?TJUMBFBox
	{
		$held = strlen($this->_read);
		if (!self::allowsPartCount($count + static::JumbfBoxClass::countSequence($bytes), $held, $this->_sourceLength)) {
			return null;
		}
		$counted = $count;
		[$read, $rest] = static::JumbfBoxClass::parseSequence($bytes, 0, $counted, $held, $this->_sourceLength);
		if (count($read) !== 1 || $rest !== '') {
			return null;   // a box cut short, or one with something after it
		}
		$count = $counted;
		return $read[0];
	}
	/**
	 * Tells the JUMBF boxes apart from any others by the bytes they are written as.
	 * @return string The fingerprint.
	 */
	private function jumbfFingerprint(): string
	{
		$hash = hash_init('sha256');
		foreach ($this->_jumbfBoxes as $box) {
			foreach ($box->toParts() as $part) {
				hash_update($hash, $part);
			}
		}
		return hash_final($hash, true);
	}

	/**
	 * Reassembles the extended-XMP segments and merges their properties into the main
	 * packet, so a packet that outgrew one segment reads back as a single XMP.  Each
	 * segment carries the 32-character digest of the whole extended packet, its total
	 * length, and this chunk's offset.
	 *
	 * Only the packet the main one names in `xmpNote:HasExtendedXMP` is its extension, and
	 * only when every byte of it arrived (XMP Part 3, 1.1.3.1).  Any other is what an editor
	 * that rewrote the main packet left behind: it is not read, and stays in the file as
	 * the segments it is, where a report names it and a scrub of what is unread removes it.
	 * The digest is matched as a name and not recomputed from the text: writers in the wild
	 * name their packets with digests of something else, and refusing those would lose
	 * metadata that every other reader accepts.
	 *
	 * The segments are read where they lie in the bytes of the file, the forty bytes each
	 * opens with first and its text only as the packet is joined: gathered as a list of
	 * their payloads, the packet was held once more for as long as it was being read.
	 * @param int[] $places The places of the extension segments in the list of segments.
	 * @return array<int, true> The places of the segments that were merged: none when the
	 *   packet was not read.
	 */
	protected function mergeExtendedXmp(array $places): array
	{
		$main = $this->readXmp();
		$wanted = $main?->getProperty(TXMP::NS_NOTE, 'HasExtendedXMP');
		if (!is_string($wanted)) {
			return [];
		}
		$skip = strlen(self::XMP_EXTENSION_IDENTIFIER);
		$parts = [];
		$total = null;
		foreach ($places as $place) {
			$head = $this->payloadPart($this->_segments[$place], $skip, 40);
			if (strlen($head) < 40 || substr($head, 0, 32) !== $wanted) {
				continue;
			}
			['total' => $total, 'offset' => $offset] = unpack('Ntotal/Noffset', substr($head, 32, 8));
			$parts[] = [$offset, $place];
		}
		// In the order of their offsets, a second chunk at an offset being no part of the
		// packet; found beside the first, and not in a table keyed by the offsets, whose
		// slots offsets sixty-five thousand apart shared.
		$parts = static::sortList($parts);
		$merged = [];
		$text = '';   // joined out of the bytes of the file, and let go below once it has been read
		foreach ($parts as $at => [$offset, $place]) {
			if ($at === 0 || $parts[$at - 1][0] !== $offset) {
				$merged[$place] = true;
				$text .= $this->payloadPart($this->_segments[$place], $skip + 40);
			}
		}
		unset($parts);
		$extended = strlen($text) === $total ? static::XmpClass::parse($text, $this->getHeldSize()) : false;
		if ($extended === false) {
			return [];
		}
		$this->_extendedXmpDigestMatches = strtoupper(md5($text)) === strtoupper($wanted);
		unset($text);
		// What the two hold that the merged packet does not, the segments written as they
		// were read still hold: told by the properties of the two against those of the
		// one, the name of the extension among them, and by what the extension holds that
		// is no property and that the merge does not carry, whatever a scrub would remove
		// it under.  A property of no known purpose, and markup inside a description the
		// merge carries, are merged like any other, and the packet reports them.
		$before = self::countXmpProperties($main) + self::countXmpProperties($extended) - 1;
		$loose = $extended->countMarkupLostByMerge($main) > 0;
		$main->merge($extended);
		$main->removeProperty(TXMP::NS_NOTE, 'HasExtendedXMP');
		$this->_extendedXmpExcess = $loose || $before > self::countXmpProperties($main);
		$this->setXmpText($main->toPacketText());
		$this->_extendedXmpInHand = true;
		return $merged;
	}

	/**
	 * Sorts what a file numbers or names -- the fragments of a JUMBF box, the parts of an
	 * extended packet -- as a list.  Kept in a table keyed by those numbers or names, the
	 * keys a file chooses can all fall to one slot of PHP's hash table, and storing them
	 * costs the square of their count: 26,000 segments took a second and a half to open.
	 * A list costs what any numbers do.
	 * @param array<int, mixed> $list The list.
	 * @param int $flags The flags of {@see sort()}.
	 * @return array<int, mixed> The list, sorted.
	 */
	protected static function sortList(array $list, int $flags = SORT_REGULAR): array
	{
		sort($list, $flags);
		return $list;
	}

	/**
	 *
	 * attributes but for those of RDF itself, a field of a structure among them.
	 * @param TXMP $xmp The packet.
	 * @return int How many.
	 */
	private static function countXmpProperties(TXMP $xmp): int
	{
		$count = 0;
		foreach (self::xmpElements($xmp) as $element) {
			if ($element->namespaceURI !== TXMP::NS_RDF || $element->localName !== 'Description') {
				continue;
			}
			foreach ($element->attributes as $attribute) {
				$count += $attribute->namespaceURI !== null && $attribute->namespaceURI !== TXMP::NS_RDF ? 1 : 0;
			}
			foreach ($element->childNodes as $child) {
				$count += $child instanceof \DOMElement ? 1 : 0;
			}
		}
		return $count;
	}

	/**
	 * Finds the children of an element that are an element of RDF of the given name.
	 * @param \DOMElement $element The element.
	 * @param string $name The local name.
	 * @return \Generator<int, \DOMElement> The children.
	 */
	private static function childElements(\DOMElement $element, string $name): \Generator
	{
		foreach ($element->childNodes as $child) {
			if ($child instanceof \DOMElement && $child->namespaceURI === TXMP::NS_RDF && $child->localName === $name) {
				yield $child;
			}
		}
	}

	/**
	 * Goes through the elements of a packet, each once, by their children: a list of
	 * them by name is walked from its start for each element it hands out.
	 * @param \DOMElement|TXMP $from The packet, or the element whose own are wanted.
	 * @return \Generator<int, \DOMElement> The elements, the first given first.
	 */
	private static function xmpElements(TXMP|\DOMElement $from): \Generator
	{
		$pending = [$from instanceof TXMP ? $from->getDom()->documentElement : $from];
		while ($pending !== []) {
			$element = array_pop($pending);
			if ($element instanceof \DOMElement) {
				yield $element;
				foreach ($element->childNodes as $child) {
					$pending[] = $child;
				}
			}
		}
	}

	/**
	 * Classifies one segment (JFIF, JFXX, EXIF, XMP, Meta, Photoshop IRB/IPTC, ICC, JUMBF,
	 * picture info, or raw) and records it in order.  A segment under a carrier's
	 * identifier that does not read as the carrier is recorded raw, so that it is written
	 * back and a report names it.  Subclasses override to recognize more markers; call the
	 * parent for the default handling.
	 * @param int $marker The marker byte.
	 * @param string $payload The segment payload.
	 * @param array<string, mixed> &$chunks What a subclass gathers of the carriers that
	 *   come in several segments, for its {@see finalizeParsedChunks()}.
	 */
	protected function ingestSegment(int $marker, string $payload, array &$chunks): void
	{
		// A carrier that comes in several segments is read from them once all are known;
		// each is recorded where it lay, and holds its bytes itself only where it was not
		// read from the file.
		$held = $this->_reading === null ? $payload : '';
		if ($marker === self::APP1 && !$this->hasSegmentKind('exif') && str_starts_with($payload, TEXIF::ExifSignature)) {
			// A malformed EXIF block is kept as a raw segment so the file still round-trips.
			try {
				$exif = static::ExifClass::fromSegment($payload);
			} catch (TIOException $e) {
				$exif = false;
			}
			$this->_exif = $exif === false ? null : $exif;   // as read: it is not measured against what it was read from
			$this->addSegment($marker, $exif === false ? 'raw' : 'exif', $exif === false ? $payload : '');
			return;
		} elseif ($marker === self::APP1 && !$this->hasSegmentKind('xmp') && str_starts_with($payload, self::XMP_IDENTIFIER)) {
			$this->setXmpText(substr($payload, strlen(self::XMP_IDENTIFIER)));
			$this->addSegment($marker, 'xmp');
			return;
		} elseif ($marker === self::APP1 && str_starts_with($payload, self::XMP_EXTENSION_IDENTIFIER)) {
			$this->addSegment($marker, 'xmpext', $held);   // merged into the main packet after the walk
			return;
		} elseif ($marker === self::APP3 && !$this->hasSegmentKind('meta') && str_starts_with($payload, TEXIF::MetaSignature)) {
			try {
				$meta = static::ExifClass::fromSegment($payload);
			} catch (TIOException $e) {
				$meta = false;
			}
			$this->_meta = $meta === false ? null : $meta;
			$this->addSegment($marker, $meta === false ? 'raw' : 'meta', $meta === false ? $payload : '');
			return;
		} elseif ($marker === self::APP11 && str_starts_with($payload, self::JUMBF_IDENTIFIER)) {
			$this->addSegment($marker, 'jumbf', $held);
			return;
		} elseif ($marker === self::APP13 && str_starts_with($payload, TPhotoshopIRB::Signature)) {
			$this->addSegment($marker, 'irb', $held);
			return;
		} elseif ($marker === self::APP2 && strlen($payload) > 14 && str_starts_with($payload, static::ICC_IDENTIFIER)) {
			$this->addSegment($marker, 'icc', $held);
			return;
		}
		$carrier = false;
		$kind = 'raw';
		if ($marker === self::APP0 && !$this->hasSegmentKind('jfif') && TJFIF::isJFIF($payload)) {
			$carrier = static::JfifClass::parse($payload);
			$kind = 'jfif';
		} elseif ($marker === self::APP0 && !$this->hasSegmentKind('jfxx') && TJFXX::isJFXX($payload)) {
			$carrier = static::JfxxClass::parse($payload);
			$carrier = $carrier === false || $carrier->toBinary() === false ? false : $carrier;   // a thumbnail in no form this class writes
			$kind = 'jfxx';
		} elseif ($marker === self::APP12 && !$this->hasSegmentKind('pictureinfo') && TPictureInfo::isPictureInfo($payload)) {
			$carrier = static::PictureInfoClass::parse($payload);
			$kind = 'pictureinfo';
		} elseif ($marker === self::APP13 && !$this->hasSegmentKind('iptc') && $this->isIptc($payload)) {
			$datasets = static::olderForm($payload);   // reading narrows what it is given to the datasets
			$carrier = static::IptcClass::parse($datasets);
			$kind = 'iptc';
		}
		if ($carrier === false) {
			$this->addSegment($marker, 'raw', $payload);
			return;
		}
		match ($kind) {
			'jfif' => $this->_jfif = $carrier,
			'jfxx' => $this->_jfxx = $carrier,
			'pictureinfo' => $this->_pictureInfo = $carrier,
			default => $this->setIptcDirect($carrier),
		};
		// The older form of an IPTC segment is kept, should a Photoshop block prove to
		// hold the set.
		$this->addSegment($marker, $kind, $kind === 'iptc' ? $payload : '');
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
	 * start-of-frame declared a height of 0.  It means something only then: before any
	 * frame it stated a height of its own, and the frame that followed was not read for
	 * its width.  Layout: number of lines (2).
	 * @param string $payload The DNL segment payload.
	 */
	protected function readDefineNumberOfLines(string $payload): void
	{
		if ($this->getHeightDirect() === 0 && strlen($payload) >= 2) {
			$this->setHeightDirect((ord($payload[0]) << 8) | ord($payload[1]));
		}
	}

	/**
	 * Indicates whether an APP13 payload carries an IPTC resource: one of the older form
	 * ({@see olderForm()}), which leads with the record set.
	 * @param string $payload The APP13 segment payload.
	 * @return bool Whether the payload is a Photoshop IPTC block.
	 */
	protected function isIptc(string $payload): bool
	{
		$copy = static::olderForm($payload);
		$length = TPhotoshop8BIM::iptcDecode($copy);
		return $length !== false && $length !== null;
	}

	/**
	 * Reads an APP13 payload under {@see PS25_IDENTIFIER} as the older form of the block
	 * that opens {@see PS25_SIGNATURE}, which is the form the rest of this class reads:
	 * the name, and what stands before the first resource within
	 * {@see PS25_HEADER_BYTES} of it, put aside.  Under that name a segment was one of no
	 * known purpose, kept by a scrub of the place its record set held.  Any other payload
	 * is as it is; and the segment is written as the bytes it is while it is as read.
	 * @param string $payload The APP13 segment payload.
	 * @return string The payload as it is read.
	 */
	protected static function olderForm(string $payload): string
	{
		if (!str_starts_with($payload, self::PS25_IDENTIFIER)) {
			return $payload;
		}
		$start = strlen(self::PS25_IDENTIFIER);
		$at = strpos(substr($payload, 0, $start + self::PS25_HEADER_BYTES + strlen(TPhotoshopIRB::ResourceSignature)), TPhotoshopIRB::ResourceSignature, $start);
		return self::PS25_SIGNATURE . substr($payload, $at === false ? $start : $at);
	}

	/**
	 * Tells how much of an APP13 segment of the older form ({@see isIptc()}) its record
	 * set is read from: the signature, the resource that holds the set -- found as
	 * {@see Photoshop8BIM::iptcDecode()} finds it -- and the pad byte that makes its data
	 * an even length.  What the segment holds after that no reader looks at.
	 * @param string $payload The APP13 segment payload, which is of the older form.
	 * @return int The length, which is the payload's where the resource runs past it.
	 */
	protected static function olderFormLength(string $payload): int
	{
		$older = static::olderForm($payload);
		$at = (int) strpos($older, pack('n', TPhotoshop8BIM::IPTCData));
		$at = (int) strpos($older, "\0", $at + 2) + 1;
		$at += $at & 1;
		$length = (int) unpack('N', $older, $at)[1];
		return min(strlen($payload), strlen($payload) - strlen($older) + $at + 4 + $length + ($length & 1));
	}

	//
	// ─── Writing ─────────────────────────────────────────────────────────────
	//

	/**
	 * Rebuilds the JPEG: each segment as it was read where it is as it was read, the
	 * carriers that were changed composed from their objects, and the scan as it lies.
	 * @throws TIOException When the file was opened lazily and what it left
	 *   in its source is more than may be read whole.
	 * @return string The composed JPEG bytes.
	 */
	protected function compose(): string
	{
		$pieces = $this->composeParts();
		$this->assertReadable(self::deferredIn($pieces));
		return $this->joinParts($pieces);
	}

	/**
	 * Writes the JPEG to a target, rebuilding the (loaded or edited) segments and copying
	 * the deferred entropy scan straight from the source in bounded memory, so a JPEG opened
	 * with {@see fromStreamLazy()} is rewritten around a metadata edit without holding its
	 * pixels.  It writes the bytes {@see toBinary()} would, the index of a Multi-Picture
	 * file corrected as it is there.
	 * @param mixed $target A writable {@see StreamInterface} or PHP stream resource.
	 * @throws TInvalidDataTypeException When the target is neither.
	 * @throws TIOException When the target stops accepting bytes, or the source of a
	 *   lazily opened file fails.
	 * @return int The number of bytes written.
	 */
	public function streamTo(mixed $target): int
	{
		if (static::isStreamResource($target)) {
			$target = TStream::fromResource($target, false);
		}
		if (!$target instanceof StreamInterface) {
			throw new TInvalidDataTypeException('streamio_target_invalid', get_debug_type($target));
		}
		static::assertNotSource($target, $this->getSource());
		return static::guardStream(function () use ($target): int {
			$written = 0;
			foreach (self::mergeWindows($this->composeParts()) as $piece) {
				if ($piece instanceof TSourceRange) {
					$written += $piece->writeTo($target);
				} elseif (is_string($piece)) {
					$written += static::writeBytes($target, $piece);
				} else {
					for ($at = $piece[0], $end = $piece[0] + $piece[1]; $at < $end; $at += self::ReadSize) {
						$written += static::writeBytes($target, substr($this->_read, $at, min(self::ReadSize, $end - $at)));
					}
				}
			}
			return $written;
		});
	}

	/**
	 * Writes the file's record set into its Photoshop block, where it has one, which is where
	 * the two are written -- but a resource that did not read as a set stays where it is:
	 * there being no set to write is then no reason to remove it.
	 */
	private function syncIptc(): void
	{
		$irb = $this->getPhotoshopIRB();
		$iptc = $this->getIptcDirect();
		if ($irb !== null && ($iptc !== null || !$irb->getHasUnreadIptc())) {
			$irb->setIPTC($iptc);
		}
	}

	/**
	 * Tells whether the record set lies in the Photoshop block, which then holds it as it now
	 * is: wherever the file has a block.  A set that has none to be written into is laid out
	 * once here, as the block lays out its own: that completes a set built from nothing, so
	 * a scrub finds the date, the number and the sender a write gives one.  Left to the
	 * write, they were put into the file after it had been cleaned.
	 *
	 * A set that cannot be written as it is -- text read unconverted, and text put beside
	 * it that its character set cannot be shown to hold -- is one that was read, which a
	 * write completes with nothing.  It is left to be cleaned, and can be written once what
	 * stood in the way is gone: refused here, it kept the whole file from being cleaned.
	 * What the block holds is then the set as it was read, cleaned and counted by itself.
	 * @return bool Whether it does.
	 */
	protected function isIptcInBlock(): bool
	{
		try {
			$this->syncIptc();
			if ($this->getPhotoshopIRB() !== null) {
				return true;
			}
			$this->getIptcDirect()?->toBinary(null, false);
		} catch (TIOException) {
			// Written, or refused, by the write.
		}
		return false;
	}

	/**
	 * Gathers what the file is written from, in order: a place in the bytes that were
	 * read for whatever is as it was read, the bytes of whatever is not, and the runs of
	 * the scan.  Both writers write these, so what one writes the other does.
	 *
	 * The index of a Multi-Picture file states where each further image lies from its own
	 * header, and how long the first image is: both move when a segment before the scan
	 * changes, and the index is corrected for it here.  It is in the coordinates of the
	 * bytes that were read, and is shifted by how far the scan has moved and the first
	 * image grown -- by nothing for a file that was only read, which is why that file is
	 * still written byte for byte, a faulty index included.
	 * @return array<int, array{0: int, 1: int}|string|TSourceRange> The pieces.
	 */
	protected function composeParts(): array
	{
		$this->syncIptc();
		$pieces = [$this->_read === '' ? $this->markerBytes(self::SOI) : [0, 2], $this->composeInjectedHead()];
		$emitted = [];
		$asRead = [];
		$index = null;
		$indexPayload = '';
		$fill = null;
		$bare = self::pieceLength($pieces[1]) === 0;   // nothing written after the start of the image yet
		$held = [];
		foreach ($this->getSegmentsDirect() as $segment) {
			if ($index === null && $this->_mpOrigin !== null && $this->isMultiPictureIndex($segment)) {
				$index = count($pieces);   // where its piece goes: stray bytes held back come after it
				$indexPayload = $segment['payload'];
			}
			$piece = $this->segmentPiece($segment, $emitted, $asRead);
			if ($fill !== null && self::pieceLength($piece) === 0) {
				$pieces[$fill] = '';   // the fill bytes go with a segment that is not written
			}
			if ($bare && $segment['kind'] === 'gap' && ($segment['read'][0] ?? 0) !== 2) {
				// Stray bytes the segments before them no longer stand ahead of: right after
				// the start of the image, they hide the file from every reader that knows a
				// JPEG by a marker there.  They wait for the next segment.
				$held[] = $piece;
				continue;
			}
			$fill = $segment['kind'] === 'fill' ? count($pieces) : null;
			$pieces[] = $piece;
			if ($segment['kind'] !== 'fill' && self::pieceLength($piece) > 0) {
				$bare = false;
				array_push($pieces, ...$held);
				$held = [];
			}
		}
		array_push($pieces, ...$held);
		if ($index !== null) {
			$lengths = array_map(self::pieceLength(...), $pieces);
			$head = array_sum($lengths);
			$header = array_sum(array_slice($lengths, 0, $index)) + 4 + strlen(self::MPF_IDENTIFIER);
			$payload = $indexPayload;
			$shifted = $this->shiftMultiPictureIndex($payload, $head - $header - $this->_mpOrigin, $head - $this->_mpHeader - $this->_mpOrigin);
			if ($shifted !== $payload) {
				$pieces[$index] = $this->segmentBytes(self::APP2, $shifted);
			}
		}
		array_push($pieces, ...$this->_scan);
		return $pieces;
	}

	/**
	 * Returns what one segment is written from: the place it was read from where it is
	 * as it was read, and its bytes composed otherwise.  A carrier that was only read is
	 * then written as it was, and not laid out afresh the way this library would lay it
	 * out; one that was changed in any way is written as composed.
	 * @param array{marker: int, kind: string, payload: string, read?: array{0: int, 1: int}} $segment The segment.
	 * @param array<string, true> &$emitted The carriers that were composed already, by the kind of their segments.
	 * @param array<string, bool> &$asRead Whether each carrier is as it was read, by the kind of its segments.
	 * @return array{0: int, 1: int}|string The place in the bytes that were read, or the bytes.
	 */
	private function segmentPiece(array $segment, array &$emitted, array &$asRead): array|string
	{
		$kind = $segment['kind'];
		// A record that says where it was read is held there: the list is kept to that
		// ({@see withPlacesThatHold()}), and a change to what it holds is made in a new list.
		if (isset($segment['read']) && (in_array($kind, ['raw', 'fill', 'gap'], true) || ($asRead[$kind] ??= $this->isAsRead($kind)))) {
			return $segment['read'];
		}
		return $this->composeSegment($segment, $emitted);
	}

	/**
	 * Tells whether a carrier is as it was read, so that the segments it was read from
	 * are what is written for it.  Each is asked in the way that costs least: a profile
	 * and a packet are the text they were read as or are not -- a packet that was read
	 * with an extension is the one in hand, or has its fingerprint
	 * ({@see isExtendedXmpAsRead()}); a Photoshop block and the
	 * JUMBF boxes are told by a fingerprint taken when they were read; and a block small
	 * enough to hold twice -- Exif, JFIF, JFXX, picture info, the older form of IPTC --
	 * is as read where it composes to its segment, or to what its segment read again
	 * composes to.  Never is a carrier as read once bytes of its segments were asked to
	 * go, which the segments hold still.
	 * @param string $kind The kind of the carrier's segments.
	 * @return bool Whether every segment of the kind is to be written as it was read.
	 */
	protected function isAsRead(string $kind): bool
	{
		$first = $this->firstAsRead($kind);
		if ($first === null) {
			return false;
		}
		$read = $this->payloadAsRead($first);
		switch ($kind) {
			case 'exif':
			case 'meta':
				$block = $kind === 'exif' ? $this->getEXIF() : $this->getMeta();
				return $block !== null && $this->isBlockAsRead($first, $block, $block->toSegment());
			case 'xmp':
				return $this->_extendedXmpInHand || $this->_extendedXmpPrint !== null
					? $this->isExtendedXmpAsRead()
					: self::XMP_IDENTIFIER . $this->getXmpText() === $read && $this->getXmpText() !== null;
			case 'xmpext':
				return $this->isExtendedXmpAsRead();
			case 'irb':
				return $this->getPhotoshopIRB() !== null && self::irbFingerprint($this->getPhotoshopIRB()) === $this->_irbPrint;
			case 'icc':
				return $this->getICCProfileDirect() === $this->_iccAsRead;
			case 'jumbf':
				return $this->_jumbfBoxes !== [] && $this->jumbfFingerprint() === $this->_jumbfPrint;
			case 'iptc':
				if ($this->getIptcDirect() === null || $this->getPhotoshopIRB() !== null) {
					return false;
				}
				$composed = $this->getIptcDirect()->toBinary(true);
				$read = static::olderForm($read);
				$again = static::IptcClass::parse($read);
				return $composed === $first['payload'] || ($again !== false && $again->toBinary(true) === $composed);
		}
		$carrier = match ($kind) {
			'jfif' => $this->getJFIF(),
			'jfxx' => $this->getJFXX(),
			'pictureinfo' => $this->getPictureInfo(),
			default => null,
		};
		if ($carrier === null) {
			return false;
		}
		$composed = $carrier->toBinary();
		$again = $carrier::parse($read);
		return $composed === $read || ($again !== false && $again->toBinary() === $composed);
	}

	/**
	 * Returns the first segment of a kind, where every segment of it lay in the bytes that
	 * were read and none was asked to lose bytes it holds there: the one a carrier is told
	 * as read by.
	 * @param string $kind The kind of the carrier's segments.
	 * @return ?array{marker: int, kind: string, payload: string, read?: array{0: int, 1: int}}
	 *   The segment, or null where the carrier cannot be as it was read.
	 */
	private function firstAsRead(string $kind): ?array
	{
		$first = null;
		foreach ($this->getSegmentsDirect() as $segment) {
			if ($segment['kind'] === $kind) {
				if (!isset($segment['read'])) {
					return null;
				}
				$first ??= $segment;
			}
		}
		return isset($this->_fresh[$kind]) ? null : $first;
	}

	/**
	 * Tells whether an Exif or Meta block is the one its segment was read as: it lays out
	 * to the segment, or to what the segment read again lays out to.  A block that drops
	 * the bytes no field owns is not, since the segment holds them.
	 * @param array{marker: int, kind: string, payload: string, read?: array{0: int, 1: int}} $first The segment.
	 * @param TEXIF $block The block.
	 * @param string $composed What the block lays out to.
	 * @return bool Whether the segment is what is written for the block.
	 */
	private function isBlockAsRead(array $first, TEXIF $block, string $composed): bool
	{
		if ($block->getTiff()->getDropsUnowned()) {
			return false;
		}
		$read = $this->payloadAsRead($first);
		return $composed === $read || $this->recomposeExif($read) === $composed;
	}

	/**
	 * Reads an Exif or Meta segment again and composes it, for {@see isAsRead()}.
	 * @param string $read The payload the block was read from.
	 * @return string The payload it composes to.
	 */
	protected function recomposeExif(string $read): string
	{
		$signature = substr($read, 0, strlen(TEXIF::ExifSignature));
		$exif = static::ExifClass::fromTiffString(substr($read, strlen($signature)));
		$exif->setSignature($signature);
		return $exif->toSegment();
	}

	/**
	 * Puts adjacent places in the bytes that were read together, so that segments which
	 * follow one another as they were read are written as one run.
	 * @param array<int, array{0: int, 1: int}|string|TSourceRange> $pieces The pieces.
	 * @return array<int, array{0: int, 1: int}|string|TSourceRange> The pieces, with nothing empty among them.
	 */
	private static function mergeWindows(array $pieces): array
	{
		$merged = [];
		$last = -1;
		foreach ($pieces as $piece) {
			if (self::pieceLength($piece) === 0) {
				continue;
			}
			if (is_array($piece) && $last >= 0 && is_array($merged[$last]) && $merged[$last][0] + $merged[$last][1] === $piece[0]) {
				$merged[$last][1] += $piece[1];
			} else {
				$merged[++$last] = $piece;
			}
		}
		return $merged;
	}

	/**
	 * Joins pieces into one string, holding as little beside it as can be: a file that is
	 * as it was read is the bytes that were read, and one whose end is as it was read is
	 * built from those bytes in one step -- what lies between its start as it was read and
	 * its end as it was read put in their place, with nothing of either copied on the way.
	 * A file one segment was changed in is then held twice while it is written, however
	 * long its other segments are.
	 * @param array<int, array{0: int, 1: int}|string|TSourceRange> $pieces The pieces.
	 * @return string The bytes.
	 */
	private function joinParts(array $pieces): string
	{
		$pieces = self::mergeWindows($pieces);
		$tail = end($pieces);
		if (is_array($tail) && $tail[0] + $tail[1] === strlen($this->_read)) {
			array_pop($pieces);
			$from = 0;
			$head = $pieces[0] ?? null;
			if (is_array($head) && $head[0] === 0 && $head[1] <= $tail[0]) {
				array_shift($pieces);
				$from = $head[1];
			}
			return $pieces === [] && $from === $tail[0]
				? $this->_read
				: substr_replace($this->_read, implode('', array_map($this->pieceBytes(...), $pieces)), $from, $tail[0] - $from);
		}
		return implode('', array_map($this->pieceBytes(...), $pieces));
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
		if (strlen($text) <= static::XMP_CHUNK_SIZE) {
			return $this->segmentBytes(self::APP1, self::XMP_IDENTIFIER . $text);
		}

		// Too large for one segment: the whole packet moves to the extension segments
		// and the main packet keeps only the digest that links them.
		$digest = strtoupper(md5($text));
		$main = static::XmpClass::blank();
		$main->setProperty(TXMP::NS_NOTE, 'HasExtendedXMP', $digest);
		$out = $this->segmentBytes(self::APP1, self::XMP_IDENTIFIER . $main->toPacketText(false));

		// A segment's worth of the text at a time, from where it lies: split into a list
		// first, the packet was held once more while its segments were made.
		$total = strlen($text);
		for ($offset = 0; $offset < $total; $offset += static::XMP_EXTENSION_CHUNK_SIZE) {
			$out .= $this->segmentBytes(
				self::APP1,
				self::XMP_EXTENSION_IDENTIFIER . $digest . pack('N', $total) . pack('N', $offset) . substr($text, $offset, static::XMP_EXTENSION_CHUNK_SIZE),
			);
		}
		return $out;
	}

	/**
	 * Emits the JUMBF boxes as APP11 segments, splitting a box that outgrows one
	 * segment into sequence-numbered fragments.  Each fragment repeats the length and the
	 * type of the box, with the eight-byte length where the box has one.  The boxes are
	 * numbered from one, passing over the numbers of the APP11 segments that are written
	 * as they were read ({@see takenJumbfNumbers()}): a box under one of those read back
	 * with them as one box, which is none, and was lost.
	 * @throws TIOException When the boxes are more than the numbers left for them.
	 * @return string The concatenated APP11 segments (empty when there are no boxes).
	 */
	protected function composeJumbf(): string
	{
		$taken = $this->takenJumbfNumbers();
		self::assertJumbfCount(count($this->_jumbfBoxes) + count($taken));
		$out = '';
		$number = 0;
		foreach ($this->_jumbfBoxes as $box) {
			do {
				$number++;
			} while (isset($taken[$number]));
			$bytes = $box->toBinary();
			$head = str_starts_with($bytes, "\0\0\0\1") ? 16 : 8;
			$payload = substr($bytes, $head);
			$fragments = $payload === '' ? [''] : str_split($payload, static::JUMBF_CHUNK_SIZE + 8 - $head);
			foreach ($fragments as $sequence => $fragment) {
				$out .= $this->segmentBytes(
					self::APP11,
					self::JUMBF_IDENTIFIER . pack('n', $number) . pack('N', $sequence + 1) . substr($bytes, 0, $head) . $fragment,
				);
			}
		}
		return $out;
	}

	/**
	 * Finds the box numbers the APP11 segments of the file that are not read as boxes go
	 * by -- the layers of JPEG XT, and the fragments of boxes that did not reassemble --
	 * which stay in the file as they are.
	 * @return array<int, true> The numbers, from one up.
	 */
	private function takenJumbfNumbers(): array
	{
		$taken = [];
		foreach ($this->getSegmentsDirect() as $segment) {
			if ($segment['kind'] === 'raw' && $segment['marker'] === self::APP11 && strlen($segment['payload']) >= 4 && str_starts_with($segment['payload'], self::JUMBF_IDENTIFIER)) {
				$taken[(int) unpack('n', $segment['payload'], 2)[1]] = true;
			}
		}
		unset($taken[0]);
		return $taken;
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
		return $segment['marker'] === self::APP2 && $segment['kind'] === 'raw' && str_starts_with($segment['payload'], self::MPF_IDENTIFIER)
			&& !$this->isMultiPictureAttributes($segment);
	}

	/**
	 * Reads a Multi-Picture index: its entries -- for each image its length, how far it
	 * lies after the header of the index, which is none for the first, and its attribute,
	 * which says what kind of image it is -- and every field of its directory and of the
	 * attribute directory after it, so that a scrub can tell what the index holds.
	 * @param string $payload The payload of the index segment.
	 * @return ?array{big: bool, table: int, entries: array<int, array{0: int, 1: int, 2: int}>, directories: array<int, array{0: int, 1: int}>, fields: array<int, array{0: int, 1: int, 2: int, 3: int, 4: int}>}
	 *   The byte order; where the table of entries begins in the payload; each entry's
	 *   length, offset and attribute; where each directory begins and how many fields it
	 *   has; and for each field where it lies, its tag, where its value lies, how many
	 *   bytes that is, and which directory it is in.  Null when the payload holds no table
	 *   that reads.
	 */
	protected function readMultiPictureIndex(string $payload): ?array
	{
		$index = $this->readMultiPictureDirectories($payload);
		return $index === null || $index['entries'] === [] ? null : $index;
	}

	/**
	 * Reads the directories of an APP2 `MPF` segment, as {@see readMultiPictureIndex()}
	 * reads an index, whether or not they hold a table of entries.
	 * @param string $payload The payload of the segment.
	 * @return ?array{big: bool, table: int, entries: array<int, array{0: int, 1: int, 2: int}>, directories: array<int, array{0: int, 1: int}>, fields: array<int, array{0: int, 1: int, 2: int, 3: int, 4: int}>}
	 *   As that method gives it, with no entries where the first directory holds no
	 *   table; null where the payload holds no header, or the table it holds does not read.
	 */
	protected function readMultiPictureDirectories(string $payload): ?array
	{
		$base = strlen(self::MPF_IDENTIFIER);
		$header = substr($payload, $base, 4);
		if ($header !== "II*\0" && $header !== "MM\0*") {
			return null;
		}
		$big = $header === "MM\0*";
		$long = $big ? 'N' : 'V';
		$short = $big ? 'n' : 'v';
		$size = strlen($payload);
		$number = static fn (string $format, int $at): int => (int) (unpack($format, str_pad(substr($payload, $at, 4), 4, "\0"))[1]);
		$index = ['big' => $big, 'table' => 0, 'entries' => [], 'directories' => [], 'fields' => []];
		$pointer = $number($long, $base + 4);
		// The index directory, and the attribute directory it points on to: no more than
		// the two, however the pointers lead.
		for ($which = 0; $which < 2 && $pointer >= 8 && $base + $pointer + 2 <= $size; $which++) {
			$directory = $base + $pointer;
			$count = min($number($short, $directory), intdiv($size - $directory - 2, 12));
			$index['directories'][] = [$directory, $count];
			for ($field = $directory + 2; $field < $directory + 2 + 12 * $count; $field += 12) {
				$bytes = (self::MultiPictureTypeSizes[$number($short, $field + 2)] ?? 1) * $number($long, $field + 4);
				$index['fields'][] = [$field, $number($short, $field), $bytes > 4 ? $base + $number($long, $field + 8) : $field + 8, $bytes, $which];
			}
			$pointer = $number($long, $directory + 2 + 12 * $count);
			$pointer = $base + $pointer === $index['directories'][0][0] ? 0 : $pointer;   // back at the first is no second
		}
		foreach ($index['fields'] as [, $tag, $at, $bytes, $which]) {
			if ($tag !== self::MpEntryTag || $which !== 0) {
				continue;
			}
			$images = intdiv($bytes, 16);
			if ($images < 1 || $at + 16 * $images > $size) {
				return null;
			}
			$index['table'] = $at;
			for ($image = 0; $image < $images; $image++) {
				$index['entries'][] = [$number($long, $at + 16 * $image + 4), $number($long, $at + 16 * $image + 8), $number($long, $at + 16 * $image)];
			}
			return $index;
		}
		return $index['directories'] === [] ? null : $index;
	}

	/**
	 * Tells whether an APP2 `MPF` segment is the attribute directory of an image after the
	 * first of a Multi-Picture file: a first directory that holds none of the fields of an
	 * index and some that say what the image is -- its number, where it was taken from in
	 * a panorama or a stereo pair (CIPA DC-007, 5.2.4).  It is no index and lists no
	 * images: it describes the picture, and is kept, cleaned of what its standard does not
	 * define.  Read as an index that does not read, it went with the trailing data.
	 * @param array{marker: int, kind: string, payload: string} $segment The segment.
	 * @return bool Whether it is one.
	 */
	protected function isMultiPictureAttributes(array $segment): bool
	{
		if ($segment['marker'] !== self::APP2 || $segment['kind'] !== 'raw' || !str_starts_with($segment['payload'], self::MPF_IDENTIFIER)) {
			return false;
		}
		$directories = $this->readMultiPictureDirectories($segment['payload']);
		$attributes = false;
		foreach ($directories['fields'] ?? [] as [, $tag, , , $which]) {
			if ($which === 0 && $tag > 0xB000 && $tag < 0xB100) {
				return false;   // a field of an index
			}
			$attributes = $attributes || ($which === 0 && $tag > 0xB100 && isset(self::MultiPictureTags[$tag]));
		}
		return $attributes;
	}

	/**
	 * Writes the entries of a Multi-Picture index back into its payload.
	 * @param string $payload The payload of the index segment.
	 * @param array{big: bool, table: int, entries: array<int, array{0: int, 1: int, 2: int}>} $index The index, as read.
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
		foreach ($index['entries'] as $image => [$length, $offset, $attribute]) {
			$index['entries'][$image] = $offset === 0 ? [$length + $grown, 0, $attribute] : [$length, $offset + $moved, $attribute];
		}
		return $this->writeMultiPictureIndex($payload, $index);
	}

	/**
	 * Finds the images a Multi-Picture file keeps after its first, each a whole JPEG with
	 * metadata of its own.  They are read only where the index accounts for all of them:
	 * every entry lies after the end of the first image, within the file, apart from
	 * every other, and reads as a JPEG.  An index that does not is left alone, and what
	 * follows the first image is then data that is not read.  Entries that share bytes
	 * are no account of the file: an entry costs sixteen bytes, and a thousand naming one
	 * image were each read as an image of their own and each written out.
	 *
	 * The images are found and not held: each is read to see that it is one, one at a
	 * time, and read again by whatever then wants it ({@see readMultiPictureImage()}), so
	 * that a file of many is never held twice.  One longer than may be read whole, in a
	 * file that was opened lazily, is no image this class can read.  What was found is
	 * kept until the segments or the scan change, and which images read as JPEGs until
	 * the scan changes.
	 * @return ?array{segment: int, index: array{big: bool, table: int, entries: array<int, array{0: int, 1: int, 2: int}>, directories: array<int, array{0: int, 1: int}>, fields: array<int, array{0: int, 1: int, 2: int, 3: int, 4: int}>}, images: array<int, array{0: int, 1: int}>}
	 *   The place of the index among the segments, the index, and for each further image,
	 *   by its number in the index: where it begins in the scan and its length.  Null when
	 *   there is no index, or it does not account for its images.
	 */
	protected function findMultiPictureImages(): ?array
	{
		return ($this->_pictures ??= [$this->locateMultiPictureImages()])[0];
	}

	/**
	 * Finds the further images for {@see findMultiPictureImages()}, which keeps the answer.
	 * @return ?array<string, mixed> What that method returns.
	 */
	private function locateMultiPictureImages(): ?array
	{
		$place = $this->_mpOrigin === null ? null : array_key_first(array_filter($this->getSegmentsDirect(), $this->isMultiPictureIndex(...)));
		if ($place === null) {
			return null;
		}
		$index = $this->readMultiPictureIndex($this->getSegmentsDirect()[$place]['payload']);
		$info = $this->scanInfo();
		$places = [];
		foreach ($index['entries'] ?? [] as $image => [$length, $offset]) {
			if ($offset !== 0) {   // zero is the first image, which is this one
				$places[$image] = [$offset - $this->_mpOrigin, $length];
			}
		}
		$ordered = $places;
		uasort($ordered, static fn (array $one, array $other): int => $one[0] <=> $other[0]);
		$end = $info['end'];
		$most = self::getMaxFileSize() ?? PHP_INT_MAX;
		foreach ($ordered as [$start, $length]) {
			if ($start < $end || $length < 4 || $start + $length > $info['length'] || $length > $most) {
				return null;
			}
			$end = $start + $length;
		}
		// Each is read to see that it is one, once for a scan: a removal from the first
		// image changes the segments and not the further images, which every removal had
		// read again -- a file of a few images and many findings took most of a minute.
		foreach ($this->_imagesRead === $places ? [] : $places as [$start, $length]) {
			try {
				$this->readMultiPictureImage($start, $length);
			} catch (TIOException $e) {
				return null;
			}
		}
		$this->_imagesRead = $places;
		return $places === [] ? null : ['segment' => $place, 'index' => $index, 'images' => $places];
	}

	/**
	 * Reads one of the further images of a Multi-Picture file, as the JPEG it is.
	 * @param int $start Where it begins in the scan.
	 * @param int $length Its length.
	 * @throws TIOException When the bytes are no JPEG.
	 * @return static The image.
	 */
	protected function readMultiPictureImage(int $start, int $length): static
	{
		$picture = static::fromString($this->readScan($start, $length));
		$picture->_mpOrigin = null;   // an image inside an image is not looked for
		$picture->_pictures = null;
		return $picture;
	}

	/**
	 * Puts the further images of a Multi-Picture file back after the first, in the order
	 * they lay in, and makes the index say where each now is.  An image that is taken out
	 * leaves the index with its entry ({@see dropMultiPictureEntries()}), and the index
	 * goes with the last of them: it lists the images after the first, and then lists
	 * none.  What is not written anew is not read: it stays where it lies.
	 * @param array{segment: int, index: array<string, mixed>, images: array<int, array{0: int, 1: int}>} $found
	 *   The images, as {@see findMultiPictureImages()} gave them.
	 * @param array<int, string> $bytes The bytes to write for an image, by its number;
	 *   the others are written as they lie.
	 * @param bool $between Whether to keep the bytes around the images that are none of them.
	 * @param array<int, true> $drop The images to take out, by number.
	 */
	protected function writeMultiPictureImages(array $found, array $bytes, bool $between, array $drop = []): void
	{
		$info = $this->scanInfo();
		$images = $found['images'];
		uasort($images, static fn (array $one, array $other): int => $one[0] <=> $other[0]);
		$at = $info['end'];
		$position = $at;
		$pieces = $this->sliceScan(0, $at);
		$index = $found['index'];
		$lengths = [];
		foreach ($images as $image => [$start, $length]) {
			if ($between) {
				array_push($pieces, ...$this->sliceScan($at, $start - $at));
				$position += $start - $at;
			}
			$at = $start + $length;
			if (isset($drop[$image])) {
				continue;
			}
			$size = strlen($bytes[$image] ?? '') ?: $length;
			$lengths[] = [$length, $size];
			array_push($pieces, ...(isset($bytes[$image]) ? [$bytes[$image]] : $this->sliceScan($start, $length)));
			$index['entries'][$image] = [$size, $position + $this->_mpOrigin, $index['entries'][$image][2]];
			$position += $size;
		}
		if ($between) {
			array_push($pieces, ...$this->sliceScan($at, $info['length'] - $at));
		}
		$this->setScanPieces($pieces);   // refused before anything is changed, where it would hold too much
		$segments = $this->getSegmentsDirect();
		if (count($drop) === count($images)) {
			$segments = self::withoutSegments($segments, [$found['segment']]);
			$this->_mpOrigin = null;
		} else {
			$payload = $this->writeMultiPictureIndex($segments[$found['segment']]['payload'], $index);
			$segments[$found['segment']]['payload'] = $drop === [] ? $payload : $this->dropMultiPictureEntries($payload, $index, $drop);
		}
		$this->setSegmentsDirect(array_values($segments));
		if ($drop === []) {
			$this->correctContainerLengths($lengths);
		}
	}

	/**
	 * Makes the directory of an Ultra HDR picture or a motion photo say how long each
	 * further image now is (`Container:Directory`, whose entries after the first are the
	 * files after the picture, in order, each with its `Item:Length`).  An entry is
	 * corrected only where it stated the length the image had: one that said something
	 * else was not saying this.
	 * @param array<int, array{0: int, 1: int}> $lengths The length each further image had
	 *   and has, in the order they lie.
	 */
	private function correctContainerLengths(array $lengths): void
	{
		$xmp = in_array(true, array_map(static fn (array $pair): bool => $pair[0] !== $pair[1], $lengths), true) ? $this->readXmp() : null;
		if ($xmp === null) {
			return;
		}
		$changed = false;
		foreach (self::xmpElements($xmp) as $directory) {
			if ($directory->namespaceURI !== TXMP::NS_GCONTAINER || $directory->localName !== 'Directory') {
				continue;
			}
			// Its list, and in the list each entry: the first is the picture itself.
			$number = 0;
			foreach (self::childElements($directory, 'Seq') as $list) {
				foreach (self::childElements($list, 'li') as $entry) {
					[$was, $is] = $number === 0 ? [0, 0] : $lengths[$number - 1] ?? [0, 0];
					$number++;
					$fields = [];
					foreach (self::xmpElements($entry) as $element) {
						$fields[] = $element->namespaceURI === TXMP::NS_GITEM && $element->localName === 'Length' ? $element : null;
						$fields[] = $element->getAttributeNodeNS(TXMP::NS_GITEM, 'Length') ?: null;
					}
					$fields = array_values(array_filter($fields));
					if ($was !== $is && count($fields) === 1 && trim((string) $fields[0]->nodeValue) === (string) $was) {
						$fields[0]->nodeValue = (string) $is;
						$changed = true;
					}
				}
			}
		}
		if ($changed) {
			$this->setXmpText($xmp->toPacketText());
		}
	}

	/**
	 * Takes entries out of a Multi-Picture index, in place: the entries that stay move up
	 * in the table, the rows they leave are zeroed, the fields that count the images are
	 * corrected, and an entry that names another by its number names it by its new one.
	 * The list of image identifiers has a row for each image and loses the same ones.
	 * Nothing in the index moves, and it keeps its length.
	 * @param string $payload The payload of the index segment.
	 * @param array<string, mixed> $index The index, as read.
	 * @param array<int, true> $drop The entries to take out, by number.
	 * @return string The payload.
	 */
	protected function dropMultiPictureEntries(string $payload, array $index, array $drop): string
	{
		$short = $index['big'] ? 'n' : 'v';
		$long = $index['big'] ? 'N' : 'V';
		$count = count($index['entries']);
		$keep = array_keys(array_diff_key($index['entries'], $drop));
		$renumbered = array_flip($keep);
		$rows = '';
		foreach ($keep as $image) {
			$row = substr($payload, $index['table'] + 16 * $image, 16);
			$rows .= substr($row, 0, 12);
			foreach (unpack($short . '2', $row, 12) as $other) {   // the images this one depends on, counted from one
				$rows .= pack($short, isset($renumbered[$other - 1]) ? $renumbered[$other - 1] + 1 : 0);
			}
		}
		$payload = substr_replace($payload, str_pad($rows, 16 * $count, "\0"), $index['table'], 16 * $count);
		foreach ($index['fields'] as [$field, $tag, $at, $bytes, $which]) {
			if ($which !== 0) {
				continue;
			}
			if ($tag === self::MpEntryTag) {
				$payload = substr_replace($payload, pack($long, 16 * count($keep)), $field + 4, 4);
			} elseif ($tag === self::MpNumberOfImagesTag && $bytes === 4) {
				$payload = substr_replace($payload, pack($long, count($keep)), $field + 8, 4);
			} elseif ($tag === self::MpImageUidListTag && $bytes === 33 * $count && $at + $bytes <= strlen($payload)) {
				$rows = implode('', array_map(static fn (int $image): string => substr($payload, $at + 33 * $image, 33), $keep));
				$payload = substr_replace($payload, str_pad($rows, $bytes, "\0"), $at, $bytes);
				$payload = substr_replace($payload, pack($long, 33 * count($keep)), $field + 4, 4);
			}
		}
		return $payload;
	}

	/**
	 * Removes identifying information from the further images of a Multi-Picture file.
	 * An image the index types as a rendering of the first for a monitor
	 * ({@see MpTypeLargeThumbnail}) is a thumbnail in all but its place, a copy of the
	 * picture that outlives a crop of it, and goes with {@see TPrivacyCategory::Thumbnail}.
	 * Every other is cleaned as the JPEG it is, one at a time, and written back where it
	 * lay: a stereo pair or a gain map stays, without its metadata.
	 *
	 * Where the scan was left in its source, what the cleaned images hold is counted
	 * against the {@see getMaxFileSize() file ceiling} as each is made, with the bytes the
	 * scan already holds: the images are written back together, and gathered first, all of
	 * them were held before the ceiling was asked -- a memory error no caller can catch.
	 * @param int $types The {@see TPrivacyCategory} flags to remove.
	 * @throws TIOException When the cleaned images held beside a scan left in
	 *   its source are over the file ceiling; the file is left as it was.
	 * @return int What was removed: one for an image that went, and from the others what
	 *   each image counts.
	 */
	protected function clearMultiPictureImages(int $types): int
	{
		$found = $this->findMultiPictureImages();
		$removed = 0;
		$bytes = [];
		$drop = [];
		$deferred = self::deferredIn($this->_scan) > 0;
		$held = 0;
		foreach ($deferred ? $this->_scan : [] as $piece) {
			$held += is_string($piece) ? strlen($piece) : 0;
		}
		foreach ($found['images'] ?? [] as $image => [$start, $length]) {
			if (($types & TPrivacyCategory::Thumbnail) && ($found['index']['entries'][$image][2] & self::MpTypeClassMask) === self::MpTypeLargeThumbnail) {
				$drop[$image] = true;
				$removed++;
				continue;
			}
			$picture = $this->readMultiPictureImage($start, $length);
			$picture->setClearProfileHeader($this->getClearProfileHeader());
			$count = $picture->clearPrivateData($types);
			if ($count > 0) {
				$cleaned = $picture->toBinary();
				$held += strlen($cleaned);
				if ($deferred) {
					self::assertHeldSize($held);
				}
				$bytes[$image] = $cleaned;
				$removed += $count;
			}
		}
		if ($removed > 0) {
			$this->writeMultiPictureImages($found, $bytes, true, $drop);
		}
		return $removed;
	}

	/**
	 * Sorts the fields of a Multi-Picture index for a scrub: the list of image
	 * identifiers, which goes with the serial numbers, and the fields its standard does
	 * not define -- a tag {@see MultiPictureTags} does not name, a value longer than its
	 * definition, or one that lies outside the index.  Every other is a number that
	 * describes the pictures, and is kept.
	 * @param string $payload The payload of the index segment.
	 * @param array<string, mixed> $index The index, as read.
	 * @return array{identifiers: array<int, true>, fields: array<int, true>} The fields of
	 *   each sort, by their number in the index.
	 */
	protected function sortMultiPictureFields(string $payload, array $index): array
	{
		$sorted = ['identifiers' => [], 'fields' => []];
		foreach ($index['fields'] as $number => [, $tag, $at, $bytes]) {
			if ($tag === self::MpImageUidListTag) {
				$sorted['identifiers'][$number] = true;
			} elseif (!array_key_exists($tag, static::MultiPictureTags) || $at + $bytes > strlen($payload) || $bytes > (static::MultiPictureTags[$tag] ?? $bytes)) {
				$sorted['fields'][$number] = true;
			}
		}
		return $sorted;
	}

	/**
	 * Finds the bytes of a Multi-Picture index that nothing in it owns: what lies outside
	 * its header, its directories, and the values its fields keep outside themselves.
	 * @param string $payload The payload of the index segment.
	 * @param array<string, mixed> $index The index, as read.
	 * @param array<int, true> $without Fields whose values are not counted as owned, by number.
	 * @return array<int, array{0: int, 1: int}> Where each run begins and its length.
	 */
	private function unownedIndexRuns(string $payload, array $index, array $without = []): array
	{
		$size = strlen($payload);
		$owned = [[0, strlen(self::MPF_IDENTIFIER) + 8]];
		foreach ($index['directories'] as [$directory, $count]) {
			$owned[] = [$directory, 6 + 12 * $count];
		}
		foreach ($index['fields'] as $number => [, , $at, $bytes]) {
			if ($bytes > 4 && !isset($without[$number])) {
				$owned[] = [$at, $bytes];
			}
		}
		sort($owned);
		$runs = [];
		$end = 0;
		foreach ($owned as [$at, $length]) {
			if (min($at, $size) > $end) {
				$runs[] = [$end, min($at, $size) - $end];
			}
			$end = max($end, $at + $length);
		}
		if ($size > $end) {
			$runs[] = [$end, $size - $end];
		}
		return $runs;
	}

	/**
	 * Cleans the index of a Multi-Picture file whose images are read, in place: nothing in
	 * it moves and it keeps its length, since its entries are found by where they lie.  A
	 * field that goes leaves its directory, the fields after it move up, and the bytes of
	 * its value are zeroed where no field that stays keeps its own there.
	 * @param string $what `identifiers` for the list of image identifiers, `fields` for
	 *   the fields the standard does not define, `bytes` for the bytes no field owns.
	 * @return int How many fields, or runs of bytes, were removed.
	 */
	protected function cleanMultiPictureIndex(string $what): int
	{
		$segments = $this->getSegmentsDirect();
		$count = 0;
		foreach ($this->multiPictureDirectories() as $place => $index) {
			$clean = $this->cleanMultiPictureDirectory($segments[$place]['payload'], $index, $what, $count);
			$segments[$place]['payload'] = $clean ?? $segments[$place]['payload'];
		}
		if ($count > 0) {
			$this->setSegmentsDirect($segments);
		}
		return $count;
	}

	/**
	 * Finds the Multi-Picture directories that are read field by field: the index whose
	 * images are read ({@see findMultiPictureImages()}), and the attribute directories
	 * of an image after the first ({@see isMultiPictureAttributes()}).
	 * @return array<int, array<string, mixed>> Each as {@see readMultiPictureIndex()}
	 *   reads it, by its place among the segments.
	 */
	private function multiPictureDirectories(): array
	{
		$found = $this->findMultiPictureImages();
		$directories = $found === null ? [] : [$found['segment'] => $found['index']];
		foreach ($this->getSegmentsDirect() as $place => $segment) {
			if ($this->isMultiPictureAttributes($segment)) {
				$directories[$place] = $this->readMultiPictureDirectories($segment['payload']);
			}
		}
		return $directories;
	}

	/**
	 * Cleans one Multi-Picture directory, as {@see cleanMultiPictureIndex()} cleans them.
	 * @param string $payload The payload of its segment.
	 * @param array<string, mixed> $index The directory, as read.
	 * @param string $what What is removed.
	 * @param int &$count How many fields, or runs of bytes, were removed, to which this
	 *   adds its own.
	 * @return ?string The payload, or null where nothing was removed from it.
	 */
	private function cleanMultiPictureDirectory(string $payload, array $index, string $what, int &$count): ?string
	{
		$clean = $payload;
		$fields = $what === 'bytes' ? [] : $this->sortMultiPictureFields($payload, $index)[$what];
		$removed = count($fields);
		$kept = $this->unownedIndexRuns($payload, $index);
		// What no field owns once the fields are gone is zeroed -- and what none owned
		// before is another matter, and is put back unless it is what was asked for.
		foreach ($this->unownedIndexRuns($payload, $index, $fields) as [$at, $length]) {
			$clean = substr_replace($clean, str_repeat("\0", $length), $at, $length);
		}
		foreach ($kept as [$at, $length]) {
			if ($what !== 'bytes') {
				$clean = substr_replace($clean, substr($payload, $at, $length), $at, $length);
			} elseif (trim(substr($payload, $at, $length), "\0") !== '') {
				$removed++;
			}
		}
		foreach ($fields === [] ? [] : $index['directories'] as $which => [$directory, $held]) {
			$block = '';
			foreach ($index['fields'] as $number => [$field, , , , $in]) {
				$block .= $in === $which && !isset($fields[$number]) ? substr($payload, $field, 12) : '';
			}
			$extent = min(6 + 12 * $held, strlen($payload) - $directory);
			$block = pack($index['big'] ? 'n' : 'v', intdiv(strlen($block), 12)) . $block . substr($payload, $directory + 2 + 12 * $held, 4);
			$clean = substr_replace($clean, str_pad($block, $extent, "\0"), $directory, $extent);
		}
		$count += $removed;
		return $removed > 0 ? $clean : null;
	}

	/**
	 * Finds what the Multi-Picture directories hold that their standard does not define,
	 * where the index is one whose images are read, and in the attribute directory of an
	 * image after the first: fields of no known purpose, and bytes no field owns.  An index
	 * is a small file of its own, and a scrub that kept it whole for its entries kept
	 * whatever else was written into it.
	 * @return array<string, array{0: int, 1: string, 2: \Closure}> In the form
	 *   {@see findUnreadData()} gives.
	 */
	protected function findUnreadIndexData(): array
	{
		$found = [];
		$fields = 0;
		$bytes = 0;
		$segments = $this->getSegmentsDirect();
		foreach ($this->multiPictureDirectories() as $place => $index) {
			$payload = $segments[$place]['payload'];
			$fields += count($this->sortMultiPictureFields($payload, $index)['fields']);
			foreach ($this->unownedIndexRuns($payload, $index) as [$at, $length]) {
				$bytes += trim(substr($payload, $at, $length), "\0") === '' ? 0 : $length;
			}
		}
		if ($fields > 0) {
			$found[self::UnreadIndexFields] = [
				TPrivacyCategory::UnknownBlock,
				sprintf('%d that the standard does not define, or that are longer than it defines them', $fields),
				fn () => $this->cleanMultiPictureIndex('fields'),
			];
		}
		if ($bytes > 0) {
			$found[self::UnreadIndexBytes] = [
				TPrivacyCategory::UnknownBlock,
				sprintf('%d bytes between and after what the index is made of', $bytes),
				fn () => $this->cleanMultiPictureIndex('bytes'),
			];
		}
		return $found;
	}

	/**
	 * Reports what the file holds unread, with what each further image of a
	 * Multi-Picture file reports of its own, under the number the index gives it.
	 *
	 * The JUMBF boxes are reported with the unread carriers though they are read: a
	 * scrub by category does not reach into them, so one of fewer categories than all
	 * leaves whatever they say of a place, a time, a tool or a thumbnail.  They are the
	 * one entry no unread flag removes.  The record of a file's making has a category of
	 * its own, {@see TPrivacyCategory::ContentCredentials}, so that a caller can scrub
	 * everything else and keep it; the report is how that caller knows it is there.
	 *
	 * The headers of the picture that end before what they state, and those in the scan
	 * that the file ends inside, are reported as not measured where a picture may be shown
	 * with them ({@see findShortHeaders()}): a scrub of the kinds the report is asked for
	 * leaves them.  One of other kinds may not, since which stay hangs on what stands
	 * beside them: a comment between two scan headers stays through a scrub of unknown
	 * blocks alone, and the first of the two with it.
	 * @param int $types The {@see TPrivacyCategory::Unread} kinds to report. Default all three.
	 * @return array<string, string> What is unread, by name.
	 */
	public function getUnreadData(int $types = TPrivacyCategory::Unread): array
	{
		$held = $this->_types;
		$this->_types = $types;
		try {
			return $this->holdInPass(function () use ($types): array {
				$unread = parent::getUnreadData($types);
				[$short, $held] = ($types & TPrivacyCategory::UnknownBlock) ? $this->findShortHeaders()[2] : [0, 0];
				if ($short > 0) {
					$unread['image data not measured'] = self::describeUnread($short, 'header', $held, 'a frame header with no whole one ahead of the scan, or the header of a scan, that states more components than it holds, or a frame header in the scan that follows coded data or that the file ends inside: kept, with whatever it holds');
				}
				$boxes = $this->getJumbfBoxes();
				if (($types & TPrivacyCategory::UnreadCarrier) && $boxes !== []) {
					$bytes = 0;
					foreach ($boxes as $box) {
						$bytes += array_sum(array_map(strlen(...), $box->toParts()));
					}
					$unread['JUMBF boxes'] = self::describeUnread(count($boxes), 'box', $bytes, 'a record of how the file was made and whatever it embeds, which no category reaches into: removed whole, and with TPrivacyCategory::ContentCredentials alone');
				}
				foreach ($this->findMultiPictureImages()['images'] ?? [] as $image => [$start, $length]) {
					foreach ($this->readMultiPictureImage($start, $length)->getUnreadData($types) as $name => $what) {
						$unread[sprintf('image %d: %s', $image + 1, $name)] = $what;
					}
				}
				return $unread;
			});
		} finally {
			$this->_types = $held;
		}
	}

	/**
	 * Reports the fields of the header of each color profile the file holds that a scrub
	 * asked to clears ({@see TImageFile::getProfileHeaderFields()}): the first image's, and
	 * those of the further images of a Multi-Picture file, each under its number, which a
	 * scrub cleans with the same setting.
	 * @param int $types The {@see TPrivacyCategory} flags to report. Default {@see TPrivacyCategory::All}.
	 * @return array<string, array<string, string>> By the place of each profile that holds
	 *   any, what each field says, by its name.
	 */
	public function getProfileHeaderFields(int $types = TPrivacyCategory::All): array
	{
		$found = parent::getProfileHeaderFields($types);
		foreach ($this->findMultiPictureImages()['images'] ?? [] as $image => [$start, $length]) {
			foreach ($this->readMultiPictureImage($start, $length)->getProfileHeaderFields($types) as $place => $fields) {
				$found[sprintf('image %d: %s', $image + 1, $place)] = $fields;
			}
		}
		return $found;
	}

	/**
	 * Emits the bytes for one segment that is not written as it was read, composing a
	 * carrier from its object.  A carrier that came in several segments is composed where
	 * the first of them stood, and the others emit nothing.  Subclasses override to emit
	 * additional kinds.
	 * @param array{marker: int, kind: string, payload: string} $segment The segment.
	 * @param array<string, true> &$emitted The carriers that were composed already, by the kind of their segments.
	 * @return string The segment bytes (may be empty when the metadata was dropped).
	 */
	protected function composeSegment(array $segment, array &$emitted): string
	{
		$kind = $segment['kind'];
		$first = !isset($emitted[$kind]);
		$emitted[$kind] = true;
		switch ($kind) {
			case 'exif':
				return $this->getEXIF() === null ? '' : $this->segmentBytes(self::APP1, $this->getEXIF()->toSegment());
			case 'xmp':
				return $this->composeXmp();
			case 'xmpext':
				return '';   // the packet is composed where the main one stood
			case 'meta':
				return $this->getMeta() === null ? '' : $this->segmentBytes(self::APP3, $this->getMeta()->toSegment());
			case 'jumbf':
				return $first ? $this->composeJumbf() : '';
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
				return $this->getIptcDirect() === null || $this->getPhotoshopIRB() !== null ? '' : $this->composeIptc($this->getIptcDirect());
			case 'irb':
				return $first ? $this->composeIrb() : '';
			case 'icc':
				return $first && $this->getICCProfileDirect() !== null ? $this->composeICC($this->getICCProfileDirect()) : '';
			case 'fill':
			case 'gap':
				return $segment['payload'];   // bytes that are no segment, as they were read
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
			$head .= $this->composeIptc($this->getIptcDirect());
		}
		if ($this->getICCProfileDirect() !== null && !$this->hasSegmentKind('icc')) {
			$head .= $this->composeICC($this->getICCProfileDirect());
		}
		return $head;
	}

	/**
	 * Emits the record set where the file has no Photoshop block to carry it, as the block
	 * a JPEG keeps one in: one APP13 segment, or, for a set longer than a segment holds,
	 * the block spread over as many as it needs the way {@see composeIrb()} spreads one,
	 * each segment opening with the signature.  Refused instead, a set of more text than
	 * one segment holds could be set and never written.
	 * @param TIPTC $iptc The record set.
	 * @return string The APP13 segments.
	 */
	protected function composeIptc(TIPTC $iptc): string
	{
		$block = $iptc->toBinary(true);
		if (strlen($block) <= self::MaxSegmentPayload) {
			return $this->segmentBytes(self::APP13, $block);
		}
		$out = '';
		for ($at = strlen(TPhotoshopIRB::Signature), $end = strlen($block); $at < $end; $at += TPhotoshopIRB::ChunkSize) {
			$out .= $this->segmentBytes(self::APP13, TPhotoshopIRB::Signature . substr($block, $at, TPhotoshopIRB::ChunkSize));
		}
		return $out;
	}

	/**
	 * Emits the Photoshop IRB as chunked APP13 segments.  The live IPTC record set is
	 * synced into resource 0x0404 before anything is composed ({@see composeParts()}).
	 * @return string The concatenated APP13 segments (empty when the IRB was dropped).
	 */
	protected function composeIrb(): string
	{
		// Each payload gives way to its segment as it is made, so the block is not held
		// once as payloads and once more as segments while the two are joined.
		$segments = $this->getPhotoshopIRB()?->toSegments() ?? [];
		foreach (array_keys($segments) as $index) {
			$segments[$index] = $this->segmentBytes(self::APP13, $segments[$index]);
		}
		return implode('', $segments);
	}

	/**
	 * Splits an ICC profile into APP2 segments.
	 * @param string $profile The ICC profile bytes.
	 * @throws TIOException When the profile is longer than the segments can number.
	 * @return string The concatenated APP2 ICC segments.
	 */
	protected function composeICC(string $profile): string
	{
		static::assertIccLength(strlen($profile));
		$chunks = str_split($profile, static::ICC_CHUNK_SIZE);
		$count = count($chunks);
		foreach (array_keys($chunks) as $index) {
			$chunks[$index] = $this->segmentBytes(self::APP2, static::ICC_IDENTIFIER . chr($index + 1) . chr($count) . $chunks[$index]);
		}
		return implode('', $chunks);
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
		self::assertSegmentPayload(strlen($payload));
		return $this->markerBytes($marker) . pack('n', strlen($payload) + 2) . $payload;
	}

	/**
	 * Refuses a payload longer than a segment's sixteen-bit length can state.  The write
	 * refuses it ({@see segmentBytes()}), and so does a setter, before it changes anything:
	 * what a setter accepts the next write takes.
	 * @param int $length The length of the payload.
	 * @throws TIOException When it is longer than {@see MaxSegmentPayload}.
	 */
	protected static function assertSegmentPayload(int $length): void
	{
		if ($length > self::MaxSegmentPayload) {
			throw new TIOException('jpeg_segment_too_long', self::MaxSegmentPayload, $length);
		}
	}

	/**
	 * Refuses an ICC profile longer than the APP2 segments can number: each states its
	 * number and the count in one byte.
	 * @param int $length The length of the profile.
	 * @throws TIOException When it takes more than {@see MaxIccSegments} segments.
	 */
	protected static function assertIccLength(int $length): void
	{
		if ($length > self::MaxIccSegments * static::ICC_CHUNK_SIZE) {
			// One more and the count wraps to zero: a profile no reader can put together.
			throw new TIOException('jpeg_icc_too_long', self::MaxIccSegments * static::ICC_CHUNK_SIZE, self::MaxIccSegments, $length);
		}
	}

	/**
	 * Refuses more JUMBF boxes than the segments can number: each box is numbered in two
	 * bytes, which every segment of it repeats.
	 * @param int $count How many boxes there are.
	 * @throws TIOException When there are more than {@see MaxJumbfBoxes}.
	 */
	protected static function assertJumbfCount(int $count): void
	{
		if ($count > self::MaxJumbfBoxes) {
			// One more and the number wraps to zero: two boxes under one number read back as one.
			throw new TIOException('jpeg_jumbf_too_many', self::MaxJumbfBoxes, $count);
		}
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
