<?php

/**
 * TTIFFTag class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/pradosoft/prado
 * @license https://github.com/pradosoft/prado/blob/master/LICENSE
 */

namespace Prado\IO\Image\TIFF;

use Prado\Exceptions\TIOException;
use Prado\IO\Image\TImageFile;
use Prado\IO\Image\TSourceRange;
use Prado\TComponent;

/**
 * TTIFFTag class.
 *
 * One IFD field: the numeric {@see getId() id}, the {@see getType() TIFF data type},
 * and the {@see getValues() value set} ({@see TTIFFDataType}'s representation — an
 * array, or a byte string for Ascii/Undefined).  {@see getValue()} unwraps a
 * single-element set to its scalar, and {@see getRational()} answers a rational
 * element as a float.
 *
 * A tag whose value is itself an IFD (the EXIF, GPS, and Interoperability sub-IFD
 * pointers) carries the parsed child as {@see getSubIfd()}; the pointer value is then
 * recomputed on compose.  A tag read from a file remembers its original value-area
 * {@see getOffset() offset}; setting {@see setPreserveOffset()} asks the writer to
 * keep the value at that exact offset (the makernote safeguard — internal makernote
 * pointers stay valid across a rewrite).
 *
 * @author Brad Anderson <belisoful@icloud.com>
 */
class TTIFFTag extends TComponent
{
	/** @var int The tag id. */
	private int $_id;

	/** @var int The {@see TTIFFDataType} of the value set. */
	private int $_type;

	/** @var array|string The value set (a byte string for Ascii/Undefined, for a long field of bytes, and for a field of numbers given as its bytes). */
	private array|string $_values;

	/** @var ?TSourceRange The bytes of a value a lazy read left in its source ({@see setDeferredValue()}), or null. */
	private ?TSourceRange $_deferred = null;

	/** @var bool Whether the bytes left in the source are in the big-endian order. */
	private bool $_deferredBigEndian = false;

	/**
	 * @var null|array<int, array{0: \WeakReference, 1: int}>|\WeakReference The scanned document whose
	 *   directories hold the field and that counts what the value holds
	 *   ({@see TTIFFDocument::holdValue()}), or null; or, where there are several, each by
	 *   object id with how many of its directories hold the field.  A field is held by
	 *   one document all but always, and a list for each was an object larger by a step.
	 *   Each is held weakly, by the one reference PHP keeps for a document however many
	 *   fields name it: held as it is, a document whose field another had been given
	 *   lived as long as that one, with its source and all it read.
	 */
	private null|\WeakReference|array $_holder = null;

	/** @var int How many of that document's directories hold the field, where there is one. */
	private int $_uses = 0;

	/** @var array<string, ?\Closure> What puts back each kind of part of a field a change in progress has changed ({@see keep()}). */
	private static array $_putBack = ['value' => null, 'holder' => null, 'part' => null];

	/**
	 * @var array<string, int> The parts a change in progress keeps, each by a bit
	 *   ({@see keep()}): the value -- its type, its values or the place they lie, and their
	 *   order -- the documents that hold the field with their counts of directories, and
	 *   each other part on its own.
	 */
	private const KeptParts = ['value' => 1, 'holder' => 2, '_subIfds' => 4, '_linked' => 8, '_offset' => 16, '_preserveOffset' => 32, '_externalData' => 64];

	/**
	 * @var array<int, string> How a change in progress packs values it keeps
	 *   ({@see keptValue()}): floating-point numbers, and whole numbers in eight bytes,
	 *   four and two.
	 */
	private const KeptFormats = [1 => 'e*', 2 => 'q*', 3 => 'V*', 4 => 'v*'];

	/** @var int Every part kept for a change, where the change made the field ({@see getIsNew()}). */
	private const KeptAll = 0x3FF;

	/**
	 * @var int The value or the documents that hold the field have been kept for the
	 *   outermost change in progress or a change inside it ({@see getIsChanged()}).
	 */
	private const Changed = 0x200;

	/**
	 * @var int The change in progress the parts were kept for, or that made the field
	 *   ({@see TTIFFDocument::getChange()}), above the parts kept for it, by bit, in the low ten bits.
	 */
	private int $_kept = 0;

