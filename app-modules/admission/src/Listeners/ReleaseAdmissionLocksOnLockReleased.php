<?php

declare(strict_types=1);

namespace Konventix\Admission\Listeners;

use Konventix\Admission\Actions\ReleaseAdmissionLocks;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Events\AdmissionLockReleased;

/**
 * An origin module gives up its ticket lock (D-ADM-08, ADR-0085).
 * Registered in `AdmissionServiceProvider::registerListeners()`;
 * synchronous like the request, so the ticket is free again when `event()`
 * returns. Dispatched as `admission:unlock` (ADR-0015 step 2, §3.4).
 */
final class ReleaseAdmissionLocksOnLockReleased
{
    public function handle(AdmissionLockReleased $event): void
    {
        app(ActionDispatcher::class)->as(Actor::system('admission:unlock'))->dispatch(
            ReleaseAdmissionLocks::class,
            brandId: $event->brandId,
            originModule: $event->originModule,
            referenceId: $event->referenceId,
            admissionId: $event->admissionId,
        );
    }
}
