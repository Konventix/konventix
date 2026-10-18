<?php

declare(strict_types=1);

namespace Konventix\Registration\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Enums\Permission;
use Konventix\Registration\Concerns\FindsEventByApiKey;
use Konventix\Registration\Models\EventSummary;

/**
 * The event a type import names (`POST …/imports/events/{event}/registration-types`,
 * addendum §2.3), behind the import route's own capability
 * `platform.import-data` — not `view-registrations`, so a token that may
 * import without listing keeps importing. Argument `[0]`: the event key.
 *
 * @implements Query<EventSummary>
 */
final class ApiImportEventQuery implements Query
{
    use FindsEventByApiKey;

    public static function capability(): BackedEnum
    {
        return Permission::ImportData;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $key = $arguments[0] ?? '';

        return $this->eventByKey(is_string($key) ? $key : '');
    }
}
