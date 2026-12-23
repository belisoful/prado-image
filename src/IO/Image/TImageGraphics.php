<?php

/**
 * TImageGraphics class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/pradosoft/prado
 * @license https://github.com/pradosoft/prado/blob/master/LICENSE
 */

namespace Prado\IO\Image;

use Prado\Exceptions\TInvalidDataValueException;
use Prado\Exceptions\TIOException;

/**
 * TImageGraphics class.
 *
 * Converts raster data between raw bytes and the image objects of the available graphics
 * libraries — GD (`\GdImage`) and ImageMagick (`\Imagick`) — so the metadata classes
 * ({@see \Prado\IO\Image\Meta\TJFIF}, {@see \Prado\IO\Image\Meta\TJFXX},
 * {@see \Prado\IO\Image\Meta\TIPTC}) accept and produce either without binding to one.
 *
 * This class is the routing facade: each operation resolves an
 * {@see IImageGraphicsLibrary} — {@see TImageGraphicsGD} or {@see TImageGraphicsImagick} —
 * and delegates to it.  Methods transforming an existing image route by the image's own
 * type and answer in that same library; methods producing a new image take an optional
 * {@see TImageGraphicsMode} name, where a null uses the {@see getDefaultMode() default}
 * (GD when loaded, otherwise Imagick).
 *
 * The primitives are {@see getSize()}, {@see rgbPixels()}/{@see fromRgbPixels()} (RGB24
 * export and import), {@see decode()} (encoded bytes to an image), {@see encodeJpeg()},
 * {@see resampled()}, {@see monoPixels()} (black-and-white reduction with optional
 * dithering), and {@see paletteQuantize()} (a 256-color palette plus per-pixel indices).
 *
 * ```php
 * $image = TImageGraphics::fromRgbPixels($rgb, $w, $h);            // the default library
 * $jpeg  = TImageGraphics::encodeJpeg($image, 90);                 // routed by image type
 * TImageGraphics::supports(IImageGraphicsLibrary::CapabilityCmyk); // what can this do?
 * ```
 *
 * @author Brad Anderson <belisoful@icloud.com>
 */
class TImageGraphics
{
	/**
	 * @var class-string<TImageGraphicsGD> The class created for the GD graphics library.
	 *   A subclass names its own here to have that created instead.
	 */
	public const GdLibraryClass = TImageGraphicsGD::class;

	/**
	 * @var class-string<TImageGraphicsImagick> The class created for the ImageMagick graphics library.
	 *   A subclass names its own here to have that created instead.
	 */
	public const ImagickLibraryClass = TImageGraphicsImagick::class;

	/**
	 * @var int The {@see getMaxPixels() pixel ceiling} of a process with no memory limit,
	 *   and so no {@see TImageFile::getMemoryBudget() memory budget} to size one from: 2^28,
	 *   a 16384 by 16384 raster, which is 768 MiB once decoded to RGB and was measured at
	 *   three times that while it is turned into an image.
	 */
	public const DefaultMaxPixels = 0x10000000;

	/**
	 * @var int The bytes of samples the {@see getMaxPixels() pixel ceiling} counts as one
	 *   pixel: four, a pixel of four eight-bit channels.
	 */
	public const SampleBytesPerPixel = 4;

	/** @var ?string The explicit default mode, or null to auto-select. */
	private static ?string $_defaultMode = null;

	/** @var array<string, IImageGraphicsLibrary> The resolved libraries, by class. */
	private static array $_libraries = [];

	/** @var ?int The pixel ceiling set at run time, or null for the budget's. */
	private static ?int $_maxPixels = null;

	/** @var ?int The ceiling on a picture a library decodes, set at run time, or null for the budget's. */
	private static ?int $_maxDecodedPixels = null;

