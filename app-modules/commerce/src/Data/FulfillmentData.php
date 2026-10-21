<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Konventix\Commerce\Enums\FulfillmentType;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * How an order's goods reach the buyer, as the cart, the confirmation step
 * and the order page say it (F5b, D-COM-21, D-COM-25, D-COM-28, ADR-0087):
 * the one type, for pickup at the event the event's pickup point as it is
 * now (`pickupPointName`, null while the event has none or several), for
 * pickup at the organiser the operator's address, one line per part.
 * Built by `Fulfillment\DescribeFulfillment`.
 */
#[TypeScript]
final class FulfillmentData extends Data
{
    /**
     * @param  list<string>  $pickupAddress
     */
    public function __construct(
        public readonly FulfillmentType $type,
        public readonly ?string $pickupPointName = null,
        public readonly array $pickupAddress = [],
    ) {}
}
