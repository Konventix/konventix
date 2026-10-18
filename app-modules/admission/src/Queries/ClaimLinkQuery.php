<?php

declare(strict_types=1);

namespace Konventix\Admission\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Admission\Models\AdmissionClaimLink;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\Query;

/**
 * A claim link's landing page (ADR-0032, #292 §4.5). **Not an own-row
 * read, on purpose**: the person opening it holds nothing yet — the
 * signed URL (`signed` middleware) is their proof — so any signed-in
 * person reads the link they name. A dead or unknown link answers 410 in
 * the controller, never 404: one answer for every failure, so a forwarded
 * link tells nobody anything about the other people on the booking.
 *
 * @implements Query<AdmissionClaimLink>
 */
final class ClaimLinkQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        if ($actor->type !== ActorType::User) {
            return AdmissionClaimLink::query()->whereRaw('1 = 0');
        }

        return AdmissionClaimLink::query();
    }
}
