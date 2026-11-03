<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Konventix\Compliance\Models\AuditLogEntry;
use Konventix\Identity\Models\User;
use Konventix\Messaging\Actions\AdvanceNotice;
use Konventix\Messaging\Actions\DeleteNoticeGroup;
use Konventix\Messaging\Actions\SaveNoticeChain;
use Konventix\Messaging\Events\NoticeStageReached;
use Konventix\Messaging\Notices\NoticeDelivery;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Operators\OperatorContext;
use Konventix\Platform\Operators\OperatorSettings;
use Konventix\Support\Actions\TransitionSupportRequest;
use Konventix\Support\Enums\MessageVisibility;
use Konventix\Support\Enums\Permission;
use Konventix\Support\Enums\SupportRequestState;
use Konventix\Support\Events\SupportRequestOpened;
use Konventix\Support\Models\SupportRequest;
use Konventix\Support\Models\SupportRequestMessage;

/*
 * The escalation of a new request (#464, D-ESC-01 … D-ESC-12) — since #649
 * AP4 the request's notice on Messaging's chains. The behaviour asserted here
 * is unchanged; what moved is the storage (stage runs instead of
 * `support_request_escalations`, the notice's clock instead of the
 * request's), the tick (`messaging:advance-notices`) and the audit event
 * (`NoticeStageReached`).
 */

beforeEach(function (): void {
    $this->operator = supportOperator('admin.escalate.test');
    $this->brand = Brand::factory()->for($this->operator)->create();
    $this->admin = supportConsoleUser($this->operator, roleName: 'Escalation Admin');
    // The suite's default brand is older than the test operator, so a console filing needs the operator named.
    app(OperatorContext::class)->set($this->operator);
    Queue::fake();
    $this->travelTo(CarbonImmutable::parse('2026-10-14 10:00:00', 'UTC'));
});

function supportEscalationOpen(SupportRequest $request): void
{
    event(new SupportRequestOpened(
        requestId: (string) $request->getKey(),
        brandId: $request->filed_on_brand_id,
        userId: null,
        categories: ['function'],
        release: null,
    ));
}

function supportEscalationRecipients(): array
{
    return supportQueuedSends('support.request-notice')->pluck('message.recipientId')->unique()->values()->all();
}

it('notifies only stage one when a request opens and schedules stage two', function (): void {
    $first = supportEscalationDesk($this->brand->id, 'Desk A');
    $second = supportEscalationDesk($this->brand->id, 'Desk B');
    supportEscalationStage($this->operator->getKey(), 1, [$first->id]);
    supportEscalationStage($this->operator->getKey(), 2, [$second->id], delay: 30);
    $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();
    expect($request->hasReaction())->toBeFalse();

    supportEscalationOpen($request);

    $row = supportStageRuns()->sole();

    expect(supportEscalationRecipients())->toBe([$first->id])
        ->and($row->stage_position)->toBe(1)
        ->and($row->notified_user_ids)->toBe([$first->id])
        ->and($row->skipped_user_ids)->toBe([])
        ->and(supportEscalationReached($request))->toBe(1)
        ->and(supportEscalationClock($request)->equalTo(now()->addMinutes(30)))->toBeTrue();
});

it('keeps the notice payload and topic unchanged (D-ESC-07)', function (): void {
    $desk = supportEscalationDesk($this->brand->id, 'Desk A');
    supportEscalationStage($this->operator->getKey(), 1, [$desk->id]);
    $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();

    supportEscalationOpen($request);

    $message = supportQueuedSends('support.request-notice')->first()->message;

    expect($message->topicKey)->toBe('support.requests')
        ->and($message->urgent)->toBeTrue()
        ->and($message->payload->toArray()['title'])->toBe('New support request :reference · :categories')
        ->and($message->brandId)->toBe($this->brand->id)
        // D-NTF-04: Support keeps its own reactions; its mail offers no
        // acknowledgement link.
        ->and($message->payload->toArray())->not->toHaveKey('acknowledgeUrl');
});

it('announces a stage one without a night pause at once, even at 23:30', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-14 23:30:00', 'UTC'));
    $desk = supportEscalationDesk($this->brand->id, 'Desk A');
    $later = supportEscalationDesk($this->brand->id, 'Desk B');
    supportEscalationStage($this->operator->getKey(), 1, [$desk->id]);
    supportEscalationStage($this->operator->getKey(), 2, [$later->id], delay: 30, pause: true);
    $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();

    supportEscalationOpen($request);

    expect(supportEscalationRecipients())->toBe([$desk->id])
        // The pause applies to the delay of stage two: 08:00 + 30 minutes.
        ->and(supportEscalationClock($request)->toIso8601String())->toBe('2026-10-15T08:30:00+00:00');
});

