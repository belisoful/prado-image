<?php

/**
 * Branch coverage gate.
 *
 * Line coverage says a line ran; it says nothing about a decision that only ever went
 * one way.  This gate reads the serialized coverage of a `--path-coverage` run and
 * requires every source file to take all of its branches, except the few whose remaining
 * edges cannot be reached from any input.  Those are counted, not listed by line number,
 * so ordinary edits above them do not break the gate.
 *
 * Most of the allowed entries are not code anyone wrote: PHP emits an implicit
 * `UnhandledMatchError` edge for a `match` whose subject is already range-checked, an
 * implicit `return null` after a `while (true)` that only exits by return or throw, an
 * implicit `default` for a `switch` over a validated private field, and an implicit
 * rethrow for a multi-catch whose `try` can only raise the listed types.  The rest are
 * guards made redundant by an identical earlier check, or failures that need resources a
 * unit test cannot afford (a >4 GiB payload, a ~537 M pixel image).  See AGENTS.md.
 *
 * Because those edges are emitted by the compiler rather than written, *which* site
 * reports one moves between PHP and Xdebug versions: two identical multi-catches can swap
 * which of them carries the dead rethrow.  The per-file figures are therefore maximums,
 * not exact counts, and a total cap keeps that tolerance from hiding real drift.  A file
 * that comes in under its maximum is reported, not failed.
 *
 * Usage: php tests/test_tools/branch-gate.php <coverage.php | directory of reports>...
 *
 * Given the directory `branch-run.php` leaves its reports in, or several reports, it adds
 * them together: a branch is taken when any of them took it.  A part of a run that left no
 * report would have its branches counted as untaken, in files it has nothing to do with,
 * so the gate first reads the run's list of parts (`parts.json`) and refuses a run with
 * any part missing, naming the parts and not the branches.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/pradosoft/prado
 * @license https://github.com/pradosoft/prado/blob/master/LICENSE
 */

/** The most unreachable branch edges each file may carry. */
const ALLOWED_UNTAKEN = [
	'src/IO/Compression/TCCITTFaxCompressor.php' => 4,
	'src/IO/Image/Meta/JUMBF/TJUMBFBox.php' => 1,
	'src/IO/Image/Meta/TEXIF.php' => 1,
	'src/IO/Image/TIFF/TTIFFDocument.php' => 1,
	'src/IO/Image/TIFF/TTIFFDataType.php' => 2,
	'src/IO/Image/TBMFF.php' => 3,
	'src/IO/Image/TImageGraphicsGD.php' => 2,
	'src/IO/Image/TImageGraphicsImagick.php' => 2,
	'src/IO/Image/TJPEG.php' => 3,
	'src/IO/Image/TJXLSizeHeader.php' => 1,
	'src/IO/Image/TPNG.php' => 2,
];

/** The most unreachable branches the library may carry in total, on any PHP version. */
const MAX_UNTAKEN = 21;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$paths = array_slice($argv, 1) ?: ['build/logs/coverage.php'];
$reports = [];
$missing = [];
foreach ($paths as $path) {
	// A directory is the reports of a run made in parts (branch-run.php), added together.
	$found = is_dir($path) ? (glob(rtrim($path, '/') . '/*.php') ?: []) : (is_file($path) ? [$path] : []);
	$reports = array_merge($reports, $found);
	// A part the run lists that came to no report: still to run, died twice, or removed since.
	$list = rtrim($path, '/') . '/parts.json';
	if (is_dir($path) && is_file($list)) {
		foreach ((array) json_decode((string) file_get_contents($list), true) as $name => $outcome) {
			$why = match ($outcome) {
				'empty' => null,
				'pending' => 'never finished',
				'missing' => 'died twice',
				default => is_file(rtrim($path, '/') . '/' . $name . '.php') ? null : 'its report is gone',
			};
			if ($why !== null) {
				$missing[] = "{$name} ({$why})";
			}
		}
	}
	if ($found === [] && $missing === []) {
		fwrite(STDERR, "branch gate: no coverage report at {$path}\n");
		exit(2);
	}
}
if ($missing !== []) {
	fwrite(STDERR, sprintf("Branch gate FAILED: %d part(s) of the run left no report, and their branches would be counted as untaken in files they have nothing to do with:\n  %s\nRun the branch run again; no branch is reported from an incomplete run.\n", count($missing), implode("\n  ", $missing)));
	exit(1);
}

