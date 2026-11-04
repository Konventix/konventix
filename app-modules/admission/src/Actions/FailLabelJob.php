<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions;

use Illuminate\Support\Str;
use Konventix\Admission\Enums\LabelJobStatus;
use Konventix\Admission\Models\LabelJob;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\SystemOnly;
use Konventix\Platform\Brands\BrandSlugs;
use Konventix\Platform\Observability\Metrics;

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

        $alreadyFailed = $job->status === LabelJobStatus::Failed;

        $job->forceFill([
            'status' => LabelJobStatus::Failed,
            'failed_at' => now(),
            'failure_reason' => Str::limit(trim($reason), 200, ''),
        ])->save();

        // A repeated fail report overwrites the reason but is one failure.
        if (! $alreadyFailed) {
            app(Metrics::class)->increment('admission_label_jobs_total', ['brand' => BrandSlugs::of($job->brand_id), 'outcome' => 'failed']);
        }
    }
}
