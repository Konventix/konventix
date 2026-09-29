<?php

declare(strict_types=1);

namespace Konventix\Competition\Board\Metrics;

use Konventix\Competition\Board\Estimation\StageEstimate;
use Konventix\Competition\Board\Reconciliation\MatchFact;

/**
 * Work done per block in best-of-aware map units (board design §5.3):
 * maps played over maps expected. Byes count on neither side.
 */
final class WorkDone
{
    /**
     * @param  list<MatchFact>  $facts
     * @return array{played: float, expected: float, share: float}
     */
    public static function of(StageEstimate $estimate, array $facts): array
    {
        $expected = $estimate->mapsExpected();
        $perMatch = $estimate->rounds === [] ? 1.0 : $estimate->rounds[0]->expectedMaps;
        $played = 0.0;

        foreach ($facts as $fact) {
            if (! $fact->isBye) {
                $played += $fact->mapsPlayed($perMatch);
            }
        }

        return [
            'played' => $played,
            'expected' => $expected,
            'share' => $expected > 0.0 ? min(1.0, $played / $expected) : 0.0,
        ];
    }
}
