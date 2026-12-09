<?php

/**
 * Branch coverage run.
 *
 * Runs the unit suite under path coverage as many short processes instead of one long
 * one, and leaves a report for each in a directory that `branch-gate.php` reads as a
 * whole.
 *
 * It exists because of how Xdebug measures paths.  Each branch a call takes is looked up
 * in a table that is keyed by the call and is never emptied while the process lives, so
 * the cost of a call grows with every call the process has already made: measured under
 * Xdebug 3.5.3, one read, scrub and write of a small JPEG costs 17 ms after 40 of them,
 * 70 ms after 200 and 450 ms after 800, and stopping and starting the measurement does
 * not reset it.  A run is therefore quadratic in the work one process does.  The whole
 * suite in one process took an hour when the suite was two thirds of what it is, and no
 * longer finishes in a working day; cut into parts of a few tests each it takes minutes,
 * because the squares of many small numbers are small.
 *
 * A part is some of the tests of one test class, chosen with `--filter`: the tests the
 * class's file declares, in groups, the last group being every test of the class that no
 * other group names, so that a test the file does not declare (an inherited one) is in a
 * part as well.  Every test class is a file of `tests/unit` named for it, which is what
 * the suite itself is made of, so each test runs in exactly one part; the count of tests
 * run is printed for comparing with the suite's own.
 *
 * Every part loads the whole of `src` first, in one order (`preload-sources.php`).  PHP
 * writes the value of another class's constant into the code it compiles when that class
 * is already loaded, and fetches it at run time when it is not, so the same file compiles
 * to different instructions by what was loaded before it, and Xdebug names a branch by
 * its instruction.  Loaded in one order the parts agree on every branch, which is what
 * lets the gate add them together.
 *
 * A part that leaves no report, or runs no test, died rather than failed: a machine short
 * of memory or of time ends a process without a word in its log.  It is run once more,
 * and one that dies again is named as missing: the run fails, and so does the gate, which
 * reads the list of parts the run leaves beside the reports (`parts.json`) and says which
 * are missing instead of counting their branches as untaken.  A part whose tests failed
 * did not die, and is not run again.
 *
 * Usage: php tests/test_tools/branch-run.php [--jobs=N] [--tests=N] [--config=FILE]
 *            [--out=DIR] [--memory=SIZE] [--only=REGEX]
 *
 *   --jobs     processes alive at once (default: 4)
 *   --tests    declared tests to a part (default: 12)
 *   --config   the phpunit configuration (default: phpunit-branch.xml where there is one)
 *   --out      where the reports go (default: build/logs/branches); the reports and logs
 *              of an earlier run are removed first, all of them, or with --only those of
 *              the classes run again
 *   --memory   memory limit of a part (default: 2G)
 *   --only     run only the test classes whose name matches, to chase one file's branches
 *
 * Then: php tests/test_tools/branch-gate.php build/logs/branches
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/pradosoft/prado
 * @license https://github.com/pradosoft/prado/blob/master/LICENSE
 */
$root = dirname(__DIR__, 2);

// A report as phpunit writes it holds every path of every function, some sixty megabytes
// whatever the part ran.  The gate reads the branches alone, so each report is rewritten
// as those, by a process of its own that this script starts when a part ends.
if (($argv[1] ?? '') === '--slim' && isset($argv[2])) {
	require $root . '/vendor/autoload.php';
	$coverage = include $argv[2];
	$slim = [];
	foreach ($coverage->getData()->functionCoverage() as $file => $functions) {
		foreach ($functions as $name => $function) {
			foreach (($function['branches'] ?? []) as $id => $branch) {
				$slim[$file][$name]['branches'][$id] = ['hit' => (int) $branch['hit'], 'line_start' => $branch['line_start'], 'op_start' => $branch['op_start']];
			}
		}
	}
	$written = file_put_contents($argv[2] . '.tmp', '<?php return ' . var_export(['functions' => $slim], true) . ';');
	exit($written !== false && rename($argv[2] . '.tmp', $argv[2]) ? 0 : 1);
}
$options = ['jobs' => '4', 'tests' => '12', 'config' => null, 'out' => 'build/logs/branches', 'memory' => '2G', 'only' => null];
foreach (array_slice($argv, 1) as $argument) {
	if (!preg_match('/^--(\w+)=(.+)$/s', $argument, $match) || !array_key_exists($match[1], $options)) {
		fwrite(STDERR, "branch run: unknown argument {$argument}\n");
		exit(2);
	}
	$options[$match[1]] = $match[2];
}
$jobs = max(1, (int) $options['jobs']);
$perPart = max(1, (int) $options['tests']);
$config = $options['config'] ?? (is_file($root . '/phpunit-branch.xml') ? 'phpunit-branch.xml' : null);
$out = $options['out'][0] === '/' ? $options['out'] : $root . '/' . $options['out'];

