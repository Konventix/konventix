<?php

declare(strict_types=1);

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

/*
|--------------------------------------------------------------------------
| A merge request pipeline formats only the files its diff changed (#580)
|--------------------------------------------------------------------------
|
| `verify:format` ran pint and prettier over the whole repository on every
| push: 52 s and 126 s on top of the install. On a merge request whose target
| is not main it now asks `contrib/ci-format-selection.sh` what the diff owes
| them: changed paths in, either the single line `full` or the line `selected`
| followed by the `php <path>` and `prettier <path>` lines to check. Files
| that did not change are as clean as develop left them; what could change
| that for all of them (a formatter's configuration, the stylesheet the
| Tailwind plugin sorts by) answers `full`. A selection that cannot be made is
| never a skipped check: no paths, no diff, a configuration that does not
| parse — the caller runs everything. This test pins the answer, the pint
| configuration that carries the PHP files into pint, and that both stay
| faithful to what the whole-repository run covers.
|
| The diff itself is `contrib/ci-changed-files.sh` (CiChangedFilesTest); the
| driver that strings these together is contrib/ci-format.sh, which runs in the
| pipeline.
|
*/

$selection = function (array $paths, string $trailer = "\n"): array {
    $process = new Process(
        ['bash', dirname(__DIR__, 2).'/contrib/ci-format-selection.sh'],
        dirname(__DIR__, 2),
        input: $paths === [] ? '' : implode("\n", $paths).$trailer,
    );
    $process->mustRun();

    return array_values(array_filter(explode("\n", $process->getOutput()), fn (string $line): bool => $line !== ''));
};

test('a changed PHP file goes to pint and a changed frontend file to prettier', function () use ($selection) {
    expect($selection(['app/Providers/AppServiceProvider.php', 'resources/js/app.ts']))
        ->toBe(['selected', 'php app/Providers/AppServiceProvider.php', 'prettier resources/js/app.ts']);
});

test('the selection is sorted and lists a path once', function () use ($selection) {
    expect($selection(['tests/Unit/B.php', 'app/A.php', 'tests/Unit/B.php']))
        ->toBe(['selected', 'php app/A.php', 'php tests/Unit/B.php']);
});

test('module code and module frontends are covered the way format:check covers them', function () use ($selection) {
    expect($selection([
        'app-modules/commerce/src/Actions/PlaceOrder.php',
        'app-modules/commerce/resources/js/pages/Shop.vue',
        'app-modules/commerce/resources/css/shop.css',
        'app-modules/commerce/resources/lang/de.json',
    ]))->toBe([
        'selected',
        'php app-modules/commerce/src/Actions/PlaceOrder.php',
        'prettier app-modules/commerce/resources/css/shop.css',
        'prettier app-modules/commerce/resources/js/pages/Shop.vue',
        'prettier app-modules/commerce/resources/lang/de.json',
    ]);
});

test('everything under resources is handed to prettier, which skips what it has no parser for or .prettierignore leaves out', function () use ($selection) {
    expect($selection(['resources/views/app.blade.php', 'resources/js/components/ui/button/Button.vue']))
        ->toBe([
            'selected',
            'php resources/views/app.blade.php',
            'prettier resources/js/components/ui/button/Button.vue',
            'prettier resources/views/app.blade.php',
        ]);
});

test('paths outside what format:check covers select nothing for prettier', function () use ($selection) {
    expect($selection([
        'docs/decisions/0001-brand-not-tenant.md',
        '.gitlab-ci.yml',
        'contrib/ci-format.sh',
        'app-modules/commerce/package.json',
        'app-modules/commerce/src/Frontend/legacy.ts',
        'app-modules/commerce/resources/views/mail.blade.php.stub',
        'app-modules/commerce/resources/js/pages/Notes.md',
        'lang/de.json',
        'vite.config.ts',
        'Dockerfile',
    ]))->toBe(['selected']);
});

