<?php

/**
 * TImageFile class file.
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
use Prado\IO\Image\Meta\TEXIF;
use Prado\IO\Image\Meta\TIPTC;
use Prado\IO\Image\Meta\TXMP;
use Prado\IO\TStream;
use Prado\Prado;
use Prado\TComponent;
use Psr\Http\Message\StreamInterface;

/**
 * TImageFile class.
 *
 * Serves as the abstract base for the image-container readers ({@see TJPEG},
 * {@see TPNG}, {@see TWebP}).  It loads the whole image into memory, then a subclass
 * {@see parse()} walks the format's segments or chunks to fill in the pixel dimensions
 * and any embedded metadata.
 *
 * The readers report the canvas {@see getWidth() width} and {@see getHeight() height},
 * the {@see getFormat() format} name, and where present the {@see getEXIF() EXIF},
 * {@see getXMP() XMP}, {@see getIPTC() IPTC} record set and {@see getICCProfile() ICC
 * profile} — the metadata common across formats, reached the same way whatever the
 * container.  They read the image without re-encoding it.
 *
 * Calling a factory on the base class itself detects the format from the bytes and opens
 * the matching container, so a caller that does not know the format up front can still
 * read one polymorphically:
 *
 * ```php
 * $image = TImageFile::fromFile('photo.unknown');   // sniffs JPEG/PNG/GIF/WebP/TIFF
 * [$image->getFormat(), $image->getWidth(), $image->hasEXIF(), $image->getXMP()];
 * ```
 *
 * A factory called on a concrete container ({@see TJPEG::fromFile()}) stays bound to that
 * format and rejects bytes of any other.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 */
abstract class TImageFile extends TComponent implements IPrivacyScrubbable, IConformable
{
	use TStreamIOTrait;

	/**
	 * @var class-string<TEXIF> The class created for EXIF metadata.
	 *   A subclass names its own here to have that created instead.
	 */
	public const ExifClass = TEXIF::class;

	/**
	 * @var class-string<TImageGraphics> The graphics facade this class draws through.
	 *   A subclass names its own here to have that used instead.
	 */
	public const GraphicsClass = TImageGraphics::class;

	/**
	 * @var class-string<TIPTC> The class created for IPTC record sets.
	 *   A subclass names its own here to have that created instead.
	 */
	public const IptcClass = TIPTC::class;

	/**
	 * @var class-string<TPhotoshopIRB> The class created for Photoshop resource blocks.
	 *   A subclass names its own here to have that created instead.
	 */
	public const IrbClass = TPhotoshopIRB::class;

	/**
	 * @var class-string<TICCProfile> The class an ICC profile is read with, to tell whether
	 *   the bytes in a profile's place are one.  A subclass names its own here to have
	 *   that used instead.
	 */
	public const IccClass = TICCProfile::class;

	/**
	 * @var int The most carriers beside the ones the accessors read that are read and
	 *   cleaned by category: a second Exif block, a second packet, the same in another
	 *   tool's form.  A file has one or two.  Each is read, cleaned and written back in its
	 *   place, which costs what the container's own write of one costs, so a file may not
	 *   have that done as many times as it likes: the copies after this many are carriers
	 *   that are not read, reported as such and removed whole when that is asked for.  A
	 *   subclass names a higher number here to have more read.
	 */
	public const MaxFurtherCopies = 16;

	/**
	 * @var class-string<TXMP> The class created for XMP packets.
	 *   A subclass names its own here to have that created instead.
	 */
	public const XmpClass = TXMP::class;

	/**
	 * @var class-string<TJPEG> The container opened for a JPEG when a factory is called
	 *   on an abstract class, which finds the format from the bytes.  An abstract subclass
	 *   names its own containers in these eight to have them opened instead.
	 */
	public const JpegClass = TJPEG::class;

	/** @var class-string<TPNG> The container opened for a PNG. */
	public const PngClass = TPNG::class;

	/** @var class-string<TGIF> The container opened for a GIF. */
	public const GifClass = TGIF::class;

	/** @var class-string<TWebP> The container opened for a WebP. */
	public const WebPClass = TWebP::class;

	/** @var class-string<TAVI> The container opened for an AVI. */
	public const AviClass = TAVI::class;

	/** @var class-string<TJXL> The container opened for a JPEG XL. */
	public const JxlClass = TJXL::class;

	/** @var class-string<TBMFF> The container opened for an ISO base media file. */
	public const BmffClass = TBMFF::class;

	/** @var class-string<TTIFF> The container opened for a TIFF. */
	public const TiffClass = TTIFF::class;

	/**
	 * @var int The default {@see getMaxParts() part ceiling}: 2^16 structural parts before
	 *   a file's own length earns it any more.
	 */
	public const DefaultMaxParts = 0x10000;

	/**
	 * @var int How deep one metadata carrier inside another is still read.  A Photoshop
	 *   resource block can hold an Exif block and an Exif block a Photoshop resource
	 *   block, so a file can nest them as far as its length allows; real files stop at
	 *   the second.  A block deeper than this is not opened: it is reported as an unread
	 *   carrier and removed whole when that is asked for.
	 */
	public const MaxCarrierDepth = 2;

	/**
	 * @var int The bytes of length that allow one part beyond a part ceiling that is not
	 *   the {@see getMemoryBudget() memory budget}'s: one {@see setMaxParts() set} on its
	 *   own, or the {@see DefaultMaxParts default} of a process with no memory limit.
	 */
	public const BytesPerExtraPart = 256;

	/**
	 * @var int The bytes of a {@see setMemoryBudget() memory budget} that pay for one part.
	 *   A part was measured at 150 to 760 bytes, read, scrubbed and written back, and
	 *   a data sub-block of a GIF, which is counted as a sixteenth of one, at 30 to 90.
	 */
	public const BudgetBytesPerPart = 2048;

	/**
	 * @var int The bytes of a memory budget that allow one inflated byte.  Reading a
	 *   hex-encoded raw profile was measured to peak at 4.4 times its inflated length.
	 */
	public const BudgetBytesPerInflatedByte = 8;

	/**
	 * @var int The bytes of a memory budget that allow one decoded pixel.  Decoding a TIFF
	 *   raster to an image was measured to peak at 9 bytes a pixel and a GIF frame at 4.
	 */
	public const BudgetBytesPerPixel = 16;

	/**
	 * @var int The bytes of a memory budget that allow one pixel of a picture a graphics
	 *   library decodes.  GD holds a picture at 4.0 bytes a pixel, measured -- in memory
	 *   that PHP's limit does not count where GD is the system's own, so nothing but this
	 *   stands between the dimensions a file states and that much of the machine.  This is
	 *   the picture as it is handed back; what decoding takes beside it is held to
	 *   {@see DecodingBudgetShare}.
	 */
	public const BudgetBytesPerDecodedPixel = 4;

	/**
	 * @var float The memory budgets that decoding a picture may take as a whole: the
	 *   picture, which is within one ({@see BudgetBytesPerDecodedPixel}), and what is held
	 *   beside it only while the graphics library runs, as a PNG in full color is read
	 *   whole before it is made a picture
	 *   ({@see IImageGraphicsLibrary::getDecodedCost()}).  Measured with PHP's bundled GD,
	 *   the encoded bytes held twice and noise among them, the largest picture of every
	 *   form, and those of common sizes in the longest file each may have, are decoded
	 *   under limits of 64M, 128M and 256M.  With every class loaded they peaked at
	 *   60, 123 and 238 MiB.  Held to one budget, an RGB PNG of 12 megapixels was refused at
	 *   128M, and held to one and a half, one with alpha.
	 */
	public const DecodingBudgetShare = 1.71;

	/**
	 * @var int The bytes counted for one byte of an encoded picture while it is decoded
	 *   ({@see getDecodingBudget()}): two for the copies held, and one more for what memory
	 *   taken in chunks of 2 MiB is rounded to, since with every class loaded little of the
	 *   {@see BudgetReserve reserve} is left.  Counted at two, a PNG in full color at the
	 *   ceiling whose encoded bytes were as long as a file may be was a fatal error under
	 *   limits of 64M, 128M and 256M.  A caller that keeps the bytes it gave to
	 *   {@see fromString()} holds a third copy while {@see getImage()} decodes, which is
	 *   not counted here: with every class loaded, that can still be a fatal error for a
	 *   picture near the ceiling in a file near the {@see getMaxFileSize() longest} there
	 *   may be.
	 */
	public const DecodingBytesPerEncodedByte = 3;

	/**
	 * @var int The bytes of a memory budget that pay for one byte of a file read whole.
	 *   Reading a file, scrubbing it and writing it back was measured to peak at 3.1 to
	 *   3.3 times its length, and at 3.7 for a GIF of full sub-blocks.  An edit of a
	 *   carrier megabytes long costs more while the old and the new are both held:
	 *   replacing a 6 MB color profile of a JPEG peaked at 4.6 times the file's length,
	 *   and adding a resource to a 6 MB Photoshop block at 5.1, which the share of the
	 *   memory limit that the budget leaves unspent is there for.  That is the file's
	 *   bytes alone: its parts are paid for beside them, out of the same budget (see
	 *   {@see getPartAllowance()}).
	 */
	public const BudgetBytesPerFileByte = 4;

	/**
	 * @var float The share of PHP's `memory_limit` that is the {@see getMemoryBudget() memory
	 *   budget} until one is set: half, the rest being the application's.
	 */
	public const DefaultBudgetShare = 0.5;

	/**
	 * What a share of the memory limit is taken of: the limit less this much, which is what
	 * PHP, the autoloader, the framework and the classes of this library hold before a file
	 * is read and while one is.  Measured without opcache on PHP 8.2, 8.4 and 8.5: 1.5 MiB
	 * once the autoloader is in, 5.9 to 6.1 MiB after the read, scrub and write of a JPEG,
	 * 9.7 to 10.1 MiB after a TIFF, 11.4 to 11.9 MiB after a file of each of the nine
	 * containers in one process, and 14.2 to 14.8 MiB with every source file loaded -- the
	 * last some 1 MiB over the sibling library, whose reserve is 11 MiB, for the framework
	 * the classes stand on.  The ratios have no term for it, so under a small limit a file
	 * at its ceiling otherwise ran out of memory for want of the room the framework and the
	 * library stand in: with every source file loaded, a reserve of 14 MiB left a TIFF the
	 * ceilings allowed a fatal error at 19 MiB on PHP 8.4 and 8.5 -- PHP takes memory in
	 * chunks of 2 MiB, so an odd limit holds what the even one under it does while the
	 * budget is a share of more.  This is the least whole number of MiB that left none at
	 * any limit measured from 18 to 32 MiB.  At 16 and 17 MiB the classes alone leave no
	 * room for one: with every source file loaded such a TIFF is still a fatal error there,
	 * as it was with every reserve measured, up to this one; with the classes loaded as
	 * they are needed there was none from 16 to 19 MiB either.  Opcache keeps the classes
	 * in shared memory: every source file loaded then holds 2.2 to 2.4 MiB of the limit, so
	 * there this leaves room to spare.
	 */
	public const BudgetReserve = 0xF00000;

	/** @var ?int The part ceiling set at run time, or null for the budget's. */
	private static ?int $_maxParts = null;

	/** @var ?int The file ceiling set at run time, or null for the budget's. */
	private static ?int $_maxFileSize = null;

	/**
	 * @var float|int The memory budget: a number of bytes as an integer, or a share of
	 *   PHP's `memory_limit` as a fraction.
	 */
	private static float|int $_budget = self::DefaultBudgetShare;

	/** @var ?string The `memory_limit` setting {@see $_limitBytes} was read from. */
	private static ?string $_limitText = null;

	/** @var ?int That setting in bytes, or null when it states no limit. */
	private static ?int $_limitBytes = null;

	/** @var string The raw image bytes. */
	private string $_bytes = '';

	/** @var mixed The stream a lazy read left parts of the file in, or null. */
	private mixed $_source = null;

	/** @var ?int The pixel width, or null when not yet parsed. */
	private ?int $_width = null;

	/** @var ?int The pixel height, or null when not yet parsed. */
	private ?int $_height = null;

	/** @var ?TIPTC The parsed IPTC record set, or null when absent. */
	private ?TIPTC $_iptc = null;

	/** @var ?string The embedded ICC color profile, or null when absent. */
	private ?string $_iccProfile = null;

	/** @var bool Whether a scrub clears the identifying fields of the header of each color profile. */
	private bool $_clearProfileHeader = false;

