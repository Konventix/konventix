<?php

declare(strict_types=1);

namespace Konventix\Registration\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\Query;
use Konventix\Registration\Models\WaitlistEntry;

/**
 * The waitlist entry a signed offer link names, if it is the reader's own
 * (addendum §2.3). The signature proves the link, not the person: the
 * builder holds only the actor's entry, so a forwarded link answers 404
 * (R4, §5 #1). Whether the offer is still open is the controller's 410,
 * a business answer, not this read's.
 *
 * @implements Query<WaitlistEntry>
 */
final class MyWaitlistOfferQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        if ($actor->type !== ActorType::User) {
            return WaitlistEntry::query()->whereKey([]);
        }

        return WaitlistEntry::query()
            ->where('registrant_user_id', $actor->id)
            ->whereKey((string) ($arguments[0] ?? ''));
    }
}
