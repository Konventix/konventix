<?php

declare(strict_types=1);

namespace Konventix\Platform\Data\Api;

use Spatie\LaravelData\Data;

/** One switchable module and whether the brand has it on (#741). */
final class PlatformBrandModuleData extends Data
{
    public function __construct(
        public readonly string $module,
        public readonly bool $active,
    ) {}
}
