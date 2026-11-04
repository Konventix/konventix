<?php

declare(strict_types=1);

namespace Konventix\Admission\Data;

use Konventix\Admission\Enums\CheckpointPickupHint;
use Konventix\Admission\Models\Checkpoint;
use Konventix\Admission\Models\EventStation;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One door on the Checkpoints tab (entrance PWA design §4.3). `deletable`
 * mirrors `Actions\DeleteCheckpoint`'s rule (no device, no check-in) so the
 * button can be disabled; the action still decides. `handsOverPickups` says
 * the door is a pickup point (ADR-0087 point 6).
 *
 * `stationId` is the station the door is bound to (D-ADM-09, #620) and
 * `station` what Admission knows of it: both stay when the station leaves the
 * plan (`station.onPlan` false, or `station` null for one the read model never
 * heard of), and the tab then says so. `pickupHint` points at a gap between
 * the station and the pickup switch without closing it (I-CK1): a door at a
 * pickup station whose devices may not hand over, and a door whose devices do
 * but which stands at no pickup station of the plan. `lanes` are the door's
 * lanes (#655, D-BDG-13), in their order.
 */
#[TypeScript]
final class CheckpointRowData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly int $deviceCount,
        public readonly int $checkInCount,
        public readonly bool $deletable,
        public readonly bool $handsOverPickups,
        public readonly ?string $stationId,
        public readonly ?StationData $station,
        public readonly ?CheckpointPickupHint $pickupHint,
        /** @var list<LaneData> */
        public readonly array $lanes = [],
    ) {}

    /**
     * @param  list<LaneData>  $lanes
     */
    public static function ofDoor(Checkpoint $door, int $deviceCount, int $checkInCount, ?EventStation $station, array $lanes = []): self
    {
        $atPickupStation = $station !== null && $station->isOnPlan() && $station->isPickup();

        return new self(
            id: $door->id,
            name: $door->name,
            deviceCount: $deviceCount,
            checkInCount: $checkInCount,
            deletable: $deviceCount === 0 && $checkInCount === 0,
            handsOverPickups: $door->hands_over_pickups,
            stationId: $door->station_id,
            station: $station === null ? null : StationData::of($station),
            pickupHint: match (true) {
                $atPickupStation && ! $door->hands_over_pickups => CheckpointPickupHint::StationWithoutSwitch,
                $door->hands_over_pickups && ! $atPickupStation => CheckpointPickupHint::SwitchWithoutStation,
                default => null,
            },
            lanes: $lanes,
        );
    }
}
