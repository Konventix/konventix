<?php

declare(strict_types=1);

namespace Konventix\Commerce\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Konventix\Commerce\Database\Factories\CreditNoteLineFactory;
use Konventix\Commerce\Enums\TaxClass;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * One credited line of a credit note (#7, D-0.8.2-1): which invoice line,
 * how many units of it, and the net/tax/gross that quantity came to at the
 * line's own snapshotted rate.
 *
 * A snapshot, like everything else a credit note carries (ADR-0031): the
 * label and the rate are copied at issuance so the document re-renders
 * identically after the order line has been repriced, relabelled or the
 * statutory rate has moved.
 *
 * It is also the credited-quantity ledger — `creditedQuantityFor()` is the
 * read that makes "this line is already fully credited" refusable while the
 * invoice's total still has room.
 *
 * @property string $id
 * @property string $brand_id
 * @property string $credit_note_id
 * @property string $order_line_id
 * @property int $position
 * @property string $label
 * @property int $quantity
 * @property numeric-string $unit_amount_net
 * @property numeric-string $discount_net
 * @property TaxClass $tax_class
 * @property numeric-string $tax_rate
 * @property numeric-string $line_net
 * @property numeric-string $line_tax
 * @property numeric-string $line_gross
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class CreditNoteLine extends Model
{
    use BelongsToBrand;

    /** @use HasFactory<CreditNoteLineFactory> */
    use HasFactory, HasUlids;

    /**
     * ADR-0079: the credited units' share of the order line's discount —
     * Task 7 writes it; zero for every older line.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'discount_net' => '0.00',
    ];

    protected $fillable = [
        'credit_note_id',
        'order_line_id',
        'position',
        'label',
        'quantity',
        'unit_amount_net',
        'discount_net',
        'tax_class',
        'tax_rate',
        'line_net',
        'line_tax',
        'line_gross',
    ];

    /**
     * How many units of each of these order lines earlier credit notes have
     * already credited, keyed by `order_line_id` (#7's per-line half of the
     * third acceptance criterion).
     *
     * `withoutBrandScope()` scoped to the caller's own brand is ADR-0010's
     * named escape hatch: a refund is made from the operator host, which
     * resolves no brand, and a relation read would silently come back empty
     * there (`.ai/rules/app-modules-src.md`).
     *
     * `$base` is an already-scoped builder (the console Query's) to run the
     * sum on; the brand pin applies either way.
     *
     * @param  list<string>  $orderLineIds
     * @param  Builder<self>|null  $base
     * @return array<string, int>
     */
    public static function creditedQuantitiesFor(string $brandId, array $orderLineIds, ?Builder $base = null): array
    {
        if ($orderLineIds === []) {
            return [];
        }

        /** @var array<string, int> $credited */
        $credited = ($base ?? self::withoutBrandScope())
            ->where('brand_id', $brandId)
            ->whereIn('order_line_id', $orderLineIds)
            ->selectRaw('order_line_id, sum(quantity) as credited')
            ->groupBy('order_line_id')
            ->pluck('credited', 'order_line_id')
            ->map(fn (mixed $quantity): int => (int) $quantity)
            ->all();

        return $credited;
    }

    /**
     * What earlier credit notes already credited of each order line — units,
     * net, VAT and allowance share — keyed by `order_line_id` (spec §7). The
     * credit that reaches a line's last unit takes exactly what is left of
     * each, so a discounted line's credits sum to what it charged. Same
     * brand-scoped escape hatch as `creditedQuantitiesFor()`.
     *
     * @param  list<string>  $orderLineIds
     * @return array<string, array{quantity: int, net: numeric-string, tax: numeric-string, discount: numeric-string}>
     */
    public static function creditedTotalsFor(string $brandId, array $orderLineIds): array
    {
        if ($orderLineIds === []) {
            return [];
        }

        $totals = [];

        $rows = self::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->whereIn('order_line_id', $orderLineIds)
            ->selectRaw('order_line_id, sum(quantity) as credited_quantity, sum(line_net) as credited_net, sum(line_tax) as credited_tax, sum(discount_net) as credited_discount')
            ->groupBy('order_line_id')
            ->toBase()
            ->get();

        foreach ($rows as $row) {
            $totals[(string) $row->order_line_id] = [
                'quantity' => (int) $row->credited_quantity,
                'net' => self::money($row->credited_net),
                'tax' => self::money($row->credited_tax),
                'discount' => self::money($row->credited_discount),
            ];
        }

        return $totals;
    }

    /**
     * A summed decimal column as a two-place decimal string.
     *
     * @return numeric-string
     */
    private static function money(mixed $sum): string
    {
        return is_numeric($sum) ? bcadd((string) $sum, '0', 2) : '0.00';
    }

    /**
     * @return BelongsTo<CreditNote, $this>
     */
    public function creditNote(): BelongsTo
    {
        return $this->belongsTo(CreditNote::class);
    }

    /**
     * @return BelongsTo<OrderLine, $this>
     */
    public function orderLine(): BelongsTo
    {
        return $this->belongsTo(OrderLine::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'quantity' => 'integer',
            'tax_class' => TaxClass::class,
            'unit_amount_net' => 'decimal:2',
            'discount_net' => 'decimal:2',
            'tax_rate' => 'decimal:2',
            'line_net' => 'decimal:2',
            'line_tax' => 'decimal:2',
            'line_gross' => 'decimal:2',
        ];
    }

    protected static function newFactory(): CreditNoteLineFactory
    {
        return CreditNoteLineFactory::new();
    }
}
