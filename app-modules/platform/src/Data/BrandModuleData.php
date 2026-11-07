<?php

declare(strict_types=1);

namespace Konventix\Platform\Data;

use Konventix\Platform\Models\Brand;
use Konventix\Platform\Modules\ModuleGate;
use Laravel\Pennant\Feature;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A switchable module and its Pennant state for the brand being edited
 * (ADR-0003).
 */
#[TypeScript]
final class BrandModuleData extends Data
{
    public function __construct(
        public readonly string $module,
        public readonly bool $active,
    ) {}

    /**
     * @param  iterable<string>  $modules
     * @return list<array<string, mixed>>
     */
    public static function ofModules(iterable $modules, Brand $brand, ModuleGate $gate): array
    {
        $rows = [];

        foreach ($modules as $module) {
            $rows[] = (new self($module, Feature::for($brand)->active($gate->featureName($module))))->toArray();
        }

        return $rows;
    }
}
