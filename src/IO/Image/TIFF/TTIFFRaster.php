<?php

/**
 * TTIFFRaster class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/pradosoft/prado
 * @license https://github.com/pradosoft/prado/blob/master/LICENSE
 */

namespace Prado\IO\Image\TIFF;

use Prado\Exceptions\TIOException;
use Prado\IO\Compression\TCCITTFaxCompressor;
use Prado\IO\Compression\THorizontalPredictor;
use Prado\IO\Compression\TLZWCompressor;
use Prado\IO\Compression\TPackBitsCompressor;
use Prado\IO\Image\TImageFile;
use Prado\IO\Image\TImageGraphics;
use Prado\IO\Image\TSourceRange;

/**
 * TTIFFRaster class.
 *
 * Decodes a baseline TIFF raster to RGB24 pixels.  It reads both organizations —
 * strips (`StripOffsets`) and tiles (`TileOffsets`, blitting each padded tile into
 * place) — in either planar configuration (chunky and separate planes), in either byte
 * order and either fill order (the reversed order is bit-mirrored per byte), through the
 * uncompressed, PackBits, LZW, and CCITT fax codings, undoing the horizontal predictor at
 * any whole-byte sample width and the floating-point predictor.
 *
 * Every `SampleFormat` with a meaning as a colour converts: unsigned integers at 1, 2, 4,
 * 8, 16, and 32 bits; signed integers at 8, 16, and 32, offset so the most negative value
 * is black; and IEEE floating point at 16 (half), 24, 32, and 64 bits, scaled from
 * `SMinSampleValue`–`SMaxSampleValue` or 0.0–1.0 when those are absent, and clamped.  The
 * "undefined" format is read as unsigned, as the specification directs.  Wider samples are
 * reduced to their most significant byte.
 *
 * Every baseline and extension photometric interpretation converts: white-is-zero and
 * black-is-zero grayscale, RGB, palette color (through the `ColorMap`), `Separated`
 * CMYK, `YCbCr` (honoring `YCbCrSubSampling`, including the subsampled unit layout),
 * and CIE/ICC `L*a*b*`.  A raster whose form is genuinely outside this set answers null
 * rather than guessing: complex samples, samples of mixed formats or depths, a palette
 * index that is not an unsigned byte or less, and an L*a*b* sample that is not unsigned,
 * since that photometric already defines the signs of a* and b*.
 *
 * Nothing is sized from what the file states before the
 * {@see TImageGraphics::getMaxPixels() pixel ceiling} has been asked about it, and what is
 * built afterwards is built from the blocks and the values the file holds: a plane for
 * each plane a block supplies, a sample range for each value of the range tags.  A block
 * may be the bytes themselves or, in a file opened lazily, the {@see TSourceRange} they
 * were left in, which is read only once the
 * {@see TImageFile::assertHeldSize() file ceiling} allows its length.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 */
class TTIFFRaster
{
	/**
	 * @var class-string<TCCITTFaxCompressor> The class created for CCITT fax codecs.
	 *   A subclass names its own here to have that created instead.
	 */
	public const FaxCompressorClass = TCCITTFaxCompressor::class;

	/**
	 * @var class-string<TImageGraphics> The graphics facade this class draws through.
	 *   A subclass names its own here to have that used instead.
	 */
	public const GraphicsClass = TImageGraphics::class;

	/** The PhotometricInterpretation of a white-is-zero grayscale raster. */
	public const WhiteIsZero = 0;

	/** The PhotometricInterpretation of a black-is-zero grayscale raster. */
	public const BlackIsZero = 1;

	/** The PhotometricInterpretation of an RGB raster. */
	public const Rgb = 2;

	/** The PhotometricInterpretation of a palette-color raster. */
	public const Palette = 3;

	/** The PhotometricInterpretation of a transparency mask. */
	public const Mask = 4;

	/** The PhotometricInterpretation of a separated (CMYK) raster. */
	public const Separated = 5;

	/** The PhotometricInterpretation of a YCbCr raster. */
	public const YCbCr = 6;

	/** The PhotometricInterpretation of a CIE L*a*b* raster. */
	public const CieLab = 8;

	/** The PhotometricInterpretation of an ICC L*a*b* raster. */
	public const ICCLab = 9;

	/** The SampleFormat of unsigned integer samples, the default. */
	public const FormatUnsigned = 1;

	/** The SampleFormat of two's-complement signed integer samples. */
	public const FormatSigned = 2;

	/** The SampleFormat of IEEE floating-point samples. */
	public const FormatFloat = 3;

	/** The SampleFormat the specification leaves undefined, to be read as unsigned. */
	public const FormatUndefined = 4;

	/**
	 * The bits per sample each decodable SampleFormat admits.  The complex formats (5 and
	 * 6) are absent: a complex sample has no colour to show.
	 */
	public const FormatDepths = [
		self::FormatUnsigned => [1, 2, 4, 8, 16, 32],
		self::FormatSigned => [8, 16, 32],
		self::FormatFloat => [16, 24, 32, 64],
	];

	/** The Compression values of the CCITT fax codings: Modified Huffman, Group 3, Group 4. */
	public const FaxCompressions = [2, 3, 4];

	/**
	 * The Compression values whose strips and tiles are each a JPEG stream: JPEG as TIFF
	 * has had it since its sixth revision's supplement, and the lossy JPEG of DNG.  The
	 * older JPEG (6) is laid out by fields of its own and is not among them.
	 */
	public const JpegCompressions = [7, 34892];

	/**
	 * Decodes an IFD's raster to RGB24 pixels, row-major, three bytes per pixel.
	 * @param TTIFFIfd $ifd The image IFD, carrying its strip or tile data as the
	 *   offsets tag's {@see TTIFFTag::getExternalData() external data}.
	 * @param int $width The image width in pixels.
	 * @param int $height The image height in pixels.
	 * @param bool $bigEndian Whether the document is big-endian (MM), the order its
	 *   multi-byte samples are stored in.
	 * @throws TIOException When the declared dimensions, samples, tiles or fax rows exceed
	 *   the {@see TImageGraphics::getMaxPixels() pixel ceiling}, when a block left in the
	 *   source of a lazily opened file is longer than the
	 *   {@see TImageFile::getMaxFileSize() file ceiling} lets be read whole, or when that
	 *   source ends before the block does or cannot be read.
	 * @return ?string The RGB pixel bytes, or null when the raster form is unsupported.
	 */
	public static function toRgb(TTIFFIfd $ifd, int $width, int $height, bool $bigEndian): ?string
	{
		if ($width < 1 || $height < 1) {
			return null;
		}
		static::GraphicsClass::assertPixelCount($width, $height);   // before any buffer is sized from them
		$geometry = static::readGeometry($ifd, $width, $height, $bigEndian);
		if ($geometry === null) {
			return null;
		}
		// The ceiling counts samples as well as pixels: sixty thousand samples a pixel, or
		// a tile far larger than the picture, sizes a buffer just as a huge picture does.
		$sampleBytes = $geometry['samples'] * max(1, intdiv($geometry['bits'], 8));
		static::GraphicsClass::assertSampleCount($width, $height, $sampleBytes);
		$tiled = $geometry['tileWidth'] > 0 && $geometry['tileLength'] > 0;
		if ($tiled) {
			static::GraphicsClass::assertSampleCount($geometry['tileWidth'], $geometry['tileLength'], $sampleBytes);
		}
		if (in_array($geometry['compression'], self::FaxCompressions, true)) {
			static::assertFaxColumns(
				$tiled ? $geometry['tileWidth'] : $width,
				$tiled ? $geometry['tileLength'] : min($height, max(1, $geometry['rowsPerStrip'])),
				$width,
				$height,
			);
		}
		if ($geometry['format'] === self::FormatFloat) {
			$geometry['range'] = static::sampleRange($ifd, $geometry['samples']);
		}

		if ($geometry['photometric'] === self::YCbCr && $geometry['subsampling'] !== [1, 1]) {
			return static::decodeSubsampledYCbCr($ifd, $geometry, $width, $height);
		}

		$samples = static::decodeSamples($ifd, $geometry, $width, $height);
		if ($samples === null) {
			return null;
		}
		return static::samplesToRgb($samples, $geometry, $width, $height, $ifd);
	}

