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
use Spatie\Prometheus\Collectors\Collector;
use Spatie\Prometheus\Facades\Prometheus;

/**
 * Scrape-time gauges (ADR-0059, design §13). Each closure runs when
 * `/metrics` is rendered, outside any brand context, so every query escapes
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
 * `competition_stages_stalled`) are the one exception: they read
 * `BoardCache::gaugeSnapshot()`, the per-event reading
 * `competition:board-tick` writes every five minutes under its own cache
 * key — never the board cache itself, which `RefreshBoard` forgets on every
 * result, pause and reschedule (ruling P2, Task 24). An event with no
 * snapshot yet (or whose snapshot expired) contributes no row at all: a
 * scrape never builds a projection (`.ai/rules/observability.md`), so there
 * is nothing to answer with.
 */
final class CompetitionGauges implements Collector
{
    public function register(): void
    {
        Prometheus::addGauge('Competition disputes open')
            ->name('competition_disputes_open')
            ->label('brand')
            ->helpText('Disputed tournament matches the desk has not decided, in running competitions.')
            ->value(fn (): array => $this->perBrand(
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
            ));

        Prometheus::addGauge('Competition score entries unverified')
            ->name('competition_score_entries_unverified')
            ->label('brand')
            ->helpText('Leaderboard score entries nobody has verified or rejected, in competitions that are not over.')
            ->value(fn (): array => $this->perBrand(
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
            ));

        // Board design §9.5 (ruling P2 of the board plan): read from the
        // tick's gauge snapshot — a scrape never builds a projection. The
        // competition label is the slug: bounded by the event's programme,
        // never an id (.ai/rules/observability.md).
        Prometheus::addGauge('Competition slack minutes')
            ->name('competition_slack_minutes')
            ->labels(['brand', 'competition'])
            ->helpText('Minutes between a running competition\'s projected end and its deadline, from the cached competition board. Negative is late.')
            ->value(fn (): array => $this->fromSnapshots(static function (array $snapshot, string $brandSlug): array {
                $rows = [];

                foreach ($snapshot['slack_minutes'] as $slug => $minutes) {
                    $rows[] = [(float) $minutes, [$brandSlug, (string) $slug]];
                }

                return $rows;
            }));

        Prometheus::addGauge('Competition stages stalled')
            ->name('competition_stages_stalled')
            ->label('brand')
            ->helpText('Board blocks with open matches and no result for 1.5 turnarounds, outside pauses, in running events.')
            ->value(function (): array {
                $stalled = [];

                foreach ($this->cachedSnapshots() as [$snapshot, $brandSlug]) {
                    $stalled[$brandSlug] = ($stalled[$brandSlug] ?? 0) + $snapshot['stalled_stages'];
                }

                return array_map(
                    fn (string $slug, int $count): array => [(float) $count, [$slug]],
                    array_keys($stalled),
                    $stalled,
                );
            });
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

    /**
     * @param  callable(array<string, mixed>, string): list<array{0: float, 1: list<string>}>  $rows
     * @return list<array{0: float, 1: list<string>}>
     */
    private function fromSnapshots(callable $rows): array
    {
        $all = [];

        foreach ($this->cachedSnapshots() as [$snapshot, $slug]) {
            array_push($all, ...$rows($snapshot, $slug));
        }

        return $all;
    }
}
