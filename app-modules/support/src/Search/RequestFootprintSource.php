<?php

declare(strict_types=1);

namespace Konventix\Support\Search;

use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Users\AccountFootprintSource;
use Konventix\Support\Queries\SupportRequestsQuery;

/**
 * The support requests an account filed while signed in, on the console's
 * account page (#800), read through the inbox's own Query
 * (`support.view-requests`), which narrows to what the viewer may see.
 */
final class RequestFootprintSource implements AccountFootprintSource
{
    public function module(): string
    {
        return 'support';
    }

    public function key(): string
    {
        return 'support-requests';
    }

    public function label(): string
    {
        return __('Support requests');
    }

    public function count(Actor $actor, string $userId, array $brandIds): ?int
    {
        $dispatcher = app(ActionDispatcher::class)->as($actor);

        if (! $dispatcher->canQuery(SupportRequestsQuery::class)) {
            return null;
        }

        return $dispatcher->query(SupportRequestsQuery::class, [], null)->where('support_requests.user_id', $userId)->count();
    }
}
