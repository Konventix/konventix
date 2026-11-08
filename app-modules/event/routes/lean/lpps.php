<?php

declare(strict_types=1);

/*
 * Event's stateless public routes. Loaded by the base ModuleServiceProvider
 * from `routes/lean/` in the `lean` group (no session, no cookie), Event
 * being a kernel module with no module gate — declare bare routes here.
 */

use Illuminate\Support\Facades\Route;
use Konventix\Event\Http\Controllers\LanPartyDocumentController;
use Konventix\Platform\Http\Middleware\NoStoreResponses;

// The brand's LAN Party Publishing Standard v2 document (D-PUB-01, #757), on
// every brand host, 404 until the brand switches LPPS on (D-PUB-02). The same
// for every visitor, so it opts out of the group's `no-store`; the controller
// says how long a cache may keep it.
Route::get('/.well-known/lan-party.json', LanPartyDocumentController::class)
    ->withoutMiddleware(NoStoreResponses::class)
    ->name('event.lpps');
