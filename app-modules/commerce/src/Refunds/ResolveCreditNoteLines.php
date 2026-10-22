<?php

declare(strict_types=1);

namespace Konventix\Commerce\Refunds;

use Konventix\Commerce\Data\CalculatedLineData;
use Konventix\Commerce\Data\CreditedLineData;
use Konventix\Commerce\Data\CreditedLinesData;
use Konventix\Commerce\Data\CreditNoteLineSelectionData;
use Konventix\Commerce\Exceptions\CreditNoteExceedsInvoiceException;
use Konventix\Commerce\Exceptions\CreditNoteLineSelectionException;
use Konventix\Commerce\Models\CreditNoteLine;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Targets\ProductTargetProvider;
use Konventix\Commerce\Tax\TaxCalculator;

/**
 * Turns "these lines, these quantities" into the net, VAT and gross a
 * credit note will carry (#7, D-0.8.2-1) — and refuses the selection where
 * it cannot be honoured.
 *
 * **Why a selection and not a sum.** `IssueCreditNote` used to take a gross
 * amount and inherit the invoice's tax allocation. On an invoice that mixes
 * rates that is not a rounding nicety, it is a wrong VAT figure: crediting
 * the 7% line of a 19%/7% invoice produced the *invoice's* blended split,
 * and the document then stated a rate nobody had ever charged. There is no
 * way to recover the right answer from a gross alone, because the gross
 * does not say which line it came from. Naming the lines does.
 *
 * **Each line is computed, never allocated** — `TaxCalculator::lineAtRate()`
 * with the line's own `tax_rate`, which is a settlement-time snapshot
 * (ADR-0017). Not `TaxCalculator::calculate()`: that resolves a declared
 * `TaxClass` to *today's* statutory rate and today's treatment, and an
 * order credited next year must be credited at the rate it was charged at.
 * Rounding is the calculator's — per line, half-up to cents, then summed —
 * so the totals are exactly the sum of the printed lines and there is no
 * second policy to disagree with the first.
 *
 * **Two guards, both refusals.** A line that is not on this order is
 * rejected outright. A line whose remaining, uncredited quantity is smaller
 * than what was asked for is rejected too — not clamped to what is left:
 * the operator's mistake would otherwise become a legal document that
 * cannot be corrected afterwards (ADR-0031). The invoice-total guard lives
 * in `IssueCreditNote`, inside the transaction that draws the number; this
 * one is per line, and both are needed (see
 * `CreditNoteExceedsInvoiceException::forLine()`).
 *
 * Called twice per refund on purpose. `RefundOrder` calls it **before** the
 * provider, so a selection that cannot be credited never moves money;
 * `IssueCreditNote` calls it again inside the transaction that holds the
 * order lock, which is what makes the answer authoritative against a
 * concurrent second credit note.
 *
 * Escapes `BrandScope` explicitly (ADR-0010): a refund is made from the
 * operator host, which resolves no brand, and an unescaped relation read
 * would silently come back empty (`.ai/rules/app-modules-src.md`).
 *
 * **A discounted line is credited pro rata** (spec §7, ADR-0079). `line_net`
 * is what the line charged after its coupon allowance; crediting k of its n
 * units credits `line_net × k ÷ n`, rounded half-up and cumulatively (each
 * note carries `round(total × (credited + k) ÷ n)` minus what earlier notes
 * took, so no partial note is ever negative), and the credit that
 * reaches the last uncredited unit takes exactly what is left — of the net,
 * of the VAT and of the allowance — from the ledger
 * (`CreditNoteLine::creditedTotalsFor()`). The credits of a line therefore
 * sum to its `line_net`, `line_tax` and `discount_net` to the cent, and the
 * invoice's gross guard never trips on a rounding cent. For an undiscounted
 * line (`discount_net` 0) the credit is `unit × k` through `lineAtRate()`,
 * exactly as before coupons, so a 4-decimal unit price never grows a phantom
 * allowance. The unit price printed stays the list price (BT-146).
 *
 * **A deposit goes back with its goods** (D-COM-26). Crediting k units of a
 * product line that was sold with a deposit line credits k units of that
 * Pfand line too, in the same credit note and at its own snapshotted rate: the
 * operator picks the goods and the deposit follows, so a refund can never
 * leave the buyer's deposit behind (or take it twice — the amount is capped
 * at what the deposit line has left, and a pick that already names the
 * deposit line is not doubled, the larger of the two counts). Picking only
 * the deposit line is still possible: a deposit given back on its own.
 * Both callers of `handle()` get the same expansion, so the amount the
 * provider is asked for and the credit note's lines agree. **A deposit line
 * is credited on its gross** (D-COM-34): it was charged as quantity × the
 * deposit including VAT, so k units credit `round(gross × through ÷ n)`
 * cumulatively — exactly k × the deposit — and the VAT share the same way,
 * the net the difference; the last unit takes the rest, as for every line.
 */
final class ResolveCreditNoteLines
{
    public function __construct(private readonly TaxCalculator $taxCalculator) {}

