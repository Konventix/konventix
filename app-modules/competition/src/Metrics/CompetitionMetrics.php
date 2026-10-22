<?php

declare(strict_types=1);

namespace Konventix\Competition\Metrics;

use Konventix\Platform\Observability\MetricDefinition;
use Konventix\Platform\Observability\MetricKind;

/**
 * Competition's entries in the metric catalogue (ADR-0059, design §13).
 *
 * - `competition_entrants_total{brand,state}` counts entrants moving into a
 *   state: `registered` or `incomplete` on entry, `checked_in`, and
 *   `withdrawn` or `disqualified` when one leaves. It is recorded by
 *   `Listeners\Metrics\RecordCompetitionMetrics` on this module's own
 *   `EntrantRegistered`, `EntrantCheckedIn` and `EntrantWithdrawn`. An
 *   incomplete roster that is filled up at signup close emits no event and
 *   is not counted a second time.
 * - `competition_matches_total{brand,state}` counts `scheduled`, one per
 *   `MatchScheduled` (a reschedule counts again, because the event goes out
 *   again), and `finished`, one per `MatchFinished`, which fires exactly
 *   once per play-through (D-CMP-12).
 * - `competition_disputes_open{brand}` is a gauge: disputed matches the desk
 *   has not decided, in `Running` competitions only. It is the one control
 *   that still works when nobody looks at the desk, and
 *   `KonventixCompetitionDisputeWaiting` fires when it has stayed above zero
 *   for 30 minutes.
 * - `competition_score_entries_unverified{brand}` is a gauge: leaderboard
 *   entries nobody has verified or rejected yet (§8.3), in competitions
 *   that are not over.
 * - `competition_calls_to_play_total{brand}` counts calls to play the desk
 *   sends from the competition board (board design §7.4, §8.5), recorded by
 *   `CallToPlay` itself: one per call, not per message, so a call to a round
 *   of four open matches counts once whatever `count()` people it addresses.
 * - `competition_slack_minutes{brand,competition}` is a gauge: minutes
 *   between a running competition's projected end and its deadline, one
 *   series per running competition of a running event with a cached board
 *   (board design §5.3, §9.5). Negative is late. `competition` is the
 *   slug, never the id.
 * - `competition_stages_stalled{brand}` is a gauge: board blocks with open
 *   matches and no result for one and a half turnarounds, outside pauses, in
 *   running events (board design §5.3, §9.5).
 *   `KonventixCompetitionStagesStalled` fires when it has stayed above zero
 *   for 45 minutes.
 *
 * Both new gauges are answered from `BoardCache::gaugeSnapshot()`, the
 * per-event reading `competition:board-tick` writes every five minutes —
 * never from the board cache itself, which `RefreshBoard` forgets on every
 * result, so a scrape between ticks would otherwise find nothing.
 *
 * `brand` is the slug. `state` is a value of `EntrantState` or `MatchState`.
 * Both are bounded sets, and no competition, match or entrant id is ever a
 * label (`.ai/rules/observability.md`).
 */
final class CompetitionMetrics
{
    /** @return list<MetricDefinition> */
    public static function definitions(): array
    {
        return [
            new MetricDefinition(
                'competition_entrants_total',
                MetricKind::Counter,
                'Tournament entrants moving into a state: registered, incomplete, checked_in, withdrawn, disqualified.',
                ['brand', 'state'],
            ),
            new MetricDefinition(
                'competition_matches_total',
                MetricKind::Counter,
                'Tournament matches announced as scheduled (again on a reschedule) and finished (once per play-through).',
                ['brand', 'state'],
            ),
            new MetricDefinition(
                'competition_disputes_open',
                MetricKind::Gauge,
                'Disputed tournament matches the desk has not decided, in running competitions.',
                ['brand'],
            ),
            new MetricDefinition(
                'competition_score_entries_unverified',
                MetricKind::Gauge,
                'Leaderboard score entries nobody has verified or rejected, in competitions that are not over.',
                ['brand'],
            ),
            new MetricDefinition(
                'competition_calls_to_play_total',
                MetricKind::Counter,
                'Calls to play the desk sent from the competition board (one per call, not per message).',
                ['brand'],
            ),
            new MetricDefinition(
                'competition_slack_minutes',
                MetricKind::Gauge,
                'Minutes between a running competition\'s projected end and its deadline, from the cached competition board. Negative is late.',
                ['brand', 'competition'],
            ),
            new MetricDefinition(
                'competition_stages_stalled',
                MetricKind::Gauge,
                'Board blocks with open matches and no result for 1.5 turnarounds, outside pauses, in running events.',
                ['brand'],
            ),
            new MetricDefinition(
                'competition_ticket_losses_total',
                MetricKind::Counter,
                'Players whose locked ticket stopped holding (D-CMP-39): relocked onto another valid ticket, member_removed from a team, or the entry_withdrawn.',
                ['brand', 'outcome'],
            ),
        ];
    }
}
