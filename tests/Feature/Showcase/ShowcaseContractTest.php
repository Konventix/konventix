<?php

declare(strict_types=1);

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Database\Seeders\Demo\Showcase\ShowcaseClock;
use Database\Seeders\Demo\Showcase\ShowcaseContext;
use Database\Seeders\Demo\Showcase\ShowcaseEvent;
use Database\Seeders\Demo\Showcase\ShowcasePhase;
use Database\Seeders\Demo\Showcase\ShowcaseSeeder;
use Database\Seeders\Demo\Showcase\ShowcaseSlice;
use Database\Seeders\Demo\Showcase\ShowcaseStage;
use Database\Seeders\Demo\Showcase\Slices\ShowcaseAdmissionSlice;
use Database\Seeders\Demo\Showcase\Slices\ShowcaseCompetitionSlice;
use Database\Seeders\Demo\Showcase\Slices\ShowcaseFloorSlice;
use Database\Seeders\Demo\Showcase\Slices\ShowcaseOperationsSlice;
use Database\Seeders\Demo\Showcase\Slices\ShowcaseProgrammeSlice;
use Database\Seeders\Demo\Showcase\Slices\ShowcaseTicketingSlice;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Konventix\Event\Enums\EventLifecycleState;
use Konventix\Event\Models\Event;

/*
 * The showcase's contract for the wave-2 slices (#631): the travelled clock,
 * the stage timeline, the phase windows, the slice registration and the
 * order and clocks the orchestrator calls a slice under. Only the last test
 * seeds, with a spy in place of the last slice and the other five stubbed:
 * it pins the orchestration, not what the slices write.
 */
beforeEach(function (): void {
    Storage::fake(mediaDiskNameForTest());
});

it('travels, nests and comes back to the clock it found', function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-25 12:00:00', 'UTC'));
    $clock = new ShowcaseClock;
    $first = CarbonImmutable::parse('2024-10-01 09:00:00', 'UTC');
    $second = CarbonImmutable::parse('2025-01-01 08:00:00', 'UTC');

    $seen = $clock->at($first, fn (): array => [
        now()->toIso8601String(),
        $clock->at($second, fn (): string => Carbon::now()->toIso8601String()),
        now()->toIso8601String(),
        $clock->real(fn (): string => now()->toIso8601String()),
        $clock->at(null, fn (): string => now()->toIso8601String()),
        $clock->realNow()->toIso8601String(),
    ]);

    expect($seen)->toBe([
        $first->toIso8601String(),
        $second->toIso8601String(),
        $first->toIso8601String(),
        '2026-10-25T12:00:00+00:00',
        '2026-10-25T12:00:00+00:00',
        '2026-10-25T12:00:00+00:00',
    ])->and(now()->toIso8601String())->toBe('2026-10-25T12:00:00+00:00');

    // The clock is restored even when the callback throws.
    expect(fn () => $clock->at($first, fn () => throw new RuntimeException('boom')))->toThrow(RuntimeException::class)
        ->and(now()->toIso8601String())->toBe('2026-10-25T12:00:00+00:00');
});

it('keeps one start instant for the whole run, across the midnight hour between UTC and Berlin (#796)', function () {
    // 23:59:50 UTC on the 17th is already 00:59:50 on the 18th in Berlin.
    $this->travelTo(CarbonImmutable::parse('2026-11-17 23:59:50', 'UTC'));
    $clock = new ShowcaseClock;
    $windowEdge = fn (CarbonImmutable $now): string => $now->subDays(8)->startOfDay()->toIso8601String();
    $before = $windowEdge($clock->startedAt());

    // A full run takes minutes: the wall clock crosses UTC midnight while it goes on.
    $this->travelTo(CarbonImmutable::parse('2026-11-18 00:05:00', 'UTC'));

    // Reading the wall clock again would move "eight days ago" by a day, and
    // the early bird's end past the orders seeded into it; startedAt() cannot.
    expect($windowEdge(CarbonImmutable::now()))->not->toBe($before)
        ->and($windowEdge($clock->startedAt()))->toBe($before)
        ->and($clock->startedAt()->toIso8601String())->toBe('2026-11-17T23:59:50+00:00')
        ->and($clock->at(CarbonImmutable::parse('2026-01-01 08:00:00', 'UTC'), fn (): string => $clock->startedAt()->toIso8601String()))->toBe('2026-11-17T23:59:50+00:00');
});

