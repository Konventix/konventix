<?php

declare(strict_types=1);

/*
 * Identity's operator-console routes (ADR-0029). Wrapped by the base
 * ModuleServiceProvider in `web` + operator-host + auth + the console scope
 * (`ResolveConsoleScope`, `SyncSelectionFromEventRoute`) +
 * `can:platform.access-admin`; declare bare routes here.
 */

use Illuminate\Support\Facades\Route;
use Konventix\Identity\Http\Controllers\Admin\BrandSocialProviderOverridesAdminController;
use Konventix\Identity\Http\Controllers\Admin\SocialProviderSettingsAdminController;
use Konventix\Identity\Http\Controllers\Admin\UserAdminController;

Route::get('/users', [UserAdminController::class, 'index'])->name('admin.users.index');
Route::get('/users/search', [UserAdminController::class, 'search'])->middleware('throttle:platform-user-search')->name('admin.users.search');
Route::get('/users/{user}/edit', [UserAdminController::class, 'edit'])->name('admin.users.edit');
Route::put('/users/{user}', [UserAdminController::class, 'update'])->name('admin.users.update');
Route::post('/users/{user}/lock', [UserAdminController::class, 'lock'])->name('admin.users.lock');
Route::post('/users/{user}/unlock', [UserAdminController::class, 'unlock'])->name('admin.users.unlock');
Route::post('/users/{user}/merge', [UserAdminController::class, 'merge'])->name('admin.users.merge');
Route::post('/users/{user}/merge/preview', [UserAdminController::class, 'previewMerge'])->name('admin.users.merge.preview');
Route::post('/users/{user}/undeliverable', [UserAdminController::class, 'markUndeliverable'])->name('admin.users.mark-undeliverable');
Route::delete('/users/{user}/undeliverable', [UserAdminController::class, 'clearUndeliverable'])->name('admin.users.clear-undeliverable');

// #533 (ADR-0082): Sign-in providers — the operator's sign-in switches and
// provider credentials. No operator parameter: one per host.
Route::get('/settings/sign-in', [SocialProviderSettingsAdminController::class, 'edit'])->name('admin.settings.sign-in.edit');
Route::put('/settings/sign-in/{provider}', [SocialProviderSettingsAdminController::class, 'update'])->name('admin.settings.sign-in.update');

// #533: a brand's own sign-in switches, from the card on the brand edit page.
Route::put('/brands/{brand}/sign-in', [BrandSocialProviderOverridesAdminController::class, 'update'])->name('admin.brands.sign-in.update');
