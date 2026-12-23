<?php

/**
 * TBMFFBox class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/pradosoft/prado
 * @license https://github.com/pradosoft/prado/blob/master/LICENSE
 */

namespace Prado\IO\Image\BMFF;

use Prado\Exceptions\TInvalidDataTypeException;
use Prado\Exceptions\TIOException;
use Prado\IO\Image\TImageFile;
use Prado\IO\Image\TSourceRange;
use Prado\IO\Image\TStreamIOTrait;
use Prado\IO\Stream\TBinaryStream;
use Prado\TComponent;
use Psr\Http\Message\StreamInterface;

/**
 * TBMFFBox class.
 *
 * One box of the ISO base media file format (ISO/IEC 14496-12), the box grammar that
 * QuickTime originated and that MP4, HEIF, AVIF, JPEG XL, and JUMBF are all written in: a
 * big-endian 32-bit size, a four-character {@see getType() type}, and a payload.  Two
 * escapes to the size field are part of the grammar and both are honoured here — a size of
 * `1` moves the real length into a 64-bit value after the type, and a size of `0` means the
 * box runs to the end of the data.
 *
 * A **container** box holds child boxes instead of opaque bytes.  Which types are containers
 * is format knowledge, not a property of the grammar, so a subclass names its own in
 * {@see ContainerTypes}: JUMBF has the single `jumb` superbox, while an ISO file has `moov`,
 * `trak`, and the rest.  The base class names none, so it reads a flat box sequence — which
 * is exactly what a JPEG XL container is.  A container that is also a **FullBox** carries
 * version and flags ahead of its children and must say so in {@see FullBoxContainers}, or
 * those four bytes are read as a box length and the whole walk desynchronizes.
 *
 * Two properties make a rewrite byte-faithful rather than merely valid:
 * - the **stored size form** is kept, so a box written with the 64-bit length or with the
 *   run-to-the-end length is written back the same way instead of being re-encoded;
 * - a container keeps its {@see getRemainder() remainder}, the trailing bytes that are not
 *   a whole box, and re-appends them.
 *
 * A `uuid` box carries a 16-byte user type ahead of its content; {@see getUserType()} and
 * {@see getUserPayload()} split it, and {@see uuidBox()} builds one.  The payload itself is
 * always stored whole, user type included, so composing it back cannot lose bytes.
 *
 * A payload may be **left in the source** it was read from ({@see deferred()}): a lazy
 * reader does that with the media data of a movie or a still, which is most of the file
 * and none of its metadata.  Such a box knows its length and where its bytes lie, gives
 * any run of them ({@see readPayload()}), and takes runs written over them
 * ({@see patchPayload()}) that it holds beside the source: those bytes are in the source,
 * but for these runs, which are held.  {@see toPieces()} hands the payload on as the
 * range it is, so a file is written from its source without being read whole.
 *
 * A subclass must keep the constructor signature: the walk builds boxes of the class it is
 * called on, so every format's box type is constructed the same way.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @phpstan-consistent-constructor
 * @see https://www.iso.org/standard/83102.html ISO/IEC 14496-12 (ISO base media file format)
 */
class TBMFFBox extends TComponent
{
	use TStreamIOTrait;

	/** The recursion depth honoured when parsing nested container boxes. */
	public const MaxDepth = 16;

	/** The box type that carries a 16-byte user type ahead of its content. */
	public const UuidBox = 'uuid';

	/** The length of a `uuid` box's user type. */
	public const UserTypeLength = 16;

	/** How many bytes of a payload left in its source are read at once to look through it. */
	public const BlockLength = 1048576;

	/**
	 * The type a run of zero bytes reads as.  With a length of none, which says the box
	 * runs to the end of the data, it is the header of no box: eight zero bytes are
	 * padding, and read as a box they took in whatever followed them -- an item stored
	 * there among it, blanked as a box of unknown purpose.  A box of this type that states
	 * its length is a box: a tag of keyed metadata is typed by its number, and the first
	 * may be numbered zero.
	 */
	public const ZeroType = "\0\0\0\0";

	/**
	 * The box types whose payload is a child box sequence.  The base grammar declares none —
	 * a subclass names the containers its format defines.
	 */
	public const ContainerTypes = [];

	/**
	 * The container types that are **FullBoxes**, mapped to the number of bytes of version
	 * and flags that sit between the header and the first child.  ISO's `meta` is the one
	 * every file hits: parsing it as a plain container reads its version and flags as a box
	 * length and desynchronizes the whole walk.
	 */
	public const FullBoxContainers = [];

	/** @var string The four-character box type. */
	private string $_type;

	/** @var string The payload of a box that is not a container. */
	private string $_payload = '';

	/** @var ?TSourceRange The payload where it lies in the source of a lazy read; null for one that is held. */
	private ?TSourceRange $_source = null;

	/**
	 * @var array<int, array{0: int, 1: int|string}> The runs written over a payload left in
	 *   its source, in the order they lie and none over another: where each starts, and
	 *   the bytes it is or how many zeros.
	 */
	private array $_patches = [];

	/** @var array<int, TBMFFBox> The child boxes of a container. */
	private array $_children = [];

	/** @var string A container's trailing bytes that are not a whole box, kept for a faithful rewrite. */
	private string $_remainder = '';

	/** @var string A FullBox container's version and flags, which precede its children. */
	private string $_fullBoxHeader = '';

	/**
	 * @var bool Whether the version and flags are written as they are held, which is how a
	 *   box that was read is written; one built from nothing has them padded to the length
	 *   its type needs.
	 */
	private bool $_keepsHeader = false;

	/**
	 * @var bool Whether this box holds its payload as bytes even though its type is a
	 * container: what the walk does at {@see MaxDepth}, and what {@see setPayload()} means.
	 */
	private bool $_isOpaque = false;

