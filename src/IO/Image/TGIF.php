<?php

/**
 * TGIF class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/pradosoft/prado
 * @license https://github.com/pradosoft/prado/blob/master/LICENSE
 */

namespace Prado\IO\Image;

use Prado\Exceptions\TInvalidDataTypeException;
use Prado\Exceptions\TInvalidDataValueException;
use Prado\Exceptions\TIOException;
use Prado\IO\Compression\TGIFLZWCompressor;
use Prado\IO\Image\GIF\TGIFExtension;
use Prado\IO\Image\GIF\TGIFBlockType;
use Prado\IO\Image\GIF\TGIFFrame;
use Prado\IO\Image\Meta\TIPTC;
use Prado\IO\TStream;
use Prado\IO\Util\TStreamHelper;
use Prado\Prado;
use Psr\Http\Message\StreamInterface;

/**
 * TGIF class.
 *
 * Reads and writes a GIF image — both the 1987 `GIF87a` and the 1989 `GIF89a` versions
 * — at the block level: the Logical Screen Descriptor, the Global Color Table, then the
 * ordered stream of frames ({@see TGIFFrame}) and extensions ({@see TGIFExtension}) up
 * to the trailer.
 *
 * Frames are *authored*, not composited.  Each keeps the sub-rectangle, interlace flag,
 * local color table, delay, disposal method, and transparent index the file actually
 * stores, and the block order is preserved, so a parse/compose cycle reproduces the file
 * byte for byte — including the sub-block framing, the exact case of application
 * extension identities such as `XMP DataXMP` and `ICCRGBG1012`, the place of a graphic
 * control that other extensions stand between and its image (the layout ExifTool
 * leaves), and whether the file ends with its trailer.
 *
 * A Graphic Control Extension belongs to the image that follows it and is that
 * {@see TGIFFrame}'s to answer for, whatever extensions stand between the two.  A plain
 * text extension is one of them: the format gives the control to that text, but decoders
 * (ImageIO, ImageMagick, Chrome, ffmpeg) draw none and show the next image by it.  One
 * that no image follows -- before another control, or at the end of the file -- controls
 * no picture and stays in the block stream as the extension it is.
 *
 * ```php
 * $gif = TGIF::fromFile('animation.gif');
 * $gif->getFrameCount();                       // 12
 * $gif->getLoopCount();                        // 0 = forever, null = play once
 * $frame = $gif->getFrame(0);
 * $frame->getDelayTime();                      // in hundredths of a second
 * $frame->setDelayTime(10);
 * $image = $gif->getFrameImage(0);             // a \GdImage or \Imagick
 * $gif->save('animation-out.gif');
 * ```
 *
 * The metadata carriers a GIF actually defines are read and written: the XMP packet of
 * the `XMP DataXMP` application extension (stored verbatim behind the magic trailer, not
 * in sub-blocks), the ICC profile of `ICCRGBG1012`, the comment extensions, and the
 * NETSCAPE2.0 loop count.  There is no IPTC carrier in the format, so {@see setIPTC()}
 * throws rather than silently dropping the records.
 *
 * The pixel data rides the GIF-flavor LZW codec ({@see \Prado\IO\Compression\TGIFLZWCompressor}),
 * and raster conversion goes through {@see TImageGraphics} — including
 * {@see TImageGraphics::paletteQuantize()} when an arbitrary image is assigned to a frame.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 */
class TGIF extends TImageFile
{
	/**
	 * @var class-string<TGIFExtension> The class created for extension blocks.
	 *   A subclass names its own here to have that created instead.
	 */
	public const ExtensionClass = TGIFExtension::class;

	/**
	 * @var class-string<TGIFFrame> The class created for frames.
	 *   A subclass names its own here to have that created instead.
	 */
	public const FrameClass = TGIFFrame::class;

	/** @var string The 1987 version signature. */
	public const Signature87a = 'GIF87a';

	/** @var string The 1989 version signature. */
	public const Signature89a = 'GIF89a';

	/** @var string The application identity carrying the animation loop count. */
	public const NetscapeIdentity = 'NETSCAPE2.0';

	/** @var string The application identity carrying an XMP packet. */
	public const XmpIdentity = 'XMP DataXMP';

	/** @var string The application identity carrying an ICC profile. */
	public const ICCIdentity = 'ICCRGBG1012';

	/** @var string[] The application identities read as carriers, the first of each. */
	public const ReadIdentities = [self::XmpIdentity, self::ICCIdentity];

	/**
	 * @var string[] The identities that state how an animation loops, which is the
	 *   picture's: the first is the one every decoder reads, and the second one that
	 *   browsers read as well.
	 */
	public const AnimationIdentities = [self::NetscapeIdentity, 'ANIMEXTS1.0'];

	/** @var int The length of what names an application. */
	public const IdentityLength = TGIFExtension::IdentityLength;

	/**
	 * @var array<int, int> The sub-blocks a loop extension defines, by the byte each
	 *   begins with, and the length of each: the loop count (a 1 and two bytes) and the
	 *   buffer size (a 2 and four).
	 */
	public const LoopBlockLengths = [1 => 3, 2 => 5];

	/**
	 * @var array<string, string> The identities ImageMagick writes an IPTC record set and
	 *   a Photoshop resource block under, each with the kind of carrier it holds.  The
	 *   format has no place of its own for either, so neither has an accessor; a scrub
	 *   reads and cleans them where they lie.
	 */
	public const ForeignCarrierIdentities = ['MGKIPTC0000' => 'IPTC', 'MGK8BIM0000' => 'Photoshop'];

	/** @var string The version signature. */
	private string $_version = self::Signature89a;

	/** @var int The color resolution bits of the screen descriptor's packed field. */
	private int $_colorResolution = 7;

	/** @var bool Whether the global color table is sorted by importance. */
	private bool $_globalSorted = false;

	/** @var ?string The global color table as RGB triplets, or null when absent. */
	private ?string $_globalColorTable = null;

	/** @var int The background color index. */
	private int $_backgroundIndex = 0;

	/** @var int The pixel aspect ratio field. */
	private int $_aspectRatio = 0;

	/** @var int The size bits of the screen descriptor's packed field, as read, while there is no global color table for them to size. */
	private int $_spareTableBits = 0;

	/** @var array<int, TGIFExtension|TGIFFrame> The block stream, in file order. */
	private array $_blocks = [];

	/** @var ?array<int, TGIFFrame> The frames of the block stream, once they are asked for and until the stream changes. */
	private ?array $_frames = null;

	/** @var bool Whether the file ends with its trailer byte. */
	private bool $_hasTrailer = true;

	/** @var bool Whether a GIF87a stays that version though it holds extensions: it was read so, or the caller set it. */
	private bool $_keepsVersion = false;

	/** @var string Any bytes following the trailer, preserved verbatim. */
	private string $_trailingBytes = '';

	/**
	 * How many data sub-blocks are counted as one part.  A sub-block is a string in a list
	 * and no object: measured at 30 to 90 bytes beside its own, where a part is paid for
	 * at {@see TImageFile::BudgetBytesPerPart}.
	 */
	public const SubBlocksPerPart = 16;

	/** @var int The blocks the parse has counted. */
	private int $_partCount = 0;

	/** @var int The data sub-blocks the parse has counted. */
	private int $_subBlockCount = 0;

	/** @var int The bytes held that the parts are counted in: all of them, or what a lazy read has read whole. */
	private int $_partBytes = 0;

	/** @var ?int The length of the source of a lazy read, or null when all of it is held. */
	private ?int $_partLength = null;

	/** @var int The bytes a lazy read has read whole, beside the picture data it leaves in its source. */
	private int $_heldBytes = 0;

	/** The most bytes a lazy read takes from its source in one piece. */
	protected const ReadPiece = 0x10000;

	/**
	 * @var int The bytes of image data that are measured in one report or scrub of a file,
	 *   unless {@see setMaxLzwWork()} says another number.  Where the picture of a frame
	 *   ends in its data is found by passing over its codes
	 *   ({@see TGIFLZWCompressor::measure()}), which costs the most where the codes are of
	 *   two to five bits with a clear code after every few: up to 0.27 microseconds a byte
	 *   as measured on PHP 8.2 without its compiler, so that this many is four to five
	 *   seconds at the worst.  For a picture of 256 colors it is 0.07, and a little over
	 *   one second.
	 */
	public const MaxLzwWork = 1 << 24;

	/** @var ?int The {@see TPrivacyCategory} flags of the scrub or the report in hand; null outside one. */
	private ?int $_asked = null;

	/** @var ?int The bytes of image data one report or scrub measures; null for {@see MaxLzwWork}. */
	private ?int $_maxLzwWork = null;

	/**
	 * @var array{over: int, lost: int, tables: int, colors: int} What the report in hand
	 *   could not judge: the frames past the work the file is given, the frames whose data
	 *   does not say where the picture ends, and the color tables, with the entries of them,
	 *   of frames that do not say what every pixel is drawn in.
	 */
	private array $_unjudged = self::NothingUnjudged;

	/** What a report that judged everything could not judge. */
	private const NothingUnjudged = ['over' => 0, 'lost' => 0, 'tables' => 0, 'colors' => 0];

	/**
	 * Copies the blocks with the file, each frame with the place its graphic control
	 * extension had among them ({@see TGIFFrame::getGraphicControlAnchor()}).
	 */
	public function __clone()
	{
		parent::__clone();
		$copies = [];
		foreach ($this->_blocks as $index => $block) {
			$copies[spl_object_id($block)] = $this->_blocks[$index] = clone $block;
		}
		$this->_frames = null;
		foreach ($this->getFrames() as $frame) {
			$anchor = $frame->getGraphicControlAnchor();
			if ($anchor !== null) {
				$frame->setGraphicControlAnchor($copies[spl_object_id($anchor)] ?? null);
			}
		}
	}

	/**
	 * Returns the format name.
	 * @return string Always 'GIF'.
	 */
	public function getFormat(): string
	{
		return 'GIF';
	}

	/**
	 * Indicates whether data opens with a GIF signature.
	 * @param string $bytes The candidate bytes.
	 * @return bool Whether the bytes are a GIF87a or GIF89a file.
	 */
	public static function isGIF(string $bytes): bool
	{
		return str_starts_with($bytes, self::Signature87a) || str_starts_with($bytes, self::Signature89a);
	}

	//
	// ─── Header ──────────────────────────────────────────────────────────────
	//

	/**
	 * Returns the version the file is written as.  A GIF87a given an extension -- a
	 * comment, an XMP packet, a frame's delay -- is written as GIF89a, the version that
	 * defines extension blocks.  One that was read holding them already, or that the caller
	 * set to that version, is left as it is, and {@see validate()} reports it.
	 * @return string The version signature ('GIF87a' or 'GIF89a').
	 */
	public function getVersion(): string
	{
		return $this->_version === self::Signature87a && !$this->_keepsVersion && $this->holdsExtensions() ? self::Signature89a : $this->_version;
	}

