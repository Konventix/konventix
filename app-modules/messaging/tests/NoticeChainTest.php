<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Konventix\Compliance\Models\AuditLogEntry;
use Konventix\Messaging\Actions\AdvanceNotice;
use Konventix\Messaging\Actions\SendNoticeSummaries;
use Konventix\Messaging\Contracts\OnCallRoster;
use Konventix\Messaging\Data\ArrayPayloadData;
use Konventix\Messaging\Events\NoticeStageReached;
use Konventix\Messaging\Models\ChainStage;
use Konventix\Messaging\Models\Notice;
use Konventix\Messaging\Models\NoticeSetting;
use Konventix\Messaging\Models\NoticeStageRun;
use Konventix\Messaging\Notices\NoticeDelivery;
use Konventix\Messaging\Notices\NoticeRequest;
use Konventix\Messaging\Notices\NoticeStageRunner;
use Konventix\Messaging\Notices\NoticeType;
use Konventix\Messaging\Notices\NoticeTypeRegistry;
use Konventix\Messaging\Notices\RaiseNotice;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Role;

/*
 * The generic notice chain (#649 AP3): Support's escalation suite
 * (EscalateSupportRequestTest, #464/#494/#495) ported to the engine every
 * module raises through, plus the brand filter, the on-call gap and the
 * delivery modes. The pretend module is `messagingNoticeFixtures()`.
 */

beforeEach(function (): void {
    messagingNoticeFixtures();
    $this->operator = Operator::factory()->create();
    $this->operator->forceFill(['admin_host' => 'admin.notices.test'])->save();
    $this->brand = Brand::factory()->for($this->operator)->create();
    $this->admin = messagingNoticeAdmin($this->operator->getKey());
    Queue::fake();
    $this->travelTo(CarbonImmutable::parse('2026-10-14 10:00:00', 'UTC'));
});

function messagingTickNotice(Notice $notice): ?NoticeStageRun
{
    return app(ActionDispatcher::class)->as(Actor::system('messaging:advance-notices'))->dispatch(AdvanceNotice::class, Notice::query()->findOrFail($notice->getKey()));
}

function messagingRaisedNotice(): Notice
{
    return Notice::query()->sole();
}

it('notifies only stage one when a notice is raised and schedules stage two', function (): void {
    $first = messagingNoticeDesk($this->brand->id, 'Desk A');
    $second = messagingNoticeDesk($this->brand->id, 'Desk B');
    messagingChainStage($this->operator->getKey(), 1, [$first->id]);
    messagingChainStage($this->operator->getKey(), 2, [$second->id], delay: 30);

    $raised = messagingRaiseNotice($this->brand->id);

    $notice = messagingRaisedNotice();
    $run = NoticeStageRun::query()->sole();

    expect($raised->noticeId)->toBe($notice->id)
        ->and($raised->delivery)->toBe(NoticeDelivery::Chain)
        ->and($raised->duplicate)->toBeFalse()
        ->and(messagingNoticeRecipients())->toBe([$first->id])
        ->and($run->stage_position)->toBe(1)
        ->and($run->notified_user_ids)->toBe([$first->id])
        ->and($run->skipped_user_ids)->toBe([])
        ->and($notice->stage_reached)->toBe(1)
        ->and($notice->next_stage_at->equalTo(now()->addMinutes(30)))->toBeTrue();
});

it('sends the type’s template on its topic, urgent, with a signed acknowledgement link per recipient (D-ESC-07, D-NTF-04)', function (): void {
    $first = messagingNoticeDesk($this->brand->id, 'Desk A');
    $second = messagingNoticeDesk($this->brand->id, 'Desk B');
    messagingChainStage($this->operator->getKey(), 1, [$first->id, $second->id]);

    messagingRaiseNotice($this->brand->id, payload: ['title' => 'Payment failed']);

    $envelopes = messagingNoticeEnvelopes();
    $notice = messagingRaisedNotice();
    $firstMail = $envelopes->first(fn ($message): bool => $message->recipientId === $first->id && $message->channel === 'mail');
    $secondMail = $envelopes->first(fn ($message): bool => $message->recipientId === $second->id && $message->channel === 'mail');
    $payload = $firstMail->payload->toArray();

    expect($envelopes)->toHaveCount(4) // two people, In-App + Mail
        ->and($firstMail->topicKey)->toBe('messaging-test.incidents')
        ->and($firstMail->urgent)->toBeTrue()
        ->and($firstMail->brandId)->toBe($this->brand->id)
        ->and($payload['title'])->toBe('Payment failed')
        ->and($payload['url'])->toBe('https://admin.example.test/things/thing-1')
        ->and($payload['acknowledgeUrl'])->toStartWith('http://admin.notices.test/notices/'.$notice->id.'/acknowledge/'.$first->id.'?expires=')
        ->and($payload['acknowledgeUrl'])->toContain('signature=')
        ->and($secondMail->payload->toArray()['acknowledgeUrl'])->toContain('/acknowledge/'.$second->id.'?')
        ->and(DB::table('messaging_messages')->where('correlation_key', 'notice:'.$notice->id)->count())->toBe(4);
});

