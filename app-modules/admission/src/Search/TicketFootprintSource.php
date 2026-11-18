<?php

declare(strict_types=1);

namespace Konventix\Admission\Search;

use Konventix\Admission\Queries\AttendeeSearchQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Users\AccountFootprintSource;

/**
 * The tickets an account holds, on the console's account page (#800), read
 * through the cross-event attendee search's Query (`admission.check-in-attendees`).
 */
final class TicketFootprintSource implements AccountFootprintSource
{
    public function module(): string
    {
        return 'admission';
    }

    public function key(): string
    {
        return 'tickets';
    }

    public function label(): string
    {
        return __('Tickets');
    }

    public function count(Actor $actor, string $userId, array $brandIds): ?int
    {
        $dispatcher = app(ActionDispatcher::class)->as($actor);

        if (! $dispatcher->canQuery(AttendeeSearchQuery::class)) {
            return null;
        }

        return $dispatcher->query(AttendeeSearchQuery::class, $brandIds, '')
            ->where('admissions.holder_user_id', $userId)
            ->toBase()
            ->count();
    }
}
