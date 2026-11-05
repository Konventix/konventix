<?php

declare(strict_types=1);

namespace Konventix\Staffing\Data;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;

/**
 * A shift edit over the token API: a `ShiftInput` plus the `version` it was
 * read at. A stale version is a 409, never a merge (design §4.6): read the
 * shift again, apply the change to what is there, send the new version.
 */
final class ShiftUpdateInput extends Data
{
    /**
     * @param  array<int, ShiftRoleInput>  $roles
     */
    public function __construct(
        public readonly string $teamId,
        public readonly string $title,
        public readonly string $startsAt,
        public readonly string $endsAt,
        /** @var array<int, ShiftRoleInput> */
        #[DataCollectionOf(ShiftRoleInput::class)]
        public readonly array $roles,
        public readonly int $version,
    ) {}

    /**
     * @return array<string, list<string>>
     */
    public static function requestRules(): array
    {
        return [...ShiftInput::requestRules(), 'version' => ['required', 'integer', 'min:1']];
    }
}
