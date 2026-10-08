<?php

declare(strict_types=1);

namespace Konventix\Commerce\Listeners;

use Konventix\Commerce\Actions\WithdrawRegistrationPayable;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Registration\Events\RegistrationCancelled;
use Konventix\Registration\Events\RegistrationRejected;

/**
 * ADR-0081 (§4.4): a cancelled or rejected registration can no longer be
 * paid, so whatever open payable it has in Commerce is withdrawn. Both
 * events carry only the registration's id; the Action looks the rows up by
 * it.
 */
final class WithdrawPayableOnRegistrationEnded
{
    public function __construct(
        private readonly ActionDispatcher $dispatcher,
    ) {}

    public function handle(RegistrationCancelled|RegistrationRejected $event): void
    {
        $this->dispatcher->as(Actor::system('commerce:registration-ended'))
            ->dispatch(WithdrawRegistrationPayable::class, $event->registrationId);
    }
}
