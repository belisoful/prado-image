<?php

/**
 * TPNG class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/pradosoft/prado
 * @license https://github.com/pradosoft/prado/blob/master/LICENSE
 */

namespace Prado\IO\Image;

use Prado\Exceptions\TInvalidDataTypeException;
use Prado\Exceptions\TInvalidDataValueException;
use Prado\Exceptions\TIOException;
use Prado\IO\Image\ICC\TICCProfile;
use Prado\IO\Image\Meta\TIPTC;
use Prado\IO\Image\PNG\TAPNGFrame;
use Prado\IO\Image\PNG\TPNGChunkType;
use Prado\IO\Image\PNG\TPNGPaletteScan;
use Prado\IO\TStream;
use Prado\IO\Util\TStreamHelper;
use Prado\Prado;
use Psr\Http\Message\StreamInterface;

/**
 * TPNG class.
 *
 * Reads and writes a PNG by walking its chunk sequence.  It reports the pixel dimensions
 * from the IHDR chunk and exposes every chunk through {@see getChunks()}/{@see getChunk()},
 * with {@see setChunk()}/{@see addChunk()}/{@see removeChunk()} maintaining the normative
 * {@see ChunkOrder} and {@see compose()} recomputing every CRC.
 *
 * The metadata carriers are read-write: {@see getICCProfile()}/{@see setICCProfile()} (the
 * deflated `iCCP` chunk), {@see getEXIF()}/{@see setEXIF()} (the `eXIf` chunk),
 * {@see getXMP()}/{@see setXMP()} (the `iTXt` packet), and
 * {@see getPhotoshopIRB()}/{@see setPhotoshopIRB()} with
 * {@see getIPTC()}/{@see setIPTC()} on top of it.  PNG defines no IPTC chunk, so the
 * resource block travels in the hex-encoded {@see IrbKeyword} text chunk that ImageMagick,
 * Photoshop, and ExifTool exchange.  The raster round-trips through
 * {@see getImage()}/{@see setImage()}, which carry {@see CarriedChunks} across a re-encode.
 *
 * ```php
 * $png = TPNG::fromFile('image.png');
 * [$w, $h] = [$png->getWidth(), $png->getHeight()];
 * $png->setICCProfile($profile);
 * $png->setEXIF($exif);
 * $png->save('image.png');
 * ```
 *
 * @author Brad Anderson <belisoful@icloud.com>
 */
class TPNG extends TImageFile
{
	/**
	 * @var class-string<TImageChunk> The class created for chunks.
	 *   A subclass names its own here to have that created instead.
	 */
	public const ChunkClass = TImageChunk::class;

	/**
	 * @var class-string<TAPNGFrame> The class created for frames.
	 *   A subclass names its own here to have that created instead.
	 */
	public const FrameClass = TAPNGFrame::class;

	/**
	 * @var class-string<TPNGPaletteScan> The class created to find the colors no pixel uses.
	 *   A subclass names its own here to have that created instead.
	 */
	public const PaletteScanClass = TPNGPaletteScan::class;

	/** @var string The 8-byte PNG signature. */
	public const Signature = "\x89PNG\r\n\x1a\n";

	/** @var string The iTXt keyword under which PNG carries an XMP packet. */
	public const XmpKeyword = 'XML:com.adobe.xmp';

	/** @var string The profile name written in the iCCP chunk. */
	public const ICCProfileName = 'ICC Profile';

	/**
	 * The chunks that open with a name of up to 79 characters, which is free text, and the
	 * name a scrub of {@see TPrivacyCategory::Description} gives each in its place: a
	 * profile is as often named for the screen it was measured on as for what it is.
	 * @var array<string, string>
	 */
	protected const NamedChunks = [TPNGChunkType::ICCProfile => self::ICCProfileName, TPNGChunkType::SuggestedPalette => 'palette', TPNGChunkType::PixelCalibration => 'calibration'];

	/**
	 * @var string The text-chunk keyword under which the Photoshop image-resource block
	 *   (and so the IPTC records inside it) is carried.  PNG defines no IPTC chunk; this
	 *   hex-in-a-text-chunk convention is what ImageMagick and ExifTool read and write.
	 */
	public const IrbKeyword = 'Raw profile type 8bim';

	/** @var string The text-chunk keyword of a bare IIM block, read for interoperability. */
	public const IptcKeyword = 'Raw profile type iptc';

	/** @var string The opening of the keyword of every text chunk that holds a profile as hexadecimal text. */
	public const RawProfilePrefix = 'Raw profile type';

	/**
	 * @var string[] The raw profile keywords that are read, or are the picture's: the
	 *   Photoshop resource block, the IPTC record set, and the color profile under
	 *   either of its names.
	 */
	public const RawProfileKeywords = [self::IrbKeyword, self::IptcKeyword, 'Raw profile type icc', 'Raw profile type icm'];

	/**
	 * @var string[] The raw profile keywords another tool keeps the color profile under.
	 *   The first chunk of each is the picture's, and is kept, where it holds a profile;
	 *   what holds anything else is a carrier that is not read.
	 */
	public const ColorProfileKeywords = ['Raw profile type icc', 'Raw profile type icm'];

	/**
	 * @var array<string, string> The raw profile keywords another tool keeps an Exif block
	 *   or an XMP packet under, each with the profile name written inside the chunk.  An
	 *   `APP1` profile is a JPEG segment's payload, and holds either.
	 */
	public const CarrierProfiles = ['Raw profile type exif' => 'exif', 'Raw profile type APP1' => 'APP1', 'Raw profile type xmp' => 'xmp'];

	/**
	 * @var array<string, string> The chunk types other tools have kept a carrier in, by
	 *   their names in lower case, with the kind of carrier each holds: `exIf` and `zxIf`,
	 *   the names of the drafts before the standard's `eXIf` -- ExifTool reads a chunk of
	 *   either name in any case of its letters, and one whose data opens with a zero byte
	 *   as compressed: the zero, the length of the block in four bytes, and a zlib stream
	 *   -- and `tXMP`, where a 2001 draft of XMP put the packet.  Each is a carrier in
	 *   another tool's form, as the raw profiles of {@see CarrierProfiles} are: read where
	 *   the file has no chunk of the standard's own, and a copy beside one, cleaned in the
	 *   form it has.  Every other chunk of a type this class does not know is of unknown
	 *   purpose, whatever its bytes say.
	 */
	public const OtherCarrierChunks = ['exif' => 'Exif', 'zxif' => 'Exif', 'txmp' => 'XMP'];

	/**
	 * @var array<string, string> Every raw profile keyword whose first chunk is read or
	 *   kept, with the name this class writes inside the chunk.
	 */
	protected const ProfileNames = [
		self::IrbKeyword => '8bim', self::IptcKeyword => 'iptc', 'Raw profile type icc' => 'icc', 'Raw profile type icm' => 'icm',
		'Raw profile type exif' => 'exif', 'Raw profile type APP1' => 'APP1', 'Raw profile type xmp' => 'xmp',
	];

	/**
	 * @var string The names a raw profile is known to be given on the line that opens it,
	 *   whatever its case: the name of its kind, or ImageMagick's older `generic profile`,
	 *   alone or followed by the word.  Any other line is text of nobody's.
	 */
	protected const ProfileNamePattern = '/^(?:generic|exif|iptc|icc|icm|xmp|app1|8bim)(?: profile)?$/i';

	/**
	 * @var string[] The chunk types this class knows: the standard's, the animation's,
	 *   and the few others in wide use that describe the picture and nobody else.
	 */
	public const KnownChunks = [
		TPNGChunkType::Header, TPNGChunkType::Palette, TPNGChunkType::ImageData, TPNGChunkType::End,
		TPNGChunkType::Chromaticities, TPNGChunkType::Gamma, TPNGChunkType::ICCProfile, TPNGChunkType::SignificantBits,
		TPNGChunkType::StandardRgb, TPNGChunkType::CodingIndependentCodePoints, TPNGChunkType::MasteringDisplayColorVolume,
		TPNGChunkType::ContentLightLevel, TPNGChunkType::BackgroundColor, TPNGChunkType::Histogram,
		TPNGChunkType::Transparency, TPNGChunkType::PhysicalDimensions, TPNGChunkType::SuggestedPalette,
		TPNGChunkType::ModificationTime, TPNGChunkType::Text, TPNGChunkType::CompressedText,
		TPNGChunkType::InternationalText, TPNGChunkType::Exif, TPNGChunkType::AnimationControl,
		TPNGChunkType::FrameControl, TPNGChunkType::FrameData, TPNGChunkType::Offset, TPNGChunkType::PixelCalibration,
		TPNGChunkType::PhysicalScale, TPNGChunkType::Stereo, TPNGChunkType::AppleOptimized,
	];

	/**
	 * @var array<string, int> The most bytes each chunk that is kept as the picture's is
	 *   defined to have.  What it holds up to there is numbers, and any number is one the
	 *   picture may have; what it holds past there is defined by nobody, and a chunk is not
	 *   kept whole for the sake of its type.  The palette, the three chunks that go by it
	 *   and the significant bits have the lengths of the largest picture here: a file is
	 *   held to the lengths its own header and palette give them ({@see lengthsOf()}).
	 */
	protected const ChunkLengths = [
		TPNGChunkType::Header => 13, TPNGChunkType::End => 0, TPNGChunkType::Palette => 768,
		TPNGChunkType::Transparency => 256, TPNGChunkType::Histogram => 512, TPNGChunkType::BackgroundColor => 6,
		TPNGChunkType::SignificantBits => 4, TPNGChunkType::Gamma => 4, TPNGChunkType::Chromaticities => 32,
		TPNGChunkType::StandardRgb => 1, TPNGChunkType::CodingIndependentCodePoints => 4,
		TPNGChunkType::MasteringDisplayColorVolume => 24, TPNGChunkType::ContentLightLevel => 8,
		TPNGChunkType::PhysicalDimensions => 9, TPNGChunkType::ModificationTime => 7,
		TPNGChunkType::AnimationControl => 8, TPNGChunkType::FrameControl => 26, TPNGChunkType::Offset => 9,
		TPNGChunkType::Stereo => 1, TPNGChunkType::AppleOptimized => 4,
	];

	/**
	 * @var string[] The known chunk types a file may hold more than one of.  One more of
	 *   any other is a chunk no decoder goes by, and so a place for anything.
	 */
	protected const RepeatableChunks = [
		TPNGChunkType::ImageData, TPNGChunkType::FrameControl, TPNGChunkType::FrameData, TPNGChunkType::SuggestedPalette,
		TPNGChunkType::Text, TPNGChunkType::CompressedText, TPNGChunkType::InternationalText, TPNGChunkType::Exif,
	];

	/** @var string[] The chunk types that go by the palette, and so must follow it. */
	protected const PaletteDependents = [TPNGChunkType::BackgroundColor, TPNGChunkType::Histogram, TPNGChunkType::Transparency];

	/**
	 * @var array{0: string, 1: int, 2: string} What a text chunk under a keyword of no
	 *   known purpose is to a report: the name of its kind, the flag, and what it is.
	 */
	protected const UnknownText = ['text chunks of unknown purpose', TPrivacyCategory::UnknownBlock, 'text under a keyword this library does not know'];

	/** @var string A number as a `pCAL` or an `sCAL` chunk writes one: ASCII floating point. */
	protected const NumberPattern = '[+-]?(?:\d+\.?\d*|\.\d+)(?:[eE][+-]?\d+)?';

	/**
	 * The keywords of text chunks, in lower case, and the {@see TPrivacyCategory} flags each
	 * falls under: the ones the PNG specification names, and the ones ImageMagick, ExifTool
	 * and the tools that write a picture's making into its text are known to use for the
	 * same facts.  A keyword is matched whatever its case, and one in another tool's
	 * namespace (`exif:Make`, `Thumb::MTime`) also by the name after its last colon.  A
	 * keyword that is not here and opens with none of {@see TextKeywordPrefixes} is text of
	 * no known purpose: a scrub of one category cannot say it is not of that category, so
	 * {@see getUnreadData()} reports it.
	 * @var array<string, int>
	 */
	protected const TextKeywords = [
		// The PNG specification's own.
		'title' => TPrivacyCategory::Description, 'description' => TPrivacyCategory::Description,
		'comment' => TPrivacyCategory::Description, 'disclaimer' => TPrivacyCategory::Description,
		'warning' => TPrivacyCategory::Description,
		'author' => TPrivacyCategory::Author, 'copyright' => TPrivacyCategory::Author,
		'software' => TPrivacyCategory::Software,
		'creation time' => TPrivacyCategory::Timestamp,
		'source' => TPrivacyCategory::CameraModel | TPrivacyCategory::Software,
		// Who made it.
		'artist' => TPrivacyCategory::Author, 'creator' => TPrivacyCategory::Author, 'rights' => TPrivacyCategory::Author,
		'credit' => TPrivacyCategory::Author, 'byline' => TPrivacyCategory::Author, 'by-line' => TPrivacyCategory::Author,
		'owner' => TPrivacyCategory::Author, 'ownername' => TPrivacyCategory::Author,
		'cameraownername' => TPrivacyCategory::Author, 'photographer' => TPrivacyCategory::Author,
		'copyrightnotice' => TPrivacyCategory::Author, 'xpauthor' => TPrivacyCategory::Author,
		// With what.
		'make' => TPrivacyCategory::CameraModel, 'model' => TPrivacyCategory::CameraModel,
		'manufacturer' => TPrivacyCategory::CameraModel, 'lens' => TPrivacyCategory::CameraModel,
		'lensmake' => TPrivacyCategory::CameraModel, 'lensmodel' => TPrivacyCategory::CameraModel,
		'lensinfo' => TPrivacyCategory::CameraModel, 'lensspecification' => TPrivacyCategory::CameraModel,
		'uniquecameramodel' => TPrivacyCategory::CameraModel,
		'serialnumber' => TPrivacyCategory::SerialNumber, 'bodyserialnumber' => TPrivacyCategory::SerialNumber,
		'lensserialnumber' => TPrivacyCategory::SerialNumber, 'cameraserialnumber' => TPrivacyCategory::SerialNumber,
		'imageuniqueid' => TPrivacyCategory::SerialNumber, 'documentid' => TPrivacyCategory::SerialNumber,
		'instanceid' => TPrivacyCategory::SerialNumber, 'originaldocumentid' => TPrivacyCategory::SerialNumber,
		'creatortool' => TPrivacyCategory::Software, 'processingsoftware' => TPrivacyCategory::Software,
		'hostcomputer' => TPrivacyCategory::Software, 'producer' => TPrivacyCategory::Software,
		'generator' => TPrivacyCategory::Software,
		// What a picture generator was asked for, and by what it was made.
		'parameters' => TPrivacyCategory::Software | TPrivacyCategory::Description,
		'prompt' => TPrivacyCategory::Software | TPrivacyCategory::Description,
		'workflow' => TPrivacyCategory::Software | TPrivacyCategory::Description,
		// When.
		'create-date' => TPrivacyCategory::Timestamp, 'modify-date' => TPrivacyCategory::Timestamp,
		'createdate' => TPrivacyCategory::Timestamp, 'modifydate' => TPrivacyCategory::Timestamp,
		'metadatadate' => TPrivacyCategory::Timestamp, 'creationdate' => TPrivacyCategory::Timestamp,
		'creationtime' => TPrivacyCategory::Timestamp, 'moddate' => TPrivacyCategory::Timestamp,
		'date' => TPrivacyCategory::Timestamp, 'timestamp' => TPrivacyCategory::Timestamp,
		'time stamp' => TPrivacyCategory::Timestamp, 'mtime' => TPrivacyCategory::Timestamp,
		// Where.
		'location' => TPrivacyCategory::Location, 'sublocation' => TPrivacyCategory::Location,
		'city' => TPrivacyCategory::Location, 'state' => TPrivacyCategory::Location, 'country' => TPrivacyCategory::Location,
		// What it is of.
		'label' => TPrivacyCategory::Description, 'caption' => TPrivacyCategory::Description,
		'subject' => TPrivacyCategory::Description, 'keywords' => TPrivacyCategory::Description,
		'headline' => TPrivacyCategory::Description, 'collection' => TPrivacyCategory::Description,
		'document' => TPrivacyCategory::Description, 'documentname' => TPrivacyCategory::Description,
		'pagename' => TPrivacyCategory::Description, 'imagedescription' => TPrivacyCategory::Description,
		'usercomment' => TPrivacyCategory::Description, 'url' => TPrivacyCategory::Description,
		'uri' => TPrivacyCategory::Description, 'xptitle' => TPrivacyCategory::Description,
		'xpcomment' => TPrivacyCategory::Description, 'xpkeywords' => TPrivacyCategory::Description,
		'xpsubject' => TPrivacyCategory::Description,
	];

	/**
	 * @var array<string, int> The openings of text-chunk keywords, in lower case, that say
	 *   what the text is by themselves: ImageMagick's `date:create` and its kin, the Exif
	 *   names of a time, and every name of a position.
	 */
	protected const TextKeywordPrefixes = [
		'date:' => TPrivacyCategory::Timestamp, 'datetime' => TPrivacyCategory::Timestamp,
		'subsectime' => TPrivacyCategory::Timestamp, 'offsettime' => TPrivacyCategory::Timestamp,
		'gps' => TPrivacyCategory::Location,
	];

	/**
	 * @var int The most bytes a compressed chunk (`iCCP`, `zTXt`, a compressed `iTXt`) may
	 *   inflate to: 16 MiB.  Deflate reaches ratios near 1000:1, so without a ceiling a
	 *   chunk of a few hundred kilobytes exhausts the memory limit, which is a fatal error
	 *   no caller can catch.  A chunk that would inflate past this reads as undecodable.
	 *   The size is set by what reading costs, not by what is stored: a hex-encoded raw
	 *   profile peaks at over four times its inflated length while it is decoded and
	 *   parsed, so this is the most that still fits a 128 MiB memory limit.
	 *   This is the ceiling of a process with no memory limit, and so no
	 *   {@see TImageFile::getMemoryBudget() memory budget} to size one from;
	 *   {@see setMaxInflatedSize()} moves the ceiling at run time, and it is resolved late
	 *   (`static::`), so a subclass that states its own is held to that instead.
	 */
	public const MaxInflatedSize = 0x1000000;

	/**
	 * @var int The bytes of a compressed stream handed to zlib at a time.  Deflate gives
	 *   back at most 1032 bytes for one, so this is also what bounds how far past a
	 *   ceiling a stream is inflated before it is refused: two mebibytes, whatever the
	 *   ceiling.
	 */
	protected const InflateStep = 2048;

	/**
	 * @var int The most bytes of picture the image data is inflated to, discarding them,
	 *   to find where it ends: 1 GiB across the image data and every frame of an
	 *   animation.  Deflate inflates a thousandfold, so the work a file can ask for is
	 *   bounded by this and not by its length.  The data of a picture with more in it is
	 *   not measured, and {@see getUnreadData()} says so.  A subclass names a higher number
	 *   here to have more measured.
	 */
	public const MaxMeasuredImageData = 0x40000000;

	/**
	 * @var int The work one report or scrub of a file does to find the colors of its
	 *   palette that no pixel is drawn in, unless {@see setMaxPaletteWork()} says another
	 *   number: about a byte of filtered row each, and a sixteenth of that for a row whose
	 *   bytes are the indexes ({@see TPNGPaletteScan}).  At the most 0.1 microseconds where
	 *   that was measured, this many is two seconds at the worst, and a picture that uses
	 *   its whole palette is done with as soon as each color has been met.
	 */
	public const MaxPaletteWork = 1 << 24;

	/** @var ?int The inflation ceiling set at run time, or null for the budget's. */
	private static ?int $_maxInflatedSize = null;

	/**
	 * @var string[] The chunk order the PNG specification requires: the header, the
	 *   colour-space chunks before any palette, the palette and its dependents, then the
	 *   ancillary and textual chunks, then the consecutive image data and the end marker.
	 *   {@see setChunk()}/{@see addChunk()} place a chunk by this ranking rather than
	 *   appending it, so a position-sensitive chunk authored fresh lands where its
	 *   specification requires — the APNG animation control before the image data, the
	 *   APNG frame data after it, and the colour-volume chunks before any palette.
	 */
	public const ChunkOrder = [
		TPNGChunkType::Header,
		TPNGChunkType::CodingIndependentCodePoints, TPNGChunkType::MasteringDisplayColorVolume, TPNGChunkType::ContentLightLevel,                       // PNG Third Edition colour-volume, before the palette
		TPNGChunkType::Chromaticities, TPNGChunkType::Gamma, TPNGChunkType::ICCProfile, TPNGChunkType::SignificantBits, TPNGChunkType::StandardRgb,
		TPNGChunkType::AnimationControl,                        // APNG acTL: before PLTE and the first IDAT
		TPNGChunkType::Palette, TPNGChunkType::BackgroundColor, TPNGChunkType::Histogram, TPNGChunkType::Transparency, TPNGChunkType::PhysicalDimensions, TPNGChunkType::SuggestedPalette, TPNGChunkType::ModificationTime, TPNGChunkType::Exif,
		TPNGChunkType::FrameControl,                       // the default image's fcTL sits before IDAT
		TPNGChunkType::Text, TPNGChunkType::CompressedText, TPNGChunkType::InternationalText,
		TPNGChunkType::ImageData,
		TPNGChunkType::FrameData,                          // APNG fdAT: the animation frames follow the default image
		TPNGChunkType::End,
	];

	/** @var string[] The textual chunk types, the only carriers PNG allows to repeat. */
	public const TextChunks = [TPNGChunkType::Text, TPNGChunkType::CompressedText, TPNGChunkType::InternationalText];

	/**
	 * @var string[] The chunk types {@see setImage()} carries onto re-encoded pixels: the
	 *   metadata and colour-space chunks, but not the palette or the pixel-dependent
	 *   chunks (PLTE, tRNS, bKGD, hIST, sBIT, sPLT), which belong to the old raster.
	 */
	public const CarriedChunks = [
		TPNGChunkType::CodingIndependentCodePoints, TPNGChunkType::MasteringDisplayColorVolume, TPNGChunkType::ContentLightLevel,
		TPNGChunkType::Chromaticities, TPNGChunkType::Gamma, TPNGChunkType::ICCProfile, TPNGChunkType::StandardRgb, TPNGChunkType::PhysicalDimensions, TPNGChunkType::ModificationTime, TPNGChunkType::Exif, TPNGChunkType::Text, TPNGChunkType::CompressedText, TPNGChunkType::InternationalText,
	];

