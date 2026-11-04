<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions;

use Illuminate\Support\Str;
use Konventix\Admission\Enums\LabelJobStatus;
use Konventix\Admission\Models\LabelJob;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\SystemOnly;

/**
 * The station could not print a label (#655): the job is `failed` with the
 * reason (at most 200 characters) for the console. A reprint makes a new job.
 * A job already printed stays printed.
 */
final class FailLabelJob implements AuthorizesRows, AuthorizingAction
{
    use SystemOnly;

    public function handle(LabelJob $job, string $reason): void
    {
        if ($job->status === LabelJobStatus::Printed) {
            return;
        }

        $job->forceFill([
            'status' => LabelJobStatus::Failed,
            'failed_at' => now(),
            'failure_reason' => Str::limit(trim($reason), 200, ''),
        ])->save();
    }
}