	/** @var int[] The compressions that are a zlib stream: Deflate, and the number Adobe gave it first. */
	public const DeflateCompressions = [8, 32946];

	/** @var int How many bytes of a zlib stream are handed to zlib at once to find where it ends. */
	protected const InflateStep = 2048;

	/** @var int The most samples a pixel a raster is measured with: past it the file states no picture. */
	protected const MaxMeasuredSamples = 0xFFFF;

	/**
	 * Measures how much of each strip or tile of an image is the picture: the bytes its
	 * rows are decoded from.  A strip is as long as its byte count says and the picture
	 * as long as its rows, so what a count states beyond them is read by no decoder, and
	 * is whatever was put there.
	 *
	 * Where a block ends is told by the coding: an uncompressed one after the bytes of
	 * its rows, an LZW, a PackBits or a fax-coded one where the decoding of those rows
	 * stops ({@see TCCITTFaxCompressor::measure()}, which takes the codes that end the data
	 * with them), a Deflate one where its stream ends and a JPEG one at the marker that
	 * ends its stream ({@see measureJpeg()}).  The older JPEG says where it ends only
	 * through fields of its own, and a block in that, or in any other coding, or of a
	 * raster this class does not model, is not measured; neither is a compressed block a
	 * lazy read left in its source, which measuring would read whole.  A block the
	 * picture has no rows for is none of it.
	 *
	 * Nothing is decoded to a picture and nothing is sized by what the file states: the
	 * work is the reading of the bytes the blocks hold.  A fax-coded block is the one
	 * that work is counted for.  Its rows are passed over through the lists of their
	 * changes of color, which is all that is held of it, so it is measured wherever
	 * those lists fit ({@see faxListPixels()}), whatever the pixels of the picture; and
	 * it costs the most of any coding, a step for each of its codes, which may be a bit
	 * long, and for each of its rows.  So the caller may say how much of that it gives:
	 * a block is counted as its bytes and its rows together ({@see faxWork()}), and one
	 * that would pass what is left is not measured.
	 * @param TTIFFIfd $ifd The image IFD, carrying its strip or tile data as the offsets
	 *   tag's {@see TTIFFTag::getExternalData() external data}.
	 * @param ?int $faxWork The bytes and rows of fax-coded data that may still be
	 *   measured, less on return by what was; null for any number.
	 * @return array{0: array<int, array<int, int>>, 1: int, 2: int} By the id of the
	 *   offsets tag and the place of a block among its blocks, how many leading bytes of
	 *   the block are the picture's, where that is fewer than it holds; how many blocks
	 *   were not measured; and how many of those were fax-coded ones past the work that
	 *   was left.
	 */
	public static function measureBlocks(TTIFFIfd $ifd, ?int &$faxWork = null): array
	{
		$held = [];
		foreach ([273, 324] as $id) {
			$blocks = $ifd->getTag($id)?->getExternalData();
			if ($blocks !== null && $blocks !== []) {
				$held[$id] = $blocks;
			}
		}
		if ($held === []) {
			return [[], 0, 0];
		}
		$unmeasured = [[], array_sum(array_map('count', $held)), 0];
		$first = static fn (int $id): int => $ifd->getTag($id)?->getIntegers()[0] ?? 0;
		$width = $first(256);
		$height = $first(257);
		$geometry = $width < 1 || $height < 1 ? null : static::readGeometry($ifd, $width, $height, false);
		if ($geometry === null || $geometry['samples'] > static::MaxMeasuredSamples) {
			return $unmeasured;
		}
		// Color laid out in units is rows of another length, which only a JPEG stream,
		// ending where its own marker says, is measured without.
		if ($geometry['photometric'] === self::YCbCr && $geometry['subsampling'] !== [1, 1] && !in_array($geometry['compression'], self::JpegCompressions, true)) {
			return $unmeasured;
		}
		$planes = $geometry['planar'] === 2 ? $geometry['samples'] : 1;
		$perPlane = $geometry['planar'] === 2 ? 1 : $geometry['samples'];
		$tiled = $geometry['tileWidth'] > 0 && $geometry['tileLength'] > 0;
		$fax = in_array($geometry['compression'], self::FaxCompressions, true);
		$listPixels = !$fax ? 0 : static::faxListPixels(
			$tiled ? $geometry['tileWidth'] : $width,
			$tiled ? $geometry['tileLength'] : min($height, max(1, $geometry['rowsPerStrip'])),
		);
		if ($listPixels > static::GraphicsClass::getMaxPixels()) {
			return $unmeasured;   // rows wider than the lists of their changes may be held for
		}
		$id = $tiled ? 324 : 273;
		$placed = static::gatherBlocks($ifd, $geometry, $width, $height, $planes);
		if ($placed === null) {
			return $unmeasured;
		}
		$used = [];
		$over = 0;
		$missed = count($held[$id === 273 ? 324 : 273] ?? []);   // blocks of the form the picture is not stored in
		foreach ($held[$id] as $index => $block) {
			$rowBytes = isset($placed[$index]) ? intdiv($placed[$index]['width'] * $geometry['bits'] * $perPlane + 7, 8) : 0;
			$rows = $placed[$index]['rows'] ?? 0;
			$length = is_string($block) ? strlen($block) : $block->getLength();
			$needed = $rowBytes > intdiv(PHP_INT_MAX, max(1, $rows)) ? null : $rowBytes * $rows;
			// What decoding the block costs, where it is decoded: fax-coded rows held whole.
			$work = $fax && $needed !== null && $needed > 0 && is_string($block) ? static::faxWork($length, $rows) : 0;
			if ($faxWork !== null && $work > $faxWork) {
				$missed++;
				$over++;
				continue;
			}
			if ($faxWork !== null) {
				$faxWork -= $work;
			}
			$picture = $needed === null ? null : static::measureBlock($block, $geometry, $needed, $placed[$index]['width'] ?? 0, $rows);
			if ($picture === null) {
				$missed++;
			} elseif ($picture < $length) {
				$used[$id][$index] = $picture;
			}
		}
		return [$used, $missed, $over];
	}

