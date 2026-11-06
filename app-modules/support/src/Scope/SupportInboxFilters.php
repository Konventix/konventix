<?php

declare(strict_types=1);

namespace Konventix\Support\Scope;

use Illuminate\Support\Str;
use Konventix\Support\Enums\SupportRequestState;
use Konventix\Support\Queries\SupportRequestsQuery;

/**
 * How the inbox's raw `state` and `assignee` inputs become the filter values
 * {@see SupportRequestsQuery} understands, stated once for the console page
 * and the token API (#683) so the two cannot disagree about a default.
 */
final class SupportInboxFilters
{
    /**
     * Absent → the open pile; the literal `all` (or empty) → no state filter
     * at all; anything else → that state, or the open pile when it is not one.
     */
    public static function state(bool $present, string $value): ?string
    {
        if (! $present) {
            return SupportRequestsQuery::OPEN;
        }

        if ($value === '' || $value === 'all') {
            return null;
        }

        return in_array($value, [SupportRequestsQuery::OPEN, ...SupportRequestState::values()], true)
            ? $value
            : SupportRequestsQuery::OPEN;
    }

    /** `me`, `none` or an account id; anything else is no filter. */
    public static function assignee(string $value): ?string
    {
        return in_array($value, ['me', 'none'], true) || Str::isUlid($value) ? $value : null;
    }
}
