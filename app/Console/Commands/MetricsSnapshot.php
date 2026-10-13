<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Konventix\Platform\Observability\GaugeSnapshots;

final class MetricsSnapshot extends Command
{
    protected $signature = 'metrics:snapshot';

    protected $description = 'Compute every module gauge once and store it for /metrics (ADR-0059, 0.24.2 E22)';

    public function handle(GaugeSnapshots $snapshots): int
    {
        $failed = $snapshots->refreshAll();
        $this->components->info(count($snapshots->groups()) - $failed.' gauge group(s) refreshed, '.$failed.' failed.');

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
