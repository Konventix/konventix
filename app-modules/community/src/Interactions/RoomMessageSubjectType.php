<?php

declare(strict_types=1);

namespace Konventix\Community\Interactions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Str;
use Konventix\Community\Actions\RemoveMessage;
use Konventix\Community\Models\Message;
use Konventix\Community\Models\Room;
use Konventix\Community\Rooms\RoomAccess;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Enums\CommentMode;
use Konventix\Platform\Enums\InteractionKind;
use Konventix\Platform\Interactions\LimitsInteractions;
use Konventix\Platform\Interactions\SubjectDescription;
use Konventix\Platform\Interactions\SubjectType;
use Konventix\Platform\Rooms\RoomSubjectRegistry;
use LogicException;

/**
 * A line in any room as an interactions subject (spec A7.3, ADR-0076):
 * reported, never liked or commented. Keeps the `community/message` key so
 * every report stored since 0.19.0 still resolves. Whoever may read the
 * room (`RoomAccess::mayRead()`, the subject's module asked through the
 * registry) may report a line in it; a removed line can still be reported.
 * System lines mirror the match timeline and are neither reportable nor
 * removable. The queue's label names the room ("Round 2 · A vs B · …").
 */
final class RoomMessageSubjectType implements LimitsInteractions, SubjectType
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
        $room = $this->roomOf(Message::query()->find($id));

        return $user !== null && $room !== null && app(RoomAccess::class)->mayRead($user, $room);
    }

    public function canInteract(Authenticatable $user, string $id): bool
    {
        $message = Message::query()->find($id);

        return $message !== null && ! $message->isSystemLine() && $this->canView($user, $id);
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
        $room = $this->roomOf($message);
        $title = $room === null ? null : $this->roomTitle($room);
        $excerpt = $message === null ? '' : Str::limit(trim($message->body), 60);

        return new SubjectDescription(
            label: match (true) {
                $message === null => __('Chat message'),
                $title === null => Str::limit($message->body, 80),
                $excerpt === '' => $title,
                default => $title.' · '.$excerpt,
            },
            url: null,
            eventId: $room?->event_id,
            removable: $message !== null && $message->deleted_at === null && ! $message->isSystemLine(),
        );
    }

    /**
     * The moderation queue has already authorised the moderator for
     * `platform.moderate-interactions` (ADR-0076); Community carries the
     * removal out as a named system actor and records who asked.
     */
    public function removeSubject(string $id, string $reason, ?string $moderatorUserId): void
    {
        $message = Message::withoutBrandScope()->findOrFail($id);

        if ($message->isSystemLine()) {
            throw new LogicException('A system line mirrors the match timeline and is never removed (spec A7.3).');
        }

        app(ActionDispatcher::class)
            ->as(Actor::system('community:moderation-queue'))
            ->dispatch(RemoveMessage::class, $message, $moderatorUserId, Str::limit($reason, RemoveMessage::MAX_REASON_LENGTH, ''));
    }

    private function roomOf(?Message $message): ?Room
    {
        return $message === null ? null : Room::withoutBrandScope()->find($message->room_id);
    }

    /**
     * The subject module's title; a kind nobody registers any more, or a
     * subject that is gone, leaves the label to the excerpt.
     */
    private function roomTitle(Room $room): ?string
    {
        $type = app(RoomSubjectRegistry::class)->find($room->subject_type);

        return $type === null ? null : rescue(fn (): string => $type->describe($room->subject_id)->title, null, report: false);
    }
}
