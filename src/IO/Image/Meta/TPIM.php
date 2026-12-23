<?php

/**
 * TPIM class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/pradosoft/prado
 * @license https://github.com/pradosoft/prado/blob/master/LICENSE
 */

namespace Prado\IO\Image\Meta;

use Prado\Prado;
use Prado\TComponent;

/**
 * TPIM class.
 *
 * A Print Image Matching block (EXIF tag 50341, or a makernote's 0x0E00): the
 * `PrintIM` signature, the version string, and the tag entries — each a 16-bit tag
 * number with four data bytes.  The entry meanings are not publicly documented (every
 * PIM-aware reader reports them numerically), so entries are exposed as raw tag/data
 * pairs with {@see getEntryValue()} reading a datum as an unsigned 32-bit integer.
 *
 * {@see parse()} is byte-order aware and works around the extra NUL byte Panasonic
 * cameras write after the version; {@see toBinary()} re-packs the block.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 */
class TPIM extends TComponent
{
	use \Prado\IO\Image\TStreamIOTrait;

	/** The PrintIM block signature. */
	public const Signature = "PrintIM\x00";

	/** @var string The version string (e.g. '0300'). */
	private string $_version = '0300';

	/** @var array<int, array{tag: int, data: string}> The entries, in block order. */
	private array $_entries = [];

	/** @var bool Whether the block packs big-endian. */
	private bool $_bigEndian = true;

	/** @var int The bytes of the block that was parsed which are no part of what a block is ({@see getLooseLength()}). */
	private int $_loose = 0;

	/**
	 * Indicates whether data is a PrintIM block.
	 * @param string $data The candidate bytes.
	 * @return bool Whether the signature matches.
	 */
	public static function isPIM(string $data): bool
	{
		return str_starts_with($data, self::Signature);
	}

	/**
	 * Parses a PrintIM block.
	 * @param string $data The block bytes.
	 * @param bool $bigEndian The byte order of the surrounding EXIF block. Default true.
	 * @return false|static The parsed block, or false when the signature is absent.
	 */
	public static function parse(string $data, bool $bigEndian = true): false|static
	{
		if (!self::isPIM($data)) {
			return false;
		}
		$pim = Prado::createComponent(static::class);
		$pim->_bigEndian = $bigEndian;
		$len = strlen($data);
		$versionEnd = strpos($data, "\0", 8);
		if ($versionEnd === false) {
			$pim->_loose = $len - 8;
			return $pim;
		}
		$pim->_version = substr($data, 8, $versionEnd - 8);
		$pim->_loose = preg_match('/^\d{4}$/D', $pim->_version) === 1 ? 0 : strlen($pim->_version);
		// Panasonic writes an extra NUL after the version: prefer the count position
		// whose entries fill the block exactly, then any position that fits.
		$countPos = null;
		$count = null;
		foreach ([0, 1] as $exact) {
			foreach ([$versionEnd + 1, $versionEnd + 2] as $candidate) {
				$read = $pim->readCount($data, $candidate);
				if ($read === null) {
					continue;
				}
				$end = $candidate + 2 + $read * 6;
				if (($exact === 0 && $end === $len) || ($exact === 1 && $end <= $len)) {
					$countPos = $candidate;
					$count = $read;
					break 2;
				}
			}
		}
		if ($countPos === null) {
			$pim->_loose += self::countHeld(substr($data, $versionEnd));
			return $pim;
		}
		for ($i = 0; $i < $count; $i++) {
			$entry = $countPos + 2 + $i * 6;
			$pim->_entries[] = [
				'tag' => unpack($bigEndian ? 'n' : 'v', substr($data, $entry, 2))[1],
				'data' => substr($data, $entry + 2, 4),
			];
		}
		$pim->_loose += self::countHeld(substr($data, $countPos + 2 + $count * 6));
		return $pim;
	}

	/**
	 * Counts the bytes of a run that hold something: every byte that is not a zero.
	 * @param string $bytes The run.
	 * @return int How many of its bytes are not padding.
	 */
	private static function countHeld(string $bytes): int
	{
		return strlen($bytes) - substr_count($bytes, "\0");
	}

