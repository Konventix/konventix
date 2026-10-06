<?php

declare(strict_types=1);

namespace Konventix\Community\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;
use Konventix\Community\Models\Room;
use Konventix\Community\Rooms\RoomAccess;
use Konventix\Community\Rooms\RoomResolver;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Rooms\RoomSubjectKind;

/**
 * The room of a subject, for a person who may read it (contract: rooms are
 * keyed by kind + subject, created lazily). Readability is asked of the
 * subject's module (`RoomAccess::readableSubject()`) **before** the room is
 * created, so a stranger never makes one appear; anybody refused gets
 * `AuthorizationDenied` — the surfaces' 404. A participant surface only:
 * it needs the resolved brand, so the console and system actors are
 * refused.
 *
 * @implements Query<Room>
 */
final class RoomQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    /**
     * @return Builder<Room>
     */
    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        [$kind, $subjectId] = $arguments + [null, null];

        if (! $kind instanceof RoomSubjectKind || ! is_string($subjectId)) {
            throw new InvalidArgumentException('RoomQuery reads the room of one kind and subject.');
        }

        $brandId = app(BrandContext::class)->id();

        if ($brandId === null
            || $actor->type !== ActorType::User
            || $actor->principal === null
            || app(RoomAccess::class)->readableSubject($actor->principal, $kind, $subjectId) === null) {
            throw new AuthorizationDenied('This room is not readable for this person.');
        }

        // A room that exists is read by anybody `readableSubject()` let in; one
        // that does not is created only for a viewer the subject itself lets
        // read, never for the moderation shortcut (final review C1).
        $resolver = app(RoomResolver::class);
        $room = $resolver->find($kind, $subjectId, $brandId)
            ?? (app(RoomAccess::class)->mayCreateRoom($actor->principal, $kind, $subjectId)
                ? $resolver->ensure($kind, $subjectId, $brandId)
                : null)
            ?? throw new AuthorizationDenied('This room is not readable for this person.');

        return Room::withoutBrandScope()->whereKey($room->id);
    }
}
