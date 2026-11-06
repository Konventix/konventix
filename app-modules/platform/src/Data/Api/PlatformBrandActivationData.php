<?php

declare(strict_types=1);

namespace Konventix\Platform\Data\Api;

use Konventix\Platform\Features\BrandFeature;
use Konventix\Platform\Features\BrandFeatureRegistry;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Modules\ModuleGate;
use Laravel\Pennant\Feature;
use Spatie\LaravelData\Data;

/**
 * What a brand has switched on (#741), as the console's brand page tells it:
 * the modules that can be switched with their state for this brand, the ones
 * that are always on (and cannot be switched off), and the brand features.
 * A module that is off hides its routes, navigation and UI for this brand;
 * its data stays.
 */
final class PlatformBrandActivationData extends Data
{
    /**
     * @param  array<int, PlatformBrandModuleData>  $modules
     * @param  list<string>  $alwaysOn
     * @param  array<int, PlatformBrandFeatureData>  $features
     */
    public function __construct(
        public readonly array $modules,
        public readonly array $alwaysOn,
        public readonly array $features,
    ) {}

    public static function ofBrand(Brand $brand, ModuleGate $gate, BrandFeatureRegistry $registry): self
    {
        $gateable = collect($gate->gateableModuleNames())->sort()->values();

        return new self(
            modules: $gateable
                ->map(fn (string $module): PlatformBrandModuleData => new PlatformBrandModuleData($module, Feature::for($brand)->active($gate->featureName($module))))
                ->all(),
            alwaysOn: array_values(collect($gate->allModuleNames())->reject(fn (string $module): bool => $gateable->contains($module))->sort()->all()),
            features: collect($registry->all())
                ->map(fn (BrandFeature $feature): PlatformBrandFeatureData => PlatformBrandFeatureData::ofFeature($feature, Feature::for($brand)->active($feature->name)))
                ->values()
                ->all(),
        );
    }
}
