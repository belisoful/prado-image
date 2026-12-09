<?php

/**
 * TJXLSizeHeader class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/pradosoft/prado
 * @license https://github.com/pradosoft/prado/blob/master/LICENSE
 */

namespace Prado\IO\Image;

use Prado\Prado;
use Prado\TComponent;

/**
 * TJXLSizeHeader class.
 *
 * The `SizeHeader` a JPEG XL codestream opens with (ISO/IEC 18181-1), which is the only
 * place a JXL states its pixel dimensions.  It is a bit-packed structure rather than a
 * field layout, so reading it is the one part of JPEG XL that cannot be done with byte
 * arithmetic:
 *
 * - a `small` flag; when set, the height is five bits of eighths-minus-one, so a small
 *   image's height is always a multiple of eight;
 * - otherwise the height is a `U32`: a two-bit selector choosing a 9-, 13-, 18- or 30-bit
 *   field, and the stored value is one less than the height;
 * - then a three-bit aspect ratio.  Zero means the width is stored the same way the height
 *   was; anything else names a ratio in {@see AspectRatios} and the width is derived, which
 *   is why most JXL files store no width at all.
 *
 * The bits are packed **least-significant first within each byte**, and a field's first bit
 * is its *low* bit.  That is neither of the orders the framework's bit reader offers — its
 * LSB-first mode still packs a field most-significant first — so the few lines of bit
 * reading here are deliberately local rather than borrowed.
 *
 * Verified against 24 files written by `cjxl` covering every aspect ratio, both height
 * forms, and the 9-, 13- and 18-bit selectors.
 *
 * The image metadata that follows is read as far as the colour encoding, to learn one
 * thing: whether the codestream carries an ICC profile of its own
 * ({@see getHoldsProfile()}), which no box of the container holds.  On the way it steps
 * over the orientation, the intrinsic size, the preview and animation headers, the bit
 * depth and the extra channels, each field in the form the standard gives it.  No more
 * than {@see MetadataLength} bytes are read for it.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @see https://www.iso.org/standard/85018.html ISO/IEC 18181-1 (JPEG XL codestream)
 */
class TJXLSizeHeader extends TComponent
{
	/** The two bytes a codestream begins with. */
	public const Signature = "\xFF\x0A";

	/**
	 * The aspect ratios the three-bit code names, as [numerator, denominator].  Code 0 is
	 * absent from the table: it means the width is stored rather than derived.
	 */
	public const AspectRatios = [
		1 => [1, 1],
		2 => [12, 10],
		3 => [4, 3],
		4 => [3, 2],
		5 => [16, 9],
		6 => [5, 4],
		7 => [2, 1],
	];

	/** The field widths a `U32` selector chooses between. */
	protected const SelectorWidths = [9, 13, 18, 30];

	/**
	 * The most bytes after the signature that the header and the image metadata are read
	 * from.  A codestream's are a few dozen bytes; the names of four thousand extra
	 * channels could make them megabytes, and such a header is left unread.
	 */
	public const MetadataLength = 4096;

	/**
	 * @var array<string, array<int, array{0: int, 1: int}>> The `U32` fields of the image
	 *   metadata, each as the four forms its two-bit selector chooses between: a number of
	 *   bits, and what is added to them -- no bits for a value stated by the form alone.
	 */
	protected const MetadataFields = [
		'previewDiv8' => [[0, 16], [0, 32], [5, 1], [9, 33]],
		'preview' => [[6, 1], [8, 65], [10, 321], [12, 1345]],
		'ticksNumerator' => [[0, 100], [0, 1000], [10, 1], [30, 1]],
		'ticksDenominator' => [[0, 1], [0, 1001], [8, 1], [10, 1]],
		'loops' => [[0, 0], [3, 0], [16, 0], [32, 0]],
		'integerDepth' => [[0, 8], [0, 10], [0, 12], [6, 1]],
		'floatDepth' => [[0, 32], [0, 16], [0, 24], [6, 1]],
		'extraChannels' => [[0, 0], [0, 1], [4, 2], [12, 1]],
		'channelType' => [[0, 0], [0, 1], [4, 2], [6, 18]],
		'dimShift' => [[0, 0], [0, 3], [0, 4], [3, 1]],
		'nameLength' => [[0, 0], [4, 0], [5, 16], [10, 48]],
		'cfaChannel' => [[0, 1], [2, 0], [4, 3], [8, 19]],
	];

	/** The extra channel type of an alpha channel, which states whether it is premultiplied. */
	private const AlphaChannel = 0;

	/** The extra channel type of a spot colour, which states its colour in four half floats. */
	private const SpotColourChannel = 2;

	/** The extra channel type of a channel of a colour filter array, which states which. */
	private const CfaChannel = 5;

	/** @var int The pixel width. */
	private int $_width = 0;

	/** @var int The pixel height. */
	private int $_height = 0;

	/** @var int The stored aspect ratio code; zero when the width was stored instead. */
	private int $_aspectRatio = 0;

	/** @var bool Whether the compact height form was used. */
	private bool $_isSmall = false;

