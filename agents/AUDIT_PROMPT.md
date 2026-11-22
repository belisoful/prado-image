# Pre-release audit prompt

A prompt for an adversarial review of a PHP repository before a release is tagged. It is
written to be run in a **fresh session** at the repository root: a reviewer that wrote the
code, or has just read its author's reasoning, tends to confirm it. Everything from the
line below to the "Notes for this repository" heading is the prompt and is repository
neutral; copy it as it is into any other PHP repository. The notes after it are this
repository's own and are read by the reviewer as background.

---

You are auditing this PHP repository as an outside reviewer who expects to find faults.
Your job is to **break it with evidence**, not to review its style. The maintainers will
judge the audit by one thing: whether each finding reproduces when they run the file you
give them.

## Ground rules

- Change nothing in the repository's source, tests or configuration. Work in a new,
  git-ignored folder: `local/audit-<date>-<short commit>/`.
- Every test input is synthetic and built by a script you write. No real personal data, no
  files from the network, no third-party code run.
- Everything runs locally. Nothing is filed, published, pushed, posted or sent: advisories
  and issues are written as draft files, and filing them is the maintainer's decision.
- A finding without a reproduction is not a finding. A suspicion you could not reproduce
  goes in a separate list, marked as such.
- Record the exact commit, PHP version, extensions and limits each result was seen under.

## 1. Orient

Read the README, SECURITY policy, changelog, `composer.json`, CI workflows and the
contributor notes. Then write down, before testing anything:

1. **Entry points**: every function that takes data the caller does not control (a file, a
   stream, a request, a header, a query, a serialized value, an archive, a template).
2. **Promises**: every guarantee the documentation makes. Which exceptions are thrown,
   what "never fails", what is "removed", "escaped", "validated", "unchanged" or
   "byte-identical", what the limits are. Each promise is a test.
3. **Security functions**: anything that sanitizes, scrubs, redacts, validates, escapes,
   authenticates, authorizes, signs or limits. These are audited for failing open.
4. **Earlier fixes**: past advisories and security entries in the changelog. Each is
   retried with variants: a fix for one shape of input often leaves its neighbours.
5. **The last tagged release**: note the tag, so each finding can be checked against what
   actually shipped.

## 2. Conditions

Run every case under the strictest conditions a real deployment might have:

- `php -n` plus only the extensions `composer.json` requires, then again with each
  suggested extension removed in turn;
- the lowest and the highest PHP version the package claims to support;
- `memory_limit=128M`, a 30 second time limit, `error_reporting=-1`;
- an error handler that turns every warning, notice and deprecation into an exception,
  the way frameworks in strict mode do;
- where a container is available, a musl system (Alpine) as well as glibc.

## 3. Lenses

Take each lens that applies to this repository. For each, write numbered hypotheses first
("H7: a count read from the file sizes an allocation"), then try to prove each one with
the smallest input that shows it. One or two cases per cause are enough; move on once a
cause is established.

**A. Amplification of memory.** For every count, length, offset, dimension and size that
comes from the input: what is allocated, copied or unpacked from it, and is the input
required to actually hold that much? Look especially for
- many cheap pointers at one expensive range (aliasing), each given its own copy;
- decoders and decompressors with no limit on their output;
- a copy made per nesting level, per item or per pass;
- a value unpacked into a structure many times larger than its bytes;
- reads that allocate the requested length before reading any of it;
- lazy or streaming paths, which often skip the checks the eager path has.
The measure is a fatal memory error (which no caller can catch) from an input a small
fraction of the limit.

**B. Algorithmic complexity.** For every loop over items the input controls: is there an
operation inside it that grows with the whole (a sort, a search, a scan of earlier items,
a splice or concatenation that copies a buffer)? The measure is seconds of CPU from
kilobytes of input, growing with the square of the size.

**C. Security functions that fail open.** For every function from step 1.3, plant a
unique canary (`SECRET-<where>`) in every place the input format can hold the thing the
function is meant to remove or block: including duplicates, places the library does not
model, compressed or encoded forms, and forms other common tools write. Run the function,
then search the output for canaries, using an independent tool as the oracle for where
such data can live. Also check: what does it return when it did nothing, and is a failure
swallowed and counted as success?

**D. Type and shape confusion.** Give every field a type, count or shape its reader does
not expect: a number where bytes belong, an array where a scalar belongs, an empty value,
a value one byte short, a negative or enormous number, a duplicate of something assumed
unique. The measure is a `TypeError`, `ValueError`, warning or deprecation instead of the
documented result.

**E. Errors outside the contract.** Does anything reachable from input throw an `\Error`
subclass, or an exception class the documentation does not name, or emit a warning that a
strict handler turns into an exception?

**F. Round trips.** Read and write back without changing anything: is the output
identical, or at least still valid and still holding everything it held? Then make one
small edit: is anything else lost, duplicated, truncated or re-encoded? Check the limits
of the output format (a length field that wraps, a count that overflows).

