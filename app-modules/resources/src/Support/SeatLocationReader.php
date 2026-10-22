<?php

declare(strict_types=1);

namespace Konventix\Resources\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Konventix\Resources\Data\LocatedPlaceData;
use Konventix\Resources\Data\LocatedRowData;
use Konventix\Resources\Data\LocatedSeatData;
use Konventix\Resources\Enums\ClaimState;
// Aliased: an unqualified "Resource" in a docblock generic collides with
// PHP's `resource` pseudo-type and pint's docblock fixer silently lowercases
// it (the same trap fixed in PlanConsoleReader.php).
use Konventix\Resources\Models\Resource as BookableResource;
use Konventix\Resources\Models\ResourceAdmission;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Models\ResourceType;
use Konventix\Resources\Models\SeatRow;

/**
 * Which places belong to a ticket, or to a person (D-RES-04, F3c): the answer
 * the admission and competition check-in desks point at on the plan. It
 * reads only the bookings it was handed — `SeatLocationQuery`, the event's
 * occupying bookings under `view-resources` and the console scope — and the
 * tickets and claims of that event; no capability of its own (R17/R18, the
 * pattern of `PlanConsoleReader`). Runs on the admin host, so every query
 * escapes `BrandScope` (ADR-0029).
 *
 * **A ticket's places** are the ones bound to it (`resource_bookings.admission_id`)
 * and, when it has none of its own, the places its registration holds without
 * a ticket binding — the rule the attendee list applies for its Seat column
 * (`admission_seats`, `admission_registration_seats`, #103), so the plan and
 * the list never name different places for one guest.
 *
 * **A person's places** follow the occupancy overlay: a ticket-bound booking
 * belongs to the ticket's holder, any other to the claim's registrant
 * (`PlanConsoleReader::occupancy()`), so the highlight on a team's seats is
 * exactly what the plan view shows as that person's.
 *
 * A subject the event does not know is an entry with no places, never an
 * error, and never a hint that it exists elsewhere.
 */
final class SeatLocationReader
{
    /**
     * @param  Builder<ResourceBooking>  $bookings  `SeatLocationQuery`
     * @param  list<string>  $admissionIds
     * @return list<LocatedSeatData> one per id asked, in the order asked
     */
    public function ofAdmissions(Builder $bookings, string $brandId, string $eventId, array $admissionIds): array
    {
        $ids = array_values(array_unique($admissionIds));

        if ($ids === []) {
            return [];
        }

        /** @var Collection<string, ResourceAdmission> $admissions */
        $admissions = ResourceAdmission::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('event_id', $eventId)
            ->whereIn('id', $ids)
            ->get()
            ->keyBy('id');

        $bound = (clone $bookings)
            ->whereIn('admission_id', $admissions->keys()->all())
            ->get()
            ->groupBy('admission_id');

        $registrationIds = $admissions
            ->reject(fn (ResourceAdmission $admission): bool => $bound->has($admission->id))
            ->pluck('registration_id')
            ->filter()
            ->unique()
            ->values()
            ->all();

        $unbound = $registrationIds === []
            ? collect()
            : (clone $bookings)
                ->whereNull('admission_id')
                ->whereIn('registration_id', $registrationIds)
                ->get()
                ->groupBy('registration_id');

        // A row ticket's places are the row's, not one ticket's (ADR-0090):
        // the bookings of its claim leave the places and become a row.
        $rowClaims = $this->rowClaimsOf($bound->flatten(1)->concat($unbound->flatten(1)));
        $rows = $this->rowsOf($bookings, $rowClaims);

        $places = $this->placesOf($bound->flatten(1)->concat($unbound->flatten(1)));

        return array_map(function (string $id) use ($admissions, $bound, $unbound, $places, $rowClaims, $rows): LocatedSeatData {
            $admission = $admissions->get($id);

            if ($admission === null) {
                return new LocatedSeatData($id, false, []);
            }

            $own = $bound->get($id);

            if ($own !== null && $own->isNotEmpty()) {
                return new LocatedSeatData($id, false, $this->placeData($own, $places), $this->rowOf($own, $rowClaims, $rows));
            }

            $shared = $admission->registration_id === null ? null : $unbound->get($admission->registration_id);

            if ($shared === null) {
                return new LocatedSeatData($id, false, []);
            }

            // The registration's places that are not a row ticket's keep the
            // #103 reading; the row's are one row with no seat chosen yet.
            $plain = $shared->reject(fn (ResourceBooking $booking): bool => isset($rowClaims[(string) $booking->claim_id]));
            $row = $this->rowOf($shared->reject(fn (ResourceBooking $booking): bool => ! isset($rowClaims[(string) $booking->claim_id])), $rowClaims, $rows);
            $found = $this->placeData($plain, $places);

            return new LocatedSeatData($id, $found !== [], $found, $found === [] ? $row : null);
        }, $ids);
    }

