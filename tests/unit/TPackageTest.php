<?php

use PHPUnit\Framework\TestCase;

/**
 * What the package declares of itself: its class map, its messages and its names.
 */
class TPackageTest extends TestCase
{
	/** @return array<string, string> The source of each class of this package, by its full name. */
	private static function sources(): array
	{
		$root = dirname(__DIR__, 2) . '/src/';
		$found = [];
		foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
			if ($file->getExtension() === 'php' && $file->getFilename() !== 'register.php') {
				$found['Prado\\' . strtr(substr($file->getPathname(), strlen($root), -4), '/', '\\')] = (string) file_get_contents($file->getPathname());
			}
		}
		ksort($found);
		return $found;
	}

	public function testTheClassMapNamesEveryClassAndNoOther(): void
	{
		$map = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/config/classMap.json'), true);
		$classes = array_keys(self::sources());
		sort($map);
		self::assertSame($classes, $map);
		self::assertSame([], array_filter($classes, static fn (string $class): bool => !class_exists($class) && !trait_exists($class)));
	}

	public function testEveryMessageIsUsedAndEveryKeyHasOne(): void
	{
		preg_match_all('/^(\w+)\s*=/m', (string) file_get_contents(dirname(__DIR__, 2) . '/config/errorMessages.txt'), $messages);
		preg_match_all('/Exception\(\s*\'([a-z0-9_]+)\'/', implode('', self::sources()), $keys);
		$used = array_unique($keys[1]);
		sort($used);
		sort($messages[1]);
		self::assertSame($used, $messages[1]);
	}

	public function testNoNameIsPhpImagesOnceTheTIsGone(): void
	{
		// PRADO 5 drops the T.  A class named as one of php-image's or the framework's would
		// then be told from it by its namespace alone.
		$library = dirname((string) (new ReflectionClass(Belisoful\Image\ImageFile::class))->getFileName());
		$framework = dirname((string) (new ReflectionClass(Prado\TComponent::class))->getFileName());
		$taken = [];
		foreach ([$library, $framework] as $directory) {
			foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $file) {
				$taken[preg_replace('/^T(?=[A-Z])/', '', $file->getBasename('.php'))] = $file->getPathname();
			}
		}
		foreach (array_keys(self::sources()) as $class) {
			$name = (string) preg_replace('/^.*\\\\T(?=[A-Z])/', '', $class);
			self::assertArrayNotHasKey($name, $taken, $class);
		}
	}
}