it('sends an immediate stage one for a guest, an account and a console filing', function (string $kind): void {
    $desk = $kind === 'console' ? $this->admin : supportEscalationDesk($this->brand->id, 'Desk A');
    supportEscalationStage($this->operator->getKey(), 1, [$desk->id]);
    $factory = SupportRequest::factory();
    $request = match ($kind) {
        'guest' => $factory->filedOnBrand($this->brand->id)->byGuest('guest@example.test')->create(),
        'account' => $factory->filedOnBrand($this->brand->id)->byUser(User::factory()->create()->id)->create(),
        'console' => $factory->create(),
    };

    supportEscalationOpen($request);

    expect(supportEscalationRecipients())->toBe([$desk->id])
        ->and(supportEscalationReached($request))->toBe(1);
})->with(['guest', 'account', 'console']);

it('arms a delayed stage one and lets the tick send it after the delay', function (): void {
    $first = supportEscalationDesk($this->brand->id, 'Desk A');
    $second = supportEscalationDesk($this->brand->id, 'Desk B');
    supportEscalationStage($this->operator->getKey(), 1, [$first->id], delay: 15, pause: false);
    supportEscalationStage($this->operator->getKey(), 2, [$second->id], delay: 30, pause: false);
    $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();

    supportEscalationOpen($request);

    expect(supportEscalationRecipients())->toBe([])
        ->and(supportStageRuns()->count())->toBe(0)
        ->and(supportEscalationReached($request))->toBe(0)
        ->and(supportEscalationClock($request)->equalTo(now()->addMinutes(15)))->toBeTrue();

    $this->travelTo(now()->addMinutes(14));
    $this->artisan('messaging:advance-notices')->expectsOutputToContain('0 notice(s) advanced')->assertSuccessful();
    $this->travelTo(now()->addMinute());
    $this->artisan('messaging:advance-notices')->expectsOutputToContain('1 notice(s) advanced')->assertSuccessful();

    expect(supportEscalationRecipients())->toBe([$first->id])
        ->and(supportEscalationReached($request))->toBe(1)
        // Stage 2 counts from stage 1's notice (D-ESC-03), not from the opening.
        ->and(supportEscalationClock($request)->equalTo(now()->addMinutes(30)))->toBeTrue();
});

it('counts the stage one delay from the opening, not from when the listener ran', function (): void {
    $desk = supportEscalationDesk($this->brand->id, 'Desk A');
    supportEscalationStage($this->operator->getKey(), 1, [$desk->id], delay: 15, pause: false);
    $this->travelTo(CarbonImmutable::parse('2026-10-14 10:00:00', 'UTC'));
    $late = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();
    $old = SupportRequest::factory()->filedOnBrand($this->brand->id)->create(['created_at' => CarbonImmutable::parse('2026-10-14 09:40:00', 'UTC')]);
    $this->travelTo(CarbonImmutable::parse('2026-10-14 10:05:00', 'UTC'));

    supportEscalationOpen($late);
    expect(supportEscalationClock($late)->toIso8601String())->toBe('2026-10-14T10:15:00+00:00');

    supportEscalationOpen($old);
    expect(supportEscalationReached($old))->toBe(1)
        ->and(supportEscalationRecipients())->toBe([$desk->id]);
});

it('does not send a delayed stage one after a reaction', function (string $reaction): void {
    $first = supportEscalationDesk($this->brand->id, 'Desk A');
    supportEscalationStage($this->operator->getKey(), 1, [$first->id], delay: 15, pause: false);
    $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();
    supportEscalationOpen($request);

    // forceFill keeps the armed clock: this proves the Action's own check
    // (D-ESC-05), not only the clearing done by the reacting Actions.
    match ($reaction) {
        'seen' => $request->forceFill(['seen_at' => now()])->save(),
        'assigned' => $request->forceFill(['assigned_to_user_id' => $first->id])->save(),
        'state' => $request->forceFill(['state' => SupportRequestState::InProgress])->save(),
        'staff message' => SupportRequestMessage::query()->create([
            'support_request_id' => $request->getKey(), 'author_user_id' => $first->id,
            'visibility' => MessageVisibility::Internal, 'body' => 'on it',
        ]),
    };

    $this->travelTo(now()->addMinutes(16));
    $this->artisan('messaging:advance-notices')->assertSuccessful();

    expect(supportEscalationRecipients())->toBe([])
        ->and(supportStageRuns()->count())->toBe(0)
        ->and(supportEscalationClock($request))->toBeNull();
})->with(['seen', 'assigned', 'state', 'staff message']);

