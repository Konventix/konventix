<?php

declare(strict_types=1);

namespace Konventix\Community\Rooms;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Konventix\Community\Enums\MessageSource;
use Konventix\Community\Models\Message;
use Konventix\Community\Models\Room;
use Konventix\Community\Models\RoomRead;
use Konventix\Community\Providers\CommunityServiceProvider;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Rooms\RoomActivity;
use Konventix\Platform\Rooms\RoomActivitySummary;
use Konventix\Platform\Rooms\RoomSubjectKind;
use Konventix\Platform\Rooms\RoomSubjectRegistry;
use Konventix\Platform\Rooms\RoomSubjectType;

/**
 * Community's answer to `RoomActivity` (spec A7.1/A7.2). Brand-explicit —
 * the desk asks from the console, where no brand resolves. The caller asks
 * only about subjects it already shows this viewer; what leaves is an
 * 80-character excerpt, counts and a role label. A handful of queries per
 * subject: Next games asks for at most its few rows; slice 5's desk inbox
 * may batch further.
 *
 * It does not check access: a caller passing a subject this viewer may not
 * read gets that room's excerpt (see `RoomActivity`).
 */
final class RoomActivityReader implements RoomActivity
{
    /** Spec A7.2: "Waiting for desk" after three minutes without a staff line. */
    public const int WAITING_FOR_DESK_MINUTES = 3;

    public function summaries(RoomSubjectKind $kind, string $brandId, array $subjectIds, string $viewerUserId): array
    {
        if ($subjectIds === [] || ! app(ModuleGate::class)->isActiveForBrand(CommunityServiceProvider::moduleName(), $brandId)) {
            return [];
        }

        $rooms = Room::withoutBrandScope()
            ->forBrand($brandId)
            ->where('subject_type', $kind)
            ->whereIn('subject_id', $subjectIds)
            ->get()
            ->keyBy('subject_id');

        $marks = RoomRead::withoutBrandScope()
            ->forBrand($brandId)
            ->where('user_id', $viewerUserId)
            ->whereIn('room_id', $rooms->pluck('id')->all())
            ->pluck('last_read_message_id', 'room_id');

        $type = app(RoomSubjectRegistry::class)->find($kind);
        $summaries = [];

        foreach ($subjectIds as $subjectId) {
            $room = $rooms->get($subjectId);

            $summaries[$subjectId] = $room instanceof Room
                ? $this->summaryOf($room, $type, $marks[$room->id] ?? null, $viewerUserId)
                : new RoomActivitySummary($subjectId, null, null, null, 0, null, false);
        }

        return $summaries;
    }

    private function summaryOf(Room $room, ?RoomSubjectType $type, mixed $mark, string $viewerUserId): RoomActivitySummary
    {
        $lines = Message::withoutBrandScope()->forBrand($room->brand_id)->where('room_id', $room->id)->whereNull('deleted_at');

        /** @var Message|null $newest */
        $newest = (clone $lines)->orderByDesc('id')->first();
        // The preview names what somebody said: the newest line that is not
        // the system's own (a removed line is never one of `$lines`).
        /** @var Message|null $spoken */
        $spoken = $newest === null || ! $newest->isSystemLine()
            ? $newest
            : (clone $lines)->where('source', '!=', MessageSource::System->value)->orderByDesc('id')->first();
        /** @var Message|null $newestWeb */
        $newestWeb = (clone $lines)->where('source', MessageSource::Web->value)->orderByDesc('id')->first();

        $unread = (clone $lines)
            ->when(is_string($mark), fn ($query) => $query->where('id', '>', $mark))
            ->where(fn ($query) => $query->whereNull('author_user_id')->orWhere('author_user_id', '!=', $viewerUserId))
            ->count();

        $webRole = $newestWeb === null ? null : $this->roleOf($type, $room, $newestWeb->author_user_id);

        return new RoomActivitySummary(
            subjectId: $room->subject_id,
            roomId: $room->id,
            lastLineAt: $newest?->created_at,
            preview: $spoken === null ? null : Str::limit($spoken->body, 79, '…'),
            unread: $unread,
            lastAuthorRole: match (true) {
                $newest === null => null,
                $newest->source === MessageSource::System => 'system',
                $newest->source === MessageSource::Game => 'game',
                default => $webRole,
            },
            waitingForDesk: $newestWeb !== null
                && in_array($webRole, ['side_a', 'side_b'], true)
                && $newestWeb->created_at !== null
                && $newestWeb->created_at->lessThanOrEqualTo(CarbonImmutable::now()->subMinutes(self::WAITING_FOR_DESK_MINUTES)),
        );
    }

    private function roleOf(?RoomSubjectType $type, Room $room, ?string $authorId): ?string
    {
        // The type's answers are self-contained, but a role is only asked
        // for a subject that exists: a vanished subject has no role to name.
        if ($type === null || $authorId === null || ! $type->exists($room->subject_id)) {
            return null;
        }

        $author = Auth::getProvider()->retrieveById($authorId);

        return $author === null ? null : $type->roleOf($author, $room->subject_id);
    }
}
