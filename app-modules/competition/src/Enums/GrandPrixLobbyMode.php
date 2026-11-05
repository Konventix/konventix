<?php

declare(strict_types=1);

namespace Konventix\Competition\Enums;

/**
 * How a Grand Prix stage forms its lobbies (D-CMP-54, ADR-0097).
 */
enum GrandPrixLobbyMode: string
{
    /** Drawn or seeded once at the stage start; every race of the stage runs in the same lobby. */
    case Fixed = 'fixed';

    /** New lobbies for every race, drawn when the previous race is settled. */
    case Reshuffled = 'reshuffled';

    public function label(): string
    {
        return match ($this) {
            self::Fixed => __('Fixed groups'),
            self::Reshuffled => __('Reshuffled for every race'),
        };
    }
}