it('holds a stage one with a night pause until 08:00 in the brand zone', function (): void {
    supportEscalationTimezone($this->brand->id, 'Europe/Berlin');
    $this->travelTo(CarbonImmutable::parse('2026-10-14 21:00:00', 'UTC')); // 23:00 CEST
    $desk = supportEscalationDesk($this->brand->id, 'Desk A');
    supportEscalationStage($this->operator->getKey(), 1, [$desk->id], delay: 0, pause: true);
    $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();

    supportEscalationOpen($request);

    expect(supportEscalationRecipients())->toBe([])
        ->and(supportEscalationClock($request)->toIso8601String())->toBe('2026-10-15T06:00:00+00:00');

    $this->travelTo(CarbonImmutable::parse('2026-10-15 06:00:00', 'UTC'));
    $this->artisan('messaging:advance-notices')->assertSuccessful();

    expect(supportEscalationRecipients())->toBe([$desk->id]);
});

it('sends a stage one with delay 0 and a night pause at once during the day', function (): void {
    $desk = supportEscalationDesk($this->brand->id, 'Desk A');
    supportEscalationStage($this->operator->getKey(), 1, [$desk->id], delay: 0, pause: true);
    $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();

    supportEscalationOpen($request);

    expect(supportEscalationRecipients())->toBe([$desk->id])
        ->and(supportEscalationReached($request))->toBe(1);
});

it('arms the retry of a failed opening at the stage one due time, not one minute ahead', function (): void {
    $desk = supportEscalationDesk($this->brand->id, 'Desk A');
    supportEscalationStage($this->operator->getKey(), 1, [$desk->id], delay: 15, pause: false);
    $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();
    $failures = 0;
    // Fails the first stage lookup (inside the raise) only; the retry arm's own lookup works.
    DB::listen(function ($query) use (&$failures): void {
        if ($failures === 0 && str_contains($query->sql, 'messaging_chain_stages')) {
            $failures++;

            throw new RuntimeException('stages down');
        }
    });

    supportEscalationOpen($request);

    expect($failures)->toBe(1)
        ->and(supportEscalationClock($request)->toIso8601String())->toBe('2026-10-14T10:15:00+00:00');
});

it('does not send a delayed stage one early when the opening and its retry arm both fail', function (): void {
    $desk = supportEscalationDesk($this->brand->id, 'Desk A');
    supportEscalationStage($this->operator->getKey(), 1, [$desk->id], delay: 60, pause: false);
    $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();
    $stagesDown = true;
    DB::listen(function ($query) use (&$stagesDown): void {
        if ($stagesDown && str_contains($query->sql, 'messaging_chain_stages')) {
            throw new RuntimeException('stages down');
        }
    });

    supportEscalationOpen($request);
    $stagesDown = false;

    // Both lookups failed: the clock is now + 1 minute, ahead of nothing.
    expect(supportEscalationClock($request)->equalTo(now()->addMinute()))->toBeTrue();

    $this->travelTo(now()->addMinute());
    $this->artisan('messaging:advance-notices')->assertSuccessful();

    expect(supportEscalationRecipients())->toBe([])
        ->and(supportEscalationReached($request))->toBe(0)
        ->and(supportEscalationClock($request)->toIso8601String())->toBe('2026-10-14T11:00:00+00:00');
});

it('notifies stage two later, once, and schedules nothing after the last stage', function (): void {
    $first = supportEscalationDesk($this->brand->id, 'Desk A');
    $second = supportEscalationDesk($this->brand->id, 'Desk B');
    supportEscalationStage($this->operator->getKey(), 1, [$first->id]);
    supportEscalationStage($this->operator->getKey(), 2, [$second->id], delay: 30);
    $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();
    supportEscalationOpen($request);
    Queue::fake();

    $this->travelTo(now()->addMinutes(31));
    $row = supportEscalationAdvance($request);

    expect($row?->stage_position)->toBe(2)
        ->and($row?->notified_user_ids)->toBe([$second->id])
        ->and(supportEscalationRecipients())->toBe([$second->id])
        ->and(supportEscalationReached($request))->toBe(2)
        ->and(supportEscalationClock($request))->toBeNull();
});

