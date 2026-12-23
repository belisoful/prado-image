<?php

/**
 * TGIFExtension class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/pradosoft/prado
 * @license https://github.com/pradosoft/prado/blob/master/LICENSE
 */

namespace Prado\IO\Image\GIF;

use Prado\Exceptions\TInvalidDataTypeException;
use Prado\Exceptions\TInvalidDataValueException;
use Prado\TComponent;

/**
 * TGIFExtension class.
 *
 * One GIF89a extension block: the `0x21` introducer, a label naming the extension, and
 * a chain of data sub-blocks terminated by a zero-length block.
 *
 * The sub-block *framing* is kept as read, not just the bytes it carries, so a block a
 * writer chose to split at unusual boundaries is re-emitted exactly as it arrived.
 * {@see getData()} joins the sub-blocks for reading and {@see setData()} re-splits at
 * the 255-byte maximum for writing.
 *
 * An application extension's first sub-block is its 11-byte identity — an 8-byte
 * identifier and a 3-byte authentication code — exposed verbatim through
 * {@see getApplicationIdentifier()}.  The case is preserved exactly, which matters
 * because the identities that carry metadata (`XMP DataXMP`, `ICCRGBG1012`) are
 * case-sensitive and are silently lowercased by some other GIF writers.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 */
class TGIFExtension extends TComponent
{
	/** @var int The maximum bytes one data sub-block holds. */
	public const MaxSubBlock = 255;

	/** @var int The length of what names an application: eight bytes of identifier and three of authentication code. */
	public const IdentityLength = 11;

	/**
	 * @var string The 258-byte "magic trailer" that ends a raw application extension: a
	 *   1, then 255 counting down to 1, then two zeros.  A reader that walks sub-block
	 *   lengths through the raw payload lands somewhere in the descending run, and every
	 *   landing point leads to the final zero — which is why the payload can be written
	 *   without sub-block framing and still be skippable.
	 */
	public const MagicTrailer = "\x01\xFF\xFE\xFD\xFC\xFB\xFA\xF9\xF8\xF7\xF6\xF5\xF4\xF3\xF2\xF1"
		. "\xF0\xEF\xEE\xED\xEC\xEB\xEA\xE9\xE8\xE7\xE6\xE5\xE4\xE3\xE2\xE1"
		. "\xE0\xDF\xDE\xDD\xDC\xDB\xDA\xD9\xD8\xD7\xD6\xD5\xD4\xD3\xD2\xD1"
		. "\xD0\xCF\xCE\xCD\xCC\xCB\xCA\xC9\xC8\xC7\xC6\xC5\xC4\xC3\xC2\xC1"
		. "\xC0\xBF\xBE\xBD\xBC\xBB\xBA\xB9\xB8\xB7\xB6\xB5\xB4\xB3\xB2\xB1"
		. "\xB0\xAF\xAE\xAD\xAC\xAB\xAA\xA9\xA8\xA7\xA6\xA5\xA4\xA3\xA2\xA1"
		. "\xA0\x9F\x9E\x9D\x9C\x9B\x9A\x99\x98\x97\x96\x95\x94\x93\x92\x91"
		. "\x90\x8F\x8E\x8D\x8C\x8B\x8A\x89\x88\x87\x86\x85\x84\x83\x82\x81"
		. "\x80\x7F\x7E\x7D\x7C\x7B\x7A\x79\x78\x77\x76\x75\x74\x73\x72\x71"
		. "\x70\x6F\x6E\x6D\x6C\x6B\x6A\x69\x68\x67\x66\x65\x64\x63\x62\x61"
		. "\x60\x5F\x5E\x5D\x5C\x5B\x5A\x59\x58\x57\x56\x55\x54\x53\x52\x51"
		. "\x50\x4F\x4E\x4D\x4C\x4B\x4A\x49\x48\x47\x46\x45\x44\x43\x42\x41"
		. "\x40\x3F\x3E\x3D\x3C\x3B\x3A\x39\x38\x37\x36\x35\x34\x33\x32\x31"
		. "\x30\x2F\x2E\x2D\x2C\x2B\x2A\x29\x28\x27\x26\x25\x24\x23\x22\x21"
		. "\x20\x1F\x1E\x1D\x1C\x1B\x1A\x19\x18\x17\x16\x15\x14\x13\x12\x11"
		. "\x10\x0F\x0E\x0D\x0C\x0B\x0A\x09\x08\x07\x06\x05\x04\x03\x02\x01"
		. "\x00\x00";

	/** @var int The extension label. */
	private int $_label;

	/** @var array<int, string> The data sub-blocks, in the framing they were read with. */
	private array $_subBlocks = [];

	/** @var bool Whether the payload after the identity is written without sub-block framing. */
	private bool $_isRaw = false;

