<?php

declare(strict_types=1);

namespace Database\Seeders\Demo;

use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\MediaItem;
use Konventix\Sponsoring\Actions\CreateSponsor;
use Konventix\Sponsoring\Data\SponsorInput;
use Konventix\Sponsoring\Models\Sponsor;

/**
 * A brand's sponsor (event sponsors design §3): "Hexatech", wearing the
 * `sponsor-hexatech` image `DemoMediaSeeder` already puts in every brand's
 * library, created through the real Action so the logo is measured and its
 * usage recorded. "Northwind" stays unreferenced on purpose — the library's
 * deletable case.
 *
 * Only for an archetype that runs Sponsoring (the LAN); idempotent per
 * brand.
 */
final class DemoSponsoringSeeder
{
    public function __construct(private readonly CreateSponsor $create) {}

    /**
     * @param  array<string, MediaItem>  $media  keyed by definition key
     */
    public function handle(Brand $brand, array $media): void
    {
        $logo = $media['sponsor-hexatech'] ?? null;

        if ($logo === null || Sponsor::query()->exists()) {
            return;
        }

        $this->create->handle((string) $brand->getKey(), SponsorInput::from([
            'name' => 'Hexatech',
            'url' => 'https://hexatech.example',
            'logoMediaId' => (string) $logo->getKey(),
            'logoDarkMediaId' => null,
            'description' => "Hexatech builds the switches this LAN runs on.\n\nFind them at the network desk.",
            'active' => true,
        ]));
    }
}
