<?php

declare(strict_types=1);

namespace Konventix\Competition\Data\Blocks;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A player on a public participant list: the handle and nothing else
 * (ADR-0065) — never the display name, the e-mail or the account's ULID.
 * `handle` is null for a person whose profile is erased or never arrived,
 * and the component then prints a neutral placeholder; `profileUrl` is set
 * only where Community is active for the brand.
 */
#[TypeScript]
final class ParticipantMemberData extends Data
{
    public function __construct(
        public readonly ?string $handle,
        public readonly ?string $profileUrl,
    ) {}
}
