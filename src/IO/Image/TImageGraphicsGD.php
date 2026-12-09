<?php

/**
 * TImageGraphicsGD class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/pradosoft/prado
 * @license https://github.com/pradosoft/prado/blob/master/LICENSE
 */

namespace Prado\IO\Image;

use Prado\Exceptions\TInvalidDataTypeException;
use Prado\IO\Image\ICC\TICCProfile;
use Prado\IO\Image\ICC\TICCTransform;

/**
 * TImageGraphicsGD class.
 *
 * The GD (`ext-gd`) implementation of {@see IImageGraphicsLibrary}, operating on
 * `\GdImage` objects.  Reach it through {@see TImageGraphics::getLibrary()} rather than
 * constructing it directly.
 *
 * GD is a true-color 8-bit-per-sample library, so it cannot carry an embedded ICC profile
 * and cannot hold more than eight bits per sample; {@see supports()} reports both as
 * false.  The abilities that are only arithmetic are provided here rather than given up:
 * {@see cmykPixels()}/{@see fromCmykPixels()} separate and recombine CMYK, and
 * {@see transformICCProfile()} converts between matrix/TRC color spaces through
 * {@see TICCTransform}.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 */
class TImageGraphicsGD implements IImageGraphicsLibrary
{
	/**
	 * @var class-string<TICCProfile> The class created for ICC profiles.
	 *   A subclass names its own here to have that created instead.
	 */
	public const ICCProfileClass = TICCProfile::class;

	/**
	 * @var class-string<TICCTransform> The class created for ICC transforms.
	 *   A subclass names its own here to have that created instead.
	 */
	public const ICCTransformClass = TICCTransform::class;

	/**
	 * @var int[] The image types PHP's size helper reads by the same header GD decodes
	 *   from: GIF, JPEG, PNG, BMP, WBMP, WebP and AVIF, by the numbers of PHP's
	 *   `IMAGETYPE_*` constants (the last two are spelled out because a build may lack
	 *   the constant).  A size it reads for any other type is not one GD goes by.
	 */
	public const SizedTypes = [1, 2, 3, 6, 15, 18, 19];

	/**
	 * Returns the library's {@see TImageGraphicsMode} name.
	 * @return string The mode name.
	 */
	public function getMode(): string
	{
		return TImageGraphicsMode::GD;
	}

	/**
	 * Indicates whether ext-gd is loaded.
	 * @return bool Whether GD can be used.
	 */
	public function getIsAvailable(): bool
	{
		return extension_loaded('gd');
	}

	/**
	 * Indicates whether GD provides a capability on this installation.  The format
	 * capabilities follow how the extension was built.  Carrying an embedded profile and
	 * holding deep samples are outside GD's image model; the CMYK conversion and the
	 * matrix/TRC transform are provided in software.
	 * @param string $capability A `Capability*` constant.
	 * @return bool Whether the capability is provided.
	 */
	public function supports(string $capability): bool
	{
		return match ($capability) {
			self::CapabilityJpeg => function_exists('imagejpeg'),
			self::CapabilityPng => function_exists('imagepng'),
			self::CapabilityWebP => function_exists('imagewebp'),
			// The CMYK conversion and the matrix/TRC transform are this class's own
			// arithmetic, so they hold wherever GD does.
			self::CapabilityPalette, self::CapabilityCmyk, self::CapabilityICCTransform => $this->getIsAvailable(),
			self::CapabilityICCEmbed, self::CapabilityHighBitDepth => false,
			default => false,
		};
	}

	/**
	 * Indicates whether a value is a GD image object.
	 * @param mixed $image The value to test.
	 * @return bool Whether the value is a `\GdImage`.
	 */
	public function isImage(mixed $image): bool
	{
		return $image instanceof \GdImage;
	}

	/**
	 * Narrows an image to GD's own type.
	 * @param \GdImage|\Imagick $image The image.
	 * @throws TInvalidDataTypeException When the image belongs to another library.
	 * @return \GdImage The GD image.
	 */
	protected function gdImage(\GdImage|\Imagick $image): \GdImage
	{
		if (!$image instanceof \GdImage) {
			throw new TInvalidDataTypeException('imagegraphics_image_mismatch', TImageGraphicsMode::GD, get_debug_type($image));
		}
		return $image;
	}

