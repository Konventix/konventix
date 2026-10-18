<?php

declare(strict_types=1);

namespace Konventix\Platform\Brands;

/**
 * The default answer: every brand runs on the application's zone.
 */
final class ApplicationBrandTimezones implements BrandTimezones
{
    public function for(string $brandId): string
    {
        return (string) config('app.timezone');
    }
}