	/** @var bool Whether the stored size used the 64-bit form. */
	private bool $_usesLargeSize = false;

	/** @var bool Whether the stored size was zero, meaning the box runs to the end of the data. */
	private bool $_isSizeToEnd = false;

	/**
	 * @var ?int The whole length a box that is {@see getIsCutShort() cut short} states: more
	 *   than the data held when it was read.  Null for a box that holds all it states.
	 */
	private ?int $_statedLength = null;

	/**
	 * @var ?TSourceRange The payload left in a source with what was written over it, once
	 *   it was asked for ({@see getPayloadRange()}); null until then, and again after every
	 *   change of either.
	 */
	private ?TSourceRange $_range = null;

	/**
	 * Constructs a box.
	 * @param string $type The four-character type.
	 * @param string $payload The payload (ignored for a container with children).
	 * @param array<int, TBMFFBox> $children The child boxes, for a container.
	 * @throws TInvalidDataTypeException When a child is not a box.
	 */
	public function __construct(string $type = '', string $payload = '', array $children = [])
	{
		static::assertBoxes($children);
		$this->_type = substr(str_pad($type, 4), 0, 4);
		$this->_payload = $payload;
		$this->_children = $children;
		parent::__construct();
	}

	/**
	 * Makes a box whose payload is left where it lies in a source: a lazy reader's box for
	 * media data.  It is never a container, whatever its type.
	 * @param string $type The four-character type.
	 * @param TSourceRange $payload Where the payload lies.
	 * @param bool $usesLargeSize Whether the box states its length in the 64-bit form.
	 * @param bool $isSizeToEnd Whether the box states no length and runs to the end of the data.
	 * @param ?int $statedLength The whole length the box states, where that is more than the
	 *   source holds of it ({@see getIsCutShort()}); null for a box that holds all it states.
	 * @return static The box.
	 */
	public static function deferred(string $type, TSourceRange $payload, bool $usesLargeSize = false, bool $isSizeToEnd = false, ?int $statedLength = null): static
	{
		$box = new static($type);
		$box->_source = $payload;
		$box->_isOpaque = true;
		$box->_usesLargeSize = $usesLargeSize;
		$box->_isSizeToEnd = $isSizeToEnd;
		$box->_statedLength = $statedLength;
		return $box;
	}

	/**
	 * Copies the boxes this one holds with it, so that a copy of a box is a copy of all of
	 * it: what a file keeps of itself while an edit is tried, to go back to.  What the
	 * component holds beside its boxes -- its behaviors, its event handlers -- is copied as
	 * the framework copies it for any component.
	 */
	public function __clone()
	{
		parent::__clone();
		$this->_children = array_map(static fn (TBMFFBox $child): TBMFFBox => clone $child, $this->_children);
	}

	/**
	 * Returns what the box is, with what each box it holds is, for {@see restoreState()}
	 * to put back.  It is what a file keeps of itself while an edit is tried: undone, the
	 * edit leaves each box the object it was, so that whoever holds one -- a removal found
	 * before the edit -- acts on the file and not on a box the file no longer holds.
	 * Nothing is copied: a payload is the same string until it is changed, and one left in
	 * a source is the same range.
	 * @return array<int, mixed> The state.
	 */
	public function getState(): array
	{
		return [
			$this->_type, $this->_payload, $this->_source, $this->_patches, $this->_children, $this->_remainder, $this->_fullBoxHeader,
			$this->_keepsHeader, $this->_isOpaque, $this->_usesLargeSize, $this->_isSizeToEnd, $this->_statedLength,
			array_map(static fn (TBMFFBox $child): array => $child->getState(), $this->_children),
		];
	}

	/**
	 * Puts the box back as it was, and each box it held then ({@see getState()}).
	 * @param array<int, mixed> $state The state, as {@see getState()} gave it.
	 */
	public function restoreState(array $state): void
	{
		[
			$this->_type, $this->_payload, $this->_source, $this->_patches, $this->_children, $this->_remainder, $this->_fullBoxHeader,
			$this->_keepsHeader, $this->_isOpaque, $this->_usesLargeSize, $this->_isSizeToEnd, $this->_statedLength, $children,
		] = $state;
		$this->_range = null;
		foreach ($this->_children as $index => $child) {
			$child->restoreState($children[$index]);
		}
	}

	/**
	 * Refuses a list that holds anything but boxes: one that was taken could not be
	 * written, and the file it was set on was then no file at all.
	 * @param array<mixed> $boxes What was given as a list of boxes.
	 * @throws TInvalidDataTypeException When a value of the list is not a box.
	 */
	protected static function assertBoxes(array $boxes): void
	{
		foreach ($boxes as $box) {
			if (!$box instanceof self) {
				throw new TInvalidDataTypeException('bmff_box_invalid', get_debug_type($box));
			}
		}
	}

	/**
	 * Indicates whether a box type's payload is a child box sequence.
	 * @param string $type The four-character type.
	 * @return bool Whether the type is one of {@see ContainerTypes}.
	 */
	public static function isContainerType(string $type): bool
	{
		return in_array($type, static::ContainerTypes, true);
	}

	/**
	 * Returns how many bytes of version and flags precede a container type's children.
	 * @param string $type The four-character type.
	 * @return int The prefix length; zero for a container that is not a FullBox.
	 */
	public static function fullBoxHeaderLength(string $type): int
	{
		return static::FullBoxContainers[$type] ?? 0;
	}