	/**
	 * Returns the pixel ceiling: the most pixels a raster may declare and still be decoded
	 * by the pure-PHP decoders ({@see \Prado\IO\Image\TIFF\TTIFFRaster::toRgb()},
	 * {@see \Prado\IO\Image\GIF\TGIFFrame::getPixels()}).  They size their buffers from
	 * the dimensions a file states, before reading a pixel, so without a ceiling a file of
	 * a few dozen bytes that claims 65535 by 65535 exhausts the memory limit: a fatal
	 * error no caller can catch.  Reading and rewriting metadata never decodes the raster
	 * and is not subject to it.
	 * @return int The ceiling, in pixels: the one {@see setMaxPixels() set}, else the
	 *   {@see TImageFile::getMemoryBudget() memory budget}'s, else {@see DefaultMaxPixels}.
	 */
	public static function getMaxPixels(): int
	{
		return self::$_maxPixels ?? TImageFile::getBudgetCeiling(TImageFile::BudgetBytesPerPixel) ?? self::DefaultMaxPixels;
	}

	/**
	 * Sets the pixel ceiling.  Raise it, with the memory limit, to decode a larger scan.
	 * @param ?int $pixels The ceiling in pixels, or null to leave it to the
	 *   {@see TImageFile::getMemoryBudget() memory budget} again.  Zero refuses every
	 *   raster.
	 * @throws TInvalidDataValueException When the ceiling is negative.
	 */
	public static function setMaxPixels(?int $pixels): void
	{
		TImageFile::assertCeiling($pixels, 'pixel');
		self::$_maxPixels = $pixels;
	}

	/**
	 * Refuses a raster whose declared dimensions exceed the {@see getMaxPixels() ceiling}.
	 * @param int $width The declared width in pixels.
	 * @param int $height The declared height in pixels.
	 * @throws TIOException When the raster is over the ceiling.
	 */
	public static function assertPixelCount(int $width, int $height): void
	{
		$ceiling = self::getMaxPixels();
		if ($width * $height > $ceiling) {
			throw new TIOException('imagegraphics_raster_too_large', $width, $height, $ceiling);
		}
	}

	/**
	 * Returns the most pixels a picture may state and still be handed to a graphics
	 * library to {@see decode() decode}.  GD and ImageMagick size the picture from the
	 * dimensions in its header, before they read a pixel: a JPEG of 693 bytes that states
	 * 30,000 by 30,000 took between 1.7 and 3.8 gigabytes, in memory PHP's limit does not
	 * count where the library is the system's own.  The ceiling is one pixel for every
	 * {@see TImageFile::BudgetBytesPerDecodedPixel four bytes} of the memory budget, which is
	 * what the picture is held in, or as many as may be decoded in
	 * {@see TImageFile::getDecodingBudget() what decoding may take}, where that is fewer: a
	 * form that is decoded through more than six bytes a pixel, as a PNG in full color is,
	 * is allowed that many fewer
	 * ({@see IImageGraphicsLibrary::getDecodedCost()}).  A ceiling that was set is
	 * that many pixels, whatever they cost.
	 * @param int $bytesPerPixel The bytes each pixel takes to decode. Default four.
	 * @return int The ceiling, in pixels: the one {@see setMaxDecodedPixels() set}, else
	 *   the {@see TImageFile::getMemoryBudget() memory budget}'s, else {@see DefaultMaxPixels}.
	 */
	public static function getMaxDecodedPixels(int $bytesPerPixel = TImageFile::BudgetBytesPerDecodedPixel): int
	{
		$held = TImageFile::getBudgetCeiling(TImageFile::BudgetBytesPerDecodedPixel);
		return self::$_maxDecodedPixels
			?? ($held === null ? self::DefaultMaxPixels : min($held, intdiv((int) TImageFile::getDecodingBudget(), max(1, $bytesPerPixel))));
	}

	/**
	 * Sets the ceiling on a picture a graphics library decodes.  Raise it, with the memory
	 * the machine has, to decode a larger photograph.
	 * @param ?int $pixels The ceiling in pixels, or null to leave it to the
	 *   {@see TImageFile::getMemoryBudget() memory budget} again.  Zero refuses every
	 *   picture.
	 * @throws TInvalidDataValueException When the ceiling is negative.
	 */
	public static function setMaxDecodedPixels(?int $pixels): void
	{
		TImageFile::assertCeiling($pixels, 'decoded pixel');
		self::$_maxDecodedPixels = $pixels;
	}

