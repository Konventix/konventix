<?php

declare(strict_types=1);

namespace Konventix\Competition\Console;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Konventix\Competition\Events\EntrantAnnounced;
use Konventix\Competition\Models\CompetitionTeam;
use Konventix\Competition\Models\CompetitionTeamMember;
use Konventix\Competition\Models\Entrant;

/**
 * Re-emits `EntrantAnnounced` for every entry of every brand, in every state,
 * so a read model created after the entries were made can be backfilled —
 * the first one is Resources' seat overlay (F3d, D-RES-05,
 * `resource_competition_entrants`). The `competition:announce-competitions`
 * pattern: only a projection listens, so the command can run any number of
 * times, and once every row is projected a run changes nothing. It never
 * re-emits `EntrantRegistered`, which the metrics count.
 *
 * Each entry carries its team's name and roster as they are now, read in two
 * batched queries per chunk, and `at` is the moment the chunk was read — a
 * live change after that is newer and wins in the consumer.
 *
 * `withoutBrandScope()` is load-bearing: the CLI resolves no brand. No module
 * gate either: only projections listen, and each decides for itself.
 */
final class AnnounceEntrantsCommand extends Command
{
    protected $signature = 'competition:announce-entrants {--chunk=500 : Entries per database round trip}';

    protected $description = 'Re-emit EntrantAnnounced for every competition entry so downstream read models can be backfilled';

    public function handle(): int
    {
        $chunk = max(1, (int) $this->option('chunk'));
        $announced = 0;

        Entrant::withoutBrandScope()
            ->orderBy('id')
            ->chunkById($chunk, function (Collection $entrants) use (&$announced): void {
                $at = now()->toIso8601String();
                $teamIds = $entrants->pluck('competition_team_id')->unique()->values()->all();

                $teams = CompetitionTeam::withoutBrandScope()->whereIn('id', $teamIds)->get()->keyBy('id');
                $rosters = CompetitionTeamMember::withoutBrandScope()
                    ->whereIn('competition_team_id', $teamIds)
                    ->orderBy('created_at')
                    ->orderBy('id')
                    ->get(['competition_team_id', 'user_id'])
                    ->groupBy('competition_team_id');

                /** @var Entrant $entrant */
                foreach ($entrants as $entrant) {
                    /** @var CompetitionTeam|null $team */
                    $team = $teams->get($entrant->competition_team_id);

                    // A team removed under its entry leaves nothing to label.
                    if ($team === null) {
                        continue;
                    }

                    event(new EntrantAnnounced(
                        entrantId: (string) $entrant->getKey(),
                        competitionId: $entrant->competition_id,
                        competitionTeamId: (string) $team->getKey(),
                        eventId: $team->event_id,
                        brandId: $entrant->brand_id,
                        teamName: $team->name,
                        memberUserIds: array_values(array_map(
                            strval(...),
                            ($rosters->get($team->getKey()) ?? collect())->pluck('user_id')->all(),
                        )),
                        state: $entrant->state->value,
                        at: $at,
                    ));

                    $announced++;
                }
            });

        $this->components->info("Announced {$announced} entrant(s).");

        return self::SUCCESS;
    }
}