	/** @var TTIFFIfd[] The directories a pointer names, in the order of its offsets: one, or as many as a SubIFDs field points at. */
	private array $_subIfds = [];

	/** @var array<int, true> The places in that list of the directories another field holds ({@see getIfdLinks()}). */
	private array $_linked = [];

	/** @var ?int The value-area offset the tag was read from, when out-of-line. */
	private ?int $_offset = null;

	/** @var bool Whether the writer must keep the value at its original offset. */
	private bool $_preserveOffset = false;

	/** @var null|array<int, \Prado\IO\Image\TSourceRange|string> The captured data blocks of an offsets tag (strips/tiles), or null. */
	private ?array $_externalData = null;

	/**
	 * Constructs a tag.
	 * @param int $id The tag id.
	 * @param int $type The {@see TTIFFDataType}.
	 * @param array|string $values The value set.
	 */
	public function __construct(int $id, int $type, array|string $values = [])
	{
		TTIFFDataType::assertValues($type, $values);
		$this->_id = $id;
		$this->_type = $type;
		$this->_values = TTIFFDataType::normalize($type, $values);
		$this->_kept = TTIFFDocument::getChange() << 10 | self::KeptAll;
		parent::__construct();
	}

	/**
	 * Makes the copy a field of no document: what its value holds is counted by the one
	 * whose directory it is given to, on its own.  Copied as it was, it was counted as
	 * the field it was copied from, and a value given it as that field's.
	 */
	public function __clone()
	{
		parent::__clone();
		$this->_holder = null;
		$this->_uses = 0;
		$this->_kept = TTIFFDocument::getChange() << 10 | self::KeptAll;
	}

	/**
	 * Returns the tag id.
	 * @return int The tag id.
	 */
	public function getId(): int
	{
		return $this->_id;
	}

	/**
	 * Returns the TIFF data type.
	 * @return int A {@see TTIFFDataType} constant.
	 */
	public function getType(): int
	{
		return $this->_type;
	}

	/**
	 * Sets the TIFF data type.
	 * @param int $value A {@see TTIFFDataType} constant.
	 */
	public function setType(int $value): void
	{
		$values = $this->held();
		TTIFFDataType::assertValues($value, $values);
		$values = TTIFFDataType::normalize($value, $values);
		$this->countHeld($value, $values);
		$this->keep('value');
		$this->_type = $value;
		$this->_values = $values;
		$this->_deferred = null;
	}

	/**
	 * Returns the value set.  A field of the BYTE or SBYTE type with more values than
	 * {@see TTIFFDataType::MaxUnpackedBytes} is held as its bytes, like one of a string
	 * type; {@see getIntegers()} and {@see getBytes()} answer the same for either form.
	 * @return array|string The values (a byte string for Ascii/Undefined, and for a long
	 *   field of bytes).
	 */
	public function getValues(): array|string
	{
		return $this->held();
	}

	/**
	 * Sets the value set.  A field of bytes is held in the form its length calls for
	 * ({@see TTIFFDataType::normalize()}), whichever it is given in.
	 * @param array|string $values The values (a byte string for Ascii/Undefined, and for a
	 *   long field of bytes).
	 */
	public function setValues(array|string $values): void
	{
		TTIFFDataType::assertValues($this->_type, $values);
		$values = TTIFFDataType::normalize($this->_type, $values);
		$this->countHeld($this->_type, $values);
		$this->keep('value');
		$this->_values = $values;
		$this->_deferred = null;
	}

	/**
	 * Counts what the value comes to hold, or no longer holds, against the
	 * {@see TImageFile::getMaxFileSize() file ceiling} beside what the scanned document
	 * whose field it is holds, before the change is made: a scrub that cleans values a
	 * lazy read left in the source, or a caller that sets them, held them all at once
	 * with nothing to count them, past the memory limit; and a value made shorter was
	 * counted at its old length.  A field of no scanned document counts nothing, and one
	 * in the directories of several is counted by each, and refused where any of them
	 * has no room for it.  While a change is in progress, what the value held is kept
	 * for the change to put back, and counted until the change is made.
	 * @param int $type The {@see TTIFFDataType} of the new value.
	 * @param array|string $values The new value, normalized.
	 * @throws TIOException When a document would hold more than may be read
	 *   whole ({@see TTIFFDocument::holdValue()}), before anything changes.
	 */
	private function countHeld(int $type, array|string $values): void
	{
		$holders = $this->getHolders();
		if ($holders !== []) {
			$bytes = self::heldSize($type, $values);
			$held = $this->getHeld();
			$kept = $this->countsKept($holders, $held);
			foreach ($holders as $at => $holder) {
				if ($bytes - $held + $kept[$at] > 0) {
					$holder->assertHolds($bytes - $held + $kept[$at]);
				}
			}
			$this->keep('value');
			foreach ($holders as $at => $holder) {
				$holder->holdValue($bytes - $held, $kept[$at]);
			}
		}
	}

