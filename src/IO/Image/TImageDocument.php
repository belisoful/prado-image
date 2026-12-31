<?php

/**
 * TImageDocument class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-image
 * @license https://github.com/belisoful/prado-image/blob/master/LICENSE
 */

namespace Prado\IO\Image;

use Belisoful\Image\ImageFile;
use Belisoful\Image\Meta\IPTC;
use Belisoful\Image\Meta\IPTCTags;
use Belisoful\Image\Meta\XMP;
use Belisoful\Image\PrivacyCategory;
use Prado\Exceptions\TInvalidDataTypeException;
use Prado\Exceptions\TInvalidDataValueException;
use Prado\Exceptions\TInvalidOperationException;
use Prado\TComponent;
use Prado\TEventParameter;
use Prado\TPropertyValue;

/**
 * TImageDocument class.
 *
 * An image as a component: its size and its text as properties, and events around opening,
 * scrubbing and saving it.  Everything else is php-image's, on {@see getImage() Image}.
 *
 * ```php
 * $document = new TImageDocument();
 * $document->open('photo.jpg');
 * $document->setTitle('Sunset over Bergen');
 * $document->setScrubOnSave('Location, SerialNumber');
 * $document->save('photo-web.jpg');
 * ```
 *
 * A text property is read from the XMP packet, else the IPTC record set, else the Exif block.
 * One that is set is written to the XMP packet, and to the IPTC set and the Exif block where
 * the file has them, so that no two disagree.  IPTC holds less than the others, and longer
 * text is cut to fit there alone.  For a scrub, {@see setScrubOnSave() ScrubOnSave} removes
 * these texts too where their category is asked for.
 *
 * A text that is refused changes nothing.  Where the file holds an XMP packet that does not
 * read, every text is: a new packet in its place would lose what it holds, which other
 * software may read.  {@see setReplaceUnreadXmp() ReplaceUnreadXmp} replaces it anyway.
 *
 * php-image's exceptions come through as they are: `\UnexpectedValueException` for a file it
 * does not read, `\RuntimeException` for one that cannot be read or written or has no room for
 * a text, and `\InvalidArgumentException` for a text no metadata can hold, such as one that is
 * not UTF-8.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 */
class TImageDocument extends TComponent
{
	/** The class that opens a file; a subclass may name its own. */
	public const ImageClass = ImageFile::class;

	/** The class of a packet made for a file that has none; a subclass may name its own. */
	public const XmpClass = XMP::class;

	/** The class that reads text of no stated character set; a subclass may name its own. */
	public const IptcClass = IPTC::class;

	/** The class of a scrub's event parameter; a subclass may name its own. */
	public const ScrubParameterClass = TImageScrubParameter::class;

	/**
	 * Where each text is kept: the XMP accessor, the IPTC dataset, the Exif field, and the
	 * field Windows writes, which is only changed where the file has it.
	 */
	protected const TextFields = [
		'Title' => ['Title', IPTCTags::ObjectName, null, 'XPTitle'],
		'Description' => ['Description', IPTCTags::CaptionAbstract, 'ImageDescription', null],
		'Creator' => ['Creators', IPTCTags::ByLine, 'Artist', 'XPAuthor'],
		'Copyright' => ['Rights', IPTCTags::CopyrightNotice, 'Copyright', null],
		'Keywords' => ['Keywords', IPTCTags::Keywords, null, 'XPKeywords'],
	];

	/** @var ?ImageFile The image. */
	private ?ImageFile $_image = null;

	/** @var ?string The path the image was opened from. */
	private ?string $_fileName = null;

	/** @var int The categories a save removes. */
	private int $_scrubOnSave = 0;

	/** @var bool Whether a text replaces a packet that does not read. */
	private bool $_replaceUnreadXmp = false;

	/**
	 * Makes the image of a copy its own.
	 */
	public function __clone()
	{
		parent::__clone();
		if ($this->_image !== null) {
			$this->_image = clone $this->_image;
		}
	}

	//
	// ─── Opening ─────────────────────────────────────────────────────────────
	//

	/**
	 * Opens a file.
	 * @param string $path The path of a file of this machine, and no stream wrapper.  A
	 *   relative one is of the working directory at the time: {@see save()} writes to the
	 *   file that was opened, wherever the process is by then.
	 * @throws \RuntimeException When it cannot be read.
	 * @throws \UnexpectedValueException When it is in no format php-image reads, or is longer
	 *   than may be read whole.
	 * @return static This document.
	 */
	public function open(string $path): static
	{
		return $this->take(static::ImageClass::fromFile($path), static::absolutePath($path, getcwd()));
	}

