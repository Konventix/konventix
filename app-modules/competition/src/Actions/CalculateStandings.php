<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions;

use Illuminate\Support\Facades\DB;
use Konventix\Competition\Enums\EntrantState;
use Konventix\Competition\Enums\MatchState;
use Konventix\Competition\Enums\StageFormat;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\MatchSlot;
use Konventix\Competition\Models\ScoreEntry;
use Konventix\Competition\Models\Stage;
use Konventix\Competition\Models\Standing;
use Konventix\Competition\Seeding\SignupField;
use Konventix\Competition\Seeding\SwissLateEntry;
use Konventix\Competition\Standings\LeaderboardStandingsCalculator;
use Konventix\Competition\Standings\MatchOutcome;
use Konventix\Competition\Standings\MatchSide;
use Konventix\Competition\Standings\ScoredEntry;
use Konventix\Competition\Standings\StandingEntry;
use Konventix\Competition\Standings\StandingsCalculatorRegistry;
use Konventix\Competition\Standings\StandingsEntrant;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\SystemOnly;

/**
 * Recomputes a stage's standings from its finished matches and persists them.
 *
 * The only writer, mirroring `GenerateBracket`: the calculators are pure and
 * this is where the database appears. Recomputing the whole stage rather than
 * adjusting rows as results arrive is deliberate — a correction to a match
 * played three rounds ago changes Buchholz for everyone who faced anyone
 * involved, and an incremental update that tried to chase that would be a
 * second, subtly different implementation of the ranking rules.
 *
 * Safe to run repeatedly. It upserts on `(stage_id, entrant_id)` and deletes
 * rows for entrants the recompute no longer ranks, so the table after a run
 * is exactly what the calculator returned — never a merge of this run and the
 * last one.
 *
 * **A leaderboard stage ranks here too** (design §7.2: "`CalculateStandings`
 * recomputes the stage wholesale as it already does"), and it is the one
 * branch in this class. The two paths meet only at `persist()`: a leaderboard
 * has no matches, so `LeaderboardStandingsCalculator` takes score entries
 * where the bracket calculators take outcomes and is deliberately a separate
 * class with a separate signature rather than one interface bent over both.
 * What they share is the table they land in, which has to be one table —
 * every page that reads standings reads `competition_standings`, whatever
 * produced them.
 *
 * An inner Action (ADR-0015 step 4, R22): its outer Actions call it with
 * `->handle()`; a listener or command dispatches it as a named system actor;
 * no person may dispatch it (`SystemOnly`).
 */
final class CalculateStandings implements AuthorizesRows, AuthorizingAction
{
    use SystemOnly;

    public function __construct(
        private readonly StandingsCalculatorRegistry $calculators,
        private readonly LeaderboardStandingsCalculator $leaderboard,
        private readonly SignupField $field,
    ) {}

    /**
     * @return list<StandingEntry>
     */
    public function handle(Stage $stage): array
    {
        $entrants = $this->entrants($stage);

        $entries = $stage->isLeaderboard()
            ? $this->leaderboard->calculate($entrants, $this->scoredEntries($stage), $stage->leaderboardSettings())
            : $this->calculators->get($stage->format)->calculate(
                $entrants,
                $this->outcomes($stage),
                array_merge($stage->settings ?? [], [
                    // The stage's last round, which finished matches alone
                    // cannot reveal: a half-played bracket and a finished one
                    // look the same to a calculator that only sees results.
                    'final_round' => $this->finalRound($stage),
                ], $stage->isGrandPrix() ? ['_lobbies' => $this->lobbies($stage)] : [], $this->isSwiss($stage) ? [
                    // Late entrants and what a missed round scores (#793).
                    '_entry_rounds' => $stage->entry_rounds ?? [],
                    'missed_round_points' => SwissLateEntry::missedRoundPoints($stage),
                ] : []),
            );

        $this->persist($stage, $entries);

        return $entries;
    }

    /**
     * A leaderboard stage's entries, reduced to what its calculator needs
     * (design §7.2).
     *
     * Unverified rows travel with the rest, carrying their state: "only
     * verified entries count" is a ranking rule and belongs where the ranking
     * is proved, not in this query's `where` clause.
     *
     * @return list<ScoredEntry>
     */
    public function scoredEntries(Stage $stage): array
    {
        return array_values(ScoreEntry::withoutBrandScope()
            ->where('brand_id', $stage->brand_id)
            ->where('stage_id', $stage->id)
            ->orderBy('heat')
            ->orderBy('created_at')
            ->get()
            ->map(fn (ScoreEntry $entry): ScoredEntry => new ScoredEntry(
                entrantId: $entry->entrant_id,
                value: $entry->value,
                heat: $entry->heat,
                verified: $entry->isVerified(),
            ))
            ->all());
    }

