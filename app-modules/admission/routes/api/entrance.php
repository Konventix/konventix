<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Konventix\Admission\Http\Controllers\EntranceAdmissionCheckInController;
use Konventix\Admission\Http\Controllers\EntranceController;
use Konventix\Admission\Http\Controllers\EntrancePickupController;
use Konventix\Admission\Http\Controllers\EntranceSearchController;
use Konventix\Admission\Http\Middleware\EnsureEntranceDevice;
use Konventix\Platform\Http\Middleware\NoStoreResponses;

/*
 * The entrance API (ADR-0033). Stateless and device-authenticated: no
 * session, no CSRF, no brand resolved from the host — the device's own token
 * determines the brand.
 *
 * Bare routes only. The `api` group and the module gate are applied by
 * ModuleServiceProvider; re-applying them here would double them up.
 */

Route::middleware([NoStoreResponses::class, EnsureEntranceDevice::class])
    ->prefix('entrance')
    ->name('entrance.')
    ->group(function (): void {
        Route::get('signing-keys', [EntranceController::class, 'signingKeys'])->name('signing-keys');
        // The tablet's own "Reset device": it revokes the token it carries and
        // nothing else (it can only ever name itself).
        Route::post('device/revoke', [EntranceController::class, 'revokeSelf'])->name('device.revoke');
        Route::get('delta', [EntranceController::class, 'delta'])->name('delta');
        Route::post('scans', [EntranceController::class, 'scans'])->name('scans');
        Route::post('cancellations', [EntranceController::class, 'cancellations'])->name('cancellations');

        // Names leave the server here and nowhere else on this API (ADR-0033,
        // amended 2026-09-30): rate-limited per device token.
        Route::get('search', EntranceSearchController::class)
            ->middleware('throttle:admission-entrance-search')
            ->name('search');

        // Check in or out a guest the door found by name (spec §5.6). Throttled
        // per device like the search that precedes it, but roomier: each call
        // is one guest let in, and a queue at the door must never hit it.
        Route::post('admissions/{admission}/check-in', [EntranceAdmissionCheckInController::class, 'checkIn'])
            ->middleware('throttle:admission-entrance-check-in')
            ->name('admissions.check-in');
        Route::post('admissions/{admission}/check-out', [EntranceAdmissionCheckInController::class, 'checkOut'])
            ->middleware('throttle:admission-entrance-check-in')
            ->name('admissions.check-out');

        // The pickup mode (ADR-0087 point 6): only a device at a checkpoint
        // that is a pickup point, online only, through Platform's
        // `PickupHandover`. POST both, so the code never sits in a URL; one
        // budget per device for the lookup and the handover together.
        Route::post('pickups/lookup', [EntrancePickupController::class, 'lookup'])
            ->middleware('throttle:admission-entrance-pickup')
            ->name('pickups.lookup');
        Route::post('pickups/hand-over', [EntrancePickupController::class, 'handOver'])
            ->middleware('throttle:admission-entrance-pickup')
            ->name('pickups.hand-over');
    });
