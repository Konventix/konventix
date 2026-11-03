<?php

declare(strict_types=1);

namespace Konventix\Messaging\Gdpr;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Konventix\Compliance\Enums\DeletionMode;
use Konventix\Compliance\Gdpr\GdprHandler;
use Konventix\Compliance\Gdpr\SubjectRef;
use Konventix\Messaging\Models\InboxNotification;
use Konventix\Messaging\Models\MailBounce;
use Konventix\Messaging\Models\MessageRecord;
use Konventix\Messaging\Models\Notice;
use Konventix\Messaging\Models\NoticeStageRun;
use Konventix\Messaging\Models\NotificationPreference;
use Konventix\Messaging\Models\PushSubscription;
use Konventix\Messaging\Models\Recipient;
use Konventix\Messaging\Models\Suppression;

/**
 * Messaging's contribution to GDPR export and deletion.
 *
 * Everything here is data about reaching a person, which is why deletion is
 * unusually thorough: an address that survives an anonymization is an address
 * something will eventually send to.
 *
 * - The recipient read model is scrubbed but kept (tombstone): a delivery log
 *   row points at it.
 * - Push subscriptions and inbox notifications are **deleted outright**. A
 *   push endpoint is a live channel to a device, and an inbox notification is
 *   a message body sitting in an account nobody owns any more; neither has a
 *   reason to exist after the person is gone, and neither is referenced by
 *   anything.
 * - Delivery-log rows keep their shape — they are the record that something
 *   was sent, subject to its own 12-month retention (D-CPL-01) — but lose the
 *   address and any rendered body.
 * - Bounce rows (#562) are **deleted**: they are the delivery log's record of
 *   an address that bounced; the suppression they caused stays and loses only
 *   its back-reference. A bounce arriving after the erasure finds only the
 *   placeholder (`AnonymisedAddress`) and records nothing.
 * - Suppressions are deliberately **not** cleared: a suppression exists
 *   because mail to that address bounced or was complained about, and
 *   forgetting that would start sending again to an address that already said
 *   no. The email column is scrubbed only when it is not the suppression key.
 * - The notice chains (#649 AP3/AP4) name staff accounts: as a member of a
 *   chain stage or of a notice group, in the reached stages' notified and
 *   skipped lists, and as the one who acknowledged a notice. Erasure takes
 *   the account out of all of them — the membership rows go, the id leaves
 *   every list, `acknowledged_by_user_id` is nulled while `acknowledged_at`
 *   stays (the notice *was* acknowledged; the timeline then says "Deleted
 *   account"). The stage itself, the notice and its subject stay: they are
 *   the operator's record of who was paged for what, not the person's. A
 *   stage left without a target is warned about on the chains page like any
 *   other. The export lists the same four things.
 *
 * Idempotent throughout.
 */
final class MessagingGdprHandler implements GdprHandler
{
    public function module(): string
    {
        return 'messaging';
    }

    public function exportFor(SubjectRef $subject): array
    {
        if (! $subject->isAccountBacked()) {
            return [
                // Keyed on the address, and deliberately outliving any
                // account: a suppression exists because that address said no.
                'suppressions' => Suppression::withoutBrandScope()
                    ->where('email', $subject->email)
                    ->get()
                    ->map(fn (Suppression $s): array => [
                        'channel' => $s->channel->value,
                        'reason' => $s->reason_code,
                        'lifted_at' => $s->lifted_at?->toIso8601String(),
                    ])
                    ->all(),
                'messages' => MessageRecord::withoutBrandScope()
                    ->where('recipient_email', $subject->email)
                    ->orderBy('queued_at')
                    ->get()
                    ->map(fn (MessageRecord $r): array => [
                        'template' => $r->template_key,
                        'channel' => $r->channel->value,
                        'status' => $r->status->value,
                        'queued_at' => $r->queued_at->toIso8601String(),
                    ])
                    ->all(),
                'bounces' => self::bounceExport(MailBounce::withoutBrandScope()->whereRaw('lower(address) = ?', [mb_strtolower((string) $subject->email)])),
            ];
        }

        $subjectId = $subject->userId;

        /** @var Recipient|null $recipient */
        $recipient = Recipient::query()->find($subjectId);

        return [
            'recipient' => $recipient === null ? null : [
                'email' => $recipient->email,
                'display_name' => $recipient->display_name,
                'locale' => $recipient->locale,
                'timezone' => $recipient->timezone,
            ],
            'notification_preferences' => NotificationPreference::query()
                ->where('recipient_id', $subjectId)
                ->get()
                ->map(fn (NotificationPreference $preference): array => [
                    'topic' => $preference->topic_key,
                    'channel' => $preference->channel->value,
                    'enabled' => $preference->enabled,
                ])
                ->all(),
            'messages' => MessageRecord::withoutBrandScope()
                ->where('recipient_id', $subjectId)
                ->orderBy('queued_at')
                ->get()
                ->map(fn (MessageRecord $record): array => [
                    'template' => $record->template_key,
                    'channel' => $record->channel->value,
                    'status' => $record->status->value,
                    'queued_at' => $record->queued_at->toIso8601String(),
                    'sent_at' => $record->sent_at?->toIso8601String(),
                ])
                ->all(),
            'bounces' => self::bounceExport(MailBounce::withoutBrandScope()->where('recipient_id', $subjectId)),
            ...self::noticeExport((string) $subjectId),
        ];
    }

