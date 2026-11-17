<?php

declare(strict_types=1);

namespace Konventix\Competition\Enums;

/**
 * How much an organizer cares about one competition next to the others of
 * its event (#790, D-CMP-63). **Cosmetic**: it only sets the order of the
 * rows on the tournament board (priority, then start, then name). The call
 * to play, the person conflicts and the game-server allocation do not read
 * it; the operator may widen that later (2026-11-17).
 */
enum CompetitionPriority: string
{
    case High = 'high';
    case Normal = 'normal';
    case Low = 'low';
}
