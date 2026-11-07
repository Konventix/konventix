<?php

declare(strict_types=1);

namespace Konventix\Resources\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Platform\Http\Concerns\ResolvesApiActor;
use Konventix\Resources\Actions\MoveRowClaim;
use Konventix\Resources\Actions\PlaceClaimForOperator;
use Konventix\Resources\Actions\ReleaseSeatForOperator;
use Konventix\Resources\Actions\SetRowGroupName;
use Konventix\Resources\Actions\SwapRowSeats;
use Konventix\Resources\Actions\TransferResourceBooking;
use Konventix\Resources\Data\MoveRowData;
use Konventix\Resources\Data\OperatorPlacementData;
use Konventix\Resources\Data\RowGroupNameData;
use Konventix\Resources\Data\SeatClaimStateData;
use Konventix\Resources\Data\SwapRowSeatsData;
use Konventix\Resources\Data\TransferSeatData;
use Konventix\Resources\Http\Controllers\Api\Concerns\ResolvesSeatingRows;
use Konventix\Resources\Support\RowTicketsReader;
use Konventix\Resources\Support\SeatAssignmentReader;

/**
 * An organiser's hand on the seats, through the token API (#739): the console's
 * placement, group name, row move, swap, transfer and release
 * (`Admin\SeatAssignmentAdminController`, `RowTicketsAdminController`,
 * `RowGroupNameAdminController`) over the same Actions. A controller here only
 * finds the row through the console's finder Query and dispatches; the picker
 * and seat rules (eligibility, row tickets, holds, the exclusion constraint)
 * are the Actions', so a refusal is the console's refusal as a 422 on the same
 * field. Every call needs `book-on-behalf` (a release `release-bookings`).
 *
 * The organiser's tools work on a closed event too, as in the console: that is
 * how one is corrected (D-RES-15, ADR-0092). A token has no user id: the audit
 * entry names the token, and the move mails the holders exactly as the console's
 * move does.
 */
final class SeatWriteApiController
{
    use ResolvesApiActor;
    use ResolvesSeatingRows;

    #[Endpoint(summary: 'Put a seat claim on places, ticket by ticket, replacing what it holds', errors: ['validation_failed'], request: OperatorPlacementData::class)]
    #[Returns(data: SeatClaimStateData::class)]
    public function place(Request $request, string $claim, ActionDispatcher $dispatcher): JsonResponse
    {
        $model = $this->claim($dispatcher, $request, $claim);
        $data = OperatorPlacementData::validateAndCreate($request->all());

        $dispatcher->dispatch(PlaceClaimForOperator::class, $model, $data, $this->actorUserId());

        return response()->json(['data' => SeatClaimStateData::ofClaim($model)->toArray()]);
    }

    #[Endpoint(summary: 'Set or clear the group name of a row ticket', errors: ['validation_failed'], request: RowGroupNameData::class)]
    #[Returns(data: SeatClaimStateData::class)]
    public function groupName(Request $request, string $claim, ActionDispatcher $dispatcher): JsonResponse
    {
        $model = $this->claim($dispatcher, $request, $claim);
        $data = RowGroupNameData::validateAndCreate($request->all());

        $dispatcher->dispatch(SetRowGroupName::class, $model, $data->groupName, SetRowGroupName::ACTOR_OPERATOR, $this->actorUserId());

        return response()->json(['data' => SeatClaimStateData::ofClaim($model)->toArray()]);
    }

    #[Endpoint(summary: 'Move a whole row ticket to an empty row', errors: ['validation_failed'], request: MoveRowData::class)]
    #[Returns(data: SeatClaimStateData::class)]
    public function move(Request $request, string $claim, ActionDispatcher $dispatcher, RowTicketsReader $reader): JsonResponse
    {
        $model = $this->claim($dispatcher, $request, $claim);
        $data = MoveRowData::validateAndCreate($request->all());

        $target = $reader->targetRow($model, $data->seatRowId)
            ?? throw ValidationException::withMessages(['seatRowId' => __('This row does not exist any more.')]);

        $outcome = $dispatcher->dispatch(MoveRowClaim::class, $model, $target, MoveRowClaim::ACTOR_OPERATOR, $this->actorUserId());

        return response()->json(['data' => SeatClaimStateData::ofClaim($model, $outcome->unpickedAdmissionIds)->toArray()]);
    }

    #[Endpoint(summary: 'Swap the seats of two ticket holders of one row ticket', errors: ['validation_failed'], request: SwapRowSeatsData::class)]
    #[Returns(data: SeatClaimStateData::class)]
    public function swap(Request $request, string $claim, ActionDispatcher $dispatcher): JsonResponse
    {
        $model = $this->claim($dispatcher, $request, $claim);
        $data = SwapRowSeatsData::validateAndCreate($request->all());

        $dispatcher->dispatch(SwapRowSeats::class, $model, $data->firstAdmissionId, $data->secondAdmissionId, $this->actorUserId());

        return response()->json(['data' => SeatClaimStateData::ofClaim($model)->toArray()]);
    }

    #[Endpoint(summary: 'Move one booked seat to another place', errors: ['validation_failed'], request: TransferSeatData::class)]
    #[Returns(data: SeatClaimStateData::class)]
    public function transfer(Request $request, string $booking, ActionDispatcher $dispatcher, SeatAssignmentReader $reader): JsonResponse
    {
        $model = $this->booking($dispatcher, $request, $booking);
        $data = TransferSeatData::validateAndCreate($request->all());

        // The target is looked up inside the booking's brand: a place of another brand's plan is a refusal, not a seat to move onto.
        $target = $reader->transferTarget($model, $data->placeId)
            ?? throw ValidationException::withMessages(['placeId' => __('The chosen place does not exist.')]);

        $dispatcher->dispatch(TransferResourceBooking::class, $model, $target, $this->actorUserId());

        return response()->json(['data' => SeatClaimStateData::ofClaim((string) $model->claim_id)->toArray()]);
    }

    #[Endpoint(summary: 'Give one booked seat back: the place is free again', errors: ['validation_failed'])]
    #[Returns(data: SeatClaimStateData::class)]
    public function release(Request $request, string $booking, ActionDispatcher $dispatcher): JsonResponse
    {
        $model = $this->booking($dispatcher, $request, $booking);
        $claimId = (string) $model->claim_id;

        $dispatcher->dispatch(ReleaseSeatForOperator::class, $model, $this->actorUserId());

        return response()->json(['data' => SeatClaimStateData::ofClaim($claimId)->toArray()]);
    }
}