	/**
	 * @param int $label The extension label (0-255). Default {@see TGIFBlockType::CommentLabel}.
	 * @param array<int, string> $subBlocks The data sub-blocks. Default none.
	 * @throws TInvalidDataTypeException When a sub-block is not a string.
	 * @throws TInvalidDataValueException When the label does not fit its byte, or the
	 *   sub-blocks of a graphic control hold fewer than its four bytes.
	 */
	final public function __construct(int $label = TGIFBlockType::CommentLabel, array $subBlocks = [])
	{
		TGIFFrame::assertFieldRange('extension label', $label, 0xFF);
		$this->_label = $label;
		$this->setSubBlocks($subBlocks);
		parent::__construct();
	}

	/**
	 * Returns the extension label.
	 * @return int The label (e.g. {@see TGIFBlockType::CommentLabel}).
	 */
	public function getLabel(): int
	{
		return $this->_label;
	}

	/**
	 * Sets the extension label.
	 * @param int $value The label (0-255).
	 * @throws TInvalidDataValueException When the label does not fit its byte, or is a
	 *   graphic control's and the extension holds fewer than its four bytes.
	 */
	public function setLabel(int $value): void
	{
		TGIFFrame::assertFieldRange('extension label', $value, 0xFF);
		self::assertHoldsControl($value, strlen($this->getData()));
		$this->_label = $value;
	}

	/**
	 * Returns the data sub-blocks in their original framing.
	 * @return array<int, string> The sub-blocks.
	 */
	public function getSubBlocks(): array
	{
		return $this->_subBlocks;
	}

	/**
	 * Replaces the data sub-blocks, keeping the given framing.
	 * @param array<int, string> $value The sub-blocks, each at most 255 bytes.
	 * @throws TInvalidDataTypeException When a value is not a string; the extension keeps
	 *   the sub-blocks it had.
	 * @throws TInvalidDataValueException When the sub-blocks of a graphic control hold
	 *   fewer than its four bytes; the extension keeps the sub-blocks it had.
	 */
	public function setSubBlocks(array $value): void
	{
		foreach ($value as $block) {
			if (!is_string($block)) {
				throw new TInvalidDataTypeException('gif_sub_block_invalid', get_debug_type($block));
			}
		}
		self::assertHoldsControl($this->_label, array_sum(array_map('strlen', $value)));
		$this->_subBlocks = array_values($value);
	}

	/**
	 * Refuses a graphic control of fewer than the four bytes it is defined to hold: it was
	 * written as it was given, and the file was then one no reader opened.
	 * @param int $label The extension label.
	 * @param int $length The bytes its sub-blocks hold together.
	 * @throws TInvalidDataValueException When the label is a graphic control's and the bytes
	 *   are fewer than four.
	 */
	private static function assertHoldsControl(int $label, int $length): void
	{
		if ($label === TGIFBlockType::GraphicControlLabel && $length < 4) {
			throw new TInvalidDataValueException('gif_graphic_control_invalid', $length);
		}
	}

	/**
	 * Returns the sub-block payloads joined.
	 * @return string The extension data.
	 */
	public function getData(): string
	{
		return implode('', $this->_subBlocks);
	}

	/**
	 * Replaces the data, re-split into maximum-size sub-blocks.
	 * @param string $value The extension data.
	 * @throws TInvalidDataValueException When the extension is a graphic control and the
	 *   data is shorter than its four bytes; the extension keeps the data it had.
	 */
	public function setData(string $value): void
	{
		self::assertHoldsControl($this->_label, strlen($value));
		$this->_subBlocks = $value === '' ? [] : str_split($value, self::MaxSubBlock);
	}

	/**
	 * Indicates whether this is an application extension.
	 * @return bool Whether the label is {@see TGIFBlockType::ApplicationLabel}.
	 */
	public function getIsApplication(): bool
	{
		return $this->_label === TGIFBlockType::ApplicationLabel;
	}

	/**
	 * Returns an application extension's 11-byte identity (8-byte identifier plus
	 * 3-byte authentication code), exactly as written.
	 * @return ?string The identity, or null when this is not an application extension
	 *   carrying one.
	 */
	public function getApplicationIdentifier(): ?string
	{
		if (!$this->getIsApplication() || !isset($this->_subBlocks[0]) || strlen($this->_subBlocks[0]) < 11) {
			return null;
		}
		return substr($this->_subBlocks[0], 0, 11);
	}

	/**
	 * Returns an application extension's data: every sub-block after the identity.
	 * @return string The application data.
	 */
	public function getApplicationData(): string
	{
		return $this->getIsApplication() ? implode('', array_slice($this->_subBlocks, 1)) : '';
	}

	/**
	 * Builds an application extension.
	 * @param string $identifier The 11-byte identity, or the 8-byte identifier alone.
	 * @param string $data The application data.
	 * @return static The extension.
	 */
	public static function application(string $identifier, string $data): static
	{
		$identity = str_pad(substr($identifier, 0, 11), 11, ' ');
		$blocks = [$identity];
		if ($data !== '') {
			$blocks = array_merge($blocks, str_split($data, self::MaxSubBlock));
		}
		return new static(TGIFBlockType::ApplicationLabel, $blocks);
	}

