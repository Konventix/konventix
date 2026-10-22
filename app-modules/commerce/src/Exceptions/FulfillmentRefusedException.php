<?php

declare(strict_types=1);

namespace Konventix\Commerce\Exceptions;

use Konventix\Commerce\Enums\FulfillmentRefusal;
use Konventix\Commerce\Enums\FulfillmentType;
use RuntimeException;

/**
 * A product cannot go into the cart, or the cart cannot become an order, for
 * a fulfillment reason (F5b, D-COM-21, D-COM-25, ADR-0087). Thrown by
 * `AddProductToCart` and `PlaceOrderFromCart`, before anything is written.
 * The message is the buyer's, in the request's language, and the controller
 * shows it as it stands — on the quantity field when adding, as a toast on
 * the cart when checking out.
 */
final class FulfillmentRefusedException extends RuntimeException
{
    public function __construct(public readonly FulfillmentRefusal $reason, string $message)
    {
        parent::__construct($message);
    }

    /** Adding a product of another type than the cart already holds (D-COM-21). */
    public static function mixed(string $productName, FulfillmentType $productType, FulfillmentType $cartType): self
    {
        return new self(FulfillmentRefusal::Mixed, __('“:product” (:type) cannot share an order with what is already in your cart (:cartType): every order has one way of handing over. Complete or empty your cart first, then order it on its own.', [
            'product' => $productName,
            'type' => $productType->label(),
            'cartType' => $cartType->label(),
        ]));
    }

    /**
     * A cart that holds more than one type at checkout — a registration
     * placed beside goods by the registration form, or a product whose type
     * the organiser changed while it sat in the cart.
     *
     * @param  list<FulfillmentType>  $types
     */
    public static function mixedCart(array $types): self
    {
        return new self(FulfillmentRefusal::Mixed, __('Your cart holds items that cannot be in one order: :types. Remove one kind, complete the order, then order the rest on its own.', [
            'types' => implode(', ', array_map(static fn (FulfillmentType $type): string => $type->label(), $types)),
        ]));
    }

    /** Goods to collect at another event than those already in the cart. */
    public static function otherEvent(string $productName): self
    {
        return new self(FulfillmentRefusal::OtherEvent, __('“:product” is collected at another event than the goods in your cart. Complete or empty your cart first, then order it on its own.', [
            'product' => $productName,
        ]));
    }

    /**
     * No valid ticket to the product's event in the buyer's own name
     * (D-PLT-23). Most buyers who meet this do hold a ticket they never
     * assigned to themselves — a ticket is issued without a holder, to be
     * assigned under "My tickets" — so the message says that way out, and
     * where `$boughtOne` the buyer is told so outright (they paid for a ticket
     * to this event, and it is not in their name).
     */
    public static function noTicket(string $productName, bool $boughtOne = false): self
    {
        return new self(FulfillmentRefusal::NoTicket, $boughtOne
            ? __('“:product” is collected at the event and needs a ticket to it in your own name. You bought a ticket for this event, but it is not assigned to you yet: assign it to yourself under “My tickets” first, then order.', ['product' => $productName])
            : __('“:product” is collected at the event and can only be ordered with a ticket to it in your own name. If you bought a ticket and have not assigned it to yourself yet, do that under “My tickets” first.', ['product' => $productName]));
    }

    /**
     * Where the buyer assigns a ticket to themselves (the ticket manager,
     * `admission.tickets.mine`) — the way out of `no_ticket`; null for every
     * other reason. A relative URL: it is shown on the brand's own host.
     */
    public function ticketsUrl(): ?string
    {
        return $this->reason === FulfillmentRefusal::NoTicket
            ? route('admission.tickets.mine', absolute: false)
            : null;
    }

    /** The event has no pickup point, or several competing ones (D-COM-25). */
    public static function noPickupPoint(string $productName): self
    {
        return new self(FulfillmentRefusal::NoPickupPoint, __('“:product” cannot be ordered yet: the event has no pickup point.', [
            'product' => $productName,
        ]));
    }

    public static function noEvent(string $productName): self
    {
        return new self(FulfillmentRefusal::NoEvent, __('“:product” cannot be ordered: it names no event to collect it at.', [
            'product' => $productName,
        ]));
    }

    public static function notAvailable(string $productName, FulfillmentType $type): self
    {
        return new self(FulfillmentRefusal::NotAvailable, __('“:product” cannot be ordered: :type is not available yet.', [
            'product' => $productName,
            'type' => $type->label(),
        ]));
    }
}
