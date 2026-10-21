<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

/*
|--------------------------------------------------------------------------
| A merge request pipeline runs only the tests its diff can have broken (#565)
|--------------------------------------------------------------------------
|
| `test:php` on a merge request into develop asks `contrib/ci-test-selection.sh`
| which Pest directories to run: changed paths in, either the single line
| `full` or the sorted, unique test directories out. It builds on
| `contrib/verify-plan.sh` (see VerifyPlanTest) and adds the rules a pipeline
| needs that a local run does not: a path no plan rule covers is never allowed
| to skip a test, `tests/Unit` always runs because the architecture test lives
| there, and an empty diff is a diff nobody computed. develop and main never
| ask — they run everything. This test pins the answer.
|
| A merge request has two pipelines, the review and the merge train (#583),
| and the review never answers `full`: where the answer would be `full` it
| names a bounded set (`PIPELINE_ROLE=review`), because the train runs the
| whole suite on the tree that lands on develop anyway. The pipeline's own
| environment says `PIPELINE_ROLE=review` when this very test runs in one, so
| the helper below clears both variables unless a test sets them.
|
| `php artisan test --parallel` takes one path, so the directories the
| selection names reach the runner as a copy of phpunit.xml with one suite of
| them (`contrib/ci-test-config.sh`); the last tests pin that copy.
|
*/

$selection = function (array $paths, string $trailer = "\n", array $env = []): array {
    $process = new Process(
        ['bash', dirname(__DIR__, 2).'/contrib/ci-test-selection.sh'],
        dirname(__DIR__, 2),
        // `false` unsets an inherited variable: this test runs inside a
        // review pipeline, whose PIPELINE_ROLE must not reach the script.
        env: [...['PIPELINE_ROLE' => false, 'REVIEW_PIPELINE_DEPTH' => false], ...$env],
        input: $paths === [] ? '' : implode("\n", $paths).$trailer,
    );
    $process->mustRun();

    return array_values(array_filter(explode("\n", $process->getOutput()), fn (string $line): bool => $line !== ''));
};

test('a change inside one module runs that module\'s tests and the unit suite', function () use ($selection) {
    expect($selection(['app-modules/commerce/src/Actions/PlaceOrder.php']))
        ->toBe(['app-modules/commerce/tests', 'tests/Unit']);
});

test('several modules each run once', function () use ($selection) {
    expect($selection([
        'app-modules/identity/src/Models/User.php',
        'app-modules/commerce/src/Actions/PlaceOrder.php',
        'app-modules/commerce/tests/Feature/PlaceOrderTest.php',
    ]))->toBe(['app-modules/commerce/tests', 'app-modules/identity/tests', 'tests/Unit']);
});

test('app code runs the root suites', function () use ($selection) {
    expect($selection(['app/Providers/AppServiceProvider.php']))->toBe(['tests/Feature', 'tests/Unit']);
});

test('the platform module is shared ground, so the whole suite runs', function () use ($selection) {
    expect($selection(['app-modules/platform/src/Brands/BrandContext.php']))->toBe(['full']);
    expect($selection(['app-modules/commerce/src/Actions/PlaceOrder.php', 'app-modules/platform/src/Brands/BrandContext.php']))
        ->toBe(['full']);
});

test('config, routes, database, the lockfile and the test bootstrap run the whole suite', function () use ($selection) {
    foreach ([
        'config/app.php',
        'routes/web.php',
        'database/migrations/2026_01_01_000000_x.php',
        'composer.lock',
        'composer.json',
        'phpunit.xml',
        'tests/TestCase.php',
        'tests/Pest.php',
    ] as $path) {
        expect($selection([$path]))->toBe(['full'], $path);
    }
});

test('a path no verify-plan rule covers runs the whole suite', function () use ($selection) {
    foreach ([
        'bootstrap/app.php',
        'Dockerfile',
        '.gitlab-ci.yml',
        'frankenphp/Caddyfile',
        'docker/php.ini',
        'package.json',
        'package-lock.json',
        'vite.config.ts',
        'tests/Helpers.php',
    ] as $path) {
        expect($selection([$path]))->toBe(['full'], $path);
    }
});

test('one unmapped path among mapped ones still runs the whole suite', function () use ($selection) {
    expect($selection([
        'app-modules/commerce/src/Actions/PlaceOrder.php',
        'bootstrap/app.php',
    ]))->toBe(['full']);
});

test('the last path counts even without a trailing newline', function () use ($selection) {
    expect($selection(['app-modules/commerce/src/Actions/PlaceOrder.php', 'config/app.php'], ''))->toBe(['full']);
    expect($selection(['app-modules/commerce/src/Actions/PlaceOrder.php'], ''))->toBe(['app-modules/commerce/tests', 'tests/Unit']);
});

