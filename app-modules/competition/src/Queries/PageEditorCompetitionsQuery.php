<?php

declare(strict_types=1);

namespace Konventix\Competition\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Competition\Models\Competition;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Enums\Permission as PlatformPermission;

/**
 * The same competitions as `BrandCompetitionsQuery`, for page editors who
 * hold no Competition capability — Platform's capability, Competition's
 * rows (Sponsoring's `PageEditorSponsorsQuery` pattern).
 *
 * @implements Query<Competition>
 */
final class PageEditorCompetitionsQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return PlatformPermission::ManageStaticPages;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return app(BrandCompetitionsQuery::class)->for($actor, ...$arguments);
    }
}
