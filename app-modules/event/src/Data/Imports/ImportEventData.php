<?php

declare(strict_types=1);

namespace Konventix\Event\Data\Imports;

use Carbon\CarbonImmutable;
use Konventix\Event\Enums\EventLifecycleState;
use Konventix\Event\Enums\EventVisibility;
use Spatie\LaravelData\Attributes\Validation\Date;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Regex;
use Spatie\LaravelData\Attributes\Validation\Required;
use Spatie\LaravelData\Attributes\Validation\StringType;
use Spatie\LaravelData\Attributes\Validation\Timezone;
use Spatie\LaravelData\Data;

/**
 * One historical or running event, in its final lifecycle state. `startsAt`
 * and `endsAt` are wall-clock times in `timezone` (ADR-0027): an offset
 * suffix is accepted but the written clock time is what is stored.
 */
final class ImportEventData extends Data
{
    public function __construct(
        #[Max(191)] public readonly string $reference,
        #[Required, StringType, Max(255), Regex('/^[a-z0-9]+(-[a-z0-9]+)*$/')] public readonly string $slug,
        #[Required, StringType, Max(255)] public readonly string $name,
        #[Max(500)] public readonly ?string $description,
        #[Required, Date] public readonly string $startsAt,
        #[Required, Date] public readonly string $endsAt,
        #[Required, Timezone] public readonly string $timezone,
        public readonly EventLifecycleState $state,
        public readonly EventVisibility $visibility,
        public readonly ?CarbonImmutable $publishedAt = null,
        public readonly ?CarbonImmutable $concludedAt = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public static function rules(): array
    {
        return [
            'state' => ['required', 'in:published,concluded'],
            'endsAt' => ['after:startsAt'],
        ];
    }
}
