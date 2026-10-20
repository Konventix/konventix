<?php

declare(strict_types=1);

namespace Konventix\Platform\Data\Interactions;

use Konventix\Platform\Enums\ReportReason;
use Spatie\LaravelData\Attributes\Validation\Enum;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Nullable;
use Spatie\LaravelData\Attributes\Validation\Required;
use Spatie\LaravelData\Attributes\Validation\StringType;
use Spatie\LaravelData\Data;

/**
 * A report's reason and optional note.
 */
final class ReportInput extends Data
{
    /** The longest note a reporter may attach, in characters. */
    public const int MAX_NOTE = 500;

    public function __construct(
        #[Required, Enum(ReportReason::class)]
        public readonly ReportReason $reason,
        #[Nullable, StringType, Max(self::MAX_NOTE)]
        public readonly ?string $note = null,
    ) {}
}
