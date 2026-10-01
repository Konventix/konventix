<?php

declare(strict_types=1);

namespace Konventix\Resources\Imports;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Konventix\Platform\Imports\ImportSummaryContributor;
use Konventix\Resources\Enums\ClaimState;

final class ResourcesImportSummary implements ImportSummaryContributor
{
    public function key(): string
    {
        return 'resources';
    }

    /**
     * Seat claims by state: imported registrations leave theirs unplaced
     * until the attendee (or the operator) picks a place.
     *
     * @return array{claims: array{unplaced: int, placed: int}}
     */
    public function summarize(string $brandId, CarbonInterface $since): array
    {
        $count = fn (ClaimState $state): int => DB::table('resource_claims')
            ->where('brand_id', $brandId)->where('state', $state->value)->count();

        return ['claims' => ['unplaced' => $count(ClaimState::Unplaced), 'placed' => $count(ClaimState::Placed)]];
    }
}
