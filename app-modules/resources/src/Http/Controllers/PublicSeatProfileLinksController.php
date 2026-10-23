<?php

declare(strict_types=1);

namespace Konventix\Resources\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\Resources\Data\PublicSeatProfileLinksData;
use Konventix\Resources\Data\PublicSeatProfileLinksRequestData;
use Konventix\Resources\Support\PublicSeatProfileLinks;

/**
 * The seat card's per-viewer half (D-RES-18, ADR-0093): which of the handles on
 * a public seat plan's card the signed-in viewer may open a profile of. Behind
 * `auth` and a throttle, and the answer is private and never stored — like
 * `MySeatplanController`, the block's other viewer-dependent fetch. Guests never
 * call it: the shared occupancy already carries the link a guest may follow.
 *
 * The decision is `PublicSeatProfileLinks`': it answers only for handles that
 * the plan's own cached occupancy names. An unpublished or unknown plan is a
 * 404 here too.
 */
final class PublicSeatProfileLinksController
{
    public function show(Request $request, string $event, string $plan, PublicSeatProfileLinks $links): JsonResponse
    {
        $asked = PublicSeatProfileLinksRequestData::validateAndCreate($request->query());

        $answer = $links->forViewer($event, $plan, $asked->handles, $request->user());

        abort_if($answer === null, 404);

        $payload = (new PublicSeatProfileLinksData(links: $answer))->toArray();
        // An empty answer is `{}` on the wire, not `[]`: the client reads a map.
        $payload['links'] = (object) $payload['links'];

        return response()->json($payload)->header('Cache-Control', 'private, no-store');
    }
}
