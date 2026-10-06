<?php

declare(strict_types=1);

namespace Konventix\GameOps\Http\Controllers\Webhooks;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Konventix\GameOps\Actions\AcceptSpawnpointEvent;
use Konventix\GameOps\Servers\Spawnpoint\SpawnpointWebhookInbox;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;

/**
 * Spawnpoint's webhook (spec §8.1, guide §6), answered in milliseconds:
 *
 * 1. Verify `X-Spawnpoint-Signature` over the raw body against every
 *    brand's secret (brands share Spawnpoint's one secret, so several
 *    can match). No match → 401.
 * 2. Parse. Not an event, or the header id differs from the body id →
 *    400 (Spawnpoint's bug; it retries and gives up after an hour).
 *    `build.*` → 200, informational only (guide §10).
 * 3. A `lease.*` event without our brand label is not ours → 200. A brand
 *    label that is not one of the brands whose secret matched → 401: a valid
 *    signature never lets one brand move another brand's lease.
 * 4. No deployment for the lease → 200; the resync (Task 20) and the
 *    one-minute reconcile own strangers. Otherwise record the receipt and
 *    queue the lease check (`AcceptSpawnpointEvent`).
 *
 * A rejection logs the reason, the source address and a truncated event
 * id, never the body or the signature (the Stripe controller's rule).
 */
final class SpawnpointWebhookController
{
    private const string EVENT_ID = '/^evt-[0-9a-f]{16}$/';

    public function __invoke(Request $request, SpawnpointWebhookInbox $inbox, ActionDispatcher $dispatcher): JsonResponse
    {
        $raw = $request->getContent();
        $brandIds = $inbox->brandsFor($raw, (string) $request->header('X-Spawnpoint-Signature', ''));

        if ($brandIds === []) {
            return $this->rejected($request, 'signature', 401);
        }

        $event = json_decode($raw, true);

        if (! is_array($event) || ! is_string($event['id'] ?? null) || preg_match(self::EVENT_ID, $event['id']) !== 1 || ! is_string($event['type'] ?? null)) {
            return $this->rejected($request, 'payload', 400);
        }

        $headerId = $request->header('X-Spawnpoint-Event-Id');

        if (is_string($headerId) && $headerId !== '' && ! hash_equals($event['id'], $headerId)) {
            return $this->rejected($request, 'payload', 400);
        }

        if (! str_starts_with($event['type'], 'lease.') || ! is_string($event['lease'] ?? null)) {
            return $this->received();
        }

        $labels = is_array($event['labels'] ?? null) ? $event['labels'] : [];
        $labelledBrand = $labels['konventix.brand-id'] ?? null;

        if ($labelledBrand === null) {
            return $this->received();
        }

        // Brands share Spawnpoint's one secret, so the signature proves only
        // a set of brands; the label must name one of them.
        if (! is_string($labelledBrand) || ! in_array($labelledBrand, $brandIds, true)) {
            return $this->rejected($request, 'brand', 401);
        }

        $brandId = $labelledBrand;

        $target = $inbox->deploymentFor($brandId, $event['lease'], $labels);

        if ($target === null) {
            Log::info('Spawnpoint event for a lease GameOps does not track; the resync takes care of it.', [
                'event_id' => mb_substr($event['id'], 0, 20),
                'lease' => $event['lease'],
            ]);

            return $this->received();
        }

        $dispatcher->as(Actor::system('game-ops:webhook-spawnpoint'))
            ->dispatch(AcceptSpawnpointEvent::class, $target->deployment, $event['id'], $target->delaySeconds);

        return $this->received();
    }

    private function received(): JsonResponse
    {
        return response()->json(['received' => true]);
    }

    private function rejected(Request $request, string $reason, int $status): JsonResponse
    {
        Log::warning('Spawnpoint webhook rejected.', [
            'reason' => $reason,
            'ip' => $request->ip(),
            'event_id' => mb_substr((string) $request->header('X-Spawnpoint-Event-Id', ''), 0, 20),
            'payload_bytes' => strlen($request->getContent()),
        ]);

        return response()->json(['error' => $reason], $status);
    }
}
