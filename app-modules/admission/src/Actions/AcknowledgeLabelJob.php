<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions;

use Illuminate\Support\Facades\DB;
use Konventix\Admission\Documents\A6BadgeSource;
use Konventix\Admission\Enums\BadgeMedium;
use Konventix\Admission\Enums\BadgeRoute;
use Konventix\Admission\Enums\LabelJobKind;
use Konventix\Admission\Enums\LabelJobStatus;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\LabelJob;
use Konventix\Admission\Support\RecordBadgeIssuance;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\SystemOnly;
use Konventix\Platform\Brands\BrandSlugs;
use Konventix\Platform\Observability\Metrics;

/**
 * The station says a label is out (#655). Marks the job `printed` and, for a
 * job with an admission, writes the `BadgeIssuance` the reprint flag is
 * derived from. Idempotent: a second ack changes nothing and writes no second
 * ledger line. A late ack for an expired job still counts: the label did
 * print.
 */
final class AcknowledgeLabelJob implements AuthorizesRows, AuthorizingAction
{
    use SystemOnly;

    public function __construct(private readonly RecordBadgeIssuance $ledger) {}

    public function handle(LabelJob $job): void
    {
        DB::transaction(function () use ($job): void {
            $locked = LabelJob::withoutBrandScope()->whereKey($job->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === LabelJobStatus::Printed) {
                return;
            }

            // A job counts once in `admission_label_jobs_total`: one that was
            // reported failed has been counted as such; the late ack still
            // marks it printed and writes the ledger line, as the label did print.
            $countedAsFailed = $locked->status === LabelJobStatus::Failed;

            // The unique index allows one live `first` job per admission: a
            // late ack of an expired or failed one makes it live again, so
            // the job queued in its place (after a cancel) gives way.
            if ($locked->kind === LabelJobKind::First && $locked->admission_id !== null && ! $locked->status->isOpen()) {
                LabelJob::withoutBrandScope()
                    ->where('admission_id', $locked->admission_id)
                    ->where('kind', LabelJobKind::First)
                    ->where('medium', $locked->medium)
                    ->whereKeyNot($locked->id)
                    ->where('status', LabelJobStatus::Pending)
                    ->update(['status' => LabelJobStatus::Expired, 'expired_at' => now()]);
            }

            $locked->forceFill(['status' => LabelJobStatus::Printed, 'printed_at' => now(), 'failure_reason' => null])->save();

            if (! $countedAsFailed) {
                app(Metrics::class)->increment('admission_label_jobs_total', ['brand' => BrandSlugs::of($locked->brand_id), 'outcome' => 'printed']);
            }

            if ($locked->admission_id === null) {
                return;
            }

            $admission = Admission::withoutBrandScope()
                ->where('brand_id', $locked->brand_id)
                ->whereKey($locked->admission_id)
                ->first();

            if ($admission !== null) {
                // A reprint is the console's doing, a first label the entrance's.
                // An A6 job is the entrance printer's.
                $this->ledger->handle(
                    $admission,
                    $locked->medium,
                    $locked->kind === LabelJobKind::Reprint ? BadgeRoute::Console : BadgeRoute::Entrance,
                    $locked->medium === BadgeMedium::A6 ? app(A6BadgeSource::class)->mediaIdFor($admission) : null,
                    $locked->requested_by_user_id,
                );
            }
        });
    }
}
