<?php

declare(strict_types=1);

namespace Konventix\Admission\Listeners\Metrics;

use Konventix\Admission\Events\AdmissionLocked;
use Konventix\Admission\Events\AdmissionUnlocked;
use Konventix\Platform\Brands\BrandSlugs;
use Konventix\Platform\Observability\Metrics;

/**
 * `admission_ticket_locks_total` (ADR-0059, ADR-0085): tickets locked by
 * another module, and how their locks ended — `released` by the origin,
 * `revoked` with the ticket, `refused` because the ticket could no longer
 * be locked. A rising `refused` is the shape of a race between a holder
 * change and an entry. Bounded labels only; `Metrics` resolved in handle()
 * (`.ai/rules/listeners.md`).
 */
final class RecordLockMetrics
{
    public function handleLocked(AdmissionLocked $event): void
    {
        $this->record($event->brandId, 'locked');
    }

    public function handleUnlocked(AdmissionUnlocked $event): void
    {
        $this->record($event->brandId, $event->reason);
    }

    private function record(string $brandId, string $outcome): void
    {
        app(Metrics::class)->increment('admission_ticket_locks_total', [
            'brand' => BrandSlugs::of($brandId),
            'outcome' => $outcome,
        ]);
    }
}
