<?php

declare(strict_types=1);

namespace Konventix\Gallery\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Open Graph tags of a publicly served gallery page (spec §6).
 */
#[TypeScript]
final class OpenGraphData extends Data
{
    public function __construct(
        public readonly string $title,
        public readonly ?string $description,
        public readonly ?string $image,
        public readonly string $url,
    ) {}
}
