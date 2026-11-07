<?php

declare(strict_types=1);

/*
 * Community's token API (ADR-0073, #737): the moderation desk's routes
 * (`routes/admin/community.php`) over the same Queries and Actions. Loaded
 * under `/v1` with the `api-v1` group, which resolves the host, the token and
 * `{brand}` (inside the token's console scope). An event, competition or match
 * room is found by the console's own Queries, which hold the capability, the
 * console-scope reach and the brand's Community gate and are told the path's
 * brand, so another brand's room is a 404.
 *
 * The reads name people (authors, muted persons, blocked profiles) and are
 * `personalData`. The writes are API-only, no MCP tools (operator decision):
 * each is `dryRun`-safe (the Actions write in a transaction the dry run rolls
 * back, which also drops their broadcasts and audit entries) and audited with
 * the token that did it.
 */

use Illuminate\Support\Facades\Route;
use Konventix\Community\Http\Controllers\Api\HiddenProfilesApiController;
use Konventix\Community\Http\Controllers\Api\RoomApiController;
use Konventix\Community\Http\Controllers\Api\ShoutboxApiController;

Route::prefix('brands/{brand}')->group(function (): void {
    Route::prefix('events/{event}/shoutbox')->whereUlid('event')->group(function (): void {
        Route::get('/', [ShoutboxApiController::class, 'show'])->defaults('personalData', true)->name('api.v1.community.shoutbox.show');
        Route::post('lock', [ShoutboxApiController::class, 'lock'])->defaults('dryRunSafe', true)->name('api.v1.community.shoutbox.lock');
        Route::delete('lock', [ShoutboxApiController::class, 'unlock'])->defaults('dryRunSafe', true)->name('api.v1.community.shoutbox.unlock');
        Route::delete('messages/{message}', [ShoutboxApiController::class, 'remove'])->whereUlid('message')->defaults('dryRunSafe', true)->name('api.v1.community.shoutbox.messages.remove');
        Route::post('mutes/{user}', [ShoutboxApiController::class, 'mute'])->whereUlid('user')->defaults('dryRunSafe', true)->name('api.v1.community.shoutbox.mutes.store');
        Route::delete('mutes/{user}', [ShoutboxApiController::class, 'unmute'])->whereUlid('user')->defaults('dryRunSafe', true)->name('api.v1.community.shoutbox.mutes.destroy');
    });

    Route::prefix('rooms/{kind}/{subject}')->where(['kind' => 'competition|match'])->whereUlid('subject')->group(function (): void {
        Route::get('lines', [RoomApiController::class, 'lines'])->defaults('personalData', true)->name('api.v1.community.rooms.lines');
        Route::post('lock', [RoomApiController::class, 'lock'])->defaults('dryRunSafe', true)->name('api.v1.community.rooms.lock');
        Route::delete('lock', [RoomApiController::class, 'unlock'])->defaults('dryRunSafe', true)->name('api.v1.community.rooms.unlock');
        Route::delete('lines/{message}', [RoomApiController::class, 'remove'])->whereUlid('message')->defaults('dryRunSafe', true)->name('api.v1.community.rooms.remove');
        Route::post('mutes/{user}', [RoomApiController::class, 'mute'])->whereUlid('user')->defaults('dryRunSafe', true)->name('api.v1.community.rooms.mute');
    });

    Route::get('community/profiles/hidden', [HiddenProfilesApiController::class, 'index'])->defaults('personalData', true)->name('api.v1.community.profiles.hidden');
    Route::post('community/profiles/{user}/hidden', [HiddenProfilesApiController::class, 'store'])->whereUlid('user')->defaults('dryRunSafe', true)->name('api.v1.community.profiles.block');
    Route::delete('community/profiles/{user}/hidden', [HiddenProfilesApiController::class, 'destroy'])->whereUlid('user')->defaults('dryRunSafe', true)->name('api.v1.community.profiles.unhide');
});
