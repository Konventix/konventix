<?php

declare(strict_types=1);

namespace Konventix\Messaging\Notices;

use Konventix\Messaging\Sending\ResolveBrandTimezone;
use Konventix\Platform\Models\Brand;

/**
 * The zone an operator's on-call plan is written in (#649 AP6, D-NTF-10).
 * An operator has no time zone of its own; its brands do (Messaging's brand
 * setting, the one the night pause reads). The roster takes the zone most of
 * the operator's brands share, the oldest brand's winning a tie, and the
 * application zone for an operator without brands, so one plan always has
 * exactly one clock. The page shows the zone next to the grid.
 *
 * Reads the brands itself rather than through `ChainStages`, which resolves
 * the roster: that would be a cycle in the container.
 */
final class OnCallZone
{
    public function __construct(private readonly ResolveBrandTimezone $brandTimezone) {}

    public function for(string $operatorId): string
    {
        $count = [];

        foreach (Brand::query()->where('operator_id', $operatorId)->orderBy('created_at')->orderBy('id')->pluck('id') as $brandId) {
            $zone = $this->brandTimezone->handle((string) $brandId);
            $count[$zone] = ($count[$zone] ?? 0) + 1;
        }

        if ($count === []) {
            return (string) config('app.timezone');
        }

        // Stable: arsort keeps the first-seen (oldest brand's) zone ahead on a tie.
        arsort($count);

        return (string) array_key_first($count);
    }
}