	/** @var array<int, TImageChunk> The chunks in file order. */
	private array $_chunks = [];

	/** @var string|TSourceRange The bytes after the last chunk: held, or where a lazy read left them in its source. */
	private TSourceRange|string $_trailing = '';

	/** @var string[] The type of each chunk that was read stating a checksum that was not its own. */
	private array $_damaged = [];

	/** @var int The bytes held of a file that was read whole; none for one opened lazily. */
	private int $_held = 0;

	/**
	 * @var array<int, array<string, mixed>> What has been worked out of a chunk, by the id
	 *   of its object: whether it decodes, what lies in it beside what it is for, what it
	 *   reads as, and the bytes it decodes to where they are read again and again.  Each
	 *   record names the chunk's type, its data and the inflation ceiling it was made
	 *   under, and is discarded when any of the three is no longer so.
	 */
	private array $_facts = [];

	/**
	 * @var array<int, int> The length of the bytes held in {@see $_facts} for each chunk
	 *   that holds any ({@see hold()}), kept beside them so that what is held is known
	 *   without going through what is known of every chunk: gone through for each chunk
	 *   decoded, a file of 24,000 small chunks held a report for ten seconds.
	 */
	private array $_holding = [];

	/** @var int The bytes held in {@see $_facts} together: the sum of {@see $_holding}. */
	private int $_heldValues = 0;

	/**
	 * @var ?array{0: array<int, mixed>, 1: array{0: array<int, int>, 1: ?string, 2: array<int, int>, 3: ?string}} Where
	 *   the image data ends and the colors it does not use, as it was last measured, with
	 *   the chunks it was measured from.
	 */
	private ?array $_measured = null;

	/** @var ?int The work one report or scrub does to find unused colors; null for {@see MaxPaletteWork}. */
	private ?int $_maxPaletteWork = null;

	/** @var int The bytes of the stream last inflated that were the stream. */
	private int $_inflateRead = 0;

	/** @var int The bytes the stream last inflated gave, whether or not it inflated whole. */
	private int $_inflateMade = 0;

	/** @var ?int The flags of the scrub or the report in hand, or null outside one. */
	private ?int $_asked = null;

	/** @var bool Whether a scrub is in hand, whose carriers are written back where they lay. */
	private bool $_cleaning = false;

	/**
	 * @var ?array{XMP: ?TImageChunk, Exif: ?TImageChunk} The chunks a scrub reads the packet
	 *   and the Exif block from, decided once before the first carrier is written back
	 *   ({@see findFurtherCarriers()}), or null outside a scrub.
	 */
	private ?array $_pinned = null;

	/**
	 * Copies the chunks with the file.  What has been worked out of them is known by the
	 * chunks it was worked out of, and is worked out again of the copies.
	 */
	public function __clone()
	{
		parent::__clone();
		$this->_chunks = array_map(static fn (TImageChunk $chunk): TImageChunk => clone $chunk, $this->_chunks);
		$this->_facts = $this->_holding = [];
		$this->_heldValues = 0;
		$this->_measured = $this->_pinned = null;
	}

	/**
	 * Returns the format name.
	 * @return string Always 'PNG'.
	 */
	public function getFormat(): string
	{
		return 'PNG';
	}

	/**
	 * Indicates whether the bytes begin with the PNG signature.
	 * @param string $data The candidate image bytes.
	 * @return bool Whether the data is a PNG.
	 */
	public static function isPNG(string $data): bool
	{
		return strncmp($data, self::Signature, 8) === 0;
	}

	/**
	 * Returns the XMP packet text: that of the first text chunk keyed {@see XmpKeyword}
	 * that decodes or, in a file with none, of the first raw profile that holds a packet.
	 * @return ?string The packet text, or null when absent.
	 */
	public function getXmpText(): ?string
	{
		$place = $this->findPlaces()['XMP'];
		return $place === null ? null : $this->carrierBytes($this->_chunks[$place]);
	}

	/**
	 * Sets (or removes, when null) the XMP packet, written as the `iTXt` chunk the XMP
	 * specification asks for, in the place of the chunk the packet was read from or, in a
	 * file that had none, before the image data.  The chunk is uncompressed, as the
	 * specification has it, unless the packet was read from a compressed one: a packet is
	 * mostly padding, and written plain a file of a few kilobytes otherwise became one of
	 * megabytes for having been scrubbed.  Every other chunk that holds a packet goes, so
	 * that the file is left with no copy to disagree with this one.
	 * @param ?string $xmp The packet text, or null to drop the chunk.
	 */
	public function setXmpText(?string $xmp): void
	{
		$places = $this->findPlaces();
		$compressed = $places['XMP'] !== null && $this->carrierFacts($this->_chunks[$places['XMP']])[1];
		// Built before anything goes, so a refusal leaves the file as it was.
		$chunk = $xmp === null ? null : $this->packetChunk($xmp, $compressed);
		$this->removeCarrierProfiles('XMP');
		$this->replaceChunks(static fn (TImageChunk $c): bool => self::keywordOf($c) === self::XmpKeyword, $chunk);
	}

	/**
	 * Builds the `iTXt` chunk of an XMP packet.
	 * @param string $xmp The packet text.
	 * @param bool $compressed Whether the text is deflated.
	 * @throws TIOException When the text is to be deflated and ext-zlib is not loaded.
	 * @return TImageChunk The chunk.
	 */
	protected function packetChunk(string $xmp, bool $compressed): TImageChunk
	{
		// The keyword, the compression flag and method, an empty language tag and an empty
		// translated keyword.
		$payload = self::XmpKeyword . "\0" . ($compressed ? "\x01" : "\x00") . "\x00" . "\0" . "\0" . ($compressed ? $this->deflate($xmp) : $xmp);
		return $this->noteBuilt(new (static::ChunkClass)(TPNGChunkType::InternationalText, strlen($payload), 0, $payload), true, $compressed, '', strlen($xmp));
	}

	/**
	 * Notes what is known of a carrier's chunk this class has just built, as
	 * {@see carrierValue()} would work it out: a chunk written in the course of a scrub
	 * is then not inflated again to be told apart from the ones beside it.
	 * @param TImageChunk $chunk The chunk.
	 * @param bool $decodes Whether it decodes.
	 * @param bool $compressed Whether its text is deflated.
	 * @param string $identifier The identifier of a JPEG segment before a packet, where a
	 *   profile has it.
	 * @param int $text The length of its text.
	 * @return TImageChunk The chunk.
	 */
	private function noteBuilt(TImageChunk $chunk, bool $decodes, bool $compressed, string $identifier, int $text): TImageChunk
	{
		$id = $this->touch($chunk);
		$this->_facts[$id]['carrier'] = [$decodes, $compressed, 0, $identifier];
		$this->_facts[$id]['inflated'] = $compressed ? $text : 0;
		return $chunk;
	}

	/**
	 * Returns all chunks in file order.
	 * @return array<int, TImageChunk> The chunks.
	 */
	public function getChunks(): array
	{
		return $this->_chunks;
	}

	/**
	 * Returns the first chunk of a given type.
	 * @param string $type The four-character chunk type (e.g. TPNGChunkType::Header, TPNGChunkType::Palette).
	 * @return ?TImageChunk The chunk, or null when absent.
	 */
	public function getChunk(string $type): ?TImageChunk
	{
		foreach ($this->getChunks() as $chunk) {
			if ($chunk->getType() === $type) {
				return $chunk;
			}
		}
		return null;
	}

	/**
	 * Replaces the whole chunk list.  Ordering is the caller's responsibility here; the
	 * chunk-at-a-time {@see setChunk()} and {@see addChunk()} maintain {@see ChunkOrder}
	 * instead.  {@see compose()} recomputes every CRC, so a chunk needs none.
	 * @param array<int, TImageChunk> $chunks The chunks in file order.
	 * @throws TInvalidDataTypeException When a value is not a {@see TImageChunk}.
	 */
	public function setChunks(array $chunks): void
	{
		foreach ($chunks as $chunk) {
			if (!$chunk instanceof TImageChunk) {
				throw new TInvalidDataTypeException('png_chunk_invalid', get_debug_type($chunk));
			}
		}
		$this->_chunks = array_values($chunks);
		$this->forgetFacts();
	}

	/**
	 * Stores a chunk: an existing chunk of the same type is replaced in place, otherwise
	 * the chunk is inserted where {@see ChunkOrder} puts it — PNG's chunk order is
	 * normative, so appending would produce a file with data after IEND.  A type absent
	 * from the ordering is placed before IEND, which is valid for any ancillary chunk.
	 * @param TImageChunk $chunk The chunk.
	 */
	public function setChunk(TImageChunk $chunk): void
	{
		foreach ($this->_chunks as $i => $existing) {
			if ($existing->getType() === $chunk->getType()) {
				$this->_chunks[$i] = $chunk;
				$this->forgetFacts();
				return;
			}
		}
		$this->addChunk($chunk);
	}

	/**
	 * Inserts a chunk at its {@see ChunkOrder} position even when one of the same type is
	 * present, for the types PNG allows more than once (IDAT and the text chunks): before
	 * the first chunk that ranks with it or after it.  A chunk that goes by the palette
	 * ({@see PaletteDependents}) is looked a place for after the palette only: a text
	 * chunk ranks after all three and may stand before the palette, and placed before
	 * that text the chunk came before the palette it must follow.
	 * @param TImageChunk $chunk The chunk.
	 */
	public function addChunk(TImageChunk $chunk): void
	{
		$rank = self::rankOf($chunk->getType()) ?? self::rankOf(TPNGChunkType::End);
		$floor = 0;
		foreach (in_array($chunk->getType(), self::PaletteDependents, true) ? $this->_chunks : [] as $i => $existing) {
			if ($existing->getType() === TPNGChunkType::Palette) {
				$floor = $i + 1;
			}
		}
		foreach ($this->_chunks as $i => $existing) {
			$existingRank = self::rankOf($existing->getType());
			if ($i >= $floor && $existingRank !== null && $existingRank >= $rank) {
				array_splice($this->_chunks, $i, 0, [$chunk]);
				return;
			}
		}
		$this->_chunks[] = $chunk;
	}

	/**
	 * Returns where a chunk type stands in {@see ChunkOrder}.
	 * @param string $type The four-character chunk type.
	 * @return ?int The rank, or null for a type the ordering does not name.
	 */
	private static function rankOf(string $type): ?int
	{
		$rank = array_search($type, self::ChunkOrder, true);
		return $rank === false ? null : $rank;
	}

	/**
	 * Removes every chunk of a type.
	 * @param string $type The four-character chunk type.
	 * @return bool Whether a chunk was removed.
	 */
	public function removeChunk(string $type): bool
	{
		$before = count($this->_chunks);
		$this->_chunks = array_values(array_filter($this->_chunks, fn (TImageChunk $c): bool => $c->getType() !== $type));
		$this->forgetFacts();
		return count($this->_chunks) !== $before;
	}

	/**
	 * Puts a chunk where the first of the chunks a test picks stands, and removes the
	 * others it picks: how a carrier is written so that the file holds it once, in the
	 * place it was read from.  Where the test picks none the chunk is placed by
	 * {@see ChunkOrder}.
	 * @param \Closure $picks Says of a chunk whether it is one of those replaced.
	 * @param ?TImageChunk $chunk The chunk, or null to remove every chunk picked.
	 */
	private function replaceChunks(\Closure $picks, ?TImageChunk $chunk): void
	{
		$kept = [];
		$placed = $chunk === null;
		foreach ($this->_chunks as $existing) {
			if (!$picks($existing)) {
				$kept[] = $existing;
			} elseif (!$placed) {
				$kept[] = $chunk;
				$placed = true;
			}
		}
		$this->_chunks = $kept;
		if (!$placed) {
			$this->addChunk($chunk);
		}
		$this->forgetFacts();
	}

	/**
	 * Tells where chunks stand now.  A scrub finds what it removes before it removes any of
	 * it, and by then a chunk found in one place may stand in another, an earlier one
	 * having gone: it is known by what it is, and never by where it stood.
	 * @param TImageChunk[] $chunks The chunks.
	 * @return int[] The places of those the file still holds.
	 */
	private function placesOf(array $chunks): array
	{
		$wanted = [];
		foreach ($chunks as $chunk) {
			$wanted[spl_object_id($chunk)] = true;
		}
		$places = [];
		foreach ($this->_chunks as $place => $chunk) {
			if (isset($wanted[spl_object_id($chunk)])) {
				$places[] = $place;
			}
		}
		return $places;
	}

	/**
	 * Removes chunks by their places and, where animation chunks went with them, numbers
	 * the ones that stay again: a decoder checks that the sequence numbers of the frame
	 * controls and the frame data run on without a gap.
	 * @param int[] $places The places of the chunks to remove.
	 */
	private function dropChunks(array $places): void
	{
		$renumber = false;
		foreach ($places as $place) {
			$renumber = $renumber || in_array($this->_chunks[$place]->getType(), [TPNGChunkType::FrameControl, TPNGChunkType::FrameData], true);
			unset($this->_chunks[$place]);
		}
		$this->_chunks = array_values($this->_chunks);
		$sequence = 0;
		foreach ($renumber ? $this->_chunks : [] as $chunk) {
			if (in_array($chunk->getType(), [TPNGChunkType::FrameControl, TPNGChunkType::FrameData], true)) {
				$number = pack('N', $sequence++);
				if (!str_starts_with($chunk->getData(), $number)) {
					$chunk->setData($number . substr($chunk->getData(), 4));
				}
			}
		}
		$this->forgetFacts();
	}

	/**
	 * Returns the ICC color profile, inflated from the `iCCP` chunk.
	 * @return ?string The ICC profile bytes, or null when absent or undecodable.
	 */
	public function getICCProfile(): ?string
	{
		$chunk = $this->getChunk(TPNGChunkType::ICCProfile);
		$profile = $chunk === null ? false : $this->inflateProfile($chunk);
		return $profile === false ? null : $profile;
	}

	/**
	 * Inflates the profile of an `iCCP` chunk: a name, a NUL, the compression method, then
	 * the zlib stream.
	 * @param TImageChunk $chunk The chunk.
	 * @return false|string The profile, or false when the chunk does not hold one that inflates.
	 */
	private function inflateProfile(TImageChunk $chunk): false|string
	{
		$payload = $chunk->getData();
		$nul = strpos($payload, "\x00");
		if ($nul === false || $nul + 2 > strlen($payload)) {
			return false;
		}
		return $this->inflate(substr($payload, $nul + 2));   // skip the name, NUL, and method byte
	}

	/**
	 * Sets (or removes, when null) the ICC color profile, written as the deflated `iCCP`
	 * chunk before any palette or image data, in the place of the one the file had.  A
	 * second `iCCP` chunk and the raw profiles another tool keeps a color profile in
	 * ({@see ColorProfileKeywords}) go, so that the file holds no profile to disagree with
	 * this one.
	 * @param ?string $profile The ICC profile bytes, or null to drop the chunk.
	 * @throws TIOException When ext-zlib is not loaded.
	 */
	public function setICCProfile(?string $profile): void
	{
		$chunk = null;
		if ($profile !== null) {
			// Deflated before anything goes, so a refusal leaves the file as it was.
			$payload = self::ICCProfileName . "\x00" . "\x00" . $this->deflate($profile);
			$chunk = new (static::ChunkClass)(TPNGChunkType::ICCProfile, strlen($payload), 0, $payload);
			// A file holds a profile or the statement that it is sRGB, never both: the profile
			// is what a decoder goes by, so the statement would at best repeat it.
			$this->removeChunk(TPNGChunkType::StandardRgb);
		}
		foreach (self::ColorProfileKeywords as $keyword) {
			$this->removeTextChunk($keyword);
		}
		$this->replaceChunks(static fn (TImageChunk $c): bool => $c->getType() === TPNGChunkType::ICCProfile, $chunk);
	}

	/**
	 * Reports what only a PNG can tell of: chunks that were read stating a checksum that
	 * was not theirs, which means the file was damaged -- a write states each anew, so
	 * nothing else would ever say so -- and an `sRGB` chunk beside an ICC profile, where a
	 * file may hold one of the two.  A lazy read does not check the checksums.
	 * @param int $types The {@see TConformanceCategory} flags to report.
	 * @return array<string, string> What is wrong, by field.
	 */
	protected function validateFormat(int $types): array
	{
		$found = [];
		if (($types & TConformanceCategory::Structure) && $this->_damaged !== []) {
			$found['PNG checksums'] = sprintf('%d of the chunks read (%s) stated a checksum that was not theirs', count($this->_damaged), implode(', ', array_unique($this->_damaged)));
		}
		if (($types & TConformanceCategory::Structure) && $this->getChunk(TPNGChunkType::ICCProfile) !== null && $this->getChunk(TPNGChunkType::StandardRgb) !== null) {
			$found['PNG sRGB'] = 'an sRGB chunk beside an ICC profile, where a file may hold one of the two';
		}
		return $found;
	}

	/**
	 * Corrects what {@see validateFormat()} reports: the `sRGB` chunk is removed, the
	 * profile being what a decoder goes by, and the checksums are the ones a write states.
	 * @param int $types The {@see TConformanceCategory} flags to correct.
	 * @return int The number of corrections made.
	 */
	protected function conformFormat(int $types): int
	{
		$found = $this->validateFormat($types);
		if (isset($found['PNG sRGB'])) {
			$this->removeChunk(TPNGChunkType::StandardRgb);
		}
		if (isset($found['PNG checksums'])) {
			$this->_damaged = [];
		}
		return count($found);
	}

	/**
	 * Returns the EXIF metadata of the first `eXIf` chunk, whose payload is bare TIFF bytes
	 * (PNG carries no `Exif\0\0` segment signature), or, in a file whose first holds
	 * nothing or that has none, of the first raw profile that holds an Exif block.
	 * @return ?\Prado\IO\Image\Meta\TEXIF The EXIF, or null when absent or unparsable.
	 */
	public function getEXIF(): ?\Prado\IO\Image\Meta\TEXIF
	{
		$place = $this->findPlaces()['Exif'];
		if ($place === null) {
			return null;
		}
		$chunk = $this->_chunks[$place];
		$data = (string) $this->carrierBytes($chunk);
		$exif = null;
		try {
			// Some writers put the signature of a JPEG segment before the TIFF structure.
			$exif = static::ExifClass::fromSegment($data) ?: static::ExifClass::fromTiffString($data);
		} catch (TIOException $e) {
		}
		$this->_facts[$this->touch($chunk)]['reads']['Exif'] = $exif !== null;
		if ($exif === null) {
			return null;
		}
		$exif->setSignature('');
		$exif->setIsTiffFile(false);   // a block inside a PNG, whatever its first directory holds
		return $exif;
	}

	/**
	 * Sets (or removes, when null) the EXIF metadata as an `eXIf` chunk, in the place of
	 * the first the file has.  The raw profiles that hold an Exif block go, and so does
	 * every other `eXIf` chunk: left as it was, a second one still said what this one no
	 * longer does.  A scrub is the exception, which has cleaned each of those where it
	 * lay and writes this one back beside them: only the profile this block was read
	 * from goes, the chunk taking its place.
	 * @param ?\Prado\IO\Image\Meta\TEXIF $exif The EXIF, or null to drop the chunk.
	 */
	public function setEXIF(?\Prado\IO\Image\Meta\TEXIF $exif): void
	{
		$chunk = null;
		$exif = $exif?->toBlock();
		if ($exif !== null) {
			$exif->setSignature('');   // the chunk holds no segment signature
			$chunk = $this->exifChunk($exif->toBinary());
		}
		if ($this->_cleaning && $chunk !== null) {
			$place = $this->findPlaces()['Exif'];
			if ($place !== null && $this->_chunks[$place]->getType() !== TPNGChunkType::Exif) {
				$this->swapChunk($this->_chunks[$place], null);
			}
			$this->setChunk($chunk);
			return;
		}
		$this->removeCarrierProfiles('Exif');
		$this->replaceChunks(static fn (TImageChunk $c): bool => $c->getType() === TPNGChunkType::Exif, $chunk);
	}

	/**
	 * Returns the Photoshop image-resource block carried in the {@see IrbKeyword} text
	 * chunk.  Where the file has no such chunk that decodes, a block that ImageMagick left
	 * under the {@see IptcKeyword} — which is where it puts the one it takes from a JPEG —
	 * is the file's.
	 * @return ?TPhotoshopIRB The resource block, or null when absent or undecodable.
	 */
	public function getPhotoshopIRB(): ?TPhotoshopIRB
	{
		$place = $this->findFirst(self::IrbKeyword)[self::IrbKeyword] ?? null;
		if ($place === null) {
			$profile = $this->readIptcProfile();
			return $profile !== null && $profile[1] instanceof TPhotoshopIRB ? $profile[1] : null;
		}
		$chunk = $this->_chunks[$place];
		$irb = static::IrbClass::parse((string) $this->carrierValue($chunk, true));
		$this->_facts[$this->touch($chunk)]['reads']['Photoshop'] = $irb !== false;
		return $irb === false ? null : $irb;
	}

	/**
	 * Sets (or removes, when null) the Photoshop image-resource block, written as the
	 * hex-encoded {@see IrbKeyword} text chunk ImageMagick and ExifTool interoperate on --
	 * or, where the block was read from the {@see IptcKeyword} profile, written back there,
	 * in the form that profile had, as ImageMagick and ExifTool both write it.  A block
	 * that holds nothing is removed: written, it would be a profile that does not decode.
	 * Every other chunk of the keyword goes with the one replaced, but in a scrub, which
	 * has cleaned each copy where it lay and writes only the chunk the block was read from.
	 * @param ?TPhotoshopIRB $irb The resource block, or null to drop it.
	 * @throws TIOException When the chunk is to be deflated and ext-zlib is not loaded.
	 */
	public function setPhotoshopIRB(?TPhotoshopIRB $irb): void
	{
		$this->writeResourceBlock($irb, false);
	}

