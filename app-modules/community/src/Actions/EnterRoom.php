<?php

declare(strict_types=1);

namespace Konventix\Community\Actions;

use BackedEnum;
use Illuminate\Contracts\Auth\Authenticatable;
use Konventix\Community\Enums\ConnectionStatus;
use Konventix\Community\Models\Room;
use Konventix\Community\Presence\ConnectionState;
use Konventix\Community\Rooms\RoomAccess;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;

/**
 * The room page's heartbeat (design §5): this person is connected and
 * looking at this room. Redis only (ADR-0067 decision 3). Allowed for a
 * reader of the room, in their own name; `ConnectionState::enterRoom()`
 * keeps its own check as a second net.
 */
final class EnterRoom implements AuthorizesRows, AuthorizingAction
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

        [$room, $user] = $arguments + [null, null];

        return $room instanceof Room
            && $user instanceof Authenticatable
            && $actor->principal !== null
            && (string) $user->getAuthIdentifier() === $actor->id
            && app(RoomAccess::class)->mayRead($actor->principal, $room);
    }

    public function handle(Room $room, Authenticatable $user, ConnectionStatus $status): void
    {
        $connections = app(ConnectionState::class);
        $connections->enterRoom($room, $user);

        if ($status === ConnectionStatus::Away) {
            $connections->away($room->brand_id, $user);
        } else {
            $connections->online($room->brand_id, $user);
        }
    }
}
