<?php

declare(strict_types=1);

namespace Database\Seeders\Demo\Showcase\Ticketing;

use Database\Seeders\Demo\Showcase\ShowcaseContext;
use Database\Seeders\Demo\Showcase\ShowcaseStage;
use Konventix\Commerce\Actions\RefundOrder;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\RefundReason;
use Konventix\Commerce\Models\Order;
use Konventix\Event\Enums\EventLifecycleState;
use Konventix\Registration\Models\RegistrationType;

/**
 * After the cancellation: the Turniertag's paid orders are refunded, all
 * but {@see TicketingNames::CANCELLED_PENDING_REFUNDS}, which waits for the
 * orga (STORY.md "refunds done for most, one pending"). A whole refund
 * cancels its registration (`OrderLineCancelled`, `order_refunded`) and
 * issues the Gutschrift.
 *
 * Called from the slice's `finish()`, after every slice's `Aftermath`, on
 * purpose: the programme slice announces the cancellation to everybody
 * registered in `Aftermath`, and a refund taken first would have cancelled
 * most of that audience before it heard the news — organisers announce,
 * then refund. Idempotent: once the event has a refunded order, nothing
 * is refunded again.
 */
final class TicketingAftermath
{
    public function refundCancelledEvent(ShowcaseContext $context): void
    {
        $event = $context->event(ShowcaseStage::Cancelled);

        if ($event === null || $event->state !== EventLifecycleState::Cancelled) {
            return;
        }

        $ticket = RegistrationType::query()
            ->where('event_id', $event->getKey())
            ->where('name', TicketingNames::TYPE_TOURNAMENT)
            ->first();

        if ($ticket === null) {
            return;
        }

        $orders = Order::query()->where('event_id', $event->getKey())->orderBy('created_at')->get();

        if ($orders->contains(fn (Order $order): bool => $order->status === OrderStatus::Refunded)) {
            return;
        }

        $paid = $orders->filter(fn (Order $order): bool => $order->status === OrderStatus::Paid)->values();

        foreach ($paid->slice(0, max(0, $paid->count() - TicketingNames::CANCELLED_PENDING_REFUNDS)) as $order) {
            $context->clock()->real(fn () => $context->as('commerce')->dispatch(
                RefundOrder::class,
                $order,
                RefundReason::EventCancelled->value,
                'Turniertag abgesagt, die Halle steht nicht zur Verfügung.',
            ));
        }
    }
}
