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
use Konventix\Platform\Operators\ConsoleScope;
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
 * On the console (no resolved brand) reading and writing are a moderator's
 * only, and only for a brand the console request reaches (desk inbox, 0.21.0
 * spec A7.2). That branch covers every kind of room, event rooms included,
 * always inside the resolved `ConsoleScope`: where none is resolved (a queue
 * worker, a request that never ran `ResolveConsoleScope`) it stays shut.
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

    /**
     * Whether this viewer may make a subject's room appear: only somebody who
     * passes the subject's **own** read rule. The moderation shortcut reads a
     * room that exists, never creates one (final review C1, 0.21.0): a
     * moderator opening an event nobody was admitted to yet would otherwise
     * decide when and for whom the room is born.
     */
    public function mayCreateRoom(Authenticatable $user, RoomSubjectKind $kind, string $subjectId): bool
    {
        $brandId = app(BrandContext::class)->id();

        if ($brandId === null) {
            return false;
        }

        $type = $this->typeOn($kind, $brandId);

        return $type !== null && $type->exists($subjectId) && $type->canRead($user, $subjectId);
    }

    public function mayRead(Authenticatable $user, Room $room): bool
    {
        if (app(BrandContext::class)->id() === null) {
            // The console (desk inbox, spec A7.2): moderators only.
            return $this->consoleReaches($room) && $this->mayModerate($user, $room);
        }

        $type = $this->liveType($room, requireResolvedBrand: true);

        return $type !== null && $this->reads($user, $type, $room->subject_id);
    }

    public function mayWrite(Authenticatable $user, Room $room): bool
    {
        if (app(BrandContext::class)->id() === null) {
            // The desk writes from the console while the subject takes lines.
            $type = $this->liveType($room, requireResolvedBrand: false);

            return $type !== null
                && $this->consoleReaches($room)
                && $this->moderatesSubject($user, $type, $room->subject_id)
                && $type->canWrite($user, $room->subject_id);
        }

        $type = $this->liveType($room, requireResolvedBrand: true);

        return $type !== null && $type->canWrite($user, $room->subject_id);
    }

    public function mayModerate(Authenticatable $user, Room $room): bool
    {
        $type = $this->liveType($room, requireResolvedBrand: false);

        return $type !== null && $this->moderatesSubject($user, $type, $room->subject_id);
    }

    /**
     * Whether this person moderates a subject: `community.moderate-community`
     * on the ambient team, or the type's own staff. The console's desk Query
     * asks this before a room exists.
     */
    public function moderatesSubject(Authenticatable $user, RoomSubjectType $type, string $subjectId): bool
    {
        return $this->holdsModeration($user) || $type->canModerate($user, $subjectId);
    }

    /** The display label of the viewer in this room (`side_a`, `side_b`, `staff`) or null. */
    public function roleOf(Authenticatable $user, Room $room): ?string
    {
        return $this->liveType($room, requireResolvedBrand: false)?->roleOf($user, $room->subject_id);
    }

    private function reads(Authenticatable $user, RoomSubjectType $type, string $subjectId): bool
    {
        return $this->moderatesSubject($user, $type, $subjectId) || $type->canRead($user, $subjectId);
    }

    /**
     * Does this console request reach the room's brand? A brand user reaches
     * only the brand they work in, an operator user every brand of the
     * operator: `community.moderate-community` on one brand never opens
     * another brand's room (D-COM-04).
     */
    private function consoleReaches(Room $room): bool
    {
        $scope = app(ConsoleScope::class);

        return $scope->isResolved() && $scope->allows($room->brand_id);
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
