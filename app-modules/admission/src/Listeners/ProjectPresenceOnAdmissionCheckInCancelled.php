<?php

declare(strict_types=1);

namespace Konventix\Admission\Listeners;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Konventix\Admission\Events\AdmissionCheckInCancelled;
use Konventix\Admission\Projections\ProjectEventPresence;

/**
 * A door check-in was undone: the person's presence follows the rows that
 * still count (entrance PWA design §5.4). Registered in
 * `AdmissionServiceProvider::registerListeners()`.
 *
 * Queued, after commit, for the same reason as the check-in projection
 * (`ProjectPresenceOnAdmissionCheckedIn`): the door never waits on the hub.
 */
final class ProjectPresenceOnAdmissionCheckInCancelled implements ShouldQueue
{
    use InteractsWithQueue;

    public bool $afterCommit = true;

    public int $tries = 3;

    public function __construct(private readonly ProjectEventPresence $presence) {}

    public function handle(AdmissionCheckInCancelled $event): void
    {
        $this->presence->recomputeAfterCancellation(
            brandId: $event->brandId,
            eventId: $event->eventId,
            admissionId: $event->admissionId,
            at: CarbonImmutable::parse($event->cancelledAt),
        );
    }
}