// The parts: for each test class, the tests its file declares in groups, and the rest.
$parts = [];
$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/tests/unit', FilesystemIterator::SKIP_DOTS));
foreach ($files as $file) {
	$path = (string) $file;
	if (!str_ends_with($path, 'Test.php')) {
		continue;
	}
	$class = basename($path, '.php');
	if ($options['only'] !== null && !preg_match('/' . str_replace('/', '\\/', $options['only']) . '/', $class)) {
		continue;
	}
	preg_match_all('/^\s*public\s+function\s+(test\w*)\s*\(/m', (string) file_get_contents($path), $found);
	$groups = array_chunk(array_values(array_unique($found[1])), $perPart);
	$named = [];
	foreach ($groups as $index => $group) {
		if ($index === count($groups) - 1) {
			break;
		}
		$parts[] = [$class, $index + 1, '/^' . $class . '::(?:' . implode('|', $group) . ')(?: |$)/', filesize($path)];
		$named = array_merge($named, $group);
	}
	$rest = $named === [] ? '' : '(?!(?:' . implode('|', $named) . ')(?: |$))';
	$parts[] = [$class, max(1, count($groups)), '/^' . $class . '::' . $rest . '/', filesize($path)];
}
if ($parts === []) {
	fwrite(STDERR, "branch run: no test class to run\n");
	exit(2);
}
// The longest files first, so that the parts that take longest are not the last to start.
usort($parts, static fn (array $a, array $b): int => [$b[3], $a[0], $a[1]] <=> [$a[3], $b[0], $b[1]]);

if (!is_dir($out) && !mkdir($out, 0o777, true) && !is_dir($out)) {
	fwrite(STDERR, "branch run: cannot make {$out}\n");
	exit(2);
}
// A run of everything starts from nothing; a run of some classes replaces theirs and keeps the rest.
$stale = $options['only'] === null ? [$out . '/*'] : array_map(static fn (array $part): string => $out . '/' . $part[0] . '.*', $parts);
foreach (array_unique($stale) as $pattern) {
	foreach (array_merge(glob($pattern . '.php') ?: [], glob($pattern . '.log') ?: []) as $old) {
		unlink($old);
	}
}
// The parts of this run, by name, and what each came to, beside those of the classes an
// --only run left alone.
$manifest = $out . '/parts.json';
$outcomes = [];
if ($options['only'] !== null && is_file($manifest)) {
	$rerun = array_flip(array_map(static fn (array $part): string => $part[0], $parts));
	foreach ((array) json_decode((string) file_get_contents($manifest), true) as $name => $outcome) {
		if (!isset($rerun[explode('.', (string) $name)[0]])) {
			$outcomes[$name] = $outcome;
		}
	}
}
// Written before the first part starts and again as each ends, so that a run stopped part
// way leaves the parts it did not finish named as such, and the gate does not take what it
// found for the whole.
foreach ($parts as [$class, $number]) {
	$outcomes[sprintf('%s.%02d', $class, $number)] = 'pending';
}
ksort($outcomes);
file_put_contents($manifest, json_encode($outcomes, JSON_PRETTY_PRINT) . "\n");

