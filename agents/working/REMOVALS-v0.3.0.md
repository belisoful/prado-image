# Files to remove from prado-image for v0.3.0

For approval; nothing on this list has been removed. 173 files, 146,390 lines. All stay in git history and in v0.2.1.

## Source: 82 files, 75,427 lines

Each has its counterpart in php-image.

- **`src/IO/Compression/`** (12): `TCCITTFaxCompressor.php`, `TGIFLZWCompressor.php`, `THorizontalPredictor.php`, `THorizontalPredictorCodec.php`, `THorizontalPredictorDecoder.php`, `THorizontalPredictorEncoder.php`, `TLZWCompressor.php`, `TLZWDecoder.php`, `TLZWEncoder.php`, `TPackBitsCompressor.php`, `TPackBitsDecoder.php`, `TPackBitsEncoder.php`
- **`src/IO/Image/`** (31): `IConformable.php`, `IImageGraphicsLibrary.php`, `IPrivacyScrubbable.php`, `TAVI.php`, `TBMFF.php`, `TConformanceCategory.php`, `TGIF.php`, `TImageChunk.php`, `TImageFile.php`, `TImageGraphics.php`, `TImageGraphicsGD.php`, `TImageGraphicsImagick.php`, `TImageGraphicsMode.php`, `TJPEG.php`, `TJXL.php`, `TJXLSizeHeader.php`, `TPNG.php`, `TPhotoshop8BIM.php`, `TPhotoshopIRB.php`, `TPhotoshopResource.php`, `TPhotoshopResourceNames.php`, `TPrivacyCategory.php`, `TRIFF.php`, `TRIFFChunkType.php`, `TRIFFList.php`, `TRIFFTags.php`, `TSourceRange.php`, `TSourceReader.php`, `TStreamIOTrait.php`, `TTIFF.php`, `TWebP.php`
- **`src/IO/Image/BMFF/`** (3): `TBMFFBox.php`, `TBMFFFileBox.php`, `TBMFFItem.php`
- **`src/IO/Image/GIF/`** (3): `TGIFBlockType.php`, `TGIFExtension.php`, `TGIFFrame.php`
- **`src/IO/Image/ICC/`** (2): `TICCProfile.php`, `TICCTransform.php`
- **`src/IO/Image/Meta/`** (15): `TEXIF.php`, `TEXIFAudio.php`, `TEXIFTags.php`, `TFileInfo.php`, `TIPTC.php`, `TIPTCRecords.php`, `TIPTCTags.php`, `TJFIF.php`, `TJFIFFormat.php`, `TJFXX.php`, `TPIM.php`, `TPictureInfo.php`, `TWAVEMetadata.php`, `TXMP.php`, `TXMPSchemas.php`
- **`src/IO/Image/Meta/JUMBF/`** (2): `TJUMBFBox.php`, `TJUMBFDescription.php`
- **`src/IO/Image/Meta/Makernote/`** (5): `TCanonMakernote.php`, `TKonicaMinoltaMakernote.php`, `TMakernote.php`, `TMakernoteTables.php`, `TMakernoteTags.php`
- **`src/IO/Image/PNG/`** (3): `TAPNGFrame.php`, `TPNGChunkType.php`, `TPNGPaletteScan.php`
- **`src/IO/Image/TIFF/`** (6): `TTIFFChangeLog.php`, `TTIFFDataType.php`, `TTIFFDocument.php`, `TTIFFIfd.php`, `TTIFFRaster.php`, `TTIFFTag.php`

## Tests: 76 files, 68,753 lines

Of the tests in them, 44 have no test of the same name in php-image:

- 7 are the stream filters' (`THorizontalPredictorTest` 6, `TSmallApiTest` 1). They are moved to `THorizontalPredictorFilterTest` and `TCompressionFilterTest`.
- 1 is about PRADO behaviors on image classes, which no longer exist.
- 36 are about streams and codecs. php-image has tests for most of these subjects under other names, matched by name and not line by line. What only a suite with PRADO can check, php-image over PRADO's own streams, is now in `TImageStreamDecoratorsTest`: all eight containers read and written through a slow stream, a resource and a window, a source that ends early, and the guard against writing over the source. The full-disk case is in `TImageStreamsTest`.

