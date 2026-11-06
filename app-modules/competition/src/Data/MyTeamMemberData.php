<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One seat of a team on "My tournaments": the handle and profile link as
 * {@see RosterMemberData}, plus whether the seat is the viewer's own.
 */
#[TypeScript]
final class MyTeamMemberData extends Data
{
    public function __construct(
        public readonly ?string $username,
        public readonly ?string $profileUrl,
        public readonly bool $isYou,
    ) {}
}
