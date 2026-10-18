<?php

declare(strict_types=1);

namespace Konventix\Admission\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\AdmissionClaimLink;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\Query;

/**
 * The invitation a buyer may withdraw (#292 §4.3): the unclaimed,
 * unrevoked link of one of their admissions. Narrowed to admissions the
 * actor bought here as well, so the read never relies on the caller having
 * checked the admission first.
 *
 * @implements Query<AdmissionClaimLink>
 */
final class LiveClaimLinkQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    /**
     * @param  mixed  ...$arguments  `string $admissionId`
     */
    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $admissionId = (string) ($arguments[0] ?? $arguments['admissionId'] ?? '');

        if ($actor->type !== ActorType::User || $admissionId === '') {
            return AdmissionClaimLink::query()->whereRaw('1 = 0');
        }

        return AdmissionClaimLink::query()
            ->where('admission_id', $admissionId)
            ->whereNull('claimed_at')
            ->whereNull('revoked_at')
            ->whereIn('admission_id', Admission::query()->select('id')->where('buyer_user_id', $actor->id));
    }
}
