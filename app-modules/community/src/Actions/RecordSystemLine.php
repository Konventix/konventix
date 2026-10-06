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
 * Writes one system line (spec A3.3): a fact from another module's timeline,
 * rendered on the client from `system_kind` + `params` — no author, no body,
 * never reportable. Only system actors write it (`community:match-timeline`).
 * Idempotent on `(room_id, dedupe_key)`: a redelivery finds its line and
 * returns null, and so does the loser of a concurrent pair, through the
 * unique index (Review Focus 3). Written into a closed room too: the room is
 * read-only for people, and the timeline stays complete.
 */
final class RecordSystemLine implements AuthorizesRows, AuthorizingAction
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $actor->type === ActorType::System;
    }

    /**
     * @param  array<string, mixed>  $params
     */
    public function handle(Room $room, string $systemKind, array $params, string $dedupeKey): ?Message
    {
        if ($systemKind === '' || mb_strlen($systemKind) > 40 || $dedupeKey === '' || mb_strlen($dedupeKey) > 64) {
            throw new InvalidArgumentException('A system line needs a kind of at most 40 and a dedupe key of at most 64 characters.');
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
            $message = DB::transaction(function () use ($room, $systemKind, $params, $dedupeKey): Message {
                $message = new Message([
                    'room_id' => $room->id,
                    'source' => MessageSource::System,
                    'author_user_id' => null,
                    'body' => '',
                    'system_kind' => $systemKind,
                    'params' => $params,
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
            source: MessageSource::System->value,
            recordedAt: ($message->created_at ?? now())->toIso8601String(),
        ));

        $kind = $room->subject_type;
        DB::afterCommit(static fn () => RoomLineMetrics::count($kind, MessageSource::System));

        return $message;
    }
}
