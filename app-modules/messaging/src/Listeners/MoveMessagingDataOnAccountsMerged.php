<?php

declare(strict_types=1);

namespace Konventix\Messaging\Listeners;

use Illuminate\Support\Facades\DB;
use Konventix\Identity\Events\AccountsMerged;
use Konventix\Messaging\Models\InboxNotification;
use Konventix\Messaging\Models\MailBounce;
use Konventix\Messaging\Models\MessageRecord;
use Konventix\Messaging\Models\Notice;
use Konventix\Messaging\Models\NoticeStageRun;
use Konventix\Messaging\Models\NotificationPreference;
use Konventix\Messaging\Models\OnCallOverride;
use Konventix\Messaging\Models\OnCallSlot;
use Konventix\Messaging\Models\PushSubscription;
use Konventix\Platform\Accounts\AccountMergeReport;

/**
 * #285 (spec B8): the person's inbox, delivery log, bounces (#562), devices
 * and preferences follow an account merge. Suppressions stay: they belong to
 * the address that bounced or complained, not to the account. The
 * delivery log keeps its `recipient_email` snapshot — it records where a
 * message went — and the merge's own receipt to the closed address
 * (`identity.account-merged-closed`) never moves: it was sent to that address
 * after the commit, so a second delivery of the event would otherwise carry
 * it over to the survivor (#432). The `messaging_recipients` projection of the closed
 * account stays; Identity's events keep the survivor's current.
 *
 * Same push endpoint (`unique(recipient_id, endpoint)`) or the same
 * topic and channel (`unique(recipient_id, topic_key, channel)`): the
 * survivor's row stays — the survivor's own choice wins.
 *
 * #649 AP3: the notice chains name people too — stage members, notice group
 * members, the reached stages' `notified_user_ids`/`skipped_user_ids` and the
 * acknowledgement — so they follow the merge the way Support's escalation
 * does (#464): a list that already holds the survivor drops the closed
 * account's entry.
 *
 * Runs inside the merge transaction, ungated, writing tables only.
 */
final class MoveMessagingDataOnAccountsMerged
{
    private const string MODULE = 'messaging';

    /** The merge's own receipt to the closed address (#432): it stays with that address. */
    private const string CLOSED_RECEIPT = 'identity.account-merged-closed';

    private const string KEPT = "Kept the surviving account's entry; the closed account's duplicate was removed.";

    public function handle(AccountsMerged $event): void
    {
        $report = app(AccountMergeReport::class);
        $from = $event->mergedUserId;
        $to = $event->survivingUserId;

        $report->record(self::MODULE, 'In-app notifications', InboxNotification::withoutBrandScope()->where('recipient_id', $from)->update(['recipient_id' => $to]));
        $report->record(self::MODULE, 'Delivery log entries', MessageRecord::withoutBrandScope()
            ->where('recipient_id', $from)
            ->where('template_key', '!=', self::CLOSED_RECEIPT)
            ->update(['recipient_id' => $to]));
        // #562 D26: the survivor's export must include them, like the log.
        $report->record(self::MODULE, 'Bounces', MailBounce::withoutBrandScope()->where('recipient_id', $from)->update(['recipient_id' => $to]));

        $endpoints = PushSubscription::query()->where('recipient_id', $to)->pluck('endpoint')->all();
        $droppedDevices = PushSubscription::query()->where('recipient_id', $from)->whereIn('endpoint', $endpoints)->delete();

        for ($i = 0; $i < $droppedDevices; $i++) {
            $report->conflict(self::MODULE, 'Push subscription for the same device', self::KEPT);
        }

        $report->record(self::MODULE, 'Push subscriptions', PushSubscription::query()->where('recipient_id', $from)->update(['recipient_id' => $to]));

        $chosen = NotificationPreference::query()
            ->where('recipient_id', $to)
            ->get(['topic_key', 'channel'])
            ->map(fn (NotificationPreference $preference): string => $preference->topic_key.'|'.$preference->getRawOriginal('channel'))
            ->all();

        foreach (NotificationPreference::query()->where('recipient_id', $from)->get() as $preference) {
            if (in_array($preference->topic_key.'|'.$preference->getRawOriginal('channel'), $chosen, true)) {
                $preference->delete();
                $report->conflict(self::MODULE, 'Notification preference for the same topic', self::KEPT);
            }
        }

        $report->record(self::MODULE, 'Notification preferences', NotificationPreference::query()->where('recipient_id', $from)->update(['recipient_id' => $to]));

        $report->record(self::MODULE, 'Notice chain stage memberships', $this->moveMembers('messaging_chain_stage_members', 'stage_id', $from, $to));
        $report->record(self::MODULE, 'Notice group memberships', $this->moveMembers('messaging_notice_group_members', 'group_id', $from, $to));
        $report->record(self::MODULE, 'Notice stages reached', $this->moveStageRunLists($from, $to));
        $report->record(self::MODULE, 'Notice acknowledgements', Notice::query()->where('acknowledged_by_user_id', $from)->update(['acknowledged_by_user_id' => $to]));

        $this->moveOnCallRoster($report, $from, $to);
    }

