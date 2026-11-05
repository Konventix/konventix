<?php

declare(strict_types=1);

namespace Konventix\Staffing\Data;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;

/**
 * A shift with who is on it, for the token API's roster: the console board's
 * row (`RosterShiftData`) reduced to what planning the crew needs. The people
 * make this the endpoint that returns personal data (see `StaffedPersonData`).
 */
final class StaffedShiftData extends Data
{
    /**
     * @param  array<int, StaffedRoleData>  $roles
     */
    public function __construct(
        public readonly string $id,
        public readonly string $teamId,
        public readonly string $title,
        public readonly string $startsAt,
        public readonly string $endsAt,
        public readonly string $state,
        public readonly string $coverage,
        /** @var array<int, StaffedRoleData> */
        #[DataCollectionOf(StaffedRoleData::class)]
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
            state: $shift->state,
            coverage: $shift->coverage,
            roles: array_map(StaffedRoleData::fromRoster(...), $shift->roles),
        );
    }
}
