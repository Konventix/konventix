<?php

declare(strict_types=1);

namespace Konventix\Commerce\Imports;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Konventix\Platform\Imports\ImportSummaryContributor;

final class CommerceImportSummary implements ImportSummaryContributor
{
    public function key(): string
    {
        return 'orders';
    }

    /**
     * The brand's imported (legacy-marked) orders: how many, their gross sum
     * and its split by payment provider, plus the invoices the brand holds
     * against them, which must be zero (#295).
     *
     * @return array{count: int, gross: string, byProvider: array<string, string>, invoices: int}
     */
    public function summarize(string $brandId, CarbonInterface $since): array
    {
        $orders = fn () => DB::table('orders')->where('brand_id', $brandId)->whereNotNull('legacy_source');

        $byProvider = [];
        $rows = DB::table('payments')
            ->join('orders', 'orders.id', '=', 'payments.order_id')
            ->where('orders.brand_id', $brandId)->whereNotNull('orders.legacy_source')
            ->where('payments.status', 'succeeded')
            ->orderBy('payments.provider')->groupBy('payments.provider')
            ->selectRaw('payments.provider as p, sum(payments.amount) as total')->get();
        foreach ($rows as $row) {
            $byProvider[(string) $row->p] = number_format((float) $row->total, 2, '.', '');
        }

        return [
            'count' => $orders()->count(),
            'gross' => number_format((float) $orders()->sum('total_gross'), 2, '.', ''),
            'byProvider' => $byProvider,
            'invoices' => DB::table('invoices')->where('brand_id', $brandId)
                ->whereIn('order_id', $orders()->select('id'))->count(),
        ];
    }
}
