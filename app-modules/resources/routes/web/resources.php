<?php

declare(strict_types=1);

/*
 * Routes owned by the Resources module.
 *
 * This file lives in `routes/web/`, one level deeper than Laravel's default, on
 * purpose: InterNACHI/modular auto-requires every `routes/*.php` with no
 * middleware at all. From here, the module's ServiceProvider is the only thing
 * that loads it, and it always wraps these routes in the `web` group plus —
 * for gateable modules — `ensure-module:resources` (ADR-0003).
 *
 * So: declare bare routes here. Do not re-apply `web` or the module gate, and
 * never register these routes from routes/web.php.
 */

use Illuminate\Support\Facades\Route;
use Konventix\Resources\Http\Controllers\AdmissionSeatController;
use Konventix\Resources\Http\Controllers\EventSeatplanController;
use Konventix\Resources\Http\Controllers\MySeatplanController;
use Konventix\Resources\Http\Controllers\PublicSeatProfileLinksController;
use Konventix\Resources\Http\Controllers\RowGroupNameController;
use Konventix\Resources\Http\Controllers\RowSwitchController;
use Konventix\Resources\Http\Controllers\SeatAvailabilityController;
use Konventix\Resources\Http\Controllers\SeatPickController;

// The seat picker (design §7.4). `{registration}` is a plain ULID, not a
// route-model binding: Resources may not import Registration's model
// (ADR-0004), and the claim row is what authorises anyway — the controller
// loads the `ResourceClaim` by registration id under the brand scope and
// 404s unless the signed-in account is its registrant. No `require-consent`,
// for the same reason `registration.mine.*` carries none: choosing a seat
// for a contract already entered is not a new contract. The module gate
// comes from the provider (gateable module), never from this file.
// An event's published seat plans on a page of their own (#815), linked from a
// match page with the match's players ringed. Public like the plan's block;
// the controller 404s an unlisted event or one without a published plan.
Route::get('/events/{event_ulid}/seatplan', [EventSeatplanController::class, 'show'])
    ->name('resources.event-seatplan');

Route::middleware(['auth'])->group(function (): void {
    Route::get('/my/registrations/{registration}/seat', [SeatPickController::class, 'show'])
        ->name('resources.seating.pick');

    Route::post('/my/registrations/{registration}/seat', [SeatPickController::class, 'store'])
        ->name('resources.seating.pick.store');

    Route::get('/my/registrations/{registration}/seat/availability', [SeatAvailabilityController::class, 'show'])
        ->name('resources.seating.availability');

    // The group name of a row ticket's row (ADR-0090, D-RES-14), until the event
    // starts: the claim's registrant only, like the picker.
    Route::put('/my/registrations/{registration}/seat/group-name', [RowGroupNameController::class, 'update'])
        ->name('resources.seating.group-name');

    // A row ticket's buyer switches to another empty fitting row (ADR-0090
    // point 6, #613). The page is the picker's own route: for a row ticket
    // `SeatPickController::show()` renders "Change row".
    Route::post('/my/registrations/{registration}/row', [RowSwitchController::class, 'store'])
        ->name('resources.seating.row.store');

    // The picker per ticket (#292 §6.4): the same page for one admission,
    // opened to its holder and to the buyer who manages the group.
    Route::get('/my/admissions/{admission}/seat', [AdmissionSeatController::class, 'show'])
        ->name('resources.admission-seat.show');
    Route::post('/my/admissions/{admission}/seat', [AdmissionSeatController::class, 'store'])
        ->name('resources.admission-seat.store');
    Route::delete('/my/admissions/{admission}/seat', [AdmissionSeatController::class, 'destroy'])
        ->name('resources.admission-seat.destroy');
    Route::get('/my/admissions/{admission}/seat/availability', [AdmissionSeatController::class, 'availability'])
        ->name('resources.admission-seat.availability');

    // The signed-in viewer's own seats on a public plan (D-RES-07): the
    // block fetches it after load, so the block stays the same for everyone.
    Route::get('/my/seatplans/{event}/{plan}', [MySeatplanController::class, 'show'])
        ->whereUlid(['event', 'plan'])
        ->name('resources.public-seatplan.mine');

    // The seat card's per-viewer half (D-RES-18, ADR-0093): which of the
    // handles on the card this viewer may open a profile of. Private and
    // throttled; answers only for handles the plan's cached occupancy names.
    Route::get('/my/seatplans/{event}/{plan}/profile-links', [PublicSeatProfileLinksController::class, 'show'])
        ->whereUlid(['event', 'plan'])
        ->middleware('throttle:seatplan-profile-links')
        ->name('resources.public-seatplan.profile-links');
});
