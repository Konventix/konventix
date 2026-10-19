<?php

declare(strict_types=1);

namespace Konventix\Identity\Data;

use Konventix\Identity\Models\SocialIdentity;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * An account's console single sign-on identity as the console user page
 * shows it (#534): the provider's `iss|sub` and when it was linked (ISO
 * 8601 with offset, rendered in the reader's zone).
 */
#[TypeScript]
final class ConsoleOidcIdentityData extends Data
{
    public function __construct(
        public readonly string $subject,
        public readonly string $linkedAt,
    ) {}

    public static function ofIdentity(?SocialIdentity $identity): ?self
    {
        return $identity === null
            ? null
            : new self(subject: $identity->provider_user_id, linkedAt: $identity->linked_at->toIso8601String());
    }
}
