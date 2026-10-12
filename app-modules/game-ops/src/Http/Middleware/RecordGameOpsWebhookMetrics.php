<?php

declare(strict_types=1);

namespace Konventix\GameOps\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Konventix\GameOps\Metrics\GameOpsMetrics;
use Konventix\Platform\Observability\Metrics;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Counts every GameOps webhook (ADR-0059, spec §12). The source is the last
 * segment of the route name (`api.game-ops.webhooks.spawnpoint`). It sits
 * outside the throttle, so a refused burst counts as `throttled` (the throttle
 * answers by exception, which is counted before it is rethrown). An
 * accepted Spawnpoint delivery stamps the last-received time that
 * KonventixGameOpsSpawnpointSilent watches; the stamp is best effort and
 * never breaks the answer Spawnpoint is waiting for.
 */
final class RecordGameOpsWebhookMetrics
{
    public function handle(Request $request, Closure $next): Response
    {
        $source = Str::afterLast((string) $request->route()?->getName(), '.');

        try {
            $response = $next($request);
        } catch (Throwable $e) {
            // The throttle and `abort()` answer by exception, which the
            // handler turns into a response only after this middleware has
            // been unwound: count it here, then let it carry on.
            $this->count($source, match (true) {
                $e instanceof HttpExceptionInterface => $e->getStatusCode(),
                $e instanceof ValidationException => $e->status,
                default => 500,
            });

            throw $e;
        }

        $status = $response->getStatusCode();
        $outcome = $this->count($source, $status);

        if ($outcome === 'accepted' && $source === 'spawnpoint') {
            try {
                Cache::store((string) config('cache.persistent_store'))->forever(GameOpsMetrics::SPAWNPOINT_WEBHOOK_RECEIVED_KEY, now()->getTimestamp());
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $response;
    }

    private function count(string $source, int $status): string
    {
        $outcome = match (true) {
            $status < 300 => 'accepted',
            $status === 401, $status === 403 => 'rejected',
            $status === 410 => 'gone',
            $status === 429 => 'throttled',
            $status < 500 => 'invalid',
            default => 'error',
        };

        app(Metrics::class)->increment('game_ops_webhooks_total', ['source' => $source, 'outcome' => $outcome]);

        return $outcome;
    }
}
