<?php

declare(strict_types=1);

namespace Konventix\Platform\Fulfillment;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What {@see PickupHandover::handOver()} did (ADR-0087 point 6): either the
 * units went out (`handedOver`, `units` of them), or nothing was written and
 * `refusal` says why, with `message` in the request's language as a
 * fallback. `order` is the order as it stands after the call — on a refusal
 * too, so a device whose view was stale (`changed`, `too_many`) shows the
 * truth at once — and null only when there is no order to show
 * (`not_found`, `unavailable`).
 */
#[TypeScript]
final class PickupHandoverResultData extends Data
{
    public function __construct(
        public readonly bool $handedOver,
        public readonly ?PickupHandoverRefusal $refusal,
        public readonly ?string $message,
        public readonly int $units,
        public readonly ?PickupHandoverViewData $order,
    ) {}

    public static function done(int $units, ?PickupHandoverViewData $order): self
    {
        return new self(true, null, null, $units, $order);
    }

    public static function refused(PickupHandoverRefusal $refusal, string $message, ?PickupHandoverViewData $order = null): self
    {
        return new self(false, $refusal, $message, 0, $order);
    }
}
