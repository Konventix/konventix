<?php

declare(strict_types=1);

namespace Konventix\Competition\Console;

use Illuminate\Console\Command;
use Konventix\Competition\Actions\AnnounceProjectedEnd;
use Konventix\Competition\Board\BoardCache;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\EventSummary;
use Konventix\Competition\Providers\CompetitionServiceProvider;
use Konventix\Platform\Modules\ModuleGate;
use Throwable;

/**
 * The board's clock (board design §6): stalled, due and slack move with the
 * clock, not only with events. Every five minutes, for each running event
 * of a brand with `competition` on and with competitions still to play: the
 * board is rebuilt into the cache (which the gauges read, §9.5), and
 * `CompetitionEndProjected` goes out where reconciliation moved a projected
 * end by more than 15 minutes since the last emission. Safe to run by hand.
 *
 * Ruling P2: every warmed board also gets a per-event gauge snapshot under
 * `BoardCache::gaugeKey()`, which `RefreshBoard`'s forget-and-ping never
 * touches — a stalled alert therefore lags the tick's five minutes rather
 * than resetting on every result.
 *
 * I3 (final review, dated 2026-09-29): one event's body is wrapped in its
 * own try/catch. A stage settings shape the estimator does not expect, or a
 * lock timeout in `AnnounceProjectedEnd`, used to abort the loop for every
 * running event after it, across brands — now it is reported and the sweep
 * continues, and the command exits `FAILURE` when anything failed so the
 * schedule's monitoring notices. `registerSchedule()`'s mutex is ten
 * minutes, not the default day, so a tick killed mid-run does not lock the
 * next one out until tomorrow.
 */
final class BoardTickCommand extends Command
{
    protected $signature = 'competition:board-tick';

    protected $description = 'Warm the competition board of every running event and announce projected ends that drifted';

    public function handle(ModuleGate $gate, BoardCache $cache, AnnounceProjectedEnd $announce): int
    {
        $warmed = 0;
        $announced = 0;
        $failed = 0;

        foreach (EventSummary::withoutBrandScope()->where('state', 'running')->get(['brand_id', 'event_id']) as $summary) {
            if (! $gate->isActiveForBrand(CompetitionServiceProvider::moduleName(), $summary->brand_id)) {
                continue;
            }

            try {
                $open = Competition::withoutBrandScope()
                    ->where('brand_id', $summary->brand_id)
                    ->where('event_id', $summary->event_id)
                    ->whereNotIn('status', [CompetitionStatus::Draft->value, CompetitionStatus::Finished->value, CompetitionStatus::Cancelled->value])
                    ->exists();

                if (! $open) {
                    continue;
                }

                $cache->forget($summary->event_id);
                $board = $cache->remember($summary->brand_id, $summary->event_id, 30);
                $cache->rememberGaugeSnapshot($summary->event_id, $summary->brand_id, $board);
                $announced += $announce->forEvent($summary->brand_id, $summary->event_id, onlyOnDrift: true);
                $warmed++;
            } catch (Throwable $e) {
                report($e);
                $failed++;
            }
        }

        $message = "Warmed {$warmed} board(s), announced {$announced} projected end(s).";

        if ($failed > 0) {
            $message .= " {$failed} event(s) failed.";
        }

        $this->info($message);

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
