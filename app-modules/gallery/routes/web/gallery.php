<?php

declare(strict_types=1);

/*
 * Routes owned by the Gallery module.
 *
 * This file lives in `routes/web/`, one level deeper than Laravel's default, on
 * purpose: InterNACHI/modular auto-requires every `routes/*.php` with no
 * middleware at all. From here, the module's ServiceProvider is the only thing
 * that loads it, and it always wraps these routes in the `web` group plus —
 * for gateable modules — `ensure-module:gallery` (ADR-0003).
 *
 * So: declare bare routes here. Do not re-apply `web` or the module gate, and
 * never register these routes from routes/web.php.
 */

use Illuminate\Support\Facades\Route;
use Konventix\Gallery\Http\Controllers\GalleryController;
use Konventix\Gallery\Http\Controllers\GalleryMediaController;
use Konventix\Gallery\Media\GalleryVariants;

Route::get('/gallery/media/{image}/{variant}', GalleryMediaController::class)
    ->whereUlid('image')
    ->whereIn('variant', [GalleryVariants::THUMB, GalleryVariants::LARGE])
    ->name('gallery.media');

Route::get('/gallery', [GalleryController::class, 'index'])->middleware('guest-page-cache:page')->name('gallery.index');
Route::get('/gallery/{slug}/images', [GalleryController::class, 'images'])->where('slug', '(?!media$)[a-z0-9-]+')->name('gallery.images');
Route::get('/gallery/{slug}/{image?}', [GalleryController::class, 'show'])->where('slug', '(?!media$)[a-z0-9-]+')->whereUlid('image')->middleware('guest-page-cache')->name('gallery.show');
