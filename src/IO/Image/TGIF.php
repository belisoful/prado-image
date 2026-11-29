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
 * byte for byte — including the sub-block framing and the exact case of application
 * extension identities such as `XMP DataXMP` and `ICCRGBG1012`.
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

	/** @var string[] The identities that state how an animation loops, which are the picture's. */
	public const AnimationIdentities = [self::NetscapeIdentity, 'ANIMEXTS1.0'];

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

	/** @var array<int, TGIFExtension|TGIFFrame> The block stream, in file order. */
	private array $_blocks = [];

	/** @var bool Whether a GIF87a stays that version though it holds extensions: it was read so, or the caller set it. */
	private bool $_keepsVersion = false;

	/** @var string Any bytes following the trailer, preserved verbatim. */
	private string $_trailingBytes = '';

	/** @var int The blocks and data sub-blocks the parse has counted. */
	private int $_partCount = 0;

	/** @var int The length of the data the parse has walked, for the part ceiling. */
	private int $_partBytes = 0;

	/** @var int The bytes a lazy read has read whole, beside the picture data it leaves in its source. */
	private int $_heldBytes = 0;

	/** The most bytes a lazy read takes from its source in one piece. */
	protected const ReadPiece = 0x10000;

	/** @var null|false|int Where the parse in progress last found an XMP packet's trailer; false when there is none ahead, null before it has looked. */
	private null|false|int $_xmpTrailer = null;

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
	 * Reports a GIF87a that holds extension blocks, which that version does not define.
	 * @param int $types The {@see ConformanceCategory} flags to report.
	 * @return array<string, string> What is wrong, by field.
	 */
	protected function validateFormat(int $types): array
	{
		if (($types & TConformanceCategory::Structure) && $this->getVersion() === self::Signature87a && $this->holdsExtensions()) {
			return ['GIF version' => 'the file is GIF87a and holds extension blocks, which GIF89a defines'];
		}
		return [];
	}

	/**
	 * Makes a GIF87a that holds extension blocks a GIF89a.
	 * @param int $types The {@see ConformanceCategory} flags to correct.
	 * @return int The number of corrections made.
	 */
	protected function conformFormat(int $types): int
	{
		if ($this->validateFormat($types) === []) {
			return 0;
		}
		$this->_version = self::Signature89a;
		return 1;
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

	/** @param int $value The color resolution bits (0-7). */
	public function setColorResolution(int $value): void
	{
		$this->_colorResolution = $value & 0x07;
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
	 * @throws TInvalidDataValueException When the table is not whole RGB triplets or is oversized.
	 */
	public function setGlobalColorTable(?string $value): void
	{
		$this->_globalColorTable = $value === null ? null : TGIFFrame::normalizeColorTable($value);
	}

	/** @return int The background color index. */
	public function getBackgroundIndex(): int
	{
		return $this->_backgroundIndex;
	}

	/** @param int $value The background color index (0-255). */
	public function setBackgroundIndex(int $value): void
	{
		$this->_backgroundIndex = $value & 0xFF;
	}

	/** @return int The pixel aspect ratio field. */
	public function getAspectRatio(): int
	{
		return $this->_aspectRatio;
	}

	/** @param int $value The pixel aspect ratio field (0-255). */
	public function setAspectRatio(int $value): void
	{
		$this->_aspectRatio = $value & 0xFF;
	}

	/**
	 * Sets the logical screen size, the canvas every frame is placed on.
	 * @param int $width The screen width in pixels.
	 * @param int $height The screen height in pixels.
	 */
	public function setScreenSize(int $width, int $height): void
	{
		$this->setWidthDirect($width & 0xFFFF);
		$this->setHeightDirect($height & 0xFFFF);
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
	 */
	public function setBlocks(array $value): void
	{
		$this->_blocks = array_values($value);
	}

	/**
	 * Returns the frames in file order.
	 * @return array<int, TGIFFrame> The frames.
	 */
	public function getFrames(): array
	{
		return array_values(array_filter($this->_blocks, fn ($b) => $b instanceof TGIFFrame));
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
	 * Appends a frame to the block stream.
	 * @param TGIFFrame $frame The frame.
	 */
	public function addFrame(TGIFFrame $frame): void
	{
		$this->_blocks[] = $frame;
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
		$this->_blocks = array_values($this->_blocks);
		return true;
	}

	/**
	 * Appends an extension to the block stream.
	 * @param TGIFExtension $extension The extension.
	 */
	public function addExtension(TGIFExtension $extension): void
	{
		$this->_blocks[] = $extension;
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
		$this->_blocks[] = static::ExtensionClass::comment($text);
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
		$this->_blocks = $kept;
		return $removed;
	}

	/**
	 * Finds what a GIF holds that this class does not read: the bytes after the trailer,
	 * and the application extensions that are, or may be, metadata
	 * ({@see classifyUnreadExtension()}).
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
		foreach ($this->classifyUnreadBlocks() as $index => [$name, $category, $what]) {
			$kinds[$name] ??= [$category, $what, 0, 0];
			$kinds[$name][2]++;
			$kinds[$name][3] += strlen($this->_blocks[$index]->getData());
		}
		foreach ($kinds as $name => [$category, $what, $count, $bytes]) {
			$found[$name] = [$category, self::describeUnread($count, 'extension', $bytes, $what), function () use ($name): void {
				$unread = array_filter($this->classifyUnreadBlocks(), static fn (array $kind): bool => $kind[0] === $name);
				$this->_blocks = array_values(array_diff_key($this->_blocks, $unread));
			}];
		}
		return $found;
	}

	/**
	 * Lists the copies of the Exif block and the XMP packet after the first of each.
	 * @return array<int, array{0: string, 1: string, 2: \Closure}> The copies by the place
	 *   of each, as {@see TImageFile::findFurtherCopies()} gives them.
	 */
	protected function findFurtherCopies(): array
	{
		$copies = [];
		$seen = false;
		foreach ($this->_blocks as $index => $block) {
			$identity = $block instanceof TGIFExtension ? (string) $block->getApplicationIdentifier() : '';
			if (isset(self::ForeignCarrierIdentities[$identity])) {
				$copies[$index] = [self::ForeignCarrierIdentities[$identity], $block->getApplicationData(), function (string $bytes) use ($index, $identity): void {
					$this->_blocks[$index] = static::ExtensionClass::application($identity, $bytes);
				}];
			}
			if ($identity !== self::XmpIdentity) {
				continue;
			}
			if ($seen) {
				$copies[$index] = ['XMP', $block->getApplicationData(), function (string $bytes) use ($index): void {
					$this->_blocks[$index] = static::ExtensionClass::rawApplication(self::XmpIdentity, $bytes);
				}];
			}
			$seen = true;
		}
		return $copies;
	}

	/**
	 * Says which blocks are application extensions a scrub should know of.  The first
	 * XMP packet and the first color profile are read, and the loop count is the
	 * animation's: an extension after the first of an identity read only once is an
	 * unread carrier, as are the record sets ImageMagick writes in extensions of its own;
	 * any other application's extension is a block of unknown purpose.  So is a plain text
	 * extension -- text the format would have drawn over the picture, which no reader in
	 * use draws -- and an extension under a label the format does not define.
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
		foreach ($this->_blocks as $index => $block) {
			$identity = $block instanceof TGIFExtension ? $block->getApplicationIdentifier() : null;
			if ($block instanceof TGIFExtension && !$block->getIsApplication() && $block->getLabel() !== TGIFBlockType::CommentLabel) {
				$unread[$index] = $block->getLabel() === TGIFBlockType::PlainTextLabel
					? ['plain text extensions', TPrivacyCategory::UnknownBlock, 'text the format would draw over the picture, and no reader in use does']
					: ['extensions of unknown purpose', TPrivacyCategory::UnknownBlock, 'under a label the format does not define'];
			}
			if ($identity === null) {
				continue;
			}
			if (in_array($identity, self::ReadIdentities, true)) {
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
			}
		}
		return $unread;
	}

	/**
	 * Returns the animation loop count from the NETSCAPE2.0 application extension.
	 * @return ?int The loop count (0 meaning forever), or null when the file plays once.
	 */
	public function getLoopCount(): ?int
	{
		$extension = $this->getApplicationExtension(self::NetscapeIdentity);
		if ($extension === null) {
			return null;
		}
		$data = $extension->getApplicationData();
		// The sub-block is a 1-byte id (1) then the little-endian loop count.
		return strlen($data) >= 3 ? unpack('v', substr($data, 1, 2))[1] : null;
	}

	/**
	 * Sets (or removes, when null) the animation loop count, written as the
	 * NETSCAPE2.0 application extension ahead of the first frame.
	 * @param ?int $value The loop count (0 meaning forever), or null to play once.
	 */
	public function setLoopCount(?int $value): void
	{
		$existing = $this->getApplicationExtension(self::NetscapeIdentity);
		if ($value === null) {
			if ($existing !== null) {
				$at = array_search($existing, $this->_blocks, true);
				unset($this->_blocks[$at]);
				$this->_blocks = array_values($this->_blocks);
			}
			return;
		}
		$data = "\x01" . pack('v', $value & 0xFFFF);
		if ($existing !== null) {
			$existing->setSubBlocks([self::NetscapeIdentity, $data]);
			return;
		}
		$extension = static::ExtensionClass::application(self::NetscapeIdentity, $data);
		// The loop block belongs before the first frame.
		$at = count($this->_blocks);
		foreach ($this->_blocks as $index => $block) {
			if ($block instanceof TGIFFrame) {
				$at = $index;
				break;
			}
		}
		array_splice($this->_blocks, $at, 0, [$extension]);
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
	 * @throws TInvalidDataValueException When the frame or a color table is missing.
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
			throw new TInvalidDataValueException('gif_no_color_table', $index);
		}
		return $frame->getImage($palette, $mode);
	}

	/**
	 * Returns the first frame, the still image a non-animated GIF holds.
	 * @param ?string $mode The graphics library name, or null for the default.
	 * @return \GdImage|\Imagick The rendered image.
	 */
	public function getImage(?string $mode = null): \GdImage|\Imagick
	{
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

		// The extensions stay, in order; every frame is replaced by the one new frame.
		$blocks = array_values(array_filter($this->_blocks, fn ($block): bool => $block instanceof TGIFExtension));
		$blocks[] = $frame;
		$this->_blocks = $blocks;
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
	 * Returns the XMP packet parsed as a {@see \Prado\IO\Image\Meta\TXMP} DOM.
	 * @return ?\Prado\IO\Image\Meta\TXMP The XMP, or null when absent or unparsable.
	 */
	public function getXMP(): ?\Prado\IO\Image\Meta\TXMP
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
	 * @param ?\Prado\IO\Image\Meta\TXMP $xmp The XMP, or null to drop the extension.
	 */
	public function setXMP(?\Prado\IO\Image\Meta\TXMP $xmp): void
	{
		$this->setXmpText($xmp?->toPacketText());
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
				$this->_blocks = array_values($this->_blocks);
			} else {
				$this->_blocks[$at] = $extension;
			}
			return;
		}
		if ($extension === null) {
			return;
		}
		foreach ($this->_blocks as $index => $block) {
			if ($block instanceof TGIFFrame) {
				array_splice($this->_blocks, $index, 0, [$extension]);
				return;
			}
		}
		$this->_blocks[] = $extension;
	}

	/**
	 * Builds a single-frame GIF from an image, quantizing it to a global color table.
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
		$this->_partBytes = $len;
		$this->_xmpTrailer = null;
		$this->_version = substr($bytes, 0, 6);
		$this->setWidthDirect(unpack('v', substr($bytes, 6, 2))[1]);
		$this->setHeightDirect(unpack('v', substr($bytes, 8, 2))[1]);
		$packed = ord($bytes[10]);
		$this->_colorResolution = ($packed >> 4) & 0x07;
		$this->_globalSorted = ($packed & 0x08) !== 0;
		$this->_backgroundIndex = ord($bytes[11]);
		$this->_aspectRatio = ord($bytes[12]);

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
		while ($i < $len) {
			$marker = ord($bytes[$i]);
			if ($marker === TGIFBlockType::Trailer) {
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
		$this->_keepsVersion = $this->holdsExtensions();
	}

	/**
	 * Parses one extension block, holding a Graphic Control Extension back for the
	 * frame it introduces.
	 * @param string $bytes The GIF bytes.
	 * @param int $i The offset of the introducer.
	 * @param ?array $pending The held Graphic Control Extension fields, by reference.
	 * @throws TIOException When the block is truncated.
	 * @return int The offset just past the block.
	 */
	private function parseExtension(string $bytes, int $i, ?array &$pending): int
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
		if ($label === TGIFBlockType::GraphicControlLabel) {
			$data = implode('', $subBlocks);
			if (strlen($data) < 4) {
				throw new TIOException('gif_invalid', 'a graphic control extension is too short');
			}
			$packed = ord($data[0]);
			$pending = [
				'reserved' => ($packed >> 5) & 0x07,
				'disposal' => ($packed >> 2) & 0x07,
				'userInput' => ($packed & 0x02) !== 0,
				'transparent' => ($packed & 0x01) !== 0 ? ord($data[3]) : null,
				'delay' => unpack('v', substr($data, 1, 2))[1],
			];
			return $i;
		}
		$this->_blocks[] = new (static::ExtensionClass)($label, $subBlocks);
		return $i;
	}

	/**
	 * Parses one Image Descriptor and its pixel data.
	 * @param string $bytes The GIF bytes.
	 * @param int $i The offset of the separator.
	 * @param ?array $pending The held Graphic Control Extension fields, by reference;
	 *   the frame consumes them, so it is always null on return.
	 * @param-out null $pending
	 * @throws TIOException When the descriptor is truncated.
	 * @return int The offset just past the frame.
	 */
	private function parseFrame(string $bytes, int $i, ?array &$pending): int
	{
		$len = strlen($bytes);
		if ($i + 10 > $len) {
			throw new TIOException('gif_invalid', 'an image descriptor is truncated');
		}
		$this->countPart();
		$frame = new (static::FrameClass)();
		$d = unpack('vleft/vtop/vwidth/vheight', substr($bytes, $i + 1, 8));
		$frame->setLeft($d['left']);
		$frame->setTop($d['top']);
		$frame->setWidth($d['width']);
		$frame->setHeight($d['height']);
		$packed = ord($bytes[$i + 9]);
		$frame->setInterlaced(($packed & 0x40) !== 0);
		$frame->setSorted(($packed & 0x20) !== 0);
		$i += 10;
		if ($packed & 0x80) {
			$size = 3 * (2 << ($packed & 0x07));
			if ($i + $size > $len) {
				throw new TIOException('gif_invalid', 'a local color table runs past the end of the data');
			}
			$frame->setLocalColorTable(substr($bytes, $i, $size));
			$i += $size;
		}
		if ($i >= $len) {
			throw new TIOException('gif_invalid', 'the image data is missing its minimum code size');
		}
		$frame->setMinCodeSize(max(2, ord($bytes[$i])));
		$i++;
		$frame->setDataSubBlocks($this->readSubBlocks($bytes, $i));

		if ($pending !== null) {
			$frame->setHasGraphicControl(true);
			$frame->setGraphicControlReserved($pending['reserved']);
			$frame->setDisposalMethod($pending['disposal']);
			$frame->setUserInput($pending['userInput']);
			$frame->setDelayTime($pending['delay']);
			$frame->setTransparentIndex($pending['transparent']);
			$pending = null;
		}
		$this->_blocks[] = $frame;
		return $i;
	}

	/**
	 * Reads an application extension whose payload is stored verbatim and ended by the
	 * magic trailer instead of in data sub-blocks — how the XMP packet of the
	 * `XMP DataXMP` extension is written, since the trailer lets a reader that knows
	 * nothing of XMP walk past it.  Sub-block framing would otherwise swallow one byte of
	 * the packet for every 255 as a length.
	 *
	 * A writer that framed the payload normally is left to {@see readSubBlocks()}: this
	 * returns null unless the identity is one that uses the trailer and the trailer is
	 * really there.
	 * @param string $bytes The GIF bytes.
	 * @param int &$i The offset just past the label, advanced past the block when read.
	 * @return ?TGIFExtension The extension, or null when this is not a raw one.
	 */
	private function parseRawApplication(string $bytes, int &$i): ?TGIFExtension
	{
		if (ord($bytes[$i] ?? "\0") !== 11) {
			return null;
		}
		$identity = substr($bytes, $i + 1, 11);
		if ($identity !== self::XmpIdentity) {
			return null;
		}
		$start = $i + 12;
		// The trailer found for an earlier packet answers for this one while it lies ahead,
		// and none found means none anywhere after: looking again from each packet would
		// read the rest of the file once for every packet in it.
		if ($this->_xmpTrailer === null || ($this->_xmpTrailer !== false && $this->_xmpTrailer < $start)) {
			$this->_xmpTrailer = strpos($bytes, TGIFExtension::MagicTrailer, $start);
		}
		$trailer = $this->_xmpTrailer;
		if ($trailer === false) {
			return null;
		}
		$extension = static::ExtensionClass::rawApplication($identity, substr($bytes, $start, $trailer - $start));
		$i = $trailer + strlen(TGIFExtension::MagicTrailer);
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
			$this->countPart();
			$blocks[] = substr($bytes, $i + 1, $size);
			$i += 1 + $size;
		}
		throw new TIOException('gif_invalid', 'a data sub-block chain is unterminated');
	}

	/**
	 * Counts one block or data sub-block against the {@see TImageFile::getMaxParts() part
	 * ceiling}.  Sub-blocks count because the framing is kept, one string each: a chain of
	 * one-byte sub-blocks would otherwise cost many times its size.
	 * @throws TIOException When the GIF holds more parts than its ceiling and length allow.
	 */
	private function countPart(): void
	{
		self::assertPartCount(++$this->_partCount, $this->_partBytes);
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
		foreach ($this->_blocks as $block) {
			foreach ($block->toParts() as $part) {
				$parts[] = $part;
			}
		}
		$parts[] = chr(TGIFBlockType::Trailer);
		$parts[] = $this->_trailingBytes;
		return implode('', $parts);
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
			| ($this->_globalColorTable !== null ? (TGIFFrame::tableSizeBits($this->_globalColorTable) & 0x07) : 0);

		$out = $this->getVersion()
			. pack('vv', $this->getWidthDirect() ?? 0, $this->getHeightDirect() ?? 0)
			. chr($packed) . chr($this->_backgroundIndex) . chr($this->_aspectRatio);
		return $this->_globalColorTable !== null ? $out . $this->_globalColorTable : $out;
	}

	/**
	 * Lazily reads a GIF from a seekable stream: the block structure, extensions, and frame
	 * headers are read, but each frame's LZW image-data run is kept as a deferred range into
	 * the still-open source rather than loaded, so a GIF far larger than memory opens for a
	 * metadata edit.  Pair it with {@see streamTo()}; the source must stay open and seekable
	 * until then.
	 * @param mixed $stream The seekable {@see StreamInterface} or PHP stream resource.
	 * @throws TInvalidDataTypeException When the source is not a stream.
	 * @throws TIOException When the stream is not seekable, lacks a GIF signature, or has a bad block.
	 * @return static The lazily parsed GIF.
	 */
	public static function fromStreamLazy(mixed $stream): static
	{
		return static::guardStream(static function () use ($stream): static {
			if (is_resource($stream)) {
				$stream = TStream::fromResource($stream, false);
			}
			if (!$stream instanceof StreamInterface) {
				throw new TInvalidDataTypeException('streamio_source_invalid', get_debug_type($stream));
			}
			$image = Prado::createComponent(static::class);
			$image->parseStream($stream);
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
			throw new TIOException('imagefile_stream_not_seekable');
		}
		$stream->seek(0);
		$header = TStreamHelper::copyToString($stream, 13);
		if (strlen($header) < 13 || !static::isGIF($header)) {
			throw new TIOException('gif_invalid', 'missing GIF87a or GIF89a signature');
		}
		$this->_partCount = 0;
		$this->_heldBytes = 0;
		$this->_version = substr($header, 0, 6);
		$this->setWidthDirect(unpack('v', substr($header, 6, 2))[1]);
		$this->setHeightDirect(unpack('v', substr($header, 8, 2))[1]);
		$packed = ord($header[10]);
		$this->_colorResolution = ($packed >> 4) & 0x07;
		$this->_globalSorted = ($packed & 0x08) !== 0;
		$this->_backgroundIndex = ord($header[11]);
		$this->_aspectRatio = ord($header[12]);
		if ($packed & 0x80) {
			$this->_globalColorTable = $this->readRun($stream, 3 * (2 << ($packed & 0x07)));
		}
		$pending = null;
		while (($markerByte = TStreamHelper::copyToString($stream, 1)) !== '') {
			$marker = ord($markerByte);
			if ($marker === TGIFBlockType::Trailer) {
				break;
			}
			if ($marker === TGIFBlockType::ExtensionIntroducer) {
				$body = $this->readExtensionBody($stream);
				$this->_partBytes = $stream->tell();
				$this->parseExtension(chr(TGIFBlockType::ExtensionIntroducer) . $body, 0, $pending);
				continue;
			}
			if ($marker === TGIFBlockType::ImageSeparator) {
				$this->parseFrameStream($stream, $pending);
				$pending = null;
				continue;
			}
			throw new TIOException('gif_invalid', sprintf('unexpected block marker 0x%02X', $marker));
		}
		$this->_trailingBytes = '';
		while (($piece = TStreamHelper::copyToString($stream, self::ReadPiece)) !== '') {
			$this->hold(strlen($piece));
			$this->_trailingBytes .= $piece;
		}
		$this->_keepsVersion = $this->holdsExtensions();
	}

	/**
	 * Reads the image descriptor and defers the frame's LZW image-data run.
	 * @param StreamInterface $stream The seekable source, positioned after the image separator.
	 * @param ?array $pending A pending graphic-control extension to attach.
	 */
	private function parseFrameStream(StreamInterface $stream, ?array $pending): void
	{
		$frame = new (static::FrameClass)();
		$descriptor = $this->readRun($stream, 9);   // 8 geometry bytes + 1 packed byte
		$d = unpack('vleft/vtop/vwidth/vheight', substr($descriptor, 0, 8));
		$frame->setLeft($d['left']);
		$frame->setTop($d['top']);
		$frame->setWidth($d['width']);
		$frame->setHeight($d['height']);
		$packed = ord($descriptor[8]);
		$frame->setInterlaced(($packed & 0x40) !== 0);
		$frame->setSorted(($packed & 0x20) !== 0);
		if ($packed & 0x80) {
			$frame->setLocalColorTable($this->readRun($stream, 3 * (2 << ($packed & 0x07))));
		}
		$frame->setMinCodeSize(max(2, ord($this->readRun($stream, 1))));
		$runStart = $stream->tell();
		while (($size = ord($this->readRun($stream, 1))) !== 0) {
			$stream->seek($stream->tell() + $size);   // skip a data sub-block without loading it
		}
		$this->_partBytes = $stream->tell();
		$this->countPart();
		$frame->setDeferredData($stream, $runStart, $stream->tell() - $runStart);
		if ($pending !== null) {
			$frame->setHasGraphicControl(true);
			$frame->setGraphicControlReserved($pending['reserved']);
			$frame->setDisposalMethod($pending['disposal']);
			$frame->setUserInput($pending['userInput']);
			$frame->setDelayTime($pending['delay']);
			$frame->setTransparentIndex($pending['transparent']);
		}
		$this->_blocks[] = $frame;
	}

	/**
	 * Reads one extension's bytes (its label and sub-block chain, or the raw XMP packet
	 * ending in the magic trailer) so the shared {@see parseExtension()} can decode it.
	 * @param StreamInterface $stream The source, positioned after the extension introducer.
	 * @return string The extension bytes (label onward).
	 */
	private function readExtensionBody(StreamInterface $stream): string
	{
		$label = $this->readRun($stream, 1);
		$first = $this->readRun($stream, 1);
		if (ord($label) === TGIFBlockType::ApplicationLabel && ord($first) === 11) {
			$identity = $this->readRun($stream, 11);
			if ($identity === self::XmpIdentity) {   // raw XMP: not sub-block framed, ends at the magic trailer
				return $label . $first . $identity . $this->readUntilTrailer($stream);
			}
			return $label . $first . $identity . $this->readSubBlockChain($stream);
		}
		if (ord($first) === 0) {
			return $label . $first;
		}
		return $label . $first . $this->readRun($stream, ord($first)) . $this->readSubBlockChain($stream);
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
	}

	/**
	 * Reads a sub-block chain (length-prefixed blocks ended by a zero block) verbatim.
	 * @param StreamInterface $stream The source.
	 * @return string The chain bytes, including the terminating zero.
	 */
	private function readSubBlockChain(StreamInterface $stream): string
	{
		$out = '';
		do {
			$sizeByte = $this->readRun($stream, 1);
			$out .= $sizeByte;
			$size = ord($sizeByte);
			if ($size !== 0) {
				$this->hold($size + 1);
				$out .= $this->readRun($stream, $size);
			}
		} while ($size !== 0);
		return $out;
	}

	/**
	 * Reads bytes until the magic trailer is seen, returning them (trailer included).
	 * @param StreamInterface $stream The source.
	 * @throws TIOException When the stream ends with no trailer seen.
	 * @return string The bytes up to and including the trailer.
	 */
	private function readUntilTrailer(StreamInterface $stream): string
	{
		$trailer = TGIFExtension::MagicTrailer;
		$start = $stream->tell();
		$buffer = '';
		while (true) {
			// Looked for in what is read a piece at a time, from where the last look left
			// off: asked of every byte as it came, a packet took a read and a comparison for
			// each byte it has.
			$from = max(0, strlen($buffer) - strlen($trailer) + 1);
			$piece = TStreamHelper::copyToString($stream, self::ReadPiece);
			if ($piece === '') {
				throw new TIOException('gif_invalid', 'the data ends inside a block');
			}
			$this->hold(strlen($piece));
			$buffer .= $piece;
			$end = strpos($buffer, $trailer, $from);
			if ($end !== false) {
				$stream->seek($start + $end + strlen($trailer));
				return substr($buffer, 0, $end + strlen($trailer));
			}
		}
	}

	/**
	 * Reads the bytes a block states it has.  The stream helper answers with what there
	 * was, and a reader that goes on with fewer never learns the file has ended: a search
	 * for a trailer that is not there reads nothing for ever.
	 * @param StreamInterface $stream The source.
	 * @param int $length The number of bytes the block holds.
	 * @throws TIOException When the stream ends before them.
	 * @return string The bytes.
	 */
	private function readRun(StreamInterface $stream, int $length): string
	{
		$bytes = TStreamHelper::copyToString($stream, $length);
		if (strlen($bytes) < $length) {
			throw new TIOException('gif_invalid', 'the data ends inside a block');
		}
		return $bytes;
	}

	/**
	 * Writes the GIF to a target, copying each frame's deferred image-data run straight from
	 * the source in bounded memory and rebuilding every other block, so a GIF opened with
	 * {@see fromStreamLazy()} is rewritten around a metadata edit without holding its pixels.
	 * @param mixed $target A writable {@see StreamInterface} or PHP stream resource.
	 * @throws TInvalidDataTypeException When the target is neither.
	 * @throws TIOException When the target stops accepting bytes.
	 * @return int The number of bytes written.
	 */
	public function streamTo(mixed $target): int
	{
		return static::guardStream(function () use ($target): int {
			if (is_resource($target)) {
				$target = TStream::fromResource($target, false);
			}
			if (!$target instanceof StreamInterface) {
				throw new TInvalidDataTypeException('streamio_target_invalid', get_debug_type($target));
			}
			$written = TStreamHelper::copyToStream(TStream::fromString($this->headerBytes()), $target);
			foreach ($this->_blocks as $block) {
				if ($block instanceof TGIFFrame && $block->getIsDeferred()) {
					$written += TStreamHelper::copyToStream(TStream::fromString($block->frameHeaderBytes()), $target);
					$written += $block->copyDeferredTo($target);
					continue;
				}
				$written += TStreamHelper::copyToStream(TStream::fromString($block->toBinary()), $target);
			}
			return $written + TStreamHelper::copyToStream(TStream::fromString(chr(TGIFBlockType::Trailer) . $this->_trailingBytes), $target);
		});
	}
}
