<?php

declare(strict_types=1);

namespace Konventix\GameOps\Actions;

use BackedEnum;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\GameOps\Enums\Permission;
use Konventix\GameOps\Jobs\HandleLeaseChanged;
use Konventix\GameOps\Models\Deployment;
use Konventix\GameOps\Models\WebhookReceipt;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * One verified Spawnpoint event, processed once (spec §8.1 steps 3–4).
 * The receipt's unique (`source`, `event_id`) index is the dedupe;
 * `insertOrIgnore` makes a duplicate, or two deliveries racing, a no-op
 * instead of a 500. The event itself is only a hint ("this lease
 * changed", guide §6): `HandleLeaseChanged` GETs the lease and
 * `ApplyLeasePhase` acts on the phase it finds.
 *
 * Reached only by the webhook, as `game-ops:webhook-spawnpoint`.
 *
 * @return bool false when the event id was seen before
 */
final class AcceptSpawnpointEvent implements AuthorizingAction
{
    public static function capability(): BackedEnum
    {
        return Permission::OperateSessions;
    }

    public function handle(Deployment $deployment, string $eventId, int $delaySeconds = 0): bool
    {
        return DB::transaction(function () use ($deployment, $eventId, $delaySeconds): bool {
            $inserted = WebhookReceipt::query()->insertOrIgnore([
                'id' => (string) Str::ulid(),
                'source' => 'spawnpoint',
                'event_id' => $eventId,
                'received_at' => CarbonImmutable::now(),
            ]);

            if ($inserted === 0) {
                return false;
            }

            $deploymentId = (string) $deployment->getKey();

            DB::afterCommit(static function () use ($deploymentId, $delaySeconds): void {
                HandleLeaseChanged::dispatch($deploymentId)->delay($delaySeconds);
            });

            return true;
        });
    }
}
