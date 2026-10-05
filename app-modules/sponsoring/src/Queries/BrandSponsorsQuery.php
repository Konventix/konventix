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
 * The brand's sponsors, by name, for an organizer choosing an event's
 * sponsors — the capability is the *event* capability (`SelectEventSponsors`),
 * because an organizer may pick from the list without being allowed to
 * maintain it (D-SPO-08). Argument `[0]` is the brand the event's summary
 * names, never one the request supplied.
 *
 * @implements Query<Sponsor>
 */
final class BrandSponsorsQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::SelectEventSponsors;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return Sponsor::withoutBrandScope()
            ->forBrand((string) ($arguments[0] ?? ''))
            ->orderBy('name');
    }
}
