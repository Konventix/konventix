<?php

declare(strict_types=1);

namespace Konventix\GameOps\Http\Controllers\Webhooks;

use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Konventix\GameOps\Actions\RecordMinecraftChatLines;
use Konventix\GameOps\Chat\MinecraftChatText;
use Konventix\GameOps\Chat\MinecraftChatToken;
use Konventix\GameOps\Enums\ServerKind;
use Konventix\GameOps\Models\StaticServer;
use Konventix\GameOps\Providers\GameOpsServiceProvider;
use Konventix\GameOps\Queries\WebhookMinecraftServerQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Modules\ModuleGate;
use Throwable;

/**
 * `POST /api/game-ops/webhooks/minecraft/{server}` (D-GOP-21, #760): the
 * chat plugin's batches of player chat. The contract is
 * `run037/mc-chat-contract.md`.
 *
 * Auth is the server's bearer token, kept only as a SHA-256 and compared in
 * constant time; the ULID in the URL authenticates nothing. Order of
 * answers: unknown or non-Minecraft server 404, wrong or missing token 401
 * (also a server that never generated one), then a disabled server or a
 * brand with GameOps off 404 (only after the token, so a stranger learns
 * nothing about a server's state), a body over 16 KB or 50 lines 413, a
 * malformed one 422. `202 {"accepted": n}` counts the lines newly stored:
 * a redelivered batch is 202 with 0. No session, no CSRF; the throttle is
 * per server and address. Never logs a line, a name or the token.
 */
final class MinecraftChatWebhookController
{
    public const int MAX_BYTES = 16384;

    public const int MAX_LINES = 50;

    public function __invoke(Request $request, string $server, ActionDispatcher $dispatcher): JsonResponse
    {
        $system = $dispatcher->as(Actor::system('game-ops:webhook-minecraft'));

        /** @var StaticServer|null $model */
        $model = $system->query(WebhookMinecraftServerQuery::class, $server)->first();

        if ($model === null || $model->kind !== ServerKind::MinecraftJava) {
            return $this->answer('unknown', 404);
        }

        $token = (string) $request->bearerToken();

        if (! MinecraftChatToken::matches($token, $model->chat_token_hash)) {
            Log::warning('GameOps refused a Minecraft chat webhook with a missing or wrong token.', [
                'server' => substr((string) $model->getKey(), -6),
            ]);

            return $this->answer('token', 401);
        }

        if (! $model->is_enabled || ! app(ModuleGate::class)->isActiveForBrand(GameOpsServiceProvider::moduleName(), (string) $model->brand_id)) {
            return $this->answer('unknown', 404);
        }

        if (strlen($request->getContent()) > self::MAX_BYTES) {
            return $this->answer('too_large', 413);
        }

        $lines = $this->lines($request);

        if ($lines === null) {
            return $this->answer('malformed', 422);
        }

        if (count($lines) > self::MAX_LINES) {
            return $this->answer('too_large', 413);
        }

        $accepted = $system->dispatch(RecordMinecraftChatLines::class, $model, $lines);

        return response()->json(['accepted' => $accepted], 202);
    }

    /**
     * The batch's lines, or null when any part of the shape is wrong (the
     * whole batch is refused, the plugin drops it and warns once).
     *
     * @return list<array{id: string, at: string, player: string, text: string}>|null
     */
    private function lines(Request $request): ?array
    {
        try {
            $payload = json_decode($request->getContent(), true, 8, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return null;
        }

        if (! is_array($payload) || ! isset($payload['lines']) || ! is_array($payload['lines']) || ! array_is_list($payload['lines'])) {
            return null;
        }

        $lines = [];

        foreach ($payload['lines'] as $line) {
            if (! is_array($line)
                || ! is_string($line['id'] ?? null) || preg_match('/^[0-9a-f]{32}$/', $line['id']) !== 1
                || ! is_string($line['at'] ?? null) || ! self::isInstant($line['at'])
                || ! is_string($line['player'] ?? null) || $line['player'] === '' || mb_strlen($line['player']) > MinecraftChatText::MAX_NAME
                || ! is_string($line['text'] ?? null) || mb_strlen($line['text']) > MinecraftChatText::MAX_TEXT) {
                return null;
            }

            $lines[] = ['id' => $line['id'], 'at' => $line['at'], 'player' => $line['player'], 'text' => $line['text']];
        }

        return $lines;
    }

    private static function isInstant(string $value): bool
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,9})?(Z|[+-]\d{2}:\d{2})$/', $value) !== 1) {
            return false;
        }

        try {
            CarbonImmutable::parse($value);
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
