<?php

declare(strict_types=1);

namespace Konventix\Platform\Data\Api;

use Konventix\Platform\Features\BrandFeature;
use Spatie\LaravelData\Data;

/**
 * One brand feature with no module behind it (ADR-0047) and its state for a
 * brand (#741). The feature's own settings card stays in the console.
 */
final class PlatformBrandFeatureData extends Data
{
    public function __construct(
        public readonly string $name,
        public readonly string $label,
        public readonly string $description,
        public readonly bool $active,
    ) {}

    public static function ofFeature(BrandFeature $feature, bool $active): self
    {
        return new self($feature->name, __($feature->label), __($feature->description), $active);
    }
}
