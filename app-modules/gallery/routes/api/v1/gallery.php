<?php

declare(strict_types=1);

/*
 * Gallery's token API (ADR-0073, #685): the console's routes
 * (`routes/admin/gallery.php`) over the same Queries and Actions. Loaded under
 * `/v1` with the `api-v1` group, which resolves the host, the token and
 * `{brand}` (inside the token's console scope); a gallery or image below it is
 * a ULID read through the same finders as the console, so another brand's row
 * is a 404.
 *
 * Every write opts into `dryRun`: the Actions write inside a transaction the
 * dry run rolls back, which also drops what they queue after commit (the
 * re-keying of files, the deletion of removed files) and their audit entry.
 * A `POST` takes an `Idempotency-Key`.
 *
 * Not here, on purpose: uploading images. They allow 30 MB with their own
 * format rules (`UploadGalleryImage`), more than the API ingress carries.
 */

use Illuminate\Support\Facades\Route;
use Konventix\Gallery\Http\Controllers\Api\GalleryApiController;
use Konventix\Gallery\Http\Controllers\Api\GalleryImageApiController;

Route::prefix('brands/{brand}')->group(function (): void {
    Route::get('galleries', [GalleryApiController::class, 'index'])->name('api.v1.gallery.galleries.index');
    Route::post('galleries', [GalleryApiController::class, 'store'])->defaults('dryRunSafe', true)->name('api.v1.gallery.galleries.store');
    Route::get('galleries/{gallery}', [GalleryApiController::class, 'show'])->where('gallery', '[^/:]+')->name('api.v1.gallery.galleries.show');
    Route::put('galleries/{gallery}', [GalleryApiController::class, 'update'])->where('gallery', '[^/:]+')->defaults('dryRunSafe', true)->name('api.v1.gallery.galleries.update');
    Route::delete('galleries/{gallery}', [GalleryApiController::class, 'destroy'])->where('gallery', '[^/:]+')->defaults('dryRunSafe', true)->name('api.v1.gallery.galleries.destroy');
    Route::post('galleries/{gallery}:publish', [GalleryApiController::class, 'publish'])->where('gallery', '[^/:]+')->defaults('dryRunSafe', true)->name('api.v1.gallery.galleries.publish');
    Route::post('galleries/{gallery}:unpublish', [GalleryApiController::class, 'unpublish'])->where('gallery', '[^/:]+')->defaults('dryRunSafe', true)->name('api.v1.gallery.galleries.unpublish');

    Route::get('galleries/{gallery}/images', [GalleryImageApiController::class, 'index'])->where('gallery', '[^/:]+')->defaults('personalData', true)->name('api.v1.gallery.images.index');
    Route::put('galleries/{gallery}/images/order', [GalleryImageApiController::class, 'reorder'])->where('gallery', '[^/:]+')->defaults('dryRunSafe', true)->name('api.v1.gallery.images.reorder');
    Route::post('galleries/{gallery}/images:move', [GalleryImageApiController::class, 'move'])->where('gallery', '[^/:]+')->defaults('dryRunSafe', true)->name('api.v1.gallery.images.move');
    Route::post('galleries/{gallery}/images:remove', [GalleryImageApiController::class, 'remove'])->where('gallery', '[^/:]+')->defaults('dryRunSafe', true)->name('api.v1.gallery.images.remove');
    Route::put('galleries/{gallery}/images/{image}', [GalleryImageApiController::class, 'update'])->where('gallery', '[^/:]+')->whereUlid('image')->defaults('dryRunSafe', true)->name('api.v1.gallery.images.update');
});