test('documentation selects nothing by itself, beside a module change or alone', function () use ($selection) {
    $docs = ['docs/decisions/0001-brand-not-tenant.md', '.ai/rules/ci.md', 'CLAUDE.md', 'README.md', 'LICENSE', 'app-modules/platform/SPEC.md', 'app-modules/commerce/TODO.md'];

    expect($selection([...$docs, 'app-modules/commerce/src/Actions/PlaceOrder.php']))
        ->toBe(['app-modules/commerce/tests', 'tests/Unit']);
    expect($selection($docs))->toBe(['tests/Unit']);
});

test('frontend sources alone leave vitest to test:js and run only the unit suite', function () use ($selection) {
    expect($selection(['resources/js/components/AppLogo.vue']))->toBe(['tests/Unit']);
    expect($selection(['app-modules/commerce/resources/js/pages/Shop.vue']))
        ->toBe(['app-modules/commerce/tests', 'tests/Unit']);
});

test('blade views run the root feature suite', function () use ($selection) {
    expect($selection(['resources/views/app.blade.php']))->toBe(['tests/Feature', 'tests/Unit']);
});

test('the verification scripts are covered by the unit suite', function () use ($selection) {
    expect($selection(['contrib/ci-test-selection.sh', 'contrib/verify-plan.sh']))->toBe(['tests/Unit']);
});

test('a module with no directory left is dropped, the unit suite stays', function () use ($selection) {
    expect($selection(['app-modules/no-such-module/src/Gone.php']))->toBe(['tests/Unit']);
    expect($selection(['app-modules/no-such-module/src/Gone.php', 'app-modules/commerce/src/Actions/PlaceOrder.php']))
        ->toBe(['app-modules/commerce/tests', 'tests/Unit']);
});

test('no changed paths run the whole suite', function () use ($selection) {
    expect($selection([]))->toBe(['full']);
    expect($selection(['', '']))->toBe(['full']);
});

test('the reason for a full run goes to stderr, not into the answer', function () {
    $process = new Process(
        ['bash', dirname(__DIR__, 2).'/contrib/ci-test-selection.sh'],
        dirname(__DIR__, 2),
        env: ['PIPELINE_ROLE' => false, 'REVIEW_PIPELINE_DEPTH' => false],
        input: "bootstrap/app.php\n",
    );
    $process->mustRun();

    expect($process->getOutput())->toBe("full\n")
        ->and($process->getErrorOutput())->toContain('test selection: full suite (bootstrap/app.php is not covered');
});

$config = function (array $directories): Process {
    $process = new Process(['bash', dirname(__DIR__, 2).'/contrib/ci-test-config.sh', ...$directories], dirname(__DIR__, 2));
    $process->run();

    return $process;
};

test('the selected directories become one suite of a copy of phpunit.xml', function () use ($config) {
    $process = $config(['app-modules/commerce/tests', 'tests/Unit']);
    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());

    $copy = simplexml_load_string($process->getOutput());
    $original = simplexml_load_file(dirname(__DIR__, 2).'/phpunit.xml');

    expect($copy->testsuites->testsuite)->toHaveCount(1)
        ->and((string) $copy->testsuites->testsuite['name'])->toBe('Selection')
        ->and(array_map('strval', iterator_to_array($copy->testsuites->testsuite->directory, false)))
        ->toBe(['app-modules/commerce/tests', 'tests/Unit']);

    // Everything but the suites is phpunit.xml's own: the environment
    // overrides the suite depends on, the source filter, the excluded groups.
    foreach (['groups', 'source', 'php'] as $section) {
        expect($copy->{$section}->asXML())->toBe($original->{$section}->asXML(), $section);
    }
    expect((string) $copy['bootstrap'])->toBe((string) $original['bootstrap']);
});

test('a shard\'s test files become <file> entries of the one suite, in the order given', function () use ($config) {
    // contrib/ci-test-shard.php hands its files heaviest first, and paratest
    // gives them to its workers in this order (#582).
    $process = $config(['tests/Unit/CiTestShardTest.php', 'tests/Unit/CiTestSelectionTest.php', 'app-modules/commerce/tests']);
    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());

    $suite = simplexml_load_string($process->getOutput())->testsuites->testsuite;

    expect(array_map('strval', iterator_to_array($suite->file, false)))
        ->toBe(['tests/Unit/CiTestShardTest.php', 'tests/Unit/CiTestSelectionTest.php'])
        ->and(array_map('strval', iterator_to_array($suite->directory, false)))->toBe(['app-modules/commerce/tests']);
});