it('announces a stage one without a night pause at once, even at 23:30', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-14 23:30:00', 'UTC'));
    $desk = messagingNoticeDesk($this->brand->id, 'Desk A');
    $later = messagingNoticeDesk($this->brand->id, 'Desk B');
    messagingChainStage($this->operator->getKey(), 1, [$desk->id]);
    messagingChainStage($this->operator->getKey(), 2, [$later->id], delay: 30, pause: true);

    messagingRaiseNotice($this->brand->id);

    expect(messagingNoticeRecipients())->toBe([$desk->id])
        // The pause applies to the delay of stage two: 08:00 + 30 minutes.
        ->and(messagingRaisedNotice()->next_stage_at->toIso8601String())->toBe('2026-10-15T08:30:00+00:00');
});

it('reaches stage one for a brand notice and for one without a brand', function (string $kind): void {
    $desk = $kind === 'console' ? $this->admin : messagingNoticeDesk($this->brand->id, 'Desk A');
    messagingChainStage($this->operator->getKey(), 1, [$desk->id]);

    messagingRaiseNotice($kind === 'console' ? null : $this->brand->id, operatorId: $this->operator->getKey());

    $notice = messagingRaisedNotice();

    expect(messagingNoticeRecipients())->toBe([$desk->id])
        ->and($notice->stage_reached)->toBe(1)
        ->and($notice->operator_id)->toBe($this->operator->getKey())
        ->and($notice->brand_id)->toBe($kind === 'console' ? null : $this->brand->id)
        // A notice without a brand is booked on the operator's oldest brand.
        ->and(messagingNoticeEnvelopes()->first()->brandId)->toBe($this->brand->id);
})->with(['brand', 'console']);

it('arms a delayed stage one and lets the tick send it after the delay', function (): void {
    $first = messagingNoticeDesk($this->brand->id, 'Desk A');
    $second = messagingNoticeDesk($this->brand->id, 'Desk B');
    messagingChainStage($this->operator->getKey(), 1, [$first->id], delay: 15, pause: false);
    messagingChainStage($this->operator->getKey(), 2, [$second->id], delay: 30, pause: false);

    messagingRaiseNotice($this->brand->id);
    $notice = messagingRaisedNotice();

    expect(messagingNoticeRecipients())->toBe([])
        ->and(NoticeStageRun::query()->count())->toBe(0)
        ->and($notice->stage_reached)->toBe(0)
        ->and($notice->next_stage_at->equalTo(now()->addMinutes(15)))->toBeTrue();

    $this->travelTo(now()->addMinutes(14));
    $this->artisan('messaging:advance-notices')->expectsOutputToContain('0 notice(s) advanced, 0 failed')->assertSuccessful();
    $this->travelTo(now()->addMinute());
    $this->artisan('messaging:advance-notices')->expectsOutputToContain('1 notice(s) advanced, 0 failed')->assertSuccessful();

    expect(messagingNoticeRecipients())->toBe([$first->id])
        ->and($notice->refresh()->stage_reached)->toBe(1)
        // Stage 2 counts from stage 1's notice (D-ESC-03), not from the raise.
        ->and($notice->next_stage_at->equalTo(now()->addMinutes(30)))->toBeTrue();
});

it('counts the stage one delay from the raise, not from when the tick runs', function (): void {
    $desk = messagingNoticeDesk($this->brand->id, 'Desk A');
    messagingChainStage($this->operator->getKey(), 1, [$desk->id], delay: 15, pause: false);
    messagingRaiseNotice($this->brand->id);
    $notice = messagingRaisedNotice();
    // An early clock (a retry arms one minute ahead) must not page anyone.
    $notice->forceFill(['next_stage_at' => now()->addMinute()])->save();

    $this->travelTo(now()->addMinute());
    expect(messagingTickNotice($notice))->toBeNull()
        ->and($notice->refresh()->next_stage_at->toIso8601String())->toBe('2026-10-14T10:15:00+00:00');

    $this->travelTo(CarbonImmutable::parse('2026-10-14 10:15:00', 'UTC'));
    expect(messagingTickNotice($notice))->not->toBeNull()
        ->and(messagingNoticeRecipients())->toBe([$desk->id]);
});

it('does not send a delayed stage one after a reaction', function (string $reaction): void {
    $first = messagingNoticeDesk($this->brand->id, 'Desk A');
    messagingChainStage($this->operator->getKey(), 1, [$first->id], delay: 15, pause: false);
    messagingRaiseNotice($this->brand->id);
    $notice = messagingRaisedNotice();

    // The clock stays armed: this proves the runner's own check (D-ESC-05),
    // not only the clearing an acknowledgement does.
    match ($reaction) {
        'own' => MessagingTestNoticeSubject::$reacted['thing-1'] = true,
        'acknowledged' => $notice->forceFill(['acknowledged_at' => now(), 'acknowledged_by_user_id' => $first->id])->save(),
    };

    $this->travelTo(now()->addMinutes(16));
    $this->artisan('messaging:advance-notices')->assertSuccessful();

    expect(messagingNoticeRecipients())->toBe([])
        ->and(NoticeStageRun::query()->count())->toBe(0);

    if ($reaction === 'own') {
        expect($notice->refresh()->next_stage_at)->toBeNull();
    }
})->with(['own', 'acknowledged']);

