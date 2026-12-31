<?php

/**
 * TImageModule class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-image
 * @license https://github.com/belisoful/prado-image/blob/master/LICENSE
 */

namespace Prado\IO\Image;

use Belisoful\Image\ImageFile;
use Belisoful\Image\Limits;
use Prado\Exceptions\TInvalidDataValueException;
use Prado\Prado;
use Prado\TApplication;
use Prado\TModule;

/**
 * TImageModule class.
 *
 * Sets how much memory reading an image may take, and the graphics library, from the
 * application's configuration:
 *
 * ```xml
 * <module id="image" class="Prado\IO\Image\TImageModule"
 *	MemoryBudget="25%" MaxFileSize="64M" GraphicsMode="GD" />
 * ```
 *
 * The limits are those of the application the module is in: another application of the same
 * process has its own, or php-image's where it has no such module.  Each ceiling that is not
 * set follows the memory budget.
 *
 * The module answers {@see ImageFile::setLimitsResolver()} for the whole process.  Where a
 * server has set a resolver of its own, that one is asked first, and the module answers where
 * it has none.  One set after the applications have started asks
 * {@see getApplicationLimits()} itself.
 *
 * PRADO has one current application in a process, and the limits are that one's: files of two
 * applications gone through in turns, in fibers, need a resolver that tells them apart.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 */
class TImageModule extends TModule
{
	/**
	 * What PHP, the framework and php-image hold before a file is read and while one is,
	 * which a budget that is a share of the memory limit is not taken of.  Measured without
	 * opcache on PHP 8.2, 8.4, 8.5 and 8.6, in the request of a page with a form, an upload
	 * and its validator: 7.7 to 8.0 MiB before the first image, and 19.9 to 20.7 MiB with every
	 * source file of php-image loaded.  This is the least whole number of MiB that left no
	 * file within the limits a fatal error at any `memory_limit` from 24 to 40 MiB, nor a PNG
	 * with alpha at the ceiling on decoding from 64 to 256 MiB.  Under 24 MiB the classes
	 * alone leave no room, where every one is loaded; loaded as they are needed, 17 MiB left
	 * no fatal error from 14 MiB up.
	 */
	public const Reserve = 19 * 1024 * 1024;

	/** The class that holds the limits; a subclass may name its own. */
	public const LimitsClass = Limits::class;

	/** @var ?\WeakMap<TApplication, Limits> The limits of each application that has a module. */
	private static ?\WeakMap $_applications = null;

	/** @var ?\Closure The resolver the modules of this process have set. */
	private static ?\Closure $_resolver = null;

	/** @var ?Limits The limits this module sets. */
	private ?Limits $_limits = null;

	/**
	 * Gives a copy limits of its own.
	 */
	public function __clone()
	{
		parent::__clone();
		if ($this->_limits !== null) {
			$this->_limits = clone $this->_limits;
		}
	}

	/**
	 * Makes the limits those of the application.
	 * @param null|array|\Prado\Xml\TXmlElement $config The module's configuration.
	 */
	public function init($config)
	{
		parent::init($config);
		self::$_applications ??= new \WeakMap();
		self::$_applications[$this->getApplication()] = $this->getLimits();
		$host = ImageFile::getLimitsResolver();
		if ($host === null || $host !== self::$_resolver) {
			self::$_resolver = static fn (): ?Limits => ($host === null ? null : $host()) ?? self::getApplicationLimits();
			ImageFile::setLimitsResolver(self::$_resolver);
		}
	}

	/**
	 * Returns the limits of an application.
	 * @param ?TApplication $application The application, or null for the current one.
	 * @return ?Limits The limits, or null where the application has no such module, which
	 *   is php-image's own.
	 */
	public static function getApplicationLimits(?TApplication $application = null): ?Limits
	{
		$application ??= Prado::getApplication();
		return $application === null ? null : (self::$_applications[$application] ?? null);
	}

	/** @return Limits The limits this module sets. */
	public function getLimits(): Limits
	{
		if ($this->_limits === null) {
			$this->_limits = new (static::LimitsClass)();
			$this->_limits->setReserve(static::Reserve);
		}
		return $this->_limits;
	}

	/** @return ?int The memory budget in bytes, or null when there is none. */
	public function getMemoryBudget(): ?int
	{
		return $this->getLimits()->getMemoryBudget();
	}

	/**
	 * Sets the memory reading an image may take, from which every ceiling that is not set on
	 * its own follows.
	 * @param null|int|string $value A number of bytes, a size such as `'64M'`, or a share of
	 *   PHP's `memory_limit` such as `'25%'`; null or an empty string is half the limit.
	 * @throws TInvalidDataValueException When it is none of these.
	 */
	public function setMemoryBudget(null|int|string $value): void
	{
		$this->change('MemoryBudget', $value, static fn (int|string $budget): int|string => $budget);
	}

	/** @return ?int The ceiling on the longest file that is read whole, or null for none. */
	public function getMaxFileSize(): ?int
	{
		return $this->getLimits()->getMaxFileSize();
	}

	/**
	 * Sets the longest file that is read whole.
	 * @param null|int|string $value A whole number, or a size such as `'64M'`; null or
	 *   an empty string follows the memory budget.
	 * @throws TInvalidDataValueException When it is neither.
	 */
	public function setMaxFileSize(null|int|string $value): void
	{
		$this->change('MaxFileSize', $value, static fn (int|string $given): ?int => static::readSize($given));
	}

