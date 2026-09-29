<?php

declare(strict_types=1);

namespace Konventix\Competition\Enums;

/**
 * What a pause does to the tournament programme (board design §4.2): `stop`
 * — nothing progresses; `slow` — rounds progress at the pause's factor.
 */
enum PauseKind: string
{
    case Stop = 'stop';
    case Slow = 'slow';

    public function label(): string
    {
        return match ($this) {
            self::Stop => __('Stops tournaments'),
            self::Slow => __('Slows tournaments'),
        };
    }
}
