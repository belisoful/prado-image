<?php

/**
 * Loads every source file, in one order, before anything else runs.
 *
 * `branch-run.php` prepends this to each of the processes it cuts the suite into.  PHP
 * compiles a reference to another class's constant as its value when that class is
 * already loaded and as a fetch when it is not, so a file compiles to different
 * instructions by what was loaded before it; Xdebug names a branch by its instruction,
 * and two processes that loaded the sources in different orders name the same branch
 * differently.  Loaded here, in the order of their paths, every process compiles every
 * file alike and their reports can be added together.
 *
 * Nothing is measured while this runs, which loses nothing: a file's own top-level code
 * declares its class and has no branch.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/pradosoft/prado
 * @license https://github.com/pradosoft/prado/blob/master/LICENSE
 */

require_once __DIR__ . '/../../vendor/autoload.php';

(static function (): void {
	$sources = [];
	$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/src', FilesystemIterator::SKIP_DOTS));
	foreach ($files as $file) {
		if (str_ends_with((string) $file, '.php')) {
			$sources[] = (string) $file;
		}
	}
	sort($sources, SORT_STRING);
	foreach ($sources as $source) {
		require_once $source;
	}
})();
