<?php

declare(strict_types=1);

/*
 * Platform's interactions endpoints (ADR-0076). Bare routes: the provider
 * wraps them in `web` (routes/web/, `.ai/rules/providers.md`). Reading is
 * open to whoever the subject type lets view; every write needs an account
 * and passes one of the three per-user limiters (spec §3).
 */

use Illuminate\Support\Facades\Route;
use Konventix\Platform\Http\Controllers\Interactions\CommentController;
use Konventix\Platform\Http\Controllers\Interactions\ReactionController;
use Konventix\Platform\Http\Controllers\Interactions\ReportController;
use Konventix\Platform\Http\Controllers\Interactions\SubjectCommentController;

Route::prefix('interactions')->name('interactions.')->group(function (): void {
    $subject = '/{module}/{type}/{id}';
    $where = ['module' => '[a-z][a-z-]{0,31}', 'type' => '[a-z][a-z-]{0,31}', 'id' => '[0-9A-HJKMNP-TV-Za-hjkmnp-tv-z]{26}'];

    Route::get($subject.'/comments', [SubjectCommentController::class, 'index'])->where($where)->name('comments.index');

    Route::middleware('auth')->group(function () use ($subject, $where): void {
        Route::post($subject.'/comments', [SubjectCommentController::class, 'store'])->where($where)->middleware('throttle:interactions-comment')->name('comments.store');
        Route::post($subject.'/reaction', [ReactionController::class, 'storeSubject'])->where($where)->middleware('throttle:interactions-react')->name('reaction.store');
        Route::delete($subject.'/reaction', [ReactionController::class, 'destroySubject'])->where($where)->middleware('throttle:interactions-react')->name('reaction.destroy');
        Route::post($subject.'/reports', [ReportController::class, 'subject'])->where($where)->middleware('throttle:interactions-report')->name('reports.store');

        Route::post('/comments/{comment}/replies', [CommentController::class, 'reply'])->whereUlid('comment')->middleware('throttle:interactions-comment')->name('comments.reply');
        Route::delete('/comments/{comment}', [CommentController::class, 'destroy'])->whereUlid('comment')->name('comments.destroy');
        Route::post('/comments/{comment}/reaction', [ReactionController::class, 'storeComment'])->whereUlid('comment')->middleware('throttle:interactions-react')->name('comments.reaction.store');
        Route::delete('/comments/{comment}/reaction', [ReactionController::class, 'destroyComment'])->whereUlid('comment')->middleware('throttle:interactions-react')->name('comments.reaction.destroy');
        Route::post('/comments/{comment}/reports', [ReportController::class, 'comment'])->whereUlid('comment')->middleware('throttle:interactions-report')->name('comments.reports.store');
    });
});
