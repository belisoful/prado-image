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
use Prado\IO\Image\TJPEG;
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
 * is black; and IEEE floating point at 16 (half), 24, 32, and 64 bits, scaled from 0.0–1.0
 * as other readers show them, or from `SMinSampleValue`–`SMaxSampleValue` where the caller
 * asks for the range the file states, and clamped.  The
 * "undefined" format is read as unsigned, as the specification directs.  Wider samples are
 * reduced to their most significant byte.
 *
 * Every baseline and extension photometric interpretation converts: white-is-zero and
 * black-is-zero grayscale, RGB, palette color (through the `ColorMap`), `Separated`
 * CMYK, `YCbCr` (honoring `YCbCrSubSampling`, including the subsampled unit layout, and
 * the relation `YCbCrCoefficients` and `ReferenceBlackWhite` state), and CIE/ICC
 * `L*a*b*`.  A raster whose form is genuinely outside this set answers null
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

	/**
	 * @var class-string<TJPEG> The JPEG container whose rule says which segments of a
	 *   JPEG-coded strip or tile its picture is made of.  A subclass names its own here to
	 *   have that asked instead.
	 */
	public const JpegClass = TJPEG::class;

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

	/**
	 * The factors `YCbCrSubSampling` may state, across and down: one chroma sample for
	 * every one, two or four of luma (TIFF 6.0, section 21).
	 */
	public const SubsamplingFactors = [1, 2, 4];

	/**
	 * The Compression values the `Predictor` field is for: LZW and Deflate.  TIFF 6.0
	 * defines it for LZW (section 14) and Adobe for Deflate; stated beside any other
	 * coding it says nothing, and the rows are the samples themselves.
	 */
	public const PredictorCompressions = [5, 8, 32946];

	/** The Compression values of the CCITT fax codings: Modified Huffman, Group 3, Group 4. */
	public const FaxCompressions = [2, 3, 4];

	/**
	 * The Compression values whose strips and tiles are each a JPEG stream: JPEG as TIFF
	 * has had it since its sixth revision's supplement, and the lossy JPEG of DNG.  The
	 * older JPEG (6) is laid out by fields of its own and is not among them.
	 */
	public const JpegCompressions = [7, 34892];

	/**
	 * The Compression value of the older JPEG of TIFF 6.0, section 22, laid out by fields
	 * of its own: its strips or tiles may each be a JPEG stream, or the coded data of one
	 * whose segments lie in the stream its directory names in JPEGInterchangeFormat (513).
	 */
	public const OldJpegCompression = 6;

	/**
	 * Decodes an IFD's raster to RGB24 pixels, row-major, three bytes per pixel.
	 * @param TTIFFIfd $ifd The image IFD, carrying its strip or tile data as the
	 *   offsets tag's {@see TTIFFTag::getExternalData() external data}.
	 * @param int $width The image width in pixels.
	 * @param int $height The image height in pixels.
	 * @param bool $bigEndian Whether the document is big-endian (MM), the order its
	 *   multi-byte samples are stored in.
	 * @param bool $statedRange Whether floating-point samples are scaled from the range
	 *   the file states ({@see sampleRange()}) rather than from 0.0 to 1.0, as other
	 *   readers show them. Default false.
	 * @throws TIOException When the declared dimensions, samples, tiles or fax rows exceed
	 *   the {@see TImageGraphics::getMaxPixels() pixel ceiling}, when a block left in the
	 *   source of a lazily opened file is longer than the
	 *   {@see TImageFile::getMaxFileSize() file ceiling} lets be read whole, or when that
	 *   source ends before the block does or cannot be read.
	 * @return ?string The RGB pixel bytes, or null when the raster form is unsupported.
	 */
	public static function toRgb(TTIFFIfd $ifd, int $width, int $height, bool $bigEndian, bool $statedRange = false): ?string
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
			static::assertTilePadding($geometry, $width, $height, $sampleBytes);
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
			$geometry['range'] = $statedRange ? static::sampleRange($ifd, $geometry['samples']) : [[0.0, 1.0]];
		}

		if ($geometry['photometric'] === self::YCbCr && $geometry['subsampling'] !== [1, 1]) {
			return static::decodeSubsampledYCbCr($ifd, $geometry, $width, $height, static::yCbCrTables($ifd, $geometry));
		}

		$samples = static::decodeSamples($ifd, $geometry, $width, $height);
		if ($samples === null) {
			return null;
		}
		return static::samplesToRgb($samples, $geometry, $width, $height, $ifd);
	}

	/**
	 * @var int[] The fields by which the image data of a directory is measured and decoded,
	 *   each of which stands for its default where it is absent: BitsPerSample,
	 *   Compression, PhotometricInterpretation, FillOrder, SamplesPerPixel, RowsPerStrip,
	 *   PlanarConfiguration, T4Options, ImageDepth and TileDepth.  One that is there and
	 *   names no number is read as its default, as other readers read it; but it says that
	 *   the default may not be what the file was written with, and the end of the picture
	 *   is not told by it ({@see isMeasurable()}).
	 */
	public const MeasuringTags = [258, 259, 262, 266, 277, 278, 284, 292, 32997, 32998];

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
	 * ends its stream ({@see measureJpeg()}).  A block of the older JPEG is measured
	 * where it is such a stream, and so is the stream its directory names in
	 * JPEGInterchangeFormat ({@see OldJpegCompression}); its coded data alone, which only
	 * its decoder can follow, is not measured, and neither is a block in any other coding
	 * this class does not know, or of a raster it does not model.  A compressed block a
	 * lazy read left in its source is read to be measured, one at a time and let go,
	 * where it may be read whole ({@see TImageFile::getMaxFileSize()}), and one longer
	 * than that is not measured; an uncompressed one is measured by its length and not
	 * read.  So a file is measured the same whichever way it was opened.  A block the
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
	 *
	 * What lies inside a block and is no part of its picture is found as well, and counted
	 * without a record of each place: a file chooses how many there are, and
	 * {@see cleanBlocks()} goes through the block again.  A JPEG stream is made of segments
	 * ({@see jpegSegments()}): an application segment or a comment holds whatever was put
	 * there, an Exif block with a thumbnail of its own among them, and no reader of the
	 * TIFF file reads it.  An uncompressed tile at the right or the lower edge of the
	 * picture holds samples past it, which no reader shows ({@see tilePadding()}).  And
	 * between two rows of Group 3 data stands the end-of-line code, ahead of which a
	 * decoder passes over whatever it finds ({@see TCCITTFaxCompressor::measure()}).  The
	 * tiles of any other coding hold samples past the picture too, which only a decoder
	 * of that coding tells from the rest: they are not looked into.
	 * @param TTIFFIfd $ifd The image IFD, carrying its strip or tile data as the offsets
	 *   tag's {@see TTIFFTag::getExternalData() external data}.
	 * @param ?int $faxWork The bytes and rows of fax-coded data that may still be
	 *   measured, less on return by what was; null for any number.
	 * @throws TIOException When the source of a block a lazy read left in it ends before
	 *   the block does, or cannot be read.
	 * @return array{0: array<int, array<int, int>>, 1: int, 2: int, 3: array<int, array{0: int, 1: int, 2: int[]}>}
	 *   By the id of the offsets tag and the place of a block among its blocks, how many
	 *   leading bytes of the block are the picture's, where that is fewer than it holds;
	 *   how many blocks were not measured; how many of those were fax-coded ones past the
	 *   work that was left; and by the id of the offsets tag, how many things that are not
	 *   the picture's lie inside its blocks -- the segments of a JPEG stream, the tile
	 *   itself of an uncompressed one, the rows something stands ahead of in fax-coded
	 *   data -- the bytes of them, and the places of the blocks that hold them.  The stream
	 *   of the older JPEG is the one block of JPEGInterchangeFormat (513).
	 */
	public static function measureBlocks(TTIFFIfd $ifd, ?int &$faxWork = null): array
	{
		$measured = static::measureRaster($ifd, $faxWork);
		$stream = ($ifd->getTag(259)?->getIntegers()[0] ?? 1) === self::OldJpegCompression ? ($ifd->getTag(513)?->getExternalData()[0] ?? null) : null;
		if ($stream !== null) {
			$picture = static::measureJpegBlock($stream, $inside);
			if ($picture === null) {
				$measured[1]++;
			} elseif ($picture < (is_string($stream) ? strlen($stream) : $stream->getLength())) {
				$measured[0][513][0] = $picture;
			}
			if ($inside[0] > 0) {
				$measured[3][513] = [$inside[0], $inside[1], [0]];
			}
			$measured[1] += $picture !== null && $inside[2] ? 1 : 0;
		}
		return $measured;
	}

	/**
	 * Measures the strips or the tiles of an image ({@see measureBlocks()}).
	 * @param TTIFFIfd $ifd The image IFD.
	 * @param ?int $faxWork The bytes and rows of fax-coded data that may still be
	 *   measured, less on return by what was; null for any number.
	 * @return array{0: array<int, array<int, int>>, 1: int, 2: int, 3: array<int, array{0: int, 1: int, 2: int[]}>}
	 *   What {@see measureBlocks()} gives, of the strips and tiles alone.
	 */
	protected static function measureRaster(TTIFFIfd $ifd, ?int &$faxWork): array
	{
		$held = [];
		foreach ([273, 324] as $id) {
			$blocks = $ifd->getTag($id)?->getExternalData();
			if ($blocks !== null && $blocks !== []) {
				$held[$id] = $blocks;
			}
		}
		if ($held === []) {
			return [[], 0, 0, []];
		}
		$unmeasured = [[], array_sum(array_map('count', $held)), 0, []];
		$first = static fn (int $id): int => $ifd->getTag($id)?->getIntegers()[0] ?? 0;
		$width = $first(256);
		$height = $first(257);
		$geometry = $width < 1 || $height < 1 || !static::isMeasurable($ifd) ? null : static::readGeometry($ifd, $width, $height, false);
		if ($geometry === null || $geometry['samples'] > static::MaxMeasuredSamples) {
			return $unmeasured;
		}
		// Color laid out in units is rows of another length, which only a JPEG stream,
		// ending where its own marker says, is measured without.
		if ($geometry['photometric'] === self::YCbCr && $geometry['subsampling'] !== [1, 1] && !in_array($geometry['compression'], [...self::JpegCompressions, self::OldJpegCompression], true)) {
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
		$inner = [];
		$over = 0;
		$missed = count($held[$id === 273 ? 324 : 273] ?? []);   // blocks of the form the picture is not stored in
		foreach ($held[$id] ?? [] as $index => $block) {
			// The place of each block as its turn comes; past the last the picture has room for, none.
			$place = $placed->valid() ? $placed->current() : null;
			$placed->next();
			$rowBytes = $place !== null ? intdiv($place['width'] * $geometry['bits'] * $perPlane + 7, 8) : 0;
			$rows = $place['rows'] ?? 0;
			$length = is_string($block) ? strlen($block) : $block->getLength();
			$needed = $rowBytes > intdiv(PHP_INT_MAX, max(1, $rows)) ? null : $rowBytes * $rows;
			// What decoding the block costs, where it is decoded: fax-coded rows that may be read whole.
			$work = $fax && $needed !== null && $needed > 0 && static::canBeRead($block) ? static::faxWork($length, $rows) : 0;
			if ($faxWork !== null && $work > $faxWork) {
				$missed++;
				$over++;
				continue;
			}
			if ($faxWork !== null) {
				$faxWork -= $work;
			}
			$inside = [0, 0];
			$picture = $needed === null ? null : static::measureBlock($block, $geometry, $needed, $place['width'] ?? 0, $rows, $inside);
			if ($picture === null) {
				$missed++;
				continue;
			}
			if ($picture < $length) {
				$used[$id][$index] = $picture;
			}
			$missed += ($inside[2] ?? false) ? 1 : 0;   // a segment in it ends early, and holds what is not told
			if ($tiled && $place !== null && $geometry['compression'] === 1) {
				$padding = static::tilePadding($block, $geometry, $place, $perPlane);
				if ($padding === null) {
					$missed++;   // where the picture ends in it is known, and what its edge holds is not
				} elseif ($padding > 0) {
					$inside = [1, $padding];
				}
			}
			if ($inside[0] > 0) {
				$inner[$id] ??= [0, 0, []];
				$inner[$id][0] += $inside[0];
				$inner[$id][1] += $inside[1];
				$inner[$id][2][] = $index;
			}
		}
		return [$used, $missed, $over, $inner];
	}

	/**
	 * Counts what an uncompressed tile at the edge of the picture holds past it: the bytes
	 * right of the last column shown and below the last row shown that are not zeros.  A
	 * row is told from its padding by whole bytes, so what is left of a byte the last
	 * column ends in counts as the picture's.
	 * @param string|TSourceRange $block The tile.
	 * @param array $geometry The geometry of the image.
	 * @param array $place Where the tile lies ({@see placeOf()}).
	 * @param int $perPlane The samples a pixel in the tile's plane.
	 * @throws TIOException When the source of a tile left in it ends before the tile does,
	 *   or cannot be read.
	 * @return ?int The bytes, or null when the tile is longer than may be read whole.
	 */
	protected static function tilePadding(TSourceRange|string $block, array $geometry, array $place, int $perPlane): ?int
	{
		$rowBytes = intdiv($place['width'] * $geometry['bits'] * $perPlane + 7, 8);
		$kept = intdiv($place['shownWidth'] * $geometry['bits'] * $perPlane + 7, 8);
		$shown = $place['shownRows'] * $rowBytes;
		$length = min(is_string($block) ? strlen($block) : $block->getLength(), $place['rows'] * $rowBytes);
		// The first byte of the tile that is padding, if any is.
		if (($kept === $rowBytes ? $shown : $kept) >= $length) {
			return 0;
		}
		if (!static::canBeRead($block)) {
			return null;
		}
		$block = is_string($block) ? $block : $block->read();
		$found = 0;
		if ($kept < $rowBytes) {
			for ($at = $kept, $end = min($shown, $length); $at < $end; $at += $rowBytes) {
				$size = min($rowBytes - $kept, $end - $at);
				$found += $size - substr_count($block, "\0", $at, $size);
			}
		}
		if ($shown < $length) {
			$found += $length - $shown - substr_count($block, "\0", $shown, $length - $shown);
		}
		return $found;
	}

	/**
	 * Makes zeros of what an uncompressed tile holds past the picture ({@see tilePadding()}).
	 * @param string $block The bytes of the tile.
	 * @param array $geometry The geometry of the image.
	 * @param array $place Where the tile lies ({@see placeOf()}).
	 * @param int $perPlane The samples a pixel in the tile's plane.
	 * @return string The tile, as long as it was.
	 */
	protected static function blankTilePadding(string $block, array $geometry, array $place, int $perPlane): string
	{
		$rowBytes = intdiv($place['width'] * $geometry['bits'] * $perPlane + 7, 8);
		$kept = intdiv($place['shownWidth'] * $geometry['bits'] * $perPlane + 7, 8);
		$length = strlen($block);
		$shown = min($place['shownRows'] * $rowBytes, $length);
		$blanked = $kept === $rowBytes ? substr($block, 0, $shown) : '';
		for ($at = strlen($blanked); $at < $shown; $at += $rowBytes) {
			// No longer than what the tile holds of the row, however wide the file says it is.
			$size = min($rowBytes, $shown - $at);
			$blanked .= str_pad(substr($block, $at, min($kept, $size)), $size, "\0");
		}
		$rows = min($place['rows'] * $rowBytes, $length);
		return str_pad($blanked, $rows, "\0") . substr($block, $rows);
	}

	/**
	 * Cuts strips or tiles to the bytes of their picture that {@see measureBlocks()}
	 * measured, in the form each is held in.  A PackBits block is cut so that it still
	 * reads as packets ({@see TPackBitsCompressor::cut()}): the literal packet that ends its
	 * rows can hold bytes past them, and cut short and left stating its count it was a
	 * packet that a decoder may give up on.  One a lazy read left in its source keeps the
	 * bytes it is cut to there, and the count of that packet is put right when they are
	 * taken ({@see TSourceRange::withEdit()}).
	 *
	 * What the directory says of its blocks is read once for all of them: a field is as
	 * long as the file made it, and read again for every block a compression of a hundred
	 * thousand values was a hundred million numbers for a thousand strips.
	 * @param TTIFFIfd $ifd The image IFD the blocks are of.
	 * @param TTIFFTag $offsets The offsets field that holds the blocks: the bytes of each,
	 *   or the range a lazily opened file left them in.
	 * @param array<int, int> $lengths The bytes to keep, by the place of the block.
	 */
	public static function cutBlocks(TTIFFIfd $ifd, TTIFFTag $offsets, array $lengths): void
	{
		$packets = ($ifd->getTag(259)?->getIntegers()[0] ?? 1) === 32773;
		// The packets are in the coded bytes, which the reversed fill order stores the
		// other way about.
		$reversed = $packets && ($ifd->getTag(266)?->getIntegers()[0] ?? 1) === 2;
		$cut = static function (string $bytes) use ($reversed): string {
			$whole = TPackBitsCompressor::cut($reversed ? static::reverseBits($bytes) : $bytes, strlen($bytes));
			return $reversed ? static::reverseBits($whole) : $whole;
		};
		$offsets->editExternalData(array_keys($lengths), static function (string|TSourceRange $block, int $index) use ($lengths, $packets, $cut): string|TSourceRange {
			if (is_string($block)) {
				$block = substr($block, 0, $lengths[$index]);
				return $packets ? $cut($block) : $block;
			}
			$block = $block->withLength($lengths[$index]);
			return $packets ? $block->withEdit($cut) : $block;
		});
	}

	/**
	 * Takes out of blocks what {@see measureBlocks()} found inside them that is not the
	 * picture's.  A JPEG block that is held loses its segments; in an uncompressed tile
	 * and in fax-coded data the bytes are made zeros where they lie, which is padding in
	 * the one and fill in the other.  A block a lazy read left in its source keeps its
	 * length ({@see withoutSegments()}), and is gone through when it is read or written
	 * and not held until then ({@see TSourceRange::withEdit()}).
	 *
	 * The geometry is read once for the blocks of a directory and shared by what edits
	 * them, which is told each block by its place: made for each, it was two kilobytes a
	 * tile, and a file of a quarter of a megabyte in tiles of two bytes ran a scrub out of
	 * the memory its parts had been counted for.
	 * @param TTIFFIfd $ifd The image IFD the blocks are of.
	 * @param TTIFFTag $offsets The offsets field that holds the blocks.
	 * @param int[] $places The places of the blocks to clean.
	 */
	public static function cleanBlocks(TTIFFIfd $ifd, TTIFFTag $offsets, array $places): void
	{
		$compression = $ifd->getTag(259)?->getIntegers()[0] ?? 1;
		$blanks = $compression === 1 || in_array($compression, self::FaxCompressions, true);
		$edit = $blanks ? static::blankingOf($ifd) : static fn (string $bytes): string => static::withoutSegments($bytes, true);
		if ($edit === null) {
			return;
		}
		$offsets->editExternalData($places, static function (string|TSourceRange $block, int $index) use ($edit, $blanks): string|TSourceRange {
			if (!is_string($block)) {
				return $block->withEdit($edit, $index);
			}
			return $blanks ? $edit($block, $index) : static::withoutSegments($block, false);
		});
	}

	/**
	 * Makes what zeroes, in an uncompressed or a fax-coded block of an image, the bytes
	 * that are not the picture's ({@see blankTilePadding()}, {@see blankFaxGaps()}).
	 * @param TTIFFIfd $ifd The image IFD.
	 * @return ?\Closure(string, int): string Given the bytes of a block and its place, the
	 *   bytes without them, as long as they were; or null for a raster this class does not
	 *   model, none of whose blocks was measured.
	 */
	protected static function blankingOf(TTIFFIfd $ifd): ?\Closure
	{
		$first = static fn (int $id): int => $ifd->getTag($id)?->getIntegers()[0] ?? 0;
		$width = $first(256);
		$height = $first(257);
		$geometry = $width < 1 || $height < 1 || !static::isMeasurable($ifd) ? null : static::readGeometry($ifd, $width, $height, false);
		if ($geometry === null) {
			return null;
		}
		$planes = $geometry['planar'] === 2 ? $geometry['samples'] : 1;
		return static function (string $bytes, int $index) use ($geometry, $width, $height, $planes): string {
			$place = static::placeOf($index, $geometry, $width, $height, $planes);
			if ($place === null) {
				return $bytes;   // a block the picture has no room for was measured as none of it
			}
			return $geometry['compression'] === 1
				? static::blankTilePadding($bytes, $geometry, $place, $planes === 1 ? $geometry['samples'] : 1)
				: static::blankFaxGaps($bytes, $geometry, $place);
		};
	}

	/**
	 * Takes the bytes that are not the picture's out of a JPEG block
	 * ({@see jpegSegments()}).  The block is put together once, from the runs between them.
	 *
	 * In place, a segment that is no part of the picture keeps its marker and its length,
	 * the rest made zeros, and a segment of zeros is one no measuring finds again.  A
	 * segment of the picture that holds more than it should is written as long as it
	 * should be, and what it loses stands ahead of its marker as fill, the 0xFF any marker
	 * may have before it: made zeros where they lie, the bytes after a quantization table
	 * read as another, of nothing but zeros, and the picture was gone.
	 * @param string $block The bytes of the block.
	 * @param bool $inPlace Whether the block keeps its length; otherwise the bytes are
	 *   left out.
	 * @return string The block without them.
	 */
	protected static function withoutSegments(string $block, bool $inPlace): string
	{
		$kept = '';
		$from = 0;
		foreach (static::jpegSegments($block) as [$at, $size, $gone, $stays]) {
			$kept .= substr($block, $from, $at - $from);
			if ($inPlace) {
				$kept .= $stays === null ? substr($block, $at, 4) . str_repeat("\0", $size - 4) : str_repeat("\xFF", $gone);
			}
			if ($gone < $size) {
				$kept .= substr($block, $at, 2) . pack('n', $stays + 2) . substr($block, $at + 4, (int) $stays);
			}
			$from = $at + $size;
		}
		return $kept . substr($block, $from);
	}

	/**
	 * Makes zeros of what stands between the rows of fax-coded data
	 * ({@see TCCITTFaxCompressor::blank()}).
	 * @param string $block The bytes of the block.
	 * @param array $geometry The geometry of the image.
	 * @param array $place Where the block lies ({@see placeOf()}).
	 * @return string The block, as long as it was.
	 */
	protected static function blankFaxGaps(string $block, array $geometry, array $place): string
	{
		$blanked = static::FaxCompressorClass::blank(static::inCodeOrder($block, $geometry), $place['width'], static::faxMode($geometry), $place['rows']);
		return static::inCodeOrder($blanked, $geometry);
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
	 * @param array{0: int, 1: int, 2?: bool} &$inside Set to how many things inside a JPEG
	 *   stream or fax-coded data are not the picture's and their bytes, and of a JPEG stream
	 *   whether what a segment that ends early holds is not told.
	 * @return ?int The number of leading bytes that are the picture's, or null when the
	 *   block is not measured.
	 */
	protected static function measureBlock(TSourceRange|string $block, array $geometry, int $needed, int $width, int $rows, array &$inside = [0, 0]): ?int
	{
		$compression = $geometry['compression'];
		if ($compression === 1 || $needed === 0) {
			return min($needed, is_string($block) ? strlen($block) : $block->getLength());
		}
		if ($compression === self::OldJpegCompression || in_array($compression, self::JpegCompressions, true)) {
			return static::measureJpegBlock($block, $inside);
		}
		// Read only where it is measured once it is: a block is read whole for it.
		if (!static::isMeasured($geometry) || !static::canBeRead($block)) {
			return null;
		}
		$block = static::inCodeOrder(is_string($block) ? $block : $block->read(), $geometry);
		if ($compression === 5) {
			return TLZWCompressor::measure($block, $needed);
		}
		if ($compression === 32773) {
			return TPackBitsCompressor::measure($block, $needed);
		}
		if (in_array($compression, self::FaxCompressions, true)) {
			return static::FaxCompressorClass::measure($block, $width, static::faxMode($geometry), $rows, $inside);
		}
		return static::measureDeflate($block, $needed);
	}

	/**
	 * Tells whether the compressed blocks of an image are in a coding this class follows
	 * to the end of its picture data: LZW, PackBits, the fax codings of one sample of one
	 * bit, as their decoder takes it, and Deflate where ext-zlib is there to follow it.
	 * @param array $geometry The geometry of the image.
	 * @return bool Whether its blocks are measured.
	 */
	protected static function isMeasured(array $geometry): bool
	{
		$compression = $geometry['compression'];
		return match (true) {
			$compression === 5, $compression === 32773 => true,
			in_array($compression, self::FaxCompressions, true) => $geometry['bits'] === 1 && $geometry['samples'] === 1,
			default => in_array($compression, self::DeflateCompressions, true) && static::hasZlib(),
		};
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
	 * Measures a JPEG block where it is held, or where a lazy read left it in its source
	 * and it may be read whole ({@see TImageFile::getMaxFileSize()}): it is read, measured
	 * ({@see measureJpeg()}) and let go.  One longer than that is not measured.
	 * @param string|TSourceRange $block The block.
	 * @param ?array{0: int, 1: int, 2?: bool} &$inside Set to how many segments are not the
	 *   picture's and their bytes, and whether what one that ends early holds is not told.
	 * @param-out array{0: int, 1: int, 2: bool} $inside
	 * @throws TIOException When the source of a block left in it ends before the block does,
	 *   or cannot be read.
	 * @return ?int The length of the stream, or null when the block is not measured.
	 */
	protected static function measureJpegBlock(TSourceRange|string $block, ?array &$inside = null): ?int
	{
		$inside = [0, 0, false];
		if (!static::canBeRead($block)) {
			return null;
		}
		return static::measureJpeg(is_string($block) ? $block : $block->read(), $inside);
	}

	/**
	 * Tells whether a block may be read to be measured: one that is held, and one a lazy
	 * read left in its source that is no longer than may be read whole
	 * ({@see TImageFile::getMaxFileSize()}).  It is read, measured and let go, one block
	 * at a time.
	 * @param string|TSourceRange $block The block.
	 * @return bool Whether it may be read.
	 */
	protected static function canBeRead(TSourceRange|string $block): bool
	{
		$ceiling = TImageFile::getMaxFileSize();
		return is_string($block) || $ceiling === null || $block->getLength() <= $ceiling;
	}

	/**
	 * Measures a JPEG block: a JPEG stream, which ends with its end-of-image marker, and
	 * counts the segments of it that are no part of the picture ({@see jpegSegments()}).
	 * @param string $data The block.
	 * @param ?array{0: int, 1: int, 2?: bool} &$inside Set to how many such segments there
	 *   are and their bytes, none where the block is not measured, and whether one that is
	 *   kept ends early, so that what it holds is not told.
	 * @param-out array{0: int, 1: int, 2: bool} $inside
	 * @return ?int The length of the stream, its end-of-image marker included, or null
	 *   when the block is no JPEG stream or has no end.
	 */
	protected static function measureJpeg(string $data, ?array &$inside = null): ?int
	{
		$count = 0;
		$bytes = 0;
		$untold = false;
		$segments = static::jpegSegments($data);
		foreach ($segments as [, , $gone]) {
			$count += $gone > 0 ? 1 : 0;
			$bytes += $gone;
			$untold = $untold || $gone === 0;
		}
		$length = $segments->getReturn();
		$inside = $length === null ? [0, 0, false] : [$count, $bytes, $untold];
		return $length;
	}

	/**
	 * Goes through a JPEG stream to its end-of-image marker, giving the segments that are
	 * no part of its picture as it comes to them.  The marker is come to and not searched
	 * for, since the two bytes of it may stand inside a segment as anything: each segment
	 * is stepped over by the length it states, and the coded data of a scan by its own
	 * rule, in which the byte 0xFF is followed by a zero where it is data and by a restart
	 * marker where the coding starts again -- with the fill bytes any marker may have
	 * before it, `FF FF D0` and `FF FF 00` among them, which a decoder skips there as it
	 * skips them before any other marker.
	 *
	 * The segments given are a comment, an application segment other than the two a
	 * decoder may read for the colors of the scan ({@see isPictureSegment()}), and one
	 * under a marker the standard reserves, which no decoder reads; not one that holds
	 * nothing but zeros, which is what a scrub leaves of one in a block it does not hold
	 * ({@see withoutSegments()}).  And a segment the picture is made of is given where it
	 * holds something past what its definition gives it, or is a table segment that holds
	 * nothing like a table: by the rules a JPEG file is held to
	 * ({@see TJPEG::pictureLength()}), but that no table is judged for being used, since
	 * a strip may be decoded with tables of the JPEGTables field.  So is a segment that
	 * ends before what its definition gives it -- a header, a restart interval, a table cut
	 * short -- unless it holds nothing but zeros: nothing tells what it holds, and it is
	 * kept and said not to be measured, whatever else is taken out around it.  A stream
	 * whose frame is of JPEG-LS (`F7`) stuffs its coded data otherwise, and is not gone
	 * through.
	 * @param string $data The block.
	 * @return \Generator<int, array{0: int, 1: int, 2: int, 3: ?int}, mixed, ?int> Where
	 *   each such segment begins, at its marker, its length, how many bytes of it are not
	 *   the picture's, and how long its payload is without them: none of a table segment
	 *   that goes whole, and null for a segment that is no part of the picture.  Of a segment
	 *   that ends early no byte is given as not the picture's.  In the end,
	 *   the length of the stream, its end-of-image marker included, or null when the block
	 *   is no JPEG stream or has no end.
	 */
	protected static function jpegSegments(string $data): \Generator
	{
		$length = strlen($data);
		if (!str_starts_with($data, "\xFF\xD8")) {
			return null;
		}
		$at = 2;
		$framed = false;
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
			$size = $at + 2 <= $length ? ord($data[$at]) << 8 | ord($data[$at + 1]) : 0;
			if ($size < 2 || $at + $size > $length || ($marker === TJPEG::SOF55 && !$framed)) {
				return null;
			}
			$payload = substr($data, $at + 2, $size - 2);
			$application = $marker === TJPEG::COM || ($marker >= TJPEG::APP0 && $marker <= TJPEG::APP15);
			$stays = match (true) {
				$application && !static::isPictureSegment($marker, $payload) => 0,
				$marker === TJPEG::APP0 => $size - 2,   // a bare JFIF header, which is all of it
				default => static::JpegClass::pictureLength($marker, $payload),
			};
			if ($stays === null && strspn($payload, "\0") < $size - 2) {
				yield [$at - 2, $size + 2, 0, $size - 2];   // it ends early, and is kept: what it holds is not told
			} elseif ($stays !== null && strspn($payload, "\0", $stays) < $size - 2 - $stays) {
				// A segment that goes whole is one of the picture's only as the tables it holds none of.
				$tables = in_array($marker, [TJPEG::DQT, TJPEG::DHT, TJPEG::DAC], true);
				yield [$at - 2, $size + 2, $stays === 0 ? $size + 2 : $size - 2 - $stays, $stays === 0 && !$tables ? null : $stays];
			}
			$framed = $framed || ($marker >= TJPEG::SOF0 && $marker <= TJPEG::SOF15);
			$at += $size;
			while ($marker === TJPEG::SOS) {
				// The coded data of the scan, to the first 0xFF that is neither data nor a restart.
				$next = strpos($data, "\xFF", $at);
				if ($next === false) {
					return null;
				}
				$after = $next + strspn($data, "\xFF", $next);
				if ($after >= $length) {
					return null;
				}
				$code = ord($data[$after]);
				if ($code !== 0x00 && ($code < 0xD0 || $code > 0xD7)) {
					$at = $next;
					break;
				}
				$at = $after + 1;
			}
		}
		return null;
	}

	/**
	 * Tells whether a segment of a JPEG stream in a strip or a tile is one a decoder may
	 * read for the picture: Adobe's APP14, which says how the colors of the scan are
	 * stored, as it does in a JPEG file, and a JFIF header that holds nothing past its
	 * densities, which a decoder may take the same from.  A JFIF segment with a thumbnail,
	 * any other application segment and a comment are not.
	 * @param int $marker The marker byte: an application marker or COM.
	 * @param string $payload The segment's payload.
	 * @return bool Whether the segment is the picture's.
	 */
	protected static function isPictureSegment(int $marker, string $payload): bool
	{
		return match ($marker) {
			0xEE => strlen($payload) >= 12 && str_starts_with($payload, 'Adobe'),
			0xE0 => strlen($payload) === 14 && str_starts_with($payload, "JFIF\0") && substr($payload, 12, 2) === "\0\0",
			default => false,
		};
	}

	/**
	 * Measures a Deflate block: where its zlib stream ends.  The stream is inflated a
	 * step at a time and what it inflates to is let go, so nothing is held; one that
	 * inflates to more than the rows of its block is given up, since where the rows end
	 * within it is then for a decoder to say.
	 * @param string $data The block.
	 * @param int $needed The bytes the rows of the block decode to.
	 * @return ?int The length of the stream -- all of the block where the stream has no
	 *   end in it -- or null when it is not measured: no stream, or one that inflates past
	 *   its rows.  It is asked only where ext-zlib is there ({@see isMeasured()}).
	 */
	protected static function measureDeflate(string $data, int $needed): ?int
	{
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
	 * Refuses a tiled raster of which far more is decoded than is shown.  A tile may be
	 * any number of times wider than the picture, and is decoded only as far as the
	 * picture shows it ({@see decodeBlock()}) but in two codings, whose rows cannot be
	 * taken in part: fax-coded rows, and rows under the floating-point predictor, whose
	 * bytes are summed from end to end.  Of those, what lies right of the picture is held
	 * to the {@see TImageGraphics::assertSampleCount() sample ceiling} as the picture is:
	 * tiles no wider than the picture never come to more than it does.
	 * @param array $geometry The geometry, tiled.
	 * @param int $width The image width in pixels.
	 * @param int $height The image height in pixels.
	 * @param int $sampleBytes The bytes of samples a pixel holds.
	 * @throws TIOException When the padding is over the ceiling.
	 */
	protected static function assertTilePadding(array $geometry, int $width, int $height, int $sampleBytes): void
	{
		$fax = in_array($geometry['compression'], self::FaxCompressions, true);
		$padding = (intdiv($width - 1, $geometry['tileWidth']) + 1) * $geometry['tileWidth'] - $width;
		if ($padding > 0 && ($fax || $geometry['predictor'] === 3)) {
			static::GraphicsClass::assertSampleCount($fax ? intdiv($padding + 7, 8) : $padding, $height, $sampleBytes);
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
	 * Tells whether where the picture ends in a block can be told by the fields of the
	 * directory.  It cannot be told of a picture of more than one slice in depth
	 * (ImageDepth, and TileDepth where it is in tiles): the first is decoded, and what
	 * follows it are the others.  Nor of one a field of which ({@see MeasuringTags}) is
	 * there and names no number: read as if it were absent, a BitsPerSample stored as a
	 * rational made one bit of every sample, and seven eighths of the strip were taken for
	 * bytes after the picture.  A field that means nothing for the raster is not asked:
	 * the fax options of another coding, and what is said of tiles in strips and of strips
	 * in tiles.
	 * @param TTIFFIfd $ifd The image IFD.
	 * @return bool Whether it can.
	 */
	protected static function isMeasurable(TTIFFIfd $ifd): bool
	{
		$first = static fn (int $id, int $default): int => $ifd->getTag($id)?->getIntegers()[0] ?? $default;
		$tiled = $first(322, 0) > 0 && $first(323, 0) > 0;
		$idle = [$first(259, 1) === 3 ? 0 : 292, $tiled ? 278 : 32998];
		foreach (array_diff(self::MeasuringTags, $idle) as $id) {
			if ($ifd->getTag($id)?->namesNumbers() === false) {
				return false;
			}
		}
		return $first(32997, 1) === 1 && (!$tiled || $first(32998, 1) === 1);
	}

	/**
	 * Tells whether the JPEG tables the strips or tiles of a directory share
	 * (`JPEGTables`, 347) end inside a table: what there is of it may be what the picture
	 * is decoded with, and is not told from anything else put there.
	 * @param TTIFFIfd $ifd The image IFD.
	 * @return bool Whether they do; not of a directory with no such blocks, or tables a
	 *   lazy read left in the source that are longer than may be read whole.
	 */
	public static function hasTablesCutShort(TTIFFIfd $ifd): bool
	{
		$tag = $ifd->getTag(347);
		if ($tag === null || !in_array($ifd->getTag(259)?->getIntegers()[0] ?? 1, self::JpegCompressions, true)
			|| (($ifd->getTag(273)?->getExternalData() ?? []) === [] && ($ifd->getTag(324)?->getExternalData() ?? []) === [])) {
			return false;
		}
		foreach (static::JpegClass::tableSegments($tag->getBytes()) as [$marker, $payload]) {
			if (in_array($marker, [TJPEG::DQT, TJPEG::DHT, TJPEG::DAC], true) && static::JpegClass::pictureLength($marker, $payload) === null) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Reads the raster geometry tags, rejecting the forms this decoder does not model.
	 * Of a picture of more than one slice in depth it is the first slice.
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
		$compression = $first(259, 1);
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
		$predictor = in_array($compression, self::PredictorCompressions, true) ? $first(317, 1) : 1;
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
		// Two by two where the file states none, for the one photometric that has it.
		$subsampling = count($subsampling) >= 2 ? [$subsampling[0], $subsampling[1]] : [2, 2];

		return [
			'compression' => $compression,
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
	 * It is read where the caller asks for it ({@see toRgb()}): no other reader scales by
	 * it, and ImageMagick writes in it the least and the greatest sample in units of its
	 * own -- a picture whose brightest sample is 0.6 states 39321 -- which, read as the
	 * range, made a picture that every other reader shows, shown nearly black.  Each value
	 * is read as the number it is, whatever type it is stored in: a whole number as itself
	 * and a rational as its quotient.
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
		$lows = static::statedNumbers($ifd, 340);
		$highs = static::statedNumbers($ifd, 341);
		$range = [];
		for ($sample = 0, $named = min($samples, max(1, count($lows), count($highs))); $sample < $named; $sample++) {
			$low = (float) ($lows[$sample] ?? $lows[0] ?? 0.0);
			$high = (float) ($highs[$sample] ?? $highs[0] ?? 1.0);
			$range[] = $high > $low ? [$low, $high] : [0.0, 1.0];
		}
		return $range;
	}

	/**
	 * Reads the numbers a field states, each as the number it is whatever type it is
	 * stored in: a whole number as itself and a rational as its quotient, one of no
	 * denominator being none.  Text states no number.
	 * @param TTIFFIfd $ifd The image IFD.
	 * @param int $id The field.
	 * @return array<int, float|int> The numbers, in the order they are stored; none where
	 *   the field is absent, holds none or is longer than may be read whole.
	 */
	protected static function statedNumbers(TTIFFIfd $ifd, int $id): array
	{
		$tag = $ifd->getTag($id);
		if ($tag === null || !$tag->canBeRead()) {
			return [];
		}
		$values = $tag->getValues();
		return match ($tag->getType()) {
			TTIFFDataType::Float, TTIFFDataType::Double => is_array($values) ? array_values($values) : [],
			TTIFFDataType::URational, TTIFFDataType::SRational => is_array($values) ? array_map(static fn (array $pair): float => $pair[1] === 0 ? 0.0 : $pair[0] / $pair[1], array_values($values)) : [],
			TTIFFDataType::Ascii, TTIFFDataType::Utf8 => [],
			default => $tag->getIntegers(),
		};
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
			$decoded = static::decodeBlock($block['data'], $geometry, $block['width'], $block['shownRows'], $perPlane, $block['plane'], $block['shownWidth']);
			if ($decoded === null) {
				return null;
			}
			$planeData[$block['plane']] ??= $inRows ? '' : str_repeat("\0", $size);
			if ($inRows) {
				static::appendRows($planeData[$block['plane']], $decoded, $block, $perPlane);
			} else {
				static::blit($planeData[$block['plane']], $decoded, ['width' => $block['shownWidth']] + $block, $width, $height, $perPlane);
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
	 * @return ?\Generator<int, array{data: mixed, plane: int, x: int, y: int, width: int, rows: int, shownWidth: int, shownRows: int}>
	 *   The blocks ({@see placeBlocks()}), or null when the raster data is absent.
	 */
	protected static function gatherBlocks(TTIFFIfd $ifd, array $geometry, int $width, int $height, int $planes): ?\Generator
	{
		$tiled = $geometry['tileWidth'] > 0 && $geometry['tileLength'] > 0;
		$held = $ifd->getTag($tiled ? 324 : 273)?->getExternalData();
		return $held === null ? null : static::placeBlocks($held, $geometry, $width, $height, $planes);
	}

	/**
	 * Gives the strips or tiles of a raster one at a time, each with its position in it.
	 * Nothing is made for a block until its turn comes and nothing is kept of it after:
	 * the blocks are as many as the file holds, and a record held for each of them was
	 * four hundred bytes a block for a strip the file gave two to.
	 * @param array<int, mixed> $held The blocks, as the offsets field holds them.
	 * @param array $geometry The geometry.
	 * @param int $width The image width.
	 * @param int $height The image height.
	 * @param int $planes The plane count.
	 * @return \Generator<int, array{data: mixed, plane: int, x: int, y: int, width: int, rows: int, shownWidth: int, shownRows: int}>
	 *   By its place among the blocks, each block the picture has room for: its data, and
	 *   where it lies ({@see placeOf()}).
	 */
	protected static function placeBlocks(array $held, array $geometry, int $width, int $height, int $planes): \Generator
	{
		$index = 0;
		foreach ($held as $data) {
			$place = static::placeOf($index, $geometry, $width, $height, $planes);
			if ($place === null) {
				break;   // no more than the picture has room for
			}
			yield $index++ => ['data' => $data] + $place;
		}
	}

	/**
	 * Tells where in the raster one strip or tile lies.  The blocks of a plane are as many
	 * as the size of the picture and of a block make them, which may be more than an
	 * integer counts: a picture and tiles of a pixel can state them so, and no file holds
	 * a block past such a number.
	 * @param int $index The place of the block among the blocks.
	 * @param array $geometry The geometry.
	 * @param int $width The image width.
	 * @param int $height The image height.
	 * @param int $planes The plane count.
	 * @return ?array{plane: int, x: int, y: int, width: int, rows: int, shownWidth: int, shownRows: int}
	 *   The plane it supplies, where in the raster it begins, how wide it is and how many
	 *   rows it has, and how much of both the picture shows; or null when the picture has
	 *   no room for it.
	 */
	protected static function placeOf(int $index, array $geometry, int $width, int $height, int $planes): ?array
	{
		$tiled = $geometry['tileWidth'] > 0 && $geometry['tileLength'] > 0;
		$blockWidth = $tiled ? $geometry['tileWidth'] : $width;
		$blockRows = $tiled ? $geometry['tileLength'] : max(1, $geometry['rowsPerStrip']);
		$across = intdiv($width - 1, $blockWidth) + 1;
		$down = intdiv($height - 1, $blockRows) + 1;
		$perPlaneCount = $across > intdiv(PHP_INT_MAX, $down) ? PHP_INT_MAX : $across * $down;
		$plane = intdiv($index, $perPlaneCount);
		if ($plane >= $planes) {
			return null;
		}
		$within = $index % $perPlaneCount;
		$x = ($within % $across) * $blockWidth;
		$y = intdiv($within, $across) * $blockRows;
		$shownRows = min($blockRows, $height - $y);
		return [
			'plane' => $plane,
			'x' => $x,
			'y' => $y,
			'width' => $blockWidth,
			'rows' => $tiled ? $blockRows : $shownRows,
			'shownWidth' => min($blockWidth, $width - $x),
			'shownRows' => $shownRows,
		];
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
	 * Decompresses the part of one block that the picture shows and normalizes it to one
	 * byte per sample.
	 *
	 * Decompression stops at the last byte shown, and the rows worked on afterwards are
	 * the ones the data reaches, each cut to the columns shown before anything is made of
	 * its samples: a block that decodes to more than it has room for is cut off, one
	 * holding a few bytes costs a few bytes, and a tile of a million columns in a picture
	 * of one costs one.  Rows under the floating-point predictor are summed whole first
	 * ({@see assertTilePadding()}).
	 * @param mixed $data The block: its bytes, or the {@see TSourceRange} a lazily opened
	 *   file left them in.
	 * @param array $geometry The geometry.
	 * @param int $blockWidth The block width in pixels.
	 * @param int $rows The rows of the block the picture shows.
	 * @param int $perPlane The samples per pixel in this plane.
	 * @param int $plane The plane, which is the first sample's index within the pixel.
	 * @param ?int $shownWidth The columns of the block the picture shows; null for all.
	 * @throws TIOException When a block left in its source is longer than may be read
	 *   whole.
	 * @return ?string The sample bytes of the rows and columns shown, or null when unsupported.
	 */
	protected static function decodeBlock(mixed $data, array $geometry, int $blockWidth, int $rows, int $perPlane, int $plane = 0, ?int $shownWidth = null): ?string
	{
		$bits = $geometry['bits'];
		$shownWidth ??= $blockWidth;
		$rowBytes = intdiv($blockWidth * $bits * $perPlane + 7, 8);
		$shownBytes = intdiv($shownWidth * $bits * $perPlane + 7, 8);
		$needed = $rowBytes * ($rows - 1) + ($geometry['predictor'] === 3 ? $rowBytes : $shownBytes);
		// An uncompressed block is its rows and nothing else, so no more of one is read.
		$data = static::blockBytes($data, $geometry['compression'] === 1 ? $needed : null);
		if ($data === null) {
			return null;
		}
		$data = static::inCodeOrder($data, $geometry);

		switch ($geometry['compression']) {
			case 1:
				break;
			case 2:
			case 3:
			case 4:
				if ($bits !== 1 || $perPlane !== 1) {
					return null;
				}
				$data = (new (static::FaxCompressorClass)($blockWidth, static::faxMode($geometry)))->decode($data, $rows);
				break;
			case 5:
				$data = TLZWCompressor::decompressUpTo($data, $needed);
				break;
			case 32773:
				$data = TPackBitsCompressor::decompressUpTo($data, $needed);
				break;
			default:
				return null;
		}
		$rows = min($rows, intdiv(strlen($data) + $rowBytes - 1, $rowBytes));
		$perRow = $shownWidth * $perPlane;
		$bigEndian = $geometry['bigEndian'];
		if ($geometry['predictor'] === 3) {
			$data = static::undoFloatPredictor($data, intdiv($bits, 8), $blockWidth * $perPlane, $perPlane, $rows, $perRow);
			$bigEndian = true;
		} else {
			$data = static::cropRows($data, $rowBytes, $shownBytes, $rows);
		}
		if ($geometry['predictor'] === 2) {
			$data = $bits === 8
				? THorizontalPredictor::decode($data, $shownWidth, $perPlane)
				: static::undoPredictor($data, intdiv($bits, 8), $bigEndian, $perRow, $perPlane, $rows);
		}
		if ($bits < 8 || ($bits === 8 && $geometry['format'] === self::FormatUnsigned)) {
			return static::unpackSamples($data, $bits, $shownBytes, $rows, $perRow);
		}
		return static::reduceSamples($data, ['bigEndian' => $bigEndian] + $geometry, $rows, $perRow, $perPlane, $plane);
	}

	/**
	 * Cuts rows to their leading bytes.  The last row may be short of its bytes, and is
	 * left so.
	 * @param string $data The rows.
	 * @param int $rowBytes The bytes of a row.
	 * @param int $kept The leading bytes of each to keep.
	 * @param int $rows The row count.
	 * @return string The rows cut.
	 */
	protected static function cropRows(string $data, int $rowBytes, int $kept, int $rows): string
	{
		if ($kept === $rowBytes) {
			return $data;
		}
		$out = '';
		for ($y = 0; $y < $rows; $y++) {
			$out .= substr($data, $y * $rowBytes, $kept);
		}
		return $out;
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
	 * @param int $shown The leading samples of each row that are given back.
	 * @return string The big-endian sample rows, each of the samples asked for.
	 */
	protected static function undoFloatPredictor(string $data, int $bytes, int $perRow, int $stride, int $rows, int $shown): string
	{
		$rowBytes = $perRow * $bytes;
		$data = str_pad($data, $rowBytes * $rows, "\0");
		$out = '';
		for ($y = 0; $y < $rows; $y++) {
			$row = substr($data, $y * $rowBytes, $rowBytes);
			for ($i = $stride; $i < $rowBytes; $i++) {
				$row[$i] = chr((ord($row[$i]) + ord($row[$i - $stride])) & 0xFF);
			}
			for ($i = 0; $i < $shown; $i++) {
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
		static $bytes = '';
		static $mirrored = '';
		if ($bytes === '') {
			for ($i = 0; $i < 256; $i++) {
				$bytes .= chr($i);
				$mirrored .= chr(((($i * 0x0802) & 0x22110) | (($i * 0x8020) & 0x88440)) * 0x10101 >> 16 & 0xFF);
			}
		}
		return strtr($data, $bytes, $mirrored);
	}

	/**
	 * Gives the bytes of a block with the most significant bit first, which is how every
	 * coding but JPEG is read.  The reversed fill order is the order of the bits in the
	 * bytes that are stored, whatever they are the bytes of: reversed only once they were
	 * decoded, LZW and PackBits data was read as codes it does not hold.
	 * @param string $data The bytes, as they are stored.
	 * @param array $geometry The geometry.
	 * @return string The bytes, reversed where the fill order is; and back again, given those.
	 */
	protected static function inCodeOrder(string $data, array $geometry): string
	{
		return $geometry['fillOrder'] === 2 ? static::reverseBits($data) : $data;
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
	 * Appends the rows of a block as wide as the picture to a plane built in row order,
	 * padding over any rows an earlier block left out.
	 * @param string $plane The plane so far, by reference.
	 * @param string $block The sample bytes of the block that are shown.
	 * @param array $position Where the block lies ({@see placeOf()}).
	 * @param int $perPlane The samples per pixel in the plane.
	 */
	protected static function appendRows(string &$plane, string $block, array $position, int $perPlane): void
	{
		$plane = str_pad($plane, $position['y'] * $position['shownWidth'] * $perPlane, "\0") . $block;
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
		if ($geometry['maxValue'] < 255) {
			$samples = strtr($samples, static::wideningTable($geometry['maxValue']));
		}
		if ($photometric === self::Rgb && $perPixel === 3) {
			return $samples;   // already the bytes asked for
		}
		$conversion = $photometric === self::YCbCr ? static::yCbCrTables($ifd, $geometry) : [];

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
						: static::yCbCrToRgb($a, $b, $c, $conversion);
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
	 * Returns the byte each sample of fewer than eight bits is shown as: the greatest is
	 * 255.  Left at its own value, the white of four bits was a gray nearly black.
	 * @param int $max The greatest value of a sample.
	 * @return array<string, string> The sample-to-byte table.
	 */
	protected static function wideningTable(int $max): array
	{
		$table = [];
		for ($sample = 0; $sample <= $max; $sample++) {
			$table[chr($sample)] = chr((int) round($sample * 255 / $max));
		}
		return $table;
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
	 * Makes what each luma and chroma value adds to a color, by the fields of the file:
	 * `YCbCrCoefficients`, the part red, green and blue have in the luma (TIFF 6.0,
	 * section 21), and `ReferenceBlackWhite`, the values that stand for the least and the
	 * greatest of each component (section 20).  A field that is absent, short of its
	 * numbers or holds one that is no number leaves its default, as do coefficients that
	 * give green no part in the luma: the relation of CCIR 601-1, over the full range.
	 * @param TTIFFIfd $ifd The image IFD.
	 * @param array $geometry The geometry.
	 * @return array{0: array<int, float>, 1: array<int, float>, 2: array<int, float>, 3: array<int, float>, 4: array<int, float>}
	 *   By value: the luma, what the red difference adds to red and takes from green, and
	 *   what the blue difference takes from green and adds to blue.
	 */
	protected static function yCbCrTables(TTIFFIfd $ifd, array $geometry): array
	{
		$stated = static function (int $id, int $count) use ($ifd): ?array {
			$numbers = array_slice(static::statedNumbers($ifd, $id), 0, $count);
			return count($numbers) === $count && is_finite((float) array_sum($numbers)) ? $numbers : null;
		};
		$parts = $stated(529, 3);
		[$red, $green, $blue] = $parts !== null && $parts[1] > 0 ? $parts : [0.299, 0.587, 0.114];
		$levels = $geometry['format'] === self::FormatUnsigned ? $stated(532, 6) : null;
		// The levels are in the samples as they are stored, and the samples here a byte each.
		$scale = $geometry['bits'] > 8 ? 2 ** (8 - $geometry['bits']) : 255 / $geometry['maxValue'];
		$levels = $levels === null ? [0, 255, 128, 255, 128, 255] : array_map(static fn (float|int $level): float => $level * $scale, $levels);
		$span = static fn (int $at): float => $levels[$at + 1] == $levels[$at] ? 1.0 : (float) ($levels[$at + 1] - $levels[$at]);
		$redGain = max(0.0, min(2.0, 2 - 2 * $red));
		$blueGain = max(0.0, min(2.0, 2 - 2 * $blue));
		$greenOfRed = max(0.0, min(2.0, round($red * $redGain / $green, 6)));
		$greenOfBlue = max(0.0, min(2.0, round($blue * $blueGain / $green, 6)));
		$tables = [[], [], [], [], []];
		for ($value = 0; $value < 256; $value++) {
			$cb = ($value - $levels[2]) * 127 / $span(2);
			$cr = ($value - $levels[4]) * 127 / $span(4);
			$tables[0][] = ($value - $levels[0]) * 255 / $span(0);
			$tables[1][] = $redGain * $cr;
			$tables[2][] = $greenOfRed * $cr;
			$tables[3][] = $greenOfBlue * $cb;
			$tables[4][] = $blueGain * $cb;
		}
		return $tables;
	}

	/**
	 * Converts one YCbCr triple to RGB.
	 * @param int $y The luma.
	 * @param int $cb The blue chroma.
	 * @param int $cr The red chroma.
	 * @param array $tables What each value adds to a color ({@see yCbCrTables()}).
	 * @return string The three RGB bytes.
	 */
	protected static function yCbCrToRgb(int $y, int $cb, int $cr, array $tables): string
	{
		$luma = $tables[0][$y];
		return chr((int) round(max(0.0, min(255.0, $luma + $tables[1][$cr]))))
			. chr((int) round(max(0.0, min(255.0, $luma - $tables[3][$cb] - $tables[2][$cr]))))
			. chr((int) round(max(0.0, min(255.0, $luma + $tables[4][$cb]))));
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
	 *
	 * A unit is as large as the two factors the file states, so they are held to the
	 * {@see SubsamplingFactors ones the format has} and the units to the
	 * {@see TImageGraphics::assertSampleCount() sample ceiling}: a factor read as any
	 * number made a unit of four thousand million samples out of a picture of one pixel,
	 * and the strip was decoded to fill it.
	 *
	 * Each strip holds the units of its own rows, whole ones though the rows end inside
	 * them, and is decoded no further: what one holds after them is not read as the units
	 * of the next.
	 * @param TTIFFIfd $ifd The image IFD.
	 * @param array $geometry The geometry.
	 * @param int $width The image width.
	 * @param int $height The image height.
	 * @param array $tables What each value adds to a color ({@see yCbCrTables()}).
	 * @throws TIOException When the units the picture is stored in exceed
	 *   the {@see TImageGraphics::getMaxPixels() pixel ceiling}.
	 * @return ?string The RGB pixel bytes, or null when unsupported.
	 */
	protected static function decodeSubsampledYCbCr(TTIFFIfd $ifd, array $geometry, int $width, int $height, array $tables): ?string
	{
		if ($geometry['planar'] !== 1 || $geometry['bits'] !== 8 || $geometry['samples'] !== 3
			|| $geometry['tileWidth'] > 0 || $geometry['format'] !== self::FormatUnsigned
			|| $geometry['predictor'] !== 1) {
			return null;   // the unit layout is defined for plain unsigned bytes only
		}
		[$hSub, $vSub] = $geometry['subsampling'];
		if (!in_array($hSub, self::SubsamplingFactors, true) || !in_array($vSub, self::SubsamplingFactors, true)) {
			return null;   // a unit of any other size is one the format does not have
		}
		$strips = static::gatherBlocks($ifd, $geometry, $width, $height, 1);
		if ($strips === null) {
			return null;
		}
		$unitLuma = $hSub * $vSub;
		$unitSize = $unitLuma + 2;
		$unitsAcross = intdiv($width + $hSub - 1, $hSub);
		// The units are what is decoded, and they reach past the picture where it is not a
		// whole number of them: held to the ceiling as the samples of a raster are, before
		// a byte is decoded to fill them.
		static::GraphicsClass::assertSampleCount($unitsAcross, intdiv($height + $vSub - 1, $vSub), $unitSize);

		$rgb = str_repeat("\0", $width * $height * 3);
		foreach ($strips as $strip) {
			$unitsDown = intdiv($strip['rows'] + $vSub - 1, $vSub);
			$room = $unitsAcross * $unitsDown * $unitSize;   // decoding stops at what the strip has rows for
			$data = static::blockBytes($strip['data'], $geometry['compression'] === 1 ? $room : null);
			if ($data === null) {
				return null;
			}
			$data = static::inCodeOrder($data, $geometry);
			$data = match ($geometry['compression']) {
				1 => substr($data, 0, $room),
				5 => TLZWCompressor::decompressUpTo($data, $room),
				32773 => TPackBitsCompressor::decompressUpTo($data, $room),
				default => null,
			};
			if ($data === null) {
				return null;
			}
			$bottom = $strip['y'] + $strip['rows'];
			for ($unit = 0, $units = intdiv(strlen($data), $unitSize); $unit < $units; $unit++) {
				$offset = $unit * $unitSize;
				$left = ($unit % $unitsAcross) * $hSub;
				$top = $strip['y'] + intdiv($unit, $unitsAcross) * $vSub;
				$cb = ord($data[$offset + $unitLuma]);
				$cr = ord($data[$offset + $unitLuma + 1]);
				// The lumas of a unit past the last column or row of the strip are not shown.
				for ($y = $top, $lower = min($top + $vSub, $bottom); $y < $lower; $y++) {
					for ($x = $left, $right = min($left + $hSub, $width); $x < $right; $x++) {
						// Written into place: a splice here would copy the whole raster for each pixel.
						$pixel = static::yCbCrToRgb(ord($data[$offset + ($y - $top) * $hSub + $x - $left]), $cb, $cr, $tables);
						$at = ($y * $width + $x) * 3;
						$rgb[$at] = $pixel[0];
						$rgb[$at + 1] = $pixel[1];
						$rgb[$at + 2] = $pixel[2];
					}
				}
			}
		}
		return $rgb;
	}
}
