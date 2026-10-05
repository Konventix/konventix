<?php

declare(strict_types=1);

/*
 * GameOps' operator-console routes (ADR-0029, design §11). Loaded by the
 * base ModuleServiceProvider from `routes/admin/`, wrapped in `web`, the
 * operator-host guard, `auth`, the console scope and
 * `can:platform.access-admin` — declare bare routes here, never re-apply
 * those.
 *
 * No `ensure-module` middleware: the admin host resolves no brand to gate
 * on. `ScopesToOperator` asks `ModuleGate::isActiveForBrand()` per
 * brand, and every read and write goes through the dispatcher (D-GOP-15).
 *
 * `{game}` is a ULID as a plain string: rows are loaded through
 * `GamesQuery`, never implicit binding.
 */

use Illuminate\Support\Facades\Route;
use Konventix\GameOps\Http\Controllers\Admin\ConnectionAdminController;
use Konventix\GameOps\Http\Controllers\Admin\GameAdminController;

Route::get('/game-ops/games', [GameAdminController::class, 'index'])->name('admin.game-ops.games.index');
Route::post('/game-ops/games', [GameAdminController::class, 'store'])->name('admin.game-ops.games.store');
Route::get('/game-ops/games/{game}/edit', [GameAdminController::class, 'edit'])->name('admin.game-ops.games.edit');
Route::put('/game-ops/games/{game}', [GameAdminController::class, 'update'])->name('admin.game-ops.games.update');
Route::post('/game-ops/games/{game}/retire', [GameAdminController::class, 'retire'])->name('admin.game-ops.games.retire');

// A brand's Spawnpoint and TMT2 connections (design §11 "Connections").
// `{brand}` is the brand's ULID, `{kind}` `spawnpoint` or `tmt2`.
Route::get('/game-ops/connections', [ConnectionAdminController::class, 'index'])->name('admin.game-ops.connections.index');
Route::put('/game-ops/connections/{brand}/{kind}', [ConnectionAdminController::class, 'update'])->name('admin.game-ops.connections.update');
