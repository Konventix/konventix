<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Konventix\Messaging\Actions\AdvanceNotice;
use Konventix\Messaging\Contracts\OnCallRoster;
use Konventix\Messaging\Models\Notice;
use Konventix\Messaging\Models\NoticeStageRun;
use Konventix\Messaging\Notices\OnCallZone;
use Konventix\Messaging\Notices\StoredOnCallRoster;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;

/*
 * The stored roster and the chain engine reading it (#649 AP6, D-NTF-10/-11):
 * at time T a slot holds P and an on-call stage reaches exactly P; an
 * override to nobody is a gap and the next stage follows at once; the stage's
 * own night pause still applies.
 */

beforeEach(function (): void {
    messagingNoticeFixtures();
    $this->operator = Operator::factory()->create();
    $this->operator->forceFill(['admin_host' => 'admin.oncall.test'])->save();
    $this->brand = Brand::factory()->for($this->operator)->create();
    messagingNoticeTimezone($this->brand->id, 'Europe/Berlin');
    $this->admin = messagingNoticeAdmin($this->operator->getKey());
    $this->p = messagingNoticeDesk($this->brand->id, 'Person P');
    $this->q = messagingNoticeDesk($this->brand->id, 'Person Q');
    Queue::fake();
});

it('is the roster the engine is bound to', function (): void {
    expect(app(OnCallRoster::class))->toBeInstanceOf(StoredOnCallRoster::class);
});

it('reads the pattern on the roster’s clock and lets an override beat it', function (): void {
    $operatorId = $this->operator->getKey();
    // Wednesday 14th, 12:00 UTC = 14:00 in Berlin (CEST).
    onCallStore($operatorId, 3, '13:00:00', '15:00:00', $this->p->id);
    onCallStore($operatorId, 3, '13:00:00', '15:00:00', $this->q->id);
    $roster = app(OnCallRoster::class);
    $at = CarbonImmutable::parse('2026-10-14 12:00:00', 'UTC');

    expect($roster->usersOnCall($operatorId, $at))->toBe([$this->p->id, $this->q->id])
        ->and($roster->usersOnCall($operatorId, $at->subHours(2)))->toBe([]);

    onCallOverride($operatorId, '2026-10-14 11:00:00', '2026-10-14 13:00:00', $this->admin->id);

    expect($roster->usersOnCall($operatorId, $at))->toBe([$this->admin->id]);

    // Another operator's plan is not this one's.
    expect($roster->usersOnCall((string) Operator::factory()->create()->getKey(), $at))->toBe([]);
});

it('takes the zone most of the operator’s brands share, the oldest winning a tie', function (): void {
    $zone = app(OnCallZone::class);

    expect($zone->for($this->operator->getKey()))->toBe('Europe/Berlin');

    $second = Brand::factory()->for($this->operator)->create();
    messagingNoticeTimezone($second->id, 'Europe/Lisbon');

    expect($zone->for($this->operator->getKey()))->toBe('Europe/Berlin');

    $third = Brand::factory()->for($this->operator)->create();
    messagingNoticeTimezone($third->id, 'Europe/Lisbon');

    expect($zone->for($this->operator->getKey()))->toBe('Europe/Lisbon');
    // No brands: the application zone.
    expect($zone->for((string) Operator::factory()->create()->getKey()))->toBe((string) config('app.timezone'));
});

