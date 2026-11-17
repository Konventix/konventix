<?php

declare(strict_types=1);

namespace Konventix\GameOps\Sessions;

use Konventix\GameOps\Models\Deployment;
use Konventix\GameOps\Models\GameMode;
use Konventix\GameOps\Models\MatchSession;
use Konventix\GameOps\Servers\LeaseKeys;
use Konventix\GameOps\Servers\LeaseRequest;
use Konventix\GameOps\Servers\ProviderMisconfigured;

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

        // Only a `spawnpoint` mode has them. A mode switched to another
        // provisioning between the start and this job fails the allocation
        // (not retryable), like a connection that is not there.
        if ($mode->spawnpoint_template === null || $mode->ttl_seconds === null) {
            throw new ProviderMisconfigured('This mode no longer names a Spawnpoint template.');
        }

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