test('a path with resources deeper in the module than the module root is not a module frontend', function () use ($selection) {
    expect($selection(['app-modules/commerce/src/resources/js/odd.ts']))->toBe(['selected']);
});

test('a merge request that only deletes files is a selection with nothing left to check, not a full run', function () use ($selection) {
    // The caller drops paths that no longer exist; the list still names them.
    expect($selection(['app/Gone.php']))->toBe(['selected', 'php app/Gone.php']);
});

test('a change to a formatter configuration runs the full check', function () use ($selection) {
    foreach ([
        'pint.json',
        'composer.json',
        'composer.lock',
        'package.json',
        'package-lock.json',
        '.prettierrc',
        '.prettierrc.json',
        'prettier.config.js',
        '.prettierignore',
        '.editorconfig',
        'app-modules/commerce/.prettierrc',
        'app-modules/commerce/resources/.editorconfig',
        'app-modules/commerce/.prettierignore',
        'app-modules/commerce/pint.json',
    ] as $path) {
        expect($selection([$path]))->toBe(['full'], $path);
    }
});

test('the stylesheet the Tailwind plugin sorts classes by runs the full check', function () use ($selection) {
    expect($selection(['resources/css/app.css']))->toBe(['full']);
});

test('one configuration file among ordinary changes still runs the full check', function () use ($selection) {
    expect($selection(['app/A.php', 'resources/js/app.ts', 'composer.lock']))->toBe(['full']);
});

test('the module manifests are not formatter configuration', function () use ($selection) {
    expect($selection(['app-modules/commerce/composer.json']))->toBe(['selected']);
});

test('no changed paths run the full check', function () use ($selection) {
    expect($selection([]))->toBe(['full']);
    expect($selection(['', '']))->toBe(['full']);
});

test('the last path counts even without a trailing newline', function () use ($selection) {
    expect($selection(['app/A.php', 'pint.json'], ''))->toBe(['full']);
    expect($selection(['app/A.php'], ''))->toBe(['selected', 'php app/A.php']);
});

test('the reason goes to stderr, not into the answer', function () {
    $run = function (string $input): Process {
        $process = new Process(['bash', dirname(__DIR__, 2).'/contrib/ci-format-selection.sh'], dirname(__DIR__, 2), input: $input);
        $process->mustRun();

        return $process;
    };

    $full = $run("pint.json\n");
    expect($full->getOutput())->toBe("full\n")
        ->and($full->getErrorOutput())->toContain('format selection: full check (pint.json configures the formatters)');

    $selected = $run("app/A.php\napp/B.php\nresources/js/app.ts\n");
    expect($selected->getOutput())->toBe("selected\nphp app/A.php\nphp app/B.php\nprettier resources/js/app.ts\n")
        ->and($selected->getErrorOutput())->toContain('format selection: pint 2 file(s), prettier 1 file(s)');
});

test('the prettier scope is what the format:check script covers', function () {
    // contrib/ci-format-selection.sh copies these two globs. If format:check
    // changes, so must the selection, or a merge request would skip files the
    // whole-repository run checks.
    $scripts = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/package.json'), true, 512, JSON_THROW_ON_ERROR)['scripts'];

    expect($scripts['format:check'])
        ->toBe('prettier --check resources/ "app-modules/*/resources/**/*.{ts,tsx,vue,js,css,json}"');
});

test('every file the formatters are configured by is a reason for the full check', function () use ($selection) {
    // Prettier reads these from the repository root; one of them added
    // later has to be added to the selection too.
    $root = dirname(__DIR__, 2);
    $present = array_map('basename', array_merge(
        glob($root.'/.prettierrc*') ?: [],
        glob($root.'/prettier.config.*') ?: [],
        glob($root.'/.prettierignore') ?: [],
        glob($root.'/.editorconfig') ?: [],
        glob($root.'/pint.json') ?: [],
    ));

    expect($present)->not->toBeEmpty();
    foreach ($present as $path) {
        expect($selection([$path]))->toBe(['full'], $path);
    }
});