$started = microtime(true);
$running = [];
$done = [];
$failed = [];
$missing = [];
$tests = 0;
$next = 0;
$again = [];
while ($next < count($parts) || $again !== [] || $running !== []) {
	while (($next < count($parts) || $again !== []) && count($running) < $jobs) {
		// A part that died is started again before the next one is.
		[$part, $attempt] = $again !== [] ? array_shift($again) : [$parts[$next++], 1];
		[$class, $number, $filter] = $part;
		$name = sprintf('%s.%02d', $class, $number);
		$command = [PHP_BINARY, '-d', 'memory_limit=' . $options['memory'], '-d', 'auto_prepend_file=' . __DIR__ . '/preload-sources.php', 'vendor/bin/phpunit'];
		if ($config !== null) {
			array_push($command, '-c', $config);
		}
		array_push($command, '--testsuite', 'unit', '--filter', $filter, '--path-coverage', '--coverage-php', $out . '/' . $name . '.php');
		$log = $out . '/' . $name . '.log';
		$process = proc_open($command, [['file', '/dev/null', 'r'], ['file', $log, 'w'], ['file', $log, 'a']], $pipes, $root, ['XDEBUG_MODE' => 'coverage'] + getenv());
		if (!is_resource($process)) {
			fwrite(STDERR, "branch run: cannot start {$name}\n");
			exit(2);
		}
		$running[$name] = [$process, microtime(true), $log, null, $part, $attempt];
	}
	foreach ($running as $name => [$process, $since, $log, $exit, $part, $attempt]) {
		$status = proc_get_status($process);
		if ($status['running']) {
			continue;
		}
		proc_close($process);
		$report = $out . '/' . $name . '.php';
		if ($exit === null && is_file($report)) {
			// The part is done: its report is cut down to its branches before the slot is given up.
			$slim = proc_open([PHP_BINARY, '-d', 'memory_limit=' . $options['memory'], __FILE__, '--slim', $report], [['file', '/dev/null', 'r'], ['file', $log, 'a'], ['file', $log, 'a']], $pipes, $root);
			if (is_resource($slim)) {
				$running[$name] = [$slim, $since, $log, $status['exitcode'], $part, $attempt];
				continue;
			}
		}
		$slimmed = $exit === null || $status['exitcode'] === 0;
		$status['exitcode'] = $exit ?? $status['exitcode'];
		unset($running[$name]);
		$text = (string) file_get_contents($log);
		$ran = preg_match('/^OK \((\d+) tests?,/m', $text, $match) || preg_match('/^Tests: (\d+),/m', $text, $match) ? (int) $match[1] : 0;
		$empty = str_contains($text, 'No tests executed');
		// Tests that ran and failed leave a report; a part that left none, or ran nothing, died.
		$died = !$empty && ($ran === 0 || !$slimmed || !is_file($report));
		if ($died && $attempt === 1) {
			// Its log is kept beside the one the second attempt writes.
			rename($log, $out . '/' . $name . '.died.log');
			if (is_file($report)) {
				unlink($report);
			}
			$again[] = [$part, 2];
			printf("%-44s %4d tests %7.1fs  died; running it again\n", $name, $ran, microtime(true) - $since);
			continue;
		}
		$ok = $empty || ($status['exitcode'] === 0 && !$died);
		$tests += $ran;
		$done[$name] = microtime(true) - $since;
		$outcomes[$name] = $empty ? 'empty' : ($died ? 'missing' : ($ok ? 'ok' : 'failed'));
		file_put_contents($manifest, json_encode($outcomes, JSON_PRETTY_PRINT) . "\n");
		if ($died) {
			$missing[] = $name;
			if (is_file($report)) {
				unlink($report);
			}
		}
		if (!$ok) {
			$failed[$name] = $text;
		}
		printf("%-44s %4d tests %7.1fs%s  [%d of %d]\n", $name, $ran, $done[$name], $died ? '  MISSING' : ($ok ? '' : '  FAILED'), count($done), count($parts));
	}
	usleep(100000);
}

arsort($done);
printf("\n%d tests in %d parts, %.0f seconds; the longest: %s\n", $tests, count($parts), microtime(true) - $started, implode(', ', array_map(
	static fn (string $name, float $seconds): string => sprintf('%s %.0fs', $name, $seconds),
	array_keys(array_slice($done, 0, 5, true)),
	array_slice($done, 0, 5, true),
)));
foreach ($failed as $name => $text) {
	printf("\n--- %s %s:\n%s\n", $name, in_array($name, $missing, true) ? 'died twice and left no report' : 'failed', implode("\n", array_slice(explode("\n", trim($text)), -30)));
}
if ($missing !== []) {
	printf("\n%d part(s) died twice and left no report, so the gate will refuse this run: %s\n", count($missing), implode(', ', $missing));
}
exit($failed === [] ? 0 : 1);
