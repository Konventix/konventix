<?php

declare(strict_types=1);

namespace Konventix\Registration\Search;

use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Search\LikeTerm;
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

    /**
     * The same columns for a plain term (the console search): `LikeTerm`
     * escapes it, matches without regard to accents and, in the fuzzy pass,
     * also finds similar names (not addresses).
     *
     * @param  Builder<Registration>  $query
     * @return Builder<Registration>
     */
    public static function forTerm(Builder $query, string $term): Builder
    {
        $username = ltrim($term, '@');

        return $query->where(function ($inner) use ($term, $username): void {
            LikeTerm::addMatches($inner, $term, ['organization_name', 'billing_recipient_name', 'billing_email']);

            $inner->orWhereIn('registrant_user_id', Registrant::query()
                ->where(function ($person) use ($term, $username): void {
                    LikeTerm::addMatches($person, $term, ['display_name', 'email']);

                    // "@@" is no username: an empty pattern (`%%`) would match every registrant that has one.
                    if ($username !== '') {
                        LikeTerm::addMatches($person, $username, ['username']);
                    }
                })
                ->select('id'));
        });
    }

    /** The columns `forTerm()` ranks by; the registrant's name sits behind a subquery and is left out. */
    public const array RANKED = ['organization_name', 'billing_recipient_name', 'billing_email'];
}
