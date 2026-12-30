# PRADO Image Extension

Read and write the metadata inside image files — EXIF, XMP, IPTC, ICC profiles and the rest —
from PHP, without re-encoding the picture. An extension for the
[PRADO PHP Framework](https://github.com/pradosoft/prado) 4.4+.

If you have ever needed to strip the GPS coordinates out of a photo before publishing it, add
a caption to a JPEG without putting it through another lossy generation, or find out which
lens took a shot, that is what this is for.

The central promise is that editing metadata leaves your pixels alone. These readers parse the
image **container** and rewrite only the parts you changed; the compressed image data comes
through byte-identical. When you *do* want to change the pixels, `getImage()` / `setImage()` /
`fromImage()` are there, and they carry the metadata across for you.

## Formats

Every format here is supported in both directions — reading and writing.

- **JPEG** — parsed segment by segment: JFIF/JFXX, EXIF, XMP, Kodak Meta, Picture Info,
  Photoshop IRB/IPTC, ICC, and the comment. Edit any of them and the entropy-coded scan is
  copied through untouched.
- **TIFF** — a complete TIFF 6.0 engine, both byte orders and all twelve data types. Strip and
  tile data is relocated with recomputed offsets, so metadata edits are lossless. The raster
  decodes too: uncompressed, PackBits, LZW and the CCITT fax codings; unsigned samples of 1 to
  32 bits, signed of 8 to 32, and IEEE floating point of 16 to 64 (shown from 0.0 to 1.0; from
  the stated `SMinSampleValue`–`SMaxSampleValue` on request); striped or tiled, across
  bilevel, grayscale, palette, RGB, CMYK, YCbCr (subsampled at the factors TIFF 6.0 defines:
  1, 2 and 4) and L\*a\*b\*.
- **PNG** — chunk-level, with the normative chunk order maintained and CRCs recomputed. Reads
  and writes every carrier PNG defines, plus the `Raw profile type 8bim` text chunk that
  Photoshop, ImageMagick and ExifTool use to exchange IPTC (PNG has no IPTC chunk of its own),
  or the `Raw profile type iptc` chunk the set was read from.
  **APNG animation is first class** — frames round-trip byte-faithfully.
- **WebP / RIFF** — dimensions from `VP8`, `VP8L` or `VP8X`; ICC, EXIF and XMP read and
  written, with the `VP8X` header and its feature flags kept in step automatically.
- **AVI / RIFF** — `LIST INFO` tags, XMP in `_PMX` and the `IDIT` timestamp, read and written
  without ever decoding the media. The shared RIFF layer also reads and rewrites the two
  variant headers in the form it found them: `RIFX`, which stores every size big-endian, and
  RF64/BW64, which keeps its 64-bit sizes in a leading `ds64` chunk.
- **GIF 87a and 89a** — the whole standard at block level, animation included. Frames are kept
  exactly as authored rather than coalesced, so sub-rectangles, disposal, interlacing and local
  palettes survive a round trip unchanged.
- **ISO BMFF** — HEIF, AVIF, MP4 and QuickTime, told apart by the `ftyp` brand. Exif and XMP
  ride `meta` items on a still and the Adobe `uuid` box on a movie, the ICC profile rides a
  `colr` item property, and movie user data is read and written in the QuickTime and 3GPP
  `udta` text atoms and the iTunes `ilst` convention. Nothing in the file moves: an item's new
  bytes are written over its old ones when they fit and into a fresh `mdat` when they do not,
  and the old bytes are zeroed either way, so what was removed is gone from the file and not
  merely unreferenced.
- **JPEG XL** — `Exif`, `xml ` (XMP) and `jumb` boxes over the container's box grammar, with
  the pixel dimensions read out of the codestream's bit-packed `SizeHeader`. A bare codestream
  is promoted to a container on the first write rather than refusing the write.

Five of those formats simply have nowhere to put IPTC — WebP, GIF, AVI, ISO BMFF and JPEG XL —
so `setIPTC()` throws rather than accepting records it would quietly lose. The same rule holds
for every other carrier a format lacks: AVI has neither an Exif nor an ICC carrier, and JPEG XL
keeps its ICC profile inside the codestream, so those setters throw too. An Exif WAVE file
(`TEXIFAudio`) carries XMP in `_PMX` and has no Exif block, ICC profile or IPTC carrier, so
its setters for those throw as well.

## Metadata

- **EXIF** — the full model over IFD0/EXIF/GPS/Interoperability/IFD1, with all 223 known tags
  of Exif 3.1 (CIPA DC-008-2026) and human-readable interpretation of their values. Rewriting
  **pins the maker note at its original byte offset**, because maker notes are full of pointers
  into themselves and moving one corrupts it. One pointer this cannot keep true: a Canon maker
  note's *original decision data* offset (tag 0x0083) leads outside the maker note, is not
  modelled, and is written back as read — so it goes stale once a rewrite moves that data,
  which no edit leaves verifiable anyway.
- **Maker notes** — thirteen manufacturers decoded (Agfa, Canon, Casio, Epson, Fujifilm,
  Konica/Minolta, Kyocera/Contax, Nikon, Olympus, Panasonic, Pentax, Ricoh, Sony), quirks and
  all: forced byte orders, note-relative offsets, embedded TIFFs, packed camera settings.
  A maker note is counted with the Exif block it lies in: one whose directories hold more than
  the block's part allowance leaves room for is recognized and not decoded (`getIsDecoded()`
  false, with a warning).
- **XMP** — a DOM-backed model of the entire ISO 16684-1 grammar: arrays, nested structures,
  qualifiers and language alternatives. It knows the standard schemas, so writing `dc:title`
  gives you a language alternative and `dc:subject` a `Bag` without your having to say so.
  Extended XMP in JPEG is split and rejoined transparently. A packet in UTF-16 or UTF-32, or
  declared Latin-1, is read; one in another declared encoding, or with a document type
  declaration, reads as absent.
- **IPTC (IIM 4.1)** — the full record set as a map, addressable by tag name or `record#dataset`.
  Text is written in the character set the block declares, and as UTF-8 under the declaration
  that says so where that set cannot hold it.
- **Photoshop IRB** — every 8BIM resource, with typed decoders and the embedded IPTC bridge.
- **ICC profiles** — not just swapped whole but genuinely edited: every header field, typed tag
  reads and writes, and the profile-id digest. `TICCTransform` converts pixels between
  matrix/TRC spaces in pure PHP, which gives GD colour management it has no API for.
- And the smaller ones: **JFIF/JFXX** thumbnails, **JUMBF** boxes, **PrintIM**, **APP12 Picture
  Info**, the Photoshop **File Info** 22-field sync layer, and the **WAVE audio** files cameras
  record beside photographs, which a scrub cleans like an image: their `exif` and `INFO` tag
  lists, their `_PMX` XMP packet and their broadcast extension, cart, iXML, aXML, ID3 and
  cue-point labels by category, a picture attached to an ID3 tag as the image it is, the
  rest reported.

## Two things worth knowing about

**Privacy scrubbing.** `clearPrivateData()` removes identifying information — location,
authorship, camera identity, serial numbers, timestamps, software, maker notes, thumbnails —
from every carrier a file holds, in a single call, by category. It leaves everything that
describes the picture itself, so what you get back is still a useful photo. What it cannot
read — a second image appended to the file, a carrier that will not parse, a vendor's block —
it removes whole by default, and `getUnreadData()` lists it for a caller who asks for less.

**Private spaces.** The maker notes an EXIF rewrite must not disturb are exposed as byte
ranges and bridged to the framework's reserved-space streams, so a consumer can edit around
them with the same protection the writer itself applies.

Files from strangers get four ceilings, because a parser that takes a file at its word can be
made to ask for gigabytes by a file of a few hundred bytes. A compressed PNG chunk inflates to
at most `TPNG::getMaxInflatedSize()` (`setMaxInflatedSize()` moves it) and reads as absent past
it. The pure-PHP raster decoders refuse a TIFF or GIF frame that declares more pixels than
`TImageGraphics::getMaxPixels()` (`setMaxPixels()` moves it); reading and rewriting metadata
never decodes the pixels, so that one does not apply there. And every parser counts the parts
it makes a record of — segments, chunks, boxes, blocks, directories and their entries, the
strips and tiles of a TIFF, the items of a HEIF and the rows of its tables — against
`TImageFile::getMaxParts()` (`setMaxParts()` moves it), so a file of nothing but empty parts is
refused. The boxes of a JUMBF box count with the file that holds it — a JPEG's APP11 segments,
a JPEG XL file's `jumb` boxes — and one the file has no room left for is not read:
`getUnreadData()` names it, a rewrite keeps it, and the default scrub removes it. The parts are
paid for out of the same budget as the bytes the file is held in (`getPartAllowance()`): a file
of ordinary parts gives up almost nothing for them, and one made as long as a file may be has
no room left to be made of small parts as well. And a file longer than
`TImageFile::getMaxFileSize()` is not read whole (`setMaxFileSize()` moves it): reading one and
writing it back holds three to four times its length — four where the file is one XMP packet
that a scrub keeps and writes back, and five, measured in a movie, where that packet is set to
a longer one — so `fromFile()` and `fromStream()` stop a byte past the ceiling and throw, where
the alternative is running out of memory, which no caller can catch. A longer file is opened
with a lazy reader (`fromStreamLazy()`, which every container has), which leaves the picture
data where it is — for a HEIF, an AVIF or a movie the payload of every top-level `mdat` or
`imda` box, for a JPEG XL file its codestream; what it reads whole beside that — a text chunk,
an extension, a profile, a movie box, an item of a HEIF once it is asked for — counts against
the same ceiling, so a file that is all one of those is refused as it would be read whole. Such
a file is written with `streamTo()` or `save()`, which copy the picture data through;
`toBinary()` would hold it, and throws where it is longer than the ceiling, as `getImage()`
does for a picture too long to read whole.

