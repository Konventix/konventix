<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Konventix\Platform\Http\Controllers\Api\BackfillController;
use Konventix\Platform\Http\Controllers\Api\BrandController;
use Konventix\Platform\Http\Controllers\Api\BrandMenuController;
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

Route::get('operator', OperatorController::class)->name('api.v1.operator');
// The operator's settings without the API and MCP switches (#741): API-only.
Route::get('operator/settings', [OperatorSettingsController::class, 'show'])->name('api.v1.operator.settings.show');
Route::put('operator/settings', [OperatorSettingsController::class, 'update'])->name('api.v1.operator.settings.update');
Route::get('brands', [BrandController::class, 'index'])->name('api.v1.brands.index');
Route::post('brands', [BrandController::class, 'store'])->name('api.v1.brands.store');

// Roles and who holds them (#741): API-only, personal data on the reads. No dryRun: a role write also
// clears the permission cache, and a rolled-back grant must never be what that cache rebuilds from.
Route::prefix('roles')->group(function (): void {
    Route::get('/', [RoleApiController::class, 'index'])->defaults('personalData', true)->name('api.v1.roles.index');
    Route::post('/', [RoleApiController::class, 'store'])->name('api.v1.roles.store');
    Route::get('candidates', [RoleApiController::class, 'candidates'])->defaults('personalData', true)->middleware('throttle:platform-user-search')->name('api.v1.roles.candidates');
    Route::get('{role}', [RoleApiController::class, 'show'])->whereUlid('role')->defaults('personalData', true)->name('api.v1.roles.show');
    Route::put('{role}', [RoleApiController::class, 'update'])->whereUlid('role')->name('api.v1.roles.update');
    Route::post('{role}/members', [RoleApiController::class, 'assign'])->whereUlid('role')->name('api.v1.roles.assign');
    Route::delete('{role}/members/{user}', [RoleApiController::class, 'revoke'])->whereUlid(['role', 'user'])->name('api.v1.roles.revoke');
});

Route::prefix('brands/{brand}')->group(function (): void {
    Route::get('/', [BrandController::class, 'show'])->name('api.v1.brands.show');
    // No dryRun on the brand writes: they provision roles (permission cache), media usage and the host map.
    Route::put('/', [BrandController::class, 'update'])->name('api.v1.brands.update');
    Route::get('modules', [BrandController::class, 'activation'])->name('api.v1.brands.modules.show');
    Route::put('modules', [BrandController::class, 'setModules'])->name('api.v1.brands.modules.update');
    Route::put('features', [BrandController::class, 'setFeatures'])->name('api.v1.brands.features.update');
    Route::post('roles:sync', RoleSyncController::class)->name('api.v1.brands.roles.sync');
    Route::post('backfills/{name}', BackfillController::class)->where('name', '[a-z:-]+')->name('api.v1.brands.backfills');
    Route::get('footer', [FooterLinkController::class, 'show'])->name('api.v1.brands.footer.show');
    Route::put('footer-links', FooterLinkController::class)->name('api.v1.brands.footer-links');
    Route::put('footer-columns', [FooterLinkController::class, 'columns'])->name('api.v1.brands.footer-columns');
    Route::get('menu', [BrandMenuController::class, 'show'])->name('api.v1.brands.menu.show');
    Route::put('menu', [BrandMenuController::class, 'update'])->name('api.v1.brands.menu.update');
    Route::get('static-pages', [StaticPageController::class, 'index'])->name('api.v1.brands.static-pages.index');
    Route::get('static-pages/{slug}', [StaticPageController::class, 'show'])->name('api.v1.brands.static-pages.show');
    Route::put('static-pages/{slug}', [StaticPageController::class, 'upsert'])->name('api.v1.brands.static-pages');
    Route::delete('static-pages/{slug}', [StaticPageController::class, 'destroy'])->name('api.v1.brands.static-pages.destroy');
    Route::get('media', [MediaController::class, 'index'])->name('api.v1.brands.media');
    // A file is written to disk, so no dryRun (a rollback cannot unwrite it) and a limiter of its own.
    Route::post('media', [MediaController::class, 'store'])->middleware('throttle:api-upload')->name('api.v1.brands.media.store');
    // Storage settings (#741): API-only. The Action writes one row and contacts nothing, so a dry run is honest.
    Route::get('storage-settings', [StorageSettingsController::class, 'show'])->name('api.v1.brands.storage-settings.show');
    Route::put('storage-settings', [StorageSettingsController::class, 'update'])->defaults('dryRunSafe', true)->name('api.v1.brands.storage-settings.update');
    Route::delete('media/{media}', [MediaController::class, 'destroy'])->whereUlid('media')->name('api.v1.brands.media.destroy');
    // The moderation queue (#741): API-only. A comment's words are personal data. No dryRun: the recount is not a DB-only effect to roll back blindly.
    Route::get('moderation', [ModerationController::class, 'index'])->defaults('personalData', true)->name('api.v1.brands.moderation.index');
    Route::post('moderation/comments/{comment}:approve', [ModerationController::class, 'approve'])->whereUlid('comment')->name('api.v1.brands.moderation.approve');
    Route::post('moderation/comments/{comment}:hide', [ModerationController::class, 'hide'])->whereUlid('comment')->name('api.v1.brands.moderation.hide');
    Route::post('moderation/comments/{comment}:remove', [ModerationController::class, 'remove'])->whereUlid('comment')->name('api.v1.brands.moderation.remove');
    Route::get('imports/summary', ImportSummaryController::class)->name('api.v1.imports.summary');
});
