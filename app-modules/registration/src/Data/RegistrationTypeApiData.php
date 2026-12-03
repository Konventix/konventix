<?php

declare(strict_types=1);

namespace Konventix\Registration\Data;

use Konventix\Platform\Pricing\PaymentMethodKeys;
use Konventix\Registration\Models\RegistrationType;
use Spatie\LaravelData\Data;

/**
 * A registration type as the token API answers it. The input is
 * `RegistrationTypeData`, the console form's single source.
 */
final class RegistrationTypeApiData extends Data
{
    /**
     * @param  list<array<string, mixed>>  $grants
     * @param  list<string>  $quotaIds
     * @param  list<string>  $doorPaymentMethods
     */
    public function __construct(
        public readonly string $id,
        public readonly ?string $reference,
        public readonly string $name,
        public readonly ?string $unitAmountNet,
        public readonly ?string $taxClass,
        public readonly string $settlement,
        public readonly string $visibility,
        public readonly array $grants,
        public readonly array $quotaIds,
        /** #821: an extra such as "+1 Tisch", booked only with an own registration of the event. */
        public readonly bool $isAddOn = false,
        /** #823: the door phase ("Abendkasse") — its start (an ISO-8601 instant), the fee per unit net and the payment methods of the phase. */
        public readonly ?string $doorStartsAt = null,
        public readonly ?string $doorFeeNet = null,
        public readonly array $doorPaymentMethods = [],
    ) {}

    public static function ofModel(RegistrationType $type): self
    {
        return new self(
            id: $type->id,
            reference: $type->getAttributes()['reference'] ?? null,
            name: $type->name,
            unitAmountNet: $type->price_declaration?->unitAmountNet,
            taxClass: $type->price_declaration?->taxClass->value,
            settlement: $type->settlement->value,
            visibility: $type->visibility->value,
            grants: array_values($type->grants->toArray()),
            quotaIds: array_values($type->quotas->pluck('id')->all()),
            isAddOn: $type->is_addon,
            doorStartsAt: $type->door_starts_at?->toIso8601String(),
            doorFeeNet: $type->door_fee_net,
            doorPaymentMethods: PaymentMethodKeys::ordered($type->door_payment_methods),
        );
    }
}
