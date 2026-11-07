<?php

declare(strict_types=1);

namespace Konventix\Resources\Data;

use Spatie\LaravelData\Data;

/**
 * The venue of a plan's header (#378): one of the event's venues, or null for
 * none. `ChangePlanVenue` checks that the event has it.
 */
final class PlanVenueData extends Data
{
    public function __construct(
        public readonly ?string $venueId,
    ) {}

    /**
     * @return array<string, array<int, string>>
     */
    public static function rules(): array
    {
        return ['venueId' => ['present', 'nullable', 'ulid']];
    }
}
