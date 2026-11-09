<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Enums\BadgeMedium;
use Konventix\Admission\Enums\BadgeRoute;
use Konventix\Admission\Enums\LabelJobKind;
use Konventix\Admission\Enums\LabelJobStatus;
use Konventix\Admission\Labels\BadgePolicy;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\BadgeIssuance;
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

            $policy = app(BadgePolicy::class);
            $handOut = $jobs->reject(function (LabelJob $job) use ($policy, $station): bool {
                // A job of a medium the station does not print is never
                // handed to it (an old client gets no A6 job, D-BDG-28).
                if (! $station->printsMedium($job->medium)) {
                    return true;
                }

                // A rule that now says "no label" stops a first-check-in job
                // that is still waiting (#759, D-BDG-19). A reprint or a test
                // label is the staff's own request and always prints
                // (D-BDG-26).
                if ($job->kind !== LabelJobKind::First || $job->admission_id === null) {
                    return false;
                }

                $admission = Admission::withoutBrandScope()->whereKey($job->admission_id)->first();

                if ($admission === null) {
                    return false;
                }

                // An A6 job that the rules no longer give the entrance route
                // (or whose visitor has meanwhile got an A6) stops too.
                $stillWanted = $job->medium === BadgeMedium::A6
                    ? $policy->a6Allows($admission, BadgeRoute::Entrance) && ! BadgeIssuance::withoutBrandScope()->where('admission_id', $admission->id)->where('medium', BadgeMedium::A6->value)->exists()
                    : $policy->labelFor($admission);

                if ($stillWanted) {
                    return false;
                }

                $job->forceFill(['status' => LabelJobStatus::Expired, 'expired_at' => now()])->save();

                return true;
            });

            foreach ($handOut as $job) {
                $job->forceFill(['status' => LabelJobStatus::Fetched, 'fetched_at' => now()])->save();
            }

            return $handOut->values();
        });
    }
}
