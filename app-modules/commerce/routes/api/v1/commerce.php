<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Konventix\Commerce\Http\Controllers\Api\BookkeepingApiController;
use Konventix\Commerce\Http\Controllers\Api\CommerceSettingsApiController;
use Konventix\Commerce\Http\Controllers\Api\CouponApiController;
use Konventix\Commerce\Http\Controllers\Api\DocumentApiController;
use Konventix\Commerce\Http\Controllers\Api\OrderActionApiController;
use Konventix\Commerce\Http\Controllers\Api\OrderApiController;
use Konventix\Commerce\Http\Controllers\Api\OrderImportController;
use Konventix\Commerce\Http\Controllers\Api\OrderRefundApiController;
use Konventix\Commerce\Http\Controllers\Api\ProductApiController;
use Konventix\Commerce\Http\Controllers\Api\ProductCategoryApiController;

Route::prefix('brands/{brand}')->middleware('api-import')->group(function (): void {
    Route::get('imports/orders', [OrderImportController::class, 'index'])->defaults('personalData', true)->name('api.v1.imports.orders.index');
    Route::post('imports/orders', [OrderImportController::class, 'store'])->defaults('dryRunSafe', true)->name('api.v1.imports.orders.store');
});

// #440 (coupons spec §6): coupon management — the console's Actions and
// Queries, the dispatcher's `commerce.manage-coupons` check as the token's
// permission (ADR-0073). Every write runs dry (`dryRunSafe`).
Route::prefix('brands/{brand}')->group(function (): void {
    Route::get('coupons', [CouponApiController::class, 'index'])->name('api.v1.coupons.index');
    Route::post('coupons', [CouponApiController::class, 'store'])->defaults('dryRunSafe', true)->name('api.v1.coupons.store');
    Route::put('coupons/{coupon}', [CouponApiController::class, 'update'])->defaults('dryRunSafe', true)->name('api.v1.coupons.update');
    Route::post('coupons/{coupon}/disable', [CouponApiController::class, 'disable'])->defaults('dryRunSafe', true)->name('api.v1.coupons.disable');
    Route::post('coupons/{coupon}/codes', [CouponApiController::class, 'codes'])->defaults('dryRunSafe', true)->name('api.v1.coupons.codes.store');
    Route::get('coupons/{coupon}/redemptions', [CouponApiController::class, 'redemptions'])->name('api.v1.coupons.redemptions.index');

    // #744: the rest of the coupon console. A state change is a colon on the
    // resource (D-V1-01); only the released `disable` keeps its slash.
    // Giving a use back changes what a buyer may claim: API only, no dry run.
    Route::get('coupons/{coupon}', [CouponApiController::class, 'show'])->where('coupon', '[^/:]+')->name('api.v1.coupons.show');
    Route::post('coupons/{coupon}:enable', [CouponApiController::class, 'enable'])->where('coupon', '[^/:]+')->defaults('dryRunSafe', true)->name('api.v1.coupons.enable');
    Route::post('coupons/{coupon}:archive', [CouponApiController::class, 'archive'])->where('coupon', '[^/:]+')->defaults('dryRunSafe', true)->name('api.v1.coupons.archive');
    Route::get('coupons/{coupon}/codes', [CouponApiController::class, 'codeIndex'])->defaults('personalData', true)->name('api.v1.coupons.codes.index');
    Route::post('coupons/{coupon}/codes/{code}:disable', [CouponApiController::class, 'disableCode'])->where('code', '[^/:]+')->defaults('dryRunSafe', true)->name('api.v1.coupons.codes.disable');
    Route::post('coupons/{coupon}/redemptions/{redemption}:give-back', [CouponApiController::class, 'giveBack'])->where('redemption', '[^/:]+')->name('api.v1.coupons.redemptions.give-back');

    // #744: the shop catalogue under the products' own capabilities.
    Route::get('products', [ProductApiController::class, 'index'])->name('api.v1.products.index');
    Route::post('products', [ProductApiController::class, 'store'])->defaults('dryRunSafe', true)->name('api.v1.products.store');
    Route::get('products/{product}', [ProductApiController::class, 'show'])->name('api.v1.products.show');
    Route::put('products/{product}', [ProductApiController::class, 'update'])->defaults('dryRunSafe', true)->name('api.v1.products.update');
    Route::delete('products/{product}', [ProductApiController::class, 'destroy'])->defaults('dryRunSafe', true)->name('api.v1.products.destroy');
    Route::get('products/{product}/variants', [ProductApiController::class, 'variants'])->name('api.v1.products.variants.index');

    Route::get('product-categories', [ProductCategoryApiController::class, 'index'])->name('api.v1.product-categories.index');
    Route::post('product-categories', [ProductCategoryApiController::class, 'store'])->defaults('dryRunSafe', true)->name('api.v1.product-categories.store');
    Route::get('product-categories/{category}', [ProductCategoryApiController::class, 'show'])->name('api.v1.product-categories.show');
    Route::put('product-categories/{category}', [ProductCategoryApiController::class, 'update'])->defaults('dryRunSafe', true)->name('api.v1.product-categories.update');
    Route::delete('product-categories/{category}', [ProductCategoryApiController::class, 'destroy'])->defaults('dryRunSafe', true)->name('api.v1.product-categories.destroy');

    // #744: orders. Every read names who pays. `overdue-bank-transfers` is
    // declared before `orders/{order}`, so the literal wins.
    Route::get('orders', [OrderApiController::class, 'index'])->defaults('personalData', true)->name('api.v1.orders.index');
    Route::get('orders/overdue-bank-transfers', [OrderApiController::class, 'overdue'])->defaults('personalData', true)->name('api.v1.orders.overdue');
    Route::get('orders/{order}', [OrderApiController::class, 'show'])->where('order', '[^/:]+')->defaults('personalData', true)->name('api.v1.orders.show');
    // The writes on an order: a colon on the resource (D-V1-01). API only; only the refund and
    // `extend-deadline` run dry (booking announces, a reminder mails, an address may issue an invoice).
    Route::post('orders/{order}:book-payment', [OrderActionApiController::class, 'bookPayment'])->where('order', '[^/:]+')->name('api.v1.orders.book-payment');
    // The refund asks the token's money limit inside the Action; dry run computes and answers the verdict, calls no provider.
    Route::post('orders/{order}:refund', [OrderRefundApiController::class, 'refund'])->where('order', '[^/:]+')->defaults('dryRunSafe', true)->name('api.v1.orders.refund');
    Route::post('orders/{order}:cancel-unpaid', [OrderActionApiController::class, 'cancelUnpaid'])->where('order', '[^/:]+')->name('api.v1.orders.cancel-unpaid');
    Route::post('orders/{order}:return-stock', [OrderActionApiController::class, 'returnStock'])->where('order', '[^/:]+')->name('api.v1.orders.return-stock');
    Route::post('orders/{order}:remind', [OrderActionApiController::class, 'remind'])->where('order', '[^/:]+')->name('api.v1.orders.remind');
    Route::post('orders/{order}:extend-deadline', [OrderActionApiController::class, 'extendDeadline'])->where('order', '[^/:]+')->defaults('dryRunSafe', true)->name('api.v1.orders.extend-deadline');
    Route::put('orders/{order}/billing-address', [OrderActionApiController::class, 'addBillingAddress'])->name('api.v1.orders.billing-address');
    // The archived PDFs name the buyer. API only.
    Route::get('invoices/{invoice}/document', [DocumentApiController::class, 'invoice'])->defaults('personalData', true)->name('api.v1.invoices.document');
    Route::get('credit-notes/{creditNote}/document', [DocumentApiController::class, 'creditNote'])->defaults('personalData', true)->name('api.v1.credit-notes.document');

    // #744: settings and figures. The settlement accounts are read only and carry no bank detail or key.
    Route::get('settlement-accounts', [CommerceSettingsApiController::class, 'settlementAccounts'])->name('api.v1.settlement-accounts.index');
    Route::get('commerce-settings', [CommerceSettingsApiController::class, 'brandSettings'])->name('api.v1.commerce-settings.show');
    Route::put('commerce-settings', [CommerceSettingsApiController::class, 'updateBrandSettings'])->name('api.v1.commerce-settings.update');
    Route::get('waiting-room-settings', [CommerceSettingsApiController::class, 'waitingRoom'])->name('api.v1.waiting-room-settings.show');
    Route::put('waiting-room-settings', [CommerceSettingsApiController::class, 'updateWaitingRoom'])->name('api.v1.waiting-room-settings.update');
    Route::get('events/{event}/commerce-stats', [CommerceSettingsApiController::class, 'eventStats'])->name('api.v1.events.commerce-stats');
});

// #744: the operator's bookkeeping hand-over (ADR-0040). Operator level, no `{brand}`:
// the export spans every brand. The downloads are the whole operator's financial
// export and name every buyer.
Route::get('bookkeeping/settings', [BookkeepingApiController::class, 'settings'])->name('api.v1.bookkeeping.settings.show');
Route::put('bookkeeping/settings', [BookkeepingApiController::class, 'update'])->name('api.v1.bookkeeping.settings.update');
Route::get('bookkeeping/datev', [BookkeepingApiController::class, 'datev'])->defaults('personalData', true)->name('api.v1.bookkeeping.datev');
Route::get('bookkeeping/journal', [BookkeepingApiController::class, 'journal'])->defaults('personalData', true)->name('api.v1.bookkeeping.journal');
