<?php

declare(strict_types=1);

/*
 * Routes owned by the Community module.
 *
 * This file lives in `routes/web/`, one level deeper than Laravel's default, on
 * purpose: InterNACHI/modular auto-requires every `routes/*.php` with no
 * middleware at all. From here, the module's ServiceProvider is the only thing
 * that loads it, and it always wraps these routes in the `web` group plus —
 * for gateable modules — `ensure-module:community` (ADR-0003).
 *
 * So: declare bare routes here. Do not re-apply `web` or the module gate, and
 * never register these routes from routes/web.php.
 */

use Illuminate\Support\Facades\Route;
use Konventix\Community\Http\Controllers\ProfileController;
use Konventix\Community\Http\Controllers\RoomController;

// The account's public page (ADR-0051 §7, ADR-0052). Deliberately NOT in an
// auth group: a guest may view a `public` profile, and every other denial
// must read as 404 rather than a login redirect — the gate itself is
// `ProfileQuery` (through `ProfileAccess`), which ProfileController::show() runs.
Route::get('/u/{username}', [ProfileController::class, 'show'])
    ->where('username', '[A-Za-z0-9._-]{1,64}')
    ->middleware('guest-page-cache')
    ->name('community.profile.show');

// The event shoutbox (design §8). `auth` only: whether this member may read
// the wall is `RoomController`'s question — the room is derived from their
// own running event and `RoomMessagesQuery` (`RoomAccess`) decides, so a member nobody
// admitted gets a 404 rather than a redirect. `/live/shoutbox` sits beside
// Platform's `/live` hub and deliberately not behind its
// `ensure-active-event`, whose home-with-a-toast is the hub's answer, not
// this page's. Reports on a line go through Platform's interactions endpoint
// (`interactions.reports.store`, ADR-0076). Posting also passes the coarse half of D-COM-09's budget
// (`throttle:shoutbox-post`, `CommunityServiceProvider`).
Route::middleware('auth')->prefix('live/shoutbox')->name('community.shoutbox.')->group(function (): void {
    Route::get('/', [RoomController::class, 'show'])->name('show');
    Route::get('/messages', [RoomController::class, 'messages'])->name('messages');
    Route::post('/messages', [RoomController::class, 'store'])
        ->middleware('throttle:shoutbox-post')
        ->name('messages.store');
    Route::post('/presence', [RoomController::class, 'presence'])
        ->middleware('throttle:community-presence')
        ->name('presence');
    Route::delete('/presence', [RoomController::class, 'leave'])->name('presence.leave');
});

// Rooms of every kind (spec A3, ADR-0078), keyed by kind + subject because
// rooms are created lazily (contract). `auth` only: who may be in the room is
// the subject module's answer through `RoomQuery` — every refusal a 404
// (#324). The shoutbox routes above are the same controller for kind
// `event` with the subject taken from the member's running event.
Route::middleware('auth')
    ->prefix('live/rooms/{kind}/{subject}')
    ->where(['kind' => 'event|competition|match', 'subject' => '[0-9A-Za-z]{26}'])
    ->name('community.rooms.')
    ->group(function (): void {
        Route::get('/messages', [RoomController::class, 'roomMessages'])->name('messages');
        Route::post('/messages', [RoomController::class, 'roomStore'])
            ->middleware('throttle:shoutbox-post')
            ->name('messages.store');
        Route::post('/presence', [RoomController::class, 'roomPresence'])
            ->middleware('throttle:community-presence')
            ->name('presence');
        Route::delete('/presence', [RoomController::class, 'roomLeave'])->name('presence.leave');
        Route::post('/read', [RoomController::class, 'roomRead'])->name('read');
    });
