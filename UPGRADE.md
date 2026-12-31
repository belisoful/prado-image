# Upgrading from 0.2 to 0.3

Up to 0.2 this extension held its own copy of [php-image](https://github.com/belisoful/php-image)
under PRADO names. It now requires php-image and uses it. The old names are gone, with no aliases:
an application uses php-image's classes under php-image's names.

The public methods and constants are the same, so most code needs only its `use` lines and class
names changed. Code that names php-image's classes should require `belisoful/php-image` itself, at
the same version.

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
  | `TIOException`, metadata set on a format that has no place for it, such as IPTC in a GIF | `\RuntimeException` |
  | `TInvalidDataValueException`, `TInvalidDataTypeException` | `\InvalidArgumentException` |

  `catch (\RuntimeException)` covers the first three. A `catch` of `TException` or `TSystemException`
  no longer matches either, and there are no error codes such as `exif_field_value_invalid` to ask
  for with `getErrorCode()`. A library that promises PRADO's exceptions has to convert them. The
  classes of this extension, its stream filters among them, go on throwing PRADO's.
- **`toStream()` returns a PHP stream resource**, not a `TStream`.
- `toReservedSpaceStream()` and `toFreeSpaceStream()` of `TEXIF` and `TTIFF` are now
  `TImageStreams::toReservedSpaceStream($image)` and `TImageStreams::toFreeSpaceStream($image)`.
- `IPTC` is no `TMap`, but is still read as an array, counted and looped over. The classes of
  constants are no `TEnumerable`.
- **Limits belong in `TImageModule`.** The static setters, such as
  `ImageFile::setMaxFileSize()`, still work. The memory the library leaves for PHP and the
  framework is 19 MiB where the module is loaded, and 12 MiB where it is not, which does not
  cover the framework: load the module, with no property set if the defaults suit. In 0.2 it was
  15 MiB, too little for a page. Under a `memory_limit` of 128M a page now decodes a PNG with
  alpha of 4000 by 3000 pixels and refuses one of 4032 by 3024, which takes 130M or a limit of
  your own (`MaxDecodedPixels`). Reading and scrubbing a file decode nothing.
- **An IPTC record set made from nothing names another service.** Where the envelope has to be
  completed and none was set, `ServiceIdentifier` (1:30) is `php-image`, where 0.2 wrote `PRADO` and
  the framework's version. Set it to keep the old one.
- HEIF, AVIF, MP4 and QuickTime files now state a width and height, where 0.2 answered null.
- **A full scrub refuses a damaged HEIF or AVIF** whose item location table does not say where the
  metadata lies, with a `\RuntimeException`, where 0.2 left the metadata in the file and said
  nothing. `getUnreadData()` names it.
- A subclass that names its own class in a constant, such as `ExifClass`, does so as before. One
  that overrides protected methods has more to change: `parseStream()` takes `mixed`, `sourceEnd()`
  takes a `BinaryReader`, and the stream helpers and their constants (`ReadSize`, `WriteSize`,
  `MaxEmptyReads`) belong to `Stream\StreamIO`: `readSome()`, `assertNotSource()`, `writeAll()` for
  `writeBytes()`, `ask()` for `guardStream()` and `temp()` for `streamOf()`.
- `TSourceReader`, which 0.2 used within, has no counterpart.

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
