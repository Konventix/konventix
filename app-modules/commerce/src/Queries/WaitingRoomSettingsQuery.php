<?php

declare(strict_types=1);

namespace Konventix\Commerce\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Models\WaitingRoomSettings;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * The waiting-room settings rows of the given brands (argument `[0]`: list
 * of brand ULIDs). A brand that never saved settings has no row — callers
 * fall back to `WaitingRoomSettings::forBrand()`'s defaults. The capability
 * is the one the settings Action needs today (Task 9 moves both together).
 * Escapes `BrandScope` (ADR-0029).
 *
 * @implements Query<WaitingRoomSettings>
 */
final class WaitingRoomSettingsQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ManageProducts;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $arguments[0] ?? [];

        return WaitingRoomSettings::withoutBrandScope()->whereIn('brand_id', $brandIds);
    }
}
