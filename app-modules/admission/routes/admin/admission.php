<?php

declare(strict_types=1);

/*
 * Admission's operator-console routes (ADR-0029). Loaded by the base
 * ModuleServiceProvider from `routes/admin/`, wrapped in `web`, the
 * operator-host guard, `auth`, the console scope (`ResolveConsoleScope`, `SyncSelectionFromEventRoute`) and `can:platform.access-admin` — declare bare
 * routes here, never re-apply those.
 */

use Illuminate\Support\Facades\Route;
use Konventix\Admission\Http\Controllers\Admin\A6BadgeController;
use Konventix\Admission\Http\Controllers\Admin\AdmissionStatsController;
use Konventix\Admission\Http\Controllers\Admin\AttendeeListController;
use Konventix\Admission\Http\Controllers\Admin\BadgeRulesController;
use Konventix\Admission\Http\Controllers\Admin\BrandBadgeRulesController;
use Konventix\Admission\Http\Controllers\Admin\CheckInLogController;
use Konventix\Admission\Http\Controllers\Admin\CheckpointController;
use Konventix\Admission\Http\Controllers\Admin\CheckpointLaneController;
use Konventix\Admission\Http\Controllers\Admin\ConsoleCheckInController;
use Konventix\Admission\Http\Controllers\Admin\DoorCheckController;
use Konventix\Admission\Http\Controllers\Admin\EntranceCheckInController;
use Konventix\Admission\Http\Controllers\Admin\EntranceConsoleController;
use Konventix\Admission\Http\Controllers\Admin\EntranceDeviceController;
use Konventix\Admission\Http\Controllers\Admin\LabelBatchController;
use Konventix\Admission\Http\Controllers\Admin\LabelReprintController;
use Konventix\Admission\Http\Controllers\Admin\LabelStationController;
use Konventix\Admission\Http\Controllers\Admin\TicketDetailController;

// The A6 badge from the console (#759, D-BDG-15, D-BDG-26): one ticket, and a
// batch for the attendee list. Both GET the PDF and write the ledger.
Route::get('/admissions/{admission}/a6', [A6BadgeController::class, 'show'])
    ->name('admin.admissions.a6');
Route::get('/events/{event}/attendees/a6', [A6BadgeController::class, 'batch'])
    ->name('admin.events.attendees.a6');

// The labels of the attendee list at one label station, in the list's order (#801).
Route::post('/events/{event}/attendees/label-batch', [LabelBatchController::class, 'store'])
    ->middleware('throttle:admission-console-check-in')
    ->name('admin.events.attendees.label-batch');

Route::get('/events/{event}/admission-stats', AdmissionStatsController::class)
    ->name('admin.events.admission-stats');

// The attendee list (#329, attendee-list design §4.1): gated by
// `admission.check-in-attendees`, then scoped to the host's operator.
Route::get('/events/{event}/attendees', [AttendeeListController::class, 'index'])
    ->name('admin.events.attendees.index');

// The print view of the same list (#103): same gate and scope, every row on
// one page, filters and sort from the query string.
Route::get('/events/{event}/attendees/print', [AttendeeListController::class, 'print'])
    ->name('admin.events.attendees.print');

// The CSV of the same list (#103): same gate and scope, audit-recorded.
Route::get('/events/{event}/attendees/export', [AttendeeListController::class, 'export'])
    ->name('admin.events.attendees.export');

// The ticket detail page and the console check-in / check-out (#329,
// attendee-list design §4.3, §4.4, §5): the same capability and operator
// scope, and both writes spend the named `admission-console-check-in`
// budget (AdmissionServiceProvider::configureRateLimiting()).
Route::get('/tickets/{admission}', [TicketDetailController::class, 'show'])
    ->name('admin.tickets.show');

// Reprint the ticket's label at one of the event's label stations (#655).
Route::post('/tickets/{admission}/label-reprint', [LabelReprintController::class, 'store'])
    ->middleware('throttle:admission-console-check-in')
    ->name('admin.tickets.label-reprint');

Route::post('/tickets/{admission}/check-in', [ConsoleCheckInController::class, 'checkIn'])
    ->middleware('throttle:admission-console-check-in')
    ->name('admin.tickets.check-in');

Route::post('/tickets/{admission}/check-out', [ConsoleCheckInController::class, 'checkOut'])
    ->middleware('throttle:admission-console-check-in')
    ->name('admin.tickets.check-out');

// The Einlass page (entrance PWA design §4, #328): the index sends the user to
// the first tab they may see; every tab is its own route below it.
Route::get('/events/{event}/entrance', [EntranceConsoleController::class, 'index'])
    ->name('admin.events.entrance.index');

// Einlass → Check-in (#328, spec §4.1): the desk fallback. The lookup spends
// the same per-user budget as the writes it leads to.
Route::get('/events/{event}/entrance/check-in', [EntranceCheckInController::class, 'show'])
    ->name('admin.events.entrance.check-in');
Route::post('/events/{event}/entrance/check-in/resolve', [EntranceCheckInController::class, 'resolve'])
    ->middleware('throttle:admission-console-check-in')
    ->name('admin.events.entrance.check-in.resolve');

// Einlass → Devices (entrance PWA design §4.2): needs
// `admission.manage-checkpoints`. The pairing token is shown once, through
// the session, after `store`.
Route::get('/events/{event}/entrance/devices', [EntranceDeviceController::class, 'index'])
    ->name('admin.events.entrance.devices');