	/**
	 * Returns the bytes a value holds outside its entry: none for one of four bytes or
	 * fewer, which the entry holds.
	 * @param int $type The {@see TTIFFDataType}.
	 * @param array|string $values The values, normalized.
	 * @return int The bytes.
	 */
	private static function heldSize(int $type, array|string $values): int
	{
		$bytes = TTIFFDataType::countOf($type, $values) * TTIFFDataType::getSize($type);
		return $bytes > 4 ? $bytes : 0;
	}

	/**
	 * Returns the bytes of the value that each document holding the field counts as kept
	 * where a change in progress keeps the value now ({@see TTIFFDocument::countsKept()}): none
	 * where the change has kept it already, or keeps nothing of the field.
	 * @param TTIFFDocument[] $holders The documents.
	 * @param int $held The bytes the value holds.
	 * @return int[] The bytes, in the order of the documents.
	 */
	private function countsKept(array $holders, int $held): array
	{
		$keeps = $this->keeps('value');
		$kept = [];
		foreach ($holders as $at => $holder) {
			$kept[$at] = $keeps ? $holder->countsKept($this, $held) : 0;
		}
		return $kept;
	}

	/**
	 * Returns the bytes the field's value holds outside its entry: none for one a lazy
	 * read left in the source, which is read each time it is asked for and let go.
	 * @return int The bytes.
	 */
	public function getHeldBytes(): int
	{
		return $this->_deferred === null ? self::heldSize($this->_type, $this->_values) : 0;
	}

	/**
	 * Returns the scanned documents that count what the value holds
	 * ({@see TTIFFDocument::holdValue()}): those whose directories hold the field.
	 * @return TTIFFDocument[] The documents, none for a field of none.
	 */
	public function getHolders(): array
	{
		$holders = [];
		foreach (is_array($this->_holder) ? array_column($this->_holder, 0) : [$this->_holder] as $reference) {
			if (($holder = $reference?->get()) !== null) {
				$holders[] = $holder;
			}
		}
		return $holders;
	}

	/**
	 * Returns the bytes of the value each document that holds the field has counted:
	 * what it holds, and none for a field of no document.  Being what the value holds,
	 * it is put back with the value.
	 * @return int The bytes.
	 */
	public function getHeld(): int
	{
		return $this->getHolders() === [] ? 0 : $this->getHeldBytes();
	}

	/**
	 * Returns how many of a document's directories hold the field, as that document
	 * counts them.
	 * @param TTIFFDocument $holder The document.
	 * @return int The count: none for a document that does not hold the field.
	 */
	public function getUsesIn(TTIFFDocument $holder): int
	{
		if (is_array($this->_holder)) {
			$entry = $this->_holder[spl_object_id($holder)] ?? null;
			return $entry !== null && $entry[0]->get() === $holder ? $entry[1] : 0;
		}
		return $this->_holder?->get() === $holder ? $this->_uses : 0;
	}

	/**
	 * Says in how many of a scanned document's directories the field is: it is let go by
	 * the document when it leaves the last of them, and by the value when it leaves the
	 * last document.  The document says so ({@see TTIFFDocument::exchangeTag()}), having
	 * counted the bytes, which a document that comes to hold the field counts as what
	 * the value holds, and every other that holds it has counted.
	 * @param TTIFFDocument $holder The document.
	 * @param int $uses How many of its directories hold the field; none to let it go.
	 */
	public function setUsesIn(TTIFFDocument $holder, int $uses): void
	{
		$uses = max(0, $uses);
		if ($uses === $this->getUsesIn($holder)) {
			return;
		}
		$this->keep('holder');
		$holders = [];
		foreach (is_array($this->_holder) ? $this->_holder : [[$this->_holder, $this->_uses]] as [$reference, $count]) {
			if (($other = $reference?->get()) !== null) {
				$holders[spl_object_id($other)] = [$reference, $count];   // and none that is gone
			}
		}
		if ($uses > 0) {
			$holders[spl_object_id($holder)] = [\WeakReference::create($holder), $uses];
		} else {
			unset($holders[spl_object_id($holder)]);
		}
		[$this->_holder, $this->_uses] = match (count($holders)) {
			0 => [null, 0],
			1 => reset($holders),
			default => [$holders, 0],
		};
	}