	/**
	 * Opens the image a stream holds, read whole.
	 * @param mixed $stream A PSR-7 stream, PRADO's among them, or a stream resource.
	 * @throws \RuntimeException When it cannot be read.
	 * @throws \UnexpectedValueException When it is in no format php-image reads, or is longer
	 *   than may be read whole.
	 * @return static This document.
	 */
	public function openStream(mixed $stream): static
	{
		return $this->take(static::ImageClass::fromStream($stream), null);
	}

	/**
	 * Opens the image a string holds.
	 * @param string $bytes The bytes of the file.
	 * @throws \UnexpectedValueException When they are in no format php-image reads, or more
	 *   than may be read whole.
	 * @return static This document.
	 */
	public function openString(string $bytes): static
	{
		return $this->take(static::ImageClass::fromString($bytes), null);
	}

	/**
	 * Names a file by its whole path.  Links are left in it, being what the file is saved
	 * through.
	 * @param string $path The path.
	 * @param false|string $directory The working directory, or false where it cannot be told,
	 *   and the path is left as it is.
	 * @param string $separator The directory separator of the system.
	 * @return string The path from the root.
	 */
	protected static function absolutePath(string $path, false|string $directory, string $separator = DIRECTORY_SEPARATOR): string
	{
		$whole = $separator === '/' ? '~^(?:/|file://)~i' : '~^(?:[/\\\\]|[a-z]:|file://)~i';
		return $directory === false || preg_match($whole, $path) === 1 ? $path : rtrim($directory, $separator) . $separator . $path;
	}

	/**
	 * Takes an image that was opened, and says so.
	 * @param ImageFile $image The image.
	 * @param ?string $path The path it was opened from.
	 * @return static This document.
	 */
	private function take(ImageFile $image, ?string $path): static
	{
		$this->_image = $image;
		$this->_fileName = $path;
		$this->onOpen(new TEventParameter($image));
		return $this;
	}

	//
	// ─── Properties ──────────────────────────────────────────────────────────
	//

	/** @return bool Whether the document holds an image. */
	public function getHasImage(): bool
	{
		return $this->_image !== null;
	}

	/**
	 * Returns php-image's object, through which everything a file holds is reached.
	 * @throws TInvalidOperationException When no image was opened.
	 * @return ImageFile The image.
	 */
	public function getImage(): ImageFile
	{
		return $this->_image ?? throw new TInvalidOperationException('imagedocument_image_required');
	}

	/**
	 * Gives the document an image made or opened by other means: one read lazily, say.  No
	 * event is raised.
	 * @param ?ImageFile $value The image, or null for none.
	 */
	public function setImage(?ImageFile $value): void
	{
		$this->_image = $value;
		$this->_fileName = null;
	}

	/** @return ?string The whole path of the file the image was opened from, or null when it was not. */
	public function getFileName(): ?string
	{
		return $this->_fileName;
	}

	/** @return ?int The width in pixels, or null when the file states none. */
	public function getWidth(): ?int
	{
		return $this->getImage()->getWidth();
	}

	/** @return ?int The height in pixels, or null when the file states none. */
	public function getHeight(): ?int
	{
		return $this->getImage()->getHeight();
	}

	/** @return ?string The title, or null for none. */
	public function getTitle(): ?string
	{
		return $this->readText('Title');
	}

	/**
	 * Sets the title, as {@see TImageDocument the class} describes.
	 * @param ?string $value The text in UTF-8; null or an empty string removes it.
	 * @throws TInvalidOperationException When the file's XMP packet does not read
	 *   ({@see setReplaceUnreadXmp()}).
	 * @throws \InvalidArgumentException When the text cannot be held.
	 * @throws \RuntimeException When the file has no room for it.
	 */
	public function setTitle(?string $value): void
	{
		$this->writeText('Title', (string) $value === '' ? null : $value);
	}

	/** @return ?string The description, or caption, or null for none. */
	public function getDescription(): ?string
	{
		return $this->readText('Description');
	}

	/**
	 * Sets the description, as {@see TImageDocument the class} describes.
	 * @param ?string $value The text in UTF-8; null or an empty string removes it.
	 * @throws TInvalidOperationException When the file's XMP packet does not read
	 *   ({@see setReplaceUnreadXmp()}).
	 * @throws \InvalidArgumentException When the text cannot be held.
	 * @throws \RuntimeException When the file has no room for it.
	 */
	public function setDescription(?string $value): void
	{
		$this->writeText('Description', (string) $value === '' ? null : $value);
	}

