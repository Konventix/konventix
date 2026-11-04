<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Enums\LabelJobStatus;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\LabelJob;
use Konventix\Admission\Models\LabelStation;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\SystemOnly;

/**
 * What a station pulls (#655): its pending jobs, oldest first, at most ten,
 * marked `fetched`. A job fetched but not acknowledged within sixty seconds
 * is handed out again (the Pi may have crashed); a duplicate print is
 * acceptable, a lost badge is not. Jobs older than thirty minutes are expired
 * first and never handed out.
 */
final class FetchLabelJobs implements AuthorizesRows, AuthorizingAction
{
    use SystemOnly;

    public const int BATCH = 10;

    /**
     * @return Collection<int, LabelJob>
     */
    public function handle(LabelStation $station): Collection
    {
        return DB::transaction(function () use ($station): Collection {
            LabelJob::withoutBrandScope()
                ->where('label_station_id', $station->id)
                ->whereIn('status', [LabelJobStatus::Pending, LabelJobStatus::Fetched])
                ->where('created_at', '<=', now()->subMinutes(LabelJob::EXPIRES_AFTER_MINUTES))
                ->update(['status' => LabelJobStatus::Expired, 'expired_at' => now()]);

            // A badge for someone whose admission was revoked after the job was
            // queued (a released crew shift, a cancelled registration) is never
            // handed to the printer (#134).
            LabelJob::withoutBrandScope()
                ->where('label_station_id', $station->id)
                ->whereIn('status', [LabelJobStatus::Pending, LabelJobStatus::Fetched])
                ->whereIn('admission_id', Admission::withoutBrandScope()
                    ->select('id')
                    ->where('event_id', $station->event_id)
                    ->where('state', AdmissionState::Revoked->value))
                ->update(['status' => LabelJobStatus::Expired, 'expired_at' => now()]);

            $jobs = LabelJob::withoutBrandScope()
                ->where('label_station_id', $station->id)
                ->where(function ($query): void {
                    $query->where('status', LabelJobStatus::Pending)
                        ->orWhere(fn ($again) => $again
                            ->where('status', LabelJobStatus::Fetched)
                            ->where('fetched_at', '<=', now()->subSeconds(LabelJob::REDELIVER_AFTER_SECONDS)));
                })
                ->orderBy('created_at')
                ->orderBy('id')
                ->limit(self::BATCH)
                ->lockForUpdate()
                ->get();

            foreach ($jobs as $job) {
                $job->forceFill(['status' => LabelJobStatus::Fetched, 'fetched_at' => now()])->save();
            }

            return $jobs;
        });
    }
}
