<?php

declare(strict_types=1);

namespace Konventix\Community\Listeners;

use Illuminate\Support\Facades\Log;
use Konventix\Community\Actions\RecordGameLine;
use Konventix\Community\Providers\CommunityServiceProvider;
use Konventix\Community\Rooms\RoomResolver;
use Konventix\GameOps\Events\GameChatReceived;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Rooms\RoomSubjectKind;
use Throwable;

/**
 * GameOps' `GameChatReceived` becomes a `game` line in the match room (spec
 * A3.3, A4.1): the room is ensured lazily (the registry may refuse — no
 * room, nothing written), and `RecordGameLine` is dispatched as
 * `community:game-chat` (ADR-0015, spec Part D). No mute and no rate limit:
 * the line mirrors something already said in the game.
 *
 * The dedupe key is the session, the instant and the text (Review Focus 3):
 * a redelivered event is the same line and the unique (`room_id`,
 * `dedupe_key`) index keeps it once, while the same words said again later
 * are a new line. Resolves everything at call time
 * (.ai/rules/listeners.md).
 *
 * Runs after the commit of the report it mirrors, so a failure here must
 * not surface as an error of that write: swallowed and logged as a warning
 * with the match id and the exception class only — never the text.
 */
final class RecordGameChatLine
{
    public function handle(GameChatReceived $event): void
    {
        rescue(function () use ($event): void {
            if (! app(ModuleGate::class)->isActiveForBrand(CommunityServiceProvider::moduleName(), $event->brandId)) {
                return;
            }

            $room = app(RoomResolver::class)->ensure(RoomSubjectKind::MatchRoom, $event->matchId, $event->brandId);

            if ($room === null) {
                return;
            }

            app(ActionDispatcher::class)
                ->as(Actor::system('community:game-chat'))
                ->dispatch(RecordGameLine::class, $room, $event->userId, $event->playerName, $event->message, self::dedupeKey($event));
        }, function (Throwable $exception) use ($event): void {
            // Never the exception's message: it can quote SQL with the text.
            Log::warning('game_ops.chat.record_failed', [
                'match_id' => $event->matchId,
                'exception' => $exception::class,
            ]);
        }, report: false);
    }

    public static function dedupeKey(GameChatReceived $event): string
    {
        return hash('sha256', $event->sessionId.'|'.$event->saidAt.'|'.$event->message);
    }
}
