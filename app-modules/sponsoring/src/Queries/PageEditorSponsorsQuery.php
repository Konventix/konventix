<?php

declare(strict_types=1);

namespace Konventix\Sponsoring\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Enums\Permission as PlatformPermission;
use Konventix\Sponsoring\Models\Sponsor;

/**
 * The same sponsors as `SponsorsQuery`, for the block editors: anyone who
 * composes pages may ask the choices endpoint, not only sponsor managers.
 * Platform's capability, Sponsoring's rows — the endpoint tries
 * `SponsorsQuery` first and falls back here, so a person holding neither
 * still gets the dispatcher's refusal.
 *
 * @implements Query<Sponsor>
 */
final class PageEditorSponsorsQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return PlatformPermission::ManageStaticPages;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return app(SponsorsQuery::class)->for($actor, ...$arguments);
    }
}
