<?php

declare(strict_types=1);

namespace Konventix\GameOps\Listeners\Metrics;

use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Http\Client\Request;
use Konventix\GameOps\Metrics\GameOpsMetrics;
use Konventix\Platform\Observability\Metrics;

/**
 * Counts calls to Spawnpoint, Authentik and TMT2 (spec §12) from Laravel's
 * own Http client events. Only requests a GameOps driver marked with
 * `GameOpsMetrics::PROVIDER_ATTRIBUTE` count; every other outbound call in
 * the application passes through untouched. Reads the status and nothing
 * else — never a body, never a header.
 */
final class RecordProviderCalls
{
    public function handleResponse(ResponseReceived $event): void
    {
        $provider = $this->providerOf($event->request);

        if ($provider === null) {
            return;
        }

        $status = $event->response->status();

        $this->record($provider, match (true) {
            $status < 400 => 'ok',
            $status < 500 => 'client_error',
            default => 'server_error',
        });
    }

    public function handleConnectionFailed(ConnectionFailed $event): void
    {
        $provider = $this->providerOf($event->request);

        if ($provider !== null) {
            $this->record($provider, 'unreachable');
        }
    }

    private function providerOf(Request $request): ?string
    {
        $provider = $request->attributes()[GameOpsMetrics::PROVIDER_ATTRIBUTE] ?? null;

        return in_array($provider, GameOpsMetrics::PROVIDERS, true) ? $provider : null;
    }

    private function record(string $provider, string $outcome): void
    {
        app(Metrics::class)->increment('game_ops_provider_calls_total', ['provider' => $provider, 'outcome' => $outcome]);
    }
}
