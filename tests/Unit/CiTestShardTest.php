<?php

declare(strict_types=1);

use SebastianBergmann\FileIterator\Facade as FileIterator;
use Symfony\Component\Process\Process;

/*
|--------------------------------------------------------------------------
| `test:php` runs as three shards, and every test file runs in exactly one (#582)
|--------------------------------------------------------------------------
|
| Each `test:php N/3` job asks `contrib/ci-test-shard.php` for its share of the
| suite — or of a merge request's selection — and runs only that. The shards
| never talk to each other: each computes the whole partition from the same
| inputs (the file list, `contrib/test-timings.json`, the shard count) and
| keeps its own part. So the partition has to be deterministic and complete,
| or a file falls between two shards and is never run, and nobody notices,
| because every shard is green. These tests pin that, the time balance the
| split exists for, the small-selection rule, and the generator that turns
| the shards' JUnit reports into the timings file.
|
*/

$root = dirname(__DIR__, 2);

/**
 * @param  list<string>  $arguments
 * @return array{files: list<string>, log: string, exit: int}
 */
$plan = function (array $arguments) use ($root): array {
    $process = new Process(['php', $root.'/contrib/ci-test-shard.php', ...$arguments], $root);
    $process->run();

    return [
        'files' => array_values(array_filter(explode("\n", $process->getOutput()), fn (string $line): bool => $line !== '')),
        'log' => $process->getErrorOutput(),
        'exit' => (int) $process->getExitCode(),
    ];
};

/**
 * A directory of empty `*Test.php` files and a timings file for them, so a
 * test can state exactly what each file weighs.
 *
 * @param  array<string, float|null>  $weights  file name => seconds (null: not in the timings)
 * @return array{dir: string, timings: string}
 */
$fixture = function (array $weights): array {
    $dir = sys_get_temp_dir().'/ci-test-shard-'.bin2hex(random_bytes(6));
    mkdir($dir);
    $timings = [];
    foreach ($weights as $name => $seconds) {
        touch("{$dir}/{$name}");
        if ($seconds !== null) {
            $timings["{$dir}/{$name}"] = $seconds;
        }
    }
    file_put_contents("{$dir}/timings.json", json_encode(['files' => $timings]));

    return ['dir' => $dir, 'timings' => "{$dir}/timings.json"];
};

/** The files phpunit.xml's own suites hold, found the way PHPUnit finds them. */
$suiteFiles = function () use ($root): array {
    $xml = simplexml_load_file($root.'/phpunit.xml');
    $files = [];
    foreach ($xml->testsuites->testsuite as $suite) {
        foreach ($suite->directory as $directory) {
            foreach ((new FileIterator)->getFilesAsArray($root.'/'.$directory, 'Test.php') as $file) {
                $files[] = substr($file, strlen($root) + 1);
            }
        }
    }
    sort($files);

    return array_values(array_unique($files));
};

test('every file of the whole suite lands in exactly one shard, whatever the shard count', function () use ($plan, $suiteFiles) {
    $expected = $suiteFiles();
    expect(count($expected))->toBeGreaterThan(100);

    foreach ([1, 2, 3, 4] as $total) {
        $all = [];
        foreach (range(1, $total) as $shard) {
            $result = $plan([(string) $shard, (string) $total]);
            expect($result['exit'])->toBe(0, $result['log']);
            $all = [...$all, ...$result['files']];
        }
        $unique = array_values(array_unique($all));
        sort($unique);

        expect(count($all))->toBe(count($unique), "a file ran twice with {$total} shard(s)")
            ->and($unique)->toBe($expected, "with {$total} shard(s)");
    }
});

test('a selection worth splitting is split over its own directories only, and still runs every file once', function () use ($plan, $fixture) {
    // 30 files of 60 s: ~300 s on one shard, ~100 s on each of three.
    $weights = [];
    foreach (range(10, 39) as $i) {
        $weights["Even{$i}Test.php"] = 60.0;
    }
    $f = $fixture($weights);

    $all = [];
    foreach ([1, 2, 3] as $shard) {
        $result = $plan(["--timings={$f['timings']}", (string) $shard, '3', $f['dir']]);
        expect($result['files'])->toHaveCount(10);
        $all = [...$all, ...$result['files']];
    }
    sort($all);

    expect($all)->toBe(array_map(fn (string $name): string => "{$f['dir']}/{$name}", array_keys($weights)));
});

