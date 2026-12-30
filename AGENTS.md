# PRADO Image Extension Agent Guidelines

## Build, Lint, and Test Commands

### Running Tests
- **All Unit Tests**: `vendor/bin/phpunit --testsuite unit` - runs all unit tests
- **Test Filter**: `vendor/bin/phpunit --testsuite unit --filter <test function, class, or directory>`
- **Test Diagnostics**: either command may be given the options that change only what is shown or where the run stops, to read why a test fails: `--display-notices`, `--display-warnings`, `--display-deprecations`, `--display-errors`, `--display-incomplete`, `--display-skipped`, `--stop-on-failure`, `--stop-on-error`, `--testdox`
- **Without iconv and zlib**: `php -d disable_functions=<their functions> vendor/bin/phpunit --testsuite unit` runs the suite as an installation without the two suggested extensions sees it; the list of functions is in CLAUDE.md and in the CI workflow, which runs this in one job

### Linting and Code Analysis
- **PHPStan Analysis**: `vendor/bin/phpstan analyse src/ --memory-limit=512M`
- **PHP CS Fixer (Dry-run)**: `vendor/bin/php-cs-fixer fix --dry-run src/` (check)
- **PHP CS Fixer (Fix)**: `vendor/bin/php-cs-fixer fix src/` (apply fixes)

### Build Commands
- **Install Dependencies**: `composer install` - installs all dependencies
- **Updating Dependencies**: `composer update` - updates all dependencies

## Code Style Guidelines
- "if" has a statement block after
- Use php-cs-fixer to correct code styles

### PHP Coding Standards
- Follow PSR-4 autoloading standard
- All PHP files must begin with `<?php` tag (short open tags not allowed)
- Use 1 tab for indentations (no spaces)
- All class names must be in PascalCase
- All method names must be in camelCase
- All variable names must be in camelCase
- Constants must be in SCREAMING_SNAKE_CASE
- All class properties must be declared with visibility modifiers (public, protected, private)

### Naming Conventions
- Class names: `TPascalCase` (e.g., `TComponent`)
- Class name prefix: `T*` (e.g. `TApplication`)
- Method names: `camelCase` (e.g., `getComponent`)
- Variables: `camelCase` (e.g., `$componentName`)
- Constants: `SCREAMING_SNAKE_CASE` (e.g., `MAX_RETRY_COUNT`)
- Namespace: `Prado\{Module}` (e.g., `Prado\Web\UI\TControl`)
- Template file extension: ".tpl"
- Web Page template file extension: ".page"

### Documentation Standards
- All public methods must have PHPDoc comments with:
  - `@param` for parameters
  - `@return` for return values  
  - `@throws` for exceptions
- Classes must have a clear and comprehensive docblock at the top with class description with:
  - Examples, where necessary
  - `@author` for attribution
  - `@method` for dynamic events with prefix 'dy-'; which are called (on "$this->dy-") but not defined.
- Inline comments should be in English and start with `//`
- Do NOT add `@since` tags: this extension does not track availability per symbol. Everything but the AVI, ISO BMFF and JPEG XL containers shipped in v0.1.0, and those arrived in v0.2.0, which the version note below records instead.
- All documentation should be written in present perfect tense

### Error Handling
- Use try/catch blocks for operations that can fail
- Throw appropriate PRADO exceptions (`TInvalidDataValueException`, `TInvalidOperationException`, etc.)
- Return false or null for methods that are designed to fail gracefully
- All methods should handle edge cases and validate input parameters
- Extension Exceptions use error codes (keys) defined in `config/errorMessages.txt`; the message text is purely for user information display only.

### Imports and Includes
- Use PSR-4 autoloading - no manual includes required
- All framework classes are accessed via namespace prefixes
- Third-party libraries are loaded via Composer
- Use proper `use` statements for namespaces at the top of PHP files


