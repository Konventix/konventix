<?php

declare(strict_types=1);

namespace Konventix\Platform\Fulfillment;

/**
 * The module that owns pickup orders, answering {@see PickupHandover}
 * (ADR-0087 point 6). Commerce is the only one: it binds this over its own
 * lookup and its own handover Action, tagged with {@see PickupHandover::TAG}
 * in its provider; Platform imports no implementation (ADR-0004).
 *
 * Implementations run on the API host, where no brand is resolved: they
 * filter on the ids they are given and escape `BrandScope` themselves
 * (`.ai/rules/app-modules-src.md`). A refusal is a result, never an
 * exception.
 */
interface PickupHandoverProvider
{
    public function lookup(string $brandId, string $eventId, string $code): ?PickupHandoverViewData;

    /**
     * @param  array<string, int>  $quantities  order line id => units handed over now
     * @param  array<string, int>|null  $expectedHandedOver  order line id => units handed over as the caller last saw it
     */
    public function handOver(
        string $brandId,
        string $eventId,
        string $code,
        array $quantities,
        bool $ageConfirmed,
        HandoverActor $actor,
        ?array $expectedHandedOver = null,
    ): PickupHandoverResultData;
}
