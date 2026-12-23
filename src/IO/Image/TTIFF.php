<?php

/**
 * TTIFF class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/pradosoft/prado
 * @license https://github.com/pradosoft/prado/blob/master/LICENSE
 */

namespace Prado\IO\Image;

use Prado\Exceptions\TInvalidDataValueException;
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
	 * @var int[] The compressions {@see fromImage()} and {@see setImage()} encode a picture
	 *   in.  Any other is refused: written as the rows unencoded under its number, the
	 *   picture was one no reader could decode.
	 */
	public const EncodedCompressions = [
		self::CompressionNone, self::CompressionCcittRle, self::CompressionGroup3, self::CompressionGroup4,
		self::CompressionLzw, self::CompressionPackBits,
	];

	/**
	 * The IFD0 tags a TIFF keeps when its EXIF is replaced: the raster and whatever it is
	 * read with (dimensions, sampling, compression and its options, photometrics, strips,
	 * tiles, colour tables, inks, YCbCr and JPEG fields, sub-images; the fields TIFF/EP
	 * and DNG add for a raw picture) and the carriers written through their own setters
	 * — XMP (700), IPTC (33723), the Photoshop IRB (34377), and the ICC profile (34675).
	 * Every other IFD0 tag is the TIFF's EXIF metadata.  Each field a scrub keeps as the
	 * picture's ({@see TEXIF::PictureTags}) is one of these: removed with the metadata, a
	 * fax-coded raster lost the options it is decoded by and a raw one all a converter
	 * develops it from.
	 */
	public const ImageTags = [
		// TIFF 6.0 and its supplements: the raster, its layout and its color
		254, 255, 256, 257, 258, 259, 262, 263, 264, 265, 266, 273, 277, 278, 279, 280,
		281, 284, 286, 287, 288, 289, 290, 291, 292, 293, 297, 301, 317, 318, 319, 320,
		321, 322, 323, 324, 325, 330, 332, 333, 334, 336, 338, 339, 340, 341, 342, 346,
		347, 512, 513, 514, 515, 517, 518, 519, 520, 521, 529, 530, 531, 532, 559,
		32995, 32996, 32997, 32998,   // Matteing, DataType, ImageDepth, TileDepth
		33421, 33422, 37398, 37399,   // TIFF/EP: CFARepeatPatternDim, CFAPattern, TIFF/EPStandardID, SensingMethod
		// DNG: the version, the mosaic, the levels, the crop, the color and the profiles
		50706, 50707, 50710, 50711, 50712, 50713, 50714, 50715, 50716, 50717, 50718, 50719,
		50720, 50721, 50722, 50723, 50724, 50725, 50726, 50727, 50728, 50729, 50730, 50731,
		50732, 50733, 50734, 50737, 50738, 50739, 50741, 50778, 50779, 50780, 50829, 50830,
		50831, 50832, 50833, 50834, 50879, 50935, 50937, 50938,
		50939, 50940, 50941, 50964, 50965, 50969, 50970, 50972, 50973, 50974, 50975, 50981,
		50982, 51008, 51009, 51022, 51041, 51044, 51058, 51089, 51090, 51091, 51107, 51108,
		51109, 51110, 51111, 51112, 51125,
		700, 33723, 34377, 34675,   // the carriers
	];

	/**
	 * The IFD0 tags that state the raster's resolution: XResolution (282), YResolution
	 * (283) and ResolutionUnit (296).  Baseline TIFF requires the first two, so they stay
	 * with the image when its EXIF is replaced; unlike the {@see ImageTags}, an EXIF that
	 * states them itself replaces them.
	 */
	public const ResolutionTags = [282, 283, 296];

	/**
	 * The IFD0 tags that say what form a raster is stored in, beside the ones
	 * {@see encodeImage()} writes.  It writes strips of 8-bit RGB, or of one bit a pixel,
	 * in one plane, in the fill order and the sample format that are the defaults; any of
	 * these that the file held describes the raster that was replaced, and left in place
	 * is read as describing the new one: its tiles (322 to 325) in place of the strips,
	 * the picture they held still in the file; its planes (284), fill order (266), sample
	 * format and range (339 to 341), palette (320), extra samples (338), inks (332 to
	 * 337), fax options and counts (292, 293, 326 to 328), YCbCr fields (529 to 532),
	 * JPEG fields (347, 512 to 521), mosaic (33421, 33422) and what was measured of its
	 * samples.  {@see setImage()} removes each.
	 */
	public const RasterFormTags = [
		263, 264, 265, 266, 280, 281, 284, 290, 291, 292, 293, 301, 320, 321, 322, 323,
		324, 325, 326, 327, 328, 332, 333, 334, 336, 337, 338, 339, 340, 341, 342, 346,
		347, 512, 513, 514, 515, 517, 518, 519, 520, 521, 529, 530, 531, 532, 559, 32995,
		32996, 32997, 32998, 33421, 33422,
	];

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

	/** @var bool Whether floating-point samples are shown from the range the file states. */
	private bool $_statedFloatRange = false;

	/** @var ?int The {@see TPrivacyCategory} flags of the scrub or the report in hand; null outside one. */
	private ?int $_asked = null;

	/** @var int How many strips and tiles the report in hand found it could not measure. */
	private int $_unmeasured = 0;

	/** @var int How many of those were fax-coded ones past the work the file is given. */
	private int $_overFaxWork = 0;

	/** @var int How many images the last measuring found to share JPEG tables that end inside a table. */
	private int $_shortTables = 0;

	/** @var ?int The fax-coded bytes and rows one report or scrub measures; null for {@see MaxFaxWork}. */
	private ?int $_maxFaxWork = null;

	/**
	 * @var int The fax-coded bytes and rows that are measured in one report or scrub of a
	 *   file, unless {@see setMaxFaxWork()} says another number.  Fax-coded image data is
	 *   measured by passing over its rows ({@see TTIFFRaster::measureBlocks()}), at the
	 *   most 0.7 microseconds for a byte and 0.3 for a row where that was measured: this
	 *   many is three seconds at the worst there, and some seventy pages of text at 300
	 *   pixels an inch in under two.
	 */
	public const MaxFaxWork = 1 << 22;

	/** The longest run of bytes after the picture data of a block left in its source that is read to see whether it holds anything. */
	protected const MaxSlackRead = 65536;

	/**
	 * Copies the metadata, which holds every directory and field of the file, with the
	 * file ({@see TEXIF::__clone()}).
	 */
	public function __clone()
	{
		parent::__clone();
		$this->_exif = $this->_exif === null ? null : clone $this->_exif;
	}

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
	 * A TIFF made from a picture ({@see fromImage()}) and given no metadata yet takes the
	 * byte order of the first EXIF it is given, since what it holds then is the given
	 * fields and they are in that order -- text in UTF-16 and a maker note among them,
	 * which written in the other read as other characters and as a note of nothing.  A
	 * file that was read keeps its own order.
	 *
	 * Passing the live document ({@see getEXIF()}) changes nothing, since it was edited in
	 * place; passing null leaves only the image tags and the resolution.
	 *
	 * A directory the given fields name more than once -- an Exif directory that is a GPS
	 * directory as well -- is copied once, and the copies name the one copy.  The fields a
	 * lazy read left in its source are held once they are copied, all of them: where they
	 * are together longer than may be read whole ({@see TTIFFTag::fitsReadWhole()}), the
	 * merge is refused before anything is changed.  Begun, it had removed the image's
	 * fields when it came to one it could not read, and copies of values each within the
	 * ceiling were held past the memory limit.  A TIFF opened lazily counts what its fields
	 * hold ({@see TTIFFDocument::holdValue()}), and the copies are counted with what it
	 * keeps: checked alone, they were held beside it whatever it held.  A directory the
	 * given fields name may have strips, tiles or tables of its own: they are copied with
	 * the field that names them, and counted with the values.
	 * @param ?TEXIF $exif The EXIF metadata, or null to remove it.
	 * @throws TIOException When the merged directory would hold more fields than a
	 *   directory can ({@see TTIFFIfd::MaxEntries}), the values the copy would hold are
	 *   with what the TIFF holds beside them more than may be read whole, or a directory
	 *   the given fields name has strips, tiles or tables whose bytes are not held --
	 *   ones that could not be told apart, or of a file that was only scanned -- before
	 *   anything is changed.
	 */
	public function setEXIF(?TEXIF $exif): void
	{
		if ($exif === $this->_exif) {
			return;
		}
		$target = $this->_exif;
		if ($target === null) {
			$target = new (static::ExifClass)();
			$target->setSignature('');
		}
		$ifd0 = $target->getIfd0();
		$kept = [...self::ImageTags, ...self::ResolutionTags];
		if ($exif !== null) {
			// The image's fields and the given ones together are what the directory will
			// hold, and one past what it can is refused before any is taken out.
			$merged = array_intersect(array_keys($ifd0->getTags()), $kept);
			$given = array_diff(array_keys($exif->getIfd0()->getTags()), self::ImageTags);
			if (count(array_unique([...$merged, ...$given])) > $ifd0::MaxEntries) {
				throw new TIOException('tiff_exif_too_many_fields', $ifd0::MaxEntries);
			}
			// A scanned file holds the copies beside what it keeps; another holds what the
			// copies read out of a source.
			$scanned = $target->getTiff()->getIsScanned();
			$held = $scanned ? $target->getTiff()->getHeldWithout(array_diff_key($ifd0->getTags(), array_flip($kept))) : 0;
			$unread = static::findUnreadField(array_diff_key($exif->getIfd0()->getTags(), array_flip(self::ImageTags)), $held, $scanned);
			if ($unread !== null) {
				[$tag, $before, $length] = $unread;
				if ($length === null) {
					throw new TIOException('tiff_exif_blocks_unheld', $tag->getId());
				}
				throw new TIOException('tiff_exif_field_unread', $tag->getId(), $length, $before);
			}
		}
		$this->_exif = $target;
		foreach (array_keys($ifd0->getTags()) as $id) {
			if (!in_array($id, $kept, true)) {
				$ifd0->removeTag($id);
			}
		}
		if ($exif === null) {
			return;
		}
		$document = $target->getTiff();
		if (!$document->getIsByteOrderFixed()) {
			$document->setIsBigEndian($exif->getTiff()->getIsBigEndian());
			$document->setIsByteOrderFixed(true);
		}
		$copies = [];
		foreach ($exif->getIfd0()->getTags() as $id => $tag) {
			if (!in_array($id, self::ImageTags, true)) {
				$ifd0->setTag(self::copyTag($tag, $copies));
			}
		}
		$document->settleHeld();   // the directories of the fields that went, let go
	}

	/**
	 * Finds the field among those given, and those of the directories they name, at which
	 * what a copy would hold comes, beside what the TIFF holds, to more than may be read
	 * whole ({@see TTIFFTag::fitsReadWhole()}): the values a lazy read left in the source,
	 * which a copy reads, and for a scanned TIFF, which counts what its fields hold, every
	 * value the copies hold; and the strips, tiles and tables of the directories, by the
	 * same rule.  Each directory is gone through once, however many fields name it, as it
	 * is copied once.  A field that names such data and does not hold it is found as well:
	 * nothing could be copied of it but places in another file.
	 * @param TTIFFTag[] $tags The fields.
	 * @param int $held What the TIFF holds beside the copies.
	 * @param bool $all Whether the values held are counted as well as those left in the source.
	 * @return ?array{0: TTIFFTag, 1: int, 2: ?int} The field, the bytes held beside it and
	 *   its own, null for a field whose data is not held; or null where the copy may hold
	 *   every one.
	 */
	protected static function findUnreadField(array $tags, int $held, bool $all): ?array
	{
		$seen = [];
		$pending = [$tags];
		while (($fields = array_pop($pending)) !== null) {
			foreach ($fields as $tag) {
				$length = $tag->getDeferredValue()?->getLength() ?? ($all ? $tag->getHeldBytes() : 0);
				$blocks = $tag->getExternalData();
				if ($blocks === null && (isset(TTIFFDocument::OffsetPairs[$tag->getId()]) || isset(TTIFFDocument::TableOffsets[$tag->getId()])) && $tag->getIntegers() !== []) {
					return [$tag, $held, null];
				}
				foreach ($blocks ?? [] as $block) {
					$length += is_string($block) ? ($all ? strlen($block) : 0) : $block->getLength();
				}
				if (!static::TagClass::fitsReadWhole($held + $length)) {
					return [$tag, $held, max($length, $tag->getCount() * TTIFFDataType::getSize($tag->getType()))];
				}
				$held += $length;
				foreach ($tag->getNamedIfds() as $ifd) {
					if (!isset($seen[spl_object_id($ifd)])) {
						$seen[spl_object_id($ifd)] = true;
						$pending[] = $ifd->getTags();
					}
				}
			}
		}
		return null;
	}

	/**
	 * Copies a tag and the directories it names, and theirs, so the copy is laid out on
	 * its own and an edit to it leaves the original unchanged.  The strips, tiles or tables
	 * a field names are copied with it: without them the copy named places in the file it
	 * came from, which hold something else in this one.  A directory is copied
	 * once in a merge ({@see setEXIF()}): a field that names one already copied names the
	 * copy, so a directory two fields share is shared by their copies, and none is lost
	 * when the field that held it is not among them.
	 * @param TTIFFTag $tag The tag.
	 * @param array<int, TTIFFIfd> &$copies The directories copied so far in the merge, by
	 *   the object id of the directory each was copied from.
	 * @return TTIFFTag The copy.
	 */
	protected static function copyTag(TTIFFTag $tag, array &$copies): TTIFFTag
	{
		$copy = new (static::TagClass)($tag->getId(), $tag->getType(), $tag->getValues());
		$copy->setOffset($tag->getOffset());
		$copy->setPreserveOffset($tag->getPreserveOffset());
		$blocks = $tag->getExternalData();
		$copy->setExternalData($blocks === null ? null : array_map(static fn (TSourceRange|string $block): string => is_string($block) ? $block : $block->read(), $blocks));
		$named = [];
		foreach ($tag->getNamedIfds() as $sub) {
			$id = spl_object_id($sub);
			if (!isset($copies[$id])) {
				$copies[$id] = new (static::IfdClass)();
				foreach ($sub->getTags() as $subTag) {
					$copies[$id]->setTag(self::copyTag($subTag, $copies));
				}
			}
			$named[] = $copies[$id];
		}
		$copy->setSubIfds($named);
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
	 * Tells whether {@see getImage()} shows floating-point samples from the range the file
	 * states in `SMinSampleValue` and `SMaxSampleValue`.
	 * @return bool Whether it does; false unless {@see setStatedFloatRange()} asked for it.
	 */
	public function getStatedFloatRange(): bool
	{
		return $this->_statedFloatRange;
	}

	/**
	 * Says whether {@see getImage()} shows floating-point samples from the range the file
	 * states in `SMinSampleValue` and `SMaxSampleValue`, where it otherwise shows 0.0 as
	 * black and 1.0 as white, as ImageMagick, libtiff's tools and GDAL do.  None of them
	 * scales by the two fields, and ImageMagick writes in them the least and the greatest
	 * sample in units of its own, which, read as the range, showed its pictures nearly
	 * black.  The fields are kept in the file either way.
	 * @param bool $value Whether to scale from the stated range.
	 */
	public function setStatedFloatRange(bool $value): void
	{
		$this->_statedFloatRange = $value;
	}

	/**
	 * Returns how much fax-coded image data one report or scrub of the file measures: the
	 * bytes and the rows of its blocks, counted together.
	 * @return int The bytes and rows.
	 */
	public function getMaxFaxWork(): int
	{
		return $this->_maxFaxWork ?? static::MaxFaxWork;
	}

	/**
	 * Sets how much fax-coded image data one report or scrub of the file measures.  Where
	 * the picture data of a fax-coded strip or tile ends is told only by passing over its
	 * rows, which takes longer than any other coding does: a block is counted as its bytes
	 * and its rows together, and one that would pass this number is not measured.  It is
	 * reported as `image data not measured` and kept, with whatever follows its picture
	 * data.  A caller with long documents and the time for them gives more, PHP_INT_MAX
	 * for any amount; zero measures no fax-coded data.
	 * @param ?int $value The bytes and rows, or null for {@see MaxFaxWork}.
	 * @throws TInvalidDataValueException When the number is under zero.
	 */
	public function setMaxFaxWork(?int $value): void
	{
		if ($value !== null && $value < 0) {
			throw new TInvalidDataValueException('tiff_fax_work_invalid', $value);
		}
		$this->_maxFaxWork = $value;
	}

	/**
	 * Tells whether the file is still what it was read as: whether it lays out to the same
	 * bytes the file it was read from does, read again.  This is the comparison a write
	 * makes when {@see setWriteAsRead()} asks for it, at the same cost, and it changes
	 * nothing.
	 * @throws TIOException When the file cannot be laid out at all: it names
	 *   strips or tiles that cannot be told apart
	 *   ({@see TTIFFDocument::getUnplacedBlocks()}).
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
		return static::ExifClass::fromTiffString($bytes, true)->toBinary();
	}

	/**
	 * Parses the TIFF structure, dimensions, IPTC, and ICC profile.
	 */
	protected function parse(): void
	{
		$this->_exif = static::ExifClass::fromTiffString($this->getBytesDirect(), true);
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
			if (static::isStreamResource($stream)) {
				$stream = TStream::fromResource($stream, false);
			}
			if ($stream instanceof StreamInterface && $stream->isSeekable()) {
				$stream->seek(0);
			}
			$image = Prado::createComponent(static::class);
			$image->_exif = static::ExifClass::scanStream($stream, true, true);   // capture strips as deferred ranges
			$image->readMetadataFromExif();
			return $image;
		});
	}

	/**
	 * Reads the dimensions, IPTC, and ICC profile from the parsed EXIF/TIFF structure.
	 */
	protected function readMetadataFromExif(): void
	{
		$this->_exif->setIsTiffFile(true);   // its first directory is the file's, strips in it or not
		$ifd0 = $this->_exif->getIfd0();
		$width = $ifd0->getTagValue(self::WidthTag);
		$height = $ifd0->getTagValue(self::HeightTag);
		$this->setWidthDirect(is_int($width) ? $width : null);
		$this->setHeightDirect(is_int($height) ? $height : null);
		$this->setIptcDirect($this->_exif->getIPTC() ?? $this->_exif->getIRB()?->getIPTC());
		$this->_iptcBytes = $this->getIptcDirect()?->toBinary(null, false);
		$icc = $ifd0->getTag(self::ICCTag);
		if ($icc !== null && $icc->canBeRead() && ($bytes = $icc->getBytes()) !== '') {
			$this->setICCProfileDirect($bytes);   // a tag stored as rationals or floats holds no profile
		}
		$this->_iccBytes = $this->getICCProfileDirect();
	}

	/**
	 * Decodes the raster into a graphics-library image through {@see TTIFFRaster}:
	 * strips or tiles, either planar configuration, either byte order and fill order,
	 * unsigned, signed, and floating-point samples of 1 to 64 bits (the last shown from
	 * 0.0 to 1.0, or from the range the file states: {@see setStatedFloatRange()}), the
	 * uncompressed/PackBits/LZW/CCITT codings with either predictor, and the grayscale,
	 * RGB, palette, CMYK, YCbCr, and L*a*b* photometrics.  A file opened with
	 * {@see fromStreamLazy()} is decoded like any other, each strip or tile read from the
	 * source as its turn comes, so the source must still be open.
	 * @param ?string $mode The {@see TImageGraphicsMode} to build in; null for the default.
	 * @throws TIOException When the raster is over the
	 *   {@see TImageGraphics::getMaxPixels() pixel ceiling}, or a strip or tile left in the
	 *   source is longer than the {@see TImageFile::getMaxFileSize() file ceiling} lets be
	 *   read whole.
	 * @throws TIOException When a strip or tile left in the source can no longer be
	 *   read from it.
	 * @return false|\GdImage|\Imagick The image, or false when the raster form is unsupported.
	 */
	public function getImage(?string $mode = null): false|\GdImage|\Imagick
	{
		$ifd0 = $this->_exif?->getIfd0();
		$rgb = $ifd0 === null ? null : static::RasterClass::toRgb($ifd0, (int) $this->getWidth(), (int) $this->getHeight(), $this->_exif->getTiff()->getIsBigEndian(), $this->_statedFloatRange);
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
	 * @throws TInvalidDataValueException When the compression is not one of
	 *   {@see EncodedCompressions}.
	 * @return static The composed TIFF.
	 */
	public static function fromImage(\GdImage|\Imagick $image, int $compression = self::CompressionLzw): static
	{
		static::assertEncodedCompression($compression);
		$tiff = Prado::createComponent(static::class);
		$exif = new (static::ExifClass)();
		$exif->setSignature('');
		$tiff->_exif = $exif;
		$tiff->encodeImage($image, $compression);
		$tiff->load($tiff->compose());
		// What it holds is the picture, in 8-bit or 1-bit samples, which no byte order
		// changes: the order is the first metadata's it is given ({@see setEXIF()}).
		$tiff->_exif?->getTiff()->setIsByteOrderFixed(false);
		return $tiff;
	}

	/**
	 * Replaces the raster with an image, keeping the other metadata tags.  The fields
	 * that said what form the old raster was stored in ({@see RasterFormTags}) go with it,
	 * and its data with them.  The file's other pages and sub-images are not touched: a
	 * reduced copy of the old picture among them is still the old picture.
	 * @param \GdImage|\Imagick $image The source image.
	 * @param int $compression A Compression* constant. Default {@see CompressionLzw}.
	 * @throws TInvalidDataValueException When the compression is not one of
	 *   {@see EncodedCompressions}; nothing is changed.
	 */
	public function setImage(\GdImage|\Imagick $image, int $compression = self::CompressionLzw): void
	{
		static::assertEncodedCompression($compression);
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
	 * Refuses a compression the writer does not encode a picture in.
	 * @param int $compression The compression.
	 * @throws TInvalidDataValueException When it is not one of {@see EncodedCompressions}.
	 */
	protected static function assertEncodedCompression(int $compression): void
	{
		if (!in_array($compression, static::EncodedCompressions, true)) {
			throw new TInvalidDataValueException('tiff_compression_not_encoded', $compression, implode(', ', static::EncodedCompressions));
		}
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
		// What said how the old raster was stored says nothing of this one.
		foreach (static::RasterFormTags as $id) {
			$ifd0->removeTag($id);
		}

		// A single axis stated is copied to the other as it is, in the type it is stored in:
		// given to a field of another type, a resolution stored signed was refused when the
		// raster had already been replaced.
		$x = $ifd0->getTag(282);
		$y = $ifd0->getTag(283);
		if (($x ?? $y) === null) {
			$ifd0->setTagValues(296, TTIFFDataType::UShort, [2]);   // inches
		}
		if ($x === null) {
			$ifd0->setTagValues(282, $y?->getType() ?? TTIFFDataType::URational, $y?->getValues() ?? [[72, 1]]);
		}
		if ($y === null) {
			$ifd0->setTagValues(283, $x?->getType() ?? TTIFFDataType::URational, $x?->getValues() ?? [[72, 1]]);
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
	 *   category, and the most different color profiles the file holds as fields beside
	 *   its own.  A field is written back where it lies at the cost of its own bytes, so a
	 *   file of many pages has each of them cleaned.
	 */
	public const MaxFurtherCopies = 1024;

	/**
	 * Lists the XMP, IPTC and Photoshop fields of the pages after the first, each a
	 * carrier with identifying data of its own that the accessors, which read the first
	 * page, do not reach.  No more are listed than {@see MaxFurtherCopies} are read, and
	 * none with its bytes: a file may have a page for every few dozen of its bytes, and a
	 * row and a copy for each cost many times the file.  The fields past those are
	 * counted, reported and removed by {@see findUnreadData()} without a row for any.
	 * @return array<int, array{0: string, 1: \Closure, 2: \Closure, 3: ?int}> The fields,
	 *   as {@see TImageFile::findFurtherCopies()} gives them, and the length of one too
	 *   long to be read whole ({@see TEXIF::getPageCarriers()}).
	 */
	protected function findFurtherCopies(): array
	{
		return $this->_exif?->getPageCarriers(static::MaxFurtherCopies) ?? [];
	}

	/**
	 * Removes the tags a scrub of the given categories takes out of a color profile, and
	 * the fields of its header where the file is asked to
	 * ({@see TImageFile::clearProfilePrivateData()}), from the file's profile and from every
	 * other profile the file holds as a field ({@see TEXIF::getProfileFields()}): those of
	 * the pages after the first, of the pictures under each page and DNG's, no more than
	 * {@see MaxFurtherCopies} different ones, each written back to its own field.
	 * @param int $types The {@see TPrivacyCategory} flags to remove.
	 * @return int The number of tags removed.
	 */
	protected function clearProfilePrivateData(int $types): int
	{
		$this->_exif?->setClearProfileHeader($this->getClearProfileHeader());
		return parent::clearProfilePrivateData($types) + ($this->_exif?->clearProfileFields($types, static::MaxFurtherCopies) ?? 0);
	}

	/**
	 * Finds what the fields of the header of the color profiles the file holds say
	 * ({@see TImageFile::getProfileHeaderFields()}): the file's own, and those of the
	 * profiles its other fields hold ({@see TEXIF::getProfileFieldHeaders()}), no more than
	 * {@see MaxFurtherCopies} different ones, the ones a scrub reads.
	 * @param int $types The {@see TPrivacyCategory} flags to report.
	 * @return array<string, array<string, string>> By the place of each profile that holds
	 *   any, what each field says.
	 */
	protected function findProfileHeaderFields(int $types): array
	{
		return parent::findProfileHeaderFields($types) + ($this->_exif?->getProfileFieldHeaders($types, static::MaxFurtherCopies) ?? []);
	}

	/**
	 * Finds a color profile the file holds and does not read: the file's own, as any
	 * container's ({@see TImageFile::findUnreadProfile()}), and those its other fields hold
	 * past the {@see MaxFurtherCopies} different ones that are read, which are unread
	 * carriers.  A profile of another field that does not read, or holds what a profile is
	 * not defined to, is a field of unknown form to its directory, and is reported and
	 * removed as such by the EXIF it is part of.
	 * @return array<string, array{0: int, 1: string, 2: \Closure}> What is found, in the
	 *   form {@see findUnreadData()} gives.
	 */
	protected function findUnreadProfile(): array
	{
		$found = parent::findUnreadProfile();
		$past = [];
		$bytes = 0;
		foreach ($this->_exif?->getProfileFields(static::MaxFurtherCopies) ?? [] as [$directory, $tag, $held, $read]) {
			if (!$read) {
				$past[] = [$directory, $tag];
				$bytes += $tag->getCount() * TTIFFDataType::getSize($tag->getType());   // one too long to be read is held as none
			}
		}
		if ($past !== []) {
			$found['ICC profile fields past those read'] = [
				TPrivacyCategory::UnreadCarrier,
				self::describeUnread(count($past), 'profile', $bytes, sprintf('ICC profile fields of the directories of the file beside its own profile, past the %d different ones that are read', static::MaxFurtherCopies)),
				static function () use ($past): void {
					foreach ($past as [$directory, $tag]) {
						if ($directory->getTag($tag->getId()) === $tag) {
							$directory->removeTag($tag->getId());
						}
					}
				},
			];
		}
		return $found;
	}

	/**
	 * Tells how many bytes of strips and tiles a lazy read left in the source.
	 * @return int The bytes left in the source: none for a file that was read whole.
	 */
	protected function getDeferredSize(): int
	{
		return $this->_exif?->getTiff()->getDeferredLength() ?? 0;
	}

	/**
	 * Finds the fields that are a carrier's and do not read as one: on the first page the
	 * IPTC, Photoshop and ICC profile fields, and on the pages after it the XMP, IPTC and
	 * Photoshop fields -- those that do not read, and all of those past the
	 * {@see MaxFurtherCopies} that are read at all, which are counted and removed without
	 * being listed.  A scrub by category has nothing in them to clean.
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
			'XMP field not read' => [TEXIF::XmpTag, static fn (): bool => $exif->getXmpText() === null],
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
					sprintf($tag->canBeRead() ? '%d bytes that do not read as what the field is for' : '%d bytes, more than may be read whole', $tag->getCount() * TTIFFDataType::getSize($tag->getType())),
					static fn () => $ifd0->removeTag($id),
				];
			}
		}
		// The fields past the ones that are read come first: they are told from the others
		// by their place among them, which removing one of the others would change.
		$limit = static::MaxFurtherCopies;
		[$more, $bytes] = $exif->countPageCarriers($limit);
		if ($more > 0) {
			$found['fields of other pages past those read'] = [
				TPrivacyCategory::UnreadCarrier,
				self::describeUnread($more, 'field', $bytes, sprintf('XMP, IPTC and Photoshop fields of the pages after the first, past the %d that are read', $limit)),
				static fn () => $exif->removePageCarriers($limit),
			];
		}
		$pages = [];
		$read = $this->findReadCopies();
		foreach ($this->findFurtherCopies() as $place => [$kind, $bytes, $write, $length]) {
			if (!isset($read[$place])) {
				$pages[$kind][] = [$length ?? strlen($bytes()), $write];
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
		if ($this->_asked === null || ($this->_asked & TPrivacyCategory::UnknownBlock)) {
			$found += $this->findImageDataFindings();
		}
		return $found;
	}

	/**
	 * Measures the image data ({@see measureImageData()}) and says what of it is unread:
	 * the bytes after the picture data of a strip or a tile, and what lies inside one and
	 * is not the picture's -- the segments of a JPEG stream, the samples of an uncompressed
	 * tile past the edge of the picture, and bits between fax-coded rows that are no fill.
	 * @return array<string, array{0: int, 1: string, 2: \Closure}> What was found, by
	 *   name, as {@see findUnreadData()} lists it.
	 */
	protected function findImageDataFindings(): array
	{
		$found = [];
		[$slack, $blocks, $bytes, $inside] = $this->measureImageData();
		if ($slack !== []) {
			$found['bytes after the image data'] = [
				TPrivacyCategory::UnknownBlock,
				self::describeUnread($blocks, 'block', $bytes, 'what a strip or a tile holds after the last byte its rows are decoded from'),
				function () use ($slack): void {
					foreach ($slack as [$tag, $lengths, $ifd]) {
						static::RasterClass::cutBlocks($ifd, $tag, $lengths);
					}
				},
			];
		}
		// Taken out once the bytes past each block are, which the finding of them read past.
		$named = [
			'JPEG segments in image data' => ['segment', 'application segments and comments a JPEG-coded strip or tile holds, segments under a reserved marker, and what a segment of the picture holds past its end, which no reader of the picture reads'],
			'bytes of tiles outside the picture' => ['tile', 'what the tiles at the edge of the picture hold past its last column or row, which no reader shows'],
			'bytes between fax-coded rows' => ['row', 'what stands ahead of the end-of-line code of a fax-coded row and is no fill, which a decoder passes over'],
		];
		foreach ($inside as $name => [$count, $length, $fields]) {
			$found[$name] = [
				TPrivacyCategory::UnknownBlock,
				self::describeUnread($count, $named[$name][0], $length, $named[$name][1]),
				static function () use ($fields): void {
					foreach ($fields as [$tag, $places, $ifd]) {
						static::RasterClass::cleanBlocks($ifd, $tag, $places);
					}
				},
			];
		}
		return $found;
	}

	/**
	 * Measures the strips and tiles of every image the file holds
	 * ({@see TTIFFRaster::measureBlocks()}), and finds the ones that hold something after
	 * their picture data.  Zeros there are padding and are left as they are.  What
	 * follows the rows of an uncompressed block a lazy read left in its source is read
	 * to see which it is, up to {@see MaxSlackRead} bytes of it, and past that is taken
	 * to hold something.  What lies inside a block and is not the picture's is counted as
	 * well: in the strips and tiles, and in the stream the older JPEG names in
	 * JPEGInterchangeFormat (513), the one block of that field.
	 * @return array{0: array<int, array{0: TTIFFTag, 1: array<int, int>, 2: TTIFFIfd}>, 1: int, 2: int, 3: array<string, array{0: int, 1: int, 2: array<int, array{0: TTIFFTag, 1: array<int, int>, 2: TTIFFIfd}>}>}
	 *   For each offsets field with such a block, the field, the length of the picture
	 *   data of each by its place among the blocks and the directory; how many blocks that is; how many
	 *   bytes they hold after their picture data; and by the name of what lies inside
	 *   blocks and is not the picture's, how many there are, their bytes, and the fields
	 *   that hold them, each with the places of its blocks and the directory.  The blocks
	 *   that could not be measured are counted for {@see getUnreadData()}.
	 */
	protected function measureImageData(): array
	{
		$slack = [];
		$count = 0;
		$bytes = 0;
		$inside = [];
		$this->_unmeasured = 0;
		$this->_overFaxWork = 0;
		$this->_shortTables = 0;
		$faxWork = $this->getMaxFaxWork();   // one for the file: every page draws on it
		foreach ($this->_exif?->getTiff()->getAllIfds() ?? [] as $ifd) {
			[$used, $missed, $over, $inner] = static::RasterClass::measureBlocks($ifd, $faxWork);
			$this->_unmeasured += $missed;
			$this->_overFaxWork += $over;
			$this->_shortTables += static::RasterClass::hasTablesCutShort($ifd) ? 1 : 0;
			$name = match ($ifd->getTag(259)?->getIntegers()[0] ?? 1) {
				1 => 'bytes of tiles outside the picture',
				2, 3, 4 => 'bytes between fax-coded rows',
				default => 'JPEG segments in image data',
			};
			foreach ($inner as $id => [$things, $length, $places]) {
				$inside[$name] ??= [0, 0, []];
				$inside[$name][0] += $things;
				$inside[$name][1] += $length;
				$inside[$name][2][] = [$ifd->getTag($id), $places, $ifd];
			}
			foreach ($used as $id => $lengths) {
				$tag = $ifd->getTag($id);
				$held = $tag->getExternalData();
				foreach ($lengths as $index => $length) {
					$block = $held[$index];
					if (is_string($block)) {
						$empty = strspn($block, "\0", $length) === strlen($block) - $length;
					} else {
						$after = $block->slice($length, $block->getLength() - $length);
						$empty = $after->getLength() <= static::MaxSlackRead && trim($after->read(), "\0") === '';
					}
					if ($empty) {
						unset($lengths[$index]);
					} else {
						$bytes += (is_string($block) ? strlen($block) : $block->getLength()) - $length;
					}
				}
				if ($lengths !== []) {
					$slack[] = [$tag, $lengths, $ifd];
					$count += count($lengths);
				}
			}
		}
		return [$slack, $count, $bytes, $inside];
	}

	/**
	 * Removes identifying information from the whole file ({@see TImageFile::clearPrivateData()}).
	 * The flags are noted for as long as the scrub lasts, so that it does only the work
	 * they ask for: the image data is measured only for {@see TPrivacyCategory::UnknownBlock}.
	 *
	 * A scrub of a lazily read file that is refused part of the way through leaves the
	 * file as it was ({@see TTIFFDocument::keepChanges()}): refused at the third page for a
	 * packet it had no room to hold, it had cleaned the first two, and a file written
	 * then held one author in four.
	 * @param int $types The {@see TPrivacyCategory} flags to remove. Default {@see TPrivacyCategory::All}.
	 * @throws TIOException When the document has no room to hold what the
	 *   scrub cleans, once the file is as it was.
	 * @return int The number of fields, records, resources and directories removed.
	 */
	public function clearPrivateData(int $types = TPrivacyCategory::All): int
	{
		return TTIFFDocument::keepChanges(function () use ($types): int {
			if (TTIFFDocument::keeps($this)) {
				TTIFFDocument::kept($this->keptState());
			}
			$this->_exif?->keepState();
			return $this->clearFilePrivateData($types);
		}, $this->_exif?->getTiff()->getIsScanned() === true);
	}

	/**
	 * Returns what puts the file's own state back as it is now
	 * ({@see TImageFile::keptState()}): the sets it was read with, what a scrub has noted.
	 * @return \Closure What puts it back.
	 */
	protected function keptState(): \Closure
	{
		$parent = parent::keptState();
		$state = get_object_vars($this);
		return function () use ($parent, $state): void {
			$parent();
			foreach ($state as $name => $value) {
				$this->$name = $value;
			}
		};
	}

	/**
	 * Removes identifying information from the whole file ({@see clearPrivateData()}),
	 * which undoes it where it throws.
	 * @param int $types The {@see TPrivacyCategory} flags to remove.
	 * @return int The number of fields, records, resources and directories removed.
	 */
	protected function clearFilePrivateData(int $types): int
	{
		$this->_asked = $types;
		$this->takeUnmeasured();
		try {
			$removed = parent::clearPrivateData($types);
			// A field the scrub removed or corrected can be what kept a block from being
			// measured -- a sample format in a type it does not take -- and the bytes after
			// its picture data were then found by the next scrub: a block the measuring
			// passed over is measured again, as the fields are now.
			if (($types & TPrivacyCategory::UnknownBlock) && $this->takeUnmeasured()[0] > 0) {
				foreach ($this->findImageDataFindings() as [, , $remove]) {
					$remove();
					$removed++;
				}
			}
			return $removed;
		} finally {
			$this->_asked = null;
		}
	}

	/**
	 * Reports what the file holds that the library does not read
	 * ({@see TImageFile::getUnreadData()}), and the image data it could not measure to its
	 * end: strips and tiles in a coding that tells only a decoder of the picture where
	 * they end -- the coded data of the older JPEG outside a whole JPEG stream, and any
	 * coding this library does not decode -- fax-coded ones that do not decode to their
	 * rows, whose rows are wider than their changes are held for or that are more than the
	 * file has measured ({@see setMaxFaxWork()}), those of a raster it does not model, and
	 * compressed ones a lazy read left in the source that are longer than may be read
	 * whole ({@see TImageFile::getMaxFileSize()}), which measuring would read whole.  So
	 * are the ones with a JPEG segment that ends before what its definition gives it, and
	 * the JPEG tables of an image that end inside a table.  That
	 * is reported and not removed, being the picture: what such a block holds after its
	 * picture data, if anything, stays.
	 * @param int $types The {@see TPrivacyCategory::Unread} kinds to report. Default all three.
	 * @return array<string, string> What is unread, by name, with what it is and its size.
	 */
	public function getUnreadData(int $types = TPrivacyCategory::Unread): array
	{
		$this->_asked = $types;
		$this->takeUnmeasured();
		try {
			$unread = parent::getUnreadData($types);
		} finally {
			$this->_asked = null;
		}
		[$unmeasured, $over, $tables] = $this->takeUnmeasured();
		$what = [];
		if ($unmeasured > 0) {
			$what[] = sprintf('%1$d strip%2$s or tile%2$s whose coding, raster or place does not let the end of the picture data be told without decoding the picture: kept, with whatever follows that end', $unmeasured, $unmeasured === 1 ? '' : 's')
				. ($over === 0 ? '' : sprintf('; %d of them fax-coded data past the %d bytes and rows of it that are measured in one file, which setMaxFaxWork() raises', $over, $this->getMaxFaxWork()));
		}
		if ($tables > 0) {
			$what[] = sprintf('the JPEG tables of %d image%s, which end inside a table: kept, with whatever there is of it', $tables, $tables === 1 ? '' : 's');
		}
		return $what === [] ? $unread : $unread + ['image data not measured' => implode('; ', $what)];
	}

	/**
	 * Answers how many strips and tiles the last measuring could not measure, and
	 * forgets it: the count is of one report.
	 * @return array{0: int, 1: int, 2: int} The count, how many of them were fax-coded ones
	 *   past the work the file is given, and how many images share JPEG tables that end
	 *   inside a table.
	 */
	private function takeUnmeasured(): array
	{
		$counts = [$this->_unmeasured, $this->_overFaxWork, $this->_shortTables];
		$this->_unmeasured = 0;
		$this->_overFaxWork = 0;
		$this->_shortTables = 0;
		return $counts;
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
	 * addressable at its own offsets while the reserved private spaces are protected
	 * according to $mode -- from a read as from a write, which is the framework's doing.
	 * No mode reads the file back whole: Clip stops before the first maker note, Fail
	 * throws there, and Skip returns the file without it, so `(string) $stream` or a copy
	 * of the stream is not the edited file.  That is `$stream->getStream()`, the stream
	 * underneath.  The stream is over a copy of the composed bytes: nothing written to it
	 * reaches this object.
	 * @param string $mode A {@see TReservedSpaceMode} constant. Default Clip.
	 * @throws TIOException When the stream does not take every byte.
	 * @return TReservedSpaceStream The reserved-space view of the composed bytes.
	 */
	public function toReservedSpaceStream(string $mode = TReservedSpaceMode::Clip): TReservedSpaceStream
	{
		$bytes = $this->toBinary();
		return new TReservedSpaceStream(static::streamOf($bytes), $this->getReservedSpaces(), $mode);
	}

	/**
	 * Returns the composed TIFF as a {@see TFreeSpaceStream}: only the non-reserved bytes
	 * appear as one contiguous stream, so a consumer edits around the maker notes without
	 * seeing them.
	 * @throws TIOException When the stream does not take every byte.
	 * @return TFreeSpaceStream The free-space view of the composed bytes.
	 */
	public function toFreeSpaceStream(): TFreeSpaceStream
	{
		$bytes = $this->toBinary();
		return new TFreeSpaceStream(static::streamOf($bytes), $this->getReservedSpaces());
	}

	/**
	 * Tells whether the record set lies in the Photoshop block alone: no field of its own
	 * holds it, and it is the one that was read.
	 * @return bool Whether it does.
	 */
	protected function isIptcInBlock(): bool
	{
		return $this->_exif?->getIPTC() === null && $this->_iptcBytes !== null && $this->getIptcDirect()?->toBinary(null, false) === $this->_iptcBytes;
	}

	/**
	 * Returns the bytes of the file: those it was read from while nothing in it has been
	 * changed, and otherwise the file as it would be written now ({@see getIsAsRead()}).
	 * @throws TIOException When the file cannot be laid out at all
	 *   ({@see getIsAsRead()}).
	 * @return string The bytes; an empty string for a file whose picture was left in its source.
	 */
	public function getBytes(): string
	{
		return $this->getBytesDirect() !== '' && $this->getIsAsRead() ? $this->getBytesDirect() : parent::getBytes();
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
	 * @throws TIOException When a directory names strips or tiles that cannot
	 *   be told apart ({@see TTIFFDocument::getUnplacedBlocks()}): written without them the
	 *   picture would be lost, so the file is not written until that field is removed or
	 *   given its blocks.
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
	 * @throws TIOException When a directory names strips or tiles that cannot
	 *   be told apart ({@see TTIFFDocument::getUnplacedBlocks()}); nothing is written then.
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
