<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Competition\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Competition\Actions\Concerns\LocksEntryTickets;
use Konventix\Competition\Actions\Concerns\RecordsPlanning;
use Konventix\Competition\Actions\Concerns\RetractsAnnouncement;
use Konventix\Competition\Actions\Concerns\TransitionsCompetitionStatus;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Enums\MatchCancellationReason;
use Konventix\Competition\Enums\MatchState;
use Konventix\Competition\Enums\Permission;
use Konventix\Competition\Events\CompetitionCancelled;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;

/**
 * Calls a competition off (D-CMP-15, design §4). Reachable from `Draft`,
 * `Published`, `SignupClosed` and `Running` — never from `Finished`: a
 * tournament that was played to its end is history, and cancelling it would
 * throw away standings people hold.
 *
 * The page stays visible and marked rather than disappearing; the entrants
 * and the drawn bracket stay too. Agenda strikes the block from the
 * published programme when it hears this (timetable design §4).
 */
final class CancelCompetition implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksConsoleBrand;
    use LocksEntryTickets;
    use RecordsPlanning;
    use RetractsAnnouncement, TransitionsCompetitionStatus;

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
            $from = $competition->status->value;
            $competition = $this->transition($competition, CompetitionStatus::Cancelled);

            $this->recordPlanning('competition.cancelled', (string) $competition->getKey(), $competition->brand_id, ['name' => $competition->name, 'from' => $from]);

            // D-CMP-39, ADR-0085: locks end at the latest with the
            // competition — nothing rests on a player's ticket any more.
            $this->releaseCompetitionEntryTickets($competition);

            // Every announced match still to be played is off (D-GOP-11);
            // a finished one stays announced, it was played.
            CompetitionMatch::withoutBrandScope()
                ->where('brand_id', $competition->brand_id)
                ->where('competition_id', $competition->id)
                ->whereNotNull('announced_at')
                ->whereIn('state', [MatchState::Scheduled->value, MatchState::Live->value])
                ->orderBy('id')
                ->get()
                ->each(fn (CompetitionMatch $match) => $this->retractAnnouncement($match, MatchCancellationReason::Cancelled));

            DB::afterCommit(static function () use ($competition): void {
                event(new CompetitionCancelled(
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
}
