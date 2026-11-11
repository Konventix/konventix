<?php

declare(strict_types=1);

namespace Konventix\Identity\Metrics;

use Konventix\Identity\BotGuard\TorExitList;
use Spatie\Prometheus\Collectors\Collector;
use Spatie\Prometheus\Facades\Prometheus;

/**
 * The one gauge Identity answers at scrape time: how old the Tor exit list is
 * (#768). A cache read, no query. Reports nothing until a list was fetched, so
 * an instance that has Tor blocking off shows no row instead of a wrong one.
 */
final class IdentityGauges implements Collector
{
    public function register(): void
    {
        Prometheus::addGauge('Tor exit list age')
            ->name('identity_tor_exit_list_age_seconds')
            ->helpText('Seconds since the Tor exit list was last fetched successfully. Past the maximum age (24 hours by default) the list blocks nothing. No row until the first fetch.')
            ->value(function (): array {
                $age = app(TorExitList::class)->ageSeconds();

                return $age === null ? [] : [[(float) $age, []]];
            });
    }
}
