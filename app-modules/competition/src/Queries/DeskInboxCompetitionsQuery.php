<?php

declare(strict_types=1);

namespace Konventix\Competition\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Competition\Concerns\NarrowsToConsoleScope;
use Konventix\Competition\Desk\DeskPowers;
use Konventix\Competition\Models\Competition;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\Query;

/**
 * The competitions whose chat inbox the actor may open (spec A7.2; ADR-0015
 * step 4, R25, R26): the desk (`competition.record-results`) and the
 * community moderators (`community.moderate-community`, who need no
 * Competition capability at all). One Query cannot declare two
 * capabilities, so it declares `platform.authenticated` and reads rows only
 * for an actor whose `DeskPowers` open the inbox — everybody else reads
 * nothing. Argument `[0]` brand ULIDs, narrowed to the console scope.
 *
 * @implements Query<Competition>
 */
final class DeskInboxCompetitionsQuery implements Query
{
    use NarrowsToConsoleScope;

    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $mayOpen = $actor->type === ActorType::System || DeskPowers::of($actor)->opensChatInbox();

        return Competition::withoutBrandScope()
            ->whereIn('brand_id', $mayOpen ? $this->withinScope($actor, $this->brandIdsArgument($arguments)) : []);
    }
}
