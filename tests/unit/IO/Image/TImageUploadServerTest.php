<?php

use Belisoful\Image\JPEGImage;
use Belisoful\Image\Meta\EXIF;
use PHPUnit\Framework\TestCase;

/**
 * A page of PRADO's on PHP's own web server is sent files as a browser sends them, since only
 * a request that uploads a file shows whether PHP still takes it for an upload once it was
 * scrubbed where it lies.
 */
class TImageUploadServerTest extends TestCase
{
	/** The configuration, the page and its code, by path within the application. */
	private const Application = [
		'index.php' => <<<'PHP'
			<?php
			require getenv('PRADO_IMAGE_AUTOLOAD');
			Prado\Exceptions\TException::addMessageFile(getenv('PRADO_IMAGE_MESSAGES'));
			(new Prado\TApplication())->run();
			PHP,
		'protected/application.xml' => <<<'XML'
			<?xml version="1.0" encoding="utf-8"?>
			<application id="upload" mode="Debug">
				<modules>
					<module id="image" class="Prado\IO\Image\TImageModule" MemoryBudget="20M" MaxParts="777" />
				</modules>
				<services>
					<service id="page" class="Prado\Web\Services\TPageService" DefaultPage="Home" />
				</services>
			</application>
			XML,
		'protected/Pages/Home.page' => <<<'PAGE'
			<html><com:THead /><body><com:TForm>
			<com:TFileUpload ID="Upload" OnFileUpload="uploaded" />
			<com:Prado\IO\Image\TImageContentValidator ID="Check" ControlToValidate="Upload" ErrorMessage="No picture." MinImageWidth="5" />
			<com:TButton ID="Send" Text="Send" OnClick="send" />
			</com:TForm></body></html>
			PAGE,
		'protected/Pages/Home.php' => <<<'PHP'
			<?php
			class Home extends Prado\Web\UI\TPage
			{
				private array $_seen = [];

				private function look(string $where): void
				{
					$file = $this->Upload->getFiles()[0] ?? null;
					$path = (string) $file?->getLocalName();
					$this->_seen[$where] = $path !== '' && str_contains(file_get_contents($path), 'SECRET');
				}

				public function onInit($param)
				{
					parent::onInit($param);
					$this->Upload->attachBehavior('scrub', new Prado\IO\Image\TImageUploadScrub());
				}

				public function onLoad($param)
				{
					parent::onLoad($param);
					$this->look('OnLoad');
				}

				public function uploaded($sender, $param)
				{
					$this->look('OnFileUpload');
				}

				public function send($sender, $param)
				{
					$file = $this->Upload->getFiles()[0];
					$path = $file->getLocalName();
					$this->_seen += [
						'parts' => Belisoful\Image\ImageFile::getMaxParts(),
						'valid' => $this->getIsValid(),
						'error' => $file->getErrorCode(),
						'upload' => $path !== '' && is_uploaded_file($path),
						'copied' => $file->saveAs(__DIR__ . '/../runtime/copied', false),
						'moved' => $file->saveAs(__DIR__ . '/../runtime/moved'),
					];
					file_put_contents(__DIR__ . '/../runtime/seen.json', json_encode($this->_seen));
				}
			}
			PHP,
	];

	private static string $_root;

	private static string $_url;

	/** @var ?resource The server. */
	private static $_server;

	public static function setUpBeforeClass(): void
	{
		self::$_root = sys_get_temp_dir() . '/prado-image-' . bin2hex(random_bytes(6));
		foreach (['', '/protected', '/protected/Pages', '/protected/runtime', '/assets'] as $directory) {
			mkdir(self::$_root . $directory);
		}
		foreach (self::Application as $name => $contents) {
			file_put_contents(self::$_root . '/' . $name, $contents);
		}
		// The system names a free port, which is let go for the server to take.
		$socket = stream_socket_server('tcp://127.0.0.1:0');
		$address = stream_socket_get_name($socket, false);
		fclose($socket);
		self::$_url = 'http://' . $address . '/index.php';
		$library = dirname(__DIR__, 4);
		self::$_server = proc_open(
			[PHP_BINARY, '-d', 'xdebug.mode=off', '-S', $address, '-t', self::$_root],
			[['file', '/dev/null', 'r'], ['file', self::$_root . '/server.log', 'w'], ['file', self::$_root . '/server.log', 'a']],
			$pipes,
			null,
			['PRADO_IMAGE_AUTOLOAD' => $library . '/vendor/autoload.php', 'PRADO_IMAGE_MESSAGES' => $library . '/config/errorMessages.txt', 'XDEBUG_MODE' => 'off'] + getenv(),
		) ?: null;
		for ($tries = 0; $tries < 300 && ($open = @stream_socket_client('tcp://' . $address)) === false; $tries++) {
			usleep(100000);
		}
		if (is_resource($open ?? null)) {
			fclose($open);
		}
	}