	/**
	 * Returns how many bytes of version and flags precede the children of one container as
	 * it lies in the data.  It is what its type says ({@see fullBoxHeaderLength()}) unless a
	 * subclass knows of writers that leave them out, and can tell from the bytes.
	 * @param string $type The four-character type.
	 * @param string $bytes The data the box lies in.
	 * @param int $at Where the payload of the box begins.
	 * @param int $end Where the box ends.
	 * @return int The prefix length.
	 */
	protected static function fullBoxHeaderLengthIn(string $type, string $bytes, int $at, int $end): int
	{
		return static::fullBoxHeaderLength($type);
	}

	/**
	 * Walks a sequence of boxes, recursing into the container types this class declares.
	 * The walk is tolerant: a length that does not fit the data stops it rather than
	 * throwing, as eight zero bytes do ({@see ZeroType}), and whatever is left over is
	 * returned as the remainder so a caller can rewrite the sequence byte-faithfully.
	 *
	 * Every box, at every depth, counts against the {@see TImageFile::getMaxParts() part
	 * ceiling} of the sequence the walk started on.
	 * @param string $bytes The bytes holding the sequence.
	 * @param int $depth The nesting depth of the sequence.
	 * @param int $count The boxes counted so far in the walk, by reference; a caller starting
	 *   a walk leaves it out.
	 * @param ?int $total The length of the data the walk started on; null for these bytes.
	 *   From a lazy reader, the bytes it holds of its source so far.
	 * @param ?int $length The length of the source of a lazy read; null for a walk of data
	 *   that is all held.
	 * @throws TIOException When the walk meets more boxes than its ceiling and length allow.
	 * @return array{0: array<int, static>, 1: string} The boxes and the trailing remainder.
	 */
	public static function parseSequence(string $bytes, int $depth = 0, int &$count = 0, ?int $total = null, ?int $length = null): array
	{
		return static::parseRange($bytes, 0, strlen($bytes), $depth, $count, $total ?? strlen($bytes), $length);
	}

	/**
	 * Walks the box sequence held between two offsets of the data.  A container's
	 * children are walked where they lie, between the offsets of its payload, so nesting
	 * copies nothing: only a box that holds bytes of its own takes a copy of them, and
	 * every byte of the data belongs to one such box at most.  Walked on a copy of each
	 * payload instead, a file nested sixteen deep is held sixteen times over at once.
	 * @param string $bytes The data the walk started on.
	 * @param int $pos The offset the sequence starts at.
	 * @param int $end The offset the sequence ends before.
	 * @param int $depth The nesting depth of the sequence.
	 * @param int $count The boxes counted so far in the walk, by reference.
	 * @param int $total The length of the data the walk started on.
	 * @param ?int $length The length of the source of a lazy read; null for data that is all held.
	 * @throws TIOException When the walk meets more boxes than its ceiling and length allow.
	 * @return array{0: array<int, static>, 1: string} The boxes and the trailing remainder.
	 */
	protected static function parseRange(string $bytes, int $pos, int $end, int $depth, int &$count, int $total, ?int $length = null): array
	{
		$boxes = [];
		foreach (static::scan($bytes, $pos, $end) as [$type, $at, $payloadAt, $next, $usesLargeSize, $isSizeToEnd]) {
			TImageFile::assertPartCount(++$count, $total, $length);
			$box = new static($type);
			$box->_usesLargeSize = $usesLargeSize;
			$box->_isSizeToEnd = $isSizeToEnd;
			$prefix = static::fullBoxHeaderLengthIn($type, $bytes, $payloadAt, $next);
			if (static::isContainerType($type) && $depth < static::MaxDepth && $next - $payloadAt >= $prefix) {
				$box->_fullBoxHeader = substr($bytes, $payloadAt, $prefix);
				$box->_keepsHeader = true;
				[$box->_children, $box->_remainder] = static::parseRange($bytes, $payloadAt + $prefix, $next, $depth + 1, $count, $total, $length);
			} else {
				// A container stopped by the depth cap, and one too short to hold the version
				// and flags its type opens with: neither can hold a box, and each is written
				// back as the bytes it is.  Padded out to the four bytes it should have, a
				// short one grew on every write and moved whatever followed it.
				$box->_payload = substr($bytes, $payloadAt, $next - $payloadAt);
				$box->_isOpaque = true;
			}
			$boxes[] = $box;
			$pos = $next;
		}
		return [$boxes, substr($bytes, $pos, $end - $pos)];
	}

	/**
	 * Counts the boxes a walk of a sequence makes, at every depth, and makes none of them:
	 * what {@see parseSequence()} adds to its count for the same bytes.  A format that
	 * holds a sequence of boxes inside a part of its own -- the JUMBF boxes of a JPEG's
	 * segments, or of a `jumb` box of a JPEG XL file -- asks this before it has them made,
	 * so that they are parts of the file they lie in and counted with its own
	 * ({@see TImageFile::allowsPartCount()}), and what is over is not read.  Counted by the
	 * walk that made them, each sequence was a file of its own to the part ceiling, and a
	 * file held as many of them as it had room for.
	 * @param string $bytes The bytes holding the sequence.
	 * @param int $depth The nesting depth of the sequence.
	 * @return int The boxes the sequence holds, the boxes inside its containers among them.
	 */
	public static function countSequence(string $bytes, int $depth = 0): int
	{
		return static::countRange($bytes, 0, strlen($bytes), $depth);
	}

