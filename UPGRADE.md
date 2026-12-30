# Upgrading from 0.2 to 0.3

Up to 0.2 this extension held its own copy of [php-image](https://github.com/belisoful/php-image)
under PRADO names. It now requires php-image and uses it. The old names are gone, with no aliases:
an application uses php-image's classes under php-image's names.

The methods and constants are the same, so most code needs only its `use` lines and class names
changed:

```php
use Prado\IO\Image\TJPEG;            // 0.2
$image = TJPEG::fromFile($path);

use Belisoful\Image\JPEGImage;       // 0.3
$image = JPEGImage::fromFile($path);
```

## What else changes

- **The image classes are plain PHP.** They are no `TComponent`: there is no `$image->Width`, only
  `$image->getWidth()`, and no events or behaviors. `TImageDocument` is the component.
- **They throw PHP's exceptions.** Every `catch` of a PRADO exception around them needs this:

  | 0.2 | 0.3 |
  |---|---|
  | `TIOException`, a file that does not read as its format, or is past a limit | `\UnexpectedValueException` |
  | `TIOException`, a file or stream that cannot be read or written | `\RuntimeException` |
  | `TInvalidDataValueException`, `TInvalidDataTypeException` | `\InvalidArgumentException` |

  `catch (\RuntimeException)` covers the first two. The classes of this extension, its stream
  filters among them, go on throwing PRADO's.
- **`toStream()` returns a PHP stream resource**, not a `TStream`.
- `toReservedSpaceStream()` and `toFreeSpaceStream()` of `TEXIF` and `TTIFF` are now
  `TImageStreams::toReservedSpaceStream($image)` and `TImageStreams::toFreeSpaceStream($image)`.
- `IPTC` is no `TMap`, but is still read as an array, counted and looped over. The classes of
  constants are no `TEnumerable`.
- **Limits belong in `TImageModule`.** The static setters, such as
  `ImageFile::setMaxFileSize()`, still work. The memory the library leaves for PHP and the
  framework is 15 MiB as before where the module is loaded, and 11 MiB where it is not.
- HEIF, AVIF, MP4 and QuickTime files now state a width and height, where 0.2 answered null.
- A subclass that names its own class in a constant, such as `ExifClass`, does so as before.

`TLZWFilter`, `TPackBitsFilter` and `THorizontalPredictorFilter` keep their names.

## Names

**`Prado\IO\Image` → `Belisoful\Image`**

| 0.2 | 0.3 |
|---|---|
| `IConformable` | `ConformableInterface` |
| `IImageGraphicsLibrary` | `ImageGraphicsLibraryInterface` |
| `IPrivacyScrubbable` | `PrivacyScrubbableInterface` |
| `TAVI` | `AVIImage` |
| `TBMFF` | `BMFFFile` |
| `TConformanceCategory` | `ConformanceCategory` |
| `TGIF` | `GIFImage` |
| `TImageChunk` | `ImageChunk` |
| `TImageFile` | `ImageFile` |
| `TImageGraphics` | `ImageGraphics` |
| `TImageGraphicsGD` | `ImageGraphicsGD` |
| `TImageGraphicsImagick` | `ImageGraphicsImagick` |
| `TImageGraphicsMode` | `ImageGraphicsMode` |
| `TJPEG` | `JPEGImage` |
| `TJXL` | `JXLImage` |
| `TJXLSizeHeader` | `JXLSizeHeader` |
| `TPhotoshop8BIM` | `Photoshop8BIM` |
| `TPhotoshopIRB` | `PhotoshopIRB` |
| `TPhotoshopResource` | `PhotoshopResource` |
| `TPhotoshopResourceNames` | `PhotoshopResourceNames` |
| `TPNG` | `PNGImage` |
| `TPrivacyCategory` | `PrivacyCategory` |
| `TRIFF` | `RIFFContainer` |
| `TRIFFChunkType` | `RIFFChunkType` |
| `TRIFFList` | `RIFFList` |
| `TRIFFTags` | `RIFFTags` |
| `TStreamIOTrait` | `StreamIOTrait` |
| `TTIFF` | `TIFFImage` |
| `TWebP` | `WebPImage` |

**`Prado\IO\Image\BMFF` → `Belisoful\Image\BMFF`**

| 0.2 | 0.3 |
|---|---|
| `TBMFFBox` | `BMFFBox` |
| `TBMFFFileBox` | `BMFFFileBox` |
| `TBMFFItem` | `BMFFItem` |

**`Prado\IO\Compression` → `Belisoful\Image\Compression`**

| 0.2 | 0.3 |
|---|---|
| `TCCITTFaxCompressor` | `CCITTFaxCompressor` |
| `TGIFLZWCompressor` | `GIFLZWCompressor` |
| `THorizontalPredictor` | `HorizontalPredictor` |
| `THorizontalPredictorCodec` | `HorizontalPredictorCodec` |
| `THorizontalPredictorDecoder` | `HorizontalPredictorDecoder` |
| `THorizontalPredictorEncoder` | `HorizontalPredictorEncoder` |
| `TLZWCompressor` | `LZWCompressor` |
| `TLZWDecoder` | `LZWDecoder` |
| `TLZWEncoder` | `LZWEncoder` |
| `TPackBitsCompressor` | `PackBitsCompressor` |
| `TPackBitsDecoder` | `PackBitsDecoder` |
| `TPackBitsEncoder` | `PackBitsEncoder` |

**`Prado\IO\Image\GIF` → `Belisoful\Image\GIF`**

| 0.2 | 0.3 |
|---|---|
| `TGIFBlockType` | `GIFBlockType` |
| `TGIFExtension` | `GIFExtension` |
| `TGIFFrame` | `GIFFrame` |

**`Prado\IO\Image\ICC` → `Belisoful\Image\ICC`**

| 0.2 | 0.3 |
|---|---|
| `TICCProfile` | `ICCProfile` |
| `TICCTransform` | `ICCTransform` |

**`Prado\IO\Image\Meta` → `Belisoful\Image\Meta`**

| 0.2 | 0.3 |
|---|---|
| `TEXIF` | `EXIF` |
| `TEXIFAudio` | `EXIFAudio` |
| `TEXIFTags` | `EXIFTags` |
| `TFileInfo` | `PhotoshopFileInfo` |
| `TIPTC` | `IPTC` |
| `TIPTCRecords` | `IPTCRecords` |
| `TIPTCTags` | `IPTCTags` |
| `TJFIF` | `JFIF` |
| `TJFIFFormat` | `JFIFFormat` |
| `TJFXX` | `JFXX` |
| `TPictureInfo` | `PictureInfo` |
| `TPIM` | `PrintIM` |
| `TWAVEMetadata` | `WAVEMetadata` |
| `TXMP` | `XMP` |
| `TXMPSchemas` | `XMPSchemas` |

**`Prado\IO\Image\PNG` → `Belisoful\Image\PNG`**

| 0.2 | 0.3 |
|---|---|
| `TAPNGFrame` | `APNGFrame` |
| `TPNGChunkType` | `PNGChunkType` |
| `TPNGPaletteScan` | `PNGPaletteScan` |

**`Prado\IO\Image` → `Belisoful\Image\Stream`**

| 0.2 | 0.3 |
|---|---|
| `TSourceRange` | `SourceRange` |

**`Prado\IO\Image\TIFF` → `Belisoful\Image\TIFF`**

| 0.2 | 0.3 |
|---|---|
| `TTIFFChangeLog` | `TIFFChangeLog` |
| `TTIFFDataType` | `TIFFDataType` |
| `TTIFFDocument` | `TIFFDocument` |
| `TTIFFIfd` | `TIFFIfd` |
| `TTIFFRaster` | `TIFFRaster` |
| `TTIFFTag` | `TIFFTag` |

**`Prado\IO\Image\Meta\JUMBF` → `Belisoful\Image\Meta\JUMBF`**

| 0.2 | 0.3 |
|---|---|
| `TJUMBFBox` | `JUMBFBox` |
| `TJUMBFDescription` | `JUMBFDescription` |

**`Prado\IO\Image\Meta\Makernote` → `Belisoful\Image\Meta\Makernote`**

| 0.2 | 0.3 |
|---|---|
| `TCanonMakernote` | `CanonMakernote` |
| `TKonicaMinoltaMakernote` | `KonicaMinoltaMakernote` |
| `TMakernote` | `Makernote` |
| `TMakernoteTables` | `MakernoteTables` |
| `TMakernoteTags` | `MakernoteTags` |
