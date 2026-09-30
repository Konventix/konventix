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
