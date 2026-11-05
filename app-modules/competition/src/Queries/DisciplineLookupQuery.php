<?php

declare(strict_types=1);

namespace Konventix\Competition\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Competition\Enums\Permission;
use Konventix\Competition\Models\Discipline;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * The discipline list for someone who plans competitions but does not manage
 * disciplines (#666): `competition.manage-competitions` is enough to look up
 * the discipline id a new competition needs. The same rows as
 * `DisciplinesAdminQuery` (console scope, search over the name), so the API
 * listing answers alike; a `Query` declares one capability, so the second
 * reader is its own class and `DisciplineApiController::index` picks by what
 * the caller holds. Writes and the console's pages stay behind
 * `manage-disciplines`.
 *
 * @implements Query<Discipline>
 */
final class DisciplineLookupQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ManageCompetitions;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return app(DisciplinesAdminQuery::class)->for($actor, ...$arguments);
    }
}
