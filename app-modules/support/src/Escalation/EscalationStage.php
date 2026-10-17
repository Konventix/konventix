<?php

declare(strict_types=1);

namespace Konventix\Support\Escalation;

/**
 * One stage as the escalation reads it: configured (a row) or the fallback
 * of D-ESC-08. Plain values, so the Action never touches the tables.
 */
final readonly class EscalationStage
{
    public const int DEFAULT_SECOND_DELAY = 30;

    public const int DEFAULT_LATER_DELAY = 240;

    public const int FALLBACK_DELAY_MINUTES = 240;

    public const int FIRST_MIN_DELAY = 0;

    public const int MIN_DELAY = 5;

    public const int MAX_DELAY = 10080;

    /**
     * @param  list<string>  $userIds  the people this stage means for one request, already resolved from people, groups and roles
     */
    public function __construct(
        public int $position,
        public int $delayMinutes,
        public bool $pauseAtNight,
        public array $userIds,
        public bool $isFallback = false,
    ) {}
}
