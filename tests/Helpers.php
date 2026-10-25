<?php

declare(strict_types=1);

use Database\Seeders\Demo\DemoPlatformSeeder;
use Database\Seeders\Demo\Showcase\ShowcaseContext;
use Database\Seeders\Demo\Showcase\ShowcaseEvent;
use Database\Seeders\Demo\Showcase\ShowcasePhase;
use Database\Seeders\Demo\Showcase\ShowcaseSlice;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Konventix\Commerce\Jobs\GenerateCreditNoteDocument;
use Konventix\Commerce\Jobs\GenerateInvoiceDocument;
use Konventix\Compliance\Database\Seeders\OperatorLegalTextsSeeder;
use Konventix\Event\Enums\EventLifecycleState;
use Konventix\Event\Models\Event;
use Konventix\Identity\Models\BrandMembership;
use Konventix\Identity\Models\User;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\AdminFavorite;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\BrandDomain;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Permissions\MaterializeDefaultRoles;
use Laravel\Pennant\Feature;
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

/**
 * Fakes the two queued jobs that render the ZUGFeRD invoice and credit-note
 * documents (`GenerateInvoiceDocument`, `GenerateCreditNoteDocument`: dompdf
 * plus Factur-X, about 0.2 s each) for a showcase test. A full showcase run
 * issues about a hundred of them, some 70 % of its time. Everything else on
 * the bus runs as before, and the invoices and credit notes are still
 * issued; only their archived PDF, and the mail that delivers it, is not
 * written. Called from a file's `beforeEach()`, so a later run of the seed
 * inside the same file (a re-run, a roll-over) is spared too.
 * `ShowcaseIntegrationTest` renders a sample of the seeded documents with
 * the real renderers. Never in the seed itself.
 */
function fakeShowcaseDocumentsForTest(): void
{
    Bus::fake([GenerateInvoiceDocument::class, GenerateCreditNoteDocument::class]);
}

/**
 * Binds a slice that writes nothing in place of each named showcase slice,
 * for a test that pins one slice (or the foundation) alone: the real slices
 * run together in `ShowcaseIntegrationTest`. Called from a file's
 * `beforeEach()`, before the shared seed, so a later run inside the file
 * (a re-run, a roll-over) sees the same set.
 *
 * @param  list<class-string<ShowcaseSlice>>  $slices
 */
function stubShowcaseSlicesForTest(array $slices): void
{
    foreach ($slices as $slice) {
        app()->instance($slice, new class implements ShowcaseSlice
        {
            public function setUp(ShowcaseContext $context): void {}

            public function seed(ShowcasePhase $phase, ShowcaseEvent $event, ShowcaseContext $context): void {}

            public function finish(ShowcaseContext $context): void {}
        });
    }
}

/**
 * The lines of a showcase run in which a slice says it left part of its work
 * out because another slice's share was missing ("… skipped, … missing"), or
 * an Action refused it. A complete run with every slice prints none.
 *
 * @return list<string>
 */
function showcaseSkipNotesForTest(string $output): array
{
    $pattern = '/skipped|missing|not moved|not reserved|refused|ran out|fewer than|too few|stays where|has no field|no competition selection|holds only its text|without a station/i';

    return array_values(array_filter(
        array_map(trim(...), explode("\n", $output)),
        fn (string $line): bool => preg_match($pattern, $line) === 1,
    ));
}

/**
 * A brand the operator really runs, with what the showcase must never touch:
 * members, an event, roles and modules, plus the operator-wide footer, legal
 * texts, theme catalogue and a console favorite.
 */
function showcaseForeignFixtureForTest(): void
{
    $operator = Operator::query()->orderBy('created_at')->firstOrFail();
    $real = Brand::factory()->withDomain('real-lan.example')->create(['name' => 'Real LAN e.V.', 'slug' => 'real-lan']);

    app(BrandContext::class)->set($real);

    $members = User::factory()->count(3)->create();
    $members->each(fn (User $member) => BrandMembership::query()->create(['user_id' => $member->getKey(), 'first_seen_at' => now()->subYear()]));
    Event::factory()->create(['name' => 'Real LAN 2026', 'slug' => 'real-lan-2026', 'state' => EventLifecycleState::Published]);
    app(MaterializeDefaultRoles::class)->handle($real);
    Feature::for($real)->activate(app(ModuleGate::class)->featureName('competition'));

    app(BrandContext::class)->forget();

    $platform = app(DemoPlatformSeeder::class);
    $platform->seedFooter($operator);
    $platform->seedThemeCatalogue(collect([$real]));
    AdminFavorite::query()->create(['user_id' => $members->first()->getKey(), 'url' => '/admin/events', 'label' => 'Events', 'position' => 1]);
    app(OperatorLegalTextsSeeder::class)->run();
}

/**
 * Every row of every table, as JSON per row, keyed by table. Infrastructure
 * tables the framework writes on its own are left out.
 *
 * @return array<string, list<string>>
 */
function showcaseTableSnapshotForTest(): array
{
    $skipped = ['migrations', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'sessions'];
    $snapshot = [];

    foreach (Schema::getTables() as $table) {
        $name = (string) $table['name'];

        if (($table['schema'] ?? 'public') !== 'public' || in_array($name, $skipped, true) || str_starts_with($name, 'pulse_')) {
            continue;
        }

        $rows = DB::table($name)->get()->map(fn (object $row): string => (string) json_encode((array) $row))->all();
        sort($rows);
        $snapshot[$name] = $rows;
    }

    return $snapshot;
}

/**
 * The snapshot taken before the shared seed ran; `$snapshot` sets it.
 *
 * @param  array<string, list<string>>|null  $snapshot
 * @return array<string, list<string>>
 */
function showcaseForeignSnapshotForTest(?array $snapshot = null): array
{
    static $before = [];

    if ($snapshot !== null) {
        $before = $snapshot;
    }

    return $before;
}

/**
 * Row counts of every table the snapshot covers.
 *
 * @return array<string, int>
 */
function showcaseRowCountsForTest(): array
{
    return array_map(count(...), showcaseTableSnapshotForTest());
}

function showcasePersonaPasswordForTest(): string
{
    preg_match('/Persona password for all seven personas \(shown only now\): ([A-Za-z0-9]+)/', showcaseSeedOutputForTest(), $match);

    return $match[1] ?? '';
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
