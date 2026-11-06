<?php

declare(strict_types=1);

namespace Konventix\Platform\Data\Api;

use Spatie\LaravelData\Data;

/**
 * The person a role is given to (#741). Only a user account: the id must be a
 * row of `users`, so an API token's id can never be given a role through here
 * (tokens get theirs when they are issued, and no route of this API issues or
 * changes one).
 */
final class PlatformRoleMemberInput extends Data
{
    public function __construct(
        public readonly string $userId,
    ) {}

    /** @return array<string, array<int, string>> */
    public static function rules(): array
    {
        return ['userId' => ['required', 'ulid', 'exists:users,id']];
    }
}
