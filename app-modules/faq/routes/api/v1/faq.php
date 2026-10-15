<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Konventix\Faq\Http\Controllers\Api\FaqCategoryApiController;
use Konventix\Faq\Http\Controllers\Api\FaqEntryApiController;

// Brand-scoped like every other /v1 importer (`ResolveApiBrand` resolves `{brand}`
// inside the token's console scope). The POSTs upsert by `reference`.
Route::prefix('brands/{brand}/faq')->group(function (): void {
    Route::get('categories', [FaqCategoryApiController::class, 'index'])->name('api.v1.faq.categories.index');
    Route::post('categories', [FaqCategoryApiController::class, 'store'])->defaults('dryRunSafe', true)->name('api.v1.faq.categories.store');
    Route::get('entries', [FaqEntryApiController::class, 'index'])->name('api.v1.faq.entries.index');
    Route::post('entries', [FaqEntryApiController::class, 'store'])->defaults('dryRunSafe', true)->name('api.v1.faq.entries.store');
});
