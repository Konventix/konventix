<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Konventix\Event\Http\Controllers\Api\EventController;
use Konventix\Event\Http\Controllers\Api\EventImportController;
use Konventix\Event\Http\Controllers\Api\VenueController;

Route::prefix('brands/{brand}')->group(function (): void {
    Route::post('venues', [VenueController::class, 'store'])->defaults('dryRunSafe', true)->name('api.v1.venues.store');
    Route::get('events', [EventController::class, 'index'])->name('api.v1.events.index');
    Route::get('events/{event}', [EventController::class, 'show'])->name('api.v1.events.show');
    Route::put('events/{event}/venues/{venue}', [EventController::class, 'assignVenue'])->defaults('dryRunSafe', true)->name('api.v1.events.venues');
    Route::post('imports/events', EventImportController::class)->middleware('api-import')->defaults('dryRunSafe', true)->name('api.v1.imports.events');
});