	/**
	 * Returns the pixel dimensions of an image.
	 * @param \GdImage|\Imagick $image The image.
	 * @return array The [width, height] in pixels.
	 */
	public function getSize(\GdImage|\Imagick $image): array
	{
		$image = $this->gdImage($image);
		return [imagesx($image), imagesy($image)];
	}

	/**
	 * Exports the uncompressed RGB pixels of an image, three bytes per pixel, row-major.
	 * A palette image's indices are resolved to their colors.
	 * @param \GdImage|\Imagick $image The source image.
	 * @return string The RGB24 pixel bytes.
	 */
	public function rgbPixels(\GdImage|\Imagick $image): string
	{
		$image = $this->gdImage($image);
		$width = imagesx($image);
		$height = imagesy($image);
		$data = '';
		for ($y = 0; $y < $height; $y++) {
			for ($x = 0; $x < $width; $x++) {
				$rgb = imagecolorat($image, $x, $y);
				if (!imageistruecolor($image)) {
					$c = imagecolorsforindex($image, $rgb);
					$rgb = ($c['red'] << 16) | ($c['green'] << 8) | $c['blue'];
				}
				$data .= chr(($rgb >> 16) & 0xFF) . chr(($rgb >> 8) & 0xFF) . chr($rgb & 0xFF);
			}
		}
		return $data;
	}

	/**
	 * Builds an image from uncompressed RGB pixels, three bytes per pixel, row-major.
	 * @param string $rgb The RGB24 pixel bytes.
	 * @param int $width The width in pixels.
	 * @param int $height The height in pixels.
	 * @return false|\GdImage The image, or false on failure.
	 */
	public function fromRgbPixels(string $rgb, int $width, int $height): false|\GdImage
	{
		$image = imagecreatetruecolor($width, $height);
		if ($image === false) {
			return false;
		}
		$i = 0;
		for ($y = 0; $y < $height; $y++) {
			for ($x = 0; $x < $width; $x++) {
				$color = (ord($rgb[$i]) << 16) | (ord($rgb[$i + 1]) << 8) | ord($rgb[$i + 2]);
				imagesetpixel($image, $x, $y, $color);
				$i += 3;
			}
		}
		return $image;
	}

	/**
	 * Returns the size of the picture encoded image bytes state, in the formats GD decodes
	 * from a string and by the header GD itself goes by.  PHP's own size helper answers
	 * for {@see SizedTypes those it reads as GD does}; a WBMP past the 2,048 pixels a side
	 * that helper stops at, and GD's own GD2 format, which it does not know, are read here
	 * ({@see wbmpSize()}, {@see gd2Size()}).  GD allocates from those headers alone: a
	 * WBMP of sixteen bytes that states 16,384 by 16,384 was given all of it.
	 * @param string $bytes The encoded image bytes.
	 * @return ?array The [width, height] in pixels, or null when the bytes state none GD
	 *   would go by.
	 */
	public function getEncodedSize(string $bytes): ?array
	{
		$size = @getimagesizefromstring($bytes);
		if ($size !== false) {
			// A type GD does not decode is not sized as that type: GD may yet take the
			// bytes for something else, and a size of nothing is no size.
			return in_array($size[2], self::SizedTypes, true) && $size[0] > 0 && $size[1] > 0 ? [$size[0], $size[1]] : null;
		}
		return static::wbmpSize($bytes) ?? static::gd2Size($bytes);
	}

	/**
	 * Reads the size a WBMP states, by the grammar GD reads one with: a type byte of zero,
	 * the bytes of a fixed header up to the first without its high bit, then the width and
	 * the height as multi-byte integers of seven bits a byte.
	 * @param string $bytes The encoded image bytes.
	 * @return ?array The [width, height] in pixels, or null when the bytes are no WBMP.
	 */
	protected static function wbmpSize(string $bytes): ?array
	{
		if (($bytes[0] ?? '') !== "\0") {
			return null;
		}
		$at = 1;
		$length = strlen($bytes);
		while ($at < $length && (ord($bytes[$at]) & 0x80) !== 0) {
			$at++;
		}
		$at++;   // the byte that ended the fixed header
		$size = [];
		for ($field = 0; $field < 2; $field++) {
			$value = 0;
			// Five bytes hold any number GD's own thirty-two bits do.
			for ($count = 0; ; $count++) {
				if ($at >= $length || $count === 5) {
					return null;
				}
				$byte = ord($bytes[$at++]);
				$value = ($value << 7) | ($byte & 0x7F);
				if (($byte & 0x80) === 0) {
					break;
				}
			}
			$size[] = $value;
		}
		return $size[0] > 0 && $size[1] > 0 ? $size : null;
	}

