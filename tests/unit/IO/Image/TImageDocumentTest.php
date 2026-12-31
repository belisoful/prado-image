<?php

use Belisoful\Image\JPEGImage;
use Belisoful\Image\Meta\EXIF;
use Belisoful\Image\Meta\IPTC;
use Belisoful\Image\Meta\IPTCTags;
use Belisoful\Image\PrivacyCategory;
use PHPUnit\Framework\TestCase;
use Prado\Exceptions\TInvalidDataTypeException;
use Prado\Exceptions\TInvalidDataValueException;
use Prado\Exceptions\TInvalidOperationException;
use Prado\IO\Image\TImageDocument;
use Prado\IO\TStream;

class TImageDocumentTest extends TestCase
{
	/** @var string[] The files a test made. */
	private array $_files = [];

	protected function tearDown(): void
	{
		array_map(unlink(...), array_filter($this->_files, is_file(...)));
	}

	private function path(string $bytes = ''): string
	{
		$path = $this->_files[] = (string) tempnam(sys_get_temp_dir(), 'doc');
		file_put_contents($path, $bytes);
		return $path;
	}

	private static function jpeg(?string $artist = null): string
	{
		$bytes = "\xFF\xD8\xFF\xC0" . pack('nCnnC', 11, 8, 3, 5, 1) . "\x01\x11\x00\xFF\xDA\x00\x08\x01\x01\x00\x00\x3F\x00\x55\xFF\xD9";
		if ($artist !== null) {
			$image = JPEGImage::fromString($bytes);
			$exif = new EXIF();
			$exif->setValueByName('Artist', $artist);
			$image->setEXIF($exif);
			$bytes = $image->toBinary();
		}
		return $bytes;
	}

	public function testItOpensAPathAStreamAndAString(): void
	{
		$path = $this->path(self::jpeg());
		$opened = [];
		$document = new TImageDocument();
		$document->attachEventHandler('OnOpen', function ($sender, $param) use (&$opened) {
			$opened[] = $param->getParameter() === $sender->getImage();
		});
		self::assertFalse($document->getHasImage());
		self::assertSame($path, $document->open($path)->getFileName());
		self::assertSame([5, 3], [$document->Width, $document->Height]);
		self::assertNull($document->openString(self::jpeg())->getFileName());
		self::assertSame(5, $document->openStream(TStream::fromString(self::jpeg()))->getWidth());
		self::assertTrue($document->getHasImage());
		self::assertSame([true, true, true], $opened);
	}

	public function testWithoutAnImageOrAPathItSaysSo(): void
	{
		$document = new TImageDocument();
		foreach ([fn () => $document->getWidth(), fn () => $document->openString(self::jpeg())->save()] as $call) {
			try {
				$call();
				self::fail('Nothing was thrown.');
			} catch (TInvalidOperationException $e) {
				self::assertStringStartsWith('The ', $e->getMessage());
			}
		}
		$document->setImage(null);
		self::assertFalse($document->getHasImage());
	}

	public function testAFileThatDoesNotReadLeavesTheDocumentAsItWas(): void
	{
		$document = (new TImageDocument())->openString(self::jpeg());
		$image = $document->getImage();
		try {
			$document->openString('no picture');
			self::fail('It was opened.');
		} catch (\UnexpectedValueException) {
			self::assertSame($image, $document->getImage());
		}
	}