	/**
	 * @var ?\WeakMap<object, array<int, int>> The bytes held by each file being scrubbed or
	 *   reported on, by the fiber it is done in ({@see getContext()}) and the object: a file
	 *   opened out of another, as a further image of a Multi-Picture file is, is held beside
	 *   it ({@see holdInPass()}, {@see allowsPreviewCut()}).  Null until the first.
	 */
	private static ?\WeakMap $_heldInPass = null;

	/** @var ?\Closure What tells whose work is being done, or null for PHP's fibers ({@see setContextResolver()}). */
	private static ?\Closure $_contextResolver = null;

	/** @var ?object What stands for the work done in no fiber ({@see getContext()}). */
	private static ?object $_noContext = null;

	/**
	 * @var array{0: ?string, 1: ?TXMP, 2: ?array<int, null|bool|int>} The XMP packet last read ({@see readXmp()}): what
	 *   tells its text apart -- the length and a digest, not the text, which would hold
	 *   the packet once more -- and what it read as, null for text that is no packet; and
	 *   the ceilings it was read within, since one that did not read may under others.
	 */
	private array $_packet = [null, null, null];

	/**
	 * Returns the part ceiling: how many structural parts data may hold before its length
	 * is counted.  A part is what a parser makes one record of: a JPEG segment, a PNG or
	 * RIFF chunk, an ISO base media box, a GIF block or data sub-block, a TIFF directory
	 * entry, a Photoshop resource, an IPTC dataset.
	 * Each costs a few hundred bytes of memory however small it is on disk, so without a
	 * ceiling a file made of nothing but empty parts costs twenty to a hundred times its
	 * own size and exhausts the memory limit: a fatal error no caller can catch.
	 *
	 * How many parts data of a given length may hold is {@see getPartAllowance()}: under
	 * the memory budget fewer than this, the bytes held being paid for first.
	 * @return int The ceiling, in parts: the one {@see setMaxParts() set}, else the
	 *   {@see getMemoryBudget() memory budget}'s, else {@see DefaultMaxParts}.
	 */
	public static function getMaxParts(): int
	{
		return self::$_maxParts ?? self::getBudgetCeiling(self::BudgetBytesPerPart) ?? self::DefaultMaxParts;
	}

	/**
	 * Sets the part ceiling.  Raise it, with the memory limit, to open a file that really
	 * does hold that many small parts.
	 * @param ?int $parts The ceiling in parts, from zero up, or null to leave it to the
	 *   {@see getMemoryBudget() memory budget} again.  `PHP_INT_MAX` is no ceiling.
	 * @throws TInvalidDataValueException When the ceiling is negative: taken as it was, it
	 *   refused every file, and no file can hold fewer parts than none.
	 */
	public static function setMaxParts(?int $parts): void
	{
		self::assertCeiling($parts, 'part');
		self::$_maxParts = $parts;
	}

	/**
	 * Returns the file ceiling: the longest file that is read whole.  A file read whole is
	 * held in memory, then again as the parts it is made of, and a third time while it is
	 * written back, so its length is the largest single thing a read costs.
	 *
	 * {@see fromFile()}, {@see fromStream()} and {@see fromString()} refuse a longer one,
	 * and the first two stop reading at the ceiling rather than find out by running out of
	 * memory.  The lazy readers (`fromStreamLazy()`) hold only a file's structure and leave
	 * its payloads where they are, so they are not subject to it: they are how a file
	 * longer than the ceiling is opened and, with {@see streamTo()}, rewritten.  Every
	 * container has one: JPEG, PNG, GIF, WebP, AVI, TIFF, ISO base media files -- HEIF,
	 * AVIF, MP4 and QuickTime -- and JPEG XL.
	 * @return ?int The ceiling in bytes: the one {@see setMaxFileSize() set}, else the
	 *   {@see getMemoryBudget() memory budget}'s, else null -- a process with no memory limit
	 *   has no ceiling on the length of a file.
	 */
	public static function getMaxFileSize(): ?int
	{
		return self::$_maxFileSize ?? self::getBudgetCeiling(self::BudgetBytesPerFileByte);
	}

	/**
	 * Sets the file ceiling.  Raise it, with the memory limit, to read a longer file whole.
	 * @param ?int $bytes The ceiling in bytes, from zero up, or null to leave it to the
	 *   {@see getMemoryBudget() memory budget} again.
	 * @throws TInvalidDataValueException When the ceiling is negative.
	 */
	public static function setMaxFileSize(?int $bytes): void
	{
		self::assertCeiling($bytes, 'file');
		self::$_maxFileSize = $bytes;
	}

	/**
	 * Refuses a ceiling under zero, given to the setter of one.  A ceiling counts what a
	 * file may hold, which is never fewer than none: taken as it was, a negative ceiling
	 * refused every file, even one of no bytes, with a message that named the number.
	 * @param ?int $value The ceiling, or null for the default.
	 * @param string $what What the ceiling counts, for the message.
	 * @throws TInvalidDataValueException When it is negative.
	 */
	public static function assertCeiling(?int $value, string $what): void
	{
		if ($value !== null && $value < 0) {
			throw new TInvalidDataValueException('imagefile_ceiling_invalid', $what, $value);
		}
	}

	/**
	 * Refuses a file longer than the {@see getMaxFileSize() file ceiling}.
	 * @param int $bytes The length of the file, or as much of it as was read.
	 * @throws TIOException When the length is over the ceiling.
	 */
	public static function assertFileSize(int $bytes): void
	{
		$ceiling = self::getMaxFileSize();
		if ($ceiling !== null && $bytes > $ceiling) {
			throw new TIOException('imagefile_too_long', $ceiling);
		}
	}

	/**
	 * Refuses a file whose parts that are read whole are together longer than the
	 * {@see getMaxFileSize() file ceiling}.  A lazy reader leaves the picture data in its
	 * source and holds everything else, each part about three times over while it is
	 * written back; a file that is one text chunk or one extension is then held like a
	 * file read whole, and is refused as that one is.
	 * @param int $bytes The bytes read whole so far.
	 * @throws TIOException When they are over the ceiling.
	 */
	public static function assertHeldSize(int $bytes): void
	{
		$ceiling = self::getMaxFileSize();
		if ($ceiling !== null && $bytes > $ceiling) {
			throw new TIOException('imagefile_parts_too_long', $ceiling);
		}
	}

	/**
	 * Answers where a seekable source ends.  The source is left at its end: the caller
	 * seeks to where it reads next.
	 *
	 * A lazy reader needs the length of its source before it reads by offsets, so that
	 * a part said to run past the end is refused and never looked for.  The source is
	 * sought to its end and asked where it is: a stream need not know its own length,
	 * and one that reads ahead of itself says only how far it has read.  The framework's
	 * {@see \Prado\IO\Stream\TLimitStream}, a window over part of a longer stream, seeks
	 * to the end of its own window.  One that refuses that seek and still seeks from its
	 * start -- another window may, and PSR-7 lets any stream refuse -- is asked its size
	 * instead.
	 *
	 * Neither answer is taken on trust ({@see endsAt()}): the last byte before the place
	 * must be there and no byte at it, which is two reads of one byte for a source of any
	 * length.  Laid out by a size that is more than the source holds, a file has bytes
	 * after its end that no read gives, which a scrub then counts as removed and a write
	 * fails on; by one that is less, the read stops short and the write leaves out the
	 * end of the file, with nothing to say so.  Where the position at the end does not
	 * hold and the stated size does, the size is the answer.  A source of which neither
	 * holds is refused: where it does end could only be found by reading through it,
	 * which is what the reader of a whole file does and is there for.
	 *
	 * Every lazy read comes here with the source it goes on to leave bytes in, so the file
	 * that is on is {@see TSourceReader::noteSource() noted} here too.
	 * @param StreamInterface $stream The source.
	 * @throws TIOException When the source neither seeks to its end nor states a size, or
	 *   does not end at either place.
	 * @return int The position at which the source ends.
	 */
	public static function sourceEnd(StreamInterface $stream): int
	{
		TSourceReader::noteSource($stream);
		$refusal = null;
		try {
			$stream->seek(0, SEEK_END);
			$places = [$stream->tell(), null];   // and its size, asked only where the position does not hold
		} catch (\RuntimeException $e) {
			$refusal = $e;
			// It cannot be measured, and has itself said why.
			$places = [$stream->getSize() ?? throw new TIOException('imagefile_stream_failed', $e->getMessage(), $e)];
		}
		$stated = [];
		foreach ($places as $place) {
			$place ??= $stream->getSize();
			if ($place === null || in_array($place, $stated, true)) {
				continue;
			}
			if (self::endsAt($stream, $place, $refusal)) {
				return $place;
			}
			$stated[] = $place;
		}
		throw new TIOException('imagefile_source_end_unconfirmed', implode(', and at ', $stated), ...array_filter([$refusal]));
	}

	/**
	 * Tells whether a source ends at a place: its last byte before the place is there,
	 * and it gives no byte at it.  A source of no bytes ends at zero.  The source is left
	 * at the place where that is its end.
	 * @param StreamInterface $stream The source.
	 * @param int $end The place.
	 * @param ?\RuntimeException $refusal Set to what the source threw, where it refused the
	 *   seek to the place or a read there.
	 * @return bool Whether the bytes of the source stop there.
	 */
	private static function endsAt(StreamInterface $stream, int $end, ?\RuntimeException &$refusal): bool
	{
		if ($end < 0) {
			return false;
		}
		try {
			$stream->seek(max(0, $end - 1));
			return ($end === 0 || strlen(self::sourceBytes($stream, 1)) === 1) && self::sourceBytes($stream, 1) === '';
		} catch (\RuntimeException $e) {
			$refusal = $e;   // a seek or a read the source refuses: the place is not in it
			return false;
		}
	}

	/**
	 * Returns what stands for the work being done: the fiber that asks, or one object for
	 * all that is done in none.  What the library keeps while a file is gone through, to
	 * undo a change that is refused or to count what is held, it keeps for this object, so
	 * files gone through in turns in one process are no part of one another
	 * ({@see TIFF\TTIFFDocument::keepChanges()}, {@see allowsPreviewCut()}).
	 * @return object The fiber, or what the {@see setContextResolver() host} answers.
	 */
	public static function getContext(): object
	{
		return (self::$_contextResolver === null ? \Fiber::getCurrent() : (self::$_contextResolver)()) ?? self::$_noContext ??= new \stdClass();
	}

	/**
	 * Sets what tells whose work is being done ({@see getContext()}), for a host that runs
	 * several in turns by other means than PHP's own fibers, as a server of coroutines may.
	 * Set it before any file is opened, and not while one is gone through.
	 *
	 * One object is not to be used by two of them at once, whatever this answers.
	 * @param ?\Closure $resolver Answers an object that is the same one for as long as that
	 *   work goes on and no other's, or null outside of any; null for PHP's fibers.
	 */
	public static function setContextResolver(?\Closure $resolver): void
	{
		self::$_contextResolver = $resolver;
	}

	/**
	 * Returns the memory budget: the memory the library sizes its four ceilings on
	 * untrusted input to.  PHP cannot catch running out of memory, so the library refuses,
	 * with an exception, what would not fit -- and the budget is what says how much that is:
	 *
	 * - the {@see getMaxFileSize() file ceiling} is one byte of a file read whole for every
	 *   {@see BudgetBytesPerFileByte} bytes,
	 * - the {@see getMaxParts() part ceiling} is one part for every
	 *   {@see BudgetBytesPerPart} bytes, of what the bytes held have left
	 *   ({@see getPartAllowance()}),
	 * - the {@see TPNG::getMaxInflatedSize() inflation ceiling} one byte for every
	 *   {@see BudgetBytesPerInflatedByte}, and
	 * - the {@see TImageGraphics::getMaxPixels() pixel ceiling} one pixel for every
	 *   {@see BudgetBytesPerPixel}, and the
	 *   {@see TImageGraphics::getMaxDecodedPixels() ceiling on a picture a graphics library
	 *   decodes} one for every {@see BudgetBytesPerDecodedPixel}, where decoding it takes
	 *   no more than {@see getDecodingBudget() what it may}.
	 *
	 * Until one is {@see setMemoryBudget() set} the budget is {@see DefaultBudgetShare half}
	 * of what PHP's `memory_limit` leaves after the {@see BudgetReserve reserve}, read each
	 * time it is asked for, so the ceilings follow the limit the process really runs under.  A process with no memory limit has no budget:
	 * a file may then be any length, and the other three ceilings are their fixed defaults
	 * ({@see DefaultMaxParts}, {@see TPNG::MaxInflatedSize},
	 * {@see TImageGraphics::DefaultMaxPixels}).
	 *
	 * The ratios are measured peaks with room to spare, not a meter: the limit is
	 * configuration and nothing watches memory while a file is read, so the same file opens
	 * or is refused the same way whatever else the application holds.  The bytes
	 * a file is held in and the parts it is made of are paid for out of the one budget
	 * ({@see getPartAllowance()}), so a file cannot be as long as a file may be and made
	 * of as many parts as one may have: read, scrubbed and written back, a file of each
	 * format holding every part its length left room for was measured at seven eighths of
	 * the budget or under, and one that filled its metadata blocks as well at just over
	 * half.  A metadata block -- an Exif block, a Photoshop resource block, an IPTC record
	 * set, an XMP packet -- is counted the same way against its own length as it is read,
	 * and the inflation and pixel ceilings are each sized as though they had the whole
	 * budget, what they bound being held one at a time.  That is why the budget is a
	 * share of the limit and not all of it, the rest being the application's: one that
	 * needs more of the limit for itself {@see setMemoryBudget() sets a smaller budget}.
	 * @return ?int The budget in bytes, or null when there is none.
	 */
	public static function getMemoryBudget(): ?int
	{
		if (is_int(self::$_budget)) {
			return self::$_budget;
		}
		$limit = self::memoryLimit();
		return $limit === null ? null : (int) (max(0, $limit - self::BudgetReserve) * self::$_budget);
	}

