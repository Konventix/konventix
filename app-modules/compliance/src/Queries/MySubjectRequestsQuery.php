<?php

declare(strict_types=1);

namespace Konventix\Compliance\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Compliance\Models\DataSubjectRequest;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\Query;

/**
 * The signed-in person's data-subject requests: the privacy page's list, the
 * 'already open' check and the archive download's finder, so a stranger's
 * request answers 404. `DataSubjectRequest` is not brand-scoped; the list
 * stays operator-wide.
 *
 * @implements Query<DataSubjectRequest>
 */
final class MySubjectRequestsQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return DataSubjectRequest::query()->where('subject_id', $actor->id);
    }
}
