<?php

declare(strict_types=1);

/*
 * Commerce's operator-console routes (ADR-0029). Loaded by the base
 * ModuleServiceProvider from `routes/admin/`, wrapped in `web`, the
 * operator-host guard, `auth`, the console scope (`ResolveConsoleScope`, `SyncSelectionFromEventRoute`) and `can:platform.access-admin` — declare bare
 * routes here, never re-apply those.
 */

use Illuminate\Support\Facades\Route;
use Konventix\Commerce\Http\Controllers\Admin\BookkeepingExportController;
use Konventix\Commerce\Http\Controllers\Admin\CommerceBrandSettingsAdminController;
use Konventix\Commerce\Http\Controllers\Admin\CommerceStatsController;
use Konventix\Commerce\Http\Controllers\Admin\CouponAdminController;
use Konventix\Commerce\Http\Controllers\Admin\CouponCodeAdminController;
use Konventix\Commerce\Http\Controllers\Admin\CouponRedemptionAdminController;
use Konventix\Commerce\Http\Controllers\Admin\CreditNoteDocumentController;
use Konventix\Commerce\Http\Controllers\Admin\InvoiceDocumentController;
use Konventix\Commerce\Http\Controllers\Admin\OrderAdminController;
use Konventix\Commerce\Http\Controllers\Admin\PickupAdminController;
use Konventix\Commerce\Http\Controllers\Admin\PosController;
use Konventix\Commerce\Http\Controllers\Admin\ProductAdminController;
use Konventix\Commerce\Http\Controllers\Admin\ProductCategoryAdminController;
use Konventix\Commerce\Http\Controllers\Admin\SettlementAccountAdminController;
use Konventix\Commerce\Http\Controllers\Admin\WaitingRoomSettingsAdminController;

Route::get('/products', [ProductAdminController::class, 'index'])->name('admin.products.index');
Route::post('/products', [ProductAdminController::class, 'store'])->name('admin.products.store');
Route::get('/products/{product}/edit', [ProductAdminController::class, 'edit'])->name('admin.products.edit');
Route::put('/products/{product}', [ProductAdminController::class, 'update'])->name('admin.products.update');
Route::delete('/products/{product}', [ProductAdminController::class, 'destroy'])->name('admin.products.destroy');

// F5a (D-COM-33): the shop's categories, under the products' own capabilities
// (`commerce.view-products` / `commerce.manage-products`, checked by the dispatcher).
Route::get('/product-categories', [ProductCategoryAdminController::class, 'index'])->name('admin.product-categories.index');
Route::post('/product-categories', [ProductCategoryAdminController::class, 'store'])->name('admin.product-categories.store');
Route::get('/product-categories/{category}/edit', [ProductCategoryAdminController::class, 'edit'])->name('admin.product-categories.edit');
Route::put('/product-categories/{category}', [ProductCategoryAdminController::class, 'update'])->name('admin.product-categories.update');
Route::delete('/product-categories/{category}', [ProductCategoryAdminController::class, 'destroy'])->name('admin.product-categories.destroy');

// Coupons spec §9 (#440): a brand's coupons, all under
// `commerce.manage-coupons` (checked by the dispatcher).
Route::get('/coupons', [CouponAdminController::class, 'index'])->name('admin.coupons.index');
Route::get('/coupons/create', [CouponAdminController::class, 'create'])->name('admin.coupons.create');
Route::post('/coupons', [CouponAdminController::class, 'store'])->name('admin.coupons.store');
Route::get('/coupons/{coupon}/edit', [CouponAdminController::class, 'edit'])->name('admin.coupons.edit');
Route::put('/coupons/{coupon}', [CouponAdminController::class, 'update'])->name('admin.coupons.update');
Route::post('/coupons/{coupon}/disable', [CouponAdminController::class, 'disable'])->name('admin.coupons.disable');
Route::post('/coupons/{coupon}/enable', [CouponAdminController::class, 'enable'])->name('admin.coupons.enable');
Route::post('/coupons/{coupon}/archive', [CouponAdminController::class, 'archive'])->name('admin.coupons.archive');
Route::get('/coupons/{coupon}/codes', [CouponCodeAdminController::class, 'index'])->name('admin.coupons.codes.index');
Route::post('/coupons/{coupon}/codes', [CouponCodeAdminController::class, 'store'])->name('admin.coupons.codes.store');
Route::post('/coupons/{coupon}/codes/generate', [CouponCodeAdminController::class, 'generate'])->name('admin.coupons.codes.generate');
Route::post('/coupons/{coupon}/codes/issue', [CouponCodeAdminController::class, 'issue'])->name('admin.coupons.codes.issue');
Route::get('/coupons/{coupon}/codes.csv', [CouponCodeAdminController::class, 'csv'])->name('admin.coupons.codes.csv');
Route::post('/coupons/{coupon}/codes/{code}/disable', [CouponCodeAdminController::class, 'disable'])->name('admin.coupons.codes.disable');
// The issue picker's account search, throttled like the role picker's.
Route::get('/coupons/{coupon}/users', [CouponCodeAdminController::class, 'users'])->middleware('throttle:platform-user-search')->name('admin.coupons.users');
Route::get('/coupons/{coupon}/redemptions', [CouponRedemptionAdminController::class, 'index'])->name('admin.coupons.redemptions.index');
Route::post('/coupons/{coupon}/redemptions/{redemption}/give-back', [CouponRedemptionAdminController::class, 'giveBack'])->name('admin.coupons.redemptions.give-back');

