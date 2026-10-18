<?php

declare(strict_types=1);

/*
 * Registration's console-dashboard cards (#514). Loaded the same way as
 * `routes/admin/registration.php` — every file under `routes/admin/` is
 * `require`d by `ModuleServiceProvider::registerRoutes()`, wrapped in
 * `web`, the operator-host guard, `auth`, the console scope and
 * `can:platform.access-admin` — declare bare routes here, never re-apply
 * those. Named `admin.dashboard.<module>.<card>`, the card endpoint
 * convention `DashboardCard::$endpoint` names.
 */

use Illuminate\Support\Facades\Route;
use Konventix\Registration\Http\Controllers\Admin\ConfirmedTicketsCardController;
use Konventix\Registration\Http\Controllers\Admin\SalesCurveCardController;
use Konventix\Registration\Http\Controllers\Admin\TicketsCardController;

Route::get('/dashboard/registration/tickets', TicketsCardController::class)
    ->name('admin.dashboard.registration.tickets');

Route::get('/dashboard/registration/confirmed', ConfirmedTicketsCardController::class)
    ->name('admin.dashboard.registration.confirmed');

Route::get('/dashboard/registration/sales-curve', SalesCurveCardController::class)
    ->name('admin.dashboard.registration.sales-curve');
