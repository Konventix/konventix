<?php

declare(strict_types=1);

namespace Konventix\Compliance\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Compliance\Enums\PolicyVersionState;
use Konventix\Compliance\Models\Policy;
use Konventix\Compliance\Models\PolicyVersion;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\Query;

/**
 * The version a policy page shows: the published, effective one, newest
 * first — `Policy::currentVersion()` as a Query, dispatched as
 * `compliance:public` (step-5 R53). One read, as before.
 *
 * @implements Query<PolicyVersion>
 */
final class PublicPolicyVersionsQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $policy = $arguments[0] ?? null;

        return PolicyVersion::withoutBrandScope()
            ->where('policy_id', $policy instanceof Policy ? $policy->getKey() : '')
            ->where('state', PolicyVersionState::Published)
            ->where('effective_at', '<=', now())
            ->orderByDesc('effective_at')
            ->orderByDesc('id');
    }
}
