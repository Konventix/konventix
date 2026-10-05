<?php

declare(strict_types=1);

namespace Konventix\Content\Console;

use Illuminate\Console\Command;
use Konventix\Content\Actions\PublishScheduledEntries;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;

/**
 * Promotes every scheduled entry whose moment has come (news and pages,
 * every brand) and announces it then, not when it was scheduled. Runs every
 * minute from the scheduler; safe to run by hand. A command is a system
 * entry point (ADR-0015): it dispatches the Action as a named system actor.
 */
final class PublishScheduledEntriesCommand extends Command
{
    protected $signature = 'content:publish-scheduled';

    protected $description = 'Publish scheduled news entries and pages whose moment has come';

    public function handle(ActionDispatcher $dispatcher): int
    {
        /** @var int $promoted */
        $promoted = $dispatcher->as(Actor::system('content:scheduled-publish'))->dispatch(PublishScheduledEntries::class);

        $this->components->info("Published {$promoted} scheduled entry(ies).");

        return self::SUCCESS;
    }
}
