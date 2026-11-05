<?php

declare(strict_types=1);

namespace Konventix\Staffing\Data;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;

/**
 * One role of a shift with its live people (offered or accepted), for the
 * token API's roster.
 */
final class StaffedRoleData extends Data
{
    /**
     * @param  array<int, StaffedPersonData>  $people
     */
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $admissionRole,
        public readonly int $requiredHeadcount,
        /** @var array<int, StaffedPersonData> */
        #[DataCollectionOf(StaffedPersonData::class)]
        public readonly array $people,
    ) {}

    public static function fromRoster(RosterRoleData $role): self
    {
        return new self($role->id, $role->name, $role->admissionRole, $role->requiredHeadcount, array_map(StaffedPersonData::fromRoster(...), $role->assignments));
    }
}
