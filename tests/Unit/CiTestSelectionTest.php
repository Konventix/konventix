<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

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
| `php artisan test --parallel` takes one path, so the directories the
| selection names reach the runner as a copy of phpunit.xml with one suite of
| them (`contrib/ci-test-config.sh`); the last tests pin that copy.
|
*/

$selection = function (array $paths, string $trailer = "\n"): array {
    $process = new Process(
        ['bash', dirname(__DIR__, 2).'/contrib/ci-test-selection.sh'],
        dirname(__DIR__, 2),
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
