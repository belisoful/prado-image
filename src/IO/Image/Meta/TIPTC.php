<?php

/**
 * TIPTC class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/pradosoft/prado
 * @license https://github.com/pradosoft/prado/blob/master/LICENSE
 */

namespace Prado\IO\Image\Meta;

use Prado\Collections\TMap;
use Prado\Exceptions\TInvalidDataTypeException;
use Prado\Exceptions\TInvalidDataValueException;
use Prado\Exceptions\TIOException;
use Prado\IO\Image\ICC\TICCProfile;
use Prado\IO\Image\IConformable;
use Prado\IO\Image\TConformanceCategory;
use Prado\IO\Image\IPrivacyScrubbable;
use Prado\IO\Image\TImageFile;
use Prado\IO\Image\TImageGraphics;
use Prado\IO\Image\TImageGraphicsMode;
use Prado\IO\Image\TPhotoshop8BIM;
use Prado\IO\Image\TPrivacyCategory;
use Prado\IO\Image\TSourceReader;
use Prado\IO\TStream;
use Prado\Prado;
use Prado\Util\Helpers\TEscCharsetConverter;
use Prado\Util\TMultibyteString;
use Prado\Util\TUtf8Converter;
use Psr\Http\Message\StreamInterface;

/**
 * TIPTC class
 *
 * Implements the IPTC IIM 4.1 metadata standard as a {@see TMap}.  Records are reached
 * like an array, by either the `record#dataset` identifier (e.g. '2#025') or the tag
 * name (e.g. 'Keywords'); see {@see TIPTCTags} for the identifiers.  Repeatable datasets
 * hold an array of values.  Strings are filtered to the characters each dataset permits,
 * dates and times are coerced to the IPTC formats, and numeric datasets are packed as
 * fixed-width integers.
 *
 * ```php
 * $iptc = TIPTC::parse($app13);                       // from a JPEG APP13 segment
 * $caption  = $iptc[TIPTCTags::CaptionAbstract];
 * $keywords = $iptc[TIPTCTags::Keywords];             // array
 * $iptc['By-line'] = 'A. Photographer';
 * $binary = $iptc->toBinary($charset, true);          // re-encode, wrapped in 8BIM
 * ```
 *
 * The common-metadata accessors report whether a kind of metadata exists within the
 * record set and read or write its dataset: {@see hasIPTC()}/{@see getIPTC()}/{@see setIPTC()}
 * (the set itself), {@see hasEXIF()}/{@see getEXIF()}/{@see setEXIF()} (ExifCameraInfo),
 * {@see hasXMP()}/{@see getXMP()}/{@see setXMP()} (IIM carries no XMP), and
 * {@see hasICCProfile()}/{@see getICCProfile()}/{@see setICCProfile()}.  The
 * {@see getRasterizedCaptionImage()}/{@see setRasterizedCaptionImage()} pair converts the
 * 1-bit 460x128 RasterizedCaption dataset to and from a GD image.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @see https://exiftool.org/TagNames/IPTC.html
 * @see https://www.iptc.org/std/IIM/4.1/specification/IIMV4.1.pdf
 */
class TIPTC extends TMap implements IPrivacyScrubbable, IConformable
{
	use \Prado\IO\Image\TStreamIOTrait;

	/**
	 * @var class-string<TImageFile> The class whose rules a preview this carrier keeps is
	 *   judged by ({@see TImageFile::findPreviewMetadata()}), and so its JPEG and color-profile
	 *   classes.  A subclass names its own here to have that used instead.
	 */
	public const ImageClass = TImageFile::class;

	/**
	 * @var class-string<TImageGraphics> The graphics facade this class draws through.
	 *   A subclass names its own here to have that used instead.
	 */
	public const GraphicsClass = TImageGraphics::class;

	/**
	 * @var class-string<TICCProfile> The class created for the color profile a record set
	 *   carries (3:66).  A subclass names its own here to have that created instead.
	 */
	public const IccClass = TICCProfile::class;

	/**
	 * @var bool Whether the datasets were {@see read() read from bytes}.  Such a set is
	 *   written back with the datasets it holds; only a set built from nothing is completed
	 *   by {@see conform()} when it is written.
	 */
	private bool $_asRead = false;

	/**
	 * @var ?string The datasets' bytes exactly as {@see read() read}, kept until a dataset
	 *   is added, changed or removed: a set that was only read is written back byte for
	 *   byte, whatever order, padding or encoding the file had.
	 */
	private ?string $_raw = null;

	/** The first of the records the Information Interchange Model defines. */
	public const FirstRecord = 1;

	/** The last of the records the Information Interchange Model defines. */
	public const LastRecord = 9;

	/**
	 * The records outside the model that software is known to write among its own: 240 is
	 * FotoStation's.  Their datasets have no definition here and are kept as their bytes,
	 * like any other of unknown purpose; a block holding one is still a record set.
	 */
	public const VendorRecords = [240];

	/**
	 * @var array<int, array{0: ?string, 1: string}> The datasets read with no definition
	 *   here: the id of the dataset each followed (null for none), and its bytes.
	 */
	private array $_unknown = [];

	/** @var bool Whether the set being read has declared no character set, and none was given for it. */
	private bool $_charsetUndeclared = false;

	/** The character set text is taken to be in when a block declares none and it is neither ASCII nor UTF-8. */
	public const UndeclaredCharset = 'CP1252';

	/** @var string[] The names Latin-1 goes by, in upper case: the set whose every byte is the character of that number. */
	protected const Latin1Names = ['ISO-8859-1', 'ISO_8859-1', 'LATIN1', 'L1'];

	/**
	 * @var string[] The character sets a designation can name that do not hold ASCII as
	 *   their seven bits, in upper case: ISO 5427 has Cyrillic where ASCII has Latin
	 *   letters, the Chinese and Japanese national variants of ISO 646 have other
	 *   characters at a few places, and the Japanese sets of two bytes a character have
	 *   none of it.  Text left unchanged by a conversion to one of them is not therefore
	 *   written in it ({@see encodeText()}).
	 */
	protected const AsciiLessCharsets = ['ISO-5427', 'ISO646-CN', 'JIS_X0201', 'JIS0208', 'JIS_X0212'];

	/** @var string[] The names Windows-1252 goes by, in upper case: Latin-1 but for the bytes 0x80 to 0x9F. */
	protected const Windows1252Names = ['CP1252', 'WINDOWS-1252'];

	public const TAGID_REGEX = '/^(240|[123789])#((?:0?|1)(?:0?|[1-9])\d|2(?:[0-4]\d|5[0-5]))$/';
	public const DATEVALUE_REGEX = '/^\d{4}(?:0[\d]|1[012])(?:[012]\d|3[01])$/i'; // "CCYYMMDD"
	/**
	 * @var string The date written into the mandatory `DateSent` envelope field after a
	 *   {@see clearPrivateData()} scrub of {@see TPrivacyCategory::Timestamp}: IIM requires
	 *   the field, so it cannot be dropped, and refilling it with today's date (as
	 *   {@see conform()} otherwise does) would stamp a fresh timestamp onto a file being
	 *   scrubbed.  Year 0001 is legal per {@see DATEVALUE_REGEX} and obviously synthetic.
	 */
	public const ScrubbedDate = '00010101';

	/**
	 * @var string The value a scrub leaves in the mandatory envelope's ServiceIdentifier,
	 *   which names who sent the object: IIM requires the field, so it is replaced, by a
	 *   word that is plainly no one's.
	 */
	public const ScrubbedServiceIdentifier = 'SCRUBBED';

	public const TIMEVALUE_REGEX = '/^(?:[01]\d|2[0-3])[0-5]\d[0-5]\d[-+](?:0\d|1[012])[0-5]\d$/i'; // "HHMMSS±HHMM"

	/**
	 * @var ?array{0: string, 1: string} The character set the block that was read declared
	 *   and the bytes it declared it with.  A designation is written back as those bytes
	 *   while the set is still in that character set: there are several ways to designate
	 *   one, and the one this library would choose is not the one the file had.
	 */
	private ?array $_declared = null;

	/**
	 * @var array<string, string> The numeric datasets read from a value that is not the
	 *   size of their number, by tag id, each with the bytes it was read as.  The number
	 *   is what the first bytes spell; the dataset is written back as the bytes, since a
	 *   number written in its place cut the text a file held there to two bytes.
	 */
	private array $_misfit = [];

	/**
	 * @var int The bytes of the block that was read which are in no dataset this class
	 *   holds: a dataset stated a second time where it has one value, and what follows
	 *   the last dataset that is not padding.  They are in the block as it was read and
	 *   nowhere else, so they last as long as the set is written back as those bytes.
	 */
	private int $_loose = 0;

	/**
	 * @var array<string, array<int, array{0: string, 1: string, 2: ?string}>> The text
	 *   that was read with nothing to convert it by, by tag id: the text it is held as, the
	 *   bytes it was read in, and the character set they were declared to be in (null
	 *   where the block named none), sorted by the text and found again by halving
	 *   ({@see findHeld()}).  Such text is held as what its bytes spell in another set, so
	 *   it is written back as those bytes for as long as it is not changed and the set
	 *   still declares what it did.  Kept in a sorted list, and not keyed by the text: the
	 *   text is the file's, and texts a file chooses to hash alike made a table keyed by
	 *   them cost the square of their number to fill.
	 */
	private array $_unconverted = [];

	/**
	 * @var int The bytes of the {@see TImageFile::getMemoryBudget() memory budget} that pay
	 *   for one byte the text of a set grows by when it is read as UTF-8: a caption in
	 *   Latin-1 is as long again for every byte over 127.  That growth is in the text the
	 *   set holds, in the bytes {@see encodeText()} reads back to check a conversion, and
	 *   in what an edit or a scrub writes from them.  A set whose text would grow by more
	 *   than the budget has room for beside the block reads as absent, as metadata over a
	 *   ceiling does, and is reported by its container as a carrier that was not read.
	 *   Measured with JPEG files that are one caption of 7.3 MB, of Latin-1 with every
	 *   byte over 127 against one of ASCII, each read, given a city or scrubbed by a
	 *   category and written back: a byte of growth cost 4.8 bytes at the peak.
	 */
	public const BudgetBytesPerGrownByte = 5;

	/**
	 * @var int The most bytes the extended form of a dataset's length is read as stated
	 *   in: eight hold any length a file can have.  `0x8000` counts none, and states a
	 *   length of none, as ExifTool reads it.  A count past eight, `0x8009` to `0xFFFF`,
	 *   is read as a plain length a writer put past the 32,767 the plain form allows,
	 *   which errs toward reading more: ExifTool stops reading the record set there.
	 */
	public const MaxLengthOctets = 8;

	/** @var bool Whether text can be converted at all, as {@see read()} found it. */
	private bool $_converts = true;

	public const TYPE_UINT8 = 1 << 0;
	public const TYPE_UINT16 = 1 << 1;
	public const TYPE_UINT32 = 1 << 2;
	public const TYPE_STRING = 1 << 3;
	public const TYPE_UNDEF = 1 << 4;

	public const RECORD_KEY = 0;
	public const TAGID_KEY = 1;
	public const TAG_KEY = 2;
	public const TYPE_KEY = 3;
	public const MIN_KEY = 4;
	public const MAX_KEY = 5;
	public const PROPERTY_KEY = 6;

	public const PROP_MANDATORY = 1 << 0;
	public const PROP_REPEATABLE = 1 << 1;
	public const PROP_NUMERIC = 1 << 2;
	public const PROP_ALPHABET = 1 << 3;
	public const PROP_GRAPHICCHAR = 1 << 4;
	public const PROP_SPACE = 1 << 5;
	public const PROP_OBJECTNAME = 1 << 6;
	public const PROP_CRLF = 1 << 7;
	public const PROP_DATE = 1 << 8;
	public const PROP_TIME = 1 << 9;
	public const PROP_LEFT_ZERO = 1 << 10;
	/** A number stated in as few octets as it needs, up to those of its type: IIM's sizes of the object data. */
	public const PROP_UP_TO_SIZE = 1 << 11;

