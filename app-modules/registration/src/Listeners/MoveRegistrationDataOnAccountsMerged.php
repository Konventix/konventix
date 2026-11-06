<?php

declare(strict_types=1);

namespace Konventix\Registration\Listeners;

use Konventix\Identity\Events\AccountsMerged;
use Konventix\Platform\Accounts\AccountMergeReport;
use Konventix\Registration\Enums\RegistrationStatus;
use Konventix\Registration\Enums\WaitlistState;
use Konventix\Registration\Models\EntryConditionAssertion;
use Konventix\Registration\Models\HeldTicket;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\WaitlistEntry;

/**
 * #285 (spec B8): the closed account's registrations, waitlist entries and
 * entry-condition declarations move to the survivor inside the merge
 * transaction. Ungated (no brand on the event), every query escapes
 * BrandScope (the merge runs on the operator admin host).
 *
 * No unique index involves the registrant, so nothing can collide in the
 * database. Two *live* registrations for the same event, or two live
 * waitlist entries for the same type, are both kept and reported — a
 * registration is a commercial act and is never deleted by a merge
 * (ruling). The registrant name projection (`registration_registrants`)
 * stays keyed by the closed account; nothing points at it any more.
 * Actor columns (`approved_by_user_id`, `cancelled_by_user_id`, …) stay.
 */
final class MoveRegistrationDataOnAccountsMerged
{
    private const string MODULE = 'registration';

    private const array LIVE_REGISTRATION = [
        RegistrationStatus::Submitted->value,
        RegistrationStatus::Approved->value,
        RegistrationStatus::Confirmed->value,
    ];

    public function handle(AccountsMerged $event): void
    {
        $report = app(AccountMergeReport::class);
        $from = $event->mergedUserId;
        $to = $event->survivingUserId;

        $this->flagDoubles(
            Registration::withoutBrandScope()->where('registrant_user_id', $to)->whereIn('status', self::LIVE_REGISTRATION)->pluck('event_id')->all(),
            Registration::withoutBrandScope()->where('registrant_user_id', $from)->whereIn('status', self::LIVE_REGISTRATION)->pluck('event_id')->all(),
            $report,
            'Registration for an event both accounts registered for',
            'Both registrations are kept; review them with the person.',
        );

        $liveWaitlist = [WaitlistState::Queued->value, WaitlistState::Offered->value];

        $this->flagDoubles(
            WaitlistEntry::withoutBrandScope()->where('registrant_user_id', $to)->whereIn('state', $liveWaitlist)->pluck('registration_type_id')->all(),
            WaitlistEntry::withoutBrandScope()->where('registrant_user_id', $from)->whereIn('state', $liveWaitlist)->pluck('registration_type_id')->all(),
            $report,
            'Waitlist entry for a ticket type both accounts queued for',
            'Both entries are kept; withdraw one with the person.',
        );

        $report->record(self::MODULE, 'Registrations', Registration::withoutBrandScope()
            ->where('registrant_user_id', $from)
            ->update(['registrant_user_id' => $to]));

        $report->record(self::MODULE, 'Waitlist entries', WaitlistEntry::withoutBrandScope()
            ->where('registrant_user_id', $from)
            ->update(['registrant_user_id' => $to]));

        $report->record(self::MODULE, 'Entry condition declarations', EntryConditionAssertion::withoutBrandScope()
            ->where('subject_user_id', $from)
            ->update(['subject_user_id' => $to]));

        // #682: the holder column of the held-ticket read model follows the
        // person, as Admission moves its own `holder_user_id`. Two accounts
        // that held tickets of one event become one holder, and the public
        // count (distinct holders) counts them once.
        $report->record(self::MODULE, 'Held tickets', HeldTicket::withoutBrandScope()
            ->where('holder_user_id', $from)
            ->update(['holder_user_id' => $to]));
    }

    /**
     * @param  array<mixed>  $survivorKeys
     * @param  array<mixed>  $closedKeys
     */
    private function flagDoubles(array $survivorKeys, array $closedKeys, AccountMergeReport $report, string $what, string $resolution): void
    {
        foreach ($closedKeys as $key) {
            if (in_array($key, $survivorKeys, true)) {
                $report->conflict(self::MODULE, $what, $resolution);
            }
        }
    }
}