	/**
	 * Writes (or removes, when null) the resource block where it is read from: the
	 * {@see IrbKeyword} chunk, in the place and the form of the one the file has, or the
	 * {@see IptcKeyword} profile where the file has no such chunk and the block was read
	 * from that profile ({@see writeIptcProfile()}).  A new block is written as an
	 * {@see IrbKeyword} chunk, deflated.  The new chunk is built before any other goes, so
	 * a write that is refused -- one that has to deflate where ext-zlib is not loaded --
	 * leaves the file as it was.  In a scrub only the chunk the block, or the record set
	 * the scrub emptied, was read from is written or removed: each copy beside it has been
	 * cleaned where it lies, and a chunk that does not read is an unread carrier, which a
	 * scrub of other categories leaves.
	 * @param ?TPhotoshopIRB $irb The resource block, or null -- or one that holds nothing -- to drop it.
	 * @param bool $dropProfile Whether the {@see IptcKeyword} profile goes whatever it holds.
	 * @throws TIOException When the chunk is to be deflated and ext-zlib is not loaded.
	 */
	private function writeResourceBlock(?TPhotoshopIRB $irb, bool $dropProfile): void
	{
		$first = $this->findFirst();
		$own = $first[self::IrbKeyword] ?? null;
		$other = $first[self::IptcKeyword] ?? null;
		$bytes = $irb?->toBinary() ?? '';
		$fromProfile = $own === null && $other !== null && $this->iptcKind($this->_chunks[$other]) === 'Photoshop';
		if ($fromProfile && $bytes !== '') {
			$this->writeIptcProfile($bytes);
			return;
		}
		// A block read from the other keyword that is removed goes from there too.
		$dropProfile = $dropProfile || $fromProfile;
		$chunk = $bytes === '' ? null : $this->rawProfileChunk(self::IrbKeyword, '8bim', $bytes, $own === null || $this->carrierFacts($this->_chunks[$own])[1]);
		$read = $own ?? ($dropProfile ? $other : null);
		if ($this->_cleaning && $read !== null) {
			// A scrub has cleaned each copy where it lay, and leaves what it does not read
			// to be removed as that: only the chunk the block was read from is written.
			$this->swapChunk($this->_chunks[$read], $chunk);
			return;
		}
		// Where the first of the chunks it takes the place of stood.
		$replaced = $dropProfile ? [self::IrbKeyword, self::IptcKeyword] : [self::IrbKeyword];
		$this->replaceChunks(static fn (TImageChunk $c): bool => in_array(self::keywordOf($c), $replaced, true), $chunk);
	}

	/**
	 * Writes the {@see IptcKeyword} profile back in the place and the form of the one the
	 * file reads -- under that keyword and deflated as it was -- holding what it held:
	 * a record set as it is, or the resource block that holds one.  Every other chunk of
	 * that keyword goes, as every other of the {@see IrbKeyword} goes when that is
	 * written, so the file holds no copy to disagree with it -- but in a scrub, which
	 * leaves them to be judged as what they are.
	 * @param string $bytes The record set, or the resource block, as it is written.
	 * @throws TIOException When the chunk is to be deflated and ext-zlib is not loaded.
	 */
	private function writeIptcProfile(string $bytes): void
	{
		$place = $this->findFirst(self::IptcKeyword)[self::IptcKeyword];   // the caller has found it
		$chunk = $this->rawProfileChunk(self::IptcKeyword, self::ProfileNames[self::IptcKeyword], $bytes, $this->carrierFacts($this->_chunks[$place])[1]);
		if ($this->_cleaning) {
			$this->swapChunk($this->_chunks[$place], $chunk);   // the others are a scrub's to judge
			return;
		}
		$this->replaceChunks(static fn (TImageChunk $c): bool => self::keywordOf($c) === self::IptcKeyword, $chunk);
	}

	/**
	 * Reads the {@see IptcKeyword} profile.  It holds a record set as it is, or — as
	 * ImageMagick writes the one it takes from a JPEG — the Photoshop resource block
	 * that held the record set there.
	 * @return ?array{0: string, 1: TIPTC|TPhotoshopIRB, 2: string} `IPTC` or `Photoshop`, the
	 *   carrier, and its bytes; null when the file has no such profile or it reads as
	 *   neither.
	 */
	protected function readIptcProfile(): ?array
	{
		$place = $this->findFirst(self::IptcKeyword)[self::IptcKeyword] ?? null;
		return $place === null ? null : $this->readIptcChunk($this->_chunks[$place], true);
	}

	/**
	 * Reads a chunk of the {@see IptcKeyword} profile as the record set or the resource
	 * block it holds, and notes which.
	 * @param TImageChunk $chunk The text chunk of the profile.
	 * @param bool $evict Whether what it decodes to is kept at the cost of what is held of
	 *   other chunks ({@see hold()}).
	 * @return ?array{0: string, 1: TIPTC|TPhotoshopIRB, 2: string} `IPTC` or `Photoshop`, the
	 *   carrier, and its bytes; null when it reads as neither.
	 */
	private function readIptcChunk(TImageChunk $chunk, bool $evict): ?array
	{
		$bytes = $this->carrierValue($chunk, true, $evict);
		$found = null;
		foreach ($bytes === null ? [] : ['Photoshop', 'IPTC'] as $kind) {
			$carrier = $this->readFurtherCarrier($kind, $bytes);
			if ($carrier instanceof TPhotoshopIRB || $carrier instanceof TIPTC) {
				$found = [$kind, $carrier, $bytes];
				break;
			}
		}
		$this->_facts[$this->touch($chunk)]['iptc'] = $found[0] ?? '';
		return $found;
	}

	/**
	 * Returns the IPTC record set from the Photoshop resource block, falling back to a
	 * bare IIM block in the {@see IptcKeyword} chunk that other writers produce.
	 * @return ?TIPTC The IPTC record set, or null when absent.
	 */
	public function getIPTC(): ?TIPTC
	{
		$iptc = $this->getPhotoshopIRB()?->getIPTC();
		if ($iptc !== null) {
			return $iptc;
		}
		$profile = $this->readIptcProfile();
		return $profile !== null && $profile[1] instanceof TIPTC ? $profile[1] : null;
	}

	/**
	 * Sets (or removes, when null) the IPTC record set, stored inside the Photoshop
	 * resource block of the {@see IrbKeyword} chunk — PNG defines no IPTC chunk of its
	 * own, and this is the form ImageMagick, Photoshop, and ExifTool exchange.  Any bare
	 * {@see IptcKeyword} block is dropped so the two cannot disagree, once the chunk that
	 * takes its place is made: a write that is refused leaves both as they were.
	 *
	 * The set is written where it is read from.  Where the {@see IrbKeyword} chunk holds
	 * no set -- or the file has none -- the {@see IptcKeyword} profile it was read from is
	 * written back in the form it had: the resource block that holds the set, as
	 * ImageMagick and ExifTool write one, or the set as it is.  ImageMagick writes a file
	 * with both when it is given both profiles, and the set put into the block instead
	 * left the profile it was read from as it was, in a scrub, which writes only that one
	 * chunk.  A set with nothing in it, in a file with no resource block to hold it, is
	 * removed as null is, and so is one read from a profile that holds a bare set.
	 * @param ?TIPTC $iptc The IPTC record set, or null to drop it.
	 * @throws TIOException When the chunk is to be deflated and ext-zlib is not loaded.
	 */
	public function setIPTC(?TIPTC $iptc): void
	{
		$first = $this->findFirst();
		// Read from the profile wherever the resource block holds no set, as getIPTC() reads it.
		$profile = isset($first[self::IptcKeyword]) && !$this->hasIptcInBlock($first) ? $this->_chunks[$first[self::IptcKeyword]] : null;
		if ($profile !== null && $this->iptcKind($profile) === 'IPTC') {
			$bytes = $iptc?->toBinary(null, false) ?? '';   // the datasets, with no resource block about them
			if ($bytes !== '') {
				$this->writeIptcProfile($bytes);
				return;
			}
			if (isset($first[self::IrbKeyword])) {
				// The block holds no set to remove, and stays as it is.
				if ($this->_cleaning) {
					$this->swapChunk($profile, null);
				} else {
					$this->removeTextChunk(self::IptcKeyword);
				}
				return;
			}
		}
		$irb = $this->getPhotoshopIRB();   // before the profile goes: the block may be read from it
		// A set with nothing in it, where no block holds one, is no carrier: written, it was
		// a resource block the file had not held, made by a scrub that emptied the set.
		if ($iptc === null || ($irb === null && $iptc->getCount() === 0)) {
			$irb?->setIPTC(null);
			$this->writeResourceBlock($irb === null || $irb->getResources() === [] ? null : $irb, true);
			return;
		}
		$irb ??= new (static::IrbClass)();
		$irb->setIPTC($iptc);
		$this->writeResourceBlock($irb, true);
	}

	/**
	 * Decodes a `Raw profile type <name>` text chunk, the first of its keyword that
	 * decodes: a newline, the profile name, a newline, the byte count, a newline, then the
	 * bytes in hexadecimal.  The hexadecimal is read tolerantly — any line breaking or
	 * padding a writer chose is ignored.
	 * @param string $keyword The text-chunk keyword.
	 * @return ?string The profile bytes, or null when the chunk is absent or malformed.
	 */
	protected function getRawProfile(string $keyword): ?string
	{
		$place = $this->findFirst($keyword)[$keyword] ?? null;
		return $place === null ? null : $this->carrierValue($this->_chunks[$place], true);
	}

	/**
	 * Decodes the text of a raw profile: the name line, the length line, and the bytes in
	 * hexadecimal, read a window at a time so that the text is not held twice more while
	 * it is taken apart.
	 * @param string $text The text of the chunk.
	 * @return array{0: ?string, 1: int} The profile bytes, or null when the text is not a
	 *   profile, and how many bytes of the text are no part of one: a name no tool gives a
	 *   profile, a length that is not the profile's, and whatever among the hexadecimal
	 *   is neither a digit nor white space.
	 */
	private static function readRawProfile(string $text): array
	{
		$start = strspn($text, "\n");
		$name = strpos($text, "\n", $start);
		$length = $name === false ? false : strpos($text, "\n", $name + 1);
		if ($length === false) {
			return [null, 0];
		}
		$bytes = '';
		$odd = '';
		$slack = 0;
		for ($at = $length + 1, $end = strlen($text); $at < $end; $at += 0x10000) {
			$window = substr($text, $at, 0x10000);
			$slack += strlen((string) preg_replace('/[0-9A-Fa-f\x09-\x0D\x20]+/', '', $window));
			$hex = $odd . preg_replace('/[^0-9A-Fa-f]+/', '', $window);
			$odd = strlen($hex) % 2 === 1 ? substr($hex, -1) : '';
			$bytes .= hex2bin(substr($hex, 0, strlen($hex) - strlen($odd)));
		}
		if ($bytes === '' || $odd !== '') {
			return [null, 0];
		}
		$named = substr($text, $start, $name - $start);
		$stated = substr($text, $name + 1, $length - $name - 1);
		$slack += preg_match(static::ProfileNamePattern, trim($named)) === 1 ? 0 : strlen($named);
		$slack += trim($stated) === (string) strlen($bytes) ? 0 : strlen($stated);
		return [$bytes, $slack];
	}

	/**
	 * Builds a `Raw profile type <name>` text chunk: deflated as `zTXt`, the way a
	 * profile-bearing chunk is normally stored, or plain as `tEXt`.
	 * @param string $keyword The text-chunk keyword.
	 * @param string $name The profile name written in the payload.
	 * @param string $bytes The profile bytes.
	 * @param bool $compressed Whether the text is deflated. Default true.
	 * @throws TIOException When the text is to be deflated and ext-zlib is not loaded.
	 * @return TImageChunk The chunk.
	 */
	protected function rawProfileChunk(string $keyword, string $name, string $bytes, bool $compressed = true): TImageChunk
	{
		$text = "\n" . $name . "\n" . sprintf('%8d', strlen($bytes)) . "\n"
			. rtrim(chunk_split(bin2hex($bytes), 72, "\n"), "\n") . "\n";
		$payload = $keyword . "\x00" . ($compressed ? "\x00" . $this->deflate($text) : $text);
		$identifier = isset(self::CarrierProfiles[$keyword]) && str_starts_with($bytes, TJPEG::XMP_IDENTIFIER) ? TJPEG::XMP_IDENTIFIER : '';
		return $this->noteBuilt(new (static::ChunkClass)($compressed ? TPNGChunkType::CompressedText : TPNGChunkType::Text, strlen($payload), 0, $payload), $bytes !== '', $compressed, $identifier, strlen($text));
	}

	/**
	 * Removes the raw profiles and the chunks of another tool's form that hold a kind of
	 * carrier, so that a file whose carrier is written holds no other copy to disagree
	 * with it.  Each chunk is asked what it holds: an `APP1` profile holds either kind, and
	 * told by the first of its keyword, a packet written removed the Exif block that stood
	 * in the profile after it, and the packet stayed that stood after an Exif block.  The
	 * profiles are decoded to be told apart in the order they stand, up to one
	 * {@see getMaxInflatedSize() inflation ceiling} for all of them; a profile past that,
	 * of a kind not known by then, is left, a copy beside the carrier that a scrub
	 * cleans where it lies.
	 * @param string $kind `Exif` or `XMP`.
	 */
	protected function removeCarrierProfiles(string $kind): void
	{
		$spent = 0;
		$pool = static::getMaxInflatedSize();
		$kept = [];
		foreach ($this->_chunks as $chunk) {
			$key = (string) self::carrierKey($chunk);
			if (str_starts_with($key, "\0")) {
				$held = self::OtherCarrierChunks[substr($key, 1)];
			} elseif (!isset(self::CarrierProfiles[$key])) {
				$held = null;
			} elseif (isset($this->_facts[$this->touch($chunk)]['carrier'])) {
				$held = $this->profileKind($chunk);
			} elseif ($spent <= $pool) {
				$held = $this->profileKind($chunk, false);
				$spent += $this->_facts[spl_object_id($chunk)]['inflated'];
			} else {
				$held = null;   // not told apart within the ceiling
			}
			if ($held !== $kind) {
				$kept[] = $chunk;
			}
		}
		if (count($kept) < count($this->_chunks)) {
			$this->_chunks = $kept;
			$this->forgetFacts();
		}
	}

	/**
	 * Indicates whether ext-zlib, which is suggested rather than required, is loaded.
	 * @return bool Whether compressed chunks can be inflated and deflated.
	 */
	protected function hasZlib(): bool
	{
		return function_exists('gzuncompress');
	}

	/**
	 * Returns the inflation ceiling: the most bytes a compressed chunk may inflate to.
	 * @return int The ceiling, in bytes: the one {@see setMaxInflatedSize() set}, else the
	 *   one a subclass states as its own {@see MaxInflatedSize}, else the
	 *   {@see TImageFile::getMemoryBudget() memory budget}'s, else {@see MaxInflatedSize}.
	 */
	public static function getMaxInflatedSize(): int
	{
		$own = static::MaxInflatedSize === self::MaxInflatedSize ? null : static::MaxInflatedSize;
		return self::$_maxInflatedSize ?? $own ?? self::getBudgetCeiling(self::BudgetBytesPerInflatedByte) ?? self::MaxInflatedSize;
	}

	/**
	 * Sets the inflation ceiling.  Raise it, with the memory limit, to read a compressed
	 * chunk that really is that large.
	 * @param ?int $bytes The ceiling in bytes, or null to leave it to the
	 *   {@see TImageFile::getMemoryBudget() memory budget} again.  Zero reads every
	 *   compressed chunk as undecodable.
	 * @throws TInvalidDataValueException When the ceiling is negative.
	 */
	public static function setMaxInflatedSize(?int $bytes): void
	{
		self::assertCeiling($bytes, 'inflation');
		self::$_maxInflatedSize = $bytes;
	}

	/**
	 * Inflates the zlib stream of a compressed chunk, to at most the
	 * {@see getMaxInflatedSize() inflation ceiling}.  The stream is handed to zlib
	 * {@see InflateStep} bytes at a time and given up the moment what it has inflated to
	 * passes the ceiling: asked for the whole of it with the ceiling as a bound, zlib
	 * inflated up to an eighth past that before it refused.  What follows the end of the
	 * stream is not read, and is no part of what the chunk inflates to.
	 * @param string $data The zlib stream.
	 * @return false|string The inflated bytes, or false when they cannot be had: a corrupt
	 *   stream, one cut short, one that inflates past the ceiling, or no ext-zlib to
	 *   inflate with.
	 */
	protected function inflate(string $data): false|string
	{
		$this->_inflateRead = 0;
		$this->_inflateMade = 0;
		$ceiling = static::getMaxInflatedSize();
		if ($ceiling <= 0 || !$this->hasZlib()) {
			return false;
		}
		$context = inflate_init(ZLIB_ENCODING_DEFLATE);
		$inflated = '';
		for ($at = 0, $length = strlen($data); $at < $length; $at += static::InflateStep) {
			$piece = @inflate_add($context, substr($data, $at, static::InflateStep), ZLIB_SYNC_FLUSH);
			if ($piece === false) {
				return false;
			}
			$this->_inflateMade += strlen($piece);
			if ($this->_inflateMade > $ceiling) {
				return false;
			}
			$inflated .= $piece;
			if (inflate_get_status($context) === ZLIB_STREAM_END) {
				$this->_inflateRead = inflate_get_read_len($context);
				return $inflated;
			}
		}
		return false;   // the stream ends before it says it does
	}

	/**
	 * Deflates the payload of a compressed chunk into a zlib stream.
	 * @param string $data The bytes to compress.
	 * @throws TIOException When ext-zlib is not loaded.
	 * @return string The zlib stream.
	 */
	protected function deflate(string $data): string
	{
		if (!$this->hasZlib()) {
			throw new TIOException('png_zlib_required');
		}
		return gzcompress($data);
	}

	/**
	 * Returns the keyword of a text chunk.  The type is looked at before the data, so
	 * that image data a lazy read left in its source is never read to find it has none.
	 * @param TImageChunk $chunk The chunk.
	 * @return ?string The keyword, '' for a text chunk that has none, or null for a chunk
	 *   that is not text.
	 */
	private static function keywordOf(TImageChunk $chunk): ?string
	{
		if (!in_array($chunk->getType(), self::TextChunks, true)) {
			return null;
		}
		$data = $chunk->getData();
		$nul = strpos($data, "\0");
		return $nul === false ? '' : substr($data, 0, $nul);
	}

	/**
	 * Returns what the chunks of one carrier are known by: the keyword of a text chunk,
	 * or, for a chunk of {@see OtherCarrierChunks}, a zero byte and its type in lower
	 * case, which no keyword can be.
	 * @param TImageChunk $chunk The chunk.
	 * @return ?string The key, or null for a chunk that is neither.
	 */
	private static function carrierKey(TImageChunk $chunk): ?string
	{
		$type = $chunk->getType();
		$lower = strtolower($type);
		if ($type !== TPNGChunkType::Exif && isset(self::OtherCarrierChunks[$lower])) {
			return "\0" . $lower;
		}
		return self::keywordOf($chunk);
	}

	/**
	 * Reads a chunk of {@see OtherCarrierChunks} as ExifTool does: a packet as it is, and
	 * an Exif block past the signature of a JPEG segment, inflated where its data opens
	 * with a zero byte.
	 * @param TImageChunk $chunk The chunk.
	 * @return array{0: ?string, 1: bool, 2: int} The carrier's bytes, or null where they
	 *   cannot be had; whether they are deflated; and how many bytes the chunk holds
	 *   beside them -- a length that is not theirs, and what follows the end of the
	 *   zlib stream.
	 */
	private function readOtherForm(TImageChunk $chunk): array
	{
		$data = $chunk->getData();
		if (self::OtherCarrierChunks[strtolower($chunk->getType())] === 'XMP') {
			return [$data === '' ? null : $data, false, 0];
		}
		if (str_starts_with($data, static::ExifClass::ExifSignature)) {
			$data = substr($data, strlen(static::ExifClass::ExifSignature));
		}
		if (!str_starts_with($data, "\0")) {
			return [$data === '' ? null : $data, false, 0];
		}
		$stream = substr($data, 5);
		$block = strlen($data) < 5 ? false : $this->inflate($stream);
		if ($block === false || $block === '') {
			return [null, true, 0];
		}
		$stated = unpack('N', substr($data, 1, 4))[1];
		return [$block, true, ($stated === strlen($block) ? 0 : 4) + strlen($stream) - $this->_inflateRead];
	}

	/**
	 * Builds a chunk of {@see OtherCarrierChunks} in the form of another: of its type,
	 * and compressed as ExifTool writes it where that one was.
	 * @param TImageChunk $chunk The chunk whose form is followed.
	 * @param string $bytes The carrier's bytes.
	 * @throws TIOException When the block is to be deflated and ext-zlib is not loaded.
	 * @return TImageChunk The chunk.
	 */
	private function otherFormChunk(TImageChunk $chunk, string $bytes): TImageChunk
	{
		$compressed = $this->carrierFacts($chunk)[1];
		$data = $compressed ? "\0" . pack('N', strlen($bytes)) . $this->deflate($bytes) : $bytes;
		return $this->noteBuilt(new (static::ChunkClass)($chunk->getType(), strlen($data), 0, $data), $bytes !== '', $compressed, '', strlen($bytes));
	}

	/**
	 * Reads a text chunk past its keyword: the text of a `tEXt` chunk as it is, of a
	 * `zTXt` chunk inflated, and of an `iTXt` chunk past its compression flag and method,
	 * its language tag and its translated keyword, inflated where the flag says so.
	 * @param TImageChunk $chunk The text chunk.
	 * @return array{0: ?string, 1: bool, 2: int} The text, or null where it cannot be
	 *   had; whether it is deflated; and how many bytes the chunk holds beside its keyword
	 *   and its text -- a language tag, a translated keyword, and what follows the end of
	 *   the zlib stream.
	 */
	private function readText(TImageChunk $chunk): array
	{
		$data = $chunk->getData();
		$type = $chunk->getType();
		$at = (int) strpos($data, "\0") + 1;
		if ($type === TPNGChunkType::Text) {
			return [substr($data, $at), false, 0];
		}
		$slack = 0;
		if ($type === TPNGChunkType::InternationalText) {
			$language = strlen($data) < $at + 2 ? false : strpos($data, "\0", $at + 2);
			$translated = $language === false ? false : strpos($data, "\0", $language + 1);
			if ($translated === false) {
				return [null, false, 0];   // cut off before its text
			}
			$slack = $translated - $at - 3;   // the tag and the translated keyword, without the NUL between
			if ($data[$at] !== "\x01") {
				return [substr($data, $translated + 1), false, $slack];
			}
			$at = $translated;
		}
		// One byte before the stream: the compression method, or the NUL that ends the
		// translated keyword.
		$stream = substr($data, $at + 1);
		$text = $this->inflate($stream);
		return $text === false ? [null, true, 0] : [$text, true, $slack + strlen($stream) - $this->_inflateRead];
	}

