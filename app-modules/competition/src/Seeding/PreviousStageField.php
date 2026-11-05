<?php

declare(strict_types=1);

namespace Konventix\Competition\Seeding;

use Illuminate\Support\Collection;
use Konventix\Competition\Enums\EntrantState;
use Konventix\Competition\Enums\StageFormat;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\Stage;
use Konventix\Competition\Models\Standing;
use Konventix\Competition\Standings\GrandPrixAdvancement;

/**
 * Who a `previous_stage` stage draws (board design §9.3): the top
 * `advance_count` of the preceding stage's standings, by placement and then
 * group — so a group stage hands on every group's winner before any
 * runner-up. `advance_count` sits on the stage people advance **out of**
 * (migration 2026_09_23_030000); null hands on everybody.
 *
 * Only entrants still in the competition count: a team that withdrew or was
 * disqualified between the stages is skipped and the next placement moves
 * up.
 *
 * ## A group stage interleaves per group (ruling T5, 2026-09-29)
 *
 * "By placement then group" is ambiguous the moment a group's own runner-up
 * tier ties more entrants than the remaining slots can take: a round robin
 * genuinely produces an unbreakable three-way cycle (`GroupStandingsCalculator`
 * ranks the tally by points then difference then seed, and a cycle ties all
 * three), and a single field-wide sort by `(placement, group)` then lets one
 * group's tied tail crowd out the other group's turn entirely — the opposite
 * of "the groups' winners first" (design ruling 2). So a `group_stage`
 * previous stage ranks **within each group** first — placement, then points,
 * then `entrant_id` as the always-decisive final tiebreak — into a 1..n
 * position per group, and only then interleaves the groups at each position:
 * every group's 1st before any group's 2nd, alphabetically by group where two
 * groups share a position. A non-group format keeps the plain field-wide sort,
 * where no such per-group ambiguity exists.
 */
final class PreviousStageField
{
    public function __construct(
        private readonly StageCompletion $completion,
    ) {}

    /**
     * @return list<string> entrant ULIDs in seed order
     */
    public function entrantIds(Stage $stage): array
    {
        $previous = $this->completion->previousOf($stage);

        if ($previous === null) {
            return [];
        }

        $active = Entrant::withoutBrandScope()
            ->where('brand_id', $stage->brand_id)
            ->where('competition_id', $stage->competition_id)
            ->whereIn('state', [EntrantState::Registered->value, EntrantState::CheckedIn->value])
            ->pluck('id')
            ->map(strval(...))
            ->all();

        if ($previous->isGrandPrix() && $previous->grandPrixSettings()->advancePerLobby + $previous->grandPrixSettings()->advanceFill > 0) {
            return $this->grandPrix($previous, $active);
        }

        $ordered = $previous->format === StageFormat::GroupStage->value
            ? $this->groupInterleaved($previous, $active)
            : $this->fieldWide($previous, $active);

        return $previous->advance_count === null
            ? $ordered
            : array_slice($ordered, 0, $previous->advance_count);
    }

    /**
     * The drivers of a finished Grand Prix stage that are level across the
     * cut of who advances (D-CMP-55); empty when the cut is clean.
     *
     * @return list<string>
     */
    public function tiedAtTheCut(Stage $previous): array
    {
        $rules = $previous->grandPrixSettings();

        if ($rules->advancePerLobby + $rules->advanceFill === 0) {
            return [];
        }

        return $this->advancement($previous, $this->activeEntrantIds($previous))->tied;
    }

    /**
     * A Grand Prix hands on the best k of every lobby plus the best of the
     * rest (D-CMP-55, `GrandPrixAdvancement`). A tie at a cut hands on nobody
     * of the tied: `GenerateBracket` refuses to draw while one stands, so what
     * is returned here is only ever the decided part.
     *
     * @param  array<int, string>  $active
     * @return list<string>
     */
    private function grandPrix(Stage $previous, array $active): array
    {
        return $this->advancement($previous, $active)->advancing;
    }

    /**
     * @param  array<int, string>  $active
     */
    private function advancement(Stage $previous, array $active): GrandPrixAdvancement
    {
        $rows = Standing::withoutBrandScope()
            ->where('brand_id', $previous->brand_id)
            ->where('stage_id', $previous->id)
            ->whereIn('entrant_id', $active)
            ->get(['entrant_id', 'group', 'placement']);

        $lines = [];

        foreach ($rows as $row) {
            $lines[] = ['entrant_id' => (string) $row->entrant_id, 'group' => $row->group, 'placement' => $row->placement];
        }

        return GrandPrixAdvancement::resolve($previous->grandPrixSettings(), $lines);
    }

    /**
     * @return array<int, string>
     */
    private function activeEntrantIds(Stage $stage): array
    {
        return Entrant::withoutBrandScope()
            ->where('brand_id', $stage->brand_id)
            ->where('competition_id', $stage->competition_id)
            ->whereIn('state', [EntrantState::Registered->value, EntrantState::CheckedIn->value])
            ->pluck('id')
            ->map(strval(...))
            ->all();
    }

    /**
     * @param  array<int, string>  $active
     * @return list<string>
     */
    private function fieldWide(Stage $previous, array $active): array
    {
        return array_values(Standing::withoutBrandScope()
            ->where('brand_id', $previous->brand_id)
            ->where('stage_id', $previous->id)
            ->whereIn('entrant_id', $active)
            ->orderByRaw('placement IS NULL')
            ->orderBy('placement')
            ->orderBy('group')
            ->orderByDesc('points')
            ->orderBy('entrant_id')
            ->pluck('entrant_id')
            ->map(strval(...))
            ->all());
    }

    /**
     * Ranks each group's own standings into a 1..n position — placement
     * ascending, points descending, `entrant_id` ascending as the final
     * tiebreak that always decides, even a genuine points tie — then
     * interleaves every group at each position: all 1sts, then all 2nds, and
     * so on, groups in alphabetical order within a shared position.
     *
     * @param  array<int, string>  $active
     * @return list<string>
     */
    private function groupInterleaved(Stage $previous, array $active): array
    {
        $rows = Standing::withoutBrandScope()
            ->where('brand_id', $previous->brand_id)
            ->where('stage_id', $previous->id)
            ->whereIn('entrant_id', $active)
            ->get(['entrant_id', 'group', 'placement', 'points']);

        /** @var Collection<int, array{position: int, group: string, entrant_id: string}> $positioned */
        $positioned = $rows
            ->groupBy(fn (Standing $standing): string => (string) $standing->group)
            ->flatMap(function (Collection $members, string $group): array {
                return $members
                    ->sort(fn (Standing $a, Standing $b): int => [$a->placement, -$a->points, $a->entrant_id]
                        <=> [$b->placement, -$b->points, $b->entrant_id])
                    ->values()
                    ->map(fn (Standing $standing, int $index): array => [
                        'position' => $index + 1,
                        'group' => $group,
                        'entrant_id' => (string) $standing->entrant_id,
                    ])
                    ->all();
            });

        return array_values($positioned
            ->sortBy([['position', 'asc'], ['group', 'asc']])
            ->pluck('entrant_id')
            ->map(strval(...))
            ->all());
    }
}
