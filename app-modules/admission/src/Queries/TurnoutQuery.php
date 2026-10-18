<?php

declare(strict_types=1);

namespace Konventix\Admission\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Admission\Concerns\NarrowsToConsoleScope;
use Konventix\Admission\Enums\Permission;
use Konventix\Admission\Models\Admission;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * The admissions behind the dashboard's turnout card (#515, step-2 addendum
 * §4), for the brands in argument `[0]` — never beyond the console scope,
 * whatever a caller passes. `Dashboard\TurnoutPerEvent` narrows the builder
 * to one ended event and hands it to `Stats\EventAdmissionStats`, the reader
 * the event desk's stats card uses. Whoever may view admissions may read
 * the turnout.
 *
 * Escapes `BrandScope`: the admin host resolves no brand (ADR-0029).
 *
 * @implements Query<Admission>
 */
final class TurnoutQuery implements Query
{
    use NarrowsToConsoleScope;

    public static function capability(): BackedEnum
    {
        return Permission::ViewAdmissions;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $arguments[0] ?? [];

        return Admission::withoutBrandScope()
            ->whereIn('brand_id', $this->withinScope($actor, $brandIds));
    }
}
