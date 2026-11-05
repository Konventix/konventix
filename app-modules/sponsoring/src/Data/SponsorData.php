<?php

declare(strict_types=1);

namespace Konventix\Sponsoring\Data;

use Konventix\Platform\Media\MediaLibrary;
use Konventix\Sponsoring\Models\Sponsor;
use Spatie\LaravelData\Data;

/**
 * A sponsor as the token API answers it (#664): what the form holds, the
 * media ids to put back on an update, and the public URLs of the logos. No
 * storage detail: a logo is a media-library id and a URL, never a path
 * (ADR-0035). The description is the Markdown the organizer wrote.
 */
final class SponsorData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $url,
        public readonly bool $active,
        public readonly ?string $description,
        public readonly string $logoMediaId,
        public readonly ?string $logoDarkMediaId,
        public readonly ?string $logoUrl,
        public readonly ?string $logoDarkUrl,
    ) {}

    public static function ofModel(Sponsor $sponsor, MediaLibrary $library): self
    {
        return new self(
            id: (string) $sponsor->getKey(),
            name: $sponsor->name,
            url: $sponsor->url,
            active: $sponsor->active,
            description: $sponsor->description,
            logoMediaId: $sponsor->logo_media_id,
            logoDarkMediaId: $sponsor->logo_dark_media_id,
            logoUrl: SponsorOptionData::thumbUrl($library, $sponsor->logo_media_id),
            logoDarkUrl: $sponsor->logo_dark_media_id === null ? null : SponsorOptionData::thumbUrl($library, $sponsor->logo_dark_media_id),
        );
    }
}