it('holds a stage one with a night pause until 08:00 in the brand zone', function (): void {
    messagingNoticeTimezone($this->brand->id, 'Europe/Berlin');
    $this->travelTo(CarbonImmutable::parse('2026-10-14 21:00:00', 'UTC')); // 23:00 CEST
    $desk = messagingNoticeDesk($this->brand->id, 'Desk A');
    messagingChainStage($this->operator->getKey(), 1, [$desk->id], delay: 0, pause: true);

    messagingRaiseNotice($this->brand->id);

    expect(messagingNoticeRecipients())->toBe([])
        ->and(messagingRaisedNotice()->next_stage_at->toIso8601String())->toBe('2026-10-15T06:00:00+00:00');

    $this->travelTo(CarbonImmutable::parse('2026-10-15 06:00:00', 'UTC'));
    $this->artisan('messaging:advance-notices')->assertSuccessful();

    expect(messagingNoticeRecipients())->toBe([$desk->id]);
});

it('sends a stage one with delay 0 and a night pause at once during the day', function (): void {
    $desk = messagingNoticeDesk($this->brand->id, 'Desk A');
    messagingChainStage($this->operator->getKey(), 1, [$desk->id], delay: 0, pause: true);

    messagingRaiseNotice($this->brand->id);

    expect(messagingNoticeRecipients())->toBe([$desk->id])
        ->and(messagingRaisedNotice()->stage_reached)->toBe(1);
});

it('notifies stage two later, once, and schedules nothing after the last stage', function (): void {
    $first = messagingNoticeDesk($this->brand->id, 'Desk A');
    $second = messagingNoticeDesk($this->brand->id, 'Desk B');
    messagingChainStage($this->operator->getKey(), 1, [$first->id]);
    messagingChainStage($this->operator->getKey(), 2, [$second->id], delay: 30);
    messagingRaiseNotice($this->brand->id);
    Queue::fake();

    $this->travelTo(now()->addMinutes(31));
    $run = messagingTickNotice(messagingRaisedNotice());

    expect($run?->notified_user_ids)->toBe([$second->id])
        ->and(messagingNoticeRecipients())->toBe([$second->id])
        ->and(messagingRaisedNotice()->stage_reached)->toBe(2)
        ->and(messagingRaisedNotice()->next_stage_at)->toBeNull();
});

it('stops at a reaction and clears the clock', function (string $reaction): void {
    $first = messagingNoticeDesk($this->brand->id, 'Desk A');
    $second = messagingNoticeDesk($this->brand->id, 'Desk B');
    messagingChainStage($this->operator->getKey(), 1, [$first->id]);
    messagingChainStage($this->operator->getKey(), 2, [$second->id]);
    messagingRaiseNotice($this->brand->id);
    $notice = messagingRaisedNotice();
    Queue::fake();

    match ($reaction) {
        'own' => MessagingTestNoticeSubject::$reacted['thing-1'] = true,
        'acknowledged' => $notice->forceFill(['acknowledged_at' => now(), 'acknowledged_by_user_id' => $first->id])->save(),
    };

    expect(messagingTickNotice($notice))->toBeNull()
        ->and(messagingNoticeEnvelopes())->toHaveCount(0)
        ->and($notice->refresh()->next_stage_at)->toBeNull()
        ->and(NoticeStageRun::query()->count())->toBe(1);
})->with(['own', 'acknowledged']);

it('does not notify when the notice was acknowledged after the tick loaded it (stale model)', function (): void {
    $second = messagingNoticeDesk($this->brand->id, 'Desk B');
    messagingChainStage($this->operator->getKey(), 1, [messagingNoticeDesk($this->brand->id, 'Desk A')->id]);
    messagingChainStage($this->operator->getKey(), 2, [$second->id]);
    messagingRaiseNotice($this->brand->id);
    Queue::fake();

    $stale = messagingRaisedNotice();
    Notice::query()->whereKey($stale->id)->update(['acknowledged_at' => now(), 'acknowledged_by_user_id' => $second->id]);

    expect(app(NoticeStageRunner::class)->advance($stale))->toBeNull()
        ->and(messagingNoticeEnvelopes())->toHaveCount(0);
});

it('reaches a stage once, however often it is asked (concurrent ticks)', function (): void {
    $second = messagingNoticeDesk($this->brand->id, 'Desk B');
    messagingChainStage($this->operator->getKey(), 1, [messagingNoticeDesk($this->brand->id, 'Desk A')->id]);
    messagingChainStage($this->operator->getKey(), 2, [$second->id]);
    messagingRaiseNotice($this->brand->id);
    Queue::fake();
    $this->travelTo(now()->addMinutes(31));

    // Two ticks that both loaded the notice before either ran.
    $one = Notice::query()->findOrFail(messagingRaisedNotice()->id);
    $two = Notice::query()->findOrFail(messagingRaisedNotice()->id);
    $runner = app(NoticeStageRunner::class);

    expect($runner->advance($one))->not->toBeNull()
        ->and($runner->advance($two))->toBeNull()
        ->and(NoticeStageRun::query()->where('stage_position', 2)->count())->toBe(1)
        ->and(messagingNoticeEnvelopes())->toHaveCount(2); // one person, In-App + Mail
});

