<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\Identity\Actions\MergeUserAccounts;
use Konventix\Identity\Models\User;
use Konventix\Messaging\Enums\Channel;
use Konventix\Messaging\Models\InboxNotification;
use Konventix\Messaging\Models\MessageRecord;
use Konventix\Messaging\Models\Notice;
use Konventix\Messaging\Models\NoticeStageRun;
use Konventix\Messaging\Models\NotificationPreference;
use Konventix\Messaging\Models\PushSubscription;
use Konventix\Messaging\Models\Suppression;
use Konventix\Messaging\Notices\NoticeDelivery;
use Konventix\Platform\Models\Brand;

/**
 * #285 (spec B8): notifications, the delivery log, push subscriptions and
 * preferences follow the person. Suppressions belong to the address and
 * stay. Same push endpoint or same topic and channel: the survivor's row.
 */
function messagingMergePreference(string $recipientId, string $topic, bool $enabled): NotificationPreference
{
    return NotificationPreference::query()->create(['recipient_id' => $recipientId, 'topic_key' => $topic, 'channel' => Channel::Mail, 'enabled' => $enabled]);
}

it('moves notifications, the delivery log, push subscriptions and preferences', function (): void {
    $brand = $this->withBrand();
    $survivor = (string) Str::ulid();
    $closed = (string) Str::ulid();
    $notice = InboxNotification::factory()->create(['recipient_id' => $closed]);
    $logged = MessageRecord::factory()->create(['recipient_id' => $closed]);
    $device = PushSubscription::factory()->create(['recipient_id' => $closed]);
    $preference = messagingMergePreference($closed, 'community.mentions', false);
    $suppression = Suppression::factory()->create(['recipient_id' => $closed, 'email' => null]);

    // The merge runs on the operator host, where BrandScope reads nothing:
    // rows of a second brand must move as well.
    $this->withBrand(Brand::factory()->create());
    $otherNotice = InboxNotification::factory()->create(['recipient_id' => $closed]);
    $otherLogged = MessageRecord::factory()->create(['recipient_id' => $closed]);
    $this->withBrand($brand);

    $report = identityMergeDispatch($survivor, $closed);

    expect($notice->refresh()->recipient_id)->toBe($survivor)
        ->and($logged->refresh()->recipient_id)->toBe($survivor)
        ->and(InboxNotification::withoutBrandScope()->find($otherNotice->getKey())->recipient_id)->toBe($survivor)
        ->and(MessageRecord::withoutBrandScope()->find($otherLogged->getKey())->recipient_id)->toBe($survivor)
        ->and($device->refresh()->recipient_id)->toBe($survivor)
        ->and($preference->refresh()->recipient_id)->toBe($survivor)
        ->and($suppression->refresh()->recipient_id)->toBe($closed)
        ->and(collect(identityMergeLines($report, 'messaging'))->pluck('count', 'what')->all())->toBe([
            'In-app notifications' => 2,
            'Delivery log entries' => 2,
            'Push subscriptions' => 1,
            'Notification preferences' => 1,
        ]);
});

it('keeps the survivor push subscription and preference where both accounts have one', function (): void {
    $this->withBrand();
    $survivor = (string) Str::ulid();
    $closed = (string) Str::ulid();
    PushSubscription::factory()->create(['recipient_id' => $survivor, 'endpoint' => 'https://push.example.test/device-1']);
    PushSubscription::factory()->create(['recipient_id' => $closed, 'endpoint' => 'https://push.example.test/device-1']);
    $kept = messagingMergePreference($survivor, 'community.mentions', true);
    messagingMergePreference($closed, 'community.mentions', false);

    $report = identityMergeDispatch($survivor, $closed);

    expect(PushSubscription::query()->where('endpoint', 'https://push.example.test/device-1')->pluck('recipient_id')->all())->toBe([$survivor])
        ->and($kept->refresh()->enabled)->toBeTrue()
        ->and(NotificationPreference::query()->where('recipient_id', $closed)->exists())->toBeFalse()
        ->and(array_column(identityMergeLines($report, 'messaging', 'conflicts'), 'what'))->toBe(['Push subscription for the same device', 'Notification preference for the same topic']);
});

it('moves a preference for another topic or channel next to the survivor own', function (): void {
    $this->withBrand();
    $survivor = (string) Str::ulid();
    $closed = (string) Str::ulid();
    messagingMergePreference($survivor, 'community.mentions', true);
    $other = messagingMergePreference($closed, 'community.replies', false);
    $push = NotificationPreference::query()->create(['recipient_id' => $closed, 'topic_key' => 'community.mentions', 'channel' => Channel::Push, 'enabled' => false]);

    $report = identityMergeDispatch($survivor, $closed);

    expect($other->refresh()->recipient_id)->toBe($survivor)
        ->and($push->refresh()->recipient_id)->toBe($survivor)
        ->and(identityMergeLines($report, 'messaging', 'conflicts'))->toBe([]);
});

