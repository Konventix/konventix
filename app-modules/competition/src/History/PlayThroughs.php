<?php

declare(strict_types=1);

namespace Konventix\Competition\History;

use Konventix\Competition\Enums\MatchHistoryKind;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Competition\Models\MatchHistoryEntry;

/**
 * Two reads of a match's timeline that the game-server result path asks
 * (spec A8, #421, ADR-0015 step 4 R21): where the match's current
 * play-through began, and whether this server result was filed in it
 * already. They lived on `FileServerResult`, which `RecordReportedResult`
 * now dispatches; a reader is not an operation, so they live here. Brand
 * explicit, never through the ambient `BrandScope`: the listener runs on a
 * webhook or a queue with no brand in context.
 */
final class PlayThroughs
{
    /**
     * The id of the match's latest `voided_by_correction` or `rescheduled`
     * entry — the point where its current play-through began — or null for a
     * match that has had one play-through only. Entry ids are ULIDs, which
     * sort in the order the rows were written.
     */
    public function start(CompetitionMatch $match): ?string
    {
        $id = MatchHistoryEntry::withoutBrandScope()
            ->where('brand_id', $match->brand_id)
            ->where('competition_match_id', $match->id)
            ->whereIn('kind', [MatchHistoryKind::VoidedByCorrection->value, MatchHistoryKind::Rescheduled->value])
            ->max('id');

        return $id === null ? null : (string) $id;
    }

    /**
     * Whether the match's timeline already holds this server result — a
     * `server_result_pending` entry with the same score line and winner,
     * written since the current play-through began (`start()`). History rows
     * are never removed, so within one play-through the answer stays true
     * once it is true; the listener asks it too, to tell a spent redelivery
     * (a note for the desk) from a match that moved on.
     *
     * @param  array<int, int|null>  $scoresByPosition
     */
    public function wasFiledBefore(CompetitionMatch $match, array $scoresByPosition, ?string $winnerEntrantId): bool
    {
        ksort($scoresByPosition);

        // In SQL (Postgres jsonb): jsonb equality ignores key order, and
        // `forStorage()` leaves a null winner out of the payload.
        return MatchHistoryEntry::withoutBrandScope()
            ->where('brand_id', $match->brand_id)
            ->where('competition_match_id', $match->id)
            ->where('kind', MatchHistoryKind::ServerResultPending->value)
            ->when(
                ($start = $this->start($match)) !== null,
                static fn ($query) => $query->where('id', '>', $start),
            )
            ->whereRaw("(payload::jsonb -> 'scores') = ?::jsonb", [json_encode($scoresByPosition, JSON_THROW_ON_ERROR)])
            ->when(
                $winnerEntrantId === null,
                static fn ($query) => $query->whereRaw("(payload::jsonb ->> 'winnerEntrantId') IS NULL"),
                static fn ($query) => $query->whereRaw("(payload::jsonb ->> 'winnerEntrantId') = ?", [$winnerEntrantId]),
            )
            ->exists();
    }
}
