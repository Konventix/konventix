<?php

declare(strict_types=1);

namespace Konventix\Admission\Data;

use Konventix\Admission\Enums\StationType;
use Konventix\Admission\Models\EventStation;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A station of the event's plan as the Checkpoints tab shows it (D-ADM-09,
 * #620): the select's options and a door's own station. `onPlan` says it is
 * still published, active and not removed — a door keeps its station when it
 * leaves the plan, and the tab then says "no longer on the plan" and offers no
 * link. `typeLabel` is the type in the console's language; `type` stays the
 * wire value. No ids beyond the station's own, nothing personal.
 */
#[TypeScript]
final class StationData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $type,
        public readonly string $typeLabel,
        public readonly bool $onPlan,
    ) {}

    public static function of(EventStation $station): self
    {
        return new self(
            id: $station->id,
            name: $station->name,
            type: $station->type,
            typeLabel: StationType::labelOf($station->type),
            onPlan: $station->isOnPlan(),
        );
    }

    /**
     * @param  iterable<EventStation>  $stations
     * @return list<self>
     */
    public static function ofStations(iterable $stations): array
    {
        $rows = [];

        foreach ($stations as $station) {
            $rows[] = self::of($station);
        }

        return $rows;
    }
}
