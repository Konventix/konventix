<?php

declare(strict_types=1);

namespace Konventix\Competition\Enums;

/**
 * Who is put in a lobby with whom (D-CMP-54, ADR-0097).
 */
enum GrandPrixLobbyDraw: string
{
    /** Snake distribution over the seed order, so every lobby gets one driver of each strength band. */
    case Seeded = 'seeded';

    /** A random draw. */
    case Random = 'random';

    /** Reshuffled stages only: by the current table, equally strong drivers race together. */
    case Standings = 'standings';

    public function label(): string
    {
        return match ($this) {
            self::Seeded => __('By seeding (snake)'),
            self::Random => __('Random'),
            self::Standings => __('By current standings'),
        };
    }
}
