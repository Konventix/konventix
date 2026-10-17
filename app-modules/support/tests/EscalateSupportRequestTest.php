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
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Operators\OperatorContext;
use Konventix\Platform\Operators\OperatorSettings;
use Konventix\Support\Actions\DeleteEscalationGroup;
use Konventix\Support\Actions\EscalateSupportRequest;
use Konventix\Support\Actions\TransitionSupportRequest;
use Konventix\Support\Enums\MessageVisibility;
use Konventix\Support\Enums\Permission;
use Konventix\Support\Enums\SupportRequestState;
use Konventix\Support\Events\SupportRequestEscalated;
use Konventix\Support\Events\SupportRequestOpened;
use Konventix\Support\Models\SupportRequest;
use Konventix\Support\Models\SupportRequestEscalation;
use Konventix\Support\Models\SupportRequestMessage;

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

    $row = SupportRequestEscalation::query()->sole();
    $request->refresh();

    expect(supportEscalationRecipients())->toBe([$first->id])
        ->and($row->stage_position)->toBe(1)
        ->and($row->notified_user_ids)->toBe([$first->id])
        ->and($row->skipped_user_ids)->toBe([])
        ->and($request->escalation_stage)->toBe(1)
        ->and($request->next_escalation_at->equalTo(now()->addMinutes(30)))->toBeTrue();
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
        ->and($message->brandId)->toBe($this->brand->id);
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
        ->and($request->refresh()->next_escalation_at->toIso8601String())->toBe('2026-10-15T08:30:00+00:00');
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
        ->and($request->refresh()->escalation_stage)->toBe(1);
})->with(['guest', 'account', 'console']);

it('arms a delayed stage one and lets the tick send it after the delay', function (): void {
    $first = supportEscalationDesk($this->brand->id, 'Desk A');
    $second = supportEscalationDesk($this->brand->id, 'Desk B');
    supportEscalationStage($this->operator->getKey(), 1, [$first->id], delay: 15, pause: false);
    supportEscalationStage($this->operator->getKey(), 2, [$second->id], delay: 30, pause: false);
    $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();

    supportEscalationOpen($request);

    expect(supportEscalationRecipients())->toBe([])
        ->and(SupportRequestEscalation::query()->count())->toBe(0)
        ->and($request->refresh()->escalation_stage)->toBe(0)
        ->and($request->next_escalation_at->equalTo(now()->addMinutes(15)))->toBeTrue();

    $this->travelTo(now()->addMinutes(14));
    $this->artisan('support:escalate')->expectsOutputToContain('0 request(s) escalated')->assertSuccessful();
    $this->travelTo(now()->addMinute());
    $this->artisan('support:escalate')->expectsOutputToContain('1 request(s) escalated')->assertSuccessful();

    expect(supportEscalationRecipients())->toBe([$first->id])
        ->and($request->refresh()->escalation_stage)->toBe(1)
        // Stage 2 counts from stage 1's notice (D-ESC-03), not from the opening.
        ->and($request->next_escalation_at->equalTo(now()->addMinutes(30)))->toBeTrue();
});

it('counts the stage one delay from the opening, not from when the listener ran', function (): void {
    $desk = supportEscalationDesk($this->brand->id, 'Desk A');
    supportEscalationStage($this->operator->getKey(), 1, [$desk->id], delay: 15, pause: false);
    $this->travelTo(CarbonImmutable::parse('2026-10-14 10:00:00', 'UTC'));
    $late = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();
    $old = SupportRequest::factory()->filedOnBrand($this->brand->id)->create(['created_at' => CarbonImmutable::parse('2026-10-14 09:40:00', 'UTC')]);
    $this->travelTo(CarbonImmutable::parse('2026-10-14 10:05:00', 'UTC'));

    app(EscalateSupportRequest::class)->opened($late);
    expect($late->refresh()->next_escalation_at->toIso8601String())->toBe('2026-10-14T10:15:00+00:00');

    app(EscalateSupportRequest::class)->opened($old);
    expect($old->refresh()->escalation_stage)->toBe(1)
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
    $this->artisan('support:escalate')->assertSuccessful();

    expect(supportEscalationRecipients())->toBe([])
        ->and(SupportRequestEscalation::query()->count())->toBe(0)
        ->and($request->refresh()->next_escalation_at)->toBeNull();
})->with(['seen', 'assigned', 'state', 'staff message']);

