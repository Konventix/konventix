<?php

declare(strict_types=1);

namespace Konventix\Resources\Support;

use Illuminate\Support\Collection;
use Konventix\Platform\Users\UserDirectory;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Models\Resource as BookableResource;
use Konventix\Resources\Models\ResourceAdmission;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Models\ResourceEventWindow;
use Konventix\Resources\Models\ResourceType;

/**
 * The reads that hang off a claim or a booking the seat console already
 * proved (`SeatClaimsAdminQuery`, `SeatBookingsAdminQuery`,
 * `UnplacedClaimsQuery`; the R17/R18 pattern): the event window and the names
 * behind the unplaced page, the placement dialog's eligible places and the
 * seat card's move options, the target place of a move. No capability of its
 * own. Runs on the admin host, so every query escapes `BrandScope`
 * (ADR-0029).
 */
final class SeatAssignmentReader
{
    public function __construct(
        private readonly UserDirectory $directory,
        private readonly EligiblePlaces $eligiblePlaces,
    ) {}

    /**
     * 404 for an event of a brand outside the console scope: the unplaced
     * page does not confirm that a stranger's event exists.
     *
     * @param  list<string>  $brandIds
     */
    public function window(string $eventId, array $brandIds): ResourceEventWindow
    {
        /** @var ResourceEventWindow */
        return ResourceEventWindow::withoutBrandScope()
            ->whereIn('brand_id', $brandIds)
            ->where('event_id', $eventId)
            ->firstOrFail();
    }

    /**
     * The tickets, names, category names and held counts the unplaced page
     * shows for its claims — a bounded number of queries, whatever the
     * number of claims.
     *
     * @param  Collection<int, ResourceClaim>  $claims
     * @param  list<string>  $brandIds
     * @return array{admissions: Collection<string, Collection<int, ResourceAdmission>>, names: array<string, array{name: string, email: string, username: string}>, typeNames: Collection<string, mixed>, held: Collection<string, mixed>}
     */
    public function unplacedFigures(Collection $claims, array $brandIds): array
    {
        $admissions = collect(ClaimAdmissions::forClaims($claims));

        $names = $this->directory->namesFor(
            array_values(array_unique(array_filter(array_merge(
                $claims->pluck('registrant_user_id')->all(),
                $admissions->flatten(1)->pluck('holder_user_id')->all(),
            )))),
            $brandIds,
        );

        $typeNames = ResourceType::withoutBrandScope()
            ->whereIn('id', $claims->pluck('resource_type_ids')->flatten()->unique()->all())
            ->pluck('name', 'id');

        $held = ResourceBooking::withoutBrandScope()
            ->whereIn('claim_id', $claims->pluck('id')->all())
            ->whereIn('state', BookingState::occupyingValues())
            ->selectRaw('claim_id, count(*) as held')
            ->groupBy('claim_id')
            ->pluck('held', 'claim_id');

        return ['admissions' => $admissions, 'names' => $names, 'typeNames' => $typeNames, 'held' => $held];
    }

    /**
     * The places the dialog may offer: eligible and free, plus the claim's
     * own current places (the pick path replaces all of a claim's bookings,
     * so the dialog must submit those too).
     *
     * @return array{places: list<array{id: string, ref: string, label: string, zone: ?string, category: string}>, current: list<array{placeId: string, ref: string, zone: ?string, category: string, admissionId: ?string}>}
     */
    public function claimOptions(ResourceClaim $claim): array
    {
        $free = $this->freePlacesFor($claim);

        $current = ResourceBooking::withoutBrandScope()
            ->where('claim_id', $claim->id)
            ->whereIn('state', BookingState::occupyingValues())
            ->get(['resource_id', 'admission_id']);

        $currentPlaces = BookableResource::withoutBrandScope()->withTrashed()
            ->whereIn('id', $current->pluck('resource_id')->all())
            ->get()
            ->keyBy('id');

        $shown = $free->concat($currentPlaces);
        [$zones, $typeNames] = $this->placeLookups($shown);

        return [
            'places' => array_values($free->map(fn (BookableResource $place): array => $this->placeOption($place, $zones, $typeNames))->all()),
            'current' => array_values($current->map(function (ResourceBooking $booking) use ($currentPlaces, $zones, $typeNames): array {
                $place = $currentPlaces->get($booking->resource_id);

                return [
                    'placeId' => $booking->resource_id,
                    'ref' => $place === null ? '' : (string) ($place->ref ?? $place->label),
                    'zone' => $place?->zone_id === null ? null : ($zones[$place->plan_id][$place->zone_id] ?? null),
                    'category' => $place === null ? '' : (string) ($typeNames[$place->resource_type_id] ?? ''),
                    'admissionId' => $booking->admission_id,
                ];
            })->all()),
        ];
    }

