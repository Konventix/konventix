<?php

declare(strict_types=1);

namespace Konventix\Platform\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A sponsor as a module other than Sponsoring renders it (competition
 * sponsors and prizes design D-CSP-04): its name (the logo's alt text), its
 * link and both logo URLs, resolved on the server by Sponsoring. Same shape
 * as Sponsoring's own `PublicSponsorData`, so the shared `SponsorLogo.vue`
 * draws either.
 */
#[TypeScript]
final class SponsorDisplayData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $url,
        public readonly string $logoUrl,
        public readonly ?string $logoDarkUrl,
    ) {}
}
