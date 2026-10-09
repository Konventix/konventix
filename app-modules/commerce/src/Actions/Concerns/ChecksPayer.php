<?php

declare(strict_types=1);

namespace Konventix\Commerce\Actions\Concerns;

use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;

/**
 * The buyer row half of ADR-0015 for Commerce (spec §2, Part D2): a buyer
 * Action declares `Capability::Authenticated`, and this rule is the real
 * one — the signed-in person must be the row's payer, the check
 * `CheckoutController::abortUnlessPayer()` and the cart finders made before
 * (#185: the ULID addresses, it does not authorize). A system actor passes
 * (sweeps and listeners act for the buyer); an API token never does.
 */
trait ChecksPayer
{
    private function mayActAsPayer(Actor $actor, ?string $payerUserId): bool
    {
        if ($actor->type === ActorType::System) {
            return true;
        }

        return $actor->type === ActorType::User
            && $payerUserId !== null
            && $payerUserId !== ''
            && $actor->id === $payerUserId;
    }
}
