<?php

declare(strict_types=1);

namespace Konventix\Resources\Events;

/**
 * A station's standing changed (ADR-0086, D-RES-01): it appeared in a saved
 * plan, was renamed, retyped, switched on or off, left the document, or its
 * plan was published or withdrawn. The state is carried whole, so a consumer
 * keeps its read model with one upsert keyed by `stationId` and never has to
 * ask Resources — Commerce's pickup point is a station whose `type` is
 * `pickup` (D-COM-25), and it is offered while `published && active &&
 * ! removed`.
 *
 * Dispatched after the commit through `AfterCommit` (never inside the save
 * transaction), and only when one of the fields below changed: moving a
 * station or turning it is a Resources matter and announces nothing.
 * `resources:replay-stations` announces every live station again for a
 * consumer that was installed late. Payload is scalars/ULIDs only (ADR-0004);
 * `type` is the `StationType` wire value.
 */
final readonly class StationChanged
{
    public function __construct(
        public string $stationId,
        public string $planId,
        public string $eventId,
        public string $brandId,
        public string $name,
        public string $type,
        public bool $active,
        public bool $published,
        public bool $removed,
    ) {}
}
