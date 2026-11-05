<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions\Concerns;

use Konventix\Competition\Events\CompetitionPlanningRecorded;
use Konventix\Platform\Authorization\AfterCommit;

/**
 * Leaves the audit entry of a planning write (`CompetitionPlanningRecorded`)
 * once the transaction commits: dropped on a rollback, so a refused write or
 * a dry run records nothing, and raised as the actor who acted.
 */
trait RecordsPlanning
{
    /**
     * @param  array<string, scalar|null>  $context
     */
    private function recordPlanning(string $action, string $subjectId, string $brandId, array $context = []): void
    {
        AfterCommit::dispatch(new CompetitionPlanningRecorded($action, $subjectId, $brandId, $context));
    }
}
