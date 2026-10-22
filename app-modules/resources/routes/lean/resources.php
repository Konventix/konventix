<?php

declare(strict_types=1);

/*
 * Stateless, brand-resolved routes of the Resources module (the `lean` group:
 * no session, CSRF, Inertia or locale; the module gate comes from the
 * provider). Loaded only by ResourcesServiceProvider, like the other route
 * directories — declare bare routes here.
 */

use Illuminate\Support\Facades\Route;
use Konventix\Platform\Http\Middleware\NoStoreResponses;
use Konventix\Resources\Http\Controllers\PublicSeatplanController;

// The public seat plan (D-RES-07): the plan and its occupancy for anybody on
// the brand's host. Unlike the waiting room's poll these are the same for
// every viewer, so they opt out of the group's `no-store` and say how long a
// browser or a proxy may keep them (PublicSeatplanController).
Route::get('/seatplans/{event}/{plan}', [PublicSeatplanController::class, 'plan'])
    ->whereUlid(['event', 'plan'])
    ->withoutMiddleware(NoStoreResponses::class)
    ->name('resources.public-seatplan.plan');

Route::get('/seatplans/{event}/{plan}/occupancy', [PublicSeatplanController::class, 'occupancy'])
    ->whereUlid(['event', 'plan'])
    ->withoutMiddleware(NoStoreResponses::class)
    ->name('resources.public-seatplan.occupancy');