it('lays out the seven events from the moment of the run', function () {
    // A Sunday afternoon in Stralsund: six weeks on is a Sunday too.
    $now = CarbonImmutable::parse('2026-10-25 15:00:00', 'Europe/Berlin');
    $dates = collect(ShowcaseStage::cases())->mapWithKeys(fn (ShowcaseStage $stage): array => [$stage->value => [
        $stage->slug($stage->startsAt($now)),
        $stage->startsAt($now)->format('Y-m-d H:i'),
        $stage->endsAt($stage->startsAt($now))->format('Y-m-d H:i'),
    ]])->all();

    expect($dates)->toBe([
        'archived' => ['demo-lan-archiv', '2024-10-25 10:00', '2024-10-27 18:00'],
        'concluded' => ['demo-lan-rueckblick', '2026-06-25 10:00', '2026-06-27 18:00'],
        'live' => ['demo-lan-live-20261024', '2026-10-24 10:00', '2026-10-26 18:00'],
        'presale' => ['demo-lan-vorverkauf', '2026-12-11 10:00', '2026-12-13 18:00'],
        'announced' => ['demo-lan-ankuendigung', '2027-06-25 10:00', '2027-06-27 18:00'],
        'planning' => ['demo-lan-planung', '2027-12-25 10:00', '2027-12-27 18:00'],
        'cancelled' => ['demo-turniertag-abgesagt', '2026-11-15 10:00', '2026-11-15 22:00'],
    ])->and(ShowcaseStage::Live->eventName($now->subDay()))->toBe('Demo-LAN Live 24.10.2026');
});

it('hands past events a window per phase and everything else the real clock', function () {
    $event = new Event(['starts_at' => '2026-06-25 10:00:00', 'ends_at' => '2026-06-27 18:00:00', 'timezone' => 'Europe/Berlin']);
    $past = new ShowcaseEvent($event, ShowcaseStage::Concluded);
    $at = fn (?CarbonImmutable $moment): ?string => $moment?->setTimezone('Europe/Berlin')->format('Y-m-d H:i');

    expect(collect(ShowcasePhase::cases())->mapWithKeys(fn (ShowcasePhase $phase): array => [$phase->value => [
        $at($past->windowFor($phase)[0]),
        $at($past->windowFor($phase)[1]),
    ]])->all())->toBe([
        'floor' => ['2026-04-26 10:00', '2026-04-26 10:00'],
        'catalogue' => ['2026-04-26 11:00', '2026-04-26 11:00'],
        'sales' => ['2026-05-26 10:00', '2026-06-24 10:00'],
        'entries' => ['2026-06-18 10:00', '2026-06-22 10:00'],
        'seating' => ['2026-06-22 10:00', '2026-06-24 10:00'],
        'live' => ['2026-06-25 10:00', '2026-06-27 18:00'],
        'close' => ['2026-06-27 19:00', '2026-06-27 19:00'],
        'aftermath' => ['2026-06-29 18:00', '2026-06-29 18:00'],
    ])
        ->and($at($past->momentFor(ShowcasePhase::Sales)))->toBe('2026-05-26 10:00')
        ->and($at($past->spread(ShowcasePhase::Sales, 0, 3)))->toBe('2026-05-26 10:00')
        ->and($at($past->spread(ShowcasePhase::Sales, 2, 3)))->toBe('2026-06-24 10:00')
        ->and($at($past->spread(ShowcasePhase::Floor, 2, 3)))->toBe('2026-04-26 10:02')
        ->and($past->isPast())->toBeTrue();

    foreach ([ShowcaseStage::Live, ShowcaseStage::Presale, ShowcaseStage::Cancelled] as $stage) {
        $current = new ShowcaseEvent($event, $stage);

        expect($current->isPast())->toBeFalse()
            ->and(collect(ShowcasePhase::cases())->map(fn (ShowcasePhase $phase): ?CarbonImmutable => $current->momentFor($phase))->filter()->all())->toBe([])
            ->and($current->spread(ShowcasePhase::Sales, 1, 3))->toBeNull();
    }
});