it('treats a stage row that appeared between the check and the insert as already reached (#483)', function (): void {
    $second = messagingNoticeDesk($this->brand->id, 'Desk B');
    messagingChainStage($this->operator->getKey(), 1, [$this->admin->id]);
    messagingChainStage($this->operator->getKey(), 2, [$second->id]);
    messagingRaiseNotice($this->brand->id);
    $notice = messagingRaisedNotice();
    Queue::fake();
    $planted = false;

    // The other tick commits its row right after this one's existence check:
    // the pre-check passes, the insert meets the unique key.
    DB::listen(function ($query) use (&$planted, $notice): void {
        if (! $planted && str_contains($query->sql, 'messaging_notice_stage_runs') && str_contains($query->sql, 'exists')) {
            $planted = true;
            NoticeStageRun::query()->create([
                'notice_id' => $notice->id, 'stage_position' => 2,
                'notified_user_ids' => [], 'skipped_user_ids' => [], 'reached_at' => now(),
            ]);
        }
    });

    expect(app(NoticeStageRunner::class)->advance($notice))->toBeNull()
        ->and($planted)->toBeTrue()
        ->and(messagingNoticeEnvelopes())->toHaveCount(0);
});

it('notifies a person in two stages once, at the earlier one', function (): void {
    $a = messagingNoticeDesk($this->brand->id, 'Desk A');
    $b = messagingNoticeDesk($this->brand->id, 'Desk B');
    $c = messagingNoticeDesk($this->brand->id, 'Desk C');
    messagingChainStage($this->operator->getKey(), 1, [$a->id]);
    messagingChainStage($this->operator->getKey(), 2, [$a->id, $b->id]);
    messagingChainStage($this->operator->getKey(), 3, [$b->id, $c->id]);
    messagingRaiseNotice($this->brand->id);

    $two = messagingTickNotice(messagingRaisedNotice());
    $three = messagingTickNotice(messagingRaisedNotice());

    expect($two->notified_user_ids)->toBe([$b->id])->and($three->notified_user_ids)->toBe([$c->id]);
});

describe('stages naming roles and groups', function (): void {
    it('notifies a role stage and records the resolved people', function (): void {
        $viewer = messagingNoticeDesk($this->brand->id, 'Technik');
        $second = messagingNoticeDesk($this->brand->id, 'Technik');
        // In a group, but cannot see the subject: skipped.
        $blind = messagingNoticeHolder($this->brand->id, ['messaging.view-message-content'], 'Blind');
        $group = messagingNoticeGroup($this->operator->getKey(), 'Blind ones', [$blind->id]);
        messagingChainStage($this->operator->getKey(), 1, groupIds: [$group->id], roleKeys: ['name:Technik']);

        messagingRaiseNotice($this->brand->id);

        $run = NoticeStageRun::query()->sole();

        expect($run->notified_user_ids)->toEqualCanonicalizing([$viewer->id, $second->id])
            ->and($run->skipped_user_ids)->toBe([$blind->id])
            ->and(messagingNoticeRecipients())->toEqualCanonicalizing([$viewer->id, $second->id]);
    });

    it('notifies a person reached by name, by group and by role once, at the earliest stage', function (): void {
        $person = messagingNoticeDesk($this->brand->id, 'Technik');
        $group = messagingNoticeGroup($this->operator->getKey(), 'G', [$person->id]);
        messagingChainStage($this->operator->getKey(), 1, [$person->id], groupIds: [$group->id]);
        messagingChainStage($this->operator->getKey(), 2, delay: 30, roleKeys: ['name:Technik']);
        messagingRaiseNotice($this->brand->id);
        Queue::fake();

        $this->travelTo(now()->addMinutes(31));
        $two = messagingTickNotice(messagingRaisedNotice());

        expect(NoticeStageRun::query()->where('stage_position', 1)->sole()->notified_user_ids)->toBe([$person->id])
            ->and($two?->notified_user_ids)->toBe([])
            ->and(messagingNoticeRecipients())->toBe([]);
    });

    it('records a stage whose only group was deleted and goes on to the next stage', function (): void {
        Log::spy();
        $first = messagingNoticeDesk($this->brand->id, 'Desk A');
        $member = messagingNoticeDesk($this->brand->id, 'Desk B');
        $group = messagingNoticeGroup($this->operator->getKey(), 'Doomed', [$member->id]);
        messagingChainStage($this->operator->getKey(), 1, [$first->id]);
        messagingChainStage($this->operator->getKey(), 2, delay: 30, groupIds: [$group->id]);
        messagingChainStage($this->operator->getKey(), 3, [$first->id], delay: 30);
        messagingRaiseNotice($this->brand->id);
        $group->delete();

        $this->travelTo(now()->addMinutes(31));
        $two = messagingTickNotice(messagingRaisedNotice());

        expect($two?->notified_user_ids)->toBe([])
            ->and(messagingRaisedNotice()->stage_reached)->toBe(2)
            ->and(messagingRaisedNotice()->next_stage_at)->not->toBeNull();
        Log::shouldHaveReceived('warning')->withArgs(fn (string $m): bool => str_contains($m, 'reached nobody'))->once();
    });

    it('resolves a role on every brand of the operator for a notice without a brand', function (): void {
        $other = Brand::factory()->for($this->operator)->create();
        $deskA = messagingNoticeDesk($this->brand->id, 'Support Desk');
        $deskB = messagingNoticeDesk($other->id, 'Support Desk');
        messagingChainStage($this->operator->getKey(), 1, [$this->admin->id], roleKeys: ['name:Support Desk']);

        messagingRaiseNotice(null, operatorId: $this->operator->getKey());

        $run = NoticeStageRun::query()->sole();

        // The desks hold the role, but only console users see a brandless subject.
        expect($run->notified_user_ids)->toBe([$this->admin->id])
            ->and($run->skipped_user_ids)->toEqualCanonicalizing([$deskA->id, $deskB->id]);
    });
});

