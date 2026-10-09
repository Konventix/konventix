<?php

declare(strict_types=1);

namespace Konventix\Commerce\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Konventix\Commerce\Models\Product;
use Konventix\Commerce\Settlement\OfferedSettlementAccounts;
use Konventix\Platform\Models\Brand;

/**
 * ADR-0081 point 3, the rollout check: every brand a payer could not check
 * out at — no hosted, bank-transfer or on-site account on offer — with what
 * it sells, so the operator connects an account (or accepts the result)
 * before 0.23.0 goes out. Read-only.
 */
final class BrandsWithoutPayment extends Command
{
    protected $signature = 'commerce:brands-without-payment';

    protected $description = 'List brands without any payer-selectable settlement account (ADR-0081)';

    public function handle(OfferedSettlementAccounts $offered): int
    {
        $since = now()->subDays(90);
        $rows = [];

        foreach (Brand::query()->orderBy('name')->get() as $brand) {
            $brandId = (string) $brand->getKey();

            if ($offered->forBrand($brandId)->isNotEmpty()) {
                continue;
            }

            $rows[] = [
                $brand->name,
                $brandId,
                Product::withoutBrandScope()->where('brand_id', $brandId)->published()->count(),
                DB::table('cart_lines')->where('brand_id', $brandId)->where('kind', 'registration')->where('created_at', '>=', $since)->count(),
                DB::table('orders')->where('brand_id', $brandId)->where('settles_type', 'registration')->where('created_at', '>=', $since)->count(),
            ];
        }

        $this->table(['Brand', 'Id', 'Published products', 'Registration cart lines (90 d)', 'Registration orders (90 d)'], $rows);

        return self::SUCCESS;
    }
}
