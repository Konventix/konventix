<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions\Concerns;

use Illuminate\Support\Facades\DB;
use Konventix\Competition\Events\EntrantUpdated;
use Konventix\Competition\Models\CompetitionTeam;
use Konventix\Competition\Models\Entrant;

/**
 * `EntrantUpdated` (F3d, D-RES-05): the entries of a team restated after a
 * change no lifecycle event announces — a roster change, a rename, an undone
 * check-in. Built where the change is, from the rows as they stand after it
 * (the state `SyncEntrantCompleteness` just derived included), and dispatched
 * after the commit like every other contract event here, so a refused or
 * rolled-back change announces nothing.
 *
 * Only entries that hold a slot are restated: a withdrawn or disqualified
 * entry said its last word with `EntrantWithdrawn`.
 */
trait AnnouncesEntrants
{
    /**
     * Every entry of `$team` that holds a slot, in entry order — a team
     * entered in two competitions changes both.
     */
    protected function announceEntrantsOf(CompetitionTeam $team): void
    {
        $entrants = Entrant::withoutBrandScope()
            ->where('brand_id', $team->brand_id)
            ->where('competition_team_id', $team->getKey())
            ->whereIn('state', Entrant::slotHoldingStates())
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        if ($entrants->isEmpty()) {
            return;
        }

        $roster = $team->memberUserIds();

        foreach ($entrants as $entrant) {
            $this->announceEntrant($entrant, $team, $roster);
        }
    }

    /**
     * One entry, as it stands now. `$roster` is the team's, when the caller
     * already read it.
     *
     * @param  list<string>|null  $roster
     */
    protected function announceEntrant(Entrant $entrant, CompetitionTeam $team, ?array $roster = null): void
    {
        $updated = new EntrantUpdated(
            entrantId: (string) $entrant->getKey(),
            competitionId: $entrant->competition_id,
            competitionTeamId: (string) $team->getKey(),
            // Teams are per event (D-CMP-14), so the team's event is the entry's.
            eventId: $team->event_id,
            brandId: $entrant->brand_id,
            teamName: $team->name,
            memberUserIds: $roster ?? $team->memberUserIds(),
            state: $entrant->state->value,
            at: now()->toIso8601String(),
        );

        DB::afterCommit(static function () use ($updated): void {
            event($updated);
        });
    }
}
