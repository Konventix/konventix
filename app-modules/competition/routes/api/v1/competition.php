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
 * The lifecycle is one route per arrow (publish, unpublish, close-signup,
 * reopen-signup, start, cancel), not the console's `/transition`, so each
 * carries its own hint. Stages (add, remove, the plan) and the board's pauses
 * are here too, with two reads the console has no route for (the stage list
 * and the pause list) because a client could not otherwise find the ids the
 * writes address. The second round (#687) adds finish, the edit of a later
 * stage (#681), the entries (the list, and an organizer entering a person,
 * #680) and no more. Not here, on purpose: withdraw, decline, disqualify and
 * fill-up of an entry, the team edits, the check-in and tournament desks
 * (results, brackets, call to play), the chat desk and the self-service
 * routes.
 *
 * Every write above is dry-run safe on the same ground: the Actions write in a
 * transaction and everything outside the database (read-model projections,
 * the board's refresh and projected end, the audit entry) follows the commit.
 */

use Illuminate\Support\Facades\Route;
use Konventix\Competition\Http\Controllers\Api\CompetitionApiController;
use Konventix\Competition\Http\Controllers\Api\CompetitionPrizesApiController;
use Konventix\Competition\Http\Controllers\Api\DisciplineApiController;
use Konventix\Competition\Http\Controllers\Api\EntrantApiController;
use Konventix\Competition\Http\Controllers\Api\PauseApiController;
use Konventix\Competition\Http\Controllers\Api\StageApiController;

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

    Route::post('competitions/{competition}:close-signup', [CompetitionApiController::class, 'closeSignup'])->where('competition', '[^/:]+')->defaults('dryRunSafe', true)->name('api.v1.competition.competitions.close-signup');
    Route::post('competitions/{competition}:reopen-signup', [CompetitionApiController::class, 'reopenSignup'])->where('competition', '[^/:]+')->defaults('dryRunSafe', true)->name('api.v1.competition.competitions.reopen-signup');
    Route::post('competitions/{competition}:start', [CompetitionApiController::class, 'start'])->where('competition', '[^/:]+')->defaults('dryRunSafe', true)->name('api.v1.competition.competitions.start');
    Route::post('competitions/{competition}:finish', [CompetitionApiController::class, 'finish'])->where('competition', '[^/:]+')->defaults('dryRunSafe', true)->name('api.v1.competition.competitions.finish');

    Route::get('competitions/{competition}/stages', [StageApiController::class, 'index'])->name('api.v1.competition.stages.index');
    Route::post('competitions/{competition}/stages', [StageApiController::class, 'store'])->defaults('dryRunSafe', true)->name('api.v1.competition.stages.store');
    Route::put('competition-stages/{stage}', [StageApiController::class, 'update'])->defaults('dryRunSafe', true)->name('api.v1.competition.stages.update');
    Route::delete('competition-stages/{stage}', [StageApiController::class, 'destroy'])->defaults('dryRunSafe', true)->name('api.v1.competition.stages.destroy');
    Route::post('competition-stages/{stage}:pair-next-round', [StageApiController::class, 'pairNextRound'])->where('stage', '[^/:]+')->defaults('dryRunSafe', true)->name('api.v1.competition.stages.pair-next-round');
    Route::put('competition-stages/{stage}/plan', [StageApiController::class, 'plan'])->defaults('dryRunSafe', true)->name('api.v1.competition.stages.plan');

    Route::get('competitions/{competition}/entrants', [EntrantApiController::class, 'index'])->defaults('personalData', true)->name('api.v1.competition.entrants.index');
    Route::post('competitions/{competition}/entrants', [EntrantApiController::class, 'store'])->defaults('dryRunSafe', true)->name('api.v1.competition.entrants.store');

    Route::get('competition-pauses', [PauseApiController::class, 'index'])->name('api.v1.competition.pauses.index');
    Route::post('competition-pauses', [PauseApiController::class, 'store'])->defaults('dryRunSafe', true)->name('api.v1.competition.pauses.store');
    Route::put('competition-pauses/{pause}', [PauseApiController::class, 'update'])->defaults('dryRunSafe', true)->name('api.v1.competition.pauses.update');
    Route::delete('competition-pauses/{pause}', [PauseApiController::class, 'destroy'])->defaults('dryRunSafe', true)->name('api.v1.competition.pauses.destroy');

    Route::get('competitions/{competition}/prizes', [CompetitionPrizesApiController::class, 'show'])->name('api.v1.competition.prizes.show');
    Route::put('competitions/{competition}/prizes', [CompetitionPrizesApiController::class, 'update'])->defaults('dryRunSafe', true)->name('api.v1.competition.prizes.update');
});
