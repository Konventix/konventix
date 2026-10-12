<?php

declare(strict_types=1);

/*
 * Routes owned by the Content module.
 *
 * This file lives in `routes/web/`, one level deeper than Laravel's default, on
 * purpose: InterNACHI/modular auto-requires every `routes/*.php` with no
 * middleware at all. From here, the module's ServiceProvider is the only thing
 * that loads it, and it always wraps these routes in the `web` group plus —
 * for gateable modules — `ensure-module:content` (ADR-0003).
 *
 * So: declare bare routes here. Do not re-apply `web` or the module gate, and
 * never register these routes from routes/web.php.
 */

use Illuminate\Support\Facades\Route;
use Konventix\Content\Http\Controllers\ContentController;

// The reader's surface, on the brand's own domain. `{slug}` is bound by hand
// rather than by `{entry:slug}`: the controllers must apply the live-and-
// audience rules before an entry exists as far as a reader is concerned, and
// implicit binding would resolve a draft first and 403 it afterwards.
Route::get('/news', [ContentController::class, 'index'])->middleware('guest-page-cache:page')->name('content.index');
Route::get('/news/{slug}', [ContentController::class, 'show'])->middleware('guest-page-cache')->name('content.show');

// The urgent-announcement feed the site-wide banner polls once per page load.
Route::get('/announcements', [ContentController::class, 'announcements'])->middleware('guest-page-cache')->name('content.announcements');