	/**
	 * Refuses a picture whose stated dimensions exceed the
	 * {@see getMaxDecodedPixels() ceiling on what a graphics library decodes}, or that takes
	 * more to decode, with what is held beside its pixels, than
	 * {@see TImageFile::getDecodingBudget() decoding may} beside bytes of its length.  A
	 * ceiling that was set is one on pixels, and what is beside them is held to as many on
	 * its own.
	 * @param int $width The stated width in pixels.
	 * @param int $height The stated height in pixels.
	 * @param int $bytesPerPixel The bytes each pixel takes to decode. Default four.
	 * @param int $beside The bytes decoding takes beside them. Default none.
	 * @param int $encoded The length of the encoded bytes. Default none.
	 * @throws TIOException When the picture is over the ceiling.
	 */
	public static function assertDecodedPixelCount(int $width, int $height, int $bytesPerPixel = TImageFile::BudgetBytesPerDecodedPixel, int $beside = 0, int $encoded = 0): void
	{
		$ceiling = self::getMaxDecodedPixels($bytesPerPixel);
		$pixels = $width * $height;
		$room = self::$_maxDecodedPixels === null ? TImageFile::getDecodingBudget($encoded) : null;
		if ($pixels > $ceiling || ($room === null ? intdiv($beside, $bytesPerPixel) > $ceiling : $pixels * $bytesPerPixel + $beside > $room)) {
			throw new TIOException('imagegraphics_picture_too_large', $width, $height, $ceiling, $bytesPerPixel, $beside, $encoded);
		}
	}

	/**
	 * Refuses a raster whose samples exceed what the {@see getMaxPixels() ceiling} allows
	 * for.  The ceiling counts a pixel as {@see SampleBytesPerPixel} bytes of samples, so
	 * a raster of more — sixteen-bit channels, or the tens of thousands of samples a pixel
	 * that a TIFF may claim — is allowed that many fewer pixels.
	 * @param int $width The declared width in pixels.
	 * @param int $height The declared height in pixels.
	 * @param int $bytesPerPixel The bytes of samples each pixel holds.
	 * @throws TIOException When the raster is over the ceiling.
	 */
	public static function assertSampleCount(int $width, int $height, int $bytesPerPixel): void
	{
		self::assertPixelCount($width, $height);
		$ceiling = self::getMaxPixels();
		if ($width * $height * $bytesPerPixel > $ceiling * self::SampleBytesPerPixel) {
			throw new TIOException('imagegraphics_samples_too_large', $width, $height, $bytesPerPixel, $ceiling);
		}
	}

	/**
	 * Indicates whether the GD extension is loaded.
	 * @return bool Whether GD is available.
	 */
	public static function hasGd(): bool
	{
		return extension_loaded('gd');
	}

	/**
	 * Indicates whether the Imagick extension is loaded.
	 * @return bool Whether ImageMagick is available.
	 */
	public static function hasImagick(): bool
	{
		return extension_loaded('imagick');
	}

	/**
	 * Indicates whether a graphics library is available.
	 * @param ?string $mode A {@see TImageGraphicsMode} name, or null for "any library".
	 * @return bool Whether the named library (or any library) is available.
	 */
	public static function hasMode(?string $mode = null): bool
	{
		if ($mode === null) {
			return static::hasGd() || static::hasImagick();
		}
		if ($mode === TImageGraphicsMode::GD) {
			return static::hasGd();
		}
		if ($mode === TImageGraphicsMode::Imagick) {
			return static::hasImagick();
		}
		return false;
	}

	/**
	 * Returns the default graphics library mode: the {@see setDefaultMode()} choice when
	 * made, otherwise GD when loaded, otherwise Imagick when loaded.
	 * @return ?string The default {@see TImageGraphicsMode} name, or null when none is available.
	 */
	public static function getDefaultMode(): ?string
	{
		if (self::$_defaultMode !== null) {
			return self::$_defaultMode;
		}
		if (static::hasGd()) {
			return TImageGraphicsMode::GD;
		}
		if (static::hasImagick()) {
			return TImageGraphicsMode::Imagick;
		}
		return null;
	}