	/**
	 * Tells whether the file holds an extension block, a frame's graphic control included.
	 * @return bool Whether any block is one GIF89a defines.
	 */
	protected function holdsExtensions(): bool
	{
		foreach ($this->_blocks as $block) {
			if ($block instanceof TGIFExtension || $block->getHasGraphicControl()) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Reports a GIF87a that holds extension blocks, which that version does not define,
	 * and a file that ends without its trailer.
	 * @param int $types The {@see TConformanceCategory} flags to report.
	 * @return array<string, string> What is wrong, by field.
	 */
	protected function validateFormat(int $types): array
	{
		$problems = [];
		if (($types & TConformanceCategory::Structure) === 0) {
			return $problems;
		}
		if ($this->getVersion() === self::Signature87a && $this->holdsExtensions()) {
			$problems['GIF version'] = 'the file is GIF87a and holds extension blocks, which GIF89a defines';
		}
		if (!$this->getHasTrailer()) {
			$problems['GIF trailer'] = 'the file ends without the trailer byte that closes it';
		}
		return $problems;
	}

	/**
	 * Makes a GIF87a that holds extension blocks a GIF89a, and gives a file that ends
	 * without its trailer the trailer.
	 * @param int $types The {@see TConformanceCategory} flags to correct.
	 * @return int The number of corrections made.
	 */
	protected function conformFormat(int $types): int
	{
		$problems = $this->validateFormat($types);
		if (isset($problems['GIF version'])) {
			$this->_version = self::Signature89a;
		}
		if (isset($problems['GIF trailer'])) {
			$this->_hasTrailer = true;
		}
		return count($problems);
	}

	/**
	 * Tells whether the file ends with its trailer byte.  One that was read without it is
	 * written without it, as it was read, unless bytes follow where the trailer goes;
	 * {@see validate()} reports it and {@see conform()} adds the byte.
	 * @return bool Whether the trailer is written.
	 */
	public function getHasTrailer(): bool
	{
		return $this->_hasTrailer || $this->_trailingBytes !== '';
	}

	/** @param bool $value Whether the file ends with its trailer byte. */
	public function setHasTrailer(bool $value): void
	{
		$this->_hasTrailer = $value;
	}

	/**
	 * Sets the version signature.
	 * @param string $value 'GIF87a' or 'GIF89a'.
	 * @throws TInvalidDataValueException When the version is neither.
	 */
	public function setVersion(string $value): void
	{
		if ($value !== self::Signature87a && $value !== self::Signature89a) {
			throw new TInvalidDataValueException('gif_version_invalid', $value);
		}
		$this->_version = $value;
		$this->_keepsVersion = true;   // the caller has chosen
	}

	/** @return int The color resolution bits (0-7). */
	public function getColorResolution(): int
	{
		return $this->_colorResolution;
	}

	/**
	 * @param int $value The color resolution bits (0-7).
	 * @throws TInvalidDataValueException When the value does not fit the three bits.
	 */
	public function setColorResolution(int $value): void
	{
		static::FrameClass::assertFieldRange('color resolution', $value, 0x07);
		$this->_colorResolution = $value;
	}

	/** @return bool Whether the global color table is sorted by importance. */
	public function getGlobalSorted(): bool
	{
		return $this->_globalSorted;
	}

	/** @param bool $value Whether the global color table is sorted. */
	public function setGlobalSorted(bool $value): void
	{
		$this->_globalSorted = $value;
	}

	/**
	 * Returns the global color table.
	 * @return ?string The table as RGB triplets, or null when absent.
	 */
	public function getGlobalColorTable(): ?string
	{
		return $this->_globalColorTable;
	}

	/**
	 * Sets (or clears, when null) the global color table, padded to the next
	 * power-of-two entry count.
	 * @param ?string $value The table as RGB triplets, or null to drop it.
	 * @throws TInvalidDataValueException When the table is not whole RGB triplets, or holds
	 *   no color or more than 256 colors.
	 */
	public function setGlobalColorTable(?string $value): void
	{
		$this->_globalColorTable = $value === null ? null : TGIFFrame::normalizeColorTable($value);
	}

	/**
	 * Returns how much image data one report or scrub of the file measures: the bytes of
	 * the frames' data, counted as {@see TGIFFrame::getMeasureWork()} counts them.
	 * @return int The bytes.
	 */
	public function getMaxLzwWork(): int
	{
		return $this->_maxLzwWork ?? static::MaxLzwWork;
	}

	/**
	 * Sets how much image data one report or scrub of the file measures.  Where the
	 * picture of a frame ends, and which colors it is drawn in, is told only by passing
	 * over the codes of its data: the frames are measured in the order they stand, and
	 * one that would pass this number is not.  It is reported as `image data not
	 * measured` and kept, with whatever follows the end of its picture, and the colors
	 * of its table are taken to be all in use.  A caller with long animations and the
	 * time for them gives more, PHP_INT_MAX for any amount; zero measures no frame.
	 * @param ?int $value The bytes, or null for {@see MaxLzwWork}.
	 * @throws TInvalidDataValueException When the number is under zero.
	 */
	public function setMaxLzwWork(?int $value): void
	{
		if ($value !== null && $value < 0) {
			throw new TInvalidDataValueException('gif_lzw_work_invalid', $value);
		}
		$this->_maxLzwWork = $value;
	}

	/** @return int The background color index. */
	public function getBackgroundIndex(): int
	{
		return $this->_backgroundIndex;
	}

	/**
	 * @param int $value The background color index (0-255).
	 * @throws TInvalidDataValueException When the index does not fit its byte.
	 */
	public function setBackgroundIndex(int $value): void
	{
		static::FrameClass::assertFieldRange('background color index', $value, 0xFF);
		$this->_backgroundIndex = $value;
	}

	/** @return int The pixel aspect ratio field. */
	public function getAspectRatio(): int
	{
		return $this->_aspectRatio;
	}

	/**
	 * @param int $value The pixel aspect ratio field (0-255).
	 * @throws TInvalidDataValueException When the value does not fit its byte.
	 */
	public function setAspectRatio(int $value): void
	{
		static::FrameClass::assertFieldRange('pixel aspect ratio', $value, 0xFF);
		$this->_aspectRatio = $value;
	}

	/**
	 * Sets the logical screen size, the canvas every frame is placed on.
	 * @param int $width The screen width in pixels (0-65535).
	 * @param int $height The screen height in pixels (0-65535).
	 * @throws TInvalidDataValueException When either does not fit its two bytes; the size
	 *   is left as it was.
	 */
	public function setScreenSize(int $width, int $height): void
	{
		static::FrameClass::assertFieldRange('screen width', $width, 0xFFFF);
		static::FrameClass::assertFieldRange('screen height', $height, 0xFFFF);
		$this->setWidthDirect($width);
		$this->setHeightDirect($height);
	}

	//
	// ─── Blocks, frames, and extensions ──────────────────────────────────────
	//

	/**
	 * Returns the whole block stream in file order.
	 * @return array<int, TGIFExtension|TGIFFrame> The frames and extensions.
	 */
	public function getBlocks(): array
	{
		return $this->_blocks;
	}

	/**
	 * Replaces the whole block stream.
	 * @param array<int, TGIFExtension|TGIFFrame> $value The frames and extensions, in order.
	 * @throws TInvalidDataTypeException When a value is neither a {@see TGIFFrame} nor a
	 *   {@see TGIFExtension}; the blocks the file has are left as they are.
	 */
	public function setBlocks(array $value): void
	{
		foreach ($value as $block) {
			if (!$block instanceof TGIFFrame && !$block instanceof TGIFExtension) {
				throw new TInvalidDataTypeException('gif_block_invalid', get_debug_type($block));
			}
		}
		$this->_blocks = array_values($value);
		$this->_frames = null;
	}

	/**
	 * Returns the frames in file order.  The list is made once and kept until the block
	 * stream changes: made for every call, a loop over the frames by index went through
	 * the whole stream for each of them.
	 * @return array<int, TGIFFrame> The frames.
	 */
	public function getFrames(): array
	{
		return $this->_frames ??= array_values(array_filter($this->_blocks, fn ($b) => $b instanceof TGIFFrame));
	}

	/**
	 * Returns the frame count.
	 * @return int The number of frames.
	 */
	public function getFrameCount(): int
	{
		return count($this->getFrames());
	}

	/**
	 * Indicates whether the file holds more than one frame.
	 * @return bool Whether the GIF is animated.
	 */
	public function getIsAnimated(): bool
	{
		return $this->getFrameCount() > 1;
	}

	/**
	 * Returns one frame.
	 * @param int $index The zero-based frame index.
	 * @return ?TGIFFrame The frame, or null when the index is out of range.
	 */
	public function getFrame(int $index): ?TGIFFrame
	{
		return $this->getFrames()[$index] ?? null;
	}

	/**
	 * Appends a frame to the block stream.  Where the blocks end on a graphic control that no
	 * image followed, and the frame has none of its own, the control is the frame's once the
	 * file is read again, also with a plain text extension between them.
	 * @param TGIFFrame $frame The frame.
	 */
	public function addFrame(TGIFFrame $frame): void
	{
		$this->_blocks[] = $frame;
		$this->_frames = null;
	}

	/**
	 * Removes one frame.
	 * @param int $index The zero-based frame index.
	 * @return bool Whether a frame was removed.
	 */
	public function removeFrame(int $index): bool
	{
		$frame = $this->getFrame($index);
		if ($frame === null) {
			return false;
		}
		$at = array_search($frame, $this->_blocks, true);
		unset($this->_blocks[$at]);
		$this->setBlocks($this->_blocks);
		return true;
	}

	/**
	 * Appends an extension to the block stream.
	 * @param TGIFExtension $extension The extension.
	 */
	public function addExtension(TGIFExtension $extension): void
	{
		$this->_blocks[] = $extension;
		$this->_frames = null;
	}

	/**
	 * Returns the extensions in file order, optionally of one label.
	 * @param ?int $label The extension label to filter by, or null for all.
	 * @return array<int, TGIFExtension> The extensions.
	 */
	public function getExtensions(?int $label = null): array
	{
		return array_values(array_filter(
			$this->_blocks,
			fn ($b) => $b instanceof TGIFExtension && ($label === null || $b->getLabel() === $label)
		));
	}

	/**
	 * Returns the first application extension of an identity.
	 * @param string $identity The 11-byte identity (e.g. {@see XmpIdentity}), case-sensitive.
	 * @return ?TGIFExtension The extension, or null when absent.
	 */
	public function getApplicationExtension(string $identity): ?TGIFExtension
	{
		foreach ($this->getExtensions(TGIFBlockType::ApplicationLabel) as $extension) {
			if ($extension->getApplicationIdentifier() === $identity) {
				return $extension;
			}
		}
		return null;
	}

	//
	// ─── Comments and the loop count ─────────────────────────────────────────
	//

	/**
	 * Returns every comment extension's text, in file order.
	 * @return array<int, string> The comments.
	 */
	public function getComments(): array
	{
		return array_map(
			fn (TGIFExtension $e) => $e->getData(),
			$this->getExtensions(TGIFBlockType::CommentLabel)
		);
	}

	/**
	 * Appends a comment extension.
	 * @param string $text The comment text.
	 */
	public function addComment(string $text): void
	{
		$this->addExtension(static::ExtensionClass::comment($text));
	}

	/**
	 * Returns the bytes after the trailer, where a decoder of this image does not look —
	 * typically an appended file.
	 * @return string The trailing bytes, or '' when there are none.
	 */
	public function getTrailingData(): string
	{
		return $this->_trailingBytes;
	}

	/**
	 * Removes the bytes after the trailer ({@see getTrailingData()}).
	 * {@see clearPrivateData()} does this when {@see TPrivacyCategory::TrailingData} is
	 * asked for, as it is by default, since no carrier reaches what they hold.
	 * @return bool Whether anything was removed.
	 */
	public function removeTrailingData(): bool
	{
		$removed = $this->_trailingBytes !== '';
		$this->_trailingBytes = '';
		return $removed;
	}

	/**
	 * Extends {@see clearPrivateData()} to the carriers only a GIF has: the comment
	 * extensions, free text that often names people and places
	 * ({@see TPrivacyCategory::Description}).  The XMP and ICC application extensions are
	 * reached through the shared carriers; the loop count and graphic controls describe the
	 * animation, not a person, and stay.  What the file holds and this class does not read
	 * is removed by its own flags ({@see findUnreadData()}).
	 * @param int $types The {@see TPrivacyCategory} flags to remove.
	 * @return int The number of comment extensions removed.
	 */
	protected function clearFormatPrivateData(int $types): int
	{
		$removed = 0;
		if (($types & TPrivacyCategory::Description) === 0) {
			return 0;
		}
		$kept = [];
		foreach ($this->_blocks as $block) {
			if ($block instanceof TGIFExtension && $block->getLabel() === TGIFBlockType::CommentLabel) {
				$removed++;
			} else {
				$kept[] = $block;
			}
		}
		$this->setBlocks($kept);
		return $removed;
	}

	/**
	 * Removes identifying information from the whole file ({@see TImageFile::clearPrivateData()}).
	 * The flags are noted for as long as the scrub lasts, so that it does only the work
	 * they ask for: the image data is measured only for {@see TPrivacyCategory::UnknownBlock}.
	 * @param int $types The {@see TPrivacyCategory} flags to remove. Default {@see TPrivacyCategory::All}.
	 * @return int The number of carriers, records and blocks removed.
	 */
	public function clearPrivateData(int $types = TPrivacyCategory::All): int
	{
		$this->_asked = $types;
		try {
			return parent::clearPrivateData($types);
		} finally {
			$this->_asked = null;
		}
	}

	/**
	 * Reports what the file holds that the library does not read
	 * ({@see TImageFile::getUnreadData()}), and what it could not judge, which is reported
	 * and not removed, being the picture.  `image data not measured` are the frames past
	 * the image data that one report measures ({@see setMaxLzwWork()}) and the frames whose
	 * data does not say where the picture ends ({@see TGIFFrame::getIsMeasurable()}): what
	 * such a frame holds after its picture, if anything, stays, and so do the colors of the
	 * table it uses.  `colors not judged` are the ones no pixel was found drawn in, of a
	 * table used by a frame that ends before its last pixel, or that holds a code standing
	 * for nothing: decoders fill the rest, and read such a code, as they choose, so whether
	 * one of those colors is shown is not known.
	 * @param int $types The {@see TPrivacyCategory::Unread} kinds to report. Default all three.
	 * @return array<string, string> What is unread, by name, with what it is and its size.
	 */
	public function getUnreadData(int $types = TPrivacyCategory::Unread): array
	{
		$this->_asked = $types;
		$this->takeUnjudged();
		try {
			$unread = parent::getUnreadData($types);
		} finally {
			$this->_asked = null;
		}
		['over' => $over, 'lost' => $lost, 'tables' => $tables, 'colors' => $colors] = $this->takeUnjudged();
		$frames = [];
		if ($over > 0) {
			$frames[] = sprintf('%d frame%s past the %d bytes of image data that are measured in one file, which setMaxLzwWork() raises', $over, $over === 1 ? '' : 's', $this->getMaxLzwWork());
		}
		if ($lost > 0) {
			$frames[] = sprintf('%d frame%s holding a code that stands for nothing, and not saying where %s picture ends', $lost, $lost === 1 ? '' : 's', $lost === 1 ? 'its' : 'their');
		}
		if ($frames !== []) {
			$whose = $over + $lost === 1 ? 'its' : 'their';
			$unread['image data not measured'] = sprintf('%s: kept, with whatever follows the end of %s picture and every color of %s table', implode(', and ', $frames), $whose, $whose);
		}
		if ($tables > 0) {
			$unread['colors not judged'] = sprintf('%d entr%s of %d color table%s that no pixel was found drawn in, used by a frame that ends before its last pixel or holds a code that stands for nothing: kept', $colors, $colors === 1 ? 'y' : 'ies', $tables, $tables === 1 ? '' : 's');
		}
		return $unread;
	}

	/**
	 * Answers what the last measuring could not judge, and forgets it: it is of one report.
	 * @return array{over: int, lost: int, tables: int, colors: int} The counts.
	 */
	private function takeUnjudged(): array
	{
		$unjudged = $this->_unjudged;
		$this->_unjudged = self::NothingUnjudged;
		return $unjudged;
	}

	/**
	 * Finds what a GIF holds that this class does not read: the bytes after the trailer,
	 * the extensions that are, or may be, metadata ({@see classifyUnreadBlocks()}), what
	 * the blocks that stay hold past their definitions ({@see findExcess()}), and the
	 * colors of a table no pixel is drawn in ({@see findUnusedColors()}), which are zeroed
	 * where they lie: the table keeps its length, and every index its place.
	 * @return array<string, array{0: int, 1: string, 2: \Closure}> By name: the flag, what
	 *   it is and how much, and a function that removes it.
	 */
	protected function findUnreadData(): array
	{
		$found = [];
		$trailing = strlen($this->getTrailingData());
		if ($trailing > 0) {
			$found['data after the trailer'] = [
				TPrivacyCategory::TrailingData,
				sprintf('%d bytes where no decoder of the picture looks', $trailing),
				fn () => $this->removeTrailingData(),
			];
		}
		$kinds = [];
		$whole = $this->classifyUnreadBlocks();
		foreach ($whole as $index => [$name, $category, $what]) {
			$kinds[$name] ??= [$category, $what, 0, 0, []];
			$kinds[$name][2]++;
			$kinds[$name][3] += strlen($this->_blocks[$index]->getData());
			$kinds[$name][4][spl_object_id($this->_blocks[$index])] = $this->_blocks[$index];
		}
		foreach ($kinds as $name => [$category, $what, $count, $bytes, $blocks]) {
			// The blocks that were found, and not the ones that would be told apart when the
			// function is called: by then the packet or the profile ahead of a second copy
			// may be gone, the copy the first of its kind, and a scrub of everything would
			// have left it for the next one to find.
			$found[$name] = [$category, self::describeUnread($count, 'extension', $bytes, $what), function () use ($blocks): void {
				$this->setBlocks(array_filter($this->_blocks, static fn ($block): bool => !isset($blocks[spl_object_id($block)])));
			}];
		}
		// The frames are measured only for a report or a scrub of what lies past the
		// picture, and only as far as the work the file is given reaches.
		$measured = $this->_asked === null || ($this->_asked & TPrivacyCategory::UnknownBlock) ? $this->findMeasuredFrames() : [];
		$kinds = [];
		foreach ($this->findExcess($whole, $measured) as [$name, $noun, $what, $bytes]) {
			$kinds[$name] ??= [$noun, $what, 0, 0];
			$kinds[$name][2]++;
			$kinds[$name][3] += $bytes;
		}
		foreach ($kinds as $name => [$noun, $what, $count, $bytes]) {
			$found[$name] = [TPrivacyCategory::UnknownBlock, self::describeUnread($count, $noun, $bytes, $what), function () use ($name, $measured): void {
				foreach ($this->findExcess($this->classifyUnreadBlocks(), $measured) as [$kind, , , , $remove]) {
					if ($kind === $name) {
						$remove();
					}
				}
			}];
		}
		$unused = $this->findUnusedColors($measured);
		if ($unused !== []) {
			$entries = array_sum(array_map(static fn (array $table): int => strlen($table[1]), $unused));
			$found['colors no pixel uses'] = [
				TPrivacyCategory::UnknownBlock,
				self::describeUnread(count($unused), 'color table', 3 * $entries, sprintf('%d entr%s that no pixel of the picture is drawn in, nor the background or a transparent color named', $entries, $entries === 1 ? 'y' : 'ies')),
				function () use ($unused): void {
					foreach ($unused as [$frame, $indexes]) {
						$table = $frame === null ? (string) $this->_globalColorTable : (string) $frame->getLocalColorTable();
						foreach (unpack('C*', $indexes) as $index) {
							$table[3 * $index] = $table[3 * $index + 1] = $table[3 * $index + 2] = "\0";
						}
						if ($frame === null) {
							$this->_globalColorTable = $table;
						} else {
							$frame->setLocalColorTable($table);
						}
					}
				},
			];
		}
		return $found;
	}

	/**
	 * Says which frames are measured: in the order they stand, each whose data the work
	 * left to the file still covers ({@see getMaxLzwWork()}), but for one whose data does
	 * not say where the picture ends ({@see TGIFFrame::getIsMeasurable()}).  The others are
	 * counted for {@see getUnreadData()}.
	 * @return array<int, TGIFFrame> The frames, by their object ids.
	 */
	protected function findMeasuredFrames(): array
	{
		$measured = [];
		$this->_unjudged = self::NothingUnjudged;
		$work = $this->getMaxLzwWork();   // one for the file: every frame draws on it
		foreach ($this->getFrames() as $frame) {
			$cost = $frame->getMeasureWork();
			if ($cost > $work) {
				$this->_unjudged['over']++;
				continue;
			}
			$work -= $cost;
			if (!$frame->getIsMeasurable()) {
				$this->_unjudged['lost']++;
				continue;
			}
			$measured[spl_object_id($frame)] = $frame;
		}
		return $measured;
	}

	/**
	 * Finds the entries of the color tables that no pixel is drawn in.  A table is the
	 * colors a picture may use, and an entry none of its pixels is drawn in is shown by
	 * no decoder: it can hold any three bytes at all.  The global table is judged by
	 * every frame that has no table of its own, with the background color, and each
	 * local table by its frame, and a transparent index counts as used in the table it
	 * names a color of.  A table is judged only where each frame that uses it was
	 * measured and draws every one of its pixels; and entries already zero hold nothing.
	 * One left unjudged for a frame that ends early, or that holds a code standing for
	 * nothing ({@see TGIFFrame::getUsedIndexes()}), is counted for {@see getUnreadData()},
	 * and one left for a frame that was not measured is named with that frame.
	 * @param array<int, TGIFFrame> $measured The frames that are measured, by their object ids.
	 * @return array<int, array{0: ?TGIFFrame, 1: string}> For each table with such entries,
	 *   the frame it is the local table of, or null for the global table, and the indexes
	 *   of those entries, a byte each: as lists of numbers they were five times the tables.
	 */
	private function findUnusedColors(array $measured): array
	{
		$unused = [];
		$global = [$this->_backgroundIndex => true];
		$known = true;    // whether every frame drawn in the global table was measured
		$whole = true;    // and draws every one of its pixels
		foreach ($this->getFrames() as $frame) {
			$local = $frame->getLocalColorTable();
			if (!isset($measured[spl_object_id($frame)])) {
				$known = $known && $local !== null;
				continue;
			}
			$draws = $frame->getUsedIndexes() !== null;
			$used = array_fill_keys((array) $frame->getUsedIndexes(true), true);
			if (($transparent = $frame->getTransparentIndex()) !== null) {
				$used[$transparent] = true;
			}
			if ($local === null) {
				$global += $used;
				$whole = $whole && $draws;
			} elseif (($entries = self::unusedEntries($local, $used)) !== '') {
				$draws ? $unused[] = [$frame, $entries] : $this->countUnjudged($entries);
			}
		}
		if ($known && ($entries = self::unusedEntries((string) $this->_globalColorTable, $global)) !== '') {
			$whole ? array_unshift($unused, [null, $entries]) : $this->countUnjudged($entries);
		}
		return $unused;
	}

	/**
	 * Counts the entries of a color table that no pixel was found drawn in, where a frame
	 * that uses it leaves it unsaid whether one is.
	 * @param string $entries The indexes of the entries, a byte each.
	 */
	private function countUnjudged(string $entries): void
	{
		$this->_unjudged['tables']++;
		$this->_unjudged['colors'] += strlen($entries);
	}

	/**
	 * Lists the entries of a color table that are not used and hold a color other than black.
	 * @param string $table The table as RGB triplets.
	 * @param array<int, bool> $used The indexes that are used, as keys.
	 * @return string The indexes of the entries that are not, ascending, a byte each.
	 */
	private static function unusedEntries(string $table, array $used): string
	{
		$entries = '';
		for ($index = 0, $count = intdiv(strlen($table), 3); $index < $count; $index++) {
			if (!isset($used[$index]) && substr_compare($table, "\0\0\0", 3 * $index, 3) !== 0) {
				$entries .= chr($index);
			}
		}
		return $entries;
	}

	/**
	 * Lists the carriers beside the ones the accessors read: an XMP packet after the
	 * first, and the record sets ImageMagick writes in extensions of its own.  No more
	 * than {@see TImageFile::MaxFurtherCopies} are listed, since that many are read, and
	 * each with a function that reads its bytes: a file may hold as many extensions as
	 * the part ceiling allows, and a row and a copy of the bytes for every one of them is
	 * memory no ceiling had counted.  The ones past those stay unread carriers
	 * ({@see classifyUnreadBlocks()}).
	 * @return array<int, array{0: string, 1: \Closure, 2: \Closure}> The copies by the place
	 *   of each, as {@see TImageFile::findFurtherCopies()} gives them.
	 */
	protected function findFurtherCopies(): array
	{
		$copies = [];
		$seen = false;
		foreach ($this->_blocks as $index => $block) {
			if (count($copies) >= static::MaxFurtherCopies) {
				break;
			}
			$identity = $block instanceof TGIFExtension ? (string) $block->getApplicationIdentifier() : '';
			$kind = self::ForeignCarrierIdentities[$identity] ?? ($seen && $identity === self::XmpIdentity ? 'XMP' : null);
			$seen = $seen || $identity === self::XmpIdentity;
			if ($kind === null) {
				continue;
			}
			$copies[$index] = [$kind, static fn (): string => $block->getApplicationData(), function (string $bytes) use ($block, $identity, $kind): void {
				if ($bytes === '') {
					// A carrier cleaned of all it held is removed: written back empty, it
					// would read as an extension that is no carrier at all.
					$this->setBlocks(array_filter($this->_blocks, static fn ($other): bool => $other !== $block));
					return;
				}
				// The block is changed where it stands, so the places of the others hold.
				$written = $kind === 'XMP' ? static::ExtensionClass::rawApplication($identity, $bytes) : static::ExtensionClass::application($identity, $bytes);
				$block->setSubBlocks($written->getSubBlocks());
				$block->setIsRaw($written->getIsRaw());
			}];
		}
		return $copies;
	}

	/**
	 * Says which blocks are extensions a scrub removes whole.  The first XMP packet and
	 * the first color profile are read, and so is the loop count, which is the animation's:
	 * a loop extension beside the ones that are kept ({@see findKeptLoopExtensions()}) is a
	 * block of unknown purpose.  An extension after the first of an identity read only once
	 * is an unread carrier, as are the record sets ImageMagick writes in extensions of its
	 * own past the ones that are read; any other application's extension is a block of
	 * unknown purpose, and so is one that names no application at all, its first sub-block
	 * being shorter than a name.
	 * So is a plain text extension -- text the format would have drawn over the picture,
	 * which no reader in use draws -- a graphic control that no image follows, and an
	 * extension under a label the format does not define.
	 * @return array<int, array{0: string, 1: int, 2: string}> By the block's place in the
	 *   stream: the name of its kind, the {@see TPrivacyCategory::Unread} flag, and what
	 *   it is.
	 */
	protected function classifyUnreadBlocks(): array
	{
		$unread = [];
		$seen = [];
		// The second copies that are read are cleaned by category, and are not unread.
		$further = $this->findReadCopies();
		$loops = $this->findKeptLoopExtensions();
		foreach ($this->_blocks as $index => $block) {
			if (!$block instanceof TGIFExtension || $block->getLabel() === TGIFBlockType::CommentLabel) {
				continue;
			}
			$identity = $block->getApplicationIdentifier();
			if (!$block->getIsApplication()) {
				$unread[$index] = match ($block->getLabel()) {
					TGIFBlockType::PlainTextLabel => ['plain text extensions', TPrivacyCategory::UnknownBlock, 'text the format would draw over the picture, and no reader in use does'],
					TGIFBlockType::GraphicControlLabel => ['graphic control extensions with no image', TPrivacyCategory::UnknownBlock, 'a control block that no image follows'],
					default => ['extensions of unknown purpose', TPrivacyCategory::UnknownBlock, 'under a label the format does not define'],
				};
			} elseif ($identity === null) {
				$unread[$index] = ['application extensions of unknown purpose', TPrivacyCategory::UnknownBlock, 'not an application this library knows'];
			} elseif (in_array($identity, self::ReadIdentities, true)) {
				if (isset($seen[$identity]) && !isset($further[$index])) {
					$unread[$index] = ['metadata extensions not read', TPrivacyCategory::UnreadCarrier, 'a second copy, or another tool\'s own form of a carrier'];
				}
				$seen[$identity] = true;
			} elseif (isset(self::ForeignCarrierIdentities[$identity])) {
				if (!isset($further[$index])) {
					$unread[$index] = ['metadata extensions not read', TPrivacyCategory::UnreadCarrier, 'a second copy, or another tool\'s own form of a carrier'];
				}
			} elseif (!in_array($identity, self::AnimationIdentities, true)) {
				$unread[$index] = ['application extensions of unknown purpose', TPrivacyCategory::UnknownBlock, 'not an application this library knows'];
			} elseif (!in_array($block, $loops, true)) {
				$unread[$index] = ['loop extensions the loop count is not read from', TPrivacyCategory::UnknownBlock, 'a further statement of how the animation loops'];
			}
		}
		return $unread;
	}

	/**
	 * Finds what the blocks that stay hold past their definitions.  A block is kept for
	 * what it is -- the loop count, the color profile, a frame -- and that says nothing
	 * of bytes it has room for and no use: text after the eleven bytes that name an
	 * application, sub-blocks a loop extension does not define, bytes after the length a
	 * profile states, a graphic control longer than its four bytes, the color index of one
	 * that names no transparent color, and whatever follows the end of a frame's picture in
	 * its own sub-blocks.  No decoder reads any of it, so
	 * each is an unknown block, and removing it writes the block as its definition has it.
	 * @param array<int, mixed> $whole The blocks a scrub removes whole
	 *   ({@see classifyUnreadBlocks()}), which are not looked into.
	 * @param array<int, TGIFFrame> $measured The frames whose image data is measured, by
	 *   their object ids ({@see findMeasuredFrames()}); what follows the picture of any
	 *   other is not looked for.
	 * @return array<int, array{0: string, 1: string, 2: string, 3: int, 4: \Closure}> For
	 *   each: the name of its kind, what one block of that kind is called, what the bytes
	 *   are, how many there are, and a function that removes them.
	 */
	protected function findExcess(array $whole, array $measured): array
	{
		$excess = [];
		$profile = $this->getApplicationExtension(self::ICCIdentity);
		foreach ($this->_blocks as $index => $block) {
			if ($block instanceof TGIFFrame) {
				if (($bytes = $block->getGraphicControlExcess()) > 0) {
					$excess[] = ['graphic control extensions longer than the format defines', 'extension', 'past the four bytes that say how a frame is shown', $bytes, static fn () => $block->trimGraphicControl()];
				}
				if ($block->getSpareTransparentIndex() !== 0) {
					$excess[] = ['transparent color indexes that name no color', 'extension', 'in a control that states there is no transparent color', 1, static fn () => $block->clearSpareTransparentIndex()];
				}
				if (isset($measured[spl_object_id($block)]) && ($bytes = $block->getDataExcess()) > 0) {
					$excess[] = ['bytes after the image data', 'frame', 'in the sub-blocks of the picture, past where it ends', $bytes, static fn () => $block->trimData()];
				}
				continue;
			}
			$identity = $block->getApplicationIdentifier();
			if ($identity === null || isset($whole[$index])) {
				continue;
			}
			$subBlocks = $block->getSubBlocks();
			if (strlen($subBlocks[0]) > self::IdentityLength) {
				$excess[] = ['bytes after an application identity', 'extension', 'in the sub-block that names the application, past the eleven bytes of its name', strlen($subBlocks[0]) - self::IdentityLength, static function () use ($block): void {
					$named = $block->getSubBlocks();
					$named[0] = substr($named[0], 0, self::IdentityLength);
					$block->setSubBlocks($named);
				}];
			}
			$data = array_slice($subBlocks, 1);
			$length = strlen(implode('', $data));
			$defined = null;
			if (in_array($identity, self::AnimationIdentities, true)) {
				$defined = self::definedLoopBlocks($data);
				$what = ['loop extensions holding more than the loop', 'sub-blocks the application does not define'];
			} elseif ($block === $profile && static::IccClass::parse($block->getApplicationData()) !== null) {
				$defined = static::ExtensionClass::truncateSubBlocks($data, self::profileLength($block->getApplicationData()));
				$what = ['bytes after the color profile', 'past the length the profile states'];
			}
			if ($defined !== null && ($bytes = $length - strlen(implode('', $defined))) > 0) {
				$excess[] = [$what[0], 'extension', $what[1], $bytes, static fn () => $block->setSubBlocks([$block->getSubBlocks()[0], ...$defined])];
			}
		}
		return $excess;
	}

	/**
	 * Returns the sub-blocks of a loop extension that its application defines: the loop
	 * count (a 1 and two bytes) and the buffer size (a 2 and four), the first of each, and
	 * of each no more than that.  The count again, once, after a buffer size that follows it
	 * is kept as well ({@see setLoopCount()} writes it for the readers that take the last
	 * sub-block); one that states another number there is none of the definition.
	 * @param array<int, string> $subBlocks The sub-blocks after the identity.
	 * @return array<int, string> What of them is to its definition.
	 */
	private static function definedLoopBlocks(array $subBlocks): array
	{
		$defined = [];
		foreach ($subBlocks as $block) {
			$kind = ord($block[0] ?? "\0");
			$length = self::LoopBlockLengths[$kind] ?? PHP_INT_MAX;
			if (strlen($block) < $length) {
				continue;
			}
			$block = substr($block, 0, $length);
			if (!isset($defined[$kind])) {
				$defined[$kind] = $block;
			} elseif (array_keys($defined) === [1, 2] && $block === $defined[1]) {
				$defined[] = $block;
			}
		}
		return array_values($defined);
	}

	/**
	 * Finds the sub-block of a loop extension that states the loop count: the first that
	 * begins with a 1 and holds the two bytes of a count.  The buffer size may lie before it.
	 * @param TGIFExtension $extension The extension.
	 * @return ?int The place of the sub-block among the extension's, or null where none does.
	 */
	private static function findLoopCount(TGIFExtension $extension): ?int
	{
		foreach ($extension->getSubBlocks() as $index => $block) {
			if ($index > 0 && self::statesLoopCount($block)) {
				return $index;
			}
		}
		return null;
	}

	/**
	 * Tells whether a sub-block of a loop extension states a loop count.
	 * @param string $block The sub-block.
	 * @return bool Whether it begins with a 1 and holds the two bytes of a count.
	 */
	private static function statesLoopCount(string $block): bool
	{
		return strlen($block) >= self::LoopBlockLengths[1] && $block[0] === "\x01";
	}

	/**
	 * Tells whether a loop extension holds a buffer size.
	 * @param array<int, string> $subBlocks The sub-blocks of the extension.
	 * @return bool Whether one begins with a 2 and holds the four bytes of a size.
	 */
	private static function holdsBufferSize(array $subBlocks): bool
	{
		foreach ($subBlocks as $block) {
			if (strlen($block) >= self::LoopBlockLengths[2] && $block[0] === "\x02") {
				return true;
			}
		}
		return false;
	}

	/**
	 * Lists the extensions that state how the animation loops ({@see AnimationIdentities}).
	 * @return array<int, TGIFExtension> The extensions, in the order of the file.
	 */
	private function findLoopExtensions(): array
	{
		$loops = [];
		foreach ($this->getExtensions(TGIFBlockType::ApplicationLabel) as $extension) {
			if (in_array($extension->getApplicationIdentifier(), self::AnimationIdentities, true)) {
				$loops[] = $extension;
			}
		}
		return $loops;
	}

	/**
	 * Finds the extension the loop count is read from.  A file may hold several that do not
	 * agree, and ImageMagick and ImageIO each show the count of the last `NETSCAPE2.0` one,
	 * and read `ANIMEXTS1.0` not at all: so it is the last of the first identity to state a
	 * count, else the last of the second, and where none states one the last there is.
	 * @return ?TGIFExtension The extension, or null when the file holds none.
	 */
	private function findLoopExtension(): ?TGIFExtension
	{
		$found = null;
		$rank = 0;
		foreach ($this->findLoopExtensions() as $extension) {
			$own = (self::findLoopCount($extension) !== null ? 2 : 0) + ($extension->getApplicationIdentifier() === self::NetscapeIdentity ? 1 : 0);
			if ($own >= $rank) {
				$found = $extension;
				$rank = $own;
			}
		}
		return $found;
	}

	/**
	 * Lists the loop extensions a scrub keeps: the one the loop count is read from, and
	 * where that is an `ANIMEXTS1.0` one the last `NETSCAPE2.0` one that holds something
	 * its application defines, which is a buffer size.  ImageIO reads only that one, and
	 * takes the buffer size for a count, so an animation it loops would play once.
	 * @return array<int, TGIFExtension> The extensions, none to two of them.
	 */
	private function findKeptLoopExtensions(): array
	{
		$loop = $this->findLoopExtension();
		$beside = null;
		if ($loop !== null && $loop->getApplicationIdentifier() !== self::NetscapeIdentity) {
			foreach ($this->findLoopExtensions() as $extension) {
				if ($extension->getApplicationIdentifier() === self::NetscapeIdentity && self::definedLoopBlocks(array_slice($extension->getSubBlocks(), 1)) !== []) {
					$beside = $extension;
				}
			}
		}
		return array_values(array_filter([$loop, $beside]));
	}

	/**
	 * Returns the animation loop count, from the `NETSCAPE2.0` application extension or the
	 * `ANIMEXTS1.0` one that means the same.  Of several that state one, the count is the
	 * one decoders show ({@see findLoopExtension()}).
	 * @return ?int The loop count (0 meaning forever), or null when the file plays once.
	 */
	public function getLoopCount(): ?int
	{
		$extension = $this->findLoopExtension();
		$at = $extension === null ? null : self::findLoopCount($extension);
		return $at === null ? null : unpack('v', $extension->getSubBlocks()[$at], 1)[1];
	}

	/**
	 * Sets (or removes, when null) the animation loop count.  ImageIO takes the first
	 * sub-block of the last `NETSCAPE2.0` extension for the count, whatever it is, and like
	 * ImageMagick reads no other identity, where others read `ANIMEXTS1.0` as well.  So the
	 * last `NETSCAPE2.0` extension states the count ahead of all else it holds, one of its
	 * own being written ahead of the first frame where the file has none, and every other
	 * extension that states a count states this one.  ImageMagick takes the last sub-block
	 * instead: where that extension holds a buffer size, which then follows the count, the
	 * count is stated once more at its end.  What else they hold stays, and a file that
	 * states the count in this way already is not changed.
	 * @param ?int $value The loop count (0 meaning forever, up to 65535), or null to play
	 *   once, which removes every extension that says how the animation loops.
	 * @throws TInvalidDataValueException When the count does not fit its two bytes: written
	 *   masked, 65,536 loops were none, which loops forever.
	 */
	public function setLoopCount(?int $value): void
	{
		if ($value !== null) {
			static::FrameClass::assertFieldRange('loop count', $value, 0xFFFF);
		}
		$loops = $this->findLoopExtensions();
		if ($value === null) {
			$gone = array_flip(array_map(spl_object_id(...), $loops));
			$this->setBlocks(array_filter($this->_blocks, static fn ($block): bool => !isset($gone[spl_object_id($block)])));
			return;
		}
		$count = "\x01" . pack('v', $value);
		$shown = null;
		foreach ($loops as $extension) {
			$shown = $extension->getApplicationIdentifier() === self::NetscapeIdentity ? $extension : $shown;
		}
		foreach ($loops as $extension) {
			$blocks = $extension->getSubBlocks();
			$at = self::findLoopCount($extension);
			if ($extension === $shown && $at !== 1) {
				$first = $at === null ? [$count] : array_splice($blocks, $at, 1);
				array_splice($blocks, 1, 0, $first);
			}
			foreach ($blocks as $index => $block) {
				if ($index > 0 && self::statesLoopCount($block)) {
					$blocks[$index] = substr_replace($block, $count, 0, strlen($count));
				}
			}
			if ($extension === $shown && self::holdsBufferSize($blocks) && !str_starts_with(end($blocks), $count)) {
				$blocks[] = $count;
			}
			$extension->setSubBlocks($blocks);
		}
		if ($shown !== null) {
			return;
		}
		$extension = static::ExtensionClass::application(self::NetscapeIdentity, $count);
		// The loop block belongs before the first frame.
		$at = count($this->_blocks);
		foreach ($this->_blocks as $index => $block) {
			if ($block instanceof TGIFFrame) {
				$at = $index;
				break;
			}
		}
		array_splice($this->_blocks, $at, 0, [$extension]);
		$this->_frames = null;
	}

	//
	// ─── Raster conversion ───────────────────────────────────────────────────
	//

	/**
	 * Returns the color table a frame renders against: its own when it has one,
	 * otherwise the file's global table.
	 * @param int $index The zero-based frame index.
	 * @return ?string The table as RGB triplets, or null when neither table exists.
	 */
	public function getFramePalette(int $index): ?string
	{
		$frame = $this->getFrame($index);
		return $frame?->getLocalColorTable() ?? $this->_globalColorTable;
	}

	/**
	 * Renders one frame.
	 * @param int $index The zero-based frame index.
	 * @param ?string $mode The graphics library name, or null for the default.
	 * @throws TInvalidDataValueException When the file has no frame of that index.
	 * @throws TIOException When the file gives the frame no color table or
	 *   no pixels, its data does not decode, or the frame was left in its source by a lazy
	 *   read and is longer than may be read whole.
	 * @throws TIOException When the graphics library cannot build the image.
	 * @return \GdImage|\Imagick The rendered frame.
	 */
	public function getFrameImage(int $index, ?string $mode = null): \GdImage|\Imagick
	{
		$frame = $this->getFrame($index);
		if ($frame === null) {
			throw new TInvalidDataValueException('gif_frame_unknown', $index);
		}
		$palette = $this->getFramePalette($index);
		if ($palette === null) {
			// What the file lacks, not what the caller passed: refused as data is.
			throw new TIOException('gif_invalid', sprintf('frame %d has neither a local color table nor a global one to render against', $index));
		}
		return $frame->getImage($palette, $mode);
	}

	/**
	 * Returns the first frame, the still image a non-animated GIF holds.  A file opened
	 * with {@see fromStreamLazy()} gives the same picture: the frame's data is read from
	 * the source for it.
	 * @param ?string $mode The graphics library name, or null for the default.
	 * @throws TIOException When the file holds no frame, or the frame cannot
	 *   be rendered ({@see getFrameImage()}).
	 * @throws TIOException When the graphics library cannot build the image.
	 * @return \GdImage|\Imagick The rendered image.
	 */
	public function getImage(?string $mode = null): \GdImage|\Imagick
	{
		if ($this->getFrameCount() === 0) {
			throw new TIOException('gif_invalid', 'the file holds no image');
		}
		return $this->getFrameImage(0, $mode);
	}

	/**
	 * Replaces the image with a single quantized frame, keeping every extension — the
	 * comments, the loop count, the XMP packet, and the ICC profile — and the logical
	 * screen's own fields.
	 * @param \GdImage|\Imagick $image The source image.
	 */
	public function setImage(\GdImage|\Imagick $image): void
	{
		[$width, $height] = static::GraphicsClass::getSize($image);
		[$palette, $pixels] = static::GraphicsClass::paletteQuantize($image);

		$this->setScreenSize($width, $height);
		$this->setGlobalColorTable($palette);

		$frame = new (static::FrameClass)();
		$frame->setWidth($width);
		$frame->setHeight($height);
		$frame->setMinCodeSize(TGIFFrame::minCodeSizeFor($palette));
		$frame->setPixels($pixels);

		// The extensions stay, in order; every frame is replaced by the one new frame.  A
		// graphic control that no image followed would become the new frame's, and goes.
		$blocks = array_filter($this->_blocks, fn ($block): bool => $block instanceof TGIFExtension && $block->getLabel() !== TGIFBlockType::GraphicControlLabel);
		$blocks[] = $frame;
		$this->setBlocks($blocks);
		$this->setBytesDirect($this->compose());
	}

	//
	// ─── Metadata carriers ───────────────────────────────────────────────────
	//

	/**
	 * Returns the XMP packet text of the `XMP DataXMP` application extension.
	 * @return ?string The packet text, or null when absent.
	 */
	public function getXmpText(): ?string
	{
		$data = $this->getApplicationExtension(self::XmpIdentity)?->getApplicationData();
		return $data === '' ? null : $data;
	}

	/**
	 * Sets (or removes, when null) the XMP packet, written as the `XMP DataXMP`
	 * application extension: the packet verbatim, ended by the magic trailer that lets a
	 * reader which knows nothing of XMP skip the block.
	 * @param ?string $xmp The packet text, or null to drop the extension.
	 */
	public function setXmpText(?string $xmp): void
	{
		$this->replaceApplicationExtension(
			self::XmpIdentity,
			$xmp === null ? null : static::ExtensionClass::rawApplication(self::XmpIdentity, $xmp),
		);
	}

	/**
	 * Returns the ICC color profile of the `ICCRGBG1012` application extension.
	 * @return ?string The ICC profile bytes, or null when absent.
	 */
	public function getICCProfile(): ?string
	{
		$data = $this->getApplicationExtension(self::ICCIdentity)?->getApplicationData();
		return $data === '' ? null : $data;
	}

	/**
	 * Sets (or removes, when null) the ICC color profile, written as the `ICCRGBG1012`
	 * application extension in ordinary data sub-blocks.
	 * @param ?string $profile The ICC profile bytes, or null to drop the extension.
	 */
	public function setICCProfile(?string $profile): void
	{
		$this->replaceApplicationExtension(
			self::ICCIdentity,
			$profile === null ? null : static::ExtensionClass::application(self::ICCIdentity, $profile),
		);
	}

	/**
	 * Returns the IPTC record set, which a GIF cannot carry.
	 * @return ?TIPTC Always null.
	 */
	public function getIPTC(): ?TIPTC
	{
		return null;
	}

	/**
	 * Refuses an IPTC record set: GIF89a defines the Comment, Plain Text, Graphic Control,
	 * and Application extensions, and no application identity carries IIM records.  Rather
	 * than accept data it would drop on {@see save()}, this throws — put the equivalent
	 * properties in {@see setXMP() XMP}, which a GIF does carry.
	 * @param ?TIPTC $iptc The IPTC record set; only null is accepted.
	 * @throws TIOException When an IPTC record set is given.
	 */
	public function setIPTC(?TIPTC $iptc): void
	{
		if ($iptc !== null) {
			throw new TIOException('gif_iptc_unsupported');
		}
	}

	/**
	 * Replaces (or removes, when null) the application extension of an identity, in place
	 * when one is already present so the block order is left alone, and otherwise before
	 * the first frame where a metadata extension belongs.
	 * @param string $identity The 11-byte application identity.
	 * @param ?TGIFExtension $extension The replacement, or null to remove.
	 */
	protected function replaceApplicationExtension(string $identity, ?TGIFExtension $extension): void
	{
		$existing = $this->getApplicationExtension($identity);
		if ($existing !== null) {
			$at = (int) array_search($existing, $this->_blocks, true);
			if ($extension === null) {
				unset($this->_blocks[$at]);
				$this->setBlocks($this->_blocks);
			} else {
				$this->_blocks[$at] = $extension;
			}
			return;
		}
		if ($extension === null) {
			return;
		}
		$this->_frames = null;
		foreach ($this->_blocks as $index => $block) {
			if ($block instanceof TGIFFrame) {
				array_splice($this->_blocks, $index, 0, [$extension]);
				return;
			}
		}
		$this->_blocks[] = $extension;
	}

	/**
	 * Builds a single-frame GIF from an image, quantizing it to a global color table.  The
	 * frame is opaque: the format has one color that is clear and no alpha, and which of
	 * the image's it would be is the caller's to say ({@see TGIFFrame::setTransparentIndex()}).
	 * @param \GdImage|\Imagick $image The source image.
	 * @return static The GIF.
	 */
	public static function fromImage(\GdImage|\Imagick $image): static
	{
		[$width, $height] = static::GraphicsClass::getSize($image);
		[$palette, $pixels] = static::GraphicsClass::paletteQuantize($image);

		$gif = static::fromString(static::blankBytes($width, $height, $palette));
		$frame = new (static::FrameClass)();
		$frame->setWidth($width);
		$frame->setHeight($height);
		$frame->setMinCodeSize(TGIFFrame::minCodeSizeFor($palette));
		$frame->setPixels($pixels);
		$gif->addFrame($frame);
		return $gif;
	}

	/**
	 * Builds the bytes of an empty GIF89a with a global color table and no frames.
	 * @param int $width The logical screen width.
	 * @param int $height The logical screen height.
	 * @param string $palette The global color table as RGB triplets.
	 * @return string The GIF bytes.
	 */
	protected static function blankBytes(int $width, int $height, string $palette): string
	{
		$table = TGIFFrame::normalizeColorTable($palette);
		$packed = 0x80 | (7 << 4) | (TGIFFrame::tableSizeBits($table) & 0x07);
		return self::Signature89a . pack('vv', $width, $height) . chr($packed) . "\x00\x00" . $table . chr(TGIFBlockType::Trailer);
	}

	//
	// ─── Parsing ─────────────────────────────────────────────────────────────
	//

	/**
	 * Walks the GIF block stream.
	 * @throws TIOException When the bytes are not a well-formed GIF.
	 */
	protected function parse(): void
	{
		$bytes = $this->getBytesDirect();
		$len = strlen($bytes);
		if ($len < 13 || !static::isGIF($bytes)) {
			throw new TIOException('gif_invalid', 'missing GIF87a or GIF89a signature');
		}
		$this->_partCount = 0;
		$this->_subBlockCount = 0;
		$this->_partBytes = $len;
		$this->_partLength = null;
		$packed = $this->parseHeader(substr($bytes, 0, 13));

		$i = 13;
		if ($packed & 0x80) {
			$size = 3 * (2 << ($packed & 0x07));
			if ($i + $size > $len) {
				throw new TIOException('gif_invalid', 'the global color table runs past the end of the data');
			}
			$this->_globalColorTable = substr($bytes, $i, $size);
			$i += $size;
		}

		$pending = null;
		$this->_hasTrailer = false;
		while ($i < $len) {
			$marker = ord($bytes[$i]);
			if ($marker === TGIFBlockType::Trailer) {
				$this->_hasTrailer = true;
				$i++;
				break;
			}
			if ($marker === TGIFBlockType::ExtensionIntroducer) {
				$i = $this->parseExtension($bytes, $i, $pending);
				continue;
			}
			if ($marker === TGIFBlockType::ImageSeparator) {
				$i = $this->parseFrame($bytes, $i, $pending);
				continue;
			}
			throw new TIOException('gif_invalid', sprintf("unexpected block marker 0x%02X at offset %d", $marker, $i));
		}
		$this->_trailingBytes = substr($bytes, $i);
		$this->setBlocks($this->_blocks);   // closing the places of the controls their frames took
		$this->_keepsVersion = $this->holdsExtensions();
	}

	/**
	 * Reads the signature and the logical screen descriptor.
	 * @param string $header The first thirteen bytes of the file.
	 * @return int The descriptor's packed field, which says whether a global color table follows and how long it is.
	 */
	private function parseHeader(string $header): int
	{
		$this->_version = substr($header, 0, 6);
		$this->setWidthDirect(unpack('v', $header, 6)[1]);
		$this->setHeightDirect(unpack('v', $header, 8)[1]);
		$packed = ord($header[10]);
		$this->_colorResolution = ($packed >> 4) & 0x07;
		$this->_globalSorted = ($packed & 0x08) !== 0;
		$this->_spareTableBits = ($packed & 0x80) !== 0 ? 0 : $packed & 0x07;
		$this->_backgroundIndex = ord($header[11]);
		$this->_aspectRatio = ord($header[12]);
		return $packed;
	}

	/**
	 * Parses one extension block.  A Graphic Control Extension is put in the stream where
	 * it stands and remembered: the image that follows takes it out again as its own
	 * ({@see addParsedFrame()}), and one that no image follows stays the extension it is.
	 * By the format's grammar one before a plain text extension is that text's; decoders
	 * draw no such text, and show the next image by the control, so it is that image's here.
	 * @param string $bytes The GIF bytes.
	 * @param int $i The offset of the introducer.
	 * @param ?int $pending The place in the stream of a Graphic Control Extension that
	 *   waits for its image, by reference.
	 * @throws TIOException When the block is truncated.
	 * @return int The offset just past the block.
	 */
	private function parseExtension(string $bytes, int $i, ?int &$pending): int
	{
		$len = strlen($bytes);
		if ($i + 2 > $len) {
			throw new TIOException('gif_invalid', 'an extension block is truncated');
		}
		$label = ord($bytes[$i + 1]);
		$i += 2;
		$this->countPart();
		if ($label === TGIFBlockType::ApplicationLabel && ($raw = $this->parseRawApplication($bytes, $i)) !== null) {
			$this->_blocks[] = $raw;
			return $i;
		}
		$subBlocks = $this->readSubBlocks($bytes, $i);
		if ($label === TGIFBlockType::GraphicControlLabel && strlen(implode('', $subBlocks)) < 4) {
			throw new TIOException('gif_invalid', 'a graphic control extension is too short');
		}
		$this->_blocks[] = new (static::ExtensionClass)($label, $subBlocks);
		if ($label === TGIFBlockType::GraphicControlLabel) {
			// One that waited already has no image of its own, this one being nearer the next.
			$pending = array_key_last($this->_blocks);
		}
		return $i;
	}

	/**
	 * Parses one Image Descriptor and its pixel data.
	 * @param string $bytes The GIF bytes.
	 * @param int $i The offset of the separator.
	 * @param ?int $pending The place in the stream of the Graphic Control Extension that
	 *   waits for this image, by reference; the frame takes it, so it is always null on return.
	 * @param-out null $pending
	 * @throws TIOException When the descriptor is truncated.
	 * @return int The offset just past the frame.
	 */
	private function parseFrame(string $bytes, int $i, ?int &$pending): int
	{
		$len = strlen($bytes);
		if ($i + 10 > $len) {
			throw new TIOException('gif_invalid', 'an image descriptor is truncated');
		}
		$this->countPart();
		$frame = new (static::FrameClass)();
		$size = $this->parseDescriptor($frame, substr($bytes, $i + 1, 9));
		$i += 10;
		if ($size > 0) {
			if ($i + $size > $len) {
				throw new TIOException('gif_invalid', 'a local color table runs past the end of the data');
			}
			$frame->setLocalColorTable(substr($bytes, $i, $size));
			$i += $size;
		}
		if ($i >= $len) {
			throw new TIOException('gif_invalid', 'the image data is missing its minimum code size');
		}
		$this->parseCodeSize($frame, ord($bytes[$i]));
		$i++;
		$frame->setDataSubBlocks($this->readSubBlocks($bytes, $i));
		$this->addParsedFrame($frame, $pending);
		return $i;
	}

	/**
	 * Reads an Image Descriptor into a frame.
	 * @param TGIFFrame $frame The frame.
	 * @param string $descriptor The nine bytes after the separator.
	 * @return int The length of the local color table that follows; none when there is no table.
	 */
	private function parseDescriptor(TGIFFrame $frame, string $descriptor): int
	{
		$d = unpack('vleft/vtop/vwidth/vheight/Cpacked', $descriptor);
		$frame->setLeft($d['left']);
		$frame->setTop($d['top']);
		$frame->setWidth($d['width']);
		$frame->setHeight($d['height']);
		$packed = $d['packed'];
		$frame->setInterlaced(($packed & 0x40) !== 0);
		$frame->setSorted(($packed & 0x20) !== 0);
		// The bits that size a table are the table's to give while there is one.
		$frame->setDescriptorSpare($packed & (($packed & 0x80) !== 0 ? 0x18 : 0x1F));
		return ($packed & 0x80) !== 0 ? 3 * (2 << ($packed & 0x07)) : 0;
	}

	/**
	 * Gives a frame the LZW minimum code size its file states, as stated: written back
	 * under another, the data no longer decodes.  A size no decoder reads -- none, or over
	 * the eight bits of a palette index -- is not a picture's, and the file is refused.
	 * @param TGIFFrame $frame The frame.
	 * @param int $size The code size byte.
	 * @throws TIOException When the size is outside 1 to 8.
	 */
	private function parseCodeSize(TGIFFrame $frame, int $size): void
	{
		if ($size < TGIFLZWCompressor::MinReadCodeSize || $size > TGIFLZWCompressor::MaxMinCodeSize) {
			throw new TIOException('gif_invalid', sprintf('an image states an LZW minimum code size of %d, and the format has none under 2 or over 8', $size));
		}
		$frame->setMinCodeSize($size);
	}

	/**
	 * Puts a frame that was read into the stream, with the Graphic Control Extension that
	 * waited for it: the frame takes the extension's fields and the form it was read in,
	 * and remembers the first of the extensions that stood between the two, so that it is
	 * written back ahead of them.
	 * @param TGIFFrame $frame The frame.
	 * @param ?int $pending The place in the stream of the extension, by reference.
	 * @param-out null $pending
	 */
	private function addParsedFrame(TGIFFrame $frame, ?int &$pending): void
	{
		if ($pending !== null) {
			$frame->setGraphicControlSubBlocks($this->_blocks[$pending]->getSubBlocks());
			$frame->setGraphicControlAnchor($this->_blocks[$pending + 1] ?? null);
			unset($this->_blocks[$pending]);
			$pending = null;
		}
		$this->_blocks[] = $frame;
	}

	/**
	 * Reads an application extension whose payload is stored verbatim and ended by the
	 * magic trailer instead of in data sub-blocks — how the XMP packet of the
	 * `XMP DataXMP` extension is written, since the trailer lets a reader that knows
	 * nothing of XMP walk past it.  Sub-block framing would otherwise swallow one byte of
	 * the packet for every 255 as a length.
	 *
	 * The extension ends where that reader's walk ends it, and is a raw one when the walk
	 * ends on a trailer: the trailer is built so that it does.  A trailer further on in
	 * the file says nothing of this extension -- taken for its end, a packet a writer
	 * framed normally swallowed every frame up to the next packet written raw, and a scrub
	 * of the "packet" that did not parse then removed the picture.  A writer that framed
	 * the payload normally is left to {@see readSubBlocks()}.
	 * @param string $bytes The GIF bytes.
	 * @param int &$i The offset just past the label, advanced past the block when read.
	 * @return ?TGIFExtension The extension, or null when this is not a raw one.
	 */
	private function parseRawApplication(string $bytes, int &$i): ?TGIFExtension
	{
		if (ord($bytes[$i] ?? "\0") !== 11 || substr($bytes, $i + 1, 11) !== self::XmpIdentity) {
			return null;
		}
		$start = $i + 12;
		$end = static::ExtensionClass::chainEnd($bytes, $start) ?? $start;   // a chain with no end is no extension at all
		$trailer = $end - strlen(TGIFExtension::MagicTrailer);
		if ($trailer < $start || substr_compare($bytes, TGIFExtension::MagicTrailer, $trailer, strlen(TGIFExtension::MagicTrailer)) !== 0) {
			return null;
		}
		$extension = static::ExtensionClass::rawApplication(self::XmpIdentity, substr($bytes, $start, $trailer - $start));
		$i = $end;
		return $extension;
	}

	/**
	 * Reads a chain of data sub-blocks, preserving the framing.
	 * @param string $bytes The GIF bytes.
	 * @param int $i The offset of the first length byte, advanced past the terminator.
	 * @throws TIOException When the chain runs past the end of the data.
	 * @return array<int, string> The sub-block payloads.
	 */
	private function readSubBlocks(string $bytes, int &$i): array
	{
		$len = strlen($bytes);
		$blocks = [];
		while ($i < $len) {
			$size = ord($bytes[$i]);
			if ($size === 0) {
				$i++;
				return $blocks;
			}
			if ($i + 1 + $size > $len) {
				throw new TIOException('gif_invalid', 'a data sub-block runs past the end of the data');
			}
			$this->countPart(true);
			$blocks[] = substr($bytes, $i + 1, $size);
			$i += 1 + $size;
		}
		throw new TIOException('gif_invalid', 'a data sub-block chain is unterminated');
	}

	/**
	 * Counts one block or data sub-block against the {@see TImageFile::getPartAllowance()
	 * part allowance}.  Sub-blocks count because the framing is kept, one string each: a
	 * chain of one-byte sub-blocks would otherwise cost many times its size.  They count
	 * {@see SubBlocksPerPart} to the part, being that much cheaper than a block.
	 * @param bool $subBlock Whether it is a data sub-block that is counted.
	 * @throws TIOException When the GIF holds more parts than its ceiling and length allow.
	 */
	private function countPart(bool $subBlock = false): void
	{
		$subBlock ? $this->_subBlockCount++ : $this->_partCount++;
		$this->assertParts();
	}

	/**
	 * Holds the parts counted to what the bytes held allow.
	 * @throws TIOException When the GIF holds more parts than its ceiling and length allow.
	 */
	private function assertParts(): void
	{
		self::assertPartCount($this->_partCount + intdiv($this->_subBlockCount, static::SubBlocksPerPart), $this->_partBytes, $this->_partLength);
	}

	//
	// ─── Composition ─────────────────────────────────────────────────────────
	//

	/**
	 * Rebuilds the GIF from its header, color table, and block stream.
	 * @return string The composed GIF bytes.
	 */
	protected function compose(): string
	{
		// Gathered and joined once: a frame's sub-blocks go from where they are held straight
		// into the file, without the frame being built as a string of its own on the way.
		$parts = [$this->headerBytes()];
		$controls = $this->placeGraphicControls();
		foreach ($this->_blocks as $index => $block) {
			if (isset($controls[$index])) {
				$parts[] = $controls[$index]->graphicControlBytes();
			}
			foreach ($block instanceof TGIFFrame ? $block->toParts(false) : $block->toParts() as $part) {
				$parts[] = $part;
			}
		}
		$parts[] = $this->trailerBytes();
		return implode('', $parts);
	}

	/**
	 * Says where each frame's Graphic Control Extension is written: directly before the
	 * image, or ahead of the extension that stood behind it when the file was read
	 * ({@see TGIFFrame::getGraphicControlAnchor()}) while that extension is still one of
	 * those before the image.  It is never put before another image or a control that has
	 * no image, each of which would have it read as something else's or not at all.
	 * @return array<int, TGIFFrame> The frame whose control is written before a block, by
	 *   the place of that block in the stream.
	 */
	private function placeGraphicControls(): array
	{
		$controls = [];
		$run = 0;   // where the extensions that may stand behind a control begin
		foreach ($this->_blocks as $index => $block) {
			if ($block instanceof TGIFExtension) {
				if ($block->getLabel() === TGIFBlockType::GraphicControlLabel) {
					$run = $index + 1;
				}
				continue;
			}
			if ($block->getHasGraphicControl()) {
				$anchor = $block->getGraphicControlAnchor();
				$at = $anchor === null ? false : array_search($anchor, array_slice($this->_blocks, $run, $index - $run, true), true);
				$controls[$at === false ? $index : $at] = $block;
			}
			$run = $index + 1;
		}
		return $controls;
	}

	/**
	 * Returns the file header: the signature, the logical-screen descriptor, and the global
	 * colour table.
	 * @return string The header bytes.
	 */
	private function headerBytes(): string
	{
		$packed = ($this->_globalColorTable !== null ? 0x80 : 0)
			| (($this->_colorResolution & 0x07) << 4)
			| ($this->_globalSorted ? 0x08 : 0)
			| ($this->_globalColorTable !== null ? (TGIFFrame::tableSizeBits($this->_globalColorTable) & 0x07) : $this->_spareTableBits);

		$out = $this->getVersion()
			. pack('vv', $this->getWidthDirect() ?? 0, $this->getHeightDirect() ?? 0)
			. chr($packed) . chr($this->_backgroundIndex) . chr($this->_aspectRatio);
		return $this->_globalColorTable !== null ? $out . $this->_globalColorTable : $out;
	}

	/**
	 * Returns what ends the file: the trailer, unless the file was read without one and
	 * nothing follows, and the bytes after it.
	 * @return string The closing bytes.
	 */
	private function trailerBytes(): string
	{
		return ($this->getHasTrailer() ? chr(TGIFBlockType::Trailer) : '') . $this->_trailingBytes;
	}

	/**
	 * Lazily reads a GIF from a seekable stream: the block structure, extensions, and frame
	 * headers are read, but each frame's LZW image-data run is kept as a deferred range into
	 * the still-open source rather than loaded, so a GIF far larger than memory opens for a
	 * metadata edit.  Pair it with {@see streamTo()}; the source must stay open and seekable
	 * until then.  The file is read as {@see fromString()} reads it -- the same blocks,
	 * the same refusals, the same report of what is unread -- and a frame decodes as it
	 * does there, its data read from the source when the picture is asked for.
	 * @param mixed $stream The seekable {@see StreamInterface} or PHP stream resource.
	 * @throws TInvalidDataTypeException When the source is not a stream.
	 * @throws TIOException When the stream is not seekable, lacks a GIF signature, or has a bad block.
	 * @return static The lazily parsed GIF.
	 */
	public static function fromStreamLazy(mixed $stream): static
	{
		return static::guardStream(static function () use ($stream): static {
			if (static::isStreamResource($stream)) {
				$stream = TStream::fromResource($stream, false);
			}
			if (!$stream instanceof StreamInterface) {
				throw new TInvalidDataTypeException('streamio_source_invalid', get_debug_type($stream));
			}
			if ($stream->isSeekable()) {
				$stream->seek(0);
			}
			$image = Prado::createComponent(static::class);
			$image->parseStream(new TSourceReader($stream));
			$image->setSource($stream);
			return $image;
		});
	}

	/**
	 * Walks the block stream of a seekable GIF, reading the small blocks and deferring each
	 * frame's image-data run.
	 * @param StreamInterface $stream The seekable source, positioned at the GIF start.
	 * @throws TIOException When the stream is not seekable, lacks a GIF signature, or has a bad block.
	 */
	protected function parseStream(StreamInterface $stream): void
	{
		if (!$stream->isSeekable()) {
			throw new TIOException('imagefile_stream_not_seekable', 'a GIF');
		}
		// Where the source ends is asked once, so that a block said to run past it is refused
		// as the reader of the whole file refuses it, and never looked for by seeking there:
		// some streams refuse that seek and others allow it, and the same bytes then opened
		// or failed by the stream they came in.
		$origin = $stream->tell();
		$length = self::sourceEnd($stream);
		$stream->seek($origin);
		$header = TStreamHelper::copyToString($stream, 13);
		if (strlen($header) < 13 || !static::isGIF($header)) {
			throw new TIOException('gif_invalid', 'missing GIF87a or GIF89a signature');
		}
		// The parts are counted against what is read whole, the picture data left in the
		// source costing a record and no more.  A lazy read counts fewer parts than the
		// reader of the whole file, the data sub-blocks it steps over being none, and
		// holds less: it never refuses for their number a file the other accepts.
		$this->_partCount = 0;
		$this->_subBlockCount = 0;
		$this->_partBytes = 0;
		$this->_partLength = $length - $origin;
		$this->_heldBytes = 0;
		$packed = $this->parseHeader($header);
		if ($packed & 0x80) {
			$this->_globalColorTable = $this->readOrRefuse($stream, 3 * (2 << ($packed & 0x07)), 'the global color table runs past the end of the data');
		}
		$pending = null;
		$this->_hasTrailer = false;
		while (($markerByte = TStreamHelper::copyToString($stream, 1)) !== '') {
			$marker = ord($markerByte);
			if ($marker === TGIFBlockType::Trailer) {
				$this->_hasTrailer = true;
				break;
			}
			if ($marker === TGIFBlockType::ExtensionIntroducer) {
				// The label and the chain of sub-blocks after it, which is all any extension
				// is: the reader of the whole file then tells a raw packet from one in
				// sub-blocks, so the two readers cannot tell them differently.
				// Each sub-block is counted as it is read, so that a chain of one-byte sub-blocks
				// is refused by the part ceiling before it is all read; the count is given back
				// for the extension to take as its own, which counts them again.
				$counted = $this->_subBlockCount;
				$label = $this->readOrRefuse($stream, 1, 'an extension block is truncated');
				$body = $label . $this->readSubBlockChain($stream, ord($label) === TGIFBlockType::ApplicationLabel);
				$this->_subBlockCount = $counted;
				$this->parseExtension(chr(TGIFBlockType::ExtensionIntroducer) . $body, 0, $pending);
				continue;
			}
			if ($marker === TGIFBlockType::ImageSeparator) {
				$this->parseFrameStream($stream, $length, $pending);
				continue;
			}
			throw new TIOException('gif_invalid', sprintf("unexpected block marker 0x%02X at offset %d", $marker, $stream->tell() - 1 - $origin));
		}
		$this->_trailingBytes = $this->readRemaining($stream);
		$this->setBlocks($this->_blocks);
		$this->_keepsVersion = $this->holdsExtensions();
	}

	/**
	 * Reads the image descriptor and defers the frame's LZW image-data run.
	 * @param StreamInterface $stream The still-open, seekable source, positioned after the image separator.
	 * @param int $length The length of the source.
	 * @param ?int $pending The place in the stream of the Graphic Control Extension that
	 *   waits for this image, by reference.
	 * @param-out null $pending
	 * @throws TIOException When the source ends inside the frame.
	 */
	private function parseFrameStream(StreamInterface $stream, int $length, ?int &$pending): void
	{
		$frame = new (static::FrameClass)();
		$size = $this->parseDescriptor($frame, $this->readOrRefuse($stream, 9, 'an image descriptor is truncated'));
		if ($size > 0) {
			$frame->setLocalColorTable($this->readOrRefuse($stream, $size, 'a local color table runs past the end of the data'));
		}
		$this->parseCodeSize($frame, ord($this->readOrRefuse($stream, 1, 'the image data is missing its minimum code size')));
		$runStart = $stream->tell();
		// Each data sub-block is stepped over without being kept: the run is read a piece
		// at a time and only its length bytes looked at.  Read a sub-block at a time, a
		// run of one-byte sub-blocks cost two reads for every two bytes of the file.
		$at = $runStart;   // where the next length byte lies
		do {
			$stream->seek($at);
			$piece = TStreamHelper::copyToString($stream, static::ReadPiece);
			if ($piece === '') {
				throw new TIOException('gif_invalid', 'a data sub-block chain is unterminated');
			}
			$base = $at;
			$end = strlen($piece);
			for ($i = 0; $i < $end && ($size = ord($piece[$i])) !== 0; $i += 1 + $size);
			$at = $base + $i;
			if ($at > $length) {
				throw new TIOException('gif_invalid', 'a data sub-block runs past the end of the data');
			}
		} while ($i >= $end);
		$stream->seek($at + 1);   // past the terminator
		$this->countPart();
		$frame->setDeferredData(new TSourceRange($stream, $runStart, $at + 1 - $runStart));
		$this->addParsedFrame($frame, $pending);
	}

	/**
	 * Reads a number of bytes a block has to have, refusing the file as the reader of the
	 * whole file does where the source ends first.
	 * @param StreamInterface $stream The source.
	 * @param int $length The bytes to read.
	 * @param string $what What is wrong with a file that has fewer.
	 * @throws TIOException When the source ends before the bytes do.
	 * @return string The bytes.
	 */
	private function readOrRefuse(StreamInterface $stream, int $length, string $what): string
	{
		$bytes = TStreamHelper::copyToString($stream, $length);
		if (strlen($bytes) < $length) {
			throw new TIOException('gif_invalid', $what);
		}
		return $bytes;
	}

	/**
	 * Counts bytes a lazy read is about to hold against the
	 * {@see TImageFile::assertHeldSize() file ceiling}: an extension or what follows the
	 * trailer may be all of a file, and is read whole where a frame's picture is not.
	 * @param int $bytes The bytes about to be read.
	 */
	private function hold(int $bytes): void
	{
		$this->_heldBytes += $bytes;
		static::assertHeldSize($this->_heldBytes);
		// The parts counted so far are paid for beside what is held, which has just grown.
		$this->_partBytes = $this->_heldBytes;
		$this->assertParts();
	}

	/**
	 * Reads a sub-block chain (length-prefixed blocks ended by a zero block) verbatim, a
	 * piece of the source at a time.  The sub-blocks of each piece are counted as parts,
	 * as the reader of the whole file counts them, and held, before the next piece is
	 * read: counted only once the chain was read, and read a sub-block at a time, fourteen
	 * megabytes of one-byte sub-blocks took twenty seconds before the ceiling refused them.
	 * The chain of an application extension that opens as an XMP packet is held and not
	 * counted: where the packet is written raw ({@see parseRawApplication()}) the walk goes
	 * by its text, and what it steps over are no sub-blocks.  Counted, a packet of four
	 * megabytes with a line feed every few bytes was refused here and read by the reader
	 * of the whole file.  One that turns out to be in sub-blocks is counted once it is.
	 * @param StreamInterface $stream The source.
	 * @param bool $application Whether the chain is of an application extension.
	 * @throws TIOException When the source ends inside the chain, or the GIF holds more
	 *   parts than its ceiling and what is held allow.
	 * @return string The chain bytes, including the terminating zero.
	 */
	private function readSubBlockChain(StreamInterface $stream, bool $application): string
	{
		$start = $stream->tell();
		$chain = '';
		$at = 0;   // where the next length byte lies in what has been read
		$end = 0;
		do {
			$piece = TStreamHelper::copyToString($stream, static::ReadPiece);
			if ($piece === '') {
				throw new TIOException('gif_invalid', $at < $end ? 'a data sub-block runs past the end of the data' : 'a data sub-block chain is unterminated');
			}
			$chain .= $piece;
			$counts = !$application || !str_starts_with($chain, chr(self::IdentityLength) . self::XmpIdentity) ? 1 : 0;
			// The whole sub-blocks read so far are counted, and held, before more is read.
			$end = strlen($chain);
			$from = $at;
			for (; $at < $end && ($size = ord($chain[$at])) !== 0 && $at + $size < $end; $at += 1 + $size) {
				$this->_subBlockCount += $counts;
			}
			$this->hold($at - $from);
		} while ($at >= $end || $chain[$at] !== "\x00");
		$stream->seek($start + $at + 1);   // the bytes read past the terminator are the next block's
		return substr($chain, 0, $at + 1);
	}

	/**
	 * Reads whatever remains after the trailer (usually nothing).
	 * @param StreamInterface $stream The source.
	 * @return string The trailing bytes.
	 */
	private function readRemaining(StreamInterface $stream): string
	{
		$out = '';
		while (($piece = TStreamHelper::copyToString($stream, self::ReadPiece)) !== '') {
			$this->hold(strlen($piece));
			$out .= $piece;
		}
		return $out;
	}

	/**
	 * Tells how many bytes of image data a lazy read left in its source, which composing
	 * the file as one string reads all of.
	 * @return int The length of the frames' deferred data together.
	 */
	protected function getDeferredSize(): int
	{
		$size = 0;
		foreach ($this->getFrames() as $frame) {
			$size += $frame->getDeferredData()?->getLength() ?? 0;
		}
		return $size;
	}

	/**
	 * Writes the GIF to a target, copying each frame's deferred image-data run straight from
	 * the source in bounded memory and rebuilding every other block, so a GIF opened with
	 * {@see fromStreamLazy()} is rewritten around a metadata edit without holding its pixels.
	 * A file that was only read is written as the bytes it was read from, as
	 * {@see toBinary()} writes it.
	 * @param mixed $target A writable {@see StreamInterface} or PHP stream resource.
	 * @throws TInvalidDataTypeException When the target is neither.
	 * @throws TIOException When the target stops accepting bytes.
	 * @return int The number of bytes written.
	 */
	public function streamTo(mixed $target): int
	{
		return static::guardStream(function () use ($target): int {
			if (static::isStreamResource($target)) {
				$target = TStream::fromResource($target, false);
			}
			if (!$target instanceof StreamInterface) {
				throw new TInvalidDataTypeException('streamio_target_invalid', get_debug_type($target));
			}
			static::assertNotSource($target, $this->getSource());
			$written = static::writeBytes($target, $this->headerBytes());
			$controls = $this->placeGraphicControls();
			foreach ($this->_blocks as $index => $block) {
				if (isset($controls[$index])) {
					$written += static::writeBytes($target, $controls[$index]->graphicControlBytes());
				}
				if ($block instanceof TGIFFrame && ($range = $block->getDeferredData()) !== null) {
					$written += static::writeBytes($target, $block->frameHeaderBytes(false));
					$written += $range->writeTo($target);
					continue;
				}
				$written += static::writeBytes($target, implode('', $block instanceof TGIFFrame ? $block->toParts(false) : $block->toParts()));
			}
			return $written + static::writeBytes($target, $this->trailerBytes());
		});
	}
}
