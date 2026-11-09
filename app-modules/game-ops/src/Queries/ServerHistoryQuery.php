<?php

declare(strict_types=1);

namespace Konventix\GameOps\Queries;

use BackedEnum;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Konventix\GameOps\Enums\Permission;
use Konventix\GameOps\Models\ServerSample;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * The status samples of one server in a time range (#760, D-GOP-24), oldest
 * first. Arguments: `[0]` the brands the console user may see with GameOps on
 * (the row authorization, ADR-0015 "Reads"; an empty list reads nothing),
 * `[1]` the target type (`static` or `deployment`), `[2]` the target id,
 * `[3]` and `[4]` the range as `CarbonImmutable`. Behind `manage-servers`,
 * like the catalogue the history belongs to. The samples carry counts only.
 *
 * @implements Query<ServerSample>
 */
final class ServerHistoryQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ManageServers;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $arguments[0] ?? [];
        $type = (string) ($arguments[1] ?? '');
        $id = (string) ($arguments[2] ?? '');
        /** @var CarbonImmutable $from */
        $from = $arguments[3];
        /** @var CarbonImmutable $to */
        $to = $arguments[4];

        return ServerSample::query()
            ->whereIn('brand_id', $brandIds)
            ->where('target_type', $type)
            ->where('target_id', $id)
            ->where('minute', '>=', $from)
            ->where('minute', '<=', $to)
            ->orderBy('minute');
    }
}