	/**
	 * Sets (or clears, when null) the default graphics library mode.
	 * @param ?string $mode A {@see TImageGraphicsMode} name, or null to auto-select.
	 * @throws TInvalidDataValueException When the name is not a graphics library.
	 * @throws TIOException When the library's extension is not loaded.
	 */
	public static function setDefaultMode(?string $mode): void
	{
		if ($mode !== null) {
			static::validateMode($mode);
		}
		self::$_defaultMode = $mode;
	}

	/**
	 * Resolves a mode name to a loaded library, applying the default for null.
	 * @param ?string $mode A {@see TImageGraphicsMode} name, or null for the default.
	 * @throws TInvalidDataValueException When the name is not a graphics library.
	 * @throws TIOException When no graphics library is available or the named
	 *   library's extension is not loaded.
	 * @return string The resolved {@see TImageGraphicsMode} name.
	 */
	protected static function validateMode(?string $mode): string
	{
		if ($mode === null) {
			$mode = static::getDefaultMode();
			if ($mode === null) {
				throw new TIOException('imagegraphics_library_required');
			}
			return $mode;
		}
		if ($mode !== TImageGraphicsMode::GD && $mode !== TImageGraphicsMode::Imagick) {
			throw new TInvalidDataValueException('imagegraphics_mode_invalid', $mode);
		}
		if (!static::hasMode($mode)) {
			throw new TIOException('imagegraphics_mode_unavailable', $mode);
		}
		return $mode;
	}

	/**
	 * Returns the library implementation for a mode, applying the default for null.  The
	 * implementations are stateless and shared.
	 * @param ?string $mode A {@see TImageGraphicsMode} name, or null for the default.
	 * @throws TInvalidDataValueException When the name is not a graphics library.
	 * @throws TIOException When the library is not available.
	 * @return IImageGraphicsLibrary The library.
	 */
	public static function getLibrary(?string $mode = null): IImageGraphicsLibrary
	{
		$mode = static::validateMode($mode);
		$class = $mode === TImageGraphicsMode::Imagick ? static::ImagickLibraryClass : static::GdLibraryClass;
		return self::$_libraries[$class] ??= new $class();
	}

	/**
	 * Returns the library an image object belongs to.
	 * @param \GdImage|\Imagick $image The image.
	 * @throws TIOException When the image's own library is not available.
	 * @return IImageGraphicsLibrary The image's library.
	 */
	public static function getLibraryOf(\GdImage|\Imagick $image): IImageGraphicsLibrary
	{
		return static::getLibrary(static::getModeOf($image));
	}

	/**
	 * Returns the mode name an image object belongs to.
	 * @param \GdImage|\Imagick $image The image.
	 * @return string The {@see TImageGraphicsMode} name of the image.
	 */
	public static function getModeOf(\GdImage|\Imagick $image): string
	{
		return $image instanceof \GdImage ? TImageGraphicsMode::GD : TImageGraphicsMode::Imagick;
	}

	/**
	 * Indicates whether a graphics library provides a capability on this installation.
	 * Unlike the operations, an unavailable or unknown library answers false rather than
	 * throwing, so a caller can ask about a library it does not have.
	 * @param string $capability An {@see IImageGraphicsLibrary} `Capability*` constant.
	 * @param ?string $mode A {@see TImageGraphicsMode} name, or null for the default.
	 * @return bool Whether the capability is provided.
	 */
	public static function supports(string $capability, ?string $mode = null): bool
	{
		$mode ??= static::getDefaultMode();
		if ($mode === null || !static::hasMode($mode)) {
			return false;
		}
		return static::getLibrary($mode)->supports($capability);
	}

	/**
	 * Returns a library that provides a capability, preferring the default one.  This is
	 * the explicit alternative to a silent fallback: the operations always answer in the
	 * image's own library, so a caller who needs an ability the default library lacks —
	 * deep samples, an embedded profile — asks for the capable library and builds there.
	 * @param string $capability An {@see IImageGraphicsLibrary} `Capability*` constant.
	 * @return ?IImageGraphicsLibrary The capable library, or null when neither provides it.
	 */
	public static function getCapableLibrary(string $capability): ?IImageGraphicsLibrary
	{
		$default = static::getDefaultMode();
		$modes = $default === null
			? [TImageGraphicsMode::GD, TImageGraphicsMode::Imagick]
			: [$default, $default === TImageGraphicsMode::GD ? TImageGraphicsMode::Imagick : TImageGraphicsMode::GD];
		foreach ($modes as $mode) {
			if (static::supports($capability, $mode)) {
				return static::getLibrary($mode);
			}
		}
		return null;
	}

