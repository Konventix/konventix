<?php

declare(strict_types=1);

namespace Konventix\Community\Rooms;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Gate;
use Konventix\Community\Enums\Permission;
use Konventix\Community\Models\Room;
use Konventix\Community\Providers\CommunityServiceProvider;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Rooms\RoomSubjectKind;
use Konventix\Platform\Rooms\RoomSubjectRegistry;
use Konventix\Platform\Rooms\RoomSubjectType;

/**
 * Who may read, write and moderate a room (spec A3.1, D1/D2, ADR-0078):
 * Community asks the subject's module through Platform's registry. In the
 * order a refusal is cheapest: `community` is on for the room's brand; the
 * resolved brand is the room's (the console resolves none and the
 * dispatcher checks its scope instead); a type is registered for the kind
 * and its module is on (#324 — no type, no room, for anybody); the subject
 * still exists; then the rule. `community.moderate-community` moderates —
 * and therefore reads — every room on its brand (D-COM-04); the subject
 * type may add its own staff (`canModerate`). Writing is the subject's
 * `canWrite` alone, which includes the subject's state.
 *
 * Nothing is projected (D-CHT-03): every call asks afresh.
 */
final class RoomAccess
{
    /**
     * The type for a subject this viewer may read on the resolved brand,
     * before any room exists — the generic room routes ask this so a
     * stranger never makes a room appear.
     */
    public function readableSubject(Authenticatable $user, RoomSubjectKind $kind, string $subjectId): ?RoomSubjectType
    {
        $brandId = app(BrandContext::class)->id();

        if ($brandId === null) {
            return null;
        }

        $type = $this->typeOn($kind, $brandId);

        if ($type === null || ! $type->exists($subjectId)) {
            return null;
        }

        // The subject must be this brand's: `community.moderate-community`
        // reads every room *on its brand*, never another brand's (D-COM-04).
        // No resolved brand answers nothing above, so the console is not
        // reached here.
        if ($type->describe($subjectId)->brandId !== $brandId) {
            return null;
        }

        return $this->reads($user, $type, $subjectId) ? $type : null;
    }

    public function mayRead(Authenticatable $user, Room $room): bool
    {
        $type = $this->liveType($room, requireResolvedBrand: true);

        return $type !== null && $this->reads($user, $type, $room->subject_id);
    }

    public function mayWrite(Authenticatable $user, Room $room): bool
    {
        $type = $this->liveType($room, requireResolvedBrand: true);

        return $type !== null && $type->canWrite($user, $room->subject_id);
    }

    public function mayModerate(Authenticatable $user, Room $room): bool
    {
        $type = $this->liveType($room, requireResolvedBrand: false);

        return $type !== null && ($this->holdsModeration($user) || $type->canModerate($user, $room->subject_id));
    }

    /** The display label of the viewer in this room (`side_a`, `side_b`, `staff`) or null. */
    public function roleOf(Authenticatable $user, Room $room): ?string
    {
        return $this->liveType($room, requireResolvedBrand: false)?->roleOf($user, $room->subject_id);
    }

    private function reads(Authenticatable $user, RoomSubjectType $type, string $subjectId): bool
    {
        return $this->holdsModeration($user)
            || $type->canModerate($user, $subjectId)
            || $type->canRead($user, $subjectId);
    }

    /**
     * The room's type when the room is reachable at all. A brand host must
     * have resolved the room's brand; the console (no resolved brand) may
     * pass for moderation, where the dispatcher holds it to the console
     * scope — and a brand host that resolved another brand never passes.
     */
    private function liveType(Room $room, bool $requireResolvedBrand): ?RoomSubjectType
    {
        $ambient = app(BrandContext::class)->id();

        if ($ambient !== $room->brand_id && ($requireResolvedBrand || $ambient !== null)) {
            return null;
        }

        $type = $this->typeOn($room->subject_type, $room->brand_id);

        return $type !== null && $type->exists($room->subject_id) ? $type : null;
    }

    private function typeOn(RoomSubjectKind $kind, string $brandId): ?RoomSubjectType
    {
        if (! app(ModuleGate::class)->isActiveForBrand(CommunityServiceProvider::moduleName(), $brandId)) {
            return null;
        }

        return app(RoomSubjectRegistry::class)->forBrand($kind, $brandId);
    }

    private function holdsModeration(Authenticatable $user): bool
    {
        return Gate::forUser($user)->allows(Permission::ModerateCommunity->value);
    }
}
