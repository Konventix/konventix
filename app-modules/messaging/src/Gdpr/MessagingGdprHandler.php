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
        ];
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
