<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Konventix\Admission\Actions\Concerns\HandsOverAtPickupPoint;
use Konventix\Admission\Doors\EntranceDeviceActor;
use Konventix\Admission\Models\EntranceDevice;
use Konventix\Admission\Support\OperatorAttribution;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Fulfillment\HandoverActor;
use Konventix\Platform\Fulfillment\PickupHandover;
use Konventix\Platform\Fulfillment\PickupHandoverResultData;

/**
 * A device at a pickup point hands over units of a pre-order (ADR-0087
 * point 6, D-COM-24): the chosen quantity per line, the age confirmation for
 * 16/18 goods (D-COM-33) and the handed-over count of each line as the device
 * saw it, through Platform's `PickupHandover` at the device's brand and the
 * event of its checkpoint. Commerce owns the status, the rules and the write;
 * Admission writes nothing and decides nothing beyond "this device may".
 *
 * **Online only** (D-COM-33): there is no queue behind this, and nothing of
 * the order is kept on the device. A retry after a lost answer sends the same
 * seen counts and is refused as `changed` with the order as it now stands,
 * so goods never go out twice.
 *
 * **Who did it** is the door's attribution, as on a scan: the name tag goes
 * through `OperatorAttribution` (a user id only for crew of this event,
 * otherwise the free text) and travels to Commerce in the `HandoverActor`
 * with the device, whose audit rows record both (D-COM-31: every handover,
 * person and time).
 */
final class HandOverPickupFromDevice implements AuthorizesRows, AuthorizingAction
{
    use HandsOverAtPickupPoint;

    public function __construct(private readonly PickupHandover $handover) {}

    /**
     * @param  array<string, int>  $quantities  order line id => units handed over now
     * @param  array<string, int>  $seenHandedOver  order line id => units handed over as the device saw the line
     *
     * @throws ModelNotFoundException when the device's checkpoint is gone
     */
    public function handle(
        EntranceDevice $device,
        string $code,
        array $quantities,
        array $seenHandedOver,
        bool $ageConfirmed,
        ?string $operatorUserId,
        ?string $operatorLabel,
    ): PickupHandoverResultData {
        $checkpoint = $this->pickupPointOf($device) ?? throw (new ModelNotFoundException)->setModel(EntranceDevice::class, [$device->id]);

        $operator = (new OperatorAttribution)->resolve($device->brand_id, $checkpoint->event_id, $operatorUserId, $operatorLabel);

        return $this->handover->handOver(
            $device->brand_id,
            $checkpoint->event_id,
            $code,
            $quantities,
            $ageConfirmed,
            HandoverActor::entranceDevice($device->id, EntranceDeviceActor::NAME, $operator['user_id'], $operator['label']),
            $seenHandedOver,
        );
    }
}