it('stops at every kind of reaction and clears the clock', function (string $reaction): void {
    $first = supportEscalationDesk($this->brand->id, 'Desk A');
    $second = supportEscalationDesk($this->brand->id, 'Desk B');
    supportEscalationStage($this->operator->getKey(), 1, [$first->id]);
    supportEscalationStage($this->operator->getKey(), 2, [$second->id]);
    $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();
    supportEscalationOpen($request);
    Queue::fake();

    match ($reaction) {
        'seen' => $request->forceFill(['seen_at' => now()])->save(),
        'assigned' => $request->forceFill(['assigned_to_user_id' => $first->id])->save(),
        'state' => $request->forceFill(['state' => SupportRequestState::InProgress])->save(),
        'staff message' => SupportRequestMessage::query()->create([
            'support_request_id' => $request->getKey(), 'author_user_id' => $first->id,
            'visibility' => MessageVisibility::Internal, 'body' => 'on it',
        ]),
    };

    expect(supportEscalationAdvance($request))->toBeNull()
        ->and(supportQueuedSends('support.request-notice'))->toHaveCount(0)
        ->and(supportEscalationClock($request))->toBeNull()
        ->and(supportStageRuns()->count())->toBe(1);
})->with(['seen', 'assigned', 'state', 'staff message']);

it('does not treat the reporter’s own reply as a reaction', function (): void {
    $reporter = supportRecipient($this->brand->id);
    $second = supportEscalationDesk($this->brand->id, 'Desk B');
    supportEscalationStage($this->operator->getKey(), 1, [supportEscalationDesk($this->brand->id, 'Desk A')->id]);
    supportEscalationStage($this->operator->getKey(), 2, [$second->id]);
    $request = SupportRequest::factory()->byUser($reporter->id)->filedOnBrand($this->brand->id)->create();
    supportEscalationOpen($request);
    SupportRequestMessage::query()->create([
        'support_request_id' => $request->getKey(), 'author_user_id' => $reporter->id,
        'visibility' => MessageVisibility::External, 'body' => 'still broken',
    ]);

    expect(supportEscalationAdvance($request))->not->toBeNull();
});

it('does not notify when the request was seen after the tick loaded it (stale model)', function (): void {
    $second = supportEscalationDesk($this->brand->id, 'Desk B');
    supportEscalationStage($this->operator->getKey(), 1, [supportEscalationDesk($this->brand->id, 'Desk A')->id]);
    supportEscalationStage($this->operator->getKey(), 2, [$second->id]);
    $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();
    supportEscalationOpen($request);
    Queue::fake();

    // The tick loaded the notice with its clock before the request was seen.
    $stale = supportNotice($request);
    app(TransitionSupportRequest::class)->handle(SupportRequest::query()->findOrFail($request->getKey()), SupportRequestState::Seen);

    expect(app(AdvanceNotice::class)->handle($stale))->toBeNull()
        ->and(supportQueuedSends('support.request-notice'))->toHaveCount(0);
});

it('reaches a stage once, however often it is asked (concurrent ticks)', function (): void {
    $second = supportEscalationDesk($this->brand->id, 'Desk B');
    supportEscalationStage($this->operator->getKey(), 1, [supportEscalationDesk($this->brand->id, 'Desk A')->id]);
    supportEscalationStage($this->operator->getKey(), 2, [$second->id]);
    $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();
    supportEscalationOpen($request);
    Queue::fake();

    // Two ticks that both loaded the notice while stage 2 was next.
    $first = supportNotice($request);
    $second = supportNotice($request);
    $one = app(AdvanceNotice::class)->handle($first);
    $two = app(AdvanceNotice::class)->handle($second);

    expect($one?->stage_position)->toBe(2)->and($two)->toBeNull()
        ->and(supportStageRuns()->where('stage_position', 2)->count())->toBe(1)
        ->and(supportQueuedSends('support.request-notice'))->toHaveCount(2); // one person, In-App + Mail
});

