# prado-image

A thin PRADO 4 layer over [php-image](https://github.com/belisoful/php-image) (`../php-image`),
which reads and writes the image formats and their metadata. This repository holds only what is
PRADO's: configuration, a component with events, upload scrubbing and checking, stream helpers and
stream filters.

## What belongs where

- **Anything about a format, a metadata carrier, a scrub or a ceiling is changed in php-image**,
  with its tests and its notes (`../php-image/CLAUDE.md`). Never work around php-image here.
- php-image is released first, since this requires it (`^0.3.0`). The `major.minor` of both is the
  same.
- The old names (`TJPEG`, `TEXIF`, …) are gone, with no aliases. Do not bring one back. `UPGRADE.md`
  lists what replaced each.

## Version

- **Current version: v0.3.0**, the first over php-image. Still 0.x on purpose: the API
  is not frozen, and backward compatibility is not a constraint.
- Source docblocks carry **no `@since` tags**.

## Key facts

- PSR-4 `Prado\\` → `src/`. `config/classMap.json` gives PRADO3's short names and
  `config/errorMessages.txt` the messages; Composer registers both (`extra.prado`). `TPackageTest`
  holds each to exactly what the source has. The messages are ICU patterns: an argument in quotes
  is written `''{0}''`, and `TErrorMessagesTest` renders every one.
- **Names are chosen for the day PRADO 5 drops the `T`**: without it, none may be a class of
  php-image or of the framework (`TPackageTest`). What is the same thing as in php-image has the
  same word (`MemoryBudget`, `MaxFileSize`). A property whose name begins with `On` is an event to
  a template, so none that is not one is named so.
- `src/IO/Image/register.php` is loaded by Composer's autoloader, not by the module, and tells
  php-image what PRADO's streams wrap. Without it a file read lazily can be written over its own
  source through a decorator, which destroys the picture. A new decorator class in the framework
  that is no `TStreamDecorator` is added there and to `TImageStreamDecoratorsTest`.
- `TImageModule` keeps the limits of each application in a `\WeakMap` and answers
  `ImageFile::setLimitsResolver()`, after a resolver the host has set; it never sets php-image's
  process-wide defaults. `Reserve`
  (19 MiB) is what PHP, the framework and php-image hold before a file is read. It is measured in
  the request of a page, with every class of php-image loaded, and measured again before a release:
  measured without an application, as it was at 15, it left out what a page holds.
- **`TImageUploadScrub` fails closed.** Whatever is not known to be clean is rejected: a picture
  that does not read, states no size, or throws anywhere on the way. `KeepOtherFiles` keeps only
  what is no picture at all, and says so (`getIsKept()`). Every file is clean before the first
  `OnImageScrub` is raised. It cleans at the page's `OnPreLoad`, ahead of every other handler, and
  whatever was not cleaned there in `dyPreRaiseEvent()`, ahead of `OnFileUpload`, and what a control
  holds already when it is attached at once; `TActiveFileUpload` saves its
  files without raising that event first, so the page hook is the one that covers it. PHP still
  takes the scrubbed file for an upload; only a web server can show that, which is
  `TImageUploadServerTest`.
- `TImageContentValidator` uses the client class of `TFileValidator`: PRADO's own for pictures
  refuses every format the browser cannot show, HEIC among them.
- With `RefusedData`, the validator refuses what php-image did not read as well (`RefusedUnread`,
  all of it by default), and answers an `\Error` of any kind with a refusal.
- `TImageDocument` scrubs after the `OnBeforeSave` handlers, and always once more after `OnScrub`,
  so that nothing a handler or a subclass puts back is saved. A text is written to a copy of the
  image first, so one that is refused is in no place, and none replaces an XMP packet that does not
  read unless `ReplaceUnreadXmp` is set. An unknown or empty category name throws,
  so that a typing error does not turn a scrub off. Windows' Exif fields (`XP*`) are UTF-16 and are
  read with `getTextByName()`.
- The filters refuse from the framework's `create()`, never from `onCreate()`: PHP attaches a filter
  whose `onCreate()` throws. What a codec of php-image refuses comes out as `TIOException`
  (`TCodecErrorTrait`), once: PHP calls a filter again as the stream closes. An unknown parameter is
  refused. A decode filter with no `maxLength` stops at the inflation ceiling.
- `TImageStreams` holds a stream to every byte it is given: the framework's temporary stream takes a
  part where the directory is full.
- Every class the extension creates is named by a class constant and resolved with `static::`, so a
  subclass can name its own.
- A method with branches is not passed on as a first-class callable (`static::read(...)`): Xdebug
  loses its branches. Wrap it in an arrow function.

## Checks (all must pass before commit)

```sh
php -l <file>                                        # syntax
vendor/bin/php-cs-fixer fix src   (and: fix tests)   # style (tabs; run src and tests separately)
vendor/bin/phpstan analyse --memory-limit=1G         # static analysis (level 5)
composer unittest                                    # tests (phpunit --testsuite unit)
```

The suite must pass where iconv and zlib are missing as well; a test that needs one begins with
`TestExtensions::requireIconv()` or `requireZlib()`:

```sh
php -d disable_functions=iconv,iconv_strlen,iconv_substr,iconv_strpos,iconv_strrpos,iconv_mime_encode,iconv_mime_decode,gzuncompress,gzcompress,gzinflate,gzdeflate,gzencode,gzdecode,zlib_decode,zlib_encode,inflate_init,deflate_init \
    vendor/bin/phpunit --testsuite unit
```

Every line and every branch is covered, with no exception, and both are gated:

```sh
XDEBUG_MODE=coverage vendor/bin/phpunit --testsuite unit --coverage-clover build/logs/clover.xml
php tests/test_tools/coverage-gate.php build/logs/clover.xml
php tests/test_tools/branch-run.php --jobs=4      # under a minute
php tests/test_tools/branch-gate.php build/logs/branches
```

**Change no source file while the branch run goes on.** A part that dies without a word is
Xdebug's, which has a fault CI patches (`tests/test_tools/xdebug-generator-branch.patch`); it is run
once more.

Before a release, run `agents/AUDIT_PROMPT.md` in a fresh session.

See [AGENTS.md](AGENTS.md) for the full coding standards, framework conventions, and safeguards.
