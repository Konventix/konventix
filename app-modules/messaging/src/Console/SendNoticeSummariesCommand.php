<?php

declare(strict_types=1);

namespace Konventix\Messaging\Console;

use Illuminate\Console\Command;
use Konventix\Messaging\Actions\SendNoticeSummaries;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;

/**
 * The daily notice summaries (D-NTF-07), run hourly so every brand's 08:00
 * is met in its own zone; a run at any other hour finds nothing due.
 * Dispatched as the system actor `messaging:send-notice-summaries`.
 */
final class SendNoticeSummariesCommand extends Command
{
    protected $signature = 'messaging:send-notice-summaries';

    protected $description = 'Send the 08:00 daily summaries of notice types delivered as a summary (Messaging).';

    public function handle(ActionDispatcher $dispatcher): int
    {
        /** @var array{summaries: int, entries: int, failed: int} $result */
        $result = $dispatcher->as(Actor::system('messaging:send-notice-summaries'))->dispatch(SendNoticeSummaries::class);

        $this->info(sprintf(
            'Notice summaries complete: %d summary(ies) with %d entry(ies) sent, %d failed.',
            $result['summaries'],
            $result['entries'],
            $result['failed'],
        ));

        return self::SUCCESS;
    }
}
