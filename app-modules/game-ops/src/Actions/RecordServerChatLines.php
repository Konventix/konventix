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
use Konventix\GameOps\Enums\ServerKind;
use Konventix\GameOps\Events\MinecraftChatReceived;
use Konventix\GameOps\Models\ServerChatLine;
use Konventix\GameOps\Models\StaticServer;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * Takes in a batch of a catalogue server's chat lines (D-GOP-21, D-GOP-27,
 * #760), as `game-ops:webhook-minecraft` (the Minecraft plugin) or
 * `game-ops:webhook-cs2-log` (a fun CS2 server's log) after the webhook has
 * checked the credential and the shape, or as `game-ops:match-chat` for a
 * line said in a match played on the server (`$source` = `match`, read from
 * what TMT2 already delivered). Per line, in this order:
 *
 * 1. `ChatLineFilter` (empty, commands) and `ChatLineSanitizer` (an
 *    allowlist, 256 characters): a line with nothing left is dropped and
 *    counted, its text goes nowhere;
 * 2. idempotency: the webhook receipt for (server, line id) is inserted; a
 *    line id already seen is `duplicate`, so a redelivery stores and
 *    announces nothing. Receipts live `game-ops.receipt_retention_days` (7),
 *    longer than the 24 h the plugin's retries need;
 * 3. the line is stored for the console (text encrypted, see
 *    `ServerChatLine`), the receipt in the same transaction, so a failed
 *    write is retried whole;
 * 4. when the server is assigned to a competition (D-GOP-22) and the line
 *    is public server chat (not a match line, which Community has through
 *    `GameChatReceived`, and never CS2 team chat, which would show one
 *    side's tactics to everybody), `MinecraftChatReceived` goes out after
 *    the commit and Community writes the line into that competition's room.
 *
 * A line may carry `team` (CS2 `say_team`): kept for the console, marked.
 * The idempotency key is per kind of source, so a Minecraft line id and a CS2
 * log line id never collide.
 *
 * Returns how many lines were stored. Never logs a line or a name.
 */
final class RecordServerChatLines implements AuthorizesRows, AuthorizingAction
{
    use AuthorizesBrandRows;

    public const string RECEIPT_SOURCE = 'minecraft';

    public const string RECEIPT_SOURCE_CS2_LOG = 'cs2-log';

    public const string RECEIPT_SOURCE_CS2_MATCH = 'cs2-match';

    public static function capability(): BackedEnum
    {
        return Permission::ManageServers;
    }

    /**
     * @param  list<array{id: string, at: string, player: string, text: string, team?: bool}>  $lines
     * @param  'server'|'match'  $source
     */
    public function handle(StaticServer $server, array $lines, string $source = ServerChatLine::SOURCE_SERVER): int
    {
        $stored = 0;

        foreach ($lines as $line) {
            $dropped = ChatLineFilter::acceptText($line['text']);
            $text = $dropped === null ? MinecraftChatText::line($line['text']) : null;

            if ($dropped !== null || $text === null) {
                ChatLineMetrics::count('in', $dropped ?? 'dropped_empty');

                continue;
            }

            if ($this->store($server, $line, $text, $source)) {
                $stored++;
                ChatLineMetrics::count('in', 'relayed');
            } else {
                ChatLineMetrics::count('in', 'duplicate');
            }
        }

        if ($stored > 0 && $source === ServerChatLine::SOURCE_SERVER) {
            StaticServer::withoutBrandScope()->whereKey($server->getKey())->update(['chat_last_line_at' => now()]);
        }

        return $stored;
    }

    /**
     * @param  array{id: string, at: string, player: string, text: string, team?: bool}  $line
     */
    private function store(StaticServer $server, array $line, string $text, string $source): bool
    {
        $team = $line['team'] ?? false;
        $receipt = $source === ServerChatLine::SOURCE_MATCH
            ? self::RECEIPT_SOURCE_CS2_MATCH
            : ($server->kind === ServerKind::Cs2 ? self::RECEIPT_SOURCE_CS2_LOG : self::RECEIPT_SOURCE);

        $name = MinecraftChatText::name($line['player']);
        $now = CarbonImmutable::now()->utc();
        $saidAt = min(CarbonImmutable::parse($line['at'])->utc(), $now);

        return DB::transaction(function () use ($server, $line, $text, $name, $now, $saidAt, $team, $source, $receipt): bool {
            // `insertOrIgnore` answers 0 for a (source, event_id) seen
            // before, atomically: the unique index decides, not a read.
            $fresh = DB::table('game_ops_webhook_receipts')->insertOrIgnore([
                'id' => (string) Str::ulid(),
                'source' => $receipt,
                'event_id' => substr(hash('sha256', $server->getKey().'|'.$line['id']), 0, 32),
                'received_at' => $now,
            ]) === 1;

            if (! $fresh) {
                return false;
            }

            (new ServerChatLine)->forceFill([
                'brand_id' => $server->brand_id,
                'static_server_id' => $server->getKey(),
                'direction' => ServerChatLine::IN,
                'source' => $source,
                'is_team' => $team,
                'said_at' => $saidAt,
                'player_name' => $name,
                'text' => $text,
            ])->save();

            if ($server->competition_id !== null && $source === ServerChatLine::SOURCE_SERVER && ! $team) {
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
