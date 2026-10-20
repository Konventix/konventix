<?php

declare(strict_types=1);

/*
| Gallery's dashboard card in the community zone (step-5 §6). Loaded under
| the admin host's middleware by the module provider; the controller
| dispatches its Query first (ADR-0015).
*/

use Illuminate\Support\Facades\Route;
use Konventix\Gallery\Http\Controllers\Admin\GalleryUploadsCardController;

Route::get('/dashboard/gallery/uploads', GalleryUploadsCardController::class)
    ->name('admin.dashboard.gallery.uploads');
