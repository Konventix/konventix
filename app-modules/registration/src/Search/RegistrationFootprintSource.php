<?php

declare(strict_types=1);

namespace Konventix\Registration\Search;

use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Users\AccountFootprintSource;
use Konventix\Registration\Queries\RegistrationsQuery;

/**
 * The registrations an account made, on the console's account page (#800),
 * read through the Registrations page's own Query (`registration.view-registrations`)
 * so the viewer's brand reach applies.
 */
final class RegistrationFootprintSource implements AccountFootprintSource
{
    public function module(): string
    {
        return 'registration';
    }

    public function key(): string
    {
        return 'registrations';
    }

    public function label(): string
    {
        return __('Registrations');
    }

    public function count(Actor $actor, string $userId, array $brandIds): ?int
    {
        $dispatcher = app(ActionDispatcher::class)->as($actor);

        if (! $dispatcher->canQuery(RegistrationsQuery::class)) {
            return null;
        }

        return $dispatcher->query(RegistrationsQuery::class, $brandIds, [], null)
            ->where('registrations.registrant_user_id', $userId)
            ->count();
    }
}
