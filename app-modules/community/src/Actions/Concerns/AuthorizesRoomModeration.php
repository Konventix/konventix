<?php

declare(strict_types=1);

namespace Konventix\Community\Actions\Concerns;

use BackedEnum;
use Konventix\Community\Models\Message;
use Konventix\Community\Models\Room;
use Konventix\Community\Rooms\RoomAccess;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\Capability;

/**
 * The moderator verbs (spec D2): the capability is `Authenticated` so that a
 * subject's own staff — a competition desk without
 * `community.moderate-community` — can moderate the rooms its module grants
 * (`RoomAccess::mayModerate()`); the rule itself is the room's. A user actor
 * acts only in their own name. The moderation queue and other system
 * callers pass as `Actor::system('community:…')`.
 */
trait AuthorizesRoomModeration
{
    public static function capability(): BackedEnum
    {
        return Capability::AuthenticatedOrToken;
    }

    private function moderates(Actor $actor, mixed $subject, ?string $actingUserId): bool
    {
        if ($actor->type === ActorType::System) {
            return true;
        }

        $room = match (true) {
            $subject instanceof Room => $subject,
            $subject instanceof Message => Room::withoutBrandScope()->find($subject->room_id),
            default => null,
        };

        if (! $room instanceof Room || $actor->principal === null) {
            return false;
        }

        if ($actingUserId !== null && $actingUserId !== $actor->id) {
            return false;
        }

        // An API token is its own actor and has no user id (#737): it acts
        // with null, and the audit entry names it. It may not claim to be a
        // person.
        if ($actor->type === ActorType::ApiToken && $actingUserId !== null) {
            return false;
        }

        return app(RoomAccess::class)->mayModerate($actor->principal, $room);
    }
}
