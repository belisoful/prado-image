<?php

/**
 * Trial for v0.3.0 only: gives each class prado-image copied from php-image its old name as
 * an alias of php-image's own, so that prado-image's tests run on php-image.  Loaded before
 * any test; what this library keeps for itself is left to the autoloader.
 */
(static function (): void {
	$root = dirname(__DIR__, 2);
	$declared = static function (string $directory): array {
		$found = [];
		foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $file) {
			if ($file->getExtension() === 'php') {
				$source = file_get_contents($file->getPathname());
				if (preg_match('/^namespace ([^;]+);/m', $source, $namespace) && preg_match('/^(?:abstract |final )?(?:class|interface|trait) (\w+)/m', $source, $name)) {
					$found[$name[1]] = $namespace[1] . '\\' . $name[1];
				}
			}
		}
		return $found;
	};
	$own = $declared($root . '/src');
	$library = $declared($root . '/vendor/belisoful/php-image/src');
	$kept = ['TLZWFilter', 'TPackBitsFilter', 'THorizontalPredictorFilter'];
	$renamed = ['TFileInfo' => 'PhotoshopFileInfo', 'TPIM' => 'PrintIM', 'TSourceReader' => 'BinaryReader'];
	$GLOBALS['trialUnmatched'] = [];
	foreach ($own as $old => $class) {
		if (in_array($old, $kept, true)) {
			continue;
		}
		$bare = substr($old, 1);
		foreach ([$renamed[$old] ?? '', $bare, $bare . 'Interface', $bare . 'Image', $bare . 'File', $bare . 'Container'] as $name) {
			if (isset($library[$name])) {
				class_alias($library[$name], $class);
				continue 2;
			}
		}
		$GLOBALS['trialUnmatched'][] = $class;
	}
})();
