<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Illuminate\Support\Collection;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Settlement\SettlementInstructions;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** One order "cancel all uncollected on-site orders" would cancel, listed before the operator confirms. */
#[TypeScript]
final class UncollectedOrderData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $reference,
        public readonly ?string $payerName,
        public readonly ?string $payerUsername,
        public readonly string $currency,
        public readonly string $totalGross,
    ) {}

    /**
     * @param  Collection<int, Order>  $orders
     * @param  array<string, array{name: string, email: string, username: string}>  $accounts  `UserDirectory::namesFor()`'s answer
     * @return list<self>
     */
    public static function ofOrders(Collection $orders, array $accounts): array
    {
        return array_values($orders->map(static fn (Order $order): self => new self(
            id: (string) $order->getKey(),
            reference: SettlementInstructions::orderReference($order),
            payerName: $accounts[$order->payer_user_id]['name'] ?? $order->billing_party?->displayName(),
            payerUsername: $accounts[$order->payer_user_id]['username'] ?? null,
            currency: $order->currency,
            totalGross: $order->total_gross,
        ))->all());
    }
}
