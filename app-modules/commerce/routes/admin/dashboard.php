<?php

declare(strict_types=1);

/*
 * Commerce's console-dashboard card (step-5 §6, R71). Loaded the same way as
 * `routes/admin/commerce.php` — every file under `routes/admin/` is
 * `require`d by `ModuleServiceProvider::registerRoutes()`, wrapped in
 * `web`, the operator-host guard, `auth`, the console scope and
 * `can:platform.access-admin` — declare bare routes here, never re-apply
 * those. Named `admin.dashboard.<module>.<card>`.
 */

use Illuminate\Support\Facades\Route;
use Konventix\Commerce\Http\Controllers\Admin\RevenueCardController;

Route::get('/dashboard/commerce/revenue', RevenueCardController::class)
    ->name('admin.dashboard.commerce.revenue');
