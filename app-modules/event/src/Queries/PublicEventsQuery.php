<?php

declare(strict_types=1);

namespace Konventix\Event\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Event\Models\Event;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\Query;

/**
 * The brand's public events (addendum §3.2): what the public list
 * enumerates, and what the legacy-slug redirect looks a slug up in. Behind
 * `platform.authenticated` (spec D2): a visitor reads as the named
 * `event:public` system actor, a signed-in person as themselves; the answer
 * is the same for both. The ambient `BrandScope` is deliberately left on:
 * this runs on the brand's own host (ADR-0010).
 *
 * Argument `[0]` `bool $routable` (default `false`): `false` is
 * `listedPublicly()`, may this be enumerated; `true` is `visibleOnLanding()`,
 * may this link resolve, which differs for an unlisted event (reachable by
 * its link, never listed) and which the legacy-slug redirect needs.
 *
 * @implements Query<Event>
 */
final class PublicEventsQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $routable = (bool) ($arguments[0] ?? false);

        return Event::query()
            ->with('venues')
            ->orderBy('starts_at')
            ->when($routable, fn (Builder $query) => $query->visibleOnLanding(), fn (Builder $query) => $query->listedPublicly());
    }
}
