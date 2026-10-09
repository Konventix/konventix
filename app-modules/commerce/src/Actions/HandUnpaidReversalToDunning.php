<?php

declare(strict_types=1);

namespace Konventix\Commerce\Actions;

use BackedEnum;
use Illuminate\Support\Facades\Log;
use Konventix\Commerce\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Models\Invoice;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\PaymentReversal;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * An unpaid reversal whose admission was already used is not cancelled
 * (ADR-0057 point 4): what the payer owes is a receivable, and the invoice
 * enters the dunning ladder as of the deadline it missed, not as of today —
 * the days-overdue thresholds (`RaiseDunningLevel::LEVEL_THRESHOLDS`) should
 * count from when the money was due back. `commerce:cancel-unpaid-reversals`
 * dispatches this as `commerce:cancel-unpaid-reversals`; it used to write the
 * invoice itself.
 *
 * **Written over whatever stood there (#196).** `overdue_at` has two authors
 * — this Action and `RaiseDunningLevel`, which stamps `now()` the first time
 * it finds an invoice past its due date — and an invoice that had already
 * been dunned before it was paid online kept that first date. The payer then
 * held a reversal mail promising seven days while the next morning's sweep
 * counted them as long overdue and raised the ladder. The repayment deadline
 * is the later fact about the same debt, so it wins; re-running writes the
 * same `repay_due_on` again, which is why overwriting stays idempotent.
 *
 * The ladder goes back to zero with the date (review nit 9): a fresh deadline
 * that resumed at the old level would skip its own first reminder and open
 * with the step the previous, unrelated overdue period had reached.
 * `overdue_at` stays non-null throughout, so `InvoiceOverdue` is still
 * emitted once per invoice and this is not a second "went overdue"
 * announcement.
 *
 * Every read escapes BrandScope explicitly (ADR-0010): the sweep runs where
 * no brand is resolved from a host.
 */
final class HandUnpaidReversalToDunning implements AuthorizesRows, AuthorizingAction
{
    use ChecksConsoleBrand;

    public static function capability(): BackedEnum
    {
        return Permission::RunDunning;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, $arguments);
    }

    /**
     * @return Invoice|null the invoice put on the ladder; null when the order has none (or the reversal no deadline)
     */
    public function handle(Order $order, PaymentReversal $reversal): ?Invoice
    {
        $invoice = Invoice::withoutBrandScope()
            ->where('brand_id', $order->brand_id)
            ->where('order_id', $order->id)
            ->latest('issued_on')
            ->first();

        if ($invoice === null || $reversal->repay_due_on === null) {
            return null;
        }

        $invoice->forceFill([
            'overdue_at' => $reversal->repay_due_on,
            'dunning_level' => 0,
            'dunning_raised_at' => null,
        ])->save();

        Log::info('Unpaid reversal left as a receivable: the admission was already used (ADR-0057 point 4).', [
            'order_id' => $order->id,
            'brand_id' => $order->brand_id,
            'invoice_id' => $invoice->id,
            'repay_due_on' => $reversal->repay_due_on->toDateString(),
        ]);

        return $invoice;
    }
}
