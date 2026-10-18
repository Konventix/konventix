<?php

declare(strict_types=1);

namespace Konventix\Registration\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Registration\Concerns\FiltersConsoleRegistrations;
use Konventix\Registration\Concerns\NarrowsToConsoleScope;
use Konventix\Registration\Enums\Permission;
use Konventix\Registration\Models\Registration;

/**
 * The rows of the CSV export (addendum §2.3, R9): the list's filters behind
 * `registration.export-registrations` — not the list's capability, because
 * the export route never demanded `view-registrations` and a role that may
 * export without viewing keeps exporting. Same arguments as
 * `RegistrationsQuery`; the controller streams it in chunks after
 * `ExportRegistrations` has recorded the audit row.
 *
 * @implements Query<Registration>
 */
final class RegistrationExportQuery implements Query
{
    use FiltersConsoleRegistrations;
    use NarrowsToConsoleScope;

    public static function capability(): BackedEnum
    {
        return Permission::ExportRegistrations;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $this->withinScope($actor, $arguments[0] ?? []);
        /** @var array<string, string|null> $filters */
        $filters = $arguments[1] ?? [];
        $search = $arguments[2] ?? null;

        return $this->consoleRegistrations($brandIds, $filters, is_string($search) ? $search : null);
    }
}