	/** @var array<string, array{0: int, 1: int, 2: string, 3: int, 4: ?int, 5: ?int, 6: int}> Map of tag id to [Record, TagId, TagName, Type, Min, Max, Properties]. */
	public const TAG_MAP = [
		// IPTC EnvelopeRecord Tags #1
		TIPTCTags::EnvelopeRecordVersion => [TIPTCRecords::Envelope, 0, 'EnvelopeRecordVersion', self::TYPE_UINT16, null, null, self::PROP_MANDATORY],
		TIPTCTags::Destination => [TIPTCRecords::Envelope, 5, 'Destination', self::TYPE_STRING, 0, 1024, self::PROP_REPEATABLE | self::PROP_GRAPHICCHAR],
		TIPTCTags::FileFormat => [TIPTCRecords::Envelope, 20, 'FileFormat', self::TYPE_UINT16, null, null, self::PROP_MANDATORY],
		TIPTCTags::FileVersion => [TIPTCRecords::Envelope, 22, 'FileVersion', self::TYPE_UINT16, null, null, self::PROP_MANDATORY],
		TIPTCTags::ServiceIdentifier => [TIPTCRecords::Envelope, 30, 'ServiceIdentifier', self::TYPE_STRING, 0, 10, self::PROP_MANDATORY | self::PROP_GRAPHICCHAR],
		TIPTCTags::EnvelopeNumber => [TIPTCRecords::Envelope, 40, 'EnvelopeNumber', self::TYPE_STRING, 8, null, self::PROP_MANDATORY | self::PROP_NUMERIC | self::PROP_LEFT_ZERO],
		TIPTCTags::ProductID => [TIPTCRecords::Envelope, 50, 'ProductID', self::TYPE_STRING, 0, 32, self::PROP_REPEATABLE | self::PROP_GRAPHICCHAR],
		TIPTCTags::EnvelopePriority => [TIPTCRecords::Envelope, 60, 'EnvelopePriority', self::TYPE_STRING, 1, null, self::PROP_NUMERIC],
		TIPTCTags::DateSent => [TIPTCRecords::Envelope, 70, 'DateSent', self::TYPE_STRING, 8, null, self::PROP_MANDATORY | self::PROP_DATE | self::PROP_NUMERIC],
		TIPTCTags::TimeSent => [TIPTCRecords::Envelope, 80, 'TimeSent', self::TYPE_STRING, 11, null, self::PROP_TIME],
		TIPTCTags::CodedCharacterSet => [TIPTCRecords::Envelope, 90, 'CodedCharacterSet', self::TYPE_STRING, 0, 32, 0],
		TIPTCTags::UniqueObjectName => [TIPTCRecords::Envelope, 100, 'UniqueObjectName', self::TYPE_STRING, 14, 80, self::PROP_GRAPHICCHAR | self::PROP_OBJECTNAME],
		TIPTCTags::ARMIdentifier => [TIPTCRecords::Envelope, 120, 'ARMIdentifier', self::TYPE_UINT16, null, null, 0],
		TIPTCTags::ARMVersion => [TIPTCRecords::Envelope, 122, 'ARMVersion', self::TYPE_UINT16, null, null, 0],

		// IPTC ApplicationRecord Tags #2
		TIPTCTags::ApplicationRecordVersion => [TIPTCRecords::Application, 0, 'ApplicationRecordVersion', self::TYPE_UINT16, null, null, self::PROP_MANDATORY],
		TIPTCTags::ObjectTypeReference => [TIPTCRecords::Application, 3, 'ObjectTypeReference', self::TYPE_STRING, 3, 67, self::PROP_GRAPHICCHAR],
		TIPTCTags::ObjectAttributeReference => [TIPTCRecords::Application, 4, 'ObjectAttributeReference', self::TYPE_STRING, 4, 68, self::PROP_REPEATABLE | self::PROP_GRAPHICCHAR],
		TIPTCTags::ObjectName => [TIPTCRecords::Application, 5, 'ObjectName', self::TYPE_STRING, 0, 64, self::PROP_GRAPHICCHAR | self::PROP_SPACE],
		TIPTCTags::EditStatus => [TIPTCRecords::Application, 7, 'EditStatus', self::TYPE_STRING, 0, 64, self::PROP_GRAPHICCHAR | self::PROP_SPACE],
		TIPTCTags::EditorialUpdate => [TIPTCRecords::Application, 8, 'EditorialUpdate', self::TYPE_STRING, 2, null, self::PROP_NUMERIC],
		TIPTCTags::Urgency => [TIPTCRecords::Application, 10, 'Urgency', self::TYPE_STRING, 1, null, self::PROP_NUMERIC],
		TIPTCTags::SubjectReference => [TIPTCRecords::Application, 12, 'SubjectReference', self::TYPE_STRING, 13, 236, self::PROP_REPEATABLE | self::PROP_GRAPHICCHAR | self::PROP_SPACE],
		TIPTCTags::Category => [TIPTCRecords::Application, 15, 'Category', self::TYPE_STRING, 0, 3, self::PROP_ALPHABET],
		TIPTCTags::SupplementalCategories => [TIPTCRecords::Application, 20, 'SupplementalCategories', self::TYPE_STRING, 0, 32, self::PROP_REPEATABLE | self::PROP_GRAPHICCHAR | self::PROP_SPACE],
		TIPTCTags::FixtureIdentifier => [TIPTCRecords::Application, 22, 'FixtureIdentifier', self::TYPE_STRING, 0, 32, self::PROP_GRAPHICCHAR],
		TIPTCTags::Keywords => [TIPTCRecords::Application, 25, 'Keywords', self::TYPE_STRING, 0, 64, self::PROP_REPEATABLE | self::PROP_GRAPHICCHAR | self::PROP_SPACE],
		TIPTCTags::ContentLocationCode => [TIPTCRecords::Application, 26, 'ContentLocationCode', self::TYPE_STRING, 3, null, self::PROP_REPEATABLE | self::PROP_ALPHABET],
		TIPTCTags::ContentLocationName => [TIPTCRecords::Application, 27, 'ContentLocationName', self::TYPE_STRING, 0, 64, self::PROP_REPEATABLE | self::PROP_GRAPHICCHAR | self::PROP_SPACE],
		TIPTCTags::ReleaseDate => [TIPTCRecords::Application, 30, 'ReleaseDate', self::TYPE_STRING, 8, null, self::PROP_DATE | self::PROP_NUMERIC],
		TIPTCTags::ReleaseTime => [TIPTCRecords::Application, 35, 'ReleaseTime', self::TYPE_STRING, 11, null, self::PROP_TIME],
		TIPTCTags::ExpirationDate => [TIPTCRecords::Application, 37, 'ExpirationDate', self::TYPE_STRING, 8, null, self::PROP_DATE | self::PROP_NUMERIC],
		TIPTCTags::ExpirationTime => [TIPTCRecords::Application, 38, 'ExpirationTime', self::TYPE_STRING, 11, null, self::PROP_TIME],
		TIPTCTags::SpecialInstructions => [TIPTCRecords::Application, 40, 'SpecialInstructions', self::TYPE_STRING, 0, 256, self::PROP_GRAPHICCHAR | self::PROP_SPACE],
		TIPTCTags::ActionAdvised => [TIPTCRecords::Application, 42, 'ActionAdvised', self::TYPE_STRING, 2, null, self::PROP_NUMERIC | self::PROP_LEFT_ZERO],
		TIPTCTags::ReferenceService => [TIPTCRecords::Application, 45, 'ReferenceService', self::TYPE_STRING, 0, 10, self::PROP_REPEATABLE | self::PROP_GRAPHICCHAR],
		TIPTCTags::ReferenceDate => [TIPTCRecords::Application, 47, 'ReferenceDate', self::TYPE_STRING, 8, null, self::PROP_REPEATABLE | self::PROP_DATE | self::PROP_NUMERIC],
		TIPTCTags::ReferenceNumber => [TIPTCRecords::Application, 50, 'ReferenceNumber', self::TYPE_STRING, 8, null, self::PROP_REPEATABLE | self::PROP_NUMERIC | self::PROP_LEFT_ZERO],
		TIPTCTags::DateCreated => [TIPTCRecords::Application, 55, 'DateCreated', self::TYPE_STRING, 8, null, self::PROP_DATE | self::PROP_NUMERIC],
		TIPTCTags::TimeCreated => [TIPTCRecords::Application, 60, 'TimeCreated', self::TYPE_STRING, 11, null, self::PROP_TIME],
		TIPTCTags::DigitalCreationDate => [TIPTCRecords::Application, 62, 'DigitalCreationDate', self::TYPE_STRING, 8, null, self::PROP_DATE | self::PROP_NUMERIC],
		TIPTCTags::DigitalCreationTime => [TIPTCRecords::Application, 63, 'DigitalCreationTime', self::TYPE_STRING, 11, null, self::PROP_TIME],
		TIPTCTags::OriginatingProgram => [TIPTCRecords::Application, 65, 'OriginatingProgram', self::TYPE_STRING, 0, 32, self::PROP_GRAPHICCHAR | self::PROP_SPACE],
		TIPTCTags::ProgramVersion => [TIPTCRecords::Application, 70, 'ProgramVersion', self::TYPE_STRING, 0, 10, self::PROP_GRAPHICCHAR | self::PROP_SPACE],
		TIPTCTags::ObjectCycle => [TIPTCRecords::Application, 75, 'ObjectCycle', self::TYPE_STRING, 1, null, self::PROP_ALPHABET],
		TIPTCTags::ByLine => [TIPTCRecords::Application, 80, 'By-line', self::TYPE_STRING, 0, 32, self::PROP_REPEATABLE | self::PROP_GRAPHICCHAR | self::PROP_SPACE],
		TIPTCTags::ByLineTitle => [TIPTCRecords::Application, 85, 'By-lineTitle', self::TYPE_STRING, 0, 32, self::PROP_REPEATABLE | self::PROP_GRAPHICCHAR | self::PROP_SPACE],
		TIPTCTags::City => [TIPTCRecords::Application, 90, 'City', self::TYPE_STRING, 0, 32, self::PROP_GRAPHICCHAR | self::PROP_SPACE],
		TIPTCTags::SubLocation => [TIPTCRecords::Application, 92, 'Sub-location', self::TYPE_STRING, 0, 32, self::PROP_GRAPHICCHAR | self::PROP_SPACE],
		TIPTCTags::ProvinceState => [TIPTCRecords::Application, 95, 'Province-State', self::TYPE_STRING, 0, 32, self::PROP_GRAPHICCHAR | self::PROP_SPACE],
		TIPTCTags::CountryPrimaryLocationCode => [TIPTCRecords::Application, 100, 'Country-PrimaryLocationCode', self::TYPE_STRING, 3, null, self::PROP_ALPHABET],
		TIPTCTags::CountryPrimaryLocationName => [TIPTCRecords::Application, 101, 'Country-PrimaryLocationName', self::TYPE_STRING, 0, 64, self::PROP_GRAPHICCHAR | self::PROP_SPACE],
		TIPTCTags::OriginalTransmissionReference => [TIPTCRecords::Application, 103, 'OriginalTransmissionReference', self::TYPE_STRING, 0, 32, self::PROP_GRAPHICCHAR | self::PROP_SPACE],
		TIPTCTags::Headline => [TIPTCRecords::Application, 105, 'Headline', self::TYPE_STRING, 0, 256, self::PROP_GRAPHICCHAR | self::PROP_SPACE],
		TIPTCTags::Credit => [TIPTCRecords::Application, 110, 'Credit', self::TYPE_STRING, 0, 32, self::PROP_GRAPHICCHAR | self::PROP_SPACE],
		TIPTCTags::Source => [TIPTCRecords::Application, 115, 'Source', self::TYPE_STRING, 0, 32, self::PROP_GRAPHICCHAR | self::PROP_SPACE],
		TIPTCTags::CopyrightNotice => [TIPTCRecords::Application, 116, 'CopyrightNotice', self::TYPE_STRING, 0, 128, self::PROP_GRAPHICCHAR | self::PROP_SPACE],
		TIPTCTags::Contact => [TIPTCRecords::Application, 118, 'Contact', self::TYPE_STRING, 0, 128, self::PROP_REPEATABLE | self::PROP_GRAPHICCHAR | self::PROP_SPACE],
		TIPTCTags::CaptionAbstract => [TIPTCRecords::Application, 120, 'Caption-Abstract', self::TYPE_STRING, 0, 2000, self::PROP_GRAPHICCHAR | self::PROP_SPACE | self::PROP_CRLF],
		TIPTCTags::LocalCaption => [TIPTCRecords::Application, 121, 'LocalCaption', self::TYPE_STRING, 0, 256, self::PROP_GRAPHICCHAR | self::PROP_SPACE | self::PROP_CRLF],
		TIPTCTags::WriterEditor => [TIPTCRecords::Application, 122, 'Writer-Editor', self::TYPE_STRING, 0, 32, self::PROP_REPEATABLE | self::PROP_GRAPHICCHAR | self::PROP_SPACE],
		TIPTCTags::RasterizedCaption => [TIPTCRecords::Application, 125, 'RasterizedCaption', self::TYPE_UNDEF, 7360, null, 0],
		TIPTCTags::ImageType => [TIPTCRecords::Application, 130, 'ImageType', self::TYPE_STRING, 2, null, self::PROP_ALPHABET | self::PROP_NUMERIC],
		TIPTCTags::ImageOrientation => [TIPTCRecords::Application, 131, 'ImageOrientation', self::TYPE_STRING, 1, null, self::PROP_ALPHABET],
		TIPTCTags::LanguageIdentifier => [TIPTCRecords::Application, 135, 'LanguageIdentifier', self::TYPE_STRING, 2, 3, self::PROP_ALPHABET],
		TIPTCTags::AudioType => [TIPTCRecords::Application, 150, 'AudioType', self::TYPE_STRING, 2, null, self::PROP_ALPHABET | self::PROP_NUMERIC],
		TIPTCTags::AudioSamplingRate => [TIPTCRecords::Application, 151, 'AudioSamplingRate', self::TYPE_STRING, 6, null, self::PROP_NUMERIC | self::PROP_LEFT_ZERO],
		TIPTCTags::AudioSamplingResolution => [TIPTCRecords::Application, 152, 'AudioSamplingResolution', self::TYPE_STRING, 2, null, self::PROP_NUMERIC | self::PROP_LEFT_ZERO],
		TIPTCTags::AudioDuration => [TIPTCRecords::Application, 153, 'AudioDuration', self::TYPE_STRING, 6, null, self::PROP_NUMERIC | self::PROP_LEFT_ZERO],
		TIPTCTags::AudioOutcue => [TIPTCRecords::Application, 154, 'AudioOutcue', self::TYPE_STRING, 0, 64, self::PROP_GRAPHICCHAR | self::PROP_SPACE],
		TIPTCTags::JobID => [TIPTCRecords::Application, 184, 'JobID', self::TYPE_STRING, 0, 64, 0],
		TIPTCTags::MasterDocumentID => [TIPTCRecords::Application, 185, 'MasterDocumentID', self::TYPE_STRING, 0, 256, 0],
		TIPTCTags::ShortDocumentID => [TIPTCRecords::Application, 186, 'ShortDocumentID', self::TYPE_STRING, 0, 64, 0],
		TIPTCTags::UniqueDocumentID => [TIPTCRecords::Application, 187, 'UniqueDocumentID', self::TYPE_STRING, 0, 128, 0],
		TIPTCTags::OwnerID => [TIPTCRecords::Application, 188, 'OwnerID', self::TYPE_STRING, 0, 128, 0],
		TIPTCTags::ObjectPreviewFileFormat => [TIPTCRecords::Application, 200, 'ObjectPreviewFileFormat', self::TYPE_UINT16, null, null, 0],
		TIPTCTags::ObjectPreviewFileVersion => [TIPTCRecords::Application, 201, 'ObjectPreviewFileVersion', self::TYPE_UINT16, null, null, 0],
		TIPTCTags::ObjectPreviewData => [TIPTCRecords::Application, 202, 'ObjectPreviewData', self::TYPE_UNDEF, 0, 256000, 0],
		TIPTCTags::Prefs => [TIPTCRecords::Application, 221, 'Prefs', self::TYPE_STRING, 0, 64, 0],
		TIPTCTags::ClassifyState => [TIPTCRecords::Application, 225, 'ClassifyState', self::TYPE_STRING, 0, 64, 0],
		TIPTCTags::SimilarityIndex => [TIPTCRecords::Application, 228, 'SimilarityIndex', self::TYPE_STRING, 0, 32, 0],
		TIPTCTags::DocumentNotes => [TIPTCRecords::Application, 230, 'DocumentNotes', self::TYPE_STRING, 0, 1024, self::PROP_GRAPHICCHAR | self::PROP_SPACE | self::PROP_CRLF],
		TIPTCTags::DocumentHistory => [TIPTCRecords::Application, 231, 'DocumentHistory', self::TYPE_STRING, 0, 256, self::PROP_GRAPHICCHAR | self::PROP_SPACE | self::PROP_CRLF],
		TIPTCTags::ExifCameraInfo => [TIPTCRecords::Application, 232, 'ExifCameraInfo', self::TYPE_UNDEF, 0, 4096, 0],
		TIPTCTags::CatalogSets => [TIPTCRecords::Application, 255, 'CatalogSets', self::TYPE_STRING, 0, 256, self::PROP_REPEATABLE],

		// IPTC NewsPhoto Tags #3
		TIPTCTags::NewsPhotoVersion => [TIPTCRecords::NewsPhoto, 0, 'NewsPhotoVersion', self::TYPE_UINT16, null, null, self::PROP_MANDATORY],
		TIPTCTags::IPTCPictureNumber => [TIPTCRecords::NewsPhoto, 10, 'IPTCPictureNumber', self::TYPE_STRING, 16, null, 0],
		TIPTCTags::IPTCImageWidth => [TIPTCRecords::NewsPhoto, 20, 'IPTCImageWidth', self::TYPE_UINT16, null, null, 0],
		TIPTCTags::IPTCImageHeight => [TIPTCRecords::NewsPhoto, 30, 'IPTCImageHeight', self::TYPE_UINT16, null, null, 0],
		TIPTCTags::IPTCPixelWidth => [TIPTCRecords::NewsPhoto, 40, 'IPTCPixelWidth', self::TYPE_UINT16, null, null, 0],
		TIPTCTags::IPTCPixelHeight => [TIPTCRecords::NewsPhoto, 50, 'IPTCPixelHeight', self::TYPE_UINT16, null, null, 0],
		TIPTCTags::SupplementalType => [TIPTCRecords::NewsPhoto, 55, 'SupplementalType', self::TYPE_UINT8, null, null, 0],
		TIPTCTags::ColorRepresentation => [TIPTCRecords::NewsPhoto, 60, 'ColorRepresentation', self::TYPE_UINT16, null, null, 0],
		TIPTCTags::InterchangeColorSpace => [TIPTCRecords::NewsPhoto, 64, 'InterchangeColorSpace', self::TYPE_UINT8, null, null, 0],
		TIPTCTags::ColorSequence => [TIPTCRecords::NewsPhoto, 65, 'ColorSequence', self::TYPE_UINT8, null, null, 0],
		TIPTCTags::ICC_Profile => [TIPTCRecords::NewsPhoto, 66, 'ICC_Profile', self::TYPE_UNDEF, 0, 512000, 0],
		TIPTCTags::ColorCalibrationMatrix => [TIPTCRecords::NewsPhoto, 70, 'ColorCalibrationMatrix', self::TYPE_UNDEF, null, null, 0],
		TIPTCTags::LookupTable => [TIPTCRecords::NewsPhoto, 80, 'LookupTable', self::TYPE_UNDEF, 0, 131072, 0],
		TIPTCTags::NumIndexEntries => [TIPTCRecords::NewsPhoto, 84, 'NumIndexEntries', self::TYPE_UINT16, null, null, 0],
		TIPTCTags::ColorPalette => [TIPTCRecords::NewsPhoto, 85, 'ColorPalette', self::TYPE_UNDEF, 0, 524288, 0],
		TIPTCTags::IPTCBitsPerSample => [TIPTCRecords::NewsPhoto, 86, 'IPTCBitsPerSample', self::TYPE_UINT8, null, null, 0],
		TIPTCTags::SampleStructure => [TIPTCRecords::NewsPhoto, 90, 'SampleStructure', self::TYPE_UINT8, null, null, 0],
		TIPTCTags::ScanningDirection => [TIPTCRecords::NewsPhoto, 100, 'ScanningDirection', self::TYPE_UINT8, null, null, 0],
		TIPTCTags::IPTCImageRotation => [TIPTCRecords::NewsPhoto, 102, 'IPTCImageRotation', self::TYPE_UINT8, null, null, 0],
		TIPTCTags::DataCompressionMethod => [TIPTCRecords::NewsPhoto, 110, 'DataCompressionMethod', self::TYPE_UINT32, null, null, 0],
		TIPTCTags::QuantizationMethod => [TIPTCRecords::NewsPhoto, 120, 'QuantizationMethod', self::TYPE_UINT8, null, null, 0],
		TIPTCTags::EndPoints => [TIPTCRecords::NewsPhoto, 125, 'EndPoints', self::TYPE_UNDEF, 0, -1, 0],
		TIPTCTags::ExcursionTolerance => [TIPTCRecords::NewsPhoto, 130, 'ExcursionTolerance', self::TYPE_UINT8, null, null, 0],
		TIPTCTags::BitsPerComponent => [TIPTCRecords::NewsPhoto, 135, 'BitsPerComponent', self::TYPE_UINT8, null, null, 0],
		TIPTCTags::MaximumDensityRange => [TIPTCRecords::NewsPhoto, 140, 'MaximumDensityRange', self::TYPE_UINT16, null, null, 0],
		TIPTCTags::GammaCompensatedValue => [TIPTCRecords::NewsPhoto, 145, 'GammaCompensatedValue', self::TYPE_UINT16, null, null, 0],

		// IPTC PreObjectData Tags #7
		TIPTCTags::SizeMode => [TIPTCRecords::PreObjectData, 10, 'SizeMode', self::TYPE_UINT8, null, null, 0],
		TIPTCTags::MaxSubfileSize => [TIPTCRecords::PreObjectData, 20, 'MaxSubfileSize', self::TYPE_UINT32, null, null, self::PROP_UP_TO_SIZE],
		TIPTCTags::ObjectSizeAnnounced => [TIPTCRecords::PreObjectData, 90, 'ObjectSizeAnnounced', self::TYPE_UINT32, null, null, self::PROP_UP_TO_SIZE],
		TIPTCTags::MaximumObjectSize => [TIPTCRecords::PreObjectData, 95, 'MaximumObjectSize', self::TYPE_UINT32, null, null, self::PROP_UP_TO_SIZE],

		// IPTC ObjectData Tags #8
		TIPTCTags::SubFile => [TIPTCRecords::ObjectData, 10, 'SubFile', self::TYPE_UNDEF, null, null, self::PROP_REPEATABLE],

		// IPTC PostObjectData Tags #9
		TIPTCTags::ConfirmedObjectSize => [TIPTCRecords::PostObjectData, 10, 'ConfirmedObjectSize', self::TYPE_UINT32, null, null, self::PROP_UP_TO_SIZE],
	];

