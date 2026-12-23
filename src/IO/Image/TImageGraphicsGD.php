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
	 * @var array<string, string> The formats encoded bytes are handed to GD in, by name,
	 *   with the pattern that tells the bytes of that format by their start, as PHP tells
	 *   them for `imagecreatefromstring()`.  Bytes of any other format are given neither to
	 *   GD nor to PHP's size helper, which knows a score of formats GD does not decode and
	 *   inflates a compressed Flash file whole to size it: 71 KB of one were a fatal error
	 *   at a limit of 128M.  AVIF is left out, though a build of GD may read it: its
	 *   container states one size and the coded picture inside it another, GD decodes the
	 *   second and answers with the first, and only the first can be read here -- 919 bytes
	 *   that state 8 by 8 are decoded as 4,000 by 4,000.  A subclass that trusts its files
	 *   names more here to have them decoded: `'AVIF' => '/^\0.{3}ftyp/s'`.
	 */
	public const DecodedFormats = [
		'JPEG' => '/^\xFF\xD8\xFF/',
		'PNG' => '/^\x89PNG\r\n\x1A\n/',
		'GIF' => '/^GIF/',
		'WEBP' => '/^RIFF.{4}WEBP/s',
		'BMP' => '/^BM/',
		'GD2' => '/^gd2\0/',
		'WBMP' => '/^\0(?!.{3}ftyp)/s',
	];

	/**
	 * @var int[] The image types PHP's size helper reads by the same header GD decodes
	 *   from: GIF, PNG, BMP, WebP and AVIF, by the numbers of PHP's `IMAGETYPE_*`
	 *   constants (the last two are spelled out because a build may lack the constant).  A
	 *   size it reads for any other type is not one GD goes by; JPEG is among those
	 *   ({@see jpegSize()}).
	 */
	public const SizedTypes = [1, 3, 6, 18, 19];

	/**
	 * @var array<string, int> The bytes a pixel a picture is held in once decoded, for the
	 *   formats GD holds in a palette.  Any other is counted in full color, at four.
	 */
	private const PaletteBytes = ['GIF' => 1, 'WBMP' => 1];

	/**
	 * @var array<string, int> The forms of a GD2 image that are compressed, a chunk at a
	 *   time, by what they hold: the indexes of a palette, or full color.
	 */
	private const ChunkedForms = ['palette' => 2, 'color' => 4];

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
	 * A palette image's indices are resolved to their colors, and an index past the end of
	 * the palette, which a file may hold and GD keeps as it was read, to black.
	 * @param \GdImage|\Imagick $image The source image.
	 * @return string The RGB24 pixel bytes.
	 */
	public function rgbPixels(\GdImage|\Imagick $image): string
	{
		$image = $this->gdImage($image);
		$width = imagesx($image);
		$height = imagesy($image);
		$data = '';
		if (!imageistruecolor($image)) {
			$colors = [];
			for ($index = 0, $total = imagecolorstotal($image); $index < $total; $index++) {
				$c = imagecolorsforindex($image, $index);
				$colors[$index] = chr($c['red']) . chr($c['green']) . chr($c['blue']);
			}
			for ($y = 0; $y < $height; $y++) {
				for ($x = 0; $x < $width; $x++) {
					$data .= $colors[imagecolorat($image, $x, $y)] ?? "\0\0\0";
				}
			}
			return $data;
		}
		for ($y = 0; $y < $height; $y++) {
			for ($x = 0; $x < $width; $x++) {
				$rgb = imagecolorat($image, $x, $y);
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
	 * Returns the size of the picture encoded image bytes state, in the
	 * {@see DecodedFormats formats} GD is given to decode and by the header GD itself goes
	 * by.  PHP's own size helper answers for {@see SizedTypes those it reads as GD does};
	 * a JPEG ({@see jpegSize()}), whose segments it steps over otherwise than the decoder
	 * does, a WBMP, whose size it reads only up to 2,048 pixels a side ({@see wbmpSize()}),
	 * and GD's own GD2 format, which it does not know ({@see gd2Size()}), are read here.
	 * GD allocates from those headers alone: a WBMP of sixteen bytes that states 16,384 by
	 * 16,384 was given all of it.
	 * @param string $bytes The encoded image bytes.
	 * @return ?array The [width, height] in pixels, or null when the bytes state none GD
	 *   would go by, or are of a format it is not given.
	 */
	public function getEncodedSize(string $bytes): ?array
	{
		return match (static::formatOf($bytes)) {
			null => null,
			'JPEG' => static::jpegSize($bytes),
			'WBMP' => static::wbmpSize($bytes),
			'GD2' => static::gd2Size($bytes),
			default => static::helperSize($bytes),
		};
	}

	/**
	 * Returns what GD takes to decode a picture, as measured where GD is PHP's own and its
	 * memory counts against the `memory_limit`; the system's GD takes the same of memory
	 * the limit does not see.  A picture in full color is held at
	 * {@see TImageFile::BudgetBytesPerDecodedPixel four bytes} a pixel, and that is what a
	 * JPEG, a WebP, a BMP and a GD2 are counted at.  One of a palette is held at one and
	 * counted at four as well, since its pixels are handed out at three.
	 *
	 * - A PNG is read whole before it is made a picture: with an alpha channel at eight
	 *   bytes a pixel together, in full color with none at seven, whatever its depth and
	 *   interlaced or not.
	 * - A WBMP is read at four bytes a pixel into a picture of one: five.
	 *
	 * What a progressive JPEG or a WebP takes beside, up to eight bytes a pixel, is held by
	 * the library that reads the format, outside PHP's limit in every build, and is not
	 * counted.
	 *
	 * The bytes beside those are the buffers a compressed GD2 is read through
	 * ({@see gd2ChunkBytes()}), 64 MB for one of 41 bytes that stated 1 by 1, and what is
	 * lost to the rows, each of which is an allocation of its own and a pointer to it
	 * ({@see allocated()}), so that a BMP of 58 bytes that stated 1 by 15,500,000 took 236
	 * MB.  The encoded bytes are not among them: whoever holds those counts them.
	 * @param string $bytes The encoded image bytes, of which the size was read.
	 * @param int $width The width in pixels they state.
	 * @param int $height The height in pixels they state.
	 * @return int[] The [bytes a pixel, bytes beside them that are to be counted too].
	 */
	public function getDecodedCost(string $bytes, int $width, int $height): array
	{
		$format = static::formatOf($bytes);
		$held = self::PaletteBytes[$format] ?? 4;
		$through = $format === 'WBMP' ? 4 : 0;
		$pointers = 1;
		if ($format === 'PNG') {
			// Gray and palette pictures are one byte a pixel; the color types with either bit
			// of color or alpha, and no palette, are four.
			$type = ord($bytes[25] ?? "\0");
			$held = in_array($type, [2, 4, 6], true) ? 4 : 1;
			$through = $type === 2 ? 3 : $held;
			$pointers = 2;
		}
		$each = max(TImageFile::BudgetBytesPerDecodedPixel, $held + $through);
		$taken = $height * (self::allocated($width * $held) + 8 * $pointers) + $width * $height * $through
			+ ($format === 'GD2' ? static::gd2ChunkBytes($bytes) : 0);
		return [$each, (int) min(PHP_INT_MAX >> 1, max(0, $taken - $each * $width * $height))];
	}

	/**
	 * Returns the memory PHP takes to hold an allocation: at the most a quarter more than a
	 * small one is long, and at the least eight bytes; and from three kilobytes on a run of
	 * whole pages, as many to a chunk of 2 MiB as fit, which for a row of 4,100 bytes is
	 * twice its length.
	 * @param float|int $bytes The bytes asked for.
	 * @return float|int The bytes taken.
	 */
	private static function allocated(float|int $bytes): float|int
	{
		if ($bytes <= 3072) {
			return max(8, $bytes * 1.25);
		}
		$pages = ceil($bytes / 4096);
		return $pages > 511 ? $pages * 4096 : (1 << 21) / floor(511 / $pages);
	}

	/**
	 * Reads the size encoded image bytes state with PHP's own helper, for the formats whose
	 * header that reads as GD does.
	 * @param string $bytes The encoded image bytes.
	 * @return ?array The [width, height] in pixels, or null when the helper knows none, or
	 *   takes the bytes for a type that is none of the {@see SizedTypes}.
	 */
	protected static function helperSize(string $bytes): ?array
	{
		$size = @getimagesizefromstring($bytes);
		// A size of nothing is no size.
		return $size !== false && in_array($size[2], static::SizedTypes, true) && $size[0] > 0 && $size[1] > 0 ? [$size[0], $size[1]] : null;
	}

	/**
	 * Tells which of the {@see DecodedFormats} encoded bytes are in, by how they start.
	 * @param string $bytes The encoded image bytes.
	 * @return ?string The name of the format, or null for bytes of none of them.
	 */
	protected static function formatOf(string $bytes): ?string
	{
		foreach (static::DecodedFormats as $format => $pattern) {
			if (preg_match($pattern, $bytes) === 1) {
				return $format;
			}
		}
		return null;
	}

	/**
	 * Reads the size a JPEG states, by the walk its decoder makes to the first frame
	 * header.  Every marker is found as the decoder finds one: whatever is not `FF` is
	 * passed over, a run of `FF` is fill, and `FF 00` is no marker.  A restart marker and
	 * `TEM` have no length, and every other marker before the frame states one of two
	 * bytes or more, itself included.  PHP's size helper gives a restart marker a length: a
	 * JPEG of 698 bytes whose restart marker stood before a segment read there as 8 by 8,
	 * and was decoded as the 20,000 by 20,000 that its frame states.
	 * @param string $bytes The encoded image bytes.
	 * @return ?array The [width, height] in pixels, or null when the bytes are no JPEG or
	 *   the decoder comes to no frame in them: to the scan, the end of the image, a second
	 *   start of one or a marker it does not know first.
	 */
	public static function jpegSize(string $bytes): ?array
	{
		if (!str_starts_with($bytes, "\xFF\xD8")) {
			return null;
		}
		$length = strlen($bytes);
		$at = 2;
		while (($at = strpos($bytes, "\xFF", $at)) !== false) {
			$at += strspn($bytes, "\xFF", $at);
			$marker = ord($bytes[$at] ?? "\0");
			$at++;
			if ($marker <= 0x01 || ($marker >= 0xD0 && $marker <= 0xD7)) {
				if ($at >= $length) {
					return null;
				}
				continue;
			}
			// Tables, application segments, comments, a restart interval, a number of lines.
			$isSegment = in_array($marker, [0xC4, 0xCC, 0xDB, 0xDC, 0xDD, 0xFE], true) || ($marker >= 0xE0 && $marker <= 0xEF);
			$isFrame = $marker >= 0xC0 && $marker <= 0xCF && $marker !== 0xC8 && !$isSegment;
			if ((!$isSegment && !$isFrame) || $at + ($isFrame ? 7 : 2) > $length) {
				return null;
			}
			if ($isFrame) {
				// Past the length of the segment and the bits of a sample.
				[, $height, $width] = unpack('n2', $bytes, $at + 3);
				return $width > 0 && $height > 0 ? [$width, $height] : null;
			}
			$at = min($length, $at + max(2, unpack('n', $bytes, $at)[1]));
		}
		return null;
	}

	/**
	 * Reads the size a WBMP states, by the grammar GD reads one with: a type byte of zero,
	 * the bytes of a fixed header up to the first without its high bit, then the width and
	 * the height as multi-byte integers of seven bits a byte.
	 * @param string $bytes The encoded image bytes.
	 * @return ?array The [width, height] in pixels, or null when the bytes state none.
	 */
	protected static function wbmpSize(string $bytes): ?array
	{
		$at = 1;   // past the type, the zero byte the format is told by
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
	 * and the height as sixteen-bit numbers, most significant byte first.  A compressed one
	 * goes on with how many chunks the picture is cut into and the length of each, and GD
	 * allocates from those as well before it reads a chunk, so one of more chunks than the
	 * size makes, or of a chunk longer than the bytes there are, states no size.  What it
	 * allocates for the chunks is told by {@see gd2ChunkBytes()}.
	 * @param string $bytes The encoded image bytes.
	 * @return ?array The [width, height] in pixels, or null when the bytes state none.
	 */
	protected static function gd2Size(string $bytes): ?array
	{
		if (strlen($bytes) < 18) {
			return null;
		}
		[$width, $height, $side, $form, $across, $down] = array_values(unpack('n6', $bytes, 6));
		if ($width < 1 || $height < 1) {
			return null;
		}
		if (in_array($form, self::ChunkedForms, true)) {
			$chunks = $across * $down;
			if ($side < 1 || $across > intdiv($width, $side) + 1 || $down > intdiv($height, $side) + 1 || !self::holdsChunks($bytes, $chunks)) {
				return null;
			}
		}
		return [$width, $height];
	}

	/**
	 * Returns the bytes GD allocates to read the chunks of a GD2 image: a square of the
	 * side its header states, at four bytes a pixel or, of a palette, one, and the longest
	 * chunk as it is stored.
	 * @param string $bytes The encoded image bytes, of which a size was read.
	 * @return int The bytes; none for an image that is not compressed.
	 */
	protected static function gd2ChunkBytes(string $bytes): int
	{
		[$side, $form, $across, $down] = array_values(unpack('n4', $bytes, 10));
		if (!in_array($form, self::ChunkedForms, true)) {
			return 0;
		}
		$longest = 0;
		for ($chunk = 0, $chunks = $across * $down; $chunk < $chunks; $chunk++) {
			$longest = max($longest, unpack('N', $bytes, 22 + 8 * $chunk)[1]);
		}
		return $side * $side * ($form === self::ChunkedForms['color'] ? 4 : 1) + $longest;
	}

	/**
	 * Tells whether a compressed GD2 image holds the list of its chunks, eight bytes each
	 * after the header, and states no chunk longer than the image is.
	 * @param string $bytes The encoded image bytes.
	 * @param int $chunks How many chunks the header states.
	 * @return bool Whether it does.
	 */
	private static function holdsChunks(string $bytes, int $chunks): bool
	{
		$length = strlen($bytes);
		if (18 + 8 * $chunks > $length) {
			return false;
		}
		for ($chunk = 0; $chunk < $chunks; $chunk++) {
			if (unpack('N', $bytes, 22 + 8 * $chunk)[1] > $length) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Decodes encoded image bytes (JPEG, PNG, ...) into an image.  Bytes that are none of
	 * the {@see DecodedFormats} are not given to GD.
	 * @param string $bytes The encoded image bytes.
	 * @return false|\GdImage The decoded image, or false when undecodable or of a format
	 *   that is not decoded.
	 */
	public function decode(string $bytes): false|\GdImage
	{
		return static::formatOf($bytes) === null ? false : @imagecreatefromstring($bytes);
	}

	/**
	 * Encodes an image.  GD writes each format only when the extension was built with
	 * it, which {@see supports()} reports.  PNG is lossless: the quality is mapped onto
	 * GD's inverted 0-9 zlib compression level rather than discarded.  A quality outside
	 * {@see MinQuality} to {@see MaxQuality} is taken as the nearer of the two: GD refuses
	 * one with an error of PHP's own.  GD writes WebP from full color alone, so a palette
	 * image is written from a {@see trueColor() copy in full color}; so is a PNG of a
	 * palette image that names a color past the end of its palette, which GD writes as
	 * another color, or gives up on part of the way through and says it has written.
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
		if (!imageistruecolor($image) && ($format === self::FormatWebP || ($format === self::FormatPng && !$this->namesItsColors($image)))) {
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
	 * Tells whether every pixel of a palette image names a color its palette holds.
	 * @param \GdImage $image The palette image.
	 * @return bool Whether they do.
	 */
	private function namesItsColors(\GdImage $image): bool
	{
		$colors = imagecolorstotal($image);
		$width = imagesx($image);
		$height = $colors > 255 ? 0 : imagesy($image);   // a full palette holds whatever an index can name
		for ($y = 0; $y < $height; $y++) {
			for ($x = 0; $x < $width; $x++) {
				if (imagecolorat($image, $x, $y) >= $colors) {
					return false;
				}
			}
		}
		return true;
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
