<?php

use Belisoful\Image\BMFFFile;
use Belisoful\Image\ImageFile;
use Belisoful\Image\JPEGImage;
use Belisoful\Image\Meta\EXIF;
use Belisoful\Image\PrivacyCategory;
use PHPUnit\Framework\TestCase;
use Prado\Exceptions\TInvalidDataTypeException;
use Prado\Exceptions\TInvalidDataValueException;
use Prado\IO\Image\TImageContentValidator;
use Prado\IO\Image\TImageScrubParameter;
use Prado\IO\Image\TImageUploadScrub;
use Prado\TComponent;
use Prado\Web\UI\TPage;
use Prado\Web\UI\WebControls\TFileUpload;
use Prado\Web\UI\WebControls\TFileUploadItem;

/**
 * The scrub and the validator of uploaded pictures.  Whether PHP still takes a scrubbed file
 * for an upload needs a web server, and is tested in {@see TImageUploadServerTest}.
 */
class TImageUploadTest extends TestCase
{
	/** @var string[] The files a test made. */
	private array $_files = [];

	protected function tearDown(): void
	{
		$_FILES = [];
		array_map(unlink(...), array_filter($this->_files, is_file(...)));
	}

	private function path(string $bytes): string
	{
		$path = $this->_files[] = (string) tempnam(sys_get_temp_dir(), 'upl');
		file_put_contents($path, $bytes);
		return $path;
	}

	private static function jpeg(string $artist = 'SECRET'): string
	{
		$image = JPEGImage::fromString("\xFF\xD8\xFF\xC0" . pack('nCnnC', 11, 8, 3, 5, 1) . "\x01\x11\x00\xFF\xDA\x00\x08\x01\x01\x00\x00\x3F\x00\x55\xFF\xD9");
		$exif = new EXIF();
		$exif->setValueByName('Artist', $artist);
		$image->setEXIF($exif);
		return $image->toBinary();
	}

	/** Has a control receive files, as the page does with what was posted. */
	private function post(TFileUpload $upload, string ...$contents): array
	{
		$_FILES['u'] = ['name' => [], 'size' => [], 'type' => [], 'error' => [], 'tmp_name' => []];
		foreach ($contents as $bytes) {
			$_FILES['u']['name'][] = 'photo.jpg';
			$_FILES['u']['size'][] = strlen($bytes);
			$_FILES['u']['type'][] = 'image/jpeg';
			$_FILES['u']['error'][] = UPLOAD_ERR_OK;
			$_FILES['u']['tmp_name'][] = $this->path($bytes);
		}
		$upload->loadPostData('u', null);
		return $upload->getFiles();
	}

	private static function page(TFileUpload $upload): TPage
	{
		$page = (new ReflectionClass(TPage::class))->newInstanceWithoutConstructor();
		$upload->setPage($page);
		return $page;
	}

	public function testTheFilesAreCleanAheadOfThePagesOwnPreLoadHandlers(): void
	{
		$upload = new TFileUpload();
		$page = self::page($upload);
		$seen = null;
		$page->attachEventHandler('OnPreLoad', function () use ($upload, &$seen) {
			$seen = file_get_contents($upload->getFiles()[0]->getLocalName());
		}, 0);
		$reports = [];
		$upload->attachBehavior('scrub', new TImageUploadScrub());
		$upload->attachEventHandler('OnImageScrub', function ($sender, $param) use (&$reports) {
			$reports[] = [$sender, $param];
		});
		[$file] = $this->post($upload, self::jpeg());
		$page->onPreLoad(null);
		self::assertStringNotContainsString('SECRET', (string) $seen);
		self::assertSame([5, UPLOAD_ERR_OK], [ImageFile::fromString((string) $seen)->getWidth(), $file->getErrorCode()]);
		$upload->onFileUpload(null);
		self::assertCount(1, $reports, 'each file is gone through once');
		[$sender, $param] = $reports[0];
		self::assertInstanceOf(TImageScrubParameter::class, $param);
		self::assertSame([$upload, $file, 1, [], false], [$sender, $param->getFile(), $param->getCount(), $param->getUnread(), $param->getIsRejected()]);
	}

	public function testEveryFileIsCleanBeforeThePageIsToldOfOne(): void
	{
		$upload = new TFileUpload();
		$upload->attachBehavior('scrub', new TImageUploadScrub());
		$seen = [];
		$upload->attachEventHandler('OnImageScrub', function ($sender) use (&$seen) {
			foreach ($sender->getFiles() as $file) {
				$seen[] = str_contains((string) file_get_contents($file->getLocalName()), 'SECRET');
			}
		});
		$this->post($upload, self::jpeg(), self::jpeg());
		$upload->onFileUpload(null);
		self::assertSame([false, false, false, false], $seen);
	}

