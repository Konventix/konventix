<?php

declare(strict_types=1);

namespace Konventix\Platform\Data\Api;

use Spatie\LaravelData\Data;

/**
 * The people the assign field offers for a search term (#741), within the
 * caller's reach. Personal data.
 */
final class PlatformRoleCandidatesData extends Data
{
    /** @param  array<int, PlatformRoleCandidateData>  $users */
    public function __construct(
        public readonly array $users,
    ) {}

    /** @param  list<array{id: string, name: string, email: string, username: string}>  $rows */
    public static function ofRows(array $rows): self
    {
        return new self(array_map(
            static fn (array $row): PlatformRoleCandidateData => new PlatformRoleCandidateData($row['id'], $row['name'], $row['email'], $row['username']),
            $rows,
        ));
    }
}
