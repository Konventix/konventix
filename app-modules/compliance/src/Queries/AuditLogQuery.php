<?php

declare(strict_types=1);

namespace Konventix\Compliance\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Compliance\Enums\Permission;
use Konventix\Compliance\Models\AuditLogEntry;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * The audit trail (operator-only capability). Arguments: `?string $brandId`,
 * `?string $search` (action, subject, actor ids), `list<string> $personIds`
 * (directory matches: as actor, on-behalf-of or subject), `?string $action`.
 *
 * @implements Query<AuditLogEntry>
 */
final class AuditLogQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ViewAuditLog;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $brandId = $arguments[0] ?? null;
        $search = $arguments[1] ?? null;
        /** @var list<string> $personIds */
        $personIds = $arguments[2] ?? [];
        $action = $arguments[3] ?? null;

        return AuditLogEntry::query()
            ->when(is_string($brandId), fn (Builder $query) => $query->where('brand_id', $brandId))
            ->when(is_string($search) && $search !== '', function (Builder $query) use ($search, $personIds): void {
                $term = '%'.$search.'%';

                $query->where(function (Builder $inner) use ($term, $personIds): void {
                    $inner->where('action', 'ilike', $term)
                        ->orWhere('subject_id', 'ilike', $term)
                        ->orWhere('actor_user_id', 'ilike', $term)
                        ->orWhere('actor_id', 'ilike', $term)
                        ->when($personIds !== [], fn (Builder $people) => $people
                            ->orWhereIn('actor_user_id', $personIds)
                            ->orWhereIn('on_behalf_of_user_id', $personIds)
                            ->orWhereIn('subject_id', $personIds));
                });
            })
            ->when(is_string($action) && $action !== '', fn (Builder $query) => $query->where('action', $action));
    }
}