it('holds a stage one with a night pause until 08:00 in the brand zone', function (): void {
    supportEscalationTimezone($this->brand->id, 'Europe/Berlin');
    $this->travelTo(CarbonImmutable::parse('2026-10-14 21:00:00', 'UTC')); // 23:00 CEST
    $desk = supportEscalationDesk($this->brand->id, 'Desk A');
    supportEscalationStage($this->operator->getKey(), 1, [$desk->id], delay: 0, pause: true);
    $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();

    supportEscalationOpen($request);

    expect(supportEscalationRecipients())->toBe([])
        ->and($request->refresh()->next_escalation_at->toIso8601String())->toBe('2026-10-15T06:00:00+00:00');

    $this->travelTo(CarbonImmutable::parse('2026-10-15 06:00:00', 'UTC'));
    $this->artisan('support:escalate')->assertSuccessful();

    expect(supportEscalationRecipients())->toBe([$desk->id]);
});

it('sends a stage one with delay 0 and a night pause at once during the day', function (): void {
    $desk = supportEscalationDesk($this->brand->id, 'Desk A');
    supportEscalationStage($this->operator->getKey(), 1, [$desk->id], delay: 0, pause: true);
    $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();

    supportEscalationOpen($request);

    expect(supportEscalationRecipients())->toBe([$desk->id])
        ->and($request->refresh()->escalation_stage)->toBe(1);
});

it('arms the retry of a failed opening at the stage one due time, not one minute ahead', function (): void {
    $desk = supportEscalationDesk($this->brand->id, 'Desk A');
    supportEscalationStage($this->operator->getKey(), 1, [$desk->id], delay: 15, pause: false);
    $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();
    $failures = 0;
    // Fails the first stage lookup (inside `opened()`) only; the retry arm's own lookup works.
    DB::listen(function ($query) use (&$failures): void {
        if ($failures === 0 && str_contains($query->sql, 'support_escalation_stages')) {
            $failures++;

            throw new RuntimeException('stages down');
        }
    });

    supportEscalationOpen($request);

    expect($failures)->toBe(1)
        ->and($request->refresh()->next_escalation_at->toIso8601String())->toBe('2026-10-14T10:15:00+00:00');
});

it('does not send a delayed stage one early when the opening and its retry arm both fail', function (): void {
    $desk = supportEscalationDesk($this->brand->id, 'Desk A');
    supportEscalationStage($this->operator->getKey(), 1, [$desk->id], delay: 60, pause: false);
    $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();
    $stagesDown = true;
    DB::listen(function ($query) use (&$stagesDown): void {
        if ($stagesDown && str_contains($query->sql, 'support_escalation_stages')) {
            throw new RuntimeException('stages down');
        }
    });

    supportEscalationOpen($request);
    $stagesDown = false;

    // Both lookups failed: the clock is now + 1 minute, ahead of nothing.
    expect($request->refresh()->next_escalation_at->equalTo(now()->addMinute()))->toBeTrue();

    $this->travelTo(now()->addMinute());
    $this->artisan('support:escalate')->assertSuccessful();

    expect(supportEscalationRecipients())->toBe([])
        ->and($request->refresh()->escalation_stage)->toBe(0)
        ->and($request->next_escalation_at->toIso8601String())->toBe('2026-10-14T11:00:00+00:00');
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
    $row = app(EscalateSupportRequest::class)->handle($request->refresh(), 2);

    expect($row?->notified_user_ids)->toBe([$second->id])
        ->and(supportEscalationRecipients())->toBe([$second->id])
        ->and($request->refresh()->escalation_stage)->toBe(2)
        ->and($request->next_escalation_at)->toBeNull();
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

    expect(app(EscalateSupportRequest::class)->handle($request->refresh(), 2))->toBeNull()
        ->and(supportQueuedSends('support.request-notice'))->toHaveCount(0)
        ->and($request->refresh()->next_escalation_at)->toBeNull()
        ->and(SupportRequestEscalation::query()->count())->toBe(1);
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

    expect(app(EscalateSupportRequest::class)->handle($request->refresh(), 2))->not->toBeNull();
});

it('does not notify when the request was seen after the tick loaded it (stale model)', function (): void {
    $second = supportEscalationDesk($this->brand->id, 'Desk B');
    supportEscalationStage($this->operator->getKey(), 1, [supportEscalationDesk($this->brand->id, 'Desk A')->id]);
    supportEscalationStage($this->operator->getKey(), 2, [$second->id]);
    $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();
    supportEscalationOpen($request);
    Queue::fake();

    $stale = SupportRequest::query()->findOrFail($request->getKey());
    app(TransitionSupportRequest::class)->handle(SupportRequest::query()->findOrFail($request->getKey()), SupportRequestState::Seen);

    expect(app(EscalateSupportRequest::class)->handle($stale, 2))->toBeNull()
        ->and(supportQueuedSends('support.request-notice'))->toHaveCount(0);
});

