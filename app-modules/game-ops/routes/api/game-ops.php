<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Konventix\GameOps\Chat\Cs2LogSecret;
use Konventix\GameOps\Http\Controllers\Webhooks\Cs2LogWebhookController;
use Konventix\GameOps\Http\Controllers\Webhooks\MinecraftChatWebhookController;
use Konventix\GameOps\Http\Controllers\Webhooks\SpawnpointWebhookController;
use Konventix\GameOps\Http\Controllers\Webhooks\Tmt2WebhookController;
use Konventix\GameOps\Http\GameOpsWebhookThrottle;
use Konventix\GameOps\Http\Middleware\RecordGameOpsWebhookMetrics;

/*
 * GameOps' machine surface (spec §8): the three webhooks. No session, no
 * CSRF, no brand from the host, so the in-cluster Service hostname and
 * the public brand host both work. Each handler authenticates its sender
 * its own way: Spawnpoint by HMAC over the raw body, TMT2 (Task 22) by
 * the per-session token, the Minecraft chat plugin by a bearer token per server, a fun CS2 server's log by a secret in the URL.
 *
 * Bare routes only: ModuleServiceProvider applies the `api` group and the
 * `/api` prefix. Metrics before the throttle, so a 429 is counted.
 */
Route::prefix('game-ops/webhooks')
    ->middleware([RecordGameOpsWebhookMetrics::class, 'throttle:'.GameOpsWebhookThrottle::LIMITER])
    ->name('api.game-ops.webhooks.')
    ->group(function (): void {
        Route::post('spawnpoint', SpawnpointWebhookController::class)->name('spawnpoint');
        Route::post('tmt2/{session}', Tmt2WebhookController::class)->name('tmt2');
        // The Minecraft chat plugin (#760, D-GOP-21): bearer token per server.
        Route::post('minecraft/{server}', MinecraftChatWebhookController::class)->whereUlid('server')->name('minecraft');
        // A CS2 fun server's HTTP log (#760, D-GOP-27): CS2 sends no header, so the secret is in the URL.
        Route::post('cs2-log/{server}/{secret}', Cs2LogWebhookController::class)->whereUlid('server')->where('secret', Cs2LogSecret::PATTERN)->name('cs2-log');
    });
