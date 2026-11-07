<?php

declare(strict_types=1);

namespace Konventix\Event\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One picture of the public venue page's carousel.
 */
#[TypeScript]
final class VenueImageData extends Data
{
    public function __construct(
        public readonly string $url,
        public readonly ?string $alt,
    ) {}
}
