<?php

declare(strict_types=1);

/*
 * Admission's console-dashboard cards (#515). Loaded the same way as
 * `routes/admin/admission.php` — every file under `routes/admin/` is
 * `require`d by `ModuleServiceProvider::registerRoutes()`, wrapped in
 * `web`, the operator-host guard, `auth`, the console scope and
 * `can:platform.access-admin` — declare bare routes here, never re-apply
 * those. Named `admin.dashboard.<module>.<card>`, the card endpoint
 * convention `DashboardCard::$endpoint` names.
 */

use Illuminate\Support\Facades\Route;
use Konventix\Admission\Http\Controllers\Admin\CheckedInCardController;
use Konventix\Admission\Http\Controllers\Admin\TurnoutCardController;

Route::get('/dashboard/admission/checked-in', CheckedInCardController::class)
    ->name('admin.dashboard.admission.checked-in');

Route::get('/dashboard/admission/turnout', TurnoutCardController::class)
    ->name('admin.dashboard.admission.turnout');
