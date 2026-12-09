<?php

/**
 * TWAVEMetadata class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/pradosoft/prado
 * @license https://github.com/pradosoft/prado/blob/master/LICENSE
 */

namespace Prado\IO\Image\Meta;

use Prado\IO\Image\TImageChunk;
use Prado\IO\Image\TPrivacyCategory;
use Prado\TComponent;

/**
 * TWAVEMetadata class.
 *
 * One chunk of a WAVE file that carries metadata in a form of its own, read by its
 * published layout so that a scrub cleans it by category ({@see clear()}) rather than
 * removing it whole:
 *
 * - `bext`, the broadcast extension of EBU Tech 3285: fixed fields of text and numbers,
 *   then the coding history.  A field that goes is made zeros, so the chunk keeps its length.
 * - `cart`, the cart chunk of AES46: fixed fields of the same kind, then free text.
 * - `iXML`, the production recorders' XML document, and `axml`, the XML of EBU Tech 3285
 *   supplement 5, which carries EBU Core and the Audio Definition Model of ITU-R BS.2076:
 *   read as XML with the care a packet is read with ({@see TXMP::readDocument()}), each
 *   element and attribute by where it lies.
 * - `id3 ` and `ID3 `, an ID3v2.3 or ID3v2.4 tag: its frames by their ids.  The tag keeps
 *   its length where it can, with the zeros the ID3 specification gives a tag as padding.
 *
 * The labels and notes of a `LIST adtl` list are chunks of the container, and are said
 * what they are by {@see labelCategory()}.
 *
 * Everything such a chunk holds is one of three things: kept, because it describes the
 * sound -- its loudness, its rates, the place of its first sample on the timeline, the
 * layout of its channels -- and held to the form it is defined to have; removed by the
 * {@see TPrivacyCategory} it identifies someone under (one that says facts of several,
 * as the UMID of a broadcast extension does, goes with any of them); or of no purpose
 * known here, which a scrub of {@see TPrivacyCategory::UnknownBlock} removes.  A chunk
 * that does not read as its layout -- shorter than its fixed fields, an XML document that
 * does not parse or is not of its kind, a tag of another version of ID3 -- is not opened
 * at all: its container reports it as a carrier that was not read and removes it whole.
 *
 * The time reference of a broadcast extension, and the samples since midnight an iXML
 * document states, are kept: they are the place of the first sample on the timeline that
 * the sound is cut and synchronized by, a count of samples and never a date, as a movie's
 * timecode is kept.  The date and time of origination go with
 * {@see TPrivacyCategory::Timestamp}.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @see https://tech.ebu.ch/docs/tech/tech3285.pdf
 * @see https://www.gallery.co.uk/ixml/
 * @see https://id3.org/id3v2.4.0-structure
 */
class TWAVEMetadata extends TComponent
{
	/**
	 * @var class-string<TXMP> The class whose reader of XML documents reads the iXML and
	 *   aXML chunks.  A subclass names its own here to have that used instead.
	 */
	public const XmpClass = TXMP::class;

	/** The chunk of the broadcast extension. */
	public const BroadcastType = 'bext';

	/** The cart chunk. */
	public const CartType = 'cart';

	/** The iXML chunk. */
	public const IxmlType = 'iXML';

	/** The aXML chunk. */
	public const AxmlType = 'axml';

	/** @var string[] The chunks that hold an ID3v2 tag. */
	public const Id3Types = ['id3 ', 'ID3 '];

	/** The list type of the labels and notes of cue points. */
	public const LabelListType = 'adtl';

	/** How many bytes the fixed fields of a broadcast extension take: what a `bext` chunk is at the least. */
	public const BroadcastLength = 602;

	/** How many bytes the fixed fields of a cart chunk take: what a `cart` chunk is at the least. */
	public const CartLength = 2048;

	/** A number, as text: what a numeric field of an XML document holds. */
	public const NumberForm = '/\A\s*[-+]?[0-9]{1,20}(?:\.[0-9]{1,20})?\s*\z/';

	/** A rate, as a number or a fraction of two (`24000/1001`). */
	public const RateForm = '/\A\s*[0-9]{1,10}(?:\.[0-9]{1,10})?(?:\s*\/\s*[0-9]{1,10})?\s*\z/';

	/** A word of the vocabulary a field takes: a function, a type, an index. */
	public const WordForm = '/\A\s*[A-Za-z0-9_+\-.]{0,32}\s*\z/';

	/** The version of a format, as digits and points. */
	public const VersionForm = '/\A\s*[0-9]{1,4}(?:\.[0-9]{1,4}){0,3}\s*\z/';

	/** A place of a schema, as the attributes that name one give it. */
	public const SchemaForm = '/\A[A-Za-z0-9_.:\/\-#?=& ]{0,512}\z/';

	/** The language of the content, as a tag of letters and digits. */
	public const LanguageForm = '/\A\s*[A-Za-z]{2,8}(?:[-_][A-Za-z0-9]{1,8}){0,3}\s*\z/';

	/**
	 * What a field of the Audio Definition Model that is kept holds: an id, a reference to
	 * one, a number, a time (`00:00:05.00000`, with `S48000` where it is in samples), a
	 * flag, a coordinate, or the name of a format or a speaker, in a short run of letters,
	 * digits and the marks those use.
	 */
	public const AdmValueForm = '/\A\s*[A-Za-z0-9_.:+\-\/ ]{0,64}\s*\z/';

	/**
	 * @var string[] The fields of the Audio Definition Model that are text a person gives:
	 *   the names and labels of a programme, of its contents and of its objects, which go
	 *   with {@see TPrivacyCategory::Description}.  The names of formats and the labels of
	 *   speakers say how the sound is laid out, and are kept.
	 */
	public const AdmDescriptionNames = [
		'audioProgrammeName', 'audioContentName', 'audioObjectName',
		'audioProgrammeLabel', 'audioContentLabel', 'audioObjectLabel', 'audioComplementaryObjectGroupLabel',
	];

