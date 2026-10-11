<?php

declare(strict_types=1);

/*
 * The operator's theme catalogue (ADR-0074, D-THM-04). Loaded by the base
 * ModuleServiceProvider from `routes/admin/`, already wrapped in `web`, the
 * operator-host guard, `auth`, the console scope (`ResolveConsoleScope`, `SyncSelectionFromEventRoute`) and `can:platform.access-admin` — declare
 * bare routes here. The capability (platform.manage-theme-catalogue) is
 * checked in the controller.
 *
 * `export` and `import` are reserved words in TypeScript; Wayfinder emits
 * the helpers as `exportMethod` and `importMethod`.
 */

use Illuminate\Support\Facades\Route;
use Konventix\Platform\Http\Controllers\Admin\ThemeCatalogueAdminController;

Route::get('/theme-catalogue', [ThemeCatalogueAdminController::class, 'index'])->name('admin.theme-catalogue.index');
Route::get('/theme-catalogue/create', [ThemeCatalogueAdminController::class, 'create'])->name('admin.theme-catalogue.create');
Route::post('/theme-catalogue', [ThemeCatalogueAdminController::class, 'store'])->name('admin.theme-catalogue.store');
Route::post('/theme-catalogue/import', [ThemeCatalogueAdminController::class, 'import'])->name('admin.theme-catalogue.import');
Route::get('/theme-catalogue/{theme}/edit', [ThemeCatalogueAdminController::class, 'edit'])->name('admin.theme-catalogue.edit');
Route::put('/theme-catalogue/{theme}', [ThemeCatalogueAdminController::class, 'update'])->name('admin.theme-catalogue.update');
Route::post('/theme-catalogue/{theme}/duplicate', [ThemeCatalogueAdminController::class, 'duplicate'])->name('admin.theme-catalogue.duplicate');
Route::delete('/theme-catalogue/{theme}', [ThemeCatalogueAdminController::class, 'destroy'])->name('admin.theme-catalogue.destroy');
Route::get('/theme-catalogue/{theme}/export', [ThemeCatalogueAdminController::class, 'export'])->name('admin.theme-catalogue.export');
