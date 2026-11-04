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
use Konventix\Community\Http\Controllers\ConnectController;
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

// Connect (#655, D-BDG-04/05). `auth` throughout: ConnectController answers a
// row that is not the signed-in person's with a 404. The GET beside the POST is
// where a signed-out viewer's "Connect" goes: `auth` sends them to the login
// with the URL as the intended one, and the GET sends them back to the profile.
// Every write shares the `community-connect` budget (CommunityServiceProvider);
// the day's cap on new requests is RequestConnection's.
Route::middleware('auth')->group(function (): void {
    Route::get('/u/{username}/connect', [ConnectController::class, 'start'])
        ->where('username', '[A-Za-z0-9._-]{1,64}')
        ->name('community.connect.start');

    Route::get('/my/contacts', [ConnectController::class, 'contacts'])
        ->name('community.contacts.index');

    Route::middleware('throttle:community-connect')->group(function (): void {
        Route::post('/u/{username}/connect', [ConnectController::class, 'request'])
            ->where('username', '[A-Za-z0-9._-]{1,64}')
            ->name('community.connect.request');

        Route::post('/my/contacts/{connection}/accept', [ConnectController::class, 'accept'])
            ->whereUlid('connection')
            ->name('community.contacts.accept');

        Route::post('/my/contacts/{connection}/decline', [ConnectController::class, 'decline'])
            ->whereUlid('connection')
            ->name('community.contacts.decline');

        Route::delete('/my/contacts/{connection}/request', [ConnectController::class, 'withdraw'])
            ->whereUlid('connection')
            ->name('community.contacts.withdraw');

        Route::post('/my/contacts/{connection}/block', [ConnectController::class, 'block'])
            ->whereUlid('connection')
            ->name('community.contacts.block');

        Route::delete('/my/contacts/{connection}', [ConnectController::class, 'remove'])
            ->whereUlid('connection')
            ->name('community.contacts.remove');
    });
});
