<?php

declare(strict_types=1);

namespace Konventix\Platform\Enums;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * How this operator writes a calendar date (#242).
 *
 * The value is the pattern as an operator reads it on the settings page, not
 * a PHP format string: the same three values are handed to the browser as a
 * shared prop, where `resources/js/lib/datetime.ts` builds the same three
 * dates out of `Intl` parts. One vocabulary on both sides means the console
 * and the invoice cannot drift apart, which is the whole complaint behind
 * the issue.
 *
 * `Automatic` (ADR-0088, D-PLT-19) is the one value that is not a pattern: the
 * digits follow the reader's language — `08.09.2026` in German, `09/08/2026`
 * in English — in the browser through `Intl` and on the server through
 * Carbon's locale-aware `L`. New operators start on it; an operator that
 * already chose a pattern keeps it.
 */
#[TypeScript]
enum DateFormat: string
{
    case DayMonthYear = 'DD.MM.YYYY';
    case MonthDayYear = 'MM/DD/YYYY';
    case YearMonthDay = 'YYYY-MM-DD';
    case Automatic = 'automatic';

    /**
     * The same pattern as `date()` understands it; null for `Automatic`,
     * whose pattern is the recipient's language's and is read off Carbon at
     * the moment of writing (`Operators\OperatorDateTimeFormat`).
     */
    public function phpFormat(): ?string
    {
        return match ($this) {
            self::DayMonthYear => 'd.m.Y',
            self::MonthDayYear => 'm/d/Y',
            self::YearMonthDay => 'Y-m-d',
            self::Automatic => null,
        };
    }
}