it('treats a row that appeared between check and insert as already reached', function (): void {
    $second = supportEscalationDesk($this->brand->id, 'Desk B');
    supportEscalationStage($this->operator->getKey(), 1, [supportEscalationDesk($this->brand->id, 'Desk A')->id]);
    supportEscalationStage($this->operator->getKey(), 2, [$second->id]);
    $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();
    // Stage 1 reached; a concurrent writer recorded stage 2 already.
    supportEscalationNotice($request, stageReached: 1, clock: now());
    supportEscalationRow($request, 2, [$second->id]);

    expect(supportEscalationAdvance($request))->toBeNull()
        ->and(supportQueuedSends('support.request-notice'))->toHaveCount(0);
});

it('treats a unique violation on the stage row as the other writer winning (#483)', function (): void {
    $second = supportEscalationDesk($this->brand->id, 'Desk B');
    supportEscalationStage($this->operator->getKey(), 1, [supportEscalationDesk($this->brand->id, 'Desk A')->id]);
    supportEscalationStage($this->operator->getKey(), 2, [$second->id]);
    $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();
    $notice = supportEscalationNotice($request, stageReached: 1, clock: now());
    $raced = false;
    // Past the pre-check, before the insert: another writer records stage 2
    // on its own connection's terms — here, inside the same transaction, so
    // the insert meets the unique key exactly as a concurrent one would.
    DB::listen(function ($query) use (&$raced, $notice): void {
        if (! $raced && str_contains($query->sql, 'from "messaging_notice_stage_runs"') && str_contains($query->sql, 'exists')) {
            $raced = true;
            DB::table('messaging_notice_stage_runs')->insert([
                'id' => (string) Str::ulid(), 'notice_id' => $notice->id, 'stage_position' => 2,
                'notified_user_ids' => '[]', 'skipped_user_ids' => '[]', 'on_call_gap' => false, 'reached_at' => now(),
            ]);
        }
    });

    expect(supportEscalationAdvance($request))->toBeNull()
        ->and($raced)->toBeTrue()
        ->and(supportQueuedSends('support.request-notice'))->toHaveCount(0);
});

it('notifies a person in two stages once, at the earlier one', function (): void {
    $a = supportEscalationDesk($this->brand->id, 'Desk A');
    $b = supportEscalationDesk($this->brand->id, 'Desk B');
    $c = supportEscalationDesk($this->brand->id, 'Desk C');
    supportEscalationStage($this->operator->getKey(), 1, [$a->id]);
    supportEscalationStage($this->operator->getKey(), 2, [$a->id, $b->id]);
    supportEscalationStage($this->operator->getKey(), 3, [$b->id, $c->id]);
    $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();
    supportEscalationOpen($request);

    $this->travelTo(now()->addMinutes(31));
    $two = supportEscalationAdvance($request);
    $this->travelTo(now()->addMinutes(31));
    $three = supportEscalationAdvance($request);

    expect($two->notified_user_ids)->toBe([$b->id])->and($three->notified_user_ids)->toBe([$c->id]);
});

