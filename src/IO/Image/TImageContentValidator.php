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
 * categories, where the user is to be asked for another file.  To clean the picture instead,
 * use {@see TImageUploadScrub}, after which this finds nothing to refuse.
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
			// What a scrub would remove is what the picture holds; the file is not touched.
			return parent::validateImage($file)
				&& (($refused = $this->getRefusedData()) === 0 || $this->_image?->clearPrivateData($refused) === 0);
		} catch (\Exception $e) {
			Prado::warning('An uploaded file could not be validated: ' . $e->getMessage(), static::class);
			return false;
		} finally {
			$this->_image = null;
		}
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
