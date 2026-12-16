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
  loaded, the budget is too small, the box holds more than the ceiling, it is not a Brotli
  stream, or it lies past what the compressed boxes of one file are measured to
  (`TJXL::BrotliOverBudget`; see Security). What a compressed box holds after the end of
  its stream is no part of the box it stands for: it is reported as
  `bytes after the end of a compressed stream` and cut off the box where it lies.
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
  entries — and a file may hold as many as the memory budget pays for beside the bytes it is
  held in: 2,048 bytes of the budget for a part and four for a byte, out of the one budget
  (`getPartAllowance()`), so a file cannot be as long as a file may be and made of as many
  parts as one may have. A GIF's data sub-blocks count sixteen to a part, and a TIFF's entries
  and unpacked values are counted together. A lazy reader pays for what it holds and not for
  the picture it leaves in its source. With no memory limit, or under a ceiling given to
  `setMaxParts()`, the count is 65,536 or that ceiling, plus one more for every 256 bytes of
  the length, so a large file of ordinary parts is not refused for being large;
  `setMaxParts(PHP_INT_MAX)` is how a caller says there is no ceiling. A container over the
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
  `TPackBitsCompressor::decompress()` and `TGIFLZWCompressor::decompress()` take a `$maxLength`,
  past which they throw, `decompressUpTo()` decodes to a length and cuts there, and the
  incremental decoders take one when made. `TTIFFTag::getIntegers()` and `getBytes()` read a
  field as whole numbers or bytes whatever type it was stored in, `TImageGraphics::assertSampleCount()`
  counts a raster's samples against the pixel ceiling, `TIPTC::getUnknownDatasets()` returns
  the datasets kept with no definition, and `TPhotoshopIRB::joinSegments()` joins the APP13 segments a
  resource block was spread over.
- **TIFF `SampleFormat`** in `TTIFF::getImage()`: signed integer samples at 8, 16 and 32 bits;
  IEEE floating point at 16 (half), 24, 32 and 64 bits, shown from 0.0–1.0, or from the stated
  `SMinSampleValue`–`SMaxSampleValue` on request; unsigned at 32 bits; and the floating-point predictor.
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
  than one byte past it. The ceiling is a quarter of the memory budget — 15 MiB under the stock
  128M — and none where the process has no memory limit. The lazy readers (`fromStreamLazy()`,
  which every container has) leave the picture data in its source, and what they read whole
  beside it counts against the same ceiling; with `streamTo()` they are how a longer file is read and rewritten. `TRIFF`,
  `TEXIFAudio` and `TEXIF::fromTiffFile()` keep to it as well.
- **A memory budget**: the four ceilings are sized from one number — one byte of a file read
  whole for every 4 bytes of it, one part for every 2,048, one inflated byte for every 8, one
  decoded pixel for every 16. The ratios are measured peaks with room to spare: a hex-encoded
  raw profile peaks at 4.4 times its inflated length, and a TIFF raster decoded to an image at
  9 bytes a pixel. Unless one is set the budget is half of what PHP's `memory_limit` leaves
  after `TImageFile::BudgetReserve`, read each time it is asked for, so a file that would not
  fit the limit the process really runs under is refused with an exception instead of ending
  it: under the stock 128M that is a file of 15 MiB, 30,720 parts, 7.5 MiB inflated and about
  four million pixels. A process with no memory limit has no budget: a file may be any length
  and the others keep the fixed defaults (65,536 parts, 16 MiB, 2^28 pixels).
  `TImageFile::setMemoryBudget()` takes a number of bytes, a size in PHP's own shorthand
  (`'256M'`, `'1G'`) or a share of the limit (`'25%'`), and `getMemoryBudget()` reads it back.
  A ceiling moved by its own setter keeps that value whatever budget is set before or after,
  until the setter is given `null`. It is not a meter — the limit is configuration and nothing
  watches memory while a file is read, so a file opens or is refused the same way whatever else
  the application holds. `TPNG::getMaxInflatedSize()` and `setMaxInflatedSize()` come with it,
  so the inflation ceiling moves at run time like the others.
- **A pixel ceiling** on the pure-PHP raster decoders: `TImageGraphics::getMaxPixels()` and
  `setMaxPixels()`, 2^28 with no memory limit (a 16384 by 16384 raster). `TTIFF::getImage()` and
  `TGIFFrame::getPixels()` size their buffers from the dimensions a file states, so a TIFF of
  176 bytes claiming 50000 by 50000 asked for 7.5 GB and died of it, uncatchably. A raster over
  the ceiling now throws before anything is allocated.
- The incremental codec engines have Prado3 short names: `TLZWEncoder`/`TLZWDecoder`,
  `TPackBitsEncoder`/`TPackBitsDecoder`, and `THorizontalPredictorCodec` with its encoder and
  decoder were missing from `config/classMap.json` (prado-image only).
- CI now covers PHP 8.4, 8.5 and 8.6 alongside 8.2 and 8.3. The 8.6 job runs with GD alone and
  measures no coverage, until ImageMagick's extension and the coverage driver are packaged for it.
- **Every field is one of three things to a scrub**: it describes the picture and is kept, it
  is removed by its category, or its purpose is not known. The last is reported by
  `getUnreadData()` under `TPrivacyCategory::UnknownBlock` and removed by a scrub of everything. This now
  holds for the Exif fields of every directory (`TEXIF::PictureTags`, `PrivacyTags`), XMP
  properties and whatever else a packet holds (`TXMP::PictureProperties`), IPTC datasets
  (`TIPTC::KeptDatasets`), Photoshop resources (`TPhotoshopIRB::KeptResources`), the `INFO` and `exif`
  tags, lists and header chunks of an AVI, a movie's user data and boxes, and the items of a
  HEIF. Where a list of what to remove was all there was, whatever it did not name stayed in
  the file and nothing said so.
- **An AVI's stream data** (`strd`) is sorted by how it begins. A camera's (Fujifilm's,
  Casio's, Samsung's: `TAVI::CameraStreamData`) goes with the maker notes. Any other is the
  codec's, which some codecs cannot play the stream without: a scrub keeps it,
  `getStreamDataLength()` says how much a file holds, and `setRemoveStreamData(true)` has it
  reported and removed as an unknown block.
- **Photoshop's layers in a TIFF** (tag 37724, ImageSourceData) go under `Thumbnail`: the
  picture as it was before it was flattened, with whatever a crop or a redaction took out.
- **Bytes no field owns** in a TIFF file or an Exif block are found as the block is parsed:
  `TTIFFDocument::getUnownedRanges()`, `dropUnowned()`, `getDropsUnowned()`. They are reported
  as `bytes no field owns` and go with a scrub of unknown blocks; a fresh layout never carried
  them, and a block written as it was read no longer keeps them once they were asked to go.
- **HEIF and AVIF thumbnails go under `Thumbnail`**: the items a `thmb` reference names, with
  what refers to them alone, are taken out of the item tables and their bytes zeroed, `meta`
  keeping its length by free space of its own (`TBMFF::findThumbnailItems()`,
  `removeThumbnailItems()`).
- **Media data no item names**, in a still: reported as `media data no item names` and zeroed
  as an unknown block.
- **Content credentials are a privacy category**: `TPrivacyCategory::ContentCredentials`, part of `All`. A
  scrub of it removes the JUMBF boxes of a JPEG or a JPEG XL file and the `jumb` and `c2pa`
  items of a HEIF: a C2PA manifest says who made a picture, with what, and out of which others.
- **Trailing data on PNG, WebP, AVI and every other RIFF file**: `TPNG::getTrailingData()`,
  `getTrailingLength()` and `removeTrailingData()`, and the same three on `TRIFF`. What follows
  a PNG's last chunk is kept on a write, reported as `data after the end of the image` and
  removed under `TPrivacyCategory::TrailingData`. A RIFF container ends where its size says and not where
  the file does: the few bytes it counts as its own after its last chunk, the RIFF chunks of
  one form that follow it (`getSegmentForm()`, `getSegmentsLength()`, `removeSegments()`) and
  the rest are each written back where they stood. `TImageChunk::getHeldSize()` is the bytes a
  chunk holds, of which a chunk cut short by the end of the file states more.
- **OpenDML movies**: `TAVI::getHasMovieSegments()`. The `AVIX` chunks a movie longer than its
  first RIFF chunk continues in are the movie: kept by every write and by a scrub of
  everything. An index addresses them by where they lie, so the first chunk keeps its length
  ahead of them, and a write that no padding can hold is refused.
- **TIFF SubIFDs**: tag 330 is read as the directories it points at and written back with them
  (`TTIFFDocument::SubIfdsTag`, `TTIFFTag::getSubIfds()`/`setSubIfds()`, `TTIFFDocument::getAllIfds()`), and the
  IFD field type, 13, is known (`TTIFFDataType::Ifd`).
- **More ceilings on untrusted input.** `TImageFile::MaxFurtherCopies`: the second copies of a carrier
  that a scrub reads and cleans by category — 16, and 1,024 pages for a TIFF; one past it is
  an unread carrier. `TXMP::MaxAttributes`, and a count of a packet's tags and attributes
  against the part ceiling before the XML parser sees it. `TImageGraphics::getMaxDecodedPixels()` and
  `setMaxDecodedPixels()`: a picture whose header states more pixels than the budget allows
  (`TImageFile::BudgetBytesPerDecodedPixel`) is not given to GD or ImageMagick. `TICCProfile::MaxCurveSamples`.
  `TTIFFDataType::MaxUnpackedBytes`: a longer BYTE field is held as a string and not as an array of
  numbers. `TImageFile::assertHeldSize()`: what a lazy reader reads whole, beside the picture data it
  leaves in its source, counts against the file ceiling.
- **A reserve in the memory budget**: `TImageFile::BudgetReserve`, 12 MiB, which is what PHP, the
  framework and the classes of the library hold before a file is read and while one is. A
  share of the memory limit is taken of what the limit leaves after it.
- **Conformance of two formats themselves**: `validate()` reports a GIF87a that holds
  extension blocks, a PNG with an `sRGB` chunk beside an ICC profile, and PNG chunks that were
  read stating a checksum that was not theirs — the one place a damaged PNG can be told from
  a sound one, since a write states every checksum anew. `conform()` corrects the first two.
- **`TBMFF::getOverwriteShared()` and `setOverwriteShared()`**: whether an item's new bytes are
  written over bytes another item names as well. A scrub turns it on, since leaving them
  leaves what it was asked to remove.
- **`TIPTC::VendorRecords`** and **`TPhotoshopIRB::getHasUnreadIptc()`**: FotoStation's record 240 is
  kept beside the IIM records, as datasets of no known purpose; and an IPTC resource that does
  not read as a record set is told apart from none, reported, and left where it is.
- **`TJPEG::MaxIccSegments`** and **`TPhotoshopResource::MaxNameLength`**, the two limits of 255 the formats
  state in one byte.
- **Blocks a TIFF cannot place**: `TTIFFDocument::getUnplacedBlocks()` lists the strip and tile
  offsets fields that have no byte counts to pair with, or a different number of them, and
  `removeUnplacedBlocks()` removes them; see Changed for what a write does while one remains.
  `getComposedLength()` gives the length of a write without composing it, and
  `getDeferredLength()` what a lazy read left in its source.
- **A lazily opened file says what it left in its source**, and `toBinary()` refuses to hold
  more of it than a file read whole may be: `TIOException`, where `streamTo()` and `save()` copy
  the picture data through. A lazily opened JPEG, PNG, GIF frame and TIFF strip give their
  picture (`getImage()`) where it may be read whole and throw past that; before, a lazily opened
  JPEG answered false and a GIF frame decoded as empty.
- **Trailing data on HEIF, AVIF, MP4, QuickTime and JPEG XL**: `TBMFF` and `TJXL` have
  `getTrailingData()`, `getTrailingLength()` and `removeTrailingData()` for the bytes after the
  last box that are no box, reported as `data after the last box` under `TrailingData`. A still
  that stores an item there keeps it. `TJPEG::getTrailingLength()` tells the length without
  reading what a lazy read left in its source.
- **A box that was cut short is read as the box it is**: `TBMFFBox::parseCutShort()` and
  `getIsCutShort()`, for the last media data box of a movie whose download stopped and the
  codestream box of a JPEG XL file; `TBMFFBox::boundSequence()` makes every box of a run but the
  last state its length, and `TBMFFBox::scan()` steps over boxes where they lie without making
  one of any. `TBMFFItem::getContentEncoding()`, `setContentEncoding()` and `getIsXmpTyped()`.
- **A GIF is written as it was read in four more respects**: a graphic control extension keeps
  its place ahead of whatever stood between it and its image, and the form it was read in
  (`TGIFFrame::getGraphicControlSubBlocks()`, `getGraphicControlAnchor()`,
  `getDescriptorSpare()`); one that no image follows is kept; a file read without its trailer is
  written without one (`TGIF::getHasTrailer()`, `setHasTrailer()`); and an LZW minimum code size
  of 1, which files in use state, is read and kept (`TGIFLZWCompressor::MinReadCodeSize`).
  `TGIFLZWCompressor::measure()` finds where the image data of a frame ends,
  `TGIFFrame::getDataExcess()` and `trimData()` report and cut what follows, and
  `TGIFExtension::chainEnd()`, `canBeRaw()` and `truncateSubBlocks()` are the sub-block walk the
  readers share.
- **`TPNG::getHasSeparateDefaultImage()`**: whether an animation keeps a default image apart
  from its frames. The chunk types `oFFs`, `pCAL`, `sCAL`, `sTER` and `CgBI` are known
  (`TPNGChunkType::Offset`, `PixelCalibration`, `PhysicalScale`, `Stereo`, `AppleOptimized`),
  and `TPNG::MaxMeasuredImageData` is how much picture the image data is inflated to, discarding
  it, to find where it ends.
- **`TImageGraphics::getEncodedSize()`**, and `getEncodedSize()` on `IImageGraphicsLibrary`: the
  width and height a picture states, as the library that would decode it reads them. GD sizes
  WBMP and GD2 from the header it reads itself; ImageMagick pings, and answers the widest frame
  and the heights of all frames together.
- **More of a file is reported by `getUnreadData()`**, and removed by the scrub that names its
  flag. Under `UnknownBlock`:
  - in a JPEG, `bytes between the segments`, `bytes past the end of a segment`,
    `tables the picture does not use`, `segments out of place`,
    `segments under a reserved marker`, `bytes after the end of the ICC profile`, and
    `Multi-Picture index: fields of no known purpose` and
    `Multi-Picture index: bytes no field owns`;
  - in a PNG, `text chunks of unknown purpose`, `chunks a file holds one of`,
    `animation chunks no frame reaches`, `chunks not in the form of their type`,
    `bytes a chunk has no place for` and `image data after the end of the picture`;
  - in a GIF, `application extensions of unknown purpose`,
    `graphic control extensions with no image`,
    `graphic control extensions longer than the format defines`, `bytes after the image data`,
    `bytes after an application identity`, `loop extensions holding more than the loop` and
    `bytes after the color profile`;
  - in a WebP, `bytes after the alpha plane` and `bytes after the color profile`; in a TIFF,
    `bytes after the image data`;
  - in a HEIF or a movie, `item properties of unknown purpose`,
    `item entries that hold more than they describe`, `bytes before the Exif block`,
    `bytes in a box that are no box`, `bytes after the end of what a box is defined to hold`,
    `boxes of unknown purpose in a sample description` and
    `ICC profile data of unknown purpose in the profiles of other pictures`; in a JPEG XL file
    a box that is not in the form the format gives it, and
    `bytes after the end of a compressed stream`;
  - in the carriers, `properties holding more than they are defined to` (XMP),
    `bytes no resource owns` and `resources holding more than they are defined to` (Photoshop),
    `bytes outside the datasets read` (IPTC), `fields holding other than they are defined to`
    and the fields of an Exif directory there is no table for (Exif), and
    `ICC profile data of unknown purpose` (a color profile, in every format that holds one).

  Under `UnreadCarrier`: `picture information`, `JUMBF segments not read`,
  `ICC segments not read`, `XMP segments not read` and `Multi-Picture index segments not read`
  in a JPEG; `ICC profile not read` in a PNG; `boxes after the first of their kind` and
  `ICC profiles of other pictures not read` in a HEIF or a movie; `carrier fields not read`
  in an Exif block, `fields of other pages past those read` in a TIFF and
  `ICC profile fields past those read` in either. A PNG whose image
  data, or a TIFF whose strips or tiles, cannot be measured to their end says so, as
  `image data not measured`, and keeps them.