	/**
	 * Removes every `tEXt`, `zTXt`, or `iTXt` chunk with a keyword.
	 * @param string $keyword The chunk keyword.
	 */
	protected function removeTextChunk(string $keyword): void
	{
		$this->_chunks = array_values(array_filter($this->_chunks, static fn (TImageChunk $c): bool => self::keywordOf($c) !== $keyword));
		$this->forgetFacts();
	}

	//
	// ─── What a chunk holds, worked out once ─────────────────────────────────
	//

	/**
	 * Returns the id under which what is known of a chunk is kept, discarding first what
	 * was worked out of a chunk that has since been given other data, or under another
	 * inflation ceiling.
	 * @param TImageChunk $chunk The chunk.
	 * @return int The key of the chunk in {@see $_facts}.
	 */
	private function touch(TImageChunk $chunk): int
	{
		$id = spl_object_id($chunk);
		$of = [$chunk->getType(), $chunk->getDeferredRange() ?? $chunk->getData(), static::getMaxInflatedSize()];
		if (($this->_facts[$id]['of'] ?? null) !== $of) {
			$this->letGo($id);
			$this->_facts[$id] = ['of' => $of];
		}
		return $id;
	}

	/**
	 * Discards what was worked out of chunks the file no longer holds.
	 */
	private function forgetFacts(): void
	{
		if ($this->_facts !== []) {
			$live = [];
			foreach ($this->_chunks as $chunk) {
				$live[spl_object_id($chunk)] = true;
			}
			$this->_facts = array_intersect_key($this->_facts, $live);
			foreach (array_diff_key($this->_holding, $live) as $id => $length) {
				$this->letGo($id);
			}
		}
	}

	/**
	 * Takes the bytes held of a chunk out of the count of what is held.
	 * @param int $id The key of the chunk in {@see $_facts}.
	 */
	private function letGo(int $id): void
	{
		$this->_heldValues -= $this->_holding[$id] ?? 0;
		unset($this->_holding[$id], $this->_facts[$id]['value']);
	}

	/**
	 * Keeps the bytes a chunk decodes to, for the next reader of that chunk.  All such
	 * bytes together are held to one {@see getMaxInflatedSize() inflation ceiling}: where
	 * these would pass it, the others are let go and decoded again when next asked for --
	 * or, for a copy beside the chunk an accessor reads, these are not kept: let go for a
	 * copy, the carrier itself was inflated again for every copy read after it.
	 * @param int $id The key of the chunk in {@see $_facts}.
	 * @param string $value The bytes.
	 * @param bool $evict Whether the bytes held of other chunks make room for these.
	 */
	private function hold(int $id, string $value, bool $evict): void
	{
		$this->letGo($id);
		if ($this->_heldValues + strlen($value) > static::getMaxInflatedSize()) {
			if (!$evict) {
				return;
			}
			foreach (array_keys($this->_holding) as $other) {
				$this->letGo($other);
			}
		}
		$this->_facts[$id]['value'] = $value;
		$this->_holding[$id] = strlen($value);
		$this->_heldValues += strlen($value);
	}

	/**
	 * Decodes what a carrier's text chunk holds: the text of a chunk keyed
	 * {@see XmpKeyword}, and of any other the bytes of the raw profile its text is.  A
	 * chunk is inflated and decoded once and what was learned of it is kept; the bytes
	 * themselves are kept only where the caller says they will be asked for again, and
	 * only where getting them takes more than cutting them out of the chunk.
	 * @param TImageChunk $chunk The text chunk.
	 * @param bool $keep Whether the bytes are kept for the next reader.
	 * @param bool $evict Whether they are kept at the cost of those held of other chunks
	 *   ({@see hold()}). Default true.
	 * @return ?string The bytes, or null when the chunk does not decode.
	 */
	private function carrierValue(TImageChunk $chunk, bool $keep, bool $evict = true): ?string
	{
		$id = $this->touch($chunk);
		if (isset($this->_facts[$id]['value']) || !($this->_facts[$id]['carrier'][0] ?? true)) {
			return $this->_facts[$id]['value'] ?? null;
		}
		$keyword = (string) self::carrierKey($chunk);
		$other = str_starts_with($keyword, "\0");
		[$value, $compressed, $slack] = $other ? $this->readOtherForm($chunk) : $this->readText($chunk);
		$this->_facts[$id]['inflated'] = $compressed ? $this->_inflateMade : 0;
		$profile = $keyword !== self::XmpKeyword && !$other;
		if ($value !== null && $profile) {
			[$value, $more] = self::readRawProfile($value);
			$slack += $more;
		}
		// The identifier a JPEG segment puts before a packet, where a profile has it.
		$identifier = isset(self::CarrierProfiles[$keyword]) && str_starts_with((string) $value, TJPEG::XMP_IDENTIFIER) ? TJPEG::XMP_IDENTIFIER : '';
		$this->_facts[$id]['carrier'] = [$value !== null, $compressed, $value === null ? 0 : $slack, $identifier];
		if ($keep && $value !== null && ($compressed || $profile)) {
			$this->hold($id, $value, $evict);
		}
		return $value;
	}

	/**
	 * Tells what is known of a carrier's text chunk without its bytes.
	 * @param TImageChunk $chunk The text chunk.
	 * @param bool $keep Whether what it decodes to, if it is worked out now, is held where
	 *   there is room. Default true.
	 * @return array{0: bool, 1: bool, 2: int, 3: string} Whether it decodes; whether its
	 *   text is deflated; how many bytes it holds beside what it is defined to; and the
	 *   identifier of a JPEG segment before a packet, where a profile has it.
	 */
	private function carrierFacts(TImageChunk $chunk, bool $keep = true): array
	{
		$id = $this->touch($chunk);
		if (!isset($this->_facts[$id]['carrier'])) {
			$this->carrierValue($chunk, true, $keep);
		}
		return $this->_facts[$id]['carrier'];
	}

	/**
	 * Returns the bytes of the carrier a chunk holds: the payload of an `eXIf` chunk, the
	 * text of a packet's chunk, or a raw profile without the identifier of a JPEG segment.
	 * @param TImageChunk $chunk The chunk.
	 * @param bool $keep Whether the bytes are kept for the next reader. Default true.
	 * @param bool $evict Whether they are kept at the cost of those held of other chunks.
	 *   Default true.
	 * @return ?string The bytes, or null when the chunk does not decode.
	 */
	private function carrierBytes(TImageChunk $chunk, bool $keep = true, bool $evict = true): ?string
	{
		if ($chunk->getType() === TPNGChunkType::Exif) {
			return $chunk->getData();
		}
		$value = $this->carrierValue($chunk, $keep, $evict);
		$identifier = $this->carrierFacts($chunk)[3];
		return $value === null || $identifier === '' ? $value : substr($value, strlen($identifier));
	}

	/**
	 * Tells which carrier one of the {@see CarrierProfiles} holds: an `xmp` profile, and an
	 * `APP1` profile that opens as a JPEG's packet segment does, hold a packet.  A chunk of
	 * {@see OtherCarrierChunks} holds what its type says.
	 * @param TImageChunk $chunk The text chunk of the profile, or the chunk.
	 * @param bool $keep Whether what it decodes to, if it is worked out now, is held at the
	 *   cost of what is held of other chunks: so for a chunk a carrier is read from, and
	 *   not for a copy beside one ({@see hold()}). Default true.
	 * @return string `Exif` or `XMP`.
	 */
	private function profileKind(TImageChunk $chunk, bool $keep = true): string
	{
		$key = (string) self::carrierKey($chunk);
		if (str_starts_with($key, "\0")) {
			return self::OtherCarrierChunks[substr($key, 1)];
		}
		return $this->carrierFacts($chunk, $keep)[3] !== '' || self::keywordOf($chunk) === 'Raw profile type xmp' ? 'XMP' : 'Exif';
	}

	/**
	 * Reads a chunk beside the one an accessor reads as the carrier it would be, and
	 * notes whether it read.
	 * @param TImageChunk $chunk The chunk.
	 * @param string $kind `Exif`, `XMP`, `IPTC` or `Photoshop`.
	 * @return null|\Prado\IO\Image\Meta\TEXIF|\Prado\IO\Image\Meta\TXMP|TIPTC|TPhotoshopIRB The
	 *   carrier, or null when the chunk does not read as one.
	 */
	private function readCopy(TImageChunk $chunk, string $kind): null|\Prado\IO\Image\Meta\TEXIF|\Prado\IO\Image\Meta\TXMP|TIPTC|TPhotoshopIRB
	{
		// Kept where there is room: a scrub that sorts the copies reads each again to clean it.
		$bytes = $this->carrierBytes($chunk, true, false);
		$carrier = $bytes === null ? null : $this->readFurtherCarrier($kind, $bytes);
		$this->_facts[$this->touch($chunk)]['reads'][$kind] = $carrier !== null;
		return $carrier;
	}

	/**
	 * Tells whether a chunk reads as a carrier, reading it only where that is not known.
	 * @param TImageChunk $chunk The chunk.
	 * @param string $kind `Exif`, `XMP`, `IPTC` or `Photoshop`.
	 * @return bool Whether it reads.
	 */
	private function readsAs(TImageChunk $chunk, string $kind): bool
	{
		return $this->_facts[$this->touch($chunk)]['reads'][$kind] ?? $this->readCopy($chunk, $kind) !== null;
	}

	/**
	 * Tells what a chunk of the {@see IptcKeyword} profile holds, reading it only where
	 * that is not known.
	 * @param TImageChunk $chunk The text chunk of the profile.
	 * @param bool $evict Whether what it decodes to is kept at the cost of what is held of
	 *   other chunks: so for the chunk the record set is read from, and not for a copy
	 *   beside it ({@see hold()}). Default true.
	 * @return string `Photoshop`, `IPTC`, or '' for a profile that reads as neither.
	 */
	private function iptcKind(TImageChunk $chunk, bool $evict = true): string
	{
		$id = $this->touch($chunk);
		if (!isset($this->_facts[$id]['iptc'])) {
			$this->readIptcChunk($chunk, $evict);
		}
		return $this->_facts[$id]['iptc'];
	}

	/**
	 * Tells what a raw profile after the first of its keyword is a copy of: a resource
	 * block under the {@see IrbKeyword}, what an {@see IptcKeyword} profile holds, and the
	 * carrier one of the {@see CarrierProfiles} holds.
	 * @param TImageChunk $chunk The text chunk of the profile.
	 * @param string $keyword Its keyword.
	 * @return string `Exif`, `XMP`, `IPTC` or `Photoshop`, or '' for an {@see IptcKeyword}
	 *   profile that reads as neither of its carriers.
	 */
	private function copyKind(TImageChunk $chunk, string $keyword): string
	{
		return match ($keyword) {
			self::IrbKeyword => 'Photoshop',
			self::IptcKeyword => $this->iptcKind($chunk, false),
			default => $this->profileKind($chunk, false),
		};
	}

	/**
	 * Tells what is known of a color profile: of the `iCCP` chunk, or of one of the raw
	 * profiles another tool keeps one in ({@see ColorProfileKeywords}).
	 * @param TImageChunk $chunk The chunk.
	 * @return array{0: bool, 1: int, 2: int, 3: ?TICCProfile} Whether it holds a profile
	 *   that reads; how many bytes an `iCCP` chunk holds after the end of its zlib stream;
	 *   how many bytes lie past where the profile ends ({@see TImageFile::profileLength()});
	 *   and the profile as it reads, which is inflated and read the once for all three.
	 */
	private function colorFacts(TImageChunk $chunk): array
	{
		$id = $this->touch($chunk);
		if (!isset($this->_facts[$id]['color'])) {
			$chunked = $chunk->getType() === TPNGChunkType::ICCProfile;
			$profile = $chunked ? $this->inflateProfile($chunk) : ($this->carrierValue($chunk, false) ?? false);
			$tail = $chunked && $profile !== false ? strlen($chunk->getData()) - (int) strpos($chunk->getData(), "\0") - 2 - $this->_inflateRead : 0;
			$parsed = $profile === false ? null : static::IccClass::parse($profile);
			$this->_facts[$id]['color'] = [$parsed !== null, $tail, $parsed === null ? 0 : strlen((string) $profile) - self::profileLength((string) $profile), $parsed];
		}
		return $this->_facts[$id]['color'];
	}

	/**
	 * Finds the chunk each carrier keyword is read from: the first of that keyword that
	 * decodes.  One that does not decode is passed over, and so is no chunk "that is
	 * read" to anything that sorts the chunks, lists the copies or removes them: there is
	 * the one answer to which chunk holds a carrier, and this is it.
	 *
	 * The chunks that do not decode are what the search can be made to spend, and it
	 * spends no more than one {@see getMaxInflatedSize() inflation ceiling} on them for
	 * the whole file: once those tried have inflated to that much together, no more are
	 * tried, of any keyword, and after {@see MaxFurtherCopies} of one keyword no more of
	 * that one.  Tried one keyword at a time, each chunk to its own ceiling, sixteen
	 * chunks of each of seven keywords that inflate to text that is no profile held the
	 * first read for seconds.  The chunks of every keyword are gone through in the order
	 * they stand, whichever keyword is asked for, up to the one that answers it: what is
	 * decided of a chunk then depends on the chunks before it alone, and the answer for a
	 * keyword does not depend on which was asked first.
	 * @param ?string $only The one keyword to look for, or null for {@see XmpKeyword},
	 *   every keyword in {@see ProfileNames} and every chunk type in
	 *   {@see OtherCarrierChunks}, which is known by its {@see carrierKey()}.
	 * @return array<string, int> The place of the chunk that is read, by keyword.
	 */
	private function findFirst(?string $only = null): array
	{
		$first = [];
		$failed = [];
		$spent = 0;
		$pool = static::getMaxInflatedSize();
		foreach ($this->_chunks as $place => $chunk) {
			$keyword = self::carrierKey($chunk);
			if (($keyword !== self::XmpKeyword && !isset(self::ProfileNames[(string) $keyword]) && !str_starts_with((string) $keyword, "\0")) || isset($first[$keyword])
				|| ($failed[$keyword] ?? 0) >= static::MaxFurtherCopies || ($spent >= $pool && $spent > 0)) {
				continue;
			}
			// What another keyword's chunk decodes to is kept only where there is room: it is
			// decoded to be passed over, and not to be read.
			if ($this->carrierFacts($chunk, $only === null || $keyword === $only)[0]) {
				$first[$keyword] = $place;
				if ($keyword === $only) {
					break;
				}
			} else {
				$failed[$keyword] = ($failed[$keyword] ?? 0) + 1;
				$spent += $this->_facts[spl_object_id($chunk)]['inflated'];
			}
		}
		return $only === null ? $first : array_intersect_key($first, [$only => true]);
	}

	/**
	 * Finds where each carrier is read from.  The packet is that of the first chunk keyed
	 * {@see XmpKeyword} that decodes, and the Exif block that of the first `eXIf` chunk
	 * that holds anything; in a file with neither, each is read from the first raw profile
	 * or chunk another tool keeps one in ({@see CarrierProfiles}, {@see OtherCarrierChunks}).
	 * @return array{first: array<string, int>, XMP: ?int, Exif: ?int} The place of the
	 *   chunk read for each keyword ({@see findFirst()}), and the places the packet and
	 *   the Exif block are read from, null where the file has none.
	 */
	private function findPlaces(): array
	{
		$first = $this->findFirst();
		$xmp = $first[self::XmpKeyword] ?? null;
		$exif = null;
		foreach ($this->_chunks as $place => $chunk) {
			if ($chunk->getType() === TPNGChunkType::Exif) {
				$exif = $chunk->getData() === '' ? null : $place;
				break;
			}
		}
		$profiles = array_filter($first, static fn (string $key): bool => isset(self::CarrierProfiles[$key]) || str_starts_with($key, "\0"), ARRAY_FILTER_USE_KEY);
		asort($profiles);
		foreach ($profiles as $place) {
			if ($this->profileKind($this->_chunks[$place]) === 'XMP') {
				$xmp ??= $place;
			} else {
				$exif ??= $place;
			}
		}
		$places = ['first' => $first, 'XMP' => $xmp, 'Exif' => $exif];
		foreach ($this->_pinned ?? [] as $kind => $chunk) {
			$place = $chunk === null ? false : array_search($chunk, $this->_chunks, true);
			if ($place !== false) {
				$places[$kind] = $place;
			}
		}
		return $places;
	}

	/**
	 * Decides, for the scrub in hand, which chunks the packet and the Exif block are read
	 * from: the ones they are read from before any carrier is written back.  An `APP1`
	 * profile holds either, and only the first of its keyword is read; written back as
	 * the standard's chunk, the Exif block left a packet behind it the first, which the
	 * scrub then took for the carrier, cleaned again, and the packet the file was read
	 * with stayed as it was.  A chunk decided on is the one read for as long as the file
	 * holds it ({@see findPlaces()}); one written back in its place takes it over
	 * ({@see swapChunk()}).
	 */
	private function pinCarriers(): void
	{
		$places = $this->findPlaces();
		$chunk = fn (?int $place): ?TImageChunk => $place === null ? null : $this->_chunks[$place];
		$this->_pinned = ['XMP' => $chunk($places['XMP']), 'Exif' => $chunk($places['Exif'])];
	}

	//
	// ─── Privacy ─────────────────────────────────────────────────────────────
	//

	/**
	 * Removes identifying information from the whole file ({@see TImageFile::clearPrivateData()}).
	 * The flags are noted for as long as the scrub lasts, so that it does only the work
	 * they ask for: the image data is measured to its end only for
	 * {@see TPrivacyCategory::UnknownBlock}, and the copies of a carrier are read to tell
	 * which do not read only for {@see TPrivacyCategory::UnreadCarrier}.
	 * @param int $types The {@see TPrivacyCategory} flags to remove. Default {@see TPrivacyCategory::All}.
	 * @return int The number of fields, records, resources, chunks and directories removed.
	 */
	public function clearPrivateData(int $types = TPrivacyCategory::All): int
	{
		$this->_asked = $types;
		$this->_cleaning = true;
		try {
			return parent::clearPrivateData($types);
		} finally {
			$this->_asked = null;
			$this->_cleaning = false;
			$this->_pinned = null;
		}
	}

	/**
	 * Reports what the file holds that the library does not read
	 * ({@see TImageFile::getUnreadData()}), and image data it could not measure to its end:
	 * a stream that does not inflate, or one of more picture than
	 * {@see MaxMeasuredImageData}.  That is reported and not removed, being the picture
	 * or what is left of one.  So are the colors of a palette that no pixel was found
	 * drawn in, as `colors not judged`, where not every pixel was looked at: the picture
	 * is more than {@see setMaxPaletteWork()} allows, or its data is not whole.  Where
	 * ext-zlib is not loaded no image data is measured, and nothing is said of it.
	 * @param int $types The {@see TPrivacyCategory::Unread} kinds to report. Default all three.
	 * @return array<string, string> What is unread, by name, with what it is and its size.
	 */
	public function getUnreadData(int $types = TPrivacyCategory::Unread): array
	{
		$this->_asked = $types;
		try {
			$unread = parent::getUnreadData($types);
		} finally {
			$this->_asked = null;
		}
		[, $unmeasured, $unseen, $unjudged] = $types & TPrivacyCategory::UnknownBlock ? $this->measureImageData() : [[], null, [], null];
		if ($unmeasured !== null) {
			$unread['image data not measured'] = $unmeasured;
		}
		if ($unjudged !== null) {
			$unread['colors not judged'] = sprintf('%d entr%s of the palette that no pixel was found drawn in, but not every pixel was looked at (%s): kept', count($unseen), count($unseen) === 1 ? 'y' : 'ies', $unjudged);
		}
		return $unread;
	}

	/**
	 * Returns how much work one report or scrub of the file does to find the colors of its
	 * palette that no pixel is drawn in ({@see MaxPaletteWork}).
	 * @return int The work.
	 */
	public function getMaxPaletteWork(): int
	{
		return $this->_maxPaletteWork ?? static::MaxPaletteWork;
	}

	/**
	 * Sets how much work one report or scrub of the file does to find the colors of its
	 * palette that no pixel is drawn in.  They are told only by going through the rows of
	 * the picture and of each frame played, so a picture of more than this is not judged:
	 * the colors not met by then are reported as `colors not judged` and kept.
	 * @param ?int $value The work, about a byte of picture each: null for
	 *   {@see MaxPaletteWork}, PHP_INT_MAX for any amount, and zero judges no palette.
	 * @throws TInvalidDataValueException When the number is under zero.
	 */
	public function setMaxPaletteWork(?int $value): void
	{
		if ($value !== null && $value < 0) {
			throw new TInvalidDataValueException('png_palette_work_invalid', $value);
		}
		$this->_maxPaletteWork = $value;
	}

	/**
	 * Tells whether a kind of unread data is asked for by the scrub or the report in
	 * hand, and so is worth working out.
	 * @param int $category The {@see TPrivacyCategory::Unread} flag.
	 * @return bool Whether it is asked for; always, outside a scrub and a report.
	 */
	private function isAsked(int $category): bool
	{
		return $this->_asked === null || ($this->_asked & $category) !== 0;
	}

	/**
	 * Tells the {@see TPrivacyCategory} flags the keyword of a text chunk falls under
	 * ({@see TextKeywords}, {@see TextKeywordPrefixes}).
	 * @param string $keyword The keyword.
	 * @return ?int The flags, or null for a keyword of no known purpose.
	 */
	protected static function getTextKeywordFlags(string $keyword): ?int
	{
		$name = strtolower($keyword);
		$colon = strrpos($name, ':');
		foreach ($colon === false ? [$name] : [$name, substr($name, $colon + 1)] as $candidate) {
			if (isset(static::TextKeywords[$candidate])) {
				return static::TextKeywords[$candidate];
			}
			foreach (static::TextKeywordPrefixes as $prefix => $flags) {
				if (str_starts_with($candidate, $prefix)) {
					return $flags;
				}
			}
		}
		return null;
	}