The ceilings count what a file can multiply as well as what it states: a raster's samples and
tiles, not only its pixels; the bytes a TIFF's fields and strips claim, since a thousand of
them may name the same ones; and what a decoder may produce, which is what its strip or frame
has room for and no more. A picture handed to GD or ImageMagick is sized first, by the library
that is to decode it (`TImageGraphics::getEncodedSize()`), against
`TImageGraphics::getMaxDecodedPixels()`, at what its form takes to decode: four bytes a pixel
for most, seven for an RGB PNG, eight for one with alpha. The picture may take the memory
budget and decoding it 1.71 times that, less where the encoded bytes are long, so a limit of
128 MB allows about 15 megapixels of JPEG and 12.5 of PNG in full color, with alpha or without.
Bytes the library cannot state the size of are not decoded, and `TImageGraphics::decode()`
answers false. Each library is handed only the formats its `DecodedFormats` names, told by
their first bytes: JPEG, PNG, GIF and WebP for ImageMagick, each read by its own coder, and
those with BMP, GD2 and WBMP for GD. AVIF is not among them, since its container may state
another size than the picture coded in it; a subclass may name it. ImageMagick is given no
picture of more frames than one for every 4,096 pixels of that ceiling. An XMP packet in
Latin-1, UTF-16 or UTF-32 is rewritten as UTF-8 to be read, and is opened only where the budget
has room for what it grows by beside the file it lies in (`TXMP::allowsOpening()`); one that is
not reads as absent, and a scrub reports it as `XMP packet not read` and removes it whole when
asked. And the Brotli-compressed boxes of a JPEG XL file are measured within one budget for the
file, no more than `TJXL::MaxOpenedBoxes` of them.

All four are sized from one number, the memory budget, which unless one is set is half of what
PHP's `memory_limit` leaves after the 15 MiB that PHP, the framework and the library's own
classes stand in (`TImageFile::BudgetReserve`): under the stock 128M that is a file of 14.125
MiB or 28,928 parts — four bytes of the budget for a byte held and 2,048 for a part, so 7.0625
MiB of file with 14,464 parts — 7.0625 MiB inflated and some 3.7 million pixels (a 1808 by 2048
raster), and a larger limit allows more in proportion. A ceiling set under zero is refused, and
the one already set kept. A file that opens, made of every part its length left room for, was
measured at seven eighths of the budget or under, read, scrubbed and written back. A process
with no memory limit has no budget: a file may then be any length, and the other ceilings are
65,536 parts, 16 MiB and 2^28 pixels. `TImageFile::setMemoryBudget()` takes a number of bytes,
a size in PHP's own shorthand (`'256M'`, `'1G'`) or a share of the limit (`'25%'`); a ceiling
moved by its own setter keeps that value whatever the budget, until the setter is given `null`.
The ratios behind it are measured peaks, not a meter — the limit is configuration and nothing
watches memory while a file is read, so a file opens or is refused the same way whatever else
the application holds.

## Streams

Everything works with PSR-7 streams and PHP stream resources as well as strings and files —
`fromStream()` and `writeTo()` throughout, partial writes honoured.

```php
$jpeg = TJPEG::fromStream(new TBinaryStream(TStream::fromFile('in.jpg')));
$jpeg->getEXIF()?->setValueByName('Artist', 'A. Photographer');
$jpeg->writeTo(fopen('out.jpg', 'wb'));                 // resource out
$exif = TEXIF::fromStream(new TLimitStream($file, $len, $off));   // windowed parse
```

`fromFile()` takes the path of a file — plain, `file://` or `file://localhost/` — and opens
no stream wrapper: `php://`, `data:`, `phar://`, `http://`, `compress.zlib://` and the rest are
refused with `TIOException`, since a name that comes from elsewhere would otherwise read
whatever the wrapper reaches. Open such a stream yourself and hand it to `fromStream()`. A
stream that has nothing to give for the moment is not taken to have ended: an empty read is
the end only where the stream says it is at its end, and sixteen in a row throw, nothing
being waited on. A file opened with `fromStreamLazy()` still reads its picture data from its
source, so `streamTo()` refuses that source as its target.

A lazy reader (`fromStreamLazy()`) reads by offsets and needs a source that seeks. It
measures the source by seeking to its end, and one that refuses that seek and still seeks
from its start — a window over part of a longer stream, which PSR-7 allows — is asked its
size instead (`TImageFile::sourceEnd()`); the framework's `TLimitStream` seeks to the end of
its own window. A source that says it seeks and cannot be rewound, a stream or a resource,
is refused with `TIOException` and never read from where it stands. Neither answer is taken
on its word: the last byte before the end must be there and none at it, two reads of a byte.
The size is taken where the position does not hold, and a source that ends at neither is
refused with `TIOException` rather than read with an end it does not have; `fromStream()`
reads such a source to wherever its bytes stop.

Very large TIFFs get a lazy scan: `TEXIF::scanFile()` seeks through the header, IFD chains and
thumbnail without ever reading the pixel data, so the metadata of a multi-gigabyte scan loads
in kilobytes. Of a file that could be read whole it reads what a whole read reads, warning for
warning; of a longer one it leaves out, with a warning, a value that would pass the file
ceiling, and it throws for a thumbnail longer than that ceiling.
A TIFF opened with `TTIFF::fromStreamLazy()` is a file to be written again, and is read
otherwise: a value that would pass the ceiling is left in the source as the strips are,
written from there and read whole only when it is asked for — a carrier that long reads as
absent and is reported as unread — and a read that fails inside the source throws rather
than being taken for the end of the data.

```php
$exif = TEXIF::scanFile('500MB-scan.tif');   // seeks; never loads the pixels
$exif->getMake();
$exif->getThumbnail();
```

### Several files at once in one process

Files may be gone through in turns, each in a PHP fiber of its own: a scrub that waits for its
stream keeps what it needs to undo itself apart from the others', and one that is refused
undoes only its own changes. A server whose coroutines are not PHP fibers says which is
running, with an object that stays the same for as long as the coroutine does:

```php
TImageFile::setContextResolver(fn (): ?object => $server->currentCoroutineContext());
```

One object is still used by one fiber at a time. The ceilings above are the process's, and each
file gone through may use all of them: where several are open at once, set a smaller
`TImageFile::setMemoryBudget()`.

## Requirements

| Requirement | Scope | Purpose |
|---|---|---|
| PHP 8.2 or higher | required | The language floor, which is the PRADO framework's own |
| PRADO Framework `^4.4` | required | `TComponent`/`TMap`, the `TStream` IO layer (`TLimitStream`, `TResourceType`, the stream filters), the character set designations of `TEscCharsetConverter` (commit `722ddcd2` or later), and `Prado\IO\Compression\ICompressor` |
| `ext-gd` | suggested | Thumbnail/caption conversion as `\GdImage` (the preferred `TImageGraphics` library); generates the unit-test fixtures |
| `ext-imagick` | suggested | Thumbnail/caption conversion as `\Imagick` (the alternate `TImageGraphics` library) |
| `ext-intl` | required by the framework | Formats every exception's message: without it a `TException` is itself an `\Error` (`MessageFormatter` not found). Composer refuses an install without it; a tree copied whole to a host that lacks it reaches this |
| `ext-dom` | suggested | The DOM behind `TXMP`; the framework requires it already |
| `ext-simplexml` | suggested | Reads an XMP element's own namespace declarations in linear time; without it `TXMP` reads the namespace axis, with the same result |
| `ext-zlib` | suggested | Deflate for the compressed PNG chunks (`iCCP`, `zTXt`, compressed `iTXt`) |
| `ext-brotli` | suggested | Opens the Brotli-compressed (`brob`) metadata boxes of a JPEG XL container |
| `ext-iconv` | suggested | Charset conversion of IPTC text, the EXIF `UserComment`, and Photoshop Unicode strings |

Nothing fails as an undefined function when a suggested extension is missing. Without
`ext-zlib` a compressed PNG chunk reads as absent and writing one throws; without `ext-iconv`
text that needs converting is read unconverted (or empty, for UTF-16) and encoding a
`UNICODE` or `JIS` comment throws. A comment the named character code cannot hold whole is
refused (`TInvalidDataValueException`), never written short. IPTC text read where it could
not be converted is written back as the bytes it was read in, under the declaration it had;
a write that would put text the declared set is not shown to hold beside it throws. Without `ext-brotli` a compressed JPEG XL box reads as
absent, `getHasBrotliCarrier()` says it is there, and a scrub reports it as an unread carrier,
with the reason, and removes it whole when asked.

A few calls into PHP are made with their warning silenced (`@`), where the warning is the only
way the function reports a failure the library answers for itself: a conversion iconv
refuses, a stream zlib cannot inflate, a picture whose header does not read, a file that
cannot be opened or renamed. An application's error handler has to honour that the way PHP
documents, by checking `error_reporting()` before it acts, as PRADO's does. A handler that turns every
warning into an exception regardless makes those calls throw where the library would have
read the value as absent, and is not supported.

## Installation

```sh
composer require belisoful/prado-image
```

Until PRADO 4.4 is tagged, the project doing the installing needs two things in its own
`composer.json` first, because Composer reads both settings from the root package only and
ignores them in a dependency:

```json
{
    "repositories": [
        { "type": "composer", "url": "https://asset-packagist.org" }
    ],
    "minimum-stability": "dev",
    "prefer-stable": true
}
```

- **The asset-packagist repository** is where the framework's `bower-asset/*` and
  `npm-asset/*` requirements resolve. A PRADO application has it already.
- **Dev stability** lets `pradosoft/prado ^4.4` resolve to the framework's `dev-master`
  branch alias, the only place 4.4 exists today; `prefer-stable` keeps every other package on
  its tagged releases. Requiring `"pradosoft/prado": "^4.4@dev"` in the root does the same
  for that one package.

## What it provides

