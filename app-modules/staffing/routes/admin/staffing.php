<?php

declare(strict_types=1);

/*
 * Staffing's operator-console routes (ADR-0029, design §4). Loaded by the
 * base ModuleServiceProvider from `routes/admin/`, wrapped in `web`, the
 * operator-host guard, `auth`, and `can:platform.access-admin` — declare bare
 * routes here, never re-apply those.
 *
 * No `ensure-module` middleware either: the admin host resolves no brand to
 * gate on. `ScopesToOperator` asks `ModuleGate::isActiveForBrand()` per brand
 * instead, and every controller method opens with `Gate::authorize(...)`.
 *
 * `{event}` (Tasks 6–7) is the event's ULID as a plain string: this module
 * may not import Event's model for implicit binding (ADR-0004).
 */

use Illuminate\Support\Facades\Route;
use Konventix\Staffing\Http\Controllers\Admin\RosterController;
use Konventix\Staffing\Http\Controllers\Admin\StaffingIndexController;
use Konventix\Staffing\Http\Controllers\Admin\TeamController;

Route::get('/staffing', StaffingIndexController::class)->name('admin.staffing.index');

// The roster board and the team list of one event (#130, design §4.1–4.2):
// `staffing.view-roster`, then the operator scope.
Route::get('/events/{event}/staffing', [RosterController::class, 'index'])
    ->name('admin.events.staffing.index');

Route::get('/events/{event}/staffing/teams', [TeamController::class, 'index'])
    ->name('admin.events.staffing.teams.index');