	/**
	 * Extends {@see clearPrivateData()} to the carriers only a PNG has: the free-text
	 * `tEXt`/`zTXt`/`iTXt` chunks.  Every one is text about the picture and goes with
	 * {@see TPrivacyCategory::Description}; one whose keyword says what the text is
	 * ({@see TextKeywords}: an author, a time, a camera, a place, the software, under the
	 * names the PNG specification and other tools give them, whatever their case) goes
	 * with that category too.  The XMP packet's `iTXt` is not removed here; it is redacted
	 * in place by the XMP scrub so its non-identifying properties survive, and the
	 * `Raw profile type` chunks are reached through the IRB/IPTC scrubs the same way.
	 * The `tIME` chunk goes with {@see TPrivacyCategory::Timestamp}.  The name an `iCCP`,
	 * `sPLT` or `pCAL` chunk opens with is replaced ({@see NamedChunks}) and the chunk
	 * kept, and so is the unit of a `pCAL` chunk, which is free text as well.
	 * @param int $types The {@see TPrivacyCategory} flags to remove.
	 * @return int The number of text chunks removed.
	 */
	protected function clearFormatPrivateData(int $types): int
	{
		$removed = 0;
		$named = [];
		$drop = [];
		foreach ($this->_chunks as $place => $chunk) {
			$type = $chunk->getType();
			if ($type === TPNGChunkType::ModificationTime && ($types & TPrivacyCategory::Timestamp)) {
				$drop[] = $place;   // when the picture was last changed
			}
			if (isset(self::NamedChunks[$type]) && ($types & TPrivacyCategory::Description)) {
				// The chunk stays, being the picture's, under a name that says only what it
				// is: numbered after the first, since two palettes may not share one.
				$count = $named[$type] = ($named[$type] ?? 0) + 1;
				$removed += $this->renameChunk($chunk, self::NamedChunks[$type] . ($count > 1 ? " $count" : ''));
			}
			$keyword = self::keywordOf($chunk);
			if ($keyword === null || $keyword === self::XmpKeyword || str_starts_with($keyword, self::RawProfilePrefix)) {
				continue;   // not text, or redacted by its own carrier's scrub and not dropped
			}
			if ($types & ((int) static::getTextKeywordFlags($keyword) | TPrivacyCategory::Description)) {
				$drop[] = $place;
			}
		}
		$this->dropChunks($drop);
		return $removed + count($drop);
	}

	/**
	 * Gives a chunk that opens with a name another, and empties the unit of a `pCAL`
	 * chunk, which follows the name, two numbers, the equation type and the count of
	 * parameters.
	 * @param TImageChunk $chunk One of the {@see NamedChunks}.
	 * @param string $name The name to give it.
	 * @return int 1 when the chunk was changed, 0 when it has no name or held this already.
	 */
	private function renameChunk(TImageChunk $chunk, string $name): int
	{
		$data = $chunk->getData();
		$nul = strpos($data, "\0");
		if ($nul === false) {
			return 0;
		}
		$rest = substr($data, $nul);
		if ($chunk->getType() === TPNGChunkType::PixelCalibration && strlen($rest) > 11) {
			$end = strpos($rest, "\0", 11);
			$rest = substr($rest, 0, 11) . ($end === false ? '' : substr($rest, $end));
		}
		if ($name . $rest === $data) {
			return 0;
		}
		$chunk->setData($name . $rest);
		return 1;
	}

	/**
	 * Finds an XMP packet that does not read as one ({@see TImageFile::findUnreadPacket()}).
	 * What is removed is the chunk it was read from and no other: a second chunk that holds
	 * a packet is a copy, cleaned by category where it reads and removed under its own name
	 * where it does not ({@see classifyChunks()}), so that no chunk is one scrub's to remove
	 * twice, nor a chunk that reads lost for the one before it.
	 * @return array<string, array{0: int, 1: string, 2: \Closure}> The packet, in the form
	 *   {@see findUnreadData()} gives; empty when there is none or it reads.
	 */
	protected function findUnreadPacket(): array
	{
		$found = parent::findUnreadPacket();
		foreach (array_keys($found) as $name) {
			$chunk = $this->_chunks[$this->findPlaces()['XMP']];
			$found[$name][2] = fn () => $this->swapChunk($chunk, null);
		}
		return $found;
	}

	/**
	 * Finds an `iCCP` chunk that does not hold a profile: one that does not inflate --
	 * not a zlib stream, one that inflates past the ceiling, any at all where ext-zlib is
	 * not loaded -- or that inflates to something else.  A profile says how the picture's
	 * colors are to be shown and stays through a scrub; bytes in its place that are none
	 * say nothing of the kind.
	 *
	 * A profile that reads is held to what a profile is
	 * ({@see TImageFile::findUnknownProfileData()}): the tags of no registered purpose and
	 * the bytes no tag holds go, and the rest is written into the chunk it was read from,
	 * under the name it had there and deflated as it was.  The chunk stays the chunk it
	 * is to whatever else a scrub found in it; a profile left with no tag goes whole.
	 * @return array<string, array{0: int, 1: string, 2: \Closure}> The chunk, in the form
	 *   {@see findUnreadData()} gives; empty when there is none, or it reads and holds
	 *   nothing but a profile.
	 */
	protected function findUnreadProfile(): array
	{
		$found = [];
		foreach ($this->findTextProfiles() as $keyword => [$chunk, $parsed]) {
			// Under the place of the profile, as a copy is reported; the chunk is written
			// back in the form it had.
			foreach ($this->findUnknownProfileData($parsed) as $name => [$category, $what]) {
				$found["$keyword: $name"] = [$category, $what, function () use ($keyword, $chunk, $parsed): void {
					$parsed->removeUnknownData();
					$this->writeTextProfile($keyword, $chunk, $parsed);
				}];
			}
		}
		$chunk = $this->getChunk(TPNGChunkType::ICCProfile);
		if ($chunk === null) {
			return $found;
		}
		$parsed = $this->colorFacts($chunk)[3];
		if ($parsed === null) {
			return ['ICC profile not read' => [
				TPrivacyCategory::UnreadCarrier,
				sprintf('%d bytes that do not inflate to a profile', $chunk->getHeldSize()),
				fn () => $this->swapChunk($chunk, null),
			]] + $found;
		}
		foreach ($this->findUnknownProfileData($parsed) as $name => [$category, $what]) {
			$found[$name] = [$category, $what, function () use ($chunk, $parsed): void {
				$parsed->removeUnknownData();
				$this->writeProfileChunk($chunk, $parsed);
			}];
		}
		return $found;
	}

	/**
	 * Finds the color profiles kept in text, as ImageMagick and ExifTool write one: the
	 * first chunk of each of the {@see ColorProfileKeywords} that holds a profile that
	 * reads.  Each is the picture's, as the `iCCP` chunk is, and is held to what a profile
	 * is and cleaned by category like it, wherever it lies: left alone, the maker and the
	 * serial number of the device a profile was made for stayed in a file a scrub had
	 * reported clean.
	 * @return array<string, array{0: TImageChunk, 1: TICCProfile}> By keyword, the chunk and
	 *   the profile as it reads.
	 */
	private function findTextProfiles(): array
	{
		$found = [];
		foreach (array_intersect_key($this->findFirst(), array_flip(self::ColorProfileKeywords)) as $keyword => $place) {
			$chunk = $this->_chunks[$place];
			$parsed = $this->colorFacts($chunk)[3];
			if ($parsed !== null) {
				$found[$keyword] = [$chunk, $parsed];
			}
		}
		return $found;
	}

	/**
	 * Writes a color profile kept in text back into the place of the chunk it was read
	 * from, under its keyword and deflated as it was.  A profile left with no tag
	 * describes no color, and goes with its chunk.
	 * @param string $keyword The keyword of the chunk.
	 * @param TImageChunk $chunk The chunk.
	 * @param TICCProfile $profile The profile.
	 */
	private function writeTextProfile(string $keyword, TImageChunk $chunk, TICCProfile $profile): void
	{
		$new = $profile->getTagSignatures() === [] ? null : $this->rawProfileChunk($keyword, self::ProfileNames[$keyword], $profile->toBinary(), $this->carrierFacts($chunk)[1]);
		$this->swapChunk($chunk, $new);
	}

	/**
	 * Reports what the fields of the header of the color profiles say
	 * ({@see TImageFile::findProfileHeaderFields()}): of the `iCCP` chunk, as `ICC profile`,
	 * and of each profile kept in text ({@see findTextProfiles()}), under its keyword.
	 * @param int $types The {@see TPrivacyCategory} flags to report.
	 * @return array<string, array<string, string>> By the place of each profile that holds
	 *   any, what each field says.
	 */
	protected function findProfileHeaderFields(int $types): array
	{
		$found = parent::findProfileHeaderFields($types);
		foreach ($this->findTextProfiles() as $keyword => [, $parsed]) {
			$fields = $parsed->getPrivateHeaderFields($types);
			if ($fields !== []) {
				$found[$keyword] = $fields;
			}
		}
		return $found;
	}

	/**
	 * Removes from the color profile the tags a scrub of the given categories takes out
	 * ({@see TImageFile::clearProfilePrivateData()}), the profile read the once it is read
	 * for the rest of the scrub, and writes it into the `iCCP` chunk it was read from
	 * ({@see writeProfileChunk()}): {@see setICCProfile()} would rename the chunk and
	 * remove the `sRGB` chunk and the profiles in text beside it.
	 * @param int $types The {@see TPrivacyCategory} flags to remove.
	 * @return int The number of tags and fields removed.
	 */
	protected function clearProfilePrivateData(int $types): int
	{
		$removed = 0;
		foreach ($this->findTextProfiles() as $keyword => [$chunk, $parsed]) {
			$count = $parsed->removePrivateData($types, $this->getClearProfileHeader());
			if ($count > 0) {
				$this->writeTextProfile($keyword, $chunk, $parsed);
				$removed += $count;
			}
		}
		$chunk = $this->getChunk(TPNGChunkType::ICCProfile);
		$parsed = $chunk === null ? null : $this->colorFacts($chunk)[3];
		$count = (int) $parsed?->removePrivateData($types, $this->getClearProfileHeader());
		if ($count > 0) {
			$this->writeProfileChunk($chunk, $parsed);
		}
		return $removed + $count;
	}

	/**
	 * Writes a color profile into an `iCCP` chunk under the name it had there, deflated as
	 * it was.  The chunk stays the chunk it is to whatever else a scrub found in it; a
	 * profile left with no tag describes no color, and goes with its chunk.
	 * @param TImageChunk $chunk The chunk.
	 * @param TICCProfile $profile The profile.
	 */
	private function writeProfileChunk(TImageChunk $chunk, TICCProfile $profile): void
	{
		if ($profile->getTagSignatures() === []) {
			$this->swapChunk($chunk, null);
			return;
		}
		$data = $chunk->getData();
		$chunk->setData(substr($data, 0, (int) strpos($data, "\0") + 2) . $this->deflate($profile->toBinary()));
		$this->forgetFacts();
	}

	/**
	 * Finds what a PNG holds that this class does not read: the bytes after its last
	 * chunk, the chunks {@see classifyChunks()} sorts out as read by nothing, the bytes a
	 * chunk that is read or kept holds beside what it is defined to, the image data that
	 * follows the end of the picture, and the colors of a palette picture that no pixel is
	 * drawn in, which are zeroed where they lie: the palette keeps its length, and every
	 * index its place.
	 * @return array<string, array{0: int, 1: string, 2: \Closure}> By name: the flag, what
	 *   it is and how much, and a function that removes it.
	 */
	protected function findUnreadData(): array
	{
		$sorted = $this->classifyChunks($this->isAsked(TPrivacyCategory::UnreadCarrier) || $this->isAsked(TPrivacyCategory::UnknownBlock));
		// Text a scrub of descriptions is about to remove chunk by chunk, and count so, is
		// not removed first as one kind of unknown block.
		$described = $this->_cleaning && ($this->_asked & TPrivacyCategory::Description);
		$kinds = [];
		foreach ($sorted['unread'] as $place => [$name, $category, $what]) {
			if ($described && $name === self::UnknownText[0]) {
				continue;
			}
			$kinds[$name] ??= [$category, $what, 0, 0, []];
			$kinds[$name][2]++;
			$kinds[$name][3] += $this->_chunks[$place]->getHeldSize();
			$kinds[$name][4][] = $this->_chunks[$place];
		}
		$found = [];
		$trailing = $this->getTrailingLength();
		if ($trailing > 0) {
			$found['data after the end of the image'] = [
				TPrivacyCategory::TrailingData,
				sprintf('%d bytes where no decoder of the picture looks', $trailing),
				fn () => $this->removeTrailingData(),
			];
		}
		foreach ($kinds as $name => [$category, $what, $count, $bytes, $chunks]) {
			// The chunks that were found, and not the ones that would be told apart when the
			// function is called: by then a chunk ahead of one of them may be gone -- the
			// profile that was none, a calibration that was not in form -- the one found
			// "a second" the first of its type, and a scrub of everything would have left
			// it for the next one to find.
			$found[$name] = [$category, self::describeUnread($count, 'chunk', $bytes, $what), fn () => $this->dropChunks($this->placesOf($chunks))];
		}
		if ($sorted['beside'] !== []) {
			$beside = array_values(array_intersect_key($this->_chunks, $sorted['beside']));
			$found['bytes a chunk has no place for'] = [
				TPrivacyCategory::UnknownBlock,
				self::describeUnread(count($sorted['beside']), 'chunk', array_sum($sorted['beside']), 'past the length a chunk is defined to have, after the end of its compressed stream, or in a name, a tag or a line that nothing reads'),
				fn () => $this->tidyChunks($beside),
			];
		}
		[$after, , $unused, $unjudged] = $this->isAsked(TPrivacyCategory::UnknownBlock) ? $this->measureImageData() : [[], null, [], null];
		if ($after !== []) {
			$bytes = 0;
			foreach ($after as $place => $kept) {
				$bytes += $this->_chunks[$place]->getHeldSize() - $kept;
			}
			$found['image data after the end of the picture'] = [
				TPrivacyCategory::UnknownBlock,
				self::describeUnread(count($after), 'chunk', $bytes, 'what follows the end of the compressed stream the picture is, where no decoder looks'),
				fn () => $this->cutImageData(),
			];
		}
		if ($unused !== [] && $unjudged === null) {
			$found['colors no pixel uses'] = [
				TPrivacyCategory::UnknownBlock,
				self::describeUnread(1, 'color table', 3 * count($unused), sprintf('%d entr%s that no pixel of the picture is drawn in, nor the background or a transparent color named', count($unused), count($unused) === 1 ? 'y' : 'ies')),
				fn () => $this->blankColors($unused),
			];
		}
		return $found;
	}

	/**
	 * Sorts the chunks for a scrub: which are read, which are copies of a carrier beside
	 * the one that is read, which are read by nothing, and which hold more than they are
	 * defined to.
	 *
	 * A carrier is read from one chunk ({@see findPlaces()}).  A packet's chunk after
	 * that one, an `eXIf` chunk after the first, a raw profile after the first of its
	 * keyword that decodes -- of the {@see IrbKeyword}, the {@see IptcKeyword} and each of
	 * {@see CarrierProfiles} -- and a chunk of {@see OtherCarrierChunks} after the first
	 * of its type, the {@see IptcKeyword} profile where another chunk holds what is read,
	 * and the first raw profile of each of another tool's keywords that is not the one
	 * read, are copies: read and cleaned by category where they lie, in the form they
	 * have, the first {@see MaxFurtherCopies} of them.  Every other chunk of a carrier's
	 * keyword is an unread carrier, wherever it stands: one that does not decode, one
	 * that does not read as what its keyword says, a copy past those that are read, a raw
	 * profile of a keyword this class does not know, a color profile's text chunk that
	 * holds no color profile, and one more of the color profile's, which is read once.
	 *
	 * A text chunk under a keyword of no known purpose ({@see TextKeywords}), a chunk of
	 * a type this class does not know -- whether the file says a decoder may ignore it or
	 * not -- one more of a chunk a file holds one of, a `pCAL`, `sCAL` or `sPLT` chunk
	 * that is not in the form its type defines, and frame data or a frame control that no
	 * animation reaches are blocks of unknown purpose.
	 * @param bool $resolve Whether the copies are read to tell which of them do not read.
	 *   Without that, each is taken to read unless it is known not to, which is as much as
	 *   a scrub that does not remove unread carriers needs.
	 * @return array{copies: array<int, array{0: string, 1: TImageChunk}>, unread: array<int, array{0: string, 1: int, 2: string}>, beside: array<int, int>}
	 *   By the chunk's place in the file.  `copies`: `Exif`, `XMP`, `IPTC` or `Photoshop`,
	 *   and the chunk.  `unread`: the name of its kind, the {@see TPrivacyCategory::Unread}
	 *   flag, and what it is.  `beside`: how many bytes a chunk that is read or kept holds
	 *   beside what it is defined to.
	 */
	protected function classifyChunks(bool $resolve = true): array
	{
		$carrier = ['metadata chunks not read', TPrivacyCategory::UnreadCarrier, 'a second copy, one that did not parse, or another tool\'s own form of a carrier'];
		$unknown = ['chunks of unknown purpose', TPrivacyCategory::UnknownBlock, 'not a chunk this library knows'];
		$places = $this->findPlaces();
		$first = $places['first'];
		$sorted = ['copies' => [], 'unread' => [], 'beside' => []];
		$left = static::MaxFurtherCopies;
		$seen = [];
		$played = $this->getPlayedFrameCount();
		$form = $this->getPictureForm();
		$controls = 0;
		$reached = false;
		$sawImage = false;
		$framed = false;
		foreach ($this->_chunks as $place => $chunk) {
			$type = $chunk->getType();
			$keyword = self::keywordOf($chunk);
			$kind = null;     // what a copy would be read as
			$slack = 0;
			if ($keyword === self::XmpKeyword) {
				if ($place !== ($first[$keyword] ?? null)) {
					$kind = $place > ($first[$keyword] ?? PHP_INT_MAX) ? 'XMP' : '';
				}
			} elseif (isset(self::ProfileNames[(string) $keyword])) {
				if ($place !== ($first[$keyword] ?? null)) {
					// A chunk after the first of its keyword is a copy of what it holds, read
					// and cleaned where it lies; one ahead of it did not decode.  A color
					// profile is the picture's, and is read once.
					$after = $place > ($first[$keyword] ?? PHP_INT_MAX) && !in_array($keyword, self::ColorProfileKeywords, true);
					$kind = $after && $left > 0 ? $this->copyKind($chunk, $keyword) : '';
					// A copy tried and found to read as no carrier is counted as one read: it
					// was inflated and parsed as much as one that reads, and left uncounted,
					// every profile of a keyword that reads as neither of its carriers was.
					$left -= $after && $kind === '' && $left > 0 ? 1 : 0;
				} elseif ($keyword === self::IrbKeyword) {
					$kind = $this->readsAsRead($chunk, 'Photoshop') ? null : '';
				} elseif ($keyword === self::IptcKeyword) {
					// The file's own where nothing else holds what it does.
					$held = $this->iptcKind($chunk);
					$read = $held === 'Photoshop' ? !isset($first[self::IrbKeyword]) : $held === 'IPTC' && !$this->hasIptcInBlock($first);
					$kind = $read ? null : $held;
				} elseif (in_array($keyword, self::ColorProfileKeywords, true)) {
					[$reads, , $excess] = $this->colorFacts($chunk);
					$kind = $reads ? null : '';
					$slack = $excess;
				} elseif ($place !== $places[$this->profileKind($chunk)]) {
					$kind = $this->profileKind($chunk);
				} elseif ($places['Exif'] === $place && !$this->readsAsRead($chunk, 'Exif')) {
					$kind = '';   // a packet that does not read is the container's to report
				}
			} elseif (str_starts_with((string) ($key = self::carrierKey($chunk)), "\0")) {
				// Another tool's chunk, as a raw profile is: the first of its type that decodes
				// is read where the file has nothing of the standard's, and a copy beside it,
				// and one after that is a copy too.
				if ($place !== ($first[$key] ?? null)) {
					$kind = $place > ($first[$key] ?? PHP_INT_MAX) && $left > 0 ? $this->profileKind($chunk) : '';
				} elseif ($place !== $places[$this->profileKind($chunk)]) {
					$kind = $this->profileKind($chunk);
				} elseif ($places['Exif'] === $place && !$this->readsAsRead($chunk, 'Exif')) {
					$kind = '';
				}
				$keyword = $key;
			} elseif ($keyword !== null) {
				if (str_starts_with($keyword, self::RawProfilePrefix)) {
					$kind = '';
				} elseif (static::getTextKeywordFlags($keyword) === null) {
					$sorted['unread'][$place] = self::UnknownText;
				}
				if ($kind === null) {
					continue;
				}
			} elseif ($type === TPNGChunkType::Exif) {
				if (isset($seen[$type])) {
					$kind = 'Exif';
				} elseif ($places['Exif'] === $place && !$this->readsAsRead($chunk, 'Exif')) {
					$kind = '';
				}
				$seen[$type] = true;
			} elseif (!in_array($type, static::KnownChunks, true)) {
				$sorted['unread'][$place] = $unknown;
				continue;
			} elseif (isset($seen[$type]) && !in_array($type, self::RepeatableChunks, true)) {
				$sorted['unread'][$place] = $type === TPNGChunkType::ICCProfile ? $carrier : ['chunks a file holds one of', TPrivacyCategory::UnknownBlock, 'one more of a chunk a decoder reads once'];
				continue;
			} else {
				$seen[$type] = true;
				$sawImage = $sawImage || $type === TPNGChunkType::ImageData;
				if ($type === TPNGChunkType::FrameControl) {
					$framed = $sawImage;
					$reached = $controls++ < $played;
				}
				if (in_array($type, [TPNGChunkType::FrameControl, TPNGChunkType::FrameData], true) && (!$reached || ($type === TPNGChunkType::FrameData && !$framed))) {
					$sorted['unread'][$place] = ['animation chunks no frame reaches', TPrivacyCategory::UnknownBlock, 'frame data and frame controls that no animation a decoder plays holds'];
					continue;
				}
				$lengths = self::lengthsOf($type, $form);
				$held = $chunk->getHeldSize();
				if (!self::isInForm($chunk) || $lengths === null || $held < $lengths[0] || ($held > $lengths[1] && !self::trimsPast($type, $form)) || !self::fitsPicture($chunk, $form)) {
					$sorted['unread'][$place] = ['chunks not in the form of their type', TPrivacyCategory::UnknownBlock, 'a chunk of a length its type does not have in this picture, one this picture has no use for, a background of no color the palette has, or a calibration, a scale or a suggested palette that is not as the format defines it'];
					continue;
				}
				if ($type === TPNGChunkType::ICCProfile) {
					[$reads, $tail, $excess] = $this->colorFacts($chunk);
					$slack = $reads ? $tail + $excess : 0;   // one that does not read is reported whole
				} else {
					$slack = max(0, $chunk->getHeldSize() - $lengths[1]);
				}
			}

			// A copy is read, the first of them; one that does not read, and every one past
			// those, is a carrier nothing reads.
			if ($kind !== null && $kind !== '' && $left-- > 0 && ($resolve ? $this->readsAs($chunk, $kind) : $this->_facts[$this->touch($chunk)]['reads'][$kind] ?? true)) {
				$sorted['copies'][$place] = [$kind, $chunk];
				if (!$resolve) {
					continue;   // not read, and so not looked into
				}
				$kind = null;
			}
			if ($kind !== null) {
				$sorted['unread'][$place] = $carrier;
				continue;
			}
			if ($keyword !== null) {
				$slack += $this->carrierFacts($chunk)[2];
			}
			if ($slack > 0) {
				$sorted['beside'][$place] = $slack;
			}
		}
		return $sorted;
	}

