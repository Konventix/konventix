<?php

declare(strict_types=1);

namespace Konventix\Competition\Listeners;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Konventix\Admission\Events\AdmissionCheckedIn;
use Throwable;

/**
 * The scan half of {@see ProjectAdmissionPresence}, queued after commit (#718).
 *
 * `AdmissionCheckedIn` is fired inside the door's transaction, and the door
 * treats a failed scan as a refusal (ADR-0033): a bug in stamping
 * `checked_in_at` must not turn an accepted scan into a turned-away visitor.
 * It is a separate class because Laravel queues a listener class as a whole,
 * and the other handlers of `ProjectAdmissionPresence` (issue, holder, revoke)
 * have to stay synchronous with the writes that raise them.
 *
 * The stamp is an upsert of the *first* `in` scan, so a retry or a late job
 * converges on the same row. There is no repair path for a lost one — the
 * backfill carries no scan timestamp (see `ProjectAdmissionPresence`) — which
 * is why it retries and a loss is logged at error level.
 */
final class ProjectAdmissionPresenceOnCheckedIn implements ShouldQueue
{
    use InteractsWithQueue;

    public bool $afterCommit = true;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 60];

    public function handle(AdmissionCheckedIn $event): void
    {
        app(ProjectAdmissionPresence::class)->handleCheckedIn($event);
    }

    public function failed(AdmissionCheckedIn $event, Throwable $exception): void
    {
        Log::error('Competition door presence lost after its retries.', [
            'check_in_id' => $event->checkInId,
            'admission_id' => $event->admissionId,
            'brand_id' => $event->brandId,
            'reason' => $exception->getMessage(),
        ]);
    }
}
