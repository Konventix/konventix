<?php

declare(strict_types=1);

/*
 * The Sperrliste (#562 A8). Loaded by the base ModuleServiceProvider from
 * `routes/admin/` inside the console middleware — declare bare routes.
 */

use Illuminate\Support\Facades\Route;
use Konventix\Messaging\Http\Controllers\Admin\SuppressionAdminController;

Route::get('/suppressions', [SuppressionAdminController::class, 'index'])->name('admin.suppressions.index');
Route::post('/suppressions/{suppression}/lift', [SuppressionAdminController::class, 'lift'])
    ->whereUlid('suppression')
    ->name('admin.suppressions.lift');