	/**
	 * Sets the {@see getMemoryBudget() memory budget}, and with it every ceiling that has
	 * not been set on its own.  A ceiling given to its own setter keeps that value,
	 * whichever of the two calls came first, until the setter is handed null.
	 * @param null|int|string $budget The budget as a number of bytes, as a size in PHP's
	 *   own shorthand (`'512K'`, `'256M'`, `'1G'`), or as a share of PHP's `memory_limit`
	 *   (`'25%'`, which is no budget when the process has no limit); null restores the
	 *   default of half the limit.
	 * @throws TInvalidDataValueException When the budget is negative, over 100%, or not one
	 *   of those forms.
	 */
	public static function setMemoryBudget(null|int|string $budget): void
	{
		$value = match (true) {
			$budget === null => self::DefaultBudgetShare,
			is_int($budget) => $budget,
			default => self::parseBudget($budget),
		};
		if ($value === null || $value < 0 || (is_float($value) && $value > 1)) {
			throw new TInvalidDataValueException('imagefile_budget_invalid', $budget);
		}
		self::$_budget = $value;
	}

	/**
	 * Returns what a ceiling is under the {@see getMemoryBudget() memory budget}.
	 * @param int $bytesPerUnit The bytes of budget that allow one of what the ceiling counts;
	 *   a number under one is taken as one.
	 * @return ?int The ceiling, or null when there is no budget.
	 */
	public static function getBudgetCeiling(int $bytesPerUnit): ?int
	{
		$budget = self::getMemoryBudget();
		return $budget === null ? null : intdiv($budget, max(1, $bytesPerUnit));
	}

	/**
	 * Returns the memory that decoding one picture may take as a whole, the encoded bytes
	 * not among it: {@see DecodingBudgetShare} budgets, and no more than is left beside
	 * the encoded bytes ({@see DecodingBytesPerEncodedByte}), which are held twice while a
	 * picture is decoded -- by the file they were read into, and as they are handed to the
	 * library.  Together they have two budgets, which is the memory limit less its
	 * {@see BudgetReserve reserve} where the budget is the default half of that; under a
	 * budget set to more than half they have what the limit leaves, or the budget where
	 * that is more.
	 * @param int $encoded The length of the encoded bytes. Default none.
	 * @return ?int The memory in bytes, or null when there is no {@see getMemoryBudget() budget}.
	 */
	public static function getDecodingBudget(int $encoded = 0): ?int
	{
		$budget = self::getMemoryBudget();
		if ($budget === null) {
			return null;
		}
		$limit = self::memoryLimit();
		$room = $limit === null ? 2 * $budget : min(2 * $budget, max($budget, $limit - self::BudgetReserve));
		return (int) max(0, min(PHP_INT_MAX >> 1, self::DecodingBudgetShare * $budget, $room - self::DecodingBytesPerEncodedByte * $encoded));
	}

	/**
	 * Reads a budget written as text.
	 * @param string $text A share (`'25%'`) or a size (`'256M'`).
	 * @return null|float|int The share as a fraction, the size in bytes, or null when the
	 *   text is neither.
	 */
	private static function parseBudget(string $text): null|float|int
	{
		if (preg_match('/^[\x09-\x0D\x20]*(\d+(?:\.\d+)?)[\x09-\x0D\x20]*%[\x09-\x0D\x20]*$/', $text, $match) === 1) {
			return (float) $match[1] / 100;
		}
		return self::parseSize($text);
	}

	/**
	 * Reads a size in the shorthand PHP's own settings use: a whole number of bytes,
	 * optionally followed by `K`, `M` or `G` for the powers of 1024.
	 * @param string $text The size.
	 * @return ?int The bytes, or null when the text is not a size -- which is what `-1`,
	 *   PHP's way of stating no limit, reads as.
	 */
	private static function parseSize(string $text): ?int
	{
		if (preg_match('/^[\x09-\x0D\x20]*(\d+)[\x09-\x0D\x20]*([KMG]?)[\x09-\x0D\x20]*$/i', $text, $match) !== 1) {
			return null;
		}
		$unit = 1 << ['' => 0, 'K' => 10, 'M' => 20, 'G' => 30][strtoupper($match[2])];
		// More than an integer holds is simply as much as one holds.
		return min((int) $match[1], intdiv(PHP_INT_MAX, $unit)) * $unit;
	}

	/**
	 * Returns PHP's `memory_limit`, parsed once for each value the setting takes, and by
	 * PHP's own reading of it: a sign, hexadecimal, octal and binary numbers and a fraction
	 * are all spellings PHP runs under, and a reading of its own that took any of them for
	 * no limit left this library with no ceiling in a process that had one.
	 * @return ?int The limit in bytes, or null when the process has none, which is `-1`
	 *   and nothing else: a setting PHP makes nothing of is a limit of nothing, so that
	 *   what is not understood refuses files instead of allowing every one.
	 */
	private static function memoryLimit(): ?int
	{
		$text = (string) ini_get('memory_limit');
		if ($text !== self::$_limitText) {
			self::$_limitText = $text;
			// Silenced: what PHP reads with a second thought it reads with a warning.
			$bytes = @ini_parse_quantity($text);
			self::$_limitBytes = $bytes === -1 ? null : max(0, $bytes);
		}
		return self::$_limitBytes;
	}

	/**
	 * Returns how many parts data may hold that is held at a given length.
	 *
	 * Under the {@see getMemoryBudget() memory budget} the bytes and the parts are paid
	 * for out of the one budget: {@see BudgetBytesPerFileByte} bytes of it for every byte
	 * held and {@see BudgetBytesPerPart} for every part, so that what a file is allowed
	 * to cost is the budget and not a multiple of it.  A file of ordinary parts gives up
	 * almost nothing for them -- a hundred parts are the room of fifty kilobytes of
	 * file -- while one as long as the {@see getMaxFileSize() file ceiling} has nothing
	 * left to make small parts of.  A file ceiling {@see setMaxFileSize() set} on its own
	 * takes the bytes out of that reckoning, the caller having answered for them.
	 *
	 * A part ceiling that is not the budget's -- one {@see setMaxParts() set} on its own,
	 * or the {@see DefaultMaxParts default} of a process with no memory limit -- is what
	 * the caller or nothing at all stands behind, and allows one part more for every
	 * {@see BytesPerExtraPart} bytes of the length, so that a long file of ordinary parts
	 * is not refused for being long.
	 * @param int $bytes The bytes held that the parts are counted in: the length of a
	 *   file or a block read whole, or what a lazy reader holds of one; zero when unknown.
	 * @param ?int $length The length of the source, where a lazy reader holds less than
	 *   all of it: what a ceiling that is not the budget's counts by.  Null for the bytes held.
	 * @return int The parts allowed.
	 */
	public static function getPartAllowance(int $bytes = 0, ?int $length = null): int
	{
		// A length under zero is no length: taken as none, it cannot carry the sums below
		// past what an integer holds.
		$bytes = max(0, $bytes);
		$length = $length === null ? null : max(0, $length);
		$budget = self::$_maxParts === null ? self::getMemoryBudget() : null;
		if ($budget === null) {
			// Added without overflow: a ceiling set to the largest integer, which is how a
			// caller says there is none, plus the allowance for the length is no integer.
			$extra = intdiv($length ?? $bytes, self::BytesPerExtraPart);
			$ceiling = self::getMaxParts();
			return $ceiling > PHP_INT_MAX - $extra ? PHP_INT_MAX : $ceiling + $extra;
		}
		if (self::$_maxFileSize !== null) {
			$bytes = 0;
		}
		// Compared by division, so that a length no budget could pay for cannot overflow.
		$paid = intdiv($budget, self::BudgetBytesPerFileByte);
		return $bytes >= $paid ? 0 : intdiv($budget - $bytes * self::BudgetBytesPerFileByte, self::BudgetBytesPerPart);
	}

	/**
	 * Indicates whether a count of parts is within the {@see getPartAllowance() allowance}
	 * of data held at a length.  The metadata parsers ask this rather than
	 * {@see assertPartCount()}, because metadata over the ceiling reads as absent instead
	 * of refusing the file.
	 * @param int $count The parts counted so far.
	 * @param int $bytes The bytes held that they were counted in; zero when unknown.
	 * @param ?int $length The length of the source of a lazy read; null for the bytes held.
	 * @return bool Whether the count is allowed.
	 */
	public static function allowsPartCount(int $count, int $bytes = 0, ?int $length = null): bool
	{
		return $count <= self::getPartAllowance($bytes, $length);
	}

	/**
	 * Indicates whether the {@see getMemoryBudget() memory budget} has room for what it
	 * costs to open part of the data held, beside the bytes it is held in.  It is the
	 * reckoning of {@see getPartAllowance()} for a cost that is not a count of parts: what
	 * a carrier takes that grows as it is read, as an XMP packet in another encoding does
	 * when it is rewritten as UTF-8.  {@see BudgetBytesPerFileByte} bytes of the budget
	 * are paid for every byte held and the cost out of what is left, so that the two are
	 * never the budget each.  A carrier asks this before it makes anything, and reads as
	 * absent where the answer is no.
	 *
	 * A process with no memory limit has no budget, and nothing is refused.  A file
	 * ceiling {@see setMaxFileSize() set} on its own takes the bytes held out of the
	 * reckoning, as it does for the parts: the caller has answered for them, and the cost
	 * alone is held to the budget.
	 * @param int $cost The bytes of the budget the opening takes.
	 * @param int $bytes The bytes held that it is opened out of; zero when unknown.
	 * @return bool Whether there is room.
	 */
	public static function allowsCost(int $cost, int $bytes = 0): bool
	{
		$budget = self::getMemoryBudget();
		if ($budget === null) {
			return true;
		}
		if (self::$_maxFileSize !== null) {
			$bytes = 0;
		}
		// Compared by division, so that a length no budget could pay for cannot overflow.
		return $bytes <= intdiv($budget, self::BudgetBytesPerFileByte) && $cost <= $budget - $bytes * self::BudgetBytesPerFileByte;
	}

	/**
	 * The key under which {@see findPreviewMetadata()} reports a preview it found
	 * something of its own in and cannot take it out of within the memory budget, and
	 * under which a carrier reports a preview it has no room to read to go through (the
	 * base64 of an XMP thumbnail): one that is not a category, since the preview is
	 * reported whole.  Beside its count and bytes it states the categories of what it
	 * holds ({@see TPrivacyCategory::UnreadCarrier}, {@see TPrivacyCategory::UnknownBlock}, both for
	 * one not read), and is reported under each and removed whole by a scrub of any: taken
	 * out whole, it is taken out by the category asked for, and a scrub that left it would
	 * find it again once the file it lies in had shrunk enough to make it again.
	 */
	public const PreviewNotCut = 0;

	/**
	 * @var int The bytes of the {@see getMemoryBudget() memory budget} that pay for one
	 *   byte of a preview made again without what it holds of its own
	 *   ({@see allowsPreviewCut()}): the preview made, and the one it replaces held until
	 *   it is.
	 */
	public const BudgetBytesPerCutByte = 2;

	/**
	 * What a function that removes what a container does not read ({@see findUnreadData()})
	 * answers where what it was to remove went with something removed before it, so that
	 * it is counted once.  Any other answer, nothing included, counts a removal: a remover
	 * written as an arrow function answers whatever the call it makes does.
	 */
	protected const RemovedAlready = "\0removed already";

