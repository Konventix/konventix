<?php

declare(strict_types=1);

namespace Konventix\Resources\Queries;

use Illuminate\Support\Facades\Gate;
use Konventix\Platform\Users\UserDirectory;
use Konventix\Resources\Data\RegistrationSeatCardData;
use Konventix\Resources\Data\RegistrationSeatRowData;
use Konventix\Resources\Data\RegistrationSeatTicketData;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Enums\Permission;
use Konventix\Resources\Models\Resource as BookableResource;
use Konventix\Resources\Models\ResourceAdmission;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Support\PlanZoneLabels;

/**
 * The seats of one registration for the console card (#279). Runs inside the
 * registration's brand (the slot caller sets it), but escapes the scope per
 * query anyway: this is console code.
 */
final class RegistrationSeatCardQuery
{
    public function __construct(private readonly UserDirectory $directory) {}

    public function handle(string $registrationId, string $brandId): ?RegistrationSeatCardData
    {
        $claim = ResourceClaim::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('registration_id', $registrationId)
            ->where('state', '!=', ClaimState::Released)
            ->orderByDesc('created_at')
            ->first();

        if ($claim === null) {
            return null;
        }

        $bookings = ResourceBooking::withoutBrandScope()
            ->where('claim_id', $claim->getKey())
            ->whereIn('state', BookingState::occupyingValues())
            ->get();

        $places = BookableResource::withoutBrandScope()->withTrashed()
            ->whereIn('id', $bookings->pluck('resource_id')->all())
            ->get()
            ->keyBy('id');

        $admissions = ResourceAdmission::withoutBrandScope()
            ->whereIn('id', $bookings->pluck('admission_id')->filter()->all())
            ->get()
            ->keyBy('id');

        $tickets = ResourceAdmission::withoutBrandScope()
            ->where('registration_id', $registrationId)
            ->where('state', '!=', ResourceAdmission::STATE_REVOKED)
            ->orderBy('id')
            ->get();

        $names = $this->directory->namesFor(
            array_values(array_unique(array_filter(array_merge(
                $admissions->pluck('holder_user_id')->all(),
                $tickets->pluck('holder_user_id')->all(),
                [$claim->registrant_user_id],
            )))),
            [$brandId],
        );

        $zones = PlanZoneLabels::forPlans(array_values(array_unique(array_filter($places->pluck('plan_id')->all()))));

        $seats = $bookings
            ->map(function (ResourceBooking $booking) use ($places, $admissions, $names, $zones): RegistrationSeatRowData {
                $place = $places->get($booking->resource_id);
                $holderId = $booking->admission_id === null ? null : $admissions->get($booking->admission_id)?->holder_user_id;

                return new RegistrationSeatRowData(
                    bookingId: (string) $booking->getKey(),
                    ref: $place === null ? '' : (string) ($place->ref ?? $place->label),
                    label: $place === null ? '' : (string) $place->label,
                    zone: $place?->zone_id === null ? null : ($zones[$place->plan_id][$place->zone_id] ?? null),
                    admissionId: $booking->admission_id,
                    holderName: $holderId === null ? null : ($names[$holderId]['name'] ?? substr($holderId, -8)),
                );
            })
            ->sortBy('ref', SORT_NATURAL)
            ->values()
            ->all();
        $seats = array_values($seats);

        return new RegistrationSeatCardData(
            claimId: (string) $claim->getKey(),
            claimState: $claim->state->value,
            quantity: $claim->quantity,
            seatingMode: $claim->seating_mode,
            seats: $seats,
            canMove: Gate::allows(Permission::BookOnBehalf->value),
            canRelease: Gate::allows(Permission::ReleaseBookings->value),
            canPlace: Gate::allows(Permission::BookOnBehalf->value),
            registrantName: $claim->registrant_user_id === null
                ? null
                : ($names[$claim->registrant_user_id]['name'] ?? substr($claim->registrant_user_id, -8)),
            admissions: array_values($tickets->map(fn (ResourceAdmission $ticket): RegistrationSeatTicketData => new RegistrationSeatTicketData(
                id: (string) $ticket->getKey(),
                holderName: $ticket->holder_user_id === null
                    ? null
                    : ($names[$ticket->holder_user_id]['name'] ?? substr($ticket->holder_user_id, -8)),
            ))->values()->all()),
        );
    }
}
