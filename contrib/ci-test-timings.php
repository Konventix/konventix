<?php

declare(strict_types=1);

/*
 * contrib/test-timings.json from the JUnit reports of a `test:php` run (#582).
 *
 *   php contrib/ci-test-timings.php [--source="pipeline 1234"] junit.xml... > contrib/test-timings.json
 *
 * The shard planner (`contrib/ci-test-shard.php`) splits the suite by how long
 * each file takes, and this is where that number comes from: the seconds of
 * every `<testcase>` in a report, summed per test file. A testcase names its
 * file as `path::test name`; an absolute path (a runner's checkout) is cut back
 * to the project-relative `tests/…` or `app-modules/…` the planner enumerates.
 *
 * Several reports are expected — one per shard, each holding a disjoint part
 * of the suite. A file that appears in more than one report (two pipelines'
 * reports passed together, to smooth out a noisy runner) gets the mean of its
 * per-report sums, not their total. The output is sorted by path and rounded
 * to centiseconds so that a regenerated file diffs by the files that moved.
 */

$source = null;
$reports = [];
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--source=')) {
        $source = substr($arg, strlen('--source='));

        continue;
    }
    $reports[] = $arg;
}

if ($reports === []) {
    fwrite(STDERR, "usage: php contrib/ci-test-timings.php [--source=…] junit.xml...\n");
    exit(2);
}

/** @var array<string, list<float>> $perReport */
$perReport = [];
foreach ($reports as $report) {
    $xml = is_file($report) ? simplexml_load_file($report) : false;
    if ($xml === false) {
        fwrite(STDERR, "ci-test-timings: {$report} is not a readable JUnit report\n");
        exit(1);
    }

    /** @var array<string, float> $sums */
    $sums = [];
    foreach ($xml->xpath('//testcase') ?: [] as $testcase) {
        $file = explode('::', (string) $testcase['file'], 2)[0];
        if ($file === '') {
            continue;
        }
        $file = str_replace('\\', '/', $file);
        if (str_starts_with($file, '/') && preg_match('#/((?:app-modules|tests)/.+)$#', $file, $match) === 1) {
            $file = $match[1];
        }
        $sums[$file] = ($sums[$file] ?? 0.0) + (float) $testcase['time'];
    }
    foreach ($sums as $file => $seconds) {
        $perReport[$file][] = $seconds;
    }
}

if ($perReport === []) {
    fwrite(STDERR, "ci-test-timings: the reports hold no testcase with a file\n");
    exit(1);
}

ksort($perReport, SORT_STRING);
$files = [];
foreach ($perReport as $file => $seconds) {
    $files[$file] = round(array_sum($seconds) / count($seconds), 2);
}

echo json_encode([
    'about' => 'Seconds each test file took in CI, summed from the JUnit reports test:php uploads. '
        .'Made by contrib/ci-test-timings.php, read by contrib/ci-test-shard.php to balance the shards; '
        .'regenerate it when the shard durations drift apart (.ai/rules/ci.md, the test:php sharding section).',
    'source' => $source ?? implode(' ', array_map('basename', $reports)),
    'total_seconds' => round(array_sum($files), 1),
    'files' => $files,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR), "\n";
