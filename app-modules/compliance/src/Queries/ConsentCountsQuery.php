<?php

declare(strict_types=1);

namespace Konventix\Compliance\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Compliance\Enums\Permission;
use Konventix\Compliance\Models\Consent;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * The live consents of the ambient brand, counted per version and capture
 * context (the consent summary endpoint). Brand scope is `Consent`'s own.
 *
 * @implements Query<Consent>
 */
final class ConsentCountsQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ViewConsents;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return Consent::query()
            ->whereNull('withdrawn_at')
            ->select('policy_version_id', 'capture_context')
            ->selectRaw('count(*) as total')
            ->groupBy('policy_version_id', 'capture_context')
            ->orderBy('policy_version_id')
            ->orderBy('capture_context');
    }
}