describe('recipient guard (D-ESC-09)', function (): void {
    it('skips and records members who cannot see the subject, and still counts the stage as reached', function (): void {
        $viewer = messagingNoticeDesk($this->brand->id, 'Desk A');
        $blind = messagingNoticeHolder($this->brand->id, ['messaging.view-message-content'], 'Blind');
        $ghost = (string) Str::ulid(); // deleted account: no roles, unknown to the directory
        messagingChainStage($this->operator->getKey(), 1, [$viewer->id, $blind->id, $ghost]);
        messagingChainStage($this->operator->getKey(), 2, [messagingNoticeDesk($this->brand->id, 'Desk B')->id]);

        messagingRaiseNotice($this->brand->id);

        $run = NoticeStageRun::query()->sole();

        expect($run->notified_user_ids)->toBe([$viewer->id])
            ->and($run->skipped_user_ids)->toEqualCanonicalizing([$blind->id, $ghost])
            ->and(messagingNoticeRecipients())->toBe([$viewer->id])
            ->and(messagingRaisedNotice()->stage_reached)->toBe(1)
            ->and(messagingRaisedNotice()->next_stage_at)->not->toBeNull();
    });

    it('still schedules the next stage when every member of a stage was skipped, and warns once', function (): void {
        Log::spy();
        messagingChainStage($this->operator->getKey(), 1, [(string) Str::ulid()]);
        messagingChainStage($this->operator->getKey(), 2, [messagingNoticeDesk($this->brand->id, 'Desk B')->id]);

        messagingRaiseNotice($this->brand->id);

        expect(messagingNoticeEnvelopes())->toHaveCount(0)
            ->and(messagingRaisedNotice()->next_stage_at)->not->toBeNull();
        Log::shouldHaveReceived('warning')->withArgs(fn (string $m): bool => str_contains($m, 'reached nobody'))->once();
    });

    it('notifies at a later stage a member who was skipped earlier and has access by then', function (): void {
        $late = messagingNoticeHolder($this->brand->id, ['messaging.view-message-content'], 'Late');
        messagingChainStage($this->operator->getKey(), 1, [$late->id]);
        messagingChainStage($this->operator->getKey(), 2, [$late->id]);
        messagingRaiseNotice($this->brand->id);
        // Access granted in the meantime.
        messagingNoticeDesk($this->brand->id, 'View later');
        DB::table('model_has_roles')->insert([
            'role_id' => Role::query()->where('name', 'View later')->value('id'),
            'model_type' => $late->getMorphClass(), 'model_id' => $late->id, 'brand_id' => $this->brand->id,
        ]);

        $run = messagingTickNotice(messagingRaisedNotice());

        expect($run->notified_user_ids)->toBe([$late->id]);
    });
});

describe('default chain without stages (D-ESC-08 shape)', function (): void {
    it('notifies the operator’s admins first and the brand’s viewers after 240 minutes of day', function (): void {
        $this->travelTo(CarbonImmutable::parse('2026-10-14 19:00:00', 'UTC'));
        $desk = messagingNoticeDesk($this->brand->id, 'Desk A');
        // An admin sees brand subjects too when the brand role grants it.
        DB::table('model_has_roles')->insert([
            'role_id' => Role::query()->where('name', 'Desk A')->value('id'),
            'model_type' => $this->admin->getMorphClass(), 'model_id' => $this->admin->id, 'brand_id' => $this->brand->id,
        ]);

        messagingRaiseNotice($this->brand->id);

        expect(messagingNoticeRecipients())->toBe([$this->admin->id])
            // 19:00 + 240 min crosses 22:00 with 60 min left: 09:00 next morning.
            ->and(messagingRaisedNotice()->next_stage_at->toIso8601String())->toBe('2026-10-15T09:00:00+00:00');

        Queue::fake();
        $this->travelTo(messagingRaisedNotice()->next_stage_at);
        $run = messagingTickNotice(messagingRaisedNotice());

        expect($run->notified_user_ids)->toBe([$desk->id])
            ->and(messagingRaisedNotice()->next_stage_at)->toBeNull();
    });

    it('has stage one only for a notice without a brand', function (): void {
        messagingRaiseNotice(null, operatorId: $this->operator->getKey());

        expect(messagingNoticeRecipients())->toBe([$this->admin->id])
            ->and(messagingRaisedNotice()->next_stage_at)->toBeNull();
    });

    it('goes back to the default chain when the stages were deleted, without re-notifying earlier recipients', function (): void {
        $desk = messagingNoticeDesk($this->brand->id, 'Desk A');
        messagingChainStage($this->operator->getKey(), 1, [$desk->id]);
        messagingChainStage($this->operator->getKey(), 2, [$desk->id]);
        messagingRaiseNotice($this->brand->id);
        ChainStage::query()->delete();

        $run = messagingTickNotice(messagingRaisedNotice());

        // Default stage 2 = the brand's viewers; the desk had stage 1 already.
        expect($run->stage_position)->toBe(2)
            ->and($run->notified_user_ids)->toBe([]);
    });
});

