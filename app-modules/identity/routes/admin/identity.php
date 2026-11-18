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
use Konventix\Identity\Http\Controllers\Admin\ConsoleOidcIdentityAdminController;
use Konventix\Identity\Http\Controllers\Admin\ConsoleSsoSettingsController;
use Konventix\Identity\Http\Controllers\Admin\SocialProviderSettingsAdminController;
use Konventix\Identity\Http\Controllers\Admin\UserAccountManagementController;
use Konventix\Identity\Http\Controllers\Admin\UserAdminController;
use Konventix\Identity\Http\Controllers\Admin\UserRoleAdminController;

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

// #800: the account page's operations, each its own capability and audit entry.
Route::put('/users/{user}/profile-fields', [UserAccountManagementController::class, 'updateProfile'])->name('admin.users.profile-fields.update');
Route::post('/users/{user}/verification/resend', [UserAccountManagementController::class, 'resendVerification'])->name('admin.users.verification.resend');
Route::post('/users/{user}/verification', [UserAccountManagementController::class, 'markVerified'])->name('admin.users.verification.mark');
Route::post('/users/{user}/password-reset', [UserAccountManagementController::class, 'sendPasswordReset'])->middleware('throttle:10,1')->name('admin.users.password-reset.send');
Route::delete('/users/{user}/two-factor', [UserAccountManagementController::class, 'resetTwoFactor'])->name('admin.users.two-factor.reset');
Route::delete('/users/{user}/passkeys/{credential}', [UserAccountManagementController::class, 'removePasskey'])->name('admin.users.passkeys.destroy');
Route::delete('/users/{user}/social-accounts/{identity}', [UserAccountManagementController::class, 'unlinkSocialAccount'])->name('admin.users.social-accounts.destroy');
Route::delete('/users/{user}/sessions', [UserAccountManagementController::class, 'revokeSessions'])->name('admin.users.sessions.destroy');

// #800: a role in a brand (or the operator's own), through Platform's role Actions and the rules of Konsole › Rollen.
Route::post('/users/{user}/roles', [UserRoleAdminController::class, 'assign'])->name('admin.users.roles.assign');
Route::delete('/users/{user}/roles/{role}', [UserRoleAdminController::class, 'revoke'])->name('admin.users.roles.revoke');

// #533 (ADR-0082): Sign-in providers — the operator's sign-in switches and
// provider credentials. No operator parameter: one per host.
Route::get('/settings/sign-in', [SocialProviderSettingsAdminController::class, 'edit'])->name('admin.settings.sign-in.edit');
Route::put('/settings/sign-in/{provider}', [SocialProviderSettingsAdminController::class, 'update'])->name('admin.settings.sign-in.update');

// #533: a brand's own sign-in switches, from the card on the brand edit page.
Route::put('/brands/{brand}/sign-in', [BrandSocialProviderOverridesAdminController::class, 'update'])->name('admin.brands.sign-in.update');

Route::delete('/users/{user}/console-oidc', [ConsoleOidcIdentityAdminController::class, 'destroy'])->name('admin.users.console-oidc.destroy');

// #534: Settings › Console sign-in. The operator-only capability
// `identity.manage-console-sso` is the Queries' and Actions' (ADR-0015).
Route::get('/settings/console-sso', [ConsoleSsoSettingsController::class, 'edit'])->name('admin.settings.console-sso.edit');
Route::put('/settings/console-sso', [ConsoleSsoSettingsController::class, 'update'])->name('admin.settings.console-sso.update');
Route::put('/settings/console-sso/mappings', [ConsoleSsoSettingsController::class, 'updateMappings'])->name('admin.settings.console-sso.mappings.update');
Route::post('/settings/console-sso/test', [ConsoleSsoSettingsController::class, 'test'])->middleware('throttle:10,1')->name('admin.settings.console-sso.test');