/*
|--------------------------------------------------------------------------
| The pint configuration
|--------------------------------------------------------------------------
*/

$pintConfig = function (array $paths): Process {
    $process = new Process(
        ['bash', dirname(__DIR__, 2).'/contrib/ci-pint-config.sh'],
        dirname(__DIR__, 2),
        input: $paths === [] ? '' : implode("\n", $paths)."\n",
    );
    $process->run();

    return $process;
};

test('the pint configuration is pint.json plus one pattern that excludes every other path', function () use ($pintConfig) {
    $process = $pintConfig(['app/Providers/AppServiceProvider.php', 'tests/Unit/A#B.php']);
    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());

    $config = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
    $own = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/pint.json'), true, 512, JSON_THROW_ON_ERROR);

    expect($config['notPath'])->toBe(['#^(?!(?:app/Providers/AppServiceProvider\.php|tests/Unit/A\#B\.php)$)#']);
    unset($config['notPath']);
    expect($config)->toBe($own);
});

test('the pattern excludes every path but the given ones, and not a file that merely ends or starts like one', function () use ($pintConfig) {
    $config = json_decode($pintConfig(['app/A.php', 'app/B.php'])->getOutput(), true, 512, JSON_THROW_ON_ERROR);
    [$pattern] = $config['notPath'];

    // notPath: a match means "leave this file out".
    expect(preg_match($pattern, 'app/A.php'))->toBe(0)
        ->and(preg_match($pattern, 'app/B.php'))->toBe(0)
        ->and(preg_match($pattern, 'lib/app/A.php'))->toBe(1)
        ->and(preg_match($pattern, 'app/A.php.bak'))->toBe(1)
        ->and(preg_match($pattern, 'app/AxPhp'))->toBe(1)
        ->and(preg_match($pattern, 'app/C.php'))->toBe(1);
});

test('asked for no paths the pint configuration script refuses rather than write a pattern that excludes everything', function () use ($pintConfig) {
    $process = $pintConfig([]);

    expect($process->isSuccessful())->toBeFalse()
        ->and($process->getOutput())->toBe('');
});

test('more paths than one pattern can hold are refused, because pint dies on a regular expression that is too large', function () use ($pintConfig) {
    $paths = array_map(fn (int $i): string => sprintf('app-modules/commerce/src/Actions/Orders/PlaceOrderNumber%04d.php', $i), range(1, 400));
    $process = $pintConfig($paths);

    expect($process->isSuccessful())->toBeFalse()
        ->and($process->getOutput())->toBe('')
        ->and($process->getErrorOutput())->toContain('400 paths do not fit one pattern');

    expect($pintConfig(array_slice($paths, 0, 200))->isSuccessful())->toBeTrue();
});

test('a notPath of the repository\'s own is kept beside the narrowing', function () {
    // The script reads pint.json from the repository it sits in: give it one.
    $directory = sys_get_temp_dir().'/ci-pint-config-'.bin2hex(random_bytes(4));
    $filesystem = new Filesystem;
    $filesystem->copy(dirname(__DIR__, 2).'/contrib/ci-pint-config.sh', $directory.'/contrib/ci-pint-config.sh');
    $filesystem->dumpFile($directory.'/pint.json', json_encode(['preset' => 'laravel', 'notPath' => ['#^legacy/#']], JSON_THROW_ON_ERROR));

    try {
        $process = new Process(['bash', $directory.'/contrib/ci-pint-config.sh'], $directory, input: "app/A.php\n");
        $process->mustRun();

        expect(json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR)['notPath'])
            ->toBe(['#^legacy/#', '#^(?!(?:app/A\\.php)$)#']);
    } finally {
        $filesystem->remove($directory);
    }
});