    /**
     * @param  Builder<ResourceBooking>  $bookings  `SeatLocationQuery`
     * @param  list<string>  $userIds
     * @return list<LocatedSeatData> one per id asked, in the order asked
     */
    public function ofUsers(Builder $bookings, string $brandId, string $eventId, array $userIds): array
    {
        $ids = array_values(array_unique($userIds));

        if ($ids === []) {
            return [];
        }

        $heldTickets = ResourceAdmission::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('event_id', $eventId)
            ->whereIn('holder_user_id', $ids)
            ->get(['id', 'registration_id', 'holder_user_id']);

        $ownClaims = ResourceClaim::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('event_id', $eventId)
            ->whereIn('registrant_user_id', $ids)
            ->pluck('id')
            ->all();

        $heldTicketIds = $heldTickets->pluck('id')->all();

        $found = $heldTicketIds === [] && $ownClaims === []
            ? collect()
            : (clone $bookings)
                ->where(function (Builder $query) use ($heldTicketIds, $ownClaims): void {
                    $query->whereIn('admission_id', $heldTicketIds)->orWhereIn('claim_id', $ownClaims);
                })
                ->get();

        // Who each booking is for, decided as the occupancy overlay does: the
        // holder of the bound ticket, else — for a claim that is not a row
        // ticket's — the claim's registrant. A row ticket's unpicked place is
        // the row's, so it is nobody's here.
        $holders = ResourceAdmission::withoutBrandScope()
            ->whereIn('id', $found->pluck('admission_id')->filter()->unique()->all())
            ->pluck('holder_user_id', 'id');
        $claims = ResourceClaim::withoutBrandScope()
            ->whereIn('id', $found->pluck('claim_id')->filter()->unique()->all())
            ->get(['id', 'registrant_user_id', 'row_seats_min'])
            ->keyBy('id');

        $byUser = $found->groupBy(function (ResourceBooking $booking) use ($holders, $claims): string {
            $claim = $booking->claim_id === null ? null : $claims->get($booking->claim_id);

            return (string) (
                ($booking->admission_id === null ? null : $holders->get($booking->admission_id))
                ?? ($claim === null || $claim->row_seats_min !== null ? null : $claim->registrant_user_id)
            );
        });

        // A holder of a row ticket who has not picked yet sits in the row.
        $rowClaims = $this->rowClaimsOf($found);
        $pending = $this->pendingRowTicketsOf($brandId, $eventId, $heldTickets, $found);
        $rowClaims += $pending['claims'];
        $rows = $this->rowsOf($bookings, $rowClaims);

        $places = $this->placesOf($found);

        return array_map(function (string $id) use ($byUser, $places, $rowClaims, $rows, $pending): LocatedSeatData {
            $own = $byUser->get($id);
            $placeData = $own === null ? [] : $this->placeData($own, $places);
            $row = $own === null ? null : $this->rowOf($own, $rowClaims, $rows);

            if ($placeData === [] && isset($pending['byUser'][$id])) {
                $row = $rows[$pending['byUser'][$id]] ?? null;
            }

            return new LocatedSeatData($id, false, $placeData, $row);
        }, $ids);
    }

    /**
     * The row claims behind some bookings: claim id => row id. A claim is a
     * row ticket's when it carries its size range (`row_seats_min`).
     *
     * @param  Collection<array-key, ResourceBooking>  $bookings
     * @return array<string, string>
     */
    private function rowClaimsOf(Collection $bookings): array
    {
        $claimIds = $bookings->pluck('claim_id')->filter()->unique()->values()->all();

        if ($claimIds === []) {
            return [];
        }

        $rowClaims = [];

        foreach (ResourceClaim::withoutBrandScope()
            ->whereIn('id', $claimIds)
            ->whereNotNull('row_seats_min')
            ->whereNotNull('seat_row_id')
            ->get(['id', 'seat_row_id']) as $claim) {
            $rowClaims[(string) $claim->id] = (string) $claim->seat_row_id;
        }

        return $rowClaims;
    }

