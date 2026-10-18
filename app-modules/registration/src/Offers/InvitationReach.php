<?php

declare(strict_types=1);

namespace Konventix\Registration\Offers;

use Konventix\Registration\Enums\RegistrationVisibility;
use Konventix\Registration\Models\InvitationToken;
use Konventix\Registration\Models\RegistrationType;

/**
 * Whether a public form may be opened for this type with this invitation
 * (Round 6 D-COM-02): a public type always, any other only with a usable
 * token. The page's reader of a proof (ADR-0015 step 2 R12): the controller
 * first finds the type through `ReachableRegistrationTypeQuery`, then asks
 * this, and answers 403 when it says no. The burn-a-use enforcement stays
 * in `SubmitRegistration` under lock.
 */
final class InvitationReach
{
    public static function allows(RegistrationType $registrationType, ?string $invitationToken): bool
    {
        if ($registrationType->visibility === RegistrationVisibility::Public) {
            return true;
        }

        if ($invitationToken === null) {
            return false;
        }

        $token = InvitationToken::query()
            ->where('registration_type_id', $registrationType->id)
            ->where('token', $invitationToken)
            ->first();

        return $token !== null && $token->isUsable();
    }
}
