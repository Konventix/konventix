<?php

declare(strict_types=1);

namespace Konventix\Sponsoring\Support;

use Konventix\Platform\Media\MediaLibrary;
use Konventix\Sponsoring\Data\PublicSponsorData;
use Konventix\Sponsoring\Models\Sponsor;

/**
 * Sponsors → what the public surfaces render, logo URLs resolved through
 * Platform's library (ADR-0035). Resolved per request, never at boot: the
 * library's disk resolution is request-scoped.
 */
final class PublicSponsors
{
    public function __construct(private readonly MediaLibrary $media) {}

    /**
     * @param  list<Sponsor>  $sponsors
     * @return list<PublicSponsorData>
     */
    public function of(array $sponsors): array
    {
        // One media query for every logo of the wall; the per-sponsor
        // `urlFor()` calls below then read memory (0.24.2).
        $this->media->preload(array_values(array_filter(array_merge(
            array_map(static fn (Sponsor $sponsor): string => $sponsor->logo_media_id, $sponsors),
            array_map(static fn (Sponsor $sponsor): ?string => $sponsor->logo_dark_media_id, $sponsors),
        ))));

        $public = [];

        foreach ($sponsors as $sponsor) {
            $data = PublicSponsorData::ofModel($sponsor, $this->media);

            if ($data !== null) {
                $public[] = $data;
            }
        }

        return $public;
    }
}
