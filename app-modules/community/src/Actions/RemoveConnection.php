<?php

declare(strict_types=1);

namespace Konventix\Community\Actions;

use BackedEnum;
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
 * Either side ends an accepted connection (#655): both lose the contact and
 * the other's handles at once (D-BDG-05). The row is deleted, so nothing
 * remains that says they ever connected; the other person is not told. Asking
 * again is possible and counts against the day's budget like any request.
 */
final class RemoveConnection implements AuthorizesRows, AuthorizingAction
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

        return $connection instanceof ProfileConnection && $connection->involves($actor->id);
    }

    /**
     * @throws ConnectRefused when the connection is not an accepted one
     */
    public function handle(ProfileConnection $connection): void
    {
        DB::transaction(function () use ($connection): void {
            $fresh = ProfileConnection::withoutBrandScope()->whereKey($connection->getKey())->lockForUpdate()->first();

            if ($fresh === null || $fresh->status !== ConnectStatus::Accepted) {
                throw ConnectRefused::notOpen();
            }

            $fresh->delete();
        });
    }
}
