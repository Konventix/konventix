<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Konventix\GameOps\Http\Controllers\Webhooks\SpawnpointWebhookController;
use Konventix\GameOps\Http\Controllers\Webhooks\Tmt2WebhookController;
use Konventix\GameOps\Http\GameOpsWebhookThrottle;
use Konventix\GameOps\Http\Middleware\RecordGameOpsWebhookMetrics;

/*
 * GameOps' machine surface (spec §8): the two webhooks. No session, no
 * CSRF, no brand from the host, so the in-cluster Service hostname and
 * the public brand host both work. Each handler authenticates its sender
 * its own way: Spawnpoint by HMAC over the raw body, TMT2 (Task 22) by
 * the per-session token.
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
    });
