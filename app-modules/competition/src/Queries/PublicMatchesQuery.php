<?php

declare(strict_types=1);

namespace Konventix\Competition\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\Query;

/**
 * The matches of the competitions the public pages show (ADR-0015 step 4,
 * R27): the match page and every participant match write find their match
 * here, pinned to the competition the route names. Narrowed to
 * `PublicCompetitionsQuery`'s competitions itself, because a Query is the
 * only line of defence of a read.
 *
 * @implements Query<CompetitionMatch>
 */
final class PublicMatchesQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return CompetitionMatch::query()->whereIn('competition_id', app(PublicCompetitionsQuery::class)->for($actor)->select('id'));
    }
}
