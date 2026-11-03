<?php

declare(strict_types=1);

namespace Konventix\Messaging\Notices;

use Konventix\Messaging\Models\Notice;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\SystemOnly;

/**
 * A subject's own reaction stops its notices' clocks at once (#649 AP4;
 * design 2026-10-15 §5.4, D-ESC-05): a module whose `NoticeSubject` has
 * reactions of its own calls this in the same transaction as the reaction,
 * so a request seen at 09:59 shows no "next stage at 10:00" and the tick has
 * nothing to look at. The tick asks `hasReaction()` under the notice's row
 * lock anyway — this is what keeps the clock honest in between, not what
 * makes the stop correct.
 *
 * Touches only notices with a clock; an acknowledged one has none. Answers
 * how many clocks it stopped.
 *
 * System-only (ADR-0015, `SystemOnly`): a module's Action composes it with
 * `->handle()` inside its own authorized write.
 */
final class StopNoticeClocks implements AuthorizesRows, AuthorizingAction
{
    use SystemOnly;

    public function handle(string $subjectType, string $subjectId): int
    {
        return Notice::query()
            ->where('subject_type', $subjectType)
            ->where('subject_id', $subjectId)
            ->whereNotNull('next_stage_at')
            ->update(['next_stage_at' => null, 'updated_at' => now()]);
    }
}