	/**
	 * Counts the boxes of the sequence held between two offsets of the data, as
	 * {@see parseRange()} walks it.
	 * @param string $bytes The data holding the sequence.
	 * @param int $pos The offset the sequence starts at.
	 * @param int $end The offset the sequence ends before.
	 * @param int $depth The nesting depth of the sequence.
	 * @return int The boxes, at every depth.
	 */
	protected static function countRange(string $bytes, int $pos, int $end, int $depth): int
	{
		$count = 0;
		foreach (static::scan($bytes, $pos, $end) as [$type, , $payloadAt, $next]) {
			$count++;
			$prefix = static::fullBoxHeaderLengthIn($type, $bytes, $payloadAt, $next);
			if (static::isContainerType($type) && $depth < static::MaxDepth && $next - $payloadAt >= $prefix) {
				$count += static::countRange($bytes, $payloadAt + $prefix, $next, $depth + 1);
			}
		}
		return $count;
	}

	/**
	 * Walks the box sequence of a source that is not held, leaving in it the payload of
	 * each box of the types named and reading every other box whole.  The walk is the one
	 * {@see scan()} makes of data that is held: it stops at the first length that does not
	 * fit and at eight zero bytes, and what follows is the bytes that are no box -- but for a box of a type named
	 * that states more than the source holds, which is the box it is with what there is
	 * of it ({@see parseCutShort()}), as a lazy reader's format reads it when it is held.
	 * What the boxes read whole hold counts against the {@see TImageFile::getMaxFileSize() file ceiling},
	 * and every box against the part allowance of what is held and the length of the source.
	 * @param StreamInterface $stream The seekable source, for the ranges left in it.
	 * @param TBinaryStream $binary The reader of the source.
	 * @param int $length Where the source ends.
	 * @param string[] $deferTypes The types of the boxes whose payloads stay in the source.
	 * @throws TIOException When what is read whole is longer than the file ceiling, the
	 *   walk meets more boxes than the ceiling and the length allow, or the source ends
	 *   before a box it holds does.
	 * @return array{0: array<int, static>, 1: string, 2: int, 3: int} The boxes, the trailing
	 *   remainder, how many boxes were counted at every depth, and how many bytes are held.
	 */
	public static function parseSource(StreamInterface $stream, TBinaryStream $binary, int $length, array $deferTypes): array
	{
		$boxes = [];
		$count = 0;
		$kept = 0;
		$at = 0;
		while ($at + 8 <= $length) {
			$binary->seek($at);
			$header = $binary->readBytes(min(16, $length - $at));
			$stated = unpack('N', $header)[1];
			$isLarge = $stated === 1 && strlen($header) === 16;
			$isToEnd = $stated === 0;
			if ($isToEnd && substr($header, 4, 4) === self::ZeroType) {
				break;   // zeros, and no box
			}
			$stated = $isLarge ? unpack('J', substr($header, 8))[1] : ($isToEnd ? $length - $at : $stated);
			$headerLength = $isLarge ? 16 : 8;
			$isWhole = $stated >= $headerLength && $stated <= $length - $at;
			$isDeferred = in_array(substr($header, 4, 4), $deferTypes, true) && ($isWhole || $stated > $length - $at);
			if (!$isWhole && !$isDeferred) {
				break;
			}
			if ($isDeferred) {
				// Left where it lies: its record is all it costs, however long it is.
				$end = $isWhole ? $at + $stated : $length;
				TImageFile::assertPartCount(++$count, $kept, $length);
				$boxes[] = static::deferred(substr($header, 4, 4), new TSourceRange($stream, $at + $headerLength, $end - $at - $headerLength), $isLarge, $isToEnd, $isWhole ? null : $stated);
				$at = $end;
				continue;
			}
			// What a box holds is what is counted, as the other lazy readers count a chunk: before it is read.
			TImageFile::assertHeldSize($kept += $stated - $headerLength);
			$binary->seek($at);
			[$read] = static::parseSequence($binary->readBytes($stated), 0, $count, $kept, $length);
			array_push($boxes, ...$read);
			$at += $stated;
		}
		TImageFile::assertHeldSize($kept += $length - $at);
		$binary->seek($at);
		return [$boxes, $length > $at ? $binary->readBytes($length - $at) : '', $count, $kept];
	}

	/**
	 * Steps over the box sequence held between two offsets of the data without making a box
	 * of any of them: each whole box is described by where it lies.  The walk is the
	 * grammar's own -- the 64-bit length, the length that runs to the end -- and stops at
	 * the first length that does not fit, and at eight zero bytes ({@see ZeroType}), as
	 * {@see parseSequence()} does, so a table of boxes can be read where it lies and at
	 * the cost of nothing but the step.
	 * @param string $bytes The data holding the sequence.
	 * @param int $pos The offset the sequence starts at.
	 * @param ?int $end The offset the sequence ends before; null for the end of the data.
	 * @return \Generator<int, array{0: string, 1: int, 2: int, 3: int, 4: bool, 5: bool}> For
	 *   each box: its type, where it begins, where its payload begins, where it ends,
	 *   whether its length is in the 64-bit form, and whether it runs to the end.
	 */
	public static function scan(string $bytes, int $pos = 0, ?int $end = null): \Generator
	{
		$end ??= strlen($bytes);
		while ($pos + 8 <= $end) {
			$boxLength = unpack('N', substr($bytes, $pos, 4))[1];
			$headerSize = 8;
			$isSizeToEnd = false;
			if ($boxLength === 1) {
				if ($pos + 16 > $end) {
					break;   // no room for the 64-bit length
				}
				$boxLength = unpack('J', substr($bytes, $pos + 8, 8))[1];
				$headerSize = 16;
			} elseif ($boxLength === 0) {
				if (substr($bytes, $pos + 4, 4) === self::ZeroType) {
					break;   // zeros, and no box
				}
				$boxLength = $end - $pos;   // to the end of the data
				$isSizeToEnd = true;
			}
			if ($boxLength < $headerSize || $boxLength > $end - $pos) {
				break;
			}
			yield [substr($bytes, $pos + 4, 4), $pos, $pos + $headerSize, $pos + $boxLength, $headerSize === 16, $isSizeToEnd];
			$pos += $boxLength;
		}
	}

