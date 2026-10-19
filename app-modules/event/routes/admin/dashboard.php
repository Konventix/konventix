<?php

declare(strict_types=1);

/*
 * Event's console-dashboard card (#525). Loaded the same way as
 * `routes/admin/event.php` — every file under `routes/admin/` is
 * `require`d by `ModuleServiceProvider::registerRoutes()`, wrapped in
 * `web`, the operator-host guard, `auth`, the console scope and
 * `can:platform.access-admin` — declare bare routes here, never re-apply
 * those. Named `admin.dashboard.<module>.<card>`, the card endpoint
 * convention `DashboardCard::$endpoint` names.
 */

use Illuminate\Support\Facades\Route;
use Konventix\Event\Http\Controllers\Admin\NextEventCardController;

Route::get('/dashboard/event/next', NextEventCardController::class)
    ->name('admin.dashboard.event.next');
