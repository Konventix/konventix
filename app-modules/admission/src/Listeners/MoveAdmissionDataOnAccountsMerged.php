<?php

declare(strict_types=1);

namespace Konventix\Admission\Listeners;

use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\AdmissionClaimLink;
use Konventix\Admission\Models\CheckIn;
use Konventix\Admission\Models\EventPresence;
use Konventix\Identity\Events\AccountsMerged;
use Konventix\Platform\Accounts\AccountMergeReport;

/**
 * #285 (spec B8): the person's tickets move — the ones they hold and the
 * ones they bought, for themselves or for others — with the claim links
 * they used, the scans made on them (`check_ins.holder_user_id`, so attendance
 * follows the person) and their presence per event. No event is announced: every
 * module that projects a holder (Platform's hub access, Resources,
 * Competition) moves its own copy on the same `AccountsMerged`.
 *
 * `admission_event_presence` is unique per `(event_id, user_id)`: on an
 * event both accounts were at the survivor's row stays. The token is not
 * reissued — it carries no holder identity. Door actor columns
 * (`check_ins.actor_user_id`, `operator_user_id`) and `admission_people`
 * stay.
 */
final class MoveAdmissionDataOnAccountsMerged
{
    private const string MODULE = 'admission';

    public function handle(AccountsMerged $event): void
    {
        $report = app(AccountMergeReport::class);
        $from = $event->mergedUserId;
        $to = $event->survivingUserId;

        $report->record(self::MODULE, 'Tickets held', Admission::withoutBrandScope()->where('holder_user_id', $from)->update(['holder_user_id' => $to]));
        $report->record(self::MODULE, 'Tickets bought', Admission::withoutBrandScope()->where('buyer_user_id', $from)->update(['buyer_user_id' => $to]));
        $report->record(self::MODULE, 'Claimed ticket links', AdmissionClaimLink::withoutBrandScope()->where('claimed_by_user_id', $from)->update(['claimed_by_user_id' => $to]));

        $report->record(self::MODULE, 'Ticket scans', CheckIn::withoutBrandScope()->where('holder_user_id', $from)->update(['holder_user_id' => $to]));

        $sharedEvents = EventPresence::withoutBrandScope()->where('user_id', $to)->pluck('event_id')->all();

        $dropped = EventPresence::withoutBrandScope()
            ->where('user_id', $from)
            ->whereIn('event_id', $sharedEvents)
            ->delete();

        for ($i = 0; $i < $dropped; $i++) {
            $report->conflict(self::MODULE, 'Presence at an event', "Kept the surviving account's entry; the closed account's duplicate was removed.");
        }

        $report->record(self::MODULE, 'Event presence', EventPresence::withoutBrandScope()->where('user_id', $from)->update(['user_id' => $to]));
    }
}