	/** @var array<string, string> Alternative tag names mapped to their tag id. */
	public const ALT_TAGS = [
		'Author' => '2#080',
		'AuthorTitle' => '2#085',
		'Copyright' => '2#116',
		'Description' => '2#120',
		'CreationDate' => '2#055',
		'CreationTime' => '2#060',
		'Software' => '2#065',
	];

	public const IPTC_TAG_MARKER = "\x1C";

	/**
	 * Formats a Unix timestamp as an IPTC date ("CCYYMMDD").
	 * @param ?int $unixtime The timestamp, or null for the current date.
	 * @return string The IPTC date.
	 */
	public static function formatIPTCDate(?int $unixtime = null): string
	{
		return date('Ymd', $unixtime ?? time());
	}

	/**
	 * Formats a Unix timestamp as an IPTC time ("HHMMSS±HHMM").
	 * @param ?int $unixtime The timestamp, or null for the current time.
	 * @return string The IPTC time.
	 */
	public static function formatIPTCTime(?int $unixtime = null): string
	{
		return date('HisO', $unixtime ?? time());
	}

	/**
	 * Formats a record and dataset number as a `record#dataset` tag id.
	 * @param int|string $record The record number.
	 * @param int|string $tagid The dataset number.
	 * @return string The tag id, the dataset zero-padded to three digits.
	 */
	public static function formatTag(string|int $record, string|int $tagid): string
	{
		return $record . '#' . str_pad((string) $tagid, 3, '0', STR_PAD_LEFT);
	}

	/**
	 * Parses an IPTC block and returns a populated instance on success.
	 * @param mixed &$iptc_block The data, a stream, or [source, length, offset].
	 * @param ?string $charset The fallback charset; null uses the application globalization or 'ASCII'.
	 * @throws TIOException When a stream fails, or ends before the stated length, or holds,
	 *   or is stated to hold, more than the {@see TImageFile::getMaxFileSize() file ceiling}.
	 * @return false|TIPTC The parsed metadata, or false on failure.
	 */
	public static function parse(mixed &$iptc_block, ?string $charset = null): false|TIPTC
	{
		$iptc = Prado::createComponent(static::class);
		if ($iptc->read($iptc_block, $charset)) {
			return $iptc;
		}
		return false;
	}

	/**
	 * Parses an IPTC block, including a Photoshop-embedded one (alias of {@see parse()}).
	 * @param mixed $iptc_block The data, stream, or [source, length, offset].
	 * @param ?string $charset The fallback charset; null uses the application globalization or 'ASCII'.
	 * @return false|TIPTC The parsed metadata, or false on failure.
	 */
	public static function iptcparse(mixed $iptc_block, ?string $charset = null): false|TIPTC
	{
		return self::parse($iptc_block, $charset);
	}

	/**
	 * Builds a map of tag names to tag ids.
	 * @param bool $lower Lower-case the name keys. Default true.
	 * @param bool $altTags Include the alternative names. Default true.
	 * @return array<string, string> Tag names to tag ids.
	 */
	public static function getIPTCTagKeys(bool $lower = true, bool $altTags = true): array
	{
		static $namesToKey = [];

		$lk = $lower ? 1 : 0;
		$ak = $altTags ? 1 : 0;
		if (!isset($namesToKey[$lk][$ak])) {
			$map = [];
			foreach (self::TAG_MAP as $id => $data) {
				$name = $lower ? strtolower($data[self::TAG_KEY]) : $data[self::TAG_KEY];
				$map[$name] = $id;
			}
			if ($altTags) {
				foreach (self::ALT_TAGS as $name => $id) {
					$map[$lower ? strtolower($name) : $name] = $id;
				}
			}
			$namesToKey[$lk][$ak] = $map;
		}
		return $namesToKey[$lk][$ak];
	}

	/**
	 * Resolves a tag id or tag name to a canonical `record#dataset` tag id (the dataset
	 * zero-padded to three digits, such as `2#025`).  The arguments accept several forms:
	 *
	 * | Call                            | Result  | Form                                                  |
	 * |---------------------------------|---------|-------------------------------------------------------|
	 * | `mapToIPTCTagId('Keywords')`    | `2#025` | tag name (case-insensitive)                           |
	 * | `mapToIPTCTagId('Description')` | `2#120` | alternative tag name                                  |
	 * | `mapToIPTCTagId('2#025')`       | `2#025` | canonical id (returned as-is)                         |
	 * | `mapToIPTCTagId('2#25')`        | `2#025` | id with an unpadded dataset (normalized)              |
	 * | `mapToIPTCTagId(2, 25)`         | `2#025` | record number and dataset number                      |
	 * | `mapToIPTCTagId('2', '25')`     | `2#025` | record and dataset as numeric strings                 |
	 * | `mapToIPTCTagId(537)`           | `2#025` | one number packing `(record << 8) \| dataset`         |
	 * | `mapToIPTCTagId(0x0219)`        | `2#025` | the same packed number in hexadecimal                 |
	 * | `mapToIPTCTagId(null)`          | `null`  | a null tag                                            |
	 * | `mapToIPTCTagId(2)`             | `null`  | a bare record number is ambiguous                     |
	 * | `mapToIPTCTagId('NotATag')`     | `null`  | an unknown name or malformed id                       |
	 *
	 * @param null|int|string $tag A tag name, a canonical or unpadded `record#dataset` id, a
	 *   record number (paired with $tag2), or one number packing `(record << 8) | dataset`.
	 * @param null|int|string $tag2 The dataset number when $tag is a record number; null otherwise.
	 * @return ?string The canonical `record#dataset` tag id, or null when invalid.
	 */
	public static function mapToIPTCTagId(null|int|string $tag, null|int|string $tag2 = null): ?string
	{
		if (is_numeric($tag)) {
			$tag = (int) $tag;
			if ($tag > 0xFF && $tag2 === null) {
				return self::formatTag($tag >> 8, $tag & 0xFF);
			}
			if ($tag2 !== null) {
				return self::formatTag($tag, $tag2);
			}
			return null;
		}
		if ($tag === null) {
			return null;
		}
		$tagKeys = self::getIPTCTagKeys(true);
		$tag = strtolower($tag);
		if (array_key_exists($tag, $tagKeys)) {
			return $tagKeys[$tag];
		}
		if (!preg_match(self::TAGID_REGEX, $tag, $matches)) {
			return null;
		}
		if (strlen($matches[2]) === 3) {
			return $tag;
		}
		return self::formatTag($matches[1], $matches[2]);
	}

	/**
	 * Resolves the key a dataset is asked for by to its tag id.  A key is a tag name, a
	 * tag id or a whole number: anything else -- a fraction, a list, an object, a truth
	 * value -- names no dataset, and is answered so and not handed on to be converted.
	 * @param mixed $key The key.
	 * @return ?string The canonical `record#dataset` tag id, or null when it names none.
	 */
	protected static function keyToTagId(mixed $key): ?string
	{
		return is_int($key) || is_string($key) ? self::mapToIPTCTagId($key) : null;
	}

	/**
	 * Resolves a tag id or tag name to its canonical tag name.
	 * @param string $tag The tag id or tag name.
	 * @return ?string The tag name, or null when invalid.
	 */
	public static function mapToIPTCTagName(string $tag): ?string
	{
		if (array_key_exists($tag, self::TAG_MAP)) {
			return self::TAG_MAP[$tag][self::TAG_KEY];
		}
		if (preg_match(self::TAGID_REGEX, $tag, $matches)) {
			$tag = self::formatTag($matches[1], $matches[2]);
			return self::TAG_MAP[$tag][self::TAG_KEY] ?? null;
		}
		$names = self::getIPTCTagKeys(true);
		$id = $names[strtolower($tag)] ?? null;
		return $id === null ? null : (self::TAG_MAP[$id][self::TAG_KEY] ?? null);
	}

	/**
	 * Computes the EnvelopeNumber from the service id and date sent (crc32 mod 1e8).
	 * @param string $serviceId The service identifier.
	 * @param string $dateSent The IPTC date sent.
	 * @return string The eight-digit envelope number.
	 */
	public static function computeEnvelopeNumber(string $serviceId, string $dateSent): string
	{
		return str_pad((string) (crc32($serviceId . $dateSent) % 100000000), 8, '0', STR_PAD_LEFT);
	}

	/**
	 * Resolves the fallback charset from the application globalization, else 'ASCII'.
	 * @return string The charset name.
	 */
	protected static function defaultCharset(): string
	{
		$app = Prado::getApplication();
		if ($app !== null && ($globalization = $app->getGlobalization()) !== null) {
			return $globalization->getCharset();
		}
		return 'ASCII';
	}

	/**
	 * Seeds the CodedCharacterSet unless the encoding is empty.
	 * @param string $encoding The default encoding. Default 'UTF-8'.
	 */
	public function __construct(string $encoding = 'UTF-8')
	{
		parent::__construct();
		if ($encoding !== '') {
			$this[TIPTCTags::CodedCharacterSet] = $encoding;
		}
	}

	/**
	 * Reads IPTC datasets from a block, decoding any Photoshop 8BIM wrapper first.  A
	 * {@see StreamInterface} source (or a PHP stream resource, wrapped without taking
	 * ownership) is read over the [source, length, offset] region only (a null length reads
	 * to the end), and a stated length exactly.  A seekable stream is read non-destructively:
	 * its position is restored afterward, so an inline block (such as the IPTC segment within
	 * a JPEG) is read without disturbing the surrounding parse.
	 * @param mixed &$iptc_block The data, stream, or [source, length, offset].
	 * @param ?string $charset The fallback charset; null uses the application globalization or 'ASCII'.
	 * @throws TInvalidDataTypeException When the source is a resource that is not a stream.
	 * @throws TIOException When the stream fails, or ends before the stated length, or holds,
	 *   or is stated to hold, more than the {@see TImageFile::getMaxFileSize() file ceiling}.
	 * @return bool Whether the block parsed successfully.
	 */
	public function read(mixed &$iptc_block, ?string $charset = null): bool
	{
		$size = null;
		$offset = null;
		if (is_array($iptc_block)) {
			$offset = $iptc_block[2] ?? $iptc_block['offset'] ?? null;
			$size = $iptc_block[1] ?? $iptc_block['length'] ?? null;
			$iptc_block = $iptc_block[0] ?? $iptc_block['source'] ?? null;
		}
		$position = max(0, (int) ($offset ?? 0));
		$source = $iptc_block;
		if (is_resource($source)) {
			if (!static::isStreamResource($source)) {
				throw new TInvalidDataTypeException('streamio_source_invalid', get_debug_type($source));
			}
			$source = TStream::fromResource($source, false);   // wrapped without taking ownership
		}
		if ($source instanceof StreamInterface) {
			$iptc_block = static::guardStream(static function () use ($source, $size, $offset, $position): string {
				$io = new TSourceReader($source);
				$restore = $io->isSeekable() ? $io->tell() : null;
				// Read only the [offset, length] region; a null length reads the remainder.
				// Without an explicit offset the window starts where the source already is, so
				// an inline segment reads from where the surrounding parse left off.
				$start = $offset === null ? ($restore ?? 0) : $position;
				if ($restore !== null && $start !== $restore) {
					$io->seek($start);
				}
				// A stated length is read exactly: a source that ends before it is not the
				// block it was said to be.
				try {
					if ($size === null) {
						return static::boundedBytes($source);
					}
					TImageFile::assertFileSize((int) $size);
					return $io->readBytes((int) $size);
				} finally {
					if ($restore !== null) {
						$io->seek($restore);   // an inline read leaves the surrounding parse position intact
					}
				}
			});
			$position = 0;
		}
		// With no character set given, and until the block declares one, the text is in
		// whatever its writer used: it is read by what it turns out to be.
		$this->_charsetUndeclared = $charset === null;
		$charset ??= self::defaultCharset();

		if (!is_string($iptc_block)) {
			return false;
		}
		if ($size === null) {
			$size = strlen($iptc_block) - $position;
		}
		if (($psLength = TPhotoshop8BIM::iptcDecode($iptc_block)) !== false && $psLength !== null) {
			$size = $psLength;
			$position = 0;
		}

		$length = strlen($iptc_block);
		$start = $position;
		$read = function (int $count) use (&$iptc_block, &$position, $length): string|false {
			if ($position >= $length) {
				return false;
			}
			$d = substr($iptc_block, $position, $count);
			$position += strlen($d);
			return $d;
		};
		$end = $position + max(0, (int) $size);

		$this->clear();
		$this->_converts = static::canConvert();
		$first = true;
		// A repeatable dataset is gathered here and added once, when the walk ends: adding
		// each value as it is met would filter and copy every earlier one again, which is
		// quadratic in a block that repeats one dataset thousands of times.
		$repeated = [];
		$count = 0;
		$last = null;
		$loose = 0;
		$grown = 0;
		while ($position < $end) {
			if ($read(1) !== self::IPTC_TAG_MARKER) {
				if ($first) {
					return false;
				}
				// Trailing even-length padding after the last dataset; anything else there
				// is counted, since nothing reads it.
				$loose += strlen(trim(substr($iptc_block, $position - 1, $end - $position + 1), "\0"));
				break;
			}
			$first = false;
			// The record, the dataset and the two bytes of its length: four bytes, and a
			// block that ends before them holds no dataset here.
			if (($header = $read(4)) === false || strlen($header) !== 4) {
				return false;
			}
			$record = ord($header[0]);
			$tagid = ord($header[1]);
			$data = substr($header, 2);
			$len = unpack('n', $data)[1];
			if ($len <= 0x8000 + self::MaxLengthOctets && $len >= 0x8000) {
				// The extended form: the other fifteen bits say how many bytes state the
				// length, and none state a length of none.  Read as a plain length, a
				// caption whose length was stated in two bytes swallowed every dataset after
				// it.  A count past what any length takes is a plain length a writer put
				// past 32,767, as it was read before.
				$len = self::readExtendedLength($read, $len & 0x7FFF, $length);
				if ($len === null) {
					return false;
				}
			}
			$value = $len === 0 ? '' : $read($len);
			if ($value === false) {
				return false;
			}

			$tag = self::formatTag($record, $tagid);
			if (!TImageFile::allowsPartCount(++$count, $length)) {
				return false;
			}
			if (!array_key_exists($tag, self::TAG_MAP)) {
				if (($record < self::FirstRecord || $record > self::LastRecord) && !in_array($record, static::VendorRecords, true)) {
					return false;   // no such record: these are not datasets
				}
				// A dataset this class has no definition for is kept as the bytes it is,
				// after the dataset it followed: one of them does not make the block
				// unreadable, and a block that reads as absent is a block that is dropped.
				$this->_unknown[] = [$last, self::datasetBinary($record, $tagid, (string) $value)];
				continue;
			}
			$last = $tag;
			$bytes = (string) $value;
			$value = $this->decodeValue($tag, $bytes, $record, $tagid, $charset);
			// Text read in a set of one byte a character is longer as the UTF-8 it is held
			// as, and is held, encoded and read back again in that length by a write: what
			// it grows by is paid for, beside the bytes of the block, before it is kept.
			if (is_string($value) && strlen($value) > strlen($bytes)) {
				$grown += strlen($value) - strlen($bytes);
				if (!TImageFile::allowsCost($grown * static::BudgetBytesPerGrownByte, $length)) {
					return false;
				}
			}

			// Held as it was read, and not as a caller's value is taken: cut to the length
			// the dataset allows and filtered to the characters it takes, a caption of
			// three thousand bytes was two thousand after the first edit of anything else.
			if (self::TAG_MAP[$tag][self::PROPERTY_KEY] & self::PROP_REPEATABLE) {
				$repeated[$tag][] = $value;
				$this->_d[$tag] = [];   // holds the dataset's place in the order of the file
			} elseif (!$this->contains($tag)) {
				$this->_d[$tag] = $value;
				if (is_int($value) && !self::fitsNumber($tag, strlen($bytes))) {
					$this->_misfit[$tag] = $bytes;
				}
			} else {
				$loose += 5 + strlen($bytes);   // the first of a dataset that has one value is the one that is read
			}
		}
		foreach ($repeated as $tag => $values) {
			$this->_d[$tag] = $values;
		}
		// The bytes of text that was not converted are the text of the set the block
		// declares in the end, wherever in the block it says so.
		$under = $this->declaredName();
		foreach ($this->_unconverted as $tag => $texts) {
			foreach ($texts as $index => [$text, $bytes]) {
				$texts[$index] = [$text, $bytes, $under];
			}
			$this->_unconverted[$tag] = self::sortHeld($texts);
		}
		$this->_loose = $loose;
		$this->_asRead = true;
		$this->_raw = substr($iptc_block, $start, $end - $start);
		return true;
	}

