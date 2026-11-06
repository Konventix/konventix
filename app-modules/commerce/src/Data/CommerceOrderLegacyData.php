<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** Where an imported order was settled (#295), and its key there. */
#[TypeScript]
final class CommerceOrderLegacyData extends Data
{
    public function __construct(
        public readonly ?string $source,
        public readonly ?string $reference,
    ) {}
}