test('the files go longest first to the shard with the least time so far', function () use ($plan, $fixture) {
    $f = $fixture([
        'ATest.php' => 600.0, 'BTest.php' => 500.0, 'CTest.php' => 400.0,
        'DTest.php' => 300.0, 'ETest.php' => 200.0, 'FTest.php' => 100.0,
    ]);
    // The thresholds off: six files are a selection no shard count speeds up
    // (its longest file is the floor), and this test is about the split.
    $args = ["--timings={$f['timings']}", '--small=0', '--min-gain=0'];
    $shard = fn (int $index): array => array_map('basename', $plan([...$args, (string) $index, '3', $f['dir']])['files']);

    // 600 | 500 | 400, then 300 joins the 400, 200 the 500, 100 the 600:
    // 700 s each. Within a shard the heaviest file comes first, because that
    // is the order paratest hands files to its workers.
    expect($shard(1))->toBe(['ATest.php', 'FTest.php'])
        ->and($shard(2))->toBe(['BTest.php', 'ETest.php'])
        ->and($shard(3))->toBe(['CTest.php', 'DTest.php'])
        ->and($shard(2))->toBe($shard(2));

    expect($plan([...$args, '1', '3', $f['dir']])['log'])
        ->toContain('test shard 1/3: 2 of 6 file(s) of the selection, ~700 s of measured test time (shards: 700 / 700 / 700 s; ~600 s wall on 6 workers for the slowest, ~600 s unsplit)');
});

test('a file the timings do not know weighs the median of the files they do', function () use ($plan, $fixture) {
    $f = $fixture([
        'ATest.php' => 900.0, 'BTest.php' => 500.0, 'CTest.php' => 300.0,
        'NewTest.php' => null,
    ]);
    $result = $plan(["--timings={$f['timings']}", '--small=0', '--min-gain=0', '2', '2', $f['dir']]);

    // Median of 300, 500, 900 is 500: shard 1 takes A (900), shard 2 B (500)
    // and the new file (500), shard 1 C.
    expect(array_map('basename', $result['files']))->toBe(['BTest.php', 'NewTest.php'])
        ->and($result['log'])->toContain('1 file(s) without a timing counted at 500.0 s');
});

test('a selection under four minutes runs whole in shard 1 and the other shards run nothing', function () use ($plan, $fixture) {
    // 10 files of 100 s are ~167 s on six workers: not worth three installs.
    $weights = [];
    foreach (range(0, 9) as $i) {
        $weights["Small{$i}Test.php"] = 100.0;
    }
    $f = $fixture($weights);

    $first = $plan(["--timings={$f['timings']}", '1', '3', $f['dir']]);
    expect($first['files'])->toHaveCount(10)
        ->and($first['log'])->toContain('~167 s on one shard of 6 workers, under the 240 s worth splitting — this shard runs all of it');

    foreach (['2', '3'] as $shard) {
        $other = $plan(["--timings={$f['timings']}", $shard, '3', $f['dir']]);
        expect($other['exit'])->toBe(0)
            ->and($other['files'])->toBe([])
            ->and($other['log'])->toContain('nothing to run here, shard 1 runs all of it');
    }
});

test('a selection held up by one long file runs whole in shard 1: more shards would wait on it just the same', function () use ($plan, $fixture) {
    // ArchitectureTest is in every selection (tests/Unit) and was ~435 s in
    // pipeline 3311. Here: 600 s of one file beside 90 s of others.
    $weights = ['ArchitectureTest.php' => 600.0];
    foreach (range(1, 9) as $i) {
        $weights["Quick{$i}Test.php"] = 10.0;
    }
    $f = $fixture($weights);

    expect($plan(["--timings={$f['timings']}", '1', '3', $f['dir']])['files'])->toHaveCount(10);
    $other = $plan(["--timings={$f['timings']}", '3', '3', $f['dir']]);
    expect($other['files'])->toBe([])
        ->and($other['log'])->toContain('~600 s on one shard and ~600 s split 3 ways (its longest file alone is 600 s), which saves under the 120 s worth splitting — nothing to run here');
});

test('the whole suite is always split, whatever a selection of the same size would get', function () use ($plan) {
    foreach (['1', '2', '3'] as $shard) {
        expect($plan([$shard, '3'])['files'])->not->toBeEmpty();
    }
});

