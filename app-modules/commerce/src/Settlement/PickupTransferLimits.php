<?php

declare(strict_types=1);

namespace Konventix\Commerce\Settlement;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as SupportCollection;
use Konventix\Commerce\Enums\CartLineKind;
use Konventix\Commerce\Enums\FulfillmentType;
use Konventix\Commerce\Fulfillment\CartFulfillment;
use Konventix\Commerce\Models\Cart;
use Konventix\Commerce\Models\CartLine;
use Konventix\Commerce\Models\EventSchedule;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\ProductVariant;

/**
 * Bank transfer for goods collected at the event (D-COM-35, #597): the
 * transfer is due at the latest on the day before the event starts, on the
 * event's own clock, and an order placed too late for that is not offered a
 * transfer at all — only the methods that settle at once. An unpaid order
 * then lapses through the existing cancellation of overdue transfers
 * (`CancelOverdueBankTransferOrders`) before the event, never after it.
 *
 * The event's start comes from Commerce's own schedule read model
 * (`EventSchedule`, fed by Event's contract events, ADR-0004). The last due
 * day is the calendar day before the event's first day in the event's zone;
 * it is compared with today in the brand's calendar, the one every due day
 * is counted in (`DeferredDueDay`). A start Commerce does not know (an event
 * created before the projection, `event:replay-details` not yet run) is no
 * limit Commerce can keep, so it withholds the transfer rather than promise
 * a due day after the event.
 *
 * `OfferedSettlementAccounts` asks `allowsTransfer()` wherever accounts are
 * offered; `BankTransferSettlementAdapter` caps the due day it writes with
 * `forOrder()`. Stateless; resolved per call.
 */
final class PickupTransferLimits
{
    public function __construct(
        private readonly CartFulfillment $fulfillment,
        private readonly DeferredDueDay $dueDay,
    ) {}

    /**
     * The limit for goods collected at `$eventId`.
     */
    public function forEvent(string $brandId, string $eventId): PickupTransferLimit
    {
        $schedule = EventSchedule::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('event_id', $eventId)
            ->first();

        $start = $schedule?->startsAtInstant();

        if ($schedule === null || $start === null) {
            return new PickupTransferLimit(null);
        }

        // The event's first day as the organiser wrote it, then one calendar
        // day back — never 24 hours, which a clock change would shift.
        $firstDay = $start->setTimezone((string) $schedule->timezone)->format('Y-m-d');

        return new PickupTransferLimit(
            CarbonImmutable::createFromFormat('!Y-m-d', $firstDay, 'UTC')->subDay()->format('Y-m-d'),
        );
    }

    /**
     * The limit an order is held to; null for every order that is not of
     * goods collected at an event.
     */
    public function forOrder(Order $order): ?PickupTransferLimit
    {
        if ($order->fulfillment_type !== FulfillmentType::PickupAtEvent || $order->event_id === null) {
            return null;
        }

        return $this->forEvent((string) $order->brand_id, (string) $order->event_id);
    }

    /**
     * The limit a cart's live lines would hold their order to; null when none
     * of them is collected at an event.
     *
     * @param  Collection<int, CartLine>|null  $liveLines  the cart's lines when the caller has them
     * @param  SupportCollection<string, ProductVariant>|null  $variants  their variants with products, when the caller has them
     */
    public function forCart(Cart $cart, ?Collection $liveLines = null, ?SupportCollection $variants = null): ?PickupTransferLimit
    {
        $lines = ($liveLines ?? CartLine::withoutBrandScope()->where('cart_id', $cart->getKey())->get())
            ->whereNull('removed_at')
            ->where('kind', CartLineKind::Product)
            ->values();

        if ($lines->isEmpty()) {
            return null;
        }

        $limit = null;

        foreach ($this->fulfillment->targetsOf($lines, $variants ?? $this->fulfillment->variantsFor($cart, $lines)) as $target) {
            if ($target->type !== FulfillmentType::PickupAtEvent || $target->eventId === null) {
                continue;
            }

            $eventLimit = $this->forEvent((string) $cart->brand_id, $target->eventId);
            $limit = $limit === null ? $eventLimit : $limit->stricterOf($eventLimit);
        }

        return $limit;
    }

    /**
     * Whether a transfer can still be due in time: no limit at all, or today
     * (in the brand's calendar) is no later than the limit's last due day.
     * The day before the event itself still allows one, due that day.
     */
    public function allowsTransfer(string $brandId, ?PickupTransferLimit $limit): bool
    {
        if ($limit === null) {
            return true;
        }

        return $limit->lastDueDay !== null && $this->dueDay->todayFor($brandId) <= $limit->lastDueDay;
    }
}