	/**
	 * @var array<string, array{0: int, 1: int, 2: null|int|string, 3: int}> The fixed
	 *   fields of a broadcast extension, by name: where each lies, its length, what it is,
	 *   and the version that defines it.  What it is: the {@see TPrivacyCategory} flags that
	 *   remove it, zero for a number that is kept, or null for bytes the specification
	 *   reserves, which are zeros.  A field of a later version than the chunk's is reserved.
	 *   The UMID is SMPTE 330M's: the material it names, then -- in its extended form --
	 *   when, where and by whom it was made, each under its own category.
	 */
	public const BroadcastFields = [
		'Description' => [0, 256, TPrivacyCategory::Description, 0],
		'Originator' => [256, 32, TPrivacyCategory::Author | TPrivacyCategory::CameraModel, 0],   // who made it, or what recorded it
		'OriginatorReference' => [288, 32, TPrivacyCategory::SerialNumber, 0],
		'OriginationDate' => [320, 10, TPrivacyCategory::Timestamp, 0],
		'OriginationTime' => [330, 8, TPrivacyCategory::Timestamp, 0],
		'TimeReference' => [338, 8, 0, 0],   // the first sample's place on the timeline, in samples
		'Version' => [346, 2, 0, 0],
		'UMID' => [348, 32, TPrivacyCategory::SerialNumber, 1],
		'UMIDTimeDate' => [380, 8, TPrivacyCategory::Timestamp, 1],
		'UMIDSpatialCoordinates' => [388, 12, TPrivacyCategory::Location, 1],
		'UMIDCountryOrganizationUser' => [400, 12, TPrivacyCategory::Author, 1],
		'LoudnessValue' => [412, 2, 0, 2],
		'LoudnessRange' => [414, 2, 0, 2],
		'MaxTruePeakLevel' => [416, 2, 0, 2],
		'MaxMomentaryLoudness' => [418, 2, 0, 2],
		'MaxShortTermLoudness' => [420, 2, 0, 2],
		'Reserved' => [422, 180, null, 0],
	];

	/**
	 * @var int The {@see TPrivacyCategory} flags that remove the coding history of a
	 *   broadcast extension, the text after its fixed fields: the chain of equipment and
	 *   software the sound went through, which names the recorder and often its serial number.
	 */
	public const BroadcastHistory = TPrivacyCategory::Software | TPrivacyCategory::CameraModel;

	/**
	 * @var array<string, array{0: int, 1: int, 2: null|int|string}> The fixed fields of a
	 *   cart chunk, by name: where each lies, its length, and what it is -- the
	 *   {@see TPrivacyCategory} flags that remove it, zero for a number that is kept, a
	 *   pattern its text, the NULs that end it removed, is held to, or null for bytes the
	 *   specification reserves.  The post timers are eight of a usage of four characters
	 *   and a sample count ({@see CartTimerForm}).
	 */
	public const CartFields = [
		'Version' => [0, 4, '/\A(?:[0-9]{4})?\z/'],
		'Title' => [4, 64, TPrivacyCategory::Description],
		'Artist' => [68, 64, TPrivacyCategory::Author],
		'CutID' => [132, 64, TPrivacyCategory::SerialNumber],
		'ClientID' => [196, 64, TPrivacyCategory::Author],
		'Category' => [260, 64, TPrivacyCategory::Description],
		'Classification' => [324, 64, TPrivacyCategory::Description],
		'OutCue' => [388, 64, TPrivacyCategory::Description],
		'StartDate' => [452, 10, TPrivacyCategory::Timestamp],
		'StartTime' => [462, 8, TPrivacyCategory::Timestamp],
		'EndDate' => [470, 10, TPrivacyCategory::Timestamp],
		'EndTime' => [480, 8, TPrivacyCategory::Timestamp],
		'ProducerAppID' => [488, 64, TPrivacyCategory::Software],
		'ProducerAppVersion' => [552, 64, TPrivacyCategory::Software],
		'UserDef' => [616, 64, TPrivacyCategory::Description],
		'LevelReference' => [680, 4, 0],
		'PostTimer' => [684, 64, 0],
		'Reserved' => [748, 276, null],
		'URL' => [1024, 1024, TPrivacyCategory::Description],
	];

	/** @var int The {@see TPrivacyCategory} flags that remove the tag text of a cart chunk, the free text after its fixed fields. */
	public const CartText = TPrivacyCategory::Description;

	/** What the usage of a post timer of a cart chunk is: four letters, digits or spaces, or none. */
	public const CartTimerForm = '/\A(?:[A-Za-z0-9 ]{4}|\0{4})\z/';

