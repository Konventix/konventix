<?php

declare(strict_types=1);

namespace Konventix\GameOps\Actions;

use BackedEnum;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\GameOps\Actions\Concerns\AuthorizesBrandRows;
use Konventix\GameOps\Chat\ChatLineFilter;
use Konventix\GameOps\Chat\ChatLineMetrics;
use Konventix\GameOps\Chat\MinecraftChatText;
use Konventix\GameOps\Enums\Permission;
use Konventix\GameOps\Events\MinecraftChatReceived;
use Konventix\GameOps\Models\MinecraftChatLine;
use Konventix\GameOps\Models\StaticServer;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * Takes in a batch of a Minecraft server's chat lines (D-GOP-21, #760), as
 * `game-ops:webhook-minecraft` after the webhook has checked the token and
 * the shape. Per line, in this order:
 *
 * 1. `ChatLineFilter` (empty, commands) and `ChatLineSanitizer` (an
 *    allowlist, 256 characters): a line with nothing left is dropped and
 *    counted, its text goes nowhere;
 * 2. idempotency: the webhook receipt for (server, line id) is inserted; a
 *    line id already seen is `duplicate`, so a redelivery stores and
 *    announces nothing. Receipts live `game-ops.receipt_retention_days` (7),
 *    longer than the 24 h the plugin's retries need;
 * 3. the line is stored for the console (text encrypted, see
 *    `MinecraftChatLine`), the receipt in the same transaction, so a failed
 *    write is retried whole;
 * 4. when the server is assigned to a competition (D-GOP-22),
 *    `MinecraftChatReceived` goes out after the commit and Community writes
 *    the line into that competition's room.
 *
 * Returns how many lines were stored. Never logs a line or a name.
 */
final class RecordMinecraftChatLines implements AuthorizesRows, AuthorizingAction
{
    use AuthorizesBrandRows;

    public const string RECEIPT_SOURCE = 'minecraft';

    public static function capability(): BackedEnum
    {
        return Permission::ManageServers;
    }

    /**
     * @param  list<array{id: string, at: string, player: string, text: string}>  $lines
     */
    public function handle(StaticServer $server, array $lines): int
    {
        $stored = 0;

        foreach ($lines as $line) {
            $dropped = ChatLineFilter::acceptText($line['text']);
            $text = $dropped === null ? MinecraftChatText::line($line['text']) : null;

            if ($dropped !== null || $text === null) {
                ChatLineMetrics::count('in', $dropped ?? 'dropped_empty');

                continue;
            }

            if ($this->store($server, $line, $text)) {
                $stored++;
                ChatLineMetrics::count('in', 'relayed');
            } else {
                ChatLineMetrics::count('in', 'duplicate');
            }
        }

        if ($stored > 0) {
            StaticServer::withoutBrandScope()->whereKey($server->getKey())->update(['chat_last_line_at' => now()]);
        }

        return $stored;
    }

    /**
     * @param  array{id: string, at: string, player: string, text: string}  $line
     */
    private function store(StaticServer $server, array $line, string $text): bool
    {
        $name = MinecraftChatText::name($line['player']);
        $now = CarbonImmutable::now()->utc();
        $saidAt = min(CarbonImmutable::parse($line['at'])->utc(), $now);

        return DB::transaction(function () use ($server, $line, $text, $name, $now, $saidAt): bool {
            // `insertOrIgnore` answers 0 for a (source, event_id) seen
            // before, atomically: the unique index decides, not a read.
            $fresh = DB::table('game_ops_webhook_receipts')->insertOrIgnore([
                'id' => (string) Str::ulid(),
                'source' => self::RECEIPT_SOURCE,
                'event_id' => substr(hash('sha256', $server->getKey().'|'.$line['id']), 0, 32),
                'received_at' => $now,
            ]) === 1;

            if (! $fresh) {
                return false;
            }

            (new MinecraftChatLine)->forceFill([
                'brand_id' => $server->brand_id,
                'static_server_id' => $server->getKey(),
                'direction' => MinecraftChatLine::IN,
                'said_at' => $saidAt,
                'player_name' => $name,
                'text' => $text,
            ])->save();

            if ($server->competition_id !== null) {
                AfterCommit::dispatch(new MinecraftChatReceived(
                    brandId: $server->brand_id,
                    competitionId: $server->competition_id,
                    serverId: (string) $server->getKey(),
                    lineId: $line['id'],
                    playerName: $name,
                    message: $text,
                    saidAt: $saidAt->toIso8601String(),
                ));
            }

            return true;
        });
    }
}
