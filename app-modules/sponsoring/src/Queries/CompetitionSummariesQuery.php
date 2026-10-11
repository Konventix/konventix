<?php

declare(strict_types=1);

namespace Konventix\Sponsoring\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Sponsoring\Enums\Permission;
use Konventix\Sponsoring\Models\CompetitionSummary;

/**
 * The competitions an organizer may choose sponsors for: Sponsoring's own
 * read model of Competition, narrowed to the brands of the console scope
 * (argument `[0]`, `ConsoleScope::brandIds()`). Escapes `BrandScope`
 * (ADR-0029). Same capability as Event › Sponsors (D-CSP-06).
 *
 * @implements Query<CompetitionSummary>
 */
final class CompetitionSummariesQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::SelectEventSponsors;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $arguments[0] ?? [];

        return CompetitionSummary::withoutBrandScope()->whereIn('brand_id', $brandIds);
    }
}
