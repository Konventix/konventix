<?php

declare(strict_types=1);

/*
 * Sponsoring's operator-console routes (ADR-0029, event sponsors design §4).
 * Loaded by the base ModuleServiceProvider from `routes/admin/`, wrapped in
 * `web`, the operator-host guard, `auth`, the console scope and
 * `can:platform.access-admin` — declare bare routes here, never re-apply
 * those.
 *
 * No `ensure-module` middleware: the admin host resolves no brand to gate on.
 * `ScopesToOperator` asks `ModuleGate::isActiveForBrand()` per brand instead,
 * and every controller method opens with `Gate::authorize(...)`.
 *
 * `{sponsor}` (and `{event}`) is a ULID as a plain string: rows are
 * loaded through `ScopesToOperator`, never implicit binding.
 */

use Illuminate\Support\Facades\Route;
use Konventix\Sponsoring\Http\Controllers\Admin\CompetitionSponsorsController;
use Konventix\Sponsoring\Http\Controllers\Admin\EventSponsorsController;
use Konventix\Sponsoring\Http\Controllers\Admin\SponsorAdminController;
use Konventix\Sponsoring\Http\Controllers\Admin\SponsorChoicesController;

// The block editors' sponsor list (JSON). Its own capability check: page
// editors may ask as well as sponsor managers.
Route::get('/sponsors/choices', SponsorChoicesController::class)->name('admin.sponsors.choices');
Route::get('/sponsors', [SponsorAdminController::class, 'index'])->name('admin.sponsors.index');
Route::get('/sponsors/create', [SponsorAdminController::class, 'create'])->name('admin.sponsors.create');
Route::post('/sponsors', [SponsorAdminController::class, 'store'])->name('admin.sponsors.store');
Route::get('/sponsors/{sponsor}/edit', [SponsorAdminController::class, 'edit'])->name('admin.sponsors.edit');
Route::put('/sponsors/{sponsor}', [SponsorAdminController::class, 'update'])->name('admin.sponsors.update');
Route::delete('/sponsors/{sponsor}', [SponsorAdminController::class, 'destroy'])->name('admin.sponsors.destroy');

// Event › Sponsors (design §4): `sponsoring.select-event-sponsors`, then the
// operator scope through Sponsoring's own event summary.
Route::get('/events/{event}/sponsors', [EventSponsorsController::class, 'edit'])->name('admin.events.sponsors.edit');
Route::put('/events/{event}/sponsors', [EventSponsorsController::class, 'update'])->name('admin.events.sponsors.update');

// Competition › Sponsors (competition sponsors and prizes design §4): the
// event selection's capability, then the operator scope through Sponsoring's
// own competition summary.
Route::get('/competitions/{competition}/sponsors', [CompetitionSponsorsController::class, 'edit'])->name('admin.competitions.sponsors.edit');
Route::put('/competitions/{competition}/sponsors', [CompetitionSponsorsController::class, 'update'])->name('admin.competitions.sponsors.update');
