<?php

declare(strict_types=1);

namespace Konventix\Competition\Enums;

/**
 * What a Grand Prix stage's result line says (D-CMP-53, ADR-0097).
 *
 * Chosen per stage: a LAN that watches the finish line reports the order
 * (`Placement`, the stage's points table turns it into points), one that
 * plays a Mario Kart cup and reads the result screen reports each driver's
 * sum (`CupPoints`).
 */
enum GrandPrixResultUnit: string
{
    /** The finishing order of one race; the slot score is the place, empty is "did not finish". */
    case Placement = 'placement';

    /** The point total of one cup; the slot score is the points. */
    case CupPoints = 'cup_points';

    public function label(): string
    {
        return match ($this) {
            self::Placement => __('Placement per race'),
            self::CupPoints => __('Points per Grand Prix'),
        };
    }
}
