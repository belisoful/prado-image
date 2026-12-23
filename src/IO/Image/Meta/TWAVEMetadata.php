<?php

/**
 * TWAVEMetadata class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/pradosoft/prado
 * @license https://github.com/pradosoft/prado/blob/master/LICENSE
 */

namespace Prado\IO\Image\Meta;

use Prado\Exceptions\TIOException;
use Prado\IO\Image\TImageChunk;
use Prado\IO\Image\TImageFile;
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
 * - `id3 ` and `ID3 `, an ID3v2.2, ID3v2.3 or ID3v2.4 tag: its frames by their ids, the
 *   three-character ids of ID3v2.2 by the ones ID3v2.3 gave the same frames
 *   ({@see Id3v22Frames}).  The tag keeps its length where it can, with the zeros the ID3
 *   specification gives a tag as padding.  An ID3v1 tag in the last 128 bytes of the
 *   chunk, after an ID3v2 tag or alone, is read by its fields ({@see Id3v1Fields}), each
 *   blanked where it lies.  An attached picture is opened as the image it is
 *   ({@see ImageClass}) and cleaned with the same flags where it lies; what it holds
 *   unread is reported under {@see PictureName}.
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
 * does not parse or is not of its kind, a tag of another version of ID3 or of more frames
 * than the {@see TImageFile::getPartAllowance() part allowance} -- is not opened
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
 * @see https://id3.org/id3v2-00
 * @see https://id3.org/ID3v1
 */
class TWAVEMetadata extends TComponent
{
	/**
	 * @var class-string<TXMP> The class whose reader of XML documents reads the iXML and
	 *   aXML chunks.  A subclass names its own here to have that used instead.
	 */
	public const XmpClass = TXMP::class;

	/**
	 * @var class-string<TImageFile> The class whose factory opens an attached picture, from
	 *   the format its bytes are in.  A subclass names its own here to have that used instead.
	 */
	public const ImageClass = TImageFile::class;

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
	public const NumberForm = '/\A[ \t\r\n]*+[-+]?[0-9]{1,20}+(?:\.[0-9]{1,20}+)?[ \t\r\n]*+\z/';

	/** A rate, as a number or a fraction of two (`24000/1001`). */
	public const RateForm = '/\A[ \t\r\n]*+[0-9]{1,10}+(?:\.[0-9]{1,10}+)?(?:[ \t\r\n]*+\/[ \t\r\n]*+[0-9]{1,10}+)?[ \t\r\n]*+\z/';

	/** A word of the vocabulary a field takes: a function, a type, an index. */
	public const WordForm = '/\A[ \t\r\n]*+[A-Za-z0-9_+\-.]{0,32}+[ \t\r\n]*+\z/';

	/** The version of a format, as digits and points. */
	public const VersionForm = '/\A[ \t\r\n]*+[0-9]{1,4}+(?:\.[0-9]{1,4}+){0,3}+[ \t\r\n]*+\z/';

	/** A place of a schema, as the attributes that name one give it. */
	public const SchemaForm = '/\A[A-Za-z0-9_.:\/\-#?=& ]{0,512}\z/';

	/** The language of the content, as a tag of letters and digits. */
	public const LanguageForm = '/\A[ \t\r\n]*+[A-Za-z]{2,8}+(?:[-_][A-Za-z0-9]{1,8}+){0,3}+[ \t\r\n]*+\z/';

	/**
	 * What a field of the Audio Definition Model that is kept holds: an id, a reference to
	 * one, a number, a time (`00:00:05.00000`, with `S48000` where it is in samples), a
	 * flag, a coordinate, or the name of a format or a speaker, in a short run of letters,
	 * digits and the marks those use.
	 */
	public const AdmValueForm = '/\A[ \t\r\n]*+[A-Za-z0-9_.:+\-\/ ]{0,64}+[ \t\r\n]*+\z/';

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
		'BWFXML/SPEED/TIMECODE_FLAG' => '/\A[ \t\r\n]*+N?DF[ \t\r\n]*+\z/',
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
		'BWFXML/BEXT/BWF_RESERVED' => '/\A[0\x09-\x0D\x20]*\z/',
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
	 *   by id.  A file a tag holds is a file of its own, with whatever metadata that
	 *   holds, and is an unread carrier; so is a picture that does not open as an image
	 *   ({@see PictureName}).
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
	 *   numbers in a layout of its own, which it is held to ({@see readId3Layout()}): the
	 *   tempo, the length, the key, the language, the delay and the size, and the
	 *   adjustments of volume and equalization, the timing codes and the tables a player
	 *   seeks by.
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
	 * @var string[] The identifications an adjustment of volume or of equalization
	 *   (`RVA2`, `EQU2`) is given that are no one's words: none, and the two that say
	 *   whether it is the track's or the album's, as ReplayGain writes them.  Any other is
	 *   text someone wrote, and the frame goes with {@see TPrivacyCategory::Description}.
	 */
	public const Id3AdjustmentNames = ['', 'track', 'album'];

	/**
	 * @var array<string, string> The frames of an ID3v2.2 tag, by their three-character
	 *   ids, each with the id ID3v2.3 gave the same frame, by which {@see Id3PrivacyFrames}
	 *   and {@see Id3KeptFrames} say what it is: the frames of the informal standard of
	 *   1998, and the ones iTunes added to it (`TCP`, `TST`, `TSP`, `TSA`, `TS2`, `TSC`,
	 *   `GP1`, `MVN`, `MVI`).  An encrypted meta frame (`CRM`) holds frames that cannot be
	 *   read, and has no such id: it is of no known purpose, as an id not named here is.
	 */
	public const Id3v22Frames = [
		'BUF' => 'RBUF', 'CNT' => 'PCNT', 'COM' => 'COMM', 'CRA' => 'AENC', 'ETC' => 'ETCO', 'EQU' => 'EQUA',
		'GEO' => 'GEOB', 'IPL' => 'IPLS', 'LNK' => 'LINK', 'MCI' => 'MCDI', 'MLL' => 'MLLT', 'PIC' => 'APIC',
		'POP' => 'POPM', 'REV' => 'RVRB', 'RVA' => 'RVAD', 'SLT' => 'SYLT', 'STC' => 'SYTC',
		'TAL' => 'TALB', 'TBP' => 'TBPM', 'TCM' => 'TCOM', 'TCO' => 'TCON', 'TCR' => 'TCOP', 'TDA' => 'TDAT',
		'TDY' => 'TDLY', 'TEN' => 'TENC', 'TFT' => 'TFLT', 'TIM' => 'TIME', 'TKE' => 'TKEY', 'TLA' => 'TLAN',
		'TLE' => 'TLEN', 'TMT' => 'TMED', 'TOA' => 'TOPE', 'TOF' => 'TOFN', 'TOL' => 'TOLY', 'TOR' => 'TORY',
		'TOT' => 'TOAL', 'TP1' => 'TPE1', 'TP2' => 'TPE2', 'TP3' => 'TPE3', 'TP4' => 'TPE4', 'TPA' => 'TPOS',
		'TPB' => 'TPUB', 'TRC' => 'TSRC', 'TRD' => 'TRDA', 'TRK' => 'TRCK', 'TSI' => 'TSIZ', 'TSS' => 'TSSE',
		'TT1' => 'TIT1', 'TT2' => 'TIT2', 'TT3' => 'TIT3', 'TXT' => 'TEXT', 'TXX' => 'TXXX', 'TYE' => 'TYER',
		'UFI' => 'UFID', 'ULT' => 'USLT', 'WAF' => 'WOAF', 'WAR' => 'WOAR', 'WAS' => 'WOAS', 'WCM' => 'WCOM',
		'WCP' => 'WCOP', 'WPB' => 'WPUB', 'WXX' => 'WXXX',
		'TCP' => 'TCMP', 'TST' => 'TSOT', 'TSP' => 'TSOP', 'TSA' => 'TSOA', 'TS2' => 'TSO2', 'TSC' => 'TSOC',
		'GP1' => 'GRP1', 'MVN' => 'MVNM', 'MVI' => 'MVIN',
	];