	/**
	 * Reads the box a byte string opens with when that box states more than the bytes
	 * hold: the last box of a file that was cut off, an interrupted download.  The walk
	 * leaves such a box in the remainder, since it is no whole box; a format that knows
	 * what the box is -- a movie's media data, which its tables address -- reads it with
	 * this, as the box it is with as much of its payload as there is.  It is written back
	 * stating the length it stated, so a file that was only read is the bytes it was.
	 * @param string $bytes The bytes, from where the box begins to the end of the data.
	 * @return ?static The box, or null when the bytes do not open with the header of a box
	 *   that states more than they hold.
	 */
	public static function parseCutShort(string $bytes): ?static
	{
		if (strlen($bytes) < 8) {
			return null;
		}
		$stated = unpack('N', substr($bytes, 0, 4))[1];
		$headerSize = 8;
		if ($stated === 1 && strlen($bytes) >= 16) {
			$stated = unpack('J', substr($bytes, 8, 8))[1];
			$headerSize = 16;
		}
		if ($stated <= strlen($bytes)) {
			return null;   // a length that fits, a length of none, or one that is no length
		}
		$box = new static(substr($bytes, 4, 4), substr($bytes, $headerSize));
		$box->_isOpaque = true;
		$box->_usesLargeSize = $headerSize === 16;
		$box->_statedLength = $stated;
		return $box;
	}

	/**
	 * Makes a run of boxes one that can be written: a box written with a zero size runs to
	 * the end of the data, so only the last of a run may be, and any other takes every box
	 * after it for its own payload when the file is next read.  Each box but the last is
	 * made to state its length, which changes four bytes of its header and moves nothing.
	 * A box that is {@see getIsCutShort() cut short} cannot be given a length it does not
	 * have, so nothing can follow one.
	 *
	 * The run is checked before any box of it is changed, so one that is refused leaves
	 * every box as it was.
	 * @param array<int, TBMFFBox> $boxes The boxes, in the order they are written.
	 * @throws TInvalidDataTypeException When a value of the list is not a box.
	 * @throws TIOException When a box follows one that is cut short.
	 * @return array<int, TBMFFBox> The same boxes, keyed from zero.
	 */
	public static function boundSequence(array $boxes): array
	{
		static::assertBoxes($boxes);
		$boxes = array_values($boxes);
		$bound = array_slice($boxes, 0, -1);
		foreach ($bound as $box) {
			if ($box->_statedLength !== null) {
				throw new TIOException('bmff_box_cut_short', $box->_type);
			}
		}
		foreach ($bound as $box) {
			$box->_isSizeToEnd = false;
		}
		return $boxes;
	}

	/**
	 * Parses a sequence of boxes, discarding any trailing bytes that are not a whole box.
	 * @param string $bytes The box bytes.
	 * @param int $depth The current nesting depth.
	 * @return array<int, static> The parsed boxes (empty when nothing parses).
	 */
	public static function parseBoxes(string $bytes, int $depth = 0): array
	{
		[$boxes] = static::parseSequence($bytes, $depth);
		return $boxes;
	}

	/**
	 * Parses the first box of a byte string.
	 * @param string $bytes The box bytes.
	 * @return false|static The box, or false when nothing parses.
	 */
	public static function parse(string $bytes): false|static
	{
		$boxes = static::parseBoxes($bytes);
		return $boxes === [] ? false : $boxes[0];
	}

	/**
	 * Parses boxes from a PSR-7 stream or stream resource.
	 * @param mixed $stream The {@see \Psr\Http\Message\StreamInterface} or PHP stream resource.
	 * @throws TIOException When the stream holds more than the
	 *   {@see \Prado\IO\Image\TImageFile::getMaxFileSize() file ceiling}.
	 * @return false|static The first box, or false when nothing parses.
	 */
	public static function fromStream(mixed $stream): false|static
	{
		return static::parse(static::boundedBytes($stream));
	}

	/**
	 * Builds a `uuid` box: the 16-byte user type, then the content.
	 * @param string $userType The user type; padded or truncated to 16 bytes.
	 * @param string $payload The content after the user type.
	 * @return static The box.
	 */
	public static function uuidBox(string $userType, string $payload = ''): static
	{
		return new static(self::UuidBox, substr(str_pad($userType, self::UserTypeLength, "\0"), 0, self::UserTypeLength) . $payload);
	}

	/**
	 * Returns the four-character box type.
	 * @return string The type.
	 */
	public function getType(): string
	{
		return $this->_type;
	}

	/**
	 * Sets the four-character box type.
	 * @param string $value The type.
	 */
	public function setType(string $value): void
	{
		$this->_type = substr(str_pad($value, 4), 0, 4);
	}

	/**
	 * Indicates whether this box holds child boxes rather than opaque bytes.  It is a
	 * container when its type says so **and** it is not holding a payload: a container type
	 * stopped by {@see MaxDepth}, or one given bytes through {@see setPayload()}, keeps
	 * those bytes and writes them back untouched.
	 * @return bool Whether this box holds children.
	 */
	public function getIsContainer(): bool
	{
		return !$this->_isOpaque && static::isContainerType($this->_type);
	}

	/**
	 * Returns the payload of a box that is not a container.  One left in its source is read
	 * from there, whole and with what was written over it, where it is no longer than may be
	 * read whole; {@see readPayload()} gives part of one of any length.
	 * @throws TIOException When the payload was left in its source and is longer than the
	 *   {@see TImageFile::getMaxFileSize() file ceiling} lets be read whole, or the source
	 *   can no longer be read.
	 * @return string The payload bytes.
	 */
	public function getPayload(): string
	{
		return $this->_source === null ? $this->_payload : $this->readPayload(0, $this->_source->getLength());
	}

