<?php

declare(strict_types=1);

namespace Konventix\Platform\Data\Api;

use Konventix\Platform\Features\BrandFeature;
use Konventix\Platform\Features\BrandFeatureRegistry;
use Spatie\LaravelData\Data;

/**
 * The brand features to switch (#741): feature name to on or off. Only the
 * named ones change; a name the registry does not know is a validation error
 * (the console ignores it).
 */
final class PlatformBrandFeaturesInput extends Data
{
    /** @param  array<string, bool>  $features */
    public function __construct(
        public readonly array $features,
    ) {}

    /** @return array<string, array<int, mixed>> */
    public static function rules(): array
    {
        return [
            'features' => ['required', 'array', 'min:1', function (string $attribute, mixed $value, \Closure $fail): void {
                $known = array_map(fn (BrandFeature $feature): string => $feature->name, app(BrandFeatureRegistry::class)->all());
                $unknown = array_diff(array_map('strval', array_keys((array) $value)), $known);

                if ($unknown !== []) {
                    $fail(__('Not a brand feature: :features', ['features' => implode(', ', $unknown)]));
                }
            }],
            'features.*' => ['boolean'],
        ];
    }
}
