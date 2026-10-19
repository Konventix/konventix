<?php

declare(strict_types=1);

/*
 * Resources' console-dashboard card (#524). Loaded the same way as
 * `routes/admin/resources.php` — every file under `routes/admin/` is
 * `require`d by `ModuleServiceProvider::registerRoutes()`, wrapped in
 * `web`, the operator-host guard, `auth`, the console scope and
 * `can:platform.access-admin` — declare bare routes here, never re-apply
 * those. Named `admin.dashboard.<module>.<card>`, the card endpoint
 * convention `DashboardCard::$endpoint` names.
 */

use Illuminate\Support\Facades\Route;
use Konventix\Resources\Http\Controllers\Admin\SeatsCardController;

Route::get('/dashboard/resources/seats', SeatsCardController::class)
    ->name('admin.dashboard.resources.seats');
