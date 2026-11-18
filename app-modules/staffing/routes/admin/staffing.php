<?php

declare(strict_types=1);

/*
 * Staffing's operator-console routes (ADR-0029, design §4). Loaded by the
 * base ModuleServiceProvider from `routes/admin/`, wrapped in `web`, the
 * operator-host guard, `auth`, the console scope (`ResolveConsoleScope`, `SyncSelectionFromEventRoute`) and `can:platform.access-admin` — declare bare
 * routes here, never re-apply those.
 *
 * No `ensure-module` middleware either: the admin host resolves no brand to
 * gate on. `ScopesToOperator` asks `ModuleGate::isActiveForBrand()` per brand
 * instead, and every controller method opens with `Gate::authorize(...)`.
 *
 * `{event}`, and every row id below it, is a ULID as a plain string: this
 * module may not import Event's model for implicit binding (ADR-0004), and
 * its own rows are loaded pinned to the event's brand and event
 * (`ScopesToOperator`).
 */

use Illuminate\Support\Facades\Route;
use Konventix\Staffing\Http\Controllers\Admin\AssignmentController;
use Konventix\Staffing\Http\Controllers\Admin\CrewController;
use Konventix\Staffing\Http\Controllers\Admin\RosterController;
use Konventix\Staffing\Http\Controllers\Admin\ShiftController;
use Konventix\Staffing\Http\Controllers\Admin\StaffingIndexController;
use Konventix\Staffing\Http\Controllers\Admin\TeamController;

Route::get('/staffing', StaffingIndexController::class)->name('admin.staffing.index');

// The roster board and the team list of one event (#130, design §4.1–4.2):
// `staffing.view-roster`, then the operator scope.
Route::get('/events/{event}/staffing', [RosterController::class, 'index'])
    ->name('admin.events.staffing.index');

Route::get('/events/{event}/staffing/teams', [TeamController::class, 'index'])
    ->name('admin.events.staffing.teams.index');

// The crew list of one event as a matrix of people and teams (#661):
// `staffing.view-roster`, then the operator scope.
Route::get('/events/{event}/staffing/crew', [CrewController::class, 'index'])
    ->name('admin.events.staffing.crew.index');

// The writes (#130, design §4.2–4.6). Each method authorises its own
// capability first; give-back is `GiveBackShift` (holder only).
Route::prefix('/events/{event}/staffing')->name('admin.events.staffing.')->group(function (): void {
    Route::post('/teams', [TeamController::class, 'store'])->name('teams.store');
    Route::put('/teams/{team}', [TeamController::class, 'update'])->name('teams.update');
    Route::delete('/teams/{team}', [TeamController::class, 'destroy'])->name('teams.destroy');

    Route::post('/shifts', [ShiftController::class, 'store'])->name('shifts.store');
    Route::put('/shifts/{shift}', [ShiftController::class, 'update'])->name('shifts.update');
    Route::post('/shifts/{shift}/publish', [ShiftController::class, 'publish'])->name('shifts.publish');
    Route::post('/shifts/{shift}/cancel', [ShiftController::class, 'cancel'])->name('shifts.cancel');

    Route::post('/roles/{role}/assign', [AssignmentController::class, 'assign'])->name('roles.assign');
    Route::post('/roles/{role}/take', [AssignmentController::class, 'take'])->name('roles.take');

    Route::post('/assignments/{assignment}/confirm', [AssignmentController::class, 'confirm'])->name('assignments.confirm');
    Route::post('/assignments/{assignment}/decline', [AssignmentController::class, 'decline'])->name('assignments.decline');
    Route::post('/assignments/{assignment}/release', [AssignmentController::class, 'release'])->name('assignments.release');
    Route::post('/assignments/{assignment}/give-back', [AssignmentController::class, 'giveBack'])->name('assignments.give-back');

    Route::get('/members', [AssignmentController::class, 'members'])->name('members.search');

    // The crew list (#661): `manage-assignments`, like the shifts' people.
    Route::post('/crew', [CrewController::class, 'store'])->name('crew.store');
    Route::post('/crew/seats', [CrewController::class, 'setSeats'])->name('crew.seats.update');
    Route::put('/crew/{member}/seat', [CrewController::class, 'setSeat'])->name('crew.seat.update');
    Route::delete('/crew/{member}', [CrewController::class, 'destroy'])->name('crew.destroy');
    Route::put('/crew/{member}/teams/{team}', [CrewController::class, 'setFunction'])->name('crew.teams.update');
    Route::delete('/crew/{member}/teams/{team}', [CrewController::class, 'clearTeam'])->name('crew.teams.destroy');
});
