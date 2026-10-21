<?php

declare(strict_types=1);

namespace Konventix\Commerce\Listeners;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Konventix\Commerce\Enums\FulfillmentType;
use Konventix\Commerce\Events\OrderPaid;
use Konventix\Commerce\Fulfillment\PickupMails;
use Konventix\Commerce\Models\Order;
use Throwable;

/**
 * F5c (D-COM-22, ADR-0087 point 5): a pickup order that has just been paid
 * sends its payer the code — `commerce.pickup-code`, the code in the text and
 * the QR attached — whichever way it was paid. The other payment mails do not
 * all cover that: a card payment gets the invoice mail only, a free order its
 * confirmation. Nothing for an order without goods to collect.
 *
 * Queued after commit, like `SendOrderConfirmationOnOrderPlaced`: the code is
 * assigned inside the payment's transaction, so by the time the worker reads
 * the order it is committed. Once per order: `PickupMails` asks the delivery
 * log first, so a retry — or the `OrderPaid` of an order repaid after a
 * reversal, whose payer still holds the first mail — sends nothing more.
 *
 * Core module (never gated) — no `ShortCircuitsInactiveModule`.
 */
final class SendPickupCodeMailOnOrderPaid implements ShouldQueue
{
    use InteractsWithQueue;

    public bool $afterCommit = true;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 60];

    public function __construct(private readonly PickupMails $mails) {}

    /**
     * Whether this payment is worth a job at all: only an order with goods to
     * collect has a code to send. Every paid order — every ticket, on the
     * sale day too — passes through `OrderPaid`, and asking before queueing
     * keeps the queue free of a job that would only read the order and
     * return. Laravel calls this on an instance built without its
     * constructor, so it reads the order itself, one primary-key lookup in
     * the payment's own transaction.
     */
    public function shouldQueue(OrderPaid $event): bool
    {
        // `value()` goes through the model's cast: an enum, not the string.
        $type = Order::withoutBrandScope()->whereKey($event->orderId)->value('fulfillment_type');

        return $type instanceof FulfillmentType && $type->needsHandover();
    }

    public function handle(OrderPaid $event): void
    {
        $order = Order::withoutBrandScope()->whereKey($event->orderId)->first();

        if ($order === null || ! $order->fulfillment_type->needsHandover()) {
            return;
        }

        $this->mails->sendCode($order);
    }

    public function failed(OrderPaid $event, Throwable $exception): void
    {
        Log::error('commerce.pickup-code mail lost after its retries.', [
            'order_id' => $event->orderId,
            'brand_id' => $event->brandId,
            'reason' => $exception->getMessage(),
        ]);
    }
}