| Class | Role |
|---|---|
| `TImageFile` | The abstract reader base: `fromString()`/`fromStream()`/`fromFile()` factories, `getWidth()`/`getHeight()`/`getFormat()`, IPTC and ICC profile accessors, and `toBinary()`/`toStream()`/`save()` composition |
| `TJPEG` | The JFIF/EXIF JPEG reader/writer: keeps every segment in order, parses JFIF/JFXX, Photoshop IPTC, and the ICC profile into editable objects, preserves the scan verbatim on metadata edits and swaps it on `setImage()`, keeping what follows the first image and its Multi-Picture index true; protected hooks let a subclass ingest additional markers (e.g. APP1 EXIF/XMP) |
| `TPNG` | The PNG chunk reader/writer: `IHDR` dimensions, order-maintaining chunk mutators, read-write `iCCP` ICC / `eXIf` EXIF / `iTXt` XMP / 8BIM IRB (and its IPTC), raster `getImage()`/`setImage()`, and animated PNG (`getApngFrames()`/`setApngFrames()`/`fromApngImages()`) |
| `TAPNGFrame` | One authored APNG frame: geometry (size, canvas offset), delay, disposal and blend operations, and the frame image data |
| `TWebP` | The WebP reader/writer: a RIFF container with dimensions from `VP8`/`VP8L`/`VP8X`, read-write `ICCP`/`EXIF`/`XMP ` chunks with their `VP8X` flags, and raster `getImage()`/`setImage()` |
| `TRIFF` | The generic RIFF container walker (WAV, AVI, WebP): form type plus chunk id/size/offset/payload, with `setChunk()`/`addChunk()`/`prependChunk()`/`insertChunk()`/`setChunkInOrder()`/`removeChunk()` |
| `TRIFFList` | A RIFF `LIST` chunk, which is a chunk to whatever holds it and a chunk collection in its own right; nested lists parse on demand and recompose from their children |
| `TAVI` | The AVI metadata reader/writer: `LIST INFO` tags (`getInfo()`/`setInfoValue()`), XMP in `_PMX`, the `IDIT` timestamp, frame count and rate from `avih`, and a lazy read that streams past the media; no write ever moves `LIST movi` |
| `TBMFF` | The ISO base media reader/writer for HEIF, AVIF, MP4 and QuickTime (`getBrand()`): Exif and XMP as `meta` items or the Adobe `uuid` box, the ICC profile as a `colr` item property, items by type (`getItems()`/`addItem()`/`setItemData()`), and movie user data in both conventions (`getUserDataValue()`/`setUserDataValue()`); no write moves anything an offset addresses; `fromStreamLazy()` leaves the media data in its source, reads an item from there when it is asked for and holds only the runs a write changed |
| `TBMFFBox` / `TBMFFFileBox` / `TBMFFItem` | The shared ISO box grammar (32-bit, 64-bit and run-to-the-end sizes, `uuid` types, depth-capped nesting), the file-level box that knows `meta` is a FullBox, and one `meta` item joining its `iinf` description to its `iloc` location; a payload can be left in its source (`deferred()`, `readPayload()`, `patchPayload()`, `toPieces()`) |
| `TJXL` / `TJXLSizeHeader` | The JPEG XL metadata reader/writer: `Exif`, `xml ` (XMP) and `jumb` boxes, the codestream assembled from `jxlc` or the `jxlp` parts, a bare codestream promoted to a container on the first write, and the pixel dimensions decoded from the codestream's bit-packed `SizeHeader`; `fromStreamLazy()` leaves the codestream in its source, a bare one too, promoted or not |
| `TGIF` | The GIF87a/GIF89a reader/writer: logical screen descriptor, global color table, the ordered frame and extension stream, loop count, comments, read-write XMP (`XMP DataXMP`) and ICC (`ICCRGBG1012`), raster `getImage()`/`setImage()`, and byte-faithful composition |
| `TGIFFrame` | One authored GIF frame: sub-rectangle, interlace, local color table, LZW pixel indexes, and the graphic control fields (delay, disposal, user input, transparency) |
| `TGIFExtension` | One GIF extension block, with its sub-block framing and application identity preserved verbatim, and the raw-payload mode (magic trailer) the XMP packet needs, used only where a reader's walk of the sub-blocks ends on that trailer |
| `TImageChunk` | One chunk of a chunked container (PNG or RIFF): type, size, offset, data |
| `TPhotoshop8BIM` | The Photoshop `8BIM` image-resource codec wrapping IPTC in a JPEG APP13 segment: `iptcDecode()`/`iptcEncode()` |
| `TIPTC` | The IPTC IIM 4.1 record set as a `TMap`: array access by tag name or `record#dataset` id, per-dataset validation and coercion, `parse()`/`toBinary()`, the `hasIPTC()`/`hasEXIF()`/`hasXMP()`/`hasICCProfile()` common-metadata accessors (with get/set), and GD conversion of the 1-bit `RasterizedCaption` dataset |
| `TIPTCTags` / `TIPTCRecords` | The IIM dataset identifiers (Envelope, Application, NewsPhoto, object-data records) and record-number enumerations |
| `TJFIF` | The JPEG APP0 JFIF data: version, pixel density and units, and an optional RGB thumbnail (≤ 255x255); one a file cut shorter than its dimensions is written back as read and decodes as none |
| `TJFXX` | The JPEG APP0 JFXX thumbnail extension: JPEG, palette, or RGB encodings, with GD/Imagick conversion both ways |
| `TJFIFFormat` | The JFIF/JFXX embedding-mode enumeration (including the pick-the-most-compact `JFXXEfficiency`) |
| `TTIFF` | The TIFF image file, read-write: dimensions, full EXIF metadata, IPTC, ICC profile, XMP (tag 700) and the Photoshop IRB, lossless metadata rewriting, raster decode/encode (`getImage()`/`setImage()`/`fromImage()`) across none/LZW/PackBits/CCITT compressions, and the private-space stream views (`getReservedSpaces()`/`toReservedSpaceStream()`/`toFreeSpaceStream()`) |
| `TCCITTFaxCompressor` | The CCITT bilevel fax codec, encode and decode: Modified Huffman, Group 3 (1D and 2D), Group 4 |
| `TTIFFRaster` | The TIFF raster decoder behind `TTIFF::getImage()`: strips and tiles, chunky and planar, either byte order and fill order, unsigned, signed and floating-point samples of 1 to 64 bits with either predictor, and the bilevel/grayscale/palette/RGB/CMYK/YCbCr/L\*a\*b\* photometrics (YCbCr subsampled at the factors TIFF 6.0 defines, 1, 2 and 4), normalized to 8-bit RGB |
| `TTIFFDocument` / `TTIFFIfd` / `TTIFFTag` / `TTIFFDataType` | The TIFF 6.0 engine: tolerant parsing (warnings, not failures), offset-recomputing composition with pinned value areas, and all twelve data types with the IFD type TIFF/EP adds |
| `IPrivacyScrubbable` | The privacy contract on every metadata carrier and every image container: `clearPrivateData(int $types = TPrivacyCategory::All): int` removes by category, and `getUnreadData()` reports what a scrub by category could not look inside |
| `IConformable` / `TConformanceCategory` | The conformance contract: `validate()` reports where metadata departs from its specification, `conform()` corrects it by category, on every metadata carrier and every image container |
| `TPrivacyCategory` | The identifying-information categories `clearPrivateData()` removes, one bit each (Location, Author, Description, CameraModel, SerialNumber, Timestamp, Software, MakerNote, Thumbnail, Interoperability, ContentCredentials), the three kinds of data the library does not read (TrailingData, UnreadCarrier, UnknownBlock; together `Unread`), the `Identity`/`Provenance` presets and `All` (-1); its docblock tabulates what each flag removes in each carrier |
| `TEXIF` | The EXIF model: named IFDs, tag access by name (`getValueByName('FNumber')`), interpreted text (`getTextByName`), the IFD1 thumbnail, the embedded IPTC/XMP/IRB/PIM/makernote bridges, the private-space stream views that protect the maker notes on write, and `clearPrivateData()` for privacy scrubbing by category |
| `TEXIFTags` | The EXIF-family tag knowledge base: TIFF/EXIF/GPS/Interoperability/Kodak groups with names, lookups, units, and special decoders |
| `TMakernote` (+ `TCanonMakernote`, `TKonicaMinoltaMakernote`) | The camera-makernote decoder, driven by the maker facts in `TMakernoteTags::Headers`, with a registerable per-maker class map |
| `TXMP` | The DOM-backed XMP packet: the full value grammar (arrays, nested and array-of structures, qualifiers, language alternatives), path expressions, enumeration, date/boolean helpers, the standard prefix registry, and xpacket serialization options |
| `TXMPSchemas` | The XMP schema registry: each standard property's declared form (LangAlt, Bag, Seq, Alt, Struct, Simple) across dc, xmp, xmpRights, xmpMM, xmpBJ, xmpTPg, xmpDM, photoshop, IPTC Core/Extension, PLUS, tiff, and exif — used to pick the right form on write and to `validate()` on read |
| `TPhotoshopIRB` / `TPhotoshopResource` | The Photoshop 8BIM resource set with per-resource typed decoders and APP13 chunking |
| `TFileInfo` | The Photoshop File Info emulation: the 22 synchronized fields across EXIF + XMP + IRB/IPTC |
| `TJUMBFBox` / `TJUMBFDescription` | The JUMBF box model (ISO/IEC 19566-5): superboxes, description boxes with the reserved content-type UUIDs, and the `xml()`/`json()`/`exifAnnotation()` builders; carried by `TJPEG::getJumbfBoxes()`/`setJumbfBoxes()` as APP11 |
| `TEXIFAudio` | The Exif WAVE audio file: the `exif` LIST attribute chunks, XMP in `_PMX`, `fmt `/duration accessors, privacy scrubbing (`clearPrivateData()`/`getUnreadData()`) with the broadcast extension, cart, iXML, aXML, ID3 (v2.2 to 2.4, and v1) and cue-point labels cleaned by category (`TWAVEMetadata`), the pictures attached to an ID3 tag cleaned as the images they are, and lossless rewriting of the audio |
| `TPIM` | The Print Image Matching block codec (byte-order aware, Panasonic quirk handled) |
| `TPictureInfo` | The legacy APP12 picture-info text with vendor signatures and `Key=Value` field parsing |
| `TImageGraphics` | The graphics-library seam: routes RGB24 and CMYK export/import, decode, JPEG/PNG/WebP encode, ICC profile read/attach/transform, resample, black-and-white reduction, and palette quantization to the backend of the image's own library (or of the requested mode), with a settable default, a `supports()` capability query, `getCapableLibrary()`, and the pixel ceiling the raster decoders honour (`getMaxPixels()`/`setMaxPixels()`) |
| `TICCProfile` | The editable ICC profile: every header field readable and writable, the profile-id digest, the tag table with typed reads and writes (text/`mluc` localized text, `XYZ `, `curv`/`para` curves, `sf32` arrays, colorant matrix, tone curves), tag removal and aliasing, and offset-recomputing composition |
| `TICCTransform` | The pure-PHP color transform between two matrix/TRC profiles, giving GD a color-managed conversion it has no API for |
| `IImageGraphicsLibrary` | The contract one graphics library implements: the raster operations, `getEncodedSize()` (the size a picture states, asked before it is decoded), `encode()` (JPEG/PNG/WebP), the ICC profile pair, and `supports()` for the capability differences between backends |
| `TImageGraphicsGD` / `TImageGraphicsImagick` | The GD and ImageMagick implementations, each operating only on its own image type |
| `TImageGraphicsMode` | The graphics-library enumeration (`GD`, `Imagick`) |
| `TLZWCompressor` / `TGIFLZWCompressor` | TIFF-flavor and GIF-flavor LZW codecs, implementing the framework's `Prado\IO\Compression\ICompressor` |
| `TPackBitsCompressor` | The TIFF/Macintosh PackBits run-length codec |
| `THorizontalPredictor` | The TIFF horizontal-predictor transform that improves LZW/deflate ratios |
| `TLZWEncoder` / `TLZWDecoder`, `TPackBitsEncoder` / `TPackBitsDecoder`, `THorizontalPredictorEncoder` / `THorizontalPredictorDecoder` (on `THorizontalPredictorCodec`) | The incremental engines behind those codecs: feed bytes in pieces, as `deflate_add()` and `inflate_add()` take them |
| `TLZWFilter` / `TPackBitsFilter` / `THorizontalPredictorFilter` | The streaming `TStreamCodecFilter` counterparts of the codecs |