	/**
	 * Finds what a preview holds of its own: a JPEG a carrier keeps as a picture of the
	 * file -- the object preview of an IPTC record set, the thumbnail of a Photoshop
	 * block, of an Exif block, of a JFXX segment or of an XMP packet -- is a JPEG like any
	 * other, and can hold an Exif block with a place in it, a comment, a packet.  Nothing
	 * here reads them, so a scrub by category cannot clean them: each carrier reports them
	 * under {@see TPrivacyCategory::UnreadCarrier} as a preview holding metadata, and removes them
	 * from the preview, which stays, when that is asked for.  The application segments
	 * and comments before the scan are found, but for those that are the picture's, which
	 * are held to the rules of the file's own segments without the preview being opened:
	 * what a JPEG keeps as its own in a scrub ({@see TJPEG::isPictureSegment()}: Adobe's,
	 * which says how the colors are stored, and the boxes of JPEG XT), the JFIF header --
	 * a second is a copy no reader reads, and found -- the ICC profile, found where its
	 * segments together do not read as a profile, and Photoshop's `Adobe_CM` segment,
	 * which is its thumbnails' own.  What a segment of the picture holds past the length
	 * its definition gives it ({@see TJPEG::definedLength()}; a JFIF header's fourteen bytes
	 * and its thumbnail, `Adobe_CM`'s ten) is found as well, under
	 * {@see TPrivacyCategory::UnknownBlock}, and is cut where the segment then states its new length.
	 * Two kinds of segment that hold something go whole under the same flag, as in the file
	 * itself: a header that ends before what it states ({@see TJPEG::endsEarly()}), all of
	 * which was the header's by its definition, and one under a marker no picture is made
	 * of ({@see TJPEG::isPictureMarker()}; the two of JPEG-LS are a picture's where every
	 * frame is one of it).  A text in either stayed with nothing said of it.  No reader
	 * tried showed a preview with a frame header cut short, so none waits on one.
	 * The walk takes a step for each segment and ends at the first scan, or at what is no
	 * segment: what follows the end of the picture is no concern of it, and a camera's
	 * zeros after a thumbnail stay.  Nothing is kept for a segment: what is found is
	 * counted by its kind, and a cut walks the preview again
	 * ({@see stripPreviewMetadata()}), so the memory a walk takes does not grow with the
	 * number of segments, which a preview of tiny ones makes as large as its length.
	 *
	 * Taking them out makes the preview again, and a preview can be as long as the file.
	 * Where the {@see getMemoryBudget() memory budget} has no room for that beside what
	 * the files being gone through hold ({@see allowsPreviewCut()}), what was found is
	 * not taken out: the preview is reported whole under {@see PreviewNotCut}, with the
	 * categories of what it holds, and removed whole when any of them is asked for.
	 * @param string $jpeg The bytes the preview lies in.
	 * @param int $types The {@see TPrivacyCategory} flags asked for: what neither of the two is
	 *   not looked for.
	 * @param int $from Where in them the preview begins: the bytes before it are another
	 *   structure's, a header that is not the preview's own.
	 * @return array<int, array{0: int, 1: int, 2?: int}> By the category, how many were
	 *   found and their bytes, or the preview under {@see PreviewNotCut}, its length and the
	 *   categories of what it holds, where any of them is asked for; none for bytes that
	 *   are not a JPEG.
	 */
	public static function findPreviewMetadata(string $jpeg, int $types = TPrivacyCategory::UnreadCarrier | TPrivacyCategory::UnknownBlock, int $from = 0): array
	{
		$found = static::walkPreview($jpeg, $types, null, $from)[0];
		// Whether it is made again is judged by all it holds of its own, whichever of the
		// two is asked for, so that what a report says goes is what a scrub removes.
		$both = TPrivacyCategory::UnreadCarrier | TPrivacyCategory::UnknownBlock;
		$all = ($types & $both) === $both ? $found : static::walkPreview($jpeg, $both, null, $from)[0];
		if ($all === [] || static::allowsPreviewCut(strlen($jpeg) - $from)) {
			return $found;
		}
		$kinds = 0;
		foreach (array_keys($all) as $category) {
			$kinds |= $category;
		}
		return ($types & $kinds) ? [self::PreviewNotCut => [1, strlen($jpeg) - $from, $kinds]] : [];
	}

	/**
	 * Indicates whether the {@see getMemoryBudget() memory budget} has room to make a
	 * preview again without what it holds of its own: {@see BudgetBytesPerCutByte} for
	 * each of its bytes, beside the bytes the files being gone through hold, or beside
	 * the preview where it is longer ({@see allowsCost()}).
	 * @param int $length The length of the preview.
	 * @return bool Whether there is room.
	 */
	public static function allowsPreviewCut(int $length): bool
	{
		return self::allowsCost(static::BudgetBytesPerCutByte * $length, max(array_sum(self::$_heldInPass[self::getContext()] ?? []), $length));
	}

	/**
	 * Removes from a preview what {@see findPreviewMetadata()} finds in it: a segment
	 * whole, and a tail with the segment then stating its new length.  It is made again as
	 * one string, with the bytes before it as they were.
	 * @param string $jpeg The bytes the preview lies in.
	 * @param int $types The {@see TPrivacyCategory} flags asked for.
	 * @param int $from Where in them the preview begins.
	 * @return string The bytes without it.
	 */
	public static function stripPreviewMetadata(string $jpeg, int $types = TPrivacyCategory::UnreadCarrier | TPrivacyCategory::UnknownBlock, int $from = 0): string
	{
		[$found, $profileGoes] = static::walkPreview($jpeg, $types, null, $from);
		return $found === [] ? $jpeg : static::walkPreview($jpeg, $types, $profileGoes, $from)[2];
	}

	/**
	 * Walks the segments of a preview, to find what it holds of its own or to write it
	 * without that ({@see findPreviewMetadata()}).  Only counts are kept as it goes, and
	 * the parts of the color profile, joined by the place each segment states among them:
	 * at most 256 strings, together no longer than the preview.
	 * @param string $jpeg The bytes of the preview.
	 * @param int $types The {@see TPrivacyCategory} flags asked for.
	 * @param ?bool $profileGoes Null to find; otherwise to write the preview without what
	 *   is found, its color-profile segments with it where this is true.
	 * @param int $from Where in the bytes the preview begins.
	 * @return array{0: array<int, array{0: int, 1: int}>, 1: bool, 2: string} What was
	 *   found, by the category; whether the color-profile segments are among it; and the
	 *   bytes written without it, when that was asked for.
	 */
	protected static function walkPreview(string $jpeg, int $types, ?bool $profileGoes, int $from): array
	{
		if (($types & (TPrivacyCategory::UnreadCarrier | TPrivacyCategory::UnknownBlock)) === 0 || strlen($jpeg) < $from + 2 || substr_compare($jpeg, "\xFF\xD8", $from, 2) !== 0) {
			return [[], false, $jpeg];
		}
		$found = [];
		$profile = [0, 0];
		$parts = [];
		$readable = true;
		$jfif = false;
		$lossless = null;   // whether the preview is JPEG-LS, asked where a marker of it is met
		$written = '';
		$done = 0;
		$length = strlen($jpeg);
		for ($at = $from + 2; $at + 4 <= $length && $jpeg[$at] === "\xFF";) {
			$marker = ord($jpeg[$at + 1]);
			if ($marker === 0xFF) {
				$at++;   // fill before a marker
				continue;
			}
			$size = unpack('n', $jpeg, $at + 2)[1];
			if (($marker >= 0xD0 && $marker <= 0xDA) || $marker === 0x01 || $size < 2 || $at + 2 + $size > $length) {
				break;
			}
			$payload = substr($jpeg, $at + 4, $size - 2);
			$defined = null;
			$goes = false;
			$whole = false;
			if ($marker === 0xE0 && str_starts_with($payload, "JFIF\0")) {
				// Fourteen bytes, then the thumbnail of the width and height the last two
				// state.  A second is a copy no reader reads, and one too short to state them
				// is no header: neither is the picture's.
				$goes = $jfif || $size < 16;
				$defined = $goes ? null : 14 + 3 * ord($payload[12]) * ord($payload[13]);
				$jfif = $jfif || !$goes;
			} elseif ($marker === 0xE2 && str_starts_with($payload, "ICC_PROFILE\0")) {
				$profile = [$profile[0] + 1, $profile[1] + 2 + $size];
				if ($profileGoes === null && $size >= 16) {
					$parts[ord($payload[12])] ??= '';
					$parts[ord($payload[12])] .= substr($payload, 14);
				}
				$readable = $readable && $size >= 16;
				$goes = (bool) $profileGoes;
			} elseif ($marker === 0xED && str_starts_with($payload, 'Adobe_CM')) {
				$defined = 10;   // its name and one number, as Photoshop writes it
			} elseif ($marker === 0xFE || ($marker >= 0xE0 && $marker <= 0xEF)) {
				$goes = !static::JpegClass::isPictureSegment($marker, $payload);
				$defined = $goes ? null : static::JpegClass::definedLength($marker, $payload);
			} else {
				$defined = $marker === 0xDC ? 2 : static::JpegClass::definedLength($marker, $payload);   // a number of lines
				$short = $size - 2 < (int) $defined;
				$whole = match (true) {
					$marker === 0xF7, $marker === 0xF8 => !($lossless ??= self::isJpegLsPreview($jpeg, $from)) || $short,
					$defined === null => !static::JpegClass::isPictureMarker($marker, $size - 2),
					default => $short && static::JpegClass::endsEarly($marker, $size - 2, $payload),
				} && trim($payload, "\0") !== '';
			}
			$tail = $defined !== null && $defined < $size - 2 ? $size - 2 - $defined : 0;
			if ($goes && ($types & TPrivacyCategory::UnreadCarrier)) {
				if (!($marker === 0xE2 && str_starts_with($payload, "ICC_PROFILE\0"))) {
					$found[TPrivacyCategory::UnreadCarrier] = [($found[TPrivacyCategory::UnreadCarrier][0] ?? 0) + 1, ($found[TPrivacyCategory::UnreadCarrier][1] ?? 0) + 2 + $size];
				}
				if ($profileGoes !== null) {
					$written .= substr($jpeg, $done, $at - $done);
					$done = $at + 2 + $size;
				}
			} elseif (($tail > 0 || $whole) && ($types & TPrivacyCategory::UnknownBlock)) {
				$found[TPrivacyCategory::UnknownBlock] = [($found[TPrivacyCategory::UnknownBlock][0] ?? 0) + 1, ($found[TPrivacyCategory::UnknownBlock][1] ?? 0) + ($whole ? 2 + $size : $tail)];
				if ($profileGoes !== null) {
					$written .= substr($jpeg, $done, $at - $done);
					if (!$whole) {
						$written .= substr($jpeg, $at, 2) . pack('n', $defined + 2);
						$written .= substr($payload, 0, (int) $defined);
					}
					$done = $at + 2 + $size;
				}
			}
			$at += 2 + $size;
		}
		if ($profileGoes === null && $profile[0] > 0 && ($types & TPrivacyCategory::UnreadCarrier)) {
			ksort($parts);
			$profileGoes = !$readable || static::IccClass::parse(implode('', $parts)) === null;
		}
		if ($profileGoes) {
			$found[TPrivacyCategory::UnreadCarrier] = [($found[TPrivacyCategory::UnreadCarrier][0] ?? 0) + $profile[0], ($found[TPrivacyCategory::UnreadCarrier][1] ?? 0) + $profile[1]];
		}
		ksort($found);
		if ($profileGoes !== null) {
			$written .= substr($jpeg, $done);   // onto the string made, which is not copied again
		}
		return [$found, (bool) $profileGoes, $written];
	}

	/**
	 * Tells whether a preview is coded in JPEG-LS, as {@see TJPEG::getIsJpegLs()} tells it
	 * of a file: every frame header before its first scan is one of JPEG-LS.
	 * @param string $jpeg The bytes the preview lies in.
	 * @param int $from Where in them the preview begins.
	 * @return bool Whether it is.
	 */
	private static function isJpegLsPreview(string $jpeg, int $from): bool
	{
		$lossless = false;
		$length = strlen($jpeg);
		for ($at = $from + 2; $at + 4 <= $length && $jpeg[$at] === "\xFF";) {
			$marker = ord($jpeg[$at + 1]);
			if ($marker >= 0xD0 && $marker <= 0xDA) {
				break;
			}
			if (static::JpegClass::isStartOfFrameMarker($marker)) {
				return false;
			}
			$lossless = $lossless || $marker === 0xF7;
			$at += $marker === 0xFF ? 1 : 2 + max(2, unpack('n', $jpeg, $at + 2)[1]);   // fill before a marker, or a segment
		}
		return $lossless;
	}