    /**
     * @param  list<CreditNoteLineSelectionData>  $selection
     *
     * @throws CreditNoteLineSelectionException
     * @throws CreditNoteExceedsInvoiceException
     */
    public function handle(Order $order, array $selection): CreditedLinesData
    {
        $wanted = $this->withTheirDeposits($order, $this->unitsPerLine($order, $selection));

        /** @var array<string, OrderLine> $lines */
        $lines = OrderLine::withoutBrandScope()
            ->where('order_id', $order->getKey())
            ->whereIn('id', array_keys($wanted))
            ->orderBy('position')
            ->get()
            ->keyBy('id')
            ->all();

        foreach (array_keys($wanted) as $orderLineId) {
            if (! isset($lines[$orderLineId])) {
                throw CreditNoteLineSelectionException::unknownLine($orderLineId, (string) $order->getKey());
            }
        }

        $alreadyCredited = CreditNoteLine::creditedTotalsFor($order->brand_id, array_keys($wanted));

        $credited = [];
        $totalNet = '0.00';
        $totalTax = '0.00';

        // `$lines` is ordered by `position`, so the document reads in the
        // invoice's own order however the caller sorted its selection.
        foreach ($lines as $orderLineId => $line) {
            $quantity = $wanted[$orderLineId];
            $credit = $alreadyCredited[$orderLineId] ?? self::NOTHING_CREDITED;

            if ($quantity > $line->quantity - $credit['quantity']) {
                throw CreditNoteExceedsInvoiceException::forLine($line->label, $quantity, $credit['quantity'], $line->quantity);
            }

            $calculated = $this->creditFor($line, $quantity, $credit);

            $credited[] = new CreditedLineData(
                orderLineId: $orderLineId,
                position: $line->position,
                label: $line->label,
                quantity: $quantity,
                unitAmountNet: $calculated->unitAmountNet,
                taxClass: $calculated->taxClass,
                taxRate: $calculated->taxRate,
                lineNet: $calculated->lineNet,
                lineTax: $calculated->lineTax,
                lineGross: $calculated->lineGross,
                discountNet: $calculated->discountNet,
            );

            $totalNet = bcadd($totalNet, $calculated->lineNet, 2);
            $totalTax = bcadd($totalTax, $calculated->lineTax, 2);
        }

        return new CreditedLinesData(
            lines: $credited,
            totalNet: $totalNet,
            totalTax: $totalTax,
            totalGross: bcadd($totalNet, $totalTax, 2),
        );
    }

    /** @var array{quantity: int, net: numeric-string, tax: numeric-string, discount: numeric-string} */
    private const array NOTHING_CREDITED = ['quantity' => 0, 'net' => '0.00', 'tax' => '0.00', 'discount' => '0.00'];

    /**
     * The rule for one line, without the over-credit guard — what
     * `RefundUnitsOnRegistrationQuantityReduced` states in its audit entry and
     * its operator notice before `RefundOrder` runs the guarded `handle()`.
     */
    public function previewLine(OrderLine $line, int $units): CalculatedLineData
    {
        $credited = CreditNoteLine::creditedTotalsFor($line->brand_id, [(string) $line->getKey()]);

        return $this->creditFor($line, $units, $credited[(string) $line->getKey()] ?? self::NOTHING_CREDITED);
    }

    /**
     * @param  array{quantity: int, net: numeric-string, tax: numeric-string, discount: numeric-string}  $credited  what earlier notes took
     */
    private function creditFor(OrderLine $line, int $units, array $credited): CalculatedLineData
    {
        $unit = (string) $line->unit_amount_net;
        $rate = (string) $line->tax_rate;

        // The credit that reaches the last uncredited unit takes the rest.
        if ($line->quantity <= $credited['quantity'] + $units) {
            $net = bcsub((string) $line->line_net, $credited['net'], 2);
            $tax = bcsub((string) $line->line_tax, $credited['tax'], 2);

            return new CalculatedLineData(
                label: $line->label,
                quantity: $units,
                unitAmountNet: $unit,
                taxClass: $line->tax_class,
                taxRate: $rate,
                lineNet: $net,
                lineTax: $tax,
                lineGross: bcadd($net, $tax, 2),
                discountNet: bcsub((string) $line->discount_net, $credited['discount'], 2),
            );
        }

        $through = $credited['quantity'] + $units;

        // A deposit line is entered gross (D-COM-34): its credit is the
        // gross share — `round(line gross × (credited + k) ÷ n)`, which for a
        // line of n × the deposit is exactly k × the deposit — and the VAT
        // share the same way (cumulative, so never below zero), the net the
        // rest. A unit price times the units would hand back 0.21 net + 0.04
        // VAT per 0.25 bottle — 99 of them credited at 24.74 where the buyer
        // paid 24.75.
        if ($line->settles_kind === OrderLine::KIND_DEPOSIT) {
            $gross = bcsub(
                $this->cumulative((string) $line->line_gross, $through, $line->quantity),
                bcadd($credited['net'], $credited['tax'], 2),
                2,
            );
            $tax = bcsub($this->cumulative((string) $line->line_tax, $through, $line->quantity), $credited['tax'], 2);
            $net = bcsub($gross, $tax, 2);

            return new CalculatedLineData(
                label: $line->label,
                quantity: $units,
                unitAmountNet: $unit,
                taxClass: $line->tax_class,
                taxRate: $rate,
                lineNet: $net,
                lineTax: $tax,
                lineGross: $gross,
                discountNet: '0.00',
            );
        }

        // An undiscounted line credits as it always did: the unit price times
        // the units, through the one rounding point. No allowance, so no
        // phantom cent from a 4-decimal unit price.
        if (bccomp((string) $line->discount_net, '0', 2) === 0) {
            return $this->taxCalculator->lineAtRate(
                label: $line->label,
                quantity: $units,
                unitAmountNet: $unit,
                taxClass: $line->tax_class,
                taxRate: $rate,
            );
        }

        // A discounted line credits cumulatively: the credited total after this
        // note is `round(total × (credited + k) ÷ n)`, and this note carries
        // the difference to what earlier notes took. Each note's rounding error
        // is therefore the difference of two bounded errors; none can go
        // negative, and the last credit's remainder rule lands on the ledger.
        $net = bcsub($this->cumulative((string) $line->line_net, $through, $line->quantity), $credited['net'], 2);
        $tax = bcsub($this->cumulative((string) $line->line_tax, $through, $line->quantity), $credited['tax'], 2);

        return new CalculatedLineData(
            label: $line->label,
            quantity: $units,
            unitAmountNet: $unit,
            taxClass: $line->tax_class,
            taxRate: $rate,
            lineNet: $net,
            lineTax: $tax,
            lineGross: bcadd($net, $tax, 2),
            discountNet: bcsub($this->cumulative((string) $line->discount_net, $through, $line->quantity), $credited['discount'], 2),
        );
    }