- **A GIF that ends without its trailer** is reported by `validate()` as `GIF trailer` and given
  one by `conform()`.
- **More ceilings**: `TICCProfile::UnpackedTripletSize`, `UnpackedNumberSize` and
  `UnpackedRecordSize`, `TCCITTFaxCompressor::ChangeListBytesPerColumn`,
  `TImageGraphicsImagick::BandValues`, `TBMFF::MaxAssociations` and `MaxAtomText`; see Security.
- **`TJPEG::getWidth()` and `getHeight()`** read the number of lines from a DNL segment after
  the first scan, where a frame header states none. `TJPEG::MultiPictureTags`,
  `MpTypeLargeThumbnail` and the other Multi-Picture constants name what the index of such a
  file is read by, and `XtBoxTypes` the JPEG XT boxes that are the picture's.
- **`TPhotoshopIRB::getLooseLength()`**: how many bytes of a resource block no resource owns.
  `TXMP::NS_XMLNS`.
- **`TEXIF::countPageCarriers()` and `removePageCarriers()`**: the XMP, IPTC and Photoshop
  fields of a TIFF's pages after the first, counted and removed by their place without a list of
  them.
- **ISO base media files and JPEG XL files are opened lazily**: `TBMFF::fromStreamLazy()`
  and `TJXL::fromStreamLazy()`, so every container now has a lazy reader. The payload of
  every top-level media data box, and the codestream of a JPEG XL file — a bare one too —
  stay in the source. An item of a HEIF is read from there when it is asked for, what a write
  changes is held beside the source, a scrub looks through the media data a block at a time,
  and `streamTo()` and `save()` copy it through. Under the stock 128M a 100 MiB movie is
  scrubbed and saved at a peak of 5.2 MiB, where it was refused for its length. `TBMFFBox`
  holds a payload left in its source: `deferred()`, `parseSource()`, `getIsDeferred()`,
  `getPayloadRange()`, `getPayloadLength()`, `readPayload()`, `holdsData()`,
  `patchPayload()`, `getLength()`, `getDeferredLength()` and `toPieces()`.
- **`TImageFile::sourceEnd()`**: where a seekable source ends — by a seek to its end, or by the
  size the source states where it refuses that seek (`BinaryReader::getSize()` in php-image,
  the PSR-7 `getSize()` in prado-image). Every lazy reader and `TEXIF::scanStream()` measure
  their source with it, and hold either answer to the source by two reads of a byte;
  see Fixed.
- **The end of the picture data in a TIFF's strips and tiles is measured**:
  `TTIFFRaster::measureBlocks()`, by the length of the rows for uncompressed data, by
  `TLZWCompressor::measure()`, `TPackBitsCompressor::measure()` and
  `TCCITTFaxCompressor::measure()` where the decoding of the rows stops, by the end of the zlib
  stream for Deflate (`TTIFFRaster::DeflateCompressions`) and by the end-of-image marker of a
  JPEG stream. Nothing is decoded to an image: a fax-coded block is passed over through
  the lists of its rows' changes, so it is measured whatever the pixels of the picture, and
  one report or scrub measures `TTIFF::MaxFaxWork` bytes and rows of fax-coded data
  (`getMaxFaxWork()`, `setMaxFaxWork()`; the README says what that is in pages and in
  seconds). `TTIFF::getUnreadData()` reports what
  follows as `bytes after the image data` and a scrub of unknown blocks trims it; see
  Security.
- **A reference a movie makes to media in another file** is what plays that track, and a
  scrub keeps it: `TBMFF::getDataReferenceLength()` says how many bytes of such references
  a file holds, and `setRemoveDataReferences(true)` (read back by
  `getRemoveDataReferences()`) has them reported as `references to media in other files` and
  zeroed where they lie as an unknown block.
- **A gate on opening an XMP packet that grows as it is read**: `TXMP::allowsOpening()`,
  `TXMP::BudgetBytesPerGrownByte` and `TImageFile::allowsCost()`, and a second argument to
  `TXMP::parse()` for the bytes the packet's file is held in; see Security.
  `TXMP::MaxPacketPadding`, 1 MiB, is the most padding `setPacketPadding()` takes.
- **What a kept carrier is held to, by name**: `TICCProfile::KnownTags`, `getUnknownTags()`,
  `getLooseLength()` and `removeUnknownData()`; `TPIM::getLooseLength()`;
  `TBMFF::KeyedNumberTypes`, `PropertyLengths`, `AuxiliarySubtypes` and `SampleEntryBoxes`;
  `TJXL::MaxOpenedBoxes`. `TEXIF::IccTag`, `MaxAltitude` and `MaxMillionths`,
  `TAPNGFrame::MaxDelaySeconds`, `TCCITTFaxCompressor::MaxColumns` and
  `IImageGraphicsLibrary::MinQuality` and `MaxQuality` are the bounds the setters
  under Changed keep to. `TRIFF::assertChunks()` checks a chunk list,
  `TRIFF::getHeldSize()` tells the bytes a container holds, and
  `TImageChunk::setDeferredRange()` gives a chunk left in its source another range of it.
- **`TAVI::setRemoveUnlistedMedia()`, `getRemoveUnlistedMedia()` and
  `getUnlistedMediaLength()`.** Media named for a stream the header has no list for, which the
  main header's count or an index names, is kept by a scrub and reported by `getUnreadData()`
  as `media of streams the header does not list` (`TAVI::UnlistedMedia`).
  `getUnlistedMediaLength()` says how much a file holds; `setRemoveUnlistedMedia(true)` has a
  scrub of `UnknownBlock` remove it. A chunk named for a stream nothing names is removed as
  before; see Fixed.
- **`TBMFFBox::countSequence()`** counts the boxes a walk of some bytes would make, at every
  depth, without making them, and `TJXL::findReadJumbf()` (protected) decides which `jumb`
  boxes of a file have room to be read; see Security.
- **`TTIFFDocument::BlocksPerPart`, `DeferredBlocksPerPart` and `countWith()`, and
  `TTIFFRaster::SubsamplingFactors`**: how many strips or tiles count as a part, held and left
  in the source; a read counted with another document's; and the YCbCr subsampling factors a
  raster is read at. See Security.
- **What a movie's tracks are to a scrub, by name**: `TBMFF::MediaHandlers`, `PictureHandlers`,
  `PictureEntryBoxes`, `TextHandlers`, `TextSampleEntries`, `LocationHandlers`,
  `LocationSampleEntries` and `MetadataSampleEntries`, and `TBMFF::UnlocatedTracks`, the name a
  track whose samples are not located is reported under. See Security.
- **An Exif WAVE file is scrubbed like an image**: `TEXIFAudio` implements
  `IPrivacyScrubbable` (`clearPrivateData()`, `getUnreadData()`) and reads and writes XMP in
  `_PMX` (`getXmpText()`, `setXmpText()`, `getXMP()`, `setXMP()`, `hasXMP()`). The chunks it
  keeps, reports and removes are named in `TEXIFAudio::AudioChunks`, `PaddingChunks`,
  `CarrierChunks` and `ReadOnceChunks`. See Security.
- **`TRIFFTags`**, the tags of an AVI's or a WAVE's `INFO` and `exif` lists by category
  (`PrivacyInfoTags`, `PrivacyExifTags`) and the form each kept one is held to
  (`KeptInfoTags`, `KeptExifTags`, `heldLength()`), named by a `TagsClass` constant on `TAVI`
  and `TEXIFAudio`; `TAVI::StreamChunkCodes`, the two-character codes a media chunk of each
  kind of stream is named with; and `TRIFFList::getIsMaterialized()` and `toParts()`.
- **`TTIFF::setStatedFloatRange()` and `getStatedFloatRange()`**: floating-point samples are
  shown from 0.0 to 1.0, and scaled from the stated `SMinSampleValue`–`SMaxSampleValue` only
  where this is asked for; see Changed. `TTIFF::EncodedCompressions` names the codings the
  writer encodes, `TTIFFDocument::removeIfds()` removes directories of the chain in one pass,
  and `TPackBitsCompressor::cut()` and `TTIFFRaster::cutBlock()` cut coded data to a length.
- **`TGIF::MaxLzwWork`, `getMaxLzwWork()` and `setMaxLzwWork()`**, how much image data one
  report or scrub of a GIF measures, and `TGIFFrame::getUsedIndexes()` and `getMeasureWork()`;
  `TPNG::OtherCarrierChunks` and `TJPEG::OtherCarrierIdentifiers`, the chunks and segments
  other tools keep a carrier in; `TJPEG::MaxJumbfBoxes`. See Security.
- **`TICCProfile::PrivacyTags`, `getPrivateTags()` and `removePrivateTags()`**: the text tags
  of a color profile by privacy category, which `TImageFile::clearProfilePrivateData()`
  (protected) removes wherever a profile lies; `TPhotoshopIRB::IccClass` names the class its
  copy of the profile is read with. `TEXIF::ProfileTags` names the fields that hold a profile
  (InterColorProfile, and DNG's AsShotICCProfile and CurrentICCProfile), `getProfileFields()`
  goes through them in every directory of the main run and `clearProfileFields()` cleans their
  profiles by category; `TEXIF::MaxFurtherCopies` is how many different ones an Exif block
  reads. See Security.
- **The header of a color profile can be cleared, on request**:
  `TImageFile::setClearProfileHeader(true)` (read back by `getClearProfileHeader()`) has a scrub
  zero the fields of the header of each profile that say when, on what and with what it was
  made, each by its category — the date under `Timestamp`, the device's maker, model and media
  attributes under `CameraModel`, the creator and the color management it asks for under
  `Software` (`TICCProfile::PrivacyHeaderFields`); the platform is kept. It is not the default:
  a widely shared profile, sRGB or Display P3, says the same of every file that holds it, and
  software tells it apart by its header as well as by its description. `getProfileHeaderFields()`
  reports what those fields hold, whatever the setting, by the place of each profile: the
  file's own, those a TIFF or an Exif block holds as fields (`ICC profile N (field T)`), a
  HEIF's other pictures (`ICC profile of property N`), the images of a Multi-Picture JPEG
  (`image N: …`), the Photoshop block's copy, and the profiles of carriers inside carriers. The
  setting reaches every profile a scrub cleans: `TEXIF` and `TPhotoshopIRB` have the same pair
  and report, and are handed the container's setting before they are scrubbed. `TICCProfile`
  gains `getPrivateHeaderFields()`, `clearPrivateHeaderFields()` and
  `removePrivateData($types, $header)`, the one call through which every scrub cleans a
  profile. Each field cleared counts as a removal, and the profile id goes with them, as with
  any change to a profile.
- **ISO BMFF and JPEG XL**: `TBMFFItem::getExtents()`, `getDataLength()` and
  `setFurtherExtents()` for an item of several extents; `TBMFF::ColourTypes`, `HeaderLengths`,
  `TableLengths` and `ReservedData`, what a `colr` property, a movie's headers and tables and
  their reserved fields are held to; `TJXL::getHasJpegReconstruction()` and
  `TJXLSizeHeader::getHoldsProfile()`.
- **`decompressUpTo()`** on `TLZWCompressor`, `TPackBitsCompressor` and
  `TGIFLZWCompressor`, which decodes up to a length and cuts there, where `decompress()` now
  throws past it; see Changed. `TImageGraphicsImagick::DecodedFormats`, the formats
  ImageMagick is handed, and `TIPTC::PROP_UP_TO_SIZE`, a number stored in one to four
  octets. `TXMP::hasSimpleXml()` (protected) is the seam for `ext-simplexml`, which reads a
  packet's namespace declarations in linear time; without it they are read as before.
- **`TWAVEMetadata`** reads the broadcast extension, the cart chunk, the iXML and aXML
  documents, the ID3 tag and the cue-point labels of an Exif WAVE file by their published
  layouts and cleans them by category (`BroadcastFields`, `CartFields`, `IxmlFields`,
  `AxmlFields`, `Id3PrivacyFrames`, `Id3KeptFrames`, `Id3v22Frames`, `Id3v1Fields`,
  `LabelChunks`); `TEXIFAudio::MetadataClass` names it, and `config/classMap.json` lists it. A
  picture an ID3 tag holds is opened as the image it is (`TWAVEMetadata::ImageClass`), and
  `getPictureUnread()` says what such pictures hold unread; `PictureName`, `MaxPictureType`,
  `MaxFrameSizes` and `MaxTagSize` name the rest. `TXMP::readDocument()` reads any XML document
  with the care a packet is read with. See Security.
- **`TTIFFIfd::MaxEntries` and `MaxTagId`**, the most fields a directory can state and the
  greatest field id, and `TTIFFDataType::assertValues()`, which a field checks the values it is
  given by; `TEXIFTags::encodeUtf16String()` and `decodeUtf16String()`, the text of the Windows
  XP* fields; `TMakernote::getIsBigEndian()`, the byte order a maker note is read in; and
  `TTIFFRaster::OldJpegCompression` and `cutSegments()`. See Fixed.
- **`TBMFFBox::ZeroType`**, the type of eight zero bytes, which are no box;
  `TAVI::StreamPattern`, the two characters that name a stream;
  `TICCProfile::describeUnknownData()`; and `TJPEG::PS25_IDENTIFIER` and
  `PS25_HEADER_BYTES`, Adobe's other name for the older Photoshop block and how far after it
  the resources begin. See Security and Fixed.

### Security

Reported privately, with proof-of-concept files, against v0.1.0 and the unreleased main. Each
let a small file stop a PHP process, hold it for seconds or minutes, or leave data behind that
the caller had removed. Each is fixed in this release. An entry marked *also in v0.1.0* is in
that release as well.

#### A small file could run the process out of memory

Passing the memory limit is a fatal error that no caller can catch.

- **A file of nothing but empty parts cost twenty to a hundred times its size in memory**,
  because every segment, chunk, box and block becomes an object: a 3.8 MB JPEG of empty
  segments needed 380 MB. See the part ceiling under Added.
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
- **A TIFF strip or tile that stated a negative byte count ended the process on open** (also
  in v0.1.0): the count sized an allocation, and a JPEG of 60 KB with such an Exif block ran
  out of memory. The count is now refused with the block.
- **A long BYTE field was unpacked into an array of numbers** (also in v0.1.0), at 32 bytes or
  more a byte: a megabyte of field was tens of megabytes held. Past
  `TTIFFDataType::MaxUnpackedBytes` it is held as the string it is.
- **An XMP packet with a document type declaration was parsed** (also in v0.1.0), and its
  entities expanded: a packet of a few hundred bytes became gigabytes. A packet that declares
  one now reads as absent.
- **A picture was handed to the graphics library whatever size its header stated**: 693 bytes
  that say 30,000 by 30,000 took gigabytes, in memory PHP's limit does not count where the
  library is the system's own. The stated size now has a ceiling.
- **An ICC curve stated how many samples it had, and was believed.** The count now has a
  ceiling.
- **Nested ISO boxes were copied once for each level**, so a 7 MB file nested sixteen deep
  was held thirty-two times. They are walked where they lie.
- **Each Brotli-compressed box of a JPEG XL file was allowed the whole inflation ceiling.**
  They are now judged together, in the order of the file, against one.
- **A lazy read allocated whatever length a chunk stated** (php-image only): a PNG or WebP
  of a hundred bytes claiming a chunk of two gigabytes ended `fromStreamLazy()` in a fatal
  error. The reader takes a megabyte at a time and meets the end of the stream instead.
- **A TIFF's directories were not counted, only their entries** (the unpacked numbers also in
  v0.1.0, in a TIFF file), and numbers unpacked into arrays were allowed more for every 256
  bytes of the file: a file of nothing but directories, or a few kilobytes of PNG whose Exif
  chunk inflates to megabytes of numbers, passed the memory limit. Every directory is a part, a
  pointer at one already read too, and unpacked values are held to the part ceiling with no
  allowance for length.
