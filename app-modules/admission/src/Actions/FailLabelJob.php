<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions;

use Illuminate\Support\Facades\DB;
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
 * A job already printed stays printed. Takes the same row lock as
 * `AcknowledgeLabelJob`, so the two never interleave.
 */
final class FailLabelJob implements AuthorizesRows, AuthorizingAction
{
    use SystemOnly;

    public function handle(LabelJob $job, string $reason): void
    {
        // Serialised with the acknowledgement on the job row: a fail that
        // lands after (or beside) the ack must not turn `printed` back.
        DB::transaction(function () use ($job, $reason): void {
            $locked = LabelJob::withoutBrandScope()->whereKey($job->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === LabelJobStatus::Printed) {
                return;
            }

            $alreadyFailed = $locked->status === LabelJobStatus::Failed;

            $locked->forceFill([
                'status' => LabelJobStatus::Failed,
                'failed_at' => now(),
                'failure_reason' => Str::limit(trim($reason), 200, ''),
            ])->save();

            // A repeated fail report overwrites the reason but is one failure.
            if (! $alreadyFailed) {
                app(Metrics::class)->increment('admission_label_jobs_total', ['brand' => BrandSlugs::of($locked->brand_id), 'outcome' => 'failed']);
            }
        });
    }
}