	public function testEachTextIsWrittenToEveryPlaceTheFileHas(): void
	{
		TestExtensions::requireIconv();   // Windows' own fields are UTF-16
		$document = (new TImageDocument())->openString(self::jpeg('Old Name'));
		$image = $document->getImage();
		$iptc = new IPTC();
		$iptc[IPTCTags::ByLine] = 'Older Name';
		$image->setIPTC($iptc);
		$exif = $image->getEXIF();
		$exif->setValueByName('XPAuthor', 'Oldest Name');
		$exif->setValueByName('XPKeywords', 'old');
		$image->setEXIF($exif);
		self::assertSame('Older Name', $document->getCreator());

		$document->Title = 'Sunset';
		$document->Description = 'Über Bergen';
		$document->Creator = 'New Name';
		$document->Copyright = 'Mine';
		$document->Keywords = 'sea, sky,,';
		$image = JPEGImage::fromString($image->toBinary());
		[$xmp, $iptc, $exif] = [$image->getXMP(), $image->getIPTC(), $image->getEXIF()];
		self::assertSame(['Sunset', 'Über Bergen', ['New Name'], 'Mine', ['sea', 'sky']], [$xmp->getTitle(), $xmp->getDescription(), $xmp->getCreators(), $xmp->getRights(), $xmp->getKeywords()]);
		self::assertSame(['Sunset', 'Über Bergen', 'Mine'], [$iptc[IPTCTags::ObjectName], $iptc[IPTCTags::CaptionAbstract], $iptc[IPTCTags::CopyrightNotice]]);
		self::assertSame([['New Name'], ['sea', 'sky']], [(array) $iptc[IPTCTags::ByLine], (array) $iptc[IPTCTags::Keywords]]);
		self::assertSame(['Über Bergen', 'New Name', 'Mine'], array_map($exif->getValueByName(...), ['ImageDescription', 'Artist', 'Copyright', ]));
		self::assertSame(['New Name', 'sea;sky'], array_map($exif->getTextByName(...), ['XPAuthor', 'XPKeywords']));
		self::assertNull($exif->getValueByName('XPTitle'));
		self::assertStringNotContainsString('Old', $image->toBinary());

		$read = (new TImageDocument())->openString($image->toBinary());
		self::assertSame(['Sunset', 'Über Bergen', 'New Name', 'Mine', ['sea', 'sky']], [$read->Title, $read->Description, $read->Creator, $read->Copyright, $read->Keywords]);
		foreach (['Title', 'Description', 'Creator', 'Copyright'] as $name) {
			$read->$name = '';
			self::assertNull($read->$name, $name);
		}
		$read->setKeywords(null);
		self::assertSame([], $read->getKeywords());
		$left = $read->getImage()->toBinary();
		self::assertSame([], array_filter(['Sunset', 'Bergen', 'New Name', 'Mine', 'sky'], static fn (string $text): bool => str_contains($left, $text)));
	}

	public function testATextIsReadFromExifWhereNothingElseHasIt(): void
	{
		TestExtensions::requireIconv();   // Windows' own fields are UTF-16
		$document = (new TImageDocument())->openString(str_replace('AndrX', "Andr\xE9", self::jpeg('AndrX')));
		self::assertSame('André', $document->getCreator());
		self::assertNull($document->getTitle());
		$exif = $document->getImage()->getEXIF();
		$exif->setValueByName('XPKeywords', 'sea;sky');
		$document->getImage()->setEXIF($exif);
		self::assertSame(['sea', 'sky'], $document->getKeywords());
	}

	public function testAFormatWithOnlyAPacketTakesEveryText(): void
	{
		$document = (new TImageDocument())->openString("GIF89a\x02\x00\x01\x00\x00\x00\x00;");
		$document->setTitle(null);
		self::assertNull($document->getImage()->getXmpText());
		$document->setTitle('Sunset');
		$document->setKeywords(['a', ' ', 'b']);
		$read = (new TImageDocument())->openString($document->getImage()->toBinary());
		self::assertSame(['Sunset', ['a', 'b'], null], [$read->getTitle(), $read->getKeywords(), $read->getCreator()]);
	}

	public function testCategoriesAreReadByName(): void
	{
		self::assertSame(PrivacyCategory::All, TImageDocument::ensureCategories('All'));
		self::assertSame(PrivacyCategory::Location | PrivacyCategory::SerialNumber, TImageDocument::ensureCategories('location, SerialNumber'));
		self::assertSame(PrivacyCategory::Location | PrivacyCategory::Author, TImageDocument::ensureCategories('Location|Author'));
		self::assertSame([0, -1, 5, 6], array_map(TImageDocument::ensureCategories(...), ['None', '-1', '5', 6]));
		self::assertSame([~PrivacyCategory::Location, PHP_INT_MIN >> 49], array_map(TImageDocument::ensureCategories(...), [(string) ~PrivacyCategory::Location, PHP_INT_MIN >> 49]));
		foreach (['', 'Place', 'Location,', 1 << 14, (string) (1 << 30), -(1 << 30), '99999999999999999999'] as $value) {
			try {
				TImageDocument::ensureCategories($value);
				self::fail("'$value' was taken.");
			} catch (TInvalidDataValueException $e) {
				self::assertStringContainsString("PrivacyCategory's constants", $e->getMessage());
			}
		}
	}

