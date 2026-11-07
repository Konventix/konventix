<?php

declare(strict_types=1);

namespace Konventix\Compliance\Data;

use Konventix\Compliance\Models\RetentionClock;
use Spatie\LaravelData\Data;

/** The moment an event's retention clocks started ticking, as the token API answers it (#740). */
final class ComplianceRetentionClockData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly ?string $brand,
        public readonly string $eventId,
        public readonly string $concludedAt,
    ) {}

    public static function ofModel(RetentionClock $clock, ?string $brandSlug): self
    {
        return new self(
            id: (string) $clock->getKey(),
            brand: $brandSlug,
            eventId: $clock->event_id,
            concludedAt: $clock->concluded_at->toIso8601String(),
        );
    }
}
