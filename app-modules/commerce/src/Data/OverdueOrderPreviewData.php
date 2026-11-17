<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Carbon\Carbon;
use Illuminate\Support\Collection;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Settlement\PaymentWindow;
use Konventix\Commerce\Settlement\SettlementInstructions;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** One order "cancel all overdue bank transfers" would cancel, listed before the operator confirms (#359). */
#[TypeScript]
final class OverdueOrderPreviewData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $reference,
        public readonly ?string $payerName,
        public readonly ?string $payerUsername,
        public readonly string $currency,
        public readonly string $totalGross,
        /** Calendar day (Y-m-d). */
        public readonly ?string $settlementDueOn,
        /** Whole days past the due day in the order's brand calendar. */
        public readonly int $daysOverdue,
    ) {}

    /**
     * @param  Collection<int, Order>  $orders
     * @param  array<string, array{name: string, email: string, username: string}>  $accounts  `UserDirectory::namesFor()`'s answer
     * @return list<self>
     */
    public static function ofOrders(Collection $orders, array $accounts, PaymentWindow $window): array
    {
        return array_values($orders->map(static fn (Order $order): self => new self(
            id: (string) $order->getKey(),
            reference: SettlementInstructions::orderReference($order),
            payerName: $accounts[$order->payer_user_id]['name'] ?? $order->billing_party?->displayName(),
            payerUsername: $accounts[$order->payer_user_id]['username'] ?? null,
            currency: $order->currency,
            totalGross: $order->total_gross,
            settlementDueOn: $order->settlement_due_on?->toDateString(),
            daysOverdue: $order->settlement_due_on === null
                ? 0
                : (int) $order->settlement_due_on->copy()->startOfDay()->diffInDays(Carbon::parse($window->brandToday($order->brand_id))),
        ))->all());
    }
}
