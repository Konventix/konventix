<?php

declare(strict_types=1);

namespace Konventix\GameOps\Status;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Konventix\GameOps\Data\ServerStatusData;
use Konventix\GameOps\Models\Deployment;
use Konventix\GameOps\Models\ServerSample;
use Konventix\GameOps\Models\StaticServer;
use Konventix\GameOps\Providers\GameOpsServiceProvider;
use Konventix\GameOps\Servers\ProbeTarget;
use Konventix\Platform\Brands\BrandSlugs;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Observability\Metrics;

/**
 * One poll round (#760, D-GOP-20): ask the source for the current targets,
 * drop those of a brand with GameOps off (the scheduler has no brand, so the
 * gate is asked per brand), probe them all at once, put each answer in the
 * cache and write the minute's sample. Counts every probe by kind and
 * outcome and times the round (ADR-0059), so a dead server or a broken
 * route shows in Grafana.
 */
final class ServerStatusPoll
{
    public function __construct(
        private readonly ProbeTargetSource $source,
        private readonly ProbeRound $round,
        private readonly ServerStatusStore $store,
        private readonly ModuleGate $gate,
        private readonly Metrics $metrics,
    ) {}

    /** The number of servers probed. */
    public function run(): int
    {
        $targets = $this->source->targets();

        if ($targets === []) {
            return 0;
        }

        $brands = $this->brandsOf($targets);

        /** @var array<string, bool> $active */
        $active = [];
        $probe = [];

        foreach ($targets as $target) {
            $brandId = $brands[ProbeRound::key($target)] ?? null;

            if ($brandId === null) {
                continue;
            }

            if ($active[$brandId] ??= $this->gate->isActiveForBrand(GameOpsServiceProvider::moduleName(), $brandId)) {
                $probe[] = $target;
            }
        }

        if ($probe === []) {
            return 0;
        }

        $started = microtime(true);
        $results = $this->round->run($probe);
        $this->metrics->observe('game_ops_probe_round_seconds', microtime(true) - $started);

        $now = CarbonImmutable::now();
        $minute = $now->startOfMinute();
        $rows = [];

        foreach ($probe as $target) {
            $key = ProbeRound::key($target);
            $result = $results[$key] ?? ProbeResult::failed(ProbeResult::FAILURE_TIMEOUT);

            $this->store->put($key, ServerStatusData::ofResult($result, $now));
            $this->metrics->increment('game_ops_probes_total', [
                'kind' => $target->kind->value,
                'outcome' => $result->outcome(),
                'brand' => BrandSlugs::of($brands[$key]),
            ]);

            $rows[] = [
                'id' => (string) Str::ulid(),
                'brand_id' => $brands[$key],
                'target_type' => $target->sourceType,
                'target_id' => $target->sourceId,
                'minute' => $minute,
                'online' => $result->online,
                'players' => $result->players,
                'max_players' => $result->maxPlayers,
                'latency_ms' => $result->latencyMs,
            ];
        }

        // The latest answer of the minute wins: the poll may run more than
        // once a minute, and the unique (target, minute) keeps it one row.
        ServerSample::query()->upsert($rows, ['target_type', 'target_id', 'minute'], ['online', 'players', 'max_players', 'latency_ms']);

        return count($probe);
    }

    /**
     * The brand of every target, from the two source tables in one query each.
     *
     * @param  list<ProbeTarget>  $targets
     * @return array<string, string> `<type>:<id>` => brand ULID
     */
    private function brandsOf(array $targets): array
    {
        $ids = ['static' => [], 'deployment' => []];

        foreach ($targets as $target) {
            $ids[$target->sourceType][] = $target->sourceId;
        }

        $out = [];

        foreach (StaticServer::withoutBrandScope()->whereIn('id', $ids['static'])->pluck('brand_id', 'id') as $id => $brandId) {
            $out['static:'.$id] = (string) $brandId;
        }

        foreach (Deployment::withoutBrandScope()->whereIn('id', $ids['deployment'])->pluck('brand_id', 'id') as $id => $brandId) {
            $out['deployment:'.$id] = (string) $brandId;
        }

        return $out;
    }
}