	/**
	 * Counts what measuring a fax-coded block costs: its bytes and its rows together.  A
	 * decoder takes a step for each code and for each row, a code is a bit at its
	 * shortest and no row is coded in less, so the steps are no more than the bits of
	 * the block and the rows it is read for.  Measured, a step is cheapest where it is
	 * one of many in a byte, and the most a block cost was 0.7 microseconds for each of
	 * its bytes and 0.3 for each of its rows: a page of text at 300 pixels an inch,
	 * 58 KB and 3,508 rows, took 0.02 seconds.
	 * @param int $length The bytes of the block.
	 * @param int $rows The rows it is to decode to.
	 * @return int The cost: the bytes, and the rows that so many bytes can hold.
	 */
	protected static function faxWork(int $length, int $rows): int
	{
		return $length + min($rows, $length * 8);
	}

	/**
	 * Measures how much of one block is the picture.
	 * @param string|TSourceRange $block The block: its bytes, or the range a lazily opened
	 *   file left them in.
	 * @param array $geometry The geometry of the image.
	 * @param int $needed The bytes the rows of the block decode to: none for a block the
	 *   picture has no rows for.
	 * @param int $width The pixels in a row of the block.
	 * @param int $rows The rows of the block.
	 * @return ?int The number of leading bytes that are the picture's, or null when the
	 *   block is not measured.
	 */
	protected static function measureBlock(TSourceRange|string $block, array $geometry, int $needed, int $width, int $rows): ?int
	{
		$compression = $geometry['compression'];
		if ($compression === 1 || $needed === 0) {
			return min($needed, is_string($block) ? strlen($block) : $block->getLength());
		}
		if (!is_string($block)) {
			return null;
		}
		if ($compression === 5) {
			return TLZWCompressor::measure($block, $needed);
		}
		if ($compression === 32773) {
			return TPackBitsCompressor::measure($block, $needed);
		}
		if (in_array($compression, self::FaxCompressions, true)) {
			// One sample of one bit, as the decoder takes it; the codes in the order of
			// their bits, which the reversed fill order stores the other way about.
			return $geometry['bits'] !== 1 || $geometry['samples'] !== 1 ? null : static::FaxCompressorClass::measure(
				$geometry['fillOrder'] === 2 ? static::reverseBits($block) : $block,
				$width,
				static::faxMode($geometry),
				$rows,
			);
		}
		if (in_array($compression, self::JpegCompressions, true)) {
			return static::measureJpeg($block);
		}
		return in_array($compression, self::DeflateCompressions, true) ? static::measureDeflate($block, $needed) : null;
	}

	/**
	 * Says which of the fax codings a fax-coded image is in.
	 * @param array $geometry The geometry of the image.
	 * @return int A coding mode of {@see TCCITTFaxCompressor}.
	 */
	protected static function faxMode(array $geometry): int
	{
		return match ($geometry['compression']) {
			2 => TCCITTFaxCompressor::ModifiedHuffman,
			3 => ($geometry['t4options'] & 1) ? TCCITTFaxCompressor::Group3TwoD : TCCITTFaxCompressor::Group3,
			default => TCCITTFaxCompressor::Group4,
		};
	}

	/**
	 * Measures a JPEG block: a JPEG stream, which ends with its end-of-image marker.  The
	 * marker is come to and not searched for, since the two bytes of it may stand inside
	 * a segment as anything: each segment is stepped over by the length it states, and
	 * the coded data of a scan by its own rule, in which the byte 0xFF is followed by a
	 * zero where it is data and by a restart marker where the coding starts again.
	 * @param string $data The block.
	 * @return ?int The length of the stream, its end-of-image marker included, or null
	 *   when the block is no JPEG stream or has no end.
	 */
	protected static function measureJpeg(string $data): ?int
	{
		$length = strlen($data);
		if (!str_starts_with($data, "\xFF\xD8")) {
			return null;
		}
		$at = 2;
		while ($at + 1 < $length) {
			$marker = ord($data[$at + 1]);
			if ($data[$at] !== "\xFF" || $marker === 0x00) {
				return null;   // between two segments stands a marker and nothing else
			}
			if ($marker === 0xFF) {
				$at++;   // a fill byte ahead of a marker
				continue;
			}
			$at += 2;
			if ($marker === 0xD9) {
				return $at;
			}
			if ($marker === 0x01 || ($marker >= 0xD0 && $marker <= 0xD8)) {
				continue;   // a marker that stands alone
			}
			$size = $at + 2 <= $length ? unpack('n', $data, $at)[1] : 0;
			if ($size < 2 || $at + $size > $length) {
				return null;
			}
			$at += $size;
			while ($marker === 0xDA) {
				// The coded data of the scan, to the first 0xFF that is neither data nor a restart.
				$next = strpos($data, "\xFF", $at);
				if ($next === false || $next + 1 >= $length) {
					return null;
				}
				$code = ord($data[$next + 1]);
				if ($code !== 0x00 && ($code < 0xD0 || $code > 0xD7)) {
					$at = $next;
					break;
				}
				$at = $next + 2;
			}
		}
		return null;
	}

	/**
	 * Measures a Deflate block: where its zlib stream ends.  The stream is inflated a
	 * step at a time and what it inflates to is let go, so nothing is held; one that
	 * inflates to more than the rows of its block is given up, since where the rows end
	 * within it is then for a decoder to say.
	 * @param string $data The block.
	 * @param int $needed The bytes the rows of the block decode to.
	 * @return ?int The length of the stream -- all of the block where the stream has no
	 *   end in it -- or null when it is not measured: no stream, one that inflates past
	 *   its rows, or no ext-zlib to follow it with.
	 */
	protected static function measureDeflate(string $data, int $needed): ?int
	{
		if (!static::hasZlib()) {
			return null;
		}
		$context = inflate_init(ZLIB_ENCODING_DEFLATE);
		$inflated = 0;
		for ($at = 0, $length = strlen($data); $at < $length; $at += static::InflateStep) {
			// Silenced: the warning is how zlib says the bytes are no stream.
			$piece = @inflate_add($context, substr($data, $at, static::InflateStep), ZLIB_SYNC_FLUSH);
			if ($piece === false || ($inflated += strlen($piece)) > $needed) {
				return null;
			}
			if (inflate_get_status($context) === ZLIB_STREAM_END) {
				return inflate_get_read_len($context);
			}
		}
		return $length;
	}

	/**
	 * Indicates whether ext-zlib, which is suggested rather than required, is loaded.
	 * @return bool Whether a zlib stream can be followed to its end.
	 */
	protected static function hasZlib(): bool
	{
		return function_exists('inflate_init');
	}

	/**
	 * Refuses a fax-coded raster whose rows are too wide to decode within the
	 * {@see TImageGraphics::getMaxPixels() pixel ceiling}: the pixels of the picture and
	 * what the lists of a row's changes count as ({@see faxListPixels()}) together.  A
	 * picture of two rows a million pixels wide is refused where one of a thousand rows
	 * of a thousand is not.
	 * @param int $columns The width of a coded row: the picture's, or a tile's.
	 * @param int $rows The rows of a block: those of a strip, or of a tile.
	 * @param int $width The image width in pixels.
	 * @param int $height The image height in pixels.
	 * @throws TIOException When the rows are over the ceiling.
	 */
	protected static function assertFaxColumns(int $columns, int $rows, int $width, int $height): void
	{
		$ceiling = static::GraphicsClass::getMaxPixels();
		$lists = static::faxListPixels($columns, $rows);
		if ($width * $height + $lists > $ceiling) {
			throw new TIOException('imagegraphics_faxrows_too_large', $width, $height, $columns, $ceiling, intdiv($lists, max(1, $columns)));
		}
	}

