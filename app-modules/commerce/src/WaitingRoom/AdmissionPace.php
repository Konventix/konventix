<?php

declare(strict_types=1);

namespace Konventix\Commerce\WaitingRoom;

use Konventix\Commerce\Models\WaitingRoomSettings;

/**
 * How many people the waiting room admits per interval for a brand: the
 * public holding page shows it to a visitor who has no console capability,
 * so it reads the brand's setting here rather than through a console Query.
 */
final class AdmissionPace
{
    public function perInterval(string $brandId): int
    {
        return WaitingRoomSettings::forBrand($brandId)->admit_per_interval;
    }
}
