<?php

declare(strict_types=1);

namespace Konventix\Commerce\Fulfillment;

use Konventix\Commerce\Data\PickupOrderData;
use Konventix\Commerce\Enums\PickupProgress;
use Konventix\Commerce\Models\CheckedInAdmission;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Settlement\SettlementInstructions;
use Konventix\Platform\Users\UserDirectory;

/**
 * Turns paid pickup orders into what the pickup point reads (F5c, D-COM-22,
 * D-COM-23): `PickupOrderData` with the lines and what is left of each
 * (`PickupStanding`), the buyer's name and whether the ticket the order was
 * bound to is checked in. The reading half of the lookup — `PickupOrdersQuery`
 * is the other, the rows — for F5d's console and, later, the entrance app's
 * `PickupHandover::lookup()`.
 *
 * **The hints are hints.** The name and the check-in say who bought the
 * goods and whether their ticket has been used; they never decide who may
 * collect (D-COM-23). The name is the account that held the ticket at
 * checkout — Commerce keeps no holder of its own — read through Platform's
 * `UserDirectory` inside the brands the orders belong to, so no name leaves
 * the brands the caller may see; the billing party is the fallback. The
 * check-in is Commerce's own projection of Admission's check-ins
 * (ADR-0037), one row per checked-in admission: `true` when the bound
 * admission has one, `false` when it has none, null when the order is bound
 * to no ticket.
 *
 * An order without a pickup code (not paid, or nothing to collect) has no
 * view. Stateless; safe as a plain container resolution under Octane.
 */
final class PickupOrderViews
{
    public function __construct(
        private readonly PickupStanding $standing,
        private readonly UserDirectory $users,
    ) {}

    /**
     * @param  iterable<Order>  $orders
     * @return list<PickupOrderData> in the order given, orders without a code left out
     */
    public function forOrders(iterable $orders): array
    {
        /** @var list<Order> $coded */
        $coded = [];

        foreach ($orders as $order) {
            if ($order->pickup_code !== null) {
                $coded[] = $order;
            }
        }

        if ($coded === []) {
            return [];
        }

        $lines = $this->standing->linesFor($coded);
        $names = $this->names($coded);
        $checkedIn = $this->checkedInAdmissions($coded);

        return array_map(function (Order $order) use ($lines, $names, $checkedIn): PickupOrderData {
            $orderLines = $lines[(string) $order->getKey()];
            $open = PickupStanding::isOpen($orderLines);

            return new PickupOrderData(
                orderId: (string) $order->getKey(),
                orderReference: SettlementInstructions::orderReference($order),
                pickupCode: (string) $order->pickup_code,
                fulfillmentType: $order->fulfillment_type,
                eventId: $order->event_id,
                paidAt: $order->paid_at?->toIso8601String(),
                buyerName: $this->buyerName($order, $names),
                buyerUsername: $order->payer_user_id === null ? null : ($names[$order->payer_user_id]['username'] ?? null),
                ticketCheckedIn: $order->admission_id === null ? null : isset($checkedIn[$order->admission_id]),
                lines: $orderLines,
                open: $open,
                progress: PickupProgress::of($orderLines),
                minimumAge: PickupStanding::highestAge($orderLines),
            );
        }, $coded);
    }

    /**
     * @param  list<Order>  $orders
     * @return array<string, array{name: string, email: string, username: string}>
     */
    private function names(array $orders): array
    {
        $payers = array_values(array_unique(array_filter(array_map(
            static fn (Order $order): ?string => $order->payer_user_id,
            $orders,
        ))));

        if ($payers === []) {
            return [];
        }

        $brandIds = array_values(array_unique(array_map(static fn (Order $order): string => (string) $order->brand_id, $orders)));

        return $this->users->namesFor($payers, $brandIds);
    }

    /**
     * @param  array<string, array{name: string, email: string, username: string}>  $names
     */
    private function buyerName(Order $order, array $names): ?string
    {
        $account = $order->payer_user_id === null ? null : ($names[$order->payer_user_id]['name'] ?? null);

        if ($account !== null && $account !== '') {
            return $account;
        }

        $party = $order->billing_party;

        return $party->organizationName ?? $party?->recipientName;
    }

    /**
     * @param  list<Order>  $orders
     * @return array<string, true> admission id => checked in
     */
    private function checkedInAdmissions(array $orders): array
    {
        $admissionIds = array_values(array_unique(array_filter(array_map(
            static fn (Order $order): ?string => $order->admission_id,
            $orders,
        ))));

        if ($admissionIds === []) {
            return [];
        }

        $brandIds = array_values(array_unique(array_map(static fn (Order $order): string => (string) $order->brand_id, $orders)));

        return array_fill_keys(
            CheckedInAdmission::withoutBrandScope()
                ->whereIn('brand_id', $brandIds)
                ->whereIn('admission_id', $admissionIds)
                ->pluck('admission_id')
                ->map(strval(...))
                ->all(),
            true,
        );
    }
}