	/**
	 * Counts the lists of a fax-coded row's changes of color as pixels of the
	 * {@see TImageGraphics::getMaxPixels() pixel ceiling}.  The fax codec decodes a row
	 * through the list of its changes, held beside the list of the row above it where the
	 * block has one, and where a row changes at every pixel each list is
	 * {@see TCCITTFaxCompressor::ChangeListBytesPerColumn} bytes a column: more than the
	 * {@see TImageFile::BudgetBytesPerPixel} the ceiling allows a pixel, and for one row,
	 * however many the picture has.  So each column of a row is counted as that many
	 * pixels.  They are all that passing over the rows of a block holds, which is why a
	 * block is measured by them alone ({@see measureBlocks()}); decoding it to a picture
	 * holds the picture as well ({@see assertFaxColumns()}).
	 * @param int $columns The width of a coded row: the picture's, or a tile's.
	 * @param int $rows The rows of a block: those of a strip, or of a tile.
	 * @return int The pixels the lists count as.
	 */
	protected static function faxListPixels(int $columns, int $rows): int
	{
		$lists = $rows > 1 ? 2 : 1;
		return $columns * intdiv($lists * static::FaxCompressorClass::ChangeListBytesPerColumn + TImageFile::BudgetBytesPerPixel - 1, TImageFile::BudgetBytesPerPixel);
	}

	/**
	 * Reads the raster geometry tags, rejecting the forms this decoder does not model.
	 * @param TTIFFIfd $ifd The image IFD.
	 * @param int $width The image width.
	 * @param int $height The image height.
	 * @param bool $bigEndian Whether multi-byte samples are big-endian.
	 * @return ?array The geometry, or null when unsupported.  Nothing in it is sized by a
	 *   number the file states; the sample range of a floating-point raster is left empty
	 *   for {@see toRgb()} to read after the ceilings.
	 */
	protected static function readGeometry(TTIFFIfd $ifd, int $width, int $height, bool $bigEndian): ?array
	{
		// Asked for as whole numbers: a field stored as a float or a rational names none,
		// and a float that is no number at all cannot be made one.
		$first = static fn (int $id, int $default): int => $ifd->getTag($id)?->getIntegers()[0] ?? $default;
		$bitsList = $ifd->getTag(258)?->getIntegers() ?? [];
		$bits = $bitsList[0] ?? 1;
		foreach ($bitsList as $depth) {
			if ($depth !== $bits) {
				return null;   // mixed sample depths
			}
		}
		$formats = $ifd->getTag(339)?->getIntegers() ?? [];
		$format = $formats[0] ?? self::FormatUnsigned;
		foreach ($formats as $each) {
			if ($each !== $format) {
				return null;   // mixed sample formats
			}
		}
		if ($format === self::FormatUndefined) {
			$format = self::FormatUnsigned;
		}
		if (!in_array($bits, self::FormatDepths[$format] ?? [], true)) {
			return null;
		}
		$photometric = $first(262, self::BlackIsZero);
		if ($photometric === self::Palette && ($format !== self::FormatUnsigned || $bits > 8)) {
			return null;   // an index is an unsigned byte or less
		}
		if (($photometric === self::CieLab || $photometric === self::ICCLab) && $format !== self::FormatUnsigned) {
			return null;   // the photometric already says which of L*, a*, b* are signed
		}
		$predictor = $first(317, 1);
		$predictable = match ($predictor) {
			1 => true,
			2 => $bits >= 8,                       // differences of whole-byte samples
			3 => $format === self::FormatFloat,    // the floating-point predictor
			default => false,
		};
		if (!$predictable) {
			return null;
		}
		$samples = max(1, $first(277, 1));
		$planar = $first(284, 1);
		if ($planar !== 1 && $planar !== 2) {
			return null;
		}
		$subsampling = $ifd->getTag(530)?->getIntegers() ?? [];
		$subsampling = count($subsampling) >= 2 ? [$subsampling[0], $subsampling[1]] : [1, 1];

		return [
			'compression' => $first(259, 1),
			'photometric' => $photometric,
			'bits' => $bits,
			'format' => $format,
			'bigEndian' => $bigEndian,
			'range' => [],   // read by toRgb() once the ceilings have been asked
			'samples' => $samples,
			'planar' => $planar,
			'fillOrder' => $first(266, 1),
			't4options' => $first(292, 0),
			'predictor' => $predictor,
			'rowsPerStrip' => $first(278, $height),
			'tileWidth' => $first(322, 0),
			'tileLength' => $first(323, 0),
			'subsampling' => $subsampling,
			'maxValue' => $bits >= 8 ? 255 : (1 << $bits) - 1,
		];
	}

	/**
	 * Reads the range each floating-point sample is scaled from: `SMinSampleValue` and
	 * `SMaxSampleValue`, one value per sample or one for all, else 0.0 to 1.0.  A range
	 * that is empty or inverted scales nothing, so it too falls back to 0.0 to 1.0.
	 *
	 * There is a pair for each sample the two tags hold a value for and no more, the first
	 * standing for every sample past them: the tags are as long as the file made them,
	 * where the samples per pixel are a number it only states, and a pair for each of two
	 * thousand million stated samples is what a file of 138 bytes ended the process with.
	 * @param TTIFFIfd $ifd The image IFD.
	 * @param int $samples The samples per pixel.
	 * @return non-empty-array<int, array{float, float}> The [low, high] pair of each sample
	 *   the tags name, the first being that of every sample they do not.
	 */
	protected static function sampleRange(TTIFFIfd $ifd, int $samples): array
	{
		$lows = array_values((array) ($ifd->getTag(340)?->getValues() ?? []));
		$highs = array_values((array) ($ifd->getTag(341)?->getValues() ?? []));
		$range = [];
		for ($sample = 0, $named = min($samples, max(1, count($lows), count($highs))); $sample < $named; $sample++) {
			$low = (float) ($lows[$sample] ?? $lows[0] ?? 0.0);
			$high = (float) ($highs[$sample] ?? $highs[0] ?? 1.0);
			$range[] = $high > $low ? [$low, $high] : [0.0, 1.0];
		}
		return $range;
	}

