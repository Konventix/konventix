<?php

declare(strict_types=1);

namespace Konventix\Community\Actions;

use BackedEnum;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Konventix\Community\Enums\ConnectStatus;
use Konventix\Community\Exceptions\ConnectRefused;
use Konventix\Community\Models\ProfileConnection;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;

/**
 * The addressee turns a pending request down (#655). The requester is not
 * told; for {@see RequestConnection::DECLINE_COOLDOWN_DAYS} days they cannot
 * ask again (the request then reads as "not possible right now").
 */
final class DeclineConnection implements AuthorizesRows, AuthorizingAction
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        if ($actor->type === ActorType::System) {
            return true;
        }

        $connection = $arguments[0] ?? null;

        return $connection instanceof ProfileConnection && $connection->addressee_id === $actor->id;
    }

    /**
     * @throws ConnectRefused when the request is no longer open
     */
    public function handle(ProfileConnection $connection): ProfileConnection
    {
        DB::transaction(function () use ($connection): void {
            $fresh = ProfileConnection::withoutBrandScope()->whereKey($connection->getKey())->lockForUpdate()->firstOrFail();

            if ($fresh->status !== ConnectStatus::Pending) {
                throw ConnectRefused::notOpen();
            }

            $now = CarbonImmutable::now()->utc();
            $fresh->forceFill(['status' => ConnectStatus::Declined, 'responded_at' => $now, 'declined_at' => $now])->save();
            $connection->setRawAttributes($fresh->getAttributes(), true);
        });

        return $connection;
    }
}
