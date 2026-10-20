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
 * Of the versions a consent form names (argument 2), the ones a person may
 * agree to on the brand the request resolved (argument 1): published,
 * effective, and of a policy that brand reads (its own, or the operator's
 * it inherits). No brand, no versions — what `ConsentController` read before.
 *
 * @implements Query<PolicyVersion>
 */
final class GrantableVersionsQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $brandId = $arguments[0] ?? null;
        /** @var list<string> $versionIds */
        $versionIds = $arguments[1] ?? [];
        $policyIds = is_string($brandId) ? Policy::resolvedFor($brandId)->modelKeys() : [];

        return PolicyVersion::withoutBrandScope()
            ->whereIn('id', $versionIds)
            ->whereIn('policy_id', $policyIds)
            ->where('state', PolicyVersionState::Published)
            ->where('effective_at', '<=', now());
    }
}
