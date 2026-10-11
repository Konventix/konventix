<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions\Concerns;

use Konventix\Competition\Enums\ReportSource;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Competition\Models\MatchResultReport;

/**
 * The match's one live game-server report, if any (spec A8; a superseded one is evidence only, #429), read without the
 * brand scope and under a row lock by default — every caller already holds
 * the match's lock, so the order is always match, then report.
 */
trait ReadsPendingServerReport
{
    private function pendingServerReport(CompetitionMatch $match, bool $lock = true): ?MatchResultReport
    {
        $query = MatchResultReport::withoutBrandScope()
            ->where('brand_id', $match->brand_id)
            ->where('competition_match_id', $match->id)
            ->where('source', ReportSource::GameServer->value)
            ->whereNull('superseded_at');

        /** @var MatchResultReport|null */
        return ($lock ? $query->lockForUpdate() : $query)->first();
    }
}
