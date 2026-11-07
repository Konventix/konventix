<?php

declare(strict_types=1);

namespace Konventix\Platform\Data\Api;

use Konventix\Platform\Data\BrandMenuItemData;
use Konventix\Platform\Models\BrandMenuItem;
use Spatie\LaravelData\Data;

/** A brand's topbar menu in display order (#741): the flat list the console edits, a child naming its parent by key. */
final class PlatformMenuData extends Data
{
    /** @param  array<int, BrandMenuItemData>  $items */
    public function __construct(
        public readonly array $items,
    ) {}

    /** @param  iterable<BrandMenuItem>  $items */
    public static function ofModels(iterable $items): self
    {
        $out = [];

        foreach ($items as $item) {
            $out[] = BrandMenuItemData::ofModel($item);
        }

        return new self($out);
    }
}
