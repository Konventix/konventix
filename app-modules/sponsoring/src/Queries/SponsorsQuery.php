<?php

declare(strict_types=1);

namespace Konventix\Sponsoring\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Sponsoring\Enums\Permission;
use Konventix\Sponsoring\Models\Sponsor;

/**
 * The sponsors of the given brands (argument `[0]`: list of brand ULIDs —
 * the console passes the brands of its scope that run Sponsoring). The brand
 * list *is* the row authorization (ADR-0015 "Reads"); an empty list reads
 * nothing. Escapes `BrandScope`: the admin host resolves no brand (ADR-0029).
 * The list, the edit/update/delete finder and the choices endpoint all read
 * through here, so the three cannot disagree about which sponsors a person
 * may see.
 *
 * @implements Query<Sponsor>
 */
final class SponsorsQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ManageSponsors;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $arguments[0] ?? [];

        return Sponsor::withoutBrandScope()->whereIn('brand_id', $brandIds);
    }
}
