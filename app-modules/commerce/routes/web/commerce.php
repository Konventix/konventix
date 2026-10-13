<?php

declare(strict_types=1);

/*
 * Routes owned by the Commerce module.
 *
 * This file lives in `routes/web/`, one level deeper than Laravel's default, on
 * purpose: InterNACHI/modular auto-requires every `routes/*.php` with no
 * middleware at all. From here, the module's ServiceProvider is the only thing
 * that loads it, and it always wraps these routes in the `web` group plus —
 * for gateable modules — `ensure-module:commerce` (ADR-0003).
 *
 * So: declare bare routes here. Do not re-apply `web` or the module gate, and
 * never register these routes from routes/web.php.
 */

use Illuminate\Support\Facades\Route;
use Konventix\Commerce\Http\Controllers\CartController;
use Konventix\Commerce\Http\Controllers\CheckoutController;
use Konventix\Commerce\Http\Controllers\MyCouponsController;
use Konventix\Commerce\Http\Controllers\MyCreditNoteDocumentController;
use Konventix\Commerce\Http\Controllers\MyInvoiceDocumentController;
use Konventix\Commerce\Http\Controllers\MyOrdersController;
use Konventix\Commerce\Http\Controllers\ShopController;
use Konventix\Commerce\Http\Controllers\WaitingRoomController;

// The public shop (ADR-0047, ADR-0080): on every brand, so the only gate is
// that a brand is resolved at all — `ensure-brand` 404s both routes on the
// admin and operator hosts, as the feature gate did. `ensure-waiting-room`
// (ADR-0047 point 5) runs after it: a brand with the waiting room off passes
// straight through — `CommerceWaitingRoomGate` checks `commerce:waiting-room`
// itself.
Route::middleware(['ensure-brand', 'ensure-waiting-room'])->group(function (): void {
    // 10 s: stock and sold-out state are volatile (principle 5); `door` lets
    // the page cache work only while the waiting room would admit anyone;
    // `scope=shop` drops a cached page the moment the shop scope is bumped.
    Route::get('/shop', [ShopController::class, 'index'])->middleware('guest-page-cache:10,door,scope=shop')->name('commerce.shop.index');
    Route::get('/shop/{slug}', [ShopController::class, 'show'])->middleware('guest-page-cache:10,door,scope=shop')->name('commerce.shop.show');
});

// The holding page itself (ADR-0047 point 5, Task 13). Behind its own
// feature — a brand that never switched the waiting room on 404s here
// exactly like any feature-gated route does — but deliberately
// NOT behind `ensure-waiting-room`: this page IS the waiting room, so
// gating it with itself would loop the visitor straight back here. Not
// behind `auth` either — a guest queues exactly like a signed-in
// visitor, and the ticket travels in a signed cookie, not a session.
Route::middleware(['ensure-feature:commerce:waiting-room'])->group(function (): void {
    Route::get('/waiting-room', [WaitingRoomController::class, 'show'])->name('commerce.waiting-room.show');
});