describe('stages naming roles and groups (#495)', function (): void {
    it('notifies a role stage and records the resolved people', function (): void {
        $viewer = supportRoleMember($this->brand->id, 'Technik');
        $second = supportRoleMember($this->brand->id, 'Technik');
        // A holder of a role of another name, which cannot view: reached through a group.
        $triageOnly = supportRoleMember($this->brand->id, 'Triage only', ['support.triage-requests']);
        $group = supportEscalationGroup($this->operator->getKey(), 'Triagers', [$triageOnly->id]);
        supportEscalationStage($this->operator->getKey(), 1, [], groupIds: [$group->id], roleKeys: ['name:Technik']);
        $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();

        supportEscalationOpen($request);

        $row = supportStageRuns()->sole();

        expect($row->notified_user_ids)->toEqualCanonicalizing([$viewer->id, $second->id])
            ->and($row->skipped_user_ids)->toBe([$triageOnly->id])
            ->and(supportEscalationRecipients())->toEqualCanonicalizing([$viewer->id, $second->id]);
    });

    it('notifies a person reached by name, by group and by role once, at the earliest stage', function (): void {
        $person = supportRoleMember($this->brand->id, 'Technik');
        $group = supportEscalationGroup($this->operator->getKey(), 'G', [$person->id]);
        supportEscalationStage($this->operator->getKey(), 1, [$person->id], groupIds: [$group->id]);
        supportEscalationStage($this->operator->getKey(), 2, [], delay: 30, roleKeys: ['name:Technik']);
        $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();
        supportEscalationOpen($request);
        Queue::fake();

        $this->travelTo(now()->addMinutes(31));
        $two = supportEscalationAdvance($request);

        expect(supportStageRuns()->where('stage_position', 1)->sole()->notified_user_ids)->toBe([$person->id])
            ->and($two?->notified_user_ids)->toBe([])
            ->and(supportEscalationRecipients())->toBe([]);
    });

    it('records a stage whose only group was deleted and goes on to the next stage', function (): void {
        Log::spy();
        $first = supportEscalationDesk($this->brand->id, 'Desk A');
        $member = supportEscalationDesk($this->brand->id, 'Desk B');
        $group = supportEscalationGroup($this->operator->getKey(), 'Doomed', [$member->id]);
        supportEscalationStage($this->operator->getKey(), 1, [$first->id]);
        supportEscalationStage($this->operator->getKey(), 2, [], delay: 30, groupIds: [$group->id]);
        supportEscalationStage($this->operator->getKey(), 3, [$first->id], delay: 30);
        $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();
        supportEscalationOpen($request);
        app(DeleteNoticeGroup::class)->handle($group);

        $this->travelTo(now()->addMinutes(31));
        $two = supportEscalationAdvance($request);

        expect($two?->notified_user_ids)->toBe([])
            ->and(supportEscalationReached($request))->toBe(2)
            ->and(supportEscalationClock($request))->not->toBeNull();
        Log::shouldHaveReceived('warning')->withArgs(fn (string $m): bool => str_contains($m, 'reached nobody'))->once();
    });

    it('skips and records role holders who cannot open a console filing', function (): void {
        $other = Brand::factory()->for($this->operator)->create();
        $deskA = supportRoleMember($this->brand->id, 'Support Desk', defaultKey: 'support.desk');
        $deskB = supportRoleMember($other->id, 'Support Desk', defaultKey: 'support.desk');
        supportEscalationStage($this->operator->getKey(), 1, [$this->admin->id], roleKeys: ['default:support.desk']);
        $request = SupportRequest::factory()->create(); // console filing

        supportEscalationOpen($request);

        $row = supportStageRuns()->sole();

        expect($row->notified_user_ids)->toBe([$this->admin->id])
            ->and($row->skipped_user_ids)->toEqualCanonicalizing([$deskA->id, $deskB->id]);
    });
});

describe('recipient guard (D-ESC-09)', function (): void {
    it('skips and records members who cannot see the request, and still counts the stage as reached', function (): void {
        $viewer = supportEscalationDesk($this->brand->id, 'Desk A');
        $triageOnly = supportHolder($this->brand->id, [Permission::TriageRequests->value], 'Triage only');
        $ghost = (string) Str::ulid(); // deleted account: no roles, unknown to the directory
        supportEscalationStage($this->operator->getKey(), 1, [$viewer->id, $triageOnly->id, $ghost]);
        supportEscalationStage($this->operator->getKey(), 2, [supportEscalationDesk($this->brand->id, 'Desk B')->id]);
        $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();

        supportEscalationOpen($request);

        $row = supportStageRuns()->sole();

        expect($row->notified_user_ids)->toBe([$viewer->id])
            ->and($row->skipped_user_ids)->toEqualCanonicalizing([$triageOnly->id, $ghost])
            ->and(supportEscalationRecipients())->toBe([$viewer->id])
            ->and(supportEscalationReached($request))->toBe(1)
            ->and(supportEscalationClock($request))->not->toBeNull();
    });

    it('still schedules the next stage when every member of a stage was skipped', function (): void {
        Log::spy();
        supportEscalationStage($this->operator->getKey(), 1, [(string) Str::ulid()]);
        supportEscalationStage($this->operator->getKey(), 2, [supportEscalationDesk($this->brand->id, 'Desk B')->id]);
        $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();

        supportEscalationOpen($request);

        expect(supportQueuedSends('support.request-notice'))->toHaveCount(0)
            ->and(supportEscalationClock($request))->not->toBeNull();
        Log::shouldHaveReceived('warning')->withArgs(fn (string $m): bool => str_contains($m, 'reached nobody'))->once();
    });

    it('notifies at a later stage a member who was skipped earlier and has access by then', function (): void {
        $late = supportHolder($this->brand->id, [Permission::TriageRequests->value], 'Late');
        supportEscalationStage($this->operator->getKey(), 1, [$late->id]);
        supportEscalationStage($this->operator->getKey(), 2, [$late->id]);
        $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();
        supportEscalationOpen($request);
        // Access granted in the meantime.
        supportHolder($this->brand->id, [Permission::ViewRequests->value], 'View later')->forceFill([])->getKey();
        DB::table('model_has_roles')->insert([
            'role_id' => Role::query()->where('name', 'View later')->value('id'),
            'model_type' => $late->getMorphClass(), 'model_id' => $late->id, 'brand_id' => $this->brand->id,
        ]);

        $this->travelTo(now()->addMinutes(31));
        $row = supportEscalationAdvance($request);

        expect($row->notified_user_ids)->toBe([$late->id]);
    });
});

