<?php

declare(strict_types=1);

namespace Konventix\Platform\Data\Api;

use Konventix\Platform\Models\Brand;
use Spatie\LaravelData\Data;

/**
 * A brand as the token API answers it (#741): its identity as the console's
 * brand form holds it. The hosts come primary first; the marks are media-library
 * ids, null when the brand wears the bundled one. No Reverb credentials, no
 * theme: those have their own endpoints or none.
 */
final class PlatformBrandData extends Data
{
    /** @param  list<string>  $domains */
    public function __construct(
        public readonly string $id,
        public readonly string $slug,
        public readonly string $name,
        public readonly string $currency,
        public readonly ?string $locale,
        public readonly array $domains,
        public readonly ?string $logoMediaId,
        public readonly ?string $logoDarkMediaId,
        public readonly ?string $faviconMediaId,
    ) {}

    public static function ofModel(Brand $brand): self
    {
        return new self(
            id: (string) $brand->getKey(),
            slug: $brand->slug,
            name: $brand->name,
            currency: (string) $brand->currency,
            locale: $brand->locale,
            domains: array_values(array_map('strval', $brand->domains->sortBy([['is_primary', 'desc'], ['host', 'asc']])->pluck('host')->all())),
            logoMediaId: $brand->logo_media_id,
            logoDarkMediaId: $brand->logo_dark_media_id,
            faviconMediaId: $brand->favicon_media_id,
        );
    }
}