	/**
	 * Tells whether the chunk an accessor reads does read as its carrier, asking the
	 * accessor only where that is not known.
	 * @param TImageChunk $chunk The chunk.
	 * @param string $kind `Exif` or `Photoshop`.
	 * @return bool Whether it reads.
	 */
	private function readsAsRead(TImageChunk $chunk, string $kind): bool
	{
		$id = $this->touch($chunk);
		if (!isset($this->_facts[$id]['reads'][$kind])) {
			$kind === 'Exif' ? $this->getEXIF() : $this->getPhotoshopIRB();
		}
		return $this->_facts[$id]['reads'][$kind];
	}

	/**
	 * Tells whether the Photoshop resource block of the {@see IrbKeyword} chunk holds an
	 * IPTC record set, reading the block only where that is not known.
	 * @param array<string, int> $first The place of the chunk read for each keyword.
	 * @return bool Whether it does; false where the file has no such chunk.
	 */
	private function hasIptcInBlock(array $first): bool
	{
		if (!isset($first[self::IrbKeyword])) {
			return false;
		}
		$id = $this->touch($this->_chunks[$first[self::IrbKeyword]]);
		return $this->_facts[$id]['holds'] ??= $this->getPhotoshopIRB()?->getIPTC() !== null;
	}

	/**
	 * Tells whether a `pCAL`, `sCAL` or `sPLT` chunk is in the form its type defines; any
	 * other chunk is.  A calibration is a name, two numbers, an equation type, a count,
	 * a unit, and that many parameters written as ASCII numbers, each after a NUL (one
	 * more NUL at the end, which some writers leave, says nothing); a scale is a unit and
	 * two ASCII numbers; a suggested palette is a name, a sample depth of 8 or 16, and
	 * entries of six or ten bytes, whose last two are how often the color is used and
	 * which stand in decreasing order of it, equal ones side by side.  What their numbers
	 * are is the picture's to say -- the colors of a suggested palette may be any, used by
	 * the picture or not -- but text where a number is defined is not a number.
	 * @param TImageChunk $chunk The chunk.
	 * @return bool Whether it is in form.
	 */
	private static function isInForm(TImageChunk $chunk): bool
	{
		$type = $chunk->getType();
		if (!in_array($type, [TPNGChunkType::PixelCalibration, TPNGChunkType::PhysicalScale, TPNGChunkType::SuggestedPalette], true)) {
			return true;
		}
		$data = $chunk->getData();
		if ($type === TPNGChunkType::PhysicalScale) {
			return preg_match('/^[\x01\x02]' . self::NumberPattern . '\x00' . self::NumberPattern . '$/D', $data) === 1;
		}
		$nul = strpos($data, "\0");
		if ($nul === false) {
			return false;
		}
		if ($type === TPNGChunkType::SuggestedPalette) {
			$entry = [8 => 6, 16 => 10][ord($data[$nul + 1] ?? "\0")] ?? 0;
			if ($entry === 0 || (strlen($data) - $nul - 2) % $entry !== 0) {
				return false;
			}
			$most = "\xFF\xFF";
			for ($at = $nul + $entry, $length = strlen($data); $at < $length; $at += $entry) {
				$often = substr($data, $at, 2);
				if (strcmp($often, $most) > 0) {
					return false;
				}
				$most = $often;
			}
			return true;
		}
		// Past the name: two four-byte numbers, the equation type, the count of parameters.
		$count = ord($data[$nul + 10] ?? "\0");
		return strlen($data) >= $nul + 11 && ord($data[$nul + 9]) <= 3
			&& preg_match(sprintf('/^[^\x00]*+(?:\x00%s){%d}\x00?$/D', self::NumberPattern, $count), substr($data, $nul + 11)) === 1;
	}

	/**
	 * Writes each chunk that holds more than it is defined to ({@see classifyChunks()})
	 * in the form its definition gives it: a chunk of a set length cut to that length, a
	 * packet's chunk with no language tag and no translated keyword, a raw profile with
	 * the name and the length of what it holds and nothing among its hexadecimal, and a
	 * compressed chunk ending where its stream does.  Each keeps what it is read as, and
	 * a compressed one stays compressed.
	 * @param TImageChunk[] $chunks The chunks that were found to hold more: the ones of
	 *   them the file still holds are written, wherever they now stand.
	 */
	private function tidyChunks(array $chunks): void
	{
		$form = $this->getPictureForm();   // once: it goes through the chunks
		foreach ($this->placesOf($chunks) as $place) {
			$chunk = $this->_chunks[$place];
			$type = $chunk->getType();
			$keyword = self::keywordOf($chunk);
			$data = $chunk->getData();
			if ($keyword === self::XmpKeyword) {
				$this->_chunks[$place] = $this->packetChunk((string) $this->carrierValue($chunk, false), $this->carrierFacts($chunk)[1]);
			} elseif (str_starts_with((string) self::carrierKey($chunk), "\0")) {
				$this->_chunks[$place] = $this->otherFormChunk($chunk, (string) $this->carrierValue($chunk, false));
			} elseif ($keyword !== null) {
				$bytes = (string) $this->carrierValue($chunk, false);
				$excess = in_array($keyword, self::ColorProfileKeywords, true) ? $this->colorFacts($chunk)[2] : 0;
				$this->_chunks[$place] = $this->rawProfileChunk($keyword, self::ProfileNames[$keyword], substr($bytes, 0, strlen($bytes) - $excess), $this->carrierFacts($chunk)[1]);
			} elseif ($type === TPNGChunkType::ICCProfile) {
				$profile = (string) $this->inflateProfile($chunk);
				$chunk->setData(substr($data, 0, (int) strpos($data, "\0") + 2) . $this->deflate(substr($profile, 0, strlen($profile) - $this->colorFacts($chunk)[2])));
			} else {
				$chunk->setData(substr($data, 0, (int) self::lengthsOf($type, $form)[1]));
			}
		}
		$this->forgetFacts();
	}

	/**
	 * Reads what the lengths of the chunks that go by the picture depend on: the color type
	 * and the bit depth its header states, and how many colors its palette holds as it is
	 * written -- none where it is one no decoder reads (in a gray picture, of no whole
	 * colors, or in a truecolor picture of more than 256), and in a palette picture no
	 * more than the bit depth gives indexes to, the rest being cut ({@see trimsPast()}).  What goes by the palette
	 * is held to that, so that a scrub that cuts the palette finds the same as the next.
	 * A header longer than its type is read by its first thirteen bytes, which are what a
	 * scrub keeps of it.
	 * @return ?array{0: int, 1: int, 2: ?int} The color type, the bit depth and the colors
	 *   of the palette (null where there is none), or null where the file has no header as
	 *   long as its type, which nothing is then held to.
	 */
	private function getPictureForm(): ?array
	{
		$header = $this->getChunk(TPNGChunkType::Header)?->getData();
		if ($header === null || strlen($header) < self::ChunkLengths[TPNGChunkType::Header]) {
			return null;
		}
		$color = ord($header[9]);
		$depth = ord($header[8]);
		$palette = $this->getChunk(TPNGChunkType::Palette)?->getHeldSize();
		if ($palette === null || $color === 0 || $color === 4 || $palette < 3 || ($color !== 3 && $palette > self::ChunkLengths[TPNGChunkType::Palette]) || $palette % 3 !== 0) {
			return [$color, $depth, null];   // no palette, or one no decoder reads
		}
		return [$color, $depth, $color === 3 ? min(intdiv($palette, 3), 1 << min($depth, 8)) : intdiv($palette, 3)];
	}

	/**
	 * Tells whether the bytes a chunk holds past the most its type has in this picture
	 * are ones a decoder passes over, so that cutting them leaves the picture as it is
	 * shown.  They are for the entries of a palette past those the bit depth gives indexes
	 * to, which a decoder drops, and for the end of the file, which ends it whatever it
	 * holds; and they are left as they were cut for the header and a frame control, and in
	 * a file with no header of its length, which no decoder shows.  Any other chunk longer
	 * than its type is in this picture is passed over whole by a decoder: cut to its
	 * length, a transparency, a background or a gamma no decoder had read would apply.
	 * @param string $type The chunk type.
	 * @param ?array{0: int, 1: int, 2: ?int} $form What {@see getPictureForm()} reads.
	 * @return bool Whether what follows is cut rather than the chunk removed.
	 */
	private static function trimsPast(string $type, ?array $form): bool
	{
		return $form === null || in_array($type, [TPNGChunkType::Header, TPNGChunkType::End, TPNGChunkType::FrameControl], true) || ($type === TPNGChunkType::Palette && $form[0] === 3);
	}

	/**
	 * Tells whether what a chunk holds is what a decoder takes from it in this picture,
	 * beyond its length: a palette of whole colors, and in a palette picture a background
	 * that is one of the palette's colors.
	 * @param TImageChunk $chunk The chunk.
	 * @param ?array{0: int, 1: int, 2: ?int} $form What {@see getPictureForm()} reads.
	 * @return bool Whether it is.
	 */
	private static function fitsPicture(TImageChunk $chunk, ?array $form): bool
	{
		$type = $chunk->getType();
		if ($type === TPNGChunkType::Palette) {
			return $chunk->getHeldSize() % 3 === 0;
		}
		return $type !== TPNGChunkType::BackgroundColor || $form === null || $form[0] !== 3 || ord($chunk->getData()) < (int) $form[2];
	}

	/**
	 * Tells the fewest and the most bytes a chunk of a type kept as the picture's has in
	 * this picture.  A chunk of one length has it, and the palette and what goes by it
	 * have the lengths the header gives them: the background a palette index, a gray level
	 * or a color, the significant bits one for each channel, the transparency one gray
	 * level, one color or no more alphas than the palette has colors, the histogram one
	 * count for each color, the palette no more colors than the depth gives indexes, and a
	 * gray picture neither a palette nor -- with an alpha channel -- a transparency.  A
	 * chunk shorter than its type is read by no decoder; held to the longest form of its
	 * type alone, the transparency of a gray picture kept 254 bytes no decoder reads.
	 * @param string $type The chunk type.
	 * @param ?array{0: int, 1: int, 2: ?int} $form What {@see getPictureForm()} reads, or
	 *   null for a file with no header to hold a chunk to.
	 * @return ?array{0: int, 1: int} The fewest and the most bytes, or null where the
	 *   picture has no use for a chunk of the type.
	 */
	private static function lengthsOf(string $type, ?array $form): ?array
	{
		$most = self::ChunkLengths[$type] ?? PHP_INT_MAX;
		$byPicture = in_array($type, [TPNGChunkType::Palette, TPNGChunkType::Transparency, TPNGChunkType::Histogram, TPNGChunkType::BackgroundColor, TPNGChunkType::SignificantBits], true);
		if (!$byPicture && $most !== PHP_INT_MAX && !in_array($type, [TPNGChunkType::Header, TPNGChunkType::FrameControl], true)) {
			return [$most, $most];   // every one of these is of one length
		}
		if ($form === null || !$byPicture) {
			return [0, $most];   // a header or a frame control that is short is read as it is
		}
		[$color, $depth, $colors] = $form;
		$indexed = $color === 3;
		$alpha = $color === 4 || $color === 6;
		$gray = $color === 0 || $color === 4;
		$entries = $indexed ? min($colors ?? 0, 1 << min($depth, 8)) : 0;
		$length = match ($type) {
			TPNGChunkType::Palette => $gray ? null : [3, $indexed ? 3 << min($depth, 8) : $most],
			TPNGChunkType::Transparency => $alpha || ($indexed && $entries === 0) ? null : ($indexed ? [1, $entries] : ($gray ? 2 : 6)),
			TPNGChunkType::Histogram => $colors === null ? null : 2 * $colors,
			TPNGChunkType::BackgroundColor => $indexed ? 1 : ($gray ? 2 : 6),
			default => [0 => 1, 2 => 3, 3 => 3, 4 => 2, 6 => 4][$color] ?? null,   // the significant bits
		};
		return is_int($length) ? [$length, $length] : $length;
	}

	/**
	 * Puts a chunk in the place of another, or removes that one.  The chunk is found by
	 * what it is and not by where it stood when it was listed, since a chunk removed
	 * before it moves it.
	 * @param TImageChunk $old The chunk to replace.
	 * @param ?TImageChunk $new The chunk to put there, or null to remove the old one.
	 */
	private function swapChunk(TImageChunk $old, ?TImageChunk $new): void
	{
		$chunks = [];
		foreach ($this->_chunks as $chunk) {
			if ($chunk !== $old) {
				$chunks[] = $chunk;
			} elseif ($new !== null) {
				$chunks[] = $new;
			}
		}
		$this->_chunks = $chunks;
		foreach ($this->_pinned ?? [] as $kind => $pinned) {
			if ($pinned === $old) {
				$this->_pinned[$kind] = $new;
			}
		}
		$this->forgetFacts();
	}

	/**
	 * Returns the function that writes a copy of a carrier back in the place and the form
	 * it had: an `eXIf` chunk, a packet's chunk, a raw profile, or a chunk of another
	 * tool's ({@see OtherCarrierChunks}), compressed where it was.  A copy with nothing
	 * left in it is removed: written back empty, it read as a
	 * carrier that does not parse, and a second scrub removed what the first had left.
	 * @param TImageChunk $chunk The chunk the copy lies in.
	 * @return \Closure The function, which takes the bytes of the carrier.
	 */
	private function copyWriter(TImageChunk $chunk): \Closure
	{
		return function (string $bytes) use ($chunk): void {
			$keyword = self::keywordOf($chunk);
			if ($bytes === '') {
				$new = null;
			} elseif (str_starts_with((string) self::carrierKey($chunk), "\0")) {
				$new = $this->otherFormChunk($chunk, $bytes);
			} elseif ($keyword === null) {
				$new = $this->exifChunk($bytes);
			} else {
				[, $compressed, , $identifier] = $this->carrierFacts($chunk);
				$new = $keyword === self::XmpKeyword ? $this->packetChunk($bytes, $compressed) : $this->rawProfileChunk($keyword, self::ProfileNames[$keyword], $identifier . $bytes, $compressed);
			}
			$this->swapChunk($chunk, $new);
		};
	}

	/**
	 * Lists the copies of a carrier beside the one that is read ({@see classifyChunks()}),
	 * at most {@see MaxFurtherCopies} of them, each with a function that decodes its
	 * bytes when they are asked for: listing them reads none.
	 * @return array<int, array{0: string, 1: \Closure|string, 2: \Closure}> The copies by the place
	 *   of each chunk, as {@see TImageFile::findFurtherCopies()} gives them.
	 */
	protected function findFurtherCopies(): array
	{
		$copies = [];
		foreach ($this->classifyChunks(false)['copies'] as $place => [$kind, $chunk]) {
			$copies[$place] = [$kind, fn (): string => (string) $this->carrierBytes($chunk, false), $this->copyWriter($chunk)];
		}
		return $copies;
	}

	/**
	 * Reads the {@see findFurtherCopies() further copies} that read as what they are, one
	 * at a time, noting of each whether it read: {@see classifyChunks()} then knows which
	 * are unread carriers without reading any of them a second time.
	 * @return \Generator<int, array{0: string, 1: \Prado\IO\Image\Meta\TEXIF|\Prado\IO\Image\Meta\TXMP|TIPTC|TPhotoshopIRB, 2: \Closure}>
	 *   For each, by its place in the file: its name in a report, the carrier, and the
	 *   function that writes its bytes back.
	 */
	protected function findFurtherCarriers(): \Generator
	{
		if ($this->_cleaning && $this->_pinned === null) {
			$this->pinCarriers();   // the copies are written back first, and move nothing they are told from
		}
		foreach ($this->classifyChunks(false)['copies'] as $place => [$kind, $chunk]) {
			$carrier = $this->readCopy($chunk, $kind);
			if ($carrier !== null) {
				yield $place => ['other ' . $kind, $carrier, $this->copyWriter($chunk)];
			}
		}
	}

	/**
	 * Lists the entries of the palette of a palette picture that nothing but a pixel would
	 * account for.  A palette is the colors a picture may use, and one that no pixel is
	 * drawn in is shown by no decoder: it can hold any three bytes at all.  An entry is not
	 * listed where it holds nothing -- a color of zeros, with an alpha that is none or
	 * whole and no count in the histogram -- nor where the background names it, nor where
	 * it is the picture's transparent color, the first the transparency makes clear: a
	 * writer keeps one, as a GIF has one, and taking every clear entry for one would have
	 * a transparency of zeros account for a whole palette.  The three chunks count only in
	 * the form a scrub keeps them in ({@see lengthsOf()}).  A truecolor picture has no
	 * indexes, and its palette is a suggestion, which may hold any color.
	 * @return array<int, true> The entries, by index.
	 */
	private function findQuestionedColors(): array
	{
		$form = $this->getPictureForm();
		if ($form === null || $form[0] !== 3 || $form[2] === null) {
			return [];
		}
		$palette = (string) $this->getChunk(TPNGChunkType::Palette)?->getData();
		$alphas = $this->readByPicture(TPNGChunkType::Transparency, $form);
		$counts = $this->readByPicture(TPNGChunkType::Histogram, $form);
		$questioned = [];
		for ($index = 0; $index < $form[2]; $index++) {
			$alpha = ord($alphas[$index] ?? "\xFF");
			if (substr_compare($palette, "\0\0\0", 3 * $index, 3) !== 0 || ($alpha !== 0 && $alpha !== 0xFF) || trim(substr($counts, 2 * $index, 2), "\0") !== '') {
				$questioned[$index] = true;
			}
		}
		$background = $this->readByPicture(TPNGChunkType::BackgroundColor, $form);
		if ($background !== '') {
			unset($questioned[ord($background)]);
		}
		$clear = strpos($alphas, "\0");
		if ($clear !== false) {
			unset($questioned[$clear]);
		}
		return $questioned;
	}

	/**
	 * Reads a chunk that goes by the picture, where it is in the form this picture gives it.
	 * @param string $type The chunk type.
	 * @param array{0: int, 1: int, 2: ?int} $form What {@see getPictureForm()} reads.
	 * @return string Its data, or '' where there is none a decoder takes.
	 */
	private function readByPicture(string $type, array $form): string
	{
		$chunk = $this->getChunk($type);
		$lengths = self::lengthsOf($type, $form);
		$held = $chunk?->getHeldSize() ?? 0;
		return $chunk !== null && $lengths !== null && $held >= $lengths[0] && $held <= $lengths[1] && self::fitsPicture($chunk, $form) ? $chunk->getData() : '';
	}

	/**
	 * Makes the entries of the palette that no pixel is drawn in zero, with what goes by
	 * them: an alpha that is neither none nor whole is made whole, and a count in the
	 * histogram none.  Every chunk keeps its length.
	 * @param array<int, int> $indexes The entries ({@see findQuestionedColors()}).
	 */
	private function blankColors(array $indexes): void
	{
		$form = (array) $this->getPictureForm();
		foreach ([TPNGChunkType::Palette => "\0\0\0", TPNGChunkType::Transparency => "\xFF", TPNGChunkType::Histogram => "\0\0"] as $type => $blank) {
			$data = $this->readByPicture($type, $form);
			$size = strlen($blank);
			$was = $data;
			foreach ($indexes as $index) {
				if ($size * ($index + 1) <= strlen($data) && ($size > 1 || $data[$index] !== "\0")) {
					$data = substr_replace($data, $blank, $size * $index, $size);
				}
			}
			if ($data !== $was) {
				$this->getChunk($type)->setData($data);
			}
		}
	}

