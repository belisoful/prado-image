<?php

/**
 * TPrivacyCategory class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/pradosoft/prado
 * @license https://github.com/pradosoft/prado/blob/master/LICENSE
 */

namespace Prado\IO\Image;

use Prado\TEnumerable;

/**
 * TPrivacyCategory class.
 *
 * The categories of identifying information an image's metadata can carry, as bit flags
 * for {@see IPrivacyScrubbable::clearPrivateData()}.  Each category is one bit, so they
 * combine with `|`; {@see All} (`-1`, every bit set) is the default and the right choice
 * for a photo leaving a user's control.
 *
 * The categories are **format-neutral**: the same flag names the same kind of fact in
 * every carrier, so `Location` clears the EXIF GPS directory, the XMP `exif:GPS*` and
 * IPTC `Iptc4xmpCore:Location` properties, and the IPTC IIM City/Province/Country
 * datasets alike, and a container's {@see TImageFile::clearPrivateData()} fans one flag
 * set out to every carrier it holds.
 *
 * ```php
 * $jpeg->clearPrivateData();                                       // every carrier, every category
 * $jpeg->clearPrivateData(TPrivacyCategory::Location);              // just where it was taken
 * $exif->clearPrivateData(TPrivacyCategory::All & ~TPrivacyCategory::CameraModel);
 * $xmp->clearPrivateData(TPrivacyCategory::Identity | TPrivacyCategory::Location);
 * ```
 *
 * | Flag | Identifies | Removes (by carrier) |
 * |---|---|---|
 * | {@see Location} | where — the most sensitive fact a camera writes | EXIF: the GPS IFD · XMP: `exif:GPS*`, IPTC Core/Ext location structures, `photoshop:City/State/Country`, `Iptc4xmpCore:CountryCode` · IPTC: City, Sub-location, Province/State, Country code/name, Content Location · a movie's tracks of positions (Google's camera motion metadata, GoPro's telemetry, Apple's timed metadata that declares a key of a place), with their samples |
 * | {@see Author} | who took, edited, or owns it | EXIF: Artist, Copyright, Photographer, ImageEditor, CameraOwnerName, XPAuthor · XMP: `dc:creator/rights/publisher`, `xmpRights:*`, `photoshop:Credit/Source/AuthorsPosition/CaptionWriter`, `Iptc4xmpCore:CreatorContactInfo`, `Iptc4xmpExt:PersonInImage`, `plus:*` licensing parties, named face regions (`mwg-rs:Regions`, `MP:RegionInfo`) · IPTC: By-line, By-line Title, Credit, Source, Copyright, Contact, Writer/Editor · IRB: Copyright flag, URL |
 * | {@see Description} | free text that names people and places | EXIF: ImageDescription, UserComment, Title, the XP text fields, DocumentName · XMP: `dc:title/description/subject`, `photoshop:Headline/Instructions/Category/SupplementalCategories`, `Iptc4xmpCore:SubjectCode`, `xmp:Label/Rating` · IPTC: Object Name, Headline, Caption, Keywords, Special Instructions, Subject Reference, Category, Supplemental Categories, Local Caption · IRB: Caption, the names of resources · JPEG/GIF/PNG comments · the names of a PNG's `iCCP`, `sPLT` and `pCAL` chunks, an AVI's streams and a HEIF's items · a movie's tracks of text (subtitles, captions, the titles of chapters), with their samples · ICC: the viewing conditions and the screening in words, the characterization target, Apple's description in other languages, the metadata dictionary (`vued`, `scrd`, `targ`, `dscm`, `meta`) |
 * | {@see CameraModel} | the equipment — narrows a photographer down | EXIF: Make, Model, Lens make/model/spec · XMP: `tiff:Make/Model`, `exif:LensMake/Model`, `aux:Lens*` · IPTC: Exif Camera Info · ICC: the device's maker and model (`dmnd`, `dmdd`, and as each profile of a sequence states them, `pseq`), a printer's PostScript product (`crdi`) |
 * | {@see SerialNumber} | a unique device or document fingerprint | EXIF: Body/Lens serial, ImageUniqueID · XMP: `aux:SerialNumber/LensSerialNumber/ImageNumber`, `xmpMM:DocumentID/InstanceID/OriginalDocumentID/DerivedFrom/History` · IPTC: Job/Master/Short/Unique Document ID, Owner ID, Unique Object Name, Original Transmission Reference · ICC: Apple's make and model of a display, with its serial number (`mmod`) |
 * | {@see Timestamp} | when — with location it places a person | EXIF: every DateTime/OffsetTime/SubSecTime · XMP: `xmp:CreateDate/ModifyDate/MetadataDate`, `exif:DateTime*`, `photoshop:DateCreated` · IPTC: Date/Time Created, Digital Creation, Date/Time Sent, Release, Reference Date · the date and time a GPS position was fixed, in EXIF and in XMP, which go with the position as well · a PNG's `tIME` chunk · the times in a movie's headers and the wall-clock time a fragment's producer reference states · ICC: the date a device was calibrated (`calt`) |
 * | {@see Software} | the toolchain and machine — a device fingerprint | EXIF: Software, CameraFirmware, HostComputer, the editing-software set · XMP: `xmp:CreatorTool`, `xmpMM:History` agents · IPTC: Originating Program, Program Version · IRB: Version Info · a movie's handler and compressor names, and the maker QuickTime records in a handler |
 * | {@see MakerNote} | a proprietary blob that embeds serials and owner names | EXIF: the maker note · IPTC: none · IRB: none · AVI: what a camera keeps for itself in a stream (`strd`) |
 * | {@see Thumbnail} | a copy of the image that survives cropping — a redaction leak | EXIF: IFD1, and Photoshop's layers in a TIFF (ImageSourceData) · XMP: `xmp:Thumbnails` · IPTC: Object Preview data, Rasterized Caption · IRB: both Thumbnail resources · JFIF/JFXX thumbnails · HEIF, AVIF: the thumbnail items, with what refers to them alone |
 * | {@see Interoperability} | little alone; part of a complete scrub | EXIF: the Interoperability IFD |
 * | {@see ContentCredentials} | who made the file, with what, and from which others | the JUMBF boxes of a JPEG or JPEG XL file · the `jumb` and `c2pa` items of a HEIF |
 *
 * Whatever a carrier holds is one of three things: kept, because it describes the
 * picture; removed by one of the categories above; or of no purpose the library knows,
 * which is {@see UnknownBlock} below.  The lists that say which are beside each carrier.
 *
 * The last three flags are of another kind.  A category above names a kind of fact, and
 * is removed from everything the library reads.  {@see TrailingData},
 * {@see UnreadCarrier} and {@see UnknownBlock} — together {@see Unread} — name what it
 * does **not** read, where it cannot tell one fact from another and can only remove the
 * whole: a second image appended to the file, a carrier that would not parse, a vendor's
 * block.  A scrub removes those only when asked, so that asking for `Location` does not
 * cost a motion photo its video; `All` asks.  A scrub of fewer categories therefore
 * promises less than it seems to: it removes the location from what the library reads,
 * and {@see IPrivacyScrubbable::getUnreadData()} lists what it did not look
 * inside.
 *
 * ```php
 * $jpeg->clearPrivateData(TPrivacyCategory::Location);                                 // leaves what it cannot read
 * $jpeg->getUnreadData();                                                             // and this says what that is
 * $jpeg->clearPrivateData(TPrivacyCategory::Location | TPrivacyCategory::UnreadCarrier);   // a carrier that did not parse goes too
 * ```
 *
 * {@see Identity} groups the person-linked flags (Author, SerialNumber, MakerNote) and
 * {@see Provenance} the where/when/how (Location, Timestamp, Software).  What is
 * deliberately **not** covered anywhere: exposure, colour, dimensions, and rendering
 * settings — the fields that describe the picture rather than a person — so a scrubbed
 * file stays a well-formed, useful image.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 */
