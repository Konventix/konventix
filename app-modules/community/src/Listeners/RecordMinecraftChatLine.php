<?php

declare(strict_types=1);

namespace Konventix\Community\Listeners;

use Illuminate\Support\Facades\Log;
use Konventix\Community\Actions\RecordGameLine;
use Konventix\Community\Providers\CommunityServiceProvider;
use Konventix\Community\Rooms\RoomResolver;
use Konventix\GameOps\Events\MinecraftChatReceived;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Rooms\RoomSubjectKind;
use Throwable;

/**
 * GameOps' `MinecraftChatReceived` becomes a `game` line in the competition's
 * chat room (#760, D-GOP-22), the way `RecordGameChatLine` does for a CS2
 * match: gated on `community`, the room ensured lazily (the registry may
 * refuse: no room, nothing written), `RecordGameLine` dispatched as
 * `community:game-chat`. The author is the in-game name only: there is no
 * account link, so the line is shown under the name the plugin sent.
 *
 * The dedupe key is the server and the plugin's line id, so a redelivery
 * stores nothing twice. Runs after the commit of the webhook's write, so a
 * failure here is swallowed and logged as a warning with the competition id
 * and the exception class only, never the text.
 */
final class RecordMinecraftChatLine
{
    public function handle(MinecraftChatReceived $event): void
    {
        rescue(function () use ($event): void {
            if (! app(ModuleGate::class)->isActiveForBrand(CommunityServiceProvider::moduleName(), $event->brandId)) {
                return;
            }

            $room = app(RoomResolver::class)->ensure(RoomSubjectKind::Competition, $event->competitionId, $event->brandId);

            if ($room === null) {
                return;
            }

            app(ActionDispatcher::class)
                ->as(Actor::system('community:game-chat'))
                ->dispatch(RecordGameLine::class, $room, null, $event->playerName, $event->message, self::dedupeKey($event));
        }, function (Throwable $exception) use ($event): void {
            // Never the exception's message: it can quote SQL with the text.
            Log::warning('game_ops.minecraft_chat.record_failed', [
                'competition_id' => $event->competitionId,
                'exception' => $exception::class,
            ]);
        }, report: false);
    }

    public static function dedupeKey(MinecraftChatReceived $event): string
    {
        return hash('sha256', $event->serverId.'|'.$event->lineId);
    }
}
