<?php

declare(strict_types=1);

namespace Konventix\Commerce\Actions;

use InvalidArgumentException;
use Konventix\Commerce\Data\BankTransferDetailsData;
use Konventix\Commerce\Data\OnSiteDetailsData;
use Konventix\Commerce\Models\SettlementAccount;

/**
 * Corrects a deferred row's `details` in place (ADR-0071 point 6). A typo in
 * an IBAN must not cost a disconnect and a reconnect — the brand would stop
 * offering transfers in between, and orders already waiting keep their
 * pending row either way.
 */
final class UpdateSettlementAccountDetails
{
    public function handle(SettlementAccount $account, BankTransferDetailsData|OnSiteDetailsData $details): SettlementAccount
    {
        $expected = $details instanceof BankTransferDetailsData
            ? SettlementAccount::PROVIDER_BANK_TRANSFER
            : SettlementAccount::PROVIDER_ON_SITE;

        if ($account->provider !== $expected) {
            throw new InvalidArgumentException(sprintf(
                'Account [%s] is a [%s] row; [%s] details do not belong on it.',
                $account->id,
                $account->provider,
                $expected,
            ));
        }

        $account->forceFill(['details' => $details->toDetails()])->save();

        return $account;
    }
}
