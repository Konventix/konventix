<?php

declare(strict_types=1);

namespace Konventix\Commerce\Fulfillment;

use Konventix\Commerce\Enums\FulfillmentType;
use Konventix\Commerce\Models\Product;

/**
 * What one cart line asks of the order's fulfillment (D-COM-21, ADR-0087
 * point 1): its type, and for `pickup_at_event` the event too — goods to
 * collect at two events cannot share an order, because the order binds to
 * one event and one ticket. A cart is consistent when all its lines name one
 * target; a registration line is always `none`.
 */
final readonly class FulfillmentTarget
{
    public function __construct(public FulfillmentType $type, public ?string $eventId = null) {}

    public static function none(): self
    {
        return new self(FulfillmentType::None);
    }

    public static function ofProduct(Product $product): self
    {
        return new self(
            $product->fulfillment_type,
            $product->fulfillment_type->needsEvent() ? $product->event_id : null,
        );
    }

    public function key(): string
    {
        return $this->eventId === null ? $this->type->value : $this->type->value.':'.$this->eventId;
    }

    public function equals(self $other): bool
    {
        return $this->key() === $other->key();
    }
}