	/**
	 * Reads the length of a dataset of the extended form: as many bytes as the two bytes
	 * of its length said, the number they spell big-endian.  A number past what the block
	 * holds stands for the rest of it, as a plain length past the end of the block does.
	 * @param \Closure $read Reads that many bytes of the block, or answers false at its end.
	 * @param int $octets How many bytes state the length, 0 to {@see MaxLengthOctets}: none
	 *   state a length of none.
	 * @param int $held The length of the block.
	 * @return ?int The length, or null where the block ends before the bytes that state it.
	 */
	protected static function readExtendedLength(\Closure $read, int $octets, int $held): ?int
	{
		if ($octets === 0) {
			return 0;
		}
		$bytes = $read($octets);
		if ($bytes === false || strlen($bytes) !== $octets) {
			return null;
		}
		$bytes = ltrim($bytes, "\0");
		return strlen($bytes) > 7 ? $held : min($held, unpack('J', str_pad($bytes, 8, "\0", STR_PAD_LEFT))[1]);
	}

	/**
	 * Tells whether a numeric dataset was stored in as many bytes as its number has: the
	 * three numeric types are named by their sizes, 1, 2 and 4, and the sizes of the
	 * object data IIM allows in up to four ({@see PROP_UP_TO_SIZE}).
	 * @param string $tag The canonical tag id of a numeric dataset.
	 * @param int $length The bytes it was stored in.
	 * @return bool Whether they are a number of its type.
	 */
	protected static function fitsNumber(string $tag, int $length): bool
	{
		$size = self::TAG_MAP[$tag][self::TYPE_KEY];
		return self::TAG_MAP[$tag][self::PROPERTY_KEY] & self::PROP_UP_TO_SIZE ? $length >= 1 && $length <= $size : $length === $size;
	}

	/**
	 * Decodes a raw dataset value to its typed form, converting charsets for strings.
	 * @param string $tag The canonical tag id.
	 * @param string $value The raw value bytes.
	 * @param int $record The record number.
	 * @param int $tagid The dataset number.
	 * @param string &$charset The active charset, updated when a CodedCharacterSet is read.
	 * @return int|string The decoded value.
	 */
	private function decodeValue(string $tag, string $value, int $record, int $tagid, string &$charset): int|string
	{
		$metaType = self::TAG_MAP[$tag][self::TYPE_KEY];
		if ($metaType === self::TYPE_UINT8) {
			return ord($value[0] ?? "\0");
		}
		// A numeric dataset shorter than its type reads as the big-endian number its bytes
		// spell, so a truncated one is a small value rather than an out-of-range offset.
		if ($metaType === self::TYPE_UINT16) {
			$value = str_pad($value, 2, "\0", STR_PAD_LEFT);
			return (ord($value[0]) << 8) | ord($value[1]);
		}
		if ($metaType === self::TYPE_UINT32) {
			$value = str_pad($value, 4, "\0", STR_PAD_LEFT);
			return (ord($value[0]) << 24) | (ord($value[1]) << 16) | (ord($value[2]) << 8) | ord($value[3]);
		}
		if ($record === 1 && $tagid === 90) { // CodedCharacterSet
			$name = static::decodeEscapeCharset($value);
			if ($name === null) {
				// A designation this library cannot name is kept verbatim, so a rewrite does
				// not lose it, and the text that follows stays in the fallback charset.
				return $value;
			}
			$this->_charsetUndeclared = false;
			$this->_declared ??= [$name, $value];
			return $charset = $name;
		}
		if ($record > 1 && $metaType === self::TYPE_STRING) {
			return $this->decodeText($tag, $value, $this->_charsetUndeclared ? null : $charset);
		}
		return $value;
	}

	/**
	 * Reads the text of a dataset as UTF-8, which is what text is held as.  A block that
	 * declares one set and holds another leaves bytes that are not: read then as
	 * undeclared text is, where held as they were the first edit wrote the by-line, the
	 * copyright and the caption empty.
	 *
	 * Where there is nothing to convert with, text beyond ASCII in any set but UTF-8 is
	 * held as what its bytes spell in another set, and that is not what it says.  The
	 * bytes are noted, so that a write of the set puts them back and not the misreading
	 * of them.  So are they where the conversion from the set the block declares fails:
	 * an iconv that converts Latin-1 need not know every set -- the one of macOS and the
	 * one of musl know neither CSN 369103 nor JIS X 0201 -- and whether it is the set the
	 * iconv lacks or the bytes that are not of the set, the reading of last resort is not
	 * shown to be what they say, so that an edit wrote the misreading as UTF-8 under a
	 * declaration that said so.  A conversion that hands back the bytes it was given
	 * beyond ASCII was not made, whatever they read as.
	 * @param string $tag The canonical tag id.
	 * @param string $value The value bytes.
	 * @param ?string $charset The character set they are declared to be in, or null
	 *   where the block names none.
	 * @return string The text.
	 */
	private function decodeText(string $tag, string $value, ?string $charset): string
	{
		$declared = $charset !== null && strcasecmp($charset, 'UTF-8') !== 0;
		if ($charset !== null) {
			$text = static::convertText($value, $charset, true);
			if (preg_match('//u', $text) === 1) {
				if ($declared && ($text === $value || !$this->_converts) && preg_match('/[\x80-\xFF]/', $value) === 1) {
					$this->_unconverted[$tag][] = [$text, $value, null];
				}
				return $text;
			}
		}
		$text = static::decodeUndeclared($value);
		if (($declared || !$this->_converts) && $text !== $value && !static::readsAsLatin1($value, $charset)) {
			$this->_unconverted[$tag][] = [$text, $value, null];
		}
		return $text;
	}

	/**
	 * Tells whether bytes read by the reading of last resort -- each byte a character of
	 * Latin-1 -- were read as what they are, and so converted after all: where the set
	 * they are in is Latin-1, or is Windows-1252 and none of them is one of the bytes the
	 * two sets differ in.  The set is the one the block declares, or the one text that
	 * declares nothing (or declares UTF-8 and is not UTF-8) is taken to be in.
	 * @param string $value The value bytes.
	 * @param ?string $charset The character set they are declared to be in, or null
	 *   where the block names none.
	 * @return bool Whether the text they were read as is the text they hold.
	 */
	protected static function readsAsLatin1(string $value, ?string $charset): bool
	{
		$set = strtoupper($charset === null || strcasecmp($charset, 'UTF-8') === 0 ? static::guessedCharset() : $charset);
		return in_array($set, self::Latin1Names, true)
			|| (in_array($set, self::Windows1252Names, true) && preg_match('/[\x80-\x9F]/', $value) !== 1);
	}

	/**
	 * Names the character set text that declares none is taken to be in when it is not
	 * UTF-8: the fallback character set -- or, where that is the ASCII or the UTF-8 such
	 * bytes cannot be, Windows-1252.
	 * @return string The name.
	 */
	protected static function guessedCharset(): string
	{
		$fallback = static::defaultCharset();
		// ASCII cannot hold these bytes and they are not UTF-8, so neither is what they are in.
		return in_array(strtoupper($fallback), ['ASCII', 'US-ASCII', 'UTF-8'], true) ? self::UndeclaredCharset : $fallback;
	}

	/**
	 * Indicates whether text can be converted from one character set to another here:
	 * whether there is an iconv, and one that converts.
	 * @return bool Whether a conversion is to be had.
	 */
	protected static function canConvert(): bool
	{
		return static::convertText("\xC3\xA9", 'ISO-8859-1', false) === "\xE9";
	}

	/**
	 * Answers the character set the set declares, where that is one this library can
	 * name: the one its text is written in.
	 * @return ?string The name, or null where the set declares none it can be written by.
	 */
	private function declaredName(): ?string
	{
		$declared = $this->_d[TIPTCTags::CodedCharacterSet] ?? null;
		return $declared === null || static::encodeEscapeCharset((string) $declared) === null ? null : (string) $declared;
	}

	/**
	 * Lists the text the set holds that was read with nothing to convert it by and is
	 * still the text it was read as.
	 * @param bool $every Whether to list all of it, and not only what was read under
	 *   the character set the set declares now.
	 * @return array<string, array<int, string>> The bytes each was read in, by tag id and
	 *   by its place among the values of its dataset.
	 */
	private function findUnconverted(bool $every = false): array
	{
		$found = [];
		$under = $this->declaredName();
		foreach ($this->_unconverted as $id => $texts) {
			foreach ((array) ($this->_d[$id] ?? []) as $index => $value) {
				[, $bytes, $declared] = self::findHeld($texts, (string) $value) ?? [null, null, null];
				if ($bytes !== null && ($every || $declared === $under)) {
					$found[$id][$index] = $bytes;
				}
			}
		}
		return $found;
	}

	/**
	 * Finds the segments of the object preview that hold metadata of its own
	 * ({@see TImageFile::findPreviewMetadata()}): a preview in JPEG is a JPEG like any other.
	 * @param int $types The {@see PrivacyCategory} flags asked for.
	 * @return array<int, array{0: int, 1: int}> What was found, by the category, or the
	 *   preview under {@see TImageFile::PreviewNotCut}; none where there is no preview, or
	 *   it is not a JPEG.
	 */
	protected function findPreviewMetadata(int $types): array
	{
		$preview = $this->_d[TIPTCTags::ObjectPreviewData] ?? null;
		return is_string($preview) ? static::ImageClass::findPreviewMetadata($preview, $types) : [];
	}

	/**
	 * Sorts text held as the bytes it was read in by the text, one entry for each text:
	 * the last of those given for it, as a table keyed by the text would keep it.
	 * @param array<int, array{0: string, 1: string, 2: ?string}> $held The entries.
	 * @return array<int, array{0: string, 1: string, 2: ?string}> The entries, sorted.
	 */
	private static function sortHeld(array $held): array
	{
		usort($held, static fn (array $a, array $b): int => strcmp($a[0], $b[0]));   // stable: of one text, the later stays later
		$sorted = [];
		$last = -1;
		foreach ($held as $entry) {
			if ($last >= 0 && $sorted[$last][0] === $entry[0]) {
				$sorted[$last] = $entry;
			} else {
				$sorted[++$last] = $entry;
			}
		}
		return $sorted;
	}

	/**
	 * Finds the entry of a text among text held as the bytes it was read in, by halving
	 * the list {@see sortHeld()} sorted.
	 * @param array<int, array{0: string, 1: string, 2: ?string}> $held The sorted entries.
	 * @param string $text The text.
	 * @return ?array{0: string, 1: string, 2: ?string} The entry, or null where the text
	 *   is not held so.
	 */
	private static function findHeld(array $held, string $text): ?array
	{
		$low = 0;
		$high = count($held) - 1;
		while ($low <= $high) {
			$middle = ($low + $high) >> 1;
			$order = strcmp($held[$middle][0], $text);
			if ($order === 0) {
				return $held[$middle];
			}
			if ($order < 0) {
				$low = $middle + 1;
			} else {
				$high = $middle - 1;
			}
		}
		return null;
	}


	/**
	 * Decodes text whose block declares no character set.  The standard's default is
	 * seven-bit, so anything beyond ASCII is in a set the file does not name: text that
	 * is valid UTF-8 is taken as UTF-8, and anything else as the
	 * fallback character set — or, where that is the ASCII or the UTF-8 it cannot be, as
	 * Windows-1252, which is what software that declared nothing most often wrote.  Read
	 * as ASCII instead, such text failed to convert and was then lost to the first edit.
	 * It is how any text of a file that names no character set is read: {@see TFileInfo}
	 * reads the EXIF and Photoshop fields it gathers by it.
	 * @param string $value The value bytes.
	 * @return string The text as UTF-8.
	 */
	public static function decodeUndeclared(string $value): string
	{
		if (preg_match('//u', $value) === 1) {
			return $value;
		}
		$text = static::convertText($value, static::guessedCharset(), true);
		if (preg_match('//u', $text) === 1) {
			return $text;
		}
		// No conversion to be had (no iconv, or a byte the set leaves undefined): as
		// Latin-1, where every byte is a character.
		return preg_replace_callback(
			'/[\x80-\xFF]/',
			static fn (array $byte): string => chr(0xC0 | (ord($byte[0]) >> 6)) . chr(0x80 | (ord($byte[0]) & 0x3F)),
			$value,
		);
	}

