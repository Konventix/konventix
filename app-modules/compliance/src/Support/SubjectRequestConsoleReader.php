<?php

declare(strict_types=1);

namespace Konventix\Compliance\Support;

use Konventix\Compliance\Enums\ModuleResponseState;
use Konventix\Compliance\Models\DataSubjectRequestResponse;

/**
 * The request queue's side read (step-5 R12): per request of the page the
 * Query returned, how many modules have not completed their part yet.
 */
final class SubjectRequestConsoleReader
{
    /**
     * @param  list<string>  $requestIds
     * @return array<string, int>
     */
    public function openModuleCounts(array $requestIds): array
    {
        return DataSubjectRequestResponse::query()
            ->whereIn('data_subject_request_id', $requestIds)
            ->where('state', '!=', ModuleResponseState::Completed)
            ->selectRaw('data_subject_request_id, count(*) as aggregate')
            ->groupBy('data_subject_request_id')
            ->pluck('aggregate', 'data_subject_request_id')
            ->map(fn (mixed $count): int => (int) $count)
            ->all();
    }
}
