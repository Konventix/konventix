<?php

declare(strict_types=1);

namespace Konventix\GameOps\Listeners;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Konventix\Community\Events\MatchRoomMessagePosted;
use Konventix\GameOps\Chat\ChatLineMetrics;
use Konventix\GameOps\Chat\ChatLineSanitizer;
use Konventix\GameOps\Enums\MatchSessionState;
use Konventix\GameOps\Jobs\RelayChatLine;
use Konventix\GameOps\Models\MatchSession;
use Konventix\GameOps\Providers\GameOpsServiceProvider;
use Konventix\Platform\Modules\Concerns\ShortCircuitsInactiveModule;
use Throwable;

/**
 * A match-room web line, said in the server (spec A4.2): only while the
 * match's session is `live` with a TMT2 match (`skipped_not_live`
 * otherwise); formatted `[Web] <handle>: <text>` or `[Orga] …` for the desk
 * and the whole line sanitised here, so the queue only ever carries the line
 * rcon may see and a handle cannot inject what a text cannot (`dropped_empty`
 * when nothing is left); at most `game-ops.chat.relay_per_2s` per two
 * seconds and `game-ops.chat.relay_per_minute` per minute per session
 * (`throttled` — the web line stays, it is only not said). Gated on
 * `game-ops`. Runs after the post's commit, so a queue that is down is a
 * lost relay (logged by class, never the text), not a failed post.
 */
final class RelayRoomMessageToServer
{
    use ShortCircuitsInactiveModule;

    public function handle(MatchRoomMessagePosted $event): void
    {
        if (! $this->moduleActiveForBrand($event->brandId)) {
            return;
        }

        try {
            $this->relay($event);
        } catch (Throwable $exception) {
            Log::warning('game_ops.chat.relay_dispatch_failed', [
                'match_id' => $event->matchId,
                'exception' => $exception::class,
            ]);
            ChatLineMetrics::count('out', 'failed');
        }
    }

    protected function moduleName(): string
    {
        return GameOpsServiceProvider::moduleName();
    }

    private function relay(MatchRoomMessagePosted $event): void
    {
        $session = MatchSession::withoutBrandScope()
            ->where('brand_id', $event->brandId)
            ->where('competition_match_id', $event->matchId)
            ->where('state', MatchSessionState::Live)
            ->whereNotNull('handler_match_id')
            ->first();

        if ($session === null) {
            ChatLineMetrics::count('out', 'skipped_not_live');

            return;
        }

        // The text first: a body with nothing safe in it is `dropped_empty`
        // whatever the handle says. Then the whole line, so a handle cannot
        // inject what a text cannot.
        $text = ChatLineSanitizer::forRcon($event->body);
        $line = $text === null ? null : ChatLineSanitizer::forRcon(($event->isStaff ? '[Orga] ' : '[Web] ').$event->authorHandle.': '.$text);

        if ($line === null) {
            ChatLineMetrics::count('out', 'dropped_empty');

            return;
        }

        if (! $this->withinBudget((string) $session->getKey())) {
            ChatLineMetrics::count('out', 'throttled');

            return;
        }

        RelayChatLine::dispatch((string) $session->getKey(), $event->messageId, $line);
    }

    /**
     * Hit first, compare the count the hit returned: the increment is the
     * only atomic step, so two workers can never both read "one left" and
     * both say a line. A line one window refuses hands back what it took
     * from the other, so a throttled line spends nothing of either budget.
     */
    private function withinBudget(string $sessionId): bool
    {
        $short = 'game-ops:chat-relay:2s:'.$sessionId;
        $minute = 'game-ops:chat-relay:60s:'.$sessionId;

        if (RateLimiter::hit($short, 2) > (int) config('game-ops.chat.relay_per_2s', 1)) {
            RateLimiter::decrement($short, 2);

            return false;
        }

        if (RateLimiter::hit($minute, 60) > (int) config('game-ops.chat.relay_per_minute', 20)) {
            RateLimiter::decrement($minute, 60);
            RateLimiter::decrement($short, 2);

            return false;
        }

        return true;
    }
}
