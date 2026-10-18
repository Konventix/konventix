<?php

declare(strict_types=1);

namespace Konventix\Support\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Support\Enums\Permission;
use Konventix\Support\Models\SupportRequest;
use Konventix\Support\Scope\VisibleRequests;

/**
 * The inbox: the support requests the actor may see ({@see VisibleRequests}),
 * with the inbox's filters applied. The nav badge and the dashboard's
 * attention card read the unfiltered form through the same class, so queue,
 * badge and tile cannot disagree about what a person may see.
 *
 * Argument `[0]` is the filter map the controller resolved from the request
 * (`state`, `category`, `brand`, `assignee`, `known_issue`; absent or null =
 * no filter), argument `[1]` the search term. `state` is `open` (received,
 * seen, in progress), a state value, or null for all; `brand` is a brand
 * ULID or `console`; `assignee` is `me`, `none` or an account ULID. The
 * reporter's address is deliberately not searchable: finding people by
 * address is not triage, and `view-reporter-contact` exists to make every
 * such look-up a recorded one.
 *
 * @implements Query<SupportRequest>
 */
final class SupportRequestsQuery implements Query
{
    /** The inbox's default view: everything somebody still owes an answer. */
    public const string OPEN = 'open';

    /** The brand filter's value for a report filed on the console itself. */
    public const string CONSOLE = 'console';

    public static function capability(): BackedEnum
    {
        return Permission::ViewRequests;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var array<string, string|null> $filters */
        $filters = is_array($arguments[0] ?? null) ? $arguments[0] : [];
        $search = is_string($arguments[1] ?? null) && $arguments[1] !== '' ? $arguments[1] : null;

        $state = $filters['state'] ?? null;
        $brand = $filters['brand'] ?? null;
        $assignee = $filters['assignee'] ?? null;
        $category = $filters['category'] ?? null;
        $knownIssue = $filters['known_issue'] ?? null;

        return VisibleRequests::narrow(SupportRequest::query(), $actor)
            ->when($state === self::OPEN, fn (Builder $query) => $query->open())
            ->when(
                $state !== null && $state !== self::OPEN,
                fn (Builder $query) => $query->where('state', $state),
            )
            // The column is a JSON list of backed values, so containment is
            // the question — `whereJsonContains` is what Postgres's `@>`
            // answers, and the five cases are a closed set the controller
            // already validated against.
            ->when(
                $category !== null,
                fn (Builder $query) => $query->whereJsonContains('categories', $category),
            )
            ->when(
                $brand === self::CONSOLE,
                fn (Builder $query) => $query->whereNull('filed_on_brand_id'),
            )
            ->when(
                $brand !== null && $brand !== self::CONSOLE,
                fn (Builder $query) => $query->where(fn (Builder $nested) => $nested
                    ->where('filed_on_brand_id', $brand)
                    // A brand user's own console report belongs to no brand
                    // and would never match their brand otherwise.
                    ->when(! app(ConsoleScope::class)->allBrandsAllowed(), fn (Builder $own) => VisibleRequests::orOwnConsoleReport($own, $actor))),
            )
            ->when($assignee === 'me', fn (Builder $query) => $query->where('assigned_to_user_id', $actor->id))
            ->when($assignee === 'none', fn (Builder $query) => $query->whereNull('assigned_to_user_id'))
            ->when(
                $assignee !== null && $assignee !== 'me' && $assignee !== 'none',
                fn (Builder $query) => $query->where('assigned_to_user_id', $assignee),
            )
            ->when(
                $knownIssue !== null,
                fn (Builder $query) => $query->where('is_known_issue', $knownIssue === 'yes'),
            )
            ->when($search !== null, function (Builder $query) use ($search): void {
                $term = '%'.$search.'%';

                // The reference is the last eight characters of the key, so
                // the id is what a reference search matches.
                $query->where(fn (Builder $nested) => $nested
                    ->where('id', 'ilike', $term)
                    ->orWhere('message', 'ilike', $term)
                    ->orWhere('external_reference', 'ilike', $term));
            });
    }
}