describe('fallback without stages (D-ESC-08)', function (): void {
    it('notifies the operator’s admins first and the brand’s triage holders after 240 minutes of day', function (): void {
        $this->travelTo(CarbonImmutable::parse('2026-10-14 19:00:00', 'UTC'));
        $desk = supportEscalationDesk($this->brand->id, 'Desk A');
        $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();

        supportEscalationOpen($request);

        expect(supportEscalationRecipients())->toBe([$this->admin->id])
            // 19:00 + 240 min crosses 22:00 with 60 min left: 09:00 next morning.
            ->and(supportEscalationClock($request)->toIso8601String())->toBe('2026-10-15T09:00:00+00:00');

        Queue::fake();
        $this->travelTo(supportEscalationClock($request));
        $row = supportEscalationAdvance($request);

        expect($row->notified_user_ids)->toBe([$desk->id])
            ->and(supportEscalationClock($request))->toBeNull();
    });

    it('keeps the fallback stage one immediate', function (): void {
        $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();

        supportEscalationOpen($request);

        expect(supportEscalationRecipients())->toBe([$this->admin->id])
            ->and(supportEscalationReached($request))->toBe(1);
    });

    it('has stage one only for a console filing', function (): void {
        $request = SupportRequest::factory()->create();

        supportEscalationOpen($request);

        expect(supportEscalationRecipients())->toBe([$this->admin->id])
            ->and(supportEscalationClock($request))->toBeNull();
    });
});

it('counts the night in the timezone of the brand the request was filed on', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-14 19:30:00', 'UTC'));
    $newYork = Brand::factory()->for($this->operator)->create();
    supportEscalationTimezone($this->brand->id, 'Europe/Berlin');
    supportEscalationTimezone($newYork->id, 'America/New_York');
    supportEscalationStage($this->operator->getKey(), 1, [$this->admin->id]);
    supportEscalationStage($this->operator->getKey(), 2, [supportConsoleUser($this->operator, roleName: 'Escalation Two')->id], delay: 120, pause: true);
    $berlinRequest = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();
    $newYorkRequest = SupportRequest::factory()->filedOnBrand($newYork->id)->create();
    $consoleRequest = SupportRequest::factory()->create();

    foreach ([$berlinRequest, $newYorkRequest, $consoleRequest] as $request) {
        supportEscalationOpen($request);
    }

    expect(supportEscalationClock($berlinRequest)->toIso8601String())->toBe('2026-10-15T07:30:00+00:00')
        ->and(supportEscalationClock($newYorkRequest)->toIso8601String())->toBe('2026-10-14T21:30:00+00:00')
        // The console uses the application zone (UTC): 19:30 + 120 min = 21:30, 22:00 is not crossed.
        ->and(supportEscalationClock($consoleRequest)->toIso8601String())->toBe('2026-10-14T21:30:00+00:00');
});

