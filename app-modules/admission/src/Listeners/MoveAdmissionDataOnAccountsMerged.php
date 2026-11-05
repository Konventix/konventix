<?php

declare(strict_types=1);

namespace Konventix\Admission\Listeners;

use Konventix\Admission\Actions\CollapseCrewAdmissions;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\AdmissionClaimLink;
use Konventix\Admission\Models\BadgeSetting;
use Konventix\Admission\Models\CheckIn;
use Konventix\Admission\Models\EventPresence;
use Konventix\Identity\Events\AccountsMerged;
use Konventix\Platform\Accounts\AccountMergeReport;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;

/**
 * #285 (spec B8): the person's tickets move — the ones they hold and the
 * ones they bought, for themselves or for others, crew tickets included —
 * with the claim links they used, the scans made on them (`check_ins.holder_user_id`, so attendance
 * follows the person) and their presence per event. No event is announced (but for the `AdmissionRevoked` of a duplicate crew ticket): every
 * module that projects a holder (Platform's hub access, Resources,
 * Competition) moves its own copy on the same `AccountsMerged`.
 *
 * `admission_event_presence` is unique per `(event_id, user_id)`: on an
 * event both accounts were at the survivor's row stays — but a closed
 * account that is currently *in* (last scan direction `in`) while the
 * survivor's row is not hands its door state over (direction, scan time,
 * window, hub access, ticket; the earlier first admission wins), exactly as
 * Community carries `checked_in`, so the two modules no longer contradict
 * each other until the next scan (#432-2). The announcement markers are
 * cleared so the presence sweep announces the carried state. The token is not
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

        // #655: the label switches a holder chose follow the tickets that
        // actually move. The ids are read before the tickets move. Crew tickets
        // move with the rest (#661): a crew ticket belongs to the person, not
        // to an assignment, and Staffing moves the crew list row the same way.
        $moving = Admission::withoutBrandScope()->where('holder_user_id', $from)->pluck('id')->all();

        $report->record(self::MODULE, 'Tickets held', Admission::withoutBrandScope()->whereIn('id', $moving)->update(['holder_user_id' => $to]));
        $report->record(self::MODULE, 'Tickets bought', Admission::withoutBrandScope()->where('buyer_user_id', $from)->update(['buyer_user_id' => $to]));
        $report->record(self::MODULE, 'Claimed ticket links', AdmissionClaimLink::withoutBrandScope()->where('claimed_by_user_id', $from)->update(['claimed_by_user_id' => $to]));
        $report->record(self::MODULE, 'Badge label settings', BadgeSetting::withoutBrandScope()->where('holder_user_id', $from)->whereIn('admission_id', $moving)->update(['holder_user_id' => $to]));
        $report->record(self::MODULE, 'Ticket scans', CheckIn::withoutBrandScope()->where('holder_user_id', $from)->update(['holder_user_id' => $to]));

        $this->collapseCrewTickets($to, $report);

        $this->carryDoorState($from, $to);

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

    /**
     * Two accounts that were both crew of an event bring two crew tickets to
     * the survivor; the person has one ticket per event (D-CRW-01), so the
     * extras collapse the way the migration's do ({@see CollapseCrewAdmissions}).
     * A preview rolls this back with everything else.
     */
    private function collapseCrewTickets(string $survivor, AccountMergeReport $report): void
    {
        $events = Admission::withoutBrandScope()
            ->crew()
            ->where('holder_user_id', $survivor)
            ->whereIn('state', [AdmissionState::Issued->value, AdmissionState::Assigned->value])
            ->select('brand_id', 'event_id')
            ->groupBy('brand_id', 'event_id')
            ->havingRaw('count(*) > 1')
            ->get();

        foreach ($events as $row) {
            $collapsed = app(ActionDispatcher::class)->as(Actor::system('admission:crew-collapse'))->dispatch(CollapseCrewAdmissions::class, $row->brand_id, $row->event_id, $survivor);

            if ($collapsed->revokedIds !== []) {
                $report->conflict(self::MODULE, 'Crew ticket of the same event', 'Both accounts were crew of the event; the surviving account keeps one ticket and the other was revoked.');
            }
        }
    }

    private function carryDoorState(string $from, string $to): void
    {
        $closedIn = EventPresence::withoutBrandScope()->where('user_id', $from)->where('last_direction', 'in')->get();

        foreach ($closedIn as $closed) {
            $survivor = EventPresence::withoutBrandScope()
                ->where('user_id', $to)
                ->where('event_id', $closed->event_id)
                ->where('last_direction', '!=', 'in')
                ->first();

            if ($survivor === null) {
                continue;
            }

            $survivor->forceFill([
                'admission_id' => $closed->admission_id,
                'first_admitted_at' => min($survivor->first_admitted_at, $closed->first_admitted_at),
                'last_check_in_at' => $closed->last_check_in_at,
                'last_direction' => 'in',
                'window_ends_at' => $closed->window_ends_at,
                'hub_access' => $closed->hub_access,
                'access_ended_reason' => $closed->access_ended_reason,
                'day_label' => $closed->day_label,
                'announced_hub_access' => null,
                'announced_direction' => null,
            ])->save();
        }
    }
}