    /**
     * The places the card's "Umsetzen" may offer for one seat: eligible and
     * free for its claim, never the seat's own place (it is occupied by it) —
     * for a row ticket's seat, the places its row holds unbound.
     *
     * @return array{places: list<array{id: string, ref: string, label: string, zone: ?string, category: string}>}
     */
    public function bookingOptions(ResourceBooking $booking): array
    {
        $claim = ResourceClaim::withoutBrandScope()->find($booking->claim_id);

        if ($claim === null) {
            return ['places' => []];
        }

        $free = $claim->isRowClaim()
            ? $this->unboundRowPlacesOf($claim)
            : $this->freePlacesFor($claim);

        return ['places' => $this->placeOptions($free->reject(fn (BookableResource $place): bool => $place->id === $booking->resource_id)->values())];
    }

    /**
     * A row ticket's seat moves only onto a place its row holds unbound
     * (ADR-0090, design §7.2): those places, in the row's order.
     *
     * @return Collection<string, BookableResource>
     */
    private function unboundRowPlacesOf(ResourceClaim $claim): Collection
    {
        $unbound = ResourceBooking::withoutBrandScope()
            ->where('claim_id', $claim->id)
            ->whereNull('admission_id')
            ->whereIn('state', BookingState::occupyingValues())
            ->pluck('resource_id')
            ->all();

        return BookableResource::withoutBrandScope()
            ->where('brand_id', $claim->brand_id)
            ->whereIn('id', $unbound)
            ->orderBy('seat_row_position')
            ->get()
            ->keyBy('id');
    }

    /**
     * The target of a move, looked up inside the booking's brand: a place of
     * a stranger's plan reads as a refusal, not as a seat to move onto.
     */
    public function transferTarget(ResourceBooking $booking, string $placeId): ?BookableResource
    {
        /** @var BookableResource|null */
        return BookableResource::withoutBrandScope()
            ->where('brand_id', $booking->brand_id)
            ->whereKey($placeId)
            ->first();
    }

    /**
     * @return Collection<string, BookableResource>
     */
    private function freePlacesFor(ResourceClaim $claim): Collection
    {
        $eligible = $this->eligiblePlaces->forClaim($claim);

        $occupied = ResourceBooking::withoutBrandScope()
            ->whereIn('resource_id', $eligible->keys()->all())
            ->whereIn('state', BookingState::occupyingValues())
            ->pluck('resource_id')
            ->all();

        return $eligible->reject(fn (BookableResource $place): bool => in_array($place->id, $occupied, true));
    }

    /**
     * The zone labels per plan and the category names per type for the given
     * places — the preamble every place option needs.
     *
     * @param  Collection<array-key, BookableResource>  $places
     * @return array{0: array<string, array<string, string>>, 1: Collection<string, mixed>}
     */
    private function placeLookups(Collection $places): array
    {
        $zones = PlanZoneLabels::forPlans(array_values(array_unique(array_filter($places->pluck('plan_id')->all()))));
        $typeNames = ResourceType::withoutBrandScope()
            ->whereIn('id', $places->pluck('resource_type_id')->unique()->all())
            ->pluck('name', 'id');

        return [$zones, $typeNames];
    }

    /**
     * @param  Collection<array-key, BookableResource>  $places
     * @return list<array{id: string, ref: string, label: string, zone: ?string, category: string}>
     */
    private function placeOptions(Collection $places): array
    {
        [$zones, $typeNames] = $this->placeLookups($places);

        return array_values($places->map(fn (BookableResource $place): array => $this->placeOption($place, $zones, $typeNames))->all());
    }

    /**
     * @param  array<string, array<string, string>>  $zones
     * @param  Collection<string, mixed>  $typeNames
     * @return array{id: string, ref: string, label: string, zone: ?string, category: string}
     */
    private function placeOption(BookableResource $place, array $zones, Collection $typeNames): array
    {
        return [
            'id' => $place->id,
            'ref' => (string) ($place->ref ?? $place->label),
            'label' => $place->label,
            'zone' => $place->zone_id === null ? null : ($zones[$place->plan_id][$place->zone_id] ?? null),
            'category' => (string) ($typeNames[$place->resource_type_id] ?? ''),
        ];
    }
}
