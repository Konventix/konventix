<?php

declare(strict_types=1);

namespace Konventix\Staffing\Exceptions;

use RuntimeException;

/**
 * Two teams of one event would share a name (`teams_brand_id_event_id_name_unique`).
 * `CreateTeam` and `UpdateTeam` translate the database's refusal into this, so
 * the console and the token API answer it alike instead of each catching a
 * `QueryException` and reading its message.
 */
final class TeamNameTaken extends RuntimeException
{
    public const CONSTRAINT = 'teams_brand_id_event_id_name_unique';

    public static function onEvent(string $eventId, string $name): self
    {
        return new self(sprintf('Event [%s] already has a team named [%s].', $eventId, $name));
    }
}
