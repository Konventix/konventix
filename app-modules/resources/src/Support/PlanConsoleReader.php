<?php

declare(strict_types=1);

namespace Konventix\Resources\Support;

use Illuminate\Support\Collection;
use Konventix\Platform\Users\UserDirectory;
use Konventix\Resources\Data\CategoryData;
use Konventix\Resources\Data\PlanOccupancyData;
use Konventix\Resources\Data\PlanOccupancyPlaceData;
use Konventix\Resources\Data\PlanOccupancySeatRowData;
use Konventix\Resources\Data\PlanVenueOptionData;
use Konventix\Resources\Data\SeatRowStateData;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Enums\PlaceState;
use Konventix\Resources\Enums\SeatRowState;
use Konventix\Resources\Models\Plan;
// Aliased: an unqualified "Resource" in a docblock generic collides with
// PHP's `resource` pseudo-type and pint's docblock fixer silently lowercases
// it (the same trap fixed in AssignPlacesToRegistration.php).
use Konventix\Resources\Models\Resource as BookableResource;
use Konventix\Resources\Models\ResourceAdmission;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Models\ResourceEventVenue;
use Konventix\Resources\Models\ResourceEventWindow;
use Konventix\Resources\Models\ResourceType;
use Konventix\Resources\Models\SeatRow;
use Konventix\Resources\Plans\RowBookings;

/**
 * The reads that hang off a plan the console already proved (R17/R18: the
 * pattern of `SeatPickerReader`). The controller found the plan through
 * `PlansAdminQuery` — capability checked, console scope applied — and hands
 * it, or the console's brand ids, to this class for the page furniture: the
 * list's event names and place counts, the event and venue options, the
 * editor's categories, who holds what, one place of the plan and its orga
 * reservation. No capability of its own, and no plan of its own: everything
 * is bounded by the row it was given. Runs on the admin host, so every
 * query escapes `BrandScope` explicitly (ADR-0029).
 */
final class PlanConsoleReader
{
    public function __construct(
        private readonly UserDirectory $directory,
        private readonly SeatCompetitionReader $competitions,
        private readonly RowBookings $rowBookings,
    ) {}

    /**
     * The event names and place counts the list shows. A grouped count, not
     * `withCount()`: the latter re-applies BrandScope on the counted model and
     * reads zero on this host. Soft-deleted places are excluded by the
     * model's own scope.
     *
     * @param  Collection<int, Plan>  $plans
     * @param  list<string>  $brandIds
     * @return array{eventNames: Collection<string, mixed>, placeCounts: Collection<string, mixed>}
     */
    public function listFigures(Collection $plans, array $brandIds): array
    {
        $eventNames = ResourceEventWindow::withoutBrandScope()
            ->whereIn('brand_id', $brandIds)
            ->whereIn('event_id', $plans->pluck('event_id')->unique()->all())
            ->pluck('name', 'event_id');

        $placeCounts = BookableResource::withoutBrandScope()
            ->selectRaw('plan_id, count(*) as aggregate')
            ->whereIn('plan_id', $plans->pluck('id'))
            ->groupBy('plan_id')
            ->pluck('aggregate', 'plan_id');

        return ['eventNames' => $eventNames, 'placeCounts' => $placeCounts];
    }

    /**
     * Every event the console's brands know, with its venues.
     *
     * @param  list<string>  $brandIds
     * @return list<array{id: string, name: string, brandId: string, venues: list<PlanVenueOptionData>}>
     */
    public function eventOptions(array $brandIds): array
    {
        $venues = ResourceEventVenue::withoutBrandScope()
            ->whereIn('brand_id', $brandIds)
            ->orderByDesc('is_primary')
            ->orderBy('name')
            ->get()
            ->groupBy(fn (ResourceEventVenue $venue): string => $venue->brand_id.'|'.$venue->event_id);

        return array_values(ResourceEventWindow::withoutBrandScope()
            ->whereIn('brand_id', $brandIds)
            ->orderBy('name')
            ->get()
            ->map(fn (ResourceEventWindow $window): array => [
                'id' => $window->event_id,
                'name' => (string) ($window->name ?? $window->event_id),
                'brandId' => $window->brand_id,
                'venues' => array_values(($venues[$window->brand_id.'|'.$window->event_id] ?? collect())
                    ->map(fn (ResourceEventVenue $venue): PlanVenueOptionData => $this->venueOption($venue))
                    ->all()),
            ])
            ->all());
    }

    /**
     * @return list<PlanVenueOptionData>
     */
    public function venueOptions(Plan $plan): array
    {
        return array_values(ResourceEventVenue::forEvent($plan->brand_id, $plan->event_id)
            ->get()
            ->map(fn (ResourceEventVenue $venue): PlanVenueOptionData => $this->venueOption($venue))
            ->all());
    }

