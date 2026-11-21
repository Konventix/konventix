<?php

declare(strict_types=1);

namespace Konventix\Competition\Listeners;

use Illuminate\Support\Facades\DB;
use Konventix\Competition\Actions\AdvanceBracket;
use Konventix\Competition\Actions\CalculateStandings;
use Konventix\Competition\Actions\Concerns\GuardsMatchOutcome;
use Konventix\Competition\Actions\DrawNextRace;
use Konventix\Competition\Actions\FileServerResult;
use Konventix\Competition\Actions\ForfeitRetiredEntrants;
use Konventix\Competition\Actions\RecordMatchHistory;
use Konventix\Competition\Actions\RecordMatchResult;
use Konventix\Competition\Data\MatchHistoryPayload;
use Konventix\Competition\Enums\GameServerResultMode;
use Konventix\Competition\Enums\MatchHistoryKind;
use Konventix\Competition\Enums\MatchState;
use Konventix\Competition\Exceptions\CompetitionLifecycleException;
use Konventix\Competition\Exceptions\IllegalMatchStateTransitionException;
use Konventix\Competition\Exceptions\ResultSubmissionException;
use Konventix\Competition\History\PlayThroughs;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Competition\Models\MatchHistoryEntry;
use Konventix\Competition\Models\MatchSlot;
use Konventix\Competition\Models\Stage;
use Konventix\GameOps\Events\MatchSessionResultReported;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Modules\ModuleGate;

/**
 * The handler saw the match end (spec §9.4, D-GOP-12). D-CMP-11 as amended
 * by D-CHT-13 (0.21.0 spec A8): the result is taken over per the
 * competition's `GameServerResultMode` — `automatic` records directly and
 * advances the bracket, `sides_confirm`/`desk_confirm` file a game-server
 * report (`FileServerResult`), `off` writes a `session_result` entry. Scores
 * are maps won, keyed by entrant.
 *
 * Recorded only while the match is `scheduled` or `live` and the reported
 * sides are exactly the match's. Anything else — a voided, finished or
 * cancelled match, sides a correction has re-routed — becomes a
 * `session_failed` history row with the reported score line and a note, so
 * the desk sees what the server said without it becoming the result. A
 * redelivery of a result already recorded, or of a note already written,
 * is recognised and does nothing. A winner who is neither side is refused
 * the same way, and so is a draw (no winner) where the stage cannot carry
 * one — every elimination bracket — through the same guard as every other
 * result path (`GuardsMatchOutcome`, final review M4): the bracket would
 * otherwise dead-end with nobody to send on.
 */
final class RecordReportedResult
{
    use GuardsMatchOutcome;

    /** The one name everything this listener does runs under (addendum §6). */
    private const string ACTOR = 'competition:game-ops';

    public function handle(MatchSessionResultReported $event): void
    {
        if (! app(ModuleGate::class)->isActiveForBrand('competition', $event->brandId)) {
            return;
        }

        $match = CompetitionMatch::withoutBrandScope()
            ->where('brand_id', $event->brandId)
            ->whereKey($event->competitionMatchId)
            ->first();

        if (! $match instanceof CompetitionMatch) {
            return;
        }

        /** @var array<string, int> $scores */
        $scores = array_map(intval(...), $event->scores);
        $slots = MatchSlot::withoutBrandScope()
            ->where('brand_id', $match->brand_id)
            ->where('competition_match_id', $match->id)
            ->whereNotNull('entrant_id')
            ->get(['entrant_id', 'position', 'score']);

        $sides = $slots->pluck('entrant_id')->map(strval(...))->sort()->values()->all();
        $reported = collect(array_keys($scores))->map(strval(...))->sort()->values()->all();
        // A winner who is neither side would advance the bracket with a
        // stranger: it is a note, not a result.
        $sameSides = $sides === $reported
            && ($event->winnerEntrantId === null || in_array($event->winnerEntrantId, $sides, true));

        if ($sameSides && $this->alreadyRecorded($match, $slots->pluck('score', 'entrant_id')->all(), $scores, $event->winnerEntrantId)) {
            return;
        }

        $byPosition = [];

        foreach ($slots as $slot) {
            if (array_key_exists((string) $slot->entrant_id, $scores)) {
                $byPosition[(int) $slot->position] = $scores[(string) $slot->entrant_id];
            }
        }

        // The slots come in row order, not by position; the note's scores read by position.
        ksort($byPosition);

        $note = __('The game server reported a result for a match that was not running. It was not recorded.');

        if ($sameSides && in_array($match->state, [MatchState::Scheduled, MatchState::Live], true)) {
            try {
                $this->guardDrawIsPossible($match, $event->winnerEntrantId);

                if ($this->takeOver($match, $scores, $byPosition, $event->winnerEntrantId)) {
                    return;
                }
            } catch (ResultSubmissionException) {
                $note = __('The game server reported a draw, which this stage cannot have. It was not recorded.');
            } catch (CompetitionLifecycleException|IllegalMatchStateTransitionException) {
                // Finished or closed between the read and the lock: a note.
            }
        }

        $payload = new MatchHistoryPayload(
            scores: $byPosition === [] ? null : $byPosition,
            winnerEntrantId: $event->winnerEntrantId,
            note: $note,
        );

        $this->noteFailure($match, $payload);
    }

