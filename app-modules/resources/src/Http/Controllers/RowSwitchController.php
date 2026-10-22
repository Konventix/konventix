<?php

declare(strict_types=1);

namespace Konventix\Resources\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Resources\Actions\MoveRowClaim;
use Konventix\Resources\Data\MoveRowData;
use Konventix\Resources\Queries\MySeatClaimQuery;
use Konventix\Resources\Support\RowTicketsReader;

/**
 * The buyer's "Change row" (ADR-0090 point 6, design §7.4, D-RES-10): the
 * post behind `seating/RowSwitch`, which `SeatPickController::show()` renders
 * for a row ticket. Translates HTTP to Data and the dispatcher and nothing
 * more; `MoveRowClaim` decides.
 *
 * Ownership before validation, as the picker does: `MySeatClaimQuery` has no
 * row for anybody but the registrant, so a stranger gets a 404. The target is
 * looked up inside the claim's event; another event's row reads as the same
 * refusal as a row that does not exist.
 */
final class RowSwitchController
{
    public function store(Request $request, string $registration, ActionDispatcher $dispatcher, RowTicketsReader $reader): RedirectResponse
    {
        $claim = $dispatcher->query(MySeatClaimQuery::class, $registration)->firstOrFail();
        $data = MoveRowData::validateAndCreate($request->all());

        $target = $reader->targetRow($claim, $data->seatRowId)
            ?? throw ValidationException::withMessages(['seatRowId' => __('This row does not exist any more.')]);

        $outcome = $dispatcher->dispatch(
            MoveRowClaim::class,
            $claim,
            $target,
            MoveRowClaim::ACTOR_REGISTRANT,
            (string) $request->user()->getAuthIdentifier(),
        );

        Inertia::flash('toast', ['type' => 'success', 'message' => $outcome->unpickedAdmissionIds === []
            ? __('Your row ticket now has :row.', ['row' => $outcome->seatRowLabel])
            : trans_choice('{1} Your row ticket now has :row. :count holder must choose their seat again; we told them.|[2,*] Your row ticket now has :row. :count holders must choose their seat again; we told them.', count($outcome->unpickedAdmissionIds), ['row' => $outcome->seatRowLabel]),
        ]);

        return to_route('resources.seating.pick', ['registration' => $registration]);
    }
}
