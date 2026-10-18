<?php

declare(strict_types=1);

namespace Konventix\Support\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\Query;
use Konventix\Support\Models\SupportRequestMessage;

/**
 * The entries of a thread the reporter may read: **external only** (§4.2),
 * through `SupportRequestMessage::scopeVisibleToReporter()` so the account
 * page, the guest page and the account list's "last update" all apply the
 * one filter. Argument `[0]` is the list of request ids. A person reads only
 * messages of requests they own; the system actor `support:guest` reads the
 * thread of the request its signed link named; anything else reads nothing.
 *
 * @implements Query<SupportRequestMessage>
 */
final class ReporterMessagesQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $requestIds */
        $requestIds = is_array($arguments[0] ?? null) ? array_values($arguments[0]) : [];

        $query = SupportRequestMessage::query()
            ->whereIn('support_request_id', $requestIds)
            ->visibleToReporter();

        return match ($actor->type) {
            ActorType::System => $query,
            ActorType::User => $query->whereIn('support_request_id', fn ($owned) => $owned
                ->select('id')
                ->from('support_requests')
                ->where('user_id', $actor->id)),
            default => $query->whereRaw('1 = 0'),
        };
    }
}
