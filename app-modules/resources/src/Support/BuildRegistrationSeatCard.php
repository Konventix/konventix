<?php

declare(strict_types=1);

namespace Konventix\Resources\Support;

use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Users\UserDirectory;
use Konventix\Resources\Actions\PlaceClaimForOperator;
use Konventix\Resources\Actions\ReleaseSeatForOperator;
use Konventix\Resources\Actions\TransferResourceBooking;
use Konventix\Resources\Data\RegistrationSeatCardData;
use Konventix\Resources\Data\RegistrationSeatClaimData;
use Konventix\Resources\Data\RegistrationSeatRowData;
use Konventix\Resources\Data\RegistrationSeatTicketData;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Models\Resource as BookableResource;
use Konventix\Resources\Models\ResourceAdmission;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Queries\SeatClaimsAdminQuery;

/**
 * The seats of one registration for the console card (#279), rendered under
 * the authority of the registration page that hosts the
 * `registration.admin.show` slot (R18): no capability of its own, no change in
 * who sees the card. Runs inside the registration's brand (the slot caller
 * sets it), but escapes the scope per query anyway: this is console code.
 *
 * The card's three flags come from the dispatcher (R3), asked on the card's
 * first claim: the claim is the row that carries the brand, the three Actions'
 * `authorize()` read only brand ids, and every claim of one card belongs to
 * one registration. The viewer's flags are therefore exactly what the Actions
 * would decide, so the card never offers a 403.
 */
final class BuildRegistrationSeatCard
{
    public function __construct(
        private readonly UserDirectory $directory,
        private readonly ActionDispatcher $dispatcher,
    ) {}

    public function handle(string $registrationId, string $brandId): ?RegistrationSeatCardData
    {
        $claims = ResourceClaim::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('registration_id', $registrationId)
            ->where('state', '!=', ClaimState::Released)
            ->orderByRaw('amendment_id is not null')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        if ($claims->isEmpty()) {
            return null;
        }

        $bookings = ResourceBooking::withoutBrandScope()
            ->whereIn('claim_id', $claims->modelKeys())
            ->whereIn('state', BookingState::occupyingValues())
            ->get()
            ->groupBy('claim_id');

        $allBookings = $bookings->flatten(1);

        $places = BookableResource::withoutBrandScope()->withTrashed()
            ->whereIn('id', $allBookings->pluck('resource_id')->all())
            ->get()
            ->keyBy('id');

        $admissions = ResourceAdmission::withoutBrandScope()
            ->whereIn('id', $allBookings->pluck('admission_id')->filter()->all())
            ->get()
            ->keyBy('id');

        $tickets = collect(ClaimAdmissions::forClaims($claims));

        // The buyer is the original claim's registrant (the list puts it first).
        $registrantId = $claims->first()->registrant_user_id;

        $names = $this->directory->namesFor(
            array_values(array_unique(array_filter(array_merge(
                $admissions->pluck('holder_user_id')->all(),
                $tickets->flatten(1)->pluck('holder_user_id')->all(),
                [$registrantId],
            )))),
            [$brandId],
        );

        $zones = PlanZoneLabels::forPlans(array_values(array_unique(array_filter($places->pluck('plan_id')->all()))));

        $sections = $claims->map(function (ResourceClaim $claim) use ($bookings, $places, $admissions, $tickets, $names, $zones): RegistrationSeatClaimData {
            $seats = ($bookings[$claim->getKey()] ?? collect())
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
                        holderUsername: $holderId === null ? null : ($names[$holderId]['username'] ?? null),
                    );
                })
                ->sortBy('ref', SORT_NATURAL)
                ->values()
                ->all();

            return new RegistrationSeatClaimData(
                claimId: (string) $claim->getKey(),
                claimState: $claim->state->value,
                quantity: $claim->quantity,
                seatingMode: $claim->seating_mode,
                isAmendment: $claim->amendment_id !== null,
                seats: array_values($seats),
                admissions: array_values($tickets[(string) $claim->getKey()]->map(fn (ResourceAdmission $ticket): RegistrationSeatTicketData => new RegistrationSeatTicketData(
                    id: (string) $ticket->getKey(),
                    holderName: $ticket->holder_user_id === null
                        ? null
                        : ($names[$ticket->holder_user_id]['name'] ?? substr($ticket->holder_user_id, -8)),
                    holderUsername: $ticket->holder_user_id === null ? null : ($names[$ticket->holder_user_id]['username'] ?? null),
                ))->values()->all()),
            );
        });

        $subject = $claims->first();

        // The endpoints behind the buttons find their row through the seat
        // Queries (SeatClaimsAdminQuery, SeatBookingsAdminQuery), which need
        // view-resources: a role without it would be offered a 403.
        $mayFind = $this->dispatcher->canQuery(SeatClaimsAdminQuery::class);

        return new RegistrationSeatCardData(
            registrantName: $registrantId === null
                ? null
                : ($names[$registrantId]['name'] ?? substr($registrantId, -8)),
            registrantUsername: $registrantId === null ? null : ($names[$registrantId]['username'] ?? null),
            canMove: $mayFind && $this->dispatcher->can(TransferResourceBooking::class, $subject),
            canRelease: $mayFind && $this->dispatcher->can(ReleaseSeatForOperator::class, $subject),
            canPlace: $mayFind && $this->dispatcher->can(PlaceClaimForOperator::class, $subject),
            claims: array_values($sections->all()),
        );
    }
}
