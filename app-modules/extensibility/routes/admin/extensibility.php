<?php

declare(strict_types=1);

/*
 * Operator-console routes of the Extensibility module. Loaded by the base
 * ModuleServiceProvider from `routes/admin/`, wrapped in `web`, the
 * operator-host guard, `auth`, the console scope (`ResolveConsoleScope`, `SyncSelectionFromEventRoute`) and `can:platform.access-admin` — declare bare
 * routes here.
 */

use Illuminate\Support\Facades\Route;
use Konventix\Extensibility\Http\Controllers\Admin\ApiTokenAdminController;

Route::prefix('settings/api-tokens')->name('admin.api-tokens.')->group(function (): void {
    Route::get('/', [ApiTokenAdminController::class, 'index'])->name('index');
    Route::post('/', [ApiTokenAdminController::class, 'store'])->name('store');
    Route::put('{token}/roles', [ApiTokenAdminController::class, 'roles'])->name('roles');
    Route::delete('{token}', [ApiTokenAdminController::class, 'revoke'])->name('revoke');
});
