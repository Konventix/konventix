<?php

declare(strict_types=1);

namespace Konventix\Competition\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\EventSummary;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\Query;

/**
 * The competitions the public tournament pages show, and every participant
 * write by id may touch (design §4, §10; ADR-0015 step 4, R27): not a draft,
 * and of an event that is public (`EventSummary::publiclyVisible()`). Behind
 * `platform.authenticated` (spec D2): a visitor reads as the named
 * `competition:public` system actor, a signed-in person as themselves; the
 * answer is the same for both. The ambient `BrandScope` is left on: another
 * brand's competition is simply not there.
 *
 * @implements Query<Competition>
 */
final class PublicCompetitionsQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return Competition::query()
            ->where('status', '!=', CompetitionStatus::Draft->value)
            ->whereIn('event_id', EventSummary::query()->publiclyVisible()->select('event_id'));
    }
}
