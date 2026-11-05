<?php

declare(strict_types=1);

namespace Konventix\Support\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A signed-in reporter as a person (#658), for a holder of
 * `support.view-reporter-contact` and within their reach. `url` is the console's
 * page for the account, null for a reader who may not open it.
 */
#[TypeScript]
final class SupportReporterAccountData extends Data
{
    public function __construct(
        public readonly string $name,
        public readonly string $username,
        public readonly ?string $url,
    ) {}
}
