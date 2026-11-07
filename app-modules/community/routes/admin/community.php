<?php

declare(strict_types=1);

/*
 * Community's operator-console routes (ADR-0029, design §8). Loaded by the
 * base ModuleServiceProvider from `routes/admin/`, wrapped in `web`, the
 * operator-host guard, `auth`, the console scope (`ResolveConsoleScope`, `SyncSelectionFromEventRoute`) and `can:platform.access-admin` — declare bare
 * routes here, never re-apply those.
 *
 * No `ensure-module` middleware either: the admin host resolves no brand to
 * gate on. `ModerationController` asks `ModuleGate::isActiveForBrand()` with
 * the room's own brand instead, and every method opens with
 * `ModerationRoomQuery`, which declares `ModerateCommunity` — capability,
 * never admission (D-COM-04).
 *
 * `{event}` is the event's ULID as a plain string: this module may not
 * import Event's model for implicit binding (ADR-0004). `{user}` is an
 * account ULID for the same reason.
 *
 * `/rooms/{kind}/{subject}` is the desk inbox's room panel (0.21.0 spec
 * A7.2); `RoomDeskController` is dispatcher-only and its Query asks the
 * room's subject.
 */

use Illuminate\Support\Facades\Route;
use Konventix\Community\Http\Controllers\HiddenProfilesController;
use Konventix\Community\Http\Controllers\ModerationController;
use Konventix\Community\Http\Controllers\RoomDeskController;

Route::prefix('/events/{event}/shoutbox')
    ->whereUlid('event')
    ->name('admin.events.shoutbox.')
    ->group(function (): void {
        Route::get('/', [ModerationController::class, 'show'])->name('show');

        // The three verbs of D-COM-08, and the queue they are worked from.
        Route::post('/lock', [ModerationController::class, 'lock'])->name('lock');
        Route::delete('/lock', [ModerationController::class, 'unlock'])->name('unlock');
        Route::delete('/messages/{message}', [ModerationController::class, 'remove'])->whereUlid('message')->name('messages.remove');
        Route::post('/mutes/{user}', [ModerationController::class, 'mute'])->whereUlid('user')->name('mutes.store');
        Route::delete('/mutes/{user}', [ModerationController::class, 'unmute'])->whereUlid('user')->name('mutes.destroy');
    });

// The profiles a moderator blocked (#110) and the way back — per brand: the
// block names the brand it was made on. `{brand}` and `{user}` are ULIDs;
// capability and scope are the dispatcher's (ADR-0015).
Route::get('/community/profiles', [HiddenProfilesController::class, 'index'])->name('admin.community.profiles.index');
Route::post('/community/profiles/{brand}', [HiddenProfilesController::class, 'store'])
    ->whereUlid('brand')->name('admin.community.profiles.block');
Route::delete('/community/profiles/{brand}/{user}/hidden', [HiddenProfilesController::class, 'destroy'])
    ->whereUlid(['brand', 'user'])->name('admin.community.profiles.unhide');

Route::prefix('/rooms/{kind}/{subject}')
    ->where(['kind' => 'competition|match'])
    ->whereUlid('subject')
    ->name('admin.rooms.')
    ->group(function (): void {
        Route::get('/lines', [RoomDeskController::class, 'lines'])->name('lines');
        Route::post('/lines', [RoomDeskController::class, 'post'])->middleware('throttle:room-desk-post')->name('post');
        Route::post('/read', [RoomDeskController::class, 'read'])->name('read');
        Route::delete('/lines/{message}', [RoomDeskController::class, 'remove'])->whereUlid('message')->name('remove');
        Route::post('/mutes/{user}', [RoomDeskController::class, 'mute'])->whereUlid('user')->name('mute');
        Route::post('/lock', [RoomDeskController::class, 'lock'])->name('lock');
        Route::delete('/lock', [RoomDeskController::class, 'unlock'])->name('unlock');
    });
