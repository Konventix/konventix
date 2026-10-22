<?php

declare(strict_types=1);

namespace Konventix\Commerce\Fulfillment;

use Konventix\Commerce\Actions\HandOverLines;
use Konventix\Commerce\Data\PickupLineData;
use Konventix\Commerce\Data\PickupOrderData;
use Konventix\Commerce\Enums\FulfillmentStatus;
use Konventix\Commerce\Exceptions\HandoverRefusedException;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Queries\PickupOrdersQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Fulfillment\HandoverActor;
use Konventix\Platform\Fulfillment\PickupHandoverLineData;
use Konventix\Platform\Fulfillment\PickupHandoverProvider;
use Konventix\Platform\Fulfillment\PickupHandoverRefusal;
use Konventix\Platform\Fulfillment\PickupHandoverResultData;
use Konventix\Platform\Fulfillment\PickupHandoverViewData;

/**
 * Commerce's answer to Platform's `PickupHandover` (ADR-0087 point 6): the
 * entrance app's pickup mode, on exactly what the console of F5d uses — the
 * F5c lookup (`PickupOrdersQuery`, `PickupOrderViews`) and the F5b Action
 * (`HandOverLines`). No read or write path of its own.
 *
 * **The code, the whole code and nothing but the code.** A device finds an
 * order only by its complete pickup code (typed in any form or scanned as
 * `KVXP1.<code>`, `PickupCode::normalise()`), at the brand and the event it
 * is bound to; the console's other search keys — a name, an e-mail, an order
 * or ticket reference, the first half of a code — are not offered, so a
 * device can neither browse orders nor find a person by name through it. A
 * code that is not complete is "not found" without asking the database.
 *
 * Runs as the system actor `commerce:pickup-handover`: the caller (Admission's
 * authenticated entrance route) vouches for the device, and the audit rows
 * name the device and its name tag from the `HandoverActor` instead of this
 * actor (`OrderLineHandedOver`). Every refusal of `HandOverLines` is a result
 * with its code and message and the order as it now stands.
 */
final class CommercePickupHandover implements PickupHandoverProvider
{
    public const string ACTOR = 'commerce:pickup-handover';

    public function __construct(
        private readonly ActionDispatcher $dispatcher,
        private readonly PickupOrderViews $views,
    ) {}

    public function lookup(string $brandId, string $eventId, string $code): ?PickupHandoverViewData
    {
        $order = $this->find($brandId, $eventId, $code);

        return $order === null ? null : $this->view($order);
    }

    public function handOver(
        string $brandId,
        string $eventId,
        string $code,
        array $quantities,
        bool $ageConfirmed,
        HandoverActor $actor,
        ?array $expectedHandedOver = null,
    ): PickupHandoverResultData {
        $order = $this->find($brandId, $eventId, $code);

        if ($order === null) {
            return PickupHandoverResultData::refused(PickupHandoverRefusal::NotFound, __('No paid pickup order has this code at this event.'));
        }

        try {
            $this->dispatcher->as(Actor::system(self::ACTOR))->dispatch(
                HandOverLines::class,
                $order,
                $quantities,
                $ageConfirmed,
                $expectedHandedOver,
                $actor,
            );
        } catch (HandoverRefusedException $refused) {
            return PickupHandoverResultData::refused(
                PickupHandoverRefusal::tryFrom($refused->reason) ?? PickupHandoverRefusal::NotFound,
                $refused->getMessage(),
                $this->current($brandId, $eventId, $code),
            );
        }

        return PickupHandoverResultData::done(
            array_sum(array_filter($quantities, static fn (int $units): bool => $units > 0)),
            $this->current($brandId, $eventId, $code),
        );
    }

    /**
     * The paid pickup order behind a complete code, at this brand and event.
     */
    private function find(string $brandId, string $eventId, string $code): ?Order
    {
        $canonical = PickupCode::normalise($code);

        if ($canonical === null || $brandId === '' || $eventId === '') {
            return null;
        }

        /** @var Order|null $order */
        $order = $this->dispatcher->as(Actor::system(self::ACTOR))
            ->query(PickupOrdersQuery::class, [$brandId], $eventId)
            ->where('orders.pickup_code', $canonical)
            ->first();

        return $order;
    }

    /** The order as it stands after a call — read again, the lines' counts are the committed ones. */
    private function current(string $brandId, string $eventId, string $code): ?PickupHandoverViewData
    {
        $order = $this->find($brandId, $eventId, $code);

        return $order === null ? null : $this->view($order);
    }

    private function view(Order $order): ?PickupHandoverViewData
    {
        $view = $this->views->forOrders([$order])[0] ?? null;

        return $view === null ? null : self::of($view);
    }

    private static function of(PickupOrderData $order): PickupHandoverViewData
    {
        return new PickupHandoverViewData(
            pickupCode: $order->pickupCode,
            orderReference: $order->orderReference,
            buyerName: $order->buyerName,
            ticketCheckedIn: $order->ticketCheckedIn,
            lines: array_map(static fn (PickupLineData $line): PickupHandoverLineData => new PickupHandoverLineData(
                orderLineId: $line->orderLineId,
                label: $line->label,
                quantity: $line->quantity,
                handedOverQuantity: $line->handedOverQuantity,
                creditedQuantity: $line->creditedQuantity,
                leftQuantity: $line->leftQuantity,
                prepared: in_array($line->status, [FulfillmentStatus::Prepared, FulfillmentStatus::HandedOver], true),
                minimumAge: $line->minimumAge,
            ), $order->lines),
            open: $order->open,
            minimumAge: $order->minimumAge,
        );
    }
}
