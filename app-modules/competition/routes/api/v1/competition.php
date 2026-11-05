<?php

declare(strict_types=1);

/*
 * Competition's token API (ADR-0073, #666): the planning half of the console's
 * routes (`routes/admin/competition.php`) over the same Actions. Loaded under
 * `/v1` with the `api-v1` group, which resolves the host, the token and
 * `{brand}` (inside the token's console scope); the competition or discipline
 * below it is read through the console's finder Queries pinned to that brand,
 * so another brand's row is a 404.
 *
 * Every write opts into `dryRun`: each Action writes inside a transaction the
 * dry run rolls back, which also drops everything that follows its commit (the
 * Agenda, Sponsoring and Resources read models, the board's refresh, the
 * audit entry, ticket locks, retracted matches).
 *
 * The lifecycle is one route per arrow (publish, unpublish, cancel), not the
 * console's `/transition`, so each carries its own hint. Not here, on purpose:
 * stages, pauses and the plan, signup closing, start and finish, entrants, the
 * check-in and tournament desks (results, brackets, call to play), the chat
 * desk and the self-service routes.
 */

use Illuminate\Support\Facades\Route;
use Konventix\Competition\Http\Controllers\Api\CompetitionApiController;
use Konventix\Competition\Http\Controllers\Api\CompetitionPrizesApiController;
use Konventix\Competition\Http\Controllers\Api\DisciplineApiController;

Route::prefix('brands/{brand}')->group(function (): void {
    Route::get('disciplines', [DisciplineApiController::class, 'index'])->name('api.v1.competition.disciplines.index');
    Route::post('disciplines', [DisciplineApiController::class, 'store'])->defaults('dryRunSafe', true)->name('api.v1.competition.disciplines.store');
    Route::put('disciplines/{discipline}', [DisciplineApiController::class, 'update'])->defaults('dryRunSafe', true)->name('api.v1.competition.disciplines.update');

    Route::get('competitions', [CompetitionApiController::class, 'index'])->name('api.v1.competition.competitions.index');
    Route::post('competitions', [CompetitionApiController::class, 'store'])->defaults('dryRunSafe', true)->name('api.v1.competition.competitions.store');
    Route::get('competitions/{competition}', [CompetitionApiController::class, 'show'])->where('competition', '[^/:]+')->name('api.v1.competition.competitions.show');
    Route::put('competitions/{competition}', [CompetitionApiController::class, 'update'])->where('competition', '[^/:]+')->defaults('dryRunSafe', true)->name('api.v1.competition.competitions.update');
    Route::post('competitions/{competition}:publish', [CompetitionApiController::class, 'publish'])->where('competition', '[^/:]+')->defaults('dryRunSafe', true)->name('api.v1.competition.competitions.publish');
    Route::post('competitions/{competition}:unpublish', [CompetitionApiController::class, 'unpublish'])->where('competition', '[^/:]+')->defaults('dryRunSafe', true)->name('api.v1.competition.competitions.unpublish');
    Route::post('competitions/{competition}:cancel', [CompetitionApiController::class, 'cancel'])->where('competition', '[^/:]+')->defaults('dryRunSafe', true)->name('api.v1.competition.competitions.cancel');

    Route::get('competitions/{competition}/prizes', [CompetitionPrizesApiController::class, 'show'])->name('api.v1.competition.prizes.show');
    Route::put('competitions/{competition}/prizes', [CompetitionPrizesApiController::class, 'update'])->defaults('dryRunSafe', true)->name('api.v1.competition.prizes.update');
});