	public function testASaveScrubsWhatAnyHandlerPutThere(): void
	{
		$events = [];
		$put = static function (TImageDocument $document, string $name): void {
			$exif = $document->getImage()->getEXIF() ?? new EXIF();
			$exif->setValueByName('Artist', $name);
			$document->getImage()->setEXIF($exif);
		};
		$path = $this->path(self::jpeg('SECRET-file'));
		$document = (new TImageDocument())->open($path);
		$document->ScrubOnSave = 'All';
		foreach (['OnBeforeSave', 'OnBeforeScrub', 'OnScrub'] as $event) {
			$document->attachEventHandler($event, function ($sender, $param) use ($event, $put, &$events) {
				$events[] = $event;
				$put($sender, 'SECRET-' . $event);
			});
		}
		$counts = [];
		$document->attachEventHandler('OnScrub', function ($sender, $param) use (&$counts) {
			$counts = [$param->getCategories(), $param->getCount(), $param->getUnread(), $param->getFile(), $param->getIsRejected(), $param->getError()];
		});
		$document->attachEventHandler('OnSave', function ($sender, $param) use (&$events, &$target) {
			$events[] = 'OnSave';
			$target = $param->getParameter();
		});
		$length = $document->save();
		clearstatcache();
		self::assertSame([filesize($path), $path], [$length, $target]);
		self::assertStringNotContainsString('SECRET', (string) file_get_contents($path));
		self::assertSame(['OnBeforeSave', 'OnBeforeScrub', 'OnScrub', 'OnSave'], $events);
		self::assertSame([PrivacyCategory::All, 1, [], null, false, null], $counts);

		$stream = TStream::fromTemp();
		$document->saveTo($stream);
		self::assertSame($stream, $target);
		$stream->rewind();
		self::assertStringNotContainsString('SECRET', $stream->getContents());
	}

	public function testNoListenerOfTheScrubPutsAnythingIntoTheFile(): void
	{
		// The image was scrubbed again only where a handler was still attached once the event
		// was over: one that had detached itself, and a subclass, were passed over.
		$once = new TImageDocument();
		$handler = static function (TImageDocument $sender) use (&$handler): void {
			$sender->detachEventHandler('OnScrub', $handler);
			$sender->setCreator('SECRET');
		};
		$once->attachEventHandler('OnScrub', $handler);
		$subclass = new class () extends TImageDocument {
			public function onScrub(\Prado\IO\Image\TImageScrubParameter $param): void
			{
				$this->setCreator('SECRET');
			}
		};
		foreach ([$once, $subclass] as $document) {
			$path = $this->path(self::jpeg('Name'));
			$document->open($path)->setScrubOnSave('Author');
			$document->save();
			self::assertStringNotContainsString('SECRET', (string) file_get_contents($path));
		}
	}

	public function testATextThatIsRefusedIsInNoPlace(): void
	{
		$document = (new TImageDocument())->openString(self::jpeg('Name'));
		$document->setDescription('Before');
		$iptc = new IPTC();
		$iptc[IPTCTags::CaptionAbstract] = 'Before';
		$document->getImage()->setIPTC($iptc);
		$before = $document->getImage()->toBinary();
		$tooLong = str_repeat('x', 70000);       // for the one segment an Exif block has
		foreach ([$tooLong => \RuntimeException::class, "\xFF" => \InvalidArgumentException::class] as $text => $class) {
			$thrown = null;
			try {
				$document->setDescription($text);
			} catch (\Exception $e) {
				$thrown = $e;
			}
			self::assertInstanceOf($class, $thrown);
			self::assertSame('Before', $document->getDescription());
			self::assertTrue($document->getImage()->toBinary() === $before);
		}
	}