it('reaches a stage once, however often it is asked (concurrent ticks)', function (): void {
    $second = supportEscalationDesk($this->brand->id, 'Desk B');
    supportEscalationStage($this->operator->getKey(), 1, [supportEscalationDesk($this->brand->id, 'Desk A')->id]);
    supportEscalationStage($this->operator->getKey(), 2, [$second->id]);
    $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();
    supportEscalationOpen($request);
    Queue::fake();

    $action = app(EscalateSupportRequest::class);
    $one = $action->handle(SupportRequest::query()->findOrFail($request->getKey()), 2);
    $two = $action->handle(SupportRequest::query()->findOrFail($request->getKey()), 2);

    expect($one)->not->toBeNull()->and($two)->toBeNull()
        ->and(SupportRequestEscalation::query()->where('stage_position', 2)->count())->toBe(1)
        ->and(supportQueuedSends('support.request-notice'))->toHaveCount(2); // one person, In-App + Mail
});

it('treats a row that appeared between check and insert as already reached', function (): void {
    $second = supportEscalationDesk($this->brand->id, 'Desk B');
    supportEscalationStage($this->operator->getKey(), 1, [supportEscalationDesk($this->brand->id, 'Desk A')->id]);
    supportEscalationStage($this->operator->getKey(), 2, [$second->id]);
    $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();
    supportEscalationRow($request, 2, [$second->id]);

    expect(app(EscalateSupportRequest::class)->handle($request, 2))->toBeNull()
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

    $two = app(EscalateSupportRequest::class)->handle($request->refresh(), 2);
    $three = app(EscalateSupportRequest::class)->handle($request->refresh(), 3);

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

        $row = SupportRequestEscalation::query()->sole();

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
        $two = app(EscalateSupportRequest::class)->handle($request->refresh(), 2);

        expect(SupportRequestEscalation::query()->where('stage_position', 1)->sole()->notified_user_ids)->toBe([$person->id])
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
        app(DeleteEscalationGroup::class)->handle($group);

        $this->travelTo(now()->addMinutes(31));
        $two = app(EscalateSupportRequest::class)->handle($request->refresh(), 2);

        expect($two?->notified_user_ids)->toBe([])
            ->and($request->refresh()->escalation_stage)->toBe(2)
            ->and($request->next_escalation_at)->not->toBeNull();
        Log::shouldHaveReceived('warning')->withArgs(fn (string $m): bool => str_contains($m, 'reached nobody'))->once();
    });

    it('skips and records role holders who cannot open a console filing', function (): void {
        $other = Brand::factory()->for($this->operator)->create();
        $deskA = supportRoleMember($this->brand->id, 'Support Desk', defaultKey: 'support.desk');
        $deskB = supportRoleMember($other->id, 'Support Desk', defaultKey: 'support.desk');
        supportEscalationStage($this->operator->getKey(), 1, [$this->admin->id], roleKeys: ['default:support.desk']);
        $request = SupportRequest::factory()->create(); // console filing

        supportEscalationOpen($request);

        $row = SupportRequestEscalation::query()->sole();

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

        $row = SupportRequestEscalation::query()->sole();

        expect($row->notified_user_ids)->toBe([$viewer->id])
            ->and($row->skipped_user_ids)->toEqualCanonicalizing([$triageOnly->id, $ghost])
            ->and(supportEscalationRecipients())->toBe([$viewer->id])
            ->and($request->refresh()->escalation_stage)->toBe(1)
            ->and($request->next_escalation_at)->not->toBeNull();
    });

    it('still schedules the next stage when every member of a stage was skipped', function (): void {
        Log::spy();
        supportEscalationStage($this->operator->getKey(), 1, [(string) Str::ulid()]);
        supportEscalationStage($this->operator->getKey(), 2, [supportEscalationDesk($this->brand->id, 'Desk B')->id]);
        $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();

        supportEscalationOpen($request);

        expect(supportQueuedSends('support.request-notice'))->toHaveCount(0)
            ->and($request->refresh()->next_escalation_at)->not->toBeNull();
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

        $row = app(EscalateSupportRequest::class)->handle($request->refresh(), 2);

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
            ->and($request->refresh()->next_escalation_at->toIso8601String())->toBe('2026-10-15T09:00:00+00:00');

        Queue::fake();
        $this->travelTo($request->next_escalation_at);
        $row = app(EscalateSupportRequest::class)->handle($request, 2);

        expect($row->notified_user_ids)->toBe([$desk->id])
            ->and($request->refresh()->next_escalation_at)->toBeNull();
    });

    it('keeps the fallback stage one immediate', function (): void {
        $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();

        supportEscalationOpen($request);

        expect(supportEscalationRecipients())->toBe([$this->admin->id])
            ->and($request->refresh()->escalation_stage)->toBe(1);
    });

    it('has stage one only for a console filing', function (): void {
        $request = SupportRequest::factory()->create();

        supportEscalationOpen($request);

        expect(supportEscalationRecipients())->toBe([$this->admin->id])
            ->and($request->refresh()->next_escalation_at)->toBeNull();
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
        app(EscalateSupportRequest::class)->handle($request, 1);
    }

    expect($berlinRequest->refresh()->next_escalation_at->toIso8601String())->toBe('2026-10-15T07:30:00+00:00')
        ->and($newYorkRequest->refresh()->next_escalation_at->toIso8601String())->toBe('2026-10-14T21:30:00+00:00')
        // The console uses the application zone (UTC): 19:30 + 120 min = 21:30, 22:00 is not crossed.
        ->and($consoleRequest->refresh()->next_escalation_at->toIso8601String())->toBe('2026-10-14T21:30:00+00:00');
});

