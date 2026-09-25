<?php

declare(strict_types=1);

namespace Konventix\Commerce\Gdpr;

use Illuminate\Support\Facades\DB;
use Konventix\Commerce\Enums\CartLineKind;
use Konventix\Commerce\Events\CartLineRemoved;
use Konventix\Commerce\Models\Cart;
use Konventix\Commerce\Models\CartLine;
use Konventix\Commerce\Models\CreditNote;
use Konventix\Commerce\Models\Invoice;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\PaymentReversal;
use Konventix\Commerce\Models\ProductVariant;
use Konventix\Compliance\Enums\DeletionMode;
use Konventix\Compliance\Gdpr\GdprHandler;
use Konventix\Compliance\Gdpr\SubjectRef;

/**
 * Commerce's contribution to GDPR export and deletion (ADR-0044, ADR-0047).
 *
 * Export is by `orders.payer_user_id`, the column the settlement request
 * names, so nothing here reads Registration's tables (ADR-0004); Task 11
 * adds the subject's own carts alongside the orders, by the same
 * `payer_user_id`.
 *
 * Deletion erases nothing about an order, in either mode, and that is the
 * decision: an issued invoice is retained under § 147 AO (Art. 17(3)(b)
 * GDPR), the order it was issued for is the commercial fact behind it, and
 * the payer link stays because Identity tombstones the account row itself —
 * severing it here would make a retained invoice unfindable in a later
 * audit. This is about export, not erasure (ROADMAP "Known gaps", now
 * closed).
 *
 * An *open* cart is different: it holds no commercial fact yet, only a
 * reservation, so Task 11 deletes it for real — releasing a product line's
 * stock and emitting `CartLineRemoved` for a registration line exactly the
 * way `RemoveCartLine` does, `withoutBrandScope()` throughout since this
 * handler has no ambient brand context (`ExpireCarts`' own pattern, not a
 * reuse of the Action, which assumes a resolved brand). A `checked_out` or
 * `expired` cart is left alone: the former is already an order (the
 * retention case above), and the latter already released its own stock
 * through the sweep.
 *
 * A payment reversal (ADR-0057) is exported under the payment it reversed
 * (#189): its provider reference and the bank's reason code are the payer's
 * own transaction data (Art. 15 GDPR). It is loaded by the indexed
 * `order_id` and grouped strictly by `payment_id`, because an order can hold
 * several payment attempts and a reversal took money back from one of them;
 * a withdrawn dispute is exported too. It is kept on deletion for the
 * invoice's reason, and `delete()` never touches it. `fee_amount` is not
 * exported: the fee is the organizer's cost on their own provider statement
 * (ADR-0007), not data about the payer. A reversal whose payment row no
 * longer exists is not exported.
 */
final class CommerceGdprHandler implements GdprHandler
{
    public function module(): string
    {
        return 'commerce';
    }

