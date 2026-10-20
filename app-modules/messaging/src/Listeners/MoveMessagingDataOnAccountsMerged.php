<?php

declare(strict_types=1);

namespace Konventix\Messaging\Listeners;

use Konventix\Identity\Events\AccountsMerged;
use Konventix\Messaging\Models\InboxNotification;
use Konventix\Messaging\Models\MailBounce;
use Konventix\Messaging\Models\MessageRecord;
use Konventix\Messaging\Models\NotificationPreference;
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
    }
}
