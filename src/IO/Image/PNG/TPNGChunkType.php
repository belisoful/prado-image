<?php

/**
 * TPNGChunkType class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/pradosoft/prado
 * @license https://github.com/pradosoft/prado/blob/master/LICENSE
 */

namespace Prado\IO\Image\PNG;

use Prado\TEnumerable;

/**
 * TPNGChunkType class.
 *
 * The four-character type codes of the PNG chunks this library knows by name, as a single
 * vocabulary in place of scattered string literals.  The values are the on-disk codes, so
 * a constant is interchangeable with the raw string a {@see \Prado\IO\Image\TImageChunk}
 * carries.
 *
 * This is a **vocabulary of the known codes, not a closed type**: a PNG may carry private
 * or newer chunks this list does not name, and {@see \Prado\IO\Image\TPNG} preserves them
 * byte-faithfully by keeping {@see \Prado\IO\Image\TImageChunk::getType()} a raw string.
 * These constants name the ones the writer orders and the reader decodes.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @see https://www.w3.org/TR/png-3/
 */
class TPNGChunkType extends TEnumerable
{
	// Critical chunks.
	public const Header = 'IHDR';
	public const Palette = 'PLTE';
	public const ImageData = 'IDAT';
	public const End = 'IEND';

	// Colour-space and rendering ancillary chunks.
	public const Chromaticities = 'cHRM';
	public const Gamma = 'gAMA';
	public const ICCProfile = 'iCCP';
	public const SignificantBits = 'sBIT';
	public const StandardRgb = 'sRGB';

	// PNG Third Edition colour-volume chunks (placed before the palette).
	public const CodingIndependentCodePoints = 'cICP';
	public const MasteringDisplayColorVolume = 'mDCv';
	public const ContentLightLevel = 'cLLi';

	// Palette-dependent and image ancillary chunks.
	public const BackgroundColor = 'bKGD';
	public const Histogram = 'hIST';
	public const Transparency = 'tRNS';
	public const PhysicalDimensions = 'pHYs';
	public const SuggestedPalette = 'sPLT';
	public const ModificationTime = 'tIME';

	// The registered extensions in wide use that describe the picture.
	public const Offset = 'oFFs';
	public const PixelCalibration = 'pCAL';
	public const PhysicalScale = 'sCAL';
	public const Stereo = 'sTER';

	// The chunk Apple's tools put before the header of a picture they have optimized: its
	// image data is in an order of its own, which a decoder is told by this chunk alone.
	public const AppleOptimized = 'CgBI';

	// Textual chunks.
	public const Text = 'tEXt';
	public const CompressedText = 'zTXt';
	public const InternationalText = 'iTXt';

	// EXIF metadata.
	public const Exif = 'eXIf';

	// Animated PNG (APNG) chunks.
	public const AnimationControl = 'acTL';
	public const FrameControl = 'fcTL';
	public const FrameData = 'fdAT';
}
