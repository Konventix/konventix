<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions;

use BackedEnum;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Konventix\Competition\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Competition\Actions\Concerns\GuardsCompetitionLifecycle;
use Konventix\Competition\Actions\Concerns\ReadsPendingServerReport;
use Konventix\Competition\Data\MatchHistoryPayload;
use Konventix\Competition\Enums\MatchHistoryKind;
use Konventix\Competition\Enums\MatchState;
use Konventix\Competition\Enums\Permission;
use Konventix\Competition\Events\MatchScheduled;
use Konventix\Competition\Exceptions\IllegalMatchStateTransitionException;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Competition\Models\CompetitionTeam;
use Konventix\Competition\Models\Discipline;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\GameCatalogueEntry;
use Konventix\Competition\Models\MatchSlot;
use Konventix\Competition\Models\Stage;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * Gives a match a time, and tells GameOps about it (ADR-0012).
 *
 * `MatchScheduled` is the trigger of GameOps' whole provisioning flow, so it
 * is emitted only once the match actually has both a time and its sides — a
 * server provisioned for a match with an empty slot is a server nobody can
 * use. The desk's per-round "schedule all at" times a round before the
 * previous one is decided, which is the normal case from round two on, so a
 * match is often timed while a slot still waits for its side. Such a match
 * gets its time and its history row here and **no event**. `AdvanceBracket`
 * announces it when the last side arrives (`announce()`, design §14, "§12
 * reconciled"). A bye, whose empty slot nothing will ever fill, is never
 * announced, because there is nothing to play.
 *
 * The event means "this match is on, at this time, between these sides". It
 * is emitted again whenever one of the three changes while the other two are
 * known: a reschedule, and a correction that re-routes a side (§8.5).
 * Consumers treat it as an upsert keyed on `matchId`.
 *
 * The game reference on the payload comes from the discipline and is null
 * unless its game's mode is automated, as GameOps' catalogue publishes it
 * (D-GOP-30, amends ADR-0024: the kind is a label, not the gate). GameOps
 * hearing a scheduled quiz, or a game played by hand, finds nothing to
 * provision, which is the plugin-shaped behaviour the ADR is after. So do the
 * mode and the map pool, and the best-of comes from the stage (GameOps
 * 0.20.0, D-GOP-08).
 *
 * The rosters travel with it (#297): a server is configured with players, and
 * GameOps resolving entrant ids back into people would mean reading this
 * module, which is the direction the dependency must never run.
 *
 * Two of §8.6's history kinds are written here: `scheduled` the first time a
 * match is given a time, `rescheduled` when an existing one moves. They are
 * different rows because they are different news to the people playing — "you
 * are on at 14:00" and "you are no longer on at 14:00" — and the timeline is
 * shown to the sides, not only to the desk.
 */
final class ScheduleMatch implements AuthorizesRows, AuthorizingAction
{
    use ChecksConsoleBrand;
    use GuardsCompetitionLifecycle;
    use ReadsPendingServerReport;

    /**
     * @var list<MatchState>
     */
    private const array LEGAL_FROM_STATES = [MatchState::Pending, MatchState::Scheduled];

    public function __construct(
        private readonly RecordMatchHistory $history,
    ) {}

    public static function capability(): BackedEnum
    {
        return Permission::ManageSchedule;
    }

    /**
     * The console row rule (ADR-0015 step 4, §5.1): every row's brand inside
     * the console scope with Competition on (`ChecksConsoleBrand`); a system
     * actor passes.
     */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, $arguments);
    }

    public function handle(
        CompetitionMatch $match,
        CarbonInterface $at,
        ?string $scheduledByUserId = null,
    ): CompetitionMatch {
        return DB::transaction(function () use ($match, $at, $scheduledByUserId): CompetitionMatch {
            // Re-read under the lock: a match another desk lane finished a
            // moment ago must not flip back to `scheduled`.
            $this->lockMatchForPlay($match);
            $this->guardTransition($match);

            $competition = $match->competition()->withoutGlobalScopes()->firstOrFail();
            $discipline = $competition->discipline()->withoutGlobalScopes()->firstOrFail();

            $previouslyAt = $match->scheduled_at;

            // A game-server result still waiting belongs to the play-through
            // that is being moved: the match will be played again (#421),
            // and the old line must not be confirmed for it (#429). It goes,
            // with a note on the timeline before the `rescheduled` row.
            if ($previouslyAt !== null) {
                $this->dropPendingServerReport($match);
            }

            $match->forceFill(['state' => MatchState::Scheduled, 'scheduled_at' => $at])->save();

            $this->history->handle(
                $match,
                $previouslyAt === null ? MatchHistoryKind::Scheduled : MatchHistoryKind::Rescheduled,
                new MatchHistoryPayload(
                    scheduledAt: $at->toIso8601String(),
                    previousScheduledAt: $previouslyAt?->toIso8601String(),
                ),
                $scheduledByUserId,
            );

            $this->announceWith($match, $competition, $discipline, $at);

            return $match->refresh();
        });
    }

    /**
     * Emits `MatchScheduled` for a match that has a time, once every one of
     * its slots holds a side; otherwise does nothing.
     *
     * Called by `handle()` and by `AdvanceBracket` when it fills a slot of a
     * match the desk has already timed. The dispatch is deferred to the
     * commit (`.ai/rules/app-modules-src.md`), so a refusal later in the
     * caller's transaction takes the announcement back with it.
     */
    public function announce(CompetitionMatch $match): void
    {
        if ($match->state !== MatchState::Scheduled || $match->scheduled_at === null) {
            return;
        }

        $competition = $match->competition()->withoutGlobalScopes()->firstOrFail();
        $discipline = $competition->discipline()->withoutGlobalScopes()->firstOrFail();

        $this->announceWith($match, $competition, $discipline, $match->scheduled_at);
    }

    private function announceWith(
        CompetitionMatch $match,
        Competition $competition,
        Discipline $discipline,
        CarbonInterface $at,
    ): void {
        $slots = MatchSlot::withoutBrandScope()
            ->where('competition_match_id', $match->id)
            ->orderBy('position')
            ->get(['entrant_id']);

        // A side still to come, or a bye: nothing GameOps could provision.
        if ($slots->isEmpty() || $slots->contains(fn (MatchSlot $slot): bool => $slot->entrant_id === null)) {
            return;
        }

        $entrantIds = array_values(array_map(strval(...), $slots->pluck('entrant_id')->all()));

        // The game travels only when its mode is run on a server: the
        // published capability is the one automation gate, whatever the
        // discipline's kind (D-GOP-30, A2 #780). No maps without a mode: the
        // pool is the mode's veto (D-GOP-08).
        $automatable = GameCatalogueEntry::capabilitiesFor($discipline->brand_id, $discipline->game_id, $discipline->game_mode)->automated;
        $gameMode = $automatable ? $discipline->game_mode : null;

        $scheduled = new MatchScheduled(
            matchId: $match->id,
            competitionId: $competition->id,
            eventId: $competition->event_id,
            brandId: $match->brand_id,
            gameId: $automatable ? $discipline->game_id : null,
            gameMode: $gameMode,
            round: $match->round,
            scheduledAt: $at->toIso8601String(),
            entrantIds: $entrantIds,
            memberUserIds: $this->rostersFor($entrantIds),
            bestOf: $this->bestOfFor($match),
            mapPool: $gameMode === null ? [] : ($discipline->map_pool ?? []),
            entrantNames: $this->namesFor($entrantIds),
        );

        // What `MatchCancelled` keys on (D-GOP-11): this match was announced.
        $match->forceFill(['announced_at' => now()])->save();

        DB::afterCommit(static function () use ($scheduled): void {
            event($scheduled);
        });
    }

    /**
     * The roster behind each side, keyed by entrant ULID. `withoutBrandScope()`
     * because a schedule may be written from a queue worker or the admin host,
     * where the scope reads zero rows (ADR-0029).
     *
     * @param  list<mixed>  $entrantIds
     * @return array<string, list<string>>
     */
    private function rostersFor(array $entrantIds): array
    {
        $rosters = [];

        foreach ($entrantIds as $entrantId) {
            /** @var Entrant|null $entrant */
            $entrant = Entrant::withoutBrandScope()->whereKey((string) $entrantId)->first();

            if ($entrant !== null) {
                $rosters[(string) $entrantId] = $entrant->memberUserIds();
            }
        }

        return $rosters;
    }

    /**
     * The stage's `settings.best_of` (every format's typed settings carry
     * it, default 1). Outside the brand scope: a schedule may be written
     * from a queue worker or the admin host (ADR-0029).
     */
    private function bestOfFor(CompetitionMatch $match): int
    {
        if ($match->stage_id === null) {
            return 1;
        }

        $stage = Stage::withoutBrandScope()->whereKey($match->stage_id)->first(['id', 'settings']);

        return $stage === null ? 1 : max(1, (int) (($stage->settings ?? [])['best_of'] ?? 1));
    }

    /**
     * Each side's team name (a solo entrant is a team of one, D-CMP-13),
     * keyed by entrant ULID in slot order — what the desk shows too
     * (`TournamentDesk`'s `$nameOf`).
     *
     * @param  list<string>  $entrantIds
     * @return array<string, string>
     */
    private function namesFor(array $entrantIds): array
    {
        $teamOf = Entrant::withoutBrandScope()
            ->whereIn('id', $entrantIds)
            ->pluck('competition_team_id', 'id');

        $teamNames = CompetitionTeam::withoutBrandScope()
            ->whereIn('id', $teamOf->values()->filter()->unique()->all())
            ->pluck('name', 'id');

        $names = [];

        foreach ($entrantIds as $entrantId) {
            $names[$entrantId] = (string) ($teamNames[$teamOf[$entrantId] ?? ''] ?? '—');
        }

        return $names;
    }

    private function dropPendingServerReport(CompetitionMatch $match): void
    {
        $report = $this->pendingServerReport($match);

        if ($report === null) {
            return;
        }

        $scores = $report->normalisedScores();
        $report->delete();

        $this->history->handle(
            $match,
            MatchHistoryKind::ServerResultRejected,
            new MatchHistoryPayload(scores: $scores, winnerEntrantId: $report->winner_entrant_id, note: __('The match was rescheduled. The game server result that was waiting was dropped.')),
        );
    }

    private function guardTransition(CompetitionMatch $match): void
    {
        if (! in_array($match->state, self::LEGAL_FROM_STATES, true)) {
            throw IllegalMatchStateTransitionException::forTransition($match, MatchState::Scheduled);
        }
    }
}