	/**
	 * Keeps parts of the field as they are, for a change in progress to put back
	 * ({@see TTIFFDocument::keepChanges()}): only those the change sets, each as it was and not
	 * as a copy of the field, which was a thousand bytes and more where a scrub cut every
	 * field of a file; each once for a change, as it was before the change, and none of
	 * a field the change made.  A value is kept as one record, a value left in the source
	 * as the place it lies, and so are the first document that holds the field and its
	 * count.  The record is counted by each document that holds the field.
	 * @param string ...$names The parts ({@see KeptParts}).
	 */
	private function keep(string ...$names): void
	{
		$change = TTIFFDocument::getChange();
		if ($change === 0) {
			return;
		}
		if ($this->_kept >> 10 !== $change) {
			// Changed in a change the outermost one holds, it stays changed.
			$this->_kept = $change << 10 | ($this->_kept >> 10 >= TTIFFDocument::getFirstChange() ? $this->_kept & self::Changed : 0);
		}
		$holders = null;
		foreach ($names as $name) {
			if (($this->_kept & self::KeptParts[$name]) === 0) {
				[$putBack, $part, $value] = match ($name) {
					'value' => [self::$_putBack['value'] ??= static function (self $tag, int $form, array|string|TSourceRange $value): void {
						$tag->_type = $form >> 1 & 0xFFFF;
						$tag->_deferredBigEndian = ($form & 1) === 1;
						$tag->_deferred = $value instanceof TSourceRange ? $value : null;
						$tag->_values = $value instanceof TSourceRange ? TTIFFDataType::normalize($tag->_type, []) : self::looseValues($form >> 17 & 7, ($form & 1 << 20) !== 0, $value);
					}, ...$this->keptValue()],
					'holder' => [self::$_putBack['holder'] ??= static function (self $tag, int $uses, null|\WeakReference|array $holder): void {
						$tag->_holder = $holder;
						$tag->_uses = $uses;
					}, $this->_uses, $this->_holder],
					default => [self::$_putBack['part'] ??= static function (self $tag, string $name, mixed $value): void {
						$tag->$name = $value;
					}, $name, $this->$name],
				};
				TTIFFDocument::keepChange($putBack, $this, $part, $value, $holders ??= $this->getHolders());
				$this->_kept |= self::KeptParts[$name] | ($name === 'value' || $name === 'holder' ? self::Changed : 0);
			}
		}
	}

	/**
	 * Returns how a change in progress keeps the value ({@see keep()}): its type and
	 * order as a number, and its values packed into a string where they are a list of
	 * whole numbers, of pairs of them or of floating-point numbers -- each whole number in
	 * two bytes, four or eight, by the widest, and in eight where one is below zero, which
	 * is less than a number costs in a list -- which comes back as the list it was
	 * ({@see looseValues()}): as a list, a rational was three hundred bytes, and a scrub
	 * that cut every field of a file kept one for each.  A value left in the source is
	 * kept as the place it lies.
	 * @return array{0: int, 1: array|string|TSourceRange} The number, and the values.
	 */
	private function keptValue(): array
	{
		$form = $this->_type << 1 | (int) $this->_deferredBigEndian;
		$values = $this->_values;
		if ($this->_deferred !== null || !is_array($values) || $values === [] || !array_is_list($values)) {
			return [$form, $this->_deferred ?? $values];
		}
		if (is_float($values[0])) {
			foreach ($values as $value) {
				if (!is_float($value)) {
					return [$form, $values];
				}
			}
			return [$form | 1 << 17, pack('e*', ...$values)];
		}
		$pairs = is_array($values[0]);
		if ($pairs) {
			foreach ($values as $value) {
				if (!is_array($value) || count($value) !== 2 || !array_is_list($value)) {
					return [$form, $values];
				}
			}
			$values = array_merge(...$values);
		}
		foreach ($values as $value) {
			if (!is_int($value)) {
				return [$form, $this->_values];
			}
		}
		$least = min($values);
		$most = max($values);
		$format = match (true) {
			$least < 0 || $most > 0xFFFFFFFF => 2,
			$most > 0xFFFF => 3,
			default => 4,
		};
		return [$form | $format << 17 | (int) $pairs << 20, pack(self::KeptFormats[$format], ...$values)];
	}

