<?php

declare(strict_types=1);

namespace Konventix\Platform\Data;

use Konventix\Platform\Dashboard\DashboardPeriod;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The dashboard's period as the page and its picker read it (#503):
 * `preset` (`30d`|`90d`|`12m`|`custom`), the first and last day as calendar
 * days, the bucket size and the zone the days are cut in.
 */
#[TypeScript]
final class DashboardPeriodData extends Data
{
    public function __construct(
        public readonly string $key,
        public readonly string $preset,
        public readonly string $from,
        public readonly string $to,
        public readonly string $bucket,
        public readonly string $timezone,
    ) {}

    public static function ofPeriod(DashboardPeriod $period): self
    {
        return new self(
            key: $period->key(),
            preset: $period->preset,
            from: $period->from,
            to: $period->to,
            bucket: $period->bucket,
            timezone: $period->timezone,
        );
    }
}
