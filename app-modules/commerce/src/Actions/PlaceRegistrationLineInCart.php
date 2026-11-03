<?php

declare(strict_types=1);

namespace Konventix\Commerce\Actions;

use BackedEnum;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Konventix\Commerce\Actions\Concerns\LocksTheCartBeforeItsLines;
use Konventix\Commerce\Enums\CartLineKind;
use Konventix\Commerce\Enums\CartStatus;
use Konventix\Commerce\Enums\CouponRedemptionState;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Events\RegistrationLinePlacedInCart;
use Konventix\Commerce\Exceptions\SaleWindowClosedException;
use Konventix\Commerce\Models\Cart;
use Konventix\Commerce\Models\CartCouponCode;
use Konventix\Commerce\Models\CartLine;
use Konventix\Commerce\Models\CouponCode;
use Konventix\Commerce\Models\CouponRedemption;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\OrderLineDiscount;
use Konventix\Commerce\Orders\AbandonedCheckouts;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;
use Throwable;

/**
 * A registration joins the cart by submitting first (ADR-0047 point 3): an
 * `instant` settlement request lands in the registrant's open cart as one
 * line instead of placing an order — the registration row already exists
 * and already holds its own quota, only where the money settles changes.
 *
 * A registration always settles as one line, however many priced lines its
 * settlement request carried: `label` is the first line's label,
 * `tax_class` the first line's class — the cart shows "your registration",
 * not an itemised breakdown Registration never asked for.
 *
 * The *quantity* comes from the request (bugfix round 2026-09-21, Task 19):
 * a registration may now buy N units, and `unit_amount_net` stays the price
 * of one so the cart reads "3 × 50,00" and the totals multiply the way they
 * do for a product line. That only works while every request line agrees on
 * the quantity, which is the shape Registration sends — one line at the
 * registration's own quantity, or an amendment's lines. Where they disagree
 * the line falls back to the old shape, quantity one at the summed total:
 * the money is identical either way, and inventing a per-unit price by
 * dividing would not be.
 *
 * `ChangeCartLineQuantity` still refuses this line. The quantity is the
 * registration's own fact, fixed at submission, and the registration holds
 * exactly that many quota units — changing it in the cart would move the
 * money without moving the hold.
 *
 * #218 (#216 draft i, fix round 1): the request may carry the type's sales
 * window as two nullable ISO-8601 instants, and **this is the only place
 * Commerce enforces it**. Null means "not window-bound", which is what
 * Registration sends for a waitlist conversion, a confirmation after
 * approval and a priced amendment — it is the authority on who may register,
 * and this Action never second-guesses it. A window that is present and not
 * open is a fresh sale arriving too early or too late, and it is refused:
 * the registrant is at the form right now and gets told.
 *
 * The refusal sits *after* the idempotency lookup on purpose. A replay of a
 * request whose line already exists returns that line whatever the clock
 * says; the line was placed while the sale was open and refusing it now would
 * contradict the promise below. That ordering also puts the refusal below
 * `OpenCart::handle()`, which may create the cart row a refused request then
 * never fills (fix round 2, review finding N5): the lookup needs the cart, so
 * the two cannot both come first. It is harmless as called — the throw
 * propagates into the emitting Action's own `DB::transaction`, which rolls
 * the cart back with everything else — and only a caller outside a
 * transaction could leave an empty cart behind. Reordering would mean
 * splitting `OpenCart::handle()` into a find and a create, which is a larger
 * change than an unreachable stray row is worth.
 *
 * The window is also snapshotted onto the line, normalized to UTC first
 * (Eloquent's `datetime` cast stores an offset-bearing string by its
 * wall-clock digits). It is kept for audit only — nothing renders it, and
 * the checkout does not re-check it; see `PlaceOrderFromCart`. The window
 * this Action itself enforces is the one on the *event*, read off the
 * unsaved probe below, never off a persisted column.
 *
 * The type's payment methods, its pre-selected default and its payment terms
 * (ADR-0091 point 5, D-COM-39) are snapshotted onto the line the same way:
 * Commerce never reads the type, so what the request carried is what the
 * line allows from then on, and `PlaceOrderFromCart` copies it to the order
 * line. A null list is no narrowing. Nothing here acts on them; the offer
 * does (#618).
 *
 * Announces itself with `RegistrationLinePlacedInCart` on the placement
 * that actually creates the line — never on the idempotent replay, which
 * has nothing new to tell anyone. Registration listens for it so its
 * confirmation mail can name the cart and the hold's deadline (#210);
 * ADR-0004 keeps that a scalar payload rather than a Commerce table read.
 *
 * Idempotent on `(cart, registration, request_key)`: the partial unique
 * index `cart_lines_request_key_unique` is `(cart_id, kind, request_key)`,
 * so a replayed settlement request (a queued retry) finds the line it
 * already created rather than duplicating it — the same discipline
 * `PlaceOrderFromSettlementRequest` already applies to orders. The lookup
 * is deliberately not filtered by `removed_at` (#219): a line inside its
 * undo window still occupies that unique index, and a retry must find it
 * rather than collide with it. It is returned as it stands and **not**
 * restored — a queued retry is the same intent arriving twice, not the
 * buyer asking for the line back, and only the buyer's own undo puts it
 * back (`RestoreCartLine`).
 *
 * ADR-0081 (D-SRO-05): a registration never has two payables. After the
 * idempotency lookup, a live line for the registration in any open cart of
 * the payer is returned as it stands, and a pending order line that already
 * settles it means it is being paid — nothing is placed and the result is
 * null. Only a line that expired (its cart no longer open) makes room for a
 * new one.
 *
 * The guard runs only for a "Pay now" re-request (`$payAgain`, carried by
 * `RegistrationSettlementRequested::$payAgain`). Any other request — above
 * all a priced amendment's delta on a registration whose original line is
 * still in the cart or whose order is still pending — is a charge of its
 * own and always gets its line.
 *
 * #441: a "Pay now" line that really is new brings back the codes the expired
 * checkout released (R9). They go through `ApplyCouponCode` as a system actor
 * and its normal validation, so a code that has meanwhile expired, run out or
 * been switched off is not applied. It is not lost silently either: its row is
 * put on the cart anyway, and the cart's own pricing drops it on the next read
 * with the reason — the existing "dropped coupons" notice, which also survives
 * this running in a queue worker with no session. Re-applying never counts
 * against the buyer's code-entry lockout.
 */
