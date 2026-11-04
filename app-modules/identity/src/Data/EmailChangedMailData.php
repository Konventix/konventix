<?php

declare(strict_types=1);

namespace Konventix\Identity\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Typed payload for `identity.email-changed` (#648), sent by
 * `Listeners\SendWelcomeOnVerified` instead of the welcome when the address
 * just confirmed replaces one the account had confirmed before. `email` is
 * the new address, `settingsUrl` the profile settings on the brand's own
 * host — null when the brand answers on no host, and the template's link
 * paragraph is guarded on it.
 */
#[TypeScript]
final class EmailChangedMailData extends Data
{
    public function __construct(
        public readonly string $brandName,
        public readonly string $email,
        public readonly ?string $settingsUrl = null,
    ) {}
}
