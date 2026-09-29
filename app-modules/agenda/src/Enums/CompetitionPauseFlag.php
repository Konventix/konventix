<?php

declare(strict_types=1);

namespace Konventix\Agenda\Enums;

/**
 * What a programme item does to the tournaments (competition board design
 * §8.2): nothing (null), stops them, or slows them to a pace factor.
 * Agenda's own vocabulary; Competition reads the string off the event.
 */
enum CompetitionPauseFlag: string
{
    case Stop = 'stop';
    case Slow = 'slow';
}
