<?php

declare(strict_types=1);

namespace Konventix\Platform\Data\Api;

use Konventix\Platform\Data\BrandThemeSettingsViewData;
use Konventix\Platform\Data\ThemeDocumentData;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Theming\BrandThemeReader;
use Spatie\LaravelData\Data;

/**
 * A brand's theme as the token API answers it (#741): the document the theme
 * editor shows (token overrides, shape, fonts) and the brand's theme settings
 * (which catalogue themes it offers and which is its default). The same two
 * things the console's editor page opens with.
 */
final class PlatformBrandThemeData extends Data
{
    public function __construct(
        public readonly ThemeDocumentData $document,
        public readonly BrandThemeSettingsViewData $settings,
    ) {}

    public static function ofBrand(Brand $brand, BrandThemeReader $themes): self
    {
        return new self($themes->documentFor($brand), BrandThemeSettingsViewData::ofBrand($brand));
    }
}
