<?php

declare(strict_types=1);

namespace Konventix\Competition\Standings;

use Konventix\Competition\Data\GrandPrixSettings;
use Konventix\Competition\Models\Stage;
use Konventix\Competition\Models\Standing;

/**
 * Who a Grand Prix stage hands on (D-CMP-55, ADR-0097): the best k of every
 * lobby, plus the best `advance_fill` of everybody who is left, so the next
 * stage fills its lobbies — the way the best third-placed teams fill a
 * knockout. A reshuffled stage has no lobbies and takes the best
 * `k × lobbies + fill` of the overall table.
 *
 * Pure: standings rows in, a verdict out, so the console, the public page and
 * `PreviousStageField` cannot disagree about who is through.
 *
 * ## A tie at the cut is not decided here
 *
 * Rows that share a placement across a cut are *tied*, and none of them is
 * reported as advancing — not by entrant id, not by anything else (#646). The
 * verdict lists them in `tied`, the draw of the next stage refuses until the
 * organizers have ruled (`DecideStageTie` writes `tie_order`, the calculator's
 * last tiebreaker), and the next call finds the cut clean.
 *
 * The cuts are settled in order: the lobby cuts first, and only when every one
 * of those is clean the cut between the fill-ups. A tied driver of a lobby cut
 * might still drop into the pool the fill-ups are taken from, so judging the
 * pool before the ruling would judge it twice.
 */
final readonly class GrandPrixAdvancement
{
    /**
     * @param  list<string>  $advancing  confirmed, best first (placement, then lobby)
     * @param  list<string>  $fillers  the advancing that came in as fill-ups
     * @param  list<string>  $tied  undecided at a cut: the organizers rule first
     */
    public function __construct(
        public array $advancing,
        public array $fillers,
        public array $tied,
    ) {}

    /**
     * The marks the tables print, `entrant => advances | filler | tie`, for a
     * Grand Prix stage that hands drivers on and has a result to show; empty
     * for everything else.
     *
     * @param  iterable<Standing>  $rows
     * @return array<string, string>
     */
    public static function marksFor(Stage $stage, iterable $rows): array
    {
        if (! $stage->isGrandPrix()) {
            return [];
        }

        $rules = $stage->grandPrixSettings();
        $lines = [];
        $scored = false;

        foreach ($rows as $row) {
            $lines[] = ['entrant_id' => (string) $row->entrant_id, 'group' => $row->group, 'placement' => $row->placement];
            $scored = $scored || $row->points > 0;
        }

        if (! $scored || $rules->advancePerLobby + $rules->advanceFill === 0) {
            return [];
        }

        $verdict = self::resolve($rules, $lines);
        $marks = [];

        foreach ($verdict->advancing as $id) {
            $marks[$id] = in_array($id, $verdict->fillers, true) ? 'filler' : 'advances';
        }

        foreach ($verdict->tied as $id) {
            $marks[$id] = 'tie';
        }

        return $marks;
    }

    public function isDecided(): bool
    {
        return $this->tied === [];
    }

    /**
     * @param  list<array{entrant_id: string, group: string|null, placement: int}>  $rows  the stage's standings
     */
    public static function resolve(GrandPrixSettings $rules, array $rows): self
    {
        usort($rows, static fn (array $a, array $b): int => [$a['placement'], (string) $a['group'], $a['entrant_id']]
            <=> [$b['placement'], (string) $b['group'], $b['entrant_id']]);

        $field = count($rows);
        $perLobby = $rules->advancePerLobby;

        if ($rules->isFixed() && $perLobby > 0 && $rows !== [] && $rows[0]['group'] !== null) {
            return self::fixed($rules, $rows);
        }

        $take = $rules->advanceCount($field);

        return self::overall($rows, $take);
    }

    /**
     * @param  list<array{entrant_id: string, group: string|null, placement: int}>  $rows
     */
    private static function fixed(GrandPrixSettings $rules, array $rows): self
    {
        $direct = [];
        $tied = [];
        $rest = [];

        $byLobby = [];

        foreach ($rows as $row) {
            $byLobby[(string) $row['group']][] = $row;
        }

        foreach ($byLobby as $lobby) {
            $kept = array_slice($lobby, 0, $rules->advancePerLobby);
            $after = $lobby[$rules->advancePerLobby] ?? null;
            $last = $kept[count($kept) - 1] ?? null;

            $straddles = $last !== null && $after !== null && $after['placement'] === $last['placement'];

            foreach ($lobby as $index => $row) {
                $inTie = $straddles && $row['placement'] === $last['placement'];

                if ($inTie) {
                    $tied[] = $row['entrant_id'];
                } elseif ($index < $rules->advancePerLobby) {
                    $direct[] = $row;
                } else {
                    $rest[] = $row;
                }
            }
        }

        if ($tied !== []) {
            return new self(self::ids($direct), [], $tied);
        }

        usort($rest, static fn (array $a, array $b): int => [$a['placement'], (string) $a['group'], $a['entrant_id']]
            <=> [$b['placement'], (string) $b['group'], $b['entrant_id']]);

        $fill = self::overall($rest, $rules->advanceFill);

        $advancing = [...$direct, ...array_values(array_filter($rows, static fn (array $row): bool => in_array($row['entrant_id'], $fill->advancing, true)))];
        usort($advancing, static fn (array $a, array $b): int => [$a['placement'], (string) $a['group'], $a['entrant_id']]
            <=> [$b['placement'], (string) $b['group'], $b['entrant_id']]);

        return new self(self::ids($advancing), $fill->advancing, $fill->tied);
    }

    /**
     * The best `$take` of rows already in table order, with the cut checked.
     *
     * @param  list<array{entrant_id: string, group: string|null, placement: int}>  $rows
     */
    private static function overall(array $rows, int $take): self
    {
        if ($take <= 0) {
            return new self([], [], []);
        }

        if ($take >= count($rows)) {
            return new self(self::ids($rows), [], []);
        }

        $last = $rows[$take - 1];
        $straddles = $rows[$take]['placement'] === $last['placement'];

        $advancing = [];
        $tied = [];

        foreach ($rows as $index => $row) {
            if ($straddles && $row['placement'] === $last['placement']) {
                $tied[] = $row['entrant_id'];
            } elseif ($index < $take) {
                $advancing[] = $row['entrant_id'];
            }
        }

        return new self($advancing, [], $tied);
    }

    /**
     * @param  list<array{entrant_id: string, group: string|null, placement: int}>  $rows
     * @return list<string>
     */
    private static function ids(array $rows): array
    {
        return array_map(static fn (array $row): string => $row['entrant_id'], $rows);
    }
}