test('pint checks the selected files and leaves out what its configuration excludes, as the whole-repository run does', function () use ($pintConfig) {
    // The reason for narrowing through the configuration: handed
    // `storage/app/x.php` or a blade view as arguments, pint checks them. And
    // `path` is not an option pint reads, so a filter written that way selects
    // nothing: NotSelected.php below is the control for both.
    $unformatted = "<?php\n\$a=1;\n";
    $directory = sys_get_temp_dir().'/ci-format-'.bin2hex(random_bytes(4));
    $filesystem = new Filesystem;

    try {
        foreach (['app/Selected.php', 'app/NotSelected.php', 'storage/app/Excluded.php', 'resources/views/page.blade.php'] as $file) {
            $filesystem->dumpFile($directory.'/'.$file, $unformatted);
        }

        $process = $pintConfig(['app/Selected.php', 'storage/app/Excluded.php', 'resources/views/page.blade.php']);
        expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());
        $filesystem->dumpFile($directory.'/pint.selection.json', $process->getOutput());

        $pint = new Process(
            [PHP_BINARY, dirname(__DIR__, 2).'/vendor/bin/pint', '--test', '--format=json', '--config='.$directory.'/pint.selection.json'],
            $directory,
        );
        $pint->run();
        $result = json_decode($pint->getOutput(), true, 512, JSON_THROW_ON_ERROR);

        // pint's JSON names the files `name` in a pipeline and `path` when it
        // detects an AI agent running it; either way one file, the selected one.
        $reported = array_map(fn (array $file): string => (string) ($file['path'] ?? $file['name'] ?? ''), $result['files'] ?? []);

        expect($reported)->toHaveCount(1)
            ->and($reported[0])->toEndWith('app/Selected.php');
    } finally {
        $filesystem->remove($directory);
    }
});

/*
|--------------------------------------------------------------------------
| Which pipeline may check less (#583's contract)
|--------------------------------------------------------------------------
|
| A merge request has two pipelines: the review, which is bounded, and the merge
| train, which is the verdict on the tree that lands. `contrib/ci-format.sh`
| does less only when PIPELINE_ROLE is exactly `review` and
| REVIEW_PIPELINE_DEPTH is not `full`, and never looks at the event type. The
| driver's `--decide` flag logs the decision and prints it without running a
| formatter, against a throwaway repository holding copies of the scripts.
|
*/

$withDriver = function (callable $test): void {
    $directory = sys_get_temp_dir().'/ci-format-driver-'.bin2hex(random_bytes(4));
    $filesystem = new Filesystem;
    foreach (['ci-format.sh', 'ci-changed-files.sh', 'ci-format-selection.sh'] as $script) {
        $filesystem->copy(dirname(__DIR__, 2).'/contrib/'.$script, $directory.'/contrib/'.$script);
    }
    $filesystem->dumpFile($directory.'/app/A.php', "one\n");

    $git = function (string ...$arguments) use ($directory): string {
        $process = new Process(['git', '-c', 'user.name=CI', '-c', 'user.email=ci@example.test', '-c', 'init.defaultBranch=main', ...$arguments], $directory);
        $process->mustRun();

        return trim($process->getOutput());
    };

    try {
        $git('init', '--quiet');
        $git('add', '.');
        $git('commit', '--quiet', '-m', 'base');
        $base = $git('rev-parse', 'HEAD');
        $filesystem->dumpFile($directory.'/app/A.php', "two\n");
        $filesystem->dumpFile($directory.'/resources/js/app.ts', "ts\n");
        $git('add', '.');
        $git('commit', '--quiet', '-m', 'change');

        $test($directory, $base, $filesystem, $git);
    } finally {
        $filesystem->remove($directory);
    }
};

$decide = function (string $directory, array $environment): Process {
    // Nothing of the pipeline running this test may leak in: set or unset every variable the driver reads.
    $process = new Process(
        ['bash', $directory.'/contrib/ci-format.sh', '--decide'],
        $directory,
        array_merge([
            'CI_PIPELINE_SOURCE' => false,
            'PIPELINE_ROLE' => false,
            'REVIEW_PIPELINE_DEPTH' => false,
            'CI_MERGE_REQUEST_TARGET_BRANCH_NAME' => false,
            'CI_MERGE_REQUEST_DIFF_BASE_SHA' => false,
        ], $environment),
    );
    $process->run();

    return $process;
};