	/**
	 * Indicates whether a value is a graphics-library image object.
	 * @param mixed $image The value to test.
	 * @return bool Whether the value is a `\GdImage` or `\Imagick`.
	 */
	public static function isImage(mixed $image): bool
	{
		return $image instanceof \GdImage || $image instanceof \Imagick;
	}

	/**
	 * Returns the pixel dimensions of an image.
	 * @param \GdImage|\Imagick $image The image.
	 * @return array The [width, height] in pixels.
	 */
	public static function getSize(\GdImage|\Imagick $image): array
	{
		return static::getLibraryOf($image)->getSize($image);
	}

	/**
	 * Exports the uncompressed RGB pixels of an image, three bytes per pixel, row-major.
	 * @param \GdImage|\Imagick $image The source image.
	 * @return string The RGB24 pixel bytes.
	 */
	public static function rgbPixels(\GdImage|\Imagick $image): string
	{
		return static::getLibraryOf($image)->rgbPixels($image);
	}

	/**
	 * Builds an image from uncompressed RGB pixels, three bytes per pixel, row-major.
	 * @param string $rgb The RGB24 pixel bytes.
	 * @param int $width The width in pixels.
	 * @param int $height The height in pixels.
	 * @param ?string $mode The {@see TImageGraphicsMode} to build in; null for the default.
	 * @throws TInvalidDataValueException When the mode name is not a graphics library.
	 * @throws TIOException When no graphics library is available.
	 * @return false|\GdImage|\Imagick The image, or false on failure.
	 */
	public static function fromRgbPixels(string $rgb, int $width, int $height, ?string $mode = null): false|\GdImage|\Imagick
	{
		if ($width < 1 || $height < 1 || strlen($rgb) < 3 * $width * $height) {
			return false;   // no picture, or fewer pixels than the dimensions state
		}
		return static::getLibrary($mode)->fromRgbPixels($rgb, $width, $height);
	}

	/**
	 * Returns the size of the picture encoded image bytes state, as the library that
	 * would decode them reads it and without decoding a pixel.  It is what
	 * {@see decode()} asks of the library before it decodes, so it tells a caller
	 * beforehand what that will do: a size over the
	 * {@see getMaxDecodedPixels() ceiling} is refused there -- a PNG in full color at fewer
	 * pixels than that, since it takes more to decode, unless the ceiling was set -- and bytes that state none are not decoded.
	 * @param string $bytes The encoded image bytes.
	 * @param ?string $mode The {@see TImageGraphicsMode} that would decode; null for the default.
	 * @throws TInvalidDataValueException When the mode name is not a graphics library.
	 * @throws TIOException When no graphics library is available.
	 * @return ?array The [width, height] in pixels, or null when the library cannot tell
	 *   before it decodes, or is not given the format.  ImageMagick decodes every frame of
	 *   a picture that has several and answers for them together: the width of the widest
	 *   and the heights added up.
	 */
	public static function getEncodedSize(string $bytes, ?string $mode = null): ?array
	{
		return static::getLibrary($mode)->getEncodedSize($bytes);
	}

	/**
	 * Returns the size a JPEG states, by the walk its decoder makes to the frame header
	 * ({@see TImageGraphicsGD::jpegSize()}).  It reads the header alone and needs no
	 * graphics library.
	 * @param string $bytes The JPEG bytes.
	 * @return ?array The [width, height] in pixels, or null for bytes that state none.
	 */
	public static function getJpegSize(string $bytes): ?array
	{
		return static::GdLibraryClass::jpegSize($bytes);
	}

