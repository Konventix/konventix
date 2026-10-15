<?php

declare(strict_types=1);

/*
 * FAQ's operator-console routes. Loaded by the base ModuleServiceProvider
 * from `routes/admin/`, wrapped in `web`, the operator-host guard, `auth`, the
 * console scope and `can:platform.access-admin` — declare bare routes here,
 * never re-apply those.
 *
 * No `ensure-module` middleware: the admin host resolves no brand to gate on.
 */

use Illuminate\Support\Facades\Route;
use Konventix\Faq\Http\Controllers\Admin\FaqAdminController;
use Konventix\Faq\Http\Controllers\Admin\FaqEntryAdminController;
use Konventix\Faq\Http\Controllers\Admin\FaqPreviewController;

Route::get('/faq', [FaqAdminController::class, 'index'])->name('admin.faq.index');
Route::put('/faq/order', [FaqAdminController::class, 'reorder'])->name('admin.faq.order');
Route::post('/faq/preview', FaqPreviewController::class)->name('admin.faq.preview');
Route::get('/faq/categories/create', [FaqAdminController::class, 'create'])->name('admin.faq.categories.create');
Route::post('/faq/categories', [FaqAdminController::class, 'store'])->name('admin.faq.categories.store');

Route::whereUlid('category')->group(function (): void {
    Route::get('/faq/categories/{category}/edit', [FaqAdminController::class, 'edit'])->name('admin.faq.categories.edit');
    Route::put('/faq/categories/{category}', [FaqAdminController::class, 'update'])->name('admin.faq.categories.update');
    Route::delete('/faq/categories/{category}', [FaqAdminController::class, 'destroy'])->name('admin.faq.categories.destroy');
    Route::post('/faq/categories/{category}/publish', [FaqAdminController::class, 'publish'])->name('admin.faq.categories.publish');
    Route::delete('/faq/categories/{category}/publish', [FaqAdminController::class, 'unpublish'])->name('admin.faq.categories.unpublish');

    Route::put('/faq/categories/{category}/entries/order', [FaqEntryAdminController::class, 'reorder'])->name('admin.faq.entries.order');
    Route::get('/faq/categories/{category}/entries/create', [FaqEntryAdminController::class, 'create'])->name('admin.faq.entries.create');
    Route::post('/faq/categories/{category}/entries', [FaqEntryAdminController::class, 'store'])->name('admin.faq.entries.store');
});

Route::whereUlid('entry')->group(function (): void {
    Route::get('/faq/entries/{entry}/edit', [FaqEntryAdminController::class, 'edit'])->name('admin.faq.entries.edit');
    Route::put('/faq/entries/{entry}', [FaqEntryAdminController::class, 'update'])->name('admin.faq.entries.update');
    Route::delete('/faq/entries/{entry}', [FaqEntryAdminController::class, 'destroy'])->name('admin.faq.entries.destroy');
    Route::post('/faq/entries/{entry}/publish', [FaqEntryAdminController::class, 'publish'])->name('admin.faq.entries.publish');
    Route::delete('/faq/entries/{entry}/publish', [FaqEntryAdminController::class, 'unpublish'])->name('admin.faq.entries.unpublish');
});
