<?php

declare(strict_types=1);

namespace Konventix\Admission\Lookups;

use Konventix\Admission\Enums\LabelJobStatus;
use Konventix\Admission\Models\LabelJob;

/**
 * What the Label stations tab shows beside its rows (#655): open and failed
 * job counts per station and the latest failure's reason. Not reads for an
 * actor: the station rows are the authorization.
 */
final class LabelStationLookups
{
    /**
     * @param  list<string>  $stationIds
     * @return array<string, array{open: int, failed: int, lastFailure: string|null}>
     */
    public function jobStats(string $brandId, array $stationIds): array
    {
        $open = array_fill_keys($stationIds, 0);
        $failed = array_fill_keys($stationIds, 0);
        /** @var array<string, string|null> $last */
        $last = array_fill_keys($stationIds, null);

        if ($stationIds !== []) {
            $jobs = LabelJob::withoutBrandScope()
                ->where('brand_id', $brandId)
                ->whereIn('label_station_id', $stationIds)
                ->whereIn('status', [LabelJobStatus::Pending, LabelJobStatus::Fetched, LabelJobStatus::Failed])
                ->orderBy('failed_at')
                ->get(['label_station_id', 'status', 'failure_reason', 'created_at']);

            foreach ($jobs as $job) {
                $id = $job->label_station_id;

                if ($job->status === LabelJobStatus::Failed) {
                    $failed[$id]++;
                    $last[$id] = $job->failure_reason;
                } elseif ($job->created_at !== null && $job->created_at->greaterThan(now()->subMinutes(LabelJob::EXPIRES_AFTER_MINUTES))) {
                    $open[$id]++;
                }
            }
        }

        $stats = [];

        foreach ($stationIds as $id) {
            $stats[$id] = ['open' => $open[$id], 'failed' => $failed[$id], 'lastFailure' => $last[$id]];
        }

        return $stats;
    }
}