	/**
	 * Reads the size GD's own GD2 format states: the signature, a version, then the width
	 * and the height as sixteen-bit numbers, most significant byte first.
	 * @param string $bytes The encoded image bytes.
	 * @return ?array The [width, height] in pixels, or null when the bytes are no GD2 image.
	 */
	protected static function gd2Size(string $bytes): ?array
	{
		if (strlen($bytes) < 10 || !str_starts_with($bytes, "gd2\0")) {
			return null;
		}
		$size = array_values(unpack('n2', substr($bytes, 6, 4)));
		return $size[0] > 0 && $size[1] > 0 ? $size : null;
	}

	/**
	 * Decodes encoded image bytes (JPEG, PNG, ...) into an image.
	 * @param string $bytes The encoded image bytes.
	 * @return false|\GdImage The decoded image, or false when undecodable.
	 */
	public function decode(string $bytes): false|\GdImage
	{
		return @imagecreatefromstring($bytes);
	}

	/**
	 * Encodes an image.  GD writes each format only when the extension was built with
	 * it, which {@see supports()} reports.  PNG is lossless: the quality is mapped onto
	 * GD's inverted 0-9 zlib compression level rather than discarded.  A quality outside
	 * {@see MinQuality} to {@see MaxQuality} is taken as the nearer of the two: GD refuses
	 * one with an error of PHP's own.  GD writes WebP from full color alone, so a palette
	 * image is written from a {@see trueColor() copy in full color}.
	 * @param \GdImage|\Imagick $image The source image.
	 * @param string $format A `Format*` constant. Default {@see FormatJpeg}.
	 * @param int $quality The quality of a lossy encoding. Default 75.
	 * @return false|string The encoded bytes, or false when unsupported or on failure.
	 */
	public function encode(\GdImage|\Imagick $image, string $format = self::FormatJpeg, int $quality = 75): false|string
	{
		$image = $this->gdImage($image);
		$quality = max(self::MinQuality, min(self::MaxQuality, $quality));
		$capability = match ($format) {
			self::FormatJpeg => self::CapabilityJpeg,
			self::FormatPng => self::CapabilityPng,
			self::FormatWebP => self::CapabilityWebP,
			default => '',
		};
		if (!$this->supports($capability)) {
			return false;
		}
		if ($format === self::FormatWebP && !imageistruecolor($image)) {
			$image = $this->trueColor($image);
		}
		ob_start();
		$written = match ($format) {
			self::FormatJpeg => imagejpeg($image, null, $quality),
			self::FormatPng => imagepng($image, null, max(0, min(9, (int) round((100 - $quality) / 11.2)))),
			default => imagewebp($image, null, $quality),
		};
		$bytes = (string) ob_get_clean();
		return $written ? $bytes : false;
	}

	/**
	 * Copies an image into one in full color, a transparent pixel staying transparent.
	 * The source is left as it is.
	 * @param \GdImage $image The source image.
	 * @return \GdImage The copy.
	 */
	protected function trueColor(\GdImage $image): \GdImage
	{
		$width = imagesx($image);
		$height = imagesy($image);
		$copy = imagecreatetruecolor($width, $height);
		imagealphablending($copy, false);
		imagesavealpha($copy, true);
		imagefill($copy, 0, 0, (int) imagecolorallocatealpha($copy, 0, 0, 0, 127));
		imagecopy($copy, $image, 0, 0, 0, 0, $width, $height);
		return $copy;
	}

	/**
	 * Exports the pixels as separated (CMYK) bytes.  GD holds only RGB, so the separation
	 * is the straightforward one — the complement of each channel with the common black
	 * pulled out — without a device profile's ink behavior.  Pass a profile-driven
	 * conversion through {@see TImageGraphicsImagick} when the ink matters.
	 * @param \GdImage|\Imagick $image The source image.
	 * @return false|string The CMYK bytes, four per pixel.
	 */
	public function cmykPixels(\GdImage|\Imagick $image): false|string
	{
		$rgb = $this->rgbPixels($image);
		$out = '';
		for ($i = 0, $count = intdiv(strlen($rgb), 3); $i < $count; $i++) {
			$red = ord($rgb[$i * 3]);
			$green = ord($rgb[$i * 3 + 1]);
			$blue = ord($rgb[$i * 3 + 2]);
			$black = 255 - max($red, $green, $blue);
			$ink = 255 - $black;
			$out .= $ink === 0
				? "\0\0\0\xFF"   // pure black carries no chromatic ink
				: chr((int) round((255 - $red - $black) * 255 / $ink))
					. chr((int) round((255 - $green - $black) * 255 / $ink))
					. chr((int) round((255 - $blue - $black) * 255 / $ink))
					. chr($black);
		}
		return $out;
	}

