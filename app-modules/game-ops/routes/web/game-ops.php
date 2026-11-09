<?php

declare(strict_types=1);

/*
 * Routes owned by the GameOps module.
 *
 * This file lives in `routes/web/`, one level deeper than Laravel's default, on
 * purpose: InterNACHI/modular auto-requires every `routes/*.php` with no
 * middleware at all. From here, the module's ServiceProvider is the only thing
 * that loads it, and it always wraps these routes in the `web` group plus —
 * for gateable modules — `ensure-module:game-ops` (ADR-0003).
 *
 * So: declare bare routes here. Do not re-apply `web` or the module gate, and
 * never register these routes from routes/web.php.
 */

use Illuminate\Support\Facades\Route;
use Konventix\GameOps\Http\Controllers\EventServersController;

/*
 * The player's server page of an event (#760, D-GOP-19). `{slug}` resolves
 * against GameOps' own `EventSummary` (Event's model is out of reach,
 * ADR-0004), the pattern `Str::slug()` produces. Reachable by anyone, but
 * `EventServersPage` shows a server only to a signed-in holder of a live
 * ticket for the event. Deliberately not behind `guest-page-cache`: the
 * answer depends on who asks. The JSON feed has its own named budget.
 */
Route::prefix('/events/{slug}/servers')
    ->where(['slug' => '[a-z0-9-]+'])
    ->group(function (): void {
        Route::get('/', [EventServersController::class, 'show'])->name('game-ops.event.servers');
        Route::get('/feed', [EventServersController::class, 'feed'])
            ->middleware('throttle:game-ops-servers')
            ->name('game-ops.event.servers.feed');
    });
