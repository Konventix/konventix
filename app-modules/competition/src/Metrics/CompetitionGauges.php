<?php

declare(strict_types=1);

namespace Konventix\Competition\Metrics;

use Konventix\Competition\Board\BoardCache;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Competition\Models\EventSummary;
use Konventix\Competition\Models\ScoreEntry;
use Konventix\Competition\Models\Stage;
use Konventix\Platform\Brands\BrandSlugs;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Observability\GaugeSnapshots;
use Spatie\Prometheus\Collectors\Collector;
use Spatie\Prometheus\Facades\Prometheus;

/**
 * Snapshot gauges (ADR-0059, design §13, 0.24.2 E22). The closures run in
 * `metrics:snapshot` (`GaugeSnapshots`), not when `/metrics` is rendered, outside any brand context, so every query escapes
 * `BrandScope` (subqueries included) and groups by brand itself
 * (`.ai/rules/observability.md`).
 *
 * **Every brand gets a row, zero included.** The registry only ever sets
 * the series a closure returns, so a gauge that reported a brand only while
 * it had an open dispute would leave the last non-zero value standing after
 * the desk resolved it. That is the lesson `CommerceGauges` paid for and
 * `SupportGauges` repeats, and here it would keep
 * `KonventixCompetitionDisputeWaiting` firing forever.
 *
 * The board gauges (`competition_slack_minutes`,
 * `competition_stages_stalled`) read `BoardCache::gaugeSnapshot()`, the
 * per-event reading `competition:board-tick` writes every five minutes under
 * its own cache key — never the board cache itself, which `RefreshBoard`
 * forgets on every result, pause and reschedule (ruling P2, Task 24). A
 * scrape never builds a projection (`.ai/rules/observability.md`).
 *
 * `competition_stages_stalled` follows the zero-row rule all the same: the
 * tick stops writing once an event is over or has nothing left to play, the
 * reading expires, and a gauge that then returned no row would leave the
 * event's last count standing — `KonventixCompetitionStagesStalled` kept
 * firing for weeks after the event that way. Every brand gets a row; events
 * with a live reading add to it.
 *
 * `competition_slack_minutes` is labelled per competition and has no zero
 * that would be true, so an event with no reading contributes no row there
 * and its last values stay frozen in the registry. Nothing alerts on it.
 */
final class CompetitionGauges implements Collector
{
    public function register(): void
    {
        $snapshots = app(GaugeSnapshots::class);
        $snapshots->define('competition', fn (): array => $this->snapshot());

        Prometheus::addGauge('Competition disputes open')
            ->name('competition_disputes_open')
            ->label('brand')
            ->helpText('Disputed tournament matches the desk has not decided, in running competitions.')
            ->value($snapshots->reader('competition', 'competition_disputes_open'));

        Prometheus::addGauge('Competition score entries unverified')
            ->name('competition_score_entries_unverified')
            ->label('brand')
            ->helpText('Leaderboard score entries nobody has verified or rejected, in competitions that are not over.')
            ->value($snapshots->reader('competition', 'competition_score_entries_unverified'));

        // Board design §9.5 (ruling P2 of the board plan): read from the
        // tick's gauge snapshot — a scrape never builds a projection. The
        // competition label is the slug: bounded by the event's programme,
        // never an id (.ai/rules/observability.md).
        Prometheus::addGauge('Competition slack minutes')
            ->name('competition_slack_minutes')
            ->labels(['brand', 'competition'])
            ->helpText('Minutes between a running competition\'s projected end and its deadline, from the cached competition board. Negative is late.')
            ->value($snapshots->reader('competition', 'competition_slack_minutes'));

        Prometheus::addGauge('Competition stages stalled')
            ->name('competition_stages_stalled')
            ->label('brand')
            ->helpText('Board blocks with open matches and no result for 1.5 turnarounds, outside pauses, in running events.')
            ->value($snapshots->reader('competition', 'competition_stages_stalled'));
    }

