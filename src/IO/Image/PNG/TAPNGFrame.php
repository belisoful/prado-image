<?php

/**
 * TAPNGFrame class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/pradosoft/prado
 * @license https://github.com/pradosoft/prado/blob/master/LICENSE
 */

namespace Prado\IO\Image\PNG;

use Prado\Exceptions\TInvalidDataValueException;
use Prado\TComponent;

/**
 * TAPNGFrame class.
 *
 * One frame of an Animated PNG (APNG): the `fcTL` frame-control fields — the frame's own
 * width and height, its offset on the canvas, the delay, and the disposal and blend
 * operations — together with the frame's image data (the payload of its `IDAT` or `fdAT`
 * chunks, which is a standalone PNG image datastream for the frame's sub-rectangle).
 *
 * Frames are **authored, not composited**: each keeps the geometry and operations the
 * file stores, exactly as {@see \Prado\IO\Image\GIF\TGIFFrame} does for GIF, so a
 * parse/compose cycle reproduces the animation rather than flattening it.  The default
 * image (the `IDAT`) is the first frame when an `fcTL` precedes it; {@see getIsDefault()}
 * marks it, because its data is written as `IDAT` rather than `fdAT`.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @see https://www.w3.org/TR/png-3/#5APNG
 */
class TAPNGFrame extends TComponent
{
	/** @var int Disposal: leave the frame's region as it is for the next frame. */
	public const DisposeNone = 0;

	/** @var int Disposal: clear the frame's region to transparent black before the next frame. */
	public const DisposeBackground = 1;

	/** @var int Disposal: restore the region to its content before this frame. */
	public const DisposePrevious = 2;

	/** @var int Blend: replace the region's contents with the frame. */
	public const BlendSource = 0;

	/** @var int Blend: composite the frame over the region using its alpha. */
	public const BlendOver = 1;

	/**
	 * @var int The largest number a PNG's four-byte unsigned field holds: the
	 *   specification limits each to 2^31 - 1, so that a reader in a language with no
	 *   unsigned integers can read it.
	 */
	public const MaxFourByte = 0x7FFFFFFF;

	/** @var float The longest delay {@see setDelaySeconds()} can state: 65,535 hundredths of a second. */
	public const MaxDelaySeconds = 655.35;

	/** @var int The frame width in pixels. */
	private int $_width = 0;

	/** @var int The frame height in pixels. */
	private int $_height = 0;

	/** @var int The x offset of the frame on the canvas. */
	private int $_xOffset = 0;

	/** @var int The y offset of the frame on the canvas. */
	private int $_yOffset = 0;

	/** @var int The delay numerator. */
	private int $_delayNum = 0;

	/** @var int The delay denominator (0 is treated as 100, i.e. hundredths of a second). */
	private int $_delayDen = 100;

	/** @var int The disposal operation (a `Dispose*` constant). */
	private int $_disposeOp = self::DisposeNone;

	/** @var int The blend operation (a `Blend*` constant). */
	private int $_blendOp = self::BlendSource;

	/** @var string The frame image data (the joined IDAT/fdAT payload). */
	private string $_data = '';

	/** @var bool Whether this frame is the default image, written as IDAT rather than fdAT. */
	private bool $_isDefault = false;

	/** @return int The frame width in pixels. */
	public function getWidth(): int
	{
		return $this->_width;
	}

	/**
	 * @param int $value The frame width in pixels (0-2147483647, the most a PNG's four-byte number holds).
	 * @throws TInvalidDataValueException When the number is outside that range.
	 */
	public function setWidth(int $value): void
	{
		static::assertFieldRange('frame width', $value, self::MaxFourByte);
		$this->_width = $value;
	}

	/** @return int The frame height in pixels. */
	public function getHeight(): int
	{
		return $this->_height;
	}

	/**
	 * @param int $value The frame height in pixels (0-2147483647, the most a PNG's four-byte number holds).
	 * @throws TInvalidDataValueException When the number is outside that range.
	 */
	public function setHeight(int $value): void
	{
		static::assertFieldRange('frame height', $value, self::MaxFourByte);
		$this->_height = $value;
	}

	/** @return int The x offset of the frame on the canvas. */
	public function getXOffset(): int
	{
		return $this->_xOffset;
	}

	/**
	 * @param int $value The x offset of the frame on the canvas (0-2147483647, the most a PNG's four-byte number holds).
	 * @throws TInvalidDataValueException When the number is outside that range.
	 */
	public function setXOffset(int $value): void
	{
		static::assertFieldRange('frame x offset', $value, self::MaxFourByte);
		$this->_xOffset = $value;
	}

	/** @return int The y offset of the frame on the canvas. */
	public function getYOffset(): int
	{
		return $this->_yOffset;
	}

	/**
	 * @param int $value The y offset of the frame on the canvas (0-2147483647, the most a PNG's four-byte number holds).
	 * @throws TInvalidDataValueException When the number is outside that range.
	 */
	public function setYOffset(int $value): void
	{
		static::assertFieldRange('frame y offset', $value, self::MaxFourByte);
		$this->_yOffset = $value;
	}

	/** @return int The delay numerator. */
	public function getDelayNum(): int
	{
		return $this->_delayNum;
	}

	/**
	 * @param int $value The delay numerator (0-65535).
	 * @throws TInvalidDataValueException When the number does not fit its two bytes.
	 */
	public function setDelayNum(int $value): void
	{
		static::assertFieldRange('delay numerator', $value, 0xFFFF);
		$this->_delayNum = $value;
	}

