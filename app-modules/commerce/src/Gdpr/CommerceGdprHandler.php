<?php

declare(strict_types=1);

namespace Konventix\Commerce\Gdpr;

use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Konventix\Commerce\Actions\Concerns\AdjustsVariantStockLast;
use Konventix\Commerce\Enums\CartLineKind;
use Konventix\Commerce\Enums\CouponRedemptionState;
use Konventix\Commerce\Events\CartLineRemoved;
use Konventix\Commerce\Models\Cart;
use Konventix\Commerce\Models\CartCouponCode;
use Konventix\Commerce\Models\CartLine;
use Konventix\Commerce\Models\Coupon;
use Konventix\Commerce\Models\CouponCode;
use Konventix\Commerce\Models\CouponRedemption;
use Konventix\Commerce\Models\CreditNote;
use Konventix\Commerce\Models\Invoice;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\PaymentReversal;
use Konventix\Compliance\Enums\DeletionMode;
use Konventix\Compliance\Gdpr\GdprHandler;
use Konventix\Compliance\Gdpr\SubjectRef;
use Konventix\Platform\Models\Scopes\BrandScope;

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
 *
 * Coupons (#440, coupons spec §12): personal codes and redemptions are
 * exported beside the orders, each order line with its `discount_net`. A
 * redemption with an order is part of that order and is kept with it, under
 * the same payer link and for the same reason. A redemption with no order
 * that was already released is no commercial fact and is deleted; an
 * order-less *reservation* is kept — it pins a discount on a registration
 * Registration's own erasure keeps (it scrubs billing fields, it does not
 * end the registration), and the order placed for it must still find it.
 * A personal code no redemption refers to any more is deleted, with any
 * `cart_coupon_codes` row still naming it.
 */
final class CommerceGdprHandler implements GdprHandler
{
    use AdjustsVariantStockLast;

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

        // The export job runs scoped to the brand the request was filed on
        // (#477), and an eager load re-applies BrandScope on the related
        // model: unscope the lines too, or another brand's order and cart
        // export with none.
        $unscoped = static fn ($query) => $query->withoutGlobalScope(BrandScope::class);

        $orders = Order::withoutBrandScope()
            ->where('payer_user_id', $subjectId)
            ->with(['lines' => $unscoped])
            ->orderBy('created_at')
            ->get();

        $orderIds = $orders->pluck('id')->all();

        $invoices = Invoice::withoutBrandScope()->whereIn('order_id', $orderIds)->orderBy('issued_on')->get()->groupBy('order_id');
        $payments = Payment::withoutBrandScope()->whereIn('order_id', $orderIds)->orderBy('created_at')->get()->groupBy('order_id');
        $creditNotes = CreditNote::withoutBrandScope()->whereIn('order_id', $orderIds)->orderBy('issued_on')->get()->groupBy('order_id');
        $reversals = PaymentReversal::withoutBrandScope()->whereIn('order_id', $orderIds)->orderBy('occurred_at')->get()->groupBy('payment_id');

        $carts = Cart::withoutBrandScope()
            ->where('payer_user_id', $subjectId)
            ->with(['lines' => $unscoped])
            ->orderBy('created_at')
            ->get();

        $couponCodes = CouponCode::withoutBrandScope()
            ->where('owner_user_id', $subjectId)
            ->orderBy('created_at')
            ->get();

        $redemptions = CouponRedemption::withoutBrandScope()
            ->where('payer_user_id', $subjectId)
            ->orderBy('created_at')
            ->get();

        // Read on their own, not through the relations: the subject's rows
        // span the operator's brands (ADR-0050), and an eager load is
        // narrowed to whichever brand happens to be in context.
        $coupons = Coupon::withoutBrandScope()
            ->whereIn('id', $couponCodes->pluck('coupon_id')->merge($redemptions->pluck('coupon_id'))->unique()->values())
            ->get()
            ->keyBy('id');

        $redeemedCodes = CouponCode::withoutBrandScope()
            ->whereIn('id', $redemptions->pluck('coupon_code_id')->unique()->values())
            ->pluck('code', 'id');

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
                    'discount_net' => $line->discount_net,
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
                    // D-COM-26: the deposit per unit, VAT included (D-COM-34), the line was created with.
                    'deposit_gross' => $line->deposit_gross,
                ])->all(),
            ])->all(),
            'coupon_codes' => $couponCodes->map(fn (CouponCode $code): array => [
                'code' => $code->code,
                'coupon' => $coupons->get($code->coupon_id)?->name,
                'valid_until' => $coupons->get($code->coupon_id)?->ends_at?->toIso8601String(),
                'issued_at' => $code->created_at?->toIso8601String(),
                'disabled_at' => $code->disabled_at?->toIso8601String(),
            ])->all(),
            'coupon_redemptions' => $redemptions->map(fn (CouponRedemption $redemption): array => [
                'coupon' => $coupons->get($redemption->coupon_id)?->name,
                'code' => $redeemedCodes->get($redemption->coupon_code_id),
                'state' => $redemption->state->value,
                'order_id' => $redemption->order_id,
                'registration_id' => $redemption->registration_id,
                'discount_gross' => $redemption->discount_gross,
                'currency' => $redemption->currency,
                'reserved_at' => $redemption->created_at?->toIso8601String(),
                'spent_at' => $redemption->spent_at?->toIso8601String(),
                'released_at' => $redemption->released_at?->toIso8601String(),
                'released_reason' => $redemption->released_reason,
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
                // Cart first, then variants in id order (0.24.2 global order).
                Cart::withoutBrandScope()->whereKey($cart->getKey())->lockForUpdate()->first();

                $lines = CartLine::withoutBrandScope()->where('cart_id', $cart->getKey())->get();

                /** @var array<string, int> $released */
                $released = [];

                foreach ($lines as $line) {
                    if ($line->kind === CartLineKind::Product) {
                        $released[$line->ref_id] = ($released[$line->ref_id] ?? 0) + $line->quantity;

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

                ksort($released);

                foreach ($released as $variantId => $quantity) {
                    $this->releaseVariantStockLast((string) $variantId, $quantity);
                }

                // FK cascade removes the (already-processed) line rows.
                $cart->delete();
            });
        }

        $this->forgetCoupons($subjectId);
    }

    /**
     * #440: see the class docblock — order-less released uses go, then the
     * personal codes nothing refers to any more; everything an order or a
     * pending registration still holds stays. Idempotent.
     */
    private function forgetCoupons(string $subjectId): void
    {
        DB::transaction(function () use ($subjectId): void {
            CouponRedemption::withoutBrandScope()
                ->where('payer_user_id', $subjectId)
                ->whereNull('order_id')
                ->where('state', CouponRedemptionState::Released->value)
                ->delete();

            $unused = CouponCode::withoutBrandScope()
                ->where('owner_user_id', $subjectId)
                ->whereNotExists(static fn (QueryBuilder $redemptions): QueryBuilder => $redemptions
                    ->select(DB::raw('1'))
                    ->from('coupon_redemptions')
                    ->whereColumn('coupon_redemptions.coupon_code_id', 'coupon_codes.id'))
                ->pluck('id')
                ->all();

            if ($unused === []) {
                return;
            }

            CartCouponCode::withoutBrandScope()->whereIn('coupon_code_id', $unused)->delete();
            CouponCode::withoutBrandScope()->whereIn('id', $unused)->delete();
        });
    }
}
