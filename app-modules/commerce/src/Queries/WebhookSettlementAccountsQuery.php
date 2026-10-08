<?php

declare(strict_types=1);

namespace Konventix\Commerce\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\Query;

/**
 * The settlement account whose credentials a webhook fetches the truth
 * back with (Mollie's api key, Unzer's private key), across every brand.
 * Optionally narrowed to one provider. System only: a person gets an empty
 * builder, so credentials never travel through a console read.
 *
 * @implements Query<SettlementAccount>
 */
final class WebhookSettlementAccountsQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ManageSettlementAccount;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $provider = $arguments[0] ?? null;

        $query = SettlementAccount::withoutBrandScope();

        if (is_string($provider)) {
            $query->where('provider', $provider);
        }

        return $actor->type === ActorType::System ? $query : $query->whereRaw('1 = 0');
    }
}
