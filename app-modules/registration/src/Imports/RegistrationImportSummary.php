<?php

declare(strict_types=1);

namespace Konventix\Registration\Imports;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Konventix\Platform\Imports\ImportSummaryContributor;

final class RegistrationImportSummary implements ImportSummaryContributor
{
    public function key(): string
    {
        return 'registrations';
    }

    /**
     * The brand's registrations by status and payment status, and its quotas'
     * ledger: what the import consumed is what the operator checks against the
     * source's ticket counts.
     *
     * @return array{byStatus: array<string, int>, byPaymentStatus: array<string, int>, quotas: list<array{name: string, capacity: int, consumed: int}>}
     */
    public function summarize(string $brandId, CarbonInterface $since): array
    {
        $registrations = fn () => DB::table('registrations')->where('brand_id', $brandId);

        return [
            'byStatus' => $this->counts($registrations()->groupBy('status')->selectRaw('status as k, count(*) as n')->pluck('n', 'k')->all()),
            'byPaymentStatus' => $this->counts($registrations()->groupBy('payment_status')->selectRaw('payment_status as k, count(*) as n')->pluck('n', 'k')->all()),
            'quotas' => array_values(DB::table('quotas')->where('brand_id', $brandId)->orderBy('name')->orderBy('id')->get(['name', 'capacity', 'consumed'])
                ->map(fn (object $q): array => ['name' => (string) $q->name, 'capacity' => (int) $q->capacity, 'consumed' => (int) $q->consumed])
                ->all()),
        ];
    }

    /**
     * @param  array<array-key, mixed>  $rows
     * @return array<string, int>
     */
    private function counts(array $rows): array
    {
        $counts = [];

        foreach ($rows as $key => $count) {
            $counts[(string) $key] = (int) $count;
        }

        ksort($counts);

        return $counts;
    }
}