	/**
	 * Decodes every block into one interleaved buffer of samples, one byte per sample
	 * (wider samples are reduced to their most significant byte).
	 *
	 * Blocks as wide as the picture — strips, and tiles one across — arrive in row order,
	 * so their rows are appended; narrower tiles are written into place.  Neither copies
	 * the buffer to add to it, which a replacement in the middle of a string would do once
	 * for every row.
	 *
	 * A separate plane is made when a block supplies it, never for the count the file
	 * states: the blocks are as many as the file holds, and a plane none of them supplies
	 * is the zeros the interleaved buffer starts as.
	 * @param TTIFFIfd $ifd The image IFD.
	 * @param array $geometry The {@see readGeometry()} geometry.
	 * @param int $width The image width.
	 * @param int $height The image height.
	 * @return ?string The interleaved sample bytes, or null when the data is unusable.
	 */
	protected static function decodeSamples(TTIFFIfd $ifd, array $geometry, int $width, int $height): ?string
	{
		$planes = $geometry['planar'] === 2 ? $geometry['samples'] : 1;
		$perPlane = $geometry['planar'] === 2 ? 1 : $geometry['samples'];
		$blocks = static::gatherBlocks($ifd, $geometry, $width, $height, $planes);
		if ($blocks === null) {
			return null;
		}

		$size = $width * $height * $perPlane;
		$tiled = $geometry['tileWidth'] > 0 && $geometry['tileLength'] > 0;
		$inRows = !$tiled || $geometry['tileWidth'] >= $width;
		$planeData = [];
		foreach ($blocks as $block) {
			$decoded = static::decodeBlock($block['data'], $geometry, $block['width'], $block['rows'], $perPlane, $block['plane']);
			if ($decoded === null) {
				return null;
			}
			$planeData[$block['plane']] ??= $inRows ? '' : str_repeat("\0", $size);
			if ($inRows) {
				static::appendRows($planeData[$block['plane']], $decoded, $block, $width, $height, $perPlane);
			} else {
				static::blit($planeData[$block['plane']], $decoded, $block, $width, $height, $perPlane);
			}
		}
		if ($planes === 1) {
			return str_pad($planeData[0] ?? '', $size, "\0");   // rows no block supplied
		}

		// Interleave the separate planes into chunky samples, each as far as its rows go.
		$out = str_repeat("\0", $width * $height * $geometry['samples']);
		foreach ($planeData as $plane => $data) {
			for ($i = 0, $pixels = strlen($data); $i < $pixels; $i++) {
				$out[$i * $geometry['samples'] + $plane] = $data[$i];
			}
		}
		return $out;
	}

	/**
	 * Gathers the strip or tile blocks with their positions in the raster.
	 * @param TTIFFIfd $ifd The image IFD.
	 * @param array $geometry The geometry.
	 * @param int $width The image width.
	 * @param int $height The image height.
	 * @param int $planes The plane count.
	 * @return ?array The blocks, or null when the raster data is absent.
	 */
	protected static function gatherBlocks(TTIFFIfd $ifd, array $geometry, int $width, int $height, int $planes): ?array
	{
		$blocks = [];
		$tileWidth = $geometry['tileWidth'];
		$tileLength = $geometry['tileLength'];
		if ($tileWidth > 0 && $tileLength > 0) {
			$tiles = $ifd->getTag(324)?->getExternalData();
			if ($tiles === null) {
				return null;
			}
			$across = (int) ceil($width / $tileWidth);
			$down = (int) ceil($height / $tileLength);
			$perPlaneCount = $across * $down;
			foreach (array_slice($tiles, 0, $perPlaneCount * $planes) as $index => $data) {   // no more than the picture has room for
				$plane = $planes > 1 ? intdiv($index, $perPlaneCount) : 0;
				$within = $planes > 1 ? $index % $perPlaneCount : $index;
				$blocks[] = [
					'data' => $data,
					'plane' => $plane,
					'x' => ($within % $across) * $tileWidth,
					'y' => intdiv($within, $across) * $tileLength,
					'width' => $tileWidth,
					'rows' => $tileLength,
				];
			}
			return $blocks;
		}

		$strips = $ifd->getTag(273)?->getExternalData();
		if ($strips === null) {
			return null;
		}
		$rowsPerStrip = max(1, $geometry['rowsPerStrip']);
		$perPlaneCount = (int) ceil($height / $rowsPerStrip);
		foreach (array_slice($strips, 0, $perPlaneCount * $planes) as $index => $data) {   // no more than the picture has room for
			$plane = $planes > 1 ? intdiv($index, $perPlaneCount) : 0;
			$within = $planes > 1 ? $index % $perPlaneCount : $index;
			$y = $within * $rowsPerStrip;
			$blocks[] = [
				'data' => $data,
				'plane' => $plane,
				'x' => 0,
				'y' => $y,
				'width' => $width,
				'rows' => min($rowsPerStrip, $height - $y),
			];
		}
		return $blocks;
	}

	/**
	 * Returns a block's bytes.  A file that was read whole holds each block as a string; one
	 * opened lazily left them in its source, and a block is read from there only when the
	 * {@see TImageFile::assertHeldSize() file ceiling} allows its length, since the length
	 * is the file's word and a block is read whole to be decoded.  Blocks are read one at
	 * a time and let go, so each is asked about on its own.
	 * @param mixed $block The block: its bytes, or the {@see TSourceRange} they lie in.
	 * @param ?int $needed How many of its leading bytes the decoding takes; null for all.
	 * @throws TIOException When a block left in its source is longer than may be read
	 *   whole, or the source ends before the block does or cannot be read.
	 * @return ?string The bytes, or null when the block is neither of the two.
	 */
	protected static function blockBytes(mixed $block, ?int $needed = null): ?string
	{
		if (is_string($block)) {
			return $block;
		}
		if (!$block instanceof TSourceRange) {
			return null;
		}
		if ($needed !== null) {
			$block = $block->withLength($needed);
		}
		TImageFile::assertHeldSize($block->getLength());
		return $block->read();
	}

	/**
	 * Decompresses one block and normalizes it to one byte per sample.
	 *
	 * Decompression stops at the length the block's own rows come to, and the rows worked
	 * on afterwards are the ones the data reaches: a block that decodes to more than it
	 * has room for is cut off, and one holding a few bytes costs a few bytes.
	 * @param mixed $data The block: its bytes, or the {@see TSourceRange} a lazily opened
	 *   file left them in.
	 * @param array $geometry The geometry.
	 * @param int $blockWidth The block width in pixels.
	 * @param int $rows The block height in rows.
	 * @param int $perPlane The samples per pixel in this plane.
	 * @param int $plane The plane, which is the first sample's index within the pixel.
	 * @throws TIOException When a block left in its source is longer than may be read
	 *   whole.
	 * @return ?string The block's sample bytes, or null when unsupported.
	 */
	protected static function decodeBlock(mixed $data, array $geometry, int $blockWidth, int $rows, int $perPlane, int $plane = 0): ?string
	{
		$bits = $geometry['bits'];
		$rowBytes = intdiv($blockWidth * $bits * $perPlane + 7, 8);
		// An uncompressed block is its rows and nothing else, so no more of one is read.
		$data = static::blockBytes($data, $geometry['compression'] === 1 ? $rowBytes * $rows : null);
		if ($data === null) {
			return null;
		}

		switch ($geometry['compression']) {
			case 1:
				break;
			case 2:
			case 3:
			case 4:
				if ($bits !== 1 || $perPlane !== 1) {
					return null;
				}
				// The reversed fill order is the order of the bits of the codes, which are
				// read in the other; the rows they decode to are in the order rows are held in.
				$coded = $geometry['fillOrder'] === 2 ? static::reverseBits($data) : $data;
				$data = (new (static::FaxCompressorClass)($blockWidth, static::faxMode($geometry)))->decode($coded, $rows);
				$geometry['fillOrder'] = 1;
				break;
			case 5:
				$data = TLZWCompressor::decompress($data, $rowBytes * $rows);
				break;
			case 32773:
				$data = TPackBitsCompressor::decompress($data, $rowBytes * $rows);
				break;
			default:
				return null;
		}
		$rows = min($rows, intdiv(strlen($data) + $rowBytes - 1, $rowBytes));

		if ($geometry['fillOrder'] === 2) {
			$data = static::reverseBits($data);
		}
		$perRow = $blockWidth * $perPlane;
		$bigEndian = $geometry['bigEndian'];
		if ($geometry['predictor'] === 2) {
			$data = $bits === 8
				? THorizontalPredictor::decode($data, $blockWidth, $perPlane)
				: static::undoPredictor($data, intdiv($bits, 8), $bigEndian, $perRow, $perPlane, $rows);
		} elseif ($geometry['predictor'] === 3) {
			$data = static::undoFloatPredictor($data, intdiv($bits, 8), $perRow, $perPlane, $rows);
			$bigEndian = true;
		}
		if ($bits < 8 || ($bits === 8 && $geometry['format'] === self::FormatUnsigned)) {
			return static::unpackSamples($data, $bits, $rowBytes, $rows, $perRow);
		}
		return static::reduceSamples($data, ['bigEndian' => $bigEndian] + $geometry, $rows, $perRow, $perPlane, $plane);
	}