// The person-owned cart and its checkout (ADR-0047, Task 11, ADR-0080): on
// every brand, behind `ensure-brand` and `auth`, since a cart belongs to a
// signed-in payer from the moment it is opened (ADR-0044's shape, one step
// earlier). `ensure-brand` runs first, so an anonymous visitor on a host
// without a brand gets the same 404 the shop routes give, not a login
// redirect for a page that does not exist. `ensure-waiting-room` sits beside
// it, same as /shop above — the queue applies to the cart before auth ever
// redirects a guest to sign in, so a rush is held at the door rather than at
// login.
Route::middleware(['ensure-brand', 'ensure-waiting-room', 'auth'])->group(function (): void {
    Route::get('/cart', [CartController::class, 'show'])->name('commerce.cart.show');
    Route::post('/cart/lines', [CartController::class, 'storeLine'])->name('commerce.cart.lines.store');
    Route::patch('/cart/lines/{line}', [CartController::class, 'updateLine'])->name('commerce.cart.lines.update');
    Route::delete('/cart/lines/{line}', [CartController::class, 'destroyLine'])->name('commerce.cart.lines.destroy');
    // #219's undo: the removal itself is soft, and this is how the buyer
    // takes it back while the window is open. POST, not DELETE — it
    // restores a row.
    Route::post('/cart/lines/{line}/restore', [CartController::class, 'restoreLine'])->name('commerce.cart.lines.restore');
    // ADR-0079: codes on the cart (spec §6). Outside the consent group — a
    // code is no declaration, and the cart page names no legal text.
    // `coupon-apply` (ten a minute per account, 120 per address, spec §12)
    // is what makes guessing codes slow; taking one off needs no limit.
    Route::post('/cart/coupons', [CartController::class, 'storeCoupon'])
        ->middleware('throttle:coupon-apply')
        ->name('commerce.cart.coupons.store');
    Route::delete('/cart/coupons/{couponCode}', [CartController::class, 'destroyCoupon'])
        ->whereUlid('couponCode')
        ->name('commerce.cart.coupons.destroy');
    // Two-step checkout (ADR-0066 §6.3, D-CPL-07): the cart page is step
    // one — the lines, the billing fields and the provider choice — and
    // `/cart/confirm` is step two, which is the first page to name a legal
    // text. The texts may depend on the provider, so the provider is chosen
    // first and the list is shown after; coming back to `/cart` clears the
    // choice, and with it any acceptance made against it.
    //
    // The three that conclude the purchase carry Compliance's narrow
    // `require-contract-consent` alias (ADR-0066 §6.5, D-CPL-13/14):
    // an outstanding *contract* text is asked for before the act, not
    // after it. The cart page itself does not — it is a basket, and a
    // basket is not a contract — and `/my/orders` does not either, for
    // the reason Registration gives on `/my/registrations`. The GET
    // `…/confirm` carries it so `url.intended` has somewhere to come back
    // to; the parameter is the act's short label, a scalar this module
    // supplies and Compliance only prints.
    // The second parameter is the page to come back to after agreeing:
    // these POSTs are sent from the confirmation step, which is a different
    // URL, and a consent screen may never replay a POST.
    Route::middleware(['require-contract-consent:your order,commerce.cart.confirm'])->group(function (): void {
        Route::post('/cart/choose', [CartController::class, 'choose'])->name('commerce.cart.choose');
        Route::get('/cart/confirm', [CartController::class, 'confirm'])->name('commerce.cart.confirm');
        Route::post('/cart/checkout', [CartController::class, 'checkout'])->name('commerce.cart.checkout');
    });
});

// Checkout for `instant` settlement (ADR-0039), addressed by the registration
// ULID — the only identifier the payer's flow carries, and still what
// authorizes seeing this particular order.
//
// Behind `auth` since #2: the page asks the payer to accept the AGB and the
// Widerrufsbelehrung before the order button, and that declaration is
// recorded as a Consent row against the version in force. A Consent needs a
// subject, and Compliance has no account-less subject identity yet — so a
// guest here would be shown the texts, made to tick the box, and have the
// answer discarded. Phase 1 requires an account anyway (decision-log Round 5
// D-REG-08) and the cart's own checkout has been `auth` from the start; a
// mailed pay link still works, it just asks the payer to sign in and lands
// them back here through the intended-URL redirect.
Route::middleware(['auth'])->group(function (): void {
    Route::get('/pay/registration/{registration}', [CheckoutController::class, 'show'])
        ->whereUlid('registration')
        ->name('commerce.pay.show');
    // The same two steps as the cart (ADR-0066 §6.3): `/pay/registration/…`
    // offers the accounts, `…/choose` records which one, `…/confirm` lists
    // the texts that apply through it with the one accept control, and
    // `…/start` validates both against the recorded provider. A brand with a
    // single account never sees step one — `show()` redirects past it.
    //
    // `require-contract-consent` on the three that conclude the purchase,
    // for the reason the cart group above gives. `show()` stays ungated:
    // it is the order and the accounts on offer, and a brand with a single
    // account redirects from it straight to `…/confirm`, which is gated.
    Route::middleware(['require-contract-consent:your order,commerce.pay.confirm'])->group(function (): void {
        Route::post('/pay/registration/{registration}/choose', [CheckoutController::class, 'choose'])
            ->whereUlid('registration')
            ->name('commerce.pay.choose');
        Route::get('/pay/registration/{registration}/confirm', [CheckoutController::class, 'confirm'])
            ->whereUlid('registration')
            ->name('commerce.pay.confirm');
        Route::post('/pay/registration/{registration}/start', [CheckoutController::class, 'start'])
            ->whereUlid('registration')
            ->name('commerce.pay.start');
    });

    // The order-addressed pair (GitLab #5): the way back to a cart order
    // whose payment failed, which has no registration ULID to be addressed
    // by. Deliberately order-scoped rather than cart-scoped — a payer who
    // kept shopping after an abandoned checkout has two carts, and a link
    // naming a cart would show, and check out, the wrong one.
    //
    // Unlike the registration pair above, knowing the id authorizes
    // nothing here: an order id travels in mails and browser history, and
    // the page names what somebody bought. `CheckoutController` checks the
    // order's own buyer and 404s otherwise.
    Route::get('/pay/order/{order}', [CheckoutController::class, 'showOrder'])
        ->whereUlid('order')
        ->name('commerce.pay.order.show');
    Route::middleware(['require-contract-consent:your order,commerce.pay.order.confirm'])->group(function (): void {
        Route::post('/pay/order/{order}/choose', [CheckoutController::class, 'chooseOrder'])
            ->whereUlid('order')
            ->name('commerce.pay.order.choose');
        Route::get('/pay/order/{order}/confirm', [CheckoutController::class, 'confirmOrder'])
            ->whereUlid('order')
            ->name('commerce.pay.order.confirm');
        Route::post('/pay/order/{order}/start', [CheckoutController::class, 'startOrder'])
            ->whereUlid('order')
            ->name('commerce.pay.order.start');
    });
});