	/**
	 * Removes from a preview what was found in it, and counts each kind of find once.
	 * @param string $jpeg The bytes of the preview.
	 * @param array<int, array{0: int, 1: int}> $found What
	 *   {@see findPreviewMetadata()} found, by the category.
	 * @param int $types The {@see TPrivacyCategory} flags asked for.
	 * @param int $removed The count of removals, to which each kind found adds one.
	 * @param int $from Where in the bytes the preview begins.
	 * @return string The bytes without it.
	 */
	public static function cleanPreviewMetadata(string $jpeg, array $found, int $types, int &$removed, int $from = 0): string
	{
		$removed += count($found);
		return static::stripPreviewMetadata($jpeg, $types, $from);
	}

	/**
	 * Adds up what was found in several previews, kind by kind.
	 * @param array<int|string, array<int, array{0: int, 1: int, 2?: int}>> $found What
	 *   {@see findPreviewMetadata()} found in each.
	 * @return array<int, array{0: int, 1: int, 2?: int}> By the category, how many and
	 *   their bytes, and for previews not cut the categories of what they hold together.
	 */
	public static function addPreviewFindings(array $found): array
	{
		$sum = [];
		foreach ($found as $kinds) {
			foreach ($kinds as $category => $kind) {
				$sum[$category] = [($sum[$category][0] ?? 0) + $kind[0], ($sum[$category][1] ?? 0) + $kind[1]] + (isset($kind[2]) ? [2 => ($sum[$category][2] ?? 0) | $kind[2]] : []);
			}
		}
		ksort($sum);
		return $sum;
	}

	/**
	 * Names and describes what previews hold, one entry for each kind, as a report of
	 * unread data does.
	 * @param array<int, array{0: int, 1: int, 2?: int}> $found What was found, by the
	 *   category ({@see findPreviewMetadata()}, {@see addPreviewFindings()}).
	 * @param string $name What the carrier calls the preview.
	 * @param string $what What the preview is, in a sentence.
	 * @return array<string, array{0: int, 1: string}> By name, the category and the
	 *   description; previews not cut are one entry under each category of what they hold.
	 */
	public static function describePreviewFindings(array $found, string $name, string $what): array
	{
		$described = [];
		if (isset($found[self::PreviewNotCut])) {
			[$count, $bytes, $kinds] = $found[self::PreviewNotCut] + [2 => TPrivacyCategory::UnreadCarrier | TPrivacyCategory::UnknownBlock];
			$held = [];
			$where = [];
			if ($kinds & TPrivacyCategory::UnreadCarrier) {
				$held[] = 'segments of its own -- an Exif block, a packet, a comment --';
				$where[] = 'unread carriers';
			}
			if ($kinds & TPrivacyCategory::UnknownBlock) {
				$held[] = 'bytes past the length a segment is defined to have';
				$where[] = 'unknown blocks';
			}
			$described["$name not cut"] = [$kinds, sprintf('%d preview%s, %d bytes: %s may hold %s, which the memory budget has no room to go through or take out, and is removed whole where %s are', $count, $count === 1 ? '' : 's', $bytes, $what, implode(' and ', $held), implode(' or ', $where))];
		}
		if (isset($found[TPrivacyCategory::UnreadCarrier])) {
			$described["$name holding metadata"] = [TPrivacyCategory::UnreadCarrier, static::describePreviewMetadata($found[TPrivacyCategory::UnreadCarrier], $what)];
		}
		if (isset($found[TPrivacyCategory::UnknownBlock])) {
			[$count, $bytes] = $found[TPrivacyCategory::UnknownBlock];
			$described["$name holding bytes past the end of a segment"] = [TPrivacyCategory::UnknownBlock, sprintf('%d segment%s, %d bytes: what a segment of %s holds past the length its definition gives it, where no reader looks, or a segment that is no picture\'s or ends before what it states', $count, $count === 1 ? '' : 's', $bytes, $what)];
		}
		return $described;
	}

	/**
	 * Reports what previews hold, as {@see getUnreadData()} does.
	 * @param array<int, array{0: int, 1: int}> $found What was found, by the category.
	 * @param string $name What the carrier calls the preview.
	 * @param string $what What the preview is, in a sentence.
	 * @return array<string, string> The descriptions, by name.
	 */
	public static function reportPreviewMetadata(array $found, string $name, string $what): array
	{
		return array_map(fn (array $kind): string => $kind[1], static::describePreviewFindings($found, $name, $what));
	}

	/**
	 * Describes the metadata a preview holds, as a report of unread data names it.
	 * @param array{0: int, 1: int} $segments How many segments were found, and their bytes.
	 * @param string $what What the preview is.
	 * @return string The description.
	 */
	public static function describePreviewMetadata(array $segments, string $what): string
	{
		[$count, $bytes] = $segments;
		return sprintf('%d segment%s, %d bytes: %s is a JPEG with segments of its own -- an Exif block, a packet, a comment -- which are not read', $count, $count === 1 ? '' : 's', $bytes, $what);
	}

	/**
	 * Refuses a structure holding more parts than the {@see getPartAllowance() allowance}
	 * of data held at its length.  A parser calls this as it counts, before it records
	 * the part.
	 * @param int $count The parts counted so far, this one included.
	 * @param int $bytes The bytes held that they were counted in; zero when unknown.
	 * @param ?int $length The length of the source of a lazy read; null for the bytes held.
	 * @throws TIOException When the structure is over the allowance.
	 */
	public static function assertPartCount(int $count, int $bytes = 0, ?int $length = null): void
	{
		$allowed = self::getPartAllowance($bytes, $length);
		if ($count <= $allowed) {
			return;
		}
		// Where the bytes held have taken the whole of the budget, that is what to say: "more
		// than the 0 parts" names a ceiling the caller has not met.
		if ($allowed === 0 && self::getPartAllowance(0, $length) > 0) {
			throw new TIOException('imagefile_no_room_for_parts', $bytes);
		}
		throw new TIOException('imagefile_too_many_parts', $allowed);
	}

	/**
	 * Creates a reader from a raw byte string.  Called on this class, the format is told
	 * from the bytes and the container that reads it is returned.
	 * @param string $bytes The image bytes.
	 * @throws TIOException When the bytes are longer than the
	 *   {@see getMaxFileSize() file ceiling}, or are in no format this library reads.
	 * @return static The parsed image reader.
	 */
	public static function fromString(string $bytes): self
	{
		self::assertFileSize(strlen($bytes));
		if ((new \ReflectionClass(static::class))->isAbstract()) {
			// Called on the abstract base, or an abstract subclass naming its own containers:
			// detect the container from the bytes and open it.
			$container = static::detect($bytes);
			/** @var static $image (a detected container is-a TImageFile, which static is here) */
			$image = $container::fromString($bytes);
			return $image;
		}
		$image = Prado::createComponent(static::class);
		$image->load($bytes);
		return $image;
	}

	/**
	 * Resolves the container class for an image from its leading bytes.
	 * @param string $bytes The image bytes.
	 * @throws TIOException When the bytes are not a recognized format.
	 * @return class-string<TImageFile> The matching container class.
	 */
	protected static function detect(string $bytes): string
	{
		return match (true) {
			static::JpegClass::isJPEG($bytes) => static::JpegClass,
			static::PngClass::isPNG($bytes) => static::PngClass,
			static::GifClass::isGIF($bytes) => static::GifClass,
			static::WebPClass::isWebP($bytes) => static::WebPClass,
			static::AviClass::isAVI($bytes) => static::AviClass,
			static::JxlClass::isJXL($bytes) => static::JxlClass,
			static::BmffClass::isBMFF($bytes) => static::BmffClass,
			static::TiffClass::isTIFF($bytes) => static::TiffClass,
			default => throw new TIOException('imagefile_format_unrecognized'),
		};
	}

	/**
	 * Creates a reader from a PSR-7 stream or stream resource, reading it in full
	 * (a seekable stream is rewound first).
	 * @param mixed $stream The image {@see StreamInterface} or PHP stream resource.
	 * @throws TIOException When the stream is longer than the
	 *   {@see getMaxFileSize() file ceiling}, or is in no format this library reads.
	 * @return static The parsed image reader.
	 */
	public static function fromStream(mixed $stream): self
	{
		return static::guardStream(static function () use ($stream): self {
			if (static::isStreamResource($stream)) {
				$stream = TStream::fromResource($stream, false);
			}
			if ($stream instanceof StreamInterface && $stream->isSeekable()) {
				$stream->seek(0);
			}
			return static::fromString(static::fileBytes($stream));
		});
	}

	/**
	 * Creates a reader from a file path.  The path names a file of this machine: a plain
	 * path or a `file://` URL.  One that names a stream wrapper -- `php://`, `data:`,
	 * `phar://`, `http://` and the rest -- is refused, so a name that comes from elsewhere
	 * reads no more than a file; a caller who means a stream opens it and hands it to
	 * {@see fromStream()}.
	 * @param string $path The file path.
	 * @throws TIOException When the file cannot be read, the path names a stream wrapper,
	 *   the file is longer than the {@see getMaxFileSize() file ceiling}, or it is in no
	 *   format this library reads.
	 * @return static The parsed image reader.
	 */
	public static function fromFile(string $path): self
	{
		return static::fromString(static::readFile($path));
	}

	/**
	 * Stores the bytes and parses the container.
	 * @param string $bytes The image bytes.
	 */
	protected function load(string $bytes): void
	{
		$this->setBytesDirect($bytes);
		$this->parse();
	}

	//
	// ─── Protected raw accessors (self-encapsulation for subclasses) ─────────
	//

	/** @return string The raw image bytes. */
	protected function getBytesDirect(): string
	{
		return $this->_bytes;
	}

	/** @param string $value The raw image bytes. */
	protected function setBytesDirect(string $value): void
	{
		$this->_bytes = $value;
	}

	/** @return ?int The raw pixel width. */
	protected function getWidthDirect(): ?int
	{
		return $this->_width;
	}

	/** @param ?int $value The raw pixel width. */
	protected function setWidthDirect(?int $value): void
	{
		$this->_width = $value;
	}

	/** @return ?int The raw pixel height. */
	protected function getHeightDirect(): ?int
	{
		return $this->_height;
	}

	/** @param ?int $value The raw pixel height. */
	protected function setHeightDirect(?int $value): void
	{
		$this->_height = $value;
	}

	/** @return ?TIPTC The raw IPTC record set. */
	protected function getIptcDirect(): ?TIPTC
	{
		return $this->_iptc;
	}

	/** @param ?TIPTC $value The raw IPTC record set. */
	protected function setIptcDirect(?TIPTC $value): void
	{
		$this->_iptc = $value;
	}

	/** @return ?string The raw ICC profile. */
	protected function getICCProfileDirect(): ?string
	{
		return $this->_iccProfile;
	}

	/** @param ?string $value The raw ICC profile. */
	protected function setICCProfileDirect(?string $value): void
	{
		$this->_iccProfile = $value;
	}

	/**
	 * Makes a copy of a file a file of its own: what it holds that can be changed -- each
	 * carrier, chunk and box -- is copied with it, by this class and by the container that
	 * holds it, so that a change to either leaves the other as it was.  Shared, a copy that
	 * was scrubbed took the metadata out of the file it was copied from.  Bytes are not held
	 * twice, PHP copying a string only once one of the two is changed, and a source that a
	 * lazy read left data in is not copied: both read from it.
	 */
	public function __clone()
	{
		parent::__clone();
		$this->_iptc = $this->_iptc === null ? null : clone $this->_iptc;
		$this->_packet = [null, null, null];
	}

	/**
	 * Tells whether the IPTC record set {@see getIPTC()} answers with lies in the Photoshop
	 * block and in no place of its own, so that what a scrub takes out of the block it has
	 * taken out of the set.
	 * @return bool Whether it does; false for a container that reads the set out of the block
	 *   each time it is asked, which finds it clean.
	 */
	protected function isIptcInBlock(): bool
	{
		return false;
	}

	/**
	 * Returns what puts the container's own state back as it is now, for a container
	 * that undoes a change refused part of the way through.  The IPTC record set is kept
	 * as a copy, since a scrub cleans the set it holds in place.
	 * @return \Closure What puts it back.
	 */
	protected function keptState(): \Closure
	{
		$state = get_object_vars($this);
		$state['_iptc'] = $this->_iptc === null ? null : clone $this->_iptc;
		return function () use ($state): void {
			foreach ($state as $name => $value) {
				$this->$name = $value;
			}
		};
	}

	/**
	 * Walks the container to populate dimensions and metadata.
	 */
	abstract protected function parse(): void;

	/**
	 * Rebuilds the file bytes from the parsed structure, reflecting any edits.
	 * @return string The composed image bytes.
	 */
	abstract protected function compose(): string;