    /**
     * The finished matches of a stage, reduced to what a calculator needs.
     *
     * @return list<MatchOutcome>
     */
    public function outcomes(Stage $stage): array
    {
        $matches = CompetitionMatch::withoutBrandScope()
            ->where('brand_id', $stage->brand_id)
            ->where('stage_id', $stage->id)
            ->where('state', MatchState::Finished->value)
            ->orderBy('round')
            ->orderBy('position')
            ->get();

        // Read through `withoutBrandScope()` like everything above, not through
        // the `slots` relation: a desk request on the admin host resolves no
        // brand, `BrandScope` empties the relation, and every match came back
        // with no sides — a table of zero wins, and a Swiss round paired from it
        // repeated round one (#792).
        $slots = MatchSlot::withoutBrandScope()
            ->where('brand_id', $stage->brand_id)
            ->whereIn('competition_match_id', $matches->pluck('id'))
            ->orderBy('position')
            ->get()
            ->groupBy('competition_match_id');

        $outcomes = [];

        foreach ($matches as $match) {
            $sides = [];

            foreach ($slots->get($match->id, []) as $slot) {
                if ($slot->entrant_id === null) {
                    // An unfilled slot is a bye, not a side that scored zero.
                    continue;
                }

                $sides[] = new MatchSide($slot->entrant_id, $slot->score);
            }

            $outcomes[] = new MatchOutcome(
                round: $match->round,
                sides: $sides,
                bracket: $match->bracket,
                winnerEntrantId: $match->winner_entrant_id,
                position: $match->position,
            );
        }

        return $stage->format === StageFormat::Swiss->value
            ? [...$outcomes, ...$this->swissByes($stage)]
            : $outcomes;
    }

    /**
     * The byes of a Swiss stage, as the one-sided wins the calculator scores
     * (#792, D-CMP-65).
     *
     * An odd field leaves one entrant out of every round, and a bye is not a
     * match: nothing is stored for it. It is read off the draw instead —
     * whoever of the field the stage was drawn from sits in no match of a
     * round that exists has the bye of that round, and it is a win. Without
     * this the entrant who sat out scored nothing and, ranked last, sat out
     * again.
     *
     * Only the entrants still in the field get one: a withdrawn or
     * disqualified entrant stays in `drawn_entrant_ids` and would otherwise be
     * credited a bye in every later round (#793).
     *
     * @return list<MatchOutcome>
     */
    private function swissByes(Stage $stage): array
    {
        $field = $this->swissField($stage);

        if ($field === []) {
            return [];
        }

        $entryRounds = $stage->entry_rounds ?? [];

        $matches = CompetitionMatch::withoutBrandScope()
            ->where('brand_id', $stage->brand_id)
            ->where('stage_id', $stage->id)
            ->pluck('round', 'id');

        $playing = [];

        MatchSlot::withoutBrandScope()
            ->where('brand_id', $stage->brand_id)
            ->whereIn('competition_match_id', $matches->keys())
            ->whereNotNull('entrant_id')
            ->get(['competition_match_id', 'entrant_id'])
            ->each(function (MatchSlot $slot) use ($matches, &$playing): void {
                $playing[(int) $matches[$slot->competition_match_id]][(string) $slot->entrant_id] = true;
            });

        $byes = [];

        foreach ($matches->unique()->sort() as $round) {
            foreach ($field as $entrantId) {
                // A round before a late entrant joined was missed, not a bye
                // (#793): the calculator scores it by the stage's setting.
                if ((int) $round < (int) ($entryRounds[$entrantId] ?? 1)) {
                    continue;
                }

                if (! isset($playing[(int) $round][$entrantId])) {
                    $byes[] = new MatchOutcome(
                        round: (int) $round,
                        sides: [new MatchSide($entrantId)],
                        winnerEntrantId: $entrantId,
                    );
                }
            }
        }

        return $byes;
    }

    private function isSwiss(Stage $stage): bool
    {
        return $stage->format === StageFormat::Swiss->value;
    }

    /**
     * The drawn field of a Swiss stage that is still playing: withdrawn and
     * disqualified entrants are out of it (#793).
     *
     * @return list<string>
     */
    private function swissField(Stage $stage): array
    {
        $drawn = array_map(strval(...), $stage->drawn_entrant_ids ?? []);

        if ($drawn === []) {
            return [];
        }

        return array_values(array_map(strval(...), Entrant::withoutBrandScope()
            ->where('brand_id', $stage->brand_id)
            ->where('competition_id', $stage->competition_id)
            ->whereIn('id', $drawn)
            ->whereIn('state', [EntrantState::Registered->value, EntrantState::CheckedIn->value])
            ->orderBy('id')
            ->pluck('id')
            ->all()));
    }