### Framework Specific Guidelines
- All components inherit from `TComponent` base class
- `TComponent` has features for dynamic event and extension by attached Behaviors (__call, __callStatic), dynamic properties (__get, __set, __isset, __unset), __clone, __sleep, __wakeup, and _getZappableSleepProps
- A `__clone()` of a `TComponent` subclass calls `parent::__clone()` first: the framework's copies the behaviors onto the copy, and without it the copy shared the original's and detaching one from the copy threw (`TBMFFBox`, `TTIFFIfd`, `TTIFFTag`, `TXMP`; `TTIFFDocumentTest::testACopyOfADirectoryOrAFieldHasBehaviorsOfItsOwn`). The sibling has no counterpart.
- Behaviors can be attached to any `TComponent` to alter its behavior and functionality.
- Use the event-driven programming model with events; like `onLoad`, `onInit`, `onPreRender`
- Methods with prefix 'dy' are dynamic events to call attached and active Behaviors; like 'dyShouldContinue', 'dyClone', and 'dyValidate'
- Called Dynamic Events must be documented in the class phpdoc with "@method"
- Dynamic event are implemented by attached behaviors not in the calling class
- The first parameter of a dynamic event is always filtered and returned.
- Optional class methods can directly be called on non-behavior classes as "dynamic events"
- Methods with prefix 'fx' are global events that may or may not be automatically registered depending on getAutoGlobalListen(); like 'fxAttachClassBehavior'
- getAutoGlobalListen() is optimized by class hierarchy for utility and performance
- All events are raised in specified priority order
- Follow the TApplication Lifecycle: onInitComplete (at end of TApplication::initApplication) → onBeginRequest → onLoadState → onLoadStateComplete → onAuthentication → onAuthenticationComplete → onAuthorization → onAuthorizationComplete → onPreRunService → runService → onSaveState → onSaveStateComplete → onPreFlushOutput → flushOutput → onEndRequest or onError (both at end of TApplication::run)
- Follow the TPage Lifecycle (via TPageService::runPage): onPreInit → initRecursive → onInitComplete → loadPageState (POST/Callback) → processPostData (POST/Callback) → onPreLoad → loadRecursive → processPostData (POST/Callback) → raiseChangedEvents (POST/Callback) → raisePostBackEvent (POST-only) → processCallbackEvent (Callback-only) → onLoadComplete → preRenderRecursive  onPreRenderComplete → savePageState → onSaveStateComplete → renderControl (GET/POST) → renderCallbackResponse (Callback-only) → unloadRecursive
- XML and PHP is supported for application configuration 
- TPageService::onPreRunPage gives PRADO Modules event access to the TPage Lifecycle before it runs
- Framework core updates 'framework/classes.php' with new classes; this does NOT apply to this extension (see the PSR-4 / class-map note below).
- Web Pages are PHP classes with a ".page" TTemplate file with the same base name
- UI Portlets are PHP classes with a ".tpl" TTemplate file with the same base name
- Data components should support `TActiveRecord` pattern
- All UI controls should have proper template support and state management
- This is a new, pre-release extension with no published API to preserve, so backward compatibility is NOT a constraint; prefer the better design over a compatible one
- A full check consists of the 4 checks (in order): `php -l` compile, php-cs-fixer, phpstan, phpunit (all checks must pass successfully)
- A full check must be done for code to be ready for git commit.
- The current version of this extension is **v0.2.1**: fixes over v0.2.0, which added the AVI, ISO BMFF and JPEG XL containers to v0.1.0. It targets PRADO 4.4+. Source docblocks carry no `@since` tags, and the version is the same in the sibling repository apart from a sub-fix component. The `major.minor.patch` prefix tracks the git tag, which is what Composer and Packagist read; `composer.json` carries no `version` field.
- This extension namespaces its classes under `Prado\IO\Image\`, `Prado\IO\Image\TIFF\`, `Prado\IO\Image\ICC\`, `Prado\IO\Image\Meta\`, `Prado\IO\Image\Meta\Makernote\`, and `Prado\IO\Compression\` (PSR-4 `Prado\` → `src/`); extensions do NOT update the framework's `classes.php`. Prado3 short class names are supplied via `config/classMap.json`, registered by Composer from `composer.json` `extra.prado.class-map`.
- The tag knowledge bases (`TEXIFTags`, `TMakernoteTags`, `TMakernoteTables`, `TPhotoshopResourceNames`) are fact tables from the public specs; keep them complete and factual when extending.
- EXIF rewrites must keep the makernote pinned at its original offset (the `TTIFFTag::setPreserveOffset()` invariant). The pin predicate lives in **one** place — `TTIFFDocument::isPinned()` — which both `collectPins()` (the compose reservation) and `layoutIfd()` (the actual placement) call, so the reserved-space list can never drift from what the writer pins; do not re-inline that condition. `TEXIF`/`TTIFF` surface those ranges as `getReservedSpaces()` and bridge them to the framework's reserved-space stream decorators via `toReservedSpaceStream()`/`toFreeSpaceStream()` — the decorators own the write-through mechanics, so do not reimplement reserved-space stream logic here. TIFF files are read-write: keep the `TTIFFTag::setExternalData()` strip/tile capture-and-relocate mechanism (and its offsets/byte-counts pairing) intact on any writer change.
- Raster work goes through the `Prado\IO\Compression` codecs and `TImageGraphics`; the TIFF 6.0 coverage table is `agents/working/TIFF6-coverage.md`.
- Error codes (keys) and their messages live in `config/errorMessages.txt`, registered by Composer from `composer.json` `extra.prado.error-messages`; the framework's `messages.txt` is not used.
- The classes consume the framework's IO stream layer (`TStream`, `Prado\IO\Stream\TLimitStream`, `TResourceType`) and the `Prado\IO\Compression\ICompressor` contract. Both are in `pradosoft/prado` **master** but not in a tagged release, so the requirement is plain `^4.4`, which `prado`'s `branch-alias` (`dev-master` → `4.4.x-dev`) satisfies under `minimum-stability: dev`. It sits in `require`, not `require-dev`: the classes extend and call the framework at runtime. Composer installs the framework from Packagist — there is no path repository and no symlink into a sibling checkout.
- The readers parse and rewrite the image **container** (segments/chunks); they never decode or re-encode the pixel data. Keep that property: an edit-and-save round trip must be byte-faithful outside the edited metadata.
- Known chunk/block type codes live in a per-format vocabulary — `TPNGChunkType` and `TRIFFChunkType` (4CC strings) and `TGIFBlockType` (byte labels), all `TEnumerable` — not as inline literals; reference the constants and add new codes there. These are **open vocabularies of the known codes, not closed types**: `TImageChunk::getType()` stays a raw string so unknown/private chunks round-trip byte-faithfully, so never type a chunk id as the enum or reject an id for being absent from it.
- Raster conversion is dual-backend via `TImageGraphics` (`Prado\IO\Image\TImageGraphics`), which routes to an `IImageGraphicsLibrary` implementation — `TImageGraphicsGD` or `TImageGraphicsImagick`: image-taking methods accept `\GdImage|\Imagick` and route by the image's own type, image-producing methods take an optional `TImageGraphicsMode` name (null = default; GD preferred, Imagick fallback). Do NOT call gd/imagick functions directly in the metadata classes; add the primitive to `IImageGraphicsLibrary`, implement it in BOTH backends, and delegate from the facade. When only one backend can do something, declare an `IImageGraphicsLibrary::Capability*` and gate on `TImageGraphics::supports()`; every capability needs an operation behind it (`CapabilityHighBitDepth` is the one documented exception). Prefer an honest software fallback in the weaker backend (as `TICCTransform` does for GD's ICC conversions) over approximating a result — a conversion that cannot be done exactly returns false/null so the caller can choose the capable library via `TImageGraphics::getCapableLibrary()`.

## Testing Guidelines
- The testing platform is "phpunit"
- All new code must include unit tests
- Unit test functions must comprehensively assert both typical and edge cases
- Maximal coverage of code execution paths of a class is required
- Test error conditions and exception handling
- Use mock objects where appropriate
- Functional tests should verify complete user workflows
- Tests should be isolated from each other (no shared state)
- No test reads a clock. A clock fails on a loaded machine and under a coverage driver, which makes a call many times slower — the branch run's path coverage makes linear work look superlinear, and a test that passed in the suite failed there — and passes on a machine fast enough to hide the square it is there to catch. A test of what something costs counts instead, and holds the count to a bound: the calls through a protected seam a test subclass records (`TJPEG::sortList()`, through which every sort of what a JPEG file numbers goes, and `samePlaces()`, which compares a carrier's places, recorded by `TSortingJpeg` and `TPlaceComparingJpeg` in `THostileInputTest`; `TTIFFDocument::cutLog()`), the lookups, queries and reads a subclass counts (`TPngCountingLookups` in `TPNGCarriersTest`, `TCountingJpeg`), the entries or bytes read, the records a change keeps, or the objects still alive through `\WeakReference`. A collision guard checks that what the file numbers is sorted as a list, never held in a table keyed by the numbers.
- Test images are generated in memory with `ext-gd` (imagejpeg/imagepng/imagewebp); do not commit binary image fixtures.
- Imagick-path tests must `markTestSkipped` when `ext-imagick` is not loaded; never hard-fail on a missing optional extension.
- A test of what iconv or zlib itself does — text converted from another character set, a chunk inflated or deflated — begins with `TestExtensions::requireIconv()` or `TestExtensions::requireZlib()` (`tests/test_tools/TestExtensions.php`), so it is skipped where the extension is missing; a test of how the library degrades without one overrides the `hasIconv()`/`hasZlib()` seam instead.
- When unit testing one or cluster of classes, only run the unit tests for that class or cluster/directory.
- Coverage drivers disagree about which line an `else` belongs to. Xdebug on PHP 8.1 has
  been observed marking an `else` body executed when only the `if` branch ran (measured in
  `TICCProfile::utf16BeToUtf8()`), while CI's pcov on 8.2+ reports it correctly — so a local
  100% can hide a branch no test drives. The gate in CI is the authority; when a line is
  reported uncovered there but covered locally, believe CI and write the test that actually
  exercises the branch. Do not chase it by weakening the gate.
- Coverage is gated at two depths and both are expected to hold. **Lines: 99.98%** —
  `tests/test_tools/coverage-gate.php`, run on every CI run. **Branches: 99.89%** —
  `tests/test_tools/branch-gate.php`, run by the `branches` job of
  `.github/workflows/prado-image.yml` beside it, a job of its own because measuring every branch takes minutes where the suite takes
  seconds. It is run as many short processes (`tests/test_tools/branch-run.php`) for the reason
  CLAUDE.md gives under Checks. Branch coverage is the stronger measure: it
  catches a decision that only ever goes one way, which a covered line hides. Every one of the
  remaining untaken branches — 12 at last measure, capped at 20 — is unreachable by
  construction, and most are not code anyone wrote — PHP emits an implicit
  `UnhandledMatchError` edge for a `match` behind a range guard, an implicit `return null`
  after a `while (true)` that only exits by return or throw, an implicit `default` for a
  `switch` over a validated private field, and an implicit rethrow for a multi-catch whose
  `try` can only raise the listed types. The rest are guards made redundant by an identical
  earlier check. Do not chase them. One is worth naming, because it looks testable and is
  not. `TJXLSizeHeader::readSmallDimension()` returns null when the bits run out, which they cannot:
  the codestream buffer is always a whole number of bytes, so any prefix short enough to starve
  that five-bit read fails at the one-bit `small` flag or the three-bit ratio first. The gate's
  per-file figures are **maximums with a total cap**, not exact counts: the compiler emits
  these edges, so which site carries one moves between PHP versions: two identical multi-catches can
  swap which of them carries the dead rethrow. A file under its maximum is reported, not failed. When you do have to
  chase one, the `--only` recipe in CLAUDE.md runs just the test classes that touch the file. One branch can have two records in a
  report: Xdebug files a method called through a first-class callable (`$this->method(...)`)
  under its bare name, beside the record its direct calls have, and each holds only the calls
  made that way. The gate counts the branch taken when either record has it, and even so it
  was seen to lose taken branches of a method handed on that way. So a method that has
  branches is not handed to another function as a first-class callable: wrap it
  in an arrow function, `fn (...$args) => $this->method(...$args)`, which calls it as any
  direct call does. And the closures
  of a file in a namespace share one record: php-code-coverage strips the braces Xdebug names
  a closure with, so each overwrites the last and the record is no one closure's branches.
  The gate leaves that record out and says how many files it did so for; the body of a
  closure is held to the line gate, and a decision worth a branch test belongs in a method:
  keep branch logic out of closures, which the gate does not count.
- Xdebug 3.5.3 crashes now and then while it measures paths (a SIGBUS or SIGSEGV in
  `xdebug_branch_info_mark_reached`), marking a branch of a generator or a closure: under
  lldb a part died marking one of the generator `TPNG::findFurtherCarriers()`. Whether it
  does moves with the memory layout, so a change of form elsewhere — a `try/finally` made a
  catch and rethrow — can start or stop it without being its cause, and correct code is not
  rewritten to dodge it; the branch run runs a part that died once more, which absorbs it.
  Xdebug also names a closure by its file and the lines it spans, so two closures on one line
  share one branch table, which has crashed a run: a new closure goes on lines of its own (the
  source still holds a few lines with two).
- Line coverage of `src` is **99.97%** and is expected to stay there: a change that adds
  an uncovered line is a change that needs a test.  Exactly three lines are knowingly
  unreachable from a test, and each is unreachable for a stated reason — do not "cover"
  them with contrived tests, and do not silence them with `@codeCoverageIgnore`:
  - `TCCITTFaxCompressor::writeRun()` — the `$makeup < 64` break.  Every multiple of 64
    from 64 to 2560 has a code in `ExtendedCodes` or in both colour tables, so the
    make-up search always succeeds on its first iteration.
  - `TImageGraphicsGD::monoPixels()` — the allocation guard.  `imagecreatetruecolor()`
    is called with the *source's* dimensions, so it can only fail for a source of
    ~537 M pixels that must already exist to be passed in (measured: 33 s, 3.7 GB).
    A low `memory_limit` does not help — GD allocates outside PHP's memory manager.
  - `TImageGraphicsImagick::paletteQuantize()` — the over-budget palette lookup.
    ImageMagick caps `quantizeImage(256, …)` at the requested colour count and the
    pixel export can only merge colours, never split them.  The branch's arithmetic is
    asserted directly by `TSmallApiTest::testGraphicsClosestPaletteIndex`.
  - Static analysis, not tests, is the tool for the other kind of gap: a branch that
    runs but whose condition never flips.  PHPStan level 4 found one such dead guard
    (`TKonicaMinoltaMakernote`) that 100% line coverage would never have revealed.
- NEVER add/change phpunit command options when unit testing beyond the documented ones (the filter, the diagnostics options listed under Test Diagnostics, and the coverage options of the two gates); only run project unit tests as specified, and never with an option that changes what a test does or how the suite is configured

## Mirror repository — keep in sync

This repo and **[php-image](https://github.com/belisoful/php-image)** (`../php-image`) are mirrors of one another: the same library, customized for the PRADO framework, the sibling being a general standalone PHP library. They must remain **synchronized in features and function at all times**, including source, tests, the coverage/branch gates, CI workflows, and the `agents/` notes. A task here is not complete until the same change is applied to the sibling.

Differences are limited to the host adaptation — see the table in [CLAUDE.md](CLAUDE.md) for the full mapping (`TEXIF` here is `EXIF` there; `Prado\IO\Image\` maps to `Belisoful\Image\`; Prado exceptions with `config/errorMessages.txt` keys map to SPL exceptions with inline messages). Everything else — class order, method names and signatures, test names, documented invariants — must match file for file.

Versions are identical between the repos except for the sub-fix component (`v0.0.0.x`, the trailing `x`), which may differ; the `major.minor.patch` prefix always matches.

## Development Environment
- PHP 8.2 or higher required
- PHP extensions: ctype, dom, intl, json, pcre, spl (required); gd (required for the unit tests' generated fixtures; one of gd/imagick is required for raster conversion); imagick (optional alternate graphics library); iconv (IPTC charset conversion); simplexml (optional: an XMP element's own namespace declarations in linear time)
- Composer for dependency management
- Required developer dependencies for code checking: phpunit/phpunit, phpstan/phpstan, friendsofphp/php-cs-fixer
- Presume that project dependencies are installed

## Cursor/Copilot Instructions
No specific Cursor or Copilot rules currently defined for this project.

# PRADO Framework Agent Safeguards -- ANTI-PATTERNS
Between the next brackets, it is required without exception:
{
- NEVER (without exception) execute the following "git" commands without asking the developer for approval first: clone, checkout, mv, restore, rm, branch, add, commit, merge, rebase, reset, pull, push, fetch
- NEVER (without exception) execute "rm" commands on any paths without asking the developer for approval first
- NEVER remove composer --dev dependencies because those are a required for development on the Project
- NEVER perform an action that erases or overwrites files for the task of unit testing and fixing; file changes are important and must be kept, because the changes themselves are being unit tested.
- NEVER delete any folders or files until the associated task is absolutely and totally complete.
}
