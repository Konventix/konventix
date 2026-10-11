<?php

declare(strict_types=1);

namespace Konventix\Platform\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A brand's sponsor as another module's console picker lists it — the
 * competition prize form's "Provided by" select (D-CSP-04). Inactive
 * sponsors are listed too; the picker says they are inactive.
 */
#[TypeScript]
final class SponsorChoiceData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly bool $active,
    ) {}
}