    /**
     * The person in the notice chains (#649): the stages and groups they are
     * a member of, the stages that notified or skipped them, and the notices
     * they acknowledged. Ids of other people never appear.
     *
     * @return array{notice_chain_stages: list<array<string, mixed>>, notice_groups: list<array<string, mixed>>, notices_reached: list<array<string, mixed>>, notices_acknowledged: list<array<string, mixed>>}
     */
    private static function noticeExport(string $userId): array
    {
        return [
            'notice_chain_stages' => array_values(DB::table('messaging_chain_stage_members')
                ->join('messaging_chain_stages', 'messaging_chain_stages.id', '=', 'messaging_chain_stage_members.stage_id')
                ->where('messaging_chain_stage_members.user_id', $userId)
                ->orderBy('messaging_chain_stages.notice_type')
                ->orderBy('messaging_chain_stages.position')
                ->get(['messaging_chain_stages.notice_type', 'messaging_chain_stages.position'])
                ->map(fn (object $row): array => ['notice_type' => (string) $row->notice_type, 'stage' => (int) $row->position])
                ->all()),
            'notice_groups' => array_values(DB::table('messaging_notice_group_members')
                ->join('messaging_notice_groups', 'messaging_notice_groups.id', '=', 'messaging_notice_group_members.group_id')
                ->where('messaging_notice_group_members.user_id', $userId)
                ->orderBy('messaging_notice_groups.name')
                ->pluck('messaging_notice_groups.name')
                ->map(fn (mixed $name): array => ['name' => (string) $name])
                ->all()),
            'notices_reached' => array_values(self::stageRunsNaming($userId)
                ->with('notice:id,notice_type')
                ->orderBy('reached_at')
                ->get()
                ->map(fn (NoticeStageRun $run): array => [
                    'notice_type' => $run->notice?->notice_type,
                    'stage' => $run->stage_position,
                    'reached_at' => $run->reached_at->toIso8601String(),
                    'notified' => in_array($userId, $run->notified_user_ids, true),
                ])
                ->all()),
            'notices_acknowledged' => array_values(Notice::query()
                ->where('acknowledged_by_user_id', $userId)
                ->orderBy('acknowledged_at')
                ->get(['notice_type', 'acknowledged_at'])
                ->map(fn (Notice $notice): array => [
                    'notice_type' => $notice->notice_type,
                    'acknowledged_at' => $notice->acknowledged_at?->toIso8601String(),
                ])
                ->all()),
        ];
    }

    /**
     * @return Builder<NoticeStageRun>
     */
    private static function stageRunsNaming(string $userId): Builder
    {
        return NoticeStageRun::query()->where(fn (Builder $query) => $query
            ->whereJsonContains('notified_user_ids', $userId)
            ->orWhereJsonContains('skipped_user_ids', $userId));
    }

    /**
     * Takes the account out of the notice chains (class docblock): memberships
     * deleted, the id stripped from every reached stage's lists, the
     * acknowledgement kept without its author.
     */
    private static function eraseFromNotices(string $userId): void
    {
        DB::table('messaging_chain_stage_members')->where('user_id', $userId)->delete();
        DB::table('messaging_notice_group_members')->where('user_id', $userId)->delete();

        $without = static fn (array $ids): array => array_values(array_filter($ids, static fn (string $id): bool => $id !== $userId));

        self::stageRunsNaming($userId)->each(function (NoticeStageRun $run) use ($without): void {
            $run->notified_user_ids = $without($run->notified_user_ids);
            $run->skipped_user_ids = $without($run->skipped_user_ids);
            $run->save();
        });

        Notice::query()->where('acknowledged_by_user_id', $userId)->update(['acknowledged_by_user_id' => null]);
    }