	public function testAControlThatHasItsFilesAlreadyIsCleanedAtOnce(): void
	{
		// An active upload hands its files to the next request ahead of any event a page
		// that attached the behavior late could still clean them in.
		$upload = new TFileUpload();
		$files = $this->post($upload, self::jpeg(), '%PDF-1.4');
		$scrub = new TImageUploadScrub();
		$scrub->setKeepOtherFiles(true);
		$told = [];
		$scrub->attachEventHandler('OnImageScrub', function ($sender, $param) use (&$told) {
			$told[] = [$sender::class, $param->getCount(), $param->getIsKept()];
		});
		$upload->attachBehavior('scrub', $scrub);
		self::assertStringNotContainsString('SECRET', (string) file_get_contents($files[0]->getLocalName()));
		self::assertSame([[TFileUpload::class, 1, false], [TFileUpload::class, 0, true]], $told);
	}

	public function testThePageIsFoundWhenTheControlIsInitialized(): void
	{
		$upload = new TFileUpload();
		$upload->attachBehavior('scrub', $scrub = new TImageUploadScrub());
		$page = self::page($upload);
		self::assertFalse($page->hasEventHandler('OnPreLoad'));
		$upload->raiseEvent('OnInit', $upload, null);
		self::assertTrue($page->hasEventHandler('OnPreLoad'));
		$copy = clone $scrub;
		self::assertNull($copy->getOwner());
		$upload->detachBehavior('scrub');
		self::assertFalse($page->hasEventHandler('OnPreLoad'));
	}

	public function testAControlMadeLateIsCleanAheadOfEveryUploadHandler(): void
	{
		$upload = new TFileUpload();
		$seen = null;
		$upload->attachEventHandler('OnFileUpload', function ($sender) use (&$seen) {
			$seen = file_get_contents($sender->getFiles()[0]->getLocalName());
		}, -100000);
		$upload->attachBehavior('scrub', new TImageUploadScrub());
		$this->post($upload, self::jpeg());
		$upload->onFileUpload(null);
		self::assertStringNotContainsString('SECRET', (string) $seen);
		self::assertNotNull(ImageFile::fromString((string) $seen)->getWidth());
	}

	public function testAPhonesPictureAndAMovieAreCleanedAndKept(): void
	{
		$packet = '<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#"><rdf:Description rdf:about="" xmlns:photoshop="http://ns.adobe.com/photoshop/1.0/" photoshop:City="SECRET"/></rdf:RDF></x:xmpmeta>';
		$heic = BMFFFile::fromString(ContainerFixtures::heif());
		$heic->setXmpText($packet);
		$track = ContainerFixtures::track(1, 'vide', ContainerFixtures::sampleEntry('avc1', str_repeat("\0", 70)));
		$movie = BMFFFile::fromString(ContainerFixtures::box('ftyp', 'isom' . pack('N', 0) . 'isommp41') . ContainerFixtures::box('moov', ContainerFixtures::fullBox('mvhd', str_repeat("\0", 96))
			. substr_replace($track, pack('NN', 640 << 16, 360 << 16), (int) strpos($track, 'tkhd') + 80, 8)));
		$movie->setXmpText($packet);
		$upload = new TFileUpload();
		$upload->attachBehavior('scrub', new TImageUploadScrub());
		$files = $this->post($upload, $heic->toBinary(), $movie->toBinary());
		self::assertStringContainsString('SECRET', $heic->toBinary() . $movie->toBinary());
		$upload->onFileUpload(null);
		$seen = [];
		foreach ($files as $file) {
			$bytes = (string) file_get_contents($file->getLocalName());
			$image = ImageFile::fromString($bytes);
			$seen[] = [$file->getErrorCode(), $image->getWidth(), $image->getHeight(), str_contains($bytes, 'SECRET')];
		}
		self::assertSame([[UPLOAD_ERR_OK, 6, 4, false], [UPLOAD_ERR_OK, 640, 360, false]], $seen);
	}

