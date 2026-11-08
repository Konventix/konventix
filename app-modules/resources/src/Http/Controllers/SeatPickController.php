<?php

declare(strict_types=1);

namespace Konventix\Resources\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Platform\Analytics\AnalyticsGoals;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Resources\Actions\AssignPlacesToRegistration;
use Konventix\Resources\Data\PickPlacesData;
use Konventix\Resources\Enums\SeatingMode;
use Konventix\Resources\Queries\MySeatClaimQuery;
use Konventix\Resources\Support\SeatPickerReader;

/**
 * The seat picker (design §7.4): the page a confirmed registrant opens from
 * "Meine Registrierung" to choose their places, and the post that saves the
 * choice. Translates HTTP to Data and the dispatcher and nothing more.
 *
 * The picker needs no capability (design §9.1): ownership of the claim is the
 * whole authorisation, and `MySeatClaimQuery` — an own-row Query, ADR-0015
 * R12 — has no row for anybody else, so `firstOrFail()` answers 404 and a
 * stranger learns nothing about whether the registration exists.
 *
 * Every category of the event is sent, not only the claim's: all places
 * render and the ineligible ones say why (design §7.4). Only published
 * plans are sent; availability still names places on unpublished plans as
 * `unavailable` so the map and the plan list cannot disagree. The reads
 * live in `SeatPickerReader`.
 *
 * No `noFreePlaces` flag on `SeatPickerData` (2026-09-10 review fix): the
 * page already polls `availability` every 15 s, so `Pick.vue` derives
 * "nothing free" from that live map itself rather than from a boolean
 * this method could only compute once, at the moment of the request.
 *
 * `claim.seatingMode` decides whether the picker itself renders at all
 * (item 1 of the 2026-09-10 fix wave, #278): an `assign` claim is placed
 * by the organiser, never by the registrant, so `Pick.vue` shows the same
 * explanatory state `SeatSummarySlot.vue` shows and never the picker. This
 * method still renders the page for an `assign` claim — the explanatory
 * state is a page, not a 404 — and `store()` refuses a pick against one
 * regardless of what the client sent, since the mode already travelled in
 * `claim.seatingMode` and a bypassed frontend could post anyway.
 */
final class SeatPickController
{
    /**
     * A row ticket's registration (ADR-0090, design §7.4) gets "Change row"
     * instead: its holders pick per ticket, and the registration-level pick
     * refuses a row (`AssignPlacesToRegistration`).
     */
    public function show(string $registration, ActionDispatcher $dispatcher, SeatPickerReader $reader): Response
    {
        $claim = $dispatcher->query(MySeatClaimQuery::class, $registration)->firstOrFail();

        if ($claim->isRowClaim()) {
            return Inertia::render('seating/RowSwitch', $reader->rowSwitchData($claim)->toArray());
        }

        return Inertia::render('seating/Pick', $reader->pickerData($claim)->toArray());
    }

    /**
     * Ownership before validation, on purpose: a stranger posting garbage
     * gets the same 404 as a stranger reading, not a 422 that confirms the
     * address. The Action throws `ValidationException` on `placeIds` for a
     * refused place, and Inertia carries that back to the form.
     */
    public function store(Request $request, string $registration, ActionDispatcher $dispatcher): RedirectResponse
    {
        $claim = $dispatcher->query(MySeatClaimQuery::class, $registration)->firstOrFail();

        if ($claim->seating_mode === SeatingMode::Assign) {
            throw ValidationException::withMessages([
                'placeIds' => __('Your seat will be assigned by the organiser.'),
            ]);
        }

        $data = PickPlacesData::validateAndCreate($request);

        $dispatcher->dispatch(
            AssignPlacesToRegistration::class,
            $claim,
            $data->placeIds,
            AssignPlacesToRegistration::ACTOR_REGISTRANT,
            (string) $request->user()->getAuthIdentifier(),
        );

        // #90 (D-ANA-02): a saved seat is the funnel's "Seat chosen" (no-op where analytics is off).
        app(AnalyticsGoals::class)->flash(AnalyticsGoals::SEAT_CHOSEN);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Your seat is saved.')]);

        // Back onto the picker, not away from it (#317): the page stays
        // and refreshes, the new place marked `mine`, the old one free.
        return to_route('resources.seating.pick', ['registration' => $registration]);
    }
}
