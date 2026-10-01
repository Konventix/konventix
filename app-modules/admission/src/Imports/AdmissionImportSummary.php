<?php

declare(strict_types=1);

namespace Konventix\Admission\Imports;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Platform\Imports\ImportSummaryContributor;

final class AdmissionImportSummary implements ImportSummaryContributor
{
    public function key(): string
    {
        return 'admissions';
    }

    /**
     * `issued` counts the brand's admissions that are still in force (issued
     * or assigned to a named holder); revoked and expired ones are not.
     *
     * @return array{issued: int}
     */
    public function summarize(string $brandId, CarbonInterface $since): array
    {
        return ['issued' => DB::table('admissions')
            ->where('brand_id', $brandId)
            ->whereIn('state', [AdmissionState::Issued->value, AdmissionState::Assigned->value])
            ->count()];
    }
}
