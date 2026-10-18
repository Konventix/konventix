<?php

declare(strict_types=1);

namespace Konventix\Platform\Brands;

/**
 * "In which time zone does this brand's day run?" — asked by Platform code
 * that groups or cuts by day (the console dashboard) and may not import
 * Messaging, which owns the per-brand zone setting. Platform binds the
 * application's zone as the default; Messaging rebinds the real answer.
 */
interface BrandTimezones
{
    /** An IANA zone name, e.g. `Europe/Berlin`. */
    public function for(string $brandId): string;
}
