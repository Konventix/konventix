<?php

declare(strict_types=1);

namespace Konventix\Commerce\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Commerce\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Commerce\Data\CommerceBrandSettingsData;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Events\CommerceActionRecorded;
use Konventix\Commerce\Models\CommerceBrandSettings;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Models\Brand;
use Spatie\LaravelData\Optional;

/**
 * Upserts a brand's Commerce settings (ADR-0057 point 4). `brand_id`
 * explicit — the same reasoning `UpdateWaitingRoomSettings` gives: the
 * admin host resolves no brand (ADR-0029), so
 * `CommerceBrandSettings::forBrand()`'s escape hatch is what finds (or
 * seeds) the row this saves onto.
 */
final class UpdateCommerceBrandSettings implements AuthorizesRows, AuthorizingAction
{
    use ChecksConsoleBrand;

    public static function capability(): BackedEnum
    {
        return Permission::ManageBrandSettings;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        $brand = $arguments[0] ?? null;

        return $brand instanceof Brand && $this->mayActOnBrand($actor, (string) $brand->getKey());
    }

    public function handle(Brand $brand, CommerceBrandSettingsData $data): CommerceBrandSettings
    {
        return DB::transaction(function () use ($brand, $data): CommerceBrandSettings {
            $settings = CommerceBrandSettings::forBrand($brand->getKey());
            $settings->brand_id = $brand->getKey();

            $settings->fill(['reversal_repayment_days' => $data->reversalRepaymentDays]);

            // ADR-0091 point 3: left alone when the form did not send it.
            if (! $data->defaultPaymentMethod instanceof Optional) {
                $settings->fill(['default_payment_method' => $data->defaultPaymentMethod]);
            }

            $settings->save();
            CommerceActionRecorded::dispatch('commerce.brand-settings.saved', (string) $brand->getKey(), (string) $brand->getKey(), [
                'reversal_repayment_days' => $settings->reversal_repayment_days,
                'default_payment_method' => $settings->default_payment_method,
            ]);

            return $settings;
        });
    }
}