describe('stage list edited while pending', function (): void {
    it('stops when the list shrank below the next position and clears the clock', function (): void {
        supportEscalationStage($this->operator->getKey(), 1, [$this->admin->id]);
        $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();
        supportEscalationNotice($request, stageReached: 2, clock: now());

        expect(supportEscalationAdvance($request))->toBeNull()
            ->and(supportEscalationClock($request))->toBeNull();
    });

    it('switches to the fallback when the list was emptied, without re-notifying earlier recipients', function (): void {
        $desk = supportEscalationDesk($this->brand->id, 'Desk A');
        $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();
        supportEscalationNotice($request, stageReached: 1, clock: now());
        supportEscalationRow($request, 1, [$this->admin->id]);

        $row = supportEscalationAdvance($request);

        expect($row->notified_user_ids)->toBe([$desk->id]);
    });

    it('does not recompute a stored due time when a delay is edited', function (): void {
        // #483: this used to change a stage row and read the clock back
        // without running any code; now the chain is saved through its own
        // Action and the tick runs before the stored time.
        $desk = supportEscalationDesk($this->brand->id, 'Desk B');
        supportEscalationStage($this->operator->getKey(), 1, [$this->admin->id]);
        supportEscalationStage($this->operator->getKey(), 2, [$desk->id], delay: 30, pause: false);
        $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();
        supportEscalationOpen($request);
        $due = now()->addMinutes(30);

        app(SaveNoticeChain::class)->handle($this->operator->getKey(), 'support.request-opened', NoticeDelivery::Chain, [
            ['delayMinutes' => 0, 'pauseAtNight' => false, 'userIds' => [$this->admin->id], 'groupIds' => [], 'roleKeys' => [], 'brandIds' => null, 'includesOnCall' => false],
            ['delayMinutes' => 600, 'pauseAtNight' => false, 'userIds' => [$desk->id], 'groupIds' => [], 'roleKeys' => [], 'brandIds' => null, 'includesOnCall' => false],
        ]);
        $this->travelTo(now()->addMinutes(29));
        $this->artisan('messaging:advance-notices')->assertSuccessful();

        expect(supportEscalationClock($request)->equalTo($due))->toBeTrue();

        $this->travelTo($due);
        $this->artisan('messaging:advance-notices')->assertSuccessful();

        expect(supportEscalationReached($request))->toBe(2);
    });
});

it('audits every stage notice as the system', function (): void {
    $desk = supportEscalationDesk($this->brand->id, 'Desk A');
    $ghost = (string) Str::ulid();
    supportEscalationStage($this->operator->getKey(), 1, [$desk->id, $ghost]);
    $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();

    supportEscalationOpen($request);

    $entry = AuditLogEntry::query()->where('action', 'messaging.notice.stage-reached')->sole();

    expect($entry->subject_id)->toBe(supportNotice($request)->id)
        ->and($entry->context['type'])->toBe('support.request-opened')
        ->and($entry->context['subject'])->toBe('support_request:'.$request->getKey())
        ->and($entry->context['stage'])->toBe(1)
        ->and($entry->context['notified'])->toBe($desk->id)
        ->and($entry->context['skipped'])->toBe($ghost)
        // #483: the actor, not only the row — the system did this.
        ->and($entry->actor_type)->toBe('system')
        ->and($entry->actor_user_id)->toBeNull();
});

it('warns rather than failing the report when no stage resolves a recipient', function (): void {
    Log::spy();
    $request = SupportRequest::factory()->filedOnBrand(Brand::factory()->for(supportOperator('admin.empty.test'))->create()->id)->create();

    supportEscalationOpen($request);

    expect(SupportRequest::query()->count())->toBe(1);
    Log::shouldHaveReceived('warning')->withArgs(fn (string $m): bool => str_contains($m, 'reached nobody'))->once();
});

it('rolls the stage back when the notice payload cannot be built, so the next tick retries', function (): void {
    $first = supportEscalationDesk($this->brand->id, 'Desk A');
    supportEscalationStage($this->operator->getKey(), 1, [$first->id]);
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

    supportEscalationNotice($request, clock: now());

    expect(fn () => supportEscalationAdvance($request))->toThrow(RuntimeException::class);
    expect(supportStageRuns()->count())->toBe(0)
        ->and(supportQueuedSends('support.request-notice'))->toHaveCount(0);

    $broken->on = false;
    $row = supportEscalationAdvance($request);

    expect($row)->not->toBeNull()
        ->and(supportEscalationRecipients())->toBe([$first->id]);
});

it('still sends the mails and logs when the audit event listener throws', function (): void {
    $first = supportEscalationDesk($this->brand->id, 'Desk A');
    supportEscalationStage($this->operator->getKey(), 1, [$first->id]);
    $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();
    Event::listen(NoticeStageReached::class, function (): void {
        throw new RuntimeException('audit down');
    });
    Log::spy();

    supportEscalationOpen($request);

    expect(supportStageRuns()->count())->toBe(1)
        ->and(supportEscalationRecipients())->toBe([$first->id]);
    Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context): bool => ($context['notice_id'] ?? null) === supportNotice($request)?->id && ($context['stage'] ?? null) === 1)->once();
});
