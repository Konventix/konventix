<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Konventix\Commerce\Fulfillment\PickupPointResolution;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\LiteralTypeScriptType;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * An event's pickup point as the product editor shows it (D-COM-25,
 * ADR-0087 point 3): `one` names the station that collects the event's
 * `pickup_at_event` orders; `none` and `several` are the two states in which
 * such goods cannot be bought, and `several` lists the stations that compete
 * so the organiser knows which to switch off on the hall plan.
 */
#[TypeScript]
final class PickupPointStatusData extends Data
{
    /**
     * @param  'none'|'one'|'several'  $state
     * @param  list<string>  $names  the offered pickup stations of the event, by name
     */
    public function __construct(
        public readonly string $eventId,
        #[LiteralTypeScriptType("'none' | 'one' | 'several'")]
        public readonly string $state,
        public readonly array $names,
    ) {}

    public static function ofResolution(string $eventId, PickupPointResolution $resolution): self
    {
        return new self(
            eventId: $eventId,
            state: match (true) {
                $resolution->isResolved() => 'one',
                $resolution->isAmbiguous() => 'several',
                default => 'none',
            },
            names: $resolution->names(),
        );
    }
}
