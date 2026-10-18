<?php

declare(strict_types=1);

namespace Konventix\Admission\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Models\Admission;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\Query;

/**
 * The signed-in person's own tickets (design §4.1, §7): every admission
 * they hold that has not been revoked, whichever registration — or none,
 * for a staff admission (D-STF-01) — produced it. **Authorization is
 * ownership and nothing else**: the filter is the rule, and somebody else's
 * ticket is simply absent (R4). It names "My tickets" in the account menu
 * and feeds the hub's "My ticket" link (addendum §3.5). An admission nobody
 * holds yet is in nobody's list — its buyer reaches it through
 * `ManagedAdmissionsQuery`.
 *
 * @implements Query<Admission>
 */
final class HeldAdmissionsQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        if ($actor->type !== ActorType::User) {
            return Admission::query()->whereRaw('1 = 0');
        }

        return Admission::query()
            ->where('holder_user_id', $actor->id)
            ->where('state', '!=', AdmissionState::Revoked);
    }
}
