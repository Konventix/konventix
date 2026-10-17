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
use Konventix\Support\Models\SupportRequestEscalation;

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

it('is registered every minute without overlapping', function (): void {
    $event = collect(app(Schedule::class)->events())->first(fn ($e): bool => str_contains((string) $e->command, 'support:escalate'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('* * * * *')
        ->and($event->withoutOverlapping)->toBeTrue();
});

it('does nothing before a stage is due and escalates exactly then', function (): void {
    $this->travelTo(now()->addMinutes(29));
    $this->artisan('support:escalate')->expectsOutputToContain('0 request(s) escalated')->assertSuccessful();
    expect(SupportRequestEscalation::query()->count())->toBe(1);

    $this->travelTo(now()->addMinutes(2));
    $this->artisan('support:escalate')->expectsOutputToContain('1 request(s) escalated')->assertSuccessful();

    expect(SupportRequestEscalation::query()->where('stage_position', 2)->sole()->notified_user_ids)->toBe([$this->desks[2]->id]);
});

it('walks the whole chain and then stops', function (): void {
    $this->travelTo(now()->addMinutes(31));
    $this->artisan('support:escalate')->assertSuccessful();
    $this->travelTo(now()->addMinutes(241));
    $this->artisan('support:escalate')->assertSuccessful();
    $this->travelTo(now()->addDay());
    $this->artisan('support:escalate')->expectsOutputToContain('0 request(s) escalated')->assertSuccessful();

    expect(SupportRequestEscalation::query()->orderBy('stage_position')->pluck('stage_position')->all())->toBe([1, 2, 3])
        ->and($this->request->refresh()->escalation_stage)->toBe(3)
        ->and($this->request->next_escalation_at)->toBeNull();
});

it('counts the next delay from the stage notice, not from the due time, when the tick runs late', function (): void {
    $this->travelTo(now()->addHours(5)); // stage two was due 4.5 h ago
    $this->artisan('support:escalate')->assertSuccessful();

    expect($this->request->refresh()->next_escalation_at->equalTo(now()->addMinutes(240)))->toBeTrue();
});

it('skips a request that was seen in the meantime and clears its clock', function (): void {
    app(TransitionSupportRequest::class)->handle(SupportRequest::query()->findOrFail($this->request->getKey()), SupportRequestState::Seen);
    // A write that failed to clear the clock: put it back.
    $this->request->forceFill(['next_escalation_at' => now()->subMinute()])->save();
    Queue::fake();

    $this->artisan('support:escalate')->expectsOutputToContain('0 request(s) escalated')->assertSuccessful();

    expect(SupportRequestEscalation::query()->count())->toBe(1)
        ->and($this->request->refresh()->next_escalation_at)->toBeNull()
        ->and(supportQueuedSends('support.request-notice'))->toHaveCount(0);
});

it('survives a failing request and goes on with the next', function (): void {
    $second = SupportRequest::factory()->filedOnBrand($this->brand->id)->create(['escalation_stage' => 1, 'next_escalation_at' => now()->addMinutes(5)]);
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

    $this->artisan('support:escalate')->expectsOutputToContain('1 request(s) escalated')->assertSuccessful();

    expect(SupportRequestEscalation::query()->where('support_request_id', $second->getKey())->where('stage_position', 2)->exists())->toBeFalse()
        ->and(SupportRequestEscalation::query()->where('support_request_id', $this->request->getKey())->where('stage_position', 2)->exists())->toBeTrue();

    // The failed one was rolled back, so the next minute retries it.
    $this->travelTo(now()->addMinute());
    $this->artisan('support:escalate')->expectsOutputToContain('1 request(s) escalated')->assertSuccessful();

    expect(SupportRequestEscalation::query()->where('support_request_id', $second->getKey())->where('stage_position', 2)->exists())->toBeTrue();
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

    expect(SupportRequestEscalation::query()->where('support_request_id', $request->getKey())->count())->toBe(0)
        ->and($request->refresh()->next_escalation_at->equalTo(now()->addMinute()))->toBeTrue();

    $broken->on = false;
    Queue::fake();
    $this->travelTo(now()->addMinute());
    $this->artisan('support:escalate')->assertSuccessful();
    $this->artisan('support:escalate')->assertSuccessful();

    expect(SupportRequestEscalation::query()->where('support_request_id', $request->getKey())->pluck('stage_position')->all())->toBe([1])
        ->and(supportQueuedSends('support.request-notice')->pluck('message.recipientId')->all())->toContain($this->desks[1]->id)
        ->and($request->refresh()->escalation_stage)->toBe(1);
});

it('runs a pending stage one as stage 1 (escalation_stage 0)', function (): void {
    SupportRequestEscalation::query()->delete();
    $pending = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();
    $this->request->forceFill(['escalation_stage' => 0, 'next_escalation_at' => null])->save();
    $pending->forceFill(['escalation_stage' => 0, 'next_escalation_at' => now()])->save();

    $this->artisan('support:escalate')->expectsOutputToContain('1 request(s) escalated')->assertSuccessful();

    expect(SupportRequestEscalation::query()->where('support_request_id', $pending->getKey())->sole()->stage_position)->toBe(1);
});
