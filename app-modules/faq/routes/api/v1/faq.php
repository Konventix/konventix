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

    // The rest is by id (#750), the console's own Actions; a state change is a colon (D-V1-01).
    Route::put('categories/order', [FaqCategoryApiController::class, 'reorder'])->defaults('dryRunSafe', true)->name('api.v1.faq.categories.order');

    Route::whereUlid('category')->group(function (): void {
        Route::put('categories/{category}', [FaqCategoryApiController::class, 'update'])->defaults('dryRunSafe', true)->name('api.v1.faq.categories.update');
        Route::delete('categories/{category}', [FaqCategoryApiController::class, 'destroy'])->defaults('dryRunSafe', true)->name('api.v1.faq.categories.destroy');
        Route::post('categories/{category}:publish', [FaqCategoryApiController::class, 'publish'])->defaults('dryRunSafe', true)->name('api.v1.faq.categories.publish');
        Route::post('categories/{category}:unpublish', [FaqCategoryApiController::class, 'unpublish'])->defaults('dryRunSafe', true)->name('api.v1.faq.categories.unpublish');
        Route::put('categories/{category}/entries/order', [FaqEntryApiController::class, 'reorder'])->defaults('dryRunSafe', true)->name('api.v1.faq.entries.order');
    });

    Route::whereUlid('entry')->group(function (): void {
        Route::put('entries/{entry}', [FaqEntryApiController::class, 'update'])->defaults('dryRunSafe', true)->name('api.v1.faq.entries.update');
        Route::delete('entries/{entry}', [FaqEntryApiController::class, 'destroy'])->defaults('dryRunSafe', true)->name('api.v1.faq.entries.destroy');
        Route::post('entries/{entry}:publish', [FaqEntryApiController::class, 'publish'])->defaults('dryRunSafe', true)->name('api.v1.faq.entries.publish');
        Route::post('entries/{entry}:unpublish', [FaqEntryApiController::class, 'unpublish'])->defaults('dryRunSafe', true)->name('api.v1.faq.entries.unpublish');
    });
});
