<?php

declare(strict_types=1);

/*
 * Messaging's operator-console routes (ADR-0029). Loaded by the base
 * ModuleServiceProvider from `routes/admin/`, wrapped in `web`, the
 * operator-host guard, `auth`, the console scope (`ResolveConsoleScope`, `SyncSelectionFromEventRoute`) and `can:platform.access-admin` — declare bare
 * routes here, never re-apply those.
 */

use Illuminate\Support\Facades\Route;
use Konventix\Messaging\Http\Controllers\Admin\MailSettingsAdminController;
use Konventix\Messaging\Http\Controllers\Admin\OperatorMailSettingsController;

Route::get('/mail-settings', [MailSettingsAdminController::class, 'index'])->name('admin.mail-settings.index');

// #562 D23/D24: the operator's bounce mailbox. Declared before the brand
// routes, and every `{brand}` is a ULID, so `operator` never binds as one.
Route::get('/mail-settings/operator', [OperatorMailSettingsController::class, 'edit'])->name('admin.mail-settings.operator.edit');
Route::put('/mail-settings/operator', [OperatorMailSettingsController::class, 'update'])->name('admin.mail-settings.operator.update');
Route::delete('/mail-settings/operator/password', [OperatorMailSettingsController::class, 'destroyPassword'])->name('admin.mail-settings.operator.password.destroy');
Route::post('/mail-settings/operator/test', [OperatorMailSettingsController::class, 'test'])
    ->middleware('throttle:10,1')
    ->name('admin.mail-settings.operator.test');
Route::get('/mail-settings/{brand}/edit', [MailSettingsAdminController::class, 'edit'])->whereUlid('brand')->name('admin.mail-settings.edit');
Route::put('/mail-settings/{brand}', [MailSettingsAdminController::class, 'update'])->whereUlid('brand')->name('admin.mail-settings.update');

// "Send test mail to me" (Task 8, ADR-0048 decision 4): confirms a brand's
// sender identity and the branded layout render, addressed to the
// signed-in operator's own account email.
Route::post('/mail-settings/{brand}/test', [MailSettingsAdminController::class, 'test'])->whereUlid('brand')->name('admin.mail-settings.test');

// #562 A6: "Verbindung testen" for the brand's bounce mailbox — the values
// in the form, read-only, one answer for every failure.
Route::post('/mail-settings/{brand}/bounce-test', [MailSettingsAdminController::class, 'testBounceMailbox'])
    ->whereUlid('brand')
    ->middleware('throttle:10,1')
    ->name('admin.mail-settings.bounce-test');