Route::get('/orders', [OrderAdminController::class, 'index'])->name('admin.orders.index');
// #359: the bulk cancel of overdue bank transfers — its preview list and the
// run. Declared before `/orders/{order}` so the literal path wins.
Route::get('/orders/overdue-bank-transfers', [OrderAdminController::class, 'overdueBankTransfers'])->name('admin.orders.overdue-bank-transfers');
Route::post('/orders/cancel-overdue', [OrderAdminController::class, 'cancelOverdue'])->name('admin.orders.cancel-overdue');
Route::get('/orders/{order}', [OrderAdminController::class, 'show'])->name('admin.orders.show');
Route::post('/orders/{order}/payment', [OrderAdminController::class, 'bookPayment'])->name('admin.orders.book-payment');
// The operator's manual "cancel now" for a reversed order whose payment
// never came back (ADR-0057 point 4) — the deadline sweep does the same
// thing automatically, this lets the operator do it earlier.
Route::post('/orders/{order}/cancel-reversed', [OrderAdminController::class, 'cancelReversed'])->name('admin.orders.cancel-reversed');
// #190: put the product lines of a cancelled or refunded paid order back into stock.
Route::post('/orders/{order}/return-stock', [OrderAdminController::class, 'returnStock'])->name('admin.orders.return-stock');
// #442: the operator gives up an unpaid transfer or door-payment order.
// #359: the operator's reminder (once per day) and a later transfer due day.
Route::post('/orders/{order}/remind', [OrderAdminController::class, 'remindPayment'])->name('admin.orders.remind');
Route::post('/orders/{order}/extend-deadline', [OrderAdminController::class, 'extendDeadline'])->name('admin.orders.extend-deadline');
Route::post('/orders/{order}/cancel-unpaid', [OrderAdminController::class, 'cancelUnpaid'])->name('admin.orders.cancel-unpaid');
// #73: the operator's refund, the first console surface `RefundOrder` has
// ever had (ADR-0037). Whole by default; a partial one names invoice lines
// and quantities and is computed per line through `TaxCalculator` (#7,
// D-0.8.2-1), never from an amount anybody typed.
Route::post('/orders/{order}/refund', [OrderAdminController::class, 'refund'])->name('admin.orders.refund');
// #4: the operator's retrofit for an order the small-amount threshold caught
// with no billing address — completes the party and, for an already-paid
// order, issues the Rechnung that OrderPaid withheld.
Route::post('/orders/{order}/billing-address', [OrderAdminController::class, 'addBillingAddress'])->name('admin.orders.billing-address');
Route::get('/invoices/{invoice}/document', [InvoiceDocumentController::class, 'download'])->name('admin.invoices.document');
Route::get('/credit-notes/{creditNote}/document', [CreditNoteDocumentController::class, 'download'])->name('admin.credit-notes.document');

Route::get('/settlement-accounts', [SettlementAccountAdminController::class, 'index'])->name('admin.settlement-accounts.index');
// Enabling Stripe for a brand: an ordinary POST with a redirect back — no
// Stripe call and no external redirect since ADR-0058.
Route::post('/settlement-accounts/stripe', [SettlementAccountAdminController::class, 'connectStripe'])->name('admin.settlement-accounts.stripe');
// This instance's own Stripe account (ADR-0058 point 2): one encrypted
// operator row, entered here, winning over STRIPE_SECRET /
// STRIPE_WEBHOOK_SECRET from the environment. Not per brand — a brand's
// Stripe row is only the flag that says it sells through this account.
Route::put('/settlement-accounts/stripe/settings', [SettlementAccountAdminController::class, 'saveStripeSettings'])->name('admin.settlement-accounts.stripe-settings.update');
Route::delete('/settlement-accounts/stripe/settings', [SettlementAccountAdminController::class, 'clearStripeSettings'])->name('admin.settlement-accounts.stripe-settings.destroy');
Route::post('/settlement-accounts/mollie', [SettlementAccountAdminController::class, 'connectMollie'])->name('admin.settlement-accounts.mollie');
Route::post('/settlement-accounts/unzer', [SettlementAccountAdminController::class, 'connectUnzer'])->name('admin.settlement-accounts.unzer');
// ADR-0071: payer-selectable providers a person books — switched on by
// connecting the row, off by disconnecting it, details corrected in place.
Route::post('/settlement-accounts/bank-transfer', [SettlementAccountAdminController::class, 'connectBankTransfer'])->name('admin.settlement-accounts.bank-transfer');
Route::post('/settlement-accounts/on-site', [SettlementAccountAdminController::class, 'connectOnSite'])->name('admin.settlement-accounts.on-site');
Route::put('/settlement-accounts/{account}/details', [SettlementAccountAdminController::class, 'updateDetails'])->name('admin.settlement-accounts.details');
Route::post('/settlement-accounts/{account}/disconnect', [SettlementAccountAdminController::class, 'disconnect'])->name('admin.settlement-accounts.disconnect');
Route::put('/settlement-accounts/{account}/label', [SettlementAccountAdminController::class, 'updateLabel'])->name('admin.settlement-accounts.label');