test('the review of a merge request into develop checks only what changed', function () use ($withDriver, $decide) {
    $withDriver(function (string $directory, string $base) use ($decide) {
        $process = $decide($directory, [
            'CI_PIPELINE_SOURCE' => 'merge_request_event',
            'PIPELINE_ROLE' => 'review',
            'REVIEW_PIPELINE_DEPTH' => 'light',
            'CI_MERGE_REQUEST_TARGET_BRANCH_NAME' => 'develop',
            'CI_MERGE_REQUEST_DIFF_BASE_SHA' => $base,
        ]);

        expect($process->isSuccessful())->toBeTrue($process->getErrorOutput())
            ->and($process->getOutput())->toContain('format selection: review of a merge request, diff against '.$base)
            ->and($process->getOutput())->toContain('decision selected')
            ->and($process->getErrorOutput())->toContain('format selection: pint 1 file(s), prettier 1 file(s)');
    });
});

test('a depth that is not set counts as light, as it does for the Pest selection', function () use ($withDriver, $decide) {
    $withDriver(function (string $directory, string $base) use ($decide) {
        $process = $decide($directory, [
            'CI_PIPELINE_SOURCE' => 'merge_request_event',
            'PIPELINE_ROLE' => 'review',
            'CI_MERGE_REQUEST_TARGET_BRANCH_NAME' => 'develop',
            'CI_MERGE_REQUEST_DIFF_BASE_SHA' => $base,
        ]);

        expect($process->getOutput())->toContain('decision selected');
    });
});

test('every role but review runs the whole check, the merge train included and whatever the event type', function () use ($withDriver, $decide) {
    $withDriver(function (string $directory, string $base) use ($decide) {
        foreach (['train', 'push', '', 'merge_train', 'something-new'] as $role) {
            $process = $decide($directory, [
                'CI_PIPELINE_SOURCE' => 'merge_request_event',
                'PIPELINE_ROLE' => $role,
                'REVIEW_PIPELINE_DEPTH' => 'light',
                'CI_MERGE_REQUEST_TARGET_BRANCH_NAME' => 'develop',
                'CI_MERGE_REQUEST_DIFF_BASE_SHA' => $base,
                'CI_MERGE_REQUEST_EVENT_TYPE' => 'merged_result',
            ]);

            expect($process->getOutput())->toContain('decision full')
                ->and($process->getOutput())->toContain('only the review is bounded');
        }

        // No role at all: a local run, or a pipeline from before the roles existed.
        $process = $decide($directory, [
            'CI_PIPELINE_SOURCE' => 'merge_request_event',
            'CI_MERGE_REQUEST_TARGET_BRANCH_NAME' => 'develop',
            'CI_MERGE_REQUEST_DIFF_BASE_SHA' => $base,
        ]);
        expect($process->getOutput())->toContain('decision full')->and($process->getOutput())->toContain('pipeline role unset');
    });
});

test('a review with REVIEW_PIPELINE_DEPTH full is the train again', function () use ($withDriver, $decide) {
    $withDriver(function (string $directory, string $base) use ($decide) {
        $process = $decide($directory, [
            'CI_PIPELINE_SOURCE' => 'merge_request_event',
            'PIPELINE_ROLE' => 'review',
            'REVIEW_PIPELINE_DEPTH' => 'full',
            'CI_MERGE_REQUEST_TARGET_BRANCH_NAME' => 'develop',
            'CI_MERGE_REQUEST_DIFF_BASE_SHA' => $base,
        ]);

        expect($process->getOutput())->toContain('decision full')
            ->and($process->getOutput())->toContain('REVIEW_PIPELINE_DEPTH is full');
    });
});

