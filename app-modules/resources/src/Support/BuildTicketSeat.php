<?php

declare(strict_types=1);

namespace Konventix\Resources\Support;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Exceptions\MissingActor;
use Konventix\Resources\Data\TicketSeatActionData;
use Konventix\Resources\Enums\BookingState;
// Aliased: an unqualified "Resource" in a docblock generic collides with
// PHP's `resource` pseudo-type and pint's docblock fixer silently lowercases
// it (the same trap fixed in tests/Helpers.php).
use Konventix\Resources\Models\Resource as BookableResource;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Models\ResourceEventWindow;
use Konventix\Resources\Queries\MyAdmissionSeatQuery;
use Konventix\Resources\Queries\MyCrewTicketSeatQuery;

/**
 * The seat action on the ticket page (slot `admission.ticket.show`, #292
 * §6.4): the way into the per-ticket picker, offered only when the signed-in
 * person may act on the ticket's claim — `MyAdmissionSeatQuery` is the whole
 * decision, and `null` means the slot renders nothing (also with nobody signed
 * in). Reads nothing of Admission's tables: the admission comes from this
 * module's own read model.
 *
 * A crew ticket has no claim of its own: `MyCrewTicketSeatQuery` finds the
 * crew member's registration-level seat claim (#803 follow-up) and the button
 * leads into that registration's picker, the one a crew seat is picked in.
 *
 * On a closed event (D-RES-15, ADR-0092) the slot still shows the place but
 * `eventClosed` takes its buttons away; the "category full" hint is not needed
 * either, since nobody can choose any more.
 */
final class BuildTicketSeat
{
    public function __construct(
        private readonly ActionDispatcher $dispatcher,
        private readonly SeatPickerReader $reader,
        private readonly HasFreePlaceForClaim $freePlace,
    ) {}

    public function handle(string $admissionId): ?TicketSeatActionData
    {
        try {
            $admission = $this->dispatcher->query(MyAdmissionSeatQuery::class, $admissionId)->first();

            if ($admission === null) {
                return $this->crewSeat($admissionId);
            }

            $claim = $this->reader->claimOfAdmission($admission);
        } catch (MissingActor|ModelNotFoundException) {
            return null;
        }

        $placeId = ResourceBooking::query()
            ->where('claim_id', $claim->getKey())
            ->where('admission_id', $admission->id)
            ->whereIn('state', BookingState::occupyingValues())
            ->value('resource_id');

        /** @var BookableResource|null $place */
        $place = $placeId === null ? null : BookableResource::query()->whereKey($placeId)->first();
        $closed = ResourceEventWindow::forEvent($claim->brand_id, $claim->event_id)?->isClosed() ?? false;

        return new TicketSeatActionData(
            admissionId: $admission->id,
            placeLabel: $place === null ? null : ($place->ref ?? $place->label),
            seatingMode: $claim->seating_mode->value,
            noFreePlaces: ! $closed && $placeId === null && ! $this->freePlace->handle($claim),
            eventClosed: $closed,
        );
    }

    private function crewSeat(string $admissionId): ?TicketSeatActionData
    {
        /** @var ResourceClaim|null $claim */
        $claim = $this->dispatcher->query(MyCrewTicketSeatQuery::class, $admissionId)->first();

        if ($claim === null) {
            return null;
        }

        $placeId = ResourceBooking::query()
            ->where('claim_id', $claim->getKey())
            ->whereIn('state', BookingState::occupyingValues())
            ->orderBy('created_at')
            ->value('resource_id');

        /** @var BookableResource|null $place */
        $place = $placeId === null ? null : BookableResource::query()->whereKey($placeId)->first();
        $closed = ResourceEventWindow::forEvent($claim->brand_id, $claim->event_id)?->isClosed() ?? false;

        return new TicketSeatActionData(
            admissionId: $admissionId,
            placeLabel: $place === null ? null : ($place->ref ?? $place->label),
            seatingMode: $claim->seating_mode->value,
            noFreePlaces: ! $closed && $placeId === null && ! $this->freePlace->handle($claim),
            eventClosed: $closed,
            pickUrl: route('resources.seating.pick', ['registration' => $claim->registration_id], absolute: false),
        );
    }
}
