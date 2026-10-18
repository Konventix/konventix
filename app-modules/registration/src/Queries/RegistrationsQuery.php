<?php

declare(strict_types=1);

namespace Konventix\Registration\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Models\Scopes\BrandScope;
use Konventix\Registration\Concerns\FiltersConsoleRegistrations;
use Konventix\Registration\Concerns\NarrowsToConsoleScope;
use Konventix\Registration\Enums\Permission;
use Konventix\Registration\Models\Registration;

/**
 * The console's registrations (ADR-0015 "Reads", addendum §2.3): the list,
 * the detail row, and the finder every console write on a registration goes
 * through — decide, reduce, bulk approve (behaviour change §5 #3). The
 * navigation entry "Registrations" names this Query.
 *
 * Arguments: `[0]` the brand ULIDs to read (the controller passes the brand
 * filter or the whole console reach), narrowed again to the resolved console
 * scope because a Query is a read's only line of defence; `[1]` the declared
 * filters (`event`, `status`, `condition`); `[2]` the search term.
 *
 * The type rides along, escaped per relation: the detail page names it, and
 * `ApproveRegistration` / `ReduceRegistrationQuantity` read it through
 * `LoadsRegistrationType`, which takes a loaded relation.
 *
 * @implements Query<Registration>
 */
final class RegistrationsQuery implements Query
{
    use FiltersConsoleRegistrations;
    use NarrowsToConsoleScope;

    public static function capability(): BackedEnum
    {
        return Permission::ViewRegistrations;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $this->withinScope($actor, $arguments[0] ?? []);
        /** @var array<string, string|null> $filters */
        $filters = $arguments[1] ?? [];
        $search = $arguments[2] ?? null;

        return $this->consoleRegistrations($brandIds, $filters, is_string($search) ? $search : null)
            ->with(['registrationType' => fn ($query) => $query->withoutGlobalScope(BrandScope::class)]);
    }
}
