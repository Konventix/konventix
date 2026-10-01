<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Konventix\Registration\Http\Controllers\Api\RegistrationTypeController;

Route::prefix('brands/{brand}')->group(function (): void {
    Route::get('events/{event}/registration-types', [RegistrationTypeController::class, 'index'])->name('api.v1.registration-types.index');
    Route::put('registration-types/{type}', [RegistrationTypeController::class, 'update'])->name('api.v1.registration-types.update');
    Route::delete('registration-types/{type}', [RegistrationTypeController::class, 'destroy'])->name('api.v1.registration-types.destroy');
    Route::post('imports/events/{event}/registration-types', [RegistrationTypeController::class, 'import'])
        ->middleware('api-import')->defaults('dryRunSafe', true)->name('api.v1.imports.registration-types');
});
