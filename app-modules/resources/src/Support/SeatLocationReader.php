<?php

declare(strict_types=1);

namespace Konventix\Resources\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Konventix\Resources\Data\LocatedPlaceData;
use Konventix\Resources\Data\LocatedSeatData;
// Aliased: an unqualified "Resource" in a docblock generic collides with
// PHP's `resource` pseudo-type and pint's docblock fixer silently lowercases
// it (the same trap fixed in PlanConsoleReader.php).
use Konventix\Resources\Models\Resource as BookableResource;
use Konventix\Resources\Models\ResourceAdmission;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Models\ResourceType;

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

        $places = $this->placesOf($bound->flatten(1)->concat($unbound->flatten(1)));

        return array_map(function (string $id) use ($admissions, $bound, $unbound, $places): LocatedSeatData {
            $admission = $admissions->get($id);

            if ($admission === null) {
                return new LocatedSeatData($id, false, []);
            }

            $own = $bound->get($id);

            if ($own !== null && $own->isNotEmpty()) {
                return new LocatedSeatData($id, false, $this->placeData($own, $places));
            }

            $shared = $admission->registration_id === null ? null : $unbound->get($admission->registration_id);
            $found = $shared === null ? [] : $this->placeData($shared, $places);

            return new LocatedSeatData($id, $found !== [], $found);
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
            ->pluck('id')
            ->all();

        $ownClaims = ResourceClaim::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('event_id', $eventId)
            ->whereIn('registrant_user_id', $ids)
            ->pluck('id')
            ->all();

        $found = $heldTickets === [] && $ownClaims === []
            ? collect()
            : (clone $bookings)
                ->where(function (Builder $query) use ($heldTickets, $ownClaims): void {
                    $query->whereIn('admission_id', $heldTickets)->orWhereIn('claim_id', $ownClaims);
                })
                ->get();

        // Who each booking is for, decided as the occupancy overlay does.
        $holders = ResourceAdmission::withoutBrandScope()
            ->whereIn('id', $found->pluck('admission_id')->filter()->unique()->all())
            ->pluck('holder_user_id', 'id');
        $registrants = ResourceClaim::withoutBrandScope()
            ->whereIn('id', $found->pluck('claim_id')->filter()->unique()->all())
            ->pluck('registrant_user_id', 'id');

        $byUser = $found->groupBy(fn (ResourceBooking $booking): string => (string) (
            ($booking->admission_id === null ? null : $holders->get($booking->admission_id))
            ?? ($booking->claim_id === null ? null : $registrants->get($booking->claim_id))
        ));

        $places = $this->placesOf($found);

        return array_map(function (string $id) use ($byUser, $places): LocatedSeatData {
            $own = $byUser->get($id);

            return new LocatedSeatData($id, false, $own === null ? [] : $this->placeData($own, $places));
        }, $ids);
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
