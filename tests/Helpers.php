<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Konventix\Event\Models\Event;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\BrandDomain;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\SharedSeed;
use Tests\TestCase;

/**
 * Helpers the root suite's seed tests share. They live here rather than in one
 * of those files because paratest hands each worker a subset of the *files*:
 * a function declared inside SeedDemoDataCommandTest.php does not exist in the
 * worker running SeedDemoRushCommandTest.php. tests/Pest.php loads this in
 * every process (.ai/rules/tests.md).
 */
function mediaDiskNameForTest(): string
{
    return (string) config('filesystems.media_disk', 'media');
}

/**
 * Runs the seed at demo-sized-but-fast dimensions. The interactive path is
 * used because `--default` seeds 3 brands with 100 users each; the numbers
 * are the smallest that still exercise every slice (Competition needs eight
 * eligible players, the waitlist needs the Late bird quota to run out).
 *
 * Helper name prefixed — Pest helpers are process-global (.ai/rules/tests.md).
 */
function seedDemoDataForTest(object $test, int $registrations = 12, int $events = 1, int $brands = 1): void
{
    $test->artisan('konventix:seed')
        ->expectsQuestion('How many brands (besides the dev brand)?', (string) $brands)
        ->expectsQuestion('How many users per brand?', '20')
        ->expectsQuestion('How many events per brand?', (string) $events)
        ->expectsQuestion('How many registrations per event?', (string) $registrations)
        ->assertSuccessful();
}

/**
 * `releaseLocalhostForTest()` plus `seedDemoDataForTest()`, once per file
 * (#585): the file's first test seeds, every later test of the same file
 * starts from that seed instead of running its own (`Tests\SharedSeed`). Call
 * it from the file's `beforeEach()`, after the media disk is faked, so every
 * test in the file shares it — a test that needs its own run, or none, lives
 * in another file.
 */
function seedDemoDataOncePerFileForTest(TestCase $test, int $registrations = 12, int $events = 1, int $brands = 1): void
{
    SharedSeed::once(
        $test,
        "konventix:seed, {$brands} brand(s), {$events} event(s), {$registrations} registrations",
        [mediaDiskNameForTest(), (string) config('filesystems.invoices_disk', 'invoices')],
        function () use ($test, $registrations, $events, $brands): void {
            releaseLocalhostForTest();
            seedDemoDataForTest($test, $registrations, $events, $brands);
        },
    );
}

/**
 * The base TestCase creates a factory brand answering on localhost;
 * BrandSeeder wants that host for the dev brand (host is globally unique),
 * so release it before running the seed.
 */
function releaseLocalhostForTest(): void
{
    BrandDomain::query()->where('host', 'localhost')->delete();
}

/**
 * `konventix:seed --showcase` once per file (#585, `Tests\SharedSeed`): the
 * file's first test seeds, every later test of the file starts from that
 * seed. The showcase slice tests (0.36.0 wave 2) call it from their
 * `beforeEach()`, after faking the media disk. `$before` runs once, right
 * before that first seed, inside the same transaction: a fixture the seed
 * must leave alone. The first run's console output is kept for
 * `showcaseSeedOutputForTest()` (it holds the persona password).
 */
function seedShowcaseOncePerFileForTest(TestCase $test, ?Closure $before = null): void
{
    SharedSeed::once(
        $test,
        'konventix:seed --showcase',
        [mediaDiskNameForTest(), (string) config('filesystems.invoices_disk', 'invoices')],
        function () use ($before): void {
            if ($before !== null) {
                $before();
            }

            [$exitCode, $output] = runShowcaseSeedForTest();

            if ($exitCode !== 0) {
                throw new RuntimeException("konventix:seed --showcase failed:\n{$output}");
            }

            showcaseSeedOutputForTest($output);
        },
    );
}

/**
 * One `konventix:seed --showcase` run, non-interactive like staging's. Into
 * a buffer of its own rather than `Artisan::output()`, which answers the
 * last call's buffer — a slice that runs another command would replace it.
 *
 * @param  array<string, mixed>  $options
 * @return array{int, string} the exit code and the console output
 */
function runShowcaseSeedForTest(array $options = []): array
{
    $output = new BufferedOutput;
    $exitCode = Artisan::call('konventix:seed', ['--showcase' => true, '--no-interaction' => true] + $options, $output);

    return [$exitCode, $output->fetch()];
}

/**
 * The console output of the showcase seed this file shares; `$output` sets it.
 */
function showcaseSeedOutputForTest(?string $output = null): string
{
    static $first = '';

    if ($output !== null) {
        $first = $output;
    }

    return $first;
}

function showcaseBrandForTest(): Brand
{
    return Brand::query()->where('slug', 'demo')->sole();
}

function seededDemoBrandForTest(): Brand
{
    return Brand::query()->firstWhere('slug', 'sxlan');
}

function seededDemoFairBrandForTest(): Brand
{
    return Brand::query()->firstWhere('slug', 'xpertise');
}

/**
 * @return Builder<Event>
 */
function seededDemoEventsForTest(Brand $brand)
{
    return Event::withoutBrandScope()->where('brand_id', $brand->getKey());
}

/**
 * The server-rendered HTML of a full-page Inertia response, or a skipped test
 * when no SSR process answered. Without one, `Inertia\View\Components\App`
 * renders the page JSON and an empty `<div id="app"></div>`, so there is no
 * markup to assert on. Skip rather than fail: a local run usually has no SSR
 * process, and the merge-request pipeline starts one and is the gate. The
 * caller asserts its SSR-independent part (the props, `assertInertia()`)
 * before calling this, so a local run still checks that much.
 */
function inertiaSsrHtmlOrSkip(TestResponse $response): string
{
    $html = (string) $response->getContent();

    if (str_contains($html, '<div id="app"></div>')) {
        test()->markTestSkipped('No Inertia SSR process answered; the merge-request pipeline starts one (.ai/rules/tests.md).');
    }

    return $html;
}

/**
 * Asserts that the ActionDispatcher wrote an `authorization.denied` WARNING
 * for `$class` (ADR-0015 "Denials": a denied Action or Query is logged, and
 * a denied Action is audited besides). The test calls `Log::spy()` before
 * the denial: without the spy `Log` is the real logger and there is nothing
 * to assert on. Module `<module>AssertDenied()` helpers call this next to
 * their audit-row assertion.
 */
function assertAuthorizationDeniedLogged(string $class): void
{
    Log::shouldHaveReceived('warning')
        ->withArgs(fn (mixed $message, mixed $context = []): bool => $message === 'authorization.denied'
            && is_array($context)
            && ($context['class'] ?? null) === $class)
        ->once();
}
