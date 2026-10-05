<?php

declare(strict_types=1);

namespace Konventix\Community\Interactions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Str;
use Konventix\Community\Actions\RemoveMessage;
use Konventix\Community\Broadcasting\RoomChannel;
use Konventix\Community\Models\Message;
use Konventix\Community\Models\Room;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Enums\CommentMode;
use Konventix\Platform\Enums\InteractionKind;
use Konventix\Platform\Interactions\LimitsInteractions;
use Konventix\Platform\Interactions\SubjectDescription;
use Konventix\Platform\Interactions\SubjectType;
use Konventix\Platform\Rooms\RoomSubjectKind;

/**
 * A shoutbox line as an interactions subject: reported, never liked or
 * commented (D-COM-01's post-hoc moderation now runs through the one queue,
 * D-INT-07). Whoever may join the line's room may report it; a removed
 * line can still be reported and its reports still resolve (the
 * tombstone of design §4.2). "Remove subject" tombstones it.
 */
final class ShoutboxMessageSubjectType implements LimitsInteractions, SubjectType
{
    public function module(): string
    {
        return 'community';
    }

    public function type(): string
    {
        return 'message';
    }

    public function exists(string $id): bool
    {
        return Message::query()->whereKey($id)->exists();
    }

    public function canView(?Authenticatable $user, string $id): bool
    {
        $roomId = Message::query()->whereKey($id)->value('room_id');

        return $user !== null && $roomId !== null && app(RoomChannel::class)->join($user, (string) $roomId);
    }

    public function canInteract(Authenticatable $user, string $id): bool
    {
        return $this->canView($user, $id);
    }

    public function commentMode(string $id): CommentMode
    {
        return CommentMode::Off;
    }

    public function allows(InteractionKind $kind): bool
    {
        return $kind === InteractionKind::Report;
    }

    public function describe(string $id): SubjectDescription
    {
        $message = Message::withoutBrandScope()->find($id);
        $room = $message === null ? null : Room::withoutBrandScope()->find($message->room_id);

        return new SubjectDescription(
            label: $message === null ? __('Shoutbox message') : Str::limit($message->body, 80),
            url: null,
            eventId: $room !== null && $room->subject_type === RoomSubjectKind::Event ? $room->subject_id : null,
            removable: $message !== null && $message->deleted_at === null,
        );
    }

    /**
     * The moderation queue has already authorised the moderator for
     * `platform.moderate-interactions` (ADR-0076); Community carries the
     * removal out as a named system actor and records who asked.
     */
    public function removeSubject(string $id, string $reason, string $moderatorUserId): void
    {
        $message = Message::withoutBrandScope()->findOrFail($id);

        app(ActionDispatcher::class)
            ->as(Actor::system('community:moderation-queue'))
            ->dispatch(RemoveMessage::class, $message, $moderatorUserId, Str::limit($reason, RemoveMessage::MAX_REASON_LENGTH, ''));
    }
}
