<?php

declare(strict_types=1);

namespace Konventix\Sponsoring\Data;

use Konventix\Platform\Media\MediaLibrary;
use Konventix\Sponsoring\Models\Sponsor;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A sponsor as a console picker lists it — the Event › Sponsors page and
 * the two block editors: name, whether it is active, and a small logo.
 */
#[TypeScript]
final class SponsorOptionData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly bool $active,
        public readonly ?string $logoUrl,
    ) {}

    public static function ofModel(Sponsor $sponsor, MediaLibrary $library): self
    {
        return new self(
            id: (string) $sponsor->getKey(),
            name: $sponsor->name,
            active: $sponsor->active,
            logoUrl: self::thumbUrl($library, $sponsor->logo_media_id),
        );
    }

    /**
     * A list of sponsors as pickers, in the order given.
     *
     * @param  iterable<Sponsor>  $sponsors
     * @return list<self>
     */
    public static function ofModels(iterable $sponsors, MediaLibrary $library): array
    {
        $options = [];

        foreach ($sponsors as $sponsor) {
            $options[] = self::ofModel($sponsor, $library);
        }

        return $options;
    }

    /**
     * The small rendition of a logo for console lists, the original when no
     * thumbnail exists.
     */
    public static function thumbUrl(MediaLibrary $library, string $mediaId): ?string
    {
        return $library->urlFor($mediaId, 'thumb') ?? $library->urlFor($mediaId);
    }
}
