<?php

declare(strict_types=1);

namespace Konventix\Staffing\Data;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;

/**
 * A shift as the token API answers it: the console roster's row
 * (`RosterShiftData`) without the people. `startsAt`/`endsAt` are ISO 8601
 * instants with the event's UTC offset; the input takes the same moment as
 * wall-clock time in the event's zone (`ShiftInput`). `version` is what an
 * update must send back. `coverage` is the board's rule: `full`, `pending`
 * (offers would cover it), `gap`, `draft` or `cancelled`.
 */
final class ShiftData extends Data
{
    /**
     * @param  array<int, ShiftRoleData>  $roles
     */
    public function __construct(
        public readonly string $id,
        public readonly string $teamId,
        public readonly string $title,
        public readonly string $startsAt,
        public readonly string $endsAt,
        public readonly ?string $dayId,
        public readonly string $state,
        public readonly int $version,
        public readonly int $filled,
        public readonly int $required,
        public readonly string $coverage,
        /** @var array<int, ShiftRoleData> */
        #[DataCollectionOf(ShiftRoleData::class)]
        public readonly array $roles,
    ) {}

    public static function fromRoster(RosterShiftData $shift): self
    {
        return new self(
            id: $shift->id,
            teamId: $shift->teamId,
            title: $shift->title,
            startsAt: $shift->startsAt,
            endsAt: $shift->endsAt,
            dayId: $shift->dayId,
            state: $shift->state,
            version: $shift->version,
            filled: $shift->filled,
            required: $shift->required,
            coverage: $shift->coverage,
            roles: array_map(ShiftRoleData::fromRoster(...), $shift->roles),
        );
    }
}
