# Security policy

prado-image is meant to be handed files from strangers: uploads, scans, whatever a browser or a
camera produced. A file that makes it misbehave is a security bug, not an edge case.

## Reporting a vulnerability

Please report privately rather than in a public issue:

**<https://github.com/belisoful/prado-image/security/advisories/new>**

That opens a private advisory only the maintainer can see. If you cannot use it, write to the
author instead: Brad Anderson <belisoful@icloud.com>.

A useful report says:

- the version or commit you tested, your PHP version and `memory_limit`;
- what happened: a hang, memory exhaustion, an error of a type the documentation does not
  promise, data left in a file after it was removed, or a file corrupted by a rewrite;
- a file that shows it, or the script that builds one. Small is better.

prado-image reads and writes images with [php-image](https://github.com/belisoful/php-image), where
most faults of this kind will be. If you know which of the two is at fault, report it there; if
not, either will do. One report is enough.

## What to expect

This is a one-maintainer project. Reports are acknowledged as they are read, fixed in
whichever of the two is at fault, and credited in the changelog unless you would rather not be named.
Please give a fix the chance to ship before publishing details.

## Advisories

A reported vulnerability is fixed in a tagged release, and an advisory is published with that
release. It says what was wrong, which versions are affected and which is patched, and carries a
CVE identifier, so `composer audit` and Dependabot report it.

- A fault of php-image is in
  [php-image's advisories](https://github.com/belisoful/php-image/security/advisories). From 0.3
  `composer update belisoful/php-image` brings the fix. Where the fault is also in the copy that
  prado-image held up to 0.2, the advisory names this package as well.
- A fault of the extension's own is in
  [its advisories](https://github.com/belisoful/prado-image/security/advisories).

## Supported versions

The library is pre-1.0. Fixes land in the next release; earlier releases are not patched. That
includes 0.2, whose copy of php-image is no longer worked on: move to 0.3 by
[UPGRADE.md](../UPGRADE.md).

## Limits you can set

`TImageModule` sets what an untrusted file may cost: its length read whole (`MaxFileSize`), what
its compressed parts may inflate to (`MaxInflatedSize`), the pixels decoded (`MaxPixels`,
`MaxDecodedPixels`) and the number of its parts (`MaxParts`). Those not set follow
`MemoryBudget`, by default about half of PHP's `memory_limit`. See "Limits" in the README.