	/**
	 * Returns the format name (e.g. 'JPEG', 'PNG', 'WebP').
	 * @return string The format name.
	 */
	abstract public function getFormat(): string;

	/**
	 * Returns the rebuilt image bytes, reflecting any metadata or structural edits.
	 * @throws TIOException When the file was opened lazily and left more in its source
	 *   than the {@see getMaxFileSize() file ceiling} lets be read whole, or what it left
	 *   there can no longer be read from it: the source was closed, or ends before the
	 *   file does.
	 * @return string The composed image bytes.
	 */
	public function toBinary(): string
	{
		return $this->composeWhole();
	}

	/**
	 * Returns the rebuilt image bytes.
	 * @return string The composed image bytes.
	 */
	public function __toString(): string
	{
		return $this->composeWhole();
	}

	/**
	 * Tells how many bytes of the file a lazy read left in its source.  Composing the file
	 * reads them all, so they count against the {@see getMaxFileSize() file ceiling} then
	 * as a file read whole does; a container with a lazy reader answers for its own.
	 * @return int The bytes left in the source: none for a file that was read whole.
	 */
	protected function getDeferredSize(): int
	{
		return 0;
	}

	/**
	 * Notes the stream a lazy read left parts of the file in, which {@see streamTo()} then
	 * refuses as its target ({@see TStreamIOTrait::assertNotSource()}).
	 * @param mixed $source The stream the file was read from.
	 */
	protected function setSource(mixed $source): void
	{
		$this->_source = $source;
	}

	/**
	 * Returns the stream a lazy read left parts of the file in.
	 * @return mixed The stream, or null for a file that was read whole.
	 */
	protected function getSource(): mixed
	{
		return $this->_source;
	}

	/**
	 * Tells how many bytes of the file are held: all of it for a file that was read
	 * whole, which is what a carrier is opened beside and so what the
	 * {@see allowsCost() cost} of opening one is reckoned with.  A file that was opened
	 * lazily holds none of it here, and a carrier of such a file is reckoned beside its
	 * own length alone.
	 * @return int The bytes held.
	 */
	protected function getHeldSize(): int
	{
		return strlen($this->_bytes);
	}

	/**
	 * Composes the file as one string, refusing first what a lazy read left in its source
	 * when that is more than may be read whole: {@see streamTo()} and {@see save()} write
	 * such a file without holding it, and nothing that returns a string can.
	 * @throws TIOException When the file was opened lazily and what it left
	 *   in its source is over the file ceiling.
	 * @return string The composed image bytes.
	 */
	protected function composeWhole(): string
	{
		$deferred = $this->getDeferredSize();
		$ceiling = self::getMaxFileSize();
		if ($ceiling !== null && $deferred > $ceiling) {
			throw new TIOException('imagefile_lazy_too_long', $deferred, $ceiling);
		}
		return $this->compose();
	}

	/**
	 * Returns the rebuilt image as an in-memory stream.
	 * @throws TIOException When the file was opened lazily and left more in its source
	 *   than the {@see getMaxFileSize() file ceiling} lets be read whole, what it left
	 *   there can no longer be read from it, or the stream does not take every byte.
	 * @return StreamInterface The composed image as a stream.
	 */
	public function toStream(): StreamInterface
	{
		return static::streamOf($this->composeWhole());
	}

	/**
	 * Writes the rebuilt image to a target, streaming any large payload in bounded memory
	 * where the container parsed lazily (its payloads kept as deferred ranges, via
	 * `fromStreamLazy()`), so a file too large to hold can still be rewritten around a
	 * metadata edit; a fully loaded container writes the same bytes {@see toBinary()} would.
	 *
	 * The target of a file opened lazily is not the stream it was opened from, nor another
	 * handle on the same file: the picture data is copied from there as the file is
	 * written, and is refused before a byte is written
	 * ({@see TStreamIOTrait::assertNotSource()}).  {@see save()} over the same file writes
	 * beside it and renames.
	 * @param mixed $target A writable {@see StreamInterface} or PHP stream resource.
	 * @throws TInvalidDataTypeException When the target is neither.
	 * @throws TInvalidDataValueException When the target is the source a lazy read left
	 *   parts of the file in.
	 * @throws TIOException When the target stops accepting bytes, or what a lazy read
	 *   left in its source can no longer be read from it.
	 * @return int The number of bytes written.
	 */
	abstract public function streamTo(mixed $target): int;

	/**
	 * Writes the rebuilt image to a file.  An existing file is replaced whole or left as
	 * it was -- see {@see writeFile()} -- so saving over the file that was read cannot
	 * leave half of one behind, and where it cannot be replaced that way the save throws
	 * rather than write over it in place.  A file opened lazily is written as
	 * {@see streamTo()} writes it, in bounded memory, and may be saved over the file it was
	 * read from where the system lets an open file be replaced.  A path that names a stream
	 * wrapper (`php://`, `phar://`, any other but `file://`) is refused, since there is no
	 * file there to replace whole: a caller who means the stream opens it and hands the
	 * handle to {@see writeTo()} or {@see streamTo()}.
	 * @param string $path The destination file path.
	 * @throws TIOException When the file cannot be written or replaced, or the path names
	 *   a stream wrapper.
	 * @return int The number of bytes written.
	 */
	public function save(string $path): int
	{
		if ($this->getDeferredSize() > 0) {
			// What a lazy read left in its source goes from there to the new file a piece
			// at a time, and never through memory: composed whole, a file opened lazily
			// because it is too long to hold was held all the same.
			return $this->replaceFile($path, fn ($handle): int => $this->streamTo($handle));
		}
		return $this->writeFile($path, $this->compose());
	}

	/**
	 * Returns the pixel width.
	 * @return ?int The width in pixels, or null when unknown.
	 */
	public function getWidth(): ?int
	{
		return $this->getWidthDirect();
	}

	/**
	 * Returns the pixel height.
	 * @return ?int The height in pixels, or null when unknown.
	 */
	public function getHeight(): ?int
	{
		return $this->getHeightDirect();
	}

	/**
	 * Indicates whether the image carries EXIF metadata.
	 * @return bool Whether EXIF is present.
	 */
	public function hasEXIF(): bool
	{
		return $this->getEXIF() !== null;   // via the accessor, which a container overrides
	}

	/**
	 * Returns the parsed EXIF metadata.  A format with no EXIF carrier (GIF) has none, so
	 * the base returns null; a container that carries EXIF overrides this.
	 * @return ?TEXIF The EXIF metadata, or null when absent.
	 */
	public function getEXIF(): ?TEXIF
	{
		return null;
	}

	/**
	 * Sets (or clears, when null) the EXIF metadata.  A container that carries EXIF
	 * overrides this; on a format with no writable EXIF carrier, setting a non-null value
	 * throws rather than silently dropping it (clearing null is a no-op).
	 * @param ?TEXIF $exif The EXIF metadata, or null to drop it.
	 * @throws TIOException When the format has no writable EXIF carrier.
	 */
	public function setEXIF(?TEXIF $exif): void
	{
		if ($exif !== null) {
			throw new TIOException('imagefile_no_exif_carrier', $this->getFormat());
		}
	}

	/**
	 * Indicates whether the image carries XMP metadata.
	 * @return bool Whether an XMP packet is present.
	 */
	public function hasXMP(): bool
	{
		return $this->readXmp() !== null;
	}

	/**
	 * Returns the parsed XMP packet: a copy of its own for each call, so that a change
	 * made to the object is in the file, and in what the next call gives, once it is given
	 * to {@see setXMP()}, and not before.  The text is parsed once until it changes
	 * ({@see readXmp()}); a copy costs about half of what a parse does.
	 * @return ?TXMP The XMP packet, or null when absent or unparsable.
	 */
	public function getXMP(): ?TXMP
	{
		$xmp = $this->readXmp();
		return $xmp === null ? null : clone $xmp;
	}

	/**
	 * Sets (or clears, when null) the XMP packet written back on compose, as the text it
	 * writes ({@see setXmpText()}).
	 * @param ?TXMP $xmp The XMP packet, or null to drop it.
	 */
	public function setXMP(?TXMP $xmp): void
	{
		$this->_packet = [null, null, null];   // the packet read before is let go before the new text is made
		$this->setXmpText($xmp?->toPacketText());
	}

	/**
	 * Reads the XMP packet the file holds, parsing its text only where it is not the text
	 * read last: a report and a scrub, and every carrier and format check between them,
	 * read the packet once.  The text is asked for each time, so whatever changes it -- a
	 * setter, a scrub, a carrier written over it -- is read anew, and so is a text that did
	 * not read once the ceilings it was refused within are others ({@see TXMP::getCeilings()}).
	 * What this answers is
	 * the packet kept for that and is never handed to a caller ({@see getXMP()} gives a
	 * copy): it is only read.
	 * @return ?TXMP The packet, or null when absent or unparsable.
	 */
	protected function readXmp(): ?TXMP
	{
		$text = $this->getXmpText();
		if ($text === null) {
			return null;
		}
		$key = strlen($text) . ':' . hash('xxh128', $text, true);
		$ceilings = static::XmpClass::getCeilings($this->getHeldSize());
		if ($this->_packet[0] !== $key || ($this->_packet[1] === null && $this->_packet[2] !== $ceilings)) {
			$this->_packet = [null, null, null];
			$this->_packet = [$key, static::XmpClass::parse($text, $this->getHeldSize()) ?: null, $ceilings];
		}
		return $this->_packet[1];
	}

	/**
	 * Returns the XMP packet as the text the file holds, whether or not it reads as one.
	 * @return ?string The packet text, or null when absent.
	 */
	abstract public function getXmpText(): ?string;

	/**
	 * Sets (or clears, when null) the XMP packet from its text.
	 * @param ?string $xmp The packet text, or null to drop it.
	 */
	abstract public function setXmpText(?string $xmp): void;

	/**
	 * Indicates whether the image carries IPTC metadata.
	 * @return bool Whether an IPTC record set is present.
	 */
	public function hasIPTC(): bool
	{
		return $this->getIPTC() !== null;   // via the accessor, which a container may override
	}

	/**
	 * Returns the parsed IPTC record set.
	 * @return ?TIPTC The IPTC record set, or null when absent.
	 */
	public function getIPTC(): ?TIPTC
	{
		return $this->getIptcDirect();
	}

	/**
	 * Sets (or clears, when null) the IPTC record set written back on {@see save()}.
	 * @param ?TIPTC $iptc The IPTC record set, or null to drop it.
	 */
	public function setIPTC(?TIPTC $iptc): void
	{
		$this->setIptcDirect($iptc);
	}

	/**
	 * Indicates whether the image carries an embedded ICC color profile.
	 * @return bool Whether an ICC profile is present.
	 */
	public function hasICCProfile(): bool
	{
		return $this->getICCProfile() !== null;   // via the accessor, which a container may override
	}

	/**
	 * Returns the embedded ICC color profile.
	 * @return ?string The ICC profile bytes, or null when absent.
	 */
	public function getICCProfile(): ?string
	{
		return $this->getICCProfileDirect();
	}

	/**
	 * Sets (or clears, when null) the ICC color profile written back on {@see save()}.
	 * @param ?string $profile The ICC profile bytes, or null to drop it.
	 */
	public function setICCProfile(?string $profile): void
	{
		$this->setICCProfileDirect($profile);
	}

	/**
	 * Returns the bytes of the file as it now is: those it would be written as
	 * ({@see toBinary()}).  For a file nothing was changed in those are the ones it was read
	 * from: a format is written back as it was read, and so is a TIFF file returned here,
	 * though a write lays one out afresh ({@see TTIFF::setWriteAsRead()}).  A file that was read lazily is not read
	 * whole for this: while it has data in its source, nothing is returned for it.
	 * @throws TIOException When the file cannot be written as it now is.
	 * @return string The bytes; an empty string for a file that has data in its source.
	 */
	public function getBytes(): string
	{
		return $this->getDeferredSize() > 0 ? '' : $this->toBinary();
	}

	//
	// ─── Privacy ─────────────────────────────────────────────────────────────
	//

	/**
	 * Tells whether a scrub clears the fields of the header of each color profile the file
	 * holds that say when, on what and with what it was made
	 * ({@see TICCProfile::PrivacyHeaderFields}).
	 * @return bool Whether it does; false unless {@see setClearProfileHeader()} said so.
	 */
	public function getClearProfileHeader(): bool
	{
		return $this->_clearProfileHeader;
	}

