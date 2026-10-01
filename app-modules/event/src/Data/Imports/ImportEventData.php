<?php

declare(strict_types=1);

namespace Konventix\Event\Data\Imports;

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
 * One historical or running event, in its final lifecycle state. Every time
 * is read in the event's `timezone` (ADR-0027): without an offset it is wall
 * clock in that zone, with an offset or Z it is converted into it.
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
        #[Date] public readonly ?string $publishedAt = null,
        #[Date] public readonly ?string $concludedAt = null,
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
