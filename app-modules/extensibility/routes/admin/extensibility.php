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
use Konventix\Extensibility\Http\Controllers\Admin\ConnectedAppsController;
use Konventix\Extensibility\Http\Controllers\Admin\McpClientsAdminController;

Route::prefix('settings/api-tokens')->name('admin.api-tokens.')->group(function (): void {
    Route::get('/', [ApiTokenAdminController::class, 'index'])->name('index');
    Route::post('/', [ApiTokenAdminController::class, 'store'])->name('store');
    Route::put('{token}/roles', [ApiTokenAdminController::class, 'roles'])->name('roles');
    Route::put('{token}/money-limit', [ApiTokenAdminController::class, 'moneyLimit'])->name('money-limit');
    Route::post('{token}/money-movements/{movement}/resolve', [ApiTokenAdminController::class, 'resolveMovement'])->name('resolve-movement');
    Route::delete('{token}', [ApiTokenAdminController::class, 'revoke'])->name('revoke');
});

// ADR-0096: the person's own connected applications, and the operator's list of every MCP client.
Route::prefix('settings/connected-apps')->name('admin.connected-apps.')->group(function (): void {
    Route::get('/', [ConnectedAppsController::class, 'index'])->name('index');
    Route::delete('{client}', [ConnectedAppsController::class, 'destroy'])->name('destroy');
});

Route::prefix('settings/mcp-clients')->name('admin.mcp-clients.')->group(function (): void {
    Route::get('/', [McpClientsAdminController::class, 'index'])->name('index');
    // L3: the switch alone revokes nothing; this ends every grant (shown beside the switch in the operator settings).
    Route::post('revoke-all', [McpClientsAdminController::class, 'revokeAll'])->name('revoke-all');
    Route::post('{client}/block', [McpClientsAdminController::class, 'block'])->name('block');
});