    /**
     * The categories a place of this plan may carry: the plan's event and
     * brand only, in the operator's sort order.
     *
     * @return list<CategoryData>
     */
    public function categories(Plan $plan): array
    {
        return array_values(ResourceType::withoutBrandScope()
            ->where('brand_id', $plan->brand_id)
            ->where('event_id', $plan->event_id)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get()
            ->map(fn (ResourceType $type): CategoryData => new CategoryData(
                id: $type->getKey(),
                name: $type->name,
                token: $type->token,
                symbol: $type->symbol,
                description: $type->description,
                mode: $type->mode,
            ))
            ->all());
    }

    /**
     * Who holds what, per place (design §8.2 `PlanOccupancyData`): shared by
     * the `occupancy` action and the editor's initial props, so the two never
     * compute it differently. `$mayOpenRegistrations` is the viewer's
     * `registration.view-registrations`, decided by the controller.
     *
     * `$withCompetitionEntries` (F3d, D-RES-05) adds each occupant's teams and
     * competition status from Resources' own read models — the plan view's
     * overlays, so only its `view-resources` path passes true; the editor
     * keeps the plain occupancy. The person looked up is the one the name is
     * (the ticket's holder, else the registrant), so the name, the team and
     * the status on a seat always speak of the same person.
     *
     * **A row ticket's places (ADR-0090, D-RES-14)** carry `seatRow`: the row,
     * the buyer's group name (always, whatever the public switch says) and
     * whether the seat is picked. Only the holder of the ticket a seat is bound
     * to is its occupant; an unpicked seat belongs to the row, so it names
     * nobody — the buyer bought the row, not that seat. `$mayEditGroupNames`
     * (`book-on-behalf`) only decides whether the details offer the organiser's
     * edit of the name.
     */
    public function occupancy(Plan $plan, bool $mayOpenRegistrations, bool $withCompetitionEntries = false, bool $mayEditGroupNames = false): PlanOccupancyData
    {
        $places = BookableResource::withoutBrandScope()
            ->where('plan_id', $plan->getKey())
            ->get(['id', 'blocked', 'seat_row_id']);

        $occupying = ResourceBooking::withoutBrandScope()
            ->whereIn('resource_id', $places->pluck('id'))
            ->whereIn('state', BookingState::occupyingValues())
            ->get()
            ->keyBy('resource_id');

        // Occupant names: three batched reads in total, never one per place.
        // A ticket-bound booking names the ticket's holder, else the claim's
        // registrant; ids the directory cannot reach stay null (the UI falls
        // back to the registration id).
        $claims = ResourceClaim::withoutBrandScope()
            ->whereIn('id', $occupying->pluck('claim_id')->filter()->unique()->all())
            ->get(['id', 'registrant_user_id', 'seat_row_id', 'row_seats_min', 'group_name'])
            ->keyBy('id');
        $admissions = ResourceAdmission::withoutBrandScope()
            ->whereIn('id', $occupying->pluck('admission_id')->filter()->unique()->all())
            ->pluck('holder_user_id', 'id');
        // A row ticket's seat belongs to the person who picked it — the
        // holder of the bound ticket — and to nobody while it is unpicked: the
        // claim's registrant bought the row, not this seat (ADR-0090).
        $userIdFor = static function (ResourceBooking $booking) use ($admissions, $claims): ?string {
            $claim = $booking->claim_id === null ? null : $claims->get($booking->claim_id);

            return ($booking->admission_id === null ? null : $admissions->get($booking->admission_id))
                ?? ($claim === null || $claim->row_seats_min !== null ? null : $claim->registrant_user_id);
        };
        $rowLabels = SeatRow::withoutBrandScope()
            ->withTrashed()
            ->whereIn('id', array_values(array_unique(array_filter(array_merge(
                $claims->pluck('seat_row_id')->all(),
                $places->pluck('seat_row_id')->all(),
            )))))
            ->pluck('label', 'id');
        // Once per booking: the batch lookup below and `holderName` share it.
        $userIds = $occupying->map($userIdFor);
        $occupantIds = array_values(array_unique(array_filter($userIds->all())));
        $names = $this->directory->namesFor($occupantIds, [$plan->brand_id]);
        $entries = $withCompetitionEntries
            ? $this->competitions->entriesFor($plan->brand_id, $plan->event_id, $occupantIds)
            : [];

        /** @var array<string, PlanOccupancyPlaceData> $result */
        $result = [];

        foreach ($places as $place) {
            /** @var ResourceBooking|null $booking */
            $booking = $occupying->get($place->getKey());
            $occupantId = $booking === null ? null : $userIds->get($place->getKey());
            $claim = $booking?->claim_id === null ? null : $claims->get($booking->claim_id);
            $seatRowId = $claim === null || $claim->row_seats_min === null ? null : ($claim->seat_row_id ?? $place->seat_row_id);

            $result[(string) $place->getKey()] = new PlanOccupancyPlaceData(
                state: match (true) {
                    $place->blocked => PlaceState::Unavailable,
                    $booking === null => PlaceState::Free,
                    $booking->state === BookingState::Held => PlaceState::Held,
                    default => PlaceState::Booked,
                },
                holderType: $booking?->holder_type,
                registrationId: $booking?->registration_id,
                bookingId: $booking === null ? null : (string) $booking->getKey(),
                holderName: $occupantId === null ? null : ($names[$occupantId]['name'] ?? null),
                holderUsername: $occupantId === null ? null : ($names[$occupantId]['username'] ?? null),
                registrationUrl: $booking?->registration_id === null || ! $mayOpenRegistrations ? null : route('admin.registrations.show', $booking->registration_id),
                competitionEntries: $occupantId === null ? [] : ($entries[$occupantId] ?? []),
                seatRow: $seatRowId === null || $claim === null ? null : new PlanOccupancySeatRowData(
                    id: $seatRowId,
                    label: (string) ($rowLabels->get($seatRowId) ?? ''),
                    groupName: $claim->group_name,
                    claimId: $claim->id,
                    picked: $booking->admission_id !== null,
                    canEditGroupName: $mayEditGroupNames,
                ),
            );
        }

        return new PlanOccupancyData(places: $result);
    }