it('counts the night in the timezone of the brand the notice was raised on', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-14 19:30:00', 'UTC'));
    $newYork = Brand::factory()->for($this->operator)->create();
    messagingNoticeTimezone($this->brand->id, 'Europe/Berlin');
    messagingNoticeTimezone($newYork->id, 'America/New_York');
    messagingChainStage($this->operator->getKey(), 1, [$this->admin->id]);
    messagingChainStage($this->operator->getKey(), 2, [$this->admin->id], delay: 120, pause: true);

    messagingRaiseNotice($this->brand->id, 'berlin');
    messagingRaiseNotice($newYork->id, 'new-york');
    messagingRaiseNotice(null, 'console', operatorId: $this->operator->getKey());

    $due = fn (string $subject): string => Notice::query()->where('subject_id', $subject)->sole()->next_stage_at->toIso8601String();

    expect($due('berlin'))->toBe('2026-10-15T07:30:00+00:00')
        ->and($due('new-york'))->toBe('2026-10-14T21:30:00+00:00')
        // Without a brand: the application zone (UTC), 22:00 is not crossed.
        ->and($due('console'))->toBe('2026-10-14T21:30:00+00:00');
});

describe('chain edited while pending', function (): void {
    it('stops when the chain shrank below the next position and clears the clock', function (): void {
        messagingChainStage($this->operator->getKey(), 1, [$this->admin->id]);
        messagingChainStage($this->operator->getKey(), 2, [$this->admin->id]);
        messagingRaiseNotice($this->brand->id);
        ChainStage::query()->where('position', 2)->delete();

        expect(messagingTickNotice(messagingRaisedNotice()))->toBeNull()
            ->and(messagingRaisedNotice()->next_stage_at)->toBeNull();
    });

    it('keeps a stored due time when a delay is edited, and sends at that time (#483)', function (): void {
        $desk = messagingNoticeDesk($this->brand->id, 'Desk A');
        messagingChainStage($this->operator->getKey(), 1, [$this->admin->id]);
        $stage = messagingChainStage($this->operator->getKey(), 2, [$desk->id], delay: 30, pause: false);
        messagingRaiseNotice($this->brand->id);
        $due = messagingRaisedNotice()->next_stage_at;

        $stage->forceFill(['delay_minutes' => 600])->save();
        $this->travelTo($due);
        $this->artisan('messaging:advance-notices')->expectsOutputToContain('1 notice(s) advanced')->assertSuccessful();

        expect(messagingRaisedNotice()->stage_reached)->toBe(2)
            ->and(messagingNoticeRecipients())->toContain($desk->id);
    });
});

describe('brand filter (D-NTF-03)', function (): void {
    it('passes over a stage limited to another brand without waiting for its delay', function (): void {
        $other = Brand::factory()->for($this->operator)->create();
        $otherDesk = messagingNoticeDesk($other->id, 'Other desk');
        $desk = messagingNoticeDesk($this->brand->id, 'Desk A');
        messagingChainStage($this->operator->getKey(), 1, [$otherDesk->id], brandIds: [$other->id]);
        messagingChainStage($this->operator->getKey(), 2, [$desk->id], delay: 0, pause: false);
        messagingChainStage($this->operator->getKey(), 3, [$this->admin->id], delay: 60, pause: false, brandIds: [$other->id]);

        messagingRaiseNotice($this->brand->id);

        $notice = messagingRaisedNotice();

        // Stage 2 is this brand's first: it counts from the raise and is due now.
        expect(NoticeStageRun::query()->sole()->stage_position)->toBe(2)
            ->and(messagingNoticeRecipients())->toBe([$desk->id])
            // Stage 3 is the other brand's: nothing further for this notice.
            ->and($notice->next_stage_at)->toBeNull();
    });

    it('runs a stage limited to the notice’s own brand', function (): void {
        $desk = messagingNoticeDesk($this->brand->id, 'Desk A');
        messagingChainStage($this->operator->getKey(), 1, [$desk->id], brandIds: [$this->brand->id]);

        messagingRaiseNotice($this->brand->id);

        expect(messagingNoticeRecipients())->toBe([$desk->id]);
    });

    it('passes over every brand-limited stage for a notice without a brand', function (): void {
        Log::spy();
        messagingChainStage($this->operator->getKey(), 1, [$this->admin->id], brandIds: [$this->brand->id]);

        messagingRaiseNotice(null, operatorId: $this->operator->getKey());

        expect(messagingNoticeEnvelopes())->toHaveCount(0);
        Log::shouldHaveReceived('warning')->withArgs(fn (string $m): bool => str_contains($m, 'chain has no stage'))->once();
    });
});