describe('stage list edited while pending', function (): void {
    it('stops when the list shrank below the next position and clears the clock', function (): void {
        supportEscalationStage($this->operator->getKey(), 1, [$this->admin->id]);
        $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create([
            'escalation_stage' => 2, 'next_escalation_at' => now(),
        ]);

        expect(app(EscalateSupportRequest::class)->handle($request, 3))->toBeNull()
            ->and($request->refresh()->next_escalation_at)->toBeNull();
    });

    it('switches to the fallback when the list was emptied, without re-notifying earlier recipients', function (): void {
        $desk = supportEscalationDesk($this->brand->id, 'Desk A');
        $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();
        supportEscalationRow($request, 1, [$this->admin->id]);
        $request->forceFill(['escalation_stage' => 1, 'next_escalation_at' => now()])->save();

        $row = app(EscalateSupportRequest::class)->handle($request, 2);

        expect($row->notified_user_ids)->toBe([$desk->id]);
    });

    it('does not recompute a stored due time when a delay is edited', function (): void {
        $stage = supportEscalationStage($this->operator->getKey(), 2, [$this->admin->id], delay: 30);
        $due = now()->addMinutes(30);
        $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create(['escalation_stage' => 1, 'next_escalation_at' => $due]);

        $stage->forceFill(['delay_minutes' => 600])->save();

        expect($request->refresh()->next_escalation_at->equalTo($due))->toBeTrue();
    });
});

it('audits every stage notice as the system', function (): void {
    $desk = supportEscalationDesk($this->brand->id, 'Desk A');
    $ghost = (string) Str::ulid();
    supportEscalationStage($this->operator->getKey(), 1, [$desk->id, $ghost]);
    $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();

    app(EscalateSupportRequest::class)->handle($request, 1);

    $entry = AuditLogEntry::query()->where('action', 'support.request.escalated')->sole();

    expect($entry->subject_id)->toBe((string) $request->getKey())
        ->and($entry->context['stage'])->toBe(1)
        ->and($entry->context['notified'])->toBe($desk->id)
        ->and($entry->context['skipped'])->toBe($ghost);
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

    expect(fn () => app(EscalateSupportRequest::class)->handle($request, 1))->toThrow(RuntimeException::class);
    expect(SupportRequestEscalation::query()->count())->toBe(0)
        ->and(supportQueuedSends('support.request-notice'))->toHaveCount(0);

    $broken->on = false;
    $row = app(EscalateSupportRequest::class)->handle($request->refresh(), 1);

    expect($row)->not->toBeNull()
        ->and(supportEscalationRecipients())->toBe([$first->id]);
});

it('still sends the mails and logs when the audit event listener throws', function (): void {
    $first = supportEscalationDesk($this->brand->id, 'Desk A');
    supportEscalationStage($this->operator->getKey(), 1, [$first->id]);
    $request = SupportRequest::factory()->filedOnBrand($this->brand->id)->create();
    Event::listen(SupportRequestEscalated::class, function (): void {
        throw new RuntimeException('audit down');
    });
    Log::spy();

    $row = app(EscalateSupportRequest::class)->handle($request, 1);

    expect($row)->not->toBeNull()
        ->and(supportEscalationRecipients())->toBe([$first->id]);
    Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context): bool => ($context['request_id'] ?? null) === (string) $request->getKey() && ($context['stage'] ?? null) === 1)->once();
});
