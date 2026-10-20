<?php

declare(strict_types=1);

namespace Konventix\Platform\Actions;

use BackedEnum;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Models\AdminFavorite;

/**
 * Unpins one of the person's own favourites (step-5 R52); somebody else's
 * is refused. A system actor (a seeder, a job) may unpin any.
 */
final class RemoveAdminFavorite implements AuthorizesRows, AuthorizingAction
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        $user = $arguments[0] ?? null;

        $favorite = $arguments[1] ?? null;

        if (! $favorite instanceof AdminFavorite) {
            return false;
        }

        return $actor->type === ActorType::System
            || ($actor->type === ActorType::User
                && (string) $favorite->user_id === $actor->id
                && $user instanceof Authenticatable
                && (string) $user->getAuthIdentifier() === $actor->id);
    }

    public function handle(Authenticatable $user, AdminFavorite $favorite): void
    {
        DB::transaction(fn () => $favorite->delete());
    }
}
