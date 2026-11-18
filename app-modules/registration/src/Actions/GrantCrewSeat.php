<?php

declare(strict_types=1);

namespace Konventix\Registration\Actions;

use Illuminate\Support\Facades\DB;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\SystemOnly;
use Konventix\Platform\Imports\ImportContext;
use Konventix\Registration\Data\GrantData;
use Konventix\Registration\Data\RegistrationTypeData;
use Konventix\Registration\Enums\ConfirmationGate;
use Konventix\Registration\Enums\GrantKind;
use Konventix\Registration\Enums\PaymentStatus;
use Konventix\Registration\Enums\RegistrationApproval;
use Konventix\Registration\Enums\RegistrationSettlement;
use Konventix\Registration\Enums\RegistrationStatus;
use Konventix\Registration\Enums\RegistrationVisibility;
use Konventix\Registration\Enums\SeatingMode;
use Konventix\Registration\Events\RegistrationActionRecorded;
use Konventix\Registration\Events\RegistrationSubmitted;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationType;

/**
 * Gives a crew member a seat (#803, ADR-0005): the crew ticket is an
 * admission and carries no seat, so the seat comes the way every seat does,
 * from the seating grant of a confirmed registration. Staffing says a person
 * was given a seat in a category (`CrewSeatGranted`); this Action keeps the
 * one system-managed registration behind it.
 *
 * - **The type** "Crew-Sitzplatz · <category>" is ensured once per event and
 *   category (`crew_seat_resource_type_id`): free, `invite_only` (never listed
 *   and never reachable, there is no invitation for it), price none, no quota,
 *   no admission grant, one `seating` grant for that category with quantity 1
 *   and `pick`. It is created through `CreateRegistrationType`, so the
 *   console's own guards apply.
 * - **The registration** is free and confirmed at once, written the way an
 *   import writes history (`ImportRegistration`): `SubmitRegistration`'s
 *   guards refuse a type nobody may submit. `ConfirmRegistration` announces
 *   the grants, and Resources makes the seat claim as for any seating grant;
 *   the person picks the place in the ordinary picker. It runs inside
 *   `ImportContext`, which keeps the confirmation mail from going out:
 *   nobody is told (D-CRW-05).
 * - **A changed category** cancels the old registration (its claim and place
 *   are released by the ordinary cancel path) and creates the new one.
 *
 * Idempotent: a person with an active registration of the type gets nothing
 * new. A lock per event and category, then one per person, serialise two
 * concurrent grants (the type's unique index is the backstop).
 *
 * System-only: dispatched as `registration:crew-seat` by the listener.
 */
final class GrantCrewSeat implements AuthorizesRows, AuthorizingAction
{
    use SystemOnly;

    /** Reason code of a registration replaced by a seat in another category. */
    public const string REASON_CHANGED = 'crew_seat_changed';

    public function __construct(
        private readonly CreateRegistrationType $createType,
        private readonly ConfirmRegistration $confirm,
        private readonly CancelRegistration $cancel,
    ) {}

    public function handle(string $brandId, string $eventId, string $userId, string $resourceTypeId, string $resourceTypeName): ?Registration
    {
        return app(ImportContext::class)->run(fn (): ?Registration => DB::transaction(function () use ($brandId, $eventId, $userId, $resourceTypeId, $resourceTypeName): ?Registration {
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['crew-seat-type:'.$brandId.':'.$eventId.':'.$resourceTypeId]);
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['crew-seat:'.$brandId.':'.$eventId.':'.$userId]);

            $type = $this->ensureType($brandId, $eventId, $resourceTypeId, $resourceTypeName);

            $created = null;

            foreach ($this->activeSeats($brandId, $eventId, $userId) as $registration) {
                if ($registration->registration_type_id === $type->id) {
                    $created ??= $registration;

                    continue;
                }

                $this->cancel->handle($registration, null, self::REASON_CHANGED);
            }

            if ($created !== null) {
                return null;
            }

            $registration = $this->create($type, $userId);

            AfterCommit::dispatch(new RegistrationActionRecorded('registration.crew-seat-granted', $registration->id, $brandId, [
                'event_id' => $eventId,
                'user_id' => $userId,
                'resource_type_id' => $resourceTypeId,
            ]));

            return $registration;
        }));
    }

    /**
     * The person's live registrations of any crew seat type at the event.
     *
     * @return list<Registration>
     */
    public function activeSeats(string $brandId, string $eventId, string $userId): array
    {
        return array_values(Registration::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('event_id', $eventId)
            ->where('registrant_user_id', $userId)
            ->whereIn('status', CancelRegistration::LEGAL_FROM_STATES)
            ->whereIn('registration_type_id', RegistrationType::withoutBrandScope()
                ->where('brand_id', $brandId)
                ->where('event_id', $eventId)
                ->whereNotNull('crew_seat_resource_type_id')
                ->select('id'))
            ->lockForUpdate()
            ->get()
            ->all());
    }

    private function ensureType(string $brandId, string $eventId, string $resourceTypeId, string $resourceTypeName): RegistrationType
    {
        $name = 'Crew-Sitzplatz · '.$resourceTypeName;

        $type = RegistrationType::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('event_id', $eventId)
            ->where('crew_seat_resource_type_id', $resourceTypeId)
            ->first();

        if ($type !== null) {
            // The category may have been renamed since: the name is the one
            // thing about the type that follows it.
            if ($type->name !== $name) {
                $type->forceFill(['name' => $name])->save();
            }

            return $type;
        }

        $type = $this->createType->handle($brandId, new RegistrationTypeData(
            eventId: $eventId,
            name: $name,
            visibility: RegistrationVisibility::InviteOnly,
            approval: RegistrationApproval::None,
            settlement: RegistrationSettlement::Free,
            confirmationGate: ConfirmationGate::OnSubmit,
            termsDays: 14,
            grants: [new GrantData(
                kind: GrantKind::Seating,
                role: 'seat',
                quantity: 1,
                resourceTypeIds: [$resourceTypeId],
                seatingMode: SeatingMode::Pick,
            )],
        ));

        $type->forceFill(['crew_seat_resource_type_id' => $resourceTypeId])->save();

        return $type;
    }

    private function create(RegistrationType $type, string $userId): Registration
    {
        $registration = new Registration([
            'registration_type_id' => $type->id,
            'event_id' => $type->event_id,
            'registrant_user_id' => $userId,
            'status' => RegistrationStatus::Submitted,
            'quantity' => 1,
            'payment_status' => PaymentStatus::None,
            'organization_name' => null,
            'billing_recipient_name' => null,
            'billing_email' => null,
            'submitted_at' => now(),
        ]);
        $registration->forceFill(['brand_id' => $type->brand_id])->save();
        $registration->setRelation('registrationType', $type);

        event(new RegistrationSubmitted(
            registrationId: $registration->id,
            registrationTypeId: $type->id,
            eventId: $type->event_id,
            brandId: $registration->brand_id,
            registrantUserId: $registration->registrant_user_id,
            settlement: $type->settlement->value,
            confirmationGate: $type->confirmation_gate->value,
            submittedAt: $registration->submitted_at->toIso8601String(),
            imported: true,
        ));

        return $this->confirm->handle($registration);
    }
}
