<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions;

use BackedEnum;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Konventix\Competition\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Competition\Actions\Concerns\ChecksParticipant;
use Konventix\Competition\Actions\Concerns\GuardsCompetitionLifecycle;
use Konventix\Competition\Actions\Concerns\ReadsArguments;
use Konventix\Competition\Board\Events\MatchStarted;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Enums\MatchHistoryKind;
use Konventix\Competition\Enums\MatchState;
use Konventix\Competition\Enums\Permission;
use Konventix\Competition\Exceptions\CompetitionLifecycleException;
use Konventix\Competition\Exceptions\IllegalMatchStateTransitionException;
use Konventix\Competition\Exceptions\ResultSubmissionException;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Competition\Models\Discipline;
use Konventix\Competition\Models\GameCatalogueEntry;
use Konventix\Competition\Models\MatchSlot;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;

/**
 * Starts a match (board design §4.4, D-CMP-29): `scheduled` — or `pending`
 * with both sides, when the desk starts an untimed match — becomes `live`,
 * `started_at` is stamped and a `started` history row names who did it.
 *
 * Callers: the desk and the board's Tree tab (`ManageSchedule`), a member of
 * either side on the match page, later GameOps' `MatchSessionLive` listener
 * with the session's own `$at`.
 *
 * **Starting twice is a no-op, not an error**: two sides pressing the button
 * at once is the normal case. The second call returns the live match
 * untouched and writes nothing.
 *
 * Refused: a bye or a slot still to come, a finished or cancelled match, a
 * disputed match, and any competition that is not `SignupClosed`/`Running`.
 *
 * **A match a game server runs is timed, not started, when it has no time
 * yet** (#816). GameOps provisions a match only once it is announced, and
 * `ScheduleMatch` announces only a timed one: started untimed, the match was
 * live with no server, no TMT2 match and no connect address (three times at
 * SX31). Such a start goes through `ScheduleMatch` with the moment of the
 * click instead; the session sets the match live once its server is
 * configured (`ProjectMatchSessionLive`, which calls this Action with a time
 * already set). The answer is then the `scheduled` match, so a caller can say
 * that the server is being prepared.
 *
 * ADR-0015 step 4 (R24): `platform.authenticated`; `authorize()` serves the sides
 * and the desk, see below.
 */
final class StartMatch implements AuthorizesRows, AuthorizingAction
{
    use ChecksConsoleBrand;
    use ChecksParticipant;
    use GuardsCompetitionLifecycle;
    use ReadsArguments;

    public function __construct(
        private readonly RecordMatchHistory $history,
        private readonly ScheduleMatch $schedule,
    ) {}

    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    /**
     * R24: the desk with `manage-schedule` on the console (board design
     * §4.4), or a player of one of the match's sides on its brand host, each
     * naming themselves as the starter (the desk may name nobody); a system
     * actor (`competition:session-live`) always.
     */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        if ($actor->type === ActorType::System) {
            return true;
        }

        $match = $this->argument($arguments, 0, 'match');
        $startedBy = $this->argument($arguments, 1, 'startedByUserId');

        if (! $match instanceof CompetitionMatch) {
            return false;
        }

        if ($actor->can(Permission::ManageSchedule) && $this->mayActOnBrand($actor, $match->brand_id)) {
            return $startedBy === null || $this->actsAsThemselves($actor, $startedBy);
        }

        return $this->onRequestBrand($match->brand_id)
            && $this->actsAsThemselves($actor, $startedBy)
            && $this->playsIn($actor, $match);
    }

    public function handle(
        CompetitionMatch $match,
        ?string $startedByUserId = null,
        ?CarbonInterface $at = null,
    ): CompetitionMatch {
        return DB::transaction(function () use ($match, $startedByUserId, $at): CompetitionMatch {
            $competition = $this->lockedCompetition($match->competition_id);

            if (! in_array($competition->status, [CompetitionStatus::SignupClosed, CompetitionStatus::Running], true)) {
                throw CompetitionLifecycleException::notPlaying($competition->id, $competition->status);
            }

            $this->rereadMatchUnderLock($match);

            if ($match->state === MatchState::Live) {
                return $match;
            }

            if (! in_array($match->state, [MatchState::Pending, MatchState::Scheduled], true)) {
                throw IllegalMatchStateTransitionException::forTransition($match, MatchState::Live);
            }

            if ($match->isDisputed()) {
                throw ResultSubmissionException::cannotStart($match->id, 'disputed');
            }

            $sides = MatchSlot::withoutBrandScope()
                ->where('brand_id', $match->brand_id)
                ->where('competition_match_id', $match->id)
                ->whereNotNull('entrant_id')
                ->count();

            if ($sides < 2) {
                throw ResultSubmissionException::cannotStart($match->id, $sides === 1 ? 'bye' : 'side');
            }

            // #816: GameOps starts a game-server match; an untimed one is timed now and announced instead.
            if ($match->scheduled_at === null && $this->runsOnAGameServer($competition)) {
                return $this->schedule->handle($match, $at ?? now(), $startedByUserId);
            }

            $startedAt = $at ?? now();

            $match->forceFill(['state' => MatchState::Live, 'started_at' => $startedAt])->save();

            $this->history->handle($match, MatchHistoryKind::Started, null, $startedByUserId);

            $started = new MatchStarted(
                matchId: $match->id,
                competitionId: $competition->id,
                eventId: $competition->event_id,
                brandId: $match->brand_id,
                startedAt: $startedAt->toIso8601String(),
            );

            DB::afterCommit(static function () use ($started): void {
                event($started);
            });

            return $match->refresh();
        });
    }

    /**
     * Whether the competition's game mode is run on a game server — the one
     * automation gate, as `ScheduleMatch` reads it (D-GOP-30, A2 #780).
     */
    private function runsOnAGameServer(Competition $competition): bool
    {
        /** @var Discipline|null $discipline */
        $discipline = Discipline::withoutBrandScope()->whereKey($competition->discipline_id)->first();

        return $discipline !== null
            && GameCatalogueEntry::capabilitiesFor($discipline->brand_id, $discipline->game_id, $discipline->game_mode)->automated;
    }
}