- **The tables of a HEIF were expanded uncounted**: the rows of `iloc`, the associations of
  `ipma`, the references of `iref` and the keys of keyed metadata are a few bytes each in the
  file and an array each when read. They are counted as parts, with the boxes and the items;
  item entries are read where they lie and not made boxes of.
- **A raster decoder sized buffers from samples a TIFF only stated**: 138 bytes that state two
  thousand million samples a pixel ended the process before the sample ceiling was asked. The
  ceilings are asked first, and the range of each sample and its planes are as many as the file
  holds.
- **A fax-coded row was decoded through lists of its changes that no ceiling counted** (also
  in v0.1.0). Each column of a row counts as more pixels (`TTIFFRaster::assertFaxColumns()`),
  and a raster over the ceiling throws `TIOException`.
- **Records of an ICC `mluc` tag that name the same bytes were each decoded** (the `mluc`
  records also in v0.1.0), and `XYZ` and `sf32` tags were unpacked whatever their length. The
  records share one decoding, decodings that pass the length of the tag read as absent, and
  each kind is unpacked within the part ceiling.
- **A raster passed to and from ImageMagick as one list of numbers** (also in v0.1.0), at over
  a hundred bytes a pixel. It passes in bands of 16,384 values.
- **A picture PHP itself cannot size was handed to the graphics library whatever size it
  stated**, and an animation was sized by its first frame. The library that is to decode the
  picture states its size first, an animation counts every frame, and bytes the library cannot
  size are not decoded.
- **Reading and writing a JPEG held its carriers several times**: a file that was mostly a
  Photoshop block took over eight times its length, and one of 15 MB ended a process under the
  stock limit. The file is held once, a segment is a place in it, and a carrier that is as read
  is written from there: about three times the length, measured. An XMP packet spread over
  extension segments is read where its segments lie and not held again: a file that is one
  such packet is read at 3.0 times its length and, the packet changed, written at 4.0.
- **A lazy read of a JPEG counted neither its segments nor the bytes it held** (also in
  v0.1.0), and a lazy read of a PNG read the image data to report on the metadata or to clean
  it. Both count what they hold, and the image data stays in the source: a PNG of 130 MiB opens
  at a peak of 2 MB.
- **A scrub listed every second copy of a carrier with a copy of its bytes**, in every format: a
  file of tens of thousands of copies was held once more for every listing. No more are listed
  than are read (`TImageFile::MaxFurtherCopies`), their bytes read when they are asked for; the
  rest are counted where they lie.
- **An XMP packet was counted in the bytes it came in and parsed in the encoding it declared**
  (also in v0.1.0), so the count was not of the text the parser read. The packet is rewritten
  as UTF-8 first, and that text is what is counted and parsed. The rewriting has a cost of its
  own — a packet in Latin-1 is as long again for every byte over 127, one in UTF-16 up to half
  as long again — so a packet is opened only where the memory budget has room for what it
  grows by beside the file it lies in (`TXMP::allowsOpening()`, at
  `TXMP::BudgetBytesPerGrownByte`, four, measured): under the stock 128M a Latin-1 packet of
  more than about 7.5 MiB whose every byte is over 127, or a UTF-16 one of more than 10. One
  that is not opened reads as absent, and is reported and removed as `XMP packet not read`. A
  packet in UTF-8 does not grow and is never refused while its file is read at all.
- **The segments between the scans of a JPEG were not counted as parts**: 2 MB of 500,000
  four-byte segments ran `getUnreadData()` out of memory. They are counted by whatever first
  walks the scan, which throws `TIOException` past the ceiling.
- **zlib inflated up to an eighth past the inflation ceiling before it refused.** A compressed
  PNG chunk is inflated 2,048 bytes of stream at a time and given up when it passes the ceiling.
- **A JPEG of nothing but two-byte tables ran a report or a scrub out of memory.** Judging
  which tables the picture uses kept a record of every table in every table segment, and the
  conditioning of an arithmetic coder is two bytes a table: a 262 KB file took 36 MB and a 1 MB
  one 140 MB, in `getUnreadData()` and in every `clearPrivateData()`, read whole or lazily, and
  cutting the tables out one at a time made the same file take over a second. The table
  segments and the scans are now gone through once, in the order a decoder meets them, holding
  the tables that wait to be used and the runs of bytes that stay in each segment. The 1 MB
  file is reported on and scrubbed in 2 MB and a few milliseconds.
- **JUMBF boxes were counted a box at a time, not with the file they lie in** (in a JPEG also
  in v0.1.0). Each group of APP11 segments in a JPEG, and each `jumb` box of a JPEG XL file,
  was read with a part count of its own: 70,000 boxes in a 561 KB JPEG ran a plain read out of
  memory at 32 MB, a 3.2 MB one at 128 MB, and the same boxes in a JPEG XL file the default
  scrub. The boxes are now counted before any is made (`TBMFFBox::countSequence()`) together
  with the segments or boxes of the file. A JUMBF box the file has no room left for is not
  read: it is reported as `JUMBF segments not read` or `metadata boxes not read`, kept by a
  rewrite and removed by the default scrub.
- **A TIFF of many small strips ended the process on a plain read, and on a report or a scrub**
  (on a lazy read also in v0.1.0). A strip has no directory entry, so the part ceiling did not
  count it, and each was a record in every list it was paired, measured and written through —
  three to six hundred bytes for a strip of two bytes: a 300 KB file needed more than a 32 MB
  limit, and 1 MB more than 128 MB. Strips and tiles are now counted against the part ceiling,
  six to the part where they are held and two where a lazy read leaves them in the source
  (`TTIFFDocument::BlocksPerPart`, `DeferredBlocksPerPart`), whatever type their fields are
  stored in, and no record is made for one: a file past its allowance throws the part-ceiling
  exception.
- **A subsampled YCbCr TIFF of one pixel decoded to 256 MB** (also in v0.1.0). The subsampling
  factors were taken as the file gave them and the units of the picture were held to no
  ceiling. A factor is 1, 2 or 4 (`TTIFFRaster::SubsamplingFactors`); any other is a raster
  that is not read, and `getImage()` answers false; the units count against the pixel ceiling
  as the pixels do.
- **A maker note of several directories was allowed the part ceiling once for each** (also in
  v0.1.0), beside what the block it lies in had used: a 144 KB TIFF ended a process allowed
  32 MB in `getMakernote()`. A note's directories are now counted with the block and with one
  another (`TTIFFDocument::countWith()`); past the allowance the note is recognized and not
  decoded, with a warning.
- **A Minolta maker note's camera-settings block was unpacked whole.** Each of its words took
  80 bytes and more, and the block may be as long as the file: a 12 MB file took 176 MB. The
  block is now read no further than its table.
- **Pages of a TIFF that named one strip were each given a copy of it, paid for once.** A whole
  read counted its parts beside the length of the data, while every page naming the strip
  copied it out. A read now pays for its parts beside the length of the data or the bytes its
  blocks copy out of it, whichever is more, so such a file is refused with the part-ceiling
  exception instead of exhausting memory. The strip is still written once for each page.
- **A RIFF list held its payload beside the chunks read out of it**, and composed itself again
  for whatever walked it: reading and scrubbing an AVI of large header lists took five to six
  times its length, where the file ceiling is sized for three. A list now lets its payload go
  once its chunks are read and is gathered once for a write; such a file is read, scrubbed and
  written back in about three times its length.