	/** @var ?bool Whether the codestream carries an ICC profile; null when that was not read. */
	private ?bool $_holdsProfile = null;

	/** @var string The bits being read. */
	private string $_bits = '';

	/** @var int The next bit position. */
	private int $_pos = 0;

	/** @var int The number of bits available. */
	private int $_end = 0;

	/**
	 * Reads the size header from the start of a codestream.
	 * @param string $codestream The codestream, beginning with {@see Signature}.
	 * @return ?static The header, or null when the bytes are not a codestream or end early.
	 */
	public static function fromCodestream(string $codestream): ?static
	{
		if (!str_starts_with($codestream, self::Signature)) {
			return null;
		}
		$header = Prado::createComponent(static::class);
		return $header->read(substr($codestream, strlen(self::Signature), static::MetadataLength)) ? $header : null;
	}

	/**
	 * Returns the pixel width.
	 * @return int The width.
	 */
	public function getWidth(): int
	{
		return $this->_width;
	}

	/**
	 * Returns the pixel height.
	 * @return int The height.
	 */
	public function getHeight(): int
	{
		return $this->_height;
	}

	/**
	 * Returns the stored aspect ratio code, which is zero when the width was stored rather
	 * than derived from the height.
	 * @return int The ratio code; a key of {@see AspectRatios}, or zero.
	 */
	public function getAspectRatio(): int
	{
		return $this->_aspectRatio;
	}

	/**
	 * Indicates whether the compact height form was used, which constrains the height to a
	 * multiple of eight.
	 * @return bool Whether the small form was used.
	 */
	public function getIsSmall(): bool
	{
		return $this->_isSmall;
	}

	/**
	 * Indicates whether the codestream carries an ICC profile of its own, which its colour
	 * encoding says it wants in place of the colour space it would otherwise state.  The
	 * profile is entropy-coded after the image metadata and is not read.
	 * @return ?bool Whether it does; null where the image metadata could not be read as
	 *   far as the colour encoding.
	 */
	public function getHoldsProfile(): ?bool
	{
		return $this->_holdsProfile;
	}

	/**
	 * Reads the header out of the bits after the signature, and the image metadata after
	 * it as far as the colour encoding.
	 * @param string $bits The bytes following the signature.
	 * @return bool Whether a whole header was read.
	 */
	protected function read(string $bits): bool
	{
		$this->_bits = $bits;
		$this->_pos = 0;
		$this->_end = strlen($bits) * 8;

		$size = $this->readSize();
		if ($size === null) {
			return false;
		}
		[$this->_isSmall, $this->_height, $this->_aspectRatio, $this->_width] = $size;
		$this->_holdsProfile = $this->readWantsProfile();
		return true;
	}

	/**
	 * Reads a size header: the main one, or the intrinsic size the image metadata states.
	 * @return ?array{0: bool, 1: int, 2: int, 3: int} Whether the compact form was used,
	 *   the height, the aspect ratio code and the width; null when the bits run out.
	 */
	private function readSize(): ?array
	{
		$small = $this->readBits(1);
		if ($small === null) {
			return null;
		}
		$isSmall = $small === 1;
		$height = $isSmall ? $this->readSmallDimension() : $this->readDimension();
		$ratio = $this->readBits(3);
		if ($height === null || $ratio === null) {
			return null;
		}
		if ($ratio === 0) {
			$width = $isSmall ? $this->readSmallDimension() : $this->readDimension();
			return $width === null ? null : [$isSmall, $height, $ratio, $width];
		}
		[$numerator, $denominator] = self::AspectRatios[$ratio];
		return [$isSmall, $height, $ratio, intdiv($height * $numerator, $denominator)];
	}

	/**
	 * Reads the image metadata as far as the colour encoding, and from it whether an ICC
	 * profile is wanted.  Metadata that is all default, and a colour encoding that is, are
	 * the colour space of sRGB, which wants none.
	 * @return ?bool Whether a profile is wanted; null when the bits run out first.
	 */
	private function readWantsProfile(): ?bool
	{
		$allDefault = $this->readBits(1);
		if ($allDefault !== 0) {
			return $allDefault === null ? null : false;
		}
		$extraFields = $this->readBits(1);
		if ($extraFields === 1 && !$this->skipExtraFields()) {
			return null;
		}
		if ($extraFields === null || !$this->skipBitDepth() || $this->readBits(1) === null) {
			return null;   // the bit depth, then whether sixteen bits of buffer suffice
		}
		$channels = $this->readField('extraChannels');
		for ($channel = 0; $channel < (int) $channels; $channel++) {
			if (!$this->skipExtraChannel()) {
				return null;
			}
		}
		// Whether the picture is coded in XYB, then the colour encoding: whether it is
		// all default, and if not, whether it wants an ICC profile.
		if ($channels === null || $this->readBits(1) === null) {
			return null;
		}
		$encodingDefault = $this->readBits(1);
		if ($encodingDefault !== 0) {
			return $encodingDefault === null ? null : false;
		}
		$wantsProfile = $this->readBits(1);
		return $wantsProfile === null ? null : $wantsProfile === 1;
	}