	/**
	 * Returns the length of the payload of a box that is not a container, which reads
	 * nothing of one left in its source.
	 * @return int The length in bytes.
	 */
	public function getPayloadLength(): int
	{
		return $this->_source === null ? strlen($this->_payload) : $this->_source->getLength();
	}

	/**
	 * Tells whether the payload was left in the source it was read from ({@see deferred()}).
	 * @return bool Whether it was.
	 */
	public function getIsDeferred(): bool
	{
		return $this->_source !== null;
	}

	/**
	 * Returns a payload left in its source as the range it is, with what was written over
	 * it: what copies it to a file without reading it whole.
	 * @return ?TSourceRange The range; null for a payload that is held.
	 */
	public function getPayloadRange(): ?TSourceRange
	{
		return $this->_range ??= $this->_source?->withPatches($this->_patches);
	}

	/**
	 * Returns part of the payload of a box that is not a container.  Of a payload left in
	 * its source only that part is read.
	 * @param int $at Where the part begins in the payload.
	 * @param int $length Its length; what there is of it is given where the payload ends first.
	 * @throws TIOException When the part is of a payload left in its source and is longer
	 *   than the {@see TImageFile::getMaxFileSize() file ceiling} lets be read whole, or the
	 *   source can no longer be read.
	 * @return string The bytes.
	 */
	public function readPayload(int $at, int $length): string
	{
		$part = $this->getPayloadRange()?->slice($at, $length);
		if ($part === null) {
			return substr($this->_payload, $at, max(0, $length));
		}
		TImageFile::assertHeldSize($part->getLength());
		return $part->read();
	}

	/**
	 * Tells whether a run of the payload holds anything but zeros.  A payload left in its
	 * source is read a block at a time, and never held.
	 * @param int $at Where the run begins in the payload.
	 * @param int $length Its length.
	 * @throws TIOException When the source can no longer be read.
	 * @return bool Whether it holds data.
	 */
	public function holdsData(int $at, int $length): bool
	{
		$range = $this->getPayloadRange();
		if ($range === null) {
			return strspn($this->_payload, "\0", $at, max(0, $length)) < min(max(0, $length), max(0, strlen($this->_payload) - $at));
		}
		$end = min($at + $length, $range->getLength());
		for (; $at < $end; $at += self::BlockLength) {
			if (trim($range->slice($at, min(self::BlockLength, $end - $at))->read(), "\0") !== '') {
				return true;
			}
		}
		return false;
	}

	/**
	 * Writes runs of bytes over the payload of a box that is not a container, which keeps
	 * its length.  A payload that is held is rebuilt once, however many the runs, or, where
	 * they are short beside it, written where it lies; over one left in its source the runs
	 * are held beside it, each taking the place of whatever was written there before, and
	 * the source is not read.
	 * @param array<int, array{0: int, 1: int|string}> $runs For each run, where it begins in
	 *   the payload and the bytes to write there, or a number of zeros to write.  A run is
	 *   cut where the payload ends, and where two of one call overlap the one that begins
	 *   first is written whole.
	 */
	public function patchPayload(array $runs): void
	{
		$fitted = $this->fitRuns($runs);
		if ($fitted === []) {
			return;
		}
		if ($this->_source === null) {
			$written = array_sum(array_map(static fn (array $run): int => is_int($run[1]) ? $run[1] : strlen($run[1]), $fitted));
			if ($written * 16 < strlen($this->_payload)) {
				// A few bytes of a long payload are written where they lie: rebuilt for each
				// call, a payload written over in many calls was copied whole for each.
				$payload = $this->_payload;
				$this->_payload = '';
				foreach ($fitted as [$from, $bytes]) {
					$length = is_int($bytes) ? $bytes : strlen($bytes);
					for ($i = 0; $i < $length; $i++) {
						$payload[$from + $i] = is_int($bytes) ? "\0" : $bytes[$i];
					}
				}
				$this->_payload = $payload;
				$this->_isOpaque = true;
				return;
			}
			$parts = [];
			$at = 0;
			foreach ($fitted as [$from, $bytes]) {
				$parts[] = substr($this->_payload, $at, $from - $at);
				$parts[] = is_int($bytes) ? str_repeat("\0", $bytes) : $bytes;
				$at = $from + strlen($parts[count($parts) - 1]);
			}
			$parts[] = substr($this->_payload, $at);
			$this->setPayload(implode('', $parts));
			return;
		}
		$this->_patches = $this->mergePatches($fitted);
		$this->_range = null;
	}

	/**
	 * Tells how many bytes are held beside the source of a payload left there, written
	 * over it ({@see patchPayload()}): the bytes of the runs, each byte once however often
	 * it was written, and none for a run of zeros, which is held as its length.
	 * @param ?array<int, array{0: int, 1: int|string}> $runs Runs to count as written as
	 *   well, as {@see patchPayload()} takes them, which are not written; null for none.
	 * @return int The bytes; none where the payload is held, since it is then held whole.
	 */
	public function getPatchedLength(?array $runs = null): int
	{
		if ($this->_source === null) {
			return 0;
		}
		$patches = $runs === null ? $this->_patches : $this->mergePatches($this->fitRuns($runs));
		return array_sum(array_map(static fn (array $run): int => is_int($run[1]) ? 0 : strlen($run[1]), $patches));
	}

