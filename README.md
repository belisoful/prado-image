# PRADO Image Extension

Image metadata in a [PRADO](https://github.com/pradosoft/prado) 4.4+ application: scrub the GPS
position out of an uploaded photo before the page sees it, refuse a file that is no picture, or
edit a caption without encoding the picture again.

The formats are read and written by [php-image](https://github.com/belisoful/php-image): JPEG,
TIFF, PNG, WebP, GIF, AVI, HEIF, AVIF, MP4, QuickTime and JPEG XL, with their Exif, XMP, IPTC,
Photoshop and ICC data. This extension is what a PRADO application needs around it.

| Class | What it does |
|---|---|
| `TImageModule` | Sets the memory limits and the graphics library from the application's configuration |
| `TImageDocument` | An image as a component: its size and text as properties, and events around opening, scrubbing and saving |
| `TImageUploadScrub` | A behavior of `TFileUpload` that cleans each picture before the page works with it |
| `TImageContentValidator` | A `TImageValidator` that reads the picture, and can refuse one that holds private data |
| `TImageStreams` | PRADO streams over an Exif block or a TIFF that protect its maker notes |
| `TLZWFilter`, `TPackBitsFilter`, `THorizontalPredictorFilter` | Stream filters over php-image's codecs |

They are in `Prado\IO\Image`, and the filters in `Prado\IO\Compression`. Everything else is
used under php-image's own names, such as `Belisoful\Image\JPEGImage`.

> Up to 0.2 this extension held a copy of php-image under names such as `TJPEG` and `TEXIF`.
> Those names are gone, with no aliases: [UPGRADE.md](UPGRADE.md) lists what replaced each.

## Installation

```sh
composer require belisoful/prado-image
```

Until PRADO 4.4 is tagged, the project needs two settings in its own `composer.json` first, since
Composer reads them from the root package only:

```json
{
    "repositories": [
        { "type": "composer", "url": "https://asset-packagist.org" }
    ],
    "minimum-stability": "dev",
    "prefer-stable": true
}
```

PHP 8.2 or higher is required. What php-image suggests is optional here too: `ext-gd` or
`ext-imagick` to decode pictures, `ext-iconv`, `ext-zlib` and `ext-brotli` for some metadata.

## Limits

An image file can ask for far more memory than its own length. php-image keeps to
about half of PHP's `memory_limit`; the module changes that for the application:

```xml
<module id="image" class="Prado\IO\Image\TImageModule"
	MemoryBudget="25%" MaxFileSize="64M" GraphicsMode="GD" />
```

`MaxFileSize`, `MaxParts`, `MaxInflatedSize`, `MaxPixels` and `MaxDecodedPixels` follow the
budget where they are not set. Several applications in one process each have their own.

## Uploads

```php
public function onInit($param)
{
	parent::onInit($param);
	$this->Upload->attachBehavior('scrub', new TImageUploadScrub());
}
```

Every picture is then cleaned before the page's `OnPreLoad` handlers, validation and
`OnFileUpload`. Attached to a control that has its files already, the behavior cleans them at once,
so set its properties before attaching it. All private data goes unless `Categories` names less, such as
`'Location, SerialNumber'` (the names of php-image's `PrivacyCategory`).

**It fails closed.** A picture that cannot be read, cleaned or written back is rejected, and so is
one that states no width or height, and a file that is no picture. A rejected file has no local
name, `HasFile` is false and `saveAs()` saves nothing.

`KeepOtherFiles` keeps a file that is in none of php-image's formats, a PDF say, **as it is**. That
includes pictures and movies php-image does not know, with any position in them: a Photoshop
document, a BigTIFF, some cameras' raw files, an old QuickTime movie with no `ftyp` box. Check the
type of the files you keep.

The event `OnImageScrub` says for each file what was removed, what was left unread, why one was
rejected (`getError()`) and whether one was kept unread (`getIsKept()`). It is raised once every
file is clean. With a `TActiveFileUpload` it is raised in the upload and again in the callback after it, where the
files are clean already and the count is 0; a rejected file is named only the first time.

To ask the user for another file instead, use the validator:

```xml
<com:TImageContentValidator ControlToValidate="Upload" MaxImageWidth="8000"
	RefusedData="Location" ErrorMessage="Please remove the position from the photo." />
```

With `RefusedData` set, a picture is also refused for what php-image does not read, since the
position may be there: in the movie a phone keeps after the picture, or in a damaged packet. Many
ordinary photos hold some such data. `RefusedUnread` names the kinds that count (`TrailingData`,
`UnreadCarrier`, `UnknownBlock`), or `None`.

The width and height are those of the picture as stored, before a rotation the file asks for.

## Documents

```php
use Prado\IO\Image\TImageDocument;

$document = new TImageDocument();
$document->open('photo.jpg');
$document->setTitle('Sunset over Bergen');
$document->setKeywords('bergen, sunset');
$document->setScrubOnSave('Location, SerialNumber');
$document->save('photo-web.jpg');
```

`Title`, `Description`, `Creator`, `Copyright` and `Keywords` are read from the XMP packet, else
the IPTC record set, else the Exif block. One that is set is written to the XMP packet, and to the
others where the file has them, or to none where one of them refuses it. A file whose XMP packet
does not read refuses every text, since a new packet would lose what the old one holds; set
`ReplaceUnreadXmp` to replace it. The events are `OnOpen`, `OnBeforeScrub`, `OnScrub`,
`OnBeforeSave` and `OnSave`. What `ScrubOnSave` names is removed after the handlers have run, so
none can put it back.

`$document->getImage()` is php-image's object, with everything else the file holds.

## Streams

php-image reads and writes PRADO's streams as it does any PSR-7 stream. The extension tells it what
PRADO's decorators wrap, so that a picture read lazily is not written over its own source. A
`TFnStream` hides what it wraps, and is not recognized: do not save a picture to one over its source.

`TImageStreams::toReservedSpaceStream()` gives a stream over the bytes of an `EXIF` or `TIFFImage`
that keeps the maker notes from being written over, and `toFreeSpaceStream()` one of all but them.
In the default mode, `Clip`, a read at a maker note gives nothing while `eof()` stays false: a loop
on `eof()` alone does not end.

```php
use Prado\IO\Compression\TLZWFilter;
use Prado\IO\TStream;

TLZWFilter::registerOnce();
$stream = TStream::fromString($lzw);
$stream->appendFilter(TLZWFilter::DecodeName, STREAM_FILTER_READ, ['maxLength' => 1000000]);
$raw = $stream->getContents();
```

A decode filter with no `maxLength` stops with a `TIOException` at the inflation ceiling. A filter
that cannot use its data, or is given a parameter it does not know, throws PRADO's exceptions. The rest of php-image throws its
own: `\UnexpectedValueException` for a file it does not read, `\RuntimeException` for one that
cannot be read or written.

## Development

```sh
composer install
composer unittest                                    # tests
vendor/bin/php-cs-fixer fix src                      # code style (tabs)
vendor/bin/php-cs-fixer fix tests
vendor/bin/phpstan analyse --memory-limit=1G         # static analysis (level 5)
```

Every line and every branch of `src` is covered, and CI holds it there:

```sh
XDEBUG_MODE=coverage vendor/bin/phpunit --testsuite unit --coverage-clover build/logs/clover.xml
php tests/test_tools/coverage-gate.php build/logs/clover.xml
php tests/test_tools/branch-run.php && php tests/test_tools/branch-gate.php build/logs/branches
```

## License

BSD-3-Clause. See [LICENSE](LICENSE).
