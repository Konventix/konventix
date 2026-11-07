<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Konventix\Platform\Http\Controllers\Api\BackfillController;
use Konventix\Platform\Http\Controllers\Api\BrandController;
use Konventix\Platform\Http\Controllers\Api\BrandMenuController;
use Konventix\Platform\Http\Controllers\Api\BrandThemeApiController;
use Konventix\Platform\Http\Controllers\Api\FooterLinkController;
use Konventix\Platform\Http\Controllers\Api\ImportSummaryController;
use Konventix\Platform\Http\Controllers\Api\MediaController;
use Konventix\Platform\Http\Controllers\Api\ModerationController;
use Konventix\Platform\Http\Controllers\Api\OperatorController;
use Konventix\Platform\Http\Controllers\Api\OperatorSettingsController;
use Konventix\Platform\Http\Controllers\Api\RoleApiController;
use Konventix\Platform\Http\Controllers\Api\RoleSyncController;
use Konventix\Platform\Http\Controllers\Api\StaticPageController;
use Konventix\Platform\Http\Controllers\Api\StorageSettingsController;
use Konventix\Platform\Http\Controllers\Api\ThemeCatalogueApiController;
use Konventix\Platform\Http\Controllers\Api\ThemeFontApiController;

Route::get('operator', OperatorController::class)->name('api.v1.operator');
// The operator's settings without the API and MCP switches (#741): API-only.
Route::get('operator/settings', [OperatorSettingsController::class, 'show'])->name('api.v1.operator.settings.show');
Route::put('operator/settings', [OperatorSettingsController::class, 'update'])->defaults('dryRunSafe', true)->name('api.v1.operator.settings.update');
Route::get('brands', [BrandController::class, 'index'])->name('api.v1.brands.index');
Route::post('brands', [BrandController::class, 'store'])->name('api.v1.brands.store');

// Roles and who holds them (#741): API-only, personal data on the reads. A dry run runs every guard
// and then writes nothing and leaves the permission cache alone (the Actions skip both), because a
// rolled-back grant must never be what that cache rebuilds from.
Route::prefix('roles')->group(function (): void {
    Route::get('/', [RoleApiController::class, 'index'])->defaults('personalData', true)->name('api.v1.roles.index');
    Route::post('/', [RoleApiController::class, 'store'])->defaults('dryRunSafe', true)->name('api.v1.roles.store');
    Route::get('candidates', [RoleApiController::class, 'candidates'])->defaults('personalData', true)->middleware('throttle:platform-user-search')->name('api.v1.roles.candidates');
    Route::get('{role}', [RoleApiController::class, 'show'])->whereUlid('role')->defaults('personalData', true)->name('api.v1.roles.show');
    Route::put('{role}', [RoleApiController::class, 'update'])->whereUlid('role')->defaults('dryRunSafe', true)->name('api.v1.roles.update');
    Route::post('{role}/members', [RoleApiController::class, 'assign'])->whereUlid('role')->defaults('dryRunSafe', true)->name('api.v1.roles.assign');
    Route::delete('{role}/members/{user}', [RoleApiController::class, 'revoke'])->whereUlid(['role', 'user'])->defaults('dryRunSafe', true)->name('api.v1.roles.revoke');
});

// The operator's theme catalogue and font list (#741): operator-only, no brand. A file (a theme document, a
// WOFF2 font) is a multipart upload with the limiter of the media upload; a font upload writes a file, so it
// has no dryRun, the theme imports write rows only.
Route::prefix('theme-catalogue')->group(function (): void {
    Route::get('/', [ThemeCatalogueApiController::class, 'index'])->name('api.v1.theme-catalogue.index');
    Route::post('/', [ThemeCatalogueApiController::class, 'store'])->defaults('dryRunSafe', true)->name('api.v1.theme-catalogue.store');
    Route::put('{theme}', [ThemeCatalogueApiController::class, 'update'])->whereUlid('theme')->defaults('dryRunSafe', true)->name('api.v1.theme-catalogue.update');
    Route::delete('{theme}', [ThemeCatalogueApiController::class, 'destroy'])->whereUlid('theme')->defaults('dryRunSafe', true)->name('api.v1.theme-catalogue.destroy');
    Route::post('{theme}:duplicate', [ThemeCatalogueApiController::class, 'duplicate'])->whereUlid('theme')->defaults('dryRunSafe', true)->name('api.v1.theme-catalogue.duplicate');
    Route::get('{theme}:export', [ThemeCatalogueApiController::class, 'export'])->whereUlid('theme')->name('api.v1.theme-catalogue.export');
});
Route::post('theme-catalogue:import', [ThemeCatalogueApiController::class, 'import'])->middleware('throttle:api-upload')->defaults('dryRunSafe', true)->name('api.v1.theme-catalogue.import');
Route::prefix('theme-fonts')->group(function (): void {
    Route::get('/', [ThemeFontApiController::class, 'index'])->name('api.v1.theme-fonts.index');
    Route::post('/', [ThemeFontApiController::class, 'store'])->middleware('throttle:api-upload')->name('api.v1.theme-fonts.store');
    Route::put('{font}', [ThemeFontApiController::class, 'update'])->whereUlid('font')->defaults('dryRunSafe', true)->name('api.v1.theme-fonts.update');
    Route::delete('{font}', [ThemeFontApiController::class, 'destroy'])->whereUlid('font')->defaults('dryRunSafe', true)->name('api.v1.theme-fonts.destroy');
});

