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
 * The link is the per-ticket picker of the first ticket they may seat, else
 * the registration-level picker of a claim the read model has no ticket for
 * (the same fallback `SPEC.md` names for that picker). It lives in `Support`
 * for the reason {@see SeatPickerReader} does: it carries no capability of
 * its own, the two Queries it dispatches are the whole decision.
 */
final class MySeatplanReader
{
    public function __construct(private readonly ActionDispatcher $dispatcher) {}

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

        $booked = ResourceBooking::query()
            ->whereIn('state', BookingState::occupyingValues())
            ->where(function (Builder $mine) use ($claimIds, $ticketIds): void {
                $mine->whereIn('claim_id', $claimIds)->orWhereIn('admission_id', $ticketIds);
            })
            ->pluck('resource_id')
            ->all();

        // Only places of this plan: a seat on another floor is that block's.
        $onPlan = $booked === [] ? [] : BookableResource::query()
            ->where('plan_id', $plan->id)
            ->whereIn('id', $booked)
            ->pluck('id')
            ->map(strval(...))
            ->sort()
            ->all();
        $placeIds = array_values($onPlan);

        $ticket = $tickets->first();
        $claim = $claims->first();

        $pickerUrl = match (true) {
            $ticket !== null => route('resources.admission-seat.show', ['admission' => $ticket->id], absolute: false),
            $claim !== null => route('resources.seating.pick', ['registration' => $claim->registration_id], absolute: false),
            default => null,
        };

        return new MySeatplanData(placeIds: $placeIds, pickerUrl: $pickerUrl);
    }
}