	/**
	 * Measures the image data to its end.  The `IDAT` chunks are one zlib stream, and so
	 * is the frame data of each frame of an animation; a decoder reads a stream to its end
	 * and no further, so what follows in the same chunks is read by nobody.  Each stream
	 * is inflated a step at a time with nothing kept -- chunks a lazy read left in its
	 * source are read from there a piece at a time -- to at most
	 * {@see MaxMeasuredImageData} bytes of picture in all.  A stream cut short has no end
	 * to follow, and what it holds past the rows of the picture is not known to be
	 * anybody's: it is reported as not measured, and kept.  Said of nothing, a stream
	 * that never ended hid what followed its last byte.  The frame data of a frame no
	 * decoder plays is not measured: it is no frame's ({@see getPlayedFrameCount()}).
	 *
	 * The chunks are gone through once for all of the streams, and what every stream is
	 * measured by -- whether the file is one of Apple's optimized pictures -- is found in
	 * that one pass: looked up again for each stream, it was a search of every chunk for
	 * every frame of an animation, and a file of 896 KB held a scrub for a quarter of a
	 * minute.
	 *
	 * On the way the pixels of a palette picture, and of each frame played, are gone
	 * through for the colors {@see findQuestionedColors()} asks about, where there are any.
	 * @return array{0: array<int, int>, 1: ?string, 2: array<int, int>, 3: ?string} By the place of each image-data chunk
	 *   that holds bytes after the end of its stream, how many of its bytes are the
	 *   stream's -- none for a chunk that follows the end; why the data could not be
	 *   measured, or null where it was, or where ext-zlib is not loaded; the entries of the
	 *   palette no pixel was met of; and why those are not known to be unused, or null
	 *   where they are.
	 */
	private function measureImageData(): array
	{
		// The image data, then each frame an animation reaches, as the chunks they are
		// read from and the bytes of each that are not the stream's: a sequence number.
		$streams = [[]];
		$header = str_pad((string) $this->getChunk(TPNGChunkType::Header)?->getData(), 13, "\0");
		$questioned = $this->findQuestionedColors();
		$sizes = [substr($header, 0, 8)];   // of the pictures, as their two four-byte sides
		$key = [static::MaxMeasuredImageData, $this->getMaxPaletteWork(), static::getMaxInflatedSize(), $header, $questioned];
		$played = $this->getPlayedFrameCount();
		$controls = 0;
		$open = false;   // whether the frame data that follows is a frame's that is measured
		$frame = 0;
		// Apple's optimized pictures hold a stream with no zlib header about it.
		$encoding = ZLIB_ENCODING_DEFLATE;
		foreach ($this->_chunks as $place => $chunk) {
			$type = $chunk->getType();
			if ($type === TPNGChunkType::ImageData) {
				$streams[0][] = [$place, 0];
			} elseif ($type === TPNGChunkType::FrameControl) {
				// A frame past those the animation plays is no frame a decoder reads: it is
				// a block of no known purpose, and goes whole.
				$open = $controls++ < $played && $streams[0] !== [];
				if ($open) {
					$streams[++$frame] = [];
					$sizes[$frame] = str_pad(substr($chunk->getData(), 4, 8), 8, "\0");
				}
			} elseif ($type === TPNGChunkType::FrameData && $open) {
				$streams[$frame][] = [$place, 4];
			} elseif ($type === TPNGChunkType::AppleOptimized) {
				$encoding = ZLIB_ENCODING_RAW;
			} else {
				continue;
			}
			$key[] = [$place, $type, $chunk->getDeferredRange() ?? $chunk->getData()];
		}
		if (!$this->hasZlib()) {
			return [[], null, [], null];
		}
		if (($this->_measured[0] ?? null) === $key) {
			return $this->_measured[1];
		}
		$after = [];
		$unmeasured = null;
		$left = static::MaxMeasuredImageData;
		$scan = $questioned === [] ? null : new (static::PaletteScanClass)(ord($header[8]), $header[12] !== "\0", $questioned, $this->getMaxPaletteWork(), static::getMaxInflatedSize());
		foreach ($streams as $frame => $stream) {
			$scan?->begin(...array_values(unpack('N2', $sizes[$frame])));
			$end = $stream === [] ? null : $this->findStreamEnd($stream, $left, $encoding, $scan);
			if ($end === null && $stream !== []) {
				// What follows the last byte the stream was read to may be the picture's or
				// anybody's: the stream does not say where it ends, so nothing does.
				$end = 'the image data ends before the compressed stream it holds does, so where the picture ends in it is not known';
			}
			$scan?->end();
			if (is_string($end)) {
				$unmeasured = $end;
				break;
			}
			foreach ($end === null ? [] : array_slice($stream, $end[0]) as $index => [$place, $skip]) {
				$kept = $index === 0 ? $end[1] : 0;
				if ($this->_chunks[$place]->getHeldSize() > max($kept, $skip)) {
					$after[$place] = $kept;
				}
			}
		}
		$unseen = $scan?->getUnseen() ?? [];
		$unjudged = $unseen === [] ? null : $scan->getReason() ?? ($unmeasured === null ? null : 'the image data is not measured');
		$this->_measured = [$key, [$after, $unmeasured, $unseen, $unjudged]];
		return $this->_measured[1];
	}

	/**
	 * Inflates one stream of image data, keeping nothing, to find where it ends.
	 * @param array<int, array{0: int, 1: int}> $stream The place of each chunk the stream
	 *   is read from, and the bytes each opens with that are not the stream's.
	 * @param int $left The bytes of picture that may still be inflated; counted down.
	 * @param int $encoding How the streams of the file are wrapped, which
	 *   {@see measureImageData()} finds once for all of them: `ZLIB_ENCODING_DEFLATE`, or
	 *   `ZLIB_ENCODING_RAW` for one of Apple's optimized pictures.
	 * @param ?TPNGPaletteScan $scan What goes through the pixels, or null where nothing does.
	 * @return null|array{0: int, 1: int}|string Which of the chunks the stream ends in
	 *   and after how many of its bytes; null for a stream that does not end in them; or
	 *   why it could not be measured.
	 */
	private function findStreamEnd(array $stream, int &$left, int $encoding, ?TPNGPaletteScan $scan): null|array|string
	{
		$context = inflate_init($encoding);
		foreach ($stream as $index => [$place, $skip]) {
			$chunk = $this->_chunks[$place];
			$range = $chunk->getDeferredRange();
			$size = $chunk->getHeldSize();
			for ($at = $skip; $at < $size; $at += self::ReadSize) {
				$piece = $range === null ? substr($chunk->getData(), $at, self::ReadSize) : $range->slice(8 + $at, min(self::ReadSize, $size - $at))->read();
				for ($in = 0, $length = strlen($piece); $in < $length; $in += static::InflateStep) {
					$read = inflate_get_read_len($context);
					$inflated = @inflate_add($context, substr($piece, $in, static::InflateStep), ZLIB_SYNC_FLUSH);
					if ($inflated === false) {
						return 'the image data is not a compressed stream that inflates, so where the picture ends in it is not known';
					}
					$scan?->add($inflated);
					if (inflate_get_status($context) === ZLIB_STREAM_END) {
						return [$index, $at + $in + inflate_get_read_len($context) - $read];
					}
					$left -= strlen($inflated);
					if ($left < 0) {
						return sprintf('the image data inflates to more than the %d bytes of picture that are measured, so what may follow the end of the picture in it was not looked for', static::MaxMeasuredImageData);
					}
				}
			}
		}
		return null;
	}

	/**
	 * Removes the image data that follows the end of the picture
	 * ({@see measureImageData()}): the chunk a stream ends in is cut to where it ends,
	 * and the chunks after it that hold more of the same are removed.  A chunk a lazy
	 * read left in its source is cut there, and not read.
	 */
	private function cutImageData(): void
	{
		$drop = [];
		foreach ($this->measureImageData()[0] as $place => $kept) {
			$chunk = $this->_chunks[$place];
			$range = $chunk->getDeferredRange();
			if ($kept === 0) {
				$drop[] = $place;
			} elseif ($range === null) {
				$chunk->setData(substr($chunk->getData(), 0, $kept));
			} else {
				$this->_chunks[$place] = static::ChunkClass::deferred($chunk->getType(), $kept, $chunk->getOffset(), $range->slice(0, 8 + $kept));
			}
		}
		$this->dropChunks($drop);
	}

	/**
	 * Decodes the PNG image data into a graphics-library image.  The file is composed for
	 * it as it would be written: the bytes it was read from show the picture before any
	 * edit since, of a palette set through {@see setChunk()} or of a chunk changed in
	 * place.  A file that was opened lazily is composed the same way, which reads the
	 * image data it left in its source: where that is more than may be read whole the
	 * picture cannot be had this way, and that is said rather than answered as a picture
	 * that does not decode.
	 * @param ?string $mode The {@see TImageGraphicsMode} to decode in; null for the default.
	 * @throws TIOException When the file was opened lazily and its image data
	 *   is longer than may be read whole.
	 * @return false|\GdImage|\Imagick The image, or false when undecodable.
	 */
	public function getImage(?string $mode = null): false|\GdImage|\Imagick
	{
		return static::GraphicsClass::decode($this->toBinary(), $mode);
	}

	/**
	 * Re-encodes the PNG from a graphics-library image, carrying the metadata and
	 * colour-space chunks ({@see CarriedChunks}) onto the new image data so an edit does
	 * not strip them.  The palette and the other pixel-dependent chunks belong to the old
	 * raster and are not carried.  Every carried chunk is kept, in the order the file had
	 * them, each where {@see ChunkOrder} puts its type; what the encoder wrote of a
	 * carried type, or under a carried keyword, gives way to it.  An Exif block or a
	 * packet the getters read from a chunk of a draft before the standard
	 * ({@see OtherCarrierChunks}) is carried as the standard's chunk.
	 * @param \GdImage|\Imagick $image The source image.
	 * @throws TIOException When the image's graphics library cannot write PNG.
	 */
	public function setImage(\GdImage|\Imagick $image): void
	{
		$bytes = static::GraphicsClass::encode($image, IImageGraphicsLibrary::FormatPng);
		if ($bytes === false) {
			throw new TIOException('png_encode_unavailable', static::GraphicsClass::getModeOf($image));
		}
		$key = static fn (TImageChunk $chunk): string => in_array($chunk->getType(), self::TextChunks, true) ? "\0" . self::keywordOf($chunk) : $chunk->getType();
		$carried = [];
		$replaced = [];   // the types and the keywords the carried chunks take the place of
		$drafts = $this->draftCarriers();
		foreach ($this->_chunks as $place => $chunk) {
			$chunk = $drafts[$place] ?? ($chunk->getType() === TPNGChunkType::Exif ? $this->exifChunk($chunk->getData()) : $chunk);
			if ($chunk !== null && in_array($chunk->getType(), self::CarriedChunks, true)) {
				$carried[] = $chunk;
				$replaced[$key($chunk)] = true;
			}
		}
		$this->load($bytes);

		// Sorted into the new chunks in one pass: placed one at a time, each chunk was looked
		// a place for among all those placed before it.
		$fresh = [];
		foreach ($this->_chunks as $chunk) {
			if (!isset($replaced[$key($chunk)])) {
				$fresh[] = $chunk;
			}
		}
		$before = [];   // by the place of a new chunk, the carried chunks that go before it
		$places = [];
		foreach ($carried as $chunk) {
			$type = $chunk->getType();
			if (!isset($places[$type])) {
				$places[$type] = count($fresh);
				foreach ($fresh as $place => $existing) {
					if ((self::rankOf($existing->getType()) ?? -1) >= self::rankOf($type)) {
						$places[$type] = $place;
						break;
					}
				}
			}
			$before[$places[$type]][] = $chunk;
		}
		$chunks = [];
		foreach ($fresh as $place => $chunk) {
			array_push($chunks, ...($before[$place] ?? []), ...[$chunk]);
		}
		$this->_chunks = array_merge($chunks, $before[count($fresh)] ?? []);
		$this->forgetFacts();
		$this->_held = strlen($this->compose());
	}

	/**
	 * Builds the `eXIf` chunk of an Exif block, without the signature of a JPEG segment
	 * a writer may have put before it: the chunk holds the TIFF structure alone, and every
	 * write of the carrier -- set, cleaned where it lies, or carried into a new picture --
	 * writes it so.  Carried as it was read, ExifTool called the block improper.  Where
	 * nothing is left -- a chunk that held no more than the signature, or nothing -- there
	 * is no block to write, and no chunk is: written empty, it was a chunk no report named.
	 * @param string $bytes The Exif block, with or without the signature.
	 * @return ?TImageChunk The chunk, or null where there is no block.
	 */
	private function exifChunk(string $bytes): ?TImageChunk
	{
		if (str_starts_with($bytes, static::ExifClass::ExifSignature)) {
			$bytes = substr($bytes, strlen(static::ExifClass::ExifSignature));
		}
		return $bytes === '' ? null : new (static::ChunkClass)(TPNGChunkType::Exif, strlen($bytes), 0, $bytes);
	}

	/**
	 * Finds the carriers {@see getEXIF()} and {@see getXmpText()} read from a chunk of a
	 * draft before the standard ({@see OtherCarrierChunks}), and builds the standard's
	 * chunk of each: a chunk of a type the specification does not order has no place
	 * among the chunks of a new picture, and left out, the Exif block and the packet the
	 * getters gave were gone after the picture was set.
	 * @throws TIOException When a packet is to be deflated and ext-zlib is not loaded.
	 * @return array<int, TImageChunk> By the place of the chunk each is read from, the
	 *   chunk that carries it in the standard's form.
	 */
	private function draftCarriers(): array
	{
		$places = $this->findPlaces();
		$drafts = [];
		foreach (['Exif', 'XMP'] as $kind) {
			$place = $places[$kind];
			$chunk = $place === null ? null : $this->_chunks[$place];
			$bytes = $chunk === null || !str_starts_with((string) self::carrierKey($chunk), "\0") ? null : $this->carrierBytes($chunk);
			if ($bytes !== null) {
				$drafts[$place] = $kind === 'XMP' ? $this->packetChunk($bytes, false) : $this->exifChunk($bytes);
			}
		}
		return $drafts;
	}

	/**
	 * Creates a PNG from a graphics-library image.
	 * @param \GdImage|\Imagick $image The source image.
	 * @throws TIOException When the image's graphics library cannot write PNG.
	 * @return static The new PNG.
	 */
	public static function fromImage(\GdImage|\Imagick $image): static
	{
		$bytes = static::GraphicsClass::encode($image, IImageGraphicsLibrary::FormatPng);
		if ($bytes === false) {
			throw new TIOException('png_encode_unavailable', static::GraphicsClass::getModeOf($image));
		}
		return static::fromString($bytes);
	}

	//
	// ─── Animated PNG (APNG) ─────────────────────────────────────────────────
	//

	/**
	 * Indicates whether the image is an animated PNG (it carries an `acTL` chunk).
	 * @return bool Whether the image is animated.
	 */
	public function getIsAnimated(): bool
	{
		return $this->getChunk(TPNGChunkType::AnimationControl) !== null;
	}

	/**
	 * Tells how many frames a decoder plays: the count the `acTL` chunk states, where it
	 * is of its length and stands before the image data.  An animation control after the
	 * image data, or one that states no frame, makes no animation, and a decoder shows the
	 * still picture; frame controls past the count are read by no decoder either.  What
	 * of the animation no decoder plays is a block of no known purpose
	 * ({@see classifyChunks()}): whole pictures there were kept through a scrub and never
	 * reported.
	 * @return int The frames played, or 0 where the file is no animation a decoder plays.
	 */
	private function getPlayedFrameCount(): int
	{
		foreach ($this->_chunks as $chunk) {
			$type = $chunk->getType();
			if ($type === TPNGChunkType::AnimationControl) {
				$data = $chunk->getData();
				return strlen($data) === self::ChunkLengths[TPNGChunkType::AnimationControl] ? (int) unpack('N', $data)[1] : 0;
			}
			if ($type === TPNGChunkType::ImageData) {
				break;
			}
		}
		return 0;
	}

