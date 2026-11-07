<?php

declare(strict_types=1);

namespace Konventix\Community\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Community\Models\Room;
use Konventix\Community\Providers\CommunityServiceProvider;
use Konventix\Community\Rooms\RoomAccess;
use Konventix\Community\Rooms\RoomResolver;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Rooms\RoomSubjectKind;
use Konventix\Platform\Rooms\RoomSubjectRegistry;

/**
 * A competition or match room as the console's desk inbox addresses it —
 * by kind and subject, on the admin host where no brand is resolved (spec
 * A7.2, Part D). The brand is the subject's own (`describe()`), it must be
 * in this console user's scope and run both Community and the subject's
 * module (the registry's `forBrand()`), and the subject must exist:
 * otherwise nothing (404). Whether this person moderates the room is
 * `RoomAccess::moderatesSubject()` — `community.moderate-community` or the
 * subject's own staff (`canModerate`); if not, 403 — a console denial. The
 * room row is created lazily, as on the participant surface, and only for
 * somebody who moderates it.
 *
 * @implements Query<Room>
 */
final class DeskRoomQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Capability::AuthenticatedOrToken;
    }

    /**
     * @return Builder<Room>
     */
    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $kind = RoomSubjectKind::tryFrom((string) ($arguments[0] ?? ''));
        $subjectId = (string) ($arguments[1] ?? '');
        $nothing = Room::withoutBrandScope()->whereRaw('1 = 0');

        if (! in_array($kind, [RoomSubjectKind::Competition, RoomSubjectKind::MatchRoom], true) || $actor->principal === null) {
            return $nothing;
        }

        $registry = app(RoomSubjectRegistry::class);
        $type = $registry->find($kind);

        if ($type === null || ! $type->exists($subjectId)) {
            return $nothing;
        }

        $brandId = $type->describe($subjectId)->brandId;

        // The token API names the brand of its path (#737): a subject of
        // another brand is nothing there, even inside the token's scope.
        if (is_string($arguments[2] ?? null) && $arguments[2] !== $brandId) {
            return $nothing;
        }

        if (! app(ConsoleScope::class)->allows($brandId)
            || ! app(ModuleGate::class)->isActiveForBrand(CommunityServiceProvider::moduleName(), $brandId)
            || $registry->forBrand($kind, $brandId) === null) {
            return $nothing;
        }

        if (! app(RoomAccess::class)->moderatesSubject($actor->principal, $type, $subjectId)) {
            throw new AuthorizationDenied('This room is not yours to moderate.');
        }

        $room = app(RoomResolver::class)->ensure($kind, $subjectId, $brandId);

        return $room === null ? $nothing : Room::withoutBrandScope()->whereKey($room->id);
    }
}