	/**
	 * Builds an image from separated (CMYK) bytes, inverting the {@see cmykPixels()}
	 * separation.
	 * @param string $cmyk The CMYK pixel bytes, four per pixel.
	 * @param int $width The width in pixels.
	 * @param int $height The height in pixels.
	 * @return false|\GdImage The image, or false on failure.
	 */
	public function fromCmykPixels(string $cmyk, int $width, int $height): false|\GdImage
	{
		$rgb = '';
		for ($i = 0, $count = intdiv(strlen($cmyk), 4); $i < $count; $i++) {
			$black = ord($cmyk[$i * 4 + 3]);
			$ink = 255 - $black;
			for ($channel = 0; $channel < 3; $channel++) {
				$rgb .= chr((int) round((255 - ord($cmyk[$i * 4 + $channel])) * $ink / 255));
			}
		}
		return $this->fromRgbPixels($rgb, $width, $height);
	}

	/**
	 * Returns the ICC profile embedded in an image.  GD has no place to keep one and
	 * drops any profile on decode, so this is always null.
	 * @param \GdImage|\Imagick $image The image.
	 * @return ?string Always null.
	 */
	public function getICCProfile(\GdImage|\Imagick $image): ?string
	{
		$this->gdImage($image);
		return null;
	}

	/**
	 * Attaches an ICC profile to an image.  A `\GdImage` cannot carry one, so this always
	 * fails ({@see CapabilityICCEmbed} is false); to convert pixels between two spaces
	 * without carrying a profile, use {@see transformICCProfile()}.
	 * @param \GdImage|\Imagick $image The image.
	 * @param ?string $profile The ICC profile bytes, or null to remove any profile.
	 * @return bool Always false.
	 */
	public function setICCProfile(\GdImage|\Imagick $image, ?string $profile): bool
	{
		$this->gdImage($image);
		return false;
	}

	/**
	 * Converts an image's pixels between two color spaces with {@see TICCTransform}, the
	 * software matrix/TRC engine that stands in for the color management GD lacks.  A
	 * profile whose conversion needs multi-dimensional lookup tables (CMYK and printer
	 * profiles) is refused rather than approximated.
	 * @param \GdImage|\Imagick $image The image, converted in place.
	 * @param string $source The source ICC profile bytes.
	 * @param string $destination The destination ICC profile bytes.
	 * @return bool Whether the pixels were converted.
	 */
	public function transformICCProfile(\GdImage|\Imagick $image, string $source, string $destination): bool
	{
		$image = $this->gdImage($image);
		$sourceProfile = static::ICCProfileClass::parse($source);
		$destinationProfile = static::ICCProfileClass::parse($destination);
		if ($sourceProfile === null || $destinationProfile === null) {
			return false;
		}
		$transform = static::ICCTransformClass::between($sourceProfile, $destinationProfile);
		if ($transform === null) {
			return false;
		}
		$width = imagesx($image);
		$height = imagesy($image);
		$converted = $transform->rgbPixels($this->rgbPixels($image));
		$i = 0;
		for ($y = 0; $y < $height; $y++) {
			for ($x = 0; $x < $width; $x++) {
				imagesetpixel($image, $x, $y, (ord($converted[$i]) << 16) | (ord($converted[$i + 1]) << 8) | ord($converted[$i + 2]));
				$i += 3;
			}
		}
		return true;
	}

	/**
	 * Resamples an image to the given dimensions.
	 * @param \GdImage|\Imagick $image The source image.
	 * @param int $width The target width in pixels.
	 * @param int $height The target height in pixels.
	 * @return false|\GdImage The resampled image, or false on failure.
	 */
	public function resampled(\GdImage|\Imagick $image, int $width, int $height): false|\GdImage
	{
		$image = $this->gdImage($image);
		$resampled = imagecreatetruecolor($width, $height);
		if ($resampled === false || !imagecopyresampled($resampled, $image, 0, 0, 0, 0, $width, $height, imagesx($image), imagesy($image))) {
			return false;
		}
		return $resampled;
	}

