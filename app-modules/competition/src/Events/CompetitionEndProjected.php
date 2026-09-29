<?php

declare(strict_types=1);

namespace Konventix\Competition\Events;

/**
 * A published competition's projected end moved (board design §8.3,
 * D-CMP-33): emitted on a plan or pause write that changes it, and by the
 * tick once reconciliation has moved it by more than 15 minutes since the
 * last emission. Agenda closes the competition's open-ended block in the
 * public programme with it. `CompetitionRescheduled` keeps its meaning (the
 * start moved). Instants are ISO 8601.
 */
final readonly class CompetitionEndProjected
{
    public function __construct(
        public string $competitionId,
        public string $eventId,
        public string $brandId,
        public ?string $plannedEndsAt,
        public string $projectedEndsAt,
        public string $at,
    ) {}
}
