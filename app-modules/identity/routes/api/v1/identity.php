<?php

declare(strict_types=1);

/*
 * Identity's token API (ADR-0073): the account imports (#503) and, since #742,
 * the console's account administration. Accounts are operator-global
 * (ADR-0016), so `users` has no `{brand}` segment; the token reaches the
 * accounts the console's scope reaches (`AccountsInScopeQuery`), another
 * operator's account is a 404. Not here, on purpose: merging accounts.
 * The console sign-in mapping is API only, like the address change (no MCP
 * tool: both hand out access).
 */

use Illuminate\Support\Facades\Route;
use Konventix\Identity\Http\Controllers\Api\AccountApiController;
use Konventix\Identity\Http\Controllers\Api\AccountImportController;
use Konventix\Identity\Http\Controllers\Api\ConsoleSsoMappingApiController;

// PUT {reference}/roles is additive: grants the listed roles, never revokes.
Route::prefix('brands/{brand}/imports/accounts')->middleware('api-import')->group(function (): void {
    Route::get('/', [AccountImportController::class, 'index'])->defaults('personalData', true)->name('api.v1.imports.accounts.index');
    Route::post('/', [AccountImportController::class, 'store'])->defaults('dryRunSafe', true)->name('api.v1.imports.accounts.store');
    Route::post('{reference}/social-identities', [AccountImportController::class, 'socialIdentity'])->name('api.v1.imports.accounts.social');
    Route::put('{reference}/roles', [AccountImportController::class, 'roles'])->name('api.v1.imports.accounts.roles');
});

Route::prefix('users')->group(function (): void {
    Route::get('/', [AccountApiController::class, 'index'])->defaults('personalData', true)->name('api.v1.users.index');
    Route::get('{user}', [AccountApiController::class, 'show'])->defaults('personalData', true)->name('api.v1.users.show');
    Route::post('{user}:lock', [AccountApiController::class, 'lock'])->defaults('dryRunSafe', true)->defaults('personalData', true)->name('api.v1.users.lock');
    Route::post('{user}:unlock', [AccountApiController::class, 'unlock'])->defaults('dryRunSafe', true)->defaults('personalData', true)->name('api.v1.users.unlock');
    Route::post('{user}/undeliverable', [AccountApiController::class, 'markUndeliverable'])->defaults('dryRunSafe', true)->name('api.v1.users.undeliverable.mark');
    Route::delete('{user}/undeliverable', [AccountApiController::class, 'clearUndeliverable'])->defaults('dryRunSafe', true)->name('api.v1.users.undeliverable.clear');
    Route::put('{user}/email', [AccountApiController::class, 'changeEmail'])->defaults('dryRunSafe', true)->defaults('personalData', true)->name('api.v1.users.email.update');
});

Route::get('console-sso/mappings', [ConsoleSsoMappingApiController::class, 'show'])->name('api.v1.console-sso.mappings.show');
Route::put('console-sso/mappings', [ConsoleSsoMappingApiController::class, 'update'])->defaults('dryRunSafe', true)->name('api.v1.console-sso.mappings.update');