test('asked for no directories the config script refuses rather than writing a suite that runs nothing', function () use ($config) {
    $process = $config([]);

    expect($process->isSuccessful())->toBeFalse()
        ->and($process->getOutput())->toBe('');
});

test('documentation the suite reads runs the whole suite', function () use ($selection) {
    expect($selection(['docs/operations.md']))->toBe(['full']);
    expect($selection(['docs/api/openapi.json', 'app-modules/commerce/src/Actions/PlaceOrder.php']))->toBe(['full']);
});

test('a module route, demo seeder or dry-run list change also runs the root feature suite, where the dry run renders every console screen', function () use ($selection) {
    expect($selection(['app-modules/commerce/routes/admin/commerce.php']))
        ->toBe(['app-modules/commerce/tests', 'tests/Feature', 'tests/Unit']);
    expect($selection(['app-modules/commerce/database/seeders/CommerceDemoSeeder.php']))
        ->toBe(['app-modules/commerce/tests', 'tests/Feature', 'tests/Unit']);
    expect($selection(['app-modules/commerce/tests/dry-run.php']))
        ->toBe(['app-modules/commerce/tests', 'tests/Feature', 'tests/Unit']);
});

test('the root catalogues and .env.example run the root suites, not everything', function () use ($selection) {
    expect($selection(['lang/de.json']))->toBe(['tests/Feature', 'tests/Unit']);
    expect($selection(['.env.example', 'app-modules/commerce/src/Actions/PlaceOrder.php']))
        ->toBe(['app-modules/commerce/tests', 'tests/Feature', 'tests/Unit']);
});

test("platform's frontend and catalogue run platform and the root suites, its PHP still runs everything", function () use ($selection) {
    expect($selection(['app-modules/platform/resources/js/components/AppFooter.vue', 'app-modules/platform/lang/de.json']))
        ->toBe(['app-modules/platform/tests', 'tests/Feature', 'tests/Unit']);
    expect($selection(['app-modules/platform/src/Caching/BrandCache.php']))->toBe(['full']);
});

/*
|--------------------------------------------------------------------------
| The review pipeline is bounded, the merge train is not (#583)
|--------------------------------------------------------------------------
*/

$review = ['PIPELINE_ROLE' => 'review'];

test('a review runs the bounded set where the whole suite would be owed, and the train runs the whole suite', function () use ($selection, $review) {
    // The platform module is shared ground: the train runs everything, the
    // review runs platform's own tests (the plan's fast answer) and the root suites.
    $platform = ['app-modules/platform/src/Brands/BrandContext.php'];
    expect($selection($platform, "\n", ['PIPELINE_ROLE' => 'train']))->toBe(['full'])
        ->and($selection($platform, "\n", $review))->toBe(['app-modules/platform/tests', 'tests/Feature', 'tests/Unit']);

    // Config and the like: the plan names the root suites beside `full`.
    expect($selection(['config/app.php'], "\n", ['PIPELINE_ROLE' => 'train']))->toBe(['full'])
        ->and($selection(['config/app.php'], "\n", $review))->toBe(['tests/Feature', 'tests/Unit']);
});

test('a review keeps the touched modules beside the bounded set', function () use ($selection, $review) {
    expect($selection([
        'app-modules/commerce/src/Actions/PlaceOrder.php',
        'app-modules/identity/src/Models/User.php',
        'database/migrations/2026_01_01_000000_x.php',
    ], "\n", $review))->toBe([
        'app-modules/commerce/tests',
        'app-modules/identity/tests',
        'tests/Feature',
        'tests/Unit',
    ]);
});

test('a path no rule covers is bounded in a review and the whole suite in a train', function () use ($selection, $review) {
    foreach (['.gitlab-ci.yml', 'Dockerfile', 'bootstrap/app.php', 'package.json', 'vite.config.ts'] as $path) {
        expect($selection([$path], "\n", ['PIPELINE_ROLE' => 'train']))->toBe(['full'], $path)
            ->and($selection([$path], "\n", $review))->toBe(['tests/Feature', 'tests/Unit'], $path);
    }
    expect($selection(['app-modules/commerce/src/Actions/PlaceOrder.php', 'bootstrap/app.php'], "\n", $review))
        ->toBe(['app-modules/commerce/tests', 'tests/Feature', 'tests/Unit']);
});

test('documentation the suite reads is bounded in a review too', function () use ($selection, $review) {
    expect($selection(['docs/operations.md'], "\n", $review))->toBe(['tests/Feature', 'tests/Unit']);
    expect($selection(['docs/api/openapi.json', 'app-modules/commerce/src/Actions/PlaceOrder.php'], "\n", $review))
        ->toBe(['app-modules/commerce/tests', 'tests/Feature', 'tests/Unit']);
});