	/**
	 * Steps over the fields the image metadata states only when it says it has them: the
	 * orientation, and the intrinsic size, the preview and the animation where it says it
	 * has each.
	 * @return bool Whether they were all there.
	 */
	private function skipExtraFields(): bool
	{
		$orientation = $this->readBits(3);
		$hasIntrinsicSize = $this->readBits(1);
		if ($orientation === null || $hasIntrinsicSize === null || ($hasIntrinsicSize === 1 && $this->readSize() === null)) {
			return false;
		}
		$hasPreview = $this->readBits(1);
		if ($hasPreview === null || ($hasPreview === 1 && !$this->skipPreview())) {
			return false;
		}
		$hasAnimation = $this->readBits(1);
		if ($hasAnimation === 1) {
			// The ticks a second as a fraction, the number of loops, and whether frames have time codes.
			return $this->readField('ticksNumerator') !== null && $this->readField('ticksDenominator') !== null
				&& $this->readField('loops') !== null && $this->readBits(1) !== null;
		}
		return $hasAnimation !== null;
	}

	/**
	 * Steps over the size of the preview: in eighths or in pixels, its height and an
	 * aspect ratio, and its width where the ratio is none.
	 * @return bool Whether it was all there.
	 */
	private function skipPreview(): bool
	{
		$div8 = $this->readBits(1);
		$form = $div8 === 1 ? 'previewDiv8' : 'preview';
		$ratio = $div8 === null || $this->readField($form) === null ? null : $this->readBits(3);
		return $ratio !== null && ($ratio !== 0 || $this->readField($form) !== null);
	}

	/**
	 * Steps over a bit depth: whether the samples are floating point, then their bits,
	 * and for floating point the bits of the exponent.
	 * @return bool Whether it was all there.
	 */
	private function skipBitDepth(): bool
	{
		$floating = $this->readBits(1);
		if ($floating === null || $this->readField($floating === 1 ? 'floatDepth' : 'integerDepth') === null) {
			return false;
		}
		return $floating === 0 || $this->readBits(4) !== null;
	}

	/**
	 * Steps over the description of an extra channel: unless it is all default, its type,
	 * its bit depth, how far it is subsampled, its name, and what its type adds.
	 * @return bool Whether it was all there.
	 */
	private function skipExtraChannel(): bool
	{
		$allDefault = $this->readBits(1);
		if ($allDefault !== 0) {
			return $allDefault !== null;
		}
		$type = $this->readField('channelType');
		if ($type === null || !$this->skipBitDepth() || $this->readField('dimShift') === null) {
			return false;
		}
		$name = $this->readField('nameLength');
		if ($name === null || $this->readBits(8 * $name) === null) {
			return false;
		}
		return match ($type) {
			self::AlphaChannel => $this->readBits(1) !== null,   // whether it is premultiplied
			self::SpotColourChannel => $this->readBits(64) !== null,   // its colour and solidity
			self::CfaChannel => $this->readField('cfaChannel') !== null,
			default => true,
		};
	}

	/**
	 * Reads a `U32` field of the image metadata: a two-bit selector, and the form it
	 * chooses ({@see MetadataFields}).
	 * @param string $field The field.
	 * @return ?int The value, or null when the bits run out.
	 * @phpstan-impure
	 */
	private function readField(string $field): ?int
	{
		$selector = $this->readBits(2);
		[$bits, $offset] = self::MetadataFields[$field][(int) $selector];
		$value = $selector === null ? null : $this->readBits($bits);
		return $value === null ? null : $value + $offset;
	}

	/**
	 * Reads the compact dimension form: five bits of eighths, one less than the real count.
	 * @return ?int The dimension, or null when the bits run out.
	 */
	private function readSmallDimension(): ?int
	{
		$value = $this->readBits(5);
		return $value === null ? null : ($value + 1) * 8;
	}

	/**
	 * Reads the full dimension form: a two-bit selector naming a field width, then the
	 * dimension one less than its real value.
	 * @return ?int The dimension, or null when the bits run out.
	 */
	private function readDimension(): ?int
	{
		$selector = $this->readBits(2);
		if ($selector === null) {
			return null;
		}
		$value = $this->readBits(self::SelectorWidths[$selector]);
		return $value === null ? null : $value + 1;
	}

	/**
	 * Reads a field, taking its bits least-significant first within each byte and making the
	 * first bit read the field's low bit.  A field wider than an integer -- the name of a
	 * channel, the colour of a spot -- is stepped over, and its value is its low bits.
	 * @param int $count The number of bits.
	 * @return ?int The value, or null when that many bits are not there.
	 * @phpstan-impure
	 */
	private function readBits(int $count): ?int
	{
		if ($this->_pos + $count > $this->_end) {
			return null;
		}
		$value = 0;
		for ($i = 0; $i < min($count, 32); $i++) {
			$value |= ((ord($this->_bits[($this->_pos + $i) >> 3]) >> (($this->_pos + $i) & 7)) & 1) << $i;
		}
		$this->_pos += $count;
		return $value;
	}
}