	/**
	 * @var array<string, int|string|true> What each element and attribute of an iXML
	 *   document is, by its path from the root: the {@see TPrivacyCategory} flags that
	 *   remove it, zero for an element that holds others and is kept, or the pattern the
	 *   text of a kept field is held to.  An element or attribute not named here is of no
	 *   known purpose: among them the vendors' sections, and the sound working group's
	 *   `ASWG`, whose many fields are not listed.
	 */
	public const IxmlFields = [
		'BWFXML' => 0,
		'BWFXML/IXML_VERSION' => self::VersionForm,
		'BWFXML/PROJECT' => TPrivacyCategory::Description,
		'BWFXML/SCENE' => TPrivacyCategory::Description,
		'BWFXML/TAPE' => TPrivacyCategory::Description,
		'BWFXML/TAKE' => TPrivacyCategory::Description,
		'BWFXML/TAKE_TYPE' => TPrivacyCategory::Description,
		'BWFXML/CIRCLED' => TPrivacyCategory::Description,
		'BWFXML/NO_GOOD' => TPrivacyCategory::Description,
		'BWFXML/FALSE_START' => TPrivacyCategory::Description,
		'BWFXML/WILD_TRACK' => TPrivacyCategory::Description,
		'BWFXML/NOTE' => TPrivacyCategory::Description,
		'BWFXML/USER' => TPrivacyCategory::Description,
		'BWFXML/FILE_UID' => TPrivacyCategory::SerialNumber,
		'BWFXML/UBITS' => TPrivacyCategory::Timestamp,   // the user bits of the timecode, which recorders set to the date
		'BWFXML/SPEED' => 0,
		'BWFXML/SPEED/NOTE' => TPrivacyCategory::Description,
		'BWFXML/SPEED/MASTER_SPEED' => self::RateForm,
		'BWFXML/SPEED/CURRENT_SPEED' => self::RateForm,
		'BWFXML/SPEED/TIMECODE_RATE' => self::RateForm,
		'BWFXML/SPEED/TIMECODE_FLAG' => '/\A\s*N?DF\s*\z/',
		'BWFXML/SPEED/FILE_SAMPLE_RATE' => self::RateForm,
		'BWFXML/SPEED/AUDIO_BIT_DEPTH' => self::NumberForm,
		'BWFXML/SPEED/DIGITIZER_SAMPLE_RATE' => self::RateForm,
		'BWFXML/SPEED/TIMESTAMP_SAMPLES_SINCE_MIDNIGHT_HI' => self::NumberForm,
		'BWFXML/SPEED/TIMESTAMP_SAMPLES_SINCE_MIDNIGHT_LO' => self::NumberForm,
		'BWFXML/SPEED/TIMESTAMP_SAMPLE_RATE' => self::RateForm,
		'BWFXML/SYNC_POINT_LIST' => 0,
		'BWFXML/SYNC_POINT_LIST/SYNC_POINT_COUNT' => self::NumberForm,
		'BWFXML/SYNC_POINT_LIST/SYNC_POINT' => 0,
		'BWFXML/SYNC_POINT_LIST/SYNC_POINT/SYNC_POINT_TYPE' => self::WordForm,
		'BWFXML/SYNC_POINT_LIST/SYNC_POINT/SYNC_POINT_FUNCTION' => self::WordForm,
		'BWFXML/SYNC_POINT_LIST/SYNC_POINT/SYNC_POINT_COMMENT' => TPrivacyCategory::Description,
		'BWFXML/SYNC_POINT_LIST/SYNC_POINT/SYNC_POINT_LOW' => self::NumberForm,
		'BWFXML/SYNC_POINT_LIST/SYNC_POINT/SYNC_POINT_HIGH' => self::NumberForm,
		'BWFXML/SYNC_POINT_LIST/SYNC_POINT/SYNC_POINT_EVENT_DURATION' => self::NumberForm,
		'BWFXML/HISTORY' => 0,
		'BWFXML/HISTORY/ORIGINAL_FILENAME' => TPrivacyCategory::Description,
		'BWFXML/HISTORY/PARENT_FILENAME' => TPrivacyCategory::Description,
		'BWFXML/HISTORY/PARENT_UID' => TPrivacyCategory::SerialNumber,
		'BWFXML/FILE_SET' => 0,
		'BWFXML/FILE_SET/TOTAL_FILES' => self::NumberForm,
		'BWFXML/FILE_SET/FAMILY_UID' => TPrivacyCategory::SerialNumber,
		'BWFXML/FILE_SET/FAMILY_NAME' => TPrivacyCategory::Description,
		'BWFXML/FILE_SET/FILE_SET_INDEX' => self::WordForm,
		'BWFXML/FILE_SET/FILE_SET_START_TIME_HI' => self::NumberForm,
		'BWFXML/FILE_SET/FILE_SET_START_TIME_LO' => self::NumberForm,
		'BWFXML/TRACK_LIST' => 0,
		'BWFXML/TRACK_LIST/TRACK_COUNT' => self::NumberForm,
		'BWFXML/TRACK_LIST/TRACK' => 0,
		'BWFXML/TRACK_LIST/TRACK/CHANNEL_INDEX' => self::NumberForm,
		'BWFXML/TRACK_LIST/TRACK/INTERLEAVE_INDEX' => self::NumberForm,
		'BWFXML/TRACK_LIST/TRACK/NAME' => TPrivacyCategory::Description,   // the microphone of a person, by the person's name
		'BWFXML/TRACK_LIST/TRACK/FUNCTION' => self::WordForm,
		'BWFXML/BEXT' => 0,
		'BWFXML/BEXT/BWF_DESCRIPTION' => TPrivacyCategory::Description,
		'BWFXML/BEXT/BWF_ORIGINATOR' => TPrivacyCategory::Author | TPrivacyCategory::CameraModel,
		'BWFXML/BEXT/BWF_ORIGINATOR_REFERENCE' => TPrivacyCategory::SerialNumber,
		'BWFXML/BEXT/BWF_ORIGINATION_DATE' => TPrivacyCategory::Timestamp,
		'BWFXML/BEXT/BWF_ORIGINATION_TIME' => TPrivacyCategory::Timestamp,
		'BWFXML/BEXT/BWF_TIME_REFERENCE_LOW' => self::NumberForm,
		'BWFXML/BEXT/BWF_TIME_REFERENCE_HIGH' => self::NumberForm,
		'BWFXML/BEXT/BWF_VERSION' => self::NumberForm,
		'BWFXML/BEXT/BWF_UMID' => TPrivacyCategory::SerialNumber | TPrivacyCategory::Timestamp | TPrivacyCategory::Location | TPrivacyCategory::Author,
		'BWFXML/BEXT/BWF_RESERVED' => '/\A[0\s]*\z/',
		'BWFXML/BEXT/BWF_CODING_HISTORY' => self::BroadcastHistory,
		'BWFXML/BEXT/BWF_LOUDNESS_VALUE' => self::NumberForm,
		'BWFXML/BEXT/BWF_LOUDNESS_RANGE' => self::NumberForm,
		'BWFXML/BEXT/BWF_MAX_TRUE_PEAK_LEVEL' => self::NumberForm,
		'BWFXML/BEXT/BWF_MAX_MOMENTARY_LOUDNESS' => self::NumberForm,
		'BWFXML/BEXT/BWF_MAX_SHORT_TERM_LOUDNESS' => self::NumberForm,
		'BWFXML/LOCATION' => 0,
		'BWFXML/LOCATION/LOCATION_NAME' => TPrivacyCategory::Location,
		'BWFXML/LOCATION/LOCATION_GPS' => TPrivacyCategory::Location,
		'BWFXML/LOCATION/LOCATION_ALTITUDE' => TPrivacyCategory::Location,
		'BWFXML/LOCATION/LOCATION_TYPE' => TPrivacyCategory::Location,
		'BWFXML/LOCATION/LOCATION_TIME' => TPrivacyCategory::Timestamp,
	];