test('a review that was narrow already stays exactly as narrow', function () use ($selection, $review) {
    expect($selection(['app-modules/commerce/src/Actions/PlaceOrder.php'], "\n", $review))
        ->toBe(['app-modules/commerce/tests', 'tests/Unit']);
    expect($selection(['docs/decisions/0001-brand-not-tenant.md'], "\n", $review))->toBe(['tests/Unit']);
    expect($selection(['app-modules/commerce/routes/admin/commerce.php'], "\n", $review))
        ->toBe(['app-modules/commerce/tests', 'tests/Feature', 'tests/Unit']);
});

test('an empty diff is the whole suite in a review too: nobody computed it', function () use ($selection, $review) {
    expect($selection([], "\n", $review))->toBe(['full']);
});

test('only the review is bounded: the train, a push and a local run are not', function () use ($selection) {
    foreach ([['PIPELINE_ROLE' => 'train'], ['PIPELINE_ROLE' => 'push'], ['PIPELINE_ROLE' => 'something-new'], []] as $env) {
        expect($selection(['config/app.php'], "\n", $env))->toBe(['full'], json_encode($env));
    }
});

test('REVIEW_PIPELINE_DEPTH=full makes the review the train again', function () use ($selection) {
    expect($selection(['config/app.php'], "\n", ['PIPELINE_ROLE' => 'review', 'REVIEW_PIPELINE_DEPTH' => 'full']))->toBe(['full']);
    expect($selection(['config/app.php'], "\n", ['PIPELINE_ROLE' => 'review', 'REVIEW_PIPELINE_DEPTH' => 'light']))
        ->toBe(['tests/Feature', 'tests/Unit']);
});

test('the log says which pipeline asked and what the train will add', function () {
    $process = new Process(
        ['bash', dirname(__DIR__, 2).'/contrib/ci-test-selection.sh'],
        dirname(__DIR__, 2),
        env: ['PIPELINE_ROLE' => 'review', 'REVIEW_PIPELINE_DEPTH' => false],
        input: "bootstrap/app.php\n",
    );
    $process->mustRun();

    expect($process->getOutput())->toBe("tests/Feature\ntests/Unit\n")
        ->and($process->getErrorOutput())
        ->toContain('test selection: pipeline role review (bounded: the merge train runs the whole suite)')
        ->and($process->getErrorOutput())
        ->toContain('review pipeline, bounded: the merge train runs the whole suite, because bootstrap/app.php is not covered by contrib/verify-plan.sh');
});

test('.gitlab-ci.yml gives a merge request the review role only for the two review event types', function () {
    $workflow = Yaml::parseFile(dirname(__DIR__, 2).'/.gitlab-ci.yml', Yaml::PARSE_CUSTOM_TAGS)['workflow']['rules'];
    $roleOf = fn (array $rule): ?string => $rule['variables']['PIPELINE_ROLE'] ?? null;

    $reviews = array_values(array_filter($workflow, fn (array $rule): bool => $roleOf($rule) === 'review'));
    $trains = array_values(array_filter($workflow, fn (array $rule): bool => $roleOf($rule) === 'train'));

    // Every rule that grants the light role names exactly the two review types
    // (and no auto-cancel: a review lets every job finish).
    expect($reviews)->not->toBeEmpty();
    foreach ($reviews as $rule) {
        expect($rule['if'])->toContain('$CI_MERGE_REQUEST_EVENT_TYPE == "merged_result"')
            ->and($rule['if'])->toContain('$CI_MERGE_REQUEST_EVENT_TYPE == "detached"')
            ->and(substr_count($rule['if'], '$CI_MERGE_REQUEST_EVENT_TYPE'))->toBe(2)
            ->and($rule)->not->toHaveKey('auto_cancel');
    }

    // The strict role is the fall-through: a merge request pipeline that no
    // review rule above claimed — a third event type, an empty variable — is a
    // train, and a train fails fast.
    expect($trains)->not->toBeEmpty();
    foreach ($trains as $rule) {
        expect($rule['auto_cancel']['on_job_failure'])->toBe('all');
    }
    $fallThroughAt = array_key_first(array_filter(
        $workflow,
        fn (array $rule): bool => $roleOf($rule) === 'train' && ! isset($rule['variables']['PIPELINE_SHAPE']),
    ));
    expect($workflow[$fallThroughAt]['if'])->toBe('$CI_PIPELINE_SOURCE == "merge_request_event"');

    // ...and it comes after every review rule, or it would swallow them.
    foreach ($workflow as $at => $rule) {
        if ($roleOf($rule) === 'review') {
            expect($at)->toBeLessThan($fallThroughAt);
        }
    }
});