class TPrivacyCategory extends TEnumerable
{
	/** Where the image was captured. */
	public const Location = 1 << 0;

	/** Who took, edited, credited, or owns it. */
	public const Author = 1 << 1;

	/** Free-text fields — descriptions, comments, titles, keywords, captions — that often name people and places. */
	public const Description = 1 << 2;

	/** The equipment: camera and lens make, model, and specification. */
	public const CameraModel = 1 << 3;

	/** Unique fingerprints: device serial numbers and document/instance identifiers. */
	public const SerialNumber = 1 << 4;

	/** When it was captured, digitized, edited, or sent. */
	public const Timestamp = 1 << 5;

	/** The toolchain and machine: software names, versions, firmware, host computer. */
	public const Software = 1 << 6;

	/** The proprietary maker note. */
	public const MakerNote = 1 << 7;

	/** Embedded previews: thumbnails and rasterized captions, copies of the image that survive cropping. */
	public const Thumbnail = 1 << 8;

	/** The EXIF Interoperability IFD. */
	public const Interoperability = 1 << 9;

	/** The person-linked flags: {@see Author} | {@see SerialNumber} | {@see MakerNote}. */
	public const Identity = self::Author | self::SerialNumber | self::MakerNote;

	/** The where/when/how flags: {@see Location} | {@see Timestamp} | {@see Software}. */
	public const Provenance = self::Location | self::Timestamp | self::Software;

	/**
	 * What follows the end of the picture, where a decoder of it does not look: the
	 * secondary images of a Multi-Picture file, a motion photo's video, anything appended.
	 * Each may be a whole second file with metadata of its own.
	 */
	public const TrailingData = 1 << 10;

	/**
	 * A metadata carrier this library recognizes and did not read: one that did not
	 * parse, one stored compressed or in another tool's form, a second copy of a kind
	 * it reads only once.  It may hold anything its kind of carrier holds.
	 */
	public const UnreadCarrier = 1 << 11;

	/**
	 * A block whose purpose this library does not know: a vendor's application segment, a
	 * private chunk, an extension or dataset with no definition here.
	 */
	public const UnknownBlock = 1 << 12;

	/**
	 * Everything in a file this library does not read: {@see TrailingData} |
	 * {@see UnreadCarrier} | {@see UnknownBlock}.  It cannot be cleaned by category, only
	 * removed whole, so a scrub removes it only when one of these is asked for.
	 */
	public const Unread = self::TrailingData | self::UnreadCarrier | self::UnknownBlock;

	/**
	 * The record a file carries of its own making (JUMBF boxes; the manifests of C2PA
	 * content credentials): who made it and with what, what it was made from, each
	 * statement signed with a certificate that names its signer.  It is removed whole,
	 * since a statement that was changed is one its signature no longer covers; a caller
	 * that publishes pictures with their credentials leaves this flag out.
	 */
	public const ContentCredentials = 1 << 13;

	/** Every category (all bits set): the default, and the right choice for an image leaving a user's control. */
	public const All = -1;
}
