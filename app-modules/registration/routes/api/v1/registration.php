<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Konventix\Registration\Http\Controllers\Api\QuotaController;
use Konventix\Registration\Http\Controllers\Api\RegistrationImportController;
use Konventix\Registration\Http\Controllers\Api\RegistrationTypeController;

Route::prefix('brands/{brand}')->group(function (): void {
    Route::get('events/{event}/registration-types', [RegistrationTypeController::class, 'index'])->name('api.v1.registration-types.index');
    Route::put('registration-types/{type}', [RegistrationTypeController::class, 'update'])->name('api.v1.registration-types.update');
    Route::delete('registration-types/{type}', [RegistrationTypeController::class, 'destroy'])->name('api.v1.registration-types.destroy');
    Route::get('quotas', [QuotaController::class, 'index'])->name('api.v1.quotas.index');
    Route::post('quotas', [QuotaController::class, 'store'])->defaults('dryRunSafe', true)->name('api.v1.quotas.store');
    Route::put('quotas/{quota}/registration-types', [QuotaController::class, 'link'])->defaults('dryRunSafe', true)->name('api.v1.quotas.link');
    Route::post('imports/events/{event}/registration-types', [RegistrationTypeController::class, 'import'])
        ->middleware('api-import')->defaults('dryRunSafe', true)->name('api.v1.imports.registration-types');
    Route::middleware('api-import')->group(function (): void {
        Route::get('imports/registrations', [RegistrationImportController::class, 'index'])->defaults('personalData', true)->name('api.v1.imports.registrations.index');
        Route::post('imports/registrations', [RegistrationImportController::class, 'store'])->defaults('dryRunSafe', true)->name('api.v1.imports.registrations.store');
    });
});