$root = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR;
$total = 0;
$closures = [];
$untaken = [];
$branches = [];

foreach ($reports as $path) {
	$coverage = include $path;
	// A report of branch-run.php is the branches alone; phpunit's own holds them in its object.
	foreach ((is_array($coverage) ? $coverage['functions'] : $coverage->getData()->functionCoverage()) as $file => $functions) {
		$relative = str_replace($root, '', $file);
		// One branch can have two records.  Xdebug files a method called through a first-class
		// callable (`$this->method(...)`) under its bare name, beside the record its direct
		// calls have under the name of the class, and each holds only the calls made that
		// way.  A branch is taken when any record of it is, in any report.
		//
		// And many closures can have one record.  Xdebug names a closure with its file and
		// lines in braces, php-code-coverage strips a name's trailing braces (for the note
		// Xdebug adds to a trait's method), and every closure of a file in a namespace is left
		// under the name of the namespace alone, each test's last one over the others.  What
		// that record holds is no one closure's branches, so it is not counted either way:
		// the body of a closure is measured by the line gate.
		foreach ($functions as $name => $function) {
			if (str_ends_with((string) $name, '\\')) {
				$closures[$relative] = true;
				continue;
			}
			$method = preg_replace('/^.*(?:->|::)/', '', (string) $name);
			foreach (($function['branches'] ?? []) as $id => $branch) {
				$key = $method . ' ' . $id . ' ' . $branch['line_start'] . ' ' . $branch['op_start'];
				$branches[$relative][$key] = [max($branches[$relative][$key][0] ?? 0, (int) $branch['hit']), (int) $branch['line_start']];
			}
		}
	}
	unset($coverage);
}
$closures = count($closures);
foreach ($branches as $relative => $records) {
	foreach ($records as [$hit, $line]) {
		$total++;
		if ($hit === 0) {
			$untaken[$relative][] = $line;
		}
	}
}

if ($total === 0) {
	fwrite(STDERR, "branch gate: the report contains no branches — was --path-coverage used?\n");
	exit(2);
}

$count = array_sum(array_map('count', $untaken));
printf("Branches: %.2f%% taken (%d of %d), %d untaken\n", ($total - $count) / $total * 100, $total - $count, $total, $count);
if ($closures > 0) {
	printf("  note: the closures of %d file(s) share one record each and are not counted\n", $closures);
}

$failures = [];
foreach ($untaken as $file => $lines) {
	$allowed = ALLOWED_UNTAKEN[$file] ?? 0;
	if (count($lines) > $allowed) {
		sort($lines);
		$failures[] = sprintf('  %s has %d untaken branch(es) near line(s) %s, at most %d allowed', $file, count($lines), implode(', ', array_unique($lines)), $allowed);
	}
}
if ($count > MAX_UNTAKEN) {
	$failures[] = sprintf('  %d untaken branches in total, at most %d allowed', $count, MAX_UNTAKEN);
}
foreach (ALLOWED_UNTAKEN as $file => $allowed) {
	$has = count($untaken[$file] ?? []);
	if ($has < $allowed) {
		printf("  note: %s carries %d of its %d allowed unreachable edge(s) on this PHP version\n", $file, $has, $allowed);
	}
}

if ($failures !== []) {
	fwrite(STDERR, "Branch gate FAILED:\n" . implode("\n", $failures) . "\n");
	exit(1);
}

echo "Branch gate passed: every branch is taken except the documented unreachable edges.\n";
