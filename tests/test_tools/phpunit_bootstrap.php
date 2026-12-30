<?php

/**
 * Common settings for all unit tests of the PRADO Image extension.
 *
 * Registers the extension's error message file so exception codes resolve, then
 * autoloads the framework and the extension via Composer's PSR-4 map.
 */

require_once(__DIR__ . '/../../vendor/autoload.php');
require_once(__DIR__ . '/trial_aliases.php');
require_once(__DIR__ . '/ContainerFixtures.php');
require_once(__DIR__ . '/ICCProfileBuilder.php');
require_once(__DIR__ . '/TestGraphics.php');
require_once(__DIR__ . '/TestExtensions.php');
require_once(__DIR__ . '/TestErrors.php');
require_once(__DIR__ . '/PseudoRandomBytes.php');
require_once(__DIR__ . '/TChunkedWriteStream.php');
require_once(__DIR__ . '/TestIOHelper.php');
require_once(__DIR__ . '/TestScriptedStream.php');
require_once(__DIR__ . '/TestPsr7Stream.php');

\Prado\Exceptions\TException::addMessageFile(__DIR__ . '/../../config/errorMessages.txt');

// A coverage run holds what it has measured beside what the tests hold: some ninety
// megabytes before the first test and a hundred and twenty by the last, and more where the
// sources have not been analysed before.  At a php.ini limit of 128M that left a few
// megabytes, and a run passed, or died in whichever test held a few more, by whether the
// analysis was cached (measured: 88 MiB before the first test with nothing cached, 122 by
// the last, and tests that hold 8 more).  Where a coverage driver measures, a limit under
// 512 MiB is raised to it, and none is lowered: a limit a coverage run can be given, as a
// test that pins a limit pins one, and the limit the tests that lift theirs put back.  A
// run that measures nothing keeps the limit it was started with, and is where what the
// tests hold is held to it.
if ((extension_loaded('xdebug') && in_array('coverage', xdebug_info('mode'), true)) || (extension_loaded('pcov') && (bool) ini_get('pcov.enabled'))) {
	$limit = ini_parse_quantity((string) ini_get('memory_limit'));
	if ($limit >= 0 && $limit < 512 * 1024 * 1024) {
		ini_set('memory_limit', '512M');
	}
	unset($limit);
}