	/**
	 * @var array<string, int|string|true> What each element and attribute of an aXML
	 *   document of EBU Core is, by its path from the root and by the local name of each
	 *   step, as {@see IxmlFields} says it of iXML.  The Audio Definition Model under
	 *   `audioFormatExtended` (`true`) is the sound's layout and is gone through by
	 *   {@see AdmDescriptionNames} and {@see AdmValueForm}.  The other parts of a format
	 *   (the file's name and place among them) are of no known purpose here.
	 */
	public const AxmlFields = [
		'ebuCoreMain' => 0,
		'ebuCoreMain/@version' => self::VersionForm,
		'ebuCoreMain/@schema' => self::SchemaForm,
		'ebuCoreMain/@schemaLocation' => self::SchemaForm,
		'ebuCoreMain/@lang' => self::LanguageForm,
		'ebuCoreMain/@dateLastModified' => TPrivacyCategory::Timestamp,
		'ebuCoreMain/@timeLastModified' => TPrivacyCategory::Timestamp,
		'ebuCoreMain/@documentId' => TPrivacyCategory::SerialNumber,
		'ebuCoreMain/metadataProvider' => TPrivacyCategory::Author,
		'ebuCoreMain/coreMetadata' => 0,
		'ebuCoreMain/coreMetadata/title' => TPrivacyCategory::Description,
		'ebuCoreMain/coreMetadata/alternativeTitle' => TPrivacyCategory::Description,
		'ebuCoreMain/coreMetadata/creator' => TPrivacyCategory::Author,
		'ebuCoreMain/coreMetadata/subject' => TPrivacyCategory::Description,
		'ebuCoreMain/coreMetadata/description' => TPrivacyCategory::Description,
		'ebuCoreMain/coreMetadata/publisher' => TPrivacyCategory::Author,
		'ebuCoreMain/coreMetadata/contributor' => TPrivacyCategory::Author,
		'ebuCoreMain/coreMetadata/date' => TPrivacyCategory::Timestamp,
		'ebuCoreMain/coreMetadata/type' => TPrivacyCategory::Description,
		'ebuCoreMain/coreMetadata/identifier' => TPrivacyCategory::SerialNumber,
		'ebuCoreMain/coreMetadata/source' => TPrivacyCategory::Description,
		'ebuCoreMain/coreMetadata/language' => TPrivacyCategory::Description,
		'ebuCoreMain/coreMetadata/relation' => TPrivacyCategory::Description,
		'ebuCoreMain/coreMetadata/isVersionOf' => TPrivacyCategory::Description,
		'ebuCoreMain/coreMetadata/isPartOf' => TPrivacyCategory::Description,
		'ebuCoreMain/coreMetadata/coverage' => TPrivacyCategory::Location | TPrivacyCategory::Timestamp,   // where and when the content is set
		'ebuCoreMain/coreMetadata/rights' => TPrivacyCategory::Author,
		'ebuCoreMain/coreMetadata/version' => TPrivacyCategory::Description,
		'ebuCoreMain/coreMetadata/publicationHistory' => TPrivacyCategory::Timestamp,
		'ebuCoreMain/coreMetadata/planning' => TPrivacyCategory::Description,
		'ebuCoreMain/coreMetadata/rating' => TPrivacyCategory::Description,
		'ebuCoreMain/coreMetadata/part' => TPrivacyCategory::Description,
		'ebuCoreMain/coreMetadata/format' => 0,
		'ebuCoreMain/coreMetadata/format/@formatId' => self::WordForm,
		'ebuCoreMain/coreMetadata/format/@formatName' => TPrivacyCategory::Description,
		'ebuCoreMain/coreMetadata/format/@formatDefinition' => TPrivacyCategory::Description,
		'ebuCoreMain/coreMetadata/format/audioFormatExtended' => true,
	];

	/**
	 * @var array<int, string[]> The frames of an ID3v2.3 or ID3v2.4 tag each flag removes,
	 *   by id.  A picture or a file a tag holds is a file of its own, with whatever
	 *   metadata that holds, and is an unread carrier.
	 */
	public const Id3PrivacyFrames = [
		TPrivacyCategory::Description => [
			'TIT1', 'TIT2', 'TIT3', 'TALB', 'TOAL', 'TSST', 'TCON', 'TMOO', 'TMED', 'TFLT', 'TRCK', 'TPOS', 'TCMP',
			'TSOA', 'TSOT', 'TXXX', 'TOFN', 'TCAT', 'TDES', 'TKWD', 'WFED', 'GRP1', 'MVNM', 'MVIN',
			'COMM', 'USLT', 'SYLT', 'PCNT', 'CHAP', 'CTOC',
		],
		TPrivacyCategory::Author => [
			'TPE1', 'TPE2', 'TPE3', 'TPE4', 'TCOM', 'TEXT', 'TOLY', 'TOPE', 'TENC', 'TPUB', 'TOWN', 'TRSN', 'TRSO',
			'TCOP', 'TPRO', 'TSOP', 'TSO2', 'TSOC', 'IPLS', 'TIPL', 'TMCL', 'USER', 'OWNE', 'COMR', 'POPM',
			'ENCR', 'GRID', 'AENC', 'WCOM', 'WCOP', 'WOAF', 'WOAR', 'WOAS', 'WORS', 'WPAY', 'WPUB', 'WXXX',
		],
		TPrivacyCategory::Timestamp => ['TDRC', 'TDRL', 'TDEN', 'TDOR', 'TDTG', 'TYER', 'TDAT', 'TIME', 'TORY', 'TRDA'],
		TPrivacyCategory::Software => ['TSSE'],
		TPrivacyCategory::SerialNumber => ['UFID', 'TSRC', 'MCDI', 'TGID'],
		TPrivacyCategory::UnreadCarrier => ['APIC', 'GEOB'],
	];

