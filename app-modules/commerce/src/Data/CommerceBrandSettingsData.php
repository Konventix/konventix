<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Konventix\Commerce\Models\CommerceBrandSettings;
use Konventix\Commerce\Settlement\SettlementProviders;
use Spatie\LaravelData\Attributes\Validation\In;
use Spatie\LaravelData\Attributes\Validation\IntegerType;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Attributes\Validation\Nullable;
use Spatie\LaravelData\Attributes\Validation\Required;
use Spatie\LaravelData\Attributes\Validation\StringType;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Optional;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A brand's Commerce settings form (ADR-0057 point 4,
 * `CommerceBrandSettingsAdminController::update()`), and the shape the
 * settlement-accounts console reads its current values from
 * (`CommerceBrandSettings::forBrand()`'s result, via `ofModel()`).
 *
 * One to sixty days. Below one there is no window at all — the sweep would
 * cancel the order before the payer could have been told — and above sixty
 * the receivable has outlived the event it paid for, which is a dunning
 * case rather than a repayment window.
 *
 * The default payment method (ADR-0091 point 3, D-COM-37) is one of the
 * connectable providers or nothing, and **never `invoice`**: invoice is a
 * route of the order a ticket type opts into, not something a brand can
 * prefer for everything it sells. It is not required to be connected right
 * now — disconnecting the account leaves the value in place and it simply
 * stops matching (`Settlement\DefaultPaymentMethod`).
 */
#[TypeScript]
final class CommerceBrandSettingsData extends Data
{
    public function __construct(
        #[Required, IntegerType, Min(1), Max(60)]
        public readonly int $reversalRepaymentDays,

        /**
         * `Optional` rather than a nullable default, because the two states
         * are different answers: an **omitted** key means "I am not editing
         * this" and leaves the default alone, an explicit `null` means "no
         * preference" and clears it — the same split
         * `UpdateSettlementAccountLabelData` makes for the descriptor suffix.
         */
        #[Nullable, StringType, In(SettlementProviders::CONNECTABLE)]
        public readonly string|Optional|null $defaultPaymentMethod = new Optional,
    ) {}

    public static function ofModel(CommerceBrandSettings $settings): self
    {
        return new self(
            reversalRepaymentDays: $settings->reversal_repayment_days,
            defaultPaymentMethod: $settings->default_payment_method,
        );
    }

    /**
     * The page's per-brand value: the saved row, or the model's defaults for
     * a brand that never opened the form (what `CommerceBrandSettings::forBrand()`
     * handed back before the settlement page read through a Query).
     */
    public static function ofRow(?CommerceBrandSettings $settings): self
    {
        return self::ofModel($settings ?? new CommerceBrandSettings);
    }
}