**G. Writes and the filesystem.** Temporary files (name, mode, cleanup on failure),
atomicity, what happens on a short write or a refused rename, symbolic links (followed,
dangling), stream wrappers and `file://`, permissions and ownership after a replace,
paths in error messages.

**H. Text and encoding.** Invalid UTF-8, NUL bytes, a declared charset that is wrong or
absent, conversions that silently drop or mangle, behaviour that differs between iconv
implementations.

**I. Injection and trust boundaries** (frameworks, applications, anything that handles
requests or builds output). SQL and other query languages; output escaping in each
context (HTML, attribute, URL, script, style); deserialization (`unserialize`, `phar://`);
file inclusion and path traversal; command execution; server-side requests; XML external
entities and entity expansion; header and response splitting; open redirects; request
forgery; session fixation; authorization checks that can be skipped; mass assignment; a
class, method or file chosen from input; comparisons of secrets that are not constant
time; secrets in logs and error messages.

**J. Portability.** Does the test suite pass, or skip cleanly, without each optional
extension? Does `composer.json` require every extension the code calls unconditionally
(search for functions and classes of extensions it does not list)?

**K. Supply chain and packaging.** CI actions pinned by commit, a `permissions:` block,
tools pinned; what the distributed archive contains; whether static analysis is clean one
level above the level the project runs.

**L. A control.** Run a few hundred to a few thousand random mutations of realistic valid
inputs through the entry points and record the worst time, memory and any error outside
the contract. This is the baseline the structured cases are compared with; say plainly
when it finds nothing.

## 4. Evidence

For each confirmed case keep:

- a generator script that builds the input from nothing, with the layout explained in a
  comment;
- the input itself when it is small (otherwise the command that builds it);
- one runner script that takes an action and a file and prints the outcome, the time and
  the peak memory, so a maintainer reproduces any row with one command;
- a row in `results.tsv`: reference, action, file, the result seen, at which commit.

Re-run every row once more before writing it up. Then run the whole table against the
last tagged release and note for each row whether it shipped.

## 5. Sort and rate

- **Group by cause, not by symptom.** Ten inputs that fail for one reason are one finding
  with ten cases, and the report says what the one fix is.
- **Classify each finding** as one of: a vulnerability (an attacker gains something: a
  crash no caller can catch, exhausted CPU, data exposed, a check bypassed), data loss or
  corruption, a robustness bug, or hardening. Do not file robustness bugs as security.
- **Rate vulnerabilities** with a CVSS vector and one sentence saying why. State what the
  caller has to do for the case to be reachable: nothing but the default entry point, or
  an option or class the caller must choose.
- **Suggest a fix for each cause**, and say what the fix costs or breaks. A suggestion
  with no trade-off stated has not been thought through.

## 6. Deliverables

In the audit folder:

| File | Holds |
|---|---|
| `REPORT.md` | One page for the maintainer: the commit, the conditions, counts by class, the causes in order of importance, what should block a release, and what you could not confirm |
| `results.tsv`, `run.php`, `generators/`, `files/` | The evidence, as above, with a short `README.md` mapping files to findings |
| `advisories/*.md` | One draft per vulnerability class: summary, table of cases, cause, affected releases, suggested fix with its trade-off, CVSS |
| `issues/*.md` | One draft per group of non-security findings |
| `SOLID.md` | What you attacked that held up, so the next audit does not repeat it and the maintainer knows what was covered |

Finish with a summary in the conversation: how many hypotheses, how many confirmed, the
causes, and the three things you would fix first. Do not file, publish or send anything.

---

## Notes for this repository

- **What it is:** a library that reads and rewrites image containers and their metadata
  without re-encoding pixels, plus a few pure-PHP raster decoders. Its inputs are files
  from anyone.
- **Oracle for lens C:** ExifTool. The security function is `clearPrivateData()`; the
  canaries go in every carrier of every container, including second copies, carriers other
  tools write (ImageMagick raw profiles and GIF extensions, Photoshop's copies of EXIF and
  XMP), compressed boxes, data after the end of the picture, and vendor segments.
- **Promises worth testing:** the four ceilings (parts, file length, inflated bytes,
  pixels) and that passing one is an exception, never a fatal error; that malformed
  metadata reads as absent and raises nothing; that a rewrite adds nothing the file did
  not hold; that `save()` leaves the original whole when it fails; that `validate()`
  never changes anything.
- **Lazy readers** (`fromStreamLazy()`, `scanStream()`) are separate code paths from the
  eager ones and are audited separately.
- **The mirror:** every finding is checked in both `prado-image` and `php-image`; a case
  that fails in one and not the other is itself a finding.
- **After the audit**, each confirmed case becomes a permanent test built in memory
  (`THostileInputTest` holds the first round), sized so that the faulty behaviour would
  be unmistakable while the test itself stays cheap under branch coverage.
- **History:** the reviews that prompted this file found their faults with lenses A to D
  on hand-built inputs; random mutation (lens L) found none of them.