test('without any timings the split is by file count, never everything on one shard', function () use ($plan, $fixture) {
    $f = $fixture(['ATest.php' => null, 'BTest.php' => null, 'CTest.php' => null, 'DTest.php' => null, 'ETest.php' => null]);
    $missing = "--timings={$f['dir']}/no-such-file.json";

    expect($plan([$missing, '1', '3', $f['dir']])['files'])->toHaveCount(2)
        ->and($plan([$missing, '2', '3', $f['dir']])['files'])->toHaveCount(2)
        ->and($plan([$missing, '3', '3', $f['dir']])['files'])->toHaveCount(1)
        ->and($plan([$missing, '1', '3', $f['dir']])['log'])->toContain('balanced by file count');
});

test('a shard that does not exist and a selection without a test file are refused, not planned as empty', function () use ($plan, $fixture) {
    expect($plan(['0', '3'])['exit'])->toBe(2)
        ->and($plan(['--small=soon', '1', '3'])['exit'])->toBe(2)
        ->and($plan(['4', '3'])['exit'])->toBe(2)
        ->and($plan(['one', '3'])['exit'])->toBe(2)
        ->and($plan(['1'])['exit'])->toBe(2);

    $f = $fixture(['Helpers.php' => 1.0]);
    $empty = $plan(['1', '3', $f['dir']]);
    expect($empty['exit'])->toBe(1)
        ->and($empty['files'])->toBe([])
        ->and($empty['log'])->toContain('no test file under');
});

test('the committed timings name project-relative test files in seconds', function () use ($root) {
    $timings = json_decode((string) file_get_contents($root.'/contrib/test-timings.json'), true, flags: JSON_THROW_ON_ERROR);

    expect($timings['files'])->toBeArray()->not->toBeEmpty();
    foreach ($timings['files'] as $path => $seconds) {
        expect($path)->toMatch('#^(tests|app-modules)/[^ ]+Test\.php$#')
            ->and($seconds)->toBeFloat()->toBeGreaterThanOrEqual(0.0);
    }
});

test('the timings generator sums each file\'s testcases and averages a file two reports share', function () use ($root) {
    $dir = sys_get_temp_dir().'/ci-test-timings-'.bin2hex(random_bytes(6));
    mkdir($dir);
    // One shard's report: nested suites (a dataset nests one more level), an
    // absolute path from the runner's checkout, a relative one.
    file_put_contents("{$dir}/shard-1.xml", <<<'XML'
        <?xml version="1.0" encoding="UTF-8"?>
        <testsuites>
          <testsuite name="" tests="4" time="9.5">
            <testsuite name="A" file="tests/Feature/ATest.php" time="4.5">
              <testcase name="one" file="tests/Feature/ATest.php::one" time="4.25"/>
              <testsuite name="A::with data">
                <testcase name="two" file="tests/Feature/ATest.php::two with data set #0" time="0.25"/>
              </testsuite>
            </testsuite>
            <testsuite name="B" file="/builds/konventix/konventix/app-modules/agenda/tests/BTest.php" time="5">
              <testcase name="three" file="/builds/konventix/konventix/app-modules/agenda/tests/BTest.php::three" time="5"/>
            </testsuite>
          </testsuite>
        </testsuites>
        XML);
    // Another run's report that also has ATest.
    file_put_contents("{$dir}/shard-2.xml", <<<'XML'
        <?xml version="1.0" encoding="UTF-8"?>
        <testsuites>
          <testsuite name="A" file="tests/Feature/ATest.php" time="2.5">
            <testcase name="one" file="tests/Feature/ATest.php::one" time="2.5"/>
          </testsuite>
        </testsuites>
        XML);

    $process = new Process(['php', $root.'/contrib/ci-test-timings.php', '--source=pipeline 1', "{$dir}/shard-1.xml", "{$dir}/shard-2.xml"], $root);
    $process->mustRun();
    $timings = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

    expect($timings['source'])->toBe('pipeline 1')
        ->and($timings['files'])->toBe([
            'app-modules/agenda/tests/BTest.php' => 5.0,
            'tests/Feature/ATest.php' => 3.5,
        ])
        ->and($timings['total_seconds'])->toBe(8.5);
});
