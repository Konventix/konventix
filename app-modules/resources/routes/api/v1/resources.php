<?php

declare(strict_types=1);

/*
 * Resources' token API (ADR-0073, #277, #739): categories and plans, and the
 * seat console's reads and organiser writes over the same Queries and Actions
 * as the console (`routes/admin/resources.php`). Loaded under `/v1` with the
 * `api-v1` group, which resolves the host, the token and `{brand}` (inside the
 * token's console scope); a plan, claim or booking below it is a ULID found
 * through the console's finder Queries, so another brand's row is a 404.
 *
 * Every seat and plan write opts into `dryRun`: the Actions write inside a
 * transaction the dry run rolls back (their audit entry, mails and cache bumps
 * are after-commit work it drops). A read that names people declares
 * `personalData`, which records the read in the audit trail.
 *
 * Not here, on purpose: the plan viewer pages and beamer view, the saved plan
 * views (a UI convenience), the editor's separate `validate` (a `dryRun` of the
 * save does that), and the plan download as a file (`GET plans/{plan}/document`
 * is the same document).
 */

use Illuminate\Support\Facades\Route;
use Konventix\Resources\Http\Controllers\Api\PlanController;
use Konventix\Resources\Http\Controllers\Api\ResourceTypeController;
use Konventix\Resources\Http\Controllers\Api\SeatReadApiController;
use Konventix\Resources\Http\Controllers\Api\SeatWriteApiController;

Route::prefix('brands/{brand}')->group(function (): void {
    Route::get('events/{event}/resource-types', [ResourceTypeController::class, 'index'])->name('api.v1.resource-types.index');
    Route::post('events/{event}/resource-types', [ResourceTypeController::class, 'store'])->defaults('dryRunSafe', true)->name('api.v1.resource-types.store');
    Route::post('events/{event}/plans', [PlanController::class, 'store'])->name('api.v1.plans.store');
    Route::get('plans', [PlanController::class, 'index'])->name('api.v1.plans.index');
    Route::post('plans/{plan}:publish', [PlanController::class, 'publish'])->where('plan', '[^/:]+')->name('api.v1.plans.publish');
    Route::post('plans/{plan}:unpublish', [PlanController::class, 'unpublish'])->where('plan', '[^/:]+')->defaults('dryRunSafe', true)->name('api.v1.plans.unpublish');
    Route::get('plans/{plan}/document', [PlanController::class, 'document'])->name('api.v1.plans.document');
    Route::get('plans/{plan}/occupancy', [PlanController::class, 'occupancy'])->defaults('personalData', true)->name('api.v1.plans.occupancy');
    Route::put('plans/{plan}/venue', [PlanController::class, 'venue'])->defaults('dryRunSafe', true)->name('api.v1.plans.venue');
    Route::put('plans/{plan}', [PlanController::class, 'save'])->defaults('dryRunSafe', true)->name('api.v1.plans.save');
    Route::post('plans/{plan}/places/{place}:reserve', [PlanController::class, 'reserve'])->where('place', '[^/:]+')->defaults('dryRunSafe', true)->name('api.v1.plans.places.reserve');
    Route::delete('plans/{plan}/places/{place}/reservation', [PlanController::class, 'unreserve'])->defaults('dryRunSafe', true)->name('api.v1.plans.places.unreserve');

    Route::get('events/{event}/seat-stats', [SeatReadApiController::class, 'stats'])->name('api.v1.seating.stats');
    Route::get('events/{event}/unplaced-seat-claims', [SeatReadApiController::class, 'unplaced'])->defaults('personalData', true)->name('api.v1.seating.unplaced');
    Route::get('events/{event}/seats', [SeatReadApiController::class, 'locate'])->defaults('personalData', true)->name('api.v1.seating.locate');

    Route::get('seat-claims/{claim}/place-options', [SeatReadApiController::class, 'claimOptions'])->name('api.v1.seating.claims.place-options');
    Route::get('seat-claims/{claim}/row-targets', [SeatReadApiController::class, 'rowTargets'])->name('api.v1.seating.claims.row-targets');
    Route::get('seat-bookings/{booking}/move-options', [SeatReadApiController::class, 'bookingOptions'])->name('api.v1.seating.bookings.move-options');

    Route::post('seat-claims/{claim}:place', [SeatWriteApiController::class, 'place'])->where('claim', '[^/:]+')->defaults('dryRunSafe', true)->name('api.v1.seating.claims.place');
    Route::put('seat-claims/{claim}/group-name', [SeatWriteApiController::class, 'groupName'])->defaults('dryRunSafe', true)->name('api.v1.seating.claims.group-name');
    Route::post('seat-claims/{claim}:move', [SeatWriteApiController::class, 'move'])->where('claim', '[^/:]+')->defaults('dryRunSafe', true)->name('api.v1.seating.claims.move');
    Route::post('seat-claims/{claim}:swap', [SeatWriteApiController::class, 'swap'])->where('claim', '[^/:]+')->defaults('dryRunSafe', true)->name('api.v1.seating.claims.swap');
    Route::post('seat-bookings/{booking}:transfer', [SeatWriteApiController::class, 'transfer'])->where('booking', '[^/:]+')->defaults('dryRunSafe', true)->name('api.v1.seating.bookings.transfer');
    Route::delete('seat-bookings/{booking}', [SeatWriteApiController::class, 'release'])->defaults('dryRunSafe', true)->name('api.v1.seating.bookings.release');
});
