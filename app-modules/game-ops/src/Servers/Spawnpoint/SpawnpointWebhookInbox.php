<?php

declare(strict_types=1);

namespace Konventix\GameOps\Servers\Spawnpoint;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use JsonException;
use Konventix\GameOps\Enums\ConnectionKind;
use Konventix\GameOps\Enums\DeploymentProvider;
use Konventix\GameOps\Enums\DeploymentState;
use Konventix\GameOps\Models\Deployment;
use Konventix\GameOps\Models\GameOpsConnection;
use Konventix\GameOps\Servers\LeaseKeys;

/**
 * The lookups behind Spawnpoint's webhook (spec §8.1), kept out of the
 * controller (D-GOP-15: controllers never query models).
 *
 * `brandsFor()`: Spawnpoint signs every event with one secret per install
 * and posts to one URL, and each brand's connection row holds a copy of
 * that secret (D-GOP-07), so several brands usually share it. The raw body
 * is checked against every configured brand secret with `hash_equals` and
 * the result is every brand that verifies; the controller then picks the
 * one the lease's label names. An empty secret is skipped, never compared:
 * an HMAC keyed with '' is one anyone can compute. A row that cannot be
 * decrypted is logged (id only) and skipped.
 *
 * `deploymentFor()`: the deployment carrying the event's lease id. When
 * the event outruns `RecordLeaseRequested` (Review Focus 2), the lease id
 * is not stored yet. The event's `konventix.session-id` label then names
 * the session, and its pending deployment is the target if the lease id
 * is the one this attempt's Idempotency-Key derives (Task 10's
 * `LeaseKeys`, the single owner of that format and of the contract's
 * `LeaseId` derivation). Any other lease is a stranger and left to the
 * resync (Task 20).
 */
final class SpawnpointWebhookInbox
{
    /**
     * @return list<string> every brand whose webhook secret verifies the signature
     */
    public function brandsFor(string $raw, string $signature): array
    {
        if (preg_match('/^sha256=[0-9a-f]{64}$/', $signature) !== 1) {
            return [];
        }

        $brands = [];

        foreach (GameOpsConnection::withoutBrandScope()->where('kind', ConnectionKind::Spawnpoint->value)->lazyById() as $connection) {
            try {
                $secret = $connection->secret('webhook_hmac');
            } catch (DecryptException|JsonException) {
                // One unreadable row must not take the endpoint down for
                // every other brand (Spawnpoint would retry for an hour).
                Log::warning('A GameOps connection could not be decrypted while verifying a Spawnpoint webhook.', ['connection_id' => $connection->id]);

                continue;
            }

            if ($secret === null || $secret === '') {
                continue;
            }

            if (hash_equals('sha256='.hash_hmac('sha256', $raw, $secret), $signature)) {
                $brands[] = (string) $connection->brand_id;
            }
        }

        return $brands;
    }

    /**
     * @param  array<string, mixed>  $labels
     */
    public function deploymentFor(string $brandId, string $leaseId, array $labels): ?InboxTarget
    {
        /** @var Deployment|null $known */
        $known = Deployment::withoutBrandScope()->forBrand($brandId)->where('lease_id', $leaseId)->first();

        if ($known !== null) {
            return new InboxTarget($known, 0);
        }

        $sessionId = $labels['konventix.session-id'] ?? null;

        if (! is_string($sessionId) || ! Str::isUlid($sessionId)) {
            return null;
        }

        /** @var Deployment|null $pending */
        $pending = Deployment::withoutBrandScope()
            ->forBrand($brandId)
            ->where('match_session_id', $sessionId)
            ->where('provider', DeploymentProvider::Spawnpoint->value)
            ->where('state', DeploymentState::Requested->value)
            ->whereNull('lease_id')
            ->latest('created_at')
            ->first();

        if ($pending === null) {
            return null;
        }

        $expected = LeaseKeys::leaseIdFor(LeaseKeys::idempotencyKeyFor($sessionId, $pending->attempt));

        return hash_equals($expected, $leaseId) ? new InboxTarget($pending, 5) : null;
    }
}
