<?php

declare(strict_types=1);

namespace Konventix\Resources\Support;

use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Resources\Data\MySeatplanData;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Models\Plan;
// Aliased: an unqualified "Resource" in a docblock generic collides with
// PHP's `resource` pseudo-type (see tests/Helpers.php).
use Konventix\Resources\Models\Resource as BookableResource;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Queries\MyEventSeatClaimsQuery;
use Konventix\Resources\Queries\MyEventSeatTicketsQuery;

/**
 * The signed-in viewer's own seats on one public plan (D-RES-07), for the
 * block's client fetch. Which places count is the picker's rule: the
 * occupying bookings of the claims this person is registrant of and of the
 * tickets they hold or manage (`MyEventSeatClaimsQuery`,
 * `MyEventSeatTicketsQuery`, both `Capability::Authenticated` with the row
 * rule in the builder) — a stranger's booking is never in the answer, and a
 * person with no ticket for the event gets an empty list and no link.
 *
 * **A row ticket (ADR-0090, D-RES-14).** The seats of a group's row are not all
 * "the viewer's seat": `placeIds` stays the places bound to a ticket of theirs
 * (an unpicked place of the row is the row's), and `rowPlaceIds` is the whole
 * row of the row ticket they bought or hold a ticket of, so the plan can outline
 * it. A stranger's row is never in the answer — it is found through the viewer's
 * own claims and tickets only.
 *
 * The link is the per-ticket picker of the first ticket they may seat, else
 * the registration-level picker of a claim the read model has no ticket for
 * (the same fallback `SPEC.md` names for that picker); none once the event is
 * closed (D-RES-15, ADR-0092), when nobody may seat anything any more.
 *
 * A viewer with a claim or ticket of the event is its attendee for #817: while
 * the event says so, the answer also carries the handle on every occupied
 * place (`PublicSeatplanReader::attendeeNames()`). Nobody else ever gets them,
 * and the early answer for a viewer without either reads no name. It lives in `Support`
 * for the reason {@see SeatPickerReader} does: it carries no capability of
 * its own, the two Queries it dispatches are the whole decision.
 */
final class MySeatplanReader
{
    public function __construct(
        private readonly ActionDispatcher $dispatcher,
        private readonly PublicSeatplanReader $plans,
    ) {}

    /**
     * Null for a plan that is unknown here or not published: the endpoint is
     * no way to ask which plans exist.
     */
    public function forPublishedPlan(string $eventId, string $planId): ?MySeatplanData
    {
        $plan = Plan::query()
            ->where('event_id', $eventId)
            ->whereNotNull('published_at')
            ->whereKey($planId)
            ->first();

        return $plan === null ? null : $this->forPlan($plan);
    }

    public function forPlan(Plan $plan): MySeatplanData
    {
        $claims = $this->dispatcher->query(MyEventSeatClaimsQuery::class, $plan->event_id)->get();
        $tickets = $this->dispatcher->query(MyEventSeatTicketsQuery::class, $plan->event_id)->get();

        if ($claims->isEmpty() && $tickets->isEmpty()) {
            return new MySeatplanData(placeIds: [], pickerUrl: null);
        }

        $claimIds = $claims->modelKeys();
        $ticketIds = $tickets->modelKeys();

        // The viewer's row tickets: the claims they are registrant of and the
        // claims of the registrations they hold or manage a ticket of.
        $registrationIds = $tickets->pluck('registration_id')->filter()->unique()->values()->all();
        $rowClaimIds = ResourceClaim::query()
            ->whereNotNull('row_seats_min')
            ->where(function (Builder $mine) use ($claimIds, $registrationIds): void {
                $mine->whereIn('id', $claimIds)->orWhereIn('registration_id', $registrationIds);
            })
            ->pluck('id')
            ->all();

        $booked = ResourceBooking::query()
            ->whereIn('state', BookingState::occupyingValues())
            ->where(function (Builder $mine) use ($claimIds, $ticketIds, $rowClaimIds): void {
                // A row ticket's claim is not "mine" place by place: only its
                // bound seats are, through the ticket.
                $mine->where(function (Builder $claim) use ($claimIds, $rowClaimIds): void {
                    $claim->whereIn('claim_id', $claimIds)->whereNotIn('claim_id', $rowClaimIds);
                })->orWhereIn('admission_id', $ticketIds);
            })
            ->pluck('resource_id')
            ->all();

        $rowBooked = $rowClaimIds === [] ? [] : ResourceBooking::query()
            ->whereIn('state', BookingState::occupyingValues())
            ->whereIn('claim_id', $rowClaimIds)
            ->pluck('resource_id')
            ->all();

        $placeIds = $this->placesOnPlan($plan, $booked);
        $rowPlaceIds = $this->placesOnPlan($plan, $rowBooked);

        $ticket = $tickets->first();
        $claim = $claims->first();

        // The address of a picker the viewer may use: a closed event has none
        // (D-RES-15, ADR-0092), so the block offers no "change my seat" link.
        $pickerUrl = match (true) {
            ClosedEventSeats::isClosed($plan->brand_id, $plan->event_id) => null,
            $ticket !== null => route('resources.admission-seat.show', ['admission' => $ticket->id], absolute: false),
            $claim !== null => route('resources.seating.pick', ['registration' => $claim->registration_id], absolute: false),
            default => null,
        };

        return new MySeatplanData(
            placeIds: $placeIds,
            pickerUrl: $pickerUrl,
            rowPlaceIds: $rowPlaceIds,
            attendeeNames: $this->plans->attendeeNames($plan->event_id, $plan->id) ?? [],
        );
    }

    /**
     * Only places of this plan: a seat on another floor is that block's.
     *
     * @param  array<array-key, mixed>  $resourceIds  resource ids, as the bookings carry them
     * @return list<string>
     */
    private function placesOnPlan(Plan $plan, array $resourceIds): array
    {
        if ($resourceIds === []) {
            return [];
        }

        return array_values(BookableResource::query()
            ->where('plan_id', $plan->id)
            ->whereIn('id', $resourceIds)
            ->pluck('id')
            ->map(strval(...))
            ->sort()
            ->all());
    }
}