    /**
     * Which lobby each driver of a fixed Grand Prix stage races in, read from
     * every match of the stage including those not raced yet, so the table
     * names the lobbies from the first minute (D-CMP-54).
     *
     * @return array<string, int> entrant ULID => lobby position
     */
    private function lobbies(Stage $stage): array
    {
        $lobbies = [];

        $slots = MatchSlot::withoutBrandScope()
            ->where('brand_id', $stage->brand_id)
            ->whereNotNull('entrant_id')
            ->whereIn('competition_match_id', CompetitionMatch::withoutBrandScope()
                ->select('id')
                ->where('brand_id', $stage->brand_id)
                ->where('stage_id', $stage->id)
                ->where('round', 1))
            ->get(['competition_match_id', 'entrant_id']);

        $positions = CompetitionMatch::withoutBrandScope()
            ->where('brand_id', $stage->brand_id)
            ->whereIn('id', $slots->pluck('competition_match_id'))
            ->pluck('position', 'id');

        foreach ($slots as $slot) {
            $lobbies[(string) $slot->entrant_id] = (int) $positions[$slot->competition_match_id];
        }

        return $lobbies;
    }

    private function finalRound(Stage $stage): int
    {
        return (int) CompetitionMatch::withoutBrandScope()
            ->where('brand_id', $stage->brand_id)
            ->where('stage_id', $stage->id)
            ->max('round');
    }

    /**
     * Who is ranked.
     *
     * A leaderboard has no draw, so its field is `SignupField`'s: where the
     * competition checks in, the checked-in only. Ranking every registered
     * entrant put the no-shows of a check-in competition on the public board
     * at a shared last place (final review, part 1, I6). A bracket keeps the
     * wider field — its calculators rank from the matches, and an entrant who
     * played is in them whatever its check-in says.
     *
     * @return list<StandingsEntrant>
     */
    private function entrants(Stage $stage): array
    {
        $states = $stage->isLeaderboard()
            ? $this->field->seedableStates($stage)
            : [EntrantState::Registered->value, EntrantState::CheckedIn->value];

        // A Grand Prix table ranks the stage's own field: the drivers it was
        // drawn from, not everybody who is entered in the competition — the
        // second stage of a tournament holds twelve of twenty-four.
        //
        // So does a Swiss table (#793): the field it was drawn from plus its
        // late entrants. Every registered entrant of the competition would put
        // a check-in no-show, who was never drawn, into round two's pairing.
        $field = match (true) {
            $stage->isGrandPrix() => array_map(strval(...), $stage->drawn_entrant_ids ?? []),
            // A Swiss stage drawn by a path that kept no field has nothing to narrow to.
            $this->isSwiss($stage) && $stage->drawn_entrant_ids !== null => array_map(strval(...), $stage->drawn_entrant_ids),
            default => null,
        };

        return array_values(Entrant::withoutBrandScope()
            ->where('brand_id', $stage->brand_id)
            ->where('competition_id', $stage->competition_id)
            ->whereIn('state', $states)
            ->when($field !== null, fn ($query) => $query->whereIn('id', $field))
            ->orderByRaw('seed IS NULL')
            ->orderBy('seed')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->map(fn (Entrant $entrant): StandingsEntrant => new StandingsEntrant($entrant->id, $entrant->seed))
            ->all());
    }

    /**
     * @param  list<StandingEntry>  $entries
     */
    private function persist(Stage $stage, array $entries): void
    {
        DB::transaction(function () use ($stage, $entries): void {
            $now = now();
            $keep = [];

            foreach ($entries as $entry) {
                $standing = Standing::withoutBrandScope()->firstOrNew([
                    'stage_id' => $stage->id,
                    'entrant_id' => $entry->entrantId,
                ]);

                $standing->fill([
                    'competition_id' => $stage->competition_id,
                    'group' => $entry->group,
                    'placement' => $entry->placement,
                    'wins' => $entry->wins,
                    'losses' => $entry->losses,
                    'draws' => $entry->draws,
                    'points' => $entry->points,
                    'score' => $entry->score,
                    'tiebreaker' => $entry->tiebreaker,
                    'computed_at' => $now,
                ]);

                // brand_id from the stage, not ambient context (ADR-0010).
                $standing->forceFill(['brand_id' => $stage->brand_id])->save();

                $keep[] = $standing->id;
            }

            // Anything the recompute did not produce no longer belongs in the
            // table — a withdrawn entrant must disappear from the standings,
            // not linger at their last known placement.
            Standing::withoutBrandScope()
                ->where('stage_id', $stage->id)
                ->whereNotIn('id', $keep === [] ? [''] : $keep)
                ->delete();
        });
    }
}