test('a merge request into main and a push run the whole check, review or not', function () use ($withDriver, $decide) {
    $withDriver(function (string $directory, string $base) use ($decide) {
        $into_main = $decide($directory, [
            'CI_PIPELINE_SOURCE' => 'merge_request_event',
            'PIPELINE_ROLE' => 'review',
            'REVIEW_PIPELINE_DEPTH' => 'light',
            'CI_MERGE_REQUEST_TARGET_BRANCH_NAME' => 'main',
            'CI_MERGE_REQUEST_DIFF_BASE_SHA' => $base,
        ]);
        expect($into_main->getOutput())->toContain('decision full')->and($into_main->getOutput())->toContain('merge request into main');

        // A push pipeline can carry a stale base sha only by mistake; it still never selects.
        $push = $decide($directory, [
            'CI_PIPELINE_SOURCE' => 'push',
            'PIPELINE_ROLE' => 'review',
            'CI_MERGE_REQUEST_DIFF_BASE_SHA' => $base,
        ]);
        expect($push->getOutput())->toContain('decision full')->and($push->getOutput())->toContain('a push, not a merge request');
    });
});

test('a review whose diff cannot be computed, or touches a formatter configuration, runs the whole check', function () use ($withDriver, $decide) {
    $withDriver(function (string $directory, string $base, Filesystem $filesystem, Closure $git) use ($decide) {
        $review = [
            'CI_PIPELINE_SOURCE' => 'merge_request_event',
            'PIPELINE_ROLE' => 'review',
            'REVIEW_PIPELINE_DEPTH' => 'light',
            'CI_MERGE_REQUEST_TARGET_BRANCH_NAME' => 'develop',
        ];

        $noBase = $decide($directory, $review);
        expect($noBase->getOutput())->toContain('decision full')
            ->and($noBase->getOutput())->toContain('the merge request diff could not be computed');

        $filesystem->dumpFile($directory.'/pint.json', "{}\n");
        $git('add', '.');
        $git('commit', '--quiet', '-m', 'config');

        $configChanged = $decide($directory, $review + ['CI_MERGE_REQUEST_DIFF_BASE_SHA' => $base]);
        expect($configChanged->getOutput())->toContain('decision full')
            ->and($configChanged->getErrorOutput())->toContain('pint.json configures the formatters');
    });
});

test('the driver never looks at the merge train event type', function () {
    $driver = (string) file_get_contents(dirname(__DIR__, 2).'/contrib/ci-format.sh');
    $code = implode("\n", array_filter(explode("\n", $driver), fn (string $line): bool => ! str_starts_with(ltrim($line), '#')));

    expect($code)->not->toContain('CI_MERGE_REQUEST_EVENT_TYPE')->and($code)->not->toContain('merge_train');
});

test('the generated-types freshness step runs after the formatters, whatever the selection chose', function () {
    // #579: `php artisan typescript:transform`, then the committed types must be unchanged.
    // It is its own script entry of the job, so the selection (which lives in
    // contrib/ci-format.sh) cannot skip it, and it does not read what the selection chose.
    $pipeline = Yaml::parseFile(dirname(__DIR__, 2).'/.gitlab-ci.yml', Yaml::PARSE_CUSTOM_TAGS);
    $script = array_map('strval', $pipeline['verify:format']['script']);

    $formatters = array_search('bash contrib/ci-format.sh', $script, true);
    $transform = array_search('php artisan typescript:transform', $script, true);
    $freshness = array_values(array_filter(array_keys($script), fn (int $index): bool => str_contains($script[$index], 'git status --porcelain -- resources/js/types/generated')));

    expect($formatters)->toBeInt()
        ->and($transform)->toBeInt()->toBeGreaterThan($formatters)
        ->and($freshness)->not->toBeEmpty()
        ->and($freshness[0])->toBeGreaterThan($transform);

    $driver = (string) file_get_contents(dirname(__DIR__, 2).'/contrib/ci-format.sh');
    expect($driver)->not->toContain('typescript');
});
