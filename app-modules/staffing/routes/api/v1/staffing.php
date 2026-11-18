<?php

declare(strict_types=1);

/*
 * Staffing's token API (ADR-0073, #659): the planning half of the console's
 * routes (`routes/admin/staffing.php`) over the same Actions. Loaded under
 * `/v1` with the `api-v1` group, which resolves the host, the token and
 * `{brand}` (inside the token's console scope); the event below it is a
 * ULID, read through the same finder Queries as the console, so another
 * brand's or another event's row is a 404.
 *
 * Every write opts into `dryRun`: the Actions write inside a transaction the
 * dry run rolls back, which also drops their after-commit announcements (audit
 * entry, crew badges), so a dry run sends and records nothing.
 *
 * Not here, on purpose: taking a shift and giving one back (a helper's own
 * acts, not planning).
 */

use Illuminate\Support\Facades\Route;
use Konventix\Staffing\Http\Controllers\Api\AssignmentApiController;
use Konventix\Staffing\Http\Controllers\Api\CrewApiController;
use Konventix\Staffing\Http\Controllers\Api\RosterApiController;
use Konventix\Staffing\Http\Controllers\Api\ShiftApiController;
use Konventix\Staffing\Http\Controllers\Api\TeamApiController;

Route::prefix('brands/{brand}/events/{event}/staffing')->group(function (): void {
    Route::get('teams', [TeamApiController::class, 'index'])->name('api.v1.staffing.teams.index');
    Route::post('teams', [TeamApiController::class, 'store'])->defaults('dryRunSafe', true)->name('api.v1.staffing.teams.store');
    Route::put('teams/{team}', [TeamApiController::class, 'update'])->defaults('dryRunSafe', true)->name('api.v1.staffing.teams.update');
    Route::delete('teams/{team}', [TeamApiController::class, 'destroy'])->defaults('dryRunSafe', true)->name('api.v1.staffing.teams.destroy');

    Route::get('shifts', [ShiftApiController::class, 'index'])->name('api.v1.staffing.shifts.index');
    Route::post('shifts', [ShiftApiController::class, 'store'])->defaults('dryRunSafe', true)->name('api.v1.staffing.shifts.store');
    Route::put('shifts/{shift}', [ShiftApiController::class, 'update'])->defaults('dryRunSafe', true)->name('api.v1.staffing.shifts.update');
    Route::post('shifts/{shift}:publish', [ShiftApiController::class, 'publish'])->where('shift', '[^/:]+')->defaults('dryRunSafe', true)->name('api.v1.staffing.shifts.publish');
    Route::post('shifts/{shift}:cancel', [ShiftApiController::class, 'cancel'])->where('shift', '[^/:]+')->defaults('dryRunSafe', true)->name('api.v1.staffing.shifts.cancel');

    Route::get('roster', [RosterApiController::class, 'index'])->defaults('personalData', true)->name('api.v1.staffing.roster.index');
    Route::get('members', [RosterApiController::class, 'members'])->defaults('personalData', true)->name('api.v1.staffing.members.search');

    Route::post('roles/{role}:assign', [AssignmentApiController::class, 'assign'])->where('role', '[^/:]+')->defaults('dryRunSafe', true)->name('api.v1.staffing.roles.assign');
    Route::post('assignments/{assignment}:confirm', [AssignmentApiController::class, 'confirm'])->where('assignment', '[^/:]+')->defaults('dryRunSafe', true)->name('api.v1.staffing.assignments.confirm');
    Route::post('assignments/{assignment}:decline', [AssignmentApiController::class, 'decline'])->where('assignment', '[^/:]+')->defaults('dryRunSafe', true)->name('api.v1.staffing.assignments.decline');
    Route::post('assignments/{assignment}:release', [AssignmentApiController::class, 'release'])->where('assignment', '[^/:]+')->defaults('dryRunSafe', true)->name('api.v1.staffing.assignments.release');

    // The crew list (#661): read `staffing.view-roster`, write `staffing.manage-assignments`.
    Route::get('crew', [CrewApiController::class, 'index'])->defaults('personalData', true)->name('api.v1.staffing.crew.index');
    Route::post('crew', [CrewApiController::class, 'store'])->defaults('dryRunSafe', true)->name('api.v1.staffing.crew.store');
    Route::delete('crew/{member}', [CrewApiController::class, 'destroy'])->defaults('dryRunSafe', true)->name('api.v1.staffing.crew.destroy');
    Route::put('crew/{member}/seat', [CrewApiController::class, 'setSeat'])->defaults('dryRunSafe', true)->name('api.v1.staffing.crew.seat.update');
    Route::put('crew/{member}/teams/{team}', [CrewApiController::class, 'setFunction'])->defaults('dryRunSafe', true)->name('api.v1.staffing.crew.teams.update');
    Route::delete('crew/{member}/teams/{team}', [CrewApiController::class, 'clearTeam'])->defaults('dryRunSafe', true)->name('api.v1.staffing.crew.teams.destroy');
});
