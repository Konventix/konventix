<?php

declare(strict_types=1);

namespace Konventix\GameOps\Sessions;

use Konventix\GameOps\Models\Deployment;
use Konventix\GameOps\Models\GameMode;
use Konventix\GameOps\Models\MatchSession;
use Konventix\GameOps\Servers\LeaseKeys;
use Konventix\GameOps\Servers\LeaseRequest;

/**
 * The lease request for one deployment (spec §6.2, D-GOP-17): key
 * `konventix-<sessionId>-<attempt>`, the mode's template and TTL, the three
 * correlation labels. Everything comes from stored rows, so a retried job
 * sends the identical body. `SpawnpointDriver::acquire()` clamps the TTL to the template's max.
 */
final class LeaseRequests
{
    public static function for(MatchSession $session, Deployment $deployment): LeaseRequest
    {
        /** @var GameMode $mode */
        $mode = GameMode::withoutBrandScope()->findOrFail($session->game_mode_id);

        return new LeaseRequest(
            idempotencyKey: LeaseKeys::idempotencyKey($session, $deployment->attempt),
            template: $mode->spawnpoint_template,
            ttlSeconds: $mode->ttl_seconds,
            labels: [
                'konventix.match-id' => $session->competition_match_id,
                'konventix.session-id' => $session->id,
                'konventix.brand-id' => $session->brand_id,
            ],
        );
    }
}