	/**
	 * Fits runs to the payload, in order: each cut where the payload ends, and where two
	 * overlap, the one that begins first written whole.
	 * @param array<int, array{0: int, 1: int|string}> $runs The runs, as {@see patchPayload()} takes them.
	 * @return array<int, array{0: int, 1: int|string}> The runs that write anything, in order and apart.
	 */
	private function fitRuns(array $runs): array
	{
		usort($runs, static fn (array $one, array $other): int => $one[0] <=> $other[0]);
		$length = $this->getPayloadLength();
		$fitted = [];
		$at = 0;
		foreach ($runs as [$from, $bytes]) {
			$to = min($length, $from + (is_int($bytes) ? $bytes : strlen($bytes)));
			$start = max($at, $from);
			if ($to > $start) {
				$fitted[] = [$start, is_int($bytes) ? $to - $start : substr($bytes, $start - $from, $to - $start)];
				$at = $to;
			}
		}
		return $fitted;
	}

	/**
	 * Lays runs over what was written over a payload left in its source before: what was
	 * written before stays where no new run covers it.  Both lists are in order, so they
	 * are gone through together and once.
	 * @param array<int, array{0: int, 1: int|string}> $fitted The new runs ({@see fitRuns()}).
	 * @return array<int, array{0: int, 1: int|string}> The runs held after, in order and apart.
	 */
	private function mergePatches(array $fitted): array
	{
		$kept = [];
		$next = 0;
		foreach ($this->_patches as [$from, $bytes]) {
			$to = $from + (is_int($bytes) ? $bytes : strlen($bytes));
			while ($next < count($fitted) && self::runEnd($fitted[$next]) <= $from) {
				$next++;
			}
			$at = $from;
			for ($over = $next; $over < count($fitted) && $fitted[$over][0] < $to; $over++) {
				if ($fitted[$over][0] > $at) {
					$kept[] = [$at, is_int($bytes) ? $fitted[$over][0] - $at : substr($bytes, $at - $from, $fitted[$over][0] - $at)];
				}
				$at = max($at, self::runEnd($fitted[$over]));
			}
			if ($at < $to) {
				$kept[] = [$at, is_int($bytes) ? $to - $at : substr($bytes, $at - $from)];
			}
		}
		$patches = [...$kept, ...$fitted];
		usort($patches, static fn (array $one, array $other): int => $one[0] <=> $other[0]);
		return $patches;
	}

	/**
	 * Returns where a run ends.
	 * @param array{0: int, 1: int|string} $run The run, as {@see patchPayload()} takes it.
	 * @return int The offset after its last byte.
	 */
	private static function runEnd(array $run): int
	{
		return $run[0] + (is_int($run[1]) ? $run[1] : strlen($run[1]));
	}
	/**
	 * Sets the payload of a box that is not a container.
	 * @param string $value The payload bytes.
	 */
	public function setPayload(string $value): void
	{
		if (strlen($value) !== $this->getPayloadLength()) {
			$this->_statedLength = null;   // a box given other bytes states what it now holds
		}
		$this->_payload = $value;
		$this->_source = null;   // and holds them: nothing of it is in a source any more
		$this->_patches = [];
		$this->_range = null;
		$this->_isOpaque = true;   // these bytes are the payload, whatever the type means
	}

	/**
	 * Returns the child boxes of a container.
	 * @return array<int, TBMFFBox> The children.
	 */
	public function getChildren(): array
	{
		return $this->_children;
	}

	/**
	 * Sets the child boxes of a container.  Only the last of them may run to the end of the
	 * data ({@see boundSequence()}).
	 * @param array<int, TBMFFBox> $value The children.
	 * @throws TInvalidDataTypeException When a value of the list is not a box.
	 * @throws TIOException When a child follows one that is cut short.
	 */
	public function setChildren(array $value): void
	{
		$this->_children = static::boundSequence($value);
		$this->_isOpaque = false;
		$this->_statedLength = null;
	}

	/**
	 * Appends a child box.  A child that ran to the end of the data before it is made to
	 * state its length, since it no longer does.
	 * @param TBMFFBox $box The child.
	 * @throws TIOException When the last child is cut short.
	 */
	public function addChild(TBMFFBox $box): void
	{
		$this->setChildren([...$this->_children, $box]);
	}

	/**
	 * Returns the first child box of a type.
	 * @param string $type The four-character type.
	 * @return ?TBMFFBox The child, or null when absent.
	 */
	public function getChild(string $type): ?TBMFFBox
	{
		foreach ($this->_children as $child) {
			if ($child->getType() === $type) {
				return $child;
			}
		}
		return null;
	}

	/**
	 * Returns a FullBox container's version and flags as stored.  A box built rather than
	 * parsed has none until it is composed, which pads them to the length its type needs.
	 * @return string The version and flags, empty for a container that is not a FullBox, or
	 *   that was read from a file whose writer left them out.
	 */
	public function getFullBoxHeader(): string
	{
		return $this->_fullBoxHeader;
	}

	/**
	 * Sets a FullBox container's version and flags.
	 * @param string $value The version and flags.
	 */
	public function setFullBoxHeader(string $value): void
	{
		$this->_fullBoxHeader = $value;
	}

	/**
	 * Returns a container's trailing bytes that could not be read as a whole box, which a
	 * rewrite re-appends so nothing is lost.
	 * @return string The remainder, empty when the payload parsed exactly.
	 */
	public function getRemainder(): string
	{
		return $this->_remainder;
	}

	/**
	 * Sets a container's trailing bytes that are no whole box.
	 * @param string $value The remainder; empty for a container that ends with its last box.
	 */
	public function setRemainder(string $value): void
	{
		$this->_remainder = $value;
	}

	/**
	 * Indicates whether the box is written with the 64-bit length form.
	 * @return bool Whether the extended length is used.
	 */
	public function getUsesLargeSize(): bool
	{
		return $this->_usesLargeSize;
	}