	/**
	 * Decodes encoded image bytes (JPEG, PNG, ...) into an image.  The library that would
	 * decode is asked first what size the bytes state ({@see getEncodedSize()}), and a
	 * picture of more pixels than the {@see getMaxDecodedPixels() ceiling} on ones that
	 * cost as much to decode ({@see IImageGraphicsLibrary::getDecodedCost()}) is not
	 * given to it at all.  The library is the one asked because it sizes the picture it
	 * holds from the header as it reads it, which is not always as PHP does; and bytes
	 * whose size it cannot tell beforehand, or of a format it is not given, are not
	 * decoded, since what cannot be asked cannot be refused.
	 * @param string $bytes The encoded image bytes.
	 * @param ?string $mode The {@see TImageGraphicsMode} to decode in; null for the default.
	 * @throws TInvalidDataValueException When the mode name is not a graphics library.
	 * @throws TIOException When no graphics library is available.
	 * @throws TIOException When the picture states more pixels than the ceiling, or has more
	 *   frames than it allows ImageMagick to be given.
	 * @return false|\GdImage|\Imagick The decoded image, or false when undecodable or of
	 *   no size the library can tell before decoding.
	 */
	public static function decode(string $bytes, ?string $mode = null): false|\GdImage|\Imagick
	{
		$library = static::getLibrary($mode);
		$size = $library->getEncodedSize($bytes);
		if ($size === null) {
			return false;
		}
		[$each, $beside] = $library->getDecodedCost($bytes, $size[0], $size[1]);
		self::assertDecodedPixelCount($size[0], $size[1], $each, $beside, strlen($bytes));
		return $library->decode($bytes);
	}

	/**
	 * Encodes an image in the image's own library, leaving the source untouched.  Both
	 * libraries write only the formats their build carries; ask
	 * {@see supports()} with the matching capability before relying on one.
	 * @param \GdImage|\Imagick $image The source image.
	 * @param string $format An {@see IImageGraphicsLibrary} `Format*` constant. Default JPEG.
	 * @param int $quality The quality of a lossy encoding; PNG is lossless. Default 75.
	 *   One outside {@see IImageGraphicsLibrary::MinQuality} to
	 *   {@see IImageGraphicsLibrary::MaxQuality} is taken as the nearer of the two.
	 * @return false|string The encoded bytes, or false when unsupported or on failure.
	 */
	public static function encode(\GdImage|\Imagick $image, string $format = IImageGraphicsLibrary::FormatJpeg, int $quality = 75): false|string
	{
		return static::getLibraryOf($image)->encode($image, $format, $quality);
	}

	/**
	 * Encodes an image to JPEG bytes, the encoding the thumbnail carriers use.
	 * @param \GdImage|\Imagick $image The source image.
	 * @param int $quality The JPEG quality, from 0 to 100; one outside that is taken as
	 *   the nearer of the two. Default 75.
	 * @return string The JPEG bytes, or an empty string when the build cannot write JPEG.
	 */
	public static function encodeJpeg(\GdImage|\Imagick $image, int $quality = 75): string
	{
		return (string) static::encode($image, IImageGraphicsLibrary::FormatJpeg, $quality);
	}

	/**
	 * Exports the pixels of an image as separated (CMYK) bytes, four per pixel.  GD
	 * separates arithmetically; ImageMagick uses its colorspace machinery.
	 * @param \GdImage|\Imagick $image The source image.
	 * @return false|string The CMYK bytes, or false on failure.
	 */
	public static function cmykPixels(\GdImage|\Imagick $image): false|string
	{
		return static::getLibraryOf($image)->cmykPixels($image);
	}

	/**
	 * Builds an image from separated (CMYK) bytes, four per pixel, row-major.
	 * @param string $cmyk The CMYK pixel bytes.
	 * @param int $width The width in pixels.
	 * @param int $height The height in pixels.
	 * @param ?string $mode The {@see TImageGraphicsMode} to build in; null for the default.
	 * @throws TInvalidDataValueException When the mode name is not a graphics library.
	 * @throws TIOException When no graphics library is available.
	 * @return false|\GdImage|\Imagick The image, or false on failure.
	 */
	public static function fromCmykPixels(string $cmyk, int $width, int $height, ?string $mode = null): false|\GdImage|\Imagick
	{
		if ($width < 1 || $height < 1 || strlen($cmyk) < 4 * $width * $height) {
			return false;   // no picture, or fewer pixels than the dimensions state
		}
		return static::getLibrary($mode)->fromCmykPixels($cmyk, $width, $height);
	}

