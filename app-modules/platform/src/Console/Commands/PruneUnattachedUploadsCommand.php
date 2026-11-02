<?php

declare(strict_types=1);

namespace Konventix\Platform\Console\Commands;

use Illuminate\Console\Command;
use Konventix\Platform\Actions\PruneUnattachedUploads;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;

/**
 * Deletes protected uploads that were never attached to anything, once older
 * than the grace period (#426; `PruneUnattachedUploads` has the rules).
 * Scheduled daily (`PlatformServiceProvider::registerSchedule()`); safe to
 * run by hand, and `--dry-run` only counts.
 */
final class PruneUnattachedUploadsCommand extends Command
{
    protected $signature = 'media:prune-unattached
        {--days= : Grace period in days; defaults to platform.media.unattached_upload_days (7)}
        {--dry-run : Count what would be deleted and delete nothing}';

    protected $description = 'Delete protected uploads that were never attached to anything after a grace period';

    public function handle(ActionDispatcher $dispatcher): int
    {
        $days = $this->option('days');
        $graceDays = is_numeric($days) ? (int) $days : (int) config('platform.media.unattached_upload_days', 7);

        if ($graceDays < 1) {
            $this->components->error('The grace period must be at least one day.');

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');

        /** @var array{candidates: int, deleted: int, referenced: int, failed: int} $result */
        $result = $dispatcher->as(Actor::system('platform:prune-unattached-uploads'))
            ->dispatch(PruneUnattachedUploads::class, $graceDays, $dryRun);

        $this->components->twoColumnDetail('Unattached and past the grace period', (string) $result['candidates']);
        $this->components->twoColumnDetail('Kept (a module still references them)', (string) $result['referenced']);
        $this->components->twoColumnDetail($dryRun ? 'Would delete' : 'Deleted', (string) $result['deleted']);

        if ($result['failed'] > 0) {
            $this->components->error(sprintf('%d upload(s) could not be deleted; the next run retries them.', $result['failed']));

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