    /**
     * #649 AP6: the on-call plan names people too. The closed account's slots
     * and exceptions go to the survivor; where the survivor already holds the
     * very same slot or the very same range, the closed account's row is
     * redundant and dropped.
     */
    private function moveOnCallRoster(AccountMergeReport $report, string $from, string $to): void
    {
        $movedSlots = 0;

        foreach (OnCallSlot::query()->where('user_id', $from)->get() as $slot) {
            $twin = OnCallSlot::query()
                ->where('operator_id', $slot->operator_id)
                ->where('weekday', $slot->weekday)
                ->where('starts_at_time', $slot->starts_at_time)
                ->where('ends_at_time', $slot->ends_at_time)
                ->where('user_id', $to)
                ->exists();

            if ($twin) {
                $slot->delete();

                continue;
            }

            $slot->forceFill(['user_id' => $to])->save();
            $movedSlots++;
        }

        $movedOverrides = 0;

        foreach (OnCallOverride::query()->where('user_id', $from)->get() as $override) {
            $twin = OnCallOverride::query()
                ->where('operator_id', $override->operator_id)
                ->where('starts_at', $override->starts_at)
                ->where('ends_at', $override->ends_at)
                ->where('user_id', $to)
                ->exists();

            if ($twin) {
                $override->delete();

                continue;
            }

            $override->forceFill(['user_id' => $to])->save();
            $movedOverrides++;
        }

        $report->record(self::MODULE, 'On-call slots', $movedSlots);
        $report->record(self::MODULE, 'On-call exceptions', $movedOverrides);
    }

    /**
     * Moves the closed account's rows of a member table to the survivor; a
     * row whose parent already lists the survivor is redundant and dropped.
     */
    private function moveMembers(string $table, string $parent, string $from, string $to): int
    {
        $moved = DB::table($table)
            ->where('user_id', $from)
            ->whereNotIn($parent, DB::table($table)->select($parent)->where('user_id', $to))
            ->update(['user_id' => $to]);

        return $moved + DB::table($table)->where('user_id', $from)->delete();
    }

    private function moveStageRunLists(string $from, string $to): int
    {
        $touched = 0;
        $swap = static fn (array $ids): array => array_values(array_unique(array_map(
            static fn (string $id): string => $id === $from ? $to : $id,
            $ids,
        )));

        NoticeStageRun::query()
            ->where(fn ($query) => $query->whereJsonContains('notified_user_ids', $from)->orWhereJsonContains('skipped_user_ids', $from))
            ->each(function (NoticeStageRun $run) use ($swap, &$touched): void {
                $run->notified_user_ids = $swap($run->notified_user_ids);
                $run->skipped_user_ids = $swap($run->skipped_user_ids);
                $run->save();
                $touched++;
            });

        return $touched;
    }
}
