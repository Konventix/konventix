<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Konventix\Identity\Http\Controllers\Api\AccountImportController;

// PUT {reference}/roles is additive: grants the listed roles, never revokes.
Route::prefix('brands/{brand}/imports/accounts')->middleware('api-import')->group(function (): void {
    Route::get('/', [AccountImportController::class, 'index'])->defaults('personalData', true)->name('api.v1.imports.accounts.index');
    Route::post('/', [AccountImportController::class, 'store'])->defaults('dryRunSafe', true)->name('api.v1.imports.accounts.store');
    Route::post('{reference}/social-identities', [AccountImportController::class, 'socialIdentity'])->name('api.v1.imports.accounts.social');
    Route::put('{reference}/roles', [AccountImportController::class, 'roles'])->name('api.v1.imports.accounts.roles');
});