final class PlaceRegistrationLineInCart implements AuthorizesRows, AuthorizingAction
{
    use LocksTheCartBeforeItsLines;

    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    /**
     * Placed in the registrant's cart on their behalf by
     * `commerce:settlement-requested`; no person ever dispatches it.
     */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $actor->type === ActorType::System;
    }

    /**
     * @param  list<array{label: string, quantity: int, unit_amount_net: numeric-string, tax_class: string}>  $lines
     * @param  array<string, mixed>  $bindingContext  opaque scalars from the request, stored and never read (ADR-0066 D-CPL-06)
     * @param  list<string>|null  $paymentMethods  the type's payment methods (ADR-0091), null for no narrowing
     */
    public function handle(
        string $brandId,
        string $registrantUserId,
        string $registrationId,
        string $requestKey,
        array $lines,
        ?string $saleStartsAt = null,
        ?string $saleEndsAt = null,
        array $bindingContext = [],
        bool $payAgain = false,
        ?array $paymentMethods = null,
        ?string $defaultPaymentMethod = null,
        ?int $termsDays = null,
    ): ?CartLine {
        $cart = app(OpenCart::class)->handle($brandId, $registrantUserId);

        $existing = CartLine::query()
            ->where('cart_id', $cart->getKey())
            ->where('kind', CartLineKind::Registration)
            ->where('request_key', $requestKey)
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        $saleStartsAt = $saleStartsAt === null ? null : Carbon::parse($saleStartsAt)->utc();
        $saleEndsAt = $saleEndsAt === null ? null : Carbon::parse($saleEndsAt)->utc();

        $this->guardSaleWindow($registrationId, $saleStartsAt, $saleEndsAt);

        $cartLine = DB::transaction(function () use ($cart, $registrationId, $requestKey, $lines, $saleStartsAt, $saleEndsAt, $bindingContext, $payAgain, $paymentMethods, $defaultPaymentMethod, $termsDays): ?CartLine {
            // The parent row first, before anything writes `cart_lines`
            // (#233): `OpenCart::handle()` above ran outside this transaction,
            // so two concurrent settlement requests of one buyer are both
            // holding this same cart.
            $this->lockCart($cart->getKey());

            // ADR-0081: one payable per registration, checked under the lock
            // so a concurrent second press sees the first one's line. A line
            // anywhere in an open cart is the payable — one inside its undo
            // window too, the buyer can restore it. A pending order that
            // settles the registration (cart-checkout order line or legacy
            // direct order) means it is being paid.
            if ($payAgain) {
                // Live line first: a removed one (undo window) sorts after.
                $live = CartLine::withoutBrandScope()
                    ->where('kind', CartLineKind::Registration)
                    ->where('ref_id', $registrationId)
                    ->whereHas('cart', fn ($carts) => $carts->withoutGlobalScopes()->where('status', CartStatus::Open))
                    ->orderByRaw('removed_at is not null')
                    ->first();

                if ($live !== null) {
                    return $live;
                }

                $beingPaid = OrderLine::withoutBrandScope()
                    ->where('settles_kind', CartLineKind::Registration->value)
                    ->where('settles_ref', $registrationId)
                    ->whereHas('order', fn ($orders) => $orders->withoutGlobalScopes()->where('status', OrderStatus::Pending))
                    ->exists()
                    || Order::withoutBrandScope()
                        ->where('settles_type', 'registration')
                        ->where('settles_id', $registrationId)
                        ->where('status', OrderStatus::Pending)
                        ->exists();

                if ($beingPaid) {
                    return null;
                }
            }

            $first = $lines[0];

            // One quantity for the whole line, and only when every request
            // line already agrees on it — otherwise the line keeps the old
            // shape (see this class's docblock). `$unitNet` is what the
            // cart multiplies by `$quantity`, so both branches come to the
            // same total.
            $uniform = count(array_unique(array_column($lines, 'quantity'))) === 1;
            $quantity = $uniform ? $first['quantity'] : 1;

            $unitNet = '0.00';
            foreach ($lines as $line) {
                $unitNet = bcadd(
                    $unitNet,
                    $uniform ? $line['unit_amount_net'] : bcmul($line['unit_amount_net'], (string) $line['quantity'], 2),
                    2,
                );
            }

            $cartLine = new CartLine([
                'cart_id' => $cart->getKey(),
                'kind' => CartLineKind::Registration,
                'ref_id' => $registrationId,
                'request_key' => $requestKey,
                'label' => $first['label'],
                'quantity' => $quantity,
                'unit_amount_net' => $unitNet,
                'tax_class' => $first['tax_class'],
                'position' => $cart->lines()->count(),
                'sale_starts_at' => $saleStartsAt,
                'sale_ends_at' => $saleEndsAt,
                // ADR-0066 D-CPL-06: carried from the settlement request and
                // copied onto the order line by `PlaceOrderFromCart`. Never
                // read here — a product line carries none at all.
                'binding_context' => $bindingContext === [] ? null : $bindingContext,
                // ADR-0091 point 5: the type's choice as it stood at this
                // request, a snapshot like the window. An empty list is no
                // narrowing, the same as none.
                'payment_methods' => $paymentMethods === [] ? null : $paymentMethods,
                'default_payment_method' => $defaultPaymentMethod,
                'terms_days' => $termsDays,
            ]);
            $cartLine->brand_id = $cart->brand_id;
            $cartLine->save();

            $cart->touchExpiry();

            return $cartLine;
        });

        if ($cartLine === null || $cartLine->request_key !== $requestKey) {
            return $cartLine;
        }

        if ($payAgain) {
            // Restoring the buyer's codes is best effort: the line is
            // committed, so a failure here (the cart expired meanwhile, a
            // guard error in a worker) must not keep the event from firing
            // — a retry would find the line by its request key and never
            // fire it.
            try {
                $this->reapplyReleasedCodes($cart, $registrationId);
            } catch (Throwable $e) {
                report($e);
            }
        }

        event(new RegistrationLinePlacedInCart(
            cartId: $cart->getKey(),
            brandId: $cart->brand_id,
            registrationId: $registrationId,
            requestKey: $requestKey,
            // The deadline `touchExpiry()` just wrote — the hold the
            // registrant actually has, not this Action's own reading of
            // what `LIFETIME_MINUTES` means.
            holdExpiresAt: $cart->expires_at->toIso8601String(),
        ));

        return $cartLine;
    }

    /**
     * The boundary rule is asked of an unsaved `CartLine` rather than written
     * out a second time (fix round 1, review finding 4): Commerce owns exactly
     * one window predicate, `CartLine::isOnSale()`, and it agrees with
     * `RegistrationType::isOnSale()` across the module boundary — start
     * inclusive, end exclusive, null = open. Three hand-written copies of a
     * boundary rule in a money path drift; one does not.
     */
    private function guardSaleWindow(string $registrationId, ?CarbonInterface $saleStartsAt, ?CarbonInterface $saleEndsAt): void
    {
        $probe = new CartLine(['sale_starts_at' => $saleStartsAt, 'sale_ends_at' => $saleEndsAt]);

        if (! $probe->isOnSale()) {
            throw SaleWindowClosedException::forRegistration(
                $registrationId,
                $saleStartsAt?->toIso8601String(),
                $saleEndsAt?->toIso8601String(),
            );
        }
    }

    /**
     * The codes the registration's latest cancelled order gave back because
     * its payment window lapsed, in the order they were reserved.
     */
    private function reapplyReleasedCodes(Cart $cart, string $registrationId): void
    {
        $orderIds = OrderLine::withoutBrandScope()
            ->where('settles_kind', CartLineKind::Registration->value)
            ->where('settles_ref', $registrationId)
            ->pluck('order_id');

        $latest = Order::withoutBrandScope()
            ->where('brand_id', $cart->brand_id)
            // An abandoned checkout (D-CHK-01) gave its codes back exactly as a
            // lapsed window did, under its own reason.
            ->whereIn('status', OrderStatus::calledOffValues())
            ->where(fn ($orders) => $orders
                ->whereIn('id', $orderIds)
                ->orWhere(fn ($legacy) => $legacy->where('settles_type', 'registration')->where('settles_id', $registrationId)))
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->first();

        if ($latest === null) {
            return;
        }

        // A cart-checkout order can settle several registrations, and a
        // redemption is per code per order: only the ones discounting THIS
        // registration's order line come back. A legacy direct order has no
        // order lines and settles exactly this registration.
        $ownLineIds = OrderLine::withoutBrandScope()
            ->where('order_id', $latest->getKey())
            ->where('settles_kind', CartLineKind::Registration->value)
            ->where('settles_ref', $registrationId)
            ->pluck('id');
        $hasLines = OrderLine::withoutBrandScope()->where('order_id', $latest->getKey())->exists();

        $codeIds = CouponRedemption::withoutBrandScope()
            ->where('order_id', $latest->getKey())
            ->when($hasLines, fn ($redemptions) => $redemptions->whereIn('id', OrderLineDiscount::withoutBrandScope()
                ->whereIn('order_line_id', $ownLineIds)
                ->select('coupon_redemption_id')))
            ->where('state', CouponRedemptionState::Released)
            ->whereIn('released_reason', [ExpireRegistrationOrders::REASON_PAYMENT_WINDOW_EXPIRED, CancelUnpaidOrder::REASON_CANCELLED_UNPAID, AbandonedCheckouts::REASON])
            ->orderBy('created_at')
            ->orderBy('id')
            ->pluck('coupon_code_id');

        if ($codeIds->isEmpty()) {
            return;
        }

        $dispatcher = app(ActionDispatcher::class)->as(Actor::system('commerce:pay-again'));

        $refused = [];

        foreach ($codeIds as $codeId) {
            $code = CouponCode::withoutBrandScope()->whereKey($codeId)->first();

            if ($code === null) {
                continue;
            }

            try {
                if (! $dispatcher->dispatch(ApplyCouponCode::class, $cart, (string) $code->code, true)->isValid()) {
                    $refused[] = $code;
                }
            } catch (Throwable $e) {
                // One code failing must not stop the others coming back.
                report($e);
            }
        }

        // Refused codes keep a row, written after the loop (each apply
        // re-prices the cart and would drop an earlier refused row before the
        // buyer saw why), so that pricing drops it with its reason on the
        // next read — the cart's dropped-coupons notice.
        foreach ($refused as $code) {
            $row = new CartCouponCode([
                'cart_id' => $cart->getKey(),
                'coupon_code_id' => $code->getKey(),
                'position' => (int) CartCouponCode::withoutBrandScope()->where('cart_id', $cart->getKey())->max('position') + 1,
            ]);
            $row->brand_id = $cart->brand_id;
            $row->save();
        }
    }
}