	/**
	 * @var array<int, int> The largest length the header of a frame states, by the version
	 *   of ID3: three bytes in ID3v2.2, four in ID3v2.3, and four bytes of seven bits in
	 *   ID3v2.4.  An attached picture that a scrub leaves longer than that is not written.
	 */
	public const MaxFrameSizes = [2 => 0xFFFFFF, 3 => 0xFFFFFFFF, 4 => 0x0FFFFFFF];

	/** The largest length an ID3v2 tag states, in four bytes of seven bits. */
	public const MaxTagSize = 0x0FFFFFFF;

	/** How long an ID3v1 tag is: `TAG` and its fields, the last 128 bytes of what holds it. */
	public const Id3v1Length = 128;

	/**
	 * @var array<string, array{0: int, 1: int, 2: int, 3: string}> The fields of an ID3v1
	 *   tag, by name: where each lies, its length, the {@see TPrivacyCategory} flags that
	 *   remove it, and what it is blanked with.  Each is said by a person or of the
	 *   recording, and none describes the sound.  In ID3v1.1 the comment ends with a zero
	 *   and the number of the track, which go with it under the same category.  The genre
	 *   is a number, and 255 is none: zero is a genre of its own.
	 */
	public const Id3v1Fields = [
		'Title' => [3, 30, TPrivacyCategory::Description, "\0"],
		'Artist' => [33, 30, TPrivacyCategory::Author, "\0"],
		'Album' => [63, 30, TPrivacyCategory::Description, "\0"],
		'Year' => [93, 4, TPrivacyCategory::Timestamp, "\0"],
		'Comment' => [97, 30, TPrivacyCategory::Description, "\0"],
		'Genre' => [127, 1, TPrivacyCategory::Description, "\xFF"],
	];

	/**
	 * The name what an attached picture holds unread is reported under, before the name
	 * the image gives it: `attached picture: EXIF tags of unknown purpose`.
	 */
	public const PictureName = 'attached picture';

	/** The largest picture type of an attached picture: 20, a logotype of the publisher or studio. */
	public const MaxPictureType = 0x14;

	/**
	 * The MIME type of an attached picture: a type and a subtype, or the short name of a
	 * format that writers put there in its place (`JPG`), or none, which ID3 reads as an image.
	 */
	public const PictureMimeForm = '/\A(?:[A-Za-z0-9!#$&^_.+\-]{1,64}\/[A-Za-z0-9!#$&^_.+\-]{1,64}|[A-Za-z0-9]{0,4})\z/';

	/** The image format of an ID3v2.2 picture: three letters or digits (`JPG`, `PNG`), padded with spaces. */
	public const PictureFormatForm = '/\A[A-Za-z0-9]{1,3} {0,2}\z/';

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
	 * @var array<int, array{0: \DOMElement, 1: string}> The namespace declarations of the
	 *   document that a scrub removed, each as its element and its prefix: left out when
	 *   the document is written ({@see TXMP::writeWithoutDeclarations()}).
	 */
	private array $_dropped = [];

	/** @var int The bytes held that the chunk was read out of. */
	private int $_held = 0;

