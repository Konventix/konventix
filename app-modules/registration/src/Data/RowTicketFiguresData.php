<?php

declare(strict_types=1);

namespace Konventix\Registration\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A row ticket type's own figures in the console (#611, D-REG-28): the rows
 * sold (active registrations — one row each), the people they admit (the
 * type's admissions per row) and the seats they hold (`quota_units`), read
 * "1 row · 6 people · 10 seats". Capacity bars count the seats; the people
 * are the attendance figure. Null on every other type.
 */
#[TypeScript]
final class RowTicketFiguresData extends Data
{
    public function __construct(
        public readonly int $rows,
        public readonly int $people,
        public readonly int $seats,
    ) {}
}
