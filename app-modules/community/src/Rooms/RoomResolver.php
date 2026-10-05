<?php

declare(strict_types=1);

namespace Konventix\Community\Rooms;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Konventix\Community\Models\Room;
use Konventix\Community\Providers\CommunityServiceProvider;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Rooms\RoomSubjectKind;
use Konventix\Platform\Rooms\RoomSubjectRegistry;
use Konventix\Platform\Rooms\RoomSubjectType;

/**
 * Which room a subject has, created on first need (spec A3, ADR-0078).
 * Brand-explicit throughout — listeners and the console resolve no brand —
 * and lazily created only for a subject its module says exists, on the
 * brand its module says it belongs to; `event_id` comes from `describe()`.
 *
 * `community_rooms`' unique index is `(subject_type, subject_id)` and not
 * brand-scoped: a concurrent first read meets it and reads the winner's
 * row; a row another brand holds is found by nobody here and refuses
 * (EventRooms' 0.9.0 reasoning, unchanged). The insert runs in its own
 * transaction so the violation rolls back a savepoint, not the caller.
 *
 * **Event rooms heal.** During a rollout an old pod can still create an event
 * room without `event_id` after the migration's backfill ran; an event room's
 * event is its own subject, so `find()` fills it in when it meets such a row
 * (through `forceFill()->save()`, so the room observers see the change).
 */
final class RoomResolver
{
    public function ensure(RoomSubjectKind $kind, string $subjectId, string $brandId): ?Room
    {
        if (! app(ModuleGate::class)->isActiveForBrand(CommunityServiceProvider::moduleName(), $brandId)) {
            return null;
        }

        $type = app(RoomSubjectRegistry::class)->forBrand($kind, $brandId);

        if ($type === null) {
            return null;
        }

        $room = $this->find($kind, $subjectId, $brandId);

        if ($room !== null) {
            return $room;
        }

        if (! $type->exists($subjectId)) {
            return null;
        }

        $description = $type->describe($subjectId);

        if ($description->brandId !== $brandId) {
            return null;
        }

        try {
            return DB::transaction(function () use ($kind, $subjectId, $brandId, $description): Room {
                $room = new Room([
                    'subject_type' => $kind,
                    'subject_id' => $subjectId,
                    'event_id' => $description->eventId,
                ]);
                $room->forceFill(['brand_id' => $brandId])->save();

                return $room;
            });
        } catch (UniqueConstraintViolationException) {
            return $this->find($kind, $subjectId, $brandId);
        }
    }

    /**
     * The brand's room for a subject, or null. Not read-only: it heals a
     * legacy event room's `event_id` (writes), see the class docblock.
     */
    public function find(RoomSubjectKind $kind, string $subjectId, string $brandId): ?Room
    {
        $room = Room::withoutBrandScope()
            ->forBrand($brandId)
            ->where('subject_type', $kind)
            ->where('subject_id', $subjectId)
            ->first();

        if ($room !== null && $room->event_id === null && $kind === RoomSubjectKind::Event) {
            $room->forceFill(['event_id' => $room->subject_id])->save();
        }

        return $room;
    }

    public function typeFor(Room $room): ?RoomSubjectType
    {
        return app(RoomSubjectRegistry::class)->forBrand($room->subject_type, $room->brand_id);
    }
}