	/**
	 * @var array<int, ?array<int, array<string, string>>> What each attached picture of the
	 *   tag holds unread, by the place of its frame, for the bytes the chunk now holds: by
	 *   {@see TPrivacyCategory::Unread} flag, what the image reports; null for a picture that
	 *   does not open.  A picture is opened to be judged and let go, and opened again only
	 *   to be cleaned ({@see findPicture()}).
	 */
	private array $_pictures = [];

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
	 * Copies the document of an XML chunk with it, and which declarations of it a scrub
	 * removed: each is known by its element, and is that of the same element of the copy.
	 */
	public function __clone()
	{
		parent::__clone();
		if ($this->_dom !== null) {
			[$this->_dom, $this->_dropped] = static::XmpClass::copyDocument($this->_dom, $this->_dropped);
		}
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
	 * Returns what a reading of a chunk is made within ({@see read()}): the part
	 * allowance of the bytes held, the memory budget, the file ceiling an attached picture
	 * is read within, whether the bytes held are paid for out of the budget and the
	 * inflation ceiling of a picture in PNG.  A judgement of a chunk is
	 * kept while these are what they were, so that one that did not read under a lower
	 * ceiling is read again once the caller has raised it.
	 * @param ?int $held The bytes held that the chunk is read out of, as {@see read()} takes them.
	 * @return array<int, null|bool|int> The ceilings.
	 */
	public static function getCeilings(?int $held = null): array
	{
		return [TImageFile::getPartAllowance((int) $held), TImageFile::getMemoryBudget(), TImageFile::getMaxFileSize(), TImageFile::allowsCost(0, PHP_INT_MAX), static::ImageClass::PngClass::getMaxInflatedSize()];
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
	 * or the tag is one of ID3v2.2, ID3v2.3 or ID3v2.4, or of ID3v1 alone, and its frames
	 * are within the {@see TImageFile::allowsPartCount() part allowance} of the bytes held.
	 * @param ?int $held The bytes held that the chunk was read out of.
	 * @return bool Whether it reads.
	 */
	protected function open(?int $held): bool
	{
		$this->_held = $held ?? strlen($this->_data);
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
				$tag = in_array($this->_type, self::Id3Types, true) ? self::readId3($this->_data) : null;
				if ($tag === null) {
					return false;
				}
				$count = 0;
				foreach (self::walkId3Frames($tag[0], $tag[2], $tag[3]) as $frame) {
					if (!TImageFile::allowsPartCount(++$count, $this->_held)) {
						return false;
					}
				}
				return true;
		}
	}

	/**
	 * Reports what the chunk holds that is not read: nothing is changed.
	 * @return array<string, array{0: int, 1: int, 2: int, 3: string}> By name: the
	 *   {@see TPrivacyCategory::Unread} flag, how many parts, how many bytes, and what they are.
	 */
	public function getUnread(): array
	{
		return $this->unreadOf($this->findParts());
	}

	/**
	 * Reports what {@see getUnread()} and {@see getPictureUnread()} report, going through
	 * the chunk once for both: nothing is changed.
	 * @return array{0: array<string, array{0: int, 1: int, 2: int, 3: string}>, 1: array<string, array{0: int, 1: string[]}>}
	 *   What {@see getUnread()} gives, and what {@see getPictureUnread()} gives.
	 */
	public function getUnreadWithPictures(): array
	{
		$parts = $this->findParts();
		return [$this->unreadOf($parts), $this->picturesOf($parts)];
	}

	/**
	 * Gathers what parts are not read, as {@see getUnread()} reports them.
	 * @param array $parts The parts, as {@see findParts()} gives them.
	 * @return array<string, array{0: int, 1: int, 2: int, 3: string}> As {@see getUnread()} gives it.
	 */
	protected function unreadOf(array $parts): array
	{
		$unread = [];
		foreach ($parts as [$flag, $name, $bytes]) {
			if ($name !== null) {
				$unread[$name] ??= [$flag, 0, 0, self::describe($name)];
				$unread[$name][1]++;
				$unread[$name][2] += $bytes;
			}
		}
		return $unread;
	}

	/**
	 * Reports what the attached pictures of a tag hold that is not read, each under
	 * {@see PictureName} and the name the image gives it: nothing is changed.  The pictures
	 * are opened one at a time, each let go before the next is opened.
	 * @return array<string, array{0: int, 1: string[]}> By name: the
	 *   {@see TPrivacyCategory::Unread} flag, and what each picture that holds it says of it.
	 */
	public function getPictureUnread(): array
	{
		return $this->picturesOf($this->findParts());
	}

	/**
	 * Gathers what the attached pictures among parts hold that is not read, as
	 * {@see getPictureUnread()} reports it.
	 * @param array $parts The parts, as {@see findParts()} gives them.
	 * @return array<string, array{0: int, 1: string[]}> As {@see getPictureUnread()} gives it.
	 */
	protected function picturesOf(array $parts): array
	{
		$unread = [];
		foreach ($parts as $part) {
			foreach (isset($part[4]) ? $this->_pictures[$part[3][0]] ?? [] : [] as $flag => $found) {
				foreach ($found as $inner => $what) {
					$name = static::PictureName . ': ' . $inner;
					$unread[$name] ??= [$flag, []];
					$unread[$name][1][] = $what;
				}
			}
		}
		return $unread;
	}

	/**
	 * Removes the fields of the categories asked for, and the parts of no known purpose
	 * or not read where their flag is asked for.  A fixed field is made zeros; an element
	 * or attribute of an XML document, or a frame of a tag, leaves it.  A namespace
	 * declaration that nothing in a document uses is of no known purpose, and one that
	 * named only what was removed goes with it: the document is written without them
	 * ({@see toBinary()}).  An attached picture is cleaned with the
	 * same flags and written back into its frame.
	 * @param int $types The {@see TPrivacyCategory} flags.
	 * @param ?string $name The name of the parts to remove, as {@see getUnread()} or
	 *   {@see getPictureUnread()} gives them; null for every part of those flags.
	 * @throws TIOException When a picture is left longer than its frame or its tag
	 *   can say ({@see MaxFrameSizes}, {@see MaxTagSize}): nothing is changed.
	 * @return int How many fields and parts were removed.
	 */
	public function clear(int $types, ?string $name = null): int
	{
		$parts = $this->findParts();
		$cut = array_filter($parts, static fn (array $part): bool => ($part[0] & $types) !== 0 && ($name === null || $part[1] === $name));
		[$frames, $cleaned] = $this->clearPictures($parts, $types, $name);
		if ($cut === [] && $frames === []) {
			return 0;
		}
		if ($this->_dom !== null) {
			$used = $this->readDeclarations()[1];
			foreach ($cut as [, , , $node]) {
				if (is_array($node)) {
					$this->_dropped[] = $node;
				} elseif ($node instanceof \DOMAttr) {
					$node->ownerElement?->removeAttributeNode($node);
				} else {
					$node->parentNode?->removeChild($node);
				}
			}
			// A declaration that named only what was removed goes with it: left, it would be
			// one that nothing uses.
			[$declared, $using] = $this->readDeclarations();
			foreach ($declared as $declaration) {
				[, $prefix, $namespace] = $declaration;
				if (isset($used["$prefix $namespace"]) && !isset($using["$prefix $namespace"])) {
					$this->_dropped[] = $declaration;
				}
			}
		} elseif (in_array($this->_type, self::Id3Types, true)) {
			$this->_data = $this->rebuildId3($parts, $cut, $frames);
			$this->_pictures = [];
		} else {
			foreach ($cut as [, , , [$at, $length]]) {
				$this->_data = substr_replace($this->_data, str_repeat("\0", $length), $at, $length);
			}
		}
		return count($cut) + $cleaned;
	}

	/**
	 * Returns the bytes of the chunk as they now are.  An XML document that was changed
	 * is written as UTF-8 with the declaration that says so, without the namespace
	 * declarations a scrub removed ({@see TXMP::writeWithoutDeclarations()}).
	 * @return ?string The bytes, or null where the document would not be written as XML
	 *   that reads, which is then not written at all.
	 */
	public function toBinary(): ?string
	{
		if ($this->_dom === null) {
			return $this->_data;
		}
		$this->_dom->encoding = 'UTF-8';
		return static::XmpClass::writeWithoutDeclarations($this->_dom, $this->_dropped);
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
	 * @return array<int, array{0: int, 1: ?string, 2: int, 3: mixed, 4?: array{0: string, 1: int, 2: int, 3: int, 4: int}}>
	 *   By place: the {@see TPrivacyCategory} flags that remove it, the name it is reported
	 *   under (null for one removed by a category of fact, which is not reported), its
	 *   length in bytes, and where it is: a node of a document, a namespace declaration as
	 *   its element, its prefix and its namespace ({@see readDeclarations()}), a run of
	 *   bytes as an offset and a length, or a frame of a tag; and for an attached picture,
	 *   what {@see findId3Parts()} gives of it.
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
			[$declared, $used] = $this->readDeclarations();
			foreach ($declared as $declaration) {
				[, $prefix, $namespace] = $declaration;
				if (!isset($used["$prefix $namespace"])) {
					$length = strlen(sprintf(' xmlns%s="%s"', $prefix === '' ? '' : ":$prefix", htmlspecialchars($namespace, ENT_XML1 | ENT_COMPAT)));
					$parts[] = [TPrivacyCategory::UnknownBlock, $this->_type . ' fields of unknown purpose', $length, $declaration];
				}
			}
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
	 * Goes through the elements of the document for the namespaces each declares and the
	 * ones each element and attribute is in, as {@see TXMP::readNamespaceUse()} reads them;
	 * a declaration a scrub removed is not listed.
	 * @return array{0: array<int, array{0: \DOMElement, 1: string, 2: string}>, 1: array<string, true>}
	 *   The declarations, each as its element, its prefix (empty for the default namespace)
	 *   and its namespace; and the prefix and namespace of every node that is in one, as
	 *   the prefix, a space and the namespace.
	 */
	protected function readDeclarations(): array
	{
		[$declared, $used] = static::XmpClass::readNamespaceUse($this->_dom->documentElement);
		$dropped = [];
		foreach ($this->_dropped as [$element, $prefix]) {
			$dropped[spl_object_id($element) . ' ' . $prefix] = true;
		}
		return [array_values(array_filter($declared, static fn (array $declaration): bool => !isset($dropped[spl_object_id($declaration[0]) . ' ' . $declaration[1]]))), $used];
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
	 * Reads an ID3 tag: the header of an ID3v2.2, ID3v2.3 or ID3v2.4 tag, or an ID3v1 tag
	 * that is the whole of the chunk.  The size of an ID3v2 tag is a number of 28 bits in
	 * four bytes of seven, and the tag is to lie whole in the chunk, with the footer an
	 * ID3v2.4 tag may end with.  An ID3v2.2 or ID3v2.3 tag that says its bytes were made
	 * safe from reading as a synchronization (`FF` followed by a zero byte where `FF`
	 * stood) is given back as they were; in an ID3v2.4 tag that is said of the frames,
	 * whose length is of the bytes as they are, and given back frame by frame
	 * ({@see decodeFrame()}).  An extended header of ID3v2.3 or ID3v2.4 is where the frames
	 * do not begin; what it holds past its fields is told by {@see extendedHeaderEnd()}.
	 * An ID3v2.2 tag that says it is compressed does not read: no scheme of
	 * compression was ever given for it, and the standard has a reader ignore such a tag.
	 * @param string $data The bytes of the chunk.
	 * @return ?array{0: int, 1: int, 2: string, 3: int, 4: int} The version (1 for an
	 *   ID3v1 tag alone), the flags, the frames and padding, where the frames begin in
	 *   them, and where the tag ends in the chunk; null for bytes that are no such tag.
	 */
	protected static function readId3(string $data): ?array
	{
		if (strlen($data) < 10 || !str_starts_with($data, 'ID3')) {
			return strlen($data) === self::Id3v1Length && str_starts_with($data, 'TAG') ? [1, 0, '', 0, 0] : null;
		}
		$version = ord($data[3]);
		$flags = ord($data[5]);
		$size = self::readSyncSafe(substr($data, 6, 4));
		$end = 10 + (int) $size + ($version === 4 && ($flags & 0x10) ? 10 : 0);
		if ($version < 2 || $version > 4 || $size === null || $end > strlen($data) || ($version === 2 && ($flags & 0x40))) {
			return null;
		}
		$body = substr($data, 10, $size);
		if ($version < 4 && ($flags & 0x80)) {
			$body = str_replace("\xFF\x00", "\xFF", $body);
		}
		$start = 0;
		if ($version > 2 && ($flags & 0x40)) {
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
	 * Goes through the frames of an ID3v2 tag, a frame at a time and each step past the
	 * header of a frame at the least: six bytes in ID3v2.2 (three of id, three of length)
	 * and ten in the later versions (four of id, four of length, two of flags).  The
	 * frames end where the padding begins, at a zero byte, or at the first that is no
	 * frame: an id that is not capitals and digits, a length that is not four bytes of
	 * seven in ID3v2.4, or a frame that runs past the tag.
	 * @param int $version The version of ID3: 2, 3 or 4, or 1 for an ID3v1 tag, which has no frames.
	 * @param string $body The frames and padding.
	 * @param int $at Where the frames begin.
	 * @return \Generator<int, array{0: string, 1: int, 2: int, 3: int}, mixed, int> Each
	 *   frame, by where it lies: its id, the length of its header, the length of what it
	 *   holds, and the second byte of its flags, which says how its bytes are stored (none
	 *   in ID3v2.2).  The generator returns where the frames end.
	 */
	protected static function walkId3Frames(int $version, string $body, int $at): \Generator
	{
		$short = $version === 2;
		$head = $short ? 6 : 10;
		$length = strlen($body);
		while ($at + $head <= $length && preg_match($short ? '/\A[A-Z0-9]{3}\z/' : '/\A[A-Z0-9]{4}\z/', $id = substr($body, $at, $short ? 3 : 4)) === 1) {
			$size = match ($version) {
				2 => (int) unpack('N', "\0" . substr($body, $at + 3, 3))[1],
				3 => (int) unpack('N', $body, $at + 4)[1],
				default => self::readSyncSafe(substr($body, $at + 4, 4)),
			};
			if ($size === null || $at + $head + $size > $length) {
				break;
			}
			yield $at => [$id, $head, $size, $short ? 0 : ord($body[$at + 9])];
			$at += $head + $size;
		}
		return $at;
	}

	/**
	 * Goes through the tag and says of each part that is not kept what it is: each frame
	 * by its id ({@see Id3PrivacyFrames}, {@see Id3KeptFrames}, the ids of ID3v2.2 by
	 * {@see Id3v22Frames}), what it holds read as {@see decodeFrame()} gives it; what an
	 * extended header holds past the fields its version defines ({@see extendedHeaderEnd()});
	 * the padding after the frames, where it is not zeros; the ten bytes where an ID3v2.4
	 * footer stands that do not repeat the header; the bytes between the ID3v2 tag and the
	 * end of the chunk, or an ID3v1 tag in its last 128 bytes, and the fields of that tag by
	 * {@see Id3v1Fields}.  An attached picture that opens as an image ({@see findPicture()})
	 * is given as a part that no flag removes, with its bytes and where its parts lie; the
	 * first {@see TImageFile::MaxFurtherCopies} pictures of a tag are opened, each let go
	 * before the next, and the others are unread carriers.
	 * @return array<int, array{0: int, 1: ?string, 2: int, 3: array{0: int, 1: int, 2?: string}, 4?: array{0: string, 1: int, 2: int, 3: int, 4: int}}>
	 *   The parts that are not kept, as {@see findParts()} gives them: a frame by its place
	 *   in the frames, or a run of bytes, as an offset and a length.  A run after the
	 *   ID3v2 tag lies at an offset past the frames by its place in the chunk, with what
	 *   it is blanked with.  A picture holds its bytes, where its description and the zero
	 *   that ends it lie, where the image begins in what the frame holds, and the length
	 *   of the frame's header.
	 */
	protected function findId3Parts(): array
	{
		[$version, $flags, $body, $start, $end] = (array) self::readId3($this->_data);
		$parts = [];
		$length = strlen($body);
		$defined = self::extendedHeaderEnd($version, $body, $start);
		if (trim(substr($body, $defined, $start - $defined), "\0") !== '') {
			$parts[] = [TPrivacyCategory::UnknownBlock, 'ID3 fields of unknown purpose', $start - $defined, [$defined, $start - $defined]];
		}
		$pictures = 0;
		$held = 0;
		$walk = self::walkId3Frames($version, $body, $start);
		foreach ($walk as $at => [$id, $head, $size, $format]) {
			$name = $version === 2 ? (self::Id3v22Frames[$id] ?? $id) : $id;
			$payload = static::decodeFrame($version, $flags, $format, substr($body, $at + $head, $size));
			// Compressed, encrypted or grouped, a picture is not where its frame has it.
			$picture = $name === 'APIC' && $payload !== null && $pictures++ < TImageFile::MaxFurtherCopies ? $this->findPicture($at, $payload, $version === 2, $held) : null;
			if ($picture !== null) {
				$parts[] = [0, null, $head + $size, [$at, $head + $size], [...$picture, $head]];
				continue;
			}
			$part = $this->classifyFrame($name, $payload);
			if ($part !== null) {
				$parts[] = [$part[0], $part[1], $head + $size, [$at, $head + $size]];
			}
		}
		$at = $walk->getReturn();
		if ($at < $length && trim(substr($body, $at), "\0") !== '') {
			$parts[] = [TPrivacyCategory::UnknownBlock, 'ID3 fields of unknown purpose', $length - $at, [$at, $length - $at]];
		}
		// A footer repeats the header but for its first three bytes, and states nothing else.
		if ($version === 4 && ($flags & 0x10) !== 0 && substr($this->_data, $end - 10, 10) !== '3DI' . substr($this->_data, 3, 7)) {
			$parts[] = [TPrivacyCategory::UnknownBlock, 'ID3 fields of unknown purpose', 10, [$length + $end - 10, 10]];
		}
		$v1 = strlen($this->_data) - self::Id3v1Length;
		$v1 = $v1 >= $end && substr($this->_data, $v1, 3) === 'TAG' ? $v1 : strlen($this->_data);
		$between = $v1 - $end;
		if ($between > 0 && trim(substr($this->_data, $end, $between), "\0") !== '') {
			$parts[] = [TPrivacyCategory::UnknownBlock, 'ID3 fields of unknown purpose', $between, [$length + $end, $between]];
		}
		foreach ($v1 < strlen($this->_data) ? self::Id3v1Fields : [] as [$offset, $size, $category, $blank]) {
			// Text is padded with zeros or spaces, and the genre is none where it is 255.
			if (trim(substr($this->_data, $v1 + $offset, $size), $blank === "\0" ? "\0 " : $blank) !== '') {
				$parts[] = [$category, null, $size, [$length + $v1 + $offset, $size, $blank]];
			}
		}
		return $parts;
	}

	/**
	 * Says where the fields an extended header is defined to hold end.  In ID3v2.3 those
	 * are its length, two bytes of flags and the size of the padding, and a checksum of
	 * four bytes where the first flag says so.  In ID3v2.4 they are its length, the number
	 * of bytes of flags, which is one, and that byte, then the data of each flag it sets,
	 * a byte of length and as many bytes: none for an update, five for a checksum, one for
	 * the restrictions.  A flag ID3v2.4 does not define, or a length the flag does not
	 * have, is where what is defined ends.
	 * @param int $version The version of ID3.
	 * @param string $body The frames and padding, after the header of the tag.
	 * @param int $start Where the frames begin: after the extended header, or zero.
	 * @return int Where the defined fields end, at most where the frames begin.
	 */
	protected static function extendedHeaderEnd(int $version, string $body, int $start): int
	{
		if ($start === 0) {
			return 0;
		}
		if ($version === 3) {
			return min($start, (ord($body[4]) & 0x80) !== 0 ? 14 : 10);
		}
		$flags = ord($body[5]);
		if (ord($body[4]) !== 1 || ($flags & 0x8F) !== 0) {
			return min($start, 4);
		}
		$at = 6;
		foreach ([0x40 => 0, 0x20 => 5, 0x10 => 1] as $flag => $size) {
			if (($flags & $flag) !== 0) {
				if (ord($body[$at] ?? "\xFF") !== $size) {
					break;
				}
				$at += 1 + $size;
			}
		}
		return min($start, $at);
	}

	/**
	 * Gives what a frame holds as its layout has it.  Each frame of ID3v2.2 and ID3v2.3,
	 * whose tag was made safe from synchronization as a whole and is given back by
	 * {@see readId3()}, holds it as stored.  A frame of ID3v2.4 may state the length of
	 * what it holds before it, and may be made safe from synchronization itself -- by its
	 * own flag, or by the flag of the tag, which ID3v2.4 has stand for every frame -- and
	 * is given back as it was.  A frame that says it is compressed, encrypted or grouped,
	 * or one of a flag its version leaves undefined, does not hold its fields where its
	 * layout has them.
	 * @param int $version The version of ID3.
	 * @param int $flags The flags of the tag.
	 * @param int $format The second byte of the flags of the frame, which says how its
	 *   bytes are stored.
	 * @param string $payload The bytes the frame holds as stored.
	 * @return ?string What it holds, or null where its fields are not where its layout has
	 *   them, or the length it states is not that of what it holds.
	 */
	protected static function decodeFrame(int $version, int $flags, int $format, string $payload): ?string
	{
		if ($version < 4 || ($format & ~0x03) !== 0) {
			return $format === 0 ? $payload : null;
		}
		$stated = null;
		if (($format & 0x01) !== 0) {
			$stated = self::readSyncSafe(str_pad(substr($payload, 0, 4), 4, "\x80"));
			$payload = (string) substr($payload, 4);
		}
		if ((($format | $flags >> 6) & 0x02) !== 0) {
			$payload = str_replace("\xFF\x00", "\xFF", $payload);
		}
		return ($format & 0x01) === 0 || $stated === strlen($payload) ? $payload : null;
	}

	/**
	 * Stores what a frame is to hold in the form its frame says, as {@see decodeFrame()}
	 * reads it: in ID3v2.4, made safe from synchronization where the frame or the tag
	 * says so -- `FF` followed by a zero byte before a byte that would make it read as a
	 * synchronization, a zero or one of `E0` and up, and at the end -- and after the length
	 * of what it holds where the frame states one.
	 * @param int $version The version of ID3.
	 * @param int $flags The flags of the tag.
	 * @param int $format The second byte of the flags of the frame.
	 * @param string $payload What the frame is to hold.
	 * @return string The bytes it stores.
	 */
	protected static function encodeFrame(int $version, int $flags, int $format, string $payload): string
	{
		if ($version < 4) {
			return $payload;
		}
		$length = strlen($payload);
		if ((($format | $flags >> 6) & 0x02) !== 0) {
			$payload = (string) preg_replace('/\xFF(?=[\x00\xE0-\xFF]|\z)/', "\xFF\x00", $payload);
		}
		return ($format & 0x01) !== 0 ? self::writeSyncSafe($length) . $payload : $payload;
	}

	/**
	 * Says what a frame of a tag is to a scrub.
	 * @param string $id The four-character frame id, an ID3v2.2 one given as the id ID3v2.3 has for it.
	 * @param ?string $payload What it holds, as {@see decodeFrame()} gives it; null where its
	 *   fields are not where its layout has them.
	 * @return ?array{0: int, 1: ?string} The flags that remove it and the name it is
	 *   reported under, or null for a frame that is kept.
	 */
	protected function classifyFrame(string $id, ?string $payload): ?array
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
		$text = $payload === null || $form === null ? null : static::decodeId3Text($payload);
		$name = match (true) {
			$payload === null => null,
			$form === null => static::readId3Layout($id, $payload),
			default => $text !== null && preg_match($form, $text) === 1 ? '' : null,
		};
		return match (true) {
			$name === null => [TPrivacyCategory::UnknownBlock, 'ID3 fields holding other than they are defined to'],
			in_array(strtolower($name), static::Id3AdjustmentNames, true) => null,
			default => [TPrivacyCategory::Description, null],
		};
	}

	/**
	 * Reads the text of a text frame of the ones that are kept, by the encoding its first
	 * byte names: ISO-8859-1 and UTF-8 as they are, and UTF-16 -- with the mark of its byte
	 * order first, or big-endian without one -- a character at a time.  The text such a
	 * frame is held to is ASCII, so a character past ASCII in UTF-16 is text it is not held
	 * to and is not read.  The zeros that end the text are left off.
	 * @param string $payload What the frame holds.
	 * @return ?string The text, or null where the encoding is none ID3 defines, or UTF-16
	 *   with no mark of its order where it needs one, half a character, or a character past
	 *   ASCII.
	 */
	protected static function decodeId3Text(string $payload): ?string
	{
		$encoding = ord($payload[0] ?? "\xFF");
		$text = (string) substr($payload, 1);
		if ($encoding === 0 || $encoding === 3) {
			return rtrim($text, "\0");
		}
		$length = strlen($text);
		if ($encoding > 3 || $length % 2 !== 0 || ($encoding === 1 && !in_array(substr($text, 0, 2), ["\xFF\xFE", "\xFE\xFF"], true))) {
			return null;
		}
		$format = $encoding === 2 || str_starts_with($text, "\xFE\xFF") ? 'n*' : 'v*';
		$read = '';
		// Unpacked a few thousand characters at a time, never as a list of every one.
		for ($at = 0; $at < $length; $at += 4096) {
			foreach ((array) unpack($format, substr($text, $at, 4096)) as $unit) {
				if ($unit !== 0xFEFF) {
					if ($unit > 0x7F) {
						return null;
					}
					$read .= chr($unit);
				}
			}
		}
		return rtrim($read, "\0");
	}

	/**
	 * Reads a frame of numbers in the layout its id gives it, as ID3v2.3 and ID3v2.4
	 * define them (an ID3v2.2 frame is in the layout of the frame its id maps to): every
	 * field in its place and of its length, a field that says what follows holding a value
	 * it defines, and nothing after the last.  An adjustment of volume or of equalization
	 * of ID3v2.4 (`RVA2`, `EQU2`) is named by an identification, text ended by a zero,
	 * which is handed back.  What a number says is not judged: a frame of numbers holds
	 * numbers.
	 * @param string $id The four-character frame id.
	 * @param string $payload The bytes it holds.
	 * @return ?string The identification of an adjustment, an empty string for a frame that
	 *   has none, or null where the frame is not held to its layout.
	 */
	protected static function readId3Layout(string $id, string $payload): ?string
	{
		$length = strlen($payload);
		$byte = static fn (int $at): int => ord($payload[$at] ?? "\xFF");
		$stamped = in_array($byte(0), [1, 2], true);   // timestamps in MPEG frames or in milliseconds
		switch ($id) {
			case 'RVA2':
				$end = strpos($payload, "\0");
				// Each channel: its type (0 to 8), the adjustment in two bytes, and the bits
				// of its peak, then the peak in as many bytes as those bits take.
				$at = $end === false ? $length + 1 : $end + 1;
				while ($at + 4 <= $length && $byte($at) <= 8) {
					$at += 4 + (($byte($at + 3) + 7) >> 3);
				}
				return $at === $length ? substr($payload, 0, (int) $end) : null;
			case 'EQU2':
				// The method of interpolation, the identification, and points of a frequency
				// and an adjustment, two bytes each.  The zero that ends the identification is
				// looked for after the method, where there is one.
				$end = $length > 1 ? strpos($payload, "\0", 1) : false;
				return $byte(0) <= 1 && $end !== false && ($length - $end - 1) % 4 === 0 ? substr($payload, 1, $end - 1) : null;
			case 'RVAD':
				// Which way each channel goes, the bits of each field, and two to twelve fields
				// of those bits: right and left, then their peaks, then the back, the center
				// and the bass, each with its peak.
				$size = ($byte(1) + 7) >> 3;
				$fields = $size === 0 || $byte(0) > 0x3F ? 0 : intdiv($length - 2, $size);
				return $fields >= 2 && $fields <= 12 && $fields % 2 === 0 && $length === 2 + $fields * $size ? '' : null;
			case 'EQUA':
				// The bits of an adjustment, then a frequency in two bytes and an adjustment of
				// those bits for each point.
				$size = ($byte(0) + 7) >> 3;
				return $byte(0) > 0 && ($length - 1) % (2 + $size) === 0 ? '' : null;
			case 'RVRB':
				return $length === 12 ? '' : null;
			case 'MLLT':
				// The frames, bytes and milliseconds between references, the bits of the two
				// deviations, which together are a multiple of four, then the deviations.
				$bits = $byte(8) + $byte(9);
				return $length >= 10 && $bits > 0 && $bits % 4 === 0 && ($length - 10) * 8 % $bits === 0 ? '' : null;
			case 'SYTC':
				// The format of the timestamps, then each tempo in a byte, or two where the
				// first is 255, and the timestamp it begins at.
				$at = $stamped ? 1 : $length + 1;
				while ($at < $length) {
					$at += ($byte($at) === 0xFF ? 2 : 1) + 4;
				}
				return $at === $length ? '' : null;
			case 'ETCO':
				// The format of the timestamps, then events of a type and a timestamp: the
				// types the standard defines, those it leaves to synchronization, and the two
				// that mark the end of the sound and of the file.
				$at = $stamped ? 1 : $length + 1;
				while ($at + 5 <= $length && ($byte($at) <= 0x16 || ($byte($at) >= 0xE0 && $byte($at) <= 0xEF) || in_array($byte($at), [0xFD, 0xFE], true))) {
					$at += 5;
				}
				return $at === $length ? '' : null;
			case 'SEEK':
				return $length === 4 ? '' : null;
			case 'ASPI':
				// Where the indexed data begins and its length, the points of the index and
				// the bits of each, eight or sixteen, then the points.
				$bits = $byte(10);
				return $length >= 11 && in_array($bits, [8, 16], true) && $length === 11 + unpack('n', $payload, 8)[1] * ($bits >> 3) ? '' : null;
			case 'POSS':
				// The format of the timestamp, then the position, a number of one to eight bytes.
				return $stamped && $length >= 2 && $length <= 9 ? '' : null;
			default:   // RBUF: the size of the buffer in three bytes, a flag, and where the next tag lies
				return ($length === 4 || $length === 8) && $byte(3) <= 1 ? '' : null;
		}
	}

	/**
	 * Finds an attached picture: the frame holds its parts in their forms
	 * ({@see readPictureLayout()}), and the picture is an image the library reads.  Whether
	 * it is one is found by opening it ({@see openPicture()}) once for the bytes the chunk
	 * holds, what it holds unread is noted, and the image is let go: what cleans a picture
	 * opens it again.
	 * @param int $place Where the frame lies in the frames.
	 * @param string $payload What the frame holds, as {@see decodeFrame()} gives it.
	 * @param bool $short Whether it is an ID3v2.2 frame.
	 * @param int $held The bytes of the pictures of the tag found before it, by
	 *   reference: what it adds, where it opens.
	 * @return ?array{0: string, 1: int, 2: int, 3: int} The bytes of the picture, where the
	 *   description begins, where the zero that ends it lies, and where the image begins;
	 *   null where it does not open.
	 */
	protected function findPicture(int $place, string $payload, bool $short, int &$held): ?array
	{
		$layout = static::readPictureLayout($payload, $short);
		if ($layout === null) {
			return null;
		}
		$bytes = substr($payload, $layout[2]);
		if (!array_key_exists($place, $this->_pictures)) {
			$picture = $this->openPicture($bytes, $held);
			$this->_pictures[$place] = $picture === null ? null : array_map($picture->getUnreadData(...), [TPrivacyCategory::TrailingData => TPrivacyCategory::TrailingData, TPrivacyCategory::UnreadCarrier => TPrivacyCategory::UnreadCarrier, TPrivacyCategory::UnknownBlock => TPrivacyCategory::UnknownBlock]);
		}
		if ($this->_pictures[$place] === null) {
			return null;
		}
		$held += strlen($bytes);
		return [$bytes, ...$layout];
	}

	/**
	 * Reads where the parts of an attached picture lie: its text encoding, its MIME type
	 * (an ID3v2.2 picture has the three characters of an image format instead), its
	 * picture type, its description, ended by a zero of the width of the encoding, and
	 * then the picture.  A frame that does not hold those in their forms -- an encoding
	 * the version does not define, a MIME type that is not one ({@see PictureMimeForm},
	 * which a link to a picture elsewhere, `-->`, is not), a picture type past
	 * {@see MaxPictureType}, a description with no end -- is not opened.
	 * @param string $payload What the frame holds.
	 * @param bool $short Whether it is an ID3v2.2 frame.
	 * @return ?array{0: int, 1: int, 2: int} Where the description begins, where the zero
	 *   that ends it lies, and where the picture begins; null where it does not read.
	 */
	protected static function readPictureLayout(string $payload, bool $short): ?array
	{
		$encoding = ord($payload[0] ?? "\xFF");
		if ($encoding > ($short ? 1 : 3)) {
			return null;
		}
		if ($short) {
			$type = 4;
			$named = preg_match(self::PictureFormatForm, substr($payload, 1, 3)) === 1;
		} else {
			$type = strpos($payload, "\0", 1);
			$named = $type !== false && preg_match(self::PictureMimeForm, substr($payload, 1, $type - 1)) === 1;
			$type = (int) $type + 1;
		}
		if (!$named || ord($payload[$type] ?? "\xFF") > self::MaxPictureType) {
			return null;
		}
		$text = $type + 1;
		$wide = $encoding === 1 || $encoding === 2;
		$end = $text;
		// In UTF-16 the zero that ends the text is a whole character: two zero bytes at an
		// even distance from where the text begins.  Each step moves on by a byte at least.
		while (($end = strpos($payload, $wide ? "\0\0" : "\0", $end)) !== false && $wide && ($end - $text) % 2 === 1) {
			$end++;
		}
		return $end === false ? null : [$text, $end, $end + ($wide ? 2 : 1)];
	}

	/**
	 * Opens the bytes of an attached picture as the image they are, through the factory
	 * of {@see ImageClass}, which tells the format from them.  The picture is held beside
	 * the file it was read out of and the bytes of the pictures of the tag found before
	 * it, so it is opened only where those together are within the
	 * {@see TImageFile::getMaxFileSize() file ceiling}; its own parts are counted against
	 * its own allowance, as those of any image, and it is the one picture open at a time:
	 * each is let go before the next is opened.  No image holds a WAVE file, so a picture
	 * holds no tag and nothing nests deeper: the carriers it holds are read to
	 * {@see TImageFile::MaxCarrierDepth} from it, as in any image.
	 * @param string $bytes The bytes of the picture.
	 * @param int $beside The bytes of the pictures of the tag found before it.
	 * @return ?TImageFile The image, or null where the bytes are no image the library reads
	 *   or are more than may be held.
	 */
	protected function openPicture(string $bytes, int $beside): ?TImageFile
	{
		$ceiling = TImageFile::getMaxFileSize();
		if ($ceiling !== null && $this->_held + $beside + strlen($bytes) > $ceiling) {
			return null;
		}
		try {
			return static::ImageClass::fromString($bytes);
		} catch (TIOException $e) {
			return null;
		}
	}

	/**
	 * Cleans the attached pictures of a tag with the flags asked for, and blanks the
	 * description of each where {@see TPrivacyCategory::Description} is asked for: it is
	 * text a person gives the picture, as the description of a comment is.  The MIME type
	 * or format and the picture type say what the picture is, and stay.  Where no name is
	 * given every picture is cleaned; where one is, the pictures that hold what it names.
	 * Each picture is opened, cleaned, written and let go before the next is opened, and
	 * its frame is written in the form it was stored in ({@see encodeFrame()}).
	 * @param array<int, array> $parts The parts, as {@see findId3Parts()} gives them.
	 * @param int $types The {@see TPrivacyCategory} flags.
	 * @param ?string $name The name of the parts to remove, as {@see getPictureUnread()}
	 *   gives them; null for all of those flags.
	 * @throws TIOException When a picture is left longer than its frame can say.
	 * @return array{0: array<int, string>, 1: int} The frames written anew, by the place
	 *   of their part, and how many fields and parts were removed.
	 */
	protected function clearPictures(array $parts, int $types, ?string $name): array
	{
		$prefix = static::PictureName . ': ';
		$frames = [];
		$removed = 0;
		$tag = null;
		foreach ($parts as $place => $part) {
			$picture = null;   // the picture before is let go before the next is opened
			if (!isset($part[4]) || ($name !== null && !str_starts_with($name, $prefix))) {
				continue;
			}
			// A picture is opened to be cleaned of a kind only where it was found to hold it.
			$inner = $name === null ? null : substr($name, strlen($prefix));
			$holds = $inner === null || array_filter($this->_pictures[$part[3][0]] ?? [], static fn (array $found, int $flag): bool => ($flag & $types) !== 0 && isset($found[$inner]), ARRAY_FILTER_USE_BOTH) !== [];
			$picture = $holds ? $this->openPicture($part[4][0], 0) : null;
			if ($picture === null) {
				continue;
			}
			[, $text, $textEnd, $start, $head] = $part[4];
			$count = $picture->clearPrivateData($types);
			$blank = $name === null && ($types & TPrivacyCategory::Description) !== 0 && $textEnd > $text;
			if ($count === 0 && !$blank) {
				continue;
			}
			$tag ??= (array) self::readId3($this->_data);
			$frame = substr($tag[2], $part[3][0], $part[3][1]);
			$format = $tag[0] === 2 ? 0 : ord($frame[9]);
			$payload = (string) static::decodeFrame($tag[0], $tag[1], $format, substr($frame, $head));
			$from = $blank ? $textEnd : $text;
			$payload = substr($payload, 0, $text) . substr($payload, $from, $start - $from) . ($count > 0 ? $picture->toBinary() : substr($payload, $start));
			$payload = static::encodeFrame($tag[0], $tag[1], $format, $payload);
			$frames[$place] = static::writeFrameHeader($tag[0], substr($frame, 0, $head), strlen($payload)) . $payload;
			$removed += $count + (int) $blank;
		}
		return [$frames, $removed];
	}

	/**
	 * Writes the header of a frame again for what it now holds: its id and flags as they
	 * were, and the length in the form of the version.
	 * @param int $version The version of ID3: 2, 3 or 4.
	 * @param string $head The header as it was.
	 * @param int $size The length of what the frame now holds.
	 * @throws TIOException When the length is more than the header can say ({@see MaxFrameSizes}).
	 * @return string The header.
	 */
	protected static function writeFrameHeader(int $version, string $head, int $size): string
	{
		if ($size > static::MaxFrameSizes[$version]) {
			throw new TIOException('wavemetadata_id3_frame_too_long', $size, static::MaxFrameSizes[$version]);
		}
		return match ($version) {
			2 => substr($head, 0, 3) . substr(pack('N', $size), 1),
			3 => substr($head, 0, 4) . pack('N', $size) . substr($head, 8),
			default => substr($head, 0, 4) . self::writeSyncSafe($size) . substr($head, 8),
		};
	}

	/**
	 * Writes the tag again without the parts that are cut, and with the frames of the
	 * pictures written anew.  The frames that stay keep their bytes; the tag keeps its
	 * length with the zeros ID3 gives a tag as padding, but for an ID3v2.4 tag with a
	 * footer, which is not to have padding and is written as long as what it holds, and a
	 * tag whose pictures were left longer, which grows by that much.  What follows the last
	 * frame and is no frame, where it stays, is written after the padding, at the end of
	 * the tag where it was: written before it, a frame it begins and that ran past the tag
	 * would be made whole by the zeros, and read as one.  An extended header is not
	 * written, since what it states -- a checksum of the frames, the padding -- no longer
	 * holds; nor is an ID3v2.2 or ID3v2.3 tag made safe from synchronization again, and its
	 * flags say so, while an ID3v2.4 tag keeps its frames in the form they were stored in.
	 * A footer is written as the header it repeats.  What follows the tag in the chunk
	 * keeps its place and length, the parts of it that are cut blanked where they lie.
	 * @param array<int, array> $parts The parts that are not kept, as {@see findId3Parts()} gives them.
	 * @param array<int, array> $cut The ones of those that are cut, by the same places.
	 * @param array<int, string> $frames The frames written anew, by the same places.
	 * @throws TIOException When the tag is left longer than its header can say ({@see MaxTagSize}).
	 * @return string The bytes of the chunk.
	 */
	protected function rebuildId3(array $parts, array $cut, array $frames = []): string
	{
		[$version, $flags, $body, $start, $end] = (array) self::readId3($this->_data);
		$length = strlen($body);
		$walk = self::walkId3Frames($version, $body, $start);
		while ($walk->valid()) {
			$walk->next();
		}
		$last = $walk->getReturn();   // where the frames end, and what is no frame begins
		$tail = substr($body, $last);
		$kept = '';
		$at = $start;
		$after = substr($this->_data, $end);
		foreach ($parts as $place => [, , $size, $where]) {
			if ($where[0] >= $length) {
				// After the tag; ten bytes before it are the footer, which is written anew.
				if ($where[0] - $length >= $end && isset($cut[$place])) {
					$after = substr_replace($after, str_repeat($where[2] ?? "\0", $size), $where[0] - $length - $end, $size);
				}
				continue;
			}
			if ($where[0] < $start || $where[0] >= $last) {
				// In the extended header, which is not written, or what is no frame.
				$tail = $where[0] >= $last && isset($cut[$place]) ? '' : $tail;
				continue;
			}
			$kept .= substr($body, $at, $where[0] - $at) . ($frames[$place] ?? (isset($cut[$place]) ? '' : substr($body, $where[0], $size)));
			$at = $where[0] + $size;
		}
		if ($version === 1) {
			return $after;
		}
		$kept .= substr($body, $at, $last - $at);
		$flags &= $version === 4 ? 0xBF : 0x3F;
		$footer = $version === 4 && ($flags & 0x10) !== 0;
		$size = $footer ? strlen($kept . $tail) : max($end - 10, strlen($kept . $tail));
		if ($size > static::MaxTagSize) {
			throw new TIOException('wavemetadata_id3_tag_too_long', $size, static::MaxTagSize);
		}
		$kept = str_pad($kept, $size - strlen($tail), "\0") . $tail;
		$header = chr($version) . $this->_data[4] . chr($flags) . self::writeSyncSafe($size);
		return 'ID3' . $header . $kept . ($footer ? '3DI' . $header : '') . $after;
	}
}
