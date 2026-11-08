<?php

declare(strict_types=1);

namespace Konventix\Resources\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Platform\Analytics\AnalyticsGoals;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Resources\Actions\AssignPlaceToAdmission;
use Konventix\Resources\Data\PickPlacesData;
use Konventix\Resources\Queries\MyAdmissionSeatQuery;
use Konventix\Resources\Support\SeatPickerReader;

/**
 * The seat picker per ticket (#292 §6.4): the same `seating/Pick` page
 * `SeatPickController` renders for a registration, opened for one
 * admission — one place at most, chosen by the holder or the buyer who
 * manages the group. Translates HTTP to Data and the dispatcher and nothing
 * more.
 *
 * Ownership is the whole authorisation, for the reason `SeatPickController`
 * says: `MyAdmissionSeatQuery` (R12) has no row for anybody else, so
 * `firstOrFail()` answers 404 and a stranger learns nothing. `store()` takes
 * the picker's own `PickPlacesData` capped at one place; `destroy()` gives the
 * seat up.
 */
final class AdmissionSeatController
{
    public function show(Request $request, string $admission, ActionDispatcher $dispatcher, SeatPickerReader $reader): Response
    {
        $row = $dispatcher->query(MyAdmissionSeatQuery::class, $admission)->firstOrFail();
        $claim = $reader->claimOfAdmission($row);

        return Inertia::render('seating/Pick', $reader->pickerData($claim, $row, (string) $request->user()?->getAuthIdentifier())->toArray());
    }

    public function store(Request $request, string $admission, ActionDispatcher $dispatcher, SeatPickerReader $reader): RedirectResponse
    {
        $row = $dispatcher->query(MyAdmissionSeatQuery::class, $admission)->firstOrFail();
        $claim = $reader->claimOfAdmission($row);

        $data = PickPlacesData::validateAndCreate($request);

        $dispatcher->dispatch(
            AssignPlaceToAdmission::class,
            $claim,
            $row,
            $data->placeIds[0],
            AssignPlaceToAdmission::ACTOR_REGISTRANT,
            (string) $request->user()->getAuthIdentifier(),
        );

        // #90 (D-ANA-02): a saved seat is the funnel's "Seat chosen" (no-op where analytics is off).
        app(AnalyticsGoals::class)->flash(AnalyticsGoals::SEAT_CHOSEN);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Your seat is saved.')]);

        // Back onto the picker, not away from it (#317): the page stays
        // and refreshes, the new place marked `mine`, the old one free.
        return to_route('resources.admission-seat.show', ['admission' => $admission]);
    }

    public function destroy(Request $request, string $admission, ActionDispatcher $dispatcher, SeatPickerReader $reader): RedirectResponse
    {
        $row = $dispatcher->query(MyAdmissionSeatQuery::class, $admission)->firstOrFail();
        $claim = $reader->claimOfAdmission($row);

        $dispatcher->dispatch(
            AssignPlaceToAdmission::class,
            $claim,
            $row,
            null,
            AssignPlaceToAdmission::ACTOR_REGISTRANT,
            (string) $request->user()->getAuthIdentifier(),
        );

        Inertia::flash('toast', ['type' => 'success', 'message' => __('The seat was given up.')]);

        return to_route('admission.tickets.show', ['admission' => $admission]);
    }

    public function availability(string $admission, ActionDispatcher $dispatcher, SeatPickerReader $reader): JsonResponse
    {
        $row = $dispatcher->query(MyAdmissionSeatQuery::class, $admission)->firstOrFail();

        return response()->json($reader->availability($reader->claimOfAdmission($row), $row));
    }
}
