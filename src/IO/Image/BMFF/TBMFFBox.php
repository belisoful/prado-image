<?php

/**
 * TBMFFBox class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/pradosoft/prado
 * @license https://github.com/pradosoft/prado/blob/master/LICENSE
 */

namespace Prado\IO\Image\BMFF;

use Prado\Exceptions\TIOException;
use Prado\IO\Image\TImageFile;
use Prado\IO\Image\TStreamIOTrait;
use Prado\TComponent;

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
	 * Constructs a box.
	 * @param string $type The four-character type.
	 * @param string $payload The payload (ignored for a container with children).
	 * @param array<int, TBMFFBox> $children The child boxes, for a container.
	 */
	public function __construct(string $type = '', string $payload = '', array $children = [])
	{
		$this->_type = substr(str_pad($type, 4), 0, 4);
		$this->_payload = $payload;
		$this->_children = $children;
		parent::__construct();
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
	 * throwing, and whatever is left over is returned as the remainder so a caller can
	 * rewrite the sequence byte-faithfully.
	 *
	 * Every box, at every depth, counts against the {@see TImageFile::getMaxParts() part
	 * ceiling} of the sequence the walk started on.
	 * @param string $bytes The bytes holding the sequence.
	 * @param int $depth The nesting depth of the sequence.
	 * @param int $count The boxes counted so far in the walk, by reference; a caller starting
	 *   a walk leaves it out.
	 * @param ?int $total The length of the data the walk started on; null for these bytes.
	 * @throws TIOException When the walk meets more boxes than its ceiling and length allow.
	 * @return array{0: array<int, static>, 1: string} The boxes and the trailing remainder.
	 */
	public static function parseSequence(string $bytes, int $depth = 0, int &$count = 0, ?int $total = null): array
	{
		return static::parseRange($bytes, 0, strlen($bytes), $depth, $count, $total ?? strlen($bytes));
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
	 * @throws TIOException When the walk meets more boxes than its ceiling and length allow.
	 * @return array{0: array<int, static>, 1: string} The boxes and the trailing remainder.
	 */
	protected static function parseRange(string $bytes, int $pos, int $end, int $depth, int &$count, int $total): array
	{
		$boxes = [];
		foreach (static::scan($bytes, $pos, $end) as [$type, $at, $payloadAt, $next, $usesLargeSize, $isSizeToEnd]) {
			TImageFile::assertPartCount(++$count, $total);
			$box = new static($type);
			$box->_usesLargeSize = $usesLargeSize;
			$box->_isSizeToEnd = $isSizeToEnd;
			$prefix = static::fullBoxHeaderLengthIn($type, $bytes, $payloadAt, $next);
			if (static::isContainerType($type) && $depth < static::MaxDepth && $next - $payloadAt >= $prefix) {
				$box->_fullBoxHeader = substr($bytes, $payloadAt, $prefix);
				$box->_keepsHeader = true;
				[$box->_children, $box->_remainder] = static::parseRange($bytes, $payloadAt + $prefix, $next, $depth + 1, $count, $total);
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
	 * Steps over the box sequence held between two offsets of the data without making a box
	 * of any of them: each whole box is described by where it lies.  The walk is the
	 * grammar's own -- the 64-bit length, the length that runs to the end -- and stops at
	 * the first length that does not fit, as {@see parseSequence()} does, so a table of
	 * boxes can be read where it lies and at the cost of nothing but the step.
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
	 * @param array<int, TBMFFBox> $boxes The boxes, in the order they are written.
	 * @throws TIOException When a box follows one that is cut short.
	 * @return array<int, TBMFFBox> The same boxes, keyed from zero.
	 */
	public static function boundSequence(array $boxes): array
	{
		$boxes = array_values($boxes);
		for ($i = count($boxes) - 2; $i >= 0; $i--) {
			if ($boxes[$i]->_statedLength !== null) {
				throw new TIOException('bmff_box_cut_short', $boxes[$i]->_type);
			}
			$boxes[$i]->_isSizeToEnd = false;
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
	 * @return false|static The first box, or false when nothing parses.
	 */
	public static function fromStream(mixed $stream): false|static
	{
		return static::parse(static::sourceBytes($stream));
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
	 * Returns the payload of a box that is not a container.
	 * @return string The payload bytes.
	 */
	public function getPayload(): string
	{
		return $this->_payload;
	}

	/**
	 * Sets the payload of a box that is not a container.
	 * @param string $value The payload bytes.
	 */
	public function setPayload(string $value): void
	{
		if (strlen($value) !== strlen($this->_payload)) {
			$this->_statedLength = null;   // a box given other bytes states what it now holds
		}
		$this->_payload = $value;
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
		$parts = [$this->_payload];
		if ($this->getIsContainer()) {
			// A FullBox container built from nothing always writes its version and flags:
			// without them a re-read takes the first four bytes of the first child for the
			// header and loses a box.  One that was read writes what it was read with.
			$parts = [$this->_keepsHeader ? $this->_fullBoxHeader : str_pad($this->_fullBoxHeader, static::fullBoxHeaderLength($this->_type), "\0")];
			foreach ($this->_children as $child) {
				array_push($parts, ...$child->toParts());
			}
			$parts[] = $this->_remainder;
		}
		$payload = array_sum(array_map('strlen', $parts));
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
