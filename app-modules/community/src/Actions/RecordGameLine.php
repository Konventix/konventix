<?php

declare(strict_types=1);

namespace Konventix\Community\Actions;

use BackedEnum;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Konventix\Community\Enums\MessageSource;
use Konventix\Community\Events\RoomLineRecorded;
use Konventix\Community\Metrics\RoomLineMetrics;
use Konventix\Community\Models\Message;
use Konventix\Community\Models\Room;
use Konventix\Community\Rooms\RoomActivityPings;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;

/**
 * Writes one `game` line (spec A3.3, A4.1): something already said in the
 * game server's all-chat, mirrored into the match room. Only system actors
 * write it (`community:game-chat`); no mute and no rate limit — the line
 * was already said. `author_user_id` is the linked account or null; the
 * in-game name (`author_label`, cut to 64) is kept only for a player without
 * a linked account, because a linked one is shown by their own handle.
 *
 * Idempotent on `(room_id, dedupe_key)` like `RecordSystemLine`: a
 * redelivery or the loser of a concurrent pair returns null (Review Focus
 * 3). A closed room — `closed_at` (the event concluded) or
 * `subject_closed_at` (the match ended) — takes no game line: null.
 *
 * Broadcast through Community's internal `RoomLineRecorded` (`source =
 * 'game'`), never `MatchRoomMessagePosted`: a game line must not be relayed
 * back into the game (Review Focus 3).
 */
final class RecordGameLine implements AuthorizesRows, AuthorizingAction
{
    public const int MAX_LABEL_LENGTH = 64;

    public const int MAX_BODY_LENGTH = 500;

    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $actor->type === ActorType::System;
    }

    public function handle(Room $room, ?string $authorUserId, string $authorLabel, string $body, string $dedupeKey): ?Message
    {
        $body = mb_substr(trim($body), 0, self::MAX_BODY_LENGTH);

        if ($dedupeKey === '' || mb_strlen($dedupeKey) > 64 || $body === '') {
            throw new InvalidArgumentException('A game line needs a body and a dedupe key of at most 64 characters.');
        }

        if ($room->closed_at !== null || $room->subject_closed_at !== null) {
            return null;
        }

        $seen = Message::withoutBrandScope()
            ->forBrand($room->brand_id)
            ->where('room_id', $room->id)
            ->where('dedupe_key', $dedupeKey)
            ->exists();

        if ($seen) {
            return null;
        }

        try {
            $message = DB::transaction(function () use ($room, $authorUserId, $authorLabel, $body, $dedupeKey): Message {
                $message = new Message([
                    'room_id' => $room->id,
                    'source' => MessageSource::Game,
                    'author_user_id' => $authorUserId,
                    'author_label' => $authorUserId === null ? mb_substr($authorLabel, 0, self::MAX_LABEL_LENGTH) : null,
                    'body' => $body,
                    'dedupe_key' => $dedupeKey,
                ]);
                $message->forceFill(['brand_id' => $room->brand_id])->save();

                return $message;
            });
        } catch (UniqueConstraintViolationException) {
            return null;
        }

        app(RoomActivityPings::class)->afterStored($room);

        AfterCommit::dispatch(new RoomLineRecorded(
            messageId: $message->id,
            roomId: $room->id,
            brandId: $room->brand_id,
            source: MessageSource::Game->value,
            recordedAt: ($message->created_at ?? now())->toIso8601String(),
        ));

        $kind = $room->subject_type;
        DB::afterCommit(static fn () => RoomLineMetrics::count($kind, MessageSource::Game));

        return $message;
    }
}
