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
use Konventix\Gallery\Http\Controllers\Admin\GalleryImageAdminController;
use Konventix\Gallery\Http\Controllers\Admin\GalleryImagePreviewController;

Route::get('/galleries/images/{image}/{variant}', GalleryImagePreviewController::class)
    ->whereUlid('image')
    ->whereIn('variant', ['thumb', 'large', 'original'])
    ->name('admin.galleries.images.preview');

Route::post('/galleries/{gallery}/images', [GalleryImageAdminController::class, 'store'])
    ->whereUlid('gallery')
    ->name('admin.galleries.images.store');
