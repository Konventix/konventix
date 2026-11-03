<?php

declare(strict_types=1);

namespace Konventix\Registration\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Models\Scopes\BrandScope;
use Konventix\Registration\Models\Registrant;
use Konventix\Registration\Models\Registration;

/**
 * The console registration list's filters (P3, `HasDataTableQuery`), shared
 * by the list's Query and the export's Query so a filter means the same in
 * both — what the controller's single `filteredQuery()` used to guarantee.
 * The brand narrowing is the caller's list of brand ULIDs, already cut to the
 * console scope. Escapes `BrandScope` (ADR-0029), per relation too
 * (.ai/rules/app-modules-src.md).
 */
trait FiltersConsoleRegistrations
{
    /**
     * @param  list<string>  $brandIds
     * @param  array<string, string|null>  $filters  `event`, `status`, `condition`, `checkout`; a missing key is no filter
     * @return Builder<Registration>
     */
    private function consoleRegistrations(array $brandIds, array $filters, ?string $search): Builder
    {
        $event = $filters['event'] ?? null;
        $status = $filters['status'] ?? null;
        $condition = $filters['condition'] ?? null;
        $checkout = $filters['checkout'] ?? null;
        $search = $search === null ? '' : trim($search);

        return Registration::withoutBrandScope()
            ->whereIn('registrations.brand_id', $brandIds)
            // D-CHK-05: a checkout the buyer walked away from was never a
            // registration worth listing, so it is out unless asked for —
            // and then it is *all* that shows.
            ->when(
                $checkout === 'abandoned',
                fn ($query) => $query->abandonedCheckout(),
                fn ($query) => $query->withoutAbandonedCheckout(),
            )
            ->when($event !== null, fn ($query) => $query->where('event_id', $event))
            ->when($status !== null, fn ($query) => $query->where('status', $status))
            // The declaration's state, not the registration's: a row matches
            // when *any* of its assertions is in that state. `none` is the
            // other half of the worklist — the registrations that declared
            // nothing at all.
            ->when($condition === 'none', fn ($query) => $query->whereDoesntHave(
                'entryConditionAssertions',
                fn ($inner) => $inner->withoutGlobalScope(BrandScope::class),
            ))
            ->when(
                $condition !== null && $condition !== 'none',
                fn ($query) => $query->whereHas(
                    'entryConditionAssertions',
                    fn ($inner) => $inner->withoutGlobalScope(BrandScope::class)->where('state', $condition),
                ),
            )
            ->when($search !== '', function ($query) use ($search): void {
                $term = '%'.$search.'%';
                $usernameTerm = '%'.ltrim($search, '@').'%';

                $query->where(function ($inner) use ($term, $usernameTerm): void {
                    $inner->where('organization_name', 'ilike', $term)
                        ->orWhere('billing_recipient_name', 'ilike', $term)
                        ->orWhere('billing_email', 'ilike', $term)
                        ->orWhereIn('registrant_user_id', Registrant::query()
                            ->where('display_name', 'ilike', $term)
                            ->orWhere('email', 'ilike', $term)
                            ->orWhere('username', 'ilike', $usernameTerm)
                            ->select('id'));
                });
            });
    }
}
