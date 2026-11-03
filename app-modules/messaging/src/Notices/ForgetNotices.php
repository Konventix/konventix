<?php

declare(strict_types=1);

namespace Konventix\Messaging\Notices;

use Konventix\Messaging\Models\Notice;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\SystemOnly;

/**
 * The notices about subjects a module deleted go with them (#649 AP4): a
 * module's retention purge calls this for the rows it removes, the way
 * Support's escalation rows went with a purged request by cascade (design
 * 2026-10-15 §4 "Purge"). The stage runs follow the notice by cascade. Ids
 * of people live on in nothing about a subject that no longer exists.
 *
 * System-only (ADR-0015, `SystemOnly`): a module's purge Action composes it
 * with `->handle()`. Answers how many notices it deleted.
 */
final class ForgetNotices implements AuthorizesRows, AuthorizingAction
{
    use SystemOnly;

    /**
     * @param  list<string>  $subjectIds
     */
    public function handle(string $subjectType, array $subjectIds): int
    {
        if ($subjectIds === []) {
            return 0;
        }

        return Notice::query()
            ->where('subject_type', $subjectType)
            ->whereIn('subject_id', $subjectIds)
            ->delete();
    }
}
