<?php

declare(strict_types=1);

namespace Konventix\Platform\Navigation;

use Konventix\Platform\Data\BrandMenuPageOptionData;
use Konventix\Platform\Models\StaticPage;

/**
 * The menu editor's page picker for a brand the editor proved (step-5 R12).
 */
final class BrandMenuReader
{
    /** @return list<BrandMenuPageOptionData> */
    public function pagesOf(string $brandId): array
    {
        return array_values(StaticPage::withoutBrandScope()
            ->forBrand($brandId)
            ->orderBy('title')
            ->get()
            ->map(fn (StaticPage $page): BrandMenuPageOptionData => BrandMenuPageOptionData::ofModel($page))
            ->all());
    }
}
