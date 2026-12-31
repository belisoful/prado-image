<?php

/**
 * TImageContentValidator class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-image
 * @license https://github.com/belisoful/prado-image/blob/master/LICENSE
 */

namespace Prado\IO\Image;

use Belisoful\Image\ImageFile;
use Belisoful\Image\PrivacyCategory;
use Prado\Exceptions\TInvalidDataValueException;
use Prado\Prado;
use Prado\Web\UI\WebControls\TFileUploadItem;
use Prado\Web\UI\WebControls\TImageValidator;

/**
 * TImageContentValidator class.
 *
 * Validates uploaded pictures by reading them with php-image, which knows formats PHP's
 * `getimagesize()` may not, HEIF, AVIF and JPEG XL among them.  All of {@see TImageValidator}'s
 * restrictions apply, and a file that does not read fails.
 *
 * {@see setRefusedData() RefusedData} refuses a picture that holds private data of the chosen
 * categories, where the user is to be asked for another file.  It then also refuses one that
 * holds what php-image does not read, which may be that data, unless
 * {@see setRefusedUnread() RefusedUnread} says otherwise.  To clean the picture instead, use
 * {@see TImageUploadScrub}, after which this finds nothing to refuse.
 *
 * The browser checks the files' sizes, number and types.  The pictures are read on the server
 * alone, since a browser refuses the formats it cannot show.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 */
class TImageContentValidator extends TImageValidator
{
	/** The class that opens a file; a subclass may name its own. */
	public const ImageClass = ImageFile::class;

	/** @var ?ImageFile The picture being validated. */
	private ?ImageFile $_image = null;

	/** @return int The {@see PrivacyCategory} flags a picture is refused for; none by default. */
	public function getRefusedData(): int
	{
		return $this->getViewState('RefusedData', 0);
	}

	/**
	 * Sets the private data a picture is refused for.
	 * @param int|string $value {@see PrivacyCategory} flags, or their names separated by
	 *   commas.
	 * @throws TInvalidDataValueException When a name is not a category's.
	 */
	public function setRefusedData(int|string $value): void
	{
		$this->setViewState('RefusedData', TImageDocument::ensureCategories($value), 0);
	}

	/** @return int The kinds of unread data a picture is refused for; all by default. */
	public function getRefusedUnread(): int
	{
		return $this->getViewState('RefusedUnread', PrivacyCategory::Unread);
	}

	/**
	 * Sets which kinds of data php-image does not read a picture is refused for, where
	 * {@see setRefusedData() RefusedData} is set.  Such data may be what is to be refused: a
	 * position in the movie a phone keeps after the picture, or in a packet that does not
	 * parse.  It is as often a camera's own and harmless, so ordinary photographs are refused
	 * for it as well.
	 * @param int|string $value `Unread`, the default, for all; or of `TrailingData`,
	 *   `UnreadCarrier` and `UnknownBlock` those that matter; or `None`, to refuse only what
	 *   was read.
	 * @throws TInvalidDataValueException When a name is not a category's, or the value is of
	 *   other categories alone, which would refuse nothing.
	 */
	public function setRefusedUnread(int|string $value): void
	{
		$kinds = TImageDocument::ensureCategories($value);
		if ($kinds !== 0 && ($kinds & PrivacyCategory::Unread) === 0) {
			throw new TInvalidDataValueException('imagecontentvalidator_unread_invalid', $value);
		}
		$this->setViewState('RefusedUnread', $kinds & PrivacyCategory::Unread, PrivacyCategory::Unread);
	}

	/** @return string The class that validates in the browser, which reads no picture. */
	protected function getClientClassName()
	{
		return 'Prado.WebUI.TFileValidator';
	}

	/**
	 * Checks that a file reads as a picture of the size asked for, and holds none of the
	 * refused data.
	 * @param TFileUploadItem $file The uploaded file.
	 * @return bool Whether it does.
	 */
	protected function validateImage($file)
	{
		try {
			return parent::validateImage($file) && ($this->getRefusedData() === 0 || $this->holdsNoneRefused());
		} catch (\Throwable $e) {
			// Whatever went wrong, the file is not known to be one to accept.
			Prado::warning('An uploaded file could not be validated: ' . $e->getMessage(), static::class);
			return false;
		} finally {
			$this->_image = null;
		}
	}

	/**
	 * Tells whether the picture holds none of the refused data, nor any it cannot be told of.
	 * @return bool Whether it holds none.
	 */
	private function holdsNoneRefused(): bool
	{
		// What a scrub would remove is what the picture holds; the file is not touched.
		$unread = $this->getRefusedUnread();
		return $this->_image?->clearPrivateData($this->getRefusedData()) === 0
			&& ($unread === 0 || $this->_image->getUnreadData($unread) === []);
	}

	/**
	 * Reads the dimensions of a picture.
	 * @param TFileUploadItem $file The uploaded file.
	 * @return ?array{int, int} The width and height, zero where the file states none, or null
	 *   when it has no local file.
	 */
	protected function getImageSize($file)
	{
		$path = $file->getLocalName();
		if ($path === '' || !is_file($path)) {
			return null;
		}
		$this->_image = static::ImageClass::fromFile($path);
		return [(int) $this->_image->getWidth(), (int) $this->_image->getHeight()];
	}
}