    public function exportFor(SubjectRef $subject): array
    {
        if (! $subject->isAccountBacked()) {
            return [];
        }

        $subjectId = $subject->userId;

        $orders = Order::withoutBrandScope()
            ->where('payer_user_id', $subjectId)
            ->with('lines')
            ->orderBy('created_at')
            ->get();

        $orderIds = $orders->pluck('id')->all();

        $invoices = Invoice::withoutBrandScope()->whereIn('order_id', $orderIds)->orderBy('issued_on')->get()->groupBy('order_id');
        $payments = Payment::withoutBrandScope()->whereIn('order_id', $orderIds)->orderBy('created_at')->get()->groupBy('order_id');
        $creditNotes = CreditNote::withoutBrandScope()->whereIn('order_id', $orderIds)->orderBy('issued_on')->get()->groupBy('order_id');
        $reversals = PaymentReversal::withoutBrandScope()->whereIn('order_id', $orderIds)->orderBy('occurred_at')->get()->groupBy('payment_id');

        $carts = Cart::withoutBrandScope()
            ->where('payer_user_id', $subjectId)
            ->with('lines')
            ->orderBy('created_at')
            ->get();

        return [
            'orders' => $orders->map(fn (Order $order): array => [
                'id' => $order->getKey(),
                'settles_type' => $order->settles_type,
                'settles_id' => $order->settles_id,
                'status' => $order->status->value,
                'currency' => $order->currency,
                'total_net' => $order->total_net,
                'total_tax' => $order->total_tax,
                'total_gross' => $order->total_gross,
                'placed_at' => $order->created_at?->toIso8601String(),
                'paid_at' => $order->paid_at?->toIso8601String(),
                'lines' => $order->lines->map(fn ($line): array => [
                    'label' => $line->label,
                    'quantity' => $line->quantity,
                    'line_gross' => $line->line_gross,
                ])->all(),
                'invoices' => ($invoices[$order->getKey()] ?? collect())->map(fn (Invoice $invoice): array => [
                    'invoice_number' => $invoice->invoice_number,
                    'issued_on' => $invoice->issued_on->toDateString(),
                    'due_on' => $invoice->due_on->toDateString(),
                    'total_gross' => $invoice->total_gross,
                    'tax_treatment' => $invoice->tax_treatment->value,
                    'billing_party' => $invoice->billing_party->toArray(),
                ])->all(),
                'payments' => ($payments[$order->getKey()] ?? collect())->map(fn (Payment $payment): array => [
                    'provider' => $payment->provider,
                    'status' => $payment->status->value,
                    'amount' => $payment->amount,
                    'received_at' => $payment->received_at?->toIso8601String(),
                    'failed_at' => $payment->failed_at?->toIso8601String(),
                    'reversals' => ($reversals[$payment->getKey()] ?? collect())->map(fn (PaymentReversal $reversal): array => [
                        'kind' => $reversal->kind->value,
                        'status' => $reversal->status->value,
                        'amount' => $reversal->amount,
                        'currency' => $reversal->currency,
                        'provider_reference' => $reversal->provider_reference,
                        'reason_code' => $reversal->reason_code,
                        'occurred_at' => $reversal->occurred_at->toIso8601String(),
                        'finalized_at' => $reversal->finalized_at?->toIso8601String(),
                        'repay_due_on' => $reversal->repay_due_on?->toDateString(),
                    ])->values()->all(),
                ])->all(),
                'credit_notes' => ($creditNotes[$order->getKey()] ?? collect())->map(fn (CreditNote $note): array => [
                    'credit_note_number' => $note->credit_note_number,
                    'issued_on' => $note->issued_on->toDateString(),
                    'total_gross' => $note->total_gross,
                    'reason_code' => $note->reason_code,
                ])->all(),
            ])->all(),
            'carts' => $carts->map(fn (Cart $cart): array => [
                'id' => $cart->getKey(),
                'status' => $cart->status->value,
                'expires_at' => $cart->expires_at->toIso8601String(),
                'lines' => $cart->lines->map(fn (CartLine $line): array => [
                    'kind' => $line->kind->value,
                    'label' => $line->label,
                    'quantity' => $line->quantity,
                    'unit_amount_net' => $line->unit_amount_net,
                ])->all(),
            ])->all(),
        ];
    }

    /**
     * Orders and invoices stay untouched in both modes — see the class
     * docblock. An *open* cart is genuinely deleted: it holds a
     * reservation, not a commercial fact, so each of its lines is released
     * exactly `RemoveCartLine` would release it — a product line's stock,
     * a registration line's `CartLineRemoved` (which is what tells
     * Registration to give up the still-pending registration it was
     * holding, ADR-0047 point 3) — before the cart row itself is dropped.
     * A line inside #219's undo window is released here too: the raw read
     * below sees past `Cart::lines()`' `removed_at` filter, and an erasure
     * is the end of the window whether or not the buyer had made up their
     * mind.
     * `checked_out`/`expired` carts are left alone: one is already an
     * order, the other already released its stock through the sweep.
     */
    public function delete(SubjectRef $subject, DeletionMode $mode): void
    {
        if (! $subject->isAccountBacked()) {
            return;
        }

        $subjectId = $subject->userId;

        $openCarts = Cart::withoutBrandScope()
            ->where('payer_user_id', $subjectId)
            ->open()
            ->get();

        foreach ($openCarts as $cart) {
            DB::transaction(function () use ($cart): void {
                $lines = CartLine::withoutBrandScope()->where('cart_id', $cart->getKey())->get();

                foreach ($lines as $line) {
                    if ($line->kind === CartLineKind::Product) {
                        $variant = ProductVariant::withoutBrandScope()
                            ->whereKey($line->ref_id)
                            ->lockForUpdate()
                            ->first();

                        $variant?->releaseStock($line->quantity);

                        continue;
                    }

                    event(new CartLineRemoved(
                        cartId: $cart->getKey(),
                        brandId: $cart->brand_id,
                        kind: $line->kind->value,
                        refId: $line->ref_id,
                        requestKey: $line->request_key,
                        // The buyer's own click where #219's undo window
                        // was still open on this line, `now()` otherwise —
                        // the event reports when they decided, not when
                        // the erasure got to it.
                        removedAt: ($line->removed_at ?? now())->toIso8601String(),
                    ));
                }

                // FK cascade removes the (already-processed) line rows.
                $cart->delete();
            });
        }
    }
}
