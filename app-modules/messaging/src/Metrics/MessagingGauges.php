<?php

declare(strict_types=1);

namespace Konventix\Messaging\Metrics;

use Konventix\Messaging\Bounces\CollectorHeartbeat;
use Konventix\Messaging\Mail\MailQuota;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Observability\GaugeSnapshots;
use Spatie\Prometheus\Collectors\Collector;
use Spatie\Prometheus\Facades\Prometheus;

/**
 * Snapshot gauges (ADR-0059, 0.24.2 E22), computed by `metrics:snapshot`
 * outside any brand context.
 *
 * Every brand gets a row in every snapshot, zero included — the registry
 * only ever *sets* the rows a closure returns, and a row emitted only
 * while something is counted would leave its last value standing after
 * the window rolled over (Commerce's `payments_pending` learned this the
 * hard way, 2026-09-13). Brands on the default mailer report the shared
 * count each, which is honest: that is the number the provider holds
 * against every one of them.
 */
final class MessagingGauges implements Collector
{
    public function register(): void
    {
        $snapshots = app(GaugeSnapshots::class);
        $snapshots->define('messaging', fn (): array => $this->snapshot());

        Prometheus::addGauge('Mail quota used')
            ->name('mail_quota_used')
            ->label('brand')
            ->label('window')
            ->helpText('Mail sent in the current window (hour, day) against the brand\'s quota; brands on the default mailer share one count.')
            ->value($snapshots->reader('messaging', 'mail_quota_used'));

        Prometheus::addGauge('Mail quota limit')
            ->name('mail_quota_limit')
            ->label('brand')
            ->label('window')
            ->helpText('The brand\'s sending quota for the window (hour, day).')
            ->value($snapshots->reader('messaging', 'mail_quota_limit'));

        // #562 R9: a live heartbeat read from the cache map the collector
        // writes — no database at scrape; no configured mailbox, no row.
        Prometheus::addGauge('Bounce collector heartbeat')
            ->name('mail_bounce_collector_last_success_timestamp_seconds')
            ->label('mailbox')
            ->helpText('When the collector last finished a clean pass of the bounce mailbox.')
            ->value(fn (): array => app(CollectorHeartbeat::class)->rows());
    }

    /**
     * Usage is read once per brand and serves both gauges.
     *
     * @return array<string, list<array{0: float|int, 1: list<string>}>>
     */
    private function snapshot(): array
    {
        $quota = app(MailQuota::class);
        $used = [];
        $limit = [];

        foreach (Brand::query()->orderBy('slug')->get(['id', 'slug']) as $brand) {
            $scope = $quota->scopeFor((string) $brand->getKey());
            $usage = $quota->usage($scope);

            foreach ([MailQuota::WINDOW_HOUR, MailQuota::WINDOW_DAY] as $window) {
                $labels = [(string) $brand->slug, $window];
                $used[] = [$usage[$window], $labels];
                $limit[] = [$window === MailQuota::WINDOW_HOUR ? $scope->perHour : $scope->perDay, $labels];
            }
        }

        return ['mail_quota_used' => $used, 'mail_quota_limit' => $limit];
    }
}