	/**
	 * Returns values a change in progress kept ({@see keptValue()}) as they were.
	 * @param int $format How they were packed: not at all (0), or by the
	 *   {@see KeptFormats} of the number.
	 * @param bool $pairs Whether they were pairs, packed one after the other.
	 * @param array|string $values The values as they were kept.
	 * @return array|string The values.
	 */
	private static function looseValues(int $format, bool $pairs, array|string $values): array|string
	{
		if ($format === 0 || !is_string($values)) {
			return $values;
		}
		$list = array_values(unpack(self::KeptFormats[$format], $values));
		return $pairs ? array_chunk($list, 2) : $list;
	}

	/**
	 * Indicates whether a change in progress is yet to keep a part of the field
	 * ({@see keep()}).
	 * @param string $name The name of the part.
	 * @return bool Whether it is.
	 */
	private function keeps(string $name): bool
	{
		$change = TTIFFDocument::getChange();
		return $change !== 0 && ($this->_kept >> 10 !== $change || ($this->_kept & self::KeptParts[$name]) === 0);
	}

	/**
	 * Indicates whether the outermost change in progress, or a change inside it, has kept
	 * the field's value or the documents that hold it ({@see keep()}), or made the field:
	 * what is kept of its value now is then not what a document held as the change
	 * began, and is counted ({@see TTIFFDocument::countsKept()}).
	 * @return bool Whether it has.
	 */
	public function getIsChanged(): bool
	{
		$first = TTIFFDocument::getFirstChange();
		return $first !== 0 && $this->_kept >> 10 >= $first && ($this->_kept & self::Changed) !== 0;
	}

	/**
	 * Indicates whether the field was made since the innermost change in progress began
	 * ({@see TTIFFDocument::keepChanges()}): putting back what the change made has no need of it.
	 * @return bool Whether it was.
	 */
	public function getIsNew(): bool
	{
		$change = TTIFFDocument::getChange();
		return $change !== 0 && $this->_kept === ($change << 10 | self::KeptAll);
	}

	/**
	 * Leaves the value of the field in the source a lazy read is made from, as a strip is
	 * left: a value longer than the read may still hold beside the rest -- the layers of a
	 * Photoshop file -- is neither dropped nor the reason the file is refused.  It is
	 * written from the source ({@see getDeferredValue()}), and read whole each time it is
	 * asked for, within the {@see TImageFile::getMaxFileSize() file ceiling}, and let go
	 * again: kept, the values read to judge or report on a file were held together, which
	 * is what leaving them in the source was to spare.  A change to the field is held,
	 * and counted by the document that holds it ({@see TTIFFDocument::holdValue()}).
	 * @param TSourceRange $range The bytes of the value, a whole number of values.
	 * @param bool $bigEndian Whether they are in the big-endian order.
	 */
	public function setDeferredValue(TSourceRange $range, bool $bigEndian): void
	{
		$held = $this->getHeld();
		$holders = $this->getHolders();
		$kept = $this->countsKept($holders, $held);
		$this->keep('value');
		foreach ($holders as $at => $holder) {
			$holder->holdValue(-$held, $kept[$at]);
		}
		$this->_values = TTIFFDataType::normalize($this->_type, []);
		$this->_deferred = $range;
		$this->_deferredBigEndian = $bigEndian;
	}

	/**
	 * Returns the bytes of a value left in the source, which a write copies from there.
	 * @return ?TSourceRange The bytes, or null for a value that is held.
	 */
	public function getDeferredValue(): ?TSourceRange
	{
		return $this->_deferred;
	}

