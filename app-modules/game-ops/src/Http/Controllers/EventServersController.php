<?php

declare(strict_types=1);

namespace Konventix\GameOps\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\GameOps\Servers\EventServersPage;

/**
 * `/events/{slug}/servers` (#760, D-GOP-19): the player's list of an event's
 * game servers with join links and live status, and the same page as JSON
 * for its refresh. Public to reach, but only a signed-in holder of a live
 * ticket for the event sees any server (`EventServersPage` decides); a
 * visitor and a person without a ticket read that the page needs one.
 * Never cached: the answer depends on who asks.
 */
final class EventServersController
{
    public function show(Request $request, string $slug, EventServersPage $page): Response
    {
        return Inertia::render('game-ops/EventServers', [
            'page' => $page->for($request->user(), $slug, route('game-ops.event.servers.feed', ['slug' => $slug], absolute: false)),
        ]);
    }

    public function feed(Request $request, string $slug, EventServersPage $page): JsonResponse
    {
        return new JsonResponse($page->for($request->user(), $slug, route('game-ops.event.servers.feed', ['slug' => $slug], absolute: false))->toArray());
    }
}