    /**
     * `round(total × through ÷ quantity)`, bcmath at the calculator's scale,
     * half-up to cents.
     *
     * @param  numeric-string  $total
     * @return numeric-string
     */
    private function cumulative(string $total, int $through, int $quantity): string
    {
        return bcround(
            bcdiv(bcmul($total, (string) $through, TaxCalculator::SCALE), (string) $quantity, TaxCalculator::SCALE),
            2,
        );
    }

    /**
     * Adds, for every picked product line that was sold with a deposit, the
     * same number of units of its deposit line (D-COM-26) — capped at what
     * the deposit line has left to credit, and never lower than what the
     * operator already picked on it.
     *
     * @param  array<string, int>  $wanted  order line id => units
     * @return array<string, int>
     */
    private function withTheirDeposits(Order $order, array $wanted): array
    {
        $goods = OrderLine::withoutBrandScope()
            ->where('order_id', $order->getKey())
            ->where('settles_kind', ProductTargetProvider::KIND_PRODUCT)
            ->whereIn('id', array_keys($wanted))
            ->get();

        if ($goods->isEmpty()) {
            return $wanted;
        }

        /** @var array<string, OrderLine> $deposits settles_ref (the variant id) => its deposit line */
        $deposits = OrderLine::withoutBrandScope()
            ->where('order_id', $order->getKey())
            ->where('settles_kind', OrderLine::KIND_DEPOSIT)
            ->whereIn('settles_ref', $goods->pluck('settles_ref')->all())
            ->get()
            ->keyBy('settles_ref')
            ->all();

        if ($deposits === []) {
            return $wanted;
        }

        $credited = CreditNoteLine::creditedTotalsFor($order->brand_id, array_values(array_map(
            static fn (OrderLine $line): string => (string) $line->getKey(),
            $deposits,
        )));

        foreach ($goods as $line) {
            $deposit = $deposits[$line->settles_ref] ?? null;

            if ($deposit === null) {
                continue;
            }

            $depositId = (string) $deposit->getKey();
            $left = $deposit->quantity - ($credited[$depositId]['quantity'] ?? 0);
            $follows = min($wanted[(string) $line->getKey()], max(0, $left));

            if ($follows > ($wanted[$depositId] ?? 0)) {
                $wanted[$depositId] = $follows;
            }
        }

        return $wanted;
    }

    /**
     * The selection collapsed to one entry per order line.
     *
     * A caller naming the same line twice means one credited line of the
     * summed quantity, not two rows for the same position on one document —
     * the quantities are what is being asked for, and the document prints
     * the line once. Nothing is dropped, so no amount goes missing in the
     * collapse.
     *
     * @param  list<CreditNoteLineSelectionData>  $selection
     * @return array<string, int>
     */
    private function unitsPerLine(Order $order, array $selection): array
    {
        if ($selection === []) {
            throw CreditNoteLineSelectionException::empty((string) $order->getKey());
        }

        $wanted = [];

        foreach ($selection as $picked) {
            if ($picked->quantity < 1) {
                throw CreditNoteLineSelectionException::nonPositiveQuantity($picked->orderLineId, $picked->quantity);
            }

            $wanted[$picked->orderLineId] = ($wanted[$picked->orderLineId] ?? 0) + $picked->quantity;
        }

        return $wanted;
    }
}
