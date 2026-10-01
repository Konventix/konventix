<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Konventix\Commerce\Http\Controllers\Api\OrderImportController;

Route::prefix('brands/{brand}')->middleware('api-import')->group(function (): void {
    Route::get('imports/orders', [OrderImportController::class, 'index'])->name('api.v1.imports.orders.index');
    Route::post('imports/orders', [OrderImportController::class, 'store'])->defaults('dryRunSafe', true)->name('api.v1.imports.orders.store');
});
