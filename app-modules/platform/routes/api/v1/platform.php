<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Konventix\Platform\Http\Controllers\Api\BackfillController;
use Konventix\Platform\Http\Controllers\Api\BrandController;
use Konventix\Platform\Http\Controllers\Api\FooterLinkController;
use Konventix\Platform\Http\Controllers\Api\ImportSummaryController;
use Konventix\Platform\Http\Controllers\Api\MediaController;
use Konventix\Platform\Http\Controllers\Api\OperatorController;
use Konventix\Platform\Http\Controllers\Api\RoleSyncController;
use Konventix\Platform\Http\Controllers\Api\StaticPageController;

Route::get('operator', OperatorController::class)->name('api.v1.operator');
Route::get('brands', [BrandController::class, 'index'])->name('api.v1.brands.index');

Route::prefix('brands/{brand}')->group(function (): void {
    Route::get('/', [BrandController::class, 'show'])->name('api.v1.brands.show');
    Route::post('roles:sync', RoleSyncController::class)->name('api.v1.brands.roles.sync');
    Route::post('backfills/{name}', BackfillController::class)->where('name', '[a-z:-]+')->name('api.v1.brands.backfills');
    Route::put('footer-links', FooterLinkController::class)->name('api.v1.brands.footer-links');
    Route::put('static-pages/{slug}', StaticPageController::class)->name('api.v1.brands.static-pages');
    Route::get('media', [MediaController::class, 'index'])->name('api.v1.brands.media');
    // A file is written to disk, so no dryRun (a rollback cannot unwrite it) and a limiter of its own.
    Route::post('media', [MediaController::class, 'store'])->middleware('throttle:api-upload')->name('api.v1.brands.media.store');
    Route::get('imports/summary', ImportSummaryController::class)->name('api.v1.imports.summary');
});
