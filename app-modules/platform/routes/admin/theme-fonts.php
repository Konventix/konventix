<?php

declare(strict_types=1);

/*
 * The operator's font list (ADR-0074, D-THM-03). Loaded by the base
 * ModuleServiceProvider from `routes/admin/`, already wrapped in `web`, the
 * operator-host guard, `auth`, the console scope (`ResolveConsoleScope`, `SyncSelectionFromEventRoute`) and `can:platform.access-admin` — declare
 * bare routes here. The capability (platform.manage-theme-catalogue) is
 * checked in the controller.
 */

use Illuminate\Support\Facades\Route;
use Konventix\Platform\Http\Controllers\Admin\ThemeFontAdminController;

Route::get('/theme-fonts', [ThemeFontAdminController::class, 'index'])->name('admin.theme-fonts.index');
Route::post('/theme-fonts', [ThemeFontAdminController::class, 'store'])->name('admin.theme-fonts.store');
Route::put('/theme-fonts/{font}', [ThemeFontAdminController::class, 'update'])->name('admin.theme-fonts.update');
Route::delete('/theme-fonts/{font}', [ThemeFontAdminController::class, 'destroy'])->name('admin.theme-fonts.destroy');
