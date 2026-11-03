<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Queue;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Operators\OperatorSettings;
use Konventix\Support\Actions\TransitionSupportRequest;
use Konventix\Support\Enums\SupportRequestState;
use Konventix\Support\Events\SupportRequestOpened;
use Konventix\Support\Models\SupportRequest;

/*
 * The escalation's every-minute tick (#464), with Support's requests on it.
 * Since #649 AP4 it is Messaging's `messaging:advance-notices`: the same
 * behaviour, read from the request's notice instead of its own columns.
 */

beforeEach(function (): void {
    $this->operator = supportOperator('admin.escalate-command.test');
    $this->brand = Brand::factory()->for($this->operator)->create();
    $this->desks = [
        1 => supportEscalationDesk($this->brand->id, 'Desk A'),
        2 => supportEscalationDesk($this->brand->id, 'Desk B'),
        3 => supportEscalationDesk($this->brand->id, 'Desk C'),
    ];
    supportEscalationStage($this->operator->getKey(), 1, [$this->desks[1]->id]);
    supportEscalationStage($this->operator->getKey(), 2, [$this->desks[2]->id], delay: 30, pause: false);
    supportEscalationStage($this->operator->getKey(), 3, [$this->desks[3]->id], delay: 240, pause: false);
    Queue::fake();
    $this->travelTo(CarbonImmutable::parse('2026-10-14 10:00:00', 'UTC'));
    $this->request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();
    event(new SupportRequestOpened((string) $this->request->getKey(), $this->brand->id, null, ['function'], null));
});

it('is registered every minute without overlapping, and Support schedules no tick of its own', function (): void {
    $events = collect(app(Schedule::class)->events());
    $event = $events->first(fn ($e): bool => str_contains((string) $e->command, 'messaging:advance-notices'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('* * * * *')
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($events->contains(fn ($e): bool => str_contains((string) $e->command, 'support:escalate')))->toBeFalse();
});

it('does nothing before a stage is due and escalates exactly then', function (): void {
    $this->travelTo(now()->addMinutes(29));
    $this->artisan('messaging:advance-notices')->expectsOutputToContain('0 notice(s) advanced')->assertSuccessful();
    expect(supportStageRuns()->count())->toBe(1);

    $this->travelTo(now()->addMinutes(2));
    $this->artisan('messaging:advance-notices')->expectsOutputToContain('1 notice(s) advanced')->assertSuccessful();

    expect(supportStageRuns()->where('stage_position', 2)->sole()->notified_user_ids)->toBe([$this->desks[2]->id]);
});

it('walks the whole chain and then stops', function (): void {
    $this->travelTo(now()->addMinutes(31));
    $this->artisan('messaging:advance-notices')->assertSuccessful();
    $this->travelTo(now()->addMinutes(241));
    $this->artisan('messaging:advance-notices')->assertSuccessful();
    $this->travelTo(now()->addDay());
    $this->artisan('messaging:advance-notices')->expectsOutputToContain('0 notice(s) advanced')->assertSuccessful();

    expect(supportStageRuns()->orderBy('stage_position')->pluck('stage_position')->all())->toBe([1, 2, 3])
        ->and(supportEscalationReached($this->request))->toBe(3)
        ->and(supportEscalationClock($this->request))->toBeNull();
});

it('counts the next delay from the stage notice, not from the due time, when the tick runs late', function (): void {
    $this->travelTo(now()->addHours(5)); // stage two was due 4.5 h ago
    $this->artisan('messaging:advance-notices')->assertSuccessful();

    expect(supportEscalationClock($this->request)->equalTo(now()->addMinutes(240)))->toBeTrue();
});

it('skips a request that was seen in the meantime and clears its clock', function (): void {
    app(TransitionSupportRequest::class)->handle(SupportRequest::query()->findOrFail($this->request->getKey()), SupportRequestState::Seen);
    // A write that failed to clear the clock: put it back.
    supportEscalationNotice($this->request, stageReached: 1, clock: now()->subMinute());
    Queue::fake();

    $this->artisan('messaging:advance-notices')->expectsOutputToContain('0 notice(s) advanced')->assertSuccessful();

    expect(supportStageRuns()->count())->toBe(1)
        ->and(supportEscalationClock($this->request))->toBeNull()
        ->and(supportQueuedSends('support.request-notice'))->toHaveCount(0);
});

it('survives a failing request and goes on with the next', function (): void {
    $second = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();
    supportEscalationNotice($second, stageReached: 1, clock: now()->addMinutes(5));
    $this->travelTo(now()->addMinutes(31));

    // The first request in due order cannot build its notice and rolls back.
    app()->instance(OperatorSettings::class, new class extends OperatorSettings
    {
        private bool $failed = false;

        public function adminBaseUrlForBrand(string $brandId): ?string
        {
            if (! $this->failed) {
                $this->failed = true;

                throw new RuntimeException('boom');
            }

            return parent::adminBaseUrlForBrand($brandId);
        }
    });

    // #483: the failure is counted in the output as well as logged.
    $this->artisan('messaging:advance-notices')->expectsOutputToContain('1 notice(s) advanced, 1 failed')->assertSuccessful();

    expect(supportStageRuns($second)->where('stage_position', 2)->exists())->toBeFalse()
        ->and(supportStageRuns($this->request)->where('stage_position', 2)->exists())->toBeTrue();

    // The failed one was rolled back, so the next minute retries it.
    $this->travelTo(now()->addMinute());
    $this->artisan('messaging:advance-notices')->expectsOutputToContain('1 notice(s) advanced')->assertSuccessful();

    expect(supportStageRuns($second)->where('stage_position', 2)->exists())->toBeTrue();
});

it('arms the clock when stage one fails on opening, and the tick then sends it exactly once', function (): void {
    $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();
    $broken = new stdClass;
    $broken->on = true;
    app()->instance(OperatorSettings::class, new class($broken) extends OperatorSettings
    {
        public function __construct(private readonly stdClass $broken) {}

        public function adminBaseUrlForBrand(string $brandId): ?string
        {
            if ($this->broken->on) {
                throw new RuntimeException('no console url');
            }

            return parent::adminBaseUrlForBrand($brandId);
        }
    });

    event(new SupportRequestOpened((string) $request->getKey(), $this->brand->id, null, ['function'], null));

    expect(supportStageRuns($request)->count())->toBe(0)
        ->and(supportEscalationClock($request)->equalTo(now()->addMinute()))->toBeTrue();

    $broken->on = false;
    Queue::fake();
    $this->travelTo(now()->addMinute());
    $this->artisan('messaging:advance-notices')->assertSuccessful();
    $this->artisan('messaging:advance-notices')->assertSuccessful();

    expect(supportStageRuns($request)->pluck('stage_position')->all())->toBe([1])
        ->and(supportQueuedSends('support.request-notice')->pluck('message.recipientId')->all())->toContain($this->desks[1]->id)
        ->and(supportEscalationReached($request))->toBe(1);
});

it('runs a pending stage one as stage 1 (nothing reached yet)', function (): void {
    $pending = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();
    supportEscalationNotice($pending, stageReached: 0, clock: now());
    supportEscalationNotice($this->request, stageReached: 1, clock: null);

    $this->artisan('messaging:advance-notices')->expectsOutputToContain('1 notice(s) advanced')->assertSuccessful();

    expect(supportStageRuns($pending)->sole()->stage_position)->toBe(1);
});
