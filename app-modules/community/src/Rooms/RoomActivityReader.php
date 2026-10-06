<?php

declare(strict_types=1);

namespace Konventix\Community\Rooms;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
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
 * 80-character excerpt, counts and a role label. One grouped query per kind of
 * fact (newest line, newest spoken line, newest web line, unread) for the
 * whole page, so the desk inbox's 64 rooms cost the same few queries as one.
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

        $roomIds = array_values($rooms->pluck('id')->all());

        // One grouped query each for the whole page, not a handful per room:
        // the desk inbox asks for every room of a competition on every ping.
        $newest = $this->newestLines($brandId, $roomIds);
        $spoken = $this->newestLines($brandId, $roomIds, fn ($query) => $query->where('source', '!=', MessageSource::System->value));
        $newestWeb = $this->newestLines($brandId, $roomIds, fn ($query) => $query->where('source', MessageSource::Web->value));
        $unread = $this->unreadCounts($brandId, $roomIds, $viewerUserId);

        $type = app(RoomSubjectRegistry::class)->find($kind);
        // An author is looked up once, however many rooms they spoke in.
        $authors = [];
        $summaries = [];

        foreach ($subjectIds as $subjectId) {
            $room = $rooms->get($subjectId);

            $summaries[$subjectId] = $room instanceof Room
                ? $this->summaryOf($room, $type, $newest->get($room->id), $spoken->get($room->id), $newestWeb->get($room->id), (int) ($unread[$room->id] ?? 0), $authors)
                : new RoomActivitySummary($subjectId, null, null, null, 0, null, false);
        }

        return $summaries;
    }

    /**
     * Each room's newest line that is not removed (and matches `$narrow`),
     * for all `$roomIds` in one query.
     *
     * @param  list<string>  $roomIds
     * @param  (callable(Builder<Message>): mixed)|null  $narrow
     * @return Collection<string, Message> keyed by room id
     */
    private function newestLines(string $brandId, array $roomIds, ?callable $narrow = null): Collection
    {
        if ($roomIds === []) {
            return new Collection;
        }

        $query = Message::withoutBrandScope()
            ->forBrand($brandId)
            ->whereIn('room_id', $roomIds)
            ->whereNull('deleted_at');

        if ($narrow !== null) {
            $narrow($query);
        }

        /** @var Collection<string, Message> */
        return $query
            ->selectRaw('DISTINCT ON (room_id) *')
            ->orderBy('room_id')
            ->orderByDesc('id')
            ->get()
            ->keyBy('room_id');
    }

    /**
     * The viewer's unread lines per room, in one grouped query: lines after
     * their marker (all of them without one), not their own, not removed.
     *
     * @param  list<string>  $roomIds
     * @return array<string, int|string>
     */
    private function unreadCounts(string $brandId, array $roomIds, string $viewerUserId): array
    {
        if ($roomIds === []) {
            return [];
        }

        $messages = (new Message)->getTable();
        $reads = (new RoomRead)->getTable();

        return DB::table($messages.' as m')
            ->leftJoin($reads.' as r', fn ($join) => $join->on('r.room_id', '=', 'm.room_id')->where('r.user_id', '=', $viewerUserId))
            ->where('m.brand_id', $brandId)
            ->whereIn('m.room_id', $roomIds)
            ->whereNull('m.deleted_at')
            ->where(fn ($query) => $query->whereNull('r.last_read_message_id')->orWhereColumn('m.id', '>', 'r.last_read_message_id'))
            ->where(fn ($query) => $query->whereNull('m.author_user_id')->orWhere('m.author_user_id', '!=', $viewerUserId))
            ->groupBy('m.room_id')
            ->selectRaw('m.room_id, count(*) as unread')
            ->pluck('unread', 'room_id')
            ->all();
    }

    /**
     * @param  array<string, Authenticatable|null>  $authors  looked up so far, by id
     */
    private function summaryOf(Room $room, ?RoomSubjectType $type, ?Message $newest, ?Message $spoken, ?Message $newestWeb, int $unread, array &$authors): RoomActivitySummary
    {
        $waitingSince = CarbonImmutable::now()->subMinutes(self::WAITING_FOR_DESK_MINUTES);
        $newestIsWeb = $newest !== null && $newest->source === MessageSource::Web;
        $oldEnough = $newestWeb?->created_at !== null && $newestWeb->created_at->lessThanOrEqualTo($waitingSince);

        // The role of the newest web line's author costs the subject's own
        // reads: only asked when the answer is shown — as who spoke last, or
        // to tell whether a side is old enough to be waiting.
        $webRole = $newestWeb !== null && ($newestIsWeb || $oldEnough)
            ? $this->roleOf($type, $room, $newestWeb->author_user_id, $authors)
            : null;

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
            waitingForDesk: $oldEnough && in_array($webRole, ['side_a', 'side_b'], true),
        );
    }

    /**
     * The type answers for a subject that vanished with `null` itself, so
     * no separate existence check is made per room.
     *
     * @param  array<string, Authenticatable|null>  $authors
     */
    private function roleOf(?RoomSubjectType $type, Room $room, ?string $authorId, array &$authors): ?string
    {
        if ($type === null || $authorId === null) {
            return null;
        }

        $author = array_key_exists($authorId, $authors) ? $authors[$authorId] : ($authors[$authorId] = Auth::getProvider()->retrieveById($authorId));

        return $author === null ? null : $type->roleOf($author, $room->subject_id);
    }
}
