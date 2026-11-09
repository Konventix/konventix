<?php

declare(strict_types=1);

namespace Konventix\GameOps\Listeners;

use Illuminate\Support\Facades\Log;
use Konventix\Community\Events\CompetitionRoomMessagePosted;
use Konventix\GameOps\Chat\ChatLineMetrics;
use Konventix\GameOps\Chat\MinecraftChatText;
use Konventix\GameOps\Chat\MinecraftRelayBudget;
use Konventix\GameOps\Enums\ServerKind;
use Konventix\GameOps\Jobs\RelayMinecraftChatLine;
use Konventix\GameOps\Models\StaticServer;
use Konventix\GameOps\Providers\GameOpsServiceProvider;
use Konventix\Platform\Modules\Concerns\ShortCircuitsInactiveModule;
use Throwable;

/**
 * A web line of a competition's chat room, said in every enabled Minecraft
 * server assigned to that competition (D-GOP-22, #760): formatted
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
        $serverIds = StaticServer::withoutBrandScope()
            ->forBrand($event->brandId)
            ->where('kind', ServerKind::MinecraftJava)
            ->where('competition_id', $event->competitionId)
            ->where('is_enabled', true)
            ->pluck('id');

        if ($serverIds->isEmpty()) {
            return;
        }

        $text = MinecraftChatText::line($event->body);
        $line = $text === null ? null : MinecraftChatText::tellraw(($event->isStaff ? '[Orga] ' : '').MinecraftChatText::name($event->authorHandle), $text);

        if ($line === null) {
            ChatLineMetrics::count('out', 'dropped_empty');

            return;
        }

        foreach ($serverIds as $serverId) {
            if (! MinecraftRelayBudget::allow((string) $serverId)) {
                ChatLineMetrics::count('out', 'throttled');

                continue;
            }

            RelayMinecraftChatLine::dispatch((string) $serverId, $event->messageId, $line);
        }
    }
}
