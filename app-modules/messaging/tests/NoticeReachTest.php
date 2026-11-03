<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Konventix\Messaging\Data\ArrayPayloadData;
use Konventix\Messaging\Models\Notice;
use Konventix\Messaging\Models\NoticeStageRun;
use Konventix\Messaging\Notices\ForgetNotices;
use Konventix\Messaging\Notices\NoticeReach;
use Konventix\Messaging\Notices\NoticeRequest;
use Konventix\Messaging\Notices\RaiseNotice;
use Konventix\Messaging\Notices\StopNoticeClocks;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;

/*
 * What a module with reactions of its own needs from its notices (#649
 * AP4, Support's D-ESC-05/-06 and design §4 "Purge"): how far a subject's
 * notice has come and whom stage 1 would reach (`NoticeReach`), stopping the
 * clock when the subject reacts (`StopNoticeClocks`), forgetting the notices
 * of a purged subject (`ForgetNotices`), and counting a delayed stage 1 from
 * when the subject happened (`NoticeRequest::$occurredAt`).
 */

beforeEach(function (): void {
    messagingNoticeFixtures();
    Queue::fake();
    $this->operator = Operator::factory()->create();
    $this->brand = Brand::factory()->for($this->operator)->create();
    $this->travelTo(CarbonImmutable::parse('2026-10-14 10:00:00', 'UTC'));
    $this->deskA = messagingNoticeDesk($this->brand->id, 'Desk A');
    $this->deskB = messagingNoticeDesk($this->brand->id, 'Desk B');
    $this->reach = app(NoticeReach::class);
});

it('reports how far a subject\'s notice has come', function (): void {
    messagingChainStage($this->operator->getKey(), 1, [$this->deskA->id]);
    messagingChainStage($this->operator->getKey(), 2, [$this->deskB->id], delay: 30, pause: false);

    expect($this->reach->progressOf('messaging-test.incident', 'messaging-test.thing', 'thing-1'))->toBeNull();

    messagingRaiseNotice($this->brand->id);
    $progress = $this->reach->progressOf('messaging-test.incident', 'messaging-test.thing', 'thing-1');

    expect($progress->reachedPositions)->toBe([1])
        ->and($progress->notifiedUserIds)->toBe([$this->deskA->id])
        ->and($progress->operatorId)->toBe($this->operator->getKey())
        ->and($progress->nextStageAt?->toIso8601String())->toBe('2026-10-14T10:30:00+00:00')
        ->and($progress->hasReachedAStage())->toBeTrue()
        ->and($progress->awaitsFirstStage())->toBeFalse()
        ->and($progress->acknowledged)->toBeFalse();
});

it('tells a pending stage one from a reached one', function (): void {
    messagingChainStage($this->operator->getKey(), 1, [$this->deskA->id], delay: 15, pause: false);

    messagingRaiseNotice($this->brand->id);
    $progress = $this->reach->progressOf('messaging-test.incident', 'messaging-test.thing', 'thing-1');

    expect($progress->awaitsFirstStage())->toBeTrue()
        ->and($progress->notifiedUserIds)->toBe([]);
});

it('names stage one\'s people for a brand, configured or by default', function (): void {
    $admin = messagingNoticeAdmin($this->operator->getKey());

    expect($this->reach->firstStageUserIds('messaging-test.incident', $this->brand->id))->toBe([$admin->id])
        ->and($this->reach->firstStageUserIds('messaging-test.unknown', $this->brand->id))->toBe([]);

    messagingChainStage($this->operator->getKey(), 1, [$this->deskB->id]);

    expect($this->reach->firstStageUserIds('messaging-test.incident', $this->brand->id))->toBe([$this->deskB->id]);
});

it('stops the clocks of one subject\'s notices only', function (): void {
    messagingChainStage($this->operator->getKey(), 1, [$this->deskA->id]);
    messagingChainStage($this->operator->getKey(), 2, [$this->deskB->id], delay: 30, pause: false);
    messagingRaiseNotice($this->brand->id, 'thing-1');
    messagingRaiseNotice($this->brand->id, 'thing-2');

    $stopped = app(StopNoticeClocks::class)->handle('messaging-test.thing', 'thing-1');

    expect($stopped)->toBe(1)
        ->and(Notice::query()->where('subject_id', 'thing-1')->sole()->next_stage_at)->toBeNull()
        ->and(Notice::query()->where('subject_id', 'thing-2')->sole()->next_stage_at)->not->toBeNull();
});

it('forgets the notices of deleted subjects with their stages', function (): void {
    messagingChainStage($this->operator->getKey(), 1, [$this->deskA->id]);
    messagingRaiseNotice($this->brand->id, 'thing-1');
    messagingRaiseNotice($this->brand->id, 'thing-2');

    expect(app(ForgetNotices::class)->handle('messaging-test.thing', ['thing-1']))->toBe(1)
        ->and(app(ForgetNotices::class)->handle('messaging-test.thing', []))->toBe(0)
        ->and(Notice::query()->pluck('subject_id')->all())->toBe(['thing-2'])
        ->and(NoticeStageRun::query()->count())->toBe(1);
});

it('counts a delayed stage one from when the subject happened, never from the future', function (): void {
    messagingChainStage($this->operator->getKey(), 1, [$this->deskA->id], delay: 15, pause: false);
    $raise = fn (string $subjectId, CarbonImmutable $at) => app(ActionDispatcher::class)->as(Actor::system('messaging:test'))->dispatch(RaiseNotice::class, new NoticeRequest(
        typeKey: 'messaging-test.incident',
        brandId: $this->brand->id,
        subjectType: 'messaging-test.thing',
        subjectId: $subjectId,
        dedupeKey: 'incident:'.$subjectId,
        payload: new ArrayPayloadData(['title' => 'Incident']),
        occurredAt: $at,
    ));

    $raise('early', now()->subMinutes(10));
    $raise('late', now()->subMinutes(20));
    $raise('future', now()->addHour());

    expect(Notice::query()->where('subject_id', 'early')->sole()->next_stage_at?->toIso8601String())->toBe('2026-10-14T10:05:00+00:00')
        ->and(Notice::query()->where('subject_id', 'late')->sole()->stage_reached)->toBe(1)
        ->and(Notice::query()->where('subject_id', 'future')->sole()->created_at?->toIso8601String())->toBe('2026-10-14T10:00:00+00:00');
});
