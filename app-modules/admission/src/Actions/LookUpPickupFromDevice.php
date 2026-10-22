<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Konventix\Admission\Actions\Concerns\HandsOverAtPickupPoint;
use Konventix\Admission\Events\EntrancePickupLookedUp;
use Konventix\Admission\Models\EntranceDevice;
use Konventix\Admission\Support\OperatorAttribution;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Fulfillment\PickupHandover;
use Konventix\Platform\Fulfillment\PickupHandoverViewData;

/**
 * A device at a pickup point looks up a pre-order by its pickup code
 * (ADR-0087 point 6), typed or scanned (`KVXP1.<code>`). Admission never
 * reads the order: it asks Platform's `PickupHandover` — which Commerce
 * binds — at the device's brand and the event of its checkpoint, so a code
 * of another event or brand is simply not found.
 *
 * The answer carries the buyer's name as a hint (D-COM-23), which makes this
 * the second place a door device is shown a name (ADR-0033 as amended
 * 2026-09-30: on screen, online, never stored). So, like the name search,
 * every lookup is audited — the device, its checkpoint and event, the name
 * tag (`OperatorAttribution`, exactly as on a scan) and whether an order was
 * found — and **never the code**, which is the credential whoever shows it
 * collects with.
 */
final class LookUpPickupFromDevice implements AuthorizesRows, AuthorizingAction
{
    use HandsOverAtPickupPoint;

    public function __construct(private readonly PickupHandover $handover) {}

    /**
     * @throws ModelNotFoundException when the device's checkpoint is gone
     */
    public function handle(EntranceDevice $device, string $code, ?string $operatorUserId, ?string $operatorLabel): ?PickupHandoverViewData
    {
        $checkpoint = $this->pickupPointOf($device) ?? throw (new ModelNotFoundException)->setModel(EntranceDevice::class, [$device->id]);

        $view = $this->handover->lookup($device->brand_id, $checkpoint->event_id, $code);

        $operator = (new OperatorAttribution)->resolve($device->brand_id, $checkpoint->event_id, $operatorUserId, $operatorLabel);

        AfterCommit::dispatch(new EntrancePickupLookedUp(
            deviceId: $device->id,
            checkpointId: $checkpoint->id,
            eventId: $checkpoint->event_id,
            brandId: $device->brand_id,
            operatorUserId: $operator['user_id'],
            operatorLabel: $operator['label'],
            found: $view !== null,
        ));

        return $view;
    }
}