	/** @return ?string The creator: several are joined with a comma, or null for none. */
	public function getCreator(): ?string
	{
		return $this->readText('Creator');
	}

	/**
	 * Sets the creator, as {@see TImageDocument the class} describes.
	 * @param ?string $value The text in UTF-8; null or an empty string removes it.
	 * @throws TInvalidOperationException When the file's XMP packet does not read
	 *   ({@see setReplaceUnreadXmp()}).
	 * @throws \InvalidArgumentException When the text cannot be held.
	 * @throws \RuntimeException When the file has no room for it.
	 */
	public function setCreator(?string $value): void
	{
		$this->writeText('Creator', (string) $value === '' ? null : $value);
	}

	/** @return ?string The copyright notice, or null for none. */
	public function getCopyright(): ?string
	{
		return $this->readText('Copyright');
	}

	/**
	 * Sets the copyright, as {@see TImageDocument the class} describes.
	 * @param ?string $value The text in UTF-8; null or an empty string removes it.
	 * @throws TInvalidOperationException When the file's XMP packet does not read
	 *   ({@see setReplaceUnreadXmp()}).
	 * @throws \InvalidArgumentException When the text cannot be held.
	 * @throws \RuntimeException When the file has no room for it.
	 */
	public function setCopyright(?string $value): void
	{
		$this->writeText('Copyright', (string) $value === '' ? null : $value);
	}

	/** @return string[] The keywords, empty for none. */
	public function getKeywords(): array
	{
		return $this->readTexts('Keywords');
	}

	/**
	 * Sets the keywords, as {@see TImageDocument the class} describes.
	 * @param null|array|string $value The keywords, or one string of them separated by
	 *   commas; null or none removes them.
	 * @throws TInvalidDataTypeException When one of them is no text.
	 * @throws TInvalidOperationException When the file's XMP packet does not read
	 *   ({@see setReplaceUnreadXmp()}).
	 * @throws \InvalidArgumentException When the text cannot be held.
	 * @throws \RuntimeException When the file has no room for it.
	 */
	public function setKeywords(null|array|string $value): void
	{
		$words = [];
		foreach (is_array($value) ? $value : explode(',', (string) $value) as $word) {
			if (!is_scalar($word) && !$word instanceof \Stringable) {
				throw new TInvalidDataTypeException('imagedocument_keyword_invalid', get_debug_type($word));
			}
			$words[] = trim((string) $word);
		}
		$this->writeText('Keywords', array_values(array_filter($words, static fn (string $word): bool => $word !== '')) ?: null);
	}

	/** @return bool Whether a text replaces an XMP packet that does not read; false by default. */
	public function getReplaceUnreadXmp(): bool
	{
		return $this->_replaceUnreadXmp;
	}

	/**
	 * Sets whether setting a text replaces an XMP packet that does not read, with all it
	 * holds, rather than being refused.  Removing one then removes the packet.
	 * {@see ImageFile::hasUnreadXMP()} tells whether the file has such a packet.
	 * @param mixed $value Whether it does.
	 */
	public function setReplaceUnreadXmp($value): void
	{
		$this->_replaceUnreadXmp = TPropertyValue::ensureBoolean($value);
	}

	/** @return int The {@see PrivacyCategory} flags a save removes; none by default. */
	public function getScrubOnSave(): int
	{
		return $this->_scrubOnSave;
	}

	/**
	 * Sets what every save removes first.
	 * @param int|string $value {@see PrivacyCategory} flags, or their names separated by
	 *   commas, `All` and `None` among them.
	 * @throws TInvalidDataValueException When a name is not a category's.
	 */
	public function setScrubOnSave(int|string $value): void
	{
		$this->_scrubOnSave = static::ensureCategories($value);
	}

	/**
	 * Reads privacy categories as a template or a configuration writes them.
	 * @param int|string $value The flags, or the names of {@see PrivacyCategory}'s constants
	 *   in any case, separated by commas or `|`; `None` is no category.
	 * @throws TInvalidDataValueException When a name is not a category's, an empty one
	 *   included, so that a value left out by mistake does not turn a scrub off, or a number
	 *   has a flag that is no category's.
	 * @return int The flags.
	 */
	public static function ensureCategories(int|string $value): int
	{
		$names = array_change_key_case((new \ReflectionClass(PrivacyCategory::class))->getConstants()) + ['none' => 0];
		if (is_int($value) || preg_match('/^-?\d+$/D', $value) === 1) {
			$flags = filter_var($value, FILTER_VALIDATE_INT);
			// One under zero is all but the flags it leaves out, as `All` is all but none.
			$known = array_reduce(array_filter($names, static fn (int $flag): bool => $flag > 0), static fn (int $all, int $flag): int => $all | $flag, 0);
			if ($flags === false || (($flags < 0 ? ~$flags : $flags) & ~$known) !== 0) {
				throw new TInvalidDataValueException('imagedocument_category_unknown', $value);
			}
			return $flags;
		}
		$flags = 0;
		foreach (preg_split('/[,|]/', $value) ?: [] as $name) {
			$name = trim($name);
			$flags |= $names[strtolower($name)] ?? throw new TInvalidDataValueException('imagedocument_category_unknown', $name);
		}
		return $flags;
	}

