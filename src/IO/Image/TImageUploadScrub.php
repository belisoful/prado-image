<?php

/**
 * TImageUploadScrub class file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-image
 * @license https://github.com/belisoful/prado-image/blob/master/LICENSE
 */

namespace Prado\IO\Image;

use Belisoful\Image\ImageFile;
use Belisoful\Image\PrivacyCategory;
use Prado\Exceptions\TInvalidDataTypeException;
use Prado\Exceptions\TInvalidDataValueException;
use Prado\Prado;
use Prado\TPropertyValue;
use Prado\Util\TBehavior;
use Prado\Util\TCallChain;
use Prado\Web\UI\TPage;
use Prado\Web\UI\WebControls\TFileUpload;
use Prado\Web\UI\WebControls\TFileUploadItem;

/**
 * TImageUploadScrub class.
 *
 * Scrubs each picture a {@see TFileUpload} receives, where it lies, before the page works
 * with it:
 *
 * ```php
 * $this->Upload->attachBehavior('scrub', new TImageUploadScrub());
 * ```
 *
 * Attach it no later than the page's `OnInit`.  The files are then clean ahead of the page's
 * `OnPreLoad` handlers, its `OnLoad`, validation and `OnFileUpload`.  Attached to a control
 * that has its files already, it cleans them at once: set its properties and attach the
 * handlers of `OnImageScrub` to it first.
 *
 * **It fails closed.**  A picture that does not read, states no width or height, or cannot be
 * cleaned or written back is rejected, and so is a file that is no picture, unless
 * {@see setKeepOtherFiles() KeepOtherFiles} says otherwise.  A rejected file has the error
 * `UPLOAD_ERR_EXTENSION` and no local name: `HasFile` is false and `saveAs()` saves nothing.
 *
 * A {@see \Prado\Web\UI\ActiveControls\TActiveFileUpload} takes its files in one request and
 * raises `OnFileUpload` in the next, and `OnImageScrub` is raised in both.  The first says what
 * was removed.  The second finds the clean file and says that nothing was, and says nothing of
 * a file that was rejected.
 *
 * The control goes on stating the size the client sent, since PRADO has no way to change it.
 * The size of the clean file is that of its local file.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 */
class TImageUploadScrub extends TBehavior
{
	/** The class that opens a file; a subclass may name its own. */
	public const ImageClass = ImageFile::class;

	/** The class of the event parameter; a subclass may name its own. */
	public const ScrubParameterClass = TImageScrubParameter::class;

	/** The priority of the scrub among the handlers of the page's `OnPreLoad`: ahead of them. */
	public const PreLoadPriority = -1000;

	/** How much of a file is read to tell a picture from another file. */
	protected const HeadLength = 32;

	/** @var int The categories removed. */
	private int $_categories = PrivacyCategory::All;

	/** @var bool Whether a file that is no picture is kept as it is. */
	private bool $_keepOtherFiles = false;

	/** @var ?TPage The page whose `OnPreLoad` is listened to. */
	private ?TPage $_page = null;

	/** @var ?\WeakMap<TFileUploadItem, string> The files gone through, each with its local name. */
	private ?\WeakMap $_done = null;

	/**
	 * A copy listens to no page and has gone through nothing.
	 */
	public function __clone()
	{
		$this->_page = null;
		$this->_done = null;
		parent::__clone();
	}

	/** @return array<string, string> The page is known once the control is initialized. */
	public function events()
	{
		return ['OnInit' => 'listenToPage'];
	}

	/**
	 * Attaches the behavior, and listens to the page where the control is on one already.
	 * @param \Prado\TComponent $owner The file upload.
	 * @throws TInvalidDataTypeException When it is no {@see TFileUpload}.
	 */
	public function attach($owner)
	{
		if (!$owner instanceof TFileUpload) {
			throw new TInvalidDataTypeException('imageuploadscrub_owner_invalid', get_debug_type($owner));
		}
		parent::attach($owner);
		$this->listenToPage();
		$this->scrubUploads();   // the files there are already, which nothing may clean later
	}

	/**
	 * Detaches the behavior from the control and the page.
	 * @param \Prado\TComponent $owner The file upload.
	 */
	public function detach($owner)
	{
		$this->_page?->detachEventHandler('OnPreLoad', [$this, 'scrubUploads']);
		$this->_page = null;
		parent::detach($owner);
	}

	/**
	 * Has the files scrubbed when the page has loaded what was posted, ahead of what else
	 * listens there.
	 */
	public function listenToPage(): void
	{
		if ($this->_page === null && ($page = $this->getOwner()?->getPage()) !== null) {
			$page->attachEventHandler('OnPreLoad', [$this, 'scrubUploads'], static::PreLoadPriority);
			$this->_page = $page;
		}
	}

	/**
	 * Scrubs the files ahead of every handler of `OnFileUpload`, whatever its priority.
	 * @param string $name The event about to be raised, in lower case.
	 * @param mixed $sender Its sender.
	 * @param mixed $param Its parameter.
	 * @param mixed $responsetype How its results are gathered.
	 * @param mixed $postfunction What is called after each handler.
	 * @param TCallChain $chain The behaviors after this one.
	 * @return string The event to raise.
	 */
	public function dyPreRaiseEvent($name, $sender, $param, $responsetype, $postfunction, TCallChain $chain)
	{
		if ($name === 'onfileupload') {
			$this->scrubUploads();
		}
		return $chain->dyPreRaiseEvent($name, $sender, $param, $responsetype, $postfunction);
	}

	/** @return int The {@see PrivacyCategory} flags removed; all by default. */
	public function getCategories(): int
	{
		return $this->_categories;
	}

