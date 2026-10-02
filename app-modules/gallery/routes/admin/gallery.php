<?php

declare(strict_types=1);

/*
 * Gallery's operator-console routes. Loaded by the base ModuleServiceProvider
 * from `routes/admin/`, wrapped in `web`, the operator-host guard, `auth`, the
 * console scope and `can:platform.access-admin` — declare bare routes here,
 * never re-apply those.
 *
 * No `ensure-module` middleware: the admin host resolves no brand to gate on.
 */

use Illuminate\Support\Facades\Route;
use Konventix\Gallery\Http\Controllers\Admin\GalleryAdminController;
use Konventix\Gallery\Http\Controllers\Admin\GalleryChoicesController;
use Konventix\Gallery\Http\Controllers\Admin\GalleryImageAdminController;
use Konventix\Gallery\Http\Controllers\Admin\GalleryImagePreviewController;

Route::get('/galleries', [GalleryAdminController::class, 'index'])->name('admin.galleries.index');
Route::get('/galleries/choices', GalleryChoicesController::class)->name('admin.galleries.choices');
Route::get('/galleries/create', [GalleryAdminController::class, 'create'])->name('admin.galleries.create');
Route::post('/galleries', [GalleryAdminController::class, 'store'])->name('admin.galleries.store');

Route::get('/galleries/images/{image}/{variant}', GalleryImagePreviewController::class)
    ->whereUlid('image')
    ->whereIn('variant', ['thumb', 'large', 'original'])
    ->name('admin.galleries.images.preview');

Route::whereUlid('gallery')->group(function (): void {
    Route::get('/galleries/{gallery}/edit', [GalleryAdminController::class, 'edit'])->name('admin.galleries.edit');
    Route::put('/galleries/{gallery}', [GalleryAdminController::class, 'update'])->name('admin.galleries.update');
    Route::delete('/galleries/{gallery}', [GalleryAdminController::class, 'destroy'])->name('admin.galleries.destroy');
    Route::post('/galleries/{gallery}/publish', [GalleryAdminController::class, 'publish'])->name('admin.galleries.publish');
    Route::delete('/galleries/{gallery}/publish', [GalleryAdminController::class, 'unpublish'])->name('admin.galleries.unpublish');

    Route::get('/galleries/{gallery}/images', [GalleryImageAdminController::class, 'index'])->name('admin.galleries.images.index');
    Route::post('/galleries/{gallery}/images', [GalleryImageAdminController::class, 'store'])->name('admin.galleries.images.store');
    Route::put('/galleries/{gallery}/images/order', [GalleryImageAdminController::class, 'reorder'])->name('admin.galleries.images.reorder');
    Route::post('/galleries/{gallery}/images/remove', [GalleryImageAdminController::class, 'remove'])->name('admin.galleries.images.remove');
    Route::post('/galleries/{gallery}/images/move', [GalleryImageAdminController::class, 'move'])->name('admin.galleries.images.move');
    Route::patch('/galleries/{gallery}/images/{image}', [GalleryImageAdminController::class, 'update'])->whereUlid('image')->name('admin.galleries.images.update');
});
