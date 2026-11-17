<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Illuminate\Support\Collection;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Settlement\SettlementInstructions;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** One order in the cash desk's list: what the cashier reads out and books. */
#[TypeScript]
final class PosOrderData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $reference,
        public readonly ?string $buyerName,
        public readonly ?string $buyerUsername,
        public readonly ?string $email,
        public readonly string $currency,
        public readonly string $totalGross,
        /** A payment that came back out: the desk marks it instead of offering to book it. */
        public readonly bool $reversed,
    ) {}

    /**
     * `of*`, never `from*` (.ai/rules/data.md).
     *
     * @param  array<string, array{name: string, email: string, username: string}>  $accounts  `UserDirectory::namesFor()`'s answer
     */
    public static function ofOrder(Order $order, array $accounts): self
    {
        return new self(
            id: (string) $order->getKey(),
            reference: SettlementInstructions::orderReference($order),
            buyerName: $accounts[$order->payer_user_id]['name'] ?? $order->billing_party?->displayName(),
            buyerUsername: $accounts[$order->payer_user_id]['username'] ?? null,
            email: $accounts[$order->payer_user_id]['email'] ?? $order->billing_party?->email,
            currency: $order->currency,
            totalGross: $order->total_gross,
            reversed: $order->status === OrderStatus::PaymentReversed,
        );
    }

    /**
     * @param  Collection<int, Order>  $orders
     * @param  array<string, array{name: string, email: string, username: string}>  $accounts
     * @return list<self>
     */
    public static function ofOrders(Collection $orders, array $accounts): array
    {
        return array_values($orders->map(static fn (Order $order): self => self::ofOrder($order, $accounts))->all());
    }
}