The `image_*`/`iptc_*`/`jfif_*`/`gif_*` error codes and the Prado3 short class names are registered by Composer from `composer.json` `extra.prado` (`config/errorMessages.txt`, `config/classMap.json`).

## Usage

### Reading dimensions and metadata

```php
use Prado\IO\Image\TJPEG;
use Prado\IO\Image\TPNG;
use Prado\IO\Image\TWebP;

$jpeg = TJPEG::fromFile('photo.jpg');           // or fromString() / fromStream()
[$w, $h] = [$jpeg->getWidth(), $jpeg->getHeight()];

$png  = TPNG::fromFile('image.png');
$icc  = $png->getICCProfile();                  // null when absent

$webp = TWebP::fromFile('image.webp');          // VP8 / VP8L / VP8X all supported
```

### Editing IPTC and saving without re-encoding

```php
use Prado\IO\Image\TJPEG;
use Prado\IO\Image\Meta\TIPTC;
use Prado\IO\Image\Meta\TIPTCTags;

$jpeg = TJPEG::fromFile('photo.jpg');

$iptc = $jpeg->getIPTC() ?? new TIPTC();
$iptc[TIPTCTags::CaptionAbstract] = 'Edited caption';
$iptc['Keywords'] = ['prado', 'image', 'metadata'];   // repeatable dataset
$jpeg->setIPTC($iptc);

$jpeg->save('photo-out.jpg');    // image data unchanged, metadata rewritten
```

A value is checked as it is set, before anything changes: a dataset IIM does not define, a
list for a dataset of one value, a value that is neither text nor a number and a number its
field cannot hold are refused with `TInvalidDataValueException`.

### JFIF density and thumbnails

```php
$jfif = $jpeg->getJFIF();
[$jfif->getXDensity(), $jfif->getYDensity(), $jfif->getUnits()];
$jfif->setImage($gdThumbnail);   // embed an RGB thumbnail (<= 255x255)

// JFXX is the APP0 thumbnail extension, with JPEG, palette, or RGB encodings.
$jfxx = $jpeg->getJFXX() ?? new TJFXX();
$jfxx->setImage($gdThumbnail, TJFXX::JPEG_THUMB);   // or PALETTE_THUMB / COLOR_THUMB / EFFICIENCY_THUMB
$thumb = $jfxx->getImage();                          // back to a \GdImage or \Imagick
$jpeg->setJFXX($jfxx);
```

### EXIF: read, interpret, edit, rewrite

```php
use Prado\IO\Image\TJPEG;

$jpeg = TJPEG::fromFile('photo.jpg');
$exif = $jpeg->getEXIF();

$exif->getMake();                          // 'Canon'
$exif->getValueByName('FNumber');          // [[71, 10]]
$exif->getTextByName('FNumber');           // '7.1'
$exif->getTextByName('ExposureTime');      // '1/125 seconds'
$exif->getTextByName('GPSLatitude');       // '34° 3' 30"'
$thumb = $exif->getThumbnail();            // IFD1 JPEG bytes

$note = $exif->getMakernote();             // detected via the maker registry
$note?->getValues();                       // name => interpreted text
$note?->getThumbnail();                    // Casio/Olympus/Minolta embedded thumbnail

$exif->setValueByName('Artist', 'A. Photographer');
$jpeg->save('photo-out.jpg');              // rewritten; makernote pinned at its offset
```

GPS travels as decimal degrees, metres, and UTC instants — the helpers read and write
the reference-letter and degrees/minutes/seconds tag pairs (seeding the mandatory
`GPSVersionID` on first write):

```php
$exif->getLatitude();                      // -33.86882  (S negative, W negative)
$exif->setLatitude(60.392990);
$exif->setLongitude(5.324383);
$exif->setAltitude(-42.25);                // below sea level
$exif->setGpsTimestamp(new DateTimeImmutable('now'));   // stored as UTC
```

TIFF files read through the same model — `TTIFF::fromFile('scan.tif')->getEXIF()` — and the Kodak APP3 `Meta` block through `$jpeg->getMeta()`.

### Saving

`save()` writes the new bytes to a temporary file beside the target and renames it over, so
the file holds the old content or the new and never part of one; whatever stops that throws
`TIOException` and leaves the original as it was. A few things follow from doing it that way:

- The new file takes the old one's permission bits, before any byte is written to it — not
  the set-user-id, set-group-id and sticky bits. Until then it is private to its owner, from
  the moment it is made, and one the system makes in another directory is refused. Its owner,
  access-control list and hard links do not carry over, since it is a new file.
- A path that names a stream wrapper other than `file://` — `compress.zlib://`, `php://`,
  `ftp://` and the rest — is refused with `TIOException` before anything is written:
  a wrapper has no file to write beside and rename over. Open the stream yourself and hand
  it to `writeTo()`. A target that exists and is not a regular file, a device or a pipe, is
  written directly, there being no file to replace.
- A path whose scheme PHP has no stream wrapper for is a relative file name, as PHP reads it.
- A file that does not allow writing is not replaced. A rename would do it with the leave of
  the directory alone, so `save()` asks the file, and throws.
- Nothing is flushed to the disk before the rename. A power failure just after a save can
  still lose it.
- A symbolic link is followed to the file it names, whether or not that file exists yet. In
  a directory other people can write to, check `is_link()` before saving.
- The exception messages name the path as it was given. An application that shows messages
  to its users should log these and show its own.

To write somewhere else, or over a file in place, hand `writeTo()` a stream you opened.