    /**
     * @return array<string, list<array{0: float|int, 1: list<string>}>>
     */
    private function snapshot(): array
    {
        $stalled = [];
        $slack = [];

        foreach ($this->cachedSnapshots() as [$snapshot, $brandSlug]) {
            $stalled[$brandSlug] = ($stalled[$brandSlug] ?? 0) + $snapshot['stalled_stages'];

            foreach ($snapshot['slack_minutes'] as $slug => $minutes) {
                $slack[] = [(float) $minutes, [$brandSlug, (string) $slug]];
            }
        }

        return [
            'competition_disputes_open' => $this->perBrand(
                CompetitionMatch::withoutBrandScope()
                    ->whereNotNull('disputed_at')
                    ->whereNull('dispute_resolved_at')
                    ->whereIn('competition_id', Competition::withoutBrandScope()
                        ->select('id')
                        ->where('status', CompetitionStatus::Running->value))
                    ->selectRaw('brand_id, count(*) as aggregate')
                    ->groupBy('brand_id')
                    ->pluck('aggregate', 'brand_id')
                    ->all(),
            ),
            'competition_score_entries_unverified' => $this->perBrand(
                ScoreEntry::withoutBrandScope()
                    ->whereNull('verified_at')
                    ->whereNull('rejected_at')
                    ->whereIn('stage_id', Stage::withoutBrandScope()
                        ->select('id')
                        ->whereIn('competition_id', Competition::withoutBrandScope()
                            ->select('id')
                            ->whereNotIn('status', [CompetitionStatus::Finished->value, CompetitionStatus::Cancelled->value])))
                    ->selectRaw('brand_id, count(*) as aggregate')
                    ->groupBy('brand_id')
                    ->pluck('aggregate', 'brand_id')
                    ->all(),
            ),
            'competition_slack_minutes' => $slack,
            'competition_stages_stalled' => $this->perSlug($stalled),
        ];
    }

    /**
     * One row per brand, zero where the count found nothing.
     *
     * @param  array<array-key, mixed>  $counts  brand ULID => count
     * @return list<array{0: float, 1: list<string>}>
     */
    private function perBrand(array $counts): array
    {
        $rows = [];

        foreach (Brand::query()->pluck('slug', 'id') as $brandId => $slug) {
            $rows[] = [(float) ($counts[$brandId] ?? 0), [(string) $slug]];
        }

        return $rows;
    }

    /**
     * One row per brand, zero where no event of the brand has a reading.
     *
     * @param  array<string, int>  $counts  brand slug => count
     * @return list<array{0: float, 1: list<string>}>
     */
    private function perSlug(array $counts): array
    {
        foreach (Brand::query()->pluck('slug') as $slug) {
            $counts[(string) $slug] ??= 0;
        }

        return array_map(
            static fn (string $slug, int $count): array => [(float) $count, [$slug]],
            array_map(strval(...), array_keys($counts)),
            array_values($counts),
        );
    }

    /**
     * Every running event's gauge snapshot, with its brand's slug. An event
     * the tick has not warmed within the snapshot's keep
     * (`BoardCache::GAUGE_TTL_SECONDS`) contributes nothing here.
     *
     * @return list<array{0: array<string, mixed>, 1: string}> element 0 shape: `brand_id` (string), `slack_minutes` (`array<string, int>`), `stalled_stages` (int) — see `BoardCache::gaugeSnapshot()`
     */
    private function cachedSnapshots(): array
    {
        $cache = app(BoardCache::class);
        $slugs = Brand::query()->pluck('slug', 'id');
        $snapshots = [];

        foreach (EventSummary::withoutBrandScope()->where('state', 'running')->get(['brand_id', 'event_id']) as $summary) {
            $snapshot = $cache->gaugeSnapshot($summary->event_id);

            if ($snapshot !== null) {
                $snapshots[] = [$snapshot, (string) ($slugs[$summary->brand_id] ?? BrandSlugs::UNKNOWN)];
            }
        }

        return $snapshots;
    }
}
