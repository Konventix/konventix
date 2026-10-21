<?php

declare(strict_types=1);

/*
 * Which test files does one shard of `test:php` run? (#582)
 *
 *   php contrib/ci-test-shard.php [--timings=file] [--small=s] [--min-gain=s] <shard> <total> [directory ...]
 *
 * `test:php` runs as `parallel: N` jobs; each asks this script for its share
 * of the suite and hands the answer to `contrib/ci-test-config.sh`. In: the
 * shard's 1-based index and the shard count (`$CI_NODE_INDEX`,
 * `$CI_NODE_TOTAL`), and the directories to split — a merge request's
 * selection (`contrib/ci-test-selection.sh`), or none for the whole suite,
 * which means the directories of phpunit.xml's own test suites. Out (stdout):
 * this shard's test files, one per line, the heaviest first; nothing at all
 * when the shard has nothing to run. Why goes to stderr, as the one
 * `test shard` line the job log carries.
 *
 * The split is by measured time, not by file count: the suite's files range
 * from a fraction of a second to minutes. `contrib/test-timings.json` holds the
 * seconds every file took in a CI run (`contrib/ci-test-timings.php` makes it
 * from the JUnit reports the shards upload); a file it does not know — a new
 * test, a renamed one — weighs the median of the files it does know. The files
 * are handed out longest first, each to the shard with the least time so far
 * (ties: by path, then the lower shard), which is deterministic: every shard
 * computes the same partition from the same inputs and keeps its own part, so
 * every file lands in exactly one shard. Nothing here may depend on the
 * runner — not `nproc`, not the clock — or two shards could disagree about
 * the partition and drop a file between them. Without a single timing it
 * balances by file count.
 *
 * A shard's wall time is estimated as its seconds over WORKERS workers, but
 * never less than its longest file: paratest hands out whole files, so one
 * slow file is a floor no number of workers or shards lowers. A *selection*
 * (directories given) runs whole in shard 1, and the other shards get
 * nothing, when that estimate for one shard is under SMALL_SECONDS, or when
 * splitting it would save less than MIN_GAIN_SECONDS — every merge request
 * selection carries tests/Unit, whose ArchitectureTest alone was ~435 s in
 * pipeline 3311, and three shards waiting on that one file are no faster
 * than one. Each extra shard costs an install, services and the per-worker
 * migrations on a shared runner. The whole suite is always split.
 *
 * Exits 2 on bad arguments and 1 when the directories hold no test file at
 * all: a shard plan over nothing would run nothing and pass.
 * tests/Unit/CiTestShardTest.php pins it.
 */

const WORKERS = 6;             // test:php's `--processes` cap: the estimate divides by it
const SMALL_SECONDS = 240;     // a selection estimated under this on one shard is not split
const MIN_GAIN_SECONDS = 120;  // ... nor one whose split would save less than this
const TEST_SUFFIX = 'Test.php'; // phpunit's default `<directory>` suffix, which phpunit.xml uses

$root = dirname(__DIR__);
chdir($root);

$usage = static function (string $why): never {
    fwrite(STDERR, "ci-test-shard: {$why}\nusage: php contrib/ci-test-shard.php [--timings=file] [--small=s] [--min-gain=s] <shard> <total> [directory ...]\n");
    exit(2);
};

// The job passes none of the options: they exist so the tests can state
// exact cases, and so other thresholds can be tried against a timings file.
$timingsPath = 'contrib/test-timings.json';
$small = SMALL_SECONDS;
$minGain = MIN_GAIN_SECONDS;
$positional = [];
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--(timings|small|min-gain)=(.*)$/', $arg, $option) === 1) {
        if ($option[1] === 'timings') {
            $timingsPath = $option[2];
        } elseif (! is_numeric($option[2])) {
            $usage("--{$option[1]} takes a number of seconds");
        } elseif ($option[1] === 'small') {
            $small = (float) $option[2];
        } else {
            $minGain = (float) $option[2];
        }

        continue;
    }
    $positional[] = $arg;
}

if (count($positional) < 2 || ! ctype_digit($positional[0]) || ! ctype_digit($positional[1])) {
    $usage('a shard index and a shard count are required');
}
$shard = (int) $positional[0];
$total = (int) $positional[1];
if ($total < 1 || $shard < 1 || $shard > $total) {
    $usage("shard {$shard} of {$total} does not exist");
}

/** @return list<string> */
$suiteDirectories = static function (): array {
    $xml = simplexml_load_file('phpunit.xml');
    if ($xml === false || ! isset($xml->testsuites)) {
        fwrite(STDERR, "ci-test-shard: phpunit.xml has no <testsuites> to split\n");
        exit(1);
    }
    $directories = [];
    foreach ($xml->testsuites->testsuite as $suite) {
        foreach ($suite->directory as $directory) {
            foreach (glob((string) $directory, GLOB_ONLYDIR) ?: [] as $match) {
                $directories[] = $match;
            }
        }
    }

    return $directories;
};