	/**
	 * Builds a comment extension.
	 * @param string $text The comment text.
	 * @return static The extension.
	 */
	public static function comment(string $text): static
	{
		$extension = new static(TGIFBlockType::CommentLabel);
		$extension->setData($text);
		return $extension;
	}

	/**
	 * Indicates whether the payload after the identity is written verbatim rather than in
	 * data sub-blocks, ended by the {@see MagicTrailer}.  The XMP packet of the
	 * `XMP DataXMP` extension is stored this way.
	 * @return bool Whether the payload is raw.
	 */
	public function getIsRaw(): bool
	{
		return $this->_isRaw;
	}

	/**
	 * Sets whether the payload after the identity is written verbatim.
	 * @param bool $value Whether the payload is raw.
	 */
	public function setIsRaw(bool $value): void
	{
		$this->_isRaw = $value;
	}

	/**
	 * Builds a raw application extension, whose payload is written without sub-block
	 * framing and ended by the {@see MagicTrailer}.
	 * @param string $identifier The 11-byte identity.
	 * @param string $data The payload.
	 * @return static The extension.
	 */
	public static function rawApplication(string $identifier, string $data): static
	{
		$extension = new static(TGIFBlockType::ApplicationLabel, [str_pad(substr($identifier, 0, 11), 11, ' '), $data]);
		$extension->setIsRaw(true);
		return $extension;
	}

	/**
	 * Walks a chain of data sub-blocks by their lengths alone, as a reader that knows
	 * nothing of what they hold does, and tells where the chain ends.
	 * @param string $bytes The bytes the chain lies in.
	 * @param int $from The offset of the first length byte. Default 0.
	 * @return ?int The offset just past the zero-length block that ends the chain, or null
	 *   when the bytes end before the chain does.
	 */
	public static function chainEnd(string $bytes, int $from = 0): ?int
	{
		$length = strlen($bytes);
		for ($i = $from; $i < $length; $i += 1 + $size) {
			$size = ord($bytes[$i]);
			if ($size === 0) {
				return $i + 1;
			}
		}
		return null;
	}

	/**
	 * Tells whether a payload written raw would be read back as it is.  A reader takes an
	 * extension for a raw one when the walk of its sub-block lengths ends exactly where a
	 * {@see MagicTrailer} does; the trailer is built so that the walk through any text
	 * comes to that end, and a payload holding a zero byte where the walk lands ends it
	 * early instead -- for every reader of the file.
	 * @param string $data The payload.
	 * @return bool Whether the walk through the payload comes to the trailer after it.
	 */
	public static function canBeRaw(string $data): bool
	{
		return self::chainEnd($data) === null;   // no end before the trailer, which then ends it
	}

	/**
	 * Cuts a run of sub-blocks to a length of the data they hold together, keeping the
	 * framing of what stays: the sub-blocks that lie before the cut whole, and the one the
	 * cut falls in up to it.
	 * @param array<int, string> $subBlocks The sub-blocks.
	 * @param int $length The bytes of their data to keep.
	 * @return array<int, string> The sub-blocks holding the first of the data and no more.
	 */
	public static function truncateSubBlocks(array $subBlocks, int $length): array
	{
		$kept = [];
		foreach ($subBlocks as $block) {
			if ($length <= 0) {
				break;
			}
			$kept[] = strlen($block) > $length ? substr($block, 0, $length) : $block;
			$length -= strlen($block);
		}
		return $kept;
	}

	/**
	 * Returns the extension as the run of byte strings that, joined, are
	 * {@see toBinary()}; an extension is small, so that is the one string.
	 * @return string[] The parts, in order.
	 */
	public function toParts(): array
	{
		return [$this->toBinary()];
	}

	/**
	 * Packs the extension: the introducer, the label, the sub-blocks, and the
	 * zero-length terminator.  A {@see getIsRaw() raw} extension instead writes its
	 * identity as one sub-block and then the payload verbatim, ended by the
	 * {@see MagicTrailer} whose final zero is the terminator -- unless it is no application
	 * extension with an identity of eleven bytes, or the payload {@see canBeRaw() would not
	 * be read back} that way, when it is written in sub-blocks like any other, which hold
	 * every byte.
	 * @return string The extension bytes.
	 */
	public function toBinary(): string
	{
		$out = chr(TGIFBlockType::ExtensionIntroducer) . chr($this->_label);
		$identity = $this->_subBlocks[0] ?? '';
		if ($this->_isRaw && $this->getIsApplication() && strlen($identity) === self::IdentityLength && self::canBeRaw($data = $this->getApplicationData())) {
			return $out . chr(strlen($identity)) . $identity . $data . self::MagicTrailer;
		}
		foreach ($this->_subBlocks as $block) {
			foreach (str_split($block, self::MaxSubBlock) as $piece) {
				$out .= chr(strlen($piece)) . $piece;
			}
		}
		return $out . "\x00";
	}
}
