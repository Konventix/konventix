<?php

declare(strict_types=1);

namespace Konventix\Commerce\Actions;

use BackedEnum;
use InvalidArgumentException;
use Konventix\Commerce\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Commerce\Data\BankTransferDetailsData;
use Konventix\Commerce\Data\OnSiteDetailsData;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Events\SettlementAccountDetailsChanged;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * Corrects a deferred row's `details` in place (ADR-0071 point 6). A typo in
 * an IBAN must not cost a disconnect and a reconnect — the brand would stop
 * offering transfers in between, and orders already waiting keep their
 * pending row either way.
 */
final class UpdateSettlementAccountDetails implements AuthorizesRows, AuthorizingAction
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

        $old = is_array($account->details) ? $account->details : [];
        $new = $details->toDetails();

        $account->forceFill(['details' => $new])->save();

        // Where payers send money changed: leave a trail (#372). Only when
        // the IBAN, holder, BIC or bank name moved — a window or note edit is not it.
        $holderChanged = ($old['account_holder'] ?? null) !== ($new['account_holder'] ?? null);
        $oldIban = SettlementAccountDetailsChanged::maskIban($old['iban'] ?? null);
        $newIban = SettlementAccountDetailsChanged::maskIban($new['iban'] ?? null);

        $oldBic = is_string($old['bic'] ?? null) ? $old['bic'] : null;
        $newBic = is_string($new['bic'] ?? null) ? $new['bic'] : null;
        $oldBank = is_string($old['bank_name'] ?? null) ? $old['bank_name'] : null;
        $newBank = is_string($new['bank_name'] ?? null) ? $new['bank_name'] : null;

        if ($oldIban !== $newIban || $holderChanged || ($old['iban'] ?? null) !== ($new['iban'] ?? null)
            || $oldBic !== $newBic || $oldBank !== $newBank) {
            event(new SettlementAccountDetailsChanged(
                settlementAccountId: $account->id,
                brandId: $account->brand_id,
                provider: $account->provider,
                oldIbanMasked: $oldIban,
                newIbanMasked: $newIban,
                holderChanged: $holderChanged,
                oldBic: $oldBic,
                newBic: $newBic,
                oldBankName: $oldBank,
                newBankName: $newBank,
            ));
        }

        return $account;
    }
}
