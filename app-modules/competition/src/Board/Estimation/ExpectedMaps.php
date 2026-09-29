<?php

declare(strict_types=1);

namespace Konventix\Competition\Board\Estimation;

/**
 * Maps a best-of-n match is expected to last between two even sides (board
 * design §4.5): 1 → 1, 3 → 2.5, 5 → 4, 7 → 5.5, an odd n beyond that
 * `(n + 1) / 2 + (n − 1) / 4`. An even n plays every map; anything below one
 * reads as best-of-one. The discipline's `avg_match_minutes` is minutes per
 * map.
 */
final class ExpectedMaps
{
    public static function forBestOf(int $bestOf): float
    {
        if ($bestOf < 1) {
            return 1.0;
        }

        if ($bestOf % 2 === 0) {
            return (float) $bestOf;
        }

        return ($bestOf + 1) / 2 + ($bestOf - 1) / 4;
    }
}
