<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Konventix\Admission\Http\Controllers\LabelStationController;
use Konventix\Admission\Http\Middleware\EnsureLabelStation;
use Konventix\Platform\Http\Middleware\NoStoreResponses;

/*
 * The label station API (#655, D-BDG-02). Stateless and station-authenticated:
 * no session, no CSRF, no brand from the host — the station's own token
 * determines brand and event. Same stack as the entrance API; a different
 * device class, because a station receives personal data.
 *
 * Bare routes only; the `api` group and the module gate come from
 * ModuleServiceProvider.
 */

Route::middleware([NoStoreResponses::class, EnsureLabelStation::class])
    ->prefix('label-station')
    ->name('label-station.')
    ->group(function (): void {
        Route::get('ping', [LabelStationController::class, 'ping'])->name('ping');
        Route::get('jobs', [LabelStationController::class, 'jobs'])->name('jobs');
        Route::get('jobs/{job}/label.png', [LabelStationController::class, 'label'])->name('jobs.label');
        Route::get('jobs/{job}/document', [LabelStationController::class, 'document'])->name('jobs.document');
        Route::post('jobs/{job}/ack', [LabelStationController::class, 'ack'])->name('jobs.ack');
        Route::post('status', [LabelStationController::class, 'status'])->name('status');
        Route::post('jobs/{job}/fail', [LabelStationController::class, 'fail'])->name('jobs.fail');
    });
