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
 * Saves the sponsor form. Only a logo that changes is checked again
 * (`GuardsSponsorLogos::guardLogos()`); the library's usages follow the
 * logos either way.
 */
final class UpdateSponsor implements AuthorizesRows, AuthorizingAction
{
    use ChecksConsoleBrand;
    use GuardsSponsorLogos;

    public static function capability(): BackedEnum
    {
        return Permission::ManageSponsors;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, $arguments);
    }

    public function __construct(private readonly MediaLibrary $media) {}

    public function handle(Sponsor $sponsor, SponsorInput $input): Sponsor
    {
        $this->guardLogos($sponsor->brand_id, $input, $sponsor);

        return DB::transaction(function () use ($sponsor, $input): Sponsor {
            $locked = Sponsor::withoutBrandScope()->whereKey($sponsor->getKey())->lockForUpdate()->first() ?? $sponsor;
            $before = $this->logosOf($locked);

            $sponsor->fill($this->attributes($input))->save();

            $this->syncLogoUsages($sponsor, $before);

            return $sponsor;
        });
    }
}