$directories = array_slice($positional, 2);
$isSelection = $directories !== [];
$scope = $isSelection ? 'the selection' : 'the whole suite';
if (! $isSelection) {
    $directories = $suiteDirectories();
}

/** @var array<string, true> $found */
$found = [];
foreach ($directories as $directory) {
    $directory = rtrim($directory, '/');
    if (! is_dir($directory)) {
        continue;
    }
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        /** @var SplFileInfo $file */
        if ($file->isFile() && str_ends_with($file->getFilename(), TEST_SUFFIX)) {
            $found[str_replace('\\', '/', $file->getPathname())] = true;
        }
    }
}
$files = array_keys($found);
sort($files, SORT_STRING);

if ($files === []) {
    fwrite(STDERR, 'ci-test-shard: no test file under '.implode(' ', $directories)."\n");
    exit(1);
}

/** @var array<string, float> $timings */
$timings = [];
if (is_file($timingsPath)) {
    $decoded = json_decode((string) file_get_contents($timingsPath), true);
    foreach (is_array($decoded) && is_array($decoded['files'] ?? null) ? $decoded['files'] : [] as $path => $seconds) {
        if (is_string($path) && (is_int($seconds) || is_float($seconds)) && $seconds >= 0) {
            $timings[$path] = (float) $seconds;
        }
    }
}

$known = array_values($timings);
sort($known);
$count = count($known);
$default = match (true) {
    $count === 0 => 1.0,
    $count % 2 === 1 => $known[intdiv($count, 2)],
    default => ($known[$count / 2 - 1] + $known[$count / 2]) / 2,
};

$weights = [];
$unknown = 0;
foreach ($files as $path) {
    if (array_key_exists($path, $timings)) {
        $weights[$path] = $timings[$path];
    } else {
        $weights[$path] = $default;
        $unknown++;
    }
}

// Longest first, then by path: the order the shards are filled in, and the
// order each shard hands its files to paratest.
$order = $files;
usort($order, static fn (string $a, string $b): int => [$weights[$b], $a] <=> [$weights[$a], $b]);

/** @param list<string> $part */
$wall = static fn (array $part): float => $part === []
    ? 0.0
    : max(array_sum(array_map(static fn (string $path): float => $weights[$path], $part)) / WORKERS, $weights[$part[0]]);

$assigned = array_fill(1, $total, []);
$loads = array_fill(1, $total, 0.0);
foreach ($order as $path) {
    $target = 1;
    for ($candidate = 2; $candidate <= $total; $candidate++) {
        if ($loads[$candidate] < $loads[$target]) {
            $target = $candidate;
        }
    }
    $assigned[$target][] = $path;
    $loads[$target] += $weights[$path];
}

$alone = $wall($order);
$split = max(array_map($wall, $assigned));
$whole = $isSelection && $timings !== [] && $total > 1
    && ($alone < $small || $alone - $split < $minGain);
if ($whole) {
    $assigned = array_fill(1, $total, []);
    $assigned[1] = $order;
}

$mine = $assigned[$shard];
$untimed = $unknown === 0 ? '' : sprintf('; %d file(s) without a timing counted at %.1f s', $unknown, $default);
$here = $shard === 1 ? 'this shard runs all of it' : 'nothing to run here, shard 1 runs all of it';

if ($timings === []) {
    $line = sprintf(
        '%d of %d file(s) of %s, balanced by file count: %s holds no timings',
        count($mine), count($files), $scope, $timingsPath,
    );
} elseif ($whole && $alone < $small) {
    $line = sprintf(
        '%s is %d file(s), ~%d s on one shard of %d workers, under the %d s worth splitting — %s%s',
        $scope, count($files), (int) round($alone), WORKERS, (int) $small, $here, $untimed,
    );
} elseif ($whole) {
    $line = sprintf(
        '%s is %d file(s), ~%d s on one shard and ~%d s split %d ways (its longest file alone is %d s), '
        .'which saves under the %d s worth splitting — %s%s',
        $scope, count($files), (int) round($alone), (int) round($split), $total,
        (int) round($weights[$order[0]]), (int) $minGain, $here, $untimed,
    );
} else {
    $line = sprintf(
        '%d of %d file(s) of %s, ~%d s of measured test time (shards: %s s; ~%d s wall on %d workers for the slowest, ~%d s unsplit)%s',
        count($mine), count($files), $scope, (int) round(array_sum(array_map(static fn (string $path): float => $weights[$path], $mine))),
        implode(' / ', array_map(static fn (float $load): string => (string) (int) round($load), $loads)),
        (int) round($split), WORKERS, (int) round($alone), $untimed,
    );
}
fwrite(STDERR, "test shard {$shard}/{$total}: {$line}\n");

foreach ($mine as $path) {
    echo $path, "\n";
}