	/** @return ?int The ceiling on the most parts, such as segments, chunks and boxes, a file may hold, or null for none. */
	public function getMaxParts(): ?int
	{
		return $this->getLimits()->getMaxParts();
	}

	/**
	 * Sets the most parts, such as segments, chunks and boxes, a file may hold.
	 * @param null|int|string $value A whole number; null or
	 *   an empty string follows the memory budget.
	 * @throws TInvalidDataValueException When it is neither.
	 */
	public function setMaxParts(null|int|string $value): void
	{
		$this->change('MaxParts', $value, static fn (int|string $given): ?int => static::readNumber($given));
	}

	/** @return ?int The ceiling on the most bytes a compressed piece of metadata may open to, or null for none. */
	public function getMaxInflatedSize(): ?int
	{
		return $this->getLimits()->getMaxInflatedSize();
	}

	/**
	 * Sets the most bytes a compressed piece of metadata may open to.
	 * @param null|int|string $value A whole number, or a size such as `'64M'`; null or
	 *   an empty string follows the memory budget.
	 * @throws TInvalidDataValueException When it is neither.
	 */
	public function setMaxInflatedSize(null|int|string $value): void
	{
		$this->change('MaxInflatedSize', $value, static fn (int|string $given): ?int => static::readSize($given));
	}

	/** @return ?int The ceiling on the most pixels of a raster php-image decodes itself, or null for none. */
	public function getMaxPixels(): ?int
	{
		return $this->getLimits()->getMaxPixels();
	}

	/**
	 * Sets the most pixels of a raster php-image decodes itself.
	 * @param null|int|string $value A whole number; null or
	 *   an empty string follows the memory budget.
	 * @throws TInvalidDataValueException When it is neither.
	 */
	public function setMaxPixels(null|int|string $value): void
	{
		$this->change('MaxPixels', $value, static fn (int|string $given): ?int => static::readNumber($given));
	}

	/** @return ?int The ceiling on the most pixels of a picture given to GD or ImageMagick, or null for none. */
	public function getMaxDecodedPixels(): ?int
	{
		return $this->getLimits()->getMaxDecodedPixels();
	}

	/**
	 * Sets the most pixels of a picture given to GD or ImageMagick.
	 * @param null|int|string $value A whole number; null or
	 *   an empty string follows the memory budget.
	 * @throws TInvalidDataValueException When it is neither.
	 */
	public function setMaxDecodedPixels(null|int|string $value): void
	{
		$this->change('MaxDecodedPixels', $value, static fn (int|string $given): ?int => static::readNumber($given));
	}

	/** @return ?string The graphics library chosen, or null where one is selected by what is loaded. */
	public function getGraphicsMode(): ?string
	{
		return $this->getLimits()->getGraphicsMode();
	}

	/**
	 * Chooses the graphics library.
	 * @param ?string $value An {@see \Belisoful\Image\ImageGraphicsMode} name, `GD` or
	 *   `Imagick`; null or an empty string selects one by what is loaded.
	 * @throws TInvalidDataValueException When it is neither.
	 */
	public function setGraphicsMode(?string $value): void
	{
		$this->change('GraphicsMode', $value, static fn (int|string $mode): string => (string) $mode);
	}

	/**
	 * Sets one of the limits, answering a value they refuse with the framework's exception.
	 * @param string $property The property.
	 * @param null|int|string $value The value given.
	 * @param \Closure $read Reads it into what the limits take, or answers null for a value
	 *   that cannot be read.
	 * @throws TInvalidDataValueException When the value is not one the property takes.
	 */
	private function change(string $property, null|int|string $value, \Closure $read): void
	{
		$given = $value === null || $value === '' ? null : $read($value);
		try {
			if ($given === null && $value !== null && $value !== '') {
				throw new \InvalidArgumentException('It is not a number that can be read.');
			}
			$this->getLimits()->{'set' . $property}($given);
		} catch (\InvalidArgumentException $e) {
			throw new TInvalidDataValueException('imagemodule_property_invalid', $property, $value, $e->getMessage());
		}
	}

	/**
	 * Reads a whole number as configuration writes it.
	 * @param int|string $value The value.
	 * @return ?int The number, or null when it is not one.
	 */
	protected static function readNumber(int|string $value): ?int
	{
		$number = filter_var($value, FILTER_VALIDATE_INT);
		return $number === false ? null : $number;
	}

	/**
	 * Reads a size as configuration writes it: a whole number of bytes, or of the powers of
	 * 1024 that `K`, `M` and `G` stand for.
	 * @param int|string $value The value.
	 * @return ?int The bytes, or null when it is not a size or is more than an integer holds.
	 */
	protected static function readSize(int|string $value): ?int
	{
		if (!is_string($value) || preg_match('/^(\d+) ?([KMG])$/Di', trim($value), $match) !== 1) {
			return static::readNumber($value);
		}
		$unit = 1024 ** (int) strpos(' KMG', strtoupper($match[2]));
		$number = static::readNumber($match[1]);
		return $number === null || $number > intdiv(PHP_INT_MAX, $unit) ? null : $number * $unit;
	}
}
