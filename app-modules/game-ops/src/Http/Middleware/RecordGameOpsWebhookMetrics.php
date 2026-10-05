<?php

declare(strict_types=1);

namespace Konventix\GameOps\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Konventix\GameOps\Metrics\GameOpsMetrics;
use Konventix\Platform\Observability\Metrics;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Counts every GameOps webhook (ADR-0059, spec §12). The source is the last
 * segment of the route name (`api.game-ops.webhooks.spawnpoint`). It sits
 * outside the throttle, so a refused burst counts as `throttled`. An
 * accepted Spawnpoint delivery stamps the last-received time that
 * KonventixGameOpsSpawnpointSilent watches; the stamp is best effort and
 * never breaks the answer Spawnpoint is waiting for.
 */
final class RecordGameOpsWebhookMetrics
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $source = Str::afterLast((string) $request->route()?->getName(), '.');
        $status = $response->getStatusCode();

        $outcome = match (true) {
            $status < 300 => 'accepted',
            $status === 401, $status === 403 => 'rejected',
            $status === 410 => 'gone',
            $status === 429 => 'throttled',
            $status < 500 => 'invalid',
            default => 'error',
        };

        app(Metrics::class)->increment('game_ops_webhooks_total', ['source' => $source, 'outcome' => $outcome]);

        if ($outcome === 'accepted' && $source === 'spawnpoint') {
            try {
                Cache::forever(GameOpsMetrics::SPAWNPOINT_WEBHOOK_RECEIVED_KEY, now()->getTimestamp());
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $response;
    }
}