it('changes nothing when the merge is delivered again', function (): void {
    $this->withBrand();
    $survivor = (string) Str::ulid();
    $closed = (string) Str::ulid();
    InboxNotification::factory()->create(['recipient_id' => $closed]);

    identityMergeDispatch($survivor, $closed);

    expect(identityMergeDispatch($survivor, $closed)->toArray())->toBe(['moved' => [], 'conflicts' => []]);
});

it('previews a merge without moving or deleting anything', function (): void {
    $this->withBrand();
    $survivor = User::factory()->create(['email' => 'kept@messagingmerge.test']);
    $closed = User::factory()->create(['email' => 'closed@messagingmerge.test']);
    $admin = User::factory()->create();
    $notice = InboxNotification::factory()->create(['recipient_id' => $closed->getKey()]);
    PushSubscription::factory()->create(['recipient_id' => $survivor->getKey(), 'endpoint' => 'https://push.example.test/dup']);
    $duplicate = PushSubscription::factory()->create(['recipient_id' => $closed->getKey(), 'endpoint' => 'https://push.example.test/dup']);
    messagingMergePreference($survivor->getKey(), 'community.mentions', true);
    $preference = messagingMergePreference($closed->getKey(), 'community.mentions', false);

    $report = app(MergeUserAccounts::class)->preview($survivor, 'closed@messagingmerge.test', $admin);

    expect(array_column(identityMergeLines($report, 'messaging'), 'what'))->toBe(['In-app notifications'])
        ->and(array_column(identityMergeLines($report, 'messaging', 'conflicts'), 'what'))->toBe(['Push subscription for the same device', 'Notification preference for the same topic'])
        ->and($notice->refresh()->recipient_id)->toBe((string) $closed->getKey())
        ->and($duplicate->fresh()?->recipient_id)->toBe((string) $closed->getKey())
        ->and($preference->fresh()?->recipient_id)->toBe((string) $closed->getKey());
});

it('leaves the merge receipt to the closed address on the closed account, also on a second delivery (#432)', function (): void {
    $this->withBrand();
    $survivor = (string) Str::ulid();
    $closed = (string) Str::ulid();
    $receipt = MessageRecord::factory()->create(['recipient_id' => $closed, 'template_key' => 'identity.account-merged-closed']);
    $other = MessageRecord::factory()->create(['recipient_id' => $closed, 'template_key' => 'orders.confirmed']);

    identityMergeDispatch($survivor, $closed);
    $again = identityMergeDispatch($survivor, $closed);

    expect($receipt->refresh()->recipient_id)->toBe($closed)
        ->and($other->refresh()->recipient_id)->toBe($survivor)
        ->and($again->toArray())->toBe(['moved' => [], 'conflicts' => []]);
});

it('moves the notice chains: stage and group members, reached stages and acknowledgements (#649 AP3)', function (): void {
    $this->withBrand();
    $survivor = (string) Str::ulid();
    $closed = (string) Str::ulid();
    $operatorId = (string) Str::ulid();
    $both = messagingChainStage($operatorId, 1, [$survivor, $closed]);
    $only = messagingChainStage($operatorId, 2, [$closed]);
    $group = messagingNoticeGroup($operatorId, 'Night', [$closed]);
    $notice = Notice::query()->create([
        'notice_type' => 'messaging-test.incident', 'operator_id' => $operatorId, 'brand_id' => null,
        'subject_type' => 'messaging-test.thing', 'subject_id' => 'm', 'dedupe_key' => 'm',
        'delivery_mode' => NoticeDelivery::Chain, 'payload' => [],
        'acknowledged_at' => now(), 'acknowledged_by_user_id' => $closed,
    ]);
    $run = NoticeStageRun::query()->create([
        'notice_id' => $notice->id, 'stage_position' => 1,
        'notified_user_ids' => [$survivor, $closed], 'skipped_user_ids' => [$closed], 'reached_at' => now(),
    ]);

    $report = identityMergeDispatch($survivor, $closed);

    expect(DB::table('messaging_chain_stage_members')->where('stage_id', $both->id)->pluck('user_id')->all())->toBe([$survivor])
        ->and(DB::table('messaging_chain_stage_members')->where('stage_id', $only->id)->pluck('user_id')->all())->toBe([$survivor])
        ->and(DB::table('messaging_notice_group_members')->where('group_id', $group->id)->pluck('user_id')->all())->toBe([$survivor])
        ->and($run->refresh()->notified_user_ids)->toBe([$survivor])
        ->and($run->skipped_user_ids)->toBe([$survivor])
        ->and($notice->refresh()->acknowledged_by_user_id)->toBe($survivor)
        ->and(collect(identityMergeLines($report, 'messaging'))->pluck('count', 'what')->all())->toBe([
            'Notice chain stage memberships' => 2,
            'Notice group memberships' => 1,
            'Notice stages reached' => 1,
            'Notice acknowledgements' => 1,
        ])
        ->and(identityMergeDispatch($survivor, $closed)->toArray())->toBe(['moved' => [], 'conflicts' => []]);
});
