<?php

declare(strict_types=1);

namespace Konventix\Resources\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Konventix\Resources\Support\MySeatplanReader;

/**
 * The signed-in viewer's own seats on a public plan (D-RES-07), fetched by
 * the block after it has loaded so the block itself stays cacheable and the
 * same for everybody. Behind `auth`; the answer is private and never stored.
 *
 * The reader's two own-row Queries are the whole decision (ADR-0015 R12):
 * somebody with no ticket for the event gets an empty list and no link, and
 * never another person's seat. An unpublished or unknown plan is a 404 here
 * too, so the endpoint is no way to ask which plans exist.
 */
final class MySeatplanController
{
    public function show(string $event, string $plan, MySeatplanReader $reader): JsonResponse
    {
        $seats = $reader->forPublishedPlan($event, $plan);

        abort_if($seats === null, 404);

        return response()->json($seats)->header('Cache-Control', 'private, no-store');
    }
}