	/**
	 * @var array<string, ?string> The frames of an ID3 tag that describe the sound and are
	 *   kept, with the pattern the text of a text frame is held to, or null for a frame of
	 *   numbers in a layout of its own: the tempo, the length, the key, the language, the
	 *   delay and the size, and the adjustments of volume and equalization, the timing
	 *   codes and the tables a player seeks by.
	 */
	public const Id3KeptFrames = [
		'TBPM' => self::NumberForm,
		'TLEN' => self::NumberForm,
		'TDLY' => self::NumberForm,
		'TSIZ' => self::NumberForm,
		'TKEY' => '/\A[A-Ga-g][b#]?m?\z|\Ao\z/',
		'TLAN' => '/\A[A-Za-z]{3}(?:\0[A-Za-z]{3})*\z/',
		'RVA2' => null, 'RVAD' => null, 'EQU2' => null, 'EQUA' => null, 'RVRB' => null, 'MLLT' => null,
		'SYTC' => null, 'ETCO' => null, 'SEEK' => null, 'ASPI' => null, 'POSS' => null, 'RBUF' => null,
	];

	/**
	 * @var array<int, string[]> The chunks of a `LIST adtl` list each flag removes: the
	 *   label of a cue point, its note and its labelled text, which are what someone wrote
	 *   about the sound; and a file kept beside a cue point, which is an unread carrier.  A
	 *   chunk of any other id is of no known purpose.
	 */
	public const LabelChunks = [
		TPrivacyCategory::Description => ['labl', 'note', 'ltxt'],
		TPrivacyCategory::UnreadCarrier => ['file'],
	];

	/** @var string The type of the chunk. */
	private string $_type;

	/** @var bool Whether the numbers of the chunk are big-endian, as in a `RIFX` file. */
	private bool $_bigEndian;

	/** @var string The bytes of a chunk of fixed fields or of an ID3 tag, as they now are. */
	private string $_data;

	/** @var ?\DOMDocument The document of an XML chunk. */
	private ?\DOMDocument $_dom = null;

	/**
	 * Constructs the metadata of a chunk; {@see read()} is how one is opened.
	 * @param string $type The chunk type.
	 * @param string $data The bytes the chunk holds.
	 * @param bool $bigEndian Whether its numbers are big-endian. Default false.
	 */
	final public function __construct(string $type, string $data, bool $bigEndian = false)
	{
		$this->_type = $type;
		$this->_data = $data;
		$this->_bigEndian = $bigEndian;
		parent::__construct();
	}

	/**
	 * Tells whether a chunk type is one this class reads.
	 * @param string $type The four-character chunk type.
	 * @return bool Whether it is `bext`, `cart`, `iXML`, `axml` or an ID3 chunk.
	 */
	public static function isReadType(string $type): bool
	{
		return in_array($type, [self::BroadcastType, self::CartType, self::IxmlType, self::AxmlType, ...self::Id3Types], true);
	}

	/**
	 * Reads a chunk by its layout.
	 * @param string $type The four-character chunk type.
	 * @param string $data The bytes the chunk holds.
	 * @param ?int $held The bytes held that the chunk was read out of, which an XML
	 *   document is opened beside ({@see TXMP::readDocument()}); null for its own length.
	 * @param bool $bigEndian Whether its numbers are big-endian. Default false.
	 * @return ?static The metadata, or null where the type is not one this class reads or
	 *   the bytes do not read as its layout.
	 */
	public static function read(string $type, string $data, ?int $held = null, bool $bigEndian = false): ?static
	{
		$metadata = new static($type, $data, $bigEndian);
		return $metadata->open($held) ? $metadata : null;
	}

	/**
	 * Says what a chunk of a `LIST adtl` list is to a scrub ({@see LabelChunks}).
	 * @param TImageChunk $chunk The chunk.
	 * @return int The {@see TPrivacyCategory} flag that removes it, or
	 *   {@see TPrivacyCategory::UnknownBlock} for a chunk of no known purpose.
	 */
	public static function labelCategory(TImageChunk $chunk): int
	{
		foreach (self::LabelChunks as $category => $ids) {
			if (in_array($chunk->getType(), $ids, true)) {
				return $category;
			}
		}
		return TPrivacyCategory::UnknownBlock;
	}

	/**
	 * Opens the chunk: the fixed fields are there, the document parses and is of its kind,
	 * or the tag is one of ID3v2.3 or ID3v2.4.
	 * @param ?int $held The bytes held that the chunk was read out of.
	 * @return bool Whether it reads.
	 */
	protected function open(?int $held): bool
	{
		switch ($this->_type) {
			case self::BroadcastType:
				return strlen($this->_data) >= self::BroadcastLength;
			case self::CartType:
				return strlen($this->_data) >= self::CartLength;
			case self::IxmlType:
			case self::AxmlType:
				$read = static::XmpClass::readDocument($this->_data, $held);
				$root = $this->_type === self::IxmlType ? 'BWFXML' : 'ebuCoreMain';
				if ($read === null || $read[0]->documentElement?->localName !== $root) {
					return false;
				}
				$this->_dom = $read[0];
				$this->_data = '';
				return true;
			default:
				return in_array($this->_type, self::Id3Types, true) && self::readId3Header($this->_data) !== null;
		}
	}

	/**
	 * Reports what the chunk holds that is not read: nothing is changed.
	 * @return array<string, array{0: int, 1: int, 2: int, 3: string}> By name: the
	 *   {@see TPrivacyCategory::Unread} flag, how many parts, how many bytes, and what they are.
	 */
	public function getUnread(): array
	{
		$unread = [];
		foreach ($this->findParts() as [$flag, $name, $bytes]) {
			if ($name !== null) {
				$unread[$name] ??= [$flag, 0, 0, self::describe($name)];
				$unread[$name][1]++;
				$unread[$name][2] += $bytes;
			}
		}
		return $unread;
	}

