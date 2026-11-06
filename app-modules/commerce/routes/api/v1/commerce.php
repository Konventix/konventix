<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Konventix\Commerce\Http\Controllers\Api\CouponApiController;
use Konventix\Commerce\Http\Controllers\Api\OrderImportController;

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
});
