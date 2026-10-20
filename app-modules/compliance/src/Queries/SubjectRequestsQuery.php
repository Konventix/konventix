<?php

declare(strict_types=1);

namespace Konventix\Compliance\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Compliance\Enums\Permission;
use Konventix\Compliance\Models\DataSubjectRequest;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * The data-subject request queue and its finder (operator-only capability).
 * Arguments: `?string $brandId` (the brand it was filed on), `?string $state`,
 * `?string $type`, `?string $search`, `list<string> $personIds` (the
 * directory's matches for the search, so a name finds its requests). The
 * search group is wrapped so its OR does not swallow the state/type filters.
 *
 * @implements Query<DataSubjectRequest>
 */
final class SubjectRequestsQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ViewSubjectRequests;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $brandId = $arguments[0] ?? null;
        $state = $arguments[1] ?? null;
        $type = $arguments[2] ?? null;
        $search = $arguments[3] ?? null;
        /** @var list<string> $personIds */
        $personIds = $arguments[4] ?? [];

        return DataSubjectRequest::query()
            ->when(is_string($brandId), fn (Builder $query) => $query->where('filed_on_brand_id', $brandId))
            ->when(is_string($search) && $search !== '', function (Builder $query) use ($search, $personIds): void {
                $term = '%'.$search.'%';

                $query->where(function (Builder $inner) use ($term, $personIds): void {
                    $inner->where('subject_id', 'ilike', $term)
                        ->orWhere('subject_email', 'ilike', $term)
                        ->when($personIds !== [], fn (Builder $people) => $people->orWhereIn('subject_id', $personIds));
                });
            })
            ->when(is_string($state), fn (Builder $query) => $query->where('state', $state))
            ->when(is_string($type), fn (Builder $query) => $query->where('type', $type));
    }
}
