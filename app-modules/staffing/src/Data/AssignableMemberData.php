<?php

declare(strict_types=1);

namespace Konventix\Staffing\Data;

use Konventix\Staffing\Models\StafferProfile;
use Spatie\LaravelData\Data;

/**
 * One member of a brand a lead can put on a shift, as the console's assign
 * picker and the token API's member search both answer it. An id to assign
 * by and the two names to tell people apart, nothing else: the e-mail
 * address is searched (`AssignableMembersQuery`) and never returned.
 */
final class AssignableMemberData extends Data
{
    public function __construct(
        public readonly string $userId,
        public readonly string $displayName,
        public readonly ?string $username,
    ) {}

    public static function fromProfile(StafferProfile $profile): self
    {
        return new self($profile->id, $profile->display_name, $profile->username);
    }
}
