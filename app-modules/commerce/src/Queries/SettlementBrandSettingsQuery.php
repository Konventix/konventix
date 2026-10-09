<?php

declare(strict_types=1);

namespace Konventix\Commerce\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Models\CommerceBrandSettings;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * The saved Commerce settings of the given brands (argument `[0]`: list of
 * brand ULIDs), for the card the settlement-accounts page shows beside each
 * brand's accounts (ADR-0057 point 4). A brand that never opened the form has
 * no row; the page falls back to `CommerceBrandSettingsData::ofRow(null)`.
 *
 * @implements Query<CommerceBrandSettings>
 */
final class SettlementBrandSettingsQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ManageSettlementAccount;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $arguments[0] ?? [];

        return CommerceBrandSettings::withoutBrandScope()->whereIn('brand_id', $brandIds);
    }
}
