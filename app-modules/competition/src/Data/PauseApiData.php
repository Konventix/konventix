<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Konventix\Competition\Enums\PauseKind;
use Konventix\Competition\Models\CompetitionPause;
use Spatie\LaravelData\Data;

/**
 * A board pause as the token API answers it (#666): the fields of `PauseData`
 * to send back, its event, and `fromAgenda`: a pause the programme owns
 * (an item flagged "pauses tournaments") is read-only here, as in the console.
 */
final class PauseApiData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $eventId,
        public readonly string $label,
        public readonly string $startsAt,
        public readonly string $endsAt,
        public readonly PauseKind $kind,
        public readonly ?float $slowFactor,
        public readonly bool $fromAgenda,
    ) {}

    public static function ofPause(CompetitionPause $pause): self
    {
        return new self(
            id: (string) $pause->getKey(),
            eventId: $pause->event_id,
            label: $pause->label,
            startsAt: $pause->starts_at->toIso8601String(),
            endsAt: $pause->ends_at->toIso8601String(),
            kind: $pause->kind,
            slowFactor: $pause->slow_factor === null ? null : (float) $pause->slow_factor,
            fromAgenda: $pause->isFromAgenda(),
        );
    }
}
