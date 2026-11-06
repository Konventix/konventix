<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Settlement\ProviderLabels;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** One payment attempt of an order. */
#[TypeScript]
final class CommerceOrderPaymentData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $provider,
        public readonly string $providerLabel,
        public readonly ?string $methodLabel,
        public readonly ?string $reference,
        public readonly string $status,
        public readonly string $amount,
        public readonly string $currency,
        public readonly ?string $externalId,
        public readonly ?string $failureReason,
        public readonly ?string $receivedAt,
        public readonly ?string $failedAt,
    ) {}

    public static function ofPayment(Payment $payment): self
    {
        return new self(
            id: (string) $payment->getKey(),
            provider: $payment->provider,
            providerLabel: ProviderLabels::labelFor($payment->provider),
            methodLabel: $payment->method?->label(),
            reference: $payment->reference,
            status: $payment->status->value,
            amount: (string) $payment->amount,
            currency: $payment->currency,
            externalId: $payment->external_id,
            failureReason: $payment->failure_reason,
            receivedAt: $payment->received_at?->toIso8601String(),
            failedAt: $payment->failed_at?->toIso8601String(),
        );
    }
}
