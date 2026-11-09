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
 * `{game}` and `{session}` are ULIDs as plain strings: rows are loaded
 * through `GamesQuery` and `SessionDetailQuery`, never implicit binding.
 */

use Illuminate\Support\Facades\Route;
use Konventix\GameOps\Actions\TestConnection;
use Konventix\GameOps\Http\Controllers\Admin\ConnectionAdminController;
use Konventix\GameOps\Http\Controllers\Admin\GameAdminController;
use Konventix\GameOps\Http\Controllers\Admin\MinecraftChatAdminController;
use Konventix\GameOps\Http\Controllers\Admin\SessionAdminController;
use Konventix\GameOps\Http\Controllers\Admin\StaticServerAdminController;

Route::get('/game-ops/games', [GameAdminController::class, 'index'])->name('admin.game-ops.games.index');
Route::post('/game-ops/games', [GameAdminController::class, 'store'])->name('admin.game-ops.games.store');
Route::get('/game-ops/games/{game}/edit', [GameAdminController::class, 'edit'])->name('admin.game-ops.games.edit');
Route::put('/game-ops/games/{game}', [GameAdminController::class, 'update'])->name('admin.game-ops.games.update');
Route::post('/game-ops/games/{game}/retire', [GameAdminController::class, 'retire'])->name('admin.game-ops.games.retire');

// A brand's Spawnpoint and TMT2 connections (design §11 "Connections").
// `{brand}` is the brand's ULID, `{kind}` `spawnpoint` or `tmt2`.
Route::get('/game-ops/connections', [ConnectionAdminController::class, 'index'])->name('admin.game-ops.connections.index');
Route::put('/game-ops/connections/{brand}/{kind}', [ConnectionAdminController::class, 'update'])->name('admin.game-ops.connections.update');

// "Test connection" for the kinds `TestConnection` supports (Spawnpoint now,
// TMT2 once its handler lands): the constraint reads the Action's own list.
Route::post('/game-ops/connections/{brand}/{kind}/test', [ConnectionAdminController::class, 'test'])
    ->whereIn('kind', TestConnection::testableKinds())
    ->name('admin.game-ops.connections.test');

// A brand's static server catalogue (spec B12, "Game servers"). `{server}` is a
// ULID, so a stray path segment is a route miss; rows load through
// `StaticServersQuery`, never implicit binding.
Route::get('/game-ops/servers', [StaticServerAdminController::class, 'index'])->name('admin.game-ops.servers.index');
Route::post('/game-ops/servers', [StaticServerAdminController::class, 'store'])->name('admin.game-ops.servers.store');

Route::whereUlid('server')->group(function (): void {
    Route::put('/game-ops/servers/{server}', [StaticServerAdminController::class, 'update'])->name('admin.game-ops.servers.update');
    Route::get('/game-ops/servers/{server}/history', [StaticServerAdminController::class, 'history'])->name('admin.game-ops.servers.history');
    Route::post('/game-ops/servers/{server}/toggle', [StaticServerAdminController::class, 'toggle'])->name('admin.game-ops.servers.toggle');
    Route::delete('/game-ops/servers/{server}', [StaticServerAdminController::class, 'destroy'])->name('admin.game-ops.servers.destroy');

    // A Minecraft server's chat (#760, D-GOP-21): the view (polled with a
    // partial reload), the plugin's token, the desk's reply, a hidden line.
    Route::get('/game-ops/servers/{server}/chat', [MinecraftChatAdminController::class, 'show'])->name('admin.game-ops.servers.chat');
    Route::post('/game-ops/servers/{server}/chat/token', [MinecraftChatAdminController::class, 'rotate'])->name('admin.game-ops.servers.chat.token');
    Route::post('/game-ops/servers/{server}/chat/reply', [MinecraftChatAdminController::class, 'reply'])->name('admin.game-ops.servers.chat.reply');
    Route::post('/game-ops/servers/{server}/chat/{line}/hide', [MinecraftChatAdminController::class, 'hide'])->whereUlid('line')->name('admin.game-ops.servers.chat.hide');
});

// The desk's sessions (design §11 "Sessions"): the list, one session and the
// buttons. `{session}` is a ULID, so a stray path segment is a route miss.
Route::get('/game-ops/sessions', [SessionAdminController::class, 'index'])->name('admin.game-ops.sessions.index');

Route::whereUlid('session')->group(function (): void {
    Route::get('/game-ops/sessions/{session}', [SessionAdminController::class, 'show'])->name('admin.game-ops.sessions.show');
    Route::post('/game-ops/sessions/{session}/start', [SessionAdminController::class, 'start'])->name('admin.game-ops.sessions.start');
    Route::post('/game-ops/sessions/{session}/retry', [SessionAdminController::class, 'retry'])->name('admin.game-ops.sessions.retry');
    Route::post('/game-ops/sessions/{session}/manual-server', [SessionAdminController::class, 'manualServer'])->name('admin.game-ops.sessions.manual-server');
    Route::post('/game-ops/sessions/{session}/configure-anyway', [SessionAdminController::class, 'configureAnyway'])->name('admin.game-ops.sessions.configure-anyway');
    Route::post('/game-ops/sessions/{session}/release', [SessionAdminController::class, 'release'])->name('admin.game-ops.sessions.release');
    Route::post('/game-ops/sessions/{session}/abandon', [SessionAdminController::class, 'abandon'])->name('admin.game-ops.sessions.abandon');
});
