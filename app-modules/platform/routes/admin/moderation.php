<?php

declare(strict_types=1);

/*
 * The console's moderation queue (ADR-0076, D-INT-07). Loaded by the base
 * ModuleServiceProvider from `routes/admin/`, wrapped in `web`, the
 * operator-host guard, `auth`, the console scope and
 * `can:platform.access-admin`; every method opens with its own capability
 * check. A target outside the console scope answers 404.
 */

use Illuminate\Support\Facades\Route;
use Konventix\Platform\Http\Controllers\Admin\ModerationController;

Route::get('/moderation', [ModerationController::class, 'index'])->name('admin.moderation.index');
Route::post('/moderation/comments/{comment}/{verb}', [ModerationController::class, 'moderate'])
    ->whereUlid('comment')->whereIn('verb', ['approve', 'hide', 'remove'])->name('admin.moderation.comments.moderate');
Route::post('/moderation/targets/{module}/{type}/{id}', [ModerationController::class, 'resolve'])
    ->where(['module' => '[a-z][a-z-]{0,31}', 'type' => '[a-z][a-z-]{0,31}'])->whereUlid('id')->name('admin.moderation.targets.resolve');