- **`tests/unit/IO/Compression/`** (6): `TCCITTFaxCompressorTest.php`, `TGIFLZWCompressorTest.php`, `THorizontalPredictorTest.php`, `TLZWCompressorTest.php`, `TPackBitsCompressorTest.php`, `TStreamCodecTest.php`
- **`tests/unit/IO/Image/`** (40): `TAVITest.php`, `TBMFFStreamingTest.php`, `TBMFFTest.php`, `TCarrierCopiesTest.php`, `TClassOverrideTest.php`, `TConformanceTest.php`, `TContainerReadWriteTest.php`, `TExtensionUseTest.php`, `TFormatEdgeTest.php`, `TGIFStreamingTest.php`, `TGIFTest.php`, `THostileInputTest.php`, `TImageFileFacadeTest.php`, `TImageFormatTest.php`, `TImageGraphicsTest.php`, `TInterleavedFibersTest.php`, `TJPEGSegmentsTest.php`, `TJPEGStreamingTest.php`, `TJXLSizeHeaderTest.php`, `TJXLStreamingTest.php`, `TJXLTest.php`, `TPNGStreamingTest.php`, `TPartCeilingTest.php`, `TPhotoshop8BIMTest.php`, `TPhotoshopDecodersTest.php`, `TPhotoshopIRBTest.php`, `TPrivacyScrubTest.php`, `TRIFFListTest.php`, `TRIFFVariantsTest.php`, `TReservedSpaceIOTest.php`, `TSetterArgumentsTest.php`, `TSmallApiTest.php`, `TSourceRangeTest.php`, `TStreamIOTest.php`, `TTIFFRasterTest.php`, `TTIFFStreamingTest.php`, `TTIFFTest.php`, `TUnreadDataTest.php`, `TWebPChunksTest.php`, `TWebPStreamingTest.php`
- **`tests/unit/IO/Image/BMFF/`** (1): `TBMFFBoxTest.php`
- **`tests/unit/IO/Image/GIF/`** (2): `TGIFExtensionTest.php`, `TGIFFrameTest.php`
- **`tests/unit/IO/Image/ICC/`** (2): `TICCProfileTest.php`, `TICCTransformTest.php`
- **`tests/unit/IO/Image/Meta/`** (16): `TEXIFAudioTest.php`, `TEXIFFieldFormsTest.php`, `TEXIFGpsHelpersTest.php`, `TEXIFInterpretTest.php`, `TEXIFModernTagsTest.php`, `TEXIFPrivacyTest.php`, `TEXIFTest.php`, `TFileInfoTest.php`, `TIPTCTest.php`, `TJFIFJFXXTest.php`, `TJUMBFTest.php`, `TMakernoteTest.php`, `TMakernoteVariantsTest.php`, `TPIMPictureInfoTest.php`, `TXMPFullTest.php`, `TXMPTest.php`
- **`tests/unit/IO/Image/PNG/`** (4): `TAPNGTest.php`, `TPNGCarriersTest.php`, `TPNGPaletteScanTest.php`, `TPNGWritingTest.php`
- **`tests/unit/IO/Image/TIFF/`** (4): `TTIFFDocumentTest.php`, `TTIFFImageDataTest.php`, `TTIFFRasterFormsTest.php`, `TTIFFScanTest.php`
- **`tests/unit/Web/app/runtime/`** (1): `.gitignore`

## Test tools and the trial's own files: 10

- **`/`** (1): `phpunit-trial.xml`
- **`tests/test_tools/`** (9): `ICCProfileBuilder.php`, `TChunkedWriteStream.php`, `TestErrors.php`, `TestGraphics.php`, `TestIOHelper.php`, `TestPsr7Stream.php`, `TestScriptedStream.php`, `trial_aliases.php`, `trial_translate.py`

## Notes that are also in php-image: 5

- **`agents/`** (3): `IMAGE_META_SUMMARY.md`, `CIPA_DC-008-2026-E.pdf.url`, `TIFF6.pdf.url`
- **`agents/working/`** (2): `TIFF6-coverage.md`, `bmff-riff-containers.md`

These differ between the two repositories, and are compared before they go: `agents/IMAGE_META_SUMMARY.md`, `agents/working/TIFF6-coverage.md`, `agents/working/bmff-riff-containers.md`.

## Cut down, not removed

- `config/errorMessages.txt`: 226 messages to 10. `config/classMap.json`: to the 10 classes that stay.
- `phpstan.neon.dist`: the exceptions for removed files.
- `README.md`, `CLAUDE.md`, `AGENTS.md`, the CI workflow and the two coverage gates: rewritten for what is left.

## What stays

- Source: the three filters and `TCodecErrorTrait`, `TImageStreams`, `TImageModule`, `TImageDocument`, `TImageScrubParameter`, `TImageUploadScrub`, `TImageContentValidator`, `register.php`.
- Tests: those of these classes, `TErrorMessagesTest`, and a new `TPackageTest`.
