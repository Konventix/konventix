<?php

declare(strict_types=1);

namespace Konventix\Admission\Console;

use Illuminate\Console\Command;
use Konventix\Admission\Actions\ExpireAndPruneLabelJobs;
use Konventix\Admission\Labels\LabelStationActor;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;

/**
 * Expires label jobs older than thirty minutes and prunes those older than
 * thirty days (#655). Scheduled every minute in `AdmissionServiceProvider`.
 */
final class ExpireLabelJobsCommand extends Command
{
    protected $signature = 'admission:expire-label-jobs';

    protected $description = 'Expire stale label print jobs (30 minutes) and prune old ones (30 days)';

    public function handle(ActionDispatcher $dispatcher): int
    {
        /** @var array{expired: int, pruned: int} $result */
        $result = $dispatcher->as(Actor::system(LabelStationActor::NAME))->dispatch(ExpireAndPruneLabelJobs::class);

        $this->components->info("Expired {$result['expired']} and pruned {$result['pruned']} label jobs.");

        return self::SUCCESS;
    }
}
