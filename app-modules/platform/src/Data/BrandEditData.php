<?php

declare(strict_types=1);

namespace Konventix\Platform\Data;

use Konventix\Platform\Models\Brand;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The brand the edit page opens with; primary host first. A null `locale`
 * speaks the operator's default (ADR-0068 section 4).
 */
#[TypeScript]
final class BrandEditData extends Data
{
    /**
     * @param  list<string>  $hosts
     */
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $slug,
        public readonly string $currency,
        public readonly array $hosts,
        public readonly ?string $logoMediaId,
        public readonly ?string $logoDarkMediaId,
        public readonly ?string $faviconMediaId,
        public readonly ?string $locale,
    ) {}

    public static function ofModel(Brand $brand): self
    {
        return new self(
            (string) $brand->getKey(),
            $brand->name,
            $brand->slug,
            $brand->currency,
            array_values(array_map(strval(...), $brand->domains()->orderByDesc('is_primary')->pluck('host')->all())),
            $brand->logo_media_id,
            $brand->logo_dark_media_id,
            $brand->favicon_media_id,
            $brand->locale,
        );
    }
}
