<?php

declare(strict_types=1);

namespace Konventix\Platform\Media;

/**
 * One variant a consumer asks `ProtectedMedia::renderVariants()` for: its
 * name, how it is cut and its size in pixels (never upscaled).
 */
final readonly class VariantSpec
{
    public function __construct(
        public string $name,
        public VariantFit $fit,
        public int $size,
    ) {}
}
