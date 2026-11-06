<?php

declare(strict_types=1);

namespace Konventix\Identity\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Typed payload for `identity.email-changed-old-address` (#748, D-V1-16),
 * the notice that goes to the address an account just lost. `newEmailMasked`
 * is `MaskedEmail::of()` of the new address and nothing more: the mail lands
 * in an inbox that may no longer be the person's, and the delivery log keeps
 * the payload. Nobody is named as the one who changed it.
 */
#[TypeScript]
final class EmailChangedOldAddressMailData extends Data
{
    public function __construct(
        public readonly string $brandName,
        public readonly string $newEmailMasked,
    ) {}
}
