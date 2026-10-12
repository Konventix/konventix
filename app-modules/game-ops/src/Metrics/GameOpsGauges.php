<?php

declare(strict_types=1);

namespace Konventix\GameOps\Metrics;

use Illuminate\Support\Facades\Cache;
use Konventix\GameOps\Enums\ConnectionKind;
use Konventix\GameOps\Enums\MatchSessionState;
use Konventix\GameOps\Models\GameOpsConnection;
use Konventix\GameOps\Models\MatchSession;
use Konventix\Platform\Models\Brand;
use Spatie\Prometheus\Collectors\Collector;
use Spatie\Prometheus\Facades\Prometheus;

/**
 * Scrape-time gauges (ADR-0059, spec §12). Each closure runs when
 * `/metrics` is rendered, outside any brand context: every query escapes
 * `BrandScope` and groups by brand itself.
 *
 * **Every brand gets a row, zero included** — the lesson `CommerceGauges`
 * and `CompetitionGauges` paid for: a gauge that only reported brands with
 * something to report would leave the last non-zero value standing and keep
 * KonventixGameOpsSessionsUnhealthy firing after the desk dealt with it.
 *
 * The webhook timestamp reports only where a Spawnpoint connection has a
 * webhook secret: an instance that runs on reconcile alone (spec §8.4) never
 * receives a webhook, and a seeded row there would trip the silence alert
 * forever. Where it reports, a source not heard from since the deploy reads
 * as the first scrape (the seed, refreshed by each scrape and
 * expiring a day after the gauge last reported).
 */
final class GameOpsGauges implements Collector
{
    public function register(): void
    {
        Prometheus::addGauge('GameOps sessions')
            ->name('game_ops_sessions')
            ->labels(['brand', 'state'])
            ->helpText('Match sessions by state, non-terminal states only, every brand.')
            ->value(function (): array {
                $counts = [];

                foreach (MatchSession::withoutBrandScope()
                    ->toBase()
                    ->whereIn('state', GameOpsMetrics::GAUGE_STATES)
                    ->selectRaw('brand_id, state, count(*) as aggregate')
                    ->groupBy('brand_id', 'state')
                    ->get() as $row) {
                    $counts[$row->brand_id.'|'.$row->state] = (int) $row->aggregate;
                }

                $rows = [];

                foreach (Brand::query()->pluck('slug', 'id') as $brandId => $slug) {
                    foreach (GameOpsMetrics::GAUGE_STATES as $state) {
                        $rows[] = [(float) ($counts[$brandId.'|'.$state] ?? 0), [(string) $slug, $state]];
                    }
                }

                return $rows;
            });

        Prometheus::addGauge('GameOps sessions unhealthy')
            ->name('game_ops_sessions_unhealthy')
            ->label('brand')
            ->helpText('Live match sessions TMT2 has not been heard from for longer than the threshold (D-GOP-03).')
            ->value(function (): array {
                $counts = MatchSession::withoutBrandScope()
                    ->toBase()
                    ->where('state', MatchSessionState::Live->value)
                    ->whereNotNull('unhealthy_since')
                    ->selectRaw('brand_id, count(*) as aggregate')
                    ->groupBy('brand_id')
                    ->pluck('aggregate', 'brand_id')
                    ->all();

                $rows = [];

                foreach (Brand::query()->pluck('slug', 'id') as $brandId => $slug) {
                    $rows[] = [(float) ($counts[$brandId] ?? 0), [(string) $slug]];
                }

                return $rows;
            });

        Prometheus::addGauge('GameOps webhook last received')
            ->name('game_ops_webhook_last_received_timestamp_seconds')
            ->label('source')
            ->helpText('When a Spawnpoint webhook last arrived; seeded with the first scrape after deploy. Only on the instance Spawnpoint posts to.')
            ->value(function (): array {
                if (! $this->spawnpointWebhookConfigured()) {
                    return [];
                }

                // Kept alive by every scrape, so it lapses only a day after the
                // gauge stopped reporting (the HMAC was removed): re-adding one
                // months later starts a fresh clock instead of an ancient one.
                // On the persistent store, like the middleware's stamp: an
                // evicted key would restart the clock (0.24.0 spec §3).
                $store = Cache::store((string) config('cache.persistent_store'));
                $seededAt = (int) ($store->get(GameOpsMetrics::SPAWNPOINT_WEBHOOK_SEEDED_KEY) ?? now()->getTimestamp());
                $store->put(GameOpsMetrics::SPAWNPOINT_WEBHOOK_SEEDED_KEY, $seededAt, now()->addDay());

                return [[(float) ($store->get(GameOpsMetrics::SPAWNPOINT_WEBHOOK_RECEIVED_KEY) ?? $seededAt), ['spawnpoint']]];
            });
    }

    private function spawnpointWebhookConfigured(): bool
    {
        return GameOpsConnection::withoutBrandScope()
            ->where('kind', ConnectionKind::Spawnpoint->value)
            ->get()
            ->contains(static fn (GameOpsConnection $connection): bool => $connection->hasSecret('webhook_hmac'));
    }
}