Route::post('/events/{event}/entrance/devices', [EntranceDeviceController::class, 'store'])
    ->name('admin.events.entrance.devices.store');
Route::post('/events/{event}/entrance/devices/{device}/lane', [EntranceDeviceController::class, 'lane'])
    ->name('admin.events.entrance.devices.lane');
Route::put('/events/{event}/entrance/devices/{device}/lock', [EntranceDeviceController::class, 'lock'])
    ->name('admin.events.entrance.devices.lock');
Route::post('/events/{event}/entrance/devices/{device}/revoke', [EntranceDeviceController::class, 'revoke'])
    ->name('admin.events.entrance.devices.revoke');

// Einlass → Label stations (#655, D-BDG-02): the Raspberry Pi label printers.
// Same capability as the Devices tab; the token is shown once, through the
// session, after `store`.
Route::get('/events/{event}/entrance/label-stations', [LabelStationController::class, 'index'])
    ->name('admin.events.entrance.label-stations');
Route::post('/events/{event}/entrance/label-stations', [LabelStationController::class, 'store'])
    ->name('admin.events.entrance.label-stations.store');
Route::post('/events/{event}/entrance/label-stations/{station}/revoke', [LabelStationController::class, 'revoke'])
    ->name('admin.events.entrance.label-stations.revoke');
Route::post('/events/{event}/entrance/label-stations/{station}/place', [LabelStationController::class, 'place'])
    ->name('admin.events.entrance.label-stations.place');
Route::post('/events/{event}/entrance/label-stations/{station}/print-on-check-in', [LabelStationController::class, 'printOnCheckIn'])
    ->name('admin.events.entrance.label-stations.print-on-check-in');
Route::post('/events/{event}/entrance/label-stations/{station}/test-label', [LabelStationController::class, 'testLabel'])
    ->name('admin.events.entrance.label-stations.test-label');

// Einlass → Checkpoints (entrance PWA design §4.3): needs
// `admission.manage-checkpoints`; doors only, never the console checkpoint.
Route::get('/events/{event}/entrance/checkpoints', [CheckpointController::class, 'index'])
    ->name('admin.events.entrance.checkpoints');
Route::post('/events/{event}/entrance/checkpoints', [CheckpointController::class, 'store'])
    ->name('admin.events.entrance.checkpoints.store');
Route::put('/events/{event}/entrance/checkpoints/{checkpoint}', [CheckpointController::class, 'update'])
    ->name('admin.events.entrance.checkpoints.update');
Route::delete('/events/{event}/entrance/checkpoints/{checkpoint}', [CheckpointController::class, 'destroy'])
    ->name('admin.events.entrance.checkpoints.destroy');

// Einlass → Door checks (#328, spec §4.4): the event-wide check list.
Route::get('/events/{event}/entrance/door-checks', [DoorCheckController::class, 'edit'])
    ->name('admin.events.entrance.door-checks');
Route::put('/events/{event}/entrance/door-checks', [DoorCheckController::class, 'update'])
    ->name('admin.events.entrance.door-checks.update');

// Einlass → Badges and labels (#759): the event's overrides of the badge rules,
// behind `admission.manage-badge-rules`; and the brand's rules, saved from the
// brand page by the operator (`platform.manage-brands`).
Route::get('/events/{event}/entrance/badge-rules', [BadgeRulesController::class, 'edit'])
    ->name('admin.events.entrance.badge-rules');
Route::put('/events/{event}/entrance/badge-rules', [BadgeRulesController::class, 'update'])
    ->name('admin.events.entrance.badge-rules.update');
Route::put('/brands/{brand}/badge-rules', [BrandBadgeRulesController::class, 'update'])
    ->name('admin.brands.badge-rules.update');
Route::post('/events/{event}/entrance/badge-rules/pdf', [BadgeRulesController::class, 'pdf'])
    ->name('admin.events.entrance.badge-rules.pdf');
Route::delete('/events/{event}/entrance/badge-rules/pdf', [BadgeRulesController::class, 'removePdf'])
    ->name('admin.events.entrance.badge-rules.pdf.remove');
Route::post('/brands/{brand}/badge-rules/pdf', [BrandBadgeRulesController::class, 'pdf'])
    ->name('admin.brands.badge-rules.pdf');
Route::delete('/brands/{brand}/badge-rules/pdf', [BrandBadgeRulesController::class, 'removePdf'])
    ->name('admin.brands.badge-rules.pdf.remove');

// Einlass → Log (entrance PWA design §4.5): gated by
// `admission.view-check-in-log`, then scoped to the host's operator.
Route::get('/events/{event}/entrance/log', [CheckInLogController::class, 'index'])
    ->name('admin.events.entrance.log');

// Lanes of a checkpoint (#655, D-BDG-13), managed on the Checkpoints tab.
Route::post('/events/{event}/entrance/checkpoints/{checkpoint}/lanes', [CheckpointLaneController::class, 'store'])
    ->name('admin.events.entrance.checkpoints.lanes.store');
Route::put('/events/{event}/entrance/checkpoints/{checkpoint}/lanes/{lane}', [CheckpointLaneController::class, 'update'])
    ->name('admin.events.entrance.checkpoints.lanes.update');
Route::delete('/events/{event}/entrance/checkpoints/{checkpoint}/lanes/{lane}', [CheckpointLaneController::class, 'destroy'])
    ->name('admin.events.entrance.checkpoints.lanes.destroy');