	/**
	 * Returns how many bytes of the block that was parsed are no part of what a PrintIM
	 * block is: a version that is not four digits, and whatever follows the last entry --
	 * or the version, where the entries could not be found -- that is not zeros.  A block
	 * is its signature, its version, a count and that many entries of six bytes; anything
	 * else in the field is whatever was put there, and {@see toBinary()} does not write it.
	 * @return int The bytes; none for a block that was built, or holds only what it defines.
	 */
	public function getLooseLength(): int
	{
		return $this->_loose;
	}

	/**
	 * Parses a PrintIM block from a PSR-7 stream or stream resource, reading from the
	 * current position to the end.
	 * @param mixed $stream The {@see \Psr\Http\Message\StreamInterface} or PHP stream resource.
	 * @param bool $bigEndian The byte order of the surrounding EXIF block. Default true.
	 * @throws \Prado\Exceptions\TIOException When the stream holds more than the
	 *   {@see \Prado\IO\Image\TImageFile::getMaxFileSize() file ceiling}.
	 * @return false|static The parsed block, or false when the signature is absent.
	 */
	public static function fromStream(mixed $stream, bool $bigEndian = true): false|static
	{
		return static::parse(static::boundedBytes($stream), $bigEndian);
	}

	/**
	 * Reads a plausible entry count.
	 * @param string $data The block bytes.
	 * @param int $pos The count position.
	 * @return ?int The count, or null when unreadable.
	 */
	protected function readCount(string $data, int $pos): ?int
	{
		if ($pos + 2 > strlen($data)) {
			return null;
		}
		return unpack($this->_bigEndian ? 'n' : 'v', substr($data, $pos, 2))[1];
	}

	/**
	 * Returns the version string.
	 * @return string The version (e.g. '0300').
	 */
	public function getVersion(): string
	{
		return $this->_version;
	}

	/**
	 * Sets the version string.
	 * @param string $value The version.
	 */
	public function setVersion(string $value): void
	{
		$this->_version = $value;
	}

	/**
	 * Returns the entries in block order.
	 * @return array<int, array{tag: int, data: string}> The tag/data entries.
	 */
	public function getEntries(): array
	{
		return $this->_entries;
	}

	/**
	 * Returns the first entry's data for a tag number.
	 * @param int $tag The PIM tag number.
	 * @return ?string The four data bytes, or null when absent.
	 */
	public function getEntry(int $tag): ?string
	{
		foreach ($this->_entries as $entry) {
			if ($entry['tag'] === $tag) {
				return $entry['data'];
			}
		}
		return null;
	}

	/**
	 * Returns an entry's data as an unsigned 32-bit integer.
	 * @param int $tag The PIM tag number.
	 * @return ?int The value, or null when absent.
	 */
	public function getEntryValue(int $tag): ?int
	{
		$data = $this->getEntry($tag);
		return $data === null || strlen($data) < 4 ? null : unpack($this->_bigEndian ? 'N' : 'V', $data)[1];
	}

	/**
	 * Adds or replaces an entry.
	 * @param int $tag The PIM tag number.
	 * @param int|string $data The four data bytes, or an integer packed in block order.
	 */
	public function setEntry(int $tag, int|string $data): void
	{
		$bytes = is_int($data) ? pack($this->_bigEndian ? 'N' : 'V', $data) : str_pad(substr($data, 0, 4), 4, "\0");
		foreach ($this->_entries as $i => $entry) {
			if ($entry['tag'] === $tag) {
				$this->_entries[$i]['data'] = $bytes;
				return;
			}
		}
		$this->_entries[] = ['tag' => $tag, 'data' => $bytes];
	}

	/**
	 * Packs the block back to bytes.
	 * @return string The PrintIM block.
	 */
	public function toBinary(): string
	{
		$out = self::Signature . $this->_version . "\0" . pack($this->_bigEndian ? 'n' : 'v', count($this->_entries));
		foreach ($this->_entries as $entry) {
			$out .= pack($this->_bigEndian ? 'n' : 'v', $entry['tag']) . str_pad(substr($entry['data'], 0, 4), 4, "\0");
		}
		return $out;
	}
}
