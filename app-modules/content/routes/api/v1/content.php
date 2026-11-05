<?php

declare(strict_types=1);

/*
 * Content's token API (ADR-0073, #663): the console's entry list, editor and
 * lifecycle (`routes/admin/content.php`) over the same Actions. Loaded under
 * `/v1` with the `api-v1` group, which resolves the host, the token and
 * `{brand}` (inside the token's console scope); an entry of another brand is a 404.
 *
 * Every write opts into `dryRun`: the Actions write inside a transaction the
 * dry run rolls back, which also drops the events after the commit, so a dry
 * run sends no mail, queues nothing and writes no audit entry.
 *
 * Publishing is silent unless the body says `notify: true`. Not here, on
 * purpose: the announcement test mail, comments and their moderation, and any
 * delete.
 */

use Illuminate\Support\Facades\Route;
use Konventix\Content\Http\Controllers\Api\EntryApiController;

Route::prefix('brands/{brand}/content')->group(function (): void {
    Route::get('entries', [EntryApiController::class, 'index'])->name('api.v1.content.entries.index');
    Route::post('entries', [EntryApiController::class, 'store'])->defaults('dryRunSafe', true)->name('api.v1.content.entries.store');
    Route::get('entries/{entry}', [EntryApiController::class, 'show'])->where('entry', '[^/:]+')->name('api.v1.content.entries.show');
    Route::put('entries/{entry}', [EntryApiController::class, 'update'])->where('entry', '[^/:]+')->defaults('dryRunSafe', true)->name('api.v1.content.entries.update');
    Route::post('entries/{entry}:publish', [EntryApiController::class, 'publish'])->where('entry', '[^/:]+')->defaults('dryRunSafe', true)->name('api.v1.content.entries.publish');
    Route::post('entries/{entry}:unpublish', [EntryApiController::class, 'unpublish'])->where('entry', '[^/:]+')->defaults('dryRunSafe', true)->name('api.v1.content.entries.unpublish');
    Route::post('entries/{entry}:archive', [EntryApiController::class, 'archive'])->where('entry', '[^/:]+')->defaults('dryRunSafe', true)->name('api.v1.content.entries.archive');
});
