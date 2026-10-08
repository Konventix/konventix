<?php

declare(strict_types=1);

namespace Konventix\Commerce\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * The settlement accounts of the given brands (argument `[0]`: list of brand
 * ULIDs — the console passes `ConsoleScope::brandIds()`). The brand list *is*
 * the row authorization (ADR-0015 "Reads"); an empty list reads nothing.
 * Escapes `BrandScope`: the admin host resolves no brand (ADR-0029). The
 * page list and the disconnect/details/label finders all read through here,
 * so they cannot disagree about which accounts a person may reach.
 *
 * @implements Query<SettlementAccount>
 */
final class SettlementAccountsQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ManageSettlementAccount;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $arguments[0] ?? [];

        return SettlementAccount::withoutBrandScope()->whereIn('brand_id', $brandIds);
    }
}