describe('on call (D-NTF-10, D-NTF-11)', function (): void {
    it('reaches whoever is on call when the stage fires', function (): void {
        $onCall = messagingNoticeDesk($this->brand->id, 'Night shift');
        app()->bind(OnCallRoster::class, fn (): OnCallRoster => new class($onCall->id) implements OnCallRoster
        {
            public function __construct(private readonly string $userId) {}

            public function usersOnCall(string $operatorId, CarbonImmutable $at): array
            {
                return [$this->userId];
            }
        });
        messagingChainStage($this->operator->getKey(), 1, onCall: true);

        messagingRaiseNotice($this->brand->id);

        $run = NoticeStageRun::query()->sole();

        expect($run->notified_user_ids)->toBe([$onCall->id])
            ->and($run->on_call_gap)->toBeFalse();
    });

    it('records an empty roster as a gap, logs it, and lets the next stage follow at once', function (): void {
        Log::spy();
        $desk = messagingNoticeDesk($this->brand->id, 'Desk A');
        messagingChainStage($this->operator->getKey(), 1, onCall: true);
        messagingChainStage($this->operator->getKey(), 2, [$desk->id], delay: 240, pause: false);
        messagingChainStage($this->operator->getKey(), 3, [$this->admin->id], delay: 60, pause: false);

        messagingRaiseNotice($this->brand->id);

        $runs = NoticeStageRun::query()->orderBy('stage_position')->get();

        expect($runs->pluck('stage_position')->all())->toBe([1, 2])
            ->and($runs[0]->on_call_gap)->toBeTrue()
            ->and($runs[0]->notified_user_ids)->toBe([])
            ->and(messagingNoticeRecipients())->toBe([$desk->id])
            // Stage 3 keeps its own delay after a stage that reached somebody.
            ->and(messagingRaisedNotice()->next_stage_at->equalTo(now()->addMinutes(60)))->toBeTrue();
        Log::shouldHaveReceived('warning')->withArgs(fn (string $m, array $context): bool => str_contains($m, 'reached nobody') && $context['on_call_gap'] === true)->once();
    });

    it('keeps the next stage’s night pause after a gap', function (): void {
        $this->travelTo(CarbonImmutable::parse('2026-10-14 23:00:00', 'UTC'));
        $desk = messagingNoticeDesk($this->brand->id, 'Desk A');
        messagingChainStage($this->operator->getKey(), 1, onCall: true);
        messagingChainStage($this->operator->getKey(), 2, [$desk->id], delay: 240, pause: true);

        messagingRaiseNotice($this->brand->id);

        expect(messagingNoticeRecipients())->toBe([])
            ->and(messagingRaisedNotice()->next_stage_at->toIso8601String())->toBe('2026-10-15T08:00:00+00:00');
    });
});

describe('delivery modes (D-NTF-05)', function (): void {
    it('records and sends nothing when the type is off', function (): void {
        NoticeSetting::query()->create([
            'operator_id' => $this->operator->getKey(), 'notice_type' => 'messaging-test.incident', 'delivery_mode' => NoticeDelivery::Off,
        ]);

        $raised = messagingRaiseNotice($this->brand->id);

        expect($raised->noticeId)->toBeNull()
            ->and($raised->delivery)->toBe(NoticeDelivery::Off)
            ->and(Notice::query()->count())->toBe(0)
            ->and(messagingNoticeEnvelopes())->toHaveCount(0);
    });

    it('sends stage one in-app only, at once, and nothing after', function (): void {
        $this->travelTo(CarbonImmutable::parse('2026-10-14 23:00:00', 'UTC'));
        NoticeSetting::query()->create([
            'operator_id' => $this->operator->getKey(), 'notice_type' => 'messaging-test.incident', 'delivery_mode' => NoticeDelivery::InAppOnly,
        ]);
        $desk = messagingNoticeDesk($this->brand->id, 'Desk A');
        messagingChainStage($this->operator->getKey(), 1, [$desk->id], delay: 60, pause: true);
        messagingChainStage($this->operator->getKey(), 2, [$this->admin->id]);

        messagingRaiseNotice($this->brand->id);

        expect(messagingNoticeEnvelopes()->pluck('channel')->all())->toBe(['in_app'])
            ->and(messagingNoticeRecipients())->toBe([$desk->id])
            ->and(messagingRaisedNotice()->delivery_mode)->toBe(NoticeDelivery::InAppOnly)
            ->and(messagingRaisedNotice()->next_stage_at)->toBeNull();
    });

    it('records a summary entry without sending anything or arming a clock', function (): void {
        $raised = messagingRaiseNotice($this->brand->id, type: 'messaging-test.digest');

        expect($raised->delivery)->toBe(NoticeDelivery::DailySummary)
            ->and(messagingRaisedNotice()->delivery_mode)->toBe(NoticeDelivery::DailySummary)
            ->and(messagingRaisedNotice()->next_stage_at)->toBeNull()
            ->and(messagingNoticeEnvelopes())->toHaveCount(0);
    });

    it('keeps a notice in the mode it was raised in when the setting changes', function (): void {
        messagingChainStage($this->operator->getKey(), 1, [$this->admin->id]);
        messagingChainStage($this->operator->getKey(), 2, [$this->admin->id], delay: 30);
        messagingRaiseNotice($this->brand->id);
        NoticeSetting::query()->create([
            'operator_id' => $this->operator->getKey(), 'notice_type' => 'messaging-test.incident', 'delivery_mode' => NoticeDelivery::DailySummary,
        ]);

        expect(messagingRaisedNotice()->delivery_mode)->toBe(NoticeDelivery::Chain)
            ->and(messagingRaisedNotice()->next_stage_at)->not->toBeNull();
    });
});

