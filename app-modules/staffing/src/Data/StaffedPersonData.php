<?php

declare(strict_types=1);

namespace Konventix\Staffing\Data;

use Spatie\LaravelData\Data;

/**
 * One person on a role in the token API's roster: what a lead needs to confirm,
 * decline or release them (`assignmentId`) and to know who it is. The same
 * identity fields as the console board shows (name and handle), without the
 * name of whoever assigned them and never an address.
 */
final class StaffedPersonData extends Data
{
    public function __construct(
        public readonly string $assignmentId,
        public readonly string $userId,
        public readonly ?string $displayName,
        public readonly ?string $username,
        public readonly string $state,
    ) {}

    public static function fromRoster(RosterAssignmentData $assignment): self
    {
        return new self($assignment->id, $assignment->userId, $assignment->displayName, $assignment->username, $assignment->state);
    }
}
