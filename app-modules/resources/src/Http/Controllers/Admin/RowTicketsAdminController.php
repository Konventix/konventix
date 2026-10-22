<?php

declare(strict_types=1);

namespace Konventix\Resources\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Resources\Actions\MoveRowClaim;
use Konventix\Resources\Actions\PlaceClaimForOperator;
use Konventix\Resources\Actions\SwapRowSeats;
use Konventix\Resources\Data\MoveRowData;
use Konventix\Resources\Data\SwapRowSeatsData;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Queries\SeatClaimsAdminQuery;
use Konventix\Resources\Support\RowTicketsReader;

/**
 * The organiser's hand on a row ticket (ADR-0090, design §7.4, D-RES-12):
 * the rows it may move to (the move dialog's JSON), the move of the whole row
 * (`MoveRowClaim`, picks mapped by position) and the swap of two holders'
 * seats (`SwapRowSeats`). The claim is found through `SeatClaimsAdminQuery`
 * (`view-resources`, console scope: a stranger's claim is a 404); every write
 * is dispatched (ADR-0015) and needs `book-on-behalf`. The Row tickets tab
 * itself is part of the seat assignment page (`SeatAssignmentAdminController`).
 */
#[ConsoleSelectionClass(SelectionClass::EventAddressed)]
final class RowTicketsAdminController
{
    /**
     * Completely empty rows the claim fits by its people, the same answer the
     * move will re-check under the row's lock. Reading them takes
     * `book-on-behalf`, like moving.
     */
    public function targets(string $claim, ActionDispatcher $dispatcher, ConsoleScope $scope, RowTicketsReader $reader): JsonResponse
    {
        $model = $this->findClaim($dispatcher, $scope, $claim);

        // The capability to seat on somebody's behalf, on this claim's brand —
        // the placement dialog's own check (`SeatAssignmentAdminController::options()`).
        abort_unless($dispatcher->can(PlaceClaimForOperator::class, $model), 403);

        return response()->json(['rows' => $reader->targets($model, MoveRowClaim::ACTOR_OPERATOR)]);
    }

    public function move(Request $request, string $claim, ActionDispatcher $dispatcher, ConsoleScope $scope, RowTicketsReader $reader): RedirectResponse
    {
        $model = $this->findClaim($dispatcher, $scope, $claim);
        $data = MoveRowData::validateAndCreate($request->all());

        $target = $reader->targetRow($model, $data->seatRowId)
            ?? throw ValidationException::withMessages(['seatRowId' => __('This row does not exist any more.')]);

        $outcome = $dispatcher->dispatch(MoveRowClaim::class, $model, $target, MoveRowClaim::ACTOR_OPERATOR, (string) $request->user()->getKey());

        Inertia::flash('toast', ['type' => 'success', 'message' => $outcome->unpickedAdmissionIds === []
            ? __('Row ticket moved to :row.', ['row' => $outcome->seatRowLabel])
            : trans_choice('{1} Row ticket moved to :row. :count holder lost their seat and was told.|[2,*] Row ticket moved to :row. :count holders lost their seat and were told.', count($outcome->unpickedAdmissionIds), ['row' => $outcome->seatRowLabel]),
        ]);

        return back();
    }

    public function swap(Request $request, string $claim, ActionDispatcher $dispatcher, ConsoleScope $scope): RedirectResponse
    {
        $model = $this->findClaim($dispatcher, $scope, $claim);
        $data = SwapRowSeatsData::validateAndCreate($request->all());

        $dispatcher->dispatch(SwapRowSeats::class, $model, $data->firstAdmissionId, $data->secondAdmissionId, (string) $request->user()->getKey());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Seats swapped.')]);

        return back();
    }

    /** 404 for a claim outside the console scope; 403 without `view-resources`. */
    private function findClaim(ActionDispatcher $dispatcher, ConsoleScope $scope, string $claim): ResourceClaim
    {
        /** @var ResourceClaim */
        return $dispatcher->query(SeatClaimsAdminQuery::class, $scope->brandIds())->findOrFail($claim);
    }
}