	/**
	 * Says whether a scrub clears the fields of the header of each color profile the file
	 * holds that say when, on what and with what it was made, each by its category: the
	 * date with {@see TPrivacyCategory::Timestamp}, the device's maker, model and media
	 * attributes with {@see TPrivacyCategory::CameraModel}, the creator and the preferred
	 * CMM with {@see TPrivacyCategory::Software}.  It does not by default: a widely shared
	 * profile -- sRGB, Display P3 -- says the same of every file that holds it, and
	 * software tells such a profile by its header as well as by its description, so
	 * clearing the header costs the picture its colors there and hides nothing.
	 * {@see getProfileHeaderFields()} says what the fields hold, so a caller can tell.
	 * Each field cleared counts as a removal, and the profile id goes with them, as it
	 * does with any change to a profile.
	 *
	 * The setting reaches every profile the scrub cleans: the file's own, those of a
	 * TIFF's other pages and of a HEIF's other pictures, the copy in a Photoshop resource
	 * block, and the profiles of the carriers inside carriers, each of which is handed it
	 * ({@see TEXIF::setClearProfileHeader()}, {@see TPhotoshopIRB::setClearProfileHeader()}).
	 * @param bool $value Whether to clear them.
	 */
	public function setClearProfileHeader(bool $value): void
	{
		$this->_clearProfileHeader = $value;
	}

	/**
	 * Reports the fields of the header of each color profile the file holds that a scrub
	 * with {@see setClearProfileHeader()} clears ({@see TICCProfile::getPrivateHeaderFields()}),
	 * whatever that setting is.  It changes nothing.
	 * @param int $types The {@see TPrivacyCategory} flags to report. Default {@see TPrivacyCategory::All}.
	 * @return array<string, array<string, string>> By the place of each profile that holds
	 *   any -- `ICC profile` for the file's own, and the name of a carrier before the
	 *   places inside it -- what each field says, by its name.
	 */
	public function getProfileHeaderFields(int $types = TPrivacyCategory::All): array
	{
		$found = $this->findProfileHeaderFields($types);
		foreach (['EXIF', 'PhotoshopIRB'] as $carrier) {
			$getter = 'get' . $carrier;
			$value = method_exists($this, $getter) ? call_user_func([$this, $getter]) : null;
			if ($value instanceof TEXIF || $value instanceof TPhotoshopIRB) {
				foreach ($value->getProfileHeaderFields($types) as $place => $fields) {
					$found["$carrier $place"] = $fields;
				}
			}
		}
		foreach ($this->findFurtherCarriers() as [$name, $carrier]) {
			if ($carrier instanceof TEXIF || $carrier instanceof TPhotoshopIRB) {
				foreach ($carrier->getProfileHeaderFields($types) as $place => $fields) {
					$found["$name: $place"] = $fields;
				}
			}
		}
		return $found;
	}

	/**
	 * Finds what the fields of the header of the color profiles the container holds
	 * itself say, as {@see getProfileHeaderFields()} reports them: the file's own profile,
	 * where it reads.  A container that holds more profiles than that adds theirs.
	 * @param int $types The {@see TPrivacyCategory} flags to report.
	 * @return array<string, array<string, string>> By the place of each profile that holds
	 *   any, what each field says.
	 */
	protected function findProfileHeaderFields(int $types): array
	{
		$bytes = $this->getICCProfile();
		$fields = $bytes === null ? [] : (static::IccClass::parse($bytes)?->getPrivateHeaderFields($types) ?? []);
		return $fields === [] ? [] : ['ICC profile' => $fields];
	}

	/**
	 * Hands the container's {@see setClearProfileHeader() setting} to a carrier it is
	 * about to scrub, where the carrier holds color profiles of its own.
	 * @param IPrivacyScrubbable $carrier The carrier.
	 */
	protected function handProfileHeader(IPrivacyScrubbable $carrier): void
	{
		if ($carrier instanceof TEXIF || $carrier instanceof TPhotoshopIRB) {
			$carrier->setClearProfileHeader($this->_clearProfileHeader);
		}
	}

	/**
	 * Runs a scrub or a report with the bytes this file holds counted among those of the
	 * files being gone through, which a preview is made again beside
	 * ({@see allowsPreviewCut()}); a file already counted is not counted twice, and a
	 * pass that ends in an exception lets go of its file as one that returns does.
	 * @param \Closure $work The scrub or the report.
	 * @return mixed What it answers.
	 */
	protected function holdInPass(\Closure $work): mixed
	{
		$id = spl_object_id($this);
		self::$_heldInPass ??= new \WeakMap();
		$held = self::$_heldInPass[self::getContext()] ?? [];
		if (isset($held[$id])) {
			return $work();
		}
		self::$_heldInPass[self::getContext()] = $held + [$id => $this->getHeldSize()];
		try {
			return $work();
		} finally {
			self::$_heldInPass[self::getContext()] = $held;
		}
	}

	/**
	 * Removes identifying information from the whole file by category: every metadata
	 * carrier this container holds — EXIF, XMP, IPTC, the Photoshop IRB, and, per format,
	 * the Kodak Meta block, JFIF/JFXX thumbnails, comments, and text chunks — is scrubbed
	 * with the same {@see TPrivacyCategory} flags in one call, so a photo can leave a
	 * user's control without disclosing where, when, by whom, or with what it was taken.
	 * The default clears everything.
	 *
	 * ```php
	 * $jpeg = TJPEG::fromFile('photo.jpg');
	 * $jpeg->clearPrivateData();                            // the safe default
	 * $jpeg->save('photo-shareable.jpg');
	 * $png->clearPrivateData(TPrivacyCategory::Location);   // just where it was taken
	 * ```
	 *
	 * Each carrier is scrubbed in place and written back through its setter, so what
	 * survives is exactly what a re-read of the saved file will show.  A carrier the
	 * container does not have is skipped.  A carrier that was cleaned and then cannot be
	 * written back is not skipped: the container's refusal is thrown, since the file
	 * still holds what the caller asked to have removed.  Subclasses extend the
	 * reach through {@see clearFormatPrivateData()} for the fields only their format has.
	 * @param int $types The {@see TPrivacyCategory} flags to remove. Default {@see TPrivacyCategory::All}.
	 * @return int The number of fields, records, resources, and directories removed across every carrier.
	 */
	public function clearPrivateData(int $types = TPrivacyCategory::All): int
	{
		return $this->holdInPass(function () use ($types): int {
			$removed = 0;

			// What the container does not read goes first, while it is still what was found:
			// once the first of two copies is cleaned away, the second is no longer a second.
			foreach ($this->findUnreadPacket() + $this->findUnreadProfile() + $this->findUnreadData() as [$category, , $remove]) {
				if (($types & $category) && $remove($types) !== self::RemovedAlready) {
					$removed++;
				}
			}

			// The text a color profile holds beside its description and its copyright.
			$removed += $this->clearProfilePrivateData($types);

			// A carrier beside the ones the accessors read is cleaned like them, and written
			// back in the place it was found.
			foreach ($this->findFurtherCarriers() as [, $carrier, $write]) {
				$this->handProfileHeader($carrier);
				$count = $carrier->clearPrivateData($types);
				if ($count > 0) {
					$write(match (true) {
						$carrier instanceof TXMP => $carrier->toPacketText(false),
						$carrier instanceof TIPTC => $carrier->toBinary(null, false),   // the datasets, with no resource block about them
						default => $carrier->toBinary(),
					});
					$removed += $count;
				}
			}

			// The carriers most containers share, reached through their own accessors so a
			// container's overrides (PNG's 8BIM text chunk, WebP's RIFF chunk) are honored.
			$counted = $this->isIptcInBlock();   // asked before the block is cleaned
			foreach (['EXIF', 'Meta', 'XMP', 'PhotoshopIRB'] as $carrier) {
				$getter = 'get' . $carrier;
				$setter = 'set' . $carrier;
				if (!method_exists($this, $getter) || !method_exists($this, $setter)) {
					continue;
				}
				$value = call_user_func([$this, $getter]);
				if ($value instanceof IPrivacyScrubbable) {
					$this->handProfileHeader($value);
					$count = $value->clearPrivateData($types);
					if ($count > 0) {
						// A carrier that cannot be written back is not counted as cleaned: the
						// refusal is the caller's to see, since the file still holds the data.
						call_user_func([$this, $setter], $value);
						$removed += $count;
					}
				}
			}

			// The record of the file's own making, where the container has a place for one.
			if (($types & TPrivacyCategory::ContentCredentials) && method_exists($this, 'getJumbfBoxes') && method_exists($this, 'setJumbfBoxes')) {
				$boxes = count(call_user_func([$this, 'getJumbfBoxes']));
				if ($boxes > 0) {
					call_user_func([$this, 'setJumbfBoxes'], []);
					$removed += $boxes;
				}
			}

			// The IPTC record set, which every container answers (some through the IRB).  One
			// that lies in the block was cleaned and counted with it.
			$iptc = $this->getIPTC();
			if ($iptc !== null) {
				$count = $iptc->clearPrivateData($types);
				if ($count > 0) {
					$this->setIPTC($iptc);
					$removed += $counted ? 0 : $count;
				}
			}

			return $removed + $this->clearFormatPrivateData($types);
		});
	}

	/**
	 * Reports what the file holds that the library does not read: in the container
	 * itself, and in each carrier it holds, named after the carrier.
	 * @param int $types The {@see TPrivacyCategory::Unread} kinds to report. Default all three.
	 * @return array<string, string> What is unread, by name, with what it is and its size.
	 */
	public function getUnreadData(int $types = TPrivacyCategory::Unread): array
	{
		return $this->holdInPass(function () use ($types): array {
			$unread = [];
			foreach (['EXIF', 'Meta', 'XMP', 'PhotoshopIRB', 'IPTC'] as $carrier) {
				$getter = 'get' . $carrier;
				// The packet is only read here, and is read as it is kept rather than copied.
				$value = match (true) {
					$carrier === 'XMP' => $this->readXmp(),
					method_exists($this, $getter) => call_user_func([$this, $getter]),
					default => null,
				};
				if ($value instanceof IPrivacyScrubbable) {
					foreach ($value->getUnreadData($types) as $name => $what) {
						// The record set inside a resource block is the file's IPTC, under one name.
						$unread[str_starts_with($name, 'IPTC ') ? $name : "$carrier $name"] = $what;
					}
				}
			}
			foreach ($this->findFurtherCarriers() as [$name, $carrier]) {
				foreach ($carrier->getUnreadData($types) as $inner => $what) {
					$unread["$name: $inner"] = $what;
				}
			}
			foreach ($this->findUnreadPacket() + $this->findUnreadProfile() + $this->findUnreadData() as $name => [$category, $what]) {
				if ($types & $category) {
					$unread[$name] = $what;
				}
			}
			return $unread;
		});
	}

	/**
	 * Finds the carriers the container holds beside the ones its accessors read: a second
	 * segment, chunk, box or item of a kind that is read once, and a carrier in the form
	 * another tool gives it.  A container lists each with its bytes as they lie and the
	 * means of writing new bytes in that same place; whether the bytes read as a carrier
	 * is not its concern.  Bytes that cost something to get at -- a compressed chunk, an
	 * item located in the file as it would be written -- are given as a function that
	 * reads them, so that listing a thousand copies reads none.
	 *
	 * A container lists no more than {@see MaxFurtherCopies} of them, since that many are
	 * read and a file can hold as many copies as it has parts: listed with their bytes, a
	 * file of small chunks was held once more for every listing.  The ones it leaves out
	 * are unread carriers like any other place {@see findReadCopies()} does not name.
	 * @return array<int, array{0: string, 1: \Closure|string, 2: \Closure}> For each, by
	 *   its place in the container: `Exif`, `XMP`, `IPTC` or `Photoshop`, its bytes or a
	 *   function that returns them, and a function that takes the bytes to put in their
	 *   place.
	 */
	protected function findFurtherCopies(): array
	{
		return [];
	}

	/**
	 * Reads one of the {@see findFurtherCopies() further carriers} from its bytes.
	 * @param string $kind `Exif` for a TIFF structure, with or without the signature a
	 *   segment gives it, `XMP` for a packet, `IPTC` for a record set or `Photoshop` for
	 *   a resource block.
	 * @param string $bytes The bytes.
	 * @return null|TEXIF|TIPTC|TPhotoshopIRB|TXMP The carrier, or null when the bytes do not read as one.
	 */
	protected function readFurtherCarrier(string $kind, string $bytes): null|TEXIF|TXMP|TIPTC|TPhotoshopIRB
	{
		if ($kind === 'XMP') {
			// A packet is opened beside the file it lies in, as the first of its kind is.
			return static::XmpClass::parse($bytes, $this->getHeldSize()) ?: null;
		}
		if ($kind !== 'Exif') {
			$class = ['IPTC' => static::IptcClass, 'Photoshop' => static::IrbClass][$kind];
			$carrier = $class::parse($bytes);
			return $carrier === false ? null : $carrier;
		}
		try {
			$exif = static::ExifClass::fromSegment($bytes) ?: static::ExifClass::fromTiffString($bytes);
		} catch (TIOException $e) {
			return null;
		}
		$exif->setIsTiffFile(false);
		return $exif;
	}

