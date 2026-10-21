<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Carbon\CarbonImmutable;
use Spatie\LaravelData\Attributes\Validation\Date;
use Spatie\LaravelData\Attributes\Validation\IntegerType;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Attributes\Validation\Nullable;
use Spatie\LaravelData\Attributes\Validation\Regex;
use Spatie\LaravelData\Attributes\Validation\Required;
use Spatie\LaravelData\Attributes\Validation\StringType;
use Spatie\LaravelData\Data;

/**
 * The category form (F5a, D-COM-33) — one Data class for create and update,
 * like `SaveProductData`. Carries no brand: creation resolves it from the
 * console selection.
 *
 * `$defaultPreOrderDeadlineAt` is an ISO-8601 instant with an offset, in and
 * out (the browser resolves its `datetime-local` value);
 * `defaultPreOrderDeadlineInstant()` normalises it to UTC for the zone-less
 * column, as `RegistrationTypeData` does for a sales window.
 */
final class SaveProductCategoryData extends Data
{
    public function __construct(
        #[Required, StringType, Max(80)]
        public readonly string $name,
        #[Required, StringType, Max(80), Regex('/^[a-z0-9]+(?:-[a-z0-9]+)*$/')]
        public readonly string $slug,
        #[Required, IntegerType, Min(0), Max(65535)]
        public readonly int $position,
        #[Nullable, StringType, Max(2000)]
        public readonly ?string $description = null,
        #[Nullable, Date]
        public readonly ?string $defaultPreOrderDeadlineAt = null,
    ) {}

    public function defaultPreOrderDeadlineInstant(): ?CarbonImmutable
    {
        return $this->defaultPreOrderDeadlineAt === null || $this->defaultPreOrderDeadlineAt === ''
            ? null
            : CarbonImmutable::parse($this->defaultPreOrderDeadlineAt)->utc();
    }
}