	public function testWhateverIsNotKnownToBeCleanIsRejected(): void
	{
		$damaged = "\x89PNG\r\n\x1a\n" . pack('N', 0xFFFFFFF) . 'IHDR';
		foreach ([false, true] as $keep) {
			$upload = new TFileUpload();
			$upload->attachBehavior('scrub', $scrub = new TImageUploadScrub());
			$scrub->setKeepOtherFiles($keep ? 'true' : 'false');
			$reasons = $kept = [];
			$upload->attachEventHandler('OnImageScrub', function ($sender, $param) use (&$reasons, &$kept) {
				$reasons[] = $param->getError()?->getMessage();
				$kept[] = $param->getIsKept();
			});
			$files = $this->post($upload, "\xFF\xD8 is no picture", $damaged, '%PDF-1.4 SECRET', '');
			$upload->onFileUpload(null);
			$rejected = [UPLOAD_ERR_EXTENSION, '', false];
			$found = array_map(static fn (TFileUploadItem $file): array => [$file->getErrorCode(), $file->getLocalName(), $file->getHasFile()], $files);
			self::assertSame([$rejected, $rejected], array_slice($found, 0, 2));
			if ($keep) {
				self::assertSame([UPLOAD_ERR_OK, UPLOAD_ERR_OK], [$files[2]->getErrorCode(), $files[3]->getErrorCode()]);
				self::assertStringEqualsFile($files[2]->getLocalName(), '%PDF-1.4 SECRET');
			} else {
				self::assertSame([$rejected, $rejected], array_slice($found, 2));
			}
			self::assertSame([false, false, $keep, $keep], $kept, 'the page is told of a file that is kept as well');
			self::assertSame([$keep, $keep], [$reasons[2] === null, $reasons[3] === null]);
			self::assertSame('The picture states no width or height.', $reasons[0]);
		}
	}

	public function testTheReasonOfARejectionHoldsNothingOfTheFile(): void
	{
		// Each trace held the arguments of the calls, the bytes of the file among them: a few
		// large files that do not read, and the request ran out of memory.
		$arguments = ini_set('zend.exception_ignore_args', '0');
		$upload = new TFileUpload();
		$errors = [];
		$upload->attachBehavior('scrub', new class () extends TImageUploadScrub {
			public const ImageClass = TImageUploadTestImage::class;
		});
		$upload->attachEventHandler('OnImageScrub', function ($sender, $param) use (&$errors) {
			$errors[] = $param->getError();
		});
		try {
			$this->post($upload, 'GIF89a SECRET', 'an Error SECRET');
			$upload->onFileUpload(null);
		} finally {
			ini_set('zend.exception_ignore_args', (string) $arguments);
		}
		self::assertSame([\DomainException::class, \TypeError::class], array_map(get_class(...), $errors));
		foreach ($errors as $error) {
			for ($calls = 0; $error !== null; $error = $error->getPrevious()) {
				self::assertSame([], array_filter($error->getTrace(), static fn (array $call): bool => isset($call['args'])));
				$calls += count($error->getTrace());
			}
			self::assertGreaterThan(0, $calls);
		}
	}

	public function testAFileThatCannotBeWrittenBackIsRejected(): void
	{
		$upload = new TFileUpload();
		$upload->attachBehavior('scrub', new TImageUploadScrub());
		[$file] = $this->post($upload, self::jpeg());
		chmod($file->getLocalName(), 0o400);
		$upload->onFileUpload(null);
		self::assertSame(UPLOAD_ERR_EXTENSION, $file->getErrorCode());
	}

	public function testOnlyTheCategoriesAskedForAreRemovedAndTheRestIsReported(): void
	{
		$upload = new TFileUpload();
		$upload->attachBehavior('scrub', $scrub = new TImageUploadScrub());
		self::assertSame(PrivacyCategory::All, $scrub->getCategories());
		$scrub->Categories = 'Location';
		$param = null;
		$upload->OnImageScrub[] = function ($sender, $given) use (&$param) {
			$param = $given;
		};
		[$file] = $this->post($upload, self::jpeg() . 'after the picture');
		$upload->onFileUpload(null);
		self::assertStringContainsString('SECRET', (string) file_get_contents($file->getLocalName()));
		self::assertSame([PrivacyCategory::Location, 0, 1], [$param->getCategories(), $param->getCount(), count($param->getUnread())]);
	}

	public function testAFailedUploadAndADisabledScrubAreLeftAlone(): void
	{
		$upload = new TFileUpload();
		$upload->attachBehavior('scrub', $scrub = new TImageUploadScrub());
		$files = $this->post($upload, self::jpeg(), self::jpeg());
		$files[0]->setErrorCode(UPLOAD_ERR_PARTIAL);
		$scrub->setEnabled(false);
		$upload->onFileUpload(null);
		$scrub->scrubUploads();
		self::assertStringContainsString('SECRET', (string) file_get_contents($files[1]->getLocalName()));
		$scrub->setEnabled(true);
		$upload->onFileUpload(null);
		self::assertStringNotContainsString('SECRET', (string) file_get_contents($files[1]->getLocalName()));
		self::assertStringContainsString('SECRET', (string) file_get_contents($files[0]->getLocalName()));
		self::assertFalse($scrub->getKeepOtherFiles());
		(new TImageUploadScrub())->scrubUploads();   // on no control, there is nothing to do
	}

	public function testItIsABehaviorOfAFileUploadAlone(): void
	{
		$this->expectException(TInvalidDataTypeException::class);
		(new TComponent())->attachBehavior('scrub', new TImageUploadScrub());
	}

