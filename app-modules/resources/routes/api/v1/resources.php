<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Konventix\Resources\Http\Controllers\Api\PlanController;
use Konventix\Resources\Http\Controllers\Api\ResourceTypeController;

Route::prefix('brands/{brand}')->group(function (): void {
    Route::get('events/{event}/resource-types', [ResourceTypeController::class, 'index'])->name('api.v1.resource-types.index');
    Route::post('events/{event}/resource-types', [ResourceTypeController::class, 'store'])->defaults('dryRunSafe', true)->name('api.v1.resource-types.store');
    Route::post('events/{event}/plans', [PlanController::class, 'store'])->name('api.v1.plans.store');
    Route::post('plans/{plan}:publish', [PlanController::class, 'publish'])->where('plan', '[^/:]+')->name('api.v1.plans.publish');
    Route::get('plans/{plan}/document', [PlanController::class, 'document'])->name('api.v1.plans.document');
});
