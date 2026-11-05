<?php

declare(strict_types=1);

/*
 * Agenda's token API (ADR-0073, #662): the programme editor's routes
 * (`routes/admin/agenda.php`) over the same Actions. Loaded under `/v1` with
 * the `api-v1` group, which resolves the host, the token and `{brand}` (inside
 * the token's console scope); the event below it is a ULID, read through the
 * same finder Queries as the console, so another brand's or another event's
 * row is a 404. Every endpoint asks `ModuleGate` itself: `/v1` is not behind
 * Pennant.
 *
 * Every write opts into `dryRun`: the Actions write inside a transaction the
 * dry run rolls back, which also drops their after-commit announcements (the
 * contract events, the audit entry), so a dry run sends and records nothing.
 * The three sets (tracks, places, competition selection) are whole-set
 * replacements, like the console's forms.
 *
 * Not here, on purpose: the public programme (a web page) and
 * `agenda:announce-items` (a backfill command).
 */

use Illuminate\Support\Facades\Route;
use Konventix\Agenda\Http\Controllers\Api\ItemApiController;
use Konventix\Agenda\Http\Controllers\Api\ProgrammeApiController;

Route::prefix('brands/{brand}/events/{event}/agenda')->group(function (): void {
    Route::get('tracks', [ProgrammeApiController::class, 'tracks'])->name('api.v1.agenda.tracks.index');
    Route::put('tracks', [ProgrammeApiController::class, 'replaceTracks'])->defaults('dryRunSafe', true)->name('api.v1.agenda.tracks.replace');
    Route::get('places', [ProgrammeApiController::class, 'places'])->name('api.v1.agenda.places.index');
    Route::put('places', [ProgrammeApiController::class, 'replacePlaces'])->defaults('dryRunSafe', true)->name('api.v1.agenda.places.replace');
    Route::get('competition-selection', [ProgrammeApiController::class, 'competitionSelection'])->name('api.v1.agenda.competition-selection.show');
    Route::put('competition-selection', [ProgrammeApiController::class, 'replaceCompetitionSelection'])->defaults('dryRunSafe', true)->name('api.v1.agenda.competition-selection.replace');

    Route::get('items', [ItemApiController::class, 'index'])->name('api.v1.agenda.items.index');
    Route::post('items', [ItemApiController::class, 'store'])->defaults('dryRunSafe', true)->name('api.v1.agenda.items.store');
    Route::put('items/{item}', [ItemApiController::class, 'update'])->defaults('dryRunSafe', true)->name('api.v1.agenda.items.update');
    Route::post('items/{item}:publish', [ItemApiController::class, 'publish'])->where('item', '[^/:]+')->defaults('dryRunSafe', true)->name('api.v1.agenda.items.publish');
    Route::post('items/{item}:cancel', [ItemApiController::class, 'cancel'])->where('item', '[^/:]+')->defaults('dryRunSafe', true)->name('api.v1.agenda.items.cancel');
    Route::delete('items/{item}', [ItemApiController::class, 'destroy'])->defaults('dryRunSafe', true)->name('api.v1.agenda.items.destroy');
});