	/**
	 * Returns the ICC profile embedded in an image.
	 * @param \GdImage|\Imagick $image The image.
	 * @return ?string The ICC profile bytes, or null when the image carries none or its
	 *   library cannot carry profiles.
	 */
	public static function getICCProfile(\GdImage|\Imagick $image): ?string
	{
		return static::getLibraryOf($image)->getICCProfile($image);
	}

	/**
	 * Attaches an ICC profile to an image, converting the pixels when the image already
	 * carries one; a null removes the profile.  Only ImageMagick can carry a profile on
	 * the image object, so check {@see supports()} with
	 * {@see IImageGraphicsLibrary::CapabilityICCEmbed} — or use
	 * {@see transformICCProfile()}, which both libraries provide.
	 * @param \GdImage|\Imagick $image The image, modified in place.
	 * @param ?string $profile The ICC profile bytes, or null to remove any profile.
	 * @return bool Whether the profile was applied or removed.
	 */
	public static function setICCProfile(\GdImage|\Imagick $image, ?string $profile): bool
	{
		return static::getLibraryOf($image)->setICCProfile($image, $profile);
	}

	/**
	 * Converts an image's pixels from one ICC profile's color space to another's, in the
	 * image's own library: ImageMagick through its color-management library, GD through
	 * the software matrix/TRC engine ({@see TICCTransform}).  A lookup-table profile — the
	 * usual CMYK or printer profile — is only convertible in ImageMagick.
	 * @param \GdImage|\Imagick $image The image, converted in place.
	 * @param string $source The source ICC profile bytes.
	 * @param string $destination The destination ICC profile bytes.
	 * @return bool Whether the pixels were converted.
	 */
	public static function transformICCProfile(\GdImage|\Imagick $image, string $source, string $destination): bool
	{
		return static::getLibraryOf($image)->transformICCProfile($image, $source, $destination);
	}

	/**
	 * Resamples an image to the given dimensions, answering in the image's own library.
	 * The library makes a picture of the size it is asked for, so one past the
	 * {@see getMaxDecodedPixels() ceiling} on what a library is given to decode is not
	 * asked of it: GD refuses a size it cannot hold with a warning or an error of PHP's
	 * own.
	 * @param \GdImage|\Imagick $image The source image.
	 * @param int $width The target width in pixels.
	 * @param int $height The target height in pixels.
	 * @return false|\GdImage|\Imagick The resampled image, or false on failure, which a
	 *   size of no pixels or one past the ceiling is.
	 */
	public static function resampled(\GdImage|\Imagick $image, int $width, int $height): false|\GdImage|\Imagick
	{
		if ($width < 1 || $height < 1 || $width * $height > self::getMaxDecodedPixels()) {
			return false;   // no picture of that size exists, or none a library is asked for
		}
		return static::getLibraryOf($image)->resampled($image, $width, $height);
	}

	/**
	 * Reduces an image to black and white, one byte per pixel row-major: "\x00" for a
	 * black pixel and "\x01" for a white pixel.
	 * @param \GdImage|\Imagick $image The source image.
	 * @param bool $dither Whether to dither the reduction. Default true.
	 * @return false|string The per-pixel bit bytes, or false on failure.
	 */
	public static function monoPixels(\GdImage|\Imagick $image, bool $dither = true): false|string
	{
		return static::getLibraryOf($image)->monoPixels($image, $dither);
	}

	/**
	 * Quantizes an image to at most 256 colors, returning the 768-byte RGB palette and
	 * one palette-index byte per pixel, row-major.
	 * @param \GdImage|\Imagick $image The source image.
	 * @return array The [palette, pixels] pair.
	 */
	public static function paletteQuantize(\GdImage|\Imagick $image): array
	{
		return static::getLibraryOf($image)->paletteQuantize($image);
	}
}
