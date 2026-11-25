# Changelog

Notable changes to prado-image. Versions follow [semantic versioning](https://semver.org/),
with the caveat that the major version is 0: the API is not frozen, and a minor bump
may change it.

This extension is mirrored by [php-image](https://github.com/belisoful/php-image), which
carries the same features under its own naming. Entries applying to only one of the two say
so.

## [0.2.0] — unreleased

### Added

- **A TIFF can be written as it was read**: `TTIFF::setWriteAsRead(true)` writes a file
  nothing was changed in as the bytes it was read from, where a write otherwise lays the same
  content out afresh. It is asked for and not the rule because it holds the file once more
  during the write (measured: 4.1 times the file's length against 3.1). `getIsAsRead()` tells
  whether anything in the file has changed since it was read.
- **Brotli-compressed JPEG XL boxes are read**, where `ext-brotli` is loaded. A `brob` box is
  the box it stands for: `TJXL::getEXIF()`, `getXMP()`/`getXmpText()` and
  `getJumbfBoxes()` open it, a scrub cleans it by category, and one after the first of its kind
  is a second copy like any other. Nothing is written compressed: a carrier that is set takes
  the place of the compressed box as a plain one. The extension reads a stream to whatever
  length it has, so the stream is measured first, a byte at a time with nothing kept, against
  the inflation ceiling (`TPNG::getMaxInflatedSize()`), and is not opened where the memory
  budget is under 32 MiB, since one byte of Brotli can release 16 MiB. A box that is not
  opened reads as absent, as it always has, and does not throw: `getCanOpenBrotli()` tells
  whether compressed boxes are opened here at all, and the report of unread data names each
  one that was not under `compressed boxes not opened`, with why — the extension is not
  loaded, the budget is too small, the box holds more than the ceiling, or it is not a Brotli
  stream.
- **Conformance**: `validate()` and `conform()` on every metadata carrier (`TEXIF`, `TXMP`,
  `TIPTC`, `TPhotoshopIRB`) and every container, through `IConformable`. `validate()`
  reports where metadata departs from its specification and changes nothing; `conform()`
  corrects it. Both take `TConformanceCategory` flags: `Type` (a TIFF's IPTC tag not stored as
  LONG, an XMP property not in its schema's form), `Required` (the fields Exif requires of a
  JPEG's or a TIFF's metadata, the IPTC record versions), `Structure`, `Invented` (the IPTC
  envelope's sender, date and number) and `Advisory` (a JPEG's extended XMP packet not named by
  its MD5 digest, which is read all the same). `conform()` defaults to `Safe`, which leaves out
  what would have to be invented. A container reports each carrier under its name and adds
  what only it knows — a JPEG's pixel dimensions.
- **Classes a subclass can replace**: every class the library creates is named by a class
  constant on the class that creates it and resolved with `static::` — `ExifClass`,
  `XmpClass`, `IptcClass`, `IrbClass`, `ChunkClass`, `BoxClass`, `FrameClass`, `TagClass` and
  the rest — so a subclass that names its own class has that created instead. An abstract
  subclass of `TImageFile` names its own containers (`JpegClass` … `TiffClass`) to have the
  format-detecting factories open them; `TImageGraphics` names its GD and ImageMagick
  libraries, a container the facade it draws through, a TIFF its fax codec and raster
  decoder, and `TMakernote` its maker classes (`MakerClasses`, `GenericClass`). The byte
  readers, bit IO, codec halves and static utilities stay as they are.
- **A part ceiling**: `TImageFile::getMaxParts()`, `setMaxParts()`, `assertPartCount()` and
  `allowsPartCount()`. Every parser counts the parts it makes a record of — JPEG segments, PNG
  and RIFF chunks, ISO BMFF boxes at every depth, GIF blocks and data sub-blocks, TIFF directory
  entries — and a file may hold as many as the memory budget allows (65,536 with no memory
  limit) plus one more for every 256 bytes of its length, so a large file of ordinary parts is
  never refused for being large. A container over the
  ceiling throws `TIOException`; metadata over it (Photoshop resources, IPTC
  datasets) reads as absent. The count is per file: nested boxes pass it down, and a
  `TRIFFList` shares its container's (`sharePartCount()`).
- **`TTIFF::setEXIF()`** merges an EXIF into the TIFF instead of refusing it. A TIFF's IFD0 is
  its EXIF IFD0, so every tag outside `TTIFF::ImageTags` (the raster and layout tags plus the
  XMP, IPTC, IRB and ICC carriers) is removed and the given EXIF's other IFD0 tags are copied
  in, its EXIF, GPS and Interoperability IFDs as deep copies. `null` leaves only the image tags.
  The resolution (`TTIFF::ResolutionTags`) stays with the image as well, unless the given EXIF
  states its own.
- **Trailing data** on JPEG and GIF: `getTrailingData()` and `removeTrailingData()`. On a JPEG
  that is everything after the first top-level EOI — MPF secondary images, motion-photo video,
  any appended file — and removing it also drops the APP2 `MPF` index that addressed it. A
  lazily read JPEG shortens its deferred scan window rather than loading it (php-image does this
  through a new `SourceRange::withLength()`).
- **Unread data**: three `TPrivacyCategory` flags for what the library does not read and so cannot
  clean by category — `TrailingData` (what follows the end of the picture), `UnreadCarrier` (a
  carrier it recognizes and did not read: a second copy, one that did not parse, one compressed
  or in another tool's form) and `UnknownBlock` (a vendor's segment, a private chunk, a
  resource or dataset with no definition), together `Unread`. `clearPrivateData()` removes
  each whole when its flag is asked for, as `All` asks, and `getUnreadData()` — new on
  `IPrivacyScrubbable`, so on every carrier and container — reports each kind by name with its count and
  size and changes nothing. In ISO BMFF and AVI the removal moves nothing: bytes are zeroed
  where they lie, a box becomes free space of its own length, a chunk's place becomes padding.
  `TPhotoshopIRB` gains `getEXIF()`/`setEXIF()` and `getXMP()`/`setXMP()` for the copies of
  those carriers Photoshop keeps in it.
- **A limit on what a decoder may produce**: `TLZWCompressor::decompress()`,
  `TPackBitsCompressor::decompress()` and `TGIFLZWCompressor::decompress()` take a `$maxLength`, and
  the incremental decoders take one when made. `TTIFFTag::getIntegers()` and `getBytes()` read a
  field as whole numbers or bytes whatever type it was stored in, `TImageGraphics::assertSampleCount()`
  counts a raster's samples against the pixel ceiling, `TIPTC::getUnknownDatasets()` returns
  the datasets kept with no definition, and `TPhotoshopIRB::joinSegments()` joins the APP13 segments a
  resource block was spread over.
- **TIFF `SampleFormat`** in `TTIFF::getImage()`: signed integer samples at 8, 16 and 32 bits;
  IEEE floating point at 16 (half), 24, 32 and 64 bits, scaled from `SMinSampleValue`–
  `SMaxSampleValue` or 0.0–1.0; unsigned at 32 bits; and the floating-point predictor.
  Complex samples, the one format with no colour to show, are refused.
- **AVI**, read-write. `LIST INFO` tags, XMP in `_PMX` and the `IDIT` timestamp, with privacy
  scrubbing by category. The media is never decoded.
- **ISO BMFF**, read-write — HEIF, AVIF, MP4 and QuickTime, told apart by the `ftyp` brand.
  Exif and XMP as `meta` items, XMP in the Adobe `uuid` box for movies, the ICC profile as a
  `colr` item property, and movie user data in both the QuickTime `udta` and iTunes `ilst`
  conventions. Items can be created, not only repointed.
- **JPEG XL**, read-write. `Exif`, `xml ` (XMP) and `jumb` boxes; pixel dimensions from the
  codestream's bit-packed `SizeHeader` (`TJXLSizeHeader`); a bare codestream is promoted to a
  container on the first write rather than refused.
- **Nested RIFF.** `TRIFF::parseChunks()` is one walker for the container body and every
  `LIST` payload, so a list reads as a `TRIFFList` — a chunk to whatever holds it and a chunk
  collection in its own right.
- **`RIFX` and `RF64`/`BW64`.** Read and rewritten in the form they were found: big-endian
  sizes at any depth, and the `0xFFFFFFFF` sentinel resolved through a `ds64` chunk that a
  rewrite updates to what it actually wrote.
- **A shared ISO BMFF box model** (`TBMFFBox`), lifted out of the JUMBF reader: the 32-bit
  size, the 64-bit and run-to-the-end forms, `uuid` user types and depth-capped nesting.
- **A file ceiling**: `TImageFile::getMaxFileSize()`, `setMaxFileSize()` and
  `assertFileSize()`. A file read whole is held in memory, held again as the parts it is made
  of, and once more while it is written back: measured, 3.0 to 3.2 times its length and 3.8 for
  a GIF of full sub-blocks, so a 50 MB file ended a process running under the stock 128M.
  `fromFile()`, `fromStream()` and `fromString()` now throw `TIOException`
  (`imagefile_too_long`) for a file longer than the ceiling, and the first two read no further
  than one byte past it. The ceiling is a quarter of the memory budget — 16 MiB under the stock
  128M — and none where the process has no memory limit. The lazy readers (`fromStreamLazy()`)
  hold only a file's structure and are not subject to it; with `streamTo()` they are how a
  longer file is read and rewritten. `TRIFF`, `TEXIFAudio` and `TEXIF::fromTiffFile()` keep to
  it as well.
- **A memory budget**: the four ceilings are sized from one number — one byte of a file read
  whole for every 4 bytes of it, one part for every 2,048, one inflated byte for every 8, one
  decoded pixel for every 16. The ratios are measured peaks with room to spare: a hex-encoded
  raw profile peaks at 4.4 times its inflated length, and a TIFF raster decoded to an image at
  9 bytes a pixel. Unless one is set the budget is half of PHP's `memory_limit`, read each time
  it is asked for, so a file that would not fit the limit the process really runs under is
  refused with an exception instead of ending it: under the stock 128M that is a file of 16
  MiB, 32,768 parts, 8 MiB inflated and about four million pixels. A process with no memory
  limit has no budget: a file may be any length and the others keep the fixed defaults (65,536
  parts, 16 MiB, 2^28 pixels). `TImageFile::setMemoryBudget()` takes a number of bytes, a size
  in PHP's own shorthand (`'256M'`, `'1G'`) or a share of the limit (`'25%'`), and
  `getMemoryBudget()` reads it back. A ceiling moved by its own setter keeps that value
  whatever budget is set before or after, until the setter is given `null`. It is not a meter —
  the limit is configuration and nothing watches memory while a file is read, so a file opens
  or is refused the same way whatever else the application holds. `TPNG::getMaxInflatedSize()`
  and `setMaxInflatedSize()` come with it, so the inflation ceiling moves at run time like the
  others.
- **A pixel ceiling** on the pure-PHP raster decoders: `TImageGraphics::getMaxPixels()` and
  `setMaxPixels()`, 2^28 with no memory limit (a 16384 by 16384 raster). `TTIFF::getImage()` and
  `TGIFFrame::getPixels()` size their buffers from the dimensions a file states, so a TIFF of
  176 bytes claiming 50000 by 50000 asked for 7.5 GB and died of it, uncatchably. A raster over
  the ceiling now throws before anything is allocated.
- The incremental codec engines have Prado3 short names: `TLZWEncoder`/`TLZWDecoder`,
  `TPackBitsEncoder`/`TPackBitsDecoder`, and `THorizontalPredictorCodec` with its encoder and
  decoder were missing from `config/classMap.json` (prado-image only).
- CI now covers PHP 8.4 and 8.5 alongside 8.2 and 8.3.

### Security

Reported privately, with proof-of-concept files, against v0.1.0 and the unreleased main. Each
let a small file stop a PHP process or leave data behind that the caller had removed.

- **TIFF sub-IFD pointers were followed without remembering where they led** (also in
  v0.1.0). An IFD holding the Exif IFD pointer twice, both back at itself, doubled the work at
  each of 64 levels: a 349-byte JPEG never finished opening. So did a chain of distinct IFDs
  that each point twice at the next, with no loop in it. `TTIFFDocument` now reads each IFD
  once per parse, whichever pointer leads to it, and notes the others as warnings.
- **An `iloc` table with zero-width fields cost 65535 steps an item.** A 60 KB HEIF took over
  forty seconds to answer `getEXIF()`. Only the first extent of an item is modelled, so the
  rest are stepped over rather than read.
- **An `iloc` offset or length near 2^63 ended in a `\TypeError`**, on a write and, when the
  base and the offset overflowed together, on a plain `getEXIF()`. A location that is not a
  place in any file (`TBMFFItem::isLocatable()`) is no longer recorded: the item reads as
  holding nothing, and a write that would have to move it is refused with the documented
  `TIOException`.
- **Rewriting a HEIF or AVIF item left its old bytes in the file.** Every `setEXIF()` or
  `setXMP()` appended a new `mdat` and repointed the item, so earlier captions stayed readable
  — and so did the whole original Exif, GPS position included, after `clearPrivateData()`
  reported it removed. New bytes no longer than the old are now written over them and longer
  ones appended as before, and the old bytes are zeroed either way. A scrub no longer grows
  the file. Bytes that another `iloc` extent shares, or that lie outside an `mdat`, are not
  the item's alone and are left as they are; bytes orphaned by an earlier version or another
  tool are not found.
- **A file of nothing but empty parts cost twenty to a hundred times its size in memory**,
  because every segment, chunk, box and block becomes an object: a 3.8 MB JPEG of empty
  segments needed 380 MB, which is a fatal error no caller can catch. See the part ceiling
  under Added.
- **IPTC parsing was quadratic in a repeated dataset**: each keyword read filtered and copied
  every earlier one again, so 7 MB of JPEG `APP13` segments took twenty seconds to open and a
  60 KB PNG with one compressed chunk took minutes. They are gathered and added once.
- **Many fields naming the same bytes were each given a copy** (also in v0.1.0). A JPEG of
  64 KB whose Exif fields all pointed at one value, a TIFF whose strips all named the whole
  file, and an ICC profile whose tags did the same each exhausted a 128 MB limit. A TIFF's
  out-of-line values and strips may now claim twice the length of its data and no more,
  numbers unpacked into arrays count against the part ceiling, and ICC tags at the same bytes
  share one copy. A lazily read TIFF whose strips overlapped was written out at 6.9 GB from
  360 KB; it is refused the same way.
- **A JPEG segment stating a length of 0 or 1 was given the rest of the file** (also in
  v0.1.0), once for every such marker: 80 KB was enough. No such segment exists, and the
  file is refused with `TIOException`.
- **The LZW, PackBits and GIF LZW decoders had no limit on their output** (also in v0.1.0),
  so a strip or a one-pixel frame of 110 KB decoded to more than the memory limit before it
  was cut to size. Each decodes no further than the rows or pixels it is for, and a full LZW
  dictionary takes no more entries.
- **The pixel ceiling counted pixels and nothing else** (also in v0.1.0). A TIFF of 135 bytes
  stating sixty thousand samples a pixel, or a tile of two billion pixels in a picture of
  one, sized its buffers past the limit. Samples and tiles are counted.
- **A lazy read allocated whatever length a chunk stated** (php-image only): a PNG or WebP
  of a hundred bytes claiming a chunk of two gigabytes ended `fromStreamLazy()` in a fatal
  error. The reader takes a megabyte at a time and meets the end of the stream instead.
- **Nested ISO boxes were copied once for each level**, so a 7 MB file nested sixteen deep
  was held thirty-two times. They are walked where they lie.
- **Small files took seconds to minutes of CPU** (the first five also in v0.1.0): 32,000 JPEG
  segments, each looked up among all before it; a TIFF directory sorted again for every field
  it was given; subsampled YCbCr pixels and TIFF rows each spliced into a copy of the whole
  raster; a strip of one byte decoded as if it held the picture; a GIF searched to its end for
  an XMP trailer once for each packet; a 64-bit RIFF's size table copied for each of its
  entries. Each is now linear in the file.
- **`clearPrivateData()` left what it did not read**, and reported success (the JPEG, PNG,
  GIF and WebP cases also in v0.1.0): a second Exif or XMP segment, chunk or item; an Exif
  chunk that did not parse; the copies of Exif and XMP inside a Photoshop block, and the
  XMP, IPTC and Photoshop fields inside a JPEG's Exif block; ImageMagick's raw profiles in a
  PNG and its extensions in a GIF; a JPEG XL file's Brotli-compressed boxes and its JPEG
  reconstruction data; a movie track's user data, Apple's keyed metadata and a QuickTime XMP
  atom, which is where a phone records where a video was taken. A second copy of
  the Exif block or the XMP packet is now read and cleaned by category where it lies; so is
  a carrier in the form another tool gives it — ImageMagick's `exif`, `APP1` and `xmp` raw
  profiles in a PNG, which `getEXIF()` and `getXMP()` now read where the file has no chunk of
  the standard's own, its IPTC and Photoshop extensions in a GIF, a PNG or WebP Exif chunk
  behind the signature of a JPEG segment — so are the further
  images of a Multi-Picture JPEG, each cleaned as the JPEG it is and kept, where the index
  accounts for them all; so is a movie's metadata outside its
  own user data — Apple's keyed metadata by key (`TBMFF::getKeyedMetadata()` reads the
  movie's), a track's user data by atom, a QuickTime XMP atom as a packet — and so is a
  carrier held inside another — the fields of an Exif block, the copies in a Photoshop
  block — down to the second level of nesting. The rest is reported by
  `getUnreadData()` and removed by the default scrub; see Unread data under Added.
- **A scrub that could not write a carrier back counted it as removed.** An Exif item stored
  in a HEIF's item data box was cleaned in memory, refused on write, and reported gone. It is
  now written where it lies, and a write-back that does fail throws.

### Fixed

- A JPEG holding an IPTC segment of the older form (a Photoshop 2.5 block) twice, or beside a
  Photoshop block, changed with every rewrite: once the first had been written as a Photoshop
  block the second was read as the file's record set, then dropped, and the first written
  twice. Where the Photoshop block held no record set, the older segment's was lost outright.
  The set a Photoshop block holds is now the file's, and an older segment beside it a second
  copy: kept as the bytes it is and reported as `IPTC segments not read`. Where the block
  holds none, the older segment's set stands and is written into the block, once.
- Error messages that quote an argument printed the placeholder instead: the framework formats
  a message file's entries as ICU MessageFormat patterns, where `'{0}'` is the literal text
  `{0}`, so "Image file '{0}' cannot be written." lost the path it was about. The 31 messages
  written that way now use `''{0}''`, and a test renders every message with its arguments.
- `save()` wrote over the file in place, so a write that failed part-way — a full disk — left
  half a file where the original had been. It now writes a temporary file beside the target
  and renames it over, keeping the target's permission bits and following a symbolic link to
  the file it names. Whatever stops that throws `TIOException` and leaves the original
  untouched: a short write, a directory that takes no temporary file, a rename that is
  refused. The bytes are never written over the file in place instead; a caller who wants
  that hands `writeTo()` a handle it opened. Only where there is no file to replace is the
  write direct: a stream-wrapper path, a target that is not a regular file.
  `TEXIFAudio::save()` goes the same way, both through `TStreamIOTrait::writeFile()`.
- Rewriting a file stamped an IPTC envelope on it. `TIPTC::toBinary()` completed every set with
  the mandatory envelope record, so a JPEG whose IPTC had none — most of them — came back from
  a rewrite with today's date in `DateSent` and an `EnvelopeNumber` derived from it, edited or
  not. A set read from bytes is now written with the datasets it holds; a set built from
  nothing is still completed, and `validate()` completes either on request.
- An IPTC record set came back from a rewrite in other bytes than it went in. Its datasets
  were sorted by tag id, a repeated dataset split by another was gathered, text was trimmed
  or padded to its dataset's bounds and re-encoded, and padding after the last dataset was
  dropped — all without an edit. A set that was only read is now written back byte for byte;
  an edited one keeps the order the file had, a repeated dataset's values together where the
  first stood and a new dataset ahead of the first of a later record. Only a set built from
  nothing is written in the order of its tag ids. `TPhotoshopIRB::setIPTC()` leaves a resource
  already holding those bytes as it is, name included.
- A TIFF's IPTC tag (33723) was written as UNDEFINED, which `exiftool -validate` warns about.
  It is written as LONG, the type Photoshop gave it: zero-padded to a whole number of four
  bytes, the datasets in their own order whatever the byte order of the file. A tag read as
  UNDEFINED or BYTE and not changed keeps its type and its bytes.
- A TIFF written from an image (`TTIFF::fromImage()`, `setImage()`) had no XResolution or
  YResolution, which baseline TIFF requires and `exiftool -validate` warns about. A raster
  that states no resolution is now given 72 pixels an inch; a resolution the file already
  states is kept, and where it states one axis the other takes the same.
- A TIFF's IPTC was rewritten on every save, changed or not, and always into tag 33723: a file
  keeping it only in its Photoshop resources gained the tag, and an edit left the resources'
  copy as it was, so the file held two that disagreed. `TTIFF` now writes only a set that
  differs from the one it read, to the tag and into the Photoshop resources where they hold
  a copy.
- Extended XMP in a JPEG was read whether or not the main packet named it. With no
  `xmpNote:HasExtendedXMP`, or one naming a digest no segment carried, the first extended
  packet in the file was merged anyway — which is what an editor leaves behind when it
  rewrites the main packet and not the extension. Only the named packet is read now, and only
  when every byte of it arrived; any other is dropped on a rewrite. The digest is matched as a
  name and not recomputed from the text, since writers in the wild name their packets with
  digests of something else.
- A privacy scrub left identifying data in place. XMP face regions (`mwg-rs:Regions` and
  Microsoft's `MP:RegionInfo`, which name the people pictured) are now removed under `Author`;
  and `clearPrivateData()` on a JPEG or GIF drops the trailing data it does not read, since an MPF secondary
  image carries its own EXIF, GPS included, that no carrier scrub reached (by default, and
  whenever `TrailingData` is among the categories; see Changed).
- Malformed metadata raised PHP errors where it should have read as absent, each found by
  mutating valid files:
  - `TXMP::parse('')` threw a `\ValueError`, so an empty carrier (a zero-length WebP `XMP `
    chunk, a PNG `iTXt` with no text) broke `getXMP()` and `clearPrivateData()`. It returns
    false, as documented.
  - An IPTC block whose `CodedCharacterSet` (1:90) was an escape sequence this library has no
    name for, or was empty, parsed and then could not be written: `toBinary()` threw a
    `\TypeError`, and with it every save of the file. The designation is now kept verbatim and
    written back as read, and the text after it stays in the fallback charset.
  - An IPTC numeric dataset shorter than its type read past the end of its value. It reads as
    the number its bytes spell. IPTC text that is not in its declared charset raised an iconv
    notice; it is left unconverted, quietly.
  - A PNG `iTXt` chunk cut off before its two flag bytes threw a `\ValueError`.
  - `TEXIF::getLatitude()`/`getLongitude()` warned on a reference tag stored as numbers, and
    `getGpsTimestamp()` threw a `\ValueError` on a date stamp with bytes after its terminating
    NUL. The first reads unsigned; the second ends the date at the NUL.
  - `TEXIFTags::textValue()` threw a `\TypeError` on an enumerated tag stored as a rational,
    and warned on a text tag stored as rationals or a `UserComment` stored as numbers. A field
    in a type its tag does not take renders as the numbers it holds.
  - `TICCProfile::decodeCurve()` warned on a `curv` gamma with no value after its count.
- A compressed PNG chunk inflated without limit: a 400 KB file with an `iCCP` chunk inflating
  to 400 MB exhausted the memory limit in `getICCProfile()`. `iCCP`, `zTXt` and compressed
  `iTXt` now inflate to at most `TPNG::MaxInflatedSize` (16 MiB) and read as absent past it.
  The size is what still fits a 128 MiB memory limit: a hex-encoded raw profile peaks at over
  four times its inflated length while it is decoded and parsed.
- Appending an item to an `iinf` table too short to hold its own version and entry count wrote
  a malformed table. The count is padded out rather than special cased, so a truncated table
  is rewritten as a valid one.
- 16-bit TIFF samples in a little-endian (`II`) file were read from their low byte, so every such
  raster decoded as noise without an error. `TTIFFRaster::toRgb()` now takes the document's
  byte order.
- The horizontal predictor was undone only for 8-bit samples; a 16-bit predicted raster decoded
  its stored differences as values. It is now undone at any whole-byte width, and a predictor
  a raster cannot take is refused.
- A subsampled YCbCr raster ignored `FillOrder`, and a 16-bit palette raster used the high byte
  of its index. The first is honoured; the second, and a palette index that is not unsigned,
  are refused.
- A Float field's text showed its widening to a double (`0.10000000149011612` for a stored
  0.1). `TEXIFTags::textValue()` now renders the shortest decimal that packs to the same four
  bytes.
- Text conversions asked iconv for `//IGNORE`, which musl's iconv does not have, so on Alpine
  every converted string came back empty. Each is asked for plainly first, and with the suffix
  only when that fails. `ext-dom`, which is suggested and not required, was used unchecked: a
  file with XMP ended `getXMP()`, `clearPrivateData()` and `validate()` in an undefined class.
  Without it a packet now reads as absent, is reported by `getUnreadData()` and removed by a
  full scrub, and making one throws. And the test suite assumed GD: without it the tests that
  draw or decode a picture now skip, and a CI job with no graphics library keeps it so.
  ([php-image#3](https://github.com/belisoful/php-image/issues/3))
- IPTC text in a block that declares no character set was read as ASCII: anything beyond it
  failed to convert and was written empty by the first edit, and what the edit added went out
  as UTF-8 with nothing saying so, which other readers take for Latin-1. Such text is read for
  what it is — UTF-8 when it is valid UTF-8, else the fallback character set or Windows-1252 —
  and an edited set holding text beyond ASCII is written as UTF-8 with the
  `CodedCharacterSet` that says so. The XMP setters took text a packet cannot hold: bytes that
  are not UTF-8 made the whole packet unreadable once saved, and a NUL cut the text short.
  That, and names and namespaces no XML can have, is refused with `TInvalidDataValueException`
  before anything is changed.
  ([php-image#4](https://github.com/belisoful/php-image/issues/4))
- A JPEG that was read and saved with nothing changed had its Exif and Meta blocks, its
  Photoshop block and its ICC profile laid out afresh: a field order, a gap or a cut of the
  profile that was another writer's did not survive. A carrier that still composes to what
  it composed to when read is now written as the bytes it was read from.
- A Photoshop resource of odd length with no pad byte after it hid the resource that
  followed, which was then dropped on a write. The next resource is looked for from the end
  of the data.
- A TIFF's ICC profile tag was written anew on every write: a profile stored as BYTE came
  back as UNDEFINED, and a tag whose value did not read as a profile was removed. The tag is
  now written only when the profile was set to something else.
- IPTC text longer than its dataset allows was cut at the byte limit, wherever in a
  character that fell: a hundred characters of three bytes each, set as a headline of at most
  256 bytes, were written as 256 bytes that are no longer UTF-8. Text is now cut after the
  last whole character that fits, by the framework's `TMultibyteString::cut()`
  ([prado#1635](https://github.com/pradosoft/prado/issues/1635)).
- A lazy scan (`TEXIF::scanStream()`, `scanFile()`) of a file whose thumbnail states a
  length of gigabytes ran the process out of memory, because the framework's reader made
  room for the whole length before it read any of it. The framework now reads in pieces
  ([prado#1634](https://github.com/pradosoft/prado/issues/1634)); a checkout of
  `pradosoft/prado` from before 23 November 2026 does not, and `composer update
  pradosoft/prado` brings the change. Only prado-image was affected: php-image has its own
  reader.
- `save()` made its temporary file with the process's default permissions and set the
  target's afterwards, so the new content of a private file stood readable to others for as
  long as the write took; the bits are now set before the bytes are written. A write that
  threw, as it does where warnings are turned into exceptions, left the temporary file
  behind. A `file://` path was written in place as if it were a stream, and so was a path
  through a link to a file that did not exist yet; both are now written beside the file and
  renamed over like any other. The docblock and the README say what a save does not do: flush
  to the disk, keep the owner or hard links, or hide the path in its messages.
  ([php-image#5](https://github.com/belisoful/php-image/issues/5))
- PHP 8.5 deprecates `imagedestroy()`, which has done nothing since 8.0, and `ord()` of a
  string that is not one byte long. The GD library called the first after quantizing a
  picture and the HEIF writer the second when it added an item reference; a GIF color table
  cut short mid-color reached the second as well, and now reads its missing bytes as zero. In a PRADO application, where a deprecation is an exception, each was a failure.
- One IPTC dataset with no definition made the whole block read as absent, and a rewrite of
  the file then dropped it: byline, copyright and all. A dataset in records 1 to 9 that
  `TIPTC` does not define is kept as its bytes and written back where it stood.
- A thumbnail scrub of a multipage TIFF removed its second page. The second directory is the
  thumbnail in an Exif block; in a TIFF file the later directories are pages, and one is
  removed only when it marks itself a reduced-resolution image.
- A Photoshop caption that contained the bytes of the block's own signature lost them on a
  rewrite. The signature is taken off the front of each segment, not out of the block.
- A field stored in a type its tag does not take raised a `\TypeError` or `\ValueError`:
  an ICC profile tag, ComponentsConfiguration, CFAPattern, YCbCrSubSampling or a color map
  stored as rationals; Canon and Minolta maker-note blocks likewise; an `infe` entry or a
  `pitm` box cut short; an IPTC block ending inside a dataset header. Each reads as absent.
- An Exif block too long for a JPEG segment was written with a length that wrapped, leaving
  a file with no readable picture. A payload over 65,533 bytes now throws `TIOException`.
- A HEIF holding XMP both in a `uuid` box and in an item read one and wrote the other. The
  packet that is read is the one written.
- Removing a value from a movie whose `moov` box sits ahead of its media with no free space
  between threw, although the box only had to shrink. It keeps its length by gaining free
  space of its own, when at least the eight bytes of a box are given up.
  ([php-image#6](https://github.com/belisoful/php-image/issues/6))
- A JFXX thumbnail stored as a JPEG could not be written when a side passed 255 pixels,
  which is the limit of the two uncompressed forms only.
  ([php-image#6](https://github.com/belisoful/php-image/issues/6))
- The message for bytes in no known format named five of the eight formats that are read,
  and the factories' docblocks did not name the exception for it (`TIOException`).
  ([php-image#6](https://github.com/belisoful/php-image/issues/6))
- PHPStan runs at level 5 here as well, after the same three corrections. The framework's
  exception constructor declares its first message argument a string;
  `tests/test_tools/phpstan-exceptions.stub` tells the analyser the type it has when the
  call begins with a message key.
  ([php-image#6](https://github.com/belisoful/php-image/issues/6))
- CI: the actions are pinned to the commit of a release, the workflow's token can read the
  repository and nothing more, and the style and analysis tools are pinned to their major
  version. ([php-image#6](https://github.com/belisoful/php-image/issues/6))

### Changed

- `TImageFile` declares `getXmpText()` and `setXmpText()`, which every container already had, so
  the base class asks for the packet text without first asking whether the method exists.
- **A scrub of fewer categories no longer removes what it cannot read.** `clearPrivateData()`
  with any category used to drop a JPEG's or GIF's trailing data; it now does so only for
  `TPrivacyCategory::TrailingData`, which `All` — the default — includes. Asking for `Location` no
  longer costs a motion photo its video, and `getUnreadData()` says what was left unexamined.
- **`clearPrivateData()` can throw.** A carrier that was cleaned and cannot be written back
  is no longer skipped in silence and counted.
- A JPEG with a segment whose length is under two bytes no longer opens.
- Decoding a TIFF is several times faster for bilevel, grayscale, palette and plain RGB
  pictures, which are converted a buffer at a time instead of a pixel at a time.
- **`TIPTC::validate()` reports; it no longer changes the set.** Completing the envelope and
  the record versions, which it used to do, is `TIPTC::conform()`; `toBinary()` still does it
  for a set built from nothing. `TXMP::validate()` takes the same category flags as the rest.
- **Writing a file holds it once, not twice.** Each container appended every payload to its
  header and that to the output, so a file of one large chunk, box or strip was held two
  more times while it was written. They now gather the pieces and join them once
  (`TBMFFBox::toParts()`, `TGIFFrame::toParts()`), which brought reading and saving from 4.0–4.4
  times the file's length to 3.0–3.2 (3.8 for a GIF of full sub-blocks) and the file
  ceiling's ratio from five to four.
- `TImageFile::fromString()`, `fromStream()` and `fromFile()` declare `self` as their return
  type, so an abstract subclass can dispatch to containers that do not extend it; called on
  a container they return that container, as before.
- `TImageGraphics` keeps its libraries by class, not by mode name, so a subclass that names
  another library gets its own.
- **`pradosoft/prado` is a runtime requirement** (prado-image only). It was listed under
  `require-dev`, though the classes extend `TComponent` and use `TMap` and the `TStream` layer,
  so the package did not install on its own outside a PRADO application.
- **A missing suggested extension no longer fails as an undefined function.** Without
  `ext-zlib` a compressed PNG chunk reads as absent and writing one throws; without `ext-iconv`
  text that needs converting is read unconverted (or empty, for UTF-16) and encoding a
  `UNICODE` or `JIS` coded string throws rather than writing it empty. The checks are small
  overridable methods (`hasZlib()`, `hasIconv()`), which is how the tests stand in for an
  installation without the extension. In prado-image the IPTC check sits in `TIPTC`, since the
  converter it guards is the framework's; in php-image it sits in `Utf8Converter` itself.
- The archive Composer installs carries only `src/`, `config/`, the README, the changelog and the
  licence. A `.gitattributes` keeps the tests, the CI and tool configuration, and the agent notes
  out of it, which halves the download; a clone still has everything.
- **PHP 8.2 is now the minimum** in both mirrors. The PRADO framework that prado-image builds on
  requires it, and the two repositories share code file for file, so they share a language
  floor too. PHP 8.1 is past end of life; CI no longer runs it.
- Every write to these containers obeys a **never-move rule**, because they hold absolute file
  offsets (`idx1`, `indx`, `stco`/`co64`, `saio`, `iloc`) that naive insertion corrupts. A
  chunk is rewritten in its own slot when it fits, else the slot is vacated to padding,
  adjacent padding is merged, and the smallest sufficient run takes it; appending is the last
  resort. Three relaxations are taken only where provable: a still's `iloc` as the complete
  reference set, an AVI with no OpenDML index and a `movi`-relative `idx1`, and free-space
  pooling, which moves nothing by construction.
- A format with no carrier now **throws** rather than accepting and dropping: IPTC in AVI, ISO
  BMFF and JPEG XL, Exif and ICC in AVI, and ICC in JPEG XL, whose profile lives inside the
  codestream.
- Xdebug is pinned to 3.5.3 in the branch-coverage job. 3.6.0alpha1 mis-reports path coverage
  badly enough to fail the gate on unchanged code.

## [0.1.0] — 2026-09-04

Initial release: JPEG, TIFF, PNG, WebP/RIFF and GIF 87a/89a containers; EXIF through Exif 3.1
with makernote decoding for thirteen makers; XMP, IPTC, the Photoshop 8BIM IRB, JFIF/JFXX,
PrintIM, APP12 Picture Info and JUMBF; read-write ICC profiles with a pure-PHP matrix/TRC
transform; the LZW/GIF-LZW/PackBits/CCITT-fax/horizontal-predictor codecs; and dual
GD/ImageMagick raster conversion.
