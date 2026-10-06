<?php

declare(strict_types=1);

namespace Konventix\GameOps\Listeners\Metrics;

use Konventix\GameOps\Enums\FailureReason;
use Konventix\GameOps\Events\DeploymentDestroyed;
use Konventix\GameOps\Events\MatchSessionFailed;
use Konventix\GameOps\Events\MatchSessionLive;
use Konventix\GameOps\Events\MatchSessionResultReported;
use Konventix\Platform\Brands\BrandSlugs;
use Konventix\Platform\Observability\Metrics;

/**
 * Counts GameOps' own events (ADR-0059, spec §12). Ungated: an event only
 * exists for a brand that runs the module. No try/catch — `Metrics`
 * reports a storage failure instead of propagating it. Scoped bindings are
 * resolved per call (.ai/rules/listeners.md).
 */
final class RecordGameOpsMetrics
{
    public function handleLive(MatchSessionLive $event): void
    {
        $this->lease($event->brandId, 'live');
    }

    public function handleFailed(MatchSessionFailed $event): void
    {
        // Bounded: an unknown reason string never becomes a series.
        $reason = FailureReason::tryFrom($event->reason)->value ?? 'other';

        app(Metrics::class)->increment('game_ops_sessions_failed_total', [
            'brand' => BrandSlugs::of($event->brandId),
            'reason' => $reason,
        ]);

        $outcome = match ($reason) {
            FailureReason::ProvisioningFailed->value => 'failed',
            FailureReason::LeaseExpired->value => 'expired',
            FailureReason::ServerLost->value => 'lost',
            default => null,
        };

        if ($outcome !== null) {
            $this->lease($event->brandId, $outcome);
        }
    }

    public function handleResultReported(MatchSessionResultReported $event): void
    {
        app(Metrics::class)->increment('game_ops_results_reported_total', [
            'brand' => BrandSlugs::of($event->brandId),
        ]);
    }

    public function handleDestroyed(DeploymentDestroyed $event): void
    {
        $this->lease($event->brandId, 'destroyed');
    }

    private function lease(string $brandId, string $outcome): void
    {
        app(Metrics::class)->increment('game_ops_leases_total', [
            'brand' => BrandSlugs::of($brandId),
            'outcome' => $outcome,
        ]);
    }
}