    /**
     * A `session_failed` row for the desk — once per play-through however
     * often the same line is redelivered: the same score line, the same
     * winner and the same note.
     */
    private function noteFailure(CompetitionMatch $match, MatchHistoryPayload $payload): void
    {
        $this->noteOnce($match, MatchHistoryKind::SessionFailed, $payload);
    }

    /**
     * One timeline row of `$kind`, unless the match's current play-through
     * (a void or a reschedule starts a new one, #421) already holds the
     * same note under the lock.
     */
    private function noteOnce(CompetitionMatch $match, MatchHistoryKind $kind, MatchHistoryPayload $payload): void
    {
        DB::transaction(function () use ($match, $kind, $payload): void {
            $start = app(PlayThroughs::class)->start($match);

            $seen = MatchHistoryEntry::withoutBrandScope()
                ->where('brand_id', $match->brand_id)
                ->where('competition_match_id', $match->id)
                ->where('kind', $kind->value)
                ->when($start !== null, static fn ($query) => $query->where('id', '>', $start))
                ->lockForUpdate()
                ->get()
                ->contains(fn (MatchHistoryEntry $entry): bool => $this->sameNote(MatchHistoryPayload::ofStoredPayload($entry->payload), $payload));

            if (! $seen) {
                $this->system()->dispatch(RecordMatchHistory::class, $match, $kind, $payload);
            }
        });
    }

    /**
     * The result, taken over in the competition's mode (spec A8). False when
     * the match moved on under the lock — the caller notes it instead.
     *
     * @param  array<string, int>  $scores  entrant ULID => maps won
     * @param  array<int, int>  $byPosition
     */
    private function takeOver(CompetitionMatch $match, array $scores, array $byPosition, ?string $winnerEntrantId): bool
    {
        /** @var Competition $competition */
        $competition = Competition::withoutBrandScope()->whereKey($match->competition_id)->firstOrFail();
        $mode = $competition->gameServerResultModeInEffect();

        // A tied score the server decided by naming a winner is never settled
        // silently, not even in automatic mode: it waits for the desk (#429).
        // In `sides_confirm` the sides may still confirm it (both must).
        $tiedWithWinner = $winnerEntrantId !== null && $this->isTied($scores);

        if ($mode === GameServerResultMode::Automatic && ! $tiedWithWinner) {
            // Recorded and then settled like every other path that settles a
            // match (`SettlesAMatch::settleMatch()`), in one transaction:
            // `RecordMatchResult` only finishes the match. Without the
            // advance the winner and the loser never reached their next
            // matches (#814, SX31: every game-server result of CS2 2v2).
            DB::transaction(function () use ($match, $scores, $winnerEntrantId): void {
                /** @var CompetitionMatch $settled */
                $settled = $this->system()->dispatch(RecordMatchResult::class, $match, $scores, $winnerEntrantId);

                $this->afterSettling($settled);
            });

            return true;
        }

        if ($mode === GameServerResultMode::Off) {
            $this->noteOnly($match, new MatchHistoryPayload(scores: $byPosition === [] ? null : $byPosition, winnerEntrantId: $winnerEntrantId));

            return true;
        }

        // Past the early returns, `automatic` is only a tied score with a
        // winner named: like `desk_confirm` it is filed straight to the desk.
        // Null is either a match that moved on under the lock (false: the
        // caller notes it) or a redelivery of a result the sides or the desk
        // already dealt with in this play-through (its report was replaced,
        // disputed or rejected). That one is not filed again, but it is not
        // silent either: a note on the timeline, once (final review I1) —
        // the score line and the winner's entrant id, no personal data.
        if ($this->system()->dispatch(FileServerResult::class, $match, $byPosition, $winnerEntrantId, $mode !== GameServerResultMode::SidesConfirm) !== null) {
            return true;
        }

        if (! app(PlayThroughs::class)->wasFiledBefore($match, $byPosition, $winnerEntrantId)) {
            return false;
        }

        $this->noteFailure($match, new MatchHistoryPayload(
            scores: $byPosition === [] ? null : $byPosition,
            winnerEntrantId: $winnerEntrantId,
            note: __('The game server reported this result again. It was already dealt with and was not filed a second time.'),
        ));

        return true;
    }

