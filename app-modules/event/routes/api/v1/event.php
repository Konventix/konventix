<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Konventix\Event\Http\Controllers\Api\EventController;
use Konventix\Event\Http\Controllers\Api\EventHubApiController;
use Konventix\Event\Http\Controllers\Api\EventImportController;
use Konventix\Event\Http\Controllers\Api\EventLifecycleApiController;
use Konventix\Event\Http\Controllers\Api\VenueController;

// A state change is a colon on the event (D-V1-01). Conclude, Cancel and Archive
// are API only and carry the event's name (D-EVL-02, D-V1-18), see `EventServiceProvider::registerMcpTools()`.
Route::prefix('brands/{brand}')->group(function (): void {
    // An id or `slug:<x>`; Symfony's variable pattern is possessive, so a colon verb needs the key spelled out.
    $key = '(?:slug:)?[^/:]+';

    Route::post('venues', [VenueController::class, 'store'])->defaults('dryRunSafe', true)->name('api.v1.venues.store');
    Route::put('venues/{venue}', [VenueController::class, 'update'])->defaults('dryRunSafe', true)->name('api.v1.venues.update');
    Route::get('events', [EventController::class, 'index'])->name('api.v1.events.index');
    Route::post('events', [EventController::class, 'store'])->defaults('dryRunSafe', true)->name('api.v1.events.store');
    Route::get('events/{event}', [EventController::class, 'show'])->name('api.v1.events.show');
    Route::put('events/{event}', [EventController::class, 'update'])->defaults('dryRunSafe', true)->name('api.v1.events.update');
    Route::get('events/{event}/hub', [EventHubApiController::class, 'show'])->name('api.v1.events.hub.show');
    Route::put('events/{event}/hub', [EventHubApiController::class, 'update'])->defaults('dryRunSafe', true)->name('api.v1.events.hub.update');
    Route::put('events/{event}/venues/{venue}', [EventController::class, 'assignVenue'])->defaults('dryRunSafe', true)->name('api.v1.events.venues');
    Route::delete('events/{event}/venues/{venue}', [EventController::class, 'unassignVenue'])->defaults('dryRunSafe', true)->name('api.v1.events.venues.destroy');
    Route::post('imports/events', EventImportController::class)->middleware('api-import')->defaults('dryRunSafe', true)->name('api.v1.imports.events');

    Route::post('events/{event}:announce', [EventLifecycleApiController::class, 'announce'])->where('event', $key)->defaults('dryRunSafe', true)->name('api.v1.events.announce');
    Route::post('events/{event}:publish', [EventLifecycleApiController::class, 'publish'])->where('event', $key)->defaults('dryRunSafe', true)->name('api.v1.events.publish');
    Route::post('events/{event}:unpublish', [EventLifecycleApiController::class, 'unpublish'])->where('event', $key)->defaults('dryRunSafe', true)->name('api.v1.events.unpublish');
    Route::post('events/{event}:start', [EventLifecycleApiController::class, 'start'])->where('event', $key)->defaults('dryRunSafe', true)->name('api.v1.events.start');
    Route::post('events/{event}:undo-start', [EventLifecycleApiController::class, 'undoStart'])->where('event', $key)->defaults('dryRunSafe', true)->name('api.v1.events.undo-start');
    Route::post('events/{event}:conclude', [EventLifecycleApiController::class, 'conclude'])->where('event', $key)->defaults('dryRunSafe', true)->name('api.v1.events.conclude');
    Route::post('events/{event}:cancel', [EventLifecycleApiController::class, 'cancel'])->where('event', $key)->defaults('dryRunSafe', true)->name('api.v1.events.cancel');
    Route::post('events/{event}:archive', [EventLifecycleApiController::class, 'archive'])->where('event', $key)->defaults('dryRunSafe', true)->name('api.v1.events.archive');
});
