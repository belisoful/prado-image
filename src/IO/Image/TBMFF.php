<?php

/**
 * TBMFF class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/pradosoft/prado
 * @license https://github.com/pradosoft/prado/blob/master/LICENSE
 */

namespace Prado\IO\Image;

use Prado\Exceptions\TInvalidDataTypeException;
use Prado\Exceptions\TInvalidDataValueException;
use Prado\Exceptions\TIOException;
use Prado\IO\Image\BMFF\TBMFFBox;
use Prado\IO\Image\BMFF\TBMFFFileBox;
use Prado\IO\Image\BMFF\TBMFFItem;
use Prado\IO\Image\ICC\TICCProfile;
use Prado\IO\Image\Meta\TEXIF;
use Prado\IO\Image\Meta\TEXIFTags;
use Prado\IO\Image\Meta\TIPTC;
use Prado\IO\Stream\TBinaryStream;
use Prado\IO\TStream;
use Prado\Prado;
use Psr\Http\Message\StreamInterface;

/**
 * TBMFF class.
 *
 * Reads and writes the metadata of an ISO base media file (ISO/IEC 14496-12) — a HEIF or
 * AVIF still, an MP4, or a QuickTime movie — told apart by the brand in its `ftyp` box.  The
 * media is never decoded; the file is opened to read or edit what it says about itself.
 *
 * Two quite different carriers live in this one format, and both are supported:
 *
 * - **The Adobe `uuid` box** (`BE7ACFCB-97A9-42E8-9C71-999491E3AFAC`), which is where MP4
 *   and QuickTime put an XMP packet.  It is an ordinary top-level box.
 * - **Items**, which is how HEIF and AVIF store metadata: `iinf` names an `Exif` or `mime`
 *   item and `iloc` says where its bytes are, usually an absolute offset into `mdat` far
 *   from the description.  {@see getItems()} joins the two.
 *
 * **Nothing in the file ever moves.**  `iloc` extents, `stco`/`co64` chunk offsets and any
 * OpenDML-style index all address absolute positions, so the writer holds every existing
 * byte where it is:
 *
 * - a new top-level box is appended past everything;
 * - a top-level box that already exists is rewritten **in its own slot whenever it fits** —
 *   the same length, or shorter with a `free` box filling what is left over — and otherwise
 *   its slot is vacated to `free` and the box looks for room among the file's **other** free
 *   space — already-set-aside bytes that cost nothing to fill — before resorting to the end.
 *   What is left over has to hold a `free` box's own eight-byte header, so a box that frees
 *   one to seven bytes cannot reuse a slot even though it is smaller;
 * - **an item's bytes are appended in a fresh `mdat` and its `iloc` extent is patched in
 *   place**, which is possible precisely because patching two numbers does not change
 *   `iloc`'s length.  If the new offset or length would not fit the widths `iloc` already
 *   uses, the write throws instead of silently widening a field and moving the file.
 *
 * The one exception is a still whose `meta` box has to change its length -- an item is
 * added, or an ICC profile that no padding can pay for -- and there only what is stored
 * **after** that box is moved, each such item's location corrected with it.  The format
 * fixes no order of the tables and the media: an item stored ahead of the tables stays
 * where it is, and one stored inside them or on both sides refuses the edit.  A box that
 * ran to the end of the file states its length once another follows it, and nothing is
 * written after a media data box that is cut short ({@see TBMFFBox::parseCutShort()}) or
 * ahead of bytes after the last box that an offset may address.  An edit that is refused
 * is undone before it throws.
 *
 * **The rows of its tables are parts of the file**, like its boxes and its items: the
 * rows of `iloc`, the associations of `ipma`, the references of `iref` and the keys of
 * keyed metadata are counted against the one {@see TImageFile::getMaxParts() part
 * ceiling}, and the tables are read once when the file is opened, so a file that holds
 * more than it may is refused there.  The entries of `iinf` are read where they lie and
 * make an item each, and no box.
 *
 * **To a scrub every byte is the picture's, a carrier's or nobody's.**  A box is known by
 * where it lies ({@see KnownChildren}): one the format has once there and that is found
 * again, one its holder does not have, padding that holds data, and what a box of boxes
 * ends in after its last box are each reported by {@see getUnreadData()} and removed when
 * that is asked, as are an item of no known type, a property no item needs, what an entry
 * of `iinf` holds beyond what it describes, what an Exif item holds ahead of its block,
 * bytes of a media data box or the item data box that no item is stored in, and what
 * follows the last box ({@see getTrailingLength()}).  What is kept is held to its
 * definition where it has one: a property of a fixed form to its length, a key that says
 * a number of the video to a number, a reference to media in this file to holding nothing,
 * and the description of a track's samples to the boxes a codec has there.  A reference
 * to media in **another** file says where that file lies, and is what plays the track:
 * it is kept unless {@see setRemoveDataReferences()} says otherwise.
 *
 * **A movie is its pictures, its sound and its timecode, and a track of anything else
 * goes whole, with its samples.**  What a track is, its handler and the description of
 * its samples say ({@see trackCategory()}): one that records where the camera was --
 * Google's camera motion metadata, GoPro's telemetry, Apple's timed metadata that
 * declares a key of a place -- goes with {@see TPrivacyCategory::Location}; text someone
 * wrote, the subtitles, the captions and the titles of the chapters, with
 * {@see TPrivacyCategory::Description}; timed metadata of any other kind is a carrier
 * that is not read ({@see UnreadTracks}) and a track of any other handler is of unknown
 * purpose ({@see UnknownTracks}), both reported by {@see getUnreadData()}.  The samples
 * are media data, found by the track's own tables ({@see walkChunks()}: where each chunk
 * begins, how many samples it holds and how long each is) and zeroed where they lie, but
 * for bytes a chunk of a track that stays or an extent of an item names too; the track
 * box becomes free space of its length and a reference another track made to it names
 * no track ({@see clearTrackReferences()}), so nothing in the file moves.  A track is
 * taken out with its samples or not at all: where the tables do not say where those lie
 * -- samples in fragments, media in another file, a table cut short or one that
 * contradicts itself, a chunk in no media data box, more chunks than the file may hold
 * parts -- the track stays as it is, the scrub counts nothing, and
 * {@see getUnreadData()} names it ({@see UnlocatedTracks}) for as long as it is there.
 * Unlinked, its samples would be bytes no report could name again.
 *
 * Each removal is of the boxes and items that were found when the file was gone through,
 * by what they are and not by their kind: found again once another removal has been
 * made, the second of two copies was no longer a second, and stayed.
 *
 * A movie or a still longer than the {@see TImageFile::getMaxFileSize() file ceiling} is
 * opened with {@see fromStreamLazy()}, which leaves the payload of every top-level media
 * data box in its source and holds every other box.  It reads as a file read whole does:
 * an item stored in the media data is read from the source when it is asked for, what is
 * written there is held beside the source ({@see TBMFFBox::patchPayload()}), a scrub looks
 * through media data a block at a time, and {@see streamTo()} and {@see save()} write the
 * file without holding it.  What must be held and is longer than the ceiling -- a movie
 * box, a `meta` box, an item that is asked for -- is refused.
 *
 * Not modelled, and so refused rather than half-done: IPTC, which the format has no carrier
 * for.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @see https://www.iso.org/standard/83102.html ISO/IEC 14496-12 (ISO base media file format)
 */
class TBMFF extends TImageFile
{
	/**
	 * @var class-string<TBMFFFileBox> The class created for boxes.
	 *   A subclass names its own here to have that created instead.
	 */
	public const BoxClass = TBMFFFileBox::class;

	/**
	 * @var class-string<TBMFFItem> The class created for meta items.
	 *   A subclass names its own here to have that created instead.
	 */
	public const ItemClass = TBMFFItem::class;

	/** The file-type box, whose brand says which flavour of the format this is. */
	public const FileTypeBox = 'ftyp';

	/** The metadata box holding the item description and location boxes. */
	public const MetaBox = 'meta';

	/** The item information box, holding one `infe` entry per item. */
	public const ItemInfoBox = 'iinf';

	/** The item information entry box, describing one item. */
	public const ItemInfoEntryBox = 'infe';

	/** The item location box, saying where each item's bytes are. */
	public const ItemLocationBox = 'iloc';

	/** The item data box, which an item may be located within. */
	public const ItemDataBox = 'idat';

	/** The media data box. */
	public const MediaDataBox = 'mdat';

	/** The movie box, which holds a QuickTime or MP4 file's structure. */
	public const MovieBox = 'moov';

	/** The user data box. */
	public const UserDataBox = 'udta';

	/** The free-space box, which the writer pads a vacated slot with. */
	public const FreeBox = 'free';

	/** The track box of a movie. */
	public const TrackBox = 'trak';

	/** The atom QuickTime keeps an XMP packet in, under the movie's user data. */
	public const QuickTimeXmpAtom = 'XMP_';

	/** The item properties box, holding the property container and its associations. */
	public const ItemPropertiesBox = 'iprp';

	/** The item property container, whose children are indexed from one in order. */
	public const ItemPropertyContainerBox = 'ipco';

	/** The item property association box. */
	public const ItemPropertyAssociationBox = 'ipma';

	/** The primary item box, naming the item an ICC profile belongs to. */
	public const PrimaryItemBox = 'pitm';

	/** The item reference box, which links a metadata item to the picture it describes. */
	public const ItemReferenceBox = 'iref';

	/** The reference type that says "this item describes that one", which Exif and XMP use. */
	public const ContentDescribes = 'cdsc';

	/** The reference type that says "this item is a small copy of that one": a thumbnail. */
	public const ThumbnailReference = 'thmb';

	/** The colour information box, which is where a still keeps its ICC profile. */
	public const ColourBox = 'colr';

	/** The colour type of an unrestricted ICC profile. */
	public const ColourTypeProfile = 'prof';

	/** The colour type of a restricted ICC profile. */
	public const ColourTypeRestrictedProfile = 'rICC';

	/**
	 * The colour types a colour information box is defined with: a colour space stated by
	 * its coefficients (`nclx`, and QuickTime's `nclc`) and the two forms of an ICC
	 * profile.  A box of any other type says nothing a reader can use.
	 */
	public const ColourTypes = ['nclx', 'nclc', self::ColourTypeProfile, self::ColourTypeRestrictedProfile];

	/** The widest property index a one-byte association can hold. */
	public const MaxShortPropertyIndex = 0x7F;

	/** The most property associations one item's entry can state: its count is one byte. */
	public const MaxAssociations = 255;

	/** @var int The most bytes of text a QuickTime text atom holds: its length is stated in sixteen bits. */
	public const MaxAtomText = 0xFFFF;

	/**
	 * The smallest box that can exist: a size and a type, with no payload.  A slot that frees
	 * fewer bytes than this cannot hold the `free` box that would keep the media still, so
	 * such a write has to move instead.
	 */
	public const MinimumBox = 8;

	/**
	 * @var string The box that holds media data under an identifier of its own
	 *   (ISO/IEC 14496-12), which the fragments of a movie name it by.
	 */
	public const IdentifiedMediaDataBox = 'imda';

	/** @var string[] The top-level boxes that hold the media: nothing in them is looked for as a box. */
	public const MediaDataTypes = [self::MediaDataBox, self::IdentifiedMediaDataBox];

	/** The other free-space box, which QuickTime writes instead. */
	public const SkipBox = 'skip';

	/** The iTunes metadata list, inside `moov`/`udta`/`meta`. */
	public const ItemListBox = 'ilst';

	/** The value box inside an iTunes metadata key. */
	public const DataBox = 'data';

	/** The handler box that names what a `meta` box holds. */
	public const HandlerBox = 'hdlr';

	/** The `data` type indicator for UTF-8 text, the only one these accessors read. */
	public const TextTypeIndicator = 1;

	/** The packed language code for "undefined", which QuickTime writers use. */
	public const UndefinedLanguage = 0x55C4;

	// The user-data keys both conventions share, spelled with the copyright sign the
	// format uses.  The vocabulary is open: any four-character key is read and written.
	public const KeyTitle = "\xA9nam";
	public const KeyArtist = "\xA9ART";
	public const KeyAlbum = "\xA9alb";
	public const KeyComment = "\xA9cmt";
	public const KeyDate = "\xA9day";
	public const KeyEncoder = "\xA9too";
	public const KeyCopyright = "\xA9cpy";
	public const KeyWriter = "\xA9wrt";
	public const KeyGenre = "\xA9gen";
	public const KeyDescription = "\xA9des";

	/**
	 * The GPS coordinates a QuickTime recorder writes, as an ISO 6709 string.  This is the
	 * one user-data key that says where a video was taken, so it is the {@see
	 * TPrivacyCategory::Location} entry below.
	 */
	public const KeyLocation = "\xA9xyz";

	/**
	 * The user-data keys each {@see TPrivacyCategory} removes: the atoms of QuickTime, 3GPP
	 * and the cameras that write their own, and the tags of an iTunes list, which share
	 * the one vocabulary.  Only identifying fields are listed: nothing that describes the
	 * picture is touched.  A key that says two things -- a date with a note, a name that
	 * is a person's or a program's -- is under both, and goes with either.
	 */
	protected const PrivacyKeys = [
		TPrivacyCategory::Location => [
			self::KeyLocation, 'loci',
			// How a drone and its camera were turned and how fast it moved, as DJI records them.
			"\xA9fpt", "\xA9frl", "\xA9fyw", "\xA9gpt", "\xA9grl", "\xA9gyw", "\xA9xsp", "\xA9ysp", "\xA9zsp",
		],
		TPrivacyCategory::Author => [
			self::KeyArtist, self::KeyCopyright, self::KeyWriter, "\xA9aut", "\xA9prd", "\xA9dir", 'auth', 'cprt', 'perf',
			'aART', 'apID', 'ownr',   // the album's artist, and the account and the name of who bought it
			// Who arranged, composed, wrote, performed, conducted, engineered, narrated,
			// produced or published the recording, and the words they are found by.
			"\xA9arg", "\xA9com", "\xA9swf", "\xA9prf", "\xA9prl", "\xA9src", "\xA9phg", "\xA9lab", "\xA9lal",
			"\xA9ard", "\xA9con", "\xA9nrt", "\xA9ope", "\xA9sne", "\xA9sol", "\xA9xpd", "\xA9pub",
			"\xA9ark", "\xA9cok", "\xA9prk", "\xA9pdk", "\xA9swk",
			'albr', 'cmID', 'soaa', 'soar', 'soco',
			"\xA9enc",   // who encoded it, in a list of tags; in user data, the encoder's name
		],
		TPrivacyCategory::Description => [
			self::KeyTitle, self::KeyComment, self::KeyDescription, self::KeyAlbum, self::KeyGenre,
			"\xA9inf", "\xA9key", 'titl', 'dscp', 'kywd', 'albm', 'gnre', 'desc', 'ldes',
			// Titles, notes, keywords and lyrics, the names of a clip, a reel, a scene and a
			// shot, a classification and a collection, and the path the file was first saved at.
			"\xA9snm", "\xA9st3", "\xA9grp", "\xA9lyr", "\xA9trk", "\xA9mvn", "\xA9wrk",
			"\xA9ark", "\xA9cok", "\xA9prk", "\xA9pdk", "\xA9swk", "\xA9snk",
			"\xA9ed1", "\xA9ed2", "\xA9ed3", "\xA9ed4", "\xA9ed5", "\xA9ed6", "\xA9ed7", "\xA9ed8", "\xA9ed9",
			'name', 'tnam', 'clfn', 'fsid', 'reel', 'scen', 'shot', 'clsf', 'coll',
			'@PST', '@pti', '@sti', 'catg', 'keyw', 'sdes', 'soal', 'sonm', 'sosn', 'tvsh', 'tven',
		],
		TPrivacyCategory::CameraModel => ["\xA9mak", "\xA9mod", 'GoPr', 'vndr', 'cust'],
		TPrivacyCategory::SerialNumber => [
			'slno', 'LENS', 'CAME', 'cmid', 'clid', 'ccid', 'GUID', 'egid', 'xid ', "\xA9isr",
		],
		TPrivacyCategory::Timestamp => [
			self::KeyDate, 'yrrc', 'purd', 'date', 'rldt', 'gsst', "\xA9TIM",
			"\xA9ed1", "\xA9ed2", "\xA9ed3", "\xA9ed4", "\xA9ed5", "\xA9ed6", "\xA9ed7", "\xA9ed8", "\xA9ed9",
		],
		TPrivacyCategory::Software => [self::KeyEncoder, "\xA9swr", "\xA9enc", 'CNCV', 'CNFV', 'info', 'cver', 'hinv'],
		TPrivacyCategory::MakerNote => ['PXMN'],
		TPrivacyCategory::Thumbnail => ['covr', 'thmb', 'mcvr', 'SIGM', 'snal', 'tnal'],   // the cover picture, and previews of the video
	];

	/**
	 * @var string[] The item types the format gives to metadata of any kind: an item
	 *   typed by a MIME content type, one typed by a URI, and one an entry of the older
	 *   form describes, which states a content type and no item type.  One of these that
	 *   is not the packet is of unknown purpose, whatever refers to it.
	 */
	public const MetadataItemTypes = [TBMFFItem::MimeType, TBMFFItem::UriType, TBMFFItem::UntypedType];

	/**
	 * @var string[] The item types that are a picture or a part of one: the codings, and
	 *   the pictures derived from others.  An item of any other type is kept where it is
	 *   the primary item or a reference of {@see PictureReferences} makes it part of a
	 *   picture -- one in a coding this class has no name for, which a scrub that emptied
	 *   it would have taken -- and is of unknown purpose where nothing does.
	 */
	public const PictureItemTypes = [
		'hvc1', 'hev1', 'lhv1', 'hvt1', 'av01', 'avc1', 'vvc1', 'evc1', 'jpeg', 'j2k1', 'unci',
		'grid', 'iovl', 'iden', 'tmap', 'mski',
	];

	/**
	 * @var string[] The item references that make the items on both their sides parts of
	 *   a picture: what a picture is derived from, an auxiliary plane, a thumbnail, a base
	 *   layer, a mask.  A reference of any other type says an item describes another, or
	 *   something this class does not know.
	 */
	public const PictureReferences = [self::DerivedFromReference, 'auxl', self::ThumbnailReference, 'base', 'tbas', 'exbl', 'prem', 'mask'];

	/** @var string The item reference that says what pictures a picture is derived from: the tiles of a grid, the layers of an overlay. */
	public const DerivedFromReference = 'dimg';

	/**
	 * @var string[] The item references that say the item they are from cannot be shown
	 *   without the items they are to: what a picture is derived from, the base layers of a
	 *   layered coding, the plane its colors were multiplied by, a mask.
	 */
	public const NeedingReferences = [self::DerivedFromReference, 'base', 'tbas', 'exbl', 'prem', 'mask'];

	/**
	 * @var string[] The item properties this class knows: how each coding is configured
	 *   and how a picture is sized, turned, cropped and coloured.  A property of any other
	 *   type is kept where an item says it cannot be read without it, and is of unknown
	 *   purpose where none does.
	 */
	public const KnownProperties = [
		'hvcC', 'lhvC', 'av1C', 'avcC', 'vvcC', 'evcC', 'jpgC', 'j2kH', 'uncC', 'cmpd', 'cmpC', 'icef',
		'ispe', 'pixi', self::ColourBox, 'pasp', 'irot', 'imir', 'clap', 'auxC', 'rloc', 'lsel', 'tols',
		'a1op', 'a1lx', 'oinf', 'clli', 'mdcv', 'cclv', 'amve', 'iscl', 'rref', 'altt', 'udes',
		self::FreeBox, self::SkipBox, TBMFFBox::UuidBox,
	];

	/** @var string[] The item types that hold the record of a file's own making: a JUMBF box, the manifest of content credentials. */
	public const CredentialsItemTypes = ['jumb', 'c2pa'];

	/**
	 * @var string[] The boxes a file holds at its top level that this class knows: what
	 *   the format defines there.  One of any other type is of unknown purpose -- a
	 *   preview picture, a vendor's own -- and a `uuid` box is judged by its identifier.
	 *   One that holds the picture in a form this class does not look into is known, kept
	 *   and reported ({@see OpaqueBoxes}).
	 */
	public const KnownBoxes = [
		self::FileTypeBox, 'styp', self::MovieBox, 'moof', 'mfra', self::MediaDataBox, self::MetaBox,
		self::FreeBox, self::SkipBox, 'wide', 'sidx', 'ssix', 'pdin', 'prft', 'uuid', self::IdentifiedMediaDataBox, 'mini',
	];

	/**
	 * @var array<string, string> The boxes that are the picture or the movie in a form this
	 *   class does not look into, each with what it is: the minimized form of a still, which
	 *   packs what `meta` and `mdat` say into one box; the movie box of a QuickTime movie,
	 *   compressed; media data under an identifier, which items and fragments may count from
	 *   and not from the file, as far as no item names it; the shape a track is shown in, as
	 *   a compressed picture, or as a region that is no rectangle.  Taken for boxes of
	 *   unknown purpose they were made free space, and the picture was gone.  And the data a
	 *   protection system hands its player, in a form only that system knows, and what each
	 *   sample is decrypted by where it is not in the form that has, without which nothing is
	 *   played.  Each stays, and is reported ({@see OpaqueData}), since it may hold metadata
	 *   as well.
	 */
	public const OpaqueBoxes = [
		'mini' => 'a still in its minimized form',
		'cmov' => 'the compressed header of a movie',
		self::IdentifiedMediaDataBox => 'media data under an identifier of its own that no item names',
		'pssh' => 'the data of a protection system',
		'crgn' => 'a region that is no rectangle',
		'kmat' => 'the shape of a track as a compressed picture',
		self::SampleEncryptionBox => 'what samples are decrypted by, in no form this library knows',
	];

	/**
	 * @var array<string, string[]> The boxes that say how a track is played or grouped, and
	 *   may hold more kinds of boxes than this class knows, each with those it does know:
	 *   the groups a track is of, the sizes it is shown at, the header of QuickTime's own
	 *   media.  A box of another kind in one is kept, since a player may need it, and
	 *   reported ({@see OpaqueData}).
	 */
	public const OpenBoxes = [
		'trgr' => ['msrc', 'ster', 'cstg'],
		'tapt' => ['clef', 'prof', 'enof'],
		'gmhd' => ['gmin', 'text', 'tmcd', 'gpmd'],
	];

	/** @var string The type of the data reference that is to media data under an identifier. */
	private const IdentifiedReference = 'imdt';

	/** @var string[] The types of the reference a movie makes to another it may be played from: an address, and the two ways of a Macintosh. */
	private const ReferenceTypes = ['url ', 'alis', 'rsrc'];

	/** @var string The box that states what each sample of a protected track is decrypted by. */
	public const SampleEncryptionBox = 'senc';

	/**
	 * @var string[] The boxes that are kept for what a movie is played by, and only in the
	 *   form their format gives them ({@see isInForm()}): one that is not in it is no such
	 *   box, and of unknown purpose.
	 */
	private const FormBoxes = ['rmda', self::MovieReferenceBox, 'rmdr', 'rmcs', 'rmvc', 'rmcd', 'rmqu', 'ctab', 'crgn', 'stps', 'csgp'];

	/** @var string What {@see getUnreadData()} calls the boxes a picture or a movie is shown by that are in a form that is not looked into. */
	public const OpaqueData = 'boxes that are not looked into';

	/** @var string What {@see getUnreadData()} calls the JPEG pictures among the items that a scrub does not open. */
	public const UnreadPictures = 'JPEG items that are not looked into';

	/** @var string What {@see getUnreadData()} calls the pictures that are stored in the bytes of a JPEG item, and keep those bytes when it is cleaned. */
	public const SharedPictures = 'pictures stored in the bytes of a JPEG item';

	/** @var string The type of the items that are whole JPEG files, with the segments such a file has. */
	public const JpegItemType = 'jpeg';

	/**
	 * @var array<string, string[]> The boxes each box that holds boxes may hold, by its
	 *   type, the top of the file under the empty one: what the format defines there.  A
	 *   box of any other type is of unknown purpose where it lies, at any depth.  Padding
	 *   may lie anywhere and a `uuid` box is judged by its identifier, so neither is
	 *   named.  A box not listed here holds entries its own reader judges ({@see ListBoxes}),
	 *   or boxes that are kept whatever they are ({@see OpenBoxes}), or what this class does
	 *   not look into.
	 */
	public const KnownChildren = [
		'' => self::KnownBoxes,
		self::MovieBox => [
			'mvhd', 'iods', self::TrackBox, 'mvex', self::UserDataBox, self::MetaBox, 'pssh', self::GpsListBox,
			'cmov', 'rmra', 'ctab', 'clip',
		],
		self::TrackBox => ['tkhd', 'tref', 'trgr', 'edts', 'mdia', self::UserDataBox, self::MetaBox, 'tapt', 'load', 'clip', 'matt', self::SampleEncryptionBox],
		'clip' => ['crgn'],
		'matt' => ['kmat'],
		// The other files a QuickTime movie may be played from, each by what a player needs for it.
		'rmra' => ['rmda'],
		'rmda' => [self::MovieReferenceBox, 'rmdr', 'rmcs', 'rmvc', 'rmcd', 'rmqu'],
		'edts' => ['elst'],
		'mdia' => ['mdhd', self::HandlerBox, 'elng', 'minf'],
		'minf' => ['vmhd', 'smhd', 'hmhd', 'sthd', 'nmhd', 'gmhd', self::HandlerBox, 'dinf', 'stbl'],
		'dinf' => ['dref'],
		'stbl' => [
			'stsd', 'stts', 'ctts', 'cslg', 'stsc', 'stsz', 'stz2', 'stco', 'co64', 'stss', 'stsh',
			'padb', 'stdp', 'sdtp', 'sbgp', 'sgpd', 'subs', 'saiz', 'saio', 'stps', 'csgp', self::SampleEncryptionBox,
		],
		'mvex' => ['mehd', 'trex', 'leva', 'trep'],
		'moof' => ['mfhd', 'traf', self::MetaBox, self::UserDataBox, 'pssh'],
		'traf' => ['tfhd', 'tfdt', 'trun', 'sbgp', 'sgpd', 'subs', 'saiz', 'saio', self::SampleEncryptionBox, 'sdtp', 'csgp', self::MetaBox, self::UserDataBox],
		'mfra' => ['tfra', 'mfro'],
		self::MetaBox => [
			self::HandlerBox, self::PrimaryItemBox, self::ItemLocationBox, self::ItemInfoBox, self::ItemReferenceBox,
			self::ItemPropertiesBox, self::ItemDataBox, 'dinf', 'ipro', 'grpl', self::ItemListBox, self::KeysBox,
		],
		self::ItemPropertiesBox => [self::ItemPropertyContainerBox, self::ItemPropertyAssociationBox],
	];

	/**
	 * @var string[] The boxes that may be there more than once where they are known
	 *   ({@see KnownChildren}).  One of any other type is there once: found again, it is
	 *   what no accessor reads, an unread carrier whatever it holds.
	 */
	public const RepeatableBoxes = [
		self::TrackBox, self::MediaDataBox, 'moof', 'styp', 'sidx', 'ssix', 'prft', 'traf', 'trun', 'trex', 'tfra',
		'pssh', 'sbgp', 'sgpd', 'subs', 'saiz', 'saio', 'csgp', self::ItemPropertyAssociationBox, self::IdentifiedMediaDataBox,
		'msrc', 'ster', 'cstg',
		self::FreeBox, self::SkipBox, 'wide', TBMFFBox::UuidBox,
	];

	/** @var string[] The boxes that are padding: free space, and the placeholder QuickTime leaves for a longer length. */
	public const PaddingBoxes = [self::FreeBox, self::SkipBox, 'wide'];

	/**
	 * @var string[] The boxes whose children are entries of their own kind and no boxes of
	 *   the format: the atoms of user data, the tags of a list, the properties and the
	 *   references of items, the groups of them.  Each is judged by what reads it, and
	 *   none is looked into -- but for the `meta` box, which is one wherever it lies.
	 */
	public const ListBoxes = [self::UserDataBox, self::ItemListBox, self::ItemPropertyContainerBox, self::ItemReferenceBox, 'grpl'];

	/**
	 * @var array<int, string[]> The keys of Apple's keyed metadata (a `meta` box whose
	 *   handler is `mdta`, in the movie box or a track) that each {@see TPrivacyCategory}
	 *   flag removes.  This is where a phone records where a video was taken.  A key that
	 *   says two things -- when a position was fixed -- is under both, and goes with either.
	 */
	protected const KeyedPrivacyKeys = [
		TPrivacyCategory::Location => [
			'com.apple.quicktime.location.ISO6709', 'com.apple.quicktime.location.name', 'com.apple.quicktime.location.body',
			'com.apple.quicktime.location.note', 'com.apple.quicktime.location.role', 'com.apple.quicktime.location.date',
			'com.apple.quicktime.location.accuracy.horizontal', 'com.apple.quicktime.direction.facing', 'com.apple.quicktime.direction.motion',
		],
		TPrivacyCategory::Author => [
			'com.apple.quicktime.author', 'com.apple.quicktime.artist', 'com.apple.quicktime.copyright',
			'com.apple.quicktime.producer', 'com.apple.quicktime.director', 'com.apple.quicktime.publisher',
		],
		TPrivacyCategory::Description => [
			'com.apple.quicktime.title', 'com.apple.quicktime.description', 'com.apple.quicktime.comment', 'com.apple.quicktime.keywords',
			'com.apple.quicktime.displayname', 'com.apple.quicktime.information', 'com.apple.quicktime.album', 'com.apple.quicktime.genre',
			'com.apple.quicktime.collection.user',
		],
		TPrivacyCategory::CameraModel => [
			'com.apple.quicktime.make', 'com.apple.quicktime.model', 'com.apple.quicktime.camera.lens_model',
			'com.android.manufacturer', 'com.android.model',
		],
		TPrivacyCategory::SerialNumber => ['com.apple.quicktime.content.identifier', 'com.apple.quicktime.camera.identifier'],
		TPrivacyCategory::Timestamp => [
			'com.apple.quicktime.creationdate', 'com.apple.quicktime.year', 'com.apple.quicktime.creation_time',
			'com.apple.quicktime.location.date', 'samsung.android.utc_offset',
		],
		TPrivacyCategory::Software => [
			'com.apple.quicktime.software', 'com.apple.quicktime.version', 'com.android.version',
			'com.apple.quicktime.encoder', 'com.apple.quicktime.Encoded_With', 'com.apple.quicktime.player.version',
		],
		TPrivacyCategory::Thumbnail => ['com.apple.quicktime.artwork'],
	];

	/**
	 * @var string[] The keys of Apple's keyed metadata that describe the video and nobody
	 *   else, which every scrub leaves.  A key in neither list has no known purpose.
	 */
	public const KeyedPictureKeys = [
		'com.apple.quicktime.camera.focal_length.35mm_equivalent', 'com.apple.quicktime.live-photo.auto',
		'com.apple.quicktime.live-photo.vitality-score', 'com.apple.quicktime.live-photo.vitality-scoring-version',
		'com.apple.quicktime.full-frame-rate-playback-intent', 'com.android.capture.fps',
	];

	/**
	 * @var array<int, int[]> The types of a value of keyed metadata that are a number, each
	 *   with the lengths a number of it has: integers of one to eight bytes, and the two
	 *   floating-point forms.  A key that describes the video ({@see KeyedPictureKeys}) says
	 *   a number of it -- a focal length, a rate, a score -- and is kept as that; holding
	 *   text, or anything else, it is of unknown purpose.
	 */
	public const KeyedNumberTypes = [
		21 => [1, 2, 3, 4, 8], 22 => [1, 2, 3, 4, 8], 23 => [4], 24 => [8],
		65 => [1], 66 => [2], 67 => [4], 74 => [8], 75 => [1], 76 => [2], 77 => [4], 78 => [8],
	];

	/**
	 * @var array<string, int> The item properties of one fixed form, each with the length
	 *   of its payload.  What one holds after that is no part of it.
	 */
	public const PropertyLengths = [
		'ispe' => 12, 'pasp' => 8, 'irot' => 1, 'imir' => 1, 'clap' => 32, 'clli' => 4, 'mdcv' => 24,
		'rloc' => 12, 'lsel' => 2, 'a1op' => 1,
		'amve' => 8,    // the illuminance of the room it is meant to be seen in, and the colour of its light
		'tols' => 6,    // after the version and the flags, which output layer set is shown
		'iscl' => 12,   // after the version and the flags, the fractions the picture is scaled by
	];

	/**
	 * @var array<string, array<int, int>> The boxes of a movie of one fixed form, each
	 *   with the length of its payload, version and flags included, in each version it
	 *   has: the headers of the movie, of a track and of its media, with their times of
	 *   four bytes or of eight; the headers of a picture's and a sound's media; the
	 *   duration of a fragmented movie, the defaults of its tracks, the number of a
	 *   fragment, the time it begins at, and the wall-clock time a fragment's media was
	 *   produced at; the headers of hint, subtitle and other media; how composition times
	 *   relate to decoding times; the length of the index of fragments; the sizes a track
	 *   is shown at; the groups a track is of; the primary item.  QuickTime gives some of
	 *   them other names and the same lengths.
	 */
	public const HeaderLengths = [
		'mvhd' => [100, 112], 'tkhd' => [84, 96], 'mdhd' => [24, 36],
		'vmhd' => [12], 'smhd' => [8],
		'mehd' => [8, 12], 'trex' => [24], 'mfhd' => [8], 'tfdt' => [8, 12], 'prft' => [20, 24],
		'hmhd' => [20], 'sthd' => [4], 'nmhd' => [4], 'cslg' => [24, 44], 'mfro' => [8],
		'clef' => [12], 'prof' => [12], 'enof' => [12], 'gmin' => [16],
		'msrc' => [8], 'ster' => [12], 'cstg' => [8],
		self::PrimaryItemBox => [6, 8],
	];

	/**
	 * @var array<string, int> The boxes of QuickTime of one fixed form that state no
	 *   version, each with the length of its payload: how a track is to be loaded, and what
	 *   a player needs to play one of the files a movie names.
	 */
	public const PlainLengths = ['load' => 16, 'rmdr' => 8, 'rmcs' => 6, 'rmvc' => 18, 'rmcd' => 28, 'rmqu' => 4];

	/** @var array<string, int> The boxes inside the media header of QuickTime's own media (`gmhd`), each with the length of its payload. */
	public const MediaHeaderLengths = ['text' => 36, 'gpmd' => 8];

	/**
	 * @var array<string, int> The descriptions of groups of samples of one fixed form, each
	 *   with its length: a `sgpd` box of version 0 does not state it.
	 */
	public const SampleGroupLengths = ['roll' => 2, 'prol' => 2, 'rap ' => 1, 'tele' => 1, 'sync' => 1, 'tsas' => 0, 'stsa' => 0];

	/** @var int The most files a movie names to be played in its place ({@see MovieReferenceBox}) that are taken for such; the rest are what no reader looks at. */
	public const MaxMovieReferences = 16;
	/**
	 * @var int The most bytes the lists a file has of its samples hold together without a
	 *   word of it: their groups in the compact form (`csgp`) and, in a fragment, what each
	 *   depends on (`sdtp`).  Each is as long as the samples it is for, and those a fragment
	 *   may state without a byte to show for them.  Lists of more are kept as well, and
	 *   reported ({@see OpaqueData}).
	 */
	public const MaxSampleLists = 4096;
	/** @var int The most groups of samples a track says how to begin again from (`assp` in `trep`) in a box that is taken for one. */
	private const MaxStartupGroups = 16;
	/** @var string[] The boxes whose length is found by going through what they say ({@see measureTable()}). */
	private const MeasuredBoxes = [
		'stsz', 'trun', 'tfhd', 'stz2', 'sdtp', 'stdp', 'padb', 'stsh', 'tfra', 'sidx', 'ssix', 'leva', 'subs', 'saiz', 'saio',
		'sbgp', 'sgpd', 'trep', 'elng', 'iods', 'pssh', 'styp', 'ctab', 'crgn', 'csgp',
	];

	/**
	 * @var array<string, array<int, int>> The tables of a movie, each with the length of
	 *   one of its entries in each version it has: the edits of a track; the durations,
	 *   the offsets of composition time, the samples that can be decoded alone, the chunks
	 *   and the samples in each, of a track's samples.
	 */
	public const TableLengths = [
		'elst' => [12, 20], 'stts' => [8], 'ctts' => [8, 8], 'stss' => [4], 'stps' => [4], 'stco' => [4], 'co64' => [8], 'stsc' => [12],
	];

	/**
	 * @var string[] How the name of an auxiliary picture begins where the property that
	 *   names it goes on to say more: the planes a video coding defines, each followed by
	 *   the message of that coding that describes the plane.  After any other name the
	 *   property is defined to hold nothing.
	 */
	public const AuxiliarySubtypes = ['urn:mpeg:hevc:2015:auxid:', 'urn:mpeg:avc:2015:auxid:'];

	/** @var string The box in which a QuickTime movie names another file it may be played from. */
	public const MovieReferenceBox = 'rdrf';

	/** @var string The box that lists where the media of a track or of the items lies. */
	public const DataReferenceBox = 'dref';

	/**
	 * @var string[] The handlers of the tracks whose samples are pictures: a video, the
	 *   pictures of an image sequence, and an auxiliary plane of either.  Each describes
	 *   its samples as a picture is described.
	 */
	public const PictureHandlers = ['vide', 'pict', 'auxv'];

	/**
	 * @var string[] The boxes the description of a picture track's samples may hold after
	 *   its own fields ({@see SampleEntryBoxes}).
	 */
	public const PictureEntryBoxes = [
		'avcC', 'hvcC', 'lhvC', 'av1C', 'vpcC', 'vvcC', 'evcC', 'esds', 'd263', 'dvcC', 'dvvC', 'dvwC', 'glbl', 'jpgC',
		self::ColourBox, 'pasp', 'clap', 'btrt', 'fiel', 'gama', 'mdcv', 'clli', 'SmDm', 'CoLL', 'cclv', 'amve',
		'sinf', 'ccst', 'st3d', 'sv3d', 'vexu', 'hfov', 'ACLR', 'APRG', 'ARES', self::FreeBox, self::SkipBox,
		'mvcC', 'svcC', 'm4ds', 'dvc1', 'jp2h', 'j2kH', 'SMI ', 'lvcC', 'uncC', 'cmpd', 'apvC', 'hvcE', 'avcE', 'rinf',
		'auxi', 'mjqt', 'mjht', 'strf',
	];

	/**
	 * @var array<string, string[]> The boxes the description of a track's samples may hold
	 *   after its own fields, by the handler of the track: the boxes a decoder is
	 *   configured by or a reader lays the samples out by -- how each coding is configured,
	 *   how a picture is sized and coloured, how sound is laid out, and what protects
	 *   either -- as the specification of each puts them there.  A box of any other type
	 *   there is of unknown purpose, a `uuid` box among them: a default scrub must not
	 *   cost a track the configuration it is decoded by, so a coding's own box belongs here.
	 *   The description of a timecode has no box a reader needs: the one QuickTime defines
	 *   there names the tape the pictures came from, which is text of someone's choosing.
	 */
	public const SampleEntryBoxes = [
		'vide' => self::PictureEntryBoxes,
		'pict' => self::PictureEntryBoxes,
		'auxv' => self::PictureEntryBoxes,
		'soun' => [
			'esds', 'wave', 'chan', 'dac3', 'dec3', 'dac4', 'dOps', 'dfLa', 'alac', 'btrt', 'sinf', 'srat', 'chnl', 'pcmC',
			'damr', 'dmlp', 'ddts', 'udts', 'frma', 'enda', self::FreeBox, self::SkipBox,
			'mhaC', 'dmix', 'ludt', 'udc1', 'udc2', 'udi1', 'udi2', 'iacb', 'SA3D', 'wfex', 'glbl', 'dsmv', 'dqcp', 'devc',
			'dawp', 'rinf',
		],
		'tmcd' => [self::FreeBox, self::SkipBox],
	];

	/** @var string What {@see getUnreadData()} calls what a kept box holds past its definition. */
	public const DefinedExcess = 'bytes after the end of what a box is defined to hold';

	/** @var string What {@see getUnreadData()} calls the reserved fields of a movie's header that hold data. */
	public const ReservedData = 'reserved fields that hold data';

	/** @var string What {@see getUnreadData()} calls the references to media in other files, where a scrub is to remove them. */
	public const DataReferences = 'references to media in other files';

	/** @var string What {@see getUnreadData()} calls the boxes of unknown purpose in the description of a track's samples. */
	public const SampleEntryStrangers = 'boxes of unknown purpose in a sample description';

	/**
	 * @var string[] The handlers of the tracks that are the movie: its pictures, an
	 *   auxiliary plane of them, its sound, and the timecode that numbers its frames.  A
	 *   track of any other handler is kept by no scrub of everything: its samples are
	 *   text, timed metadata or nothing this class knows ({@see trackCategory()}).  Nor
	 *   is one of these that describes its samples as text or as timed metadata.
	 */
	public const MediaHandlers = [...self::PictureHandlers, 'soun', 'tmcd'];

	/**
	 * @var string[] The handlers of the tracks whose samples are text someone wrote: the
	 *   text of QuickTime, the titles of chapters among it, subtitles in QuickTime's form
	 *   and in the format's, subtitles drawn as pictures, and closed captions.
	 */
	public const TextHandlers = ['text', 'sbtl', 'subt', 'subp', 'clcp'];

	/**
	 * @var string[] The descriptions of samples that are text someone wrote, whatever the
	 *   handler of their track: the text of QuickTime and of 3GPP, subtitles in XML, in
	 *   plain text and in WebVTT, plain text, and the two forms of closed captions.
	 */
	public const TextSampleEntries = ['text', 'tx3g', 'stpp', 'sbtt', 'wvtt', 'stxt', 'c608', 'c708'];

	/**
	 * @var string[] The descriptions of samples that are pictures, whatever the handler of
	 *   their track: the codings of video (H.264, HEVC and their layered and Dolby Vision
	 *   forms, VVC, AV1, VP8 and VP9, MPEG-4 Part 2, H.263, the forms of JPEG and JPEG
	 *   2000, ProRes, DV, the codings QuickTime names, uncompressed pictures) and their
	 *   protected and restricted forms.
	 */
	public const PictureSampleEntries = [
		'avc1', 'avc2', 'avc3', 'avc4', 'hvc1', 'hev1', 'hvc2', 'hev2', 'hvc3', 'hev3', 'lhv1', 'lhe1', 'dvh1', 'dvhe',
		'dva1', 'dvav', 'dav1', 'mvc1', 'mvc2', 'svc1', 'vvc1', 'vvi1', 'evc1', 'av01', 'vp08', 'vp09', 'mp4v', 's263',
		'h263', 'jpeg', 'mjpa', 'mjpb', 'mjp2', 'j2ki', 'apch', 'apcn', 'apcs', 'apco', 'ap4h', 'ap4x', 'aprh', 'aprn',
		'apv1', 'dvc ', 'dvcp', 'dvpp', 'dv5n', 'dv5p', 'dvh2', 'dvh3', 'dvh5', 'dvh6', 'dvhp', 'dvhq', 'avs3',
		'rle ', 'raw ', 'png ', 'tiff', 'gif ', 'SVQ1', 'SVQ3', 'cvid', 'smc ', 'rpza', 'yuv2', '2vuy', 'v210', 'uncv',
		'encv', 'resv',
	];

	/**
	 * @var string[] The descriptions of samples that are sound, whatever the handler of
	 *   their track: AAC and MPEG audio, AC-3, E-AC-3 and AC-4, Opus, FLAC, ALAC, AMR,
	 *   MPEG-H, DTS, MLP, IAMF, the forms of PCM, μ-law, A-law and IMA, and the protected form.
	 */
	public const SoundSampleEntries = [
		'mp4a', '.mp3', 'ac-3', 'ec-3', 'ac-4', 'Opus', 'fLaC', 'alac', 'samr', 'sawb', 'sawp', 'mha1', 'mha2', 'mhm1',
		'mhm2', 'dtsc', 'dtsh', 'dtsl', 'dtse', 'dtsx', 'mlpa', 'lpcm', 'ipcm', 'fpcm', 'sowt', 'twos', 'in24', 'in32',
		'fl32', 'fl64', 'ulaw', 'alaw', 'ima4', 'iamf', 'enca',
	];

	/** @var string The description of the samples of a timecode, and the handler of its track. */
	public const TimecodeSampleEntry = 'tmcd';

	/** @var string The handler of a track of timed metadata. */
	public const MetadataHandler = 'meta';

	/**
	 * @var string[] The descriptions of samples that are timed metadata, whatever the
	 *   handler of their track: Apple's boxed metadata, and the format's metadata in
	 *   text, in XML and by the address of what defines it.
	 */
	public const MetadataSampleEntries = [self::KeyedSampleEntry, 'mett', 'metx', 'urim'];

	/**
	 * @var string The box in which a dashcam's movie lists where the blocks of its
	 *   positions lie in the media data (Novatek's, and the cameras built on it): a track
	 *   of {@see TPrivacyCategory::Location} to a scrub, which goes with them ({@see findTracks()}).
	 */
	public const GpsListBox = 'gps ';

	/** @var string[] The handlers of the tracks that record where the camera was and how it moved. */
	public const LocationHandlers = ['camm'];

	/**
	 * @var string[] The descriptions of samples that record where the camera was, whatever
	 *   the handler of their track: Google's camera motion metadata and GoPro's telemetry,
	 *   each of which holds the positions a GPS receiver gave while the video was taken.
	 *   Apple's boxed metadata ({@see KeyedSampleEntry}) is told by the keys it declares.
	 */
	public const LocationSampleEntries = ['camm', 'gpmd'];

	/**
	 * @var string The description of the samples of Apple's boxed metadata, which declares
	 *   the keys its samples hold values of: a track of it that declares a key of
	 *   {@see KeyedPrivacyKeys} under {@see TPrivacyCategory::Location} says where each
	 *   moment of the video was taken.
	 */
	public const KeyedSampleEntry = 'mebx';

	/** @var int The categories a track that is no picture and no sound falls under ({@see trackCategory()}). */
	public const TrackCategories = TPrivacyCategory::Location | TPrivacyCategory::Description | TPrivacyCategory::UnreadCarrier | TPrivacyCategory::UnknownBlock;

	/** @var string What {@see getUnreadData()} calls the tracks of timed metadata of a kind this class has no name for. */
	public const UnreadTracks = 'metadata tracks not read';

	/** @var string What {@see getUnreadData()} calls the tracks that are neither pictures, sound, text nor timed metadata. */
	public const UnknownTracks = 'tracks of unknown purpose';

	/** @var string What {@see getUnreadData()} calls the tracks a scrub would remove and cannot, since nothing says where their samples lie. */
	public const UnlocatedTracks = 'tracks whose samples are not located';

	/**
	 * @var string What {@see getUnreadData()} calls the data that boxes no accessor reads
	 *   locate -- the samples of the tracks of a movie box after the first, the bytes of the
	 *   items of a `meta` box in the movie -- where the file does not say where all of it
	 *   lies ({@see locateDataOf()}).  A scrub takes the boxes out, since what they say is
	 *   metadata like any other, and zeroes what it located of their data; this it cannot
	 *   find, and it stays.  Named by the tracks and item tables that say it is there.
	 */
	public const UnlocatedData = 'data of boxes not read that is not located';

	/**
	 * @var string What {@see getUnreadData()} calls the items that are not pictures and
	 *   whose extents are past the part ceiling ({@see TImageFile::getMaxParts()}): with the
	 *   extents of the items before them, more than the file may be read for.  An Exif block
	 *   or a packet among them reads as absent.  A scrub of unread carriers takes them out of
	 *   a still ({@see removeItemsPastCeiling()}), and refuses a movie, whose media data
	 *   other tables address.
	 */
	public const ItemsPastCeiling = 'items whose extents are past the part ceiling';

	/** @var string The handler type of Apple's keyed metadata. */
	public const KeyedHandler = 'mdta';

	/** @var string The box of keyed metadata that names its keys. */
	public const KeysBox = 'keys';

	/**
	 * @var string[] The user data atoms 3GPP defines as text (TS 26.244, 8): the title, the
	 *   author, the description, the copyright, the performer, the genre and the album of a
	 *   recording.  Each opens with a version and flags, all of them zero, then states the
	 *   language in two bytes and holds the text to a zero that ends it, in UTF-8, or in
	 *   UTF-16 behind a byte order mark; an album may state the number of the track after
	 *   it.  An atom of one of these types that opens with a length is QuickTime's form, as
	 *   some writers use it, and is read as that ({@see readAtomText()}).
	 */
	public const ThreeGppText = ['titl', 'auth', 'dscp', 'cprt', 'perf', 'gnre', 'albm'];

	/**
	 * @var string[] The user data atoms 3GPP defines as more than a text: a year, a rating
	 *   and a classification behind who gives them, a list of keywords, and a place with its
	 *   position.  One that opens with a version and flags of zero is in that form, and is
	 *   neither read as text nor written as it: a text in its place is no such atom.
	 */
	public const ThreeGppRecords = ['yrrc', 'rtng', 'clsf', 'kywd', 'loci'];

	/** @var string[] The children of a user data box that are no text atom: the lists and packets read as what they are, padding, and a `uuid` box, which is whose its identifier says. */
	public const KnownUserData = [self::MetaBox, self::QuickTimeXmpAtom, self::FreeBox, self::SkipBox, TBMFFBox::UuidBox];

	/** Adobe's user type for the `uuid` box that carries an XMP packet. */
	public const XmpUuid = "\xBE\x7A\xCF\xCB\x97\xA9\x42\xE8\x9C\x71\x99\x94\x91\xE3\xAF\xAC";

	/** The brands this class names; any other is reported as the generic format. */
	public const BrandFormats = [
		'heic' => 'HEIF', 'heix' => 'HEIF', 'hevc' => 'HEIF', 'mif1' => 'HEIF', 'msf1' => 'HEIF',
		'avif' => 'AVIF', 'avis' => 'AVIF',
		'qt  ' => 'MOV',
		'isom' => 'MP4', 'mp41' => 'MP4', 'mp42' => 'MP4', 'M4V ' => 'MP4', 'M4A ' => 'MP4',
	];

	/** @var array<int, TBMFFBox> The top-level boxes, in file order. */
	private array $_boxes = [];

	/** @var string Trailing bytes that are not a whole box, kept for a faithful rewrite. */
	private string $_remainder = '';

	/** @var ?array<int, TBMFFItem> The items of the `meta` box, or null until read. */
	private ?array $_items = null;

	/**
	 * @var array<int, array{0: TBMFFItem, 1: int}> The items whose extents were more than
	 *   the file may be read for, each with the length they state together, found when the
	 *   items were read ({@see readItemLocations()}).
	 */
	private array $_pastCeiling = [];

	/** @var array<int, TBMFFItem> The items by id ({@see idKey()}), as long as they are held. */
	private array $_byId = [];

	/**
	 * @var array<int, int> The lengths of the pictures whose one extent states a length of
	 *   none, by {@see idKey()}: what it lies in from there on ({@see readItemLocations()}).
	 */
	private array $_toEnd = [];

	/** @var int The boxes the file was read as, at every depth: its share of the part ceiling. */
	private int $_boxParts = 0;

	/** @var int The items last read from the `meta` box, which are held as long as the boxes are. */
	private int $_itemParts = 0;

	/** @var int The length of the file as it was read, which the part ceiling allows for. */
	private int $_length = 0;

	/**
	 * @var int The bytes held beside what the file was read with: the boxes added after its
	 *   last box ({@see appendBox()}), and the bytes written over media data a lazy read
	 *   left in its source, which are held beside it until the file is written, each byte
	 *   once however often it is written ({@see BMFF\TBMFFBox::getPatchedLength()}).  They
	 *   are paid for with the file ({@see getHeldSize()}).
	 */
	private int $_heldBeside = 0;

	/** @var int The number item and track ids are combined with for a key ({@see idKey()}), chosen when first needed. */
	private static int $_idSeed = 0;

	/** @var ?int The length of the source of a lazy read, of which {@see $_length} bytes are held; null for a file read whole. */
	private ?int $_sourceLength = null;

	/** @var bool Whether an item's old bytes are overwritten where another extent shares them. */
	private bool $_overwriteShared = false;

	/**
	 * @var array<int, true> The pictures that kept bytes of a JPEG item a scrub cleaned and
	 *   wrote elsewhere, by {@see idKey()}: read again, the file no longer says that they
	 *   were that item's.
	 */
	private array $_keptShared = [];

	/** @var bool Whether a scrub is running, which puts an item's cleaned bytes elsewhere where another item shares its old ones. */
	private bool $_scrubbing = false;

	/** @var int The {@see TPrivacyCategory} flags the running scrub was asked for; 0 when none runs. */
	private int $_scrubTypes = 0;

	/**
	 * @var int What the running scrub removed beside what it was asked for by name: media
	 *   data no item names that came to light once the items past the part ceiling were
	 *   gone ({@see removeItemsPastCeiling()}).
	 */
	private int $_revealed = 0;

	/** @var bool Whether a scrub removes the references a movie makes to media in other files. */
	private bool $_removeDataReferences = false;

	/** @var ?array<string, array> What a pass that changes nothing has found so far, by what found it; null outside one ({@see inPass()}). */
	private ?array $_pass = null;

	/**
	 * Copies the boxes with the file.  Its items are read again, out of the copies.
	 */
	public function __clone()
	{
		parent::__clone();
		$this->_boxes = array_map(static fn (TBMFFBox $box): TBMFFBox => clone $box, $this->_boxes);
		$this->_items = $this->_pass = null;
		$this->_byId = $this->_toEnd = $this->_keptShared = [];   // found again with the items of the copy
	}

	/**
	 * Returns the format name, from the `ftyp` brand.
	 * @return string The format name (`HEIF`, `AVIF`, `MP4`, `MOV`, or `BMFF`).
	 */
	public function getFormat(): string
	{
		return self::BrandFormats[$this->getBrand()] ?? 'BMFF';
	}

	/**
	 * Indicates whether the bytes are an ISO base media file: a `ftyp` box at the very
	 * start, which every brand of the format begins with.
	 * @param string $data The candidate bytes.
	 * @return bool Whether the data is an ISO base media file.
	 */
	public static function isBMFF(string $data): bool
	{
		if (strlen($data) < 16 || substr($data, 4, 4) !== self::FileTypeBox) {
			return false;
		}
		$length = (int) unpack('N', substr($data, 0, 4))[1];
		return $length >= 16 && $length <= strlen($data);
	}

	/**
	 * Returns the major brand of the `ftyp` box.
	 * @return string The brand, empty when there is no readable `ftyp`.
	 */
	public function getBrand(): string
	{
		return substr((string) $this->getBox(self::FileTypeBox)?->getPayload(), 0, 4);
	}

	/**
	 * Returns the compatible brands the `ftyp` box lists after the major brand and the minor
	 * version.
	 * @return array<int, string> The compatible brands.
	 */
	public function getCompatibleBrands(): array
	{
		$payload = (string) $this->getBox(self::FileTypeBox)?->getPayload();
		return str_split(substr($payload, 8, intdiv(max(0, strlen($payload) - 8), 4) * 4) ?: '', 4);
	}

	/**
	 * Returns the top-level boxes in file order.
	 * @return array<int, TBMFFBox> The boxes.
	 */
	public function getBoxes(): array
	{
		return $this->_boxes;
	}

	/**
	 * Replaces the top-level boxes wholesale.  Only the last of them may run to the end of
	 * the file ({@see TBMFFBox::boundSequence()}).  The first is the `ftyp` box, as it is of
	 * every file of the format: written without it, the boxes were no file this class or
	 * any reader would open.
	 * @param array<int, TBMFFBox> $value The boxes in file order.
	 * @throws TInvalidDataTypeException When a value after the first is not a {@see TBMFFBox}.
	 * @throws TInvalidDataValueException When the first is not a `ftyp` box that names a brand.
	 * @throws TIOException When a box follows one that is cut short.
	 */
	public function setBoxes(array $value): void
	{
		// Checked before anything is changed: a list that is refused leaves the file as it was.
		$first = reset($value);
		if (!$first instanceof TBMFFBox || !self::isBMFF($first->toBinary())) {
			throw new TInvalidDataValueException('bmff_boxes_need_ftyp');
		}
		$this->_boxes = static::BoxClass::boundSequence($value);
		$this->_items = null;
	}

	/**
	 * Adds a box after the last one.  A last box that ran to the end of the file is made
	 * to state its length, since it no longer does: left as it was, it took the new box
	 * for its own payload when the file was next read, and what a setter had accepted was
	 * gone.  The bytes after the last box that are no box stay last, and so are moved by
	 * the length of the new one -- which is refused where something may address them,
	 * unless they open with zeros that can be made the header of a box that holds the rest
	 * of them ({@see canEncloseRemainder()}).
	 * @param TBMFFBox $box The box.
	 * @throws TIOException When the last box is cut short, or the file ends in bytes
	 *   that are no whole box and that an offset in it may address.
	 */
	protected function appendBox(TBMFFBox $box): void
	{
		if ($this->_remainder !== '' && $this->isRemainderAddressed()) {
			if (!$this->canEncloseRemainder()) {
				throw new TIOException('bmff_remainder_addressed');
			}
			$this->_boxes[] = new (static::BoxClass)(self::FreeBox, substr($this->_remainder, self::MinimumBox));
			$this->_remainder = '';
		}
		$this->stateOpenLengths();
		$this->_boxes = static::BoxClass::boundSequence([...$this->_boxes, $box]);
		$this->_heldBeside += self::lengthOf($box);
	}

	/**
	 * Makes each picture stored to the end of what it lies in state its length, before a
	 * box is added after it: a reader that takes a length of none for the rest of the file
	 * would have the new box for a part of the picture.  One whose field cannot state it is
	 * left as it is.
	 */
	private function stateOpenLengths(): void
	{
		$this->getItems();
		$open = array_filter($this->_toEnd);
		$iloc = $open === [] ? null : $this->getMetaBox()?->getChild(self::ItemLocationBox);
		$table = (string) $iloc?->getPayload();
		foreach ($open as $key => $length) {
			$item = $this->_byId[$key];
			if ($item->fits($item->getOffset(), $length)) {
				$item->writeLocationInto($table, $item->getOffset(), $length);
			}
		}
		$iloc?->setPayload($table);
	}

	/**
	 * Tells how many bytes after the last box stay after a box that is added
	 * ({@see appendBox()}): all of them, but where they are made a box.
	 * @return int The bytes.
	 */
	protected function getRemainderAfterAppend(): int
	{
		return $this->_remainder !== '' && $this->isRemainderAddressed() && $this->canEncloseRemainder() ? 0 : strlen($this->_remainder);
	}

	/**
	 * Tells whether the bytes after the last box of a still can be made a `free` box: they
	 * open with eight zero bytes that no item is stored in, its header is written over
	 * those, and what follows them, an item stored there with it, is its payload, so
	 * nothing moves and a box may follow it.  Zeros there are no box
	 * ({@see TBMFFBox::ZeroType}); read as one, they ran to the end of the file and a box
	 * could be added after them, which this keeps true now that they are read as what
	 * they are.
	 * @return bool Whether they can; not where the file holds a movie, whose tables may
	 *   address the zeros, or its item location table does not say where everything lies,
	 *   or what the bytes open with is no such run, or they are more than a box of a
	 *   32-bit length holds.
	 */
	private function canEncloseRemainder(): bool
	{
		$run = $this->findUnnamedRemainder()[0] ?? [1, 1];
		return $this->getIsStill() && $this->getIsRemainderNamed() !== null && $run[0] === 0
			&& strspn($this->_remainder, "\0", 0, $run[1]) >= self::MinimumBox && strlen($this->_remainder) <= 0xFFFFFFFF;
	}

	/**
	 * Tells whether an offset in the file may address the bytes after its last box.  A
	 * movie's tables are read only to take a track out, and those of its fragments
	 * never ({@see walkChunks()}), so of a file with a movie nothing can be
	 * shown and the answer is that one may.  In a still the item location table is every
	 * offset there is.
	 * @return bool Whether one may.
	 */
	protected function isRemainderAddressed(): bool
	{
		return !$this->getIsStill() || $this->getIsRemainderNamed() !== false;
	}

	/**
	 * Tells whether the file holds no movie: no fragment of one, and no movie box that
	 * says where anything lies -- one with a track, whose tables of chunks and of
	 * auxiliary information state offsets into the file, or with an item location table
	 * of its own.  A movie box with neither, such as one holding no more than its header,
	 * addresses nothing.  The item location table of the file is then every offset into
	 * the file there is.
	 * @return bool Whether the file is a still.
	 */
	protected function getIsStill(): bool
	{
		$movie = $this->getBox(self::MovieBox);
		if ($this->getBox('moof') !== null) {
			return false;
		}
		$pending = $movie === null ? [] : [$movie];
		while ($pending !== []) {
			$box = array_pop($pending);
			foreach ($box->getIsContainer() ? $box->getChildren() : [] as $child) {
				if (in_array($child->getType(), ['trak', self::ItemLocationBox], true)) {
					return false;
				}
				$pending[] = $child;
			}
		}
		return true;
	}

	/**
	 * Tells whether an item is stored in the bytes after the last box, by what the item
	 * location table says.
	 * @return ?bool Whether one is; null for a table that does not say where everything
	 *   lies ({@see walkExtents()}), which shows nothing either way.
	 */
	protected function getIsRemainderNamed(): ?bool
	{
		$iloc = $this->getBox(self::MetaBox)?->getChild(self::ItemLocationBox);
		$from = array_sum(array_map([self::class, 'lengthOf'], $this->_boxes));
		$isNamed = false;
		foreach ($iloc === null ? [] : $this->walkExtents($iloc->getPayload(), false) as $extent) {
			if ($extent === null) {
				return null;
			}
			$isNamed = $isNamed || ($extent[1] === TBMFFItem::FileConstruction && $extent[3] > $from);
		}
		return $isNamed;
	}

	/**
	 * Returns the length a box is written in.  It is the sum of its parts, so nothing is
	 * composed to learn it.
	 * @param ?TBMFFBox $box The box, or null for one the file does not have.
	 * @return int The length in bytes, header included; none for no box.
	 */
	protected static function lengthOf(?TBMFFBox $box): int
	{
		return $box?->getLength() ?? 0;
	}

	/**
	 * Returns the first top-level box of a type.
	 * @param string $type The four-character box type.
	 * @return ?TBMFFBox The box, or null when absent.
	 */
	public function getBox(string $type): ?TBMFFBox
	{
		foreach ($this->_boxes as $box) {
			if ($box->getType() === $type) {
				return $box;
			}
		}
		return null;
	}

	//
	// ─── Items ───────────────────────────────────────────────────────────────
	//

	/**
	 * Returns the items of the `meta` box, each joining its `infe` description to its `iloc`
	 * location.  A file with no `meta` box has none.
	 * @return array<int, TBMFFItem> The items, keyed from zero in `iinf` order.
	 */
	public function getItems(): array
	{
		if ($this->_items === null) {
			$this->_items = $this->readItems();
			if ($this->_toEnd !== []) {
				$this->findOpenLengths();
			}
		}
		return $this->_items;
	}

	/**
	 * Returns the first item of a type.
	 * @param string $type The four-character item type (e.g. {@see TBMFFItem::ExifType}).
	 * @return ?TBMFFItem The item, or null when absent.
	 */
	public function getItem(string $type): ?TBMFFItem
	{
		foreach ($this->getItems() as $item) {
			if ($item->getType() === $type) {
				return $item;
			}
		}
		return null;
	}

	/**
	 * Returns the bytes an item locates, reading them from the file as it would be written.
	 * Of a file opened lazily they are read from its source, those bytes and no others.
	 * An item is the item of its id: one held from before the file was changed -- a scrub,
	 * a profile set -- is found where it now lies, and not where it lay then.
	 * @param TBMFFItem $item The item.
	 * @throws TIOException When the bytes were left in the source of a lazy read and are
	 *   more than the {@see getMaxFileSize() file ceiling} lets be read whole, or that
	 *   source can no longer be read.
	 * @return ?string The bytes, or null when the location cannot be resolved, or the file
	 *   holds no such item any more.
	 */
	public function getItemData(TBMFFItem $item): ?string
	{
		$current = $this->findCurrentItem($item);
		$layout = null;
		return $current === null ? null : $this->readItemData($current, $layout);
	}

	/**
	 * Finds the item of the file that one stands for: the item of the same id and type.
	 * The items are read again whenever the file changes, and one read before that states
	 * where its bytes lay then: written through it, a picture stored there since was
	 * written over, and the item itself left as it was.
	 * @param TBMFFItem $item The item.
	 * @return ?TBMFFItem The item as the file holds it now; null for one it does not hold.
	 */
	private function findCurrentItem(TBMFFItem $item): ?TBMFFItem
	{
		$this->getItems();
		$current = $this->_byId[self::idKey($item->getId())] ?? null;
		return $current?->getType() === $item->getType() ? $current : null;
	}

	/**
	 * Lays the file out as it would be written: the pieces it is written from, and where
	 * each begins.  Nothing is joined and nothing left in a source is read, so a run of
	 * the file is read from the pieces that hold it at the cost of that run alone.
	 * @return array{0: array<int, string|TSourceRange>, 1: int[], 2: int} The pieces, where
	 *   each begins, and the length of the file.
	 */
	private function layOut(): array
	{
		$pieces = [];
		foreach ($this->_boxes as $box) {
			array_push($pieces, ...$box->toPieces());
		}
		$pieces[] = $this->_remainder;
		$starts = [];
		$at = 0;
		foreach ($pieces as $piece) {
			$starts[] = $at;
			$at += is_string($piece) ? strlen($piece) : $piece->getLength();
		}
		return [$pieces, $starts, $at];
	}

	/**
	 * Reads a run of the file as it would be written.
	 * @param array{0: array<int, string|TSourceRange>, 1: int[], 2: int} $layout The file, laid out ({@see layOut()}).
	 * @param int $from Where the run begins.
	 * @param int $length Its length; what there is of it is given where the file ends first.
	 * @throws TIOException When the run lies in the source of a lazy read and is longer
	 *   than may be read whole, or the source can no longer be read.
	 * @return string The bytes.
	 */
	private function readRange(array $layout, int $from, int $length): string
	{
		[$pieces, $starts, $end] = $layout;
		$to = min($end, $from + $length);
		// The last piece that begins at or before the run, by halving.
		$low = 0;
		$high = count($pieces) - 1;
		while ($low < $high) {
			$middle = ($low + $high + 1) >> 1;
			if ($starts[$middle] <= $from) {
				$low = $middle;
			} else {
				$high = $middle - 1;
			}
		}
		$parts = [];
		for ($index = $low; $from < $to; $index++) {
			$piece = $pieces[$index];
			$count = min($to, $starts[$index] + (is_string($piece) ? strlen($piece) : $piece->getLength())) - $from;
			if ($count > 0 && !is_string($piece)) {
				TImageFile::assertHeldSize($count);
				$piece = $piece->slice($from - $starts[$index], $count)->read();
				$parts[] = $piece;
			} elseif ($count > 0) {
				$parts[] = substr($piece, $from - $starts[$index], $count);
			}
			$from += max(0, $count);
		}
		return implode('', $parts);
	}

	/**
	 * Finds the first byte of a run of the file as it would be written that is not a zero,
	 * reading the run a block at a time.
	 * @param array{0: array<int, string|TSourceRange>, 1: int[], 2: int} $layout The file, laid out ({@see layOut()}).
	 * @param int $from Where the run begins.
	 * @param int $length Its length.
	 * @throws TIOException When the source of a lazy read can no longer be read.
	 * @return ?int Where that byte is; null where the run holds only zeros.
	 */
	private function findData(array $layout, int $from, int $length): ?int
	{
		$to = min($layout[2], $from + $length);
		// No more at a time than may be read whole, which a caller may set below a block.
		$step = max(1, min(TBMFFBox::BlockLength, TImageFile::getMaxFileSize() ?? TBMFFBox::BlockLength));
		for (; $from < $to; $from += $step) {
			$block = $this->readRange($layout, $from, min($step, $to - $from));
			$zeros = strspn($block, "\0");
			if ($zeros < strlen($block)) {
				return $from + $zeros;
			}
		}
		return null;
	}

	/**
	 * Reads the bytes an item locates from the file as it would be written, which is laid
	 * out when the first item located by a file offset asks and kept for however many
	 * follow: laid out for each, a file of a thousand items was gone through a thousand
	 * times over.
	 * @param TBMFFItem $item The item.
	 * @param ?array{0: array<int, string|TSourceRange>, 1: int[], 2: int} &$layout The file as
	 *   {@see layOut()} gives it, null until it is needed.  Whoever holds
	 *   it lets it go when the file is changed.
	 * @return ?string The bytes, or null when the location cannot be resolved.  An item
	 *   stored in more than one extent is the bytes of each in turn, and reads as none
	 *   where what they reach of the file or the item data box comes to more than it
	 *   holds: extents may name the same bytes, and a few hundred of them would otherwise
	 *   be gigabytes.
	 */
	private function readItemData(TBMFFItem $item, ?array &$layout): ?string
	{
		if ($item->getDataLength() === 0) {
			return null;
		}
		if ($item->getConstructionMethod() === TBMFFItem::IdatConstruction) {
			$idat = $this->getMetaBox()?->getChild(self::ItemDataBox)?->getPayload();
			$read = static fn (int $offset, int $length): string => substr((string) $idat, $offset, $length);
			$held = strlen((string) $idat);
		} elseif ($item->getConstructionMethod() === TBMFFItem::FileConstruction) {
			$layout ??= $this->layOut();
			$file = $layout;
			$read = fn (int $offset, int $length): string => $this->readRange($file, $offset, $length);
			$held = $layout[2];
		} else {
			return null;   // offsets relative to another item are not resolved
		}
		$reaches = array_sum(array_map(static fn (array $extent): int => max(0, min($extent[1], $held - $extent[0])), $item->getExtents()));
		if ($reaches > $held) {
			return null;
		}
		$data = implode('', array_map(static fn (array $extent): string => $read(...$extent), $item->getExtents()));
		return $data === '' ? null : $data;
	}

	/**
	 * Finds which of some items hold anything but zeros in the bytes they locate.  Bytes in
	 * the file are looked through a block at a time, so an item of any length is answered
	 * for in bounded memory, and one left in the source of a lazy read is never held.  The
	 * extents of all the items are gone through once, in the order they lie in the file,
	 * and what was found is carried from one to the next: how far the bytes are known to
	 * be zeros, and whether a byte that is not lies there.  No byte is looked at twice, and
	 * nothing is kept for each run: looked through for each item, the zeros thousands of
	 * items named were read thousands of times over, and kept as lists of runs put in
	 * order as they were found, they cost the square of the items.
	 * @param TBMFFItem[] $items The items.
	 * @param ?array{0: array<int, string|TSourceRange>, 1: int[], 2: int} &$layout The file as
	 *   {@see layOut()} gives it, null until it is needed.
	 * @throws TIOException When the source of a lazy read can no longer be read.
	 * @return TBMFFItem[] The items that hold data, in the order given; not one whose
	 *   location cannot be resolved.
	 */
	protected function findItemsHoldingData(array $items, ?array &$layout): array
	{
		$holds = [];
		$ranges = [];
		foreach (array_values($items) as $index => $item) {
			$holds[$index] = false;
			if ($item->getConstructionMethod() !== TBMFFItem::FileConstruction) {
				$holds[$index] = trim((string) $this->readItemData($item, $layout), "\0") !== '';
				continue;
			}
			foreach ($item->getExtents() as [$offset, $length]) {
				if ($length > 0) {
					$ranges[] = [$offset, $offset + $length, $index];
				}
			}
		}
		if ($ranges !== []) {
			$layout ??= $this->layOut();
			usort($ranges, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
			// The bytes before the frontier, as far back as the last range that began past
			// it, are zeros; where $isData, the byte at the frontier is not.
			$frontier = -1;
			$isData = false;
			foreach ($ranges as [$from, $to, $index]) {
				if ($holds[$index]) {
					continue;
				}
				if ($from > $frontier) {
					$frontier = $from;
					$isData = false;
				}
				if (!$isData && $frontier < $to) {
					$found = $this->findData($layout, $frontier, $to - $frontier);
					$isData = $found !== null;
					$frontier = $found ?? $to;
				}
				$holds[$index] = $isData && $frontier < $to;
			}
		}
		return array_values(array_filter(array_values($items), static fn (int $index): bool => $holds[$index], ARRAY_FILTER_USE_KEY));
	}

	/**
	 * Returns the key an item or a track is kept under in a table of them.  PHP finds an
	 * integer key by its low bits, so ids the file chose to share those -- every one a
	 * multiple of 65,536 -- made each table of them a list, and the reading of thirty
	 * thousand items took half a minute.  The id is combined with a number chosen for the
	 * process, which no file can know, and mixed so that every bit of it reaches the low
	 * ones: each step (a shift folded in, a product with an odd number, both within 32
	 * bits) can be undone, so two ids never share a key, and which do share their low bits
	 * is chance.  A string key would not do: what PHP hashes a string to is the same in
	 * every process, and ids that collide can be found ahead of time.
	 * @param int $id The id, of 32 bits.
	 * @return int The key, of 32 bits.
	 */
	protected static function idKey(int $id): int
	{
		self::$_idSeed = self::$_idSeed !== 0 ? self::$_idSeed : random_int(1, 0xFFFFFFFF);
		$key = ($id ^ self::$_idSeed) & 0xFFFFFFFF;
		$key = ((($key >> 16) ^ $key) * 0x45D9F3B) & 0xFFFFFFFF;   // under 2^59 before the mask
		$key = ((($key >> 16) ^ $key) * 0x45D9F3B) & 0xFFFFFFFF;
		return ($key >> 16) ^ $key;
	}

	/**
	 * Tells whether an item's old bytes are overwritten where another item's extent takes
	 * in the same bytes.
	 * @return bool Whether they are; false unless {@see setOverwriteShared()} asked for it.
	 */
	public function getOverwriteShared(): bool
	{
		return $this->_overwriteShared;
	}

	/**
	 * Says whether an item's old bytes are overwritten where another item's extent takes in
	 * the same bytes.  They are not unless this is asked for: bytes two items share are not
	 * one item's to change, so {@see setItemData()} leaves them as they are and puts the new
	 * bytes elsewhere -- and what the item held stays in the file, no longer referred to.
	 * Asked for, the new bytes are written over the old where they fit, the old are zeroed
	 * where they do not, and a write that can do neither is refused.  A scrub
	 * ({@see clearPrivateData()}) works this way whatever is said here, since leaving what
	 * it was asked to remove is the one thing it may not do -- but for bytes shared with an
	 * item it reads as a carrier of its own, which are that carrier's: overwritten, an XMP
	 * packet a scrub of Exif fields was not asked to change no longer read.
	 * @param bool $value Whether to overwrite bytes that are shared.
	 */
	public function setOverwriteShared(bool $value): void
	{
		$this->_overwriteShared = $value;
	}

	/**
	 * Makes free space of the boxes that were where an item was stored as a scrub began and
	 * are of unknown purpose, or free space that holds data, now that no item is: left, each
	 * was found by the next scrub.
	 * @param TBMFFBox[] $boxes The boxes an item was stored in ({@see findStorageBoxes()}).
	 * @return int How many boxes were removed.
	 */
	private function removeEmptiedStorage(array $boxes): int
	{
		$kinds = $boxes === [] ? ['unknown' => [], 'uuid' => [], 'free' => []] : $this->classifyBoxes();
		$strange = array_fill_keys(array_map('spl_object_id', [...$kinds['unknown'], ...$kinds['uuid'], ...$kinds['free']]), true);
		$gone = array_filter($boxes, static fn (TBMFFBox $box): bool => isset($strange[spl_object_id($box)]));
		array_map([$this, 'blankBox'], $gone);
		return count($gone);
	}

	/**
	 * Removes identifying information from the whole file by category
	 * ({@see TImageFile::clearPrivateData()}).  For as long as the scrub runs, an item that
	 * is cleaned leaves none of its own bytes behind, nor any it shares with a picture;
	 * where an item the scrub reads as a carrier of its own takes in some of them, those
	 * are that carrier's and are kept, and the cleaned bytes are written elsewhere
	 * ({@see setItemData()}).  A scrub that is refused puts the file back as it was, whatever
	 * it had removed by then: which of its writes the file cannot take is known only when it
	 * comes to it.
	 * @param int $types The {@see TPrivacyCategory} flags to remove. Default {@see TPrivacyCategory::All}.
	 * @throws TIOException When an item that was cleaned, or one that is removed, holds
	 *   bytes that cannot be taken out of the file, or be told from those of an item that stays;
	 *   or a picture that shares its bytes with another is stored after the last box, where the
	 *   file can take no box for what is written of it.  The file is then as it was.
	 * @return int The number of fields, records, resources, and directories removed across every carrier.
	 */
	public function clearPrivateData(int $types = TPrivacyCategory::All): int
	{
		if ($types & TPrivacyCategory::UnreadCarrier) {
			$this->refuseItemsPastCeiling();
		}
		$this->_scrubbing = true;
		$this->_scrubTypes = $types;
		$this->_revealed = 0;
		$boxes = $this->_boxes;
		$storage = $types & TPrivacyCategory::UnknownBlock ? $this->findStorageBoxes() : [];
		$before = $this->keepBoxes();
		$shared = $this->_keptShared;
		try {
			$removed = parent::clearPrivateData($types) + $this->_revealed;
			return $removed + $this->removeEmptiedStorage(array_filter($boxes, static fn (TBMFFBox $box): bool => isset($storage[spl_object_id($box)])));
		} catch (\Throwable $e) {
			$this->restoreBoxes($before);
			$this->_keptShared = $shared;
			throw $e;
		} finally {
			$this->_scrubbing = false;
			$this->_scrubTypes = 0;
		}
	}

	/**
	 * Replaces the bytes an item locates, leaving every other byte of the file exactly where
	 * it was and none of the old bytes behind.
	 *
	 * New bytes no longer than the old are written over them, the remainder zeroed and only
	 * the extent length patched.  Longer ones are appended in a fresh `mdat`, the item's
	 * `iloc` extent is patched to point at them, and the old bytes are zeroed.  Either way
	 * what the item used to hold is gone from the file, which is what a caller removing a
	 * name or a place from it expects.  That holds for bytes that sit in a media data box and
	 * that no other extent shares; any others are not this item's alone to overwrite, so they
	 * are left as they are and the new bytes are appended -- unless
	 * {@see setOverwriteShared()} asked otherwise: shared bytes are then overwritten like
	 * any others, and old bytes that no media data box holds, which cannot be zeroed
	 * without breaking the box they lie in, refuse the write.  A scrub overwrites them as
	 * well, but where they are shared with an item it reads as a carrier of its own -- an
	 * Exif block, an XMP packet, content credentials -- which it cleans as what it is: it
	 * then appends the new bytes and zeroes those of the old that no other item is stored
	 * in, wherever they lie after the last box or in a media data box, and refuses the
	 * write where it cannot.  It does the same for a picture it cleaned that shares bytes
	 * with another ({@see mayOverwrite()}); one stored in the item data box is then stored
	 * in the file.
	 *
	 * An Exif item that runs into a picture, and is the same block without what it has of
	 * the picture, ends where the picture begins once a scrub cleans it
	 * ({@see endAheadOfPicture()}), and the picture stays as it is.
	 *
	 * An item stored in more than one extent keeps its extents and their lengths, since
	 * an extent stated as holding nothing is read by some as holding all of what it lies
	 * in: new bytes no longer than the old are written over them in order, followed by
	 * zeros, and longer ones are appended, the extents laid end to end over them with the
	 * lengths they had, the last taking the rest.  A picture in one extent that is given no
	 * bytes is written as one zero, since a length of none says it goes on to the end of the
	 * file; an item of any other kind is written as holding none.
	 * @param TBMFFItem $item The item to repoint: the item of its id, as in
	 *   {@see getItemData()}.
	 * @param string $data The new bytes.
	 * @throws TIOException When the file holds no such item, the item cannot be
	 *   repointed in place or is stored elsewhere by its data reference -- in another file, or
	 *   counted from the identifier of a media data box -- the new offset or length would not
	 *   fit the field widths `iloc` already uses, or the old bytes were to be overwritten and
	 *   cannot be.
	 */
	public function setItemData(TBMFFItem $item, string $data): void
	{
		if ($this->_scrubbing) {
			$this->endAheadOfPicture($item);
		}
		$held = $item;
		$item = $this->findCurrentItem($item);
		if ($item === null) {
			throw new TIOException('bmff_item_absent', $held->getType());
		}
		if (!$this->_scrubbing && $this->isStoredElsewhere($item)) {
			throw new TIOException('bmff_item_elsewhere', $item->getType());
		}
		$meta = $this->getMetaBox();
		$iloc = $meta?->getChild(self::ItemLocationBox);
		$idat = $meta?->getChild(self::ItemDataBox);
		$extents = $item->getExtents();
		if ($data === '' && count($extents) === 1 && $this->isStoredPicture($item, $this->findPictureItems())) {
			$data = "\0";
		}
		$with = [];
		$shared = $iloc !== null && $this->isExtentShared($item, $iloc->getPayload(), $with);
		// A scrub overwrites what a carrier shares with a picture, and keeps what a carrier
		// of its own is stored in: that is the carrier's to keep or to clean.
		$overwrite = $this->_overwriteShared || ($this->_scrubbing && $this->mayOverwrite($item, $with));
		$isInside = $item->getConstructionMethod() === TBMFFItem::IdatConstruction && $idat !== null;
		if ($isInside && (!$shared || $overwrite || !$this->_scrubbing)) {
			// The slot in the item data box is what the box holds from each extent's offset,
			// however long the extent says it is: the length is a number in the file, and
			// padding new bytes out to it built two gigabytes for an item that claimed them.
			$payload = $idat->getPayload();
			$slots = array_map(static fn (array $extent): array => [$extent[0], min($extent[1], max(0, strlen($payload) - $extent[0]))], $extents);
			if (strlen($data) <= array_sum(array_column($slots, 1))) {
				// Written over where they lie, the rest of each slot zeroed: the box keeps
				// its length, so nothing in `meta` moves.
				foreach (self::spreadData($slots, $data) as $e => $piece) {
					$payload = substr_replace($payload, $piece, $slots[$e][0], strlen($piece));
				}
				$idat->setPayload($payload);
				return;
			}
		}
		// What a scrub cannot write over in the item data box, since a picture that stays is
		// stored in the same bytes, is stored in the file from then on.
		$isMoved = $isInside && $shared && !$overwrite && $this->_scrubbing;
		if ($meta === null || $iloc === null || !$item->getIsWritable($isMoved)) {
			throw new TIOException('bmff_item_not_writable', $item->getType());
		}
		$end = 0;
		$media = $this->findMediaData($end, $this->findStorageBoxes());
		// What each extent reaches of the file.  A length is a number in the file: padding
		// new bytes out to what the extents state asked a file of a few hundred bytes for
		// gigabytes.  One that runs past the end holds what the file has of it, and a
		// byte at least, since an extent stated as holding nothing is read by some as
		// holding all of what it lies in.
		$held = $end + strlen($this->_remainder);
		$extents = array_map(static fn (array $extent): array => [$extent[0], $extent[1] === 0 ? 0 : max(1, min($extent[1], $held - $extent[0]))], $extents);
		$was = array_sum(array_column($extents, 1));
		// What can be written over where it lies: an extent that begins past what the file
		// holds has nothing of it here, and is no slot.
		$slots = array_map(static fn (array $extent): array => [$extent[0], $extent[0] >= $held ? 0 : $extent[1]], $extents);
		$room = array_sum(array_column($slots, 1));
		// Extents that name the same bytes cannot each be written over with a part of the
		// new bytes, since the later part is then what all of them hold.
		$ranges = self::mergeRanges(array_map(static fn (array $slot): array => [$slot[0], $slot[0] + $slot[1]], $slots));
		$overlaps = array_sum(array_map(static fn (array $range): int => $range[1] - $range[0], $ranges)) < $room;
		// What lies after the last box is no box's, and is written where it lies all the same.
		$homes = [];
		foreach ($extents as $e => [$offset, $length]) {
			$homes[$e] = $offset >= $end && $slots[$e][1] > 0 ? [null, $offset - $end] : $this->findRangeHome($media, $offset, $offset + $length);
		}
		$isPlaced = !in_array(null, array_intersect_key($homes, array_filter(array_column($slots, 1))), true);
		if ((!$shared || $overwrite) && !$overlaps && $isPlaced && strlen($data) <= $room) {
			// Written where the old bytes were: the slots keep their size, so nothing moves.
			// Each box is written once, with the runs of every extent it holds: written an
			// extent at a time, the runs already held over a payload left in its source were
			// gone through again for each.
			// Bytes written over media data left in the source are held beside it, and are
			// paid for before anything is written.
			$boxes = [];
			$runs = [];
			foreach (self::spreadData($slots, $data) as $e => $piece) {
				if ($slots[$e][1] === 0) {
					continue;
				}
				$id = $homes[$e][0] === null ? 0 : spl_object_id($homes[$e][0]);
				$boxes[$id] = $homes[$e][0];
				$runs[$id][] = [$homes[$e][1], $piece];
			}
			// What is held beside the source is what the runs come to once written, each
			// byte once: counted as written, a write made again over its own bytes was paid
			// for each time, and the fifty-ninth of two hundred was refused.
			$beside = 0;
			foreach ($runs as $id => $list) {
				$beside += (int) $boxes[$id]?->getPatchedLength($list) - (int) $boxes[$id]?->getPatchedLength();
			}
			TImageFile::assertHeldSize($this->getHeldSize() + $beside);
			$this->_heldBeside += $beside;
			foreach ($runs as $id => $list) {
				$boxes[$id] === null ? $this->patchRemainder($list) : $boxes[$id]->patchPayload($list);
			}
			if (count($extents) === 1) {
				$iloc->setPayload($item->writeLocation($iloc->getPayload(), $item->getOffset(), strlen($data)));
			}
			return;
		}
		// The payload lands in a new mdat appended after the last box; its offset is where
		// that box's payload will begin once the current boxes are composed.  Bytes after
		// the last box that are no box stay last, so they are not counted, unless they are
		// made a box of their own.  What is appended is held as the file is, and is paid
		// for beside it before anything is made.
		$stored = count($extents) === 1 ? strlen($data) : max(strlen($data), $was);
		TImageFile::assertHeldSize($this->getHeldSize() + $stored);
		$layout = $this->layOut();
		if ($shared && !$overwrite) {
			$spans = $this->_scrubbing ? $this->findOwnBytes($item) : [];
		} else {
			$spans = [];
			foreach ($homes as $e => $home) {
				if ($home !== null) {
					$spans[$home[0] === null ? 0 : spl_object_id($home[0])][] = [$home[0], $home[1], $extents[$e][1]];
				} elseif (($this->_overwriteShared || $this->_scrubbing) && $this->findData($layout, ...$extents[$e]) !== null) {
					throw new TIOException('bmff_item_bytes_stay', $item->getType());
				}
			}
		}
		$start = $layout[2] - $this->getRemainderAfterAppend() + 8;
		$located = [];
		$offset = $start;
		foreach (array_slice($extents, 0, -1) as [, $length]) {
			$located[] = [$offset, $length];
			$offset += $length;
		}
		$located[] = [$offset, $stored - ($offset - $start)];   // the last takes the rest
		if (!$item->fitsExtents($located)) {
			throw new TIOException('bmff_item_location_overflow', $item->getType());
		}
		// Added before anything else is changed: a file that cannot take a box after its
		// last one is left as it was.
		$after = strlen($this->_remainder);
		$this->appendBox(new (static::BoxClass)(self::MediaDataBox, count($extents) === 1 ? $data : str_pad($data, $stored, "\0")));
		if (isset($spans[0]) && strlen($this->_remainder) < $after) {
			// What followed the last box is now the payload of the box before the new one,
			// but for the zeros its header was written over.
			$free = $this->_boxes[count($this->_boxes) - 2];
			foreach ($spans[0] as $i => [, $at, $length]) {
				$spans[0][$i] = [$free, max(0, $at - self::MinimumBox), $length];
			}
		}
		$this->zeroSpans($spans);
		$table = $iloc->getPayload();
		if ($isMoved) {
			$item->moveIntoFile($table);
		}
		$item->writeExtentsInto($table, $located);
		$iloc->setPayload($table);
	}

	/**
	 * Lays bytes over slots in turn, each taking as many as it holds, and zeros where the
	 * bytes run out.
	 * @param array<int, array{0: int, 1: int}> $slots For each slot: where it begins and
	 *   its length.
	 * @param string $data The bytes, no longer than the slots together.
	 * @return array<int, string> For each slot, what it is to hold, as long as it is.
	 */
	private static function spreadData(array $slots, string $data): array
	{
		$pieces = [];
		$at = 0;
		foreach ($slots as $e => [, $length]) {
			$pieces[$e] = str_pad(substr($data, $at, $length), $length, "\0");
			$at += $length;
		}
		return $pieces;
	}

	/**
	 * Finds the bytes of an item that no other item is stored in, for a write that puts
	 * its new bytes elsewhere ({@see findOwnSpans()}).
	 * @param TBMFFItem $item The item.
	 * @throws TIOException When the table does not say where every item lies, or the
	 *   item's own bytes lie neither in a media data box nor after the last box.
	 * @return array<int, array<int, array{0: ?TBMFFBox, 1: int, 2: int}>> The spans, by box
	 *   ({@see zeroSpans()}).
	 */
	private function findOwnBytes(TBMFFItem $item): array
	{
		$meta = $this->getMetaBox();
		$ids = [self::idKey($item->getId()) => true];
		$spans = $this->findOwnSpans((string) $meta?->getChild(self::ItemLocationBox)?->getPayload(), $ids, $meta?->getChild(self::ItemDataBox));
		if ($spans === null) {
			throw new TIOException('bmff_item_bytes_unlocated', $item->getType());
		}
		return $spans;
	}

	/**
	 * Adds an item: an `infe` entry describing it, an `iloc` extent locating it, and — when
	 * the file names a primary item — an `iref`/`cdsc` reference saying the new item describes
	 * that picture, which is how a reader knows an `Exif` or XMP item belongs to the image.
	 *
	 * All three live in `meta`, so this resizes it and moves the media; that is corrected the
	 * same way {@see setICCProfile()} corrects it, and is allowed only for a still.  The bytes
	 * themselves are appended in a fresh `mdat` afterwards, through {@see setItemData()}.
	 * @param string $type The four-character item type (e.g. {@see TBMFFItem::ExifType}).
	 * @param string $data The item's bytes.
	 * @param string $name The item name.
	 * @param string $contentType The content type, for a {@see TBMFFItem::MimeType} item.
	 * @throws TInvalidDataValueException When the type is not four characters, the name or the
	 *   content type holds the zero byte that ends it in the file, or a content type is given
	 *   to an item of another type, which has no place for one.
	 * @throws TIOException When the file has no `meta` box, is not a still, or has no item id
	 *   left that an entry can describe.
	 * @return TBMFFItem The item that was added.
	 */
	public function addItem(string $type, string $data, string $name = '', string $contentType = ''): TBMFFItem
	{
		// The entry holds its fields one after the other: a type of another length and a zero
		// inside a name each moved what follows into the field after it.
		if (strlen($type) !== 4) {
			throw new TInvalidDataValueException('bmff_item_type_invalid', addcslashes($type, "\0..\37\177..\377"));
		}
		if (str_contains($name . $contentType, "\0")) {
			throw new TInvalidDataValueException('bmff_item_text_invalid');
		}
		if ($contentType !== '' && $type !== TBMFFItem::MimeType) {
			throw new TInvalidDataValueException('bmff_item_content_type_unsupported', $type, TBMFFItem::MimeType);
		}
		$id = $this->nextItemId();
		$primary = $this->getPrimaryItemId();
		$this->resizeMeta(function () use ($type, $name, $contentType, $id, $primary): void {
			$meta = $this->getMetaBox();
			if ($meta === null) {
				throw new TIOException('bmff_no_meta_box');
			}
			$this->appendItemInfo($meta, $id, $type, $name, $contentType);
			$this->appendItemLocation($meta, $id);
			if ($primary !== null && $primary !== $id) {
				$this->appendItemReference($meta, $id, $primary);
			}
		}, function () use ($id, $data): void {
			$item = $this->getItemById($id);
			if ($item === null) {
				// An entry describes its item in sixteen bits, so a file already holding 65535
				// items has no id left to give.
				throw new TIOException('bmff_item_id_too_wide', $id);
			}
			// Inside the same edit: an item whose bytes cannot be placed is no item added,
			// and its entry, its row and its reference are taken back with it.
			$this->setItemData($item, $data);
		});
		/** @var TBMFFItem $item */
		$item = $this->getItemById($id);
		return $item;
	}

	/**
	 * Returns the item of an id.
	 * @param int $id The item id.
	 * @return ?TBMFFItem The item, or null when absent.
	 */
	public function getItemById(int $id): ?TBMFFItem
	{
		$this->getItems();
		return $this->_byId[self::idKey($id)] ?? null;
	}

	//
	// ─── The metadata carriers ───────────────────────────────────────────────
	//

	/**
	 * Returns the item the XMP packet is read from: the first one typed as a packet, in a
	 * file with no Adobe `uuid` box, which is read in its place.
	 * @return ?TBMFFItem The item, or null when the packet is in the box or the file has none.
	 */
	protected function findPacketItem(): ?TBMFFItem
	{
		foreach ($this->_boxes as $box) {
			if ($box->getUserType() === self::XmpUuid) {
				return null;
			}
		}
		foreach ($this->getItems() as $item) {
			if ($item->getIsXmp()) {
				return $item;
			}
		}
		return null;
	}

	/**
	 * Finds an XMP packet that does not read as one ({@see TImageFile::findUnreadPacket()}).
	 * One that is an item is emptied as the other items that do not read are: what is its
	 * own is zeroed, and bytes an item that stays is stored in too are left to that item.
	 * One in the `uuid` box gives up that box, which becomes free space where it lies.
	 * Either is the box or the item the packet was read from, and not whichever is the
	 * first of its kind by the time the removal is made: of two `uuid` boxes that are no
	 * packet, removing the first by its kind made the second the first, and it stayed.
	 * @return array<string, array{0: int, 1: string, 2: \Closure}> The packet, in the form
	 *   {@see findUnreadData()} gives; empty when there is none or it reads.
	 */
	protected function findUnreadPacket(): array
	{
		$found = parent::findUnreadPacket();
		$item = $this->findPacketItem();
		$box = $this->findPacketBox();
		foreach (array_keys($found) as $name) {
			$found[$name][2] = $box === null ? fn () => $this->blankItems([$item]) : function () use ($box): void {
				$this->blankBox($box);
				$this->mergeAdjacentFreeSpace();
			};
		}
		return $found;
	}

	/**
	 * Returns the Adobe `uuid` box the XMP packet is read from: the first of the file.
	 * @return ?TBMFFBox The box, or null when the file has none.
	 */
	protected function findPacketBox(): ?TBMFFBox
	{
		foreach ($this->_boxes as $box) {
			if ($box->getUserType() === self::XmpUuid) {
				return $box;
			}
		}
		return null;
	}

	/**
	 * Finds an ICC profile that does not read as one ({@see TImageFile::findUnreadProfile()}),
	 * among every profile the file holds and not the first alone: each picture of a file
	 * may have a profile of its own, and one after the first that was no profile was looked
	 * at by nothing -- until a scrub had removed the first, when the next scrub found it.
	 * Each is removed as the property it is, which keeps its place among the others.
	 *
	 * A profile that reads is held to what a profile is
	 * ({@see TImageFile::findUnknownProfileData()}), the first and every other alike: the
	 * tags of no registered purpose or form and the bytes no tag holds go, and the profile
	 * stays where it lay, written in place where the properties can pay for the change
	 * ({@see fitColourInPlace()}).
	 * @return array<string, array{0: int, 1: string, 2: \Closure}> The profiles, in the form
	 *   {@see findUnreadData()} gives; empty when there is none, or all of them read and
	 *   hold nothing but what a profile is.
	 */
	protected function findUnreadProfile(): array
	{
		$first = $this->findColourBox();
		$colours = $this->findColourBoxes();
		$unread = array_filter($colours, static fn (TBMFFBox $colr): bool => static::IccClass::parse(substr($colr->getPayload(), 4)) === null);
		$others = array_filter($unread, static fn (TBMFFBox $colr): bool => $colr !== $first);
		$found = parent::findUnreadProfile();
		if (count($others) < count($unread)) {
			// The first is the one the accessor reads, and what the base class found.
			$remove = fn () => $this->removeColourInPlace($first);
			$found = array_map(static fn (array $entry): array => [$entry[0], $entry[1], $remove], $found);
		}
		if ($others !== []) {
			$found['ICC profiles of other pictures not read'] = [
				TPrivacyCategory::UnreadCarrier,
				self::describeUnread(count($others), 'profile', array_sum(array_map([self::class, 'lengthOf'], $others)), 'properties that do not parse as one'),
				fn () => $this->removeColoursInPlace($others),
			];
		}
		// The profiles of other pictures that read, by the place each has among the
		// properties.
		$odd = [];
		$bytes = 0;
		$isColour = array_fill_keys(array_map('spl_object_id', $colours), true);
		foreach ($this->getPropertyContainer()?->getChildren() ?? [] as $place => $property) {
			$parsed = $property === $first || !isset($isColour[spl_object_id($property)]) ? null : static::IccClass::parse(substr($property->getPayload(), 4));
			$tags = $parsed?->getUnknownTags() ?? [];
			$loose = (int) $parsed?->getLooseLength() + (int) $parsed?->getReservedLength();
			if ($tags !== [] || $loose > 0) {
				$odd[$place] = $parsed;
				$bytes += $loose + array_sum(array_map(static fn (string $signature): int => strlen((string) $parsed->getTag($signature)), $tags));
			}
		}
		if ($odd !== []) {
			$found['ICC profile data of unknown purpose in the profiles of other pictures'] = [
				TPrivacyCategory::UnknownBlock,
				self::describeUnread(count($odd), 'profile', $bytes, 'tags of no registered purpose or form, and bytes no tag holds'),
				function () use ($odd): void {
					foreach ($odd as $profile) {
						$profile->removeUnknownData();
					}
					$this->writeColoursAt($odd);
				},
			];
		}
		return $found;
	}

	/**
	 * Removes the tags a scrub of the given categories takes out of a color profile
	 * ({@see TImageFile::clearProfilePrivateData()}) from every profile the file holds, the
	 * first and the profiles of the other pictures alike, each written back where it lay.
	 * @param int $types The {@see TPrivacyCategory} flags to remove.
	 * @return int The number of tags and fields removed.
	 */
	protected function clearProfilePrivateData(int $types): int
	{
		$removed = parent::clearProfilePrivateData($types);
		$first = $this->findColourBox();
		$isColour = array_fill_keys(array_map('spl_object_id', $this->findColourBoxes()), true);
		// By the place each has among the properties, as findUnreadProfile() finds them, and
		// written back together: written one at a time, each was an edit of the whole file.
		$cleaned = [];
		foreach ($this->getPropertyContainer()?->getChildren() ?? [] as $place => $property) {
			$parsed = $property === $first || !isset($isColour[spl_object_id($property)]) ? null : static::IccClass::parse(substr($property->getPayload(), 4));
			$count = (int) $parsed?->removePrivateData($types, $this->getClearProfileHeader());
			if ($count > 0) {
				$cleaned[$place] = $parsed;
				$removed += $count;
			}
		}
		$this->writeColoursAt($cleaned);
		return $removed;
	}

	/**
	 * Finds what the fields of the header of the color profiles the file holds say
	 * ({@see TImageFile::getProfileHeaderFields()}): the first picture's, as any
	 * container's, and those of the other pictures, each under the place of its `colr`
	 * property among the properties, from zero, as the scrub finds them.
	 * @param int $types The {@see TPrivacyCategory} flags to report.
	 * @return array<string, array<string, string>> By the place of each profile that holds
	 *   any, what each field says.
	 */
	protected function findProfileHeaderFields(int $types): array
	{
		$found = parent::findProfileHeaderFields($types);
		$first = $this->findColourBox();
		$isColour = array_fill_keys(array_map('spl_object_id', $this->findColourBoxes()), true);
		foreach ($this->getPropertyContainer()?->getChildren() ?? [] as $place => $property) {
			$parsed = $property === $first || !isset($isColour[spl_object_id($property)]) ? null : static::IccClass::parse(substr($property->getPayload(), 4));
			$fields = $parsed?->getPrivateHeaderFields($types) ?? [];
			if ($fields !== []) {
				$found["ICC profile of property $place"] = $fields;
			}
		}
		foreach ($this->findJpegItems()[0] as $item) {
			foreach ($this->openJpegItem($item)?->getProfileHeaderFields($types) ?? [] as $place => $fields) {
				$found[sprintf('image of item %d: %s', $item->getId(), $place)] = $fields;
			}
		}
		return $found;
	}

	/**
	 * Writes the profiles of `colr` properties back where they lay, once a scrub has taken
	 * tags or bytes out of them, all in one edit: written one at a time, each profile was
	 * an edit of the whole file, and a thousand of them held a scrub for seconds.  A
	 * profile left with no tag describes no color, and goes as the property it is.  The
	 * others are written in place where the properties can pay for the change
	 * ({@see fitColourInPlace()}), and otherwise in a `meta` box laid out again, which only
	 * a still allows; either way they are written together or not at all.
	 * @param array<int, TICCProfile> $profiles The profiles, as cleaned, by the place of
	 *   their property among the properties, from zero.
	 * @throws TIOException When the properties cannot pay for the change and the file is
	 *   no still, whose `meta` box could be made shorter.
	 */
	private function writeColoursAt(array $profiles): void
	{
		$ipco = $this->getPropertyContainer();
		$children = (array) $ipco?->getChildren();
		$gone = [];
		$bytes = [];
		foreach ($profiles as $place => $profile) {
			if ($profile->getTagSignatures() === []) {
				$gone[] = $children[$place];
			} else {
				$bytes[$place] = $profile->toBinary();
			}
		}
		$edit = function () use ($bytes): void {
			$children = $this->getPropertyContainer()->getChildren();
			foreach ($bytes as $place => $profile) {
				$children[$place]->setPayload(substr($children[$place]->getPayload(), 0, 4) . $profile);
			}
		};
		if ($bytes !== [] && !$this->fitInProperties($ipco, $edit)) {
			$this->resizeMeta($edit);
		}
		$this->removeColoursInPlace($gone);
	}

	/**
	 * Returns the XMP packet text, from the Adobe `uuid` box a movie carries or from the
	 * `mime` item a HEIF does.
	 * @return ?string The packet text, or null when absent.
	 */
	public function getXmpText(): ?string
	{
		foreach ($this->_boxes as $box) {
			if ($box->getUserType() === self::XmpUuid) {
				return $box->getUserPayload();
			}
		}
		$item = $this->findPacketItem();
		$packet = $item === null ? null : $this->getItemData($item);
		// An item of more extents than one keeps their lengths when its packet is removed, and
		// one of nothing but zeros holds none.
		return trim((string) $packet, "\0") === '' ? null : $packet;
	}

	/**
	 * Sets (or removes, when null) the XMP packet text, in whichever carrier suits the file:
	 * an existing XMP item is rewritten as an item, a still with a primary item gains one
	 * (the form HEIF defines), and anything else — a movie — uses the Adobe `uuid` box.
	 * @param ?string $xmp The packet text, or null to drop it.
	 * @throws TIOException When an XMP item cannot be repointed in place.
	 */
	public function setXmpText(?string $xmp): void
	{
		foreach ($this->_boxes as $box) {
			if ($box->getUserType() === self::XmpUuid) {
				$this->setUuidBox(self::XmpUuid, $xmp);   // the packet that is read is the one written
				return;
			}
		}
		$item = $this->findPacketItem();
		if ($item !== null) {
			$this->setItemData($item, (string) $xmp);
			return;
		}
		if ($xmp !== null && $this->getBox(self::MovieBox) === null && $this->getPrimaryItemId() !== null) {
			// A still keeps XMP the way HEIF defines it, as a MIME item beside the picture.
			$this->addItem(TBMFFItem::MimeType, $xmp, '', TBMFFItem::XmpContentType);
			return;
		}
		$this->setUuidBox(self::XmpUuid, $xmp);
	}

	/**
	 * Returns the EXIF metadata of the `Exif` item, stepping over the four-byte offset that
	 * precedes the TIFF header.
	 * @return ?TEXIF The EXIF, or null when absent or unparsable.
	 */
	public function getEXIF(): ?TEXIF
	{
		$item = $this->getItem(TBMFFItem::ExifType);
		$payload = $item === null || !$this->allowsOpeningItem($item) ? null : $this->getItemData($item);
		return $payload === null ? null : $this->parseExifItem($payload);
	}

	/**
	 * Parses the bytes of an `Exif` item, stepping over the four-byte offset that precedes
	 * the TIFF header.
	 * @param string $payload The bytes.
	 * @return ?TEXIF The EXIF, or null when they are none.
	 */
	private function parseExifItem(string $payload): ?TEXIF
	{
		if (strlen($payload) < 4) {
			return null;
		}
		$tiff = substr($payload, 4 + (int) unpack('N', substr($payload, 0, 4))[1]);
		unset($payload);
		if ($tiff === '') {
			return null;
		}
		try {
			$exif = static::ExifClass::fromTiffString($tiff);
		} catch (TIOException $e) {
			return null;
		}
		$exif->setSignature('');
		$exif->setIsTiffFile(false);   // a block inside the file, whatever its first directory holds
		return $exif;
	}

	/**
	 * Tells whether the {@see TImageFile::getMemoryBudget() memory budget} has room to open
	 * a metadata item, clean it and write it back, beside the bytes the file holds
	 * ({@see TImageFile::allowsCost()}).  The item is read out of the file, parsed, and
	 * written as new bytes over the old: an Exif item of 15 MB in a file of its length
	 * held five more copies of itself at once, and with the block a caller kept from
	 * {@see getEXIF()}, ran out of memory.  It is paid for as the file's own bytes are, at
	 * {@see TImageFile::BudgetBytesPerFileByte} a byte; one that does not fit reads as
	 * absent, and is reported as an unread carrier, which a scrub of those removes whole.
	 * @param TBMFFItem $item The item.
	 * @return bool Whether there is room.
	 */
	protected function allowsOpeningItem(TBMFFItem $item): bool
	{
		// A length is a number in the file, and the cost of one no budget could hold stops at the largest integer.
		$cost = min($item->getDataLength(), intdiv(PHP_INT_MAX, TImageFile::BudgetBytesPerFileByte)) * TImageFile::BudgetBytesPerFileByte;
		return TImageFile::allowsCost($cost, $this->getHeldSize());
	}

	/**
	 * Sets the EXIF metadata of the `Exif` item, behind the zero TIFF-header offset every
	 * writer uses.  A file with no `Exif` item gains one through {@see addItem()}.
	 * @param ?TEXIF $exif The EXIF, or null to empty the item.
	 * @throws TIOException When the file is not a still, so an item cannot be added.
	 */
	public function setEXIF(?TEXIF $exif): void
	{
		$item = $this->getItem(TBMFFItem::ExifType);
		if ($item === null && $exif === null) {
			return;
		}
		$exif = $exif?->toBlock();
		$exif?->setSignature('');
		$payload = $exif === null ? '' : pack('N', 0) . $exif->toBinary();
		if ($item === null) {
			$this->addItem(TBMFFItem::ExifType, $payload, TBMFFItem::ExifType);
			return;
		}
		$this->setItemData($item, $payload);
	}

	//
	// ─── User data: the two conventions a movie may use ──────────────────────
	//

	/**
	 * Returns the user-data text atoms of `moov`/`udta`, each keyed by its four-character
	 * type.  An atom of QuickTime's form holds one or more `[length][language][text]`
	 * entries, of which the first is read; one of the form 3GPP gives the types of
	 * {@see ThreeGppText} holds a language and a text that a zero ends.  Which of the two an
	 * atom is in is told by its bytes.
	 * @return array<string, string> The atoms, empty when there are none.
	 */
	public function getUserDataAtoms(): array
	{
		$atoms = [];
		foreach ($this->getUserDataBox()?->getChildren() ?? [] as $atom) {
			if (in_array($atom->getType(), self::KnownUserData, true)) {
				continue;   // the iTunes list, a packet or padding, not a text atom
			}
			$text = self::readAtomText($atom->getType(), $atom->getPayload());
			if ($text !== null) {
				$atoms[$atom->getType()] = $text;
			}
		}
		return $atoms;
	}

	/**
	 * Tells whether a user data atom is in the form 3GPP gives its type
	 * ({@see ThreeGppText}): it opens with a version and flags of zero, where QuickTime's
	 * form states the length of its text, and has room for the language and the zero that
	 * ends the text.
	 * @param string $type The atom type.
	 * @param string $payload The payload of the atom.
	 * @return bool Whether it is.
	 */
	private static function isThreeGppText(string $type, string $payload): bool
	{
		return in_array($type, self::ThreeGppText, true) && strlen($payload) >= 6 && str_starts_with($payload, "\0\0\0\0");
	}

	/**
	 * Reads the text of a user data atom, in whichever of its two forms it is stored.
	 * @param string $type The atom type.
	 * @param string $payload The payload of the atom.
	 * @return ?string The text; null for an atom too short to hold any or that holds more
	 *   than a text ({@see ThreeGppRecords}), and for UTF-16 that does not decode, or cannot
	 *   be decoded here without the iconv extension.
	 */
	private static function readAtomText(string $type, string $payload): ?string
	{
		if (strlen($payload) < 4 || self::isThreeGppRecord($type, $payload)) {
			return null;
		}
		if (!self::isThreeGppText($type, $payload)) {
			return substr($payload, 4, (int) unpack('n', $payload)[1]);
		}
		if (substr($payload, 6, 2) !== "\xFE\xFF") {
			return substr($payload, 6, self::threeGppTextLength($payload));
		}
		// Up to the first unit of zero, and turned round: the decoder reads the order Windows writes.
		$units = str_split(substr($payload, 8, self::threeGppTextLength($payload) - 2), 2);
		return TEXIFTags::decodeUtf16String(implode('', array_map('strrev', $units)));
	}

	/**
	 * Tells whether a user data atom is in the form 3GPP gives a type that is more than a
	 * text ({@see ThreeGppRecords}).
	 * @param string $type The atom type.
	 * @param string $payload The payload of the atom.
	 * @return bool Whether it is.
	 */
	private static function isThreeGppRecord(string $type, string $payload): bool
	{
		return in_array($type, self::ThreeGppRecords, true) && str_starts_with($payload, "\0\0\0\0");
	}

	/**
	 * Measures the text of an atom in 3GPP's form, a byte order mark included, up to the
	 * zero that ends it: of one byte, or of two in UTF-16.
	 * @param string $payload The payload of the atom.
	 * @return int The length of the text.
	 */
	private static function threeGppTextLength(string $payload): int
	{
		if (substr($payload, 6, 2) !== "\xFE\xFF") {
			return strcspn($payload, "\0", 6);
		}
		$last = (strlen($payload) & ~1) - 1;
		for ($at = 8; $at < $last && ($payload[$at] !== "\0" || $payload[$at + 1] !== "\0"); $at += 2);
		return min($at, strlen($payload)) - 6;
	}

	/**
	 * Refuses what is no type of a user data entry: one that is not four bytes long, which
	 * was padded or cut to four and then found by no name, and one that names a box user
	 * data holds beside its text ({@see KnownUserData}), which no accessor reads as an
	 * entry -- set, the text was dropped without a word, and removed, the whole list of
	 * tags went with it.
	 * @param string $type What was given as the type.
	 * @throws TInvalidDataValueException When it is none.
	 */
	private static function assertUserDataType(string $type): void
	{
		if (strlen($type) !== 4 || in_array($type, self::KnownUserData, true)) {
			throw new TInvalidDataValueException('bmff_user_data_type_invalid', addcslashes($type, "\0..\37\177..\377"));
		}
	}

	/**
	 * Sets (or removes, when null) one user-data text atom, keeping the form and the
	 * language of an atom that is already there.  A new one of a type 3GPP defines
	 * ({@see ThreeGppText}) is written in its form, in UTF-8, unless the file is a QuickTime
	 * movie; any other is QuickTime's `[length][language][text]`.
	 * @param string $type The four-character atom type (e.g. {@see KeyTitle}).
	 * @param ?string $value The text, or null to remove the atom.
	 * @throws TInvalidDataValueException When the type is not one of a user data entry, or
	 *   the atom cannot hold the text: longer than QuickTime's form can state, or, in
	 *   3GPP's, not UTF-8 or holding the zero that ends it; or a text is given for an atom
	 *   that holds more than one ({@see ThreeGppRecords}).
	 * @throws TIOException When the file has no movie box, or the size change cannot be
	 *   absorbed without moving the media.
	 */
	public function setUserDataAtom(string $type, ?string $value): void
	{
		self::assertUserDataType($type);
		$isThreeGpp = in_array($type, self::ThreeGppText, true) && $this->getBrand() !== 'qt  ';
		$isRecord = in_array($type, self::ThreeGppRecords, true) && $this->getBrand() !== 'qt  ';
		$language = self::UndefinedLanguage;
		$track = '';
		foreach ($this->getUserDataBox()?->getChildren() ?? [] as $atom) {
			$payload = $atom->getType() === $type ? $atom->getPayload() : '';
			if (strlen($payload) >= 4) {
				$isThreeGpp = self::isThreeGppText($type, $payload);
				$language = (int) unpack('n', $payload, $isThreeGpp ? 4 : 2)[1];
				if ($isThreeGpp && $type === 'albm') {
					// The number of the track an album may state after the zero that ends it.
					$end = 6 + self::threeGppTextLength($payload) + (substr($payload, 6, 2) === "\xFE\xFF" ? 2 : 1);
					$track = strlen($payload) === $end + 1 ? substr($payload, -1) : '';
				}
				$isRecord = self::isThreeGppRecord($type, $payload);
			}
		}
		if ($isRecord && $value !== null) {
			throw new TInvalidDataValueException('bmff_atom_no_text', $type);
		}
		if (!$isThreeGpp && strlen((string) $value) > self::MaxAtomText) {
			// The length is sixteen bits: one more byte wrote it as zero, and the text read back empty.
			throw new TInvalidDataValueException('bmff_atom_text_too_long', self::MaxAtomText, strlen((string) $value));
		}
		if ($isThreeGpp && (str_contains((string) $value, "\0") || preg_match('//u', (string) $value) !== 1)) {
			throw new TInvalidDataValueException('bmff_atom_text_invalid', $type);
		}
		$written = $isThreeGpp
			? "\0\0\0\0" . pack('n', $language) . $value . "\0" . $track
			: pack('n', strlen((string) $value)) . pack('n', $language) . $value;
		$this->rewriteMovie(function () use ($type, $value, $written): void {
			$udta = $this->requireUserDataBox();
			$children = [];
			foreach ($udta->getChildren() as $atom) {
				if ($atom->getType() !== $type) {
					$children[] = $atom;
				}
			}
			if ($value !== null) {
				$children[] = new (static::BoxClass)($type, $written);
			}
			$udta->setChildren($children);
		});
	}

	/**
	 * Returns the iTunes-style tags of `moov`/`udta`/`meta`/`ilst`, each keyed by its
	 * four-character key.  Only UTF-8 text values are returned: a key holding cover art or a
	 * number is skipped rather than handed back as bytes.
	 * @return array<string, string> The tags, empty when there are none.
	 */
	public function getItunesTags(): array
	{
		$tags = [];
		foreach ($this->getItemListBox()?->getChildren() ?? [] as $key) {
			$text = $this->readTagText($key);
			if ($text !== null) {
				$tags[$key->getType()] = $text;
			}
		}
		return $tags;
	}

	/**
	 * Reads the text of a tag of a metadata list: what its first `data` box of the text
	 * type holds.  The boxes are stepped over where they lie.
	 * @param TBMFFBox $tag The tag.
	 * @return ?string The text, or null for a tag that holds none.
	 */
	private function readTagText(TBMFFBox $tag): ?string
	{
		$payload = $tag->getPayload();
		foreach (static::BoxClass::scan($payload) as [$type, , $at, $end]) {
			if ($type === self::DataBox && $end - $at >= 8 && (int) unpack('N', substr($payload, $at, 4))[1] === self::TextTypeIndicator) {
				return substr($payload, $at + 8, $end - $at - 8);
			}
		}
		return null;
	}

	/**
	 * Sets (or removes, when null) one iTunes-style tag, creating the `meta`/`ilst` chain
	 * when the file has none.
	 * @param string $key The four-character key (e.g. {@see KeyTitle}).
	 * @param ?string $value The text, or null to remove the key.
	 * @throws TInvalidDataValueException When the key is not one of a user data entry.
	 * @throws TIOException When the file has no movie box, or the size change cannot be
	 *   absorbed without moving the media.
	 */
	public function setItunesTag(string $key, ?string $value): void
	{
		self::assertUserDataType($key);
		$this->rewriteMovie(function () use ($key, $value): void {
			$ilst = $this->requireItemListBox();
			$children = array_values(array_filter($ilst->getChildren(), fn ($k) => $k->getType() !== $key));
			if ($value !== null) {
				$data = new (static::BoxClass)(self::DataBox, pack('N', self::TextTypeIndicator) . pack('N', 0) . $value);
				$children[] = new (static::BoxClass)($key, $data->toBinary());
			}
			$ilst->setChildren($children);
		});
	}

	/**
	 * Returns one user-data value, looking in whichever convention the file uses: the iTunes
	 * list first, then the QuickTime text atoms.
	 * @param string $key The four-character key (e.g. {@see KeyTitle}).
	 * @return ?string The text, or null when neither convention carries it.
	 */
	public function getUserDataValue(string $key): ?string
	{
		return $this->getItunesTags()[$key] ?? $this->getUserDataAtoms()[$key] ?? null;
	}

	/**
	 * Sets (or removes, when null) one user-data value in the convention the file already
	 * uses.  A file that uses neither is written in the one its brand implies: a QuickTime
	 * movie gets a text atom, anything else gets an iTunes tag.  Removing clears both, so a
	 * value cannot survive in the convention that was not chosen.
	 * @param string $key The four-character key (e.g. {@see KeyTitle}).
	 * @param ?string $value The text, or null to remove it.
	 * @throws TInvalidDataValueException When the key is not one of a user data entry, or
	 *   the atom the file uses for it cannot hold the text ({@see setUserDataAtom()}).
	 * @throws TIOException When the file has no movie box, or the size change cannot be
	 *   absorbed without moving the media.
	 */
	public function setUserDataValue(string $key, ?string $value): void
	{
		self::assertUserDataType($key);
		$hasAtom = $this->getUserDataBox()?->getChild($key) !== null;   // of whatever form, read as text or not
		$hasTag = isset($this->getItunesTags()[$key]);
		if ($value === null) {
			if ($hasAtom) {
				$this->setUserDataAtom($key, null);
			}
			if ($hasTag) {
				$this->setItunesTag($key, null);
			}
			return;
		}
		if ($hasAtom || (!$hasTag && $this->getBrand() === 'qt  ')) {
			$this->setUserDataAtom($key, $value);
			return;
		}
		$this->setItunesTag($key, $value);
	}

	/**
	 * Returns the text values of Apple's keyed metadata in the movie box, each by its key
	 * (`com.apple.quicktime.location.ISO6709`, `com.apple.quicktime.make`): what a phone
	 * records about a video.  A value that is not UTF-8 text is left out.
	 * @return array<string, string> The values, empty when the movie has no such metadata.
	 */
	public function getKeyedMetadata(): array
	{
		$meta = $this->getBox(self::MovieBox)?->getChild(self::MetaBox);
		$keyed = $meta === null ? null : $this->readKeyedMetadata($meta);
		$values = [];
		foreach ($keyed === null ? [] : $keyed['values'] as $value) {
			$name = $keyed['names'][(int) unpack('N', $value->getType())[1]] ?? null;
			$text = $name === null ? null : $this->readTagText($value);
			if ($text !== null) {
				$values[$name] = $text;
			}
		}
		return $values;
	}

	/**
	 * Returns no IPTC: the ISO base media file format has no carrier for IIM records.
	 * @return ?TIPTC Always null.
	 */
	public function getIPTC(): ?TIPTC
	{
		return null;
	}

	/**
	 * Refuses an IPTC record set: the format defines items and the Adobe `uuid` box, and no
	 * IIM one.  Rather than accept data it would drop on {@see save()}, this throws — put the
	 * equivalent properties in {@see setXMP() XMP}.
	 * @param ?TIPTC $iptc The IPTC record set; only null is accepted.
	 * @throws TIOException When an IPTC record set is given.
	 */
	public function setIPTC(?TIPTC $iptc): void
	{
		if ($iptc !== null) {
			throw new TIOException('bmff_iptc_unsupported');
		}
	}

	/**
	 * Returns the ICC profile of the picture: that of the `colr` item property associated
	 * with the primary item, or, where it has none, of an item it is derived from -- the
	 * tiles of a grid -- or one that no item is associated with ({@see findOwnColourBoxes()}).
	 * The profile of another picture of the file is not the file's, and is reported and
	 * cleaned as that ({@see findUnreadProfile()}).  A `colr` box holding `nclx`
	 * describes a colour space by its coefficients rather than carrying a profile, so it
	 * reads as none.
	 * @return ?string The profile bytes, or null when the picture has no profile.
	 */
	public function getICCProfile(): ?string
	{
		$colr = $this->findColourBox();
		return $colr === null ? null : substr($colr->getPayload(), 4);
	}

	/**
	 * Sets (or removes, when null) the ICC profile, writing a `colr` box of the unrestricted
	 * `prof` type among the item properties and associating it with the primary item.  Where
	 * the picture has one, that is the one written over, for every item that shares the
	 * property; the profile of a picture that is not the primary one stays as it is.
	 * Removed, every profile {@see getICCProfile()} would read goes.
	 *
	 * A profile of exactly the length the file already holds is written in place and nothing
	 * moves.  Any other change resizes `meta`, which shifts the media — so it is allowed only
	 * for a **still**, where `iloc` is provably the whole set of absolute references and every
	 * one of them is corrected; a file with a movie box is refused instead, because `stco`,
	 * `saio` and the fragment offsets would also need correcting.
	 * @param ?string $profile The profile bytes, or null to remove the profile.
	 * @throws TIOException When the file has no item properties to write into, when it has a
	 *   movie box, or when a corrected item location would not fit its stored field width.
	 */
	public function setICCProfile(?string $profile): void
	{
		if ($profile === null) {
			$this->removeColoursInPlace($this->findOwnColourBoxes());
			return;
		}
		$colr = $this->findColourBox();
		if ($this->fitColourInPlace($colr, $profile)) {
			return;
		}
		$this->resizeMeta(function () use ($profile): void {
			[$iprp, $ipco] = $this->requireProperties();
			$colr = $this->findColourBox();
			if ($colr !== null) {
				$colr->setPayload(substr($colr->getPayload(), 0, 4) . $profile);   // the type it had: a restricted profile stays one
				return;
			}
			$item = $this->getPrimaryItemId();
			if ($item === null) {
				throw new TIOException('bmff_icc_no_primary_item');
			}
			$ipco->addChild(new (static::BoxClass)(self::ColourBox, self::ColourTypeProfile . $profile));
			$this->associateProperty($iprp, $item, count($ipco->getChildren()));
		});
	}

	//
	// ─── Reading and writing ─────────────────────────────────────────────────
	//

	/**
	 * Lazily reads an ISO base media file from a seekable stream: every box is read but
	 * the media data boxes (`mdat`) at the top of the file, whose payloads stay where they
	 * lie in the still-open source, so a movie or a still far longer than memory opens for
	 * its metadata.  Whatever form a media data box states its length in -- 32 bits, 64, to
	 * the end of the file, or more than the file holds -- it is left there.  Everything else
	 * is held, and counts against the {@see getMaxFileSize() file ceiling}: a movie box or a
	 * `meta` box longer than may be held is refused.
	 *
	 * The file reads as one that was read whole does.  What lies in the media data -- the
	 * Exif block and the packet of a still, its thumbnails -- is read from the source when
	 * it is asked for, those bytes and no others; what is written there is held beside the
	 * source, which is never written to; and a scrub looks through media data a block at a
	 * time.  Pair it with {@see streamTo()} or {@see save()}; the source must stay open and
	 * seekable until then.
	 * @param mixed $stream The seekable {@see StreamInterface} or PHP stream resource.
	 * @throws TInvalidDataTypeException When the source is neither a stream nor a stream resource.
	 * @throws TIOException When the stream is not seekable or ends before a box it holds
	 *   does, the bytes do not start with a `ftyp` box, the boxes that are held are
	 *   together longer than the file ceiling, or the file holds more parts than its
	 *   ceiling and length allow.
	 * @return static The lazily parsed file.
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
			if (!$stream->isSeekable()) {
				throw new TIOException('imagefile_stream_not_seekable', 'an ISO base media file');
			}
			$binary = new TSourceReader($stream);
			$length = TImageFile::sourceEnd($binary);
			$binary->seek(0);
			$head = $binary->readBytes(min(16, $length));
			// The file type box is held, so one that states more than the source holds is no file.
			if (strlen($head) < 16 || substr($head, 4, 4) !== self::FileTypeBox || unpack('N', $head)[1] < 16 || unpack('N', $head)[1] > $length) {
				throw new TIOException('bmff_invalid', 'missing a leading ftyp box');
			}
			$file = Prado::createComponent(static::class);
			$file->readSource($stream, $binary, $length);
			$file->readTables();
			$file->setSource($stream);
			return $file;
		});
	}

	/**
	 * Reads the boxes of a source, leaving the payload of each top-level media data box in
	 * it ({@see TBMFFBox::parseSource()}).
	 * @param StreamInterface $stream The source.
	 * @param TBinaryStream $binary The reader of it.
	 * @param int $length Where the source ends.
	 * @throws TIOException When what is held is longer than the file ceiling, or
	 *   the file holds more parts than its ceiling and length allow.
	 */
	private function readSource(StreamInterface $stream, TBinaryStream $binary, int $length): void
	{
		[$this->_boxes, $this->_remainder, $this->_boxParts, $this->_length] = static::BoxClass::parseSource($stream, $binary, $length, self::MediaDataTypes);
		$this->_sourceLength = $length;
		$this->_items = null;
	}

	/**
	 * Tells how many bytes of the file are held: all of one that was read whole, and of
	 * one opened lazily everything but the media data left in its source -- and what has
	 * been added since, the boxes after the last and the bytes written over media data
	 * left in the source, which are held beside them: an item's new bytes, for each of
	 * many copies, were otherwise paid for by nothing.
	 * @return int The bytes held.
	 */
	protected function getHeldSize(): int
	{
		return $this->_length + $this->_heldBeside;
	}

	/**
	 * Tells how many bytes of the file a lazy read left in its source.
	 * @return int The bytes of the media data that were not read.
	 */
	protected function getDeferredSize(): int
	{
		return array_sum(array_map(static fn (TBMFFBox $box): int => $box->getDeferredLength(), $this->_boxes));
	}

	/**
	 * Writes the file to a target.  Media data that {@see fromStreamLazy()} left in its
	 * source is copied from there in bounded memory, with what was written over it, so a
	 * file opened that way is rewritten around a change to its metadata without being held.
	 * @param mixed $target A writable {@see StreamInterface} or PHP stream resource.
	 * @throws TInvalidDataTypeException When the target is neither.
	 * @throws TIOException When the target stops accepting bytes, or what a lazy read
	 *   left in its source can no longer be read from it.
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
			foreach ($this->layOut()[0] as $piece) {
				$written += is_string($piece) ? static::writeBytes($target, $piece) : $piece->writeTo($target);
			}
			return $written;
		});
	}

	/**
	 * Rebuilds the file from its boxes.
	 * @throws TIOException When media data left in the source of a lazy read is longer
	 *   than may be read whole, or that source can no longer be read.
	 * @return string The composed bytes.
	 */
	protected function compose(): string
	{
		$parts = [];
		foreach ($this->_boxes as $box) {
			array_push($parts, ...$box->toParts());
		}
		$parts[] = $this->_remainder;
		return implode('', $parts);
	}

	/**
	 * Keeps the file as it is, to go back to when an edit that is being tried fails.  What
	 * each box is, is kept, and the box with it ({@see TBMFFBox::getState()}); nothing is
	 * copied, since a payload is the same string until one of the two is changed, and one
	 * left in a source is the same range.  A box is a component, and what one holds as
	 * that -- its behaviors, its event handlers -- stays with it, as the box stays the
	 * object it was.
	 * @return array{0: TBMFFBox[], 1: string, 2: int, 3: array<int, array<int, mixed>>, 4: int}
	 *   The boxes, the bytes after the last of them, the length the file is written in,
	 *   what each box is, and the bytes added to the file after its last box.
	 */
	private function keepBoxes(): array
	{
		$length = array_sum(array_map([self::class, 'lengthOf'], $this->_boxes)) + strlen($this->_remainder);
		return [$this->_boxes, $this->_remainder, $length, array_map(static fn (TBMFFBox $box): array => $box->getState(), $this->_boxes), $this->_heldBeside];
	}

	/**
	 * Puts the file back as it was kept ({@see keepBoxes()}), each box the object it was:
	 * put back as copies, the boxes a removal had been handed before the edit were no
	 * longer the file's, and the removal counted what it then left in the file.
	 * @param array{0: TBMFFBox[], 1: string, 2: int, 3: array<int, array<int, mixed>>, 4: int} $kept The file, as it was kept.
	 */
	private function restoreBoxes(array $kept): void
	{
		[$this->_boxes, $this->_remainder, , $states, $this->_heldBeside] = $kept;
		foreach ($this->_boxes as $index => $box) {
			$box->restoreState($states[$index]);
		}
		$this->_items = null;
	}

	/**
	 * Parses the box tree.
	 * @throws TIOException When the bytes do not start with a `ftyp` box.
	 */
	protected function parse(): void
	{
		$bytes = $this->getBytesDirect();
		if (!self::isBMFF($bytes)) {
			throw new TIOException('bmff_invalid', 'missing a leading ftyp box');
		}
		$this->readBoxes($bytes);
		// The boxes hold what they were read from, and the file is not held twice: kept
		// beside them, it was one more copy of every byte through every edit and write.
		$this->setBytesDirect('');
		$this->readTables();
	}

	/**
	 * Returns the bytes of the file.  The bytes a file read whole was read from are not
	 * kept beside its boxes, which hold them ({@see parse()}), so for such a file these
	 * are the file as it would be written now ({@see toBinary()}), with any change made
	 * since it was read: the same bytes until then.  A file read lazily is not held, and
	 * its media data is not read for this: nothing is returned for it, as before.
	 * @return string The bytes; an empty string for a file read lazily.
	 */
	public function getBytes(): string
	{
		return $this->getSource() !== null ? parent::getBytes() : $this->toBinary();
	}

	/**
	 * Reads the tables of the file once, without keeping them, so that a file holding more
	 * rows than it may is refused when it is opened and not by whatever first asks about
	 * an item.
	 * @throws TIOException When the tables hold more rows than the file may.
	 */
	private function readTables(): void
	{
		$this->getItems();
		$this->readProperties();
		$this->readReferences($this->getMetaBox()?->getChild(self::ItemReferenceBox));
		array_map([$this, 'readKeyedMetadata'], $this->classifyBoxes()[self::MetaBox]);
	}

	/**
	 * Steps through every box of the file, at every depth this class reads to.
	 * @param array<int, true> $without Boxes to pass over with all they hold, by object id.
	 * @return \Generator<int, TBMFFBox> The boxes, each before the ones it holds.
	 */
	private function walkBoxes(array $without = []): \Generator
	{
		$pending = array_reverse($this->_boxes);
		while ($pending !== []) {
			$box = array_pop($pending);
			if (isset($without[spl_object_id($box)])) {
				continue;
			}
			yield $box;
			if ($box->getIsContainer()) {
				array_push($pending, ...array_reverse($box->getChildren()));
			}
		}
	}

	/**
	 * Sorts the boxes of the file, at every depth, into what a scrub has to know of them.
	 * A box is judged by where it lies ({@see KnownChildren}), and one that is judged to
	 * be none of the file's own is not looked into: it goes whole.
	 * @return array{further: TBMFFBox[], packets: TBMFFBox[], unknown: TBMFFBox[], uuid: TBMFFBox[], free: TBMFFBox[], tails: TBMFFBox[], meta: TBMFFBox[], udta: TBMFFBox[]}
	 *   The boxes that are there once and were found again; the Adobe `uuid` boxes after
	 *   the one the packet is read from; the ones of no type the format
	 *   defines where they lie, or that do not read as what their type says; the `uuid`
	 *   boxes that are not the one holding the packet; the padding that holds data; the
	 *   boxes that end in bytes that are no box; and every `meta` and every `udta` box,
	 *   for the readers of each.
	 */
	protected function classifyBoxes(): array
	{
		return $this->remember('boxes', fn (): array => $this->sortBoxes());
	}

	/**
	 * Sorts the boxes of the file as {@see classifyBoxes()} says.
	 * @return array{further: TBMFFBox[], packets: TBMFFBox[], unknown: TBMFFBox[], uuid: TBMFFBox[], free: TBMFFBox[], tails: TBMFFBox[], meta: TBMFFBox[], udta: TBMFFBox[]}
	 *   The boxes, as {@see classifyBoxes()} gives them.
	 */
	private function sortBoxes(): array
	{
		$found = ['further' => [], 'packets' => [], 'unknown' => [], 'uuid' => [], 'free' => [], 'tails' => [], self::MetaBox => [], self::UserDataBox => []];
		$storage = $this->findStorageBoxes();
		$hasPacket = false;
		$pending = [[$this->_boxes, '']];
		$inMovie = null;
		while ($pending !== []) {
			[$boxes, $parent] = array_pop($pending);
			$known = self::KnownChildren[$parent] ?? null;
			$isList = in_array($parent, self::ListBoxes, true);
			$seen = [];
			// Each is counted once for the boxes that lie here, where one of them asks.
			$samples = $allowed = $groups = null;
			$told = [];
			foreach ($boxes as $box) {
				$type = $box->getType();
				$isPacket = $parent === '' && $box->getUserType() === self::XmpUuid;
				$isFurther = $isPacket ? $hasPacket : (isset($seen[$type]) && in_array($type, $known ?? [], true) && !in_array($type, self::RepeatableBoxes, true)
					&& $seen[$type] >= (($allowed ??= self::countAllowed($boxes))[$type] ?? 1));
				$hasPacket = $hasPacket || $isPacket;
				$seen[$type] = ($seen[$type] ?? 0) + 1;
				if ($type === 'csgp') {
					// Those the samples of a fragment may be of are described in the movie box, and
					// in the fragment itself; and each kind of them is told once.
					$groups ??= $parent === 'traf' ? [$inMovie ??= $this->countMovieGroups(), self::countGroups($boxes)] : [self::countGroups($boxes), []];
				}
				$isEntry = $isList && $type !== self::MetaBox;
				$kind = match (true) {
					isset($storage[spl_object_id($box)]) => null,   // where an item is stored, and judged as media data
					$isFurther => $isPacket ? 'packets' : 'further',
					$isPacket => null,
					$type === TBMFFBox::UuidBox => 'uuid',
					in_array($type, self::PaddingBoxes, true) => $box->holdsData(0, $box->getPayloadLength()) ? 'free' : null,
					$isEntry => null,
					$known !== null && !in_array($type, $known, true),
					(in_array($type, self::FormBoxes, true) || ($type === 'sdtp' && $parent === 'traf')) && !self::isInForm($box, $samples ??= self::countSamples($boxes)),
					$type === 'csgp' && !self::namesGroups($box->getPayload(), $groups[0], $groups[1], $told),
					$type === 'pdin' && $box->getPayloadLength() % 8 !== 4,   // a version and flags, then pairs of numbers
					static::BoxClass::isContainerType($type) && !$box->getIsContainer(),
					$box->getChildren() === [] && trim($box->getRemainder(), "\0") !== '' && !isset(self::OpenBoxes[$type]) => 'unknown',   // a box of boxes that holds none, and bytes
					default => null,
				};
				if ($kind !== null) {
					$found[$kind][] = $box;
					continue;
				}
				if ($isEntry || !$box->getIsContainer()) {
					continue;
				}
				if (strspn($box->getRemainder(), "\0") < strlen($box->getRemainder())) {
					$found['tails'][] = $box;
				}
				if ($type === self::MetaBox || $type === self::UserDataBox) {
					$found[$type][] = $box;
				}
				$pending[] = [$box->getChildren(), $type];
			}
		}
		return $found;
	}

	/**
	 * Runs a pass over the file that changes nothing -- a report, or the finding of what a
	 * scrub may remove -- and keeps what its readers find for as long as it runs
	 * ({@see remember()}): the boxes sorted ({@see classifyBoxes()}), the further copies
	 * ({@see findFurtherCopies()}) and which of them read ({@see findReadCopies()}).  Each
	 * reader asked for them again: a report or a scrub sorted the boxes twenty to thirty
	 * times, and read every further copy two to four.  Nothing is kept past the pass, so whatever
	 * changes the file after it -- a setter, a removal the pass handed back, a write -- is
	 * seen by the next reader, and no setter has a record to clear.  A pass begun inside
	 * a pass is the same pass.
	 * @param \Closure $work The pass, which must not change the file.
	 * @return mixed What the pass returns.
	 */
	private function inPass(\Closure $work): mixed
	{
		if ($this->_pass !== null) {
			return $work();
		}
		$this->_pass = [];
		try {
			return $work();
		} finally {
			$this->_pass = null;
		}
	}

	/**
	 * Finds something once for a pass ({@see inPass()}), and every time outside one.
	 * @param string $name What it is, among the things a pass keeps.
	 * @param \Closure $find What finds it.
	 * @return array What was found.
	 */
	private function remember(string $name, \Closure $find): array
	{
		if ($this->_pass === null) {
			return $find();
		}
		if (!isset($this->_pass[$name])) {
			$found = $find();
			$this->_pass[$name] = $found;
		}
		return $this->_pass[$name];
	}

	/**
	 * Reads the bytes of a file as its boxes.  A media data box that states more than the
	 * file holds -- a download that was cut off -- is read as the box it is with what there
	 * is of it ({@see TBMFFBox::parseCutShort()}): left among the bytes that are no box, it
	 * was not seen to follow the movie box, and an edit moved the samples a movie's tables
	 * address.
	 * @param string $bytes The file.
	 * @throws TIOException When the file holds more boxes than its ceiling and length allow.
	 */
	private function readBoxes(string $bytes): void
	{
		$count = 0;
		[$boxes, $remainder] = static::BoxClass::parseSequence($bytes, 0, $count);
		$cut = in_array(substr($remainder, 4, 4), self::MediaDataTypes, true) ? static::BoxClass::parseCutShort($remainder) : null;
		if ($cut !== null) {
			TImageFile::assertPartCount(++$count, strlen($bytes));
			$boxes[] = $cut;
			$remainder = '';
		}
		$this->_boxes = $boxes;
		$this->_remainder = $remainder;
		$this->_boxParts = $count;
		$this->_length = strlen($bytes);
		$this->_sourceLength = null;
		$this->_items = null;
	}

	/**
	 * Refuses tables that hold more rows than the file may: the rows of the item location
	 * table, the associations of items with properties, the references between items and
	 * the keys of keyed metadata are each a few bytes in the file and an array of numbers
	 * when read, and no box of theirs counts them.  They are counted with the boxes and the
	 * items the file is held as, against the one {@see TImageFile::getMaxParts() part
	 * ceiling} for the file.
	 * @param int $rows The rows read so far of the table being read.
	 * @throws TIOException When the file holds more than its ceiling and length allow.
	 */
	private function assertRows(int $rows): void
	{
		TImageFile::assertPartCount($this->_boxParts + $this->_itemParts + $rows, $this->_length, $this->_sourceLength);
	}

	/**
	 * Tells whether the file may be read for rows beside the boxes and the items it is
	 * held as, where one that may not is no reason to refuse the file ({@see assertRows()}).
	 * @param int $rows The rows.
	 * @return bool Whether it may.
	 */
	private function allowsRows(int $rows): bool
	{
		return TImageFile::allowsPartCount($this->_boxParts + $this->_itemParts + $rows, $this->_length, $this->_sourceLength);
	}

	/**
	 * Returns the `meta` box, which HEIF puts at the top level and a movie puts inside
	 * `moov`/`udta`.
	 * @return ?TBMFFBox The `meta` box, or null when absent.
	 */
	protected function getMetaBox(): ?TBMFFBox
	{
		return $this->getBox(self::MetaBox)
			?? $this->getBox(self::MovieBox)?->getChild(self::UserDataBox)?->getChild(self::MetaBox);
	}

	/**
	 * Stores (or drops, when null) a top-level `uuid` box of a user type, holding every
	 * existing byte where it is: a box that **fits its own slot** — the same length, or shorter
	 * with a `free` box filling the remainder — is rewritten there, and anything that does not
	 * fit vacates the slot to `free` and is appended at the end.  Fitting has a floor, since
	 * what is left over must hold a `free` box's own header.
	 * @param string $userType The 16-byte user type.
	 * @param ?string $payload The content after the user type, or null to drop the box.
	 * @throws TIOException When no box can be added after the last one ({@see appendBox()});
	 *   the file is then as it was, the box it held in it.
	 */
	protected function setUuidBox(string $userType, ?string $payload): void
	{
		$index = null;
		foreach ($this->_boxes as $i => $box) {
			if ($box->getUserType() === $userType) {
				$index = $i;
				break;
			}
		}
		$replacement = $payload === null ? null : static::BoxClass::uuidBox($userType, $payload);
		if ($index === null) {
			if ($replacement !== null && !$this->placeInFreeSpace($replacement)) {
				$this->appendBox($replacement);   // the end is past every offset in the file
			}
			return;
		}
		$slot = self::lengthOf($this->_boxes[$index]);
		$gap = $replacement === null ? null : self::slotGap($slot, self::lengthOf($replacement));
		if ($gap !== null) {
			// It fits where it is, so nothing later moves; the remainder becomes free space.
			$this->_boxes[$index] = $replacement;
			if ($gap > 0) {
				array_splice($this->_boxes, $index + 1, 0, [$this->freeBox($gap - self::MinimumBox)]);
			}
			return;
		}
		// It outgrew its own slot, so the slot becomes free space and the box looks for room
		// among the file's other free space before resorting to the end.
		$before = $this->keepBoxes();
		try {
			$this->_boxes[$index] = $this->freeBox($slot - self::MinimumBox);
			$this->mergeAdjacentFreeSpace();
			if ($replacement !== null && !$this->placeInFreeSpace($replacement)) {
				$this->appendBox($replacement);
			}
		} catch (\Throwable $e) {
			$this->restoreBoxes($before);   // the box that was there, and not a slot made free for one that has no place
			throw $e;
		}
	}

	/**
	 * Writes a box into the file's existing free space, if any of it is the right size.  A
	 * `free` box is space the file has already set aside, so filling it moves nothing: every
	 * byte before and after stays exactly where it was.  The smallest run that can take the
	 * box is used, leaving the larger ones for a larger write later.  A `free` box an item
	 * is stored in is no free space ({@see findFreeSpace()}).
	 * @param TBMFFBox $box The box to place.
	 * @return bool Whether a free run took it.
	 */
	protected function placeInFreeSpace(TBMFFBox $box): bool
	{
		$want = self::lengthOf($box);
		$best = null;
		$bestGap = null;
		$free = $this->findFreeSpace();
		foreach ($this->_boxes as $i => $candidate) {
			if (!isset($free[spl_object_id($candidate)])) {
				continue;
			}
			$gap = self::slotGap(self::lengthOf($candidate), $want);
			if ($gap !== null && ($bestGap === null || $gap < $bestGap)) {
				$best = $i;
				$bestGap = $gap;
			}
		}
		if ($best === null || $bestGap === null) {
			return false;
		}
		$this->_boxes[$best] = $box;
		if ($bestGap > 0) {
			array_splice($this->_boxes, $best + 1, 0, [$this->freeBox($bestGap - self::MinimumBox)]);
		}
		return true;
	}

	/**
	 * Joins neighbouring free-space boxes into one.  Two adjacent `free` boxes occupy the same
	 * bytes as a single one of their combined length, so merging them moves nothing and turns
	 * two runs too small to be useful into one that may not be.  One an item is stored in
	 * ({@see findFreeSpace()}) keeps its bytes, and is joined with nothing.
	 */
	protected function mergeAdjacentFreeSpace(): void
	{
		// The lengths of a run are added up and one box made for it: a box made for each
		// one joined copied the run so far each time.
		$merged = [];
		$run = [];
		$length = 0;
		$free = $this->findFreeSpace();
		foreach ([...$this->_boxes, null] as $box) {
			if ($box !== null && isset($free[spl_object_id($box)])) {
				$run[] = $box;
				$length += self::lengthOf($box);
				continue;
			}
			if (count($run) > 1) {
				$run = [$this->freeBox($length - self::MinimumBox)];
			}
			array_push($merged, ...$run);
			if ($box !== null) {
				$merged[] = $box;
			}
			$run = [];
			$length = 0;
		}
		$this->_boxes = $merged;
	}

	/**
	 * Returns how many bytes a replacement leaves over in the slot it is written into, or null
	 * when it cannot be written there at all.  Nothing left over is a perfect fit; what is
	 * left over must be enough for a `free` box's own header, so a slot that frees fewer bytes
	 * than {@see MinimumBox} has to be vacated rather than reused.
	 * @param int $slot The whole length available.
	 * @param int $want The whole length to write.
	 * @return ?int The bytes left over, or null when the replacement does not fit.
	 */
	protected static function slotGap(int $slot, int $want): ?int
	{
		$gap = $slot - $want;
		return ($gap === 0 || $gap >= self::MinimumBox) ? $gap : null;
	}

	/**
	 * Builds a free-space box of a payload length.
	 * @param int $payload The payload length.
	 * @return TBMFFFileBox The free-space box.
	 */
	protected function freeBox(int $payload): TBMFFFileBox
	{
		return new (static::BoxClass)(self::FreeBox, str_repeat("\0", $payload));
	}

	/**
	 * Joins the `iinf` descriptions to the `iloc` locations into items.
	 * @throws TIOException When the file holds more items than its ceiling and length allow.
	 * @return array<int, TBMFFItem> The items.
	 */
	private function readItems(): array
	{
		$meta = $this->getMetaBox();
		$this->_itemParts = 0;
		$this->_pastCeiling = [];
		$this->_toEnd = [];
		$this->_byId = [];
		if ($meta === null) {
			return [];
		}
		$items = $this->readItemInfo((string) $meta->getChild(self::ItemInfoBox)?->getPayload());
		$this->_itemParts = count($items);
		$this->readItemLocations((string) $meta->getChild(self::ItemLocationBox)?->getPayload(), $items);
		return $items;
	}

	/**
	 * Reads the `iinf` box: a version and flags, an entry count whose width the version
	 * decides, then one `infe` box per item.  An item is described by the first entry of
	 * its id, as it is located by the first row of it: kept by id as they came, the last
	 * entry hid the ones before it, and an Exif block was no longer found behind an entry
	 * that repeated its id and called it a picture.  An entry that repeats an id describes
	 * nothing ({@see findEntryTails()}).
	 * @param string $payload The `iinf` payload.
	 * @throws TIOException When the file holds more items than its ceiling and length allow.
	 * @return array<int, TBMFFItem> The items, in the order of their entries.
	 */
	private function readItemInfo(string $payload): array
	{
		$items = [];
		$seen = [];
		foreach ($this->walkInfoEntries($payload) as [, , , $entry]) {
			if ($entry === null || isset($seen[self::idKey($entry[0])])) {
				continue;
			}
			TImageFile::assertPartCount($this->_boxParts + count($items) + 1, $this->_length, $this->_sourceLength);
			[$id, $type, , $strings] = $entry;
			$seen[self::idKey($id)] = true;
			$item = new (static::ItemClass)($id, $type);
			$item->setName($strings[0]);
			if ($type !== TBMFFItem::UriType) {
				$item->setContentType($strings[1] ?? '');
				$item->setContentEncoding($strings[2] ?? '');
			}
			$items[] = $item;
		}
		return $items;
	}

	/**
	 * Steps over the boxes of an `iinf` payload where they lie, making no box of any.
	 * @param string $payload The `iinf` payload.
	 * @return \Generator<int, array{0: int, 1: int, 2: int, 3: ?array{0: int, 1: string, 2: int, 3: string[], 4: int}}>
	 *   For each box: where it begins, where its body begins and where it ends, and what
	 *   the body says ({@see readInfoEntry()}); nothing, for a box that is no `infe` entry.
	 */
	private function walkInfoEntries(string $payload): \Generator
	{
		$from = strlen($payload) < 6 ? strlen($payload) : 4 + (ord($payload[0]) === 0 ? 2 : 4);
		foreach (static::BoxClass::scan($payload, $from) as [$type, $at, $bodyAt, $end]) {
			yield [$at, $bodyAt, $end, $type === self::ItemInfoEntryBox ? $this->readInfoEntry(substr($payload, $bodyAt, $end - $bodyAt)) : null];
		}
	}

	/**
	 * Reads the body of one `infe` entry.  Versions 2 and 3 state the item id (two bytes,
	 * or four in version 3), the protection index, the item type and the item name, and
	 * then a content type and a content encoding for a `mime` item or a type for a `uri `
	 * one.  Versions 0 and 1 state no item type: the id, the protection index, the name,
	 * a content type and a content encoding, which is how a file of that age describes an
	 * XMP packet, and such an item is read with {@see TBMFFItem::UntypedType no type}.
	 * @param string $body The `infe` payload.
	 * @return ?array{0: int, 1: string, 2: int, 3: string[], 4: int} The item id, the item
	 *   type, where the text begins, the strings its type defines (the name first, an
	 *   absent one empty), and where they end; null when the entry is too short to say.
	 */
	private function readInfoEntry(string $body): ?array
	{
		$version = ord($body[0] ?? "\0");
		$idWidth = $version < 3 ? 2 : 4;
		$isTyped = $version >= 2;
		if (strlen($body) < 4 + $idWidth + 2 + ($isTyped ? 4 : 0)) {
			return null;
		}
		$pos = 4;
		$id = $this->readField($body, $pos, $idWidth);
		$pos += 2;   // item_protection_index
		$type = TBMFFItem::UntypedType;
		if ($isTyped) {
			$type = substr($body, $pos, 4);
			$pos += 4;
		}
		$textAt = $pos;
		$strings = [$this->readCString($body, $pos)];
		if ($type === TBMFFItem::MimeType || $type === TBMFFItem::UntypedType) {
			$strings[] = $this->readCString($body, $pos);   // the content type
			$strings[] = $this->readCString($body, $pos);   // the content encoding, which may be left out
		} elseif ($type === TBMFFItem::UriType) {
			$strings[] = $this->readCString($body, $pos);
		}
		return [$id, $type, $textAt, $strings, $pos];
	}

	/**
	 * Reads the item location table: its field widths, and one row per item saying where
	 * the item's extents begin.  The extents themselves are stepped over, not read, so an
	 * entry costs the same however many it declares.
	 * @param string $payload The `iloc` payload.
	 * @throws TIOException When the table holds more rows than the file may.
	 * @return array{0: int, 1: int, 2: int, 3: int, 4: array<int, array{0: int, 1: int, 2: int, 3: int, 4: int, 5: int, 6: int}>, 5: int, 6: int}
	 *   The offset, length, base offset and index field widths, then the rows: the item id,
	 *   its construction method, its base offset and that field's position, its extent count,
	 *   the position of its first extent, and where the row begins.  Then how many bytes
	 *   state an item id, which is as many as state the number of rows, and that number.
	 */
	private function readLocationTable(string $payload): array
	{
		if (strlen($payload) < 8) {
			return [0, 0, 0, 0, [], 0, 0];
		}
		$version = ord($payload[0]);
		$offsetSize = ord($payload[4]) >> 4;
		$lengthSize = ord($payload[4]) & 0x0F;
		$baseOffsetSize = ord($payload[5]) >> 4;
		$indexSize = $version === 1 || $version === 2 ? (ord($payload[5]) & 0x0F) : 0;
		$idWidth = $version < 2 ? 2 : 4;
		$pos = 6;
		$count = $this->readField($payload, $pos, $idWidth);

		$rows = [];
		for ($i = 0; $i < $count && $pos < strlen($payload); $i++) {
			$this->assertRows($i + 1);
			$start = $pos;
			$id = $this->readField($payload, $pos, $idWidth);
			$construction = 0;
			if ($version === 1 || $version === 2) {
				$construction = $this->readField($payload, $pos, 2) & 0x0F;
			}
			$pos += 2;   // data_reference_index
			$baseField = $pos;
			$base = $this->readField($payload, $pos, $baseOffsetSize);
			$extentCount = $this->readField($payload, $pos, 2);
			$rows[] = [$id, $construction, $base, $baseField, $extentCount, $pos, $start];
			$pos += $extentCount * ($indexSize + $offsetSize + $lengthSize);
		}
		return [$offsetSize, $lengthSize, $baseOffsetSize, $indexSize, $rows, $idWidth, $count];
	}

	/**
	 * Reads every extent the item location table names, the ones after an item's first
	 * as well: what {@see readItemLocations()} does not model is still where an item's
	 * bytes lie.  The data reference of an item is not looked at, and every extent is
	 * taken to lie in this file, which is the most any of them can name of it.
	 * @param string $payload The `iloc` payload.
	 * @param array<int, true> $without The items whose rows are passed over, by id
	 *   ({@see idKey()}): neither read nor counted, as if the table did not hold them.
	 * @param int &$counted Set to how many extents were counted against the part ceiling:
	 *   of a row that locates an item, those after the first, as
	 *   {@see readFurtherExtents()} counts them, the rows having been counted as the table
	 *   was read ({@see readLocationTable()}); of any other row, every one, since no item
	 *   paid for them.
	 * @param bool $ofItems Whether only the rows that locate items are read: a row of an id
	 *   no entry describes, or one after the first of its id, names nothing, and is then
	 *   neither read nor counted, as the items were not counted for it.
	 * @return ?array<int, array{0: int, 1: int, 2: int, 3: int, 4: bool}> For each extent
	 *   that holds anything: the item id, its construction method, where the extent begins,
	 *   where it ends, and whether it is an item's: of the first row of its id, which is
	 *   the one an item is located by, and of an id an entry describes.  Null where the
	 *   table does not say where everything lies: its extents state no length and so each
	 *   runs to the end of what it lies in, it is cut short, it names a place that is none
	 *   in any file, or it holds more extents than a file of its length is read for.
	 */
	private function readExtents(string $payload, array $without = [], int &$counted = 0, bool $ofItems = false): ?array
	{
		[$offsetSize, $lengthSize, , $indexSize, $rows, , $count] = $this->readLocationTable($payload);
		if ($lengthSize === 0 || count($rows) < $count) {
			return null;
		}
		$described = [];
		foreach ($this->getItems() as $item) {
			$described[self::idKey($item->getId())] = true;
		}
		$step = $indexSize + $offsetSize + $lengthSize;
		$extents = [];
		$counted = 0;
		$located = [];
		foreach ($rows as [$id, $construction, $base, , $extentCount, $pos]) {
			$key = self::idKey($id);
			$isItem = isset($described[$key]) && !isset($located[$key]);
			$located[$key] = true;
			$skipped = isset($without[$key]) || ($ofItems && !$isItem);
			$counted += $skipped ? 0 : ($isItem ? max(0, $extentCount - 1) : $extentCount);
			if ($pos + $extentCount * $step > strlen($payload) || !$this->allowsRows($counted)) {
				return null;
			}
			if ($skipped) {
				continue;
			}
			for ($e = 0; $e < $extentCount; $e++) {
				$pos += $indexSize;
				$offset = $this->readField($payload, $pos, $offsetSize);
				$length = $this->readField($payload, $pos, $lengthSize);
				if (!TBMFFItem::isLocatable($base, $offset, $length)) {
					return null;
				}
				$length = $length === 0 && $isItem && $extentCount === 1 ? ($this->_toEnd[$key] ?? 0) : $length;
				if ($length > 0) {
					$extents[] = [$id, $construction, $base + $offset, $base + $offset + $length, $isItem];
				}
			}
		}
		return $extents;
	}

	/**
	 * Goes through every extent the item location table names, holding none of them: what
	 * a question about where the items lie is answered by.  {@see readExtents()} hands them
	 * all back, and so answers nothing where one item is stored in more of them than the
	 * file may be read for; a picture stored in a box of no known type, or after the last
	 * box, was then taken for what no item names, and went.  Each step moves forward in the
	 * table, so the walk costs what the table holds.
	 * @param string $payload The `iloc` payload.
	 * @param bool $ofItems Whether only the rows that locate items are gone through.
	 * @param array<int, true> $whole The items every row of whose id is gone through all the
	 *   same, by {@see idKey()}.
	 * @return \Generator<int, ?array{0: int, 1: int, 2: int, 3: int, 4: bool}> For each extent
	 *   that holds anything: the item id, its construction method, where it begins, where
	 *   it ends, and whether it is the first of its row, which was counted with it.  Null,
	 *   and nothing after it, where the table does not say where everything lies.
	 */
	private function walkExtents(string $payload, bool $ofItems = true, array $whole = []): \Generator
	{
		[$offsetSize, $lengthSize, , $indexSize, $rows, , $count] = $this->readLocationTable($payload);
		$isWhole = $lengthSize > 0 && count($rows) >= $count;
		$this->getItems();
		$located = [];
		foreach ($isWhole ? $rows : [] as [$id, $construction, $base, , $extentCount, $pos]) {
			$key = self::idKey($id);
			$isItem = isset($this->_byId[$key]) && !isset($located[$key]);
			$located[$key] = true;
			$isWhole = $isWhole && $pos + $extentCount * ($indexSize + $offsetSize + $lengthSize) <= strlen($payload);
			for ($e = 0; $isWhole && $e < $extentCount && ($isItem || !$ofItems || isset($whole[$key])); $e++) {
				$pos += $indexSize;
				$offset = $this->readField($payload, $pos, $offsetSize);
				$length = $this->readField($payload, $pos, $lengthSize);
				$isWhole = TBMFFItem::isLocatable($base, $offset, $length);
				$length = $length === 0 && $isItem && $extentCount === 1 ? ($this->_toEnd[$key] ?? 0) : $length;
				if ($isWhole && $length > 0) {
					yield [$id, $construction, $base + $offset, $base + $offset + $length, $e === 0];
				}
			}
		}
		if (!$isWhole) {
			yield null;
		}
	}

	/**
	 * Joins ranges that touch or overlap.
	 * @template T of array{0: int, 1: int}
	 * @param array<int, T> $ranges Where each begins and ends, and whatever else each holds.
	 * @return array<int, T> The same bytes as ranges that do not touch, in ascending
	 *   order; each holds what else the first of those joined into it held.
	 */
	private static function mergeRanges(array $ranges): array
	{
		usort($ranges, static fn (array $one, array $other): int => $one[0] <=> $other[0]);
		$merged = [];
		$last = -1;
		foreach ($ranges as $range) {
			if ($last >= 0 && $range[0] <= $merged[$last][1]) {
				$merged[$last][1] = max($merged[$last][1], $range[1]);
			} else {
				$merged[++$last] = $range;
			}
		}
		return $merged;
	}

	/**
	 * Finds the first of a list of ranges that ends after a place, by halving.
	 * @param array<int, array{0: int, 1: int}> $merged Ranges that do not touch, in
	 *   ascending order ({@see mergeRanges()}).
	 * @param int $from The place.
	 * @return int Where it is in the list; the length of the list where none does.
	 */
	private static function findRangeAfter(array $merged, int $from): int
	{
		$low = 0;
		$high = count($merged);
		while ($low < $high) {
			$middle = ($low + $high) >> 1;
			if ($merged[$middle][1] <= $from) {
				$low = $middle + 1;
			} else {
				$high = $middle;
			}
		}
		return $low;
	}

	/**
	 * Lists the parts of a span that no range takes in.
	 * @param array<int, array{0: int, 1: int}> $merged Ranges that do not touch, in
	 *   ascending order ({@see mergeRanges()}).
	 * @param int $from Where the span begins.
	 * @param int $to Where it ends.
	 * @return array<int, array{0: int, 1: int}> Where each part begins and ends.
	 */
	private static function findGaps(array $merged, int $from, int $to): array
	{
		$gaps = [];
		for ($low = self::findRangeAfter($merged, $from); $from < $to; $low++) {
			[$start, $end] = $merged[$low] ?? [$to, $to];   // past the last range, the span's own end
			if ($start > $from) {
				$gaps[] = [$from, min($start, $to)];
			}
			$from = max($from, $end);
		}
		return $gaps;
	}

	/**
	 * Joins each item to its location.  An item stored in more than one extent is read from
	 * each in turn, and they are recorded beside the first ({@see TBMFFItem::setFurtherExtents()})
	 * where the table states their lengths: where it does not, each step over them moves
	 * nothing forward, and a table whose fields are all zero bytes wide would cost 65535 of
	 * them an item.  The further extents are counted against the part ceiling, and an item
	 * whose further extents cannot all be recorded -- one of them past the table, or not a
	 * place in any file, or more than the file may hold -- is left unrecorded, as is a
	 * location that is not a place in any file ({@see TBMFFItem::isLocatable()}): the item
	 * reads as having no data rather than as an error, or as the part of its bytes that
	 * the first extent holds.  An item is located by the first row of its id, as a reader
	 * that looks its row up finds it.
	 *
	 * One extent that states a length of none says the item goes on to the end of what it
	 * lies in (ISO/IEC 14496-12, 8.11.3), and that is what a picture is read as and kept by
	 * ({@see findOpenLengths()}): taken as holding nothing, its bytes were media data no item
	 * names, and a scrub zeroed the picture.  An item of any other kind holds nothing then:
	 * it is how this class, and others, write one that was emptied.
	 * @param string $payload The `iloc` payload.
	 * @param array<int, TBMFFItem> $items The items.
	 * @throws TIOException When the table holds more rows than the file may.
	 */
	private function readItemLocations(string $payload, array $items): void
	{
		$byId = [];
		foreach ($items as $item) {
			$byId[self::idKey($item->getId())] = $item;
		}
		$this->_byId = $byId;
		$linked = null;
		[$offsetSize, $lengthSize, $baseOffsetSize, $indexSize, $rows] = $this->readLocationTable($payload);
		$located = [];
		$recorded = 0;
		foreach ($rows as [$id, $construction, $base, $baseField, $extentCount, $pos]) {
			$key = self::idKey($id);
			$isFirst = !isset($located[$key]);
			$located[$key] = true;
			if (!isset($byId[$key]) || !$isFirst || $extentCount === 0) {
				continue;
			}
			$pos += $indexSize;
			$offsetField = $pos;
			$offset = $this->readField($payload, $pos, $offsetSize);
			$lengthField = $pos;
			$length = $this->readField($payload, $pos, $lengthSize);
			$sizes = [$indexSize, $offsetSize, $lengthSize];
			$further = $lengthSize > 0 ? $this->readFurtherExtents($payload, $pos, $base, $extentCount - 1, $sizes, $recorded) : [];
			if ($further === false) {
				// Not read is not holding nothing: the item is named, so a report can say so.
				$this->_pastCeiling[] = [$byId[$key], $this->sumExtentLengths($payload, $pos, $extentCount - 1, $sizes, $length)];
			}
			if (!TBMFFItem::isLocatable($base, $offset, $length) || !is_array($further)) {
				continue;
			}
			if ($length === 0 && $lengthSize > 0 && $extentCount === 1 && $this->isStoredPicture($byId[$key], $linked ??= $this->findPictureItems())) {
				$this->_toEnd[$key] = 0;   // how far it goes on is found once every item is located
			}
			$byId[$key]->setFurtherExtents($further);
			$byId[$key]->setLocation(
				$construction,
				$base,
				$baseField,
				$baseOffsetSize,
				$base + $offset,
				$length,
				$offsetField,
				$offsetSize,
				$lengthField,
				$lengthSize,
				$extentCount === 1,
			);
		}
	}

	/**
	 * Tells whether an item is a picture that is stored in the file: a picture or a part of
	 * one ({@see itemCategory()}), and no carrier, but for one that is another picture as it
	 * is (`iden`), which the format gives no bytes of its own.
	 * @param TBMFFItem $item The item.
	 * @param array<int, true> $linked The items that are parts of a picture ({@see findPictureItems()}).
	 * @return bool Whether it is.
	 */
	private function isStoredPicture(TBMFFItem $item, array $linked): bool
	{
		return $this->itemCategory($item, $linked) === 0 && !in_array($item->getType(), [TBMFFItem::ExifType, 'iden'], true) && !$item->getIsXmp();
	}

	/**
	 * Lists the places a picture can go on to the end of: each top-level box that is no
	 * box of the file's own -- media data, padding, a box of no type the format defines at
	 * the top -- the bytes after the last box, and the item data box.  To the end of the
	 * box and not of the file: what follows the box is no picture data, and judged by what
	 * it is.
	 * @return array<int, array<int, array{0: int, 1: int}>> By the construction method, where
	 *   the payload of each begins and where it ends, in order.
	 */
	private function findOpenPlaces(): array
	{
		$places = [];
		$at = 0;
		foreach ($this->_boxes as $box) {
			$at += $box->getLength();
			$type = $box->getType();
			if (in_array($type, [...self::MediaDataTypes, ...self::PaddingBoxes], true) || !in_array($type, self::KnownBoxes, true)) {
				$places[] = [$at - $box->getPayloadLength(), $at];
			}
		}
		$places[] = [$at, $at + strlen($this->_remainder)];
		$idat = $this->getMetaBox()?->getChild(self::ItemDataBox);
		return [TBMFFItem::FileConstruction => $places, TBMFFItem::IdatConstruction => [[0, (int) $idat?->getPayloadLength()]]];
	}

	/**
	 * Finds how far each picture whose one extent states no length goes on: to the end of
	 * the place it lies in ({@see findOpenPlaces()}), or to where another item begins, whose
	 * bytes are stated and so are not the picture's.  One that begins inside another item
	 * holds nothing, as it is taken to where the table does not say where everything lies.
	 * The table is gone through once for all of them.
	 */
	private function findOpenLengths(): void
	{
		// Where they begin, each place once and in order.
		$begins = [];
		foreach (array_keys($this->_toEnd) as $key) {
			$begins[$this->_byId[$key]->getConstructionMethod()][] = $this->_byId[$key]->getOffset();
		}
		$starts = [];
		foreach ($begins as $construction => $offsets) {
			sort($offsets);
			foreach ($offsets as $i => $offset) {
				if ($offset !== ($offsets[$i - 1] ?? null)) {
					$starts[$construction][] = [$offset, $offset + 1];
				}
			}
		}
		$stops = [];
		$inside = [];
		foreach ($this->walkExtents((string) $this->getMetaBox()?->getChild(self::ItemLocationBox)?->getPayload()) as $extent) {
			if ($extent === null) {
				return;
			}
			[, $construction, $from, $to] = $extent;
			$open = $starts[$construction] ?? [];
			$inside[$construction] ??= [];
			$at = self::findRangeAfter($open, $from);
			$stops[$construction][$at - 1] = min($from, $stops[$construction][$at - 1] ?? $from);
			for ($at = self::findOpenRun($inside[$construction], $at); ($open[$at][0] ?? $to) < $to; $at = self::findOpenRun($inside[$construction], $at + 1)) {
				$inside[$construction][$at] = $at + 1;
			}
		}
		$places = $this->findOpenPlaces();
		foreach (array_keys($this->_toEnd) as $key) {
			$item = $this->_byId[$key];
			$offset = $item->getOffset();
			$construction = $item->getConstructionMethod();
			$at = self::findRangeAfter($starts[$construction], $offset);
			$place = $places[$construction] ?? [];
			[$from, $to] = $place[self::findRangeAfter($place, $offset)] ?? [$offset, $offset];
			$to = min($to, $stops[$construction][$at] ?? $to, $starts[$construction][$at + 1][0] ?? $to);
			$this->_toEnd[$key] = $from > $offset || isset($inside[$construction][$at]) ? 0 : max(0, $to - $offset);
			$item->setLength($this->_toEnd[$key]);
		}
	}

	/**
	 * Reads the extents of an item after its first, each consuming the bytes it is stated
	 * in.
	 * @param string $payload The `iloc` payload.
	 * @param int $pos Where the first of them is stated.
	 * @param int $base The item's base offset.
	 * @param int $count How many there are.
	 * @param array{0: int, 1: int, 2: int} $sizes How many bytes state the index, the offset
	 *   and the length of each.
	 * @param int &$recorded How many have been recorded for the table so far, counted on
	 *   where these are.
	 * @return null|array<int, array{0: int, 1: int, 2: int, 3: int}>|false For each: its
	 *   resolved offset, its length, and where its offset and its length are stated; null
	 *   where one lies past the table or is not a place in any file, and false where they
	 *   would pass the part ceiling, with those recorded before them.
	 */
	private function readFurtherExtents(string $payload, int $pos, int $base, int $count, array $sizes, int &$recorded): array|false|null
	{
		[$indexSize, $offsetSize, $lengthSize] = $sizes;
		if ($pos + $count * ($indexSize + $offsetSize + $lengthSize) > strlen($payload)) {
			return null;
		}
		// Only what is recorded counts: an item past the ceiling is not, and an item after
		// it that the ceiling has room for is read as any other.
		if ($count > 0 && !$this->allowsRows($recorded + $count)) {
			return false;
		}
		$recorded += $count;
		$extents = [];
		for ($e = 0; $e < $count; $e++) {
			$pos += $indexSize;
			$offsetField = $pos;
			$offset = $this->readField($payload, $pos, $offsetSize);
			$lengthField = $pos;
			$length = $this->readField($payload, $pos, $lengthSize);
			if (!TBMFFItem::isLocatable($base, $offset, $length)) {
				return null;
			}
			$extents[] = [$base + $offset, $length, $offsetField, $lengthField];
		}
		return $extents;
	}

	/**
	 * Lists the items that are stored in more extents than the file may be read for and
	 * are not pictures or parts of one: a carrier, or an item of unknown purpose.  A
	 * picture is kept by every scrub, however it is stored.
	 * @return array<int, array{0: TBMFFItem, 1: int}> Each item, with the length its extents state together.
	 */
	private function findItemsPastCeiling(): array
	{
		$this->getItems();
		$linked = $this->_pastCeiling === [] ? [] : $this->findPictureItems();
		return array_values(array_filter(
			$this->_pastCeiling,
			fn (array $entry): bool => $entry[0]->getType() === TBMFFItem::ExifType || $entry[0]->getIsXmp() || $this->itemCategory($entry[0], $linked) !== 0,
		));
	}

	/**
	 * Refuses a scrub of unread carriers of a file that holds items no scrub can take out
	 * ({@see ItemsPastCeiling}), before anything is changed ({@see planItemsPastCeiling()}).
	 * Read as holding nothing, an Exif block stored in forty thousand extents outlived a
	 * full scrub, and no report named it.
	 * @throws TIOException When the file holds such an item and it cannot be taken out.
	 */
	private function refuseItemsPastCeiling(): void
	{
		$this->planItemsPastCeiling();
	}

	/**
	 * Works out whether the items past the part ceiling ({@see ItemsPastCeiling}) can be
	 * taken out, and how, or refuses.  They can be where the file is a still, whose media
	 * data the item location table alone addresses, and where that table, without their
	 * rows, says where every other item lies ({@see readExtents()}), counted as the items
	 * were when they were read -- as a thumbnail is taken out only then
	 * ({@see removeThumbnailItems()}).  Otherwise the bytes that are theirs alone cannot
	 * be told from those of an item that stays.  Where those bytes lie in media data a
	 * lazy read left in its source, they are zeroed by runs held beside it, which are
	 * counted first ({@see walkOwnSpans()}): runs past the ceiling are none of them held,
	 * and the media data they lie in is read whole instead, which the file may hold or the
	 * items are not taken out.
	 * @throws TIOException When the file holds such items and they cannot be taken out.
	 * @return array{0: array<int, true>, 1: string, 2: array<int, array<int, array{0: int, 1: int, 2: TBMFFBox, 3: int}>>, 3: int, 4: array<int, TBMFFBox>}
	 *   The items, by id ({@see idKey()}); the `iloc` payload that locates them; the
	 *   runs of media data that no item left is stored in ({@see readUnnamedRuns()}); how
	 *   many extents of the items left were counted; and the boxes left in the source to
	 *   read whole.  Empty where the file holds no such items.
	 */
	private function planItemsPastCeiling(): array
	{
		$over = $this->findItemsPastCeiling();
		if ($over === []) {
			return [[], '', [], 0, []];
		}
		$ids = array_fill_keys(array_map(static fn (array $entry): int => self::idKey($entry[0]->getId()), $over), true);
		$payload = (string) $this->getMetaBox()?->getChild(self::ItemLocationBox)?->getPayload();
		$kept = 0;
		$unnamed = $this->getIsStill() ? $this->readUnnamedRuns($ids, $kept) : null;
		if ($unnamed === null) {
			throw new TIOException('bmff_item_past_ceiling', $over[0][0]->getType());
		}
		$touched = [];
		$runs = 0;
		$lazy = array_filter(array_merge(...array_values($unnamed)), static fn (array $run): bool => $run[2]->getIsDeferred());
		if ($lazy !== []) {
			// The runs of every box are counted, which is never fewer than those held.
			foreach ($this->walkOwnSpans($payload, $ids, $unnamed, $kept) as $found) {
				foreach ($found as $key => $spans) {
					$touched[$key] = $spans[0][0];
					$runs += count($spans);
				}
			}
		}
		$read = [];
		if (!$this->allowsRows($kept + $runs)) {
			$read = array_values(array_filter($touched, static fn (TBMFFBox $box): bool => $box->getIsDeferred()));
			$bytes = array_sum(array_map(static fn (TBMFFBox $box): int => $box->getPayloadLength(), $read));
			// Read whole, the media data is held with all the file holds already.
			$ceiling = TImageFile::getMaxFileSize();
			if (($ceiling !== null && $this->getHeldSize() + $bytes > $ceiling) || !TImageFile::allowsCost($bytes * TImageFile::BudgetBytesPerFileByte, $this->getHeldSize())) {
				throw new TIOException('bmff_item_past_ceiling_unheld', $over[0][0]->getType());
			}
		}
		return [$ids, $payload, $unnamed, $kept, $read];
	}

	/**
	 * Takes the items past the part ceiling ({@see ItemsPastCeiling}) out of a still, as a
	 * thumbnail is taken out ({@see removeThumbnailItems()}): they go from the tables that
	 * list them, and the `meta` box keeps its length by free space of its own.  The bytes of
	 * their extents that no item left names are zeroed where they lie, and no others: what
	 * lies between their extents is no part of them ({@see walkOwnSpans()}).  Where those
	 * bytes lie in media data left in the source of a lazy read, the runs are written over
	 * it once, together; or the media data is read whole first, where there are more of
	 * them than may be held ({@see planItemsPastCeiling()}).  Once the items are gone,
	 * every item left is read whole, and media data that no item names may come to light,
	 * which their extents had hidden; where the scrub was asked for blocks of unknown
	 * purpose as well, it is zeroed in the same call and counted, so that a second scrub
	 * finds nothing.
	 * @throws TIOException When the items cannot be taken out ({@see planItemsPastCeiling()}).
	 * @return int The number of items removed.
	 */
	private function removeItemsPastCeiling(): int
	{
		[$ids, $payload, $unnamed, $kept, $read] = $this->planItemsPastCeiling();
		foreach ($read as $box) {
			$this->_heldBeside += $box->getPayloadLength() - $box->getPatchedLength();
			$box->setPayload($box->getPayload());
		}
		// Items were read, so there is a `meta` box.
		$meta = $this->getMetaBox();
		$was = self::lengthOf($meta);
		foreach ($meta->getChildren() as $child) {
			match ($child->getType()) {
				self::ItemInfoBox => $this->removeInfoEntries($child, $ids),
				self::ItemLocationBox => $this->removeLocationRows($child, $ids),
				self::ItemReferenceBox => $this->removeReferences($child, $ids),
				self::ItemPropertiesBox => array_map(fn (TBMFFBox $box) => $this->removeAssociations($box, $ids), $child->getChildren()),
				default => null,
			};
		}
		// An entry and a row of extents past the ceiling are gone: more than eight bytes.
		$meta->addChild($this->freeBox($was - self::lengthOf($meta) - self::MinimumBox));
		$this->_items = null;
		$deferred = [];
		foreach ($this->walkOwnSpans($payload, $ids, $unnamed, $kept) as $found) {
			foreach ($found as $key => $spans) {
				if ($spans[0][0]->getIsDeferred()) {
					foreach ($spans as $span) {
						$deferred[$key][] = $span;
					}
				} else {
					$this->zeroSpans([$spans]);
				}
			}
		}
		$this->zeroSpans($deferred);
		if ($this->_scrubTypes & TPrivacyCategory::UnknownBlock) {
			$unnamed = $this->findUnnamedMediaData();
			if ($unnamed !== []) {
				$this->zeroSpans($unnamed);
				$this->_revealed++;
			}
		}
		return count($ids);
	}

	/**
	 * Goes through the bytes of the extents of items that no other item names: each range
	 * of their extents ({@see walkReach()}) against the runs of media data no other item
	 * is stored in, which are worked out once ({@see readUnnamedRuns()}).  A run a range
	 * takes in whole is done, and is passed over by every range after it
	 * ({@see findOpenRun()}), so each run is gone through once however many ranges lie
	 * over it, and a range costs the halving that finds its first run, the runs it is the
	 * first to take in, and the two it may take in part.  The spans are handed on as many
	 * at a time as the part ceiling leaves room for beside the extents of the other items.
	 * @param string $payload The `iloc` payload.
	 * @param array<int, true> $ids The items, by id ({@see idKey()}).
	 * @param array<int, array<int, array{0: int, 1: int, 2: TBMFFBox, 3: int}>> $unnamed By
	 *   construction method, the runs ({@see readUnnamedRuns()}).
	 * @param int $kept How many extents of the other items were counted.
	 * @return \Generator<int, array<int, array<int, array{0: TBMFFBox, 1: int, 2: int}>>>
	 *   For each batch, the spans, by box ({@see zeroSpans()}).
	 */
	private function walkOwnSpans(string $payload, array $ids, array $unnamed, int $kept): \Generator
	{
		$done = [];
		$found = [];
		$count = 0;
		foreach ($this->walkReach($payload, $ids) as [$construction, $start, $stop]) {
			$runs = $unnamed[$construction] ?? [];
			$done[$construction] ??= [];
			for ($at = self::findOpenRun($done[$construction], self::findRangeAfter($runs, $start)); $at < count($runs) && $runs[$at][0] < $stop; $at = self::findOpenRun($done[$construction], $at + 1)) {
				[$from, $to, $box, $begin] = $runs[$at];
				if ($from >= $start && $to <= $stop) {
					$done[$construction][$at] = $at + 1;
				}
				if ($count > 0 && !$this->allowsRows($kept + $count + 1)) {
					yield $found;
					[$found, $count] = [[], 0];
				}
				$from = max($from, $start);
				$found[spl_object_id($box)][] = [$box, $from - $begin, min($to, $stop) - $from];
				$count++;
			}
		}
		yield $found;
	}

	/**
	 * Goes through where the extents of items lie, without recording them: each read where
	 * it is stated, and one that follows on from the one before it, or lies over it, joined
	 * to it.  An extent of no length, or at a place that is none in any file, names nothing.
	 * Nor does a row after the first of its id, which locates no item: what it names is
	 * media data no item names, and goes with that.
	 * @param string $payload The `iloc` payload.
	 * @param array<int, true> $ids The items, by id ({@see idKey()}).
	 * @return \Generator<int, array{0: int, 1: int, 2: int}> For each range of their bytes:
	 *   its construction method, where it begins and where it ends.
	 */
	private function walkReach(string $payload, array $ids): \Generator
	{
		[$offsetSize, $lengthSize, , $indexSize, $rows] = $this->readLocationTable($payload);
		$range = null;
		foreach ($rows as [$id, $construction, $base, , $extentCount, $pos]) {
			if (!isset($ids[self::idKey($id)])) {
				continue;
			}
			unset($ids[self::idKey($id)]);
			// The table was read to its end before ({@see planItemsPastCeiling()}).
			for ($e = 0; $e < $extentCount; $e++) {
				$pos += $indexSize;
				$offset = $this->readField($payload, $pos, $offsetSize);
				$length = $this->readField($payload, $pos, $lengthSize);
				if ($length === 0 || !TBMFFItem::isLocatable($base, $offset, $length)) {
					continue;
				}
				$next = [$construction, $base + $offset, $base + $offset + $length];
				if ($range !== null && $range[0] === $construction && $next[1] <= $range[2] && $next[2] >= $range[1]) {
					$range = [$construction, min($range[1], $next[1]), max($range[2], $next[2])];
					continue;
				}
				if ($range !== null) {
					yield $range;
				}
				$range = $next;
			}
		}
		if ($range !== null) {
			yield $range;
		}
	}

	/**
	 * Adds up the lengths of an item's extents without recording them, each read where it
	 * is stated: what an item that is not read for them says it holds.  The sum stops at
	 * the largest integer.
	 * @param string $payload The `iloc` payload.
	 * @param int $pos Where the second extent is stated.
	 * @param int $count How many follow the first, all of them in the table.
	 * @param array{0: int, 1: int, 2: int} $sizes How many bytes state the index, the offset
	 *   and the length of each.
	 * @param int $total The length of the first.
	 * @return int The lengths together.
	 */
	private function sumExtentLengths(string $payload, int $pos, int $count, array $sizes, int $total): int
	{
		[$indexSize, $offsetSize, $lengthSize] = $sizes;
		for ($e = 0; $e < $count; $e++) {
			$pos += $indexSize + $offsetSize;
			$length = $this->readField($payload, $pos, $lengthSize);
			$total = min(PHP_INT_MAX - $length, $total) + $length;
		}
		return $total;
	}

	/**
	 * Indicates whether any other extent in the item location table overlaps the bytes an
	 * item locates, in any of its extents.  Those bytes are then not the item's alone, and
	 * must be neither reused nor blanked.  Every extent of every row but the item's own that
	 * is located the way the item is -- in the file, or in the item data box -- is compared;
	 * an empty extent overlaps nothing.
	 * @param TBMFFItem $item The item.
	 * @param string $payload The `iloc` payload.
	 * @param array<int, true> &$with Set to the ids of the rows whose extents overlap, for
	 *   a caller that asks; filled as far as the first, where none asks.
	 * @return bool Whether the item's bytes are shared.
	 */
	private function isExtentShared(TBMFFItem $item, string $payload, array &$with = []): bool
	{
		[$offsetSize, $lengthSize, , $indexSize, $rows] = $this->readLocationTable($payload);
		$own = self::mergeRanges(array_map(static fn (array $extent): array => [$extent[0], $extent[0] + $extent[1]], $item->getExtents()));
		$with = [];
		foreach ($rows as [$id, $construction, $base, , $extentCount, $pos]) {
			if ($construction !== $item->getConstructionMethod() || $pos === $item->getOffsetField() - $indexSize) {
				continue;   // the item's own extents begin where its first is stated
			}
			for ($e = 0; $e < $extentCount && $pos < strlen($payload); $e++) {
				$pos += $indexSize;
				$offset = $this->readField($payload, $pos, $offsetSize);
				$length = $this->readField($payload, $pos, $lengthSize);
				$length = $length === 0 && $extentCount === 1 ? ($this->_toEnd[self::idKey($id)] ?? 0) : $length;
				if ($length === 0 || !TBMFFItem::isLocatable($base, $offset, $length)) {
					continue;   // one that locates nothing
				}
				[$from, $to] = $own[self::findRangeAfter($own, $base + $offset)] ?? [0, 0];
				if ($from < $base + $offset + $length && $from < $to) {
					$with[self::idKey($id)] = true;
					break;
				}
			}
		}
		return $with !== [];
	}

	/**
	 * Tells whether any of some items is one a scrub reads and cleans as a carrier of its
	 * own: an Exif block, an XMP packet or a record of content credentials.  The bytes such
	 * an item is stored in are its own to keep or to clean, whoever else names them.
	 * @param array<int, true> $ids The items, by id.
	 * @return bool Whether one is.
	 */
	private function isCarrierAmong(array $ids): bool
	{
		foreach ($this->getItems() as $item) {
			$type = $item->getType();
			if (isset($ids[self::idKey($item->getId())]) && ($type === TBMFFItem::ExifType || $item->getIsXmpTyped() || in_array($type, self::CredentialsItemTypes, true))) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Tells whether an item is stored elsewhere than by its place in this file: its data
	 * reference names another file, or counts it from the identifier of a media data box
	 * ({@see IdentifiedMediaDataBox}).  A write that kept the reference put the new bytes
	 * where no reader of it looks, and left the old ones.  A reference that is not there
	 * says nothing.
	 * @param TBMFFItem $item The item.
	 * @return bool Whether it is.
	 */
	private function isStoredElsewhere(TBMFFItem $item): bool
	{
		$meta = $this->getMetaBox();
		$index = $item->readDataReference((string) $meta?->getChild(self::ItemLocationBox)?->getPayload());
		$references = $index === 0 ? '' : (string) $meta?->getChild('dinf')?->getChild(self::DataReferenceBox)?->getPayload();
		foreach (static::BoxClass::scan($references, min(8, strlen($references))) as [$type, , $at]) {
			if (--$index === 0) {
				return $type === self::IdentifiedReference || (self::numberIn($references, $at, 4) & 1) === 0;
			}
		}
		return false;
	}

	/**
	 * Ends an Exif item where a picture it runs into begins, where what lies ahead of that is
	 * the whole of its block: read without the rest it is the same, but for bytes that none
	 * of its fields own.  Those are the picture's, and were zeroed with the item's.  An item
	 * that begins in a picture, is stored in more than one extent, or holds something of its
	 * block in the picture stays as it is.  What the item holds and no other item does is
	 * zeroed first, since nothing names what lies behind the picture once the item is shorter.
	 * @param TBMFFItem $item The item, which a scrub is about to write.
	 * @throws TIOException When those bytes lie where they cannot be zeroed.
	 */
	private function endAheadOfPicture(TBMFFItem $item): void
	{
		$with = [];
		$item = $this->findCurrentItem($item);
		$extents = $item?->getExtents() ?? [];
		$iloc = $this->getMetaBox()?->getChild(self::ItemLocationBox);
		if ($item?->getType() !== TBMFFItem::ExifType || count($extents) !== 1 || !$this->isExtentShared($item, (string) $iloc?->getPayload(), $with)) {
			return;
		}
		[$from, $length] = $extents[0];
		$ahead = $length;
		$linked = $this->findPictureItems();
		foreach (array_intersect_key($this->_byId, $with) as $other) {
			foreach ($this->isStoredPicture($other, $linked) ? $other->getExtents() : [] as [$at, $size]) {
				$ahead = $at < $from + $length && $at + $size > $from ? max(0, min($ahead, $at - $from)) : $ahead;
			}
		}
		$layout = null;
		$data = $ahead > 0 && $ahead < $length && $this->allowsOpeningItem($item) ? (string) $this->readItemData($item, $layout) : '';
		$block = $data === '' ? null : $this->parseExifItem($data)?->toBinary();
		if ($block !== null && $block === $this->parseExifItem(substr($data, 0, $ahead))?->toBinary()) {
			$this->zeroSpans($this->findOwnBytes($item));
			$iloc?->setPayload($item->writeLocation($iloc->getPayload(), $from, $ahead));
		}
	}

	/**
	 * Tells whether an item that is cleaned may be written over bytes it shares with
	 * others.  A carrier may, but where one of the others is a carrier of its own: what
	 * they share is that one's to keep or to clean.  A picture may not, but where each of
	 * the others is a JPEG file of the very same bytes, which is then cleaned with it: a
	 * picture stored inside another, as the thumbnail of its Exif block is, was written over
	 * by the shorter file and gone.
	 * @param TBMFFItem $item The item.
	 * @param array<int, true> $with The items it shares bytes with, by id.
	 * @return bool Whether it may.
	 */
	private function mayOverwrite(TBMFFItem $item, array $with): bool
	{
		if ($item->getType() !== self::JpegItemType) {
			return !$this->isCarrierAmong($with);
		}
		foreach (array_keys($with) as $key) {
			$other = $this->_byId[$key] ?? $item;   // a row no item is described by names nothing
			if ($other->getType() !== self::JpegItemType || $other->getExtents() !== $item->getExtents()) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Finds the media data box whose payload wholly holds a range of the file.
	 * @param array<int, array{0: int, 1: int, 2: TBMFFBox}> $media Where the media data
	 *   boxes lie ({@see findMediaData()}).
	 * @param int $from Where the range begins.
	 * @param int $to Where it ends.
	 * @return ?array{0: TBMFFBox, 1: int} The box and where in its payload the range begins;
	 *   null when the range is empty or does not lie inside one such box.
	 */
	private function findRangeHome(array $media, int $from, int $to): ?array
	{
		// The last box that begins at or before the bytes, by halving: a file may hold as
		// many boxes as items, and looking at each for each is the square of them.
		$low = 0;
		$high = count($media) - 1;
		$found = null;
		while ($low <= $high) {
			$middle = ($low + $high) >> 1;
			if ($media[$middle][0] <= $from) {
				$found = $middle;
				$low = $middle + 1;
			} else {
				$high = $middle - 1;
			}
		}
		if ($found === null || $to <= $from || $to > $media[$found][1]) {
			return null;
		}
		return [$media[$found][2], $from - $media[$found][0]];
	}

	/**
	 * Lists where the payload of each top-level media data box lies in the file as it
	 * would be written.  A box's length is the sum of its parts, so nothing is composed.
	 * @param int $end Set to where the last box of the file ends, for a caller that asks.
	 * @param array<int, true> $storage Other boxes to list with them, by object id: the
	 *   ones an item is stored in ({@see findStorageBoxes()}).
	 * @return array<int, array{0: int, 1: int, 2: TBMFFBox}> For each, in file order: where
	 *   its payload begins, where it ends, and the box.
	 */
	private function findMediaData(int &$end = 0, array $storage = []): array
	{
		$media = [];
		$end = 0;
		$types = $this->countsFromIdentifier() ? [self::MediaDataBox] : self::MediaDataTypes;
		foreach ($this->_boxes as $box) {
			$whole = $box->getLength();
			if (in_array($box->getType(), $types, true) || isset($storage[spl_object_id($box)])) {
				$media[] = [$end + $whole - $box->getPayloadLength(), $end + $whole, $box];
			}
			$end += $whole;
		}
		return $media;
	}

	/**
	 * Finds the top-level boxes that are free space a box may be written into, or that may
	 * change their length: none an item is stored in ({@see findStorageBoxes()}), and, where
	 * the item location table does not say where everything lies, none that holds anything.
	 * @return array<int, true> The boxes, by object id.
	 */
	private function findFreeSpace(): array
	{
		$isKnown = true;
		$storage = $this->findStorageBoxes($isKnown);
		$free = [];
		foreach ($this->_boxes as $box) {
			if (in_array($box->getType(), [self::FreeBox, self::SkipBox], true) && !isset($storage[spl_object_id($box)]) && ($isKnown || !$box->holdsData(0, $box->getPayloadLength()))) {
				$free[spl_object_id($box)] = true;
			}
		}
		return $free;
	}

	/**
	 * Finds the top-level boxes an item is stored in that are no box of the file's own:
	 * one of no type the format defines at the top of the file, padding, and a `uuid` box
	 * that does not hold the packet.  Each is where the item is stored, as a media data
	 * box is: it is not removed as a box of unknown purpose, or zeroed as padding that
	 * holds data, which took the item with it, but emptied of what no item names
	 * ({@see findUnnamedMediaData()}) -- and an item's bytes in it are written over and
	 * zeroed where they lie, as in a media data box.  Zeros read as such a box, and the
	 * picture stored after them was lost to a scrub of everything; so were the bytes that
	 * zeroing what came before the picture made a box of.  A box that holds boxes is
	 * judged as what it is.
	 * @param bool $isKnown Set to whether the table says where everything lies, for a caller
	 *   that must know that a box it was not told of is none.
	 * @return array<int, true> The boxes, by object id; none where the item location table
	 *   does not say where everything lies.
	 */
	private function findStorageBoxes(bool &$isKnown = true): array
	{
		$isKnown = true;
		// Every scrub asks, many times over, and a length is the box composed: the boxes
		// that could be such a place, and the items stored in the file, are found first, and
		// where either is none, nothing is measured.
		$loose = [];
		foreach ($this->_boxes as $index => $box) {
			$type = $box->getType();
			if (($type === TBMFFBox::UuidBox ? $box->getUserType() !== self::XmpUuid : (in_array($type, self::PaddingBoxes, true) || !in_array($type, self::KnownBoxes, true))) && !$box->getIsContainer()) {
				$loose[$index] = true;
			}
		}
		$iloc = $loose === [] ? null : $this->getBox(self::MetaBox)?->getChild(self::ItemLocationBox);
		$found = [];
		$places = [];
		$done = [];
		$at = 0;
		// A row that locates no item names nothing, and is not gone through ({@see walkExtents()}).
		foreach ($iloc === null ? [] : $this->walkExtents($iloc->getPayload()) as $extent) {
			if ($extent === null) {
				$isKnown = false;
				return [];
			}
			[, $construction, $from, $to] = $extent;
			if ($construction !== TBMFFItem::FileConstruction) {
				continue;
			}
			foreach ($places === [] ? $this->_boxes : [] as $box) {
				$places[] = [$at, $at += $box->getLength()];
			}
			// A box is come to once, however many extents lie over it.
			for ($i = self::findOpenRun($done, self::findRangeAfter($places, $from)); $i < count($places) && $places[$i][0] < $to; $i = self::findOpenRun($done, $i + 1)) {
				$done[$i] = $i + 1;
				if (isset($loose[$i])) {
					$found[spl_object_id($this->_boxes[$i])] = true;
				}
			}
		}
		return $found;
	}

	/**
	 * Empties items in one pass over the file: the bytes that are theirs alone are zeroed
	 * where they lie, and the length of each is written as none.  Bytes an item that stays
	 * is stored in too are left: they are that item's, to be kept or cleaned as what it
	 * is -- zeroed with an item beside it that did not read, a packet was left as text
	 * that no longer parsed, and nothing after cleaned it.
	 * @param TBMFFItem[] $items The items, each holding bytes.  One stored in more than one
	 *   extent has the length of each written as none.
	 * @throws TIOException When the location table does not say where every item
	 *   lies, or an item's bytes are held by no media data box and do not follow the last
	 *   box.
	 */
	private function blankItems(array $items): void
	{
		$meta = $this->getMetaBox();
		$iloc = $meta?->getChild(self::ItemLocationBox);
		$table = (string) $iloc?->getPayload();
		if ($items === []) {
			return;
		}
		// Each holds bytes, so its extents are recorded, and the table states their lengths.
		$ids = [];
		foreach ($items as $item) {
			$ids[self::idKey($item->getId())] = true;
		}
		// Found before anything is changed, so that a refusal leaves the file as it was.
		$spans = $this->findOwnSpans($table, $ids, $meta?->getChild(self::ItemDataBox));
		if ($spans === null) {
			throw new TIOException('bmff_items_unlocated');
		}
		foreach ($items as $item) {
			$item->writeLocationInto($table, $item->getOffset(), 0);
		}
		$this->zeroSpans($spans);
		$iloc?->setPayload($table);
	}

	/**
	 * Writes zeros over spans of the payloads of boxes.  Each box is written once: its
	 * payload between the spans, and zeros in them, so it keeps its length.  A payload left
	 * in the source of a lazy read is not read: the zeros are held beside it
	 * ({@see TBMFFBox::patchPayload()}).
	 * Spans that name no box lie in the bytes after the last box, which are zeroed where
	 * they lie as well.
	 * @param array<int, array<int, array{0: ?TBMFFBox, 1: int, 2: int}>> $spans By box, the
	 *   spans in it: the box, where the span begins in its payload, and its length; or no
	 *   box, and where the span begins after the last box.
	 */
	private function zeroSpans(array $spans): void
	{
		foreach ($spans as $held) {
			// Two items may name the same bytes: the runs may overlap, and are zeros either way.
			$runs = array_map(static fn (array $span): array => [$span[1], $span[2]], $held);
			if ($held[0][0] === null) {
				$this->patchRemainder($runs);
			} else {
				// Zeros written over bytes held beside the source take their place.
				$was = $held[0][0]->getPatchedLength();
				$held[0][0]->patchPayload($runs);
				$this->_heldBeside += $held[0][0]->getPatchedLength() - $was;
			}
		}
	}

	/**
	 * Writes over runs of the bytes after the last box, which keep their length.  Where it
	 * writes zeros, eight of them are no box ({@see TBMFFBox::ZeroType}), and fewer, with
	 * what follows them, are bytes that are no box or a box an item is stored in
	 * ({@see findStorageBoxes()}): either way the item's bytes stay where they are and
	 * are the item's, and nothing is left there that a scrub would find again.
	 * @param array<int, array{0: int, 1: int|string}> $runs Where each run begins, counted from
	 *   the first byte after the last box, and its bytes or how many zeros; of two that
	 *   overlap, the one that begins first is written.
	 */
	private function patchRemainder(array $runs): void
	{
		usort($runs, static fn (array $one, array $other): int => $one[0] <=> $other[0]);
		$length = strlen($this->_remainder);
		$parts = [];
		$at = 0;
		foreach ($runs as [$from, $bytes]) {
			$to = min($length, $from + (is_int($bytes) ? $bytes : strlen($bytes)));
			$start = max($at, $from);
			if ($to > $start) {
				$parts[] = substr($this->_remainder, $at, $start - $at);
				$parts[] = is_int($bytes) ? str_repeat("\0", $to - $start) : substr($bytes, $start - $from, $to - $start);
				$at = $to;
			}
		}
		$parts[] = substr($this->_remainder, $at);
		$this->_remainder = implode('', $parts);
	}


	//
	// ─── Thumbnails, and media data no item names ────────────────────────────
	//

	/**
	 * Reads the item references of a box: each says that one item has to do with others,
	 * and its type says what.
	 * @param ?TBMFFBox $iref The `iref` box, or null for a file with none.
	 * @throws TIOException When the references name more items than the file may hold.
	 * @return array<int, array{0: TBMFFBox, 1: int, 2: int[], 3: int, 4: string}> For each
	 *   reference: its box, the item it is from, the items it names, how many bytes state
	 *   an item id, and what the box holds after the last of them.
	 */
	private function readReferences(?TBMFFBox $iref): array
	{
		if ($iref === null) {
			return [];
		}
		$width = ord(($iref->getFullBoxHeader() . "\0")[0]) >= 1 ? 4 : 2;   // version 1 widens the ids
		$references = [];
		$named = 0;
		foreach ($iref->getChildren() as $box) {
			$payload = $box->getPayload();
			$pos = 0;
			$from = $this->readField($payload, $pos, $width);
			$count = $this->readField($payload, $pos, 2);
			$to = [];
			for ($i = 0; $i < $count && $pos < strlen($payload); $i++) {
				$this->assertRows(++$named);
				$to[] = $this->readField($payload, $pos, $width);
			}
			$references[] = [$box, $from, $to, $width, (string) substr($payload, $pos)];
		}
		return $references;
	}

	/**
	 * Finds the items that are thumbnails: each one a `thmb` reference says is a small
	 * copy of another, and with it whatever refers to thumbnails and to nothing else --
	 * the alpha plane of one, an Exif block that describes one.  The primary item is
	 * never one, nor is an item that has a thumbnail of its own, nor one that a picture
	 * which stays is made of ({@see NeedingReferences}): a tile of a grid that the file also
	 * says is its thumbnail is the picture, and shows nothing the picture does not.
	 * @return int[] The item ids.
	 */
	protected function findThumbnailItems(): array
	{
		// Every table is keyed by {@see idKey()}, and the thumbnails' by the id they are of.
		$thumbnails = [];
		$pictures = [self::idKey((int) $this->getPrimaryItemId()) => true];
		$pending = [];
		$referrers = [];
		$needs = [];
		foreach ($this->readReferences($this->getMetaBox()?->getChild(self::ItemReferenceBox)) as [$box, $from, $to]) {
			$key = self::idKey($from);
			if (in_array($box->getType(), self::NeedingReferences, true)) {
				$needs[$key][] = $to;
			}
			if ($box->getType() === self::ThumbnailReference) {
				$thumbnails[$key] = $from;
				foreach ($to as $id) {
					$pictures[self::idKey($id)] = true;
				}
			}
			$pending[$key] = ($pending[$key] ?? 0) + count($to);
			foreach ($to as $id) {
				$referrers[self::idKey($id)][] = $from;
			}
		}
		$thumbnails = array_diff_key($thumbnails, $pictures);
		$named = $thumbnails;
		// Each item is come to once for every reference it makes: the last of them that
		// leads to a thumbnail is what says the item refers to nothing else.
		$queue = array_values($thumbnails);
		while ($queue !== []) {
			foreach ($referrers[self::idKey(array_pop($queue))] ?? [] as $from) {
				$key = self::idKey($from);
				if (--$pending[$key] === 0 && !isset($pictures[$key])) {
					$thumbnails[$key] = $from;
					$queue[] = $from;
				}
			}
		}
		// What an item that stays is made of stays, with what that is made of in turn, and
		// with whatever went only because it describes one of those.  An item leaves the
		// list once, and its references are gone through as it does.
		$queue = array_merge([], ...array_merge([], ...array_values(array_diff_key($needs, $thumbnails))));
		while ($queue !== []) {
			$key = self::idKey(array_pop($queue));
			if (!isset($thumbnails[$key])) {
				continue;
			}
			$id = $thumbnails[$key];
			unset($thumbnails[$key]);
			array_push($queue, ...array_merge([], ...$needs[$key] ?? []));
			foreach ($referrers[self::idKey($id)] ?? [] as $from) {
				if (!isset($named[self::idKey($from)])) {
					$queue[] = $from;
				}
			}
		}
		return array_values($thumbnails);
	}

	/**
	 * Removes the thumbnails of the pictures ({@see findThumbnailItems()}): a small copy
	 * of the image, which may show what a crop or a redaction took out of it.  Their
	 * bytes are zeroed where they lie, apart from any that an item that stays is stored
	 * in too, and the items go from the tables that list them -- the entries that
	 * describe them, their locations, the references to and from them and their
	 * properties' associations -- so that no reader looks for a picture that is no longer
	 * there.  The `meta` box keeps its length by free space of its own, and nothing in
	 * the file moves.
	 * @throws TIOException When the location table does not say where every item lies,
	 *   or a thumbnail's bytes are held by no media data box.
	 * @return int The number of items removed.
	 */
	protected function removeThumbnailItems(): int
	{
		$meta = $this->getMetaBox();
		$ids = array_fill_keys(array_map([self::class, 'idKey'], $this->findThumbnailItems()), true);
		if ($meta === null || $ids === []) {
			return 0;
		}
		$was = self::lengthOf($meta);
		$table = (string) $meta->getChild(self::ItemLocationBox)?->getPayload();
		$spans = $table === '' ? [] : $this->findOwnSpans($table, $ids, $meta->getChild(self::ItemDataBox), true);
		if ($spans === null) {
			throw new TIOException('bmff_thumbnail_unlocated');
		}
		$this->zeroSpans($spans);
		foreach ($meta->getChildren() as $child) {
			match ($child->getType()) {
				self::ItemInfoBox => $this->removeInfoEntries($child, $ids),
				self::ItemLocationBox => $this->removeLocationRows($child, $ids),
				self::ItemReferenceBox => $this->removeReferences($child, $ids),
				self::ItemPropertiesBox => array_map(fn (TBMFFBox $box) => $this->removeAssociations($box, $ids), $child->getChildren()),
				default => null,
			};
		}
		// A reference that made an item a thumbnail is gone, so there are eight bytes to
		// make a box of.
		$meta->addChild($this->freeBox($was - self::lengthOf($meta) - self::MinimumBox));
		$this->_items = null;
		return count($ids);
	}

	/**
	 * Finds the bytes that are items' own: what their extents name and no extent of any
	 * other item does.  The table is gone through twice, for theirs and then for those of
	 * other items that lie over them, and no other is held: an item stored in more extents
	 * than the file may be read for keeps its bytes from these like any other.
	 * @param string $table The `iloc` payload.
	 * @param array<int, true> $ids The items, by id.
	 * @param ?TBMFFBox $idat The item data box, or null for a file with none.
	 * @param bool $isWhole Whether the items leave the table with every row of their ids, and
	 *   what the later rows name goes with them.  Of an item that is only emptied, a later
	 *   row locates nothing, and what it names is media data no item names.
	 * @throws TIOException When bytes in the file are held by no media data box and
	 *   do not follow the last box.
	 * @return ?array<int, array<int, array{0: ?TBMFFBox, 1: int, 2: int}>> The spans, by box
	 *   ({@see zeroSpans()}); those after the last box under none.  Null where the table does
	 *   not say where every item lies, or the extents that have to be held for this are more
	 *   than the file may be read for.
	 */
	private function findOwnSpans(string $table, array $ids, ?TBMFFBox $idat, bool $isWhole = false): ?array
	{
		$theirs = [];
		$others = [];
		$counted = 0;
		foreach ($this->walkExtents($table, whole: $isWhole ? $ids : []) as $extent) {
			if ($extent === null) {
				return null;
			}
			[$id, $construction, $from, $to, $isFirst] = $extent;
			if (isset($ids[self::idKey($id)])) {
				$theirs[$construction][] = [$from, $to];
				$counted += $isFirst ? 0 : 1;
			}
			if (!$this->allowsRows($counted)) {
				return null;
			}
		}
		$theirs = array_map([self::class, 'mergeRanges'], $theirs);
		foreach ($this->walkExtents($table) as [$id, $construction, $from, $to, $isFirst]) {
			$near = $theirs[$construction] ?? [];
			if (isset($ids[self::idKey($id)]) || ($near[self::findRangeAfter($near, $from)][0] ?? PHP_INT_MAX) >= $to) {
				continue;
			}
			// One that follows on from the one before it is joined to it, and is none more.
			$last = count($others[$construction] ?? []) - 1;
			if ($last >= 0 && $from <= $others[$construction][$last][1] && $to >= $others[$construction][$last][0]) {
				$others[$construction][$last] = [min($from, $others[$construction][$last][0]), max($to, $others[$construction][$last][1])];
				continue;
			}
			$others[$construction][] = [$from, $to];
			$counted += $isFirst ? 0 : 1;
			if (!$this->allowsRows($counted)) {
				return null;
			}
		}
		$last = 0;
		$media = $this->findMediaData($last, $this->findStorageBoxes());
		$spans = [];
		foreach ($theirs as $construction => $ranges) {
			$kept = self::mergeRanges($others[$construction] ?? []);
			foreach ($ranges as [$begin, $end]) {
				foreach (self::findGaps($kept, $begin, $end) as [$from, $to]) {
					if ($construction === TBMFFItem::FileConstruction) {
						// What lies after the last box is no box's: zeroed where it lies.
						if ($to > $last) {
							$spans[0][] = [null, max(0, $from - $last), $to - max($from, $last)];
							$to = max($from, $last);
						}
						$home = $from < $to ? $this->findRangeHome($media, $from, $to) : [null];
						if ($home === null) {
							throw new TIOException('bmff_thumbnail_bytes_stay');
						}
						if ($home[0] !== null) {
							$spans[spl_object_id($home[0])][] = [$home[0], $home[1], $to - $from];
						}
					} elseif ($construction === TBMFFItem::IdatConstruction && $idat !== null) {
						// In the item data box: zeroed as far as the box goes.
						$spans[spl_object_id($idat)][] = [$idat, $from, min($to - $from, max(0, strlen($idat->getPayload()) - $from))];
					}
				}
			}
		}
		return $spans;
	}

	/**
	 * Cuts rows out of a table and lowers the count it states by as many.
	 * @param string $bytes The table.
	 * @param array<int, array{0: int, 1: int}> $spans Where each row begins and ends, in
	 *   ascending order.
	 * @param int $countAt Where the count is stated.
	 * @param int $countWidth How many bytes state it.
	 * @return string The table without the rows; as it was, given none.
	 */
	private function cutRows(string $bytes, array $spans, int $countAt, int $countWidth): string
	{
		if ($spans === []) {
			return $bytes;
		}
		$at = $countAt;
		$count = $this->readField($bytes, $at, $countWidth);
		$parts = [substr($bytes, 0, $countAt), substr(pack('J', max(0, $count - count($spans))), -$countWidth)];
		foreach ($spans as [$from, $to]) {
			$parts[] = substr($bytes, $at, $from - $at);
			$at = $to;
		}
		$parts[] = substr($bytes, $at);
		return implode('', $parts);
	}

	/**
	 * Removes the entries that describe items from an `iinf` box.
	 * @param TBMFFBox $iinf The box.
	 * @param array<int, true> $ids The items, by id.
	 */
	private function removeInfoEntries(TBMFFBox $iinf, array $ids): void
	{
		$payload = $iinf->getPayload();
		$spans = [];
		foreach ($this->walkInfoEntries($payload) as [$at, , $end, $entry]) {
			if ($entry !== null && isset($ids[self::idKey($entry[0])])) {
				$spans[] = [$at, $end];
			}
		}
		$iinf->setPayload($this->cutRows($payload, $spans, 4, ord($payload[0] ?? "\0") === 0 ? 2 : 4));
	}

	/**
	 * Removes the rows that locate items from an `iloc` box.
	 * @param TBMFFBox $iloc The box.
	 * @param array<int, true> $ids The items, by id.
	 */
	private function removeLocationRows(TBMFFBox $iloc, array $ids): void
	{
		$payload = $iloc->getPayload();
		[$offsetSize, $lengthSize, , $indexSize, $rows, $countWidth] = $this->readLocationTable($payload);
		$spans = [];
		foreach ($rows as [$id, , , , $extentCount, $pos, $start]) {
			if (isset($ids[self::idKey($id)])) {
				$spans[] = [$start, $pos + $extentCount * ($indexSize + $offsetSize + $lengthSize)];
			}
		}
		$iloc->setPayload($this->cutRows($payload, $spans, 6, $countWidth));
	}

	/**
	 * Removes the references from items, and the items from the references of others: a
	 * reference left naming nothing goes whole.
	 * @param TBMFFBox $iref The `iref` box.
	 * @param array<int, true> $ids The items, by id.
	 */
	private function removeReferences(TBMFFBox $iref, array $ids): void
	{
		$kept = [];
		foreach ($this->readReferences($iref) as [$box, $from, $to, $width, $rest]) {
			$left = array_values(array_filter($to, static fn (int $id): bool => !isset($ids[self::idKey($id)])));
			if (isset($ids[self::idKey($from)]) || ($left === [] && $to !== [])) {
				continue;
			}
			if (count($left) < count($to)) {
				$named = array_map(static fn (int $id): string => substr(pack('J', $id), -$width), $left);
				$box->setPayload(substr(pack('J', $from), -$width) . pack('n', count($left)) . implode('', $named) . $rest);
			}
			$kept[] = $box;
		}
		$iref->setChildren($kept);
	}

	/**
	 * Removes the associations of items with properties from an `ipma` box; any other
	 * box is left as it is.  The properties themselves stay, so none is numbered again.
	 * @param TBMFFBox $ipma The box.
	 * @param array<int, true> $ids The items, by id.
	 */
	private function removeAssociations(TBMFFBox $ipma, array $ids): void
	{
		if ($ipma->getType() !== self::ItemPropertyAssociationBox) {
			return;
		}
		$payload = $ipma->getPayload();
		$idWidth = ord($payload[0] ?? "\0") < 1 ? 2 : 4;
		$step = (ord($payload[3] ?? "\0") & 1) + 1;   // an index is seven bits or fifteen
		$pos = 4;
		$count = $this->readField($payload, $pos, 4);
		$spans = [];
		for ($i = 0; $i < $count && $pos < strlen($payload); $i++) {
			$start = $pos;
			$id = $this->readField($payload, $pos, $idWidth);
			$total = $this->readField($payload, $pos, 1);
			$pos += $total * $step;
			if (isset($ids[self::idKey($id)])) {
				$spans[] = [$start, $pos];
			}
		}
		$ipma->setPayload($this->cutRows($payload, $spans, 4, 4));
	}

	/**
	 * Finds the bytes of the media data boxes of a still, and of the item data box, that
	 * no item is stored in and that hold something: what an editor left when it gave an
	 * item new bytes elsewhere, or anything put there.  In a still the item location table
	 * is every reference there is to the media data boxes, so what it does not name is no
	 * part of any picture; a file with a movie in it is addressed by the movie's tables
	 * too, which this class reads for the samples of a track it takes out and for nothing
	 * else ({@see walkChunks()}), and nothing is said of its media data.  The
	 * item data box is addressed by the table alone in any file, and so is a box that is
	 * none of the file's own and that an item is stored in ({@see findStorageBoxes()}):
	 * it would otherwise be removed whole, in a movie as in a still.  Of media data under
	 * an identifier nothing is found here: what no item names there is reported and kept
	 * ({@see findUnnamedIdentified()}).  A row of the table that
	 * locates no item -- of an id no entry describes, or one after the first of its id --
	 * names nothing.  Nothing is said of a file whose table does not say where everything
	 * lies ({@see readExtents()}), nor of one with no `meta` box at its top.
	 * @return array<int, array<int, array{0: TBMFFBox, 1: int, 2: int}>> The spans, by box
	 *   ({@see zeroSpans()}).
	 */
	protected function findUnnamedMediaData(): array
	{
		$found = [];
		foreach ($this->readUnnamedRuns() ?? [] as $runs) {
			foreach ($runs as [$from, $to, $box, $begin]) {
				// Media data left in the source of a lazy read is looked through there, a
				// block at a time.
				if ($box->getType() !== self::IdentifiedMediaDataBox && $box->holdsData($from - $begin, $to - $from)) {
					$found[spl_object_id($box)][] = [$box, $from - $begin, $to - $from];
				}
			}
		}
		return $found;
	}

	/**
	 * Works out where the places media data lies that the table addresses hold bytes no
	 * item is stored in: what {@see findUnnamedMediaData()} looks through, and what the
	 * bytes of an item that is taken out are zeroed in ({@see walkOwnSpans()}).  The
	 * ranges the items are stored in are joined and each place is gone through once,
	 * finding the first of them by halving, so the whole costs what both lists hold.
	 * @param array<int, true> $without Items whose rows are passed over ({@see readExtents()}).
	 * @param int &$counted Set to how many extents were counted against the part ceiling
	 *   ({@see readExtents()}), of the rows that locate items alone: a row that locates
	 *   none names nothing.
	 * @return ?array<int, array<int, array{0: int, 1: int, 2: TBMFFBox, 3: int}>> By
	 *   construction method, in order and apart, where each run of such bytes begins and
	 *   ends, the box it lies in and where that box's payload begins.  Null where nothing
	 *   is to be said.
	 */
	private function readUnnamedRuns(array $without = [], int &$counted = 0): ?array
	{
		$named = [TBMFFItem::FileConstruction => [], TBMFFItem::IdatConstruction => []];
		$meta = $this->getBox(self::MetaBox);
		$iloc = $meta?->getChild(self::ItemLocationBox);
		$extents = $iloc === null ? [] : $this->readExtents($iloc->getPayload(), $without, $counted, true);
		if ($meta === null || $extents === null) {
			return null;
		}
		foreach ($extents as [, $construction, $from, $to]) {
			$named[$construction][] = [$from, $to];
		}
		$named = array_map([self::class, 'mergeRanges'], $named);
		$places = [];
		$isStill = $this->getIsStill();
		$last = 0;
		foreach ($this->findMediaData($last, $this->findStorageBoxes()) as [$begin, $end, $box]) {
			if ($isStill || $box->getType() !== self::MediaDataBox) {
				$places[TBMFFItem::FileConstruction][] = [$begin, $end, $box];
			}
		}
		$idat = $meta->getChild(self::ItemDataBox);
		if ($idat !== null) {
			$places[TBMFFItem::IdatConstruction][] = [0, $idat->getPayloadLength(), $idat];
		}
		$runs = [];
		foreach ($places as $construction => $list) {
			foreach ($list as [$begin, $end, $box]) {
				foreach (self::findGaps($named[$construction], $begin, $end) as [$from, $to]) {
					$runs[$construction][] = [$from, $to, $box, $begin];
				}
			}
		}
		return $runs;
	}

	/**
	 * Finds the first of a list of runs at or after a place that has not been passed over
	 * as done, shortening the way there for the next to ask.
	 * @param array<int, int> &$next For each run that is done, the place in the list to
	 *   look from instead.
	 * @param int $at The place in the list.
	 * @return int The first run from there that is not done.
	 */
	private static function findOpenRun(array &$next, int $at): int
	{
		$open = $at;
		while (isset($next[$open])) {
			$open = $next[$open];
		}
		while ($at !== $open) {
			$following = $next[$at];
			$next[$at] = $open;
			$at = $following;
		}
		return $open;
	}

	//
	// ─── The tracks of a movie that are no pictures and no sound ─────────────
	//

	/**
	 * Lists the tracks of the movie, each with what it is to a scrub
	 * ({@see trackCategory()}).  A track that names no handler is judged by how it
	 * describes its samples, and one that does neither has no media, and so no samples to
	 * be anything: it is not listed, and its boxes are judged where they lie.  The list
	 * of positions a dashcam keeps in the movie box ({@see GpsListBox}) is listed as a
	 * track too, of {@see TPrivacyCategory::Location}, which goes with the blocks it names
	 * ({@see readGpsList()}).
	 * @return array<int, array{0: TBMFFBox, 1: int, 2: int, 3: null|array<int, ?array{0: int, 1: int}>|TBMFFBox, 4: bool}>
	 *   For each track, in the order they lie: its box, its id, the {@see TPrivacyCategory}
	 *   flag that removes it or none for one that is kept, its sample table or the runs
	 *   of the file it names ({@see walkRanges()}), and whether it says that media of it
	 *   lies in another file.
	 */
	protected function findTracks(): array
	{
		$tracks = [];
		foreach ($this->getBox(self::MovieBox)?->getChildren() ?? [] as $trak) {
			if ($trak->getType() === self::GpsListBox) {
				$tracks[] = [$trak, 0, TPrivacyCategory::Location, $this->readGpsList($trak->getPayload()), false];
				continue;
			}
			$media = $trak->getType() === self::TrackBox ? $trak->getChild('mdia') : null;
			$handler = substr((string) $media?->getChild(self::HandlerBox)?->getPayload(), 8, 4);
			$minf = $media?->getChild('minf');
			$stbl = $minf?->getChild('stbl');
			$descriptions = $stbl?->getChild('stsd');
			if (strlen($handler) < 4 && $descriptions === null) {
				continue;
			}
			$category = $this->trackCategory(strlen($handler) < 4 ? '' : $handler, (string) $descriptions?->getPayload());
			$tracks[] = [$trak, $this->readTrackId($trak), $category, $stbl, self::refersElsewhere($minf?->getChild('dinf')?->getChild(self::DataReferenceBox))];
		}
		return $tracks;
	}

	/**
	 * Reads the list of positions a dashcam keeps in the movie box (Novatek's, and the
	 * cameras built on it): after a version and flags, a count, then the place in the
	 * file and the length of each block, of four bytes each.  The blocks lie in the media
	 * data, each a time and a position.  A list that states more blocks than it holds is
	 * read for the ones it holds, as ExifTool reads it.
	 * @param string $payload What the box holds.
	 * @return array<int, array{0: int, 1: int}> Where each block begins and ends, for the
	 *   blocks of any length.
	 */
	private function readGpsList(string $payload): array
	{
		$pos = 4;
		$count = min($this->readField($payload, $pos, 4), intdiv(max(0, strlen($payload) - 8), 8));
		$ranges = [];
		for ($i = 0; $i < $count; $i++) {
			[, $offset, $length] = unpack('N2', $payload, 8 + 8 * $i);
			if ($length > 0) {
				$ranges[] = [$offset, $offset + $length];
			}
		}
		return $ranges;
	}

	/**
	 * Goes through the runs of the file a track names: the chunks of its sample table
	 * ({@see walkChunks()}), or the runs it was found to name another way.
	 * @param null|array<int, ?array{0: int, 1: int}>|TBMFFBox $where The sample table, the runs, or nothing.
	 * @return iterable<int, ?array{0: int, 1: int}> Where each run begins and ends; a null
	 *   where the table does not say where the rest lies.
	 */
	private function walkRanges(TBMFFBox|array|null $where): iterable
	{
		return $where instanceof TBMFFBox ? $this->walkChunks($where) : $where ?? [];
	}

	/**
	 * Reads the id a track states in its header: after the version, the flags and two
	 * times, of four bytes each or of eight in version 1.
	 * @param TBMFFBox $trak The track.
	 * @return int The id; none for a track whose header does not state one.
	 */
	private function readTrackId(TBMFFBox $trak): int
	{
		$header = (string) $trak->getChild('tkhd')?->getPayload();
		$pos = str_starts_with($header, "\x01") ? 20 : 12;
		return $this->readField($header, $pos, 4);
	}

	/**
	 * Says what a track is to a scrub, by its handler and by how it describes its samples:
	 * what either says the track is, it is, so that a track of text is not kept for
	 * calling itself a video.  A track that records where the camera was goes with
	 * {@see TPrivacyCategory::Location}: Google's camera motion metadata, GoPro's telemetry
	 * ({@see LocationHandlers}, {@see LocationSampleEntries}), and Apple's boxed metadata
	 * where it declares a key that says a place ({@see KeyedSampleEntry}).  Text someone
	 * wrote -- subtitles, captions, the titles of chapters ({@see TextHandlers},
	 * {@see TextSampleEntries}) -- goes with {@see TPrivacyCategory::Description}, as the
	 * text of any other carrier does.  Timed metadata of any other kind
	 * ({@see MetadataHandler}, {@see MetadataSampleEntries}) is a carrier that is not
	 * read.  The pictures, the sound and the timecode of a movie are the movie
	 * ({@see MediaHandlers}), and are kept, and so is a track whose descriptions are
	 * pictures, sound or a timecode ({@see handlerOfEntries()}) whatever its handler says:
	 * a handler damaged to a type nobody defines did not cost a movie its video and its
	 * sound.  And a track of any other handler -- the hints of a streaming server, the
	 * scene and object descriptions of MPEG-4, a vendor's own -- has no purpose this class
	 * knows.  A track that names no handler is
	 * what its descriptions say, where they say it is text, timed metadata or a place, and
	 * is otherwise kept: a track of text whose handler is gone is not kept for it, and a
	 * damaged video, in whatever coding, is not taken out of the movie for it.
	 * @param string $handler The handler of the track's media; empty for a track that names none.
	 * @param string $descriptions What its `stsd` box holds; empty for a track with none.
	 * @return int 0 for a track that is kept, else the {@see TPrivacyCategory} flag that removes it.
	 */
	protected function trackCategory(string $handler, string $descriptions): int
	{
		$formats = [];
		$isPlace = in_array($handler, self::LocationHandlers, true);
		// Past the version, the flags and the count: each description states its length and its format.
		foreach (static::BoxClass::scan($descriptions, min(8, strlen($descriptions))) as [$format, , $at, $end]) {
			$formats[] = $format;
			$isPlace = $isPlace || ($format === self::KeyedSampleEntry && $this->declaresLocationKey($descriptions, $at + 8, $end));
		}
		return match (true) {
			$isPlace, array_intersect($formats, self::LocationSampleEntries) !== [] => TPrivacyCategory::Location,
			in_array($handler, self::TextHandlers, true), array_intersect($formats, self::TextSampleEntries) !== [] => TPrivacyCategory::Description,
			$handler === self::MetadataHandler, array_intersect($formats, self::MetadataSampleEntries) !== [] => TPrivacyCategory::UnreadCarrier,
			in_array($handler, self::MediaHandlers, true), self::handlerOfEntries($formats) !== '' => 0,
			$handler === '' => 0,
			default => TPrivacyCategory::UnknownBlock,
		};
	}

	/**
	 * Says what the descriptions of a track's samples are, where all of them are pictures
	 * ({@see PictureSampleEntries}), all sound ({@see SoundSampleEntries}) or all a
	 * timecode: the handler a track of them has, which a track whose handler is damaged
	 * or missing is taken to have.
	 * @param string[] $formats The formats of the descriptions.
	 * @return string The handler, one {@see SampleEntryBoxes} names; empty where they are
	 *   none of those, of more than one, or none at all.
	 */
	private static function handlerOfEntries(array $formats): string
	{
		$kinds = array_unique(array_map(static fn (string $format): string => match (true) {
			in_array($format, self::PictureSampleEntries, true) => 'vide',
			in_array($format, self::SoundSampleEntries, true) => 'soun',
			$format === self::TimecodeSampleEntry => 'tmcd',
			default => '',
		}, $formats));
		return count($kinds) === 1 ? (string) reset($kinds) : '';
	}

	/**
	 * Tells whether a description of boxed metadata declares a key that says where the
	 * video was taken.  After its own fields the description holds a table of keys
	 * (`keys`): a box for each, named by the number its samples use for it, that declares
	 * the key (`keyd`) by a namespace and a name.
	 * @param string $bytes What the `stsd` box holds.
	 * @param int $at Where the boxes of the description begin in it.
	 * @param int $end Where the description ends.
	 * @return bool Whether a key of {@see TPrivacyCategory::Location} is declared.
	 */
	private function declaresLocationKey(string $bytes, int $at, int $end): bool
	{
		foreach (static::BoxClass::scan($bytes, $at, $end) as [$type, , $tableAt, $tableEnd]) {
			foreach ($type === self::KeysBox ? static::BoxClass::scan($bytes, $tableAt, $tableEnd) : [] as [, , $keyAt, $keyEnd]) {
				foreach (static::BoxClass::scan($bytes, $keyAt, $keyEnd) as [$part, , $nameAt, $nameEnd]) {
					if ($part === 'keyd' && $this->keyedCategory(substr($bytes, $nameAt + 4, max(0, $nameEnd - $nameAt - 4))) & TPrivacyCategory::Location) {
						return true;
					}
				}
			}
		}
		return false;
	}

	/**
	 * Tells whether a track says that media of it lies in another file: an entry of its
	 * data reference box that does not state the media is in this one.  The offsets of
	 * such a track are places in that file.
	 * @param ?TBMFFBox $dref The data reference box, or null for a track with none.
	 * @return bool Whether an entry refers elsewhere.
	 */
	private static function refersElsewhere(?TBMFFBox $dref): bool
	{
		$payload = (string) $dref?->getPayload();
		// Past the version, the flags and the count: an entry opens with a version and flags of its own.
		foreach (static::BoxClass::scan($payload, min(8, strlen($payload))) as [, , $at]) {
			if ((ord($payload[$at + 3] ?? "\0") & 1) === 0) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Tells whether the movie keeps samples in fragments: a run of a track fragment
	 * (`moof`/`traf`/`trun`, a fragment being a box at the top of the file) that states a
	 * count of samples.  Where those lie is said by the fragment and not by the tables of
	 * the movie box, and is not read by this class; a fragment held as bytes is not
	 * looked into, and may hold any.
	 * @return bool Whether a fragment holds samples, or may.
	 */
	private function holdsFragmentSamples(): bool
	{
		$pending = array_filter($this->_boxes, static fn (TBMFFBox $box): bool => $box->getType() === 'moof');
		while ($pending !== []) {
			$box = array_pop($pending);
			$type = $box->getType();
			// A run states how many samples it holds after its version and flags.
			if ($type === 'trun' && trim(substr($box->getPayload(), 4, 4), "\0") !== '') {
				return true;
			}
			if ($type === 'moof' || $type === 'traf') {
				if (!$box->getIsContainer()) {
					return true;
				}
				array_push($pending, ...$box->getChildren());
			}
		}
		return false;
	}

	/**
	 * Steps through the chunks of a track's samples, as its tables say where they lie: the
	 * chunk offset table (`stco`, or `co64` with offsets of eight bytes) states where each
	 * chunk begins, the sample-to-chunk table (`stsc`) how many samples each holds, and
	 * the sample size table (`stsz`, or the compact `stz2`) how long each sample is.
	 * Every step consumes a row of a table, and samples that all have one size are
	 * multiplied and not stepped through, so the walk is bounded by the bytes of the
	 * tables whatever they state.  Nothing is kept of it: a track of a long movie has a
	 * chunk for every moment, and whoever asks keeps the ones it needs.
	 * @param TBMFFBox $stbl The sample table box.
	 * @return \Generator<int, ?array{0: int, 1: int}> For each chunk that holds anything,
	 *   where it begins in the file and where it ends; and null, once and last, where the
	 *   tables do not say where every chunk lies: one is missing or cut short, they do not
	 *   agree, or a chunk is at a place that is none in any file.
	 */
	private function walkChunks(TBMFFBox $stbl): \Generator
	{
		$places = $stbl->getChild('stco') ?? $stbl->getChild('co64');
		$offsets = (string) $places?->getPayload();
		$width = $places?->getType() === 'co64' ? 8 : 4;
		$pos = 4;
		$chunks = $this->readField($offsets, $pos, 4);
		$runs = (string) $stbl->getChild('stsc')?->getPayload();
		$pos = 4;
		$runCount = min($this->readField($runs, $pos, 4), intdiv(max(0, strlen($runs) - 8), 12));
		$lengths = $stbl->getChild('stsz') ?? $stbl->getChild('stz2');
		$sizes = (string) $lengths?->getPayload();
		// The compact table states how many bits a size takes, the other a size every
		// sample has or none; either goes on to count the samples.
		$isCompact = $lengths?->getType() === 'stz2';
		$bits = $isCompact ? ord($sizes[7] ?? "\0") : 32;
		$pos = 4;
		$uniform = $isCompact ? 0 : $this->readField($sizes, $pos, 4);
		$pos = 8;
		$samples = $this->readField($sizes, $pos, 4);
		// A table that states more chunks than it holds does not say where they lie.
		$isWhole = $chunks <= intdiv(max(0, strlen($offsets) - 8), $width);
		$run = -1;
		$per = 0;
		$next = $runCount > 0 ? unpack('N', $runs, 8)[1] : PHP_INT_MAX;
		$sample = 0;
		for ($chunk = 1; $isWhole && $chunk <= $chunks; $chunk++) {
			// The run of chunks this one is of says how many samples it holds.
			while ($next <= $chunk) {
				$run++;
				$per = unpack('N', $runs, 12 + 12 * $run)[1];
				$next = $run + 1 < $runCount ? unpack('N', $runs, 20 + 12 * $run)[1] : PHP_INT_MAX;
			}
			$length = 0;
			if ($uniform > 0) {
				$length = $per <= intdiv(TBMFFItem::MaxAddress, $uniform) ? $per * $uniform : null;
			}
			for ($i = 0; $uniform === 0 && $i < $per && $length !== null; $i++) {
				$size = $sample < $samples ? self::readSampleSize($sizes, $bits, $sample++) : null;
				$length = $size === null ? null : $length + $size;
			}
			$at = 8 + ($chunk - 1) * $width;
			$offset = $width === 8 ? unpack('J', $offsets, $at)[1] : unpack('N', $offsets, $at)[1];
			// No run of chunks covers this one, its samples have no length, or it is nowhere.
			$isWhole = $run >= 0 && $length !== null && TBMFFItem::isLocatable(0, $offset, $length);
			if ($isWhole && $length > 0) {
				yield [$offset, $offset + $length];
			}
		}
		if (!$isWhole) {
			yield null;
		}
	}

	/**
	 * Reads the size of one sample from a sample size table.
	 * @param string $sizes What the table holds.
	 * @param int $bits How many bits state a size: 32 in the table of the format, and 4, 8
	 *   or 16 in the compact one.
	 * @param int $sample The sample, counted from none.
	 * @return ?int The size; null where the table ends before it, or states a width it cannot have.
	 */
	private static function readSampleSize(string $sizes, int $bits, int $sample): ?int
	{
		$at = 12 + (($sample * $bits) >> 3);
		if ($at + max(1, $bits >> 3) > strlen($sizes)) {
			return null;
		}
		return match ($bits) {
			32 => unpack('N', $sizes, $at)[1],
			16 => unpack('n', $sizes, $at)[1],
			8 => ord($sizes[$at]),
			4 => (ord($sizes[$at]) >> (($sample & 1) === 0 ? 4 : 0)) & 0x0F,
			default => null,
		};
	}

	/**
	 * Finds the tracks of categories that can be taken out of the file, with the bytes of
	 * their samples that are theirs to zero ({@see findSampleSpans()}), and the ones that
	 * cannot: a track is taken out with its samples or not at all, since a track that was
	 * unlisted with its samples left where they lay would be in the file still, and no
	 * report could name it again.
	 * @param int $types The {@see TPrivacyCategory} flags asked for.
	 * @return array{0: array<int, array{0: TBMFFBox, 1: int, 2: int, 3: int}>, 1: array<int, array<int, array{0: TBMFFBox, 1: int, 2: int}>>, 2: TBMFFBox[]}
	 *   The tracks that can be removed, each as its box, its id, the flag that removes
	 *   it and how many bytes its samples are; the spans of their samples, by box
	 *   ({@see zeroSpans()}); and the boxes of the tracks that cannot be.
	 */
	private function locateTracks(int $types): array
	{
		$asked = [];
		$others = [];
		foreach ($this->findTracks() as $track) {
			if (($track[2] & $types) !== 0) {
				$asked[] = $track;
			} else {
				$others[] = $track;
			}
		}
		$found = $asked === [] ? null : $this->findSampleSpans($asked, $others);
		return $found ?? [[], [], array_column($asked, 0)];
	}

	/**
	 * Finds the bytes of the samples of tracks that are theirs alone: what their chunks
	 * name, inside a media data box, that no chunk of any other track and no extent of an
	 * item names too.  The tables of every track are gone through for it, a row at a time
	 * ({@see walkChunks()}): the chunks of the tracks asked about are kept, and of the
	 * others only those that share bytes with them, each counted against the
	 * {@see TImageFile::getMaxParts() part ceiling} of the file.  A chunk past the end of
	 * the file names bytes it does not hold.
	 *
	 * One track is not located where it says media of it lies in another file, or where a
	 * chunk of it lies in the file and in no media data box, whose bytes cannot be zeroed
	 * without breaking the box they lie in.  No track is where the tables do not say
	 * where everything lies: a fragment holds samples ({@see holdsFragmentSamples()}), a
	 * table of any track is cut short or does not agree with the others, the item
	 * location table does not say where every item lies ({@see readExtents()}), or the
	 * chunks are more than a file of this length is read for.  A track that is not
	 * located stays, and its chunks are bytes another track names.
	 * @param array<int, array{0: TBMFFBox, 1: int, 2: int, 3: null|array<int, ?array{0: int, 1: int}>|TBMFFBox, 4: bool}> $asked The tracks asked about ({@see findTracks()}).
	 * @param array<int, array{0: TBMFFBox, 1: int, 2: int, 3: null|array<int, ?array{0: int, 1: int}>|TBMFFBox, 4: bool}> $others Every other track of the movie.
	 * @return ?array{0: array<int, array{0: TBMFFBox, 1: int, 2: int, 3: int}>, 1: array<int, array<int, array{0: TBMFFBox, 1: int, 2: int}>>, 2: TBMFFBox[]}
	 *   As {@see locateTracks()} gives it; null where no track is located.
	 */
	private function findSampleSpans(array $asked, array $others): ?array
	{
		$iloc = $this->getMetaBox()?->getChild(self::ItemLocationBox);
		$extents = $iloc === null ? [] : $this->readExtents($iloc->getPayload());
		if ($extents === null || $this->holdsFragmentSamples()) {
			return null;
		}
		$end = 0;
		$media = $this->findMediaData($end);
		$end += strlen($this->_remainder);
		$parts = $this->_boxParts + $this->_itemParts;
		$rows = 0;
		$located = [];
		$unlocated = [];
		$theirs = [];
		$shared = [];
		foreach ($asked as $track) {
			$held = [];
			$strays = [];
			$length = 0;
			foreach ($this->walkRanges($track[3]) as $range) {
				if ($range === null || !TImageFile::allowsPartCount($parts + ++$rows, $this->_length, $this->_sourceLength)) {
					return null;
				}
				$to = min($range[1], $end);
				$home = $this->findRangeHome($media, $range[0], $to);
				if ($home !== null) {
					$held[] = [$range[0], $to, $home[0], $home[1]];
					$length += $to - $range[0];
				} elseif ($to > $range[0]) {
					$strays[] = [$range[0], $to];
				}
			}
			if (!$track[4] && $strays === []) {
				$located[] = [$track[0], $track[1], $track[2], $length];
				$theirs[] = $held;
			} else {
				$unlocated[] = $track[0];
				$shared[] = $strays;
				$shared[] = $held;
			}
		}
		$shared = array_merge(...$shared);
		// Chunks may name the same bytes, of one track or of two, any number of times.
		// Joined, they are each inside one media data box still, since a box has its own
		// header between its bytes and those of the box before it; and gone through as
		// they came, every chunk against every other is the square of them.
		$theirs = self::mergeRanges(array_merge(...$theirs));
		foreach ($extents as [, $construction, $from, $to]) {
			if ($construction === TBMFFItem::FileConstruction) {
				$shared[] = [$from, $to];
			}
		}
		foreach ($others as $track) {
			foreach ($this->walkRanges($track[3]) as $range) {
				$isShared = $range !== null && ($theirs[self::findRangeAfter($theirs, $range[0])][0] ?? PHP_INT_MAX) < $range[1];
				if ($range === null || ($isShared && !TImageFile::allowsPartCount($parts + ++$rows, $this->_length, $this->_sourceLength))) {
					return null;
				}
				if ($isShared) {
					$shared[] = $range;
				}
			}
		}
		$shared = self::mergeRanges($shared);
		$spans = [];
		foreach ($theirs as [$from, $to, $box, $at]) {
			foreach (self::findGaps($shared, $from, $to) as [$begin, $stop]) {
				$spans[spl_object_id($box)][] = [$box, $at + $begin - $from, $stop - $begin];
			}
		}
		return [$located, $spans, $unlocated];
	}

	/**
	 * Removes the tracks of categories from the movie ({@see trackCategory()}), each with
	 * its samples: the bytes of them that are the track's alone are zeroed where they lie
	 * ({@see findSampleSpans()}), the track box becomes free space of the length it had,
	 * and what the tracks that stay say of it goes ({@see clearTrackReferences()}).
	 * Nothing in the file moves.  The header of the movie is left as it is: the next
	 * track id it states is one no track has, as it was.  A track whose samples are not
	 * located is not removed, and not counted.
	 * @param int $types The {@see TPrivacyCategory} flags to remove.
	 * @return int The number of tracks removed.
	 */
	protected function removeTracks(int $types): int
	{
		[$tracks, $spans] = $this->locateTracks($types);
		if ($tracks === []) {
			return 0;
		}
		$this->zeroSpans($spans);
		$gone = [];
		foreach ($tracks as [$trak, $id]) {
			$this->blankBox($trak);
			$gone[self::idKey($id)] = true;
		}
		$this->clearTrackReferences($gone);
		return count($tracks);
	}

	/**
	 * Takes tracks that were removed out of what the tracks that stay say of other tracks:
	 * a reference (`tref`) lists the ids of the tracks it is to -- the chapters of a
	 * video, the track a caption follows.  The id of a track that is gone is written as
	 * none, which is how QuickTime marks an entry not in use, so the list keeps its
	 * length; a reference left naming no track becomes free space, and so does the box
	 * of references once none of them names one.  An id a track that stays has is still
	 * that track's, and is left.
	 * @param array<int, true> $gone The tracks that were removed, by id.
	 */
	private function clearTrackReferences(array $gone): void
	{
		$traks = array_filter($this->getBox(self::MovieBox)?->getChildren() ?? [], static fn (TBMFFBox $box): bool => $box->getType() === self::TrackBox);
		foreach ($traks as $trak) {
			unset($gone[self::idKey($this->readTrackId($trak))]);
		}
		unset($gone[self::idKey(0)]);   // the id of no track, and of an entry not in use
		foreach ($gone === [] ? [] : $traks as $trak) {
			$tref = $trak->getChild('tref');
			if ($tref === null) {
				continue;
			}
			$payload = $tref->getPayload();
			$named = 0;
			$cut = 0;
			// Written a byte at a time, where each lies: a copy of the references for each
			// id or each box of them is the square of them.
			foreach (static::BoxClass::scan($payload) as [, $begin, $at, $end]) {
				$left = 0;
				$was = $cut;
				for ($pos = $at; $pos + 4 <= $end; $pos += 4) {
					$id = unpack('N', $payload, $pos)[1];
					if (isset($gone[self::idKey($id)])) {
						for ($i = 0; $i < 4; $i++) {
							$payload[$pos + $i] = "\0";
						}
						$cut++;
					} elseif ($id !== 0) {
						$left++;
					}
				}
				if ($cut > $was && $left === 0) {
					for ($i = 0; $i < 4; $i++) {
						$payload[$begin + 4 + $i] = self::FreeBox[$i];
					}
					// Its ids are none already; what follows the last whole one is no id.
					for (; $pos < $end; $pos++) {
						$payload[$pos] = "\0";
					}
				}
				$named += $left;
			}
			if ($cut > 0 && $named === 0) {
				$this->blankBox($tref);
			} elseif ($cut > 0) {
				$tref->setPayload($payload);
			}
		}
	}

	/**
	 * Reads a big-endian field of a width and advances the position.
	 * @param string $bytes The bytes.
	 * @param int $pos The position, advanced by the width.
	 * @param int $width The field width in bytes; zero reads nothing.
	 * @return int The value.
	 */
	private function readField(string $bytes, int &$pos, int $width): int
	{
		$value = 0;
		for ($i = 0; $i < $width; $i++) {
			$value = ($value << 8) | ord($bytes[$pos + $i] ?? "\0");
		}
		$pos += $width;
		return $value;
	}

	/**
	 * Reads a NUL-terminated string and advances the position past its terminator.
	 * @param string $bytes The bytes.
	 * @param int $pos The position, advanced past the string.
	 * @return string The string.
	 */
	private function readCString(string $bytes, int &$pos): string
	{
		$end = $pos < strlen($bytes) ? strpos($bytes, "\0", $pos) : false;   // a position past the bytes holds no string
		if ($end === false) {
			$value = substr($bytes, $pos);
			$pos = strlen($bytes);
			return $value;
		}
		$value = substr($bytes, $pos, $end - $pos);
		$pos = $end + 1;
		return $value;
	}

	/**
	 * Removes the identifying user-data keys from whichever convention carries them, leaving
	 * everything that describes the video.  EXIF and XMP are scrubbed by the base class
	 * through their own accessors.  A track that records where the video was taken goes
	 * with {@see TPrivacyCategory::Location} and a track of text with
	 * {@see TPrivacyCategory::Description}, each with its samples ({@see removeTracks()}).
	 * @param int $types The {@see TPrivacyCategory} flags to remove.
	 * @return int The number of values and tracks removed.
	 */
	protected function clearFormatPrivateData(int $types): int
	{
		$keys = [];
		foreach (self::PrivacyKeys as $category => $names) {
			if ($types & $category) {
				$keys += array_fill_keys($names, true);
			}
		}
		// The tracks that say where the video was taken, and the ones of text, go first and
		// whole: what one holds is then not gone through for the fields of it.
		$removed = $this->removeTracks($types & (TPrivacyCategory::Location | TPrivacyCategory::Description));
		$removed += $this->clearUserData($keys);
		if ($types & TPrivacyCategory::Software) {
			$removed += $this->clearHandlerNames() + $this->clearCompressorNames();
		}
		if ($types & TPrivacyCategory::Timestamp) {
			$removed += $this->clearHeaderTimes();
		}
		if ($types & TPrivacyCategory::Description) {
			$removed += $this->overwriteItemText(null, false);
			// What a user wrote of an item: a name, a description and tags, or the text that
			// stands for the picture where it is not shown, each held as a property.
			$texts = array_filter($this->getPropertyContainer()?->getChildren() ?? [], static fn (TBMFFBox $property): bool => in_array($property->getType(), ['udes', 'altt'], true));
			$this->removePropertiesInPlace($texts);   // each keeps its place, so none is numbered again
			$removed += count($texts);
		}
		if ($types & TPrivacyCategory::Thumbnail) {
			$removed += $this->removeThumbnailItems();
		}
		$removed += $this->clearJpegItems($types);
		$credentials = $types & TPrivacyCategory::ContentCredentials ? $this->findItemsOf(TPrivacyCategory::ContentCredentials) : [];
		$this->blankItems($credentials);
		return $removed + count($credentials) + $this->clearKeyedMetadata($types & ~TPrivacyCategory::Unread);
	}

	/**
	 * Removes atoms of user data and tags of metadata lists by their type, from every
	 * user data box and every list the file holds.  The movie's own -- the ones the
	 * accessors read -- lose them in one edit of the movie box, however many go: an edit
	 * for each key laid the file out once for each.  One anywhere else is blanked to free
	 * space where it lies.
	 * @param array<int|string, true> $keys The types, as keys.
	 * @throws TIOException When the movie box cannot give up the bytes without moving the media.
	 * @return int The number of atoms and tags removed.
	 */
	private function clearUserData(array $keys): int
	{
		$own = [$this->getUserDataBox(), $this->getItemListBox()];
		$edits = [];
		$removed = 0;
		$holders = $this->inPass(fn (): array => [...$this->classifyBoxes()[self::UserDataBox], ...$this->findTagLists()]);
		foreach ($holders as $holder) {
			$isOwn = in_array($holder, $own, true);
			$kept = [];
			foreach ($holder->getChildren() as $atom) {
				// By the type and not by the text: a tag may hold a picture or a number.
				if (!isset($keys[$atom->getType()])) {
					$kept[] = $atom;
					continue;
				}
				$removed++;
				if (!$isOwn) {
					$this->blankBox($atom);
				}
			}
			if ($isOwn && count($kept) < count($holder->getChildren())) {
				$edits[] = [$holder, $kept];
			}
		}
		if ($edits !== []) {
			$this->rewriteMovie(static function () use ($edits): void {
				foreach ($edits as [$holder, $kept]) {
					$holder->setChildren($kept);
				}
			});
		}
		return $removed;
	}

	/**
	 * Lists the metadata lists whose children are tags: the `ilst` box of every `meta` box
	 * that is not keyed metadata, whose list holds values and not tags.
	 * @return TBMFFBox[] The lists.
	 */
	protected function findTagLists(): array
	{
		$lists = [];
		foreach ($this->classifyBoxes()[self::MetaBox] as $meta) {
			$list = $meta->getChild(self::ItemListBox);
			if ($list !== null && $this->readKeyedMetadata($meta) === null) {
				$lists[] = $list;
			}
		}
		return $lists;
	}

	/**
	 * Says what an item is to a scrub.  The record of the file's own making has a category
	 * of its own.  A carrier that is read, a picture or a part of one
	 * ({@see PictureItemTypes}), and an item of a type this class does not know that is
	 * the primary item or that a reference makes part of a picture, are kept or read.
	 * Anything else is of unknown purpose: metadata that is not the packet
	 * ({@see MetadataItemTypes}) -- a packet that says it is encoded too, which is not
	 * read -- and an item of an unknown type that nothing makes part of a picture.
	 * @param TBMFFItem $item The item.
	 * @param array<int, true> $linked The items that are parts of pictures, by id ({@see findPictureItems()}).
	 * @return int 0 for an item that is kept or read, else the {@see TPrivacyCategory} flag.
	 */
	protected function itemCategory(TBMFFItem $item, array $linked = []): int
	{
		$type = $item->getType();
		return match (true) {
			in_array($type, self::CredentialsItemTypes, true) => TPrivacyCategory::ContentCredentials,
			$type === TBMFFItem::ExifType,
			$item->getIsXmp(),
			in_array($type, self::PictureItemTypes, true),
			isset($linked[self::idKey($item->getId())]) && !in_array($type, self::MetadataItemTypes, true) => 0,
			default => TPrivacyCategory::UnknownBlock,
		};
	}

	/**
	 * Lists the items that are parts of pictures by what refers to them: the primary item,
	 * and the items on both sides of a reference of {@see PictureReferences}.
	 * @return array<int, true> The items, by id.
	 */
	protected function findPictureItems(): array
	{
		$linked = [self::idKey((int) $this->getPrimaryItemId()) => true];
		foreach ($this->readReferences($this->getMetaBox()?->getChild(self::ItemReferenceBox)) as [$box, $from, $to]) {
			if (in_array($box->getType(), self::PictureReferences, true)) {
				foreach ([$from, ...$to] as $id) {
					$linked[self::idKey($id)] = true;
				}
			}
		}
		return $linked;
	}

	/**
	 * Lists the items of a category that hold anything.
	 * @param int $category What {@see itemCategory()} says of them.
	 * @return TBMFFItem[] The items.
	 */
	protected function findItemsOf(int $category): array
	{
		$layout = null;
		$linked = $this->findPictureItems();
		return $this->findItemsHoldingData(array_filter(
			$this->getItems(),
			fn (TBMFFItem $item): bool => $this->itemCategory($item, $linked) === $category,
		), $layout);
	}

	/**
	 * Writes spaces over text an item's entry holds, where it lies: the name an item was
	 * given, unless it is only the name of its kind (`Exif`, `XMP`); or, for an item
	 * nothing is known of, everything its entry says after its type.  The entry keeps its
	 * length and each string its end, so nothing in the file moves and what follows a
	 * name is still read as what it is.
	 * @param ?array<int, true> $ids The items, by id, or null for every item.
	 * @param bool $whole Whether everything after the type is written over, not the name alone.
	 * @return int The number of entries that were changed.
	 */
	protected function overwriteItemText(?array $ids, bool $whole): int
	{
		$info = $this->getMetaBox()?->getChild(self::ItemInfoBox);
		$payload = (string) $info?->getPayload();
		$changed = 0;
		foreach ($this->walkInfoEntries($payload) as [, $bodyAt, $end, $entry]) {
			if ($entry === null || ($ids !== null && !isset($ids[self::idKey($entry[0])]))) {
				continue;
			}
			[, $type, $textAt, $strings] = $entry;
			$from = $bodyAt + $textAt;
			$text = $whole ? substr($payload, $from, $end - $from) : $strings[0];
			$blank = (string) preg_replace('/[^\x00 ]/', ' ', $text);
			// A name that only says what kind of item it is names nothing.
			$isPlain = !$whole && in_array($text, [trim($type), 'XMP'], true);
			if ($blank === $text || $isPlain) {
				continue;
			}
			for ($i = 0; $i < strlen($blank); $i++) {
				$payload[$from + $i] = $blank[$i];   // where it lies: a copy of the table for each entry is the square of them
			}
			$changed++;
		}
		if ($changed > 0) {
			$info->setPayload($payload);
			$this->_items = null;   // read again, with the names they now have
		}
		return $changed;
	}

	/**
	 * Lists the items of unknown purpose that hold no data and whose entry says something
	 * after the name all the same: what kind of data the item held, the encoding of it, or
	 * the address of what defines it, each of them text of a writer's choosing.
	 * @param array<int, true> $holding The items that hold data, by {@see idKey()}: found already.
	 * @return TBMFFItem[] The items.
	 */
	private function findEmptyStrangers(array $holding): array
	{
		$linked = $this->findPictureItems();
		$found = [];
		foreach ($this->walkInfoEntries((string) $this->getMetaBox()?->getChild(self::ItemInfoBox)?->getPayload()) as [, , , $entry]) {
			$says = $entry === null ? '' : implode('', array_slice($entry[3], 1));
			$item = trim($says) === '' ? null : $this->getItemById($entry[0]);
			$key = self::idKey($item?->getId() ?? 0);
			if ($item !== null && !isset($holding[$key]) && $this->itemCategory($item, $linked) === TPrivacyCategory::UnknownBlock) {
				$found[$key] = $item;
			}
		}
		return array_values($found);
	}

	/**
	 * Finds what the `iinf` box holds that describes no item: what an entry holds after
	 * the strings its form defines, since an entry is a box and a box can be longer than
	 * what its type says is in it; the text of an entry that repeats the id of one before
	 * it, which describes nothing ({@see readItemInfo()}); the body of a box that is no
	 * entry, or of an entry too short to say what it describes; and what follows the last
	 * box.
	 * @return array<int, array{0: int, 1: int}> Where each such run begins in the `iinf`
	 *   payload and where it ends, for the runs that hold anything but zeros.
	 */
	protected function findEntryTails(): array
	{
		$payload = (string) $this->getMetaBox()?->getChild(self::ItemInfoBox)?->getPayload();
		$runs = [];
		$seen = [];
		$last = min(strlen($payload), 4 + (ord($payload[0] ?? "\0") === 0 ? 2 : 4));
		// Only the runs that hold something are kept: one of every entry is an array for
		// each item of the file, which is what the reading of them was made not to cost.
		$keep = static function (int $from, int $to) use ($payload, &$runs): void {
			if (strspn($payload, "\0", $from, $to - $from) < $to - $from) {
				$runs[] = [$from, $to];
			}
		};
		foreach ($this->walkInfoEntries($payload) as [, $bodyAt, $end, $entry]) {
			if ($entry === null) {
				$keep($bodyAt, $end);
			} else {
				$key = self::idKey($entry[0]);
				$keep($bodyAt + $entry[isset($seen[$key]) ? 2 : 4], $end);
				$seen[$key] = true;
			}
			$last = $end;
		}
		$keep($last, strlen($payload));
		return $runs;
	}

	/**
	 * Zeroes what {@see findEntryTails()} finds, where it lies.
	 */
	protected function clearEntryTails(): void
	{
		$info = $this->getMetaBox()?->getChild(self::ItemInfoBox);
		$spans = [];
		foreach ($this->findEntryTails() as [$from, $to]) {
			$spans[0][] = [$info, $from, $to - $from];
		}
		$this->zeroSpans($spans);
	}

	/**
	 * Zeroes the times the headers of a movie, of each track and of each track's media
	 * state: when it was made and when it was last changed; and the time of day by the
	 * wall clock that a fragmented movie says its media was produced at (`prft`).  They are
	 * numbers in a header that says much else, so they are zeroed where they lie, which is
	 * how a header says it states no time.
	 * @return int The number of headers whose times were zeroed.
	 */
	protected function clearHeaderTimes(): int
	{
		$cleared = 0;
		foreach ($this->walkBoxes() as $box) {
			$type = $box->getType();
			if (!in_array($type, ['mvhd', 'tkhd', 'mdhd', 'prft'], true)) {
				continue;
			}
			// After the version and the flags: two times of four bytes each, or of eight in
			// version 1; or, after the track the reference is of, the eight bytes of a time
			// by the clock of the network.
			$payload = $box->getPayload();
			[$at, $width] = $type === 'prft' ? [8, 8] : [4, str_starts_with($payload, "\x01") ? 16 : 8];
			if (trim(substr($payload, $at, $width), "\0") !== '') {
				$box->setPayload(substr_replace($payload, str_repeat("\0", min($width, strlen($payload) - $at)), $at, $width));
				$cleared++;
			}
		}
		return $cleared;
	}

	/**
	 * Empties the name each handler box gives itself: text after the fields that say what
	 * the handler is, where a writer names itself or its product; and the twelve bytes
	 * before it, which the format reserves and QuickTime gives to the maker of the
	 * component, its flags and their mask -- a writer's own code, read as the vendor of the
	 * handler.  Both are zeroed where they lie, so the box keeps its length.
	 * @return int The number of handlers emptied.
	 */
	protected function clearHandlerNames(): int
	{
		$cleared = 0;
		foreach ($this->walkBoxes() as $box) {
			$payload = $box->getType() === self::HandlerBox ? $box->getPayload() : '';
			if (trim(substr($payload, 12), "\0") !== '') {
				$box->setPayload(substr($payload, 0, 12) . str_repeat("\0", strlen($payload) - 12));
				$cleared++;
			}
		}
		return $cleared;
	}

	/**
	 * Empties the compressor name of each description of a picture track's samples
	 * ({@see PictureHandlers}): 32 bytes in which an encoder names itself, zeroed where
	 * they lie.
	 * @return int The number of names emptied.
	 */
	protected function clearCompressorNames(): int
	{
		$cleared = 0;
		foreach ($this->walkBoxes() as $media) {
			if ($media->getType() !== 'mdia' || !in_array(substr((string) $media->getChild(self::HandlerBox)?->getPayload(), 8, 4), self::PictureHandlers, true)) {
				continue;
			}
			$table = $media->getChild('minf')?->getChild('stbl')?->getChild('stsd');
			$payload = (string) $table?->getPayload();
			$found = $cleared;
			// Past the version, the flags and the count: each entry states its length, and
			// one of a picture is 86 bytes at the least, the name 50 bytes into it.
			for ($at = 8; $at + 86 <= strlen($payload); $at += $size) {
				$size = (int) unpack('N', substr($payload, $at, 4))[1];
				if ($size < 86) {
					break;
				}
				if (strspn($payload, "\0", $at + 50, 32) < 32) {
					for ($i = 0; $i < 32; $i++) {
						$payload[$at + 50 + $i] = "\0";   // where it lies: a copy of the table for each entry is the square of them
					}
					$cleared++;
				}
			}
			if ($cleared > $found) {
				$table->setPayload($payload);
			}
		}
		return $cleared;
	}

	/**
	 * Reads Apple's keyed metadata from a `meta` box: a handler of type `mdta`, a `keys`
	 * box that names each key, and an `ilst` whose values are typed by the place of their
	 * key.  QuickTime writes the box with nothing before its children and ISO files with
	 * the four bytes of a full box; the box is read as either ({@see TBMFFFileBox}).  Each
	 * key is a row of the file ({@see assertRows()}).
	 * @param TBMFFBox $meta The box.
	 * @throws TIOException When the box names more keys than the file may hold.
	 * @return ?array{keys: TBMFFBox, list: ?TBMFFBox, entries: array<int, string>, names: array<int, string>, values: TBMFFBox[], dangling: int}
	 *   The `keys` box, the list of values, each key's entry and name by its number, from
	 *   1, the values, and how many of them have a number that names no key; null when
	 *   the box is not keyed metadata.
	 */
	protected function readKeyedMetadata(TBMFFBox $meta): ?array
	{
		$keys = $meta->getChild(self::KeysBox);
		if ($keys === null || substr((string) $meta->getChild(self::HandlerBox)?->getPayload(), 8, 4) !== self::KeyedHandler) {
			return null;
		}
		$payload = $keys->getPayload();
		$entries = [];
		$names = [];
		$pos = 8;
		while ($pos + 8 <= strlen($payload)) {
			$size = (int) unpack('N', substr($payload, $pos, 4))[1];
			if ($size < 8 || $pos + $size > strlen($payload)) {
				break;
			}
			$number = count($entries) + 1;
			$this->assertRows($number);
			$entries[$number] = substr($payload, $pos, $size);
			$names[$number] = substr($payload, $pos + 8, $size - 8);
			$pos += $size;
		}
		$list = $meta->getChild(self::ItemListBox);
		$values = $list?->getChildren() ?? [];
		$dangling = 0;
		foreach ($values as $value) {
			$dangling += (int) !isset($names[(int) unpack('N', $value->getType())[1]]);
		}
		return ['keys' => $keys, 'list' => $list, 'entries' => $entries, 'names' => $names, 'values' => $values, 'dangling' => $dangling];
	}

	/**
	 * Tells what a key of Apple's keyed metadata falls under.
	 * @param string $name The key.
	 * @return int The {@see TPrivacyCategory} flags that remove it, each of the lists that
	 *   names it: {@see TPrivacyCategory::UnknownBlock} for a key with no known purpose, and
	 *   none for one that describes the video.
	 */
	protected function keyedCategory(string $name): int
	{
		$categories = 0;
		foreach (self::KeyedPrivacyKeys as $category => $names) {
			if (in_array($name, $names, true)) {
				$categories |= $category;
			}
		}
		return $categories !== 0 || in_array($name, self::KeyedPictureKeys, true) ? $categories : TPrivacyCategory::UnknownBlock;
	}

	/**
	 * Tells what each key of a box of keyed metadata falls under, by its name and by what
	 * it holds: a key that describes the video is kept for the number it says, and one
	 * whose value is anything else -- text under the name of a focal length was kept by a
	 * scrub of everything -- is of unknown purpose.
	 * @param array{keys: TBMFFBox, list: ?TBMFFBox, entries: array<int, string>, names: array<int, string>, values: TBMFFBox[], dangling: int} $keyed
	 *   The metadata, as {@see readKeyedMetadata()} gives it.
	 * @return array<int, int> For each key by its number: the {@see TPrivacyCategory} flags
	 *   that remove it, none for one that is kept.
	 */
	protected function classifyKeys(array $keyed): array
	{
		$categories = array_map([$this, 'keyedCategory'], $keyed['names']);
		foreach ($keyed['values'] as $value) {
			$number = (int) unpack('N', $value->getType())[1];
			if (($categories[$number] ?? -1) === 0 && !self::isNumberValue($value->getPayload())) {
				$categories[$number] = TPrivacyCategory::UnknownBlock;
			}
		}
		return $categories;
	}

	/**
	 * Says whether the value of a key is a number and nothing more: one `data` box that is
	 * all of the value, of a type that is a number ({@see KeyedNumberTypes}), of a length
	 * a number of that type has, and stated for no country and no language.
	 * @param string $payload What the value holds.
	 * @return bool Whether it is one.
	 */
	protected static function isNumberValue(string $payload): bool
	{
		if (strlen($payload) < 16 || substr($payload, 4, 4) !== self::DataBox || unpack('N', $payload)[1] !== strlen($payload)) {
			return false;
		}
		[, $type, $locale] = unpack('N2', substr($payload, 8, 8));
		return $locale === 0 && in_array(strlen($payload) - 16, self::KeyedNumberTypes[$type] ?? [], true);
	}

	/**
	 * Removes keys of Apple's keyed metadata by category, from every `meta` box that holds
	 * it: the key leaves the list of keys with its value, and the values that stay are
	 * numbered again.  A value whose number names no key means nothing: it is of unknown
	 * purpose, goes with {@see TPrivacyCategory::UnknownBlock} and with nothing else, and
	 * keeps its number, which names no key after the others are numbered again.  The box
	 * keeps its length by free space of its own -- each key and each value is a box, so
	 * there are always the eight bytes one takes -- and nothing in the file moves, however
	 * many boxes are rewritten: an edit of the movie box for each laid the file out once
	 * for each.
	 * @param int $types The {@see TPrivacyCategory} flags to remove.
	 * @return int The number of keys removed, and of values that named no key.
	 */
	protected function clearKeyedMetadata(int $types): int
	{
		$removed = 0;
		foreach ($this->classifyBoxes()[self::MetaBox] as $meta) {
			$keyed = $this->readKeyedMetadata($meta);
			$drop = array_filter($keyed === null ? [] : $this->classifyKeys($keyed), static fn (int $category): bool => ($category & $types) !== 0);
			$dangling = $types & TPrivacyCategory::UnknownBlock ? ($keyed['dangling'] ?? 0) : 0;
			if ($keyed === null || count($drop) + $dangling === 0) {
				continue;
			}
			$was = self::lengthOf($meta);
			$numbers = [];
			$kept = [];
			foreach (array_diff_key($keyed['entries'], $drop) as $number => $entry) {
				$numbers[$number] = count($numbers) + 1;
				$kept[] = $entry;
			}
			if ($drop !== []) {
				// Written only where a key goes, which makes the box shorter by that key: a
				// box too short for its count, rewritten for a value alone, grew, and the
				// free space that was to keep the length was less than none.
				$keyed['keys']->setPayload(substr($keyed['keys']->getPayload(), 0, 4) . pack('N', count($kept)) . implode('', $kept));
			}
			$values = [];
			foreach ($keyed['values'] as $value) {
				$named = (int) unpack('N', $value->getType())[1];
				$number = $numbers[$named] ?? null;
				if ($number !== null) {
					$value->setType(pack('N', $number));
					$values[] = $value;
				} elseif (!isset($keyed['names'][$named]) && !($types & TPrivacyCategory::UnknownBlock)) {
					// A value that names no key is of unknown purpose and of no other
					// category: kept as it is by a scrub that is not of those.  Its number is
					// none of the keys' and stays none, since the keys only become fewer.
					$values[] = $value;
				}
			}
			$keyed['list']?->setChildren($values);
			$meta->addChild($this->freeBox($was - self::lengthOf($meta) - self::MinimumBox));
			$removed += count($drop) + $dangling;
		}
		return $removed;
	}

	/**
	 * Finds what the file holds that this class does not read, at every depth and in
	 * every table: boxes that are there once and were found again, which no accessor reads
	 * ({@see classifyBoxes()}); metadata items beyond the one of each kind that is read
	 * ({@see findUnreadItems()}); the metadata of a movie in a form that is not read
	 * ({@see findUnreadMovieBoxes()}); boxes, `uuid` boxes, items, properties, keys and
	 * atoms of no purpose this class knows; padding that holds data; and bytes that are in
	 * no box, in no item and in no entry.  Nothing here is taken out of the file, since
	 * everything after it would move: an item's bytes are zeroed where they lie, and a box
	 * becomes free space of the same length.  Only what follows the last box is cut off.
	 *
	 * Each function removes the boxes and the items that were found when it was made, and
	 * no others: one that looked again for boxes of its kind found, once another had run,
	 * that the file no longer held the first copy a second one was a second copy of.
	 * @return array<string, array{0: int, 1: string, 2: \Closure}> By name: the flag, what
	 *   it is and how much, and a function that removes it.
	 */
	protected function findUnreadData(): array
	{
		return $this->inPass(fn (): array => $this->gatherUnreadData());
	}

	/**
	 * Finds what {@see findUnreadData()} finds, in a pass of its own ({@see inPass()}).
	 * @return array<string, array{0: int, 1: string, 2: \Closure}> What it found, as
	 *   {@see findUnreadData()} gives it.
	 */
	private function gatherUnreadData(): array
	{
		$found = [];
		$boxes = $this->classifyBoxes();
		$size = static fn (array $list): int => array_sum(array_map([self::class, 'lengthOf'], $list));
		// Lengths are numbers in the file, and some of them together pass the integers: the
		// sum stops at the largest.
		$sum = static fn (int $total, TBMFFItem $item): int => min(PHP_INT_MAX - $item->getLength(), $total) + $item->getLength();
		$length = static fn (array $items): int => array_reduce($items, $sum, 0);
		$add = static function (string $name, int $flag, array $parts, string $noun, int $bytes, string $what, \Closure $remove) use (&$found): void {
			if ($parts !== []) {
				$found[$name] = [$flag, self::describeUnread(count($parts), $noun, $bytes, $what), $remove];
			}
		};
		$blank = fn (array $list): \Closure =>
			fn () => array_map([$this, 'blankBox'], $list);
		// An item is the item of its id, whatever has been read again since it was found.
		$held = fn (array $items): array => array_filter(
			$this->getItems(),
			static fn (TBMFFItem $item): bool => isset($items[self::idKey($item->getId())])
		);
		$key = static fn (TBMFFItem $item): int => self::idKey($item->getId());
		$ids = static fn (array $items): array => array_fill_keys(array_map($key, $items), true);

		[[$further, $furtherData], [$movie, $movieData]] = $this->locateUnreadBoxes();
		$add('boxes after the first of their kind', TPrivacyCategory::UnreadCarrier, $further, 'box', $size($further), 'a box the format has once where it lies, found again', fn () => $this->blankWithData($further, $furtherData));
		$items = $this->findUnreadItems();
		$unread = $ids($items);
		$add('metadata items not read', TPrivacyCategory::UnreadCarrier, $items, 'item', $length($items), 'a second copy, one that did not parse, or the copy that is not the one read', fn () => $this->blankItems($held($unread)));
		$over = $this->findItemsPastCeiling();
		$add(self::ItemsPastCeiling, TPrivacyCategory::UnreadCarrier, $over, 'item', array_sum(array_column($over, 1)), 'not a picture, and stored in more extents than the file is read for beside the items before it', fn () => $this->removeItemsPastCeiling());
		$add('movie metadata not read', TPrivacyCategory::UnreadCarrier, $movie, 'box', $size($movie), 'metadata in a form that is not read, or a QuickTime XMP packet that did not parse', fn () => $this->blankWithData($movie, $movieData));
		// A track goes with its samples, by what it is when the scrub comes to it: whatever
		// it shares with a track removed before it is then its own.
		[$tracks] = $this->locateTracks(TPrivacyCategory::UnreadCarrier | TPrivacyCategory::UnknownBlock);
		$kinds = [
			[self::UnreadTracks, TPrivacyCategory::UnreadCarrier, 'timed metadata of a kind that is not read, with its samples'],
			[self::UnknownTracks, TPrivacyCategory::UnknownBlock, 'neither pictures, sound, text nor timed metadata, with its samples'],
		];
		foreach ($kinds as [$name, $flag, $what]) {
			$ofKind = array_filter($tracks, static fn (array $track): bool => $track[2] === $flag);
			$add($name, $flag, $ofKind, 'track', $size(array_column($ofKind, 0)) + array_sum(array_column($ofKind, 3)), $what, fn () => $this->removeTracks($flag));
		}

		[$keys, $dangling] = $this->findUnknownKeys();
		$add('keyed metadata of unknown purpose', TPrivacyCategory::UnknownBlock, array_merge($keys, array_fill(0, $dangling, '')), 'key', strlen(implode('', $keys)), 'not a key this library knows, or a value that no key names', fn () => $this->clearKeyedMetadata(TPrivacyCategory::UnknownBlock));
		$atoms = $this->findUnknownUserData();
		$add('user data of unknown purpose', TPrivacyCategory::UnknownBlock, $atoms, 'atom', $size($atoms), 'not an atom this library knows', $blank($atoms));
		$strangers = $this->findItemsOf(TPrivacyCategory::UnknownBlock);
		array_push($strangers, ...$this->findEmptyStrangers($ids($strangers)));
		$strange = $ids($strangers);
		$add('items of unknown purpose', TPrivacyCategory::UnknownBlock, $strangers, 'item', $length($strangers), 'not an item this library knows', function () use ($held, $strange): void {
			$this->blankItems(array_filter($held($strange), static fn (TBMFFItem $item): bool => $item->getLength() > 0));
			$this->overwriteItemText($strange, true);
		});
		$properties = $this->findUnknownProperties();
		$add('item properties of unknown purpose', TPrivacyCategory::UnknownBlock, $properties, 'property', $size($properties), 'not a property this library knows, and none an item needs to be read', fn () => $this->removePropertiesInPlace($properties));
		$spanned = static fn (array $spans): array => array_merge(...array_values($spans));
		$gone = $this->findBoxesThatGo($boxes, $movie);
		[$excess, $elsewhere] = $this->findDataReferences($gone);
		$excess += $this->findPropertyTails() + $this->findHeaderTails($gone);
		// Found again when they go: an association that is removed before then moves them.
		$tails = $this->findAssociationTails();
		$add(self::DefinedExcess, TPrivacyCategory::UnknownBlock, $spanned($excess + $tails), 'run', array_sum(array_column($spanned($excess + $tails), 2)), 'what an item property, a header or a table of a movie, or a reference to media in this file holds past its form', fn () => $this->zeroSpans($excess + $this->findAssociationTails()));
		$reserved = $this->findReservedHeaderData();
		$add(self::ReservedData, TPrivacyCategory::UnknownBlock, $spanned($reserved), 'run', array_sum(array_column($spanned($reserved), 2)), 'what the header of a movie holds where its format reserves the bytes, or QuickTime times that lie outside the movie', fn () => $this->zeroSpans($reserved));
		$add(self::DataReferences, TPrivacyCategory::UnknownBlock, $this->_removeDataReferences ? $spanned($elsewhere) : [], 'reference', array_sum(array_column($spanned($elsewhere), 2)), 'where a track says its media lies outside this file', fn () => $this->zeroSpans($elsewhere));
		$entries = $this->findSampleEntryStrangers($gone);
		$add(self::SampleEntryStrangers, TPrivacyCategory::UnknownBlock, array_merge(...array_column($entries, 1)), 'box', array_sum(array_column(array_merge(...array_column($entries, 1)), 1)), 'not a box this library knows in the description of a track\'s samples, or bytes there that are no box', fn () => $this->blankSampleEntryRuns($entries));
		$tails = $this->findEntryTails();
		$bytes = array_sum(array_map(static fn (array $run): int => $run[1] - $run[0], $tails));
		$add('item entries that hold more than they describe', TPrivacyCategory::UnknownBlock, $tails, 'run', $bytes, 'bytes of the item information that describe no item', fn () => $this->clearEntryTails());
		$prefix = $this->findExifPrefix();
		$add('bytes before the Exif block', TPrivacyCategory::UnknownBlock, $prefix === null ? [] : [$prefix], 'run', strlen((string) $prefix), 'what an Exif item holds between its offset and the block', fn () => $this->clearExifPrefix());
		$add('free space that holds data', TPrivacyCategory::UnknownBlock, $boxes['free'], 'box', $size($boxes['free']), 'bytes left where free space is declared', static function () use ($boxes): void {
			foreach ($boxes['free'] as $box) {
				$box->setPayload(str_repeat("\0", strlen($box->getPayload())));   // the same length: nothing moves
			}
		});
		$unnamed = array_merge(...array_values($this->findUnnamedMediaData()));
		$add('media data no item names', TPrivacyCategory::UnknownBlock, $unnamed, 'run', array_sum(array_column($unnamed, 2)), 'bytes of a media data box, of the item data box or of another box an item is stored in, that no item is stored in', fn () => $this->zeroSpans($this->findUnnamedMediaData()));
		$add('boxes of unknown purpose', TPrivacyCategory::UnknownBlock, $boxes['unknown'], 'box', $size($boxes['unknown']), 'not a box this library knows where it lies, or one that does not read as its type says', $blank($boxes['unknown']));
		$add('uuid boxes of unknown purpose', TPrivacyCategory::UnknownBlock, $boxes['uuid'], 'box', $size($boxes['uuid']), 'not a box this library knows', $blank($boxes['uuid']));
		$bytes = array_sum(array_map(static fn (TBMFFBox $box): int => strlen($box->getRemainder()), $boxes['tails']));
		$add('bytes in a box that are no box', TPrivacyCategory::UnknownBlock, $boxes['tails'], 'box', $bytes, 'what a box that holds boxes ends in after the last of them', fn () => $this->clearTails($boxes['tails']));
		if ($this->getTrailingLength() > 0) {
			$found['data after the last box'] = [
				TPrivacyCategory::TrailingData,
				sprintf('%d bytes that are no box', $this->getTrailingLength()),
				fn () => $this->removeTrailingData(),
			];
		}
		return $found;
	}

	/**
	 * Reports what the file holds that the library does not read
	 * ({@see TImageFile::getUnreadData()}), and the tracks a scrub would remove and cannot:
	 * a track that is no pictures and no sound ({@see trackCategory()}) is taken out with
	 * its samples, and the tables of the movie box are what says where those lie.  Where
	 * they do not -- the movie keeps samples in fragments, the track refers to another
	 * file, a table is cut short, or the samples lie in no media data box -- the track is
	 * kept as it is, whatever is asked, and named here for as long as it is: unlisted with
	 * its samples left behind, it would be in the file still and nothing could say so.
	 * @param int $types The {@see TPrivacyCategory::Unread} kinds to report. Default all three.
	 * @return array<string, string> What is unread, by name, with what it is and its size.
	 */
	public function getUnreadData(int $types = TPrivacyCategory::Unread): array
	{
		return $this->inPass(fn (): array => $this->listUnreadData($types));
	}

	/**
	 * Reports what {@see getUnreadData()} reports, in a pass of its own ({@see inPass()}).
	 * @param int $types The {@see TPrivacyCategory::Unread} kinds to report.
	 * @return array<string, string> What is unread, by name, with what it is and its size.
	 */
	private function listUnreadData(int $types): array
	{
		$unread = parent::getUnreadData($types);
		$kept = $types & TPrivacyCategory::Unread ? $this->locateTracks(self::TrackCategories)[2] : [];
		if ($kept !== []) {
			$unread[self::UnlocatedTracks] = self::describeUnread(count($kept), 'track', array_sum(array_map([self::class, 'lengthOf'], $kept)), 'no pictures and no sound, and kept with its samples: the tables of the movie do not say where those lie in this file');
		}
		$lost = $types & TPrivacyCategory::UnreadCarrier ? [...$this->locateUnreadBoxes()[0][2], ...$this->locateUnreadBoxes()[1][2]] : [];
		if ($lost !== []) {
			$unread[self::UnlocatedData] = self::describeUnread(count($lost), 'box', array_sum(array_map([self::class, 'lengthOf'], $lost)), 'a track or item table of a box not read, whose data the file does not say where all of lies: a scrub takes the box out, and leaves that data where it is');
		}
		if ($types & TPrivacyCategory::UnreadCarrier) {
			[$opaque, $kinds] = $this->findOpaqueBoxes();
			if ($opaque !== []) {
				$unread[self::OpaqueData] = self::describeUnread(count($opaque), 'box', array_sum(array_map([self::class, 'lengthOf'], $opaque)), implode(', ', $kinds) . ': kept, since nothing is shown without it, with whatever else it holds');
			}
		}
		[$pictures, $closed] = $this->findJpegItems();
		foreach ($pictures as $item) {
			foreach ($this->openJpegItem($item)?->getUnreadData($types) ?? [] as $name => $what) {
				$unread[sprintf('image of item %d: %s', $item->getId(), $name)] = $what;
			}
		}
		$inside = $types & TPrivacyCategory::UnreadCarrier ? $this->findPicturesInside($pictures) + $this->_keptShared : [];
		if ($inside !== []) {
			$shared = array_filter($this->getItems(), static fn (TBMFFItem $item): bool => isset($inside[self::idKey($item->getId())]));
			$unread[self::SharedPictures] = self::describeUnread(count($shared), 'item', array_sum(array_map(static fn (TBMFFItem $item): int => $item->getDataLength(), $shared)), 'pictures that are not looked into, stored in the bytes of a JPEG item: what that item holds there of its own stays with them');
		}
		if ($closed !== [] && $types & TPrivacyCategory::UnreadCarrier) {
			$unread[self::UnreadPictures] = self::describeUnread(count($closed), 'item', array_sum(array_map(static fn (TBMFFItem $item): int => $item->getDataLength(), $closed)), 'pictures that are kept, each a JPEG file with whatever metadata it holds of its own: more of them than are opened, longer than may be read, or not read as one');
		}
		return $unread;
	}

	/**
	 * Finds the boxes a picture or a movie is shown by that are in a form that is not
	 * looked into ({@see OpaqueBoxes}), at any depth, but in the boxes that go whole; and
	 * the lists of samples that together hold more than {@see MaxSampleLists} bytes.
	 * @return array{0: TBMFFBox[], 1: string[]} The boxes, and what each kind of them is.
	 */
	private function findOpaqueBoxes(): array
	{
		$found = [];
		$kinds = [];
		$vectors = null;
		$identified = $this->findUnnamedIdentified();
		$gone = $this->findBoxesThatGo();
		$lists = [];
		foreach ($this->walkBoxes($gone) as $box) {
			$type = $box->getType();
			foreach ($type === 'stbl' || $type === 'traf' ? $box->getChildren() : [] as $child) {
				if (!isset($gone[spl_object_id($child)]) && ($child->getType() === 'csgp' || ($type === 'traf' && $child->getType() === 'sdtp'))) {
					$lists[] = $child;
				}
			}
			foreach (isset(self::OpenBoxes[$type]) ? $box->getChildren() : [] as $child) {
				$isKnown = in_array($child->getType(), [...self::OpenBoxes[$type], ...self::PaddingBoxes, TBMFFBox::UuidBox], true);
				if (!$isKnown || ($child->getType() === 'tmcd' && $child->getPayload() !== '' && self::mediaHeaderLength($child) === null)) {
					$found[] = $child;
					$kinds['open'] = 'a box of a kind this library does not know in what says how a track is played';
				}
			}
			$isOpaque = isset(self::OpaqueBoxes[$type]) && match ($type) {
				self::IdentifiedMediaDataBox => isset($identified[spl_object_id($box)]),
				// After the system's identifier and its keys, the length of the data.
				'pssh' => self::numberIn($box->getPayload(), self::numberIn($box->getPayload(), 0, 1) === 0 ? 20 : 24 + 16 * self::numberIn($box->getPayload(), 20, 4), 4) > 0,
				'crgn' => self::numberIn($box->getPayload(), 0, 2) > 10,
				self::SampleEncryptionBox => ($vectors ??= $this->measureSampleEncryption())[spl_object_id($box)] === null,
				default => true,
			};
			if ($isOpaque) {
				$found[] = $box;
				$kinds[$type] = self::OpaqueBoxes[$type];
			}
		}
		if (array_sum(array_map(static fn (TBMFFBox $box): int => $box->getPayloadLength(), $lists)) > self::MaxSampleLists) {
			$found = [...$found, ...$lists];
			$kinds['lists'] = 'what samples are grouped by or depend on, for more samples than are passed over';
		}
		return [$found, array_values($kinds)];
	}

	/**
	 * Tells whether items of the file may count from the identifier of a media data box
	 * ({@see IdentifiedMediaDataBox}) and not from the file, which their data reference says.
	 * Where they do, the places the item location table states are none in such a box: taken
	 * for some, bytes of the picture were zeroed for those of the item that describes it.
	 * @return bool Whether they may.
	 */
	private function countsFromIdentifier(): bool
	{
		$references = $this->getBox(self::MetaBox)?->getChild('dinf')?->getChild(self::DataReferenceBox);
		return $references !== null && str_contains($references->getPayload(), self::IdentifiedReference);
	}

	/**
	 * Finds the media data under an identifier ({@see IdentifiedMediaDataBox}) that holds
	 * anything that no item of the file names, the identifier among it where none names any.  Items and fragments
	 * may count from the identifier and not from the file, and which do is not read, so
	 * what no item names there may be a picture's all the same.
	 * @return array<int, true> The boxes, by object id.
	 */
	private function findUnnamedIdentified(): array
	{
		$identified = array_filter($this->_boxes, static fn (TBMFFBox $box): bool => $box->getType() === self::IdentifiedMediaDataBox);
		$runs = $identified === [] ? [] : ($this->countsFromIdentifier() ? null : $this->readUnnamedRuns());
		$found = [];
		foreach ($runs === null ? $identified : [] as $box) {
			$runs[TBMFFItem::FileConstruction][] = [0, $box->getPayloadLength(), $box, 0];
		}
		foreach ($runs[TBMFFItem::FileConstruction] ?? [] as [$from, $to, $box, $begin]) {
			// The identifier is what an item is stored under, where one is.
			$isNamed = $from > $begin || $to - $begin < $box->getPayloadLength();
			$start = $isNamed ? max($from - $begin, 4) : 0;
			if ($box->getType() === self::IdentifiedMediaDataBox && $to - $begin > $start && $box->holdsData($start, $to - $begin - $start)) {
				$found[spl_object_id($box)] = true;
			}
		}
		return $found;
	}

	/**
	 * Lists the items that are JPEG files, which have segments of their own for all the
	 * metadata such a file holds: the ones a report and a scrub open, one at a time, and
	 * the ones they do not.  No more than {@see MaxFurtherCopies} are opened, so items that
	 * share their bytes cost no more than that many readings of the file.  How many bytes
	 * they are together sets no bound: a scrub may put the clean copy of one elsewhere, and
	 * the next scrub of the longer file then opened one more.
	 * @return array{0: TBMFFItem[], 1: TBMFFItem[]} The items that are opened, and the others.
	 */
	private function findJpegItems(): array
	{
		$layout = null;
		$items = $this->findItemsHoldingData(array_filter($this->getItems(), static fn (TBMFFItem $item): bool => $item->getType() === self::JpegItemType), $layout);
		$opened = [];
		$closed = [];
		foreach ($items as $item) {
			$isRead = count($opened) < static::MaxFurtherCopies && $this->openJpegItem($item) !== null;
			$isRead ? $opened[] = $item : $closed[] = $item;
		}
		return [$opened, $closed];
	}

	/**
	 * Opens an item that is a JPEG file.  Zeros after the end of its image are none of it:
	 * an item of several extents is written with them where it became shorter.
	 * @param TBMFFItem $item The item.
	 * @throws TIOException When the source of a lazy read can no longer be read.
	 * @return ?TJPEG The file; null for one that does not read as one, or that there is
	 *   no room for ({@see allowsOpeningItem()}).
	 */
	private function openJpegItem(TBMFFItem $item): ?TJPEG
	{
		if (!$this->allowsOpeningItem($item) || $item->getDataLength() > (TImageFile::getMaxFileSize() ?? PHP_INT_MAX)) {
			return null;
		}
		$bytes = (string) $this->getItemData($item);
		$image = rtrim($bytes, "\0");
		$bytes = str_ends_with($image, "\xFF\xD9") ? $image : $bytes;
		try {
			$picture = static::JpegClass::isJPEG($bytes) ? static::JpegClass::fromString($bytes) : null;
		} catch (TIOException) {
			return null;   // no JPEG file
		}
		$picture?->setClearProfileHeader($this->getClearProfileHeader());
		return $picture;
	}

	/**
	 * Cleans the items that are JPEG files with the flags of the scrub, each written back
	 * where it lies: its segments are the picture's metadata as much as an Exif item is.
	 * One another picture is stored in the bytes of is written elsewhere, and only the bytes
	 * that are its alone are zeroed ({@see setItemData()}); what stays because the other
	 * picture is stored there is that picture's, and is reported ({@see SharedPictures})
	 * where it is no JPEG file, which is opened and cleaned as one.
	 * @param int $types The {@see TPrivacyCategory} flags to remove.
	 * @return int What was removed from them together.
	 */
	private function clearJpegItems(int $types): int
	{
		$removed = 0;
		foreach ($this->findJpegItems()[0] as $item) {
			$picture = $this->openJpegItem($item);
			$count = (int) $picture?->clearPrivateData($types);
			if ($picture !== null && $count > 0) {
				$this->_keptShared += $this->findPicturesInside([$item]);
				$this->setItemData($item, $picture->toBinary());
				$removed += $count;
			}
		}
		return $removed;
	}

	/**
	 * Finds the pictures that are no JPEG files and are stored in the bytes of items that
	 * are, which are not looked into: what such an item holds there of its own stays with
	 * the picture.
	 * @param TBMFFItem[] $items The items that are JPEG files.
	 * @return array<int, true> The pictures, by id ({@see idKey()}).
	 */
	private function findPicturesInside(array $items): array
	{
		$table = (string) $this->getMetaBox()?->getChild(self::ItemLocationBox)?->getPayload();
		$with = [];
		foreach ($items as $item) {
			$among = [];
			$this->isExtentShared($item, $table, $among);
			$with += $among;
		}
		$linked = $with === [] ? [] : $this->findPictureItems();
		foreach (array_intersect_key($this->_byId, $with) as $key => $item) {
			if ($item->getType() === self::JpegItemType || !$this->isStoredPicture($item, $linked)) {
				unset($with[$key]);
			}
		}
		return array_intersect_key($with, $this->_byId);
	}

	/**
	 * Tells whether a scrub removes the references a movie makes to media in other files.
	 * @return bool Whether it does; false unless {@see setRemoveDataReferences()} asked for it.
	 */
	public function getRemoveDataReferences(): bool
	{
		return $this->_removeDataReferences;
	}

	/**
	 * Says whether a scrub removes the references to media in other files: an entry of a
	 * data reference box (`dref`) that does not say its media is in this file, and so goes
	 * on to say where it is -- a URL, a name, the alias record QuickTime keeps of a file,
	 * with the folders it lay in and the name of its disk.  It does not unless this is
	 * asked for.  The reference is what plays the track: without it a player looks for the
	 * samples in this file, where they are not, and shows nothing of that track or what
	 * happens to lie at those offsets.  So does the name of another file a QuickTime movie
	 * is played from (`rdrf`), which is all such a movie may hold.  It may as well be the name of whoever made the
	 * movie, as a folder is, so {@see getDataReferenceLength()} says how much of it a file
	 * holds.  Asked for, it is an unknown block like any other: {@see getUnreadData()}
	 * reports it and a scrub of {@see TPrivacyCategory::UnknownBlock} zeroes it where it
	 * lies, the entry keeping its length and its flags.
	 * @param bool $value Whether a scrub removes them.
	 */
	public function setRemoveDataReferences(bool $value): void
	{
		$this->_removeDataReferences = $value;
	}

	/**
	 * Returns how much the file holds of references to media in other files, which a scrub
	 * leaves unless {@see setRemoveDataReferences()} says otherwise.
	 * @return int The bytes of them, zero where every track's media is in this file.
	 */
	public function getDataReferenceLength(): int
	{
		return $this->inPass(fn (): int => array_sum(array_column(array_merge(...array_values($this->findDataReferences($this->findBoxesThatGo())[1])), 2)));
	}

	/**
	 * Lists the Adobe `uuid` boxes after the first that are not read as a second copy of
	 * the packet ({@see findFurtherCopies()}): one that does not parse, and each one more
	 * than a scrub reads.  They are boxes found again, and go whole.
	 * @param TBMFFBox[] $packets The boxes after the first, as {@see classifyBoxes()} found them.
	 * @return TBMFFBox[] The ones that are not read.
	 */
	protected function findUnreadPacketBoxes(array $packets): array
	{
		if ($packets === []) {
			return [];
		}
		$read = array_column(array_intersect_key($this->findFurtherCopies(), $this->findReadCopies()), 3);
		return array_values(array_filter($packets, static fn (TBMFFBox $box): bool => !in_array($box, $read, true)));
	}

	/**
	 * Lists the boxes a scrub removes whole, for the readers that look into the boxes
	 * that stay: what one of these holds goes with it, and is found once.
	 * @param ?array{further: TBMFFBox[], packets: TBMFFBox[], unknown: TBMFFBox[], uuid: TBMFFBox[], free: TBMFFBox[], tails: TBMFFBox[], meta: TBMFFBox[], udta: TBMFFBox[]} $boxes
	 *   What {@see classifyBoxes()} found, from a caller that has it.
	 * @param ?TBMFFBox[] $movie What {@see findUnreadMovieBoxes()} found, likewise.
	 * @return array<int, true> The boxes, by object id.
	 */
	private function findBoxesThatGo(?array $boxes = null, ?array $movie = null): array
	{
		$boxes ??= $this->classifyBoxes();
		$movie ??= $this->findUnreadMovieBoxes();
		return array_fill_keys(array_map('spl_object_id', [...$boxes['further'], ...$this->findUnreadPacketBoxes($boxes['packets']), ...$boxes['unknown'], ...$boxes['uuid'], ...$movie]), true);
	}

	/**
	 * Goes through the entries of every data reference box.  An entry opens with a version
	 * and flags, the lowest of which says the media is in this file; such an entry is
	 * defined to hold nothing more, and what it does hold, like what follows the last
	 * entry of the box, is nobody's.  Any other entry says where the media is, and so does
	 * the box in which a QuickTime movie names another file to be played in its place
	 * ({@see MovieReferenceBox}): the same flag, a type, a length and the name, after which
	 * the box holds nothing; and the object descriptor of a movie that says where it is.
	 * @param array<int, true> $gone The boxes that are not looked into ({@see findBoxesThatGo()}).
	 * @throws TIOException When the boxes hold more such runs than the file may have parts.
	 * @return array{0: array<int, array<int, array{0: TBMFFBox, 1: int, 2: int}>>, 1: array<int, array<int, array{0: TBMFFBox, 1: int, 2: int}>>}
	 *   What the entries hold past their definition, and what they say of other files:
	 *   each by box, as the box, where the run begins in its payload and its length, for
	 *   the runs that hold anything but zeros.
	 */
	protected function findDataReferences(array $gone): array
	{
		$found = [[], []];
		$runs = 0;
		foreach ($this->walkBoxes($gone) as $box) {
			$type = $box->getType();
			if (!in_array($type, [self::DataReferenceBox, self::MovieReferenceBox, 'iods'], true)) {
				continue;
			}
			$payload = $box->getPayload();
			$length = strlen($payload);
			if ($type !== self::DataReferenceBox) {
				// The name of the file, as long as the box says it is, and what follows it; or
				// the address of the descriptor, what follows which is found with the headers.
				$from = $type === 'iods' ? 0 : 12;
				$end = $type === 'iods' ? self::measureDescriptor($payload, $from) : min($length, 12 + self::numberIn($payload, 8, 4));
				if ($type === self::MovieReferenceBox) {
					// A length past the box is no length, and a type none knows no type.
					$from = $length - 12 < self::numberIn($payload, 8, 4) ? 8 : $from;
					$from = in_array(substr($payload, 4, 4), self::ReferenceTypes, true) ? $from : 4;
				}
				$isHere = $type === self::MovieReferenceBox && self::numberIn($payload, 3, 1) & 1;
				$parts = [[$from, $from === 0 ? 0 : $end, $isHere ? 0 : 1], [$end, $type === 'iods' ? $end : $length, 0]];
				foreach ($parts as [$begin, $to, $kind]) {
					if (strspn($payload, "\0", $begin, $to - $begin) < $to - $begin) {
						$found[$kind][spl_object_id($box)][] = [$box, $begin, $to - $begin];
					}
				}
				continue;
			}
			$last = min(8, $length);   // past the version, the flags and the count of entries
			foreach (static::BoxClass::scan($payload, $last) as [, , $at, $end]) {
				$from = min($at + 4, $end);
				if (strspn($payload, "\0", $from, $end - $from) < $end - $from) {
					$found[ord($payload[$at + 3] ?? "\0") & 1 ? 0 : 1][spl_object_id($box)][] = [$box, $from, $end - $from];
					$this->assertRows(++$runs);
				}
				$last = $end;
			}
			if (strspn($payload, "\0", $last) < $length - $last) {
				$found[0][spl_object_id($box)][] = [$box, $last, $length - $last];
			}
		}
		return $found;
	}

	/**
	 * Says how long the payload of an item property is defined to be, so that what lies
	 * after that can be told from the property.  The properties of one fixed form are
	 * listed ({@see PropertyLengths}); the bit depths are one byte for each channel; a
	 * colour space stated by its coefficients is seven bytes after its type; the sizes of
	 * the layers of an AV1 picture are three numbers of two bytes each, or of four where
	 * the byte before them says so; and the name of an auxiliary picture ends the property
	 * that states it, unless the name is one that goes on to describe the plane
	 * ({@see AuxiliarySubtypes}).
	 * @param TBMFFBox $property The property.
	 * @return ?int The length; null for a property whose form says nothing of its length.
	 */
	protected static function definedPropertyLength(TBMFFBox $property): ?int
	{
		$type = $property->getType();
		$payload = $property->getPayload();
		if ($type === 'auxC') {
			$name = substr($payload, 4, strcspn(substr($payload, 4), "\0"));
			$describes = array_filter(self::AuxiliarySubtypes, static fn (string $prefix): bool => str_starts_with($name, $prefix));
			return $describes !== [] ? null : 4 + strlen($name) + 1;
		}
		if ($type === 'pixi') {
			return 5 + ord($payload[4] ?? "\0");
		}
		if ($type === 'a1lx') {
			return 1 + 3 * (ord($payload[0] ?? "\0") & 1 ? 4 : 2);
		}
		if ($type === self::ColourBox && str_starts_with($payload, 'nclx')) {
			return 11;
		}
		return self::PropertyLengths[$type] ?? null;
	}

	/**
	 * Finds what the tables of associations hold after the last item they state.
	 * @return array<int, array<int, array{0: TBMFFBox, 1: int, 2: int}>> By table: the box,
	 *   where the run begins in its payload and its length, for the runs that hold anything
	 *   but zeros.
	 */
	private function findAssociationTails(): array
	{
		$spans = [];
		foreach ($this->findAssociationBoxes() as $ipma) {
			$rest = $this->readAssociations($ipma->getPayload())[3];
			if (trim($rest, "\0") !== '') {
				$spans[spl_object_id($ipma)][] = [$ipma, strlen($ipma->getPayload()) - strlen($rest), strlen($rest)];
			}
		}
		return $spans;
	}

	/**
	 * Finds what the item properties hold past the length each is defined to have
	 * ({@see definedPropertyLength()}), but for the ones that go whole
	 * ({@see findUnknownProperties()}).
	 * @return array<int, array<int, array{0: TBMFFBox, 1: int, 2: int}>> By property: the
	 *   property, where the run begins in its payload and its length, for the runs that
	 *   hold anything but zeros.
	 */
	protected function findPropertyTails(): array
	{
		$gone = array_fill_keys(array_map('spl_object_id', $this->findUnknownProperties()), true);
		$spans = [];
		foreach ($this->getPropertyContainer()?->getChildren() ?? [] as $property) {
			$length = strlen($property->getPayload());
			$defined = isset($gone[spl_object_id($property)]) ? $length : min($length, self::definedPropertyLength($property) ?? $length);
			if (strspn($property->getPayload(), "\0", $defined) < $length - $defined) {
				$spans[spl_object_id($property)][] = [$property, $defined, $length - $defined];
			}
		}
		return $spans;
	}

	/**
	 * Says how long the payload of a box of a movie is defined to be, version and flags
	 * included, so that what lies after that can be told from the box.  The headers of one
	 * fixed form are listed by version ({@see HeaderLengths}), the tables by the length of
	 * an entry in each version ({@see TableLengths}), after a count of their entries; a
	 * table of sample sizes holds one only where it states no size for all of them, and
	 * the runs of a fragment and the header of a fragment's track hold the fields their
	 * flags say they hold; and the other tables are gone through ({@see measureTable()}).
	 * @param TBMFFBox $box The box.
	 * @param int $samples How many samples the track or the fragment the box is of has.
	 * @return ?int The length; null for a box of no form this class knows, or of a version
	 *   its type does not have.
	 */
	protected static function definedHeaderLength(TBMFFBox $box, int $samples = 0): ?int
	{
		$type = $box->getType();
		$payload = $box->getPayload();
		$version = ord($payload[0] ?? "\0");
		$flags = (int) unpack('N', "\0" . str_pad(substr($payload, 1, 3), 3, "\0"))[1];
		$count = (int) unpack('N', str_pad(substr($payload, 4, 4), 4, "\0"))[1];
		if (isset(self::HeaderLengths[$type])) {
			return self::HeaderLengths[$type][$version] ?? null;
		}
		if (isset(self::TableLengths[$type])) {
			$entry = self::TableLengths[$type][$version] ?? null;
			return $entry === null ? null : 8 + $count * $entry;
		}
		if ($type === 'stsz' && $version === 0) {
			// After the size every sample has, or none: the count, and then a size for each.
			$count = (int) unpack('N', str_pad(substr($payload, 8, 4), 4, "\0"))[1];
			return 12 + (substr($payload, 4, 4) === "\0\0\0\0" ? 4 * $count : 0);
		}
		if ($type === 'trun' && $version <= 1) {
			// The offset of the data and the flags of the first sample, and for each
			// sample a duration, a size, flags and an offset of its composition time.
			$fields = substr_count(decbin($flags >> 8 & 0xF), '1');
			return 8 + ($flags & 0x1 ? 4 : 0) + ($flags & 0x4 ? 4 : 0) + $count * 4 * $fields;
		}
		if ($type === 'tfhd' && $version === 0) {
			// The offset of the data, then the description, the duration, the size and the
			// flags its samples have unless their run says otherwise.
			return 8 + ($flags & 0x1 ? 8 : 0) + 4 * substr_count(decbin($flags & 0x3A), '1');
		}
		return self::PlainLengths[$type] ?? self::measureTable($type, $payload, $version, $flags, $samples);
	}

	/**
	 * Measures a table of a movie whose length is found by going through what it says: the
	 * sizes of samples in fewer bits than bytes, what samples depend on, how many bits pad
	 * them, their groups, their parts and where what protects them lies; the indexes of
	 * fragments; the language, the object descriptor, the protection systems and the colors
	 * of a movie.  Each step of a walk moves on in the table, and stops at the last entry
	 * that is whole.
	 * @param string $type The type of the box.
	 * @param string $payload What it holds.
	 * @param int $version Its version.
	 * @param int $flags Its flags.
	 * @param int $samples How many samples the track or the fragment the box is of has.
	 * @return ?int The length; null for a box of no form this class knows.
	 */
	private static function measureTable(string $type, string $payload, int $version, int $flags, int $samples): ?int
	{
		$length = strlen($payload);
		$number = static fn (int $at, int $width): int => self::numberIn($payload, $at, $width);
		$count = $number(4, 4);
		switch ($type) {
			case 'stz2':
				return in_array($number(7, 1), [4, 8, 16], true) ? 12 + intdiv($number(8, 4) * $number(7, 1) + 7, 8) : null;
			case 'sdtp':
				return 4 + $samples;
			case 'stdp':
				return 4 + 2 * $samples;
			case 'padb':
				return 8 + intdiv($count + 1, 2);
			case 'stsh':
				return 8 + 8 * $count;
			case 'tfra':
				// The widths of the numbers of a fragment, a run and a sample, in two bits each.
				$sizes = $number(11, 1);
				return 16 + $number(12, 4) * (($version === 1 ? 16 : 8) + ($sizes >> 4 & 3) + ($sizes >> 2 & 3) + ($sizes & 3) + 3);
			case 'sidx':
				$at = $version === 0 ? 24 : 32;
				return $length < $at ? 4 : $at + 12 * $number($at - 2, 2);
			case 'saiz':
				$at = $flags & 1 ? 12 : 4;
				return $at + 5 + ($number($at, 1) === 0 ? $number($at + 1, 4) : 0);
			case 'saio':
				$at = $flags & 1 ? 12 : 4;
				return $at + 4 + $number($at, 4) * ($version === 0 ? 4 : 8);
			case 'sbgp':
				$at = $version === 1 ? 12 : 8;
				return $at + 4 + 8 * $number($at, 4);
			case 'styp':
				return 8 + intdiv(max(0, $length - 8), 4) * 4;   // brands, of four characters each
			case 'ctab':
				return 8 + 8 * ($number(6, 2) + 1);
			case 'crgn':
				return $number(0, 2);   // its length, then a rectangle, and rows where it is none
			case 'csgp':
				return $version === 0 ? self::measureCompactGroups($payload, $flags, $samples) : null;
			case 'elng':
				// A tag of BCP 47, or one with the underscore QuickTime writes in it, as long as
				// the longest that standard counts on (RFC 5646, 4.4.1).
				$end = 4 + strcspn($payload, "\0", min(4, $length));
				return $end <= 39 && preg_match('/^[A-Za-z]{2,3}([-_][A-Za-z0-9]{1,8})*$/D', substr($payload, 4, $end - 4)) === 1 ? $end + 1 : 4;
			case 'pssh':
				// A system's identifier, its keys in version 1, and its data with the length before it.
				$at = 20 + ($version === 0 ? 0 : 4 + 16 * $number(20, 4));
				return $length < $at + 4 ? 4 : $at + 4 + $number($at, 4);
			case 'iods':
				return self::measureDescriptor($payload);
			case 'sgpd':
				return self::measureGroups($payload, $version);
			case 'trep':
			case 'ssix':
			case 'subs':
			case 'leva':
				return self::measureEntries($type, $payload, $version);
			default:
				return null;
		}
	}

	/**
	 * Measures the tables whose entries are not all of one length: the parts of samples,
	 * the levels a file is laid out by, and the properties of a fragmented movie's tracks.
	 * @param string $type The type of the box.
	 * @param string $payload What it holds.
	 * @param int $version Its version.
	 * @return int The length.
	 */
	private static function measureEntries(string $type, string $payload, int $version): int
	{
		$length = strlen($payload);
		if ($type === 'trep') {
			// The track, then how its samples may begin again: one number, or for each of a
			// few groups of them two.
			$within = static::BoxClass::scan($payload, min(8, $length));
			[$child, , $from, $end] = $within->valid() ? $within->current() : ['', 0, 0, 0];
			$groups = self::numberIn($payload, $from, 1) === 0 ? 0 : self::numberIn($payload, $from + 4, 4);
			return $child === 'assp' && $groups <= self::MaxStartupGroups && $end === $from + 8 + 8 * $groups ? $end : 8;
		}
		$count = $type === 'leva' ? self::numberIn($payload, 4, 1) : self::numberIn($payload, 4, 4);
		$at = $type === 'leva' ? 5 : 8;
		// The lengths of what a level is told by, by the kind of it: a group of samples, one
		// with a parameter, tracks, or a part of a track.  Of another kind, it is no level.
		$levels = [4, 8, 0, 0, 4];
		for (; $count > 0; $count--) {
			$next = $at + match ($type) {
				'ssix' => 4 + 4 * self::numberIn($payload, $at, 4),
				'subs' => 6 + ($version === 0 ? 8 : 10) * self::numberIn($payload, $at + 4, 2),
				default => 5 + ($levels[self::numberIn($payload, $at + 4, 1) & 0x7F] ?? $length),
			};
			if ($next > $length) {
				break;
			}
			$at = $next;
		}
		return $at;
	}

	/**
	 * Measures the descriptions of the groups of samples: the kind, the length every
	 * description has, or none, where each states its own, and how many there are.
	 * @param string $payload What the `sgpd` box holds.
	 * @param int $version Its version.
	 * @return ?int The length; null where the box is of a version that does not state the
	 *   lengths and its kind is none of {@see SampleGroupLengths}, or is past version 1,
	 *   whose fields the editions of the format do not agree on.
	 */
	private static function measureGroups(string $payload, int $version): ?int
	{
		$each = $version === 0 ? self::SampleGroupLengths[substr($payload, 4, 4)] ?? null : self::numberIn($payload, 8, 4);
		if ($each === null || $version > 1) {
			return null;
		}
		$at = $version === 0 ? 12 : 16;
		$count = self::numberIn($payload, $at - 4, 4);
		if ($version === 0 || $each > 0) {
			// Both are numbers of four bytes, and their product may be none of eight.
			return $at + ($each > strlen($payload) ? strlen($payload) : $each * $count);
		}
		for (; $count > 0 && $at < strlen($payload); $count--) {
			$at += 4 + self::numberIn($payload, $at, 4);
		}
		return $at;
	}

	/**
	 * Measures the groups of samples in their compact form (ISO/IEC 14496-12, 8.9.5): the
	 * kind, a parameter where the flags say so, and patterns, each with how many samples it
	 * covers, followed by the group of each place in each pattern.  The flags say in how
	 * many bits each of the three numbers is stated.
	 * @param string $payload What the `csgp` box holds.
	 * @param int $flags Its flags.
	 * @param int $samples How many samples there are to be of a group.
	 * @param int &$from Set to where the groups begin.
	 * @return ?int The length; null where the numbers are in no such bits, the patterns run
	 *   past the box, one is longer than the samples it is for, or they are for more samples
	 *   than there are.
	 */
	private static function measureCompactGroups(string $payload, int $flags, int $samples, int &$from = 0): ?int
	{
		[$group, $count, $pattern] = array_map(static fn (int $shift): int => 4 << ($flags >> $shift & 3), [0, 2, 4]);
		$at = $flags & 0x40 ? 12 : 8;
		$patterns = self::numberIn($payload, $at, 4);
		$at += 4;
		$step = intdiv($pattern + $count, 8);
		if ($flags > 0xFF || ($pattern + $count) % 8 !== 0 || $at + $patterns * $step > strlen($payload)) {
			return null;
		}
		$places = 0;
		for ($end = $at + $patterns * $step; $at < $end; $at += $step) {
			$byte = ord($payload[$at]);
			$length = $pattern === 4 ? $byte >> 4 : self::numberIn($payload, $at, intdiv($pattern, 8));
			$covered = $pattern === 4 ? $byte & 15 : self::numberIn($payload, $at + intdiv($pattern, 8), intdiv($count, 8));
			if ($length > $covered) {
				return null;   // places no sample is at
			}
			$places += $length;
			$samples -= $covered;
		}
		$from = $at;
		return $samples < 0 ? null : $at + intdiv($places * $group + 7, 8);
	}

	/**
	 * Tells whether a compact table of the groups of samples ({@see measureCompactGroups()})
	 * names groups that are described, and is the first of its kind where it lies.  A group
	 * is named by its place among the descriptions of its kind, or by none; one described in
	 * the fragment is told from one described in the movie box by the highest bit of the
	 * number, where the flags say so, and is otherwise counted from past 65,536.  Any number
	 * was a group once, and the table then held a text as well as groups.
	 * @param string $payload What the `csgp` box holds, whose length can be measured.
	 * @param array<int, int> $described How many groups are described of each kind, by the
	 *   kind ({@see countGroups()}).
	 * @param array<int, int> $inFragment How many the fragment describes itself.
	 * @param array<int, true> &$told The kinds told where the table lies, this one's added.
	 * @return bool Whether it is.
	 */
	private static function namesGroups(string $payload, array $described, array $inFragment, array &$told): bool
	{
		$kind = self::idKey(self::numberIn($payload, 4, 4));
		$flags = self::numberIn($payload, 0, 4);
		$from = 0;
		$end = (int) self::measureCompactGroups($payload, $flags, PHP_INT_MAX, $from);
		$width = 4 << ($flags & 3);
		// One bit of the number, or its being past what two bytes state, says where to look.
		$split = $flags & 0x80 ? 1 << ($width - 1) : 0x10000;
		$groups = substr($payload, $from, $end - $from);
		// Numbers of a byte or less are looked at once each, however many samples name them.
		$numbers = $width <= 8 ? array_keys(count_chars($groups, 1)) : self::readNumbers($groups, intdiv($width, 8));
		$isFirst = !isset($told[$kind]);
		$told[$kind] = true;
		foreach ($isFirst ? $numbers : [] as $number) {
			foreach ($width === 4 ? [$number >> 4, $number & 15] : [$number] as $group) {
				$isKnown = $group < $split ? $group <= ($described[$kind] ?? 0) : $group > $split && $group - $split <= ($inFragment[$kind] ?? 0);
				if (!$isKnown) {
					return false;
				}
			}
		}
		return $isFirst;
	}

	/**
	 * Goes through the numbers of a table of them.
	 * @param string $bytes The table.
	 * @param int $width How many bytes state each.
	 * @return \Generator<int, int> The numbers.
	 */
	private static function readNumbers(string $bytes, int $width): \Generator
	{
		for ($at = 0; $at < strlen($bytes); $at += $width) {
			yield self::numberIn($bytes, $at, $width);
		}
	}

	/**
	 * Counts the groups of samples that are described among some boxes, by their kind: as
	 * many as a table states, and no more than what it holds has room for.
	 * @param TBMFFBox[] $boxes The tables of a track or the boxes of the fragment of one.
	 * @return array<int, int> The groups, by the kind as {@see idKey()} gives it.
	 */
	private static function countGroups(array $boxes): array
	{
		$groups = [];
		foreach ($boxes as $box) {
			if ($box->getType() === 'sgpd') {
				$payload = $box->getPayload();
				$version = self::numberIn($payload, 0, 1);
				$at = $version === 0 ? 12 : 16;   // the count is the last number ahead of the descriptions
				$count = self::numberIn($payload, $at - 4, 4);
				// In version 1 each is as long as is said for all, or says its own length.
				$least = $version === 1 ? (self::numberIn($payload, 8, 4) ?: 4) : 1;
				$kind = self::idKey(self::numberIn($payload, 4, 4));
				$groups[$kind] = max($groups[$kind] ?? 0, min($count, intdiv(max(0, strlen($payload) - $at), $least)));
			}
		}
		return $groups;
	}

	/**
	 * Counts the groups of samples the movie box describes, by their kind: of each, the most
	 * any track describes.
	 * @return array<int, int> The groups, as {@see countGroups()} gives them.
	 */
	private function countMovieGroups(): array
	{
		$groups = [];
		foreach ($this->getBox(self::MovieBox)?->getChildren() ?? [] as $track) {
			$tables = $track->getChild('mdia')?->getChild('minf')?->getChild('stbl')?->getChildren() ?? [];
			foreach (self::countGroups($tables) as $kind => $count) {
				$groups[$kind] = max($groups[$kind] ?? 0, $count);
			}
		}
		return $groups;
	}

	/**
	 * Says how many boxes of a type may lie among some boxes, for the types that may be there
	 * more than once and not without end: the files a movie names to be played in its place,
	 * and the properties of a track, for each track the fragments are of, once however many
	 * boxes name it.
	 * @param TBMFFBox[] $boxes The boxes.
	 * @return array<string, int> The most of each such type.
	 */
	private static function countAllowed(array $boxes): array
	{
		$tracks = [];
		foreach ($boxes as $box) {
			if ($box->getType() === 'trex') {
				$tracks[self::idKey(self::numberIn($box->getPayload(), 4, 4))] = true;
			}
		}
		return ['rmda' => self::MaxMovieReferences, 'trep' => count($tracks)];
	}

	/**
	 * Tells whether a box that is kept for what a movie is played by is in the form its
	 * format gives it ({@see FormBoxes}): as long as it says it is, with zeros where its
	 * flags are defined to be none, and the numbers it can hold.  Such a box is known for
	 * its form alone, and text in the place of it is no such box.
	 * @param TBMFFBox $box The box.
	 * @param int $samples How many samples the boxes that lie where it does are for
	 *   ({@see countSamples()}).
	 * @return bool Whether it is.
	 */
	private static function isInForm(TBMFFBox $box, int $samples): bool
	{
		$type = $box->getType();
		if ($type === 'rmda') {
			// A file named to be played: without the name, nothing else in it says anything.
			$names = array_filter($box->getChildren(), static fn (TBMFFBox $child): bool => $child->getType() === self::MovieReferenceBox && self::isInForm($child, 0));
			return $names !== [];
		}
		$payload = $box->getPayload();
		if ($type === self::MovieReferenceBox) {
			return strlen($payload) >= 12 && self::numberIn($payload, 0, 4) <= 1;   // the flags, a type and the length of the reference
		}
		$isOpen = match ($type) {
			'rmdr', 'rmcs', 'rmcd' => str_starts_with($payload, "\0\0\0\0"),
			// The version is asked for as it is, or behind a mask.
			'rmvc' => str_starts_with($payload, "\0\0\0\0") && self::numberIn($payload, 16, 2) <= 1,
			'crgn' => self::numberIn($payload, 0, 2) >= 10,
			'ctab' => self::isColorTable($payload),
			'stps' => self::isSampleList($payload, $samples),
			'sdtp' => self::isDependencyList(substr($payload, 4, $samples)),
			default => true,
		};
		return $isOpen && (self::definedHeaderLength($box, $samples) ?? PHP_INT_MAX) <= strlen($payload);
	}

	/**
	 * Tells whether bytes are the color table of a QuickTime movie: a seed of zero, flags,
	 * and colors, no more than a screen of eight bits a pixel shows, each a number that is
	 * zero or the place of the color in the table, and three intensities.
	 * @param string $payload What the `ctab` box holds.
	 * @return bool Whether they are.
	 */
	private static function isColorTable(string $payload): bool
	{
		$last = self::numberIn($payload, 6, 2);
		if (self::numberIn($payload, 0, 4) !== 0 || !in_array(self::numberIn($payload, 4, 2), [0, 0x8000], true) || $last > 0xFF) {
			return false;
		}
		$count = min($last + 1, intdiv(strlen($payload), 8));
		for ($i = 0; $i < $count && in_array(self::numberIn($payload, 8 + 8 * $i, 2), [0, $i], true); $i++);
		return $i === $count;
	}

	/**
	 * Tells whether a table names samples of its track, each after the one before it.
	 * @param string $payload What the box holds: a version and flags, a count and numbers.
	 * @param int $samples How many samples the track has.
	 * @return bool Whether it does, as far as the count goes.
	 */
	private static function isSampleList(string $payload, int $samples): bool
	{
		$count = min(self::numberIn($payload, 4, 4), intdiv(strlen($payload), 4) - 2);
		$last = 0;
		for ($i = 0; $i < $count; $i++) {
			$number = self::numberIn($payload, 8 + 4 * $i, 4);
			if ($number <= $last || $number > $samples) {
				return false;
			}
			$last = $number;
		}
		return true;
	}

	/**
	 * Tells whether bytes say what samples depend on, one for each: whether others depend
	 * on it, whether it depends on others and whether it is coded twice, each a number of
	 * two bits that is never three.
	 * @param string $bytes The bytes.
	 * @return bool Whether they do.
	 */
	private static function isDependencyList(string $bytes): bool
	{
		foreach (array_keys(count_chars($bytes, 1)) as $byte) {
			if (($byte & 0x03) === 0x03 || ($byte & 0x0C) === 0x0C || ($byte & 0x30) === 0x30) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Measures what the samples of each protected track are decrypted by (`senc`, ISO/IEC
	 * 23001-7, 7.2), in the tables of a track, in the track itself and in a fragment of
	 * one: for no more samples than are there, and with the vectors its description states
	 * the length of ({@see findVectorLengths()}).
	 * @return array<int, ?int> By box: how long what it is defined to hold is, null for a
	 *   box in no form of this.
	 */
	private function measureSampleEncryption(): array
	{
		$found = [];
		$inMovie = null;
		foreach ($this->walkBoxes() as $holder) {
			$isFragment = $holder->getType() === 'traf';
			if ((!$isFragment && $holder->getType() !== self::TrackBox) || !$holder->getIsContainer()) {
				continue;
			}
			$table = $isFragment ? $holder : $holder->getChild('mdia')?->getChild('minf')?->getChild('stbl');
			$tables = $table?->getChildren() ?? [];
			$boxes = array_filter($isFragment ? $tables : [...$holder->getChildren(), ...$tables], static fn (TBMFFBox $box): bool => $box->getType() === self::SampleEncryptionBox);
			if ($boxes === []) {
				continue;
			}
			$samples = self::countSamples($tables);
			$vectors = $isFragment ? ($inMovie ??= $this->findVectorLengths()) : self::readVectorLengths($table);
			$isStated = $vectors !== null && !self::isGroupedByKey($tables);
			foreach ($boxes as $box) {
				$found[spl_object_id($box)] = self::measureVectors($box->getPayload(), $samples, $isStated ? $vectors : [0, 8, 16], $isStated);
			}
		}
		return $found;
	}

	/**
	 * Measures a list of what samples are decrypted by: how many samples there are, and for
	 * each its initialization vector and, where the flags say so, the parts of it that are
	 * protected.
	 * @param string $payload What the `senc` box holds.
	 * @param int $samples How many samples there are.
	 * @param int[] $vectors The lengths a vector may have.
	 * @param bool $isStated Whether the file states those lengths.  Where it does not, only a
	 *   list that ends where the box does is one: what follows a shorter one may be vectors.
	 * @return ?int The length, the longest within the box; null for a box in no form of this.
	 */
	private static function measureVectors(string $payload, int $samples, array $vectors, bool $isStated): ?int
	{
		$length = strlen($payload);
		$flags = self::numberIn($payload, 0, 4);
		$count = self::numberIn($payload, 4, 4);
		$found = null;
		foreach ($flags & ~2 || $count > $samples ? [] : $vectors as $vector) {
			$at = 8 + ($flags === 0 ? $count * $vector : 0);
			for ($i = $flags === 0 ? $count : 0; $i < $count && $at <= $length; $i++) {
				// Its vector, how many parts it has, and six bytes for each: two at least.
				$at += $vector + 2 + 6 * self::numberIn($payload, $at + $vector, 2);
			}
			$found = $at === $length || ($isStated && $at < $length) ? max($found ?? 0, $at) : $found;
		}
		return $found;
	}

	/**
	 * Tells whether samples are given a key, and vectors of a length, of their own by the
	 * group they are in (`seig`).
	 * @param TBMFFBox[] $tables The boxes that lie beside what the samples are decrypted by.
	 * @return bool Whether any are.
	 */
	private static function isGroupedByKey(array $tables): bool
	{
		foreach ($tables as $box) {
			if ($box->getType() === 'sgpd' && substr($box->getPayload(), 4, 4) === 'seig') {
				return true;
			}
		}
		return false;
	}

	/**
	 * Reads how long the initialization vectors of the samples of a track are, from the
	 * descriptions of them (`tenc`).
	 * @param ?TBMFFBox $table The tables of the track (`stbl`).
	 * @return int[] The lengths; none for a track no description of which states one.
	 */
	private static function readVectorLengths(?TBMFFBox $table): array
	{
		$found = [];
		$payload = (string) $table?->getChild('stsd')?->getPayload();
		for ($at = strpos($payload, 'tenc'); $at !== false; $at = strpos($payload, 'tenc', $at + 4)) {
			$found[self::numberIn($payload, $at + 11, 1)] = true;
		}
		return array_values(array_intersect([0, 8, 16], array_keys($found)));
	}

	/**
	 * Finds how long the initialization vectors of the samples in the fragments of the
	 * movie are.
	 * @return ?int[] The lengths its tracks state; null for a file that holds the fragments
	 *   and not the movie box they are of, or one whose tracks give samples keys by group.
	 */
	private function findVectorLengths(): ?array
	{
		$movie = $this->getBox(self::MovieBox);
		$found = [];
		foreach ($movie?->getChildren() ?? [] as $trak) {
			$table = $trak->getIsContainer() ? $trak->getChild('mdia')?->getChild('minf')?->getChild('stbl') : null;
			if (self::isGroupedByKey($table?->getChildren() ?? [])) {
				return null;
			}
			array_push($found, ...self::readVectorLengths($table));
		}
		return $movie === null ? null : array_unique($found);
	}

	/**
	 * Measures the object descriptor of a movie (ISO/IEC 14496-1): a tag, a length of up to
	 * four bytes, an identifier with its flags, the profiles the movie is of, and then the
	 * tracks it is made of, each a descriptor of its own.
	 * @param string $payload What the `iods` box holds.
	 * @param int &$address Set to where the address begins, of one that says where it is
	 *   and not what it is.
	 * @return int The length of what is one, version and flags included; those alone where
	 *   there is none.
	 */
	private static function measureDescriptor(string $payload, int &$address = 0): int
	{
		$read = static function (int $at) use ($payload): array {
			$size = 0;
			$from = $at + 1;
			do {
				$byte = self::numberIn($payload, $from++, 1);
				$size = $size << 7 | $byte & 0x7F;
			} while ($byte & 0x80 && $from < $at + 5);
			return [self::numberIn($payload, $at, 1), $from, min($from + $size, strlen($payload))];
		};
		[$tag, $at, $end] = $read(4);
		$hasProfiles = in_array($tag, [0x02, 0x10], true);
		if ((!$hasProfiles && !in_array($tag, [0x01, 0x11], true)) || $end < $at + 2) {
			return 4;
		}
		if (self::numberIn($payload, $at + 1, 1) & 0x20) {
			// One that says where it is, in place of the profiles: a length and the address.
			$address = min($end, $at + 3);
			return $end < $at + 3 ? 4 : min($end, $address + self::numberIn($payload, $at + 2, 1));
		}
		$at += $hasProfiles ? 7 : 2;
		while ($at < $end) {
			[$tag, $body, $next] = $read($at);
			if ($tag !== 0x0E || $next !== $body + 4) {
				break;
			}
			$at = $next;
		}
		return $at;
	}

	/**
	 * Reads a big-endian number where it lies.
	 * @param string $bytes The bytes.
	 * @param int $at Where it begins.
	 * @param int $width How many bytes state it, four at most.
	 * @return int The number; what is past the end of the bytes is read as zeros.
	 */
	private static function numberIn(string $bytes, int $at, int $width): int
	{
		return (int) unpack('N', str_pad(str_pad(substr($bytes, $at, $width), $width, "\0"), 4, "\0", STR_PAD_LEFT))[1];
	}

	/**
	 * Counts the samples of a track, or of the fragment of one.
	 * @param TBMFFBox[] $tables The tables of the track (what `stbl` holds) or the runs of
	 *   the fragment (what `traf` holds).
	 * @return int The samples.
	 */
	private static function countSamples(array $tables): int
	{
		$samples = 0;
		foreach ($tables as $box) {
			$samples += match ($box->getType()) {
				'stsz', 'stz2' => self::numberIn($box->getPayload(), 8, 4),
				'trun' => self::numberIn($box->getPayload(), 4, 4),
				default => 0,
			};
		}
		return $samples;
	}

	/**
	 * Says how long a box in the header of QuickTime's own media is ({@see MediaHeaderLengths}):
	 * that of a timecode holds one box, which ends in the name of the font it is shown in,
	 * behind its length.
	 * @param TBMFFBox $box The box.
	 * @return ?int The length; null for a box of no form this class knows.
	 */
	private static function mediaHeaderLength(TBMFFBox $box): ?int
	{
		$payload = $box->getPayload();
		if ($box->getType() === 'tmcd' && strlen($payload) > 32 && substr($payload, 4, 4) === 'tcmi') {
			return 33 + ord($payload[32]);
		}
		return self::MediaHeaderLengths[$box->getType()] ?? null;
	}

	/**
	 * Finds what the headers and the tables of a movie hold past the length each is
	 * defined to have ({@see definedHeaderLength()}), but in the boxes that go whole.
	 * @param array<int, true> $gone The boxes that are not looked into ({@see findBoxesThatGo()}).
	 * @return array<int, array<int, array{0: TBMFFBox, 1: int, 2: int}>> By box: the box,
	 *   where the run begins in its payload and its length, for the runs that hold
	 *   anything but zeros.
	 */
	protected function findHeaderTails(array $gone): array
	{
		$spans = [];
		$types = array_fill_keys([...array_keys(self::HeaderLengths), ...array_keys(self::TableLengths), ...array_keys(self::PlainLengths), ...self::MeasuredBoxes], true);
		$samples = 0;
		$vectors = null;
		foreach ($this->walkBoxes($gone) as $box) {
			// A box of boxes is come to ahead of those in it: what follows a table of samples
			// is of that table's samples.
			$samples = in_array($box->getType(), ['stbl', 'traf'], true) ? self::countSamples($box->getChildren()) : $samples;
			foreach ($box->getType() === 'gmhd' ? $box->getChildren() : [] as $child) {
				$defined = self::mediaHeaderLength($child) ?? PHP_INT_MAX;
				$length = strlen($child->getPayload());
				if ($defined < $length && strspn($child->getPayload(), "\0", $defined) < $length - $defined) {
					$spans[spl_object_id($child)][] = [$child, $defined, $length - $defined];
				}
			}
			// Asked of the boxes of a known form alone: a media data box may be left in its source.
			$defined = isset($types[$box->getType()]) && !$box->getIsContainer() ? self::definedHeaderLength($box, $samples) : null;
			if ($box->getType() === self::SampleEncryptionBox) {
				$defined = ($vectors ??= $this->measureSampleEncryption())[spl_object_id($box)];
			}
			$length = $defined === null ? 0 : strlen($box->getPayload());
			if ($defined !== null && $defined < $length && strspn($box->getPayload(), "\0", $defined) < $length - $defined) {
				$spans[spl_object_id($box)][] = [$box, $defined, $length - $defined];
			}
		}
		return $spans;
	}

	/**
	 * Finds the fields of the header of a movie that hold what their definition does not
	 * allow.  In the base format six numbers after the matrix are reserved and are zeros;
	 * QuickTime gives them to the times of a preview, of a poster frame, of a selection and
	 * of the current place in the movie, each of which lies within the movie, so that one
	 * past its end -- or a preview or a selection that runs past it -- is not a time.
	 * @return array<int, array<int, array{0: TBMFFBox, 1: int, 2: int}>> By box: the box,
	 *   where the run begins in its payload and its length.
	 */
	protected function findReservedHeaderData(): array
	{
		$header = $this->getBox(self::MovieBox)?->getChild('mvhd');
		$payload = (string) $header?->getPayload();
		$version = ord($payload[0] ?? "\0");
		if ($header === null || $version > 1 || strlen($payload) < self::HeaderLengths['mvhd'][$version]) {
			return [];
		}
		// After the times of making and of change, the timescale and the duration; then
		// the rate, the volume, ten reserved bytes and the matrix.
		$at = $version === 1 ? 84 : 72;
		$times = array_values(unpack('N6', substr($payload, $at, 24)));
		$duration = $version === 1 ? (int) unpack('J', substr($payload, 24, 8))[1] : (int) unpack('N', substr($payload, 16, 4))[1];
		$isQuickTime = in_array($this->getBrand(), ['qt  ', ''], true);
		$fits = $isQuickTime && $times[0] + $times[1] <= $duration && $times[2] <= $duration
			&& $times[3] + $times[4] <= $duration && $times[5] <= $duration;
		return $fits || array_sum($times) === 0 ? [] : [spl_object_id($header) => [[$header, $at, 24]]];
	}

	/**
	 * Says how many bytes the description of a track's samples takes before the boxes it
	 * may go on to hold: the fields every description has, then those of a picture, those
	 * of a timecode or those of sound, which QuickTime writes in two longer forms as well.
	 * @param string $handler The handler of the track, one {@see SampleEntryBoxes} names.
	 * @param string $payload What the `stsd` box holds.
	 * @param int $at Where the description begins in it.
	 * @return int The length of its own fields, from where it begins.
	 */
	protected static function sampleEntryFieldsLength(string $handler, string $payload, int $at): int
	{
		if ($handler !== 'soun') {
			// A timecode states its flags, its time scale, the length of a frame and how many make a second.
			return $handler === 'tmcd' ? 34 : 86;
		}
		// The version of the box says the ISO form of version 1, which is as long as version 0.
		$version = ord($payload[0]) === 0 ? (int) unpack('n', substr($payload, $at + 16, 2) . "\0\0")[1] : 0;
		return [1 => 52, 2 => 72][$version] ?? 36;
	}

	/**
	 * Measures the palette a picture's description of samples may hold ahead of its boxes:
	 * where the last of its fields, the number of a color table, is zero, the table follows
	 * -- a seed, flags, the index of the last color, and eight bytes a color, as QuickTime
	 * lays out one of the pictures of 8 bits and fewer.  Read as boxes, its colors were
	 * taken for some of unknown purpose and zeroed, and the picture was shown black.
	 * @param string $payload What the `stsd` box holds.
	 * @param int $at Where the fields of the description end.
	 * @param int $end Where the description ends.
	 * @return int The length of the palette; none where there is none.
	 */
	private static function paletteLength(string $payload, int $at, int $end): int
	{
		$length = 8 + 8 * (self::numberIn($payload, $at + 6, 2) + 1);
		// The flags lie where the type of a box begins, and are no two characters of one.
		$isStated = self::numberIn($payload, $at - 2, 2) === 0 && in_array(self::numberIn($payload, $at + 4, 2), [0, 0x8000], true);
		return $isStated && $at + $length <= $end ? $length : 0;
	}

	/**
	 * Finds what the descriptions of a track's samples hold that no codec has there: after
	 * its own fields a description is boxes -- how the coding is configured, how the
	 * picture is sized and coloured -- and a writer can put one of any type among them.  A
	 * box of a type this class does not know there ({@see SampleEntryBoxes}), padding that
	 * holds data and the few bytes after the last box are found, in the tracks of pictures,
	 * of sound and of timecode: the tracks a scrub of everything keeps.  A description
	 * whose boxes do not end where it does is not what it was taken for, and is left as it
	 * is, like those of every other kind of track, which goes whole ({@see trackCategory()}).
	 * @param array<int, true> $gone The boxes that are not looked into ({@see findBoxesThatGo()}).
	 * @throws TIOException When the descriptions hold more such runs than the file may have parts.
	 * @return array<int, array{0: TBMFFBox, 1: array<int, array{0: int, 1: int, 2: bool}>}>
	 *   For each `stsd` box that holds any: the box, and the runs in its payload in the
	 *   order they lie, each as where it begins, its length, and whether it is a whole box.
	 */
	protected function findSampleEntryStrangers(array $gone): array
	{
		$found = [];
		$count = 0;
		foreach ($this->walkBoxes($gone) as $media) {
			$handler = $media->getType() === 'mdia' ? substr((string) $media->getChild(self::HandlerBox)?->getPayload(), 8, 4) : '';
			$table = $media->getType() === 'mdia' ? $media->getChild('minf')?->getChild('stbl')?->getChild('stsd') : null;
			$payload = (string) $table?->getPayload();
			// A track whose handler is of no known type is what its descriptions say it is.
			if (!isset(self::SampleEntryBoxes[$handler])) {
				$handler = self::handlerOfEntries(array_column(iterator_to_array(static::BoxClass::scan($payload, min(8, strlen($payload))), false), 0));
			}
			$known = self::SampleEntryBoxes[$handler] ?? null;
			if ($table === null || $known === null) {
				continue;
			}
			$runs = [];
			// Past the version, the flags and the count: each description states its length.
			for ($at = 8; $at + 16 <= strlen($payload); $at += $size) {
				$size = (int) unpack('N', substr($payload, $at, 4))[1];
				if ($size < 16 || $at + $size > strlen($payload)) {
					break;
				}
				$end = $at + $size;
				$last = $at + self::sampleEntryFieldsLength($handler, $payload, $at);
				$last += in_array($handler, self::PictureHandlers, true) ? self::paletteLength($payload, $last, $end) : 0;
				$held = [];
				foreach ($last > $end ? [] : static::BoxClass::scan($payload, $last, $end) as [$type, $begin, $bodyAt, $boxEnd]) {
					if (!in_array($type, $known, true)) {
						$held[] = [$begin, $boxEnd - $begin, true];
					} elseif (in_array($type, self::PaddingBoxes, true) && strspn($payload, "\0", $bodyAt, $boxEnd - $bodyAt) < $boxEnd - $bodyAt) {
						$held[] = [$bodyAt, $boxEnd - $bodyAt, false];
					}
					$last = $boxEnd;
				}
				if ($end - $last >= self::MinimumBox) {
					continue;   // its boxes do not end where it does: not the description it was taken for
				}
				if ($last < $end && strspn($payload, "\0", $last, $end - $last) < $end - $last) {
					$held[] = [$last, $end - $last, false];
				}
				$this->assertRows($count += count($held));
				array_push($runs, ...$held);
			}
			if ($runs !== []) {
				$found[] = [$table, $runs];
			}
		}
		return $found;
	}

	/**
	 * Empties what {@see findSampleEntryStrangers()} found, where it lies: a box becomes
	 * free space of the same length, which every reader steps over, and bytes that are no
	 * box become zeros, so the description keeps its length and nothing after it moves.
	 * Each table is written once for all of its runs.
	 * @param array<int, array{0: TBMFFBox, 1: array<int, array{0: int, 1: int, 2: bool}>}> $found
	 *   The runs, by the box holding them.
	 */
	protected function blankSampleEntryRuns(array $found): void
	{
		foreach ($found as [$table, $runs]) {
			$payload = $table->getPayload();
			$parts = [];
			$at = 0;
			foreach ($runs as [$from, $length, $isBox]) {
				$header = $isBox ? pack('N', $length) . self::FreeBox : '';
				$parts[] = substr($payload, $at, $from - $at);
				$parts[] = $header . str_repeat("\0", $length - strlen($header));
				$at = $from + $length;
			}
			$parts[] = substr($payload, $at);
			$table->setPayload(implode('', $parts));
		}
	}

	/**
	 * Returns how many bytes the file holds after its last box that are no box and that
	 * no item is stored in, where they hold anything: a still may keep an item's bytes
	 * there, and those are the item's, while the bytes around them are no more named for
	 * being beside them ({@see findUnnamedRemainder()}).  A movie, or a file whose item
	 * location table does not say where everything lies, shows nothing either way, and
	 * all of its bytes there are counted.
	 * A run of them that is zeros is nothing, and is not counted.
	 * @return int The length in bytes; none when there are no such bytes or they are zeros.
	 */
	public function getTrailingLength(): int
	{
		$length = 0;
		foreach ($this->findUnnamedRemainder() as [$from, $to]) {
			if (strspn($this->_remainder, "\0", $from, $to - $from) < $to - $from) {
				$length += $to - $from;
			}
		}
		return $length;
	}

	/**
	 * Finds the runs of the bytes after the last box that no item is stored in.  An item
	 * is stored where an extent of the row it is located by lies in the file; a row that
	 * locates no item, and an extent in the item data box, names nothing here, and a row
	 * that locates no item is not read: wherever it says, it cannot make a picture stored
	 * there trailing data.  Where the extents that lie there are more than the file may be
	 * read for, what lies between them is taken to be named as well.
	 * @return array<int, array{0: int, 1: int}> Where each run begins and ends, counted
	 *   from the first byte after the last box: the whole of them in a file that is not a
	 *   still or whose item location table does not say where everything lies.
	 */
	protected function findUnnamedRemainder(): array
	{
		$length = strlen($this->_remainder);
		$iloc = $this->getBox(self::MetaBox)?->getChild(self::ItemLocationBox);
		$from = array_sum(array_map([self::class, 'lengthOf'], $this->_boxes));
		$named = [];
		$counted = 0;
		$isKnown = $this->getIsStill();
		foreach ($length === 0 || $iloc === null || !$isKnown ? [] : $this->walkExtents($iloc->getPayload()) as $extent) {
			if ($extent === null) {
				$isKnown = false;
				break;
			}
			[, $construction, $begin, $end, $isFirst] = $extent;
			if ($construction !== TBMFFItem::FileConstruction || $end <= $from) {
				continue;
			}
			$range = [max(0, $begin - $from), min($length, $end - $from)];
			$last = count($named) - 1;
			// One that goes on from the one before it is joined to it, and is none more.
			if ($last >= 0 && ($range[0] === $named[$last][1] || !$this->allowsRows($counted + 1))) {
				// So is one more than may be held, with all that lies between: bytes no item
				// names are left there for the picture's sake, and are not reported.
				$named[$last] = [min($range[0], $named[$last][0]), max($range[1], $named[$last][1])];
				continue;
			}
			$named[] = $range;
			$counted += $isFirst ? 0 : 1;
		}
		if (!$isKnown) {
			return $length === 0 ? [] : [[0, $length]];
		}
		return self::findGaps(self::mergeRanges($named), 0, $length);
	}

	/**
	 * Returns what the file holds after its last box that is no box: bytes appended to
	 * it, or the beginning of a box that was cut off.
	 * @return string The bytes, empty when the file ends with its last box.
	 */
	public function getTrailingData(): string
	{
		return $this->_remainder;
	}

	/**
	 * Removes the bytes after the last box that {@see getTrailingLength()} counts: what
	 * follows the last byte an item is stored in is cut off, and what lies before it and
	 * no item is stored in becomes zeros, so the item's bytes stay where they are
	 * ({@see zeroRemainder()}).  Nothing before them moves.
	 * @return bool Whether there were any to remove.
	 */
	public function removeTrailingData(): bool
	{
		if ($this->getTrailingLength() === 0) {
			return false;
		}
		$runs = $this->findUnnamedRemainder();
		$length = strlen($this->_remainder);
		if (end($runs)[1] === $length) {
			$length = array_pop($runs)[0];
		}
		$parts = [];
		$at = 0;
		foreach ($runs as [$from, $to]) {
			$parts[] = substr($this->_remainder, $at, $from - $at) . str_repeat("\0", $to - $from);
			$at = $to;
		}
		$parts[] = substr($this->_remainder, $at, $length - $at);
		$this->_remainder = implode('', $parts);
		return true;
	}

	/**
	 * Makes free space of what boxes that hold boxes end in after their last one.  Eight
	 * bytes or more become a `free` box of that length -- left as zeros, they would be
	 * read as a box of no type that runs to the end.  Fewer cannot be a box, and are
	 * zeroed where they lie.  Either way the box keeps its length.
	 * @param TBMFFBox[] $boxes The boxes, as {@see classifyBoxes()} found them.
	 */
	protected function clearTails(array $boxes): void
	{
		foreach ($boxes as $box) {
			$length = strlen($box->getRemainder());
			$box->setRemainder(str_repeat("\0", $length < self::MinimumBox ? $length : 0));
			if ($length >= self::MinimumBox) {
				$box->addChild($this->freeBox($length - self::MinimumBox));
			}
		}
	}

	/**
	 * Lists the keys of keyed metadata that are of no purpose this class knows, in every
	 * `meta` box that holds any, and counts the values whose number names no key.
	 * @return array{0: string[], 1: int} The keys, and the number of such values.
	 */
	protected function findUnknownKeys(): array
	{
		$keys = [];
		$dangling = 0;
		foreach ($this->classifyBoxes()[self::MetaBox] as $meta) {
			$keyed = $this->readKeyedMetadata($meta);
			foreach ($keyed === null ? [] : $this->classifyKeys($keyed) as $number => $category) {
				if ($category === TPrivacyCategory::UnknownBlock) {
					$keys[] = $keyed['names'][$number];
				}
			}
			$dangling += $keyed['dangling'] ?? 0;
		}
		return [$keys, $dangling];
	}

	/**
	 * Lists the item properties of no type this class knows ({@see KnownProperties}) that
	 * no item says it cannot be read without.  One an item marks essential is what a
	 * reader has to understand to show that item -- the configuration of a coding this
	 * class has no name for -- and is kept.  The name of an auxiliary picture is text of
	 * its writer's choosing, and names nothing where no item is the picture so named, and a
	 * colour information box of a type the format does not define ({@see ColourTypes})
	 * says nothing a reader can use: such a property is of unknown purpose as well.
	 *
	 * While a scrub runs, the items it takes out of the tables need nothing any more: the
	 * thumbnails, where those are asked for, and the items past the part ceiling with the
	 * unread carriers.  What only they needed goes in the same scrub; judged with them
	 * there, it was found by the next.
	 * @return TBMFFBox[] The properties.
	 */
	protected function findUnknownProperties(): array
	{
		$going = $this->_scrubTypes & TPrivacyCategory::Thumbnail ? $this->findThumbnailItems() : [];
		if ($this->_scrubTypes & TPrivacyCategory::UnreadCarrier) {
			array_push($going, ...array_map(static fn (array $entry): int => $entry[0]->getId(), $this->findItemsPastCeiling()));
		}
		$essential = $this->readProperties(array_fill_keys(array_map([self::class, 'idKey'], $going), true));
		$unknown = [];
		foreach ($this->getPropertyContainer()?->getChildren() ?? [] as $index => $property) {
			$isKnown = match ($property->getType()) {
				'auxC' => isset($essential[$index + 1]),
				self::ColourBox => in_array(substr($property->getPayload(), 0, 4), self::ColourTypes, true),
				default => in_array($property->getType(), self::KnownProperties, true),
			};
			if (!$isKnown && !($essential[$index + 1] ?? false)) {
				$unknown[] = $property;
			}
		}
		return $unknown;
	}

	/**
	 * Finds what the Exif item that is read holds between the four-byte offset it opens
	 * with and the block the offset leads to.  The format allows any offset, and nothing
	 * defines what lies before the block; the signature of a JPEG segment, which some
	 * writers put there, says nothing and is no finding.
	 * @return ?string The bytes, or null when there are none, they are zeros or the
	 *   signature, or the item does not read as an Exif block at all.
	 */
	protected function findExifPrefix(): ?string
	{
		$item = $this->getItem(TBMFFItem::ExifType);
		$data = $item === null ? '' : (string) $this->getItemData($item);
		$prefix = substr($data, 4, (int) unpack('N', str_pad(substr($data, 0, 4), 4, "\0"))[1]);
		return trim($prefix, "\0") === '' || $prefix === TEXIF::ExifSignature || $this->getEXIF() === null ? null : $prefix;
	}

	/**
	 * Zeroes what {@see findExifPrefix()} finds, where it lies: the item keeps its offset
	 * and its length, so the block is read where it was.
	 * @throws TIOException When the item's bytes cannot be written over.
	 */
	protected function clearExifPrefix(): void
	{
		$item = $this->getItem(TBMFFItem::ExifType);
		$prefix = $this->findExifPrefix();
		if ($item !== null && $prefix !== null) {
			$data = (string) $this->getItemData($item);
			$this->setItemData($item, substr($data, 0, 4) . str_repeat("\0", strlen($prefix)) . substr($data, 4 + strlen($prefix)));
		}
	}

	/**
	 * Finds the metadata items that are not read: an Exif item after the first, an XMP
	 * item after the first or beside the `uuid` box that is read in its place -- but for
	 * the ones a scrub reads and cleans by category ({@see findFurtherCopies()}) -- and a
	 * first Exif item that does not parse.  An item that holds nothing, or nothing but
	 * zeros, is one already removed.
	 * @return TBMFFItem[] The items.
	 */
	protected function findUnreadItems(): array
	{
		// The second copies that are read are cleaned by category, and are not unread.
		$read = array_column(array_intersect_key($this->findFurtherCopies(), $this->findReadCopies()), 3);
		$read[] = $this->findPacketItem();   // a packet that does not parse is reported as that
		if ($this->getEXIF() !== null) {
			$read[] = $this->getItem(TBMFFItem::ExifType);
		}
		$layout = null;   // the file as it would be written, laid out once for all the items
		return $this->findItemsHoldingData(array_filter(
			$this->getItems(),
			static fn (TBMFFItem $item): bool => ($item->getType() === TBMFFItem::ExifType || $item->getIsXmp()) && !in_array($item, $read, true),
		), $layout);
	}

	/**
	 * Lists the Exif and XMP items beside the one of each that is read -- a second item,
	 * and an XMP item in a file whose packet is read from its `uuid` box -- the Adobe
	 * `uuid` boxes after the one the packet is read from, and the packets QuickTime keeps
	 * in an atom of user data.  No more are listed than a scrub
	 * reads ({@see TImageFile::MaxFurtherCopies}): every one after those is an unread
	 * carrier, found as that without a row here ({@see findUnreadItems()},
	 * {@see findUnreadMovieBoxes()}).
	 * @return array<int, array{0: string, 1: \Closure|string, 2: \Closure, 3: TBMFFBox|TBMFFItem}> The
	 *   copies, as {@see TImageFile::findFurtherCopies()} gives them, each with its item or
	 *   its atom.
	 */
	protected function findFurtherCopies(): array
	{
		return $this->inPass(fn (): array => $this->remember(
			'copies',
			fn (): array => $this->listFurtherCopies()
		));
	}

	/**
	 * Lists the further copies as {@see findFurtherCopies()} says.
	 * @return array<int, array{0: string, 1: \Closure|string, 2: \Closure, 3: TBMFFBox|TBMFFItem}> The
	 *   copies, as {@see findFurtherCopies()} gives them.
	 */
	private function listFurtherCopies(): array
	{
		$copies = [];
		// The file as it would be written, laid out when the first copy is read and kept
		// for the ones after it, until one of them is written.
		$layout = null;
		$first = [$this->getItem(TBMFFItem::ExifType), $this->findPacketItem()];
		foreach ($this->getItems() as $item) {
			$kind = $item->getType() === TBMFFItem::ExifType ? 'Exif' : ($item->getIsXmp() ? 'XMP' : null);
			if ($kind === null || in_array($item, $first, true)) {
				continue;
			}
			if (count($copies) >= static::MaxFurtherCopies) {
				return $copies;
			}
			$copies[] = [$kind, function () use ($item, $kind, &$layout): string {
				// One the budget has no room to clean is not read, and is an unread carrier.
				$data = $this->allowsOpeningItem($item) ? (string) $this->readItemData($item, $layout) : '';
				// An Exif item opens with the four-byte offset of its TIFF header.
				$skip = $kind === 'Exif' ? 4 + (int) (unpack('N', str_pad(substr($data, 0, 4), 4, "\0"))[1]) : 0;
				return substr($data, $skip);
			}, function (string $bytes) use ($item, $kind, &$layout): void {
				$layout = null;
				$this->setItemData($item, ($kind === 'Exif' ? pack('N', 0) : '') . $bytes);
			}, $item];
		}
		// An Adobe `uuid` box after the one the packet is read from.  What it is cleaned to
		// is written where it lies, padded to the length it had as a packet may be, so the
		// box keeps its length; a packet that would be longer cannot be, and the box
		// becomes free space.
		foreach (array_slice($this->classifyBoxes()['packets'], 0, static::MaxFurtherCopies - count($copies)) as $box) {
			$copies[] = ['XMP', (string) $box->getUserPayload(), function (string $bytes) use ($box): void {
				$room = strlen((string) $box->getUserPayload()) - strlen($bytes);
				$room >= 0 ? $box->setPayload(self::XmpUuid . $bytes . str_repeat(' ', $room)) : $this->blankBox($box);
			}, $box];
		}
		// The packet QuickTime keeps in an atom of the user data, a movie's or a track's.
		foreach (array_slice($this->findPacketAtoms(), 0, max(0, static::MaxFurtherCopies - count($copies))) as $atom) {
			$copies[] = ['XMP', $atom->getPayload(), function (string $bytes) use ($atom): void {
				$room = strlen($atom->getPayload()) - strlen($bytes);
				if ($room >= 0) {
					// Padded to the length it had, as a packet may be, so nothing in the movie moves.
					$atom->setPayload($bytes . str_repeat(' ', $room));
					return;
				}
				$this->rewriteMovie(static fn () => $atom->setPayload($bytes));
			}, $atom];
		}
		return $copies;
	}

	/**
	 * Tells which of the further copies read ({@see TImageFile::findReadCopies()}), reading
	 * them once for a pass ({@see inPass()}) however many of its readers ask.
	 * @return array<int, true> The place of each in the container.
	 */
	protected function findReadCopies(): array
	{
		return $this->remember('read', fn (): array => parent::findReadCopies());
	}

	/**
	 * Finds the boxes of a movie that hold metadata this class does not read: a `meta` box
	 * that is neither the one the items are read from, nor a list of tags, nor keyed
	 * metadata; and a QuickTime XMP atom that does not parse, or that is one more than a
	 * scrub reads.
	 * @return TBMFFBox[] The boxes.
	 */
	protected function findUnreadMovieBoxes(): array
	{
		$items = $this->getMetaBox();
		$boxes = [];
		foreach ($this->classifyBoxes()[self::MetaBox] as $meta) {
			if ($meta !== $items && $meta->getChild(self::ItemListBox) === null && $this->readKeyedMetadata($meta) === null) {
				$boxes[] = $meta;
			}
		}
		$read = array_column(array_intersect_key($this->findFurtherCopies(), $this->findReadCopies()), 3);
		foreach ($this->findPacketAtoms() as $atom) {
			if (!in_array($atom, $read, true)) {
				$boxes[] = $atom;
			}
		}
		return $boxes;
	}

	/**
	 * Lists the QuickTime XMP atoms, in every user data box the file holds: the movie's,
	 * each track's, a fragment's.
	 * @return TBMFFBox[] The atoms.
	 */
	protected function findPacketAtoms(): array
	{
		$atoms = [];
		foreach ($this->classifyBoxes()[self::UserDataBox] as $udta) {
			foreach ($udta->getChildren() as $atom) {
				if ($atom->getType() === self::QuickTimeXmpAtom) {
					$atoms[] = $atom;
				}
			}
		}
		return $atoms;
	}

	/**
	 * Lists the atoms of every user data box and the tags of every metadata list that are
	 * of no type this class knows: not one a category removes, and not a list, a packet or
	 * padding.  The tags of a list are user data by another convention.
	 * @return TBMFFBox[] The atoms.
	 */
	protected function findUnknownUserData(): array
	{
		$known = array_fill_keys(array_merge(self::KnownUserData, ...array_values(self::PrivacyKeys)), true);
		$atoms = [];
		foreach ([...$this->classifyBoxes()[self::UserDataBox], ...$this->findTagLists()] as $holder) {
			foreach ($holder->getChildren() as $atom) {
				if (!isset($known[$atom->getType()])) {
					$atoms[] = $atom;
				}
			}
		}
		return $atoms;
	}

	/**
	 * Finds, once for a pass ({@see remember()}), the boxes no accessor reads that say
	 * where data of theirs lies -- the boxes after the first of their kind
	 * ({@see classifyBoxes()}, {@see findUnreadPacketBoxes()}) and the movie metadata in a
	 * form that is not read ({@see findUnreadMovieBoxes()}) -- and which of them can be
	 * taken out with that data ({@see locateDataOf()}).
	 * @return array{0: array{0: TBMFFBox[], 1: array<int, array<int, array{0: TBMFFBox, 1: int, 2: int}>>, 2: TBMFFBox[]}, 1: array{0: TBMFFBox[], 1: array<int, array<int, array{0: TBMFFBox, 1: int, 2: int}>>, 2: TBMFFBox[]}}
	 *   For each of the two, what {@see locateDataOf()} gives.
	 */
	private function locateUnreadBoxes(): array
	{
		return $this->remember('located', function (): array {
			$boxes = $this->classifyBoxes();
			return [
				$this->locateDataOf([...$boxes['further'], ...$this->findUnreadPacketBoxes($boxes['packets'])]),
				$this->locateDataOf($this->findUnreadMovieBoxes()),
			];
		});
	}

	/**
	 * Finds where the data that boxes locate lies, as a track's samples are found
	 * ({@see findSampleSpans()}): the tracks of a movie box, and the items of a `meta`
	 * box.  The boxes go whatever is found: what they say -- a place, a name, a time -- is
	 * metadata like any other, and a box kept for data it could not be taken out with
	 * kept that too.  Of their data, what is located is zeroed with them, but for bytes a
	 * track that stays or an item names too; what is not -- the samples of a track whose
	 * media lies in another file or in no media data box, or of any track where the
	 * tables do not say where everything lies -- stays, and is named before the scrub
	 * ({@see UnlocatedData}) by the track or item table that says it is there.
	 * @param TBMFFBox[] $boxes The boxes.
	 * @throws TIOException When the source of a lazy read can no longer be read.
	 * @return array{0: TBMFFBox[], 1: array<int, array<int, array{0: TBMFFBox, 1: int, 2: int}>>, 2: TBMFFBox[]}
	 *   The boxes, the runs of their data that are located, in the media data boxes
	 *   ({@see zeroSpans()}), and the tracks and `meta` boxes whose data is not.
	 */
	private function locateDataOf(array $boxes): array
	{
		$asked = [];
		foreach ($boxes as $box) {
			array_push($asked, ...$this->listDataOf($box));
		}
		if ($asked === []) {
			return [$boxes, [], []];
		}
		// The bytes of a track that is not located are among those others name, and are
		// not zeroed with the rest.
		$found = $this->findSampleSpans($asked, $this->findTracks());
		return [$boxes, $found[1] ?? [], $found === null ? array_column($asked, 0) : $found[2]];
	}

	/**
	 * Turns boxes into free space of the same length ({@see blankBox()}) and zeroes the
	 * data they locate, which {@see locateDataOf()} found: a movie box after the first, or a
	 * `meta` box of items in the movie, which no accessor reads.  Blanked alone, they left
	 * the samples of their tracks and the bytes of their items in the media data -- the
	 * subtitles, positions, Exif and XMP of the movie -- where no report could name them
	 * again.
	 * @param TBMFFBox[] $boxes The boxes.
	 * @param array<int, array<int, array{0: TBMFFBox, 1: int, 2: int}>> $spans The runs of their data.
	 */
	private function blankWithData(array $boxes, array $spans): void
	{
		$this->zeroSpans($spans);
		array_map([$this, 'blankBox'], $boxes);
	}

	/**
	 * Lists what a box says of where data of its lies in the file, as {@see findTracks()}
	 * lists a track: each track of a movie box, and the items of a `meta` box.
	 * @param TBMFFBox $box The box.
	 * @return array<int, array{0: TBMFFBox, 1: int, 2: int, 3: null|array<int, ?array{0: int, 1: int}>|TBMFFBox, 4: bool}>
	 *   For each, the track or the `meta` box, then as {@see findTracks()} gives a track.
	 */
	private function listDataOf(TBMFFBox $box): array
	{
		$listed = [];
		if ($box->getType() === self::MovieBox) {
			foreach ($box->getChildren() as $trak) {
				$minf = $trak->getType() === self::TrackBox ? $trak->getChild('mdia')?->getChild('minf') : null;
				if ($minf !== null) {
					$listed[] = [$trak, 0, 0, $minf->getChild('stbl'), self::refersElsewhere($minf->getChild('dinf')?->getChild(self::DataReferenceBox))];
				}
			}
		}
		$iloc = $box->getType() === self::MetaBox ? $box->getChild(self::ItemLocationBox) : null;
		if ($iloc !== null) {
			// Bytes in the box's own item data go with it, and an offset into another item is that item's.
			$extents = $this->readExtents($iloc->getPayload());
			$ranges = $extents === null ? [null] : [];
			foreach ($extents ?? [] as [, $construction, $from, $to]) {
				if ($construction === TBMFFItem::FileConstruction) {
					$ranges[] = [$from, $to];
				}
			}
			$listed[] = [$box, 0, 0, $ranges, false];
		}
		return $listed;
	}

	/**
	 * Turns a box into free space of the same length, so that what it held is gone from
	 * the file and nothing after it has moved.
	 * @param TBMFFBox $box The box.
	 */
	protected function blankBox(TBMFFBox $box): void
	{
		$length = self::lengthOf($box) - ($box->getUsesLargeSize() ? 16 : 8);
		$box->setType(self::FreeBox);
		$box->setPayload(str_repeat("\0", $length));
	}

	/**
	 * Returns the `moov`/`udta` box, or null when the file has none.
	 * @return ?TBMFFBox The user data box.
	 */
	protected function getUserDataBox(): ?TBMFFBox
	{
		return $this->getBox(self::MovieBox)?->getChild(self::UserDataBox);
	}

	/**
	 * Returns the `moov`/`udta`/`meta`/`ilst` box, or null when the file has none.
	 * @return ?TBMFFBox The iTunes metadata list.
	 */
	protected function getItemListBox(): ?TBMFFBox
	{
		return $this->getUserDataBox()?->getChild(self::MetaBox)?->getChild(self::ItemListBox);
	}

	/**
	 * Returns the `moov`/`udta` box, adding an empty one when the movie has none.
	 * @throws TIOException When the file has no movie box to put user data in.
	 * @return TBMFFBox The user data box.
	 */
	protected function requireUserDataBox(): TBMFFBox
	{
		$moov = $this->getBox(self::MovieBox);
		if ($moov === null) {
			throw new TIOException('bmff_no_movie_box');
		}
		$udta = $moov->getChild(self::UserDataBox);
		if ($udta === null) {
			$udta = new (static::BoxClass)(self::UserDataBox);
			$udta->setChildren([]);
			$moov->addChild($udta);
		}
		return $udta;
	}

	/**
	 * Returns the iTunes metadata list, building the `meta`/`hdlr`/`ilst` chain a reader
	 * expects when the movie has none.
	 * @throws TIOException When the file has no movie box to put user data in.
	 * @return TBMFFBox The iTunes metadata list.
	 */
	protected function requireItemListBox(): TBMFFBox
	{
		$udta = $this->requireUserDataBox();
		$meta = $udta->getChild(self::MetaBox);
		if ($meta === null) {
			$meta = new (static::BoxClass)(self::MetaBox);
			$meta->setChildren([new (static::BoxClass)(self::HandlerBox, str_repeat("\0", 8) . 'mdir' . 'appl' . str_repeat("\0", 9))]);
			$udta->addChild($meta);
		}
		$ilst = $meta->getChild(self::ItemListBox);
		if ($ilst === null) {
			$ilst = new (static::BoxClass)(self::ItemListBox);
			$ilst->setChildren([]);
			$meta->addChild($ilst);
		}
		return $ilst;
	}

	/**
	 * Runs an edit of the movie box and then makes sure it cost the file nothing: if the
	 * movie grew or shrank and something an absolute offset points at follows it, the
	 * difference is taken out of an adjacent free-space box so every later byte stays where
	 * it was.  When there is no room to absorb it, the edit is undone and the write throws
	 * rather than shifting `mdat` out from under `stco`.  So is an edit that changed the
	 * length of anything outside the movie box, which nothing here can make up for, and one
	 * that failed for any reason of its own.
	 * @param callable $edit The edit to apply to the movie box.
	 * @throws TIOException When the size change cannot be absorbed.
	 */
	protected function rewriteMovie(callable $edit): void
	{
		$before = $this->keepBoxes();
		$moov = $this->getBox(self::MovieBox);
		$was = self::lengthOf($moov);
		// Found before the edit: once the movie box has another length, no box after it lies
		// where the items say they are stored, and one that holds a picture looked free.
		$free = $this->findFreeSpace();
		$storage = $this->findStorageBoxes();
		try {
			$edit();
			$delta = self::lengthOf($moov) - $was;
			if (array_sum(array_map([self::class, 'lengthOf'], $this->_boxes)) + strlen($this->_remainder) - $before[2] !== $delta) {
				throw new TIOException('bmff_box_length_fixed');
			}
			if ($delta !== 0 && !$this->holdMediaInPlace($delta, $free, $storage)) {
				if ($delta > -self::MinimumBox) {
					throw new TIOException('bmff_movie_resize_unabsorbable', $delta);
				}
				// Nothing outside the movie box can take up what it lost, so it keeps its
				// length: the bytes given up become free space inside it, and the media after
				// it stays where every offset says it is.
				$moov->addChild($this->freeBox(-$delta - self::MinimumBox));
			}
		} catch (\Throwable $e) {
			$this->restoreBoxes($before);   // undo rather than corrupt
			throw $e;
		}
		$this->_items = null;
	}

	/**
	 * Keeps the media where it is after the movie box changed size.  Walking forward from the
	 * movie box there are three outcomes: a free-space box comes first and the change is taken
	 * out of it, so every later byte stays put; media or item data comes first and there is
	 * nothing to take it out of; or neither is found, which means no absolute offset addresses
	 * anything after the movie and the change is harmless -- where the file ends with its
	 * last box.  Bytes after it that are no box are what a file that was cut off ends in,
	 * and the tables of a movie may address them.  A box an item is stored in, a free-space
	 * box among them ({@see findFreeSpace()}), is item data as well.
	 * @param int $delta The number of bytes the movie box grew by (negative when it shrank).
	 * @param array<int, true> $free The boxes that were free space before it did, by object
	 *   id ({@see findFreeSpace()}).
	 * @param array<int, true> $storage The boxes an item was stored in before it did
	 *   ({@see findStorageBoxes()}).
	 * @return bool Whether the media can stay where it is.
	 */
	protected function holdMediaInPlace(int $delta, array $free, array $storage): bool
	{
		$seen = false;
		foreach ($this->_boxes as $box) {
			if ($box->getType() === self::MovieBox) {
				$seen = true;
				continue;
			}
			if (!$seen) {
				continue;
			}
			$isFree = isset($free[spl_object_id($box)]);
			$isPadding = in_array($box->getType(), [self::FreeBox, self::SkipBox], true);
			if (isset($storage[spl_object_id($box)]) || ($isPadding && !$isFree) || in_array($box->getType(), [self::ItemDataBox, ...self::MediaDataTypes], true)) {
				return false;   // the data starts before any padding could absorb the change
			}
			if ($isFree) {
				$room = strlen($box->getPayload()) - $delta;
				if ($room < 0) {
					return false;
				}
				$box->setPayload(str_repeat("\0", $room));
				return true;
			}
		}
		// Nothing an offset addresses follows the movie, so it may grow freely -- unless the
		// file ends in bytes that are no box, which no walk of the boxes says anything of.
		return $this->_remainder === '';
	}

	//
	// ─── The ICC colour property ─────────────────────────────────────────────
	//

	/**
	 * Returns the item property container, `meta`/`iprp`/`ipco`.
	 * @return ?TBMFFBox The container, or null when the file has none.
	 */
	protected function getPropertyContainer(): ?TBMFFBox
	{
		return $this->getMetaBox()?->getChild(self::ItemPropertiesBox)?->getChild(self::ItemPropertyContainerBox);
	}

	/**
	 * Returns the `colr` property holding the ICC profile of the primary picture, ignoring one
	 * that only describes a colour space by coefficients.
	 * @return ?TBMFFBox The colour box, or null when the picture has no profile.
	 */
	protected function findColourBox(): ?TBMFFBox
	{
		return $this->findOwnColourBoxes()[0] ?? null;
	}

	/**
	 * Lists the `colr` properties that say what the colors of the primary picture are, the
	 * one the accessors read first: those associated with the primary item, then those of
	 * the items it is derived from, nearest first, and then those no item is associated
	 * with, which are nobody's but the file's.  A file that names no primary item, or
	 * associates no item with a profile, has them all.
	 * @return array<int, TBMFFBox> The colour boxes, each once.
	 */
	protected function findOwnColourBoxes(): array
	{
		$colours = $this->findColourBoxes();
		$primary = $this->getPrimaryItemId();
		if ($colours === [] || $primary === null) {
			return $colours;
		}
		$isColour = array_fill_keys(array_map('spl_object_id', $colours), true);
		$properties = array_filter($this->getPropertyContainer()?->getChildren() ?? [], static fn (TBMFFBox $property): bool => isset($isColour[spl_object_id($property)]));
		// The profiles each item is associated with, and those no item is.
		$ofItem = [];
		$loose = $properties;
		foreach ($this->findAssociationBoxes() as $ipma) {
			foreach ($this->readAssociations($ipma->getPayload())[2] as [$id, $associations]) {
				foreach ($associations as [, $index]) {
					if (isset($properties[$index - 1])) {
						$ofItem[self::idKey($id)][$index - 1] = $properties[$index - 1];
						unset($loose[$index - 1]);
					}
				}
			}
		}
		if ($ofItem === []) {
			return $colours;
		}
		$sources = [];
		foreach ($this->readReferences($this->getMetaBox()?->getChild(self::ItemReferenceBox)) as [$box, $from, $to]) {
			if ($box->getType() === self::DerivedFromReference) {
				$sources[self::idKey($from)][] = $to;
			}
		}
		// Each item is come to once, however many are derived from it.
		$found = [];
		$queue = [self::idKey($primary)];
		$seen = [$queue[0] => true];
		for ($at = 0; $at < count($queue); $at++) {
			$found += $ofItem[$queue[$at]] ?? [];
			foreach (array_merge(...$sources[$queue[$at]] ?? []) as $id) {
				$key = self::idKey($id);
				if (!isset($seen[$key])) {
					$seen[$key] = true;
					$queue[] = $key;
				}
			}
		}
		return array_values($found + $loose);
	}

	/**
	 * Lists every `colr` property that holds an ICC profile: each picture of the file may
	 * have one of its own.
	 * @return array<int, TBMFFBox> The colour boxes, in the order they lie.
	 */
	protected function findColourBoxes(): array
	{
		$found = [];
		foreach ($this->getPropertyContainer()?->getChildren() ?? [] as $property) {
			$type = substr($property->getPayload(), 0, 4);
			if ($property->getType() === self::ColourBox && ($type === self::ColourTypeProfile || $type === self::ColourTypeRestrictedProfile)) {
				$found[] = $property;
			}
		}
		return $found;
	}

	/**
	 * Returns the id of the primary item, which an ICC profile is associated with.
	 * @return ?int The item id, or null when the file names no primary item.
	 */
	protected function getPrimaryItemId(): ?int
	{
		$pitm = $this->getMetaBox()?->getChild(self::PrimaryItemBox)?->getPayload();
		if ($pitm === null || strlen($pitm) < 6) {
			return null;
		}
		if (ord($pitm[0]) === 0) {
			return (int) unpack('n', substr($pitm, 4, 2))[1];
		}
		return strlen($pitm) < 8 ? null : (int) unpack('N', substr($pitm, 4, 4))[1];   // a later version states the id in four bytes
	}

	/**
	 * Returns the item property container, adding the `iprp`/`ipco` pair when the file has
	 * none.  A file with no `meta` box at all has nowhere for a profile to live.
	 * @throws TIOException When there is no `meta` box.
	 * @return array{0: TBMFFBox, 1: TBMFFBox} The properties box and its property container.
	 */
	protected function requireProperties(): array
	{
		$meta = $this->getMetaBox();
		if ($meta === null) {
			throw new TIOException('bmff_icc_no_properties');
		}
		$iprp = $meta->getChild(self::ItemPropertiesBox);
		if ($iprp === null) {
			$iprp = new (static::BoxClass)(self::ItemPropertiesBox);
			$iprp->setChildren([]);
			$meta->addChild($iprp);
		}
		$ipco = $iprp->getChild(self::ItemPropertyContainerBox);
		if ($ipco === null) {
			$ipco = new (static::BoxClass)(self::ItemPropertyContainerBox);
			$ipco->setChildren([]);
			$iprp->addChild($ipco);
		}
		return [$iprp, $ipco];
	}

	/**
	 * Removes the ICC profile without moving anything: the `colr` property is replaced by a
	 * `free` box of exactly the same length, so the container keeps its size **and every
	 * property keeps its index** — which matters, because a property is addressed by its
	 * position, and dropping one from the middle would renumber every association above it.
	 * Only the association naming the profile goes; the index it named is left occupied by
	 * padding that nothing refers to.
	 * @param TBMFFBox $colr The colour property to remove.
	 */
	protected function removeColourInPlace(TBMFFBox $colr): void
	{
		$this->removeColoursInPlace([$colr]);
	}

	/**
	 * Removes colour properties as {@see removeColourInPlace()} removes one, all in one
	 * edit ({@see removePropertiesInPlace()}).
	 * @param TBMFFBox[] $boxes The colour properties to remove; one the container does not
	 *   hold is passed over.
	 */
	protected function removeColoursInPlace(array $boxes): void
	{
		$this->removePropertiesInPlace($boxes);
	}

	/**
	 * Removes item properties of any kind without moving anything: each becomes a `free`
	 * box of its length, and no item is associated with it any more.  The association is
	 * what makes an index an item's: left behind, it made whatever property was written
	 * into that space later the property of the item too.  All go in one
	 * pass over the properties and their associations: removed one at a time, each went
	 * through every property and every association again.
	 * @param TBMFFBox[] $boxes The properties to remove; one the container does not hold is
	 *   passed over.
	 */
	private function removePropertiesInPlace(array $boxes): void
	{
		$ipco = $this->getPropertyContainer();
		$gone = array_fill_keys(array_map('spl_object_id', $boxes), true);
		$children = $ipco?->getChildren() ?? [];
		$indexes = [];
		$first = null;
		foreach ($children as $i => $property) {
			if (isset($gone[spl_object_id($property)])) {
				$children[$i] = $this->freeBox(self::lengthOf($property) - self::MinimumBox);
				$first ??= $children[$i];
				$indexes[$i + 1] = true;   // properties are numbered from one
			}
		}
		if ($first === null) {
			return;
		}
		$ipco->setChildren($children);
		// Dropping the associations shortens `ipma`, which would resize `meta` and move
		// the media; the padding that replaced a profile takes up that slack as well, so
		// the box the media sits after is exactly the length it was.
		$was = $this->associationsLength();
		$this->disassociateProperties($indexes);
		$first->setPayload(str_repeat("\0", strlen($first->getPayload()) + $was - $this->associationsLength()));
	}

	/**
	 * Returns the whole length of the association boxes together, or zero when the file has
	 * none.  A file may hold several, and an edit of the associations may change any.
	 * @return int The length in bytes.
	 */
	protected function associationsLength(): int
	{
		return array_sum(array_map([self::class, 'lengthOf'], $this->findAssociationBoxes()));
	}

	/**
	 * Writes the profile without changing the length of the `meta` box, by trading the
	 * difference with a `free` property kept at the **end** of the property container.
	 * Padding goes last so that no existing property changes index; a new `colr` is inserted
	 * just before it, which only moves the padding's own index and nothing refers to that.
	 *
	 * The trade covers everything the write costs, the association it may add included, and
	 * the result is checked against the length `meta` started at — so a write that could not
	 * be paid for is undone and reported rather than quietly moving the media.
	 * @param ?TBMFFBox $colr The colour property already there, or null when there is none.
	 * @param string $profile The profile bytes.
	 * @return bool Whether the profile was written without resizing the box.
	 */
	protected function fitColourInPlace(?TBMFFBox $colr, string $profile): bool
	{
		$ipco = $this->getPropertyContainer();
		return $ipco !== null && $this->fitInProperties($ipco, fn () => $this->tradeColourIntoPadding($ipco, $colr, $profile));
	}

	/**
	 * Makes an edit of the properties and takes its whole cost out of the container's
	 * trailing padding, so that the `meta` box keeps its length; an edit that cannot be
	 * paid for so, or that is refused, is undone.
	 * @param TBMFFBox $ipco The property container, which the `meta` box holds.
	 * @param callable $edit The edit; one that answers false has found it cannot be made.
	 * @return bool Whether it was made without resizing the box.
	 */
	private function fitInProperties(TBMFFBox $ipco, callable $edit): bool
	{
		$meta = $this->getMetaBox();
		$before = $this->keepBoxes();
		$was = self::lengthOf($meta);
		$isFitted = false;
		try {
			$isFitted = $edit() !== false && $this->tradeMetaDelta($ipco, $was) && self::lengthOf($meta) === $was;
		} finally {
			if (!$isFitted) {
				$this->restoreBoxes($before);   // an attempt that did not fit, or one that was refused, is undone
			}
		}
		return $isFitted;
	}

	/**
	 * Takes what the `meta` box has gained or lost since it was a length out of the
	 * container's trailing padding, or puts it back in ({@see tradeWithPadding()}).
	 * @param TBMFFBox $ipco The property container.
	 * @param int $was The length the `meta` box must end up back at.
	 * @return bool Whether the difference was absorbed.
	 */
	private function tradeMetaDelta(TBMFFBox $ipco, int $was): bool
	{
		$delta = self::lengthOf($this->getMetaBox()) - $was;
		return $delta === 0 || $this->tradeWithPadding($ipco, $this->trailingFreeProperty($ipco), $delta);
	}

	/**
	 * Writes the colour property, whose whole cost {@see fitInProperties()} then takes out
	 * of the container's trailing padding.
	 * @param TBMFFBox $ipco The property container.
	 * @param ?TBMFFBox $colr The colour property already there, or null when there is none.
	 * @param string $profile The profile bytes.
	 * @return bool Whether it was written: not where there is no property and no primary
	 *   item to associate a new one with.
	 */
	protected function tradeColourIntoPadding(TBMFFBox $ipco, ?TBMFFBox $colr, string $profile): bool
	{
		if ($colr !== null) {
			$colr->setPayload(substr($colr->getPayload(), 0, 4) . $profile);   // the type it had: a restricted profile stays one
		} else {
			$item = $this->getPrimaryItemId();
			if ($item === null) {
				return false;
			}
			$children = $ipco->getChildren();
			$at = count($children);
			if ($this->trailingFreeProperty($ipco) !== null) {
				$at--;   // keep the padding last, so no real property changes index
			}
			array_splice($children, $at, 0, [new (static::BoxClass)(self::ColourBox, self::ColourTypeProfile . $profile)]);
			$ipco->setChildren($children);
			$this->associateProperty($this->requireProperties()[0], $item, $at + 1);
		}
		return true;
	}

	/**
	 * Takes a difference out of the container's trailing `free` property, or puts it back in.
	 * A container with no padding can gain some when there is enough to spare for a box of
	 * its own, and padding can be removed outright when the shortfall is exactly its length.
	 * @param TBMFFBox $ipco The property container.
	 * @param ?TBMFFBox $free The trailing padding, or null when there is none.
	 * @param int $delta The bytes needed (negative when bytes are being freed).
	 * @return bool Whether the difference was absorbed.
	 */
	protected function tradeWithPadding(TBMFFBox $ipco, ?TBMFFBox $free, int $delta): bool
	{
		if ($delta < 0) {
			$spare = -$delta;
			if ($free !== null) {
				$free->setPayload(str_repeat("\0", strlen($free->getPayload()) + $spare));
				return true;
			}
			if ($spare < self::MinimumBox) {
				return false;   // too little to hold a padding box of its own
			}
			$ipco->addChild($this->freeBox($spare - self::MinimumBox));
			return true;
		}
		if ($free === null) {
			return false;
		}
		$payload = strlen($free->getPayload());
		if ($payload >= $delta) {
			$free->setPayload(str_repeat("\0", $payload - $delta));
			return true;
		}
		if ($payload + self::MinimumBox !== $delta) {
			return false;
		}
		$children = $ipco->getChildren();
		array_pop($children);   // the padding is last, so dropping it renumbers nothing
		$ipco->setChildren($children);
		return true;
	}

	/**
	 * Returns the container's padding property, which is only padding when it is the last one:
	 * anywhere else it would be holding an index that the associations still count past.  Nor
	 * is it padding while an item other than the primary one is associated with it, as in a
	 * file whose property was emptied and its associations left: what is written there is
	 * the primary item's, and would be that item's too.
	 * @param TBMFFBox $ipco The property container.
	 * @return ?TBMFFBox The trailing padding, or null when the last property is not padding.
	 */
	protected function trailingFreeProperty(TBMFFBox $ipco): ?TBMFFBox
	{
		$children = $ipco->getChildren();
		$last = $children === [] ? null : $children[count($children) - 1];
		if ($last === null || !in_array($last->getType(), [self::FreeBox, self::SkipBox], true)) {
			return null;
		}
		$primary = $this->getPrimaryItemId();
		$others = $this->readProperties($primary === null ? [] : [self::idKey($primary) => true]);
		return isset($others[count($children)]) ? null : $last;
	}

	/**
	 * Lists the association boxes of the item properties: a file may hold one for each
	 * pair of a version and flags.
	 * @return TBMFFBox[] The `ipma` boxes.
	 */
	protected function findAssociationBoxes(): array
	{
		$boxes = $this->getMetaBox()?->getChild(self::ItemPropertiesBox)?->getChildren() ?? [];
		return array_values(array_filter($boxes, static fn (TBMFFBox $box): bool => $box->getType() === self::ItemPropertyAssociationBox));
	}

	/**
	 * Reads the associations of items with properties from every box that holds them.
	 * @param array<int, true> $without The items whose associations are passed over, by
	 *   {@see idKey()}.
	 * @throws TIOException When they are more than the file may hold.
	 * @return array<int, bool> For each property index an item is associated with, from
	 *   one: whether any item says it cannot be read without that property.
	 */
	protected function readProperties(array $without = []): array
	{
		$properties = [];
		foreach ($this->findAssociationBoxes() as $ipma) {
			foreach ($this->readAssociations($ipma->getPayload())[2] as [$id, $associations]) {
				foreach (isset($without[self::idKey($id)]) ? [] : $associations as [$isEssential, $index]) {
					$properties[$index] = $isEssential || ($properties[$index] ?? false);
				}
			}
		}
		return $properties;
	}

	/**
	 * Removes the associations naming property indexes, leaving every index as it was,
	 * each box rewritten once whatever the number of indexes.  A box that names none of
	 * them is left as the bytes it is.
	 * @param array<int, true> $indexes The one-based property indexes, as keys.
	 */
	protected function disassociateProperties(array $indexes): void
	{
		foreach ($this->findAssociationBoxes() as $ipma) {
			[$version, $flags, $entries, $rest] = $this->readAssociations($ipma->getPayload());
			$found = false;
			foreach ($entries as $i => [$id, $associations]) {
				$kept = array_values(array_filter($associations, static fn (array $association): bool => !isset($indexes[$association[1]])));
				$found = $found || count($kept) < count($associations);
				$entries[$i] = [$id, $kept];
			}
			if ($found) {
				$ipma->setPayload($this->writeAssociations($version, $flags, $entries, $rest));
			}
		}
	}

	/**
	 * Adds one property association to an item's entry, in the box that holds one, and else
	 * in a new entry of the first box, creating the `ipma` box when the file has none.  An
	 * item has one entry in all of the boxes together: given a second, a reader took one of
	 * the two for all the item has, and lost the configuration it is decoded by.  An item
	 * already associated with the index is left as it is.
	 * @param TBMFFBox $iprp The item properties box to associate within.
	 * @param int $item The item id.
	 * @param int $index The one-based property index.
	 * @throws TIOException When the index is too wide for the association form in use, or
	 *   the item already has as many associations as an entry can state.
	 */
	protected function associateProperty(TBMFFBox $iprp, int $item, int $index): void
	{
		$boxes = $this->findAssociationBoxes();
		if ($boxes === []) {
			$boxes = [new (static::BoxClass)(self::ItemPropertyAssociationBox, pack('N', 0) . pack('N', 0))];
			$iprp->addChild($boxes[0]);
		}
		// The entry of the item, and the box it is in; the first box where it has none.
		$ipma = $boxes[0];
		$found = null;
		foreach ($boxes as $box) {
			foreach ($this->readAssociations($box->getPayload())[2] as $i => [$id]) {
				if ($id === $item) {
					[$ipma, $found] = [$box, $i];
					break 2;
				}
			}
		}
		[$version, $flags, $entries, $rest] = $this->readAssociations($ipma->getPayload());
		if (!($flags & 1) && $index > self::MaxShortPropertyIndex) {
			throw new TIOException('bmff_icc_index_too_wide', $index);
		}
		if ($found !== null && in_array($index, array_column($entries[$found][1], 1), true)) {
			return;
		}
		if ($found === null) {
			$entries[] = [$item, [[false, $index]]];
		} elseif (count($entries[$found][1]) >= self::MaxAssociations) {
			// The count of an entry is one byte: a 256th association wrote it as zero,
			// and the item lost every property it had, the one that says how to decode it too.
			throw new TIOException('bmff_associations_full', $item, self::MaxAssociations);
		} else {
			$entries[$found][1][] = [false, $index];
		}
		$ipma->setPayload($this->writeAssociations($version, $flags, $entries, $rest));
	}


	/**
	 * Reads an `ipma` payload: a version and flags, then per item an id and a list of
	 * associations.  The flags decide whether an index is seven bits or fifteen, and the
	 * version whether an item id is sixteen bits or thirty-two.  Only what the payload
	 * holds is read: a count that states more entries or associations than there are bytes
	 * for is cut off where the bytes end, so the table written back is never longer than
	 * the one read.  Each entry and each association is a row of the file
	 * ({@see assertRows()}).
	 * @param string $payload The `ipma` payload.
	 * @throws TIOException When the table holds more than the file may.
	 * @return array{0: int, 1: int, 2: array<int, array{0: int, 1: array<int, array{0: bool, 1: int}>}>, 3: string}
	 *   The version, the flags, the entries, and what the payload holds after the last
	 *   whole entry.
	 */
	protected function readAssociations(string $payload): array
	{
		if (strlen($payload) < 8) {
			return [0, 0, [], ''];
		}
		$version = ord($payload[0]);
		$flags = (int) unpack('N', "\0" . substr($payload, 1, 3))[1];
		$width = ($flags & 1) + 1;
		$idWidth = $version < 1 ? 2 : 4;
		$top = 0x80 << (8 * ($width - 1));
		$pos = 4;
		$count = $this->readField($payload, $pos, 4);
		$entries = [];
		$rows = 0;
		for ($i = 0; $i < $count && $pos + $idWidth < strlen($payload); $i++) {
			$this->assertRows(++$rows);
			$id = $this->readField($payload, $pos, $idWidth);
			$associations = [];
			$total = min($this->readField($payload, $pos, 1), intdiv(strlen($payload) - $pos, $width));
			for ($j = 0; $j < $total; $j++) {
				$this->assertRows(++$rows);
				$value = $this->readField($payload, $pos, $width);
				$associations[] = [($value & $top) !== 0, $value & ($top - 1)];
			}
			$entries[] = [$id, $associations];
		}
		return [$version, $flags, $entries, (string) substr($payload, $pos)];
	}

	/**
	 * Writes an `ipma` payload back in the same version and flags it was read with.
	 * @param int $version The box version.
	 * @param int $flags The box flags.
	 * @param array<int, array{0: int, 1: array<int, array{0: bool, 1: int}>}> $entries The
	 *   entries, none of more than {@see MaxAssociations} associations.
	 * @param string $rest What the payload holds after the last entry.
	 * @return string The payload.
	 */
	protected function writeAssociations(int $version, int $flags, array $entries, string $rest = ''): string
	{
		$wide = ($flags & 1) === 1;
		$parts = [chr($version) . substr(pack('N', $flags), 1) . pack('N', count($entries))];
		foreach ($entries as [$id, $associations]) {
			$parts[] = $version < 1 ? pack('n', $id) : pack('N', $id);
			$parts[] = chr(count($associations));
			foreach ($associations as [$essential, $index]) {
				$value = $index | ($essential ? ($wide ? 0x8000 : 0x80) : 0);
				$parts[] = $wide ? pack('n', $value) : chr($value);
			}
		}
		$parts[] = $rest;
		return implode('', $parts);
	}

	/**
	 * Runs an edit of the `meta` box and then corrects for it having changed size.  Every
	 * byte after `meta` shifts, so each item stored after it and located by an absolute
	 * file offset is moved by the same amount.  That is only sound for a **still**: a movie
	 * box means `stco`, `saio` and the fragment offsets address the file too, and this class
	 * does not rewrite those, so such a file is refused.  Whatever stops the edit or what
	 * follows it -- a refusal, or an error of any kind -- the file is put back as it was.
	 * @param callable $edit The edit to apply.
	 * @param ?callable $then What to do once the locations are corrected, as part of the
	 *   same edit: undone with it when it fails.
	 * @throws TIOException When the file is not a still, or a corrected location would not fit.
	 */
	protected function resizeMeta(callable $edit, ?callable $then = null): void
	{
		// Read before the box changes: how far a picture that states no length goes on is
		// found where it lies, and read again once the box had grown, after an edit that was
		// tried and undone had let the items go, it lay in no media data and was not moved.
		$this->getItems();
		$before = $this->keepBoxes();
		$meta = $this->getMetaBox();
		$from = 0;
		foreach ($this->_boxes as $box) {
			if ($box === $meta) {
				break;
			}
			$from += self::lengthOf($box);
		}
		$was = self::lengthOf($meta);
		try {
			$edit();
			$delta = self::lengthOf($this->getMetaBox()) - $was;
			if ($delta !== 0) {
				$this->shiftItemLocations($delta, $from, $from + $was);
			}
			$this->_items = null;
			if ($then !== null) {
				$then();
			}
		} catch (\Throwable $e) {
			$this->restoreBoxes($before);   // undo rather than half-edit
			throw $e;
		}
	}

	/**
	 * Corrects the item location table for the `meta` box having changed size: an item
	 * stored after the box has moved with everything else there, and its location is moved
	 * by as much.  An item stored before the box has not moved and is left -- the format
	 * fixes no order, and the picture's location was moved off its bytes in a file that
	 * keeps its media data first.  An item located within `idat` is left too: its offset is
	 * relative to that box, so it stays correct wherever the box lands.
	 * @param int $delta The number of bytes the data after the box moved by.
	 * @param int $from Where the box began before it changed.
	 * @param int $to Where it ended before it changed.
	 * @throws TIOException When the file is not a still, the table does not say where
	 *   every item lies, an item is stored on both sides of the box or within it, or a
	 *   location would not fit its field.
	 */
	protected function shiftItemLocations(int $delta, int $from = 0, int $to = 0): void
	{
		if (!$this->getIsStill()) {
			throw new TIOException('bmff_resize_needs_still');
		}
		$iloc = $this->getMetaBox()?->getChild(self::ItemLocationBox);
		if ($iloc === null) {
			return;   // nothing addresses the file, so nothing needs correcting
		}
		$payload = $iloc->getPayload();
		$extents = $this->readExtents($payload);
		if ($extents === null) {
			throw new TIOException('bmff_resize_unlocated');
		}
		// Per item: 1 for bytes before the box, 2 for bytes after it, 4 for bytes within it.
		$sides = [];
		foreach ($extents as [$id, $construction, $begin, $end, $isItem]) {
			if ($isItem && $construction === TBMFFItem::FileConstruction) {
				$key = self::idKey($id);
				$sides[$key] = ($sides[$key] ?? 0) | ($end <= $from ? 1 : ($begin >= $to ? 2 : 4));
			}
		}
		foreach ($this->getItems() as $item) {
			$side = $sides[self::idKey($item->getId())] ?? 1;
			if ($side === 1) {
				continue;   // nothing of it has moved
			}
			if ($side !== 2) {
				throw new TIOException('bmff_resize_item_inside', $item->getType());
			}
			if (!$item->canShift($delta)) {
				throw new TIOException('bmff_item_location_overflow', $item->getType());
			}
			$item->shiftInto($payload, $delta);
		}
		$iloc->setPayload($payload);
	}

	//
	// ─── Building a new item ─────────────────────────────────────────────────
	//

	/**
	 * Returns an item id nothing is using yet: the lowest, since an entry describes its
	 * item in sixteen bits and one past the highest in use may not fit where a lower one
	 * is free.
	 * @return int The lowest free item id.
	 */
	protected function nextItemId(): int
	{
		$used = [];
		foreach ($this->getItems() as $item) {
			$used[self::idKey($item->getId())] = true;
		}
		$id = 1;
		while (isset($used[self::idKey($id)])) {
			$id++;
		}
		return $id;
	}

	/**
	 * Appends an `infe` entry describing a new item, creating `iinf` when the file has none
	 * and bumping its entry count when it has.
	 * @param TBMFFBox $meta The `meta` box.
	 * @param int $id The item id.
	 * @param string $type The four-character item type.
	 * @param string $name The item name.
	 * @param string $contentType The content type, for a `mime` item.
	 */
	protected function appendItemInfo(TBMFFBox $meta, int $id, string $type, string $name, string $contentType): void
	{
		$body = pack('n', $id) . pack('n', 0) . $type . $name . "\0";
		if ($type === TBMFFItem::MimeType) {
			$body .= $contentType . "\0";
		}
		$entry = (new (static::BoxClass)(self::ItemInfoEntryBox, chr(2) . "\x00\x00\x00" . $body))->toBinary();

		$iinf = $meta->getChild(self::ItemInfoBox);
		if ($iinf === null) {
			$meta->addChild(new (static::BoxClass)(self::ItemInfoBox, chr(0) . "\x00\x00\x00" . pack('n', 1) . $entry));
			return;
		}
		// A table too short to hold its version and count is padded out rather than special
		// cased, so a truncated `iinf` is appended to as a valid one rather than kept broken.
		$payload = str_pad($iinf->getPayload(), 4, "\0");
		$version = ord($payload[0]);
		$width = $version === 0 ? 2 : 4;
		$at = 4;
		$count = $this->readField($payload, $at, $width);
		$counted = $version === 0 ? pack('n', $count + 1) : pack('N', $count + 1);
		$iinf->setPayload(substr_replace(str_pad($payload, 4 + $width, "\0"), $counted, 4, $width) . $entry);
	}

	/**
	 * Appends an `iloc` extent for a new item, zeroed for {@see setItemData()} to fill in.
	 * The entry is written in whatever field widths and version the table already uses, so
	 * the table stays self-consistent; a file with no `iloc` gets one with four-byte offsets
	 * and lengths.
	 * @param TBMFFBox $meta The `meta` box.
	 * @param int $id The item id.
	 */
	protected function appendItemLocation(TBMFFBox $meta, int $id): void
	{
		$iloc = $meta->getChild(self::ItemLocationBox);
		if ($iloc === null) {
			// offset_size 4, length_size 4, base_offset_size 0: the address rides the extent.
			$iloc = new (static::BoxClass)(self::ItemLocationBox, chr(0) . "\x00\x00\x00" . chr(0x44) . chr(0x00) . pack('n', 0));
			$meta->addChild($iloc);
		}
		// A table too short to state its widths and its count is padded out to them, as a
		// truncated `iinf` is: read as it was, the missing bytes were a warning each.
		$version = ord($iloc->getPayload()[0] ?? "\0");
		$payload = str_pad($iloc->getPayload(), 6 + ($version < 2 ? 2 : 4), "\0");
		$offsetSize = ord($payload[4]) >> 4;
		$lengthSize = ord($payload[4]) & 0x0F;
		$baseOffsetSize = ord($payload[5]) >> 4;
		$indexSize = $version === 1 || $version === 2 ? (ord($payload[5]) & 0x0F) : 0;

		$entry = $version < 2 ? pack('n', $id) : pack('N', $id);
		if ($version === 1 || $version === 2) {
			$entry .= pack('n', TBMFFItem::FileConstruction);
		}
		$entry .= pack('n', 0)                              // data_reference_index
			. str_repeat("\0", $baseOffsetSize)             // base_offset
			. pack('n', 1)                                  // one extent
			. str_repeat("\0", $indexSize + $offsetSize + $lengthSize);

		$at = 6;
		$count = $this->readField($payload, $at, $version < 2 ? 2 : 4);
		$counted = $version < 2 ? pack('n', $count + 1) : pack('N', $count + 1);
		$iloc->setPayload(substr_replace($payload, $counted, 6, $version < 2 ? 2 : 4) . $entry);
	}

	/**
	 * Appends an `iref`/`cdsc` reference saying a new item describes the picture, creating the
	 * `iref` box when the file has none.  Without it a reader has no way to tell which image
	 * an `Exif` or XMP item belongs to.
	 * @param TBMFFBox $meta The `meta` box.
	 * @param int $from The describing item's id.
	 * @param int $to The described item's id.
	 */
	protected function appendItemReference(TBMFFBox $meta, int $from, int $to): void
	{
		$iref = $meta->getChild(self::ItemReferenceBox);
		if ($iref === null) {
			$iref = new (static::BoxClass)(self::ItemReferenceBox);
			$iref->setChildren([]);
			$meta->addChild($iref);
		}
		$wide = ord($iref->getFullBoxHeader()[0] ?? "\0") >= 1;   // version 1 widens the ids
		$body = ($wide ? pack('N', $from) : pack('n', $from)) . pack('n', 1) . ($wide ? pack('N', $to) : pack('n', $to));
		$iref->addChild(new (static::BoxClass)(self::ContentDescribes, $body));
	}
}