	/** @return int The delay denominator (0 means 100). */
	public function getDelayDen(): int
	{
		return $this->_delayDen;
	}

	/**
	 * @param int $value The delay denominator (0 means 100) (0-65535).
	 * @throws TInvalidDataValueException When the number does not fit its two bytes.
	 */
	public function setDelayDen(int $value): void
	{
		static::assertFieldRange('delay denominator', $value, 0xFFFF);
		$this->_delayDen = $value;
	}

	/**
	 * Returns the display delay in seconds, resolving the specification's rule that a
	 * zero denominator stands for 100.
	 * @return float The delay in seconds.
	 */
	public function getDelaySeconds(): float
	{
		$den = $this->_delayDen === 0 ? 100 : $this->_delayDen;
		return $this->_delayNum / $den;
	}

	/**
	 * Sets the display delay from a seconds value, storing it as hundredths.  The delay
	 * is held to what its two bytes can say: one below zero is none, and one past
	 * {@see MaxDelaySeconds} is that long.
	 * @param float $seconds The delay in seconds.
	 * @throws TInvalidDataValueException When the delay is not a finite number; the frame
	 *   keeps the delay it had.
	 */
	public function setDelaySeconds(float $seconds): void
	{
		if (!is_finite($seconds)) {
			throw new TInvalidDataValueException('png_frame_delay_invalid');
		}
		$this->_delayNum = (int) round(max(0.0, min(self::MaxDelaySeconds, $seconds)) * 100);
		$this->_delayDen = 100;
	}

	/** @return int The disposal operation (a `Dispose*` constant). */
	public function getDisposeOp(): int
	{
		return $this->_disposeOp;
	}

	/**
	 * @param int $value The disposal operation (a `Dispose*` constant), or any other number its byte holds.
	 * @throws TInvalidDataValueException When the number does not fit its byte.
	 */
	public function setDisposeOp(int $value): void
	{
		static::assertFieldRange('disposal operation', $value, 0xFF);
		$this->_disposeOp = $value;
	}

	/** @return int The blend operation (a `Blend*` constant). */
	public function getBlendOp(): int
	{
		return $this->_blendOp;
	}

	/**
	 * @param int $value The blend operation (a `Blend*` constant), or any other number its byte holds.
	 * @throws TInvalidDataValueException When the number does not fit its byte.
	 */
	public function setBlendOp(int $value): void
	{
		static::assertFieldRange('blend operation', $value, 0xFF);
		$this->_blendOp = $value;
	}

	/**
	 * Returns the frame image data: the concatenated payload of the frame's `IDAT` (for
	 * the default image) or `fdAT` chunks (with their sequence numbers removed).
	 * @return string The frame image data.
	 */
	public function getData(): string
	{
		return $this->_data;
	}

	/** @param string $value The frame image data. */
	public function setData(string $value): void
	{
		$this->_data = $value;
	}

	/** @return bool Whether this frame is the default image (written as IDAT). */
	public function getIsDefault(): bool
	{
		return $this->_isDefault;
	}

	/** @param bool $value Whether this frame is the default image. */
	public function setIsDefault(bool $value): void
	{
		$this->_isDefault = $value;
	}

	/**
	 * Builds the 26-byte `fcTL` payload for this frame, minus the sequence number, which
	 * the writer assigns.  {@see \Prado\IO\Image\TPNG} prepends the sequence number.
	 * @return string The fcTL fields after the sequence number (22 bytes).
	 */
	public function fcTlFields(): string
	{
		return pack('NNNN', $this->_width, $this->_height, $this->_xOffset, $this->_yOffset)
			. pack('nn', $this->_delayNum, $this->_delayDen)
			. chr($this->_disposeOp) . chr($this->_blendOp);
	}

	/**
	 * Refuses a number a field of a frame control or an animation control cannot hold.  A
	 * field is written in the bytes the format gives it, and a number past them, or
	 * under zero, would be written as another number: masked, a play count of 2^32 was
	 * written as 0, which loops forever.
	 * @param string $field What the field is, for the message.
	 * @param int $value The number.
	 * @param int $max The largest number the field holds; the smallest is zero.
	 * @throws TInvalidDataValueException When the number is outside 0 to the largest.
	 */
	public static function assertFieldRange(string $field, int $value, int $max): void
	{
		if ($value < 0 || $value > $max) {
			throw new TInvalidDataValueException('png_field_out_of_range', $field, $value, $max);
		}
	}

	/**
	 * Reads the frame's fcTL fields (the 26-byte payload) into this frame; the leading
	 * four-byte sequence number is ignored.
	 * @param string $payload The fcTL chunk payload.
	 * @return static This frame.
	 */
	public function loadFcTl(string $payload): static
	{
		if (strlen($payload) >= 26) {
			$this->_width = (int) unpack('N', substr($payload, 4, 4))[1];
			$this->_height = (int) unpack('N', substr($payload, 8, 4))[1];
			$this->_xOffset = (int) unpack('N', substr($payload, 12, 4))[1];
			$this->_yOffset = (int) unpack('N', substr($payload, 16, 4))[1];
			$this->_delayNum = (int) unpack('n', substr($payload, 20, 2))[1];
			$this->_delayDen = (int) unpack('n', substr($payload, 22, 2))[1];
			$this->_disposeOp = ord($payload[24]);
			$this->_blendOp = ord($payload[25]);
		}
		return $this;
	}
}
