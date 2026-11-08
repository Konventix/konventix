<?php

declare(strict_types=1);

namespace Konventix\Event\Data;

use Konventix\Event\Models\EventLanDetails;
use Spatie\LaravelData\Attributes\Validation\BooleanType;
use Spatie\LaravelData\Attributes\Validation\IntegerType;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Attributes\Validation\Nullable;
use Spatie\LaravelData\Attributes\Validation\Required;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The "LAN details" card of an event and its "not listed" switch (D-PUB-01,
 * D-PUB-02, #757), in the LAN Party Publishing Standard's own terms. The six
 * policy fields are its 0-15 bitsets (`Publishing\LanDetailOptions` names the
 * flags; the Action refuses a bit the field does not know), the speeds are
 * Mbps and may be left empty.
 */
#[TypeScript]
final class LanDetailsData extends Data
{
    public function __construct(
        #[Required, BooleanType]
        public readonly bool $notListed,

        #[Required, IntegerType, Min(0), Max(15)]
        public readonly int $attendanceMode,

        #[Required, IntegerType, Min(0), Max(15)]
        public readonly int $sleeping,

        #[Required, BooleanType]
        public readonly bool $hasShowers,

        #[Required, IntegerType, Min(0), Max(15)]
        public readonly int $alcoholPolicy,

        #[Required, IntegerType, Min(0), Max(15)]
        public readonly int $smokingPolicy,

        #[Required, IntegerType, Min(0), Max(15)]
        public readonly int $agePolicy,

        #[Required, IntegerType, Min(0), Max(15)]
        public readonly int $foodPolicy,

        #[Nullable, IntegerType, Min(0), Max(1000000)]
        public readonly ?int $networkMbps = null,

        #[Nullable, IntegerType, Min(0), Max(1000000)]
        public readonly ?int $internetMbps = null,

        #[Nullable, IntegerType, Min(0), Max(1000000)]
        public readonly ?int $wifiMbps = null,
    ) {}

    /**
     * The card's values for an event: the saved record, or "nothing arranged,
     * listed" for an event that never had one. Named `of*`: laravel-data
     * routes every public static `from*` through its magic creation
     * (.ai/rules/data.md).
     */
    public static function ofRow(?EventLanDetails $row): self
    {
        return new self(
            notListed: $row->not_listed ?? false,
            attendanceMode: $row->attendance_mode ?? 0,
            sleeping: $row->sleeping ?? 0,
            hasShowers: $row->has_showers ?? false,
            alcoholPolicy: $row->alcohol_policy ?? 0,
            smokingPolicy: $row->smoking_policy ?? 0,
            agePolicy: $row->age_policy ?? 0,
            foodPolicy: $row->food_policy ?? 0,
            networkMbps: $row?->network_mbps,
            internetMbps: $row?->internet_mbps,
            wifiMbps: $row?->wifi_mbps,
        );
    }
}