	public static function tearDownAfterClass(): void
	{
		if (self::$_server !== null) {
			proc_terminate(self::$_server);
			proc_close(self::$_server);
			self::$_server = null;
		}
		$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::$_root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
		foreach ($files as $file) {
			$file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
		}
		rmdir(self::$_root);
	}

	/** Loads the page, posts its form back with a file, and answers what the page saw. */
	private function send(string $bytes): array
	{
		$runtime = self::$_root . '/protected/runtime/';
		array_map(unlink(...), array_filter([$runtime . 'seen.json', $runtime . 'copied', $runtime . 'moved'], is_file(...)));
		$answer = fopen(self::$_url, 'rb', false, stream_context_create(['http' => ['ignore_errors' => true]]));
		self::assertIsResource($answer);
		$form = (string) stream_get_contents($answer);
		$cookies = [];
		foreach (stream_get_meta_data($answer)['wrapper_data'] as $header) {
			if (preg_match('/^Set-Cookie: ([^;]+)/i', $header, $match) === 1) {
				$cookies[] = $match[1];
			}
		}
		preg_match_all('/<input[^>]+>/', $form, $inputs);
		$body = '';
		foreach ($inputs[0] as $input) {
			$attributes = [];
			preg_match_all('/([a-z]+)="([^"]*)"/', $input, $pairs, PREG_SET_ORDER);
			foreach ($pairs as [, $name, $value]) {
				$attributes[$name] = html_entity_decode($value);
			}
			$isFile = ($attributes['type'] ?? '') === 'file';
			$body .= "--limit\r\nContent-Disposition: form-data; name=\"" . ($attributes['name'] ?? '') . '"' . ($isFile ? "; filename=\"photo.jpg\"\r\nContent-Type: image/jpeg" : '')
				. "\r\n\r\n" . ($isFile ? $bytes : ($attributes['value'] ?? '')) . "\r\n";
		}
		$answer = file_get_contents(self::$_url, false, stream_context_create(['http' => [
			'method' => 'POST',
			'header' => ['Content-Type: multipart/form-data; boundary=limit', 'Cookie: ' . implode('; ', $cookies)],
			'content' => $body . "--limit--\r\n",
			'ignore_errors' => true,
		]]));
		self::assertFileExists($runtime . 'seen.json', strip_tags((string) $answer) . file_get_contents(self::$_root . '/server.log'));
		return json_decode((string) file_get_contents($runtime . 'seen.json'), true);
	}

	public function testAnUploadIsCleanWhereverThePageLooksAndIsStillAnUpload(): void
	{
		$image = JPEGImage::fromString("\xFF\xD8\xFF\xC0" . pack('nCnnC', 11, 8, 3, 5, 1) . "\x01\x11\x00\xFF\xDA\x00\x08\x01\x01\x00\x00\x3F\x00\x55\xFF\xD9");
		$exif = new EXIF();
		$exif->setValueByName('Artist', 'SECRET');
		$image->setEXIF($exif);
		self::assertSame(
			['OnLoad' => false, 'OnFileUpload' => false, 'parts' => 777, 'valid' => true, 'error' => UPLOAD_ERR_OK, 'upload' => true, 'copied' => true, 'moved' => true],
			$this->send($image->toBinary())
		);
		foreach (['copied', 'moved'] as $name) {
			$saved = JPEGImage::fromFile(self::$_root . '/protected/runtime/' . $name);
			self::assertSame([5, 3, false], [$saved->getWidth(), $saved->getHeight(), str_contains($saved->toBinary(), 'SECRET')], $name);
		}
	}

	public function testWhatIsNoPictureIsRejected(): void
	{
		self::assertSame(
			['OnLoad' => false, 'OnFileUpload' => false, 'parts' => 777, 'valid' => false, 'error' => UPLOAD_ERR_EXTENSION, 'upload' => false, 'copied' => false, 'moved' => false],
			$this->send("\xFF\xD8 SECRET")
		);
	}
}