    /**
     * @param  array<string, int>  $scores
     */
    private function isTied(array $scores): bool
    {
        if ($scores === []) {
            return false;
        }

        $best = max($scores);

        return count(array_filter($scores, static fn (int $score): bool => $score === $best)) > 1;
    }

    /**
     * `off`: what the server said, on the timeline only — once per
     * play-through, however often it is redelivered.
     */
    private function noteOnly(CompetitionMatch $match, MatchHistoryPayload $payload): void
    {
        $this->noteOnce($match, MatchHistoryKind::SessionResult, $payload);
    }

    private function sameNote(MatchHistoryPayload $stored, MatchHistoryPayload $new): bool
    {
        $scores = static function (?array $scores): ?array {
            if ($scores !== null) {
                ksort($scores);
            }

            return $scores;
        };

        return $stored->note === $new->note
            && $stored->winnerEntrantId === $new->winnerEntrantId
            && $scores($stored->scores) === $scores($new->scores);
    }

    /**
     * @param  array<string, int|null>  $stored  entrant ULID => slot score
     * @param  array<string, int>  $scores
     */
    private function alreadyRecorded(CompetitionMatch $match, array $stored, array $scores, ?string $winner): bool
    {
        if ($match->state !== MatchState::Finished || $match->winner_entrant_id !== $winner) {
            return false;
        }

        foreach ($scores as $entrantId => $score) {
            if (($stored[$entrantId] ?? null) !== $score) {
                return false;
            }
        }

        return true;
    }

    /**
     * What `SettlesAMatch::settleMatch()` does once a result is recorded, as
     * this listener's system actor: the bracket moves on, a retired entrant
     * still in an open match is forfeited (the first result takes the redraw
     * away), the stage's standings follow, and the last race of a reshuffled
     * Grand Prix round draws the next one.
     */
    private function afterSettling(CompetitionMatch $settled): void
    {
        $this->system()->dispatch(AdvanceBracket::class, $settled);
        $this->system()->dispatch(ForfeitRetiredEntrants::class, (string) $settled->competition_id, (string) $settled->brand_id);

        if ($settled->stage_id === null) {
            return;
        }

        /** @var Stage|null $stage */
        $stage = Stage::withoutBrandScope()->whereKey($settled->stage_id)->first();

        if ($stage === null) {
            return;
        }

        $this->system()->dispatch(CalculateStandings::class, $stage);

        if ($stage->isGrandPrix()) {
            $this->system()->dispatch(DrawNextRace::class, $stage);
        }
    }

    private function system(): ActionDispatcher
    {
        return app(ActionDispatcher::class)->as(Actor::system(self::ACTOR));
    }
}