	/**
	 * Sets what is removed.  Fewer categories than all leave what php-image does not read,
	 * unless its flags are among them: {@see onImageScrub()} says what that is.
	 * @param int|string $value {@see PrivacyCategory} flags, or their names separated by
	 *   commas.
	 * @throws TInvalidDataValueException When a name is not a category's.
	 */
	public function setCategories(int|string $value): void
	{
		$this->_categories = TImageDocument::ensureCategories($value);
	}

	/** @return bool Whether a file that is no picture is kept as it is; false by default. */
	public function getKeepOtherFiles(): bool
	{
		return $this->_keepOtherFiles;
	}

	/**
	 * Sets whether a file in no format php-image reads, a PDF say, is kept as it is rather
	 * than rejected.  A picture that fails is rejected either way.  Kept too are the pictures
	 * and movies php-image does not know, with whatever private data they hold: a Photoshop
	 * document, a camera's raw file in a form of its own, a BigTIFF, or an old QuickTime movie
	 * with no `ftyp` box.  {@see TImageScrubParameter::getIsKept()} tells the page of each.
	 * @param mixed $value Whether it is.
	 */
	public function setKeepOtherFiles($value): void
	{
		$this->_keepOtherFiles = TPropertyValue::ensureBoolean($value);
	}

	/**
	 * Goes through the files of the control, each once, and then says what was done: a
	 * handler that is told of one file finds every other clean as well.
	 */
	public function scrubUploads(): void
	{
		$owner = $this->getOwner();
		if ($owner === null || !$this->getEnabled()) {
			return;
		}
		$this->_done ??= new \WeakMap();
		$params = [];
		foreach ($owner->getFiles() as $file) {
			// One given another local file since is another file.
			if ($file->getErrorCode() === UPLOAD_ERR_OK && ($this->_done[$file] ?? null) !== $file->getLocalName()) {
				$params[] = $this->scrubFile($file);
				$this->_done[$file] = $file->getLocalName();
			}
		}
		foreach ($params as $param) {
			$this->onImageScrub($param);
		}
	}

	/**
	 * Raises `OnImageScrub`, which the control has through this behavior, for each file that
	 * was scrubbed, rejected or kept as it is.
	 * @param TImageScrubParameter $param Holds the file, what was removed and left, and why
	 *   it was rejected.
	 */
	public function onImageScrub(TImageScrubParameter $param): void
	{
		$this->raiseEvent('OnImageScrub', $this->getOwner(), $param);
	}

	/**
	 * Scrubs one file where it lies, or rejects it.
	 * @param TFileUploadItem $file The file.
	 * @return TImageScrubParameter What was done.
	 */
	protected function scrubFile(TFileUploadItem $file): TImageScrubParameter
	{
		$path = $file->getLocalName();
		try {
			if ($this->_keepOtherFiles && !static::isImage((string) file_get_contents($path, false, null, 0, static::HeadLength))) {
				return new (static::ScrubParameterClass)($this->_categories, 0, [], $file, null, true);
			}
			$image = static::ImageClass::fromFile($path);
			if (!$image->getWidth() || !$image->getHeight()) {
				throw new TInvalidDataValueException('imageuploadscrub_dimensions_required');
			}
			$count = $image->clearPrivateData($this->_categories);
			$unread = $image->getUnreadData();
			$image->save($path);
			return new (static::ScrubParameterClass)($this->_categories, $count, $unread, $file);
		} catch (\Throwable $e) {
			// Whatever went wrong, the file is not known to be clean.
			$file->setErrorCode(UPLOAD_ERR_EXTENSION);
			$file->setLocalName('');
			Prado::warning('An uploaded file was rejected: ' . $e->getMessage(), static::class);
			return new (static::ScrubParameterClass)($this->_categories, 0, [], $file, self::withoutArguments($e));
		}
	}

	/**
	 * Takes what the calls were given out of the trace of an exception, and of those before
	 * it.  The bytes of the rejected file are among it, so every exception kept until the
	 * page is told would hold a file, and one that is logged could print it.
	 * @param \Throwable $error The exception.
	 * @return \Throwable The same exception.
	 */
	private static function withoutArguments(\Throwable $error): \Throwable
	{
		for ($each = $error; $each !== null; $each = $each->getPrevious()) {
			$trace = new \ReflectionProperty($each instanceof \Error ? \Error::class : \Exception::class, 'trace');
			$trace->setValue($each, array_map(static fn (array $call): array => array_diff_key($call, ['args' => true]), $each->getTrace()));
		}
		return $error;
	}

	/**
	 * Tells a picture from another file by how it begins.  One that only begins as a picture
	 * is taken for one, so that it is read and not kept unread.
	 * @param string $head The first {@see HeadLength} bytes.
	 * @return bool Whether php-image would read it.
	 */
	protected static function isImage(string $head): bool
	{
		$image = static::ImageClass;
		return $image::JpegClass::isJPEG($head) || $image::PngClass::isPNG($head) || $image::GifClass::isGIF($head)
			|| $image::WebPClass::isWebP($head) || $image::AviClass::isAVI($head) || $image::JxlClass::isJXL($head)
			|| substr($head, 4, 4) === 'ftyp' || $image::TiffClass::isTIFF($head);
	}

	/**
	 * Leaves out of a serialized behavior what belongs to the request.
	 * @param array $exprops The properties left out, by reference.
	 */
	protected function _getZappableSleepProps(&$exprops)
	{
		parent::_getZappableSleepProps($exprops);
		$exprops[] = "\0" . __CLASS__ . "\0_page";
		$exprops[] = "\0" . __CLASS__ . "\0_done";
	}
}