	/**
	 * Undoes the horizontal predictor on samples wider than a byte: each sample was
	 * stored as its difference from the same sample of the pixel before, so each is
	 * restored by adding that one back, carried byte by byte from the least significant.
	 * @param string $data The differenced rows.
	 * @param int $bytes The bytes per sample.
	 * @param bool $bigEndian Whether the samples are big-endian.
	 * @param int $perRow The samples per row.
	 * @param int $stride The samples per pixel.
	 * @param int $rows The row count.
	 * @return string The restored rows.
	 */
	protected static function undoPredictor(string $data, int $bytes, bool $bigEndian, int $perRow, int $stride, int $rows): string
	{
		$rowBytes = $perRow * $bytes;
		$data = str_pad($data, $rowBytes * $rows, "\0");
		for ($y = 0; $y < $rows; $y++) {
			for ($i = $stride; $i < $perRow; $i++) {
				$at = $y * $rowBytes + $i * $bytes;
				$from = $at - $stride * $bytes;
				$carry = 0;
				for ($k = 0; $k < $bytes; $k++) {
					$byte = $bigEndian ? $bytes - 1 - $k : $k;
					$sum = ord($data[$at + $byte]) + ord($data[$from + $byte]) + $carry;
					$data[$at + $byte] = chr($sum & 0xFF);
					$carry = $sum >> 8;
				}
			}
		}
		return $data;
	}

	/**
	 * Undoes the floating-point predictor (Adobe Photoshop TIFF Technical Note 3): each
	 * row's samples were split into byte planes, most significant first, and the whole row
	 * then differenced byte by byte across the pixel.  The samples come back big-endian,
	 * whatever the document's byte order, because the planes are in that order.
	 * @param string $data The predicted rows.
	 * @param int $bytes The bytes per sample.
	 * @param int $perRow The samples per row.
	 * @param int $stride The samples per pixel.
	 * @param int $rows The row count.
	 * @return string The big-endian sample rows.
	 */
	protected static function undoFloatPredictor(string $data, int $bytes, int $perRow, int $stride, int $rows): string
	{
		$rowBytes = $perRow * $bytes;
		$data = str_pad($data, $rowBytes * $rows, "\0");
		$out = '';
		for ($y = 0; $y < $rows; $y++) {
			$row = substr($data, $y * $rowBytes, $rowBytes);
			for ($i = $stride; $i < $rowBytes; $i++) {
				$row[$i] = chr((ord($row[$i]) + ord($row[$i - $stride])) & 0xFF);
			}
			for ($i = 0; $i < $perRow; $i++) {
				for ($plane = 0; $plane < $bytes; $plane++) {
					$out .= $row[$plane * $perRow + $i];
				}
			}
		}
		return $out;
	}

	/**
	 * Reduces whole-byte samples of any format to one unsigned byte each: an unsigned
	 * sample to its most significant byte, a signed one to that byte with its sign bit
	 * flipped (so the most negative value is 0 and zero is 128), and a floating-point one
	 * scaled from its sample range and clamped.
	 * @param string $data The sample rows, unpadded.
	 * @param array $geometry The geometry, its byte order that of these samples.
	 * @param int $rows The row count.
	 * @param int $perRow The samples per row.
	 * @param int $perPlane The samples per pixel in this plane.
	 * @param int $plane The plane, the first sample's index within the pixel.
	 * @return string The sample bytes.
	 */
	protected static function reduceSamples(string $data, array $geometry, int $rows, int $perRow, int $perPlane, int $plane): string
	{
		$bytes = intdiv($geometry['bits'], 8);
		$count = $rows * $perRow;
		$data = str_pad($data, $count * $bytes, "\0");
		$out = '';
		if ($geometry['format'] !== self::FormatFloat) {
			$high = $geometry['bigEndian'] ? 0 : $bytes - 1;
			$flip = $geometry['format'] === self::FormatSigned ? 0x80 : 0;
			for ($i = 0; $i < $count; $i++) {
				$out .= chr(ord($data[$i * $bytes + $high]) ^ $flip);
			}
			return $out;
		}
		for ($i = 0; $i < $count; $i++) {
			$sample = substr($data, $i * $bytes, $bytes);
			$value = static::floatSample($geometry['bigEndian'] ? $sample : strrev($sample));
			[$low, $high] = $geometry['range'][$plane + $i % $perPlane] ?? $geometry['range'][0];
			$scaled = ($value - $low) / ($high - $low);
			$out .= chr(is_nan($scaled) ? 0 : (int) round(max(0.0, min(1.0, $scaled)) * 255));
		}
		return $out;
	}

	/**
	 * Reads one big-endian IEEE floating-point sample.  The 16-bit form is the standard
	 * half (5 exponent bits); the 24-bit form is the one Adobe writes (7 exponent bits,
	 * 16 of fraction), which PHP's pack() has no code for, so both small forms are
	 * assembled from their fields.
	 * @param string $bytes The sample's 2, 3, 4, or 8 bytes, most significant first.
	 * @return float The value; infinities and NaN included.
	 */
	protected static function floatSample(string $bytes): float
	{
		$width = strlen($bytes);
		if ($width === 4) {
			return \unpack('G', $bytes)[1];
		}
		if ($width === 8) {
			return \unpack('E', $bytes)[1];
		}
		$bits = $width * 8;
		$exponentBits = $bits === 16 ? 5 : 7;
		$fractionBits = $bits - 1 - $exponentBits;
		$word = \unpack('N', str_pad($bytes, 4, "\0", STR_PAD_LEFT))[1];
		$sign = ($word >> ($bits - 1)) === 1 ? -1.0 : 1.0;
		$exponent = ($word >> $fractionBits) & ((1 << $exponentBits) - 1);
		$fraction = (float) ($word & ((1 << $fractionBits) - 1)) / (1 << $fractionBits);
		$bias = (1 << ($exponentBits - 1)) - 1;
		if ($exponent === 0) {
			return $sign * $fraction * 2 ** (1 - $bias);   // subnormal
		}
		if ($exponent === (1 << $exponentBits) - 1) {
			return $fraction === 0.0 ? $sign * INF : NAN;
		}
		return $sign * (1 + $fraction) * 2 ** ($exponent - $bias);
	}

