<?php

declare(strict_types=1);

namespace Konventix\GameOps\Metrics;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Konventix\GameOps\Enums\ConnectionKind;
use Konventix\GameOps\Enums\DeploymentProvider;
use Konventix\GameOps\Enums\DeploymentState;
use Konventix\GameOps\Enums\MatchSessionState;
use Konventix\GameOps\Models\Deployment;
use Konventix\GameOps\Models\GameOpsConnection;
use Konventix\GameOps\Models\MatchSession;
use Konventix\GameOps\Sessions\LeadFloor;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Observability\GaugeSnapshots;
use Spatie\Prometheus\Collectors\Collector;
use Spatie\Prometheus\Facades\Prometheus;

/**
 * Gauges (ADR-0059, spec §12, 0.24.2 E22). The session gauges run in
 * `metrics:snapshot` (`GaugeSnapshots`), the webhook one at scrape time, outside any brand context: every query escapes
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
    /** @var list<string> */
    private const PROVISIONERS = ['spawnpoint', 'static', 'manual', 'none'];

    public function register(): void
    {
        $snapshots = app(GaugeSnapshots::class);
        $snapshots->define('game-ops', fn (): array => [
            'game_ops_sessions' => $this->sessionRows(),
            'game_ops_sessions_unhealthy' => $this->unhealthyRows(),
            'game_ops_sessions_overdue' => $this->overdueRows(),
        ]);

        Prometheus::addGauge('GameOps sessions')
            ->name('game_ops_sessions')
            ->labels(['brand', 'state', 'provisioner'])
            ->helpText('Match sessions by state and by where their server came from (spawnpoint, static, manual, none), non-terminal states only, every brand.')
            ->value($snapshots->reader('game-ops', 'game_ops_sessions'));

        Prometheus::addGauge('GameOps sessions unhealthy')
            ->name('game_ops_sessions_unhealthy')
            ->label('brand')
            ->helpText('Live match sessions TMT2 has not been heard from for longer than the threshold (D-GOP-03).')
            ->value($snapshots->reader('game-ops', 'game_ops_sessions_unhealthy'));

        Prometheus::addGauge('GameOps sessions overdue')
            ->name('game_ops_sessions_overdue')
            ->labels(['brand', 'state'])
            ->helpText('Match sessions more than the grace past their scheduled time that are still waiting, provisioning or configuring: the match should be running and has no server (C4). A waiting session counts only while the lead tick would still lease it (not past the lead floor). Every brand and state, zero included.')
            ->value($snapshots->reader('game-ops', 'game_ops_sessions_overdue'));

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

    /**
     * One row per brand, state and provisioner, zero included. The provisioner
     * is the origin of the session's *current* deployment (the same pick as
     * `MatchSession::currentDeployment()`): `spawnpoint` for a lease, `static`
     * for a catalogue server the desk attached, `manual` for a hand-typed one,
     * `none` while no deployment holds or awaits a server. Only `spawnpoint`
     * sessions can ever receive a Spawnpoint webhook, which is what
     * KonventixGameOpsSpawnpointSilent needs to tell apart (#645).
     *
     * @return list<array{0: float, 1: list<string>}>
     */
    private function sessionRows(): array
    {
        $current = Deployment::withoutBrandScope()
            ->toBase()
            ->select('id')
            ->whereColumn('match_session_id', 'game_ops_match_sessions.id')
            ->whereIn('state', [DeploymentState::Requested->value, DeploymentState::Allocating->value, DeploymentState::Ready->value, DeploymentState::InUse->value])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(1);

        $counts = [];

        foreach (MatchSession::withoutBrandScope()
            ->toBase()
            ->leftJoin('game_ops_deployments as d', function ($join) use ($current): void {
                $join->whereRaw('d.id = ('.$current->toSql().')', $current->getBindings());
            })
            ->whereIn('game_ops_match_sessions.state', GameOpsMetrics::GAUGE_STATES)
            ->selectRaw(
                "game_ops_match_sessions.brand_id, game_ops_match_sessions.state, case when d.id is null then 'none' when d.provider = ? then 'spawnpoint' when d.static_server_id is not null then 'static' else 'manual' end as provisioner, count(*) as aggregate",
                [DeploymentProvider::Spawnpoint->value],
            )
            ->groupBy('game_ops_match_sessions.brand_id', 'game_ops_match_sessions.state', 'provisioner')
            ->get() as $row) {
            $counts[$row->brand_id.'|'.$row->state.'|'.$row->provisioner] = (int) $row->aggregate;
        }

        $rows = [];

        foreach (Brand::query()->pluck('slug', 'id') as $brandId => $slug) {
            foreach (GameOpsMetrics::GAUGE_STATES as $state) {
                foreach (self::PROVISIONERS as $provisioner) {
                    $rows[] = [(float) ($counts[$brandId.'|'.$state.'|'.$provisioner] ?? 0), [(string) $slug, $state, $provisioner]];
                }
            }
        }

        return $rows;
    }

    /**
     * @return list<array{0: float, 1: list<string>}>
     */
    private function unhealthyRows(): array
    {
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
    }

    /**
     * Sessions past `scheduled_at` plus `overdue_grace_minutes` that are not
     * live yet (C4, RUN-04, RUN-08), by state, every brand, zero included.
     * A `waiting` session past the lead floor (`LeadFloor::passed()`) is left
     * out: the tick will never lease it, the session page says so, and a
     * stale leftover must not keep the alert firing after an event.
     *
     * @return list<array{0: float, 1: list<string>}>
     */
    private function overdueRows(): array
    {
        $now = CarbonImmutable::now();
        $floor = LeadFloor::cutoff($now);

        $counts = MatchSession::withoutBrandScope()
            ->toBase()
            ->whereIn('state', GameOpsMetrics::OVERDUE_STATES)
            ->where('scheduled_at', '<=', $now->subMinutes(max(0, (int) config('game-ops.overdue_grace_minutes', 5))))
            ->when($floor !== null, fn ($query) => $query->where(fn ($current) => $current
                ->where('state', '!=', MatchSessionState::Waiting->value)
                ->orWhere('scheduled_at', '>=', $floor)
                ->orWhere('updated_at', '>=', $floor)))
            ->selectRaw('brand_id, state, count(*) as aggregate')
            ->groupBy('brand_id', 'state')
            ->get()
            ->mapWithKeys(static fn (object $row): array => [$row->brand_id.'|'.$row->state => (int) $row->aggregate])
            ->all();

        $rows = [];

        foreach (Brand::query()->pluck('slug', 'id') as $brandId => $slug) {
            foreach (GameOpsMetrics::OVERDUE_STATES as $state) {
                $rows[] = [(float) ($counts[$brandId.'|'.$state] ?? 0), [(string) $slug, $state]];
            }
        }

        return $rows;
    }

    private function spawnpointWebhookConfigured(): bool
    {
        return GameOpsConnection::withoutBrandScope()
            ->where('kind', ConnectionKind::Spawnpoint->value)
            ->get()
            ->contains(static fn (GameOpsConnection $connection): bool => $connection->hasSecret('webhook_hmac'));
    }
}
