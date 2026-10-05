<?php

declare(strict_types=1);

namespace Konventix\Sponsoring\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Media\MediaLibrary;
use Konventix\Sponsoring\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Sponsoring\Actions\Concerns\GuardsSponsorLogos;
use Konventix\Sponsoring\Data\SponsorInput;
use Konventix\Sponsoring\Enums\Permission;
use Konventix\Sponsoring\Models\Sponsor;

/**
 * A new sponsor of `$brandId` (event sponsors design D-SPO-01, D-SPO-02).
 * The brand comes from the caller — the console checked it against the
 * console scope — and is set on the row, never mass-assigned.
 */
final class CreateSponsor implements AuthorizesRows, AuthorizingAction
{
    use ChecksConsoleBrand;
    use GuardsSponsorLogos;

    public static function capability(): BackedEnum
    {
        return Permission::ManageSponsors;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnBrand($actor, (string) ($arguments[0] ?? ''));
    }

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