	public function testAPacketThatDoesNotReadIsNotReplacedUnlessAsked(): void
	{
		$packet = '<?xml version="1.0" encoding="ISO-8859-15"?><x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#"><rdf:Description rdf:about="" xmlns:dc="http://purl.org/dc/elements/1.1/" dc:source="KEEP"/></rdf:RDF></x:xmpmeta>';
		$document = (new TImageDocument())->openString(self::jpeg('Name'));
		$document->getImage()->setXmpText($packet);
		$before = $document->getImage()->toBinary();
		self::assertFalse($document->getReplaceUnreadXmp());
		foreach (['Title' => 'New', 'Creator' => null, 'Keywords' => 'a, b'] as $name => $value) {
			try {
				$document->$name = $value;
				self::fail("$name was set.");
			} catch (TInvalidOperationException $e) {
				self::assertStringStartsWith("$name cannot be set: the file holds an XMP packet", $e->getMessage());
			}
			self::assertTrue($document->getImage()->toBinary() === $before);
		}
		$document->ReplaceUnreadXmp = 'true';
		$copy = clone $document;
		$document->setTitle('New');
		self::assertSame(['New', false], [$document->getTitle(), str_contains($document->getImage()->toBinary(), 'KEEP')]);
		$copy->setTitle(null);
		self::assertNull($copy->getImage()->getXmpText(), 'nothing is left of the packet, and none is made');
	}

	public function testAKeywordThatIsNoTextIsRefused(): void
	{
		$document = (new TImageDocument())->openString(self::jpeg());
		$document->setKeywords([2026, new class () {
			public function __toString(): string
			{
				return 'sea';
			}
		}]);
		self::assertSame(['2026', 'sea'], $document->getKeywords());
		foreach ([['a', ['b']], [new stdClass()], [null]] as $words) {
			try {
				$document->setKeywords($words);
				self::fail('They were taken.');
			} catch (TInvalidDataTypeException $e) {
				self::assertStringStartsWith('A keyword is a text', $e->getMessage());
			}
		}
		self::assertSame(['2026', 'sea'], $document->getKeywords());
	}

	public function testAFileIsSavedWhereItWasOpenedWhateverTheWorkingDirectoryIsSince(): void
	{
		$path = $this->path(self::jpeg('Name'));
		$directory = (string) getcwd();
		try {
			chdir(dirname($path));
			$document = (new TImageDocument())->open(basename($path));
			chdir('/');
			$document->setScrubOnSave('Author');
			$document->save();
		} finally {
			chdir($directory);
		}
		self::assertSame(realpath($path), realpath((string) $document->getFileName()));
		self::assertStringNotContainsString('Name', (string) file_get_contents($path));

		$whole = (new ReflectionMethod(TImageDocument::class, 'absolutePath'))->invoke(...);
		$paths = [['a.jpg', '/', '/'], ['a.jpg', '/dir', '/'], ['/a.jpg', '/dir', '/'], ['FILE:///a.jpg', '/dir', '/'], ['c:/a.jpg', '/dir', '/'], ['a.jpg', false, '/'],
			['a.jpg', 'C:\\dir', '\\'], ['c:\\a.jpg', 'C:\\dir', '\\'], ['\\\\host\\a.jpg', 'C:\\dir', '\\']];
		self::assertSame(
			['/a.jpg', '/dir/a.jpg', '/a.jpg', 'FILE:///a.jpg', '/dir/c:/a.jpg', 'a.jpg', 'C:\\dir\\a.jpg', 'c:\\a.jpg', '\\\\host\\a.jpg'],
			array_map(static fn (array $given): string => $whole(null, ...$given), $paths),
		);
	}

	public function testAHandlerThatThrowsStopsTheSave(): void
	{
		$path = $this->path($bytes = self::jpeg() . 'something after the picture');
		$document = (new TImageDocument())->open($path);
		$document->setScrubOnSave(PrivacyCategory::Author);
		$document->attachEventHandler('OnScrub', function ($sender, $param) {
			if ($param->getUnread() !== []) {
				throw new \DomainException('unread');
			}
		});
		try {
			$document->save();
			self::fail('It was saved.');
		} catch (\DomainException) {
			self::assertSame($bytes, file_get_contents($path));
		}
	}

	public function testNothingIsScrubbedUnlessAsked(): void
	{
		$path = $this->path();
		$document = (new TImageDocument())->openString($bytes = self::jpeg('Name'));
		self::assertSame(0, $document->getScrubOnSave());
		$document->save($path);
		self::assertSame($bytes, file_get_contents($path));
		self::assertSame(1, $document->scrub('Author'));
	}

	public function testACopyHasAnImageOfItsOwn(): void
	{
		$document = (new TImageDocument())->openString(self::jpeg());
		$copy = clone $document;
		$copy->setTitle('Copy');
		self::assertNull($document->getTitle());
		self::assertFalse((clone new TImageDocument())->getHasImage());
	}
}