	/**
	 * Removes the fields of the categories asked for, and the parts of no known purpose
	 * or not read where their flag is asked for.  A fixed field is made zeros; an element
	 * or attribute of an XML document, or a frame of a tag, leaves it.
	 * @param int $types The {@see TPrivacyCategory} flags.
	 * @param ?string $name The name of the parts to remove, as {@see getUnread()} gives
	 *   them; null for every part of those flags.
	 * @return int How many fields and parts were removed.
	 */
	public function clear(int $types, ?string $name = null): int
	{
		$parts = $this->findParts();
		$cut = array_filter($parts, static fn (array $part): bool => ($part[0] & $types) !== 0 && ($name === null || $part[1] === $name));
		if ($cut === []) {
			return 0;
		}
		if ($this->_dom !== null) {
			foreach ($cut as [, , , $node]) {
				if ($node instanceof \DOMAttr) {
					$node->ownerElement?->removeAttributeNode($node);
				} else {
					$node->parentNode?->removeChild($node);
				}
			}
		} elseif (in_array($this->_type, self::Id3Types, true)) {
			$this->_data = $this->rebuildId3($parts, $cut);
		} else {
			foreach ($cut as [, , , [$at, $length]]) {
				$this->_data = substr_replace($this->_data, str_repeat("\0", $length), $at, $length);
			}
		}
		return count($cut);
	}

	/**
	 * Returns the bytes of the chunk as they now are.  An XML document that was changed
	 * is written as UTF-8 with the declaration that says so.
	 * @return string The bytes.
	 */
	public function toBinary(): string
	{
		if ($this->_dom === null) {
			return $this->_data;
		}
		$this->_dom->encoding = 'UTF-8';
		return (string) $this->_dom->saveXML();
	}

	/**
	 * Says what the parts of a name are, as a report gives it.
	 * @param string $name The name, ending with what it is.
	 * @return string What they are.
	 */
	protected static function describe(string $name): string
	{
		return match (true) {
			str_ends_with($name, 'defined to') => 'past what the field is defined to hold',
			str_ends_with($name, 'not read') => 'a picture or a file of its own, whose metadata is not read',
			default => 'not a field this library knows',
		};
	}

	/**
	 * Goes through the chunk once and says, for each part that is not kept, what it is.
	 * The parts are given in the same order every time for the same bytes, so that a
	 * place given once names the same part when the chunk is gone through again.
	 * @return array<int, array{0: int, 1: ?string, 2: int, 3: mixed}> By place: the
	 *   {@see TPrivacyCategory} flags that remove it, the name it is reported under (null
	 *   for one removed by a category of fact, which is not reported), its length in
	 *   bytes, and where it is: a node of a document, a run of bytes as an offset and a
	 *   length, or a frame of a tag.
	 */
	protected function findParts(): array
	{
		if ($this->_dom !== null) {
			$parts = [];
			$root = $this->_dom->documentElement;
			$table = $this->_type === self::IxmlType ? self::IxmlFields : self::AxmlFields;
			foreach ($this->_dom->childNodes as $child) {
				if ($child !== $root) {
					$parts[] = $this->unknownNode($child);
				}
			}
			$this->walkElement($root, $root->localName, $table, $parts);
			return $parts;
		}
		return match ($this->_type) {
			self::BroadcastType => $this->findFixedParts(self::BroadcastFields, self::BroadcastLength, self::BroadcastHistory),
			self::CartType => $this->findFixedParts(self::CartFields, self::CartLength, self::CartText),
			default => $this->findId3Parts(),
		};
	}

	/**
	 * Goes through the fixed fields of a broadcast extension or a cart chunk, and the text
	 * that follows them.
	 * @param array<string, array> $fields The fields, as {@see BroadcastFields} or {@see CartFields}.
	 * @param int $length Where the fixed fields end.
	 * @param int $text The flags that remove the text after them.
	 * @return array<int, array{0: int, 1: ?string, 2: int, 3: array{0: int, 1: int}}> The
	 *   parts that are not kept, as {@see findParts()} gives them: a run of bytes each.
	 */
	protected function findFixedParts(array $fields, int $length, int $text): array
	{
		$prefix = $this->_type;
		$version = $this->_type !== self::BroadcastType ? 0 : (int) unpack($this->_bigEndian ? 'n' : 'v', $this->_data, 346)[1];
		$parts = [];
		foreach ($fields as $name => [$at, $size, $what]) {
			$since = $fields[$name][3] ?? 0;
			$bytes = substr($this->_data, $at, $size);
			$empty = trim($bytes, "\0") === '';
			if ($what === null || $since > $version) {
				if (!$empty) {
					$parts[] = [TPrivacyCategory::UnknownBlock, "$prefix fields of unknown purpose", $size, [$at, $size]];
				}
			} elseif (is_int($what) && $what > 0) {
				if (!$empty) {
					$parts[] = [$what, null, $size, [$at, $size]];
				}
			} elseif ($name === 'PostTimer') {
				for ($timer = 0; $timer < $size; $timer += 8) {
					if (preg_match(self::CartTimerForm, substr($bytes, $timer, 4)) !== 1) {
						$parts[] = [TPrivacyCategory::UnknownBlock, "$prefix fields holding other than they are defined to", 8, [$at + $timer, 8]];
					}
				}
			} elseif (is_string($what) && preg_match($what, rtrim($bytes, "\0")) !== 1) {
				$parts[] = [TPrivacyCategory::UnknownBlock, "$prefix fields holding other than they are defined to", $size, [$at, $size]];
			}
		}
		$rest = strlen($this->_data) - $length;
		if ($rest > 0 && trim(substr($this->_data, $length), "\0") !== '') {
			$parts[] = [$text, null, $rest, [$length, $rest]];
		}
		return $parts;
	}

