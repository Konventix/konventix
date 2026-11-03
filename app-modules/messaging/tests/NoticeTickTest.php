<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Queue;
use Konventix\Messaging\Console\AdvanceNoticesCommand;
use Konventix\Messaging\Models\Notice;
use Konventix\Messaging\Models\NoticeStageRun;
use Konventix\Messaging\Notices\NoticeDelivery;
use Konventix\Messaging\Notices\NoticeStates;
use Konventix\Messaging\Notices\NoticeTypeRegistry;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;

/*
 * `messaging:advance-notices` and the read side (#649 AP3): the tick works
 * through every due notice without a stuck one starving the rest, counts its
 * failures (#483), and is scheduled every minute without overlapping; the
 * timeline a module page shows is built from the stage runs.
 */

beforeEach(function (): void {
    messagingNoticeFixtures();
    $this->operator = Operator::factory()->create();
    $this->operator->forceFill(['admin_host' => 'admin.tick.test'])->save();
    $this->brand = Brand::factory()->for($this->operator)->create();
    $this->desk = messagingNoticeDesk($this->brand->id, 'Desk A');
    Queue::fake();
    $this->travelTo(CarbonImmutable::parse('2026-10-14 10:00:00', 'UTC'));
});

function messagingDueNotice(string $operatorId, string $brandId, string $subjectId, string $type = 'messaging-test.incident', ?CarbonImmutable $due = null): Notice
{
    return Notice::query()->create([
        'notice_type' => $type,
        'operator_id' => $operatorId,
        'brand_id' => $brandId,
        'subject_type' => 'messaging-test.thing',
        'subject_id' => $subjectId,
        'dedupe_key' => $type.':'.$subjectId,
        'delivery_mode' => NoticeDelivery::Chain,
        'payload' => ['title' => 'Incident '.$subjectId],
        'next_stage_at' => $due ?? now()->subMinute(),
    ]);
}

it('is scheduled every minute without overlapping, and the summaries hourly', function (): void {
    $events = collect(app(Schedule::class)->events());
    $tick = $events->first(fn ($event): bool => str_contains((string) $event->command, 'messaging:advance-notices'));
    $summaries = $events->first(fn ($event): bool => str_contains((string) $event->command, 'messaging:send-notice-summaries'));

    expect($tick?->expression)->toBe('* * * * *')
        ->and($tick?->withoutOverlapping)->toBeTrue()
        ->and($summaries?->expression)->toBe('0 * * * *')
        ->and($summaries?->withoutOverlapping)->toBeTrue();
});

it('works through more due notices than one batch', function (): void {
    messagingChainStage($this->operator->getKey(), 1, [$this->desk->id]);

    foreach (range(1, AdvanceNoticesCommand::CHUNK + 5) as $i) {
        messagingDueNotice($this->operator->getKey(), $this->brand->id, 'n'.$i);
    }

    $this->artisan('messaging:advance-notices')
        ->expectsOutputToContain((AdvanceNoticesCommand::CHUNK + 5).' notice(s) advanced, 0 failed')
        ->assertSuccessful();

    expect(NoticeStageRun::query()->count())->toBe(AdvanceNoticesCommand::CHUNK + 5);
});

it('counts a failing notice, re-arms it behind the others, and still advances the rest (#483)', function (): void {
    messagingChainStage($this->operator->getKey(), 1, [$this->desk->id]);
    // Oldest first: the broken one is at the head of the queue.
    $broken = messagingDueNotice($this->operator->getKey(), $this->brand->id, 'broken', due: now()->subHour());
    messagingDueNotice($this->operator->getKey(), $this->brand->id, 'fine-1');
    messagingDueNotice($this->operator->getKey(), $this->brand->id, 'fine-2');
    // Only the broken notice's subject fails to build its payload.
    $broken->forceFill(['subject_type' => 'messaging-test.broken-thing'])->save();
    app(NoticeTypeRegistry::class)->registerSubject('messaging-test.broken-thing', MessagingTestBrokenNoticeSubject::class);

    $this->artisan('messaging:advance-notices')
        ->expectsOutputToContain('2 notice(s) advanced, 1 failed')
        ->assertSuccessful();

    expect(NoticeStageRun::query()->count())->toBe(2)
        ->and($broken->refresh()->next_stage_at->equalTo(now()->addMinute()))->toBeTrue();
});

it('builds the timeline a module page shows: stages, names, skipped, next stage and acknowledgement', function (): void {
    $blind = messagingNoticeHolder($this->brand->id, ['messaging.view-message-content'], 'Blind');
    messagingChainStage($this->operator->getKey(), 1, [$this->desk->id, $blind->id]);
    messagingChainStage($this->operator->getKey(), 2, [$this->desk->id], delay: 30, pause: false);
    messagingRaiseNotice($this->brand->id, 'thing-9');

    $timelines = app(NoticeStates::class)->timelinesOf('messaging-test.thing', 'thing-9', $this->desk->id);

    expect($timelines)->toHaveCount(1)
        ->and($timelines[0]->typeLabel)->toBe('Test incident')
        ->and($timelines[0]->stages[0]->notified)->toBe([$this->desk->name])
        ->and($timelines[0]->stages[0]->skipped)->toBe([$blind->name])
        ->and($timelines[0]->nextStageAt)->toBe('2026-10-14T10:30:00+00:00')
        ->and($timelines[0]->state->canAcknowledge)->toBeTrue();

    Notice::query()->update(['acknowledged_at' => now(), 'acknowledged_by_user_id' => $this->desk->id, 'next_stage_at' => null]);
    $after = app(NoticeStates::class)->timelinesOf('messaging-test.thing', 'thing-9', $blind->id)[0];

    expect($after->state->acknowledgedBy)->toBe($this->desk->name)
        ->and($after->state->canAcknowledge)->toBeFalse()
        ->and($after->nextStageAt)->toBeNull()
        ->and(app(NoticeStates::class)->timelinesOf('messaging-test.thing', 'other', $this->desk->id))->toBe([]);
});