describe('a chain stage with the on-call target', function (): void {
    beforeEach(function (): void {
        $this->travelTo(CarbonImmutable::parse('2026-10-14 12:00:00', 'UTC')); // Wednesday 14:00 Berlin
    });

    it('reaches exactly the person the slot holds at the time (T, P)', function (): void {
        onCallStore($this->operator->getKey(), 3, '13:00:00', '15:00:00', $this->p->id);
        onCallStore($this->operator->getKey(), 4, '13:00:00', '15:00:00', $this->q->id);
        messagingChainStage($this->operator->getKey(), 1, onCall: true);

        messagingRaiseNotice($this->brand->id);

        $run = NoticeStageRun::query()->sole();

        expect($run->notified_user_ids)->toBe([$this->p->id])
            ->and($run->on_call_gap)->toBeFalse()
            ->and(messagingNoticeRecipients())->toBe([$this->p->id]);
    });

    it('prefers an override to the pattern', function (): void {
        onCallStore($this->operator->getKey(), 3, '13:00:00', '15:00:00', $this->p->id);
        onCallOverride($this->operator->getKey(), '2026-10-14 08:00:00', '2026-10-14 20:00:00', $this->q->id, 'Swap');
        messagingChainStage($this->operator->getKey(), 1, onCall: true);

        messagingRaiseNotice($this->brand->id);

        expect(NoticeStageRun::query()->sole()->notified_user_ids)->toBe([$this->q->id]);
    });

    it('logs a gap made by an override to nobody and lets the next stage follow at once', function (): void {
        Log::spy();
        onCallStore($this->operator->getKey(), 3, '13:00:00', '15:00:00', $this->p->id);
        onCallOverride($this->operator->getKey(), '2026-10-14 08:00:00', '2026-10-14 20:00:00', null, 'Event weekend');
        messagingChainStage($this->operator->getKey(), 1, onCall: true);
        messagingChainStage($this->operator->getKey(), 2, [$this->q->id], delay: 240, pause: false);

        messagingRaiseNotice($this->brand->id);

        $runs = NoticeStageRun::query()->orderBy('stage_position')->get();

        expect($runs->pluck('stage_position')->all())->toBe([1, 2])
            ->and($runs[0]->on_call_gap)->toBeTrue()
            ->and($runs[0]->notified_user_ids)->toBe([])
            ->and($runs[1]->notified_user_ids)->toBe([$this->q->id])
            ->and(messagingNoticeRecipients())->toBe([$this->q->id]);
        Log::shouldHaveReceived('warning')->withArgs(fn (string $m, array $context): bool => str_contains($m, 'reached nobody') && $context['on_call_gap'] === true)->once();
    });

    it('applies the stage’s night pause to the on-call target and reads the roster when the stage fires', function (): void {
        // Raised Wednesday 23:00 Berlin (21:00 UTC); the on-call stage waits
        // an hour with the night pause on, and the night does not count: the
        // hour runs from 08:00 Thursday, so it fires at 09:00 Berlin.
        $this->travelTo(CarbonImmutable::parse('2026-10-14 21:00:00', 'UTC'));
        onCallStore($this->operator->getKey(), 3, '18:00:00', '08:00:00', $this->p->id); // the night, Wednesday into Thursday
        onCallStore($this->operator->getKey(), 4, '08:00:00', '18:00:00', $this->q->id); // Thursday's day
        messagingChainStage($this->operator->getKey(), 1, [messagingNoticeDesk($this->brand->id, 'Desk R')->id], delay: 0, pause: false);
        messagingChainStage($this->operator->getKey(), 2, delay: 60, pause: true, onCall: true);

        messagingRaiseNotice($this->brand->id);

        $notice = Notice::query()->sole();

        expect(NoticeStageRun::query()->count())->toBe(1)
            ->and($notice->next_stage_at->toIso8601String())->toBe('2026-10-15T07:00:00+00:00'); // 09:00 Berlin

        // The tick picks a notice up once `next_stage_at` has passed, and the
        // roster is read then, not when the notice was raised:
        // the person on call at 09:00 is paged: Q's day shift,
        // not P, who held the night the notice was raised in.
        $this->travelTo(CarbonImmutable::parse('2026-10-15 07:00:00', 'UTC'));
        app(ActionDispatcher::class)->as(Actor::system('messaging:advance-notices'))->dispatch(AdvanceNotice::class, $notice->refresh());

        $second = NoticeStageRun::query()->where('stage_position', 2)->sole();

        expect($second->notified_user_ids)->toBe([$this->q->id])
            ->and($second->on_call_gap)->toBeFalse();
    });

    it('keeps the next stage’s night pause after a gap', function (): void {
        $this->travelTo(CarbonImmutable::parse('2026-10-14 21:00:00', 'UTC')); // 23:00 Berlin
        messagingChainStage($this->operator->getKey(), 1, onCall: true);
        messagingChainStage($this->operator->getKey(), 2, [$this->q->id], delay: 240, pause: true);

        messagingRaiseNotice($this->brand->id);

        expect(NoticeStageRun::query()->sole()->on_call_gap)->toBeTrue()
            ->and(messagingNoticeRecipients())->toBe([])
            ->and(Notice::query()->sole()->next_stage_at->toIso8601String())->toBe('2026-10-15T06:00:00+00:00');
    });
});
