<?php

declare(strict_types=1);

namespace Konventix\Community\Http\Controllers\Api\Concerns;

use Illuminate\Http\Request;
use Konventix\Community\Models\Room;
use Konventix\Community\Providers\CommunityServiceProvider;
use Konventix\Community\Queries\DeskRoomQuery;
use Konventix\Community\Queries\ModerationRoomQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Concerns\ResolvesApiActor;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Modules\ModuleGate;

/**
 * What the token API's Community controllers share, and only lookups: the
 * brand of the path (`ResolveApiBrand`, inside the token's scope), the module
 * gate, and the room through the same Queries as the console desk, which hold
 * the capability, the console-scope reach and the module gate of the room's own
 * brand (#737). The path's brand is handed to them, so a room of another brand
 * is nothing even where the token reaches both.
 *
 * A room outside the brand answers 404, a brand with Community off 403. The
 * capability checks are the Queries' and the Actions', never this trait's
 * (ADR-0073).
 */
trait ResolvesCommunityRooms
{
    use ResolvesApiActor;

    private function brand(Request $request): Brand
    {
        /** @var Brand $brand */
        $brand = $request->attributes->get('brand');

        // `/v1` routes are not Pennant-gated: every endpoint asks (ADR-0003).
        abort_unless(app(ModuleGate::class)->isActiveForBrand(CommunityServiceProvider::moduleName(), (string) $brand->getKey()), 403);

        return $brand;
    }

    /** The shoutbox room of an event of this brand, or null while nobody has opened its wall. */
    private function eventRoom(Request $request, ActionDispatcher $dispatcher, string $event): ?Room
    {
        return $dispatcher->query(ModerationRoomQuery::class, $event, (string) $this->brand($request)->getKey())->first();
    }

    private function eventRoomOrFail(Request $request, ActionDispatcher $dispatcher, string $event): Room
    {
        return $this->eventRoom($request, $dispatcher, $event) ?? abort(404);
    }

    /** A competition or match room of this brand. */
    private function subjectRoom(Request $request, ActionDispatcher $dispatcher, string $kind, string $subject): Room
    {
        /** @var Room */
        return $dispatcher->query(DeskRoomQuery::class, $kind, $subject, (string) $this->brand($request)->getKey())->firstOrFail();
    }
}
