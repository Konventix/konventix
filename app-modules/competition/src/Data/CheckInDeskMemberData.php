<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One seat of a roster on the check-in desk, and whether the person has been
 * seen at the door.
 */
#[TypeScript]
final class CheckInDeskMemberData extends Data
{
    public function __construct(
        public readonly string $userId,
        public readonly string $displayName,
        public readonly bool $atTheDoor,
    ) {}
}
