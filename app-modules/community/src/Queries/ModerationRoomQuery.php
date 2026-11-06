<?php

declare(strict_types=1);

namespace Konventix\Community\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Community\Enums\Permission;
use Konventix\Community\Models\Room;
use Konventix\Community\Providers\CommunityServiceProvider;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Modules\ModuleInactiveInConsole;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Rooms\RoomSubjectKind;

/**
 * The console desk's room for one event (design §8). Escapes `BrandScope`
 * because the admin host resolves no brand (ADR-0029), and finds the room by
 * event id across every brand of the installation, so the Query itself holds
 * the reach check (#737, formerly the console controller's `ensureReachable()`):
 *
 * 1. **the room's brand is one the caller's console scope reaches**
 *    (`ConsoleScope`, #163) — without this a moderator of another operator or
 *    brand who knew an event id could read its queue and act on its wall;
 * 2. `community` is active for that brand (ADR-0003).
 *
 * Both answer 404 (the second as the console's "module not enabled" page): a
 * wall this caller may not see is a wall it does not know about. The token API
 * passes the brand of its path as the second argument, so an event of another
 * brand is nothing there, even inside the token's scope.
 *
 * @implements Query<Room>
 */
final class ModerationRoomQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ModerateCommunity;
    }

    /**
     * @return Builder<Room>
     */
    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $rooms = Room::withoutBrandScope()
            ->where('subject_type', RoomSubjectKind::Event)
            ->where('subject_id', (string) ($arguments[0] ?? ''));

        $room = (clone $rooms)->first();

        if ($room === null) {
            return $rooms;
        }

        $brandId = $arguments[1] ?? null;

        if (is_string($brandId) && $room->brand_id !== $brandId) {
            return $rooms->whereRaw('1 = 0');
        }

        // Fail closed: a guest scope would list every brand (`ConsoleScope::brandIds()`).
        $scope = app(ConsoleScope::class);
        abort_unless($scope->isResolved() && $scope->allows($room->brand_id), 404);

        // In scope, but Community is off for the brand: the console's
        // "module not enabled" page, still a 404 (#420).
        throw_unless(
            app(ModuleGate::class)->isActiveForBrand(CommunityServiceProvider::moduleName(), $room->brand_id),
            new ModuleInactiveInConsole(CommunityServiceProvider::moduleName()),
        );

        return $rooms;
    }
}
