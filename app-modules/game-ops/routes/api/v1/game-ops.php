<?php

declare(strict_types=1);

/*
 * GameOps' token API (ADR-0073, #686): the game catalogue and nothing else.
 * Loaded under `/v1` with the `api-v1` group, which resolves the host, the
 * token and `{brand}` (inside the token's console scope); a game below it is
 * read through the console's own `GamesQuery`, so another brand's game is a 404.
 *
 * Every write opts into `dryRun`: `SaveGame` and `RetireGame` write inside a
 * transaction the dry run rolls back, which also drops the announcement to
 * Competition and the audit entry. A `POST` takes an `Idempotency-Key`.
 *
 * Not here, on purpose: the connections (client ids, passwords and webhook
 * secrets; `TestConnection` calls out), the static servers (RCON and server
 * passwords) and the sessions (they spend real servers).
 */

use Illuminate\Support\Facades\Route;
use Konventix\GameOps\Http\Controllers\Api\GameApiController;

Route::prefix('brands/{brand}')->group(function (): void {
    Route::get('games', [GameApiController::class, 'index'])->name('api.v1.game-ops.games.index');
    Route::post('games', [GameApiController::class, 'store'])->defaults('dryRunSafe', true)->name('api.v1.game-ops.games.store');
    Route::get('games/{game}', [GameApiController::class, 'show'])->where('game', '[^/:]+')->name('api.v1.game-ops.games.show');
    Route::put('games/{game}', [GameApiController::class, 'update'])->where('game', '[^/:]+')->defaults('dryRunSafe', true)->name('api.v1.game-ops.games.update');
    Route::post('games/{game}:retire', [GameApiController::class, 'retire'])->where('game', '[^/:]+')->defaults('dryRunSafe', true)->name('api.v1.game-ops.games.retire');
});
