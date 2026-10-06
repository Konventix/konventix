<?php

declare(strict_types=1);

namespace Konventix\GameOps\Sessions;

use Konventix\GameOps\Models\GameOpsConnection;

/**
 * Where TMT2 posts a session's events (spec §6.4, §8.4): the TMT2
 * connection's `webhook_base_url` (the public brand host or the in-cluster
 * Service, whichever TMT2 can reach) plus the route slice 4 serves. Built as
 * a string because the receiving host is not this request's host.
 */
final class HandlerWebhookUrl
{
    public static function for(GameOpsConnection $tmt2, string $sessionId): string
    {
        $base = $tmt2->secret('webhook_base_url') ?? (string) config('app.url');

        return rtrim($base, '/').'/api/game-ops/webhooks/tmt2/'.$sessionId;
    }
}
