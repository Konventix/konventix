<?php

declare(strict_types=1);

namespace Konventix\Registration\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\Query;
use Konventix\Registration\Models\RegistrationType;

/**
 * The registration type a public form is addressed by, under the event in
 * the URL (addendum §2.3): arguments `(eventId, typeId)`. A type of another
 * event is absent, so the page answers 404. Whether a non-public type may
 * be reached is the invitation proof's question, verified after this read
 * by `Offers\InvitationReach` (R12) — that refusal stays 403, a business
 * reachability rule rather than an own-row rule.
 *
 * @implements Query<RegistrationType>
 */
final class ReachableRegistrationTypeQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return RegistrationType::query()
            ->whereKey((string) ($arguments[1] ?? ''))
            ->where('event_id', (string) ($arguments[0] ?? ''));
    }
}
