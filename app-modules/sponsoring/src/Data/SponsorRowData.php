<?php

declare(strict_types=1);

namespace Konventix\Sponsoring\Data;

use Konventix\Platform\Media\MediaLibrary;
use Konventix\Sponsoring\Models\Sponsor;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One row of the console's sponsor list (event sponsors design §4): the
 * logo's thumbnail (the original when no thumb exists yet), the link, the
 * active flag and how many events chose the sponsor.
 */
#[TypeScript]
final class SponsorRowData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $url,
        public readonly string $brandName,
        public readonly bool $active,
        public readonly ?string $logoUrl,
        public readonly int $eventCount,
    ) {}

    public static function ofModel(Sponsor $sponsor, string $brandName, int $eventCount, MediaLibrary $library): self
    {
        return new self(
            id: (string) $sponsor->getKey(),
            name: $sponsor->name,
            url: $sponsor->url,
            brandName: $brandName,
            active: $sponsor->active,
            logoUrl: $library->urlFor($sponsor->logo_media_id, 'thumb') ?? $library->urlFor($sponsor->logo_media_id),
            eventCount: $eventCount,
        );
    }
}
