<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Konventix\Platform\Http\Controllers\Api\ImportSummaryController;

Route::prefix('brands/{brand}')->group(function (): void {
    Route::get('imports/summary', ImportSummaryController::class)->name('api.v1.imports.summary');
});