	/**
	 * Goes through an element of an XML document and what it holds, by the table of its
	 * kind: an element or attribute the table does not name is of no known purpose, and
	 * so are comments, processing instructions and text in an element that holds others.
	 * @param \DOMElement $element The element, which is kept.
	 * @param string $path Its path from the root.
	 * @param array<string, int|string|true> $table What each path is.
	 * @param array<int, array> $parts The parts that are not kept, by reference.
	 */
	protected function walkElement(\DOMElement $element, string $path, array $table, array &$parts): void
	{
		foreach ($element->attributes as $attribute) {
			$what = $table["$path/@" . $attribute->localName] ?? null;
			if (is_string($what)) {
				$this->addHeld($parts, $attribute, $what, $attribute->value);
			} else {
				$parts[] = is_int($what) ? [$what, null, $this->nodeLength($attribute), $attribute] : $this->unknownNode($attribute);
			}
		}
		foreach ($element->childNodes as $child) {
			if (!$child instanceof \DOMElement) {
				if (!$child instanceof \DOMText || trim($child->data) !== '') {
					$parts[] = $this->unknownNode($child);
				}
				continue;
			}
			$childPath = $path . '/' . $child->localName;
			$what = $table[$childPath] ?? null;
			if ($what === true) {
				$this->walkAdm($child, $parts);
			} elseif ($what === 0) {
				$this->walkElement($child, $childPath, $table, $parts);
			} elseif (is_int($what)) {
				$parts[] = [$what, null, $this->nodeLength($child), $child];
			} elseif ($what === null || $child->attributes->length > 0 || !self::holdsTextAlone($child)) {
				$parts[] = $this->unknownNode($child);
			} else {
				$this->addHeld($parts, $child, $what, $child->textContent);
			}
		}
	}

