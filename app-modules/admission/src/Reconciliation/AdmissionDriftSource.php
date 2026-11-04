<?php

declare(strict_types=1);

namespace Konventix\Admission\Reconciliation;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\CheckIn;
use Konventix\Platform\Reconciliation\DriftSource;

/**
 * Admission's answers to the read-model reconciliation (#172, ADR-0004): its
 * own admissions and check-ins, as scalars. Reads only, keyset-paged, no row
 * lock. Crew badges (no registration) are never part of the comparison: no
 * order and no Commerce check-in projection stands behind them (D-STF-01).
 */
final class AdmissionDriftSource implements DriftSource
{
    public function provides(): array
    {
        return [
            'admission.live-registration-admissions',
            'admission.checked-in-registration-admissions',
            'admission.counts-by-registration',
            'admission.admissions',
        ];
    }

    public function scan(string $scan, ?string $after, int $limit, CarbonInterface $settledBefore, ?string $brandId): array
    {
        $query = Admission::withoutBrandScope()
            ->whereNotNull('registration_id')
            ->when($brandId !== null, fn (Builder $builder) => $builder->where('brand_id', $brandId))
            ->when($after !== null, fn (Builder $builder) => $builder->where('id', '>', $after))
            ->orderBy('id')
            ->limit($limit);

        if ($scan === 'admission.live-registration-admissions') {
            $query->whereIn('state', [AdmissionState::Issued->value, AdmissionState::Assigned->value])
                ->where('created_at', '<=', $settledBefore);
        } else {
            $query->whereExists(fn ($exists) => $exists->selectRaw('1')->from('check_ins')
                ->whereColumn('check_ins.admission_id', 'admissions.id')
                ->where('check_ins.direction', 'in')
                ->where('check_ins.result', 'accepted')
                ->whereNull('check_ins.cancelled_at')
                ->where('check_ins.scanned_at', '<=', $settledBefore));
        }

        return array_values($query->get(['id', 'brand_id', 'registration_id'])
            ->map(fn (Admission $admission): array => [
                'id' => $admission->id,
                'brand_id' => $admission->brand_id,
                'registration_id' => $admission->registration_id,
            ])
            ->all());
    }

    public function lookup(string $lookup, array $keys): array
    {
        if ($lookup === 'admission.counts-by-registration') {
            $counts = [];

            $rows = Admission::withoutBrandScope()
                ->selectRaw('registration_id, count(*) as total')
                ->whereIn('registration_id', $keys)
                ->groupBy('registration_id')
                ->get();

            foreach ($rows as $row) {
                $counts[(string) $row->registration_id] = ['count' => (int) $row->getAttribute('total')];
            }

            return $counts;
        }

        $facts = [];

        foreach (Admission::withoutBrandScope()->whereIn('id', $keys)->get(['id', 'state']) as $admission) {
            $facts[$admission->id] = ['state' => $admission->state->value, 'checked_in' => false];
        }

        $standing = CheckIn::withoutBrandScope()
            ->whereIn('admission_id', array_keys($facts))
            ->where('direction', 'in')
            ->standing()
            ->distinct()
            ->pluck('admission_id');

        foreach ($standing as $admissionId) {
            $facts[(string) $admissionId]['checked_in'] = true;
        }

        return $facts;
    }
}