	//
	// ─── Scrubbing and saving ────────────────────────────────────────────────
	//

	/**
	 * Removes what identifies a person, a place, a time or a device.
	 * @param int|string $categories The {@see PrivacyCategory} flags, or their names.
	 *   Default {@see PrivacyCategory::All}.
	 * @throws \RuntimeException When what was cleaned cannot be written back.
	 * @return int How many fields, records and blocks were removed.
	 */
	public function scrub(int|string $categories = PrivacyCategory::All): int
	{
		$categories = static::ensureCategories($categories);
		$this->onBeforeScrub(new (static::ScrubParameterClass)($categories));
		$image = $this->getImage();
		$count = $image->clearPrivateData($categories);
		$this->onScrub(new (static::ScrubParameterClass)($categories, $count, $image->getUnreadData()));
		return $count;
	}

	/**
	 * Saves the image to a file, replaced whole or left as it was.
	 * @param ?string $path The path, or null for the one it was opened from.
	 * @throws TInvalidOperationException When no path is given and there is none.
	 * @throws \RuntimeException When the file cannot be written.
	 * @return int The number of bytes written.
	 */
	public function save(?string $path = null): int
	{
		$path ??= $this->_fileName ?? throw new TInvalidOperationException('imagedocument_path_required');
		return $this->write($path, static fn (ImageFile $image): int => $image->save($path));
	}

	/**
	 * Writes the image to a stream, with all that a {@see save()} does.
	 * @param mixed $stream A PSR-7 stream, PRADO's among them, or a stream resource.
	 * @throws \RuntimeException When it cannot be written.
	 * @return int The number of bytes written.
	 */
	public function saveTo(mixed $stream): int
	{
		return $this->write($stream, static fn (ImageFile $image): int => $image->streamTo($stream));
	}

	/**
	 * Raises the events of a save around it, and removes what every save removes.
	 * @param mixed $target Where the image goes, for the handlers.
	 * @param \Closure(ImageFile): int $write Writes it.
	 * @return int The number of bytes written.
	 */
	private function write(mixed $target, \Closure $write): int
	{
		$this->onBeforeSave(new TEventParameter($target));
		if ($this->_scrubOnSave !== 0) {
			$this->scrub($this->_scrubOnSave);
			// A handler of the scrub has the image in hand after it was cleaned, as has a
			// subclass that overrides the event.  What it put there is removed as well: a
			// second scrub of a clean file finds nothing.
			$this->getImage()->clearPrivateData($this->_scrubOnSave);
		}
		$length = $write($this->getImage());
		$this->onSave(new TEventParameter($target));
		return $length;
	}

	//
	// ─── Events ──────────────────────────────────────────────────────────────
	//

	/**
	 * Raises `OnOpen`, once an image was opened.
	 * @param TEventParameter $param Holds the image.
	 */
	public function onOpen(TEventParameter $param): void
	{
		$this->raiseEvent('OnOpen', $this, $param);
	}

	/**
	 * Raises `OnBeforeScrub`.  A handler that throws stops the scrub, and the save it is of.
	 * @param TImageScrubParameter $param Holds the categories.
	 */
	public function onBeforeScrub(TImageScrubParameter $param): void
	{
		$this->raiseEvent('OnBeforeScrub', $this, $param);
	}

	/**
	 * Raises `OnScrub`, once the image is clean and before it is saved: a handler that throws
	 * for what was left {@see TImageScrubParameter::getUnread() unread} stops the save.
	 * @param TImageScrubParameter $param Holds what was removed and what was left.
	 */
	public function onScrub(TImageScrubParameter $param): void
	{
		$this->raiseEvent('OnScrub', $this, $param);
	}

	/**
	 * Raises `OnBeforeSave`, ahead of the scrub {@see setScrubOnSave() ScrubOnSave} asks for,
	 * so what a handler puts into the image is scrubbed with the rest.
	 * @param TEventParameter $param Holds the path or the stream.
	 */
	public function onBeforeSave(TEventParameter $param): void
	{
		$this->raiseEvent('OnBeforeSave', $this, $param);
	}

