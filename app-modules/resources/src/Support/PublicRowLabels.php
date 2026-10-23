<?php

declare(strict_types=1);

namespace Konventix\Resources\Support;

use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Models\SeatRow;

/**
 * The label of the row a row ticket booked, for the public seat plan's seat
 * card (D-RES-17, ADR-0093): a *booked* row's label is public. The caller
 * passes the claims that block places on the plan — `PublicSeatplanReader`
 * builds one block per such claim — so a row nobody has booked is never asked
 * for and never named.
 *
 * Two batched reads whatever the number of blocks: the claims' row ids, then
 * the rows' labels. A dissolved row (soft-deleted) has no label here; a booked
 * row cannot be dissolved (ADR-0090), so that only means a stale claim.
 */
final class PublicRowLabels
{
    /**
     * @param  list<string>  $claimIds
     * @return array<string, string> row label by claim id; a claim without a (live) row is absent
     */
    public function forClaims(string $brandId, array $claimIds): array
    {
        if ($claimIds === []) {
            return [];
        }

        /** @var array<string, string> $rowIds claim id => row id */
        $rowIds = ResourceClaim::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->whereIn('id', $claimIds)
            ->whereNotNull('seat_row_id')
            ->pluck('seat_row_id', 'id')
            ->map(strval(...))
            ->all();

        if ($rowIds === []) {
            return [];
        }

        $labels = SeatRow::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->whereIn('id', array_values(array_unique($rowIds)))
            ->pluck('label', 'id');

        $byClaim = [];

        foreach ($rowIds as $claimId => $rowId) {
            $label = $labels->get($rowId);

            if (is_string($label) && trim($label) !== '') {
                $byClaim[(string) $claimId] = $label;
            }
        }

        return $byClaim;
    }
}
