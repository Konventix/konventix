<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Konventix\Registration\Http\Controllers\Api\EntryConditionApiController;
use Konventix\Registration\Http\Controllers\Api\QuotaController;
use Konventix\Registration\Http\Controllers\Api\RegistrationApiController;
use Konventix\Registration\Http\Controllers\Api\RegistrationImportController;
use Konventix\Registration\Http\Controllers\Api\RegistrationTypeController;

Route::prefix('brands/{brand}')->group(function (): void {
    Route::get('events/{event}/registration-types', [RegistrationTypeController::class, 'index'])->name('api.v1.registration-types.index');
    Route::post('events/{event}/registration-types', [RegistrationTypeController::class, 'store'])->defaults('dryRunSafe', true)->name('api.v1.registration-types.store');
    Route::get('events/{event}/registration-stats', [RegistrationApiController::class, 'stats'])->name('api.v1.events.registration-stats');
    Route::put('registration-types/{type}', [RegistrationTypeController::class, 'update'])->name('api.v1.registration-types.update');
    Route::delete('registration-types/{type}', [RegistrationTypeController::class, 'destroy'])->name('api.v1.registration-types.destroy');
    Route::get('quotas', [QuotaController::class, 'index'])->name('api.v1.quotas.index');
    Route::put('quotas/{quota}', [QuotaController::class, 'update'])->defaults('dryRunSafe', true)->name('api.v1.quotas.update');
    Route::post('quotas', [QuotaController::class, 'store'])->defaults('dryRunSafe', true)->name('api.v1.quotas.store');
    Route::put('quotas/{quota}/registration-types', [QuotaController::class, 'link'])->defaults('dryRunSafe', true)->name('api.v1.quotas.link');

    // The console's registration list, detail and decisions (#738). The list and the detail return
    // people's data. Approving mails the buyers and may confirm, so it is not a dry run; neither is
    // a decision (its event feeds a metrics counter). `reduce-quantity` is not here: it moves money.
    Route::get('registrations', [RegistrationApiController::class, 'index'])->defaults('personalData', true)->name('api.v1.registrations.index');
    Route::post('registrations/approve', [RegistrationApiController::class, 'approve'])->name('api.v1.registrations.approve');
    Route::get('registrations/{registration}', [RegistrationApiController::class, 'show'])->defaults('personalData', true)->name('api.v1.registrations.show');
    Route::post('registrations/{registration}/entry-conditions/{entryCondition}/decision', [RegistrationApiController::class, 'decide'])->name('api.v1.registrations.entry-conditions.decide');

    Route::get('entry-conditions', [EntryConditionApiController::class, 'index'])->name('api.v1.entry-conditions.index');
    Route::post('entry-conditions', [EntryConditionApiController::class, 'store'])->defaults('dryRunSafe', true)->name('api.v1.entry-conditions.store');
    Route::put('entry-conditions/{entryCondition}', [EntryConditionApiController::class, 'update'])->defaults('dryRunSafe', true)->name('api.v1.entry-conditions.update');
    Route::post('entry-conditions/{entryCondition}/archive', [EntryConditionApiController::class, 'archive'])->defaults('dryRunSafe', true)->name('api.v1.entry-conditions.archive');

    Route::post('imports/events/{event}/registration-types', [RegistrationTypeController::class, 'import'])
        ->middleware('api-import')->defaults('dryRunSafe', true)->name('api.v1.imports.registration-types');
    Route::middleware('api-import')->group(function (): void {
        Route::get('imports/registrations', [RegistrationImportController::class, 'index'])->defaults('personalData', true)->name('api.v1.imports.registrations.index');
        Route::post('imports/registrations', [RegistrationImportController::class, 'store'])->defaults('dryRunSafe', true)->name('api.v1.imports.registrations.store');
    });
});