	/**
	 * Indicates whether any text of the application records holds a byte beyond ASCII.
	 * @param array<string, array<int, string>> $held The text that is written as the bytes
	 *   it was read in, which is not asked about: {@see findUnconverted()}.
	 * @return bool Whether writing the set needs a character set to be declared.
	 */
	protected function holdsTextBeyondAscii(array $held = []): bool
	{
		foreach ($this->_d as $id => $values) {
			if (self::TAG_MAP[$id][self::TYPE_KEY] !== self::TYPE_STRING || str_starts_with($id, '1#')) {
				continue;
			}
			foreach ((array) $values as $index => $value) {
				if (!isset($held[$id][$index]) && preg_match('/[\x80-\xFF]/', (string) $value) === 1) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Works out where the set departs from IIM: the datasets it requires and lacks, and the
	 * record versions that stand where their record holds nothing.
	 * @return array<string, array{0: int, 1: string, 2: null|array|int|string}> For each dataset
	 *   out of line, by tag id: its {@see TConformanceCategory}, what is wrong, and the value
	 *   that corrects it -- null where the correction is to remove the dataset.
	 */
	private function departures(): array
	{
		$found = [];
		foreach ([TIPTCTags::EnvelopeRecordVersion => 4, TIPTCTags::FileFormat => 1, TIPTCTags::FileVersion => 4] as $id => $value) {
			if (!$this->contains($id)) {
				$found[$id] = [TConformanceCategory::Required, 'required and missing', $value];
			}
		}
		// What nothing in the file states: who sent it, when, and the number made of the two.
		$service = $this[TIPTCTags::ServiceIdentifier] ?? 'PRADO' . substr(Prado::getVersion(), 0, 5);
		$date = $this[TIPTCTags::DateSent] ?? self::formatIPTCDate();
		$invented = [
			TIPTCTags::ServiceIdentifier => $service,
			TIPTCTags::DateSent => $date,
			TIPTCTags::EnvelopeNumber => self::computeEnvelopeNumber($service, $date),
		];
		foreach ($invented as $id => $value) {
			if (!$this->contains($id)) {
				$found[$id] = [TConformanceCategory::Invented, 'required and missing', $value];
			}
		}
		foreach (['2#' => TIPTCTags::ApplicationRecordVersion, '3#' => TIPTCTags::NewsPhotoVersion] as $record => $version) {
			$used = count(array_filter($this->getKeys(), fn ($id) => strncmp($id, $record, 2) === 0 && $id !== $version)) > 0;
			if ($used && !$this->contains($version)) {
				$found[$version] = [TConformanceCategory::Required, 'required and missing', 4];
			} elseif (!$used && $this->contains($version)) {
				$found[$version] = [TConformanceCategory::Structure, 'a record version with no dataset in its record', null];
			}
		}
		// Text a file held that is longer than its dataset allows, or holds characters the
		// dataset does not take: read as it is, and fitted only when that is asked for.
		foreach (array_keys($this->_d) as $id) {
			$fitted = $this->fitDataset((string) $id);
			if ($fitted !== null) {
				$found[$id] = [TConformanceCategory::Type, 'longer than the dataset allows, or holds characters it does not take', $fitted];
			}
		}
		return $found;
	}

	/**
	 * Fits the text of a dataset to its definition: no longer than it allows, and of the
	 * characters it takes.
	 * @param string $id The tag id of a dataset the set holds.
	 * @return null|array|string The text as its definition would have it, or null where
	 *   the dataset holds no text or its text already is so.
	 */
	private function fitDataset(string $id): null|array|string
	{
		$property = self::TAG_MAP[$id][self::PROPERTY_KEY];
		if (self::TAG_MAP[$id][self::TYPE_KEY] !== self::TYPE_STRING || ($property & (self::PROP_DATE | self::PROP_TIME))) {
			return null;
		}
		$value = $this->_d[$id];
		$fit = fn ($text) => $this->filterString((string) $text, $property, self::TAG_MAP[$id][self::MIN_KEY], self::TAG_MAP[$id][self::MAX_KEY]);
		$fitted = is_array($value) ? array_map($fit, $value) : $fit($value);
		return $fitted === $value ? null : $fitted;
	}

	/**
	 * Lists the datasets a scrub keeps that hold more than their definition allows.  One
	 * is kept for what it says of the picture -- a kind of audio in two characters, an
	 * orientation in one -- and so is held to that: read as it lies, it holds whatever was
	 * put there under its number.
	 *
	 * Text is fitted to the length and the characters of its dataset, and a reference to
	 * an object type or attribute to {@see fitReference() the form of one}.  A number read from
	 * a value that is not the size of a number is no number, whatever its first bytes
	 * spell; a character set designation is the escape sequences this library knows, and
	 * a colour profile is a profile: each of those is held or is not, and one that is not
	 * goes whole.
	 * @return array<string, null|array|string> What each is fitted to, by tag id: null
	 *   where the dataset is removed.
	 */
	protected function findOverfullDatasets(): array
	{
		$found = [];
		foreach (self::KeptDatasets as $id) {
			if (!array_key_exists($id, $this->_d)) {
				continue;
			}
			$value = $this->_d[$id];
			if (isset($this->_misfit[$id])) {
				$found[$id] = null;
			} elseif ($id === TIPTCTags::CodedCharacterSet) {
				// Read under a name: sound while the bytes read were designations and
				// nothing else.  Otherwise it is a name, or the designations themselves.
				if ($this->_declared !== null && $this->_declared[0] === $value) {
					if (!static::isEscapeCharset($this->_declared[1])) {
						$found[$id] = $value;
					}
				} elseif (static::encodeEscapeCharset((string) $value) === null && !static::isEscapeCharset((string) $value)) {
					$found[$id] = null;
				}
			} elseif ($id === TIPTCTags::ICC_Profile) {
				if (!self::holdsProfile((string) $value)) {
					$found[$id] = null;
				}
			} elseif (isset(self::ReferenceDatasets[$id])) {
				$fitted = $this->fitReference($id);
				if ($fitted !== $value) {
					$found[$id] = $fitted;
				}
			} elseif (($fitted = $this->fitDataset($id)) !== null) {
				$found[$id] = $fitted;
			}
		}
		return $found;
	}

	/**
	 * Tells whether the bytes of the color profile dataset (3:66) are in the form of a
	 * profile: as long as the header a profile opens with, signed as one, and of the
	 * length that header states.
	 * @param string $bytes The bytes of the dataset.
	 * @return bool Whether they are.
	 */
	private static function holdsProfile(string $bytes): bool
	{
		return strlen($bytes) >= 132 && substr($bytes, 36, 4) === 'acsp' && unpack('N', $bytes)[1] === strlen($bytes);
	}

	/**
	 * Reads the color profile the record set carries (3:66) as a profile, where the
	 * dataset is in the form of one and reads.  It is cleaned by category and held to
	 * what a profile is as a file's own is, wherever it lies: left alone, the maker of
	 * the device it was made for and the text a profiling tool was given stayed in a set a
	 * scrub had reported clean.
	 * @return ?TICCProfile The profile, or null where there is none to read.
	 */
	private function readProfileDataset(): ?TICCProfile
	{
		$value = (string) ($this->_d[TIPTCTags::ICC_Profile] ?? '');
		return self::holdsProfile($value) ? static::IccClass::parse($value) : null;
	}

	/**
	 * Fits a reference dataset to the form IIM gives it: a number of so many digits, a
	 * colon, and the name of that number.  The name may be in any language, so nothing
	 * tells one from whatever else was put after the colon: it is kept where it is the
	 * name IIM itself gives the number, and otherwise the number and its colon are what
	 * the dataset is kept for.
	 * @param string $id The tag id of one of the {@see ReferenceDatasets} the set holds.
	 * @return null|array|string What the dataset holds in that form: null where none of
	 *   it is a reference.
	 */
	private function fitReference(string $id): null|array|string
	{
		[$digits, $names] = self::ReferenceDatasets[$id];
		$fitted = [];
		foreach ((array) $this->_d[$id] as $value) {
			if (preg_match('/^(\d{' . $digits . '}):(.*)$/Ds', (string) $value, $parts) === 1) {
				$fitted[] = $parts[1] . ':' . (strcasecmp($names[$parts[1]] ?? '', $parts[2]) === 0 ? $parts[2] : '');
			}
		}
		if ($fitted === []) {
			return null;
		}
		return is_array($this->_d[$id]) ? $fitted : $fitted[0];
	}

	/**
	 * Reports where the set departs from IIM, changing nothing: the envelope datasets and
	 * record versions it requires and lacks, and a record version standing where its record
	 * holds no dataset.
	 * @param int $types The {@see TConformanceCategory} flags to report. Default {@see TConformanceCategory::All}.
	 * @return array<string, string> What is wrong, by tag id.
	 */
	public function validate(int $types = TConformanceCategory::All): array
	{
		$problems = [];
		foreach ($this->departures() as $id => [$category, $problem]) {
			if ($types & $category) {
				$problems[$id] = $problem;
			}
		}
		return $problems;
	}

	/**
	 * Corrects what {@see validate()} reports: adds the record versions and the file
	 * format, removes a record version whose record holds nothing, and -- only under
	 * {@see TConformanceCategory::Invented} -- stamps the envelope with a service identifier,
	 * today as the date sent, and the envelope number made of the two.
	 *
	 * {@see toBinary()} does all of it for a set built from nothing, which is being sent for
	 * the first time.  It does none of it for a set {@see read() read from bytes}: files in
	 * the wild rarely carry the envelope, and stamping one would add today's date and a
	 * number derived from it to a file that was only being rewritten.  Call this to
	 * complete such a set on purpose.
	 * @param int $types The {@see TConformanceCategory} flags to correct. Default {@see TConformanceCategory::Safe}.
	 * @return int The number of datasets added or removed.
	 */
	public function conform(int $types = TConformanceCategory::Safe): int
	{
		$corrected = 0;
		foreach ($this->departures() as $id => [$category, , $value]) {
			if (($types & $category) === 0) {
				continue;
			}
			if ($value === null) {
				unset($this[$id]);
			} else {
				$this[$id] = $value;
			}
			$corrected++;
		}
		return $corrected;
	}

	/**
	 * Serializes the datasets to an IPTC binary block.  A set built from nothing is
	 * {@see conform() completed} first and written in the order of its tag ids.  A set read
	 * from bytes is written as it stands: the very bytes that were read while no dataset
	 * has been added, changed or removed, and after that its datasets in the order the file
	 * had them, a repeated dataset's values together where the first of them stood.
	 * @param null|bool|string $charset The fallback charset, or a bool standing in for $photoshopEncode.
	 * @param bool $photoshopEncode Whether to wrap the result in a Photoshop 8BIM block (true for JPEG).
	 * @throws TIOException When a character set is named and cannot hold the text, or
	 *   when the set holds text that was read with no iconv extension to convert it and
	 *   can only be written whole by converting it.
	 * @return string The IPTC binary block.
	 */
	public function toBinary(null|bool|string $charset = null, bool $photoshopEncode = true): string
	{
		if (is_bool($charset)) {
			$photoshopEncode = $charset;
			$charset = null;
		}
		if ($this->_raw !== null) {
			return $photoshopEncode ? TPhotoshop8BIM::iptcEncode($this->_raw) : $this->_raw;
		}
		$free = $charset === null;
		$charset ??= self::defaultCharset();
		if (!$this->_asRead) {
			$this->conform(TConformanceCategory::All);
		}
		// The character set the text is written in is the one the set declares, where
		// that is one this library can name, and otherwise the one asked for.  Text that
		// cannot be written in it -- a character it does not hold, or no extension to
		// convert with -- is not written as the UTF-8 it is held as under a declaration
		// that says otherwise: the whole set is then written as UTF-8 and says so.  So is
		// text beyond ASCII in a set that declares nothing a reader could go by: written
		// without saying so, a reader takes it for Latin-1.  A caller that names a
		// character set for a set that declares none has chosen, and nothing is declared
		// for it; text that set cannot hold is refused.
		//
		// Text that was read with nothing to convert it by is not the text it is held
		// as, and is written as the bytes it was read in, under the declaration it was
		// read with.  It cannot follow the set into UTF-8, and a set that would have to go
		// there -- for text put beside it that its own character set cannot be shown to
		// hold -- is not written: as UTF-8, the misreading of it was all the file kept.
		$declared = $this->_d[TIPTCTags::CodedCharacterSet] ?? null;
		$escape = $declared === null ? null : static::encodeEscapeCharset((string) $declared);
		if ($escape !== null && $this->_declared !== null && $this->_declared[0] === $declared) {
			$escape = $this->_declared[1];
		}
		$target = $escape === null ? $charset : (string) $declared;
		$held = $this->findUnconverted();
		$text = $this->encodeDatasets($target, $held, $escape !== null && static::keepsAscii($escape));
		if ($text === null && $escape === null && !$free) {
			throw new TIOException('iptc_text_not_in_charset', $charset);
		}
		$unicode = $text === null || ($escape === null && $free && $this->holdsTextBeyondAscii($held));
		if ($unicode && $this->findUnconverted(true) !== []) {
			throw new TIOException('iptc_text_unconverted', $target);
		}
		if ($unicode) {
			$text = [];
			$escape = (string) static::encodeEscapeCharset('UTF-8');
		} elseif ($escape === null) {
			$escape = (string) $declared;   // a designation this library cannot name, over text it can write: as it was read
		}

		// The datasets read with no definition go back where they stood: after the dataset
		// each followed, or at the end when that one has since been removed.
		$unknown = ['' => '', "\0" => ''];
		foreach ($this->_unknown as [$after, $dataset]) {
			$slot = $after === null ? '' : (isset($this->_d[$after]) ? $after : "\0");
			$unknown[$slot] = ($unknown[$slot] ?? '') . $dataset;
		}
		$result = ($unicode && $declared === null ? self::datasetBinary(1, 90, $escape) : '') . $unknown[''];
		foreach ($this->toArray() as $id => $values) {
			$singleValue = (self::TAG_MAP[$id][self::PROPERTY_KEY] & self::PROP_REPEATABLE) === 0;
			foreach (is_array($values) ? $values : [$values] as $index => $value) {
				if ($id === TIPTCTags::CodedCharacterSet) {
					$result .= self::datasetBinary(1, 90, $escape);
				} elseif (isset($this->_misfit[$id])) {
					// A number held as the bytes it was read as, which spell more than one.
					$result .= self::datasetBinary(self::TAG_MAP[$id][self::RECORD_KEY], self::TAG_MAP[$id][self::TAGID_KEY], $this->_misfit[$id]);
				} else {
					$result .= self::tagBinary($id, $text[$id][$index] ?? $value, 'UTF-8');
				}
				if ($singleValue) {
					break;
				}
			}
			$result .= $unknown[$id] ?? '';
		}
		$result .= $unknown["\0"];
		return $photoshopEncode ? TPhotoshop8BIM::iptcEncode($result) : $result;
	}

	/**
	 * Indicates whether ext-iconv, which is suggested rather than required, is loaded.
	 * The framework's converter calls it unguarded, so without it text passes through
	 * unconverted, which is also what a failed conversion leaves.
	 * @return bool Whether charset conversion is available.
	 */
	protected static function hasIconv(): bool
	{
		return function_exists('iconv');
	}

	/**
	 * Answers the text of the application records as the bytes it has in a character set.
	 * @param string $charset The character set.
	 * @param array<string, array<int, string>> $held The bytes of the text that is
	 *   written as it was read, and so not asked of the character set.
	 * @param bool $keepsAscii Whether the designation the set is written under leaves
	 *   the seven bits ASCII ({@see keepsAscii()}).
	 * @return ?array<string, array<int, string>> The bytes of each text value, by tag id
	 *   and by its place among the values of its dataset, or null when any of them cannot
	 *   be written in that character set.
	 */
	protected function encodeDatasets(string $charset, array $held = [], bool $keepsAscii = false): ?array
	{
		$encoded = [];
		foreach ($this->_d as $id => $values) {
			if (self::TAG_MAP[$id][self::TYPE_KEY] !== self::TYPE_STRING || str_starts_with((string) $id, '1#')) {
				continue;
			}
			foreach (is_array($values) ? $values : [$values] as $index => $value) {
				$bytes = $held[$id][$index] ?? static::encodeText((string) $value, $charset, $keepsAscii);
				if ($bytes === null) {
					return null;
				}
				$encoded[$id][$index] = $bytes;
			}
		}
		return $encoded;
	}

	/**
	 * Answers text as the bytes it has in a character set, or null where it has none
	 * there.  The conversion is believed only when it reads back as the text it was given:
	 * a failed one hands back the UTF-8 it could not convert, as a missing extension
	 * does, and some put a character of their own choosing where the set has none.  Text
	 * that comes back unchanged is the sign of a conversion that was not made beyond the
	 * seven bits most sets share, and is read back as well: a set that holds no ASCII
	 * ({@see AsciiLessCharsets}) reads those bytes as other characters, as ISO 5427 reads
	 * Latin letters as Cyrillic.  In such a set, unchanged text is believed only where the
	 * set is shown to be converted here at all, since a set the extension does not know
	 * reads back as what it was given whatever it holds.  Under a designation that puts
	 * such a set past the seven bits and leaves them ASCII, as `ESC ) I` does, the text is
	 * written as {@see encodeBeyondAscii()} writes it.
	 * @param string $text The text, as UTF-8.
	 * @param string $charset The character set.
	 * @param bool $keepsAscii Whether the designation the text is written under leaves
	 *   the seven bits ASCII ({@see keepsAscii()}).
	 * @return ?string The bytes, or null when the text cannot be written in that set.
	 */
	protected static function encodeText(string $text, string $charset, bool $keepsAscii = false): ?string
	{
		if (strcasecmp($charset, 'UTF-8') === 0) {
			return $text;
		}
		if ($keepsAscii && in_array(strtoupper($charset), self::AsciiLessCharsets, true)) {
			return static::encodeBeyondAscii($text, $charset);
		}
		$bytes = static::convertText($text, $charset, false);
		if ($bytes === $text && preg_match('/[\x80-\xFF]/', $text) === 1) {
			return null;
		}
		if (static::convertText($bytes, $charset, true) !== $text) {
			return null;
		}
		if ($bytes === $text && in_array(strtoupper($charset), self::AsciiLessCharsets, true)) {
			$probe = implode('', range('!', '~'));
			return static::convertText($probe, $charset, true) === $probe ? null : $text;
		}
		return $bytes;
	}

	/**
	 * Answers text as its bytes under a designation that leaves the seven bits ASCII and
	 * puts a set that holds no ASCII past them ({@see keepsAscii()}): ASCII is itself
	 * there and is written as it is, with nothing to convert it, and each run of other
	 * characters is written in the set where the conversion gives it bytes past 127 that
	 * read back as it.  An iconv's JIS X 0201 may be the seven-bit form of the set, as
	 * that of macOS is, and those bytes would be read as ASCII.
	 * @param string $text The text, as UTF-8.
	 * @param string $charset The character set.
	 * @return ?string The bytes, or null when the text cannot be written in that set.
	 */
	protected static function encodeBeyondAscii(string $text, string $charset): ?string
	{
		$bytes = '';
		foreach (preg_split('/([\x80-\xFF]+)/', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [] as $index => $run) {
			if ($index % 2 === 1) {
				$converted = static::convertText($run, $charset, false);
				if ($converted === $run || preg_match('/[\x00-\x7F]/', $converted) === 1 || static::convertText($converted, $charset, true) !== $run) {
					return null;
				}
				$run = $converted;
			}
			$bytes .= $run;
		}
		return $bytes;
	}

	/**
	 * Tells whether a designation leaves the seven bits ASCII: whether it puts no set
	 * but ASCII into G0, which those bytes are read in.  `ESC ( I`, `ESC ( J` and
	 * `ESC $ B` put another set there; `ESC ) I`, as `ESC - A` does, puts one into G1,
	 * the bytes past 127, and leaves the seven bits as they were.
	 * @param string $designation The bytes of the designation.
	 * @return bool Whether ASCII is what the seven bits are under it.
	 */
	protected static function keepsAscii(string $designation): bool
	{
		foreach (explode("\x1B", $designation) as $code) {
			if (preg_match('/^(?:\((?!B)|\$(?![)*+\-.\/]))/', $code) === 1) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Converts text from UTF-8 to a character set, or back.  It is the one step of
	 * {@see encodeText()} that is the extension's: an iconv differs from the next in
	 * what it does with a character the set does not hold -- one fails, one writes a
	 * question mark, one spells a trade mark sign as two letters -- and a test stands in
	 * for each here.
	 * @param string $text The text.
	 * @param string $charset The character set.
	 * @param bool $toUtf8 Whether the text is in that set and wanted as UTF-8, and not
	 *   the other way about.
	 * @return string The converted text, or the text as given where it was not converted.
	 */
	protected static function convertText(string $text, string $charset, bool $toUtf8): string
	{
		if (!static::hasIconv()) {
			return $text;
		}
		// Silenced: iconv raises a notice on a character the set does not hold, and the
		// converter already answers with the text unconverted when that happens.
		return $toUtf8 ? @TUtf8Converter::toUTF8($text, $charset) : @TUtf8Converter::fromUTF8($text, $charset);
	}

	/**
	 * @var array<string, string> The designations of the parts of ISO 8859 that the
	 *   framework's table ({@see TEscCharsetConverter::ESC_CHAR_ENCODINGS_MAP}) has none
	 *   for, by the final byte of each one's registration in the ISO-IR register: L
	 *   (8859-5, IR 144), M (8859-9, IR 148), V (8859-10), T (8859-11), Y (8859-13), _
	 *   (8859-14), b (8859-15) and f (8859-16).  Without them the text of a block that
	 *   declares one was read as Latin-1, and written back so after an edit.  They come
	 *   ahead of the framework's table, so that ISO 8859-5 is written as `ESC - L` and
	 *   not under E, which the register gives to ECMA Cyrillic (IR 111) and which is
	 *   still read as 8859-5.  This is a measure of this class's own until the
	 *   framework's table has them (pradosoft/prado#1749); then it goes.
	 */
	protected const EscapeDesignations = [
		"\x1B\x2C\x4C" => 'ISO-8859-5', "\x1B\x2D\x4C" => 'ISO-8859-5', "\x1B\x2E\x4C" => 'ISO-8859-5', "\x1B\x2F\x4C" => 'ISO-8859-5',
		"\x1B\x2C\x4D" => 'ISO-8859-9', "\x1B\x2D\x4D" => 'ISO-8859-9', "\x1B\x2E\x4D" => 'ISO-8859-9', "\x1B\x2F\x4D" => 'ISO-8859-9',
		"\x1B\x2C\x56" => 'ISO-8859-10', "\x1B\x2D\x56" => 'ISO-8859-10', "\x1B\x2E\x56" => 'ISO-8859-10', "\x1B\x2F\x56" => 'ISO-8859-10',
		"\x1B\x2C\x54" => 'ISO-8859-11', "\x1B\x2D\x54" => 'ISO-8859-11', "\x1B\x2E\x54" => 'ISO-8859-11', "\x1B\x2F\x54" => 'ISO-8859-11',
		"\x1B\x2C\x59" => 'ISO-8859-13', "\x1B\x2D\x59" => 'ISO-8859-13', "\x1B\x2E\x59" => 'ISO-8859-13', "\x1B\x2F\x59" => 'ISO-8859-13',
		"\x1B\x2C\x5F" => 'ISO-8859-14', "\x1B\x2D\x5F" => 'ISO-8859-14', "\x1B\x2E\x5F" => 'ISO-8859-14', "\x1B\x2F\x5F" => 'ISO-8859-14',
		"\x1B\x2C\x62" => 'ISO-8859-15', "\x1B\x2D\x62" => 'ISO-8859-15', "\x1B\x2E\x62" => 'ISO-8859-15', "\x1B\x2F\x62" => 'ISO-8859-15',
		"\x1B\x2C\x66" => 'ISO-8859-16', "\x1B\x2D\x66" => 'ISO-8859-16', "\x1B\x2E\x66" => 'ISO-8859-16', "\x1B\x2F\x66" => 'ISO-8859-16',
	];

	/**
	 * Answers the table of designations this class reads and writes: its own
	 * {@see EscapeDesignations} ahead of the framework's.
	 * @return array<string, string> The character set of each designation.
	 */
	protected static function escapeDesignations(): array
	{
		return static::EscapeDesignations + TEscCharsetConverter::ESC_CHAR_ENCODINGS_MAP;
	}

	/**
	 * Names the character set the bytes of a CodedCharacterSet designate.  A sequence may
	 * designate more than one set: one for each half of the code table, as `ESC ( B`,
	 * `ESC - A` does for Latin-1.  It names a character set here when the sets it
	 * designates are one, or are one beside the plain seven bits that one begins with.
	 * The table is the framework's, and so far the reading is not:
	 * {@see TEscCharsetConverter::decodeEscapeCharset()} answers with the first
	 * designation alone, which said the Latin-1 pair was ASCII.
	 * @param string $charset The bytes of a character set designation.
	 * @return ?string The character set, or null if none is found or the designations
	 *   are of more than one.
	 */
	protected static function decodeEscapeCharset(string $charset): ?string
	{
		$esc = "\x1B";
		$names = [];
		$table = static::escapeDesignations();
		foreach (explode($esc, trim($charset, $esc)) as $code) {
			$name = $table[$esc . $code] ?? null;
			if ($name !== null) {
				$names[$name] = true;
			}
		}
		$wider = array_diff_key($names, ['ASCII' => true, 'ASCII.en_US' => true]);
		if (count($wider) === 1 || ($wider === [] && $names !== [])) {
			return (string) array_key_first($wider + $names);
		}
		return null;
	}

	/**
	 * Tells whether bytes are designations the framework's table knows and nothing else.
	 * @param string $charset The bytes of a character set designation.
	 * @return bool Whether every escape sequence in them is one of
	 *   {@see escapeDesignations()} and no byte stands outside one.
	 */
	protected static function isEscapeCharset(string $charset): bool
	{
		if (($charset[0] ?? '') !== "\x1B") {
			return false;
		}
		$table = static::escapeDesignations();
		foreach (explode("\x1B", substr($charset, 1)) as $code) {
			if (!isset($table["\x1B" . $code])) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Answers the designation of a character set.  Where the framework's table has
	 * several for one name, the one that designates the set into the upper half of the
	 * code table is taken (`ESC - A` for Latin-1, which is how ISO 2022 writes it), and
	 * otherwise the first, which is the one
	 * {@see TEscCharsetConverter::encodeEscapeCharset()} answers with for every name.
	 * @param string $charset The name of the character set.
	 * @return ?string The bytes that designate it, or null if the table has none.
	 */
	protected static function encodeEscapeCharset(string $charset): ?string
	{
		$found = array_keys(static::escapeDesignations(), $charset, true);
		foreach ($found as $sequence) {
			if ($sequence[1] === "\x2D") {
				return $sequence;
			}
		}
		return $found[0] ?? null;
	}

	/**
	 * Builds the binary form of a single dataset, encoding strings from UTF-8 for record > 1.
	 * @param string $id The tag id.
	 * @param int|string $value The value.
	 * @param string $charset The target charset for record > 1 strings.
	 * @return string The dataset binary, or '' when the id is unknown.
	 */
	public static function tagBinary(string $id, int|string $value, string $charset = 'ASCII'): string
	{
		if (!array_key_exists($id, self::TAG_MAP)) {
			return '';
		}
		[$record, $tagid] = explode('#', $id);
		$metaType = self::TAG_MAP[$id][self::TYPE_KEY];
		if ($metaType === self::TYPE_UINT32) {
			$value = pack('N', $value);
		} elseif ($metaType === self::TYPE_UINT16) {
			$value = pack('n', $value);
		} elseif ($metaType === self::TYPE_UINT8) {
			$value = pack('C', $value);
		} elseif ($record !== '1' && $metaType === self::TYPE_STRING) {
			// Text, and only text: a table or a profile converted as if it were text came
			// back changed wherever its bytes happened to read as UTF-8.
			$value = static::hasIconv() ? @TUtf8Converter::fromUTF8((string) $value, $charset) : (string) $value;
		}
		return self::datasetBinary((int) $record, (int) $tagid, (string) $value);
	}

	/**
	 * Builds a dataset from its record, its number and the bytes of its value, with the
	 * extended length a value of 32768 bytes or more takes.
	 * @param int $record The record number.
	 * @param int $tagid The dataset number.
	 * @param string $value The value bytes.
	 * @return string The dataset.
	 */
	protected static function datasetBinary(int $record, int $tagid, string $value): string
	{
		$len = strlen($value);
		$length = $len < 0x8000 ? pack('n', $len) : pack('nN', 0x8004, $len);
		return self::IPTC_TAG_MARKER . chr($record) . chr($tagid) . $length . $value;
	}

	/**
	 * Reports the datasets read with no definition in this class: what a scrub cannot
	 * tell the meaning of, and removes only when asked to with
	 * {@see TPrivacyCategory::UnknownBlock}.  What the color profile the set carries (3:66)
	 * holds that a profile does not define is reported as
	 * `copy of ICC profile: ICC profile data of unknown purpose`, as the Photoshop block's
	 * copy of one is.
	 * @param int $types The {@see TPrivacyCategory::Unread} kinds to report. Default all three.
	 * @return array<string, string> What is unread, by name.
	 */
	public function getUnreadData(int $types = TPrivacyCategory::Unread): array
	{
		$unread = static::ImageClass::reportPreviewMetadata($this->findPreviewMetadata($types), 'preview', 'the object preview');
		if (($types & TPrivacyCategory::UnknownBlock) === 0) {
			return $unread;
		}
		if ($this->_unknown !== []) {
			$bytes = array_sum(array_map('strlen', $this->getUnknownDatasets()));
			$unread['datasets with no definition'] = sprintf('%d of them, %d bytes, kept as read and not interpreted', count($this->_unknown), $bytes);
		}
		$overfull = array_keys($this->findOverfullDatasets());
		if ($overfull !== []) {
			$unread['datasets holding more than they are defined to'] = sprintf('%d of them (%s): kept for the picture, and holding text past their length or their characters, or bytes that are not what the dataset is', count($overfull), implode(', ', $overfull));
		}
		if ($this->_raw !== null && $this->_loose > 0) {
			$unread['bytes outside the datasets read'] = sprintf('%d bytes: a dataset stated a second time where it has one value, or what follows the last dataset', $this->_loose);
		}
		$unlisted = $this->findUnlistedDatasets();
		if ($unlisted !== []) {
			$unread['datasets of unknown purpose'] = sprintf('%d of them (%s): an application\'s own, or the object the record set carries', count($unlisted), implode(', ', $unlisted));
		}
		$what = $this->readProfileDataset()?->describeUnknownData();
		if ($what !== null) {
			$unread['copy of ICC profile: ICC profile data of unknown purpose'] = $what;
		}
		return $unread;
	}

	/**
	 * Returns the datasets that were read with no definition in this class, each as the
	 * bytes it was read as.  They are written back with the rest; nothing here interprets
	 * them.
	 * @return string[] The datasets, in the order of the file.
	 */
	public function getUnknownDatasets(): array
	{
		return array_column($this->_unknown, 1);
	}

	/**
	 * Pads or trims a value to its dataset's size bounds, which count bytes.  Text is
	 * measured as it is held, in UTF-8, and trimmed to the last whole character that
	 * fits: cut by bytes alone, a character of several bytes is left in part and the
	 * value is no longer text.  A value trimmed below the minimum is then padded to it.
	 * @param string &$value The value to adjust.
	 * @param ?int $lower The minimum length, or null for no bound.
	 * @param ?int $upper The maximum length, or null to match the minimum.
	 * @param bool $leadingZero Whether to left-pad with '0' (else right-pad with space).
	 * @param bool $text Whether the value is text, trimmed between characters.
	 * @return bool Whether the value was adjusted.
	 */
	protected static function fixBoundary(string &$value, ?int $lower, ?int $upper, bool $leadingZero = false, bool $text = false): bool
	{
		if ($lower === null) {
			return false;
		}
		$upper ??= $lower;
		$fixed = $value;
		if ($upper !== -1 && strlen($fixed) > $upper) {
			$fixed = $text ? TMultibyteString::cut($fixed, 0, $upper) : substr($fixed, 0, $upper);
		}
		if (strlen($fixed) < $lower) {
			$fixed = str_pad($fixed, $lower, $leadingZero ? '0' : ' ', $leadingZero ? STR_PAD_LEFT : STR_PAD_RIGHT);
		}
		$adjusted = $fixed !== $value;
		$value = $fixed;
		return $adjusted;
	}

	/**
	 * Returns the value at a key, resolving tag names to their tag id.
	 * @param mixed $key The tag id or tag name.
	 * @return mixed The value, or null when absent.
	 */
	public function itemAt($key): mixed
	{
		if ($key = self::keyToTagId($key)) {
			return parent::itemAt($key);
		}
		return null;
	}

	/**
	 * Returns an iterator over the datasets, in the order {@see toArray()} gives them.
	 * @return \Iterator The iterator.
	 */
	public function getIterator(): \Iterator
	{
		return new \ArrayIterator($this->toArray());
	}

	/**
	 * Returns the datasets as an array, in the order they are written: by tag id for a set
	 * built from nothing, and for a set {@see read() read from bytes} the order the file
	 * had them, with a dataset added since ahead of the first of a later record.
	 * @return array The datasets.
	 */
	public function toArray(): array
	{
		if (!$this->_asRead) {
			ksort($this->_d, SORT_NATURAL);
		}
		return $this->_d;
	}

	/**
	 * Adds a dataset, resolving names, coercing dates/times/integers, and filtering strings.
	 * A value is refused before anything changes where it cannot be written as the
	 * dataset: a dataset IIM does not define, a list for a dataset that holds one value,
	 * a list of lists, what is neither text nor a number, and a number its dataset has no
	 * room for.  Taken, the first was a warning, the second wrote the first of the list
	 * alone, the third and a null were an error at the next write, and a number past its
	 * field was written as another.  A list's keys are not kept: its values are written
	 * in order.
	 * @param mixed $key The tag id or tag name.
	 * @param mixed $value The value (or array for repeatable datasets); null only for a
	 *   date or a time, which it takes as now.
	 * @throws TInvalidDataValueException When the key is not a dataset, or the value is one
	 *   the dataset cannot hold.
	 * @return mixed The previous value at the key.
	 */
	public function add($key, $value): mixed
	{
		if (!($mapped = self::keyToTagId($key))) {
			throw new TInvalidDataValueException('iptc_not_a_valid_tagid', is_int($key) || is_string($key) ? (string) $key : get_debug_type($key));
		}
		$key = $mapped;
		$value = self::checkValue($key, $value);
		$metaType = self::TAG_MAP[$key][self::TYPE_KEY];
		$metaProperty = self::TAG_MAP[$key][self::PROPERTY_KEY];
		$metaMin = self::TAG_MAP[$key][self::MIN_KEY];
		$metaMax = self::TAG_MAP[$key][self::MAX_KEY];

		if ($metaProperty & self::PROP_TIME) {
			$value = $this->coerceTime($value);
		} elseif ($metaProperty & self::PROP_DATE) {
			$value = is_array($value) ? array_map([$this, 'coerceDate'], $value) : $this->coerceDate($value);
		} elseif ($metaType === self::TYPE_STRING) {
			$filter = fn ($s) => $this->filterString((string) $s, $metaProperty, $metaMin, $metaMax);
			$value = is_array($value) ? array_map($filter, $value) : $filter($value);
		} elseif ($metaType === self::TYPE_UINT32 || $metaType === self::TYPE_UINT16 || $metaType === self::TYPE_UINT8) {
			// A whole number within the field: checkValue() has refused any other.
		} elseif ($metaType === self::TYPE_UNDEF && is_string($value)) {
			self::fixBoundary($value, $metaMin, $metaMax);
		}

		$known = array_key_exists($key, $this->_d);
		if (!$known || $this->_d[$key] !== $value) {
			$this->_raw = null;
			unset($this->_misfit[$key]);
		}
		$this->updateEnvelopeNumber($key, $value);
		parent::add($key, $value);
		if (!$known && $this->_asRead) {
			$this->place($key);
		}
		return $key;
	}

	/**
	 * Refuses a value a dataset cannot be written with, and answers it in the form it is
	 * taken in: a list as its values in order, a number as an integer.
	 * @param string $key The tag id, which may name no dataset.
	 * @param mixed $value The value as a caller gave it.
	 * @throws TInvalidDataValueException When the dataset is not defined, or cannot hold
	 *   the value.
	 * @return mixed The value.
	 */
	protected static function checkValue(string $key, mixed $value): mixed
	{
		if (!isset(self::TAG_MAP[$key])) {
			throw new TInvalidDataValueException('iptc_dataset_undefined', $key);
		}
		if (is_array($value)) {
			if ((self::TAG_MAP[$key][self::PROPERTY_KEY] & self::PROP_REPEATABLE) === 0) {
				throw new TInvalidDataValueException('iptc_dataset_single', $key);
			}
			return array_map(static fn (mixed $item): mixed => self::checkItem($key, $item), array_values($value));
		}
		return self::checkItem($key, $value);
	}

	/**
	 * Refuses one value of a dataset that it cannot be written with: what is neither text
	 * nor a number -- but for a null where a date or a time is taken as now -- and a number
	 * that is no whole number of the size the dataset holds.
	 * @param string $key The tag id of a dataset.
	 * @param mixed $item The value.
	 * @throws TInvalidDataValueException When the dataset cannot hold it.
	 * @return mixed The value; a number as an integer.
	 */
	protected static function checkItem(string $key, mixed $item): mixed
	{
		$type = self::TAG_MAP[$key][self::TYPE_KEY];
		if ($item === null && (self::TAG_MAP[$key][self::PROPERTY_KEY] & (self::PROP_DATE | self::PROP_TIME))) {
			return null;
		}
		if (!is_scalar($item) && !$item instanceof \Stringable) {
			throw new TInvalidDataValueException('iptc_value_invalid', $key, get_debug_type($item));
		}
		$greatest = [self::TYPE_UINT8 => 0xFF, self::TYPE_UINT16 => 0xFFFF, self::TYPE_UINT32 => 0xFFFFFFFF][$type] ?? null;
		if ($greatest === null) {
			return is_object($item) ? (string) $item : $item;
		}
		$number = match (true) {
			is_int($item) => $item,
			is_float($item) => is_finite($item) && floor($item) === $item && abs($item) < 2 ** 53 ? (int) $item : -1,
			is_bool($item) => -1,
			default => preg_match('/^[\x09-\x0D\x20]*\+?(\d{1,19})[\x09-\x0D\x20]*$/D', (string) $item, $digits) === 1 ? (int) $digits[1] : -1,
		};
		if ($number < 0 || $number > $greatest) {
			throw new TInvalidDataValueException('iptc_number_out_of_range', $key, (string) $greatest, is_bool($item) ? var_export($item, true) : (string) $item);
		}
		return $number;
	}

	/**
	 * Moves a dataset just added to a set that was read to its place: ahead of the first
	 * dataset of a later record, else last, so the records keep the order the file had
	 * them in.
	 * @param string $key The tag id.
	 */
	private function place(string $key): void
	{
		$value = $this->_d[$key];
		unset($this->_d[$key]);
		$at = 0;
		foreach ($this->_d as $id => $existing) {
			if ((int) $id > (int) $key) {
				break;
			}
			$at++;
		}
		$this->_d = array_slice($this->_d, 0, $at, true) + [$key => $value] + array_slice($this->_d, $at, null, true);
	}

	/**
	 * Coerces a value to an IPTC time string.
	 * @param mixed $value The time value.
	 * @return string The IPTC time.
	 */
	private function coerceTime(mixed $value): string
	{
		if (is_int($value) || !preg_match(self::TIMEVALUE_REGEX, (string) $value)) {
			$value = is_numeric($value) ? (int) $value : strtotime((string) ($value ?? ''));
			return self::formatIPTCTime($value === false ? null : $value);
		}
		return (string) $value;
	}

	/**
	 * Coerces a value to an IPTC date string.
	 * @param mixed $value The date value.
	 * @return string The IPTC date.
	 */
	private function coerceDate(mixed $value): string
	{
		if (is_int($value) || !preg_match(self::DATEVALUE_REGEX, (string) $value)) {
			$value = is_numeric($value) ? (int) $value : strtotime((string) $value);
			return self::formatIPTCDate($value === false ? null : (int) $value);
		}
		return (string) $value;
	}

	/**
	 * Filters a string to the characters its dataset permits, then bounds its length.
	 * @param string $s The value.
	 * @param int $property The dataset property flags.
	 * @param ?int $min The minimum length.
	 * @param ?int $max The maximum length.
	 * @return string The filtered value.
	 */
	private function filterString(string $s, int $property, ?int $min, ?int $max): string
	{
		if (preg_match('//u', $s) !== 1) {
			// Not the UTF-8 text is held as: what a block declared and did not keep to.
			// Filtered as it is, nothing of it matched and the value was written empty.
			$s = static::decodeUndeclared($s);
		}
		$opt = '';
		$chars = '';
		if ($property & self::PROP_GRAPHICCHAR) {
			$opt = 'u';
			// The format characters are of the spelling: the zero-width non-joiner Persian
			// writes words with, and the joiner of a sequence of emoji.
			$chars .= '\pL\pN\pM\pS\pP\p{Cf}';
		}
		if ($property & self::PROP_NUMERIC) {
			$chars .= '\d';
		}
		if ($property & self::PROP_ALPHABET) {
			$chars .= 'a-zA-Z';
		}
		if ($property & self::PROP_SPACE) {
			$chars .= '\p{Zs}\t';
		}
		if ($property & self::PROP_CRLF) {
			$chars .= '\r\n';
		}
		if ($chars !== '') {
			$s = (string) preg_replace('/[^' . $chars . ']/' . $opt, '', $s);
		}
		if ($property & self::PROP_OBJECTNAME) {
			$s = (string) preg_replace('/[\*\?]/u', '', $s);
		}
		self::fixBoundary($s, $min, $max, ($property & self::PROP_LEFT_ZERO) !== 0, true);
		return $s;
	}

	/**
	 * Recomputes the EnvelopeNumber when the service id or date sent changes.
	 * @param string $key The tag id being set.
	 * @param mixed $value The new value.
	 */
	private function updateEnvelopeNumber(string $key, mixed $value): void
	{
		if ($key !== TIPTCTags::ServiceIdentifier && $key !== TIPTCTags::DateSent) {
			return;
		}
		if (!$this->contains(TIPTCTags::ServiceIdentifier) || !$this->contains(TIPTCTags::DateSent)) {
			return;
		}
		$oldEnvNum = self::computeEnvelopeNumber($this[TIPTCTags::ServiceIdentifier], $this[TIPTCTags::DateSent]);
		if (!$this->contains(TIPTCTags::EnvelopeNumber) || $this[TIPTCTags::EnvelopeNumber] === $oldEnvNum) {
			$serviceId = $key === TIPTCTags::ServiceIdentifier ? $value : $this[TIPTCTags::ServiceIdentifier];
			$dateSent = $key === TIPTCTags::DateSent ? $value : $this[TIPTCTags::DateSent];
			$this[TIPTCTags::EnvelopeNumber] = self::computeEnvelopeNumber($serviceId, $dateSent);
		}
	}

	/**
	 * Removes every dataset.  The emptied set is a new one: what is built in it next is
	 * {@see conform() completed} when it is written.
	 */
	public function clear(): void
	{
		// Each removed as the map removes it, and not through remove(): that gives an
		// envelope number made again from the sender and the date while they are there,
		// and one that stood ahead of them was left behind for the next set read into this one.
		foreach (array_keys($this->_d) as $key) {
			parent::remove($key);
		}
		$this->_asRead = false;
		$this->_raw = null;
		$this->_unknown = [];
		$this->_declared = null;
		$this->_misfit = [];
		$this->_loose = 0;
		$this->_unconverted = [];
	}

	/**
	 * Replaces every dataset with those of the given data.  Existing datasets are cleared
	 * first, then each pair goes through {@see add()}, so names resolve and values coerce
	 * as usual, and text another set read unconverted is written as the bytes it read,
	 * as {@see mergeWith()} writes it.  The replacement is whole or not at all: where a
	 * pair is refused, the set is put back as it was before it was cleared.  Null leaves
	 * the set as it is, as it does a {@see \Prado\Collections\TMap}.
	 * @param mixed $data The datasets to copy in: an array, a {@see \Traversable} or null.
	 * @throws TInvalidDataTypeException When the data is neither iterable nor null.
	 * @throws TInvalidDataValueException When a key of the data is not a dataset.
	 */
	public function copyFrom($data): void
	{
		$this->changeWhole(function () use ($data): bool {
			// mergeWith() rejects a non-iterable, so only what it takes clears the set: a
			// bad argument must leave the existing datasets untouched.
			if (is_iterable($data) && $this->getCount() > 0) {
				$this->clear();
			}
			$this->mergeWith($data);
			return true;
		});
	}

	/**
	 * Merges datasets in, keeping existing ones and overwriting on a repeated key.  Each
	 * pair goes through {@see add()}, so names resolve and values coerce as usual.  A
	 * merge that is refused -- a key that is no dataset -- leaves the set as it was, and
	 * null leaves it as it is.
	 * @param mixed $data The datasets to merge in: an array, a {@see \Traversable} or null.
	 * @throws TInvalidDataTypeException When the data is neither iterable nor null.
	 * @throws TInvalidDataValueException When a key of the data is not a dataset.
	 */
	public function mergeWith($data): void
	{
		$this->changeWhole(function () use ($data): bool {
			parent::mergeWith($data);
			// Text another set read with nothing to convert it by is no more the text it
			// is held as here, and is written from here as the bytes that set read.
			foreach ($data instanceof self ? $data->_unconverted : [] as $id => $texts) {
				$found = $this->_unconverted[$id] ?? [];
				foreach ((array) ($this->_d[$id] ?? []) as $value) {
					$held = self::findHeld($texts, (string) $value);
					if ($held !== null) {
						$found[] = $held;
					}
				}
				$this->_unconverted[$id] = self::sortHeld($found);
			}
			// So is a number another set read from bytes that spell more than it.
			if ($data instanceof self) {
				foreach ($data->_misfit as $id => $bytes) {
					if (($this->_d[$id] ?? null) === ($data->_d[$id] ?? false)) {
						$this->_misfit[$id] = $bytes;
					}
				}
			}
			return true;
		});
	}

	/**
	 * Makes a change of several steps whole or not at all: where a step is refused, the
	 * set is put back as it was before the first of them, and the refusal passed on.
	 * @param \Closure $change The change; it answers whether it was made.
	 * @return bool What the change answered.
	 */
	private function changeWhole(\Closure $change): bool
	{
		$before = get_object_vars($this);
		try {
			$made = $change();
		} catch (\Throwable $refusal) {
			$made = false;
		}
		if (!$made) {
			foreach ($before as $name => $held) {
				$this->$name = $held;
			}
		}
		if (isset($refusal)) {
			throw $refusal;
		}
		return $made;
	}

	/**
	 * Removes a dataset, resolving names; recomputes EnvelopeNumber when it is the target.
	 * @param mixed $key The tag id or tag name.
	 * @return mixed The removed value, or null when absent.
	 */
	public function remove($key): mixed
	{
		if ($key = self::keyToTagId($key)) {
			if ($key === TIPTCTags::EnvelopeNumber && $this->contains(TIPTCTags::ServiceIdentifier) && $this->contains(TIPTCTags::DateSent)) {
				$oldValue = $this[TIPTCTags::EnvelopeNumber];
				$this[TIPTCTags::EnvelopeNumber] = self::computeEnvelopeNumber($this[TIPTCTags::ServiceIdentifier], $this[TIPTCTags::DateSent]);
				return $oldValue;
			}
			if (array_key_exists($key, $this->_d)) {
				$this->_raw = null;
				unset($this->_misfit[$key]);
			}
			return parent::remove($key);
		}
		return null;
	}

	//
	// ─── Privacy ─────────────────────────────────────────────────────────────
	//

	/**
	 * @var array<int, array<int, string>> The IIM datasets each {@see TPrivacyCategory}
	 *   flag removes — the same facts the EXIF and XMP scrubs remove, in their IIM homes.
	 *   The record-structure datasets (record versions, file format, character set, and
	 *   the picture-describing NewsPhoto fields) are never listed.
	 */
	protected const PrivacyDatasets = [
		TPrivacyCategory::Location => [
			TIPTCTags::City, TIPTCTags::SubLocation, TIPTCTags::ProvinceState,
			TIPTCTags::CountryPrimaryLocationCode, TIPTCTags::CountryPrimaryLocationName,
			TIPTCTags::ContentLocationCode, TIPTCTags::ContentLocationName,
		],
		TPrivacyCategory::Author => [
			TIPTCTags::ByLine, TIPTCTags::ByLineTitle, TIPTCTags::Credit, TIPTCTags::Source,
			TIPTCTags::CopyrightNotice, TIPTCTags::Contact, TIPTCTags::WriterEditor,
			TIPTCTags::Destination, TIPTCTags::ProductID,
		],
		TPrivacyCategory::Description => [
			TIPTCTags::ObjectName, TIPTCTags::Headline, TIPTCTags::CaptionAbstract, TIPTCTags::LocalCaption,
			TIPTCTags::Keywords, TIPTCTags::SpecialInstructions, TIPTCTags::SubjectReference,
			TIPTCTags::Category, TIPTCTags::SupplementalCategories, TIPTCTags::EditStatus,
			TIPTCTags::FixtureIdentifier, TIPTCTags::DocumentNotes, TIPTCTags::DocumentHistory,
			TIPTCTags::AudioOutcue, TIPTCTags::CatalogSets,
		],
		TPrivacyCategory::CameraModel => [
			TIPTCTags::ExifCameraInfo,
		],
		TPrivacyCategory::SerialNumber => [
			TIPTCTags::JobID, TIPTCTags::MasterDocumentID, TIPTCTags::ShortDocumentID,
			TIPTCTags::UniqueDocumentID, TIPTCTags::OwnerID, TIPTCTags::UniqueObjectName,
			TIPTCTags::OriginalTransmissionReference,
			TIPTCTags::ReferenceService, TIPTCTags::ReferenceNumber,
			TIPTCTags::IPTCPictureNumber,   // the maker and the device of the picture, a date and a sequence number
		],
		TPrivacyCategory::Timestamp => [
			TIPTCTags::DateCreated, TIPTCTags::TimeCreated,
			TIPTCTags::DigitalCreationDate, TIPTCTags::DigitalCreationTime,
			TIPTCTags::TimeSent,
			TIPTCTags::ReleaseDate, TIPTCTags::ReleaseTime,
			TIPTCTags::ExpirationDate, TIPTCTags::ExpirationTime, TIPTCTags::ReferenceDate,
		],
		TPrivacyCategory::Software => [
			TIPTCTags::OriginatingProgram, TIPTCTags::ProgramVersion,
		],
		TPrivacyCategory::Thumbnail => [
			TIPTCTags::ObjectPreviewData, TIPTCTags::ObjectPreviewFileFormat, TIPTCTags::ObjectPreviewFileVersion,
			TIPTCTags::RasterizedCaption,
		],
	];

	/**
	 * @var string[] The datasets that stay through a scrub: the ones that give a record
	 *   set its form, and the ones that describe the picture or the recording.  The three
	 *   of the envelope that IIM requires are among them, and are
	 *   {@see clearPrivateData() replaced} where they identify someone.
	 */
	protected const KeptDatasets = [
		TIPTCTags::EnvelopeRecordVersion, TIPTCTags::FileFormat, TIPTCTags::FileVersion, TIPTCTags::ServiceIdentifier,
		TIPTCTags::EnvelopeNumber, TIPTCTags::EnvelopePriority, TIPTCTags::DateSent, TIPTCTags::CodedCharacterSet,
		TIPTCTags::ARMIdentifier, TIPTCTags::ARMVersion, TIPTCTags::ApplicationRecordVersion,
		TIPTCTags::ObjectTypeReference, TIPTCTags::ObjectAttributeReference, TIPTCTags::EditorialUpdate, TIPTCTags::Urgency,
		TIPTCTags::ActionAdvised, TIPTCTags::ObjectCycle, TIPTCTags::ImageType, TIPTCTags::ImageOrientation,
		TIPTCTags::LanguageIdentifier, TIPTCTags::AudioType, TIPTCTags::AudioSamplingRate,
		TIPTCTags::AudioSamplingResolution, TIPTCTags::AudioDuration,
		TIPTCTags::NewsPhotoVersion, TIPTCTags::IPTCImageWidth, TIPTCTags::IPTCImageHeight, TIPTCTags::IPTCPixelWidth,
		TIPTCTags::IPTCPixelHeight, TIPTCTags::SupplementalType, TIPTCTags::ColorRepresentation,
		TIPTCTags::InterchangeColorSpace, TIPTCTags::ColorSequence, TIPTCTags::ICC_Profile,
		TIPTCTags::NumIndexEntries,
		TIPTCTags::IPTCBitsPerSample, TIPTCTags::SampleStructure, TIPTCTags::ScanningDirection, TIPTCTags::IPTCImageRotation,
		TIPTCTags::DataCompressionMethod, TIPTCTags::QuantizationMethod, TIPTCTags::ExcursionTolerance,
		TIPTCTags::BitsPerComponent, TIPTCTags::MaximumDensityRange, TIPTCTags::GammaCompensatedValue,
		TIPTCTags::SizeMode, TIPTCTags::MaxSubfileSize, TIPTCTags::ObjectSizeAnnounced, TIPTCTags::MaximumObjectSize,
		TIPTCTags::ConfirmedObjectSize,
	];

	/**
	 * @var array<string, array{0: int, 1: array<string, string>}> The datasets that refer
	 *   to an entry of a list IIM keeps, each with the digits of its number and the names
	 *   IIM gives the numbers: the object types and the object attributes.
	 */
	protected const ReferenceDatasets = [
		TIPTCTags::ObjectTypeReference => [2, ['01' => 'News', '02' => 'Data', '03' => 'Advisory']],
		TIPTCTags::ObjectAttributeReference => [3, [
			'001' => 'Current', '002' => 'Analysis', '003' => 'Archive material', '004' => 'Background',
			'005' => 'Feature', '006' => 'Forecast', '007' => 'History', '008' => 'Obituary', '009' => 'Opinion',
			'010' => 'Polls and surveys', '011' => 'Profile', '012' => 'Results listings and statistics',
			'013' => 'Side bar and supporting information', '014' => 'Summary', '015' => 'Transcript and verbatim',
			'016' => 'Interview', '017' => 'From the scene', '018' => 'Retrospective', '019' => 'Statistics',
			'020' => 'Update', '021' => 'Wrap-up', '022' => 'Press release',
		]],
	];

	/**
	 * @var string[] The datasets this class has a name for and can say nothing more of:
	 *   what an application keeps for itself, the object a record set carries, and the
	 *   tables of a news photo, which are bytes of any length with nothing to tell a
	 *   table from whatever else was put under its number.  They
	 *   are of unknown purpose like a dataset with no definition, reported as such and
	 *   removed when that is asked for.  With {@see PrivacyDatasets} and
	 *   {@see KeptDatasets} they are every dataset {@see TIPTCTags} names.
	 */
	protected const UnvouchedDatasets = [
		TIPTCTags::Prefs, TIPTCTags::ClassifyState, TIPTCTags::SimilarityIndex, TIPTCTags::SubFile,
		TIPTCTags::ColorCalibrationMatrix, TIPTCTags::LookupTable, TIPTCTags::ColorPalette, TIPTCTags::EndPoints,
	];

	/**
	 * Lists the datasets held that are neither kept nor removed by a category: the
	 * {@see UnvouchedDatasets} and any other in no list.
	 * @return string[] Their tag ids.
	 */
	protected function findUnlistedDatasets(): array
	{
		$listed = array_merge(self::KeptDatasets, ...array_values(self::PrivacyDatasets));
		return array_values(array_diff(array_keys($this->_d), $listed));
	}

	/**
	 * Removes identifying information from the record set by category — the IIM homes of
	 * the same facts the EXIF and XMP scrubs remove: location, by-line and credit,
	 * captions and keywords, the camera info, document and job identifiers, dates and
	 * times, the originating program, and embedded previews.  The record-structure
	 * datasets (record versions, file format, character set) and the picture-describing
	 * NewsPhoto fields are left, so the block stays a valid, useful IIM record set.  The
	 * mandatory envelope date, sender and number cannot be dropped, so an existing
	 * `DateSent` is replaced by {@see ScrubbedDate}, an existing `ServiceIdentifier` by
	 * {@see ScrubbedServiceIdentifier}, and an existing `EnvelopeNumber` re-derived from
	 * what the envelope then holds — a scrub never mints a fresh timestamp or identifier,
	 * and never writes a dataset the set did not hold.  Under
	 * {@see TPrivacyCategory::UnknownBlock} it also removes what {@see getUnreadData()}
	 * reports: datasets with no definition or of unknown purpose, what a kept dataset
	 * holds beyond its definition, and the bytes of the block no dataset read holds.  The
	 * color profile the set carries (3:66) is cleaned as a file's own is
	 * ({@see TICCProfile::removePrivateData()}): its text beside the description and the
	 * copyright by category, and under {@see TPrivacyCategory::UnknownBlock} what it holds
	 * that a profile does not define; its header is kept.  A profile left with no tag is
	 * removed with its dataset.
	 * @param int $types The {@see TPrivacyCategory} flags to remove. Default {@see TPrivacyCategory::All}.
	 * @return int The number of datasets removed or replaced, and of the profile's tags
	 *   and the unknown data of the profile, counted once, removed.
	 */
	public function clearPrivateData(int $types = TPrivacyCategory::All): int
	{
		$removed = 0;
		if (($types & TPrivacyCategory::UnknownBlock) && $this->_unknown !== []) {
			$this->_unknown = [];
			$this->_raw = null;
			$removed++;
		}
		if (($types & TPrivacyCategory::UnknownBlock) && $this->_raw !== null && $this->_loose > 0) {
			$this->_raw = null;   // they are in the bytes that were read and nowhere else
			$removed++;
		}
		foreach ($types & TPrivacyCategory::UnknownBlock ? $this->findOverfullDatasets() : [] as $dataset => $fitted) {
			$this->_raw = null;
			if ($fitted === null) {
				unset($this->_d[$dataset], $this->_misfit[$dataset]);
			} else {
				$this->_d[$dataset] = $fitted;   // what is past its definition is no part of what it is kept for
			}
			if ($dataset === TIPTCTags::CodedCharacterSet) {
				$this->_declared = null;   // written from now on as the designation this library gives the name
			}
			$removed++;
		}
		foreach ($types & TPrivacyCategory::UnknownBlock ? $this->findUnlistedDatasets() : [] as $dataset) {
			$this->_raw = null;
			unset($this->_d[$dataset]);
			$removed++;
		}
		// The color profile, held to what a profile is and whose text beside its
		// description and copyright goes by category, as the file's own is.
		$profile = $this->readProfileDataset();
		$count = ($types & TPrivacyCategory::UnknownBlock) && $profile?->removeUnknownData() > 0 ? 1 : 0;
		$count += (int) $profile?->removePrivateData($types);
		if ($count > 0) {
			$this->_raw = null;
			if ($profile->getTagSignatures() === []) {
				unset($this->_d[TIPTCTags::ICC_Profile]);   // it describes no color
			} else {
				$this->_d[TIPTCTags::ICC_Profile] = $profile->toBinary();
			}
			$removed += $count;
		}
		foreach (self::PrivacyDatasets as $flag => $datasets) {
			if (($types & $flag) === 0) {
				continue;
			}
			foreach ($datasets as $dataset) {
				if ($this->contains($dataset)) {
					$this->_raw = null;
					parent::remove($dataset);   // bypass the EnvelopeNumber recompute: a scrub must not regenerate an identifier
					$removed++;
				}
			}
		}
		// A preview that stays keeps its picture, without the segments of its own; one that
		// went with its category is not counted again.
		// One that cannot be made again within the memory budget goes whole, with the
		// datasets that say what it is.
		$preview = $this->findPreviewMetadata($types);
		if (isset($preview[TImageFile::PreviewNotCut])) {
			foreach (self::PrivacyDatasets[TPrivacyCategory::Thumbnail] as $dataset) {
				unset($this->_d[$dataset], $this->_misfit[$dataset]);
			}
			$this->_raw = null;
			$removed++;
		} elseif ($preview !== []) {
			$this->_d[TIPTCTags::ObjectPreviewData] = static::ImageClass::cleanPreviewMetadata((string) $this->_d[TIPTCTags::ObjectPreviewData], $preview, $types, $removed);
			$this->_raw = null;
			unset($this->_misfit[TIPTCTags::ObjectPreviewData]);
		}
		// IIM mandates DateSent, ServiceIdentifier, and EnvelopeNumber in the envelope, and
		// conform() refills any that are missing with today's date, a PRADO service id,
		// and an envelope number derived from them.  A scrub must not leave a real timestamp
		// or an identifier derived from one behind, so an existing envelope date is replaced
		// by a fixed, obviously synthetic sentinel and an existing envelope number is
		// re-derived from it -- replaced, never minted: a set built from nothing is left for
		// the writer to stamp as freshly sent, which it is, and a set read from bytes with no
		// envelope is written back without one.
		// The service identifier names who sent the object: it is replaced likewise, by a
		// word that is plainly no one's.
		// Each is written where it lies and not through add(), which makes an envelope
		// number for a set that has the other two and none: a scrub adds no dataset.  A
		// number is re-derived from what the envelope holds, and from the two sentinels
		// where it holds neither -- never from an identifier put there to derive it from,
		// which named this library in a file it had only cleaned, and was itself replaced
		// by the next scrub.
		$envelope = [
			[TPrivacyCategory::Author, TIPTCTags::ServiceIdentifier, self::ScrubbedServiceIdentifier],
			[TPrivacyCategory::Timestamp, TIPTCTags::DateSent, self::ScrubbedDate],
			[TPrivacyCategory::Timestamp | TPrivacyCategory::SerialNumber | TPrivacyCategory::Author, TIPTCTags::EnvelopeNumber, null],
		];
		foreach ($envelope as [$flags, $dataset, $sentinel]) {
			$sentinel ??= self::computeEnvelopeNumber(
				(string) ($this->_d[TIPTCTags::ServiceIdentifier] ?? self::ScrubbedServiceIdentifier),
				(string) ($this->_d[TIPTCTags::DateSent] ?? self::ScrubbedDate)
			);
			if (($types & $flags) && isset($this->_d[$dataset]) && $this->_d[$dataset] !== $sentinel) {
				parent::add($dataset, $sentinel);   // the map's own: no EnvelopeNumber is made, and a read-only set still refuses
				$this->_raw = null;
				$removed++;
			}
		}
		return $removed;
	}

	/**
	 * Indicates whether a dataset is present, resolving tag names.
	 * @param mixed $key The tag id or tag name.
	 * @return bool Whether the dataset exists.
	 */
	public function contains($key): bool
	{
		if ($key = self::keyToTagId($key)) {
			return parent::contains($key);
		}
		return false;
	}

	/**
	 * Returns the NewsPhoto IPTCImageWidth dataset.
	 * @return ?int The width, or null when absent.
	 */
	public function getWidth(): ?int
	{
		return $this[TIPTCTags::IPTCImageWidth];
	}

	/**
	 * Sets (or clears, when null) the NewsPhoto IPTCImageWidth dataset.
	 * @param ?int $value The width, or null to remove it.
	 */
	public function setWidth(?int $value): void
	{
		if ($value !== null) {
			$this[TIPTCTags::IPTCImageWidth] = $value;
		} else {
			unset($this[TIPTCTags::IPTCImageWidth]);
		}
	}

	/**
	 * Returns the NewsPhoto IPTCImageHeight dataset.
	 * @return ?int The height, or null when absent.
	 */
	public function getHeight(): ?int
	{
		return $this[TIPTCTags::IPTCImageHeight];
	}

	/**
	 * Sets (or clears, when null) the NewsPhoto IPTCImageHeight dataset.
	 * @param ?int $value The height, or null to remove it.
	 */
	public function setHeight(?int $value): void
	{
		if ($value !== null) {
			$this[TIPTCTags::IPTCImageHeight] = $value;
		} else {
			unset($this[TIPTCTags::IPTCImageHeight]);
		}
	}

	/**
	 * Indicates whether the NewsPhoto ICC_Profile dataset is present.
	 * @return bool Whether an ICC profile dataset exists.
	 */
	public function hasICCProfile(): bool
	{
		return $this->contains(TIPTCTags::ICC_Profile);
	}

	/**
	 * Returns the NewsPhoto ICC_Profile dataset.
	 * @return ?string The ICC profile, or null when absent.
	 */
	public function getICCProfile(): ?string
	{
		return $this[TIPTCTags::ICC_Profile];
	}

	/**
	 * Sets (or clears, when null) the NewsPhoto ICC_Profile dataset.
	 * @param ?string $value The ICC profile, or null to remove it.
	 */
	public function setICCProfile(?string $value): void
	{
		if ($value !== null) {
			$this[TIPTCTags::ICC_Profile] = $value;
		} else {
			unset($this[TIPTCTags::ICC_Profile]);
		}
	}

	/**
	 * Indicates whether IPTC metadata is present; a record set is its own IPTC, so
	 * this is always true.
	 * @return bool Whether IPTC metadata is present.
	 */
	public function hasIPTC(): bool
	{
		return true;
	}

	/**
	 * Returns the IPTC record set, which is this instance itself.
	 * @return static The IPTC record set.
	 */
	public function getIPTC(): static
	{
		return $this;
	}

	/**
	 * Replaces the record set: clears every dataset, then reads a binary IPTC block or
	 * merges another record set or traversable of datasets.  A null empties the set.  A
	 * replacement that is refused -- a block that does not parse, a list with a key that
	 * is no dataset -- leaves the set as it was.
	 * @param null|array|self|string|\Traversable $value The replacement IPTC data.
	 * @throws TInvalidDataValueException When a key of the data is not a dataset.
	 * @return bool Whether the replacement was stored (a binary block may fail to parse).
	 */
	public function setIPTC(null|string|self|array|\Traversable $value): bool
	{
		return $this->changeWhole(function () use ($value): bool {
			$this->clear();
			if (is_string($value)) {
				return $this->read($value);
			} elseif ($value) {
				$this->mergeWith($value);
			}
			return true;
		});
	}

	/**
	 * Indicates whether the Application ExifCameraInfo dataset is present.
	 * @return bool Whether EXIF camera information exists.
	 */
	public function hasEXIF(): bool
	{
		return $this->contains(TIPTCTags::ExifCameraInfo);
	}

	/**
	 * Returns the Application ExifCameraInfo dataset.
	 * @return ?string The EXIF camera information, or null when absent.
	 */
	public function getEXIF(): ?string
	{
		return $this[TIPTCTags::ExifCameraInfo];
	}

	/**
	 * Sets (or clears, when null) the Application ExifCameraInfo dataset.
	 * @param ?string $value The EXIF camera information, or null to remove it.
	 * @return bool Whether the value was stored.
	 */
	public function setEXIF(?string $value): bool
	{
		if ($value !== null) {
			$this[TIPTCTags::ExifCameraInfo] = $value;
		} else {
			unset($this[TIPTCTags::ExifCameraInfo]);
		}
		return true;
	}

	/**
	 * Indicates whether XMP metadata is present; IPTC IIM has no XMP dataset, so this
	 * is always false.
	 * @return bool Whether XMP metadata is present.
	 */
	public function hasXMP(): bool
	{
		return false;
	}

	/**
	 * Returns the XMP metadata; IPTC IIM has no XMP dataset, so this is always null.
	 * @return ?string The XMP metadata, or null when absent.
	 */
	public function getXMP(): ?string
	{
		return null;
	}

	/**
	 * Declines to store XMP metadata; IPTC IIM has no XMP dataset.
	 * @param ?string $value The XMP metadata; ignored.
	 * @return bool Whether the value was stored; always false.
	 */
	public function setXMP(?string $value): bool
	{
		return false;
	}

	/**
	 * Decodes the Application RasterizedCaption dataset into an image in the requested
	 * graphics library.  The dataset is a 1-bit 460x128 raster packed column-major,
	 * bottom to top, 7360 bytes in all.
	 * @param ?string $mode The {@see TImageGraphicsMode} to build in; null for the default.
	 * @return null|false|\GdImage|\Imagick The caption image, false when the dataset is
	 *   malformed, or null when absent.
	 */
	public function getRasterizedCaptionImage(?string $mode = null): null|false|\GdImage|\Imagick
	{
		if (!$this->contains(TIPTCTags::RasterizedCaption)) {
			return null;
		}
		$rasterData = $this[TIPTCTags::RasterizedCaption];
		if (strlen($rasterData) !== 7360) {
			return false;
		}
		$rgb = str_repeat("\0", 460 * 128 * 3);
		for ($byteIndex = 0; $byteIndex < 7360; $byteIndex++) {
			$byte = ord($rasterData[$byteIndex]);
			for ($bitIndex = 0, $pixelIndex = $byteIndex * 8; $bitIndex < 8; $bitIndex++, $pixelIndex++) {
				if ($byte & (1 << $bitIndex)) {
					$x = intdiv($pixelIndex, 128);
					$y = 127 - ($pixelIndex % 128);
					$offset = ($y * 460 + $x) * 3;
					$rgb[$offset] = "\xFF";
					$rgb[$offset + 1] = "\xFF";
					$rgb[$offset + 2] = "\xFF";
				}
			}
		}
		return static::GraphicsClass::fromRgbPixels($rgb, 460, 128, $mode);
	}

	/**
	 * Encodes a GD or Imagick image into the Application RasterizedCaption dataset,
	 * resampling it to the 1-bit 460x128 raster the dataset requires.
	 * @param \GdImage|\Imagick $image The caption image.
	 * @param bool $dither Whether to dither the black-and-white reduction. Default true.
	 * @return bool Whether the caption was encoded and stored.
	 */
	public function setRasterizedCaptionImage(\GdImage|\Imagick $image, bool $dither = true): bool
	{
		$innerImage = static::GraphicsClass::resampled($image, 460, 128);
		if ($innerImage === false) {
			return false;
		}
		$mono = static::GraphicsClass::monoPixels($innerImage, $dither);
		if ($mono === false) {
			return false;
		}
		$pixelData = '';
		$byte = 0;
		$bitIndex = 0;
		for ($x = 0; $x < 460; $x++) {
			for ($y = 127; $y >= 0; $y--) {
				$byte |= ord($mono[$y * 460 + $x]) << $bitIndex;
				$bitIndex++;

				if ($bitIndex === 8) {
					$pixelData .= chr($byte);
					$byte = 0;
					$bitIndex = 0;
				}
			}
		}
		$this[TIPTCTags::RasterizedCaption] = $pixelData;
		return true;
	}
}
