<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Competition\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Competition\Actions\Concerns\LocksEntryTickets;
use Konventix\Competition\Actions\Concerns\RecordsPlanning;
use Konventix\Competition\Actions\Concerns\TransitionsCompetitionStatus;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Enums\Permission;
use Konventix\Competition\Events\CompetitionFinished;
use Konventix\Competition\Exceptions\IllegalCompetitionStateTransitionException;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\Stage;
use Konventix\Competition\Seeding\StageCompletion;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;

/**
 * Closes the tournament: `Running → Finished` (D-CMP-15, design §4).
 * Standings are final from here, and the only remaining state change is
 * `EventArchived` freezing it as history — which adds no state of its own.
 *
 * Driven by the organizer today. The automatic call, when the last stage's
 * final result lands, hangs off the result Actions of §8 and comes with
 * them; both paths end up here rather than writing the state themselves.
 *
 * A multi-stage competition still waits for its last stage to be done
 * (board design §9.3, ruling 1 of the board plan) — the organizer presses
 * Finish either way, but a last stage still being played refuses it.
 */
final class FinishCompetition implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksConsoleBrand;
    use LocksEntryTickets;
    use RecordsPlanning;
    use TransitionsCompetitionStatus;

    public function __construct(
        private readonly StageCompletion $completion,
    ) {}

    public static function capability(): BackedEnum
    {
        return Permission::ManageCompetitions;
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

    public function handle(Competition $competition): Competition
    {
        return DB::transaction(function () use ($competition): Competition {
            $this->guardLastStageIsDone($competition);

            $competition = $this->transition($competition, CompetitionStatus::Finished);

            // D-CMP-39, ADR-0085: locks end at the latest with the
            // competition — nothing rests on a player's ticket any more.
            $this->releaseCompetitionEntryTickets($competition);

            $this->recordPlanning('competition.finished', (string) $competition->getKey(), $competition->brand_id, ['name' => $competition->name]);

            DB::afterCommit(static function () use ($competition): void {
                event(new CompetitionFinished(
                    competitionId: $competition->id,
                    eventId: $competition->event_id,
                    disciplineId: $competition->discipline_id,
                    brandId: $competition->brand_id,
                    status: $competition->status->value,
                    at: now()->toIso8601String(),
                ));
            });

            return $competition;
        });
    }

    /**
     * A multi-stage competition finishes once its last stage is done (board
     * design §9.3). The organizer still presses Finish — an automatic finish
     * would lock the desk out of correcting the final (ruling 1 of the board
     * plan). A single-stage competition keeps today's behaviour.
     */
    private function guardLastStageIsDone(Competition $competition): void
    {
        $stages = Stage::withoutBrandScope()
            ->where('brand_id', $competition->brand_id)
            ->where('competition_id', $competition->id)
            ->count();

        if ($stages < 2) {
            return;
        }

        $last = $this->completion->lastOf($competition->brand_id, $competition->id);

        if ($last !== null && ! $this->completion->isDone($last)) {
            throw IllegalCompetitionStateTransitionException::forFinishPrecondition(
                $competition->id,
                'its last stage is not done yet — play it out (or close the leaderboard) first.',
            );
        }
    }
}
