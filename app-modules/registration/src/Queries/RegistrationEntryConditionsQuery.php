<?php

declare(strict_types=1);

namespace Konventix\Registration\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Models\Scopes\BrandScope;
use Konventix\Registration\Concerns\NarrowsToConsoleScope;
use Konventix\Registration\Enums\Permission;
use Konventix\Registration\Models\EntryCondition;
use Konventix\Registration\Models\Registration;

/**
 * The entry conditions one registration can be judged on (spec §9.1,
 * addendum §2.3): every condition of the registration's brand, with
 *
 * - `demand_position` — the position the registration's type demands it at,
 *   null when the type does not (any more) demand it (D-REG-19), and
 * - `assertions` — that registration's own declaration of it, if any,
 *   escaped per relation (ADR-0029).
 *
 * The detail page shows the declared ones and the demanded-but-undeclared
 * ones; the decide endpoint finds its condition here, which is the set the
 * old finder allowed (any condition of the registration's brand — a waive of
 * a condition the type has since dropped stays possible). Argument `[0]`:
 * the registration, found through `RegistrationsQuery` first.
 *
 * @implements Query<EntryCondition>
 */
final class RegistrationEntryConditionsQuery implements Query
{
    use NarrowsToConsoleScope;

    public static function capability(): BackedEnum
    {
        return Permission::ViewRegistrations;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $registration = $arguments[0] ?? null;

        if (! $registration instanceof Registration) {
            throw new InvalidArgumentException(self::class.' reads the conditions of one registration: pass it as the first argument.');
        }

        $conditions = (new EntryCondition)->getTable();

        return EntryCondition::withoutBrandScope()
            ->select("{$conditions}.*")
            ->addSelect(['demand_position' => DB::table('registration_type_entry_condition')
                ->select('position')
                ->whereColumn('registration_type_entry_condition.entry_condition_id', "{$conditions}.id")
                ->where('registration_type_entry_condition.registration_type_id', $registration->registration_type_id)
                ->limit(1)])
            ->whereIn("{$conditions}.brand_id", $this->withinScope($actor, [(string) $registration->brand_id]))
            ->with(['assertions' => fn ($query) => $query
                ->withoutGlobalScope(BrandScope::class)
                ->where('registration_id', $registration->getKey())])
            ->orderByRaw('demand_position asc nulls last')
            ->orderBy("{$conditions}.name")
            ->orderBy("{$conditions}.id");
    }
}
