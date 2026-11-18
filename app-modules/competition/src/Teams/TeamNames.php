<?php

declare(strict_types=1);

namespace Konventix\Competition\Teams;

use Konventix\Competition\Enums\EntrantState;
use Konventix\Competition\Models\CompetitionTeam;
use Konventix\Competition\Models\Entrant;

/**
 * Whether a team name is free **within a competition** (#798, D-CMP-74).
 *
 * A team belongs to an event and may play in several of its competitions, and
 * a person's solo team is named after their handle in each; so a name has to
 * be unique only among the entries of one competition, where two sides with
 * the same label would be told apart by nobody on the table or the stream
 * overlay. The old `(brand_id, event_id, name)` index was stricter than that
 * and made the desk's 1v1 auto-team collide with the person's own team in the
 * event's other competition.
 *
 * **Same name** means the same after trimming, collapsing inner spaces and
 * lowercasing (`Griffins` and ` griffins ` clash). Compared in PHP, not SQL:
 * a competition's field is a few hundred rows at most, and the database's
 * `lower()` follows its locale, which is not reliably Unicode-aware.
 *
 * **Which entries count:** every entry of the competition that has not
 * withdrawn (a disqualified side is still on the table). A team that is not
 * entered anywhere holds no name against anybody, so creating a team checks
 * nothing; the check is made where a team enters (`RegistersEntrants`, which
 * both `EnterCompetition` and `AddEntrant` use, and with them the token API
 * and the MCP tools) and where a name changes (`RenameTeam`). Joining by code,
 * the desk's fill-up and a move change a roster, never a name.
 *
 * Escapes `BrandScope`: the desk runs on the admin host.
 */
final class TeamNames
{
    /** The comparison form of a name. */
    public static function normalize(string $name): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $name)));
    }

    /**
     * Whether another entry of the competition already goes by this name.
     *
     * @param  string|null  $exceptTeamId  the team asking: its own entry is not a clash
     */
    public function isTaken(string $brandId, string $competitionId, string $name, ?string $exceptTeamId = null): bool
    {
        return in_array(self::normalize($name), $this->namesIn($brandId, [$competitionId], $exceptTeamId), true);
    }

    /**
     * The first free variant of a name ("Griffins-2", "Griffins-3", ...) in
     * every one of these competitions, for the sentence that says "taken".
     *
     * @param  list<string>  $competitionIds
     */
    public function suggest(string $brandId, array $competitionIds, string $name, ?string $exceptTeamId = null): string
    {
        $taken = $this->namesIn($brandId, $competitionIds, $exceptTeamId);
        $base = trim((string) preg_replace('/\s+/u', ' ', $name));

        for ($n = 2; $n < 1000; $n++) {
            $candidate = $base.'-'.$n;

            if (! in_array(self::normalize($candidate), $taken, true)) {
                return $candidate;
            }
        }

        return $base.'-'.bin2hex(random_bytes(2));
    }

    /**
     * The competitions in which this team holds an entry that has not
     * withdrawn: where a rename has to be checked.
     *
     * @return list<string>
     */
    public function competitionsOf(CompetitionTeam $team): array
    {
        return array_values(Entrant::withoutBrandScope()
            ->where('brand_id', $team->brand_id)
            ->where('competition_team_id', $team->getKey())
            ->where('state', '!=', EntrantState::Withdrawn->value)
            ->pluck('competition_id')
            ->map(strval(...))
            ->unique()
            ->all());
    }

    /**
     * The competitions of this list in which another entry already goes by
     * the name.
     *
     * @param  list<string>  $competitionIds
     * @return list<string>
     */
    public function competitionsTaking(string $brandId, array $competitionIds, string $name, ?string $exceptTeamId = null): array
    {
        $wanted = self::normalize($name);

        return array_values(array_filter(
            $competitionIds,
            fn (string $id): bool => in_array($wanted, $this->namesIn($brandId, [$id], $exceptTeamId), true),
        ));
    }

    /**
     * The normalized names of the live entries in these competitions.
     *
     * @param  list<string>  $competitionIds
     * @return list<string>
     */
    private function namesIn(string $brandId, array $competitionIds, ?string $exceptTeamId): array
    {
        if ($competitionIds === []) {
            return [];
        }

        $teamIds = Entrant::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->whereIn('competition_id', $competitionIds)
            ->where('state', '!=', EntrantState::Withdrawn->value)
            ->when($exceptTeamId !== null, fn ($query) => $query->where('competition_team_id', '!=', $exceptTeamId))
            ->pluck('competition_team_id');

        return array_values(CompetitionTeam::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->whereIn('id', $teamIds)
            ->pluck('name')
            ->map(fn (mixed $name): string => self::normalize((string) $name))
            ->all());
    }
}