    /**
     * Which rows of the plan a row claim holds and by whom (ADR-0090): the
     * editor's row states, keyed by row id. A row no claim holds is absent
     * (the editor reads that as empty). The state is `held` while any of the
     * claim's bookings is on its clock, `booked` otherwise; the holder is the
     * claim's registrant, named by the directory and linked to the
     * registration when the viewer may open them. Three batched reads, never
     * one per row.
     *
     * @return array<string, SeatRowStateData>
     */
    public function rowStates(Plan $plan, bool $mayOpenRegistrations): array
    {
        $held = $this->rowBookings->heldRows($plan);

        if ($held === []) {
            return [];
        }

        $claimIds = array_merge(...array_values($held));

        /** @var Collection<string, ResourceClaim> $claims */
        $claims = ResourceClaim::withoutBrandScope()->whereIn('id', $claimIds)->get()->keyBy('id');
        $onClock = ResourceBooking::withoutBrandScope()
            ->whereIn('claim_id', $claimIds)
            ->where('state', BookingState::Held->value)
            ->pluck('claim_id')
            ->flip();
        $names = $this->directory->namesFor(
            array_values(array_unique(array_filter($claims->pluck('registrant_user_id')->all()))),
            [$plan->brand_id],
        );

        $states = [];

        foreach ($held as $rowId => $rowClaimIds) {
            // One claim holds a row; if a bug ever left two, the oldest speaks.
            $claim = $claims->get($rowClaimIds[0]);

            if ($claim === null) {
                continue;
            }

            $states[$rowId] = new SeatRowStateData(
                state: $onClock->has($claim->id) ? SeatRowState::Held : SeatRowState::Booked,
                claimId: $claim->id,
                registrationId: $claim->registration_id,
                holderName: $claim->registrant_user_id === null ? null : ($names[$claim->registrant_user_id]['name'] ?? null),
                holderUsername: $claim->registrant_user_id === null ? null : ($names[$claim->registrant_user_id]['username'] ?? null),
                registrationUrl: $mayOpenRegistrations ? route('admin.registrations.show', $claim->registration_id) : null,
                groupName: $claim->group_name,
            );
        }

        return $states;
    }

    /**
     * A place of *this* plan — the plan id in the URL is not decoration: a
     * place id from another plan or brand 404s rather than being acted on.
     */
    public function place(Plan $plan, string $placeId): BookableResource
    {
        /** @var BookableResource */
        return BookableResource::withoutBrandScope()
            ->where('plan_id', $plan->getKey())
            ->findOrFail($placeId);
    }

    /**
     * The orga reservation currently occupying a place, if any.
     */
    public function operatorReservation(BookableResource $place): ?ResourceBooking
    {
        return ResourceBooking::withoutBrandScope()
            ->where('resource_id', $place->getKey())
            ->where('holder_type', ResourceBooking::HOLDER_OPERATOR)
            ->whereIn('state', BookingState::occupyingValues())
            ->first();
    }

    private function venueOption(ResourceEventVenue $venue): PlanVenueOptionData
    {
        return new PlanVenueOptionData(
            id: $venue->venue_id,
            name: $venue->city !== null && $venue->city !== '' ? "{$venue->name}, {$venue->city}" : $venue->name,
            isPrimary: $venue->is_primary,
        );
    }
}
