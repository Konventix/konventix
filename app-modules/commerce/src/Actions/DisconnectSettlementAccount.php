<?php

declare(strict_types=1);

namespace Konventix\Commerce\Actions;

use BackedEnum;
use Konventix\Commerce\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * Ends an account's tenure as the brand's settlement route. The row stays —
 * refunds against payments it settled still need its identity — but the
 * brand falls back to `manual` until something else is connected
 * (ADR-0007's honest default).
 */
final class DisconnectSettlementAccount implements AuthorizesRows, AuthorizingAction
{
    use ChecksConsoleBrand;

    public static function capability(): BackedEnum
    {
        return Permission::ManageSettlementAccount;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, $arguments);
    }

    public function handle(SettlementAccount $account): SettlementAccount
    {
        if ($account->disconnected_at === null) {
            $account->forceFill(['disconnected_at' => now()])->save();
        }

        return $account;
    }
}