Route::prefix('brands/{brand}')->group(function (): void {
    Route::get('/', [BrandController::class, 'show'])->name('api.v1.brands.show');
    // dryRun on a brand's identity and its features: database rows and after-commit cache bumps only. Not on
    // creating a brand or switching modules: both materialise default roles (the permission cache) and
    // creating announces BrandCreated to other modules.
    Route::put('/', [BrandController::class, 'update'])->defaults('dryRunSafe', true)->name('api.v1.brands.update');
    Route::get('modules', [BrandController::class, 'activation'])->name('api.v1.brands.modules.show');
    Route::put('modules', [BrandController::class, 'setModules'])->name('api.v1.brands.modules.update');
    Route::put('features', [BrandController::class, 'setFeatures'])->defaults('dryRunSafe', true)->name('api.v1.brands.features.update');
    Route::post('roles:sync', RoleSyncController::class)->name('api.v1.brands.roles.sync');
    Route::post('backfills/{name}', BackfillController::class)->where('name', '[a-z:-]+')->name('api.v1.brands.backfills');
    Route::get('footer', [FooterLinkController::class, 'show'])->name('api.v1.brands.footer.show');
    Route::put('footer-links', FooterLinkController::class)->defaults('dryRunSafe', true)->name('api.v1.brands.footer-links');
    Route::put('footer-columns', [FooterLinkController::class, 'columns'])->defaults('dryRunSafe', true)->name('api.v1.brands.footer-columns');
    Route::get('menu', [BrandMenuController::class, 'show'])->name('api.v1.brands.menu.show');
    Route::put('menu', [BrandMenuController::class, 'update'])->defaults('dryRunSafe', true)->name('api.v1.brands.menu.update');
    Route::get('static-pages', [StaticPageController::class, 'index'])->name('api.v1.brands.static-pages.index');
    Route::get('static-pages/{slug}', [StaticPageController::class, 'show'])->name('api.v1.brands.static-pages.show');
    Route::put('static-pages/{slug}', [StaticPageController::class, 'upsert'])->defaults('dryRunSafe', true)->name('api.v1.brands.static-pages');
    Route::delete('static-pages/{slug}', [StaticPageController::class, 'destroy'])->defaults('dryRunSafe', true)->name('api.v1.brands.static-pages.destroy');
    Route::get('media', [MediaController::class, 'index'])->name('api.v1.brands.media');
    // A file is written to disk, so no dryRun (a rollback cannot unwrite it) and a limiter of its own.
    Route::post('media', [MediaController::class, 'store'])->middleware('throttle:api-upload')->name('api.v1.brands.media.store');
    // Storage settings (#741): API-only. The Action writes one row and contacts nothing, so a dry run is honest.
    Route::get('storage-settings', [StorageSettingsController::class, 'show'])->name('api.v1.brands.storage-settings.show');
    Route::put('storage-settings', [StorageSettingsController::class, 'update'])->defaults('dryRunSafe', true)->name('api.v1.brands.storage-settings.update');
    Route::delete('media/{media}', [MediaController::class, 'destroy'])->whereUlid('media')->defaults('dryRunSafe', true)->name('api.v1.brands.media.destroy');
    // The moderation queue (#741): API-only. A comment's words are personal data. A decision is database rows and after-commit events (the recount is an upsert), so a dry run rolls back whole.
    Route::get('moderation', [ModerationController::class, 'index'])->defaults('personalData', true)->name('api.v1.brands.moderation.index');
    Route::post('moderation/comments/{comment}:approve', [ModerationController::class, 'approve'])->whereUlid('comment')->defaults('dryRunSafe', true)->name('api.v1.brands.moderation.approve');
    Route::post('moderation/comments/{comment}:hide', [ModerationController::class, 'hide'])->whereUlid('comment')->defaults('dryRunSafe', true)->name('api.v1.brands.moderation.hide');
    Route::post('moderation/comments/{comment}:remove', [ModerationController::class, 'remove'])->whereUlid('comment')->defaults('dryRunSafe', true)->name('api.v1.brands.moderation.remove');
    // Closing the reports on one target, all in one decision (#741). The target is the module's own subject type and id.
    Route::post('moderation/targets/{module}/{type}/{id}:resolve', [ModerationController::class, 'resolve'])->where(['module' => '[a-z][a-z-]{0,31}', 'type' => '[a-z][a-z-]{0,31}'])->whereUlid('id')->defaults('dryRunSafe', true)->name('api.v1.brands.moderation.resolve');
    // A brand's theme (#741). `theme:import` is a file upload; the reset forgets visitors' choices.
    Route::get('theme', [BrandThemeApiController::class, 'show'])->name('api.v1.brands.theme.show');
    Route::put('theme', [BrandThemeApiController::class, 'update'])->defaults('dryRunSafe', true)->name('api.v1.brands.theme.update');
    Route::post('theme:import', [BrandThemeApiController::class, 'import'])->middleware('throttle:api-upload')->defaults('dryRunSafe', true)->name('api.v1.brands.theme.import');
    Route::get('theme:export', [BrandThemeApiController::class, 'export'])->name('api.v1.brands.theme.export');
    Route::put('theme/settings', [BrandThemeApiController::class, 'settings'])->defaults('dryRunSafe', true)->name('api.v1.brands.theme.settings');
    Route::post('theme:reset-choices', [BrandThemeApiController::class, 'resetChoices'])->defaults('dryRunSafe', true)->name('api.v1.brands.theme.reset-choices');
    Route::get('imports/summary', ImportSummaryController::class)->name('api.v1.imports.summary');
});
