<?php

declare(strict_types=1);

/*
 * Sponsoring's token API (ADR-0073, #664): the console's routes
 * (`routes/admin/sponsoring.php`) over the same Queries and Actions. Loaded
 * under `/v1` with the `api-v1` group, which resolves the host, the token and
 * `{brand}` (inside the token's console scope); a sponsor, event or
 * competition below it is a ULID read through the same finders as the
 * console, so another brand's row is a 404.
 *
 * Every write opts into `dryRun`: the Actions write inside a transaction the
 * dry run rolls back, which also drops their after-commit work (audit entry,
 * cache bumps), so a dry run records and changes nothing. A `POST` takes an
 * `Idempotency-Key`, so a retried create acts once.
 *
 * Logos are media-library ids: a client uploads the file with Platform's
 * `POST brands/{brand}/media` (#736) or picks one from `GET brands/{brand}/media`,
 * then sets the id here. Not here, on purpose: the page-builder blocks.
 */

use Illuminate\Support\Facades\Route;
use Konventix\Sponsoring\Http\Controllers\Api\SponsorApiController;
use Konventix\Sponsoring\Http\Controllers\Api\SponsorSelectionApiController;

Route::prefix('brands/{brand}')->group(function (): void {
    Route::get('sponsors', [SponsorApiController::class, 'index'])->name('api.v1.sponsors.index');
    Route::post('sponsors', [SponsorApiController::class, 'store'])->defaults('dryRunSafe', true)->name('api.v1.sponsors.store');
    Route::put('sponsors/{sponsor}', [SponsorApiController::class, 'update'])->defaults('dryRunSafe', true)->name('api.v1.sponsors.update');
    Route::delete('sponsors/{sponsor}', [SponsorApiController::class, 'destroy'])->defaults('dryRunSafe', true)->name('api.v1.sponsors.destroy');

    Route::get('events/{event}/sponsors', [SponsorSelectionApiController::class, 'event'])->name('api.v1.events.sponsors.show');
    Route::put('events/{event}/sponsors', [SponsorSelectionApiController::class, 'setEvent'])->defaults('dryRunSafe', true)->name('api.v1.events.sponsors.set');
    Route::get('competitions/{competition}/sponsors', [SponsorSelectionApiController::class, 'competition'])->name('api.v1.competitions.sponsors.show');
    Route::put('competitions/{competition}/sponsors', [SponsorSelectionApiController::class, 'setCompetition'])->defaults('dryRunSafe', true)->name('api.v1.competitions.sponsors.set');
});