	public function testItIsSerializedWithoutWhatBelongsToTheRequest(): void
	{
		$upload = new TFileUpload();
		self::page($upload);
		$upload->attachBehavior('scrub', $scrub = new TImageUploadScrub());
		$scrub->setCategories('Author');
		$this->post($upload, self::jpeg());
		$scrub->scrubUploads();
		$properties = $scrub->__sleep();
		self::assertSame([], array_filter($properties, static fn (string $name): bool => str_ends_with($name, "\0_page") || str_ends_with($name, "\0_done")));
	}

	private function validates(TImageContentValidator $validator, string $bytes): bool
	{
		$path = $bytes === '' ? '' : $this->path($bytes);
		$valid = (new ReflectionMethod($validator, 'validateImage'))->invoke($validator, new TFileUploadItem('a.jpg', strlen($bytes), 'image/jpeg', UPLOAD_ERR_OK, $path));
		self::assertTrue($bytes === '' || file_get_contents($path) === $bytes, 'a file that is validated is not changed');
		return $valid;
	}

	public function testTheValidatorReadsThePicture(): void
	{
		$validator = new TImageContentValidator();
		self::assertTrue($this->validates($validator, self::jpeg()));
		self::assertTrue($this->validates($validator, ContainerFixtures::jxl()), 'a format a browser may not show');
		self::assertTrue($this->validates($validator, ContainerFixtures::heif()), 'the picture of a phone');
		self::assertFalse($this->validates($validator, "\xFF\xD8 is no picture"));
		self::assertFalse($this->validates($validator, 'no picture'));
		self::assertFalse($this->validates($validator, ''));
		$validator->setMaxImageWidth(4);
		self::assertFalse($this->validates($validator, self::jpeg()));
		self::assertSame('Prado.WebUI.TFileValidator', (new ReflectionMethod($validator, 'getClientClassName'))->invoke($validator));
	}

	public function testTheValidatorRefusesTheDataChosen(): void
	{
		$validator = new TImageContentValidator();
		self::assertSame(0, $validator->getRefusedData());
		$validator->RefusedData = 'Location';
		self::assertTrue($this->validates($validator, self::jpeg()));
		$validator->RefusedData = 'Location, Author';
		self::assertFalse($this->validates($validator, self::jpeg()));
	}

	public function testTheValidatorRefusesWhatItCannotTellTheDataOf(): void
	{
		// A position in the movie after the picture, or in a packet that does not parse, was
		// accepted by a validator told to refuse one.
		$unparsed = JPEGImage::fromString(self::jpeg());
		$unparsed->setXmpText('<x:xmpmeta>&nbsp; exif:GPSLatitude');
		$files = [self::jpeg(), self::jpeg() . 'after the picture', $unparsed->toBinary()];
		$validator = new TImageContentValidator();
		$check = fn (): array => array_map(fn (string $bytes): bool => $this->validates($validator, $bytes), $files);
		self::assertSame(PrivacyCategory::Unread, $validator->getRefusedUnread());
		self::assertSame([true, true, true], $check(), 'nothing is refused unless asked');
		$validator->RefusedData = 'Location';
		$seen = [];
		foreach ([null, 'None', 'TrailingData', 'UnreadCarrier, UnknownBlock', 'All'] as $kinds) {
			if ($kinds !== null) {
				$validator->RefusedUnread = $kinds;
			}
			$seen[] = [$validator->getRefusedUnread() & PrivacyCategory::Unread, ...$check()];
		}
		self::assertSame([
			[PrivacyCategory::Unread, true, false, false],
			[0, true, true, true],
			[PrivacyCategory::TrailingData, true, false, true],
			[PrivacyCategory::UnreadCarrier | PrivacyCategory::UnknownBlock, true, true, false],
			[PrivacyCategory::Unread, true, false, false],
		], $seen);
		try {
			$validator->setRefusedUnread('Location');
			self::fail('It was taken, and would refuse nothing.');
		} catch (TInvalidDataValueException $e) {
			self::assertStringContainsString("does not take 'Location'", $e->getMessage());
		}
	}

	public function testAnErrorOfTheReadingIsAFileThatIsNotValid(): void
	{
		$validator = new class () extends TImageContentValidator {
			protected function getImageSize($file)
			{
				throw new \TypeError('of a kind nobody expects');
			}
		};
		self::assertFalse($this->validates($validator, self::jpeg()));
	}
}

/** An image that refuses its file with the bytes in hand. */
abstract class TImageUploadTestImage extends ImageFile
{
	public static function fromFile(string $path): self
	{
		return self::refuse((string) file_get_contents($path));
	}

	private static function refuse(string $bytes): self
	{
		if (str_starts_with($bytes, 'an Error')) {
			throw new \TypeError('of a kind nobody expects');
		}
		try {
			throw new \UnexpectedValueException('inner');
		} catch (\Exception $e) {
			throw new \DomainException('outer', 0, $e);
		}
	}
}