    /**
     * @param  Builder<MailBounce>  $bounces
     * @return list<array{received_at: string, kind: string, status_code: ?string, diagnostic: ?string, address: string}>
     */
    private static function bounceExport(Builder $bounces): array
    {
        return array_values($bounces->orderBy('received_at')->get()->map(fn (MailBounce $bounce): array => [
            'received_at' => $bounce->received_at->toIso8601String(),
            'kind' => $bounce->kind,
            'status_code' => $bounce->status_code,
            'diagnostic' => $bounce->diagnostic,
            'address' => $bounce->address,
        ])->all());
    }

    public function delete(SubjectRef $subject, DeletionMode $mode): void
    {
        if (! $subject->isAccountBacked()) {
            // The delivery log for that address is scrubbed like any other,
            // but the suppression's `email` is never touched — it is the key
            // that stops a future send to an address that already said no.
            MessageRecord::withoutBrandScope()
                ->where('recipient_email', $subject->email)
                ->update([
                    'recipient_email' => AnonymisedAddress::forAddress((string) $subject->email),
                    'rendered_subject' => null,
                    'rendered_body' => null,
                ]);

            MailBounce::withoutBrandScope()->whereRaw('lower(address) = ?', [mb_strtolower((string) $subject->email)])->delete();

            return;
        }

        $subjectId = $subject->userId;

        self::eraseFromNotices((string) $subjectId);
        $this->removeFromOnCallRoster((string) $subjectId);

        PushSubscription::query()->where('recipient_id', $subjectId)->delete();

        InboxNotification::withoutBrandScope()
            ->where('recipient_id', $subjectId)
            ->delete();

        /** @var Recipient|null $recipient */
        $recipient = Recipient::query()->find($subjectId);

        MessageRecord::withoutBrandScope()
            ->where('recipient_id', $subjectId)
            ->update([
                'recipient_email' => AnonymisedAddress::forAccount((string) $subjectId),
                'rendered_subject' => null,
                'rendered_body' => null,
            ]);

        // #562: the bounces go — those linked to the account and those that
        // carry only its address (a guest send before the account existed);
        // the suppression they caused stays (below).
        MailBounce::withoutBrandScope()
            ->where(function (Builder $query) use ($subjectId, $recipient): void {
                $query->where('recipient_id', $subjectId);

                if ($recipient !== null && ! AnonymisedAddress::matches($recipient->email)) {
                    $query->orWhere(fn (Builder $byAddress) => $byAddress
                        ->whereNull('recipient_id')
                        ->whereRaw('lower(address) = ?', [mb_strtolower((string) $recipient->email)]));
                }
            })
            ->delete();

        // Kept as a suppression, stripped of the account link: the address
        // itself is the key that stops a future send.
        Suppression::withoutBrandScope()
            ->where('recipient_id', $subjectId)
            ->update(['recipient_id' => null]);

        Recipient::query()->whereKey($subjectId)->update([
            'email' => AnonymisedAddress::forAccount((string) $subjectId),
            'display_name' => 'Deleted account',
        ]);
    }

    // ---- On-call roster (#649 AP6) -------------------------------------

    /**
     * The person leaves the operator's on-call plan: their slots go, and
     * so do their exceptions, since an exception names them as a person. An
     * exception that put only them on call would, once deleted, hand its
     * range back to the weekly pattern; so where nobody else shares the exact
     * range it becomes an explicit gap (nobody, `user_id` null) instead and
     * the note — free text that may name the person — is cleared. A gap in
     * the plan is visible on the roster page; a stage never silently pages a
     * stranger. Idempotent.
     */
    private function removeFromOnCallRoster(string $userId): void
    {
        DB::table('messaging_on_call_slots')->where('user_id', $userId)->delete();

        $overrides = DB::table('messaging_on_call_overrides')->where('user_id', $userId)->get(['id', 'operator_id', 'starts_at', 'ends_at']);

        foreach ($overrides as $override) {
            $shared = DB::table('messaging_on_call_overrides')
                ->where('operator_id', $override->operator_id)
                ->where('starts_at', $override->starts_at)
                ->where('ends_at', $override->ends_at)
                ->where('id', '!=', $override->id)
                ->whereNotNull('user_id')
                ->where('user_id', '!=', $userId)
                ->exists();

            if ($shared) {
                DB::table('messaging_on_call_overrides')->where('id', $override->id)->delete();
            } else {
                DB::table('messaging_on_call_overrides')->where('id', $override->id)->update(['user_id' => null, 'note' => null]);
            }
        }
    }
}
