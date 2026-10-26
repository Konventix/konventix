<?php

declare(strict_types=1);

use Database\Seeders\Demo\Showcase\Persona;
use Database\Seeders\Demo\Showcase\ShowcaseContext;
use Database\Seeders\Demo\Showcase\ShowcaseEvent;
use Database\Seeders\Demo\Showcase\ShowcasePeopleSeeder;
use Database\Seeders\Demo\Showcase\ShowcasePhase;
use Database\Seeders\Demo\Showcase\ShowcaseSeeder;
use Database\Seeders\Demo\Showcase\ShowcaseSlice;
use Database\Seeders\Demo\Showcase\Slices\ShowcaseCompetitionSlice;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Konventix\Event\Enums\EventLifecycleState;
use Konventix\Event\Models\Event;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;

/*
 * `--reset` runs (D-DEMO-07) and the scheduler guard's open paths (D-DEMO-08)
 * on the showcase foundation alone: the six slices are stubbed, because
 * these tests watch the runs, not the rows a slice writes. The purge on the
 * complete showcase is ShowcaseResetTest's; the refusals are
 * ShowcaseRefusalsTest's. No shared seed: every test builds the history it
 * needs.
 */
beforeEach(function (): void {
    Storage::fake(mediaDiskNameForTest());
    stubShowcaseSlicesForTest(ShowcaseSeeder::SLICES);
});

/**
 * @return array{Brand, array<string, Event>}
 */
function resetRunsShowcaseForTest(): array
{
    $brand = showcaseBrandForTest();

    return [$brand, Event::withoutBrandScope()->where('brand_id', $brand->getKey())->get()->keyBy('slug')->all()];
}

it('finishes a showcase whose run died in phase Entries, as on staging', function () {
    // The staging run of 2026-10-26: the scheduler closed a signup, and the
    // competition slice threw in phase Entries with the brand half seeded.
    app()->instance(ShowcaseCompetitionSlice::class, new class implements ShowcaseSlice
    {
        public function setUp(ShowcaseContext $context): void {}

        public function seed(ShowcasePhase $phase, ShowcaseEvent $event, ShowcaseContext $context): void
        {
            if ($phase === ShowcasePhase::Entries) {
                throw new RuntimeException('Signup for competition [Rocket League 2on2 on demo-lan-archiv] is not open.');
            }
        }

        public function finish(ShowcaseContext $context): void {}
    });

    expect(fn () => runShowcaseSeedForTest())->toThrow(RuntimeException::class, 'is not open');

    [$broken, $halfSeeded] = resetRunsShowcaseForTest();

    // Half seeded: the events exist, but the closing transitions never ran,
    // and a plain re-run skips every event that exists.
    expect($halfSeeded)->toHaveCount(7)
        ->and($halfSeeded['demo-lan-archiv']->state)->not->toBe(EventLifecycleState::Archived)
        ->and($halfSeeded['demo-turniertag-abgesagt']->state)->not->toBe(EventLifecycleState::Cancelled);

    stubShowcaseSlicesForTest(ShowcaseSeeder::SLICES);

    [$exitCode, $output] = runShowcaseSeedForTest(['--reset' => true]);
    [$brand, $events] = resetRunsShowcaseForTest();

    expect($exitCode)->toBe(0, $output)
        ->and($output)->toContain("Removed the brand Konventix Demo ({$broken->getKey()})")
        ->and($output)->toContain('Phase aftermath: 7 event(s).')
        ->and($brand->getKey())->not->toBe($broken->getKey())
        ->and(Event::withoutBrandScope()->whereIn('id', array_map(fn (Event $event): string => $event->getKey(), $halfSeeded))->exists())->toBeFalse()
        ->and($events)->toHaveCount(7)
        ->and($events['demo-lan-archiv']->state)->toBe(EventLifecycleState::Archived)
        ->and($events['demo-lan-rueckblick']->state)->toBe(EventLifecycleState::Concluded)
        ->and($events['demo-turniertag-abgesagt']->state)->toBe(EventLifecycleState::Cancelled)
        ->and(User::query()->where('email', 'like', '%@'.Persona::EMAIL_DOMAIN)->count())->toBe(ShowcasePeopleSeeder::MEMBER_COUNT + count(Persona::cases()));
});

it('resets twice in a row, and a plain --showcase after it writes nothing', function () {
    [$exitCode, $output] = runShowcaseSeedForTest(['--reset' => true]);

    // No demo brand yet: the reset removes nothing and seeds like --showcase.
    expect($exitCode)->toBe(0, $output)
        ->and($output)->toContain('There is no demo brand on demo.localhost yet; nothing to remove.')
        ->and($output)->toContain('Created the brand Konventix Demo on demo.localhost.');

    [$first] = resetRunsShowcaseForTest();

    [$exitCode, $output] = runShowcaseSeedForTest(['--reset' => true]);
    [$second, $events] = resetRunsShowcaseForTest();
    $counts = showcaseRowCountsForTest();

    expect($exitCode)->toBe(0, $output)
        ->and($output)->toContain("Removed the brand Konventix Demo ({$first->getKey()})")
        ->and($second->getKey())->not->toBe($first->getKey())
        ->and($events)->toHaveCount(7)
        ->and(Brand::query()->where('slug', 'demo')->count())->toBe(1);

    [$exitCode, $output] = runShowcaseSeedForTest();

    expect($exitCode)->toBe(0, $output)
        ->and($output)->toContain('Nothing to do')
        ->and(showcaseRowCountsForTest())->toBe($counts);
});

it('runs when the scheduler heartbeat is stale, or with --ignore-scheduler', function (int $minutesAgo, array $options) {
    // The heartbeat the scheduler writes every minute, written the same way.
    $this->travel(-$minutesAgo)->minutes();
    Artisan::call('health:schedule-check-heartbeat');
    $this->travelBack();

    [$exitCode, $output] = runShowcaseSeedForTest(['--reset' => true] + $options);

    expect($exitCode)->toBe(0, $output)
        ->and($output)->not->toContain('A scheduler is running')
        ->and(Event::withoutBrandScope()->where('brand_id', showcaseBrandForTest()->getKey())->count())->toBe(7);
})->with([
    'stale heartbeat' => [6, []],
    'fresh heartbeat, --ignore-scheduler' => [0, ['--ignore-scheduler' => true]],
]);