	/**
	 * Reads the {@see findFurtherCopies() further copies} that read as what they are, one
	 * at a time: each is handed over before the next is read, so that the copies are
	 * never all held at once, however many the file has.  Only the first
	 * {@see MaxFurtherCopies} are read.  One that does not read, and every one after
	 * those, is an unread carrier, which the container reports as such.
	 * @return \Generator<int, array{0: string, 1: TEXIF|TIPTC|TPhotoshopIRB|TXMP, 2: \Closure}>
	 *   For each, by its place in the container: its name in a report, the carrier, and
	 *   the function that writes its bytes back.
	 */
	protected function findFurtherCarriers(): \Generator
	{
		$left = static::MaxFurtherCopies;
		foreach ($this->findFurtherCopies() as $place => [$kind, $bytes, $write]) {
			if ($left-- <= 0) {
				break;
			}
			$carrier = $this->readFurtherCarrier($kind, $bytes instanceof \Closure ? $bytes() : $bytes);
			if ($carrier !== null) {
				yield $place => ['other ' . $kind, $carrier, $write];
			}
		}
	}

	/**
	 * Tells which of the {@see findFurtherCopies() further copies} are read, and so are
	 * cleaned by category and are not unread carriers.
	 * @return array<int, true> The place of each in the container.
	 */
	protected function findReadCopies(): array
	{
		$read = [];
		foreach ($this->findFurtherCarriers() as $place => $copy) {
			$read[$place] = true;
		}
		return $read;
	}

	/**
	 * Finds an XMP packet the file holds that does not read as one: text that is not a
	 * packet, any packet at all where ext-dom is not loaded, or one the
	 * {@see \Prado\IO\Image\Meta\TXMP::allowsOpening() memory budget has no room to open}.
	 * A scrub by category has nothing to clean, so the packet is an unread carrier like
	 * any other.
	 * @return array<string, array{0: int, 1: string, 2: \Closure}> The packet, in the form
	 *   {@see findUnreadData()} gives; empty when there is none or it reads.
	 */
	protected function findUnreadPacket(): array
	{
		// The packet is asked for before its text: with the text in hand first, a packet
		// that reads was read out of a second copy of it.
		if ($this->readXmp() !== null) {
			return [];
		}
		$text = $this->getXmpText();
		if ($text === null || $text === '') {
			return [];
		}
		$opened = static::XmpClass::allowsOpening($text, $this->getHeldSize());
		return ['XMP packet not read' => [
			TPrivacyCategory::UnreadCarrier,
			sprintf($opened ? '%d bytes that do not parse as a packet' : '%d bytes of a packet the memory budget has no room to open', strlen($text)),
			fn () => $this->setXmpText(null),
		]];
	}

	/**
	 * Finds an ICC profile the file holds that does not read as one.  A profile says how
	 * the picture's colors are to be shown and stays through a scrub; bytes in its place
	 * that are no profile say nothing of the kind, and are an unread carrier.
	 * @return array<string, array{0: int, 1: string, 2: \Closure}> The profile, in the form
	 *   {@see findUnreadData()} gives; empty when there is none or it reads.
	 */
	protected function findUnreadProfile(): array
	{
		$profile = $this->getICCProfile();
		if ($profile === null) {
			return [];
		}
		$parsed = static::IccClass::parse($profile);
		if ($parsed !== null) {
			return $this->findUnknownProfileData($parsed);
		}
		return ['ICC profile not read' => [
			TPrivacyCategory::UnreadCarrier,
			sprintf('%d bytes that do not parse as a profile', strlen($profile)),
			fn () => $this->setICCProfile(null),
		]];
	}

	/**
	 * Finds what an ICC profile that reads holds beside what a profile is: tags of no
	 * registered purpose, and bytes no tag holds.  They are removed from the profile, which
	 * stays: its other tags are the ones that say how the colors are to be shown.
	 * @param TICCProfile $profile The profile, as read.
	 * @return array<string, array{0: int, 1: string, 2: \Closure}> What it holds of the
	 *   kind, in the form {@see findUnreadData()} gives; empty when it holds none.
	 */
	protected function findUnknownProfileData(TICCProfile $profile): array
	{
		$what = $profile->describeUnknownData();
		if ($what === null) {
			return [];
		}
		return ['ICC profile data of unknown purpose' => [
			TPrivacyCategory::UnknownBlock,
			$what,
			function () use ($profile): void {
				$profile->removeUnknownData();
				$this->writeCleanedProfile($profile);
			},
		]];
	}

	/**
	 * Removes from the color profile the tags a scrub of the given categories takes out
	 * ({@see TICCProfile::PrivacyTags}): the device it was made for, the text a profiling
	 * tool was given, when and on what it was calibrated -- and, where the container is
	 * asked to ({@see setClearProfileHeader()}), the fields of its header that say the
	 * same ({@see TICCProfile::removePrivateData()}).  The profile stays, written in
	 * the place it was read from ({@see writeCleanedProfile()}), with its description and
	 * copyright and every tag that says how colors are shown.  A container that holds
	 * more profiles cleans each through the same method of the profile.
	 * @param int $types The {@see TPrivacyCategory} flags to remove.
	 * @return int The number of tags and fields removed.
	 */
	protected function clearProfilePrivateData(int $types): int
	{
		$bytes = $this->getICCProfile();
		$profile = $bytes === null ? null : static::IccClass::parse($bytes);
		$removed = $profile === null ? 0 : $profile->removePrivateData($types, $this->_clearProfileHeader);
		if ($removed > 0) {
			$this->writeCleanedProfile($profile);
		}
		return $removed;
	}

	/**
	 * Writes back a color profile a scrub has taken tags out of.  One left with no tag
	 * describes no color, and is no profile to keep.  A container that keeps its profile
	 * in a place a setter would not write it back to as it was writes it there itself.
	 * @param TICCProfile $profile The profile, as cleaned.
	 */
	protected function writeCleanedProfile(TICCProfile $profile): void
	{
		$this->setICCProfile($profile->getTagSignatures() === [] ? null : $profile->toBinary());
	}

	/**
	 * Tells where a color profile ends in the bytes it was read from: at the length its
	 * header states, or where the last of its tags ends when that lies further, since a
	 * tag is the profile's wherever the header says the profile stops.  What the bytes
	 * hold past that is not the profile's, and is the container's to answer for: each
	 * that keeps a profile in a place longer than the profile reports the rest and cuts
	 * it there.
	 * @param string $bytes The bytes, which read as a profile.
	 * @return int The length of the profile, at most that of the bytes.
	 */
	protected static function profileLength(string $bytes): int
	{
		$table = static::IccClass::HeaderSize + 4;
		$count = unpack('N', $bytes, $table - 4)[1];
		// The header and the table of tags are the profile's whatever length it states.
		$length = max(unpack('N', $bytes)[1], $table + $count * 12);
		for ($i = 0; $i < $count; $i++) {
			$tag = unpack('Noffset/Nsize', $bytes, $table + $i * 12 + 4);   // past the four bytes of its signature
			if ($tag['offset'] + $tag['size'] <= strlen($bytes)) {
				$length = max($length, $tag['offset'] + $tag['size']);
			}
		}
		return min($length, strlen($bytes));
	}

	/**
	 * Finds what the container itself holds and does not read — not what its carriers
	 * hold, which they answer for.  A container lists each kind once, however many parts
	 * are of it, with the means of removing them all.
	 * @return array<string, array{0: int, 1: string, 2: \Closure}> By name: the
	 *   {@see TPrivacyCategory::Unread} flag it falls under, what it is and how much, and
	 *   a function that removes it, given the flags of the scrub, which answers
	 *   {@see RemovedAlready} where another has removed it already, and is then not
	 *   counted.
	 */
	protected function findUnreadData(): array
	{
		return [];
	}

	/**
	 * Words a count and a size for a report of unread data.
	 * @param int $count How many parts there are.
	 * @param string $noun What one of them is called.
	 * @param int $bytes Their length together.
	 * @param string $what What they are or may hold.
	 * @return string The description.
	 */
	protected static function describeUnread(int $count, string $noun, int $bytes, string $what): string
	{
		$plural = match (true) {
			str_ends_with($noun, 'x') => $noun . 'es',
			preg_match('/[^aeiou]y$/', $noun) === 1 => substr($noun, 0, -1) . 'ies',
			default => $noun . 's',
		};
		return sprintf('%d %s, %d bytes: %s', $count, $count === 1 ? $noun : $plural, $bytes, $what);
	}

	//
	// ─── Conformance ─────────────────────────────────────────────────────────
	//

	/**
	 * Returns the carriers a conformance check reaches: the EXIF and the XMP through their
	 * accessors, so a container's own way of carrying them is honored, and the IPTC record
	 * set, which every container answers.  The Photoshop resource block is not one of them:
	 * what it holds that has a form to depart from is that same IPTC.
	 * @return array<string, array{0: IConformable, 1: string}> Each carrier that is
	 *   present, by name, with the setter that writes it back.
	 */
	private function conformableCarriers(): array
	{
		$carriers = [];
		foreach (['EXIF', 'XMP', 'IPTC'] as $name) {
			$carrier = call_user_func([$this, 'get' . $name]);
			if ($carrier instanceof IConformable) {
				$carriers[$name] = [$carrier, 'set' . $name];
			}
		}
		return $carriers;
	}

	/**
	 * Reports where the file's metadata departs from the specifications, changing nothing:
	 * what each carrier it holds reports ({@see \Prado\IO\Image\Meta\TEXIF::validate()},
	 * {@see \Prado\IO\Image\Meta\TXMP::validate()}, {@see \Prado\IO\Image\Meta\TIPTC::validate()}),
	 * under the carrier's name, and what only its format can tell ({@see validateFormat()}).
	 * @param int $types The {@see TConformanceCategory} flags to report. Default {@see TConformanceCategory::All}.
	 * @return array<string, string> What is wrong, by carrier and field (`"EXIF IFD0:XResolution"`).
	 */
	public function validate(int $types = TConformanceCategory::All): array
	{
		$problems = [];
		foreach ($this->conformableCarriers() as $name => [$carrier]) {
			foreach ($carrier->validate($types) as $what => $problem) {
				$problems["$name $what"] = $problem;
			}
		}
		return $problems + $this->validateFormat($types);
	}

	/**
	 * Corrects what {@see validate()} reports, in every carrier the file holds and then in
	 * what only its format knows ({@see conformFormat()}).  A file is otherwise written
	 * back as it was read, departures included; this is how a caller asks for them to be
	 * put right.
	 * @param int $types The {@see TConformanceCategory} flags to correct. Default
	 *   {@see TConformanceCategory::Safe}, which leaves out values that would be invented.
	 * @return int The number of corrections made across every carrier.
	 */
	public function conform(int $types = TConformanceCategory::Safe): int
	{
		$corrected = 0;
		foreach ($this->conformableCarriers() as [$carrier, $setter]) {
			$count = $carrier->conform($types);
			if ($count > 0) {
				call_user_func([$this, $setter], $carrier);
				$corrected += $count;
			}
		}
		return $corrected + $this->conformFormat($types);
	}

	/**
	 * Reports the departures only this format can tell of.  The base implementation
	 * reports none; a container overrides it to extend the reach of {@see validate()}.
	 * @param int $types The {@see TConformanceCategory} flags to report.
	 * @return array<string, string> What is wrong, by field.
	 */
	protected function validateFormat(int $types): array
	{
		return [];
	}

	/**
	 * Corrects the departures only this format knows the correction for.  The base
	 * implementation corrects none; a container overrides it to extend the reach of
	 * {@see conform()}.
	 * @param int $types The {@see TConformanceCategory} flags to correct.
	 * @return int The number of corrections made.
	 */
	protected function conformFormat(int $types): int
	{
		return 0;
	}

	/**
	 * Removes the identifying fields only this format has — a JPEG's comment and APP0
	 * thumbnails, a GIF's comment extensions, a PNG's text chunks.  The base
	 * implementation removes nothing; a container overrides it to extend the reach of
	 * {@see clearPrivateData()} to its own carriers.
	 * @param int $types The {@see TPrivacyCategory} flags to remove.
	 * @return int The number of fields removed.
	 */
	protected function clearFormatPrivateData(int $types): int
	{
		return 0;
	}
}
