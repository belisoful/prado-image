<?php

/**
 * TImageScrubParameter class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-image
 * @license https://github.com/belisoful/prado-image/blob/master/LICENSE
 */

namespace Prado\IO\Image;

use Prado\TEventParameter;
use Prado\Web\UI\WebControls\TFileUploadItem;

/**
 * TImageScrubParameter class.
 *
 * What a scrub was asked for and what it did: the parameter of
 * {@see TImageDocument::onBeforeScrub()}, {@see TImageDocument::onScrub()} and
 * {@see TImageUploadScrub::onImageScrub()}.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 */
class TImageScrubParameter extends TEventParameter
{
	/** @var int The categories asked for. */
	private int $_categories;

	/** @var int How much was removed. */
	private int $_count;

	/** @var array<string, string> What is left unread, by name. */
	private array $_unread;

	/** @var ?TFileUploadItem The uploaded file. */
	private ?TFileUploadItem $_file;

	/** @var ?\Throwable Why the uploaded file was rejected. */
	private ?\Throwable $_error;

	/** @var bool Whether the uploaded file was kept as it is. */
	private bool $_isKept;

	/**
	 * Constructor.
	 * @param int $categories The {@see \Belisoful\Image\PrivacyCategory} flags asked for.
	 * @param int $count How many fields, records and blocks were removed.
	 * @param array<string, string> $unread What the file still holds that was not read.
	 * @param ?TFileUploadItem $file The uploaded file, for an upload.
	 * @param ?\Throwable $error Why the uploaded file was rejected, or null.
	 * @param bool $isKept Whether the uploaded file was kept as it is, being no picture.
	 */
	public function __construct(int $categories, int $count = 0, array $unread = [], ?TFileUploadItem $file = null, ?\Throwable $error = null, bool $isKept = false)
	{
		$this->_categories = $categories;
		$this->_count = $count;
		$this->_unread = $unread;
		$this->_file = $file;
		$this->_error = $error;
		$this->_isKept = $isKept;
		parent::__construct();
	}

	/** @return int The {@see \Belisoful\Image\PrivacyCategory} flags asked for. */
	public function getCategories(): int
	{
		return $this->_categories;
	}

	/** @return int How many fields, records and blocks were removed. */
	public function getCount(): int
	{
		return $this->_count;
	}

	/**
	 * Returns what the file still holds that php-image does not read and was not asked to
	 * remove, which may identify someone.
	 * @return array<string, string> What it is and how much, by name; empty for nothing.
	 */
	public function getUnread(): array
	{
		return $this->_unread;
	}

	/** @return ?TFileUploadItem The uploaded file, or null where the scrub is of no upload. */
	public function getFile(): ?TFileUploadItem
	{
		return $this->_file;
	}

	/** @return bool Whether the uploaded file was rejected. */
	public function getIsRejected(): bool
	{
		return $this->_error !== null;
	}

	/**
	 * Tells whether the uploaded file was kept as it is, in no format php-image reads.
	 * Nothing was removed from it, and what it holds is not known: a movie or a picture in a
	 * form php-image does not open is such a file as much as a PDF is.
	 * @return bool Whether it was.
	 */
	public function getIsKept(): bool
	{
		return $this->_isKept;
	}

	/**
	 * Returns why the uploaded file was rejected.  The trace of the exception names the calls
	 * it came through and not what they were given, which holds the content of the file.
	 * @return ?\Throwable The exception, or null when the file was not rejected.
	 */
	public function getError(): ?\Throwable
	{
		return $this->_error;
	}
}
