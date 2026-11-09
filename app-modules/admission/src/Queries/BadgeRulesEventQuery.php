<?php

declare(strict_types=1);

namespace Konventix\Admission\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Admission\Concerns\NarrowsToConsoleScope;
use Konventix\Admission\Enums\Permission;
use Konventix\Admission\Models\EventSummary;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * The event of the Einlass "Badges and labels" tab (#759), as
 * `EntranceSetupEventQuery` finds the event of a setup tab but behind its own
 * capability, `admission.manage-badge-rules` (D-BDG-18).
 *
 * @implements Query<EventSummary>
 */
final class BadgeRulesEventQuery implements Query
{
    use NarrowsToConsoleScope;

    public static function capability(): BackedEnum
    {
        return Permission::ManageBadgeRules;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $this->withinScope($actor, $arguments[0] ?? []);

        return EventSummary::withoutBrandScope()->whereIn('brand_id', $brandIds);
    }
}
