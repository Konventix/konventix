<?php

declare(strict_types=1);

namespace Konventix\Registration\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\Query;
use Konventix\Registration\Models\EventSummary;

/**
 * "Who is coming" (ADR-0064), the public read (addendum §2.3, R1): the
 * events of this brand whose attendee list is switched on. Dispatched as
 * `Actor::system('registration:public')` by the attendees page and the
 * `event.landing` card alike — the answer is the same for every viewer, and
 * the viewer's sign-in only decides, afterwards, whether a `members` list
 * shows names. The caller narrows to its event (`slug` and
 * `visibleOnLanding()` on the page, `event_id` in the card); the names and
 * the count behind the found row are `Attendees\PublicAttendees`'.
 *
 * @implements Query<EventSummary>
 */
final class PublicAttendeesQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return EventSummary::query()->where('attendee_list_visibility', '!=', EventSummary::ATTENDEE_LIST_OFF);
    }
}
