<?php

declare(strict_types=1);

/*
 * Notifications → Chains (#649 AP3): who is paged for each notice type, in
 * which order and after how long, and the notice groups the stages name.
 * Loaded by the base ModuleServiceProvider from `routes/admin/` inside the
 * console middleware — declare bare routes. Operator-only
 * (`messaging.manage-notice-chains`), authorized in the controllers. The
 * member search is the account search the role assignment uses, with
 * operator reach, under the same throttle.
 */

use Illuminate\Support\Facades\Route;
use Konventix\Messaging\Http\Controllers\Admin\NoticeChainsAdminController;
use Konventix\Messaging\Http\Controllers\Admin\NoticeGroupAdminController;

Route::get('/notifications/chains', [NoticeChainsAdminController::class, 'index'])
    ->name('admin.notifications.chains.index');
Route::get('/notifications/chains/members', [NoticeChainsAdminController::class, 'members'])
    ->middleware('throttle:platform-user-search')
    ->name('admin.notifications.chains.members');
Route::put('/notifications/chains/{type}', [NoticeChainsAdminController::class, 'update'])
    ->where('type', '[a-z0-9.-]+')
    ->name('admin.notifications.chains.update');
Route::post('/notifications/groups', [NoticeGroupAdminController::class, 'store'])
    ->name('admin.notifications.groups.store');
Route::put('/notifications/groups/{noticeGroup}', [NoticeGroupAdminController::class, 'update'])
    ->whereUlid('noticeGroup')
    ->name('admin.notifications.groups.update');
Route::delete('/notifications/groups/{noticeGroup}', [NoticeGroupAdminController::class, 'destroy'])
    ->whereUlid('noticeGroup')
    ->name('admin.notifications.groups.destroy');
