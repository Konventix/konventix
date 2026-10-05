<?php

declare(strict_types=1);

namespace Konventix\Community\Actions;

use BackedEnum;
use Illuminate\Contracts\Auth\Authenticatable;
use Konventix\Community\Models\Room;
use Konventix\Community\Presence\ConnectionState;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;

/**
 * Leaving removes only the caller's own entry, so the only rule is "in your
 * own name" — no room check (a person who just lost access may still say
 * goodbye).
 */
final class LeaveRoom implements AuthorizesRows, AuthorizingAction
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        $user = $arguments[1] ?? null;

        return $actor->type === ActorType::System
            || ($user instanceof Authenticatable && (string) $user->getAuthIdentifier() === $actor->id);
    }

    public function handle(Room $room, Authenticatable $user): void
    {
        app(ConnectionState::class)->leaveRoom($room, $user);
    }
}