	/**
	 * Tells whether an element holds text and nothing else: no element, comment or
	 * processing instruction, any of which a field of text has no place for.
	 * @param \DOMElement $element The element.
	 * @return bool Whether it does.
	 */
	protected static function holdsTextAlone(\DOMElement $element): bool
	{
		foreach ($element->childNodes as $child) {
			if (!$child instanceof \DOMText) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Goes through an element of the Audio Definition Model and what it holds: the names
	 * and labels a person gives ({@see AdmDescriptionNames}) go with the descriptions,
	 * and every other attribute, and the text of every element that holds no other, is
	 * held to {@see AdmValueForm}.
	 * @param \DOMElement $element The element.
	 * @param array<int, array> $parts The parts that are not kept, by reference.
	 */
	protected function walkAdm(\DOMElement $element, array &$parts): void
	{
		foreach ($element->attributes as $attribute) {
			if (in_array($attribute->localName, self::AdmDescriptionNames, true)) {
				$parts[] = [TPrivacyCategory::Description, null, $this->nodeLength($attribute), $attribute];
			} else {
				$this->addHeld($parts, $attribute, self::AdmValueForm, $attribute->value);
			}
		}
		$leaf = $element->firstElementChild === null;
		foreach ($element->childNodes as $child) {
			if ($child instanceof \DOMElement) {
				if (in_array($child->localName, self::AdmDescriptionNames, true)) {
					$parts[] = [TPrivacyCategory::Description, null, $this->nodeLength($child), $child];
				} else {
					$this->walkAdm($child, $parts);
				}
			} elseif ($child instanceof \DOMText && $leaf) {
				$this->addHeld($parts, $child, self::AdmValueForm, $child->data);
			} elseif (!$child instanceof \DOMText || trim($child->data) !== '') {
				$parts[] = $this->unknownNode($child);
			}
		}
	}

	/**
	 * Gives a node of no known purpose as a part.
	 * @param \DOMNode $node The node.
	 * @return array{0: int, 1: string, 2: int, 3: \DOMNode} The part.
	 */
	protected function unknownNode(\DOMNode $node): array
	{
		return [TPrivacyCategory::UnknownBlock, $this->_type . ' fields of unknown purpose', $this->nodeLength($node), $node];
	}

	/**
	 * Holds a kept node to the form of its text, and gives it as a part where it does
	 * not hold what it is defined to.
	 * @param array<int, array> $parts The parts that are not kept, by reference.
	 * @param \DOMNode $node The node.
	 * @param string $form The pattern its text is held to.
	 * @param string $text Its text.
	 */
	protected function addHeld(array &$parts, \DOMNode $node, string $form, string $text): void
	{
		if (preg_match($form, $text) !== 1) {
			$parts[] = [TPrivacyCategory::UnknownBlock, $this->_type . ' fields holding other than they are defined to', $this->nodeLength($node), $node];
		}
	}

	/**
	 * Measures a node as the document writes it.
	 * @param \DOMNode $node The node.
	 * @return int Its length in bytes.
	 */
	protected function nodeLength(\DOMNode $node): int
	{
		return strlen((string) $node->ownerDocument?->saveXML($node));
	}

	//
	// ─── ID3 ─────────────────────────────────────────────────────────────────
	//

	/**
	 * Reads the header of an ID3v2.3 or ID3v2.4 tag.  Its size is a number of 28 bits in
	 * four bytes of seven, and the tag is to lie whole in the chunk, with the footer an
	 * ID3v2.4 tag may end with.  An ID3v2.3 tag that says its bytes were made safe from
	 * reading as a synchronization (`FF` followed by a zero byte where `FF` stood) is
	 * given back as they were; an ID3v2.4 tag says that of each frame, whose length is
	 * of the bytes as they are.  An extended header is stepped over.
	 * @param string $data The bytes of the chunk.
	 * @return ?array{0: int, 1: int, 2: string, 3: int, 4: int} The version, the flags,
	 *   the frames and padding, where the frames begin in them, and where the tag ends in
	 *   the chunk; null for bytes that are no such tag.
	 */
	protected static function readId3Header(string $data): ?array
	{
		if (strlen($data) < 10 || !str_starts_with($data, 'ID3')) {
			return null;
		}
		$version = ord($data[3]);
		$flags = ord($data[5]);
		$size = self::readSyncSafe(substr($data, 6, 4));
		$end = 10 + (int) $size + ($version === 4 && ($flags & 0x10) ? 10 : 0);
		if (($version !== 3 && $version !== 4) || $size === null || $end > strlen($data)) {
			return null;
		}
		$body = substr($data, 10, $size);
		if ($version === 3 && ($flags & 0x80)) {
			$body = str_replace("\xFF\x00", "\xFF", $body);
		}
		$start = 0;
		if ($flags & 0x40) {
			// Its length, which an ID3v2.3 tag states without its own four bytes.
			if (strlen($body) < 4) {
				return null;
			}
			$start = $version === 3 ? 4 + (int) unpack('N', $body)[1] : (int) self::readSyncSafe(substr($body, 0, 4));
			if ($start < ($version === 3 ? 10 : 6) || $start > strlen($body)) {
				return null;
			}
		}
		return [$version, $flags, $body, $start, $end];
	}

	/**
	 * Reads a number of four bytes of seven bits each.
	 * @param string $bytes The four bytes.
	 * @return ?int The number, or null where a byte has its high bit set.
	 */
	protected static function readSyncSafe(string $bytes): ?int
	{
		if (preg_match('/[\x80-\xFF]/', $bytes) === 1) {
			return null;
		}
		[, $a, $b, $c, $d] = unpack('C4', $bytes);
		return $a << 21 | $b << 14 | $c << 7 | $d;
	}

	/**
	 * Writes a number as four bytes of seven bits each.
	 * @param int $value The number, under 2^28.
	 * @return string The four bytes.
	 */
	protected static function writeSyncSafe(int $value): string
	{
		return pack('C4', $value >> 21 & 0x7F, $value >> 14 & 0x7F, $value >> 7 & 0x7F, $value & 0x7F);
	}

	/**
	 * Goes through the frames of the tag, a frame at a time and each step past ten bytes
	 * at the least, and says of each that is not kept what it is ({@see Id3PrivacyFrames},
	 * {@see Id3KeptFrames}).  The frames end where the padding begins, at a zero byte, or
	 * at the first that is no frame; what follows them is padding, and what is not zeros
	 * there, or after the tag in the chunk, is of no known purpose.
	 * @return array<int, array{0: int, 1: ?string, 2: int, 3: array{0: int, 1: int}}> The
	 *   parts that are not kept, as {@see findParts()} gives them: a frame by its place in
	 *   the frames, or a run of bytes, as an offset and a length; a run after the tag lies
	 *   at an offset past the frames by where the tag ends.
	 */
	protected function findId3Parts(): array
	{
		[$version, , $body, $at, $end] = (array) self::readId3Header($this->_data);
		$parts = [];
		$length = strlen($body);
		while ($at + 10 <= $length && preg_match('/\A[A-Z0-9]{4}\z/', $id = substr($body, $at, 4)) === 1) {
			$size = $version === 4 ? self::readSyncSafe(substr($body, $at + 4, 4)) : (int) unpack('N', $body, $at + 4)[1];
			if ($size === null || $at + 10 + $size > $length) {
				break;
			}
			$part = $this->classifyFrame($id, ord($body[$at + 9]), substr($body, $at + 10, $size));
			if ($part !== null) {
				$parts[] = [$part[0], $part[1], 10 + $size, [$at, 10 + $size]];
			}
			$at += 10 + $size;
		}
		if ($at < $length && trim(substr($body, $at), "\0") !== '') {
			$parts[] = [TPrivacyCategory::UnknownBlock, 'ID3 fields of unknown purpose', $length - $at, [$at, $length - $at]];
		}
		$after = strlen($this->_data) - $end;
		if ($after > 0 && trim(substr($this->_data, $end), "\0") !== '') {
			$parts[] = [TPrivacyCategory::UnknownBlock, 'ID3 fields of unknown purpose', $after, [$length + $end, $after]];
		}
		return $parts;
	}

	/**
	 * Says what a frame of a tag is to a scrub.
	 * @param string $id The four-character frame id.
	 * @param int $format The second byte of its flags, which says how its bytes are stored.
	 * @param string $payload The bytes it holds.
	 * @return ?array{0: int, 1: ?string} The flags that remove it and the name it is
	 *   reported under, or null for a frame that is kept.
	 */
	protected function classifyFrame(string $id, int $format, string $payload): ?array
	{
		foreach (self::Id3PrivacyFrames as $category => $ids) {
			if (in_array($id, $ids, true)) {
				return [$category, $category === TPrivacyCategory::UnreadCarrier ? 'ID3 pictures and files not read' : null];
			}
		}
		if (!array_key_exists($id, self::Id3KeptFrames)) {
			return [TPrivacyCategory::UnknownBlock, 'ID3 fields of unknown purpose'];
		}
		$form = self::Id3KeptFrames[$id];
		// Compressed, encrypted, grouped or made safe from synchronization, a frame's text
		// is not where a frame of text has it: any flag of how it is stored says so.
		if ($form === null || ($format === 0 && in_array($payload[0] ?? '', ["\0", "\3"], true) && preg_match($form, rtrim(substr($payload, 1), "\0")) === 1)) {
			return null;
		}
		return [TPrivacyCategory::UnknownBlock, 'ID3 fields holding other than they are defined to'];
	}

	/**
	 * Writes the tag again without the parts that are cut.  The frames that stay keep
	 * their bytes; the tag keeps its length with the zeros ID3 gives a tag as padding,
	 * but for an ID3v2.4 tag with a footer, which is not to have padding and is written
	 * as long as what it holds.  An extended header is not written, since what it states
	 * -- a checksum of the frames, the padding -- no longer holds; nor is an ID3v2.3 tag
	 * made safe from synchronization again, and its flags say so.
	 * @param array<int, array> $parts The parts that are not kept, as {@see findId3Parts()} gives them.
	 * @param array<int, array> $cut The ones of those that are cut, by the same places.
	 * @return string The bytes of the chunk.
	 */
	protected function rebuildId3(array $parts, array $cut): string
	{
		[$version, $flags, $body, $start, $end] = (array) self::readId3Header($this->_data);
		$kept = '';
		$at = $start;
		$after = substr($this->_data, $end);
		foreach ($parts as $place => [, , $length, [$offset]]) {
			if ($offset >= strlen($body)) {
				if (isset($cut[$place])) {
					$after = str_repeat("\0", strlen($after));
				}
				continue;
			}
			$kept .= substr($body, $at, $offset - $at);
			if (!isset($cut[$place])) {
				$kept .= substr($body, $offset, $length);
			}
			$at = $offset + $length;
		}
		$kept .= substr($body, $at);
		$flags &= $version === 3 ? 0x3F : 0xBF;
		$footer = ($flags & 0x10) !== 0;
		$size = $footer ? strlen($kept) : $end - 10;
		$kept = str_pad($kept, $size, "\0");
		$header = chr($version) . $this->_data[4] . chr($flags) . self::writeSyncSafe($size);
		return 'ID3' . $header . $kept . ($footer ? '3DI' . $header : '') . $after;
	}
}
