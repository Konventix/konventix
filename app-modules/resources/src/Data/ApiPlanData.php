<?php

declare(strict_types=1);

namespace Konventix\Resources\Data;

use Konventix\Resources\Models\Plan;
use Spatie\LaravelData\Data;

/**
 * A plan as the token API answers it: its identity, the version a save must
 * send back as `expectedVersion`, the venue and whether it is published.
 */
final class ApiPlanData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $eventId,
        public readonly int $version,
        public readonly ?string $publishedAt,
        public readonly ?string $venueId = null,
    ) {}

    public static function ofModel(Plan $plan): self
    {
        return new self(
            id: (string) $plan->getKey(),
            name: $plan->name,
            eventId: $plan->event_id,
            version: $plan->version,
            publishedAt: $plan->published_at?->toIso8601String(),
            venueId: $plan->venue_id,
        );
    }
}