- **A decode `TLZWFilter` or `TPackBitsFilter` attached without a `maxLength` had no limit**
  (prado-image only): what a read gave it was decoded whole before the caller read a byte of
  it, and about 5 KB decoded to over 28 MB. It now decodes no more than the inflation ceiling
  (`TPNG::getMaxInflatedSize()`, named by the filter's `PngClass`) and throws `TIOException`
  for data that goes on past it.
- **Under a small memory limit a file within every ceiling could still run the process out of
  memory.** `TImageFile::BudgetReserve`, what the budget leaves aside for what is held before a
  file is read and while one is, was 8 MiB, the sibling's measure; the framework holds about
  1 MiB more and a call 0.6 MiB more again, and under a limit of 16 MB a TIFF of 1 MB was a
  fatal error. 10 MiB, measured with the classes one file loads, was not enough once the
  library grew: with every source file loaded it holds 11.7 to 12.1 MiB, and a TIFF of 0.6 MB
  within every ceiling was a fatal error at 16 MB on PHP 8.4 and 8.5 (and under 11 MiB, at 17
  MB: PHP takes memory in chunks of 2 MiB, so an odd limit holds what the even one under it
  does). The reserve is 12 MiB, the least that left no fatal error at 16, 17, 19 and 21 MB on
  PHP 8.2, 8.4 and 8.5. The sibling's is 9 MiB, for the same reason.
- **An ICC profile's tag table cost forty times its length.** A table of 65,535 entries is
  under a megabyte, and every entry became arrays of its own, sorted by a function: a JPEG of
  853 KB holding one peaked at 40 MB and a PNG of 285 KB at 36 MB, a fatal error under a
  limit of 32 MB. The places of the tags are now integers sorted as a list, copies are shared
  by their order and not through a map, and the entries count against the part ceiling at
  what each costs parsed (`TICCProfile::UnpackedEntrySize`, measured at 136 to 297 bytes,
  beside the bytes of the profile): a profile of more reads as absent and is reported as
  `ICC profile not read`. Under 64 MB the same files are read, scrubbed and written back at
  15 to 24 MB.

#### A small file could hold the processor

- **TIFF sub-IFD pointers were followed without remembering where they led** (also in
  v0.1.0). An IFD holding the Exif IFD pointer twice, both back at itself, doubled the work at
  each of 64 levels: a 349-byte JPEG never finished opening. So did a chain of distinct IFDs
  that each point twice at the next, with no loop in it. `TTIFFDocument` now reads each IFD
  once per parse, whichever pointer leads to it, and notes the others as warnings.
- **Small files took seconds to minutes of CPU** (the first five also in v0.1.0). Each of
  these is now linear in the file:
  - 32,000 JPEG segments, each looked up among all before it;
  - a TIFF directory sorted again for every field it was given;
  - subsampled YCbCr pixels and TIFF rows, each spliced into a copy of the whole raster;
  - a strip of one byte decoded as if it held the picture;
  - a GIF searched to its end for an XMP trailer once for each packet;
  - a 64-bit RIFF's size table copied for each of its entries.
- **IPTC parsing was quadratic in a repeated dataset**: each keyword read filtered and copied
  every earlier one again, so 7 MB of JPEG `APP13` segments took twenty seconds to open and a
  60 KB PNG with one compressed chunk took minutes. They are gathered and added once.
- **An XMP packet's tags and attributes were not counted** (also in v0.1.0). Each becomes a node
  costing far more than its bytes, and the XML parser's own lists are linear: a hundred thousand
  attributes on one tag held it for half a minute. They are counted against the part ceiling,
  and the attributes of one tag against `TXMP::MaxAttributes`, before the parser sees the text.
- **Extended XMP was merged a property at a time**, each looked up again in a packet that grew
  as it went: the square of their number, on open. A description is now copied whole —
  128,000 properties in 0.15 seconds.
- **An `iloc` table with zero-width fields cost 65535 steps an item.** A 60 KB HEIF took over
  forty seconds to answer `getEXIF()`. A table that states no extent lengths has its extents
  stepped over rather than read; one that states them has each recorded, as a part.
- **A CCITT fax row could fail to advance, or hold more changes than it has columns.** A row
  now has no more changes than columns, and the reference row is searched once for a row,
  not once for every code.
- **Multi-Picture entries that named the same bytes had them read once each.** An index of
  entries that share bytes is no account of the file, and is now treated as none.
- **AVI chunks of a kind were removed one at a time**, each removal reading the whole list
  again: 20,000 empty chunks, 160 KB, held a scrub past the time a request may run.
- **A scrub read every second copy of a carrier at once, and a HEIF's items once for each
  item.** Copies are read one at a time and only so many
  (`TImageFile::MaxFurtherCopies`); a HEIF is composed once for a pass, its unread items
  emptied together, and the box that holds an extent found by search and not by going
  through every box for every item.
- **The lazy GIF reader read nothing, for ever, on a file that ended inside a block**
  (prado-image only): 27 bytes held a request until it timed out.
- **More small files took seconds to minutes** (the PNG re-encoded by `setImage()`, the XMP
  packet and the GIF also in v0.1.0), each now linear in the file:
  - a JPEG XL file of many boxes, whose compressed boxes were judged again for every box, and a
    codestream in many parts, each compared with every other;
  - a movie with many keys or user data atoms, laid out again for each one a scrub removed;
  - a PNG whose compressed carrier was inflated again by every reader of it, sixty times for one
    scrub, and one of many chunks re-encoded by `setImage()`;
  - an XMP packet of many properties, each listed by a walk of the whole packet;
  - a GIF of many frames, whose list of frames was made again for every question asked of it.
- **Every compressed box of a JPEG XL file was measured to the inflation ceiling on its own**
  (where `ext-brotli` is loaded): 117 KB of 3,000 `brob` boxes held one call past thirty
  seconds, at 13 ms for a box of 39 bytes. The compressed boxes of a file are measured
  within one budget — what a box was measured to is taken from what the next may be, whether
  it opened or not — and no more than `TJXL::MaxOpenedBoxes`, 64, are measured at all. A
  box past either is not opened, and is reported under `compressed boxes not opened` as past
  what the compressed boxes of one file are measured to. That file now takes 0.04 seconds.
- **A header chunk that an AVI scrub removes was searched for through its whole list**: 28,000
  chunks of unknown purpose in 280 KB held `clearPrivateData()` for two to three seconds, and
  twice as many for four times as long. Each list is now gone through once. Reading such a
  header had a cost of the same kind where its chunks are lists: every list of a walk shares
  the walk's count of parts by reference, the properties holding it stated a type, and PHP
  checks an assignment through a reference against every typed property bound to it. The
  properties state no type.
- **Each frame of an animated PNG was measured with a search of every chunk.** Finding where a
  frame's image data ends first asked whether the file is one of Apple's optimized pictures, by
  a search of every chunk, once per frame: 14,000 frames in 896 KB held `getUnreadData()` and
  the default `clearPrivateData()` for ten seconds, and past a 30-second limit on a busy host.
  It is now found in the pass that finds the frames.
- **A TIFF's reduced-resolution pages were removed one at a time**, each removal going through
  the chain again: a thumbnail scrub of a file of thousands of pages took two and a half
  seconds. They are removed in one pass (`TTIFFDocument::removeIfds()`): 16,000 pages in
  0.07 seconds.
- **The image data of a GIF was measured however much of it there was**, at up to 0.17
  microseconds a byte, by every report and every scrub of unknown blocks. One report or scrub
  of a file now measures `TGIF::MaxLzwWork` bytes (2^24, three seconds at the worst), and
  only where unknown blocks are asked for; a frame past it is reported as
  `image data not measured` and kept. `TGIF::setMaxLzwWork()` gives a file more.
- **The lazy GIF reader stepped over data sub-blocks a read at a time**: a 14 MB file took
  24.6 seconds to open. It reads them a piece at a time, counting an extension's sub-blocks
  against the part ceiling as it holds them, and the file opens in 0.02 seconds.
- **Each PNG chunk that did not decode was given the inflation ceiling of its own** in the
  search for the first chunk of a keyword that does, and the search went through all of them:
  a file of such chunks took 2.8 seconds. They now share one ceiling for the file, and the
  search stops at its answer: 0.03 seconds.
- **An XMP packet of thousands of namespace declarations was read in time the square of their
  number**, because libxml lists an element's declarations through a copy of the element and
  the namespace axis. An element's own declarations are now listed through SimpleXML and the
  ones in scope by walking its ancestors; the same packet reads in under a third of the time.
  Without `ext-simplexml` the axis is read as before (`TXMP::hasSimpleXml()`).
- **On PHP 8.2 an XMP packet of many elements was gone through in time the square of their
  number**, because the list of an element's descendants by tag name is walked from its start
  again for each element it hands out: a packet of 20,000 elements took 1.9 seconds to report
  on and as long again to merge, and a JPEG holding it 3.9 seconds to report, scrub and report
  again. The elements are now gone through by their children (`TXMP::elementsOf()`) or by one
  XPath query: 38 and 19 milliseconds, and 75 for the JPEG.

#### A file could end in an error no caller expects, or a write in the wrong place

- **An `iloc` offset or length near 2^63 ended in a `\TypeError`**, on a write and, when the
  base and the offset overflowed together, on a plain `getEXIF()`. A location that is not a
  place in any file (`TBMFFItem::isLocatable()`) is no longer recorded: the item reads as
  holding nothing, and a write that would have to move it is refused with the documented
  `TIOException`.
- **A HEIF item stored in `idat` was written past the end of its box**, and one appended
  ahead of bytes that trail the file was not found again.
- **A HEIF whose media data comes before its tables had the picture's location moved off its
  bytes** by any edit that resized `meta`, such as setting an ICC profile, and the picture was
  then read from the wrong bytes. Only items stored after `meta` are corrected. One stored
  inside it or on both sides, or a table that does not say where every item lies, refuses the
  edit with `TIOException`.
- **A movie whose last media data box was cut short was edited as if nothing followed the movie
  box**, and the samples its tables address moved. The box is read as the box it is, and a write
  that would move it, or write after it, throws `TIOException`. So does one that would move
  bytes after the last box that an offset may address.
- **A container box shorter than its own version and flags grew on every write**, moving
  whatever followed it. It is kept as its bytes.
- **A box that ran to the end of the file swallowed a box appended after it**, so an XMP packet
  that `setXmpText()` had accepted read back as none. It states its length once another follows.
- **A 256th property association of a HEIF item and a QuickTime text atom over 65,535 bytes were
  written with a count that wrapped.** Both throw, and a refused ICC write is undone whole.
- **An `ipma` table cut short ended in an error from PHP, and a short `iloc` table in a warning
  with the edit left half done.** What a table holds is read, the rest written back as it was,
  and an edit that fails for any reason is undone.
- **A GIF's XMP extension was taken to end at the next magic trailer anywhere in the file**
  (the reading also in v0.1.0, not the scrub that removed the picture). A packet a writer had
  framed in ordinary sub-blocks swallowed every frame up to the next packet written raw, and a
  scrub of the packet that then did not parse removed the picture. An extension is raw only
  where its own sub-block walk ends on a trailer, and a payload that walk would end inside is
  written in sub-blocks.
- **`TPNG::setApngFrames()` wrote over a default image an animation keeps apart from its
  frames** (also in v0.1.0), leaving image data that no longer decoded under the new canvas.
  That image and its canvas are kept, and frames that reach past it throw
  `TInvalidDataValueException`.
- **A streamed Multi-Picture JPEG kept the index it was read with** (also in v0.1.0), pointing
  at where the further images had been, and `setImage()` dropped everything after the first
  image. `streamTo()` writes what `toBinary()` does, and `setImage()` keeps what follows the
  first image with the index true.
- **A TIFF whose strip offsets could not be paired with byte counts was written without its
  strips** (also in v0.1.0), the field left pointing at where they had been. See Changed.
- **IPTC text was written as UTF-8 under a declaration of another character set** (the case of
  text the declared set cannot hold also in v0.1.0). See Changed.
- **A lazily opened TIFF could not be decoded** (also in v0.1.0): `getImage()` ended in a
  `\TypeError`. A strip left in the source is read as it is decoded.
- **A maker note with more fields than the part ceiling allows made reading it throw.** The note
  reads as not decoded, with a warning.
- **A picture of no width or height reached GD as a `\ValueError`** (the malformed GIF and
  `isPhotoshop()` cases also in v0.1.0); `fromRgbPixels()`, `fromCmykPixels()` and `resampled()`
  answer false. A malformed GIF raised an exception for a bad argument, where the documented one
  for bad data is `TIOException`; a PNG scrub raised a deprecation on PHP 8.6, which an
  application that turns warnings into exceptions saw as a failure; and
  `TPhotoshop8BIM::isPhotoshop()` raised the framework's own `\RuntimeException` on a stream
  that does not seek, where it now throws `TInvalidDataValueException`.
- **The names XML keeps for itself were accepted as XMP prefixes and namespaces** (also in
  v0.1.0), and the setter then failed with a `\DOMException`, the property it was replacing
  already gone. `xml`, `xmlns` and their namespaces are refused with
  `TInvalidDataValueException` before anything is changed.
- **`streamTo()` wrote a lazily read file over the source it was still reading from**,
  copying picture data it had already overwritten, and said nothing: the file left was neither
  the old one nor the new. It now refuses, with `TInvalidDataValueException`, a target that is
  the source — the same stream, the same resource, a framework stream over it, a handle on the
  same file, or any of those under a framework decorator, on either side; a `TLazyOpenStream`
  not yet opened is opened to be compared, as the write would open it. A decorator of another
  make that hides what it wraps, over a stream that is not a file's, cannot be told from
  another stream; in php-image, where PSR-7 gives a decorator no way to say what it wraps, no
  decorator over such a stream can.
- **An AVI indexed by OpenDML standard indexes was rearranged.** `getCanRearrange()` looked for
  an `indx` chunk only in the header list and the lists directly in it, and answered yes for a
  media list left in the source with no `idx1`, so a write moved media that an `ix##` index
  addresses. A movie is now rearranged only where nothing of the kind is found: no `indx` in
  any header or stream list, no standard index in the media, in its record lists or beside
  it, no `AVIX` segment; a media list left in the source never is, and one that was not read
  is gone through by its chunk headers in place.

#### A path or a picture could reach more than a file

- **ImageMagick was handed whatever bytes it was given to decode**, and chose its coder by
  what they said they were — SVG and MVG among them, which can name other files and addresses
  to read. It is now given only JPEG, PNG, GIF and WebP
  (`TImageGraphicsImagick::DecodedFormats`), told by how the bytes start, and each is read with
  its own coder named. Bytes of any other format are not decoded: `getEncodedSize()` answers
  null and `decode()` false. A subclass names more formats to have them read.
- **`fromFile()` opened stream wrappers**: `php://`, `data:`, `phar://`, `http://`,
  `compress.zlib://` and any other PHP has registered, so a name that came from elsewhere could
  read the process's input, filter or decompress another file, unpack an archive or fetch a
  URL. `fromFile()` and `TEXIF::scanFile()` now open a file — a plain path, `file://`
  or `file://localhost/` — and refuse a wrapper with `TIOException`; a caller that means one
  opens the stream and hands it to `fromStream()`.
- **`save()` wrote through stream wrappers** (also in v0.1.0): `save('compress.zlib://' .
  $path)` replaced a JPEG with its bytes compressed, and any wrapper PHP has registered was
  written through. `save()` and `TEXIFAudio::save()` now refuse a path that names a wrapper
  other than `file://` with `TIOException` (`imagefile_wrapper_unwritten`), before anything is
  opened: a wrapper has no
  file to write beside and rename over, and a write that failed there would have destroyed
  what it replaced. A caller that means the stream opens a handle on it and hands that to
  `writeTo()`.
- **`save()`'s temporary file stood open to others until its bits were set, and could be made
  somewhere else.** It was made with what the process's mask allows; it is now private from
  the moment it exists (made by `tempnam()`, at 0600) until it is given the target's bits,
  before a byte is written, and it is refused, and removed, where the system made it in a
  directory other than the target's.

#### A scrub left data in the file, or reported what it had not done

- **Rewriting a HEIF or AVIF item left its old bytes in the file.** Every `setEXIF()` or
  `setXMP()` appended a new `mdat` and repointed the item, so earlier captions stayed readable
  — and so did the whole original Exif, GPS position included, after `clearPrivateData()`
  reported it removed. New bytes no longer than the old are now written over them and longer
  ones appended as before, and the old bytes are zeroed either way. A scrub no longer grows
  the file. Bytes that another `iloc` extent shares, or that lie outside an `mdat`, are not
  the item's alone and are left as they are; bytes orphaned by an earlier version or another
  tool are not found.
- **`clearPrivateData()` left what it did not read, and reported success** (the JPEG, PNG,
  GIF and WebP cases also in v0.1.0). Left behind were:
  - a second Exif or XMP segment, chunk or item, and an Exif chunk that did not parse;
  - the copies of Exif and XMP inside a Photoshop block, and the XMP, IPTC and Photoshop
    fields inside a JPEG's Exif block;
  - ImageMagick's raw profiles in a PNG and its extensions in a GIF;
  - a JPEG XL file's Brotli-compressed boxes and its JPEG reconstruction data;
  - a movie track's user data, Apple's keyed metadata and a QuickTime XMP atom, which is
    where a phone records where a video was taken.

  Now read and cleaned by category, each where it lies:
  - a second copy of the Exif block or the XMP packet;
  - a carrier in the form another tool gives it: ImageMagick's `exif`, `APP1` and `xmp` raw
    profiles in a PNG (which `getEXIF()` and `getXMP()` now read where the file has no chunk
    of the standard's own), its IPTC and Photoshop extensions in a GIF, a PNG or WebP
    Exif chunk behind the signature of a JPEG segment, the `exIf`, `zxIf` and `tXMP` chunks
    of the drafts before the PNG standard (`TPNG::OtherCarrierChunks`, in any case and in
    ExifTool's compressed form, read as the carrier where the file has no chunk of the
    standard's own and written back as that chunk), and an Exif block or XMP packet in a JPEG
    under another tool's APP1 identifier (`exif\0\0`, `EXIF\0\0`, `Exif\0\xFF`, `XMP\0`:
    `TJPEG::OtherCarrierIdentifiers`), written back under its own;
  - the further images of a Multi-Picture JPEG, each cleaned as the JPEG it is and kept,
    where the index accounts for them all;
  - a movie's metadata outside its own user data: Apple's keyed metadata by key
    (`TBMFF::getKeyedMetadata()` reads the movie's), a track's user data by atom, and a
    QuickTime XMP atom as a packet; an Adobe `uuid` box after the one the packet is read
    from, cleaned where it lies and padded to the length it had;
  - a carrier held inside another (the fields of an Exif block, the copies in a Photoshop
    block), down to the second level of nesting.

  The rest is reported by `getUnreadData()` and removed by the default scrub; see Unread
  data under Added.
- **A scrub that could not write a carrier back counted it as removed.** An Exif item stored
  in a HEIF's item data box was cleaned in memory, refused on write, and reported gone. It is
  now written where it lies, and a write-back that does fail throws.
- **A scrub of everything left what it had no name for.** Each of these is now kept as the
  picture's, removed by a category, or reported and removed as an unknown block:
  - Exif fields no specification lists, and listed ones in a directory other than the one
    they belong in; the directories under another; the pages of a TIFF after the first, with
    the carriers they hold;
  - XMP properties of other namespaces, comments, processing instructions and stray text;
  - IPTC datasets, Photoshop resources and their names, and an ICC profile that does not
    parse;
  - in a JPEG, segments between the scans, segments under reserved markers and an APP14 that
    is not Adobe's;
  - in a PNG, the first packet where it cannot be read, the `tIME` chunk and the names its
    chunks open with;
  - a GIF's plain text extension, and chunks inside the frames of a WebP animation;
  - an AVI's stream names, a camera's stream data and unknown lists;
  - a movie's handler and compressor names, header times, `uuid` boxes and tags of any type;
  - a HEIF's item names and items of no known type;
  - padding that holds data, in every format that has padding.
- **A scrub of everything left bytes that nothing in the file refers to, and a HEIF's
  thumbnail.** Bytes of a TIFF file or an Exif block that no field owns, and bytes of a still's
  media data that no item names, are where an editor leaves what it removed by unlinking it;
  both are now reported and removed as unknown blocks. A HEIF or AVIF thumbnail item — a copy
  of the picture that survives a crop — now goes under `Thumbnail`.
- **A default scrub removed the `AVIX` chunks of an OpenDML movie**, which read as chunks of
  no known purpose: the rest of the video. AVI is new in this version, so this did not ship.
- **What a scrub of everything still leaves** is stated in the README: by decision, the
  description and copyright inside an ICC profile, what an AVI stream holds for its codec, a
  reference a movie makes to media in another file, the suggested palette of a truecolor PNG,
  and fax-coded TIFF data past what one file has measured (`TTIFF::setMaxFaxWork()`);
  not reached,
  unnamed media data in a file that holds a movie, the pictures a derived thumbnail is made
  of, and the unowned bytes of a lazily opened TIFF.
- **A scrub of one category left PNG text that the category names** (also in v0.1.0). Every
  text chunk went with `Description` and with nothing else, so `Author`, `Timestamp`,
  `Location`, `CameraModel` or `Software` alone left the chunks whose keywords say exactly
  that. A text chunk goes with the category of its keyword as well, under the names the PNG
  specification and the tools in use give them, and one under a keyword of no known purpose is
  reported.
- **A thumbnail scrub left the preview image of a Multi-Picture JPEG** (also in v0.1.0): a full
  copy of the picture as it was before a crop. An image the index types a preview of the first
  goes with `Thumbnail`, and the index is cleaned of its list of image identifiers under
  `SerialNumber`.
- **What was kept for the picture was kept whatever it held** (the XMP, Exif, JPEG, PNG and GIF
  cases also in v0.1.0, and the kept Photoshop resource). A scrub of everything left, each now
  reported and removed as an unknown block:
  - XMP: everything in the Camera Raw namespace, and any text in a property kept for the
    picture; wrapper instructions that are not the packet's own, and namespace declarations
    nothing uses;
  - Photoshop: a kept resource holding something else under its number, three resources whose
    form is their writer's own (0x03FA, 0x03FD, 0x0413), and bytes between the resources of a
    block;
  - IPTC: a kept dataset holding what its number does not define, a reference to an object
    type (2:03, 2:04) that is not a number, a colon and IIM's name for that number, and bytes
    of a block outside its datasets;
  - Exif: the fields of a directory there is no table for, such as the ones behind Kodak's
    pointers, and an XMP, IPTC or Photoshop field in a directory it is not read from; a kept
    field stored in a type, at a length or in a layout its tag does not have — text under the
    tag of the picture's width stayed through every scrub — a color map in a picture that is
    not palette-colored, the DNG calibrations no converter applies, and what a PrintIM block
    holds after its last entry;
  - ICC: tags the profile specification does not define, tags in a type or at a length their
    signature does not take, and bytes no tag holds. They are removed from the profile, which
    stays unless no tag is left, in every format and in the profiles of the other pictures of
    a HEIF;
  - TIFF: what a strip or tile holds after its picture data, in uncompressed, LZW, PackBits,
    Deflate, fax-coded and JPEG data;
  - JPEG: bytes between segments, what a segment holds past its defined length, tables the
    picture does not use — a table no scan selects, a quantization table defined again after
    the scans that take it up (64 bytes that no decoder reads), one of a coding the picture is
    not in and an arithmetic conditioning segment among them, a file whose use of its tables
    cannot be told not being judged — a second Multi-Picture index, a second picture-information segment,
    extended XMP fragments the main packet does not name, APP11 segments that make no box, and
    what follows the end of an ICC profile;
  - WebP: what an alpha plane that is not compressed holds past its one byte a pixel, in a
    still and in a frame, and what a profile's chunk holds past the end of the profile;
  - PNG: a second or undecodable copy of a carrier where the first did not decode, what a
    carrier's chunk holds beside its carrier, a color profile's text chunk that holds none,
    chunks past the length of their type, one more of a chunk a file holds one of, unknown
    critical chunks, and image data after the end of the compressed stream;
  - GIF: an application extension that names no application, what follows an application's
    identity, sub-blocks a loop extension does not define, bytes after a profile's stated
    length, image data after the end of a frame, and the colors of a table that no pixel,
    background or transparent index uses, zeroed in place (`colors no pixel uses`);
  - HEIF, movies and JPEG XL: boxes of unknown type and filled free space at any depth, a second
    box where the format has one, properties of unknown type, what an item entry holds past its
    description, what an Exif item or box holds before its block, and what the item data box
    holds that no item names; a key kept for the video that holds anything but a number, what
    an item property of a fixed form holds past its length or after the name of an auxiliary
    picture, what a reference to media in this file holds, a box the description of a
    track's samples has no place for, and what a Brotli-compressed box holds after the end of
    its stream; a `colr` property of no known colour type, an `a1lx`, `amve`, `tols` or
    `iscl` property not in its form, what a movie's header or table holds past its defined
    length (`bytes after the end of what a box is defined to hold`), and reserved fields of
    `mvhd` that hold data (`reserved fields that hold data`);
  - AVI: a chunk in the media named for a stream the movie does not have, or named with a code
    its kind of stream is not (`TAVI::StreamChunkCodes`), which becomes padding of the same
    length;
  - AVI and Exif WAVE: an `INFO` tag kept as it is, or the Exif `ever` field, that holds other
    than its form (`INFO tags holding other than they are defined to`, and the same under
    `exif`).
- **Of two copies of a carrier that do not read, a scrub removed one, and a second scrub the
  other.** A removal looked again, when it ran, for what was of its kind, and once the first of
  two `iCCP` chunks, Adobe `uuid` boxes or `_PMX` chunks was gone the second was no longer a
  second; in a WebP a chunk that did not read ahead of the frames had the scrub clean the
  wrong frame. Every removal is now of the chunks, boxes and items that were found when the
  file was gone through.
- **A scrub of one category left the fields of an XMP structure that the category names**
  (also in v0.1.0). A history event, a version or a reference went whole with one category,
  so `Software` left `stEvt:softwareAgent` and `Timestamp` left `stEvt:when`. A field of a
  structure is removed by its own category wherever it lies, and 44 more names — fields of
  `stEvt`, `stRef` and `stVer`, and of the `xmpDM` and `exifEX` namespaces — have one.
- **Emptying a HEIF item that was not read zeroed bytes the XMP item was stored in too**,
  leaving a packet that no longer parsed and that nothing then cleaned. Only the bytes that are
  the item's alone are zeroed. Cleaning an item that was read did the same by writing its new
  bytes over the shared ones: during a scrub they now go over bytes shared only with items that
  are not carriers, and where another carrier shares them they are appended and only the bytes
  that are the item's alone zeroed. A table that does not locate every item refuses the scrub
  with `TIOException` before anything is changed.
- **An IPTC scrub wrote a service identifier naming this library** (also in v0.1.0) into an
  envelope that had none, and derived the envelope number from it; the next scrub replaced it
  again, so a scrub was not idempotent. A scrub writes no dataset the set did not hold, and an
  existing service identifier becomes `TIPTC::ScrubbedServiceIdentifier`.
- **The lazy JPEG reader looked for a marker differently from the reader of a whole file**
  (also in v0.1.0), and missed an Exif block the other found. One walk serves both.
- **A copy of a carrier that a scrub left empty was written back empty**, where it read as a
  carrier that does not parse and a second scrub removed it. It is removed with its chunk or
  extension. So is a Photoshop resource block that a scrub empties, which was written as an
  empty field of a TIFF or an Exif block, or an empty PNG chunk.
- **What a scrub of everything still does not reach** is stated in the README, as before: bytes
  inside the coded data of a JPEG scan, what lies inside a PNG's compressed image stream, what
  follows the picture inside a WebP's `VP8 ` or `VP8L` chunk or a compressed `ALPH` chunk, the
  compatible brands of an `ftyp` box, and the few places of an ISO BMFF file listed there.
- **A movie's tracks of positions, text and other timed metadata were kept by a scrub, with
  their samples.** A phone, an action camera and a dashcam keep where a video was taken in a
  track of its own — Apple's `mebx`, GoPro's `gpmd`, Google's `camm` — whose samples are media
  data. `clearPrivateData(All)` kept the track and every sample, and `getUnreadData()` said
  nothing. A track is now what its handler or sample description says: positions go with
  `Location`; subtitles, captions and chapter titles with `Description`; other timed metadata
  is reported as `metadata tracks not read` and any other track as `tracks of unknown purpose`,
  both removed by `All`. Pictures, sound and timecode stay. The track box becomes free space
  and its samples are zeroed where they lie, so nothing moves; a lazily opened movie is cleaned
  without reading its media data. Where the tables do not say where the samples lie —
  fragments, media in another file, a table cut short — the track is kept whole, counted as
  nothing and reported as `tracks whose samples are not located`.
- **An Exif WAVE file could not be scrubbed at all.** `TEXIFAudio`, the sound a camera records
  beside a photograph, had no `clearPrivateData()`: its maker and model, its recording time and
  its maker note stayed in every copy. It is now scrubbed like the image containers. The
  `exif` list and the `LIST INFO` tags go by category and XMP in `_PMX` is cleaned by it; the
  sound's own chunks (`fmt `, `data`, `fact`, `cue `, `smpl`, `inst`) are kept, cut to the
  length each is defined to. The broadcast extension, the cart chunk, the iXML and aXML
  documents, the ID3 tag and the cue-point labels are read by their published layouts (EBU
  Tech 3285, AES46, iXML, EBU Core and ADM, ID3v2.2, 2.3 and 2.4 and ID3v1, the RIFF `adtl`
  list; `TWAVEMetadata`) and cleaned field by field: the originator, dates, UMID and coding
  history of `bext`; the title, artist, cut and client of `cart`; the notes, place and file
  ids of iXML; EBU Core's creators, dates and identifiers; ID3 frames by category, the
  three-character ids of ID3v2.2 by the frames ID3v2.3 made of them (`Id3v22Frames`); the
  fields of an ID3v1 tag in the chunk's last 128 bytes, alone or after an ID3v2 tag, blanked
  where they lie (`Id3v1Fields`; the genre to 255, since 0 is a genre); and labels and notes
  under `Description`. A picture an ID3 tag holds (`APIC`, and `PIC` in ID3v2.2) is opened as
  the image it is, cleaned with the same flags and written back into its frame, its
  description going with `Description`; what it holds unread is reported as
  `attached picture: …`, and one that does not open stays an unread carrier, as
  `ID3 pictures and files not read`; a picture that would leave its frame, or a tag, longer
  than its header can state is refused with `TIOException` (`wavemetadata_id3_frame_too_long`,
  `wavemetadata_id3_tag_too_long`) before anything changes. The frames of numbers that describe the sound — the adjustments of volume
  and equalization, the timing codes and the tables a player seeks by — are held to their
  layouts (`TWAVEMetadata::readId3Layout()`): one that holds other than its layout, text after
  its events or a compressed form, is reported as
  `ID3 fields holding other than they are defined to`, and an adjustment named by words of
  its writer's rather than none, `track` or `album` (`Id3AdjustmentNames`) goes with
  `Description`. Fixed-layout chunks keep their length, and what the audio needs
  is kept and held to its form: the time reference, loudness, rates, track layout and the ADM
  model. One that does not read is reported as `metadata chunks that do not read` and removed
  whole. A second `INFO`, `exif` or `_PMX`, unknown chunks and tags, padding that holds data
  and what follows the container are reported as well, and each is removed whole when asked. A 64-bit file keeps its `ds64`. A WAVE file has no Exif block, ICC profile
  or IPTC record set: their getters answer null and their setters throw.
- **A scrub left the identifying text of an ICC profile.** A profiling tool fills tags with
  the device's maker and model, the sequence of profiles it was made from and the PostScript
  product it was made for (`CameraModel`); the viewing and screening conditions, the target it
  was measured from, a localized description of Apple's and the metadata dictionary
  (`Description`); the calibration date (`Timestamp`); and Apple's display make, model and
  serial (`SerialNumber`). The tags that hold names beside their numbers go with
  `Description` — the names of a printer's colorants (`clrt`, `clot`), named colors with
  their prefix and suffix (`ncl2`, and `ncol` of version 2) and the account of how the
  under-color removal and black generation were made (`bfd `) — and the identifiers and
  descriptions of a sequence of profiles (`psid`) with `CameraModel`, beside the sequence
  itself. These now go by their category (`TICCProfile::PrivacyTags`). The reserved field at
  the end of the header (also in v0.1.0), which holds zeros, kept whatever was put there
  through every scrub, header fields cleared or not: what it holds is reported with
  `ICC profile data of unknown purpose` and zeroed by `UnknownBlock`
  (`TICCProfile::getReservedLength()`; the last four bytes in a profile of version 5). The profile stays, written where it lay, with its description, copyright and
  color tags, in every container and in the Photoshop block's copy; one left with no tag is
  removed. The profiles a TIFF or an Exif block holds as fields are cleaned the same way, each
  where it lies, in every directory: the pages after the first, the pictures under a page's
  SubIFDs, the Exif directory and an Exif block's thumbnail directory, and DNG's
  AsShotICCProfile and CurrentICCProfile beside InterColorProfile (`TEXIF::ProfileTags`). Each
  different profile is read once, up to 1,024 in a TIFF file (`TTIFF::MaxFurtherCopies`) and 16
  in an Exif block (`TEXIF::MaxFurtherCopies`); the rest are reported as
  `ICC profile fields past those read` and removed as unread carriers.
- **A scrub by category did not reach the resources of an older-form Photoshop block** (a
  Photoshop 2.5 APP13 segment) that holds more than the IPTC record set: a URL in it went with
  `Author` and was never reached. Where no standard block holds a record set and the joined
  block parses, it is now the file's Photoshop block, read and cleaned with it, written back
  as it was read while unchanged and in the standard form once it is.
- **A second scrub of the same categories found what the first left in a JPEG**: copies of the
  JFXX thumbnail, the JFIF thumbnail and the picture-information segment beside the first,
  which are not read. They are now cleaned with the first by the same categories — the
  thumbnails under `Thumbnail`, the picture information under `CameraModel`, `SerialNumber`
  and `Timestamp` — and still reported as segments not read.
- **A movie kept more of its identifying atoms and keys than a scrub names.** A producer
  reference box's wall-clock time (`prft`) now goes with `Timestamp` and a QuickTime handler's
  manufacturer field is zeroed; many more user-data atoms and keyed-metadata keys have a
  category: a DJI drone's attitude and speed under `Location`, credits and titles under
  `Author` and `Description`, makers and models (`©mak`, `©mod`, `GoPr`) under `CameraModel`,
  serial numbers (`slno`, `CAME`, `©isr`) under `SerialNumber`, dates under `Timestamp`,
  firmware and encoders under `Software`, a maker's own block (`PXMN`) under `MakerNote`, cover
  art and thumbnails (`thmb`, `mcvr`) under `Thumbnail`; a key that says two things goes with
  both. An XMP packet's `xmpDM:Tracks` goes with `Description`.
- **A scrub of everything kept the application and comment segments of a TIFF's older JPEG**
  — in older-JPEG (6) strips that are whole streams, and in the stream that
  `JPEGInterchangeFormat` names — and of JPEG strips or tiles a lazy read left in the source.
  They are reported as `JPEG segments in image data` and removed under `UnknownBlock`; a block
  left in the source keeps its length, the segments zeroed where they lie, and one longer than
  the file ceiling is `image data not measured`.
- **A scrub destroyed an ISO BMFF item stored after zero bytes past the last box**, or inside a
  top-level box of no known type, padding or a `uuid` box that does not hold the packet. Eight
  zero bytes read as a box that ran to the end of the file, and such a box was blanked whole,
  every item in it with it. Eight zero bytes are now no box (`TBMFFBox::ZeroType`), and a box
  an item is stored in is emptied only of what no item names.
- **The chunks of an AVI's streams past the 99th that FFmpeg names** (`:0wb` is stream 100)
  were taken for chunks of no stream, and a full scrub replaced them with padding. Two
  characters name a stream, as two hex digits or as FFmpeg's tens and units
  (`TAVI::StreamPattern`), and a chunk either reading makes a stream's is kept.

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
  that hands `writeTo()` a handle it opened. A path that names a stream wrapper is refused
  (see Security), and only a target that exists and is not a regular file — a device, a
  pipe — is written directly.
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
- **A JPEG with fill bytes before a marker was corrupted by any write.** A marker may have
  `FF` bytes before it; read as a marker, the first took the two bytes after it for a length.
  They are kept where they stood, so the file is still written byte for byte.
- **The pictures under a TIFF's SubIFDs tag were lost by any write**, and their strips with
  them.
- **IPTC text was cut, emptied or mislabelled by an edit of something else.** A caption longer
  than its dataset allows was cut to it by the first change to any dataset: values are now held
  as read, reported by `validate()` and fitted by `conform()`. Text that is not in the
  character set its block declares was written empty, and is now read as undeclared text is.
  A designation the library cannot name stayed over text it had written as UTF-8. And a block
  holding FotoStation's record 240, or a Photoshop block that does not parse, was dropped by
  the JPEG writer whole — by-line and copyright with it.
- **A rewrite that changed nothing moved a JPEG's extended XMP whole into the extension**,
  leaving a main packet that names it and holds nothing: a reader that knows only the main
  packet then saw none of what the file had shown it. An unchanged packet is written as the
  segments it was read from.
- **An ICC profile read and written through `TICCProfile` was laid out afresh under the id of the
  bytes it had been.** A profile that was only read is written as it was read.
- **An ICC profile of more than 255 segments, and a Photoshop resource name of more than 255
  bytes, were written with a count that had wrapped.** Both now throw.
- **Bytes after a PNG's last chunk, and after a RIFF file's last whole chunk, were dropped by a
  write**, and bytes after a RIFF's stated size were read as its chunks, under sizes they
  never stated.
- **A scrub left an Exif directory it had emptied behind its pointer**, which some readers
  refuse the file for. The pointer goes with it.
- **A scrubbed XMP packet came back longer than it went in**, padded with this library's two
  kilobytes whatever the file had: it no longer fitted where it had lain, so a HEIF or an AVI
  grew by a scrub. A packet is written with the padding it had, and as writable or not as it
  said.
- **A GIF87a given an extension stayed GIF87a, and a PNG given an ICC profile kept its `sRGB`
  chunk.**
- **`save()`** replaced a file that does not allow writing, since a rename asks leave of the
  directory alone; cut a `file://localhost/` path to a relative one; and a stream that takes a
  kilobyte a call was handed the whole of the rest each time — the square of the calls.
- **Values in shapes their fields do not define raised instead of reading as absent**: a JFXX
  thumbnail cut short, a Fujifilm maker note cut before its offset, a structure where File
  Info expects text, an IPTC number of one byte, an empty path or one holding a NUL.
- **A new HEIF item took the highest id and one more**, so a file whose only item had id 65535
  could be given none; it takes the lowest that is free.
- **A JPEG was not written as it was read where it held what the reader skipped**: bytes between
  two segments, markers that take no segment, a JFIF, JFXX or older IPTC segment that does not
  parse, an extended XMP fragment the main packet does not name, and an APP11 segment that makes
  no box were all dropped by a save that changed nothing. Each is kept where it stood. APP11
  boxes are told apart by their type and instance together, a box with an eight-byte length
  keeps it in every fragment, and the boxes of JPEG XT are the picture's and stay.
- **`TJFIF::toBinary()` threw for a thumbnail the file had cut shorter than its dimensions**, so
  such a file could not be saved. It is written as it was read.
- **A compressed XMP packet in a PNG was written back plain**: a scrubbed file came out at 7.8
  MB where it now comes out at 23 KB. A packet, and a copy of any carrier, is written in the
  form it had.
- **`TPNG::setEXIF()` left a second `eXIf` chunk**, a chunk that goes by the palette could be
  placed ahead of it, and without zlib a record set that could not be written left the file half
  changed. A refused write leaves the file as it was.
- **`TEXIFTags::encodeCodedString()` wrote a comment short or empty** when the character code
  named could not hold the text. See Changed.
- **A lazy scan of a TIFF read a file differently from a whole read**: other warnings, a value
  left out at 16 MiB whatever the file ceiling, and a thumbnail read whatever length the second
  directory stated. It reads what a whole read reads; `TEXIF::scanFile()` of a directory throws
  the exception for a file that cannot be read.
- **`TEXIF::streamTo()` of a bare block with a thumbnail wrote other bytes than `toBinary()`.**
- **`TICCProfile::toBinary()` placed tags by a digest of their content**, so two tags whose
  digests collide shared one copy. Tags share a copy where their bytes are equal.
- **The GIF LZW encoder wrote its end code one bit too narrow** when the last data code filled
  the code width. `TGIF::setImage()` leaves no graphic control extension behind without an
  image.
- **`TBMFF::getItems()` took the last `infe` entry of an id for the item**, where readers take
  the first, and read no entry of version 0 or 1. A `mime` item that states a content encoding
  was read as XMP.
- **`TJPEG::setImage()` left Adobe's segment over the new pixels.** That segment says how the
  colors of the scan are stored; over a file it stated as RGB — as Adobe's software writes one,
  with no JFIF segment — a new picture coded as YCbCr was shown in the wrong colors. It is
  replaced with the frame and the scan it describes, and so are the layers JPEG XT adds to a
  picture; a vendor's own APP14 segment stays.
- **`TTIFF::setImage()` left the fields that said how the old raster was stored.** Over a tiled,
  planar or floating-point picture, one of reversed fill order or one coded for fax, the new
  strips were read as that form and decoded as another picture or as none, and the old tiles —
  the picture that had been replaced — stayed in the file. `setImage()` now removes every such
  field (`TTIFF::RasterFormTags`) and the data with it. The file's other pages and sub-images
  are left as they were.
- **`TTIFF::setEXIF()` removed fields the raster is read with: the options of a fax-coded
  picture, the tables of a JPEG-compressed one, the inks of a CMYK one, and everything TIFF/EP
  and DNG add for a raw one.** A two-dimensionally coded fax picture no longer decoded once its
  metadata had been replaced. `TTIFF::ImageTags` now holds every field a scrub keeps as the
  picture's, and a test holds the two lists together.
- **`toStream()`, `toReservedSpaceStream()` and `toFreeSpaceStream()` failed with an error that
  was not the library's where the temporary directory was full: past two megabytes the
  framework's temporary stream is a file, and its write raised a notice that PRADO turns into
  `TPhpErrorException`, or under another handler handed back a stream holding part of the
  bytes.** The stream is now made by `TStreamIOTrait::streamOf()`, which holds it to every byte
  and throws `TIOException` where it takes fewer. The fax codec's working streams are in memory,
  where nothing takes part of them.
- **A scrub could leave an XMP packet that no XML reader reads** (also in v0.1.0). A namespace
  that holds a `<`, declared as `xmlns:a="urn:&lt;x&gt;"`, was written back unescaped by
  libxml, and nothing checked what had been written. `TXMP::toXml()` and `toPacketText()` read
  back what they hand out, escape the declarations where that fails, and throw
  `TIOException` for a packet that still does not read; a namespace that does not read
  back as it was given is refused by the setters before anything is changed.
- **Without `ext-iconv`, an edit of one IPTC dataset rewrote the text of the others for good.**
  A caption in a declared ISO 8859-2, read unconverted, was written back as UTF-8 under a
  declaration that said so: other characters, and no way back. Text read where it could not
  be converted is kept as the bytes it was read in and written as those, under the
  declaration it was read with; a write that would put beside it text the declared set is
  not shown to hold throws `TIOException`. Latin-1, and Windows-1252 text with no byte
  from 0x80 to 0x9F, are read without iconv.
- **A JPEG whose Exif block shared one value area between fields could not be written after a
  scrub.** Each field was written a copy of its own, and a block of 50 KB grew past what a
  segment holds: `TIOException` on every write. Values read from the same or overlapping
  bytes that still hold them are written once, so such a block is not written longer than it
  was read.
- **The lazy readers refused a stream that seeks from its start and not from its end** (the
  JPEG reader also in v0.1.0), which PSR-7 lets any stream do and a window over part of a
  longer stream does. `fromStreamLazy()` of every container and `TEXIF::scanStream()` measure
  their source with `TImageFile::sourceEnd()`, which asks such a stream its size and, as the
  next entry says, holds the answer to the source.
- **A lazy read took its source's word for where it ends.** `TImageFile::sourceEnd()` returned
  the position after a seek to the end, or the size the source states where it refuses that
  seek. A size that was too large gave the file bytes after its end that a scrub counted as
  removed and a write failed on; one too small made `streamTo()` write the file without its end
  and say nothing. Either answer is now held to the source first — the last byte before the
  place must be there and none at it, two reads of a byte — the size is taken where the
  position does not hold, and a source that ends at neither is refused with `TIOException`.
  `fromStream()` reads such a source to wherever its bytes stop.
- **An AVI that ends at an odd length inside its media is written with the end it was read
  with** by the lazy reader and the reader of a whole file alike, a scrub that puts padding
  into the media included; the two differed by a byte.
- **A fax-coded TIFF of reversed fill order decoded to another picture**: the codes were read
  unreversed and the rows mirrored afterwards. The reversed fill order is the order of the
  bits of the codes, which are reversed before decoding.
- **An XMP packet in UTF-16 or UTF-32 with the low byte first, in the field of a TIFF or an
  Exif block (tag 700), read as absent**: the zero bytes after it were trimmed one at a time,
  the last character's among them. Padding is trimmed by whole code units.
- **A color profile whose header states less than where its tags lie was cut to that length
  by a JPEG scrub**, which left no profile, and what a WebP's or a PNG's profile chunk held
  past the profile was neither reported nor removed. A profile ends at the length it states,
  or where the last of its tags ends when that lies further, in every format.
- **A scrub that kept an XMP packet and wrote it back held the file more often than a write
  does**: a movie composed its boxes to measure them, and a JPEG kept a second copy of a
  packet read from extension segments. For a file that is one packet of 14 MiB the write
  peaks at 59 MiB in either, where it took 75 and 73.
- **GD could not encode a palette image as WebP**; it is encoded from a copy in full color.
  `TImageGraphics::resampled()` answers false for a size of no pixels or one past the decoded
  pixel ceiling, where GD raised an error of PHP's own, and an `Imagick` object that holds no
  picture is refused with `TInvalidDataValueException`, where ImageMagick threw an exception
  of its own.
- **The report of unread data wrote `2 propertys`** where it writes `2 properties`.
- **A stream filter that refused its parameters stayed on the stream** (prado-image only).
  PHP attaches a user filter unless its `onCreate()` returns false, so after the documented
  exception of `TLZWFilter`, `TPackBitsFilter` or `THorizontalPredictorFilter` the next read
  ended in an `\Error`, and with a write filter the error came when the stream was flushed,
  outside the caller's `try`. The filters now implement the framework's `create()`, whose
  refusal `TStreamFilter::onCreate()` turns into a filter PHP never attaches, and the attach
  (`attach()`, `append()`) rethrows it; this needs `pradosoft/prado` at commit `53b2902` or
  later.
- **A scrub made padding of an AVI's sound or pictures where the header listed fewer streams
  than the movie has.** A media chunk was a stream's only where the header held a `LIST strl`
  for it, so a movie whose main header stated two streams and listed one, or whose index named
  a stream with no list, lost those chunks to a scrub of `UnknownBlock` while its index went on
  naming the padding. A stream is now one the movie has where anything in the file says so: a
  stream list, the main header's count, an index entry, or an OpenDML index in the header. See
  Added.
- **The warnings of a Ricoh camera-information directory were dropped**; they are reported with
  the maker note's (`TMakernote::getWarnings()`).
- **`TTIFFTag::getIntegers()` of a long field held as bytes took twice the memory of its answer
  while it was made**: it unpacks the bytes 4,096 at a time into a list, and 1.8 MB of bytes
  now peaks at 35.7 MB, where it took 67.6.
- **`TEXIF::setValueByName()` wrote a field in whatever type the value suggested**: a version
  set by name was text, which a full scrub then removed as a field not in its form. A field is
  now written in a type its tag takes — the field's own where it has one, the
  specification's where the form allows several, then a SHORT where the number fits — and a
  value the field cannot hold is refused with `TInvalidDataValueException`
  (`exif_field_value_invalid`) before anything changes. `setValueByName($name, null)` creates
  no directory.
- **UNICODE text with no byte-order mark was read and written big-endian** whatever the byte
  order of its block. It is now in the order of the block, and in an Exif WAVE file in the
  file's; a mark still decides, and text with no block to go by stays big-endian.
- **A field with a privacy category in the GPS or Interoperability directory**, where it is not
  that directory's own, was an unknown block and kept by a scrub of its category; it now goes
  with that category.
- **The XMP and Photoshop fields of an Exif block or a TIFF are written in the type TIFF and
  Exif define for them** when set: they keep UNDEFINED where the field has it, and are
  otherwise written as BYTE, a LONG field included.
- **A number that is not finite was turned into text with a warning** from PHP 8.5, which the
  framework turns into an exception; it is written `NaN`, `INF` or `-INF`.
- **GD's black-and-white reduction made a flat white page black.** It now tells its two colors
  apart by brightness, the threshold halfway between the darkest and the brightest color used
  (128 where there is one). **ImageMagick handed out the colors of a CMYK
  picture as they were**, to `rgbPixels()`, `monoPixels()` and `paletteQuantize()`; a picture
  that is not sRGB or gray is converted on a copy first, and the caller's image is not changed.
- **A RIFF file that was only read was not always written back byte for byte**: a container
  size that says nothing, and its copy in `ds64`, were written as the real size, and a last
  chunk cut short as what it holds. Both are now written as they were read while the body and
  the chunk keep their length (`TRIFF::statedLength()`), in a list too. A `ds64` container
  size too small for the table now says nothing, so both readers agree.
- **A stream list after an AVI's header list was padded and reported**; it is read as the
  movie's stream list, numbered after the header's, and its stream name goes with
  `Description`.
- **`TTIFF::fromImage()` and `setImage()` wrote raw rows under a compression they have no
  encoder for**; they refuse one outside `TTIFF::EncodedCompressions` with
  `TInvalidDataValueException` (`tiff_compression_not_encoded`).
- **A full scrub of a TIFF was not idempotent.** A picture field of more values than it takes,
  in a type it takes, was removed, and the fields judged by it changed their verdict; it is now
  cut to the values it takes, which keeps a JPEG-coded TIFF decodable, and a field others are
  judged by counts only in a type its tag takes.
- **A TIFF directory of more than 65,535 fields was written with its count wrapped**, and a
  field id past two bytes as another field's. `TTIFFIfd::setTag()` and `setTagValues()` refuse
  an id outside 0–65,535 with `TInvalidDataValueException` (`tiff_tag_id_invalid`), and a new
  field in a directory that already holds `TTIFFIfd::MaxEntries`, with `TIOException`
  (`tiff_ifd_full`), before anything changes; `TTIFF::setEXIF()` refuses a merge that would
  pass that count with `TIOException` (`tiff_exif_too_many_fields`) before it removes
  anything.
- **`TTIFFRaster::measureBlocks()` warned for tile fields of no entries**; it does not.
- **A PackBits literal that carries bytes past the rows was measured to its end.** It is
  measured to the bytes the rows still need; the rest is reported as
  `bytes after the image data` and cut with the literal's header rewritten
  (`TPackBitsCompressor::cut()`), since libtiff stops at a literal cut short.
- **Writing an IPTC set to an older-form Photoshop block dropped the other resources in it.**
- **A JPEG setter accepted what no segment can hold**, and the write then failed. `setComment()`,
  `setJFIF()`, `setJFXX()` (which also refuses a thumbnail of no form it writes),
  `setPictureInfo()`, `setEXIF()` and `setMeta()` (the block laid out, but for the block the
  file was read with), `setICCProfile()` (more than 255 segments) and `setJumbfBoxes()` (more
  than 65,535 boxes, `TJPEG::MaxJumbfBoxes`) refuse it before anything changes
  (`jpeg_jumbf_too_many`, `jpeg_jfxx_form_unknown`). A scrub or `conform()` that would leave
  the Exif or Meta block too long for its segment throws, is not counted, and leaves the block
  as it was, read again from its segment; what the same call removed before it stays removed.
- **An IPTC record set longer than one segment, in a JPEG with no Photoshop block, was never
  written**; it is written as a Photoshop block over several APP13 segments.
- **A PNG's IPTC set read from a `Raw profile type iptc` chunk was written back as a
  `Raw profile type 8bim` chunk.** It is written back where it was read, compressed if it was,
  and a bare set as a bare set.
- **A GIF or APNG setter given a number its field cannot hold wrapped it** — the loop or play
  count, the screen and frame geometry, a delay, the background index, the aspect ratio, an
  extension's label, the ops of a frame. Every one now refuses it first, with
  `TInvalidDataValueException` (`gif_field_out_of_range`, `png_field_out_of_range`); a PNG
  field of four bytes takes up to 2^31−1.
- **A source stream that had nothing to give yet was taken to have ended**, and a file read
  from a pipe or a socket was read short. An empty read is now the end only where the stream
  says it is at its end; sixteen empty reads in a row (`TStreamIOTrait::MaxEmptyReads`) throw
  `TIOException` (`streamio_source_stalled`), and nothing is waited on.
- **`save()` to a path whose scheme PHP has no wrapper for raised a warning**; such a path is
  a relative file name, as PHP reads it.
- **A ceiling set under zero was taken**: `setMaxParts()`, `setMaxFileSize()`,
  `setMaxPixels()`, `setMaxDecodedPixels()` and `setMaxInflatedSize()` refuse it with
  `TInvalidDataValueException` (`imagefile_ceiling_invalid`) and keep the one already set.
- **An ISO BMFF item of several extents was read, written and emptied in its first.** Every
  extent is now recorded within the part ceiling, where the table states their lengths, and an
  item is read in each in turn and written in each, keeping their number and lengths: shorter
  data padded in place, longer appended end to end. `TBMFFItem::getCanEmpty()` and
  `bmff_item_not_emptiable` are gone with the case they answered.
- **An item stored after a HEIF's last box was part of its trailing data.** Trailing data is
  now only what no item names; an item there of no known purpose is emptied where it lies, and
  a removal zeroes what lies ahead of such an item and cuts what follows the last. Runs of
  zeros are not counted, so trailing data that was zeroed is not reported again.
- **A file whose movie box holds no track was treated as a movie**, under the rules for a file
  whose media data a movie's tables address. A file is now a movie where it has `moof`, or a
  `moov` that holds a `trak` or an `iloc` at any depth (`TBMFF::getIsStill()`).
- **A scrub of one category removed the keyed values of a movie that no key names**; they are
  kept and reported, and removed by `UnknownBlock`.
- **Editing a JPEG XL file made from a JPEG left a JPEG reconstruction box that no longer
  matched.** Where the file has a `jbrd` box and one box of the kind, of a known length, the
  new payload is padded to that length (zeros after Exif, spaces after XMP) and the JPEG can
  still be rebuilt; otherwise, and when the carrier is removed, the `jbrd` box goes, and
  `TJXL::getHasJpegReconstruction()` says whether it is still there.
- **An IPTC numeric dataset stored at a size its number does not have** — text in 1:20, 1:22,
  2:200, 3:60 — was cut to two bytes by an edit, or by a scrub of another category. It is
  written back as the bytes it was read in while its value is unchanged, and still reported
  and removed under `UnknownBlock`.
- **The IPTC object-data sizes (7:20, 7:90, 7:95, 9:10) are numbers of one to four octets**
  (`TIPTC::PROP_UP_TO_SIZE`), written in four; an edit no longer truncates them and a scrub of
  unknown blocks no longer removes them.
- **IPTC text in a declared set the host's iconv cannot convert from** (CSN 369103 and JIS X 0201
  on macOS and musl) was relabelled as UTF-8 by an edit. Where the conversion fails, or hands
  the bytes beyond ASCII back unchanged, the text is read unconverted, kept as its bytes and
  written back under the declaration it was read with.
- **`TIPTC::copyFrom()` is whole or not at all**: a pair that is refused puts the set back as
  it was before it was cleared. It carries text read unconverted as `mergeWith()` does;
  `copyFrom(null)` and `mergeWith(null)` leave the set as it is, as a `TMap` does, where in
  php-image they threw; and data that is neither iterable nor null is refused with
  `TInvalidDataTypeException` before anything changes, in both libraries.
- **File Info read from a file could not always be applied back.** Exif and Photoshop text is
  decoded as IPTC decodes text that declares no character set (`TIPTC::decodeUndeclared()`,
  now public) and characters XML cannot hold are dropped; text a caller sets that is not UTF-8
  or holds such characters is refused (`fileinfo_text_invalid`), a date that is not one is
  refused before anything changes, and IPTC limits cut between whole characters.
- **`TPhotoshop8BIM::isPhotoshop()` and `iptcDecode()` read a stream that hands back short
  reads as less than it holds**, and the stream form did not refuse a block that is not a
  Photoshop block as the string form does. A stream is read whole across short reads, and
  `iptcDecode()` answers null for one that is not a Photoshop block, its position restored.
- **A TIFF or Exif field took values of a form its type does not hold** — a list where text
  belongs, numbers that are not whole for an integer type, a rational that is not a pair —
  and wrote them as the word `Array` or as numbers cut, with a PHP warning for each value. It
  refuses them with `TInvalidDataValueException` (`tiff_values_invalid`) before anything
  changes (`TTIFFDataType::assertValues()`): the bytes of a field fit any type, a list only the
  values the type holds.
- **XPTitle, XPComment, XPAuthor, XPKeywords and XPSubject set by name were not the text
  Windows stores.** They are written as UTF-16LE bytes ended by a zero, in BYTE (a field
  already UNDEFINED keeps its type), and read back as text (`TEXIFTags::encodeUtf16String()`,
  `decodeUtf16String()`). Text that does not come back as it was given is refused with
  `TInvalidDataValueException` (`exif_text_not_encodable`); without iconv a write throws
  `TIOException` (`exif_iconv_required`) and a read gives the numbers.
- **SMinSampleValue and SMaxSampleValue set by name were not written in the type of the
  samples.** They are now, by the directory's BitsPerSample and SampleFormat, and a rule that
  depends on SamplesPerPixel sees the directory's value. SampleFormat, SMinSampleValue and
  SMaxSampleValue have definitions in `TEXIFTags`, which knows 223 tags.
- **A maker note's text was decoded in the byte order of the block it lies in**; it is
  decoded in the note's own (`TMakernote::getIsBigEndian()`).
- **Merging XMP packets took time the square of what they hold**: the merged descriptions
  were imported node by node, and each import reconciled the namespaces. They are written as
  text and the packet read once: measured, six descriptions of four thousand attributes went
  from 0.41 s to 0.07 s, and a thousand over four thousand namespaces from 0.31 s to 0.10 s.
  A packet that does not read back is refused with `TIOException` (`xmp_packet_unreadable`)
  and left as it was, and a DOM taken from `getDom()` before a merge is not the packet after
  it.
- **The Photoshop block's copy of the color profile was not held to what a profile is**:
  unknown tags and bytes no tag holds are reported as
  `copy of ICC profile: ICC profile data of unknown purpose` and removed with unknown blocks,
  a copy left with no tag removed.
- **A scrub of one category removed a PNG's second `Raw profile type 8bim` chunk**; it is a
  copy, cleaned where it lies, and a scrub writes only the chunk a block or set was read
  from. An emptied bare IPTC profile with no resource block to hold it is removed, where a
  scrub made a new resource block of it.
- **GD and ImageMagick reduced and quantized a flat picture differently**: ImageMagick's two
  grays gave one color an unrelated level (a gray of 81 was white), and GD shifted the color it
  quantized to by a few levels. A picture of one color is white in black and white where its
  mean is at least half bright, by both, and GD's palette is put back to the colors it stands
  for.
- **A JPEG's `Adobe_Photoshop2.5:` APP13 segment was a segment of no known purpose**; it is the
  older Photoshop block under another name (`TJPEG::PS25_IDENTIFIER`), read as that form,
  and reported as `IPTC segments not read` or `Photoshop segments not read` where it does not
  parse or holds no record set.
- **Zero padding after the last box of an ISO BMFF or JPEG XL file, or inside a box of boxes,
  was reported and removed as a box of unknown purpose**; eight zero bytes are no box.
- **A box can still be added to a still whose bytes after the last box open with eight zeros
  ahead of an item**: the zeros become the header of a `free` box holding the rest.
- **The compressed strips and tiles of a TIFF that a lazy read left in its source were not
  measured**, but for JPEG ones: each was reported as `image data not measured` and what
  followed its picture data kept. Each is now read, measured and let go, one at a time, where
  it is no longer than the file ceiling (`TTIFFRaster::canBeRead()`), so both readers report
  and trim the same bytes; fax-coded ones count against `TTIFF::MaxFaxWork` as held ones
  do, and a PackBits literal cut where it lies has its count byte patched in place.
- **A PNG's raw profile after the first of its keyword was read only once**: a second
  `Raw profile type exif`, `APP1`, `xmp` or `iptc` chunk, or a draft `exIf`, `zxIf` or `tXMP`
  chunk after the first of its type, was an unread carrier, removed whole by `All` and kept
  with its contents by a scrub of categories. Where it decodes it is now a copy of what it
  holds, as a second `8bim` chunk already was: read and cleaned by category where it lies and
  written back in the form it had, up to `TImageFile::MaxFurtherCopies`. A later color-profile
  chunk is still the picture's, read once.
  A first `Raw profile type iptc` chunk that does not decode read as an empty record set; it
  is an unread carrier.
- **A copy of a `TXMP` object shared its document with the original**, so a change to the one was a
  change to the other: `TXMP::__clone()` copies the document.
- **A merge of XMP packets raised a deprecation on PHP 8.5** (`SplObjectStorage::attach()` and
  `contains()`), which an error handler that turns notices into exceptions made a failure. The
  nodes it leaves out are kept and asked for by array access.
- **An ID3v2.3 tag whose flags name a footer was written with one**, which only ID3v2.4
  defines; it is written without. The frames of an ID3 tag were not counted against the part
  ceiling: a tag of more than the allowance reads as absent.
- **Tests that turn warnings into exceptions did not see them**: PHPUnit 10.5 lowers
  `error_reporting()` during a test, so a handler that respected it never threw
  (`TestErrors`).
- **A coverage run died at a php.ini limit of 128M when nothing was cached**: the bootstrap
  gives a measuring run at least 512M, and a test no longer asserts on megabytes with
  `assertSame`.
- **A branch-run part that died was taken for untaken branches**: it is run once more, and the
  gate names missing parts instead of reporting branches in unrelated files.

### Changed

- **The CCITT fax codec finds a code in one step.** `TCCITTFaxCompressor` looks the bits
  ahead in the data up in a table and reads the data where it lies, by the place of a bit;
  it read a bit at a time through a `TBitReader`, building a text key for every bit. The
  same data gives the same rows, the same measured lengths and the same exceptions --
  checked against the decoder it replaces on some 400,000 valid, cut, damaged and random
  inputs -- five to eleven times as fast: a page of text at 300 pixels an inch is passed
  over in 0.02 seconds where it took 0.14, and a page of half-tone in 0.5 where it took
  4.7. Decoded rows are packed, and rows to encode scanned, a byte at a time where bytes
  are of one color. The decoder's protected methods take the data and a bit position in
  place of a reader; the sibling removes its own `Util\BitReader`, which nothing else read
  through, and this repository never carried one, the reader here being the framework's.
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
  `UNICODE` or `JIS` coded string throws rather than writing it empty. IPTC text read
  unconverted is written back as the bytes it was read in. The checks are small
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
  BMFF and JPEG XL, Exif and ICC in AVI, ICC in JPEG XL, whose profile lives inside the
  codestream, and Exif, ICC and IPTC in an Exif WAVE file, which carries XMP in `_PMX`.
- Xdebug is pinned to 3.5.3 in the branch-coverage job. 3.6.0alpha1 mis-reports path coverage
  badly enough to fail the gate on unchanged code.
- **`clearPrivateData()` with no argument removes more than it did**, as the three sets above
  mean it must: fields, properties, datasets and resources of no known purpose; content
  credentials; padding that holds data; an AVI's codec stream data and the layers Photoshop
  keeps in a TIFF, which are of no purpose the library knows. Name the categories to keep
  those. Under `Description` a PNG's `iCCP`, `sPLT` and `pCAL` chunks keep only the name of
  what they are; under `Timestamp` a PNG's `tIME` chunk and the date and time a GPS position
  was fixed go too; and under `Author` the IPTC envelope's service identifier is replaced by
  `TIPTC::ScrubbedServiceIdentifier`. The description and copyright inside an ICC profile are
  left: software tells profiles apart by them. A tag the profile specification does not
  define is of no known purpose, and goes.
- **`TEXIF::PrivacyTags` lists tag ids by flag**, where it listed pairs of group and id: a field
  is removed from whichever directory holds it.
- **The default memory budget is half of what the limit leaves after `TImageFile::BudgetReserve`.**
  Under the stock 128M that is 58 MiB where it was 64: a file of 14.5 MiB, 29,696 parts. Under a
  limit of 16M a file at its ceiling had run out of memory for want of the room the library
  itself stands in.
- **A lazy read refuses a file whose parts beside the picture data pass the file ceiling**,
  where it held them three times over and ran out of memory. A scan of a TIFF leaves out, with
  a warning, the value that would pass it.
- **`TIPTC::read()` holds what it read.** A value longer than its dataset allows, or holding
  characters the dataset does not take, is no longer cut or filtered on the way in.
- **`TXMP::toPacketText()` pads by the bytes asked for**, where it padded in whole lines of 64,
  and `TXMP::parse()` takes the padding and the writability of the packet it reads.
- **`TGIF::getVersion()` answers the version the file is written as.**
- **`save()` throws for a file that does not allow writing**, and gives the new file the
  permission bits of the old without the set-user-id, set-group-id and sticky bits.
- **The suite runs without iconv and zlib.** A test of what one of them does is skipped where
  it is missing (`TestExtensions::requireIconv()`, `requireZlib()`), and one CI job runs the
  suite with their functions disabled.
- **A TIFF file whose strips cannot be told apart is not written.** Offsets with no byte counts,
  or a different number of them, name blocks whose ends nothing states: they are not held, and a
  fresh layout would leave the field pointing at where they were. `toBinary()`, `save()`,
  `streamTo()` and `getIsAsRead()` throw `TIOException` until
  `getEXIF()->getTiff()->removeUnplacedBlocks()` is called or the field is given its blocks.
  Such a file used to be written without its picture. In an Exif block the field is left out of
  a fresh layout. A strip that runs past the end of the data is what the data holds of it, the
  byte counts written being true.
- **`TEXIFTags::encodeCodedString()` writes the text whole or throws**
  `TInvalidDataValueException`: `TEXIFAudio::setUserComment()` no longer stores a comment
  without the characters its character code cannot write.
- **A TIFF may have more than 64 pages.** The chain of directories was cut at 64 and a rewrite
  lost the rest; it is as long as the file makes it, each directory a part. A file of very many
  small directories is therefore refused sooner, by the part ceiling.
  `TTIFFDocument::scanStream()` takes `null` for no cap of the caller's on one value, where it
  defaulted to 16 MiB.
- **A HEIF of very many items, or of long tables, is refused sooner**: an item, its location
  row, an association and a reference are each a part. `TImageFile::setMaxParts()` raises the
  ceiling for a file that is known. A still whose `iloc` states no extent lengths can no longer
  have `meta` resized.
- **An XMP packet reads as absent** where it declares an encoding that is none of UTF-8, UTF-16,
  UTF-32 and Latin-1, holds a second XML declaration, or holds a zero byte followed by anything
  but padding. A packet in UTF-16, UTF-32 or Latin-1 is read as before where the memory
  budget has room for what it grows by as UTF-8, and reads as absent where it has not
  (`TXMP::allowsOpening()`).
- **A scrub of everything keeps less.** `exif:SpectralSensitivity` and the Photoshop resources
  0x03FA, 0x03FD and 0x0413 are no longer kept; a kept XMP property, Photoshop resource, IPTC
  dataset, PNG chunk or JPEG segment is kept for what it is defined to hold; and the counts
  `clearPrivateData()` returns are higher by what the entries under Security name. So is a
  kept Exif field, in the types and at the counts its tag takes, a key kept for a video, for
  the number it says, and an item property of a fixed form, to its length. The offset and
  length of a JPEG stream (513, 514) go with `Thumbnail` wherever they stand, their stream
  with them, but in the directory of a TIFF file that stores its picture that way. DNG's
  profile names (50934, 50936) go with `Description`; the texts that describe one camera's
  sensor and settings (34852, 34856, 41484, 41995) with `CameraModel`;
  DevelopmentTypeDescription (41998) with `Software`; and the text that stands for a HEIF
  picture (`altt`) with `Description`.
  `TXMP::PictureProperties` is keyed by namespace and `TPhotoshopIRB::KeptResources` by id with
  the lengths each may have, for a subclass that names its own.
- **IPTC text is written in the character set its block declares**, where it was written as
  UTF-8 whatever was declared. Where that set cannot hold the text, or there is no iconv and
  nothing in the set was read unconverted, the whole set is written as UTF-8 and says so;
  text that was read unconverted is written as the bytes it was read in, under the
  declaration read. A character set named to `TIPTC::toBinary()` that
  cannot hold the text throws `TIOException`. A designation is written back as it was read.
- **`TJFIF::getImage()` answers false for a thumbnail shorter than its dimensions**, and
  `toBinary()` writes one as it was read where it threw.
- **`TJPEG::getSegments()` lists one record for each segment of the file**, a carrier spread
  over several included, and two kinds that are no segment: `fill`, the `FF` bytes before a
  marker, and `gap`, the bytes between two segments that belong to neither.
- **A lazy read of a file that ends inside a chunk or a segment reads what the file holds**, as
  the reader of a whole file does, where `TPNG::fromStreamLazy()` and `TJPEG::fromStreamLazy()`
  threw. The lazy and the whole readers of JPEG, PNG, GIF and TIFF read a file alike and refuse
  one in the same words, but for a PNG's checksums, which a lazy read does not check, and a
  GIF's data sub-blocks, which it steps over and does not count; a lazy JPEG read counts its
  parts and what it holds, and can throw for them.
- **GIF exceptions.** Rendering a frame with no pixel dimensions, or with no color table to
  render against, and a graphics library that cannot build the image, throw `TIOException`,
  where each threw `TInvalidDataValueException`; the message for no color table is
  `gif_invalid`, and `gif_no_color_table` is gone. A file that holds no image, or states a code
  size the format does not have, is refused on open; the message for an unexpected block marker
  gives its offset; and a lazy read refuses a file cut short in the words of the whole reader.
  `TGIFFrame::setMinCodeSize()` accepts 1.
- **`TImageGraphics::decode()` answers false for bytes the decoding library cannot state the
  size of**, and with ImageMagick an animation counts every frame against
  `getMaxDecodedPixels()`. `IImageGraphicsLibrary` has a new method, `getEncodedSize()`, which a
  library of the caller's own must implement.
- **`TICCProfile::setRenderingIntent()` and `setFlags()` keep the profile id**, which is no
  digest of either field, and leave a profile that was only read the bytes it was read from with
  that field changed. They used to clear the id and have the profile laid out afresh.
- **`TPNG::setApngFrames()` keeps a default image that is not a frame**, and throws for frames
  that reach past it. `TPNG::setXmpText()` writes the packet compressed where it was read from a
  compressed chunk.
- **`TBMFF::setBoxes()` and `TJXL::setBoxes()` throw** `TIOException` when a box follows one
  that is cut short, and `TBMFF::setUserDataAtom()` throws `TInvalidDataValueException` for text
  over 65,535 bytes.
- **`TEXIF::getPageCarriers()` takes a limit and gives each field's bytes as a function**, where
  it gave the bytes; the rows `findFurtherCopies()` returns may do the same.
- **A file held in so many bytes that none of the memory budget is left for its parts says so**,
  where the message named a ceiling of 0 parts.
- **A GIF read without its trailer, with a code size of 1, or with a graphic control extension
  out of the usual place is written as it was read**, where each was normalized by a save.
- **A setter refuses what the next write would fail on**, with `TInvalidDataTypeException` for
  an entry or a value of the wrong type and `TInvalidDataValueException` for any other, and
  before anything is changed, where the value was accepted and the failure came later as an
  error of PHP's own:
  - a list whose entries are not all what the list holds: `TJPEG::setJumbfBoxes()` and
    `TJXL::setJumbfBoxes()`, `TPNG::setApngFrames()` and `fromApngImages()`,
    `TGIF::setBlocks()`, `TGIFExtension::setSubBlocks()`, `TGIFFrame::setDataSubBlocks()`
    and `setGraphicControlSubBlocks()`, `TBMFFBox::setChildren()` and its constructor,
    `TRIFF::setChunks()` and `TRIFFList::setChunks()`;
  - `TBMFF::setBoxes()` for a list that does not begin with the `ftyp` box,
    `TJXL::setBoxes()` for one that does not begin with the signature box, and
    `TAVI::setInfo()` for a value that is neither text nor a number;
  - in `TXMP`, a value that is an object or a number that is not finite — an object in a list
    of keywords was dropped, or raised an error of PHP's own — a nested array as a language
    alternative, a name the XML library cannot make an element of, and padding over
    `TXMP::MaxPacketPadding`;
  - in `TIPTC`, a key that is neither an integer nor a string; and a refused `setIPTC()` or
    `mergeWith()` leaves the set as it was, where it had applied the entries before the one
    it refused;
  - a number that is not finite given to `TICCProfile::setTagCurve()` or
    `TAPNGFrame::setDelaySeconds()`, which also takes no delay longer than
    `TAPNGFrame::MaxDelaySeconds`; and a fax row width outside 1 to
    `TCCITTFaxCompressor::MaxColumns`.
- **A GPS position out of range is refused**: `TEXIF::setLatitude()` takes −90 to 90,
  `setLongitude()` −180 to 180 and `setAltitude()` up to `TEXIF::MaxAltitude` either side of
  zero, and a float given to `setValueByName()` is one a rational has room for
  (`TEXIF::MaxMillionths`). A value outside that, or one that is not a number, throws
  `TInvalidDataValueException` before anything is changed, where it was written as zero or
  raised a warning of PHP's own.
- **An encoding quality outside 0 to 100 is taken as the nearer of the two**
  (`IImageGraphicsLibrary::MinQuality`, `MaxQuality`) by both graphics libraries,
  where GD refused one with an error of PHP's own. A quality of −1 is therefore 0, and no
  longer the library's default.
- **A stream resource that says it seeks and cannot be rewound is refused** (php-image only):
  `StreamIO::rewind()` throws `\RuntimeException`, where the stream was read from where it
  stood and taken for the whole of a file it may hold the end of. prado-image already threw
  `TIOException`, and the two now agree.
- **A scrub with `Description` removes a movie's subtitle, caption and chapter-title tracks**;
  see Security.
- **The sample description of an image-sequence, auxiliary and timecode track is held to the
  boxes it has**: a timecode's tape name is an unknown block, and a `pict` or `auxv` compressor
  name goes with `Software`.
- **A TIFF whose strips or tiles are more than its part allowance is refused** with the
  part-ceiling exception, where it was read or ended the process; `setMaxParts()` or the memory
  budget raises it.
- **A YCbCr TIFF with a subsampling factor other than 1, 2 or 4 is not decoded** (`getImage()`
  answers false).
- `TMakernote::fromNote()` takes the document the note was read with as an optional sixth
  argument, and `TTIFFDocument::fromString()` a document to be counted with as an optional
  third. `TTIFFRaster::gatherBlocks()` returns a generator, and `TTIFFDocument::pairBlocks()`
  and `layoutWrites()` return lists by field and no record for each block (all three
  protected).
- **A JPEG's JUMBF box is put together from the file one box at a time** and no longer written
  out again to be compared: a file that is one large box opens in about twice its length, where
  it took four times. `TJPEG::tableRuns()` returns a generator, `findDeadTables()` returns the
  runs that stay, the bytes that go and where the tables end, and `tablesLength()` gives the
  end of the last whole table (all protected); `getUnreadData()` counts a table once where it
  was both defined again and of a coding the picture is not in.
- `TAVI::isMediaChunk()` and `countStreams()` are replaced by `streamDigits()`,
  `streamNumber()`, `readIndex()` and `findStreams()`, and `findStrayMedia()` takes the streams
  the index names as an optional argument (all protected). `readIndex()` now returns the ids
  the index names and `findStreams()` the kind and the id of each stream.
- **The codecs keep `ICompressor`'s contract**: `decompress($data, $maxLength = 0)` decodes
  without limit at zero or less and throws `TIOException` past a maximum, where it cut the
  output there;
  `decompressUpTo()` cuts, and the library's own callers use it. The arguments that follow
  come after the maximum: `TGIFLZWCompressor::decompress($data, $maxLength = 0,
  $minCodeSize = 8)` and `TCCITTFaxCompressor::decompress($data, $maxLength = 0,
  $columns = 1728, $mode = Group4, $rows = null)`.
- **Floating-point TIFF samples are shown from 0.0 to 1.0**, as other readers show them, where
  they were scaled from `SMinSampleValue`–`SMaxSampleValue` when the file stated them;
  `TTIFF::setStatedFloatRange(true)` scales from the stated range, each value read as the
  number it is in whatever type it is stored in.
- **The application segments and comments inside a JPEG-coded TIFF strip or tile are reported**
  as `JPEG segments in image data` and removed by `UnknownBlock`; Adobe's APP14 and a bare
  JFIF header are kept. So are those of the older JPEG coding (6), in a strip that is a whole
  stream and in the stream `JPEGInterchangeFormat` names, and of a JPEG block a lazy read left
  in the source, which is read to be measured within the file ceiling; see Security.
- **JPEG tables are judged only where their use can be told**: a file of one frame before its
  scans and none after them. A lossless, hierarchical or multi-frame file, or one with no frame
  before its scan, is not judged at all. A quantization table is used by a scan of a component
  that names it; a scan header that does not read keeps every table waiting, and in a
  progressive picture the tables current at the end of the image are kept, since a decoder may
  take them up there.
- **What an AVI `strf` chunk holds past its format header is the stream's codec data**, kept
  by a scrub with the `strd` chunk and covered by `TAVI::getStreamDataLength()` and
  `setRemoveStreamData()`. The header is measured by the kind of the stream: a bitmap header
  with its masks and palette for video, a wave format with what it adds for sound, the whole
  chunk for anything else.
- **The `INFO` tags `ICRP`, `ILGT` and `ISHP`** (cropped, lightness, sharpness) go with
  `Description`, and the other kept `INFO` tags and the Exif `ever` field are held to their
  form (`TRIFFTags`).
- **A JPEG XL codestream that holds an ICC profile is reported** as
  `ICC profile in the codestream`, an unread carrier, and kept: it is coded with the picture.
- `TTIFFDataType::UnpackedRationalSize` is 320 bytes, where it was 256: an unpacked rational
  was measured at 232 to 266 bytes, and a file of rationals at its allowance now reads,
  scrubs and writes in 80 percent of the budget.
- `TEXIFTags::encodeCodedString()` and `decodeCodedString()` take the byte order of the block.
- **The tests no longer assume `ext-intl` or `ext-mbstring`** (php-image only):
  `TestExtensions::requireIntl()` guards the tests of what intl itself does.
- `TTIFFDocument::MaxIfdEntries` is gone, and a directory is refused a field when it is given
  one rather than when it is written: `TTIFFIfd::MaxEntries` and `MaxTagId`; see Fixed.
- **`media data no item names` includes a top-level box an item is stored in** — one of no
  type the format defines there, padding, or a `uuid` box that does not hold the packet — in a
  movie as in a still: it is emptied of what no item names, and not removed whole.
- **An XMP packet is parsed once until its text changes**, in every container and in
  `TEXIFAudio`: `TImageFile::readXmp()` (protected) keeps the packet it parsed, by the length
  and an xxh128 digest of `getXmpText()`, so a report, a scrub and every carrier and format
  check between them read it once — a report, a scrub and a report again parsed it nine times,
  and now twice. `getXMP()` hands each caller a copy of its own, as a fresh parse did: a change
  to it is in the file once it is given to `setXMP()`, and not before. `getXMP()` and
  `setXMP()` are `TImageFile`'s, no longer each container's. A TIFF's packet is opened against
  the bytes the file holds (`getHeldSize()`), as the other containers' are. The iXML and aXML
  documents of an Exif WAVE file are read once for each chunk.
- **An ISO BMFF file sorts its boxes and reads its further copies once for a pass that changes
  nothing** — a report, or the finding of what a scrub removes — and keeps nothing past it,
  since its boxes change in place where no setter hears of it. A report sorted them 16 to 24
  times and a scrub 19 to 27; now once and four times. What either finds is the same.
- Error keys: `bmff_item_not_emptiable` is removed with `TBMFFItem::getCanEmpty()`,
  `bmff_item_bytes_unlocated` is new and `bmff_item_not_writable` is reworded; new keys are
  `exif_field_value_invalid`, `exifaudio_exif_unsupported`, `exifaudio_iptc_unsupported`,
  `exifaudio_icc_unsupported`, `tiff_compression_not_encoded`, `tiff_tag_id_invalid`,
  `tiff_ifd_full`, `tiff_exif_too_many_fields`, `tiff_values_invalid`, `jpeg_jumbf_too_many`, `jpeg_jfxx_form_unknown`, `gif_field_out_of_range`,
  `png_field_out_of_range`, `gif_lzw_work_invalid`, `streamio_source_stalled`,
  `streamio_target_is_source`, `imagefile_wrapper_unread`, `imagefile_wrapper_unwritten`,
  `imagefile_ceiling_invalid`, `compressor_output_too_long`, `compressionfilter_output_too_long`,
  `wavemetadata_id3_frame_too_long`, `wavemetadata_id3_tag_too_long` and
  `fileinfo_text_invalid` (prado-image only; the
  sibling's messages are at the throw site).
- **The sizes of a read step and a write step are named** (prado-image only):
  `TStreamIOTrait::ReadSize` (1 MiB) and `WriteSize` (64 KiB), as php-image's `StreamIO` names
  them, in place of the numbers written out in `TStreamIOTrait`, `TPNG`, `TJPEG` (whose
  `ScanBlockSize` is gone) and `TSourceRange`.

## [0.1.0] — 2026-09-04

Initial release: JPEG, TIFF, PNG, WebP/RIFF and GIF 87a/89a containers; EXIF through Exif 3.1
with makernote decoding for thirteen makers; XMP, IPTC, the Photoshop 8BIM IRB, JFIF/JFXX,
PrintIM, APP12 Picture Info and JUMBF; read-write ICC profiles with a pure-PHP matrix/TRC
transform; the LZW/GIF-LZW/PackBits/CCITT-fax/horizontal-predictor codecs; and dual
GD/ImageMagick raster conversion.
