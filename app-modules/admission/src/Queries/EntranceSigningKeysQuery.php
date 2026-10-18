<?php

declare(strict_types=1);

namespace Konventix\Admission\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Admission\Concerns\NarrowsToEntranceDevice;
use Konventix\Admission\Models\EntranceDevice;
use Konventix\Admission\Models\EntranceSigningKey;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\Query;

/**
 * The public keys a door device must accept signatures from (ADR-0033):
 * currently signing plus retired-but-unexpired ones of the device's brand
 * (argument `[0]`: the `EntranceDevice`). For the entrance-device actor only.
 *
 * @implements Query<EntranceSigningKey>
 */
final class EntranceSigningKeysQuery implements Query
{
    use NarrowsToEntranceDevice;

    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var EntranceDevice $device */
        $device = $arguments[0];

        if (! $this->isEntranceDevice($actor)) {
            return EntranceSigningKey::withoutBrandScope()->whereRaw('1 = 0');
        }

        return EntranceSigningKey::withoutBrandScope()
            ->where('brand_id', $device->brand_id)
            ->publishable();
    }
}