// The waiting room's per-brand settings (ADR-0047 point 5), reached from
// the brand edit page's own Waiting room card — see
// CommerceServiceProvider::registerBrandFeatures(). `{brand}` binds
// Platform's own Brand implicitly, same as BrandAdminController's routes:
// Brand is not brand-scoped itself, so no BrandScope hardening applies.
Route::put('/brands/{brand}/waiting-room', [WaitingRoomSettingsAdminController::class, 'update'])->name('admin.brands.waiting-room.update');

// The brand's Commerce settings (ADR-0057 point 4) — today the repayment
// window a reversed payment gets. `{brand}` binds Platform's own Brand
// implicitly, same as the waiting-room route above. The form lives on the
// settlement-accounts page rather than the brand edit page: the brand
// page's only module extension point is `BrandFeature::settingsComponent`,
// which renders solely for a per-brand feature that is switched *on*, and
// a repayment window applies to every brand that ever took money.
Route::put('/brands/{brand}/commerce-settings', [CommerceBrandSettingsAdminController::class, 'update'])->name('admin.brands.commerce-settings.update');

Route::get('/bookkeeping', [BookkeepingExportController::class, 'index'])->name('admin.bookkeeping.index');
Route::put('/bookkeeping/settings', [BookkeepingExportController::class, 'saveSettings'])->name('admin.bookkeeping.settings');
Route::get('/bookkeeping/datev', [BookkeepingExportController::class, 'downloadDatev'])->name('admin.bookkeeping.datev');
Route::get('/bookkeeping/journal', [BookkeepingExportController::class, 'downloadJournal'])->name('admin.bookkeeping.journal');

// The Event dashboard's money card (#92): one event's paid and open sums,
// `commerce.view-orders`, read through Queries.
Route::get('/events/{event}/commerce-stats', CommerceStatsController::class)->name('admin.events.commerce-stats');

// The door cash desk "Kasse" (#360, ADR-0018): `commerce.book-manual-payment`,
// not the check-in capability. All of it spends the `commerce-pos` budget
// (CommerceServiceProvider::boot()).
Route::middleware('throttle:commerce-pos')->prefix('/events/{event}/pos')->group(function (): void {
    Route::get('/', [PosController::class, 'index'])->name('admin.events.pos.index');
    Route::post('/orders/{order}/book', [PosController::class, 'book'])->name('admin.events.pos.book');
    Route::get('/uncollected', [PosController::class, 'uncollected'])->name('admin.events.pos.uncollected');
    Route::post('/cancel-uncollected', [PosController::class, 'cancelUncollected'])->name('admin.events.pos.cancel-uncollected');
});
// The post-booking poll (every 2 s for up to 30 s per booked order) has a
// larger budget of its own, so a busy desk's polling never starves a booking.
Route::get('/events/{event}/pos/orders/{order}/status', [PosController::class, 'status'])
    ->middleware('throttle:commerce-pos-poll')
    ->name('admin.events.pos.status');

// F5d (D-COM-23, D-COM-24, D-COM-31, D-COM-33): the pickup point's console of
// one event — open pickups, search by code, name or reference, "prepared" and
// the handover with partial quantities and the age confirmation, and the
// picking list with its CSV. All under `commerce.manage-products` (checked by
// the Queries and Actions the controller dispatches), all spending the
// `commerce-pickups` budget (CommerceServiceProvider::boot()).
Route::middleware('throttle:commerce-pickups')->prefix('/events/{event}/pickups')->group(function (): void {
    Route::get('/', [PickupAdminController::class, 'index'])->name('admin.events.pickups.index');
    Route::get('/picking-list', [PickupAdminController::class, 'pickingList'])->name('admin.events.pickups.picking-list');
    Route::get('/picking-list.csv', [PickupAdminController::class, 'pickingListCsv'])->name('admin.events.pickups.picking-list.csv');
    Route::post('/orders/{order}/prepare', [PickupAdminController::class, 'prepare'])->name('admin.events.pickups.prepare');
    Route::post('/orders/{order}/hand-over', [PickupAdminController::class, 'handOver'])->name('admin.events.pickups.hand-over');
});