	/**
	 * Mirrors the bits of every byte, for the reversed fill order.
	 * @param string $data The bytes.
	 * @return string The bit-reversed bytes.
	 */
	protected static function reverseBits(string $data): string
	{
		static $table = null;
		if ($table === null) {
			$table = [];
			for ($i = 0; $i < 256; $i++) {
				$table[chr($i)] = chr(((($i * 0x0802) & 0x22110) | (($i * 0x8020) & 0x88440)) * 0x10101 >> 16 & 0xFF);
			}
		}
		return strtr($data, $table);
	}

	/**
	 * Expands packed samples of 8 bits or fewer to one byte per sample.  Samples
	 * narrower than a byte are expanded a byte at a time through {@see sampleTable()},
	 * each row cut to the samples it holds, since a row ends on a byte boundary.
	 * @param string $data The packed rows.
	 * @param int $bits The bits per sample (1, 2, 4, or 8).
	 * @param int $rowBytes The bytes per packed row.
	 * @param int $rows The row count.
	 * @param int $perRow The samples per row.
	 * @return string The samples, one byte each.
	 */
	protected static function unpackSamples(string $data, int $bits, int $rowBytes, int $rows, int $perRow): string
	{
		$data = str_pad(substr($data, 0, $rows * $rowBytes), $rows * $rowBytes, "\0");
		if ($bits === 8) {
			return $data;
		}
		$expanded = strtr($data, static::sampleTable($bits));
		$perByteRow = $rowBytes * intdiv(8, $bits);
		if ($perByteRow === $perRow) {
			return $expanded;
		}
		$out = '';
		for ($y = 0; $y < $rows; $y++) {
			$out .= substr($expanded, $y * $perByteRow, $perRow);
		}
		return $out;
	}

	/**
	 * Returns the expansion of every byte of packed samples into its samples, most
	 * significant first, one byte each.
	 * @param int $bits The bits per sample (1, 2, or 4).
	 * @return array<string, string> The byte-to-samples table.
	 */
	protected static function sampleTable(int $bits): array
	{
		static $tables = [];
		if (!isset($tables[$bits])) {
			$mask = (1 << $bits) - 1;
			$table = [];
			for ($byte = 0; $byte < 256; $byte++) {
				$samples = '';
				for ($shift = 8 - $bits; $shift >= 0; $shift -= $bits) {
					$samples .= chr(($byte >> $shift) & $mask);
				}
				$table[chr($byte)] = $samples;
			}
			$tables[$bits] = $table;
		}
		return $tables[$bits];
	}

	/**
	 * Appends a block's rows to a plane built in row order, padding over any rows an
	 * earlier block left out.  A block wider than the picture is cut to it row by row.
	 * @param string $plane The plane so far, by reference.
	 * @param string $block The block's sample bytes.
	 * @param array $position The block's placement (x, y, width, rows).
	 * @param int $width The image width.
	 * @param int $height The image height.
	 * @param int $perPlane The samples per pixel in the plane.
	 */
	protected static function appendRows(string &$plane, string $block, array $position, int $width, int $height, int $perPlane): void
	{
		$blockStride = $position['width'] * $perPlane;
		$imageStride = $width * $perPlane;
		$rows = min($height - $position['y'], intdiv(strlen($block), $blockStride));
		$plane = str_pad($plane, $position['y'] * $imageStride, "\0");
		if ($blockStride === $imageStride) {
			$plane .= substr($block, 0, $rows * $imageStride);
			return;
		}
		for ($row = 0; $row < $rows; $row++) {
			$plane .= substr($block, $row * $blockStride, $imageStride);
		}
	}

	/**
	 * Copies a block narrower than the picture into the plane, clipped to the image
	 * bounds.  The bytes are written into place one at a time: slower than a splice for
	 * one row, but a splice copies the whole plane, and there is one for every row of
	 * every tile.
	 * @param string $plane The destination plane, by reference.
	 * @param string $block The block's sample bytes.
	 * @param array $position The block's placement (x, y, width, rows).
	 * @param int $width The image width.
	 * @param int $height The image height.
	 * @param int $perPlane The samples per pixel in the plane.
	 */
	protected static function blit(string &$plane, string $block, array $position, int $width, int $height, int $perPlane): void
	{
		$copyBytes = min($position['width'], $width - $position['x']) * $perPlane;
		$blockStride = $position['width'] * $perPlane;
		$imageStride = $width * $perPlane;
		$rows = min($height - $position['y'], intdiv(strlen($block), $blockStride));
		for ($row = 0; $row < $rows; $row++) {
			$from = $row * $blockStride;
			$to = ($position['y'] + $row) * $imageStride + $position['x'] * $perPlane;
			for ($i = 0; $i < $copyBytes; $i++) {
				$plane[$to + $i] = $block[$from + $i];
			}
		}
	}

	/**
	 * Converts interleaved samples to RGB by the photometric interpretation.
	 * @param string $samples The interleaved sample bytes.
	 * @param array $geometry The geometry.
	 * @param int $width The image width.
	 * @param int $height The image height.
	 * @param TTIFFIfd $ifd The image IFD (for the color map).
	 * @return ?string The RGB pixel bytes, or null when unsupported.
	 */
	protected static function samplesToRgb(string $samples, array $geometry, int $width, int $height, TTIFFIfd $ifd): ?string
	{
		$count = $width * $height;
		$perPixel = $geometry['samples'];
		$photometric = $geometry['photometric'];
		$rgb = '';

		// A pixel that is one sample — a gray level or a palette index — is looked up, the
		// whole buffer at once when the sample is all a pixel holds.
		$table = static::sampleColors($geometry, $ifd);
		if ($table === []) {
			return null;
		}
		if ($table !== null) {
			if ($perPixel === 1) {
				return strtr($samples, $table);
			}
			for ($i = 0; $i < $count; $i++) {
				$rgb .= $table[$samples[$i * $perPixel]];
			}
			return $rgb;
		}
		if ($photometric === self::Rgb && $perPixel === 3) {
			return $samples;   // already the bytes asked for
		}

		for ($i = 0; $i < $count; $i++) {
			$base = $i * $perPixel;
			switch ($photometric) {
				case self::Rgb:
				case self::YCbCr:
					if ($perPixel < 3) {
						return null;
					}
					$a = ord($samples[$base]);
					$b = ord($samples[$base + 1]);
					$c = ord($samples[$base + 2]);
					$rgb .= $photometric === self::Rgb
						? chr($a) . chr($b) . chr($c)
						: static::yCbCrToRgb($a, $b, $c);
					break;
				case self::Separated:
					if ($perPixel < 4) {
						return null;
					}
					$k = ord($samples[$base + 3]);
					$rgb .= chr((int) ((255 - ord($samples[$base])) * (255 - $k) / 255))
						. chr((int) ((255 - ord($samples[$base + 1])) * (255 - $k) / 255))
						. chr((int) ((255 - ord($samples[$base + 2])) * (255 - $k) / 255));
					break;
				case self::CieLab:
				case self::ICCLab:
					if ($perPixel < 3) {
						return null;
					}
					$lightness = ord($samples[$base]) * 100 / 255;
					$aStar = ord($samples[$base + 1]);
					$bStar = ord($samples[$base + 2]);
					$rgb .= static::labToRgb(
						$lightness,
						$photometric === self::CieLab ? ($aStar > 127 ? $aStar - 256 : $aStar) : $aStar - 128,
						$photometric === self::CieLab ? ($bStar > 127 ? $bStar - 256 : $bStar) : $bStar - 128,
					);
					break;
				default:
					return null;
			}
		}
		return $rgb;
	}

