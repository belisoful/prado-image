<?php

/**
 * TBMFF class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/pradosoft/prado
 * @license https://github.com/pradosoft/prado/blob/master/LICENSE
 */

namespace Prado\IO\Image;

use Prado\Exceptions\TIOException;
use Prado\IO\Image\BMFF\TBMFFBox;
use Prado\IO\Image\BMFF\TBMFFFileBox;
use Prado\IO\Image\BMFF\TBMFFItem;
use Prado\IO\Image\Meta\TEXIF;
use Prado\IO\Image\Meta\TIPTC;
use Prado\IO\Image\Meta\TXMP;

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
 * Not modelled, and so refused rather than half-done: IPTC, which the format has no carrier
 * for; and the ICC profile, which a HEIF keeps in a `colr` box inside the item-property
 * boxes (`iprp`/`ipco`) with `ipma` associations that this class does not rewrite.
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

	/** The widest property index a one-byte association can hold. */
	public const MaxShortPropertyIndex = 0x7F;

	/**
	 * The smallest box that can exist: a size and a type, with no payload.  A slot that frees
	 * fewer bytes than this cannot hold the `free` box that would keep the media still, so
	 * such a write has to move instead.
	 */
	public const MinimumBox = 8;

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
	 * The user-data keys each {@see TPrivacyCategory} removes.  Only identifying fields are
	 * listed: nothing that describes the picture is touched.
	 */
	protected const PrivacyKeys = [
		TPrivacyCategory::Location => [self::KeyLocation, 'loci'],
		TPrivacyCategory::Author => [
			self::KeyArtist, self::KeyCopyright, self::KeyWriter, "\xA9aut", "\xA9prd", "\xA9dir", 'auth', 'cprt', 'perf',
			'aART', 'apID', 'ownr',   // the album's artist, and the account and the name of who bought it
		],
		TPrivacyCategory::Description => [
			self::KeyTitle, self::KeyComment, self::KeyDescription, self::KeyAlbum, self::KeyGenre,
			"\xA9inf", "\xA9key", 'titl', 'dscp', 'kywd', 'albm', 'gnre', 'desc', 'ldes',
		],
		TPrivacyCategory::CameraModel => ["\xA9mak", "\xA9mod"],
		TPrivacyCategory::Timestamp => [self::KeyDate, 'yrrc', 'purd'],
		TPrivacyCategory::Software => [self::KeyEncoder, "\xA9swr"],
		TPrivacyCategory::Thumbnail => ['covr'],   // the cover picture
	];

	/**
	 * @var string[] The item types the format gives to metadata of any kind: an item
	 *   typed by a MIME content type, and one typed by a URI.  One of these that is not
	 *   the packet is of unknown purpose.  An item of any other type is left as it is: it
	 *   is a picture or a part of one, in a coding this class may have no name for, and a
	 *   scrub that emptied it would have taken the picture.
	 */
	public const MetadataItemTypes = [TBMFFItem::MimeType, 'uri '];

	/** @var string[] The item types that hold the record of a file's own making: a JUMBF box, the manifest of content credentials. */
	public const CredentialsItemTypes = ['jumb', 'c2pa'];

	/**
	 * @var string[] The boxes a file holds at its top level that this class knows: what
	 *   the format defines there.  One of any other type is of unknown purpose -- a
	 *   preview picture, a vendor's own -- and a `uuid` box is judged by its identifier.
	 */
	public const KnownBoxes = [
		self::FileTypeBox, 'styp', self::MovieBox, 'moof', 'mfra', self::MediaDataBox, self::MetaBox,
		self::FreeBox, self::SkipBox, 'wide', 'sidx', 'ssix', 'pdin', 'prft', 'uuid',
	];

	/**
	 * @var array<int, string[]> The keys of Apple's keyed metadata (a `meta` box whose
	 *   handler is `mdta`, in the movie box or a track) that each {@see PrivacyCategory}
	 *   flag removes.  This is where a phone records where a video was taken.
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
		],
		TPrivacyCategory::CameraModel => [
			'com.apple.quicktime.make', 'com.apple.quicktime.model', 'com.apple.quicktime.camera.lens_model',
			'com.android.manufacturer', 'com.android.model',
		],
		TPrivacyCategory::SerialNumber => ['com.apple.quicktime.content.identifier', 'com.apple.quicktime.camera.identifier'],
		TPrivacyCategory::Timestamp => ['com.apple.quicktime.creationdate', 'com.apple.quicktime.year'],
		TPrivacyCategory::Software => ['com.apple.quicktime.software', 'com.apple.quicktime.version', 'com.android.version'],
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

	/** @var string The handler type of Apple's keyed metadata. */
	public const KeyedHandler = 'mdta';

	/** @var string The box of keyed metadata that names its keys. */
	public const KeysBox = 'keys';

	/** @var string[] The children of a user data box that are no text atom: the lists and packets read as what they are, and padding. */
	public const KnownUserData = [self::MetaBox, self::QuickTimeXmpAtom, self::FreeBox, self::SkipBox];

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

	/** @var bool Whether an item's old bytes are overwritten where another extent shares them. */
	private bool $_overwriteShared = false;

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
	 * Replaces the top-level boxes wholesale.
	 * @param array<int, TBMFFBox> $value The boxes in file order.
	 */
	public function setBoxes(array $value): void
	{
		$this->_boxes = array_values($value);
		$this->_items = null;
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
	 * Returns the bytes an item locates, reading them from the composed file.
	 * @param TBMFFItem $item The item.
	 * @return ?string The bytes, or null when the location cannot be resolved.
	 */
	public function getItemData(TBMFFItem $item): ?string
	{
		$composed = null;
		return $this->readItemData($item, $composed);
	}

	/**
	 * Reads the bytes an item locates from the file as composed, which is composed when the
	 * first item located by a file offset asks and kept for however many follow: composed
	 * for each, a file of a thousand items was laid out a thousand times over.
	 * @param TBMFFItem $item The item.
	 * @param ?string &$composed The composed file, null until it is needed.  Whoever holds
	 *   it lets it go when the file is changed.
	 * @return ?string The bytes, or null when the location cannot be resolved.
	 */
	private function readItemData(TBMFFItem $item, ?string &$composed): ?string
	{
		if ($item->getLength() === 0) {
			return null;
		}
		if ($item->getConstructionMethod() === TBMFFItem::IdatConstruction) {
			$idat = $this->getMetaBox()?->getChild(self::ItemDataBox)?->getPayload();
			return $idat === null ? null : (substr($idat, $item->getOffset(), $item->getLength()) ?: null);
		}
		if ($item->getConstructionMethod() !== TBMFFItem::FileConstruction) {
			return null;   // offsets relative to another item are not resolved
		}
		$composed ??= $this->compose();
		$data = substr($composed, $item->getOffset(), $item->getLength());
		return $data === '' ? null : $data;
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
	 * ({@see clearPrivateData()}) always works this way, whatever is said here, since
	 * leaving what it was asked to remove is the one thing it may not do.
	 * @param bool $value Whether to overwrite bytes that are shared.
	 */
	public function setOverwriteShared(bool $value): void
	{
		$this->_overwriteShared = $value;
	}

	/**
	 * Removes identifying information from the whole file by category
	 * ({@see TImageFile::clearPrivateData()}), {@see setOverwriteShared() overwriting} the
	 * bytes of an item that another extent shares for as long as the scrub runs.
	 * @param int $types The {@see TPrivacyCategory} flags to remove. Default {@see TPrivacyCategory::All}.
	 * @throws TIOException When an item that was cleaned holds bytes that cannot be taken
	 *   out of the file.
	 * @return int The number of fields, records, resources, and directories removed across every carrier.
	 */
	public function clearPrivateData(int $types = TPrivacyCategory::All): int
	{
		$asked = $this->_overwriteShared;
		$this->_overwriteShared = true;
		try {
			return parent::clearPrivateData($types);
		} finally {
			$this->_overwriteShared = $asked;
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
	 * {@see setOverwriteShared()} asked otherwise, as a scrub does: shared bytes are then
	 * overwritten like any others, and old bytes that no media data box holds, which cannot
	 * be zeroed without breaking the box they lie in, refuse the write.
	 * @param TBMFFItem $item The item to repoint.
	 * @param string $data The new bytes.
	 * @throws TIOException When the item cannot be repointed in place, the new offset or
	 *   length would not fit the field widths `iloc` already uses, or the old bytes were to
	 *   be overwritten and cannot be.
	 */
	public function setItemData(TBMFFItem $item, string $data): void
	{
		$meta = $this->getMetaBox();
		$iloc = $meta?->getChild(self::ItemLocationBox);
		$idat = $meta?->getChild(self::ItemDataBox);
		$was = $item->getLength();
		// The slot in the item data box is what the box holds from the item's offset, however
		// long the item says it is: the length is a number in the file, and padding new bytes
		// out to it built two gigabytes for an item that claimed them.
		$slot = $idat === null ? 0 : min($was, max(0, strlen($idat->getPayload()) - $item->getOffset()));
		if ($item->getConstructionMethod() === TBMFFItem::IdatConstruction && $idat !== null && strlen($data) <= $slot) {
			// Bytes in the item data box are written over where they lie, the rest of the
			// slot zeroed: the box keeps its length, so nothing in `meta` moves.
			$idat->setPayload(substr_replace($idat->getPayload(), str_pad($data, $slot, "\0"), $item->getOffset(), $slot));
			return;
		}
		if ($meta === null || $iloc === null || !$item->getIsWritable()) {
			throw new TIOException('bmff_item_not_writable', $item->getType());
		}
		$home = !$this->_overwriteShared && $this->isExtentShared($item, $iloc->getPayload()) ? null : $this->findExtentHome($item);
		if ($home !== null && strlen($data) <= $was) {
			// Written where the old bytes were: the slot keeps its size, so nothing moves.
			[$box, $at] = $home;
			$box->setPayload(substr_replace($box->getPayload(), str_pad($data, $was, "\0"), $at, $was));
			$iloc->setPayload($item->writeLocation($iloc->getPayload(), $item->getOffset(), strlen($data)));
			return;
		}
		// The payload lands in a new mdat appended after the last box; its offset is where
		// that box's payload will begin once the current boxes are composed.  Bytes after
		// the last box that are no box stay last, so they are not counted.
		$composed = $this->compose();
		if ($home === null && $this->_overwriteShared && trim(substr($composed, $item->getOffset(), $was), "\0") !== '') {
			throw new TIOException('bmff_item_bytes_stay', $item->getType());
		}
		$offset = strlen($composed) - strlen($this->_remainder) + 8;
		if (!$item->fits($offset, strlen($data))) {
			throw new TIOException('bmff_item_location_overflow', $item->getType());
		}
		if ($home !== null) {
			$home[0]->setPayload(substr_replace($home[0]->getPayload(), str_repeat("\0", $was), $home[1], $was));
		}
		$iloc->setPayload($item->writeLocation($iloc->getPayload(), $offset, strlen($data)));
		$this->_boxes[] = new (static::BoxClass)(self::MediaDataBox, $data);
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
	 * @throws TIOException When the file has no `meta` box, is not a still, or has no item id
	 *   left that an entry can describe.
	 * @return TBMFFItem The item that was added.
	 */
	public function addItem(string $type, string $data, string $name = '', string $contentType = ''): TBMFFItem
	{
		$before = $this->compose();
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
		});
		$item = $this->getItemById($id);
		if ($item === null) {
			// An entry describes its item in sixteen bits, so a file already holding 65535
			// items has no id left to give.
			$this->setBoxes(static::BoxClass::parseBoxes($before));
			throw new TIOException('bmff_item_id_too_wide', $id);
		}
		$this->setItemData($item, $data);
		return $item;
	}

	/**
	 * Returns the item of an id.
	 * @param int $id The item id.
	 * @return ?TBMFFItem The item, or null when absent.
	 */
	public function getItemById(int $id): ?TBMFFItem
	{
		foreach ($this->getItems() as $item) {
			if ($item->getId() === $id) {
				return $item;
			}
		}
		return null;
	}

	//
	// ─── The metadata carriers ───────────────────────────────────────────────
	//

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
		foreach ($this->getItems() as $item) {
			if ($item->getIsXmp()) {
				return $this->getItemData($item);
			}
		}
		return null;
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
		foreach ($this->getItems() as $item) {
			if ($item->getIsXmp()) {
				$this->setItemData($item, (string) $xmp);
				return;
			}
		}
		if ($xmp !== null && $this->getBox(self::MovieBox) === null && $this->getPrimaryItemId() !== null) {
			// A still keeps XMP the way HEIF defines it, as a MIME item beside the picture.
			$this->addItem(TBMFFItem::MimeType, $xmp, '', TBMFFItem::XmpContentType);
			return;
		}
		$this->setUuidBox(self::XmpUuid, $xmp);
	}

	/**
	 * Returns the parsed XMP packet.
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
	 * Sets (or removes, when null) the XMP packet.
	 * @param ?TXMP $xmp The XMP, or null to drop it.
	 */
	public function setXMP(?TXMP $xmp): void
	{
		$this->setXmpText($xmp?->toPacketText());
	}

	/**
	 * Returns the EXIF metadata of the `Exif` item, stepping over the four-byte offset that
	 * precedes the TIFF header.
	 * @return ?TEXIF The EXIF, or null when absent or unparsable.
	 */
	public function getEXIF(): ?TEXIF
	{
		$item = $this->getItem(TBMFFItem::ExifType);
		$payload = $item === null ? null : $this->getItemData($item);
		if ($payload === null || strlen($payload) < 4) {
			return null;
		}
		$tiff = substr($payload, 4 + (int) unpack('N', substr($payload, 0, 4))[1]);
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
	 * Returns the classic QuickTime user-data text atoms of `moov`/`udta`, each keyed by its
	 * four-character type.  An atom's payload is one or more `[length][language][text]`
	 * entries; the first is read.
	 * @return array<string, string> The atoms, empty when there are none.
	 */
	public function getUserDataAtoms(): array
	{
		$atoms = [];
		foreach ($this->getUserDataBox()?->getChildren() ?? [] as $atom) {
			if (in_array($atom->getType(), self::KnownUserData, true)) {
				continue;   // the iTunes list, a packet or padding, not a text atom
			}
			$payload = $atom->getPayload();
			if (strlen($payload) >= 4) {
				$length = (int) unpack('n', substr($payload, 0, 2))[1];
				$atoms[$atom->getType()] = substr($payload, 4, $length);
			}
		}
		return $atoms;
	}

	/**
	 * Sets (or removes, when null) one QuickTime user-data text atom, keeping the language of
	 * an atom that is already there.
	 * @param string $type The four-character atom type (e.g. {@see KeyTitle}).
	 * @param ?string $value The text, or null to remove the atom.
	 * @throws TIOException When the file has no movie box, or the size change cannot be
	 *   absorbed without moving the media.
	 */
	public function setUserDataAtom(string $type, ?string $value): void
	{
		$this->rewriteMovie(function () use ($type, $value): void {
			$udta = $this->requireUserDataBox();
			$language = self::UndefinedLanguage;
			$children = [];
			foreach ($udta->getChildren() as $atom) {
				if ($atom->getType() !== $type) {
					$children[] = $atom;
					continue;
				}
				if (strlen($atom->getPayload()) >= 4) {
					$language = (int) unpack('n', substr($atom->getPayload(), 2, 2))[1];
				}
			}
			if ($value !== null) {
				$children[] = new (static::BoxClass)($type, pack('n', strlen($value)) . pack('n', $language) . $value);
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
			foreach (static::BoxClass::parseBoxes($key->getPayload()) as $data) {
				if ($data->getType() !== self::DataBox || strlen($data->getPayload()) < 8) {
					continue;
				}
				if ((int) unpack('N', substr($data->getPayload(), 0, 4))[1] === self::TextTypeIndicator) {
					$tags[$key->getType()] = substr($data->getPayload(), 8);
					break;
				}
			}
		}
		return $tags;
	}

	/**
	 * Sets (or removes, when null) one iTunes-style tag, creating the `meta`/`ilst` chain
	 * when the file has none.
	 * @param string $key The four-character key (e.g. {@see KeyTitle}).
	 * @param ?string $value The text, or null to remove the key.
	 * @throws TIOException When the file has no movie box, or the size change cannot be
	 *   absorbed without moving the media.
	 */
	public function setItunesTag(string $key, ?string $value): void
	{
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
	 * @throws TIOException When the file has no movie box, or the size change cannot be
	 *   absorbed without moving the media.
	 */
	public function setUserDataValue(string $key, ?string $value): void
	{
		$hasAtom = isset($this->getUserDataAtoms()[$key]);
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
		foreach ($keyed['children'] ?? [] as $child) {
			foreach ($child->getType() === self::ItemListBox ? $child->getChildren() : [] as $value) {
				$name = $keyed['names'][(int) unpack('N', $value->getType())[1]] ?? null;
				foreach ($name === null ? [] : static::BoxClass::parseBoxes($value->getPayload()) as $data) {
					if ($data->getType() === self::DataBox && (int) unpack('N', str_pad(substr($data->getPayload(), 0, 4), 4, "\0"))[1] === self::TextTypeIndicator) {
						$values[$name] = substr($data->getPayload(), 8);
					}
				}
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
	 * Returns the ICC profile of the `colr` item property.  A `colr` box holding `nclx`
	 * describes a colour space by its coefficients rather than carrying a profile, so it
	 * reads as none.
	 * @return ?string The profile bytes, or null when the file carries no profile.
	 */
	public function getICCProfile(): ?string
	{
		$colr = $this->findColourBox();
		return $colr === null ? null : substr($colr->getPayload(), 4);
	}

	/**
	 * Sets (or removes, when null) the ICC profile, writing a `colr` box of the unrestricted
	 * `prof` type among the item properties and associating it with the primary item.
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
		$colr = $this->findColourBox();
		if ($profile === null) {
			if ($colr !== null) {
				$this->removeColourInPlace($colr);
			}
			return;
		}
		if ($this->fitColourInPlace($colr, $profile)) {
			return;
		}
		$this->resizeMeta(function () use ($profile): void {
			[$iprp, $ipco] = $this->requireProperties();
			// Re-found rather than captured: a failed in-place attempt restores the boxes,
			// which replaces every object in the tree.
			$colr = $this->findColourBox();
			if ($colr !== null) {
				$colr->setPayload(self::ColourTypeProfile . $profile);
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
	 * Writes the file to a target.
	 * @param mixed $target A writable {@see \Psr\Http\Message\StreamInterface} or PHP stream resource.
	 * @return int The number of bytes written.
	 */
	public function streamTo(mixed $target): int
	{
		return static::guardStream(function () use ($target): int {
			return $this->writeTo($target);
		});
	}

	/**
	 * Rebuilds the file from its boxes.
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
	 * Parses the box tree.
	 * @throws TIOException When the bytes do not start with a `ftyp` box.
	 */
	protected function parse(): void
	{
		$bytes = $this->getBytesDirect();
		if (!self::isBMFF($bytes)) {
			throw new TIOException('bmff_invalid', 'missing a leading ftyp box');
		}
		[$this->_boxes, $this->_remainder] = static::BoxClass::parseSequence($bytes);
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
				$this->_boxes[] = $replacement;   // the end is past every offset in the file
			}
			return;
		}
		$slot = strlen($this->_boxes[$index]->toBinary());
		$gap = $replacement === null ? null : self::slotGap($slot, strlen($replacement->toBinary()));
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
		$this->_boxes[$index] = $this->freeBox($slot - self::MinimumBox);
		$this->mergeAdjacentFreeSpace();
		if ($replacement !== null && !$this->placeInFreeSpace($replacement)) {
			$this->_boxes[] = $replacement;
		}
	}

	/**
	 * Writes a box into the file's existing free space, if any of it is the right size.  A
	 * `free` box is space the file has already set aside, so filling it moves nothing: every
	 * byte before and after stays exactly where it was.  The smallest run that can take the
	 * box is used, leaving the larger ones for a larger write later.
	 * @param TBMFFBox $box The box to place.
	 * @return bool Whether a free run took it.
	 */
	protected function placeInFreeSpace(TBMFFBox $box): bool
	{
		$want = strlen($box->toBinary());
		$best = null;
		$bestGap = null;
		foreach ($this->_boxes as $i => $candidate) {
			if (!in_array($candidate->getType(), [self::FreeBox, self::SkipBox], true)) {
				continue;
			}
			$gap = self::slotGap(strlen($candidate->toBinary()), $want);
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
	 * two runs too small to be useful into one that may not be.
	 */
	protected function mergeAdjacentFreeSpace(): void
	{
		$merged = [];
		foreach ($this->_boxes as $box) {
			$last = $merged === [] ? null : $merged[count($merged) - 1];
			$isFree = in_array($box->getType(), [self::FreeBox, self::SkipBox], true);
			if ($isFree && $last !== null && in_array($last->getType(), [self::FreeBox, self::SkipBox], true)) {
				$merged[count($merged) - 1] = $this->freeBox(strlen($last->toBinary()) + strlen($box->toBinary()) - self::MinimumBox);
				continue;
			}
			$merged[] = $box;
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
	 * @return array<int, TBMFFItem> The items.
	 */
	private function readItems(): array
	{
		$meta = $this->getMetaBox();
		if ($meta === null) {
			return [];
		}
		$items = $this->readItemInfo((string) $meta->getChild(self::ItemInfoBox)?->getPayload());
		$this->readItemLocations((string) $meta->getChild(self::ItemLocationBox)?->getPayload(), $items);
		return array_values($items);
	}

	/**
	 * Reads the `iinf` box: a version and flags, an entry count whose width the version
	 * decides, then one `infe` box per item.
	 * @param string $payload The `iinf` payload.
	 * @return array<int, TBMFFItem> The items, keyed by item id.
	 */
	private function readItemInfo(string $payload): array
	{
		if (strlen($payload) < 6) {
			return [];
		}
		$version = ord($payload[0]);
		$countWidth = $version === 0 ? 2 : 4;
		$pos = 4 + $countWidth;
		$items = [];
		foreach (static::BoxClass::parseBoxes(substr($payload, $pos)) as $entry) {
			if ($entry->getType() !== self::ItemInfoEntryBox) {
				continue;
			}
			$item = $this->readItemInfoEntry($entry->getPayload());
			if ($item !== null) {
				$items[$item->getId()] = $item;
			}
		}
		return $items;
	}

	/**
	 * Reads one `infe` entry: the item id (two bytes in version 2, four in version 3), the
	 * protection index, the item type, the name, and a `mime` item's content type.
	 * @param string $payload The `infe` payload.
	 * @return ?TBMFFItem The item, or null when the entry is too short or an older version.
	 */
	private function readItemInfoEntry(string $payload): ?TBMFFItem
	{
		$version = strlen($payload) > 0 ? ord($payload[0]) : 0;
		if ($version < 2 || strlen($payload) < 12) {
			return null;   // versions 0 and 1 describe a different, long-obsolete layout
		}
		$idWidth = $version === 2 ? 2 : 4;
		$id = $idWidth === 2
			? (int) unpack('n', substr($payload, 4, 2))[1]
			: (int) unpack('N', substr($payload, 4, 4))[1];
		$pos = 4 + $idWidth + 2;
		$item = new (static::ItemClass)($id, substr($payload, $pos, 4));
		$pos += 4;
		$item->setName($this->readCString($payload, $pos));
		if ($item->getType() === TBMFFItem::MimeType) {
			$item->setContentType($this->readCString($payload, $pos));
		}
		return $item;
	}

	/**
	 * Reads the item location table: its field widths, and one row per item saying where
	 * the item's extents begin.  The extents themselves are stepped over, not read, so an
	 * entry costs the same however many it declares.
	 * @param string $payload The `iloc` payload.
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
	 * @return ?array<int, array{0: int, 1: int, 2: int, 3: int}> For each extent that
	 *   holds anything: the item id, its construction method, where the extent begins and
	 *   where it ends.  Null where the table does not say where everything lies: there is
	 *   none, its extents state no length and so each runs to the end of what it lies in,
	 *   it is cut short, it names a place that is none in any file, or it holds more
	 *   extents than a file of its length is read for.
	 */
	private function readExtents(string $payload): ?array
	{
		[$offsetSize, $lengthSize, , $indexSize, $rows, , $count] = $this->readLocationTable($payload);
		if ($lengthSize === 0 || count($rows) < $count) {
			return null;
		}
		$step = $indexSize + $offsetSize + $lengthSize;
		$extents = [];
		$counted = 0;
		foreach ($rows as [$id, $construction, $base, , $extentCount, $pos]) {
			$counted += $extentCount;
			if ($pos + $extentCount * $step > strlen($payload) || !TImageFile::allowsPartCount($counted, strlen($payload))) {
				return null;
			}
			for ($e = 0; $e < $extentCount; $e++) {
				$pos += $indexSize;
				$offset = $this->readField($payload, $pos, $offsetSize);
				$length = $this->readField($payload, $pos, $lengthSize);
				if (!TBMFFItem::isLocatable($base, $offset, $length)) {
					return null;
				}
				if ($length > 0) {
					$extents[] = [$id, $construction, $base + $offset, $base + $offset + $length];
				}
			}
		}
		return $extents;
	}

	/**
	 * Joins ranges that touch or overlap.
	 * @param array<int, array{0: int, 1: int}> $ranges Where each begins and ends.
	 * @return array<int, array{0: int, 1: int}> The same bytes as ranges that do not touch,
	 *   in ascending order.
	 */
	private static function mergeRanges(array $ranges): array
	{
		usort($ranges, static fn (array $one, array $other): int => $one[0] <=> $other[0]);
		$merged = [];
		$last = -1;
		foreach ($ranges as [$from, $to]) {
			if ($last >= 0 && $from <= $merged[$last][1]) {
				$merged[$last][1] = max($merged[$last][1], $to);
			} else {
				$merged[++$last] = [$from, $to];
			}
		}
		return $merged;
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
		// The first range that ends after the span begins, by halving.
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
		$gaps = [];
		for (; $from < $to; $low++) {
			[$start, $end] = $merged[$low] ?? [$to, $to];   // past the last range, the span's own end
			if ($start > $from) {
				$gaps[] = [$from, min($start, $to)];
			}
			$from = max($from, $end);
		}
		return $gaps;
	}

	/**
	 * Joins each item to its location.  Only the first extent is modelled, so it is the only
	 * one read: walking the rest would cost 65535 steps an item on a table whose fields are
	 * all zero bytes wide, where no step moves forward.  A location that is not a place in any
	 * file ({@see TBMFFItem::isLocatable()}) is left unrecorded, so the item reads as having no
	 * data rather than as an error.
	 * @param string $payload The `iloc` payload.
	 * @param array<int, TBMFFItem> $items The items, keyed by id.
	 */
	private function readItemLocations(string $payload, array $items): void
	{
		[$offsetSize, $lengthSize, $baseOffsetSize, $indexSize, $rows] = $this->readLocationTable($payload);
		foreach ($rows as [$id, $construction, $base, $baseField, $extentCount, $pos]) {
			$item = $items[$id] ?? null;
			if ($item === null || $extentCount === 0) {
				continue;
			}
			$pos += $indexSize;
			$offsetField = $pos;
			$offset = $this->readField($payload, $pos, $offsetSize);
			$lengthField = $pos;
			$length = $this->readField($payload, $pos, $lengthSize);
			if (!TBMFFItem::isLocatable($base, $offset, $length)) {
				continue;
			}
			$item->setLocation(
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
	 * Indicates whether any other extent in the item location table overlaps the bytes an
	 * item locates.  Those bytes are then not the item's alone, and must be neither reused
	 * nor blanked.  Every extent of every file-located item is compared, the ones this class
	 * does not otherwise model included; an empty extent overlaps nothing.
	 * @param TBMFFItem $item The item.
	 * @param string $payload The `iloc` payload.
	 * @return bool Whether the item's bytes are shared.
	 */
	private function isExtentShared(TBMFFItem $item, string $payload): bool
	{
		[$offsetSize, $lengthSize, , $indexSize, $rows] = $this->readLocationTable($payload);
		$from = $item->getOffset();
		$to = $from + $item->getLength();
		foreach ($rows as [, $construction, $base, , $extentCount, $pos]) {
			if ($construction !== TBMFFItem::FileConstruction) {
				continue;
			}
			for ($e = 0; $e < $extentCount && $pos < strlen($payload); $e++) {
				$pos += $indexSize;
				$field = $pos;
				$offset = $this->readField($payload, $pos, $offsetSize);
				$length = $this->readField($payload, $pos, $lengthSize);
				if ($field === $item->getOffsetField() || $length === 0 || !TBMFFItem::isLocatable($base, $offset, $length)) {
					continue;   // the item's own extent, or one that locates nothing
				}
				if ($base + $offset < $to && $base + $offset + $length > $from) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Finds the media data box whose payload wholly holds the bytes an item locates.
	 * @param TBMFFItem $item The item.
	 * @param ?array<int, array{0: int, 1: int, 2: TBMFFBox}> $media Where the media data
	 *   boxes lie ({@see findMediaData()}), for a caller that places many items; found
	 *   here when not given.
	 * @return ?array{0: TBMFFBox, 1: int} The box and where in its payload the bytes begin;
	 *   null when the item locates nothing or its bytes are not inside one such box.
	 */
	private function findExtentHome(TBMFFItem $item, ?array $media = null): ?array
	{
		return $this->findRangeHome($media ?? $this->findMediaData(), $item->getOffset(), $item->getOffset() + $item->getLength());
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
	 * @return array<int, array{0: int, 1: int, 2: TBMFFBox}> For each, in file order: where
	 *   its payload begins, where it ends, and the box.
	 */
	private function findMediaData(): array
	{
		$media = [];
		$end = 0;
		foreach ($this->_boxes as $box) {
			$whole = array_sum(array_map('strlen', $box->toParts()));
			if ($box->getType() === self::MediaDataBox) {
				$media[] = [$end + $whole - strlen($box->getPayload()), $end + $whole, $box];
			}
			$end += $whole;
		}
		return $media;
	}

	/**
	 * Empties items in one pass over the file: the bytes of each are zeroed where they
	 * lie, shared or not, and its length is written as none.  It is what
	 * {@see setItemData()} does with no bytes for one item, {@see setOverwriteShared()}
	 * asked for, done for many at the cost of the file once: one at a time, each wrote
	 * the media data and the location table again.
	 * @param TBMFFItem[] $items The items, each holding bytes.
	 * @throws TIOException When an item has no single file-located extent, or its bytes
	 *   are held by no media data box.
	 */
	private function blankItems(array $items): void
	{
		$meta = $this->getMetaBox();
		$iloc = $meta?->getChild(self::ItemLocationBox);
		$idat = $meta?->getChild(self::ItemDataBox);
		$media = $this->findMediaData();
		$table = (string) $iloc?->getPayload();
		$spans = [];
		foreach ($items as $item) {
			if ($item->getConstructionMethod() === TBMFFItem::IdatConstruction && $idat !== null) {
				// In the item data box: zeroed as far as the box goes, the item left as it is.
				$spans[spl_object_id($idat)][] = [$idat, $item->getOffset(), min($item->getLength(), max(0, strlen($idat->getPayload()) - $item->getOffset()))];
				continue;
			}
			if (!$item->getIsWritable()) {
				throw new TIOException('bmff_item_not_writable', $item->getType());
			}
			$home = $this->findExtentHome($item, $media);
			if ($home === null) {
				throw new TIOException('bmff_item_bytes_stay', $item->getType());
			}
			$spans[spl_object_id($home[0])][] = [$home[0], $home[1], $item->getLength()];
			$item->writeLocationInto($table, $item->getOffset(), 0);
		}
		$this->zeroSpans($spans);
		$iloc?->setPayload($table);
	}

	/**
	 * Writes zeros over spans of the payloads of boxes.  Each box is written once: its
	 * payload between the spans, and zeros in them, so it keeps its length.
	 * @param array<int, array<int, array{0: TBMFFBox, 1: int, 2: int}>> $spans By box, the
	 *   spans in it: the box, where the span begins in its payload, and its length.
	 */
	private function zeroSpans(array $spans): void
	{
		foreach ($spans as $held) {
			usort($held, static fn (array $one, array $other): int => $one[1] <=> $other[1]);
			$box = $held[0][0];
			$payload = $box->getPayload();
			$parts = [];
			$at = 0;
			foreach ($held as [, $from, $length]) {
				$to = max($at, $from + $length);
				$from = max($at, $from);   // two items may name the same bytes
				$parts[] = substr($payload, $at, $from - $at);
				$parts[] = str_repeat("\0", $to - $from);
				$at = $to;
			}
			$parts[] = substr($payload, $at);
			$box->setPayload(implode('', $parts));
		}
	}

	//
	// ─── Thumbnails, and media data no item names ────────────────────────────
	//

	/**
	 * Reads the item references of a box: each says that one item has to do with others,
	 * and its type says what.
	 * @param ?TBMFFBox $iref The `iref` box, or null for a file with none.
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
		foreach ($iref->getChildren() as $box) {
			$payload = $box->getPayload();
			$pos = 0;
			$from = $this->readField($payload, $pos, $width);
			$count = $this->readField($payload, $pos, 2);
			$to = [];
			for ($i = 0; $i < $count && $pos < strlen($payload); $i++) {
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
	 * never one, nor is an item that has a thumbnail of its own.
	 * @return int[] The item ids.
	 */
	protected function findThumbnailItems(): array
	{
		$thumbnails = [];
		$pictures = [(int) $this->getPrimaryItemId() => true];
		$pending = [];
		$referrers = [];
		foreach ($this->readReferences($this->getMetaBox()?->getChild(self::ItemReferenceBox)) as [$box, $from, $to]) {
			if ($box->getType() === self::ThumbnailReference) {
				$thumbnails[$from] = true;
				$pictures += array_fill_keys($to, true);
			}
			$pending[$from] = ($pending[$from] ?? 0) + count($to);
			foreach ($to as $id) {
				$referrers[$id][] = $from;
			}
		}
		$thumbnails = array_diff_key($thumbnails, $pictures);
		// Each item is come to once for every reference it makes: the last of them that
		// leads to a thumbnail is what says the item refers to nothing else.
		$queue = array_keys($thumbnails);
		while ($queue !== []) {
			foreach ($referrers[array_pop($queue)] ?? [] as $from) {
				if (--$pending[$from] === 0 && !isset($pictures[$from])) {
					$thumbnails[$from] = true;
					$queue[] = $from;
				}
			}
		}
		return array_keys($thumbnails);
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
		$ids = array_fill_keys($this->findThumbnailItems(), true);
		if ($meta === null || $ids === []) {
			return 0;
		}
		$was = strlen($meta->toBinary());
		$table = (string) $meta->getChild(self::ItemLocationBox)?->getPayload();
		$extents = $this->readExtents($table);
		if ($extents === null && $table !== '') {
			throw new TIOException('bmff_thumbnail_unlocated');
		}
		$this->zeroSpans($this->findOwnSpans($extents ?? [], $ids, $meta->getChild(self::ItemDataBox)));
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
		$meta->addChild($this->freeBox($was - strlen($meta->toBinary()) - self::MinimumBox));
		$this->_items = null;
		return count($ids);
	}

	/**
	 * Finds the bytes that are items' own: what their extents name and no extent of any
	 * other item does.
	 * @param array<int, array{0: int, 1: int, 2: int, 3: int}> $extents Every extent
	 *   ({@see readExtents()}).
	 * @param array<int, true> $ids The items, by id.
	 * @param ?TBMFFBox $idat The item data box, or null for a file with none.
	 * @throws TIOException When bytes in the file are held by no media data box.
	 * @return array<int, array<int, array{0: TBMFFBox, 1: int, 2: int}>> The spans, by box
	 *   ({@see zeroSpans()}).
	 */
	private function findOwnSpans(array $extents, array $ids, ?TBMFFBox $idat): array
	{
		$theirs = [];
		$others = [];
		foreach ($extents as [$id, $construction, $from, $to]) {
			if (isset($ids[$id])) {
				$theirs[$construction][] = [$from, $to];
			} else {
				$others[$construction][] = [$from, $to];
			}
		}
		$media = $this->findMediaData();
		$spans = [];
		foreach ($theirs as $construction => $ranges) {
			$kept = self::mergeRanges($others[$construction] ?? []);
			foreach (self::mergeRanges($ranges) as [$begin, $end]) {
				foreach (self::findGaps($kept, $begin, $end) as [$from, $to]) {
					if ($construction === TBMFFItem::FileConstruction) {
						$home = $this->findRangeHome($media, $from, $to);
						if ($home === null) {
							throw new TIOException('bmff_thumbnail_bytes_stay');
						}
						$spans[spl_object_id($home[0])][] = [$home[0], $home[1], $to - $from];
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
		$width = ord(($payload . "\0")[0]) === 0 ? 2 : 4;
		$at = 4 + $width;
		$spans = [];
		foreach (static::BoxClass::parseBoxes((string) substr($payload, $at)) as $entry) {
			$length = strlen($entry->toBinary());
			$item = $entry->getType() === self::ItemInfoEntryBox ? $this->readItemInfoEntry($entry->getPayload()) : null;
			if ($item !== null && isset($ids[$item->getId()])) {
				$spans[] = [$at, $at + $length];
			}
			$at += $length;
		}
		$iinf->setPayload($this->cutRows($payload, $spans, 4, $width));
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
			if (isset($ids[$id])) {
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
			$left = array_values(array_filter($to, static fn (int $id): bool => !isset($ids[$id])));
			if (isset($ids[$from]) || ($left === [] && $to !== [])) {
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
		$idWidth = ord(($payload . "\0")[0]) < 1 ? 2 : 4;
		$step = (ord((substr($payload, 3, 1) . "\0")[0]) & 1) + 1;   // an index is seven bits or fifteen
		$pos = 4;
		$count = $this->readField($payload, $pos, 4);
		$spans = [];
		for ($i = 0; $i < $count && $pos < strlen($payload); $i++) {
			$start = $pos;
			$id = $this->readField($payload, $pos, $idWidth);
			$total = $this->readField($payload, $pos, 1);
			$pos += $total * $step;
			if (isset($ids[$id])) {
				$spans[] = [$start, $pos];
			}
		}
		$ipma->setPayload($this->cutRows($payload, $spans, 4, 4));
	}

	/**
	 * Finds the bytes of the media data boxes of a still that no item is stored in and
	 * that hold something: what an editor left when it gave an item new bytes elsewhere,
	 * or anything put there.  In a still the item location table is every reference
	 * there is to those boxes, so what it does not name is no part of any picture; a
	 * file with a movie in it is addressed by the movie's tables too, which this class
	 * does not read, and nothing is said of it.  Nor of a file whose table does not say
	 * where everything lies ({@see readExtents()}).
	 * @return array<int, array<int, array{0: TBMFFBox, 1: int, 2: int}>> The spans, by box
	 *   ({@see zeroSpans()}).
	 */
	protected function findUnnamedMediaData(): array
	{
		$extents = $this->readExtents((string) $this->getBox(self::MetaBox)?->getChild(self::ItemLocationBox)?->getPayload());
		if ($extents === null || $this->getBox(self::MovieBox) !== null || $this->getBox('moof') !== null) {
			return [];
		}
		$named = [];
		foreach ($extents as [, $construction, $from, $to]) {
			if ($construction === TBMFFItem::FileConstruction) {
				$named[] = [$from, $to];
			}
		}
		$named = self::mergeRanges($named);
		$found = [];
		foreach ($this->findMediaData() as [$begin, $end, $box]) {
			$payload = $box->getPayload();
			foreach (self::findGaps($named, $begin, $end) as [$from, $to]) {
				if (strspn($payload, "\0", $from - $begin, $to - $from) < $to - $from) {
					$found[spl_object_id($box)][] = [$box, $from - $begin, $to - $from];
				}
			}
		}
		return $found;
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
	 * through their own accessors.
	 * @param int $types The {@see TPrivacyCategory} flags to remove.
	 * @return int The number of values removed.
	 */
	protected function clearFormatPrivateData(int $types): int
	{
		$removed = 0;
		foreach (self::PrivacyKeys as $category => $keys) {
			if (!($types & $category)) {
				continue;
			}
			foreach ($keys as $key) {
				// By the key and not by the text: a tag may hold a picture or a number.
				$atom = isset($this->getUserDataAtoms()[$key]);
				$tag = array_filter($this->getItemListBox()?->getChildren() ?? [], static fn (TBMFFBox $item): bool => $item->getType() === $key) !== [];
				if ($atom) {
					$this->setUserDataAtom($key, null);
				}
				if ($tag) {
					$this->setItunesTag($key, null);
				}
				$removed += (int) ($atom || $tag);
				// The same atom in the user data of a track, blanked where it lies.
				foreach ($this->findTrackAtoms() as $atom) {
					if ($atom->getType() === $key) {
						$this->blankBox($atom);
						$removed++;
					}
				}
			}
		}
		if ($types & TPrivacyCategory::Software) {
			$removed += $this->clearHandlerNames() + $this->clearCompressorNames();
		}
		if ($types & TPrivacyCategory::Timestamp) {
			$removed += $this->clearHeaderTimes();
		}
		if ($types & TPrivacyCategory::Description) {
			$removed += $this->overwriteItemText(null, false);
			// What a user wrote of an item: a name, a description and tags, held as a property.
			foreach ($this->getMetaBox()?->getChild(self::ItemPropertiesBox)?->getChild(self::ItemPropertyContainerBox)?->getChildren() ?? [] as $property) {
				if ($property->getType() === 'udes') {
					$this->blankBox($property);   // the property keeps its place, so none is numbered again
					$removed++;
				}
			}
		}
		if ($types & TPrivacyCategory::Thumbnail) {
			$removed += $this->removeThumbnailItems();
		}
		$credentials = $types & TPrivacyCategory::ContentCredentials ? $this->findItemsOf(TPrivacyCategory::ContentCredentials) : [];
		if ($credentials !== []) {
			$this->blankItems($credentials);
			$removed += count($credentials);
		}
		return $removed + $this->clearKeyedMetadata($types & ~TPrivacyCategory::Unread);
	}

	/**
	 * Says what an item is to a scrub: the record of the file's own making has a category
	 * of its own, and metadata that is not the packet ({@see MetadataItemTypes}) is of
	 * unknown purpose.  Every other item is kept, or is a carrier that is read.
	 * @param TBMFFItem $item The item.
	 * @return int 0 for an item that is kept or read, else the {@see TPrivacyCategory} flag.
	 */
	protected function itemCategory(TBMFFItem $item): int
	{
		$type = $item->getType();
		if (in_array($type, self::CredentialsItemTypes, true)) {
			return TPrivacyCategory::ContentCredentials;
		}
		return in_array($type, self::MetadataItemTypes, true) && !$item->getIsXmp() ? TPrivacyCategory::UnknownBlock : 0;
	}

	/**
	 * Lists the items of a category that hold anything.
	 * @param int $category What {@see itemCategory()} says of them.
	 * @return TBMFFItem[] The items.
	 */
	protected function findItemsOf(int $category): array
	{
		$composed = null;
		return array_values(array_filter(
			$this->getItems(),
			function (TBMFFItem $item) use ($category, &$composed): bool {
				return $this->itemCategory($item) === $category && trim((string) $this->readItemData($item, $composed), "\0") !== '';
			},
		));
	}

	/**
	 * Writes spaces over text an item's entry holds, where it lies: the name an item was
	 * given, unless it is only the name of its kind (`Exif`, `XMP`); or, for an item
	 * nothing is known of, everything its entry says after its type.  The entry keeps its
	 * length and each string its end, so nothing in the file moves and what follows a
	 * name is still read as what it is.
	 * @param ?int[] $ids The ids of the items, or null for every item.
	 * @param bool $whole Whether everything after the type is written over, not the name alone.
	 * @return int The number of entries that were changed.
	 */
	protected function overwriteItemText(?array $ids, bool $whole): int
	{
		$info = $this->getMetaBox()?->getChild(self::ItemInfoBox);
		$payload = (string) $info?->getPayload();
		$changed = 0;
		$at = strlen($payload) < 6 ? strlen($payload) : 4 + (ord($payload[0]) === 0 ? 2 : 4);
		foreach (static::BoxClass::parseBoxes(substr($payload, $at)) as $entry) {
			$body = $entry->getPayload();
			$length = strlen($entry->toBinary());
			$idWidth = str_starts_with($body, "\x03") ? 4 : 2;
			$id = (int) hexdec(bin2hex(substr($body, 4, $idWidth)));
			// Past the version, the flags, the id, the protection index and the type.
			$from = 4 + $idWidth + 2 + 4;
			if ($entry->getType() === self::ItemInfoEntryBox && strlen($body) > $from && ($ids === null || in_array($id, $ids, true))) {
				$to = $whole ? strlen($body) : $from + strcspn($body, "\0", $from);
				$text = substr($body, $from, $to - $from);
				$blank = (string) preg_replace('/[^\x00 ]/', ' ', $text);
				// A name that only says what kind of item it is names nothing.
				$plain = !$whole && in_array($text, [trim(substr($body, $from - 4, 4)), 'XMP'], true);
				if ($blank !== $text && !$plain) {
					$payload = substr_replace($payload, $blank, $at + $length - strlen($body) + $from, $to - $from);
					$changed++;
				}
			}
			$at += $length;
		}
		if ($changed > 0) {
			$info->setPayload($payload);
			$this->_items = null;   // read again, with the names they now have
		}
		return $changed;
	}

	/**
	 * Zeroes the times the headers of a movie, of each track and of each track's media
	 * state: when it was made and when it was last changed.  They are numbers in a header
	 * that says much else, so they are zeroed where they lie, which is how a header says
	 * it states no time.
	 * @return int The number of headers whose times were zeroed.
	 */
	protected function clearHeaderTimes(): int
	{
		$cleared = 0;
		$pending = $this->_boxes;
		while ($pending !== []) {
			$box = array_pop($pending);
			if (in_array($box->getType(), ['mvhd', 'tkhd', 'mdhd'], true)) {
				// After the version and the flags: two times of four bytes each, or of eight in version 1.
				$payload = $box->getPayload();
				$width = str_starts_with($payload, "\x01") ? 16 : 8;
				if (trim(substr($payload, 4, $width), "\0") !== '') {
					$box->setPayload(substr_replace($payload, str_repeat("\0", min($width, strlen($payload) - 4)), 4, $width));
					$cleared++;
				}
			} elseif ($box->getIsContainer()) {
				array_push($pending, ...$box->getChildren());
			}
		}
		return $cleared;
	}

	/**
	 * Empties the name each handler box gives itself: text after the fields that say what
	 * the handler is, where a writer names itself or its product.  It is zeroed where it
	 * lies, so the box keeps its length.
	 * @return int The number of names emptied.
	 */
	protected function clearHandlerNames(): int
	{
		$cleared = 0;
		$pending = $this->_boxes;
		while ($pending !== []) {
			$box = array_pop($pending);
			if ($box->getType() === self::HandlerBox) {
				$payload = $box->getPayload();
				if (trim(substr($payload, 24), "\0") !== '') {
					$box->setPayload(substr($payload, 0, 24) . str_repeat("\0", strlen($payload) - 24));
					$cleared++;
				}
			} elseif ($box->getIsContainer()) {
				array_push($pending, ...$box->getChildren());
			}
		}
		// Keyed metadata as QuickTime writes it has nothing before its children, and is
		// not read as a box of boxes: its handler is found the way its keys are.
		foreach ($this->findMovieMetaBoxes() as $meta) {
			$at = strlen($this->readKeyedMetadata($meta)['lead'] ?? '');
			foreach ($this->readKeyedMetadata($meta)['children'] ?? [] as $child) {
				$length = strlen($child->getPayload()) - 24;
				if ($child->getType() === self::HandlerBox && trim(substr($child->getPayload(), 24), "\0") !== '') {
					$body = substr($meta->toBinary(), $meta->getUsesLargeSize() ? 16 : 8);
					$meta->setPayload(substr_replace($body, str_repeat("\0", $length), $at + 32, $length));
					$cleared++;
				}
				$at += strlen($child->toBinary());
			}
		}
		return $cleared;
	}

	/**
	 * Empties the compressor name of each description of a video track's samples: 32
	 * bytes in which an encoder names itself, zeroed where they lie.
	 * @return int The number of names emptied.
	 */
	protected function clearCompressorNames(): int
	{
		$cleared = 0;
		foreach ($this->getBox(self::MovieBox)?->getChildren() ?? [] as $track) {
			$media = $track->getType() === self::TrackBox ? $track->getChild('mdia') : null;
			if (substr((string) $media?->getChild(self::HandlerBox)?->getPayload(), 8, 4) !== 'vide') {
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
				if (trim(substr($payload, $at + 50, 32), "\0") !== '') {
					$payload = substr_replace($payload, str_repeat("\0", 32), $at + 50, 32);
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
	 * Lists the atoms of each track's user data.
	 * @return TBMFFBox[] The atoms.
	 */
	protected function findTrackAtoms(): array
	{
		$atoms = [];
		foreach ($this->getBox(self::MovieBox)?->getChildren() ?? [] as $track) {
			foreach ($track->getType() === self::TrackBox ? $track->getChildren() : [] as $inner) {
				if ($inner->getType() === self::UserDataBox) {
					array_push($atoms, ...$inner->getChildren());
				}
			}
		}
		return $atoms;
	}

	/**
	 * Lists the `meta` boxes of a movie outside its own user data, where the iTunes list
	 * is: the movie's own, each track's, and the one in each track's user data.
	 * @return TBMFFBox[] The boxes.
	 */
	protected function findMovieMetaBoxes(): array
	{
		$boxes = [];
		foreach ($this->getBox(self::MovieBox)?->getChildren() ?? [] as $child) {
			if ($child->getType() === self::MetaBox) {
				$boxes[] = $child;
			}
			foreach ($child->getType() === self::TrackBox ? $child->getChildren() : [] as $inner) {
				if ($inner->getType() === self::MetaBox) {
					$boxes[] = $inner;
				}
			}
		}
		foreach ($this->findTrackAtoms() as $atom) {
			if ($atom->getType() === self::MetaBox) {
				$boxes[] = $atom;
			}
		}
		return $boxes;
	}

	/**
	 * Reads Apple's keyed metadata from a `meta` box: a handler of type `mdta`, a `keys`
	 * box that names each key, and an `ilst` whose values are typed by the place of their
	 * key.  QuickTime writes the box with nothing before its children and ISO files with
	 * the four bytes of a full box, so both are read, told apart by where the handler is.
	 * @param TBMFFBox $meta The box.
	 * @return ?array{lead: string, children: TBMFFBox[], keys: int, entries: array<int, string>, names: array<int, string>}
	 *   The bytes before the children, the children, the place of the `keys` box among
	 *   them, and each key's entry and name by its number, from 1; null when the box is
	 *   not keyed metadata.
	 */
	protected function readKeyedMetadata(TBMFFBox $meta): ?array
	{
		$body = substr($meta->toBinary(), $meta->getUsesLargeSize() ? 16 : 8);
		$lead = array_search(self::HandlerBox, [4 => substr($body, 4, 4), 8 => substr($body, 8, 4)], true);
		if ($lead === false) {
			return null;
		}
		$children = static::BoxClass::parseBoxes(substr($body, $lead - 4));
		$keys = null;
		$handler = '';
		foreach ($children as $index => $child) {
			if ($child->getType() === self::HandlerBox) {
				$handler = substr($child->getPayload(), 8, 4);
			} elseif ($child->getType() === self::KeysBox) {
				$keys ??= $index;
			}
		}
		if ($handler !== self::KeyedHandler || $keys === null) {
			return null;
		}
		$payload = $children[$keys]->getPayload();
		$entries = [];
		$names = [];
		for ($pos = 8; $pos + 8 <= strlen($payload); $pos += $size) {
			$size = (int) unpack('N', substr($payload, $pos, 4))[1];
			if ($size < 8 || $pos + $size > strlen($payload)) {
				break;
			}
			$entries[count($entries) + 1] = substr($payload, $pos, $size);
			$names[count($names) + 1] = substr($payload, $pos + 8, $size - 8);
		}
		return ['lead' => substr($body, 0, $lead - 4), 'children' => $children, 'keys' => $keys, 'entries' => $entries, 'names' => $names];
	}

	/**
	 * Tells what a key of Apple's keyed metadata falls under.
	 * @param string $name The key.
	 * @return int The {@see PrivacyCategory} flag that removes it:
	 *   {@see TPrivacyCategory::UnknownBlock} for a key with no known purpose, and none for
	 *   one that describes the video.
	 */
	protected function keyedCategory(string $name): int
	{
		foreach (self::KeyedPrivacyKeys as $category => $names) {
			if (in_array($name, $names, true)) {
				return $category;
			}
		}
		return in_array($name, self::KeyedPictureKeys, true) ? 0 : TPrivacyCategory::UnknownBlock;
	}

	/**
	 * Removes keys of Apple's keyed metadata by category, from the movie's and from each
	 * track's: the key leaves the list of keys with its value, and the values that stay
	 * are numbered again.  A value whose number names no key means nothing, and is not
	 * kept by a box that is rewritten.
	 * @param int $types The {@see PrivacyCategory} flags to remove.
	 * @throws TIOException When the movie box cannot give up the bytes without moving the media.
	 * @return int The number of keys removed.
	 */
	protected function clearKeyedMetadata(int $types): int
	{
		$removed = 0;
		foreach ($this->findMovieMetaBoxes() as $meta) {
			$keyed = $this->readKeyedMetadata($meta);
			$drop = array_filter($keyed['names'] ?? [], fn (string $name): bool => ($this->keyedCategory($name) & $types) !== 0);
			if ($keyed === null || $drop === []) {
				continue;
			}
			$this->rewriteMovie(function () use ($meta, $keyed, $drop): void {
				$numbers = [];
				$entries = '';
				foreach (array_diff_key($keyed['entries'], $drop) as $number => $entry) {
					$numbers[$number] = count($numbers) + 1;
					$entries .= $entry;
				}
				$children = $keyed['children'];
				$head = substr($children[$keyed['keys']]->getPayload(), 0, 4);
				$children[$keyed['keys']] = new (static::BoxClass)(self::KeysBox, $head . pack('N', count($numbers)) . $entries);
				foreach ($children as $index => $child) {
					if ($child->getType() !== self::ItemListBox) {
						continue;
					}
					$values = '';
					foreach ($child->getChildren() as $value) {
						$number = (int) unpack('N', $value->getType())[1];
						if (isset($numbers[$number])) {
							$values .= (new (static::BoxClass)(pack('N', $numbers[$number]), $value->getPayload()))->toBinary();
						}
					}
					// Given as bytes, which a box of a type that holds boxes takes only this way.
					$children[$index] = new (static::BoxClass)(self::ItemListBox);
					$children[$index]->setPayload($values);
				}
				$meta->setPayload($keyed['lead'] . implode('', array_map(static fn (TBMFFBox $box): string => $box->toBinary(), $children)));
			});
			$removed += count($drop);
		}
		return $removed;
	}

	/**
	 * Finds what the file holds that this class does not read: metadata items beyond the
	 * one of each kind that is read ({@see findUnreadItems()}), the metadata of a movie
	 * outside its own user data ({@see findUnreadMovieBoxes()}), and `uuid` boxes of
	 * anyone's but Adobe's XMP.  Nothing here is taken out of the file, since everything
	 * after it would move: an item's bytes are zeroed where they lie, and a box becomes
	 * free space of the same length.
	 * @return array<string, array{0: int, 1: string, 2: \Closure}> By name: the flag, what
	 *   it is and how much, and a function that removes it.
	 */
	protected function findUnreadData(): array
	{
		$found = [];
		$items = $this->findUnreadItems();
		if ($items !== []) {
			$bytes = array_sum(array_map(static fn (TBMFFItem $item): int => $item->getLength(), $items));
			$found['metadata items not read'] = [
				TPrivacyCategory::UnreadCarrier,
				self::describeUnread(count($items), 'item', $bytes, 'a second copy, one that did not parse, or the copy that is not the one read'),
				fn () => $this->blankItems($this->findUnreadItems()),
			];
		}
		$size = static fn (array $boxes): int => array_sum(array_map(static fn (TBMFFBox $box): int => strlen($box->toBinary()), $boxes));
		$movie = $this->findUnreadMovieBoxes();
		if ($movie !== []) {
			$found['movie metadata not read'] = [
				TPrivacyCategory::UnreadCarrier,
				self::describeUnread(count($movie), 'box', $size($movie), 'metadata in a form that is not read, or a QuickTime XMP packet that did not parse'),
				fn () => array_map([$this, 'blankBox'], $this->findUnreadMovieBoxes()),
			];
		}
		$keys = [];
		foreach ($this->findMovieMetaBoxes() as $meta) {
			foreach ($this->readKeyedMetadata($meta)['names'] ?? [] as $name) {
				if ($this->keyedCategory($name) === TPrivacyCategory::UnknownBlock) {
					$keys[] = $name;
				}
			}
		}
		if ($keys !== []) {
			$found['keyed metadata of unknown purpose'] = [
				TPrivacyCategory::UnknownBlock,
				self::describeUnread(count($keys), 'key', strlen(implode('', $keys)), 'not a key this library knows'),
				fn () => $this->clearKeyedMetadata(TPrivacyCategory::UnknownBlock),
			];
		}
		$atoms = $this->findUnknownUserData();
		if ($atoms !== []) {
			$found['user data of unknown purpose'] = [
				TPrivacyCategory::UnknownBlock,
				self::describeUnread(count($atoms), 'atom', $size($atoms), 'not an atom this library knows'),
				fn () => array_map([$this, 'blankBox'], $this->findUnknownUserData()),
			];
		}
		$strangers = $this->findItemsOf(TPrivacyCategory::UnknownBlock);
		if ($strangers !== []) {
			$bytes = array_sum(array_map(static fn (TBMFFItem $item): int => $item->getLength(), $strangers));
			$found['items of unknown purpose'] = [
				TPrivacyCategory::UnknownBlock,
				self::describeUnread(count($strangers), 'item', $bytes, 'not an item this library knows'),
				function (): void {
					$items = $this->findItemsOf(TPrivacyCategory::UnknownBlock);
					$this->blankItems($items);
					$this->overwriteItemText(array_map(static fn (TBMFFItem $item): int => $item->getId(), $items), true);
				},
			];
		}
		$filled = $this->findFilledFreeSpace();
		if ($filled !== []) {
			$found['free space that holds data'] = [
				TPrivacyCategory::UnknownBlock,
				self::describeUnread(count($filled), 'box', $size($filled), 'bytes left where free space is declared'),
				function (): void {
					foreach ($this->findFilledFreeSpace() as $box) {
						$box->setPayload(str_repeat("\0", strlen($box->getPayload())));   // the same length: nothing moves
					}
				},
			];
		}
		$unnamed = $this->findUnnamedMediaData();
		if ($unnamed !== []) {
			$runs = array_merge(...array_values($unnamed));
			$found['media data no item names'] = [
				TPrivacyCategory::UnknownBlock,
				self::describeUnread(count($runs), 'run', array_sum(array_column($runs, 2)), 'bytes of a media data box that no item is stored in'),
				fn () => $this->zeroSpans($this->findUnnamedMediaData()),
			];
		}
		// At the top of the file, in the movie box and in each track: a uuid box is whose
		// its identifier says, and this class knows the one that holds a packet.
		$foreign = function (): array {
			$movie = $this->getBox(self::MovieBox)?->getChildren() ?? [];
			$tracks = array_map(static fn (TBMFFBox $box): array => $box->getType() === self::TrackBox ? $box->getChildren() : [], $movie);
			return array_values(array_filter(
				array_merge($this->_boxes, $movie, ...$tracks),
				static fn (TBMFFBox $box): bool => $box->getUserType() !== null && $box->getUserType() !== self::XmpUuid,
			));
		};
		$strange = fn (): array => array_values(array_filter($this->_boxes, static fn (TBMFFBox $box): bool => !in_array($box->getType(), self::KnownBoxes, true)));
		if ($strange() !== []) {
			$found['boxes of unknown purpose'] = [
				TPrivacyCategory::UnknownBlock,
				self::describeUnread(count($strange()), 'box', $size($strange()), 'not a box this library knows at the top of a file'),
				fn () => array_map([$this, 'blankBox'], $strange()),
			];
		}
		if ($foreign() !== []) {
			$found['uuid boxes of unknown purpose'] = [
				TPrivacyCategory::UnknownBlock,
				self::describeUnread(count($foreign()), 'box', $size($foreign()), 'not a box this library knows'),
				fn () => array_map([$this, 'blankBox'], $foreign()),
			];
		}
		return $found;
	}

	/**
	 * Finds the free-space boxes, at any depth, that hold anything but zeros: what was
	 * left behind where a box was vacated, or put there.
	 * @return TBMFFBox[] The boxes.
	 */
	protected function findFilledFreeSpace(): array
	{
		$filled = [];
		$pending = $this->_boxes;
		while ($pending !== []) {
			$box = array_pop($pending);
			if (in_array($box->getType(), [self::FreeBox, self::SkipBox], true)) {
				if (trim($box->getPayload(), "\0") !== '') {
					$filled[] = $box;
				}
			} elseif ($box->getIsContainer()) {
				array_push($pending, ...$box->getChildren());
			}
		}
		return $filled;
	}

	/**
	 * Finds the metadata items that are not read: an Exif item after the first, an XMP
	 * item after the first or beside the `uuid` box that is read in its place, and a
	 * first Exif item that does not parse.  An item that holds nothing, or nothing but
	 * zeros, is one already removed.
	 * @return TBMFFItem[] The items.
	 */
	protected function findUnreadItems(): array
	{
		$unread = [];
		// The second copies that are read are cleaned by category, and are not unread.
		$further = array_column(array_intersect_key($this->findFurtherCopies(), $this->findReadCopies()), 3);
		$composed = null;   // the file as it would be written, composed once for all the items
		$exif = false;
		$xmp = array_filter($this->_boxes, static fn (TBMFFBox $box): bool => $box->getUserType() === self::XmpUuid) !== [];
		foreach ($this->getItems() as $item) {
			$second = $item->getIsXmp() ? $xmp : $exif;
			if ($item->getType() === TBMFFItem::ExifType) {
				$second = $exif || $this->getEXIF() === null;
				$exif = true;
			} elseif ($item->getIsXmp()) {
				$xmp = true;
			} else {
				continue;
			}
			if ($second && trim((string) $this->readItemData($item, $composed), "\0") !== '' && !in_array($item, $further, true)) {
				$unread[] = $item;
			}
		}
		return $unread;
	}

	/**
	 * Lists the Exif and XMP items beside the one of each that is read: a second item,
	 * and an XMP item in a file whose packet is read from its `uuid` box.
	 * @return array<int, array{0: string, 1: \Closure|string, 2: \Closure, 3: ?TBMFFItem}> The
	 *   copies, as {@see TImageFile::findFurtherCopies()} gives them, each with its item.
	 */
	protected function findFurtherCopies(): array
	{
		$copies = [];
		// The file as it would be written, composed when the first copy is read and kept
		// for the ones after it, until one of them is written.
		$composed = null;
		$seen = ['XMP' => array_filter($this->_boxes, static fn (TBMFFBox $box): bool => $box->getUserType() === self::XmpUuid) !== []];
		foreach ($this->getItems() as $item) {
			$kind = $item->getType() === TBMFFItem::ExifType ? 'Exif' : ($item->getIsXmp() ? 'XMP' : null);
			if ($kind === null) {
				continue;
			}
			if ($seen[$kind] ?? false) {
				$copies[] = [$kind, function () use ($item, $kind, &$composed): string {
					$data = (string) $this->readItemData($item, $composed);
					// An Exif item opens with the four-byte offset of its TIFF header.
					$skip = $kind === 'Exif' ? 4 + (int) (unpack('N', str_pad(substr($data, 0, 4), 4, "\0"))[1]) : 0;
					return substr($data, $skip);
				}, function (string $bytes) use ($item, $kind, &$composed): void {
					$composed = null;
					$this->setItemData($item, ($kind === 'Exif' ? pack('N', 0) : '') . $bytes);
				}, $item];
			}
			$seen[$kind] = true;
		}
		// The packet QuickTime keeps in an atom of the user data, a movie's or a track's.
		foreach ($this->findPacketAtoms() as $atom) {
			$copies[] = ['XMP', $atom->getPayload(), function (string $bytes) use ($atom): void {
				$room = strlen($atom->getPayload()) - strlen($bytes);
				if ($room >= 0) {
					// Padded to the length it had, as a packet may be, so nothing in the movie moves.
					$atom->setPayload($bytes . str_repeat(' ', $room));
					return;
				}
				$this->rewriteMovie(static fn () => $atom->setPayload($bytes));
			}, null];
		}
		return $copies;
	}

	/**
	 * Finds the boxes of a movie that hold metadata this class does not read.  It reads
	 * the movie's own user data; a track's user data and metadata, the metadata box
	 * beside the user data (where Apple keeps keyed values, the place a phone records
	 * where a video was taken) and a QuickTime XMP atom are not read.
	 * @return TBMFFBox[] The boxes.
	 */
	protected function findUnreadMovieBoxes(): array
	{
		$boxes = array_values(array_filter($this->findMovieMetaBoxes(), fn (TBMFFBox $meta): bool => $this->readKeyedMetadata($meta) === null));
		foreach ($this->findPacketAtoms() as $atom) {
			if ($this->readFurtherCarrier('XMP', $atom->getPayload()) === null) {
				$boxes[] = $atom;
			}
		}
		return $boxes;
	}

	/**
	 * Lists the QuickTime XMP atoms: in the movie's user data and in each track's.
	 * @return TBMFFBox[] The atoms.
	 */
	protected function findPacketAtoms(): array
	{
		$atoms = array_merge($this->getUserDataBox()?->getChildren() ?? [], $this->findTrackAtoms());
		return array_values(array_filter($atoms, static fn (TBMFFBox $atom): bool => $atom->getType() === self::QuickTimeXmpAtom));
	}

	/**
	 * Lists the atoms of the movie's user data and of each track's that are of no type
	 * this class knows: not one a category removes, and not a list, a packet or padding.
	 * @return TBMFFBox[] The atoms.
	 */
	protected function findUnknownUserData(): array
	{
		$known = array_merge(self::KnownUserData, ...array_values(self::PrivacyKeys));
		// The tags of the iTunes list are user data by another convention.
		$atoms = array_merge($this->getUserDataBox()?->getChildren() ?? [], $this->findTrackAtoms(), $this->getItemListBox()?->getChildren() ?? []);
		return array_values(array_filter($atoms, static fn (TBMFFBox $atom): bool => !in_array($atom->getType(), $known, true)));
	}

	/**
	 * Turns a box into free space of the same length, so that what it held is gone from
	 * the file and nothing after it has moved.
	 * @param TBMFFBox $box The box.
	 */
	protected function blankBox(TBMFFBox $box): void
	{
		$length = strlen($box->toBinary()) - ($box->getUsesLargeSize() ? 16 : 8);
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
	 * rather than shifting `mdat` out from under `stco`.
	 * @param callable $edit The edit to apply to the movie box.
	 * @throws TIOException When the size change cannot be absorbed.
	 */
	protected function rewriteMovie(callable $edit): void
	{
		$before = $this->compose();
		$moov = $this->getBox(self::MovieBox);
		$was = $moov === null ? 0 : strlen($moov->toBinary());
		$edit();
		$moov = $this->getBox(self::MovieBox);
		$delta = ($moov === null ? 0 : strlen($moov->toBinary())) - $was;
		if ($delta === 0) {
			$this->_items = null;
			return;
		}
		$held = $this->holdMediaInPlace($delta);
		if (!$held && $moov !== null && $delta <= -self::MinimumBox) {
			// Nothing outside the movie box can take up what it lost, so it keeps its
			// length: the bytes given up become free space inside it, and the media after
			// it stays where every offset says it is.
			$moov->addChild($this->freeBox(-$delta - self::MinimumBox));
			$this->_items = null;
			return;
		}
		if (!$held) {
			$this->setBoxes(static::BoxClass::parseBoxes($before));   // undo rather than corrupt
			throw new TIOException('bmff_movie_resize_unabsorbable', $delta);
		}
		$this->_items = null;
	}

	/**
	 * Keeps the media where it is after the movie box changed size.  Walking forward from the
	 * movie box there are three outcomes: a free-space box comes first and the change is taken
	 * out of it, so every later byte stays put; media or item data comes first and there is
	 * nothing to take it out of; or neither is found, which means no absolute offset addresses
	 * anything after the movie and the change is harmless.
	 * @param int $delta The number of bytes the movie box grew by (negative when it shrank).
	 * @return bool Whether the media can stay where it is.
	 */
	protected function holdMediaInPlace(int $delta): bool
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
			if (in_array($box->getType(), [self::FreeBox, self::SkipBox], true)) {
				$room = strlen($box->getPayload()) - $delta;
				if ($room < 0) {
					return false;
				}
				$box->setPayload(str_repeat("\0", $room));
				return true;
			}
			if (in_array($box->getType(), [self::MediaDataBox, self::ItemDataBox], true)) {
				return false;   // the data starts before any padding could absorb the change
			}
		}
		return true;   // nothing an offset addresses follows the movie, so it may grow freely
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
	 * Returns the `colr` property holding an ICC profile, ignoring one that only describes a
	 * colour space by coefficients.
	 * @return ?TBMFFBox The colour box, or null when there is no profile.
	 */
	protected function findColourBox(): ?TBMFFBox
	{
		foreach ($this->getPropertyContainer()?->getChildren() ?? [] as $property) {
			if ($property->getType() !== self::ColourBox) {
				continue;
			}
			$type = substr($property->getPayload(), 0, 4);
			if ($type === self::ColourTypeProfile || $type === self::ColourTypeRestrictedProfile) {
				return $property;
			}
		}
		return null;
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
		$ipco = $this->getPropertyContainer();
		$children = $ipco?->getChildren() ?? [];
		foreach ($children as $i => $property) {
			if ($property !== $colr) {
				continue;
			}
			$free = $this->freeBox(strlen($colr->toBinary()) - self::MinimumBox);
			$children[$i] = $free;
			$ipco->setChildren($children);

			// Dropping the association shortens `ipma`, which would resize `meta` and move
			// the media; the padding that replaced the profile takes up that slack as well,
			// so the box the media sits after is exactly the length it was.
			$was = $this->associationsLength();
			$this->disassociateProperty($i + 1);   // properties are numbered from one
			$freed = $was - $this->associationsLength();
			$free->setPayload(str_repeat("\0", strlen($free->getPayload()) + $freed));
			return;
		}
	}

	/**
	 * Returns the whole length of the association box, or zero when the file has none.
	 * @return int The length in bytes.
	 */
	protected function associationsLength(): int
	{
		$ipma = $this->getMetaBox()?->getChild(self::ItemPropertiesBox)?->getChild(self::ItemPropertyAssociationBox);
		return $ipma === null ? 0 : strlen($ipma->toBinary());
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
		$meta = $this->getMetaBox();
		if ($ipco === null || $meta === null) {
			return false;
		}
		$before = $this->compose();
		$was = strlen($meta->toBinary());
		if ($this->tradeColourIntoPadding($ipco, $colr, $profile, $was) && strlen($meta->toBinary()) === $was) {
			return true;
		}
		$this->setBoxes(static::BoxClass::parseBoxes($before));
		return false;
	}

	/**
	 * Writes the colour property and then takes the whole cost of having done so out of the
	 * container's trailing padding.
	 * @param TBMFFBox $ipco The property container.
	 * @param ?TBMFFBox $colr The colour property already there, or null when there is none.
	 * @param string $profile The profile bytes.
	 * @param int $was The length the `meta` box must end up back at.
	 * @return bool Whether the cost was absorbed.
	 */
	protected function tradeColourIntoPadding(TBMFFBox $ipco, ?TBMFFBox $colr, string $profile, int $was): bool
	{
		if ($colr !== null) {
			$colr->setPayload(self::ColourTypeProfile . $profile);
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
		$delta = strlen((string) $this->getMetaBox()?->toBinary()) - $was;
		return $delta === 0 || $this->tradeWithPadding($ipco, $this->trailingFreeProperty($ipco), $delta);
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
	 * anywhere else it would be holding an index that the associations still count past.
	 * @param TBMFFBox $ipco The property container.
	 * @return ?TBMFFBox The trailing padding, or null when the last property is not padding.
	 */
	protected function trailingFreeProperty(TBMFFBox $ipco): ?TBMFFBox
	{
		$children = $ipco->getChildren();
		$last = $children === [] ? null : $children[count($children) - 1];
		return $last !== null && in_array($last->getType(), [self::FreeBox, self::SkipBox], true) ? $last : null;
	}

	/**
	 * Removes the association naming a property index, leaving every index as it was.
	 * @param int $index The one-based property index.
	 */
	protected function disassociateProperty(int $index): void
	{
		$ipma = $this->getMetaBox()?->getChild(self::ItemPropertiesBox)?->getChild(self::ItemPropertyAssociationBox);
		if ($ipma === null) {
			return;
		}
		[$version, $flags, $entries] = $this->readAssociations($ipma->getPayload());
		foreach ($entries as $i => [$id, $associations]) {
			$entries[$i] = [$id, array_values(array_filter($associations, fn ($a) => $a[1] !== $index))];
		}
		$ipma->setPayload($this->writeAssociations($version, $flags, $entries));
	}

	/**
	 * Adds one property association to an item's entry, creating the `ipma` box when the file
	 * has none.
	 * @param TBMFFBox $iprp The item properties box to associate within.
	 * @param int $item The item id.
	 * @param int $index The one-based property index.
	 * @throws TIOException When the index is too wide for the association form in use.
	 */
	protected function associateProperty(TBMFFBox $iprp, int $item, int $index): void
	{
		$ipma = $iprp->getChild(self::ItemPropertyAssociationBox);
		if ($ipma === null) {
			$ipma = new (static::BoxClass)(self::ItemPropertyAssociationBox, pack('N', 0) . pack('N', 0));
			$iprp->addChild($ipma);
		}
		[$version, $flags, $entries] = $this->readAssociations($ipma->getPayload());
		if (!($flags & 1) && $index > self::MaxShortPropertyIndex) {
			throw new TIOException('bmff_icc_index_too_wide', $index);
		}
		$found = false;
		foreach ($entries as $i => [$id, $associations]) {
			if ($id !== $item) {
				continue;
			}
			$associations[] = [false, $index];
			$entries[$i] = [$id, $associations];
			$found = true;
			break;
		}
		if (!$found) {
			$entries[] = [$item, [[false, $index]]];
		}
		$ipma->setPayload($this->writeAssociations($version, $flags, $entries));
	}


	/**
	 * Reads an `ipma` payload: a version and flags, then per item an id and a list of
	 * associations.  The flags decide whether an index is seven bits or fifteen, and the
	 * version whether an item id is sixteen bits or thirty-two.
	 * @param string $payload The `ipma` payload.
	 * @return array{0: int, 1: int, 2: array<int, array{0: int, 1: array<int, array{0: bool, 1: int}>}>}
	 *   The version, the flags, and the entries.
	 */
	protected function readAssociations(string $payload): array
	{
		if (strlen($payload) < 8) {
			return [0, 0, []];
		}
		$version = ord($payload[0]);
		$flags = (int) unpack('N', "\0" . substr($payload, 1, 3))[1];
		$wide = ($flags & 1) === 1;
		$pos = 4;
		$count = $this->readField($payload, $pos, 4);
		$entries = [];
		for ($i = 0; $i < $count && $pos < strlen($payload); $i++) {
			$id = $this->readField($payload, $pos, $version < 1 ? 2 : 4);
			$associations = [];
			$total = $this->readField($payload, $pos, 1);
			for ($j = 0; $j < $total; $j++) {
				$value = $this->readField($payload, $pos, $wide ? 2 : 1);
				$top = $wide ? 0x8000 : 0x80;
				$associations[] = [($value & $top) !== 0, $value & ($top - 1)];
			}
			$entries[] = [$id, $associations];
		}
		return [$version, $flags, $entries];
	}

	/**
	 * Writes an `ipma` payload back in the same version and flags it was read with.
	 * @param int $version The box version.
	 * @param int $flags The box flags.
	 * @param array<int, array{0: int, 1: array<int, array{0: bool, 1: int}>}> $entries The entries.
	 * @return string The payload.
	 */
	protected function writeAssociations(int $version, int $flags, array $entries): string
	{
		$wide = ($flags & 1) === 1;
		$payload = chr($version) . substr(pack('N', $flags), 1) . pack('N', count($entries));
		foreach ($entries as [$id, $associations]) {
			$payload .= $version < 1 ? pack('n', $id) : pack('N', $id);
			$payload .= chr(count($associations));
			foreach ($associations as [$essential, $index]) {
				$value = $index | ($essential ? ($wide ? 0x8000 : 0x80) : 0);
				$payload .= $wide ? pack('n', $value) : chr($value);
			}
		}
		return $payload;
	}

	/**
	 * Runs an edit of the `meta` box and then corrects for it having changed size.  Every
	 * byte after `meta` shifts, so each item located by an absolute file offset is moved by
	 * the same amount.  That is only sound for a **still**: a movie box means `stco`, `saio`
	 * and the fragment offsets address the file too, and this class does not rewrite those,
	 * so such a file is refused with the edit undone.
	 * @param callable $edit The edit to apply.
	 * @throws TIOException When the file is not a still, or a corrected location would not fit.
	 */
	protected function resizeMeta(callable $edit): void
	{
		$before = $this->compose();
		$meta = $this->getMetaBox();
		$was = $meta === null ? 0 : strlen($meta->toBinary());
		try {
			$edit();
			$meta = $this->getMetaBox();
			$delta = ($meta === null ? 0 : strlen($meta->toBinary())) - $was;
			if ($delta !== 0) {
				$this->shiftItemLocations($delta);
			}
		} catch (TIOException $e) {
			$this->setBoxes(static::BoxClass::parseBoxes($before));   // undo rather than half-edit
			throw $e;
		}
		$this->_items = null;
	}

	/**
	 * Moves every file-located item extent by a delta, rewriting the `iloc` table in place.
	 * All of them move, because an item's data always follows the `meta` box that describes
	 * it.  An item located within `idat` is left alone: its offset is relative to that box,
	 * so it stays correct wherever the box lands.
	 * @param int $delta The number of bytes the data moved by.
	 * @throws TIOException When the file is not a still, or a location would not fit its field.
	 */
	protected function shiftItemLocations(int $delta): void
	{
		if ($this->getBox(self::MovieBox) !== null || $this->getBox('moof') !== null) {
			throw new TIOException('bmff_resize_needs_still');
		}
		$iloc = $this->getMetaBox()?->getChild(self::ItemLocationBox);
		if ($iloc === null) {
			return;   // nothing addresses the file, so nothing needs correcting
		}
		$payload = $iloc->getPayload();
		foreach ($this->getItems() as $item) {
			if ($item->getConstructionMethod() !== TBMFFItem::FileConstruction) {
				continue;
			}
			if (!$item->canShift($delta)) {
				throw new TIOException('bmff_item_location_overflow', $item->getType());
			}
			$payload = $item->shift($payload, $delta);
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
			$used[$item->getId()] = true;
		}
		$id = 1;
		while (isset($used[$id])) {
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
		$payload = $iloc->getPayload();
		$version = ord($payload[0]);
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
