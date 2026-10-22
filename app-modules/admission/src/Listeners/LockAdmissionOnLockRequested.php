<?php

declare(strict_types=1);

namespace Konventix\Admission\Listeners;

use Konventix\Admission\Actions\LockAdmission;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Events\AdmissionLockRequested;

/**
 * Another module asks for a ticket lock (D-ADM-08, ADR-0085). Registered in
 * `AdmissionServiceProvider::registerListeners()`.
 *
 * **Synchronous on purpose**: the origin dispatches after its own commit,
 * and the lock must exist the moment `event()` returns — a queued lock
 * would leave a window in which the ticket could still be handed on behind
 * the entry it backs. A request that cannot be honoured is answered with
 * `AdmissionUnlocked` (`refused`), never with an exception.
 *
 * Dispatched as `admission:lock` (ADR-0015 step 2, §3.4); the dispatcher is
 * resolved here, not injected (`.ai/rules/listeners.md`).
 */
final class LockAdmissionOnLockRequested
{
    public function handle(AdmissionLockRequested $event): void
    {
        app(ActionDispatcher::class)->as(Actor::system('admission:lock'))->dispatch(
            LockAdmission::class,
            admissionId: $event->admissionId,
            brandId: $event->brandId,
            eventId: $event->eventId,
            holderUserId: $event->holderUserId,
            originModule: $event->originModule,
            reason: $event->reason,
            referenceId: $event->referenceId,
            label: $event->label,
        );
    }
}
