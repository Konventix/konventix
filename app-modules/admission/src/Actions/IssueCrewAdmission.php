<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions;

use Illuminate\Support\Facades\DB;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Events\AdmissionIssued;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Support\NextAdmissionSerial;
use Konventix\Admission\Support\TicketReference;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\SystemOnly;

/**
 * Issues the crew ticket of a person who is crew of an event (D-STF-01, #661).
 *
 * **One ticket per person and event, valid for the whole event** (D-CRW-01):
 * no window, no shift, no hours. A crew member gets entry to the event; when a
 * person is crew through three shifts and the list at once, they have one ticket
 * and one QR code. It is issued when Staffing says the person is crew
 * (`CrewMemberAdded`) and is revoked when it says they no longer are
 * ({@see RevokeCrewAdmission}).
 *
 * A crew admission has **no registration**: the person is on the crew, not
 * registered, and there is no commercial act behind their ticket. That is why
 * `admissions.registration_id` became nullable — the alternative was inventing a
 * synthetic registration to satisfy a column, which would have put a fake row in
 * Registration's tables to please Admission's schema, exactly the coupling
 * ADR-0005 exists to prevent. "No registration" is also how every place in this
 * module tells crew from guests ({@see Admission::scopeCrew()}).
 *
 * Unlike a registration's admissions, this one is **assigned from birth**: the
 * whole point is that a known person is working, so there is no holder-less
 * placeholder phase and no claim link.
 *
 * Idempotent per person and event: a person who has a live crew ticket gets that
 * one back. If they have several (the days before #661 gave one ticket per
 * shift), the extras are collapsed first ({@see CollapseCrewAdmissions}), and a
 * window an old ticket still carries is cleared, so the ticket that answers is
 * always the whole-event one. A revoked ticket is history: a person who is
 * removed and added again gets a new one. Concurrent calls for the same person
 * and event meet at an advisory lock, so two workers cannot issue two tickets.
 *
 * Takes scalars, never Staffing's classes — the thin listener unpacks the
 * event (ADR-0004).
 *
 * ADR-0015 step 2 (R7): reached only from inside another Action (`->handle()`) or
 * dispatched by a listener or command as its named system actor; nobody may
 * run it as an operation of their own (`SystemOnly`).
 */
final class IssueCrewAdmission implements AuthorizesRows, AuthorizingAction
{
    use SystemOnly;

    public const string ROLE = 'crew';

    public function handle(string $eventId, string $brandId, string $userId, string $role = self::ROLE): Admission
    {
        return DB::transaction(function () use ($eventId, $brandId, $userId, $role): Admission {
            CollapseCrewAdmissions::lockPerson($brandId, $eventId, $userId);

            $live = Admission::withoutBrandScope()
                ->crew()
                ->where('brand_id', $brandId)
                ->where('event_id', $eventId)
                ->where('holder_user_id', $userId)
                ->whereIn('state', [AdmissionState::Issued->value, AdmissionState::Assigned->value])
                ->count();

            if ($live > 0) {
                // One live ticket: normalise it. Several: collapse to one.
                // Either way the survivor is the whole-event ticket.
                return app(CollapseCrewAdmissions::class)->handle($brandId, $eventId, $userId)->survivor;
            }

            $admission = new Admission([
                'registration_id' => null,
                'event_id' => $eventId,
                'holder_user_id' => $userId,
                'role' => $role,
                'valid_from' => null,
                'valid_until' => null,
                // Assigned, not Issued: a crew ticket belongs to a named person
                // from the moment it exists.
                'state' => AdmissionState::Assigned,
            ]);
            // brand_id from the payload, not ambient context (ADR-0010).
            // The collector number (#824), inside this transaction.
            $admission->forceFill(['brand_id' => $brandId, 'serial' => app(NextAdmissionSerial::class)->forEvent($eventId, $brandId)])->save();

            event(new AdmissionIssued(
                admissionId: $admission->id,
                registrationId: null,
                eventId: $eventId,
                brandId: $brandId,
                role: $role,
                holderUserId: $userId,
                issuedAt: $admission->created_at->toIso8601String(),
                ticketReference: TicketReference::of($admission->id),
            ));

            return $admission;
        });
    }
}