	/**
	 * Forces (or releases) the 64-bit length form.  A box too large for 32 bits uses it
	 * regardless.
	 * @param bool $value Whether to write the extended length.
	 */
	public function setUsesLargeSize(bool $value): void
	{
		$this->_usesLargeSize = $value;
	}

	/**
	 * Indicates whether the box is written with a zero size, meaning it runs to the end of
	 * the data — legal only for the last box of a file.
	 * @return bool Whether the run-to-the-end length is used.
	 */
	public function getIsSizeToEnd(): bool
	{
		return $this->_isSizeToEnd;
	}

	/**
	 * Writes (or stops writing) the box with a zero size, meaning it runs to the end of the
	 * data.  The caller is responsible for it being the last box.
	 * @param bool $value Whether to write the run-to-the-end length.
	 */
	public function setIsSizeToEnd(bool $value): void
	{
		$this->_isSizeToEnd = $value;
	}

	/**
	 * Indicates whether the box states more than it holds: the last box of data that was
	 * cut off ({@see parseCutShort()}).  It is written back stating that same length for as
	 * long as its payload keeps the length it has.
	 * @return bool Whether the box is cut short.
	 */
	public function getIsCutShort(): bool
	{
		return $this->_statedLength !== null;
	}

	/**
	 * Returns the user type of a `uuid` box.
	 * @return ?string The 16-byte user type, or null when this is not a `uuid` box holding one.
	 */
	public function getUserType(): ?string
	{
		if ($this->_type !== self::UuidBox || strlen($this->_payload) < self::UserTypeLength) {
			return null;
		}
		return substr($this->_payload, 0, self::UserTypeLength);
	}

	/**
	 * Returns the content of a `uuid` box, after its user type.
	 * @return ?string The content, or null when this is not a `uuid` box holding a user type.
	 */
	public function getUserPayload(): ?string
	{
		return $this->getUserType() === null ? null : substr($this->_payload, self::UserTypeLength);
	}

	/**
	 * Packs the box (and any children) back to bytes, keeping the size form it was read
	 * with and moving to the 64-bit length when a box outgrows 32 bits.
	 * @return string The box bytes.
	 */
	public function toBinary(): string
	{
		return implode('', $this->toParts());
	}

	/**
	 * Returns the box as the run of byte strings that, joined, are {@see toBinary()}: its
	 * header, then its payload or the parts of each child.  Nothing is joined on the way,
	 * so whoever writes a file of boxes holds a large payload once more, not once for
	 * every box it is nested in.
	 * @return string[] The parts, in order.
	 */
	public function toParts(): array
	{
		return array_map(static fn (string|TSourceRange $piece): string => is_string($piece) ? $piece : self::readWhole($piece), $this->toPieces());
	}

	/**
	 * Reads a payload left in its source whole, where it may be.
	 * @param TSourceRange $range The payload.
	 * @throws TIOException When it is longer than may be read whole, or the source can no
	 *   longer be read.
	 * @return string The bytes.
	 */
	private static function readWhole(TSourceRange $range): string
	{
		TImageFile::assertHeldSize($range->getLength());
		return $range->read();
	}

	/**
	 * Returns the length the box is written in, header included.  Nothing is joined and
	 * nothing left in a source is read to learn it.
	 * @return int The length in bytes.
	 */
	public function getLength(): int
	{
		return self::piecesLength($this->toPieces());
	}

	/**
	 * Returns how many bytes of the box, and of the boxes it holds, were left in a source.
	 * @return int The bytes; none for a box that is held.
	 */
	public function getDeferredLength(): int
	{
		return self::piecesLength(array_filter($this->toPieces(), static fn (string|TSourceRange $piece): bool => !is_string($piece)));
	}

	/**
	 * Adds up the lengths of pieces.
	 * @param array<int, string|TSourceRange> $pieces The pieces ({@see toPieces()}).
	 * @return int Their length together.
	 */
	private static function piecesLength(array $pieces): int
	{
		return array_sum(array_map(static fn (string|TSourceRange $piece): int => is_string($piece) ? strlen($piece) : $piece->getLength(), $pieces));
	}

	/**
	 * Returns the box as the run of pieces that, written one after another, are the box: as
	 * {@see toParts()} gives them, but for a payload left in its source, which is given as
	 * the range it is with what was written over it.  Whoever writes a file from these
	 * copies that payload from the source and never holds it.
	 * @return array<int, string|TSourceRange> The pieces, in order.
	 */
	public function toPieces(): array
	{
		$parts = [$this->getPayloadRange() ?? $this->_payload];
		if ($this->getIsContainer()) {
			// A FullBox container built from nothing always writes its version and flags:
			// without them a re-read takes the first four bytes of the first child for the
			// header and loses a box.  One that was read writes what it was read with.
			$parts = [$this->_keepsHeader ? $this->_fullBoxHeader : str_pad($this->_fullBoxHeader, static::fullBoxHeaderLength($this->_type), "\0")];
			foreach ($this->_children as $child) {
				array_push($parts, ...$child->toPieces());
			}
			$parts[] = $this->_remainder;
		}
		$payload = self::piecesLength($parts);
		if ($this->_isSizeToEnd) {
			return [pack('N', 0) . $this->_type, ...$parts];
		}
		$length = 8 + $payload;
		if ($this->_usesLargeSize || $length > 0xFFFFFFFF) {
			$length = $this->_statedLength ?? 16 + $payload;
			return [pack('N', 1) . $this->_type . pack('NN', $length >> 32, $length & 0xFFFFFFFF), ...$parts];
		}
		$length = $this->_statedLength ?? $length;
		return [pack('N', $length) . $this->_type, ...$parts];
	}
}