	/**
	 * Raises `OnSave`, once the image was written.
	 * @param TEventParameter $param Holds the path or the stream.
	 */
	public function onSave(TEventParameter $param): void
	{
		$this->raiseEvent('OnSave', $this, $param);
	}

	//
	// ─── Text ────────────────────────────────────────────────────────────────
	//

	/**
	 * Reads a text of one value.
	 * @param string $field A key of {@see TextFields}.
	 * @return ?string The text, or null for none.
	 */
	private function readText(string $field): ?string
	{
		$texts = $this->readTexts($field);
		return $texts === [] ? null : implode(', ', $texts);
	}

	/**
	 * Reads a text from the first place that has it.
	 * @param string $field A key of {@see TextFields}.
	 * @return string[] The values, empty for none.
	 */
	private function readTexts(string $field): array
	{
		[$property, $dataset, $tag, $windowsTag] = static::TextFields[$field];
		$image = $this->getImage();
		$texts = self::textsOf($image->getXMP()?->{'get' . $property}());
		$iptc = $texts === [] && $image->hasIPTC() ? $image->getIPTC() : null;
		if ($iptc !== null) {
			$texts = self::textsOf($iptc[$dataset]);
		}
		$exif = $texts === [] && $image->hasEXIF() ? $image->getEXIF() : null;
		if ($exif !== null && $tag !== null) {
			// An Exif text names no character set, and is read as IPTC reads one that does not.
			$text = $exif->getValueByName($tag);
			$texts = self::textsOf(is_string($text) ? static::IptcClass::decodeUndeclared($text) : null);
		}
		if ($exif !== null && $texts === [] && $windowsTag !== null) {
			$text = (string) $exif->getTextByName($windowsTag);
			$texts = self::textsOf($field === 'Keywords' ? preg_split('/[;,]/', $text) : $text);
		}
		return $texts;
	}

	/**
	 * Lists the texts of a value that are not empty.
	 * @param mixed $value A text, a list of them, or anything else, which is none.
	 * @return string[] The texts.
	 */
	private static function textsOf(mixed $value): array
	{
		$texts = array_map(trim(...), array_filter(is_array($value) ? $value : [$value], is_string(...)));
		return array_values(array_filter($texts, static fn (string $text): bool => $text !== ''));
	}

	/**
	 * Writes a text to the packet, and to the record set and the Exif block the file has, or
	 * to none of them.
	 * @param string $field A key of {@see TextFields}.
	 * @param null|string|string[] $value The text or the keywords, or null to remove them.
	 * @throws TInvalidOperationException When the file's packet does not read, and is not to
	 *   be replaced.
	 */
	private function writeText(string $field, null|array|string $value): void
	{
		$image = $this->getImage();
		if (!$this->_replaceUnreadXmp && $image->hasUnreadXMP()) {
			throw new TInvalidOperationException('imagedocument_xmp_unread', $field);
		}
		// On a copy first: a text one of the places has no room for is then in none of them.
		self::putText(clone $image, $field, $value);
		self::putText($image, $field, $value);
	}

	/**
	 * Writes a text to each place an image has for it.
	 * @param ImageFile $image The image.
	 * @param string $field A key of {@see TextFields}.
	 * @param null|string|string[] $value The text or the keywords, or null to remove them.
	 */
	private static function putText(ImageFile $image, string $field, null|array|string $value): void
	{
		[$property, $dataset, $tag, $windowsTag] = static::TextFields[$field];
		$xmp = $image->getXMP();
		if ($xmp !== null || $value !== null) {
			$xmp ??= static::XmpClass::blank();
			$isList = $field === 'Creator' || $field === 'Keywords';
			$xmp->{'set' . $property}($isList ? (array) $value : $value);
		}
		if ($xmp !== null || $image->hasUnreadXMP()) {
			$image->setXMP($xmp);
		}
		$iptc = $image->hasIPTC() ? $image->getIPTC() : null;
		if ($iptc !== null) {
			if ($value === null) {
				unset($iptc[$dataset]);
			} else {
				$iptc[$dataset] = $value;
			}
			$image->setIPTC($iptc);
		}
		$exif = $image->hasEXIF() ? $image->getEXIF() : null;
		if ($exif !== null) {
			if ($tag !== null) {
				$exif->setValueByName($tag, $value);
			}
			if ($windowsTag !== null && $exif->getValueByName($windowsTag) !== null) {
				$exif->setValueByName($windowsTag, is_array($value) ? implode(';', $value) : $value);
			}
			$image->setEXIF($exif);
		}
	}
}