	/**
	 * Indicates whether the value can be had: one that is held, or one left in the source
	 * that is no longer than may be {@see TImageFile::getMaxFileSize() read whole}.  A
	 * carrier asks before it reads, and one that cannot be had reads as absent.
	 * @return bool Whether {@see getValues()} gives the value rather than throwing.
	 */
	public function canBeRead(): bool
	{
		return $this->_deferred === null || static::fitsReadWhole($this->_deferred->getLength());
	}

	/**
	 * Tells whether bytes are no more than may be
	 * {@see TImageFile::getMaxFileSize() read whole}: one value left in the source, or
	 * several that are to be held together.
	 * @param int $bytes The bytes.
	 * @return bool Whether they are.
	 */
	public static function fitsReadWhole(int $bytes): bool
	{
		$ceiling = TImageFile::getMaxFileSize();
		return $ceiling === null || $bytes <= $ceiling;
	}

	/**
	 * Returns the value set, reading a value left in the source whole, and not keeping
	 * it.  Its numbers are unpacked where the part ceiling has room for them, and
	 * otherwise given as the bytes, as a field given its bytes holds them.
	 * @throws TIOException When the value is longer than may be read whole, or the source
	 *   fails.
	 * @return array|string The values.
	 */
	private function held(): array|string
	{
		if ($this->_deferred === null) {
			return $this->_values;
		}
		TImageFile::assertHeldSize($this->_deferred->getLength());
		$bytes = $this->_deferred->read();
		$count = intdiv(strlen($bytes), TTIFFDataType::getSize($this->_type));
		$unpacked = TImageFile::allowsPartCount(intdiv($count * TTIFFDataType::getUnpackedSize($this->_type, $count), TImageFile::BudgetBytesPerPart));
		return TTIFFDataType::normalize($this->_type, $unpacked ? TTIFFDataType::unpack($this->_type, $bytes, $this->_deferredBigEndian) : $bytes);
	}

	/**
	 * Returns the values as whole numbers, whatever the field was stored as: the values
	 * of an integer type, the bytes of a string type, and nothing for a type whose values
	 * are not whole numbers.  A file may store any tag in any type, so a reader that
	 * shifts, masks or looks up what it is given asks for them this way: a rational or a
	 * float where it expected a number is then an empty list, not an error.  So is a field
	 * held as bytes that is too long to be numbers: each takes the memory of sixteen bytes
	 * and more, which is counted against the {@see TImageFile::getMaxParts() part ceiling}
	 * as it is for the fields that are held as numbers.  A field of numbers wider than a
	 * byte that was given its bytes is held as them, in no order of its own -- they are
	 * written as they are, whatever the order of the file -- and has no numbers to give;
	 * nor has a value a lazy read left in its source that is longer than may be read whole
	 * ({@see canBeRead()}).
	 * @return int[] The values.
	 */
	public function getIntegers(): array
	{
		if (!$this->canBeRead()) {
			return [];
		}
		$values = $this->held();
		if (is_string($values) && TTIFFDataType::getSize($this->_type) > 1) {
			return [];
		}
		if (is_string($values)) {
			if (!TImageFile::allowsPartCount(intdiv(strlen($values) * TTIFFDataType::UnpackedValueSize, TImageFile::BudgetBytesPerPart))) {
				return [];
			}
			// A run at a time, into the one list: all of them at once come back under keys
			// of their own, which was the numbers held three times over while they were read.
			$integers = [];
			for ($at = 0, $length = strlen($values); $at < $length; $at += 4096) {
				array_push($integers, ...unpack('C*', substr($values, $at, 4096)));
			}
			return $this->_type === TTIFFDataType::SByte
				? array_map(static fn (int $value): int => $value > 0x7F ? $value - 0x100 : $value, $integers)
				: $integers;
		}
		return TTIFFDataType::isInteger($this->_type) ? array_values($values) : [];
	}

	/**
	 * Tells whether the field names whole numbers: it holds a value that may be read, in a
	 * type that is numbers and neither fractions nor text, whose characters
	 * {@see getIntegers()} gives as it gives any bytes.
	 * @return bool Whether it does.
	 */
	public function namesNumbers(): bool
	{
		return $this->_type !== TTIFFDataType::Ascii && $this->_type !== TTIFFDataType::Utf8 && $this->getIntegers() !== [];
	}