	/**
	 * Returns the color of every value a one-sample pixel can take: a gray level for the
	 * bilevel and grayscale photometrics, the color map's entry for a palette.
	 * @param array $geometry The geometry.
	 * @param TTIFFIfd $ifd The image IFD (for the palette).
	 * @return ?array<string, string> The sample-to-RGB table; null when the photometric
	 *   takes more than one sample, and empty when a palette has no usable color map.
	 */
	protected static function sampleColors(array $geometry, TTIFFIfd $ifd): ?array
	{
		$photometric = $geometry['photometric'];
		$table = [];
		if ($photometric === self::Palette) {
			$tag = $ifd->getTag(320);
			$map = $tag?->getType() === TTIFFDataType::UShort ? array_values((array) $tag->getValues()) : [];
			$third = intdiv(count($map), 3);
			for ($index = 0; $index < 256 && $third > 0; $index++) {
				$table[chr($index)] = chr(($map[$index] ?? 0) >> 8)
					. chr(($map[$third + $index] ?? 0) >> 8)
					. chr(($map[2 * $third + $index] ?? 0) >> 8);
			}
			return $table;
		}
		if ($photometric !== self::WhiteIsZero && $photometric !== self::Mask && $photometric !== self::BlackIsZero) {
			return null;
		}
		$max = max(1, $geometry['maxValue']);
		for ($sample = 0; $sample < 256; $sample++) {
			$level = min(1.0, $sample / $max);
			$value = chr((int) round(($photometric === self::BlackIsZero ? $level : 1 - $level) * 255));
			$table[chr($sample)] = $value . $value . $value;
		}
		return $table;
	}

	/**
	 * Converts one YCbCr triple to RGB by the CCIR 601-1 relation.
	 * @param int $y The luma.
	 * @param int $cb The blue chroma.
	 * @param int $cr The red chroma.
	 * @return string The three RGB bytes.
	 */
	protected static function yCbCrToRgb(int $y, int $cb, int $cr): string
	{
		$r = $y + 1.402 * ($cr - 128);
		$g = $y - 0.344136 * ($cb - 128) - 0.714136 * ($cr - 128);
		$b = $y + 1.772 * ($cb - 128);
		return chr(max(0, min(255, (int) round($r))))
			. chr(max(0, min(255, (int) round($g))))
			. chr(max(0, min(255, (int) round($b))));
	}

	/**
	 * Converts one CIE L*a*b* triple to sRGB through XYZ, on the D50 white point TIFF
	 * specifies.
	 * @param float $lightness The L* value (0-100).
	 * @param float $aStar The a* value.
	 * @param float $bStar The b* value.
	 * @return string The three RGB bytes.
	 */
	protected static function labToRgb(float $lightness, float $aStar, float $bStar): string
	{
		$fy = ($lightness + 16) / 116;
		$fx = $fy + $aStar / 500;
		$fz = $fy - $bStar / 200;
		$finv = static fn (float $t): float => $t > 6 / 29 ? $t ** 3 : 3 * (6 / 29) ** 2 * ($t - 4 / 29);
		// D50 reference white.
		$x = 0.9642 * $finv($fx);
		$y = 1.0 * $finv($fy);
		$z = 0.8249 * $finv($fz);

		// XYZ (D50) to linear sRGB, Bradford-adapted.
		$r = 3.1338561 * $x - 1.6168667 * $y - 0.4906146 * $z;
		$g = -0.9787684 * $x + 1.9161415 * $y + 0.0334540 * $z;
		$b = 0.0719453 * $x - 0.2289914 * $y + 1.4052427 * $z;
		$gamma = static fn (float $c): int => max(0, min(255, (int) round(
			255 * ($c <= 0.0031308 ? 12.92 * $c : 1.055 * max($c, 0) ** (1 / 2.4) - 0.055),
		)));
		return chr($gamma($r)) . chr($gamma($g)) . chr($gamma($b));
	}

	/**
	 * Decodes a subsampled YCbCr raster, whose data is stored in units of
	 * `YCbCrSubSampling` luma samples followed by one shared chroma pair.
	 * @param TTIFFIfd $ifd The image IFD.
	 * @param array $geometry The geometry.
	 * @param int $width The image width.
	 * @param int $height The image height.
	 * @return ?string The RGB pixel bytes, or null when unsupported.
	 */
	protected static function decodeSubsampledYCbCr(TTIFFIfd $ifd, array $geometry, int $width, int $height): ?string
	{
		if ($geometry['planar'] !== 1 || $geometry['bits'] !== 8 || $geometry['samples'] !== 3
			|| $geometry['tileWidth'] > 0 || $geometry['format'] !== self::FormatUnsigned
			|| $geometry['predictor'] !== 1) {
			return null;   // the unit layout is defined for plain unsigned bytes only
		}
		[$hSub, $vSub] = $geometry['subsampling'];
		if ($hSub < 1 || $vSub < 1) {
			return null;
		}
		$strips = $ifd->getTag(273)?->getExternalData();
		if ($strips === null) {
			return null;
		}
		$unitLuma = $hSub * $vSub;
		$unitSize = $unitLuma + 2;
		$unitsAcross = (int) ceil($width / $hSub);
		$unitsDown = (int) ceil($height / $vSub);
		$needed = $unitsAcross * $unitsDown * $unitSize;
		$data = '';
		foreach ($strips as $strip) {
			$room = $needed - strlen($data);   // decoding stops at what the raster has room for
			if ($room < 1) {
				break;
			}
			$strip = static::blockBytes($strip, $geometry['compression'] === 1 ? $room : null);
			if ($strip === null) {
				return null;
			}
			$decoded = match ($geometry['compression']) {
				1 => substr($strip, 0, $room),
				5 => TLZWCompressor::decompress($strip, $room),
				32773 => TPackBitsCompressor::decompress($strip, $room),
				default => null,
			};
			if ($decoded === null) {
				return null;
			}
			$data .= $decoded;
		}
		if ($geometry['fillOrder'] === 2) {
			$data = static::reverseBits($data);
		}

		$rgb = str_repeat("\0", $width * $height * 3);
		for ($unitY = 0; $unitY < $unitsDown; $unitY++) {
			for ($unitX = 0; $unitX < $unitsAcross; $unitX++) {
				$offset = (($unitY * $unitsAcross) + $unitX) * $unitSize;
				if ($offset + $unitSize > strlen($data)) {
					break 2;
				}
				$cb = ord($data[$offset + $unitLuma]);
				$cr = ord($data[$offset + $unitLuma + 1]);
				for ($sub = 0; $sub < $unitLuma; $sub++) {
					$x = $unitX * $hSub + ($sub % $hSub);
					$y = $unitY * $vSub + intdiv($sub, $hSub);
					if ($x >= $width || $y >= $height) {
						continue;
					}
					// Written into place: a splice here would copy the whole raster for each pixel.
					$pixel = static::yCbCrToRgb(ord($data[$offset + $sub]), $cb, $cr);
					$at = ($y * $width + $x) * 3;
					$rgb[$at] = $pixel[0];
					$rgb[$at + 1] = $pixel[1];
					$rgb[$at + 2] = $pixel[2];
				}
			}
		}
		return $rgb;
	}
}
