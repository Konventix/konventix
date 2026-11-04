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
 * The requester takes a pending request back (#655). The request
 * already used a slot of the day's budget, and withdrawing gives none back.
 */
final class WithdrawConnection implements AuthorizesRows, AuthorizingAction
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

        return $connection instanceof ProfileConnection && $connection->requester_id === $actor->id;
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

            $fresh->forceFill(['status' => ConnectStatus::Withdrawn, 'responded_at' => CarbonImmutable::now()->utc()])->save();
            $connection->setRawAttributes($fresh->getAttributes(), true);
        });

        return $connection;
    }
}