	/**
	 * Returns the values as bytes, one to a value: a string type's own bytes, and the low
	 * byte of each value of an integer type, which is how a tag of bytes stored as BYTE
	 * reads.  A type whose values are not whole numbers gives no bytes, and nor does a
	 * value a lazy read left in its source that is longer than may be read whole.
	 * @return string The bytes.
	 */
	public function getBytes(): string
	{
		if (!$this->canBeRead()) {
			return '';
		}
		$values = $this->held();
		if (is_string($values)) {
			return $values;
		}
		// A run at a time: all of them at once are as many arguments, and a character
		// for each in an array of its own was the values held three times over.
		$integers = $this->getIntegers();
		$bytes = '';
		for ($at = 0, $count = count($integers); $at < $count; $at += 4096) {
			$bytes .= pack('C*', ...array_slice($integers, $at, 4096));
		}
		return $bytes;
	}

	/**
	 * Returns the element count of the value set.
	 * @return int The element count.
	 */
	public function getCount(): int
	{
		return $this->_deferred !== null
			? intdiv($this->_deferred->getLength(), TTIFFDataType::getSize($this->_type))
			: TTIFFDataType::countOf($this->_type, $this->_values);
	}

	/**
	 * Returns the single value of a one-element set, the trimmed string of an Ascii
	 * tag, or the whole value set.
	 * @return mixed The convenient scalar form, or the full set; null for a value a lazy
	 *   read left in its source that is longer than may be read whole.
	 */
	public function getValue(): mixed
	{
		if (!$this->canBeRead()) {
			return null;
		}
		$values = $this->held();
		if ($this->_type === TTIFFDataType::Ascii || $this->_type === TTIFFDataType::Utf8) {
			return rtrim((string) $values, "\0");
		}
		if (is_array($values) && count($values) === 1) {
			return $values[0];
		}
		return $values;
	}

	/**
	 * Returns a rational element as a float.
	 * @param int $index The element index. Default 0.
	 * @return ?float The quotient, or null when not rational or dividing by zero.
	 */
	public function getRational(int $index = 0): ?float
	{
		if (($this->_type !== TTIFFDataType::URational && $this->_type !== TTIFFDataType::SRational) || !$this->canBeRead()) {
			return null;
		}
		$values = $this->held();
		return isset($values[$index]) && $values[$index][1] ? $values[$index][0] / $values[$index][1] : null;
	}

	/**
	 * Returns the directory the field points at: the first, where it points at several,
	 * whichever field holds it ({@see getNamedIfds()}).  The Exif, GPS and
	 * Interoperability directories two pages share are each page's, and an edit made
	 * through either is made to the one directory.
	 * @return ?TTIFFIfd The directory, or null.
	 */
	public function getSubIfd(): ?TTIFFIfd
	{
		return $this->_subIfds[0] ?? null;
	}

	/**
	 * Sets (or clears, when null) the directory the field points at.
	 * @param ?TTIFFIfd $value The directory, or null.
	 */
	public function setSubIfd(?TTIFFIfd $value): void
	{
		$this->setNamedIfds($value === null ? [] : [$value]);
	}

	/**
	 * Returns the directories the field holds: those it names that no field before it
	 * names ({@see getNamedIfds()}).  A walk of the document goes through each directory
	 * once, under the field that holds it.  The Exif, GPS and Interoperability pointers
	 * name one; the SubIFDs field one for each offset it holds, which is where a file
	 * keeps the full picture under a preview, or the levels of a pyramid.
	 * @return TTIFFIfd[] The directories, in the order of the offsets.
	 */
	public function getSubIfds(): array
	{
		return $this->_linked === [] ? $this->_subIfds : array_values(array_diff_key($this->_subIfds, $this->_linked));
	}

	/**
	 * Sets the directories the field points at.  The offsets are worked out when the file
	 * is written, one for each.
	 * @param TTIFFIfd[] $value The directories; none makes the tag a plain value again.
	 */
	public function setSubIfds(array $value): void
	{
		$this->setNamedIfds($value);
	}

