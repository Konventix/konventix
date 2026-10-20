<?php

declare(strict_types=1);

namespace Konventix\Messaging\Console;

use Illuminate\Console\Command;
use Konventix\Messaging\Actions\CollectBounces;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;

/**
 * `messaging:collect-bounces` (#562 A3), every five minutes. Prints one
 * line per mailbox (label and counts) and exits non-zero when any mailbox
 * failed (D27), so the `schedule.task` record shows it.
 */
final class CollectBouncesCommand extends Command
{
    protected $signature = 'messaging:collect-bounces';

    protected $description = 'Collect bounces from every configured bounce mailbox and suppress undeliverable addresses';

    public function handle(ActionDispatcher $dispatcher): int
    {
        /** @var list<array{mailbox: string, handled: int, hard: int, soft: int, ignored: int, unrecognised: int, unattributed: int, duplicate: int, failed: ?string, duration_ms: int}> $reports */
        $reports = $dispatcher->as(Actor::system('messaging:bounces'))->dispatch(CollectBounces::class);
        $failed = false;

        foreach ($reports as $report) {
            $failed = $failed || $report['failed'] !== null;

            $this->line(sprintf(
                '%s: %d handled (%d hard, %d soft, %d ignored, %d unrecognised, %d unattributed, %d duplicate)%s',
                $report['mailbox'],
                $report['handled'],
                $report['hard'],
                $report['soft'],
                $report['ignored'],
                $report['unrecognised'],
                $report['unattributed'],
                $report['duplicate'],
                $report['failed'] === null ? '' : ' — failed: '.$report['failed'],
            ));
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