	/**
	 * Reduces an image to black and white, one byte per pixel row-major: "\x00" for a
	 * black pixel and "\x01" for a white pixel.  The two colors GD reduces the picture to
	 * are told apart by their brightness, as {@see TImageGraphicsImagick} tells its levels
	 * apart: the brighter is white, and a picture reduced to one color is white where that
	 * color is at least half bright.  Taken as whichever color lay closest to black, the
	 * one color of a white page was black.
	 * @param \GdImage|\Imagick $image The source image.
	 * @param bool $dither Whether to dither the reduction. Default true.
	 * @return false|string The per-pixel bit bytes, or false on failure.
	 */
	public function monoPixels(\GdImage|\Imagick $image, bool $dither = true): false|string
	{
		$image = $this->gdImage($image);
		$width = imagesx($image);
		$height = imagesy($image);
		$mono = imagecreatetruecolor($width, $height);
		if ($mono === false || !imagecopy($mono, $image, 0, 0, 0, 0, $width, $height)) {
			return false;
		}
		imagefilter($mono, IMG_FILTER_GRAYSCALE);
		imagetruecolortopalette($mono, $dither, 2);
		$indexes = '';
		for ($y = 0; $y < $height; $y++) {
			for ($x = 0; $x < $width; $x++) {
				$indexes .= chr(imagecolorat($mono, $x, $y) & 0xFF);
			}
		}
		// The levels of the colors the picture holds: an image has a pixel, so one at least.
		$levels = [];
		$used = count_chars($indexes, 1);
		if (count($used) === 1) {
			// GD shifts the one color of a flat picture by a few levels either way, so a
			// gray of 128 was black; its color is put back as the mean of the picture's.
			imagecolormatch($this->truecolorOf($image), $mono);
		}
		foreach ($used as $index => $pixels) {
			$color = imagecolorsforindex($mono, $index);
			$levels[$index] = (299 * $color['red'] + 587 * $color['green'] + 114 * $color['blue']) / 1000;   // in thousandths, which sum to one exactly
		}
		$min = min($levels);
		$max = max($levels);
		$threshold = $min === $max ? 128 : ($min + $max) / 2;
		$bits = [];
		foreach ($levels as $index => $level) {
			$bits[chr($index)] = $level >= $threshold ? "\x01" : "\x00";
		}
		return strtr($indexes, $bits);
	}

	/**
	 * Returns a picture as a truecolor image of the same size, which is what GD matches a
	 * palette against: the image itself where it is one, else a copy.
	 * @param \GdImage $image The picture, left as it is.
	 * @return \GdImage The image, or a truecolor copy of it.
	 */
	protected function truecolorOf(\GdImage $image): \GdImage
	{
		if (imageistruecolor($image)) {
			return $image;
		}
		$copy = imagecreatetruecolor(imagesx($image), imagesy($image));
		imagecopy($copy, $image, 0, 0, 0, 0, imagesx($image), imagesy($image));
		return $copy;
	}

	/**
	 * Quantizes an image to at most 256 colors, returning the 768-byte RGB palette and
	 * one palette-index byte per pixel, row-major.
	 * @param \GdImage|\Imagick $image The source image.
	 * @return array The [palette, pixels] pair.
	 */
	public function paletteQuantize(\GdImage|\Imagick $image): array
	{
		$image = $this->gdImage($image);
		$width = imagesx($image);
		$height = imagesy($image);
		$quantized = imagecreatetruecolor($width, $height);
		imagecopy($quantized, $image, 0, 0, 0, 0, $width, $height);
		imagetruecolortopalette($quantized, true, 256);
		// GD shifts the colors it reduces a picture to by a few levels, even where the
		// picture has no more colors than the palette has room for: a white page was
		// (252, 254, 252).  Each is put back as the mean of the pixels it stands for.
		imagecolormatch($this->truecolorOf($image), $quantized);

		$palette = '';
		$total = imagecolorstotal($quantized);
		for ($k = 0; $k < 256; $k++) {
			$c = $k < $total ? imagecolorsforindex($quantized, $k) : ['red' => 0, 'green' => 0, 'blue' => 0];
			$palette .= chr($c['red']) . chr($c['green']) . chr($c['blue']);
		}
		$pixels = '';
		for ($y = 0; $y < $height; $y++) {
			for ($x = 0; $x < $width; $x++) {
				$pixels .= chr(imagecolorat($quantized, $x, $y) & 0xFF);
			}
		}
		return [$palette, $pixels];
	}
}