	/**
	 * Returns every directory the field points at, in the order of its offsets.  A
	 * directory two fields name -- two pages that share an Exif directory, a SubIFDs
	 * field that names one picture many times -- is held by the first that names it in
	 * a walk of the document ({@see TTIFFDocument::getAllIfds()}) and written once, there,
	 * and every field that names it is given its place.  When the field that holds it
	 * goes, the next that names it holds it; it goes when no field names it.
	 * @return TTIFFIfd[] The directories.
	 */
	public function getNamedIfds(): array
	{
		return $this->_subIfds;
	}

	/**
	 * Sets every directory the field points at, in the order of its offsets.
	 * @param TTIFFIfd[] $value The directories.
	 * @param int[] $linked The places in that list of the directories another field holds;
	 *   none for a field that holds all of them, as one given them does until the
	 *   document is next walked. Default none.
	 */
	public function setNamedIfds(array $value, array $linked = []): void
	{
		$holders = $this->getHolders();
		foreach ($holders as $holder) {
			$holder->assertRename($value);
		}
		foreach ($holders as $holder) {
			$holder->renameTag($this, $value);
		}
		$this->keep('_subIfds', '_linked');
		$this->_subIfds = array_values($value);
		$this->_linked = array_fill_keys($linked, true);
	}

	/**
	 * Returns the directories the field names that another field holds
	 * ({@see getNamedIfds()}).
	 * @return TTIFFIfd[] The directories, in the order the field names them.
	 */
	public function getIfdLinks(): array
	{
		return array_values(array_intersect_key($this->_subIfds, $this->_linked));
	}

	/**
	 * Returns the places, in the list the field names, of the directories another field
	 * holds ({@see getNamedIfds()}).
	 * @return int[] The places, in order.
	 */
	public function getLinkedPlaces(): array
	{
		return array_keys($this->_linked);
	}

	/**
	 * Indicates whether the field names any directory, one it holds or one another holds.
	 * @return bool Whether it does.
	 */
	public function getNamesIfds(): bool
	{
		return $this->_subIfds !== [];
	}

	/**
	 * Returns the value-area offset the tag was read from.
	 * @return ?int The original offset, or null when inline or synthesized.
	 */
	public function getOffset(): ?int
	{
		return $this->_offset;
	}

	/**
	 * Sets the value-area offset the tag was read from.
	 * @param ?int $value The original offset, or null.
	 */
	public function setOffset(?int $value): void
	{
		$this->keep('_offset');
		$this->_offset = $value;
	}

	/**
	 * Indicates whether the writer must keep the value at its original offset.
	 * @return bool Whether the offset is preserved on compose.
	 */
	public function getPreserveOffset(): bool
	{
		return $this->_preserveOffset;
	}

	/**
	 * Sets whether the writer must keep the value at its original offset, so data with
	 * internal absolute pointers (a makernote) stays valid across a rewrite.
	 * @param bool $value Whether to preserve the offset.
	 */
	public function setPreserveOffset(bool $value): void
	{
		$this->keep('_preserveOffset');
		$this->_preserveOffset = $value;
	}

	/**
	 * Returns the captured external data blocks of an offsets tag: the strip or tile
	 * bytes each value element points at.  The writer re-emits the blocks and rewrites
	 * the offsets (and the paired byte-counts tag) accordingly.
	 * @return null|array<int, \Prado\IO\Image\TSourceRange|string> The data blocks, or null when the tag carries none.
	 */
	public function getExternalData(): ?array
	{
		return $this->_externalData;
	}

	/**
	 * Sets (or clears, when null) the external data blocks of an offsets tag.
	 * @param null|array<int, \Prado\IO\Image\TSourceRange|string> $blocks The data blocks, one per value element, or null.
	 */
	public function setExternalData(?array $blocks): void
	{
		$this->keep('_externalData');
		$this->_externalData = $blocks;
	}

	/**
	 * Changes some of the external data blocks where they are held.  Each is let go as
	 * the one made of it takes its place, where a list made beside the one there would
	 * hold every block twice.
	 * @param int[] $places The places of the blocks to change, among those the field holds.
	 * @param \Closure(\Prado\IO\Image\TSourceRange|string, int): (\Prado\IO\Image\TSourceRange|string) $edit Given a block and its place, what takes its place.
	 */
	public function editExternalData(array $places, \Closure $edit): void
	{
		$this->keep('_externalData');
		foreach ($places as $place) {
			$this->_externalData[$place] = $edit($this->_externalData[$place], $place);
		}
	}
}