	/**
	 * Indicates whether the animation keeps a default image that is not one of its
	 * frames: image data that no `fcTL` chunk precedes, which a viewer that does not play
	 * animations shows and one that does never shows.  {@see setApngFrames()} keeps such
	 * an image as it is; remove it first (`removeChunk(TPNGChunkType::ImageData)`) to have
	 * the first frame become the default image instead.
	 * @return bool Whether the default image is apart from the frames.
	 */
	public function getHasSeparateDefaultImage(): bool
	{
		foreach ($this->getIsAnimated() ? $this->_chunks : [] as $chunk) {
			if ($chunk->getType() === TPNGChunkType::FrameControl) {
				return false;
			}
			if ($chunk->getType() === TPNGChunkType::ImageData) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Returns the animation's frame count from the `acTL` chunk.
	 * @return int The frame count, or 0 when the image is not animated.
	 */
	public function getFrameCount(): int
	{
		$data = $this->getChunk(TPNGChunkType::AnimationControl)?->getData();
		return $data !== null && strlen($data) >= 4 ? (int) unpack('N', substr($data, 0, 4))[1] : 0;
	}

	/**
	 * Returns the number of times the animation plays: 0 means loop forever.
	 * @return int The play count, or 0 when the image is not animated.
	 */
	public function getPlayCount(): int
	{
		$data = $this->getChunk(TPNGChunkType::AnimationControl)?->getData();
		return $data !== null && strlen($data) >= 8 ? (int) unpack('N', substr($data, 4, 4))[1] : 0;
	}

	/**
	 * Sets the play count of an existing animation (0 loops forever).
	 * @param int $value The play count, up to {@see TAPNGFrame::MaxFourByte}.
	 * @throws TInvalidDataValueException When the count is under zero or past what its four
	 *   bytes hold: written masked, a count of 2^32 was 0, which loops forever.
	 */
	public function setPlayCount(int $value): void
	{
		static::FrameClass::assertFieldRange('play count', $value, TAPNGFrame::MaxFourByte);
		$control = $this->getChunk(TPNGChunkType::AnimationControl);
		if ($control !== null) {
			$control->setData(pack('NN', $this->getFrameCount(), $value));
		}
	}

	/**
	 * Returns the animation frames as {@see TAPNGFrame} objects, each with its `fcTL`
	 * geometry and operations and its joined image data.  The default image (the `IDAT`)
	 * is the first frame when an `fcTL` precedes it; frames are read, not composited, so
	 * their offsets and disposal survive.  Frame data belongs to the `fcTL` it follows,
	 * after the default image; frame data no such chunk introduces is no frame's.
	 * @throws TIOException When the file was opened lazily and the image data
	 *   a frame is read from is longer than may be read whole.
	 * @return array<int, TAPNGFrame> The frames in file order (empty when not animated).
	 */
	public function getApngFrames(): array
	{
		return $this->readFrames(null);
	}

	/**
	 * Reads the frames, joining the image data of all of them or of one alone: joined for
	 * every frame to hand one back, a file of many frames was copied whole for each.
	 * @param ?int $only The one frame whose image data is wanted, or null for every frame's.
	 * @return array<int, TAPNGFrame> The frames in file order.
	 */
	private function readFrames(?int $only): array
	{
		$frames = [];
		/** @var ?TAPNGFrame $pending */
		$pending = null;
		$parts = [];
		$held = 0;
		$sawImageData = false;
		foreach ([...$this->_chunks, null] as $chunk) {
			$type = $chunk?->getType() ?? TPNGChunkType::FrameControl;   // the end of the chunks ends the last frame
			$wanted = $pending !== null && ($only === null || $only === count($frames));
			if ($type === TPNGChunkType::FrameControl) {
				if ($pending !== null) {
					$pending->setData(implode('', $parts));
					$frames[] = $pending;
				}
				$parts = [];
				$pending = $chunk === null ? null : (new (static::FrameClass)())->loadFcTl($chunk->getData());
				$pending?->setIsDefault(!$sawImageData);   // an fcTL before any IDAT describes the default image
			} elseif ($type === TPNGChunkType::ImageData) {
				$sawImageData = true;
				if ($wanted && $pending->getIsDefault()) {
					// Counted before it is read: a lazy read left it in its source.
					self::assertHeldSize($held += $chunk->getHeldSize());
					$parts[] = $chunk->getData();
				}
			} elseif ($type === TPNGChunkType::FrameData && $wanted && !$pending->getIsDefault()) {
				$parts[] = substr($chunk->getData(), 4);   // drop the four-byte sequence number
			}
		}
		return $frames;
	}

	/**
	 * Decodes one animation frame's sub-image, reconstructing a standalone PNG from the
	 * frame's data and the header's colour fields.
	 * @param int $index The frame index.
	 * @param ?string $mode The {@see TImageGraphicsMode} to decode in; null for the default.
	 * @throws TIOException When the index is out of range.
	 * @return false|\GdImage|\Imagick The frame image, or false when undecodable.
	 */
	public function getApngFrameImage(int $index, ?string $mode = null): false|\GdImage|\Imagick
	{
		$frames = $this->readFrames($index);
		if (!isset($frames[$index])) {
			throw new TIOException('png_frame_unknown', $index);
		}
		$png = $this->frameToPng($frames[$index]);
		unset($frames);   // the data joined from its chunks, which would be a third copy while it is decoded
		return static::GraphicsClass::decode($png, $mode);
	}

	/**
	 * Rebuilds the animation from a list of frames, writing the `acTL`, one `fcTL` per
	 * frame, and the frames' image data with a single ascending sequence number across
	 * every `fcTL` and `fdAT`.
	 *
	 * In a still picture, and in an animation whose default image is its first frame, the
	 * first frame given becomes the default image (its data the `IDAT`), and the header
	 * dimensions become the canvas the frame offsets sit on.  That frame is the whole
	 * canvas, at no offset, and every other frame lies within it: a frame that reaches
	 * past it is refused, since the data of the default image decodes only at the size
	 * the header states, and a header made larger than the frame left a file whose
	 * picture no decoder showed.  An animation that keeps a
	 * default image apart from its frames ({@see getHasSeparateDefaultImage()}) keeps it:
	 * the image data and the canvas stay as they are, since the canvas is that image's
	 * size and its data would no longer decode under another, and every frame given is
	 * written as frame data after it.  The data a frame holds is written as it is given:
	 * it is decoded by the file's header, and in a palette picture by the file's palette
	 * and transparency, which is the form {@see addApngFrame()} encodes it in.
	 * @param array<int, TAPNGFrame> $frames The frames; the first is the default image
	 *   unless the animation keeps one of its own.
	 * @param int $playCount The number of plays (0 loops forever), up to
	 *   {@see TAPNGFrame::MaxFourByte}. Default 0.
	 * @throws TIOException When the frame list is empty.
	 * @throws TInvalidDataTypeException When a value is not a {@see TAPNGFrame}; nothing
	 *   is changed.
	 * @throws TInvalidDataValueException When the play count or the canvas the frames
	 *   reach is past what a PNG's four bytes hold, or when a frame does not lie within
	 *   the default image -- the one the animation keeps of its own, or the first frame;
	 *   nothing is changed.
	 */
	public function setApngFrames(array $frames, int $playCount = 0): void
	{
		$frames = array_values($frames);
		if ($frames === []) {
			throw new TIOException('png_frames_empty');
		}
		static::FrameClass::assertFieldRange('play count', $playCount, TAPNGFrame::MaxFourByte);
		foreach ($frames as $frame) {
			if (!$frame instanceof TAPNGFrame) {
				throw new TInvalidDataTypeException('png_frame_invalid', get_debug_type($frame));
			}
		}

		// The canvas spans every frame's placed extent.
		$canvasWidth = 0;
		$canvasHeight = 0;
		foreach ($frames as $frame) {
			$canvasWidth = max($canvasWidth, $frame->getXOffset() + $frame->getWidth());
			$canvasHeight = max($canvasHeight, $frame->getYOffset() + $frame->getHeight());
		}
		static::FrameClass::assertFieldRange('canvas width', $canvasWidth, TAPNGFrame::MaxFourByte);
		static::FrameClass::assertFieldRange('canvas height', $canvasHeight, TAPNGFrame::MaxFourByte);
		$default = [];
		if ($this->getHasSeparateDefaultImage()) {
			if ($canvasWidth > (int) $this->getWidth() || $canvasHeight > (int) $this->getHeight()) {
				throw new TInvalidDataValueException('png_frames_past_default', $canvasWidth, $canvasHeight, (int) $this->getWidth(), (int) $this->getHeight());
			}
			foreach ($this->_chunks as $chunk) {
				if ($chunk->getType() === TPNGChunkType::ImageData) {
					$default[] = $chunk;
				}
			}
		} else {
			// The first frame is the default image, whose data is the image data: a decoder
			// reads that at the size the header states, and the header states the canvas.
			$first = $frames[0];
			if ($first->getXOffset() !== 0 || $first->getYOffset() !== 0 || $first->getWidth() !== $canvasWidth || $first->getHeight() !== $canvasHeight) {
				throw new TInvalidDataValueException('png_first_frame_not_canvas', $canvasWidth, $canvasHeight, $first->getWidth(), $first->getHeight(), $first->getXOffset(), $first->getYOffset());
			}
			$this->setIhdrSize($canvasWidth, $canvasHeight);
			$this->setWidthDirect($canvasWidth);
			$this->setHeightDirect($canvasHeight);
		}

		// Drop the previous animation and image data; they are rebuilt below.
		foreach ([TPNGChunkType::AnimationControl, TPNGChunkType::FrameControl, TPNGChunkType::FrameData, TPNGChunkType::ImageData] as $type) {
			$this->removeChunk($type);
		}
		$this->setChunk(new (static::ChunkClass)(TPNGChunkType::AnimationControl, 8, 0, pack('NN', count($frames), $playCount)));

		// The interleaved frame region: the default image where it is kept apart, else
		// fcTL/IDAT for frame 0, then fcTL/fdAT per frame, with one ascending sequence
		// number across every fcTL and fdAT.
		$region = $default;
		$sequence = 0;
		foreach ($frames as $index => $frame) {
			$region[] = new (static::ChunkClass)(TPNGChunkType::FrameControl, 26, 0, pack('N', $sequence++) . $frame->fcTlFields());
			if ($index === 0 && $default === []) {
				$region[] = new (static::ChunkClass)(TPNGChunkType::ImageData, strlen($frame->getData()), 0, $frame->getData());
			} else {
				$payload = pack('N', $sequence++) . $frame->getData();
				$region[] = new (static::ChunkClass)(TPNGChunkType::FrameData, strlen($payload), 0, $payload);
			}
		}
		$this->spliceBeforeEnd($region);
		$this->_held = $this->getDeferredSize() > 0 ? 0 : strlen($this->compose());
	}

	/**
	 * Appends a frame built from an image, quantized/encoded to the frame's own data.
	 * The first frame added to a still PNG becomes the animation's default image.
	 * @param \GdImage|\Imagick $image The frame image.
	 * @param float $delaySeconds The display delay in seconds. Default 0.1.
	 * @param int $disposeOp A {@see TAPNGFrame} `Dispose*` constant. Default DisposeNone.
	 * @param int $blendOp A {@see TAPNGFrame} `Blend*` constant. Default BlendSource.
	 * @throws TIOException When the graphics library cannot write PNG.
	 * @throws TInvalidDataValueException When the delay is not a finite number, or when the
	 *   image encodes in a form other than the file's: another bit depth, color type or
	 *   compression, filter or interlace method, or in a palette picture another palette
	 *   or transparency.  The suggested palette and the transparent color of a truecolor
	 *   or gray file are not compared, since its frames' samples are their own colors.
	 *   Nothing is changed.
	 */
	public function addApngFrame(\GdImage|\Imagick $image, float $delaySeconds = 0.1, int $disposeOp = TAPNGFrame::DisposeNone, int $blendOp = TAPNGFrame::BlendSource): void
	{
		[$width, $height] = static::GraphicsClass::getSize($image);
		$frame = new (static::FrameClass)();
		$frame->setWidth($width);
		$frame->setHeight($height);
		$frame->setDelaySeconds($delaySeconds);
		$frame->setDisposeOp($disposeOp);
		$frame->setBlendOp($blendOp);
		$frame->setData($this->encodeFrameData($image));

		$frames = $this->getApngFrames();
		$frames[] = $frame;
		$this->setApngFrames($frames, $this->getPlayCount());
	}

	/**
	 * Builds an animated PNG from a list of images, each a full-canvas frame.
	 * @param array<int, \GdImage|\Imagick> $images The frame images.
	 * @param float $delaySeconds The per-frame display delay in seconds. Default 0.1.
	 * @param int $playCount The number of plays (0 loops forever), up to
	 *   {@see TAPNGFrame::MaxFourByte}. Default 0.
	 * @throws TIOException When the image list is empty or PNG cannot be written.
	 * @throws TInvalidDataTypeException When a value is not an image of a graphics library.
	 * @throws TInvalidDataValueException When the delay is not a finite number, the play
	 *   count is past what its four bytes hold, or an image encodes in a form other than
	 *   the first one's: another bit depth, color type or compression, filter or interlace
	 *   method, or in a palette picture another palette or transparency.  The suggested
	 *   palette and the transparent color of a truecolor or gray picture are not compared.
	 * @return static The animated PNG.
	 */
	public static function fromApngImages(array $images, float $delaySeconds = 0.1, int $playCount = 0): static
	{
		$images = array_values($images);
		if ($images === []) {
			throw new TIOException('png_frames_empty');
		}
		foreach ($images as $image) {
			if (!static::GraphicsClass::isImage($image)) {
				throw new TInvalidDataTypeException('png_frame_image_invalid', get_debug_type($image));
			}
		}
		static::FrameClass::assertFieldRange('play count', $playCount, TAPNGFrame::MaxFourByte);   // before any frame is encoded
		$png = static::fromImage($images[0]);
		$frames = [];
		foreach ($images as $image) {
			[$width, $height] = static::GraphicsClass::getSize($image);
			$frame = new (static::FrameClass)();
			$frame->setWidth($width);
			$frame->setHeight($height);
			$frame->setDelaySeconds($delaySeconds);
			$frame->setData($png->encodeFrameData($image));
			$frames[] = $frame;
		}
		$png->setApngFrames($frames, $playCount);
		return $png;
	}

	/**
	 * Encodes an image and returns the joined `IDAT` payload — the frame data an `fdAT`
	 * or the default `IDAT` carries.  Every frame of an animation is decoded by the one
	 * header and the one palette of the file, so the encoding has to be in the form those
	 * give: the same bit depth, color type, compression, filter and interlace methods, and
	 * in a palette picture the same `PLTE` and `tRNS` ({@see formDifferences()}).  One in
	 * another form is refused, as no decoder could show it: the data of a truecolor frame
	 * taken into a palette file was read as palette indexes, and a frame with an alpha
	 * channel as one without.  The suggested palette and the transparent color of a
	 * truecolor or gray file are not compared, since the samples of its frames are their
	 * own colors.  A file with no header yet takes any form.
	 * @param \GdImage|\Imagick $image The image.
	 * @throws TIOException When the graphics library cannot write PNG.
	 * @throws TInvalidDataValueException When the image encodes in a form other than the
	 *   file's.
	 * @return string The joined image data.
	 */
	protected function encodeFrameData(\GdImage|\Imagick $image): string
	{
		$bytes = static::GraphicsClass::encode($image, IImageGraphicsLibrary::FormatPng);
		if ($bytes === false) {
			throw new TIOException('png_encode_unavailable', static::GraphicsClass::getModeOf($image));
		}
		$encoded = static::fromString($bytes);
		$differs = $this->getChunk(TPNGChunkType::Header) === null ? [] : $this->formDifferences($encoded);
		if ($differs !== []) {
			throw new TInvalidDataValueException('png_frame_form_mismatch', implode(', ', $differs));
		}
		$data = '';
		foreach ($encoded->getChunks() as $chunk) {
			if ($chunk->getType() === TPNGChunkType::ImageData) {
				$data .= $chunk->getData();
			}
		}
		return $data;
	}

	/**
	 * Tells how a picture encoded for a frame differs from the animation in what decides
	 * how the data of a frame is decoded: the bit depth, the color type, the compression,
	 * filter and interlace methods of the header, and in a palette picture the palette and
	 * the transparency, which give the indexes their colors.  The suggested palette and
	 * the transparent color of a truecolor or gray picture are not among them: its data is
	 * the samples themselves.
	 * @param TPNG $encoded The picture encoded for the frame.
	 * @return string[] What differs, each as a phrase; empty where nothing does.
	 */
	private function formDifferences(TPNG $encoded): array
	{
		$own = (string) $this->getChunk(TPNGChunkType::Header)?->getData();
		$theirs = (string) $encoded->getChunk(TPNGChunkType::Header)?->getData();
		$differs = [];
		foreach ([8 => 'bit depth', 9 => 'color type', 10 => 'compression method', 11 => 'filter method', 12 => 'interlace method'] as $at => $field) {
			if (($theirs[$at] ?? '') !== ($own[$at] ?? '')) {
				$differs[] = sprintf('%s is %d, the animation\'s %d', $field, ord($theirs[$at] ?? "\0"), ord($own[$at] ?? "\0"));
			}
		}
		if ($differs === [] && ord($own[9] ?? "\0") === 3) {
			foreach ([TPNGChunkType::Palette => 'palette', TPNGChunkType::Transparency => 'transparency'] as $type => $name) {
				if ($encoded->getChunk($type)?->getData() !== $this->getChunk($type)?->getData()) {
					$differs[] = $name . ' is not the animation\'s';
				}
			}
		}
		return $differs;
	}

	/**
	 * Reconstructs a standalone single-image PNG for one frame: the header with the
	 * frame's dimensions but the original colour fields, the palette and transparency
	 * when present, the frame data as `IDAT`, and the end marker.
	 * @param TAPNGFrame $frame The frame.
	 * @return string The frame's PNG bytes.
	 */
	protected function frameToPng(TAPNGFrame $frame): string
	{
		$ihdr = (string) $this->getChunk(TPNGChunkType::Header)?->getData();
		// Keep the bit depth, colour type, compression, filter, and interlace; swap the size.
		$header = pack('NN', $frame->getWidth(), $frame->getHeight()) . substr(str_pad($ihdr, 13, "\0"), 8, 5);
		$png = self::Signature . static::rawChunk(TPNGChunkType::Header, $header);
		foreach ([TPNGChunkType::Palette, TPNGChunkType::Transparency] as $type) {
			$chunk = $this->getChunk($type);
			if ($chunk !== null) {
				$png .= static::rawChunk($type, $chunk->getData());
			}
		}
		return $png . static::rawChunk(TPNGChunkType::ImageData, $frame->getData()) . static::rawChunk(TPNGChunkType::End, '');
	}

	/**
	 * Packs a PNG chunk with its length and CRC.
	 * @param string $type The four-character chunk type.
	 * @param string $data The chunk data.
	 * @return string The chunk bytes.
	 */
	protected static function rawChunk(string $type, string $data): string
	{
		return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
	}

	/**
	 * Writes the frame region just before the `IEND` marker (after all ancillary chunks),
	 * which is where the image data and the animation frames belong.
	 * @param array<int, TImageChunk> $region The ordered frame chunks.
	 */
	protected function spliceBeforeEnd(array $region): void
	{
		foreach ($this->_chunks as $index => $chunk) {
			if ($chunk->getType() === TPNGChunkType::End) {
				array_splice($this->_chunks, $index, 0, $region);
				return;
			}
		}
		$this->_chunks = array_merge($this->_chunks, $region);
	}

	/**
	 * Rewrites the width and height in the `IHDR` chunk (the animation canvas).
	 * @param int $width The canvas width.
	 * @param int $height The canvas height.
	 */
	protected function setIhdrSize(int $width, int $height): void
	{
		$ihdr = $this->getChunk(TPNGChunkType::Header);
		if ($ihdr !== null) {
			$ihdr->setData(pack('NN', $width, $height) . substr(str_pad($ihdr->getData(), 13, "\0"), 8));
		}
	}

	/**
	 * Walks the PNG chunks for the dimensions.
	 * @throws TIOException When the bytes lack the PNG signature.
	 */
	protected function parse(): void
	{
		$bytes = $this->getBytesDirect();
		// The chunks hold what they were read from, and the file is not held twice: kept
		// beside them, it was a third copy of the image data while a picture was decoded.
		$this->setBytesDirect('');
		$this->_held = $len = strlen($bytes);
		if (strncmp($bytes, self::Signature, 8) !== 0) {
			throw new TIOException('png_invalid', 'missing PNG signature');
		}

		$this->_chunks = [];
		$this->_damaged = [];
		$this->_facts = [];
		$this->_holding = [];
		$this->_heldValues = 0;
		$i = 8;
		while ($i + 8 <= $len) {
			$size = (int) unpack('N', substr($bytes, $i, 4))[1];
			$type = substr($bytes, $i + 4, 4);
			$payload = substr($bytes, $i + 8, $size);
			self::assertPartCount(count($this->_chunks) + 1, $len);
			$this->_chunks[] = new (static::ChunkClass)($type, $size, $i + 8, $payload);
			// A write states every checksum anew, so this is the one place a damaged file
			// can be told from a sound one.
			$checksum = hash_init('crc32b');
			hash_update($checksum, $type);
			hash_update($checksum, $payload);
			if (substr($bytes, $i + 8 + $size, 4) !== hash_final($checksum, true)) {
				$this->_damaged[] = $type;
			}
			if ($type === TPNGChunkType::Header && strlen($payload) >= 8) {
				$this->setWidthDirect((int) unpack('N', substr($payload, 0, 4))[1]);
				$this->setHeightDirect((int) unpack('N', substr($payload, 4, 4))[1]);
			}
			$i += 8 + $size + 4; // length + type + payload + CRC
			if ($type === TPNGChunkType::End) {
				break;
			}
		}
		// What follows the last chunk is not the picture's, and is kept as it is: dropped,
		// a write lost an appended file without a word, and a scrub never saw it.
		$this->_trailing = substr($bytes, $i);
	}

	/**
	 * Returns the bytes after the last chunk, where a decoder of this image does not look --
	 * typically an appended file.  They are written back where they stood.
	 * @throws TIOException When a lazy read left them in its source and they
	 *   are longer than may be read whole.
	 * @return string The trailing bytes, or '' when there are none.
	 */
	public function getTrailingData(): string
	{
		if (is_string($this->_trailing)) {
			return $this->_trailing;
		}
		self::assertFileSize($this->_trailing->getLength());
		return $this->_trailing->read();
	}

	/**
	 * Returns the length of the bytes after the last chunk, without reading the ones a
	 * lazy read left in its source.
	 * @return int The number of trailing bytes.
	 */
	public function getTrailingLength(): int
	{
		return is_string($this->_trailing) ? strlen($this->_trailing) : $this->_trailing->getLength();
	}

	/**
	 * Removes the bytes after the last chunk ({@see getTrailingData()}).
	 * {@see clearPrivateData()} does this when {@see TPrivacyCategory::TrailingData} is
	 * asked for, as it is by default, since no carrier reaches what they hold.
	 * @return bool Whether anything was removed.
	 */
	public function removeTrailingData(): bool
	{
		$removed = $this->getTrailingLength() > 0;
		$this->_trailing = '';
		return $removed;
	}

	/**
	 * Lazily reads a PNG from a seekable stream: the chunk framing and the small metadata
	 * chunks are read, but each `IDAT` pixel chunk is kept as a {@see TSourceRange} into the
	 * still-open source rather than loaded, so a PNG far larger than memory opens for a
	 * metadata edit.  Pair it with {@see streamTo()}, which copies the deferred pixel
	 * chunks from there a piece at a time; the source must stay open and seekable until
	 * then.  It reads every file as {@see fromStream()} does but for the checksums, which
	 * it does not check: what that accepts this accepts -- a file that ends inside a
	 * chunk is read with what it has of it -- and what one reports the other does.
	 * @param mixed $stream The seekable {@see StreamInterface} or PHP stream resource.
	 * @throws TInvalidDataTypeException When the source is neither a stream nor a stream resource.
	 * @throws TIOException When the stream is not seekable, lacks the PNG signature, or fails.
	 * @return static The lazily parsed PNG.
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
			if ($stream->isSeekable()) {
				$stream->seek(0);
			}
			$image = Prado::createComponent(static::class);
			$image->parseStream($stream);
			$image->setSource($stream);
			return $image;
		});
	}

	/**
	 * Walks the chunk framing of a seekable stream, deferring each `IDAT` payload.  The
	 * end of the stream is found first and nothing is read or sought past it: a chunk
	 * that states more than the stream holds is read to the end of the stream, as the
	 * whole-file reader reads it, and not asked of the stream at its stated length.
	 * @param StreamInterface $stream The seekable stream, positioned at the PNG start.
	 * @throws TIOException When the stream is not seekable or lacks the PNG signature.
	 */
	protected function parseStream(StreamInterface $stream): void
	{
		if (!$stream->isSeekable()) {
			throw new TIOException('imagefile_stream_not_seekable', 'a PNG');
		}
		$binary = new TSourceReader($stream);
		$origin = $binary->tell();
		$end = self::sourceEnd($binary);
		$binary->seek($origin);
		if (TStreamHelper::copyToString($binary, 8) !== self::Signature) {
			throw new TIOException('png_invalid', 'missing PNG signature');
		}
		$this->_chunks = [];
		$this->_damaged = [];
		$this->_facts = [];
		$this->_holding = [];
		$this->_heldValues = 0;
		$held = 0;
		$at = $origin + 8;
		while ($at + 8 <= $end) {
			$binary->seek($at);
			$header = $binary->readBytes(8);   // 4-byte length + 4-byte type
			$size = (int) unpack('N', substr($header, 0, 4))[1];
			$type = substr($header, 4, 4);
			$has = min($size, $end - $at - 8);   // what the stream holds of the payload
			if ($type !== TPNGChunkType::ImageData) {
				self::assertHeldSize($held += $has);   // before it is read
			}
			// Counted against what is held and not the length of the source: a chunk left
			// there costs its record and nothing more, however long it is.
			self::assertPartCount(count($this->_chunks) + 1, $held, $end - $origin);
			if ($type === TPNGChunkType::ImageData) {
				// Left in the source: the chunk as it lies there, as much of it as there is.
				$this->_chunks[] = static::ChunkClass::deferred($type, $has, $at + 8, new TSourceRange($stream, $at, min(8 + $size + 4, $end - $at)));
			} else {
				$payload = $has > 0 ? $binary->readBytes($has) : '';
				$this->_chunks[] = new (static::ChunkClass)($type, $size, $at + 8, $payload);
				if ($type === TPNGChunkType::Header && strlen($payload) >= 8) {
					$this->setWidthDirect((int) unpack('N', substr($payload, 0, 4))[1]);
					$this->setHeightDirect((int) unpack('N', substr($payload, 4, 4))[1]);
				}
			}
			$at += 8 + $size + 4;   // length + type + payload + CRC
			if ($type === TPNGChunkType::End) {
				break;
			}
		}
		// What follows the last chunk stays in the source, and is copied from there.
		$this->_trailing = $at < $end ? new TSourceRange($stream, $at, $end - $at) : '';
	}

	/**
	 * Tells how many bytes of the file are held: all of one that was read whole, and none
	 * of one opened lazily, a carrier of which is reckoned beside its own length alone.
	 * @return int The bytes held.
	 */
	protected function getHeldSize(): int
	{
		return $this->_held;
	}

	/**
	 * Tells how many bytes a lazy read left in its source: the image data and what
	 * follows the last chunk.
	 * @return int The bytes left in the source.
	 */
	protected function getDeferredSize(): int
	{
		$deferred = is_string($this->_trailing) ? 0 : $this->_trailing->getLength();
		foreach ($this->_chunks as $chunk) {
			$deferred += $chunk->getDeferredRange() === null ? 0 : $chunk->getSize();
		}
		return $deferred;
	}

	/**
	 * Writes the PNG to a target, copying each deferred `IDAT` chunk from the source a
	 * piece at a time and rebuilding every other (loaded or edited) chunk.  A PNG opened
	 * with {@see fromStreamLazy()} is rewritten around a metadata edit without ever
	 * holding its pixels, and it is written as {@see toBinary()} writes one that was read
	 * whole: each chunk with the length of what it holds and a checksum of its own.
	 * @param mixed $target A writable {@see StreamInterface} or PHP stream resource.
	 * @throws TInvalidDataTypeException When the target is neither.
	 * @throws TIOException When the target stops accepting bytes.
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
			$written = static::writeBytes($target, self::Signature);
			foreach ($this->getChunks() as $chunk) {
				$type = $chunk->getType();
				$range = $chunk->getDeferredRange();
				if ($range === null) {
					$data = $chunk->getData();
					$written += static::writeBytes($target, pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data)));
					continue;
				}
				$size = $chunk->getSize();
				$written += static::writeBytes($target, pack('N', $size) . $type);
				$checksum = hash_init('crc32b');
				hash_update($checksum, $type);
				for ($at = 0; $at < $size; $at += self::ReadSize) {
					$piece = $range->slice(8 + $at, min(self::ReadSize, $size - $at))->read();
					hash_update($checksum, $piece);
					$written += static::writeBytes($target, $piece);
				}
				$written += static::writeBytes($target, hash_final($checksum, true));
			}
			return $written + (is_string($this->_trailing) ? static::writeBytes($target, $this->_trailing) : $this->_trailing->writeTo($target));
		});
	}

	/**
	 * Rebuilds the PNG from its signature and chunks, recomputing each chunk CRC.
	 * @return string The composed PNG bytes.
	 */
	protected function compose(): string
	{
		// Gathered and joined once: appending each chunk to its header and then to the file
		// holds the largest chunk twice more than the file being built.
		$parts = [self::Signature];
		foreach ($this->getChunks() as $chunk) {
			$type = $chunk->getType();
			$data = $chunk->getData();
			$parts[] = pack('N', strlen($data)) . $type;
			$parts[] = $data;
			$parts[] = pack('N', crc32($type . $data));
		}
		$parts[] = $this->getTrailingData();
		return implode('', $parts);
	}

}
