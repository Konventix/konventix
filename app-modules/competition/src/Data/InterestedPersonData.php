<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One person on the public "interested to play" list (design §5.3), with the
 * line they wrote: the handle, and the profile link where Community is on
 * (ADR-0065). No display name and no account ULID: the list is for finding
 * each other, not for addressing anybody by the name on their ID.
 */
#[TypeScript]
final class InterestedPersonData extends Data
{
    public function __construct(
        public readonly ?string $username,
        public readonly ?string $profileUrl,
        public readonly ?string $note,
    ) {}
}