// The registrant's own invoice PDF. `signed` is the authorization — see
// MyInvoiceDocumentController — and `auth` is there because a signed link
// that leaked would otherwise hand a billing address to whoever found it.
//
// `signed:relative` because the link is minted relative: a brand may answer
// on several domains (ADR-0001), and a signature bound to whichever host the
// page happened to render on would break the moment someone reached the same
// brand by another one. The invoice stays brand-scoped regardless — the
// global scope is what 404s it on a different brand's host.
Route::get('/my/invoices/{invoice}/document', MyInvoiceDocumentController::class)
    ->whereUlid('invoice')
    ->middleware(['auth', 'signed:relative'])
    ->name('commerce.my.invoice.document');

// The payer's own credit note PDF (ADR-0048 point 2) — same shape as the
// invoice route above, `signed:relative` for the same brand-host reason.
// Ownership is checked explicitly inside MyCreditNoteDocumentController,
// not left to the signature alone (see its docblock).
Route::get('/my/credit-notes/{creditNote}/document', MyCreditNoteDocumentController::class)
    ->whereUlid('creditNote')
    ->middleware(['auth', 'signed:relative'])
    ->name('commerce.my.credit-note.document');

// The payer's own orders (ADR-0044). `auth` only — no `require-consent`,
// for the reason Registration gives on `/my/registrations`: reading back what
// you already owe is not a new contract.
//
// `/my/orders/{order}` is one order on its own page — where every hosted
// checkout lands afterwards, whichever way it ended (bugfix round
// 2026-09-21, Task 3). The cart used to be the return URL, and a cart is
// `checked_out` by then, so the payer came back from paying to "Your cart
// is empty". As on `/pay/order/{order}`, the ULID addresses the order and
// the order's own payer authorizes it (#185): `MyOrdersController::show()`
// 404s everyone else.
Route::middleware(['auth'])->group(function (): void {
    Route::get('/my/orders', [MyOrdersController::class, 'index'])->name('commerce.mine.index');
    Route::get('/my/orders/{order}', [MyOrdersController::class, 'show'])
        ->whereUlid('order')
        ->name('commerce.mine.show');
});

// #440: the person's own personal coupon codes (coupons spec §6). Ownership is
// the Query's, but the page is a brand page: `ensure-brand` runs first, so a
// host that resolves no brand (admin, api) answers 404 (ADR-0080).
Route::middleware(['ensure-brand', 'auth'])->group(function (): void {
    Route::get('/my/coupons', [MyCouponsController::class, 'index'])->name('commerce.my.coupons.index');
});
