<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * D-COM-34 (#597): the deposit (Pfand) is entered **gross**. A fixed gross
     * deposit — 0.25 EUR including VAT for a single-use bottle, § 31 VerpackG —
     * cannot be hit across quantities from a two-decimal net amount (0.21 net
     * × 100 = 24.99 EUR), so the operator now types the amount the buyer
     * pays and Commerce derives net and tax per order line from quantity ×
     * gross (`TaxCalculator`'s gross-entered line).
     *
     * The three columns are renamed rather than duplicated, so nothing reads
     * a gross amount out of a column called `deposit_net` — `products` and
     * `product_variants` (the editor's amounts) and `cart_lines` (the
     * per-unit snapshot an open cart was filled with). Order lines, invoices
     * and credit notes keep what they charged: they are documents.
     *
     * Existing values were entered net and become `round(net × (1 + rate), 2)`,
     * half-up, at the statutory rate of the product's tax class (a variant
     * has its product's class, a cart line its own snapshot): 0.21 net at
     * 19 % becomes 0.25, 0.50 at 7 % becomes 0.54. The rates are written out
     * here as they stand on the day of this migration (`GermanVat`), so a
     * later rate change in code cannot rewrite what this conversion did. An
     * explicit `0.00` on a variant ("no deposit on this size") stays `0.00`.
     * No released version carried deposits (F5a ships with 0.34.0), so only
     * development and staging data is converted.
     */
    private const array RATES = ['standard' => '19.00', 'reduced' => '7.00'];

    public function up(): void
    {
        foreach (['products', 'product_variants', 'cart_lines'] as $table) {
            Schema::table($table, function (Blueprint $blueprint): void {
                $blueprint->renameColumn('deposit_net', 'deposit_gross');
            });
        }

        $this->convert('products', toGross: true);
        $this->convert('cart_lines', toGross: true);
        $this->convertVariants(toGross: true);
    }

    public function down(): void
    {
        $this->convertVariants(toGross: false);
        $this->convert('cart_lines', toGross: false);
        $this->convert('products', toGross: false);

        foreach (['cart_lines', 'product_variants', 'products'] as $table) {
            Schema::table($table, function (Blueprint $blueprint): void {
                $blueprint->renameColumn('deposit_gross', 'deposit_net');
            });
        }
    }

    /**
     * A table whose rows carry their own tax class (`products`, and the
     * snapshot on `cart_lines`).
     */
    private function convert(string $table, bool $toGross): void
    {
        DB::table($table)
            ->whereNotNull('deposit_gross')
            ->select(['id', 'deposit_gross', 'tax_class'])
            ->orderBy('id')
            ->lazyById(500, 'id')
            ->each(function (stdClass $row) use ($table, $toGross): void {
                DB::table($table)->where('id', $row->id)->update([
                    'deposit_gross' => $this->converted((string) $row->deposit_gross, (string) $row->tax_class, $toGross),
                ]);
            });
    }

    /**
     * A variant has no tax class of its own: it sells at its product's.
     */
    private function convertVariants(bool $toGross): void
    {
        DB::table('product_variants')
            ->join('products', 'products.id', '=', 'product_variants.product_id')
            ->whereNotNull('product_variants.deposit_gross')
            ->select(['product_variants.id', 'product_variants.deposit_gross', 'products.tax_class'])
            ->orderBy('product_variants.id')
            ->lazyById(500, 'product_variants.id', 'id')
            ->each(function (stdClass $row) use ($toGross): void {
                DB::table('product_variants')->where('id', $row->id)->update([
                    'deposit_gross' => $this->converted((string) $row->deposit_gross, (string) $row->tax_class, $toGross),
                ]);
            });
    }

    /**
     * Net to gross (`up`) or back (`down`), half-up to cents.
     */
    private function converted(string $amount, string $taxClass, bool $toGross): string
    {
        if (! is_numeric($amount)) {
            return $amount;
        }

        $factor = bcadd('100', self::RATES[$taxClass] ?? self::RATES['standard'], 4);

        $value = $toGross
            ? bcdiv(bcmul($amount, $factor, 4), '100', 4)
            : bcdiv(bcmul($amount, '100', 4), $factor, 4);

        return bcround($value, 2);
    }
};
