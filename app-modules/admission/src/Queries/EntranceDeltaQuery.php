<?php

declare(strict_types=1);

namespace Konventix\Admission\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Admission\Concerns\NarrowsToEntranceDevice;
use Konventix\Admission\Models\EntranceDeltaEntry;
use Konventix\Admission\Models\EntranceDevice;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\Query;

/**
 * The delta a door device asks for (ADR-0033): the entries of its own brand
 * and its checkpoint's event after the cursor (argument `[0]`: the
 * `EntranceDevice`, `[1]`: the `since` sequence), oldest first, at most
 * `LIMIT`. Opaque admission ids and PII-free payloads only. For the
 * entrance-device actor only (`NarrowsToEntranceDevice`).
 *
 * @implements Query<EntranceDeltaEntry>
 */
final class EntranceDeltaQuery implements Query
{
    use NarrowsToEntranceDevice;

    public const int LIMIT = 5000;

    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var EntranceDevice $device */
        $device = $arguments[0];
        $since = (int) ($arguments[1] ?? 0);

        if (! $this->isEntranceDevice($actor)) {
            return EntranceDeltaEntry::withoutBrandScope()->whereRaw('1 = 0');
        }

        return EntranceDeltaEntry::withoutBrandScope()
            ->where('brand_id', $device->brand_id)
            ->whereIn('event_id', $this->eventOfDevice($device))
            ->where('sequence', '>', $since)
            ->orderBy('sequence')
            ->limit(self::LIMIT);
    }
}
