<?php

declare(strict_types=1);

namespace Konventix\Messaging\Actions;

use Konventix\Messaging\Models\Notice;
use Konventix\Messaging\Models\NoticeStageRun;
use Konventix\Messaging\Notices\NoticeStageRunner;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\SystemOnly;

/**
 * The next stage of one due notice (#649 AP3), for the every-minute tick
 * `messaging:advance-notices`. The runner re-reads the notice under its row
 * lock and decides again; a failure before the commit re-arms the clock and
 * is rethrown, so the command can count it. System-only: nobody asks for a
 * stage by hand.
 */
final class AdvanceNotice implements AuthorizesRows, AuthorizingAction
{
    use SystemOnly;

    public function __construct(private readonly NoticeStageRunner $runner) {}

    public function handle(Notice $notice): ?NoticeStageRun
    {
        return $this->runner->advance($notice);
    }
}