    /**
     * The tickets of a row ticket their holder has not picked a seat for —
     * the users' answer is the row for them: user id => claim id, and the
     * claim => row ids those need.
     *
     * @param  Collection<int, ResourceAdmission>  $heldTickets
     * @param  Collection<array-key, ResourceBooking>  $found
     * @return array{byUser: array<string, string>, claims: array<string, string>}
     */
    private function pendingRowTicketsOf(string $brandId, string $eventId, Collection $heldTickets, Collection $found): array
    {
        $unseated = $heldTickets
            ->reject(fn (ResourceAdmission $ticket): bool => $found->contains(fn (ResourceBooking $booking): bool => $booking->admission_id === $ticket->id))
            ->filter(fn (ResourceAdmission $ticket): bool => $ticket->registration_id !== null);

        if ($unseated->isEmpty()) {
            return ['byUser' => [], 'claims' => []];
        }

        $claimByRegistration = ResourceClaim::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('event_id', $eventId)
            ->whereIn('registration_id', $unseated->pluck('registration_id')->unique()->all())
            ->whereNotNull('row_seats_min')
            ->whereNotNull('seat_row_id')
            ->where('state', '!=', ClaimState::Released->value)
            ->get(['id', 'registration_id', 'seat_row_id'])
            ->keyBy('registration_id');

        $byUser = [];
        $claims = [];

        foreach ($unseated as $ticket) {
            $claim = $claimByRegistration->get((string) $ticket->registration_id);

            if ($claim === null || $ticket->holder_user_id === null) {
                continue;
            }

            $byUser[(string) $ticket->holder_user_id] ??= (string) $claim->id;
            $claims[(string) $claim->id] = (string) $claim->seat_row_id;
        }

        return ['byUser' => $byUser, 'claims' => $claims];
    }

    /**
     * Each row claim's row as the desk shows it, by claim id: the label and
     * every place the claim holds (picked or not).
     *
     * @param  Builder<ResourceBooking>  $bookings  `SeatLocationQuery`
     * @param  array<string, string>  $rowClaims  claim id => row id
     * @return array<string, LocatedRowData>
     */
    private function rowsOf(Builder $bookings, array $rowClaims): array
    {
        if ($rowClaims === []) {
            return [];
        }

        $labels = SeatRow::withoutBrandScope()
            ->withTrashed()
            ->whereIn('id', array_values(array_unique($rowClaims)))
            ->pluck('label', 'id');

        $placeIds = (clone $bookings)
            ->whereIn('claim_id', array_keys($rowClaims))
            ->orderBy('resource_id')
            ->get(['claim_id', 'resource_id'])
            ->groupBy('claim_id');

        $rows = [];

        foreach ($rowClaims as $claimId => $rowId) {
            $rows[$claimId] = new LocatedRowData(
                id: $rowId,
                label: (string) ($labels->get($rowId) ?? ''),
                placeIds: array_values(($placeIds->get($claimId) ?? collect())
                    ->pluck('resource_id')
                    ->map(strval(...))
                    ->unique()
                    ->all()),
            );
        }

        return $rows;
    }

    /**
     * The row the given bookings are in, if their claim is a row ticket's.
     *
     * @param  Collection<array-key, ResourceBooking>  $bookings
     * @param  array<string, string>  $rowClaims  claim id => row id
     * @param  array<string, LocatedRowData>  $rows  by claim id
     */
    private function rowOf(Collection $bookings, array $rowClaims, array $rows): ?LocatedRowData
    {
        foreach ($bookings as $booking) {
            if ($booking->claim_id !== null && isset($rowClaims[$booking->claim_id])) {
                return $rows[$booking->claim_id] ?? null;
            }
        }

        return null;
    }

    /**
     * The places behind some bookings, with the words a person says them in:
     * ref, zone label and category name — a bounded number of queries,
     * whatever the number of bookings. A place that left its plan, or never
     * had one, is not here: there is nothing to point at.
     *
     * @param  Collection<array-key, ResourceBooking>  $bookings
     * @return Collection<string, LocatedPlaceData> by place id
     */
    private function placesOf(Collection $bookings): Collection
    {
        $rows = BookableResource::withoutBrandScope()
            ->whereIn('id', $bookings->pluck('resource_id')->unique()->all())
            ->whereNotNull('plan_id')
            ->get();

        $zones = PlanZoneLabels::forPlans(array_values(array_unique($rows->pluck('plan_id')->all())));
        $typeNames = ResourceType::withoutBrandScope()
            ->whereIn('id', $rows->pluck('resource_type_id')->unique()->all())
            ->pluck('name', 'id');

        return $rows->mapWithKeys(fn (BookableResource $place): array => [
            $place->id => new LocatedPlaceData(
                id: $place->id,
                planId: (string) $place->plan_id,
                ref: (string) ($place->ref ?? $place->label),
                zone: $place->zone_id === null ? null : ($zones[$place->plan_id][$place->zone_id] ?? null),
                category: (string) ($typeNames[$place->resource_type_id] ?? ''),
            ),
        ]);
    }

    /**
     * @param  Collection<array-key, ResourceBooking>  $bookings
     * @param  Collection<string, LocatedPlaceData>  $places
     * @return list<LocatedPlaceData> in the order a person reads refs (A-2 before A-10)
     */
    private function placeData(Collection $bookings, Collection $places): array
    {
        return array_values($bookings
            ->map(fn (ResourceBooking $booking): ?LocatedPlaceData => $places->get($booking->resource_id))
            ->filter()
            ->unique('id')
            ->sort(fn (LocatedPlaceData $a, LocatedPlaceData $b): int => strnatcasecmp($a->ref, $b->ref))
            ->all());
    }
}
