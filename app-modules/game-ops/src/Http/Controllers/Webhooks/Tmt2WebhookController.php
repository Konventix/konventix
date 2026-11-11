<?php

declare(strict_types=1);

namespace Konventix\GameOps\Http\Controllers\Webhooks;

use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Konventix\GameOps\Chat\ChatLineFilter;
use Konventix\GameOps\Chat\ChatLineMetrics;
use Konventix\GameOps\Jobs\HandleHandlerWebhook;
use Konventix\GameOps\Matches\HandlerReport;
use Konventix\GameOps\Matches\HandlerReportKind;
use Konventix\GameOps\Matches\MatchHandlerResolver;
use Konventix\GameOps\Models\MatchSession;
use Konventix\GameOps\Queries\WebhookSessionQuery;
use Konventix\GameOps\Sessions\SessionWebhookToken;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Throwable;

/**
 * `POST /api/game-ops/webhooks/tmt2/{session}` (spec §8.2, D-GOP-14).
 *
 * TMT2 cannot sign its webhooks. It can send headers Konventix chose when it
 * created the match, so `ConfigureMatch` gave it a random per-session token
 * and kept only the SHA-256. The token dies with the session: a terminal
 * session answers 410 and a replay of an old token gets nothing.
 *
 * Fast and thin: authenticate, parse through the session's handler, queue
 * `HandleHandlerWebhook` with the normalised report (never the raw body:
 * a `MATCH_UPDATE` echoes the match, RCON password included), answer. An
 * event GameOps does not parse (logs), and a chat line `ChatLineFilter`
 * drops, still proves the match is alive, so it is queued as a `Progress`
 * report without its text; a kept chat line is queued as `ChatLine`
 * (spec A4.1). The job does the state change through the Actions.
 */
final class Tmt2WebhookController
{
    public function __invoke(Request $request, string $session, ActionDispatcher $dispatcher): JsonResponse
    {
        /** @var MatchSession|null $model */
        $model = $dispatcher->as(Actor::system('game-ops:webhook-tmt2'))
            ->query(WebhookSessionQuery::class, $session)
            ->first();

        if ($model === null || $model->webhook_token_hash === null) {
            return $this->answer('unknown', 404);
        }

        $token = (string) $request->header(SessionWebhookToken::HEADER, '');

        if (! SessionWebhookToken::matches($token, $model->webhook_token_hash)) {
            Log::warning('GameOps refused a TMT2 webhook with a missing or wrong session token.', [
                'session' => substr((string) $model->getKey(), -6),
            ]);

            return $this->answer('token', 401);
        }

        if ($model->state->isTerminal()) {
            return $this->answer('gone', 410);
        }

        /** @var array<string, mixed> $payload */
        $payload = $request->json()->all();

        if (($payload['matchPassthrough'] ?? null) !== $model->getKey()) {
            return $this->answer('passthrough', 422);
        }

        $handler = app(MatchHandlerResolver::class)->forSession($model);

        // A game on the `manual` engine has no TMT2 match to report (D-GOP-28).
        if ($handler === null) {
            return $this->answer('unknown', 404);
        }

        $report = $handler->parseWebhook($payload, array_column($model->sides, 'entrant_id'));

        $report ??= new HandlerReport(
            kind: HandlerReportKind::Progress,
            scores: [],
            winnerEntrantId: null,
            maps: [],
            occurredAt: CarbonImmutable::now()->utc(),
        );

        // Team chat, console lines, commands and empty lines stop here
        // (spec A4.1): still a sign of life, but the queued report carries
        // nothing of what was said. So does a chat line without a usable
        // timestamp: the parser would stamp it with the arrival time, and a
        // redelivery of the same line would then be a different one (counted
        // `failed`, the closed outcome set has no better fit).
        $dropped = $report->kind === HandlerReportKind::ChatLine && ! self::isStamped($payload)
            ? 'failed'
            : ChatLineFilter::accept($report);

        if ($dropped !== null) {
            ChatLineMetrics::count('in', $dropped);

            $report = new HandlerReport(
                kind: HandlerReportKind::Progress,
                scores: [],
                winnerEntrantId: null,
                maps: [],
                occurredAt: $report->occurredAt,
            );
        }

        HandleHandlerWebhook::dispatch((string) $model->getKey(), $report->toArray());

        return $this->answer('accepted', 200);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private static function isStamped(array $payload): bool
    {
        $timestamp = $payload['timestamp'] ?? null;

        if (! is_string($timestamp) || $timestamp === '') {
            return false;
        }

        try {
            CarbonImmutable::parse($timestamp);
        } catch (Throwable) {
            return false;
        }

        return true;
    }

    private function answer(string $result, int $status): JsonResponse
    {
        return response()->json(['result' => $result], $status);
    }
}
