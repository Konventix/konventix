<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Competition\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Competition\Actions\Concerns\GuardsCompetitionLifecycle;
use Konventix\Competition\Data\MatchHistoryPayload;
use Konventix\Competition\Enums\MatchHistoryKind;
use Konventix\Competition\Enums\MatchState;
use Konventix\Competition\Enums\Permission;
use Konventix\Competition\Enums\ReportSource;
use Konventix\Competition\Events\MatchFinished;
use Konventix\Competition\Exceptions\IllegalMatchStateTransitionException;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Competition\Models\MatchResultReport;
use Konventix\Competition\Models\MatchSlot;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * Records a match result and finishes the match (D-CMP-11).
 *
 * The decision is explicit that "handler results record directly and advance
 * the bracket" — there is no desk-confirmation gate in front of this. What
 * the desk holds instead is a *correction* capability, which is
 * `CorrectMatchResult`.
 *
 * **`MatchFinished` is emitted once per play-through** (D-CMP-12, amended
 * 0.21.0, #421), guarded by `finished_event_emitted_at` rather than by the
 * state alone: the first time a match finishes, and again when a void
 * re-announced it (`announced_at` newer than `finished_event_emitted_at`) and
 * it is then played again. That is what lets a correction rewrite the score
 * without GameOps tearing the same deployment down a second time, while a
 * replay on a freshly reopened session still ends it — the guarantee is
 * structural, not a habit consumers must keep.
 *
 * ## Why the guard is read here and not only written here
 *
 * Until §8.5 there was no way back out of `Finished`, so the state machine
 * alone kept the promise: recording twice was refused, and a correction never
 * moved the state. The correction **cascade** changes that. A downstream match
 * whose sides a correction re-routed is *voided* — its result cleared, its
 * state back to `pending`/`scheduled` — and then **played again**, which is a
 * perfectly legal second `RecordMatchResult` on the same match.
 *
 * `finished_event_emitted_at` survives that void on purpose, so a void that
 * is **not** announced again (the match was never timed, or a side is still
 * to come) emits nothing when the match is played again: GameOps' teardown
 * happened once. A void that **is** announced again is different (#421):
 * GameOps reopens the session for the replay (D-GOP-11), so the replay is a
 * new play-through and is owed its own `MatchFinished`. This Action therefore
 * asks both columns before emitting — `finished_event_emitted_at` for "has it
 * gone out", `announced_at` for "was the match put on again since" — and
 * moves `finished_event_emitted_at` forward when it does emit.
 */
final class RecordMatchResult implements AuthorizesRows, AuthorizingAction
{
    use ChecksConsoleBrand;
    use GuardsCompetitionLifecycle;

    /**
     * @var list<MatchState>
     */
    private const array LEGAL_FROM_STATES = [MatchState::Pending, MatchState::Scheduled, MatchState::Live];

    public function __construct(
        private readonly RecordMatchHistory $history,
    ) {}

    /**
     * An authorizing Action since GameOps (ADR-0015 amendment, spec §9.4):
     * its only callers outside the dispatcher are the Actions that settle a
     * match (`SettlesAMatch`, `ForfeitsOpenMatches`), which the architecture
     * rule allows, so the conversion moved no call site. GameOps' result
     * arrives through the dispatcher as `competition:game-ops`.
     */
    public static function capability(): BackedEnum
    {
        return Permission::RecordResults;
    }

    /**
     * The match's brand must be one the console user may act on, with
     * Competition on (`ChecksConsoleBrand`). `competition:game-ops` and every
     * other system actor pass; the settling Actions call `handle()` and were
     * authorized themselves.
     */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, $arguments);
    }

    /**
     * @param  array<string, int|null>  $scores  entrant ULID => score
     */
    public function handle(
        CompetitionMatch $match,
        array $scores,
        ?string $winnerEntrantId,
        ?string $recordedByUserId = null,
    ): CompetitionMatch {
        return DB::transaction(function () use ($match, $scores, $winnerEntrantId, $recordedByUserId): CompetitionMatch {
            // Under the lock, on the match as it is now: a second record of
            // the same match is refused here instead of sending a second
            // `MatchFinished` (D-CMP-12).
            $this->lockMatchForPlay($match);
            $this->guardTransition($match);

            $this->writeScores($match, $scores);

            // A recorded result settles a pending game-server report too
            // (spec A8): whichever way the match was recorded — both sides,
            // the desk, a participant report, `automatic` — the report has
            // nothing left to wait for. The timeline keeps what it said.
            MatchResultReport::withoutBrandScope()
                ->where('brand_id', $match->brand_id)
                ->where('competition_match_id', $match->id)
                ->where('source', ReportSource::GameServer->value)
                ->whereNull('superseded_at')
                ->delete();

            // GameOps is owed one `MatchFinished` per play-through (D-CMP-12,
            // #421): the first time a match finishes, and again when a void
            // re-announced it since — `announced_at` at or after the last
            // emission means GameOps reopened its session for this replay. A
            // void that was not announced again leaves `announced_at` null (or
            // at the announcement before the play), so such a replay emits
            // nothing. "At or after", not "after": both columns hold whole
            // seconds, and a re-announcement in the emission's own second was
            // read as "not since" — whether GameOps heard about the replay
            // then depended on the clock (main pipeline 2513).
            $owesTheEvent = $match->finished_event_emitted_at === null
                || ($match->announced_at !== null && $match->announced_at->greaterThanOrEqualTo($match->finished_event_emitted_at));

            $match->forceFill([
                'state' => MatchState::Finished,
                'winner_entrant_id' => $winnerEntrantId,
                'finished_at' => now(),
                // Moved forward only when the event goes out: it is the record
                // of the last `MatchFinished` GameOps was sent, which
                // `announced_at` is compared against above. Not the record of
                // when this match last finished.
                'finished_event_emitted_at' => $owesTheEvent ? now() : $match->finished_event_emitted_at,
            ])->save();

            $this->history->handle(
                $match,
                MatchHistoryKind::Recorded,
                new MatchHistoryPayload(
                    scores: $this->scoresByPosition($match, $scores),
                    winnerEntrantId: $winnerEntrantId,
                ),
                $recordedByUserId,
            );

            if ($owesTheEvent) {
                $finished = new MatchFinished(
                    matchId: $match->id,
                    competitionId: $match->competition_id,
                    brandId: $match->brand_id,
                    winnerEntrantId: $winnerEntrantId,
                    scores: $scores,
                    finishedAt: now()->toIso8601String(),
                );

                DB::afterCommit(static function () use ($finished): void {
                    event($finished);
                });
            }

            return $match->refresh();
        });
    }

    /**
     * @param  array<string, int|null>  $scores
     */
    private function writeScores(CompetitionMatch $match, array $scores): void
    {
        foreach ($scores as $entrantId => $score) {
            MatchSlot::withoutBrandScope()
                ->where('competition_match_id', $match->id)
                ->where('entrant_id', $entrantId)
                ->update(['score' => $score]);
        }
    }

    /**
     * The recorded score line as the history reads it: `position => score`,
     * the same shape a report carries (§8.2), so a timeline row and the
     * report above it can be compared without translating either.
     *
     * @param  array<string, int|null>  $scores  entrant ULID => score
     * @return array<int, int|null>
     */
    private function scoresByPosition(CompetitionMatch $match, array $scores): array
    {
        if ($scores === []) {
            return [];
        }

        $byPosition = [];

        $slots = MatchSlot::withoutBrandScope()
            ->where('brand_id', $match->brand_id)
            ->where('competition_match_id', $match->id)
            ->orderBy('position')
            ->get();

        foreach ($slots as $slot) {
            if ($slot->entrant_id !== null && array_key_exists($slot->entrant_id, $scores)) {
                $byPosition[$slot->position] = $scores[$slot->entrant_id];
            }
        }

        return $byPosition;
    }

    private function guardTransition(CompetitionMatch $match): void
    {
        if (! in_array($match->state, self::LEGAL_FROM_STATES, true)) {
            throw IllegalMatchStateTransitionException::forTransition($match, MatchState::Finished);
        }
    }
}
