<?php

declare(strict_types=1);

/*
 * Resources' operator-console routes (ADR-0029, design §8). Loaded by the
 * base ModuleServiceProvider from `routes/admin/`, wrapped in `web`, the
 * operator-host guard, `auth`, the console scope (`ResolveConsoleScope`, `SyncSelectionFromEventRoute`) and `can:platform.access-admin` — declare bare
 * routes here, never re-apply those. No `ensure-module` middleware either:
 * the admin host has no brand to gate on; each controller finds its rows
 * through Queries and dispatches Actions (ADR-0015) instead.
 *
 * `/plans/upload` is declared before the `{plan}` routes so the literal
 * segment wins. The route names `download` and `upload` (rather than
 * `export` and `import`) exist because Wayfinder turns a route name into a
 * named TypeScript export, and both words are reserved there.
 */

use Illuminate\Support\Facades\Route;
use Konventix\Resources\Http\Controllers\Admin\PlanAdminController;
use Konventix\Resources\Http\Controllers\Admin\PlanStatsController;
use Konventix\Resources\Http\Controllers\Admin\PlanViewController;
use Konventix\Resources\Http\Controllers\Admin\ResourceTypeAdminController;
use Konventix\Resources\Http\Controllers\Admin\RowGroupNameAdminController;
use Konventix\Resources\Http\Controllers\Admin\RowTicketsAdminController;
use Konventix\Resources\Http\Controllers\Admin\SeatAssignmentAdminController;
use Konventix\Resources\Http\Controllers\Admin\SeatLocationController;

// Categories (= ResourceType, design §8.1).
Route::get('/resource-types', [ResourceTypeAdminController::class, 'index'])->name('admin.resource-types.index');
Route::post('/resource-types', [ResourceTypeAdminController::class, 'store'])->name('admin.resource-types.store');
Route::get('/resource-types/{resourceType}/edit', [ResourceTypeAdminController::class, 'edit'])->name('admin.resource-types.edit');
Route::put('/resource-types/{resourceType}', [ResourceTypeAdminController::class, 'update'])->name('admin.resource-types.update');

// The Event dashboard's seating card (#92): seat counts of the event's
// published plans, `resources.view-resources`, read through a Query.
Route::get('/events/{event}/seat-stats', PlanStatsController::class)->name('admin.events.seat-stats');

// Claims that need an orga's hand (#279): the per-event page, the dialog's
// options JSON and the placement itself.
Route::get('/events/{event}/seating/unplaced', [SeatAssignmentAdminController::class, 'index'])->name('admin.events.seating.unplaced');
Route::get('/seating/claims/{claim}/options', [SeatAssignmentAdminController::class, 'options'])->name('admin.seating.claims.options');
Route::post('/seating/claims/{claim}/place', [SeatAssignmentAdminController::class, 'place'])->name('admin.seating.claims.place');

// The group name of a row ticket's row (ADR-0090, D-RES-14): an organiser edits
// or clears it, at any time (`resources.book-on-behalf`).
Route::put('/seating/claims/{claim}/group-name', [RowGroupNameAdminController::class, 'update'])->name('admin.seating.claims.group-name');

// Row tickets (ADR-0090, #613): the rows a row ticket may move to (JSON for
// the move dialog), the move itself and the swap of two holders' seats.
Route::get('/seating/claims/{claim}/row-targets', [RowTicketsAdminController::class, 'targets'])->name('admin.seating.claims.row-targets');
Route::post('/seating/claims/{claim}/move', [RowTicketsAdminController::class, 'move'])->name('admin.seating.claims.move');
Route::post('/seating/claims/{claim}/swap', [RowTicketsAdminController::class, 'swap'])->name('admin.seating.claims.swap');

// One seat of a registration (#279): the console card's options, move and release.
Route::get('/seating/bookings/{booking}/options', [SeatAssignmentAdminController::class, 'bookingOptions'])->name('admin.seating.bookings.options');
Route::post('/seating/bookings/{booking}/transfer', [SeatAssignmentAdminController::class, 'transfer'])->name('admin.seating.bookings.transfer');
Route::delete('/seating/bookings/{booking}', [SeatAssignmentAdminController::class, 'release'])->name('admin.seating.bookings.release');

// The organiser's plan view (F3b, D-RES-02/03/04/06): a read-only page of an
// event's published plans for `view-resources`, its chrome-less beamer and
// print variant, the live occupancy, and the saved views of a plan. The view
// itself is in the URL; the server never reads it.
Route::get('/seating/plan', [PlanViewController::class, 'events'])->name('admin.seating.plan');
Route::get('/events/{event}/seating/plan', [PlanViewController::class, 'show'])->name('admin.events.seating.plan');
Route::get('/events/{event}/seating/beamer', [PlanViewController::class, 'beamer'])->name('admin.events.seating.beamer');

// The plan view where the organiser works (F3c, D-RES-04): the same prop as
// JSON for the seat assignment's plan and the check-in desks' seat locator,
// and the places of some tickets or people at one event for the locator.
Route::get('/events/{event}/seating/plan-data', [PlanViewController::class, 'data'])->name('admin.events.seating.plan-data');
Route::get('/events/{event}/seating/seats', SeatLocationController::class)->name('admin.events.seating.seats');
Route::get('/seating/plans/{plan}/occupancy', [PlanViewController::class, 'occupancy'])->name('admin.seating.plans.occupancy');
Route::post('/seating/plans/{plan}/views', [PlanViewController::class, 'store'])->name('admin.seating.plans.views.store');
Route::put('/seating/views/{preset}', [PlanViewController::class, 'update'])->name('admin.seating.views.update');
Route::delete('/seating/views/{preset}', [PlanViewController::class, 'destroy'])->name('admin.seating.views.destroy');

// Plans (design §8.2).
Route::get('/plans', [PlanAdminController::class, 'index'])->name('admin.plans.index');
Route::post('/plans', [PlanAdminController::class, 'store'])->name('admin.plans.store');
Route::post('/plans/upload', [PlanAdminController::class, 'import'])->name('admin.plans.upload');
Route::put('/plans/{plan}/venue', [PlanAdminController::class, 'venue'])->name('admin.plans.venue');
Route::post('/plans/{plan}/publish', [PlanAdminController::class, 'publish'])->name('admin.plans.publish');
Route::post('/plans/{plan}/unpublish', [PlanAdminController::class, 'unpublish'])->name('admin.plans.unpublish');
Route::get('/plans/{plan}/export', [PlanAdminController::class, 'export'])->name('admin.plans.download');
Route::get('/plans/{plan}/occupancy', [PlanAdminController::class, 'occupancy'])->name('admin.plans.occupancy');
Route::post('/plans/{plan}/places/{place}/reserve', [PlanAdminController::class, 'reserve'])->name('admin.plans.reserve');
Route::delete('/plans/{plan}/places/{place}/reserve', [PlanAdminController::class, 'unreserve'])->name('admin.plans.unreserve');

// The editor (design §8.3): page, JSON save, JSON dry run.
Route::get('/plans/{plan}/edit', [PlanAdminController::class, 'edit'])->name('admin.plans.edit');
Route::put('/plans/{plan}', [PlanAdminController::class, 'update'])->name('admin.plans.update');
Route::post('/plans/{plan}/validate', [PlanAdminController::class, 'validate'])->name('admin.plans.validate');
