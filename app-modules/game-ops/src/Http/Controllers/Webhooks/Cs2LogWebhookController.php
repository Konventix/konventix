<?php

declare(strict_types=1);

namespace Konventix\GameOps\Http\Controllers\Webhooks;

use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Konventix\GameOps\Actions\RecordServerChatLines;
use Konventix\GameOps\Chat\Cs2ChatLog;
use Konventix\GameOps\Chat\MinecraftChatToken;
use Konventix\GameOps\Enums\ServerKind;
use Konventix\GameOps\Models\StaticServer;
use Konventix\GameOps\Providers\GameOpsServiceProvider;
use Konventix\GameOps\Queries\WebhookMinecraftServerQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Modules\ModuleGate;

/**
 * `POST /api/game-ops/webhooks/cs2-log/{server}/{secret}` (D-GOP-27, #760):
 * the HTTP log a "fun server" posts to the address Konventix registered on it
 * with `logaddress_add_http`. CS2 cannot send a header, so the URL carries the
 * credential: a per-server secret kept as a SHA-256 and compared in constant
 * time (`MinecraftChatToken`'s rule); the ULID authenticates nothing.
 *
 * Order of answers: a server that is unknown, not CS2 or not switched to fun
 * server 404, a wrong secret 401 (also a server that has none), then a
 * disabled server or a brand with GameOps off 404 (only after the secret, so
 * a stranger learns nothing about a server's state), a body over 64 KB 413.
 * Anything else is 202 with the number of chat lines newly stored: the body is
 * a whole log and most of it is not chat, so a body with no chat is a 202 with
 * 0, not an error.
 *
 * Only chat is read (`Cs2ChatLog`): everything else in the log, the SteamIDs
 * above all, is dropped before anything is stored or logged. At most 50 chat
 * lines of one body are kept. No session, no CSRF; the throttle is per server
 * and address, the group's. Never logs a line, a name or the secret (which is
 * also in the URL: it is the access log's to keep out of reach, and a
 * rotation replaces it).
 */
final class Cs2LogWebhookController
{
    /** A whole log, not a batch of chat: a busy round posts far more than 16 KB. */
    public const int MAX_BYTES = 65536;

    public const int MAX_LINES = 50;

    public function __invoke(Request $request, string $server, string $secret, ActionDispatcher $dispatcher): JsonResponse
    {
        $system = $dispatcher->as(Actor::system('game-ops:webhook-cs2-log'));

        /** @var StaticServer|null $model */
        $model = $system->query(WebhookMinecraftServerQuery::class, $server)->first();

        if ($model === null || $model->kind !== ServerKind::Cs2 || ! $model->is_fun_server) {
            return $this->answer('unknown', 404);
        }

        if (! MinecraftChatToken::matches($secret, $model->chat_token_hash)) {
            Log::warning('GameOps refused a CS2 log webhook with a wrong secret.', [
                'server' => substr((string) $model->getKey(), -6),
            ]);

            return $this->answer('token', 401);
        }

        if (! $model->is_enabled || ! app(ModuleGate::class)->isActiveForBrand(GameOpsServiceProvider::moduleName(), (string) $model->brand_id)) {
            return $this->answer('unknown', 404);
        }

        $body = $request->getContent();

        if (strlen($body) > self::MAX_BYTES) {
            return $this->answer('too_large', 413);
        }

        $at = CarbonImmutable::now()->utc()->format('Y-m-d\TH:i:s.u\Z');

        $lines = array_map(
            static fn (array $line): array => $line + ['at' => $at],
            array_slice(Cs2ChatLog::parse($body), 0, self::MAX_LINES),
        );

        $accepted = $lines === [] ? 0 : $system->dispatch(RecordServerChatLines::class, $model, $lines);

        return response()->json(['accepted' => $accepted], 202);
    }

    private function answer(string $result, int $status): JsonResponse
    {
        return response()->json(['result' => $result], $status);
    }
}