it('registers the six slices in their fixed order and runs every phase but Close', function () {
    expect(ShowcaseSeeder::SLICES)->toBe([
        ShowcaseFloorSlice::class,
        ShowcaseTicketingSlice::class,
        ShowcaseAdmissionSlice::class,
        ShowcaseCompetitionSlice::class,
        ShowcaseProgrammeSlice::class,
        ShowcaseOperationsSlice::class,
    ]);

    foreach (ShowcaseSeeder::SLICES as $slice) {
        expect(app($slice))->toBeInstanceOf(ShowcaseSlice::class);
    }

    expect(ShowcasePhase::slicePhases())->toBe([
        ShowcasePhase::Floor,
        ShowcasePhase::Catalogue,
        ShowcasePhase::Sales,
        ShowcasePhase::Entries,
        ShowcasePhase::Seating,
        ShowcasePhase::Live,
        ShowcasePhase::Aftermath,
    ]);
});

it('calls every slice phase-major, under each event\'s clock, closing between Live and Aftermath', function () {
    $calls = new ArrayObject;

    stubShowcaseSlicesForTest(array_slice(ShowcaseSeeder::SLICES, 0, -1));

    // In place of the last slice: records what it is called with, and runs
    // another command the way a slice may, which re-points Laravel Prompts.
    $this->app->instance(ShowcaseOperationsSlice::class, new class($calls) implements ShowcaseSlice
    {
        public function __construct(private readonly ArrayObject $calls) {}

        public function setUp(ShowcaseContext $context): void
        {
            Artisan::call('about', ['--only' => 'environment']);
            $this->calls->append(['setUp']);
        }

        public function seed(ShowcasePhase $phase, ShowcaseEvent $event, ShowcaseContext $context): void
        {
            $this->calls->append([$phase->value, $event->stage->value, now()->toIso8601String(), $event->event->state->value, $context->brand()->slug]);
        }

        public function finish(ShowcaseContext $context): void
        {
            $this->calls->append(['finish']);
        }
    });

    [$exitCode, $output] = runShowcaseSeedForTest();

    $calls = $calls->getArrayCopy();
    $seeds = array_values(array_filter($calls, fn (array $call): bool => count($call) > 1));
    $stages = array_map(fn (ShowcaseStage $stage): string => $stage->value, ShowcaseStage::cases());
    $phases = array_map(fn (ShowcasePhase $phase): string => $phase->value, ShowcasePhase::slicePhases());

    expect($exitCode)->toBe(0)
        // The password survives a slice that ran another command.
        ->and($output)->toMatch('/Persona password for all seven personas \\(shown only now\\): [A-Za-z0-9]{16}/')
        ->and($calls[0])->toBe(['setUp'])
        ->and(end($calls))->toBe(['finish'])
        // Phase-major: every event of a phase, oldest first, before the next phase.
        ->and(array_map(fn (array $call): string => "{$call[0]}:{$call[1]}", $seeds))
        ->toBe(collect($phases)->crossJoin($stages)->map(fn (array $pair): string => implode(':', $pair))->all())
        ->and(collect($seeds)->pluck(4)->unique()->all())->toBe(['demo']);

    $call = fn (string $phase, string $stage): array => collect($seeds)->first(fn (array $seed): bool => $seed[0] === $phase && $seed[1] === $stage);
    $concluded = new ShowcaseEvent(Event::withoutBrandScope()->where('slug', 'demo-lan-rueckblick')->sole(), ShowcaseStage::Concluded);

    // A past event's phases run under its window, everything else on the real clock.
    expect($call('sales', 'concluded')[2])->toBe($concluded->momentFor(ShowcasePhase::Sales)->toIso8601String())
        ->and($call('aftermath', 'concluded')[2])->toBe($concluded->momentFor(ShowcasePhase::Aftermath)->toIso8601String())
        ->and(CarbonImmutable::parse($call('sales', 'presale')[2])->isToday())->toBeTrue()
        ->and(CarbonImmutable::parse($call('live', 'live')[2])->isToday())->toBeTrue()
        // Open during every phase up to Live, closed in Aftermath.
        ->and($call('live', 'concluded')[3])->toBe(EventLifecycleState::Running->value)
        ->and($call('aftermath', 'concluded')[3])->toBe(EventLifecycleState::Concluded->value)
        ->and($call('live', 'archived')[3])->toBe(EventLifecycleState::Running->value)
        ->and($call('aftermath', 'archived')[3])->toBe(EventLifecycleState::Archived->value)
        ->and($call('live', 'cancelled')[3])->toBe(EventLifecycleState::Published->value)
        ->and($call('aftermath', 'cancelled')[3])->toBe(EventLifecycleState::Cancelled->value)
        ->and($call('floor', 'announced')[3])->toBe(EventLifecycleState::Announced->value)
        ->and($call('floor', 'planning')[3])->toBe(EventLifecycleState::Draft->value);
});
