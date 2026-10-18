<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions;

use BackedEnum;
use Konventix\Admission\Events\ClaimLinkRevoked;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\AdmissionClaimLink;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;

/**
 * Withdraws a live claim link (#292 §4.1): the manager changed their mind,
 * or sent it to the wrong address. Idempotent on a link that is already
 * claimed, revoked or expired — nothing to withdraw, nothing to report.
 *
 * ADR-0015 step 2 (addendum §3.2): `Capability::Authenticated`, and only the
 * buyer of the link's admission may withdraw it. It is also an inner Action
 * of `RevokeUnitsForRegistration`, which calls `handle()` directly.
 */
final class RevokeClaimLink implements AuthorizesRows, AuthorizingAction
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        if ($actor->type === ActorType::System) {
            return true;
        }

        $link = $arguments[0] ?? $arguments['link'] ?? null;

        if ($actor->type !== ActorType::User || ! $link instanceof AdmissionClaimLink) {
            return false;
        }

        $buyer = Admission::withoutBrandScope()
            ->where('brand_id', $link->brand_id)
            ->whereKey($link->admission_id)
            ->value('buyer_user_id');

        return $buyer !== null && (string) $buyer === $actor->id;
    }

    public function handle(AdmissionClaimLink $link): void
    {
        if (! $link->isClaimable()) {
            return;
        }

        $link->forceFill(['revoked_at' => now()])->save();

        event(new ClaimLinkRevoked(linkId: $link->id, admissionId: $link->admission_id, brandId: $link->brand_id));
    }
}
