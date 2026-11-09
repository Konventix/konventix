<?php

declare(strict_types=1);

namespace Konventix\GameOps\Listeners;

use Illuminate\Support\Facades\Log;
use Konventix\GameOps\Actions\RecordServerChatLines;
use Konventix\GameOps\Events\GameChatReceived;
use Konventix\GameOps\Models\MatchSession;
use Konventix\GameOps\Models\ServerChatLine;
use Konventix\GameOps\Models\StaticServer;
use Konventix\GameOps\Providers\GameOpsServiceProvider;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Modules\Concerns\ShortCircuitsInactiveModule;
use Throwable;

/**
 * The in-game chat of a match, copied onto the chat page of the catalogue
 * server the match is played on (D-GOP-27, #760). Nothing new is asked of
 * TMT2: `GameChatReceived` is what it already delivers (team chat, commands
 * and the console are filtered before that), and the link to the server is the
 * match session's current deployment's `static_server_id`, set when the desk
 * picked a catalogue server. A match on a Spawnpoint server or on a typed
 * address has no catalogue server: nothing is written. The copy is kept like
 * every server chat line (encrypted, 30 days, `source` = `match`) and never
 * announced again: the match room has the line already.
 *
 * Runs after the report's commit, so a failure here is a missing copy, not a
 * failed report: logged by match id and exception class, never the text.
 * Redelivery is the same line: the idempotency key is the session, the
 * instant and the text, as the match room's.
 */
final class RecordMatchChatOnServer
{
    use ShortCircuitsInactiveModule;

    public function handle(GameChatReceived $event): void
    {
        if (! $this->moduleActiveForBrand($event->brandId)) {
            return;
        }

        try {
            $this->record($event);
        } catch (Throwable $exception) {
            Log::warning('game_ops.chat.match_copy_failed', [
                'match_id' => $event->matchId,
                'exception' => $exception::class,
            ]);
        }
    }

    protected function moduleName(): string
    {
        return GameOpsServiceProvider::moduleName();
    }

    private function record(GameChatReceived $event): void
    {
        $session = MatchSession::withoutBrandScope()->find($event->sessionId);
        $serverId = $session?->currentDeployment()?->static_server_id;

        if ($serverId === null) {
            return;
        }

        $server = StaticServer::withoutBrandScope()->forBrand($event->brandId)->find($serverId);

        if ($server === null) {
            return;
        }

        app(ActionDispatcher::class)->as(Actor::system('game-ops:match-chat'))->dispatch(RecordServerChatLines::class, $server, [[
            'id' => substr(hash('sha256', $event->sessionId.'|'.$event->saidAt.'|'.$event->playerName.'|'.$event->message), 0, 32),
            'at' => $event->saidAt,
            'player' => $event->playerName,
            'text' => $event->message,
            'team' => false,
        ]], ServerChatLine::SOURCE_MATCH);
    }
}