describe('dedupe (D-ESC-10)', function (): void {
    it('raises one notice per dedupe key, however often the module reports it', function (): void {
        messagingChainStage($this->operator->getKey(), 1, [messagingNoticeDesk($this->brand->id)->id]);

        $first = messagingRaiseNotice($this->brand->id, dedupeKey: 'payment-failed:order-1');
        $again = messagingRaiseNotice($this->brand->id, 'thing-2', dedupeKey: 'payment-failed:order-1');

        expect($again->duplicate)->toBeTrue()
            ->and($again->noticeId)->toBe($first->noticeId)
            ->and(Notice::query()->count())->toBe(1)
            ->and(messagingNoticeEnvelopes())->toHaveCount(2); // the desk once, In-App + Mail
    });

    it('scopes the key to its type', function (): void {
        $one = messagingRaiseNotice($this->brand->id, dedupeKey: 'same', type: 'messaging-test.incident');
        $two = messagingRaiseNotice($this->brand->id, dedupeKey: 'same', type: 'messaging-test.digest');

        expect($two->duplicate)->toBeFalse()->and($two->noticeId)->not->toBe($one->noticeId);
    });

    it('refuses a type that is about another kind of subject, and an unknown type', function (): void {
        app(NoticeTypeRegistry::class)->register(new NoticeType(
            key: 'messaging-test.other', label: 'Other', topicKey: 'messaging-test.incidents',
            templateKey: 'messaging-test.incident-notice', subjectType: 'messaging-test.other-thing',
        ));

        expect(fn () => messagingRaiseNotice($this->brand->id, type: 'messaging-test.other'))->toThrow(InvalidArgumentException::class)
            ->and(fn () => messagingRaiseNotice($this->brand->id, type: 'messaging-test.unknown'))->toThrow(InvalidArgumentException::class);
    });
});

it('audits every stage as the system', function (): void {
    $desk = messagingNoticeDesk($this->brand->id, 'Desk A');
    $ghost = (string) Str::ulid();
    messagingChainStage($this->operator->getKey(), 1, [$desk->id, $ghost]);

    messagingRaiseNotice($this->brand->id);

    $entry = AuditLogEntry::query()->where('action', 'messaging.notice.stage-reached')->sole();

    expect($entry->subject_id)->toBe(messagingRaisedNotice()->id)
        ->and($entry->actor_type)->toBe('system')
        ->and($entry->actor_id)->toBe('messaging:advance-notices')
        ->and($entry->context['type'])->toBe('messaging-test.incident')
        ->and($entry->context['stage'])->toBe(1)
        ->and($entry->context['notified'])->toBe($desk->id)
        ->and($entry->context['skipped'])->toBe($ghost);
});

it('warns rather than failing the raise when the chain has no stage at all', function (): void {
    Log::spy();
    app(NoticeTypeRegistry::class)->register(new NoticeType(
        key: 'messaging-test.bare', label: 'Bare', topicKey: 'messaging-test.incidents',
        templateKey: 'messaging-test.incident-notice', subjectType: 'messaging-test.thing',
    ));

    $raised = messagingRaiseNotice($this->brand->id, type: 'messaging-test.bare');

    expect($raised->noticeId)->not->toBeNull()
        ->and(messagingRaisedNotice()->next_stage_at)->toBeNull();
    Log::shouldHaveReceived('warning')->withArgs(fn (string $m): bool => str_contains($m, 'reached nobody'))->once();
});

it('rolls the stage back when the payload cannot be built, re-arms, and the tick retries', function (): void {
    $first = messagingNoticeDesk($this->brand->id, 'Desk A');
    messagingChainStage($this->operator->getKey(), 1, [$first->id]);
    MessagingTestNoticeSubject::$payloadFails = true;

    $raised = messagingRaiseNotice($this->brand->id);

    expect($raised->noticeId)->not->toBeNull()
        ->and(NoticeStageRun::query()->count())->toBe(0)
        ->and(messagingNoticeEnvelopes())->toHaveCount(0)
        ->and(messagingRaisedNotice()->next_stage_at->equalTo(now()->addMinute()))->toBeTrue();

    MessagingTestNoticeSubject::$payloadFails = false;
    MessagingTestNoticeSubject::$payloadTitle = 'Fresh title';
    $this->travelTo(now()->addMinute());
    $this->artisan('messaging:advance-notices')->expectsOutputToContain('1 notice(s) advanced, 0 failed')->assertSuccessful();

    expect(messagingNoticeRecipients())->toBe([$first->id])
        // The subject's payload, built when the stage fired.
        ->and(messagingNoticeEnvelopes()->first()->payload->toArray()['title'])->toBe('Fresh title');
});

it('still sends and logs when the audit event listener throws', function (): void {
    $first = messagingNoticeDesk($this->brand->id, 'Desk A');
    messagingChainStage($this->operator->getKey(), 1, [$first->id]);
    Event::listen(NoticeStageReached::class, function (): void {
        throw new RuntimeException('audit down');
    });
    Log::spy();

    messagingRaiseNotice($this->brand->id);

    expect(messagingNoticeRecipients())->toBe([$first->id]);
    Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context): bool => ($context['notice_id'] ?? null) === messagingRaisedNotice()->id && ($context['stage'] ?? null) === 1)->once();
});

it('refuses the system-only Actions to a person', function (): void {
    $notice = Notice::query()->create([
        'notice_type' => 'messaging-test.incident', 'operator_id' => $this->operator->getKey(), 'brand_id' => $this->brand->id,
        'subject_type' => 'messaging-test.thing', 'subject_id' => 'x', 'dedupe_key' => 'x',
        'delivery_mode' => NoticeDelivery::Chain, 'payload' => [],
    ]);

    messagingAssertDenied(AdvanceNotice::class, $notice);
    messagingAssertDenied(SendNoticeSummaries::class);
    messagingAssertDenied(RaiseNotice::class, new NoticeRequest(
        typeKey: 'messaging-test.incident', brandId: $this->brand->id, subjectType: 'messaging-test.thing',
        subjectId: 'y', dedupeKey: 'y', payload: new ArrayPayloadData([]),
    ));

    expect(Notice::query()->count())->toBe(1);
});
