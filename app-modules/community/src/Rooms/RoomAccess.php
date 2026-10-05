<?php

declare(strict_types=1);

namespace Konventix\Community\Rooms;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Gate;
use Konventix\Community\Enums\Permission;
use Konventix\Community\Models\Room;
use Konventix\Community\Providers\CommunityServiceProvider;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Data\ActiveEventData;
use Konventix\Platform\Hub\ActiveEventContext;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Rooms\RoomSubjectKind;

/**
 * Who may read, write and moderate a room — the one place the rule lives
 * (spec D1/D2). `RoomChannel::join()`, the participant Actions' and Queries'
 * `authorize()`/`for()`, the heartbeat and the report subject type all ask
 * here. The checks are the ones `RoomChannel` made since 0.9.0 (design §6,
 * D-COM-03/04), in the order a refusal is cheapest: `community` is on for
 * the room's brand, the resolved brand is the room's brand, then the
 * moderation capability or admission to the room's event.
 *
 * Stateless; scoped bindings are resolved per call (`.ai/rules/providers.md`).
 */
final class RoomAccess
{
    public function mayRead(Authenticatable $user, Room $room): bool
    {
        if (! $this->reachable($room)) {
            return false;
        }

        return $this->holdsModeration($user) || $this->isAdmittedToSubject($user, $room);
    }

    /**
     * A participant writes; the moderation capability alone does not make
     * somebody a participant (the shoutbox page was never reachable without
     * admission).
     */
    public function mayWrite(Authenticatable $user, Room $room): bool
    {
        return $this->reachable($room) && $this->isAdmittedToSubject($user, $room);
    }

    /**
     * D-COM-04. On the console no brand is resolved (ADR-0029) and the
     * dispatcher checks the room's brand against the console scope; on a
     * brand host the resolved brand must be the room's.
     */
    public function mayModerate(Authenticatable $user, Room $room): bool
    {
        if (! app(ModuleGate::class)->isActiveForBrand(CommunityServiceProvider::moduleName(), $room->brand_id)) {
            return false;
        }

        $ambient = app(BrandContext::class)->id();

        if ($ambient !== null && $ambient !== $room->brand_id) {
            return false;
        }

        return $this->holdsModeration($user);
    }

    private function reachable(Room $room): bool
    {
        return app(ModuleGate::class)->isActiveForBrand(CommunityServiceProvider::moduleName(), $room->brand_id)
            && app(BrandContext::class)->id() === $room->brand_id;
    }

    private function holdsModeration(Authenticatable $user): bool
    {
        return Gate::forUser($user)->allows(Permission::ModerateCommunity->value);
    }

    /**
     * D-COM-03, moved verbatim from `RoomChannel`: admitted to the running
     * event this room hangs off, asked of Platform's `ActiveEventContext`
     * (never the badge, ADR-0067 decision 2), for the person the caller
     * names — who must be the ambient viewer, because the context answers
     * for `auth()->id()`.
     *
     * A room whose subject is not an event refuses everyone who is not a
     * moderator. **The person is pinned, not assumed**: the broadcaster
     * hands `RoomChannel` the `$user` it authenticated, which today is
     * always `$request->user()`, but a `guards` option on the channel
     * registration could make it a token user while the session still
     * authenticates somebody else. So a mismatch — including no
     * authenticated viewer at all (a console probe, a test without
     * `actingAs`) — refuses; a moderator still gets in through the
     * capability, which was always explicit about whose it reads.
     */
    private function isAdmittedToSubject(Authenticatable $user, Room $room): bool
    {
        if ($room->subject_type !== RoomSubjectKind::Event) {
            return false;
        }

        $viewer = auth()->id();
        $subject = $user->getAuthIdentifier();

        if ($viewer === null || ! is_scalar($subject) || (string) $viewer !== (string) $subject) {
            return false;
        }

        return app(ActiveEventContext::class)
            ->all()
            ->contains(fn (ActiveEventData $event): bool => $event->eventId === $room->subject_id);
    }
}