A file that was only read is, as a rule, saved as the bytes it was read from. A TIFF file is
not: it is laid out afresh on each write, in this library's arrangement of the same content,
because telling that nothing changed means reading the bytes a second time and holding the
file once more while it is written. Ask for it where that is
worth the memory (measured: 4.1 times the file's length at the peak of a write, against 3.1):

```php
$tiff = TTIFF::fromFile('scan.tif');
$tiff->setWriteAsRead(true);                 // an unchanged file is written as it was read
$tiff->clearPrivateData(TPrivacyCategory::Location);
$tiff->getIsAsRead();                        // true when there was no location to remove
$tiff->save('scan.tif');                     // then these are the bytes that were read
```

A file with any change in it is written as always, and so is one opened with
`fromStreamLazy()`, whose bytes are not held.

One TIFF file is read and not written: a file whose strip or tile offsets have no byte counts,
or a different number of them. Nothing says where one block ends, so the blocks are not held,
and a fresh layout would leave the field pointing at where they used to be. `toBinary()`,
`save()` and `getIsAsRead()` throw `TIOException` until the caller has decided:

```php
$document = $tiff->getEXIF()->getTiff();
$document->getUnplacedBlocks();              // [[directory, tag id, what is wrong with it], …]
$document->removeUnplacedBlocks();           // write the file without those blocks
```

In an Exif block inside another format such a field is left out of a fresh layout, and a block
that was only read is still written as it was read. A strip or tile that runs past the end of
the file is what the file holds of it, with a warning.
A layout past 4 GiB, which four-byte offsets cannot address, is refused before anything is
written. A file read in one byte order is written in it, since its text, its maker notes and
its IPTC set are in that order: `TTIFFDocument::setIsBigEndian()` of the other throws
`TInvalidOperationException`.

### Privacy: clearing identifying information

A photo leaving a user's control carries where, when, by whom, and with what it was
taken — and it says so in several places at once: EXIF, XMP, IPTC, the Photoshop IRB,
and format-specific fields such as the JPEG comment or PNG text chunks. Every carrier
and every container implements `IPrivacyScrubbable`, so `clearPrivateData()` removes
that by category — every category by default — while leaving the fields that describe
the picture (exposure, colour, dimensions), and the result is still a well-formed,
useful photo.

```php
use Prado\IO\Image\TPrivacyCategory;

// One call on the container reaches every metadata block it holds.
$jpeg = TJPEG::fromFile('photo.jpg');
$removed = $jpeg->clearPrivateData();                                // everything: the safe default
$jpeg->save('photo-shareable.jpg');

$png->clearPrivateData(TPrivacyCategory::Location);                  // GPS in EXIF and XMP, IPTC place names
$tiff->clearPrivateData(TPrivacyCategory::All & ~TPrivacyCategory::CameraModel);   // keep make/model
$webp->clearPrivateData(TPrivacyCategory::Identity | TPrivacyCategory::Location);  // people + place
$gif->clearPrivateData(TPrivacyCategory::Provenance);                // where, when, and with what software

// Or scrub a single carrier when that is what you hold.
$exif = $jpeg->getEXIF();
$exif->clearPrivateData(TPrivacyCategory::MakerNote | TPrivacyCategory::Thumbnail);
$jpeg->setEXIF($exif);
```

`setEXIF()` with a TIFF file's EXIF stores a copy: change it before you set it, or through
`$jpeg->getEXIF()`.

The categories are one bit each: `Location` (the GPS IFD, XMP GPS and place names, IPTC
city/state/country), `Author` (artist, copyright, credit, contact, `xmpRights`, IRB URLs),
`Description` (titles, captions, keywords, comments, JPEG/GIF comments, PNG text),
`CameraModel`, `SerialNumber` (body/lens serials, XMP document/instance ids, IPTC job and
document ids), `Timestamp`, `Software`, `MakerNote` (a proprietary blob that routinely
embeds serials and owner names), `Thumbnail` (a copy of the image that survives cropping
— a classic redaction leak: IFD1, XMP thumbnails, IRB and IPTC previews, JFIF/JFXX, an image a
Multi-Picture index calls a preview of the first), and
`Interoperability`, and `ContentCredentials` (a C2PA manifest: the JUMBF boxes of a JPEG or a
JPEG XL file, the `jumb` and `c2pa` items of a HEIF); `Identity` and `Provenance` are presets,
and `All` is `-1`. The return
value is the number of items removed, and a second call removes nothing. A PNG text chunk
goes with `Description`, and with the category its keyword names as well (an author, a time,
a camera, a place, the software); a PNG's `tIME` chunk goes with `Timestamp`. IIM makes the
IPTC envelope's sender, date and number mandatory, so the scrub replaces an existing envelope
date and service identifier with fixed synthetic sentinels (`TIPTC::ScrubbedDate`,
`TIPTC::ScrubbedServiceIdentifier`) and re-derives an existing number from what the envelope
then holds, instead of letting the next write stamp today's date back in. It writes no
dataset the set did not hold.

Everything the library reads is one of three things to a scrub. It describes the picture, and
is kept: an exposure time, a color space, an orientation. It is removed by its category,
from wherever it lies. Or its purpose is not known — an Exif tag no specification lists, a
property of a namespace nobody has vouched for, a resource of an application's own — and it
is reported by `getUnreadData()` as an unknown block and removed by a scrub of everything.
So `clearPrivateData()` with no argument leaves nothing in the file the library cannot
account for; name the categories to keep what it does not know. What is left by design is
listed at [the end of this section](#what-a-scrub-leaves), the description and copyright
inside an ICC profile, which software tells profiles apart by, among it.

What is kept is held to its definition. A field kept because it describes the picture is kept
for what it is defined to hold: an Exif field stored in a type, at a length or in a layout its
tag does not have (text where it takes a number;
`fields holding other than they are defined to`), an XMP property holding more than its
definition has a place for, a Photoshop resource of a length or form its number does not have,
a PNG chunk of a length its type does not have in this picture or that this picture has no use
for (removed whole, since a decoder passes over such a chunk and, cut, it would apply), the
frames of an animated PNG that no decoder plays, a JPEG segment longer than its definition or a
table the picture does not use (a table no scan selects or takes up among them, and a restart
interval defined again before a scan uses it; a JPEG whose table use cannot be told — lossless,
hierarchical, of several frames or none before its scan — is not judged), image data after the
end of a GIF frame or a PNG's compressed stream, the colors of a GIF's table or a PNG's palette
that no pixel uses (`colors no pixel uses`, zeroed where they lie), what a TIFF strip or tile
holds after its picture data, in uncompressed, LZW, PackBits, Deflate, fax-coded and JPEG data
(`bytes after the image data`), and the application segments and comments of a JPEG-coded strip
or tile (`JPEG segments in image data`), what a tile that is not compressed holds past the edge
of the picture (`bytes of tiles outside the picture`), what lies between fax-coded rows
(`bytes between fax-coded rows`), a JPEG header that ends before what it states and that the
picture is read without (`headers cut short`), the bytes of a color profile's chunk, segment or
extension past where the profile ends, a tag of a color profile that the profile specification
does not define, in a type or at a length its signature does not take, and the bytes no tag
holds (`ICC profile data of unknown purpose`: they are removed from the profile, which stays),
an alpha plane of a WebP that is not compressed and holds more than its one byte a pixel, what
its `VP8X` and `ANIM` chunks hold past their ten and six bytes, a pad byte of a RIFF file that
is not zero (`pad bytes that are not zeros`), a key of a movie kept for the number it says that
holds anything else, an item property of a HEIF longer than its form, and what a
Brotli-compressed box of a JPEG XL file holds after the end of its stream — each is reported as
an unknown block, and a scrub of everything cuts it back to what the picture uses.

A field of an XMP structure is removed by its own category wherever it lies: the software
agent of a history event goes with `Software` and its time with `Timestamp`, whatever the
property that holds the event goes with.

#### What a scrub cannot read

A category names a kind of fact, and is removed from everything the library reads. Some of
a file it does not read, and there it cannot tell a location from an exposure time: it can
only remove the whole. Three more flags name those, and `All` includes them, so the default
call leaves nothing in the file unexamined but what [the end of this section](#what-a-scrub-leaves) names:

| Flag | What it is | For example |
|---|---|---|
| `TrailingData` | What follows the end of the picture, where a decoder of it does not look | A motion photo's video, the images of a Multi-Picture JPEG whose index does not account for them, the bytes after a PNG's last chunk, a RIFF file's stated size or the last box of a HEIF, a movie or a JPEG XL file, anything appended |
| `UnreadCarrier` | A metadata carrier the library recognizes and did not read | An Exif chunk that does not parse, a Brotli-compressed JPEG XL box where `ext-brotli` is not loaded, a movie's metadata in a form that is not Apple's keyed list, the segments of a preview — an Exif, XMP or JFXX thumbnail, a Photoshop or IPTC preview — that are not its picture's (cut from it, and the preview kept) |
| `UnknownBlock` | A block whose purpose it does not know | A vendor's application segment, a private PNG chunk, an IPTC dataset with no definition |

A scrub of fewer categories leaves all of that alone — asking for `Location` does not cost a
motion photo its video — and so promises less than it seems to: the location is gone from
what the library reads, and may remain in what it does not. `getUnreadData()` says what that
is, without changing anything:

```php
$jpeg->clearPrivateData(TPrivacyCategory::Location);
foreach ($jpeg->getUnreadData() as $name => $what) {
    echo "$name: $what\n";   // Exif segments not read: 1 segment, 2114 bytes: a second copy that did not parse, or one the library does not read twice
}
$jpeg->clearPrivateData(TPrivacyCategory::Location | TPrivacyCategory::UnreadCarrier);   // the location, and every carrier that was not read
$jpeg->getUnreadData(TPrivacyCategory::TrailingData);                           // only what follows the picture
```

Removing what is unread never moves anything a file addresses by offset: in HEIF, AVIF and
movies an item's bytes are zeroed where they lie and a box becomes free space of the same
length, and in AVI the place is left as padding. If a carrier is cleaned and the container
then cannot write it back, `clearPrivateData()` throws rather than report a removal the file
does not show.

A scrub of a TIFF opened with `fromStreamLazy()` that is refused part of the way through — a
value it cleans that the file has no room to hold, a carrier it cannot write back, more
records of what it changed than the part ceiling leaves room for — puts the file back as it
was before it throws: a file is never left with some pages cleaned and the rest not.

The `AVIX` chunks a movie longer than its first RIFF chunk continues in are the movie, and
not trailing data: `TAVI::getHasMovieSegments()` says a file has them. They are kept by every
write and every scrub, and since an index addresses them by where they lie, a write that
would lengthen the first chunk ahead of them, and that no padding can hold, throws.

#### What a scrub leaves

Seven things are left by decision, and a scrub of everything does not take them:

- **The text inside an ICC profile** — its description and copyright — which software tells
  profiles apart by. Its other text goes by category, wherever the profile lies and in the
  Photoshop block's copy of it, an IPTC record set's (3:66) and a PNG's `Raw profile type
  icc` or `icm` chunk: the device's maker and model and the profiles it was made
  from with `CameraModel`, viewing and screening conditions, the measured target and the
  metadata dictionary with `Description`, the calibration date with `Timestamp`, and Apple's
  display serial with `SerialNumber` (`TICCProfile::PrivacyTags`), in the profiles a TIFF
  or an Exif block holds as fields too, in every directory. A tag the profile specification does not define, one in a type or at a
  length its signature does not take, and bytes no tag holds are of unknown purpose:
  reported as `ICC profile data of unknown purpose` and removed from the profile, which
  stays. Its header is kept as well unless you ask: the date the profile was made, the
  maker, model and media attributes of the device it describes, and the software that made
  it and the color management it asks for. `setClearProfileHeader(true)` has a scrub zero
  each of those fields by its category (`Timestamp`, `CameraModel`, `Software`;
  `TICCProfile::PrivacyHeaderFields`) in every profile it cleans, and `getProfileHeaderFields()`
  says what they hold, whatever the setting. A widely shared profile, sRGB among them, says
  the same of every file that holds it and is told apart by its header, so clearing it there
  costs the picture its colors in some software and hides nothing. The platform is always
  kept.
- **A reference a movie makes to media in another file**: a data reference (`dref`) entry that
  does not say its media is in this file. It holds a path or a URL, and it is what plays that
  track, so a scrubbed movie keeps it. A caller has the say: `TBMFF::getDataReferenceLength()`
  says how many bytes of such references a file holds, the names in a QuickTime reference movie
  (`rdrf`) and the URL of an `iods` box among them, and `TBMFF::setRemoveDataReferences(true)`
  has a scrub report them as `references to media in other files` and zero them where they lie
  as an unknown block. An entry that says its media is in this file holds nothing by
  definition, and what one holds is zeroed by a scrub of everything.
- **A `PLTE` chunk in a truecolor PNG**, which is the suggested palette the PNG specification
  defines, and is kept as it is where it holds whole colors and no more than 256 of them. The
  palette of a palette picture is judged, up to `TPNG::MaxPaletteWork`, which
  `setMaxPaletteWork()` moves; past it the colors are reported as `colors not judged` and kept.
- **Fax-coded TIFF data past what one file has measured.** Where the picture data of a
  fax-coded strip or tile ends is found by passing over its rows, which takes longer than
  any other coding does. A block is counted as its bytes and its rows together, and one
  report or scrub of a file measures `TTIFF::MaxFaxWork` of them (2^22): some seventy
  pages of text at 300 pixels an inch in under two seconds, and three seconds for the
  densest data that many bytes can hold, where that was measured. A block past it is
  reported as `image data not measured` and kept, with whatever follows its picture data;
  `TTIFF::setMaxFaxWork()` gives a file more, `PHP_INT_MAX` for any amount, or none.
  The pixels of the picture do not come into it: the rows are passed over through the
  lists of their changes of color and no picture is held.
- **GIF image data past what one file has measured.** Where the picture of a frame ends, and
  which colors it is drawn in, is found by passing over the codes of its data, and only for a
  report or scrub of unknown blocks. One such report or scrub measures `TGIF::MaxLzwWork` bytes
  of image data (2^24), four to five seconds at the worst. A frame past it is reported as
  `image data not measured` and kept, with whatever follows its picture, and the colors of its
  table are taken to be in use; `TGIF::setMaxLzwWork()` gives a file more, `PHP_INT_MAX` for
  any amount.
- **What an AVI stream holds for its codec**: a `strd` chunk, and whatever its format chunk
  (`strf`) holds after the format's own header — a bitmap header with its masks and palette, or
  a wave format with what it adds — which is the codec's to define. Nothing here reads either
  and some codecs cannot play the stream without them, so a scrubbed movie keeps both. A caller
  has the say: `TAVI::getStreamDataLength()` says how much a file holds, and
  `TAVI::setRemoveStreamData(true)` has a scrub report it and remove it as an unknown block,
  the `strf` chunk's part zeroed where it lies, a palette among it staying where it has the
  form of one. Stream data that begins as a camera's does (Fujifilm's, Casio's, Samsung's) is
  not the codec's and goes with the maker notes.
- **AVI media of a stream the header does not list.** A chunk of the media is named for its
  stream, and the header has a list for every stream. Where a chunk is named for a stream with
  no list, and the count of streams in the main header or an index says the movie has that
  stream, the header and the media disagree and nothing here can tell which is right: a scrub
  keeps the chunks, `getUnreadData()` reports them as
  `media of streams the header does not list`, `TAVI::getUnlistedMediaLength()` says how
  much there is, and `TAVI::setRemoveUnlistedMedia(true)` has a scrub remove them as
  unknown blocks. A caller that must have nothing unexamined in a scrubbed movie sets it. A
  chunk named for a stream that nothing in the file names is removed without being asked.

What a scrub does not reach, and `getUnreadData()` does not report:

- bytes of a media data box that nothing names in a file that **holds a movie** (a `moof`
  box, or a `moov` box holding a track or an item location table): the movie's
  own tables address that box too, and they are not read, so nothing is said of it. In a
  still, where the item location table is every reference there is, such bytes are reported
  as `media data no item names` and zeroed as an unknown block;
- the pictures a HEIF **thumbnail is made of**, where it is not one coded image but is derived
  from others. The thumbnail item itself goes, with its entry, its location, its references
  and its properties' associations, and with what refers to it alone;
- bytes no field owns in a TIFF that was **opened lazily**, which is not held to be looked
  through. They are not written either: such a file is always laid out afresh;
- bytes inside the **coded data of a JPEG scan**, before its end-of-image marker: telling them
  from the picture means decoding it, which nothing here does. A whole frame header that states
  more components than a picture has (200, say, in 600 bytes) is taken as the header it states
  to be, and what it holds is neither reported nor removed;
- the padding of a TIFF's **tiles in a compressed coding**: what such a tile holds past the
  edge of the picture is part of its coded data. Nor the up to seven bits that end a row, the
  bits after a Modified Huffman row up to its byte boundary, and the lumas of a subsampled unit
  past the edge;
- what lies inside a PNG's **compressed image stream**, which is not decoded either;
- what follows the picture inside a WebP's **`VP8 ` or `VP8L` chunk or a compressed `ALPH`
  chunk**, whose end only a decoder can tell. An alpha plane that is not compressed is held to
  its one byte a pixel, in a still and in a frame that a lossy picture follows; a frame holds
  one picture, and a plane beside a lossless one goes whole;
- the **byte that pads a chunk** of an odd length in an AVI's media (its `movi` and `rec `
  lists and its `AVIX` segments, the segments' own included) or in a frame of an animated WebP;
- in a HEIF or a movie, the contents of the scheme information and grouping boxes (`schi`,
  `grpl`), what follows the last entry of a reference box or of a list of keys, and the version
  and flag bytes of a `meta` box; what the configuration box of a coding holds, an item
  property of a known type that no item is associated with (but for the name of an auxiliary
  picture, which goes), and the samples of a track that is kept — pictures, sound and timecode;
  positions a movie writes as subtitles, which go with `Description` and not with `Location`;
  the compatible brands of the `ftyp` box of a HEIF, a movie or a JPEG XL file, which are
  four-character codes a reader chooses by and are held to no list; in a JPEG XL file, what a
  Brotli stream holds that it does not open to, and bytes after the end of the codestream,
  inside its box, in its last part or appended to a bare codestream, since only decoding tells
  where it ends;
- what the **boxes a movie is played by** hold in their proper form, such as a palette, a
  clipping rectangle, partial sync samples, or up to 4,096 bytes of sample groups; data that
  follows a picture whose extent states no length, in the same box, since the picture runs to
  the end of it; and metadata of a HEIF's JPEG item that lies in the bytes of a picture stored
  inside it, which the scrub reports and the file read again cannot. An item property of no
  known type that an item marks essential is kept, since a reader cannot show that item without
  it.

Image data that cannot be measured to its end is the case that is reported, as
`image data not measured`, and kept: a PNG's with a stream that has no end or more than a
gibibyte of picture; and the strips or tiles of a TIFF in the older JPEG coding (6) that are
not whole JPEG streams or in a coding with no decoder here, of a raster not modelled, fax-coded
ones that do not decode to their rows or are past what one file has measured
(`setMaxFaxWork()`), and compressed ones a lazy read left in the source that are longer than
the file ceiling, the others being read one at a time to be measured; and the frames of a GIF
past what one file has measured (`setMaxLzwWork()`), or holding a code that stands for nothing
and not saying where their picture ends. The colors of a table used by a frame that is measured
but ends before its last pixel, or holds such a code, are reported as `colors not judged` and
kept. TIFF pictures of a depth other than 1, those with tables or headers cut short and
subsampled YCbCr outside JPEG are kept and reported the same way, and so is a JPEG file's
header that ends before what it states where the picture may hang on it. A movie track whose
samples the tables do not locate — in fragments, in another file, or behind a table cut short —
is kept whole the same way and reported as `tracks whose samples are not located`. So is the
sound of an Exif WAVE file kept in a wave list (`LIST wavl`) that a lazy read left in its
source (`TRIFF::fromStreamLazy()`), reported as `sound not looked into`: what it holds besides
the sound is not looked for. So is the ICC profile of a JPEG XL codestream, reported as
`ICC profile in the codestream`, an unread carrier: it is coded with the picture and cannot be
taken out without encoding the picture again. So is a gain map (`jhgm`), reported as
`gain map not read` with the parts it holds, and kept unless `setRemoveGainMap(true)` asks for
it. How many bytes its numbers take is not checked. So are the boxes of a movie or a HEIF that
are not looked into, reported as `boxes that are not looked into`: a compressed movie header, a
`mini` image box, `imda` data no item names, `kmat`, a `crgn` with rows, a `senc` that does not
read, the data of a protection system, unknown boxes in `trgr`, `tapt` and `gmhd`, and lists of
samples (`csgp`, and `sdtp` in fragments) of more than 4,096 bytes in one file. The data a
second movie box, or a `meta` box of items in a movie, locates stays where the tables do not
say where all of it lies: the box goes, and the data is reported as
`data of boxes not read that is not located`. An item of a HEIF stored in more extents than the
part ceiling leaves room for is reported as `items whose extents are past the part ceiling`, an
unread carrier; a scrub of those takes it out of a still whose other items are all located, and
otherwise refuses with `TIOException` before anything is changed. A HEIF whose JPEG items lie
after the last box and share bytes with another picture cannot be scrubbed: the call throws,
and the file is as it was.

Bytes of a TIFF file or an Exif block that no directory, value, strip or tile accounts for —
what a vendor's private pointer leads to, or what an editor left when it removed a field by
unlinking it — are reported as `bytes no field owns`. Nothing says what they are, so a write
that lays the fields out afresh does not carry them: that is every write of a TIFF file but
one asked to be `setWriteAsRead()`, and a write of an Exif block that was changed. A scrub of
unknown blocks counts them and has the block laid out afresh, so they go.

### Checking and correcting metadata

A file that is read and saved comes back as it was, including whatever in it departs from the
specifications — that is the point of a rewrite that changes nothing. `validate()` says what
those departures are, and `conform()` puts them right when you ask:

```php
use Prado\IO\Image\TConformanceCategory;
use Prado\IO\Image\TJPEG;

$jpeg = TJPEG::fromFile('photo.jpg');
foreach ($jpeg->validate() as $what => $problem) {
    echo "$what: $problem\n";      // EXIF ExifIFD:ColorSpace: required and missing
}
$jpeg->conform();                  // corrects what has an honest fix; returns how many
$jpeg->save('photo-out.jpg');
```

Every carrier answers both — `TEXIF`, `TXMP`, `TIPTC`, `TPhotoshopIRB` — and so does every
container, which reports each of its carriers under its name. The categories are flags, as
with privacy: `Type` (a field in the wrong type or form — a TIFF's IPTC tag not stored as LONG,
an XMP property not in its schema's form), `Required` (a field the specification demands and
gives the value for — the Exif version, a TIFF's resolution, an IPTC record version),
`Structure`, `Invented` and `Advisory`. `conform()` takes `Safe` by default, which leaves out
`Invented`: the IPTC envelope's sender, date and number are required, but writing them says
something about the file that nobody recorded, so they are written only for
`conform(TConformanceCategory::Invented)` or `All`. `Advisory` findings are reported and never
changed. The rules are the specifications' own; where ExifTool is installed the tests ask it
to validate what `conform()` wrote.

### Using your own classes

Every class the library creates is named by a constant on the class that creates it, so a
subclass can name its own:

```php
class MyExif extends TEXIF { /* … */ }

class MyJpeg extends TJPEG
{
    public const ExifClass = MyExif::class;
}

$exif = MyJpeg::fromFile('photo.jpg')->getEXIF();   // a MyExif
```

The same holds all the way down — a container's EXIF, XMP, IPTC, resource block and
chunks or boxes; an EXIF's TIFF document, its directories and fields; the graphics facade a
container draws through and the GD or ImageMagick library behind it; a TIFF's fax codec. To
have `TImageFile::fromFile()` open your containers, name them on an abstract subclass
(`JpegClass`, `PngClass`, … `TiffClass`) and call the factory on that.

### Private spaces: editing around the maker notes

A maker note carries pointers relative to its own position, so it must stay put when its EXIF is rewritten — the writer pins it. `TEXIF` and `TTIFF` expose those pinned ranges and hand the composed bytes to the framework's reserved-space stream decorators, so a consumer can edit the block while the maker notes are protected exactly as the writer protects them.

```php
use Prado\IO\Stream\TReservedSpaceMode;

$exif = $jpeg->getEXIF();
$exif->getReservedSpaces();                  // [[offset, length], …] within toBinary()

// A stream whose reserved ranges are untouchable. Skip writes through the free bytes
// and jumps the maker notes; Clip stops at them; Fail throws on any overlap.
$stream = $exif->toReservedSpaceStream(TReservedSpaceMode::Skip);
$stream->seek(0);
$stream->write($patch);                      // the maker notes come out byte-identical
$edited = (string) $stream->getStream();     // the whole block, maker notes included

// Or see only the editable bytes as one contiguous stream — the maker notes are absent.
$free = $exif->toFreeSpaceStream();
```

The framework's decorator protects the reserved ranges from a read as from a write, so the stream itself never reads the block back whole: in `Clip`, which is the mode `toReservedSpaceStream()` takes when none is named, its contents stop before the first maker note, in `Fail` reading them throws, and in `Skip` they are the block without the note. A read at a reserved space in `Clip` gives nothing while `eof()` stays false, so a `while (!$stream->eof())` loop over a block with a maker note never ends: read a `Clip` stream by its length, or until a read gives nothing. `(string) $stream`, or a copy of the stream to a file, is therefore not the edited block — `$stream->getStream()`, the stream underneath, is. Both streams are over a copy of the composed bytes: nothing written through them reaches the `TEXIF` or `TTIFF` object, and a write past the end lengthens the copy.

Only a **parsed** maker note has an on-disk offset to pin, so a freshly built one reserves nothing. `TTIFF` offers the same three methods for a TIFF file.

### XMP

```php
use Prado\IO\Image\Meta\TXMP;

$xmp = $jpeg->getXMP() ?? TXMP::blank();
$xmp->getTitle();                                          // x-default
$xmp->getTitle('de');                                      // language alternative
$xmp->setLangAlt(TXMP::NS_DC, 'title', ['x-default' => 'Sunset', 'de' => 'Sonnenuntergang']);
$xmp->setKeywords(['sunset', 'norway']);
$xmp->getByPath('xmpMM:History[1]/stEvt:action');          // 'created'
$xmp->addArrayItem(TXMP::NS_MM, 'History', ['stEvt:action' => 'edited'], 'Seq');
$xmp->getProperties();                                     // every property, by prefix:name
$jpeg->setXMP($xmp);                                       // extended XMP when > 64 KB

$png->setXMP($xmp);                                        // PNG iTXt
$webp->setXMP($xmp);                                       // WebP XMP chunk (adds VP8X)
```

`getXMP()` hands each caller a copy of the packet of its own: a change to it is in the file
once it is given to `setXMP()`, and not before. The text is parsed once until it changes, so
asking again costs a copy and not a parse.

A field of a structure is named by a prefix the packet knows — one `TXMP::Prefixes` lists, the
structure namespaces of XMP Part 2 and of the MWG among them, one `registerNamespace()` was
given, or one the packet declares — and a value is refused with `TInvalidDataValueException`,
before anything changes, where a prefix names no namespace, a structure names a field by a
number, or the value lies more than `TXMP::MaxValueDepth` (252) elements inside its property.
A list is written as its values, whatever it is keyed by.

### File Info: one edit, three stores

```php
use Prado\IO\Image\Meta\TFileInfo;

$info = TFileInfo::fromJpeg($jpeg);        // merged view: XMP, then IPTC, then EXIF
$info['title'] = 'Sunset over Bergen';
$info['copyrightstatus'] = TFileInfo::Copyrighted;
$info->applyTo($jpeg);                     // EXIF + XMP + IRB/IPTC updated together
$jpeg->save('photo-out.jpg');
```

### GIF animation, frame by frame

Frames are the ones the file actually stores — sub-rectangles, disposal methods and all
— so editing metadata or one frame's pixels leaves every other byte untouched.

```php
use Prado\IO\Image\TGIF;
use Prado\IO\Image\GIF\TGIFFrame;

$gif = TGIF::fromFile('animation.gif');
$gif->getFrameCount();                       // 12
$gif->getLoopCount();                        // 0 = forever, null = play once
$gif->getComments();                         // ['made with prado-image']

$frame = $gif->getFrame(0);
[$frame->getLeft(), $frame->getTop()];       // the sub-rectangle, not the canvas
$frame->getDelayTime();                      // hundredths of a second
$frame->getDisposalMethod();                 // TGIFFrame::DisposalRestoreBackground
$frame->getTransparentIndex();               // palette index, or null
$frame->getPixels();                         // one index byte per pixel, de-interlaced

$frame->setDelayTime(8);                     // retime the animation
$gif->setLoopCount(0);                       // loop forever
$gif->save('animation-out.gif');             // every other byte identical
```

Frames convert to and from images through the graphics seam, quantizing on the way in:

```php
$image = $gif->getFrameImage(0);             // \GdImage or \Imagick

$frame = new TGIFFrame();
$frame->setDelayTime(10);
$frame->setImage($photo);                    // quantized to a local color table
$gif->addFrame($frame);

$still = TGIF::fromImage($photo);            // a single-frame GIF from any image
```

Because unknown blocks round-trip raw with their identity intact, a GIF's `XMP DataXMP`
and `ICCRGBG1012` application extensions survive an edit — which is not true of every
GIF library.

### PNG: every carrier, and the pixels

PNG reads and writes each carrier the format defines. There is no IPTC chunk, so the
records travel inside the Photoshop image-resource block of the `Raw profile type 8bim`
text chunk — the form ImageMagick, Photoshop, and ExifTool exchange — or, where the set was
read from a `Raw profile type iptc` chunk, back into that chunk in the form it had. The
`exIf`, `zxIf` and `tXMP` chunks of the drafts before the standard are read as the carrier
where the file has no chunk of the standard's own, and written back as that chunk. A raw
profile after the first of its keyword, or a draft chunk after the first of its type, is a
copy of what it holds: a scrub reads it and cleans it where it lies, in the form it had.

```php
use Prado\IO\Image\TPNG;
use Prado\IO\Image\TImageChunk;
use Prado\IO\Image\PNG\TPNGChunkType;

$png = TPNG::fromFile('image.png');

$png->setICCProfile($iccBytes);              // deflated iCCP chunk
$png->setEXIF($exif);                        // eXIf chunk (bare TIFF)
$png->setXMP($xmp);                          // iTXt XMP packet
$png->setIPTC($iptc);                        // stored in the 8BIM text chunk

$png->getICCProfile();                       // and each reads straight back
$png->getPhotoshopIRB();                     // the resource block the IPTC rides in

// Raw chunk access keeps the spec's normative order and recomputes each CRC.
$png->setChunk(new TImageChunk(TPNGChunkType::Gamma, 4, 0, pack('N', 45455)));
$png->removeChunk(TPNGChunkType::Text);

$image = $png->getImage();                   // decode the raster
$png->setImage($resized);                    // re-encode, carrying the metadata chunks across
$png->save('image-out.png');
```

Animated PNG frames are authored, decoded, and edited like GIF frames:

```php
use Prado\IO\Image\PNG\TAPNGFrame;

$apng = TPNG::fromApngImages([$frame0, $frame1, $frame2], 0.15, 0);   // 0.15s each, loop forever
$apng->getIsAnimated();                      // true
$apng->getFrameCount();                      // 3
$apng->getPlayCount();                       // 0 = forever

$frames = $apng->getApngFrames();            // TAPNGFrame[] with fcTL geometry + delay
$frames[1]->setDelaySeconds(0.5);
$frames[1]->setDisposeOp(TAPNGFrame::DisposeBackground);
$apng->setApngFrames($frames);               // rebuilds acTL/fcTL/fdAT, renumbering sequences

$image = $apng->getApngFrameImage(0);        // decode one frame to a \GdImage or \Imagick
$apng->addApngFrame($extra, 0.2);            // append a frame from an image
$apng->save('animation.png');                // a still viewer shows the default image
```

### WebP: metadata in an extended-format container

WebP carries `ICCP`, `EXIF`, and `XMP ` chunks; setting any of them promotes a simple
file to the extended `VP8X` form and sets the matching feature flag. It defines no IPTC
carrier, so `setIPTC()` refuses rather than dropping the records.

```php
use Prado\IO\Image\TWebP;

$webp = TWebP::fromFile('image.webp');

$webp->setICCProfile($iccBytes);             // adds VP8X + the ICC flag if absent
$webp->setEXIF($exif);
$webp->setXMP($xmp);
$webp->getEXIF()?->getValueByName('Model');

try {
    $webp->setIPTC($iptc);                    // throws: WebP has no IPTC carrier
} catch (\Prado\Exceptions\TIOException $e) {
    // put the equivalent properties in XMP instead
}

$webp->setImage($resized, 80);               // re-encode the bitstream, metadata carried across
$webp->save('image-out.webp');
```

### GD or ImageMagick

Every method that takes or returns a raster accepts `\GdImage` and `\Imagick` alike, and builds whichever is asked for. GD is the default when both are loaded; `TImageGraphics::setDefaultMode()` changes that.

```php
use Prado\IO\Image\IImageGraphicsLibrary;
use Prado\IO\Image\TImageGraphics;
use Prado\IO\Image\TImageGraphicsMode;

$jfif->setImage($imagickThumbnail);                          // an \Imagick source works anywhere
$gd  = $jfif->getImage(TImageGraphicsMode::GD);              // ... and either library comes back out
$im  = $jfif->getImage(TImageGraphicsMode::Imagick);

TImageGraphics::setDefaultMode(TImageGraphicsMode::Imagick); // prefer ImageMagick for this app
$image = $jpeg->getIPTC()->getRasterizedCaptionImage();      // now an \Imagick by default
```

The backends are not interchangeable for every job, so ask before assuming: `supports()` answers per library, and never throws for one that is not installed.

```php
TImageGraphics::supports(IImageGraphicsLibrary::CapabilityCmyk);          // the default library
TImageGraphics::supports(IImageGraphicsLibrary::CapabilityWebP, TImageGraphicsMode::GD);
TImageGraphics::getLibrary(TImageGraphicsMode::Imagick)->supports(IImageGraphicsLibrary::CapabilityHighBitDepth);

$webp = TImageGraphics::encode($image, IImageGraphicsLibrary::FormatWebP, 80);   // false when unsupported
$png  = TImageGraphics::encode($image, IImageGraphicsLibrary::FormatPng);        // lossless: quality ignored

$cmyk = TImageGraphics::cmykPixels($image);                                      // 4 bytes/pixel
$image = TImageGraphics::fromCmykPixels($cmyk, $w, $h);

$profile = TImageGraphics::getICCProfile($image);        // ImageMagick only; null under GD
TImageGraphics::setICCProfile($image, $profile);         // over an existing profile: a transform
TImageGraphics::transformICCProfile($image, $sRgb, $adobeRgb);   // works in either backend
```

Carrying a profile on the image object needs ImageMagick — GD has nowhere to keep one and drops any profile on decode, so its `getICCProfile()` answers null and `setICCProfile()` false rather than pretending. Converting pixels between two spaces works in both: ImageMagick uses its color-management library (and handles lookup-table profiles), GD uses `TICCTransform`. When an ability matters more than the library, ask for the library that has it:

```php
$library = TImageGraphics::getCapableLibrary(IImageGraphicsLibrary::CapabilityICCEmbed);
$image = $library?->fromRgbPixels($rgb, $w, $h);         // built where the profile can ride along
```

### Image codecs

```php
use Prado\IO\Compression\TGIFLZWCompressor;
use Prado\IO\Compression\TPackBitsCompressor;

$lzw   = new TGIFLZWCompressor();
$bytes = $lzw->compress($indexStream, 8);      // GIF image data sub-blocks
$data  = $lzw->decompress($bytes, $width * $height, 8);   // throws past the most it may give
$rows  = $lzw->decompressUpTo($bytes, $width * $height, 8);   // stops there instead

$packed = (new TPackBitsCompressor())->compress($scanline);
```

`decompress($data, $maxLength)` follows the framework's `ICompressor`: a maximum of zero or less is no limit, and data that decodes to more throws `TIOException`. `decompressUpTo()` cuts the output at the length instead, as a strip or a frame that states more than its rows is read.

The `TLZWFilter`, `TPackBitsFilter`, and `THorizontalPredictorFilter` classes are the streaming counterparts, attachable to any framework stream as `TStreamCodecFilter`s. The two that decompress take a `maxLength` parameter when they are attached — `['maxLength' => $bytes]` — which is the most they decode: a kilobyte of LZW can stand for megabytes. Attached without one, they decode no more than the inflation ceiling (`TPNG::getMaxInflatedSize()`) and throw `TIOException` for data that goes on past it, since what a read hands a filter is decoded whole before the caller sees a byte of it. A filter given parameters it cannot use throws `TInvalidDataValueException` when it is attached (a predictor with a geometry that is no geometry, `TIOException`) rather than leaving PHP to warn, and is not attached: the filters refuse from the framework's `TStreamFilter::create()`, which needs `pradosoft/prado` at commit `53b2902` or later.

### AVI: tags, XMP, and the recording date

```php
use Prado\IO\Image\TAVI;

$avi = TAVI::fromFile('clip.avi');                    // or fromStreamLazy() to skip the media
[$avi->getWidth(), $avi->getHeight(), $avi->getTotalFrames()];

$avi->getInfoValue(TAVI::InfoArtist);                 // a LIST INFO tag, or null
$avi->setInfoValue(TAVI::InfoName, 'Harbour at dawn');
$avi->getDigitizationTime();                          // the IDIT chunk
$avi->setXMP($xmp);                                   // the _PMX chunk
$avi->save('clip-out.avi');                           // LIST movi stays where the index expects it
```

AVI has no Exif, ICC, or IPTC carrier, so `setEXIF()`, `setICCProfile()` and `setIPTC()` throw.

### HEIF, AVIF, MP4 and QuickTime

```php
use Prado\IO\Image\TBMFF;

$heic = TBMFF::fromFile('photo.heic');
$heic->getBrand();                                    // 'heic', 'avif', 'mp42', 'qt  ', ...
$exif = $heic->getEXIF();                             // the Exif meta item
$heic->getICCProfile();                               // the colr item property

$exif->setValueByName('Artist', 'A. Photographer');
$heic->setEXIF($exif);                                // over the old bytes, or a fresh mdat    
$heic->save('photo-out.heic');

$movie = TBMFF::fromFile('clip.mp4');
$movie->getUserDataValue(TBMFF::KeyTitle);            // iTunes tag or QuickTime text atom
$movie->setUserDataValue(TBMFF::KeyTitle, 'Harbour at dawn');
$movie->setXMP($xmp);                                 // the Adobe uuid box
```

A write that cannot be made without moving something an absolute offset addresses throws
rather than corrupting the file.

A file longer than may be read whole is opened lazily, its media data left in the source:

```php
$movie = TBMFF::fromStreamLazy(fopen('long.mp4', 'rb'));
$movie->clearPrivateData();                           // looks through the media a block at a time
$movie->save('long-out.mp4');                         // copies the media through; toBinary() would hold it
```

An item of a HEIF is read from the source when it is asked for, within the file ceiling, and
what a write changes is held beside the source until the file is written.

### JPEG XL

```php
use Prado\IO\Image\TJXL;

$jxl = TJXL::fromFile('image.jxl');                   // a container or a bare codestream
[$jxl->getWidth(), $jxl->getHeight()];                // from the codestream's SizeHeader
$jxl->getIsBareCodestream();

$jxl->setXMP($xmp);                                   // a bare codestream becomes a container
$jxl->setEXIF($exif);
$jxl->save('image-out.jxl');

$jxl->getHasBrotliCarrier(TJXL::ExifBox);             // a brob box stands for the Exif box
```

A `brob` box is a Brotli-compressed box. Where `ext-brotli` is loaded it is read as the box it
stands for: `getEXIF()`, `getXMP()` and `getJumbfBoxes()` open it, and a scrub cleans it by
category. It is opened within the inflation ceiling (`TPNG::getMaxInflatedSize()`), and the
stream is measured before it is read, since a few hundred bytes of Brotli can state gigabytes.
Nothing is written compressed: a carrier that is set takes the place of the compressed box as
a plain one.

A box that is not opened reads as absent; it does not throw, so the file can still be read,
reported on and scrubbed. `getCanOpenBrotli()` tells whether compressed boxes are opened
here at all, and `getUnreadData()` says of each one that was not why it was not:

```php
$jxl->getCanOpenBrotli();     // false without ext-brotli, or with a memory budget under 32 MiB
$jxl->getUnreadData();        // ['compressed boxes not opened' => '1 box, 425 bytes: more than a compressed box may open to']
```

| Reason | Constant | Whose it is |
|---|---|---|
| the brotli extension is not loaded | `TJXL::BrotliNoExtension` | the installation's |
| the memory budget is under 32 MiB, which one step of reading Brotli can need | `TJXL::BrotliNoBudget` | the installation's: raise `memory_limit` or `TImageFile::setMemoryBudget()` |
| more than a compressed box may open to | `TJXL::BrotliOverCeiling` | the file's, or `TPNG::setMaxInflatedSize()` to raise |
| not a whole Brotli stream | `TJXL::BrotliNotAStream` | the file's |
| past what the compressed boxes of one file are measured to | `TJXL::BrotliOverBudget` | the file's: its boxes are measured within one inflation ceiling together, and no more than `TJXL::MaxOpenedBoxes` (64) of them |
| no room to write what it opens to, cleaned | `TJXL::BrotliNoRoom` | the file's, or `TImageFile::setMaxFileSize()` to raise. Ask the object that was scrubbed: a file saved and opened again reports such a box only after another scrub |

What a compressed box holds after the end of its stream is no part of the box it stands for:
it is reported as `bytes after the end of a compressed stream` and cut off the box where it
lies. `TJXL::fromStreamLazy()` opens a file longer than may be read whole and leaves the
codestream in its source, a bare one too.

### RIFF containers directly

```php
use Prado\IO\Image\TRIFF;

$riff = TRIFF::fromFile('audio.wav');
$riff->getFormType();            // 'WAVE'
foreach ($riff->getChunks() as $chunk) {
    [$chunk->getType(), $chunk->getSize(), $chunk->getOffset()];
}
```

## Development

```sh
composer install
composer unittest                                    # tests
vendor/bin/php-cs-fixer fix src                      # code style (tabs)
vendor/bin/php-cs-fixer fix tests                    # (the finder excludes tests/, so name it)
vendor/bin/phpstan analyse --memory-limit=1G         # static analysis (level 5)
```

Coverage is gated rather than merely reported, at two depths. **Lines** (99.97%) are checked
on every push; every source file must be complete except a handful whose remaining lines no
test can reach, each justified in [AGENTS.md](AGENTS.md):

```sh
XDEBUG_MODE=coverage vendor/bin/phpunit --testsuite unit --coverage-clover build/logs/clover.xml
php tests/test_tools/coverage-gate.php build/logs/clover.xml
```

**Branches** (99.8%) are checked on pull requests and on main rather than on every push,
because instrumenting every branch takes far longer than the suite itself. It is the stronger measure: a covered line still hides a
decision that only ever goes one way. The twenty or so branches that remain (the count shifts by one or two with the PHP version) are unreachable by
construction — mostly edges PHP emits itself, such as the implicit `UnhandledMatchError` of a
`match` whose subject is already range-checked:

```sh
XDEBUG_MODE=coverage php -d memory_limit=10G vendor/bin/phpunit --testsuite unit \
    --path-coverage --coverage-php build/logs/coverage.php
php -d memory_limit=8G tests/test_tools/branch-gate.php build/logs/coverage.php
```

Tests cover the format readers (dimensions and invalid-input rejection for JPEG/PNG/WebP, all three WebP variants, PNG ICC inflation); the **read-write-every-carrier matrix** across JPEG/PNG/WebP/TIFF/GIF/AVI/ISO BMFF/JPEG XL (each container round-trips or explicitly refuses every metadata carrier its format defines, including the raster `getImage()`/`setImage()` paths); the GIF container (byte-faithful round trips of an animation exercising the whole standard, frame and extension editing, interlace, loop count, application-identity case, quantized import, and malformed-block rejection — cross-checked by decoding the composed files with GD and ImageMagick); the TIFF raster forms (tiles, planar, every bit depth, and the CMYK/YCbCr/Lab photometrics); the **private-spaces bridge** (reserved/free-space stream views that keep the maker notes byte-identical under Clip/Fail/Skip writes); the ICC profile coder and its pure-PHP color transform; the full XMP value grammar and schema registry; every makernote maker variant; the tag-interpretation decoders; the Photoshop resource decoders; the IPTC record set (parsing, tag-name and id access, validation/coercion, re-encode round trips); the Photoshop 8BIM codec (string and stream detection, IPTC decode/encode); the graphics seam (RGB and CMYK round trips, JPEG/PNG/WebP encode/decode, resampling, mono reduction, palette quantization, and the capability query in both libraries); and the compression codecs (LZW, GIF LZW, PackBits, CCITT fax, and predictor round trips plus their streaming filters). Test images and ICC profiles are generated in memory, so the repository carries no binary fixtures; the Imagick-path tests skip cleanly where `ext-imagick` is absent, and one CI job runs the whole suite without it to keep that promise honest. Test data is deterministic — `PseudoRandomBytes` stands in for `random_bytes()` — because random input makes both assertions and coverage vary from run to run.

> **Note:** the classes use the framework's IO stream layer (`TStream`, `TLimitStream`, `TResourceType`) and the `Prado\IO\Compression\ICompressor` contract. Both are on `pradosoft/prado` **master** but not yet in a tagged release, so `^4.4` resolves through the framework's `dev-master` branch alias for now, and picks up the 4.4 release as soon as it is tagged. [Installation](#installation) has the two root settings that needs until then.

## License

BSD-3-Clause. See [LICENSE](LICENSE).
