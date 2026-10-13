<?php

declare(strict_types=1);

namespace Konventix\Sponsoring\Data;

use Konventix\Platform\Media\MediaLibrary;
use Konventix\Sponsoring\Models\Sponsor;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A sponsor as every public surface renders it (event sponsors design §5):
 * the name (the logo's alt text, D-SPO-09), the link, and both logo URLs
 * resolved on the server. `logoDarkUrl` is null when the sponsor has no
 * dark logo — `SponsorLogo.vue` then wears the light one in both themes.
 */
#[TypeScript]
final class PublicSponsorData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $url,
        public readonly string $logoUrl,
        public readonly ?string $logoDarkUrl,
    ) {}

    /**
     * Null when the light logo no longer resolves — a sponsor without a
     * picture has nothing to show on a logo wall, so it is left out rather
     * than drawn as a broken image.
     */
    public static function ofModel(Sponsor $sponsor, MediaLibrary $library): ?self
    {
        $logoUrl = $library->urlFor($sponsor->logo_media_id, absolute: false);

        if ($logoUrl === null) {
            return null;
        }

        return new self(
            id: (string) $sponsor->getKey(),
            name: $sponsor->name,
            url: $sponsor->url,
            logoUrl: $logoUrl,
            logoDarkUrl: $sponsor->logo_dark_media_id === null ? null : $library->urlFor($sponsor->logo_dark_media_id, absolute: false),
        );
    }
}
