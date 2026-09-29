<?php

declare(strict_types=1);

namespace Konventix\Competition\Board\Metrics;

use Konventix\Competition\Board\Estimation\StageEstimate;
use Konventix\Competition\Board\Reconciliation\MatchFact;
use Konventix\Competition\Enums\MatchState;

/**
 * How spread out a block's play is (board design §5.3): `left` = the
 * earliest round (by wave) with an open match, `right` = the deepest round
 * with a finished match, `(right − left) / max(1, waves − 1)` clamped to
 * [0, 1]. Returned with both round keys so the box-plot markers can be
 * drawn at their rounds.
 */
final class Dispersion
{
    /**
     * @param  list<MatchFact>  $facts
     * @return array{value: float, left: string|null, right: string|null}
     */
    public static function of(StageEstimate $estimate, array $facts): array
    {
        $waveOfKey = [];

        foreach ($estimate->rounds as $round) {
            $waveOfKey[$round->shape->key] = $round->shape->wave;
        }

        $waves = array_values(array_unique(array_values($waveOfKey)));
        sort($waves);
        $index = array_flip($waves);

        $left = null;
        $right = null;
        $leftKey = null;
        $rightKey = null;

        foreach ($facts as $fact) {
            if ($fact->isBye || ! isset($waveOfKey[$fact->roundKey])) {
                continue;
            }

            $position = $index[$waveOfKey[$fact->roundKey]];

            if ($fact->isOpen() && ($left === null || $position < $left)) {
                $left = $position;
                $leftKey = $fact->roundKey;
            }

            if ($fact->state === MatchState::Finished && ($right === null || $position > $right)) {
                $right = $position;
                $rightKey = $fact->roundKey;
            }
        }

        if ($left === null || $right === null) {
            return ['value' => 0.0, 'left' => $leftKey, 'right' => $rightKey];
        }

        $value = ($right - $left) / max(1, count($waves) - 1);

        return ['value' => (float) max(0.0, min(1.0, $value)), 'left' => $leftKey, 'right' => $rightKey];
    }
}
