<?php

declare(strict_types=1);

namespace Konventix\Registration\Search;

use Illuminate\Database\Eloquent\Builder;
use Konventix\Registration\Models\Registrant;
use Konventix\Registration\Models\Registration;

/**
 * What the console registration list searches: the organization, the billing
 * recipient and billing e-mail on the row, and the registrant's name, e-mail
 * and username from this module's read model. One definition for the list
 * (`FiltersConsoleRegistrations`) and the console search
 * (`RegistrationSearchSource`, #677, D-SRC-06), so a hit means the same in both.
 *
 * It takes ready `ILIKE` patterns: the list passes its term as typed, as it
 * always did, and the search passes `LikeTerm`-escaped ones.
 */
final class MatchesRegistrations
{
    /**
     * @param  Builder<Registration>  $query
     * @return Builder<Registration>
     */
    public static function apply(Builder $query, string $pattern, string $usernamePattern): Builder
    {
        return $query->where(function ($inner) use ($pattern, $usernamePattern): void {
            $inner->where('organization_name', 'ilike', $pattern)
                ->orWhere('billing_recipient_name', 'ilike', $pattern)
                ->orWhere('billing_email', 'ilike', $pattern)
                ->orWhereIn('registrant_user_id', Registrant::query()
                    ->where('display_name', 'ilike', $pattern)
                    ->orWhere('email', 'ilike', $pattern)
                    ->orWhere('username', 'ilike', $usernamePattern)
                    ->select('id'));
        });
    }
}
