<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Konventix\Platform\Http\Controllers\AnalyticsRelayController;
use Konventix\Platform\Http\Middleware\NoStoreResponses;

// The Plausible relay (#90, D-ANA-03, ADR-0101): `lean`, so no session, no
// cookies, no CSRF; the controller answers 404 unless analytics is on for the
// resolved brand. Unnamed on purpose: the page never builds these URLs (they
// are the constants `/site/s.js` and `/site/e`, the same as on the Konventix
// website), and a named GET would join the dry run's screens.
//
// The script is the one cacheable answer in the group (`lean` marks every
// response no-store), so it opts out; events stay no-store, and are limited
// per address, generously because a LAN party shares one.
Route::get('/site/s.js', [AnalyticsRelayController::class, 'script'])
    ->withoutMiddleware(NoStoreResponses::class);

Route::post('/site/e', [AnalyticsRelayController::class, 'event'])
    ->middleware('throttle:analytics-relay');
