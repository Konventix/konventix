<?php

declare(strict_types=1);

namespace Konventix\Registration\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Registration\Concerns\FindsEventByApiKey;
use Konventix\Registration\Enums\Permission;
use Konventix\Registration\Models\EventSummary;

/**
 * The event a token-API read names (`GET …/events/{event}/registration-types`,
 * addendum §2.3), behind the route's capability `view-registrations`.
 * Argument `[0]`: the event key (ULID or `slug:<slug>`).
 *
 * @implements Query<EventSummary>
 */
final class ApiEventQuery implements Query
{
    use FindsEventByApiKey;

    public static function capability(): BackedEnum
    {
        return Permission::ViewRegistrations;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $key = $arguments[0] ?? '';

        return $this->eventByKey(is_string($key) ? $key : '');
    }
}
