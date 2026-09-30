<?php

declare(strict_types=1);

namespace Konventix\Sponsoring\Actions;

use Illuminate\Support\Facades\DB;
use Konventix\Platform\Media\MediaLibrary;
use Konventix\Sponsoring\Actions\Concerns\GuardsSponsorLogos;
use Konventix\Sponsoring\Data\SponsorInput;
use Konventix\Sponsoring\Models\Sponsor;

/**
 * A new sponsor of `$brandId` (event sponsors design D-SPO-01, D-SPO-02).
 * The brand comes from the caller — the console checked it against the
 * console scope — and is set on the row, never mass-assigned.
 */
final class CreateSponsor
{
    use GuardsSponsorLogos;

    public function __construct(private readonly MediaLibrary $media) {}

    public function handle(string $brandId, SponsorInput $input): Sponsor
    {
        $this->guardLogos($brandId, $input);

        return DB::transaction(function () use ($brandId, $input): Sponsor {
            $sponsor = new Sponsor($this->attributes($input));
            $sponsor->brand_id = $brandId;
            $sponsor->save();

            $this->syncLogoUsages($sponsor, []);

            return $sponsor;
        });
    }
}
