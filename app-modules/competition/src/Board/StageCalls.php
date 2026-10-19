<?php

declare(strict_types=1);

namespace Konventix\Competition\Board;

use Konventix\Competition\Data\BoardPlayCallData;
use Konventix\Competition\Models\PlayCall;
use Konventix\Competition\Models\Stage;

/**
 * The block modal's "asked to play" list (board design §7.4) for a stage a
 * Query has already proven (ADR-0015 step 4, R27): the latest call per
 * round, newest first. Brand explicit (ADR-0029).
 */
final class StageCalls
{
    /**
     * @return list<BoardPlayCallData>
     */
    public function for(Stage $stage): array
    {
        return array_values(PlayCall::withoutBrandScope()
            ->where('brand_id', $stage->brand_id)
            ->where('stage_id', $stage->id)
            ->orderByDesc('issued_at')
            ->get()
            ->unique(fn (PlayCall $call): string => $call->roundKey() ?? '')
            ->map(fn (PlayCall $call): BoardPlayCallData => BoardPlayCallData::ofCall($call))
            ->all());
    }
}
