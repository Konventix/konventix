<?php

declare(strict_types=1);

/*
 * Admission's token API, the planning half (ADR-0073, #684): the console's
 * stats, attendee list, ticket page, check-in log, checkpoints, lanes and
 * door checks (`routes/admin/admission.php`) over the same Queries and
 * Actions. Loaded under `/v1` with the `api-v1` group, which resolves the
 * host, the token and `{brand}` (inside the token's console scope); the event
 * below it is a ULID read through the same finders as the console, so
 * another brand's event, door, lane or ticket is a 404.
 *
 * Every write opts into `dryRun`: the Actions write inside a transaction the
 * dry run rolls back, which also drops their after-commit audit entry.
 *
 * Not here, on purpose (the operator's decision): pairing door devices, the
 * check-in scan and check-out, station enrolment, claim links, badges and
 * label jobs. Nothing on this surface scans a ticket or mints a door
 * credential. The attendee list, a ticket and the log are personal-data reads.
 */

use Illuminate\Support\Facades\Route;
use Konventix\Admission\Http\Controllers\Api\AttendanceApiController;
use Konventix\Admission\Http\Controllers\Api\CheckpointApiController;
use Konventix\Admission\Http\Controllers\Api\DoorCheckApiController;

Route::prefix('brands/{brand}/events/{event}')->group(function (): void {
    Route::get('admission-stats', [AttendanceApiController::class, 'stats'])->name('api.v1.events.admission-stats');
    Route::get('attendees', [AttendanceApiController::class, 'attendees'])->defaults('personalData', true)->name('api.v1.events.attendees.index');
    Route::get('tickets/{admission}', [AttendanceApiController::class, 'ticket'])->defaults('personalData', true)->name('api.v1.events.tickets.show');
    Route::get('check-in-log', [AttendanceApiController::class, 'log'])->defaults('personalData', true)->name('api.v1.events.check-in-log.index');

    Route::get('checkpoints', [CheckpointApiController::class, 'index'])->name('api.v1.events.checkpoints.index');
    Route::post('checkpoints', [CheckpointApiController::class, 'store'])->defaults('dryRunSafe', true)->name('api.v1.events.checkpoints.store');
    Route::put('checkpoints/{checkpoint}', [CheckpointApiController::class, 'update'])->defaults('dryRunSafe', true)->name('api.v1.events.checkpoints.update');
    Route::delete('checkpoints/{checkpoint}', [CheckpointApiController::class, 'destroy'])->defaults('dryRunSafe', true)->name('api.v1.events.checkpoints.destroy');
    Route::post('checkpoints/{checkpoint}/lanes', [CheckpointApiController::class, 'storeLane'])->defaults('dryRunSafe', true)->name('api.v1.events.checkpoints.lanes.store');
    Route::put('checkpoints/{checkpoint}/lanes/{lane}', [CheckpointApiController::class, 'updateLane'])->defaults('dryRunSafe', true)->name('api.v1.events.checkpoints.lanes.update');
    Route::delete('checkpoints/{checkpoint}/lanes/{lane}', [CheckpointApiController::class, 'destroyLane'])->defaults('dryRunSafe', true)->name('api.v1.events.checkpoints.lanes.destroy');

    Route::get('door-checks', [DoorCheckApiController::class, 'show'])->name('api.v1.events.door-checks.show');
    Route::put('door-checks', [DoorCheckApiController::class, 'update'])->defaults('dryRunSafe', true)->name('api.v1.events.door-checks.update');
});
