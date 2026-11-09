<?php

declare(strict_types=1);

/*
 * GameOps' token API (ADR-0073, #686, #751): the game catalogue, the desk's
 * sessions and the static server catalogue.
 * Loaded under `/v1` with the `api-v1` group, which resolves the host, the
 * token and `{brand}` (inside the token's console scope); a game below it is
 * read through the console's own `GamesQuery`, so another brand's game is a 404.
 *
 * Every write opts into `dryRun`: `SaveGame` and `RetireGame` write inside a
 * transaction the dry run rolls back, which also drops the announcement to
 * Competition and the audit entry. A `POST` takes an `Idempotency-Key`.
 *
 * Sessions (#751) are read through the console's `SessionsQuery` and
 * `SessionDetailQuery`, and the six buttons are the console's own Actions. They
 * spend real servers: none is `dryRunSafe` and none is an MCP tool. The static
 * servers' writes are database only, so they are `dryRunSafe`, and also no tool
 * (they take RCON and server passwords, which are write-only everywhere).
 *
 * Not here, on purpose: the connections (client ids, passwords and webhook
 * secrets; `TestConnection` calls out).
 */

use Illuminate\Support\Facades\Route;
use Konventix\GameOps\Http\Controllers\Api\GameApiController;
use Konventix\GameOps\Http\Controllers\Api\SessionApiController;
use Konventix\GameOps\Http\Controllers\Api\StaticServerApiController;

Route::prefix('brands/{brand}')->group(function (): void {
    Route::get('games', [GameApiController::class, 'index'])->name('api.v1.game-ops.games.index');
    Route::post('games', [GameApiController::class, 'store'])->defaults('dryRunSafe', true)->name('api.v1.game-ops.games.store');
    Route::get('games/{game}', [GameApiController::class, 'show'])->where('game', '[^/:]+')->name('api.v1.game-ops.games.show');
    Route::put('games/{game}', [GameApiController::class, 'update'])->where('game', '[^/:]+')->defaults('dryRunSafe', true)->name('api.v1.game-ops.games.update');
    Route::post('games/{game}:retire', [GameApiController::class, 'retire'])->where('game', '[^/:]+')->defaults('dryRunSafe', true)->name('api.v1.game-ops.games.retire');

    Route::get('sessions', [SessionApiController::class, 'index'])->name('api.v1.game-ops.sessions.index');
    Route::get('sessions/{session}', [SessionApiController::class, 'show'])->where('session', '[^/:]+')->name('api.v1.game-ops.sessions.show');
    Route::post('sessions/{session}:start', [SessionApiController::class, 'start'])->where('session', '[^/:]+')->name('api.v1.game-ops.sessions.start');
    Route::post('sessions/{session}:retry', [SessionApiController::class, 'retry'])->where('session', '[^/:]+')->name('api.v1.game-ops.sessions.retry');
    Route::post('sessions/{session}:manual-server', [SessionApiController::class, 'manualServer'])->where('session', '[^/:]+')->name('api.v1.game-ops.sessions.manual-server');
    Route::post('sessions/{session}:configure-anyway', [SessionApiController::class, 'configureAnyway'])->where('session', '[^/:]+')->name('api.v1.game-ops.sessions.configure-anyway');
    Route::post('sessions/{session}:release', [SessionApiController::class, 'release'])->where('session', '[^/:]+')->name('api.v1.game-ops.sessions.release');
    Route::post('sessions/{session}:abandon', [SessionApiController::class, 'abandon'])->where('session', '[^/:]+')->name('api.v1.game-ops.sessions.abandon');

    Route::get('servers', [StaticServerApiController::class, 'index'])->name('api.v1.game-ops.servers.index');
    Route::post('servers', [StaticServerApiController::class, 'store'])->defaults('dryRunSafe', true)->name('api.v1.game-ops.servers.store');
    Route::get('servers/{server}', [StaticServerApiController::class, 'show'])->where('server', '[^/:]+')->name('api.v1.game-ops.servers.show');
    Route::get('servers/{server}/history', [StaticServerApiController::class, 'history'])->where('server', '[^/:]+')->name('api.v1.game-ops.servers.history');
    Route::put('servers/{server}', [StaticServerApiController::class, 'update'])->where('server', '[^/:]+')->defaults('dryRunSafe', true)->name('api.v1.game-ops.servers.update');
    Route::post('servers/{server}:toggle', [StaticServerApiController::class, 'toggle'])->where('server', '[^/:]+')->defaults('dryRunSafe', true)->name('api.v1.game-ops.servers.toggle');
    Route::delete('servers/{server}', [StaticServerApiController::class, 'destroy'])->where('server', '[^/:]+')->defaults('dryRunSafe', true)->name('api.v1.game-ops.servers.destroy');
});
