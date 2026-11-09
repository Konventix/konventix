<?php

declare(strict_types=1);

namespace Konventix\GameOps\Listeners;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Konventix\Community\Events\CompetitionRoomMessagePosted;
use Konventix\GameOps\Chat\ChatLineMetrics;
use Konventix\GameOps\Chat\MinecraftChatText;
use Konventix\GameOps\Chat\MinecraftRelayBudget;
use Konventix\GameOps\Enums\ServerKind;
use Konventix\GameOps\Jobs\RelayServerChatLine;
use Konventix\GameOps\Models\StaticServer;
use Konventix\GameOps\Providers\GameOpsServiceProvider;
use Konventix\Platform\Modules\Concerns\ShortCircuitsInactiveModule;
use Throwable;

/**
 * A web line of a competition's chat room, said in every enabled Minecraft
 * server assigned to that competition (D-GOP-22, #760), and in every enabled
 * CS2 fun server assigned to it (D-GOP-27; a catalogue CS2 server that is not a
 * fun server has its matches' rooms instead), as `say`: formatted
 * `[Konventix] <handle>: <text>` (`[Konventix] [Orga] <handle>: …` for the desk) and sanitised as a
 * whole here, so the queue only ever carries a line RCON may take
 * (`dropped_empty` when nothing is left). At most the module's chat budget
 * per server (`throttled`: the web line stays, it is only not said there).
 * A competition with no such server is not an event worth counting: nothing
 * happens. Gated on `game-ops`. Runs after the post's commit, so a queue that
 * is down is a lost relay (logged by class, never the text), not a failed
 * post.
 */
final class RelayCompetitionRoomMessageToMinecraft
{
    use ShortCircuitsInactiveModule;

    public function handle(CompetitionRoomMessagePosted $event): void
    {
        if (! $this->moduleActiveForBrand($event->brandId)) {
            return;
        }

        try {
            $this->relay($event);
        } catch (Throwable $exception) {
            Log::warning('game_ops.minecraft_chat.relay_dispatch_failed', [
                'competition_id' => $event->competitionId,
                'exception' => $exception::class,
            ]);
            ChatLineMetrics::count('out', 'failed');
        }
    }

    protected function moduleName(): string
    {
        return GameOpsServiceProvider::moduleName();
    }

    private function relay(CompetitionRoomMessagePosted $event): void
    {
        $servers = StaticServer::withoutBrandScope()
            ->forBrand($event->brandId)
            ->where('competition_id', $event->competitionId)
            ->where('is_enabled', true)
            ->where(fn (Builder $kinds) => $kinds
                ->where('kind', ServerKind::MinecraftJava)
                ->orWhere(fn (Builder $fun) => $fun->where('kind', ServerKind::Cs2)->where('is_fun_server', true)))
            ->get(['id', 'kind']);

        if ($servers->isEmpty()) {
            return;
        }

        $text = MinecraftChatText::line($event->body);
        $name = ($event->isStaff ? '[Orga] ' : '').MinecraftChatText::name($event->authorHandle);
        $lines = $text === null ? [] : [
            ServerKind::MinecraftJava->value => MinecraftChatText::tellraw($name, $text),
            ServerKind::Cs2->value => MinecraftChatText::say($name, $text),
        ];

        if (($lines[ServerKind::MinecraftJava->value] ?? null) === null) {
            ChatLineMetrics::count('out', 'dropped_empty');

            return;
        }

        foreach ($servers as $server) {
            $line = $lines[$server->kind->value] ?? null;
            $serverId = (string) $server->getKey();

            if ($line === null) {
                ChatLineMetrics::count('out', 'dropped_empty');

                continue;
            }

            if (! MinecraftRelayBudget::allow($serverId)) {
                ChatLineMetrics::count('out', 'throttled');

                continue;
            }

            RelayServerChatLine::dispatch($serverId, $event->messageId, $line);
        }
    }
}
