<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Konventix\Faq\Http\Controllers\HelpController;
use Konventix\Faq\Http\Controllers\LegacyHelpRedirectController;

/*
 * Routes owned by the FAQ module.
 *
 * This file lives in `routes/web/`, one level deeper than Laravel's default, on
 * purpose: InterNACHI/modular auto-requires every `routes/*.php` with no
 * middleware at all. From here, the module's ServiceProvider is the only thing
 * that loads it, and it always wraps these routes in the `web` group plus —
 * for gateable modules — `ensure-module:faq` (ADR-0003).
 *
 * So: declare bare routes here. Do not re-apply `web` or the module gate, and
 * never register these routes from routes/web.php.
 */

/*
 * Eventula's public help routes (src/app/Http/routes.php of Lan2Play/eventula-manager,
 * main, checked 2026-10-15): the only public one is `GET /help` ->
 * `HelpController@index`, one page with every category's entries. There is no
 * category URL and no entry URL; an entry is `<div id="{nice_name}">` on that
 * page, so `/help#{nice_name}` keeps working because the importer uses
 * `nice_name` as the slug. `/help/faq` is on the rollout checklist (the SX31
 * description), so `/help/{category}` and `/faq` redirect to the page; a
 * `/help/{category}/{entry}` route would never have existed and is not added.
 */
Route::get('/help', [HelpController::class, 'index'])->middleware('guest-page-cache:scope=faq')->name('faq.index');
Route::get('/faq', LegacyHelpRedirectController::class)->name('faq.legacy');
Route::get('/help/{categorySlug}', LegacyHelpRedirectController::class)
    ->where('categorySlug', '[a-z0-9-]+')->name('faq.legacy.category');
